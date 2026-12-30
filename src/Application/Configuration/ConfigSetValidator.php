<?php

namespace SmartCloud\AgentComposer\Application\Configuration;

use SmartCloud\AgentComposer\Domain\Configuration\EntityType;
use SmartCloud\AgentComposer\Domain\Structure\StructureContract;
use SmartCloud\AgentComposer\Domain\Structure\StructureMigration;
use SmartCloud\AgentComposer\Infrastructure\Persistence\AuditTable;
use SmartCloud\AgentComposer\Infrastructure\Persistence\WordPressConfigurationRepository;
use SmartCloud\AgentComposer\Integration\Providers\ProviderRegistry;

final class ConfigSetValidator {
	public function __construct(
		private readonly WordPressConfigurationRepository $repository,
		private readonly ValidationReceiptService $receipts,
		private readonly ProviderRegistry $providers,
		private readonly AuditTable $audit
	) {}

	public function validate( string $config_set ): array {
		$entities = array_map( array( $this->repository, 'describe_entity' ), $this->repository->entities( $config_set ) );
		$errors   = array();
		$warnings = array();
		$by_type  = array();
		foreach ( $entities as $entity ) {
			$by_type[ $entity['type'] ][] = $entity;
			$this->assert_no_secrets( $entity['payload'], '', $errors, $entity['key'] );
		}

		if ( 1 !== count( $by_type[ EntityType::CONFIG_SET ] ?? array() ) ) {
			$errors[] = $this->issue( 'config-set-cardinality', 'Exactly one config-set manifest is required.' );
		}
		if ( 1 !== count( $by_type[ EntityType::SITE_CONTRACT ] ?? array() ) ) {
			$errors[] = $this->issue( 'site-contract-cardinality', 'Exactly one site contract is required.' );
		}
		if ( empty( $by_type[ EntityType::BLUEPRINT ] ) ) {
			$errors[] = $this->issue( 'blueprint-missing', 'At least one page blueprint is required.' );
		}

		$site_contract      = ( $by_type[ EntityType::SITE_CONTRACT ][0]['payload'] ?? array() );
		$site_contract      = is_array( $site_contract ) ? $site_contract : array();
		$design_policy      = is_array( $site_contract['design_policy'] ?? null ) ? $site_contract['design_policy'] : array();
		$structure_registry = StructureContract::normalize_registry( $design_policy['structure_contracts'] ?? array() );
		foreach ( $structure_registry['errors'] as $error ) {
			$errors[] = $this->issue( (string) $error['code'], (string) $error['message'], (string) $error['path'] );
		}
		$this->validate_synced_structural_patterns( $design_policy, $by_type[ EntityType::BLUEPRINT ] ?? array(), $errors );
		$migration_registry = StructureMigration::normalize_registry( $design_policy['structure_migrations'] ?? array() );
		foreach ( $migration_registry['errors'] as $error ) {
			$errors[] = $this->issue( (string) $error['code'], (string) $error['message'], (string) $error['path'] );
		}

		$page_types = array();
		foreach ( $by_type[ EntityType::BLUEPRINT ] ?? array() as $blueprint ) {
			$payload     = $blueprint['payload'];
			$page_type   = sanitize_key( (string) ( $payload['page_type'] ?? $blueprint['key'] ) );
			$excerpt     = sanitize_key( (string) ( $payload['excerpt_policy'] ?? $payload['excerpt'] ?? 'optional' ) );
			$mode        = (string) ( $payload['composition_mode'] ?? 'document' );
			if ( '' === $page_type || isset( $page_types[ $page_type ] ) ) {
				$errors[] = $this->issue( 'blueprint-page-type', 'Blueprint page types must be present and unique.', $blueprint['key'] );
			}
			$page_types[ $page_type ] = true;
			if ( ! in_array( $excerpt, array( 'required', 'optional', 'disabled' ), true ) ) {
				$errors[] = $this->issue( 'blueprint-excerpt-policy', 'Excerpt policy must be required, optional, or disabled.', $blueprint['key'] );
			}
			if ( ! in_array( $mode, array( 'document', 'structured-record' ), true ) ) {
				$errors[] = $this->issue( 'blueprint-composition-mode', 'Composition mode must be document or structured-record.', $blueprint['key'] );
			} elseif ( 'document' === $mode ) {
				if ( empty( $payload['allowed_patterns'] ) || empty( $payload['required_sequence'] ) || empty( $payload['allowed_blocks'] ) ) {
					$errors[] = $this->issue( 'document-composition-contract', 'Document Blueprints require allowed patterns, a required sequence, and allowed blocks.', $blueprint['key'] );
				}
			} elseif ( ! empty( $payload['allowed_patterns'] ) || ! empty( $payload['required_sequence'] ) || ! empty( $payload['allowed_blocks'] ) ) {
				$errors[] = $this->issue( 'structured-record-composition-contract', 'Structured-record Blueprints must not declare Gutenberg patterns, a required sequence, or body blocks.', $blueprint['key'] );
			}
			$this->validate_blueprint_constraints( $payload, (string) $blueprint['key'], $errors );
			$this->validate_target_template( $payload, (string) $blueprint['key'], $errors );
			$this->validate_structure_contract_reference( $payload, (string) $blueprint['key'], $mode, $structure_registry['value'], $errors );
		}
		$this->validate_admin_creation_policy(
			$design_policy,
			$by_type[ EntityType::BLUEPRINT ] ?? array(),
			$errors
		);
		$this->validate_structure_migration_targets(
			$migration_registry['value'],
			$by_type[ EntityType::BLUEPRINT ] ?? array(),
			$structure_registry['value'],
			$errors
		);

		$this->validate_language_policy(
			$site_contract,
			$by_type[ EntityType::BLUEPRINT ] ?? array(),
			$errors
		);
		$this->validate_rendered_preview_policy(
			$site_contract,
			$errors
		);
		$this->validate_mcp_security_policy( $site_contract, $errors );
		$this->validate_proposal_policy(
			$site_contract,
			$by_type[ EntityType::BLUEPRINT ] ?? array(),
			$errors
		);
		$this->validate_content_field_access(
			$site_contract,
			$by_type[ EntityType::BLUEPRINT ] ?? array(),
			$errors
		);
		$this->validate_content_taxonomy_access(
			$site_contract,
			$by_type[ EntityType::BLUEPRINT ] ?? array(),
			$errors
		);
		$this->validate_remote_media_policy(
			$site_contract,
			$errors
		);
		$this->validate_registered_block_contracts(
			$site_contract,
			$by_type[ EntityType::BLUEPRINT ] ?? array(),
			$errors
		);

		$profiles       = $this->providers->profiles();
		$provider_ids   = array_values( array_unique( array_map( static fn( array $profile ): string => (string) $profile['provider']['id'], $profiles ) ) );
		$required       = $this->required_providers( $by_type[ EntityType::PROVIDER_POLICY ] ?? array() );
		foreach ( $required as $provider_id ) {
			if ( ! in_array( $provider_id, $provider_ids, true ) ) {
				$errors[] = $this->issue( 'required-provider-unavailable', 'A required provider has no ready registered Ability profile.', $provider_id );
			}
		}
		if ( empty( $profiles ) ) {
			$warnings[] = $this->issue( 'provider-profile-empty', 'No optional provider profiles are currently available.' );
		}

		$valid       = empty( $errors );
		$config_hash = $this->repository->configuration_hash( $config_set );
		$receipt     = null;
		if ( $valid ) {
			$receipt = $this->receipts->issue( $config_set, $config_hash );
			$this->repository->set_lifecycle( $config_set, 'valid' );
			$set_post = $this->repository->find_by_type( EntityType::CONFIG_SET, $config_set )[0] ?? null;
			if ( $set_post instanceof \WP_Post ) {
				update_post_meta( $set_post->ID, '_smartcloud_composer_validation_receipt', $receipt['receipt'] );
				update_post_meta( $set_post->ID, '_smartcloud_composer_validation_checksum', $config_hash );
				update_post_meta( $set_post->ID, '_smartcloud_composer_validation_expires_gmt', $receipt['payload']['expires_gmt'] );
			}
		} else {
			$this->repository->set_lifecycle( $config_set, 'invalid' );
		}

		$result = array(
			'valid'           => $valid,
			'config_set'      => sanitize_key( $config_set ),
			'config_hash'     => $config_hash,
			'entity_count'    => count( $entities ),
			'page_type_count' => count( $page_types ),
			'provider_count'  => count( $provider_ids ),
			'errors'          => $errors,
			'warnings'        => $warnings,
			'receipt'         => $receipt['receipt'] ?? '',
			'expires_gmt'     => $receipt['payload']['expires_gmt'] ?? '',
		);
		$this->audit->record( 'config-set-validated', $valid ? 'success' : 'error', array( 'config_set' => $config_set, 'config_hash' => $config_hash, 'error_count' => count( $errors ), 'warning_count' => count( $warnings ) ) );
		return $result;
	}

