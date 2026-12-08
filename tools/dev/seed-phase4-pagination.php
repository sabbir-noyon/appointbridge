<?php
/**
 * Seed large synthetic lists in an already-owned disposable WordPress REST fixture.
 *
 * @package AppointBridge
 */

declare(strict_types=1);

use SabbirTechLabs\AppointBridge\Application\Booking\BookingStore;
use SabbirTechLabs\AppointBridge\Application\Notifications\Outbox;
use SabbirTechLabs\AppointBridge\Application\Notifications\OutboxState;
use SabbirTechLabs\AppointBridge\Infrastructure\Database\Connection;
use SabbirTechLabs\AppointBridge\Infrastructure\Database\TableNames;
use SabbirTechLabs\AppointBridge\Infrastructure\Database\Transactions;
use SabbirTechLabs\AppointBridge\Rest\AdminBookingRead;

const PAGINATION_HISTORY_EMAIL = 'pagination-history@example.test';
const PAGINATION_HISTORY_NAME = 'Pagination History Customer';
const PAGINATION_CATALOG_COUNT = 72;
const PAGINATION_CATALOG_ACTIVE = 60;
const PAGINATION_CUSTOMER_COUNT = 80;
const PAGINATION_HISTORY_COUNT = 70;
const PAGINATION_BOOKING_COUNT = 140;

$prefix = (string) getenv('AB_REST_PREFIX');
$owner = (string) getenv('AB_REST_OWNER');
$url = (string) getenv('AB_REST_URL');
$endpoint = (string) getenv('AB_REST_DB_HOST');
if (PHP_SAPI !== 'cli' || '1' !== getenv('APPOINTBRIDGE_ALLOW_FIXTURES')
	|| !preg_match('/\Aabrest_[a-f0-9]{12}_\z/D', $prefix) || !preg_match('/\A[a-f0-9]{32}\z/D', $owner)
	|| !preg_match('~\Ahttp://127\.0\.0\.1:[1-9][0-9]{0,4}\z~D', $url)
	|| !in_array($endpoint, ['127.0.0.1:18431', '127.0.0.1:18435'], true) || getenv('AB_REST_PLUGIN_DB_HOST')) {
	exit(2);
}

ini_set('display_errors', '0');
ini_set('zend.exception_ignore_args', '1');
$stage = 'ownership';
ob_start();
try {
	$site = realpath((string) getenv('AB_REST_SITE_PATH'));
	$marker = false === $site ? '' : dirname($site) . '/fixture-owner';
	if (false === $site || 'wordpress' !== basename($site) || $prefix !== basename(dirname($site))
		|| !is_file($site . '/wp-load.php') || !is_file($marker) || is_link($marker)
		|| !hash_equals($prefix . $owner, (string) file_get_contents($marker))) {
		throw new RuntimeException('Fixture owner mismatch.');
	}

	$stage = 'WordPress fixture admission';
	require $site . '/wp-load.php';
	if ('local' !== wp_get_environment_type() || !is_blog_installed() || $prefix !== $GLOBALS['wpdb']->prefix
		|| 'appointbridge_dev' !== DB_NAME || 'appointbridge_dev' !== DB_USER || $endpoint !== DB_HOST
		|| $url !== home_url() || !defined('DISABLE_WP_CRON') || true !== DISABLE_WP_CRON
		|| !in_array('appointbridge/appointbridge.php', get_option('active_plugins', []), true)) {
		throw new RuntimeException('WordPress fixture configuration mismatch.');
	}

	$stage = 'guarded synthetic seed';
	$db = Connection::fromWordPress();
	try {
		$tables = new TableNames($prefix);
		$transactions = new Transactions($db, $tables);
		$manifest = $transactions->write(static fn (Connection $session) => seedPagination($session, $tables));
		$stage = 'numeric seek verification';
		$transactions->read(static function (Connection $session) use ($tables, $manifest): void {
			$read = new AdminBookingRead($session, $tables);
			$first = (int) $manifest['first_booking_id'];
			$page = $read->bookings(['cursor' => (string) ($first - 1), 'per_page' => 50]);
			$next = $read->bookings(['cursor' => $page['next_cursor'], 'per_page' => 50]);
			if (array_map('strval', range($first, $first + 99)) !== array_column(array_merge($page['items'], $next['items']), 'id')) {
				throw new RuntimeException('Unexpected booking order.');
			}
		});
		verifyPaginationNotifications(new Outbox($transactions, $tables), (int) $manifest['first_booking_id']);
	} finally {
		$db->close();
	}
	ob_end_clean();
	echo json_encode($manifest, JSON_THROW_ON_ERROR), PHP_EOL;
} catch (Throwable) {
	if (ob_get_level() > 0) {
		ob_end_clean();
	}
	fwrite(STDERR, "Phase 4 pagination seed failed at $stage.\n");
	exit(1);
}

