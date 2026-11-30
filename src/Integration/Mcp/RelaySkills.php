<?php

namespace SmartCloud\AgentComposer\Integration\Mcp;

final class RelaySkills {
	private const PRODUCT_FILES = array(
		'smartcloud-agent-composer.php',
		'smartcloud-gatey.php',
		'gatey.php',
		'smartcloud-ai-kit.php',
		'smartcloud-flow.php',
		'smartcloud-commerce.php',
		'smartcloud-static-publisher.php',
		'smartcloud-content-relations.php',
		'smartcloud-consent.php',
	);

	public static function response(): \WP_REST_Response {
		$plugins = (array) get_option( 'active_plugins', array() );
		if ( is_multisite() ) {
			$plugins = array_merge( $plugins, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
		}
		$catalog = array();
		foreach ( array_unique( $plugins ) as $plugin ) {
			if ( ! is_string( $plugin ) || ! preg_match( '~^[a-zA-Z0-9_-]+/[a-zA-Z0-9_-]+\.php$~D', $plugin )
				|| ! in_array( basename( $plugin ), self::PRODUCT_FILES, true ) ) {
				continue;
			}
			$directory = realpath( WP_PLUGIN_DIR . '/' . dirname( $plugin ) . '/mcp-skills' );
			if ( false === $directory ) {
				continue;
			}
			foreach ( glob( $directory . '/*/SKILL.md' ) ?: array() as $path ) {
				$name = basename( dirname( $path ) );
				if ( ! preg_match( '/^[a-z][a-z0-9-]{0,62}$/D', $name ) || realpath( $path ) !== $path ) {
					continue;
				}
				$text = file_get_contents( $path, false, null, 0, 16385 );
				if ( false === $text || strlen( $text ) > 16384 || ! preg_match(
					'/^---\r?\nname: ([a-z][a-z0-9-]{0,62})\r?\ndescription: ([^\r\n]{1,200})\r?\n---\r?\n/', $text, $match
				) || $match[1] !== $name ) {
					continue;
				}
				if ( array_key_exists( $name, $catalog ) ) {
					$catalog[ $name ] = null;
					continue;
				}
				$catalog[ $name ] = array( 'name' => $name, 'description' => $match[2], 'text' => $text );
			}
		}
		return new \WP_REST_Response( array( 'skills' => array_values( array_filter( $catalog ) ) ) );
	}
}
