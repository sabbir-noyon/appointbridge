<?php
/**
 * Checked and resumable migration of AppointBridge tables.
 *
 * @package AppointBridge
 */

declare(strict_types=1);

namespace SabbirTechLabs\AppointBridge\Infrastructure\Database;

final class Schema {
	public function __construct(
		private readonly Connection $connection,
		private readonly TableNames $tables
	) {}

	public function install(): void {
		$this->exclusive(
			function (): void {
				$definitions = SchemaDefinition::tables();
				$this->ensureGate( $definitions );
				$previous = $this->changeGate( true );
				$step     = 0;

				foreach ( $definitions as $suffix => $definition ) {
					if ( ! $this->metadata( $suffix ) ) {
						$this->create( $suffix, $definition );
					} elseif ( 'bookings' === $suffix && $previous < 2 && ! $this->hasRetentionIndex() ) {
						$this->verify( $suffix, self::legacyBookings( $definition ) );
						$this->connection->execute(
							'ALTER TABLE ' . $this->tables->sql( 'bookings' ) . ' ADD KEY retention_due (erased_utc, terminal_utc, id)'
						);
					}
					$this->verify( $suffix, $definition );
					$this->connection->execute(
						'UPDATE ' . $this->tables->sql( 'schema_gate' ) . ' SET migration_step = ? WHERE id = 1',
						array( ++$step )
					);
				}

				if ( $previous < 2 ) {
					$this->suppressLegacyQueue();
				}
				$this->seedGuard();
				$this->changeGate( false );
			}
		);
	}

	public function purge(): void {
		$this->exclusive(
			function (): void {
				if ( ! $this->metadata( 'schema_gate' ) ) {
					$this->assertNamespaceEmpty();
					return;
				}

				$definitions = SchemaDefinition::tables();
				$version     = (int) ( $this->connection->select(
					'SELECT schema_version FROM ' . $this->tables->sql( 'schema_gate' ) . ' WHERE id = 1'
				)[0]['schema_version'] ?? 0 );
				$owned       = array();
				foreach ( array_reverse( $definitions, true ) as $suffix => $definition ) {
					if ( $this->metadata( $suffix ) ) {
						if ( 'bookings' === $suffix && $version < 2 && ! $this->hasRetentionIndex() ) {
							$definition = self::legacyBookings( $definition );
						}
						$this->verify( $suffix, $definition );
						$owned[] = $suffix;
					}
				}

				$this->changeGate( true, in_array( 'notification_outbox', $owned, true ) );
				foreach ( $owned as $suffix ) {
					$this->connection->execute( 'DROP TABLE ' . $this->tables->sql( $suffix ) );
				}
			}
		);
	}

	private function exclusive( callable $operation ): void {
		$row  = $this->connection->select( 'SELECT DATABASE() AS db' )[0];
		$name = 'appointbridge_' . substr( hash( 'sha256', (string) $row['db'] . '/' . $this->tables->raw( 'schema_gate' ) ), 0, 48 );
		$lock = $this->connection->select( 'SELECT GET_LOCK(?, 5) AS acquired', array( $name ) );

		if ( 1 !== (int) ( $lock[0]['acquired'] ?? 0 ) ) {
			throw new \RuntimeException( 'The AppointBridge migration lock is unavailable.' );
		}

		try {
			$operation();
		} finally {
			// A closed session already released its named lock.
			try {
				$this->connection->select( 'SELECT RELEASE_LOCK(?) AS released', array( $name ) );
			} catch ( \Throwable ) {
				$this->connection->close();
			}
		}
	}

	private function ensureGate( array $definitions ): void {
		if ( ! $this->metadata( 'schema_gate' ) ) {
			$this->assertNamespaceEmpty();
			$this->create( 'schema_gate', $definitions['schema_gate'] );
		}

		$this->verify( 'schema_gate', $definitions['schema_gate'] );
		$this->connection->execute(
			'INSERT INTO ' . $this->tables->sql( 'schema_gate' ) .
			' (id, owner, schema_version, maintenance, target_version, migration_step) VALUES (1, ?, 0, 1, ?, 0)' .
			' ON DUPLICATE KEY UPDATE id = id',
			array( SchemaDefinition::OWNER, SchemaDefinition::VERSION )
		);
	}

