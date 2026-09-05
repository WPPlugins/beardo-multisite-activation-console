<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Executes exactly ONE state transition per call — one plugin, one site.
 *
 * Isolation is the whole safety model: the AJAX layer fires one job per HTTP
 * request, so a fatal in any single plugin's activation hook takes down only
 * that one request. The other sites are untouched and the UI records the miss
 * and moves on. That is why activation runs per site here, and why nothing in
 * this class ever loops the network.
 */
class Beardo_MAC_Engine {

	const ACTION_ACTIVATE_SITE     = 'activate_site';
	const ACTION_DEACTIVATE_SITE   = 'deactivate_site';
	const ACTION_CLEAN_STALE       = 'clean_stale';
	const ACTION_CLEAN_DEAD        = 'clean_dead';
	const ACTION_NETWORK_ACTIVATE  = 'network_activate';
	const ACTION_NETWORK_DEACTIVATE = 'network_deactivate';
	const ACTION_NETWORK_DISABLE   = 'network_disable';

	/**
	 * Actions the console will accept from the client (server-side allowlist).
	 *
	 * @return string[]
	 */
	public static function allowed_actions() {
		return array(
			self::ACTION_ACTIVATE_SITE,
			self::ACTION_DEACTIVATE_SITE,
			self::ACTION_CLEAN_STALE,
			self::ACTION_CLEAN_DEAD,
			self::ACTION_NETWORK_ACTIVATE,
			self::ACTION_NETWORK_DEACTIVATE,
			self::ACTION_NETWORK_DISABLE,
		);
	}

	/**
	 * Dispatch one job. Returns a result array: status + message.
	 *
	 * @param string $action  One of the ACTION_* constants (already validated).
	 * @param string $plugin  Plugin basename (already validated).
	 * @param int    $blog_id Target site, or 0 for network-scoped actions.
	 * @return array{status:string,message:string}
	 */
	public function run( $action, $plugin, $blog_id ) {
		switch ( $action ) {
			case self::ACTION_ACTIVATE_SITE:
				$result = $this->activate_on_site( $plugin, $blog_id );
				break;
			case self::ACTION_DEACTIVATE_SITE:
				$result = $this->deactivate_on_site( $plugin, $blog_id );
				break;
			case self::ACTION_CLEAN_STALE:
				$result = $this->clean_stale_on_site( $plugin, $blog_id );
				break;
			case self::ACTION_CLEAN_DEAD:
				$result = $this->clean_dead_reference( $plugin, $blog_id );
				break;
			case self::ACTION_NETWORK_ACTIVATE:
				$result = $this->network_activate( $plugin );
				break;
			case self::ACTION_NETWORK_DEACTIVATE:
				$result = $this->network_deactivate( $plugin );
				break;
			case self::ACTION_NETWORK_DISABLE:
				$result = $this->network_disable( $plugin );
				break;
			default:
				$result = $this->result( Beardo_MAC_Audit::RESULT_ERROR, 'Unknown action.' );
		}
		return $result;
	}

	/**
	 * Activate a plugin on a single site so its activation hook fires there.
	 *
	 * @param string $plugin  Plugin basename.
	 * @param int    $blog_id Site ID.
	 * @return array
	 */
	private function activate_on_site( $plugin, $blog_id ) {
		switch_to_blog( absint( $blog_id ) );

		// Not silent: we WANT register_activation_hook to run (table/option setup).
		$outcome = activate_plugin( $plugin, '', false, false );

		restore_current_blog();

		$result = $this->result( Beardo_MAC_Audit::RESULT_SUCCESS, 'Activated on site.' );
		if ( is_wp_error( $outcome ) ) {
			$result = $this->result( Beardo_MAC_Audit::RESULT_ERROR, $outcome->get_error_message() );
		}
		return $result;
	}

	/**
	 * Deactivate a plugin on a single site (real deactivation — hook fires).
	 *
	 * @param string $plugin  Plugin basename.
	 * @param int    $blog_id Site ID.
	 * @return array
	 */
	private function deactivate_on_site( $plugin, $blog_id ) {
		switch_to_blog( absint( $blog_id ) );
		deactivate_plugins( $plugin, false, false );
		restore_current_blog();

		return $this->result( Beardo_MAC_Audit::RESULT_SUCCESS, 'Deactivated on site.' );
	}

