<?php
/**
 * Focused B05 verification in the synthetic Phase 4 fixture namespace.
 *
 * @package AppointBridge
 */

declare(strict_types=1);

use SabbirTechLabs\AppointBridge\Application\Booking\Admission;
use SabbirTechLabs\AppointBridge\Application\Booking\BookingStore;
use SabbirTechLabs\AppointBridge\Infrastructure\Database\Connection;
use SabbirTechLabs\AppointBridge\Infrastructure\Database\TableNames;
use SabbirTechLabs\AppointBridge\Infrastructure\Database\Transactions;
use SabbirTechLabs\AppointBridge\Rest\AdminBookingRead;

/** Exercise guarded fixed-window accounting and bounded cleanup on the fixture only. */
function phase4Abuse(TableNames $tables, Transactions $transactions, DateTimeImmutable $clock): void {
	$admission = new Admission($tables);
	$boundary = intdiv($clock->getTimestamp(), 60) * 60 + 60;
	$cleanup = $transactions->write(
		static function (Connection $db) use ($tables, $admission, $boundary): array {
			$policy = (new BookingStore($tables))->policy($db);
			$policy['read_site_limit'] = 2;
			$policy['read_ip_limit'] = 2;
			$cutoff = gmdate('Y-m-d H:i:s', $boundary);
			$expired = static fn (string $suffix): int => (int) $db->select(
				'SELECT COUNT(*) AS total FROM ' . $tables->sql($suffix) . ' WHERE expires_utc <= ?',
				[$cutoff]
			)[0]['total'];
			$counts = static fn () => [$expired('rate_counters'), $expired('booking_requests')];
			phase4Require([700, 700] === $counts(), 'expiry fixture count');
			$duration = [];
			foreach ([200, 0] as $remaining) {
				$start = hrtime(true);
				$admission->prune($db, $boundary);
				$duration[] = (hrtime(true) - $start) / 1_000_000;
				phase4Require([$remaining, $remaining] === $counts(), 'expiry cleanup must respect the 500-row cap per table');
			}
			foreach (['rate_counters', 'booking_requests'] as $suffix) {
				$live = $db->select('SELECT COUNT(*) AS total FROM ' . $tables->sql($suffix))[0]['total'];
				phase4Require(300 === (int) $live, 'cleanup removed an unexpired row');
			}

			$peer = '192.0.2.10';
			foreach ([true, true, false] as $expected) {
				phase4Require($expected === $admission->availability($db, $boundary - 1, $policy, $peer), 'incorrect per-peer boundary burst');
			}
			phase4Require($admission->availability($db, $boundary, $policy, $peer), 'per-peer quota did not reset at boundary');
			foreach ([true, true, false] as $expected) {
				phase4Require($expected === $admission->coarse($db, $boundary - 1, $policy), 'incorrect site boundary burst');
			}
			phase4Require($admission->coarse($db, $boundary, $policy), 'site quota did not reset at boundary');
			phase4Require([0, 0] === $counts(), 'coarse admission did not prune the prior window');
			return $duration;
		}
	);
	printf("B05 fixed-window bursts and exact rollover passed. Cleanup removed 500 then 200 per table (%.3fms and %.3fms inside the guard).\n", ...$cleanup);

	$stale = $clock->modify('-2 days')->format('Y-m-d H:i:s');
	$fresh = $clock->modify('-2 hours')->format('Y-m-d H:i:s');
	$overdue = $clock->modify('-1 hour')->setTime((int) $clock->modify('-1 hour')->format('H'), 0);
	$transactions->write(
		static function (Connection $db) use ($tables, $stale, $fresh, $overdue): void {
			$bookings = $tables->sql('bookings');
			$db->execute('UPDATE ' . $bookings . ' SET created_utc = ? WHERE id = 751', [$stale]);
			foreach ([760 => $fresh, 769 => $stale] as $id => $created) {
				$start = $overdue->format('Y-m-d H:i:s');
				$half = $overdue->modify('+15 minutes')->format('Y-m-d H:i:s');
				$end = $overdue->modify('+30 minutes')->format('Y-m-d H:i:s');
				$db->execute('UPDATE ' . $bookings . ' SET created_utc = ?, start_utc = ?, end_utc = ? WHERE id = ?', [$created, $start, $end, $id]);
				$db->execute('DELETE FROM ' . $tables->sql('booking_slots') . ' WHERE booking_id = ?', [$id]);
				phase4Insert($db, $tables, 'booking_slots', ['staff_id', 'slot_start_utc', 'booking_id'], [
					[1 + ($id - 1) % 8, $start, $id],
					[1 + ($id - 1) % 8, $half, $id],
				]);
			}
		}
	);
	$transactions->read(
		static function (Connection $db) use ($tables): void {
			$read = new AdminBookingRead($db, $tables);
			$items = static fn (string $filter): array => $read->bookings(['pending' => $filter])['items'];
			$stale = $items('stale');
			$overdue = $items('overdue');
			phase4Require(['751', '769'] === array_column($stale, 'id'), 'stale filter incorrect');
			phase4Require(['760', '769'] === array_column($overdue, 'id'), 'overdue filter incorrect');
			foreach (array_merge($stale, $overdue) as $item) {
				phase4Require('pending' === $item['status'] && isset($item['pending_age_minutes']), 'pending status or age missing');
				phase4Require([] === array_intersect(['contact', 'email', 'phone', 'customer_id'], array_keys($item)), 'pending projection discloses contact');
			}
		}
	);
	fwrite(STDOUT, "B05 distinct stale/overdue filters, overlapping result and redacted pending projection passed.\n");
}
