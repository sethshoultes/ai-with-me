<?php
/**
 * The store contract: declarations through register(), the active provider, validation, errors and purges.
 *
 * @package AIWithMe
 */

use AIWithMe\Store\Record;
use AIWithMe\Store\Stores;

require_once dirname( __DIR__ ) . '/Support/MemoryStore.php';

class StoresTest extends WP_UnitTestCase {

	use Aiwm_Feature_Fixtures;

	private array $stores_before = array();

	public function set_up(): void {
		parent::set_up();
		foreach ( array( 'providers', 'providers_open', 'providers_fired' ) as $prop ) {
			$this->stores_before[ $prop ] = self::stores( $prop );
		}
		self::stores( 'providers', array( 'tables' => Aiwm_Memory_Store::class, 'post_type' => Aiwm_Other_Memory_Store::class ) );
		Aiwm_Memory_Store::$rows = array();
	}

	public function tear_down(): void {
		foreach ( $this->stores_before as $prop => $value ) {
			self::stores( $prop, $value );
		}
		Aiwm_Memory_Store::$rows = array();
		delete_option( Stores::OPTION );
		$this->restore_registry();
		parent::tear_down();
	}

	private static function stores( string $prop, mixed $value = null ): mixed {
		$p = new ReflectionProperty( Stores::class, $prop );
		$p->setAccessible( true );
		if ( func_num_args() > 1 ) {
			$p->setValue( null, $value );
		}
		return $p->getValue();
	}

	private static function record( int $owner, array $fields = array(), string $body = 'a note' ): Record {
		$now = gmdate( 'Y-m-d H:i:s' );
		return new Record( wp_generate_uuid4(), $owner, $fields, $body, $now, $now );
	}

	private function notes_with_store( array $fields = array( 'topics' => 'list', 'shared' => 'bool' ) ): void {
		$this->assertTrue( $this->add_feature( self::addon_feature( array( 'store' => $fields ) ) ), implode( ' ', $this->new_problems() ) );
	}

	public function test_feature_without_a_store_declaration_gets_an_error_store(): void {
		$store = Stores::for( 'nothing' );
		$this->assertWPError( $store->query( array(), 10 ) );
		$this->assertWPError( $store->get( wp_generate_uuid4() ) );
		$this->assertWPError( $store->count( array() ) );
		$this->assertTrue( $store->read_only() );
	}

	public function test_a_feature_registered_without_a_store_has_none(): void {
		$this->assertTrue( $this->add_feature( self::addon_feature() ) );
		$this->assertNull( \AIWithMe\Features::store_fields( 'notes' ) );
		$this->assertWPError( Stores::for( 'notes' )->count( array() ) );
	}

	public function test_names_and_times_with_a_trailing_newline_are_refused(): void {
		$this->assertFalse( $this->add_feature( self::addon_feature( array( 'store' => array( "topics\n" => 'list' ) ) ) ) );
		$this->notes_with_store();
		$now = gmdate( 'Y-m-d H:i:s' );
		$this->assertWPError( Stores::for( 'notes' )->put( new Record( wp_generate_uuid4(), 1, array(), 'x', $now . "\n", $now ) ) );
	}

	public function test_undeclared_field_in_put_or_query_is_refused(): void {
		$this->notes_with_store();
		$store = Stores::for( 'notes' );
		$this->assertWPError( $store->put( self::record( 1, array( 'color' => 'red' ) ) ) );
		$this->assertWPError( $store->put( self::record( 1, array( 'topics' => 'not a list' ) ) ) );
		$this->assertWPError( $store->query( array( 'color' => 'red' ), 10 ) );
		$this->assertWPError( $store->query( array( 'or' => array( array( 'or' => array() ) ) ), 10 ) );
		$this->assertTrue( $store->put( self::record( 1, array( 'topics' => array( 'garden' ) ) ) ) );
		$this->assertCount( 1, $store->query( array( 'topics' => 'garden' ), 10 ) );
	}

	private static function fields( int $n ): array {
		$fields = array();
		foreach ( range( 1, $n ) as $i ) {
			$fields[ "f{$i}" ] = 'string';
		}
		return $fields;
	}

