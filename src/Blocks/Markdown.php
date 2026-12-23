<?php
/**
 * Markdown to WordPress block markup.
 *
 * Pure and deterministic: a string in, a string out, no WordPress calls and no
 * I/O. The same Markdown always yields byte-identical markup, because a
 * malformed block delimiter is not a validation error, it is a post that
 * renders broken on a live site.
 *
 * Supported: paragraphs (soft-wrapped lines joined), ATX headings, bullet and
 * numbered lists (nested lists live inside the parent list item), blockquotes,
 * fenced code, thematic breaks, an https image alone on its line, and inline
 * bold, italic, code and links. Anything else degrades to a paragraph of
 * escaped text: the words survive, the post stays editable as blocks.
 *
 * Outside code, a character code such as `&amp;` is read as its character, as in CommonMark, once the inline marks are
 * found, so it can't become one. Then every piece of text is HTML-escaped: a literal tag or block delimiter shows as
 * visible text and cannot start or end a block. Link and image targets that are not http(s), mailto, relative or
 * fragment render as plain text.
 *
 * Deviations from CommonMark: setext headings are not recognised (a `---`
 * underline becomes a separator), fence info strings are dropped, reference
 * links are not resolved.
 *
 * @package AIWithMe
 */

namespace AIWithMe\Blocks;

defined( 'ABSPATH' ) || exit;

final class Markdown {

	private const HEADING        = '~^ {0,3}(#{1,6})[ \t]+(.*?)(?:[ \t]+#+)?[ \t]*$~u';
	private const FENCE          = '~^ {0,3}(`{3,}|\~{3,})[ \t]*(\S*)[ \t]*$~u';
	private const THEMATIC_BREAK = '~^ {0,3}([-*_])(?:[ \t]*\1){2,}[ \t]*$~u';
	private const QUOTE          = '~^ {0,3}>[ \t]?(.*)$~u';
	private const BULLET         = '~^([ \t]*)([-*+])[ \t]+(.*)$~u';
	private const ORDERED        = '~^([ \t]*)(\d{1,9})[.)][ \t]+(.*)$~u';
	private const IMAGE_LINE     = '~^!\[([^\]]*)\]\(([^)\s]*)(?:[ \t]+"[^"]*")?\)$~u';

	/**
	 * One pass, so the earliest alternative wins: code spans first (never
	 * re-parsed), then images (emitted as literal text so the link branch
	 * cannot claim the `[alt](url)` half), then links, bold, italic.
	 */
	private const INLINE = '~(?P<code>(?P<ticks>`+)(?P<code_body>.+?)(?P=ticks))'
		. '|(?P<image>!\[[^\]]*\]\([^)\s]*(?:[ \t]+"[^"]*")?\))'
		. '|(?P<link>\[(?P<link_text>[^\]]*)\]'
		. '\((?P<link_url>(?:[^()\s]|\([^()\s]*\))*)(?:[ \t]+"[^"]*")?\))'
		. '|(?P<strong_star>\*\*(?P<strong_star_body>\S(?:.*?\S)?)\*\*)'
		. '|(?P<strong_us>(?<![0-9A-Za-z])__(?P<strong_us_body>\S(?:.*?\S)?)__(?![0-9A-Za-z]))'
		. '|(?P<em_star>\*(?P<em_star_body>\S(?:.*?\S)?)\*)'
		. '|(?P<em_us>(?<![0-9A-Za-z])_(?P<em_us_body>\S(?:.*?\S)?)_(?![0-9A-Za-z]))~su';

	private const SAFE_URL      = '~^(?:https?:|mailto:|#|/|\./|\.\./|[^:/?#]*(?:[/?#]|$))~iD';
	private const ISOLATED_URL  = '~^(\s*https?:)//([^\s<>"]+\s*)$~mu';
	private const ATTR_ESCAPE   = '~\\\\\\\\|\\\\"|--|<|>|&~';
	private const ATTR_REPLACES = array(
		'\\\\' => '\\u005c',
		'\\"'  => '\\u0022',
		'--'   => '\\u002d\\u002d',
		'<'    => '\\u003c',
		'>'    => '\\u003e',
		'&'    => '\\u0026',
	);

