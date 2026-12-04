<?php

namespace SmartCloud\AgentComposer\Security;

final class McpSecuritySettings {
	public const OPTION = 'smartcloud_composer_mcp_security';
	public const ROLES  = array( 'reader', 'contributor', 'publisher', 'site-builder' );
	public const RESOURCE_SCOPE_NAMES = array( 'read', 'draft', 'propose', 'publish.request', 'site.build' );
	public const UNKNOWN_CLIENT_POLICIES = array( 'deny', 'reader', 'human-role' );
	// Operation grants reuse the deployed OAuth scopes as an independent boundary.
	public const PERMISSIONS = array(
		'content.read' => 'read', 'content.draft' => 'draft', 'content.propose' => 'propose', 'content.publish' => 'publish.request',
		'composer.config.read' => 'site.build', 'composer.config.write' => 'site.build',
		'flow.read' => 'read', 'flow.write' => 'site.build', 'flow.execution.read' => 'site.build',
		'ai-kit.knowledge.read' => 'site.build', 'ai-kit.knowledge.write' => 'site.build', 'ai-kit.knowledge.sync' => 'site.build',
		'ai-kit.knowledge.test' => 'site.build',
		'ai-kit.prompts.read' => 'site.build', 'ai-kit.prompts.write' => 'site.build',
		'ai-kit.presentation.read' => 'site.build',
		'static-publisher.read' => 'read', 'static-publisher.write' => 'site.build', 'static-publisher.publish' => 'site.build',
		'gatey.read' => 'site.build', 'gatey.write' => 'site.build',
		'commerce.read' => 'site.build',
		'consent.read' => 'site.build', 'content-relations.read' => 'site.build',
		'host.read' => 'site.build', 'host.restart' => 'site.build', 'plugins.install' => 'site.build', 'theme.install' => 'site.build',
		'theme.export' => 'site.build', 'theme.candidate' => 'site.build', 'theme.apply' => 'site.build',
	);

	public static function role_permissions( string $role, array $profiles = array() ): array {
		if ( isset( $profiles[ $role ] ) ) { return $profiles[ $role ]['permissions']; }
		if ( ! in_array( $role, self::ROLES, true ) ) { return array(); }
		$grants = array( 'content.read', 'flow.read', 'static-publisher.read' );
		if ( 'reader' !== $role ) { array_push( $grants, 'content.draft', 'content.propose' ); }
		if ( in_array( $role, array( 'publisher', 'site-builder' ), true ) ) { array_push( $grants, 'content.publish', 'static-publisher.publish' ); }
		if ( 'site-builder' === $role ) {
			$grants = array_merge( $grants, array_keys( array_filter( self::PERMISSIONS, static fn( string $scope, string $permission ): bool => 'site.build' === $scope && 'theme.apply' !== $permission, ARRAY_FILTER_USE_BOTH ) ) );
		}
		return array_values( array_unique( $grants ) );
	}

	public static function option_name(): string {
		return function_exists( 'apply_filters' ) ? apply_filters( 'smartcloud_wpsuite_backend_profile_option_name', self::OPTION ) : self::OPTION;
	}

	public static function backend_profile_enabled(): bool {
		$value = function_exists( 'apply_filters' ) ? apply_filters( 'smartcloud_wpsuite_backend_profile_context', null ) : null;
		return is_array( $value ) && true === ( $value['enabled'] ?? false );
	}

	public function get(): array {
		$stored = get_option( self::option_name(), array() );
		return $this->normalize( is_array( $stored ) ? $stored : array() );
	}

	public function save( array $value ): array {
		$normalized = $this->normalize( $value );
		update_option( self::option_name(), $normalized, false );
		do_action( 'smartcloud_agent_composer_mcp_security_updated', $normalized );
		return $normalized;
	}

