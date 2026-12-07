<?php
/**
 * OAuth discovery: RFC 8414 and RFC 9728 at the root and over REST.
 *
 * @package AIWithMe
 */

use AIWithMe\OAuth\Clients;
use AIWithMe\OAuth\Consent;
use AIWithMe\OAuth\Metadata;
use AIWithMe\OAuth\TokenEndpoint;
use AIWithMe\Plugin;
use AIWithMe\Schema;

class MetadataTest extends WP_UnitTestCase {

	private const NS = '/' . Plugin::REST_NS;

	/** @var string The home URL, held over the environment's WP_HOME. */
	private string $home = 'http://example.org';

	public function set_up(): void {
		parent::set_up();
		Schema::install();
		$_SERVER['REMOTE_ADDR'] = '203.0.113.9';
		$GLOBALS['wp_rest_server'] = null;
		$this->home = 'http://example.org';
		add_filter( 'option_home', fn() => $this->home, 11 );
		$this->set_permalink_structure( '/%postname%/' );
	}

	public function tear_down(): void {
		$GLOBALS['wp_rest_server'] = null;
		unset( $_SERVER['REMOTE_ADDR'] );
		parent::tear_down();
	}

	private function get( string $route, array $query = array() ): WP_REST_Response {
		$request = new WP_REST_Request( 'GET', self::NS . $route );
		$request->set_query_params( $query );
		return rest_get_server()->dispatch( $request );
	}

	/** The decoded JSON body of a root reply, after checking it is a 200 JSON answer. */
	private function root_doc( string $path ): array {
		$reply = Metadata::root_reply( $path );
		$this->assertNotNull( $reply, $path );
		$this->assertSame( 200, $reply->status );
		$this->assertStringStartsWith( 'application/json', $reply->headers['Content-Type'] );
		return json_decode( $reply->body, true );
	}

	public function test_metadata_has_registration_endpoint_s256_only_and_iss(): void {
		$m = Metadata::authorization_server();

		$this->assertSame( 'http://example.org/wp-json/ai-with-me/v1', $m['issuer'] );
		$this->assertSame( Consent::url(), $m['authorization_endpoint'] );
		$this->assertSame( 'http://example.org/ai-with-me-connect', $m['authorization_endpoint'] );
		$this->assertSame( rest_url( Plugin::REST_NS . '/token' ), $m['token_endpoint'] );
		$this->assertSame( rest_url( Plugin::REST_NS . '/register' ), $m['registration_endpoint'] );
		$this->assertSame( rest_url( Plugin::REST_NS . '/revoke' ), $m['revocation_endpoint'] );
		$this->assertSame( array( 'code' ), $m['response_types_supported'] );
		$this->assertSame( array( 'S256' ), $m['code_challenge_methods_supported'] );
		$this->assertSame( array( 'site' ), $m['scopes_supported'] );
		$this->assertTrue( $m['client_id_metadata_document_supported'] );
		$this->assertTrue( $m['authorization_response_iss_parameter_supported'] );

		// The advertised registration endpoint works and answers 201.
		$request = new WP_REST_Request( 'POST', self::NS . '/register' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( (string) wp_json_encode( array( 'redirect_uris' => array( 'https://claude.ai/api/mcp/auth_callback' ) ) ) );
		$response = rest_get_server()->dispatch( $request );
		$this->assertSame( 201, $response->get_status() );
		$this->assertNotNull( Clients::find( $response->get_data()['client_id'] ) );

		// A refused registration answers in the RFC 7591 error shape.
		$request->set_body( (string) wp_json_encode( array( 'redirect_uris' => array( 'https://example.com/cb' ) ) ) );
		$response = rest_get_server()->dispatch( $request );
		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'invalid_redirect_uri', $response->get_data()['error'] );
		$this->assertIsString( $response->get_data()['error_description'] );
	}

	public function test_auth_methods_are_none_and_client_secret_post_only(): void {
		$this->assertSame( array( 'none', 'client_secret_post' ), Metadata::authorization_server()['token_endpoint_auth_methods_supported'] );
		$this->assertSame( Clients::AUTH_METHODS, Metadata::authorization_server()['token_endpoint_auth_methods_supported'] );
		$this->assertSame( Clients::AUTH_METHODS, Metadata::authorization_server()['revocation_endpoint_auth_methods_supported'] );
		$this->assertSame( Clients::AUTH_METHODS, Metadata::openid_configuration()['revocation_endpoint_auth_methods_supported'] );
	}

