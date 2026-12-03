<?php
/**
 * Authority for catalog, schedule and booking policy mutations.
 *
 * @package AppointBridge
 */

declare(strict_types=1);

namespace SabbirTechLabs\AppointBridge\Application\Catalog;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use SabbirTechLabs\AppointBridge\Domain\Scheduling\Calendar;
use SabbirTechLabs\AppointBridge\Infrastructure\Database\Connection;
use SabbirTechLabs\AppointBridge\Infrastructure\Database\TableNames;
use SabbirTechLabs\AppointBridge\Infrastructure\Database\Transactions;

final class Catalog {

	private const PROTECTED = 'status IN (1, 2) AND end_utc > ?';
	private const SQL_TIME  = 'Y-m-d H:i:s';
	private const UTC_TIME  = 'Y-m-d\TH:i:s\Z';
	private const CLOSED    = 1;
	private const REPLACE   = 2;

	public function __construct(
		private readonly Transactions $transactions,
		private readonly TableNames $tables,
		private readonly ?Closure $clock = null
	) {}

	public function createService( array $fields ): string {
		$fields = CatalogInput::service( $fields );
		if ( ! isset( $fields['name'], $fields['duration_minutes'] ) ) {
			throw CatalogException::invalidInput();
		}

		return $this->transactions->write(
			function ( Connection $connection ) use ( $fields ): string {
				$now = $this->now();
				$connection->execute(
					'INSERT INTO ' . $this->tables->sql( 'services' ) .
					' (name, description, display_price, duration_minutes, active, created_utc, updated_utc)' .
					' VALUES (?, ?, ?, ?, ?, ?, ?)',
					array( $fields['name'], $fields['description'] ?? '', $fields['display_price'] ?? null, $fields['duration_minutes'], $fields['active'] ?? 1, $now, $now )
				);
				return $this->lastId( $connection );
			}
		);
	}

	public function updateService( int|string $id, array $patch ): void {
		$id    = CatalogInput::id( $id );
		$patch = CatalogInput::service( $patch );

		$this->transactions->write(
			function ( Connection $connection ) use ( $id, $patch ): void {
				$now             = $this->now();
				$current         = $this->requireRow( $connection, 'services', $id, 'duration_minutes' );
				$changesCapacity = 0 === ( $patch['active'] ?? 1 ) ||
					( isset( $patch['duration_minutes'] ) && (int) $current['duration_minutes'] !== $patch['duration_minutes'] );
				if ( $changesCapacity && $this->hasProtected( $connection, $now, 'service_id = CAST(? AS UNSIGNED)', array( $id ) ) ) {
					throw CatalogException::policyConflict();
				}
				$this->updateRow( $connection, 'services', $id, $patch + array( 'updated_utc' => $now ) );
			}
		);
	}

	public function createStaff( array $fields ): string {
		$fields = CatalogInput::staff( $fields );
		if ( ! isset( $fields['name'] ) ) {
			throw CatalogException::invalidInput();
		}

		return $this->transactions->write(
			function ( Connection $connection ) use ( $fields ): string {
				$now         = $this->now();
				$assignments = $fields['service_ids'] ?? array();
				$this->requireServices( $connection, $assignments );
				$connection->execute(
					'INSERT INTO ' . $this->tables->sql( 'staff' ) . ' (name, active, created_utc, updated_utc) VALUES (?, ?, ?, ?)',
					array( $fields['name'], $fields['active'] ?? 1, $now, $now )
				);
				$id = $this->lastId( $connection );
				$this->replaceAssignments( $connection, $id, $assignments );
				return $id;
			}
		);
	}

