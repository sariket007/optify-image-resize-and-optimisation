<?php
/**
 * Central plugin container, lifecycle hooks, and Phase 2 module registry.
 *
 * @package Optify
 */

declare(strict_types=1);

namespace Optify;

use Optify\Contracts\Module_Interface;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Plugin
 */
final class Plugin {

	/**
	 * Singleton instance.
	 *
	 * @var Plugin|null
	 */
	private static ?Plugin $instance = null;

	/**
	 * Compatibility validator.
	 *
	 * @var Compatibility
	 */
	private Compatibility $compatibility;

	/**
	 * Settings service.
	 *
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * Image processor service.
	 *
	 * @var Processor
	 */
	private Processor $processor;

	/**
	 * Registered Phase 2 modules.
	 *
	 * @var array<string, Module_Interface>
	 */
	private array $modules = array();

	/**
	 * Constructor.
	 */
	private function __construct() {
		$this->compatibility = new Compatibility();
		$this->settings      = new Settings();
		$this->processor     = new Processor( $this->settings );
	}

	/**
	 * Retrieve singleton instance.
	 *
	 * @return Plugin
	 */
	public static function instance(): Plugin {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Boot plugin services on plugins_loaded.
	 *
	 * @return void
	 */
	public static function boot(): void {
		$plugin = self::instance();
		$plugin->init();
	}

	/**
	 * Activation handler with strict compatibility gate.
	 *
	 * @return void
	 */
	public static function activate(): void {
		$compatibility = new Compatibility();
		$report        = $compatibility->evaluate();

		if ( empty( $report['compatible'] ) ) {
			deactivate_plugins( plugin_basename( OPTIFY_FILE ) );

			$failed = array();
			foreach ( $report['checks'] as $check ) {
				if ( empty( $check['ok'] ) ) {
					$failed[] = sprintf( '%s: %s (requires %s)', $check['label'], $check['current'], $check['req'] );
				}
			}

			wp_die(
				esc_html__( 'Optify could not be activated because your environment does not meet minimum requirements: ', 'optify-image-resize-and-optimisation' ) . esc_html( implode( '; ', $failed ) ),
				esc_html__( 'Plugin Activation Blocked', 'optify-image-resize-and-optimisation' ),
				array( 'back_link' => true )
			);
		}

		if ( ! wp_next_scheduled( 'optify_cleanup_staging' ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'optify_cleanup_staging' );
		}
	}

	/**
	 * Deactivation cleanup handler.
	 *
	 * @return void
	 */
	public static function deactivate(): void {
		wp_clear_scheduled_hook( 'optify_cleanup_staging' );
		$settings  = new Settings();
		$processor = new Processor( $settings );
		$processor->purge_stale_staging( 0 );
	}

	/**
	 * Wire up core services and Phase 2 modules.
	 *
	 * @return void
	 */
	public function init(): void {
		$this->settings->register_hooks();
		$this->processor->register_hooks();

		if ( is_admin() ) {
			$admin = new Admin( $this->processor, $this->settings, $this->compatibility );
			$admin->register_hooks();
		}

		/**
		 * Allow Phase 2 extensions (Batch Synchronizer, Log Generator, WebP Converter) to register modules.
		 *
		 * @param Plugin $plugin Active plugin container.
		 */
		do_action( 'optify_register_modules', $this );

		foreach ( $this->modules as $module ) {
			$module->register_hooks();
		}
	}

	/**
	 * Register a declarative module implementing Module_Interface.
	 *
	 * @param Module_Interface $module Module instance.
	 * @return void
	 */
	public function register_module( Module_Interface $module ): void {
		$this->modules[ $module->get_id() ] = $module;
	}
}
