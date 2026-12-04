<?php
/**
 * WordPress script and style registration for compiled plugin interfaces.
 *
 * @package AppointBridge
 */

declare(strict_types=1);

namespace SabbirTechLabs\AppointBridge\Presentation;

final class Assets {
	public function __construct( private readonly string $pluginFile ) {}

	public function script( string $handle, string $file, array $dependencies ): bool {
		$path = $this->path( $file );
		if ( ! is_readable( $path ) ) {
			return false;
		}

		wp_register_script(
			$handle,
			plugins_url( 'build/' . $file, $this->pluginFile ),
			$dependencies,
			(string) filemtime( $path ),
			true
		);
		wp_set_script_translations( $handle, 'appointbridge' );
		return true;
	}

	public function style( string $handle, string $file ): void {
		$path = $this->path( $file );
		if ( is_readable( $path ) ) {
			wp_enqueue_style( $handle, plugins_url( 'build/' . $file, $this->pluginFile ), array(), (string) filemtime( $path ) );
		}
	}

	private function path( string $file ): string {
		return dirname( $this->pluginFile ) . '/build/' . $file;
	}
}
