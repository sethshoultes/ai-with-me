<?php
/**
 * Add image ability.
 *
 * @package AIWithMe
 */

use AIWithMe\Abilities\Media;

class MediaTest extends WP_UnitTestCase {

	private int $author;

	private int $http_calls = 0;

	public function set_up(): void {
		parent::set_up();
		$this->author = self::factory()->user->create( array( 'role' => 'author' ) );
		wp_set_current_user( $this->author );
		$this->http_calls = 0;
		add_filter(
			'pre_http_request',
			function () {
				++$this->http_calls;
				return new WP_Error( 'blocked', 'no network in tests' );
			}
		);
	}

	private function add( array $input ) {
		return wp_get_ability( 'ai-with-me/add-image' )->execute( $input );
	}

	private static function fixture( string $name ): string {
		return (string) file_get_contents( __DIR__ . '/../fixtures/' . $name ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
	}

	private function b64( string $name, string $filename = 'x.png', array $more = array() ): array {
		return array(
			'data_base64' => base64_encode( self::fixture( $name ) ),
			'filename'    => $filename,
		) + $more;
	}

	private function draft(): int {
		return self::factory()->post->create(
			array(
				'post_status' => 'draft',
				'post_author' => $this->author,
			)
		);
	}

	public function test_base64_png_uploads_with_explicit_author(): void {
		$r = $this->add( $this->b64( 'pixel.png', 'Pixel.png', array( 'alt' => 'A pixel' ) ) );
		$this->assertNotWPError( $r );
		$this->assertSame( 'image/png', $r['mime'] );
		$this->assertSame( 'A pixel', $r['alt'] );
		$this->assertFalse( $r['featured'] );
		$this->assertArrayNotHasKey( 'post', $r );
		$this->assertSame( 'attachment', get_post_type( $r['id'] ) );
		$this->assertSame( $this->author, (int) get_post( $r['id'] )->post_author );
		$this->assertSame( wp_get_attachment_url( $r['id'] ), $r['url'] );
	}

	public function test_base64_over_10_mb_is_refused_before_decoding(): void {
		$r = $this->add(
			array(
				'data_base64' => str_repeat( 'A', (int) ceil( Media::MAX_BYTES * 4 / 3 ) + 8 ),
				'filename'    => 'big.png',
			)
		);
		$this->assertWPError( $r );
		$this->assertSame( 'file_too_large', $r->get_error_code() );
	}

	public function test_invalid_base64_is_an_input_error(): void {
		$r = $this->add(
			array(
				'data_base64' => '!!!not base64!!!',
				'filename'    => 'x.png',
			)
		);
		$this->assertWPError( $r );
		$this->assertSame( 'invalid_input', $r->get_error_code() );
	}

	public function test_bytes_that_are_not_an_image_are_refused_whatever_the_name(): void {
		$r = $this->add( $this->b64( 'not-an-image.txt', 'cat.png' ) );
		$this->assertWPError( $r );
		$this->assertSame( 'invalid_file_type', $r->get_error_code() );
	}

	public function test_filename_is_rebuilt_from_the_sniffed_type(): void {
		$r    = $this->add( $this->b64( 'pixel.png', 'a.php' ) );
		$this->assertNotWPError( $r );
		$path = get_attached_file( $r['id'] );
		$this->assertStringEndsWith( '.png', $path );
		$this->assertStringNotContainsString( '.php', $path );

		$r2 = $this->add( $this->b64( 'pixel.gif', '../../evil.png' ) );
		$this->assertNotWPError( $r2 );
		$this->assertStringEndsWith( '.gif', get_attached_file( $r2['id'] ) );
		$this->assertMatchesRegularExpression( '/^evil(-\d+)?\.gif$/', basename( get_attached_file( $r2['id'] ) ) );
	}

	public function test_svg_is_refused(): void {
		$svg = '<svg xmlns="http://www.w3.org/2000/svg" width="1" height="1"><script>alert(1)</script></svg>';
		$r   = $this->add(
			array(
				'data_base64' => base64_encode( $svg ),
				'filename'    => 'x.svg',
			)
		);
		$this->assertWPError( $r );
		$this->assertSame( 'invalid_file_type', $r->get_error_code() );
	}

	public function test_huge_pixel_dimensions_are_refused(): void {
		$r = $this->add( $this->b64( 'huge-dimensions.png' ) );
		$this->assertWPError( $r );
		$this->assertSame( 'file_too_large', $r->get_error_code() );
	}

	public function test_gps_exif_is_stripped(): void {
		$this->assertStringContainsString( "Exif\0\0", self::fixture( 'gps.jpg' ), 'the fixture must carry EXIF' );
		$r = $this->add( $this->b64( 'gps.jpg', 'photo.jpg' ) );
		$this->assertNotWPError( $r );
		$this->assertSame( 'image/jpeg', $r['mime'] );
		$stored = (string) file_get_contents( get_attached_file( $r['id'] ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$this->assertStringNotContainsString( 'Exif', $stored );
		if ( function_exists( 'exif_read_data' ) ) {
			$exif = @exif_read_data( get_attached_file( $r['id'] ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			$this->assertArrayNotHasKey( 'GPSLatitude', is_array( $exif ) ? $exif : array() );
		}
	}

	/** @dataProvider tagged_images */
	public function test_metadata_is_stripped_from_every_type( string $fixture, string $mime, string $marker ): void {
		$this->assertStringContainsString( $marker, self::fixture( $fixture ), 'the fixture must carry the metadata' );
		$r = $this->add( $this->b64( $fixture, 'photo.' . $fixture ) );
		$this->assertNotWPError( $r );
		$this->assertSame( $mime, $r['mime'] );
		$stored = (string) file_get_contents( get_attached_file( $r['id'] ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$this->assertFalse( str_contains( $stored, $marker ) );
		$this->assertFalse( str_contains( $stored, '48.8584' ) );
		$this->assertFalse( str_contains( $stored, "MM\0*" ), 'no TIFF header survives' );
		$this->assertSame( $mime, wp_get_image_mime( get_attached_file( $r['id'] ) ), 'still the same kind of image' );
	}

	public static function tagged_images(): array {
		return array(
			'png eXIf and tEXt' => array( 'exif.png', 'image/png', 'eXIf' ),
			'webp EXIF'         => array( 'exif.webp', 'image/webp', 'EXIF' ),
			'gif comment'       => array( 'comment.gif', 'image/gif', 'GPS' ),
			'png private chunk' => array( 'exif.png', 'image/png', 'SECRETPNG' ),
			'webp unknown chunk' => array( 'exif.webp', 'image/webp', 'SECRETWEBP' ),
		);
	}

	public function test_alt_is_plain_text(): void {
		$r = $this->add( $this->b64( 'pixel.png', 'x.png', array( 'alt' => "  <b>Bold</b> <script>x()</script>\nline " ) ) );
		$this->assertNotWPError( $r );
		$this->assertStringNotContainsString( '<', $r['alt'] );
		$this->assertStringNotContainsString( "\n", $r['alt'] );
		$this->assertSame( $r['alt'], get_post_meta( $r['id'], '_wp_attachment_image_alt', true ) );
	}

	public function test_featured_on_draft_sets_thumbnail(): void {
		$id = $this->draft();
		$r  = $this->add( $this->b64( 'pixel.png', 'x.png', array( 'post_id' => $id, 'featured' => true ) ) );
		$this->assertNotWPError( $r );
		$this->assertTrue( $r['featured'] );
		$this->assertSame( $r['id'], (int) get_post_thumbnail_id( $id ) );
		$this->assertSame( $id, (int) get_post( $r['id'] )->post_parent );
		$this->assertSame( $id, $r['post']['id'] );
		$this->assertSame( $r['id'], $r['post']['featured_image'] );
	}

	public function test_image_attached_to_a_draft_without_featured_is_not_the_thumbnail(): void {
		$id = $this->draft();
		$r  = $this->add( $this->b64( 'pixel.png', 'x.png', array( 'post_id' => $id ) ) );
		$this->assertNotWPError( $r );
		$this->assertFalse( $r['featured'] );
		$this->assertSame( 0, (int) get_post_thumbnail_id( $id ) );
		$this->assertSame( $id, (int) get_post( $r['id'] )->post_parent );
	}

	public function test_image_attached_to_live_post_is_refused(): void {
		$id    = self::factory()->post->create(
			array(
				'post_status' => 'publish',
				'post_author' => $this->author,
			)
		);
		$count = (int) wp_count_posts( 'attachment' )->inherit;
		foreach ( array( false, true ) as $featured ) {
			$r = $this->add( array( 'url' => 'https://example.com/x.png', 'post_id' => $id, 'featured' => $featured ) );
			$this->assertWPError( $r );
			$this->assertSame( 'edit_in_wordpress', $r->get_error_code() );
		}
		$r = $this->add( $this->b64( 'pixel.png', 'x.png', array( 'post_id' => $id ) ) );
		$this->assertSame( 'edit_in_wordpress', $r->get_error_code() );
		$this->assertSame( $count, (int) wp_count_posts( 'attachment' )->inherit );
		$this->assertSame( 0, $this->http_calls );
	}

	public function test_both_url_and_base64_is_an_input_error(): void {
		$r = $this->add( $this->b64( 'pixel.png', 'x.png', array( 'url' => 'https://example.com/x.png' ) ) );
		$this->assertWPError( $r );
		$this->assertSame( 'invalid_input', $r->get_error_code() );
		foreach ( array( array(), array( 'data_base64' => 'AAAA' ), array( 'filename' => 'x.png' ) ) as $input ) {
			$this->assertSame( 'invalid_input', $this->add( $input )->get_error_code() );
		}
		$this->assertSame( 0, $this->http_calls );
	}

	public function test_featured_needs_a_post(): void {
		$r = $this->add( $this->b64( 'pixel.png', 'x.png', array( 'featured' => true ) ) );
		$this->assertWPError( $r );
		$this->assertSame( 'invalid_input', $r->get_error_code() );
	}

	public function test_a_link_is_fetched_and_a_failed_fetch_adds_nothing(): void {
		$count = (int) wp_count_posts( 'attachment' )->inherit;
		$r     = $this->add( array( 'url' => 'https://example.com/x.png' ) );
		$this->assertWPError( $r );
		$this->assertSame( $count, (int) wp_count_posts( 'attachment' )->inherit );
		$this->assertSame( 'fetch_failed', $this->add( array( 'url' => 'http://example.com/x.png' ) )->get_error_code() );
	}

	public function test_needs_upload_files(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'contributor' ) ) );
		$this->assertFalse( wp_get_ability( 'ai-with-me/add-image' )->check_permissions( $this->b64( 'pixel.png' ) ) === true );
	}

	public function test_cannot_edit_another_authors_draft(): void {
		$other = self::factory()->post->create(
			array(
				'post_status' => 'draft',
				'post_author' => self::factory()->user->create( array( 'role' => 'author' ) ),
			)
		);
		$count = (int) wp_count_posts( 'attachment' )->inherit;
		$r     = $this->add( $this->b64( 'pixel.png', 'x.png', array( 'post_id' => $other ) ) );
		$this->assertWPError( $r );
		$this->assertSame( 'not_found', $r->get_error_code() );
		$this->assertSame( $count, (int) wp_count_posts( 'attachment' )->inherit );
	}

	public function test_a_post_published_mid_call_does_not_get_the_featured_image(): void {
		$id   = $this->draft();
		$hook = static function () use ( $id ) {
			wp_update_post(
				array(
					'ID'          => $id,
					'post_status' => 'publish',
				)
			);
		};
		add_action( 'add_attachment', $hook );
		$r = $this->add( $this->b64( 'pixel.png', 'x.png', array( 'post_id' => $id, 'featured' => true ) ) );
		remove_action( 'add_attachment', $hook );
		$this->assertWPError( $r );
		$this->assertSame( 'edit_in_wordpress', $r->get_error_code() );
		$this->assertSame( 0, (int) get_post_thumbnail_id( $id ) );
	}

	public function test_an_unreadable_size_is_not_reported_as_too_large(): void {
		// A PNG signature and nothing else sniffs as a PNG but has no size.
		$r = $this->add(
			array(
				'data_base64' => base64_encode( "\x89PNG\r\n\x1a\n" . str_repeat( "\0", 16 ) ),
				'filename'    => 'x.png',
			)
		);
		$this->assertWPError( $r );
		$this->assertNotSame( 'file_too_large', $r->get_error_code() );
	}
}