	private function validate_structure_migration_targets( array $migrations, array $blueprints, array $contracts, array &$errors ): void {
		$by_page_type = array();
		foreach ( $blueprints as $blueprint ) {
			$payload   = is_array( $blueprint['payload'] ?? null ) ? $blueprint['payload'] : array();
			$page_type = sanitize_key( (string) ( $payload['page_type'] ?? $blueprint['key'] ?? '' ) );
			if ( '' !== $page_type ) {
				$by_page_type[ $page_type ] = $payload;
			}
		}
		foreach ( $migrations as $migration ) {
			$id        = (string) ( $migration['id'] ?? '' );
			$blueprint = $by_page_type[ (string) ( $migration['blueprint'] ?? '' ) ] ?? null;
			$path      = 'design_policy.structure_migrations.' . $id . '.to';
			if ( ! is_array( $blueprint ) ) {
				$errors[] = $this->issue( 'structure-migration-blueprint-not-found', 'A migration target Blueprint is not present in this Config Set.', $path );
				continue;
			}
			$target = (array) ( $migration['to'] ?? array() );
			if ( (int) ( $blueprint['schema_version'] ?? 1 ) !== (int) ( $target['blueprint_version'] ?? 0 ) ) {
				$errors[] = $this->issue( 'structure-migration-target-blueprint-mismatch', 'A migration target must be the exact Blueprint version in this Config Set.', $path . '.blueprint_version' );
			}
			$reference        = StructureContract::normalize_reference( $target['structure_contract'] ?? null, $path . '.structure_contract' );
			$active_reference = StructureContract::normalize_reference( $blueprint['structure_contract'] ?? null, 'blueprint:' . (string) ( $migration['blueprint'] ?? '' ) . '.structure_contract' );
			if ( ! $reference['valid'] || ! $active_reference['valid'] || $reference['value'] !== $active_reference['value'] ) {
				$errors[] = $this->issue( 'structure-migration-target-contract-mismatch', 'A migration target must be the exact Structure Contract referenced by its Blueprint.', $path . '.structure_contract' );
				continue;
			}
			$target_reference = $reference['value'];
			$contract         = $contracts[ (string) $target_reference['id'] ] ?? null;
			if ( ! is_array( $contract ) || (int) $contract['version'] !== (int) $target_reference['version'] ) {
				$errors[] = $this->issue( 'structure-migration-target-contract-missing', 'A migration target Structure Contract is not present at its exact version.', $path . '.structure_contract' );
			}
		}
	}

	private function required_providers( array $policies ): array {
		$required = array();
		foreach ( $policies as $policy ) {
			$payload = $policy['payload'];
			foreach ( (array) ( $payload['required_providers'] ?? array() ) as $provider_id ) {
				$required[] = sanitize_key( (string) $provider_id );
			}
			foreach ( (array) ( $payload['providers'] ?? array() ) as $provider ) {
				if ( is_array( $provider ) && ! empty( $provider['required'] ) ) {
					$required[] = sanitize_key( (string) ( $provider['id'] ?? '' ) );
				}
			}
		}
		return array_values( array_unique( array_filter( $required ) ) );
	}

	private function validate_structure_contract_reference( array $blueprint, string $blueprint_key, string $composition_mode, array $contracts, array &$errors ): void {
		if ( ! array_key_exists( 'structure_contract', $blueprint ) || null === $blueprint['structure_contract'] ) {
			return;
		}

		$path       = 'blueprint:' . $blueprint_key . '.structure_contract';
		if ( 'document' !== $composition_mode ) {
			$errors[] = $this->issue( 'structure-contract-document-required', 'A Gutenberg Structure Contract may be referenced only by a document Blueprint.', $path );
			return;
		}
		$normalized = StructureContract::normalize_reference( $blueprint['structure_contract'], $path );
		foreach ( $normalized['errors'] as $error ) {
			$errors[] = $this->issue( (string) $error['code'], (string) $error['message'], (string) $error['path'] );
		}
		if ( ! $normalized['valid'] ) {
			return;
		}

		$reference = $normalized['value'];
		$contract  = $contracts[ $reference['id'] ] ?? null;
		if ( ! is_array( $contract ) ) {
			$errors[] = $this->issue( 'structure-contract-not-found', 'The Blueprint references a Structure Contract that is not defined by the Site Contract.', $path . '.id' );
			return;
		}
		if ( $reference['version'] !== $contract['version'] ) {
			$errors[] = $this->issue( 'structure-contract-version-mismatch', 'The Blueprint Structure Contract version does not match the Site Contract definition.', $path . '.version' );
		}
		$enabled_patterns = array_values( array_map( 'strtolower', (array) ( $blueprint['synced_patterns'] ?? array() ) ) );
		foreach ( (array) ( $contract['nodes'] ?? array() ) as $node ) {
			if ( ! is_array( $node ) || 'slot' !== (string) ( $node['mode'] ?? '' ) ) {
				continue;
			}
			foreach ( (array) ( $node['allowed_patterns'] ?? array() ) as $pattern ) {
				if ( ! in_array( $pattern, $enabled_patterns, true ) ) {
					$errors[] = $this->issue( 'structure-slot-pattern-not-enabled', 'Every pattern allowed by a Structure Contract slot must be enabled by the Blueprint.', $path . '.slots.' . (string) ( $node['id'] ?? '' ) . '.allowed_patterns' );
				}
			}
		}
	}

