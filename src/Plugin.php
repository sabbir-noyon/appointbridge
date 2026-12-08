<?php
/**
 * WordPress lifecycle integration for AppointBridge.
 */

namespace SabbirTechLabs\AppointBridge;

use SabbirTechLabs\AppointBridge\Infrastructure\Database\Lifecycle;
use SabbirTechLabs\AppointBridge\Infrastructure\WordPress\Operations;
use SabbirTechLabs\AppointBridge\Presentation\AdminScreen;
use SabbirTechLabs\AppointBridge\Presentation\Assets;
use SabbirTechLabs\AppointBridge\Presentation\Embeds;
use SabbirTechLabs\AppointBridge\Rest\Route;
use Throwable;

final class Plugin {
	public const PURGE_ON_UNINSTALL_OPTION = 'appointbridge_purge_on_uninstall';
	public const BUSINESS_NAME_OPTION      = 'appointbridge_business_name';

	public static function register( string $pluginFile ): void {
		register_activation_hook( $pluginFile, array( self::class, 'activate' ) );
		register_deactivation_hook( $pluginFile, array( self::class, 'deactivate' ) );
		add_action( 'admin_init', array( self::class, 'upgrade' ) );
		Route::install();
		Operations::register();

		$assets = new Assets( $pluginFile );
		( new AdminScreen( $assets ) )->register();
		( new Embeds( $pluginFile, $assets ) )->register();
	}

	public static function activate( bool $networkWide ): void {
		if ( $networkWide || is_multisite() ) {
			wp_die( esc_html__( 'AppointBridge supports single-site WordPress installations only.', 'appointbridge' ) );
		}

		try {
			Lifecycle::install();
			Capabilities::grantToAdministrator();
			Operations::schedule();
		} catch ( Throwable $error ) {
			wp_die( esc_html__( 'AppointBridge could not finish activation. Ask your site administrator to check the installation and database requirements.', 'appointbridge' ) );
		}
	}

	public static function deactivate(): void {
		Operations::unschedule();
	}

	public static function upgrade(): void {
		if ( wp_doing_ajax() || ! current_user_can( 'activate_plugins' ) ) {
			return;
		}

		try {
			Lifecycle::upgradeIfNeeded();
			Capabilities::upgradeIfNeeded();
			Operations::schedule();
		} catch ( Throwable $error ) {
			add_action( 'admin_notices', array( self::class, 'showUpgradeNotice' ) );
		}
	}

	public static function showUpgradeNotice(): void {
		echo '<div class="notice notice-error"><p>';
		esc_html_e( 'AppointBridge is unavailable while its database setup needs attention. Ask your site administrator to check the installation and database requirements.', 'appointbridge' );
		echo '</p></div>';
	}
}
