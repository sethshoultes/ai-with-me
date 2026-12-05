<?php
/**
 * The OAuth REST routes. None allows batching.
 *
 * @package AIWithMe
 */

namespace AIWithMe\OAuth;

use AIWithMe\Plugin;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

defined( 'ABSPATH' ) || exit;

final class Routes {

	/** On rest_api_init. */
	public static function register(): void {
		$as = static fn() => new WP_REST_Response( Metadata::authorization_server() );
		// The plain fallback for hosts that block /.well-known/, and the path-append forms of the issuer.
		self::route( '/oauth-authorization-server', 'GET', $as );
		self::route( '/\.well-known/oauth-authorization-server', 'GET', $as );
		self::route( '/\.well-known/openid-configuration', 'GET', static fn() => new WP_REST_Response( Metadata::openid_configuration() ) );
		self::route( '/jwks', 'GET', static fn() => new WP_REST_Response( array( 'keys' => array() ) ) );
		self::route( '/oauth-protected-resource', 'GET', static fn() => new WP_REST_Response( Metadata::protected_resource() ) );
		self::route( '/register', 'POST', array( self::class, 'register_client' ) );
		self::route( '/authorize', 'GET', array( self::class, 'authorize' ) );
		self::route( '/token', 'POST', array( TokenEndpoint::class, 'handle' ) );
		self::route( '/revoke', 'POST', array( TokenEndpoint::class, 'revoke' ) );
	}

	/** RFC 7591 registration: 201 with the client, or an RFC 7591 error. */
	public static function register_client( WP_REST_Request $request ): WP_REST_Response {
		$body  = $request->get_json_params();
		$reply = Clients::register( is_array( $body ) ? $body : array() );
		return is_wp_error( $reply ) ? self::error( $reply ) : new WP_REST_Response( $reply, 201 );
	}

	/** Sends the browser on to the consent page with the same query. */
	public static function authorize( WP_REST_Request $request ): WP_REST_Response {
		$query = array_diff_key( $request->get_query_params(), array_flip( array( 'rest_route', Consent::QUERY_VAR ) ) );
		$url   = Consent::url();
		if ( array() !== $query ) {
			$url .= ( str_contains( $url, '?' ) ? '&' : '?' ) . http_build_query( $query, '', '&', PHP_QUERY_RFC3986 );
		}
		return new WP_REST_Response( null, 302, array( 'Location' => $url ) );
	}

	/**
	 * An OAuth error body: error and error_description, with the error's status.
	 *
	 * @param WP_Error $e The error.
	 */
	public static function error( WP_Error $e ): WP_REST_Response {
		$data = $e->get_error_data();
		return new WP_REST_Response(
			array(
				'error'             => $e->get_error_code(),
				'error_description' => $e->get_error_message(),
			),
			is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 400
		);
	}

	/**
	 * Registers one public route under our namespace.
	 *
	 * @param string   $route    Route.
	 * @param string   $method   HTTP method.
	 * @param callable $callback Handler.
	 */
	private static function route( string $route, string $method, callable $callback ): void {
		register_rest_route(
			Plugin::REST_NS,
			$route,
			array(
				'methods'             => $method,
				'callback'            => $callback,
				'permission_callback' => '__return_true',
			)
		);
	}
}
