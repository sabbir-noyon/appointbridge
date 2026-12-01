<?php

declare(strict_types=1);

namespace SabbirTechLabs\AppointBridge\Infrastructure\Database;

// phpcs:disable WordPress.PHP.NoSilencedErrors.Discouraged -- Each native call is checked without emitting diagnostics that may contain credentials or contact values.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- This adapter throws fixed internal messages and integer driver codes. Presentation is handled by callers.

/** An owned, nonpersistent session for AppointBridge's authoritative tables. */
final class Connection {

	private const LOCK_TIMEOUT = 3;
	private const SQL_MODE     = 'STRICT_ALL_TABLES,NO_ENGINE_SUBSTITUTION,ERROR_FOR_DIVISION_BY_ZERO,NO_ZERO_DATE,NO_ZERO_IN_DATE';

	private bool $transactionActive = false;

	private function __construct( private ?\mysqli $link ) {
	}

	public static function fromWordPress(): self {
		global $wpdb;

		$dropIn = defined( 'WP_CONTENT_DIR' ) ? WP_CONTENT_DIR . '/db.php' : '';
		if (
			! is_object( $wpdb ) || get_class( $wpdb ) !== \wpdb::class ||
			( '' !== $dropIn && ( is_file( $dropIn ) || is_link( $dropIn ) ) ) ||
			( function_exists( 'is_multisite' ) && is_multisite() )
		) {
			throw new DatabaseException( 'This WordPress database configuration is unsupported.' );
		}

		foreach ( array( 'DB_HOST', 'DB_NAME', 'DB_USER', 'DB_PASSWORD' ) as $setting ) {
			if ( ! defined( $setting ) || ! is_string( constant( $setting ) ) ) {
				throw new DatabaseException( 'The WordPress database configuration is incomplete.' );
			}
		}

		$caFile = defined( 'APPOINTBRIDGE_DB_CA_FILE' ) ? APPOINTBRIDGE_DB_CA_FILE : null;
		if ( null !== $caFile && ! is_string( $caFile ) ) {
			throw new DatabaseException( 'Invalid database CA configuration.' );
		}

		return self::open( Endpoint::parse( DB_HOST, $caFile ), DB_NAME, DB_USER, DB_PASSWORD );
	}

	public static function open(
		Endpoint $endpoint,
		string $database,
		#[\SensitiveParameter] string $username,
		#[\SensitiveParameter] string $password,
	): self {
		// phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_get_client_info -- An owned mysqlnd session keeps core's reconnect behavior outside transactions.
		if ( ! extension_loaded( 'mysqli' ) || ! str_starts_with( mysqli_get_client_info(), 'mysqlnd' ) ) {
			throw new DatabaseException( 'AppointBridge requires the mysqli mysqlnd driver.' );
		}
		if ( '' === $database || '' === $username || str_contains( $database . $username . $password, "\0" ) ) {
			throw new DatabaseException( 'Invalid database connection configuration.' );
		}

		if ( null !== $endpoint->socket && 'Windows' === PHP_OS_FAMILY ) {
			throw new DatabaseException( 'The Unix socket transport is unavailable on this runtime.' );
		}

		// phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_init -- The transaction and migrations share this owned physical session.
		$handle = mysqli_init();
		if ( ! $handle instanceof \mysqli ) {
			throw new DatabaseException( 'Could not initialize the database session.' );
		}

		$connection = new self( $handle );
		try {
			$connection->connect( $endpoint, $database, $username, $password );
			$connection->initializeSession( $database, null === $endpoint->socket );
		} catch ( \mysqli_sql_exception $error ) {
			$connection->close();
			throw new DatabaseException( 'Could not establish the database session.', $error->getCode() );
		} catch ( \Throwable $error ) {
			$connection->close();
			throw $error;
		}

		return $connection;
	}

	private function connect(
		Endpoint $endpoint,
		string $database,
		#[\SensitiveParameter] string $username,
		#[\SensitiveParameter] string $password,
	): void {
		$handle = $this->handle();
		if (
			! @$handle->options( MYSQLI_OPT_CONNECT_TIMEOUT, self::LOCK_TIMEOUT ) ||
			! @$handle->options( MYSQLI_OPT_READ_TIMEOUT, 15 ) ||
			! @$handle->options( MYSQLI_OPT_LOCAL_INFILE, false )
		) {
			throw new DatabaseException( 'Could not configure the database driver.' );
		}

		$flags = 0;
		if ( null === $endpoint->socket ) {
			if (
				! extension_loaded( 'openssl' ) || ! defined( 'MYSQLI_CLIENT_SSL_VERIFY_SERVER_CERT' ) ||
				null === $endpoint->caFile || ! is_file( $endpoint->caFile ) || ! is_readable( $endpoint->caFile ) ||
				! @$handle->ssl_set( null, null, $endpoint->caFile, null, null )
			) {
				throw new DatabaseException( 'Verified database TLS is unavailable.' );
			}
			$flags = MYSQLI_CLIENT_SSL | MYSQLI_CLIENT_SSL_VERIFY_SERVER_CERT;
		}

		if ( ! @$handle->real_connect( $endpoint->host, $username, $password, $database, $endpoint->port, $endpoint->socket, $flags ) ) {
			throw new DatabaseException( 'Could not establish the database session.', $handle->connect_errno );
		}
	}

