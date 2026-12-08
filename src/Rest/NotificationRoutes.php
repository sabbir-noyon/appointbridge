<?php
/**
 * Authorized notification operations without contact or transport payloads.
 *
 * @package AppointBridge
 */

declare(strict_types=1);

namespace SabbirTechLabs\AppointBridge\Rest;

use SabbirTechLabs\AppointBridge\Application\Notifications\Outbox;
use SabbirTechLabs\AppointBridge\Capabilities;
use SabbirTechLabs\AppointBridge\Infrastructure\WordPress\Operations;

final class NotificationRoutes {
	public static function register(): void {
		$base = '/admin/notifications';
		$job  = $base . '/(?P<id>[0-9]+)';
		Route::register( $base, 'GET', Capabilities::MANAGE_BOOKINGS, self::jobs( ... ) );
		Route::register( $job . '/retry', 'POST', Capabilities::MANAGE_BOOKINGS, self::retry( ... ) );
		Route::register( $job . '/reconcile', 'POST', array( Capabilities::MANAGE_BOOKINGS, Capabilities::RECONCILE_NOTIFICATIONS ), self::reconcile( ... ) );
	}

	private static function jobs( Request $request ): array {
		$query                  = $request->query( array( 'cursor', 'per_page', 'state' ) );
		list( $cursor, $limit ) = Request::page( $query );
		return Operations::notifications(
			static fn ( Outbox $outbox ): array => $outbox->page( $cursor ?? '0', $limit, $query['state'] ?? null )
		);
	}

	private static function retry( Request $request ): array {
		$id       = Request::id( $request->path( 'id' ) );
		$body     = $request->body( array( 'expected_revision' ) );
		$revision = AdminBookingRead::version( $body['expected_revision'] );
		return Operations::notifications( static fn ( Outbox $outbox ): array => $outbox->retry( $id, $revision ) );
	}

	private static function reconcile( Request $request ): array {
		$id       = Request::id( $request->path( 'id' ) );
		$body     = $request->body( array( 'expected_revision', 'outcome', 'sender_ended' ) );
		$revision = AdminBookingRead::version( $body['expected_revision'] );
		if ( ! is_string( $body['outcome'] ) || true !== $body['sender_ended'] ) {
			throw new HttpFailure( 'invalid_input' );
		}
		$actor = Request::id( (string) get_current_user_id() );
		return Operations::notifications(
			static fn ( Outbox $outbox ): array => $outbox->reconcile( $id, $revision, $body['outcome'], $actor, true )
		);
	}
}
