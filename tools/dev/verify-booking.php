<?php
/**
 * Independent-session booking regressions for a disposable loopback database.
 *
 * @package AppointBridge
 */

declare(strict_types=1);

use SabbirTechLabs\AppointBridge\Application\Booking\BookingEngine;
use SabbirTechLabs\AppointBridge\Application\Booking\BookingFailure;
use SabbirTechLabs\AppointBridge\Application\Catalog\Catalog;
use SabbirTechLabs\AppointBridge\Application\Catalog\CatalogException;
use SabbirTechLabs\AppointBridge\Infrastructure\Database\Connection;
use SabbirTechLabs\AppointBridge\Infrastructure\Database\Endpoint;
use SabbirTechLabs\AppointBridge\Infrastructure\Database\Schema;
use SabbirTechLabs\AppointBridge\Infrastructure\Database\TableNames;
use SabbirTechLabs\AppointBridge\Infrastructure\Database\Transactions;

if (PHP_SAPI !== 'cli' || getenv('APPOINTBRIDGE_ALLOW_FIXTURES') !== '1') {
	exit(2);
}
require dirname(__DIR__, 2) . '/vendor/autoload.php';

function phase2Connect(): Connection {
	$address = getenv('AB_BOOKING_DB_HOST');
	if (!is_string($address) || !preg_match('/\A127\.0\.0\.1:[1-9][0-9]{0,4}\z/D', $address)) {
		throw new RuntimeException('A loopback fixture endpoint is required.');
	}

	return Connection::open(
		Endpoint::parse($address, getenv('AB_BOOKING_DB_CA') ?: null),
		'appointbridge_dev',
		getenv('AB_BOOKING_DB_USER') ?: 'appointbridge_dev',
		getenv('AB_BOOKING_DB_PASSWORD') ?: ''
	);
}

function phase2Check(bool $condition, string $description): void {
	if (!$condition) {
		throw new RuntimeException($description);
	}
}

function phase2Key(DateTimeImmutable $time): string {
	$millis = str_pad(dechex($time->getTimestamp() * 1000), 12, '0', STR_PAD_LEFT);
	return substr($millis, 0, 8) . '-' . substr($millis, 8) . '-7' . bin2hex(random_bytes(2))[0] . bin2hex(random_bytes(1)) .
		'-8' . substr(bin2hex(random_bytes(2)), 0, 3) . '-' . bin2hex(random_bytes(6));
}

function phase2Request(string $service, string $staff, string $start, string $email = 'booking@example.test'): array {
	return [
		'service_id' => $service, 'staff_id' => $staff, 'start_utc' => $start,
		'name' => 'Synthetic Visitor', 'email' => $email, 'privacy_acknowledged' => true, 'privacy_notice_version' => 1,
	];
}

function phase2Action(Connection $db, TableNames $tables, Closure $clock, array $call): array {
	$transactions = new Transactions($db, $tables);
	$engine = new BookingEngine($transactions, $tables, $clock);
	$catalog = new Catalog($transactions, $tables, $clock);

	try {
		$result = match ($call[0]) {
			'create' => $engine->create($call[1], $call[2], $call[3] ?? null, $call[4] ?? null),
			'transition' => $engine->transition($call[1], $call[2], $call[3], '1', $call[4] ?? null),
			'reschedule' => $engine->reschedule($call[1], $call[2], $call[3], $call[4], '1'),
			'staff' => $catalog->updateStaff($call[1], $call[2]),
			'service' => $catalog->updateService($call[1], $call[2]),
			'weekly' => $catalog->replaceWeekly($call[1], $call[2]),
			'override' => $catalog->replaceOverride($call[1], $call[2], $call[3]),
			'policy' => $catalog->updatePolicy($call[1]),
		};
		return ['ok' => true, 'result' => $result];
	} catch (BookingFailure | CatalogException $failure) {
		return ['ok' => false, 'error' => $failure->getMessage()];
	}
}

