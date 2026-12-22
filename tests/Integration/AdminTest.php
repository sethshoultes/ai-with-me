<?php
/**
 * The AI With Me page (the Your AI apps box, Memory, More, the steps page, disconnect, feature switches) and the Site
 * Health tests.
 *
 * @package AIWithMe
 */

use AIWithMe\Admin\Connections;
use AIWithMe\Admin\Health;
use AIWithMe\Admin\Menu;
use AIWithMe\Admin\Table;
use AIWithMe\Admin\Steps;
use AIWithMe\Features;
use AIWithMe\Mcp\Server;
use AIWithMe\OAuth\Clients;
use AIWithMe\OAuth\Expiry;
use AIWithMe\OAuth\Tokens;
use AIWithMe\Schema;
use AIWithMe\Store\Stores;

class AdminTest extends WP_UnitTestCase {

	use Aiwm_Feature_Fixtures;

	private int $admin;
	private int $author;
	private int $other;

	/** @var array<string,mixed> $_SERVER before the test. */
	private array $server_before;

	public function set_up(): void {
		parent::set_up();
		$this->server_before = $_SERVER;
		Schema::install();
		wp_get_abilities();
		$this->admin  = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->author = self::factory()->user->create( array( 'role' => 'author' ) );
		$this->other  = self::factory()->user->create( array( 'role' => 'author' ) );
		// A redirect is the end of a handler: thrown, so the test sees it and exit is never reached.
		add_filter(
			'wp_redirect',
			static function ( $location ) {
				throw new Aiwm_Redirected( $location ); // phpcs:ignore WordPress.Security.EscapeOutput
			}
		);
	}

	public function tear_down(): void {
		$this->restore_registry();
		( new ReflectionProperty( Menu::class, 'addons' ) )->setValue( null, array() );
		$_SERVER  = $this->server_before;
		$_POST    = array();
		$_REQUEST = array();
		parent::tear_down();
	}

	/** A grant for $user from a fresh client named $app, as Muse makes one per re-add. */
	private function grant( int $user, string $app = 'Example App' ): int {
		$client = Clients::register(
			array(
				'client_name'   => $app,
				'redirect_uris' => array( 'https://claude.ai/api/mcp/auth_callback' ),
			)
		);
		$id     = Tokens::create_grant( $client['client_id'], $user, self::approve( array( 'ai-with-me/site-info' ) ), \AIWithMe\OAuth\Ceiling::highest( $user ) );
		$this->assertGreaterThan( 0, $id );
		return $id;
	}

	private static function live( int $grant_id ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return null === $wpdb->get_var( $wpdb->prepare( 'SELECT revoked_at FROM %i WHERE id = %d', $wpdb->prefix . 'aiwm_grants', $grant_id ) );
	}

	/** Runs an admin-post handler as $user with $post and a nonce for $nonce made as that user, returning where it redirected. */
	private function post_as( int $user, string $handler, array $post, ?string $nonce = null ): string {
		wp_set_current_user( $user );
		if ( null !== $nonce ) {
			$post['_wpnonce'] = wp_create_nonce( $nonce );
		}
		$_POST    = $post;
		$_REQUEST = $post;
		try {
			Connections::$handler();
		} catch ( Aiwm_Redirected $r ) {
			return $r->getMessage();
		}
		$this->fail( 'The handler neither redirected nor died.' );
	}

	/** One pill's connected block on $page: what is inside its <div class="aiwm-conn">, or '' when it has none. */
	private static function block( string $page, string $slug ): string {
		return preg_match( '#<div class="aiwm-conn" data-app="' . $slug . '"(?: hidden)?>(.*?)</div>(?=<div class="aiwm-conn"|</section>)#s', $page, $m ) ? $m[1] : '';
	}

	/** The page as $user, on $tab (?tab=), or the tab it opens on. */
	private function page_as( int $user, string $tab = '' ): string {
		wp_set_current_user( $user );
		$_GET['tab'] = $tab;
		ob_start();
		Menu::render();
		unset( $_GET['tab'] );
		return (string) ob_get_clean();
	}

	public function test_admin_sees_every_connection_author_only_their_own(): void {
		$mine   = $this->grant( $this->author, 'Muse' );
		$theirs = $this->grant( $this->other, 'Claude' );
		$gone   = $this->grant( $this->author, 'Old' );
		Tokens::revoke_grant( $gone );

		$this->assertSame( array( $theirs, $mine ), array_column( Connections::rows( $this->admin ), 'grant_id' ), 'every live grant, newest first' );
		$this->assertSame( array( $mine ), array_column( Connections::rows( $this->author ), 'grant_id' ) );
		$this->assertSame( array(), Connections::rows( 0 ) );

		$row = Connections::rows( $this->author )[0];
		$this->assertSame( 'Muse', $row['app'] );
		$this->assertSame( get_userdata( $this->author )->display_name, $row['user'] );
		$this->assertNull( $row['last_used'], 'never used is unknown, not a date' );
		$this->assertSame( array( 'ai-with-me/site-info' ), $row['abilities'] );

		$page = $this->page_as( $this->author );
		$this->assertStringContainsString( 'data-aiwm-label="Muse" data-connected>Muse<span class="screen-reader-text"> (connected)</span></a>', $page );
		$this->assertStringContainsString( 'data-aiwm-label="Claude">Claude</a>', $page, 'an author never sees someone else\'s connection' );
		$this->assertStringNotContainsString( '<div class="aiwm-conn" data-app="claude"', $page );
	}

	/**
	 * #362: Your AI apps leads with one copy-this prompt naming this site's MCP address, with Copy and which apps add
	 * themselves, then the app pills (a connected one's green dot) in view. Only the steps, address, Client ID and QR fold
	 * under "Step by step for each app", open when an app is asked for; a connection's block stays outside the fold.
	 */
	public function test_the_prompt_and_pills_lead_and_the_steps_fold_below_as_the_hosted_home(): void {
		$prompt = 'Connect yourself to AI With Me on my WordPress site, at ' . Server::url() . '. If you can add an MCP connector yourself, add it now and sign me in. If you can\'t, tell me the exact steps for this app, one at a time, and wait for me after each.';
		$page   = $this->menu_page( $this->other );
		$this->assertStringContainsString( '<p class="aiwm-prompt-lead">The easy way: copy this to your AI app</p><div class="aiwm-address aiwm-prompt"><p class="aiwm-address-text" id="aiwm-prompt" aria-label="The easy way: copy this to your AI app">' . esc_html( $prompt ) . '</p><button type="button" class="aiwm-primary" data-aiwm-copy="' . esc_attr( $prompt ) . '" data-aiwm-copied="Copied" aria-label="Copy the prompt">Copy</button></div>', $page, 'the prompt names this site\'s own address, with one Copy' );
		$box = (string) strstr( $page, '<section id="aiwm-apps"' );
		$this->assertStringContainsString( '>' . esc_html( $prompt ) . '</p>', $box, 'the whole prompt is on the page as text, read in any browser before it is copied' );
		$this->assertStringContainsString( 'data-aiwm-copy="' . esc_attr( $prompt ) . '" data-aiwm-copied="Copied" aria-label="Copy the prompt"', $box, 'and Copy copies exactly that' );
		$this->assertStringNotContainsString( '<textarea', $box, 'no box that cuts it off where field-sizing is not supported' );
		$this->assertStringContainsString( '<p class="aiwm-muted">ChatGPT, Claude, Gemini and Grok walk you through the steps. Claude Code, Codex and Muse add it for you.</p>', $box, 'the line under the prompt says what each app does' );
		$this->assertStringNotContainsString( 'a connector themselves', $box, 'never what an app cannot do' );
		$at = array_map( fn( string $s ): int => (int) strpos( $page, $s ), array( 'id="aiwm-prompt"', 'data-aiwm-pick="chatgpt"', '<details class="aiwm-appsteps">' ) );
		$this->assertSame( $at, array_values( array_unique( $at ) ) );
		$this->assertTrue( $at[0] < $at[1] && $at[1] < $at[2], 'the prompt, then the pills, then the fold' );
		$fold = (string) strstr( substr( $page, $at[2] ), '</div></details>', true ); // It holds Learn more's own details.
		$this->assertStringStartsWith( '<details class="aiwm-appsteps"><summary>Step by step for each app</summary>', $fold, 'nothing asked or connected: folded' );
		$this->assertStringNotContainsString( 'data-aiwm-pick=', $fold, 'the pills stay in view (the lead\'s ruling)' );
		foreach ( array( '<ol class="aiwm-steps" data-app="claude"', 'id="aiwm-addr"', '<div class="aiwm-qr" data-app="claude"' ) as $part ) {
			$this->assertStringContainsString( $part, $fold, 'the steps, address and QR are in the fold' );
		}
		$note = (int) strpos( $fold, 'class="aiwm-step-note" data-app="claude"' );
		$this->assertTrue( $note > 0 && $note < (int) strpos( $fold, '<ol class="aiwm-steps" data-app="claude"' ), 'an app\'s note comes before its steps' );
		$this->assertTrue( strpos( $fold, '<div class="aiwm-connect-main">' ) < strpos( $fold, '<div class="aiwm-qr-slot">' ), 'the QR code sits beside the steps, after them in the grid' );
		$_GET['app'] = 'grok';
		$asked       = $this->menu_page( $this->other );
		unset( $_GET['app'] );
		$this->assertStringContainsString( '<details class="aiwm-appsteps" open>', $asked, 'an app asked for opens the fold' );
		$this->grant( $this->other, 'Muse' );
		$mine = $this->menu_page( $this->other );
		$this->assertStringContainsString( '<details class="aiwm-appsteps" open>', $mine, 'a connected app opens the fold, so its pill and controls show' );
		$this->assertStringContainsString( 'data-aiwm-label="Muse" data-connected>Muse', $mine, 'a connected pill, with its dot' );
		$this->assertStringContainsString( '</details><div class="aiwm-conn" data-app="muse">', $mine, 'its controls sit below the fold, never in it' );
	}

	public function test_author_cannot_disconnect_someone_elses(): void {
		$theirs = $this->grant( $this->other );
		$result = Connections::disconnect( $theirs, $this->author );
		$this->assertWPError( $result );
		$this->assertTrue( self::live( $theirs ) );
		// Someone else's grant reads exactly like one that does not exist, so ids cannot be probed.
		$this->assertSame( Connections::disconnect( 999999, $this->author )->get_error_code(), $result->get_error_code() );

		// Through the handler, with a valid nonce, the server-side check still refuses.
		try {
			$this->post_as(
				$this->author,
				'handle_disconnect',
				array( 'grant_id' => (string) $theirs ),
				'aiwm_disconnect_' . $theirs
			);
			$this->fail( 'Expected a refusal.' );
		} catch ( WPDieException $e ) {
			$this->assertTrue( self::live( $theirs ) );
		}

		$this->assertSame( 1, Connections::disconnect( $theirs, $this->admin ), 'an administrator may disconnect anyone\'s' );
		$this->assertFalse( self::live( $theirs ) );
	}

	public function test_disconnect_revokes_at_once(): void {
		$grant = $this->grant( $this->author );
		$pair  = Tokens::issue_pair( $grant, null );
		$this->assertNotNull( Tokens::validate_access( $pair['access_token'] ) );

		$to = $this->post_as(
			$this->author,
			'handle_disconnect',
			array( 'grant_id' => (string) $grant ),
			'aiwm_disconnect_' . $grant
		);
		$this->assertStringStartsWith( admin_url( 'admin.php?page=ai-with-me' ), $to );
		$this->assertStringNotContainsString( 'options-general.php', $to );
		$this->assertNull( Tokens::validate_access( $pair['access_token'] ) );
		$this->assertFalse( self::live( $grant ) );
		$this->assertWPError( Connections::disconnect( $grant, $this->author ), 'an already revoked grant is gone' );
	}

	/** A revoke the database refuses shows the failure, never "Disconnected", and leaves no token that works. */
	public function test_a_failed_disconnect_says_so_and_leaves_no_live_token(): void {
		global $wpdb;
		$grant = $this->grant( $this->author, 'Muse' );
		$pair  = Tokens::issue_pair( $grant, null );
		$break = static fn( $q ) => str_starts_with( $q, "UPDATE `{$wpdb->prefix}aiwm_grants` SET revoked_at" ) ? 'SELECT * FROM aiwm_no_such_table_x' : $q;
		add_filter( 'query', $break );
		$wpdb->suppress_errors( true );
		try {
			$this->post_as( $this->author, 'handle_disconnect', array( 'grant_id' => (string) $grant ), 'aiwm_disconnect_' . $grant );
			$this->fail( 'Expected the failure notice.' );
		} catch ( WPDieException $e ) {
			$this->assertSame( Tokens::revoke_failed()->get_error_message(), $e->getMessage() );
		}
		$this->assertNull( Tokens::validate_access( $pair['access_token'] ) );

		$older = $this->grant( $this->author, 'Muse' );
		$keep  = $this->grant( $this->author, 'Muse' );
		$pair  = Tokens::issue_pair( $older, null );
		$n     = Connections::disconnect( $keep, $this->author, true );
		remove_filter( 'query', $break );
		$wpdb->suppress_errors( false );
		$this->assertWPError( $n );
		$this->assertNull( Tokens::validate_access( $pair['access_token'] ) );

		// The control: with no fault the same Disconnect all succeeds, catching every grant whose revoke failed.
		$this->assertSame( 3, Connections::disconnect( $keep, $this->author, true ) );
		$this->assertFalse( self::live( $grant ) );
		$this->assertFalse( self::live( $older ) );
		$this->assertFalse( self::live( $keep ) );
	}

	/** A database fault answers with its own status, 500; a refusal stays 403. */
	public function test_a_server_error_is_500_and_a_refusal_is_403(): void {
		global $wpdb;
		$grant = $this->grant( $this->author );
		$break = static fn( $q ) => str_starts_with( $q, "UPDATE `{$wpdb->prefix}aiwm_grants` SET revoked_at" ) ? 'SELECT * FROM aiwm_no_such_table_x' : $q;
		add_filter( 'query', $break );
		$wpdb->suppress_errors( true );
		try {
			$this->post_as( $this->author, 'handle_disconnect', array( 'grant_id' => (string) $grant ), 'aiwm_disconnect_' . $grant );
			$this->fail( 'Expected the failure notice.' );
		} catch ( WPDieException $e ) {
			$this->assertSame( 500, $e->getCode() );
		} finally {
			remove_filter( 'query', $break );
			$wpdb->suppress_errors( false );
		}

		$refusals = array(
			'aiwm_forbidden'     => array( 'handle_features', array(), 'aiwm_features' ),
			'aiwm_no_connection' => array( 'handle_disconnect', array( 'grant_id' => '999999' ), 'aiwm_disconnect_999999' ),
		);
		foreach ( $refusals as $code => list( $handler, $post, $nonce ) ) {
			try {
				$this->post_as( $this->author, $handler, $post, $nonce );
				$this->fail( "Expected a refusal: {$code}." );
			} catch ( WPDieException $e ) {
				$this->assertSame( 403, $e->getCode(), $code );
			}
		}
	}

