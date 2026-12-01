<?php
/**
 * Read projection for guarded booking policy.
 *
 * @package AppointBridge
 */

declare(strict_types=1);

namespace SabbirTechLabs\AppointBridge\Infrastructure\Database;

final class SettingsRepository {
	public function __construct(
		private readonly Transactions $transactions,
		private readonly TableNames $tables
	) {}

	public function bookingPolicy(): array {
		return $this->transactions->read(
			function ( Connection $connection ): array {
				$rows = $connection->select(
					'SELECT zone, horizon_days, notice_minutes, retention_days, privacy_notice_version FROM ' .
					$this->tables->sql( 'mutation_guard' ) . ' WHERE id = 1'
				);
				if ( count( $rows ) !== 1 ) {
					throw new \RuntimeException( 'The AppointBridge booking policy is missing.' );
				}
				return $rows[0];
			}
		);
	}
}
