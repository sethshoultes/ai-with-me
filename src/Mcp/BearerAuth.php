<?php
/**
 * Bearer sign-in for the MCP route only. A token signs its user in inside that route's permission check and nowhere
 * else: there is no determine_current_user hook, so no other route, and no batch, ever accepts one.
 *
 * @package AIWithMe
 */

namespace AIWithMe\Mcp;

use AIWithMe\OAuth\Ceiling;
use AIWithMe\OAuth\Metadata;
use AIWithMe\OAuth\Tokens;
use AIWithMe\Plugin;
use WP_Error;
use WP_REST_Request;

defined( 'ABSPATH' ) || exit;

final class BearerAuth {

	/**
	 * The grant whose tools this request's server was built with: its id, 0 for none, null before the server is built.
	 * Sign-in must be for the same grant, so a tool list is never served to another grant.
	 */
	private static ?int $listed_grant = null;

	/** @var array{grant_id: int, client_name: string, client_id: string, memory_levels: string[]}|null Set on each signed-in pass, cleared on any other. */
	private static ?array $connection = null;

	/** @return array{grant_id: int, client_name: string, client_id: string, memory_levels: string[]}|null What Connection reports. */
	public static function connection(): ?array {
		return self::$connection;
	}

	/** The bearer token in a request, or null. Only the Bearer scheme is read. */
	public static function token_from( WP_REST_Request $r ): ?string {
		$header = $r->get_header( 'authorization' );
		return self::bearer( null === $header || '' === $header ? self::redirected_or_raw() : $header );
	}

	/**
	 * The names this request's token is served, from the raw header, for choosing the server's tool list when the
	 * server is built. Null without a live token. It signs nobody in and writes nothing, since it runs on every REST
	 * request: last_used is stamped by transport_permission(), on the MCP route only.
	 *
	 * @return string[]|null
	 */
	public static function peek_grant_abilities(): ?array {
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- a token, compared only as its hash.
		$raw    = isset( $_SERVER['HTTP_AUTHORIZATION'] ) ? (string) wp_unslash( $_SERVER['HTTP_AUTHORIZATION'] ) : '';
		$token  = self::bearer( '' !== $raw ? $raw : self::redirected_or_raw() );
		$access = null === $token ? null : Tokens::validate_access( $token, false );

		self::$listed_grant = null === $access ? 0 : $access->grant_id;
		return null === $access ? null : $access->abilities;
	}

	/**
	 * The MCP route's permission check, run on every request. The only place a token signs a user in: for this
	 * request only, and only while that user can still edit posts, so a demoted user loses access at once.
	 */
	public static function transport_permission( WP_REST_Request $r ): bool|WP_Error {
		$token  = self::token_from( $r );
		$access = null === $token ? null : Tokens::validate_access( $token );
		$signed = false;
		try {
			if ( null !== $access && self::$listed_grant === $access->grant_id ) {
				self::$connection = array(
					'grant_id'      => $access->grant_id,
					'client_name'   => $access->client_name,
					'client_id'     => $access->client_id,
					'memory_levels' => $access->memory_levels,
				);
				// The ceiling comes before the sign-in, so core's set_current_user hooks (kses_init decides from
				// unfiltered_html whether saves are filtered) see the narrowed capabilities. wp_set_current_user()
				// fires nothing when that user is already current, so kses is also decided again explicitly after it.
				Ceiling::apply( $access->user_id, $access->grant_id, $access->role );
				wp_set_current_user( $access->user_id );
				kses_init();
				if ( function_exists( '_wp_footnotes_kses_init' ) ) {
					_wp_footnotes_kses_init();
				}
				$signed = current_user_can( 'edit_posts' );
			}
		} finally {
			// Nobody is signed in on a refusal or a fault, so it is a 401 whatever cookie came with the request.
			if ( ! $signed ) {
				wp_set_current_user( 0 );
				Ceiling::clear();
			}
			// The route runs this check several times per request (the dispatch, then the Allow header); each pass
			// leaves the connection matching what it signed in, or none.
			self::$connection = $signed ? self::$connection : null;
		}
		if ( $signed ) {
			return true;
		}
		return new WP_Error( 'aiwm_unauthorized', __( 'A valid access token is required.', 'ai-with-me' ), array( 'status' => 401 ) );
	}

