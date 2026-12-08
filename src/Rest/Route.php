<?php
/**
 * Plugs strict application adapters into the WordPress REST server.
 *
 * @package AppointBridge
 */

declare(strict_types=1);

namespace SabbirTechLabs\AppointBridge\Rest;

use SabbirTechLabs\AppointBridge\Application\Booking\BookingFailure;
use SabbirTechLabs\AppointBridge\Application\Catalog\CatalogException;
use SabbirTechLabs\AppointBridge\Application\Notifications\NotificationFailure;
use SabbirTechLabs\AppointBridge\Infrastructure\Database\DatabaseException;
use SabbirTechLabs\AppointBridge\Infrastructure\Database\MaintenanceException;

final class Route {
	public const NAMESPACE = 'appointbridge/v1';

	public static function install(): void {
		add_action( 'rest_api_init', array( self::class, 'routes' ) );
		add_filter( 'rest_pre_dispatch', array( self::class, 'preflight' ), 10, 3 );
		add_filter( 'rest_post_dispatch', array( self::class, 'noStore' ), 10, 3 );
	}

	public static function routes(): void {
		PublicRoutes::register();
		CatalogAdminRoutes::register();
		BookingAdminRoutes::register();
		NotificationRoutes::register();
	}

	public static function register( string $path, string $method, string|array|null $capability, callable $callback ): void {
		register_rest_route(
			self::NAMESPACE,
			$path,
			array(
				'methods'             => $method,
				'permission_callback' => null === $capability ? '__return_true' : static function ( \WP_REST_Request $request ) use ( $capability ): bool|\WP_Error {
					if ( ! is_user_logged_in() || wp_validate_auth_cookie( '', 'logged_in' ) !== get_current_user_id() ) {
						return self::permissionError( 'authentication_required', 401, __( 'Sign in to manage appointments.', 'appointbridge' ) );
					}
					$origin = $request->get_header( 'Origin' );
					if ( null !== $origin && ! self::isSameOrigin( $origin ) ) {
						return self::permissionError( 'forbidden_origin', 403, __( 'Use the administration site to make this request.', 'appointbridge' ) );
					}
					$nonce = $request->get_header( 'X-WP-Nonce' );
					if ( ! $nonce || ! wp_verify_nonce( $nonce, 'wp_rest' ) ) {
						return self::permissionError( 'invalid_nonce', 403, __( 'Refresh the page and try again.', 'appointbridge' ) );
					}
					foreach ( (array) $capability as $required ) {
						if ( ! current_user_can( $required ) ) {
							return self::permissionError( 'forbidden', 403, __( 'You do not have permission for this action.', 'appointbridge' ) );
						}
					}
					return true;
				},
				'callback'            => static function ( \WP_REST_Request $request ) use ( $callback, $capability ): \WP_REST_Response {
					try {
						return rest_ensure_response( $callback( new Request( $request ) ) );
					} catch ( \Throwable $failure ) {
						return self::failure( $failure, null === $capability && $failure instanceof HttpFailure );
					}
				},
			)
		);
	}

	public static function receipt( array $saved ): \WP_REST_Response {
		return new \WP_REST_Response(
			array(
				'reference'   => $saved['reference'],
				'received_at' => $saved['received_at'],
				'status'      => $saved['status'],
			),
			$saved['replayed'] ? 200 : 201
		);
	}

	public static function preflight( mixed $result, \WP_REST_Server $server, \WP_REST_Request $request ): mixed {
		if ( null !== $result || ! self::owns( $request ) ) {
			return $result;
		}

		try {
			self::rejectAmbiguousQuery( $request );
			if ( in_array( $request->get_method(), array( 'POST', 'PUT', 'PATCH' ), true ) ) {
				( new Request( $request ) )->object();
			} elseif ( '' !== $request->get_body() ) {
				throw new HttpFailure( 'invalid_input' );
			}
		} catch ( HttpFailure $failure ) {
			$public = in_array(
				strtolower( rtrim( $request->get_route(), '/' ) ),
				array( '/appointbridge/v1/services', '/appointbridge/v1/staff', '/appointbridge/v1/availability', '/appointbridge/v1/booking-context', '/appointbridge/v1/bookings' ),
				true
			);
			return self::failure( $failure, $public );
		}
		return $result;
	}

	/** Common cache policy also applies to core authentication and routing errors. */
	public static function noStore( \WP_REST_Response $response, \WP_REST_Server $server, \WP_REST_Request $request ): \WP_REST_Response {
		if ( self::owns( $request ) ) {
			$response->header( 'Cache-Control', 'private, no-store, max-age=0' );
		}
		return $response;
	}

	private static function isSameOrigin( string $origin ): bool {
		$client = wp_parse_url( $origin );
		$site   = wp_parse_url( rest_url() );
		if ( ! is_array( $client ) || ! is_array( $site ) || array_diff( array_keys( $client ), array( 'scheme', 'host', 'port' ) ) ) {
			return false;
		}

		$scheme  = strtolower( $site['scheme'] ?? '' );
		$default = 'https' === $scheme ? 443 : 80;
		return in_array( $scheme, array( 'http', 'https' ), true ) && strtolower( $client['scheme'] ?? '' ) === $scheme
			&& strtolower( $client['host'] ?? '' ) === strtolower( $site['host'] ?? '' )
			&& ( $client['port'] ?? $default ) === ( $site['port'] ?? $default );
	}