	public function test_sixteen_fields_register_and_seventeen_are_refused(): void {
		$this->assertTrue( $this->add_feature( self::addon_feature( array( 'store' => self::fields( 16 ) ) ) ), implode( ' ', $this->new_problems() ) );
		$this->restore_registry();
		$this->assertFalse( $this->add_feature( self::addon_feature( array( 'store' => self::fields( 17 ) ) ) ) );
		$this->assertStringContainsString( 'more than 16 fields', implode( ' ', $this->new_problems() ) );
	}

	/** An add-on written for contract 3 with a wide store is told what it needs, never the bare field count. */
	public function test_more_than_eight_fields_needs_contract_4_for_a_store_or_a_named_store(): void {
		$this->assertFalse( $this->add_feature( self::addon_feature( array( 'contract' => 3, 'store' => self::fields( 9 ) ) ) ) );
		$said = implode( ' ', $this->new_problems() );
		$this->assertStringContainsString( 'needs contract version 4', $said );
		$this->assertStringNotContainsString( 'declares more than', $said );
		$this->restore_registry();
		$this->assertFalse( $this->add_feature( self::addon_feature( array( 'contract' => 3, 'store' => self::fields( 2 ), 'stores' => array( 'log' => array( 'fields' => self::fields( 9 ) ) ) ) ) ) );
		$this->assertStringContainsString( 'needs contract version 4', implode( ' ', $this->new_problems() ) );
		$this->restore_registry();
		// eight on contract 3 is as before, and nine on contract 4 is accepted
		$this->assertTrue( $this->add_feature( self::addon_feature( array( 'contract' => 3, 'store' => self::fields( 8 ) ) ) ), implode( ' ', $this->new_problems() ) );
		$this->restore_registry();
		$this->assertTrue( $this->add_feature( self::addon_feature( array( 'contract' => 4, 'store' => self::fields( 9 ) ) ) ), implode( ' ', $this->new_problems() ) );
	}

	/** A second connection to the same database, holding a lock the way another request would. */
	private static function other_connection(): wpdb {
		return new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
	}

	public function test_locked_refuses_after_five_seconds_while_another_connection_holds_the_scope_and_runs_nothing(): void {
		$other = self::other_connection();
		$this->assertSame( '1', (string) $other->get_var( $other->prepare( 'SELECT GET_LOCK(%s, 0)', Stores::lock_name( 'acme/acme.php|tasks' ) ) ) );
		$ran   = false;
		$start = microtime( true );
		$got   = Stores::locked(
			'acme/acme.php|tasks',
			static function () use ( &$ran ) {
				$ran = true;
				return 'done';
			}
		);
		$this->assertWPError( $got );
		$this->assertFalse( $ran );
		$this->assertGreaterThanOrEqual( 4.5, microtime( true ) - $start );
		// another scope's lock is its own
		$this->assertSame( 'other', Stores::locked( 'acme/acme.php|notes', static fn() => 'other' ) );
		$other->query( $other->prepare( 'SELECT RELEASE_LOCK(%s)', Stores::lock_name( 'acme/acme.php|tasks' ) ) );
		$this->assertSame( 'done', Stores::locked( 'acme/acme.php|tasks', static fn() => 'done' ) );
	}

	public function test_locked_releases_its_lock_after_a_throw(): void {
		try {
			Stores::locked(
				'acme/acme.php|tasks',
				static function () {
					throw new RuntimeException( 'mid-write' );
				}
			);
			$this->fail( 'the throw came through' );
		} catch ( RuntimeException $e ) {
			$this->assertSame( 'mid-write', $e->getMessage() );
		}
		$other = self::other_connection();
		$this->assertSame( '1', (string) $other->get_var( $other->prepare( 'SELECT GET_LOCK(%s, 0)', Stores::lock_name( 'acme/acme.php|tasks' ) ) ) );
		$other->query( $other->prepare( 'SELECT RELEASE_LOCK(%s)', Stores::lock_name( 'acme/acme.php|tasks' ) ) );
	}

