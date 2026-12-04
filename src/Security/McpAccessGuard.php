<?php

namespace SmartCloud\AgentComposer\Security;

use SmartCloud\AgentComposer\Execution\Abilities;
use SmartCloud\AgentComposer\Execution\Config_Repository;
use SmartCloud\AgentComposer\Infrastructure\Persistence\AuditTable;
use SmartCloud\AgentComposer\Infrastructure\WordPress\Activation;
use SmartCloud\AgentComposer\Integration\Mcp\ComposerMcpServer;

final class McpAccessGuard {
	public const MODE_OPEN = 'OPEN';
	public const MODE_PROTECTED = 'PROTECTED';
	public const MODE_REQUIRED = 'PROTECTED_REQUIRED';
	private const ROLE_LEVEL = array( 'reader' => 1, 'contributor' => 2, 'publisher' => 3, 'site-builder' => 4 );
	private const CAPABILITY_SCOPE = array(
		'read'            => 'composer.read',
		'draft'           => 'composer.draft',
		'propose'         => 'composer.propose',
		'request_publish' => 'composer.publish.request',
		'publish_media'   => 'composer.publish.request',
		'site_build'      => 'composer.site.build',
	);

	private ?ActorContext $actor = null;
	private bool $relay_authorized = false;
	private bool $capability_filter_registered = false;
	private bool $transport_denial_audited = false;
	private bool $transport_success_audited = false;
	private bool $tool_list_audited = false;
	private array $authentication_diagnostics = array();

	public function __construct(
		private readonly McpSecuritySettings $settings,
		private readonly CognitoJwtValidator $tokens,
		private readonly Config_Repository $config,
		private readonly ?AuditTable $audit = null
	) {}

	public function register_hooks(): void {
		add_filter( 'mcp_adapter_tools_list', array( $this, 'filter_tools' ), 20, 2 );
		add_filter( 'mcp_adapter_pre_tool_call', array( $this, 'filter_tool_call' ), 20, 4 );
		add_filter( 'mcp_adapter_tool_call_result', array( $this, 'filter_tool_result' ), 20, 5 );
	}

	public function mode(): string {
		if ( McpSecuritySettings::backend_profile_enabled() ) { return self::MODE_REQUIRED; }
		try {
			if ( $this->config->is_mcp_authentication_required() ) { return self::MODE_REQUIRED; }
		} catch ( \Throwable ) {
			return self::MODE_REQUIRED;
		}
		$settings = $this->settings->get();
		$identity = $this->settings->identity_configuration();
		if ( 'none' !== $identity['source'] && ! empty( $settings['group_roles'] ) ) { return self::MODE_PROTECTED; }
		$manual = $settings['identity_provider']['manual'];
		$requires_identity = ! empty( $settings['group_roles'] ) || ! empty( $settings['clients'] )
			|| '' !== $settings['oauth_resource_uri'] || $settings['enforce_scopes']
			|| $settings['identity_provider']['prefer_manual'] || '' !== $manual['user_pool_id'] || '' !== $manual['region'];
		return $requires_identity ? self::MODE_REQUIRED : self::MODE_OPEN;
	}

	public function transport_permission( mixed $request = null ): bool|\WP_Error {
		$this->actor = null;
		ActorIdentity::set( null );
		$this->relay_authorized = false;
		$actor = $this->authenticate( $request );
		if ( is_wp_error( $actor ) ) {
			$context = array(
				'mode'           => $this->mode(),
				'bearer_present' => '' !== $this->authorization_header( $request ),
			);
			$this->audit_transport_denial( $actor, $context );
			do_action( 'smartcloud_agent_composer_mcp_access_denied', $actor, $context );
			return $actor;
		}
		$this->set_actor( $actor );
		$this->audit_transport_success( $request );
		return true;
	}

	public function authenticate( mixed $request = null ): ActorContext|\WP_Error {
		$this->authentication_diagnostics = array();
		$mode = $this->mode();
		if ( self::MODE_OPEN === $mode ) {
			$user_id = get_current_user_id();
			return new ActorContext(
				$user_id > 0 ? 'wp-user:' . $user_id : 'open:anonymous',
				'',
				$user_id > 0 ? (string) $user_id : 'anonymous',
				$user_id > 0 ? (string) wp_get_current_user()->user_email : '',
				array(),
				'open',
				array(),
				'contributor',
				$mode,
				$user_id > 0 ? 'wordpress' : 'open'
			);
		}
		$identity = $this->settings->identity_configuration();
		$settings = $this->settings->get();
		if ( 'none' === $identity['source'] || empty( $settings['group_roles'] ) ) {
			return $this->error( 'security_configuration_incomplete', 'The Site Contract requires MCP authentication, but the Composer identity configuration is incomplete.', 503 );
		}
		$authorization = $this->authorization_header( $request );
		if ( ! preg_match( '/^Bearer\s+([^\s]+)$/i', $authorization, $match ) ) {
			return $this->error( 'authentication_required', 'A Cognito Bearer access token is required.', 401 );
		}
		$this->authentication_diagnostics = $this->bearer_diagnostics( $match[1] );
		$claims = $this->tokens->validate( $match[1], $identity, (string) $settings['oauth_resource_uri'] );
		if ( is_wp_error( $claims ) ) { return $claims; }
		return $this->actor_from_claims( $claims, $settings, $mode, $request );
	}