	private function validate_content_field_access( array $site_contract, array $blueprints, array &$errors ): void {
		$policy = is_array( $site_contract['design_policy'] ?? null ) ? $site_contract['design_policy'] : array();
		$access = $policy['content_field_access'] ?? array();
		if ( null !== $access && ! is_array( $access ) ) {
			$errors[] = $this->issue( 'content-field-access-type', 'Content field access must be an object.', 'site-contract:design_policy.content_field_access' );
			return;
		}

		$targets = array();
		foreach ( $blueprints as $blueprint ) {
			$payload   = is_array( $blueprint['payload'] ?? null ) ? $blueprint['payload'] : array();
			$post_type = sanitize_key( (string) ( $payload['target_post_type'] ?? '' ) );
			if ( '' !== $post_type ) {
				$targets[ $post_type ] = true;
			}
		}

		foreach ( is_array( $access ) ? $access : array() as $post_type => $fields ) {
			$post_type = sanitize_key( (string) $post_type );
			$base_path = 'site-contract:design_policy.content_field_access.' . $post_type;
			if ( '' === $post_type || ! isset( $targets[ $post_type ] ) ) {
				$errors[] = $this->issue( 'content-field-blueprint-missing', 'Content field access requires a Blueprint targeting the same post type.', $base_path );
				continue;
			}
			if ( ! post_type_exists( $post_type ) || ! is_array( $fields ) ) {
				$errors[] = $this->issue( 'content-field-post-type-unavailable', 'Content field access targets an unavailable post type or invalid field map.', $base_path );
				continue;
			}
			$registered = get_registered_meta_keys( 'post', $post_type );
			foreach ( $fields as $meta_key => $rules ) {
				$meta_key   = (string) $meta_key;
				$field_path = $base_path . '.' . $meta_key;
				if ( '' === $meta_key || '_' === $meta_key[0] || ! preg_match( '/^[A-Za-z0-9][A-Za-z0-9_.:-]{0,254}$/', $meta_key ) ) {
					$errors[] = $this->issue( 'content-field-key-forbidden', 'Content field keys must be public, explicit, and syntactically safe.', $field_path );
					continue;
				}
				if ( ! is_array( $rules ) || ( empty( $rules['read'] ) && empty( $rules['write'] ) ) ) {
					$errors[] = $this->issue( 'content-field-rule-invalid', 'Each content field rule must enable read or write access.', $field_path );
					continue;
				}
				$registration = $registered[ $meta_key ] ?? null;
				if ( ! is_array( $registration ) ) {
					$errors[] = $this->issue( 'content-field-unregistered', 'An enabled content field is not registered for this post type.', $field_path );
					continue;
				}
				if ( empty( $registration['single'] ) || empty( $registration['show_in_rest'] ) ) {
					$errors[] = $this->issue( 'content-field-registration-unsafe', 'An enabled content field must be single-value and REST-visible.', $field_path );
				}
				if ( ! in_array( (string) ( $registration['type'] ?? '' ), array( 'string', 'integer', 'number', 'boolean', 'array', 'object' ), true ) ) {
					$errors[] = $this->issue( 'content-field-type-unsupported', 'An enabled content field uses an unsupported registered type.', $field_path );
				}
				if ( 'relation' === ( $rules['semantic_type'] ?? '' ) ) {
					$cardinality = (string) ( $rules['cardinality'] ?? 'many' );
					$registered_type = (string) ( $registration['type'] ?? '' );
					if ( ! in_array( $cardinality, array( 'one', 'many' ), true ) || ( 'one' === $cardinality ? 'integer' !== $registered_type : 'array' !== $registered_type ) ) {
						$errors[] = $this->issue( 'relation-cardinality-registration-mismatch', 'A relation cardinality must match its registered integer or array meta type.', $field_path );
					}
					$target_types = is_array( $rules['target_post_types'] ?? null ) ? $rules['target_post_types'] : array();
					if ( empty( $target_types ) ) {
						$errors[] = $this->issue( 'relation-target-types-missing', 'A relation field must declare at least one target post type.', $field_path );
					}
					foreach ( $target_types as $target_type ) {
						if ( ! post_type_exists( sanitize_key( (string) $target_type ) ) ) {
							$errors[] = $this->issue( 'relation-target-type-unavailable', 'A relation field targets an unavailable post type.', $field_path . '.target_post_types' );
						}
					}
				}
			}
		}
	}

	private function validate_content_taxonomy_access( array $site_contract, array $blueprints, array &$errors ): void {
		$policy = is_array( $site_contract['design_policy'] ?? null ) ? $site_contract['design_policy'] : array();
		$access = $policy['content_taxonomy_access'] ?? array();
		if ( null !== $access && ! is_array( $access ) ) {
			$errors[] = $this->issue( 'content-taxonomy-access-type', 'Content taxonomy access must be an object.', 'site-contract:design_policy.content_taxonomy_access' );
			return;
		}

		$targets = array();
		foreach ( $blueprints as $blueprint ) {
			$payload   = is_array( $blueprint['payload'] ?? null ) ? $blueprint['payload'] : array();
			$post_type = sanitize_key( (string) ( $payload['target_post_type'] ?? '' ) );
			if ( '' !== $post_type ) {
				$targets[ $post_type ] = true;
			}
		}

		foreach ( is_array( $access ) ? $access : array() as $post_type => $taxonomies ) {
			$post_type = sanitize_key( (string) $post_type );
			$base_path = 'site-contract:design_policy.content_taxonomy_access.' . $post_type;
			if ( '' === $post_type || ! isset( $targets[ $post_type ] ) ) {
				$errors[] = $this->issue( 'content-taxonomy-blueprint-missing', 'Content taxonomy access requires a Blueprint targeting the same post type.', $base_path );
				continue;
			}
			if ( ! post_type_exists( $post_type ) || ! is_array( $taxonomies ) ) {
				$errors[] = $this->issue( 'content-taxonomy-post-type-unavailable', 'Content taxonomy access targets an unavailable post type or invalid taxonomy map.', $base_path );
				continue;
			}

			foreach ( $taxonomies as $taxonomy => $rules ) {
				$taxonomy     = sanitize_key( (string) $taxonomy );
				$taxonomy_path = $base_path . '.' . $taxonomy;
				$object       = '' !== $taxonomy && function_exists( 'get_taxonomy' ) ? get_taxonomy( $taxonomy ) : false;
				if ( '' === $taxonomy || ! is_array( $rules ) || ! $object || ! is_object_in_taxonomy( $post_type, $taxonomy ) ) {
					$errors[] = $this->issue( 'content-taxonomy-unavailable', 'An enabled taxonomy must be registered for the selected post type.', $taxonomy_path );
					continue;
				}
				if ( ( empty( $object->public ) && empty( $object->publicly_queryable ) ) || empty( $object->show_ui ) || empty( $object->show_in_rest ) ) {
					$errors[] = $this->issue( 'content-taxonomy-registration-unsafe', 'An enabled taxonomy must be public, wp-admin-visible, and REST-visible.', $taxonomy_path );
				}
				foreach ( array( 'search', 'assign', 'create' ) as $flag ) {
					if ( array_key_exists( $flag, $rules ) && ! is_bool( $rules[ $flag ] ) ) {
						$errors[] = $this->issue( 'content-taxonomy-flag-invalid', 'Taxonomy search, assign, and create flags must be booleans.', $taxonomy_path . '.' . $flag );
					}
				}

				$search = true === ( $rules['search'] ?? false );
				$assign = true === ( $rules['assign'] ?? false );
				$create = true === ( $rules['create'] ?? false );
				if ( ! $search ) {
					$errors[] = $this->issue( 'content-taxonomy-search-required', 'Every enabled taxonomy policy must allow search.', $taxonomy_path . '.search' );
				}
				if ( $assign && ! $search ) {
					$errors[] = $this->issue( 'content-taxonomy-assign-dependency', 'Taxonomy assignment requires search access.', $taxonomy_path . '.assign' );
				}
				if ( $create && ( ! $assign || ! $search ) ) {
					$errors[] = $this->issue( 'content-taxonomy-create-dependency', 'Taxonomy creation requires assignment and search access.', $taxonomy_path . '.create' );
				}
				$assign_capability = (string) ( $object->cap->assign_terms ?? '' );
				if ( $assign && ( '' === $assign_capability || ! current_user_can( \SmartCloud\AgentComposer\Infrastructure\WordPress\Activation::CAP_ASSIGN_TERMS ) || ! current_user_can( $assign_capability ) ) ) {
					$errors[] = $this->issue( 'content-taxonomy-assign-capability-missing', 'The current user requires both the Composer taxonomy assignment capability and the taxonomy assignment capability.', $taxonomy_path . '.assign' );
				}
				if ( $create && ! current_user_can( \SmartCloud\AgentComposer\Infrastructure\WordPress\Activation::CAP_CREATE_TERMS ) ) {
					$errors[] = $this->issue( 'content-taxonomy-create-capability-missing', 'The current user lacks the dedicated Composer taxonomy creation capability.', $taxonomy_path . '.create' );
				}

				$maximum = $rules['maximum_items'] ?? 20;
				if ( ! is_int( $maximum ) || $maximum < 1 || $maximum > 100 ) {
					$errors[] = $this->issue( 'content-taxonomy-maximum-invalid', 'Taxonomy maximum_items must be an integer from 1 through 100.', $taxonomy_path . '.maximum_items' );
				}
				if ( ! in_array( (string) ( $rules['assignment_mode'] ?? 'replace' ), array( 'append', 'replace' ), true ) ) {
					$errors[] = $this->issue( 'content-taxonomy-assignment-mode-invalid', 'Taxonomy assignment mode must be append or replace.', $taxonomy_path . '.assignment_mode' );
				}

				$parent_policy = (string) ( $rules['creation_parent_policy'] ?? 'root-only' );
				$parent_slugs  = $rules['creation_parent_slugs'] ?? array();
				if ( ! in_array( $parent_policy, array( 'root-only', 'allowlist' ), true ) ) {
					$errors[] = $this->issue( 'content-taxonomy-parent-policy-invalid', 'Hierarchical taxonomy creation parent policy must be root-only or allowlist.', $taxonomy_path . '.creation_parent_policy' );
				}
				if ( ! is_array( $parent_slugs ) || array_is_list( $parent_slugs ) === false || count( $parent_slugs ) > 100 ) {
					$errors[] = $this->issue( 'content-taxonomy-parent-slugs-invalid', 'Taxonomy creation parent slugs must be a list.', $taxonomy_path . '.creation_parent_slugs' );
					continue;
				}
				foreach ( $parent_slugs as $index => $slug ) {
					if ( ! is_string( $slug ) || strlen( $slug ) > 200 || sanitize_title( $slug ) !== $slug || '' === $slug ) {
						$errors[] = $this->issue( 'content-taxonomy-parent-slug-invalid', 'Every taxonomy creation parent slug must be a durable WordPress term slug.', $taxonomy_path . '.creation_parent_slugs.' . $index );
					} elseif ( ! term_exists( $slug, $taxonomy ) ) {
						$errors[] = $this->issue( 'content-taxonomy-parent-term-unavailable', 'Every allowed taxonomy parent slug must resolve to an existing term.', $taxonomy_path . '.creation_parent_slugs.' . $index );
					}
				}
				if ( 'root-only' === $parent_policy && ! empty( $parent_slugs ) ) {
					$errors[] = $this->issue( 'content-taxonomy-root-parent-slugs-forbidden', 'Root-only taxonomy creation cannot declare parent slugs.', $taxonomy_path . '.creation_parent_slugs' );
				}
				if ( ! empty( $object->hierarchical ) && $create && 'allowlist' === $parent_policy && empty( $parent_slugs ) ) {
					$errors[] = $this->issue( 'content-taxonomy-parent-allowlist-empty', 'Allowlisted hierarchical creation requires at least one parent slug.', $taxonomy_path . '.creation_parent_slugs' );
				}
				if ( empty( $object->hierarchical ) && ( 'root-only' !== $parent_policy || ! empty( $parent_slugs ) ) ) {
					$errors[] = $this->issue( 'content-taxonomy-flat-parent-policy-invalid', 'Non-hierarchical taxonomies cannot declare creation parents.', $taxonomy_path . '.creation_parent_policy' );
				}
			}
		}
	}

