<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Network-admin page: mounts the React app (Activation Matrix + Audit Log
 * tabs). All data flows through the beardo-mac/v1 REST routes.
 */
class Beardo_MAC_Admin {

	const SLUG   = 'beardo-mac-console';
	const HANDLE = 'beardo-mac-console';

	/**
	 * Wire the network menu.
	 */
	public function register() {
		add_action( 'network_admin_menu', array( $this, 'add_menu' ) );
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
				'restRoot' => esc_url_raw( rest_url() ),
				'nonce'    => wp_create_nonce( 'wp_rest' ),
			)
		);
	}

	/**
	 * Render the page shell: heading + React root. The Activation Matrix and
	 * Audit Log tabs render client-side inside #beardo-mac-root. The root
	 * carries .beardo-mac-console, the class the stylesheet's token layer
	 * and DataViews overrides are scoped to.
	 */
	public function render_page() {
		if ( ! current_user_can( Beardo_MAC::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'beardo-multisite-activation-console' ) );
		}

		echo '<div class="wrap">';
		echo '<h1>' . esc_html__( 'Multisite Activation Console', 'beardo-multisite-activation-console' ) . '</h1>';
		echo '<div id="beardo-mac-root" class="beardo-mac-console"></div>';
		echo '</div>';
	}
}