	public function test_advertised_grants_equal_honoured_grants(): void {
		$this->assertSame( array( 'authorization_code', 'refresh_token' ), Metadata::authorization_server()['grant_types_supported'] );
		$this->assertSame( TokenEndpoint::GRANT_TYPES, Metadata::authorization_server()['grant_types_supported'] );
	}

	public function test_root_documents_are_served_at_path_suffixed_well_known(): void {
		$as = Metadata::authorization_server();
		$pr = Metadata::protected_resource();

		$this->assertSame( $as, $this->root_doc( '/.well-known/oauth-authorization-server/wp-json/ai-with-me/v1' ) );
		$this->assertSame( Metadata::openid_configuration(), $this->root_doc( '/.well-known/openid-configuration/wp-json/ai-with-me/v1' ) );
		$this->assertSame( $pr, $this->root_doc( '/.well-known/oauth-protected-resource/wp-json/ai-with-me/v1/mcp' ) );
		$this->assertSame( 'http://example.org/wp-json/ai-with-me/v1/mcp', $pr['resource'] );
		$this->assertSame( array( $as['issuer'] ), $pr['authorization_servers'] );
		$this->assertSame( array( 'header' ), $pr['bearer_methods_supported'] );
		$this->assertSame( array( 'site' ), $pr['scopes_supported'] );

		// A subdirectory install: the home path comes off the request before matching.
		$this->home = 'http://example.org/blog';
		$this->assertSame( 'http://example.org/blog/wp-json/ai-with-me/v1', Metadata::issuer() );
		$doc = $this->root_doc( '/blog/.well-known/oauth-authorization-server/wp-json/ai-with-me/v1' );
		$this->assertSame( 'http://example.org/blog/wp-json/ai-with-me/v1', $doc['issuer'] );
		$this->assertNotNull( Metadata::root_reply( '/blog/.well-known/oauth-protected-resource/wp-json/ai-with-me/v1/mcp' ) );
		$this->assertNull( Metadata::root_reply( '/blogx/.well-known/oauth-authorization-server/wp-json/ai-with-me/v1' ) );

		$this->assertSame( 0, has_action( 'parse_request', array( Metadata::class, 'serve_root' ) ) );
	}

	public function test_openid_path_append_route_serves_metadata(): void {
		// OpenID discovery appends the well-known path to the issuer, which lands on a REST route.
		$url = Metadata::issuer() . '/.well-known/openid-configuration';
		$this->assertSame( rest_url( Plugin::REST_NS . '/.well-known/openid-configuration' ), $url );
		$response = $this->get( '/.well-known/oauth-authorization-server' );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( Metadata::authorization_server(), $response->get_data() );
		$response = $this->get( '/.well-known/openid-configuration' );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( Metadata::openid_configuration(), $response->get_data() );

		// On plain permalinks the issuer is /index.php, which a server without rewrites reaches through PATH_INFO.
		$this->set_permalink_structure( '' );
		$this->assertSame( 'http://example.org/index.php/.well-known/openid-configuration', Metadata::issuer() . '/.well-known/openid-configuration' );
		$this->assertSame( Metadata::openid_configuration(), $this->root_doc( '/index.php/.well-known/openid-configuration' ) );
	}

	public function test_unrelated_well_known_path_is_left_alone(): void {
		foreach ( array(
			'/.well-known/security.txt',
			'/.well-known/oauth-authorization-server',
			'/.well-known/openid-configuration',
			'/.well-known/oauth-protected-resource',
			'/.well-known/oauth-authorization-server/wp-json/other/v1',
			'/.well-known/oauth-authorization-server/wp-json/ai-with-me/v1/extra',
			'/.well-known/oauth-authorization-serverx/wp-json/ai-with-me/v1',
			'/.well-known/oauth-protected-resource/wp-json/ai-with-me/v1',
			'/wp-json/ai-with-me/v1',
			'/wp-json/ai-with-me/v1/.well-known/openid-configuration',
			'/index.php/.well-known/openid-configuration',
			'/sample-page',
			'/',
			'',
		) as $path ) {
			$this->assertNull( Metadata::root_reply( $path ), $path );
		}
	}

	public function test_issuer_is_home_url_index_php_on_plain_permalinks(): void {
		$this->set_permalink_structure( '' );
		$this->assertSame( 'http://example.org/index.php', Metadata::issuer() );
		$this->assertSame( array( 'http://example.org/index.php' ), Metadata::protected_resource()['authorization_servers'] );
		$this->assertSame( 'http://example.org/?aiwm_connect=1', Metadata::authorization_server()['authorization_endpoint'] );

		$this->home = 'http://example.org/blog';
		$this->assertSame( 'http://example.org/blog/index.php', Metadata::issuer() );
	}

