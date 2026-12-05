<?php
/**
 * The store contract against the site's own tables.
 *
 * @package AIWithMe
 */

use AIWithMe\Store\TablesStore;

require_once __DIR__ . '/StoreContractTest.php';

class TablesStoreTest extends StoreContractTest {

	protected function provider(): string {
		return TablesStore::class;
	}

	protected function break_storage(): void {
		global $wpdb;
		$wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', TablesStore::records() ) );
	}

	public function tear_down(): void {
		$GLOBALS['wpdb']->suppress_errors( false );
		self::page( 500 );
		parent::tear_down();
	}

	private static function page( int $size ): void {
		( new ReflectionProperty( TablesStore::class, 'page' ) )->setValue( null, $size );
	}

	public function test_export_streams_past_one_page_in_order(): void {
		self::page( 2 );
		$made = array();
		foreach ( range( 1, 5 ) as $i ) {
			$made[] = $this->record();
			$this->store()->put( end( $made ) );
		}
		$this->assertSame( array_map( static fn( $r ) => $r->id, $made ), array_map( static fn( $r ) => $r->id, iterator_to_array( $this->store()->export(), false ) ) );
	}

	public function test_a_false_from_wpdb_with_no_error_is_a_fault_for_every_read(): void {
		$this->store()->put( $this->record( 1, array( 'topics' => array( 't' ) ) ) );
		$real = $GLOBALS['wpdb'];
		// A failed reconnect: query() answers false and leaves last_error empty.
		$down = new class() extends wpdb {
			public function __construct() {} // phpcs:ignore Generic.CodeAnalysis.UselessOverridingMethod.Found -- no connection.
			public function take( wpdb $from ): void {
				foreach ( get_object_vars( $from ) as $k => $v ) {
					$this->$k = $v;
				}
			}
			public function query( $query ) {
				$this->last_error  = '';
				$this->last_result = array();
				return false;
			}
		};
		$down->take( $real );
		$GLOBALS['wpdb'] = $down;
		try {
			$this->assertWPError( $this->store()->get( wp_generate_uuid4() ) );
			$this->assertWPError( $this->store()->query( array( 'topics' => 't' ), 10 ) );
			$this->assertWPError( $this->store()->count( array() ) );
			$this->assertWPError( $this->store()->put( $this->record() ) );
			$threw = false;
			try {
				iterator_to_array( $this->store()->export() );
			} catch ( \AIWithMe\Store\StoreFault $e ) {
				$threw = true;
			}
			$this->assertTrue( $threw, 'export ended early without a fault' );
		} finally {
			$GLOBALS['wpdb'] = $real;
		}
	}

	public function test_field_rows_left_by_a_racing_put_never_match(): void {
		global $wpdb;
		$r = $this->record( 1, array( 'shared' => false ) );
		$this->store()->put( $r );
		// What a put that lost a race leaves: its own rows, under a rev the record does not carry.
		$wpdb->insert(
			TablesStore::values(),
			array(
				'scope'     => 'acme/acme.php|notes',
				'record_id' => $r->id,
				'rev'       => str_repeat( 'f', 32 ),
				'name'      => 'shared',
				'value'     => '1',
			)
		); // phpcs:ignore WordPress.DB
		$this->assertSame( array(), $this->store()->query( array( 'shared' => true ), 10 ) );
		$this->assertCount( 1, $this->store()->query( array( 'shared' => false ), 10 ) );
	}

	public function test_a_fault_part_way_through_an_export_throws(): void {
		self::page( 1 );
		$this->store()->put( $this->record() );
		$this->store()->put( $this->record() );
		$seen = 0;
		$this->expectException( \AIWithMe\Store\StoreFault::class );
		foreach ( $this->store()->export() as $r ) {
			++$seen;
			$this->break_storage();
		}
	}
}
