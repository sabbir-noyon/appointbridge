<?php

declare(strict_types=1);

namespace SabbirTechLabs\AppointBridge\Infrastructure\Database;

final class DatabaseException extends \RuntimeException {

	public function __construct(
		string $message,
		int $code = 0,
		private readonly bool $commitOutcomeUnknown = false,
	) {
		parent::__construct( $message, $code );
	}

	public function isCommitOutcomeUnknown(): bool {
		return $this->commitOutcomeUnknown;
	}
}
