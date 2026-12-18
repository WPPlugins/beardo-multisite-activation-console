<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Network-admin page: a left-hand section nav (the family's standard admin
 * layout, shared with Close My Store) beside the React app. Each section is a
 * plain ?tab= link, so it has its own URL and browser title. All data flows
 * through the beardo-mac/v1 REST routes.
 */
class Beardo_MAC_Admin {

	const SLUG   = 'beardo-mac-console';
	const HANDLE = 'beardo-mac-console';

	const TAB_MATRIX = 'matrix';
	const TAB_AUDIT  = 'audit';

	/**
	 * Wire the network menu and the per-section browser title.
	 */
	public function register() {
		add_action( 'network_admin_menu', array( $this, 'add_menu' ) );
		add_filter( 'admin_title', array( $this, 'admin_title' ) );
	}

	/**
	 * Section => label, in display order.
	 *
	 * @return array<string,string>
	 */
	public function tabs() {
		return array(
			self::TAB_MATRIX => __( 'Activation Matrix', 'beardo-multisite-activation-console' ),
			self::TAB_AUDIT  => __( 'Audit Log', 'beardo-multisite-activation-console' ),
		);
	}

	/**
	 * Section named in the URL. Display only, so no nonce is needed.
	 *
	 * @return string
	 */
	public function current_tab() {
		$tab = sanitize_key( wp_unslash( $_GET['tab'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		return isset( $this->tabs()[ $tab ] ) ? $tab : self::TAB_MATRIX;
	}

	/**
	 * Browser title of the console: the open section first, so each section
	 * has its own. Display only, so no nonce is needed.
	 *
	 * @param mixed $admin_title Title WordPress built for the screen.
	 * @return mixed
	 */
	public function admin_title( $admin_title ) {
		$page = sanitize_key( wp_unslash( $_GET['page'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( self::SLUG !== $page || ! is_string( $admin_title ) ) {
			return $admin_title;
		}
		/* translators: 1: name of the open section, 2: the rest of the browser title. */
		return sprintf( __( '%1$s ‹ %2$s', 'beardo-multisite-activation-console' ), $this->tabs()[ $this->current_tab() ], $admin_title );
	}

	/**
	 * URL of one console section. The default section gets the bare page URL.
	 *
	 * @param string $tab Section key.
	 * @return string
	 */
	private function tab_url( $tab ) {
		$args = array( 'page' => self::SLUG );
		if ( self::TAB_MATRIX !== $tab ) {
			$args['tab'] = $tab;
		}
		return add_query_arg( $args, network_admin_url( 'plugins.php' ) );
	}

	/**
	 * Add the console under the network Plugins menu.
	 */
	public function add_menu() {
		$hook = add_submenu_page(
			'plugins.php',
			__( 'Activation Console', 'beardo-multisite-activation-console' ),
			__( 'Activation Console', 'beardo-multisite-activation-console' ),
			Beardo_MAC::CAPABILITY,
			self::SLUG,
			array( $this, 'render_page' )
		);
		add_action( 'admin_print_scripts-' . $hook, array( $this, 'enqueue' ) );
	}

	/**
	 * Read wp-scripts' generated asset manifest (deps + version), with a safe
	 * fallback so the page doesn't fatal before the first `npm run build`.
	 *
	 * @return array{dependencies:string[],version:string}
	 */
	private function asset_manifest() {
		$file     = BEARDO_MAC_DIR . 'build/index.asset.php';
		$fallback = array(
			'dependencies' => array( 'wp-element', 'wp-components', 'wp-dataviews', 'wp-api-fetch', 'wp-i18n' ),
			'version'      => BEARDO_MAC_VERSION,
		);

		$manifest = $fallback;
		if ( file_exists( $file ) ) {
			$loaded = include $file;
			if ( is_array( $loaded ) && isset( $loaded['dependencies'] ) ) {
				$manifest = $loaded;
			}
		}
		return $manifest;
	}

	/**
	 * Enqueue the built React bundle and hand it the REST root + nonce.
	 */
	public function enqueue() {
		$manifest = $this->asset_manifest();

		wp_enqueue_script(
			self::HANDLE,
			BEARDO_MAC_URL . 'build/index.js',
			$manifest['dependencies'],
			$manifest['version'],
			true
		);

		$style = BEARDO_MAC_DIR . 'build/index.css';
		if ( file_exists( $style ) ) {
			wp_enqueue_style( self::HANDLE, BEARDO_MAC_URL . 'build/index.css', array( 'wp-components' ), $manifest['version'] );

			// wp-scripts emits build/index-rtl.css alongside index.css. Core swaps
			// to it automatically when the admin locale is right-to-left; without
			// this the RTL file ships but is never loaded.
			wp_style_add_data( self::HANDLE, 'rtl', 'replace' );
		}

		// React strings come from @wordpress/i18n; without this the bundle's
		// __() calls can never resolve a translation. Domain Path is /languages.
		wp_set_script_translations(
			self::HANDLE,
			'beardo-multisite-activation-console',
			BEARDO_MAC_DIR . 'languages'
		);

		wp_localize_script(
			self::HANDLE,
			'BEARDO_MAC_DATA',
			array(
				'restRoot'          => esc_url_raw( rest_url() ),
				'nonce'             => wp_create_nonce( 'wp_rest' ),
				'networkPluginsUrl' => esc_url_raw( network_admin_url( 'plugins.php' ) ),
			)
		);
	}

	/**
	 * Render the page shell: heading, section nav and the React mount.
	 *
	 * #beardo-mac-root carries .beardo-mac-console, the class the stylesheet's
	 * token layer and DataViews overrides are scoped to, and admin themes
	 * (WP Admin Pro) scope their remap to that id, so it wraps both the nav
	 * and the app. React mounts on the inner #beardo-mac-app and reads the
	 * open section from its data-tab attribute.
	 */
	public function render_page() {
		if ( ! current_user_can( Beardo_MAC::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'beardo-multisite-activation-console' ) );
		}

		$tab = $this->current_tab();

		echo '<div class="wrap">';
		echo '<h1>' . esc_html__( 'Multisite Activation Console', 'beardo-multisite-activation-console' ) . '</h1>';
		echo '<div id="beardo-mac-root" class="beardo-mac-console">';
		echo '<div class="beardo-mac-layout">';
		$this->render_nav( $tab );
		printf( '<div class="beardo-mac-content"><div id="beardo-mac-app" data-tab="%s"></div></div>', esc_attr( $tab ) );
		echo '</div></div></div>';
	}

	/**
	 * Sections down the left. Plain links, so they work before the app loads.
	 *
	 * @param string $current Open section.
	 */
	private function render_nav( $current ) {
		printf( '<nav class="beardo-mac-tabs" aria-label="%s">', esc_attr__( 'Activation Console sections', 'beardo-multisite-activation-console' ) );
		foreach ( $this->tabs() as $tab => $label ) {
			printf(
				'<a class="beardo-mac-tab" href="%s"%s>%s</a>',
				esc_url( $this->tab_url( $tab ) ),
				$tab === $current ? ' aria-current="page"' : '',
				esc_html( $label )
			);
		}
		echo '</nav>';
	}
}
