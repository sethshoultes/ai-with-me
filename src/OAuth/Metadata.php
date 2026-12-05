<?php
/**
 * OAuth discovery documents: authorization server (RFC 8414) and protected resource (RFC 9728).
 *
 * @package AIWithMe
 */

namespace AIWithMe\OAuth;

use AIWithMe\Http\Reply;
use AIWithMe\Mcp\Server;
use AIWithMe\Plugin;

defined( 'ABSPATH' ) || exit;

final class Metadata {

	public const GRANT_TYPES = array( 'authorization_code', 'refresh_token' );
	public const SCOPES      = array( 'site' );

	/**
	 * Our REST namespace URL. On plain permalinks that URL carries a query and cannot be an issuer (RFC 8414
	 * section 2), so the issuer is /index.php, whose path-append discovery URL reaches WordPress through PATH_INFO
	 * on a server with no rewrites.
	 */
	public static function issuer(): string {
		return self::plain() ? home_url( '/index.php' ) : untrailingslashit( rest_url( Plugin::REST_NS ) );
	}

	public static function resource_url(): string {
		return Server::url();
	}

	/** The REST route the MCP server's 401 points at. */
	public static function resource_metadata_url(): string {
		return rest_url( Plugin::REST_NS . '/oauth-protected-resource' );
	}

	/** @return array<string,mixed> */
	public static function authorization_server(): array {
		return array(
			'issuer'                                     => self::issuer(),
			'authorization_endpoint'                     => Consent::url(),
			'token_endpoint'                             => rest_url( Plugin::REST_NS . '/token' ),
			'registration_endpoint'                      => rest_url( Plugin::REST_NS . '/register' ),
			'revocation_endpoint'                        => rest_url( Plugin::REST_NS . '/revoke' ),
			// RFC 8414 defaults this to client_secret_basic, which is not accepted.
			'revocation_endpoint_auth_methods_supported' => Clients::AUTH_METHODS,
			'response_types_supported'                   => array( 'code' ),
			'grant_types_supported'                      => self::GRANT_TYPES,
			'code_challenge_methods_supported'           => array( 'S256' ),
			'token_endpoint_auth_methods_supported'      => Clients::AUTH_METHODS,
			'scopes_supported'                           => self::SCOPES,
			'client_id_metadata_document_supported'      => true,
			'authorization_response_iss_parameter_supported' => true,
		);
	}

	/**
	 * The authorization server document plus the fields OpenID discovery parsers require (the MCP TypeScript SDK
	 * throws on a document without them).
	 *
	 * @return array<string,mixed>
	 */
	public static function openid_configuration(): array {
		return self::authorization_server() + array(
			'jwks_uri'                              => self::jwks_url(),
			// No id_token is ever issued, so there are no subject types or signing algorithms to name.
			'subject_types_supported'               => array(),
			'id_token_signing_alg_values_supported' => array(),
		);
	}

	/** An empty key set: nothing we issue is signed. */
	public static function jwks_url(): string {
		return rest_url( Plugin::REST_NS . '/jwks' );
	}

	/** @return array<string,mixed> */
	public static function protected_resource(): array {
		return array(
			'resource'                 => self::resource_url(),
			'authorization_servers'    => array( self::issuer() ),
			'bearer_methods_supported' => array( 'header' ),
			'scopes_supported'         => self::SCOPES,
		);
	}

	/**
	 * The document for a GET or HEAD discovery request, or null for anything else. Paths are compared relative to
	 * the home path, so a subdirectory install serves them under its own directory. The well-known path goes before
	 * the issuer or resource path (RFC 8414, RFC 9728); on plain permalinks it also goes after the issuer, where the
	 * REST routes that serve that form on other sites are out of reach.
	 *
	 * @param string $request_path The request path, without the query.
	 * @param string $method       The request method.
	 */
	public static function root_reply( string $request_path, string $method = 'GET' ): ?Reply {
		$path = self::relative( $request_path );
		if ( null === $path || ! in_array( $method, array( 'GET', 'HEAD' ), true ) ) {
			return null;
		}
		// Both URLs derive from the home URL, so neither is outside the home path.
		$issuer   = (string) self::relative( (string) wp_parse_url( self::issuer(), PHP_URL_PATH ) );
		$resource = (string) self::relative( (string) wp_parse_url( self::resource_url(), PHP_URL_PATH ) );
		$as       = array( '/.well-known/oauth-authorization-server' . $issuer );
		$oidc     = array( '/.well-known/openid-configuration' . $issuer );
		if ( self::plain() ) {
			$as[]   = $issuer . '/.well-known/oauth-authorization-server';
			$oidc[] = $issuer . '/.well-known/openid-configuration';
		}

		if ( in_array( $path, $as, true ) ) {
			$doc = self::authorization_server();
		} elseif ( in_array( $path, $oidc, true ) ) {
			$doc = self::openid_configuration();
		} elseif ( '/.well-known/oauth-protected-resource' . $resource === $path ) {
			$doc = self::protected_resource();
		} else {
			return null;
		}
		return new Reply( 200, array( 'Content-Type' => 'application/json; charset=utf-8' ), (string) wp_json_encode( $doc, JSON_UNESCAPED_SLASHES ) );
	}

	/** On parse_request at priority 0: answers a root discovery request and stops. */
	public static function serve_root(): void {
		$uri    = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '';
		$reply  = self::root_reply( (string) wp_parse_url( $uri, PHP_URL_PATH ), $method );
		if ( null !== $reply ) {
			$reply->send();
		}
	}

	/** Plain permalinks: the REST URL carries a query. */
	private static function plain(): bool {
		return null !== wp_parse_url( rest_url( Plugin::REST_NS ), PHP_URL_QUERY );
	}

	/**
	 * A path with the home path taken off the front and no trailing slash, or null when it is outside the home path.
	 *
	 * @param string $path URL path.
	 */
	public static function relative( string $path ): ?string {
		$home = untrailingslashit( (string) wp_parse_url( home_url(), PHP_URL_PATH ) );
		$path = untrailingslashit( $path );
		if ( '' === $home ) {
			return $path;
		}
		if ( $path !== $home && ! str_starts_with( $path, $home . '/' ) ) {
			return null;
		}
		return substr( $path, strlen( $home ) );
	}
}
