<?php
/**
 * Markdown to block markup tests.
 *
 * @package AIWithMe
 */

use AIWithMe\Blocks\EmptyMarkdown;
use AIWithMe\Blocks\Markdown;
use AIWithMe\Blocks\MarkdownTooComplex;
use PHPUnit\Framework\TestCase;

class MarkdownTest extends TestCase {

	/** WordPress's block delimiter grammar, as in its block parser. */
	private const DELIMITER = '~<!--\s+(?P<closer>/)?wp:(?P<namespace>[a-z][a-z0-9_-]*/)?(?P<name>[a-z][a-z0-9_-]*)\s+(?P<attrs>\{(?:(?:[^}]+|}+(?=})|(?!}\s+/?-->).)*)?\}\s+)?(?P<void>/)?-->~s';

	private function assert_balanced( string $markup ): void {
		$stack = array();
		preg_match_all( self::DELIMITER, $markup, $found, PREG_SET_ORDER );
		foreach ( $found as $d ) {
			if ( ! empty( $d['void'] ) ) {
				continue;
			}
			if ( ! empty( $d['closer'] ) ) {
				$this->assertNotEmpty( $stack, "closer for {$d['name']} with no open block" );
				$this->assertSame( array_pop( $stack ), $d['name'], "closer for {$d['name']} does not match" );
			} else {
				$stack[] = $d['name'];
			}
		}
		$this->assertSame( array(), $stack, 'unclosed blocks' );
	}

	private function delimiter_count( string $markup ): int {
		return (int) preg_match_all( self::DELIMITER, $markup );
	}

	public function test_paragraph(): void {
		$this->assertSame( "<!-- wp:paragraph -->\n<p>Hello there.</p>\n<!-- /wp:paragraph -->", Markdown::to_blocks( 'Hello there.' ) );
	}

	public function test_soft_wrapped_lines_join_into_one_paragraph(): void {
		$this->assertSame(
			"<!-- wp:paragraph -->\n<p>First half and second half.</p>\n<!-- /wp:paragraph -->",
			Markdown::to_blocks( "First half\nand second half." )
		);
	}

	public function test_heading_levels(): void {
		$this->assertSame( "<!-- wp:heading -->\n<h2 class=\"wp-block-heading\">Two</h2>\n<!-- /wp:heading -->", Markdown::to_blocks( '## Two' ) );
		$this->assertSame(
			"<!-- wp:heading {\"level\":3} -->\n<h3 class=\"wp-block-heading\">Three</h3>\n<!-- /wp:heading -->",
			Markdown::to_blocks( '### Three' )
		);
		$this->assertSame(
			"<!-- wp:heading {\"level\":6} -->\n<h6 class=\"wp-block-heading\">Six</h6>\n<!-- /wp:heading -->",
			Markdown::to_blocks( '###### Six' )
		);
		$this->assertStringContainsString( '{"level":1}', Markdown::to_blocks( '# One' ) );
	}

	public function test_unordered_list(): void {
		$this->assertSame(
			"<!-- wp:list -->\n"
			. "<ul class=\"wp-block-list\"><!-- wp:list-item -->\n<li>Apples</li>\n<!-- /wp:list-item -->\n\n"
			. "<!-- wp:list-item -->\n<li>Pears</li>\n<!-- /wp:list-item --></ul>\n"
			. '<!-- /wp:list -->',
			Markdown::to_blocks( "*   Apples\n*   Pears" )
		);
	}

	public function test_ordered_list(): void {
		$this->assertSame(
			"<!-- wp:list {\"ordered\":true} -->\n"
			. "<ol class=\"wp-block-list\"><!-- wp:list-item -->\n<li>Mix</li>\n<!-- /wp:list-item -->\n\n"
			. "<!-- wp:list-item -->\n<li>Bake</li>\n<!-- /wp:list-item --></ol>\n"
			. '<!-- /wp:list -->',
			Markdown::to_blocks( "1.  Mix\n2.  Bake" )
		);
	}

