<?php
/**
 * Plugin Name:  Beardo Multisite Activation Console
 * Description:  Network-admin console to view and safely transition plugin activation
 *               state (network / per-site / off) across all subsites, with stale
 *               dual-state cleanup and an audit log.
 * Plugin URI:   https://beardo.tools/plugins/multisite-activation-console/
 * Version:      1.1.1
 * Author:       Beardo.Tools
 * Network:      true
 * Requires at least: 7.0
 * Tested up to: 7.1
 * Requires PHP: 8.0
 * License:      GPL-2.0-or-later
 * License URI:  https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:  beardo-multisite-activation-console
 * Domain Path:  /languages
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'BEARDO_MAC_VERSION', '1.1.1' );
define( 'BEARDO_MAC_FILE', __FILE__ );
define( 'BEARDO_MAC_DIR', plugin_dir_path( __FILE__ ) );
define( 'BEARDO_MAC_URL', plugin_dir_url( __FILE__ ) );

require_once BEARDO_MAC_DIR . 'includes/class-beardo-mac-audit.php';
require_once BEARDO_MAC_DIR . 'includes/class-beardo-mac-audit-export.php';
require_once BEARDO_MAC_DIR . 'includes/class-beardo-mac-export-route.php';
require_once BEARDO_MAC_DIR . 'includes/class-beardo-mac-state.php';
require_once BEARDO_MAC_DIR . 'includes/class-beardo-mac-engine.php';
require_once BEARDO_MAC_DIR . 'includes/class-beardo-mac-job-rules.php';
require_once BEARDO_MAC_DIR . 'includes/class-beardo-mac-rest.php';
require_once BEARDO_MAC_DIR . 'includes/class-beardo-mac-admin.php';

/**
 * Central config: capability gate and the protected-plugin allowlist.
 *
 * The protected list is the guardrail that stops the console deactivating
 * itself or a drop-in and locking a super admin out mid-operation.
 */
final class Beardo_MAC {

	const CAPABILITY = 'manage_network_plugins';

	/**
	 * Plugins the console must never toggle.
	 *
	 * Re-validated after the filter (never trust a filtered value — see
	 * wp-plugin-security-rules Rule 06 / quality-gate 2.5).
	 *
	 * @return string[] Plugin basenames.
	 */
	public static function protected_plugins() {
		$defaults = array( plugin_basename( BEARDO_MAC_FILE ) );

		/**
		 * Filter the protected-plugin list.
		 *
		 * @param string[] $defaults Plugin basenames that may never be toggled.
		 */
		$filtered = apply_filters( 'beardo_mac_protected_plugins', $defaults );

		$safe = array();
		if ( is_array( $filtered ) ) {
			foreach ( $filtered as $basename ) {
				$safe[] = (string) $basename;
			}
		}

		// Guarantee this plugin is always present even if a filter drops it.
		$safe[] = plugin_basename( BEARDO_MAC_FILE );

		return array_values( array_unique( $safe ) );
	}

	/**
	 * Boot the console on network admin only.
	 */
	public static function init() {
		( new Beardo_MAC_Rest() )->register();
		( new Beardo_MAC_Admin() )->register();
	}
}

register_activation_hook( __FILE__, array( 'Beardo_MAC_Audit', 'install' ) );

add_action( 'plugins_loaded', array( 'Beardo_MAC', 'init' ) );