	public function test_plain_permalinks_serve_root_documents_under_index_php(): void {
		$this->set_permalink_structure( '' );
		$as = Metadata::authorization_server();
		$oc = Metadata::openid_configuration();

		// Path-append through PATH_INFO, which reaches WordPress with no rewrite, and path-insertion for servers that route it.
		$this->assertSame( $as, $this->root_doc( '/index.php/.well-known/oauth-authorization-server' ) );
		$this->assertSame( $oc, $this->root_doc( '/index.php/.well-known/openid-configuration' ) );
		$this->assertSame( $as, $this->root_doc( '/.well-known/oauth-authorization-server/index.php' ) );
		$this->assertSame( $oc, $this->root_doc( '/.well-known/openid-configuration/index.php' ) );
		$this->assertSame( Metadata::protected_resource(), $this->root_doc( '/.well-known/oauth-protected-resource/index.php' ) );
		$this->assertSame( 'http://example.org/index.php?rest_route=/ai-with-me/v1/mcp', Metadata::resource_url() );

		// Bare paths are not ours to answer, so another OAuth plugin on the site keeps them.
		foreach ( array( 'oauth-authorization-server', 'openid-configuration', 'oauth-protected-resource' ) as $doc ) {
			$this->assertNull( Metadata::root_reply( '/.well-known/' . $doc ), $doc );
		}
		$this->assertNull( Metadata::root_reply( '/.well-known/oauth-authorization-server/wp-json/ai-with-me/v1' ) );

		// The same in a subdirectory install, under its home path.
		$this->home = 'http://example.org/blog';
		$this->assertSame( 'http://example.org/blog/index.php', $this->root_doc( '/blog/index.php/.well-known/oauth-authorization-server' )['issuer'] );
		$this->assertNull( Metadata::root_reply( '/.well-known/security.txt' ) );
	}

	/** The AI Catalog (SEP-2127): one entry, the card inline, its address the protected resource itself; public headers. */
	public function test_ai_catalog_names_the_resource_and_only_fixed_facts(): void {
		update_option( 'blogname', 'Garden & Notes' );
		update_option( 'blogdescription', 'A tagline that must not appear' );
		$reply = Metadata::root_reply( '/.well-known/ai-catalog.json' );
		$this->assertNotNull( $reply );
		$this->assertSame( 200, $reply->status );
		$this->assertSame( 'application/ai-catalog+json', $reply->headers['Content-Type'] );
		$this->assertSame( 'public, max-age=300', $reply->headers['Cache-Control'] );
		$this->assertSame( '*', $reply->headers['Access-Control-Allow-Origin'] );
		$doc = json_decode( $reply->body, true );
		$this->assertSame( '1.0', $doc['specVersion'] );
		$this->assertCount( 1, $doc['entries'] );
		$entry = $doc['entries'][0];
		$this->assertSame( 'urn:air:example.org:mcp:ai-with-me', $entry['identifier'] );
		$this->assertSame( 'application/mcp-server-card+json', $entry['type'] );
		$card = $entry['data'];
		$this->assertSame( 'https://static.modelcontextprotocol.io/schemas/v1/server-card.schema.json', $card['$schema'] );
		$this->assertSame( 'com.ai-with-me/memory', $card['name'] );
		$this->assertSame( 'Garden & Notes', $card['title'] );
		$this->assertSame( 'Notes your AI apps saved on this site, through AI With Me.', $card['description'] );
		$this->assertSame( Plugin::VERSION, $card['version'] );
		$this->assertSame( 'http://example.org/', $card['websiteUrl'] );
		$this->assertSame(
			array(
				array(
					'type' => 'streamable-http',
					'url' => Metadata::protected_resource()['resource'],
				),
			),
			$card['remotes']
		);
		$this->assertStringNotContainsString( 'tagline', $reply->body );
		// The other direction: the title follows the site title, the description does not follow the tagline.
		update_option( 'blogname', '' );
		update_option( 'blogdescription', 'Another tagline' );
		$card = json_decode( Metadata::root_reply( '/.well-known/ai-catalog.json' )->body, true )['entries'][0]['data'];
		$this->assertSame( 'AI With Me', $card['title'], 'the schema wants a title of 1 to 100 characters' );
		$this->assertSame( 'Notes your AI apps saved on this site, through AI With Me.', $card['description'] );
		// Markup in the site title is decoded and then stripped, so the card's title is plain text.
		update_option( 'blogname', 'Notes <b>bold</b> <script>alert(1)</script>here' );
		$card = json_decode( Metadata::root_reply( '/.well-known/ai-catalog.json' )->body, true )['entries'][0]['data'];
		$this->assertStringNotContainsString( '<', $card['title'] );
		$this->assertStringNotContainsString( '&lt;', $card['title'] );
		$this->assertStringNotContainsString( 'alert', $card['title'] );
		$this->assertStringContainsString( 'bold', $card['title'] );
		update_option( 'blogname', str_repeat( 'é', 140 ) );
		$card = json_decode( Metadata::root_reply( '/.well-known/ai-catalog.json' )->body, true )['entries'][0]['data'];
		$this->assertSame( 100, mb_strlen( $card['title'] ) );
	}