	public function test_default_provider_is_tables_and_records_are_scoped_by_plugin_and_id(): void {
		$this->notes_with_store();
		$this->assertSame( 'tables', Stores::active( 'notes' ) );
		Stores::for( 'notes' )->put( self::record( 1 ) );
		$scope = \AIWithMe\Features::switch_key( 'notes' );
		$this->assertSame( 'aiwm-test-example-addon/example-addon.php|notes', $scope );
		$this->assertCount( 1, Aiwm_Memory_Store::$rows[ Aiwm_Memory_Store::class ][ $scope ] );
	}

	public function test_a_later_plugin_reusing_the_id_cannot_read_the_old_records(): void {
		$this->notes_with_store();
		Stores::for( 'notes' )->put( self::record( 1 ) );
		$this->forget_feature( 'notes' );
		$this->assertTrue( $this->add_feature( self::addon_feature( array( 'store' => array( 'topics' => 'list' ) ) ), 'other-addon' ) );
		$this->assertSame( array(), Stores::for( 'notes' )->query( array(), 10 ) );
		$this->assertSame( 0, Stores::for( 'notes' )->count( array() ) );
	}

	public function test_contract_1_feature_still_registers(): void {
		$this->assertTrue( $this->add_feature( self::addon_feature( array( 'contract' => 1 ) ) ) );
	}

	public function test_store_on_a_contract_1_feature_is_refused(): void {
		$this->assertFalse( $this->add_feature( self::addon_feature( array( 'contract' => 1, 'store' => array( 'topics' => 'list' ) ) ) ) );
		$this->assertStringContainsString( 'contract version 2', implode( ' ', $this->new_problems() ) );
	}

	public function test_owner_cannot_be_declared_as_a_field(): void {
		$this->assertFalse( $this->add_feature( self::addon_feature( array( 'store' => array( 'owner' => 'int' ) ) ) ) );
		$this->assertStringContainsString( '"owner"', implode( ' ', $this->new_problems() ) );
	}

	public function test_every_method_returns_wp_error_when_the_store_cannot_answer(): void {
		$this->notes_with_store();
		self::stores( 'providers', array( 'tables' => Aiwm_Failing_Store::class ) );
		$store = Stores::for( 'notes' );
		$this->assertWPError( $store->put( self::record( 1 ) ) );
		$this->assertWPError( $store->get( wp_generate_uuid4() ) );
		$this->assertWPError( $store->query( array(), 10 ) );
		$this->assertWPError( $store->delete( wp_generate_uuid4() ) );
		$this->assertWPError( $store->count( array() ) );
		$this->assertWPError( $store->export() );
		$this->assertWPError( $store->import( array( self::record( 1 ) ) ) );
		$this->assertWPError( Stores::purge( 'notes' ) );
	}

	public function test_deleted_users_records_are_purged(): void {
		require_once ABSPATH . 'wp-admin/includes/user.php';
		\AIWithMe\Schema::install(); // deleted_user also revokes the user's tokens, which needs core's tables.
		$a = self::factory()->user->create();
		$b = self::factory()->user->create();
		foreach ( array( Aiwm_Memory_Store::class, Aiwm_Other_Memory_Store::class ) as $class ) {
			foreach ( array( 'a/a.php|notes', 'b/b.php|other' ) as $scope ) {
				$store = new $class( $scope, array(), false );
				$store->put( self::record( $a ) );
				$store->put( self::record( $b ) );
			}
		}
		wp_delete_user( $a, $b );
		foreach ( array( Aiwm_Memory_Store::class, Aiwm_Other_Memory_Store::class ) as $class ) {
			foreach ( array( 'a/a.php|notes', 'b/b.php|other' ) as $scope ) {
				$owners = array_map( static fn( $r ) => $r->owner, Aiwm_Memory_Store::$rows[ $class ][ $scope ] );
				$this->assertSame( array( $b ), array_values( $owners ), "{$class} {$scope}" );
			}
		}
	}