	/** The caller must verify the relay signature before passing these claims. */
	public function authorize_relay_claims( array $claims, string $audience ): ActorContext|\WP_Error {
		$mode = $this->mode();
		$settings = $this->settings->get();
		$identity = $this->settings->identity_configuration();
		$now = time();
		if ( self::MODE_OPEN === $mode || 'none' === $identity['source'] || empty( $settings['group_roles'] ) || empty( $settings['clients'] ) ) { return $this->error( 'security_configuration_incomplete', 'Relay access requires protected identity, group and client configuration.', 503 ); }
		if ( isset( $claims['wpsuite_cimd_client_id'] ) && ! $settings['enforce_scopes'] ) {
			return $this->error( 'security_configuration_incomplete', 'Dynamic MCP clients require Composer scope enforcement.', 503 );
		}
		if ( '' === $audience || ! is_string( $claims['aud'] ?? null ) || ! hash_equals( $audience, $claims['aud'] ) || ! is_string( $claims['iss'] ?? null ) || ! hash_equals( $identity['issuer'], $claims['iss'] ) || 'access' !== ( $claims['token_use'] ?? null ) || ! is_string( $claims['sub'] ?? null ) || '' === $claims['sub'] || ! is_string( $claims['client_id'] ?? null ) || '' === $claims['client_id'] || ! is_int( $claims['exp'] ?? null ) || $claims['exp'] <= $now || ! is_int( $claims['iat'] ?? null ) || $claims['iat'] > $now || ( isset( $claims['nbf'] ) && ( ! is_int( $claims['nbf'] ) || $claims['nbf'] > $now ) ) ) { return $this->error( 'relay_claims_invalid', 'Relay access claims are invalid.', 401 ); }
		$known = false;
		foreach ( $settings['clients'] as $client ) { if ( hash_equals( (string) $client['client_id'], $claims['client_id'] ) ) { $known = true; break; } }
		if ( ! $known ) { return $this->error( 'oauth_client_not_allowed', 'This OAuth client is not allowed to use Agent Composer.', 403 ); }
		return $this->actor_from_claims( $claims, $settings, $mode, null, $audience );
	}

	public function relay_transport_permission( array $claims, string $audience ): bool|\WP_Error {
		$this->actor = null;
		ActorIdentity::set( null );
		$this->relay_authorized = false;
		$actor = $this->authorize_relay_claims( $claims, $audience );
		$this->relay_authorized = ! is_wp_error( $actor );
		if ( is_wp_error( $actor ) ) { $this->audit_transport_denial( $actor, array( 'mode' => $this->mode(), 'bearer_present' => false ) ); return $actor; }
		$this->set_actor( $actor );
		$this->audit_transport_success( null );
		return true;
	}

	public function relay_site_build_permission( array $claims, string $audience ): bool|\WP_Error {
		$authorized = $this->relay_transport_permission( $claims, $audience );
		if ( is_wp_error( $authorized ) ) { return $authorized; }
		return $this->actor_allows( $this->actor, 'site_build' ) ? true : $this->error( 'tool_not_authorized', 'The current Composer actor is not authorized for site building.', 403 );
	}

	public function relay_read_permission( array $claims, string $audience ): bool|\WP_Error {
		$authorized = $this->relay_transport_permission( $claims, $audience );
		if ( is_wp_error( $authorized ) ) {
			return $authorized;
		}
		$allowed = $this->actor?->allows_operation( 'flow.read' ) ?? $this->actor_allows( $this->actor, 'read' );
		return $allowed ? true : $this->error( 'tool_not_authorized', 'The current Composer actor cannot read this site.', 403 );
	}

	public function relay_operations(): array {
		if ( null !== $this->actor?->operation_grants() ) { return $this->actor->operation_grants(); }
		$assigned = McpSecuritySettings::role_permissions( $this->actor?->role() ?? '' );
		$broker_permissions = array( 'flow.read', 'flow.write', 'flow.execution.read', 'ai-kit.knowledge.read',
			'ai-kit.knowledge.write', 'ai-kit.knowledge.test', 'ai-kit.prompts.read', 'ai-kit.prompts.write',
			'commerce.read', 'host.read', 'host.restart', 'plugins.install', 'theme.install', 'theme.export', 'theme.candidate' );
		return array_values( array_filter(
			array_intersect( $broker_permissions, $assigned ),
			fn( string $permission ): bool => $this->actor_allows( $this->actor,
				'read' === McpSecuritySettings::PERMISSIONS[ $permission ] ? 'read' : 'site_build' )
		) );
	}

