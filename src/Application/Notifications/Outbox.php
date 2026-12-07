<?php
/**
 * Guarded appointment outbox operations and redacted staff projection.
 *
 * @package AppointBridge
 */

declare(strict_types=1);

namespace SabbirTechLabs\AppointBridge\Application\Notifications;

use SabbirTechLabs\AppointBridge\Application\Booking\BookingFailure;
use SabbirTechLabs\AppointBridge\Application\Booking\BookingInput;
use SabbirTechLabs\AppointBridge\Application\Booking\BookingStore;
use SabbirTechLabs\AppointBridge\Infrastructure\Database\Connection;
use SabbirTechLabs\AppointBridge\Infrastructure\Database\TableNames;
use SabbirTechLabs\AppointBridge\Infrastructure\Database\Transactions;

final class Outbox {
	private const RETRY_MINUTES = array(
		1 => 5,
		2 => 15,
		3 => 60,
	);
	private const EVENTS        = array(
		BookingStore::CREATED         => array( 'receipt', 1 ),
		BookingStore::CONFIRMED_EVENT => array( 'confirmation', 2 ),
		BookingStore::CANCELLED_EVENT => array( 'cancellation', 4 ),
		BookingStore::RESCHEDULED     => array( 'reschedule', 8 ),
	);
	private const ERRORS        = array(
		1 => 'transport_rejected',
		2 => 'transport_uncertain',
		3 => 'lease_expired',
	);
	private const RESOLUTIONS   = array(
		'accepted' => 1,
		'not_sent' => 2,
		'retired'  => 3,
	);
	private const CLAIM_SECONDS = 120;
	private const ARM_SECONDS   = 300;
	private const MAX_ATTEMPTS  = 65535;

	public function __construct(
		private readonly Transactions $transactions,
		private readonly TableNames $tables,
		private readonly ?\Closure $clock = null,
	) {}

	public function page( string $cursor = '0', int $limit = 25, ?string $state = null ): array {
		if ( '0' !== $cursor ) {
			self::id( $cursor );
		}
		if ( $limit < 1 || $limit > 50 ) {
			throw new NotificationFailure( 'invalid_input' );
		}
		$filter = null;
		if ( null !== $state ) {
			foreach ( OutboxState::cases() as $candidate ) {
				if ( OutboxState::label( $candidate ) === $state ) {
					$filter = $candidate->value;
					break;
				}
			}
			if ( null === $filter ) {
				throw new NotificationFailure( 'invalid_input' );
			}
		}

		return $this->transactions->read(
			function ( Connection $db ) use ( $cursor, $limit, $filter ): array {
				$conditions = ' WHERE outbox.id > CAST(? AS UNSIGNED)' . ( null === $filter ? '' : ' AND outbox.state = ?' );
				$params     = null === $filter ? array( $cursor, $limit + 1 ) : array( $cursor, $filter, $limit + 1 );
				$rows       = $db->select(
					'SELECT CAST(outbox.id AS CHAR) AS id, CAST(outbox.booking_id AS CHAR) AS booking_id, revision, event_code, state, attempts,' .
					' next_attempt_utc, updated_utc, resolved_utc, last_error_code FROM ' . $this->table() . ' outbox' . $conditions . ' ORDER BY outbox.id LIMIT ?',
					$params
				);
				$more       = count( $rows ) > $limit;
				$items      = array_map( self::summary( ... ), array_slice( $rows, 0, $limit ) );
				return array(
					'items'       => $items,
					'next_cursor' => $more ? $items[ $limit - 1 ]['id'] : null,
				);
			}
		);
	}

	/** Advance expired claims before claiming current work. Armed tokens remain protected. */
	public function recoverExpired(): void {
		$this->transactions->write(
			function ( Connection $db ): void {
				$now = gmdate( 'Y-m-d H:i:s', $this->now() );
				$db->execute(
					'UPDATE ' . $this->table() . ' SET state = ?, lease_token = NULL, lease_expires_utc = NULL, next_attempt_utc = ?, revision = revision + 1, updated_utc = ?' .
					' WHERE state = ? AND lease_expires_utc <= ? ORDER BY lease_expires_utc, id LIMIT 50',
					array( OutboxState::Queued->value, $now, $now, OutboxState::Leased->value, $now )
				);
				$db->execute(
					'UPDATE ' . $this->table() . ' SET state = ?, last_error_code = 3, next_attempt_utc = NULL, revision = revision + 1, updated_utc = ?' .
					' WHERE state = ? AND lease_expires_utc <= ? ORDER BY lease_expires_utc, id LIMIT 50',
					array( OutboxState::Ambiguous->value, $now, OutboxState::Armed->value, $now )
				);
			}
		);
	}

