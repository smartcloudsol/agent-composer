<?php

namespace SmartCloud\AgentComposer\Security;

use SmartCloud\AgentComposer\Infrastructure\Persistence\AuditTable;

/** Review of an exact change prepared by an enabled product ability. */
final class ConfigurationReview {
	public static function can_request( string $permission ): bool {
		$actor = ActorIdentity::context();
		return $actor && 'cognito' === $actor->source()
			&& in_array( $actor->mode(), array( 'PROTECTED', 'PROTECTED_REQUIRED' ), true )
			&& in_array( 'composer.site.build', $actor->scopes(), true )
			&& true === $actor->allows_operation( $permission );
	}

	public static function request( string $action, string $permission, array $candidate, array $review_lines ): array|\WP_Error {
		if ( ! self::can_request( $permission ) ) {
			return new \WP_Error( 'configuration_review_forbidden', __( 'Configuration proposal access is required.', 'smartcloud-agent-composer' ) );
		}
		// Bound storage to one outstanding review per site, product and actor.
		$actor = ActorIdentity::context();
		$slot = substr( hash_hmac( 'sha256', $action . ':' . $actor->principal_id(), wp_salt( 'nonce' ) ), 0, 32 );
		$token = $slot . bin2hex( random_bytes( 16 ) );
		if ( ! set_transient( self::key( $action, $slot ), array(
			'token' => $token, 'candidate' => $candidate, 'lines' => $review_lines,
		), 30 * MINUTE_IN_SECONDS ) ) {
			return new \WP_Error( 'configuration_review_unavailable', __( 'The configuration review could not be saved.', 'smartcloud-agent-composer' ) );
		}
		self::audit( $action, $token, 'requested' );
		return array( 'status' => 'awaiting_wordpress_approval', 'review_url' => add_query_arg(
			array( 'action' => $action, 'review' => $token ), admin_url( 'admin-post.php' )
		), 'review_id' => hash( 'sha256', $token ), 'changes' => $review_lines );
	}

	public static function register( string $action, string $title, string $button, callable $apply ): void {
		add_action( 'admin_post_nopriv_' . $action, static function () use ( $action ): void {
			$token = self::review_token( INPUT_GET );
			if ( 'GET' !== sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ?? '' ) ) || null === $token ) {
				wp_die( esc_html__( 'Sign in to review this configuration change.', 'smartcloud-agent-composer' ), '', array( 'response' => 403 ) );
			}
			wp_safe_redirect( wp_login_url( add_query_arg( array( 'action' => $action, 'review' => $token ), admin_url( 'admin-post.php' ) ) ) );
			exit;
		} );
		add_action( 'admin_post_' . $action, static function () use ( $action, $title, $button, $apply ): void {
			if ( ! current_user_can( 'manage_options' ) ) {
				wp_die( esc_html__( 'WordPress administrator access is required.', 'smartcloud-agent-composer' ), '', array( 'response' => 403 ) );
			}
			$method = sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ?? '' ) );
			if ( ! in_array( $method, array( 'GET', 'POST' ), true ) ) {
				wp_die( esc_html__( 'Unsupported configuration review request.', 'smartcloud-agent-composer' ), '', array( 'response' => 405 ) );
			}
			$is_post = 'POST' === $method;
			$token = self::review_token( $is_post ? INPUT_POST : INPUT_GET );
			if ( null === $token ) {
				wp_die( esc_html__( 'Invalid configuration review.', 'smartcloud-agent-composer' ), '', array( 'response' => 400 ) );
			}
			nocache_headers();
			header( 'Referrer-Policy: no-referrer' );
			$receipt_key = 'wpsuite_config_receipt_' . hash( 'sha256', $action . ':' . $token );
			if ( get_transient( $receipt_key ) ) {
				wp_die( esc_html__( 'The reviewed configuration was saved.', 'smartcloud-agent-composer' ), esc_html( $title ), array( 'response' => 200 ) );
			}
			$key = self::key( $action, substr( $token, 0, 32 ) );
			$review = get_transient( $key );
			if ( ! is_array( $review ) || ! hash_equals( $review['token'], $token ) ) {
				wp_die( esc_html__( 'This review expired, was replaced, or has already been applied.', 'smartcloud-agent-composer' ), '', array( 'response' => 409 ) );
			}
			if ( $is_post ) {
				check_admin_referer( $action . ':' . $token );
				$result = $apply( $review['candidate'] );
				if ( is_wp_error( $result ) ) {
					self::audit( $action, $token, 'failed', $result->get_error_code() );
					wp_die( esc_html( $result->get_error_message() ), '', array( 'response' => (int) ( $result->get_error_data()['status'] ?? 409 ) ) );
				}
				// The product checks its revision even if two approvals arrive before the receipt.
				set_transient( $receipt_key, array( 'at' => time(), 'by' => get_current_user_id() ), DAY_IN_SECONDS );
				self::audit( $action, $token, 'applied' );
				wp_die( esc_html__( 'The reviewed configuration was saved.', 'smartcloud-agent-composer' ), esc_html( $title ), array( 'response' => 200 ) );
			}
			$items = implode( '', array_map( static fn ( string $line ): string => '<li>' . esc_html( $line ) . '</li>', $review['lines'] ) );
			$form = '<h1>' . esc_html( $title ) . '</h1><p>' . esc_html( get_bloginfo( 'name' ) ) . '</p><ul>' . $items . '</ul>'
				. '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">'
				. '<input type="hidden" name="action" value="' . esc_attr( $action ) . '">'
				. '<input type="hidden" name="review" value="' . esc_attr( $token ) . '">'
				. wp_nonce_field( $action . ':' . $token, '_wpnonce', false, false )
				. '<button type="submit" class="button button-primary">' . esc_html( $button ) . '</button></form>';
			wp_die( $form, esc_html( $title ), array( 'response' => 200 ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- All dynamic form values are escaped above.
		} );
	}

	private static function review_token( int $source ): ?string {
		$token = filter_input( $source, 'review', FILTER_VALIDATE_REGEXP, array( 'options' => array( 'regexp' => '/^[a-f0-9]{64}$/D' ) ) );
		return is_string( $token ) ? $token : null;
	}

	private static function key( string $action, string $slot ): string {
		return 'wpsuite_config_review_' . substr( hash( 'sha256', $action . ':' . $slot ), 0, 40 );
	}

	private static function audit( string $action, string $token, string $outcome, string $code = '' ): void {
		try {
			( new AuditTable() )->record( 'mcp-configuration-review', $outcome, array(
				'operation' => $action, 'review_id' => hash( 'sha256', $token ), 'error_code' => $code,
			) );
		} catch ( \Throwable $error ) {
			do_action( 'smartcloud_composer_configuration_review_audit_failed', $action, $outcome );
		}
	}
}
