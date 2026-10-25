<?php
/**
 * Plugin Name:       WebP Optimizer
 * Plugin URI:        https://github.com/Amirrezaheydari81/
 * Description:       Converts JPEG and PNG images in the Media Library to WebP and serves the WebP versions to browsers that support them, with safe fallback to the original files.
 * Version:           1.2.0
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * Author:            امیررضا حیدری
 * Author URI:        https://github.com/Amirrezaheydari81/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       webp-optimizer
 * Domain Path:       /languages
 *
 * @package WebPOptimizer
 */

defined( 'ABSPATH' ) || exit;

define( 'WEBPO_VERSION', '1.2.0' );
define( 'WEBPO_FILE', __FILE__ );
define( 'WEBPO_DIR', plugin_dir_path( __FILE__ ) );
define( 'WEBPO_URL', plugin_dir_url( __FILE__ ) );

/*
 * Autoloader: WebPOptimizer\Media_Scanner -> includes/class-media-scanner.php
 */
spl_autoload_register(
	static function ( $class_name ) {
		$prefix = 'WebPOptimizer\\';
		if ( 0 !== strncmp( $class_name, $prefix, strlen( $prefix ) ) ) {
			return;
		}

		$relative = substr( $class_name, strlen( $prefix ) );
		$file     = WEBPO_DIR . 'includes/class-' . strtolower( str_replace( '_', '-', $relative ) ) . '.php';

		if ( is_readable( $file ) ) {
			require_once $file;
		}
	}
);

register_activation_hook( __FILE__, array( 'WebPOptimizer\\Installer', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'WebPOptimizer\\Installer', 'deactivate' ) );

add_action( 'plugins_loaded', array( 'WebPOptimizer\\Plugin', 'instance' ) );
