<?php
/**
 * Read projection for the service catalog.
 *
 * @package AppointBridge
 */

declare(strict_types=1);

namespace SabbirTechLabs\AppointBridge\Infrastructure\Database;

final class ServiceRepository {
	public function __construct(
		private readonly Transactions $transactions,
		private readonly TableNames $tables
	) {}

	public function activePage( string $afterId = '0', int $limit = 25 ): array {
		if ( ! preg_match( '/\A(?:0|[1-9][0-9]{0,19})\z/D', $afterId )
			|| ( 20 === strlen( $afterId ) && strcmp( $afterId, '18446744073709551615' ) > 0 )
			|| $limit < 1 || $limit > 50
		) {
			throw new \InvalidArgumentException( 'Invalid service page bounds.' );
		}

		return $this->transactions->read(
			fn ( Connection $connection ): array => $connection->select(
				'SELECT CAST(s.id AS CHAR) AS id, name, description, duration_minutes, display_price FROM ' .
				$this->tables->sql( 'services' ) . ' s WHERE active = 1 AND s.id > CAST(? AS UNSIGNED) ORDER BY s.id LIMIT ?',
				array( $afterId, $limit )
			)
		);
	}
}
