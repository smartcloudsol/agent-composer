<?php

namespace SmartCloud\AgentComposer\Execution;

/** Keeps the Adapter's duplicated JSON response within the relay transport budget. */
final class Design_Context_Response {
	public const SECTIONS = array( 'design_policy', 'page_types', 'settings', 'styles' );
	private const MAX_ADAPTER_RESULT_BYTES = 235000;
	private const PAGE_SIZE = 50;
	private const MAX_PATH_DEPTH = 12;
	private const MAX_KEY_BYTES = 256;

	public static function input_schema(): array {
		return array(
			'type' => 'object',
			'properties' => array(
				'section' => array( 'type' => 'string', 'enum' => self::SECTIONS ),
				'path' => array( 'type' => 'array', 'maxItems' => self::MAX_PATH_DEPTH,
					'items' => array( 'type' => 'string', 'minLength' => 1, 'maxLength' => self::MAX_KEY_BYTES ) ),
				'offset' => array( 'type' => 'integer', 'minimum' => 0 ),
			),
			'additionalProperties' => false,
		);
	}

	public static function project( array $context, array $input ): array {
		if ( empty( $input ) ) {
			return self::fits( $context ) ? $context : self::summary( $context );
		}
		$section = $input['section'] ?? '';
		$path = $input['path'] ?? array();
		$offset = $input['offset'] ?? 0;
		if ( ! in_array( $section, self::SECTIONS, true ) || ! is_array( $path ) || ! array_is_list( $path )
			|| count( $path ) > self::MAX_PATH_DEPTH || ! is_int( $offset ) || $offset < 0 ) {
			throw new Execution_Exception( 'invalid_design_context_selection', 'Select a design context section, then optionally a path or a key-list offset.' );
		}
		$value = $context[ $section ];
		foreach ( $path as $key ) {
			if ( ! is_string( $key ) || '' === $key || strlen( $key ) > self::MAX_KEY_BYTES || ! is_array( $value ) || ! array_key_exists( $key, $value ) ) {
				throw new Execution_Exception( 'invalid_design_context_path', 'The selected design context path does not exist.' );
			}
			$value = $value[ $key ];
		}
		$response = array( 'composer' => $context['composer'], 'theme' => $context['theme'],
			'section' => $section, 'path' => $path, 'complete' => true, 'value' => $value );
		if ( ! array_key_exists( 'offset', $input ) && self::fits( $response ) ) {
			return $response;
		}
		if ( ! is_array( $value ) ) {
			throw new Execution_Exception( 'design_context_value_unavailable', 'This design context value is too large to return or does not have keys to page through.' );
		}
		unset( $response['value'] );
		$keys = array_slice( array_keys( $value ), $offset, self::PAGE_SIZE );
		$response['complete'] = false;
		$response['keys'] = array_values( array_map( static function ( int|string $key ): array {
			$key = (string) $key;
			return '' !== $key && strlen( $key ) <= self::MAX_KEY_BYTES
				? array( 'key' => $key, 'selectable' => true ) : array( 'selectable' => false );
		}, $keys ) );
		$response['next_offset'] = count( $keys ) && $offset + count( $keys ) < count( $value ) ? $offset + count( $keys ) : null;
		return $response;
	}

	private static function summary( array $context ): array {
		$summary = array( 'composer' => $context['composer'], 'theme' => $context['theme'],
			'design_context' => array( 'complete' => false, 'omitted_sections' => self::SECTIONS ) );
		foreach ( self::SECTIONS as $section ) { $summary[ $section ] = array(); }
		foreach ( self::SECTIONS as $section ) {
			$candidate = $summary;
			$candidate[ $section ] = $context[ $section ];
			$candidate['design_context']['omitted_sections'] = array_values( array_diff( $summary['design_context']['omitted_sections'], array( $section ) ) );
			if ( self::fits( $candidate ) ) { $summary = $candidate; }
		}
		return $summary;
	}

	private static function fits( array $response ): bool {
		$json = wp_json_encode( $response );
		if ( ! is_string( $json ) ) {
			throw new Execution_Exception( 'design_context_json_invalid', 'The active design context contains data that cannot be represented as JSON.' );
		}
		$text = wp_json_encode( $json );
		return is_string( $text ) && strlen( $json ) + strlen( $text ) <= self::MAX_ADAPTER_RESULT_BYTES;
	}
}
