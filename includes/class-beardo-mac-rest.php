<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * REST API for the console. Four routes:
 *   GET  beardo-mac/v1/matrix  -> sites + per-plugin state for the DataViews grid
 *   POST beardo-mac/v1/job     -> run ONE validated transition (the isolation unit)
 *   POST beardo-mac/v1/dry-run -> validate and classify a batch before execution
 *   GET  beardo-mac/v1/audit   -> recent audit entries with the acting user resolved
 *   GET  beardo-mac/v1/audit/export -> CSV/Excel download (see Beardo_MAC_Export_Route)
 *
 * Auth: REST cookie auth already enforces the wp_rest nonce before our
 * permission_callback runs; the callback then requires super admin. Each posted
 * value is validated against a server-side allowlist (security-rules Rule 07)
 * by Beardo_MAC_Job_Rules.
 */
class Beardo_MAC_Rest {

	const NS         = 'beardo-mac/v1';
	const ARG_ACTION = 'job_action';
	const ARG_PLUGIN = 'plugin';
	const ARG_BLOG   = 'blog_id';
	const ARG_USER   = 'user_id';
	const ARG_JOBS   = 'jobs';
	const SCOPE_SITE = 'site';
	const SCOPE_NET  = 'network';

	// Hardening cap: a dry-run batch is normally plugins x sites for one modal,
	// so anything past this is a malformed or runaway payload, not a real job.
	const MAX_DRY_RUN_JOBS = 500;

	/**
	 * Job validation + dry-run health rules.
	 *
	 * @var Beardo_MAC_Job_Rules
	 */
	private $rules;

	/**
	 * Audit export route (args + callback).
	 *
	 * @var Beardo_MAC_Export_Route
	 */
	private $export_route;

	public function __construct() {
		$this->rules        = new Beardo_MAC_Job_Rules();
		$this->export_route = new Beardo_MAC_Export_Route();
	}

	/**
	 * Hook route registration.
	 */
	public function register() {
		add_action( 'rest_api_init', array( $this, 'routes' ) );
	}

	/**
	 * Register every route.
	 */
	public function routes() {
		register_rest_route(
			self::NS,
			'/matrix',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_matrix' ),
				'permission_callback' => array( $this, 'can_manage' ),
			)
		);

