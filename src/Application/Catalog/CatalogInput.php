<?php
/**
 * Validation shared by the internal catalog write use cases.
 *
 * @package AppointBridge
 */

declare(strict_types=1);

namespace SabbirTechLabs\AppointBridge\Application\Catalog;

use SabbirTechLabs\AppointBridge\Domain\Scheduling\Calendar;

final class CatalogInput {

	private const MAX_ID = '18446744073709551615';

	/** Bounds for the configurable fields stored in the mutation guard. */
	private const POLICY_LIMITS = array(
		'horizon_days'           => array( 0, 90 ),
		'notice_minutes'         => array( 0, 1440 ),
		'retention_days'         => array( 1, 3650 ),
		'mail_template_mask'     => array( 0, 15 ),
		'privacy_notice_version' => array( 1, 4294967295 ),
		'read_ip_limit'          => array( 1, 6000 ),
		'create_ip_limit'        => array( 1, 1000 ),
		'create_site_limit'      => array( 1, 10000 ),
		'create_email_limit'     => array( 1, 1000 ),
		'replay_ip_limit'        => array( 1, 6000 ),
		'read_site_limit'        => array( 1, 60000 ),
		'pending_day_limit'      => array( 1, 96 ),
		'pending_site_limit'     => array( 1, 10000 ),
	);

	public static function id( mixed $value ): string {
		if ( is_int( $value ) ) {
			$value = (string) $value;
		}
		if ( ! is_string( $value ) || ! preg_match( '/\A[1-9][0-9]{0,19}\z/D', $value )
			|| ( 20 === strlen( $value ) && strcmp( $value, self::MAX_ID ) > 0 )
		) {
			throw CatalogException::invalidInput();
		}
		return $value;
	}

	public static function service( array $fields ): array {
		self::requireFields( $fields, array( 'name', 'description', 'display_price', 'duration_minutes', 'active' ) );

		foreach ( $fields as $field => $value ) {
			$fields[ $field ] = match ( $field ) {
				'name'             => self::plainText( $value, 120, true ),
				'description'      => self::plainText( $value, 2000, false, true ),
				'display_price'    => null === $value ? null : self::plainText( $value, 32, false ),
				'duration_minutes' => self::duration( $value ),
				'active'           => self::active( $value ),
			};
		}
		return $fields;
	}

	public static function staff( array $fields ): array {
		self::requireFields( $fields, array( 'name', 'active', 'service_ids' ) );

		foreach ( $fields as $field => $value ) {
			$fields[ $field ] = match ( $field ) {
				'name'        => self::plainText( $value, 120, true ),
				'active'      => self::active( $value ),
				'service_ids' => self::assignments( $value ),
			};
		}
		return $fields;
	}

	public static function weekly( array $week ): array {
		foreach ( $week as $weekday => $windows ) {
			if ( ! is_int( $weekday ) || $weekday < 1 || $weekday > 7 || ! is_array( $windows ) ) {
				throw CatalogException::invalidInput();
			}
			$week[ $weekday ] = self::windows( $windows );
		}
		ksort( $week );
		return $week;
	}

	public static function windows( array $windows ): array {
		try {
			return Calendar::windows( $windows );
		} catch ( \InvalidArgumentException ) {
			throw CatalogException::invalidInput();
		}
	}

	public static function requireDate( string $date ): void {
		try {
			Calendar::date( $date );
		} catch ( \InvalidArgumentException ) {
			throw CatalogException::invalidInput();
		}
	}

	public static function policy( array $fields ): array {
		self::requireFields( $fields, array_merge( array( 'zone' ), array_keys( self::POLICY_LIMITS ) ) );

		foreach ( $fields as $field => $value ) {
			if ( 'zone' === $field ) {
				if ( ! is_string( $value ) ) {
					throw CatalogException::invalidInput();
				}
				try {
					Calendar::zone( $value );
				} catch ( \InvalidArgumentException ) {
					throw CatalogException::invalidInput();
				}
				continue;
			}
			list( $minimum, $maximum ) = self::POLICY_LIMITS[ $field ];
			if ( ! is_int( $value ) || $value < $minimum || $value > $maximum ) {
				throw CatalogException::invalidInput();
			}
		}
		return $fields;
	}

	private static function requireFields( array $fields, array $allowed ): void {
		if ( array() === $fields || array_diff( array_keys( $fields ), $allowed ) ) {
			throw CatalogException::invalidInput();
		}
	}

	private static function duration( mixed $value ): int {
		if ( ! is_int( $value ) || $value < 15 || $value > 240 || 0 !== $value % 15 ) {
			throw CatalogException::invalidInput();
		}
		return $value;
	}

	private static function active( mixed $value ): int {
		if ( ! is_bool( $value ) ) {
			throw CatalogException::invalidInput();
		}
		return (int) $value;
	}

	private static function plainText( mixed $value, int $maximum, bool $required, bool $multiline = false ): string {
		if ( ! is_string( $value ) ) {
			throw CatalogException::invalidInput();
		}
		$controls = $multiline ? '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/' : '/[\x00-\x1F\x7F]/';
		if ( preg_match( $controls, $value ) ) {
			throw CatalogException::invalidInput();
		}
		$value  = trim( $value );
		$length = preg_match_all( '/./us', $value );
		if ( false === $length || $length > $maximum || ( $required && 0 === $length ) ) {
			throw CatalogException::invalidInput();
		}
		return $value;
	}

	private static function assignments( mixed $value ): array {
		if ( ! is_array( $value ) || ! array_is_list( $value ) || count( $value ) > 100 ) {
			throw CatalogException::invalidInput();
		}
		$ids = array_map( self::id( ... ), $value );
		if ( count( array_unique( $ids ) ) !== count( $ids ) ) {
			throw CatalogException::invalidInput();
		}
		sort( $ids, SORT_STRING );
		return $ids;
	}
}
