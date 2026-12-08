<?php
/**
 * Plugin uninstall cleanup.
 *
 * @package Optify
 */

declare(strict_types=1);

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

delete_option( 'optify_settings' );
wp_clear_scheduled_hook( 'optify_cleanup_staging' );

$optify_upload = wp_upload_dir();
if ( ! empty( $optify_upload['basedir'] ) ) {
	$optify_dir = trailingslashit( $optify_upload['basedir'] ) . 'optify-staging/';
	if ( is_dir( $optify_dir ) ) {
		$optify_items = glob( $optify_dir . '*' );
		if ( is_array( $optify_items ) ) {
			foreach ( $optify_items as $optify_item ) {
				if ( is_file( $optify_item ) ) {
					wp_delete_file( $optify_item );
				}
			}
		}

		$optify_htaccess = $optify_dir . '.htaccess';
		if ( file_exists( $optify_htaccess ) ) {
			wp_delete_file( $optify_htaccess );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Removing empty plugin-owned staging directory on uninstall.
		rmdir( $optify_dir );
	}
}