	public function updateStaff( int|string $id, array $patch ): void {
		$id    = CatalogInput::id( $id );
		$patch = CatalogInput::staff( $patch );

		$this->transactions->write(
			function ( Connection $connection ) use ( $id, $patch ): void {
				$now = $this->now();
				$this->requireRow( $connection, 'staff', $id );
				$predicate   = 'staff_id = CAST(? AS UNSIGNED)';
				$values      = array( $id );
				$assignments = $patch['service_ids'] ?? null;
				$deactivates = 0 === ( $patch['active'] ?? 1 );

				$this->requireServices( $connection, $assignments ?? array() );
				if ( ! $deactivates && $assignments ) {
					$predicate .= ' AND service_id NOT IN (' . self::idPlaceholders( $assignments ) . ')';
					$values     = array_merge( $values, $assignments );
				}
				if ( ( $deactivates || null !== $assignments ) && $this->hasProtected( $connection, $now, $predicate, $values ) ) {
					throw CatalogException::policyConflict();
				}

				if ( null !== $assignments ) {
					$this->replaceAssignments( $connection, $id, $assignments );
					unset( $patch['service_ids'] );
				}
				$this->updateRow( $connection, 'staff', $id, $patch + array( 'updated_utc' => $now ) );
			}
		);
	}

	/** Replace the weekly schedule. Omitted ISO weekdays have no working hours. */
	public function replaceWeekly( int|string $staffId, array $week ): void {
		$staffId = CatalogInput::id( $staffId );
		$week    = CatalogInput::weekly( $week );

		$this->transactions->write(
			function ( Connection $connection ) use ( $staffId, $week ): void {
				$now = $this->now();
				$this->requireRow( $connection, 'staff', $staffId );
				$table = $this->tables->sql( 'working_hours' );
				$connection->execute( 'DELETE FROM ' . $table . ' WHERE staff_id = CAST(? AS UNSIGNED)', array( $staffId ) );
				$this->insertWindows( $connection, $staffId, 'working_hours', 'weekday', $week );
				$this->assertSchedule( $connection, $staffId, $now, null );
			}
		);
	}

	/** An empty replacement closes the date. */
	public function replaceOverride( int|string $staffId, string $date, array $windows ): void {
		$this->writeOverride( CatalogInput::id( $staffId ), $date, CatalogInput::windows( $windows ) );
	}

	/** Removing an override restores the weekly schedule for that date. */
	public function removeOverride( int|string $staffId, string $date ): void {
		$this->writeOverride( CatalogInput::id( $staffId ), $date, null );
	}

	public function updatePolicy( array $patch ): void {
		$patch = CatalogInput::policy( $patch );

		$this->transactions->write(
			function ( Connection $connection ) use ( $patch ): void {
				$now     = $this->now();
				$current = $this->requireRow( $connection, 'mutation_guard', '1', 'zone, pending_day_limit, pending_site_limit, privacy_notice_version' );
				if ( isset( $patch['zone'] ) && $current['zone'] !== $patch['zone'] && $this->hasProtected( $connection, $now ) ) {
					throw CatalogException::policyConflict();
				}

				$dayLimit  = $patch['pending_day_limit'] ?? (int) $current['pending_day_limit'];
				$siteLimit = $patch['pending_site_limit'] ?? (int) $current['pending_site_limit'];
				if ( $dayLimit > $siteLimit
					|| ( isset( $patch['privacy_notice_version'] ) && $patch['privacy_notice_version'] < (int) $current['privacy_notice_version'] )
				) {
					throw CatalogException::invalidInput();
				}
				$this->updateRow( $connection, 'mutation_guard', '1', $patch );
			}
		);
	}

	private function writeOverride( string $staffId, string $date, ?array $windows ): void {
		CatalogInput::requireDate( $date );

		$this->transactions->write(
			function ( Connection $connection ) use ( $staffId, $date, $windows ): void {
				$now = $this->now();
				$this->requireRow( $connection, 'staff', $staffId );
				$header = $this->tables->sql( 'schedule_overrides' );
				$detail = $this->tables->sql( 'override_windows' );
				$where  = ' WHERE staff_id = CAST(? AS UNSIGNED) AND local_date = ?';
				$connection->execute( 'DELETE FROM ' . $detail . $where, array( $staffId, $date ) );
				$connection->execute( 'DELETE FROM ' . $header . $where, array( $staffId, $date ) );

				if ( null !== $windows ) {
					$connection->execute(
						'INSERT INTO ' . $header . ' (staff_id, local_date, mode) VALUES (CAST(? AS UNSIGNED), ?, ?)',
						array( $staffId, $date, $windows ? self::REPLACE : self::CLOSED )
					);
					$this->insertWindows( $connection, $staffId, 'override_windows', 'local_date', array( $date => $windows ) );
				}
				$this->assertSchedule( $connection, $staffId, $now, $date );
			}
		);
	}

