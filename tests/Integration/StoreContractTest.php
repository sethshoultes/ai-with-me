<?php
/**
 * The store contract, written once and run against each provider (TablesStoreTest, and Task 5's post type).
 *
 * @package AIWithMe
 */

use AIWithMe\Schema;
use AIWithMe\Store\Checked;
use AIWithMe\Store\Provider;
use AIWithMe\Store\Record;
use AIWithMe\Store\Store;

abstract class StoreContractTest extends WP_UnitTestCase {

	protected const FIELDS = array(
		'topics' => 'list',
		'shared' => 'bool',
		'about'  => 'int',
		'source' => 'string',
	);

	/** @return class-string<Provider> */
	abstract protected function provider(): string;

	private int $clock = 0;

	public function set_up(): void {
		parent::set_up();
		Schema::install();
	}

	protected function store( string $scope = 'acme/acme.php|notes' ): Store {
		$class = $this->provider();
		return new Checked( new $class( $scope, self::FIELDS, false ), self::FIELDS );
	}

	/** A record whose updated time is later than the last one made. */
	protected function record( int $owner = 1, array $fields = array(), string $body = 'a note' ): Record {
		$t = gmdate( 'Y-m-d H:i:s', 1700000000 + ( ++$this->clock ) );
		return new Record( wp_generate_uuid4(), $owner, $fields, $body, $t, $t );
	}

	private static function ids( iterable $records ): array {
		return array_map( static fn( $r ) => $r->id, is_array( $records ) ? $records : iterator_to_array( $records, false ) );
	}

	/** Sixteen fields (contract 4): every one round-trips, and the sixteenth filters. */
	public function test_a_sixteen_field_record_round_trips_and_its_last_field_filters(): void {
		$fields = array();
		foreach ( range( 1, 16 ) as $i ) {
			$fields[ "f{$i}" ] = 16 === $i ? 'string' : ( 0 === $i % 3 ? 'int' : ( 0 === $i % 5 ? 'bool' : 'string' ) );
		}
		$class  = $this->provider();
		$store  = new Checked( new $class( 'acme/acme.php|wide', $fields, false ), $fields );
		$values = array();
		foreach ( $fields as $name => $type ) {
			$values[ $name ] = 'int' === $type ? 7 : ( 'bool' === $type ? true : "value of {$name}" );
		}
		$r = $this->record( 1, $values );
		$this->assertTrue( $store->put( $r ) );
		$this->assertSame( $values, $store->get( $r->id )->fields );
		$this->assertSame( array( $r->id ), self::ids( $store->query( array( 'f16' => 'value of f16' ), 10 ) ) );
		$this->assertSame( array(), self::ids( $store->query( array( 'f16' => 'something else' ), 10 ) ) );
	}

