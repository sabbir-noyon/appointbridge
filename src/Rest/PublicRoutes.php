<?php
/**
 * Public catalog, availability, and booking intake endpoints.
 *
 * @package AppointBridge
 */

declare(strict_types=1);

namespace SabbirTechLabs\AppointBridge\Rest;

use SabbirTechLabs\AppointBridge\Application\Booking\Admission;
use SabbirTechLabs\AppointBridge\Application\Booking\BookingEngine;
use SabbirTechLabs\AppointBridge\Application\Booking\BookingFailure;
use SabbirTechLabs\AppointBridge\Application\Booking\BookingStore;
use SabbirTechLabs\AppointBridge\Infrastructure\Database\Connection;
use SabbirTechLabs\AppointBridge\Infrastructure\Database\TableNames;

final class PublicRoutes {
	public static function register(): void {
		Route::register( '/booking-context', 'GET', null, self::context( ... ) );
		Route::register( '/services', 'GET', null, self::services( ... ) );
		Route::register( '/staff', 'GET', null, self::staff( ... ) );
		Route::register( '/availability', 'GET', null, self::availability( ... ) );
		Route::register( '/bookings', 'POST', null, self::createBooking( ... ) );
	}

	private static function context( Request $request ): array {
		$request->query();
		$result = self::catalog( BookingContext::projection( ... ) );
		return $result + array( 'privacy_url' => BookingContext::privacyUrl() );
	}

	private static function services( Request $request ): array {
		list( $cursor, $limit ) = Request::page( $request->query( array( 'cursor', 'per_page' ) ) );
		$rows                   = self::catalog(
			static fn ( Connection $db, TableNames $tables ): array => $db->select(
				'SELECT CAST(s.id AS CHAR) AS id, name, description, duration_minutes, display_price FROM ' . $tables->sql( 'services' ) . ' s' .
				' WHERE active = 1 AND s.id > CAST(? AS UNSIGNED) ORDER BY s.id LIMIT ?',
				array( $cursor, $limit + 1 )
			)
		);
		return self::page( $rows, $limit );
	}

	private static function staff( Request $request ): array {
		$query                  = $request->query( array( 'service_id', 'cursor', 'per_page' ) );
		$service                = Request::id( $query['service_id'] ?? null );
		list( $cursor, $limit ) = Request::page( $query );
		$rows                   = self::catalog(
			static fn ( Connection $db, TableNames $tables ): array => $db->select(
				'SELECT CAST(staff.id AS CHAR) AS id, staff.name FROM ' . $tables->sql( 'staff_services' ) . ' assignments' .
				' JOIN ' . $tables->sql( 'services' ) . ' service ON service.id = assignments.service_id' .
				' JOIN ' . $tables->sql( 'staff' ) . ' staff ON staff.id = assignments.staff_id' .
				' WHERE assignments.service_id = CAST(? AS UNSIGNED) AND assignments.staff_id > CAST(? AS UNSIGNED)' .
				' AND service.active = 1 AND staff.active = 1 ORDER BY assignments.staff_id LIMIT ?',
				array( $service, $cursor, $limit + 1 )
			)
		);
		return self::page( $rows, $limit );
	}

	private static function availability( Request $request ): array {
		$query   = $request->query( array( 'service_id', 'staff_id', 'date' ) );
		$service = Request::id( $query['service_id'] ?? null );
		$staff   = Request::id( $query['staff_id'] ?? null );
		$date    = $query['date'] ?? null;
		if ( ! is_string( $date ) ) {
			throw new HttpFailure( 'invalid_input' );
		}

		$peer   = $request->peer();
		$result = Services::booking( static fn ( BookingEngine $engine ): array => $engine->availability( $service, $staff, $date, $peer ) );
		return array(
			'date'                   => $result['date'],
			'zone'                   => $result['zone'],
			'privacy_notice_version' => $result['privacy_notice_version'],
			'slots'                  => array_map(
				static fn ( array $slot ): array => array(
					'start_utc'      => $slot['start_utc'],
					'end_utc'        => $slot['end_utc'],
					'local_label'    => $slot['local_label'],
					'offset_seconds' => $slot['offset_seconds'],
				),
				$result['slots']
			),
		);
	}

	private static function createBooking( Request $request ): \WP_REST_Response {
		$payload = $request->body(
			array( 'service_id', 'staff_id', 'start_utc', 'name', 'email', 'privacy_acknowledged', 'privacy_notice_version' ),
			array( 'phone', 'honeypot' )
		);
		if ( array_key_exists( 'phone', $payload ) && ! is_string( $payload['phone'] ) ) {
			throw new HttpFailure( 'invalid_input' );
		}

		$key     = $request->header( 'Idempotency-Key' );
		$peer    = $request->peer();
		$notice  = null !== BookingContext::privacyUrl();
		$receipt = Services::booking( static fn ( BookingEngine $engine ): array => $engine->create( $payload, $key, $peer, null, $notice ) );
		return Route::receipt( $receipt );
	}

	private static function page( array $rows, int $limit ): array {
		$hasMore = count( $rows ) > $limit;
		if ( $hasMore ) {
			array_pop( $rows );
		}
		return array(
			'items'       => $rows,
			'next_cursor' => $hasMore ? $rows[ $limit - 1 ]['id'] : null,
		);
	}

	private static function catalog( callable $projection ): array {
		$result = Services::write(
			static function ( Connection $db, TableNames $tables ) use ( $projection ): array|BookingFailure {
				$policy = ( new BookingStore( $tables ) )->policy( $db );
				if ( ! ( new Admission( $tables ) )->coarse( $db, time(), $policy ) ) {
					return new BookingFailure( 'rate_limited' );
				}
				return $projection( $db, $tables );
			}
		);
		if ( $result instanceof BookingFailure ) {
			throw $result;
		}
		return $result;
	}
}
