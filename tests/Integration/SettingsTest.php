<?php
/**
 * The settings feature (#177): the per-connection gate, who can never reach the tools, the off-only allowlist, the
 * record written pending then done, undo, the site's limit, and what the screens say.
 *
 * @package AIWithMe
 */

use AIWithMe\Abilities\Settings;
use AIWithMe\Admin\Connections;
use AIWithMe\Admin\Menu;
use AIWithMe\Features;
use AIWithMe\Mcp\BearerAuth;
use AIWithMe\OAuth\Clients;
use AIWithMe\OAuth\Tokens;
use AIWithMe\Schema;

class SettingsTest extends WP_UnitTestCase {

	use Aiwm_Feature_Fixtures;

	private int $admin;
	private int $other_admin;
	private int $editor;

	public function set_up(): void {
		parent::set_up();
		Schema::install();
		wp_get_abilities();
		$this->admin       = self::factory()->user->create(
			array(
				'role'         => 'administrator',
				'display_name' => 'Ada Admin',
			)
		);
		$this->other_admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->editor      = self::factory()->user->create( array( 'role' => 'editor' ) );
		$this->switch_feature( 'settings', true );
	}

	public function tear_down(): void {
		self::sign_in( null );
		$this->restore_registry();
		delete_option( Features::OPTION );
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name LIKE %s', $wpdb->options, $wpdb->esc_like( 'aiwm_rl_setting_change' ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		parent::tear_down();
	}

	/** A grant for $user from app $app, approving every listed tool, with ceiling $role. */
	private function grant( int $user, string $role = 'administrator', string $app = 'Example App' ): int {
		$client = Clients::register(
			array(
				'client_name'   => $app,
				'redirect_uris' => array( 'https://claude.ai/api/mcp/auth_callback' ),
			)
		);
		return Tokens::create_grant( $client['client_id'], $user, self::approve( array_column( Features::approvals( Features::listed() ), 'name' ) ), $role );
	}

	/** An administrator's grant with its settings gate set by its own person. */
	private function opened( string $app = 'Example App' ): int {
		$g = $this->grant( $this->admin, 'administrator', $app );
		$this->assertTrue( Connections::open_settings( $g, $this->admin ) );
		return $g;
	}

	/** Signs a connection in the way MCP sign-in does, or clears it. */
	private static function sign_in( ?int $grant_id, string $app = 'Example App' ): void {
		global $wpdb;
		( new ReflectionProperty( BearerAuth::class, 'connection' ) )->setValue(
			null,
			null === $grant_id ? null : array(
				'grant_id'    => $grant_id,
				'client_name' => $app,
				'client_id'   => (string) $wpdb->get_var( $wpdb->prepare( 'SELECT client_id FROM %i WHERE id = %d', $wpdb->prefix . 'aiwm_grants', $grant_id ) ), // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the grant's own client id, as sign-in sets it.
			)
		);
	}

	private function as_connection( int $user, int $grant ): void {
		wp_set_current_user( $user );
		self::sign_in( $grant );
	}

	private static function settings_on( int $grant ): ?string {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return $wpdb->get_var( $wpdb->prepare( 'SELECT settings_on FROM %i WHERE id = %d', $wpdb->prefix . 'aiwm_grants', $grant ) );
	}