	/** The site proof (#275): a value in the cloud's form becomes the card's x-ai-with-me-site; anything else adds nothing. */
	public function test_ai_catalog_carries_only_a_well_formed_site_proof(): void {
		$card  = static fn (): array => json_decode( Metadata::root_reply( '/.well-known/ai-catalog.json' )->body, true )['entries'][0]['data'];
		$plain = $card();
		$this->assertArrayNotHasKey( 'x-ai-with-me-site', $plain );
		$proof = 'aiwm-site-' . str_repeat( 'Ab9_-', 8 ) . 'xyz';
		$give  = static fn ( $value ) => static fn (): mixed => $value;
		add_filter( 'aiwm_site_proof', $give( $proof ) );
		$with = $card();
		$this->assertSame( $proof, $with['x-ai-with-me-site'] );
		unset( $with['x-ai-with-me-site'] );
		$this->assertSame( $plain, $with, 'the proof adds one field and changes nothing else' );
		remove_all_filters( 'aiwm_site_proof' );
		foreach ( array( '', 'aiwm-site-short', $proof . 'x', 'other-' . substr( $proof, 5 ), substr( $proof, 0, -1 ) . '"', substr( $proof, 0, -1 ) . "\n", $proof . "\n", array( $proof ), 42 ) as $bad ) {
			add_filter( 'aiwm_site_proof', $give( $bad ) );
			$this->assertSame( $plain, $card(), wp_json_encode( $bad ) );
			remove_all_filters( 'aiwm_site_proof' );
		}
	}

	/**
	 * Poppy, the Personal Agent Protocol 1.0: Muse's phone app asks for it before any OAuth
	 * discovery and gives up on a 404. The domain is this host exactly; the one api is the MCP resource; public headers.
	 */
	public function test_poppy_names_this_host_and_its_mcp(): void {
		update_option( 'blogname', 'Garden & <b>Notes</b>' );
		$reply = Metadata::root_reply( '/.well-known/poppy.json' );
		$this->assertNotNull( $reply );
		$this->assertSame( 200, $reply->status );
		$this->assertSame( 'application/json; charset=utf-8', $reply->headers['Content-Type'] );
		$this->assertSame( '*', $reply->headers['Access-Control-Allow-Origin'] );
		$this->assertSame( 'public, max-age=300', $reply->headers['Cache-Control'] );
		$this->assertSame(
			array(
				'protocol_version' => '1.0',
				'organization'     => array(
					'name'   => 'Garden & Notes',
					'domain' => 'example.org',
				),
				'apis'             => array(
					array(
						'type'        => 'mcp',
						'url'         => Metadata::resource_url(),
						'description' => Metadata::POPPY_DESCRIPTION,
					),
				),
			),
			json_decode( $reply->body, true )
		);
		update_option( 'blogname', '' );
		$this->assertSame( 'AI With Me', json_decode( Metadata::root_reply( '/.well-known/poppy.json' )->body, true )['organization']['name'] );
		$this->assertNull( Metadata::root_reply( '/.well-known/poppy.json', 'POST' ) );
	}

	/** A subdirectory install serves its catalog under its own path, naming its own resource; outside it, nothing. */
	public function test_ai_catalog_follows_the_home_path(): void {
		$this->home = 'http://example.org/blog';
		$this->assertNull( Metadata::root_reply( '/.well-known/ai-catalog.json' ) );
		$this->assertNull( Metadata::root_reply( '/blogx/.well-known/ai-catalog.json' ) );
		$reply = Metadata::root_reply( '/blog/.well-known/ai-catalog.json' );
		$this->assertNotNull( $reply );
		$card = json_decode( $reply->body, true )['entries'][0]['data'];
		$this->assertSame( 'http://example.org/blog/wp-json/ai-with-me/v1/mcp', $card['remotes'][0]['url'] );
		$this->assertSame( Metadata::resource_url(), $card['remotes'][0]['url'] );
		$this->assertNull( Metadata::root_reply( '/blog/.well-known/ai-catalog.json', 'POST' ) );
	}