if (($argv[1] ?? '') === 'worker') {
	if (!preg_match('/\Aab2_[a-f0-9]{12}_\z/D', $argv[2] ?? '')) {
		exit(2);
	}
	$connection = phase2Connect();
	$workerTables = new TableNames($argv[2]);
	echo json_encode($connection->select('SELECT CONNECTION_ID() AS id')[0]['id'], JSON_THROW_ON_ERROR), PHP_EOL;
	flush();
	$input = json_decode(fgets(STDIN) ?: '', true, 32, JSON_THROW_ON_ERROR);
	$now = new DateTimeImmutable($input['now']);
	try {
		echo json_encode(phase2Action($connection, $workerTables, static fn () => $now, $input['call']), JSON_THROW_ON_ERROR), PHP_EOL;
	} finally {
		$connection->close();
	}
	exit(0);
}

/**
 * Queue both real sessions on the mutation guard before releasing it. The
 * separate observer sees both actual locking statements, not worker timing.
 */
function phase2Race(Connection $gate, Connection $observer, TableNames $tables, string $prefix, DateTimeImmutable $now, array $calls): array {
	$workers = [];
	try {
		foreach ($calls as $call) {
			$process = proc_open([PHP_BINARY, __FILE__, 'worker', $prefix], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, null, null, ['bypass_shell' => true]);
			phase2Check(is_resource($process), 'Could not start a fixture worker.');
			$workers[] = ['process' => $process, 'pipes' => $pipes, 'call' => $call];
		}
		foreach ($workers as &$worker) {
			$worker['id'] = (string) json_decode(fgets($worker['pipes'][1]) ?: '', true, 8, JSON_THROW_ON_ERROR);
		}
		unset($worker);

		$gate->begin();
		try {
			$guard = $tables->sql('mutation_guard');
			$gate->select('SELECT id FROM ' . $guard . ' WHERE id = 1 FOR UPDATE');
			foreach ($workers as $worker) {
				fwrite($worker['pipes'][0], json_encode(['now' => $now->format('c'), 'call' => $worker['call']], JSON_THROW_ON_ERROR) . PHP_EOL);
				fflush($worker['pipes'][0]);
			}
			$ids = array_column($workers, 'id');
			$queued = [];
			$until = hrtime(true) + 2000000000;
			do {
				foreach ($observer->select('SHOW FULL PROCESSLIST') as $row) {
					$id = (string) $row['Id'];
					if (in_array($id, $ids, true) && str_contains($row['Info'] ?? '', $guard) && str_contains($row['Info'] ?? '', 'FOR UPDATE')) {
						$queued[$id] = true;
					}
				}
				if (count($queued) === count($workers)) {
					break;
				}
				usleep(10000);
			} while (hrtime(true) < $until);
			phase2Check(count($queued) === count($workers), 'Did not observe both independent workers queued at the guard.');
			$gate->commit();
		} catch (Throwable $error) {
			$gate->rollback();
			throw $error;
		}

		return array_map(
			static fn (array $worker): array => json_decode(fgets($worker['pipes'][1]) ?: '', true, 16, JSON_THROW_ON_ERROR),
			$workers
		);
	} finally {
		foreach ($workers as $worker) {
			foreach ($worker['pipes'] as $pipe) {
				fclose($pipe);
			}
			proc_close($worker['process']);
		}
	}
}

function phase2Counts(Connection $db, TableNames $tables): array {
	$counts = [];
	foreach (['bookings', 'booking_slots', 'booking_requests', 'booking_events', 'notification_outbox'] as $entity) {
		$counts[] = (int) $db->select('SELECT COUNT(*) AS total FROM ' . $tables->sql($entity))[0]['total'];
	}
	return $counts;
}

function phase2Winner(array $result, array $allowedFailures): void {
	phase2Check(count(array_filter($result, static fn (array $item): bool => $item['ok'])) === 1, 'Expected one competing writer to commit.');
	foreach ($result as $item) {
		phase2Check($item['ok'] || in_array($item['error'], $allowedFailures, true), 'Unexpected conflict.');
	}
}

