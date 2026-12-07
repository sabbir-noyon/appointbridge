<?php
/**
 * Outbound appointment mail boundary.
 *
 * @package AppointBridge
 */

declare(strict_types=1);

namespace SabbirTechLabs\AppointBridge\Application\Notifications;

interface Transport {
	public function send( #[\SensitiveParameter] MailMessage $message ): TransportResult;
}