	/** Input cap in bytes: far beyond any post, small enough that scanning stays cheap. */
	public const MAX_BYTES = 500000;

	/** Nesting cap for quotes and lists: each level re-scans a copy of its lines, so cost grows with depth. */
	public const MAX_DEPTH = 10;

	/** Current quote/list nesting while converting. */
	private static int $depth = 0;

	/**
	 * Convert Markdown to block markup.
	 *
	 * @param string $markdown Markdown source.
	 * @return string Block markup.
	 * @throws EmptyMarkdown When the input yields no blocks.
	 * @throws MarkdownTooComplex When the input is too long, too deeply nested, or not valid UTF-8.
	 */
	public static function to_blocks( string $markdown ): string {
		if ( strlen( $markdown ) > self::MAX_BYTES ) {
			throw new MarkdownTooComplex( esc_html( 'Markdown is longer than ' . self::MAX_BYTES . ' bytes.' ) );
		}
		$markdown    = self::clean_utf8( $markdown );
		self::$depth = 0;
		$lines       = explode( "\n", str_replace( array( "\r\n", "\r" ), "\n", $markdown ) );
		$blocks      = self::parse_blocks( $lines );
		if ( ! $blocks ) {
			throw new EmptyMarkdown( esc_html( 'Markdown produced no blocks.' ) );
		}
		return implode( "\n\n", $blocks );
	}

	/** Replace invalid UTF-8 so the unicode-mode patterns cannot fail on it. */
	private static function clean_utf8( string $text ): string {
		if ( function_exists( 'mb_convert_encoding' ) ) {
			return mb_convert_encoding( $text, 'UTF-8', 'UTF-8' );
		}
		if ( 1 === preg_match( '//u', $text ) ) {
			return $text;
		}
		$fixed = function_exists( 'iconv' ) ? iconv( 'UTF-8', 'UTF-8//IGNORE', $text ) : false;
		if ( false === $fixed ) {
			throw new MarkdownTooComplex( esc_html( 'Markdown is not valid UTF-8 and cannot be repaired.' ) );
		}
		return $fixed;
	}

