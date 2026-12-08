<?php
/**
 * Memory levels (#113): which of the person's notes a connection may see. Chosen on the Allow screen, kept on the
 * code and the grant as a JSON list, read through Connection::memory_levels(). A missing, empty or garbled list
 * holds Public only.
 *
 * @package AIWithMe
 */

namespace AIWithMe\OAuth;

defined( 'ABSPATH' ) || exit;

final class Levels {

	/** The levels every site knows. Team is known only while team memory is on (known()). */
	public const KNOWN = array( 'public', 'private' );

	/** Every level there is, Team included: what a stored list may hold, read against known() every time. */
	public const ALL = array( 'public', 'private', 'team' );

	/** The filter the memory add-on answers while its team memory is on; core takes only `team` from it. */
	public const KNOWN_FILTER = 'aiwm_levels_known';

	/** A missing or garbled list, and the Allow screen's preselection. */
	public const DEFAULT = array( 'public' );

	/** Connections made before levels: what they could already read. */
	public const BACKFILL = array( 'public', 'private' );

	/** A wp-admin screen: every level, Team included, so the person can still share from there. */
	public const SCREEN = array( 'public', 'private', 'team' );

	/**
	 * The levels this site knows now: Public and Private, and Team while a plugin answers `aiwm_levels_known` with it.
	 * Only `team` is taken from the answer, so no plugin can put another level on the Allow screen.
	 *
	 * @return string[]
	 */
	public static function known(): array {
		$asked = apply_filters( self::KNOWN_FILTER, self::KNOWN ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- aiwm_levels_known.
		return is_array( $asked ) && in_array( 'team', $asked, true ) ? self::ALL : self::KNOWN;
	}

	/**
	 * A list drawn from $known (default: known() now), in ALL's order, or null for anything else.
	 *
	 * @param mixed         $levels The list.
	 * @param string[]|null $known  The levels it may name.
	 * @return string[]|null
	 */
	public static function clean( mixed $levels, ?array $known = null ): ?array {
		$known ??= self::known();
		if ( ! is_array( $levels ) || ! array_is_list( $levels ) || array() === $levels || array( true ) !== array_unique( array_map( 'is_string', $levels ) ) || array() !== array_diff( $levels, $known ) ) {
			return null;
		}
		return array_values( array_intersect( self::ALL, $levels ) );
	}

	/**
	 * A stored JSON list as the levels it holds now: Public only when missing or garbled. Team counts only while it is
	 * known, so turning team memory off drops it from every grant and turning it on brings it back; a list that held
	 * only Team then holds nothing, never Public.
	 *
	 * @return string[]
	 */
	public static function decode( mixed $json ): array {
		$stored = self::clean( is_string( $json ) ? json_decode( $json, true ) : null, self::ALL );
		return null === $stored ? self::DEFAULT : array_values( array_intersect( $stored, self::known() ) );
	}

	/** @return array<string,string> The known levels' names, for the Allow screen's choices and an app's row. */
	public static function labels(): array {
		return array_intersect_key(
			array(
				'public'  => __( 'Public', 'ai-with-me' ),
				'private' => __( 'Private', 'ai-with-me' ),
				'team'    => __( 'Team', 'ai-with-me' ),
			),
			array_flip( self::known() )
		);
	}

	/** Why a posted list was refused: it names the levels on offer. */
	public static function choose( string $app ): string {
		return in_array( 'team', self::known(), true )
			/* translators: %s: app name. */
			? sprintf( __( 'Choose what %s can see: Public, Private, Team or a mix.', 'ai-with-me' ), $app )
			/* translators: %s: app name. */
			: sprintf( __( 'Choose what %s can see: Public, Private or both.', 'ai-with-me' ), $app );
	}

	/** The features whose records carry a level: a grant holds levels only with a tool of one of these. */
	public const FEATURES = array( 'memory', 'tasks' );

	/** Whether stored approvals (Features::approvals()) include a tool of a FEATURES feature: no other grant holds a level. */
	public static function holds_levels( mixed $approvals ): bool {
		return array() !== array_intersect( self::FEATURES, array_column( is_array( $approvals ) ? array_filter( $approvals, 'is_array' ) : array(), 'feature' ) );
	}

	/** Whether stored approvals include a Memory tool: notes, and Team with them, are Memory's. */
	public static function holds_memory( mixed $approvals ): bool {
		return in_array( 'memory', array_column( is_array( $approvals ) ? array_filter( $approvals, 'is_array' ) : array(), 'feature' ), true );
	}

	/** @return string[] The levels a grant with these approvals may hold: known(), with Team only for a Memory grant. */
	public static function offered( mixed $approvals ): array {
		return self::holds_memory( $approvals ) ? self::known() : array_values( array_diff( self::known(), array( 'team' ) ) );
	}

	/** Whether a FEATURES feature is on, so a connection's levels mean something on this site. */
	public static function feature_on(): bool {
		return array() !== array_filter( self::FEATURES, array( \AIWithMe\Features::class, 'is_on' ) );
	}
}
