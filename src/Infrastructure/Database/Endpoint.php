<?php

declare(strict_types=1);

namespace SabbirTechLabs\AppointBridge\Infrastructure\Database;

final readonly class Endpoint {

	private const DEFAULT_PORT = 3306;

	private function __construct(
		public string $host,
		public int $port,
		public ?string $socket,
		public ?string $caFile,
	) {
	}

	public static function parse( string $dbHost, ?string $caFile = null ): self {
		if ( preg_match( '~\Alocalhost:(/(?!/)[^\x00-\x1f\x7f]+)\z~iD', $dbHost, $socket ) === 1 ) {
			return new self( 'localhost', 0, $socket[1], null );
		}

		$host = $dbHost;
		$port = self::DEFAULT_PORT;
		if ( preg_match( '/\A\[([^\]]+)\](?::([1-9][0-9]{0,4}))?\z/D', $dbHost, $parts ) === 1 ) {
			$host = $parts[1];
			$port = isset( $parts[2] ) ? (int) $parts[2] : $port;
			if ( ! filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ) {
				throw new DatabaseException( 'Invalid bracketed database host.' );
			}
		} elseif ( preg_match( '/\A([^:]+):([1-9][0-9]{0,4})\z/D', $dbHost, $parts ) === 1 ) {
			$host = $parts[1];
			$port = (int) $parts[2];
		}

		if ( filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ) {
			// mysqlnd uses brackets to distinguish IPv6 address colons from the port.
			$host = '[' . $host . ']';
		} elseif ( ! self::isTcpName( $host ) ) {
			throw new DatabaseException( 'Invalid or unsupported database host.' );
		}

		if ( $port > 65535 ) {
			throw new DatabaseException( 'Invalid database port.' );
		}

		if ( null === $caFile || ! self::isAbsoluteFilePath( $caFile ) ) {
			throw new DatabaseException( 'A trusted CA file is required for database TCP connections.' );
		}

		return new self( $host, $port, null, $caFile );
	}

	private static function isTcpName( string $host ): bool {
		if ( filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ) {
			return true;
		}

		// mysqlnd gives localhost special socket semantics. Numeric shorthand can resolve as IPv4.
		if (
			strcasecmp( $host, 'localhost' ) === 0 ||
			preg_match( '/\A(?:[0-9.]+|0x[0-9a-f]+)\z/iD', $host ) === 1
		) {
			return false;
		}

		return strlen( $host ) <= 253 && preg_match(
			'/\A[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)*\z/iD',
			$host,
		) === 1;
	}

	private static function isAbsoluteFilePath( string $path ): bool {
		return preg_match( '~\A(?:/(?!/)|[a-z]:[/\\\\])[^\x00-\x1f\x7f]+\z~iD', $path ) === 1;
	}
}
