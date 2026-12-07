<?php
/**
 * Core appointment use cases.
 *
 * @package AppointBridge
 */

declare(strict_types=1);

namespace SabbirTechLabs\AppointBridge\Application\Booking;

use SabbirTechLabs\AppointBridge\Domain\Scheduling\Calendar;
use SabbirTechLabs\AppointBridge\Infrastructure\Database\Connection;
use SabbirTechLabs\AppointBridge\Infrastructure\Database\TableNames;
use SabbirTechLabs\AppointBridge\Infrastructure\Database\Transactions;

final class BookingEngine {
	private readonly BookingStore $store;
	private readonly Admission $admission;

	/** The caller must authorize non-null actor IDs and supply only the trusted transport peer. */
	public function __construct(
		private readonly Transactions $transactions,
		TableNames $tables,
		private readonly ?\Closure $clock = null
	) {
		$this->store     = new BookingStore( $tables );
		$this->admission = new Admission( $tables );
	}

	public function create(
		#[\SensitiveParameter] array $input,
		#[\SensitiveParameter] string $key,
		#[\SensitiveParameter] ?string $peer = null,
		?string $actorId = null,
		bool $noticeAvailable = true
	): array {
		$actor  = null === $actorId ? null : BookingInput::id( $actorId );
		$result = $this->transactions->write(
			function ( Connection $db ) use ( $input, $key, $peer, $actor, $noticeAvailable ): array|BookingFailure {
				$now    = $this->now();
				$policy = $this->store->policy( $db );
				if ( null === $actor && ! $this->admission->coarse( $db, $now->getTimestamp(), $policy ) ) {
					return new BookingFailure( 'rate_limited' );
				}

				if ( null !== $actor ) {
					$this->admission->prune( $db, $now->getTimestamp() );
				}

				try {
					$payload     = BookingInput::create( $input );
					$issued      = BookingInput::uuidTime( $key, $now->getTimestamp() );
					$client      = null === $actor ? BookingInput::peer( $peer ) : '';
					$hmac        = $policy['hmac_key'];
					$scope       = hash_hmac( 'sha256', 'scope:' . ( null === $actor ? 'guest' : 'admin:' . $actor ), $hmac, true );
					$keyHash     = hash_hmac( 'sha256', 'key:' . strtolower( $key ), $hmac, true );
					$fingerprint = hash_hmac( 'sha256', 'request:' . json_encode( $payload, JSON_THROW_ON_ERROR ), $hmac, true );

					$requestTable = $this->store->table( 'booking_requests' );
					$existing     = $db->select(
						'SELECT fingerprint, receipt_ref, receipt_created_utc, expires_utc, tombstone FROM ' . $requestTable . ' WHERE scope_digest = ? AND key_hash = ?',
						array( $scope, $keyHash )
					);
					$timestamp    = $now->format( 'Y-m-d H:i:s' );
					if ( $existing ) {
						if ( null === $actor && ! $this->admission->replay( $db, $now->getTimestamp(), $policy, $client ) ) {
							return new BookingFailure( 'rate_limited' );
						}
						return $this->replay( $existing[0], $fingerprint, $timestamp );
					}

					if ( null === $actor && ! $this->admission->creation( $db, $now->getTimestamp(), $policy, $client, $payload['email_key'] ) ) {
						return new BookingFailure( 'rate_limited' );
					}

					if ( ! $noticeAvailable ) {
						return new BookingFailure( 'notice_unavailable' );
					}

					if ( $payload['privacy_notice_version'] !== (int) $policy['privacy_notice_version'] ) {
						return new BookingFailure( 'policy_conflict' );
					}

					$db->execute( 'SAVEPOINT ab_booking_intent' );
					try {
						$result = $this->createBooking( $db, $payload, $actor, $policy, $now );
						$db->execute(
							'INSERT INTO ' . $requestTable . ' (scope_digest, key_hash, fingerprint, booking_id, receipt_ref, receipt_created_utc, created_utc, expires_utc, tombstone)' .
							' VALUES (?, ?, ?, ?, ?, ?, ?, ?, 0)',
							array( $scope, $keyHash, $fingerprint, $result['id'], $result['reference'], $timestamp, $timestamp, gmdate( 'Y-m-d H:i:s', $issued + 172800 ) )
						);
					} catch ( BookingFailure $rejection ) {
						$db->execute( 'ROLLBACK TO SAVEPOINT ab_booking_intent' );
						$db->execute( 'RELEASE SAVEPOINT ab_booking_intent' );
						return $rejection;
					}

					$db->execute( 'RELEASE SAVEPOINT ab_booking_intent' );
					return $this->receipt( $result['reference'], $timestamp, false );
				} catch ( BookingFailure $rejection ) {
					// Ordinary rejections preserve charges; database errors still roll back everything.
					return $rejection;
				}
			}
		);

		if ( $result instanceof BookingFailure ) {
			throw $result;
		}
		return $result;
	}