	public function test_purge_needs_no_registered_feature(): void {
		$scope = Stores::scope( WP_PLUGIN_DIR . '/gone/gone.php', 'notes' );
		$this->assertSame( 'gone/gone.php|notes', $scope );
		( new Aiwm_Memory_Store( $scope, array(), false ) )->put( self::record( 1 ) );
		( new Aiwm_Other_Memory_Store( $scope, array(), false ) )->put( self::record( 1 ) );
		$this->assertSame( 1, Stores::purge( $scope, 'post_type' ) );
		$this->assertSame( 1, Stores::purge( $scope ) );
		$this->assertWPError( Stores::purge( $scope, 'nowhere' ) );
		$this->assertWPError( Stores::purge( 'notes' ) );
	}

	public function test_a_scope_longer_than_the_providers_can_key_is_refused(): void {
		$this->assertWPError( Stores::purge( str_repeat( 'a', Stores::MAX_SCOPE - 5 ) . '/a.php|notes' ) );
		$this->assertIsInt( Stores::purge( str_repeat( 'a', Stores::MAX_SCOPE - 12 ) . '/a.php|notes' ) );
	}

	/** The notes feature with a named `log` store, site-owned, and a named `drafts` store owned by people. */
	private function notes_with_named_stores(): void {
		$stores = array(
			'log'    => array(
				'fields' => array( 'action' => 'string' ),
				'site'   => true,
			),
			'drafts' => array( 'fields' => array( 'topics' => 'list' ) ),
		);
		$this->assertTrue( $this->add_feature( self::addon_feature( array( 'store' => array( 'topics' => 'list' ), 'stores' => $stores ) ) ), implode( ' ', $this->new_problems() ) );
	}

	public function test_named_stores_keep_their_records_apart_under_the_features_scope(): void {
		$this->notes_with_named_stores();
		$this->assertTrue( Stores::for( 'notes', 'drafts' )->put( self::record( 1, array( 'topics' => array( 'garden' ) ) ) ) );
		$this->assertTrue( Stores::for( 'notes', 'log' )->put( self::record( 0, array( 'action' => 'switch-on' ) ) ) );
		$scope = \AIWithMe\Features::switch_key( 'notes' );
		$rows  = Aiwm_Memory_Store::$rows[ Aiwm_Memory_Store::class ];
		$this->assertCount( 1, $rows[ $scope . '/drafts' ] );
		$this->assertCount( 1, $rows[ $scope . '/log' ] );
		$this->assertSame( 0, Stores::for( 'notes' )->count( array() ), "the feature's own store holds neither" );
		$this->assertWPError( Stores::for( 'notes', 'log' )->put( self::record( 0, array( 'topics' => array( 'x' ) ) ) ), "a named store checks its own fields, not the feature's" );
		$this->assertWPError( Stores::for( 'notes', 'nowhere' )->count( array() ), 'an undeclared name has no store' );
		$ids = array_column( \AIWithMe\Features::all(), 'id' );
		$this->assertSame( array( 'notes' ), array_values( array_diff( $ids, \AIWithMe\Features::RESERVED_IDS ) ), 'one feature, so one switch and one consent line' );
	}

	public function test_owner_0_is_refused_everywhere_but_a_site_owned_named_store(): void {
		$this->notes_with_named_stores();
		$own    = Stores::for( 'notes' );
		$drafts = Stores::for( 'notes', 'drafts' );
		$log    = Stores::for( 'notes', 'log' );
		foreach ( array( 'own' => $own, 'drafts' => $drafts ) as $label => $store ) {
			$refused = $store->put( self::record( 0 ) );
			$this->assertWPError( $refused, "owner 0 in the {$label} store" );
			$this->assertSame( 'owner is not a user id', $refused->get_error_message() );
			$this->assertSame( 1, $store->import( array( self::record( 0 ) ) )['refused'], "owner 0 imported into the {$label} store" );
			$this->assertSame( 0, $store->count( array() ) );
		}
		$this->assertTrue( $log->put( self::record( 0 ) ) );
		$this->assertTrue( $log->put( self::record( 3 ) ), 'a site-owned store takes a user id too' );
		$this->assertWPError( $log->put( self::record( -1 ) ), 'a negative owner is never the site' );
		$this->assertSame( 0, $log->import( array( self::record( 0 ) ) )['refused'] );
		$this->assertSame( 3, $log->count( array() ) );
	}

