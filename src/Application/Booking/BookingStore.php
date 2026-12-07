<?php
/**
 * SQL operations used inside booking transactions.
 *
 * @package AppointBridge
 */

declare(strict_types=1);

namespace SabbirTechLabs\AppointBridge\Application\Booking;

use SabbirTechLabs\AppointBridge\Domain\Scheduling\Calendar;
use SabbirTechLabs\AppointBridge\Infrastructure\Database\Connection;
use SabbirTechLabs\AppointBridge\Infrastructure\Database\DatabaseException;
use SabbirTechLabs\AppointBridge\Infrastructure\Database\TableNames;

final class BookingStore {
	public const PENDING   = 1;
	public const CONFIRMED = 2;
	public const CANCELLED = 3;
	public const COMPLETED = 4;
	public const NO_SHOW   = 5;

	public const CREATED         = 1;
	public const CONFIRMED_EVENT = 2;
	public const CANCELLED_EVENT = 3;
	public const COMPLETED_EVENT = 4;
	public const NO_SHOW_EVENT   = 5;
	public const RESCHEDULED     = 6;
	public const CONTACT_CHANGED = 7;

	public function __construct( private readonly TableNames $tables ) {}

	public function table( string $suffix ): string {
		return $this->tables->sql( $suffix );
	}

	public function policy( Connection $db ): array {
		$rows = $db->select( 'SELECT * FROM ' . $this->table( 'mutation_guard' ) . ' WHERE id = 1' );
		if ( 1 !== count( $rows ) || 32 !== strlen( $rows[0]['hmac_key'] ) ) {
			throw new BookingFailure( 'temporarily_unavailable' );
		}
		return $rows[0];
	}

	public function assignment( Connection $db, string $service, string $staff ): array {
		$row = $db->select(
			'SELECT s.name AS service_name, s.duration_minutes, a.name AS staff_name FROM ' . $this->table( 'staff_services' ) .
			' link JOIN ' . $this->table( 'services' ) . ' s ON s.id = link.service_id JOIN ' . $this->table( 'staff' ) .
			' a ON a.id = link.staff_id WHERE link.service_id = CAST(? AS UNSIGNED) AND link.staff_id = CAST(? AS UNSIGNED) AND s.active = 1 AND a.active = 1',
			array( $service, $staff )
		);
		return $row[0] ?? throw new BookingFailure( 'slot_unavailable' );
	}

	public function windows( Connection $db, string $staff, string $day ): array {
		$weekday  = (int) Calendar::date( $day )->format( 'N' );
		$override = $db->select(
			'SELECT mode FROM ' . $this->table( 'schedule_overrides' ) . ' WHERE staff_id = CAST(? AS UNSIGNED) AND local_date = ?',
			array( $staff, $day )
		);

		if ( $override ) {
			if ( 2 !== (int) $override[0]['mode'] ) {
				return array();
			}
			return $db->select(
				'SELECT start_minute, end_minute FROM ' . $this->table( 'override_windows' ) .
				' WHERE staff_id = CAST(? AS UNSIGNED) AND local_date = ? ORDER BY start_minute',
				array( $staff, $day )
			);
		}

		return $db->select(
			'SELECT start_minute, end_minute FROM ' . $this->table( 'working_hours' ) .
			' WHERE staff_id = CAST(? AS UNSIGNED) AND weekday = ? ORDER BY start_minute',
			array( $staff, $weekday )
		);
	}

	public function customer( Connection $db, #[\SensitiveParameter] array $input, string $now ): string {
		$table    = $this->table( 'customers' );
		$existing = $db->select( 'SELECT CAST(id AS CHAR) AS id FROM ' . $table . ' WHERE email_key = ?', array( $input['email_key'] ) );
		if ( $existing ) {
			return $existing[0]['id'];
		}

		$db->execute(
			'INSERT INTO ' . $table . ' (name, email, email_key, phone, version, created_utc, updated_utc) VALUES (?, ?, ?, ?, 1, ?, ?)',
			array( $input['name'], $input['email'], $input['email_key'], $input['phone'], $now, $now )
		);
		return $this->lastId( $db );
	}

