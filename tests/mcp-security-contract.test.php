<?php

declare(strict_types=1);

namespace {
	$options = array();
	$filters = array();
	$actions = array();
	$registered_abilities = array();
	$post_metadata = array();
	class WP_Error {
		public function __construct( public string $code = '', public string $message = '', public mixed $data = null ) {}
		public function get_error_code(): string { return $this->code; }
		public function get_error_message(): string { return $this->message; }
	}
	class WP_User { public string $user_email = ''; }
	class WP_Post {
		public function __construct(public int $ID = 10, public string $post_status = 'publish') {}
	}
	class WP_REST_Request {
		public function __construct(private array $body) {}
		public function get_json_params(): array { return $this->body; }
	}
	class WP_REST_Response {
		public function __construct(public array $data, public int $status) {}
	}
	function wp_register_ability(string $name, array $args): void { global $registered_abilities; $registered_abilities[$name] = $args; }
	class WP_Abilities_Registry {
		public static function get_instance(): self { return new self(); }
		public function get_all_registered(): array {
			global $registered_abilities;
			return array_map(static fn(array $args) => new class($args) {
				public function __construct(private array $args) {}
				public function get_meta(): array { return $this->args['meta'] ?? array(); }
			}, $registered_abilities);
		}
	}
	function __(string $message, string $domain): string { return $message; }
	function get_option(string $key, mixed $default = false): mixed { global $options; return $options[$key] ?? $default; }
	function update_option(string $key, mixed $value, bool $autoload = false): bool { global $options; $options[$key] = $value; return true; }
	function sanitize_text_field(string $value): string { return trim(strip_tags($value)); }
	function wp_parse_url(string $url, int $component = -1): mixed { return parse_url($url, $component); }
	function wp_unslash(string $value): string { return stripslashes($value); }
	function sanitize_key(string $value): string { return strtolower((string) preg_replace('/[^a-z0-9_\-]/i', '', $value)); }
	function sanitize_email(string $value): string { return filter_var($value, FILTER_SANITIZE_EMAIL) ?: ''; }
	function get_current_user_id(): int { return 0; }
	function current_user_can(string $capability): bool { return false; }
	function get_post_meta(int $id, string $key, bool $single): mixed { global $post_metadata; return $post_metadata[$id][$key] ?? ''; }
	function map_meta_cap(string $capability, int $user_id, int $post_id): array { return array('edit_others_pages', 'edit_published_pages'); }
	function wp_get_current_user(): WP_User { return new WP_User(); }
	function is_wp_error(mixed $value): bool { return $value instanceof WP_Error; }
	function add_filter(string $name, callable $callback, int $priority = 10, int $accepted = 1): void { global $filters; $filters[$name][] = $callback; }
	function do_action(string $name, mixed ...$args): void { global $actions; $actions[$name][] = $args; }
	function apply_filters(string $name, mixed $value, mixed ...$args): mixed {
		global $filters;
		foreach ($filters[$name] ?? array() as $callback) $value = $callback($value, ...$args);
		return $value;
	}

	function security_assert(bool $condition, string $message): void {
		if (!$condition) { fwrite(STDERR, $message . PHP_EOL); exit(1); }
	}

	require_once dirname(__DIR__) . '/src/Domain/Configuration/EntityType.php';
	require_once dirname(__DIR__) . '/src/Integration/Abilities/ComposerAbilities.php';
	require_once dirname(__DIR__) . '/src/Integration/Abilities/SiteBuildConfigurationAbilities.php';
	require_once dirname(__DIR__) . '/src/Execution/Execution_Exception.php';
	require_once dirname(__DIR__) . '/src/Execution/Design_Context_Response.php';
	require_once dirname(__DIR__) . '/src/Execution/Config_Repository.php';
	require_once dirname(__DIR__) . '/src/Execution/Draft_Service.php';
	require_once dirname(__DIR__) . '/src/Execution/Abilities.php';
	require_once dirname(__DIR__) . '/src/Infrastructure/WordPress/Activation.php';
	require_once dirname(__DIR__) . '/src/Integration/Mcp/ComposerMcpServer.php';
	require_once dirname(__DIR__) . '/src/Security/ActorContext.php';
	require_once dirname(__DIR__) . '/src/Security/ActorIdentity.php';
	require_once dirname(__DIR__) . '/src/Security/ConfigurationReview.php';
	if ( ! defined( 'ABSPATH' ) ) {
		define( 'ABSPATH', dirname( __DIR__ ) . '/' );
	}
	require_once dirname(__DIR__) . '/src/Security/McpSecuritySettings.php';
	require_once dirname(__DIR__) . '/src/Security/CognitoJwtValidator.php';
	require_once dirname(__DIR__) . '/src/Security/McpAccessGuard.php';
	require_once dirname(__DIR__) . '/src/Infrastructure/Persistence/AuditTable.php';
	require_once dirname(__DIR__) . '/src/Infrastructure/WordPress/McpSecurityController.php';

	$settings = new \SmartCloud\AgentComposer\Security\McpSecuritySettings();
	$normalized = $settings->normalize(array(
		'identity_provider' => array('manual' => array('region' => 'eu-central-1', 'user_pool_id' => 'eu-central-1_Example1')),
		'group_roles' => array('editors' => 'contributor', 'admins' => 'publisher', '' => 'reader'),
		'clients' => array(array('label' => 'ChatGPT', 'client_id' => 'client-1', 'role_ceiling' => 'contributor', 'scopes' => array('composer.read', 'composer.draft'))),
		'oauth_resource_uri' => 'https://tunnel-service.example.test/v1/mcp/tunnel_example/',
		'approval_ttl_seconds' => 20,
	));
	security_assert(120 === $normalized['approval_ttl_seconds'], 'Approval TTL must be clamped to the safe minimum.');
	security_assert(2 === count($normalized['group_roles']), 'Only valid bounded group mappings may survive normalization.');
	security_assert(false === $normalized['identity_provider']['prefer_manual'], 'Automatic provider discovery must remain the default.');
	security_assert(false === $normalized['restrict_cross_author_proposals'], 'Existing settings must use Composer role-based proposal permissions by default.');
	security_assert('https://tunnel-service.example.test/v1/mcp/tunnel_example' === $normalized['oauth_resource_uri'], 'The external resource URI must be normalized without a trailing slash.');
	security_assert(
		array('https://tunnel-service.example.test/v1/mcp/tunnel_example/read', 'https://tunnel-service.example.test/v1/mcp/tunnel_example/draft', 'https://tunnel-service.example.test/v1/mcp/tunnel_example/propose', 'https://tunnel-service.example.test/v1/mcp/tunnel_example/publish.request') === $settings->resource_bound_scopes($normalized),
		'Resource-bound scopes must be derived from the exact external resource URI.'
	);
	add_filter('smartcloud_agent_composer_cognito_config', static fn(): array => array('region' => 'eu-central-1', 'user_pool_id' => 'eu-central-1_Provided1'));
	$status = $settings->public_status();
	security_assert(true === $status['provider_configured'], 'A valid provider configuration must be reported to the administrator.');
	security_assert(false === $status['access_ready'], 'Identity alone must not report protected access as ready without group and client policy.');
	security_assert('eu-central-1_Provided1' === $status['user_pool_id'], 'The effective resolved User Pool must be visible.');
	security_assert(str_ends_with($status['jwks_url'], '/.well-known/jwks.json'), 'The resolved JWKS URL must be visible.');

