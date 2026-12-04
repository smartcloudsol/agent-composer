<?php

namespace SmartCloud\AgentComposer\Integration\Mcp;

use SmartCloud\AgentComposer\Security\McpSecuritySettings;
use SmartCloud\AgentComposer\Security\McpAccessGuard;

/** Publishes a local invalidation marker before protected WordPress settings change. */
final class RelayCacheRevision {
	public const HEADER = 'X-WPSuite-MCP-Cache-Revision';
	private static mixed $writer = null;

	public static function register(): void {
		add_filter( 'pre_update_option', static function ( mixed $value, string $option, mixed $old ): mixed {
			if ( $value !== $old ) { self::invalidate( $option ); }
			return $value;
		}, PHP_INT_MAX, 3 );
		add_action( 'add_option', array( self::class, 'invalidate' ), PHP_INT_MIN );
		add_action( 'delete_option', array( self::class, 'invalidate' ), PHP_INT_MIN );
	}

	public static function current(): ?string {
		$path = self::path();
		if ( null === $path || ! is_readable( $path ) ) { return null; }
		$value = file_get_contents( $path, false, null, 0, 40 );
		return is_string( $value ) && preg_match( '/^ready:([a-f0-9]{32})\n$/D', $value, $match )
			? $match[1] : null;
	}

	// Third-party actor policy can change outside the options monitored here.
	public static function may_attest(): bool {
		// The on-disk marker belongs to a WordPress installation, including all blogs in multisite.
		if ( is_multisite() ) { return false; }
		foreach ( array(
			'smartcloud_agent_composer_mcp_effective_role',
			'smartcloud_agent_composer_mcp_actor_context',
			'smartcloud_agent_composer_actor_context',
			'smartcloud_agent_composer_actor_resolved',
			'smartcloud_agent_composer_mcp_actor_resolved',
			'smartcloud_composer_design_policy',
		) as $hook ) {
			if ( has_filter( $hook ) ) { return false; }
		}
		global $wp_filter;
		$publisher = 'SmartCloud\\WPSuite\\StaticPublisher\\JobAbilities';
		$answers = 'SmartCloud\\WPSuite\\AiKit\\Abilities\\Provider';
		$gatey = 'SmartCloud\\WPSuite\\Gatey\\Abilities\\Provider';
		foreach ( array(
			'mcp_adapter_tools_list' => array( McpAccessGuard::class => 'filter_tools' ),
			'mcp_adapter_pre_tool_call' => array( McpAccessGuard::class => 'filter_tool_call' ),
			'mcp_adapter_tool_call_result' => array( McpAccessGuard::class => 'filter_tool_result' ),
			'smartcloud_agent_composer_mcp_visible_tools' => array( $publisher => 'filterComposerVisibleTools' ),
			'smartcloud_agent_composer_mcp_authorize_tool' => array( $publisher => 'authorizeComposerTool' ),
			'smartcloud_agent_composer_mcp_ability_names' => array( $publisher => 'addComposerAbilities' ),
			'smartcloud_agent_composer_mcp_external_ability_capability' => array(
				$answers => 'knowledge_sync_mcp_capability', $gatey => 'admin_capability', $publisher => 'composerCapability',
			),
			'smartcloud_agent_composer_mcp_operation_permission' => array(
				$answers => 'knowledge_permission', $gatey => 'admin_operation_permission',
			),
		) as $hook => $known_methods ) {
			foreach ( ( $wp_filter[ $hook ]->callbacks ?? array() ) as $callbacks ) {
				foreach ( $callbacks as $callback ) {
					$callable = $callback['function'];
					$handler = is_array( $callable ) ? ( $callable[0] ?? null ) : null;
					if ( ! is_object( $handler ) || ! isset( $known_methods[ get_class( $handler ) ] ) ||
						$known_methods[ get_class( $handler ) ] !== ( $callable[1] ?? null ) ) { return false; }
				}
			}
		}
		if ( McpSecuritySettings::backend_profile_enabled() ) { return true; }
		return ! has_filter( 'smartcloud_agent_composer_cognito_config' )
			&& ! has_filter( 'smartcloud_agent_composer_cognito_configuration' );
	}

	public static function invalidate( string $option ): void {
		if ( self::$writer || ! self::tracked( $option ) ) { return; }
		$path = self::path();
		if ( null === $path ) { return; }
		// A native handle keeps the revision locked for the whole WordPress update.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$file = fopen( $path, 'r+b' );
		if ( false === $file || ! flock( $file, LOCK_EX ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Release the native lock handle.
			if ( is_resource( $file ) ) { fclose( $file ); }
			throw new \RuntimeException( 'Cannot invalidate the local MCP authorization snapshot.' );
		}
		try {
			self::write( $file, 'pending:' . bin2hex( random_bytes( 16 ) ) . "\n" );
		} catch ( \Throwable $error ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Release the native lock handle.
			fclose( $file );
			throw $error;
		}
		self::$writer = $file;
		register_shutdown_function( static function () use ( $file ): void {
			try {
				self::write( $file, 'ready:' . bin2hex( random_bytes( 16 ) ) . "\n" );
			} finally {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Release the native lock handle.
				fclose( $file );
				self::$writer = null;
			}
		} );
	}

	private static function tracked( string $option ): bool {
		return str_contains( $option, McpSecuritySettings::OPTION )
			|| in_array( $option, array(
				'smartcloud-wpsuite/backend-profiles-v1', 'smartcloud_composer_active_config_set',
				'active_plugins', 'template', 'stylesheet', 'home', 'siteurl', 'polylang',
			), true );
	}

	private static function path(): ?string {
		$root = realpath( ABSPATH );
		if ( false === $root ) { return null; }
		$path = '/var/lib/wpsuite-mcp/cache/' . substr( hash( 'sha256', $root ), 0, 32 ) . '.revision';
		clearstatcache( true, $path );
		return is_file( $path ) && ! is_link( $path ) ? $path : null;
	}

	private static function write( mixed $file, string $state ): void {
		// Invalidate the old record before publishing any bytes of the new one.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Write through the existing exclusive lock.
		if ( ! ftruncate( $file, 0 ) || ! rewind( $file ) || fwrite( $file, $state ) !== strlen( $state ) || ! fflush( $file ) ) {
			throw new \RuntimeException( 'Cannot update the local MCP authorization snapshot.' );
		}
	}
}
