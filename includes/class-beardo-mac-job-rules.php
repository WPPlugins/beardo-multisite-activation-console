<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Server-side rules for a single job: request validation against the action /
 * plugin / site allowlists, and dry-run health classification. Split out of
 * Beardo_MAC_Rest so the route layer stays thin and the rules are testable on
 * their own.
 */
class Beardo_MAC_Job_Rules {

	// Dry-run health statuses — a client contract mirrored in src/RunModal.jsx.
	const HEALTH_RUN     = 'run';
	const HEALTH_SKIPPED = 'skipped';
	const HEALTH_BLOCKED = 'blocked';

	/**
	 * Return the first validation failure, or null on pass.
	 *
	 * @param string $action  Action.
	 * @param string $plugin  Plugin basename.
	 * @param int    $blog_id Site ID.
	 * @return WP_Error|null
	 */
	public function validate( $action, $plugin, $blog_id ) {
		$checks = array(
			$this->check_action( $action ),
			$this->check_plugin( $action, $plugin ),
			$this->check_site( $action, $blog_id ),
		);

		$error = null;
		foreach ( $checks as $check ) {
			if ( is_wp_error( $check ) && null === $error ) {
				$error = $check;
			}
		}
		return $error;
	}

	/**
	 * Is this a network-scoped action?
	 *
	 * @param string $action Action.
	 * @return bool
	 */
	public function is_network_action( $action ) {
		return in_array(
			$action,
			array(
				Beardo_MAC_Engine::ACTION_NETWORK_ACTIVATE,
				Beardo_MAC_Engine::ACTION_NETWORK_DEACTIVATE,
				Beardo_MAC_Engine::ACTION_NETWORK_DISABLE,
			),
			true
		);
	}

	/**
	 * Is this a dead-reference cleanup action?
	 *
	 * @param string $action Action.
	 * @return bool
	 */
	public function is_dead_cleanup_action( $action ) {
		return Beardo_MAC_Engine::ACTION_CLEAN_DEAD === $action;
	}

	/**
	 * Determine whether a validated job should run or be skipped.
	 *
	 * @param string    $action         Action.
	 * @param string    $plugin         Plugin basename.
	 * @param int       $blog_id        Site ID.
	 * @param bool|null $network_active Assumed network-active state after earlier
	 *                                  jobs in the same batch; null reads live state.
	 * @return array{status:string,message:string}
	 */
	public function health( $action, $plugin, $blog_id, $network_active = null ) {
		if ( $this->is_dead_cleanup_action( $action ) ) {
			return $this->dead_cleanup_health( $plugin, $blog_id );
		}

		if ( $this->is_network_action( $action ) ) {
			return $this->network_job_health( $action, $plugin, $network_active );
		}

		return $this->site_job_health( $action, $plugin, $blog_id, $network_active );
	}

	/**
	 * Evaluate one dry-run job against live state plus the network-state
	 * changes earlier jobs in the same batch will make. Without this, a
	 * "convert to per-site" batch (network_deactivate, then activate_site
	 * per site) marks every activate_site job skipped as redundant — the
	 * plugin is still network-active when the dry run happens — and the
	 * conversion would deactivate the plugin everywhere without reactivating it.
	 *
	 * @param array $job             Normalized job (job_action, plugin, blog_id).
	 * @param array $assumed_network Plugin => bool network state after earlier
	 *                               batch jobs; updated by reference.
	 * @return array{job_action:string,plugin:string,blog_id:int,status:string,message:string}
	 */
	public function evaluate_batch_job( array $job, array &$assumed_network ) {
		$error = $this->validate( $job['job_action'], $job['plugin'], $job['blog_id'] );
		if ( is_wp_error( $error ) ) {
			return array_merge(
				$job,
				array(
					'status'  => self::HEALTH_BLOCKED,
					'message' => $error->get_error_message(),
				)
			);
		}

		$health = $this->health(
			$job['job_action'],
			$job['plugin'],
			$job['blog_id'],
			$assumed_network[ $job['plugin'] ] ?? null
		);

		if ( $this->is_network_action( $job['job_action'] ) ) {
			$assumed_network[ $job['plugin'] ] = Beardo_MAC_Engine::ACTION_NETWORK_ACTIVATE === $job['job_action'];
		}

		return array_merge( $job, $health );
	}

	/**
	 * @param string $action Action.
	 * @return true|WP_Error
	 */
	private function check_action( $action ) {
		if ( ! in_array( $action, Beardo_MAC_Engine::allowed_actions(), true ) ) {
			return new WP_Error( 'beardo_mac_bad_action', __( 'Unknown action.', 'beardo-multisite-activation-console' ), array( 'status' => 400 ) );
		}
		return true;
	}

