<?php

namespace SmartCloud\AgentComposer\Infrastructure\WordPress;

use SmartCloud\AgentComposer\Infrastructure\Persistence\AuditTable;
use SmartCloud\AgentComposer\Security\McpAccessGuard;
use SmartCloud\AgentComposer\Security\McpSecuritySettings;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

final class McpSecurityController {
	public function __construct(
		private readonly McpSecuritySettings $settings,
		private readonly McpAccessGuard $guard,
		private readonly AuditTable $audit
	) {}

	public function register_routes(): void {
		register_rest_route(
			StatusController::NAMESPACE,
			'/mcp-access',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get' ),
					'permission_callback' => static fn(): bool => current_user_can( Activation::CAP_EDIT_CONFIG ),
				),
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'save' ),
					'permission_callback' => static fn(): bool => current_user_can( Activation::CAP_EDIT_CONFIG ),
				),
			)
		);
	}

	public function get( WP_REST_Request $request ): WP_REST_Response {
		unset( $request );
		return new WP_REST_Response( $this->response(), 200 );
	}

	public function save( WP_REST_Request $request ): WP_REST_Response {
		$value = $request->get_json_params();
		$value = is_array( $value ) ? $value : array();
		$current = $this->settings->get();
		$restriction = $current['restrict_cross_author_proposals'];
		if ( ! array_key_exists( 'profiles', $value ) ) { $value['profiles'] = $current['profiles']; }
		if ( ! array_key_exists( 'restrict_cross_author_proposals', $value ) ) {
			$value['restrict_cross_author_proposals'] = $restriction;
		}
		$normalized = $this->settings->normalize( $value );
		foreach ( $normalized['clients'] as $client ) {
			if ( 'invalid' === $client['scope_mode'] ) {
				return new WP_REST_Response(
					array(
						'code' => 'smartcloud_composer_client_scope_policy_invalid',
						'message' => __( 'Review the OAuth client scope policy in MCP Access. A scope allowlist must contain at least one valid Composer scope. Other modes require an empty list.', 'smartcloud-agent-composer' ),
					),
					400
				);
			}
		}
		$referenced_roles = array_values( (array) ( $value['group_roles'] ?? array() ) );
		foreach ( (array) ( $value['clients'] ?? array() ) as $client ) {
			if ( is_array( $client ) ) { $referenced_roles[] = $client['role_ceiling'] ?? ''; }
		}
		foreach ( $referenced_roles as $role ) {
			if ( is_string( $role ) && str_starts_with( $role, 'custom-' ) && ! isset( $normalized['profiles'][ $role ] ) ) {
				return new WP_REST_Response( array( 'code' => 'smartcloud_composer_custom_role_missing',
					'message' => 'A referenced custom role must exist and have a name.' ), 400 );
			}
		}
		if ( $restriction !== $normalized['restrict_cross_author_proposals'] && ! current_user_can( 'manage_options' ) ) {
			return new WP_REST_Response(
				array( 'code' => 'smartcloud_composer_proposal_policy_forbidden', 'message' => 'Only a WordPress site administrator can change the proposal ownership restriction.' ),
				403
			);
		}
		$provider   = $this->settings->provider_configuration( $normalized );
		$manual     = $normalized['identity_provider']['manual'];
		$manual_complete = '' !== $manual['region'] && '' !== $manual['user_pool_id'];
		if ( $normalized['identity_provider']['prefer_manual'] && ! $manual_complete ) {
			return new WP_REST_Response(
				array( 'code' => 'smartcloud_composer_manual_identity_incomplete', 'message' => 'AWS Region and User Pool ID are required when manual identity configuration is selected.' ),
				400
			);
		}
		if ( 'none' === $provider['source'] && ! $manual_complete ) {
			return new WP_REST_Response(
				array( 'code' => 'smartcloud_composer_identity_unresolved', 'message' => 'No Cognito provider could be resolved. Enter AWS Region and User Pool ID before saving MCP access.' ),
				400
			);
		}
		$requested_resource = $value['oauth_resource_uri'] ?? '';
		if ( $normalized['enforce_scopes'] && '' === $normalized['oauth_resource_uri'] &&
			( ! is_string( $requested_resource ) || '' !== trim( $requested_resource ) ) ) {
			return new WP_REST_Response(
				array( 'code' => 'smartcloud_composer_oauth_resource_invalid', 'message' => 'Enter a valid HTTPS resource URI for direct WordPress MCP.' ),
				400
			);
		}
		$saved = $this->settings->save( $normalized );
		$this->audit->record(
			'mcp-security-settings-updated',
			'success',
			array(
				'group_role_count' => count( $saved['group_roles'] ),
				'client_count'     => count( $saved['clients'] ),
				'enforce_scopes'   => $saved['enforce_scopes'],
				'restrict_cross_author_proposals' => $saved['restrict_cross_author_proposals'],
				'oauth_resource_configured' => '' !== $saved['oauth_resource_uri'],
				'oauth_resource_sha256' => '' !== $saved['oauth_resource_uri'] ? hash( 'sha256', $saved['oauth_resource_uri'] ) : '',
			)
		);
		return new WP_REST_Response( $this->response(), 200 );
	}

	private function response(): array {
		return array(
			'settings' => $this->settings->get(),
			'status'   => $this->guard->status(),
			'invariants' => array(
				'direct_agent_publish'       => false,
				'human_confirmation_required'=> true,
				'can_manage_proposal_restriction' => current_user_can( 'manage_options' ),
				'relay_scope_without_direct_resource' => true,
				'supported_roles'            => McpSecuritySettings::ROLES,
				'supported_scopes'           => array_map( static fn( string $scope ): string => 'composer.' . $scope, McpSecuritySettings::RESOURCE_SCOPE_NAMES ),
				'operation_permissions'     => McpSecuritySettings::PERMISSIONS,
				'role_templates'             => array_combine( McpSecuritySettings::ROLES, array_map( array( McpSecuritySettings::class, 'role_permissions' ), McpSecuritySettings::ROLES ) ),
			),
		);
	}
}