	public function availability( string $serviceId, string $staffId, string $day, #[\SensitiveParameter] string $peer ): array {
		$result = $this->transactions->write(
			function ( Connection $db ) use ( $serviceId, $staffId, $day, $peer ): array|BookingFailure {
				$now    = $this->now();
				$policy = $this->store->policy( $db );
				if ( ! $this->admission->coarse( $db, $now->getTimestamp(), $policy ) ) {
					return new BookingFailure( 'rate_limited' );
				}

				try {
					$client = BookingInput::peer( $peer );
					if ( ! $this->admission->availability( $db, $now->getTimestamp(), $policy, $client ) ) {
						return new BookingFailure( 'rate_limited' );
					}

					$service    = BookingInput::id( $serviceId );
					$staff      = BookingInput::id( $staffId );
					$assignment = $this->store->assignment( $db, $service, $staff );
					$windows    = $this->store->windows( $db, $staff, $day );
					$slots      = Calendar::availability( $day, $policy['zone'], $windows, (int) $assignment['duration_minutes'], $now, (int) $policy['notice_minutes'], (int) $policy['horizon_days'] );
					return array(
						'date'                   => $day,
						'zone'                   => $policy['zone'],
						'privacy_notice_version' => (int) $policy['privacy_notice_version'],
						'slots'                  => $this->unoccupied( $db, $staff, $slots ),
					);
				} catch ( \InvalidArgumentException ) {
					return new BookingFailure( 'invalid_input' );
				} catch ( BookingFailure $rejection ) {
					return $rejection;
				}
			}
		);
		if ( $result instanceof BookingFailure ) {
			throw $result;
		}
		return $result;
	}

	/** List authoritative move targets without releasing the existing booking. */
	public function rescheduleAvailability( string $id, int $expected, string $staffId, string $day ): array {
		$id    = BookingInput::id( $id );
		$staff = BookingInput::id( $staffId );
		$this->requireVersion( $expected );
		Calendar::date( $day );

		return $this->transactions->read(
			function ( Connection $db ) use ( $id, $expected, $staff, $day ): array {
				$now     = $this->now();
				$booking = $this->store->booking( $db, $id, $expected );
				$status  = (int) $booking['status'];
				$this->requireMovable( $booking, $status, $now->format( 'Y-m-d H:i:s' ) );
				$policy = $this->store->policy( $db );
				$this->store->assignment( $db, $booking['service_id'], $staff );
				if ( BookingStore::PENDING === $status ) {
					$this->store->pendingCap( $db, $staff, $day, $now, $policy, $id );
				}

				$windows = $this->store->windows( $db, $staff, $day );
				$slots   = Calendar::availability( $day, $policy['zone'], $windows, (int) $booking['duration_minutes'], $now, (int) $policy['notice_minutes'], (int) $policy['horizon_days'] );
				return array(
					'date'  => $day,
					'zone'  => $policy['zone'],
					'slots' => $this->unoccupied( $db, $staff, $slots, $id ),
				);
			}
		);
	}

	/** Return non-identifying integrity counts for trusted operational callers. */
	public function integrityCounts(): array {
		return $this->transactions->read(
			function ( Connection $db ): array {
				$now = $this->now()->format( 'Y-m-d H:i:s' );
				return $this->store->integrityCounts( $db, $now );
			}
		);
	}

