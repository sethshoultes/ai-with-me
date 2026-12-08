<?php
/**
 * The MCP server: bearer sign-in inside its own route, the 401 challenge, and the served set per grant.
 *
 * Every request goes through the REST server's serve_request(), as a real HTTP request would: WordPress decides the
 * user from determine_current_user, the adapter builds the server on rest_api_init from the raw header, and the
 * response passes through rest_post_dispatch.
 *
 * @package AIWithMe
 */

use AIWithMe\Abilities\Write;
use AIWithMe\Admin\Connections;
use AIWithMe\Connection;
use AIWithMe\Features;
use AIWithMe\Mcp\BearerAuth;
use AIWithMe\Mcp\Server;
use AIWithMe\OAuth\AuthCodes;
use AIWithMe\OAuth\Ceiling;
use AIWithMe\OAuth\Clients;
use AIWithMe\OAuth\Metadata;
use AIWithMe\OAuth\Tokens;
use AIWithMe\Plugin;
use AIWithMe\Schema;

class McpServerTest extends WP_UnitTestCase {

	use Aiwm_Feature_Fixtures;

	private const CALLBACK = 'https://claude.ai/api/mcp/auth_callback';

	private const ROUTE = '/' . Plugin::REST_NS . '/' . Server::ROUTE;

	/** $_SERVER keys a request sets; cleared before each one. */
	private const SERVER_KEYS = array( 'REQUEST_METHOD', 'REQUEST_URI', 'HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION', 'HTTP_MCP_PROTOCOL_VERSION', 'HTTP_MCP_SESSION_ID', 'HTTP_ACCEPT', 'CONTENT_TYPE' );

	/** @var array<string,mixed> $_SERVER before the test. */
	private array $server_before;

	private string $client_id;
	private int $editor;
	private int $calls = 0;

	public function set_up(): void {
		parent::set_up();
		$this->server_before = $_SERVER;
		Schema::install();
		$this->set_permalink_structure( '/%postname%/' );
		$this->client_id = Clients::register(
			array(
				'client_name'   => 'Example App',
				'redirect_uris' => array( 'https://claude.ai/api/mcp/auth_callback' ),
			)
		)['client_id'];
		$this->editor    = self::factory()->user->create( array( 'role' => 'editor' ) );
		$this->calls     = 0;
		add_filter( 'wp_rest_server_class', static fn() => 'Spy_REST_Server' );
	}

	public function tear_down(): void {
		$this->restore_registry();
		// One test process serves many requests; each real request starts with no connection.
		( new ReflectionProperty( BearerAuth::class, 'connection' ) )->setValue( null, null );
		$_SERVER = $this->server_before;
		$_GET    = array();
		unset( $GLOBALS['HTTP_RAW_POST_DATA'] );
		$GLOBALS['wp_rest_server'] = null;
		self::reset_adapter();
		parent::tear_down();
	}

	/** An access token on a new grant approving $approvals (default: everything listed now), with ceiling $role. */
	private function token( ?array $approvals = null, ?int $user = null, ?string $role = null ): string {
		$user  = $user ?? $this->editor;
		$grant = Tokens::create_grant( $this->client_id, $user, $approvals ?? Features::approvals( Features::listed() ), $role ?? Ceiling::highest( $user ) );
		$this->assertGreaterThan( 0, $grant );
		return Tokens::issue_pair( $grant, null )['access_token'];
	}

	/** The adapter builds its servers once per process; a test process serves many requests. */
	private static function reset_adapter(): void {
		$adapter = \WP\MCP\Core\McpAdapter::instance();
		$init    = new ReflectionProperty( $adapter, 'initialized' );
		$init->setAccessible( true );
		$init->setValue( null, false );
		$servers = new ReflectionProperty( $adapter, 'servers' );
		$servers->setAccessible( true );
		$servers->setValue( $adapter, array() );
		global $wp_filter;
		foreach ( $wp_filter['rest_api_init']->callbacks[16] ?? array() as $callback ) {
			if ( is_array( $callback['function'] ) && $callback['function'][0] instanceof \WP\MCP\Transport\HttpTransport ) {
				remove_action( 'rest_api_init', $callback['function'], 16 );
			}
		}
	}

	/**
	 * Serves one request as WordPress would serve an HTTP request.
	 *
	 * @param array<string,string|null> $server Extra $_SERVER values; null removes one.
	 * @return array{status: int, headers: array<string,string>, body: mixed}
	 */
	private function serve( string $route, ?array $body, ?string $authorization, string $method = 'POST', array $server = array() ): array {
		foreach ( self::SERVER_KEYS as $key ) {
			unset( $_SERVER[ $key ] );
		}
		$_SERVER['REQUEST_METHOD']            = $method;
		$_SERVER['REQUEST_URI']               = '/wp-json' . $route;
		$_SERVER['HTTP_MCP_PROTOCOL_VERSION'] = '2025-06-18';
		$_SERVER['HTTP_ACCEPT']               = 'application/json, text/event-stream';
		$_SERVER['CONTENT_TYPE']              = 'application/json';
		if ( null !== $authorization ) {
			$_SERVER['HTTP_AUTHORIZATION'] = $authorization;
		}
		foreach ( $server as $key => $value ) {
			if ( null === $value ) {
				unset( $_SERVER[ $key ] );
			} else {
				$_SERVER[ $key ] = $value;
			}
		}
		$GLOBALS['HTTP_RAW_POST_DATA'] = null === $body ? '' : (string) wp_json_encode( $body );

		// A fresh request: WordPress decides who is signed in before any route runs.
		wp_set_current_user( (int) apply_filters( 'determine_current_user', false ) );
		self::reset_adapter();
		$GLOBALS['wp_rest_server'] = null;
		$rest                      = rest_get_server();
		$rest->serve_request( $route );
		return array(
			'status'  => (int) $rest->status,
			'headers' => $rest->sent_headers,
			'body'    => json_decode( $rest->sent_body, true ),
		);
	}

	private const INITIALIZE = array(
		'protocolVersion' => '2025-06-18',
		'capabilities'    => array( 'roots' => array( 'listChanged' => false ) ),
		'clientInfo'      => array(
			'name'    => 'Test',
			'version' => '1',
		),
	);

	/**
	 * One JSON-RPC request to the MCP route, as a client sends it: after initialize, in the session it started.
	 *
	 * @param array<string,string|null> $server Extra $_SERVER values for both requests.
	 */
	private function rpc( ?string $token, string $method, array $params = array(), array $server = array() ): array {
		$send = fn( string $m, array $p, array $more ) => $this->serve(
			self::ROUTE,
			array(
				'jsonrpc' => '2.0',
				'id'      => 1,
				'method'  => $m,
				'params'  => (object) $p,
			),
			null === $token ? null : 'Bearer ' . $token,
			'POST',
			$more
		);
		if ( 'initialize' !== $method ) {
			$init = $send( 'initialize', self::INITIALIZE, $server );
			if ( 200 === $init['status'] ) {
				$server['HTTP_MCP_SESSION_ID'] = $init['headers']['Mcp-Session-Id'];
			}
		}
		return $send( $method, $params, $server );
	}

	/** @return string[] The tool names tools/list returns. */
	private function tool_names( string $token, array $server = array() ): array {
		$reply = $this->rpc( $token, 'tools/list', array(), $server );
		$this->assertSame( 200, $reply['status'], (string) wp_json_encode( $reply['body'] ) );
		return array_column( $reply['body']['result']['tools'], 'name' );
	}

	private function call( string $token, string $tool, array $arguments = array() ): array {
		return $this->rpc(
			$token,
			'tools/call',
			array(
				'name'      => $tool,
				'arguments' => (object) $arguments,
			)
		);
	}

