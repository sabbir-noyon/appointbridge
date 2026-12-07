<?php
/**
 * Guarded personal-data access, erasure and retention.
 *
 * @package AppointBridge
 */

declare(strict_types=1);

namespace SabbirTechLabs\AppointBridge\Application\Privacy;

use SabbirTechLabs\AppointBridge\Application\Booking\BookingFailure;
use SabbirTechLabs\AppointBridge\Infrastructure\Database\Connection;
use SabbirTechLabs\AppointBridge\Infrastructure\Database\TableNames;
use SabbirTechLabs\AppointBridge\Infrastructure\Database\Transactions;

final class Privacy {
	private const BATCH_SIZE = 50;

	private readonly PrivacyStore $store;
	private readonly \Closure $clock;

	public function __construct( private readonly Transactions $transactions, TableNames $tables, ?\Closure $clock = null ) {
		$this->store = new PrivacyStore( $tables );
		$this->clock = $clock ?? static fn (): \DateTimeImmutable => new \DateTimeImmutable( 'now', new \DateTimeZone( 'UTC' ) );
	}

	/**
	 * WordPress supplies the page number, starting at one. A profile and a
	 * snapshot are independently matched and projected, with no group join.
	 *
	 * @return array{customer:?array,bookings:array,done:bool}
	 */
	public function exportPage( #[\SensitiveParameter] string $email, int $page = 1 ): array {
		$key = self::emailKey( $email );
		if ( $page < 1 || $page - 1 > intdiv( PHP_INT_MAX, self::BATCH_SIZE ) ) {
			throw new BookingFailure( 'invalid_input' );
		}
		$offset = ( $page - 1 ) * self::BATCH_SIZE;
		return $this->transactions->read(
			function ( Connection $db ) use ( $key, $offset ): array {
				$bookings = $this->store->exportSnapshots( $db, $key, self::BATCH_SIZE + 1, $offset );
				$done     = self::bounded( $bookings );
				return array(
					'customer' => 0 === $offset ? $this->store->exportProfile( $db, $key ) : null,
					'bookings' => $bookings,
					'done'     => $done,
				);
			}
		);
	}

	/**
	 * Process the first eligible rows on every call because the match shrinks.
	 * The caller reports protected records independently of page completion.
	 *
	 * @return array{bookings_removed:int,customers_removed:int,retained_bookings:bool,retained_notifications:bool,retained_customer:bool,done:bool}
	 */
	public function erasePage( #[\SensitiveParameter] string $email ): array {
		$key = self::emailKey( $email );
		return $this->transactions->write(
			function ( Connection $db ) use ( $key ): array {
				$now      = $this->now()->format( 'Y-m-d H:i:s' );
				$bookings = $this->store->eligibleForErasure( $db, $key, self::BATCH_SIZE + 1 );
				$done     = self::bounded( $bookings );
				$this->store->eraseSnapshots( $db, array_column( $bookings, 'id' ), $now );
				$profile = $this->store->eraseMatchedProfile( $db, $key, $now );
				return array(
					'bookings_removed'       => count( $bookings ),
					'customers_removed'      => (int) $profile['removed'],
					'retained_bookings'      => $this->store->hasProtectedSnapshot( $db, $key ),
					'retained_notifications' => $this->store->hasBlockedSnapshot( $db, $key ),
					'retained_customer'      => $profile['retained'],
					'done'                   => $done,
				);
			}
		);
	}

	/** @return array{bookings_removed:int,customers_removed:int,done:bool} */
	public function retentionPage(): array {
		return $this->transactions->write(
			function ( Connection $db ): array {
				$now      = $this->now();
				$cutoff   = $now->sub( new \DateInterval( 'P' . $this->store->retentionDays( $db ) . 'D' ) );
				$bookings = $this->store->eligibleForRetention( $db, $cutoff->format( 'Y-m-d H:i:s' ), self::BATCH_SIZE + 1 );
				$done     = self::bounded( $bookings );
				$this->store->eraseSnapshots( $db, array_column( $bookings, 'id' ), $now->format( 'Y-m-d H:i:s' ) );
				$removed = $this->store->deleteOrphans( $db, array_column( $bookings, 'customer_id' ) );
				return array(
					'bookings_removed'  => count( $bookings ),
					'customers_removed' => $removed,
					'done'              => $done,
				);
			}
		);
	}

	private function now(): \DateTimeImmutable {
		return ( $this->clock )()->setTimezone( new \DateTimeZone( 'UTC' ) );
	}

	private static function bounded( array &$rows ): bool {
		if ( count( $rows ) <= self::BATCH_SIZE ) {
			return true;
		}
		array_pop( $rows );
		return false;
	}

	private static function emailKey( #[\SensitiveParameter] string $email ): string {
		$email = trim( $email, ' ' );
		if ( strlen( $email ) > 254 || 1 !== preg_match( '/\A[\x21-\x7e]+\z/D', $email ) || ! filter_var( $email, FILTER_VALIDATE_EMAIL ) ) {
			throw new BookingFailure( 'invalid_input' );
		}
		return strtolower( $email );
	}
}