	public function test_a_site_owned_store_stays_in_cores_tables_whatever_store_the_site_chose(): void {
		$this->notes_with_named_stores();
		$this->assertTrue( Stores::choose( 'notes', 'post_type' ) );
		Stores::for( 'notes', 'log' )->put( self::record( 0 ) );
		Stores::for( 'notes', 'drafts' )->put( self::record( 1 ) );
		$scope = \AIWithMe\Features::switch_key( 'notes' );
		$this->assertCount( 1, Aiwm_Memory_Store::$rows[ Aiwm_Memory_Store::class ][ $scope . '/log' ] );
		$this->assertCount( 1, Aiwm_Memory_Store::$rows[ Aiwm_Other_Memory_Store::class ][ $scope . '/drafts' ], 'a store owned by people follows the choice' );
		$this->assertArrayNotHasKey( $scope . '/log', Aiwm_Memory_Store::$rows[ Aiwm_Other_Memory_Store::class ] );
	}

	public function test_a_store_is_not_chosen_while_a_named_store_owned_by_people_holds_records(): void {
		$this->notes_with_named_stores();
		Stores::for( 'notes', 'log' )->put( self::record( 0 ) );
		$this->assertTrue( Stores::choose( 'notes', 'post_type' ), "the site-owned store's records never move, so they do not block a choice" );
		Stores::for( 'notes', 'drafts' )->put( self::record( 1 ) );
		$this->assertWPError( Stores::choose( 'notes', 'tables' ) );
		$this->assertSame( 'post_type', Stores::active( 'notes' ) );
	}

	public function test_named_stores_that_break_the_rules_are_refused(): void {
		$fields = array( 'fields' => array( 'action' => 'string' ) );
		$cases  = array(
			'contract 2'      => array( 'contract' => 2, 'store' => array( 'a' => 'string' ), 'stores' => array( 'log' => $fields ) ),
			'no own store'    => array( 'stores' => array( 'log' => $fields ) ),
			'a list'          => array( 'store' => array( 'a' => 'string' ), 'stores' => array( $fields ) ),
			'too many'        => array( 'store' => array( 'a' => 'string' ), 'stores' => array_fill_keys( array( 'a', 'b', 'c', 'd', 'e' ), $fields ) ),
			'bad name'        => array( 'store' => array( 'a' => 'string' ), 'stores' => array( 'Log/x' => $fields ) ),
			'site not a bool' => array( 'store' => array( 'a' => 'string' ), 'stores' => array( 'log' => $fields + array( 'site' => 1 ) ) ),
			'unknown key'     => array( 'store' => array( 'a' => 'string' ), 'stores' => array( 'log' => $fields + array( 'owner' => 0 ) ) ),
			'owner as field'  => array( 'store' => array( 'a' => 'string' ), 'stores' => array( 'log' => array( 'fields' => array( 'owner' => 'int' ) ) ) ),
			'no fields'       => array( 'store' => array( 'a' => 'string' ), 'stores' => array( 'log' => array( 'site' => true ) ) ),
		);
		foreach ( $cases as $label => $more ) {
			$this->assertFalse( $this->add_feature( self::addon_feature( $more ) ), $label );
			$this->restore_registry();
		}
	}

	public function test_a_named_scope_can_be_purged_after_uninstall(): void {
		$scope = Stores::scope( WP_PLUGIN_DIR . '/gone/gone.php', 'notes', 'log' );
		$this->assertSame( 'gone/gone.php|notes/log', $scope );
		( new Aiwm_Memory_Store( $scope, array(), false ) )->put( self::record( 0 ) );
		$this->assertSame( 1, Stores::purge( $scope ) );
		$this->assertWPError( Stores::purge( 'gone/gone.php|notes/' ) );
		$this->assertWPError( Stores::purge( 'gone/gone.php|notes/log/more' ) );
	}

	/** Runs the registration action afresh, inside plugins_loaded, with one callback on it. */
	private function register_with( callable $callback ): void {
		global $wp_current_filter;
		$this->snapshot_registry();
		self::activate_plugin( 'example-addon' );
		self::stores( 'providers_fired', false );
		add_action( Stores::PROVIDER_ACTION, $callback );
		$wp_current_filter[] = 'plugins_loaded';
		try {
			Stores::register_providers();
		} finally {
			array_pop( $wp_current_filter );
			remove_action( Stores::PROVIDER_ACTION, $callback );
		}
	}

