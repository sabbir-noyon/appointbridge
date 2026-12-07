<?php
/**
 * AppointBridge privacy queries and guarded data changes.
 *
 * @package AppointBridge
 */

declare(strict_types=1);

namespace SabbirTechLabs\AppointBridge\Application\Privacy;

use SabbirTechLabs\AppointBridge\Application\Booking\BookingFailure;
use SabbirTechLabs\AppointBridge\Application\Booking\BookingStore;
use SabbirTechLabs\AppointBridge\Application\Notifications\OutboxState;
use SabbirTechLabs\AppointBridge\Infrastructure\Database\Connection;
use SabbirTechLabs\AppointBridge\Infrastructure\Database\TableNames;

final class PrivacyStore {
	// A missing terminal timestamp fails closed.
	private const TERMINAL = '(b.status IN (' . BookingStore::CANCELLED . ', ' . BookingStore::COMPLETED . ', ' . BookingStore::NO_SHOW . ') AND b.terminal_utc IS NOT NULL)';

	public function __construct( private readonly TableNames $tables ) {}

	public function exportProfile( Connection $db, #[\SensitiveParameter] string $key ): ?array {
		return $db->select(
			'SELECT CAST(id AS CHAR) AS id, name, email, phone, created_utc, updated_utc FROM ' . $this->tables->sql( 'customers' ) .
			' WHERE email_key = ? AND erased_utc IS NULL',
			array( $key )
		)[0] ?? null;
	}

	public function exportSnapshots( Connection $db, #[\SensitiveParameter] string $key, int $limit, int $offset ): array {
		return $db->select(
			'SELECT CAST(b.id AS CHAR) AS id, LOWER(HEX(public_ref)) AS reference, contact_name, contact_email, contact_phone,' .
			' service_name, staff_name, status, start_utc, end_utc, zone, offset_seconds, duration_minutes, created_utc, terminal_utc,' .
			' privacy_notice_version, acknowledged_utc FROM ' . $this->tables->sql( 'bookings' ) . ' b' .
			' WHERE b.contact_email_key = ? AND b.erased_utc IS NULL ORDER BY b.id LIMIT ? OFFSET ?',
			array( $key, $limit, $offset )
		);
	}

	public function eligibleForErasure( Connection $db, #[\SensitiveParameter] string $key, int $limit ): array {
		return $db->select(
			'SELECT CAST(b.id AS CHAR) AS id FROM ' . $this->tables->sql( 'bookings' ) . ' b' .
			' WHERE b.contact_email_key = ? AND b.erased_utc IS NULL AND ' . self::TERMINAL .
			' AND NOT ' . $this->blockedSend() . ' ORDER BY b.id LIMIT ?',
			array( $key, $limit )
		);
	}

	public function eligibleForRetention( Connection $db, string $cutoff, int $limit ): array {
		return $db->select(
			'SELECT CAST(b.id AS CHAR) AS id, CAST(b.customer_id AS CHAR) AS customer_id FROM ' . $this->tables->sql( 'bookings' ) . ' b' .
			' WHERE b.erased_utc IS NULL AND b.terminal_utc <= ? AND ' . self::TERMINAL .
			' AND NOT ' . $this->blockedSend() . ' ORDER BY b.terminal_utc, b.id LIMIT ?',
			array( $cutoff, $limit )
		);
	}

	public function hasProtectedSnapshot( Connection $db, #[\SensitiveParameter] string $key ): bool {
		return (bool) $db->select(
			'SELECT 1 FROM ' . $this->tables->sql( 'bookings' ) . ' b' .
			' WHERE b.contact_email_key = ? AND b.erased_utc IS NULL AND NOT ' . self::TERMINAL . ' LIMIT 1',
			array( $key )
		);
	}

	public function hasBlockedSnapshot( Connection $db, #[\SensitiveParameter] string $key ): bool {
		return (bool) $db->select(
			'SELECT 1 FROM ' . $this->tables->sql( 'bookings' ) . ' b' .
			' WHERE b.contact_email_key = ? AND b.erased_utc IS NULL AND ' . $this->blockedSend() . ' LIMIT 1',
			array( $key )
		);
	}

	public function retentionDays( Connection $db ): int {
		$row  = $db->select( 'SELECT retention_days FROM ' . $this->tables->sql( 'mutation_guard' ) . ' WHERE id = 1' )[0] ?? array();
		$days = (int) ( $row['retention_days'] ?? 0 );
		if ( $days < 1 || $days > 3650 ) {
			throw new BookingFailure( 'temporarily_unavailable' );
		}
		return $days;
	}

