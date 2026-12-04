<?php
/**
 * Request-scoped access to existing application services.
 *
 * @package AppointBridge
 */

declare(strict_types=1);

namespace SabbirTechLabs\AppointBridge\Rest;

use SabbirTechLabs\AppointBridge\Application\Booking\Admission;
use SabbirTechLabs\AppointBridge\Application\Booking\BookingEngine;
use SabbirTechLabs\AppointBridge\Application\Booking\BookingStore;
use SabbirTechLabs\AppointBridge\Application\Catalog\Catalog;
use SabbirTechLabs\AppointBridge\Infrastructure\Database\Connection;
use SabbirTechLabs\AppointBridge\Infrastructure\Database\Lifecycle;
use SabbirTechLabs\AppointBridge\Infrastructure\Database\TableNames;
use SabbirTechLabs\AppointBridge\Infrastructure\Database\Transactions;

final class Services {
	public static function read( callable $operation ): mixed {
		return self::using(
			static fn ( Transactions $tx, TableNames $tables ): mixed =>
				$tx->read( static fn ( Connection $db ): mixed => $operation( $db, $tables ) )
		);
	}

	public static function write( callable $operation ): mixed {
		return self::using(
			static fn ( Transactions $tx, TableNames $tables ): mixed =>
				$tx->write( static fn ( Connection $db ): mixed => $operation( $db, $tables ) )
		);
	}

	public static function booking( callable $operation ): mixed {
		return self::using(
			static fn ( Transactions $tx, TableNames $tables ): mixed => $operation( new BookingEngine( $tx, $tables ) )
		);
	}

	public static function catalog( callable $operation ): mixed {
		return self::using(
			static fn ( Transactions $tx, TableNames $tables ): mixed => $operation( new Catalog( $tx, $tables ) )
		);
	}

	/** Charge requests rejected before an application intake method could run. */
	public static function chargeMalformed(): void {
		$accepted = self::write(
			static function ( Connection $db, TableNames $tables ): bool {
				$policy = ( new BookingStore( $tables ) )->policy( $db );
				return ( new Admission( $tables ) )->coarse( $db, time(), $policy );
			}
		);
		if ( ! $accepted ) {
			throw new HttpFailure( 'rate_limited' );
		}
	}

	private static function using( callable $operation ): mixed {
		$db = Connection::fromWordPress();
		try {
			$tables = Lifecycle::tableNames();
			return $operation( new Transactions( $db, $tables ), $tables );
		} finally {
			$db->close();
		}
	}
}