	private function actor_from_claims( array $claims, array $settings, string $mode, mixed $request, ?string $relay_audience = null ): ActorContext|\WP_Error {
		$raw_scopes = preg_split( '/\s+/', trim( (string) ( $claims['scope'] ?? '' ) ) ) ?: array();
		$groups = $this->groups_from_claims( $claims, $raw_scopes );
		$this->authentication_diagnostics = array_merge(
			$this->authentication_diagnostics,
			$this->diagnostics_from_claims( $claims, $raw_scopes, $groups )
		);
		$group_role = '';
		$mapped_roles = array();
		foreach ( $groups as $group ) {
			$role = (string) ( $settings['group_roles'][ $group ] ?? '' );
			$mapped_roles[] = $role;
			if ( $this->role_level( $role ) > $this->role_level( $group_role ) ) { $group_role = $role; }
		}
		$profiles = $settings['profiles'] ?? array();
		$custom_groups = array_intersect( $mapped_roles, array_keys( $profiles ) );
		if ( '' === $group_role && empty( $custom_groups ) ) {
			return $this->error( 'role_mapping_missing', 'The authenticated principal has no Composer role mapping.', 403 );
		}
		$client_id = (string) $claims['client_id'];
		$client = null;
		foreach ( $settings['clients'] as $candidate ) {
			if ( hash_equals( (string) $candidate['client_id'], $client_id ) ) { $client = $candidate; break; }
		}
		if ( null === $client && 'deny' === $settings['unknown_client_policy'] ) {
			return $this->error( 'oauth_client_not_allowed', 'This OAuth client is not allowed to use Agent Composer.', 403 );
		}
		$scope_mode = $client['scope_mode'] ?? 'token';
		if ( 'invalid' === $scope_mode ) {
			return $this->error( 'oauth_client_scope_policy_invalid', 'This OAuth client has an invalid Composer scope policy. Ask a site administrator to review MCP Access.', 503 );
		}
		if ( 'deny' === $scope_mode ) {
			return $this->error( 'oauth_client_scope_policy_denied', 'Composer access is disabled for this OAuth client.', 403 );
		}
		$reader_ceiling = null === $client && 'reader' === $settings['unknown_client_policy'];
		$client_role = $client['role_ceiling'] ?? ( $reader_ceiling ? 'reader' : $group_role );
		$role = $this->ceiling_role( $group_role, $client_role );
		$token_scopes = $this->canonical_scopes( $raw_scopes, $relay_audience ?? (string) $settings['oauth_resource_uri'] );
		$scopes = 'allowlist' === $scope_mode ? array_values( array_intersect( $token_scopes, $client['scopes'] ) ) : $token_scopes;
		if ( $reader_ceiling ) {
			$scopes = array_values( array_intersect( $scopes, array( 'composer.read' ) ) );
		}
		$grants = null;
		if ( $custom_groups || isset( $profiles[ $client_role ] ) ) {
			$group_grants = array();
			foreach ( $mapped_roles as $mapped ) {
				$group_grants = array_merge( $group_grants, McpSecuritySettings::role_permissions( $mapped, $profiles ) );
			}
			$client_grants = null !== $client || $reader_ceiling ? McpSecuritySettings::role_permissions( $client_role, $profiles ) : $group_grants;
			$grants = array_values( array_filter(
				array_unique( array_intersect( $group_grants, $client_grants ) ),
				static fn( string $permission ): bool => in_array( 'composer.' . McpSecuritySettings::PERMISSIONS[ $permission ], $scopes, true )
			) );
			$role = 'reader';
		}
		$issuer = (string) $claims['iss'];
		$subject = (string) $claims['sub'];
		$actor = new ActorContext(
			'cognito:' . hash( 'sha256', $issuer . "\0" . $subject ),
			$issuer,
			$subject,
			sanitize_email( (string) ( $claims['email'] ?? '' ) ),
			$groups,
			$client_id,
			$scopes,
			$role,
			$mode,
			'cognito',
			$grants
		);
		if ( null !== $grants || $reader_ceiling ) { return $actor; }
		$effective_role = apply_filters( 'smartcloud_agent_composer_mcp_effective_role', $role, $actor );
		if ( is_string( $effective_role ) && array_key_exists( $effective_role, self::ROLE_LEVEL ) &&
			$this->role_level( $effective_role ) < $this->role_level( $role ) ) {
			$actor = new ActorContext(
				$actor->principal_id(), $issuer, $subject, $actor->email(), $groups, $client_id,
				$scopes, $effective_role, $mode, 'cognito'
			);
		}
		$actor = $this->narrow_actor( $actor, apply_filters( 'smartcloud_agent_composer_mcp_actor_context', $actor, $request, $claims ) );
		return $this->narrow_actor( $actor, apply_filters( 'smartcloud_agent_composer_actor_context', $actor, $claims, $settings ) );
	}

	private function narrow_actor( ActorContext $actor, mixed $override ): ActorContext {
		if ( $override === $actor || ! $override instanceof ActorContext ) { return $actor; }
		$scopes = array_values( array_intersect( $actor->scopes(), array_filter( $override->scopes(), 'is_string' ) ) );
		$grants = $actor->operation_grants();
		if ( null !== $grants ) {
			$grants = array_values( array_filter(
				array_intersect( $grants, $override->operation_grants() ?? $grants ),
				static fn( string $operation ): bool => isset( McpSecuritySettings::PERMISSIONS[ $operation ] )
					&& in_array( 'composer.' . McpSecuritySettings::PERMISSIONS[ $operation ], $scopes, true )
			) );
		}
		return new ActorContext(
			$actor->principal_id(), $actor->issuer(), $actor->subject(), $actor->email(), $actor->groups(), $actor->client_id(),
			$scopes, $this->ceiling_role( $actor->role(), $override->role() ), $actor->mode(), $actor->source(), $grants
		);
	}