	public function transition( string $id, int $expected, string $target, string $actorId, ?int $reason = null ): array {
		$id    = BookingInput::id( $id );
		$actor = BookingInput::id( $actorId );
		$this->requireVersion( $expected );
		$next = match ( $target ) {
			'confirmed' => BookingStore::CONFIRMED,
			'cancelled' => BookingStore::CANCELLED,
			'completed' => BookingStore::COMPLETED,
			'no_show' => BookingStore::NO_SHOW,
			default => throw new BookingFailure( 'invalid_input' ),
		};
		if ( null !== $reason && ( BookingStore::CANCELLED !== $next || ! in_array( $reason, array( 1, 2, 3, 4 ), true ) ) ) {
			throw new BookingFailure( 'invalid_input' );
		}

		return $this->transactions->write(
			function ( Connection $db ) use ( $id, $expected, $next, $target, $actor, $reason ): array {
				$now     = $this->now()->format( 'Y-m-d H:i:s' );
				$booking = $this->store->booking( $db, $id, $expected );
				$from    = (int) $booking['status'];
				$event   = match ( $next ) {
					BookingStore::CONFIRMED => BookingStore::PENDING === $from && $now < $booking['start_utc'] ? BookingStore::CONFIRMED_EVENT : null,
					BookingStore::CANCELLED => ( BookingStore::CONFIRMED === $from || ( BookingStore::PENDING === $from && ( $now < $booking['start_utc'] || null !== $reason ) ) ) ? BookingStore::CANCELLED_EVENT : null,
					BookingStore::COMPLETED => BookingStore::CONFIRMED === $from && $now >= $booking['end_utc'] ? BookingStore::COMPLETED_EVENT : null,
					BookingStore::NO_SHOW => BookingStore::CONFIRMED === $from && $now >= $booking['end_utc'] ? BookingStore::NO_SHOW_EVENT : null,
				};
				if ( null === $event ) {
					throw new BookingFailure( 'policy_conflict' );
				}

				$terminal = BookingStore::CONFIRMED !== $next;
				$db->execute(
					'UPDATE ' . $this->store->table( 'bookings' ) . ' SET status = ?, version = ?, terminal_utc = ?, updated_utc = ? WHERE id = CAST(? AS UNSIGNED)',
					array( $next, $expected + 1, $terminal ? $now : null, $now, $id )
				);
				if ( $terminal ) {
					$this->store->release( $db, $id );
				}
				$policy = $this->store->policy( $db );
				$this->store->record( $db, $id, $expected + 1, $event, $actor, $from, $next, $reason, (int) $booking['contact_revision'], (int) $policy['mail_template_mask'], $now );
				return array(
					'id'      => $id,
					'version' => $expected + 1,
					'status'  => $target,
				);
			}
		);
	}

	public function reschedule( string $id, int $expected, string $staffId, string $startUtc, string $actorId ): array {
		$id    = BookingInput::id( $id );
		$staff = BookingInput::id( $staffId );
		$actor = BookingInput::id( $actorId );
		$start = BookingInput::instant( $startUtc );
		$this->requireVersion( $expected );

		return $this->transactions->write(
			function ( Connection $db ) use ( $id, $expected, $staff, $start, $actor ): array {
				$now       = $this->now();
				$timestamp = $now->format( 'Y-m-d H:i:s' );
				$booking   = $this->store->booking( $db, $id, $expected );
				$status    = (int) $booking['status'];
				$this->requireMovable( $booking, $status, $timestamp );
				if ( $staff === $booking['staff_id'] && $start->format( 'Y-m-d H:i:s' ) === $booking['start_utc'] ) {
					return array(
						'id'      => $id,
						'version' => $expected,
					);
				}
				$policy     = $this->store->policy( $db );
				$assignment = $this->store->assignment( $db, $booking['service_id'], $staff );
				$interval   = $this->interval( $db, $staff, $start, (int) $booking['duration_minutes'], $policy, $now );
				if ( BookingStore::PENDING === $status ) {
					$this->store->pendingCap( $db, $staff, $interval['local_date'], $now, $policy, $id );
				}
				$this->store->release( $db, $id );
				$this->store->reserve( $db, $id, $staff, $interval );
				$db->execute(
					'UPDATE ' . $this->store->table( 'bookings' ) . ' SET staff_id = ?, staff_name = ?, start_utc = ?, end_utc = ?, zone = ?, offset_seconds = ?, version = ?, updated_utc = ? WHERE id = CAST(? AS UNSIGNED)',
					array( $staff, $assignment['staff_name'], $this->sqlDate( $interval['start_utc'] ), $this->sqlDate( $interval['end_utc'] ), $policy['zone'], $interval['offset_seconds'], $expected + 1, $timestamp, $id )
				);
				$this->store->record( $db, $id, $expected + 1, BookingStore::RESCHEDULED, $actor, $status, $status, null, (int) $booking['contact_revision'], (int) $policy['mail_template_mask'], $timestamp );
				return array(
					'id'      => $id,
					'version' => $expected + 1,
				);
			}
		);
	}

