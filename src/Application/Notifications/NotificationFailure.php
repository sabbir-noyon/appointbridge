<?php
/**
 * Safe notification operation failure codes.
 *
 * @package AppointBridge
 */

declare(strict_types=1);

namespace SabbirTechLabs\AppointBridge\Application\Notifications;

final class NotificationFailure extends \RuntimeException {
	public function __construct( public readonly string $reason ) {
		parent::__construct( $reason );
	}
}