$gate = phase2Connect();
$observer = phase2Connect();
$prefix = 'ab2_' . bin2hex(random_bytes(6)) . '_';
$tables = new TableNames($prefix);
$schema = new Schema($gate, $tables);
$now = new DateTimeImmutable('2030-01-01T08:00:00Z');
$clock = static function () use (&$now): DateTimeImmutable { return $now; };

try {
	$schema->install();
	$transactions = new Transactions($gate, $tables);
	$engine = new BookingEngine($transactions, $tables, $clock);
	$catalog = new Catalog($transactions, $tables, $clock);
	$person = static function (string $service) use ($catalog): string {
		$id = $catalog->createStaff(['name' => 'Synthetic Staff', 'service_ids' => [$service]]);
		$catalog->replaceWeekly($id, array_fill(1, 7, [['start_minute' => 540, 'end_minute' => 720]]));
		return $id;
	};
	$service = $catalog->createService(['name' => 'Synthetic Appointment', 'duration_minutes' => 30]);
	$a = $person($service);
	$b = $person($service);
	$call = static fn (array $request, string $key, ?string $peer = null, ?string $actor = '1'): array => ['create', $request, $key, $peer, $actor];
	$run = static fn (array $operation): array => phase2Action($gate, $tables, $clock, $operation);
	$race = static function (array $calls) use ($gate, $observer, $tables, $prefix, $clock): array {
		return phase2Race($gate, $observer, $tables, $prefix, $clock(), $calls);
	};

	// Calendar rules must survive storage lookup, authoritative create, and slot filtering.
	$short = $catalog->createService(['name' => 'Synthetic Calendar Test', 'duration_minutes' => 15]);
	$calendarStaff = $person($short);
	$catalog->replaceWeekly($calendarStaff, array_fill(1, 7, [['start_minute' => 60, 'end_minute' => 240]]));
	$catalog->updatePolicy(['zone' => 'America/New_York', 'notice_minutes' => 0, 'horizon_days' => 0]);
	$now = new DateTimeImmutable('2026-03-08T05:30:00Z');
	$gap = $engine->availability($short, $calendarStaff, '2026-03-08', '127.0.0.30')['slots'];
	phase2Check(in_array('03:00', array_column($gap, 'local_label'), true) && !in_array('02:00', array_column($gap, 'local_label'), true)
		&& !in_array('01:45', array_column($gap, 'local_label'), true), 'New York gap or exact transition endpoint was offered.');
	$invalid = phase2Request($short, $calendarStaff, '2026-03-08T06:45:00Z');
	phase2Check($run($call($invalid, phase2Key($now)))['error'] === 'slot_unavailable', 'Create admitted the transition endpoint.');

	$now = new DateTimeImmutable('2026-11-01T04:30:00Z');
	$fold = $engine->availability($short, $calendarStaff, '2026-11-01', '127.0.0.30')['slots'];
	$repeated = array_filter($fold, static fn (array $slot): bool => $slot['local_label'] === '01:00');
	phase2Check(array_column($repeated, 'start_utc') === ['2026-11-01T05:00:00Z', '2026-11-01T06:00:00Z'], 'Fold did not return independent UTC starts.');
	$first = $engine->create(phase2Request($short, $calendarStaff, '2026-11-01T05:00:00Z'), phase2Key($now), null, '1');
	$remaining = $engine->availability($short, $calendarStaff, '2026-11-01', '127.0.0.30')['slots'];
	phase2Check(!in_array('2026-11-01T05:00:00Z', array_column($remaining, 'start_utc'), true)
		&& in_array('2026-11-01T06:00:00Z', array_column($remaining, 'start_utc'), true), 'Fold booking incorrectly consumed both offsets.');
	$foldId = $gate->select('SELECT CAST(id AS CHAR) AS id FROM ' . $tables->sql('bookings') . ' WHERE public_ref = ?', [hex2bin($first['reference'])])[0]['id'];
	$engine->transition($foldId, 1, 'confirmed', '1');
	$notifications = $gate->select('SELECT event_code, state FROM ' . $tables->sql('notification_outbox') . ' WHERE booking_id=CAST(? AS UNSIGNED) ORDER BY booking_version', [$foldId]);
	phase2Check(array_map('intval', array_column($notifications, 'state')) === [4, 1] && array_map('intval', array_column($notifications, 'event_code')) === [1, 2], 'Rapid confirmation did not replace the unsent receipt with confirmation.');
	phase2Check($run(['transition', $foldId, 2, 'no_show'])['error'] === 'policy_conflict', 'No-show was accepted before the interval end.');
	$now = new DateTimeImmutable('2026-11-01T05:15:00Z');
	phase2Check($engine->transition($foldId, 2, 'no_show', '1')['status'] === 'no_show', 'No-show failed at exact end.');

	$catalog->updatePolicy(['zone' => 'Australia/Lord_Howe']);
	$now = new DateTimeImmutable('2026-04-04T13:00:00Z');
	$fold = $engine->availability($short, $calendarStaff, '2026-04-05', '127.0.0.30')['slots'];
	$repeated = array_filter($fold, static fn (array $slot): bool => $slot['local_label'] === '01:30');
	phase2Check(array_column($repeated, 'start_utc') === ['2026-04-04T14:30:00Z', '2026-04-04T15:00:00Z'], 'Lord Howe half-hour fold was not preserved.');
	$now = new DateTimeImmutable('2026-10-03T13:30:00Z');
	$gap = $engine->availability($short, $calendarStaff, '2026-10-04', '127.0.0.30')['slots'];
	phase2Check(!in_array('02:15', array_column($gap, 'local_label'), true) && in_array('02:30', array_column($gap, 'local_label'), true), 'Lord Howe half-hour gap was not preserved.');

	$catalog->updatePolicy(['zone' => 'Asia/Kathmandu', 'notice_minutes' => 15, 'mail_template_mask' => 13]);
	$catalog->replaceOverride($calendarStaff, '2026-04-05', [['start_minute' => 1410, 'end_minute' => 1440]]);
	$catalog->replaceOverride($calendarStaff, '2026-04-06', [['start_minute' => 0, 'end_minute' => 30]]);
	$now = new DateTimeImmutable('2026-04-05T17:30:00Z');
	$slots = $engine->availability($short, $calendarStaff, '2026-04-05', '127.0.0.30')['slots'];
	phase2Check(array_column($slots, 'start_utc') === ['2026-04-05T17:45:00Z', '2026-04-05T18:00:00Z'] && 20700 === $slots[0]['offset_seconds'], 'Kathmandu notice, offset or local midnight boundary failed.');
	phase2Check([] === $engine->availability($short, $calendarStaff, '2026-04-06', '127.0.0.30')['slots'], 'Local-date horizon leaked into tomorrow.');
	$last = $engine->create(phase2Request($short, $calendarStaff, '2026-04-05T18:00:00Z'), phase2Key($now), null, '1');
	$lastId = $gate->select('SELECT CAST(id AS CHAR) AS id FROM ' . $tables->sql('bookings') . ' WHERE public_ref = ?', [hex2bin($last['reference'])])[0]['id'];
	$engine->transition($lastId, 1, 'confirmed', '1');
	$notifications = $gate->select('SELECT booking_version, event_code, state FROM ' . $tables->sql('notification_outbox') . ' WHERE booking_id=CAST(? AS UNSIGNED)', [$lastId]);
	phase2Check(count($notifications) === 1 && (int)$notifications[0]['state'] === 1 && (int)$notifications[0]['event_code'] === 1
		&& (int)$notifications[0]['booking_version'] === 2, 'Disabled confirmation did not retain the unsent acknowledgment.');
	$now = new DateTimeImmutable('2026-04-05T18:15:00Z');
	phase2Check($engine->transition($lastId, 2, 'completed', '1')['status'] === 'completed', 'Completion failed at the exact midnight end.');
	$now = new DateTimeImmutable('2030-01-01T08:00:00Z');
	$catalog->updatePolicy(['zone' => 'UTC', 'notice_minutes' => 60, 'horizon_days' => 60, 'mail_template_mask' => 15]);
	echo "B04 New York, Lord Howe and Kathmandu passed with real schedule and capacity rows on this engine.\n";

	// Use an isolated empty booking state for the competing zone change.
	$policyRace = $race([
		$call(phase2Request($service, $a, '2030-01-02T09:00:00Z'), phase2Key($now)),
		['policy', ['zone' => 'America/New_York']],
	]);
	phase2Winner($policyRace, ['slot_unavailable', 'policy_conflict']);
	if ($policyRace[0]['ok']) {
		$created = $gate->select('SELECT CAST(id AS CHAR) AS id FROM ' . $tables->sql('bookings') . ' WHERE public_ref = ?', [hex2bin($policyRace[0]['result']['reference'])])[0]['id'];
		$engine->transition($created, 1, 'cancelled', '1');
	}
	$catalog->updatePolicy(['zone' => 'UTC']);

	$request = phase2Request($service, $a, '2030-01-03T09:00:00Z');
	$key = phase2Key($now);
	$before = phase2Counts($observer, $tables);
	$same = $race([$call($request, $key, '127.0.0.10', null), $call($request, $key, '127.0.0.10', null)]);
	phase2Check($same[0]['ok'] && $same[1]['ok'], 'Same-intent workers did not both resolve.');
	$r1 = $same[0]['result'];
	$r2 = $same[1]['result'];
	phase2Check($r1['reference'] === $r2['reference'] && $r1['received_at'] === $r2['received_at'] && $r1['replayed'] !== $r2['replayed'], 'Replay receipt changed.');
	phase2Check(phase2Counts($observer, $tables) === array_map(static fn (int $a, int $b): int => $a + $b, $before, [1, 2, 1, 1, 1]), 'Same-intent race changed wrong row counts.');
	$changed = array_replace($request, ['name' => 'Changed Synthetic Name']);
	phase2Check($run($call($changed, $key, '127.0.0.10', null))['error'] === 'idempotency_mismatch', 'Changed same-key input was accepted.');
	phase2Winner($race([
		$call(phase2Request($service, $a, '2030-01-03T09:30:00Z'), phase2Key($now)),
		$call(phase2Request($service, $a, '2030-01-03T09:45:00Z'), phase2Key($now)),
	]), ['slot_unavailable']);
	$independent = $race([
		$call(phase2Request($service, $a, '2030-01-03T10:30:00Z'), phase2Key($now)),
		$call(phase2Request($service, $b, '2030-01-03T10:30:00Z'), phase2Key($now)),
	]);
	phase2Check($independent[0]['ok'] && $independent[1]['ok'], 'Independent staff reservations did not both commit.');
	echo "B01 same key, mismatch, overlapping capacity and independent staff passed.\n";

	$changes = [
		static fn (string $s, string $staff): array => ['service', $s, ['active' => false]],
		static fn (string $s, string $staff): array => ['service', $s, ['duration_minutes' => 240]],
		static fn (string $s, string $staff): array => ['staff', $staff, ['service_ids' => []]],
		static fn (string $s, string $staff): array => ['staff', $staff, ['active' => false]],
		static fn (string $s, string $staff): array => ['weekly', $staff, []],
		static fn (string $s, string $staff): array => ['override', $staff, '2030-01-04', []],
	];
	foreach ($changes as $patch) {
		$raceService = $catalog->createService(['name' => 'Synthetic Race Service', 'duration_minutes' => 30]);
		$raceStaff = $person($raceService);
		phase2Winner($race([
			$call(phase2Request($raceService, $raceStaff, '2030-01-04T09:00:00Z'), phase2Key($now)),
			$patch($raceService, $raceStaff),
		]), ['slot_unavailable', 'policy_conflict']);
	}

	$id = $gate->select('SELECT CAST(id AS CHAR) AS id FROM ' . $tables->sql('bookings') . ' WHERE public_ref = ?', [hex2bin($r1['reference'])])[0]['id'];
	$rejected = $run(['reschedule', $id, 1, $b, '2030-01-03T10:30:00Z']);
	phase2Check($rejected['error'] === 'slot_unavailable', 'Occupied move was accepted.');
	$slots = $gate->select('SELECT CAST(staff_id AS CHAR) AS staff FROM ' . $tables->sql('booking_slots') . ' WHERE booking_id = CAST(? AS UNSIGNED)', [$id]);
	phase2Check(array_column($slots, 'staff') === [$a, $a], 'Failed move did not preserve original slots.');
	phase2Winner($race([
		['reschedule', $id, 1, $b, '2030-01-03T11:00:00Z'],
		['transition', $id, 1, 'cancelled'],
	]), ['stale_version']);
	phase2Check($run(['transition', $id, 1, 'confirmed'])['error'] === 'stale_version', 'Stale admin update was accepted.');
	phase2Check($engine->create($request, $key, '127.0.0.10')['reference'] === $r1['reference'], 'Replay changed after lifecycle mutation.');
	echo "B03 competing catalog, policy, cancellation and moves passed.\n";

	$catalog->replaceOverride($a, '2030-01-05', [['start_minute' => 600, 'end_minute' => 630]]);
	$available = $engine->availability($service, $a, '2030-01-05', '127.0.0.1');
	phase2Check(array_column($available['slots'], 'start_utc') === ['2030-01-05T10:00:00Z'], 'Dated override did not replace weekly hours.');
	$catalog->replaceOverride($a, '2030-01-05', []);
	phase2Check([] === $engine->availability($service, $a, '2030-01-05', '127.0.0.1')['slots'], 'Closure exposed capacity.');
	$catalog->removeOverride($a, '2030-01-05');
	phase2Check(count($engine->availability($service, $a, '2030-01-05', '127.0.0.1')['slots']) === 11, 'Weekly availability did not recover from removed override.');

	$public = phase2Request($service, $b, '2030-01-05T09:00:00Z', 'MixedCase@Example.test');
	$catalog->updatePolicy(['create_ip_limit' => 1, 'pending_day_limit' => 1]);
	$guestKey = phase2Key($now);
	$guest = $engine->create($public, $guestKey, '127.0.0.20');
	phase2Check($engine->create($public, $guestKey, '127.0.0.20')['replayed'], 'Creation throttling blocked valid replay.');
	$target = array_replace($public, ['start_utc' => '2030-01-05T09:30:00Z']);
	phase2Check($run($call($target, phase2Key($now), '127.0.0.20', null))['error'] === 'rate_limited', 'Creation quota did not block.');
	phase2Check($run($call($target, phase2Key($now), '127.0.0.21', null))['error'] === 'policy_conflict', 'Pending cap did not block.');
	phase2Check($run($call($target, phase2Key($now), '127.0.0.21', null))['error'] === 'rate_limited', 'Guarded busy denial did not preserve its charged attempt.');
	$catalog->updatePolicy(['pending_day_limit' => 6]);
	$other = array_replace($target, ['name' => 'Other Synthetic Name', 'email' => 'mixedcase@example.test']);
	$second = $engine->create($other, phase2Key($now), '127.0.0.22');
	$contacts = $gate->select(
		'SELECT b.contact_name, b.contact_email, c.name AS grouped_name FROM ' . $tables->sql('bookings') . ' b JOIN ' . $tables->sql('customers') .
		' c ON c.id=b.customer_id WHERE b.public_ref IN (?, ?) ORDER BY b.id',
		[hex2bin($guest['reference']), hex2bin($second['reference'])]
	);
	phase2Check(array_column($contacts, 'contact_name') === ['Synthetic Visitor', 'Other Synthetic Name'] && array_column($contacts, 'grouped_name') === ['Synthetic Visitor', 'Synthetic Visitor'], 'Contact grouping overwrote a snapshot or customer.');
	$transactions->write(static function (Connection $db) use ($tables, $guest): void {
		$db->execute(
			'UPDATE ' . $tables->sql('booking_requests') . ' SET tombstone=1, fingerprint=NULL, receipt_ref=NULL, receipt_created_utc=NULL, booking_id=NULL WHERE receipt_ref=?',
			[hex2bin($guest['reference'])]
		);
	});
	phase2Check($run($call($public, $guestKey, '127.0.0.20', null))['error'] === 'replay_unavailable', 'Tombstone replay re-created or exposed a booking.');
	$now = $now->modify('+48 hours');
	phase2Check($run($call($public, $guestKey, '127.0.0.20', null))['error'] === 'replay_unavailable', 'Expired intent was accepted after cleanup.');

	$catalog->updatePolicy(['read_ip_limit' => 1]);
	$engine->availability($service, $a, '2030-01-06', '127.0.0.40');
	try {
		$engine->availability($service, $a, '2030-01-06', '::ffff:127.0.0.40');
		throw new LogicException('Mapped peer bypassed availability throttle.');
	} catch (BookingFailure $rejection) {
		phase2Check($rejection->reason === 'rate_limited', 'Unexpected availability error.');
	}
	$catalog->updatePolicy(['read_site_limit' => 1]);
	$now = $now->modify('+1 minute');
	$engine->availability($service, $a, '2030-01-06', '127.0.0.40');
	try {
		$engine->availability($service, $a, '2030-01-06', '127.0.0.41');
		throw new LogicException('Global admission did not block a distinct peer.');
	} catch (BookingFailure $rejection) {
		phase2Check($rejection->reason === 'rate_limited', 'Unexpected global admission error.');
	}

	$catalog->updatePolicy(['read_site_limit' => 600, 'create_email_limit' => 1, 'replay_ip_limit' => 1]);
	$limited = phase2Request($service, $a, '2030-01-06T09:00:00Z', 'QuotaCase@Example.test');
	$limitedKey = phase2Key($now);
	$engine->create($limited, $limitedKey, '127.0.0.43');
	phase2Check($engine->create($limited, $limitedKey, '127.0.0.43')['replayed'], 'First replay was not admitted.');
	phase2Check($run($call($limited, $limitedKey, '127.0.0.43', null))['error'] === 'rate_limited', 'Replay budget did not block a second attempt.');
	$emailCollision = array_replace($limited, ['start_utc' => '2030-01-06T09:30:00Z', 'email' => 'quotacase@example.test']);
	phase2Check($run($call($emailCollision, phase2Key($now), '127.0.0.44', null))['error'] === 'rate_limited', 'Email quota was not normalized across peers.');
	$catalog->updatePolicy(['create_site_limit' => 1]);
	$otherEmail = array_replace($emailCollision, ['email' => 'another-quota@example.test']);
	phase2Check($run($call($otherEmail, phase2Key($now), '127.0.0.45', null))['error'] === 'rate_limited', 'Site creation quota did not block a different peer and email.');
	$catalog->updatePolicy(['pending_day_limit' => 1, 'pending_site_limit' => 1]);
	phase2Check($run($call($otherEmail, phase2Key($now)))['error'] === 'policy_conflict', 'Site pending capacity did not apply to administrative creation.');

	phase2Check($engine->integrityCounts() === ['orphan_slots' => 0, 'invalid_slots' => 0, 'incomplete_active_bookings' => 0], 'Orphaned, invalid or incomplete capacity was left behind.');
	echo "B04 persisted overrides and weekly restoration passed. Admission, contact snapshots, replay TTL and tombstones passed.\n";
} finally {
	try {
		$schema->purge();
	} finally {
		$gate->close();
		$observer->close();
	}
}
