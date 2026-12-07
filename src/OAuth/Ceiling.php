<?php
/**
 * A connection's role ceiling (#107): what the app may do, never more than its person may. During a bearer-signed MCP
 * request the person's capabilities are intersected with the ceiling role's, at the capability layer, so every tool
 * (core's and add-ons') is held to it without checking anything itself.
 *
 * @package AIWithMe
 */

namespace AIWithMe\OAuth;

use AIWithMe\Connection;

defined( 'ABSPATH' ) || exit;

final class Ceiling {

	/** Each ceiling and the WordPress role whose capabilities it allows, lowest first. */
	public const ROLES = array(
		'drafts'        => 'contributor',
		'author'        => 'author',
		'editor'        => 'editor',
		'administrator' => 'administrator',
	);

	/** What the Allow screen preselects, when the person's own role reaches it and they chose no default. */
	public const SUGGESTED = 'author';

	/** User meta: the ceiling the person last chose on the Allow screen, which the next one preselects (#228). */
	public const DEFAULT_META = 'aiwm_allow_default';

	/** @var array{user_id: int, grant_id: int, caps: array<string,true>}|null The ceiling of this request's connection. */
	private static ?array $active = null;

	public static function is_role( mixed $role ): bool {
		return is_string( $role ) && isset( self::ROLES[ $role ] );
	}

	/** The highest ceiling the user reaches, read from the capability that defines each role. */
	public static function highest( int $user_id ): string {
		foreach ( array(
			'administrator' => 'manage_options',
			'editor'        => 'edit_others_posts',
			'author'        => 'publish_posts',
		) as $role => $cap ) {
			if ( user_can( $user_id, $cap ) ) {
				return $role;
			}
		}
		return 'drafts';
	}

	/** Whether the user may give a connection this ceiling: a known one, at or below their own highest. */
	public static function allows( int $user_id, mixed $role ): bool {
		$order = array_keys( self::ROLES );
		return self::is_role( $role ) && array_search( $role, $order, true ) <= array_search( self::highest( $user_id ), $order, true );
	}

	/**
	 * What the Allow screen preselects for the user: their saved default while it is valid and not above them, else
	 * the suggestion, else the highest they reach. Only a preselection: decide() checks whatever is posted.
	 */
	public static function preselect( int $user_id ): string {
		$saved = get_user_meta( $user_id, self::DEFAULT_META, true );
		foreach ( array( $saved, self::SUGGESTED ) as $role ) {
			if ( self::allows( $user_id, $role ) ) {
				return $role;
			}
		}
		return self::highest( $user_id );
	}

	/** Whether this ceiling lets a connection publish at all. */
	public static function can_publish( string $role ): bool {
		return isset( self::caps( $role )['publish_posts'] );
	}

	/**
	 * Holds the signed-in connection to its ceiling for the rest of this request. administrator narrows nothing, so
	 * connections made before ceilings existed (migrated to it) keep exactly what they had.
	 */
	public static function apply( int $user_id, int $grant_id, string $role ): void {
		self::clear();
		if ( 'administrator' === $role ) {
			return;
		}
		self::$active = array(
			'user_id'  => $user_id,
			'grant_id' => $grant_id,
			'caps'     => self::caps( $role ),
		);
		// Last, so capabilities other filters grant are narrowed too.
		add_filter( 'user_has_cap', array( self::class, 'narrow' ), PHP_INT_MAX, 4 );
		// A multisite super admin skips user_has_cap; do_not_allow is the one thing has_cap still refuses them.
		add_filter( 'map_meta_cap', array( self::class, 'refuse' ), PHP_INT_MAX, 3 );
	}

	/** Ends the ceiling: on a refused sign-in, and when the MCP request has been answered. */
	public static function clear(): void {
		self::$active = null;
		remove_filter( 'user_has_cap', array( self::class, 'narrow' ), PHP_INT_MAX );
		remove_filter( 'map_meta_cap', array( self::class, 'refuse' ), PHP_INT_MAX );
	}

	/**
	 * On user_has_cap: for the connection's own user, every capability the ceiling role lacks becomes false.
	 *
	 * @param array<string,bool> $allcaps The user's capabilities.
	 * @param string[]           $caps    The primitive capabilities asked for.
	 * @param array              $args    The original check.
	 * @param \WP_User           $user    The user checked.
	 * @return array<string,bool>
	 */
	public static function narrow( $allcaps, $caps, $args, $user ) {
		if ( ! is_array( $allcaps ) || ! self::holds( $user->ID ?? 0 ) ) {
			return $allcaps;
		}
		foreach ( $allcaps as $cap => $granted ) {
			$allcaps[ $cap ] = $granted && isset( self::$active['caps'][ $cap ] );
		}
		return $allcaps;
	}

	/**
	 * On map_meta_cap, for a multisite super admin only: a capability the ceiling lacks maps to do_not_allow.
	 *
	 * @param string[] $caps    The primitive capabilities.
	 * @param string   $cap     The capability asked for.
	 * @param int      $user_id The user checked.
	 * @return string[]
	 */
	public static function refuse( $caps, $cap, $user_id ) {
		if ( ! is_array( $caps ) || ! is_multisite() || ! self::holds( (int) $user_id ) || ! is_super_admin( (int) $user_id ) ) {
			return $caps;
		}
		foreach ( $caps as $c ) {
			if ( ! isset( self::$active['caps'][ $c ] ) ) {
				$caps[] = 'do_not_allow';
				break;
			}
		}
		return $caps;
	}

	/** Whether $user_id is the user of the connection that signed in this request; other users are never narrowed. */
	private static function holds( int $user_id ): bool {
		$c = Connection::current();
		return null !== self::$active && $user_id === self::$active['user_id'] && null !== $c && $c['grant_id'] === self::$active['grant_id'];
	}

	/**
	 * The capabilities a ceiling allows: its role's, as this site defines it. drafts adds upload_files, so core's
	 * Images feature works on its drafts, and never includes a publish_* capability, even on a site that gave
	 * contributors one. A role the site removed allows nothing.
	 *
	 * @return array<string,true>
	 */
	private static function caps( string $role ): array {
		$r    = self::is_role( $role ) ? get_role( self::ROLES[ $role ] ) : null;
		$caps = array_fill_keys( array_keys( array_filter( null === $r ? array() : $r->capabilities ) ), true );
		if ( 'drafts' === $role && null !== $r ) {
			$caps                 = array_filter( $caps, static fn( $c ) => ! str_starts_with( (string) $c, 'publish_' ), ARRAY_FILTER_USE_KEY );
			$caps['upload_files'] = true;
		}
		return $caps;
	}
}
