<?php
/**
 * Declarative module contract for Phase 2 extensions (Batch Synchronizer, Log Generator, WebP Converter).
 *
 * @package Optify
 */

declare(strict_types=1);

namespace Optify\Contracts;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Interface Module_Interface
 */
interface Module_Interface {

	/**
	 * Unique slug identifying the module.
	 *
	 * @return string
	 */
	public function get_id(): string;

	/**
	 * Register WordPress hooks for this module.
	 *
	 * @return void
	 */
	public function register_hooks(): void;
}
