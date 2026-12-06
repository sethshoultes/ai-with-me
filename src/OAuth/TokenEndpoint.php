<?php
/**
 * The token endpoint (RFC 6749 section 3.2) and the revocation endpoint (RFC 7009).
 *
 * @package AIWithMe
 */

namespace AIWithMe\OAuth;

use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

defined( 'ABSPATH' ) || exit;

final class TokenEndpoint {

	public const GRANT_TYPES = Metadata::GRANT_TYPES;

	/** POST /token. */
	public static function handle( WP_REST_Request $request ): WP_REST_Response {
		$p = self::params( $request );
		if ( is_wp_error( $p ) ) {
			return self::error( $p );
		}
		$client = self::client( $p );
		if ( is_wp_error( $client ) ) {
			return self::error( $client );
		}
		// A resource we do not serve, with or without a trailing slash, is refused before any code is redeemed.
		if ( isset( $p['resource'] ) && untrailingslashit( Metadata::resource_url() ) !== untrailingslashit( $p['resource'] ) ) {
			return self::error( new WP_Error( 'invalid_target', __( 'The resource is not this site\'s MCP server.', 'ai-with-me' ), array( 'status' => 400 ) ) );
		}

		$type = $p['grant_type'] ?? null;
		if ( null === $type ) {
			return self::error( self::invalid_request( __( 'grant_type is required.', 'ai-with-me' ) ) );
		}
		if ( 'authorization_code' === $type ) {
			$reply = self::exchange( $p, $client['client_id'] );
		} elseif ( 'refresh_token' === $type ) {
			$reply = isset( $p['refresh_token'] )
				? Tokens::refresh( $p['refresh_token'], $client['client_id'] )
				: self::invalid_request( __( 'refresh_token is required.', 'ai-with-me' ) );
		} else {
			$reply = new WP_Error( 'unsupported_grant_type', __( 'Only authorization_code and refresh_token are supported.', 'ai-with-me' ), array( 'status' => 400 ) );
		}
		return is_wp_error( $reply ) ? self::error( $reply ) : new WP_REST_Response( $reply, 200 );
	}

	/** POST /revoke. 200 for any token, known or not (RFC 7009 section 2.2); 500 when its grant could not be revoked. */
	public static function revoke( WP_REST_Request $request ): WP_REST_Response {
		$p = self::params( $request );
		if ( is_wp_error( $p ) ) {
			return self::error( $p );
		}
		$client = self::client( $p );
		if ( is_wp_error( $client ) ) {
			return self::error( $client );
		}
		if ( ! isset( $p['token'] ) ) {
			return self::error( self::invalid_request( __( 'token is required.', 'ai-with-me' ) ) );
		}
		$revoked = Tokens::revoke_token( $p['token'], $client['client_id'] );
		return is_wp_error( $revoked ) ? self::error( $revoked ) : new WP_REST_Response( null, 200 );
	}

	/**
	 * Redeems a code for a new grant and its first pair.
	 *
	 * @param array<string,string> $p Request parameters.
	 */
	private static function exchange( array $p, string $client_id ): array|WP_Error {
		foreach ( array( 'code', 'redirect_uri', 'code_verifier' ) as $field ) {
			if ( ! isset( $p[ $field ] ) ) {
				/* translators: %s: parameter name. */
				return self::invalid_request( sprintf( __( '%s is required.', 'ai-with-me' ), $field ) );
			}
		}
		$code = AuthCodes::redeem( $p['code'], $client_id, $p['redirect_uri'], $p['code_verifier'], $p['resource'] ?? null );
		if ( is_wp_error( $code ) ) {
			return $code;
		}
		$grant = Tokens::create_grant( $client_id, $code['user_id'], $code['abilities'], $code['role'], $code['memory_levels'] );
		if ( 0 === $grant ) {
			return new WP_Error( 'server_error', __( 'The connection could not be saved.', 'ai-with-me' ), array( 'status' => 500 ) );
		}
		// redeem() checked the code against its user; checked again now the grant exists, so a change that landed in
		// between cannot leave it live. Another request's change clears only its own cache, so drop this request's copy.
		clean_user_cache( $code['user_id'] );
		if ( ! get_userdata( $code['user_id'] ) || Tokens::revoked_since( $code['user_id'], $code['issued_at'] ) ) {
			return Tokens::revoke_grant( $grant ) ? AuthCodes::invalid() : Tokens::revoke_failed();
		}
		$spent = AuthCodes::spent( $p['code'], $grant );
		if ( is_wp_error( $spent ) ) {
			return $spent;
		}
		$pair = Tokens::issue_pair( $grant, null );
		// A grant with no tokens would sit on the connections screen as a connection that never worked.
		if ( is_wp_error( $pair ) && ! Tokens::revoke_grant( $grant ) ) {
			error_log( 'AI With Me: internal error: a connection whose tokens could not be saved could not be revoked.' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		}
		return $pair;
	}

	/** The form parameters, every one a string. */
	private static function params( WP_REST_Request $request ): array|WP_Error {
		$p = $request->get_body_params();
		foreach ( $p as $value ) {
			if ( ! is_string( $value ) ) {
				return self::invalid_request( __( 'Every parameter must be a single string.', 'ai-with-me' ) );
			}
		}
		return $p;
	}

	/**
	 * The authenticated client: the stored row, never a metadata fetch. A client_secret_post client must send its
	 * secret; a wrong one is counted per client and address, and only wrong ones are ever limited.
	 *
	 * @param array<string,string> $p Request parameters.
	 */
	private static function client( array $p ): array|WP_Error {
		$client = isset( $p['client_id'] ) ? Clients::find( $p['client_id'] ) : null;
		if ( null === $client ) {
			return self::invalid_client();
		}
		if ( 'client_secret_post' !== $client['auth_method'] ) {
			return $client;
		}
		if ( null !== $client['secret_hash'] && hash_equals( $client['secret_hash'], hash( 'sha256', $p['client_secret'] ?? '' ) ) ) {
			return $client;
		}
		// The secret is always compared first, so the right one is never refused. The limit only slows a noisy caller
		// sending wrong ones; it is not what stops guessing, since a 40-character random secret cannot be guessed.
		list( $max, $window ) = RateLimit::LIMITS['secret_fail'];
		if ( RateLimit::record( 'secret_fail', $client['client_id'] . '|' . RateLimit::bucket( RateLimit::client_ip() ), $window ) > $max ) {
			return new WP_Error(
				'too_many_requests',
				__( 'Too many wrong secrets for this client. Try again later.', 'ai-with-me' ),
				array(
					'status'      => 429,
					'retry_after' => $window - time() % $window,
				)
			);
		}
		return self::invalid_client();
	}

	private static function invalid_client(): WP_Error {
		return new WP_Error( 'invalid_client', __( 'Client authentication failed.', 'ai-with-me' ), array( 'status' => 401 ) );
	}

	private static function invalid_request( string $message ): WP_Error {
		return new WP_Error( 'invalid_request', $message, array( 'status' => 400 ) );
	}

	/** An RFC 6749 error body, with Retry-After on a 429. */
	private static function error( WP_Error $e ): WP_REST_Response {
		$response = Routes::error( $e );
		$data     = $e->get_error_data();
		if ( is_array( $data ) && isset( $data['retry_after'] ) ) {
			$response->header( 'Retry-After', (string) $data['retry_after'] );
		}
		return $response;
	}
}
