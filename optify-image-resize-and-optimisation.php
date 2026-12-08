<?php
/**
 * Plugin Name:       Optify - Image resize and optimisation
 * Description:       Simplest way to Optimize and Resize Images with crop/no crop, With pre optimise visual comparison and saving server space by replace original one with optimise version.
 * Version:           1.0.0
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            Sumit Sariket
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       optify-image-resize-and-optimisation
 *
 * @package Optify
 */

declare(strict_types=1);

namespace Optify;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'OPTIFY_VERSION', '1.0.0' );
define( 'OPTIFY_MIN_WP', '6.0' );
define( 'OPTIFY_TESTED_WP', '7.1' );
define( 'OPTIFY_MIN_PHP', '7.4' );
define( 'OPTIFY_TESTED_PHP', '8.4' );
define( 'OPTIFY_FILE', __FILE__ );
define( 'OPTIFY_DIR', plugin_dir_path( __FILE__ ) );
define( 'OPTIFY_URL', plugin_dir_url( __FILE__ ) );
define( 'OPTIFY_OPTION', 'optify_settings' );
define( 'OPTIFY_MAX_BATCH', 20 );

require_once OPTIFY_DIR . 'includes/contracts/interface-module.php';
require_once OPTIFY_DIR . 'includes/class-compatibility.php';
require_once OPTIFY_DIR . 'includes/class-settings.php';
require_once OPTIFY_DIR . 'includes/class-processor.php';
require_once OPTIFY_DIR . 'includes/class-admin.php';
require_once OPTIFY_DIR . 'includes/class-plugin.php';

/**
 * Retrieve the singleton Plugin instance.
 *
 * @return Plugin
 */
function optify(): Plugin {
	return Plugin::instance();
}

register_activation_hook( OPTIFY_FILE, array( Plugin::class, 'activate' ) );
register_deactivation_hook( OPTIFY_FILE, array( Plugin::class, 'deactivate' ) );

add_action( 'plugins_loaded', array( Plugin::class, 'boot' ) );