	/** Adds a provider from the example add-on's own file, whose slug is its folder. */
	private static function add( string $name, string $provider = Aiwm_Other_Memory_Store::class ): bool {
		return aiwm_test_example_addon_add_provider( $name, $provider );
	}

	public function test_a_provider_registers_under_its_own_plugins_slug(): void {
		$added = null;
		$this->register_with(
			static function () use ( &$added ) {
				$added = self::add( 'aiwm-test-example-addon/post_type' );
			}
		);
		$this->assertTrue( $added );
		$this->assertSame( 0, Stores::purge( 'a/a.php|notes', 'aiwm-test-example-addon/post_type' ) );
		$this->assertSame( array(), $this->new_problems() );
	}

	public function test_another_plugins_or_cores_name_is_refused_with_a_notice(): void {
		$results = array();
		$this->register_with(
			static function () use ( &$results ) {
				$results['squat']  = self::add( 'ai-with-me-store-posts/post_type' );
				$results['core']   = self::add( 'ai-with-me/post_type' );
				$results['bare']   = self::add( 'post_type' );
				$results['tables'] = self::add( 'tables' );
				$results['direct'] = Stores::add_provider( 'aiwm-test-example-addon/direct', Aiwm_Other_Memory_Store::class );
			}
		);
		$this->assertSame( array_fill_keys( array( 'squat', 'core', 'bare', 'tables', 'direct' ), false ), $results, 'direct: no plugin file made the call' );
		$this->assertCount( 5, $this->new_problems() );
		$this->assertStringContainsString( 'ai-with-me-store-posts/post_type', $this->new_problems()[0] );
	}

	public function test_a_taken_name_an_abstract_or_a_non_provider_class_is_refused(): void {
		$results = array();
		$this->register_with(
			static function () use ( &$results ) {
				$results['twice']    = self::add( 'aiwm-test-example-addon/x' ) && self::add( 'aiwm-test-example-addon/x', Aiwm_Memory_Store::class );
				$results['abstract'] = self::add( 'aiwm-test-example-addon/abstract', Aiwm_Abstract_Memory_Store::class );
				$results['not']      = self::add( 'aiwm-test-example-addon/not', stdClass::class );
			}
		);
		$this->assertSame( array( 'twice' => false, 'abstract' => false, 'not' => false ), $results );
		$this->assertCount( 3, $this->new_problems() );
	}

	public function test_registration_runs_only_once_and_only_on_plugins_loaded(): void {
		global $wp_current_filter;
		$calls = 0;
		$count = static function () use ( &$calls ) {
			++$calls;
		};
		add_action( Stores::PROVIDER_ACTION, $count );
		self::stores( 'providers_fired', false );
		Stores::register_providers();
		$this->assertSame( 0, $calls, 'outside plugins_loaded' );
		$wp_current_filter[] = 'plugins_loaded';
		Stores::register_providers();
		Stores::register_providers();
		array_pop( $wp_current_filter );
		remove_action( Stores::PROVIDER_ACTION, $count );
		$this->assertSame( 1, $calls );
		$this->snapshot_registry();
		self::activate_plugin( 'example-addon' );
		$this->assertFalse( self::add( 'aiwm-test-example-addon/late' ), 'after the action' );
		$this->assertCount( 1, $this->new_problems() );
	}

	public function test_a_chosen_provider_that_is_gone_gives_an_error_not_data(): void {
		$this->notes_with_store();
		Stores::for( 'notes' )->put( self::record( 1 ) );
		update_option( Stores::OPTION, array( \AIWithMe\Features::switch_key( 'notes' ) => 'acme-posts/post_type' ) );
		$this->assertWPError( Stores::for( 'notes' )->query( array(), 10 ) );
		$this->assertWPError( Stores::for( 'notes' )->count( array() ) );
	}