	private static function owns( \WP_REST_Request $request ): bool {
		$route = strtolower( $request->get_route() );
		return '/' . self::NAMESPACE === $route || str_starts_with( $route, '/' . self::NAMESPACE . '/' );
	}

	private static function rejectAmbiguousQuery( \WP_REST_Request $request ): void {
		if ( null !== $request->get_header( 'X-HTTP-Method-Override' ) ) {
			throw new HttpFailure( 'invalid_input' );
		}

		// PHP may discard duplicates or normalize punctuation before WordPress sees them.
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Raw keys are decoded and strictly checked below.
		$raw = isset( $_SERVER['QUERY_STRING'] ) && is_string( $_SERVER['QUERY_STRING'] ) ? wp_unslash( $_SERVER['QUERY_STRING'] ) : '';
		if ( strlen( $raw ) > 2048 ) {
			throw new HttpFailure( 'invalid_input' );
		}
		$seen = array();
		foreach ( explode( '&', $raw ) as $field ) {
			if ( '' === $field ) {
				continue;
			}
			$key = urldecode( explode( '=', $field, 2 )[0] );
			if ( 1 !== preg_match( '/\A[a-zA-Z][a-zA-Z0-9_]*\z/D', $key ) || isset( $seen[ $key ] ) ) {
				throw new HttpFailure( 'invalid_input' );
			}
			$seen[ $key ] = true;
		}
	}

	private static function permissionError( string $reason, int $status, string $message ): \WP_Error {
		return new \WP_Error( 'appointbridge_' . $reason, $message, array( 'status' => $status ) );
	}

	private static function failure( \Throwable $failure, bool $charge = false ): \WP_REST_Response {
		if ( $charge ) {
			try {
				Services::chargeMalformed();
			} catch ( \Throwable $admissionFailure ) {
				$failure = $admissionFailure;
			}
		}

		$reason = match ( true ) {
			$failure instanceof HttpFailure, $failure instanceof BookingFailure, $failure instanceof NotificationFailure => $failure->reason,
			$failure instanceof CatalogException => $failure->getMessage(),
			$failure instanceof \InvalidArgumentException => 'invalid_input',
			$failure instanceof MaintenanceException => 'maintenance',
			$failure instanceof DatabaseException => $failure->isCommitOutcomeUnknown() ? 'outcome_unknown' : 'temporarily_unavailable',
			default => 'internal_error',
		};

		list( $status, $message ) = match ( $reason ) {
			'invalid_input' => array( 400, __( 'Check the request and try again.', 'appointbridge' ) ),
			'unsupported_media_type' => array( 415, __( 'Send the request as JSON.', 'appointbridge' ) ),
			'request_too_large' => array( 413, __( 'The request body is too large.', 'appointbridge' ) ),
			'forbidden' => array( 403, __( 'You do not have permission for this action.', 'appointbridge' ) ),
			'not_found' => array( 404, __( 'The record was not found.', 'appointbridge' ) ),
			'slot_unavailable' => array( 409, __( 'This appointment time is unavailable.', 'appointbridge' ) ),
			'stale_version' => array( 409, __( 'The record changed. Refresh it and try again.', 'appointbridge' ) ),
			'idempotency_mismatch' => array( 409, __( 'This booking key already belongs to a different request.', 'appointbridge' ) ),
			'replay_unavailable' => array( 409, __( 'This booking key is no longer available.', 'appointbridge' ) ),
			'notice_unavailable' => array( 503, __( 'Online booking is unavailable until a privacy notice is published.', 'appointbridge' ) ),
			'policy_conflict' => array( 409, __( 'This action conflicts with the current booking rules or reservations.', 'appointbridge' ) ),
			'notification_in_progress' => array( 409, __( 'A notification is still being processed or needs reconciliation. Resolve it before changing this booking contact.', 'appointbridge' ) ),
			'rate_limited' => array( 429, __( 'Too many requests. Try again later.', 'appointbridge' ) ),
			'maintenance' => array( 503, __( 'Booking is temporarily unavailable for maintenance.', 'appointbridge' ) ),
			'temporarily_unavailable' => array( 503, __( 'The service is temporarily unavailable.', 'appointbridge' ) ),
			'outcome_unknown' => array( 503, __( 'The result is unknown. Retry a booking submission with its original key and data. Refresh an administration record before trying an update again.', 'appointbridge' ) ),
			default => array( 500, __( 'The request could not be completed.', 'appointbridge' ) ),
		};
		// An unrecognized application reason must never escape as a public error code.
		if ( 500 === $status ) {
			$reason = 'internal_error';
		}
		$response = new \WP_REST_Response(
			array(
				'code'    => 'appointbridge_' . $reason,
				'message' => $message,
				'data'    => array( 'status' => $status ),
			),
			$status
		);
		if ( 429 === $status || 503 === $status ) {
			$response->header( 'Retry-After', 429 === $status ? '60' : '5' );
		}
		return $response;
	}
}
