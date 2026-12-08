<?php
/**
 * Staff projections and guarded customer record correction.
 *
 * @package AppointBridge
 */

declare(strict_types=1);

namespace SabbirTechLabs\AppointBridge\Rest;

use SabbirTechLabs\AppointBridge\Application\Booking\BookingStore;
use SabbirTechLabs\AppointBridge\Domain\Scheduling\Calendar;
use SabbirTechLabs\AppointBridge\Infrastructure\Database\Connection;
use SabbirTechLabs\AppointBridge\Infrastructure\Database\DatabaseException;
use SabbirTechLabs\AppointBridge\Infrastructure\Database\TableNames;

final class AdminBookingRead {
	private const BOOKING_COLUMNS = 'CAST(b.id AS CHAR) AS id, CAST(b.service_id AS CHAR) AS service_id, CAST(b.staff_id AS CHAR) AS staff_id,'
		. ' b.service_name, b.staff_name, b.duration_minutes, b.start_utc, b.end_utc, b.zone, b.offset_seconds, b.status, b.version,'
		. ' LOWER(HEX(b.public_ref)) AS reference, GREATEST(0, TIMESTAMPDIFF(MINUTE, b.created_utc, UTC_TIMESTAMP())) AS age_minutes';
	private const STATUSES        = array(
		BookingStore::PENDING   => 'pending',
		BookingStore::CONFIRMED => 'confirmed',
		BookingStore::CANCELLED => 'cancelled',
		BookingStore::COMPLETED => 'completed',
		BookingStore::NO_SHOW   => 'no_show',
	);
	private const EVENTS          = array(
		BookingStore::CREATED         => 'created',
		BookingStore::CONFIRMED_EVENT => 'confirmed',
		BookingStore::CANCELLED_EVENT => 'cancelled',
		BookingStore::COMPLETED_EVENT => 'completed',
		BookingStore::NO_SHOW_EVENT   => 'no_show',
		BookingStore::RESCHEDULED     => 'rescheduled',
		BookingStore::CONTACT_CHANGED => 'contact_changed',
	);

	public function __construct( private readonly Connection $db, private readonly TableNames $tables ) {}

	public function bookings( array $query ): array {
		list( $cursor, $limit ) = Request::page( $query );
		$where                  = array( 'b.id > CAST(? AS UNSIGNED)' );
		$values                 = array( $cursor ?? '0' );
		foreach ( array( 'service_id', 'staff_id' ) as $field ) {
			if ( array_key_exists( $field, $query ) ) {
				$where[]  = 'b.' . $field . ' = CAST(? AS UNSIGNED)';
				$values[] = Request::id( $query[ $field ] );
			}
		}
		if ( array_key_exists( 'status', $query ) ) {
			$status = array_search( $query['status'], self::STATUSES, true );
			if ( false === $status ) {
				throw new HttpFailure( 'invalid_input' );
			}
			$where[]  = 'b.status = ?';
			$values[] = $status;
		}
		if ( array_key_exists( 'pending', $query ) ) {
			$where[] = match ( $query['pending'] ) {
				'stale'   => 'b.created_utc <= UTC_TIMESTAMP() - INTERVAL 24 HOUR',
				'overdue' => 'b.start_utc <= UTC_TIMESTAMP()',
				default   => throw new HttpFailure( 'invalid_input' ),
			};
			$where[]  = 'b.status = ?';
			$values[] = BookingStore::PENDING;
		}
		if ( array_key_exists( 'reference', $query ) ) {
			$reference = $query['reference'];
			if ( ! is_string( $reference ) || 1 !== preg_match( '/\A[0-9a-f]{32}\z/iD', $reference ) ) {
				throw new HttpFailure( 'invalid_input' );
			}
			$where[]  = 'b.public_ref = UNHEX(?)';
			$values[] = $reference;
		}
		if ( array_key_exists( 'from', $query ) || array_key_exists( 'to', $query ) ) {
			$where[] = 'b.start_utc >= ? AND b.start_utc < ?';
			$values  = array_merge( $values, self::range( $query ) );
		}

		$rows = $this->db->select(
			'SELECT ' . self::BOOKING_COLUMNS . ' FROM ' . $this->tables->sql( 'bookings' ) . ' b WHERE ' . implode( ' AND ', $where ) . ' ORDER BY b.id LIMIT ?',
			array_merge( $values, array( $limit + 1 ) )
		);
		return self::page( array_map( self::bookingSummary( ... ), $rows ), $limit );
	}