	private function insertWindows( Connection $connection, string $staffId, string $table, string $periodColumn, array $schedule ): void {
		$values       = array();
		$placeholders = array();
		foreach ( $schedule as $period => $windows ) {
			foreach ( $windows as $window ) {
				$placeholders[] = '(CAST(? AS UNSIGNED), ?, ?, ?)';
				array_push( $values, $staffId, $period, $window['start_minute'], $window['end_minute'] );
			}
		}
		if ( $placeholders ) {
			$connection->execute(
				'INSERT INTO ' . $this->tables->sql( $table ) . ' (staff_id, ' . $periodColumn . ', start_minute, end_minute)' .
				' VALUES ' . implode( ', ', $placeholders ),
				$values
			);
		}
	}

	/** Validate the proposed effective schedule before committing its replacement. */
	private function assertSchedule( Connection $connection, string $staffId, string $now, ?string $localDate ): void {
		$zoneName = $this->requireRow( $connection, 'mutation_guard', '1', 'zone' )['zone'];
		$zone     = Calendar::zone( $zoneName );
		$utc      = new DateTimeZone( 'UTC' );
		$filter   = '';
		$values   = array( $staffId, $now );
		if ( null !== $localDate ) {
			// Broad UTC boundaries cover every zone offset. The PHP date filter is exact.
			$day    = Calendar::date( $localDate );
			$filter = ' AND start_utc >= ? AND start_utc < ?';
			$values = array_merge(
				$values,
				array( $day->modify( '-1 day' )->format( self::SQL_TIME ), $day->modify( '+2 days' )->format( self::SQL_TIME ) )
			);
		}
		$bookings = $connection->select(
			'SELECT start_utc, end_utc, duration_minutes, offset_seconds FROM ' . $this->tables->sql( 'bookings' ) .
			' WHERE staff_id = CAST(? AS UNSIGNED) AND ' . self::PROTECTED . $filter . ' ORDER BY start_utc, id',
			$values
		);
		$days     = array();
		foreach ( $bookings as $booking ) {
			$start = new DateTimeImmutable( $booking['start_utc'], $utc );
			$date  = $start->setTimezone( $zone )->format( 'Y-m-d' );
			if ( null === $localDate || $localDate === $date ) {
				$booking['start_utc'] = $start->format( self::UTC_TIME );
				$days[ $date ][]      = $booking;
			}
		}
		if ( ! $days ) {
			return;
		}

		$dates  = array_keys( $days );
		$weekly = $this->weeklyWindows( $connection, $staffId );
		$dated  = $this->datedWindows( $connection, $staffId, min( $dates ), max( $dates ) );

		foreach ( $days as $date => $entries ) {
			$weekday = (int) Calendar::date( $date )->format( 'N' );
			$windows = $dated[ $date ] ?? $weekly[ $weekday ] ?? array();
			foreach ( $entries as $booking ) {
				$interval = Calendar::interval( $date, $booking['start_utc'], $zoneName, $windows, (int) $booking['duration_minutes'] );
				$end      = new DateTimeImmutable( $booking['end_utc'], $utc );
				if ( null === $interval || $interval['end_utc'] !== $end->format( self::UTC_TIME )
					|| $interval['offset_seconds'] !== (int) $booking['offset_seconds']
				) {
					throw CatalogException::policyConflict();
				}
			}
		}
	}

	private function weeklyWindows( Connection $connection, string $staffId ): array {
		$rows = $connection->select(
			'SELECT weekday, start_minute, end_minute FROM ' . $this->tables->sql( 'working_hours' ) .
			' WHERE staff_id = CAST(? AS UNSIGNED) ORDER BY weekday, start_minute',
			array( $staffId )
		);
		$week = array();
		foreach ( $rows as $row ) {
			$week[ (int) $row['weekday'] ][] = self::window( $row );
		}
		return $week;
	}

