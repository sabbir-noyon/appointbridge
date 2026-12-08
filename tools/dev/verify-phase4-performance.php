<?php
/**
 * Measure reads on a bounded, synthetic AppointBridge workload over native TLS.
 *
 * @package AppointBridge
 */

declare(strict_types=1);

use SabbirTechLabs\AppointBridge\Application\Booking\BookingEngine;
use SabbirTechLabs\AppointBridge\Application\Notifications\Outbox;
use SabbirTechLabs\AppointBridge\Application\Notifications\OutboxState;
use SabbirTechLabs\AppointBridge\Application\Privacy\Privacy;
use SabbirTechLabs\AppointBridge\Application\Privacy\PrivacyStore;
use SabbirTechLabs\AppointBridge\Infrastructure\Database\Connection;
use SabbirTechLabs\AppointBridge\Infrastructure\Database\Endpoint;
use SabbirTechLabs\AppointBridge\Infrastructure\Database\Schema;
use SabbirTechLabs\AppointBridge\Infrastructure\Database\TableNames;
use SabbirTechLabs\AppointBridge\Infrastructure\Database\Transactions;
use SabbirTechLabs\AppointBridge\Rest\AdminBookingRead;

if (PHP_SAPI !== 'cli' || getenv('APPOINTBRIDGE_ALLOW_FIXTURES') !== '1') {
	exit(2);
}
ini_set('display_errors', '0');
require dirname(__DIR__, 2) . '/vendor/autoload.php';

const PHASE4_SAMPLE_COUNT = 20;
const PHASE4_CONTACT = 'customer1@example.test';

function phase4Require(bool $condition, string $check): void {
	if (!$condition) {
		throw new LogicException($check);
	}
}

function phase4Insert(Connection $db, TableNames $tables, string $suffix, array $columns, array $rows): void {
	$row = '(' . implode(', ', array_fill(0, count($columns), '?')) . ')';
	foreach (array_chunk($rows, 100) as $chunk) {
		$sql = 'INSERT INTO ' . $tables->sql($suffix) . ' (' . implode(', ', $columns) . ') VALUES ';
		$db->execute($sql . implode(', ', array_fill(0, count($chunk), $row)), array_merge(...$chunk));
	}
}

