<?php
/**
 * Native WordPress background and privacy integration.
 *
 * @package AppointBridge
 */

declare(strict_types=1);

namespace SabbirTechLabs\AppointBridge\Infrastructure\WordPress;

use SabbirTechLabs\AppointBridge\Application\Notifications\Outbox;
use SabbirTechLabs\AppointBridge\Application\Notifications\Worker;
use SabbirTechLabs\AppointBridge\Application\Privacy\Privacy;
use SabbirTechLabs\AppointBridge\Infrastructure\Database\Connection;
use SabbirTechLabs\AppointBridge\Infrastructure\Database\Lifecycle;
use SabbirTechLabs\AppointBridge\Infrastructure\Database\TableNames;
use SabbirTechLabs\AppointBridge\Infrastructure\Database\Transactions;
use SabbirTechLabs\AppointBridge\Infrastructure\Mail\WordPressTransport;
use SabbirTechLabs\AppointBridge\Plugin;

final class Operations {
	private const NOTIFICATIONS = 'appointbridge_process_notifications';
	private const RETENTION     = 'appointbridge_process_retention';
	private const INTERVAL      = 'appointbridge_five_minutes';

	public static function register(): void {
		add_filter( 'cron_schedules', self::intervals( ... ) );
		add_action( self::NOTIFICATIONS, self::processNotifications( ... ) );
		add_action( self::RETENTION, self::processRetention( ... ) );
		PrivacyHooks::register();
	}

	public static function intervals( array $schedules ): array {
		$schedules[ self::INTERVAL ] = array(
			'interval' => 5 * MINUTE_IN_SECONDS,
			'display'  => __( 'Every five minutes (AppointBridge)', 'appointbridge' ),
		);
		return $schedules;
	}

	public static function schedule(): void {
		if ( ! wp_next_scheduled( self::NOTIFICATIONS ) ) {
			wp_schedule_event( time(), self::INTERVAL, self::NOTIFICATIONS );
		}
		if ( ! wp_next_scheduled( self::RETENTION ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', self::RETENTION );
		}
	}

	public static function unschedule(): void {
		wp_clear_scheduled_hook( self::NOTIFICATIONS );
		wp_clear_scheduled_hook( self::RETENTION );
	}

	public static function processNotifications(): void {
		$name = get_option( Plugin::BUSINESS_NAME_OPTION, '' );
		try {
			self::usingDatabase(
				static function ( Transactions $transactions, TableNames $tables ) use ( $name ): void {
					( new Worker( new Outbox( $transactions, $tables ), new WordPressTransport(), is_string( $name ) ? $name : '' ) )->run();
				}
			);
		} catch ( \Throwable ) {
			// Do not log transport diagnostics or retry unacknowledged work outside the durable state machine.
		}
	}

	public static function processRetention(): void {
		try {
			self::privacy( static fn ( Privacy $privacy ): array => $privacy->retentionPage() );
		} catch ( \Throwable ) {
			// A later scheduled batch may retry. No state is reported as erased on a database failure.
		}
	}

	public static function privacy( callable $operation ): mixed {
		return self::usingDatabase(
			static fn ( Transactions $transactions, TableNames $tables ): mixed => $operation( new Privacy( $transactions, $tables ) )
		);
	}

	public static function notifications( callable $operation ): mixed {
		return self::usingDatabase(
			static fn ( Transactions $transactions, TableNames $tables ): mixed => $operation( new Outbox( $transactions, $tables ) )
		);
	}

	private static function usingDatabase( callable $operation ): mixed {
		$connection = Connection::fromWordPress();
		try {
			$tables = Lifecycle::tableNames();
			return $operation( new Transactions( $connection, $tables ), $tables );
		} finally {
			$connection->close();
		}
	}
}
