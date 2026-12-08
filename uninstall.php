<?php
/**
 * Optional removal of AppointBridge data during plugin uninstall.
 */

namespace SabbirTechLabs\AppointBridge;

use SabbirTechLabs\AppointBridge\Infrastructure\Database\Lifecycle;
use Throwable;

if ( ! defined( 'ABSPATH' ) || ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

( static function (): void {
	$purge = get_option( 'appointbridge_purge_on_uninstall', false );
	if ( ! in_array( $purge, array( true, 1, '1' ), true ) ) {
		return;
	}

	$autoload = __DIR__ . '/vendor/autoload.php';
	if ( is_multisite() || PHP_VERSION_ID < 80300 || 8 !== PHP_INT_SIZE || ! extension_loaded( 'mysqli' ) || ! is_readable( $autoload ) ) {
		wp_die( esc_html__( 'AppointBridge could not remove its data. Check the installation and runtime requirements before retrying.', 'appointbridge' ) );
	}

	try {
		require_once $autoload;
		Lifecycle::purge();
		Capabilities::revokeFromRoles();
		delete_option( Plugin::PURGE_ON_UNINSTALL_OPTION );
		delete_option( Plugin::BUSINESS_NAME_OPTION );
		delete_option( Capabilities::OPERATIONS_VERSION_OPTION );
	} catch ( Throwable $error ) {
		wp_die( esc_html__( 'AppointBridge could not finish removing its data. Ask your site administrator to check the installation and database requirements before retrying.', 'appointbridge' ) );
	}
} )();