	private static function changes(): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY id', $wpdb->prefix . 'aiwm_setting_changes' ) );
	}

	/** The site's settings-change count, summed over its windows. */
	private static function counted(): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COALESCE(SUM(option_value), 0) FROM %i WHERE option_name LIKE %s', $wpdb->options, $wpdb->esc_like( 'aiwm_rl_setting_change' ) . '%' ) );
	}

	private function off( string $feature ): array|WP_Error {
		return Settings::update(
			array(
				'id'    => 'feature:' . $feature,
				'value' => false,
			)
		);
	}

	private function served_tools( int $grant ): array {
		$pair  = Tokens::issue_pair( $grant, null );
		$token = Tokens::validate_access( $pair['access_token'], false );
		$rows  = array();
		foreach ( Connections::rows( $this->admin ) as $row ) {
			foreach ( $row['grants'] as $g ) {
				$rows[ $g['grant_id'] ] = $g['abilities'];
			}
		}
		$served  = array_values( array_intersect( null === $token ? array() : $token->abilities, Features::settings_tools() ) );
		$listing = array_values( array_intersect( $rows[ $grant ] ?? array(), Features::settings_tools() ) );
		$this->assertSame( $served, $listing, 'serving and the connections screen agree' );
		return $served;
	}

	// ── The gate ──────────────────────────────────────────────────────────────

	public function test_only_its_own_administrator_with_an_administrator_role_and_the_feature_on_sets_the_gate(): void {
		$g = $this->grant( $this->admin );
		$this->assertWPError( Connections::open_settings( $g, $this->other_admin ), 'another administrator never opens it' );
		$editor_app = $this->grant( $this->editor, 'editor' );
		$this->assertWPError( Connections::open_settings( $editor_app, $this->editor ), 'a person who doesn\'t manage the site' );
		$lower = $this->grant( $this->admin, 'editor', 'Lower App' );
		$this->assertWPError( Connections::open_settings( $lower, $this->admin ), 'a grant below administrator' );
		$this->switch_feature( 'settings', false );
		$this->assertWPError( Connections::open_settings( $g, $this->admin ), 'the feature off' );
		$this->switch_feature( 'settings', true );
		$this->assertNull( self::settings_on( $g ) );

		$this->assertTrue( Connections::open_settings( $g, $this->admin ) );
		$this->assertNotNull( self::settings_on( $g ) );
		$this->assertTrue( Connections::close_settings( $g, $this->other_admin ), 'any administrator may close it' );
		$this->assertNull( self::settings_on( $g ) );

		$this->assertTrue( Connections::open_settings( $g, $this->admin ) );
		$this->assertTrue( Connections::set_role( $g, $this->admin, 'editor' ) );
		$this->assertNull( self::settings_on( $g ), 'a role lowered from administrator closes it in the same UPDATE' );
	}

	public function test_switching_the_feature_off_clears_every_gate(): void {
		$g = $this->opened();
		$this->switch_feature( 'settings', false );
		$this->assertNull( self::settings_on( $g ) );
		$this->switch_feature( 'settings', true );
		$this->assertNull( self::settings_on( $g ), 'and switching it back on revives none' );
	}

	public function test_the_tools_are_served_only_with_all_four_conditions_in_both_places(): void {
		$g = $this->opened();
		$this->assertSame( Features::settings_tools(), $this->served_tools( $g ) );
		$this->assertCount( 2, Features::settings_tools() );

		global $wpdb;
		$wpdb->update( $wpdb->prefix . 'aiwm_grants', array( 'settings_on' => null ), array( 'id' => $g ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertSame( array(), $this->served_tools( $g ), 'the gate unset' );

		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prefix . 'aiwm_grants',
			array(
				'settings_on' => gmdate( 'Y-m-d H:i:s' ),
				'role'        => 'editor',
			),
			array( 'id' => $g )
		);
		$this->assertSame( array(), $this->served_tools( $g ), 'a role below administrator' );

		$wpdb->update( $wpdb->prefix . 'aiwm_grants', array( 'role' => 'administrator' ), array( 'id' => $g ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertSame( Features::settings_tools(), $this->served_tools( $g ), 'control: all four again' );
		$admin = get_userdata( $this->admin );
		$admin->set_role( 'editor' );
		$this->assertSame( array(), $this->served_tools( $g ), 'a person who no longer manages the site' );
		$admin->set_role( 'administrator' );

		update_option( Features::OPTION, array( Features::switch_key( 'settings' ) => false ) + (array) get_option( Features::OPTION, array() ) );
		$this->assertFalse( Settings::served( gmdate( 'Y-m-d H:i:s' ), 'administrator', $this->admin, false ), 'the feature off' );
	}

	public function test_an_outside_grant_never_gets_settings_at_the_switch_the_row_or_the_tools(): void {
		add_filter( 'aiwm_grant_outside', '__return_true' );
		$g              = $this->grant( $this->admin );
		$editor_outside = $this->grant( $this->admin, 'editor', 'Agent App' );
		remove_filter( 'aiwm_grant_outside', '__return_true' );
		$this->assertWPError( Connections::open_settings( $g, $this->admin ), 'an administrator\'s own outside grant (#97)' );
		$this->assertNull( self::settings_on( $g ) );
		wp_set_current_user( $this->admin );
		$this->assertStringContainsString( esc_html( "agent's own sign-in." ), Connections::row_controls( $this->row( $editor_outside ) ), 'at a lower May do too, never set May do' );
		$outside = Connections::row_controls( $this->row( $g ) );
		$this->assertStringNotContainsString( 'Let it change settings', $outside, 'its row offers nothing' );
		$this->assertStringContainsString( esc_html( "Settings changes are off for an agent's own sign-in." ), $outside, 'and says why, not set May do (#208)' );

		// A gate set behind core's back still opens nothing: the tools are neither listed nor served, and they refuse it.
		global $wpdb;
		$wpdb->update( $wpdb->prefix . 'aiwm_grants', array( 'settings_on' => gmdate( 'Y-m-d H:i:s' ) ), array( 'id' => $g ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertSame( array(), $this->served_tools( $g ), 'not listed, not served (Settings::served)' );
		$this->as_connection( $this->admin, $g );
		foreach ( array( 'get' => Settings::get(), 'update' => $this->off( 'images' ) ) as $tool => $result ) {
			$this->assertWPError( $result, $tool );
			$this->assertSame( 'aiwm_settings_off', $result->get_error_code(), $tool );
		}
		$this->assertTrue( Features::is_on( 'images' ), 'nothing changed' );
	}

	public function test_the_allow_screen_never_offers_settings(): void {
		$this->assertTrue( Features::is_on( 'settings' ) );
		$this->assertNotContains( 'settings', array_column( Features::listed(), 'id' ) );
		$this->assertSame( array(), array_intersect( Features::settings_tools(), array_column( Features::approvals( Features::listed() ), 'name' ) ) );
	}

	// ── Who can never reach the tools ─────────────────────────────────────────

	public function test_the_tools_refuse_without_a_bearer_connection(): void {
		$g = $this->opened();
		wp_set_current_user( $this->admin );
		self::sign_in( null );
		// In-process: the same path as WP-CLI and cron, none of which signs a connection in.
		foreach ( array(
			Settings::GET_NAME    => array(),
			Settings::UPDATE_NAME => array(
				'id'    => 'feature:images',
				'value' => false,
			),
		) as $name => $input ) {
			$result = wp_get_ability( $name )->execute( $input );
			$this->assertWPError( $result, $name );
			$this->assertSame( 'aiwm_settings_off', $result->get_error_code(), $name );
		}
		// A cookie-signed REST call: core's abilities are not in wp-abilities/v1, so it can't run there either.
		$run = new WP_REST_Request( 'POST', '/wp-abilities/v1/abilities/' . Settings::UPDATE_NAME . '/run' );
		$run->set_body_params(
			array(
				'input' => array(
					'id'    => 'feature:images',
					'value' => false,
				),
			)
		);
		$this->assertNotSame( 200, rest_do_request( $run )->get_status() );
		$this->assertTrue( Features::is_on( 'images' ), 'nothing changed' );
		$this->assertNotNull( self::settings_on( $g ) );
	}

	public function test_the_tool_checks_manage_options_on_the_acting_user_itself(): void {
		$g = $this->opened();
		$this->as_connection( $this->admin, $g );
		$this->assertIsArray( Settings::get(), 'control' );
		// Demote the signed-in user object itself, so the check reads live caps.
		wp_get_current_user()->set_role( 'editor' );
		$result = $this->off( 'images' );
		$this->assertWPError( $result );
		$this->assertSame( 'aiwm_settings_off', $result->get_error_code() );
		$this->assertTrue( Features::is_on( 'images' ) );
	}

	public function test_the_tool_refuses_a_grant_whose_role_is_not_administrator_even_with_its_gate_set(): void {
		$g = $this->grant( $this->admin, 'editor', 'Lower App' );
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET settings_on = %s WHERE id = %d', $wpdb->prefix . 'aiwm_grants', gmdate( 'Y-m-d H:i:s' ), $g ) );
		$this->assertNotNull( self::settings_on( $g ), 'control: the gate is set in the row' );
		$this->as_connection( $this->admin, $g );
		$this->assertTrue( current_user_can( 'manage_options' ), 'control: only the role check stands in the way' );
		$this->assertSame( 'aiwm_settings_off', Settings::get()->get_error_code() );
		$this->assertSame( 'aiwm_settings_off', $this->off( 'images' )->get_error_code() );
		$this->assertTrue( Features::is_on( 'images' ) );
	}

	public function test_a_limit_count_that_cant_be_taken_refuses_the_change(): void {
		$this->as_connection( $this->admin, $this->opened() );
		global $wpdb;
		$break = static fn( $q ) => str_starts_with( (string) $q, 'INSERT INTO' ) && str_contains( (string) $q, 'aiwm_rl_setting_change' ) ? 'INSERT INTO no_such_table_aiwm VALUES (1)' : $q;
		add_filter( 'query', $break );
		$quiet = $wpdb->suppress_errors( true );
		try {
			$r = $this->off( 'images' );
		} finally {
			remove_filter( 'query', $break );
			$wpdb->suppress_errors( $quiet );
		}
		$this->assertSame( 'aiwm_setting_busy', $r->get_error_code(), 'fails closed' );
		$this->assertTrue( Features::is_on( 'images' ) );
		$this->assertSame( array(), self::changes() );
	}

	// ── The allowlist ─────────────────────────────────────────────────────────

	public function test_each_core_feature_switches_off_and_never_on(): void {
		$this->as_connection( $this->admin, $this->opened() );
		foreach ( array( 'read', 'drafts', 'images', 'terms' ) as $feature ) {
			$done = $this->off( $feature );
			$this->assertIsArray( $done, $feature );
			$this->assertTrue( $done['changed'] );
			$this->assertFalse( Features::is_on( $feature ), $feature );
			$on = Settings::update(
				array(
					'id'    => 'feature:' . $feature,
					'value' => true,
				)
			);
			$this->assertWPError( $on, $feature );
			$this->assertSame( 'on_by_hand', $on->get_error_data()['reason'] );
		}
		$again = $this->off( 'images' );
		$this->assertFalse( $again['changed'], 'an unchanged value is no change' );
		$this->assertNull( $again['undo_id'] );
	}

	public function test_publish_settings_other_features_and_bad_values_are_refused(): void {
		$this->as_connection( $this->admin, $this->opened() );
		foreach ( array(
			'publish'  => 'publishing',
			'settings' => 'itself',
		) as $feature => $why ) {
			foreach ( array( true, false ) as $value ) {
				$r = Settings::update(
					array(
						'id'    => 'feature:' . $feature,
						'value' => $value,
					)
				);
				$this->assertSame( 'aiwm_setting_refused', $r->get_error_code(), $feature );
				$this->assertSame( $why, $r->get_error_data()['reason'] );
			}
		}
		$this->snapshot_registry();
		$this->memory_feature();
		$this->assertSame( 'aiwm_setting_unknown', $this->off( 'memory' )->get_error_code(), 'a feature another plugin registered' );
		$this->assertSame(
			'aiwm_setting_unknown',
			Settings::update(
				array(
					'id'    => 'blogname',
					'value' => false,
				)
			)->get_error_code()
		);
		$this->assertSame(
			'aiwm_setting_value',
			Settings::update(
				array(
					'id'    => 'feature:images',
					'value' => 'off',
				)
			)->get_error_code()
		);
		$this->assertTrue( Features::is_on( 'images' ) );
		$this->assertSame( array(), self::changes() );
	}

	public function test_get_settings_lists_only_the_four_and_never_the_notes_store(): void {
		$this->as_connection( $this->admin, $this->opened() );
		$this->off( 'terms' );
		$list = Settings::get()['settings'];
		$this->assertSame( array( 'feature:read', 'feature:drafts', 'feature:images', 'feature:terms' ), array_column( $list, 'id' ) );
		$this->assertSame( array( null, null, null, 'on_by_hand' ), array_column( $list, 'why_not' ) );
		$this->assertSame( array( true, true, true, false ), array_column( $list, 'can_change' ) );
		$json = (string) wp_json_encode( $list );
		foreach ( array( 'store', 'tables', 'github', 'publish', 'settings' ) as $word ) {
			$this->assertStringNotContainsString( $word, strtolower( $json ), $word );
		}
	}

	// ── The record ────────────────────────────────────────────────────────────

	public function test_a_record_that_cannot_be_written_changes_nothing(): void {
		$this->as_connection( $this->admin, $this->opened() );
		global $wpdb;
		$table  = $wpdb->prefix . 'aiwm_setting_changes';
		$break  = static fn( $q ) => str_starts_with( (string) $q, 'INSERT INTO `' . $table . '`' ) ? 'INSERT INTO no_such_table_aiwm VALUES (1)' : $q;
		$before = get_option( Features::OPTION );
		$writes = 0;
		$count  = static function () use ( &$writes ) {
			++$writes;
		};
		add_filter( 'query', $break );
		add_action( 'update_option_' . Features::OPTION, $count );
		$quiet = $wpdb->suppress_errors( true );
		try {
			$r = $this->off( 'images' );
		} finally {
			remove_filter( 'query', $break );
			remove_action( 'update_option_' . Features::OPTION, $count );
			$wpdb->suppress_errors( $quiet );
		}
		$this->assertSame( 'aiwm_server_error', $r->get_error_code() );
		$this->assertTrue( Features::is_on( 'images' ) );
		$this->assertSame( $before, get_option( Features::OPTION ), 'the switches were never written' );
		$this->assertSame( 0, $writes, 'not even switched and back' );
	}

	public function test_a_switch_that_does_not_save_leaves_its_record_pending_unlisted_and_not_undoable(): void {
		$this->as_connection( $this->admin, $this->opened() );
		$keep = static fn( $value, $old ) => $old;
		add_filter( 'pre_update_option_' . Features::OPTION, $keep, 10, 2 );
		try {
			$r = $this->off( 'images' );
		} finally {
			remove_filter( 'pre_update_option_' . Features::OPTION, $keep, 10 );
		}
		$this->assertSame( 'aiwm_server_error', $r->get_error_code() );
		$this->assertTrue( Features::is_on( 'images' ) );
		$rows = self::changes();
		$this->assertCount( 1, $rows );
		$this->assertNull( $rows[0]->done_at, 'pending' );
		$this->assertSame( array(), Settings::rows( $this->admin ), 'only done rows show' );
		$this->assertSame( 'aiwm_no_record', Settings::undo( (int) $rows[0]->id, $this->admin )->get_error_code() );
	}

	public function test_a_record_that_cannot_be_marked_done_switches_the_change_back(): void {
		$this->as_connection( $this->admin, $this->opened() );
		global $wpdb;
		$table = $wpdb->prefix . 'aiwm_setting_changes';
		$break = static fn( $q ) => str_starts_with( (string) $q, 'UPDATE `' . $table . '` SET `done_at`' ) ? 'UPDATE no_such_table_aiwm SET x = 1' : $q;
		add_filter( 'query', $break );
		$quiet = $wpdb->suppress_errors( true );
		try {
			$r = $this->off( 'images' );
		} finally {
			remove_filter( 'query', $break );
			$wpdb->suppress_errors( $quiet );
		}
		$this->assertSame( 'aiwm_server_error', $r->get_error_code() );
		$this->assertTrue( Features::is_on( 'images' ), 'switched back, so no change goes unlisted' );
		$this->assertSame( array(), Settings::rows( $this->admin ) );
	}

	public function test_an_older_change_cant_be_undone_over_a_newer_one(): void {
		$g = $this->opened();
		$this->as_connection( $this->admin, $g );
		$first = $this->off( 'images' )['undo_id'];
		$this->assertTrue( Connections::save_switches( array( 'images' => true ) ), 'a person switches it on by hand' );
		$second = $this->off( 'images' )['undo_id'];
		self::sign_in( null );
		$this->assertSame( 'aiwm_changed', Settings::undo( $first, $this->admin )->get_error_code(), 'the older record would reverse the newer change' );
		$this->assertFalse( Features::is_on( 'images' ) );
		wp_set_current_user( $this->admin );
		ob_start();
		Settings::render_record( $this->admin );
		$html = (string) ob_get_clean();
		$this->assertSame( 1, substr_count( $html, 'name="action" value="aiwm_setting_undo"' ), 'only the newest offers Undo (one form; its label shows twice, on the ask and its button)' );
		$this->assertStringContainsString( 'Changed again since', $html );
		$this->assertMatchesRegularExpression( '#<span class="aiwm-muted">[^<]+ UTC</span>#', $html, 'its date names the zone, as every date on the page does' );
		$this->assertTrue( Settings::undo( $second, $this->admin ) );
	}

	public function test_one_lock_named_for_this_site_and_none_nested(): void {
		$this->as_connection( $this->admin, $this->opened() );
		global $wpdb;
		$locks = array();
		$watch = static function ( $q ) use ( &$locks ) {
			if ( str_contains( (string) $q, 'GET_LOCK(' ) ) {
				$locks[] = (string) $q;
			}
			return $q;
		};
		add_filter( 'query', $watch );
		try {
			$done = $this->off( 'images' );
			Settings::save_by_hand( array( 'images' => true ), $this->admin );
		} finally {
			remove_filter( 'query', $watch );
		}
		$this->assertIsArray( $done );
		$this->assertCount( 2, $locks, 'one lock per change and per save by hand, never a second inside it' );
		$name = 'aiwm_switches_' . md5( DB_NAME . '|' . $wpdb->prefix );
		foreach ( $locks as $q ) {
			$this->assertStringContainsString( "GET_LOCK('{$name}'", $q, 'named for this database and prefix' );
		}
	}

	public function test_no_record_lock_means_no_change_and_no_undo(): void {
		$this->as_connection( $this->admin, $this->opened() );
		$done = $this->off( 'drafts' )['undo_id'];
		$deny = static fn( $q ) => str_contains( (string) $q, "GET_LOCK('aiwm_switches_" ) ? 'SELECT 0' : $q;
		add_filter( 'query', $deny );
		try {
			$change = $this->off( 'images' );
			$undo   = Settings::undo( $done, $this->admin );
		} finally {
			remove_filter( 'query', $deny );
		}
		$this->assertSame( 'aiwm_server_error', $change->get_error_code() );
		$this->assertSame( 'aiwm_server_error', $undo->get_error_code() );
		$this->assertTrue( Features::is_on( 'images' ) );
		$this->assertFalse( Features::is_on( 'drafts' ) );
	}

	public function test_a_gate_closed_while_the_call_waited_for_the_lock_stops_the_change(): void {
		$g = $this->opened();
		$this->as_connection( $this->admin, $g );
		global $wpdb;
		$table = $wpdb->prefix . 'aiwm_grants';
		$close = static function ( $q ) use ( $wpdb, $table, $g ) {
			if ( str_contains( (string) $q, "GET_LOCK('aiwm_switches_" ) ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->query( $wpdb->prepare( 'UPDATE %i SET settings_on = NULL WHERE id = %d', $table, $g ) );
			}
			return $q;
		};
		add_filter( 'query', $close );
		try {
			$r = $this->off( 'images' );
		} finally {
			remove_filter( 'query', $close );
		}
		$this->assertSame( 'aiwm_settings_off', $r->get_error_code() );
		$this->assertTrue( Features::is_on( 'images' ) );
		$this->assertSame( array(), self::changes() );
	}

	public function test_the_features_form_says_so_when_it_could_not_save(): void {
		wp_set_current_user( $this->admin );
		$deny     = static fn( $q ) => str_contains( (string) $q, "GET_LOCK('aiwm_switches_" ) ? 'SELECT 0' : $q;
		$_POST    = array(
			'_wpnonce'      => wp_create_nonce( 'aiwm_features' ),
			'aiwm_features' => array( 'read' => '1' ),
		);
		$_REQUEST = $_POST;
		$died     = '';
		add_filter( 'query', $deny );
		try {
			Connections::handle_features();
		} catch ( WPDieException $e ) {
			$died = $e->getMessage();
		} finally {
			remove_filter( 'query', $deny );
			$_POST    = array();
			$_REQUEST = array();
		}
		$this->assertStringContainsString( 'could not be saved', $died );
		$this->assertTrue( Features::is_on( 'images' ), 'nothing was switched off' );
	}

	public function test_a_persons_change_by_hand_makes_an_older_app_change_not_undoable(): void {
		$this->as_connection( $this->admin, $this->opened() );
		$app = $this->off( 'images' )['undo_id'];
		self::sign_in( null );
		$all_on = array_fill_keys( array( 'read', 'drafts', 'images', 'terms', 'publish' ), true ) + array( 'settings' => true );
		$this->assertTrue( Settings::save_by_hand( $all_on, $this->admin ), 'on by hand' );
		$this->assertTrue( Settings::save_by_hand( array( 'images' => false ) + $all_on, $this->admin ), 'then off by hand' );
		$this->assertFalse( Features::is_on( 'images' ) );
		$this->assertSame( 'aiwm_changed', Settings::undo( $app, $this->admin )->get_error_code(), 'the person\'s newer decision stands' );
		$this->assertFalse( Features::is_on( 'images' ) );
		$this->assertCount( 1, Settings::rows( $this->admin ), 'changes by hand are not listed as app changes' );
	}

	public function test_a_change_by_hand_that_cant_be_recorded_still_saves_and_ends_the_apps_undo(): void {
		$this->as_connection( $this->admin, $this->opened() );
		$app = $this->off( 'images' )['undo_id'];
		self::sign_in( null );
		global $wpdb;
		$table = $wpdb->prefix . 'aiwm_setting_changes';
		$break = static fn( $q ) => str_starts_with( (string) $q, 'INSERT INTO `' . $table . '`' ) ? 'INSERT INTO no_such_table_aiwm VALUES (1)' : $q;
		add_filter( 'query', $break );
		$quiet = $wpdb->suppress_errors( true );
		try {
			$on  = Settings::save_by_hand( array( 'images' => true ), $this->admin );
			$off = Settings::save_by_hand( array( 'drafts' => false ), $this->admin );
		} finally {
			remove_filter( 'query', $break );
			$wpdb->suppress_errors( $quiet );
		}
		$this->assertTrue( $on, 'a person\'s switch always saves' );
		$this->assertTrue( $off );
		$this->assertTrue( Features::is_on( 'images' ) );
		$this->assertFalse( Features::is_on( 'drafts' ) );
		$this->assertNotNull( self::changes()[0]->undone_at, 'the app\'s open change is marked' );
		$this->assertSame( 'aiwm_no_record', Settings::undo( $app, $this->admin )->get_error_code(), 'and offers no undo' );
		$this->assertCount( 1, self::changes(), 'no line by hand was written' );
	}

	public function test_undo_switches_it_back_and_refuses_one_changed_since(): void {
		$g = $this->opened();
		$this->as_connection( $this->admin, $g );
		$first = $this->off( 'images' )['undo_id'];
		self::sign_in( null );
		$this->assertSame( 'aiwm_no_record', Settings::undo( $first, $this->editor )->get_error_code(), 'not for a non-administrator' );
		$this->assertTrue( Settings::undo( $first, $this->other_admin ), 'any administrator' );
		$this->assertTrue( Features::is_on( 'images' ) );
		$rows = self::changes();
		$this->assertNotNull( $rows[0]->undone_at );
		$this->assertSame( (string) $first, (string) $rows[1]->undo_of, 'the undo is its own line' );
		$this->assertNotNull( $rows[1]->done_at );
		$this->assertSame( (string) $this->other_admin, (string) $rows[1]->user_id );

		$this->as_connection( $this->admin, $g );
		$second = $this->off( 'drafts' )['undo_id'];
		self::sign_in( null );
		$this->assertTrue( Connections::save_switches( array( 'drafts' => true ) ), 'a person switches it on by hand' );
		$this->assertSame( 'aiwm_changed', Settings::undo( $second, $this->admin )->get_error_code() );
	}

	public function test_the_limit_is_twenty_an_hour_for_the_site_and_an_undo_never_counts(): void {
		$one  = $this->opened( 'One App' );
		$two  = $this->opened( 'Two App' );
		$last = 0;
		for ( $i = 0; $i < 20; $i++ ) {
			$this->as_connection( $this->admin, 0 === $i % 2 ? $one : $two );
			$done = $this->off( 'images' );
			$this->assertIsArray( $done, "change {$i}" );
			$last = $done['undo_id'];
			if ( $i < 19 ) {
				$this->assertTrue( Connections::save_switches( array( 'images' => true ) ), 'by hand, which never counts' );
			}
		}
		$this->as_connection( $this->admin, $two );
		$busy = $this->off( 'drafts' );
		$this->assertSame( 'aiwm_setting_busy', $busy->get_error_code(), 'the 21st, whichever app makes it' );
		$this->assertTrue( Features::is_on( 'drafts' ) );
		self::sign_in( null );
		$before = self::counted();
		$this->assertTrue( Settings::undo( $last, $this->admin ), 'a person\'s undo still works with the limit spent' );
		$this->assertSame( $before, self::counted(), 'and takes no count' );
	}

	// ── What the screens say ──────────────────────────────────────────────────

	public function test_the_undo_list_marks_the_apps_own_name_and_the_confirm_says_what_undo_does(): void {
		$g = $this->opened( 'Tom & Jerry' );
		$this->as_connection( $this->admin, $g );
		$this->off( 'images' );
		self::sign_in( null );
		wp_set_current_user( $this->admin );
		ob_start();
		Settings::render_record( $this->admin );
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( '“Tom &amp; Jerry” (the name the app gave itself), as Ada Admin, switched Images off.', $html );
		$this->assertStringNotContainsString( 'Tom & Jerry', $html );
		$this->assertStringContainsString( '<span class="aiwm-ask-text">This switches Images back on for every app that approved it.</span>', $html );
		// #325, the designer's read: the list says its count, and Undo looks as the publish list's does, its confirm kept.
		$this->assertStringContainsString( '<h2 id="aiwm-setting-changes-h">Settings changed by AI apps (1)</h2>', $html );
		$this->assertStringContainsString( '<details class="aiwm-ask"><summary class="button">Undo</summary>', $html );
		$this->assertStringContainsString( '<button type="submit" class="button">Undo</button>', $html );
	}

	public function test_the_row_says_who_can_let_it_change_settings(): void {
		$g = $this->grant( $this->admin );
		wp_set_current_user( $this->admin );
		$mine = Connections::row_controls( $this->row( $g ) );
		$this->assertStringContainsString( esc_html( 'Settings changes are off.' ), $mine );
		$this->assertStringContainsString( 'Let it change settings', $mine );
		$this->assertStringContainsString( esc_html( "It can switch AI With Me's own settings off. Everything else stays yours: switching settings on, publishing" ), $mine );
		wp_set_current_user( $this->other_admin );
		$theirs = Connections::row_controls( $this->row( $g ) );
		$this->assertStringContainsString( 'Only Ada Admin can let this app change settings.', $theirs );
		$this->assertStringNotContainsString( 'Let it change settings', $theirs );
		Connections::open_settings( $g, $this->admin );
		$on = Connections::row_controls( $this->row( $g ) );
		$this->assertStringContainsString( esc_html( 'Can change settings.' ), $on );
		$this->assertStringContainsString( '>Stop<', $on );
		$lower = $this->grant( $this->admin, 'editor', 'Lower App' );
		$never = Connections::row_controls( $this->row( $lower ) );
		$this->assertStringContainsString( esc_html( 'Settings changes are off: set May do to Administrator to turn them on.' ), $never, 'a row that can never have it says why (#208)' );
		$this->assertStringNotContainsString( 'Let it change settings', $never );
		// Only where raising May do can help: an editor's own app can never have it, at any May do.
		$editors = Connections::row_controls( $this->row( $this->grant( $this->editor, 'editor', 'Editor App' ) ) );
		$this->assertStringContainsString( esc_html( "Settings changes are off: they're for an administrator's own app." ), $editors );
		$this->assertStringNotContainsString( 'set May do', $editors );
		$this->switch_feature( 'settings', false );
		$this->assertStringNotContainsString( 'aiwm-settings', Connections::row_controls( $this->row( $g ) ), 'the feature off site-wide: no line' );
	}

	public function test_the_schema_version_waits_for_the_record_table(): void {
		update_option( 'aiwm_schema_version', 6 );
		$hide = static fn( $q ) => str_starts_with( (string) $q, 'SHOW TABLES LIKE' ) && str_contains( (string) $q, 'setting' ) && str_contains( (string) $q, 'changes' ) ? "SHOW TABLES LIKE 'aiwm_no_such_table'" : $q;
		add_filter( 'query', $hide );
		try {
			Schema::install();
		} finally {
			remove_filter( 'query', $hide );
		}
		$this->assertSame( 6, (int) get_option( 'aiwm_schema_version' ), 'not recorded without setting_changes' );
		Schema::install();
		$this->assertSame( Schema::VERSION, (int) get_option( 'aiwm_schema_version' ) );
	}

	public function test_uninstall_drops_the_record_table(): void {
		$this->assertStringContainsString( "'setting_changes'", (string) file_get_contents( dirname( __DIR__, 2 ) . '/uninstall.php' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions
	}

	public function test_more_lists_the_record_for_an_administrator(): void {
		wp_set_current_user( $this->admin );
		$_GET['tab'] = 'more';
		ob_start();
		try {
			Menu::render();
		} finally {
			unset( $_GET['tab'] );
		}
		$page = (string) ob_get_clean();
		$this->assertStringContainsString( 'Undo what an AI published', $page );
		$this->assertStringContainsString( 'Undo a settings change by an AI', $page );
		$this->assertStringContainsString( 'No changes yet.', $page );
		// Shown even with the feature off, so the empty list says so instead of hiding (#208).
		$this->switch_feature( 'settings', false );
		$_GET['tab'] = 'more';
		ob_start();
		try {
			Menu::render();
		} finally {
			unset( $_GET['tab'] );
		}
		$this->assertStringContainsString( 'No changes yet.', (string) ob_get_clean() );
	}

	/** The rows() entry for grant $g, as the viewer sees it. */
	private function row( int $g ): array {
		foreach ( Connections::rows( get_current_user_id() ) as $row ) {
			foreach ( $row['grants'] as $one ) {
				if ( $g === $one['grant_id'] ) {
					return $one;
				}
			}
		}
		$this->fail( "no row for grant {$g}" );
	}
}