	/**
	 * A name groups its clients under the newest one's row, each client listed under its app's pill. Every control acts
	 * on the client it shows; "Disconnect all" on every client of the name, and nothing else.
	 */
	public function test_one_row_per_client_grouped_by_name(): void {
		$muse = array();
		for ( $i = 0; $i < 4; ++$i ) {
			$muse[] = $this->grant( $this->author, 'Muse' );
		}
		$claude = $this->grant( $this->author, 'Claude' );
		$others = $this->grant( $this->other, 'Muse' );
		$lower  = $this->grant( $this->author, 'muse' );
		$muse[] = $this->grant( $this->author, 'Muse' );
		global $wpdb;
		$col = static fn( string $field, int $id ) => $wpdb->get_var( $wpdb->prepare( "SELECT {$field} FROM %i WHERE id = %d", $wpdb->prefix . 'aiwm_grants', $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$set = static fn( int $id, array $fields ) => $wpdb->update( $wpdb->prefix . 'aiwm_grants', $fields, array( 'id' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		// Muse registers a new client each time: five clients, one top row and four folded.
		$rows = array_column( Connections::rows( $this->author ), null, 'app' );
		$this->assertSame( array( 'Muse', 'muse', 'Claude' ), array_keys( $rows ), 'newest first; names that differ in case are different apps' );
		$this->assertSame( 5, $rows['Muse']['total'] );
		$this->assertSame( 1, $rows['Muse']['count'], 'the top row is one client' );
		$this->assertSame( end( $muse ), $rows['Muse']['grant_id'] );
		$this->assertSame( array_reverse( $muse ), array_column( $rows['Muse']['grants'], 'grant_id' ) );
		$this->assertCount( 4, Connections::rows( $this->admin ), 'the other person\'s Muse is its own row' );

		// Each row shows its own client's role, never a maximum, and its controls change only that client.
		$set( $muse[0], array( 'role' => 'author' ) );
		$set( end( $muse ), array( 'role' => 'drafts', 'publish_on' => null ) );
		$rows = array_column( Connections::rows( $this->author ), null, 'app' );
		$this->assertSame( 'drafts', $rows['Muse']['role'] );
		$this->assertSame( 'author', end( $rows['Muse']['grants'] )['role'] );
		$this->assertSame( 0, Connections::set_role( $muse[0], $this->author, 'drafts' ), 'a folded row\'s own May do' );
		$this->assertSame( 'drafts', $col( 'role', $muse[0] ) );
		$this->assertSame( 'author', $col( 'role', $muse[1] ), 'no other client changes' );
		$this->assertSame( 0, Connections::set_role( $muse[1], $this->author, 'drafts' ) );
		$this->assertTrue( Connections::set_role( $muse[1], $this->author, 'author' ) );
		$this->assertSame( 'author', $col( 'role', $muse[1] ) );
		$this->assertNull( $col( 'publish_on', $muse[1] ), 'raised into publishing by its person: still closed until Let it publish (#288)' );
		$this->assertSame( 'drafts', $col( 'role', end( $muse ) ), 'the top row is untouched' );
		$this->assertNull( $col( 'publish_on', end( $muse ) ) );

		$page = $this->page_as( $this->author );
		$this->assertSame( 6, substr_count( self::block( $page, 'muse' ), '<li><p><strong>' ), 'every Muse client, in either case, is listed under the Muse pill' );
		$this->assertStringNotContainsString( '<li>', self::block( $page, 'claude' ), 'one Claude connection is no list' );
		$this->assertSame( 7, substr_count( $page, 'value="aiwm_role"' ), 'a May do per client' );
		$this->assertSame( 7, substr_count( $page, 'value="aiwm_disconnect"' ), 'a Disconnect per client' );
		$this->assertSame( 1, substr_count( $page, 'value="aiwm_disconnect_all"' ) );
		$this->assertStringContainsString( '<details class="aiwm-confirm"><summary>Disconnect all Muse</summary><span class="aiwm-ask-text">This ends all 5 Muse connections. They stop at once. You can connect them again any time.</span>', $page );

		// One client's Disconnect revokes only it.
		$this->post_as( $this->author, 'handle_disconnect', array( 'grant_id' => (string) $muse[2] ), 'aiwm_disconnect_' . $muse[2] );
		$this->assertFalse( self::live( $muse[2] ) );
		$this->assertTrue( self::live( $muse[1] ) );
		$this->assertTrue( self::live( end( $muse ) ) );
		// Disconnect all revokes every client of the name, and nothing else.
		$to = $this->post_as( $this->author, 'handle_disconnect_all', array( 'grant_id' => (string) end( $muse ) ), 'aiwm_disconnect_all_' . end( $muse ) );
		$this->assertStringContainsString( 'aiwm_done=disconnected', $to );
		foreach ( $muse as $g ) {
			$this->assertFalse( self::live( $g ) );
		}
		$this->assertTrue( self::live( $claude ) );
		$this->assertTrue( self::live( $lower ) );
		$this->assertTrue( self::live( $others ), 'another person\'s Muse connection is theirs' );
		$this->assertSame( array( 'muse', 'Claude' ), array_column( Connections::rows( $this->author ), 'app' ) );
	}

	/** #317: several of one app are a list, each headed by the day it connected; a line all of them say is said once, above it. */
	public function test_several_of_one_app_are_a_dated_list_with_a_shared_line_once(): void {
		global $wpdb;
		update_option( 'date_format', 'F j, Y' );
		$ids = array();
		foreach ( array( '2026-12-01 10:00:00', '2026-12-03 10:00:00', '2026-12-05 10:00:00' ) as $day ) {
			$ids[] = $this->grant( $this->author, 'Muse' );
			$wpdb->update( $wpdb->prefix . 'aiwm_grants', array( 'created_at' => $day ), array( 'id' => end( $ids ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		$wpdb->update( $wpdb->prefix . 'aiwm_grants', array( 'last_used' => '2026-12-06 09:00:00' ), array( 'id' => $ids[0] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$block = self::block( $this->page_as( $this->author ), 'muse' );
		$acts  = '<p class="aiwm-muted">Acts as you (' . esc_html( get_userdata( $this->author )->user_login ) . ', Author)</p>';
		$this->assertMatchesRegularExpression( '#^' . preg_quote( $acts, '#' ) . '(<p class="description aiwm-publishing">[^<]*</p>)?<ul class="aiwm-conn-list">#', $block, 'the line all three say, once, above the list (with where publishing stands, when they share that too)' );
		$this->assertSame( 1, substr_count( $block, $acts ) );
		$css = (string) file_get_contents( dirname( AIWM_FILE ) . '/assets/admin.css' );
		$this->assertMatchesRegularExpression( '#\.aiwm-conn-list:not\(:first-child\) > li:first-child \{[^}]*padding-top: 14px;[^}]*border-top: 1px solid#', $css, 'a rule and space between the shared line and the first heading (#326)' );
		$this->assertSame( 3, preg_match_all( '#<li><p><strong>Muse, connected (December \d, 2026)</strong></p>#', $block, $m ) );
		$this->assertSame( array( 'December 5, 2026', 'December 3, 2026', 'December 1, 2026' ), $m[1], 'newest first, each by its day' );
		$this->assertSame( 2, substr_count( $block, '<p class="aiwm-muted">Not used yet</p>' ), 'its heading already says the day it connected' );
		$this->assertStringContainsString( '<p class="aiwm-muted">Last used December 6, 2026</p>', $block );
		$this->assertSame( 3, substr_count( $block, '<details class="aiwm-confirm"><summary>Disconnect</summary>' ), 'each its own Disconnect' );
		// The other direction: a line not all of them say stays with each one's own.
		$this->grant( $this->other, 'Muse' );
		$admin = self::block( $this->page_as( $this->admin ), 'muse' );
		$this->assertStringStartsWith( '<ul class="aiwm-conn-list">', $admin, 'two people\'s: no line is said by all' );
		$this->assertSame( 3, substr_count( $admin, '<p class="aiwm-muted">Acts as ' . esc_html( get_userdata( $this->author )->display_name ) . ' (' ) );
		$this->assertSame( 1, substr_count( $admin, '<p class="aiwm-muted">Acts as ' . esc_html( get_userdata( $this->other )->display_name ) . ' (' ) );
	}

	/** Disconnect never catches a connection made after the page was shown. */
	public function test_disconnect_leaves_a_newer_connection_of_the_same_app(): void {
		$shown = $this->grant( $this->author, 'Muse' );
		$newer = $this->grant( $this->author, 'Muse' );
		$this->assertSame( 1, Connections::disconnect( $shown, $this->author ) );
		$this->assertTrue( self::live( $newer ) );
	}

	public function test_disconnect_requires_nonce(): void {
		$grant = $this->grant( $this->author );
		$older = $this->grant( $this->author );
		$other = $this->grant( $this->author );
		$cases = array(
			'no nonce'                      => array( 'handle_disconnect', array( 'grant_id' => (string) $grant ) ),
			'another grant\'s'              => array( 'handle_disconnect', array( 'grant_id' => (string) $grant ), 'aiwm_disconnect_' . $other ),
			'the other action\'s'           => array( 'handle_disconnect', array( 'grant_id' => (string) $grant ), 'aiwm_role_' . $grant ),
			'a newer grant\'s'              => array( 'handle_disconnect', array( 'grant_id' => (string) $older ), 'aiwm_disconnect_' . $grant ),
		);
		foreach ( $cases as $label => $case ) {
			try {
				$this->post_as( $this->author, $case[0], $case[1], $case[2] ?? null );
				$this->fail( $label . ': expected a refusal.' );
			} catch ( WPDieException $e ) {
				$this->assertTrue( self::live( $grant ) && self::live( $older ) && self::live( $other ), $label );
			}
		}
		// The control: the same request with its own nonce goes through.
		$this->post_as( $this->author, 'handle_disconnect', array( 'grant_id' => (string) $grant ), 'aiwm_disconnect_' . $grant );
		$this->assertFalse( self::live( $grant ) );
	}

	public function test_values_are_escaped_on_the_page(): void {
		// Written straight to the database: registration and wp_update_user would clean them first, and the page must
		// not rely on that.
		global $wpdb;
		$grant = $this->grant( $this->author );
		$wpdb->update( $wpdb->prefix . 'aiwm_grants', array( 'client_name' => '<script>alert(1)</script>"\'' ), array( 'id' => $grant ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->update( $wpdb->users, array( 'display_name' => '<img src=x onerror=alert(2)>' ), array( 'ID' => $this->author ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		clean_user_cache( $this->author );
		$page = $this->page_as( $this->admin );
		$this->assertStringNotContainsString( '<script>alert(1)', $page );
		$this->assertStringNotContainsString( '<img src=x', $page );
		$this->assertStringContainsString( '&lt;script&gt;alert(1)&lt;/script&gt;&quot;&#039;', $page );
		$this->assertStringContainsString( '&lt;img src=x onerror=alert(2)&gt;', $page );
		$this->assertStringNotContainsString( '<script', $page, 'no inline script on the page' );
	}

	/**
	 * A connection missing a tool it would get by connecting again gets Reconnect (#228): for its own person, a button
	 * that ends this connection so the app signs in again with the Allow screen; for anyone else, who can.
	 */
	public function test_a_row_that_needs_a_reconnect_ends_it_for_its_own_person(): void {
		$this->assertTrue( $this->add_feature( self::addon_feature( array( 'tools_file' => self::fixture( 'destructive.tools.json' ) ) ) ) );
		$this->switch_feature( 'notes', true );
		$client = Clients::register(
			array(
				'client_name'   => 'Claude',
				'redirect_uris' => array( 'https://claude.ai/api/mcp/auth_callback' ),
			)
		)['client_id'];
		$all    = Features::approvals( Features::listed() );
		$change = static function ( string $name, array $field ) use ( $all ): array {
			return array_map( static fn( $e ) => $name === $e['name'] ? array_merge( $e, $field ) : $e, $all );
		};
		// The visible text names the tools a reconnect would add, by their labels (#174, #188).
		$button_for = static fn( string $tools ): string => '<button type="submit" class="aiwm-reconnect">Reconnect to add ' . esc_html( $tools ) . '</button>';
		$button     = $button_for( 'Remember a <note>' );

		// Approved while acme/remember was not destructive; it is now.
		$stale = Tokens::create_grant( $client, $this->author, $change( 'acme/remember', array( 'destructive' => false ) ), \AIWithMe\OAuth\Ceiling::highest( $this->author ) );
		$page  = $this->page_as( $this->author );
		$this->assertSame( 1, substr_count( $page, $button ) );
		$this->assertStringContainsString( 'value="aiwm_reconnect"', $page );
		$this->assertStringContainsString( '<summary class="aiwm-reconnect">Reconnect to add ' . esc_html( 'Remember a <note>' ) . '</summary><span class="aiwm-ask-text">' . esc_html( "This ends this Claude connection. Then use AI With Me in the app. If it doesn't ask you to sign in, remove and add its connector again. Signing in shows the Allow screen, where you choose what it may do and its memory." ) . '</span>', $page, 'asked on the page, like Disconnect (#233)' );
		// A second connection of the same app, just as stale: the newest has Reconnect, the older one doesn't (#221).
		$newest = Tokens::create_grant( $client, $this->author, $change( 'acme/remember', array( 'destructive' => false ) ), \AIWithMe\OAuth\Ceiling::highest( $this->author ) );
		$twice  = $this->page_as( $this->author );
		$this->assertSame( 2, substr_count( $twice, '<li><p><strong>Claude, connected ' ), 'control: both are listed' );
		$this->assertSame( 1, substr_count( $twice, 'name="action" value="aiwm_reconnect"' ), 'Reconnect once per app, not on every row' );

		// Approved from another provider, on another person's row.
		Tokens::create_grant( $client, $this->other, $change( 'ai-with-me/site-info', array( 'provider' => 'someone-else' ) ), \AIWithMe\OAuth\Ceiling::highest( $this->other ) );
		$this->assertStringContainsString( $button_for( wp_get_ability( 'ai-with-me/site-info' )->get_label() ), $this->page_as( $this->other ) );

		// An administrator sees whose row it is and who can reconnect it, by display name, never a button that would end it.
		wp_update_user(
			array(
				'ID'           => $this->author,
				'display_name' => 'Ada Author',
			)
		);
		Tokens::create_grant( $client, $this->admin, $all, \AIWithMe\OAuth\Ceiling::highest( $this->admin ) );
		$page = $this->page_as( $this->admin );
		$this->assertStringNotContainsString( 'class="aiwm-reconnect"', $page, 'the admin\'s own row needs none, and others\' rows get no button' );
		$this->assertStringContainsString( '<span class="aiwm-muted">' . esc_html( "Connected by Ada Author. Only Ada Author can reconnect it. Until then it can't use Remember a <note>." ) . '</span>', $page );
		$this->assertStringNotContainsString( 'Connected by ' . get_userdata( $this->author )->user_login, $page, 'the display name, never the login' );
		$this->assertStringNotContainsString( 'Connected by', $this->page_as( $this->author ), 'never on the viewer\'s own rows' );

		// A switched-off feature is not offered by reconnecting, so it never asks.
		$this->switch_feature( 'notes', false );
		$this->assertStringNotContainsString( 'Reconnect to add', $this->page_as( $this->author ), 'a switched-off feature' );
		$this->switch_feature( 'notes', true );

		// Pressing it ends that connection only, and the page says what happens next.
		$to = $this->post_as( $this->author, 'handle_reconnect', array( 'grant_id' => (string) $newest ), 'aiwm_reconnect_' . $newest );
		$this->assertStringContainsString( 'aiwm_done=reconnect', $to );
		$this->assertFalse( self::live( $newest ) );
		$this->assertFalse( self::live( $stale ), 'and the same registration\'s older one, as Disconnect does, so no old token skips the Allow screen' );
		$_GET['aiwm_done'] = 'reconnect';
		ob_start();
		Connections::notice();
		unset( $_GET['aiwm_done'] );
		$this->assertStringContainsString( esc_html( "Now use AI With Me in the app. If it doesn't ask you to sign in, remove and add its connector again." ), (string) ob_get_clean() );
		// Someone else can't end it through Reconnect.
		$theirs = Tokens::create_grant( $client, $this->other, $all, \AIWithMe\OAuth\Ceiling::highest( $this->other ) );
		$this->expectException( WPDieException::class );
		$this->post_as( $this->author, 'handle_reconnect', array( 'grant_id' => (string) $theirs ), 'aiwm_reconnect_' . $theirs );
	}

	/** Only someone who can edit posts sees or keeps a connection on the page: may_view's edit_posts check. */
	public function test_without_edit_posts_there_is_no_connection_to_see(): void {
		$user = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$this->grant( $user );
		$this->assertSame( array(), Connections::rows( $user ) );
		// The control: the same person, given edit_posts, sees it.
		( new WP_User( $user ) )->add_cap( 'edit_posts' );
		$this->assertCount( 1, Connections::rows( $user ) );
	}

	public function test_the_page_needs_edit_posts(): void {
		global $menu, $submenu;
		$saved = array( $menu, $submenu );
		try {
			wp_set_current_user( $this->admin );
			$menu    = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride
			$submenu = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride
			Menu::add_page();
			$this->assertSame( array( 'edit_posts' ), array_values( array_unique( array_merge( array_column( array_filter( $menu, static fn( $m ) => Menu::SLUG === $m[2] ), 1 ), array_column( $submenu[ Menu::SLUG ] ?? array(), 1 ) ) ) ) );
		} finally {
			list( $menu, $submenu ) = $saved; // phpcs:ignore WordPress.WP.GlobalVariablesOverride
		}
	}

	public function test_author_can_open_the_page(): void {
		global $submenu, $_wp_submenu_nopriv, $_wp_menu_nopriv, $menu, $pagenow, $plugin_page, $_registered_pages;
		$saved = array( $submenu, $_wp_submenu_nopriv, $_wp_menu_nopriv, $menu, $pagenow, $plugin_page, $_registered_pages );
		try {
			foreach ( array(
				$this->author => true,
				$this->admin  => true,
				self::factory()->user->create( array( 'role' => 'subscriber' ) ) => false,
			) as $user => $may ) {
				wp_set_current_user( $user );
				$submenu            = array( 'options-general.php' => array() ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride
				$menu               = array( 80 => array( 'Settings', 'manage_options', 'options-general.php' ) ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride
				$_wp_submenu_nopriv = array();
				$_wp_menu_nopriv    = array();
				$_registered_pages  = array();
				Menu::add_page();
				$pagenow     = 'admin.php'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride
				$plugin_page = Menu::SLUG; // phpcs:ignore WordPress.WP.GlobalVariablesOverride
				$this->assertSame( $may, user_can_access_admin_page(), "user {$user}" );
			}
			$this->assertNotSame( '', $this->page_as( $this->author ) );
		} finally {
			list( $submenu, $_wp_submenu_nopriv, $_wp_menu_nopriv, $menu, $pagenow, $plugin_page, $_registered_pages ) = $saved; // phpcs:ignore WordPress.WP.GlobalVariablesOverride
		}
	}

	private function menu_page( int $user, string $tab = '' ): string {
		wp_set_current_user( $user );
		$_GET['tab'] = $tab;
		ob_start();
		Menu::render();
		unset( $_GET['tab'] );
		return (string) ob_get_clean();
	}

	public function test_menu_is_top_level_and_settings_entry_is_gone(): void {
		global $menu, $submenu;
		$saved = array( $menu, $submenu );
		try {
			wp_set_current_user( $this->author );
			$menu    = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride
			$submenu = array( 'options-general.php' => array() ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride
			do_action( 'admin_menu' );
			$this->assertContains( 'ai-with-me', array_column( $menu, 2 ) );
			$this->assertContains( 'AI With Me', array_column( $menu, 0 ) );
			$this->assertSame( array(), $submenu[ Menu::SLUG ] ?? array(), 'no submenu: one sidebar item' );
			$this->assertNotContains( 'ai-with-me-connections', array_column( $submenu['options-general.php'], 2 ) );
		} finally {
			list( $menu, $submenu ) = $saved; // phpcs:ignore WordPress.WP.GlobalVariablesOverride
		}
	}

	public function test_menu_urls(): void {
		$this->assertSame( admin_url( 'admin.php?page=ai-with-me' ), Menu::url() );
	}

	public function test_role_name_reads_the_first_role_wherever_its_key_is(): void {
		$user        = new WP_User( $this->author );
		$user->roles = array( 1 => 'editor' );
		$this->assertSame( 'Editor', Menu::role_name( $user ) );
		$user->roles = array();
		$this->assertSame( '', Menu::role_name( $user ) );
		$user->roles = array( 'no_such_role' );
		$this->assertSame( '', Menu::role_name( $user ) );
	}

	public function test_notes_say_when_the_chosen_store_is_not_available(): void {
		$this->assertTrue( $this->add_feature( self::addon_feature( array( 'store' => array( 'topics' => 'list' ) ) ) ), implode( ' ', $this->new_problems() ) );
		$this->switch_feature( 'notes', true );
		$key = Features::switch_key( 'notes' );
		$p   = new ReflectionProperty( Stores::class, 'providers' );
		$p->setAccessible( true );
		$was = $p->getValue();
		try {
			// the default store, in one plain line under the feature's own name (#169)
			$this->assertStringContainsString( '<strong>Notes</strong>: notes are kept in this site&#039;s database.</p>', $this->menu_page( $this->admin, 'memory' ) );
			// GitHub is named only while its add-on is active and not already chosen, never beside a line that contradicts it (#208).
			$move = 'Notes can move to GitHub once you turn that on in Settings, AI With Me: GitHub.';
			$this->assertStringNotContainsString( 'GitHub', $this->menu_page( $this->admin, 'memory' ), 'no GitHub store add-on' );
			$p->setValue( null, $was + array( 'ai-with-me-store-github/github' => Aiwm_Other_Memory_Store::class ) );
			$this->assertStringContainsString( $move, $this->menu_page( $this->admin, 'memory' ), 'the add-on is active' );
			update_option( Stores::OPTION, array( $key => 'ai-with-me-store-github/github' ) );
			$page = $this->menu_page( $this->admin, 'memory' );
			$this->assertStringContainsString( 'notes are kept in ai-with-me-store-github/github.', $page );
			$this->assertStringNotContainsString( $move, $page, 'already chosen' );
			$this->assertStringNotContainsString( 'this site&#039;s database', $page );
			delete_option( Stores::OPTION );
			$p->setValue( null, $was );
			$p->setValue( null, $was + array( 'real-addon/store' => Aiwm_Other_Memory_Store::class ) );
			update_option( Stores::OPTION, array( $key => 'real-addon/store' ) );
			$this->assertStringContainsString( 'notes are kept in real-addon/store.', $this->menu_page( $this->admin, 'memory' ) );
			update_option( Stores::OPTION, array( $key => 'gone-addon/store' ) );
			$page = $this->menu_page( $this->admin, 'memory' );
			$this->assertStringContainsString( 'not available right now', $page );
			$this->assertStringContainsString( 'gone-addon/store', $page );
		} finally {
			$p->setValue( null, $was );
			delete_option( Stores::OPTION );
		}
	}

	public function test_an_addon_menu_page_registered_at_priority_10_sits_under_the_parent(): void {
		global $menu, $submenu, $_registered_pages, $_parent_pages, $pagenow, $plugin_page;
		$saved = array( $menu, $submenu, $_registered_pages, $_parent_pages, $pagenow, $plugin_page );
		$cb    = static function () {
			add_submenu_page( Menu::SLUG, 'AI note storage', 'AI note storage', 'manage_options', 'aiwm-notes-page', '__return_null' );
		};
		try {
			wp_set_current_user( $this->admin );
			$menu = $submenu = $_registered_pages = $_parent_pages = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride
			$this->assertSame( 9, has_action( 'admin_menu', array( Menu::class, 'add_page' ) ), 'before any add-on at the default priority' );
			add_action( 'admin_menu', $cb );
			do_action( 'admin_menu' );
			$this->assertSame( 'ai-with-me_page_aiwm-notes-page', get_plugin_page_hookname( 'aiwm-notes-page', Menu::SLUG ) );
			$this->assertArrayHasKey( 'ai-with-me_page_aiwm-notes-page', $_registered_pages );
			// admin.php resolves the hook after admin_menu, as here; it must find the add-on's own, or the page dies.
			$pagenow     = 'admin.php'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride
			$plugin_page = 'aiwm-notes-page'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride
			$this->assertSame( 'ai-with-me_page_aiwm-notes-page', get_plugin_page_hook( 'aiwm-notes-page', 'admin.php' ) );
			$this->assertSame( 10, has_action( 'admin_head', array( Menu::class, 'hide_addons' ) ), 'hidden only once the hook is resolved' );
			Menu::hide_addons();
			$this->assertNull( get_plugin_page_hook( 'aiwm-notes-page', 'admin.php' ), 'the control: hidden before resolving, it would not load' );
			$pagenow = $plugin_page = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride
			$this->assertNotContains( 'aiwm-notes-page', array_column( $submenu[ Menu::SLUG ], 2 ), 'out of the sidebar' );
			$this->assertStringContainsString( '>AI note storage</a>', $this->menu_page( $this->admin, 'more' ), 'More links to it' );
			$this->assertStringNotContainsString( '>AI note storage</a>', $this->menu_page( $this->author, 'more' ), 'not for someone who cannot open it' );
			wp_set_current_user( $this->admin );
			add_submenu_page( Menu::SLUG, 'Files', 'Files', 'manage_options', 'edit.php?post_type=aiwm_note' );
			Menu::collect_addons();
			Menu::hide_addons();
			$this->assertSame( array(), $submenu[ Menu::SLUG ], 'neither the add-ons nor a copy of the page itself' );
			$this->assertStringContainsString( 'href="' . esc_url( admin_url( 'edit.php?post_type=aiwm_note' ) ) . '">Files</a>', $this->menu_page( $this->admin, 'more' ) );
		} finally {
			remove_action( 'admin_menu', $cb );
			list( $menu, $submenu, $_registered_pages, $_parent_pages, $pagenow, $plugin_page ) = $saved; // phpcs:ignore WordPress.WP.GlobalVariablesOverride
		}
	}

	public function test_old_settings_url_redirects_to_the_new_page(): void {
		global $pagenow;
		$saved = $pagenow;
		try {
			$pagenow = 'options-general.php'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride
			foreach ( array( $this->admin, $this->author, self::factory()->user->create( array( 'role' => 'subscriber' ) ) ) as $user ) {
				wp_set_current_user( $user );
				$_GET['page'] = 'ai-with-me-connections';
				try {
					Menu::redirect_old();
					$this->fail( 'No redirect.' );
				} catch ( Aiwm_Redirected $r ) {
					$this->assertSame( Menu::url(), $r->getMessage() );
				}
			}
			$_GET['page'] = 'something-else';
			Menu::redirect_old();
			$pagenow      = 'admin.php'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride
			$_GET['page'] = 'ai-with-me-connections';
			Menu::redirect_old();
		} finally {
			unset( $_GET['page'] );
			$pagenow = $saved; // phpcs:ignore WordPress.WP.GlobalVariablesOverride
		}
		$this->assertTrue( true, 'any other page is left alone' );
	}

	/**
	 * #317: the page is in tabs, Your AI apps first: one box with every app's pill and steps, the address and Copy, a QR code
	 * each, and a connected app's block; no tab, link or row control names a Connect tab, and Memory and More are their own.
	 */
	public function test_page_is_in_tabs_apps_memory_and_more(): void {
		$slot = new MockAction();
		add_action( 'aiwm_connect_card_roles', array( $slot, 'action' ) );
		// Both with Let it publish pressed: a new grant starts closed (#288).
		foreach ( array( 'Muse', 'Claude' ) as $app ) {
			$this->assertTrue( Connections::open_publishing( $this->grant( $this->author, $app ), $this->author ) );
		}
		$page = $this->menu_page( $this->author );
		$this->assertSame( 1, $slot->get_call_count(), 'the roles slot is there, once' );
		$memory = $this->menu_page( $this->author, 'memory' );
		$more   = $this->menu_page( $this->author, 'more' );
		$this->assertStringContainsString( '<h1>AI With Me</h1>', $page );
		$this->assertStringContainsString( 'Your AI apps remember you and work on this site.', $page );
		$tab = static fn( string $id, string $label, bool $open = false ): string => '<a class="aiwm-tab" href="' . esc_url( Menu::url( $id ) ) . '"' . ( $open ? ' aria-current="page"' : '' ) . '>' . $label . '</a>';
		$this->assertStringContainsString( '<nav class="aiwm-tabs" aria-label="AI With Me sections">' . $tab( 'apps', 'Your AI apps', true ) . $tab( 'memory', 'Memory' ) . $tab( 'more', 'More' ) . '</nav>', $page );
		$this->assertStringContainsString( $tab( 'features', 'Settings' ), $this->menu_page( $this->admin ), 'an administrator also has Settings' );
		$this->assertSame( $page, $this->menu_page( $this->author ), 'the old Connect address is any unknown tab: Your AI apps' );
		foreach ( array( $page, $memory, $more, $this->menu_page( $this->admin, 'features' ), $this->menu_page( $this->other ) ) as $html ) {
			$this->assertStringNotContainsString( 'tab=connect', $html, 'nothing links to a Connect tab' );
			$this->assertStringNotContainsString( 'Connect an AI app', $html );
		}
		$this->assertStringContainsString( '<section id="aiwm-apps" class="aiwm-card aiwm-connect" aria-labelledby="aiwm-apps-h" data-aiwm-picker><div class="aiwm-title"><h2 id="aiwm-apps-h">Your AI apps</h2><p>Copy this, or pick your app for its steps. It connects as whoever signs in on the Allow screen.</p>', $page );
		foreach ( Steps::apps() as $slug => $app ) {
			$this->assertMatchesRegularExpression( '#<a role="tab" class="aiwm-pill" href="' . preg_quote( esc_url( Menu::pill_url( $slug ) ), '#' ) . '"[^>]*data-aiwm-pick="' . $slug . '"[^>]*>' . preg_quote( esc_html( $app['name'] ), '#' ) . '(<span class="screen-reader-text"> \(connected\)</span>)?</a>#', $page );
			foreach ( $app['steps'] as $step ) {
				$this->assertStringContainsString( '<li>' . Steps::step( $step ) . '</li>', $page );
			}
			$this->assertStringContainsString( '<div class="aiwm-qr" data-app="' . $slug . '"', $page, 'a QR code per app' );
		}
		// One name everywhere (#92): the server a person adds is ai-with-me, never aiwm.
		$this->assertStringContainsString( '<li>' . esc_html( 'In your terminal run: claude mcp add --transport http ai-with-me ' . Server::url() ) . '</li>', $page );
		$this->assertStringContainsString( '<li>' . esc_html( 'Run /mcp in Claude Code and pick ai-with-me.' ) . '</li>', $page );
		$this->assertStringNotContainsString( 'http aiwm', $page );
		$this->assertStringNotContainsString( 'pick aiwm', $page );
		$this->assertStringContainsString( '<p class="aiwm-address-text" id="aiwm-addr" aria-label="Connector address">' . esc_html( Server::url() ) . '</p>', $page, 'the whole address, as text that wraps' );
		$this->assertMatchesRegularExpression( '#<button type="button" class="aiwm-primary" data-aiwm-copy="' . preg_quote( esc_attr( Server::url() ), '#' ) . '" data-aiwm-copied="Copied" aria-label="Copy the address">Copy</button>#', $page );
		$this->assertSame( count( Steps::apps() ), substr_count( $page, '<svg width="160" height="160"' ) );
		$this->assertStringContainsString( 'aria-label="QR code that opens this connection on your phone"', $page );
		$this->assertStringContainsString( '<div class="aiwm-qr-caption">On your phone? Scan to open these steps.</div>', $page, 'the hosted Home\'s caption, word for word (#362)' );
		$this->assertSame( count( Steps::apps() ), substr_count( $page, 'class="aiwm-qr-caption"' ), 'one caption with each code' );
		// Each connected app's block, under its pill: its controls, then Reconnect and Disconnect in one row.
		wp_set_current_user( $this->author ); // The viewer the nonces were made for.
		foreach ( Connections::rows( $this->author ) as $row ) {
			$back = Menu::pill_url( strtolower( $row['app'] ) );
			$row += array( 'pill' => strtolower( $row['app'] ) ); // As the box draws it: its forms return to its pill.
			$this->assertStringContainsString( 'May do', Connections::row_controls( $row ) );
			$this->assertStringContainsString( Connections::row_controls( $row ) . '<div class="aiwm-acts">' . Connections::reconnect_link( $row ) . Connections::reconnect_button( $row ) . Connections::disconnect_button( $row, $back ) . '</div>', self::block( $page, strtolower( $row['app'] ) ) );
		}
		foreach ( array( '>Let it publish</button>', 'Publishing needs a reconnect', 'value="aiwm_publish_on"', 'value="aiwm_publish_off"' ) as $control ) {
			$this->assertStringNotContainsString( $control, $page, 'no old publishing control, and nothing to open on an open one' );
		}
		$this->assertSame( 2, substr_count( $page, 'name="action" value="aiwm_close_publishing"' ), 'each open one of yours has Stop publishing (#237)' );
		$this->assertMatchesRegularExpression( '#<section id="more".*<summary>Add-ons</summary>.*<summary>Undo what an AI published</summary>#s', $more );
		$this->assertStringNotContainsString( 'class="aiwm-more-row"', $more, 'no agent-login page registered' );
		$this->assertSame( 3, substr_count( $more, '<span class="aiwm-muted">Not installed</span>' ), 'each of our add-ons, none active' );
		$this->assertStringContainsString( '<section id="aiwm-notes" class="aiwm-card aiwm-notes" aria-labelledby="aiwm-notes-h"><h2 id="aiwm-notes-h">Your notes</h2>', $memory );
		$this->assertStringContainsString( 'No feature that keeps notes is switched on yet.', $memory );
		$this->assertStringNotContainsString( 'value="aiwm_features"', $more . $memory, 'the switches are for administrators, on their own tab' );
		$this->assertStringNotContainsString( 'tab=features', $page, 'no Features tab for an author' );
		$this->assertStringContainsString( 'value="aiwm_features"', $this->menu_page( $this->admin, 'features' ) );
		$this->assertStringNotContainsString( 'value="aiwm_features"', $this->menu_page( $this->author, 'features' ), 'an author asking for Features gets their first tab, not the switches' );
		foreach ( array( $page, $memory, $more ) as $html ) {
			$this->assertStringNotContainsString( '<script', $html );
			$this->assertStringNotContainsString( 'onclick', $html );
		}
	}

	/**
	 * #317: a connected app's block, as the service's: one muted line (Last used <day>, or Not used yet and the day it
	 * connected), Acts as, its controls, then Disconnect, which asks on the page with the service's words and a Cancel
	 * back to the same pill. The box holds no other disclosure: no folded rows, only the asks of its own buttons.
	 */
	public function test_a_connected_apps_block_says_its_line_and_asks_before_disconnect(): void {
		global $wpdb;
		update_option( 'date_format', 'F j, Y' );
		$g = $this->grant( $this->author, 'Claude' );
		$wpdb->update( $wpdb->prefix . 'aiwm_grants', array( 'created_at' => '2026-12-04 05:17:00' ), array( 'id' => $g ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$page  = $this->menu_page( $this->author );
		$block = self::block( $page, 'claude' );
		$back  = esc_url( admin_url( 'admin.php?page=ai-with-me&tab=apps&app=claude' ) );
		$this->assertStringStartsWith( '<p class="aiwm-muted">Not used yet · connected December 4, 2026</p><p class="aiwm-muted">Acts as you (' . esc_html( get_userdata( $this->author )->user_login ) . ', Author)</p>', $block );
		$this->assertStringContainsString( '<details class="aiwm-confirm"><summary>Disconnect</summary><span class="aiwm-ask-text">It stops at once. You can connect it again any time.</span> <form ', $block );
		$this->assertMatchesRegularExpression( '#<input type="hidden" name="action" value="aiwm_disconnect"><input type="hidden" name="grant_id" value="' . $g . '"><input type="hidden" name="app" value="claude"><input type="hidden" id="_wpnonce" name="_wpnonce" value="[0-9a-f]+" />.*?<button type="submit" class="aiwm-danger">Yes, disconnect</button></form> <a class="aiwm-cancel" href="' . preg_quote( $back, '#' ) . '">Cancel</a></details></div>$#s', $block, 'the nonce-checked POST, then Cancel back to this pill, closing the acts row' );
		$this->assertMatchesRegularExpression( '#<div class="aiwm-acts"><details class="aiwm-ask"><summary class="aiwm-reconnect">Reconnect to add [^<]+</summary>.*?</details> <details class="aiwm-confirm"><summary>Disconnect</summary>#s', $block, 'Reconnect and Disconnect share one row' );
		$wpdb->update( $wpdb->prefix . 'aiwm_grants', array( 'last_used' => '2026-12-05 18:02:00' ), array( 'id' => $g ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertStringStartsWith( '<p class="aiwm-muted">Last used December 5, 2026</p>', self::block( $this->menu_page( $this->author ), 'claude' ), 'the other direction: once used, the day it last was' );
		// No disclosure in the box but the asks of its own buttons, Learn more and the steps' one fold (#362): no folded rows.
		$box = (string) strstr( $page, '<section id="aiwm-apps"' );
		preg_match_all( '#<details( class="[^"]*")?>#', $box, $d );
		$this->assertSame( array(), array_diff( array_unique( $d[1] ), array( ' class="aiwm-confirm"', ' class="aiwm-ask"', ' class="aiwm-learn"', ' class="aiwm-learn aiwm-connecting-as"', ' class="aiwm-appsteps"' ) ), 'only the confirm, the plugin\'s own asks, Learn more and the steps fold' );
		$this->assertSame( 1, substr_count( $box, '<details class="aiwm-appsteps"' ), 'one fold, the steps\'' );
		$this->assertSame( 1, substr_count( $box, '<details class="aiwm-confirm">' ), 'Disconnect\'s confirm, once' );
		$this->assertStringNotContainsString( 'aiwm-fold', $box );
		$css = (string) file_get_contents( dirname( AIWM_FILE ) . '/assets/admin.css' );
		$this->assertStringContainsString( '.aiwm details.aiwm-confirm > summary::-webkit-details-marker { display: none; }', $css, 'no triangle' );
		$this->assertMatchesRegularExpression( '#\.aiwm details\.aiwm-confirm > summary \{[^}]*list-style: none;[^}]*border: 1px solid \#B32D2E;#', $css, 'a red outline button' );
		// #323: each ask is the same kind of button, with a Cancel back to this pill; Learn more is a quiet link; every control is 44px at 390.
		$asks = explode( '<details class="aiwm-ask">', $box );
		array_shift( $asks ); // what comes before the first ask.
		$this->assertNotEmpty( $asks, 'the box has asks' );
		foreach ( $asks as $ask ) {
			$this->assertStringContainsString( '<a class="aiwm-cancel" href="' . $back . '">Cancel</a></details>', substr( $ask, 0, (int) strpos( $ask, '</details>' ) + 10 ), 'each ask ends in Cancel back to the same pill' );
		}
		foreach ( array( 'aiwm-ask', 'aiwm-learn' ) as $name ) {
			$this->assertStringContainsString( '.aiwm details.' . $name . ' > summary::-webkit-details-marker { display: none; }', $css, $name . ': no marker' );
			$this->assertMatchesRegularExpression( '#\.aiwm details\.' . $name . ' > summary \{[^}]*list-style: none;#', $css, $name . ': no list marker' );
		}
		$this->assertStringNotContainsString( 'aiwm-ask[open] > summary::after', $css, 'Cancel closes an ask now, so no ×' );
		$this->assertStringContainsString( '.aiwm details.aiwm-ask[open] { position: relative; display: inline-block; vertical-align: top; max-width: 28rem; }', $css, 'an open ask sits in line with the words before it' );
		$this->assertStringContainsString( '.aiwm details.aiwm-ask[open] > summary { position: absolute; width: 1px; height: 1px; min-height: 0; padding: 0; border: 0; overflow: hidden; clip: rect(0 0 0 0); white-space: nowrap; }', $css, 'open, the ask says its action once, as the confirm button' );
		foreach ( array( '.aiwm details.aiwm-ask > summary:focus-visible', '.aiwm a.aiwm-cancel:focus-visible', '.aiwm details.aiwm-learn > summary:focus-visible', '.aiwm .aiwm-ask button[type="submit"]:focus-visible', '.aiwm-publishing:has(details[open])' ) as $focus ) {
			$this->assertStringContainsString( $focus, $css, 'a keyboard focus ring on ' . $focus );
		}
		$this->assertStringContainsString( 'outline: 2px solid #2271B1; outline-offset: 2px;', $css );
		$this->assertMatchesRegularExpression( '#@media \(max-width: 782px\) \{[^@]*\.aiwm details\.aiwm-ask > summary, [^{]*\.aiwm a\.aiwm-cancel, [^{]*\.aiwm details\.aiwm-learn > summary \{ min-height: 44px; \}#', $css, 'every control 44px at phone width' );
	}

	/** A date with its time is the site's date and time, in its zone, the zone always named; a connection's day is the site's day. */
	public function test_when_names_its_zone_and_a_connections_day_is_the_sites(): void {
		update_option( 'date_format', 'F j, Y' );
		update_option( 'time_format', 'g:i a' );
		$this->assertSame( 'December 4, 2026 5:17 am UTC', Menu::when( '2026-12-04 05:17:00' ) );
		$g = $this->grant( $this->author, 'Claude' );
		global $wpdb;
		$wpdb->update( $wpdb->prefix . 'aiwm_grants', array( 'last_used' => '2026-12-04 05:17:00' ), array( 'id' => $g ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		update_option( 'timezone_string', 'America/Denver' );
		$this->assertSame( 'December 3, 2026 10:17 pm MST', Menu::when( '2026-12-04 05:17:00' ), 'in the site\'s zone, named' );
		$this->assertStringStartsWith( '<p class="aiwm-muted">Last used December 3, 2026</p>', self::block( $this->menu_page( $this->author ), 'claude' ), 'the site\'s day, not the UTC one' );
	}

	/**
	 * #228: under Last used, a connection says when it stops working from 7 days before its end, and once it has, that
	 * it stopped, with Reconnect still there; with the emails off too. A disconnected one is not listed at all.
	 */
	public function test_a_connection_says_when_it_stops_working(): void {
		global $wpdb;
		update_option( 'date_format', 'F j, Y' );
		$g = $this->grant( $this->author, 'Claude' );
		$this->assertIsArray( Tokens::issue_pair( $g, null ) );
		$line = function ( int $seconds ) use ( $wpdb, $g ): string {
			$wpdb->update( $wpdb->prefix . 'aiwm_tokens', array( 'expires_at' => gmdate( 'Y-m-d H:i:s', time() + $seconds ) ), array( 'grant_id' => $g ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$block = self::block( $this->menu_page( $this->author ), 'claude' );
			return preg_match( '#^<p class="aiwm-muted">[^<]*</p>(<p class="aiwm-expiry">[^<]*</p>)?<p class="aiwm-muted">Acts as#', $block, $m ) ? ( $m[1] ?? '' ) : 'no block';
		};
		$day  = static fn( int $s ): string => wp_date( 'F j, Y', time() + $s );
		$this->assertSame( '', $line( 8 * DAY_IN_SECONDS ), '8 days left: nothing new' );
		foreach ( array( 7 * DAY_IN_SECONDS - 60, DAY_IN_SECONDS, HOUR_IN_SECONDS ) as $s ) {
			$this->assertSame( '<p class="aiwm-expiry">Stops working on ' . $day( $s ) . ' unless Claude is used before then.</p>', $line( $s ), $s . ' seconds left' );
		}
		$stopped = '<p class="aiwm-expiry">Stopped working on ' . $day( -HOUR_IN_SECONDS ) . '. Reconnect to use Claude again.</p>';
		$this->assertSame( $stopped, $line( -HOUR_IN_SECONDS ) );
		$this->assertStringContainsString( '<input type="hidden" name="action" value="aiwm_reconnect">', self::block( $this->menu_page( $this->author ), 'claude' ), 'Reconnect stays' );
		update_option( Expiry::EMAILS, '0' );
		$this->assertSame( $stopped, $line( -HOUR_IN_SECONDS ), 'the notice shows with the emails off' );
		Tokens::revoke_grant( $g );
		$this->assertSame( 'no block', $line( 7 * DAY_IN_SECONDS - 60 ), 'a disconnected connection says nothing: it is not listed' );
	}

	/** An address too long for a code shows no code and no caption claiming one. */
	public function test_no_qr_and_no_caption_when_the_address_is_too_long(): void {
		$this->grant( $this->author );
		$long = static fn( $url ) => $url . '/' . str_repeat( 'x', 220 );
		add_filter( 'home_url', $long );
		try {
			$this->assertSame( '', Steps::qr( 'muse' ) );
			$page  = $this->menu_page( $this->author );
			$first = $this->menu_page( $this->other );
		} finally {
			remove_filter( 'home_url', $long );
		}
		foreach ( array( $page, $first ) as $html ) { // With a connection, and with none yet.
			$this->assertStringNotContainsString( '<svg width="160"', $html );
			$this->assertStringNotContainsString( 'On your phone? Scan', $html );
			$this->assertStringNotContainsString( 'aiwm-qr-slot', $html );
		}
	}

	/** Memory counts the notes in the site's own tables; a store it cannot count shows no number, never 0. */
	public function test_memory_shows_a_real_count_or_no_number(): void {
		$this->grant( $this->author );
		// #289: with no feature keeping notes (the Memory add-on missing or switched off), the tab says what's needed.
		$learn   = '</p><details class="aiwm-learn"><summary>How your notes work</summary><p>Apps given memory when they connected can read and add to them. The Memory add-on adds team notes and skills to this tab, for notes your team approves, and Note storage sets where all notes are kept.</p></details>';
		$none    = '<p>Saving notes needs the <a href="https://ai-with-me.com/add-ons/">Memory add-on</a>. Once an administrator switches Memory on under Settings, connect your app again so it can save and recall notes.' . $learn;
		$unknown = '<p>Your own notes, saved by your AI apps.' . $learn;
		$this->assertStringContainsString( $none, $this->menu_page( $this->author, 'memory' ), 'no feature keeps notes' );
		$this->assertTrue( $this->add_feature( self::addon_feature( array( 'store' => array( 'topics' => 'list' ) ) ) ), implode( ' ', $this->new_problems() ) );
		$this->switch_feature( 'notes', true );
		$this->assertStringContainsString( 'You have 0 notes of your own, saved by your AI apps.', $this->menu_page( $this->author, 'memory' ), 'a measured zero is a zero' );
		$now = gmdate( 'Y-m-d H:i:s' );
		foreach ( array( 'one', 'two' ) as $body ) {
			$this->assertTrue( Stores::for( 'notes' )->put( new AIWithMe\Store\Record( wp_generate_uuid4(), $this->author, array( 'topics' => array() ), $body, $now, $now ) ) );
		}
		$this->assertStringContainsString( '<p>You have 2 notes of your own, saved by your AI apps.' . $learn, $this->menu_page( $this->author, 'memory' ) );
		$this->grant( $this->other );
		$this->assertTrue( Stores::for( 'notes' )->put( new AIWithMe\Store\Record( wp_generate_uuid4(), $this->other, array( 'topics' => array() ), 'theirs', $now, $now ) ) );
		$this->assertStringContainsString( 'You have 1 note of your own', $this->menu_page( $this->other, 'memory' ), 'only their own' );
		$this->assertStringContainsString( 'You have 2 notes of your own', $this->menu_page( $this->author, 'memory' ), 'not the other person\'s' );
		// #302: one Memory tab. Without the add-on, nothing hooks in after Your notes.
		$this->assertStringNotContainsString( 'Site memory', $this->menu_page( $this->author, 'memory' ) );
		$addons = new ReflectionProperty( Menu::class, 'addons' );
		$saved  = $addons->getValue();
		try {
			// With the add-on, its team parts come on this same page, after Your notes, given the viewer.
			$seen = array();
			$team = static function ( int $viewer ) use ( &$seen ): void {
				$seen[] = $viewer;
				echo '<section id="team-parts"></section>';
			};
			add_action( Menu::MEMORY_HOOK, $team );
			$page = $this->menu_page( $this->author, 'memory' );
			$this->assertSame( array( $this->author ), $seen, 'fired once, with the viewer' );
			$this->assertMatchesRegularExpression( '#<h2 id="aiwm-notes-h">Your notes \(2\)</h2>.*</section><section id="team-parts"></section>#s', $page, 'after Your notes, not inside it' );
			foreach ( array( 'apps', 'more' ) as $other ) {
				$this->assertStringNotContainsString( 'team-parts', $this->menu_page( $this->author, $other ), $other );
			}
			$this->assertSame( array( $this->author ), $seen, 'only the Memory tab fires it' );
			remove_action( Menu::MEMORY_HOOK, $team );
		} finally {
			$addons->setValue( null, $saved );
		}
		update_option( Stores::OPTION, array( Features::switch_key( 'notes' ) => 'gone-addon/store' ) );
		$page = $this->menu_page( $this->author, 'memory' );
		delete_option( Stores::OPTION );
		$this->assertStringContainsString( $unknown, $page );
		$this->assertDoesNotMatchRegularExpression( '#You have \d+ notes?#', $page );
		$this->assertStringContainsString( '<h2 id="aiwm-notes-h">Your notes</h2>', $page, 'the notes list, whatever store, on the same tab (#176)' );
	}

	/** #356: a person edits and forgets their own note under Your notes, through its own store; nobody else's, and never without the nonce. */
	public function test_a_person_edits_and_forgets_their_own_note_and_no_one_elses(): void {
		$this->grant( $this->author );
		$this->assertTrue( $this->add_feature( self::addon_feature( array( 'store' => array( 'topics' => 'list', 'source' => 'string' ) ) ) ), implode( ' ', $this->new_problems() ) );
		$this->switch_feature( 'notes', true );
		$store  = Stores::for( 'notes' );
		$mine   = wp_generate_uuid4();
		$theirs = wp_generate_uuid4();
		$this->assertTrue( $store->put( new AIWithMe\Store\Record( $mine, $this->author, array( 'topics' => array( 'garden' ), 'source' => 'Claude Code' ), 'first <b>text</b>', '2026-01-02 10:00:00', '2026-01-02 10:00:00' ) ) );
		$this->assertTrue( $store->put( new AIWithMe\Store\Record( $theirs, $this->other, array( 'topics' => array() ), 'their note', '2026-01-02 10:00:00', '2026-01-02 10:00:00' ) ) );
		$email = wp_generate_uuid4();
		$this->assertTrue( $store->put( new AIWithMe\Store\Record( $email, $this->author, array( 'topics' => array(), 'source' => 'Email' ), 'a forwarded email', '2026-01-02 10:00:00', '2026-01-02 10:00:00' ) ) );
		$page = $this->menu_page( $this->author, 'memory' );
		$this->assertStringContainsString( '<input type="hidden" name="note" value="' . $mine . '">', $page, 'Edit and Forget on the person\'s own row' );
		$this->assertStringContainsString( '<summary>Read it all</summary><p class="aiwm-note-text">first &lt;b&gt;text&lt;/b&gt;</p></details><div class="aiwm-acts"><details class="aiwm-ask"><summary class="button">Edit</summary>', $page, 'Read it all only reads; Edit is its own button (the designer)' );
		$this->assertStringContainsString( '>first &lt;b&gt;text&lt;/b&gt;</textarea>', $page, 'the text to edit, escaped' );
		$this->assertStringContainsString( '<summary class="button">Forget</summary><span class="aiwm-ask-text">Every app stops seeing this note. It cannot be undone.</span>', $page, 'Forget, a button beside Edit, asks first' );
		$this->assertStringContainsString( '<td data-label="Saved by">Claude Code, no longer connected</td>', $page, 'the app that wrote it, until the person edits it' );
		$css = (string) file_get_contents( dirname( AIWM_FILE ) . '/assets/admin.css' );
		$this->assertStringContainsString( '.aiwm .aiwm-table details.aiwm-ask[open]:has(textarea) { max-width: none; }', $css, 'Edit takes the cell\'s width, not a confirm\'s 15rem (the designer)' );
		$this->assertStringContainsString( '.aiwm .aiwm-acts details.aiwm-ask[open]:has(textarea) { flex: 1 0 100%; }', $css, 'the whole cell in its flex row too, at 1280 as at 390' );
		$this->assertStringNotContainsString( $theirs, $page );

		$refused = function ( int $user, array $post, ?string $nonce ) use ( $store, $theirs ): void {
			try {
				$this->post_as( $user, 'handle_note', $post, $nonce );
				$this->fail( 'Expected a refusal.' );
			} catch ( WPDieException $e ) {
				$this->assertSame( 'their note', $store->get( $theirs )->body, 'their note unchanged' );
			}
		};
		$refused( $this->author, array( 'note' => $theirs, 'text' => 'not mine' ), 'aiwm_note_' . $theirs );
		$refused( $this->author, array( 'note' => $theirs ), 'aiwm_note_' . $theirs );
		$refused( $this->admin, array( 'note' => $theirs, 'text' => 'an administrator\'s edit' ), 'aiwm_note_' . $theirs );
		$refused( $this->author, array( 'note' => $mine, 'text' => 'no nonce' ), null );
		$refused( $this->author, array( 'note' => $mine, 'text' => '   ' ), 'aiwm_note_' . $mine );
		$this->assertSame( 'first <b>text</b>', $store->get( $mine )->body, 'refusals change nothing' );

		$back = $this->post_as( $this->author, 'handle_note', array( 'note' => $mine, 'text' => "  edited\ntext  " ), 'aiwm_note_' . $mine );
		$this->assertStringContainsString( 'aiwm_done=note_saved', $back );
		$this->assertStringEndsWith( '#aiwm-notes-list', $back );
		$r = $store->get( $mine );
		$this->assertSame( "edited\ntext", $r->body, 'the new text, trimmed' );
		$this->assertSame( array( 'topics' => array( 'garden' ) ), $r->fields, 'topics kept; no app is named as the source of words it did not write (the designer)' );
		$this->assertSame( '2026-01-02 10:00:00', $r->created );
		$this->post_as( $this->author, 'handle_note', array( 'note' => $email, 'text' => 'a forwarded email, tidied' ), 'aiwm_note_' . $email );
		$this->assertSame( array( 'topics' => array(), 'source' => 'Email' ), $store->get( $email )->fields, 'an edited email is still someone else\'s words: its source stays (as on the hosted service)' );
		foreach ( array( 'Form', 'Imported from ChatGPT' ) as $src ) {
			$this->assertTrue( $store->put( new AIWithMe\Store\Record( wp_generate_uuid4(), $this->author, array( 'source' => $src ), 'from ' . $src, '2026-01-03 10:00:00', '2026-01-03 10:00:00' ) ) );
		}
		$page = $this->menu_page( $this->author, 'memory' );
		foreach ( array( 'A forwarded email', 'A form entry', 'Imported from ChatGPT' ) as $by ) {
			$this->assertStringContainsString( '<td data-label="Saved by">' . $by . '</td>', $page, 'an email, form entry or import was never a connection, so it is not "no longer connected" (#431)' );
		}
		$this->assertContains( "edited\ntext", array_column( $store->query( array( 'owner' => $this->author ), 10 ), 'body' ), 'what the next recall reads' );
		$page = $this->menu_page( $this->author, 'memory' );
		$this->assertStringContainsString( '<td data-label="Saved by">You, in WordPress</td>', $page, 'the person who wrote these words' );
		$this->assertStringNotContainsString( 'Claude Code', $page );

		$this->assertStringContainsString( 'aiwm_done=note_forgotten', $this->post_as( $this->author, 'handle_note', array( 'note' => $mine ), 'aiwm_note_' . $mine ) );
		$this->assertNull( $store->get( $mine ), 'forgotten' );
		$this->assertNotNull( $store->get( $theirs ) );
	}

	/** Your notes lists the viewer's own notes, newest first, with text, topics and date; or says there are none, or why not. */
	public function test_your_notes_lists_the_viewers_own_newest_first(): void {
		$this->grant( $this->author );
		$this->assertStringContainsString( '<h2 id="aiwm-notes-h">Your notes</h2><p>No notes yet.</p>', $this->menu_page( $this->author, 'memory' ), 'no feature keeps notes: none yet, not an error (#192)' );
		$this->assertStringNotContainsString( 'cannot be listed here', $this->menu_page( $this->author, 'memory' ) );
		$this->assertTrue( $this->add_feature( self::addon_feature( array( 'store' => array( 'topics' => 'list', 'source' => 'string' ) ) ) ), implode( ' ', $this->new_problems() ) );
		$this->switch_feature( 'notes', true );
		$empty = 'No notes yet. When an AI app saves a note, it shows here.';
		$this->assertStringContainsString( $empty, $this->menu_page( $this->author, 'memory' ), 'a measured empty list' );
		$this->assertStringNotContainsString( 'aiwm-notes-list', $this->menu_page( $this->author, 'memory' ) );

		$put = function ( int $owner, string $body, array $topics, string $updated ): void {
			$this->assertTrue( Stores::for( 'notes' )->put( new AIWithMe\Store\Record( wp_generate_uuid4(), $owner, array( 'topics' => $topics ), $body, $updated, $updated ) ) );
		};
		$put( $this->author, 'older <b>note</b>', array( 'garden' ), '2026-01-02 10:00:00' );
		$put( $this->author, 'newest note', array( 'cats', 'dogs' ), '2026-03-04 10:00:00' );
		$put( $this->author, 'no topics', array(), '2026-02-03 10:00:00' );
		$put( $this->other, 'the other user note', array(), '2026-04-05 10:00:00' );
		$page = $this->menu_page( $this->author, 'memory' );
		$this->assertStringNotContainsString( $empty, $page );
		$date = static fn( string $gmt ) => wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) strtotime( $gmt . ' UTC' ) ) . ' UTC'; // With its time and zone (#237).
		// A table (#325): newest first, one row each, the whole note escaped where the row opens.
		$this->assertStringContainsString( '<table class="widefat striped aiwm-table">', $page );
		$this->assertLessThan( strpos( $page, '>no topics</p>' ), strpos( $page, '>newest note</p>' ), 'newest first' );
		$this->assertLessThan( strpos( $page, '>older &lt;b&gt;note&lt;/b&gt;</p>' ), strpos( $page, '>no topics</p>' ) );
		$this->assertStringContainsString( '<p class="aiwm-note-text">older &lt;b&gt;note&lt;/b&gt;</p>', $page, 'escaped' );
		$this->assertStringContainsString( '<p class="aiwm-note-line">older &lt;b&gt;note&lt;/b&gt;</p>', $page, 'the first line, escaped too' );
		$this->assertStringContainsString( '<td data-label="Topics">cats, dogs</td>', $page );
		$this->assertStringContainsString( '<td data-label="Saved"><span class="aiwm-muted">' . $date( '2026-03-04 10:00:00' ) . '</span></td>', $page );
		$this->assertStringNotContainsString( 'the other user note', $page, 'only the viewer\'s own' );
		$this->assertStringNotContainsString( 'Show all', $page );
		// Which app saved a note, and whether that connection has ended: the viewer's live app keeps its name
		// alone; one with no live connection from this person says so, as Your AI apps would show.
		$this->assertTrue( Stores::for( 'notes' )->put( new AIWithMe\Store\Record( wp_generate_uuid4(), $this->author, array( 'source' => 'Example App' ), 'from a live app', '2026-05-01 10:00:00', '2026-05-01 10:00:00' ) ) );
		$this->assertTrue( Stores::for( 'notes' )->put( new AIWithMe\Store\Record( wp_generate_uuid4(), $this->author, array( 'source' => 'Muse' ), 'from an ended one', '2026-05-02 10:00:00', '2026-05-02 10:00:00' ) ) );
		$page = $this->menu_page( $this->author, 'memory' );
		$this->assertStringContainsString( '<td data-label="Saved by">Example App</td>', $page );
		$this->assertStringContainsString( '<td data-label="Saved by">Muse, no longer connected</td>', $page );
		$this->assertStringContainsString( '<section id="aiwm-notes"', $page );
		// The row opens on the first line only, cut past 90 characters to 89 and an ellipsis; 90 stays whole.
		$put( $this->author, str_repeat( 'a', 95 ) . "\nsecond line", array(), '2026-05-03 10:00:00' );
		$put( $this->author, str_repeat( 'b', 90 ), array(), '2026-05-04 10:00:00' );
		$page = $this->menu_page( $this->author, 'memory' );
		$this->assertStringContainsString( '<p class="aiwm-note-line">' . str_repeat( 'a', 89 ) . '…</p>', $page, 'cut to 89 and an ellipsis' );
		$this->assertStringContainsString( '<p class="aiwm-note-line">' . str_repeat( 'b', 90 ) . '</p>', $page, 'exactly 90 is not cut' );
		$this->assertStringContainsString( '<p class="aiwm-note-text">' . str_repeat( 'a', 95 ) . "\nsecond line</p>", $page, 'Read it all has the whole note' );

		// Past 20 rows: the newest 20, and Show all with the count; asked for, all of them, no script needed.
		for ( $i = 0; $i < 46; ++$i ) {
			$put( $this->author, "bulk {$i}", array(), '2025-06-01 10:00:00' );
		}
		$page = $this->menu_page( $this->author, 'memory' );
		$this->assertSame( 20, substr_count( $page, '<p class="aiwm-note-text">' ) );
		$this->assertStringContainsString( '<h2 id="aiwm-notes-h">Your notes (53)</h2>', $page, 'the count in the heading' );
		$this->assertStringContainsString( '>Show all 53</a>', $page );
		$this->assertStringContainsString( 'all=notes', $page );
		$_GET['all'] = 'notes';
		$page        = $this->menu_page( $this->author, 'memory' );
		unset( $_GET['all'] );
		$this->assertSame( 53, substr_count( $page, '<p class="aiwm-note-text">' ) );
		$this->assertStringNotContainsString( 'Show all', $page );

		// A store this page does not read: no list, and no empty state claiming there are none.
		update_option( Stores::OPTION, array( Features::switch_key( 'notes' ) => 'gone-addon/store' ) );
		$page = $this->menu_page( $this->author, 'memory' );
		delete_option( Stores::OPTION );
		$this->assertStringContainsString( 'Your notes cannot be listed here.', $page );
		$this->assertStringNotContainsString( $empty, $page );
		$this->assertStringNotContainsString( 'aiwm-notes-list', $page );
	}

	/**
	 * #317: Other lists each connection whose name no listed app has, by its own name, and every agent's own sign-in, tagged,
	 * whatever name it claims, so someone else's sign-in never shows as the person's own app (#221, as the service's).
	 */
	public function test_other_holds_unlisted_names_and_agent_sign_ins_never_a_listed_app(): void {
		$this->grant( $this->author, 'Muse' );
		$this->grant( $this->author, 'Zapier' );
		add_filter( 'aiwm_grant_outside', '__return_true' ); // As the Agent sign-in add-on marks its own users' grants.
		$this->grant( $this->author, 'Agent browser' );
		$this->grant( $this->author, 'Claude' ); // An agent's sign-in that claims a listed app's name.
		remove_filter( 'aiwm_grant_outside', '__return_true' );
		$page  = $this->menu_page( $this->author );
		$other = self::block( $page, 'other' );
		$tag   = ' <span class="aiwm-tag">Agent sign-in</span>';
		$this->assertSame( 3, substr_count( $other, '<li><p><strong>' ) );
		$this->assertStringContainsString( '<li><p><strong>Claude</strong>' . $tag . '</p>', $other, 'its own name, tagged, under Other' );
		$this->assertStringContainsString( '<li><p><strong>Agent browser</strong>' . $tag . '</p>', $other );
		$this->assertStringContainsString( '<li><p><strong>Zapier</strong></p>', $other, 'an unlisted name, by its own name, no tag' );
		$this->assertSame( 2, substr_count( $page, $tag ), 'the tag only on agents\' sign-ins' );
		$this->assertStringContainsString( 'data-aiwm-label="Claude">Claude</a>', $page, 'Claude\'s pill is not connected' );
		$this->assertSame( '', self::block( $page, 'claude' ), 'and has no block' );
		$this->assertStringContainsString( 'data-aiwm-label="Other" data-connected>Other<span class="screen-reader-text"> (connected)</span></a>', $page );
		$this->assertStringNotContainsString( '<ul', self::block( $page, 'muse' ), 'Muse, one connection: no list' );
		$this->assertStringContainsString( 'Not used yet · connected ', $other, 'Other\'s are not dated by heading, so each line says its day' );
		$acts = '<p class="aiwm-muted">Acts as you (' . esc_html( get_userdata( $this->author )->user_login ) . ', Author)</p>';
		$this->assertStringStartsWith( $acts, $other, 'all three act as the author: said once, above Other\'s list too' );
		$this->assertSame( 1, substr_count( $other, $acts ) );
	}

	/**
	 * #317: in a list, where publishing stands is said once, above it, when every item would say the same words; each item
	 * keeps its own button, which acts on its own connection. Items that differ each keep their own line.
	 */
	public function test_a_list_says_where_publishing_stands_once_when_every_item_shares_it(): void {
		$this->switch_feature( 'publish', true );
		$a = $this->grant( $this->author, 'Claude' );
		$b = $this->grant( $this->author, 'Claude' );
		$block = self::block( $this->menu_page( $this->author ), 'claude' );
		$this->assertMatchesRegularExpression( '#^<p class="aiwm-muted">Acts as you \([^)]*\)</p><p class="description aiwm-publishing">Publishing is off\.</p><ul class="aiwm-conn-list">#', $block, 'said once, above the list' );
		$this->assertSame( 1, substr_count( $block, 'Publishing is off.' ) );
		$this->assertSame( 2, substr_count( $block, '<span class="description aiwm-publishing"> <details class="aiwm-ask"><summary class="aiwm-text-button">Let it publish</summary>' ), 'each keeps its own button, without the words' );
		foreach ( array( $a, $b ) as $g ) {
			$this->assertMatchesRegularExpression( '#value="aiwm_open_publishing"><input type="hidden" name="grant_id" value="' . $g . '">#', $block );
		}
		// The other direction: one can publish, so the two differ and each says its own.
		$this->assertTrue( Connections::open_publishing( $a, $this->author ) );
		$block = self::block( $this->menu_page( $this->author ), 'claude' );
		$this->assertStringNotContainsString( '<p class="description aiwm-publishing">', $block );
		$this->assertSame( 1, substr_count( $block, '<span class="description aiwm-publishing">Can publish. ' ) );
		$this->assertSame( 1, substr_count( $block, '<span class="description aiwm-publishing">Publishing is off. ' ) );
		// Both may only leave drafts: the words once, and no item keeps an empty line.
		Connections::set_role( $a, $this->author, 'drafts' );
		Connections::set_role( $b, $this->author, 'drafts' );
		$block = self::block( $this->menu_page( $this->author ), 'claude' );
		$this->assertStringContainsString( '<p class="description aiwm-publishing">Publishing is off.</p><ul', $block );
		$this->assertStringNotContainsString( '<span class="description aiwm-publishing">', $block );
	}

	/** SQLite has no screen, so More says a SQLite site is supported; on MySQL or MariaDB it says nothing (#221). */
	public function test_more_names_sqlite_only_on_a_sqlite_site(): void {
		$this->assertFalse( defined( 'DB_ENGINE' ) && 'sqlite' === DB_ENGINE, 'the test site runs on MySQL' );
		$this->assertStringNotContainsString( 'SQLite', $this->menu_page( $this->admin, 'more' ) );
	}

	/** Every connection says whose account the app acts as; the newest of a name has Disconnect all, an older one does not. */
	public function test_each_connection_says_who_it_acts_as(): void {
		$old   = $this->grant( $this->author, 'Muse' );
		$new   = $this->grant( $this->author, 'Muse' );
		$name  = get_userdata( $this->author )->display_name;
		$page  = $this->menu_page( $this->author );
		$login = get_userdata( $this->author )->user_login;
		$this->assertSame( 1, substr_count( $page, '<p class="aiwm-muted">Acts as you (' . esc_html( $login ) . ', Author)</p>' ), 'both your own, with your login and role (#228), said once for the two' );
		$this->assertSame( 1, substr_count( $page, '<summary>Disconnect all Muse</summary>' ), 'the newest of the name has Disconnect all' );
		$this->assertMatchesRegularExpression( '#<summary>Disconnect all Muse</summary>.*?<input type="hidden" name="grant_id" value="' . $new . '">#s', $page );
		// Someone else's with every tool says whose it is and who can reconnect it, and nothing about missing tools.
		$client = Clients::register(
			array(
				'client_name'   => 'Claude',
				'redirect_uris' => array( 'https://claude.ai/api/mcp/auth_callback' ),
			)
		)['client_id'];
		Tokens::create_grant( $client, $this->other, Features::approvals( Features::listed() ), \AIWithMe\OAuth\Ceiling::highest( $this->other ) );
		wp_update_user(
			array(
				'ID'           => $this->other,
				'display_name' => 'Olive Other',
			)
		);
		$this->assertStringContainsString( '<span class="aiwm-muted">Connected by Olive Other. Only Olive Other can reconnect it.</span>', $this->menu_page( $this->admin ) );
		// An administrator sees another person's row as acting as that person.
		$this->assertStringContainsString( 'Acts as ' . esc_html( $name ) . ' (' . esc_html( $login ) . ', Author)', $this->menu_page( $this->admin ), 'another person\'s: their name, login and role' );
		$this->assertNotSame( $old, $new );
	}

	/** The Your AI apps box says to check the Allow screen is signed in as the viewer. */
	public function test_the_apps_box_says_who_it_connects_as(): void {
		$this->grant( $this->author, 'Muse' );
		$this->grant( $this->admin, 'Muse' );
		$line   = '<details class="aiwm-learn aiwm-connecting-as"><summary>What this address is</summary><p>This is your site&#039;s MCP address, the standard way AI apps reach a site. When the Allow screen (this site&#039;s own approval page) opens, check it says Signed in as <strong>%s</strong>.</p></details>';
		$author = get_userdata( $this->author )->display_name;
		$admin  = get_userdata( $this->admin )->display_name;
		$this->assertNotSame( $author, $admin );
		$this->assertStringContainsString( sprintf( $line, esc_html( $author ) ), $this->menu_page( $this->author ) );
		// The other direction: an administrator, whose page lists the author's row too, is told to check for themself.
		$page = $this->menu_page( $this->admin );
		$this->assertStringContainsString( sprintf( $line, esc_html( $admin ) ), $page );
		$this->assertStringNotContainsString( sprintf( $line, esc_html( $author ) ), $page );
	}

	/**
	 * Seth's fallback (Muse message 62): a phone app that asks for a Client ID gets one from the Your AI apps box. One public
	 * client per app, pre-registered by the site with the app's real callback, made once and reused, never pruned, and
	 * dropped when Disconnect all leaves nobody using it, so the next one is new.
	 */
	public function test_the_apps_box_gives_a_phone_its_client_id(): void {
		$this->grant( $this->author, 'Claude' );
		// Fable on #251: only the signed-in Your AI apps box makes the row. A signed-out GET of the public steps page (a crawler,
		// a link preview) writes nothing and shows no Client ID line while none exists.
		global $wpdb;
		$rows = fn(): int => (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $wpdb->prefix . 'aiwm_clients' ) );
		$before = $rows();
		wp_set_current_user( 0 );
		$reply = Steps::route( array( 'REQUEST_URI' => '/?aiwm_steps=1&app=muse' ), array( 'aiwm_steps' => '1', 'app' => 'muse' ) );
		$this->assertSame( 200, $reply->status );
		$this->assertStringNotContainsString( 'aiwm-client-id', $reply->body );
		$this->assertSame( $before, $rows(), 'a signed-out GET leaves the clients table unchanged' );
		$line  = '~<p class="aiwm-client-id" data-app="muse"( hidden)?>If Muse on your phone asks for a Client ID, use this: <code>([0-9a-f-]{36})</code> <button type="button" class="aiwm-link" data-aiwm-copy="\\2" data-aiwm-copied="Copied" aria-label="Copy Client ID">Copy</button></p>~';
		$id_on = function ( int $user ) use ( $line ): string {
			$page = $this->menu_page( $user );
			$this->assertSame( 1, substr_count( $page, 'class="aiwm-client-id"' ), 'Muse only' );
			$this->assertSame( 1, preg_match( $line, $page, $m ), (string) strstr( (string) strstr( $page, '<p class="aiwm-client-id"' ), '</p>', true ) );
			$this->assertGreaterThan( strpos( $page, 'class="aiwm-address"' ), strpos( $page, 'class="aiwm-client-id"' ), 'below the address' );
			return $m[2];
		};
		$id = $id_on( $this->author );
		$c  = Clients::find( $id );
		$this->assertSame( array( 'Muse', array( 'https://agent.meta.ai/api/hatch/oauth/callback' ), 'none', 'site' ), array( $c['client_name'], $c['redirect_uris'], $c['auth_method'], $c['source'] ) );
		$this->assertSame( $id, $id_on( $this->admin ), 'made once, reused' );
		// The phone steps page the QR code opens shows the same ID, for Muse only, where a phone can copy it.
		$this->assertSame( 1, preg_match( $line, Steps::page( 'muse' ), $m ) );
		$this->assertSame( array( '', $id ), array( $m[1], $m[2] ), 'shown on Muse\'s page' );
		$this->assertSame( 1, preg_match( $line, Steps::page( 'claude' ), $m ) );
		$this->assertSame( ' hidden', $m[1], 'present but hidden on another app\'s page' );
		Clients::prune( 0 );
		$this->assertNotNull( Clients::find( $id ), 'never pruned' );
		// Two people connect Muse with it. Disconnect all for one keeps it while the other still uses it.
		$mine   = Tokens::create_grant( $id, $this->author, self::approve( array( 'ai-with-me/site-info' ) ), \AIWithMe\OAuth\Ceiling::highest( $this->author ) );
		$theirs = Tokens::create_grant( $id, $this->admin, self::approve( array( 'ai-with-me/site-info' ) ), \AIWithMe\OAuth\Ceiling::highest( $this->admin ) );
		$this->post_as( $this->author, 'handle_disconnect_all', array( 'grant_id' => (string) $mine ), 'aiwm_disconnect_all_' . $mine );
		$this->assertFalse( self::live( $mine ) );
		$this->assertNotNull( Clients::find( $id ), 'still used by another person' );
		$this->post_as( $this->admin, 'handle_disconnect_all', array( 'grant_id' => (string) $theirs ), 'aiwm_disconnect_all_' . $theirs );
		$this->assertNull( Clients::find( $id ), 'dropped once nobody uses it' );
		$this->assertNotSame( $id, $id_on( $this->author ), 'the next one is new' );
	}

	/** Your AI apps' What May do and Acts as mean defines them, and says why publishing can be off whatever it may do, once, while publishing is on. */
	public function test_the_apps_intro_defines_may_do_and_why_publishing_is_off(): void {
		$this->grant( $this->author, 'Muse' );
		$this->grant( $this->author, 'Claude' );
		$may     = 'May do: the most this app can do on your site. Pick, then press Save. Acts as: an app works as the person who connected it, so it can do only what they can.';
		$more    = 'Each connection keeps what it was given when it connected, so two rows for one app can differ. A greyed role under May do is above what the app&#039;s person can do. Acts as: whose account the app uses. Only that person can widen what it does, not an administrator. To have an app act as you, connect it again while signed in as yourself.';
		$publish = 'Publishing is its own switch, separate from May do: only the person an app acts as can turn it on, since it publishes under their name, with Let it publish on its row under Your AI apps, and Stop publishing to turn it off. No Let it publish? The app acts as someone else, and only they see it. Publishing is off means its May do doesn&#039;t include publishing, or its switch is off.';
		$this->switch_feature( 'publish', true );
		$page = $this->menu_page( $this->author );
		$this->assertStringContainsString( '<section id="aiwm-apps" class="aiwm-card aiwm-connect" aria-labelledby="aiwm-apps-h" data-aiwm-picker><div class="aiwm-title"><h2 id="aiwm-apps-h">Your AI apps</h2><p>Copy this, or pick your app for its steps. It connects as whoever signs in on the Allow screen.</p><details class="aiwm-learn"><summary>What May do and Acts as mean</summary><p>' . $may . ' ' . $more . ' ' . $publish . '</p></details></div>', $page, 'one line, the rest behind Learn more (#175 designer)' );
		$this->assertSame( 1, substr_count( $page, $may ), 'once, not per connection' );
		$this->assertSame( 1, substr_count( $this->menu_page( $this->admin ), 'Publishing is its own switch, separate from May do: only the person an app acts as can turn it on, since it publishes under their name, with Let it publish on its row under Your AI apps, and Stop publishing to turn it off.' ), 'the intro, on Your AI apps' );
		$this->assertSame( 1, substr_count( $this->menu_page( $this->admin, 'features' ), 'Publishing is its own switch, separate from May do: only the person an app acts as can turn it on, since it publishes under their name, with Let it publish on its row under Your AI apps, and Stop publishing to turn it off.' ), 'one story: Features says it in the same words, on its own tab' );
		$this->switch_feature( 'publish', false );
		$page = $this->menu_page( $this->author );
		$this->assertStringContainsString( '<details class="aiwm-learn"><summary>What May do and Acts as mean</summary><p>' . $may . ' ' . $more . '</p></details>', $page );
		// Each disclosure names what opens; a bare "Learn more" reads as a link to somewhere else (#221, Muse's seventh read).
		foreach ( array( '', 'memory', 'features' ) as $tab ) {
			$this->assertStringNotContainsString( '<summary>Learn more</summary>', $this->menu_page( $this->admin, $tab ), $tab );
		}
		$this->assertStringContainsString( '<summary>Where your notes are kept</summary>', $this->menu_page( $this->admin, 'memory' ) );
		$this->assertStringContainsString( '<summary>What switching a feature off does</summary>', $this->menu_page( $this->admin, 'features' ) );
		$this->assertStringNotContainsString( $publish, $page, 'publishing off site-wide: no Let it publish to press' );
	}

	/** Our add-ons say Installed, linked to their page, or Not installed. */
	public function test_addons_say_installed_or_not(): void {
		$this->grant( $this->admin );
		$page = $this->menu_page( $this->admin, 'more' );
		foreach ( array( 'Memory', 'Note storage', 'Agent sign-in' ) as $name ) {
			$this->assertStringContainsString( '<li>' . $name . ' <span class="aiwm-muted">Not installed</span></li>', $page );
		}
		update_option( 'active_plugins', array( 'ai-with-me-memory/ai-with-me-memory.php', 'ai-with-me-store-posts/ai-with-me-store-posts.php' ) );
		( new ReflectionProperty( Menu::class, 'addons' ) )->setValue( null, array( Menu::STORE_POSTS => array( 'Note storage', 'manage_options', Menu::SLUG ) ) );
		$page = $this->menu_page( $this->admin, 'more' );
		$this->assertStringContainsString( '<li><a href="' . esc_url( Menu::url( 'memory' ) ) . '">Memory</a> <span class="aiwm-muted">Installed</span></li>', $page );
		$this->assertStringContainsString( '<li><a href="' . esc_url( admin_url( 'admin.php?page=' . Menu::STORE_POSTS ) ) . '">Note storage</a> <span class="aiwm-muted">Installed</span></li>', $page );
		$this->assertStringContainsString( '<li>Agent sign-in <span class="aiwm-muted">Not installed</span></li>', $page, 'the control: one still not installed' );
		$this->assertStringContainsString( '<li>Note storage <span class="aiwm-muted">Installed</span></li>', $this->menu_page( $this->author, 'more' ), 'installed, but not a page an author may open' );
	}

	/** The Publishing switch links to the rows where what each app may do is set, instead of naming this page. */
	public function test_the_publishing_switch_links_to_the_rows(): void {
		$this->grant( $this->admin );
		$page = $this->menu_page( $this->admin, 'features' );
		$this->assertMatchesRegularExpression( '#name="aiwm_features\[publish\]"[^<]*>[^<]*</label> +<a href="' . preg_quote( esc_url( Menu::url( 'apps' ) ), '#' ) . '">See whether each app can publish</a></td>#', $page );
		$this->assertSame( 1, substr_count( $page, 'See whether each app can publish' ), 'on the Publishing row only' );
		$this->assertStringNotContainsString( 'under AI With Me', $page );
	}

	/** #317: with no connection yet, the same box, its first pill chosen, no pill connected, no block and no poll. */
	public function test_no_connection_shows_the_same_box_with_its_first_pill(): void {
		$page = $this->menu_page( $this->author );
		$this->assertStringContainsString( 'aria-current="page">Your AI apps</a>', $page );
		$this->assertStringContainsString( '<section id="aiwm-apps" class="aiwm-card aiwm-connect"', $page );
		$this->assertSame( count( Steps::apps() ), substr_count( $page, 'role="tab"' ), 'every app, in the steps page\'s order (#311)' );
		$this->assertMatchesRegularExpression( '#<div role="tablist"[^>]*><a role="tab" class="aiwm-pill" href="[^"]+" aria-selected="true" data-aiwm-pick="chatgpt"#', $page );
		$this->assertSame( 1, substr_count( $page, 'aria-selected="true"' ) );
		$this->assertStringNotContainsString( '(connected)', $page );
		$this->assertStringNotContainsString( '<div class="aiwm-conn"', $page );
		$this->assertStringContainsString( esc_html( "Sign in to this site and you'll see an Allow screen." ), $page );
		foreach ( array( 'Bring your AI to your site.', 'data-aiwm-poll', 'aiwm_connected', 'No AI app is connected yet.' ) as $gone ) {
			$this->assertStringNotContainsString( $gone, $page, 'no first-run page and no poll' );
		}
		$this->assertFalse( has_action( 'wp_ajax_aiwm_connected' ), 'the poll\'s handler is gone' );
		$this->assertStringNotContainsString( 'aiwm_connected', (string) file_get_contents( dirname( AIWM_FILE ) . '/assets/admin.js' ) );
		$this->grant( $this->other );
		$this->assertStringNotContainsString( '(connected)', $this->menu_page( $this->author ), "someone else's connection is not the author's" );
		$this->assertStringContainsString( '(connected)', $this->menu_page( $this->admin ), 'an administrator sees every connection' );
	}

	/** The phone steps page: each app's steps, the address and Copy, noindex, and nothing about the viewer. */
	/** Each app's first step as its help pages give it today; web-only paths say so, and two apps carry a note. */
	public function test_app_steps_match_the_checked_paths(): void {
		$apps = Steps::apps();
		$this->assertSame( 'In Muse, ask: "Create a custom connector for ' . Server::url() . '"', $apps['muse']['steps'][0] );
		$this->assertSame( 'In Claude on the web or desktop, open Settings, then Connectors, then Add custom connector.', $apps['claude']['steps'][0] );
		$this->assertSame( 'In ChatGPT (on the web), open Settings, then Apps and Connectors, turn on Developer mode, then Create.', $apps['chatgpt']['steps'][0] );
		$this->assertSame( 'On grok.com (on the web), open Connectors, then New Connector, then Custom.', $apps['grok']['steps'][0] );
		$this->assertSame( 'On gemini.google.com, open Apps, then add a custom app with the address below.', $apps['gemini']['steps'][0] );
		$this->assertSame( 'Anthropic&#039;s AI app, on the web, desktop and phone. Once added on the web, it shows in the phone app.', esc_html( $apps['claude']['note'] ) );
		$this->assertSame( "Google's AI app. Needs a personal Google account in the US; work and school accounts can't add it. On Gemini Enterprise, your admin can. Add it on the web; then it works in the phone app.", $apps['gemini']['note'] );
		// Codex, checked on codex-cli 0.170.0: the real address in a code span, then login, which opens the Allow screen.
		$this->assertSame( array( 'In a terminal, run: `codex mcp add ai-with-me --url ' . Server::url() . '`', "Run `codex mcp login ai-with-me`. A browser opens this site: sign in and you'll see an Allow screen.", 'Pick what Codex may do. Done.' ), $apps['codex']['steps'] );
		$this->assertSame( 'In a terminal, run: <code>codex mcp add ai-with-me --url ' . esc_html( Server::url() ) . '</code>', Steps::step( $apps['codex']['steps'][0] ) );
		$this->assertSame( 'a &lt;b&gt; <code>&lt;i&gt;</code>', Steps::step( 'a <b> `<i>`' ), 'escaped before the code span' );
		$this->assertArrayNotHasKey( 'note', $apps['muse'], 'Muse is not Meta\'s: its tab names no maker (#153)' );
		$this->assertSame( "Anthropic's coding tool, in a terminal.", $apps['claude-code']['note'] );
		$this->assertSame( "OpenAI's coding tool, in a terminal.", $apps['codex']['note'] );
		foreach ( $apps as $slug => $app ) {
			$this->assertStringNotContainsString( 'tap Allow', implode( ' ', $app['steps'] ), $slug );
			$this->assertStringNotContainsString( 'click Allow', implode( ' ', $app['steps'] ), $slug );
		}
		$codex = Steps::page( 'codex' );
		$this->assertStringContainsString( '<ol class="aiwm-steps" data-app="codex"><li>In a terminal, run: <code>codex mcp add ai-with-me --url ' . esc_html( Server::url() ) . '</code></li>', $codex );
		$this->assertStringContainsString( '<p class="aiwm-step-note" data-app="codex">OpenAI&#039;s coding tool, in a terminal.</p>', $codex );
		foreach ( $apps as $slug => $app ) {
			$this->assertCount( 3, $app['steps'], $slug );
			$this->assertDoesNotMatchRegularExpression( '/\b(Plus|Pro|Free|Team|Enterprise) plan/i', implode( ' ', $app['steps'] ), 'no plan claims' );
		}
		// When ChatGPT turns a call down itself as "Unknown tool", its note says what to try (#228).
		$this->assertStringContainsString( '<p class="aiwm-step-note" data-app="chatgpt">If ChatGPT says &quot;Unknown tool&quot; when it saves or looks up a note, remove AI With Me from its apps and add it again.</p>', Steps::page( 'chatgpt' ) );
		// The notes show under the steps, on the steps page and Your AI apps, each only with its own app.
		$gemini = Steps::page( 'gemini' );
		$this->assertStringContainsString( '<p class="aiwm-step-note" data-app="gemini">Google&#039;s AI app. Needs a personal Google account in the US; work and school accounts can&#039;t add it. On Gemini Enterprise, your admin can. Add it on the web; then it works in the phone app.</p>', $gemini );
		$this->assertStringContainsString( '<p class="aiwm-step-note" data-app="claude" hidden>', $gemini );
		$this->grant( $this->author );
		$this->assertStringContainsString( '<p class="aiwm-step-note" data-app="gemini" hidden>Google&#039;s AI app. Needs a personal Google account in the US; work and school accounts can&#039;t add it. On Gemini Enterprise, your admin can. Add it on the web; then it works in the phone app.</p>', $this->menu_page( $this->author ) );
	}

	/**
	 * The apps read A to Z by name, Other last, on the pills too, a connected one saying "(connected)". #317: the chosen pill
	 * is the one ?app= names, else the first connected, else the first; its steps, QR code and block are the ones showing.
	 */
	public function test_pills_are_a_to_z_and_the_chosen_one_is_asked_first_connected_or_first(): void {
		$names = array_column( Steps::apps(), 'name' );
		$this->assertSame( array( 'ChatGPT', 'Claude', 'Claude Code', 'Codex', 'Gemini', 'Grok', 'Muse', 'Other' ), $names );
		$named = array_slice( $names, 0, -1 );
		$sorted = $named;
		usort( $sorted, 'strcasecmp' );
		$this->assertSame( $sorted, $named, 'A to Z, ignoring case' );
		$chosen = function ( ?string $app = null ): array {
			if ( null !== $app ) {
				$_GET['app'] = $app;
			}
			$page = $this->menu_page( $this->author );
			unset( $_GET['app'] );
			preg_match_all( '#data-aiwm-pick="([a-z-]+)"#', $page, $pills );
			preg_match_all( '#aria-selected="true" data-aiwm-pick="([a-z-]+)"#', $page, $on );
			preg_match_all( '#<ol class="aiwm-steps" data-app="([a-z-]+)">#', $page, $steps );
			preg_match_all( '#<div class="aiwm-(?:qr|conn)" data-app="([a-z-]+)">#', $page, $shown );
			preg_match_all( '#data-aiwm-label="([^"]+)" data-connected>[^<]+<span class="screen-reader-text"> \(connected\)</span></a>#', $page, $connected );
			return array( $pills[1], $on[1], $steps[1], $shown[1], $connected[1] );
		};
		[ $pills, $on, $steps, $shown, $connected ] = $chosen();
		$this->assertSame( array_keys( Steps::apps() ), $pills, 'the pills in Steps::apps() order' );
		$this->assertSame( array( array( 'chatgpt' ), array( 'chatgpt' ), array( 'chatgpt' ), array() ), array( $on, $steps, $shown, $connected ), 'none connected: the first' );
		$this->grant( $this->author, 'Grok' ); // Older than Muse: the first in pill order, not the newest.
		$this->grant( $this->author, 'Muse' );
		[ , $on, $steps, $shown, $connected ] = $chosen();
		$this->assertSame( array( array( 'grok' ), array( 'grok' ), array( 'grok', 'grok' ), array( 'Grok', 'Muse' ) ), array( $on, $steps, $shown, $connected ), 'the first connected, in pill order; its QR code and block showing' );
		[ , $on, $steps, $shown ] = $chosen( 'muse' );
		$this->assertSame( array( array( 'muse' ), array( 'muse' ), array( 'muse', 'muse' ) ), array( $on, $steps, $shown ), '?app= names it' );
		[ , $on, $steps, $shown ] = $chosen( 'codex' );
		$this->assertSame( array( array( 'codex' ), array( 'codex' ), array( 'codex' ) ), array( $on, $steps, $shown ), 'a pill not connected, asked: its steps, and no block shows' );
		[ , $on ] = $chosen( 'nonsense' );
		$this->assertSame( array( 'grok' ), $on, 'an unknown ?app= is not asked' );
	}

	/** #321: each pill is a real link to its own pill, so the box works with no script; the picked one is aria-selected. */
	public function test_each_pill_is_a_link_to_its_own_pill(): void {
		$this->grant( $this->author, 'Muse' );
		$page = $this->menu_page( $this->author );
		$this->assertSame( count( Steps::apps() ), preg_match_all( '#<a role="tab" class="aiwm-pill" href="([^"]+)" aria-selected="(true|false)" data-aiwm-pick="([a-z-]+)"#', $page, $m ) );
		foreach ( $m[3] as $i => $slug ) {
			$this->assertSame( esc_url( admin_url( 'admin.php?page=ai-with-me&tab=apps&app=' . $slug ) ), $m[1][ $i ], $slug );
			$this->assertSame( 'muse' === $slug ? 'true' : 'false', $m[2][ $i ], 'only the picked pill is selected' );
		}
		$this->assertStringNotContainsString( 'class="aiwm-pill" aria-selected', $page, 'no pill is a bare button' );
		// A mixed-case or hostile ?app= picks its pill by that pill's own slug, and what was sent never reaches the page.
		$_GET['app'] = 'GEM"><INI';
		$page        = $this->menu_page( $this->author );
		unset( $_GET['app'] );
		$this->assertMatchesRegularExpression( '#aria-selected="true" data-aiwm-pick="gemini"#', $page, 'lowercased and cleaned, it is the Gemini pill' );
		$this->assertStringNotContainsString( 'GEM', $page, 'the sent value is never echoed' );
		$css = (string) file_get_contents( dirname( AIWM_FILE ) . '/assets/admin.css' );
		$this->assertStringContainsString( '.aiwm a.aiwm-pill[data-connected]::before { content: ""; width: 8px; height: 8px; margin-right: 8px; border-radius: 50%; background: #1D7F45; }', $css, '#362: a connected pill has a green dot' );
		$js = (string) file_get_contents( dirname( AIWM_FILE ) . '/assets/admin.js' );
		$this->assertStringContainsString( "e.preventDefault(); // A link pill still works without this script.\n\t\t\tpick( t );", $js, 'with the script, a pill switches in place' );
		$this->assertStringContainsString( "if ( 'tab' === b.getAttribute( 'role' ) ) {", $js, 'the script keeps aria-selected on the box\'s links' );
	}

	/**
	 * #321: every action from the box carries the pill it came from, and its redirect comes back to that pill; an app that
	 * is not a listed pill is dropped.
	 */
	public function test_an_action_from_the_box_returns_to_its_pill(): void {
		$this->switch_feature( 'publish', true );
		$this->switch_feature( 'settings', true );
		$open = $this->grant( $this->admin, 'Claude' );
		$this->grant( $this->admin, 'Claude' );
		$this->assertTrue( Connections::open_publishing( $open, $this->admin ) );
		$this->assertTrue( Connections::open_settings( $open, $this->admin ) );
		$block = self::block( $this->menu_page( $this->admin ), 'claude' );
		$actions = array( 'aiwm_role', 'aiwm_open_publishing', 'aiwm_close_publishing', 'aiwm_open_settings', 'aiwm_close_settings', 'aiwm_reconnect', 'aiwm_disconnect', 'aiwm_disconnect_all' );
		foreach ( $actions as $action ) {
			$this->assertMatchesRegularExpression( '#<input type="hidden" name="action" value="' . $action . '"><input type="hidden" name="grant_id" value="\d+"><input type="hidden" name="app" value="claude">#', $block, $action );
		}
		$this->assertSame( substr_count( $block, '<form ' ), substr_count( $block, '<input type="hidden" name="app" value="claude">' ), 'every form in the block' );
		$this->assertStringNotContainsString( 'name="app"', $this->menu_page( $this->admin, 'features' ), 'a form outside the box carries none' );
		// Each handler goes back to the pill it was given, and drops one that is not a pill.
		$app_of = static function ( string $to ): ?string {
			wp_parse_str( (string) wp_parse_url( $to, PHP_URL_QUERY ), $q );
			return $q['app'] ?? null;
		};
		$posts = array(
			'handle_close_publishing' => array( 'aiwm_close_publishing', array() ),
			'handle_open_publishing'  => array( 'aiwm_open_publishing', array() ),
			'handle_close_settings'   => array( 'aiwm_close_settings', array() ),
			'handle_open_settings'    => array( 'aiwm_open_settings', array() ),
			'handle_role'             => array( 'aiwm_role', array( 'role' => 'author' ) ), // Last: it closes the settings gate.
		);
		$post = fn( string $handler, string $action, int $g, mixed $app, array $more = array() ): string => $this->post_as( $this->admin, $handler, array( 'grant_id' => (string) $g ) + array( 'app' => $app ) + $more, $action . '_' . $g );
		// A mixed-case or hostile app comes back as its pill's own slug, never as what was sent; one that is no pill goes.
		foreach ( array( array( 'claude', 'claude' ), array( 'other', 'other' ), array( 'nope', null ), array( '"><x', null ), array( 'Claude', 'claude' ), array( 'clau"><de', 'claude' ) ) as list( $sent, $kept ) ) {
			$this->set_role_back( $open );
			foreach ( $posts as $handler => list( $action, $more ) ) {
				$this->assertSame( $kept, $app_of( $post( $handler, $action, $open, $sent, $more ) ), "{$handler}, app={$sent}" );
			}
		}
		$this->assertNull( $app_of( $post( 'handle_role', 'aiwm_role', $open, array( 'claude' ), array( 'role' => 'administrator' ) ) ), 'not a string' );
		foreach ( array( array( 'handle_reconnect', 'aiwm_reconnect' ), array( 'handle_disconnect', 'aiwm_disconnect' ), array( 'handle_disconnect_all', 'aiwm_disconnect_all' ) ) as list( $handler, $action ) ) {
			$this->assertSame( 'claude', $app_of( $post( $handler, $action, $this->grant( $this->admin, 'Claude' ), 'claude' ) ), $handler );
		}
		$this->assertNull( $app_of( $this->post_as( $this->admin, 'handle_features', array( 'app' => 'claude' ), 'aiwm_features' ) ), 'Settings goes back to its own tab, not a pill' );
	}

	/** Puts a grant back to administrator with its gates open, so each handler in a loop finds what it acts on. */
	private function set_role_back( int $grant ): void {
		$this->assertTrue( Connections::set_role( $grant, $this->admin, 'administrator' ) );
		Connections::open_publishing( $grant, $this->admin );
		Connections::open_settings( $grant, $this->admin );
	}

	public function test_steps_page_renders_each_app_with_nothing_private(): void {
		$this->grant( $this->admin );
		wp_set_current_user( $this->admin );
		$user  = get_userdata( $this->admin );
		$apps  = Steps::apps();
		$page  = static function ( string $app ): ?\AIWithMe\Http\Reply {
			unset( $GLOBALS['wp_styles'], $GLOBALS['wp_scripts'] ); // Each request starts with fresh asset lists, so each page prints its own.
			return Steps::route( array( 'REQUEST_URI' => '/?aiwm_steps=1&app=' . $app ), array( 'aiwm_steps' => '1', 'app' => $app ) );
		};
		$ver   = preg_quote( '?ver=' . \AIWithMe\Plugin::VERSION, '#' );
		$shown = static function ( string $body ): array {
			preg_match_all( '#<ol class="aiwm-steps" data-app="([a-z-]+)">#', $body, $open );
			preg_match_all( '#<a class="aiwm-pill" href="[^"]+" data-aiwm-pick="([a-z-]+)"[^>]*aria-current="page"#', $body, $current );
			return array( $open[1], $current[1] );
		};
		$this->assertSame( array( 'chatgpt', 'claude', 'claude-code', 'codex', 'gemini', 'grok', 'muse', 'other' ), array_keys( $apps ) );
		foreach ( $apps as $slug => $app ) {
			$url = Steps::url( $slug );
			$this->assertSame( home_url( '/?aiwm_steps=1&app=' . $slug ), $url );
			$reply = $page( $slug );
			$this->assertNotNull( $reply );
			$this->assertSame( 200, $reply->status );
			$this->assertSame( 'noindex', $reply->headers['X-Robots-Tag'] );
			$this->assertStringContainsString( '<meta name="robots" content="noindex">', $reply->body );
			// A pill per app, each a real link to its own whitelisted page, and the one in the URL chosen.
			foreach ( $apps as $other => $one ) {
				$this->assertStringContainsString( '<a class="aiwm-pill" href="' . esc_url( Steps::url( $other ) ) . '" data-aiwm-pick="' . $other . '" data-aiwm-label="' . esc_attr( $one['name'] ) . '"', $reply->body );
			}
			$this->assertSame( 1, substr_count( $reply->body, 'aria-current="page"' ) );
			$this->assertSame( array( array( $slug ), array( $slug ) ), $shown( $reply->body ), 'its steps showing, its pill current' );
			foreach ( $app['steps'] as $step ) {
				$this->assertStringContainsString( '<li>' . Steps::step( $step ) . '</li>', $reply->body );
			}
			$this->assertStringContainsString( '<p class="aiwm-address-text" id="aiwm-addr">' . esc_html( Server::url() ) . '</p><button type="button" class="aiwm-primary" data-aiwm-copy="' . esc_attr( Server::url() ) . '" data-aiwm-copied="Copied">Copy</button>', $reply->body, 'the address and Copy, right after the steps' );
			// admin.css and admin.js in the head, printed by WordPress's own printer, versioned, the script deferred (#308).
			$head = strstr( $reply->body, '</head>', true );
			$this->assertMatchesRegularExpression( "#<link rel=['\"]stylesheet['\"] id=['\"]aiwm-admin-css['\"] href=['\"][^'\"]+/assets/admin\\.css{$ver}['\"]#", $head );
			$this->assertSame( 1, preg_match( '#<script\b[^>]*></script>#', $head, $script ) );
			foreach ( array( "#\\ssrc=['\"][^'\"]+/assets/admin\\.js{$ver}['\"]#", "#\\sid=['\"]aiwm-admin-js['\"]#", '#\sdefer\b#', "#\\sdata-wp-strategy=['\"]defer['\"]#" ) as $attribute ) {
				$this->assertMatchesRegularExpression( $attribute, $script[0], 'WordPress orders the attributes itself' );
			}
			$this->assertSame( 1, preg_match_all( '#<link\b#', $reply->body ), 'no stylesheet but WordPress\'s' );
			$this->assertSame( 1, preg_match_all( '#<script\b#', $reply->body ), 'no script but WordPress\'s' );
			foreach ( array( $user->user_login, $user->user_email, $user->display_name, 'nonce', 'token', 'grant' ) as $private ) {
				$this->assertStringNotContainsString( $private, $reply->body, $slug );
			}
		}
		foreach ( array( 'x', '"><script>', '' ) as $bad ) {
			$body = $page( $bad )->body;
			$this->assertSame( array( array( 'other' ), array( 'other' ) ), $shown( $body ), 'an unknown or missing app shows Other' );
			$this->assertStringNotContainsString( '<script>', $body );
		}
		$this->assertNull( Steps::route( array( 'REQUEST_URI' => '/' ), array() ), 'any other request' );
		$this->assertNull( Steps::route( array( 'REQUEST_URI' => '/some-page/?aiwm_steps=1' ), array( 'aiwm_steps' => '1' ) ), 'only at the home page' );
	}

	/** Each tab has its own address; an old notes or addons address lands on Memory or More; Your AI apps is the one first tab (#176, #317). */
	public function test_each_tab_has_its_address_and_your_ai_apps_is_first(): void {
		$this->assertSame( admin_url( 'admin.php?page=ai-with-me&tab=memory' ), Menu::url( 'memory' ) );
		$this->assertSame( admin_url( 'admin.php?page=ai-with-me' ), Menu::url() );
		wp_set_current_user( $this->author );
		$asked = array(
			'connect'  => 'apps',
			'apps'     => 'apps',
			'memory'   => 'memory',
			'more'     => 'more',
			'notes'    => 'memory',
			'addons'   => 'more',
			'features' => 'apps',
			'nonsense' => 'apps',
			''         => 'apps',
		);
		foreach ( array( false, true ) as $has_app ) {
			if ( $has_app ) {
				$this->grant( $this->author );
			}
			foreach ( $asked as $tab => $shown ) {
				$_GET['tab'] = $tab;
				$this->assertSame( $shown, Menu::tab(), "?tab={$tab}" . ( $has_app ? ', with an app' : ', with no app yet' ) );
			}
		}
		wp_set_current_user( $this->admin );
		$_GET['tab'] = 'features';
		$this->assertSame( 'features', Menu::tab(), 'Features is an administrator\'s tab' );
		unset( $_GET['tab'] );

		// #302: one Memory tab, and the tab row holds only core's tabs.
		$page = $this->menu_page( $this->admin );
		$this->assertSame( 1, preg_match_all( '#<a class="aiwm-tab"[^>]*>Memory</a>#', $page ), 'one Memory tab' );
		$this->assertSame( 4, preg_match_all( '#<a class="aiwm-tab"#', $page ), 'Your AI apps, Memory, Settings and More' );
		// The Memory add-on's waiting approvals go on that one tab's label, and only when there are some (#302 designer).
		$count = static fn(): int => 2;
		add_filter( 'aiwm_memory_tab_count', $count );
		$this->assertStringContainsString( '>Memory (2 waiting)</a>', $this->menu_page( $this->admin ) );
		remove_filter( 'aiwm_memory_tab_count', $count );
		$this->assertStringContainsString( '>Memory</a>', $this->menu_page( $this->admin ), 'nothing waiting: the plain label' );
		$_GET['tab'] = 'site-memory';
		$this->assertSame( 'apps', Menu::tab(), 'no site-memory tab address: it opens the default, as any unknown tab does' );
		unset( $_GET['tab'] );
	}

	public function test_assets_enqueue_only_on_the_page(): void {
		foreach ( array( 'index.php', 'edit.php', 'ai-with-me_page_aiwm-notes-page' ) as $hook ) {
			Menu::enqueue( $hook );
			$this->assertFalse( wp_style_is( 'aiwm-admin' ) || wp_script_is( 'aiwm-admin' ), $hook );
		}
		Menu::enqueue( 'toplevel_page_ai-with-me' );
		$this->assertTrue( wp_style_is( 'aiwm-admin' ) && wp_script_is( 'aiwm-admin' ) );
		wp_dequeue_style( 'aiwm-admin' );
		wp_dequeue_script( 'aiwm-admin' );
		$this->assertFileExists( dirname( AIWM_FILE ) . '/assets/admin.css' );
		$this->assertFileExists( dirname( AIWM_FILE ) . '/assets/admin.js' );
	}

	/** More links an add-on page only once it is registered, and keeps the publish record behind Undo. */
	/** A released add-on that still puts its page under Settings: More finds it, it leaves the sidebar, and still loads. */
	public function test_an_addon_page_under_settings_is_found_hidden_and_still_loads(): void {
		global $menu, $submenu, $_registered_pages, $_parent_pages, $pagenow, $plugin_page, $admin_page_hooks;
		$saved = array( $menu, $submenu, $_registered_pages, $_parent_pages, $pagenow, $plugin_page, $admin_page_hooks );
		$cb    = static function () {
			add_options_page( 'AI With Me: Agent sign-in', 'AI With Me: Agent sign-in', 'manage_options', Menu::AGENT_LOGIN, '__return_null' );
			add_options_page( 'Some other plugin', 'Some other plugin', 'manage_options', 'some-other-plugin', '__return_null' );
		};
		try {
			wp_set_current_user( $this->admin );
			$menu = $_registered_pages = $_parent_pages = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride
			$submenu          = array( 'options-general.php' => array() ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride
			$admin_page_hooks = array( 'options-general.php' => 'settings' ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride -- as wp-admin/menu.php sets it.
			add_action( 'admin_menu', $cb );
			do_action( 'admin_menu' );
			$pagenow     = 'options-general.php'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride
			$plugin_page = Menu::AGENT_LOGIN; // phpcs:ignore WordPress.WP.GlobalVariablesOverride
			$this->assertSame( 'settings_page_' . Menu::AGENT_LOGIN, get_plugin_page_hook( Menu::AGENT_LOGIN, 'options-general.php' ), 'its address loads' );
			Menu::hide_addons();
			$settings = array_column( $submenu['options-general.php'], 2 );
			$this->assertNotContains( Menu::AGENT_LOGIN, $settings, 'out of the Settings sidebar' );
			$this->assertContains( 'some-other-plugin', $settings, 'the control: a page More does not name stays where it is' );
			$pagenow = $plugin_page = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride
			$this->grant( $this->admin );
			$page = $this->menu_page( $this->admin, 'more' );
			$url  = esc_url( admin_url( 'options-general.php?page=' . Menu::AGENT_LOGIN ) );
			$this->assertStringContainsString( '<a class="aiwm-more-row" href="' . $url . '">Agent sign-in<span>For an AI that opens your site in its own browser, instead of connecting as an app.</span></a>', $page );
			$this->assertStringContainsString( '<li><a href="' . $url . '">Agent sign-in</a> <span class="aiwm-muted">Installed</span></li>', $page, 'listed under Add-ons as installed, by its registered page' );
			$this->assertStringNotContainsString( 'Browser sign-in', $page, 'one name for the sign-in add-on: the add-on calls itself Agent sign-in' );
			$this->assertStringNotContainsString( 'some-other-plugin', $page );
			$this->assertStringNotContainsString( 'class="aiwm-more-row"', $this->menu_page( $this->author, 'more' ), 'not for someone who cannot open it' );
		} finally {
			remove_action( 'admin_menu', $cb );
			list( $menu, $submenu, $_registered_pages, $_parent_pages, $pagenow, $plugin_page, $admin_page_hooks ) = $saved; // phpcs:ignore WordPress.WP.GlobalVariablesOverride
		}
	}

	public function test_more_links_what_exists(): void {
		global $submenu;
		$saved = $submenu;
		try {
			$submenu = array( // phpcs:ignore WordPress.WP.GlobalVariablesOverride
				Menu::SLUG => array(
					array( 'AI With Me', 'edit_posts', Menu::SLUG ),
					array( 'Agent sign-in', 'manage_options', Menu::AGENT_LOGIN ),
					array( 'Note storage', 'manage_options', Menu::STORE_POSTS ),
					array( 'Memory', 'edit_posts', Menu::MEMORY ),
				),
			);
			Menu::collect_addons();
			$this->grant( $this->admin );
			$page   = $this->menu_page( $this->admin, 'more' );
			$memory = $this->menu_page( $this->admin, 'memory' );
		} finally {
			$submenu = $saved; // phpcs:ignore WordPress.WP.GlobalVariablesOverride
		}
		$this->assertMatchesRegularExpression( '#<summary>Add-ons</summary>.*<a class="aiwm-more-row" href="' . preg_quote( esc_url( admin_url( 'admin.php?page=' . Menu::AGENT_LOGIN ) ), '#' ) . '">Agent sign-in<span>[^<]+</span></a><details id="aiwm-undo">#s', $page );
		$this->assertStringContainsString( '<a href="' . esc_url( admin_url( 'admin.php?page=' . Menu::STORE_POSTS ) ) . '">Note storage</a></p></section>', $memory, 'under Your notes, on Memory' );
		$this->assertStringContainsString( '<section id="aiwm-notes"', $memory, 'the core list, even with a Memory page' );
		$this->assertStringContainsString( 'https://ai-with-me.com/add-ons/', $page );
		$this->assertStringContainsString( 'Nothing an AI app published is listed yet.', $page );
		$this->assertStringContainsString( '<summary>Undo what an AI published</summary><p>Posts an app published itself. A post made from a team note is listed with it, on the Memory tab, instead.</p>', $page, 'it says what it lists, records or none (#174)' );
	}

	public function test_health_tests_are_registered(): void {
		$tests = apply_filters(
			'site_status_tests',
			array(
				'direct' => array(),
				'async'  => array(),
			)
		);
		$this->assertArrayHasKey( 'aiwm_authorization_header', $tests['direct'] );
		$this->assertArrayHasKey( 'aiwm_discovery', $tests['direct'] );

		$sent = array();
		$fake = null;
		add_filter(
			'pre_http_request',
			static function ( $pre, $args, $url ) use ( &$sent, &$fake ) {
				$sent[] = array( $url, $args );
				return $fake;
			},
			10,
			3
		);
		$run = static fn( string $id ) => call_user_func( $tests['direct'][ $id ]['test'] );

		// The header arrives: the 401 names the token as invalid.
		$fake = array(
			'response' => array( 'code' => 401 ),
			'headers'  => array( 'www-authenticate' => 'Bearer realm="mcp", error="invalid_token", resource_metadata="x"' ),
			'body'     => '',
		);
		$this->assertSame( 'good', $run( 'aiwm_authorization_header' )['status'] );
		list( $url, $args ) = end( $sent );
		$this->assertSame( Server::url(), $url );
		$this->assertMatchesRegularExpression( '/^Bearer \S+$/', $args['headers']['Authorization'] );
		$this->assertNull( Tokens::validate_access( substr( $args['headers']['Authorization'], 7 ) ), 'never a real token' );
		$this->assertEmpty( $args['cookies'] ?? array(), 'no cookies, so no signed-in user' );

		// The header is stripped: a 401 with no error names the .htaccess line.
		$fake   = array(
			'response' => array( 'code' => 401 ),
			'headers'  => array( 'www-authenticate' => 'Bearer realm="mcp", resource_metadata="x"' ),
			'body'     => '',
		);
		$result = $run( 'aiwm_authorization_header' );
		$this->assertSame( 'critical', $result['status'] );
		$this->assertStringContainsString( esc_html( 'RewriteRule .* - [E=HTTP_AUTHORIZATION:%{HTTP:Authorization}]' ), $result['description'] );

		// A 401 that is not our challenge (another plugin locking down REST) is unknown, never a stripped header.
		foreach ( array( 'Basic realm="site"', 'Bearer realm="other"', '' ) as $other ) {
			$fake   = array(
				'response' => array( 'code' => 401 ),
				'headers'  => array( 'www-authenticate' => $other ),
				'body'     => '',
			);
			$result = $run( 'aiwm_authorization_header' );
			$this->assertSame( 'recommended', $result['status'], $other );
			$this->assertStringNotContainsString( 'RewriteRule', $result['description'], $other );
		}

		// The loopback failed: unknown, never reported as a stripped header.
		$fake   = new WP_Error( 'http_request_failed', 'cURL error 7' );
		$result = $run( 'aiwm_authorization_header' );
		$this->assertSame( 'recommended', $result['status'] );
		$this->assertStringNotContainsString( 'RewriteRule', $result['description'] );

		// Discovery: JSON with our issuer is good; anything else advises on permalinks and /.well-known/.
		$fake = array(
			'response' => array( 'code' => 200 ),
			'headers'  => array(),
			'body'     => wp_json_encode( array( 'issuer' => \AIWithMe\OAuth\Metadata::issuer() ) ),
		);
		$this->assertSame( 'good', $run( 'aiwm_discovery' )['status'] );
		$this->assertStringContainsString( '/.well-known/oauth-authorization-server', end( $sent )[0] );
		$fake   = array(
			'response' => array( 'code' => 404 ),
			'headers'  => array(),
			'body'     => '<html>Not found</html>',
		);
		$result = $run( 'aiwm_discovery' );
		$this->assertSame( 'critical', $result['status'] );
		$this->assertStringContainsString( '/.well-known/', $result['description'] );
		$this->assertStringContainsString( '/.well-known/ai-catalog.json', $result['description'], 'the catalog needs the same /.well-known/ route' );
		$this->assertStringNotContainsString( "\u{2014}", $result['description'], 'no em dash' );
		// Not on CloudPanel: the general advice, word for word, and no CloudPanel words.
		$general = esc_html( 'Choose a permalink structure other than Plain in Settings, Permalinks, or ask your host to let requests to /.well-known/ reach WordPress.' );
		$this->assertStringContainsString( $general, $result['description'] );
		$this->assertStringNotContainsString( 'CloudPanel', $result['description'] );
		// On CloudPanel (#350): its own words, the one line to change in its Vhost editor, and nothing about the command line.
		add_filter( 'aiwm_host_is_cloudpanel', '__return_true' );
		$result = $run( 'aiwm_discovery' );
		remove_filter( 'aiwm_host_is_cloudpanel', '__return_true' );
		$this->assertSame( 'critical', $result['status'] );
		$d = $result['description'];
		$this->assertStringContainsString( 'This looks like a CloudPanel site', $d );
		$this->assertStringContainsString( 'in CloudPanel, click Sites, open this site, then click the tab labelled Vhost', $d );
		$this->assertStringContainsString( 'Find the line that starts with <code>' . esc_html( 'location ~ /.well-known {' ) . '</code>. Change only that start to <code>' . esc_html( 'location ^~ /.well-known/acme-challenge/ {' ) . '</code>, and leave the rest of the block as it is.', $d );
		$this->assertStringContainsString( 'CloudPanel applies it when you save.', $d );
		// The detection is a guess, so the general advice shows beside it, word for word.
		$this->assertStringContainsString( $general, $d );
		$this->assertMatchesRegularExpression( '#checks again every \d+ minutes, so this message can stay for a few minutes after you save\. Reload this page to check\.#', $d );
		$this->assertSame( 4, substr_count( $d, '<p>' ), 'what failed, the general advice, the CloudPanel steps, and the recheck: one paragraph each' );
		// The discovery address is escaped where it is printed.
		$odd = static fn( string $url, string $path ): string => str_contains( $path, '.well-known' ) ? $url . '?x="<y>' : $url;
		add_filter( 'home_url', $odd, 10, 2 );
		$d = $run( 'aiwm_discovery' )['description'];
		remove_filter( 'home_url', $odd, 10 );
		$this->assertStringContainsString( '?x=&quot;&lt;y&gt;', $d );
		$this->assertStringNotContainsString( '"<y>', $d );
		$this->assertStringNotContainsString( 'nginx -t', $d );
		$this->assertStringNotContainsString( "\u{2014}", $result['description'], 'no em dash' );
		$fake = new WP_Error( 'http_request_failed', 'timeout' );
		$this->assertSame( 'recommended', $run( 'aiwm_discovery' )['status'] );
	}

	/** #191: Your AI apps says so when apps can't find how to sign in, with Site Health's fix, and checks at most every 10 minutes. */
	public function test_your_ai_apps_names_a_discovery_block_with_its_fix(): void {
		$found = false;
		$asked = 0;
		add_filter(
			'pre_http_request',
			static function () use ( &$found, &$asked ) {
				++$asked;
				return array(
					'response' => array( 'code' => $found ? 200 : 404 ),
					'headers'  => array(),
					'body'     => $found ? wp_json_encode( array( 'issuer' => \AIWithMe\OAuth\Metadata::issuer() ) ) : '<html>nginx</html>',
				);
			}
		);
		$this->set_permalink_structure( '/%postname%/' );
		delete_transient( 'aiwm_discovery' );
		add_filter( 'aiwm_host_is_cloudpanel', '__return_true' );
		$page = $this->menu_page( $this->admin );
		remove_filter( 'aiwm_host_is_cloudpanel', '__return_true' );
		$this->assertStringContainsString( '<strong>AI apps cannot find how to sign in.</strong> Connecting an app will wait until this is fixed.', $page );
		$this->assertStringContainsString( '<details><summary>How to fix it</summary>', $page );
		$this->assertStringContainsString( '<code>' . esc_html( 'location ^~ /.well-known/acme-challenge/ {' ) . '</code>', $page, 'the CloudPanel fix, on the page (#350)' );
		$this->assertLessThan( strpos( $page, '<section id="aiwm-apps"' ), strpos( $page, 'cannot find how to sign in' ), 'above the box' );
		$this->assertSame( 1, $asked );
		$minutes = (int) round( ( (int) get_option( '_transient_timeout_aiwm_discovery' ) - time() ) / MINUTE_IN_SECONDS );
		$this->assertSame( 10, $minutes, 'kept 10 minutes' );
		$this->assertStringContainsString( "checks again every {$minutes} minutes", $page, 'the notice says the number the cache keeps' );
		$this->menu_page( $this->admin );
		$this->assertSame( 1, $asked, 'kept, not asked again on every view' );
		$this->assertStringNotContainsString( 'cannot find how to sign in', $this->menu_page( $this->admin, 'more' ), 'Your AI apps only' );
		// The control: once discovery answers, nothing is shown.
		$found = true;
		delete_transient( 'aiwm_discovery' );
		$this->assertStringNotContainsString( 'cannot find how to sign in', $this->menu_page( $this->admin ) );
	}

	/** #192: the plugin row says what it does in plain words and links to the next step, Your AI apps. */
	public function test_the_plugin_row_says_what_it_does_and_links_to_your_ai_apps(): void {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		$this->assertSame( 'Connect ChatGPT, Claude and other AI apps to your site.', get_plugin_data( AIWM_FILE, false, false )['Description'] );
		$links = apply_filters( 'plugin_action_links_' . plugin_basename( AIWM_FILE ), array( 'deactivate' => '<a>Deactivate</a>' ) );
		$this->assertSame( '<a href="' . esc_url( Menu::url( 'apps' ) ) . '">Connect an AI app</a>', reset( $links ) );
		$this->assertSame( '<a>Deactivate</a>', $links['deactivate'] );
	}

	public function test_discovery_on_plain_permalinks_also_tries_the_path_append_form(): void {
		$answers = array();
		$asked   = array();
		add_filter(
			'pre_http_request',
			static function ( $pre, $args, $url ) use ( &$answers, &$asked ) {
				$asked[] = $url;
				$json    = $answers[ $url ] ?? false;
				return array(
					'response' => array( 'code' => $json ? 200 : 404 ),
					'headers'  => array(),
					'body'     => $json ? wp_json_encode( array( 'issuer' => \AIWithMe\OAuth\Metadata::issuer() ) ) : 'Not found',
				);
			},
			10,
			3
		);

		$this->set_permalink_structure( '' );
		$root   = home_url( '/.well-known/oauth-authorization-server/index.php' );
		$append = home_url( '/index.php/.well-known/oauth-authorization-server' );
		$this->assertSame( home_url( '/index.php' ), \AIWithMe\OAuth\Metadata::issuer() );

		// The root form fails and the path-append form answers: good.
		$answers = array( $append => true );
		$this->assertSame( 'good', Health::discovery()['status'] );
		$this->assertSame( array( $root, $append ), $asked );

		// Both fail: critical, naming the root form.
		$answers = array();
		$asked   = array();
		$result  = Health::discovery();
		$this->assertSame( 'critical', $result['status'] );
		$this->assertSame( array( $root, $append ), $asked );

		// The control: on pretty permalinks there is no path-append form, so a failed root form alone is critical.
		$this->set_permalink_structure( '/%postname%/' );
		$asked   = array();
		$answers = array( $append => true );
		$this->assertSame( 'critical', Health::discovery()['status'] );
		$this->assertCount( 1, $asked );
	}

	public function test_feature_switch_needs_admin_and_nonce(): void {
		$this->add_feature( self::addon_feature() );
		$this->assertFalse( Features::is_on( 'notes' ) );
		$on = array(
			'aiwm_features' => array(
				'read'  => '1',
				'notes' => '1',
			),
		);

		$this->assertTrue( Expiry::emails_on(), 'the expiry emails start on (#228)' );
		// An author with a valid nonce is refused by the capability check.
		try {
			$this->post_as( $this->author, 'handle_features', $on, 'aiwm_features' );
			$this->fail( 'Expected a refusal.' );
		} catch ( WPDieException $e ) {
			$this->assertFalse( get_option( Features::OPTION ) );
		}
		// An administrator without the nonce is refused.
		try {
			$this->post_as( $this->admin, 'handle_features', $on );
			$this->fail( 'Expected a refusal.' );
		} catch ( WPDieException $e ) {
			$this->assertFalse( get_option( Features::OPTION ) );
		}

		$this->post_as( $this->admin, 'handle_features', $on, 'aiwm_features' );
		$this->assertTrue( Features::is_on( 'notes' ) );
		$this->assertTrue( Features::is_on( 'read' ) );
		$this->assertFalse( Features::is_on( 'drafts' ), 'an unticked box switches its feature off' );
		$this->assertFalse( Expiry::emails_on(), 'an unticked box turns the expiry emails off' );
		$saved = get_option( Features::OPTION );
		$this->assertTrue( $saved[ Features::switch_key( 'notes' ) ] );
		$this->assertFalse( $saved[ Features::switch_key( 'images' ) ] );

		// The section shows for administrators only, with each add-on's plugin name.
		$page = $this->page_as( $this->admin, 'features' );
		$this->assertStringContainsString( 'name="aiwm_features[notes]"', $page );
		$this->assertStringContainsString( 'Save and recall &lt;notes&gt; on this site.', $page );
		$this->assertStringNotContainsString( 'aiwm_features[', $this->page_as( $this->author, 'features' ) );
		// Settings, the one core feature that starts off, says why it is unticked; nothing else does.
		$off = esc_html( 'Off until you tick it. Then, under Your AI apps, an administrator can let their own app switch AI With Me\'s settings off.' );
		$this->assertMatchesRegularExpression( '#name="aiwm_features\[settings\]"[^<]*>[^<]*</label> +' . preg_quote( $off, '#' ) . '</td>#', $page );
		$this->assertSame( 1, substr_count( $page, $off ) );
		// The expiry emails' switch (#228), its label as the issue words it, unticked as saved; ticked, it saves on.
		$emails = ' Email me before an AI app&#039;s connection stops working</label>';
		$this->assertStringContainsString( '<input type="checkbox" name="aiwm_expiry_emails" value="1" >' . $emails, $page );
		$this->post_as( $this->admin, 'handle_features', $on + array( 'aiwm_expiry_emails' => '1' ), 'aiwm_features' );
		$this->assertTrue( Expiry::emails_on() );
		$this->assertStringContainsString( '<input type="checkbox" name="aiwm_expiry_emails" value="1"  checked=\'checked\'>' . $emails, $this->page_as( $this->admin, 'features' ) );
	}

	/** One table for every list that grows (#325): named cells, 20 rows, then Show all with the count, and all on asking. */
	public function test_the_table_helper_shows_twenty_then_show_all_and_names_each_cell(): void {
		$rows = array();
		for ( $i = 1; $i <= 25; ++$i ) {
			$rows[] = array( esc_html( "Row {$i}" ), '<em>cell</em>', '' );
		}
		$out = Table::render( 'things', array( 'What', 'Kind', '' ), $rows, Menu::url( 'more' ) );
		$this->assertStringContainsString( '<table class="widefat striped aiwm-table"><thead><tr><th scope="col">What</th><th scope="col">Kind</th><th scope="col"></th></tr></thead>', $out );
		$this->assertSame( 20, substr_count( $out, '<td data-label="What">' ) );
		$this->assertStringContainsString( '<td data-label="Kind"><em>cell</em></td><td data-label=""></td>', $out, 'cells as given, each named' );
		$this->assertStringContainsString( '>Show all 25</a>', $out );
		$this->assertStringContainsString( esc_url( add_query_arg( 'all', 'things', Menu::url( 'more' ) ) . '#aiwm-things-list' ), $out );
		$_GET['all'] = 'things';
		$all         = Table::render( 'things', array( 'What', 'Kind', '' ), $rows, Menu::url( 'more' ) );
		unset( $_GET['all'] );
		$this->assertSame( 25, substr_count( $all, '<td data-label="What">' ) );
		$this->assertStringNotContainsString( 'Show all', $all );
		$this->assertStringContainsString( '>Show all 40</a>', Table::render( 'things', array( 'What' ), array( array( 'a' ) ), Menu::url( 'more' ), 40 ), 'a count larger than the rows read' );
		$this->assertStringNotContainsString( 'Show all', Table::render( 'things', array( 'What' ), array( array( 'a' ) ), Menu::url( 'more' ) ) );
		$this->assertStringNotContainsString( 'page=ai-with-me&tab', $out, 'the Show all link is escaped' );
		// Only the list's own key shows it all, read as sanitize_key reads it; any other ?all= leaves it at 20.
		$asks = array(
			'other'      => 20,
			'Things'     => 25,
			'things"><x' => 20,
		);
		foreach ( $asks as $asked => $shown ) {
			$_GET['all'] = $asked;
			$some        = Table::render( 'things', array( 'What', 'Kind', '' ), $rows, Menu::url( 'more' ) );
			unset( $_GET['all'] );
			$this->assertSame( $shown, substr_count( $some, '<td data-label="What">' ), "all={$asked}" );
		}
		// A head is text: escaped in the header, and as the attribute naming each cell.
		$named = Table::render( 'things', array( 'A & <b>B</b>' ), array( array( 'x' ) ), Menu::url( 'more' ) );
		$this->assertStringContainsString( '<th scope="col">A &amp; &lt;b&gt;B&lt;/b&gt;</th>', $named );
		$this->assertStringContainsString( '<td data-label="A &amp; &lt;b&gt;B&lt;/b&gt;">x</td>', $named );
		// Show all on More opens its own fold, so the list it asked for is in view.
		$folds = array(
			'publishes'       => 'aiwm-undo',
			'setting-changes' => 'aiwm-setting-changes',
		);
		foreach ( $folds as $key => $fold ) {
			$this->assertStringContainsString( '<details id="' . $fold . '">', $this->menu_page( $this->admin, 'more' ), "{$fold} starts shut" );
			$_GET['all'] = $key;
			$page        = $this->menu_page( $this->admin, 'more' );
			unset( $_GET['all'] );
			$this->assertStringContainsString( '<details id="' . $fold . '" open>', $page, "all={$key}" );
		}
		// #335: a muted line in a cell is its own 13px line, and a confirm opens within its cell's width.
		$css = (string) file_get_contents( dirname( AIWM_FILE ) . '/assets/admin.css' );
		$this->assertStringContainsString( '.aiwm .aiwm-table td .aiwm-muted { display: block; line-height: 1.5; }', $css );
		$this->assertStringContainsString( '.aiwm .aiwm-table details.aiwm-ask[open] { max-width: 15rem; box-sizing: border-box; }', $css );
		$this->assertStringContainsString( '@media (min-width: 601px) { .aiwm .aiwm-table td:has(> details.aiwm-ask) { width: 15rem; } }', $css );
	}
}

/** Thrown in place of a redirect, so a handler's exit is never reached. */
class Aiwm_Redirected extends Exception {}