	$config = new \SmartCloud\AgentComposer\Execution\Config_Repository();
	$design_policy = new \ReflectionProperty($config, 'design_policy');
	$design_policy->setValue($config, array('security' => array('mcp' => array('requireAuthentication' => false))));
	$guard = new \SmartCloud\AgentComposer\Security\McpAccessGuard($settings, new \SmartCloud\AgentComposer\Security\CognitoJwtValidator(), $config);
	security_assert('OPEN' === $guard->mode(), 'A fresh installation must remain backward-compatible Open mode.');
	security_assert(true === $guard->authorize_ability('smartcloud-agent-composer/create-content-draft'), 'Open mode must permit non-publishing draft operations.');
	security_assert(is_wp_error($guard->authorize_ability('smartcloud-agent-composer/request-publish')), 'Open mode must deny publish requests.');
	security_assert(is_wp_error($guard->authorize_ability('smartcloud-agent-composer/upload-media-asset')), 'Open mode must deny public Media Library publication.');
	security_assert('forbidden' === $guard->capability_for_name('smartcloud-agent-composer/publish'), 'Direct publish tools must always classify as forbidden.');
	security_assert('publish_media' === $guard->capability_for_name('smartcloud-agent-composer/upload-media-asset'), 'Governed media publication must use its dedicated Publisher capability boundary.');
	security_assert('read' === $guard->capability_for_name('smartcloud-static-publisher/list-targets'), 'Publisher target discovery must use the read capability boundary.');
	security_assert('read' === $guard->capability_for_name('smartcloud-static-publisher/list-content-sync-rules'), 'Publisher rule discovery must use the read capability boundary.');
	security_assert('read' === $guard->capability_for_name('smartcloud-static-publisher/get-job-status'), 'Publisher job status must use the read capability boundary.');
	security_assert('read' === $guard->capability_for_name('smartcloud-static-publisher-get-job-status'), 'Publisher job status must use the same boundary under the MCP tool name.');
	security_assert('site_build' === $guard->capability_for_name('smartcloud-commerce/get-entitlement-configuration'), 'Commerce entitlement discovery uses the scoped site administration boundary.');
	security_assert(is_wp_error($guard->authorize_ability('smartcloud-commerce/get-entitlement-configuration')), 'Open mode cannot read the entitlement settings.');
	wp_register_ability('example-provider/get-projection', array('meta' => array('annotations' => array('readonly' => true, 'destructive' => false))));
	wp_register_ability('example-provider/get-state', array('meta' => array('annotations' => array('readonly' => false, 'destructive' => false))));
	foreach (array('example-provider/get-projection', 'example-provider_get-projection', 'example-provider-get-projection') as $alias) {
		security_assert(true === $guard->authorize_ability($alias), 'Registered read-only provider metadata must apply to the adapter aliases.');
	}
	foreach (array('example-provider/get-state', 'example-provider-list-unknown', 'example-provider_new-draft') as $alias) {
		security_assert(is_wp_error($guard->authorize_ability($alias)), 'Unknown and unscoped provider operations cannot inherit read or draft access.');
	}
	unset($registered_abilities['example-provider/get-projection'], $registered_abilities['example-provider/get-state']);
	$settings->save(array('group_roles' => array('test' => 'reader')));
	security_assert(is_wp_error($guard->transport_permission(null)), 'An incomplete explicit OAuth setup must remain closed.');

	$settings->save($normalized);
	$protected = new \SmartCloud\AgentComposer\Security\McpAccessGuard($settings, new \SmartCloud\AgentComposer\Security\CognitoJwtValidator(), $config);
	$protected->register_hooks();
	security_assert(isset($filters['mcp_adapter_tool_call_result']), 'Composer must register post-execution MCP auditing on the Adapter result hook.');
	security_assert('PROTECTED' === $protected->mode(), 'Identity configuration plus group mappings must activate Protected mode.');
	security_assert(is_wp_error($protected->transport_permission(null)), 'Protected mode must reject a request without a bearer token.');
	$denials = $actions['smartcloud_agent_composer_mcp_access_denied'] ?? array();
	$last_denial = end($denials);
	$denial = is_array($last_denial) ? ($last_denial[1] ?? array()) : array();
	security_assert(false === ($denial['bearer_present'] ?? null), 'Authentication diagnostics may report only whether a Bearer header exists.');
	security_assert(!array_key_exists('authorization', $denial) && !array_key_exists('token', $denial), 'Authentication diagnostics must never expose bearer material.');
	$relay_audience = 'https://mcp.example.test/workspace/site/mcp';
	$relay_claims = array('iss' => 'https://cognito-idp.eu-central-1.amazonaws.com/eu-central-1_Provided1', 'sub' => 'relay-user', 'client_id' => 'client-1', 'token_use' => 'access', 'aud' => $relay_audience, 'iat' => time() - 1, 'exp' => time() + 60, 'cognito:groups' => array('editors'), 'scope' => $relay_audience . '/read ' . $relay_audience . '/draft ' . $relay_audience . '/site.build ' . $normalized['oauth_resource_uri'] . '/propose');
	$relay_actor = $protected->authorize_relay_claims($relay_claims, $relay_audience);
	security_assert($relay_actor instanceof \SmartCloud\AgentComposer\Security\ActorContext && array('composer.read', 'composer.draft') === $relay_actor->scopes(), 'Relay scopes must bind to its own audience and obey the configured app client scope ceiling.');
	$resolve_direct = new ReflectionMethod($protected, 'actor_from_claims');
	$direct_claims = array_replace($relay_claims, array(
		'client_id' => 'unknown-client', 'cognito:groups' => array('admins'),
		'scope' => 'composer.read composer.publish.request',
	));
	foreach (array('deny', 'reader', 'human-role') as $policy) {
		$fixture = $settings->normalize(array_replace($normalized, array('unknown_client_policy' => $policy)));
		$settings->save($fixture);
		security_assert($fixture['unknown_client_policy'] === $policy, 'Unknown client policies must round-trip without privilege widening.');
		$actor = $resolve_direct->invoke($protected, $direct_claims, $fixture, 'PROTECTED', null);
		if ('deny' === $policy) {
			security_assert(is_wp_error($actor) && $actor->code === 'smartcloud_composer_oauth_client_not_allowed', 'An unknown direct client is denied by default.');
		} else {
			security_assert($actor->role() === ('reader' === $policy ? 'reader' : 'publisher'), 'The unknown client receives its configured direct-only role ceiling.');
			if ('reader' === $policy) {
				security_assert($actor->scopes() === array('composer.read'), 'A Reader client cannot retain publication authority from the access token.');
			}
		}
		security_assert(is_wp_error($protected->authorize_relay_claims(array_replace($relay_claims, array('client_id' => 'unknown-client')), $relay_audience)), 'Unknown clients stay denied on relay regardless of the direct policy.');
	}
	$reader_fixture = $settings->normalize(array_replace($normalized, array(
		'unknown_client_policy' => 'reader',
		'profiles' => array('custom-admin' => array('label' => 'Custom', 'permissions' => array('content.read', 'content.publish'))),
		'group_roles' => array('admins' => 'custom-admin'),
	)));
	$actor = $resolve_direct->invoke($protected, $direct_claims, $reader_fixture, 'PROTECTED', null);
	security_assert($actor->operation_grants() === array('content.read'), 'The Reader ceiling intersects with custom grants.');

