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

	/** Our REST namespace URL; on plain permalinks /index.php, since a URL with a query cannot be an issuer (RFC 8414 2). */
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

	/** Plus the fields OpenID discovery parsers require: the MCP TypeScript SDK throws without them. */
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

	public static function protected_resource(): array {
		return array(
			'resource'                 => self::resource_url(),
			'authorization_servers'    => array( self::issuer() ),
			'bearer_methods_supported' => array( 'header' ),
			'scopes_supported'         => self::SCOPES,
		);
	}

	/**
	 * The document for a GET or HEAD discovery request, else null; paths are relative to the home path. The well-known
	 * path goes before the issuer or resource path (RFC 8414, RFC 9728), and on plain permalinks also after the issuer.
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
		} elseif ( '/.well-known/poppy.json' === $path ) {
			return new Reply(
				200,
				array(
					'Content-Type'                => 'application/json; charset=utf-8',
					'Cache-Control'               => 'public, max-age=300',
					'Access-Control-Allow-Origin' => '*',
				),
				(string) wp_json_encode( self::poppy(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE )
			);
		} elseif ( '/.well-known/ai-catalog.json' === $path ) {
			return new Reply(
				200,
				array(
					'Content-Type'                => 'application/ai-catalog+json',
					'Cache-Control'               => 'public, max-age=300',
					'Access-Control-Allow-Origin' => '*',
				),
				(string) wp_json_encode( self::catalog(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE )
			);
		} else {
			return null;
		}
		return new Reply( 200, array( 'Content-Type' => 'application/json; charset=utf-8' ), (string) wp_json_encode( $doc, JSON_UNESCAPED_SLASHES ) );
	}

	/** Poppy's one line on the MCP api. */
	public const POPPY_DESCRIPTION = 'Connect your AI app to this WordPress site through AI With Me. Sign in with your own login, then allow what the app may do.';

	/** The site title as plain text, 1 to 100 characters: decoded, then stripped; "AI With Me" when it is empty. */
	private static function site_title(): string {
		$title = mb_substr( wp_strip_all_tags( wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) ), 0, 100 );
		return '' === $title ? 'AI With Me' : $title;
	}

	/** Poppy, the Personal Agent Protocol 1.0: Muse's phone app reads it before any OAuth discovery. */
	public static function poppy(): array {
		return array(
			'protocol_version' => '1.0',
			'organization'     => array(
				'name'   => self::site_title(),
				'domain' => strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) ),
			),
			'apis'             => array(
				array(
					'type'        => 'mcp',
					'url'         => self::resource_url(),
					'description' => self::POPPY_DESCRIPTION,
				),
			),
		);
	}

	public const SITE_PROOF = '/^aiwm-site-[A-Za-z0-9_-]{43}\z/'; // The cloud's site proof: "aiwm-site-" + 43 base64url; \z, since $ allows a trailing newline.
	/** The AI Catalog (SEP-2127), this site's Server Card inline; its URL is the resource. Public, so any origin may read it. */
	public static function catalog(): array {
		$card = array(
			'$schema'     => 'https://static.modelcontextprotocol.io/schemas/v1/server-card.schema.json',
			'name'        => 'com.ai-with-me/memory',
			'title'       => self::site_title(),
			'description' => 'Notes your AI apps saved on this site, through AI With Me.',
			'version'     => Plugin::VERSION,
			'websiteUrl'  => home_url( '/' ),
			'remotes'     => array(
				array(
					'type' => 'streamable-http',
					'url'  => self::resource_url(),
				),
			),
		);
		// The cloud's site proof, from aiwm_site_proof while the site joins an account: added only in the cloud's exact form.
		$proof = apply_filters( 'aiwm_site_proof', null );
		$card += is_string( $proof ) && 1 === preg_match( self::SITE_PROOF, $proof ) ? array( 'x-ai-with-me-site' => $proof ) : array();
		return array(
			'specVersion' => '1.0',
			'entries'     => array(
				array(
					'identifier' => 'urn:air:' . wp_parse_url( home_url(), PHP_URL_HOST ) . ':mcp:ai-with-me',
					'type'       => 'application/mcp-server-card+json',
					'data'       => $card,
				),
			),
		);
	}

	/** On parse_request at priority 0: answers a root discovery request and stops. */
	public static function serve_root(): void {
		$uri    = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '';
		$reply  = self::root_reply( (string) wp_parse_url( $uri, PHP_URL_PATH ), $method );
		$reply?->send();
	}

	/** Plain permalinks: the REST URL carries a query. */
	public static function plain(): bool {
		return null !== wp_parse_url( rest_url( Plugin::REST_NS ), PHP_URL_QUERY );
	}

	/** A path with the home path taken off the front and no trailing slash, or null when it is outside the home path. */
	public static function relative( string $path ): ?string {
		$home = untrailingslashit( (string) wp_parse_url( home_url(), PHP_URL_PATH ) );
		$path = untrailingslashit( $path );
		return '' === $home || $path === $home || str_starts_with( $path, $home . '/' ) ? substr( $path, strlen( $home ) ) : null;
	}
}