	public function provider_configuration( ?array $settings = null ): array {
		$settings = null === $settings ? $this->get() : $this->normalize( $settings );
		$provided = apply_filters( 'smartcloud_agent_composer_cognito_config', null, $settings );
		$provided = apply_filters( 'smartcloud_agent_composer_cognito_configuration', $provided, $settings );
		if ( self::backend_profile_enabled() ) {
			// External providers may still expose a global DEV pool. Use only the selected profile's validated bootstrap.
			$identity = apply_filters( 'smartcloud_wpsuite_backend_profile_identity_config', null );
			$provided = is_array( $identity ) ? array( 'region' => $identity['awsRegion'] ?? '', 'user_pool_id' => $identity['userPoolId'] ?? '' ) : null;
		}
		if ( is_array( $provided ) ) {
			$region = $this->region( $provided['region'] ?? '' );
			$pool   = $this->pool_id( $provided['user_pool_id'] ?? '' );
			if ( '' !== $region && '' !== $pool ) {
				return $this->resolved_configuration( $region, $pool, 'provider' );
			}
		}
		return $this->resolved_configuration( '', '', 'none' );
	}

	public function identity_configuration( ?array $settings = null ): array {
		$settings = null === $settings ? $this->get() : $this->normalize( $settings );
		$provided = $this->provider_configuration( $settings );
		if ( ! $settings['identity_provider']['prefer_manual'] && 'provider' === $provided['source'] ) {
			return $provided;
		}
		$manual = $settings['identity_provider']['manual'];
		$source = '' !== $manual['region'] && '' !== $manual['user_pool_id'] ? 'manual' : 'none';
		return $this->resolved_configuration(
			$manual['region'],
			$manual['user_pool_id'],
			$source
		);
	}

	public function public_status(): array {
		$settings = $this->get();
		$identity = $this->identity_configuration();
		$provided = $this->provider_configuration( $settings );
		$resource_scopes = $this->resource_bound_scopes( $settings );
		$access_ready = 'none' !== $identity['source']
			&& ! empty( $settings['group_roles'] )
			&& ( 'deny' !== $settings['unknown_client_policy'] || ! empty( array_filter(
				$settings['clients'],
				static fn( array $client ): bool => in_array( $client['scope_mode'], array( 'token', 'allowlist' ), true )
			) ) )
			&& ( ! $settings['enforce_scopes'] || ! empty( $resource_scopes ) );
		return array(
			'identity_configured' => 'none' !== $identity['source'],
			'access_ready'        => $access_ready,
			'identity_source'     => $identity['source'],
			'region'              => $identity['region'],
			'user_pool_id'        => $identity['user_pool_id'],
			'issuer'              => $identity['issuer'],
			'jwks_url'            => $identity['jwks_url'],
			'provider_configured' => 'provider' === $provided['source'],
			'provider_region'     => $provided['region'],
			'provider_user_pool_id' => $provided['user_pool_id'],
			'group_role_count'    => count( $settings['group_roles'] ),
			'client_count'        => count( $settings['clients'] ),
			'enforce_scopes'      => $settings['enforce_scopes'],
			'oauth_resource_uri'  => $settings['oauth_resource_uri'],
			'audience_validation' => '' !== $settings['oauth_resource_uri'],
			'resource_bound_scopes' => $resource_scopes,
			'unknown_client_policy' => $settings['unknown_client_policy'],
			'approval_ttl_seconds'  => $settings['approval_ttl_seconds'],
		);
	}