	private function validate_remote_media_policy( array $site_contract, array &$errors ): void {
		$policy = is_array( $site_contract['design_policy'] ?? null ) ? $site_contract['design_policy'] : array();
		$media  = $policy['remote_media_ingest'] ?? array();
		if ( null !== $media && ! is_array( $media ) ) {
			$errors[] = $this->issue( 'remote-media-policy-type', 'Remote media ingestion policy must be an object.', 'site-contract:design_policy.remote_media_ingest' );
			return;
		}
		if ( ! is_array( $media ) || ( empty( $media['enabled'] ) && empty( $media['publisher_upload_enabled'] ) ) ) {
			return;
		}
		$hosts = (array) ( $media['allowed_hosts'] ?? array() );
		$mimes = (array) ( $media['allowed_mime_types'] ?? array() );
		if ( ! empty( $media['enabled'] ) && empty( $hosts ) ) {
			$errors[] = $this->issue( 'remote-media-hosts-missing', 'Enabled remote media ingestion requires at least one exact host.', 'site-contract:design_policy.remote_media_ingest.allowed_hosts' );
		}
		foreach ( ! empty( $media['enabled'] ) ? $hosts : array() as $host ) {
			if ( ! preg_match( '/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)(?:\.(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?))*$/', strtolower( trim( (string) $host ) ) ) ) {
				$errors[] = $this->issue( 'remote-media-host-invalid', 'Remote media hosts must be exact DNS names without schemes, paths, ports, or wildcards.', 'site-contract:design_policy.remote_media_ingest.allowed_hosts' );
			}
		}
		$allowed_mimes = array( 'image/jpeg', 'image/png', 'image/webp', 'image/avif', 'image/gif' );
		if ( empty( $mimes ) || array_diff( array_map( 'sanitize_mime_type', $mimes ), $allowed_mimes ) ) {
			$errors[] = $this->issue( 'remote-media-mime-invalid', 'Remote media MIME types must be selected from the supported raster image allowlist.', 'site-contract:design_policy.remote_media_ingest.allowed_mime_types' );
		}
		$max_bytes = $media['max_bytes'] ?? 12582912;
		if ( ! is_int( $max_bytes ) || $max_bytes < 1024 || $max_bytes > 26214400 ) {
			$errors[] = $this->issue( 'remote-media-size-invalid', 'Remote media max_bytes must be an integer from 1024 through 26214400.', 'site-contract:design_policy.remote_media_ingest.max_bytes' );
		}
	}