	public function booking( string $id, bool $showContact ): array {
		$contactColumns = $showContact ? ', CAST(b.customer_id AS CHAR) AS customer_id, b.contact_name, b.contact_email, b.contact_phone' : '';
		$row            = $this->db->select(
			'SELECT ' . self::BOOKING_COLUMNS . $contactColumns . ' FROM ' . $this->tables->sql( 'bookings' ) . ' b WHERE b.id = CAST(? AS UNSIGNED)',
			array( $id )
		)[0] ?? throw new HttpFailure( 'not_found' );
		$detail         = self::bookingSummary( $row );
		if ( $showContact ) {
			$detail['contact'] = array(
				'customer_id' => $row['customer_id'],
				'name'        => $row['contact_name'],
				'email'       => $row['contact_email'],
				'phone'       => $row['contact_phone'],
			);
		}

		$events                     = $this->db->select(
			'SELECT booking_version, event_code, actor_type, old_status, new_status, reason_code, created_utc FROM ' . $this->tables->sql( 'booking_events' )
			. ' WHERE booking_id = CAST(? AS UNSIGNED) ORDER BY booking_version DESC, event_code DESC LIMIT 51',
			array( $id )
		);
		$detail['events_truncated'] = count( $events ) > 50;
		$detail['events']           = array_map( self::eventSummary( ... ), array_slice( $events, 0, 50 ) );
		return $detail;
	}

	public function customers( #[\SensitiveParameter] array $query ): array {
		list( $cursor, $limit ) = Request::page( $query );
		$where                  = array( 'id > CAST(? AS UNSIGNED)', 'erased_utc IS NULL' );
		$values                 = array( $cursor ?? '0' );
		if ( array_key_exists( 'name', $query ) ) {
			$where[]  = "name LIKE ? ESCAPE '!'";
			$values[] = strtr(
				self::contactText( $query['name'], 120, true ),
				array(
					'!' => '!!',
					'%' => '!%',
					'_' => '!_',
				)
			) . '%';
		}
		if ( array_key_exists( 'email', $query ) ) {
			$where[]  = 'email_key = ?';
			$values[] = strtolower( self::email( $query['email'] ) );
		}
		$rows = $this->db->select(
			'SELECT CAST(c.id AS CHAR) AS id, c.name, c.email, c.version FROM ' . $this->tables->sql( 'customers' ) . ' c WHERE ' . implode( ' AND ', $where ) . ' ORDER BY c.id LIMIT ?',
			array_merge( $values, array( $limit + 1 ) )
		);
		return self::page( array_map( self::customerSummary( ... ), $rows ), $limit );
	}

	public function customer( string $id, array $query ): array {
		list( $cursor, $limit ) = Request::page( $query );
		$row                    = $this->db->select(
			'SELECT CAST(id AS CHAR) AS id, name, email, phone, version FROM ' . $this->tables->sql( 'customers' ) . ' WHERE id = CAST(? AS UNSIGNED) AND erased_utc IS NULL',
			array( $id )
		)[0] ?? throw new HttpFailure( 'not_found' );
		// Group membership may come from an unverified guest submission. Omit all booking contact snapshots here.
		$history = $this->db->select(
			'SELECT ' . self::BOOKING_COLUMNS . ' FROM ' . $this->tables->sql( 'bookings' ) . ' b'
			. ' WHERE b.customer_id = CAST(? AS UNSIGNED) AND b.id > CAST(? AS UNSIGNED) ORDER BY b.id LIMIT ?',
			array( $id, $cursor ?? '0', $limit + 1 )
		);
		return self::customerSummary( $row ) + array(
			'phone'   => $row['phone'],
			'history' => self::page( array_map( self::bookingSummary( ... ), $history ), $limit ),
		);
	}

