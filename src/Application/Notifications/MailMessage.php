<?php
/**
 * Ephemeral plain-text mail prepared for a single recipient.
 *
 * @package AppointBridge
 */

declare(strict_types=1);

namespace SabbirTechLabs\AppointBridge\Application\Notifications;

final readonly class MailMessage {
	public function __construct(
		#[\SensitiveParameter] public string $recipient,
		public string $subject,
		#[\SensitiveParameter] public string $body,
	) {}

	public static function acceptsRecipient( #[\SensitiveParameter] mixed $recipient ): bool {
		return is_string( $recipient ) && strlen( $recipient ) <= 254
			&& 1 === preg_match( '/\A[\x21-\x7e]+\z/', $recipient )
			&& false === strpbrk( $recipient, '",<>' )
			&& false !== filter_var( $recipient, FILTER_VALIDATE_EMAIL );
	}
}