	private function datedWindows( Connection $connection, string $staffId, string $fromDate, string $toDate ): array {
		$rows  = $connection->select(
			'SELECT o.local_date, o.mode, w.start_minute, w.end_minute FROM ' . $this->tables->sql( 'schedule_overrides' ) . ' o LEFT JOIN ' .
			$this->tables->sql( 'override_windows' ) . ' w ON w.staff_id = o.staff_id AND w.local_date = o.local_date' .
			' WHERE o.staff_id = CAST(? AS UNSIGNED) AND o.local_date BETWEEN ? AND ? ORDER BY o.local_date, w.start_minute',
			array( $staffId, $fromDate, $toDate )
		);
		$dated = array();
		foreach ( $rows as $row ) {
			$date             = $row['local_date'];
			$dated[ $date ] ??= array();
			if ( self::REPLACE === (int) $row['mode'] && null !== $row['start_minute'] && null !== $row['end_minute'] ) {
				$dated[ $date ][] = self::window( $row );
			}
		}
		return $dated;
	}

	private static function window( array $row ): array {
		return array(
			'start_minute' => (int) $row['start_minute'],
			'end_minute'   => (int) $row['end_minute'],
		);
	}

	private function hasProtected( Connection $connection, string $now, string $filter = '', array $values = array() ): bool {
		return (bool) $connection->select(
			'SELECT 1 FROM ' . $this->tables->sql( 'bookings' ) . ' WHERE ' . self::PROTECTED .
			( '' === $filter ? '' : ' AND ' . $filter ) . ' LIMIT 1',
			array_merge( array( $now ), $values )
		);
	}

	private function requireServices( Connection $connection, array $ids ): void {
		if ( ! $ids ) {
			return;
		}
		$rows = $connection->select(
			'SELECT id FROM ' . $this->tables->sql( 'services' ) . ' WHERE id IN (' . self::idPlaceholders( $ids ) . ')',
			$ids
		);
		if ( count( $rows ) !== count( $ids ) ) {
			throw CatalogException::notFound();
		}
	}

	private static function idPlaceholders( array $ids ): string {
		return implode( ', ', array_fill( 0, count( $ids ), 'CAST(? AS UNSIGNED)' ) );
	}

	private function replaceAssignments( Connection $connection, string $staffId, array $ids ): void {
		$table = $this->tables->sql( 'staff_services' );
		$connection->execute( 'DELETE FROM ' . $table . ' WHERE staff_id = CAST(? AS UNSIGNED)', array( $staffId ) );
		if ( ! $ids ) {
			return;
		}
		$values = array();
		foreach ( $ids as $id ) {
			array_push( $values, $staffId, $id );
		}
		$placeholders = array_fill( 0, count( $ids ), '(CAST(? AS UNSIGNED), CAST(? AS UNSIGNED))' );
		$connection->execute(
			'INSERT INTO ' . $table . ' (staff_id, service_id) VALUES ' . implode( ', ', $placeholders ),
			$values
		);
	}

	private function requireRow( Connection $connection, string $table, string $id, string $columns = 'id' ): array {
		$rows = $connection->select(
			'SELECT ' . $columns . ' FROM ' . $this->tables->sql( $table ) . ' WHERE id = CAST(? AS UNSIGNED)',
			array( $id )
		);
		if ( ! $rows ) {
			throw CatalogException::notFound();
		}
		return $rows[0];
	}

	private function updateRow( Connection $connection, string $table, string $id, array $fields ): void {
		// All identifiers come from CatalogInput's closed allowlists or fixed internal fields.
		$columns = array_map( static fn ( string $field ): string => $field . ' = ?', array_keys( $fields ) );
		$connection->execute(
			'UPDATE ' . $this->tables->sql( $table ) . ' SET ' . implode( ', ', $columns ) . ' WHERE id = CAST(? AS UNSIGNED)',
			array_merge( array_values( $fields ), array( $id ) )
		);
	}

	private function lastId( Connection $connection ): string {
		return CatalogInput::id( $connection->select( 'SELECT CAST(LAST_INSERT_ID() AS CHAR) AS id' )[0]['id'] );
	}

	private function now(): string {
		$utc = new DateTimeZone( 'UTC' );
		$now = null === $this->clock ? new DateTimeImmutable( 'now', $utc ) : ( $this->clock )();
		return $now->setTimezone( $utc )->format( self::SQL_TIME );
	}
}