	public function normalize( array $value ): array {
		$identity = is_array( $value['identity_provider'] ?? null ) ? $value['identity_provider'] : array();
		$manual   = is_array( $identity['manual'] ?? null ) ? $identity['manual'] : array();
		$resource = $this->resource_uri( $value['oauth_resource_uri'] ?? '' );
		$profiles = array();
		foreach ( (array) ( $value['profiles'] ?? array() ) as $id => $profile ) {
			if ( count( $profiles ) >= 32 ) { break; }
			if ( ! preg_match( '/^custom-[a-z0-9][a-z0-9-]{0,63}$/D', (string) $id ) || ! is_array( $profile ) ) { continue; }
			$label = $profile['label'] ?? null;
			if ( ! is_string( $label ) || '' === trim( $label ) ) { continue; }
			$profiles[ $id ] = array(
				'label' => substr( sanitize_text_field( $label ), 0, 120 ),
				'permissions' => array_values( array_intersect( array_keys( self::PERMISSIONS ), $this->string_list( $profile['permissions'] ?? array(), 32, 80 ) ) ),
			);
		}
		$roles = array_merge( self::ROLES, array_keys( $profiles ) );
		$groups   = array();
		foreach ( (array) ( $value['group_roles'] ?? array() ) as $group => $role ) {
			$group = trim( sanitize_text_field( (string) $group ) );
			$role  = sanitize_key( (string) $role );
			if ( '' !== $group && strlen( $group ) <= 128 && in_array( $role, $roles, true ) ) {
				$groups[ $group ] = $role;
			}
		}
		$clients = array();
		foreach ( (array) ( $value['clients'] ?? array() ) as $client ) {
			if ( ! is_array( $client ) ) { continue; }
			$client_id = trim( sanitize_text_field( (string) ( $client['client_id'] ?? '' ) ) );
			$role      = sanitize_key( (string) ( $client['role_ceiling'] ?? 'reader' ) );
			if ( '' === $client_id || strlen( $client_id ) > 256 || ! in_array( $role, $roles, true ) ) { continue; }
			$clients[] = array(
				'label'        => substr( sanitize_text_field( (string) ( $client['label'] ?? $client_id ) ), 0, 160 ),
				'client_id'    => $client_id,
				'role_ceiling' => $role,
			) + $this->client_scope_policy( $client, $resource );
		}
		return array(
			'identity_provider' => array(
				'provider' => 'amazon-cognito',
				'prefer_manual' => true === ( $identity['prefer_manual'] ?? false ),
				'manual'   => array(
					'region'       => $this->region( $manual['region'] ?? '' ),
					'user_pool_id' => $this->pool_id( $manual['user_pool_id'] ?? '' ),
				),
			),
			'group_roles'          => $groups,
			'profiles'             => $profiles,
			'clients'              => $clients,
			'oauth_resource_uri'   => $resource,
			'enforce_scopes'       => true === ( $value['enforce_scopes'] ?? false ),
			'restrict_cross_author_proposals' => true === ( $value['restrict_cross_author_proposals'] ?? false ),
			'unknown_client_policy'=> in_array( $value['unknown_client_policy'] ?? null, self::UNKNOWN_CLIENT_POLICIES, true ) ? $value['unknown_client_policy'] : 'deny',
			'approval_ttl_seconds' => min( 3600, max( 120, (int) ( $value['approval_ttl_seconds'] ?? 900 ) ) ),
		);
	}

	public static function canonical_scope( string $scope, string $resource, bool $allow_legacy_alias ): ?string {
		foreach ( self::RESOURCE_SCOPE_NAMES as $name ) {
			$canonical = 'composer.' . $name;
			if ( $scope === $canonical || ( '' !== $resource && $scope === $resource . '/' . $name )
				|| ( $allow_legacy_alias && $scope === 'composer/' . $name ) ) {
				return $canonical;
			}
		}
		return null;
	}