	public function test_root_documents_answer_get_and_head_only(): void {
		$path = '/.well-known/oauth-authorization-server/wp-json/ai-with-me/v1';
		$this->assertNotNull( Metadata::root_reply( $path, 'GET' ) );
		$this->assertNotNull( Metadata::root_reply( $path, 'HEAD' ) );
		foreach ( array( 'POST', 'PUT', 'DELETE', 'OPTIONS' ) as $method ) {
			$this->assertNull( Metadata::root_reply( $path, $method ), $method );
		}
	}

	public function test_rest_fallbacks_match_root_documents(): void {
		$as = $this->get( '/oauth-authorization-server' );
		$this->assertSame( 200, $as->get_status() );
		$this->assertSame( $this->root_doc( '/.well-known/oauth-authorization-server/wp-json/ai-with-me/v1' ), $as->get_data() );

		$pr = $this->get( '/oauth-protected-resource' );
		$this->assertSame( 200, $pr->get_status() );
		$this->assertSame( $this->root_doc( '/.well-known/oauth-protected-resource/wp-json/ai-with-me/v1/mcp' ), $pr->get_data() );
		$this->assertSame( rest_url( Plugin::REST_NS . '/oauth-protected-resource' ), Metadata::resource_metadata_url() );

		// None of our routes can be reached through the batch endpoint.
		foreach ( rest_get_server()->get_routes( Plugin::REST_NS ) as $route => $handlers ) {
			foreach ( $handlers as $handler ) {
				$this->assertEmpty( $handler['allow_batch'] ?? null, $route );
			}
		}
	}

	public function test_rest_authorize_redirects_to_consent_with_same_query(): void {
		$query = array(
			'response_type'         => 'code',
			'client_id'             => 'https://app.example.org/client.json',
			'redirect_uri'          => 'https://claude.ai/api/mcp/auth_callback?a=1&b=2',
			'state'                 => 'x y+z&=#%',
			'code_challenge'        => str_repeat( 'a', 43 ),
			'code_challenge_method' => 'S256',
		);
		$response = $this->get( '/authorize', $query + array( 'rest_route' => '/ai-with-me/v1/authorize' ) );

		$this->assertSame( 302, $response->get_status() );
		$location = $response->get_headers()['Location'];
		$this->assertStringStartsWith( Consent::url() . '?', $location );
		parse_str( (string) wp_parse_url( $location, PHP_URL_QUERY ), $got );
		$this->assertSame( $query, $got );

		// Plain permalinks: the consent URL carries its own query var, kept ahead of the forwarded query.
		$this->set_permalink_structure( '' );
		$location = $this->get( '/authorize', $query + array( 'aiwm_connect' => '0' ) )->get_headers()['Location'];
		$this->assertStringStartsWith( 'http://example.org/?aiwm_connect=1&', $location );
		parse_str( (string) wp_parse_url( $location, PHP_URL_QUERY ), $got );
		$this->assertSame( array( 'aiwm_connect' => '1' ) + $query, $got );
	}

	public function test_anonymous_authorize_fetches_nothing_and_never_uses_the_redirect(): void {
		wp_set_current_user( 0 );
		$fetches = 0;
		$lookups = 0;
		$count_http = static function ( $pre ) use ( &$fetches ) {
			++$fetches;
			return $pre;
		};
		$count_db   = static function ( $q ) use ( &$lookups ) {
			$lookups += (int) str_contains( $q, 'aiwm_clients' );
			return $q;
		};
		add_filter( 'pre_http_request', $count_http );
		add_filter( 'query', $count_db );
		$response = $this->get(
			'/authorize',
			array(
				'client_id'    => 'https://app.example.org/client.json',
				'redirect_uri' => 'https://claude.ai/api/mcp/auth_callback',
			)
		);
		remove_filter( 'pre_http_request', $count_http );
		remove_filter( 'query', $count_db );

		$this->assertSame( 0, $fetches );
		$this->assertSame( 0, $lookups );
		$this->assertSame( 302, $response->get_status() );
		$this->assertStringStartsWith( Consent::url() . '?', $response->get_headers()['Location'] );
	}