	public function correctCustomer( string $id, #[\SensitiveParameter] array $body ): array {
		$version = self::version( $body['expected_version'] );
		$changes = array();
		if ( array_key_exists( 'name', $body ) ) {
			$changes['name'] = self::contactText( $body['name'], 120, true );
		}
		if ( array_key_exists( 'email', $body ) ) {
			$changes['email']     = self::email( $body['email'] );
			$changes['email_key'] = strtolower( $changes['email'] );
		}
		if ( array_key_exists( 'phone', $body ) ) {
			$phone            = null === $body['phone'] ? '' : self::contactText( $body['phone'], 32, false );
			$changes['phone'] = '' === $phone ? null : $phone;
		}
		if ( ! $changes ) {
			throw new HttpFailure( 'invalid_input' );
		}

		$table = $this->tables->sql( 'customers' );
		$row   = $this->db->select( 'SELECT version FROM ' . $table . ' WHERE id = CAST(? AS UNSIGNED) AND erased_utc IS NULL', array( $id ) )[0]
			?? throw new HttpFailure( 'not_found' );
		if ( $version !== (int) $row['version'] ) {
			throw new HttpFailure( 'stale_version' );
		}
		$set = array_map( static fn ( string $column ): string => $column . ' = ?', array_keys( $changes ) );
		try {
			$updated = $this->db->execute(
				'UPDATE ' . $table . ' SET ' . implode( ', ', $set ) . ', version = version + 1, updated_utc = UTC_TIMESTAMP()'
				. ' WHERE id = CAST(? AS UNSIGNED) AND version = ? AND erased_utc IS NULL',
				array_merge( array_values( $changes ), array( $id, $version ) )
			);
		} catch ( DatabaseException $failure ) {
			// Email is the only unique key the correction can modify. Never disclose the other record.
			if ( 1062 === $failure->getCode() ) {
				throw new HttpFailure( 'policy_conflict' );
			}
			throw $failure;
		}
		if ( 1 !== $updated ) {
			throw new HttpFailure( 'stale_version' );
		}
		return array(
			'id'      => $id,
			'version' => $version + 1,
		);
	}

	public function dashboard( array $query ): array {
		$range = self::range( $query );
		$table = $this->tables->sql( 'bookings' );
		$rows  = $this->db->select( 'SELECT status, COUNT(*) AS total FROM ' . $table . ' WHERE start_utc >= ? AND start_utc < ? GROUP BY status', $range );
		$total = array_fill_keys( array_values( self::STATUSES ), 0 );
		foreach ( $rows as $row ) {
			$total[ self::status( $row['status'] ) ] = (int) $row['total'];
		}
		$upcoming = $this->db->select(
			'SELECT ' . self::BOOKING_COLUMNS . ' FROM ' . $table . ' b WHERE b.start_utc >= ? AND b.start_utc < ?'
			. ' AND b.start_utc >= UTC_TIMESTAMP() AND b.status IN (?, ?) ORDER BY b.start_utc, b.id LIMIT 20',
			array_merge( $range, array( BookingStore::PENDING, BookingStore::CONFIRMED ) )
		);
		return array(
			'counts'   => $total,
			'upcoming' => array_map( self::bookingSummary( ... ), $upcoming ),
		);
	}

	public static function version( mixed $value ): int {
		if ( ! is_int( $value ) || $value < 1 || $value >= 4294967295 ) {
			throw new HttpFailure( 'invalid_input' );
		}
		return $value;
	}

