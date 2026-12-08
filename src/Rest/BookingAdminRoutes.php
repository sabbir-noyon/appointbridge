<?php
/**
 * Staff booking, customer and dashboard REST routes.
 *
 * @package AppointBridge
 */

declare(strict_types=1);

namespace SabbirTechLabs\AppointBridge\Rest;

use SabbirTechLabs\AppointBridge\Application\Booking\BookingEngine;
use SabbirTechLabs\AppointBridge\Capabilities;
use SabbirTechLabs\AppointBridge\Infrastructure\Database\Connection;
use SabbirTechLabs\AppointBridge\Infrastructure\Database\TableNames;

final class BookingAdminRoutes {

	public static function register(): void {
		$booking  = '/admin/bookings/(?P<id>[0-9]+)';
		$customer = '/admin/customers/(?P<id>[0-9]+)';

		Route::register( '/admin/bookings', 'GET', Capabilities::MANAGE_BOOKINGS, self::bookings( ... ) );
		Route::register( '/admin/bookings', 'POST', Capabilities::MANAGE_BOOKINGS, self::create( ... ) );
		Route::register( $booking, 'GET', Capabilities::MANAGE_BOOKINGS, self::booking( ... ) );
		Route::register( $booking . '/transition', 'POST', Capabilities::MANAGE_BOOKINGS, self::transition( ... ) );
		Route::register( '/admin/bookings/context', 'GET', Capabilities::MANAGE_BOOKINGS, self::context( ... ) );
		Route::register( $booking . '/availability', 'GET', Capabilities::MANAGE_BOOKINGS, self::availability( ... ) );
		Route::register( $booking . '/reschedule', 'POST', Capabilities::MANAGE_BOOKINGS, self::reschedule( ... ) );
		Route::register( $booking . '/contact', 'PATCH', array( Capabilities::MANAGE_BOOKINGS, Capabilities::VIEW_CUSTOMERS, Capabilities::EDIT_CUSTOMERS ), self::correctBookingContact( ... ) );

		Route::register( '/admin/customers', 'GET', Capabilities::VIEW_CUSTOMERS, self::customers( ... ) );
		Route::register( '/admin/customers/search', 'POST', Capabilities::VIEW_CUSTOMERS, self::searchCustomers( ... ) );
		Route::register( $customer, 'GET', Capabilities::VIEW_CUSTOMERS, self::customer( ... ) );
		Route::register( $customer, 'PATCH', array( Capabilities::VIEW_CUSTOMERS, Capabilities::EDIT_CUSTOMERS ), self::correctCustomer( ... ) );
		Route::register( '/admin/dashboard', 'GET', Capabilities::MANAGE_BOOKINGS, self::dashboard( ... ) );
	}

	private static function bookings( Request $request ): array {
		$query = $request->query( array( 'cursor', 'per_page', 'status', 'service_id', 'staff_id', 'from', 'to', 'reference', 'pending' ) );
		return Services::read( static fn ( Connection $db, TableNames $tables ): array => ( new AdminBookingRead( $db, $tables ) )->bookings( $query ) );
	}

	private static function booking( Request $request ): array {
		$request->query();
		$id          = Request::id( $request->path( 'id' ) );
		$showContact = current_user_can( Capabilities::VIEW_CUSTOMERS );
		return Services::read( static fn ( Connection $db, TableNames $tables ): array => ( new AdminBookingRead( $db, $tables ) )->booking( $id, $showContact ) );
	}

	private static function create( Request $request ): \WP_REST_Response {
		$body = $request->body( array( 'service_id', 'staff_id', 'start_utc', 'name', 'email', 'privacy_acknowledged', 'privacy_notice_version' ), array( 'phone' ) );
		if ( array_key_exists( 'phone', $body ) && ! is_string( $body['phone'] ) ) {
			throw new HttpFailure( 'invalid_input' );
		}
		$key   = $request->header( 'Idempotency-Key' );
		$actor = Request::id( (string) get_current_user_id() );
		$saved = Services::booking( static fn ( BookingEngine $engine ): array => $engine->create( $body, $key, null, $actor ) );
		return Route::receipt( $saved );
	}

