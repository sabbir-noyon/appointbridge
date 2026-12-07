<?php
/**
 * WordPress-native outbound mail transport.
 *
 * @package AppointBridge
 */

declare(strict_types=1);

namespace SabbirTechLabs\AppointBridge\Infrastructure\Mail;

use SabbirTechLabs\AppointBridge\Application\Notifications\MailMessage;
use SabbirTechLabs\AppointBridge\Application\Notifications\Transport;
use SabbirTechLabs\AppointBridge\Application\Notifications\TransportResult;

final class WordPressTransport implements Transport {
	public function send( #[\SensitiveParameter] MailMessage $message ): TransportResult {
		if ( ! MailMessage::acceptsRecipient( $message->recipient ) || preg_match( '/[\r\n\x00]/', $message->subject ) ) {
			return TransportResult::Rejected;
		}
		try {
			$accepted = wp_mail( array( $message->recipient ), $message->subject, $message->body, array( 'Content-Type: text/plain; charset=UTF-8' ) );
		} catch ( \Throwable ) {
			return TransportResult::Ambiguous;
		}
		// An opaque false may follow acceptance with a lost transport acknowledgment.
		return true === $accepted ? TransportResult::Accepted : TransportResult::Ambiguous;
	}
}
