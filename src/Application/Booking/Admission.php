<?php
/**
 * Guarded fixed-window counters. Raw peers and contacts are never recorded.
 *
 * @package AppointBridge
 */

declare(strict_types=1);

namespace SabbirTechLabs\AppointBridge\Application\Booking;

use SabbirTechLabs\AppointBridge\Infrastructure\Database\Connection;
use SabbirTechLabs\AppointBridge\Infrastructure\Database\TableNames;

final class Admission {
	private const SITE            = 1;
	private const AVAILABILITY_IP = 2;
	private const CREATE_SITE     = 3;
	private const CREATE_IP       = 4;
	private const CREATE_EMAIL    = 5;
	private const REPLAY_IP       = 6;

	public function __construct( private readonly TableNames $tables ) {}

	public function coarse( Connection $connection, int $now, #[\SensitiveParameter] array $policy ): bool {
		if ( ! $this->charge( $connection, self::SITE, $now, 60, (int) $policy['read_site_limit'], 'site', $policy['hmac_key'] ) ) {
			return false;
		}
		$this->prune( $connection, $now );
		return true;
	}

	public function prune( Connection $connection, int $now ): void {
		$timestamp = gmdate( 'Y-m-d H:i:s', $now );
		$connection->execute( 'DELETE FROM ' . $this->tables->sql( 'rate_counters' ) . ' WHERE expires_utc <= ? ORDER BY expires_utc, bucket_kind, window_start_utc, subject_digest LIMIT 500', array( $timestamp ) );
		$connection->execute( 'DELETE FROM ' . $this->tables->sql( 'booking_requests' ) . ' WHERE expires_utc <= ? ORDER BY expires_utc, scope_digest, key_hash LIMIT 500', array( $timestamp ) );
	}

	public function availability( Connection $connection, int $now, #[\SensitiveParameter] array $policy, #[\SensitiveParameter] string $peer ): bool {
		return $this->charge( $connection, self::AVAILABILITY_IP, $now, 60, (int) $policy['read_ip_limit'], $peer, $policy['hmac_key'] );
	}

	public function replay( Connection $connection, int $now, #[\SensitiveParameter] array $policy, #[\SensitiveParameter] string $peer ): bool {
		return $this->charge( $connection, self::REPLAY_IP, $now, 900, (int) $policy['replay_ip_limit'], $peer, $policy['hmac_key'] );
	}

	public function creation( Connection $connection, int $now, #[\SensitiveParameter] array $policy, #[\SensitiveParameter] string $peer, #[\SensitiveParameter] string $email ): bool {
		$connection->execute( 'SAVEPOINT ab_creation_limits' );
		if ( ! $this->charge( $connection, self::CREATE_SITE, $now, 3600, (int) $policy['create_site_limit'], 'site', $policy['hmac_key'] )
			|| ! $this->charge( $connection, self::CREATE_IP, $now, 900, (int) $policy['create_ip_limit'], $peer, $policy['hmac_key'] )
			|| ! $this->charge( $connection, self::CREATE_EMAIL, $now, 3600, (int) $policy['create_email_limit'], $email, $policy['hmac_key'] )
		) {
			$connection->execute( 'ROLLBACK TO SAVEPOINT ab_creation_limits' );
			$connection->execute( 'RELEASE SAVEPOINT ab_creation_limits' );
			return false;
		}
		$connection->execute( 'RELEASE SAVEPOINT ab_creation_limits' );
		return true;
	}

	private function charge( Connection $connection, int $kind, int $now, int $seconds, int $limit, #[\SensitiveParameter] string $subject, #[\SensitiveParameter] string $key ): bool {
		$start    = intdiv( $now, $seconds ) * $seconds;
		$window   = gmdate( 'Y-m-d H:i:s', $start );
		$digest   = hash_hmac( 'sha256', 'rate:' . $kind . ':' . $start . ':' . $subject, $key, true );
		$table    = $this->tables->sql( 'rate_counters' );
		$params   = array( $kind, $window, $digest );
		$previous = $connection->select( 'SELECT count FROM ' . $table . ' WHERE bucket_kind = ? AND window_start_utc = ? AND subject_digest = ?', $params );
		if ( (int) ( $previous[0]['count'] ?? 0 ) >= $limit ) {
			return false;
		}
		$connection->execute(
			'INSERT INTO ' . $table . ' (bucket_kind, window_start_utc, subject_digest, expires_utc, count) VALUES (?, ?, ?, ?, 1) ON DUPLICATE KEY UPDATE count = count + 1',
			array_merge( $params, array( gmdate( 'Y-m-d H:i:s', $start + $seconds ) ) )
		);
		return true;
	}
}
