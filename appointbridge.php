<?php
/**
 * Plugin Name: AppointBridge
 * Description: Manage services, staff schedules, and appointment bookings.
 * Version: 0.1.0
 * Author: Sabbir Noyon
 * Author URI: https://www.sabbirnoyon.com
 * Requires at least: 6.9
 * Requires PHP: 8.3
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/old-licenses/gpl-2.0.html
 * Text Domain: appointbridge
 */

namespace SabbirTechLabs\AppointBridge;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

( static function (): void {
	$autoload = __DIR__ . '/vendor/autoload.php';
	if ( PHP_VERSION_ID >= 80300 && 8 === PHP_INT_SIZE && extension_loaded( 'mysqli' ) && ! is_multisite() && is_readable( $autoload ) ) {
		require_once $autoload;
		Plugin::register( __FILE__ );
		return;
	}

	$message = static function (): string {
		return __( 'AppointBridge requires a complete installation, single-site WordPress, and 64-bit PHP 8.3 or later with mysqli.', 'appointbridge' );
	};

	register_activation_hook(
		__FILE__,
		static function () use ( $message ): void {
			wp_die( esc_html( $message() ) );
		}
	);

	add_action(
		'admin_notices',
		static function () use ( $message ): void {
			if ( current_user_can( 'activate_plugins' ) ) {
				echo '<div class="notice notice-error"><p>' . esc_html( $message() ) . '</p></div>';
			}
		}
	);
} )();