	private function initializeSession( string $database, bool $requireTls ): void {
		$handle = $this->handle();
		if ( $requireTls ) {
			$status = $this->select( "SHOW SESSION STATUS WHERE Variable_name IN ('Ssl_cipher', 'Ssl_version')" );
			$tls    = array_column( $status, 'Value', 'Variable_name' );
			if ( empty( $tls['Ssl_cipher'] ) || ! in_array( $tls['Ssl_version'] ?? '', array( 'TLSv1.2', 'TLSv1.3' ), true ) ) {
				throw new DatabaseException( 'The database session is missing verified TLS.' );
			}
		} elseif ( false === stripos( $handle->host_info, 'via UNIX socket' ) ) {
			throw new DatabaseException( 'The database session is missing its Unix socket transport.' );
		}

		$version = $handle->server_info;
		$mariaDb = preg_match( '/\A(?:5\.5\.5-)?10\.11\.\d+.*MariaDB/i', $version ) === 1;
		$mysql   = preg_match( '/\A8\.4\.\d+(?:\.\d+)?(?:-[a-z0-9._+-]+)?\z/iD', $version ) === 1
			&& false === stripos( $version, 'MariaDB' );
		if ( ! $mariaDb && ! $mysql ) {
			throw new DatabaseException( 'The database server version is unsupported.' );
		}

		$primary  = $mysql ? '@@GLOBAL.read_only OR @@GLOBAL.super_read_only' : '@@GLOBAL.read_only';
		$identity = $this->select( 'SELECT DATABASE() AS db_name, (' . $primary . ') AS is_read_only' )[0] ?? array();
		if ( ( $identity['db_name'] ?? null ) !== $database || '0' !== (string) ( $identity['is_read_only'] ?? '' ) ) {
			throw new DatabaseException( 'The configured database is not the expected writable primary.' );
		}

		if ( ! @$handle->set_charset( 'utf8mb4' ) ) {
			throw new DatabaseException( 'Could not configure the database character set.', $handle->errno );
		}
		$this->execute( "SET SESSION time_zone = '+00:00'" );
		$this->execute( "SET SESSION sql_mode = '" . self::SQL_MODE . "'" );
		$this->execute( 'SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ' );
		$this->execute( 'SET SESSION innodb_lock_wait_timeout = ' . self::LOCK_TIMEOUT );
		$this->execute( 'SET SESSION lock_wait_timeout = ' . self::LOCK_TIMEOUT );
		$this->verifySession( $mysql );
	}

	private function verifySession( bool $mysql ): void {
		$isolation = $mysql ? '@@SESSION.transaction_isolation' : '@@SESSION.tx_isolation';
		$settings  = $this->select(
			'SELECT @@SESSION.time_zone AS time_zone, @@SESSION.sql_mode AS sql_mode, '
			. '@@SESSION.innodb_lock_wait_timeout AS row_timeout, @@SESSION.lock_wait_timeout AS metadata_timeout, '
			. '@@SESSION.character_set_connection AS charset, @@SESSION.autocommit AS autocommit, '
			. $isolation . ' AS isolation_level',
		)[0] ?? array();

		$sqlModes = explode( ',', (string) ( $settings['sql_mode'] ?? '' ) );
		if (
			! isset( $settings['time_zone'], $settings['charset'], $settings['isolation_level'], $settings['autocommit'] ) ||
			'+00:00' !== $settings['time_zone'] || 'utf8mb4' !== $settings['charset'] ||
			'REPEATABLE-READ' !== $settings['isolation_level'] || '1' !== (string) $settings['autocommit'] ||
			self::LOCK_TIMEOUT !== (int) ( $settings['row_timeout'] ?? 0 ) ||
			self::LOCK_TIMEOUT !== (int) ( $settings['metadata_timeout'] ?? 0 ) ||
			array_diff( explode( ',', self::SQL_MODE ), $sqlModes ) !== array()
		) {
			throw new DatabaseException( 'The required database session settings could not be verified.' );
		}
	}

	/**
	 * @param list<int|float|string|bool|null> $values
	 * @return list<array<string, mixed>>
	 */
	public function select( string $sql, #[\SensitiveParameter] array $values = array() ): array {
		return $this->query( $sql, $values, true );
	}

	/** @param list<int|float|string|bool|null> $values */
	public function execute( string $sql, #[\SensitiveParameter] array $values = array() ): int {
		return $this->query( $sql, $values, false );
	}

