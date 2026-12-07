<?php
/**
 * Plain-text messages from a guarded booking snapshot.
 *
 * @package AppointBridge
 */

declare(strict_types=1);

namespace SabbirTechLabs\AppointBridge\Application\Notifications;

use SabbirTechLabs\AppointBridge\Application\Booking\BookingStore;

final class MessageFactory {
	public static function create( #[\SensitiveParameter] array $booking, string $business ): MailMessage {
		$pending = BookingStore::PENDING === (int) $booking['status'];
		$copy    = match ( $booking['event_code'] ) {
			BookingStore::CREATED         => array(
				__( 'Booking request received', 'appointbridge' ),
				$pending ? __( 'We received your request. Your appointment is pending confirmation.', 'appointbridge' )
					: __( 'This message acknowledges that we received your booking request.', 'appointbridge' ),
			),
			BookingStore::CONFIRMED_EVENT => array(
				__( 'Appointment confirmed', 'appointbridge' ),
				__( 'We received your booking request and confirmed your appointment.', 'appointbridge' ),
			),
			BookingStore::CANCELLED_EVENT => array(
				__( 'Appointment cancelled', 'appointbridge' ),
				__( 'Your appointment has been cancelled.', 'appointbridge' ),
			),
			BookingStore::RESCHEDULED     => array(
				__( 'Appointment rescheduled', 'appointbridge' ),
				$pending ? __( 'We received your request and changed the requested time. Your appointment is pending confirmation.', 'appointbridge' )
					: __( 'Your confirmed appointment has moved to the time below.', 'appointbridge' ),
			),
			default                        => throw new \LogicException( 'Unknown appointment notification event.' ),
		};

		$timestamp = ( new \DateTimeImmutable( $booking['start_utc'], new \DateTimeZone( 'UTC' ) ) )->getTimestamp();
		$offset    = self::offset( (int) $booking['offset_seconds'] );
		$zone      = new \DateTimeZone( $offset );
		$lines     = array(
			$copy[1],
			'',
			/* translators: %s is the service name. */
			sprintf( __( 'Service — %s', 'appointbridge' ), $booking['service_name'] ),
			/* translators: %s is the staff display name. */
			sprintf( __( 'Staff — %s', 'appointbridge' ), $booking['staff_name'] ),
			/* translators: 1: Appointment date. 2: Appointment time. 3: Booked time zone. 4: UTC offset. */
			sprintf( __( 'Appointment — %1$s at %2$s (%3$s, UTC%4$s)', 'appointbridge' ), wp_date( (string) get_option( 'date_format' ), $timestamp, $zone ), wp_date( (string) get_option( 'time_format' ), $timestamp, $zone ), $booking['zone'], $offset ),
		);
		if ( is_string( $booking['reference'] ) && '' !== $booking['reference'] ) {
			/* translators: %s is the opaque booking reference. */
			$lines[] = sprintf( __( 'Booking reference — %s', 'appointbridge' ), $booking['reference'] );
		}
		$lines[] = '';
		$lines[] = '' === trim( $business ) ? __( 'Contact the business directly if you need help with this booking.', 'appointbridge' )
			/* translators: %s is the business name. */
			: sprintf( __( 'Contact %s directly if you need help with this booking.', 'appointbridge' ), $business );

		return new MailMessage( $booking['contact_email'], $copy[0], implode( "\n", $lines ) );
	}

	private static function offset( int $seconds ): string {
		$minutes = intdiv( abs( $seconds ), 60 );
		return sprintf( '%s%02d:%02d', 0 > $seconds ? '-' : '+', intdiv( $minutes, 60 ), $minutes % 60 );
	}
}
