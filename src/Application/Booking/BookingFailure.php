<?php
/**
 * Safe booking rejection codes for application adapters.
 *
 * @package AppointBridge
 */

declare(strict_types=1);

namespace SabbirTechLabs\AppointBridge\Application\Booking;

final class BookingFailure extends \RuntimeException {
	public function __construct( public readonly string $reason ) {
		parent::__construct( $reason );
	}
}
