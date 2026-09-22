<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Network-level audit log for every state transition the console performs.
 *
 * One table on the base prefix (network-wide), so a single query answers
 * "who changed what, where, and when".
 */
class Beardo_MAC_Audit {

	const TABLE          = 'beardo_mac_audit_log';
	const RESULT_SUCCESS = 'success';
	const RESULT_ERROR   = 'error';
	const RESULT_SKIPPED = 'skipped';

	const CACHE_GROUP       = 'beardo_mac_audit';
	const CACHE_VERSION_KEY = 'beardo_mac_audit_version';
	const CACHE_TTL         = 60;

	// Export reads every matching row; this cap only stops a runaway table
	// from exhausting memory on one request.
	const EXPORT_MAX_ROWS = 10000;

	/**
	 * Fully-qualified table name on the network base prefix.
	 *
	 * @return string
	 */
	public static function table_name() {
		global $wpdb;
		return $wpdb->base_prefix . self::TABLE;
	}

	/**
	 * Create the audit table. Runs on activation.
	 */
	public static function install() {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$table   = self::table_name();
		$collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE {$table} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			plugin VARCHAR(255) NOT NULL DEFAULT '',
			action VARCHAR(32) NOT NULL DEFAULT '',
			scope VARCHAR(16) NOT NULL DEFAULT '',
			blog_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			result VARCHAR(16) NOT NULL DEFAULT '',
			message TEXT NULL,
			created_at DATETIME NOT NULL,
			PRIMARY KEY  (id),
			KEY plugin (plugin),
			KEY blog_id (blog_id),
			KEY created_at (created_at)
		) {$collate};";