	public function test_put_get_round_trip_is_byte_exact(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'contributor' ) ) );
		$body = "<script>alert(1)</script> C:\\path\\to a < b \"quoted\" 'single' é 漢字\n  indented";
		$r    = $this->record( 7, array( 'topics' => array( 'garden', 'plans' ), 'shared' => false, 'about' => 3, 'source' => 'Claude' ), $body );
		$this->assertTrue( $this->store()->put( $r ) );
		$this->assertEquals( $r, $this->store()->get( $r->id ) );
		$this->assertNull( $this->store()->get( wp_generate_uuid4() ) );
	}

	public function test_put_again_replaces_body_and_fields(): void {
		$r = $this->record( 1, array( 'topics' => array( 'old' ) ), 'first' );
		$this->store()->put( $r );
		$this->store()->put( new Record( $r->id, 1, array( 'topics' => array( 'new' ) ), 'second', $r->created, $r->updated ) );
		$this->assertSame( 'second', $this->store()->get( $r->id )->body );
		$this->assertSame( array(), $this->store()->query( array( 'topics' => 'old' ), 10 ) );
		$this->assertSame( array( $r->id ), self::ids( $this->store()->query( array( 'topics' => 'new' ), 10 ) ) );
	}

	public function test_query_by_equal_any_text_not_and_or(): void {
		$a = $this->record( 1, array( 'topics' => array( 'garden' ), 'shared' => false, 'about' => 3 ), 'Tomatoes in the north bed' );
		$b = $this->record( 2, array( 'topics' => array( 'travel', 'plans' ), 'shared' => true ), 'Book the ferry' );
		$c = $this->record( 2, array( 'topics' => array( 'garden' ) ), 'Order seeds' );
		foreach ( array( $a, $b, $c ) as $r ) {
			$this->store()->put( $r );
		}
		$q = fn( array $w ) => self::ids( $this->store()->query( $w, 10 ) );
		$this->assertEqualSets( array( $a->id, $c->id ), $q( array( 'topics' => 'garden' ) ) );
		$this->assertEqualSets( array( $a->id, $b->id ), array_merge( $q( array( 'topics' => array( 'any' => array( 'plans', 'nothing' ) ), 'owner' => 2 ) ), $q( array( 'about' => 3 ) ) ) );
		$this->assertSame( array( $a->id ), $q( array( 'text' => 'north TOMATOES' ) ) );
		$this->assertSame( array(), $q( array( 'text' => 'tomatoes ferry' ) ) );
		$this->assertSame( array( $b->id ), $q( array( 'shared' => true ) ) );
		$this->assertEqualSets( array( $a->id, $c->id ), $q( array( 'not' => array( 'shared' => true ) ) ), 'a missing field is not true' );
		$this->assertEqualSets( array( $a->id, $b->id ), $q( array( 'or' => array( array( 'owner' => 1 ), array( 'shared' => true ) ) ) ) );
		$this->assertSame( array( $c->id ), $q( array( 'owner' => 2, 'not' => array( 'shared' => true ) ) ) );
	}

	public function test_fields_match_exactly_and_text_ignores_case_but_not_accents(): void {
		$r = $this->record( 1, array( 'topics' => array( 'Work' ), 'source' => 'Café' ), 'Le CAFÉ ouvre tôt' );
		$this->store()->put( $r );
		$q = fn( array $w ) => self::ids( $this->store()->query( $w, 10 ) );
		$this->assertSame( array( $r->id ), $q( array( 'topics' => 'Work' ) ) );
		$this->assertSame( array(), $q( array( 'topics' => 'work' ) ) );
		$this->assertSame( array(), $q( array( 'source' => 'Cafe' ) ) );
		$this->assertSame( array( $r->id ), $q( array( 'text' => 'café TÔT' ) ) );
		$this->assertSame( array(), $q( array( 'text' => 'cafe' ) ) );
	}

	public function test_query_is_newest_first_and_limited(): void {
		$made = array();
		foreach ( range( 1, 5 ) as $i ) {
			$made[] = $this->record();
			$this->store()->put( end( $made ) );
		}
		$this->assertSame( array( $made[4]->id, $made[3]->id ), self::ids( $this->store()->query( array(), 2 ) ) );
	}

	public function test_text_query_escapes_like_wildcards(): void {
		$pct   = $this->record( 1, array(), 'up 50% today' );
		$plain = $this->record( 1, array(), 'up 500 today' );
		$under = $this->record( 1, array(), 'a_b' );
		$other = $this->record( 1, array(), 'axb' );
		foreach ( array( $pct, $plain, $under, $other ) as $r ) {
			$this->store()->put( $r );
		}
		$this->assertSame( array( $pct->id ), self::ids( $this->store()->query( array( 'text' => '50%' ), 10 ) ) );
		$this->assertSame( array( $under->id ), self::ids( $this->store()->query( array( 'text' => 'a_b' ), 10 ) ) );
	}

	public function test_delete_removes_record_and_its_field_rows(): void {
		$r = $this->record( 1, array( 'topics' => array( 'garden' ) ) );
		$this->store()->put( $r );
		$this->assertTrue( $this->store()->delete( $r->id ) );
		$this->assertNull( $this->store()->get( $r->id ) );
		$this->assertSame( array(), $this->store()->query( array( 'topics' => 'garden' ), 10 ) );
		$this->assertFalse( $this->store()->delete( $r->id ) );
	}

	public function test_count_matches_query(): void {
		foreach ( range( 1, 3 ) as $i ) {
			$this->store()->put( $this->record( $i % 2, array( 'topics' => array( 't' ) ) ) );
		}
		foreach ( array( array(), array( 'owner' => 1 ), array( 'topics' => 't' ), array( 'owner' => 9 ) ) as $w ) {
			$this->assertSame( count( $this->store()->query( $w, 100 ) ), $this->store()->count( $w ) );
		}
	}

	public function test_export_yields_every_record_once_and_import_skips_present_ids(): void {
		$made = array( $this->record( 1 ), $this->record( 2 ), $this->record( 3 ) );
		foreach ( $made as $r ) {
			$this->store()->put( $r );
		}
		$this->assertEqualSets( self::ids( $made ), self::ids( $this->store()->export() ) );
		$this->assertSame( array( 'added' => 0, 'skipped' => 3, 'refused' => 0 ), $this->store()->import( $made ) );
		$copy = $this->store( 'acme/acme.php|copy' );
		$this->assertSame( array( 'added' => 3, 'skipped' => 0, 'refused' => 0 ), $copy->import( $made ) );
		$this->assertEquals( $made[1], $copy->get( $made[1]->id ) );
	}

	public function test_scope_holds_in_every_method(): void {
		$r = $this->record( 1, array( 'topics' => array( 'x' ) ) );
		$this->store()->put( $r );
		$other = $this->store( 'other/other.php|notes' );
		$this->assertNull( $other->get( $r->id ) );
		$this->assertSame( array(), $other->query( array(), 10 ) );
		$this->assertSame( 0, $other->count( array( 'topics' => 'x' ) ) );
		$this->assertFalse( $other->delete( $r->id ) );
		$this->assertSame( array(), self::ids( $other->export() ) );
		$this->assertNotNull( $this->store()->get( $r->id ) );
	}

	public function test_an_id_with_a_trailing_newline_is_refused_everywhere(): void {
		$r   = $this->record();
		$bad = $r->id . "\n";
		$this->assertWPError( $this->store()->put( new Record( $bad, 1, array(), 'x', $r->created, $r->updated ) ) );
		$this->assertSame( array( 'added' => 0, 'skipped' => 0, 'refused' => 1 ), $this->store()->import( array( new Record( $bad, 1, array(), 'x', $r->created, $r->updated ) ) ) );
		$this->store()->put( $r );
		$this->assertNull( $this->store()->get( $bad ) );
		$this->assertFalse( $this->store()->delete( $bad ) );
		$this->assertNotNull( $this->store()->get( $r->id ) );
	}

	public function test_scopes_differing_only_in_case_are_separate(): void {
		$r = $this->record();
		$this->store( 'Acme/acme.php|notes' )->put( $r );
		$this->assertNull( $this->store( 'acme/acme.php|notes' )->get( $r->id ) );
		$this->assertSame( 0, $this->store( 'acme/acme.php|notes' )->count( array() ) );
	}

	public function test_more_than_ten_words_and_impossible_dates_are_refused(): void {
		$this->assertWPError( $this->store()->query( array( 'text' => 'a b c d e f g h i j k' ), 10 ) );
		$this->assertIsArray( $this->store()->query( array( 'text' => 'a b c d e f g h i j' ), 10 ) );
		foreach ( array( '2026-02-30 00:00:00', '2026-13-01 00:00:00', '2026-01-01 24:00:00' ) as $bad ) {
			$this->assertWPError( $this->store()->put( new Record( wp_generate_uuid4(), 1, array(), 'x', $bad, $bad ) ), $bad );
		}
	}

	public function test_purge_scope_and_purge_owner(): void {
		$class = $this->provider();
		$this->store()->put( $this->record( 1 ) );
		$this->store()->put( $this->record( 2 ) );
		$this->store( 'other/other.php|notes' )->put( $this->record( 1 ) );
		$this->assertSame( 2, $class::purge_owner( 1 ) );
		$this->assertSame( 1, $this->store()->count( array() ) );
		$this->assertSame( 1, $class::purge_scope( 'acme/acme.php|notes' ) );
		$this->assertSame( 0, $this->store()->count( array() ) );
	}

	public function test_a_database_fault_is_an_error_not_an_empty_answer(): void {
		$this->store()->put( $this->record( 1 ) );
		$this->break_storage();
		$this->assertWPError( $this->store()->query( array(), 10 ) );
		$this->assertWPError( $this->store()->count( array() ) );
		$this->assertWPError( $this->store()->get( wp_generate_uuid4() ) );
		$this->assertWPError( $this->store()->put( $this->record( 1 ) ) );
	}

	/** Makes the provider's storage unreadable for the rest of the test. */
	abstract protected function break_storage(): void;
}
