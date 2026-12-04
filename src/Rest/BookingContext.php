<?php
/**
 * Booking policy information safe to disclose to booking clients.
 *
 * @package AppointBridge
 */

declare(strict_types=1);

namespace SabbirTechLabs\AppointBridge\Rest;

use SabbirTechLabs\AppointBridge\Application\Booking\BookingStore;
use SabbirTechLabs\AppointBridge\Domain\Scheduling\Calendar;
use SabbirTechLabs\AppointBridge\Infrastructure\Database\Connection;
use SabbirTechLabs\AppointBridge\Infrastructure\Database\TableNames;

final class BookingContext {
	public static function projection( Connection $db, TableNames $tables ): array {
		$policy = ( new BookingStore( $tables ) )->policy( $db );
		$now    = new \DateTimeImmutable( 'now', new \DateTimeZone( 'UTC' ) );
		$local  = $now->setTimezone( Calendar::zone( $policy['zone'] ) );

		return array(
			'zone'                   => $policy['zone'],
			'today'                  => $local->format( 'Y-m-d' ),
			'last_date'              => $local->modify( '+' . (int) $policy['horizon_days'] . ' days' )->format( 'Y-m-d' ),
			'notice_minutes'         => (int) $policy['notice_minutes'],
			'now_utc'                => $now->format( 'Y-m-d\TH:i:s\Z' ),
			'privacy_notice_version' => (int) $policy['privacy_notice_version'],
		);
	}

	public static function privacyUrl(): ?string {
		$url   = esc_url_raw( get_privacy_policy_url(), array( 'https', 'http' ) );
		$parts = wp_parse_url( $url );
		$site  = wp_parse_url( home_url() );
		if ( ! isset( $parts['host'], $parts['scheme'], $site['host'], $site['scheme'] ) ||
			isset( $parts['user'] ) || isset( $parts['pass'] ) ||
			0 !== strcasecmp( $parts['host'], $site['host'] ) || $parts['scheme'] !== $site['scheme'] ||
			( $parts['port'] ?? null ) !== ( $site['port'] ?? null )
		) {
			return null;
		}

		return $url;
	}
}