	/** @return array{id:string,token:string}|null */
	public function claim(): ?array {
		return $this->transactions->write(
			function ( Connection $db ): ?array {
				$now       = $this->now();
				$timestamp = gmdate( 'Y-m-d H:i:s', $now );
				$job       = $db->select(
					'SELECT CAST(outbox.id AS CHAR) AS id FROM ' . $this->table() . ' outbox WHERE outbox.state = ? AND outbox.next_attempt_utc <= ?' .
					' ORDER BY outbox.next_attempt_utc, outbox.id LIMIT 1',
					array( OutboxState::Queued->value, $timestamp )
				)[0] ?? null;
				if ( null === $job ) {
					return null;
				}
				$token   = random_bytes( 16 );
				$changed = $db->execute(
					'UPDATE ' . $this->table() . ' SET state = ?, lease_token = ?, lease_expires_utc = ?, revision = revision + 1, updated_utc = ? WHERE id = CAST(? AS UNSIGNED) AND state = ?',
					array( OutboxState::Leased->value, $token, gmdate( 'Y-m-d H:i:s', $now + self::CLAIM_SECONDS ), $timestamp, $job['id'], OutboxState::Queued->value )
				);
				return 1 === $changed ? array(
					'id'    => $job['id'],
					'token' => $token,
				) : null;
			}
		);
	}

	/** Return recipient and message fields only after the guarded arm commits. */
	public function arm( string $id, #[\SensitiveParameter] string $token ): ?array {
		return $this->transactions->write(
			function ( Connection $db ) use ( $id, $token ): ?array {
				$now       = $this->now();
				$timestamp = gmdate( 'Y-m-d H:i:s', $now );
				$job       = $this->job( $db, $id );
				if ( ! self::owns( $job, $token, OutboxState::Leased ) || $job['lease_expires_utc'] <= $timestamp ) {
					return null;
				}
				$booking = $this->eligibleBooking( $db, $job, $timestamp );
				if ( null === $booking || (int) $job['attempts'] >= self::MAX_ATTEMPTS ) {
					$this->resolve( $db, $job, OutboxState::Suppressed, $timestamp );
					return null;
				}
				$changed = $db->execute(
					'UPDATE ' . $this->table() . ' SET state = ?, attempts = attempts + 1, lease_expires_utc = ?, next_attempt_utc = NULL, revision = revision + 1, updated_utc = ?' .
					' WHERE id = CAST(? AS UNSIGNED) AND state = ? AND lease_token = ?',
					array( OutboxState::Armed->value, gmdate( 'Y-m-d H:i:s', $now + self::ARM_SECONDS ), $timestamp, $id, OutboxState::Leased->value, $token )
				);
				return 1 === $changed ? $booking + array( 'event_code' => (int) $job['event_code'] ) : null;
			}
		);
	}

	/** Only the current token may close an armed or still-unresolved attempt. */
	public function finish( string $id, #[\SensitiveParameter] string $token, TransportResult $result ): bool {
		return $this->transactions->write(
			function ( Connection $db ) use ( $id, $token, $result ): bool {
				$job = $this->job( $db, $id );
				if ( ! self::owns( $job, $token, OutboxState::Armed, OutboxState::Ambiguous ) ) {
					return false;
				}
				$now       = $this->now();
				$timestamp = gmdate( 'Y-m-d H:i:s', $now );
				if ( TransportResult::Accepted === $result ) {
					$this->resolve( $db, $job, OutboxState::Accepted, $timestamp );
				} elseif ( TransportResult::Ambiguous === $result ) {
					return 1 === $db->execute(
						'UPDATE ' . $this->table() . ' SET state = ?, last_error_code = 2, revision = revision + 1, updated_utc = ?' .
						' WHERE id = CAST(? AS UNSIGNED) AND state = ? AND revision = ? AND lease_token = ?',
						array( OutboxState::Ambiguous->value, $timestamp, $id, $job['state'], $job['revision'], $token )
					);
				} else {
					$this->resolveRejection( $db, $job, $now, $timestamp );
				}
				return true;
			}
		);
	}

