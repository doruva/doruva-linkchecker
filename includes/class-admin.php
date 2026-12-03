<?php
/**
 * Admin screens, assets, dashboard widget and CSV export.
 *
 * @package Doruva\Linkchecker
 */

namespace Doruva\Linkchecker;

defined( 'ABSPATH' ) || exit;

/**
 * Admin UI.
 */
class Admin {

	const SLUG = 'doruva-linkchecker';

	/**
	 * Menu icon (abstract "D" mark, SVG).
	 */
	const ICON = 'data:image/svg+xml;base64,PHN2ZyB4bWxucz0iaHR0cDovL3d3dy53My5vcmcvMjAwMC9zdmciIHZpZXdCb3g9IjAgMCAxOTIgMTkyIj48cGF0aCBmaWxsPSJibGFjayIgZD0iTTUwIDI5SDExMEE3MyA2NyAwIDAgMSAxMTAgMTYzSDU2UTQ5IDE2MyA1My41IDE1Ny41TDc3IDEyN0gxMTBBMzUgMzIgMCAwIDAgMTEwIDYzSDY1TDQ2LjUgMzZRNDMuNSAyOSA1MCAyOVpNNDIgNzNhMyAzIDAgMCAxIDMtM2gxOGEzIDMgMCAwIDEgMyAzdjE4YTMgMyAwIDAgMS0zIDNINDVhMyAzIDAgMCAxLTMtM1pNMTAgOTFhMyAzIDAgMCAxIDMtM2gxM2EzIDMgMCAwIDEgMyAzdjEzYTMgMyAwIDAgMS0zIDNIMTNhMyAzIDAgMCAxLTMtM1pNNjcgOTNhMyAzIDAgMCAxIDMtM2gxOGEzIDMgMCAwIDEgMyAzdjE4YTMgMyAwIDAgMS0zIDNINzBhMyAzIDAgMCAxLTMtM1pNMjcgMTExYTMgMyAwIDAgMSAzLTNoMTlhMyAzIDAgMCAxIDMgM3YxOWEzIDMgMCAwIDEtMyAzSDMwYTMgMyAwIDAgMS0zLTNaIi8+PC9zdmc+';

	/**
	 * Hook suffixes of our pages.
	 *
	 * @var array<string,string>
	 */
	private static $hooks = array();

