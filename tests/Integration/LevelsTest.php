<?php
/**
 * Memory levels in core (#113, the first slice): the list on the code and the grant, its backfill, and
 * Connection::memory_levels() for every kind of caller.
 *
 * @package AIWithMe
 */

use AIWithMe\Connection;
use AIWithMe\Mcp\BearerAuth;
use AIWithMe\OAuth\AuthCodes;
use AIWithMe\OAuth\Ceiling;
use AIWithMe\OAuth\Clients;
use AIWithMe\OAuth\Levels;
use AIWithMe\OAuth\Metadata;
use AIWithMe\OAuth\OneTime;
use AIWithMe\OAuth\Tokens;
use AIWithMe\Plugin;
use AIWithMe\Schema;

class LevelsTest extends WP_UnitTestCase {

	private const REDIRECT = 'https://claude.ai/api/mcp/auth_callback';
	private const VERIFIER = 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk';

	private string $client_id;
	private int $editor;

	/** @var array<string,mixed> */
	private array $server_before = array();

	public function set_up(): void {
		parent::set_up();
		$this->server_before = $_SERVER;
		Schema::install();
		$this->client_id = Clients::register(
			array(
				'client_name'   => 'Example App',
				'redirect_uris' => array( self::REDIRECT ),
			)
		)['client_id'];
		$this->editor    = self::factory()->user->create( array( 'role' => 'editor' ) );
	}

	public function tear_down(): void {
		( new ReflectionProperty( BearerAuth::class, 'connection' ) )->setValue( null, null );
		$_SERVER = $this->server_before;
		remove_all_filters( 'wp_doing_ajax' );
		remove_all_filters( 'wp_doing_cron' );
		set_current_screen( 'front' );
		$GLOBALS['pagenow'] = 'index.php';
		parent::tear_down();
	}

	/** Approval entries that include one memory tool, as the memory add-on's consent stores them. */
	private static function with_memory(): array {
		return array(
			array(
				'provider'    => 'ai-with-me-memory/ai-with-me-memory.php',
				'feature'     => 'memory',
				'name'        => 'ai-with-me-memory/recall',
				'destructive' => false,
			),
		);
	}

	private function grant( array $levels, ?array $approvals = null ): int {
		$g = Tokens::create_grant( $this->client_id, $this->editor, $approvals ?? self::with_memory(), Ceiling::highest( $this->editor ), $levels );
		$this->assertGreaterThan( 0, $g );
		return $g;
	}

	private static function stored( int $grant ): string {
		global $wpdb;
		return (string) $wpdb->get_var( $wpdb->prepare( 'SELECT memory_levels FROM %i WHERE id = %d', $wpdb->prefix . Plugin::PREFIX . 'grants', $grant ) ); // phpcs:ignore WordPress.DB
	}

	private static function access( int $grant ): object {
		return Tokens::validate_access( Tokens::issue_pair( $grant, null )['access_token'], false );
	}

	public function test_clean_keeps_only_a_list_of_known_levels_in_order(): void {
		$this->assertSame( array( 'public', 'private' ), Levels::clean( array( 'private', 'public' ) ) );
		$this->assertSame( array( 'private' ), Levels::clean( array( 'private', 'private' ) ) );
		foreach ( array( array(), array( 'team' ), array( 'public', 'secret' ), array( 1 ), 'public', null, array( 'a' => 'public' ) ) as $bad ) {
			$this->assertNull( Levels::clean( $bad ), (string) wp_json_encode( $bad ) );
		}
		$this->assertSame( array( 'public' ), Levels::decode( 'not json' ), 'garbled reads as Public only' );
		$this->assertSame( array( 'public' ), Levels::decode( '' ) );
		$this->assertSame( array( 'public' ), Levels::decode( null ) );
		$this->assertSame( array( 'private' ), Levels::decode( '["private"]' ) );
	}

	public function test_a_grant_stores_its_levels_and_its_token_carries_them(): void {
		$this->assertSame( '["private"]', self::stored( $this->grant( array( 'private' ) ) ) );
		$this->assertSame( array( 'private' ), self::access( $this->grant( array( 'private' ) ) )->memory_levels );
		$plain = Tokens::create_grant( $this->client_id, $this->editor, self::with_memory(), Ceiling::highest( $this->editor ) );
		$this->assertSame( Levels::BACKFILL, self::access( $plain )->memory_levels, 'a caller that names no levels keeps what connections had' );
	}