	public function authorize_ability( string $ability_name ): bool|\WP_Error {
		if ( null === $this->actor ) {
			$authenticated = $this->transport_permission( null );
			if ( is_wp_error( $authenticated ) ) { return $authenticated; }
		}
		$capability = $this->capability_for_name( $ability_name );
		if ( 'unregistered' === $capability ) {
			return $this->error( 'tool_not_authorized', 'This provider ability has no configured Composer operation.', 403 );
		}
		if ( 'forbidden' === $capability ) {
			$error = $this->error( 'direct_publish_forbidden', 'Agent Composer never exposes direct publish or destructive production mutation to an agent.', 403 );
			do_action( 'smartcloud_agent_composer_mcp_access_denied', $error, $this->actor );
			return $error;
		}
		$allowed = null !== $this->actor?->operation_grants()
			? $this->actor->allows_operation( $this->operation_for_ability( $ability_name, $capability ) )
			: $this->actor_allows( $this->actor, $capability );
		if ( ( self::is_relay_configuration_ability( $ability_name ) && ! $this->relay_authorized ) || ! $allowed ) {
			$error = $this->error( 'tool_not_authorized', 'The current Composer actor is not authorized for this ability.', 403 );
			do_action( 'smartcloud_agent_composer_mcp_access_denied', $error, $this->actor );
			return $error;
		}
		return true;
	}

	public function filter_tools( array $tools, object $server ): array {
		if ( ! $this->is_composer_server( $server ) ) { return $tools; }
		if ( null === $this->actor ) {
			$result = $this->transport_permission( null );
			if ( is_wp_error( $result ) ) { return array(); }
		}
		$visible = array_values(
			array_filter(
				$tools,
				function ( mixed $tool ): bool {
					$name = $this->component_name( $tool );
					if ( '' === $name || true !== $this->authorize_ability( $name ) ) { return false; }
					$normalized = strtolower( str_replace( array( '/', '_' ), '-', $name ) );
					return 'smartcloud-agent-composer-upload-media-asset' !== $normalized
						|| ! empty( $this->config->get_remote_media_ingest_policy()['publisher_upload_enabled'] );
				}
			)
		);
		$filtered = apply_filters( 'smartcloud_agent_composer_mcp_visible_tools', $visible, $this->actor );
		$selected = is_array( $filtered ) ? array_fill_keys( array_map( fn( mixed $tool ): string => $this->component_name( $tool ), $filtered ), true ) : null;
		$result = null === $selected ? $visible : array_values( array_filter(
			$visible,
			fn( mixed $tool ): bool => isset( $selected[ $this->component_name( $tool ) ] )
		) );
		if ( ! $this->tool_list_audited ) {
			$this->tool_list_audited = true;
			$this->record_audit_event(
				'mcp-tool-list-served',
				'success',
				array(
					'tool_count' => count( $result ),
					'tool_names' => array_values( array_filter( array_map( fn( mixed $tool ): string => $this->component_name( $tool ), $result ) ) ),
				)
			);
		}
		return $result;
	}

	public function filter_tool_call( mixed $args, string $tool_name, object $tool, object $server ): mixed {
		unset( $tool );
		if ( ! $this->is_composer_server( $server ) ) { return $args; }
		$allowed = $this->authorize_ability( $tool_name );
		$authorized = true === $allowed;
		$authorized = apply_filters( 'smartcloud_agent_composer_mcp_authorize_tool', $authorized, $tool_name, $args, $this->actor );
		if ( ! $authorized && true === $allowed ) {
			$allowed = $this->error( 'tool_not_authorized', 'The current Composer actor is not authorized for this ability.', 403 );
		}
		return is_wp_error( $allowed ) ? $allowed : $args;
	}

	public function filter_tool_result( mixed $result, array $args, string $tool_name, object $tool, object $server ): mixed {
		unset( $args, $tool );
		if ( ! $this->is_composer_server( $server ) ) { return $result; }
		$failed = is_wp_error( $result ) || ( is_array( $result ) && false === ( $result['success'] ?? true ) );
		$context = array(
			'tool_name'  => substr( sanitize_text_field( $tool_name ), 0, 256 ),
			'capability' => $this->capability_for_name( $tool_name ),
		);
		if ( is_wp_error( $result ) ) {
			$context['error_code'] = $result->get_error_code();
		}
		$this->record_audit_event( 'mcp-tool-call-completed', $failed ? 'error' : 'success', $context );
		return $result;
	}

	public function status(): array {
		return array_merge(
			array( 'mode' => $this->mode(), 'actor' => $this->actor?->public_summary() ),
			$this->settings->public_status()
		);
	}

	public function current_actor(): ?ActorContext { return $this->actor; }

	private static function is_relay_configuration_ability( string $name ): bool {
		return str_starts_with( strtolower( str_replace( array( '/', '_' ), '-', $name ) ), 'smartcloud-agent-composer-config-' );
	}

