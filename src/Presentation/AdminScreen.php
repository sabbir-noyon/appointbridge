<?php
/**
 * Mount the AppointBridge workspace inside standard WordPress administration.
 *
 * @package AppointBridge
 */

declare(strict_types=1);

namespace SabbirTechLabs\AppointBridge\Presentation;

use SabbirTechLabs\AppointBridge\Capabilities;
use SabbirTechLabs\AppointBridge\Rest\Route;

final class AdminScreen {
	private const MENU = array(
		'bookings'      => Capabilities::MANAGE_BOOKINGS,
		'catalog'       => Capabilities::MANAGE_SERVICES,
		'customers'     => Capabilities::VIEW_CUSTOMERS,
		'editCustomers' => Capabilities::EDIT_CUSTOMERS,
		'settings'      => Capabilities::MANAGE_SETTINGS,
	);

	public function __construct( private readonly Assets $assets ) {}

	public function register(): void {
		add_action( 'admin_menu', array( $this, 'menu' ) );
	}

	public function menu(): void {
		$capability = $this->landingCapability();
		if ( null === $capability ) {
			return;
		}

		$hook = add_menu_page(
			__( 'AppointBridge', 'appointbridge' ),
			__( 'AppointBridge', 'appointbridge' ),
			$capability,
			'appointbridge',
			array( $this, 'render' ),
			'dashicons-calendar-alt'
		);

		add_action(
			'admin_enqueue_scripts',
			function ( string $screen ) use ( $hook ): void {
				if ( $screen !== $hook ) {
					return;
				}
				if ( $this->assets->script( 'appointbridge-admin', 'admin.js', array( 'wp-element', 'wp-i18n' ) ) ) {
					wp_enqueue_script( 'appointbridge-admin' );
					$this->assets->style( 'appointbridge-admin-style', 'admin.css' );
				}
			}
		);
	}

	public function render(): void {
		if ( null === $this->landingCapability() ) {
			wp_die( esc_html__( 'You do not have permission to manage AppointBridge.', 'appointbridge' ) );
		}
		$values                           = array_map( 'current_user_can', self::MENU );
		$values['purge']                  = current_user_can( 'delete_plugins' );
		$values['reconcileNotifications'] = current_user_can( Capabilities::RECONCILE_NOTIFICATIONS );
		?>
		<div id="appointbridge-admin"
			data-api-root="<?php echo esc_url( rest_url( Route::NAMESPACE . '/' ) ); ?>"
			data-nonce="<?php echo esc_attr( wp_create_nonce( 'wp_rest' ) ); ?>"
			data-capabilities="<?php echo esc_attr( (string) wp_json_encode( $values ) ); ?>"
			data-privacy-settings-url="<?php echo current_user_can( 'manage_options' ) ? esc_url( admin_url( 'options-privacy.php' ) ) : ''; ?>">
			<h1><?php esc_html_e( 'AppointBridge', 'appointbridge' ); ?></h1>
			<p><?php esc_html_e( 'The appointment workspace needs JavaScript and the compiled AppointBridge assets.', 'appointbridge' ); ?></p>
		</div>
		<?php
	}

	private function landingCapability(): ?string {
		foreach ( self::MENU as $key => $capability ) {
			if ( 'editCustomers' !== $key && current_user_can( $capability ) ) {
				return $capability;
			}
		}
		return null;
	}
}
