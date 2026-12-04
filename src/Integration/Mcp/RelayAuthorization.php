<?php

namespace SmartCloud\AgentComposer\Integration\Mcp;

use SmartCloud\AgentComposer\Security\McpAccessGuard;

/** Validates a site-bound assertion from the WP Suite MCP gateway. */
final class RelayAuthorization {
	public const HEADER = 'x-wpsuite-relay-proof';
	public const NAMESPACE = 'wpsuite-mcp/v1';
	private const CACHE_REAUTHORIZATION_HEADER = 'x-wpsuite-mcp-cache-reauthorization';

	public function __construct( private readonly McpAccessGuard $guard ) {}

	public function adapter_permission( \WP_REST_Request $request ): bool|\WP_Error {
		$claims = $this->verify( $request );
		if ( is_wp_error( $claims ) ) {
			return $claims;
		}
		return $this->guard->relay_transport_permission( $claims, $claims['aud'] );
	}

	public function register(): void {
		register_rest_route( self::NAMESPACE, '/adapter', array(
			'methods'             => 'POST',
			'permission_callback' => array( $this, 'adapter_permission' ),
			'callback'            => function ( \WP_REST_Request $request ): \WP_REST_Response {
				$revision = '1' === $request->get_header( self::CACHE_REAUTHORIZATION_HEADER ) && RelayCacheRevision::may_attest()
					? RelayCacheRevision::current() : null;
				$local = new \WP_REST_Request( 'POST', '/mcp/' . ComposerMcpServer::SERVER_ID );
				$local->set_body( $request->get_body() );
				foreach ( $request->get_headers() as $name => $values ) {
					$local->set_header( $name, $values );
				}
				$response = rest_do_request( $local );
				if ( null !== $revision && RelayCacheRevision::may_attest() && $revision === RelayCacheRevision::current() ) {
					$response->header( RelayCacheRevision::HEADER, $revision );
					$response->header( self::CACHE_REAUTHORIZATION_HEADER, '1' );
				}
				return $response;
			},
		) );

		register_rest_route( self::NAMESPACE, '/cache-authorize', array(
			'methods'             => 'POST',
			'permission_callback' => array( $this, 'adapter_permission' ),
			'callback'            => function ( \WP_REST_Request $request ): \WP_REST_Response {
				$message = $request->get_json_params();
				$method = is_array( $message ) ? ( $message['method'] ?? '' ) : '';
				$name = $message['params']['name'] ?? null;
				$allowed = 'tools/list' === $method || ( 'tools/call' === $method && is_string( $name ) &&
					true === $this->guard->authorize_ability( $name ) );
				$revision = $allowed && RelayCacheRevision::may_attest() ? RelayCacheRevision::current() : null;
				$response = new \WP_REST_Response( array( 'allowed' => null !== $revision ) );
				if ( null !== $revision ) { $response->header( RelayCacheRevision::HEADER, $revision ); }
				return $response;
			},
		) );

		register_rest_route( self::NAMESPACE, '/access', array(
			'methods'             => 'POST',
			'permission_callback' => function ( \WP_REST_Request $request ): bool|\WP_Error {
				$claims = $this->verify( $request );
				if ( is_wp_error( $claims ) ) {
					return $claims;
				}
				return $this->guard->relay_read_permission( $claims, $claims['aud'] );
			},
			'callback'            => static fn(): \WP_REST_Response => new \WP_REST_Response( array( 'allowed' => true ) ),
		) );
		register_rest_route( self::NAMESPACE, '/site-builder', array(
			'methods'             => 'POST',
			'permission_callback' => function ( \WP_REST_Request $request ): bool|\WP_Error {
				$claims = $this->verify( $request );
				if ( is_wp_error( $claims ) ) {
					return $claims;
				}
				return $this->guard->relay_site_build_permission( $claims, $claims['aud'] );
			},
			'callback'            => static fn(): \WP_REST_Response => new \WP_REST_Response( array( 'allowed' => true ) ),
		) );
		register_rest_route( self::NAMESPACE, '/skills', array(
			'methods'             => 'POST',
			'permission_callback' => array( $this, 'adapter_permission' ),
			'callback'            => array( RelaySkills::class, 'response' ),
		) );
		register_rest_route( self::NAMESPACE, '/permissions', array(
			'methods'             => 'POST',
			'permission_callback' => array( $this, 'adapter_permission' ),
			'callback'            => fn(): \WP_REST_Response => new \WP_REST_Response( array( 'permissions' => $this->guard->relay_operations() ) ),
		) );
	}

	private function verify( \WP_REST_Request $request ): array|\WP_Error {
		$config = defined( 'WPSUITE_MCP_RELAY' ) ? WPSUITE_MCP_RELAY : array();
		$site = is_array( $config ) ? (string) ( $config['site'] ?? '' ) : '';
		$audience = is_array( $config ) ? (string) ( $config['audience'] ?? '' ) : '';
		$key_file = is_array( $config ) ? (string) ( $config['key_file'] ?? '' ) : '';
		$proof = (string) $request->get_header( self::HEADER );
		$error = new \WP_Error( 'wpsuite_relay_authentication_required', 'A valid WP Suite relay assertion is required.', array( 'status' => 401 ) );

		if ( '' === $site || '' === $audience || '' === $key_file || ! is_readable( $key_file )
			|| ! preg_match( '/^([A-Za-z0-9_-]{1,16000})\.([a-f0-9]{64})$/D', $proof, $parts ) ) {
			return $error;
		}
		$key = trim( (string) file_get_contents( $key_file, false, null, 0, 128 ) );
		if ( ! preg_match( '/^[a-f0-9]{64}$/D', $key )
			|| ! hash_equals( hash_hmac( 'sha256', $parts[1], hex2bin( $key ) ), $parts[2] ) ) {
			return $error;
		}
		$data = json_decode( (string) base64_decode( strtr( $parts[1], '-_', '+/' ), true ), true, 12 );
		$now = time();
		if ( ! is_array( $data ) || ( $data['site'] ?? null ) !== $site
			|| ( $data['audience'] ?? null ) !== $audience || ! is_int( $data['expires'] ?? null )
			|| $data['expires'] <= $now || $data['expires'] > $now + 30
			|| ! hash_equals( hash( 'sha256', $request->get_body() ), (string) ( $data['bodyHash'] ?? '' ) )
			|| ! is_array( $data['claims'] ?? null ) || ( $data['claims']['aud'] ?? null ) !== $audience ) {
			return $error;
		}
		return $data['claims'];
	}
}