	private function validate_registered_block_contracts( array $site_contract, array $blueprints, array &$errors ): void {
		$policy     = is_array( $site_contract['design_policy'] ?? null ) ? $site_contract['design_policy'] : array();
		$extensions = is_array( $policy['block_extensions'] ?? null ) ? $policy['block_extensions'] : array();
		$contracts  = $extensions['registered_block_contracts'] ?? array();
		if ( null !== $contracts && ! is_array( $contracts ) ) {
			$errors[] = $this->issue( 'registered-block-contracts-type', 'Registered block contracts must be an object.', 'site-contract:design_policy.block_extensions.registered_block_contracts' );
			return;
		}

		$namespaces = array_values( array_filter( array_map( static fn( mixed $value ): string => sanitize_key( (string) $value ), (array) ( $extensions['allowed_plugin_namespaces'] ?? array() ) ) ) );
		$allowed    = array();
		foreach ( $blueprints as $blueprint ) {
			foreach ( (array) ( $blueprint['payload']['allowed_blocks'] ?? array() ) as $block_name ) {
				$allowed[ strtolower( trim( (string) $block_name ) ) ] = true;
			}
		}
		$registry = class_exists( '\\WP_Block_Type_Registry' ) ? \WP_Block_Type_Registry::get_instance() : null;
		foreach ( is_array( $contracts ) ? $contracts : array() as $block_name => $contract ) {
			$block_name = strtolower( trim( (string) $block_name ) );
			$path       = 'site-contract:design_policy.block_extensions.registered_block_contracts.' . $block_name;
			if ( ! preg_match( '#^[a-z0-9-]+/[a-z0-9-]+$#', $block_name ) || str_starts_with( $block_name, 'core/' ) || ! is_array( $contract ) ) {
				$errors[] = $this->issue( 'registered-block-contract-invalid', 'A registered block contract requires a non-core block name and object value.', $path );
				continue;
			}
			$namespace = strstr( $block_name, '/', true );
			if ( false === $namespace || ! in_array( $namespace, $namespaces, true ) ) {
				$errors[] = $this->issue( 'registered-block-namespace-not-allowed', 'A registered block contract requires an exact namespace opt-in.', $path );
			}
			if ( ! isset( $allowed[ $block_name ] ) ) {
				$errors[] = $this->issue( 'registered-block-blueprint-missing', 'A registered block contract must be selected by at least one Blueprint.', $path );
			}
			$block_type = is_object( $registry ) ? $registry->get_registered( $block_name ) : null;
			if ( ! is_object( $block_type ) ) {
				$errors[] = $this->issue( 'registered-block-unavailable', 'A contracted third-party block is not registered on this site.', $path );
				continue;
			}
			$rendering = (string) ( $contract['rendering'] ?? 'server' );
			$is_dynamic = method_exists( $block_type, 'is_dynamic' ) ? (bool) $block_type->is_dynamic() : ! empty( $block_type->render_callback );
			if ( 'server' === $rendering && ! $is_dynamic ) {
				$errors[] = $this->issue( 'registered-block-server-rendering-mismatch', 'A server-rendered contract requires a dynamic registered block.', $path );
			}
			$registered_attributes = is_array( $block_type->attributes ?? null ) ? $block_type->attributes : array();
			foreach ( (array) ( $contract['attributes'] ?? array() ) as $attribute => $schema ) {
				$attribute_path = $path . '.attributes.' . $attribute;
				if ( ! isset( $registered_attributes[ $attribute ] ) || ! is_array( $schema ) ) {
					$errors[] = $this->issue( 'registered-block-attribute-unavailable', 'A contracted attribute is absent from the registered block schema.', $attribute_path );
					continue;
				}
				$registered_type = $registered_attributes[ $attribute ]['type'] ?? '';
				$registered_types = is_array( $registered_type ) ? array_map( 'strval', $registered_type ) : array( (string) $registered_type );
				if ( '' !== (string) ( $schema['type'] ?? '' ) && ! in_array( (string) $schema['type'], $registered_types, true ) ) {
					$errors[] = $this->issue( 'registered-block-attribute-type-mismatch', 'A contracted attribute type differs from the registered block schema.', $attribute_path );
				}
			}
		}
	}

	private function validate_rendered_preview_policy( array $site_contract, array &$errors ): void {
		$policy = is_array( $site_contract['design_policy'] ?? null ) ? $site_contract['design_policy'] : array();
		if ( ! array_key_exists( 'rendered_preview_policy', $policy ) ) {
			return;
		}
		if ( ! in_array( $policy['rendered_preview_policy'], array( 'required', 'optional' ), true ) ) {
			$errors[] = $this->issue(
				'rendered-preview-policy-invalid',
				'Rendered preview policy must be required or optional.',
				'site-contract:design_policy.rendered_preview_policy'
			);
		}
	}

	private function validate_mcp_security_policy( array $site_contract, array &$errors ): void {
		$policy = is_array( $site_contract['design_policy'] ?? null ) ? $site_contract['design_policy'] : array();
		if ( ! array_key_exists( 'security', $site_contract ) && ! array_key_exists( 'security', $policy ) ) {
			return;
		}
		$security = $site_contract['security'] ?? $policy['security'];
		$path = array_key_exists( 'security', $site_contract ) ? 'site-contract:security' : 'site-contract:design_policy.security';
		if ( ! is_array( $security ) ) {
			$errors[] = $this->issue( 'mcp-security-policy-invalid', 'Security policy must be an object.', $path );
			return;
		}
		$mcp = $security['mcp'] ?? array();
		if ( ! is_array( $mcp ) ) {
			$errors[] = $this->issue( 'mcp-security-policy-invalid', 'MCP security policy must be an object.', $path . '.mcp' );
			return;
		}
		if ( array_key_exists( 'requireAuthentication', $mcp ) && ! is_bool( $mcp['requireAuthentication'] ) ) {
			$errors[] = $this->issue( 'mcp-authentication-requirement-invalid', 'MCP requireAuthentication must be a boolean.', $path . '.mcp.requireAuthentication' );
		}
	}

