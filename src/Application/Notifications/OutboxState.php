<?php
/**
 * Persistent notification states.
 *
 * @package AppointBridge
 */

declare(strict_types=1);

namespace SabbirTechLabs\AppointBridge\Application\Notifications;

enum OutboxState: int {
	case Queued     = 1;
	case Leased     = 2;
	case Armed      = 3;
	case Suppressed = 4;
	case Accepted   = 5;
	case Failed     = 6;
	case Ambiguous  = 7;
	case Retired    = 8;

	public static function label( OutboxState $state ): string {
		return strtolower( $state->name );
	}

	public static function protectsContact( OutboxState $state ): bool {
		return self::Armed === $state || self::Ambiguous === $state;
	}
}
