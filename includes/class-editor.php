<?php
/**
 * Block editor sidebar integration.
 *
 * @package Doruva\Linkchecker
 */

namespace Doruva\Linkchecker;

defined( 'ABSPATH' ) || exit;

/**
 * Gutenberg sidebar with link stats and suggestions.
 */
class Editor {

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_action( 'enqueue_block_editor_assets', array( __CLASS__, 'assets' ) );
	}

	/**
	 * Enqueue the sidebar script for indexed post types.
	 */
	public static function assets() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || empty( $screen->post_type ) || ! in_array( $screen->post_type, Settings::post_types(), true ) ) {
			return;
		}
		if ( ! current_user_can( 'edit_posts' ) ) {
			return;
		}
		$deps = array( 'wp-plugins', 'wp-element', 'wp-components', 'wp-data', 'wp-api-fetch', 'wp-i18n', 'wp-editor' );
		if ( wp_script_is( 'wp-edit-post', 'registered' ) ) {
			$deps[] = 'wp-edit-post';
		}
		wp_enqueue_script( 'doruva-lc-editor', DORUVA_LC_URL . 'assets/js/editor-sidebar.js', $deps, DORUVA_LC_VERSION, true );
		wp_set_script_translations( 'doruva-lc-editor', 'doruva-linkchecker', DORUVA_LC_DIR . 'languages' );
		wp_enqueue_style( 'doruva-lc-editor', DORUVA_LC_URL . 'assets/css/editor.css', array(), DORUVA_LC_VERSION );
		wp_localize_script(
			'doruva-lc-editor',
			'doruvaLCEditor',
			array(
				'ns'      => Rest::NS,
				'mapUrl'  => current_user_can( Plugin::capability() ) ? admin_url( 'admin.php?page=doruva-linkchecker-map' ) : '',
				'canEdit' => current_user_can( 'edit_others_posts' ),
			)
		);
	}
}
