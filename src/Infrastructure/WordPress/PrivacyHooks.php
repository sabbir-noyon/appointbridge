<?php
/**
 * WordPress personal-data exporter and eraser.
 *
 * @package AppointBridge
 */

declare(strict_types=1);

namespace SabbirTechLabs\AppointBridge\Infrastructure\WordPress;

use SabbirTechLabs\AppointBridge\Application\Booking\BookingStore;
use SabbirTechLabs\AppointBridge\Application\Privacy\Privacy;

final class PrivacyHooks {
	public static function register(): void {
		add_filter( 'wp_privacy_personal_data_exporters', self::exporters( ... ) );
		add_filter( 'wp_privacy_personal_data_erasers', self::erasers( ... ) );
	}

	public static function exporters( array $exporters ): array {
		$exporters['appointbridge'] = array(
			'exporter_friendly_name' => __( 'AppointBridge', 'appointbridge' ),
			'callback'               => self::export( ... ),
		);
		return $exporters;
	}

	public static function erasers( array $erasers ): array {
		$erasers['appointbridge'] = array(
			'eraser_friendly_name' => __( 'AppointBridge', 'appointbridge' ),
			'callback'             => self::erase( ... ),
		);
		return $erasers;
	}

	public static function export( #[\SensitiveParameter] string $email, int $page = 1 ): array|\WP_Error {
		try {
			$result = Operations::privacy( static fn ( Privacy $privacy ): array => $privacy->exportPage( $email, $page ) );
		} catch ( \Throwable ) {
			return self::unavailable();
		}

		$items = array();
		if ( null !== $result['customer'] ) {
			$items[] = self::item(
				'appointbridge-profile',
				__( 'AppointBridge customer profile', 'appointbridge' ),
				$result['customer'],
				array(
					'name'        => __( 'Name', 'appointbridge' ),
					'email'       => __( 'Email address', 'appointbridge' ),
					'phone'       => __( 'Telephone', 'appointbridge' ),
					'created_utc' => __( 'Profile created (UTC)', 'appointbridge' ),
					'updated_utc' => __( 'Profile updated (UTC)', 'appointbridge' ),
				)
			);
		}

		$labels = array(
			'reference'              => __( 'Booking reference', 'appointbridge' ),
			'contact_name'           => __( 'Booking contact name', 'appointbridge' ),
			'contact_email'          => __( 'Booking contact email', 'appointbridge' ),
			'contact_phone'          => __( 'Booking contact telephone', 'appointbridge' ),
			'service_name'           => __( 'Service', 'appointbridge' ),
			'staff_name'             => __( 'Staff', 'appointbridge' ),
			'status'                 => __( 'Status', 'appointbridge' ),
			'start_utc'              => __( 'Appointment start (UTC)', 'appointbridge' ),
			'end_utc'                => __( 'Appointment end (UTC)', 'appointbridge' ),
			'zone'                   => __( 'Booking time zone', 'appointbridge' ),
			'offset_seconds'         => __( 'UTC offset (seconds)', 'appointbridge' ),
			'duration_minutes'       => __( 'Duration (minutes)', 'appointbridge' ),
			'created_utc'            => __( 'Booking created (UTC)', 'appointbridge' ),
			'terminal_utc'           => __( 'Booking closed (UTC)', 'appointbridge' ),
			'privacy_notice_version' => __( 'Privacy notice version', 'appointbridge' ),
			'acknowledged_utc'       => __( 'Privacy notice acknowledged (UTC)', 'appointbridge' ),
		);
		foreach ( $result['bookings'] as $booking ) {
			$booking['status'] = match ( (int) $booking['status'] ) {
				BookingStore::PENDING   => __( 'Pending', 'appointbridge' ),
				BookingStore::CONFIRMED => __( 'Confirmed', 'appointbridge' ),
				BookingStore::CANCELLED => __( 'Cancelled', 'appointbridge' ),
				BookingStore::COMPLETED => __( 'Completed', 'appointbridge' ),
				BookingStore::NO_SHOW   => __( 'No show', 'appointbridge' ),
				default                => __( 'Unknown status', 'appointbridge' ),
			};
			$items[] = self::item( 'appointbridge-bookings', __( 'AppointBridge booking contact records', 'appointbridge' ), $booking, $labels );
		}
		return array(
			'data' => $items,
			'done' => $result['done'],
		);
	}

	public static function erase( #[\SensitiveParameter] string $email ): array|\WP_Error {
		try {
			$result = Operations::privacy( static fn ( Privacy $privacy ): array => $privacy->erasePage( $email ) );
		} catch ( \Throwable ) {
			return self::unavailable();
		}

		$messages = array();
		if ( $result['retained_bookings'] ) {
			$messages[] = __( 'AppointBridge kept contact information for pending or confirmed bookings. Resolve those bookings before trying again.', 'appointbridge' );
		}
		if ( $result['retained_notifications'] ) {
			$messages[] = __( 'AppointBridge kept contact information while a notification is in progress or awaiting reconciliation.', 'appointbridge' );
		}
		if ( $result['retained_customer'] ) {
			$messages[] = __( 'AppointBridge kept a customer profile needed by a protected booking.', 'appointbridge' );
		}
		return array(
			'items_removed'  => $result['bookings_removed'] > 0 || $result['customers_removed'] > 0,
			'items_retained' => ! empty( $messages ),
			'messages'       => $messages,
			'done'           => $result['done'],
		);
	}

	private static function item( string $group, string $label, #[\SensitiveParameter] array $record, array $labels ): array {
		$data = array();
		foreach ( $labels as $key => $field ) {
			if ( isset( $record[ $key ] ) ) {
				$data[] = array(
					'name'  => $field,
					'value' => esc_html( (string) $record[ $key ] ),
				);
			}
		}
		return array(
			'group_id'    => $group,
			'group_label' => $label,
			'item_id'     => $group . '-' . $record['id'],
			'data'        => $data,
		);
	}

	private static function unavailable(): \WP_Error {
		return new \WP_Error( 'appointbridge_privacy_unavailable', __( 'AppointBridge could not complete this privacy operation. Try again when the site is available.', 'appointbridge' ) );
	}
}