	public function lastId( Connection $db ): string {
		return $db->select( 'SELECT CAST(LAST_INSERT_ID() AS CHAR) AS id' )[0]['id'];
	}

	public function reserve( Connection $db, string $booking, string $staff, array $interval ): void {
		$table = $this->table( 'booking_slots' );
		$end   = BookingInput::instant( $interval['end_utc'] )->getTimestamp();
		$start = BookingInput::instant( $interval['start_utc'] )->getTimestamp();
		for ( $slot = $start; $slot < $end; $slot += 900 ) {
			try {
				$db->execute(
					'INSERT INTO ' . $table . ' (staff_id, slot_start_utc, booking_id) VALUES (?, ?, ?)',
					array( $staff, gmdate( 'Y-m-d H:i:s', $slot ), $booking )
				);
			} catch ( DatabaseException $error ) {
				// The slot table has a single unique key, (staff_id, slot_start_utc).
				if ( 1062 === $error->getCode() ) {
					throw new BookingFailure( 'slot_unavailable' );
				}
				throw $error;
			}
		}
	}

	public function release( Connection $db, string $booking ): void {
		$db->execute( 'DELETE FROM ' . $this->table( 'booking_slots' ) . ' WHERE booking_id = CAST(? AS UNSIGNED)', array( $booking ) );
	}

	public function booking( Connection $db, string $id, int $version ): array {
		$rows = $db->select(
			'SELECT CAST(staff_id AS CHAR) AS staff_id, CAST(service_id AS CHAR) AS service_id, duration_minutes, status, version, contact_revision, start_utc, end_utc FROM ' . $this->table( 'bookings' ) .
			' WHERE id = CAST(? AS UNSIGNED)',
			array( $id )
		);
		if ( ! $rows ) {
			throw new BookingFailure( 'not_found' );
		}
		if ( $version !== (int) $rows[0]['version'] ) {
			throw new BookingFailure( 'stale_version' );
		}
		return $rows[0];
	}

	public function pendingCap( Connection $db, string $staff, string $localDay, \DateTimeImmutable $now, #[\SensitiveParameter] array $policy, ?string $exclude = null ): void {
		$table     = $this->table( 'bookings' );
		$condition = ' WHERE status = 1 AND start_utc > ?' . ( null === $exclude ? '' : ' AND id <> CAST(? AS UNSIGNED)' );
		$params    = array( $now->format( 'Y-m-d H:i:s' ) );
		if ( null !== $exclude ) {
			$params[] = $exclude;
		}
		$count = $db->select( 'SELECT COUNT(*) AS total FROM ' . $table . $condition, $params )[0]['total'];
		if ( (int) $count >= (int) $policy['pending_site_limit'] ) {
			throw new BookingFailure( 'policy_conflict' );
		}

		$utcDay = Calendar::date( $localDay );
		$zone   = Calendar::zone( $policy['zone'] );
		$starts = $db->select(
			'SELECT start_utc FROM ' . $table . $condition . ' AND staff_id = CAST(? AS UNSIGNED) AND start_utc >= ? AND start_utc < ?',
			array_merge( $params, array( $staff, $utcDay->modify( '-1 day' )->format( 'Y-m-d H:i:s' ), $utcDay->modify( '+2 days' )->format( 'Y-m-d H:i:s' ) ) )
		);
		$daily  = 0;
		foreach ( $starts as $start ) {
			$day = ( new \DateTimeImmutable( $start['start_utc'], new \DateTimeZone( 'UTC' ) ) )->setTimezone( $zone )->format( 'Y-m-d' );
			if ( $localDay === $day ) {
				++$daily;
			}
		}
		if ( $daily >= (int) $policy['pending_day_limit'] ) {
			throw new BookingFailure( 'policy_conflict' );
		}
	}

