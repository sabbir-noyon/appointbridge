<?php
/**
 * Stable transport validation and query failures.
 *
 * @package AppointBridge
 */

declare(strict_types=1);

namespace SabbirTechLabs\AppointBridge\Rest;

final class HttpFailure extends \RuntimeException {
	public function __construct( public readonly string $reason ) {
		parent::__construct( $reason );
	}
}