	public function test_an_explicit_empty_or_unknown_list_makes_no_code_and_no_grant(): void {
		// The lead's ruling: a wider default is never stored silently, so no caller can turn "none" into Public.
		$challenge = rtrim( strtr( base64_encode( hash( 'sha256', self::VERIFIER, true ) ), '+/', '-_' ), '=' );
		foreach ( array( array(), array( 'team' ), array( 'public', 'secret' ) ) as $bad ) {
			$label = (string) wp_json_encode( $bad );
			$this->assertNull( AuthCodes::issue( $this->client_id, self::REDIRECT, $challenge, 'site', Metadata::resource_url(), $this->editor, self::with_memory(), 'editor', $bad ), "no code for {$label}" );
			$this->assertSame( 0, Tokens::create_grant( $this->client_id, $this->editor, self::with_memory(), Ceiling::highest( $this->editor ), $bad ), "no grant for {$label}" );
		}
		$this->assertIsString( AuthCodes::issue( $this->client_id, self::REDIRECT, $challenge, 'site', Metadata::resource_url(), $this->editor, self::with_memory(), 'editor' ), 'control: asking no levels still issues a code' );
	}

	public function test_a_grant_without_a_memory_tool_holds_no_level(): void {
		$read = array(
			array(
				'provider'    => 'ai-with-me/ai-with-me.php',
				'feature'     => 'read',
				'name'        => 'ai-with-me/get-post',
				'destructive' => false,
			),
		);
		$this->assertSame( array(), self::access( $this->grant( array( 'public', 'private' ), $read ) )->memory_levels );
	}

	public function test_a_grant_with_tasks_and_no_memory_holds_its_own_levels_and_no_more(): void {
		$tasks = array(
			array(
				'provider'    => 'ai-with-me-tasks/ai-with-me-tasks.php',
				'feature'     => 'tasks',
				'name'        => 'ai-with-me-tasks/task-add',
				'destructive' => false,
			),
		);
		$this->assertSame( array( 'private' ), self::access( $this->grant( array( 'private' ), $tasks ) )->memory_levels );
		$this->assertSame( array( 'public' ), self::access( $this->grant( array( 'public' ), $tasks ) )->memory_levels, 'only what was picked' );
	}

	public function test_a_tasks_only_grant_never_holds_team_even_when_it_is_stored(): void {
		add_filter( Levels::KNOWN_FILTER, static fn( $levels ) => array_merge( (array) $levels, array( 'team' ) ) );
		$tasks = array(
			array(
				'provider'    => 'ai-with-me-tasks/ai-with-me-tasks.php',
				'feature'     => 'tasks',
				'name'        => 'ai-with-me-tasks/task-add',
				'destructive' => false,
			),
		);
		$this->assertSame( array( 'private' ), self::access( $this->grant( array( 'private', 'team' ), $tasks ) )->memory_levels );
		$this->assertSame( array( 'private', 'team' ), self::access( $this->grant( array( 'private', 'team' ) ) )->memory_levels, 'a Memory grant keeps Team' );
		remove_all_filters( Levels::KNOWN_FILTER );
	}

	public function test_a_garbled_stored_list_reads_as_public_only(): void {
		global $wpdb;
		$g = $this->grant( array( 'public', 'private' ) );
		$wpdb->update( $wpdb->prefix . Plugin::PREFIX . 'grants', array( 'memory_levels' => '{"oops":' ), array( 'id' => $g ) ); // phpcs:ignore WordPress.DB
		$this->assertSame( array( 'public' ), self::access( $g )->memory_levels );
	}