	private function client_scope_policy( array $client, string $resource ): array {
		$raw_scopes = array_key_exists( 'scopes', $client ) ? $client['scopes'] : array();
		$mode = array_key_exists( 'scope_mode', $client ) ? $client['scope_mode'] : ( array() === $raw_scopes ? 'token' : 'allowlist' );
		$invalid = array( 'scope_mode' => 'invalid', 'scopes' => array() );
		if ( ! is_array( $raw_scopes ) || ! array_is_list( $raw_scopes ) || count( $raw_scopes ) > 32 ) {
			return $invalid;
		}
		if ( in_array( $mode, array( 'token', 'deny' ), true ) && empty( $raw_scopes ) ) {
			return array( 'scope_mode' => $mode, 'scopes' => array() );
		}
		if ( 'allowlist' !== $mode || empty( $raw_scopes ) ) {
			return $invalid;
		}
		$scopes = array();
		foreach ( $raw_scopes as $scope ) {
			// Legacy settings accepted composer/name independently of token audience binding.
			$canonical = is_string( $scope ) ? self::canonical_scope( trim( $scope ), $resource, true ) : null;
			if ( null === $canonical ) { return $invalid; }
			$scopes[] = $canonical;
		}
		return array( 'scope_mode' => 'allowlist', 'scopes' => array_values( array_unique( $scopes ) ) );
	}

	public function resource_bound_scopes( ?array $settings = null ): array {
		$settings = null === $settings ? $this->get() : $this->normalize( $settings );
		$resource = (string) ( $settings['oauth_resource_uri'] ?? '' );
		if ( '' === $resource ) { return array(); }
		$scope_names = self::RESOURCE_SCOPE_NAMES;
		$custom_build = false;
		foreach ( $settings['group_roles'] as $role ) {
			foreach ( $settings['profiles'][ $role ]['permissions'] ?? array() as $grant ) {
				$custom_build = $custom_build || 'site.build' === self::PERMISSIONS[ $grant ];
			}
		}
		if ( ! $custom_build && ! in_array( 'site-builder', $settings['group_roles'], true ) ) {
			$scope_names = array_values( array_diff( $scope_names, array( 'site.build' ) ) );
		}
		return array_map( static fn( string $scope ): string => $resource . '/' . $scope, $scope_names );
	}

	private function region( mixed $value ): string {
		$value = strtolower( trim( (string) $value ) );
		return preg_match( '/^[a-z]{2}(?:-gov)?-[a-z]+-\d$/', $value ) ? $value : '';
	}

	private function pool_id( mixed $value ): string {
		$value = trim( (string) $value );
		return preg_match( '/^[a-z]{2}(?:-gov)?-[a-z]+-\d_[A-Za-z0-9]+$/', $value ) ? $value : '';
	}

	private function resource_uri( mixed $value ): string {
		$value = rtrim( trim( sanitize_text_field( (string) $value ) ), '/' );
		if ( '' === $value ) { return ''; }
		if ( strlen( $value ) > 220 || str_contains( $value, '|' ) ) { return ''; }
		$parts = wp_parse_url( $value );
		if (
			! is_array( $parts )
			|| 'https' !== strtolower( (string) ( $parts['scheme'] ?? '' ) )
			|| '' === (string) ( $parts['host'] ?? '' )
			|| isset( $parts['user'] )
			|| isset( $parts['pass'] )
			|| isset( $parts['query'] )
			|| isset( $parts['fragment'] )
		) {
			return '';
		}
		return $value;
	}

	private function resolved_configuration( string $region, string $pool, string $source ): array {
		$issuer = '';
		if ( '' !== $region && '' !== $pool ) {
			// phpcs:ignore PluginCheck.CodeAnalysis.Offloading.OffloadedContent -- Cognito is the configured identity-provider boundary, not a plugin asset CDN.
			$issuer = sprintf( 'https://cognito-idp.%s.amazonaws.com/%s', $region, $pool );
		}
		return array(
			'region'       => $region,
			'user_pool_id' => $pool,
			'issuer'       => $issuer,
			'jwks_url'     => '' !== $issuer ? $issuer . '/.well-known/jwks.json' : '',
			'source'       => $source,
		);
	}

	private function string_list( mixed $value, int $limit, int $length ): array {
		$result = array();
		foreach ( array_slice( (array) $value, 0, $limit ) as $item ) {
			$item = trim( sanitize_text_field( (string) $item ) );
			if ( '' !== $item && strlen( $item ) <= $length ) { $result[] = $item; }
		}
		return array_values( array_unique( $result ) );
	}
}