	public function test_consent_url_is_a_path_only_with_mod_rewrite_permalinks(): void {
		$this->assertSame( 'http://example.org/ai-with-me-connect', Consent::url() );

		// Index permalinks have no rewrite, so the path would not reach WordPress.
		$this->set_permalink_structure( '/index.php/%postname%/' );
		$this->assertSame( 'http://example.org/?aiwm_connect=1', Consent::url() );

		$this->set_permalink_structure( '' );
		$this->assertSame( 'http://example.org/?aiwm_connect=1', Consent::url() );
	}

	public function test_metadata_routes_send_no_cache(): void {
		foreach ( array( '/oauth-authorization-server', '/.well-known/oauth-authorization-server', '/.well-known/openid-configuration', '/oauth-protected-resource', '/authorize', '/jwks' ) as $route ) {
			$request  = new WP_REST_Request( 'GET', self::NS . $route );
			$response = apply_filters( 'rest_post_dispatch', rest_get_server()->dispatch( $request ), rest_get_server(), $request );
			$this->assertStringContainsString( 'no-cache', $response->get_headers()['Cache-Control'] ?? '', $route );
		}
	}

	/**
	 * The required keys of the MCP TypeScript SDK's OpenIdProviderDiscoveryMetadataSchema, copied from
	 * @modelcontextprotocol/sdk 1.32.2, dist/cjs/shared/auth.js. Its client throws on a 200 that fails this schema
	 * instead of trying the next discovery URL.
	 */
	private const SDK_OPENID_REQUIRED = array(
		'issuer'                                => 'string',
		'authorization_endpoint'                => 'url',
		'token_endpoint'                        => 'url',
		'jwks_uri'                              => 'url',
		'response_types_supported'              => 'string[]',
		'subject_types_supported'               => 'string[]',
		'id_token_signing_alg_values_supported' => 'string[]',
	);

	/** @return array<string,array{0:array,1:string}> Each openid-configuration document, served every way on both permalink styles, with the jwks URL it must name. */
	private function openid_documents(): array {
		$docs = array(
			'pretty root' => array( $this->root_doc( '/.well-known/openid-configuration/wp-json/ai-with-me/v1' ), Metadata::jwks_url() ),
			'pretty rest' => array( $this->get( '/.well-known/openid-configuration' )->get_data(), Metadata::jwks_url() ),
		);
		$this->set_permalink_structure( '' );
		$docs['plain root'] = array( $this->root_doc( '/index.php/.well-known/openid-configuration' ), Metadata::jwks_url() );
		$docs['plain rest'] = array( $this->get( '/.well-known/openid-configuration' )->get_data(), Metadata::jwks_url() );
		return $docs;
	}

	public function test_openid_documents_satisfy_the_sdk_discovery_schema(): void {
		foreach ( $this->openid_documents() as $where => list( $doc, $jwks ) ) {
			foreach ( self::SDK_OPENID_REQUIRED as $key => $type ) {
				$this->assertArrayHasKey( $key, $doc, "$where: $key" );
				$value = $doc[ $key ];
				if ( 'string[]' === $type ) {
					$this->assertIsArray( $value, "$where: $key" );
					$this->assertTrue( array_is_list( $value ), "$where: $key" );
					$this->assertSame( array(), array_filter( $value, static fn( $v ) => ! is_string( $v ) ), "$where: $key" );
				} else {
					$this->assertIsString( $value, "$where: $key" );
				}
				if ( 'url' === $type ) {
					$this->assertMatchesRegularExpression( '#^https?://[^/]+#', $value, "$where: $key" );
				}
			}
			$this->assertSame( $jwks, $doc['jwks_uri'], $where );
		}
		// The RFC 8414 document is unchanged.
		$this->assertArrayNotHasKey( 'jwks_uri', Metadata::authorization_server() );
	}

	public function test_jwks_route_serves_an_empty_key_set(): void {
		$this->assertSame( rest_url( Plugin::REST_NS . '/jwks' ), Metadata::jwks_url() );
		$response = $this->get( '/jwks' );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( '{"keys":[]}', wp_json_encode( $response->get_data() ) );

		$routes = rest_get_server()->get_routes( Plugin::REST_NS );
		$this->assertSame( array( 'GET' => true ), $routes[ self::NS . '/jwks' ][0]['methods'] );
		$post = rest_get_server()->dispatch( new WP_REST_Request( 'POST', self::NS . '/jwks' ) );
		$this->assertSame( 404, $post->get_status() );
	}
}