	public function test_ordered_list_not_starting_at_one_keeps_its_numbering(): void {
		$markup = Markdown::to_blocks( "7. Seventh\n8. Eighth" );
		$this->assertStringContainsString( '<!-- wp:list {"ordered":true,"start":7} -->', $markup );
		$this->assertStringContainsString( '<ol start="7" class="wp-block-list">', $markup );
	}

	public function test_nested_list_is_an_inner_block_inside_its_parent_list_item(): void {
		$markup = Markdown::to_blocks( "*   Outer\n    *   Inner" );
		$this->assertSame(
			"<!-- wp:list -->\n"
			. "<ul class=\"wp-block-list\"><!-- wp:list-item -->\n"
			. "<li>Outer<!-- wp:list -->\n"
			. "<ul class=\"wp-block-list\"><!-- wp:list-item -->\n<li>Inner</li>\n<!-- /wp:list-item --></ul>\n"
			. "<!-- /wp:list --></li>\n"
			. "<!-- /wp:list-item --></ul>\n"
			. '<!-- /wp:list -->',
			$markup
		);
		$this->assert_balanced( $markup );
	}

	public function test_blockquote_wraps_paragraph_inner_blocks(): void {
		$this->assertSame(
			"<!-- wp:quote -->\n"
			. "<blockquote class=\"wp-block-quote\"><!-- wp:paragraph -->\n<p>Said aloud.</p>\n<!-- /wp:paragraph --></blockquote>\n"
			. '<!-- /wp:quote -->',
			Markdown::to_blocks( '> Said aloud.' )
		);
	}

	public function test_code_block_drops_its_language_and_escapes_shortcodes(): void {
		$this->assertSame(
			"<!-- wp:code -->\n<pre class=\"wp-block-code\"><code>\$n = &#91;3] &lt; 9;</code></pre>\n<!-- /wp:code -->",
			Markdown::to_blocks( "```php\n\$n = [3] < 9;\n```" )
		);
	}

	public function test_a_shorter_fence_inside_a_longer_one_is_content_not_a_boundary(): void {
		$markup = Markdown::to_blocks( "````\n```js\nlet a = 2;\n```\n````" );
		$this->assertSame( 1, substr_count( $markup, '<!-- wp:code -->' ) );
		$this->assertStringContainsString( "<code>```js\nlet a = 2;\n```</code>", $markup );
		$this->assert_balanced( $markup );
	}

	public function test_an_unclosed_fence_runs_to_the_end(): void {
		$markup = Markdown::to_blocks( "```\nopen ended" );
		$this->assertStringContainsString( '<code>open ended</code>', $markup );
		$this->assert_balanced( $markup );
	}

	public function test_a_url_alone_on_a_code_line_is_not_auto_embeddable(): void {
		$this->assertStringContainsString( '<code>https:&#47;&#47;example.com/clip</code>', Markdown::to_blocks( "```\nhttps://example.com/clip\n```" ) );
	}

	public function test_thematic_break(): void {
		$this->assertSame(
			"<!-- wp:separator -->\n<hr class=\"wp-block-separator has-alpha-channel-opacity\"/>\n<!-- /wp:separator -->",
			Markdown::to_blocks( '---' )
		);
	}

	public function test_inline_formatting(): void {
		$this->assertSame(
			"<!-- wp:paragraph -->\n"
			. '<p><strong>Strong</strong>, <em>slanted</em>, <code>mono</code>, and a <a href="https://example.com/p?x=1&amp;y=2">pointer</a>.</p>'
			. "\n<!-- /wp:paragraph -->",
			Markdown::to_blocks( '**Strong**, *slanted*, `mono`, and a [pointer](https://example.com/p?x=1&y=2).' )
		);
	}

	public function test_an_inline_code_span_cannot_execute_a_shortcode(): void {
		$markup = Markdown::to_blocks( 'Type `[gallery ids="4,5"]` to show it.' );
		$this->assertStringContainsString( '<code>&#91;gallery ids=&quot;4,5&quot;]</code>', $markup );
		$this->assertStringNotContainsString( '<code>[', $markup );
	}

	public function test_a_shortcode_in_a_paragraph_is_neutralised(): void {
		$this->assertSame(
			"<!-- wp:paragraph -->\n<p>Show &#91;gallery id=1] here.</p>\n<!-- /wp:paragraph -->",
			Markdown::to_blocks( 'Show [gallery id=1] here.' )
		);
	}