function phase4Seed(Connection $db, TableNames $tables, DateTimeImmutable $now): void {
	$today = $now->setTime(0, 0);
	$stamp = $now->format('Y-m-d H:i:s');
	$services = $staff = $assignments = $hours = $customers = [];
	for ($id = 1; $id <= 2; ++$id) {
		$services[] = [$id, "Service $id", 'Synthetic service', 30, 1, $stamp, $stamp];
	}
	for ($id = 1; $id <= 8; ++$id) {
		$staff[] = [$id, "Staff $id", 1, $stamp, $stamp];
		$assignments[] = [$id, 1];
		$assignments[] = [$id, 2];
		for ($day = 1; $day <= 7; ++$day) {
			$hours[] = [$id, $day, 540, 1020];
		}
	}
	for ($id = 1; $id <= 200; ++$id) {
		$email = "customer$id@example.test";
		$customers[] = [$id, "Synthetic customer $id", $email, $email, 1, $stamp, $stamp];
	}

	$bookings = $slots = $outbox = $rates = $requests = [];
	$past = $today->modify('-8 days')->format('Y-m-d H:i:s');
	$future = $today->modify('+8 days')->format('Y-m-d H:i:s');
	for ($id = 1; $id <= 1000; ++$id) {
		$terminal = $id <= 750;
		$staffId = 1 + ($id - 1) % 8;
		$service = 1 + intdiv($id, 8) % 2;
		$customer = 0 === $id % 5 ? 1 : 2 + $id % 199;
		$email = 1 === $customer && 0 === $id % 10 ? 'alternate@example.test' : "customer$customer@example.test";
		if ($terminal) {
			$days = 1 + (23 * $id) % 540;
			$start = $today->modify("-$days days")->setTime(9 + $id % 8, 0);
			$status = 3 + $id % 3;
		} else {
			$position = $id - 751;
			$days = 1 + intdiv($position, 96);
			$minutes = 540 + 30 * (intdiv($position, 8) % 12);
			$start = $today->modify("+$days days")->setTime(intdiv($minutes, 60), $minutes % 60);
			$status = 0 === $position % 9 ? 1 : 2;
			$slots[] = [$staffId, $start->format('Y-m-d H:i:s'), $id];
			$slots[] = [$staffId, $start->modify('+15 minutes')->format('Y-m-d H:i:s'), $id];
		}
		$end = $start->modify('+30 minutes')->format('Y-m-d H:i:s');
		$created = min($now, $start->modify('-1 day'))->format('Y-m-d H:i:s');
		$ref = substr(hash('sha256', "performance-booking-$id", true), 0, 16);
		$bookings[] = [
			$id, $ref, $customer, $service, $staffId, $start->format('Y-m-d H:i:s'), $end, 'UTC', 0,
			"Service $service", "Staff $staffId", 30, $status, 1, 1, 'Synthetic visitor', $email, $email,
			1, $created, $terminal ? $end : null, $created, $stamp,
		];
		$state = match ($id % 10) {
			0, 1, 2, 3 => OutboxState::Queued,
			4 => OutboxState::Ambiguous,
			default => OutboxState::Suppressed,
		};
		$due = OutboxState::Queued === $state ? ($id % 2 === 0 ? $past : $future) : null;
		$outbox[] = [$id, 1, 1, 1, 1, $state->value, OutboxState::Ambiguous === $state ? 1 : 0, $due, $created, $stamp];
		$digest = hash('sha256', "fixture-window-$id", true);
		$expiry = $id <= 700 ? $past : $future;
		$rates[] = [1 + $id % 5, $created, $digest, 1, $expiry];
		$requests[] = [$digest, hash('sha256', "fixture-key-$id", true), $created, $expiry, 0];
	}

	phase4Insert($db, $tables, 'services', ['id', 'name', 'description', 'duration_minutes', 'active', 'created_utc', 'updated_utc'], $services);
	phase4Insert($db, $tables, 'staff', ['id', 'name', 'active', 'created_utc', 'updated_utc'], $staff);
	phase4Insert($db, $tables, 'staff_services', ['staff_id', 'service_id'], $assignments);
	phase4Insert($db, $tables, 'working_hours', ['staff_id', 'weekday', 'start_minute', 'end_minute'], $hours);
	phase4Insert($db, $tables, 'customers', ['id', 'name', 'email', 'email_key', 'version', 'created_utc', 'updated_utc'], $customers);
	phase4Insert($db, $tables, 'bookings', [
		'id', 'public_ref', 'customer_id', 'service_id', 'staff_id', 'start_utc', 'end_utc', 'zone', 'offset_seconds',
		'service_name', 'staff_name', 'duration_minutes', 'status', 'version', 'contact_revision', 'contact_name',
		'contact_email', 'contact_email_key', 'privacy_notice_version', 'acknowledged_utc', 'terminal_utc', 'created_utc', 'updated_utc',
	], $bookings);
	phase4Insert($db, $tables, 'booking_slots', ['staff_id', 'slot_start_utc', 'booking_id'], $slots);
	phase4Insert($db, $tables, 'notification_outbox', [
		'booking_id', 'booking_version', 'event_code', 'contact_revision', 'revision', 'state', 'attempts', 'next_attempt_utc', 'created_utc', 'updated_utc',
	], $outbox);
	phase4Insert($db, $tables, 'rate_counters', ['bucket_kind', 'window_start_utc', 'subject_digest', 'count', 'expires_utc'], $rates);
	phase4Insert($db, $tables, 'booking_requests', ['scope_digest', 'key_hash', 'created_utc', 'expires_utc', 'tombstone'], $requests);
}

/** Time only steady-state reads and verify the cardinality of every sample separately. */
function phase4Measure(string $label, callable $read, int $expectedRows): void {
	$samples = [];
	for ($sample = -3; $sample < PHASE4_SAMPLE_COUNT; ++$sample) {
		$started = hrtime(true);
		$rows = $read();
		$elapsed = (hrtime(true) - $started) / 1_000_000;
		phase4Require($expectedRows === $rows, "$label unexpected row count");
		if ($sample >= 0) {
			$samples[] = $elapsed;
		}
	}
	sort($samples, SORT_NUMERIC);
	printf("%-30s rows=%-3d p50=%7.3fms p95=%7.3fms\n", $label, $expectedRows, $samples[9], $samples[18]);
}