	/**
	 * On rest_exposed_cors_headers: on the MCP route, browser clients may also read the challenge and the session id.
	 * Core's own list is kept.
	 *
	 * @param string[]              $headers Headers to expose.
	 * @param \WP_REST_Request|null $r       Request.
	 * @return string[]
	 */
	public static function expose_headers( $headers, $r = null ) {
		if ( ! is_array( $headers ) || ! $r instanceof WP_REST_Request || ! self::is_mcp_route( $r->get_route() ) ) {
			return $headers;
		}
		return array_values( array_unique( array_merge( $headers, array( 'WWW-Authenticate', 'Mcp-Session-Id' ) ) ) );
	}

	/**
	 * On rest_allowed_cors_headers: on the MCP route, browser clients may also send the session id and the protocol
	 * version. Core's own list is kept.
	 *
	 * @param string[]              $headers Headers a request may send.
	 * @param \WP_REST_Request|null $r       Request.
	 * @return string[]
	 */
	public static function allow_headers( $headers, $r = null ) {
		if ( ! is_array( $headers ) || ! $r instanceof WP_REST_Request || ! self::is_mcp_route( $r->get_route() ) ) {
			return $headers;
		}
		return array_values( array_unique( array_merge( $headers, array( 'Mcp-Session-Id', 'MCP-Protocol-Version' ) ) ) );
	}

	/**
	 * On rest_post_dispatch: the MCP route's 401 names the resource metadata (RFC 9728).
	 *
	 * @param mixed            $res Response.
	 * @param \WP_REST_Server  $s   Server.
	 * @param \WP_REST_Request $r   Request.
	 * @return mixed
	 */
	public static function challenge( $res, $s, $r ) {
		if ( ! $res instanceof \WP_HTTP_Response || ! $r instanceof WP_REST_Request || ! self::is_mcp_route( $r->get_route() ) ) {
			return $res;
		}
		if ( 401 === $res->get_status() ) {
			$error = null === self::token_from( $r ) ? '' : 'error="invalid_token", ';
			$res->header( 'WWW-Authenticate', 'Bearer realm="mcp", ' . $error . 'resource_metadata="' . Metadata::resource_metadata_url() . '"' );
		}
		return $res;
	}

	/**
	 * On rest_post_dispatch, last: the MCP request is answered, so its connection and ceiling end here, and the person
	 * is signed out, so nothing after the dispatch (rest_pre_serve_request, the echo, shutdown) runs as them with their
	 * full capabilities. Only for the MCP route, so a tool's own inner REST call does not end them.
	 *
	 * @param mixed            $res Response.
	 * @param \WP_REST_Server  $s   Server.
	 * @param \WP_REST_Request $r   Request.
	 * @return mixed
	 */
	public static function end( $res, $s, $r ) {
		if ( $r instanceof WP_REST_Request && self::is_mcp_route( $r->get_route() ) ) {
			self::$connection = null;
			Ceiling::clear();
			wp_set_current_user( 0 );
		}
		return $res;
	}

	/** The route as the REST server matches it: case-insensitive, with or without a trailing slash. */
	private static function is_mcp_route( string $route ): bool {
		return 0 === strcasecmp( untrailingslashit( $route ), '/' . Plugin::REST_NS . '/' . Server::ROUTE );
	}

	/** REDIRECT_HTTP_AUTHORIZATION, then getallheaders(), for servers that do not pass the header on. */
	private static function redirected_or_raw(): ?string {
		if ( ! empty( $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ) ) {
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- a token, compared only as its hash.
			return (string) wp_unslash( $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] );
		}
		if ( function_exists( 'getallheaders' ) ) {
			foreach ( (array) getallheaders() as $name => $value ) {
				if ( 0 === strcasecmp( (string) $name, 'authorization' ) ) {
					return (string) $value;
				}
			}
		}
		return null;
	}

	/** The token from an Authorization value using the Bearer scheme (RFC 6750 2.1), or null. */
	private static function bearer( ?string $header ): ?string {
		if ( null === $header || 1 !== preg_match( '/^Bearer +([A-Za-z0-9\-._~+\/]+=*)$/i', trim( $header ), $m ) ) {
			return null;
		}
		return $m[1];
	}
}