	/**
	 * Remove a redundant per-site entry while the plugin stays network-active.
	 *
	 * This is NOT a deactivation: the plugin keeps running via network
	 * activation, so we must NOT fire the deactivation hook (that would tear
	 * down live data). We only strip the leftover flag from active_plugins.
	 *
	 * @param string $plugin  Plugin basename.
	 * @param int    $blog_id Site ID.
	 * @return array
	 */
	private function clean_stale_on_site( $plugin, $blog_id ) {
		switch_to_blog( absint( $blog_id ) );

		$active  = get_option( 'active_plugins', array() );
		$active  = is_array( $active ) ? $active : array();
		$present = in_array( $plugin, $active, true );

		if ( $present ) {
			$active = array_values( array_diff( $active, array( $plugin ) ) );
			update_option( 'active_plugins', $active );
		}

		restore_current_blog();

		$status  = $present ? Beardo_MAC_Audit::RESULT_SUCCESS : Beardo_MAC_Audit::RESULT_SKIPPED;
		$message = $present ? 'Stale entry removed.' : 'No stale entry present.';
		return $this->result( $status, $message );
	}

	/**
	 * Remove a dead plugin reference from either site or network active lists.
	 *
	 * @param string $plugin  Plugin basename.
	 * @param int    $blog_id Site ID; 0 means network list.
	 * @return array
	 */
	private function clean_dead_reference( $plugin, $blog_id ) {
		$blog_id = absint( $blog_id );

		if ( 0 === $blog_id ) {
			$sitewide = get_site_option( 'active_sitewide_plugins', array() );
			$sitewide = is_array( $sitewide ) ? $sitewide : array();
			$present  = isset( $sitewide[ $plugin ] );

			if ( $present ) {
				unset( $sitewide[ $plugin ] );
				update_site_option( 'active_sitewide_plugins', $sitewide );
			}

			$status  = $present ? Beardo_MAC_Audit::RESULT_SUCCESS : Beardo_MAC_Audit::RESULT_SKIPPED;
			$message = $present ? 'Dead network reference removed.' : 'No dead network reference present.';
			return $this->result( $status, $message );
		}

		switch_to_blog( $blog_id );

		$active  = get_option( 'active_plugins', array() );
		$active  = is_array( $active ) ? $active : array();
		$present = in_array( $plugin, $active, true );

		if ( $present ) {
			$active = array_values( array_diff( $active, array( $plugin ) ) );
			update_option( 'active_plugins', $active );
		}

		restore_current_blog();

		$status  = $present ? Beardo_MAC_Audit::RESULT_SUCCESS : Beardo_MAC_Audit::RESULT_SKIPPED;
		$message = $present ? 'Dead site reference removed.' : 'No dead site reference present.';
		return $this->result( $status, $message );
	}

	/**
	 * Network-activate a plugin (adds to active_sitewide_plugins).
	 *
	 * @param string $plugin Plugin basename.
	 * @return array
	 */
	private function network_activate( $plugin ) {
		$outcome = activate_plugin( $plugin, '', true, false );

		$result = $this->result( Beardo_MAC_Audit::RESULT_SUCCESS, 'Network activated.' );
		if ( is_wp_error( $outcome ) ) {
			$result = $this->result( Beardo_MAC_Audit::RESULT_ERROR, $outcome->get_error_message() );
		}
		return $result;
	}

	/**
	 * Network-deactivate a plugin. Silent so no per-site teardown runs during a
	 * network -> per-site conversion; the per-site activate jobs re-run setup.
	 *
	 * @param string $plugin Plugin basename.
	 * @return array
	 */
	private function network_deactivate( $plugin ) {
		deactivate_plugins( $plugin, true, true );
		return $this->result( Beardo_MAC_Audit::RESULT_SUCCESS, 'Network deactivated.' );
	}

	/**
	 * Network-deactivate a plugin WITH teardown: the deactivation hook fires.
	 * Used when a plugin is being turned off for good ("off everywhere"), so
	 * it can clean up cron events and other runtime state.
	 *
	 * @param string $plugin Plugin basename.
	 * @return array
	 */
	private function network_disable( $plugin ) {
		deactivate_plugins( $plugin, false, true );
		return $this->result( Beardo_MAC_Audit::RESULT_SUCCESS, 'Network deactivated with teardown.' );
	}

	/**
	 * Uniform result shape.
	 *
	 * @param string $status  One of Beardo_MAC_Audit::RESULT_*.
	 * @param string $message Human-readable detail.
	 * @return array{status:string,message:string}
	 */
	private function result( $status, $message ) {
		return array(
			'status'  => $status,
			'message' => $message,
		);
	}
}
