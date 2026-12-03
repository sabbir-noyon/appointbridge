<?php
/**
 * Fixed domain codes for catalog mutations.
 *
 * @package AppointBridge
 */

declare(strict_types=1);

namespace SabbirTechLabs\AppointBridge\Application\Catalog;

final class CatalogException extends \RuntimeException {

	public static function invalidInput(): self {
		return new self( 'invalid_input' );
	}

	public static function notFound(): self {
		return new self( 'not_found' );
	}

	public static function policyConflict(): self {
		return new self( 'policy_conflict' );
	}
}
