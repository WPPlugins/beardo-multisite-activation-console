<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reads the true activation state of every plugin across the network.
 *
 * The state that matters is a pair: (network-active?) and (per-site-active?).
 * They are NOT mutually exclusive — WP leaves per-site `active_plugins`
 * entries in place when you network-activate, which is the "stale dual state"
 * this console exists to surface and clean.
 */
class Beardo_MAC_State {

	const STATUS_NETWORK  = 'network';
	const STATUS_ACTIVE   = 'active';
	const STATUS_INACTIVE = 'inactive';

	/**
	 * Plugin basenames currently network-activated.
	 *
	 * @return string[]
	 */
	public function network_active_plugins() {
		$sitewide = get_site_option( 'active_sitewide_plugins', array() );
		return is_array( $sitewide ) ? array_keys( $sitewide ) : array();
	}

	/**
	 * Plugin basenames listed in a single site's `active_plugins` option.
	 * Read via get_blog_option to avoid a switch round-trip.
	 *
	 * @param int $blog_id Site ID.
	 * @return string[]
	 */
	public function site_active_plugins( $blog_id ) {
		$active = get_blog_option( absint( $blog_id ), 'active_plugins', array() );
		return is_array( $active ) ? $active : array();
	}

	/**
	 * A plugin is "stale" on a site when it is network-active AND still listed
	 * in that site's per-site option — a redundant, removable entry.
	 *
	 * @param string   $plugin       Plugin basename.
	 * @param string[] $net_actives  Network-active basenames.
	 * @param string[] $site_actives That site's active_plugins.
	 * @return bool
	 */
	public function is_stale( $plugin, array $net_actives, array $site_actives ) {
		return in_array( $plugin, $net_actives, true )
			&& in_array( $plugin, $site_actives, true );
	}

	/**
	 * Per-plugin summary + per-site status map for the whole matrix.
	 *
	 * @param string[] $plugins  Installed plugin basenames.
	 * @param int[]    $site_ids Site IDs to include.
	 * @return array
	 */
	public function build_matrix( array $plugins, array $site_ids ) {
		$net_actives  = $this->network_active_plugins();
		$site_actives = $this->collect_site_actives( $site_ids );

		$matrix = array();
		foreach ( $plugins as $plugin ) {
			$matrix[ $plugin ] = $this->build_row( $plugin, $net_actives, $site_actives );
		}
		return $matrix;
	}

	/**
	 * Preload each site's active_plugins once, keyed by blog_id.
	 *
	 * @param int[] $site_ids Site IDs.
	 * @return array<int,string[]>
	 */
	private function collect_site_actives( array $site_ids ) {
		$map = array();
		foreach ( $site_ids as $blog_id ) {
			$map[ (int) $blog_id ] = $this->site_active_plugins( $blog_id );
		}
		return $map;
	}

	/**
	 * Build one plugin's row: network flag, per-site statuses, stale + active counts.
	 *
	 * @param string              $plugin       Plugin basename.
	 * @param string[]            $net_actives  Network-active basenames.
	 * @param array<int,string[]> $site_actives Per-site active_plugins map.
	 * @return array
	 */
	private function build_row( $plugin, array $net_actives, array $site_actives ) {
		$is_network = in_array( $plugin, $net_actives, true );
		$row        = array(
			'network_active' => $is_network,
			'active_count'   => 0,
			'stale_sites'    => array(),
			'sites'          => array(),
		);

		foreach ( $site_actives as $blog_id => $actives ) {
			$per_site      = in_array( $plugin, $actives, true );
			$stale         = $this->is_stale( $plugin, $net_actives, $actives );
			$row['sites'][ $blog_id ] = $this->status_for( $is_network, $per_site );

			if ( $per_site || $is_network ) {
				$row['active_count']++;
			}
			if ( $stale ) {
				$row['stale_sites'][] = $blog_id;
			}
		}

		return $row;
	}

	/**
	 * Resolve a display status for a single plugin/site pair.
	 *
	 * @param bool $is_network Plugin is network-active.
	 * @param bool $per_site   Plugin is in this site's active_plugins.
	 * @return string One of the STATUS_* constants.
	 */
	private function status_for( $is_network, $per_site ) {
		$status = self::STATUS_INACTIVE;
		if ( $is_network ) {
			$status = self::STATUS_NETWORK;
		} elseif ( $per_site ) {
			$status = self::STATUS_ACTIVE;
		}
		return $status;
	}
}