	private function operation_for_ability( string $name, string $capability ): string {
		$name = strtolower( str_replace( array( '/', '_' ), '-', $name ) );
		if ( self::is_relay_configuration_ability( $name ) ) {
			return preg_match( '/-config-(?:list|inspect(?:-entity)?|diff|validate)$/D', $name ) ? 'composer.config.read' : 'composer.config.write';
		}
		$permission = array(
			'smartcloud-commerce-get-entitlement-configuration' => 'commerce.read',
			'smartcloud-commerce-list-stripe-catalog' => 'commerce.read',
			'smartcloud-commerce-get-subscription-families' => 'commerce.read',
			'smartcloud-static-publisher-verify-publication' => 'static-publisher.read',
			'smartcloud-static-publisher-read-pro-configuration' => 'static-publisher.read',
			'smartcloud-static-publisher-get-config' => 'static-publisher.read',
			'smartcloud-static-publisher-update-config' => 'static-publisher.write',
			'smartcloud-static-publisher-save-pro-configuration' => 'static-publisher.write',
			'smartcloud-static-publisher-list-targets' => 'static-publisher.read',
			'smartcloud-static-publisher-list-content-sync-rules' => 'static-publisher.read',
			'smartcloud-static-publisher-get-job-status' => 'static-publisher.read',
			'smartcloud-static-publisher-schedule-job' => 'static-publisher.publish',
		)[ $name ] ?? apply_filters( 'smartcloud_agent_composer_mcp_operation_permission', '', $name );
		if ( '' !== $permission ) {
			return is_string( $permission ) && isset( McpSecuritySettings::PERMISSIONS[ $permission ] ) ? $permission : '';
		}
		return $this->content_permission( $capability );
	}

	private function content_permission( string $capability ): string {
		return array( 'read' => 'content.read', 'draft' => 'content.draft', 'propose' => 'content.propose',
			'request_publish' => 'content.publish', 'publish_media' => 'content.publish' )[ $capability ] ?? '';
	}

	public function capability_for_name( string $name ): string {
		$name = strtolower( str_replace( '_', '-', $name ) );
		if ( in_array( str_replace( '/', '-', $name ), array( 'smartcloud-commerce-get-entitlement-configuration',
			'smartcloud-commerce-list-stripe-catalog', 'smartcloud-commerce-get-subscription-families' ), true ) ) {
			return 'site_build';
		}
		if ( self::is_relay_configuration_ability( $name ) ) {
			return 'site_build';
		}
		$is_composer = str_starts_with( str_replace( '/', '-', $name ), 'smartcloud-agent-composer-' );
		if ( ! $is_composer ) {
			$external = apply_filters( 'smartcloud_agent_composer_mcp_external_ability_capability', null, $name );
			if ( in_array( $external, array( 'read', 'draft', 'propose', 'request_publish', 'publish_media', 'site_build' ), true ) ) {
				return $external;
			}
		}
		if ( in_array( str_replace( '/', '-', $name ), array( 'smartcloud-static-publisher-list-targets', 'smartcloud-static-publisher-list-content-sync-rules', 'smartcloud-static-publisher-get-job-status' ), true ) ) { return 'read'; }
		if ( ! $is_composer ) {
			$operation = $this->operation_for_ability( $name, 'unregistered' );
			if ( '' !== $operation ) {
				if ( 'smartcloud-static-publisher-schedule-job' === str_replace( '/', '-', $name ) ) { return 'draft'; }
				return 'site_build';
			}
			return $this->has_registered_read_annotation( $name ) ? 'read' : 'unregistered';
		}
		if ( str_contains( $name, 'upload-media-asset' ) ) { return 'publish_media'; }
		if ( str_contains( $name, 'request-publish' ) || str_contains( $name, 'publishable-draft' ) || str_contains( $name, 'publish-approval' ) || str_contains( $name, 'proposal-approval' ) ) { return 'request_publish'; }
		if ( preg_match( '/(?:^|[-\/])(publish|delete|trash|unpublish)(?:$|[-\/])/', $name ) ) { return 'forbidden'; }
		$slug = str_replace( Abilities::PREFIX, '', str_replace( 'smartcloud-agent-composer-', '', $name ) );
		if ( in_array( $slug, self::read_slugs(), true ) || str_contains( $slug, 'preview' ) || str_starts_with( $slug, 'get-' ) || str_starts_with( $slug, 'list-' ) || str_starts_with( $slug, 'inspect-' ) || str_starts_with( $slug, 'search-' ) || str_starts_with( $slug, 'validate-' ) ) {
			return 'read';
		}
		if ( str_contains( $slug, 'proposal' ) || str_contains( $slug, 'propose' ) || str_contains( $slug, 'migration' ) ) { return 'propose'; }
		return 'draft';
	}

	private function has_registered_read_annotation( string $name ): bool {
		if ( ! class_exists( '\WP_Abilities_Registry' ) ) { return false; }
		$normalized = str_replace( '/', '-', $name );
		$matches = array_filter(
			\WP_Abilities_Registry::get_instance()?->get_all_registered() ?? array(),
			static fn( string $registered ): bool => str_replace( '/', '-', $registered ) === $normalized,
			ARRAY_FILTER_USE_KEY
		);
		if ( 1 !== count( $matches ) ) { return false; }
		$ability = reset( $matches );
		$meta = is_object( $ability ) && method_exists( $ability, 'get_meta' ) ? $ability->get_meta() : array();
		$annotations = $meta['annotations'] ?? array();
		return true === ( $annotations['readonly'] ?? false ) && false === ( $annotations['destructive'] ?? null );
	}