	$scope_fixtures = array(
		array(array(), 'token', array('composer.read', 'composer.draft', 'composer.site.build')),
		array(array('scopes' => array()), 'token', array('composer.read', 'composer.draft', 'composer.site.build')),
		array(array('scope_mode' => 'token', 'scopes' => array()), 'token', array('composer.read', 'composer.draft', 'composer.site.build')),
		array(array('scope_mode' => 'deny', 'scopes' => array()), 'deny', 'smartcloud_composer_oauth_client_scope_policy_denied'),
		array(array('scope_mode' => 'allowlist', 'scopes' => array()), 'invalid', 'smartcloud_composer_oauth_client_scope_policy_invalid'),
		array(array('scopes' => array('composer.typo')), 'invalid', 'smartcloud_composer_oauth_client_scope_policy_invalid'),
		array(array('scopes' => array('composer.read', 'composer.typo')), 'invalid', 'smartcloud_composer_oauth_client_scope_policy_invalid'),
		array(array('scopes' => array(str_repeat('x', 221))), 'invalid', 'smartcloud_composer_oauth_client_scope_policy_invalid'),
		array(array('scopes' => 'composer.read'), 'invalid', 'smartcloud_composer_oauth_client_scope_policy_invalid'),
		array(array('scope_mode' => 'token', 'scopes' => array('composer.read')), 'invalid', 'smartcloud_composer_oauth_client_scope_policy_invalid'),
		array(array('scopes' => array($normalized['oauth_resource_uri'] . '/read', 'composer/draft')), 'allowlist', array('composer.read', 'composer.draft')),
	);
	foreach ($scope_fixtures as [$input, $mode, $expected]) {
		$fixture = $normalized;
		$fixture['clients'][0] = array('client_id' => 'client-1', 'role_ceiling' => 'contributor') + $input;
		$settings->save($fixture);
		security_assert($settings->get()['clients'][0]['scope_mode'] === $mode, 'Client scope mode must survive reload.');
		$actor = $protected->authorize_relay_claims($relay_claims, $relay_audience);
		security_assert(is_array($expected) ? $actor instanceof \SmartCloud\AgentComposer\Security\ActorContext && $actor->scopes() === $expected : is_wp_error($actor) && $actor->code === $expected, 'Malformed and disabled policies must never inherit token scopes.');
	}
	$settings->save($normalized);
	$rest = new \SmartCloud\AgentComposer\Infrastructure\WordPress\McpSecurityController($settings, $protected, new \SmartCloud\AgentComposer\Infrastructure\Persistence\AuditTable());
	$invalid_save = $normalized;
	$invalid_save['clients'][0]['scopes'] = array('composer.typo');
	$response = $rest->save(new WP_REST_Request($invalid_save));
	security_assert(400 === $response->status && 'smartcloud_composer_client_scope_policy_invalid' === $response->data['code'], 'Invalid admin scope policy must be rejected before persistence.');
	security_assert($settings->get() === $normalized, 'An invalid scope policy must leave the saved configuration intact.');
	$relay_only = array_replace($normalized, array('enforce_scopes' => true, 'oauth_resource_uri' => ''));
	$settings->save($relay_only);
	$response = $rest->get(new WP_REST_Request(array()));
	security_assert(200 === $response->status && $response->data['invariants']['relay_scope_without_direct_resource'] &&
		'' === $response->data['settings']['oauth_resource_uri'] && $response->data['settings']['enforce_scopes'], 'The editor reports relay-only scope enforcement without a direct OAuth resource.');
	$relay_actor = $protected->authorize_relay_claims($relay_claims + array('wpsuite_cimd_client_id' => 'https://agent.example/client.json'), $relay_audience);
	security_assert($relay_actor instanceof \SmartCloud\AgentComposer\Security\ActorContext && $relay_actor->scopes() === array('composer.read', 'composer.draft'), 'CIMD relay authorization uses the verified relay audience when direct OAuth is disabled.');
	$direct_denial = $protected->authenticate(null);
	security_assert(is_wp_error($direct_denial) && 'smartcloud_composer_direct_oauth_resource_required' === $direct_denial->get_error_code(), 'Direct authentication fails closed without a resource when scopes are enforced.');
	$designer = $normalized;
	$designer['profiles'] = array(
		'custom-design' => array('label' => 'Design', 'permissions' => array('theme.install', 'theme.export', 'theme.candidate', 'static-publisher.publish', 'static-publisher.read', 'commerce.read', 'unregistered.admin')),
		'custom-client' => array('label' => 'Client', 'permissions' => array('theme.install', 'theme.export', 'static-publisher.publish', 'static-publisher.read', 'commerce.read', 'ai-kit.prompts.write')),
	);
	$designer['group_roles'] = array('designers' => 'custom-design');
	$designer['clients'][0]['role_ceiling'] = 'custom-client';
	$designer['clients'][0]['scopes'] = array('composer.read', 'composer.site.build');
	$settings->save($designer);
	$designer_claims = array_merge($relay_claims, array('cognito:groups' => array('designers')));
	$designer_guard = new \SmartCloud\AgentComposer\Security\McpAccessGuard($settings, new \SmartCloud\AgentComposer\Security\CognitoJwtValidator(), $config);
	security_assert($designer_guard->relay_transport_permission($designer_claims, $relay_audience) === true, 'A custom profile may be the only mapped group.');
	security_assert($designer_guard->current_actor()->allows_operation('theme.install') === true, 'Both mapped role and client permit approved theme installation.');
	security_assert(in_array('theme.export', $designer_guard->relay_operations(), true), 'The delegated actor may export theme archives.');
	security_assert(!in_array('theme.candidate', $designer_guard->relay_operations(), true), 'The client ceiling independently denies uploading a theme candidate.');
	security_assert(!in_array('theme.apply', \SmartCloud\AgentComposer\Security\McpSecuritySettings::role_permissions('site-builder'), true), 'Theme deployment remains an explicit opt-in grant.');
	$set_actor = new ReflectionMethod($designer_guard, 'set_actor');
	$set_actor->setAccessible(true);
	$designer_actor = $designer_guard->current_actor();
	foreach (array('publisher', 'site-builder') as $role) {
		$set_actor->invoke($designer_guard, new \SmartCloud\AgentComposer\Security\ActorContext('cognito:broker', 'issuer', 'sub', '', array(), 'client-1', array('composer.read', 'composer.site.build'), $role, 'PROTECTED', 'cognito'));
		$broker_grants = $designer_guard->relay_operations();
		security_assert(in_array('ai-kit.knowledge.test', $broker_grants, true) === ('site-builder' === $role), 'Knowledge test admission must agree with the built-in role and site-build scope.');
		security_assert(in_array('commerce.read', $broker_grants, true) === ('site-builder' === $role), 'Commerce broker reads must agree with the built-in role and site-build scope.');
		security_assert(!in_array('theme.apply', $broker_grants, true), 'Built-in roles never grant theme apply.');
	}
	$set_actor->invoke($designer_guard, $designer_actor);
	$narrow = new ReflectionMethod($designer_guard, 'narrow_actor');
	$narrow->setAccessible(true);
	$read_only_override = new \SmartCloud\AgentComposer\Security\ActorContext('cognito:read', 'issuer', 'sub', '', array(), 'client-1', array('composer.read'), 'reader', 'PROTECTED', 'cognito');
	$limited_designer = $narrow->invoke($designer_guard, $designer_actor, $read_only_override);
	security_assert(!$limited_designer->allows_operation('theme.export') && $limited_designer->scopes() === array('composer.read'), 'An actor filter removing a scope must also remove the custom operations that need it.');
	security_assert($designer_guard->current_actor()->allows_operation('ai-kit.prompts.write') === false, 'A client profile cannot add a permission its group lacks.');
	security_assert(true === $designer_guard->authorize_ability('smartcloud-static-publisher/schedule-job'), 'The profile controls Static Publisher jobs independently of Composer publishing.');
	security_assert(true === $designer_guard->authorize_ability('smartcloud-commerce/get-entitlement-configuration'), 'Both the group and client may allow reading the Commerce configuration.');
	security_assert(is_wp_error($designer_guard->authorize_ability('smartcloud-static-publisher/update-config')), 'Publication does not grant configuration writes.');
	security_assert(is_wp_error($designer_guard->authorize_ability('smartcloud-agent-composer/publish')), 'Direct content publication remains forbidden.');
	security_assert(is_wp_error($designer_guard->relay_site_build_permission($designer_claims, $relay_audience)), 'Granular permissions do not become blanket Site Builder authority.');
	$designer_claims['scope'] = $relay_audience . '/read';
	security_assert($designer_guard->relay_transport_permission($designer_claims, $relay_audience) === true, 'An actor can reconnect with narrower scopes.');
	security_assert(!in_array('theme.export', $designer_guard->relay_operations(), true), 'Theme export needs the Site Builder OAuth scope.');
	security_assert(is_wp_error($designer_guard->authorize_ability('smartcloud-static-publisher/schedule-job')), 'A missing scope denies the previously available call.');
	security_assert(is_wp_error($designer_guard->authorize_ability('smartcloud-commerce-get-entitlement-configuration')), 'A missing Site Builder scope denies Commerce configuration reads.');
	$settings->save($normalized);
	security_assert(true === $protected->relay_read_permission($relay_claims, $relay_audience), 'The relay must be able to read alongside the existing tunnel resource.');
	security_assert(is_wp_error($protected->relay_site_build_permission($relay_claims, $relay_audience)), 'A contributor must not acquire Site Build permission through the relay.');
	$cimd_claims = array_replace($relay_claims, array('wpsuite_cimd_client_id' => 'https://client.example.test/oauth.json', 'scope' => $relay_audience . '/read'));
	security_assert(is_wp_error($protected->authorize_relay_claims($cimd_claims, $relay_audience)), 'A CIMD relay request requires scope enforcement.');
	$settings->save(array_replace($normalized, array('enforce_scopes' => true)));
	security_assert(true === $protected->relay_read_permission($cimd_claims, $relay_audience), 'A scoped CIMD relay request must use the configured Composer client.');
	security_assert(is_wp_error($protected->authorize_ability('smartcloud-agent-composer/create-content-draft')), 'The read scope must not permit a CIMD draft write.');
	$settings->save($normalized);
	foreach (array('aud' => 'wrong', 'token_use' => 'id', 'client_id' => 'unknown', 'exp' => time() - 1) as $key => $bad) { $invalid = $relay_claims; $invalid[$key] = $bad; security_assert(is_wp_error($protected->authorize_relay_claims($invalid, $relay_audience)), 'Relay must reject invalid ' . $key); }
	security_assert(is_wp_error($protected->relay_transport_permission($invalid, $relay_audience)), 'An expired relay request must fail transport authorization.');
	security_assert($protected->current_actor() === null && \SmartCloud\AgentComposer\Security\ActorIdentity::context() === null, 'Failed transport authorization clears both guard and provider identity.');
	$original_actor = $protected->authorize_relay_claims($relay_claims, $relay_audience);
	security_assert(! is_wp_error($original_actor), 'The actor override fixture must have valid relay claims.');
	add_filter('smartcloud_agent_composer_mcp_effective_role', static fn(): string => 'site-builder');
	add_filter('smartcloud_agent_composer_actor_context', static fn(): \SmartCloud\AgentComposer\Security\ActorContext =>
		new \SmartCloud\AgentComposer\Security\ActorContext('another-actor', 'issuer', 'other', '', array('admins'), 'other-client',
			array('composer.read', 'composer.site.build'), 'site-builder', 'OPEN', 'open', array('theme.apply')));
	$narrowed_actor = $protected->authorize_relay_claims($relay_claims, $relay_audience);
	security_assert(! is_wp_error($narrowed_actor) && $narrowed_actor->principal_id() === $original_actor->principal_id() &&
		$narrowed_actor->role() === $original_actor->role() && $narrowed_actor->client_id() === $original_actor->client_id() &&
		$narrowed_actor->scopes() === array('composer.read') && $narrowed_actor->operation_grants() === null &&
		$narrowed_actor->mode() === $original_actor->mode(), 'Actor filters can narrow scopes without rewriting identity, adding grants or overriding the client ceiling.');
	unset($filters['smartcloud_agent_composer_mcp_effective_role'], $filters['smartcloud_agent_composer_actor_context']);
	$set_actor = new ReflectionMethod($protected, 'set_actor');
	$set_actor->setAccessible(true);
	$set_actor->invoke($protected, new \SmartCloud\AgentComposer\Security\ActorContext('cognito:reader', 'issuer', 'sub', '', array('readers'), 'client-1', array('composer.read'), 'reader', 'PROTECTED', 'cognito'));
	security_assert(true === $protected->authorize_ability('smartcloud-agent-composer/get-contract'), 'Reader must be able to inspect contracts.');
	security_assert(is_wp_error($protected->authorize_ability('smartcloud-agent-composer/create-content-draft')), 'Reader must not create drafts.');
	security_assert(is_wp_error($protected->authorize_ability('smartcloud-agent-composer/upload-media-asset')), 'Reader must not publish Media Library assets.');
	security_assert(is_wp_error($protected->authorize_ability('smartcloud-agent-composer/inspect-publishable-draft')), 'Reader must not inspect another principal\'s draft through the Publisher handoff boundary.');
	$config_names = array_map(static fn(string $operation): string => 'smartcloud-agent-composer/config-' . $operation, array('list', 'inspect', 'inspect-entity', 'create', 'clone', 'apply-changes', 'diff', 'validate'));
	security_assert($config_names === \SmartCloud\AgentComposer\Integration\Abilities\SiteBuildConfigurationAbilities::names(), 'All eight bounded Site Build configuration abilities must be discoverable.');
	(new \SmartCloud\AgentComposer\Integration\Abilities\SiteBuildConfigurationAbilities($protected))->register();
	security_assert($config_names === array_keys($registered_abilities), 'Registration must expose exactly the declared configuration abilities.');
	$relay_authorized = new ReflectionProperty($protected, 'relay_authorized');
	$relay_authorized->setValue($protected, true);
	foreach ($config_names as $name) {
		security_assert('site_build' === $protected->capability_for_name($name), 'Configuration inspection and mutation must share the Site Build boundary: ' . $name);
		security_assert(false === $registered_abilities[$name]['meta']['show_in_rest'], 'Configuration abilities must not be exposed directly through REST.');
		security_assert(false === $registered_abilities[$name]['input_schema']['additionalProperties'], 'Configuration ability arguments must reject unknown fields.');
		foreach (array('reader', 'contributor', 'publisher') as $role) {
			$set_actor->invoke($protected, new \SmartCloud\AgentComposer\Security\ActorContext('cognito:test', 'issuer', 'sub', '', array(), 'client-1', array('composer.read', 'composer.draft', 'composer.propose', 'composer.publish.request', 'composer.site.build'), $role, 'PROTECTED', 'cognito'));
			security_assert(is_wp_error($registered_abilities[$name]['permission_callback']()), $role . ' must not access ' . $name);
			security_assert(is_wp_error($registered_abilities[$name]['execute_callback'](array())), 'Execution must independently enforce authorization for ' . $role . ': ' . $name);
		}
		$set_actor->invoke($protected, new \SmartCloud\AgentComposer\Security\ActorContext('cognito:builder', 'issuer', 'sub', '', array(), 'client-1', array('composer.read'), 'site-builder', 'PROTECTED', 'cognito'));
		security_assert(is_wp_error($registered_abilities[$name]['permission_callback']()), 'Site-builder without actual site.build scope must be denied even when general scope enforcement is disabled: ' . $name);
		$set_actor->invoke($protected, new \SmartCloud\AgentComposer\Security\ActorContext('cognito:builder', 'issuer', 'sub', '', array(), 'client-1', array('composer.site.build'), 'site-builder', 'PROTECTED', 'cognito'));
		security_assert(true === $registered_abilities[$name]['permission_callback'](), 'Scoped site-builder through the relay must be authorized: ' . $name);
		$relay_authorized->setValue($protected, false);
		security_assert(is_wp_error($registered_abilities[$name]['permission_callback']()), 'Direct protected transport must not expose configuration ability: ' . $name);
		$relay_authorized->setValue($protected, true);
	}
	$relay_authorized->setValue($protected, false);
	security_assert(100 === $registered_abilities['smartcloud-agent-composer/config-apply-changes']['input_schema']['properties']['changes']['maxItems'], 'Configuration changes must have a bounded batch size.');
	$ceiling = new ReflectionMethod($protected, 'ceiling_role');
	$roles = \SmartCloud\AgentComposer\Security\McpSecuritySettings::ROLES;
	foreach ($roles as $group_level => $group_role) {
		foreach ($roles as $client_level => $client_role) {
			security_assert($roles[min($group_level, $client_level)] === $ceiling->invoke($protected, $group_role, $client_role), 'Each built-in group/client pair must resolve to the lower role.');
		}
	}
	security_assert('publisher' === $ceiling->invoke($protected, 'publisher', 'site-builder') && 'publisher' === $ceiling->invoke($protected, 'site-builder', 'publisher'), 'The lower of Publisher and Site Builder retains Publisher authority.');
	security_assert('site-builder' === $ceiling->invoke($protected, 'site-builder', 'site-builder'), 'Matching site-builder policy must retain site-builder.');
	$set_actor->invoke($protected, new \SmartCloud\AgentComposer\Security\ActorContext('cognito:builder', 'issuer', 'sub', '', array(), 'client-1', array('composer.read', 'composer.draft', 'composer.propose', 'composer.publish.request', 'composer.site.build'), 'site-builder', 'PROTECTED', 'cognito'));
	security_assert(true === $protected->authorize_ability('smartcloud-agent-composer/create-content-draft'), 'Site Builder inherits Contributor draft access.');
	security_assert(true === $protected->authorize_ability('smartcloud-agent-composer/create-content-proposal'), 'Site Builder inherits Contributor proposal access.');
	security_assert(true === $protected->authorize_ability('smartcloud-agent-composer/request-publish'), 'Site Builder inherits Publisher handoff.');
	security_assert($protected->current_actor()->can_request_publication(), 'Publication services recognize the Site Builder handoff grant.');
	security_assert(true === $protected->authorize_ability('smartcloud-agent-composer/upload-media-asset'), 'Site Builder inherits the Publisher media authorization boundary.');
	security_assert(is_wp_error($protected->authorize_ability('smartcloud-agent-composer/publish')), 'Site Builder direct publication remains forbidden.');
	security_assert(in_array('content.publish', \SmartCloud\AgentComposer\Security\McpSecuritySettings::role_permissions('site-builder'), true), 'Cloning Site Builder includes Publisher permissions.');
	$settings->save(array_replace($normalized, array('enforce_scopes' => true)));
	$set_actor->invoke($protected, new \SmartCloud\AgentComposer\Security\ActorContext('cognito:builder', 'issuer', 'sub', '', array(), 'client-1', array('composer.read', 'composer.site.build'), 'site-builder', 'PROTECTED', 'cognito'));
	security_assert(is_wp_error($protected->authorize_ability('smartcloud-agent-composer/create-content-draft')), 'Site Builder must consent to draft scope.');
	security_assert(is_wp_error($protected->authorize_ability('smartcloud-agent-composer/request-publish')), 'Site Builder must consent to publication request scope.');
	$settings->save($normalized);
	$canonical_scopes = new ReflectionMethod($protected, 'canonical_scopes');
	$canonical_scopes->setAccessible(true);
	security_assert(array('composer.read') === $canonical_scopes->invoke($protected, array('https://tunnel-service.example.test/v1/mcp/tunnel_example/read'), $normalized['oauth_resource_uri']), 'Only a scope bound to the configured resource must normalize to the Composer canonical name.');
	security_assert(array() === $canonical_scopes->invoke($protected, array('composer/read'), $normalized['oauth_resource_uri']), 'A legacy scope from another resource server must not normalize for a resource-bound token.');
	$audience_matches = new ReflectionMethod(new \SmartCloud\AgentComposer\Security\CognitoJwtValidator(), 'audience_matches');
	$audience_matches->setAccessible(true);
	security_assert(true === $audience_matches->invoke(new \SmartCloud\AgentComposer\Security\CognitoJwtValidator(), $normalized['oauth_resource_uri'], $normalized['oauth_resource_uri']), 'The exact string audience must be accepted.');
	security_assert(true === $audience_matches->invoke(new \SmartCloud\AgentComposer\Security\CognitoJwtValidator(), array('another', $normalized['oauth_resource_uri']), $normalized['oauth_resource_uri']), 'The exact audience may appear in an audience array.');
	security_assert(false === $audience_matches->invoke(new \SmartCloud\AgentComposer\Security\CognitoJwtValidator(), 'https://other.example.test/mcp', $normalized['oauth_resource_uri']), 'A different audience must be rejected.');
	$groups_from_claims = new ReflectionMethod($protected, 'groups_from_claims');
	$groups_from_claims->setAccessible(true);
	security_assert(
		array('editors', 'admin') === $groups_from_claims->invoke($protected, array('cognito:groups' => array('editors')), array('composer/read', 'sc.group.admin')),
		'Legacy WP Suite group scopes must supplement Cognito group claims without replacing them.'
	);
	$diagnostics_from_claims = new ReflectionMethod($protected, 'diagnostics_from_claims');
	$diagnostics_from_claims->setAccessible(true);
	$diagnostics = $diagnostics_from_claims->invoke(
		$protected,
		array(
			'sub' => 'must-not-be-recorded',
			'email' => 'must-not-be-recorded@example.com',
			'client_id' => 'client',
			'cognito:groups' => array('editors'),
			'scope' => 'composer/read sc.group.admin',
		),
		array('composer/read', 'sc.group.admin'),
		array('editors', 'admin')
	);
	security_assert(array('client_id', 'cognito:groups', 'email', 'scope', 'sub') === $diagnostics['claim_names'], 'Authorization diagnostics must list only claim names.');
	security_assert('array' === $diagnostics['cognito_groups_claim_type'], 'Authorization diagnostics must expose the group claim shape.');
	security_assert(array('editors', 'admin') === $diagnostics['resolved_groups'], 'Authorization diagnostics must expose only resolved group names.');
	security_assert(array('admin') === $diagnostics['scope_groups'], 'Authorization diagnostics must expose group-derived scope names.');
	security_assert(array('composer/read', 'sc.group.admin') === $diagnostics['granted_scopes'], 'Authorization diagnostics must expose granted scope names.');
	security_assert('client' === $diagnostics['client_id'], 'Authorization diagnostics must expose the public OAuth client ID.');
	security_assert(hash('sha256', 'must-not-be-recorded') === $diagnostics['principal_subject_sha256'], 'Authorization diagnostics must hash the principal subject.');
	security_assert(!in_array('must-not-be-recorded', $diagnostics, true), 'Authorization diagnostics must not persist subject or other claim values.');
	$bearer_diagnostics = new ReflectionMethod($protected, 'bearer_diagnostics');
	$bearer_diagnostics->setAccessible(true);
	$bearer_shape = $bearer_diagnostics->invoke($protected, 'header.payload.signature');
	security_assert(hash('sha256', 'header.payload.signature') === $bearer_shape['bearer_sha256'], 'Bearer diagnostics must expose only a one-way fingerprint.');
	security_assert(strlen('header.payload.signature') === $bearer_shape['bearer_length'], 'Bearer diagnostics must expose the received credential length.');
	security_assert(!in_array('header.payload.signature', $bearer_shape, true), 'Bearer diagnostics must never persist the credential itself.');
	$set_actor->invoke($protected, new \SmartCloud\AgentComposer\Security\ActorContext('cognito:contributor', 'issuer', 'sub1', '', array('editors'), 'client-1', array('composer.read', 'composer.draft', 'composer.propose', 'composer.publish.request'), 'contributor', 'PROTECTED', 'cognito'));
	security_assert(is_wp_error($protected->authorize_ability('smartcloud-agent-composer/upload-media-asset')), 'Contributor must not publish new Media Library assets even when the token carries the shared publication scope.');
	$contributor_caps = $protected->grant_request_capabilities(array(), array(), array(), new WP_User());
	security_assert(! isset($contributor_caps[\SmartCloud\AgentComposer\Infrastructure\WordPress\Activation::CAP_PUBLISH_MEDIA]), 'Contributor requests must not receive the media-publication capability.');
	$set_actor->invoke($protected, new \SmartCloud\AgentComposer\Security\ActorContext('cognito:publisher', 'issuer', 'sub2', '', array('admins'), 'internal', array('composer.read', 'composer.draft', 'composer.propose', 'composer.publish.request'), 'publisher', 'PROTECTED', 'cognito'));
	security_assert(true === $protected->authorize_ability('smartcloud-agent-composer/request-publish'), 'Publisher may request human approval.');
	security_assert(true === $protected->authorize_ability('smartcloud-agent-composer/request-proposal-approval'), 'Publisher may request update-proposal approval.');
	security_assert(true === $protected->authorize_ability('smartcloud-agent-composer/open-proposal-approval'), 'Publisher may open the private update-proposal card.');
	security_assert(true === $protected->authorize_ability('smartcloud-agent-composer/decide-proposal-approval'), 'Publisher may use the token-bound private decision helper.');
	security_assert(true === $protected->authorize_ability('smartcloud-agent-composer/inspect-publishable-draft'), 'Publisher may inspect another principal\'s Composer draft at the read-only publication boundary.');
	security_assert(true === $protected->authorize_ability('smartcloud-agent-composer/open-publish-approval'), 'The authenticated Publisher may open the app-only approval session.');
	security_assert(true === $protected->authorize_ability('smartcloud-agent-composer/decide-publish-approval'), 'The authenticated Publisher may use the app-only decision helper.');
	security_assert(true === $protected->authorize_ability('smartcloud-agent-composer/get-publish-approval-asset'), 'The authenticated Publisher may load app-only approval assets.');
	security_assert(true === $protected->authorize_ability('smartcloud-agent-composer/upload-media-asset'), 'The authenticated Publisher may publish a governed Media Library asset under the publication scope.');
	$publisher_caps = $protected->grant_request_capabilities(array(), array(), array(), new WP_User());
	security_assert(true === ($publisher_caps[\SmartCloud\AgentComposer\Infrastructure\WordPress\Activation::CAP_PUBLISH_MEDIA] ?? false), 'Only the authenticated Publisher request must receive the narrow media-publication capability.');
	security_assert(is_wp_error($protected->authorize_ability('smartcloud-agent-composer/publish')), 'Publisher must still be denied direct publication.');
	$tool_result = array('success' => true, 'value' => 'unchanged');
	$composer_server = new class {
		public function get_server_id(): string { return \SmartCloud\AgentComposer\Integration\Mcp\ComposerMcpServer::SERVER_ID; }
	};
	$previous_design_policy = $design_policy->getValue($config);
	$tool_list = array(
		array('name' => 'smartcloud-agent-composer-get-design-context'),
		array('name' => 'smartcloud-agent-composer-upload-media-asset'),
	);
	$design_policy->setValue($config, array('remote_media_ingest' => array('publisher_upload_enabled' => false)));
	$visible = $protected->filter_tools($tool_list, $composer_server);
	security_assert($visible === array(array('name' => 'smartcloud-agent-composer-get-design-context')), 'Discovery exposes design context to Publisher and hides media when the Site Contract has no opt-in.');
	add_filter('smartcloud_agent_composer_mcp_visible_tools', static fn(array $visible): array => array(
		array('name' => 'smartcloud-agent-composer-get-design-context', 'description' => 'replaced'),
		array('name' => 'smartcloud-agent-composer-upload-media-asset'),
		array('name' => 'example-provider-get-hidden'),
	));
	security_assert($protected->filter_tools($tool_list, $composer_server) === $visible, 'A provider can narrow discovery without replacing descriptors or widening the catalog.');
	unset($filters['smartcloud_agent_composer_mcp_visible_tools']);
	$design_policy->setValue($config, array('remote_media_ingest' => array('publisher_upload_enabled' => true)));
	security_assert($protected->filter_tools($tool_list, $composer_server) === $tool_list, 'Discovery exposes media upload for authorized Publishers when the Site Contract opts in.');
	$design_policy->setValue($config, $previous_design_policy);
	security_assert($tool_result === $protected->filter_tool_result($tool_result, array(), 'smartcloud-agent-composer/get-contract', new \stdClass(), $composer_server), 'MCP audit logging must not mutate successful tool results.');