	private function assertNamespaceEmpty(): void {
		foreach ( TableNames::SUFFIXES as $suffix ) {
			if ( $this->metadata( $suffix ) ) {
				throw new \RuntimeException( 'AppointBridge table namespace is occupied without a schema gate.' );
			}
		}
	}

	private function changeGate( bool $maintenance, bool $protectTransport = false ): int {
		$table = $this->tables->sql( 'schema_gate' );
		$this->connection->begin();

		try {
			$rows = $this->connection->select(
				'SELECT owner, schema_version, target_version FROM ' . $table . ' WHERE id = 1 FOR UPDATE'
			);
			$gate = $rows[0] ?? array();
			if ( SchemaDefinition::OWNER !== ( $gate['owner'] ?? '' )
				|| (int) $gate['schema_version'] > SchemaDefinition::VERSION
				|| (int) $gate['target_version'] > SchemaDefinition::VERSION
			) {
				throw new \RuntimeException( 'The existing schema is not owned or supported by this version of AppointBridge.' );
			}

			if ( $maintenance ) {
				if ( $protectTransport && $this->connection->select(
					'SELECT id FROM ' . $this->tables->sql( 'notification_outbox' ) . ' WHERE state IN (3, 7) LIMIT 1'
				) ) {
					throw new \RuntimeException( 'Resolve in-flight or ambiguous notifications before purging AppointBridge data.' );
				}
				$this->connection->execute(
					'UPDATE ' . $table . ' SET maintenance = 1, target_version = ? WHERE id = 1',
					array( SchemaDefinition::VERSION )
				);
			} else {
				$this->connection->execute(
					'UPDATE ' . $table . ' SET maintenance = 0, schema_version = ?, target_version = ? WHERE id = 1',
					array( SchemaDefinition::VERSION, SchemaDefinition::VERSION )
				);
			}
			$this->connection->commit();
			return (int) $gate['schema_version'];
		} catch ( \Throwable $failure ) {
			try {
				$this->connection->rollback();
			} catch ( \Throwable ) {
				$this->connection->close();
			}
			throw $failure;
		}
	}

	private function hasRetentionIndex(): bool {
		return (bool) $this->connection->select(
			'SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ? LIMIT 1',
			array( $this->tables->raw( 'bookings' ), 'retention_due' )
		);
	}

	private static function legacyBookings( array $definition ): array {
		unset( $definition['keys']['retention_due'] );
		return $definition;
	}

	private function suppressLegacyQueue(): void {
		$table = $this->tables->sql( 'notification_outbox' );
		for ( $batch = 0; $batch < 10; ++$batch ) {
			$changed = $this->connection->execute(
				'UPDATE ' . $table . ' SET state = 4, revision = revision + 1, next_attempt_utc = NULL,' .
				' lease_token = NULL, lease_expires_utc = NULL, resolved_utc = UTC_TIMESTAMP(), updated_utc = UTC_TIMESTAMP()' .
				' WHERE state IN (1, 2) ORDER BY id LIMIT 500'
			);
			if ( $changed < 500 ) {
				return;
			}
		}
		// Leave admission closed. The next authorized upgrade pass resumes from remaining rows.
		throw new \RuntimeException( 'AppointBridge has more historical notification rows to migrate.' );
	}

	private function seedGuard(): void {
		$this->connection->execute(
			'INSERT INTO ' . $this->tables->sql( 'mutation_guard' ) .
			' (id, zone, horizon_days, notice_minutes, retention_days, mail_template_mask, privacy_notice_version,' .
			' hmac_version, hmac_key, read_ip_limit, create_ip_limit, create_site_limit, create_email_limit,' .
			' replay_ip_limit, read_site_limit, pending_day_limit, pending_site_limit)' .
			' VALUES (1, ?, 60, 60, 365, 15, 1, 1, ?, 60, 5, 30, 3, 20, 600, 6, 30) ON DUPLICATE KEY UPDATE id = id',
			array( 'UTC', random_bytes( 32 ) )
		);
	}