function phase4Read(Connection $db, TableNames $tables, Transactions $transactions, DateTimeImmutable $now): void {
	$clock = static fn () => $now;
	$engine = new BookingEngine($transactions, $tables, $clock);
	$privacy = new Privacy($transactions, $tables, $clock);
	$privacyStore = new PrivacyStore($tables);
	$outbox = new Outbox($transactions, $tables, $clock);
	$day = $now->modify('+1 day')->format('Y-m-d');
	$range = ['from' => $day, 'to' => $now->modify('+7 days')->format('Y-m-d')];
	$cutoff = $now->modify('-365 days')->format('Y-m-d H:i:s');
	$stamp = $now->format('Y-m-d H:i:s');
	$bookingRead = static fn (callable $read) => $transactions->read(
		static fn (Connection $session) => $read(new AdminBookingRead($session, $tables))
	);

	phase4Measure('Availability (reschedule)', static fn () => count($engine->rescheduleAvailability('752', 1, '1', $day)['slots']), 7);
	phase4Measure('Admin bookings page', static fn () => $bookingRead(
		static fn (AdminBookingRead $read) => count($read->bookings($range + ['status' => 'confirmed'])['items'])
	), 25);
	phase4Measure('Admin dashboard', static fn () => $bookingRead(
		static fn (AdminBookingRead $read) => array_sum($read->dashboard($range)['counts'])
	), 250);
	phase4Measure('Customer history page', static fn () => $bookingRead(
		static fn (AdminBookingRead $read) => count($read->customer('1', ['per_page' => 25])['history']['items'])
	), 25);
	phase4Measure('Notification queue page', static fn () => count($outbox->page('0', 25, 'queued')['items']), 25);
	phase4Measure('Privacy export page', static fn () => count($privacy->exportPage(PHASE4_CONTACT)['bookings']), 50);
	phase4Measure('Privacy erasure candidates', static fn () => $transactions->read(
		static fn (Connection $session) => count($privacyStore->eligibleForErasure($session, PHASE4_CONTACT, 51))
	), 51);
	phase4Measure('Retention candidates', static fn () => $transactions->read(
		static fn (Connection $session) => count($privacyStore->eligibleForRetention($session, $cutoff, 51))
	), 51);

	$statements = [
		'Notification due candidate' => ['SELECT CAST(outbox.id AS CHAR) AS id FROM ' . $tables->sql('notification_outbox') .
			' outbox WHERE outbox.state = ? AND outbox.next_attempt_utc <= ? ORDER BY outbox.next_attempt_utc, outbox.id LIMIT 1',
			[OutboxState::Queued->value, $stamp], 1],
		'Rate expiry candidates' => ['SELECT bucket_kind, window_start_utc, subject_digest FROM ' . $tables->sql('rate_counters') .
			' WHERE expires_utc <= ? ORDER BY expires_utc, bucket_kind, window_start_utc, subject_digest LIMIT 500', [$stamp], 500],
		'Request expiry candidates' => ['SELECT scope_digest, key_hash FROM ' . $tables->sql('booking_requests') .
			' WHERE expires_utc <= ? ORDER BY expires_utc, scope_digest, key_hash LIMIT 500', [$stamp], 500],
	];
	foreach ($statements as $label => [$sql, $parameters, $expected]) {
		phase4Measure($label, static fn () => count($db->select($sql, $parameters)), $expected);
		$plan = $db->select('EXPLAIN ' . $sql, $parameters)[0];
		printf("  plan key=%s type=%s rows_est=%s extra=%s\n", $plan['key'] ?? 'none', $plan['type'], $plan['rows'], $plan['Extra'] ?? '');
	}
}

function phase4Retention(TableNames $tables, Transactions $transactions, DateTimeImmutable $now): void {
	$privacy = new Privacy($transactions, $tables, static fn () => $now);
	$cutoff = $now->modify('-365 days')->format('Y-m-d H:i:s');
	$counts = static fn (): array => $transactions->read(
		static function (Connection $db) use ($tables, $cutoff): array {
			$bookings = $db->select(
				'SELECT COUNT(*) AS total, COALESCE(SUM(erased_utc IS NOT NULL), 0) AS erased,' .
				' COALESCE(SUM(status IN (1, 2) AND erased_utc IS NULL), 0) AS active,' .
				' COALESCE(SUM(erased_utc IS NOT NULL AND (terminal_utc IS NULL OR terminal_utc > ?)), 0) AS early' .
				' FROM ' . $tables->sql('bookings'),
				[$cutoff]
			)[0];
			$customers = $db->select('SELECT COUNT(*) AS total FROM ' . $tables->sql('customers'))[0];
			$protected = $db->select(
				'SELECT COUNT(*) AS total FROM ' . $tables->sql('notification_outbox') . ' WHERE state = ?',
				[OutboxState::Ambiguous->value]
			)[0];
			return array_map('intval', $bookings) + [
				'customers' => (int) $customers['total'],
				'protected' => (int) $protected['total'],
			];
		}
	);

	$before = $counts();
	phase4Require(
		$before === ['total' => 1000, 'erased' => 0, 'active' => 250, 'early' => 0, 'customers' => 200, 'protected' => 100],
		'retention fixture count'
	);
	for ($batch = 1; $batch <= 3; ++$batch) {
		$started = hrtime(true);
		$result = $privacy->retentionPage();
		$elapsed = (hrtime(true) - $started) / 1_000_000;

		$after = $counts();
		phase4Require(50 === $result['bookings_removed'] && !$result['done'], 'unexpected retention batch size');
		phase4Require($after['erased'] === $before['erased'] + $result['bookings_removed'], 'retention erasure count did not persist');
		phase4Require($after['customers'] === $before['customers'] - $result['customers_removed'], 'retention customer count did not persist');
		phase4Require(
			$after['total'] === $before['total'] && $after['active'] === $before['active'] && $after['protected'] === $before['protected']
				&& 0 === $after['early'],
			'retention altered active, recent, or transport-protected rows'
		);
		printf(
			"Retention write batch %d        erased=%d customers_removed=%d elapsed=%7.3fms\n",
			$batch,
			$result['bookings_removed'],
			$result['customers_removed'],
			$elapsed
		);
		$before = $after;
	}
}