	private static function transition( Request $request ): array {
		$id      = Request::id( $request->path( 'id' ) );
		$body    = $request->body( array( 'expected_version', 'status' ), array( 'reason_code' ) );
		$version = AdminBookingRead::version( $body['expected_version'] );
		$reason  = $body['reason_code'] ?? null;
		if ( ! is_string( $body['status'] ) || ( array_key_exists( 'reason_code', $body ) && ! is_int( $reason ) ) ) {
			throw new HttpFailure( 'invalid_input' );
		}
		$actor = Request::id( (string) get_current_user_id() );
		return Services::booking( static fn ( BookingEngine $engine ): array => $engine->transition( $id, $version, $body['status'], $actor, $reason ) );
	}

	private static function context( Request $request ): array {
		$request->query();
		return Services::read( BookingContext::projection( ... ) ) + array( 'privacy_url' => BookingContext::privacyUrl() );
	}

	private static function availability( Request $request ): array {
		$id         = Request::id( $request->path( 'id' ) );
		$query      = $request->query( array( 'staff_id', 'date', 'expected_version' ) );
		$staff      = Request::id( $query['staff_id'] ?? null );
		$rawVersion = $query['expected_version'] ?? '';
		if ( 1 !== preg_match( '/\A[1-9][0-9]{0,9}\z/D', $rawVersion ) || ! isset( $query['date'] ) ) {
			throw new HttpFailure( 'invalid_input' );
		}
		$expected = AdminBookingRead::version( (int) $rawVersion );
		return Services::booking( static fn ( BookingEngine $engine ): array => $engine->rescheduleAvailability( $id, $expected, $staff, $query['date'] ) );
	}

	private static function reschedule( Request $request ): array {
		$id      = Request::id( $request->path( 'id' ) );
		$body    = $request->body( array( 'expected_version', 'staff_id', 'start_utc' ) );
		$version = AdminBookingRead::version( $body['expected_version'] );
		$staff   = Request::id( $body['staff_id'] );
		if ( ! is_string( $body['start_utc'] ) ) {
			throw new HttpFailure( 'invalid_input' );
		}
		$actor = Request::id( (string) get_current_user_id() );
		return Services::booking( static fn ( BookingEngine $engine ): array => $engine->reschedule( $id, $version, $staff, $body['start_utc'], $actor ) );
	}

	private static function customers( Request $request ): array {
		$query = $request->query( array( 'cursor', 'per_page' ) );
		return Services::read( static fn ( Connection $db, TableNames $tables ): array => ( new AdminBookingRead( $db, $tables ) )->customers( $query ) );
	}

	private static function correctBookingContact( Request $request ): array {
		$id      = Request::id( $request->path( 'id' ) );
		$body    = $request->body( array( 'expected_version', 'name', 'email', 'phone' ) );
		$version = AdminBookingRead::version( $body['expected_version'] );
		$actor   = Request::id( (string) get_current_user_id() );
		return Services::booking( static fn ( BookingEngine $engine ): array => $engine->correctContact( $id, $version, $body['name'], $body['email'], $body['phone'], $actor ) );
	}

	private static function searchCustomers( Request $request ): array {
		$body = $request->body( array(), array( 'cursor', 'per_page', 'name', 'email' ) );
		if ( ( ! array_key_exists( 'name', $body ) && ! array_key_exists( 'email', $body ) )
			|| ( array_key_exists( 'per_page', $body ) && ! is_int( $body['per_page'] ) )
			|| ( array_key_exists( 'cursor', $body ) && ! is_string( $body['cursor'] ) )
		) {
			throw new HttpFailure( 'invalid_input' );
		}
		return Services::read( static fn ( Connection $db, TableNames $tables ): array => ( new AdminBookingRead( $db, $tables ) )->customers( $body ) );
	}

	private static function customer( Request $request ): array {
		$id    = Request::id( $request->path( 'id' ) );
		$query = $request->query( array( 'cursor', 'per_page' ) );
		return Services::read( static fn ( Connection $db, TableNames $tables ): array => ( new AdminBookingRead( $db, $tables ) )->customer( $id, $query ) );
	}

	private static function correctCustomer( Request $request ): array {
		$id   = Request::id( $request->path( 'id' ) );
		$body = $request->body( array( 'expected_version' ), array( 'name', 'email', 'phone' ) );
		return Services::write( static fn ( Connection $db, TableNames $tables ): array => ( new AdminBookingRead( $db, $tables ) )->correctCustomer( $id, $body ) );
	}

	private static function dashboard( Request $request ): array {
		$query = $request->query( array( 'from', 'to' ) );
		return Services::read( static fn ( Connection $db, TableNames $tables ): array => ( new AdminBookingRead( $db, $tables ) )->dashboard( $query ) );
	}
}