	private function metadata( string $suffix ): array {
		return $this->connection->select(
			'SELECT ENGINE AS engine, TABLE_COLLATION AS collation, TABLE_COMMENT AS marker FROM information_schema.TABLES' .
			' WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
			array( $this->tables->raw( $suffix ) )
		);
	}

	private function create( string $suffix, array $definition ): void {
		$parts = array();
		foreach ( $definition['columns'] as $name => $type ) {
			$parts[] = '`' . $name . '` ' . $type;
		}
		foreach ( $definition['keys'] as $name => $columns ) {
			$kind    = $this->keyKind( $name );
			$list    = '`' . str_replace( ',', '`,`', $columns ) . '`';
			$parts[] = $kind . ' (' . $list . ')';
		}
		$this->connection->execute(
			'CREATE TABLE ' . $this->tables->sql( $suffix ) . ' (' . implode( ', ', $parts ) . ')' .
			' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=' . SchemaDefinition::COLLATION .
			" COMMENT='" . SchemaDefinition::OWNER . ':' . $suffix . "'"
		);
	}

	private function verify( string $suffix, array $definition ): void {
		$metadata = $this->metadata( $suffix )[0] ?? array();
		if ( 'InnoDB' !== ( $metadata['engine'] ?? '' ) || SchemaDefinition::COLLATION !== ( $metadata['collation'] ?? '' )
			|| ! hash_equals( SchemaDefinition::OWNER . ':' . $suffix, $metadata['marker'] ?? '' )
		) {
			throw new \RuntimeException( 'An AppointBridge table has an unexpected owner, engine or collation.' );
		}

		$rawName       = $this->tables->raw( $suffix );
		$columns       = $this->connection->select(
			'SELECT COLUMN_NAME AS name, COLUMN_TYPE AS type, IS_NULLABLE AS nullable, EXTRA AS extra' .
			' FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? ORDER BY ORDINAL_POSITION',
			array( $rawName )
		);
		$actualColumns = array();
		foreach ( $columns as $column ) {
			$type                             = preg_replace( '/\b(bigint|int|smallint|tinyint)\(\d+\)/i', '$1', (string) $column['type'] );
			$extra                            = empty( $column['extra'] ) ? '' : ' ' . strtoupper( (string) $column['extra'] );
			$actualColumns[ $column['name'] ] = strtoupper( (string) $type ) . ( 'YES' === $column['nullable'] ? ' NULL' : ' NOT NULL' ) . $extra;
		}
		if ( $definition['columns'] !== $actualColumns ) {
			throw new \RuntimeException( 'An AppointBridge table has unexpected columns.' );
		}

		$indexRows  = $this->connection->select(
			'SELECT INDEX_NAME AS name, COLUMN_NAME AS col, NON_UNIQUE AS non_unique, SUB_PART AS sub_part' .
			' FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?' .
			' ORDER BY INDEX_NAME, SEQ_IN_INDEX',
			array( $rawName )
		);
		$actualKeys = array();
		foreach ( $indexRows as $index ) {
			$name          = $index['name'];
			$unique        = 'PRIMARY' === $name || str_starts_with( $name, 'UQ_' );
			$indexIsUnique = 0 === (int) $index['non_unique'];
			if ( isset( $index['sub_part'] ) || $indexIsUnique !== $unique ) {
				throw new \RuntimeException( 'An AppointBridge index has unexpected uniqueness or prefix length.' );
			}
			$actualKeys[ $name ][] = $index['col'];
		}
		$expectedKeys = $definition['keys'];
		$actualKeys   = array_map( static fn ( array $key ): string => implode( ',', $key ), $actualKeys );
		ksort( $expectedKeys );
		ksort( $actualKeys );
		if ( $expectedKeys !== $actualKeys ) {
			throw new \RuntimeException( 'An AppointBridge table has unexpected indexes.' );
		}
	}

	private function keyKind( string $name ): string {
		if ( 'PRIMARY' === $name ) {
			return 'PRIMARY KEY';
		}
		$keyword = str_starts_with( $name, 'UQ_' ) ? 'UNIQUE KEY' : 'KEY';
		return $keyword . ' `' . $name . '`';
	}
}