	private function actor_allows( ?ActorContext $actor, string $capability ): bool {
		if ( ! $actor ) { return false; }
		if ( null !== $actor->operation_grants() ) {
			return true === $actor->allows_operation( $this->content_permission( $capability ) );
		}
		if ( self::MODE_OPEN === $actor->mode() && in_array( $capability, array( 'request_publish', 'publish_media' ), true ) ) { return false; }
		if ( 'site_build' === $capability ) {
			return self::MODE_OPEN !== $actor->mode() && 'site-builder' === $actor->role()
				&& in_array( self::CAPABILITY_SCOPE['site_build'], $actor->scopes(), true );
		}
		$minimum = array( 'read' => 1, 'draft' => 2, 'propose' => 2, 'request_publish' => 3, 'publish_media' => 3, 'site_build' => 4 )[ $capability ] ?? 99;
		if ( $this->role_level( $actor->role() ) < $minimum ) { return false; }
		$settings = $this->settings->get();
		if ( true === $settings['enforce_scopes'] ) {
			$scope = self::CAPABILITY_SCOPE[ $capability ] ?? '';
			if ( '' === $scope || ! in_array( $scope, $actor->scopes(), true ) ) { return false; }
		}
		return true;
	}

	private function set_actor( ActorContext $actor ): void {
		$this->actor = $actor;
		ActorIdentity::set( $actor );
		if ( ! $this->capability_filter_registered && in_array( $actor->source(), array( 'cognito', 'open' ), true ) ) {
			add_filter( 'user_has_cap', array( $this, 'grant_request_capabilities' ), 20, 4 );
			add_filter( 'smartcloud_agent_composer_can_propose_content', array( $this, 'filter_proposal_source_access' ), 20, 2 );
			$this->capability_filter_registered = true;
		}
		do_action( 'smartcloud_agent_composer_actor_resolved', $actor );
		do_action( 'smartcloud_agent_composer_mcp_actor_resolved', $actor );
	}

	public function grant_request_capabilities( array $allcaps, array $caps, array $args, \WP_User $user ): array {
		unset( $caps, $args );
		if ( ! $this->actor || ! in_array( $this->actor->source(), array( 'cognito', 'open' ), true ) ) { return $allcaps; }
		$granted = array(
			'read', 'edit_posts', 'edit_pages', 'create_posts', 'create_pages',
			Activation::CAP_USE, Activation::CAP_EXECUTE_DRAFTS, Activation::CAP_INGEST_MEDIA,
			Activation::CAP_ASSIGN_TERMS, Activation::CAP_CREATE_TERMS, Activation::CAP_PROPOSE_UPDATES,
			Activation::CAP_RUN_MIGRATIONS,
		);
		if ( ! $this->actor_allows( $this->actor, 'draft' )
			&& ! $this->actor_allows( $this->actor, 'propose' ) ) {
			$granted = array( 'read', Activation::CAP_USE );
		}
		if ( 'cognito' === $this->actor->source() && $this->actor_allows( $this->actor, 'publish_media' ) ) {
			$granted[] = Activation::CAP_PUBLISH_MEDIA;
		}
		foreach ( $granted as $capability ) { $allcaps[ $capability ] = true; }
		if ( 'cognito' === $this->actor->source()
			&& (int) ( $user->ID ?? -1 ) === get_current_user_id()
			&& ( $this->actor_allows( $this->actor, 'draft' ) || $this->actor_allows( $this->actor, 'propose' ) )
		) {
			foreach ( $this->mapped_content_capabilities() as $capability ) { $allcaps[ $capability ] = true; }
		}
		foreach ( array( 'publish_posts', 'publish_pages', 'delete_posts', 'delete_pages', Activation::CAP_MERGE_PROPOSALS ) as $denied ) { $allcaps[ $denied ] = false; }
		return $allcaps;
	}

	/** A proposal is a separate draft and uses the actor's Composer authorization. */
	public function filter_proposal_source_access( bool $allowed, \WP_Post $post ): bool {
		if ( ! $allowed || ! $this->actor || 'cognito' !== $this->actor->source() ) { return $allowed; }
		if ( 'publish' !== $post->post_status || ! $this->actor_allows( $this->actor, 'propose' ) ) { return false; }
		if ( ! $this->settings->get()['restrict_cross_author_proposals'] ) { return true; }
		if ( '1' === (string) get_post_meta( $post->ID, \SmartCloud\AgentComposer\Execution\Draft_Service::OWNED_META, true )
			&& ActorIdentity::is_current(
				(string) get_post_meta( $post->ID, \SmartCloud\AgentComposer\Execution\Draft_Service::ASSIGNED_PRINCIPAL_META, true ),
				(int) get_post_meta( $post->ID, \SmartCloud\AgentComposer\Execution\Draft_Service::ASSIGNED_AGENT_META, true )
			)
		) { return true; }
		$capabilities = $this->mapped_content_capabilities();
		$required = map_meta_cap( 'edit_post', get_current_user_id(), $post->ID );
		return ! empty( $required ) && empty( array_diff( $required, $capabilities ) );
	}