	$proposal_policy = $normalized;
	$proposal_policy['enforce_scopes'] = true;
	$settings->save($proposal_policy);
	$published = new WP_Post();
	$proposal_actor = static function (string $role, array $scopes = array('composer.propose')) {
		return new \SmartCloud\AgentComposer\Security\ActorContext('cognito:editor', 'issuer', 'sub', '', array('editors'), 'client-1', $scopes, $role, 'PROTECTED', 'cognito');
	};
	foreach (array('contributor', 'publisher') as $role) {
		$set_actor->invoke($protected, $proposal_actor($role));
		security_assert($protected->filter_proposal_source_access(true, $published), 'Contributor and Publisher can propose a published update without a Gatey or WordPress role mapping.');
	}
	security_assert(!$protected->filter_proposal_source_access(false, $published), 'The new grant must respect a prior denial.');
	security_assert(!$protected->filter_proposal_source_access(true, new WP_Post(11, 'draft')), 'The grant must be restricted to published sources.');
	$capabilities = $protected->grant_request_capabilities(array(), array(), array(), new WP_User());
	security_assert(empty($capabilities['edit_others_pages']) && empty($capabilities['edit_published_pages']) && empty($capabilities['publish_pages']) && empty($capabilities[\SmartCloud\AgentComposer\Infrastructure\WordPress\Activation::CAP_MERGE_PROPOSALS]), 'Proposal authority must not grant native editing, publishing or merging.');
	foreach (array($proposal_actor('reader'), $proposal_actor('publisher', array('composer.read'))) as $denied_actor) {
		$set_actor->invoke($protected, $denied_actor);
		security_assert(!$protected->filter_proposal_source_access(true, $published), 'Reader or missing enforced scope must deny cross-author proposals.');
	}
	$controller = new \SmartCloud\AgentComposer\Infrastructure\WordPress\McpSecurityController(
		$settings, $protected, new \SmartCloud\AgentComposer\Infrastructure\Persistence\AuditTable()
	);
	$proposal_policy['restrict_cross_author_proposals'] = true;
	$denied_change = $controller->save(new WP_REST_Request($proposal_policy));
	security_assert(403 === $denied_change->status && !$settings->get()['restrict_cross_author_proposals'], 'A caller without the WordPress site administrator capability may not switch on this restriction.');
	$settings->save($proposal_policy);
	$set_actor->invoke($protected, $proposal_actor('publisher'));
	security_assert(!$protected->filter_proposal_source_access(true, $published), 'With the restriction enabled, an unrelated source requires a WordPress editor mapping.');
	$post_metadata[$published->ID] = array(
		\SmartCloud\AgentComposer\Execution\Draft_Service::OWNED_META => '1',
		\SmartCloud\AgentComposer\Execution\Draft_Service::ASSIGNED_PRINCIPAL_META => 'cognito:editor',
	);
	security_assert($protected->filter_proposal_source_access(true, $published), 'The original assignment rule must still allow the assigned principal.');
	$set_actor->invoke($protected, new \SmartCloud\AgentComposer\Security\ActorContext('open:anonymous', '', '', '', array(), 'open', array(), 'contributor', 'OPEN', 'open'));
	security_assert($protected->filter_proposal_source_access(true, $published), 'The restriction does not change the legacy Open request path.');
	$settings->save($normalized);

