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
		$this->stores_before['providers'] = self::stores( 'providers' );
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

	public function test_more_than_eight_fields_is_refused(): void {
		$fields = array();
		foreach ( range( 1, 9 ) as $i ) {
			$fields[ "f{$i}" ] = 'string';
		}
		$this->assertFalse( $this->add_feature( self::addon_feature( array( 'store' => $fields ) ) ) );
		$this->assertStringContainsString( 'more than 8 fields', implode( ' ', $this->new_problems() ) );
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