	/** Keep native content checks consistent with the selected identity provider's CMS role mapping. */
	private function mapped_content_capabilities(): array {
		$mapping = apply_filters( 'smartcloud_agent_composer_wordpress_roles', null, $this->actor->issuer(), $this->actor->groups() );
		if ( ! is_array( $mapping ) || 1 !== ( $mapping['schema_version'] ?? null )
			|| get_current_blog_id() !== ( $mapping['blog_id'] ?? null )
			|| $this->actor->issuer() !== ( $mapping['issuer'] ?? null ) || ! is_array( $mapping['roles'] ?? null )
		) { return array(); }
		$capabilities = array();
		foreach ( $mapping['roles'] as $role_name ) {
			$role = is_string( $role_name ) ? get_role( $role_name ) : null;
			if ( $role instanceof \WP_Role ) { $capabilities = array_merge( $capabilities, $role->capabilities ); }
		}
		$granted = array();
		$reserved = array( 'edit_users', 'create_users', 'edit_plugins', 'edit_themes', 'edit_files', 'edit_theme_options', 'edit_dashboard', 'edit_css', 'edit_site_options', 'create_sites' );
		foreach ( $this->config->get_allowed_post_types() as $post_type ) {
			$object = get_post_type_object( $post_type );
			if ( ! $object instanceof \WP_Post_Type || ! $object->public || ! $object->show_in_rest ) { continue; }
			foreach ( array( 'edit_posts', 'create_posts', 'edit_others_posts', 'edit_published_posts', 'edit_private_posts' ) as $name ) {
				$capability = $object->cap->$name ?? '';
				// Never import administrator, publication, deletion or arbitrary custom privileges.
				if ( is_string( $capability ) && preg_match( '/^(?:edit|create)_[a-z0-9_]+$/D', $capability )
					&& ! in_array( $capability, $reserved, true ) && ! empty( $capabilities[ $capability ] )
				) {
					$granted[] = $capability;
				}
			}
		}
		return array_values( array_unique( $granted ) );
	}

	private function authorization_header( mixed $request ): string {
		if ( $request instanceof \WP_REST_Request ) { return trim( (string) $request->get_header( 'authorization' ) ); }
		// phpcs:disable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The bearer value is unslashed and sanitized immediately below, then cryptographically validated.
		$header = wp_unslash( (string) ( $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '' ) );
		// phpcs:enable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		return trim( sanitize_text_field( $header ) );
	}

	/**
	 * Keep the authentication boundary diagnosable without ever persisting the
	 * bearer value, authorization code, token claims, or user identifier.
	 */
	private function audit_transport_denial( \WP_Error $error, array $context ): void {
		if ( null === $this->audit || $this->transport_denial_audited ) {
			return;
		}
		$this->transport_denial_audited = true;
		$data = $error->get_error_data();
		try {
			$this->audit->record(
				'mcp-access-denied',
				'denied',
				array_merge(
					array(
						'error_code'     => $error->get_error_code(),
						'http_status'    => is_array( $data ) ? (int) ( $data['status'] ?? 0 ) : 0,
						'mode'           => (string) ( $context['mode'] ?? '' ),
						'bearer_present' => true === ( $context['bearer_present'] ?? false ),
					),
					$this->authentication_diagnostics
				)
			);
		} catch ( \Throwable ) {
			// Authentication must fail closed even if the diagnostic audit sink is unavailable.
		}
	}

	/**
	 * Record the accepted MCP request shape without request arguments or bearer
	 * material. Tool completion is audited separately after execution.
	 */
	private function audit_transport_success( mixed $request ): void {
		if ( null === $this->audit || $this->transport_success_audited ) {
			return;
		}
		$this->transport_success_audited = true;
		$context = array(
			'mode'           => $this->mode(),
			'bearer_present' => '' !== $this->authorization_header( $request ),
			'http_method'    => $request instanceof \WP_REST_Request ? $request->get_method() : '',
		);
		if ( $request instanceof \WP_REST_Request ) {
			$context = array_merge( $context, $this->request_shape( $request->get_json_params() ) );
		}
		$this->record_audit_event( 'mcp-access-granted', 'success', $context );
	}

	private function request_shape( mixed $payload ): array {
		$messages = is_array( $payload ) && array_is_list( $payload ) ? $payload : array( $payload );
		$methods = array();
		$tools = array();
		foreach ( array_slice( $messages, 0, 32 ) as $message ) {
			if ( ! is_array( $message ) ) { continue; }
			$method = substr( sanitize_text_field( (string) ( $message['method'] ?? '' ) ), 0, 128 );
			if ( '' !== $method ) { $methods[] = $method; }
			$params = is_array( $message['params'] ?? null ) ? $message['params'] : array();
			if ( 'tools/call' === $method && is_string( $params['name'] ?? null ) ) {
				$tools[] = substr( sanitize_text_field( $params['name'] ), 0, 256 );
			}
		}
		return array(
			'rpc_methods' => array_values( array_unique( $methods ) ),
			'tool_names'  => array_values( array_unique( $tools ) ),
			'batch_size'  => count( $messages ),
		);
	}

	private function record_audit_event( string $event_type, string $outcome, array $context ): void {
		if ( null === $this->audit ) { return; }
		try {
			$this->audit->record( $event_type, $outcome, $context );
		} catch ( \Throwable ) {
			// MCP processing must not become unavailable if the diagnostic audit sink fails.
		}
	}

	private function component_name( mixed $tool ): string {
		if ( is_object( $tool ) && method_exists( $tool, 'toArray' ) ) {
			$value = $tool->toArray();
			return is_array( $value ) ? (string) ( $value['name'] ?? '' ) : '';
		}
		if ( is_object( $tool ) && method_exists( $tool, 'getName' ) ) { return (string) $tool->getName(); }
		return is_array( $tool ) ? (string) ( $tool['name'] ?? '' ) : '';
	}