	/**
	 * @param list<int|float|string|bool|null> $values
	 * @return list<array<string, mixed>>|int
	 */
	private function query( string $sql, #[\SensitiveParameter] array $values, bool $expectsRows ): array|int {
		if ( ! array_is_list( $values ) ) {
			throw new DatabaseException( 'Database parameters must be positional.' );
		}
		foreach ( $values as $value ) {
			if ( null !== $value && ! is_scalar( $value ) ) {
				throw new DatabaseException( 'Invalid database parameter.' );
			}
		}

		$handle = $this->handle();
		try {
			// MySQL's prepared protocol does not accept savepoint commands. This grammar carries no values.
			if (
				! $expectsRows && array() === $values &&
				1 === preg_match( '/\A(?:SAVEPOINT|ROLLBACK TO SAVEPOINT|RELEASE SAVEPOINT) [a-z_][a-z0-9_]{0,63}\z/iD', $sql )
			) {
				if ( ! $this->transactionActive ) {
					throw new DatabaseException( 'Savepoint operations require an active database transaction.' );
				}
				if ( true !== @$handle->query( $sql ) ) {
					throw new DatabaseException( 'The database operation failed.', $handle->errno );
				}
				return 0;
			}

			$statement = @$handle->prepare( $sql );
			if ( ! $statement instanceof \mysqli_stmt ) {
				throw new DatabaseException( 'The database operation failed.', $handle->errno );
			}

			try {
				if ( ! @$statement->execute( $values ) ) {
					throw new DatabaseException( 'The database operation failed.', $statement->errno );
				}

				if ( ! $expectsRows ) {
					if ( ! is_int( $statement->affected_rows ) || 0 !== $statement->field_count ) {
						throw new DatabaseException( 'The database operation did not report an affected row count.' );
					}
					return $statement->affected_rows;
				}

				$result = @$statement->get_result();
				if ( ! $result instanceof \mysqli_result ) {
					throw new DatabaseException( 'The database operation failed.', $statement->errno );
				}

				try {
					return $result->fetch_all( MYSQLI_ASSOC );
				} finally {
					$result->free();
				}
			} finally {
				@$statement->close();
			}
		} catch ( \mysqli_sql_exception $error ) {
			if ( self::indicatesConnectionLoss( $error->getCode(), $error->getSqlState() ) ) {
				$this->close();
			}
			throw new DatabaseException( 'The database operation failed.', $error->getCode() );
		} catch ( DatabaseException $error ) {
			if ( self::indicatesConnectionLoss( $error->getCode(), '' ) ) {
				$this->close();
			}
			throw $error;
		}
	}

	private static function indicatesConnectionLoss( int $code, string $sqlState ): bool {
		return str_starts_with( $sqlState, '08' ) || in_array( $code, array( 1053, 1927, 2006, 2013, 2055, 4031 ), true );
	}

	public function begin(): void {
		if ( $this->transactionActive ) {
			throw new DatabaseException( 'A database transaction is already active.' );
		}

		$handle = $this->handle();
		try {
			if ( ! @$handle->begin_transaction() ) {
				throw new DatabaseException( 'Could not begin the database transaction.', $handle->errno );
			}
		} catch ( \mysqli_sql_exception $error ) {
			$this->close();
			throw new DatabaseException( 'Could not begin the database transaction.', $error->getCode() );
		} catch ( DatabaseException $error ) {
			$this->close();
			throw $error;
		}

		$this->transactionActive = true;
	}

	public function commit(): void {
		if ( ! $this->transactionActive ) {
			throw new DatabaseException( 'There is no active database transaction to commit.' );
		}

		$handle = $this->handle();
		try {
			if ( ! @$handle->commit() ) {
				throw new DatabaseException( 'The database commit outcome is unknown.', $handle->errno, true );
			}
		} catch ( \mysqli_sql_exception $error ) {
			$this->close();
			throw new DatabaseException( 'The database commit outcome is unknown.', $error->getCode(), true );
		} catch ( DatabaseException $error ) {
			$this->close();
			throw $error;
		}

		$this->transactionActive = false;
	}

	public function rollback(): void {
		if ( ! $this->transactionActive ) {
			return;
		}

		$handle = $this->handle();
		try {
			if ( ! @$handle->rollback() ) {
				throw new DatabaseException( 'Could not roll back the database transaction.', $handle->errno );
			}
		} catch ( \mysqli_sql_exception $error ) {
			$this->close();
			throw new DatabaseException( 'Could not roll back the database transaction.', $error->getCode() );
		} catch ( DatabaseException $error ) {
			$this->close();
			throw $error;
		}

		$this->transactionActive = false;
	}

	public function close(): void {
		$handle                  = $this->link;
		$this->link              = null;
		$this->transactionActive = false;

		if ( null !== $handle ) {
			try {
				@$handle->close();
			} catch ( \mysqli_sql_exception | \Error ) {
				// The session is already unusable. Preserve the original failure for the caller.
			}
		}
	}

	private function handle(): \mysqli {
		return $this->link ?? throw new DatabaseException( 'The database session is closed.' );
	}
}