	private function validate_language_policy( array $site_contract, array $blueprints, array &$errors ): void {
		$policy      = is_array( $site_contract['design_policy'] ?? null ) ? $site_contract['design_policy'] : array();
		$language    = trim( (string) ( $policy['content_language'] ?? '' ) );
		$enforcement = (string) ( $policy['content_language_enforcement'] ?? 'advisory' );
		$localization = is_array( $policy['localization'] ?? null ) ? $policy['localization'] : array();
		$provider = (string) ( $localization['provider'] ?? 'auto' );
		if ( ! preg_match( '/^(?:auto|none|[a-z0-9][a-z0-9-]{0,63})$/', $provider ) ) {
			$errors[] = $this->issue( 'localization-provider-invalid', 'Localization provider must be auto, none, or a stable provider ID.', 'site-contract:design_policy.localization.provider' );
		}
		$allowed_languages = $localization['allowed_content_languages'] ?? ( '' !== $language ? array( $language ) : array() );
		if ( ! is_array( $allowed_languages ) || ! array_is_list( $allowed_languages ) || count( $allowed_languages ) > 50 ) {
			$errors[] = $this->issue( 'localization-languages-invalid', 'Localization allowed_content_languages must be a list of at most 50 BCP 47 tags or the wildcard.', 'site-contract:design_policy.localization.allowed_content_languages' );
			$allowed_languages = array();
		}
		foreach ( $allowed_languages as $index => $tag ) {
			if ( ! is_string( $tag ) || ( '*' !== $tag && ! preg_match( '/^[A-Za-z]{2,3}(?:-[A-Za-z0-9]{2,8})*$/', $tag ) ) ) {
				$errors[] = $this->issue( 'localization-language-invalid', 'Every agent-authorable language must be a bounded BCP 47 tag or the wildcard.', 'site-contract:design_policy.localization.allowed_content_languages.' . $index );
			}
		}
		$allowed_language_keys = array_map( static fn( mixed $tag ): string => is_string( $tag ) ? strtolower( $tag ) : '', $allowed_languages );
		if ( '' !== $language && ! in_array( '*', $allowed_language_keys, true ) && ! in_array( strtolower( $language ), $allowed_language_keys, true ) ) {
			$errors[] = $this->issue( 'localization-primary-language-missing', 'The primary content_language must also appear in the localization allowlist.', 'site-contract:design_policy.localization.allowed_content_languages' );
		}
		if ( '' !== $language && ! preg_match( '/^[A-Za-z]{2,3}(?:-[A-Za-z0-9]{2,8})*$/', $language ) ) {
			$errors[] = $this->issue( 'content-language-invalid', 'Site Contract content_language must be a bounded BCP 47 language tag.', 'site-contract:design_policy.content_language' );
		}
		if ( ! in_array( $enforcement, array( 'advisory', 'strict' ), true ) ) {
			$errors[] = $this->issue( 'content-language-enforcement-invalid', 'Content language enforcement must be advisory or strict.', 'site-contract:design_policy.content_language_enforcement' );
		}
		if ( 'strict' === $enforcement && '' === $language ) {
			$errors[] = $this->issue( 'strict-content-language-missing', 'Strict content-language enforcement requires content_language.', 'site-contract:design_policy.content_language' );
		}
		$signals = $policy['content_language_mismatch_signals'] ?? array();
		if ( ! is_array( $signals ) || array_is_list( $signals ) === false || count( $signals ) > 200 ) {
			$errors[] = $this->issue( 'content-language-signals-invalid', 'Content language mismatch signals must be a list of at most 200 terms.', 'site-contract:design_policy.content_language_mismatch_signals' );
		} else {
			foreach ( $signals as $index => $signal ) {
				if ( ! is_string( $signal ) || '' === trim( $signal ) || strlen( $signal ) > 64 ) {
					$errors[] = $this->issue( 'content-language-signal-invalid', 'Each content language mismatch signal must be a non-empty string no longer than 64 bytes.', 'site-contract:design_policy.content_language_mismatch_signals.' . $index );
				}
			}
		}
		foreach ( $blueprints as $blueprint ) {
			$payload = is_array( $blueprint['payload'] ?? null ) ? $blueprint['payload'] : array();
			$narrowed = trim( (string) ( $payload['content_language'] ?? '' ) );
			$blueprint_languages = $payload['allowed_content_languages'] ?? array();
			if ( ! is_array( $blueprint_languages ) || ! array_is_list( $blueprint_languages ) || count( $blueprint_languages ) > 50 ) {
				$errors[] = $this->issue( 'blueprint-localization-languages-invalid', 'Blueprint allowed_content_languages must be a list of at most 50 BCP 47 tags or the wildcard.', $blueprint['key'] . ':allowed_content_languages' );
				continue;
			}
			$effective_blueprint_languages = empty( $blueprint_languages ) && '' !== $narrowed ? array( $narrowed ) : $blueprint_languages;
			$blueprint_language_keys = array_map( static fn( mixed $tag ): string => is_string( $tag ) ? strtolower( $tag ) : '', $effective_blueprint_languages );
			foreach ( $effective_blueprint_languages as $index => $tag ) {
				$valid_tag = is_string( $tag ) && ( '*' === $tag || preg_match( '/^[A-Za-z]{2,3}(?:-[A-Za-z0-9]{2,8})*$/', $tag ) );
				$site_allows = in_array( '*', $allowed_language_keys, true ) || ( is_string( $tag ) && in_array( strtolower( $tag ), $allowed_language_keys, true ) );
				if ( ! $valid_tag || ! $site_allows ) {
					$errors[] = $this->issue( 'blueprint-localization-language-not-allowed', 'Every Blueprint language must be a Site Contract-approved BCP 47 tag.', $blueprint['key'] . ':allowed_content_languages.' . $index );
				}
			}
			if ( '' === $narrowed ) {
				continue;
			}
			if ( ! preg_match( '/^[A-Za-z]{2,3}(?:-[A-Za-z0-9]{2,8})*$/', $narrowed ) ) {
				$errors[] = $this->issue( 'blueprint-content-language-invalid', 'Blueprint content_language must be a bounded BCP 47 language tag.', $blueprint['key'] );
				continue;
			}
			if ( '' !== $language && ! in_array( '*', $allowed_language_keys, true ) && strtok( strtolower( $narrowed ), '-' ) !== strtok( strtolower( $language ), '-' ) ) {
				$errors[] = $this->issue( 'blueprint-content-language-conflict', 'A Blueprint may narrow but cannot override the Site Contract language.', $blueprint['key'] );
			}
			if ( ! in_array( '*', $blueprint_language_keys, true ) && ! in_array( strtolower( $narrowed ), $blueprint_language_keys, true ) ) {
				$errors[] = $this->issue( 'blueprint-primary-language-missing', 'Blueprint content_language must also appear in its effective language allowlist.', $blueprint['key'] . ':allowed_content_languages' );
			}
		}
	}

	private function validate_proposal_policy( array $site_contract, array $blueprints, array &$errors ): void {
		$policy = is_array( $site_contract['design_policy'] ?? null ) ? $site_contract['design_policy'] : array();
		$access = is_array( $policy['content_access'] ?? null ) ? $policy['content_access'] : array();
		foreach ( $blueprints as $blueprint ) {
			$payload = is_array( $blueprint['payload'] ?? null ) ? $blueprint['payload'] : array();
			$mode = (string) ( $payload['published_update_policy'] ?? 'disabled' );
			if ( ! in_array( $mode, array( 'disabled', 'proposal-only' ), true ) ) {
				$errors[] = $this->issue( 'blueprint-published-update-policy-invalid', 'Published update policy must be disabled or proposal-only.', $blueprint['key'] . ':published_update_policy' );
				continue;
			}
			$native_mode = (string) ( $payload['native_published_edit_policy'] ?? 'blocked' );
			if ( ! in_array( $native_mode, array( 'blocked', 'browser-editor' ), true )
				|| ( 'browser-editor' === $native_mode && 'proposal-only' !== $mode ) ) {
				$errors[] = $this->issue( 'blueprint-native-published-edit-policy-invalid', 'Native published editing must be blocked or explicitly enabled for a proposal-only Blueprint.', $blueprint['key'] . ':native_published_edit_policy' );
			}
			$revisions = $payload['native_pattern_revisions'] ?? array();
			if ( ! is_array( $revisions ) || ( ! empty( $revisions ) && array_is_list( $revisions ) ) || count( $revisions ) > 20 || ( ! empty( $revisions ) && 'browser-editor' !== $native_mode ) ) {
				$errors[] = $this->issue( 'blueprint-native-pattern-revisions-invalid', 'Native pattern revisions require a browser-editor Blueprint and a bounded pattern map.', $blueprint['key'] . ':native_pattern_revisions' );
			} else {
				foreach ( $revisions as $pattern => $history ) {
					if ( ! in_array( $pattern, (array) ( $payload['synced_patterns'] ?? array() ), true ) || ! is_array( $history ) || ! array_is_list( $history ) || empty( $history ) || count( $history ) > 12 ) {
						$errors[] = $this->issue( 'blueprint-native-pattern-history-invalid', 'Each native pattern history must name an enabled synced pattern and contain a bounded revision list.', $blueprint['key'] . ':native_pattern_revisions.' . $pattern );
						continue;
					}
					foreach ( $history as $revision ) {
						if ( ! is_array( $revision ) || array_diff( array_keys( $revision ), array( 'from_version', 'from_hash' ) )
							|| ! is_int( $revision['from_version'] ?? null ) || (int) $revision['from_version'] < 1
							|| ! preg_match( '/^sha256:[a-f0-9]{64}$/', (string) ( $revision['from_hash'] ?? '' ) ) ) {
							$errors[] = $this->issue( 'blueprint-native-pattern-revision-invalid', 'A native pattern revision requires an exact historical version and SHA-256 hash.', $blueprint['key'] . ':native_pattern_revisions.' . $pattern );
						}
					}
				}
			}
			$post_type = sanitize_key( (string) ( $payload['target_post_type'] ?? '' ) );
			if ( 'proposal-only' === $mode && empty( $access[ $post_type ]['propose_updates'] ) ) {
				$errors[] = $this->issue( 'proposal-site-gate-missing', 'A proposal-enabled Blueprint also requires propose_updates for its post type in the Site Contract.', $blueprint['key'] . ':published_update_policy' );
			}
		}
	}

