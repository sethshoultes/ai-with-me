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

use AIWithMe\Connection;
use AIWithMe\Features;
use AIWithMe\Mcp\BearerAuth;
use AIWithMe\Mcp\Server;
use AIWithMe\OAuth\Clients;
use AIWithMe\OAuth\Metadata;
use AIWithMe\OAuth\Tokens;
use AIWithMe\Plugin;
use AIWithMe\Schema;

class McpServerTest extends WP_UnitTestCase {

	use Aiwm_Feature_Fixtures;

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

	/** An access token on a new grant approving $approvals (default: everything listed now). */
	private function token( ?array $approvals = null, ?int $user = null ): string {
		$grant = Tokens::create_grant( $this->client_id, $user ?? $this->editor, $approvals ?? Features::approvals( Features::listed() ) );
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
		$this->register_outside( 'acme/outsider', 'mcp-adapter', $this->counting() );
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
		$grant = Tokens::validate_access( $token, false )->grant_id;
		$stamp = static fn() => $wpdb->get_var( $wpdb->prepare( "SELECT last_used FROM {$wpdb->prefix}aiwm_grants WHERE id = %d", $grant ) ); // phpcs:ignore WordPress.DB
		$this->assertNull( $stamp() );

		$this->serve( '/wp/v2/users/me', null, 'Bearer ' . $token, 'GET' );
		$this->assertNull( $stamp(), 'the tool-list lookup on another route writes nothing' );

		$this->assertNotEmpty( $this->tool_names( $token ) );
		$this->assertNotNull( $stamp() );
	}

	public function test_a_refresh_token_or_an_expired_access_token_is_401_with_no_tools(): void {
		global $wpdb;
		$grant = Tokens::create_grant( $this->client_id, $this->editor, Features::approvals( Features::listed() ) );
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

	public function test_connection_is_the_tokens_grant_and_client_name(): void {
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
		$grant = Tokens::validate_access( $token, false )->grant_id;

		// The full route: the dispatch and the Allow header each run the permission check before the tool does.
		$this->assertFalse( $this->call( $token, 'acme-remember' )['body']['result']['isError'] );
		$this->assertSame(
			array(
				array(
					'grant_id'    => $grant,
					'client_name' => 'Example App',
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
		$this->assertSame( array( 'current' ), $public( Connection::class ) );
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
		$this->assertStringContainsString( get_edit_post_link( $post, 'raw' ), $text );
	}

	public function test_mcp_route_sends_no_cache(): void {
		foreach ( array( $this->rpc( null, 'tools/list' ), $this->rpc( $this->token(), 'tools/list' ) ) as $reply ) {
			$this->assertStringContainsString( 'no-store', $reply['headers']['Cache-Control'] );
		}
	}
}
