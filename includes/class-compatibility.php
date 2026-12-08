<?php
/**
 * Environment and version compatibility validator.
 *
 * @package Optify
 */

declare(strict_types=1);

namespace Optify;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Compatibility
 */
class Compatibility {

	/**
	 * Evaluate all runtime requirements for the current WordPress setup.
	 *
	 * @return array<string, mixed>
	 */
	public function evaluate(): array {
		$php_ok     = version_compare( PHP_VERSION, OPTIFY_MIN_PHP, '>=' );
		$wp_version = get_bloginfo( 'version' );
		$wp_ok      = version_compare( $wp_version, OPTIFY_MIN_WP, '>=' );
		$engine     = $this->detect_image_engine();
		$engine_ok  = '' !== $engine;
		$uploads_ok = $this->is_uploads_writable();

		$checks = array(
			'php'     => array(
				'label'   => __( 'PHP Version', 'optify-image-resize-and-optimisation' ),
				'current' => PHP_VERSION,
				'req'     => OPTIFY_MIN_PHP . '+',
				'ok'      => $php_ok,
			),
			'wp'      => array(
				'label'   => __( 'WordPress Version', 'optify-image-resize-and-optimisation' ),
				'current' => $wp_version,
				'req'     => OPTIFY_MIN_WP . '+',
				'ok'      => $wp_ok,
			),
			'engine'  => array(
				'label'   => __( 'Image Engine (Imagick / GD)', 'optify-image-resize-and-optimisation' ),
				'current' => $engine_ok ? $engine : __( 'None available', 'optify-image-resize-and-optimisation' ),
				'req'     => __( 'Imagick or GD with JPEG/PNG', 'optify-image-resize-and-optimisation' ),
				'ok'      => $engine_ok,
			),
			'uploads' => array(
				'label'   => __( 'Uploads Directory', 'optify-image-resize-and-optimisation' ),
				'current' => $uploads_ok
					? __( 'Writable', 'optify-image-resize-and-optimisation' )
					: __( 'Not writable', 'optify-image-resize-and-optimisation' ),
				'req'     => __( 'Writable', 'optify-image-resize-and-optimisation' ),
				'ok'      => $uploads_ok,
			),
		);

		$is_compatible = $php_ok && $wp_ok && $engine_ok && $uploads_ok;

		return array(
			'compatible' => $is_compatible,
			'checks'     => $checks,
			'warnings'   => $this->get_release_drift_warnings( $wp_version ),
		);
	}

	/**
	 * Detect active native WordPress image editor engine independently of library preference.
	 *
	 * @return string
	 */
	public function detect_image_engine(): string {
		$supports_jpeg = wp_image_editor_supports( array( 'mime_type' => 'image/jpeg' ) );
		$supports_png  = wp_image_editor_supports( array( 'mime_type' => 'image/png' ) );

		if ( ! $supports_jpeg && ! $supports_png ) {
			return '';
		}

		$engines = array();
		if ( extension_loaded( 'imagick' ) && class_exists( 'Imagick' ) ) {
			$engines[] = 'Imagick';
		}
		if ( extension_loaded( 'gd' ) && function_exists( 'gd_info' ) ) {
			$engines[] = 'GD';
		}

		if ( empty( $engines ) ) {
			return __( 'Native WP_Image_Editor', 'optify-image-resize-and-optimisation' );
		}

		return implode( ' / ', $engines );
	}

	/**
	 * Check whether the current uploads directory can be written to.
	 *
	 * @return bool
	 */
	private function is_uploads_writable(): bool {
		$upload = wp_upload_dir();
		if ( ! empty( $upload['error'] ) || empty( $upload['basedir'] ) ) {
			return false;
		}

		return is_dir( $upload['basedir'] ) && wp_is_writable( $upload['basedir'] );
	}

	/**
	 * Flag when the site runs a newer major WordPress or PHP release than declared tested bounds.
	 *
	 * @param string $wp_version Current WordPress version.
	 * @return array<int, string>
	 */
	private function get_release_drift_warnings( string $wp_version ): array {
		$warnings  = array();
		$wp_branch = $this->extract_major_minor( $wp_version );
		$php_branch = $this->extract_major_minor( PHP_VERSION );

		if ( version_compare( $wp_branch, OPTIFY_TESTED_WP, '>' ) ) {
			$warnings[] = sprintf(
				/* translators: 1: current WordPress version, 2: tested WordPress version */
				__( 'This site runs WordPress %1$s, which is newer than the last tested release (%2$s). Verify previews before committing batches.', 'optify-image-resize-and-optimisation' ),
				$wp_version,
				OPTIFY_TESTED_WP
			);
		}

		if ( version_compare( $php_branch, OPTIFY_TESTED_PHP, '>' ) ) {
			$warnings[] = sprintf(
				/* translators: 1: current PHP version, 2: tested PHP version */
				__( 'This site runs PHP %1$s, which is newer than the last tested release (%2$s).', 'optify-image-resize-and-optimisation' ),
				PHP_VERSION,
				OPTIFY_TESTED_PHP
			);
		}

		return $warnings;
	}

	/**
	 * Extract major.minor version segment.
	 *
	 * @param string $version Full version string.
	 * @return string
	 */
	private function extract_major_minor( string $version ): string {
		$parts = explode( '.', $version );
		$major = isset( $parts[0] ) ? (int) $parts[0] : 0;
		$minor = isset( $parts[1] ) ? (int) $parts[1] : 0;

		return $major . '.' . $minor;
	}
}