	public function test_deleting_a_user_logs_records_left_in_a_store_that_is_not_active(): void {
		$this->notes_with_store();
		update_option( Stores::OPTION, array( \AIWithMe\Features::switch_key( 'notes' ) => 'acme-posts/post_type' ) );
		$logged = array();
		set_error_handler( // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler
			static function ( $level, $message ) use ( &$logged ) {
				$logged[] = $message;
				return true;
			},
			E_USER_WARNING
		);
		try {
			Stores::purge_owner( 42 );
		} finally {
			restore_error_handler();
		}
		$this->assertCount( 1, $logged );
		$this->assertMatchesRegularExpression( '#user 42.*the acme-posts/post_type store: its plugin is not active, so they were left$#', $logged[0] );
	}

	public function test_a_store_is_chosen_only_while_the_feature_holds_no_records(): void {
		$this->notes_with_store();
		$this->assertTrue( Stores::choose( 'notes', 'post_type' ) );
		$this->assertSame( 'post_type', Stores::active( 'notes' ) );
		$this->assertTrue( Stores::choose( 'notes', 'post_type' ), 'choosing it again changes nothing' );
		Stores::for( 'notes' )->put( self::record( 1 ) );
		$refused = Stores::choose( 'notes', 'tables' );
		$this->assertWPError( $refused );
		$this->assertSame( 'aiwm_store_choose', $refused->get_error_code() );
		$this->assertSame( 'post_type', Stores::active( 'notes' ) );
	}

	public function test_choose_refuses_an_unknown_provider_or_feature_and_a_store_that_cannot_answer(): void {
		$this->notes_with_store();
		$this->assertWPError( Stores::choose( 'notes', 'acme/gone' ) );
		$this->assertWPError( Stores::choose( 'nothing', 'post_type' ) );
		update_option( Stores::OPTION, array( \AIWithMe\Features::switch_key( 'notes' ) => 'acme/gone' ) );
		$this->assertWPError( Stores::choose( 'notes', 'tables' ), 'records may be in the store that is gone' );
		$this->assertSame( 'acme/gone', Stores::active( 'notes' ) );
	}

	public function test_a_choice_that_cannot_be_saved_is_an_error(): void {
		$this->notes_with_store();
		add_filter( 'pre_update_option_' . Stores::OPTION, static fn( $value, $old ) => $old, 10, 2 );
		$this->assertWPError( Stores::choose( 'notes', 'post_type' ) );
		remove_all_filters( 'pre_update_option_' . Stores::OPTION );
		$this->assertSame( 'tables', Stores::active( 'notes' ) );
	}

	/**
	 * A request such as admin-ajax can need a feature before anything else ran the abilities registry.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_a_feature_is_found_before_the_abilities_registry_has_run(): void {
		$fired = new ReflectionProperty( \AIWithMe\Features::class, 'fired' );
		$fired->setAccessible( true );
		$this->assertFalse( $fired->getValue(), 'this request has not touched the registry' );
		self::activate_plugin( 'example-addon' );
		add_action( 'aiwm_register_features', static fn() => aiwm_test_example_addon_register( self::addon_feature( array( 'store' => array( 'topics' => 'list' ) ) ) ) );
		$this->assertSame( 0, Stores::for( 'notes' )->count( array() ) );
	}

	public function test_with_no_provider_purge_is_an_error_not_zero(): void {
		self::stores( 'providers', array() );
		$this->assertWPError( Stores::purge( 'a/a.php|notes' ) );
		$this->assertWPError( Stores::for( 'notes' )->put( self::record( 1 ) ), 'nothing can be written, so a deleted user has nothing to purge' );
	}

	public function test_a_provider_that_fails_on_user_delete_is_logged(): void {
		self::stores( 'providers', array( 'tables' => Aiwm_Failing_Store::class ) );
		$warnings = array();
		set_error_handler( // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler
			static function ( int $no, string $message ) use ( &$warnings ) {
				$warnings[] = $message;
				return true;
			},
			E_USER_WARNING
		);
		try {
			Stores::purge_owner( 1 );
		} finally {
			restore_error_handler();
		}
		$this->assertCount( 1, $warnings );
		$this->assertStringContainsString( 'The store did not answer', $warnings[0] );
	}
}
