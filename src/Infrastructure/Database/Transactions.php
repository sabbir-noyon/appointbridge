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
		$this->connection->begin();

		try {
			$gate = $this->connection->select(
				'SELECT owner, schema_version, maintenance FROM ' . $this->tables->sql( 'schema_gate' ) .
				' WHERE id = 1 LOCK IN SHARE MODE'
			);

			if ( count( $gate ) !== 1 || SchemaDefinition::OWNER !== $gate[0]['owner']
				|| SchemaDefinition::VERSION !== (int) $gate[0]['schema_version'] || 0 !== (int) $gate[0]['maintenance']
			) {
				throw new \RuntimeException( 'The AppointBridge schema is not ready.' );
			}

			if ( $write ) {
				$guard = $this->connection->select(
					'SELECT id FROM ' . $this->tables->sql( 'mutation_guard' ) . ' WHERE id = 1 FOR UPDATE'
				);
				if ( count( $guard ) !== 1 ) {
					throw new \RuntimeException( 'The AppointBridge mutation guard is missing.' );
				}
			}

			$result = $operation( $this->connection );
			$this->connection->commit();

			return $result;
		} catch ( \Throwable $failure ) {
			try {
				$this->connection->rollback();
			} catch ( \Throwable ) {
				$this->connection->close();
			}
			throw $failure;
		}
	}
}