		register_rest_route(
			self::NS,
			'/job',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'run_job' ),
				'permission_callback' => array( $this, 'can_manage' ),
				'args'                => $this->job_args(),
			)
		);

		register_rest_route(
			self::NS,
			'/dry-run',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'dry_run_jobs' ),
				'permission_callback' => array( $this, 'can_manage' ),
				'args'                => $this->dry_run_args(),
			)
		);

		register_rest_route(
			self::NS,
			'/audit',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_audit' ),
				'permission_callback' => array( $this, 'can_manage' ),
				'args'                => $this->audit_args(),
			)
		);

		register_rest_route(
			self::NS,
			'/audit/export',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this->export_route, 'handle' ),
				'permission_callback' => array( $this, 'can_manage' ),
				'args'                => $this->export_route->args( $this->audit_args() ),
			)
		);
	}

	/**
	 * Sanitize schema for the audit route: row cap plus optional filters.
	 *
	 * @return array
	 */
	private function audit_args() {
		$int_arg = array(
			'required'          => false,
			'sanitize_callback' => 'absint',
			'default'           => 0,
		);

		return array(
			'limit'          => array_merge( $int_arg, array( 'default' => 100 ) ),
			self::ARG_USER   => $int_arg,
			self::ARG_BLOG   => $int_arg,
			self::ARG_PLUGIN => array(
				'required'          => false,
				'sanitize_callback' => 'sanitize_text_field',
				'default'           => '',
			),
		);
	}

	/**
	 * GET audit: recent entries for the Audit Log tab, optionally filtered
	 * by acting user, site, or plugin, plus the facets for the filter UI.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function get_audit( WP_REST_Request $request ) {
		$audit   = new Beardo_MAC_Audit();
		$filters = Beardo_MAC_Export_Route::filters( $request );

		return rest_ensure_response(
			array(
				'entries' => $audit->recent_entries( absint( $request->get_param( 'limit' ) ), $filters ),
				'facets'  => $audit->facets(),
			)
		);
	}

	/**
	 * Sanitize schema for the job route.
	 *
	 * @return array
	 */
	private function job_args() {
		return array(
			self::ARG_ACTION => array(
				'required'          => true,
				'type'              => 'string',
				'enum'              => Beardo_MAC_Engine::allowed_actions(),
				'validate_callback' => 'rest_validate_request_arg',
				'sanitize_callback' => 'sanitize_key',
			),
			self::ARG_PLUGIN => array(
				'required'          => true,
				'type'              => 'string',
				'validate_callback' => 'rest_validate_request_arg',
				'sanitize_callback' => 'sanitize_text_field',
			),
			self::ARG_BLOG   => array(
				'required'          => false,
				'type'              => 'integer',
				'minimum'           => 0,
				'validate_callback' => 'rest_validate_request_arg',
				'sanitize_callback' => 'absint',
				'default'           => 0,
			),
		);
	}

	/**
	 * Schema for dry-run payloads.
	 *
	 * @return array
	 */
	private function dry_run_args() {
		return array(
			self::ARG_JOBS => array(
				'required' => true,
				'type'     => 'array',
				'maxItems' => self::MAX_DRY_RUN_JOBS,
				'items'    => array( 'type' => 'object' ),
			),
		);
	}

	/**
	 * Super-admin gate.
	 *
	 * @return bool
	 */
	public function can_manage() {
		return is_super_admin() && current_user_can( Beardo_MAC::CAPABILITY );
	}

	/**
	 * GET matrix: site IDs plus one payload row per toggleable plugin.
	 *
	 * @return WP_REST_Response
	 */
	public function get_matrix() {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		$all_plugins = get_plugins();
		$plugins     = $this->toggleable_plugins( $all_plugins );
		$site_ids    = $this->site_ids();
		$matrix      = ( new Beardo_MAC_State() )->build_matrix( array_keys( $plugins ), $site_ids );

		$rows = array();
		foreach ( $plugins as $basename => $header ) {
			$rows[] = $this->row_payload( $basename, $header, $matrix[ $basename ] ?? array(), count( $site_ids ) );
		}

		$rows = array_merge( $rows, $this->dead_reference_rows( $site_ids, array_keys( $all_plugins ) ) );

		usort(
			$rows,
			static function ( $left, $right ) {
				return strnatcasecmp( (string) $left['name'], (string) $right['name'] );
			}
		);

		return rest_ensure_response(
			array(
				'sites'      => $site_ids,
				'site_names' => Beardo_MAC_Audit::site_labels( $site_ids ),
				'site_links' => $this->site_links( $site_ids ),
				'rows'       => $rows,
			)
		);
	}

	/**
	 * Where each site lives, so the console can link from a plugin's active
	 * count straight to the sites running it. link-template functions only,
	 * which are loaded under REST (wp-admin/includes is not).
	 *
	 * @param int[] $site_ids Site IDs.
	 * @return array<int,array{home:string,plugins:string}>
	 */
	private function site_links( array $site_ids ) {
		$links = array();
		foreach ( $site_ids as $blog_id ) {
			$blog_id           = (int) $blog_id;
			$links[ $blog_id ] = array(
				'home'    => esc_url_raw( get_home_url( $blog_id, '/' ) ),
				'plugins' => esc_url_raw( get_admin_url( $blog_id, 'plugins.php' ) ),
			);
		}
		return $links;
	}

	/**
	 * Shape one plugin row for the client.
	 *
	 * @param string $basename Plugin basename.
	 * @param array  $header   Plugin header.
	 * @param array  $row      State row.
	 * @param int    $total    Total site count.
	 * @return array
	 */
	private function row_payload( $basename, array $header, array $row, $total ) {
		$sites        = $row['sites'] ?? array();
		$active_sites = array();
		foreach ( $sites as $blog_id => $status ) {
			if ( Beardo_MAC_State::STATUS_ACTIVE === $status ) {
				$active_sites[] = (int) $blog_id;
			}
		}

		return array(
			'id'           => $basename,
			'name'         => $header['Name'] ?? $basename,
			'network'      => ! empty( $row['network_active'] ),
			'active_count' => (int) ( $row['active_count'] ?? 0 ),
			'total'        => (int) $total,
			'stale_sites'  => array_map( 'intval', $row['stale_sites'] ?? array() ),
			'active_sites' => $active_sites,
		);
	}

	/**
	 * POST job: validate then run one transition; audit; return the result.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function run_job( WP_REST_Request $request ) {
		$action  = (string) $request->get_param( self::ARG_ACTION );
		$plugin  = (string) $request->get_param( self::ARG_PLUGIN );
		$blog_id = absint( $request->get_param( self::ARG_BLOG ) );

		$error = $this->rules->validate( $action, $plugin, $blog_id );
		if ( null === $error ) {
			$error = $this->rules->check_run_preconditions( $action, $plugin );
		}
		if ( is_wp_error( $error ) ) {
			return $error;
		}

		$is_network = $this->rules->is_network_action( $action );
		$blog_id    = $is_network ? 0 : $blog_id;
		$result     = ( new Beardo_MAC_Engine() )->run( $action, $plugin, $blog_id );

		$this->audit( $plugin, $action, $is_network, $blog_id, $result );

		return rest_ensure_response(
			array(
				'status'  => $result['status'],
				'message' => $result['message'],
			)
		);
	}

	/**
	 * Dry-run a batch of jobs on the server and report readiness.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function dry_run_jobs( WP_REST_Request $request ) {
		$jobs = $request->get_param( self::ARG_JOBS );
		if ( ! is_array( $jobs ) ) {
			return new WP_Error( 'beardo_mac_bad_jobs', __( 'Jobs payload must be an array.', 'beardo-multisite-activation-console' ), array( 'status' => 400 ) );
		}

		if ( count( $jobs ) > self::MAX_DRY_RUN_JOBS ) {
			return new WP_Error(
				'beardo_mac_too_many_jobs',
				sprintf(
					/* translators: %d: maximum number of jobs accepted in one dry-run request. */
					__( 'Dry-run payload exceeds the %d-job limit; split the batch.', 'beardo-multisite-activation-console' ),
					self::MAX_DRY_RUN_JOBS
				),
				array( 'status' => 400 )
			);
		}

		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		$evaluated = array();
		$summary   = array(
			'total'                        => 0,
			Beardo_MAC_Job_Rules::HEALTH_RUN     => 0,
			Beardo_MAC_Job_Rules::HEALTH_SKIPPED => 0,
			Beardo_MAC_Job_Rules::HEALTH_BLOCKED => 0,
		);

		$assumed_network = array();
		foreach ( $jobs as $raw_job ) {
			$summary['total']++;

			$row = $this->rules->evaluate_batch_job( $this->normalize_job( $raw_job ), $assumed_network );
			$summary[ $row['status'] ]++;
			$evaluated[] = $row;
		}

		return rest_ensure_response(
			array(
				'summary' => $summary,
				'jobs'    => $evaluated,
			)
		);
	}

	/**
	 * Normalize one posted job entry.
	 *
	 * @param mixed $raw_job Raw entry.
	 * @return array{job_action:string,plugin:string,blog_id:int}
	 */
	private function normalize_job( $raw_job ) {
		$job = is_array( $raw_job ) ? $raw_job : array();

		return array(
			'job_action' => sanitize_key( $job[ self::ARG_ACTION ] ?? '' ),
			'plugin'     => sanitize_text_field( $job[ self::ARG_PLUGIN ] ?? '' ),
			'blog_id'    => absint( $job[ self::ARG_BLOG ] ?? 0 ),
		);
	}

	/**
	 * Write an audit row.
	 *
	 * @param string $plugin     Plugin basename.
	 * @param string $action     Action.
	 * @param bool   $is_network Network-scoped.
	 * @param int    $blog_id    Site ID.
	 * @param array  $result     Engine result.
	 */
	private function audit( $plugin, $action, $is_network, $blog_id, array $result ) {
		( new Beardo_MAC_Audit() )->record(
			array(
				'plugin'  => $plugin,
				'action'  => $action,
				'scope'   => $is_network ? self::SCOPE_NET : self::SCOPE_SITE,
				'blog_id' => $blog_id,
				'result'  => $result['status'],
				'message' => $result['message'],
			)
		);
	}

	/**
	 * Site IDs in creation order.
	 *
	 * @return int[]
	 */
	private function site_ids() {
		return array_map(
			'intval',
			get_sites( array( 'number' => 0, 'fields' => 'ids', 'orderby' => 'id' ) )
		);
	}

	/**
	 * Installed plugins minus the protected set.
	 *
	 * @param array<string,array> $plugins Installed plugins keyed by basename.
	 * @return array<string,array>
	 */
	private function toggleable_plugins( array $plugins ) {
		foreach ( Beardo_MAC::protected_plugins() as $basename ) {
			unset( $plugins[ $basename ] );
		}
		return $plugins;
	}

	/**
	 * Build synthetic rows for dead activation references to missing plugin files.
	 *
	 * @param int[]    $site_ids          Site IDs.
	 * @param string[] $installed_basenames Installed plugin basenames.
	 * @return array<int,array>
	 */
	private function dead_reference_rows( array $site_ids, array $installed_basenames ) {
		$installed_lookup = array_fill_keys( $installed_basenames, true );

		$references = $this->collect_dead_network_references( $installed_lookup );
		$references = $this->collect_dead_site_references( $site_ids, $installed_lookup, $references );

		$rows = array();
		foreach ( $references as $basename => $ref ) {
			$rows[] = $this->dead_reference_row( $basename, $ref, count( $site_ids ) );
		}

		return $rows;
	}

	/**
	 * Dead references in the network-wide activation list.
	 *
	 * @param array<string,true> $installed_lookup Installed basenames as keys.
	 * @return array<string,array{network:bool,active_sites:int[]}>
	 */
	private function collect_dead_network_references( array $installed_lookup ) {
		$sitewide = get_site_option( 'active_sitewide_plugins', array() );
		$sitewide = is_array( $sitewide ) ? $sitewide : array();

		$references = array();
		foreach ( array_keys( $sitewide ) as $basename ) {
			if ( ! isset( $installed_lookup[ $basename ] ) ) {
				$references[ $basename ] = array(
					'network'      => true,
					'active_sites' => array(),
				);
			}
		}
		return $references;
	}

	/**
	 * Fold per-site dead references into the reference map.
	 *
	 * @param int[]              $site_ids         Site IDs.
	 * @param array<string,true> $installed_lookup Installed basenames as keys.
	 * @param array              $references       Reference map to extend.
	 * @return array<string,array{network:bool,active_sites:int[]}>
	 */
	private function collect_dead_site_references( array $site_ids, array $installed_lookup, array $references ) {
		foreach ( $site_ids as $blog_id ) {
			$active = get_blog_option( $blog_id, 'active_plugins', array() );
			$active = is_array( $active ) ? $active : array();

			foreach ( $active as $basename ) {
				if ( isset( $installed_lookup[ $basename ] ) ) {
					continue;
				}

				if ( ! isset( $references[ $basename ] ) ) {
					$references[ $basename ] = array(
						'network'      => false,
						'active_sites' => array(),
					);
				}

				$references[ $basename ]['active_sites'][] = (int) $blog_id;
			}
		}
		return $references;
	}

	/**
	 * Shape one dead-reference row for the client.
	 *
	 * @param string $basename    Missing plugin basename.
	 * @param array  $ref         Collected reference (network flag + site IDs).
	 * @param int    $total_sites Total site count.
	 * @return array
	 */
	private function dead_reference_row( $basename, array $ref, $total_sites ) {
		$active_sites = array_values( array_unique( array_map( 'intval', $ref['active_sites'] ) ) );
		sort( $active_sites );

		return array(
			'id'            => $basename,
			/* translators: %s: plugin basename (folder/file.php) of a missing plugin. */
			'name'          => sprintf( __( 'Missing plugin: %s', 'beardo-multisite-activation-console' ), $basename ),
			'network'       => (bool) $ref['network'],
			'active_count'  => count( $active_sites ) + ( $ref['network'] ? $total_sites : 0 ),
			'total'         => (int) $total_sites,
			'stale_sites'   => array(),
			'active_sites'  => $active_sites,
			'is_dead_ref'   => true,
			'dead_network'  => (bool) $ref['network'],
		);
	}
}