	public function integrityCounts( Connection $db, string $now ): array {
		$slots      = $this->table( 'booking_slots' );
		$bookings   = $this->table( 'bookings' );
		$wrong      = $db->select(
			'SELECT COALESCE(SUM(b.id IS NULL), 0) AS orphan_slots, COALESCE(SUM(b.id IS NOT NULL AND (' .
			' b.status NOT IN (1, 2) OR b.staff_id <> s.staff_id OR s.slot_start_utc < b.start_utc OR s.slot_start_utc >= b.end_utc' .
			' OR SECOND(s.slot_start_utc) <> 0 OR MOD(MINUTE(s.slot_start_utc), 15) <> 0)), 0) AS invalid_slots' .
			' FROM ' . $slots . ' s LEFT JOIN ' . $bookings . ' b ON b.id = s.booking_id'
		)[0];
		$incomplete = $db->select(
			'SELECT COUNT(*) AS total FROM (SELECT b.id FROM ' . $bookings . ' b LEFT JOIN ' . $slots . ' s ON b.id = s.booking_id' .
			' WHERE b.status IN (1, 2) AND b.end_utc > ? GROUP BY b.id, b.duration_minutes HAVING COUNT(s.booking_id) * 15 <> b.duration_minutes) bad',
			array( $now )
		)[0]['total'];
		return array(
			'orphan_slots'               => (int) $wrong['orphan_slots'],
			'invalid_slots'              => (int) $wrong['invalid_slots'],
			'incomplete_active_bookings' => (int) $incomplete,
		);
	}

	public function record(
		Connection $db,
		string $booking,
		int $version,
		int $event,
		?string $actor,
		?int $from,
		int $to,
		?int $reason,
		int $contactRevision,
		int $mailMask,
		string $now
	): void {
		$db->execute(
			'INSERT INTO ' . $this->table( 'booking_events' ) . ' (booking_id, booking_version, event_code, actor_type, actor_id, old_status, new_status, reason_code, created_utc) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
			array( $booking, $version, $event, null === $actor ? 1 : 2, $actor, $from, $to, $reason, $now )
		);

		$outbox = $this->table( 'notification_outbox' );
		if ( self::CONFIRMED_EVENT === $event && 0 === ( $mailMask & 2 ) ) {
			// No confirmation message replaces an unsent receipt when confirmation mail is disabled.
			$db->execute(
				'UPDATE ' . $outbox . ' SET booking_version = ?, revision = revision + 1, state = 1, lease_token = NULL, lease_expires_utc = NULL, updated_utc = ?' .
				' WHERE booking_id = CAST(? AS UNSIGNED) AND booking_version = ? AND event_code = ? AND state IN (1, 2)',
				array( $version, $now, $booking, $version - 1, self::CREATED )
			);
		}
		if ( null !== $from ) {
			// Suppress queued or leased but unarmed jobs. Never invalidate an armed transport.
			$db->execute(
				'UPDATE ' . $outbox . ' SET state = 4, revision = revision + 1, lease_token = NULL, lease_expires_utc = NULL, next_attempt_utc = NULL, resolved_utc = ?, updated_utc = ?' .
				' WHERE booking_id = CAST(? AS UNSIGNED) AND state IN (1, 2) AND booking_version < ?',
				array( $now, $now, $booking, $version )
			);
		}

		$flag = match ( $event ) {
			self::CREATED => 1,
			self::CONFIRMED_EVENT => 2,
			self::CANCELLED_EVENT => 4,
			self::RESCHEDULED => 8,
			default => 0,
		};
		if ( $mailMask & $flag ) {
			$db->execute(
				'INSERT INTO ' . $outbox . ' (booking_id, booking_version, event_code, contact_revision, revision, state, attempts, next_attempt_utc, created_utc, updated_utc)' .
				' VALUES (?, ?, ?, ?, 1, 1, 0, ?, ?, ?)',
				array( $booking, $version, $event, $contactRevision, $now, $now, $now )
			);
		}
	}
}