		dbDelta( $sql );
	}

	/**
	 * Strip newlines and control characters so a crafted plugin path or error
	 * message can't forge log lines (security-rules Rule 09).
	 *
	 * @param string $message Raw message.
	 * @return string
	 */
	private function normalize_message( $message ) {
		$message = (string) $message;
		$message = preg_replace( '/[\x00-\x1F\x7F]/', ' ', $message );
		return trim( wp_strip_all_tags( $message ) );
	}

	/**
	 * Write one audit row.
	 *
	 * @param array $args plugin, action, scope, blog_id, result, message.
	 */
	public function record( array $args ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- write to the plugin's own audit table; read caches are invalidated below.
		$wpdb->insert(
			self::table_name(),
			array(
				'user_id'    => get_current_user_id(),
				'plugin'     => substr( (string) ( $args['plugin'] ?? '' ), 0, 255 ),
				'action'     => substr( (string) ( $args['action'] ?? '' ), 0, 32 ),
				'scope'      => substr( (string) ( $args['scope'] ?? '' ), 0, 16 ),
				'blog_id'    => absint( $args['blog_id'] ?? 0 ),
				'result'     => substr( (string) ( $args['result'] ?? '' ), 0, 16 ),
				'message'    => $this->normalize_message( $args['message'] ?? '' ),
				'created_at' => current_time( 'mysql' ),
			),
			array( '%d', '%s', '%s', '%s', '%d', '%s', '%s', '%s' )
		);

		$this->bump_cache_version();
	}

	/**
	 * Invalidate every cached read by bumping the version fragment embedded
	 * in read cache keys.
	 */
	private function bump_cache_version() {
		if ( false === wp_cache_incr( self::CACHE_VERSION_KEY, 1, self::CACHE_GROUP ) ) {
			wp_cache_set( self::CACHE_VERSION_KEY, 1, self::CACHE_GROUP );
		}
	}

	/**
	 * Versioned cache key so writes invalidate all cached reads at once.
	 *
	 * @param string $name Key stem.
	 * @return string
	 */
	private function cache_key( $name ) {
		$version = wp_cache_get( self::CACHE_VERSION_KEY, self::CACHE_GROUP );
		return $name . '_v' . ( false === $version ? 0 : (int) $version );
	}

	/**
	 * Recent audit rows shaped for the REST client, with the acting user
	 * resolved to a login name so the log answers "who did this".
	 *
	 * @param int $limit Row cap (bounded 1-200).
	 * @return array<int,array>
	 */
	public function recent_entries( $limit = 50, array $filters = array() ) {
		return $this->shape_entries( (array) $this->get_recent( $limit, $filters ) );
	}

	/**
	 * Every matching audit row shaped for export, newest first, without the
	 * 200-row view cap (bounded only by EXPORT_MAX_ROWS as a runaway guard).
	 *
	 * @param array $filters Optional user_id, blog_id, plugin.
	 * @return array<int,array>
	 */
	public function export_entries( array $filters = array() ) {
		return $this->shape_entries( (array) $this->query_rows( self::EXPORT_MAX_ROWS, $filters ) );
	}

	/**
	 * Shape raw table rows for the REST client / exporter.
	 *
	 * @param array $rows Raw rows.
	 * @return array<int,array>
	 */
	private function shape_entries( array $rows ) {
		$entries = array();

		foreach ( $rows as $row ) {
			$blog_id   = (int) ( $row['blog_id'] ?? 0 );
			$entries[] = array(
				'id'         => (int) ( $row['id'] ?? 0 ),
				'created_at' => (string) ( $row['created_at'] ?? '' ),
				'user'       => $this->user_label( (int) ( $row['user_id'] ?? 0 ) ),
				'plugin'     => (string) ( $row['plugin'] ?? '' ),
				'action'     => (string) ( $row['action'] ?? '' ),
				'scope'      => (string) ( $row['scope'] ?? '' ),
				'blog_id'    => $blog_id,
				'site'       => $blog_id > 0 ? self::site_label( $blog_id ) : '',
				'result'     => (string) ( $row['result'] ?? '' ),
				'message'    => (string) ( $row['message'] ?? '' ),
			);
		}

		return $entries;
	}

	/**
	 * Display label for the user who performed an action.
	 *
	 * @param int $user_id Recorded user ID (0 = no logged-in actor).
	 * @return string
	 */
	private function user_label( $user_id ) {
		if ( $user_id <= 0 ) {
			return __( 'System', 'beardo-multisite-activation-console' );
		}

		$user = get_userdata( $user_id );
		if ( $user && ! empty( $user->user_login ) ) {
			return (string) $user->user_login;
		}

		/* translators: %d: numeric ID of a user that no longer exists. */
		return sprintf( __( 'Deleted user #%d', 'beardo-multisite-activation-console' ), $user_id );
	}

	/**
	 * Most recent audit rows, optionally narrowed by user, site, or plugin.
	 *
	 * @param int   $limit   Row cap (bounded 1-200).
	 * @param array $filters Optional user_id, blog_id, plugin.
	 * @return array
	 */
	public function get_recent( $limit = 50, array $filters = array() ) {
		return $this->query_rows( max( 1, min( 200, absint( $limit ) ) ), $filters );
	}

	/**
	 * Newest-first rows matching the filters, capped at $limit. Callers bound
	 * the limit; this is the one place the audit table is read.
	 *
	 * @param int   $limit   Already-bounded row cap.
	 * @param array $filters Optional user_id, blog_id, plugin.
	 * @return array
	 */
	private function query_rows( $limit, array $filters ) {
		global $wpdb;

		$limit = absint( $limit );

		list( $where, $params ) = $this->where_clause( $filters );

		$cache_key = $this->cache_key( 'recent_' . hash( 'sha256', $where . '|' . implode( '|', $params ) . '|' . $limit ) );
		$rows      = wp_cache_get( $cache_key, self::CACHE_GROUP );
		if ( false !== $rows ) {
			return $rows;
		}

		array_unshift( $params, self::table_name() );
		$params[] = $limit;

		// The WHERE fragment holds only fixed `column = placeholder` pairs
		// built by where_clause(), which fills $params to match — the static
		// placeholder count is wrong only because it can't see inside $where.
		// Identifiers use %i, every value is bound.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- see comment above; plugin-owned table, result cached below.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i{$where} ORDER BY id DESC LIMIT %d", ...$params ), ARRAY_A );

		wp_cache_set( $cache_key, $rows, self::CACHE_GROUP, self::CACHE_TTL );

		return $rows;
	}

	/**
	 * Build the WHERE fragment + bound params for the supported filters.
	 *
	 * @param array $filters Optional user_id, blog_id, plugin.
	 * @return array{0:string,1:array} SQL fragment (with leading space) and params.
	 */
	private function where_clause( array $filters ) {
		$conditions = array();
		$params     = array();

		if ( ! empty( $filters['user_id'] ) ) {
			$conditions[] = 'user_id = %d';
			$params[]     = absint( $filters['user_id'] );
		}

		if ( ! empty( $filters['blog_id'] ) ) {
			$conditions[] = 'blog_id = %d';
			$params[]     = absint( $filters['blog_id'] );
		}

		if ( '' !== (string) ( $filters['plugin'] ?? '' ) ) {
			$conditions[] = 'plugin = %s';
			$params[]     = (string) $filters['plugin'];
		}

		return array( $conditions ? ' WHERE ' . implode( ' AND ', $conditions ) : '', $params );
	}

	/**
	 * Distinct filter values present in the log, shaped for the client's
	 * filter dropdowns (facets are unfiltered so options never disappear).
	 *
	 * @return array{users:array,plugins:string[],sites:array}
	 */
	public function facets() {
		return array(
			'users'   => $this->user_facets(),
			'plugins' => array_map( 'strval', $this->distinct_values( 'plugin' ) ),
			'sites'   => $this->site_facets(),
		);
	}

	/**
	 * Distinct acting users as value/label pairs.
	 *
	 * @return array<int,array{value:int,label:string}>
	 */
	private function user_facets() {
		$users = array();

		foreach ( $this->distinct_values( 'user_id' ) as $user_id ) {
			$users[] = array(
				'value' => (int) $user_id,
				'label' => $this->user_label( (int) $user_id ),
			);
		}

		return $users;
	}

	/**
	 * Distinct sites touched by the log as value/label pairs.
	 *
	 * @return array<int,array{value:int,label:string}>
	 */
	private function site_facets() {
		$sites = array();

		foreach ( $this->distinct_values( 'blog_id' ) as $blog_id ) {
			$blog_id = (int) $blog_id;
			if ( $blog_id > 0 ) {
				$sites[] = array(
					'value' => $blog_id,
					'label' => self::site_label( $blog_id ),
				);
			}
		}

		return $sites;
	}

	/**
	 * Distinct values of one audit column.
	 *
	 * @param string $column Class-internal column name, never user input.
	 * @return array
	 */
	private function distinct_values( $column ) {
		global $wpdb;

		if ( ! in_array( $column, array( 'user_id', 'plugin', 'blog_id' ), true ) ) {
			return array();
		}

		$cache_key = $this->cache_key( 'distinct_' . $column );
		$values    = wp_cache_get( $cache_key, self::CACHE_GROUP );
		if ( false !== $values ) {
			return (array) $values;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- plugin-owned table; identifiers bound via %i; result cached below.
		$values = (array) $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT %i FROM %i ORDER BY %i', $column, self::table_name(), $column ) );

		wp_cache_set( $cache_key, $values, self::CACHE_GROUP, self::CACHE_TTL );

		return $values;
	}

	/**
	 * Map of blog ID to display name for client site pickers.
	 *
	 * @param int[] $site_ids Site IDs.
	 * @return array<int,string>
	 */
	public static function site_labels( array $site_ids ) {
		$names = array();
		foreach ( $site_ids as $blog_id ) {
			$names[ (int) $blog_id ] = self::site_label( $blog_id );
		}
		return $names;
	}

	/**
	 * Human site label for a blog ID, falling back to the numeric ID when
	 * the site no longer exists.
	 *
	 * @param int $blog_id Site ID.
	 * @return string
	 */
	public static function site_label( $blog_id ) {
		$blog_id = absint( $blog_id );
		$details = $blog_id > 0 ? get_blog_details( $blog_id ) : false;

		if ( $details && ! empty( $details->blogname ) ) {
			return (string) $details->blogname;
		}

		/* translators: %d: numeric ID of a site that no longer exists. */
		return sprintf( __( 'Site #%d', 'beardo-multisite-activation-console' ), $blog_id );
	}
}
