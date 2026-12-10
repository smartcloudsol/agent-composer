<?php

namespace SmartCloud\AgentComposer\Integration\Mcp;

use SmartCloud\AgentComposer\Execution\Content_Proposal_Service;
use SmartCloud\AgentComposer\Execution\Draft_Service;
use SmartCloud\AgentComposer\Execution\Execution_Exception;
use SmartCloud\AgentComposer\Security\McpAccessGuard;
use SmartCloud\WPSuite\Flow\McpFormDraftSync;

/** Validates a site-bound assertion from the WP Suite MCP gateway. */
final class RelayAuthorization {
	public const HEADER = 'x-wpsuite-relay-proof';
	public const NAMESPACE = 'wpsuite-mcp/v1';
	private const CACHE_REAUTHORIZATION_HEADER = 'x-wpsuite-mcp-cache-reauthorization';
	private const FLOW_DRAFT_SYNC_TOOL = 'wpsuite-flow-form-draft-sync';

	public function __construct( private readonly McpAccessGuard $guard, private readonly ?Draft_Service $drafts = null ) {}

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
				$message = $request->get_json_params();
				if ( is_array( $message ) && 'tools/call' === ( $message['method'] ?? '' )
					&& self::FLOW_DRAFT_SYNC_TOOL === ( $message['params']['name'] ?? '' ) ) {
					return $this->flow_draft_sync( $request, $message );
				}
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
			'callback'            => function (): \WP_REST_Response {
				$permissions = $this->guard->relay_operations();
				if ( $this->can_sync_flow_draft() ) { $permissions[] = 'flow.form-draft-sync'; }
				return new \WP_REST_Response( array( 'permissions' => $permissions ) );
			},
		) );
	}

	private function can_sync_flow_draft(): bool {
		return null !== $this->drafts && class_exists( McpFormDraftSync::class )
			&& in_array( 'flow.write', $this->guard->relay_operations(), true ) && McpFormDraftSync::enabled();
	}

	private function flow_draft_sync( \WP_REST_Request $request, array $message ): \WP_REST_Response {
		$claims = $this->verify( $request );
		$args = $message['params']['arguments'] ?? null;
		$commit = is_array( $claims ) && true === ( $claims['wpsuite_flow_draft_sync_commit'] ?? false );
		if ( is_wp_error( $claims ) || ! $this->can_sync_flow_draft() || ! is_array( $args ) ||
			! is_int( $args['postId'] ?? null ) || $args['postId'] < 1 ||
			! is_string( $args['expectedRevision'] ?? null ) ||
			! preg_match( '/^[a-f0-9-]{36}$/D', $args['expectedRevision'] ) ||
			array_diff( array_keys( $args ), $commit ? array( 'postId', 'expectedRevision', 'receipt' ) : array( 'postId', 'expectedRevision' ) ) ) {
			return new \WP_REST_Response( array( 'code' => 'flow_draft_sync_not_authorized' ), 403 );
		}
		try {
			$post = $this->drafts->get_owned_draft( $args['postId'] );
			if ( '' !== (string) get_post_meta( $post->ID, Content_Proposal_Service::STATE_META, true ) ||
				! hash_equals( (string) get_post_meta( $post->ID, Draft_Service::REVISION_META, true ), $args['expectedRevision'] ) ) {
				return new \WP_REST_Response( array( 'code' => 'flow_draft_revision_conflict' ), 409 );
			}
			$output = $commit
				? McpFormDraftSync::confirm( $post, $args['expectedRevision'], (array) ( $args['receipt'] ?? array() ) )
				: McpFormDraftSync::prepare( $post, $args['expectedRevision'] );
			return is_wp_error( $output )
				? new \WP_REST_Response( array( 'code' => $output->get_error_code(), 'message' => $output->get_error_message() ), 409 )
				: new \WP_REST_Response( array( 'jsonrpc' => '2.0', 'id' => $message['id'] ?? null, 'result' => $output ) );
		} catch ( Execution_Exception ) {
			return new \WP_REST_Response( array( 'code' => 'flow_draft_not_editable' ), 403 );
		}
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
