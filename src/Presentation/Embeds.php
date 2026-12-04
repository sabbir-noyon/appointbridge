<?php
/**
 * Native block and shortcode adapters for the shared guest booking form.
 *
 * @package AppointBridge
 */

declare(strict_types=1);

namespace SabbirTechLabs\AppointBridge\Presentation;

use SabbirTechLabs\AppointBridge\Rest\Route;

final class Embeds {
	public function __construct( private readonly string $pluginFile, private readonly Assets $assets ) {}

	public function register(): void {
		add_action( 'init', array( $this, 'embeds' ) );
	}

	public function embeds(): void {
		$this->assets->script( 'appointbridge-booking-editor', 'block.js', array( 'wp-blocks', 'wp-block-editor', 'wp-element', 'wp-i18n' ) );
		register_block_type( dirname( $this->pluginFile ) . '/blocks/booking', array( 'render_callback' => array( $this, 'block' ) ) );
		add_shortcode( 'appointbridge_booking', array( $this, 'shortcode' ) );
	}

	public function block(): string {
		return '<div ' . get_block_wrapper_attributes() . '>' . $this->shortcode() . '</div>';
	}

	public function shortcode(): string {
		if ( ! wp_script_is( 'appointbridge-booking', 'registered' ) ) {
			$this->assets->script( 'appointbridge-booking', 'public.js', array( 'wp-i18n' ) );
		}
		wp_enqueue_script( 'appointbridge-booking' );
		$this->assets->style( 'appointbridge-booking-style', 'public.css' );

		return sprintf(
			'<div id="%1$s" class="appointbridge-booking" data-api-root="%2$s"><p>%3$s</p></div>',
			esc_attr( wp_unique_id( 'appointbridge-booking-' ) ),
			esc_url( rest_url( Route::NAMESPACE . '/' ) ),
			esc_html__( 'Online booking requires JavaScript. Enable it or contact the business to book an appointment.', 'appointbridge' )
		);
	}
}