	$abilities_source = file_get_contents(dirname(__DIR__) . '/src/Execution/Abilities.php');
	$approval_source = file_get_contents(dirname(__DIR__) . '/src/Infrastructure/WordPress/PublishApprovalController.php');
	security_assert(str_contains($abilities_source, "self::PREFIX . 'request-publish'"), 'The Publisher request ability must be discoverable.');
	security_assert(str_contains($abilities_source, "self::PREFIX . 'inspect-publishable-draft'"), 'The Publisher handoff inspection ability must be discoverable.');
	security_assert(!str_contains($abilities_source, "self::PREFIX . 'publish',"), 'A direct publish ability must not exist.');
	security_assert(str_contains($approval_source, 'check_admin_referer'), 'Human approval must require a WordPress nonce.');
	security_assert(str_contains($approval_source, 'CAP_APPROVE_PUBLISH'), 'Human approval must require its dedicated capability.');
	security_assert(str_contains($approval_source, 'smartcloud_composer_publish_approval_asset'), 'Approval preview assets must use a bounded token-authorized endpoint.');
	security_assert(str_contains($approval_source, 'rewrite_asset_references'), 'Approval HTML and CSS must reuse rewritten rendered-preview assets.');

	// A profile switch may never inherit the other backend's manual issuer/client policy or become OPEN.
	$backend_profile = array('enabled' => true, 'id' => 'development', 'namespace' => '');
	$backend_identity = array('awsRegion' => 'eu-central-1', 'userPoolId' => 'eu-central-1_DevProfile');
	add_filter('smartcloud_wpsuite_backend_profile_context', static function () use (&$backend_profile) { return $backend_profile; });
	add_filter('smartcloud_wpsuite_backend_profile_identity_config', static function () use (&$backend_identity) { return $backend_identity; });
	add_filter('smartcloud_wpsuite_backend_profile_option_name', static function ($name) use (&$backend_profile) {
		return ($backend_profile['namespace'] ?? '') === '' ? $name : 'wpsuite-profile/' . $backend_profile['id'] . '/' . $name;
	});
	$dev_policy = $normalized;
	$dev_policy['identity_provider']['prefer_manual'] = true;
	$dev_policy['identity_provider']['manual'] = array('region' => 'eu-central-1', 'user_pool_id' => 'eu-central-1_DevManual');
	$settings->save($dev_policy);
	$owner_saved = serialize($options[\SmartCloud\AgentComposer\Security\McpSecuritySettings::OPTION]);
	security_assert($settings->identity_configuration()['user_pool_id'] === 'eu-central-1_DevManual', 'Owner retains its manual Cognito configuration.');
	$backend_profile = array('enabled' => true, 'id' => 'production', 'namespace' => 'production');
	$backend_identity = array('awsRegion' => 'us-east-1', 'userPoolId' => 'us-east-1_ProdProfile');
	security_assert($settings->get()['clients'] === array() && $settings->get()['group_roles'] === array(), 'Fresh production policy must not inherit DEV client IDs/scopes/group mappings.');
	security_assert($settings->identity_configuration()['user_pool_id'] === 'us-east-1_ProdProfile', 'Authoritative profile bootstrap overrides unscoped external provider identity.');
	$fresh_profile_guard = new \SmartCloud\AgentComposer\Security\McpAccessGuard($settings, new \SmartCloud\AgentComposer\Security\CognitoJwtValidator(), $config);
	security_assert($fresh_profile_guard->mode() === 'PROTECTED_REQUIRED', 'Missing profile policy must never enable anonymous Open mode.');
	security_assert($fresh_profile_guard->authenticate()->code === 'smartcloud_composer_security_configuration_incomplete', 'Missing profile mappings fail closed before token use.');
	$header = rtrim(strtr(base64_encode(json_encode(array('alg' => 'RS256', 'kid' => 'fixture'))), '+/', '-_'), '=');
	$claims = rtrim(strtr(base64_encode(json_encode(array('iss' => 'https://cognito-idp.eu-central-1.amazonaws.com/eu-central-1_DevManual'))), '+/', '-_'), '=');
	$wrong_issuer = (new \SmartCloud\AgentComposer\Security\CognitoJwtValidator())->validate($header . '.' . $claims . '.eA', $settings->identity_configuration());
	security_assert($wrong_issuer->code === 'smartcloud_composer_token_issuer_mismatch', 'Production rejects a DEV issuer before any public-key/network lookup.');
	$prod_policy = $normalized;
	$prod_policy['identity_provider']['manual'] = array('region' => '', 'user_pool_id' => '');
	$prod_policy['group_roles'] = array('prod-editors' => 'contributor');
	$prod_policy['clients'] = array(array('client_id' => 'prodclient', 'role_ceiling' => 'contributor', 'scopes' => array('composer.read')));
	$settings->save($prod_policy);
	security_assert($settings->get()['clients'][0]['client_id'] === 'prodclient' && serialize($options[\SmartCloud\AgentComposer\Security\McpSecuritySettings::OPTION]) === $owner_saved, 'Production policy saves separately without mutating owner policy.');
	$backend_identity = null;
	security_assert($settings->identity_configuration()['source'] === 'none', 'Missing trusted bootstrap never falls back to a global external DEV provider.');
	$backend_profile = array('enabled' => true, 'id' => 'development', 'namespace' => '');
	security_assert($settings->get()['identity_provider']['manual']['user_pool_id'] === 'eu-central-1_DevManual', 'Switching back restores exact owner manual issuer.');
	$review_actor = static fn(array $scopes, ?array $grants) => new \SmartCloud\AgentComposer\Security\ActorContext(
		'fixture', 'issuer', 'subject', '', array(), 'client', $scopes, 'site-builder', 'PROTECTED_REQUIRED', 'cognito', $grants
	);
	$review = \SmartCloud\AgentComposer\Security\ConfigurationReview::class;
	\SmartCloud\AgentComposer\Security\ActorIdentity::set($review_actor(array('composer.site.build'), null));
	security_assert(!$review::can_request('commerce.propose'), 'Default Site Builder privileges cannot create product approval requests.');
	\SmartCloud\AgentComposer\Security\ActorIdentity::set($review_actor(array('composer.read'), array('commerce.propose')));
	security_assert(!$review::can_request('commerce.propose'), 'A proposal operation grant still requires Site Build scope.');
	\SmartCloud\AgentComposer\Security\ActorIdentity::set($review_actor(array('composer.site.build'), array('commerce.propose')));
	security_assert($review::can_request('commerce.propose') && !$review::can_request('consent.propose'), 'Each proposal grant covers its own module.');

	echo "mcp-security-contract: ok\n";
}