	private function validate_admin_creation_policy( array $design_policy, array $blueprints, array &$errors ): void {
		$rules = $design_policy['admin_creation'] ?? array();
		if ( ! is_array( $rules ) || ( ! empty( $rules ) && array_is_list( $rules ) ) ) {
			$errors[] = $this->issue( 'admin-creation-policy-invalid', 'WP-admin creation policy must be an object keyed by WordPress post type.', 'site-contract:design_policy.admin_creation' );
			return;
		}

		$targets = array();
		foreach ( $blueprints as $blueprint ) {
			$payload   = is_array( $blueprint['payload'] ?? null ) ? $blueprint['payload'] : array();
			$page_type = sanitize_key( (string) ( $payload['page_type'] ?? $blueprint['key'] ?? '' ) );
			$post_type = sanitize_key( (string) ( $payload['target_post_type'] ?? '' ) );
			if ( '' !== $page_type && '' !== $post_type ) {
				$targets[ $page_type ] = $post_type;
			}
		}

		foreach ( $rules as $raw_post_type => $rule ) {
			$post_type = sanitize_key( (string) $raw_post_type );
			$path      = 'site-contract:design_policy.admin_creation.' . $post_type;
			if ( '' === $post_type || $post_type !== (string) $raw_post_type || ! is_array( $rule ) || array_is_list( $rule ) ) {
				$errors[] = $this->issue( 'admin-creation-rule-invalid', 'Every WP-admin creation rule must use a valid post-type key and object value.', $path );
				continue;
			}
			$unknown = array_diff( array_keys( $rule ), array( 'mode', 'default_page_type' ) );
			if ( ! empty( $unknown ) ) {
				$errors[] = $this->issue( 'admin-creation-rule-property-unknown', 'WP-admin creation rules accept only mode and default_page_type.', $path );
			}
			$mode = (string) ( $rule['mode'] ?? 'off' );
			if ( ! in_array( $mode, array( 'off', 'optional', 'required' ), true ) ) {
				$errors[] = $this->issue( 'admin-creation-mode-invalid', 'WP-admin creation mode must be off, optional, or required.', $path . '.mode' );
			}
			$page_type = sanitize_key( (string) ( $rule['default_page_type'] ?? '' ) );
			if ( 'off' === $mode && '' === $page_type ) {
				continue;
			}
			if ( '' === $page_type || ! isset( $targets[ $page_type ] ) ) {
				$errors[] = $this->issue( 'admin-creation-blueprint-missing', 'A governed WP-admin creation rule must reference an existing default Blueprint.', $path . '.default_page_type' );
				continue;
			}
			if ( $post_type !== $targets[ $page_type ] ) {
				$errors[] = $this->issue( 'admin-creation-blueprint-mismatch', 'The default Blueprint must target the same WordPress post type as its WP-admin creation rule.', $path . '.default_page_type' );
			}
		}
	}

	private function validate_target_template( array $blueprint, string $entity, array &$errors ): void {
		if ( ! array_key_exists( 'target_template', $blueprint ) ) {
			return;
		}
		$template = $blueprint['target_template'];
		$path     = $entity . ':target_template';
		if ( ! is_array( $template ) ) {
			$errors[] = $this->issue( 'blueprint-target-template-invalid', 'Blueprint target_template must be an object.', $path );
			return;
		}

		$has_slug = array_key_exists( 'slug', $template );
		$has_file = array_key_exists( 'file', $template );
		if ( $has_slug === $has_file ) {
			$errors[] = $this->issue( 'blueprint-target-template-exclusive', 'Blueprint target_template must define exactly one slug or hierarchy file.', $path );
			return;
		}

		if ( $has_slug ) {
			$slug = trim( (string) $template['slug'] );
			if ( ! preg_match( '/^[a-z0-9][a-z0-9_-]{0,199}$/', $slug ) ) {
				$errors[] = $this->issue( 'blueprint-target-template-slug-invalid', 'Blueprint target_template slug is invalid.', $path . '.slug' );
			}
			return;
		}

		$file = trim( str_replace( '\\', '/', (string) $template['file'] ) );
		if ( ! preg_match( '#^templates/[a-z0-9][a-z0-9_-]{0,199}\.html$#', $file ) ) {
			$errors[] = $this->issue( 'blueprint-target-template-file-invalid', 'Blueprint hierarchy template file is invalid.', $path . '.file' );
		}
	}

	private function validate_blueprint_constraints( array $blueprint, string $entity, array &$errors ): void {
		$constraints = $blueprint['constraints'] ?? array();
		if ( ! is_array( $constraints ) ) {
			$errors[] = $this->issue( 'blueprint-constraints-type', 'Blueprint constraints must be an object.', $entity . ':constraints' );
			return;
		}

		foreach ( array( 'exactly_one_h1', 'inline_css', 'custom_html', 'shortcodes', 'external_embeds', 'theme_presets_only' ) as $key ) {
			if ( array_key_exists( $key, $constraints ) && ! is_bool( $constraints[ $key ] ) ) {
				$errors[] = $this->issue( 'blueprint-constraint-boolean', 'Blueprint boolean constraints must use true or false.', $entity . ':constraints.' . $key );
			}
		}
		if ( true === ( $constraints['custom_html'] ?? false ) ) {
			$errors[] = $this->issue( 'blueprint-custom-html-forbidden', 'Custom HTML cannot be enabled by a Blueprint.', $entity . ':constraints.custom_html' );
		}
		if (
			array_key_exists( 'maximum_words', $constraints )
			&& ( ! is_int( $constraints['maximum_words'] ) || $constraints['maximum_words'] < 1 )
		) {
			$errors[] = $this->issue( 'blueprint-maximum-words', 'Blueprint maximum_words must be a positive integer.', $entity . ':constraints.maximum_words' );
		}
		if ( in_array( 'core/html', (array) ( $blueprint['allowed_blocks'] ?? array() ), true ) ) {
			$errors[] = $this->issue( 'blueprint-custom-html-block-forbidden', 'Custom HTML blocks cannot be enabled by a Blueprint.', $entity . ':allowed_blocks' );
		}
	}

