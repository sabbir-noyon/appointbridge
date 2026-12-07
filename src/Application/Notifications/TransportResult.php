<?php
/**
 * Outcomes reported by a notification transport.
 *
 * @package AppointBridge
 */

declare(strict_types=1);

namespace SabbirTechLabs\AppointBridge\Application\Notifications;

enum TransportResult {
	case Accepted;
	case Rejected;
	case Ambiguous;
}