	/** Correct this booking's delivery snapshot without changing the customer grouping or queuing mail. */
	public function correctContact(
		string $id,
		int $expected,
		#[\SensitiveParameter] mixed $name,
		#[\SensitiveParameter] mixed $email,
		#[\SensitiveParameter] mixed $phone,
		string $actorId
	): array {
		$id      = BookingInput::id( $id );
		$actor   = BookingInput::id( $actorId );
		$contact = BookingInput::contact( $name, $email, $phone );
		$this->requireVersion( $expected );

		return $this->transactions->write(
			function ( Connection $db ) use ( $id, $expected, $contact, $actor ): array {
				$now     = $this->now()->format( 'Y-m-d H:i:s' );
				$booking = $this->store->booking( $db, $id, $expected );
				$status  = (int) $booking['status'];
				if ( ! in_array( $status, array( BookingStore::PENDING, BookingStore::CONFIRMED ), true ) ) {
					throw new BookingFailure( 'policy_conflict' );
				}
				$unsafe = $db->select(
					'SELECT id FROM ' . $this->store->table( 'notification_outbox' ) .
					' WHERE booking_id = CAST(? AS UNSIGNED) AND state IN (3, 7) LIMIT 1',
					array( $id )
				);
				if ( $unsafe ) {
					throw new BookingFailure( 'notification_in_progress' );
				}

				$revision = (int) $booking['contact_revision'] + 1;
				$db->execute(
					'UPDATE ' . $this->store->table( 'bookings' ) .
					' SET contact_name = ?, contact_email = ?, contact_email_key = ?, contact_phone = ?, contact_revision = ?, version = ?, updated_utc = ?' .
					' WHERE id = CAST(? AS UNSIGNED)',
					array( $contact['name'], $contact['email'], $contact['email_key'], $contact['phone'], $revision, $expected + 1, $now, $id )
				);
				$this->store->record( $db, $id, $expected + 1, BookingStore::CONTACT_CHANGED, $actor, $status, $status, null, $revision, 0, $now );
				return array(
					'id'      => $id,
					'version' => $expected + 1,
				);
			}
		);
	}

	private function createBooking( Connection $db, #[\SensitiveParameter] array $payload, ?string $actor, #[\SensitiveParameter] array $policy, \DateTimeImmutable $now ): array {
		$assignment = $this->store->assignment( $db, $payload['service_id'], $payload['staff_id'] );
		$duration   = (int) $assignment['duration_minutes'];
		$interval   = $this->interval( $db, $payload['staff_id'], BookingInput::instant( $payload['start_utc'] ), $duration, $policy, $now );
		$this->store->pendingCap( $db, $payload['staff_id'], $interval['local_date'], $now, $policy );
		$timestamp = $now->format( 'Y-m-d H:i:s' );
		$reference = random_bytes( 16 );
		$customer  = $this->store->customer( $db, $payload, $timestamp );
		$db->execute(
			'INSERT INTO ' . $this->store->table( 'bookings' ) .
			' (public_ref, customer_id, service_id, staff_id, start_utc, end_utc, zone, offset_seconds, service_name, staff_name, duration_minutes,' .
			' status, version, contact_revision, contact_name, contact_email, contact_email_key, contact_phone, privacy_notice_version, acknowledged_utc, created_utc, updated_utc)' .
			' VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, 1, 1, ?, ?, ?, ?, ?, ?, ?, ?)',
			array(
				$reference,
				$customer,
				$payload['service_id'],
				$payload['staff_id'],
				$this->sqlDate( $interval['start_utc'] ),
				$this->sqlDate( $interval['end_utc'] ),
				$policy['zone'],
				$interval['offset_seconds'],
				$assignment['service_name'],
				$assignment['staff_name'],
				$duration,
				$payload['name'],
				$payload['email'],
				$payload['email_key'],
				$payload['phone'],
				$payload['privacy_notice_version'],
				$timestamp,
				$timestamp,
				$timestamp,
			)
		);
		$id = $this->store->lastId( $db );
		$this->store->reserve( $db, $id, $payload['staff_id'], $interval );
		$this->store->record( $db, $id, 1, BookingStore::CREATED, $actor, null, BookingStore::PENDING, null, 1, (int) $policy['mail_template_mask'], $timestamp );
		return array(
			'id'        => $id,
			'reference' => $reference,
		);
	}