	public function retry( string $id, int $revision ): array {
		self::id( $id );
		self::checkRevision( $revision );
		return $this->transactions->write(
			function ( Connection $db ) use ( $id, $revision ): array {
				$job = $this->expect( $db, $id, $revision, OutboxState::Failed );
				$now = gmdate( 'Y-m-d H:i:s', $this->now() );
				if ( null === $this->eligibleBooking( $db, $job, $now ) || (int) $job['attempts'] >= self::MAX_ATTEMPTS ) {
					throw new NotificationFailure( 'policy_conflict' );
				}
				$this->resolve( $db, $job, OutboxState::Queued, $now, $now );
				return self::change( $id, $revision, OutboxState::Queued );
			}
		);
	}

	public function reconcile( string $id, int $revision, string $outcome, string $actor, bool $senderEnded ): array {
		self::id( $id );
		self::id( $actor );
		self::checkRevision( $revision );
		if ( ! $senderEnded || ! isset( self::RESOLUTIONS[ $outcome ] ) ) {
			throw new NotificationFailure( 'invalid_input' );
		}
		return $this->transactions->write(
			function ( Connection $db ) use ( $id, $revision, $outcome, $actor ): array {
				$job   = $this->expect( $db, $id, $revision, OutboxState::Ambiguous );
				$now   = gmdate( 'Y-m-d H:i:s', $this->now() );
				$state = match ( $outcome ) {
					'accepted' => OutboxState::Accepted,
					'retired'  => OutboxState::Retired,
					'not_sent' => (int) $job['attempts'] < self::MAX_ATTEMPTS && null !== $this->eligibleBooking( $db, $job, $now )
						? OutboxState::Queued : OutboxState::Suppressed,
				};
				$this->resolve( $db, $job, $state, $now, OutboxState::Queued === $state ? $now : null );
				$db->execute(
					'INSERT INTO ' . $this->tables->sql( 'outbox_resolutions' ) . ' (outbox_id, revision, actor_id, outcome, created_utc) VALUES (?, ?, ?, ?, ?)',
					array( $id, $revision + 1, $actor, self::RESOLUTIONS[ $outcome ], $now )
				);
				return self::change( $id, $revision, $state );
			}
		);
	}

	private function resolveRejection( Connection $db, #[\SensitiveParameter] array $job, int $now, string $timestamp ): void {
		$delay = self::RETRY_MINUTES[ (int) $job['attempts'] ] ?? null;
		if ( null === $this->eligibleBooking( $db, $job, $timestamp ) ) {
			$this->resolve( $db, $job, OutboxState::Suppressed, $timestamp, null, 1 );
		} elseif ( null === $delay ) {
			$this->resolve( $db, $job, OutboxState::Failed, $timestamp, null, 1 );
		} else {
			$this->resolve( $db, $job, OutboxState::Queued, $timestamp, gmdate( 'Y-m-d H:i:s', $now + 60 * $delay ), 1 );
		}
	}

	private function resolve( Connection $db, #[\SensitiveParameter] array $job, OutboxState $state, string $now, ?string $next = null, ?int $error = null ): void {
		$changed = $db->execute(
			'UPDATE ' . $this->table() . ' SET state = ?, lease_token = NULL, lease_expires_utc = NULL, next_attempt_utc = ?, last_error_code = ?,' .
			' revision = revision + 1, updated_utc = ?, resolved_utc = ? WHERE id = CAST(? AS UNSIGNED) AND state = ? AND revision = ? AND lease_token <=> ?',
			array( $state->value, $next, $error, $now, null === $next ? $now : null, $job['id'], $job['state'], $job['revision'], $job['lease_token'] )
		);
		if ( 1 !== $changed ) {
			throw new NotificationFailure( 'stale_version' );
		}
	}

