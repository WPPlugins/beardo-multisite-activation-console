<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * GET beardo-mac/v1/audit/export: the audit log as a CSV or Excel download.
 *
 * Split out of Beardo_MAC_Rest (which registers it and owns the permission
 * callback) so the route's argument schema, file assembly, and raw-body
 * serving live together. The body is file bytes, not JSON, so the response
 * carries the download headers and serve() short-circuits the JSON encoder.
 */
class Beardo_MAC_Export_Route {

	const ARG_FORMAT = 'format';
	const ARG_SCOPE  = 'scope';

	// Scope: honour the tab's current filters, or dump every row.
	const SCOPE_FILTERED = 'filtered';
	const SCOPE_ALL      = 'all';

	// Marks a response whose body is raw file bytes for serve().
	const HEADER = 'X-Beardo-MAC-Export';

	/**
	 * @var Beardo_MAC_Audit_Export
	 */
	private $exporter;

	/**
	 * @var Beardo_MAC_Audit
	 */
	private $audit;

	/**
	 * @param Beardo_MAC_Audit_Export|null $exporter File writer (injectable for tests).
	 * @param Beardo_MAC_Audit|null        $audit    Log reader (injectable for tests).
	 */
	public function __construct( ?Beardo_MAC_Audit_Export $exporter = null, ?Beardo_MAC_Audit $audit = null ) {
		$this->exporter = $exporter ? $exporter : new Beardo_MAC_Audit_Export();
		$this->audit    = $audit ? $audit : new Beardo_MAC_Audit();
	}

	/**
	 * Sanitize schema: the audit filters plus the file format and whether
	 * those filters apply. Both enums are validated by core against their
	 * allowlist before handle() runs.
	 *
	 * @param array $audit_args The audit route's filter args (user/site/plugin).
	 * @return array
	 */
	public function args( array $audit_args ) {
		unset( $audit_args['limit'] );

		$audit_args[ self::ARG_FORMAT ] = array(
			'required'          => false,
			'type'              => 'string',
			'enum'              => Beardo_MAC_Audit_Export::formats(),
			'sanitize_callback' => 'sanitize_key',
			'default'           => Beardo_MAC_Audit_Export::FORMAT_CSV,
		);
		$audit_args[ self::ARG_SCOPE ]  = array(
			'required'          => false,
			'type'              => 'string',
			'enum'              => array( self::SCOPE_FILTERED, self::SCOPE_ALL ),
			'sanitize_callback' => 'sanitize_key',
			'default'           => self::SCOPE_FILTERED,
		);

		return $audit_args;
	}

	/**
	 * The audit filters carried by a request. Shared with the audit route.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array{user_id:int,blog_id:int,plugin:string}
	 */
	public static function filters( WP_REST_Request $request ) {
		return array(
			'user_id' => absint( $request->get_param( Beardo_MAC_Rest::ARG_USER ) ),
			'blog_id' => absint( $request->get_param( Beardo_MAC_Rest::ARG_BLOG ) ),
			'plugin'  => (string) $request->get_param( Beardo_MAC_Rest::ARG_PLUGIN ),
		);
	}

	/**
	 * Route callback. Scope "filtered" applies the request's filters; "all"
	 * ignores them. An unknown format (already rejected by the enum) falls
	 * back to CSV as defence in depth.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function handle( WP_REST_Request $request ) {
		$format  = (string) $request->get_param( self::ARG_FORMAT );
		$filters = self::SCOPE_ALL === $request->get_param( self::ARG_SCOPE )
			? array()
			: self::filters( $request );

		if ( ! in_array( $format, Beardo_MAC_Audit_Export::formats(), true ) ) {
			$format = Beardo_MAC_Audit_Export::FORMAT_CSV;
		}

		$body = $this->exporter->render( $format, $this->audit->export_entries( $filters ) );
		if ( is_wp_error( $body ) ) {
			return $body;
		}

		add_filter( 'rest_pre_serve_request', array( $this, 'serve' ), 10, 2 );

		$response = new WP_REST_Response( $body );
		$response->header( 'Content-Type', Beardo_MAC_Audit_Export::mime( $format ) );
		$response->header( 'Content-Disposition', 'attachment; filename="' . Beardo_MAC_Audit_Export::filename( $format ) . '"' );
		$response->header( self::HEADER, $format );

		return $response;
	}

	/**
	 * rest_pre_serve_request: echo an export body verbatim instead of letting
	 * the REST server JSON-encode it. Only fires on responses handle()
	 * tagged, so a WP_Error still serialises as normal JSON.
	 *
	 * @param bool                   $served Whether the request was already served.
	 * @param WP_HTTP_Response|mixed $result The response.
	 * @return bool
	 */
	public function serve( $served, $result ) {
		if ( $served || ! $result instanceof WP_HTTP_Response ) {
			return $served;
		}

		if ( empty( $result->get_headers()[ self::HEADER ] ) ) {
			return $served;
		}

		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- raw CSV/XLSX file bytes served with a download Content-Type, never rendered as HTML.
		echo (string) $result->get_data();

		return true;
	}
}
