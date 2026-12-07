<?php
/**
 * Bounded notification processing with no transaction held during mail.
 *
 * @package AppointBridge
 */

declare(strict_types=1);

namespace SabbirTechLabs\AppointBridge\Application\Notifications;

final class Worker {
	public function __construct(
		private readonly Outbox $outbox,
		private readonly Transport $transport,
		private readonly string $businessName = '',
	) {}

	public function run( int $limit = 10 ): array {
		if ( $limit < 1 || $limit > 25 ) {
			throw new \InvalidArgumentException( 'Invalid notification batch size.' );
		}
		$results = array(
			'claimed'   => 0,
			'accepted'  => 0,
			'rejected'  => 0,
			'ambiguous' => 0,
		);
		$this->outbox->recoverExpired();
		$deadline = hrtime( true ) + 20 * 1000000000;
		while ( $results['claimed'] < $limit && hrtime( true ) < $deadline ) {
			$lease = $this->outbox->claim();
			if ( null === $lease ) {
				break;
			}
			++$results['claimed'];
			$booking = $this->outbox->arm( $lease['id'], $lease['token'] );
			if ( null === $booking ) {
				continue;
			}

			$result = $this->deliver( $booking );
			if ( $this->outbox->finish( $lease['id'], $lease['token'], $result ) ) {
				++$results[ strtolower( $result->name ) ];
			}
			unset( $booking );
		}
		return $results;
	}

	private function deliver( #[\SensitiveParameter] array $booking ): TransportResult {
		try {
			$message = MessageFactory::create( $booking, $this->businessName );
		} catch ( \Throwable ) {
			// No transport invocation took place.
			return TransportResult::Rejected;
		}
		try {
			return $this->transport->send( $message );
		} catch ( \Throwable ) {
			return TransportResult::Ambiguous;
		}
	}
}