	/** The MCP tool name the adapter gives an ability. */
	private static function tool( string $ability ): string {
		return str_replace( '/', '-', $ability );
	}

	/** How many tools the server built for the last request carries. */
	private static function built_tool_count(): int {
		return \WP\MCP\Core\McpAdapter::instance()->get_server( Plugin::SLUG )->count_tools();
	}

	private function challenge( bool $token_sent ): string {
		return 'Bearer realm="mcp", ' . ( $token_sent ? 'error="invalid_token", ' : '' ) . 'resource_metadata="' . Metadata::resource_metadata_url() . '"';
	}

	private function counting(): Closure {
		return function () {
			++$this->calls;
			return array();
		};
	}

	private static function post_count(): int {
		return (int) wp_count_posts()->draft;
	}

	public function test_no_token_is_401_with_resource_metadata(): void {
		$reply = $this->rpc( null, 'tools/list' );
		$this->assertSame( 401, $reply['status'] );
		$this->assertSame( $this->challenge( false ), $reply['headers']['WWW-Authenticate'] );
		$this->assertSame( 0, self::built_tool_count(), 'no grant means no tools, never all of them' );
		$exposed = array_map( 'trim', explode( ',', $reply['headers']['Access-Control-Expose-Headers'] ) );
		$this->assertContains( 'WWW-Authenticate', $exposed );
		$this->assertContains( 'Mcp-Session-Id', $exposed );
		$this->assertContains( 'X-WP-Total', $exposed, 'core\'s list survives' );
		$this->assertContains( 'Link', $exposed );

		// A scheme other than Bearer is no token at all.
		$basic = $this->serve( self::ROUTE, array(), 'Basic ' . base64_encode( 'a:b' ) );
		$this->assertSame( 401, $basic['status'] );
		$this->assertSame( $this->challenge( false ), $basic['headers']['WWW-Authenticate'] );
	}

	public function test_mcp_route_allows_the_mcp_request_headers_and_keeps_cores(): void {
		$allowed = static fn( array $reply ) => array_map( 'trim', explode( ',', $reply['headers']['Access-Control-Allow-Headers'] ) );
		$mcp     = $allowed( $this->rpc( null, 'tools/list' ) );
		$this->assertContains( 'Mcp-Session-Id', $mcp );
		$this->assertContains( 'MCP-Protocol-Version', $mcp );
		$this->assertContains( 'Authorization', $mcp, 'core\'s list survives' );
		$this->assertContains( 'Content-Type', $mcp );

		// The control: a core route keeps core's list and gains neither.
		$core = $allowed( $this->serve( '/wp/v2/users/me', null, null, 'GET' ) );
		$this->assertContains( 'Authorization', $core );
		$this->assertNotContains( 'Mcp-Session-Id', $core );
		$this->assertNotContains( 'MCP-Protocol-Version', $core );
	}

	public function test_tools_list_with_valid_bearer(): void {
		$token  = $this->token();
		$served = Tokens::validate_access( $token )->abilities;
		$this->assertContains( 'ai-with-me/create-post', $served );
		$this->assertEqualSets( array_map( array( self::class, 'tool' ), $served ), $this->tool_names( $token ) );
		$this->assertSame( count( $served ), self::built_tool_count() );
	}

