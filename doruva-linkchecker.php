<?php
/**
 * Plugin Name:       Doruva Linkchecker
 * Plugin URI:        https://doruva.com/en/products/wordpress-plugins/doruva-linkchecker/
 * Description:       Internal linking health, an interactive link map of all your content, orphan page detection, link suggestions and a broken link checker.
 * Version:           1.0.3
 * Requires at least: 6.4
 * Requires PHP:      7.4
 * Author:            Doruva
 * Author URI:        https://doruva.com
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       doruva-linkchecker
 * Domain Path:       /languages
 *
 * @package Doruva\Linkchecker
 */

defined( 'ABSPATH' ) || exit;

define( 'DORUVA_LC_VERSION', '1.0.3' );
define( 'DORUVA_LC_DB_VERSION', '1.0.0' );
define( 'DORUVA_LC_FILE', __FILE__ );
define( 'DORUVA_LC_DIR', plugin_dir_path( __FILE__ ) );
define( 'DORUVA_LC_URL', plugin_dir_url( __FILE__ ) );

spl_autoload_register(
	static function ( $class_name ) {
		$prefix = 'Doruva\\Linkchecker\\';
		if ( 0 !== strpos( $class_name, $prefix ) ) {
			return;
		}
		$relative = substr( $class_name, strlen( $prefix ) );
		$file     = DORUVA_LC_DIR . 'includes/class-' . strtolower( str_replace( array( '_', '\\' ), array( '-', '-' ), $relative ) ) . '.php';
		if ( is_readable( $file ) ) {
			require_once $file;
		}
	}
);

register_activation_hook( __FILE__, array( 'Doruva\\Linkchecker\\Installer', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'Doruva\\Linkchecker\\Installer', 'deactivate' ) );

add_action( 'plugins_loaded', array( 'Doruva\\Linkchecker\\Plugin', 'instance' ) );
