<?php
/**
 * WordPress bridge for authoritative schema lifecycle.
 *
 * @package AppointBridge
 */

declare(strict_types=1);

namespace SabbirTechLabs\AppointBridge\Infrastructure\Database;

final class Lifecycle {
	private const VERSION_HINT = 'appointbridge_schema_version';

	public static function install(): void {
		$connection = Connection::fromWordPress();
		try {
			( new Schema( $connection, self::tableNames() ) )->install();
		} finally {
			$connection->close();
		}
		// This option is an upgrade trigger only. Runtime admission uses the SQL gate.
		update_option( self::VERSION_HINT, SchemaDefinition::VERSION, false );
	}

	public static function upgradeIfNeeded(): void {
		if ( SchemaDefinition::VERSION !== (int) get_option( self::VERSION_HINT, 0 ) ) {
			self::install();
		}
	}

	public static function purge(): void {
		$connection = Connection::fromWordPress();
		try {
			( new Schema( $connection, self::tableNames() ) )->purge();
		} finally {
			$connection->close();
		}
		delete_option( self::VERSION_HINT );
	}

	public static function tableNames(): TableNames {
		global $wpdb;
		return new TableNames( $wpdb->prefix );
	}
}