	private function is_composer_server( object $server ): bool {
		foreach ( array( 'get_server_id', 'get_id', 'get_name' ) as $method ) {
			if ( method_exists( $server, $method ) && ComposerMcpServer::SERVER_ID === (string) $server->{$method}() ) { return true; }
		}
		return false;
	}

	private function ceiling_role( string $group_role, string $client_role ): string {
		return $this->role_level( $group_role ) <= $this->role_level( $client_role ) ? $group_role : $client_role;
	}

	private function role_level( string $role ): int { return self::ROLE_LEVEL[ $role ] ?? 0; }
	private function groups_from_claims( array $claims, array $scopes ): array {
		$groups = array_values(
			array_filter(
				array_map( static fn( mixed $group ): string => trim( (string) $group ), (array) ( $claims['cognito:groups'] ?? array() ) ),
				static fn( string $group ): bool => '' !== $group && strlen( $group ) <= 128
			)
		);
		foreach ( $scopes as $scope ) {
			$scope = trim( (string) $scope );
			if ( ! str_starts_with( $scope, 'sc.group.' ) ) { continue; }
			$group = substr( $scope, strlen( 'sc.group.' ) );
			if ( '' !== $group && strlen( $group ) <= 128 ) { $groups[] = $group; }
		}
		return array_values( array_unique( $groups ) );
	}
	private function bearer_diagnostics( string $bearer ): array {
		return array(
			'bearer_sha256' => hash( 'sha256', $bearer ),
			'bearer_length' => strlen( $bearer ),
		);
	}
	/**
	 * Record only non-secret authorization-shape data. Never persist claim
	 * values such as subject, email, timestamps, bearer tokens, or codes.
	 */
	private function diagnostics_from_claims( array $claims, array $scopes, array $groups ): array {
		$claim_names = array_values(
			array_filter(
				array_map( 'strval', array_keys( $claims ) ),
				static fn( string $name ): bool => preg_match( '/^[A-Za-z0-9:_-]{1,128}$/', $name ) === 1
			)
		);
		sort( $claim_names, SORT_STRING );

		$scope_groups = array();
		foreach ( $scopes as $scope ) {
			$scope = trim( (string) $scope );
			if ( ! str_starts_with( $scope, 'sc.group.' ) ) { continue; }
			$group = substr( $scope, strlen( 'sc.group.' ) );
			if ( '' !== $group && strlen( $group ) <= 128 ) { $scope_groups[] = $group; }
		}

		return array(
			'claim_names'               => $claim_names,
			'cognito_groups_claim_type' => get_debug_type( $claims['cognito:groups'] ?? null ),
			'resolved_groups'           => array_values( array_unique( array_map( 'strval', $groups ) ) ),
			'scope_groups'              => array_values( array_unique( $scope_groups ) ),
			'granted_scopes'            => array_values(
				array_slice(
					array_filter(
						array_map( static fn( mixed $scope ): string => trim( (string) $scope ), $scopes ),
						static fn( string $scope ): bool => '' !== $scope && strlen( $scope ) <= 256
					),
					0,
					64
				)
			),
			'issuer'                    => substr( (string) ( $claims['iss'] ?? '' ), 0, 512 ),
			'client_id'                 => substr( (string) ( $claims['client_id'] ?? '' ), 0, 256 ),
			'credential_use'            => substr( (string) ( $claims['token_use'] ?? '' ), 0, 32 ),
			'issued_at'                 => (int) ( $claims['iat'] ?? 0 ),
			'expires_at'                => (int) ( $claims['exp'] ?? 0 ),
			'principal_subject_sha256'  => hash( 'sha256', (string) ( $claims['sub'] ?? '' ) ),
		);
	}
	private function canonical_scopes( array $scopes, string $resource_uri = '' ): array {
		$result = array();
		foreach ( $scopes as $scope ) {
			$canonical = McpSecuritySettings::canonical_scope( trim( $scope ), $resource_uri, '' === $resource_uri );
			if ( null !== $canonical ) { $result[] = $canonical; }
		}
		return array_values( array_unique( $result ) );
	}
	private function error( string $code, string $message, int $status ): \WP_Error { return new \WP_Error( 'smartcloud_composer_' . $code, $message, array( 'status' => $status ) ); }
	private static function read_slugs(): array {
		return array( 'get-page-blueprint', 'get-contract', 'get-document', 'get-design-context', 'get-runtime-capabilities', 'list-supported-content-languages', 'list-approved-patterns', 'read-reference-page', 'search-media', 'materialize-media-image', 'materialize-query-loop', 'get-content-field-contract', 'search-relation-targets', 'inspect-content-fields', 'get-taxonomy-contract', 'search-taxonomy-terms', 'inspect-taxonomy-terms', 'inspect-published-taxonomy-terms', 'list-content-drafts', 'inspect-content-item', 'inspect-draft-for-adoption', 'validate-content-draft', 'validate-page-draft', 'get-draft', 'get-preview', 'get-rendered-preview', 'get-rendered-preview-asset', 'preview-blueprint-migration', 'plan-blueprint-migration', 'validate-proposal' );
	}
}