	/**
	 * Plugin must be installed and not protected; dead-reference cleanup must
	 * target a basename with no plugin file on disk.
	 *
	 * @param string $action Action.
	 * @param string $plugin Plugin basename.
	 * @return true|WP_Error
	 */
	private function check_plugin( $action, $plugin ) {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		if ( $this->is_dead_cleanup_action( $action ) ) {
			return $this->check_dead_plugin( $plugin );
		}

		$result = true;
		if ( ! array_key_exists( $plugin, get_plugins() ) ) {
			$result = new WP_Error( 'beardo_mac_unknown_plugin', __( 'Plugin is not installed.', 'beardo-multisite-activation-console' ), array( 'status' => 400 ) );
		} elseif ( in_array( $plugin, Beardo_MAC::protected_plugins(), true ) ) {
			$result = new WP_Error( 'beardo_mac_protected', __( 'This plugin is protected from toggling.', 'beardo-multisite-activation-console' ), array( 'status' => 400 ) );
		} elseif ( Beardo_MAC_Engine::ACTION_ACTIVATE_SITE === $action && is_network_only_plugin( $plugin ) ) {
			// Core refuses per-site activation of "Network: true" plugins; so do we.
			$result = new WP_Error( 'beardo_mac_network_only', __( 'This plugin can only be network activated.', 'beardo-multisite-activation-console' ), array( 'status' => 400 ) );
		}
		return $result;
	}

	/**
	 * Live-state preconditions checked immediately before a job runs.
	 *
	 * Validation only proves the job is well formed. Clean-stale strips a
	 * plugin from a site's active_plugins WITHOUT firing its deactivation
	 * hook, which is only safe while the plugin is still network active.
	 * Otherwise it would silently switch the plugin off on that site.
	 *
	 * @param string $action Action.
	 * @param string $plugin Plugin basename.
	 * @return WP_Error|null
	 */
	public function check_run_preconditions( $action, $plugin ) {
		$error = null;
		if ( Beardo_MAC_Engine::ACTION_CLEAN_STALE === $action && ! is_plugin_active_for_network( $plugin ) ) {
			$error = new WP_Error(
				'beardo_mac_not_stale',
				__( 'Plugin is not network active, so this site entry is not stale. Use deactivate instead.', 'beardo-multisite-activation-console' ),
				array( 'status' => 409 )
			);
		}
		return $error;
	}

	/**
	 * Dead-reference cleanup may only strip basenames that are genuinely
	 * missing from disk. An installed plugin (which includes every protected
	 * plugin) must go through the real activate/deactivate actions so its
	 * hooks fire and the protected-plugin guard applies.
	 *
	 * @param string $plugin Plugin basename.
	 * @return true|WP_Error
	 */
	private function check_dead_plugin( $plugin ) {
		$result = true;
		if ( ! $this->is_valid_plugin_basename( $plugin ) ) {
			$result = new WP_Error( 'beardo_mac_bad_plugin', __( 'Plugin basename is invalid.', 'beardo-multisite-activation-console' ), array( 'status' => 400 ) );
		} elseif ( array_key_exists( $plugin, get_plugins() ) ) {
			$result = new WP_Error( 'beardo_mac_not_dead', __( 'Plugin file exists on disk; use the activate or deactivate actions instead.', 'beardo-multisite-activation-console' ), array( 'status' => 400 ) );
		}
		return $result;
	}

	/**
	 * Site-scoped actions must target a real site.
	 *
	 * @param string $action  Action.
	 * @param int    $blog_id Site ID.
	 * @return true|WP_Error
	 */
	private function check_site( $action, $blog_id ) {
		$site_agnostic = $this->is_network_action( $action )
			|| ( $this->is_dead_cleanup_action( $action ) && 0 === absint( $blog_id ) );
		if ( $site_agnostic ) {
			return true;
		}

		$valid = get_sites(
			array(
				'site__in' => array( $blog_id ),
				'number'   => 1,
				'fields'   => 'ids',
			)
		);
		if ( empty( $valid ) ) {
			return new WP_Error( 'beardo_mac_unknown_site', __( 'Target site does not exist.', 'beardo-multisite-activation-console' ), array( 'status' => 400 ) );
		}
		return true;
	}

	/**
	 * Basename shape guard for dead-reference cleanup payloads.
	 *
	 * @param string $plugin Plugin basename.
	 * @return bool
	 */
	private function is_valid_plugin_basename( $plugin ) {
		return 1 === preg_match( '/^[A-Za-z0-9._-]+\/[A-Za-z0-9._-]+\.php$/', (string) $plugin );
	}

	/**
	 * Dry-run health for network-scoped actions.
	 *
	 * @param string    $action          Action.
	 * @param string    $plugin          Plugin basename.
	 * @param bool|null $assumed_network Batch-assumed network state; null reads live state.
	 * @return array{status:string,message:string}
	 */
	private function network_job_health( $action, $plugin, $assumed_network = null ) {
		$network_active = $this->resolve_network_active( $plugin, $assumed_network );
		$skip_message   = '';

		if ( Beardo_MAC_Engine::ACTION_NETWORK_ACTIVATE === $action && $network_active ) {
			$skip_message = __( 'Already network active.', 'beardo-multisite-activation-console' );
		} elseif ( Beardo_MAC_Engine::ACTION_NETWORK_ACTIVATE !== $action && ! $network_active ) {
			$skip_message = __( 'Already not network active.', 'beardo-multisite-activation-console' );
		}

		return $this->health_for_skip_message( $skip_message );
	}