	public function test_a_shortcode_in_a_link_href_is_neutralised(): void {
		$markup = Markdown::to_blocks( 'See [pics](https://example.com/x?a=[gallery]) now.' );
		$this->assertStringContainsString( '<a href="https://example.com/x?a=&#91;gallery]">pics</a>', $markup );
		$this->assertStringNotContainsString( 'href="https://example.com/x?a=[', $markup );
	}

	public function test_a_shortcode_in_an_image_src_is_neutralised(): void {
		$markup = Markdown::to_blocks( '![pic](https://example.com/i.png?a=[gallery])' );
		$this->assertStringContainsString( 'src="https://example.com/i.png?a=&#91;gallery]"', $markup );
		$this->assertStringNotContainsString( 'src="https://example.com/i.png?a=[', $markup );
	}

	public function test_a_simulated_regex_failure_on_unmatched_stars_falls_back_to_escaped_prose(): void {
		// A tiny backtrack budget without JIT makes the inline scan fail the way a long run does on a real host.
		$jit   = ini_get( 'pcre.jit' );
		$limit = ini_get( 'pcre.backtrack_limit' );
		ini_set( 'pcre.jit', '0' );
		ini_set( 'pcre.backtrack_limit', '1000' );
		try {
			foreach ( array( '*a ', '**a ' ) as $unit ) {
				$run    = rtrim( str_repeat( $unit, (int) ( 20000 / strlen( $unit ) ) ) );
				$markup = Markdown::to_blocks( $run );
				$this->assertSame( "<!-- wp:paragraph -->\n<p>{$run}</p>\n<!-- /wp:paragraph -->", $markup );
			}
		} finally {
			ini_set( 'pcre.jit', (string) $jit );
			ini_set( 'pcre.backtrack_limit', (string) $limit );
		}
	}

	public function test_a_shortcode_in_a_heading_is_neutralised(): void {
		$this->assertSame(
			"<!-- wp:heading -->\n<h2 class=\"wp-block-heading\">Pics &#91;gallery id=1]</h2>\n<!-- /wp:heading -->",
			Markdown::to_blocks( '## Pics [gallery id=1]' )
		);
	}

	public function test_a_shortcode_in_link_text_is_neutralised_and_the_link_still_parses(): void {
		$this->assertSame(
			"<!-- wp:paragraph -->\n<p><a href=\"https://example.com/x\">the &#91;gallery id=1</a></p>\n<!-- /wp:paragraph -->",
			Markdown::to_blocks( '[the [gallery id=1](https://example.com/x)' )
		);
	}

	public function test_a_bracket_before_a_digit_or_dash_is_escaped_and_a_spaced_one_is_not(): void {
		$this->assertSame(
			"<!-- wp:paragraph -->\n<p>Note &#91;2] &#91;-x] and [ 3 ].</p>\n<!-- /wp:paragraph -->",
			Markdown::to_blocks( 'Note [2] [-x] and [ 3 ].' )
		);
	}

	public function test_a_twenty_thousand_level_quote_throws_instead_of_exhausting_memory(): void {
		$this->expectException( MarkdownTooComplex::class );
		Markdown::to_blocks( str_repeat( '>', 20000 ) . ' deep' );
	}

	public function test_a_quote_at_the_depth_cap_still_converts(): void {
		$markup = Markdown::to_blocks( str_repeat( '>', Markdown::MAX_DEPTH ) . ' deep' );
		$this->assertSame( Markdown::MAX_DEPTH, substr_count( $markup, '<!-- wp:quote -->' ) );
		$this->assert_balanced( $markup );
		$this->expectException( MarkdownTooComplex::class );
		Markdown::to_blocks( str_repeat( '>', Markdown::MAX_DEPTH + 1 ) . ' deep' );
	}

	public function test_a_list_nested_past_the_cap_throws(): void {
		$lines = array();
		for ( $d = 0; $d <= Markdown::MAX_DEPTH; $d++ ) {
			$lines[] = str_repeat( '    ', $d ) . '* item';
		}
		$this->expectException( MarkdownTooComplex::class );
		Markdown::to_blocks( implode( "\n", $lines ) );
	}