	private function requireMovable( array $booking, int $status, string $now ): void {
		if ( ! in_array( $status, array( BookingStore::PENDING, BookingStore::CONFIRMED ), true ) || $booking['start_utc'] <= $now ) {
			throw new BookingFailure( 'policy_conflict' );
		}
	}

	private function interval( Connection $db, string $staff, \DateTimeImmutable $start, int $duration, #[\SensitiveParameter] array $policy, \DateTimeImmutable $now ): array {
		$iso = $start->format( 'Y-m-d\TH:i:s\Z' );
		$day = $start->setTimezone( Calendar::zone( $policy['zone'] ) )->format( 'Y-m-d' );
		try {
			$windows = $this->store->windows( $db, $staff, $day );
			$slots   = Calendar::availability( $day, $policy['zone'], $windows, $duration, $now, (int) $policy['notice_minutes'], (int) $policy['horizon_days'] );
			foreach ( $slots as $slot ) {
				if ( $iso === $slot['start_utc'] ) {
					return $slot + array( 'local_date' => $day );
				}
			}
		} catch ( \InvalidArgumentException ) {
			throw new BookingFailure( 'slot_unavailable' );
		}
		throw new BookingFailure( 'slot_unavailable' );
	}

	private function unoccupied( Connection $db, string $staff, array $slots, ?string $exclude = null ): array {
		if ( ! $slots ) {
			return array();
		}
		$values = array( $staff, $this->sqlDate( $slots[0]['start_utc'] ), $this->sqlDate( $slots[ count( $slots ) - 1 ]['end_utc'] ) );
		if ( null !== $exclude ) {
			$values[] = $exclude;
		}
		$busy     = $db->select(
			'SELECT slot_start_utc FROM ' . $this->store->table( 'booking_slots' ) . ' WHERE staff_id = CAST(? AS UNSIGNED) AND slot_start_utc >= ? AND slot_start_utc < ?' .
			( null === $exclude ? '' : ' AND booking_id <> CAST(? AS UNSIGNED)' ),
			$values
		);
		$occupied = array_fill_keys( array_column( $busy, 'slot_start_utc' ), true );
		return array_values(
			array_filter(
				$slots,
				static function ( array $slot ) use ( $occupied ): bool {
					$end = BookingInput::instant( $slot['end_utc'] )->getTimestamp();
					for ( $start = BookingInput::instant( $slot['start_utc'] )->getTimestamp(); $start < $end; $start += 900 ) {
						if ( isset( $occupied[ gmdate( 'Y-m-d H:i:s', $start ) ] ) ) {
							return false;
						}
					}
					return true;
				}
			)
		);
	}

	private function replay( array $previous, #[\SensitiveParameter] string $fingerprint, string $now ): array|BookingFailure {
		if ( 0 !== (int) $previous['tombstone'] || $previous['expires_utc'] <= $now || null === $previous['fingerprint']
			|| null === $previous['receipt_ref'] || null === $previous['receipt_created_utc']
		) {
			return new BookingFailure( 'replay_unavailable' );
		}
		if ( ! hash_equals( $previous['fingerprint'], $fingerprint ) ) {
			return new BookingFailure( 'idempotency_mismatch' );
		}
		return $this->receipt( $previous['receipt_ref'], $previous['receipt_created_utc'], true );
	}

	private function receipt( string $reference, string $received, bool $replayed ): array {
		return array(
			'reference'   => bin2hex( $reference ),
			'received_at' => str_replace( ' ', 'T', $received ) . 'Z',
			'status'      => 'pending',
			'replayed'    => $replayed,
		);
	}

	private function sqlDate( string $iso ): string {
		return BookingInput::instant( $iso )->format( 'Y-m-d H:i:s' );
	}

	private function requireVersion( int $version ): void {
		if ( $version < 1 || $version >= 4294967295 ) {
			throw new BookingFailure( 'invalid_input' );
		}
	}

	private function now(): \DateTimeImmutable {
		$utc = new \DateTimeZone( 'UTC' );
		$now = null === $this->clock ? new \DateTimeImmutable( 'now', $utc ) : ( $this->clock )();

		return $now->setTimezone( $utc );
	}
}