	/**
	 * Encode block attributes the way WordPress's block serializer does, so
	 * nothing in a value can end or corrupt the delimiter comment.
	 *
	 * @param array<string,mixed> $attributes Attributes.
	 * @return string JSON.
	 */
	public static function serialize_attributes( array $attributes ): string {
		ksort( $attributes );
		$json = (string) json_encode( $attributes, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		return (string) preg_replace_callback(
			self::ATTR_ESCAPE,
			static fn( array $m ): string => self::ATTR_REPLACES[ $m[0] ],
			$json
		);
	}

	/**
	 * @param string[] $lines Source lines.
	 * @return string[] Serialized blocks.
	 */
	private static function parse_blocks( array $lines ): array {
		$blocks = array();
		$i      = 0;
		$count  = count( $lines );
		while ( $i < $count ) {
			$line = $lines[ $i ];
			if ( '' === self::strip( $line ) ) {
				++$i;
				continue;
			}

			if ( preg_match( self::FENCE, $line, $fence ) ) {
				list( $code, $i ) = self::take_code( $lines, $i, $fence[1] );
				$blocks[]         = $code;
				continue;
			}

			if ( preg_match( self::THEMATIC_BREAK, $line ) ) {
				$blocks[] = self::delimited( 'separator', null, '<hr class="wp-block-separator has-alpha-channel-opacity"/>' );
				++$i;
				continue;
			}

			if ( preg_match( self::HEADING, $line, $heading ) ) {
				$content = self::render_inline( $heading[2] );
				if ( '' !== $content ) {
					$level    = strlen( $heading[1] );
					$blocks[] = self::delimited(
						'heading',
						2 === $level ? null : array( 'level' => $level ),
						"<h{$level} class=\"wp-block-heading\">{$content}</h{$level}>"
					);
				}
				++$i;
				continue;
			}

			if ( preg_match( self::QUOTE, $line ) ) {
				list( $quote, $i ) = self::take_quote( $lines, $i );
				if ( null !== $quote ) {
					$blocks[] = $quote;
				}
				continue;
			}

			if ( null !== self::list_marker( $line ) ) {
				list( $listing, $i ) = self::take_list( $lines, $i, self::indent_width( $line ) );
				$blocks[]            = $listing;
				continue;
			}

			$image = self::image_block( $line );
			if ( null !== $image ) {
				$blocks[] = $image;
				++$i;
				continue;
			}

			list( $paragraph, $i ) = self::take_paragraph( $lines, $i );
			if ( null !== $paragraph ) {
				$blocks[] = $paragraph;
			}
		}
		return $blocks;
	}

	/** Leading-whitespace width, a tab counting to the next multiple of four. */
	private static function indent_width( string $line ): int {
		$width = 0;
		$len   = strlen( $line );
		for ( $k = 0; $k < $len; $k++ ) {
			if ( ' ' === $line[ $k ] ) {
				++$width;
			} elseif ( "\t" === $line[ $k ] ) {
				$width += 4 - ( $width % 4 );
			} else {
				break;
			}
		}
		return $width;
	}

	/**
	 * @return array{0:bool,1:int}|null [ordered, start number] when the line opens a list item.
	 */
	private static function list_marker( string $line ): ?array {
		if ( preg_match( self::ORDERED, $line, $m ) ) {
			return array( true, (int) $m[2] );
		}
		if ( preg_match( self::BULLET, $line ) ) {
			return array( false, 1 );
		}
		return null;
	}

	/** True when the line cannot be a lazy continuation of a paragraph. */
	private static function starts_new_block( string $line ): bool {
		return '' === self::strip( $line )
			|| preg_match( self::FENCE, $line )
			|| preg_match( self::THEMATIC_BREAK, $line )
			|| preg_match( self::HEADING, $line )
			|| preg_match( self::QUOTE, $line )
			|| null !== self::list_marker( $line )
			|| null !== self::image_block( $line );
	}

	/**
	 * @param string[] $lines Lines.
	 * @param int      $start First line.
	 * @return array{0:?string,1:int}
	 */
	private static function take_paragraph( array $lines, int $start ): array {
		$i         = $start;
		$collected = array( self::strip( $lines[ $i ] ) );
		++$i;
		$count = count( $lines );
		while ( $i < $count && ! self::starts_new_block( $lines[ $i ] ) ) {
			$collected[] = self::strip( $lines[ $i ] );
			++$i;
		}
		$content = self::render_inline( implode( ' ', $collected ) );
		return array( '' !== $content ? self::delimited( 'paragraph', null, "<p>{$content}</p>" ) : null, $i );
	}

	/**
	 * A fenced block runs to the closing fence, or to end of input. The info
	 * string is dropped: core/code has no language attribute.
	 *
	 * @param string[] $lines Lines.
	 * @param int      $start Opening fence line.
	 * @param string   $fence Opening fence.
	 * @return array{0:string,1:int}
	 */
	private static function take_code( array $lines, int $start, string $fence ): array {
		$marker = $fence[0];
		$i      = $start + 1;
		$body   = array();
		$count  = count( $lines );
		while ( $i < $count ) {
			// The closing fence uses the same character and is at least as long.
			if ( preg_match( self::FENCE, $lines[ $i ], $c )
				&& $c[1][0] === $marker && strlen( $c[1] ) >= strlen( $fence ) && '' === $c[2] ) {
				++$i;
				break;
			}
			$body[] = $lines[ $i ];
			++$i;
		}
		$escaped = self::escape_code( implode( "\n", $body ) );
		return array( self::delimited( 'code', null, '<pre class="wp-block-code"><code>' . $escaped . '</code></pre>' ), $i );
	}

	/**
	 * Collect a `>` run (with lazy continuation) and parse it as nested blocks.
	 *
	 * @param string[] $lines Lines.
	 * @param int      $start First line.
	 * @return array{0:?string,1:int}
	 */
	private static function take_quote( array $lines, int $start ): array {
		$i     = $start;
		$inner = array();
		$count = count( $lines );
		while ( $i < $count ) {
			if ( preg_match( self::QUOTE, $lines[ $i ], $m ) ) {
				$inner[] = $m[1];
				++$i;
				continue;
			}
			if ( '' !== self::strip( $lines[ $i ] ) && ! self::starts_new_block( $lines[ $i ] ) ) {
				$inner[] = self::strip( $lines[ $i ] );
				++$i;
				continue;
			}
			break;
		}
		self::enter();
		try {
			$blocks = self::parse_blocks( $inner );
		} finally {
			--self::$depth;
		}
		if ( ! $blocks ) {
			return array( null, $i );
		}
		return array(
			self::delimited( 'quote', null, '<blockquote class="wp-block-quote">' . implode( "\n\n", $blocks ) . '</blockquote>' ),
			$i,
		);
	}

	/**
	 * Collect one list at $indent, recursing into deeper ones. A blank line
	 * ends the list unless the next non-blank line is another item at this
	 * indent or deeper, so a loose list stays one list.
	 *
	 * @param string[] $lines  Lines.
	 * @param int      $start  First item line.
	 * @param int      $indent Indent of this list.
	 * @return array{0:string,1:int}
	 */
	private static function take_list( array $lines, int $start, int $indent ): array {
		self::enter();
		try {
			return self::collect_list( $lines, $start, $indent );
		} finally {
			--self::$depth;
		}
	}

	/** Count one nesting level, refusing past the cap. */
	private static function enter(): void {
		if ( ++self::$depth > self::MAX_DEPTH ) {
			self::$depth = 0;
			throw new MarkdownTooComplex( esc_html( 'Markdown is nested deeper than ' . self::MAX_DEPTH . ' levels.' ) );
		}
	}

	/**
	 * @param string[] $lines  Lines.
	 * @param int      $start  First item line.
	 * @param int      $indent Indent of this list.
	 * @return array{0:string,1:int}
	 */
	private static function collect_list( array $lines, int $start, int $indent ): array {
		list( $ordered, $first_number ) = self::list_marker( $lines[ $start ] );
		$items                          = array();
		$i                              = $start;
		$count                          = count( $lines );
		while ( $i < $count ) {
			$line = $lines[ $i ];
			if ( '' === self::strip( $line ) ) {
				$following = self::next_nonblank( $lines, $i );
				if ( null === $following || self::indent_width( $lines[ $following ] ) < $indent
					|| null === self::list_marker( $lines[ $following ] ) ) {
					break;
				}
				++$i;
				continue;
			}

			$line_indent = self::indent_width( $line );
			$current     = self::list_marker( $line );
			if ( null === $current || $line_indent < $indent || $current[0] !== $ordered ) {
				break;
			}
			if ( $line_indent > $indent ) {
				// A deeper item with no parent to hang from: one list at that depth.
				if ( ! $items ) {
					return self::collect_list( $lines, $i, $line_indent );
				}
				break;
			}

			list( $text, $nested, $i ) = self::take_list_item( $lines, $i, $indent );
			$items[]                   = array( $text, $nested );
		}
		return array( self::list_block( $items, $ordered, $first_number ), $i );
	}

	/**
	 * @param string[] $lines  Lines.
	 * @param int      $start  Item line.
	 * @param int      $indent Indent of the item.
	 * @return array{0:string,1:?string,2:int} Text, nested list markup, next line.
	 */
	private static function take_list_item( array $lines, int $start, int $indent ): array {
		preg_match( self::ORDERED, $lines[ $start ], $m ) || preg_match( self::BULLET, $lines[ $start ], $m );
		$parts  = array( self::strip( $m[3] ) );
		$nested = null;
		$i      = $start + 1;
		$count  = count( $lines );

		while ( $i < $count ) {
			$line = $lines[ $i ];
			if ( '' === self::strip( $line ) ) {
				$following = self::next_nonblank( $lines, $i );
				if ( null === $following || self::indent_width( $lines[ $following ] ) <= $indent ) {
					break;
				}
				++$i;
				continue;
			}
			$line_indent = self::indent_width( $line );
			if ( $line_indent <= $indent ) {
				break;
			}
			if ( null !== self::list_marker( $line ) ) {
				if ( null === $nested ) {
					list( $nested, $i ) = self::take_list( $lines, $i, $line_indent );
					continue;
				}
				break;
			}
			$parts[] = self::strip( $line );
			++$i;
		}
		return array( implode( ' ', array_filter( $parts, static fn( $p ) => '' !== $p ) ), $nested, $i );
	}

	/** @param string[] $lines Lines. */
	private static function next_nonblank( array $lines, int $start ): ?int {
		$count = count( $lines );
		for ( $k = $start; $k < $count; $k++ ) {
			if ( '' !== self::strip( $lines[ $k ] ) ) {
				return $k;
			}
		}
		return null;
	}

	/** Unicode-aware trim, matching what the line scanner treats as whitespace. */
	private static function strip( string $s ): string {
		return (string) preg_replace( '~^\s+|\s+$~u', '', $s );
	}

	// --- escaping ---

	private static function escape_text( string $text ): string {
		return htmlspecialchars( $text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );
	}

	/** Escape prose: a `[` that could open a shortcode name, here or in what comes right after it, is neutralised. */
	private static function escape_prose( string $text ): string {
		return (string) preg_replace( '~\[(?=[A-Za-z0-9_-]|$)~D', '&#91;', self::escape_text( html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) );
	}

	/** Escape a code span, including `[`, which would otherwise open a shortcode. */
	private static function escape_inline_code( string $text ): string {
		return str_replace( '[', '&#91;', self::escape_text( $text ) );
	}

	/** Escape a URL for an attribute, including `[`, so do_shortcode cannot reach it. */
	private static function escape_url( string $url ): string {
		return str_replace( '[', '&#91;', self::escape_text( $url ) );
	}

	/** Escape code-block content the way core/code does, plus isolated URLs (no auto-embed). */
	private static function escape_code( string $text ): string {
		return (string) preg_replace( self::ISOLATED_URL, '$1&#47;&#47;$2', self::escape_inline_code( $text ) );
	}

	/** The URL if it is safe in an href or src, else null. In a relative one `:` is coded: kses cuts all before it, unless that holds `/?`. */
	private static function safe_url( string $url ): ?string {
		$candidate = self::strip( html_entity_decode( $url, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
		if ( '' === $candidate || preg_match( '~[\x00-\x20\x7F]~', $candidate ) ) {
			return null;
		}
		// Browsers read `\` as `/`, so `//host` in any spelling leaves the site.
		// A leading backslash is rejected outright.
		if ( '\\' === $candidate[0] || '//' === substr( str_replace( '\\', '/', $candidate ), 0, 2 ) ) {
			return null;
		}
		return preg_match( self::SAFE_URL, $candidate ) ? (string) preg_replace( '~^(?:https?:|mailto:|[^:&]*/\?).*(*SKIP)(*FAIL)|:|&(?:colon;|#0*58;?|#x0*3a;?)~i', '%3A', $candidate ) : null;
	}

	// --- inline ---

	private static function render_inline( string $text ): string {
		$out    = '';
		$cursor = 0;
		if ( false === preg_match_all( self::INLINE, $text, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL ) ) {
			// The scan gave up (backtracking): keep the words as escaped prose.
			return trim( self::escape_prose( $text ) );
		}
		foreach ( $matches as $match ) {
			$flat   = array_map( static fn( $g ) => is_array( $g ) ? $g[0] : null, $match );
			$pos    = $match[0][1];
			$out   .= self::escape_prose( substr( $text, $cursor, $pos - $cursor ) );
			$out   .= self::render_inline_match( $flat );
			$cursor = $pos + strlen( $match[0][0] );
		}
		$out .= self::escape_prose( substr( $text, $cursor ) );
		return trim( $out ); // Not strip(): a `&nbsp;` someone wrote at the edge stays.
	}

	/** @param array<string,?string> $m Named groups of one inline match. */
	private static function render_inline_match( array $m ): string {
		if ( null !== $m['code'] ) {
			return '<code>' . self::escape_inline_code( (string) $m['code_body'] ) . '</code>';
		}
		if ( null !== $m['image'] ) {
			return self::escape_prose( $m['image'] );
		}
		if ( null !== $m['link'] ) {
			$url   = self::safe_url( (string) $m['link_url'] );
			$inner = self::render_inline( (string) $m['link_text'] );
			if ( null === $url ) {
				return '' !== $inner ? $inner : self::escape_prose( $m['link'] );
			}
			return '<a href="' . self::escape_url( $url ) . '">' . $inner . '</a>';
		}
		foreach ( array(
			'strong_star' => 'strong',
			'strong_us'   => 'strong',
			'em_star'     => 'em',
			'em_us'       => 'em',
		) as $group => $tag ) {
			if ( null !== $m[ $group ] ) {
				return "<{$tag}>" . self::render_inline( (string) $m[ $group . '_body' ] ) . "</{$tag}>";
			}
		}
		throw new \LogicException( esc_html( 'Every inline alternative is handled above.' ) );
	}

	// --- serialization ---

	/** An image alone on its line, with an https source, becomes core/image; otherwise null. */
	private static function image_block( string $line ): ?string {
		if ( ! preg_match( self::IMAGE_LINE, self::strip( $line ), $m ) ) {
			return null;
		}
		$src = self::safe_url( $m[2] );
		if ( null === $src || 0 !== stripos( $src, 'https://' ) ) {
			return null;
		}
		return self::delimited(
			'image',
			null,
			'<figure class="wp-block-image"><img src="' . self::escape_url( $src ) . '" alt="' . self::escape_prose( $m[1] ) . '"/></figure>'
		);
	}

	/**
	 * Wrap content in balanced delimiters. Core blocks drop the `core/`
	 * namespace and the attribute JSON is followed by a space before `-->`.
	 *
	 * @param string                   $name       Block name without namespace.
	 * @param array<string,mixed>|null $attributes Attributes.
	 * @param string                   $content    Inner HTML.
	 */
	private static function delimited( string $name, ?array $attributes, string $content ): string {
		$serialized = $attributes ? self::serialize_attributes( $attributes ) . ' ' : '';
		return "<!-- wp:{$name} {$serialized}-->\n{$content}\n<!-- /wp:{$name} -->";
	}

	/**
	 * @param array<int,array{0:string,1:?string}> $items        Text and nested list markup per item.
	 * @param bool                                 $ordered      Numbered list.
	 * @param int                                  $start_number First number.
	 */
	private static function list_block( array $items, bool $ordered, int $start_number ): string {
		$attributes = array();
		if ( $ordered ) {
			$attributes['ordered'] = true;
			if ( 1 !== $start_number ) {
				$attributes['start'] = $start_number;
			}
		}
		$tag        = $ordered ? 'ol' : 'ul';
		$start_attr = $ordered && 1 !== $start_number ? " start=\"{$start_number}\"" : '';

		$rendered = array();
		foreach ( $items as list( $text, $nested ) ) {
			$content    = self::render_inline( $text ) . ( $nested ?? '' );
			$rendered[] = self::delimited( 'list-item', null, "<li>{$content}</li>" );
		}
		$inner = implode( "\n\n", $rendered );
		return self::delimited( 'list', $attributes ? $attributes : null, "<{$tag}{$start_attr} class=\"wp-block-list\">{$inner}</{$tag}>" );
	}
}
