<?php
/**
 * Plugin settings registration, sanitization, and global WordPress filter hooks.
 *
 * @package Optify
 */

declare(strict_types=1);

namespace Optify;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Settings
 */
class Settings {

	/**
	 * Allowed optimization modes.
	 *
	 * @var array<int, string>
	 */
	private const ALLOWED_MODES = array( 'compress', 'resize', 'resize_crop' );

	/**
	 * Register settings and threshold filter hooks.
	 *
	 * @return void
	 */
	public function register_hooks(): void {
		add_action( 'admin_init', array( $this, 'register_settings' ) );
		add_filter( 'big_image_size_threshold', array( $this, 'filter_big_image_threshold' ), 20 );
	}

	/**
	 * Register the option group with WordPress Settings API.
	 *
	 * @return void
	 */
	public function register_settings(): void {
		register_setting(
			'optify_settings_group',
			OPTIFY_OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( $this, 'sanitize' ),
				'default'           => $this->get_defaults(),
			)
		);
	}

	/**
	 * Return default plugin settings.
	 *
	 * @return array<string, int|string>
	 */
	public function get_defaults(): array {
		return array(
			'runtime_enabled'       => 0,
			'runtime_mode'          => 'compress',
			'runtime_quality'       => 80,
			'runtime_max_w'         => 1920,
			'runtime_max_h'         => 1920,
			'disable_wp_big_scaled' => 0,
		);
	}

	/**
	 * Retrieve merged plugin settings.
	 *
	 * @return array<string, int|string>
	 */
	public function get_all(): array {
		$saved = get_option( OPTIFY_OPTION, array() );
		return wp_parse_args( is_array( $saved ) ? $saved : array(), $this->get_defaults() );
	}

	/**
	 * Sanitize incoming settings payload.
	 *
	 * @param mixed $input Raw form input.
	 * @return array<string, int|string>
	 */
	public function sanitize( $input ): array {
		$merged = wp_parse_args( is_array( $input ) ? $input : array(), $this->get_defaults() );
		$mode   = sanitize_key( (string) $merged['runtime_mode'] );

		if ( ! in_array( $mode, self::ALLOWED_MODES, true ) ) {
			$mode = 'compress';
		}

		return array(
			'runtime_enabled'       => (int) ! empty( $merged['runtime_enabled'] ),
			'runtime_mode'          => $mode,
			'runtime_quality'       => max( 10, min( 100, (int) $merged['runtime_quality'] ) ),
			'runtime_max_w'         => max( 0, (int) $merged['runtime_max_w'] ),
			'runtime_max_h'         => max( 0, (int) $merged['runtime_max_h'] ),
			'disable_wp_big_scaled' => (int) ! empty( $merged['disable_wp_big_scaled'] ),
		);
	}

	/**
	 * Optionally disable WordPress's default 2560px -scaled image threshold.
	 *
	 * @param int|false $threshold Current WordPress threshold.
	 * @return int|false
	 */
	public function filter_big_image_threshold( $threshold ) {
		$settings = $this->get_all();
		if ( ! empty( $settings['disable_wp_big_scaled'] ) ) {
			return false;
		}

		return $threshold;
	}
}
