<?php
/**
 * Stable admission order for authoritative operations.
 *
 * @package AppointBridge
 */

declare(strict_types=1);

namespace SabbirTechLabs\AppointBridge\Infrastructure\Database;

final class Transactions {
	public function __construct(
		private readonly Connection $connection,
		private readonly TableNames $tables
	) {}

	public function read( callable $operation ): mixed {
		return $this->run( $operation, false );
	}

	public function write( callable $operation ): mixed {
		return $this->run( $operation, true );
	}

	/**
	 * Keep the reader lock and the snapshot on the same session. Writers
	 * lock the separate mutation singleton before reading business data.
	 *
	 * @param callable $operation Internal repository operation.
	 * @param bool     $write      Whether to acquire the mutation guard.
	 */
	private function run( callable $operation, bool $write ): mixed {
		for ( $attempt = 0; ; ++$attempt ) {
			$this->connection->begin();

			try {
				return $this->admitAndRun( $operation, $write );
			} catch ( \Throwable $failure ) {
				$retry = $write && $attempt < 2 && $failure instanceof DatabaseException
					&& ! $failure->isCommitOutcomeUnknown() && in_array( $failure->getCode(), array( 1205, 1213 ), true );
				try {
					$this->connection->rollback();
				} catch ( \Throwable ) {
					$this->connection->close();
					throw $failure;
				}
				if ( ! $retry ) {
					throw $failure;
				}

				// No locks are held while staggering a replay of the entire operation.
				usleep( random_int( 10000, 30000 ) * ( $attempt + 1 ) );
			}
		}
	}

	private function admitAndRun( callable $operation, bool $write ): mixed {
		$gate = $this->connection->select(
			'SELECT owner, schema_version, maintenance FROM ' . $this->tables->sql( 'schema_gate' ) .
			' WHERE id = 1 LOCK IN SHARE MODE'
		);

		if ( count( $gate ) !== 1 || SchemaDefinition::OWNER !== $gate[0]['owner']
			|| SchemaDefinition::VERSION !== (int) $gate[0]['schema_version'] || 0 !== (int) $gate[0]['maintenance']
		) {
			throw new MaintenanceException( 'The AppointBridge schema is not ready.' );
		}

		if ( $write ) {
			$guard = $this->connection->select(
				'SELECT id FROM ' . $this->tables->sql( 'mutation_guard' ) . ' WHERE id = 1 FOR UPDATE'
			);
			if ( count( $guard ) !== 1 ) {
				throw new MaintenanceException( 'The AppointBridge mutation guard is missing.' );
			}
		}

		$result = $operation( $this->connection );
		$this->connection->commit();

		return $result;
	}
}
