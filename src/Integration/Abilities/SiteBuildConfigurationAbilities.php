<?php

namespace SmartCloud\AgentComposer\Integration\Abilities;

use SmartCloud\AgentComposer\Domain\Configuration\EntityType;
use SmartCloud\AgentComposer\Infrastructure\WordPress\ConfigurationController;
use SmartCloud\AgentComposer\Security\McpAccessGuard;

/** A Site Builder edits working configuration. An administrator activates it in WordPress. */
final class SiteBuildConfigurationAbilities {
	public const PREFIX = 'smartcloud-agent-composer/config-';

	private const OPERATIONS = array(
		'list' => array( 'list_sets', 'List the configuration sets and identify the active set.', true ),
		'inspect' => array( 'get_set', 'Read the set and entity revision hashes. Use config-inspect-entity to read a single entity.', true ),
		'inspect-entity' => array( 'get_entity', 'Read the payload and version of one Site Contract, Blueprint, or other configuration entity.', true ),
		'create' => array( 'create_set', 'Create an inactive configuration set and its initial Site Contract.', false ),
		'clone' => array( 'clone_set', 'Clone a set into a new inactive configuration set before changing active configuration.', false ),
		'apply-changes' => array( 'apply_changes', 'Create or update entities in an inactive set atomically. Read entity revisions and hashes first.', false ),
		'diff' => array( 'diff_set', 'Compare configurations. Omit to to compare against the active set.', true ),
		'validate' => array( 'validate_set', 'Validate a working set and get the WordPress review link for human activation.', false ),
	);

	public function __construct( private readonly McpAccessGuard $guard ) {}

	public static function names(): array {
		return array_map( static fn( string $operation ): string => self::PREFIX . $operation, array_keys( self::OPERATIONS ) );
	}

	public function register(): void {
		if ( ! function_exists( 'wp_register_ability' ) ) {
			return;
		}
		foreach ( self::OPERATIONS as $operation => [ $method, $description, $read_only ] ) {
			$name = self::PREFIX . $operation;
			$schema = self::schema( $operation );
			wp_register_ability( $name, array(
				'label' => 'Composer configuration ' . str_replace( '-', ' ', $operation ),
				'description' => $description,
				'category' => ComposerAbilities::CATEGORY,
				'input_schema' => $schema,
				'output_schema' => array( 'type' => 'object', 'additionalProperties' => true ),
				'permission_callback' => fn() => $this->guard->authorize_ability( $name ),
				'execute_callback' => fn( $input = null ) => $this->execute( $name, $method, $schema, $input ?? array() ),
				'meta' => array(
					'show_in_rest' => false,
					'mcp' => array( 'public' => true ),
					'annotations' => array( 'readonly' => $read_only, 'destructive' => false ),
				),
			) );
		}
	}

	private static function schema( string $operation ): array {
		$id = array( 'type' => 'string', 'pattern' => '^[a-z0-9_-]{1,96}$' );
		$key = array( 'type' => 'string', 'pattern' => '^[a-z0-9._:-]{1,128}$' );
		$entity = array( 'type' => 'string', 'enum' => EntityType::all() );
		$label = array( 'type' => 'string', 'minLength' => 1, 'maxLength' => 160 );
		$hash = array( 'type' => 'string', 'pattern' => '^sha256:[a-f0-9]{64}$' );
		$revision = array( 'type' => 'integer', 'minimum' => 1 );
		$changes = array( 'type' => 'array', 'minItems' => 1, 'maxItems' => 100, 'items' => array(
			'type' => 'object', 'additionalProperties' => false,
			'properties' => array(
				'action' => array( 'type' => 'string', 'enum' => array( 'create', 'update' ) ),
				'type' => $entity, 'key' => $key, 'content_hash' => $hash, 'entity_revision' => $revision,
				'payload' => array( 'type' => 'object', 'additionalProperties' => true ),
			),
			'required' => array( 'action', 'type', 'key', 'payload' ),
		) );
		[ $properties, $required ] = match ( $operation ) {
			'list' => array( array(), array() ),
			'inspect-entity' => array( array( 'id' => $id, 'type' => $entity, 'key' => $key ), array( 'id', 'type', 'key' ) ),
			'create' => array( array( 'id' => $id, 'label' => $label ), array( 'id', 'label' ) ),
			'clone' => array( array( 'id' => $id, 'target_id' => $id, 'label' => $label ), array( 'id', 'target_id' ) ),
			'apply-changes' => array( array( 'id' => $id, 'changes' => $changes ), array( 'id', 'changes' ) ),
			'diff' => array( array( 'id' => $id, 'to' => $id ), array( 'id' ) ),
			default => array( array( 'id' => $id ), array( 'id' ) ),
		};
		return array( 'type' => 'object', 'additionalProperties' => false )
			+ ( $properties ? array( 'properties' => $properties, 'required' => $required ) : array() );
	}

	private function execute( string $name, string $method, array $schema, mixed $input ): array|\WP_Error {
		$allowed = $this->guard->authorize_ability( $name );
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}
		$valid = rest_validate_value_from_schema( $input, $schema, 'arguments' );
		if ( is_wp_error( $valid ) ) {
			return $valid;
		}
		$arguments = (array) $input;
		foreach ( $arguments['changes'] ?? array() as $change ) {
			if ( 'update' === $change['action'] && ( ! isset( $change['entity_revision'] ) || ! isset( $change['content_hash'] ) ) ) {
				return new \WP_Error( 'composer_configuration_version_required', 'Read the current entity revision and content hash before updating.' );
			}
		}
		$request = new \WP_REST_Request( 'POST' );
		$request->set_body_params( $arguments );
		$controller = new ConfigurationController();
		$response = 'list_sets' === $method ? $controller->list_sets() : $controller->{$method}( $request );
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$data = (array) $response->get_data();
		if ( 'list_sets' === $method ) {
			$data['items'] = array_map( self::entity_summary( ... ), $data['items'] );
		} elseif ( in_array( $method, array( 'get_set', 'create_set', 'clone_set' ), true ) ) {
			$data = self::set_summary( $data );
		} elseif ( 'apply_changes' === $method ) {
			$data['config_set'] = self::set_summary( $data['config_set'] );
		} elseif ( 'diff_set' === $method ) {
			foreach ( array( 'added', 'removed' ) as $field ) {
				$data[ $field ] = array_map( self::entity_summary( ... ), $data[ $field ] );
			}
			foreach ( $data['changed'] as &$change ) {
				$change['before'] = self::entity_summary( $change['before'] );
				$change['after'] = self::entity_summary( $change['after'] );
			}
			unset( $change );
		} elseif ( 'validate_set' === $method ) {
			unset( $data['receipt'] );
			$data['review_url'] = admin_url( 'admin.php?page=smartcloud-agent-composer' );
		}
		return $data;
	}

	private static function set_summary( array $set ): array {
		$set['entities'] = array_map( self::entity_summary( ... ), $set['entities'] );
		return self::entity_summary( $set );
	}

	private static function entity_summary( array $entity ): array {
		unset( $entity['payload'], $entity['modified_by'] );
		return $entity;
	}
}