	/**
	 * Register hooks.
	 */
	public static function init() {
		if ( ! is_admin() ) {
			return;
		}
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'register_settings' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'wp_dashboard_setup', array( __CLASS__, 'dashboard_widget' ) );
		add_action( 'admin_post_doruva_lc_export', array( __CLASS__, 'export' ) );
		add_action( 'update_option_' . Settings::OPTION, array( __CLASS__, 'settings_changed' ), 10, 2 );
		add_filter( 'plugin_action_links_' . plugin_basename( DORUVA_LC_FILE ), array( __CLASS__, 'action_links' ) );
	}

	/**
	 * Pages: slug suffix => [menu title, page title].
	 *
	 * @return array
	 */
	public static function pages() {
		return array(
			'overview'    => array( __( 'Overview', 'doruva-linkchecker' ), __( 'Link health overview', 'doruva-linkchecker' ) ),
			'map'         => array( __( 'Link Map', 'doruva-linkchecker' ), __( 'Link map', 'doruva-linkchecker' ) ),
			'content'     => array( __( 'Content', 'doruva-linkchecker' ), __( 'Internal linking by content', 'doruva-linkchecker' ) ),
			'broken'      => array( __( 'Broken Links', 'doruva-linkchecker' ), __( 'Broken links', 'doruva-linkchecker' ) ),
			'suggestions' => array( __( 'Suggestions', 'doruva-linkchecker' ), __( 'Link suggestions', 'doruva-linkchecker' ) ),
			'reports'     => array( __( 'Reports', 'doruva-linkchecker' ), __( 'Reports', 'doruva-linkchecker' ) ),
			'settings'    => array( __( 'Settings', 'doruva-linkchecker' ), __( 'Settings', 'doruva-linkchecker' ) ),
		);
	}

	/**
	 * Page slug.
	 *
	 * @param string $key Key.
	 * @return string
	 */
	public static function slug( $key ) {
		return 'overview' === $key ? self::SLUG : self::SLUG . '-' . $key;
	}

	/**
	 * Register menus.
	 */
	public static function menu() {
		$cap = Plugin::capability();
		add_menu_page(
			__( 'Doruva Linkchecker', 'doruva-linkchecker' ),
			__( 'Linkchecker', 'doruva-linkchecker' ),
			$cap,
			self::SLUG,
			array( __CLASS__, 'render' ),
			self::ICON,
			58
		);
		$broken = Indexer::tables_ready() ? Notifications::broken_count() : 0;
		foreach ( self::pages() as $key => $labels ) {
			$title = $labels[0];
			if ( 'broken' === $key && $broken ) {
				$title .= ' <span class="awaiting-mod count-' . absint( $broken ) . '"><span class="pending-count">' . esc_html( number_format_i18n( $broken ) ) . '</span></span>';
			}
			self::$hooks[ $key ] = (string) add_submenu_page( self::SLUG, $labels[1], $title, $cap, self::slug( $key ), array( __CLASS__, 'render' ) );
		}
	}

	/**
	 * Settings link on the plugins screen.
	 *
	 * @param array $links Links.
	 * @return array
	 */
	public static function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( admin_url( 'admin.php?page=' . self::slug( 'settings' ) ) ) . '">' . esc_html__( 'Settings', 'doruva-linkchecker' ) . '</a>' );
		return $links;
	}

	/**
	 * Current page key.
	 *
	 * @return string
	 */
	public static function current() {
		$screen = get_current_screen();
		if ( ! $screen ) {
			return '';
		}
		foreach ( self::$hooks as $key => $hook ) {
			if ( $hook === $screen->id ) {
				return $key;
			}
		}
		return '';
	}

	/**
	 * Register settings.
	 */
	public static function register_settings() {
		register_setting(
			'doruva_lc_settings_group',
			Settings::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( __NAMESPACE__ . '\\Settings', 'sanitize' ),
				'default'           => Settings::defaults(),
			)
		);
	}

	/**
	 * React to settings changes that affect the index.
	 *
	 * @param mixed $old Old value.
	 * @param mixed $new New value.
	 */
	public static function settings_changed( $old, $new ) {
		Settings::flush();
		$keys = array( 'post_types', 'statuses', 'scan_menus', 'scan_widgets', 'scan_meta', 'meta_keys', 'internal_domains', 'exclude_urls', 'exclude_posts' );
		foreach ( $keys as $key ) {
			$a = is_array( $old ) && isset( $old[ $key ] ) ? $old[ $key ] : null;
			$b = is_array( $new ) && isset( $new[ $key ] ) ? $new[ $key ] : null;
			if ( $a !== $b ) {
				Scanner::start( true );
				break;
			}
		}
		Indexer::bump();
	}

	/**
	 * Enqueue assets on our screens and the dashboard.
	 *
	 * @param string $hook Hook suffix.
	 */
	public static function assets( $hook ) {
		$ver = DORUVA_LC_VERSION;
		if ( 'index.php' === $hook && current_user_can( Plugin::capability() ) ) {
			wp_enqueue_style( 'doruva-lc-admin', DORUVA_LC_URL . 'assets/css/admin.css', array(), $ver );
			return;
		}
		$key = self::current();
		if ( '' === $key ) {
			return;
		}
		wp_enqueue_style( 'doruva-lc-admin', DORUVA_LC_URL . 'assets/css/admin.css', array(), $ver );
		wp_register_script( 'doruva-lc-admin', DORUVA_LC_URL . 'assets/js/admin.js', array( 'wp-api-fetch', 'wp-i18n' ), $ver, true );
		wp_set_script_translations( 'doruva-lc-admin', 'doruva-linkchecker', DORUVA_LC_DIR . 'languages' );

		$types = array();
		foreach ( Settings::post_types() as $type ) {
			$obj            = get_post_type_object( $type );
			$types[ $type ] = $obj ? $obj->labels->singular_name : $type;
		}
		$urls = array();
		foreach ( array_keys( self::pages() ) as $page ) {
			$urls[ $page ] = admin_url( 'admin.php?page=' . self::slug( $page ) );
		}
		$cats = array();
		foreach ( get_terms(
			array(
				'taxonomy'   => 'category',
				'hide_empty' => true,
				'number'     => 300,
			)
		) as $term ) {
			if ( $term instanceof \WP_Term ) {
				$cats[] = array(
					'id'   => (int) $term->term_id,
					'name' => html_entity_decode( $term->name, ENT_QUOTES | ENT_HTML5, 'UTF-8' ),
				);
			}
		}
		wp_localize_script(
			'doruva-lc-admin',
			'doruvaLC',
			array(
				'ns'          => Rest::NS,
				'page'        => $key,
				'urls'        => $urls,
				'types'       => $types,
				'categories'  => $cats,
				'externalOn'  => (bool) Settings::get( 'check_external' ),
				'weakMax'     => (int) Settings::get( 'weak_max' ),
				'exportUrl'   => wp_nonce_url( admin_url( 'admin-post.php?action=doruva_lc_export' ), 'doruva_lc_export' ),
				'settingsUrl' => admin_url( 'admin.php?page=' . self::slug( 'settings' ) ),
				'scan'        => Scanner::state(),
				'version'     => DORUVA_LC_VERSION,
			)
		);
		wp_enqueue_script( 'doruva-lc-admin' );

		$scripts = array(
			'overview'    => array( 'overview' ),
			'map'         => array( 'force', 'map' ),
			'content'     => array( 'content' ),
			'broken'      => array( 'broken' ),
			'suggestions' => array( 'suggestions' ),
			'reports'     => array( 'reports' ),
			'settings'    => array( 'settings' ),
		);
		$deps = array( 'doruva-lc-admin' );
		foreach ( $scripts[ $key ] as $file ) {
			$handle = 'doruva-lc-' . $file;
			wp_enqueue_script( $handle, DORUVA_LC_URL . 'assets/js/' . $file . '.js', $deps, $ver, true );
			wp_set_script_translations( $handle, 'doruva-linkchecker', DORUVA_LC_DIR . 'languages' );
			$deps[] = $handle;
		}
	}

	/**
	 * Inline SVG logo mark.
	 *
	 * @return string
	 */
	public static function logo() {
		return '<svg class="dlc-logo" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 192 192" width="32" height="32" aria-hidden="true" focusable="false"><defs><linearGradient id="dlcg" x1="40" y1="30" x2="180" y2="165" gradientUnits="userSpaceOnUse"><stop offset="0" stop-color="#00E89A"/><stop offset=".55" stop-color="#01CF8B"/><stop offset="1" stop-color="#01946B"/></linearGradient><linearGradient id="dlcf" x1="140" y1="80" x2="165" y2="130" gradientUnits="userSpaceOnUse"><stop offset="0" stop-color="#005E4B"/><stop offset="1" stop-color="#027055"/></linearGradient></defs><path fill="url(#dlcg)" d="M50 29H110A73 67 0 0 1 110 163H56Q49 163 53.5 157.5L77 127H110A35 32 0 0 0 110 63H65L46.5 36Q43.5 29 50 29Z"/><path fill="url(#dlcf)" d="M141.3 81Q164 98 169 128Q150 128 125.5 124A35 32 0 0 0 141.3 81Z"/><g fill="#01D088"><rect x="42" y="70" width="24" height="24" rx="3"/><rect x="10" y="88" width="19" height="19" rx="3"/><rect x="67" y="90" width="24" height="24" rx="3"/><rect x="27" y="108" width="25" height="25" rx="3"/></g></svg>';
	}

	/**
	 * Render a page shell.
	 */
	public static function render() {
		if ( ! current_user_can( Plugin::capability() ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'doruva-linkchecker' ) );
		}
		$key   = self::current();
		$pages = self::pages();
		if ( ! isset( $pages[ $key ] ) ) {
			$key = 'overview';
		}
		?>
		<div class="wrap dlc-wrap dlc-page-<?php echo esc_attr( $key ); ?>">
			<header class="dlc-header">
				<div class="dlc-brand">
					<?php echo self::logo(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static SVG. ?>
					<div>
						<span class="dlc-brand-name"><?php esc_html_e( 'Doruva Linkchecker', 'doruva-linkchecker' ); ?></span>
						<h1 class="dlc-title"><?php echo esc_html( $pages[ $key ][1] ); ?></h1>
					</div>
				</div>
				<div class="dlc-header-actions" id="dlc-header-actions"></div>
			</header>
			<nav class="dlc-tabs" aria-label="<?php esc_attr_e( 'Linkchecker sections', 'doruva-linkchecker' ); ?>">
				<?php foreach ( $pages as $page_key => $labels ) : ?>
					<a href="<?php echo esc_url( admin_url( 'admin.php?page=' . self::slug( $page_key ) ) ); ?>" class="dlc-tab<?php echo $page_key === $key ? ' is-active' : ''; ?>"<?php echo $page_key === $key ? ' aria-current="page"' : ''; ?>><?php echo esc_html( $labels[0] ); ?></a>
				<?php endforeach; ?>
			</nav>
			<div id="dlc-scanbar" class="dlc-scanbar" hidden></div>
			<hr class="wp-header-end">
			<?php if ( 'settings' === $key ) : ?>
				<?php self::render_settings(); ?>
			<?php else : ?>
				<main id="dlc-root" class="dlc-root" data-page="<?php echo esc_attr( $key ); ?>" aria-live="polite">
					<div class="dlc-loading"><span class="dlc-spinner" aria-hidden="true"></span><?php esc_html_e( 'Loading…', 'doruva-linkchecker' ); ?></div>
					<noscript><p><?php esc_html_e( 'This screen requires JavaScript.', 'doruva-linkchecker' ); ?></p></noscript>
				</main>
			<?php endif; ?>
			<div class="dlc-toasts" id="dlc-toasts" role="status" aria-live="polite"></div>
		</div>
		<?php
	}

	/**
	 * Render the settings form.
	 */
	private static function render_settings() {
		$s     = Settings::all();
		$name  = Settings::OPTION;
		$types = get_post_types( array( 'public' => true ), 'objects' );
		unset( $types['attachment'] );
		?>
		<form method="post" action="options.php" class="dlc-settings">
			<?php settings_fields( 'doruva_lc_settings_group' ); ?>
			<div class="dlc-settings-grid">
				<section class="dlc-card">
					<h2 class="dlc-card-title"><?php esc_html_e( 'What to scan', 'doruva-linkchecker' ); ?></h2>
					<p class="dlc-muted"><?php esc_html_e( 'Choose which content is part of the link index and the link map. Changes start a fresh scan in the background.', 'doruva-linkchecker' ); ?></p>
					<fieldset class="dlc-field">
						<legend><?php esc_html_e( 'Post types', 'doruva-linkchecker' ); ?></legend>
						<div class="dlc-checks">
						<?php foreach ( $types as $type ) : ?>
							<label class="dlc-check"><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[post_types][]" value="<?php echo esc_attr( $type->name ); ?>" <?php checked( in_array( $type->name, (array) $s['post_types'], true ) ); ?>> <?php echo esc_html( $type->labels->name ); ?></label>
						<?php endforeach; ?>
						</div>
					</fieldset>
					<fieldset class="dlc-field">
						<legend><?php esc_html_e( 'Post statuses', 'doruva-linkchecker' ); ?></legend>
						<div class="dlc-checks">
							<label class="dlc-check"><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[statuses][]" value="publish" <?php checked( in_array( 'publish', (array) $s['statuses'], true ) ); ?>> <?php esc_html_e( 'Published', 'doruva-linkchecker' ); ?></label>
							<label class="dlc-check"><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[statuses][]" value="private" <?php checked( in_array( 'private', (array) $s['statuses'], true ) ); ?>> <?php esc_html_e( 'Private', 'doruva-linkchecker' ); ?></label>
						</div>
					</fieldset>
					<?php
					self::toggle( 'scan_menus', __( 'Scan navigation menus', 'doruva-linkchecker' ), __( 'Menu links are checked for errors. They do not count as inbound content links.', 'doruva-linkchecker' ) );
					self::toggle( 'scan_widgets', __( 'Scan widgets and block template parts', 'doruva-linkchecker' ), __( 'Includes block, text and HTML widgets plus header/footer template parts.', 'doruva-linkchecker' ) );
					self::toggle( 'scan_meta', __( 'Scan custom fields', 'doruva-linkchecker' ), __( 'Scans the meta keys below and, when ACF is active, text, textarea, WYSIWYG and URL fields.', 'doruva-linkchecker' ) );
					self::text( 'meta_keys', __( 'Custom field keys', 'doruva-linkchecker' ), __( 'Comma separated, e.g. intro_text, sidebar_html', 'doruva-linkchecker' ) );
					?>
				</section>

				<section class="dlc-card">
					<h2 class="dlc-card-title"><?php esc_html_e( 'Link checking', 'doruva-linkchecker' ); ?></h2>
					<p class="dlc-muted"><?php esc_html_e( 'Internal links are verified against your own content. External checking sends HEAD/GET requests to the linked websites, so it is off until you enable it.', 'doruva-linkchecker' ); ?></p>
					<?php
					self::toggle( 'check_external', __( 'Check external links', 'doruva-linkchecker' ), __( 'Opt-in: your server will request each external URL with the user agent "DoruvaLinkchecker".', 'doruva-linkchecker' ) );
					self::number( 'check_interval', __( 'Re-check healthy links every (hours)', 'doruva-linkchecker' ), 6, 720 );
					self::number( 'recheck_broken', __( 'Re-check broken links every (hours)', 'doruva-linkchecker' ), 1, 720 );
					self::number( 'timeout', __( 'Request timeout (seconds)', 'doruva-linkchecker' ), 3, 60 );
					self::number( 'concurrency', __( 'Parallel requests', 'doruva-linkchecker' ), 1, 10 );
					self::number( 'host_delay', __( 'Minimum delay per host (seconds)', 'doruva-linkchecker' ), 0, 30 );
					?>
				</section>

				<section class="dlc-card">
					<h2 class="dlc-card-title"><?php esc_html_e( 'Exclusions and domains', 'doruva-linkchecker' ); ?></h2>
					<?php
					self::textarea( 'exclude_urls', __( 'Excluded URL patterns', 'doruva-linkchecker' ), __( 'One per line. Use * as a wildcard, e.g. *example.com/private/*', 'doruva-linkchecker' ) );
					self::text( 'exclude_posts', __( 'Excluded content IDs', 'doruva-linkchecker' ), __( 'Comma separated post IDs that are left out of the index and the map.', 'doruva-linkchecker' ) );
					self::textarea( 'internal_domains', __( 'Additional internal domains', 'doruva-linkchecker' ), __( 'Old domains or aliases whose links should be treated as internal, one per line.', 'doruva-linkchecker' ) );
					self::number( 'weak_max', __( 'Weakly linked threshold (inbound links)', 'doruva-linkchecker' ), 1, 5 );
					?>
				</section>

				<section class="dlc-card">
					<h2 class="dlc-card-title"><?php esc_html_e( 'Notifications and display', 'doruva-linkchecker' ); ?></h2>
					<?php
					self::toggle( 'email_digest', __( 'Email digest of new broken links', 'doruva-linkchecker' ), __( 'Sent only when new problems were found.', 'doruva-linkchecker' ) );
					?>
					<div class="dlc-field">
						<label for="dlc-email_frequency"><?php esc_html_e( 'Digest frequency', 'doruva-linkchecker' ); ?></label>
						<select id="dlc-email_frequency" name="<?php echo esc_attr( $name ); ?>[email_frequency]">
							<option value="daily" <?php selected( $s['email_frequency'], 'daily' ); ?>><?php esc_html_e( 'Daily', 'doruva-linkchecker' ); ?></option>
							<option value="weekly" <?php selected( $s['email_frequency'], 'weekly' ); ?>><?php esc_html_e( 'Weekly', 'doruva-linkchecker' ); ?></option>
						</select>
					</div>
					<?php
					/* translators: %s: admin email address */
					self::text( 'email_to', __( 'Send digest to', 'doruva-linkchecker' ), sprintf( __( 'Leave empty to use %s.', 'doruva-linkchecker' ), get_option( 'admin_email' ) ) );
					self::toggle( 'frontend_strike', __( 'Strike through broken links on the site', 'doruva-linkchecker' ), __( 'Adds a class and a line-through style to broken links in post content for visitors.', 'doruva-linkchecker' ) );
					self::toggle( 'admin_bar', __( 'Show broken link count in the admin bar', 'doruva-linkchecker' ), '' );
					?>
				</section>

				<section class="dlc-card">
					<h2 class="dlc-card-title"><?php esc_html_e( 'Data', 'doruva-linkchecker' ); ?></h2>
					<?php
					self::number( 'retention_days', __( 'Keep undo history for (days)', 'doruva-linkchecker' ), 1, 365 );
					self::toggle( 'keep_data', __( 'Keep data when the plugin is deleted', 'doruva-linkchecker' ), __( 'When off, deleting the plugin removes its tables and settings.', 'doruva-linkchecker' ) );
					?>
				</section>
			</div>
			<div class="dlc-savebar">
				<?php submit_button( __( 'Save settings', 'doruva-linkchecker' ), 'primary dlc-btn dlc-btn-primary', 'submit', false ); ?>
			</div>
		</form>
		<?php
	}

	/**
	 * Toggle field.
	 *
	 * @param string $key   Key.
	 * @param string $label Label.
	 * @param string $help  Help.
	 */
	private static function toggle( $key, $label, $help ) {
		$s  = Settings::all();
		$id = 'dlc-' . $key;
		?>
		<div class="dlc-field dlc-field-toggle">
			<input type="hidden" name="<?php echo esc_attr( Settings::OPTION ); ?>[<?php echo esc_attr( $key ); ?>]" value="0">
			<label class="dlc-switch" for="<?php echo esc_attr( $id ); ?>">
				<input type="checkbox" role="switch" id="<?php echo esc_attr( $id ); ?>" name="<?php echo esc_attr( Settings::OPTION ); ?>[<?php echo esc_attr( $key ); ?>]" value="1" <?php checked( ! empty( $s[ $key ] ) ); ?><?php echo $help ? ' aria-describedby="' . esc_attr( $id ) . '-help"' : ''; ?>>
				<span class="dlc-switch-track" aria-hidden="true"></span>
				<span class="dlc-switch-label"><?php echo esc_html( $label ); ?></span>
			</label>
			<?php if ( $help ) : ?>
				<p class="dlc-help" id="<?php echo esc_attr( $id ); ?>-help"><?php echo esc_html( $help ); ?></p>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Number field.
	 *
	 * @param string $key   Key.
	 * @param string $label Label.
	 * @param int    $min   Min.
	 * @param int    $max   Max.
	 */
	private static function number( $key, $label, $min, $max ) {
		$s  = Settings::all();
		$id = 'dlc-' . $key;
		?>
		<div class="dlc-field dlc-field-inline">
			<label for="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $label ); ?></label>
			<input type="number" class="small-text" id="<?php echo esc_attr( $id ); ?>" name="<?php echo esc_attr( Settings::OPTION ); ?>[<?php echo esc_attr( $key ); ?>]" value="<?php echo esc_attr( (string) $s[ $key ] ); ?>" min="<?php echo esc_attr( (string) $min ); ?>" max="<?php echo esc_attr( (string) $max ); ?>">
		</div>
		<?php
	}

	/**
	 * Text field.
	 *
	 * @param string $key   Key.
	 * @param string $label Label.
	 * @param string $help  Help.
	 */
	private static function text( $key, $label, $help ) {
		$s  = Settings::all();
		$id = 'dlc-' . $key;
		?>
		<div class="dlc-field">
			<label for="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $label ); ?></label>
			<input type="text" class="regular-text" id="<?php echo esc_attr( $id ); ?>" name="<?php echo esc_attr( Settings::OPTION ); ?>[<?php echo esc_attr( $key ); ?>]" value="<?php echo esc_attr( (string) $s[ $key ] ); ?>" aria-describedby="<?php echo esc_attr( $id ); ?>-help">
			<p class="dlc-help" id="<?php echo esc_attr( $id ); ?>-help"><?php echo esc_html( $help ); ?></p>
		</div>
		<?php
	}

	/**
	 * Textarea field.
	 *
	 * @param string $key   Key.
	 * @param string $label Label.
	 * @param string $help  Help.
	 */
	private static function textarea( $key, $label, $help ) {
		$s  = Settings::all();
		$id = 'dlc-' . $key;
		?>
		<div class="dlc-field">
			<label for="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $label ); ?></label>
			<textarea id="<?php echo esc_attr( $id ); ?>" rows="3" class="large-text code" name="<?php echo esc_attr( Settings::OPTION ); ?>[<?php echo esc_attr( $key ); ?>]" aria-describedby="<?php echo esc_attr( $id ); ?>-help"><?php echo esc_textarea( (string) $s[ $key ] ); ?></textarea>
			<p class="dlc-help" id="<?php echo esc_attr( $id ); ?>-help"><?php echo esc_html( $help ); ?></p>
		</div>
		<?php
	}

	/**
	 * Dashboard widget registration.
	 */
	public static function dashboard_widget() {
		if ( ! current_user_can( Plugin::capability() ) || ! Indexer::tables_ready() ) {
			return;
		}
		wp_add_dashboard_widget( 'doruva_lc_dashboard', __( 'Link health', 'doruva-linkchecker' ), array( __CLASS__, 'render_widget' ) );
	}

	/**
	 * Score ring SVG.
	 *
	 * @param int|null $score Score.
	 * @param int      $size  Size.
	 * @return string
	 */
	public static function ring( $score, $size = 84 ) {
		$r     = 34;
		$c     = 2 * M_PI * $r;
		$val   = null === $score ? 0 : max( 0, min( 100, (int) $score ) );
		$off   = $c * ( 1 - $val / 100 );
		$class = $val >= 80 ? 'good' : ( $val >= 55 ? 'fair' : 'poor' );
		return '<svg class="dlc-ring dlc-ring-' . esc_attr( $class ) . '" width="' . (int) $size . '" height="' . (int) $size . '" viewBox="0 0 80 80" role="img" aria-label="' . esc_attr( null === $score ? '-' : (string) $val ) . '/100"><circle cx="40" cy="40" r="' . $r . '" class="dlc-ring-bg"/><circle cx="40" cy="40" r="' . $r . '" class="dlc-ring-fg" stroke-dasharray="' . esc_attr( (string) round( $c, 2 ) ) . '" stroke-dashoffset="' . esc_attr( (string) round( $off, 2 ) ) . '" transform="rotate(-90 40 40)"/><text x="40" y="46" text-anchor="middle" class="dlc-ring-text">' . esc_html( null === $score ? '–' : (string) $val ) . '</text></svg>';
	}

	/**
	 * Render the dashboard widget.
	 */
	public static function render_widget() {
		$s = Repository::stats();
		?>
		<div class="dlc-widget">
			<?php if ( ! $s['total'] ) : ?>
				<p><?php esc_html_e( 'No content has been scanned yet.', 'doruva-linkchecker' ); ?> <a href="<?php echo esc_url( admin_url( 'admin.php?page=' . self::SLUG ) ); ?>"><?php esc_html_e( 'Start a scan', 'doruva-linkchecker' ); ?></a></p>
			<?php else : ?>
				<div class="dlc-widget-top">
					<?php echo self::ring( $s['score'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in ring(). ?>
					<div>
						<strong class="dlc-widget-label"><?php esc_html_e( 'Link health score', 'doruva-linkchecker' ); ?></strong>
						<p class="dlc-muted">
							<?php
							/* translators: %s: number of content items */
							echo esc_html( sprintf( _n( '%s content item analysed', '%s content items analysed', $s['total'], 'doruva-linkchecker' ), number_format_i18n( $s['total'] ) ) );
							?>
						</p>
					</div>
				</div>
				<ul class="dlc-widget-stats">
					<li><a href="<?php echo esc_url( admin_url( 'admin.php?page=' . self::slug( 'content' ) . '&status=orphan' ) ); ?>"><span class="dlc-dot dlc-dot-orphan"></span><?php esc_html_e( 'Orphans', 'doruva-linkchecker' ); ?> <strong><?php echo esc_html( number_format_i18n( $s['counts']['orphan'] ) ); ?></strong></a></li>
					<li><a href="<?php echo esc_url( admin_url( 'admin.php?page=' . self::slug( 'content' ) . '&status=deadend' ) ); ?>"><span class="dlc-dot dlc-dot-deadend"></span><?php esc_html_e( 'Dead ends', 'doruva-linkchecker' ); ?> <strong><?php echo esc_html( number_format_i18n( $s['counts']['deadend'] ) ); ?></strong></a></li>
					<li><a href="<?php echo esc_url( admin_url( 'admin.php?page=' . self::slug( 'broken' ) ) ); ?>"><span class="dlc-dot dlc-dot-broken"></span><?php esc_html_e( 'Broken links', 'doruva-linkchecker' ); ?> <strong><?php echo esc_html( number_format_i18n( $s['broken'] ) ); ?></strong></a></li>
				</ul>
				<p class="dlc-widget-links"><a class="button" href="<?php echo esc_url( admin_url( 'admin.php?page=' . self::slug( 'map' ) ) ); ?>"><?php esc_html_e( 'Open link map', 'doruva-linkchecker' ); ?></a></p>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Escape a CSV cell (also guards against formula injection).
	 *
	 * @param mixed $value Value.
	 * @return string
	 */
	private static function csv_cell( $value ) {
		$value = is_array( $value ) ? implode( ', ', $value ) : (string) $value;
		$first = ltrim( $value, " \n" );
		if ( '' !== $value && ( in_array( $value[0], array( "\t", "\r" ), true ) || ( '' !== $first && in_array( $first[0], array( '=', '+', '-', '@' ), true ) ) ) ) {
			$value = "'" . $value;
		}
		return '"' . str_replace( '"', '""', $value ) . '"';
	}

	/**
	 * CSV export via admin-post.php.
	 */
	public static function export() {
		if ( ! current_user_can( Plugin::capability() ) ) {
			wp_die( esc_html__( 'You do not have permission to export.', 'doruva-linkchecker' ), 403 );
		}
		check_admin_referer( 'doruva_lc_export' );
		$type = isset( $_GET['type'] ) ? sanitize_key( wp_unslash( $_GET['type'] ) ) : 'content';
		$rows = array();
		switch ( $type ) {
			case 'broken':
				$rows[] = array( 'URL', 'Status', 'HTTP code', 'Final URL', 'Error', 'Internal', 'Occurrences', 'Sources', 'Last checked' );
				$page   = 1;
				do {
					$res = Repository::links(
						array(
							'view'     => 'problems',
							'per_page' => 200,
							'page'     => $page,
						)
					);
					foreach ( $res['items'] as $i ) {
						$rows[] = array( $i['url'], $i['status'], $i['code'], $i['final'], $i['error'], $i['internal'] ? 'yes' : 'no', $i['count'], wp_list_pluck( $i['sources'], 'title' ), $i['checked'] );
					}
					++$page;
				} while ( $page <= $res['pages'] );
				break;
			case 'anchors':
				$rows[] = array( 'Anchor text', 'Links', 'Distinct targets', 'Generic' );
				foreach ( Repository::report_anchors()['anchors'] as $a ) {
					$rows[] = array( $a['anchor'], $a['count'], $a['targets'], $a['generic'] ? 'yes' : 'no' );
				}
				break;
			case 'domains':
				$rows[] = array( 'Domain', 'Links', 'URLs', 'Linking content', 'Broken', 'Nofollow/sponsored' );
				foreach ( Repository::report_domains() as $d ) {
					$rows[] = array( $d['host'], $d['links'], $d['urls'], $d['sources'], $d['broken'], $d['nofollow'] );
				}
				break;
			case 'redirects':
				$rows[] = array( 'URL', 'Final URL', 'HTTP code', 'Occurrences' );
				foreach ( Repository::report_redirects() as $i ) {
					$rows[] = array( $i['url'], $i['final'], $i['code'], $i['count'] );
				}
				break;
			default:
				$type   = 'content';
				$rows[] = array( 'ID', 'Title', 'Type', 'Status', 'Inbound', 'Outbound internal', 'Outbound external', 'Broken', 'Words', 'Terms', 'Modified (GMT)', 'URL' );
				foreach ( Repository::content_all() as $i ) {
					$rows[] = array( $i['id'], $i['title'], $i['type'], $i['status'], $i['in'], $i['out'], $i['ext'], $i['broken'], $i['words'], $i['terms'], $i['modified'], $i['view'] );
				}
		}
		$csv = "\xEF\xBB\xBF";
		foreach ( $rows as $row ) {
			$csv .= implode( ',', array_map( array( __CLASS__, 'csv_cell' ), $row ) ) . "\r\n";
		}
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="doruva-linkchecker-' . $type . '-' . gmdate( 'Y-m-d' ) . '.csv"' );
		echo $csv; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CSV download, cells are quoted/escaped in csv_cell().
		exit;
	}
}