	private static function range( array $query ): array {
		if ( ! is_string( $query['from'] ?? null ) || ! is_string( $query['to'] ?? null ) ) {
			throw new HttpFailure( 'invalid_input' );
		}
		try {
			$from = Calendar::date( $query['from'] );
			$to   = Calendar::date( $query['to'] );
		} catch ( \InvalidArgumentException ) {
			throw new HttpFailure( 'invalid_input' );
		}
		if ( $to < $from || $from->diff( $to )->days >= 90 ) {
			throw new HttpFailure( 'invalid_input' );
		}
		return array( $from->format( 'Y-m-d H:i:s' ), $to->modify( '+1 day' )->format( 'Y-m-d H:i:s' ) );
	}

	private static function page( array $items, int $limit ): array {
		$hasMore = count( $items ) > $limit;
		$items   = array_slice( $items, 0, $limit );
		return array(
			'items'       => $items,
			'next_cursor' => $hasMore ? $items[ $limit - 1 ]['id'] : null,
		);
	}

	private static function bookingSummary( array $row ): array {
		$status = self::status( $row['status'] );
		return array(
			'id'                  => $row['id'],
			'reference'           => $row['reference'],
			'service_id'          => $row['service_id'],
			'service_name'        => $row['service_name'],
			'staff_id'            => $row['staff_id'],
			'staff_name'          => $row['staff_name'],
			'duration_minutes'    => (int) $row['duration_minutes'],
			'start_utc'           => self::utc( $row['start_utc'] ),
			'end_utc'             => self::utc( $row['end_utc'] ),
			'zone'                => $row['zone'],
			'offset_seconds'      => (int) $row['offset_seconds'],
			'status'              => $status,
			'version'             => (int) $row['version'],
			'pending_age_minutes' => 'pending' === $status ? (int) $row['age_minutes'] : null,
		);
	}

	private static function eventSummary( array $row ): array {
		return array(
			'version'     => (int) $row['booking_version'],
			'event'       => self::EVENTS[ (int) $row['event_code'] ] ?? 'unknown',
			'actor_type'  => match ( (int) $row['actor_type'] ) {
			1 => 'guest', 2 => 'admin', default => 'system' },
			'old_status'  => null === $row['old_status'] ? null : self::status( $row['old_status'] ),
			'new_status'  => null === $row['new_status'] ? null : self::status( $row['new_status'] ),
			'reason_code' => null === $row['reason_code'] ? null : (int) $row['reason_code'],
			'created_utc' => self::utc( $row['created_utc'] ),
		);
	}

	private static function customerSummary( #[\SensitiveParameter] array $row ): array {
		return array(
			'id'      => $row['id'],
			'name'    => $row['name'],
			'email'   => $row['email'],
			'version' => (int) $row['version'],
		);
	}

	private static function status( string|int $status ): string {
		return self::STATUSES[ (int) $status ] ?? throw new \UnexpectedValueException( 'Unknown booking status.' );
	}

	private static function utc( string $time ): string {
		return str_replace( ' ', 'T', $time ) . 'Z';
	}

	private static function email( #[\SensitiveParameter] mixed $value ): string {
		$email = self::contactText( $value, 254, true );
		if ( 1 !== preg_match( '/\A[\x21-\x7e]+\z/D', $email ) || ! filter_var( $email, FILTER_VALIDATE_EMAIL ) ) {
			throw new HttpFailure( 'invalid_input' );
		}
		return $email;
	}

	private static function contactText( #[\SensitiveParameter] mixed $value, int $length, bool $required ): string {
		if ( ! is_string( $value ) || strlen( $value ) > 4 * $length ) {
			throw new HttpFailure( 'invalid_input' );
		}
		$value = trim( $value, ' ' );
		if ( ( $required && '' === $value ) || 1 !== preg_match( '/\A[^\p{Cc}]{0,' . $length . '}\z/uD', $value ) ) {
			throw new HttpFailure( 'invalid_input' );
		}
		return $value;
	}
}