	/** The adapter's default server is off: every AI door into the site goes through our grants. */
	public function test_the_adapters_default_server_is_off_and_ours_still_lists_our_tools(): void {
		$token = $this->token();
		$this->assertContains( 'ai-with-me-create-post', $this->tool_names( $token ), 'our server still lists our tools' );
		$this->assertNull( \WP\MCP\Core\McpAdapter::instance()->get_server( 'mcp-adapter-default-server' ), 'no default server is built' );
		$this->assertArrayNotHasKey( '/mcp/mcp-adapter-default-server', rest_get_server()->get_routes(), 'and it has no route' );
		$this->assertArrayHasKey( self::ROUTE, rest_get_server()->get_routes() );
		$this->assertSame( 404, $this->serve( '/mcp/mcp-adapter-default-server', array( 'jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => self::INITIALIZE ), null )['status'] );
		$this->assertFalse( apply_filters( 'mcp_adapter_create_default_server', true ) );
	}

	public function test_initialize_reports_version_contract_and_features_and_starts_a_session(): void {
		$reply = $this->rpc( $this->token(), 'initialize', self::INITIALIZE );
		$this->assertSame( 200, $reply['status'], (string) wp_json_encode( $reply['body'] ) );
		$result = $reply['body']['result'];
		$this->assertSame( Plugin::VERSION, $result['serverInfo']['version'] );
		$this->assertSame(
			array(
				'version'  => Plugin::VERSION,
				'contract' => Features::CONTRACT,
				'features' => array( 'read', 'drafts', 'images', 'terms', 'publish' ),
			),
			$result['_meta'][ Server::META_KEY ]
		);
		$this->assertNotEmpty( $reply['headers']['Mcp-Session-Id'] );
		$this->assertStringContainsString( 'Mcp-Session-Id', $reply['headers']['Access-Control-Expose-Headers'] );
	}

	public function test_outside_contract_and_switched_off_feature_abilities_are_never_listed(): void {
		$this->register_outside( 'acme/outsider', 'ai-with-me-read' );
		$this->assertTrue( $this->add_feature( self::addon_feature() ) );
		$approvals   = self::approve( array( 'ai-with-me/site-info', 'ai-with-me/create-post', 'acme/remember' ) );
		$approvals[] = array(
			'provider'    => $approvals[0]['provider'],
			'feature'     => 'read',
			'name'        => 'acme/outsider',
			'destructive' => false,
		);
		$token       = $this->token( $approvals );

		$this->assertEqualSets( array( 'ai-with-me-site-info', 'ai-with-me-create-post' ), $this->tool_names( $token ) );

		// The control: switched on, the approved add-on tool is listed; the outsider never is.
		$this->switch_feature( 'notes', true );
		$this->assertEqualSets( array( 'ai-with-me-site-info', 'ai-with-me-create-post', 'acme-remember' ), $this->tool_names( $token ) );

		$this->switch_feature( 'drafts', false );
		$this->assertEqualSets( array( 'ai-with-me-site-info', 'acme-remember' ), $this->tool_names( $token ) );
	}

	public function test_tools_call_of_other_category_ability_is_refused(): void {
		// A category of its own (register_outside makes it): the adapter's `mcp-adapter` one exists only with its default
		// server, which is off.
		$this->register_outside( 'acme/outsider', 'acme-outside', $this->counting() );
		$token = $this->token();

		foreach ( array( 'acme-outsider', 'acme/outsider' ) as $name ) {
			$reply = $this->call( $token, $name );
			$this->assertSame( -32602, $reply['body']['error']['code'], $name );
		}
		// Nor through the adapter's own execute tool, which this server does not carry.
		$reply = $this->call( $token, 'mcp-adapter-execute-ability', array( 'ability_name' => 'acme/outsider' ) );
		$this->assertSame( -32602, $reply['body']['error']['code'] );
		$this->assertSame( 0, $this->calls );

		// The control: the ability runs when called directly.
		wp_get_ability( 'acme/outsider' )->execute();
		$this->assertSame( 1, $this->calls );
	}

	public function test_tools_call_of_switched_off_feature_ability_is_refused(): void {
		$token  = $this->token();
		$before = self::post_count();
		$this->switch_feature( 'drafts', false );

		$reply = $this->call(
			$token,
			'ai-with-me-create-post',
			array(
				'title'    => 'Off',
				'markdown' => 'Body',
			)
		);
		$this->assertSame( -32602, $reply['body']['error']['code'] );
		$this->assertSame( $before, self::post_count() );
	}

	public function test_addon_ability_not_on_the_grant_is_not_served(): void {
		$tools = array(
			'acme/remember' => array(
				'execute_callback'    => $this->counting(),
				'permission_callback' => static fn() => true,
			),
			'acme/forget'   => self::handlers(),
		);
		$this->assertTrue( $this->add_feature( self::addon_feature( array( 'tools' => $tools ) ) ) );
		$this->switch_feature( 'notes', true );

		$core_only = $this->token( self::approve( array( 'ai-with-me/site-info' ) ) );
		$this->assertSame( array( 'ai-with-me-site-info' ), $this->tool_names( $core_only ) );
		$this->assertSame( -32602, $this->call( $core_only, 'acme-remember' )['body']['error']['code'] );
		$this->assertSame( 0, $this->calls );

		// The control: a grant that approved it is served it.
		$approved = $this->token( self::approve( array( 'ai-with-me/site-info', 'acme/remember' ) ) );
		$this->assertContains( 'acme-remember', $this->tool_names( $approved ) );
		$this->assertFalse( $this->call( $approved, 'acme-remember' )['body']['result']['isError'] );
		$this->assertSame( 1, $this->calls );
	}

	public function test_bearer_is_not_accepted_on_core_routes(): void {
		$token  = $this->token();
		$before = self::post_count();

		$me = $this->serve( '/wp/v2/users/me', null, 'Bearer ' . $token, 'GET' );
		$this->assertSame( 401, $me['status'] );
		$this->assertArrayNotHasKey( 'WWW-Authenticate', $me['headers'] );
		$this->assertStringNotContainsString( 'Mcp-Session-Id', $me['headers']['Access-Control-Expose-Headers'], 'only the MCP route adds ours' );

		$create = $this->serve(
			'/wp/v2/posts',
			array(
				'title'  => 'Through core',
				'status' => 'draft',
			),
			'Bearer ' . $token
		);
		$this->assertSame( 401, $create['status'] );
		$this->assertSame( $before, self::post_count() );
		$this->assertSame( 0, get_current_user_id() );

		// The control: the same token signs in on the MCP route.
		$this->assertNotEmpty( $this->tool_names( $token ) );
	}

	public function test_bearer_is_not_accepted_through_rest_route_query(): void {
		$token = $this->token();
		$_GET  = array( 'rest_route' => '/wp/v2/users/me' );
		$me    = $this->serve( '/wp/v2/users/me', null, 'Bearer ' . $token, 'GET', array( 'REQUEST_URI' => '/?rest_route=%2Fwp%2Fv2%2Fusers%2Fme' ) );
		$this->assertSame( 401, $me['status'] );
		$this->assertSame( 0, get_current_user_id() );
	}

	public function test_bearer_is_not_accepted_when_mcp_path_is_smuggled_in_the_query(): void {
		$token = $this->token();
		$uris  = array(
			'/wp-json/wp/v2/users/me?x=/wp-json/ai-with-me/v1/mcp',
			'/wp-json/wp/v2/users/me?rest_route=/ai-with-me/v1/mcp',
			'/wp-json/wp/v2/users/me/ai-with-me/v1/mcp/..',
		);
		foreach ( $uris as $uri ) {
			$_GET = array( 'x' => '/wp-json/ai-with-me/v1/mcp' );
			$me   = $this->serve( '/wp/v2/users/me', null, 'Bearer ' . $token, 'GET', array( 'REQUEST_URI' => $uri ) );
			$this->assertSame( 401, $me['status'], $uri );
			$this->assertSame( 0, get_current_user_id(), $uri );
		}
	}

	public function test_batch_cannot_reach_the_mcp_route_or_use_the_bearer(): void {
		$token  = $this->token();
		$before = self::post_count();
		$reply  = $this->serve(
			'/batch/v1',
			array(
				'requests' => array(
					array(
						'method' => 'POST',
						'path'   => self::ROUTE,
						'body'   => array(
							'jsonrpc' => '2.0',
							'id'      => 1,
							'method'  => 'tools/list',
						),
					),
					array(
						'method' => 'POST',
						'path'   => '/wp/v2/posts',
						'body'   => array( 'title' => 'Through batch' ),
					),
				),
			),
			'Bearer ' . $token
		);
		$this->assertSame( 207, $reply['status'], (string) wp_json_encode( $reply['body'] ) );
		$this->assertSame( 'rest_batch_not_allowed', $reply['body']['responses'][0]['body']['code'] );
		$this->assertSame( 401, $reply['body']['responses'][1]['status'] );
		$this->assertSame( $before, self::post_count() );
		$this->assertSame( 0, get_current_user_id() );
	}

	public function test_token_in_redirect_http_authorization_is_read(): void {
		$token = $this->token();
		$names = $this->tool_names( $token );
		$this->assertNotEmpty( $names );

		// The server passes the header on only as REDIRECT_HTTP_AUTHORIZATION.
		$moved = array(
			'HTTP_AUTHORIZATION'          => null,
			'REDIRECT_HTTP_AUTHORIZATION' => 'Bearer ' . $token,
		);
		$this->assertEqualSets( $names, $this->tool_names( $token, $moved ) );
		$this->assertSame( 401, $this->rpc( null, 'tools/list' )['status'], 'the control: no header at all' );

		// token_from reads it even when the request object carries no Authorization header.
		$_SERVER['REDIRECT_HTTP_AUTHORIZATION'] = 'Bearer ' . $token;
		$this->assertSame( $token, BearerAuth::token_from( new WP_REST_Request( 'POST', self::ROUTE ) ) );
		$_SERVER['REDIRECT_HTTP_AUTHORIZATION'] = 'Basic ' . base64_encode( 'a:b' );
		$this->assertNull( BearerAuth::token_from( new WP_REST_Request( 'POST', self::ROUTE ) ) );
	}

	public function test_revoked_token_is_401_with_invalid_token(): void {
		$token = $this->token();
		$this->assertNotEmpty( $this->tool_names( $token ) );
		Tokens::revoke_grant( Tokens::validate_access( $token )->grant_id );

		$reply = $this->rpc( $token, 'tools/list' );
		$this->assertSame( 401, $reply['status'] );
		$this->assertSame( $this->challenge( true ), $reply['headers']['WWW-Authenticate'] );
		$this->assertSame( 0, self::built_tool_count() );

		$unknown = $this->rpc( 'not-a-token', 'tools/list' );
		$this->assertSame( 401, $unknown['status'] );
		$this->assertSame( $this->challenge( true ), $unknown['headers']['WWW-Authenticate'] );
	}

	public function test_a_token_sent_elsewhere_does_not_stamp_last_used_and_the_mcp_route_does(): void {
		global $wpdb;
		$token = $this->token();
		$access = Tokens::validate_access( $token, false );
		$grant  = $access->grant_id;
		$stamp = static fn() => $wpdb->get_var( $wpdb->prepare( "SELECT last_used FROM {$wpdb->prefix}aiwm_grants WHERE id = %d", $grant ) ); // phpcs:ignore WordPress.DB
		$this->assertNull( $stamp() );

		$this->serve( '/wp/v2/users/me', null, 'Bearer ' . $token, 'GET' );
		$this->assertNull( $stamp(), 'the tool-list lookup on another route writes nothing' );

		$this->assertNotEmpty( $this->tool_names( $token ) );
		$this->assertNotNull( $stamp() );
	}

	public function test_a_refresh_token_or_an_expired_access_token_is_401_with_no_tools(): void {
		global $wpdb;
		$grant = Tokens::create_grant( $this->client_id, $this->editor, Features::approvals( Features::listed() ), Ceiling::highest( $this->editor ) );
		$pair  = Tokens::issue_pair( $grant, null );
		$this->assertNotEmpty( $this->tool_names( $pair['access_token'] ), 'the control: the access token works' );

		$expired = Tokens::issue_pair( $grant, null )['access_token'];
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->update( "{$wpdb->prefix}aiwm_tokens", array( 'expires_at' => gmdate( 'Y-m-d H:i:s', time() - 1 ) ), array( 'token_hash' => hash( 'sha256', $expired ) ) );

		foreach ( array( 'refresh' => $pair['refresh_token'], 'expired' => $expired ) as $why => $token ) {
			$reply = $this->rpc( $token, 'tools/list' );
			$this->assertSame( 401, $reply['status'], $why );
			$this->assertSame( $this->challenge( true ), $reply['headers']['WWW-Authenticate'], $why );
			$this->assertSame( 0, self::built_tool_count(), $why );
		}
	}

	/** Runs $fn with error_log pointed at a fresh file; returns the lines written. */
	private static function logged( Closure $fn ): array {
		$file   = wp_tempnam( 'aiwm-log' );
		$before = ini_set( 'error_log', $file ); // phpcs:ignore WordPress.PHP.IniSet
		try {
			$fn();
		} finally {
			ini_set( 'error_log', (string) $before ); // phpcs:ignore WordPress.PHP.IniSet
		}
		$lines = array_filter( explode( "\n", (string) file_get_contents( $file ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		wp_delete_file( $file );
		return array_values( $lines );
	}

	public function test_nothing_a_stranger_can_cause_is_logged(): void {
		$token = $this->token( self::approve( array( 'ai-with-me/site-info' ) ) );
		$lines = self::logged(
			function () use ( $token ) {
				$this->assertSame( 401, $this->rpc( null, 'tools/list' )['status'] );
				$this->assertSame( 401, $this->rpc( 'not-a-token', 'tools/list' )['status'] );
				$this->assertSame( -32602, $this->call( $token, 'ai-with-me-create-post' )['body']['error']['code'] );
				$this->assertSame( 400, $this->serve( self::ROUTE, null, 'Bearer ' . $token )['status'] );
			}
		);
		$this->assertSame( array(), $lines );
	}

	public function test_an_internal_error_logs_one_line_without_request_data(): void {
		$token = $this->token();
		// A fault inside the sign-in check: signing the token's user in throws.
		add_action(
			'set_current_user',
			function () {
				if ( get_current_user_id() === $this->editor ) {
					throw new RuntimeException( 'marker-from-the-handler' );
				}
			}
		);
		$lines = self::logged(
			function () use ( $token ) {
				$reply = $this->serve( self::ROUTE, array( 'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list' ), 'Bearer ' . $token );
				$this->assertSame( 401, $reply['status'] );
			}
		);
		// One line per run of the check: WordPress runs it for the dispatch and again per method for the Allow header.
		$this->assertCount( 4, $lines );
		foreach ( $lines as $line ) {
			$this->assertMatchesRegularExpression( '/^\[[^\]]+\] AI With Me MCP: internal error: the sign-in check failed\.$/', $line );
		}

		// The handler never writes the adapter's message or context, whatever they carry.
		$lines = self::logged(
			static function () use ( $token ) {
				$handler = new \AIWithMe\Mcp\QuietErrorHandler();
				$handler->log( 'Tool not found', array( 'tool_name' => $token ) );
				$handler->log( 'Error calling tool', array( 'exception' => $token ) );
			}
		);
		$this->assertSame( array(), array_filter( $lines, static fn( $l ) => str_contains( $l, $token ) ) );
		$this->assertCount( 1, $lines );
		$this->assertStringEndsWith( 'AI With Me MCP: internal error: a tool failed.', $lines[0] );
	}

	public function test_an_ability_that_fails_to_become_a_tool_logs_one_fixed_line(): void {
		$token = $this->token();
		// The adapter 0.7.2 reports a failed conversion with McpTool::fromAbility's own message (here the name filter's
		// "Filter returned invalid MCP tool name: ..."), which starts with nothing in the INTERNAL table. Its context tag
		// "McpTool::fromAbility::<ability>" is what marks it.
		$break = static fn( $name, $ability ) => 'ai-with-me/site-info' === $ability->get_name() ? 'not a valid name!' : $name;
		add_filter( 'mcp_adapter_tool_name', $break, 10, 2 );
		// One request builds the server once (rpc() would send two: initialize, then the method).
		$one   = fn() => $this->serve( self::ROUTE, array( 'jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => self::INITIALIZE ), 'Bearer ' . $token );
		$lines = self::logged(
			function () use ( $one ) {
				$this->assertSame( 200, $one()['status'] );
			}
		);
		remove_filter( 'mcp_adapter_tool_name', $break, 10 );
		$this->assertCount( 1, $lines, 'one line per request' );
		$this->assertMatchesRegularExpression( '/^\[[^\]]+\] AI With Me MCP: internal error: an ability could not be made into a tool\.$/', $lines[0] );

		// The control: the same request with the filter gone logs nothing.
		$this->assertSame( array(), self::logged( $one ) );

		// The line comes from the adapter's list-entry tag, never the message or a named value, so a stranger calling a
		// tool named like the tag, or text like the converter's message, stays silent.
		$lines = self::logged(
			static function () {
				$handler = new \AIWithMe\Mcp\QuietErrorHandler();
				$handler->log( 'Filter returned invalid MCP tool name: x', array( 'tool_name' => 'x' ) );
				$handler->log( 'Tool not found', array( 'tool_name' => 'McpTool::fromAbility::x' ) );
			}
		);
		$this->assertSame( array(), $lines );
	}

	public function test_demoted_user_token_cannot_write(): void {
		$token = $this->token();
		$input = array(
			'title'    => 'Draft',
			'markdown' => 'Body',
		);
		$this->assertFalse( $this->call( $token, 'ai-with-me-create-post', $input )['body']['result']['isError'] );
		$before = self::post_count();

		( new WP_User( $this->editor ) )->set_role( 'subscriber' );
		$reply = $this->call( $token, 'ai-with-me-create-post', $input );
		$this->assertSame( 401, $reply['status'] );
		$this->assertSame( $this->challenge( true ), $reply['headers']['WWW-Authenticate'] );
		$this->assertSame( $before, self::post_count() );
		$this->assertSame( 0, get_current_user_id() );
	}

	public function test_tool_list_and_sign_in_come_from_the_same_grant(): void {
		$listed = $this->token();
		$other  = $this->token( null, self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $listed;
		BearerAuth::peek_grant_abilities();

		$request = new WP_REST_Request( 'POST', self::ROUTE );
		$request->set_header( 'Authorization', 'Bearer ' . $other );
		$this->assertWPError( BearerAuth::transport_permission( $request ) );
		$this->assertSame( 0, get_current_user_id() );

		// The control: the token the list was chosen for signs in.
		$request->set_header( 'Authorization', 'Bearer ' . $listed );
		$this->assertTrue( BearerAuth::transport_permission( $request ) );
		$this->assertSame( $this->editor, get_current_user_id() );
	}

	public function test_connection_is_the_tokens_grant_client_name_and_client_id(): void {
		$seen  = array();
		$tools = array(
			'acme/remember' => array(
				'execute_callback'    => static function () use ( &$seen ) {
					$seen[] = Connection::current();
					return array();
				},
				'permission_callback' => static fn() => true,
			),
			'acme/forget'   => self::handlers(),
		);
		$this->assertTrue( $this->add_feature( self::addon_feature( array( 'tools' => $tools ) ) ) );
		$this->switch_feature( 'notes', true );
		$token = $this->token();
		$access = Tokens::validate_access( $token, false );
		$grant  = $access->grant_id;

		// The full route: the dispatch and the Allow header each run the permission check before the tool does.
		$this->assertFalse( $this->call( $token, 'acme-remember' )['body']['result']['isError'] );
		$this->assertSame(
			array(
				array(
					'grant_id'    => $grant,
					'client_name' => 'Example App',
					'client_id'   => $access->client_id,
				),
			),
			$seen
		);
	}

	public function test_connection_is_null_in_process(): void {
		$this->assertNull( Connection::current() );
		$seen  = 'unset';
		$tools = array(
			'acme/remember' => array(
				'execute_callback'    => static function () use ( &$seen ) {
					$seen = Connection::current();
					return array();
				},
				'permission_callback' => static fn() => true,
			),
			'acme/forget'   => self::handlers(),
		);
		$this->assertTrue( $this->add_feature( self::addon_feature( array( 'tools' => $tools ) ) ) );
		wp_set_current_user( $this->editor );
		wp_get_ability( 'acme/remember' )->execute( array() );
		$this->assertNull( $seen );
	}

	public function test_connection_is_null_after_a_refused_token(): void {
		$listed = $this->token();
		$other  = $this->token( null, self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $listed;
		BearerAuth::peek_grant_abilities();
		$request = new WP_REST_Request( 'POST', self::ROUTE );
		$request->set_header( 'Authorization', 'Bearer ' . $listed );
		$this->assertTrue( BearerAuth::transport_permission( $request ) );
		$this->assertSame( Tokens::validate_access( $listed, false )->grant_id, Connection::current()['grant_id'] );

		$request->set_header( 'Authorization', 'Bearer ' . $other );
		$this->assertWPError( BearerAuth::transport_permission( $request ) );
		$this->assertNull( Connection::current() );
	}

	public function test_connection_cannot_be_set_from_outside(): void {
		$public = static fn( string $class ) => array_map( static fn( $m ) => $m->getName(), ( new ReflectionClass( $class ) )->getMethods( ReflectionMethod::IS_PUBLIC ) );
		// memory_levels (#113) only reads the signed-in connection; nothing on Connection sets one.
		$this->assertSame( array( 'current', 'memory_levels' ), $public( Connection::class ) );
		$this->assertTrue( ( new ReflectionProperty( BearerAuth::class, 'connection' ) )->isPrivate() );
		$this->assertNotContains( 'set_connection', $public( BearerAuth::class ) );
	}

	public function test_tools_call_create_post_returns_edit_and_preview_links(): void {
		$reply = $this->call(
			$this->token(),
			'ai-with-me-create-post',
			array(
				'title'    => 'Linked',
				'markdown' => 'Body',
			)
		);
		$this->assertSame( 200, $reply['status'] );
		$result = $reply['body']['result'];
		$this->assertFalse( $result['isError'] );
		$post = get_post( $result['structuredContent']['id'] );
		$this->assertSame( 'draft', $post->post_status );
		$this->assertSame( $this->editor, (int) $post->post_author );
		$this->assertSame( 0, get_current_user_id(), 'signed out after the dispatch' );
		wp_set_current_user( $this->editor ); // The expected links, as the person sees them.
		$this->assertSame( get_edit_post_link( $post->ID, 'raw' ), $result['structuredContent']['edit_link'] );
		$this->assertSame( get_preview_post_link( $post ), $result['structuredContent']['preview_link'] );
	}

	public function test_a_refusal_on_a_published_post_carries_the_edit_link_to_the_client(): void {
		$post  = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$reply = $this->call(
			$this->token(),
			'ai-with-me-update-post',
			array(
				'post_id' => $post,
				'title'   => 'Changed',
			)
		);
		$this->assertSame( 200, $reply['status'] );
		$result = $reply['body']['result'];
		$this->assertTrue( $result['isError'] );
		$text = implode( "\n", array_column( $result['content'], 'text' ) );
		wp_set_current_user( $this->editor ); // The expected link, as the person sees it; the request signed them out.
		$this->assertStringContainsString( get_edit_post_link( $post, 'raw' ), $text );
	}

	// The role ceiling (#107): every tool call is held to it at the capability layer, never above the person.

	/**
	 * Registers the add-on tool acme/remember, which reports what its caller may do: each of $caps for the signed-in
	 * user, and manage_options for $bystander, who is not the connection's user.
	 *
	 * @param string[] $caps Capabilities, or [cap, id] pairs for a meta capability on an object.
	 * @return Closure Returns what the last call saw.
	 */
	private function cap_probe( array $caps, int $bystander ): Closure {
		$seen  = array();
		$tools = array(
			'acme/remember' => array(
				'execute_callback'    => static function () use ( &$seen, $caps, $bystander ) {
					foreach ( $caps as $cap ) {
						$key          = is_array( $cap ) ? implode( ':', $cap ) : $cap;
						$seen[ $key ] = is_array( $cap ) ? current_user_can( ...$cap ) : current_user_can( $cap );
					}
					$seen['bystander:manage_options'] = user_can( $bystander, 'manage_options' );
					return array();
				},
				'permission_callback' => static fn() => true,
			),
			'acme/forget'   => self::handlers(),
		);
		$this->assertTrue( $this->add_feature( self::addon_feature( array( 'tools' => $tools ) ) ) );
		$this->switch_feature( 'notes', true );
		return static function () use ( &$seen ) {
			return $seen;
		};
	}

	/** What the probe saw on one tools/call with $token. */
	private function probe( string $token, Closure $seen ): array {
		$reply = $this->call( $token, 'acme-remember' );
		$this->assertFalse( $reply['body']['result']['isError'], (string) wp_json_encode( $reply['body'] ) );
		return $seen();
	}

	private function grant_id( string $token ): int {
		return Tokens::validate_access( $token, false )->grant_id;
	}

	/**
	 * A token whose ceiling is $role even when that is above its person: no grant can be made so (create_grant
	 * refuses it), but the upgrade gives administrator to every connection that existed before ceilings.
	 */
	private function token_above( int $user, string $role ): string {
		global $wpdb;
		$token = $this->token( null, $user );
		$wpdb->update( $wpdb->prefix . 'aiwm_grants', array( 'role' => $role ), array( 'id' => $this->grant_id( $token ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return $token;
	}

	private function switch_publish_on( string $token ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->update( $wpdb->prefix . 'aiwm_grants', array( 'publish_on' => gmdate( 'Y-m-d H:i:s' ) ), array( 'id' => $this->grant_id( $token ) ) );
	}

	/**
	 * Two separately registered clients named "Claude": the real one (Author) and a lookalike (Drafts only), in both
	 * orders. A raise to Editor and Let it publish on the visible top row change only that row's client; the other keeps
	 * its role and closed gate, and a real tool call through its token cannot publish. A raise never reaches an older
	 * grant of the same client either.
	 */
	public function test_controls_on_the_top_row_change_only_its_own_client_in_either_order(): void {
		global $wpdb;
		$col    = static fn( string $field, int $id ) => $wpdb->get_var( $wpdb->prepare( "SELECT {$field} FROM %i WHERE id = %d", $wpdb->prefix . 'aiwm_grants', $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$all    = Features::approvals( Features::listed() );
		$client = static fn( string $name ) => Clients::register(
			array(
				'client_name'   => $name,
				'redirect_uris' => array( 'https://claude.ai/api/mcp/auth_callback' ),
			)
		)['client_id'];
		$closed = static function ( int $user, string $role ) use ( $client, $all, $wpdb ): int {
			$g = Tokens::create_grant( $client( 'Claude' ), $user, $all, $role );
			$wpdb->update( $wpdb->prefix . 'aiwm_grants', array( 'publish_on' => null ), array( 'id' => $g ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			return $g;
		};
		foreach ( array( 'A: real first' => true, 'B: lookalike first' => false ) as $order => $real_first ) {
			$user = self::factory()->user->create( array( 'role' => 'editor' ) );
			if ( $real_first ) {
				$real = $closed( $user, 'author' );
				$fake = $closed( $user, 'drafts' );
			} else {
				$fake = $closed( $user, 'drafts' );
				$real = $closed( $user, 'author' );
			}
			$rows = Connections::rows( $user );
			$this->assertCount( 1, $rows, "{$order}: one name row" );
			$top   = $rows[0]['grant_id'];
			$other = $top === $real ? $fake : $real;
			$this->assertSame( $real_first ? $fake : $real, $top, "{$order}: the newest client is the top row" );
			$this->assertSame( $real_first ? 'drafts' : 'author', $rows[0]['role'], "{$order}: the top row shows its own role, not a maximum" );
			$before = array( $col( 'role', $other ), $col( 'publish_on', $other ) );

			wp_set_current_user( $user );
			$this->assertTrue( Connections::set_role( $top, $user, 'editor' ), $order );
			$this->assertTrue( Connections::open_publishing( $top, $user ), $order );
			$this->assertSame( 'editor', $col( 'role', $top ), $order );
			$this->assertNotNull( $col( 'publish_on', $top ), $order );
			$this->assertSame( $before, array( $col( 'role', $other ), $col( 'publish_on', $other ) ), "{$order}: the other client is unchanged" );
			$this->assertNull( $col( 'publish_on', $other ), $order );

			$id     = self::factory()->post->create(
				array(
					'post_author' => $user,
					'post_status' => 'draft',
				)
			);
			$theirs = Tokens::issue_pair( $other, null )['access_token'];
			$reply  = $this->call( $theirs, 'ai-with-me-publish-post', array( 'post_id' => $id ) )['body'];
			// Drafts only is not served the tool; an Author with its switch closed is, and is refused at call time (#352).
			if ( 'drafts' === $col( 'role', $other ) ) {
				$this->assertSame( -32602, $reply['error']['code'], $order );
			} else {
				$this->assertTrue( $reply['result']['isError'], $order );
				$this->assertStringContainsString( 'Publishing is off for this app.', implode( "\n", array_column( $reply['result']['content'], 'text' ) ), $order );
			}
			$this->assertSame( 'draft', get_post_status( $id ), "{$order}: the other client cannot publish" );
			$mine = Tokens::issue_pair( $top, null )['access_token'];
			$this->assertFalse( $this->call( $mine, 'ai-with-me-publish-post', array( 'post_id' => $id ) )['body']['result']['isError'], $order );
			$this->assertSame( 'publish', get_post_status( $id ), "{$order}: the top row's client publishes" );
		}

		// The same client_id: a raise changes only the posted grant, never its older one, which has its own row.
		$same  = $client( 'Muse' );
		$older = Tokens::create_grant( $same, $this->editor, $all, 'drafts' );
		$later = Tokens::create_grant( $same, $this->editor, $all, 'drafts' );
		wp_set_current_user( $this->editor );
		$this->assertTrue( Connections::set_role( $later, $this->editor, 'editor' ) );
		$this->assertSame( 'editor', $col( 'role', $later ) );
		$this->assertNull( $col( 'publish_on', $later ), 'a raise never opens publishing (#288)' );
		$this->assertTrue( Connections::open_publishing( $later, $this->editor ) );
		$this->assertNotNull( $col( 'publish_on', $later ) );
		$this->assertSame( 'drafts', $col( 'role', $older ), 'the older grant of the same client is its own row' );
		$this->assertNull( $col( 'publish_on', $older ) );
	}

	public function test_a_drafts_ceiling_for_an_administrator_writes_drafts_and_never_publishes(): void {
		$admin  = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$caps   = array( 'edit_posts', 'publish_posts', 'manage_options', 'edit_others_posts', 'upload_files' );
		$seen   = $this->cap_probe( $caps, self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$drafts = $this->token( null, $admin, 'drafts' );
		$this->switch_publish_on( $drafts ); // The switch on, as a forced worst case: the ceiling still holds.

		$created = $this->call(
			$drafts,
			'ai-with-me-create-post',
			array(
				'title'    => 'Draft',
				'markdown' => 'Body',
			)
		)['body']['result'];
		$this->assertFalse( $created['isError'] );
		$id = $created['structuredContent']['id'];
		$this->assertSame( 'draft', get_post_status( $id ) );

		$this->assertNotContains( 'ai-with-me-publish-post', $this->tool_names( $drafts ), 'drafts is not served publishing' );
		$this->assertSame( -32602, $this->call( $drafts, 'ai-with-me-publish-post', array( 'post_id' => $id ) )['body']['error']['code'] );
		$this->assertSame( 'draft', get_post_status( $id ) );
		$this->assertSame(
			array(
				'edit_posts'               => true,
				'publish_posts'            => false,
				'manage_options'           => false,
				'edit_others_posts'        => false,
				'upload_files'             => true, // Core's Images feature works on drafts.
				'bystander:manage_options' => true,
			),
			$this->probe( $drafts, $seen ),
			'another administrator, checked by the same tool, is not narrowed'
		);

		// The other direction: an author ceiling with the switch on publishes the same draft.
		$author = $this->token( null, $admin, 'author' );
		$this->switch_publish_on( $author );
		$this->assertContains( 'ai-with-me-publish-post', $this->tool_names( $author ) );
		$this->assertFalse( $this->call( $author, 'ai-with-me-publish-post', array( 'post_id' => $id ) )['body']['result']['isError'] );
		$this->assertSame( 'publish', get_post_status( $id ) );
	}

	public function test_no_ceiling_gives_upload_files_to_a_person_without_it(): void {
		$contributor = self::factory()->user->create( array( 'role' => 'contributor' ) );
		$seen        = $this->cap_probe( array( 'edit_posts', 'upload_files' ), $this->editor );
		foreach ( array_keys( Ceiling::ROLES ) as $role ) {
			$got = $this->probe( $this->token_above( $contributor, $role ), $seen );
			$this->assertTrue( $got['edit_posts'], $role );
			$this->assertFalse( $got['upload_files'], $role );
		}
	}

	public function test_an_author_ceiling_publishes_its_own_post_but_cannot_edit_anothers(): void {
		$admin   = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$theirs  = self::factory()->post->create( array( 'post_status' => 'draft', 'post_author' => $this->editor, 'post_title' => 'Theirs' ) );
		$mine    = self::factory()->post->create( array( 'post_status' => 'draft', 'post_author' => $admin, 'post_title' => 'Mine' ) );
		$author  = $this->token( null, $admin, 'author' );
		$this->switch_publish_on( $author );
		$changed = fn( string $token, int $id ) => $this->call( $token, 'ai-with-me-update-post', array( 'post_id' => $id, 'title' => 'Changed' ) )['body']['result']['isError'];

		$this->assertFalse( $this->call( $author, 'ai-with-me-publish-post', array( 'post_id' => $mine ) )['body']['result']['isError'] );
		$this->assertSame( 'publish', get_post_status( $mine ) );
		$this->assertTrue( $changed( $author, $theirs ) );
		$this->assertSame( 'Theirs', get_post( $theirs )->post_title );
		$this->assertTrue( $this->call( $author, 'ai-with-me-publish-post', array( 'post_id' => $theirs ) )['body']['result']['isError'] );
		$this->assertSame( 'draft', get_post_status( $theirs ) );

		// The other direction: an editor ceiling edits the same post.
		$this->assertFalse( $changed( $this->token( null, $admin, 'editor' ), $theirs ) );
		$this->assertSame( 'Changed', get_post( $theirs )->post_title );
	}

	public function test_an_editor_ceiling_edits_others_posts_but_cannot_manage_the_site(): void {
		$admin  = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$post   = self::factory()->post->create( array( 'post_author' => $this->editor ) );
		$caps   = array( 'edit_others_posts', array( 'edit_post', $post ), 'manage_options', 'install_plugins', 'activate_plugins', 'edit_users' );
		$seen   = $this->cap_probe( $caps, $admin );
		$editor = $this->probe( $this->token( null, $admin, 'editor' ), $seen );
		$this->assertTrue( $editor['edit_others_posts'] );
		$this->assertTrue( $editor[ 'edit_post:' . $post ] );
		foreach ( array( 'manage_options', 'install_plugins', 'activate_plugins', 'edit_users' ) as $cap ) {
			$this->assertFalse( $editor[ $cap ], $cap );
		}

		// The other direction: an administrator ceiling narrows nothing for an administrator.
		$full = $this->probe( $this->token( null, $admin, 'administrator' ), $seen );
		foreach ( array( 'manage_options', 'install_plugins', 'activate_plugins', 'edit_users' ) as $cap ) {
			$this->assertTrue( $full[ $cap ], $cap );
		}
	}

	public function test_an_administrator_ceiling_adds_nothing_above_the_person(): void {
		$seen = $this->cap_probe( array( 'manage_options', 'install_plugins', 'edit_others_posts' ), $this->editor );
		$got  = $this->probe( $this->token_above( $this->editor, 'administrator' ), $seen );
		$this->assertFalse( $got['manage_options'] );
		$this->assertFalse( $got['install_plugins'] );
		$this->assertTrue( $got['edit_others_posts'], 'what the editor has is kept' );
		// And a lower ceiling still lowers it.
		$this->assertFalse( $this->probe( $this->token( null, $this->editor, 'author' ), $seen )['edit_others_posts'] );
	}

	public function test_the_ceiling_ends_with_the_request_and_never_reaches_a_cookie_request(): void {
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$seen  = $this->cap_probe( array( 'manage_options' ), $admin );
		$this->assertFalse( $this->probe( $this->token( null, $admin, 'drafts' ), $seen )['manage_options'] );

		// The same PHP process, next: the administrator's own wp-admin request, signed in by cookie. Nobody is left
		// signed in, so switching to the administrator really switches (and would re-read any lingering ceiling).
		$this->assertSame( 0, get_current_user_id() );
		$this->assertFalse( has_filter( 'user_has_cap', array( Ceiling::class, 'narrow' ) ) );
		$this->assertFalse( has_filter( 'map_meta_cap', array( Ceiling::class, 'refuse' ) ) );
		$this->assertNull( Connection::current() );
		wp_set_current_user( $admin );
		$this->assertTrue( current_user_can( 'manage_options' ) );
		$this->assertTrue( current_user_can( 'publish_posts' ) );
	}

	public function test_a_refused_token_leaves_no_ceiling_behind(): void {
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$token = $this->token( null, $admin, 'drafts' );
		$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $token;
		BearerAuth::peek_grant_abilities();
		$request = new WP_REST_Request( 'POST', self::ROUTE );
		$request->set_header( 'Authorization', 'Bearer ' . $token );
		$this->assertTrue( BearerAuth::transport_permission( $request ) );
		$this->assertFalse( current_user_can( 'manage_options' ), 'held while signed in' );

		$request->set_header( 'Authorization', 'Bearer not-a-token' );
		$this->assertWPError( BearerAuth::transport_permission( $request ) );
		$this->assertFalse( has_filter( 'user_has_cap', array( Ceiling::class, 'narrow' ) ) );
		wp_set_current_user( $admin );
		$this->assertTrue( current_user_can( 'manage_options' ) );
	}

	public function test_a_grant_with_an_unknown_ceiling_signs_nobody_in(): void {
		global $wpdb;
		$token = $this->token();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->update( $wpdb->prefix . 'aiwm_grants', array( 'role' => '' ), array( 'id' => $this->grant_id( $token ) ) );
		$this->assertNull( Tokens::validate_access( $token, false ) );
		$this->assertSame( 401, $this->rpc( $token, 'tools/list' )['status'] );
	}

	/** Registers acme/remember to save $content as a draft by $author with wp_insert_post, as an add-on might. */
	private function inserting_probe( string $content, int $author ): Closure {
		$ids   = array();
		$tools = array(
			'acme/remember' => array(
				'execute_callback'    => static function () use ( &$ids, $content, $author ) {
					$ids[] = wp_insert_post(
						array(
							'post_title'   => 'Raw',
							'post_content' => $content,
							'post_status'  => 'draft',
							'post_author'  => $author,
						)
					);
					return array();
				},
				'permission_callback' => static fn() => true,
			),
			'acme/forget'   => self::handlers(),
		);
		$this->assertTrue( $this->add_feature( self::addon_feature( array( 'tools' => $tools ) ) ) );
		$this->switch_feature( 'notes', true );
		return static function () use ( &$ids ) {
			return end( $ids );
		};
	}

	public function test_a_ceiling_without_unfiltered_html_filters_what_a_tool_saves(): void {
		$admin  = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$raw    = '<script>alert(1)</script>hi';
		$last   = $this->inserting_probe( $raw, $admin );
		$stored = function ( string $role ) use ( $admin, $last ): string {
			$this->assertFalse( $this->call( $this->token( null, $admin, $role ), 'acme-remember' )['body']['result']['isError'] );
			return get_post( $last() )->post_content;
		};
		foreach ( array( 'drafts', 'author' ) as $role ) {
			$this->assertStringNotContainsString( '<script>', $stored( $role ), $role );
		}
		// The other direction: ceilings whose role has unfiltered_html (single site: editor, administrator) keep it.
		foreach ( array( 'editor', 'administrator' ) as $role ) {
			$this->assertSame( $raw, $stored( $role ), $role );
		}
	}

	public function test_kses_is_decided_again_when_the_person_was_already_signed_in(): void {
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$token = $this->token( null, $admin, 'drafts' );
		wp_set_current_user( $admin );
		kses_remove_filters(); // What kses_init() left for this administrator: wp_set_current_user() will fire nothing.
		$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $token;
		BearerAuth::peek_grant_abilities();
		$request = new WP_REST_Request( 'POST', self::ROUTE );
		$request->set_header( 'Authorization', 'Bearer ' . $token );
		$this->assertTrue( BearerAuth::transport_permission( $request ) );
		$id = wp_insert_post(
			array(
				'post_title'   => 'Raw',
				'post_content' => '<script>alert(1)</script>hi',
				'post_status'  => 'draft',
			)
		);
		$this->assertStringNotContainsString( '<script>', get_post( $id )->post_content );
		BearerAuth::end( null, null, $request );
		kses_remove_filters();
	}

	public function test_nothing_after_the_dispatch_runs_as_the_person(): void {
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$seen  = $this->cap_probe( array( 'manage_options' ), $admin );
		$after = array();
		$spy   = static function ( $served ) use ( &$after ) {
			$after[] = array( get_current_user_id(), current_user_can( 'manage_options' ) );
			return $served;
		};
		add_filter( 'rest_pre_serve_request', $spy );
		$this->probe( $this->token( null, $admin, 'drafts' ), $seen );
		remove_filter( 'rest_pre_serve_request', $spy );
		$this->assertNotEmpty( $after );
		$this->assertSame( array( 0, false ), end( $after ) );

		// The control: inside the dispatch the person was signed in, under the ceiling.
		$this->assertFalse( $seen()['manage_options'] );
	}

	/**
	 * #352: an app keeps the tool list it got for its whole session, so the publish tools are listed while the switch is
	 * off and the switch is read at call time. Off, the call is refused in plain words; Let it publish works on the
	 * very next call, and Stop publishing stops the very next one, all on one token and one tool list.
	 */
	public function test_publishing_is_listed_while_off_and_the_switch_holds_both_ways_in_the_same_session(): void {
		global $wpdb;
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$first = self::factory()->post->create( array( 'post_status' => 'draft', 'post_author' => $admin ) );
		$next  = self::factory()->post->create( array( 'post_status' => 'draft', 'post_author' => $admin ) );
		$token = $this->token( null, $admin, 'administrator' );
		$grant = $this->grant_id( $token );
		// What the upgrade leaves for a connection whose switch was off: administrator, the gate still closed.
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}aiwm_grants SET publish_on = NULL WHERE id = %d", $grant ) ); // phpcs:ignore WordPress.DB
		$listed = $this->tool_names( $token ); // The one list the app keeps for the session.
		$this->assertContains( 'ai-with-me-publish-post', $listed );
		$this->assertContains( 'ai-with-me-unpublish-post', $listed );
		$refused = function ( int $id ) use ( $token ): void {
			$result = $this->call( $token, 'ai-with-me-publish-post', array( 'post_id' => $id ) )['body']['result'];
			$this->assertTrue( $result['isError'] );
			$this->assertStringContainsString( 'Publishing is off for this app. The person it signs in as can press Let it publish on its row in WordPress, under AI With Me, Your AI apps.', implode( "\n", array_column( $result['content'], 'text' ) ) );
			$this->assertSame( 'draft', get_post_status( $id ) );
		};
		$refused( $first );

		// Re-saving a publishing role does not open it; "Let it publish", the person's recorded act, does, at once.
		$this->assertTrue( \AIWithMe\Admin\Connections::set_role( $grant, $admin, 'editor' ) );
		$refused( $first );
		$this->assertTrue( \AIWithMe\Admin\Connections::open_publishing( $grant, $admin ) );
		$this->assertSame( $listed, $this->tool_names( $token ), 'the list never changes, so there is nothing to reconnect for' );
		$this->assertFalse( $this->call( $token, 'ai-with-me-publish-post', array( 'post_id' => $first ) )['body']['result']['isError'] );
		$this->assertSame( 'publish', get_post_status( $first ) );

		// Stop publishing stops the very next call on the same token, unpublish as well as publish.
		$this->assertTrue( \AIWithMe\Admin\Connections::close_publishing( $grant, $admin ) );
		$refused( $next );
		$result = $this->call( $token, 'ai-with-me-unpublish-post', array( 'post_id' => $first ) )['body']['result'];
		$this->assertTrue( $result['isError'] );
		$this->assertStringContainsString( 'Publishing is off for this app.', implode( "\n", array_column( $result['content'], 'text' ) ) );
		$this->assertSame( 'publish', get_post_status( $first ) );
	}

	public function test_drafts_never_publishes_even_where_contributors_were_given_publish_caps(): void {
		global $wpdb;
		$contributor = get_role( 'contributor' );
		$contributor->add_cap( 'publish_posts' );
		$contributor->add_cap( 'publish_pages' );
		try {
			$admin  = self::factory()->user->create( array( 'role' => 'administrator' ) );
			$id     = self::factory()->post->create( array( 'post_status' => 'draft', 'post_author' => $admin ) );
			$seen   = $this->cap_probe( array( 'edit_posts', 'publish_posts', 'publish_pages' ), $admin );
			$drafts = $this->token( null, $admin, 'drafts' );
			$this->switch_publish_on( $drafts ); // The gate forced open as the worst case: the ceiling still decides.
			$got = $this->probe( $drafts, $seen );
			$this->assertTrue( $got['edit_posts'] );
			$this->assertFalse( $got['publish_posts'] );
			$this->assertFalse( $got['publish_pages'] );
			$this->assertNotContains( 'ai-with-me-publish-post', $this->tool_names( $drafts ) );
			$this->assertSame( -32602, $this->call( $drafts, 'ai-with-me-publish-post', array( 'post_id' => $id ) )['body']['error']['code'] );
			$this->assertSame( 'draft', get_post_status( $id ) );

			// The control: the same site, an author ceiling, publishes.
			$author = $this->token( null, $admin, 'author' );
			$this->switch_publish_on( $author ); // Let it publish, which a new grant needs first (#288).
			$this->assertFalse( $this->call( $author, 'ai-with-me-publish-post', array( 'post_id' => $id ) )['body']['result']['isError'] );
			$this->assertSame( 'publish', get_post_status( $id ) );
		} finally {
			$contributor->remove_cap( 'publish_posts' );
			$contributor->remove_cap( 'publish_pages' );
		}
	}

	public function test_a_tool_call_holds_exactly_the_levels_picked_on_allow(): void {
		$seen = array();
		$this->memory_feature(
			static function () use ( &$seen ) {
				$seen[] = Connection::memory_levels();
				return array();
			}
		);
		$approvals = Features::approvals( Features::listed() );
		$verifier  = 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk';
		$challenge = rtrim( strtr( base64_encode( hash( 'sha256', $verifier, true ) ), '+/', '-_' ), '=' );
		foreach ( array( array( 'public' ), array( 'private' ), array( 'public', 'private' ) ) as $picked ) {
			// What decide() issues and TokenEndpoint turns into a grant, with the person's ticks.
			$code  = AuthCodes::issue( $this->client_id, self::CALLBACK, $challenge, 'site', Metadata::resource_url(), $this->editor, $approvals, 'editor', $picked );
			$c     = AuthCodes::redeem( $code, $this->client_id, self::CALLBACK, $verifier, null );
			$grant = Tokens::create_grant( $this->client_id, $this->editor, $c['abilities'], $c['role'], $c['memory_levels'] );
			$token = Tokens::issue_pair( $grant, null )['access_token'];
			$this->assertFalse( $this->call( $token, 'acme-recall' )['body']['result']['isError'] );
			$this->assertSame( $picked, end( $seen ), wp_json_encode( $picked ) );
		}
	}

	public function test_mcp_route_sends_no_cache(): void {
		foreach ( array( $this->rpc( null, 'tools/list' ), $this->rpc( $this->token(), 'tools/list' ) ) as $reply ) {
			$this->assertStringContainsString( 'no-store', $reply['headers']['Cache-Control'] );
		}
	}

	/**
	 * #344 through a real connection, not a test's stand-in: a write over the MCP route is recorded with its app and
	 * person, the answered request ends its connection, and the same person's own call after it records nothing.
	 */
	public function test_a_write_over_a_connection_is_recorded_and_its_connection_ends_with_the_request(): void {
		global $wpdb;
		$table = $wpdb->prefix . 'aiwm_writes';
		$reply = $this->call( $this->token(), self::tool( Write::CREATE_NAME ), array( 'title' => 'Over MCP', 'markdown' => 'x' ) );
		$this->assertSame( 200, $reply['status'], (string) wp_json_encode( $reply['body'] ) );
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT action, client_name, user_id, done_at FROM %i', $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertCount( 1, $rows, (string) wp_json_encode( $reply['body'] ) );
		$this->assertSame( array( 'create', 'Example App', (string) $this->editor ), array( $rows[0]->action, $rows[0]->client_name, $rows[0]->user_id ) );
		$this->assertNotNull( $rows[0]->done_at, 'done, with its post' );
		$this->assertNull( Connection::current(), 'the answered request ended its connection' );
		wp_set_current_user( $this->editor ); // As a wp-admin screen runs it: signed in, no token.
		$this->assertNotWPError( wp_get_ability( Write::CREATE_NAME )->execute( array( 'title' => 'On the site', 'markdown' => 'x' ) ) );
		$this->assertSame( '1', $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $table ) ), 'no connection, no row' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}
}