	/** @param list<string> $bookings Bookings from the guarded, bounded selection. */
	public function eraseSnapshots( Connection $db, array $bookings, string $now ): void {
		if ( ! $bookings ) {
			return;
		}
		$ids   = self::idPlaceholders( $bookings );
		$count = $db->execute(
			'UPDATE ' . $this->tables->sql( 'bookings' ) . ' b' .
			' SET public_ref = NULL, customer_id = NULL, contact_name = NULL, contact_email = NULL, contact_email_key = NULL,' .
			' contact_phone = NULL, erased_utc = ?, updated_utc = ?, version = LEAST(version + 1, 4294967295),' .
			' contact_revision = LEAST(contact_revision + 1, 4294967295)' .
			' WHERE b.id IN (' . $ids . ') AND b.erased_utc IS NULL AND ' . self::TERMINAL . ' AND NOT ' . $this->blockedSend(),
			array_merge( array( $now, $now ), $bookings )
		);
		if ( count( $bookings ) !== $count ) {
			throw new BookingFailure( 'policy_conflict' );
		}

		$db->execute(
			'UPDATE ' . $this->tables->sql( 'booking_requests' ) .
			' SET tombstone = 1, fingerprint = NULL, receipt_ref = NULL, receipt_created_utc = NULL, booking_id = NULL' .
			' WHERE booking_id IN (' . $ids . ')',
			$bookings
		);
		$outbox = $this->tables->sql( 'notification_outbox' );
		$db->execute(
			'DELETE r FROM ' . $this->tables->sql( 'outbox_resolutions' ) . ' r' .
			' INNER JOIN ' . $outbox . ' o ON o.id = r.outbox_id WHERE o.booking_id IN (' . $ids . ')',
			$bookings
		);
		$db->execute( 'DELETE FROM ' . $outbox . ' WHERE booking_id IN (' . $ids . ')', $bookings );
	}

	/** @return array{removed:bool,retained:bool} */
	public function eraseMatchedProfile( Connection $db, #[\SensitiveParameter] string $key, string $now ): array {
		$customer = $this->tables->sql( 'customers' );
		$row      = $db->select(
			'SELECT CAST(id AS CHAR) AS id FROM ' . $customer . ' WHERE email_key = ? AND erased_utc IS NULL',
			array( $key )
		)[0] ?? null;
		if ( null === $row ) {
			return array(
				'removed'  => false,
				'retained' => false,
			);
		}
		$id        = $row['id'];
		$protected = $db->select(
			'SELECT 1 FROM ' . $this->tables->sql( 'bookings' ) . ' b' .
			' WHERE b.customer_id = CAST(? AS UNSIGNED) AND b.erased_utc IS NULL' .
			' AND (NOT ' . self::TERMINAL . ' OR ' . $this->blockedSend() . ') LIMIT 1',
			array( $id )
		);
		if ( $protected ) {
			return array(
				'removed'  => false,
				'retained' => true,
			);
		}
		if ( ! $this->deleteOrphans( $db, array( $id ) ) ) {
			// Keep an anonymous foreign grouping for snapshots with a different contact identity.
			$db->execute(
				'UPDATE ' . $customer . ' SET name = NULL, email = NULL, email_key = NULL, phone = NULL,' .
				' erased_utc = ?, updated_utc = ?, version = LEAST(version + 1, 4294967295) WHERE id = CAST(? AS UNSIGNED)',
				array( $now, $now, $id )
			);
		}
		return array(
			'removed'  => true,
			'retained' => false,
		);
	}

	/** @param list<?string> $customers Candidate profiles from bookings anonymized in this batch. */
	public function deleteOrphans( Connection $db, array $customers ): int {
		$customers = array_values( array_unique( array_filter( $customers, static fn ( ?string $id ): bool => null !== $id ) ) );
		if ( ! $customers ) {
			return 0;
		}
		return $db->execute(
			'DELETE c FROM ' . $this->tables->sql( 'customers' ) . ' c' .
			' LEFT JOIN ' . $this->tables->sql( 'bookings' ) . ' b ON b.customer_id = c.id' .
			' WHERE c.id IN (' . self::idPlaceholders( $customers ) . ') AND b.id IS NULL',
			$customers
		);
	}

	private static function idPlaceholders( array $ids ): string {
		return implode( ', ', array_fill( 0, count( $ids ), 'CAST(? AS UNSIGNED)' ) );
	}

	private function blockedSend(): string {
		// An earlier booking version may still have an armed or ambiguous transport.
		return 'EXISTS (SELECT 1 FROM ' . $this->tables->sql( 'notification_outbox' ) . ' o' .
			' WHERE o.booking_id = b.id AND o.state IN (' . OutboxState::Armed->value . ', ' . OutboxState::Ambiguous->value . '))';
	}
}