	public function test_input_over_the_length_cap_throws(): void {
		$this->expectException( MarkdownTooComplex::class );
		Markdown::to_blocks( str_repeat( 'a', Markdown::MAX_BYTES + 1 ) );
	}

	/** The refusal messages, exactly: escaping them for Plugin Check must not change them. */
	public function test_refusal_messages_are_exact(): void {
		$cases = array(
			'Markdown is longer than ' . Markdown::MAX_BYTES . ' bytes.'     => str_repeat( 'a', Markdown::MAX_BYTES + 1 ),
			'Markdown is nested deeper than ' . Markdown::MAX_DEPTH . ' levels.' => str_repeat( '>', Markdown::MAX_DEPTH + 1 ) . ' deep',
			'Markdown produced no blocks.'                                     => "\n\n",
		);
		foreach ( $cases as $message => $input ) {
			try {
				Markdown::to_blocks( $input );
				$this->fail( 'Expected a refusal: ' . $message );
			} catch ( MarkdownTooComplex | EmptyMarkdown $e ) {
				$this->assertSame( $message, $e->getMessage() );
			}
		}
	}

	public function test_depth_resets_after_a_refusal(): void {
		try {
			Markdown::to_blocks( str_repeat( '>', 50 ) . ' x' );
		} catch ( MarkdownTooComplex $e ) {
			$this->assertStringContainsString( 'nested deeper', $e->getMessage() );
		}
		$this->assertStringContainsString( 'wp:quote', Markdown::to_blocks( '> fine' ) );
	}

	public function test_a_bracket_in_ordinary_prose_is_left_alone(): void {
		$this->assertStringContainsString( '<p>See [ 2 ] for details.</p>', Markdown::to_blocks( 'See [ 2 ] for details.' ) );
	}

	public function test_underscores_inside_a_word_are_not_emphasis(): void {
		$markup = Markdown::to_blocks( 'Use the snake_case_name here.' );
		$this->assertStringNotContainsString( '<em>', $markup );
		$this->assertStringContainsString( 'snake_case_name', $markup );
	}

	public function test_unsafe_link_scheme_renders_as_text_not_a_link(): void {
		$markup = Markdown::to_blocks( 'Press [this](javascript:alert(1)) once.' );
		$this->assertStringNotContainsString( 'javascript:', $markup );
		$this->assertStringNotContainsString( '<a ', $markup );
		$this->assertStringContainsString( '<p>Press this once.</p>', $markup );
	}

	/**
	 * @return array<string,array{0:string}>
	 */
	public static function unsafe_links(): array {
		return array(
			'javascript'               => array( 'javascript:alert(1)' ),
			'data'                     => array( 'data:text/html,hi' ),
			'protocol relative'        => array( '//other.example.net/x' ),
			'slash backslash'          => array( '/\\other.example.net/x' ),
			'backslash slash'          => array( '\\/other.example.net/x' ),
			'double backslash'         => array( '\\\\other.example.net/x' ),
			'single leading backslash' => array( '\\other.example.net/x' ),
		);
	}

	/** @dataProvider unsafe_links */
	public function test_unsafe_link_target_renders_as_text_not_a_link( string $target ): void {
		$markup = Markdown::to_blocks( "Go to [there]({$target})." );
		$this->assertStringNotContainsString( '<a ', $markup );
		$this->assertStringNotContainsString( 'other.example.net', $markup );
		$this->assertStringContainsString( '<p>Go to there.</p>', $markup );
	}

	public function test_a_genuine_relative_link_still_becomes_a_link(): void {
		$this->assertStringContainsString( '<a href="/account/login">this</a>', Markdown::to_blocks( 'Visit [this](/account/login).' ) );
	}

	public function test_literal_block_delimiter_in_text_cannot_forge_a_boundary(): void {
		$markup = Markdown::to_blocks( 'Type <!-- wp:paragraph --><p>extra</p><!-- /wp:paragraph --> to add one.' );
		$this->assertSame(
			"<!-- wp:paragraph -->\n"
			. '<p>Type &lt;!-- wp:paragraph --&gt;&lt;p&gt;extra&lt;/p&gt;&lt;!-- /wp:paragraph --&gt; to add one.</p>'
			. "\n<!-- /wp:paragraph -->",
			$markup
		);
		$this->assertSame( 2, $this->delimiter_count( $markup ) );
		$this->assert_balanced( $markup );
	}