function seedPagination(Connection $db, TableNames $tables): array {
	if ($db->select('SELECT id FROM ' . $tables->sql('customers') . ' WHERE email_key = ?', [PAGINATION_HISTORY_EMAIL])) {
		throw new RuntimeException('Pagination data already exists.');
	}
	$base = [];
	foreach (['services', 'staff', 'customers', 'bookings'] as $suffix) {
		$base[$suffix] = (int) $db->select('SELECT COALESCE(MAX(id), 0) AS last_id FROM ' . $tables->sql($suffix))[0]['last_id'];
		// Expected setup can contain a small baseline from the ordinary REST checks.
		if ($base[$suffix] > 10000) {
			throw new RuntimeException('Unexpected fixture size.');
		}
	}
	$now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
	$stamp = $now->format('Y-m-d H:i:s');
	$services = $staff = $assignments = $hours = $customers = $bookings = $events = $jobs = [];
	for ($index = 1; $index <= PAGINATION_CATALOG_COUNT; ++$index) {
		$label = sprintf('%03d', $index);
		$active = (int) ($index <= PAGINATION_CATALOG_ACTIVE);
		$service = $base['services'] + $index;
		$person = $base['staff'] + $index;
		$services[] = [$service, "Pagination Service $label", 'Synthetic catalog entry.', 30, $active, $stamp, $stamp];
		$staff[] = [$person, "Pagination Staff $label", $active, $stamp, $stamp];
		$assignments[] = [$person, $service];
		for ($weekday = 1; $weekday <= 5; ++$weekday) {
			$hours[] = [$person, $weekday, 540, 1020];
		}
	}
	for ($index = 1; $index <= PAGINATION_CUSTOMER_COUNT; ++$index) {
		$label = sprintf('%03d', $index);
		$name = 1 === $index ? PAGINATION_HISTORY_NAME : "Pagination Customer $label";
		$email = 1 === $index ? PAGINATION_HISTORY_EMAIL : "pagination-customer-$label@example.test";
		$customers[] = [$base['customers'] + $index, $name, $email, $email, 1, $stamp, $stamp];
	}
	for ($index = 1; $index <= PAGINATION_BOOKING_COUNT; ++$index) {
		$booking = $base['bookings'] + $index;
		$catalog = ($index - 1) % PAGINATION_CATALOG_COUNT;
		$history = $index <= PAGINATION_HISTORY_COUNT;
		[$customer, $name, $email] = $customers[$history ? 0 : $index - PAGINATION_HISTORY_COUNT];
		[$service, $serviceName] = $services[$catalog];
		[$person, $staffName] = $staff[$catalog];
		$daysAgo = 1 + ($index - 1) % 28;
		$start = $now->modify("-$daysAgo days")->setTime(9 + $index % 8, 0);
		$end = $start->modify('+30 minutes')->format('Y-m-d H:i:s');
		$created = $start->modify('-1 day')->format('Y-m-d H:i:s');
		$status = $history ? BookingStore::COMPLETED : ($index % 2 ? BookingStore::CANCELLED : BookingStore::NO_SHOW);
		$event = match ($status) {
			BookingStore::COMPLETED => BookingStore::COMPLETED_EVENT,
			BookingStore::CANCELLED => BookingStore::CANCELLED_EVENT,
			BookingStore::NO_SHOW => BookingStore::NO_SHOW_EVENT,
		};
		$reference = random_bytes(16);
		$bookings[] = [
			$booking, $reference, $customer, $service, $person, $start->format('Y-m-d H:i:s'), $end, 'UTC', 0, $serviceName,
			$staffName, 30, $status, 2, 1, $name, $email, $email, 1, $created, $end, $created, $end,
		];
		$events[] = [$booking, 1, BookingStore::CREATED, 1, null, BookingStore::PENDING, $created];
		$events[] = [$booking, 2, $event, 2, BookingStore::PENDING, $status, $end];
		$state = $history ? OutboxState::Suppressed : match ($index % 4) {
			0 => OutboxState::Accepted,
			1 => OutboxState::Failed,
			2 => OutboxState::Retired,
			3 => OutboxState::Queued,
		};
		$queued = OutboxState::Queued === $state;
		$attempts = in_array($state, [OutboxState::Accepted, OutboxState::Failed, OutboxState::Retired], true) ? 1 : 0;
		$error = OutboxState::Failed === $state ? 1 : null;
		$jobs[] = [
			$booking, 1, BookingStore::CREATED, 1, 1, $state->value, $attempts,
			$queued ? $now->modify('+7 days')->format('Y-m-d H:i:s') : null, $error, $created, $end, $queued ? null : $end,
		];
	}

	insertPagination($db, $tables, 'services', ['id', 'name', 'description', 'duration_minutes', 'active', 'created_utc', 'updated_utc'], $services);
	insertPagination($db, $tables, 'staff', ['id', 'name', 'active', 'created_utc', 'updated_utc'], $staff);
	insertPagination($db, $tables, 'staff_services', ['staff_id', 'service_id'], $assignments);
	insertPagination($db, $tables, 'working_hours', ['staff_id', 'weekday', 'start_minute', 'end_minute'], $hours);
	insertPagination($db, $tables, 'customers', ['id', 'name', 'email', 'email_key', 'version', 'created_utc', 'updated_utc'], $customers);
	insertPagination($db, $tables, 'bookings', [
		'id', 'public_ref', 'customer_id', 'service_id', 'staff_id', 'start_utc', 'end_utc', 'zone', 'offset_seconds', 'service_name',
		'staff_name', 'duration_minutes', 'status', 'version', 'contact_revision', 'contact_name', 'contact_email', 'contact_email_key',
		'privacy_notice_version', 'acknowledged_utc', 'terminal_utc', 'created_utc', 'updated_utc',
	], $bookings);
	insertPagination($db, $tables, 'booking_events', ['booking_id', 'booking_version', 'event_code', 'actor_type', 'old_status', 'new_status', 'created_utc'], $events);
	insertPagination($db, $tables, 'notification_outbox', [
		'booking_id', 'booking_version', 'event_code', 'contact_revision', 'revision', 'state', 'attempts', 'next_attempt_utc',
		'last_error_code', 'created_utc', 'updated_utc', 'resolved_utc',
	], $jobs);

	return [
		'first_booking_id' => (string) $bookings[0][0],
		'history_customer_id' => (string) $customers[0][0],
		'history_customer_email' => PAGINATION_HISTORY_EMAIL,
		'history_customer_name' => PAGINATION_HISTORY_NAME,
		'history_count' => PAGINATION_HISTORY_COUNT,
		'bookings' => count($bookings),
		'customers' => count($customers),
		'services' => count($services),
		'staff' => count($staff),
		'notification_jobs' => count($jobs),
		'suppressed_jobs' => PAGINATION_HISTORY_COUNT,
		'active_services' => PAGINATION_CATALOG_ACTIVE,
		'active_staff' => PAGINATION_CATALOG_ACTIVE,
		'inactive_services' => PAGINATION_CATALOG_COUNT - PAGINATION_CATALOG_ACTIVE,
		'inactive_staff' => PAGINATION_CATALOG_COUNT - PAGINATION_CATALOG_ACTIVE,
	];
}

