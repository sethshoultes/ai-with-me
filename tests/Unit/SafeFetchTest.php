<?php
/**
 * SafeFetch: https only, public addresses only, pinned to the checked address.
 *
 * @package AIWithMe
 */

use AIWithMe\Http\SafeFetch;

class SafeFetchTest extends WP_UnitTestCase {

	/** @var string[] URLs the HTTP layer was asked for. */
	private array $requested = array();

	/** @var bool|null Whether the pin hook was attached when the request ran. */
	private ?bool $pin_attached = null;

	/** @var array<string,mixed> The args of the last request. */
	private array $last_args = array();

	/** @var bool Whether the fake transport hands a cURL handle to the pin hook. */
	private bool $simulate_transport = true;

	/** @var array|WP_Error Canned response. */
	private $response;

	public function set_up(): void {
		parent::set_up();
		$this->requested          = array();
		$this->pin_attached       = null;
		$this->simulate_transport = true;
		$this->response           = array(
			'headers'  => array( 'content-type' => 'image/png' ),
			'body'     => 'bytes',
			'response' => array(
				'code'    => 200,
				'message' => 'OK',
			),
		);
		add_filter(
			'pre_http_request',
			function ( $pre, $args, $url ) {
				$this->requested[]  = $url;
				$this->last_args    = $args;
				$this->pin_attached = false !== has_action( 'http_api_curl' );
				if ( ! empty( $args['stream'] ) && is_array( $this->response ) ) {
					// What WP_Http does for a streamed request: the body goes to the file, not the response.
					file_put_contents( $args['filename'], (string) $this->response['body'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions
					$this->response['filename'] = $args['filename'];
				}
				if ( $this->simulate_transport ) {
					// What the cURL transport does: hand its handle to the hook before it connects.
					do_action_ref_array( 'http_api_curl', array( curl_init(), $args, $url ) ); // phpcs:ignore
				}
				return $this->response;
			},
			10,
			3
		);
	}

	/** Fetch with injected DNS and with the connection check passing, as it would after a real request. */
	private function get( string $url, ?callable $dns = null, int $max = 1000 ) {
		return SafeFetch::get( $url, $max, 10, $dns ?? self::public_dns(), static fn() => true );
	}

	private static function public_dns(): callable {
		return static fn() => array( '93.184.216.34' );
	}

	public function test_resolve_option_pins_host_to_checked_ip(): void {
		$this->assertSame(
			array( CURLOPT_RESOLVE => array( 'example.com:443:93.184.216.34' ) ),
			SafeFetch::resolve_option( 'example.com', '93.184.216.34' )
		);
	}

	public function test_a_public_answer_is_fetched_through_a_pin_that_is_removed_afterwards(): void {
		$r = $this->get( 'https://example.com/x.png' );
		$this->assertNotWPError( $r );
		$this->assertSame(
			array(
				'body' => 'bytes',
				'type' => 'image/png',
			),
			$r
		);
		$this->assertTrue( $this->pin_attached );
		$this->assertFalse( has_action( 'http_api_curl' ) );
		$this->assertSame( 0, $this->last_args['redirection'] );
		$this->assertSame( 1001, $this->last_args['limit_response_size'] );
		$this->assertSame( 10, $this->last_args['timeout'] );
	}

	public function test_the_user_agent_names_the_plugin_and_never_the_site(): void {
		$this->assertNotWPError( $this->get( 'https://example.com/x.png' ) );
		$agent = $this->last_args['user-agent'];
		$this->assertSame( 'AI-With-Me/' . \AIWithMe\Plugin::VERSION, $agent );
		$this->assertStringNotContainsString( wp_parse_url( home_url(), PHP_URL_HOST ), $agent );
	}

	public function test_private_link_local_and_cgnat_targets_are_never_requested(): void {
		$bad = array(
			'127.0.0.1',
			'10.0.0.5',
			'172.16.0.1',
			'192.168.1.1',
			'169.254.169.254',
			'192.88.99.1',
			'100.64.0.1',
			'192.0.2.1',
			'198.51.100.7',
			'203.0.113.9',
			'224.0.0.1',
			'240.0.0.1',
			'0.0.0.0',
			'::1',
			'fe80::1',
			'fc00::1',
			'::ffff:10.0.0.1',
			'2001:db8::1',
			'ff02::1',
			'64:ff9b:1::1',
			'::a00:1',
			'fec0::1',
			'2001::1',
			'2001:2::1',
			'2001:10::1',
			'2001:20::1',
			'100::1',
			'3fff::1',
			'5f00::1',
			'2002::1',
		);
		foreach ( $bad as $ip ) {
			$r = $this->get( 'https://example.com/x.png', static fn() => array( $ip ) );
			$this->assertWPError( $r, $ip );
		}
		// One bad answer among good ones refuses the lot; an empty answer does too.
		$this->assertWPError( $this->get( 'https://example.com/x.png', static fn() => array( '93.184.216.34', '10.0.0.1' ) ) );
		$this->assertWPError( $this->get( 'https://example.com/x.png', static fn() => array() ) );
		// Literals: IPv6 refused outright, private IPv4 refused.
		$this->assertWPError( $this->get( 'https://[2606:4700::1]/x.png' ) );
		$this->assertWPError( $this->get( 'https://10.0.0.1/x.png' ) );
		$this->assertSame( array(), $this->requested );
	}

	public function test_non_200_and_redirects_are_refused(): void {
		foreach ( array( 301, 302, 404, 500, 204 ) as $code ) {
			$this->response['response']['code'] = $code;
			$this->assertWPError( $this->get( 'https://example.com/x.png' ), (string) $code );
		}
		$this->response = new WP_Error( 'http_request_failed', 'boom' );
		$this->assertWPError( $this->get( 'https://example.com/x.png' ) );
		$this->assertFalse( has_action( 'http_api_curl' ) );
	}

	public function test_every_failure_has_one_message(): void {
		$messages                           = array();
		$this->response['response']['code'] = 404;
		$messages[]                         = $this->get( 'https://example.com/x.png' )->get_error_message();
		$messages[]                         = $this->get( 'http://example.com/x.png' )->get_error_message();
		$messages[]                         = $this->get( 'https://example.com/x.png', static fn() => array( '10.0.0.1' ) )->get_error_message();
		$this->response['response']['code'] = 200;
		$this->response['body']             = str_repeat( 'a', 2000 );
		$messages[]                         = $this->get( 'https://example.com/x.png' )->get_error_message();
		$this->assertCount( 1, array_unique( $messages ) );
	}

	/** @dataProvider ports */
	public function test_explicit_port_other_than_443_is_refused( string $url, bool $ok ): void {
		$r = $this->get( $url );
		$ok ? $this->assertNotWPError( $r ) : $this->assertWPError( $r );
		$this->assertCount( $ok ? 1 : 0, $this->requested );
	}

	public static function ports(): array {
		return array(
			array( 'https://example.com:8080/x.png', false ),
			array( 'https://example.com:80/x.png', false ),
			array( 'https://example.com:443/x.png', true ),
			array( 'https://example.com/x.png', true ),
		);
	}

	public function test_scheme_credentials_and_fragment_are_refused(): void {
		foreach ( array( 'http://example.com/x.png', 'ftp://example.com/x.png', 'https://u:p@example.com/x.png', 'https://u@example.com/x.png', 'https://example.com/x.png#a', 'example.com/x.png', 'https:///x.png' ) as $url ) {
			$this->assertWPError( $this->get( $url ), $url );
		}
		$this->assertSame( array(), $this->requested );
	}

	public function test_a_body_over_the_limit_is_refused(): void {
		$this->response['body'] = str_repeat( 'a', 1001 );
		$this->assertWPError( $this->get( 'https://example.com/x.png' ) );
		$this->response['body'] = str_repeat( 'a', 1000 );
		$this->assertNotWPError( $this->get( 'https://example.com/x.png' ) );
	}

	public function test_a_public_ipv6_answer_is_allowed_and_pinned_in_brackets(): void {
		$this->assertNotWPError( $this->get( 'https://example.com/x.png', static fn() => array( '2606:4700::1111' ) ) );
		$this->assertSame(
			array( CURLOPT_RESOLVE => array( 'example.com:443:[2001:db8::1]' ) ),
			SafeFetch::resolve_option( 'example.com', '2001:db8::1' )
		);
	}

	public function test_a_response_that_never_went_through_the_hook_fails_closed(): void {
		$this->simulate_transport = false;
		$r                        = $this->get( 'https://example.com/x.png' );
		$this->assertWPError( $r );
		$this->assertSame( 'fetch_failed', $r->get_error_code() );
	}

	public function test_a_handle_that_never_connected_fails_closed(): void {
		// The real check: a handle that never connected has no primary address.
		$r = SafeFetch::get( 'https://example.com/x.png', 1000, 10, self::public_dns() );
		$this->assertWPError( $r );
		$this->assertSame( 'fetch_failed', $r->get_error_code() );
	}

	public function test_trailing_dot_host_is_refused(): void {
		$this->assertWPError( $this->get( 'https://example.com./x.png' ) );
		$this->assertSame( array(), $this->requested );
	}

	public function test_pin_reaches_curl_and_connected_to_reads_the_peer(): void {
		$server = stream_socket_server( 'tcp://127.0.0.1:0', $errno, $err );
		$this->assertNotFalse( $server );
		$port = (int) substr( strrchr( (string) stream_socket_get_name( $server, false ), ':' ), 1 );

		$h = curl_init( "http://127.0.0.1:{$port}/" );
		curl_setopt_array(
			$h,
			array(
				CURLOPT_CONNECTTIMEOUT => 2,
				CURLOPT_TIMEOUT        => 1,
				CURLOPT_RETURNTRANSFER => true,
			)
		);
		$this->assertTrue( SafeFetch::pin( $h, 'example.com', '93.184.216.34' ), 'curl accepts the pin and the proxy options' );
		curl_exec( $h );
		$this->assertTrue( SafeFetch::connected_to( $h, '127.0.0.1' ) );
		$this->assertFalse( SafeFetch::connected_to( $h, '93.184.216.34' ) );
		$this->assertFalse( SafeFetch::connected_to( null, '127.0.0.1' ) );
		fclose( $server );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_a_configured_proxy_is_refused(): void {
		define( 'WP_PROXY_HOST', '127.0.0.1' );
		define( 'WP_PROXY_PORT', '3128' );
		$this->assertWPError( $this->get( 'https://example.com/x.png' ) );
		$this->assertSame( array(), $this->requested );
	}

	public function test_identity_encoding_is_requested_and_any_other_is_refused(): void {
		$this->assertNotWPError( $this->get( 'https://example.com/x.png' ) );
		$this->assertSame( 'identity', $this->last_args['headers']['Accept-Encoding'] );

		$this->response['headers']['content-encoding'] = 'identity';
		$this->assertNotWPError( $this->get( 'https://example.com/x.png' ) );
		foreach ( array( 'gzip', 'br', 'deflate' ) as $encoding ) {
			$this->response['headers']['content-encoding'] = $encoding;
			$this->assertWPError( $this->get( 'https://example.com/x.png' ), $encoding );
		}
	}

	public function test_a_double_gzip_body_is_refused_unread_and_the_temp_file_is_removed(): void {
		$bomb                   = gzencode( gzencode( str_repeat( "\0", 1 << 20 ) ) );
		$this->response['body'] = $bomb;
		$this->response['headers']['content-encoding'] = 'gzip';
		$this->assertWPError( $this->get( 'https://example.com/x.png', null, 1000 ) );
		$this->assertTrue( $this->last_args['stream'] );
		$this->assertFileDoesNotExist( $this->last_args['filename'] );
	}

	public function test_the_temp_file_is_removed_after_a_success_and_after_an_oversize_body(): void {
		$this->assertNotWPError( $this->get( 'https://example.com/x.png' ) );
		$this->assertFileDoesNotExist( $this->last_args['filename'] );
		$this->response['body'] = str_repeat( 'a', 1001 );
		$this->assertWPError( $this->get( 'https://example.com/x.png' ) );
		$this->assertFileDoesNotExist( $this->last_args['filename'] );
	}

	/** The real transport, given the args SafeFetch sends, leaves a gzip body as it arrived instead of inflating it. */
	public function test_core_does_not_inflate_a_streamed_body(): void {
		$this->get( 'https://example.com/x.png' );
		$args = $this->last_args;

		$probe = stream_socket_server( 'tcp://127.0.0.1:0' );
		$port  = (int) substr( strrchr( (string) stream_socket_get_name( $probe, false ), ':' ), 1 );
		fclose( $probe );
		$proc = proc_open(
			array( PHP_BINARY, '-S', "127.0.0.1:{$port}", dirname( __DIR__ ) . '/fixtures/gzip-bomb-server.php' ),
			array(
				1 => array( 'file', '/dev/null', 'w' ),
				2 => array( 'file', '/dev/null', 'w' ),
			),
			$pipes
		);
		$file = wp_tempnam( 'ai-with-me-test' );
		try {
			remove_all_filters( 'pre_http_request' );
			$args['filename']           = $file;
			$args['reject_unsafe_urls'] = false;
			unset( $args['headers']['Accept-Encoding'] );
			$response = null;
			for ( $try = 0; $try < 20; $try++ ) {
				$response = wp_remote_get( "http://127.0.0.1:{$port}/", $args );
				if ( ! is_wp_error( $response ) ) {
					break;
				}
				usleep( 100000 );
			}
			$this->assertNotWPError( $response );
			$this->assertSame( 'gzip', wp_remote_retrieve_header( $response, 'content-encoding' ) );
			// libcurl inflates the outer layer as it writes, so the file holds the inner layer (gzipped once), cut at
			// limit_response_size. Neither the double-gzipped bytes nor the inflated zeros.
			$inner = gzencode( str_repeat( "\0", 1 << 20 ) );
			$this->assertGreaterThan( $args['limit_response_size'], strlen( $inner ) );
			$this->assertSame( substr( $inner, 0, $args['limit_response_size'] ), file_get_contents( $file ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		} finally {
			proc_terminate( $proc );
			proc_close( $proc );
			wp_delete_file( $file );
		}
	}

	public function test_non_ascii_hosts_are_refused(): void {
		foreach ( array( "https://b\xC3\xBCcher.example/x.png", 'https://xn--bcher-kva.example/x.png' ) as $i => $url ) {
			$r = $this->get( $url );
			// The punycode form is plain ASCII and is allowed; only the raw non-ASCII form is refused.
			0 === $i ? $this->assertWPError( $r, $url ) : $this->assertNotWPError( $r, $url );
		}
	}
}
