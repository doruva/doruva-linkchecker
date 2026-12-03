<?php
/**
 * Main plugin bootstrap and module registry.
 *
 * @package Doruva\Linkchecker
 */

namespace Doruva\Linkchecker;

defined( 'ABSPATH' ) || exit;

/**
 * Plugin singleton.
 */
final class Plugin {

	/**
	 * Instance.
	 *
	 * @var Plugin|null
	 */
	private static $instance = null;

	/**
	 * Registered modules.
	 *
	 * @var array<string,string>
	 */
	private $modules = array();

	/**
	 * Get instance.
	 *
	 * @return Plugin
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
			self::$instance->boot();
		}
		return self::$instance;
	}

	/**
	 * Capability required to use the plugin screens.
	 *
	 * @return string
	 */
	public static function capability() {
		/**
		 * Filter the capability needed to access Linkchecker screens.
		 *
		 * @param string $cap Capability.
		 */
		return (string) apply_filters( 'doruva_lc_capability', 'manage_options' );
	}

	/**
	 * Boot.
	 */
	private function boot() {
		add_action( 'init', array( __CLASS__, 'load_translations' ), 1 );

		Installer::maybe_upgrade();

		$modules = array(
			'indexer'       => __NAMESPACE__ . '\\Indexer',
			'cron'          => __NAMESPACE__ . '\\Cron',
			'rest'          => __NAMESPACE__ . '\\Rest',
			'admin'         => __NAMESPACE__ . '\\Admin',
			'editor'        => __NAMESPACE__ . '\\Editor',
			'frontend'      => __NAMESPACE__ . '\\Frontend',
			'notifications' => __NAMESPACE__ . '\\Notifications',
		);
		/**
		 * Filter the module registry. Add-ons can register classes with a static init() method.
		 *
		 * @param array<string,string> $modules Module key => class name.
		 */
		$this->modules = (array) apply_filters( 'doruva_lc_modules', $modules );
		foreach ( $this->modules as $class ) {
			if ( is_string( $class ) && class_exists( $class ) && method_exists( $class, 'init' ) ) {
				call_user_func( array( $class, 'init' ) );
			}
		}

		if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( '\WP_CLI' ) ) {
			\WP_CLI::add_command( 'doruva-linkchecker', __NAMESPACE__ . '\\Cli' );
		}

		/**
		 * Fires when Doruva Linkchecker has loaded.
		 *
		 * @param Plugin $plugin Plugin instance.
		 */
		do_action( 'doruva_lc_loaded', $this );
	}

	/**
	 * Load the bundled translation when no language pack is installed.
	 * Language packs from translate.wordpress.org are loaded by WordPress automatically.
	 */
	public static function load_translations() {
		$locale = determine_locale();
		if ( is_readable( WP_LANG_DIR . '/plugins/doruva-linkchecker-' . $locale . '.mo' ) || is_readable( WP_LANG_DIR . '/plugins/doruva-linkchecker-' . $locale . '.l10n.php' ) ) {
			return;
		}
		$file = DORUVA_LC_DIR . 'languages/doruva-linkchecker-' . $locale . '.mo';
		if ( is_readable( $file ) || is_readable( substr( $file, 0, -3 ) . '.l10n.php' ) ) {
			load_textdomain( 'doruva-linkchecker', $file, $locale );
		}
	}

	/**
	 * Registered modules.
	 *
	 * @return array<string,string>
	 */
	public function modules() {
		return $this->modules;
	}
}