function verifyPaginationNotifications(Outbox $outbox, int $firstBooking): void {
	$cursor = '0';
	$observed = [];
	do {
		$page = $outbox->page($cursor, 50);
		foreach ($page['items'] as $item) {
			if ((int) $item['id'] <= (int) $cursor) {
				throw new RuntimeException('Unexpected notification order.');
			}
			$cursor = $item['id'];
			if ((int) $item['booking_id'] >= $firstBooking) {
				$observed[] = $item['booking_id'];
			}
		}
	} while (null !== $page['next_cursor'] && count($observed) <= PAGINATION_BOOKING_COUNT);
	if (array_map('strval', range($firstBooking, $firstBooking + PAGINATION_BOOKING_COUNT - 1)) !== $observed) {
		throw new RuntimeException('Unexpected seeded notification sequence.');
	}
}

function insertPagination(Connection $db, TableNames $tables, string $suffix, array $columns, array $rows): void {
	$row = '(' . implode(', ', array_fill(0, count($columns), '?')) . ')';
	$insert = 'INSERT INTO ' . $tables->sql($suffix) . ' (' . implode(', ', $columns) . ') VALUES ';
	foreach (array_chunk($rows, 70) as $chunk) {
		$sql = $insert . implode(', ', array_fill(0, count($chunk), $row));
		if (count($chunk) !== $db->execute($sql, array_merge(...$chunk))) {
			throw new RuntimeException('Incomplete fixture row insert.');
		}
	}
}