	public function test_closing_delimiter_alone_cannot_close_an_enclosing_block(): void {
		$markup = Markdown::to_blocks( '> She typed <!-- /wp:quote --> and paused.' );
		$this->assert_balanced( $markup );
		$this->assertSame( 1, substr_count( $markup, '<!-- /wp:quote -->' ) );
	}

	public function test_an_unhandled_construct_degrades_to_a_paragraph_rather_than_raising(): void {
		$markup = Markdown::to_blocks( "| Size | Cost |\n| --- | --- |\n| Small | \$4 |" );
		$this->assert_balanced( $markup );
		$this->assertStringNotContainsString( 'wp:table', $markup );
		$this->assertStringContainsString( '<p>| Size | Cost |', $markup );
		$this->assertStringContainsString( '$4', $markup );
	}

	public function test_raw_html_in_the_body_is_escaped_into_a_paragraph(): void {
		$markup = Markdown::to_blocks( '<div class="box"><script>alert(2)</script></div>' );
		$this->assertStringNotContainsString( '<div', $markup );
		$this->assertStringNotContainsString( '<script', $markup );
		$this->assertStringContainsString( '&lt;script&gt;alert(2)&lt;/script&gt;', $markup );
	}

	public function test_image_alone_on_its_line_is_an_image_block(): void {
		$this->assertSame(
			"<!-- wp:image -->\n<figure class=\"wp-block-image\"><img src=\"https://example.com/a.png\" alt=\"A chart\"/></figure>\n<!-- /wp:image -->",
			Markdown::to_blocks( '![A chart](https://example.com/a.png)' )
		);
	}

	public function test_image_alt_and_src_are_escaped(): void {
		$markup = Markdown::to_blocks( '![a "b" <c>](https://example.com/a.png?x=1&y=2)' );
		$this->assertStringContainsString( 'src="https://example.com/a.png?x=1&amp;y=2" alt="a &quot;b&quot; &lt;c&gt;"', $markup );
	}

	/**
	 * @return array<string,array{0:string}>
	 */
	public static function text_only_images(): array {
		return array(
			'http source'       => array( '![A chart](http://example.com/a.png)' ),
			'javascript source' => array( '![A chart](javascript:alert(1))' ),
			'data source'       => array( '![A chart](data:image/png;base64,AAAA)' ),
			'relative source'   => array( '![A chart](/img/a.png)' ),
			'protocol relative' => array( '![A chart](//other.example.net/a.png)' ),
		);
	}

	/** @dataProvider text_only_images */
	public function test_image_with_unsafe_or_non_https_src_stays_text( string $image ): void {
		$markup = Markdown::to_blocks( $image );
		$this->assertStringNotContainsString( 'wp:image', $markup );
		$this->assertStringNotContainsString( '<img', $markup );
		$this->assertStringNotContainsString( '<a ', $markup );
		$this->assertStringContainsString( '<p>' . str_replace( '![', '!&#91;', htmlspecialchars( $image, ENT_QUOTES ) ) . '</p>', $markup );
	}

	public function test_inline_image_inside_a_sentence_stays_text(): void {
		$markup = Markdown::to_blocks( 'Look at ![A chart](https://example.com/a.png) closely.' );
		$this->assertStringNotContainsString( 'wp:image', $markup );
		$this->assertStringNotContainsString( '<img', $markup );
		$this->assertStringContainsString( '<p>Look at !&#91;A chart](https://example.com/a.png) closely.</p>', $markup );
	}

	public function test_conversion_is_deterministic(): void {
		$body  = "## Title\n\nSome **bold** text.\n\n*   One\n*   Two\n    *   Three\n\n> Quoted\n\n```js\nlet a = 1;\n```\n\n---\n";
		$first = Markdown::to_blocks( $body );
		for ( $i = 0; $i < 5; $i++ ) {
			$this->assertSame( $first, Markdown::to_blocks( $body ) );
		}
	}