	public function test_a_code_carries_its_levels_into_the_redeemed_grant(): void {
		$challenge = rtrim( strtr( base64_encode( hash( 'sha256', self::VERIFIER, true ) ), '+/', '-_' ), '=' );
		$issue     = fn( ?array $levels ) => null === $levels
			? AuthCodes::issue( $this->client_id, self::REDIRECT, $challenge, 'site', Metadata::resource_url(), $this->editor, self::with_memory(), 'editor' )
			: AuthCodes::issue( $this->client_id, self::REDIRECT, $challenge, 'site', Metadata::resource_url(), $this->editor, self::with_memory(), 'editor', $levels );
		$redeem    = fn( string $code ) => AuthCodes::redeem( $code, $this->client_id, self::REDIRECT, self::VERIFIER, null )['memory_levels'];

		$this->assertSame( array( 'private' ), $redeem( $issue( array( 'private' ) ) ) );
		$this->assertSame( Levels::BACKFILL, $redeem( $issue( null ) ) );

		// A code stored before levels existed carries no list at all: it gets what every older connection got.
		$old = $issue( array( 'public' ) );
		$row = OneTime::read( 'code', $old );
		$this->assertIsArray( $row );
		unset( $row['memory_levels'] );
		global $wpdb;
		$this->assertSame( 1, $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name LIKE %s", (string) wp_json_encode( $row ), $wpdb->esc_like( 'aiwm_code_' . hash( 'sha256', $old ) . '_' ) . '%' ) ) ); // phpcs:ignore WordPress.DB
		$this->assertSame( Levels::BACKFILL, $redeem( $old ) );
	}

	public function test_the_upgrade_backfills_every_older_grant_with_public_and_private_never_team(): void {
		global $wpdb;
		$table = $wpdb->prefix . Plugin::PREFIX . 'grants';
		$old   = $this->grant( array( 'public' ) );
		$kept  = $this->grant( array( 'private' ) );
		$wpdb->update( $table, array( 'memory_levels' => '' ), array( 'id' => $old ) ); // phpcs:ignore WordPress.DB
		update_option( Plugin::PREFIX . 'schema_version', 5 );
		Schema::install();
		$this->assertSame( Schema::VERSION, (int) get_option( Plugin::PREFIX . 'schema_version' ) );
		$this->assertSame( '["public","private"]', self::stored( $old ) );
		$this->assertSame( '["private"]', self::stored( $kept ), 'a grant that has a list keeps it' );
	}

	public function test_a_signed_in_connection_holds_its_grants_levels(): void {
		$token                         = Tokens::issue_pair( $this->grant( array( 'private' ) ), null )['access_token'];
		$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $token;
		BearerAuth::peek_grant_abilities();
		$request = new WP_REST_Request( 'POST', '/' . Plugin::REST_NS . '/mcp' );
		$request->set_header( 'Authorization', 'Bearer ' . $token );
		$this->assertTrue( BearerAuth::transport_permission( $request ) );
		$this->assertSame( array( 'private' ), Connection::memory_levels() );
		$this->assertSame( array( 'grant_id', 'client_name', 'client_id' ), array_keys( Connection::current() ), 'current() reports what it did before, plus the client id, and never the levels' );
	}

	public function test_every_level_only_on_a_wp_admin_screen(): void {
		$this->assertSame( array( 'public' ), Connection::memory_levels(), 'signed out, on the front end' );
		wp_set_current_user( $this->editor );
		$this->assertSame( array( 'public' ), Connection::memory_levels(), 'signed in, but not on a wp-admin screen' );
		$_SERVER['REQUEST_METHOD'] = 'GET';
		set_current_screen( 'dashboard' );
		$this->assertSame( Levels::SCREEN, Connection::memory_levels() );
		add_filter( 'wp_doing_ajax', '__return_true' );
		$this->assertSame( array( 'public' ), Connection::memory_levels(), 'admin-ajax' );
		remove_all_filters( 'wp_doing_ajax' );
		add_filter( 'wp_doing_cron', '__return_true' );
		$this->assertSame( array( 'public' ), Connection::memory_levels(), 'cron' );
		remove_all_filters( 'wp_doing_cron' );
		wp_set_current_user( 0 );
		$this->assertSame( array( 'public' ), Connection::memory_levels(), 'a wp-admin screen with nobody signed in' );
	}

	public function test_admin_post_and_a_post_to_a_screen_get_public_only(): void {
		// The lead's ruling on #117: every level is for rendering a wp-admin screen only. An admin_post_ handler, and
		// any code acting for an AI, gets Public only; an AI always comes through a grant.
		wp_set_current_user( $this->editor );
		set_current_screen( 'dashboard' );
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$this->assertSame( Levels::SCREEN, Connection::memory_levels(), 'control: a GET of a screen' );
		$GLOBALS['pagenow'] = 'admin-post.php';
		$this->assertSame( array( 'public' ), Connection::memory_levels(), 'admin-post.php, even by GET' );
		$GLOBALS['pagenow']        = 'index.php';
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$this->assertSame( array( 'public' ), Connection::memory_levels(), 'a POST to a screen' );
	}

	public function test_a_code_with_a_non_default_list_gives_its_grant_that_list(): void {
		$challenge = rtrim( strtr( base64_encode( hash( 'sha256', self::VERIFIER, true ) ), '+/', '-_' ), '=' );
		$code      = AuthCodes::issue( $this->client_id, self::REDIRECT, $challenge, 'site', Metadata::resource_url(), $this->editor, self::with_memory(), 'editor', array( 'private' ) );
		$redeemed  = AuthCodes::redeem( $code, $this->client_id, self::REDIRECT, self::VERIFIER, null );
		$grant     = Tokens::create_grant( $this->client_id, $redeemed['user_id'], $redeemed['abilities'], $redeemed['role'], $redeemed['memory_levels'] );
		$this->assertSame( '["private"]', self::stored( $grant ) );
		$this->assertSame( array( 'private' ), self::access( $grant )->memory_levels );
	}

	/** Team memory on, as the memory add-on answers aiwm_levels_known while its switch is on. */
	private static function team_on(): void {
		add_filter( Levels::KNOWN_FILTER, static fn( $levels ) => array_merge( (array) $levels, array( 'team' ) ) );
	}

	public function test_core_takes_only_team_from_the_filter(): void {
		$this->assertSame( Levels::KNOWN, Levels::known(), 'off on every site' );
		add_filter( Levels::KNOWN_FILTER, static fn() => array( 'secret', 'shared' ) );
		$this->assertSame( Levels::KNOWN, Levels::known(), 'no other level gets in' );
		add_filter( Levels::KNOWN_FILTER, static fn() => 'team', 20 );
		$this->assertSame( Levels::KNOWN, Levels::known(), 'not a list' );
		add_filter( Levels::KNOWN_FILTER, static fn() => array( 'team', 'secret' ), 30 );
		$this->assertSame( array( 'public', 'private', 'team' ), Levels::known(), 'Team, and only Team, beside Public and Private' );
		add_filter( Levels::KNOWN_FILTER, static fn() => array( 'team' ), 40 );
		$this->assertSame( array( 'public', 'private', 'team' ), Levels::known(), 'Public and Private cannot be taken away' );
	}

	public function test_team_is_refused_while_off_and_kept_while_on(): void {
		$this->assertNull( Levels::clean( array( 'public', 'team' ) ) );
		$this->assertSame( 0, Tokens::create_grant( $this->client_id, $this->editor, self::with_memory(), Ceiling::highest( $this->editor ), array( 'team' ) ) );
		self::team_on();
		$this->assertSame( array( 'public', 'team' ), Levels::clean( array( 'team', 'public' ) ) );
		$grant = $this->grant( array( 'private', 'team' ) );
		$this->assertSame( '["private","team"]', self::stored( $grant ) );
		$this->assertSame( array( 'private', 'team' ), self::access( $grant )->memory_levels );
	}

	public function test_turning_team_off_drops_it_from_every_grant_and_on_brings_it_back(): void {
		self::team_on();
		$both = $this->grant( array( 'private', 'team' ) );
		$only = $this->grant( array( 'team' ) );
		remove_all_filters( Levels::KNOWN_FILTER );
		$this->assertSame( array( 'private' ), self::access( $both )->memory_levels, 'Private stays' );
		$this->assertSame( array(), self::access( $only )->memory_levels, 'a Team-only grant holds nothing, never Public' );
		$this->assertSame( '["team"]', self::stored( $only ), 'nothing stored changes' );
		self::team_on();
		$this->assertSame( array( 'private', 'team' ), self::access( $both )->memory_levels );
		$this->assertSame( array( 'team' ), self::access( $only )->memory_levels );
	}

	public function test_a_team_code_redeemed_after_team_is_turned_off_makes_no_grant_and_never_widens(): void {
		self::team_on();
		$challenge = rtrim( strtr( base64_encode( hash( 'sha256', self::VERIFIER, true ) ), '+/', '-_' ), '=' );
		$code      = AuthCodes::issue( $this->client_id, self::REDIRECT, $challenge, 'site', Metadata::resource_url(), $this->editor, self::with_memory(), 'editor', array( 'team' ) );
		$this->assertIsString( $code );
		remove_all_filters( Levels::KNOWN_FILTER );
		$redeemed = AuthCodes::redeem( $code, $this->client_id, self::REDIRECT, self::VERIFIER, null );
		$this->assertSame( array( 'team' ), $redeemed['memory_levels'], 'the code keeps what the person approved' );
		$this->assertSame( 0, Tokens::create_grant( $this->client_id, $redeemed['user_id'], $redeemed['abilities'], $redeemed['role'], $redeemed['memory_levels'] ) );
	}
}
