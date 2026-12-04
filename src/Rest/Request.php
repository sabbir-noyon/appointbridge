<?php
/**
 * Read each REST parameter source independently.
 *
 * @package AppointBridge
 */

declare(strict_types=1);

namespace SabbirTechLabs\AppointBridge\Rest;

use SabbirTechLabs\AppointBridge\Application\Booking\BookingInput;

final class Request {
	public const MAX_BODY = 16384;

	private ?\stdClass $json = null;

	public function __construct( private readonly \WP_REST_Request $request ) {}

	public function query( array $allowed = array() ): array {
		$query = $this->request->get_query_params();
		if ( array_key_exists( 'rest_route', $query ) ) {
			if ( ! is_string( $query['rest_route'] ) || rtrim( $query['rest_route'], '/' ) !== rtrim( $this->request->get_route(), '/' ) ) {
				throw new HttpFailure( 'invalid_input' );
			}
			unset( $query['rest_route'] );
		}
		if ( array_diff( array_keys( $query ), $allowed ) ) {
			throw new HttpFailure( 'invalid_input' );
		}
		foreach ( $query as $value ) {
			if ( ! is_string( $value ) || strlen( $value ) > 254 ) {
				throw new HttpFailure( 'invalid_input' );
			}
		}
		return $query;
	}

	public function path( string $name ): string {
		$path = $this->request->get_url_params();
		if ( ! is_string( $path[ $name ] ?? null ) ) {
			throw new HttpFailure( 'invalid_input' );
		}
		return $path[ $name ];
	}

	public function header( string $name ): string {
		return $this->request->get_header( $name ) ?? '';
	}

	public function body( array $required, array $optional = array() ): array {
		$this->query();
		$object = $this->object();
		$keys   = array_keys( get_object_vars( $object ) );
		if ( array_diff( $keys, array_merge( $required, $optional ) ) || array_diff( $required, $keys ) ) {
			throw new HttpFailure( 'invalid_input' );
		}
		return json_decode( $this->request->get_body(), true, 32, JSON_THROW_ON_ERROR );
	}

	public function listField( string $field ): void {
		$object = $this->object();
		if ( property_exists( $object, $field ) && ! is_array( $object->$field ) ) {
			throw new HttpFailure( 'invalid_input' );
		}
	}

	public function object(): \stdClass {
		if ( null !== $this->json ) {
			return $this->json;
		}
		$raw = $this->request->get_body();
		if ( strlen( $raw ) > self::MAX_BODY ) {
			throw new HttpFailure( 'request_too_large' );
		}
		if ( 1 !== preg_match( '/\Aapplication\/json\s*(?:;\s*charset\s*=\s*(?:"utf-8"|utf-8)\s*)?\z/iD', $this->header( 'Content-Type' ) ) ) {
			throw new HttpFailure( 'unsupported_media_type' );
		}
		try {
			$parsed = json_decode( $raw, false, 32, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING );
		} catch ( \JsonException ) {
			throw new HttpFailure( 'invalid_input' );
		}
		if ( ! $parsed instanceof \stdClass ) {
			throw new HttpFailure( 'invalid_input' );
		}

		self::rejectDuplicateKeys( $raw );
		$this->json = $parsed;
		return $parsed;
	}

	public function peer(): string {
		// Use the server's transport peer only. Forwarding headers are not trusted.
		$peer = isset( $_SERVER['REMOTE_ADDR'] ) && is_string( $_SERVER['REMOTE_ADDR'] )
			? filter_var( wp_unslash( $_SERVER['REMOTE_ADDR'] ), FILTER_VALIDATE_IP )
			: false;
		if ( false === $peer ) {
			throw new HttpFailure( 'invalid_input' );
		}
		return $peer;
	}

	public static function id( mixed $value ): string {
		try {
			return BookingInput::id( $value );
		} catch ( \RuntimeException ) {
			throw new HttpFailure( 'invalid_input' );
		}
	}

	/** @return array{string,int} */
	public static function page( array $query ): array {
		$cursor = $query['cursor'] ?? '0';
		$raw    = $query['per_page'] ?? 25;
		if ( ! is_int( $raw ) && ( ! is_string( $raw ) || 1 !== preg_match( '/\A[1-9][0-9]?\z/D', $raw ) ) ) {
			throw new HttpFailure( 'invalid_input' );
		}
		$limit = (int) $raw;
		if ( $limit < 1 || $limit > 50 ) {
			throw new HttpFailure( 'invalid_input' );
		}
		return array( '0' === $cursor ? '0' : self::id( $cursor ), $limit );
	}

	/** JSON has already passed PHP's structural parser. Track only object keys. */
	private static function rejectDuplicateKeys( string $raw ): void {
		if ( false === preg_match_all( '~"(?:[^"\\\\]|\\\\.)*"|[{}\[\]:,]~s', $raw, $matches ) ) {
			throw new HttpFailure( 'invalid_input' );
		}

		$scopes = array();
		foreach ( $matches[0] as $index => $token ) {
			if ( '{' === $token || '[' === $token ) {
				$scopes[] = '{' === $token ? array() : null;
			} elseif ( '}' === $token || ']' === $token ) {
				array_pop( $scopes );
			} elseif ( '"' === $token[0] && ':' === ( $matches[0][ $index + 1 ] ?? '' ) ) {
				$depth = count( $scopes ) - 1;
				$key   = json_decode( $token, false, 4, JSON_THROW_ON_ERROR );
				if ( isset( $scopes[ $depth ][ $key ] ) ) {
					throw new HttpFailure( 'invalid_input' );
				}
				$scopes[ $depth ][ $key ] = true;
			}
		}
	}
}