	/**
	 * @return array<string,array{0:string}>
	 */
	public static function empty_inputs(): array {
		return array(
			'empty'            => array( '' ),
			'spaces'           => array( '   ' ),
			'newlines and tab' => array( "\n\n\t\n" ),
			'crlf'             => array( "\r\n\r\n" ),
			'empty quote'      => array( ">\n>\n" ),
		);
	}

	/** @dataProvider empty_inputs */
	public function test_empty_or_syntax_only_input_raises( string $body ): void {
		$this->expectException( EmptyMarkdown::class );
		Markdown::to_blocks( $body );
	}

	public function test_the_exception_is_an_invalid_argument_exception(): void {
		$this->assertInstanceOf( \InvalidArgumentException::class, new EmptyMarkdown() );
	}

	public function test_a_hash_inside_heading_text_survives_the_closing_sequence_rule(): void {
		$this->assertStringContainsString( '<h3 class="wp-block-heading">F# basics</h3>', Markdown::to_blocks( '### F# basics' ) );
		$this->assertStringContainsString( '<h3 class="wp-block-heading">Name</h3>', Markdown::to_blocks( '### Name ###' ) );
	}

	public function test_a_bare_hash_is_text_not_an_empty_heading(): void {
		$this->assertSame( "<!-- wp:paragraph -->\n<p>##</p>\n<!-- /wp:paragraph -->", Markdown::to_blocks( '##' ) );
	}

	public function test_a_setext_underline_of_dashes_becomes_a_separator(): void {
		$markup = Markdown::to_blocks( "Title\n---" );
		$this->assertStringContainsString( '<p>Title</p>', $markup );
		$this->assertStringContainsString( 'wp:separator', $markup );
	}

	public function test_a_whole_document_stays_well_formed(): void {
		$markup = Markdown::to_blocks( (string) file_get_contents( __DIR__ . '/../fixtures/whole-document.md' ) );
		$this->assert_balanced( $markup );
		foreach ( array( 'heading', 'paragraph', 'list', 'list-item', 'quote', 'code', 'separator', 'image' ) as $name ) {
			$this->assertMatchesRegularExpression( "~<!-- wp:{$name}( \{[^>]*\})? -->~", $markup, $name );
		}
		$this->assertStringNotContainsString( '<script', $markup );
	}

	public function test_attribute_serialization_mirrors_wordpress(): void {
		$serialized = Markdown::serialize_attributes( array( 'note' => 'a--b <c> & "d" \\e' ) );
		$this->assertSame( '{"note":"a\u002d\u002db \u003cc\u003e \u0026 \u0022d\u0022 \u005ce"}', $serialized );
		foreach ( array( '--', '<', '>', '&' ) as $forbidden ) {
			$this->assertStringNotContainsString( $forbidden, $serialized );
		}
	}

	public function test_output_round_trips_through_core_parser(): void {
		$markup = Markdown::to_blocks( (string) file_get_contents( __DIR__ . '/../fixtures/whole-document.md' ) );
		// The parser reports the blank lines between blocks as unnamed filler.
		$parsed = parse_blocks( $markup );
		$blocks = array_values(
			array_filter(
				$parsed,
				static fn( array $b ): bool => null !== $b['blockName'] || '' !== trim( $b['innerHTML'] )
			)
		);
		$names  = array_column( $blocks, 'blockName' );
		$this->assertNotContains( null, $names, 'no freeform (classic) block' );
		$this->assertSame(
			array( 'core/heading', 'core/paragraph', 'core/heading', 'core/list', 'core/quote', 'core/code', 'core/separator', 'core/image', 'core/paragraph' ),
			$names
		);
		$this->assertSame( 1, $blocks[0]['attrs']['level'] );
		$this->assertSame( 'core/list-item', $blocks[3]['innerBlocks'][1]['blockName'] );
		$this->assertSame( 'core/list', $blocks[3]['innerBlocks'][1]['innerBlocks'][0]['blockName'] );
		$this->assertSame( serialize_blocks( $parsed ), $markup );
	}

