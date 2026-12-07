<?php
/**
 * Booking request normalization and validation.
 *
 * @package AppointBridge
 */

declare(strict_types=1);

namespace SabbirTechLabs\AppointBridge\Application\Booking;

final class BookingInput {
	/** @return array<string, int|string|null> */
	public static function create( #[\SensitiveParameter] array $input ): array {
		$allowed = array( 'service_id', 'staff_id', 'start_utc', 'name', 'email', 'phone', 'privacy_acknowledged', 'privacy_notice_version', 'honeypot' );
		if ( array_diff( array_keys( $input ), $allowed ) || true !== ( $input['privacy_acknowledged'] ?? null )
			|| ! is_int( $input['privacy_notice_version'] ?? null ) || $input['privacy_notice_version'] < 1
			|| $input['privacy_notice_version'] > 4294967295 || ( array_key_exists( 'honeypot', $input ) && '' !== $input['honeypot'] )
		) {
			throw new BookingFailure( 'invalid_input' );
		}

		return array(
			'service_id' => self::id( $input['service_id'] ?? null ),
			'staff_id'   => self::id( $input['staff_id'] ?? null ),
			'start_utc'  => self::instant( $input['start_utc'] ?? null )->format( 'Y-m-d\TH:i:s\Z' ),
		) + self::contact( $input['name'] ?? null, $input['email'] ?? null, $input['phone'] ?? null ) + array(
			'privacy_notice_version' => $input['privacy_notice_version'],
		);
	}

	/** @return array{name: string, email: string, email_key: string, phone: ?string} */
	public static function contact( #[\SensitiveParameter] mixed $name, #[\SensitiveParameter] mixed $email, #[\SensitiveParameter] mixed $phone ): array {
		$name  = self::text( $name, 120 );
		$email = self::text( $email, 254 );
		$phone = self::text( $phone ?? '', 32 );
		if ( '' === $name || 1 !== preg_match( '/\A[\x21-\x7e]+\z/D', $email ) || ! filter_var( $email, FILTER_VALIDATE_EMAIL ) ) {
			throw new BookingFailure( 'invalid_input' );
		}
		return array(
			'name'      => $name,
			'email'     => $email,
			'email_key' => strtolower( $email ),
			'phone'     => '' === $phone ? null : $phone,
		);
	}

	public static function id( mixed $value ): string {
		if ( ! is_string( $value ) || 1 !== preg_match( '/\A[1-9][0-9]{0,19}\z/D', $value )
			|| ( 20 === strlen( $value ) && strcmp( $value, '18446744073709551615' ) > 0 )
		) {
			throw new BookingFailure( 'invalid_input' );
		}
		return $value;
	}

	public static function instant( mixed $value ): \DateTimeImmutable {
		if ( ! is_string( $value ) || 1 !== preg_match( '/\A[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:00Z\z/D', $value ) ) {
			throw new BookingFailure( 'invalid_input' );
		}
		$date = \DateTimeImmutable::createFromFormat( '!Y-m-d\TH:i:s\Z', $value, new \DateTimeZone( 'UTC' ) );
		if ( ! $date || $date->format( 'Y-m-d\TH:i:s\Z' ) !== $value
			|| '00' !== $date->format( 's' ) || 0 !== (int) $date->format( 'i' ) % 15
		) {
			throw new BookingFailure( 'invalid_input' );
		}
		return $date;
	}

	public static function uuidTime( string $key, int $now ): int {
		if ( 1 !== preg_match( '/\A[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/iD', $key ) ) {
			throw new BookingFailure( 'invalid_input' );
		}
		$milliseconds = (int) hexdec( substr( $key, 0, 8 ) . substr( $key, 9, 4 ) );
		$seconds      = intdiv( $milliseconds, 1000 );
		if ( $seconds > $now + 300 || $seconds + 172800 <= $now ) {
			throw new BookingFailure( 'replay_unavailable' );
		}
		return $seconds;
	}

	public static function peer( ?string $peer ): string {
		if ( null === $peer || ! filter_var( $peer, FILTER_VALIDATE_IP ) ) {
			throw new BookingFailure( 'invalid_input' );
		}
		$packed = inet_pton( $peer );
		if ( false === $packed ) {
			throw new BookingFailure( 'invalid_input' );
		}
		return str_starts_with( $packed, str_repeat( "\0", 10 ) . "\xff\xff" ) ? substr( $packed, 12 ) : $packed;
	}

	private static function text( mixed $value, int $length ): string {
		if ( ! is_string( $value ) || strlen( $value ) > $length * 4 ) {
			throw new BookingFailure( 'invalid_input' );
		}
		$value = trim( $value, ' ' );
		if ( 1 !== preg_match( '/\A[^\p{Cc}]{0,' . $length . '}\z/uD', $value ) ) {
			throw new BookingFailure( 'invalid_input' );
		}
		return $value;
	}
}