$stage = 'fixture environment';
try {
	$address = getenv('AB_PERF_DB_HOST');
	$ca = getenv('AB_PERF_DB_CA');
	$password = getenv('AB_PERF_DB_PASSWORD');
	phase4Require(in_array($address, ['127.0.0.1:18431', '127.0.0.1:18435'], true), 'loopback endpoint');
	phase4Require(is_string($ca) && is_file($ca) && is_string($password) && '' !== $password, 'TLS fixture credentials');
	$stage = 'database connection';
	$db = Connection::open(Endpoint::parse($address, $ca), 'appointbridge_dev', 'appointbridge_dev', $password);
	unset($password);

	$stage = 'namespace ownership';
	$prefix = 'abperf_' . bin2hex(random_bytes(8)) . '_';
	$names = $db->select(
		'SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND LEFT(TABLE_NAME, ?) = ?',
		[strlen($prefix), $prefix]
	);
	phase4Require([] === $names, 'fixture namespace already exists');
	$tables = new TableNames($prefix);
	$schema = new Schema($db, $tables);
	$seeded = false;
	try {
		$version = $db->select('SELECT VERSION() AS engine')[0]['engine'];
		printf("PHP %s, engine %s, loopback TLS port %s\n", PHP_VERSION, $version, substr($address, strrpos($address, ':') + 1));
		printf("Fixture namespace=%s\n", $prefix);
		$stage = 'schema setup';
		$schema->install();
		$transactions = new Transactions($db, $tables);
		$now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
		$stage = 'synthetic seed';
		$transactions->write(static fn (Connection $session) => phase4Seed($session, $tables, $now));
		$seeded = true;
		printf("Bookings=1000 (750 terminal, 250 future), customers=200, staff=8, services=2, slots=500, outbox=1000, rates=1000, requests=1000\n");
		if (in_array('--admission', $argv, true)) {
			$stage = 'admission fixture checks';
			require __DIR__ . '/verify-phase4-abuse.php';
			phase4Abuse($tables, $transactions, $now);
		} else {
			printf("Warmup=3; samples=%d per read\n", PHASE4_SAMPLE_COUNT);
			$stage = 'measured reads';
			phase4Read($db, $tables, $transactions, $now);
			$stage = 'measured retention write batches';
			phase4Retention($tables, $transactions, $now);
		}
	} finally {
		// These ambiguous rows were seeded directly, with no transport and no pending delivery.
		// Resolve the synthetic state under the same guard before the normal ownership-checked purge.
		if ($seeded) {
			$transactions->write(
				static fn (Connection $session) => $session->execute(
					'UPDATE ' . $tables->sql('notification_outbox') . ' SET state = ? WHERE state = ?',
					[OutboxState::Suppressed->value, OutboxState::Ambiguous->value]
				)
			);
		}
		$schema->purge();
		$remaining = $db->select(
			'SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND LEFT(TABLE_NAME, ?) = ?',
			[strlen($prefix), $prefix]
		);
		phase4Require([] === $remaining, 'fixture namespace did not clean up');
		fwrite(STDOUT, "Verified fixture namespace cleanup.\n");
	}
} catch (Throwable $error) {
	$check = $error instanceof LogicException ? ' (' . $error->getMessage() . ')' : '';
	fprintf(STDERR, "Phase 4 performance stopped at %s%s [%s, code %d].\n", $stage, $check, get_class($error), $error->getCode());
	exit(1);
}