	/** @dataProvider addresses_with_a_colon */
	public function test_an_address_with_a_colon_is_saved_as_it_was_meant( string $sent, string $saved ): void {
		$markup = wp_kses_post( Markdown::to_blocks( "[a]($sent)" ) );
		$this->assertStringContainsString( '<a href="' . $saved . '">a</a>', $markup );
	}

	public static function addresses_with_a_colon(): array {
		return array(
			'a time'             => array( '/search?time=10:30', '/search?time=10%3A30' ),
			'an address in one'  => array( '/a?u=https://x.example', '/a?u=https%3A//x.example' ),
			'as a code'          => array( '/a?u=https&colon;//x.example', '/a?u=https%3A//x.example' ),
			'a double code'      => array( '/a?u=https&amp;colon;//x.example', '/a?u=https%3A//x.example' ),
			'one with a number'  => array( '/a?u=https&amp;#58;//x.example', '/a?u=https%3A//x.example' ),
			'a short one'        => array( '/a?u=https&amp;#x03a//x.example', '/a?u=https%3A//x.example' ),
			'a highlighted word' => array( '/?p=5#:~:text=pricing', '/?p=5#:~:text=pricing' ),
			'a page in a folder' => array( 'blog/?t=10:30&u=https://x.example', 'blog/?t=10:30&amp;u=https://x.example' ),
			'two of them'        => array( 'page/a:b:c', 'page/a%3Ab%3Ac' ),
			'an anchor'          => array( '#note:1', '#note%3A1' ),
			'a full address'     => array( 'https://example.com:8080/a?t=10:30', 'https://example.com:8080/a?t=10:30' ),
			'in capitals'        => array( 'HTTPS://example.com/a?t=10:30', 'https://example.com/a?t=10:30' ),
			'an email'           => array( 'mailto:me@example.com?subject=Re:you', 'mailto:me@example.com?subject=Re:you' ),
			'nothing to change'  => array( '/a?b=c#d', '/a?b=c#d' ),
		);
	}

	/** @dataProvider character_codes */
	public function test_a_character_code_outside_code_is_its_character( string $markdown, string $html ): void {
		$markup = Markdown::to_blocks( $markdown );
		$this->assertStringContainsString( $html, $markup );
		$this->assert_balanced( $markup );
		$this->assertSame( 2, $this->delimiter_count( $markup ), 'One block, opened and closed.' );
	}