	private function eligibleBooking( Connection $db, #[\SensitiveParameter] array $job, string $now ): ?array {
		$event   = (int) $job['event_code'];
		$booking = $db->select(
			'SELECT b.status, b.version, b.contact_revision, b.contact_email, b.erased_utc, b.start_utc, b.zone, b.offset_seconds, b.service_name, b.staff_name,' .
			' LOWER(HEX(b.public_ref)) AS reference, guard.mail_template_mask FROM ' . $this->tables->sql( 'bookings' ) . ' b CROSS JOIN ' .
			$this->tables->sql( 'mutation_guard' ) . ' guard WHERE b.id = CAST(? AS UNSIGNED) AND guard.id = 1',
			array( $job['booking_id'] )
		)[0] ?? null;
		if ( null === $booking || null !== $booking['erased_utc'] || (int) $booking['version'] !== (int) $job['booking_version']
			|| (int) $booking['contact_revision'] !== (int) $job['contact_revision'] || ! MailMessage::acceptsRecipient( $booking['contact_email'] )
			|| 0 === ( (int) $booking['mail_template_mask'] & ( self::EVENTS[ $event ][1] ?? 0 ) )
		) {
			return null;
		}
		$status = (int) $booking['status'];
		$valid  = match ( $event ) {
			BookingStore::CREATED         => BookingStore::PENDING === $status || ( BookingStore::CONFIRMED === $status && (int) $booking['version'] > 1 ),
			BookingStore::CONFIRMED_EVENT => BookingStore::CONFIRMED === $status && $booking['start_utc'] > $now,
			BookingStore::CANCELLED_EVENT => BookingStore::CANCELLED === $status,
			BookingStore::RESCHEDULED     => in_array( $status, array( BookingStore::PENDING, BookingStore::CONFIRMED ), true ) && $booking['start_utc'] > $now,
			default                       => false,
		};
		return $valid ? $booking : null;
	}

	private function expect( Connection $db, string $id, int $revision, OutboxState $state ): array {
		$job = $this->job( $db, $id );
		if ( null === $job ) {
			throw new NotificationFailure( 'not_found' );
		}
		if ( $revision !== (int) $job['revision'] ) {
			throw new NotificationFailure( 'stale_version' );
		}
		if ( $state->value !== (int) $job['state'] ) {
			throw new NotificationFailure( 'policy_conflict' );
		}
		return $job;
	}

	private function job( Connection $db, string $id ): ?array {
		return $db->select(
			'SELECT CAST(id AS CHAR) AS id, CAST(booking_id AS CHAR) AS booking_id, booking_version, event_code, contact_revision,' .
			' revision, state, attempts, lease_token, lease_expires_utc FROM ' . $this->table() . ' WHERE id = CAST(? AS UNSIGNED)',
			array( $id )
		)[0] ?? null;
	}

	private static function owns( #[\SensitiveParameter] ?array $job, #[\SensitiveParameter] string $token, OutboxState ...$states ): bool {
		return null !== $job && is_string( $job['lease_token'] ) && hash_equals( $job['lease_token'], $token )
			&& in_array( OutboxState::tryFrom( (int) $job['state'] ), $states, true );
	}

	private static function summary( array $row ): array {
		$state = OutboxState::tryFrom( (int) $row['state'] );
		return array(
			'id'               => $row['id'],
			'booking_id'       => $row['booking_id'],
			'revision'         => (int) $row['revision'],
			'event'            => self::EVENTS[ (int) $row['event_code'] ][0] ?? 'unknown',
			'state'            => null === $state ? 'unknown' : OutboxState::label( $state ),
			'attempts'         => (int) $row['attempts'],
			'next_attempt_utc' => self::iso( $row['next_attempt_utc'] ),
			'updated_utc'      => self::iso( $row['updated_utc'] ),
			'resolved_utc'     => self::iso( $row['resolved_utc'] ),
			'error'            => self::ERRORS[ (int) ( $row['last_error_code'] ?? 0 ) ] ?? null,
		);
	}

	private static function change( string $id, int $revision, OutboxState $state ): array {
		return array(
			'id'       => $id,
			'revision' => $revision + 1,
			'state'    => OutboxState::label( $state ),
		);
	}

	private static function iso( ?string $date ): ?string {
		return null === $date ? null : str_replace( ' ', 'T', $date ) . 'Z';
	}

	private static function id( string $id ): void {
		try {
			BookingInput::id( $id );
		} catch ( BookingFailure ) {
			throw new NotificationFailure( 'invalid_input' );
		}
	}

	private static function checkRevision( int $revision ): void {
		if ( $revision < 1 || $revision >= 4294967295 ) {
			throw new NotificationFailure( 'invalid_input' );
		}
	}

	private function table(): string {
		return $this->tables->sql( 'notification_outbox' );
	}

	private function now(): int {
		return null === $this->clock ? time() : ( $this->clock )()->getTimestamp();
	}
}