	/**
	 * Dry-run health for site-scoped actions.
	 *
	 * @param string    $action          Action.
	 * @param string    $plugin          Plugin basename.
	 * @param int       $blog_id         Site ID.
	 * @param bool|null $assumed_network Batch-assumed network state; null reads live state.
	 * @return array{status:string,message:string}
	 */
	private function site_job_health( $action, $plugin, $blog_id, $assumed_network = null ) {
		$site_actives = get_blog_option( $blog_id, 'active_plugins', array() );
		$site_actives = is_array( $site_actives ) ? $site_actives : array();
		$site_active  = in_array( $plugin, $site_actives, true );
		$network_on   = $this->resolve_network_active( $plugin, $assumed_network );

		return $this->health_for_skip_message(
			$this->site_skip_message( $action, $site_active, $network_on )
		);
	}

	/**
	 * Live network-active state unless the batch already changed it.
	 *
	 * @param string    $plugin          Plugin basename.
	 * @param bool|null $assumed_network Batch-assumed network state; null reads live state.
	 * @return bool
	 */
	private function resolve_network_active( $plugin, $assumed_network ) {
		if ( null === $assumed_network ) {
			return is_plugin_active_for_network( $plugin );
		}
		return (bool) $assumed_network;
	}

	/**
	 * Skip reason for a site-scoped job, or '' when the job should run.
	 *
	 * @param string $action      Action.
	 * @param bool   $site_active Plugin listed in the site's active_plugins.
	 * @param bool   $network_on  Plugin is network-active.
	 * @return string
	 */
	private function site_skip_message( $action, $site_active, $network_on ) {
		$skip_message = '';

		if ( Beardo_MAC_Engine::ACTION_ACTIVATE_SITE === $action && $network_on ) {
			$skip_message = __( 'Network-active plugin; site activation would be redundant.', 'beardo-multisite-activation-console' );
		} elseif ( Beardo_MAC_Engine::ACTION_ACTIVATE_SITE === $action && $site_active ) {
			$skip_message = __( 'Already active on this site.', 'beardo-multisite-activation-console' );
		} elseif ( Beardo_MAC_Engine::ACTION_DEACTIVATE_SITE === $action && ! $site_active ) {
			$skip_message = __( 'Already inactive on this site.', 'beardo-multisite-activation-console' );
		} elseif ( Beardo_MAC_Engine::ACTION_CLEAN_STALE === $action && ( ! $network_on || ! $site_active ) ) {
			$skip_message = __( 'No stale entry on this site.', 'beardo-multisite-activation-console' );
		}

		return $skip_message;
	}

	/**
	 * Dry-run health for dead-reference cleanup.
	 *
	 * @param string $plugin  Plugin basename.
	 * @param int    $blog_id Site ID; 0 targets network list.
	 * @return array{status:string,message:string}
	 */
	private function dead_cleanup_health( $plugin, $blog_id ) {
		if ( 0 === $blog_id ) {
			$sitewide = get_site_option( 'active_sitewide_plugins', array() );
			$sitewide = is_array( $sitewide ) ? $sitewide : array();

			return isset( $sitewide[ $plugin ] )
				? $this->health_result( self::HEALTH_RUN, __( 'Ready to remove dead network reference.', 'beardo-multisite-activation-console' ) )
				: $this->health_result( self::HEALTH_SKIPPED, __( 'No network dead reference present.', 'beardo-multisite-activation-console' ) );
		}

		$site_actives = get_blog_option( $blog_id, 'active_plugins', array() );
		$site_actives = is_array( $site_actives ) ? $site_actives : array();

		return in_array( $plugin, $site_actives, true )
			? $this->health_result( self::HEALTH_RUN, __( 'Ready to remove dead site reference.', 'beardo-multisite-activation-console' ) )
			: $this->health_result( self::HEALTH_SKIPPED, __( 'No site dead reference present.', 'beardo-multisite-activation-console' ) );
	}

	/**
	 * Runnable health when no skip reason applies, skipped health otherwise.
	 *
	 * @param string $skip_message Skip reason, '' when runnable.
	 * @return array{status:string,message:string}
	 */
	private function health_for_skip_message( $skip_message ) {
		if ( '' === $skip_message ) {
			return $this->health_result( self::HEALTH_RUN, __( 'Ready to run.', 'beardo-multisite-activation-console' ) );
		}

		return $this->health_result( self::HEALTH_SKIPPED, $skip_message );
	}

	/**
	 * Uniform dry-run health shape.
	 *
	 * @param string $status  One of the HEALTH_* constants.
	 * @param string $message Human-readable detail.
	 * @return array{status:string,message:string}
	 */
	private function health_result( $status, $message ) {
		return array(
			'status'  => $status,
			'message' => $message,
		);
	}
}