	public static function character_codes(): array {
		return array(
			'what get-post returns'    => array( 'Tom &amp; Ann&#039;s shop &#091;open late].', '<p>Tom &amp; Ann&#039;s shop &#91;open late].</p>' ),
			'the same, typed'          => array( "Tom & Ann's shop [open late].", '<p>Tom &amp; Ann&#039;s shop &#91;open late].</p>' ),
			'hex and named'            => array( 'Caf&#xE9; &copy; &quot;Tom&quot;', '<p>Café © &quot;Tom&quot;</p>' ),
			'once only'                => array( 'Type &amp;lt; here', '<p>Type &amp;lt; here</p>' ),
			'unknown or unfinished'    => array( 'A &bogus; &copy B &#0; & C', '<p>A &amp;bogus; &amp;copy B &amp;#0; &amp; C</p>' ),
			'a tag stays text'         => array( 'x &lt;script&gt;y', '<p>x &lt;script&gt;y</p>' ),
			'a block stays text'       => array( 'x &lt;!-- wp:html --&gt;', '<p>x &lt;!-- wp:html --&gt;</p>' ),
			'a shortcode stays text'   => array( 'x &#91;gallery]', '<p>x &#91;gallery]</p>' ),
			'not a list or a heading'  => array( '&#45; one', '<p>- one</p>' ),
			'not bold'                 => array( '&#42;&#42;one&#42;&#42;', '<p>**one**</p>' ),
			'not a link'               => array( '&#91;a](https://example.com)', '<p>&#91;a](https://example.com)</p>' ),
			'inside bold and a link'   => array( '**a &amp; b**, [c &amp; d](https://example.com)', '<strong>a &amp; b</strong>, <a href="https://example.com">c &amp; d</a>' ),
			'in a heading'             => array( '## Q &amp; A', '<h2 class="wp-block-heading">Q &amp; A</h2>' ),
			'in a web address'         => array( '[a](https://example.com/?x=1&amp;y=2)', '<a href="https://example.com/?x=1&amp;y=2">a</a>' ),
			'in an image'              => array( '![a &amp; b](https://example.com/i.png?x=1&amp;y=2)', 'src="https://example.com/i.png?x=1&amp;y=2" alt="a &amp; b"' ),
			'code is as typed'         => array( 'Write `&amp;`', '<p>Write <code>&amp;amp;</code></p>' ),
			'a code block is as typed' => array( "```\n&amp;\n```", '<code>&amp;amp;</code>' ),
			'a letter like an s'       => array( "[a](http\u{17F}://evil.example/x)", '<p>a</p>' ),
			'a hidden bad address'     => array( '[a](javascript&#58;alert)', '<p>a</p>' ),
			'one more'                 => array( '[a](&#106;avascript&colon;alert)', '<p>a</p>' ),
			'one split by a line'      => array( '[a](java&#10;script&#58;alert)', '<p>a</p>' ),
			'one split by a tab'       => array( '[a](/&Tab;/evil.example)', '<p>a</p>' ),
			'another site, hidden'     => array( '[a](&#47;/evil.example)', '<p>a</p>' ),
			'a shortcode in two parts' => array( '&#91;[gallery id=1](javascript:x)]', '<p>&#91;gallery id=1]</p>' ),
			'one with no address'      => array( 'x &#91;[gallery]()]', '<p>x &#91;gallery]</p>' ),
			'one after bold'           => array( '**a &#91;**[gallery]()]', '<strong>a &#91;</strong>gallery]' ),
			'a spacer'                 => array( '&nbsp;', "<p>\u{a0}</p>" ),
			'an indent'                => array( '&nbsp;&nbsp;In', "<p>\u{a0}\u{a0}In</p>" ),
			'out of the attribute'     => array( '[a](https://example.com/&quot;onclick=x)', 'href="https://example.com/&quot;onclick=x"' ),
		);
	}

	/**
	 * The markup with only spelling kses may change between WordPress versions made uniform: a void element's closing
	 * slash, the order of a tag's attributes, and zero padding in numeric entities. 7.1's kses writes `<hr />`, `&#039;`
	 * and `&#091;`; 7.2's, rewritten on the HTML API, writes `<hr>`, `&#39;` and sorts attributes. Anything else, such as
	 * a dropped attribute or tag or changed text, still differs.
	 */
	private static function same_html( string $html ): string {
		$html = (string) preg_replace( '~&#0+(\d+);~', '&#$1;', $html );
		return (string) preg_replace_callback(
			'~<([a-z][a-z0-9]*)((?:\s+[a-z-]+="[^"]*")*)\s*/?>~',
			static function ( array $m ): string {
				preg_match_all( '~[a-z-]+="[^"]*"~', $m[2], $attrs );
				sort( $attrs[0] );
				return '<' . $m[1] . ( array() === $attrs[0] ? '' : ' ' . implode( ' ', $attrs[0] ) ) . '>';
			},
			$html
		);
	}

	public function test_markdown_output_survives_wp_kses_post_unchanged(): void {
		$markup = Markdown::to_blocks( (string) file_get_contents( __DIR__ . '/../fixtures/whole-document.md' ) );
		$this->assertSame( self::same_html( $markup ), self::same_html( wp_kses_post( $markup ) ) );
	}

	public function test_a_second_document_with_awkward_characters_survives_wp_kses_post(): void {
		$markup = Markdown::to_blocks(
			"5. Fifth step, it's here\n6. Sixth with [gallery id=1]\n\n"
			. "Read [more](https://example.com/p?a=1&b=2) now.\n\n"
			. "![if a < b](https://example.com/c.png)\n"
		);
		$this->assertStringContainsString( '<ol start="5"', $markup );
		$this->assertStringContainsString( '&#91;gallery', $markup );
		$this->assertStringContainsString( 'alt="if a &lt; b"', $markup );
		$this->assertSame( self::same_html( $markup ), self::same_html( wp_kses_post( $markup ) ) );
	}
}