	private function validate_synced_structural_patterns( array $policy, array $blueprints, array &$errors ): void {
		$registry = $policy['synced_structural_patterns'] ?? array();
		if ( ! is_array( $registry ) || ( ! empty( $registry ) && array_is_list( $registry ) ) || count( $registry ) > 100 ) {
			$errors[] = $this->issue( 'synced-pattern-registry-invalid', 'Synced structural patterns must be a bounded object.', 'site-contract:design_policy.synced_structural_patterns' );
			return;
		}
		foreach ( $registry as $pattern => $definition ) {
			$path = 'site-contract:design_policy.synced_structural_patterns.' . $pattern;
			if ( ! preg_match( '#^[a-z0-9-]+/[a-z0-9-]+$#', (string) $pattern ) || ! is_array( $definition ) ) {
				$errors[] = $this->issue( 'synced-pattern-contract-invalid', 'Every synced pattern requires a namespaced key and object contract.', $path );
				continue;
			}
			if ( ! is_int( $definition['version'] ?? null ) || (int) $definition['version'] < 1 ) {
				$errors[] = $this->issue( 'synced-pattern-version-invalid', 'Synced pattern versions must be positive integers.', $path . '.version' );
			}
			$post_name = (string) ( $definition['post_name'] ?? '' );
			if ( '' === $post_name || sanitize_title( $post_name ) !== $post_name ) {
				$errors[] = $this->issue( 'synced-pattern-post-name-invalid', 'A synced pattern requires an exact durable wp_block post_name.', $path . '.post_name' );
			}
			$content_hash = strtolower( trim( (string) ( $definition['content_hash'] ?? '' ) ) );
			if ( '' !== $content_hash && 1 !== preg_match( '/^sha256:[a-f0-9]{64}$/', $content_hash ) ) {
				$errors[] = $this->issue( 'synced-pattern-content-hash-invalid', 'A synced pattern content_hash must be a sha256-prefixed lowercase digest.', $path . '.content_hash' );
			}
			$overrides = $definition['overrides'] ?? array();
			if ( ! is_array( $overrides ) || array_is_list( $overrides ) || empty( $overrides ) || count( $overrides ) > 100 ) {
				$errors[] = $this->issue( 'synced-pattern-overrides-invalid', 'A synced pattern requires a bounded semantic override registry.', $path . '.overrides' );
				continue;
			}
			if ( array_diff( array_keys( $definition ), array( 'version', 'post_name', 'content_hash', 'overrides' ) ) ) {
				$errors[] = $this->issue( 'synced-pattern-contract-property-invalid', 'A synced pattern contract contains an unsupported property.', $path );
			}
			foreach ( $overrides as $field_id => $field ) {
				$field_path = $path . '.overrides.' . $field_id;
				if ( ! preg_match( '/^[a-z][a-z0-9._-]{0,127}$/', (string) $field_id ) || ! is_array( $field ) || array_is_list( $field ) ) {
					$errors[] = $this->issue( 'synced-pattern-override-invalid', 'Every Pattern Override requires a stable semantic field ID and object definition.', $field_path );
					continue;
				}
				$attributes = $field['attributes'] ?? array();
				if ( ! preg_match( '#^[a-z0-9-]+/[a-z0-9-]+$#', (string) ( $field['block'] ?? '' ) )
					|| ! is_array( $attributes ) || ! array_is_list( $attributes ) || empty( $attributes ) || count( $attributes ) > 20 || count( array_filter( $attributes, 'is_string' ) ) !== count( $attributes )
					|| ! in_array( (string) ( $field['type'] ?? '' ), array( 'string', 'richtext', 'url', 'media', 'boolean', 'integer', 'number' ), true )
					|| ! is_bool( $field['required'] ?? null ) ) {
					$errors[] = $this->issue( 'synced-pattern-override-invalid', 'A Pattern Override requires one block, approved attributes, semantic type, and explicit required flag.', $field_path );
					continue;
				}
				if ( array_diff( array_keys( $field ), array( 'block', 'attributes', 'type', 'required' ) ) || count( array_unique( $attributes ) ) !== count( $attributes ) ) {
					$errors[] = $this->issue( 'synced-pattern-override-property-invalid', 'A Pattern Override contains unsupported or duplicate properties.', $field_path );
				}
				foreach ( $attributes as $attribute ) {
					if ( ! is_string( $attribute ) || ! preg_match( '/^[A-Za-z][A-Za-z0-9_-]{0,127}$/', $attribute ) || in_array( $attribute, array( 'metadata', 'lock', 'templateLock' ), true ) ) {
						$errors[] = $this->issue( 'synced-pattern-override-attribute-invalid', 'Pattern Override attributes must be safe block attribute names.', $field_path . '.attributes' );
					}
				}
			}
		}
		foreach ( $blueprints as $blueprint ) {
			$payload = is_array( $blueprint['payload'] ?? null ) ? $blueprint['payload'] : array();
			$allowed = (array) ( $payload['allowed_patterns'] ?? array() );
			$rule = $payload['unmarked_group_pattern'] ?? null;
			if ( null !== $rule && ( ! is_array( $rule ) || array_diff( array_keys( $rule ), array( 'pattern', 'class', 'children' ) )
				|| ! is_string( $rule['pattern'] ?? null ) || ! in_array( $rule['pattern'], $allowed, true )
				|| array( $rule['pattern'] ) !== ( $payload['required_sequence'] ?? null )
				|| ! is_string( $rule['class'] ?? null ) || ! preg_match( '/^[a-z][a-z0-9_-]{0,80}$/D', $rule['class'] )
				|| ! is_array( $rule['children'] ?? null ) || ! array_is_list( $rule['children'] ) || count( $rule['children'] ) > 100
				|| array( 'h1', 'p' ) !== array_slice( $rule['children'], 0, 2 )
				|| array_filter( array_slice( $rule['children'], 2 ), static fn( $item ) => ! in_array( $item, array( 'h2', 'h3', 'h4', 'h5', 'h6', 'p' ), true ) ) ) ) {
				$errors[] = $this->issue( 'blueprint-unmarked-group-invalid', 'An unmarked document needs one required pattern, a group class and an exact heading and paragraph sequence.', $blueprint['key'] );
			}
			$pairs = $payload['compatible_pattern_revisions'] ?? array();
			if ( ! is_array( $pairs ) || count( $pairs ) > 20 ) {
				$errors[] = $this->issue( 'blueprint-compatible-revisions-invalid', 'Compatible revisions must be a bounded map.', $blueprint['key'] );
				$pairs = array();
			}
			foreach ( $pairs as $pattern => $pair ) {
				if ( ! is_array( $pair ) || array_diff( array_keys( $pair ), array( 'from_version', 'from_hash', 'to_hash' ) )
					|| ! in_array( $pattern, (array) ( $payload['synced_patterns'] ?? array() ), true )
					|| ! is_int( $pair['from_version'] ?? null ) || $pair['from_version'] < 1 || $pair['from_version'] >= ( $registry[ $pattern ]['version'] ?? 0 )
					|| ! is_string( $pair['from_hash'] ?? null ) || ! preg_match( '/^sha256:[a-f0-9]{64}$/D', $pair['from_hash'] )
					|| ! is_string( $pair['to_hash'] ?? null ) || ! preg_match( '/^sha256:[a-f0-9]{64}$/D', $pair['to_hash'] )
					|| $pair['to_hash'] !== ( $registry[ $pattern ]['content_hash'] ?? null ) ) {
					$errors[] = $this->issue( 'blueprint-compatible-revision-invalid', 'An earlier reference must be bound to the exact current synced pattern.', $blueprint['key'] . ':' . $pattern );
				}
			}
			foreach ( (array) ( $payload['synced_patterns'] ?? array() ) as $pattern ) {
				if ( ! isset( $registry[ $pattern ] ) || ! in_array( $pattern, $allowed, true ) ) {
					$errors[] = $this->issue( 'blueprint-synced-pattern-invalid', 'A Blueprint synced pattern must be both allowed and declared by the Site Contract.', (string) $blueprint['key'] . ':synced_patterns' );
				}
			}
		}
	}

	private function assert_no_secrets( mixed $value, string $key, array &$errors, string $entity ): void {
		if ( preg_match( '/(?:secret|password|credential|api[_-]?key|authorization|access[_-]?token|refresh[_-]?token|id[_-]?token|bearer[_-]?token)/i', $key ) ) {
			$errors[] = $this->issue( 'portable-secret-forbidden', 'Portable configuration cannot contain secret-like keys.', $entity . ':' . $key );
			return;
		}
		if ( is_array( $value ) ) {
			foreach ( $value as $child_key => $child ) {
				$this->assert_no_secrets( $child, (string) $child_key, $errors, $entity );
			}
		}
	}

	private function issue( string $code, string $message, string $path = '' ): array {
		return array( 'code' => $code, 'message' => $message, 'path' => $path );
	}
}
