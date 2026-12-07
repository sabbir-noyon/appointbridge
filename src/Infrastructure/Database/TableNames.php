<?php
/**
 * Closed list of AppointBridge table identifiers.
 *
 * @package AppointBridge
 */

declare(strict_types=1);

namespace SabbirTechLabs\AppointBridge\Infrastructure\Database;

final class TableNames {
	public const PREFIX   = 'stlabab_';
	public const SUFFIXES = array(
		'schema_gate',
		'mutation_guard',
		'services',
		'staff',
		'staff_services',
		'working_hours',
		'schedule_overrides',
		'override_windows',
		'customers',
		'bookings',
		'booking_slots',
		'booking_requests',
		'booking_events',
		'notification_outbox',
		'outbox_resolutions',
		'rate_counters',
	);

	public function __construct( private readonly string $wordpressPrefix ) {
		if ( ! preg_match( '/\A[A-Za-z0-9_]{1,37}\z/D', $wordpressPrefix ) ) {
			throw new \InvalidArgumentException( 'Unsupported WordPress table prefix.' );
		}
	}

	public function raw( string $suffix ): string {
		if ( ! in_array( $suffix, self::SUFFIXES, true ) ) {
			throw new \InvalidArgumentException( 'Unrecognized AppointBridge table.' );
		}

		return $this->wordpressPrefix . self::PREFIX . $suffix;
	}

	public function sql( string $suffix ): string {
		return '`' . $this->raw( $suffix ) . '`';
	}
}
