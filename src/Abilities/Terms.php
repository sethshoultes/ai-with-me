<?php
/**
 * Set categories and tags on a draft.
 *
 * @package AIWithMe
 */

namespace AIWithMe\Abilities;

use WP_Error;
use WP_Term;

defined( 'ABSPATH' ) || exit;

final class Terms {

	public const NAME = 'ai-with-me/set-terms';

	public const MAX_NAMES = 50;

	private const TAXONOMIES = array(
		'categories' => 'category',
		'tags'       => 'post_tag',
	);

	/**
	 * Replaces the given term lists. Everything is resolved and checked before the first write, but the writes are
	 * not one transaction: terms created by name stay if a later insert or write fails, and a failure on the second
	 * taxonomy leaves the first already replaced.
	 *
	 * @param array<string,mixed>|null $input Ability input.
	 * @return array<string,mixed>|WP_Error
	 */
	public static function set( ?array $input = null ): array|WP_Error {
		$input = $input ?? array();
		$p     = Write::target( $input['post_id'] ?? null );
		if ( is_wp_error( $p ) ) {
			return $p;
		}

		$names = array();
		foreach ( self::TAXONOMIES as $key => $taxonomy ) {
			if ( ! array_key_exists( $key, $input ) ) {
				continue;
			}
			$clean = self::names( $input[ $key ] );
			if ( null === $clean || count( $clean ) > self::MAX_NAMES ) {
				/* translators: 1: an input field name, 2: the most names allowed. */
				return new WP_Error( 'invalid_input', sprintf( __( '\'%1$s\' must be a list of at most %2$d names.', 'ai-with-me' ), $key, self::MAX_NAMES ), array( 'status' => 400 ) );
			}
			$names[ $taxonomy ] = $clean;
		}

		foreach ( array_keys( $names ) as $taxonomy ) {
			$tax = get_taxonomy( $taxonomy );
			if ( ! $tax || ! current_user_can( $tax->cap->assign_terms ) ) {
				return new WP_Error( 'cannot_assign_terms', __( 'You may not assign these terms.', 'ai-with-me' ), array( 'status' => 403 ) );
			}
		}

		$can_create = current_user_can( 'manage_categories' );
		$ids        = array();
		$missing    = array();
		foreach ( $names as $taxonomy => $list ) {
			$ids[ $taxonomy ] = array();
			foreach ( $list as $name ) {
				$term = self::with_literal_name( $name, static fn() => get_term_by( 'name', wp_slash( $name ), $taxonomy ) );
				if ( $term instanceof WP_Term ) {
					$ids[ $taxonomy ][] = (int) $term->term_id;
				} else {
					$missing[ $taxonomy ][] = $name;
				}
			}
		}
		if ( $missing && ! $can_create ) {
			$all = array_merge( ...array_values( $missing ) );
			return new WP_Error(
				'cannot_create_term',
				sprintf(
					/* translators: %s: comma-separated term names. */
					__( 'These do not exist and you may not create them: %s. Nothing was changed.', 'ai-with-me' ),
					implode( ', ', $all )
				),
				array( 'missing' => $all )
			);
		}
		foreach ( $missing as $taxonomy => $list ) {
			foreach ( $list as $name ) {
				$made = self::with_literal_name( $name, static fn() => wp_insert_term( wp_slash( $name ), $taxonomy ) );
				if ( is_wp_error( $made ) ) {
					$existing = $made->get_error_data( 'term_exists' );
					if ( ! is_numeric( $existing ) ) {
						return $made;
					}
					$made = array( 'term_id' => $existing );
				}
				$ids[ $taxonomy ][] = (int) $made['term_id'];
			}
		}

		// Checked again right before the writes, so a post published during the lookups is refused.
		$p = Write::target( $input['post_id'] ?? null );
		if ( is_wp_error( $p ) ) {
			return $p;
		}
		foreach ( $ids as $taxonomy => $list ) {
			$set = wp_set_post_terms( $p->ID, array_values( array_unique( $list ) ), $taxonomy );
			if ( is_wp_error( $set ) ) {
				return $set;
			}
			if ( false === $set ) {
				return new WP_Error( 'cannot_edit', __( 'You may not assign these terms.', 'ai-with-me' ), array( 'status' => 403 ) );
			}
		}
		return Write::reply( $p );
	}

	/**
	 * Runs a term lookup or insert so that exactly this name skips core's pre_term_name sanitize_text_field,
	 * which would strip a literal "%ab" (a name Write::plain_text has already cleaned). Any other name seen
	 * while the callback runs is still sanitized: the name is hidden behind a placeholder just before that
	 * filter and put back just after it.
	 *
	 * @template T
	 * @param string        $name     Clean name.
	 * @param callable():T  $callback Lookup or insert.
	 * @return T
	 */
	private static function with_literal_name( string $name, callable $callback ) {
		$priority = has_filter( 'pre_term_name', 'sanitize_text_field' );
		if ( false === $priority || ! str_contains( $name, '%' ) ) {
			return $callback();
		}
		$mark = "\u{E000}";
		$hide = static fn( $value ) => is_string( $value ) && ( $value === $name || wp_slash( $name ) === $value ) ? str_replace( '%', $mark, $value ) : $value;
		$show = static fn( $value ) => is_string( $value ) ? str_replace( $mark, '%', $value ) : $value;
		add_filter( 'pre_term_name', $hide, $priority - 1 );
		add_filter( 'pre_term_name', $show, $priority + 1 );
		try {
			return $callback();
		} finally {
			remove_filter( 'pre_term_name', $hide, $priority - 1 );
			remove_filter( 'pre_term_name', $show, $priority + 1 );
		}
	}

	/**
	 * @param mixed $value Raw list.
	 * @return string[]|null Unique, non-empty plain-text names, or null when it is not a list of scalars.
	 */
	private static function names( $value ): ?array {
		if ( ! is_array( $value ) ) {
			return null;
		}
		$out = array();
		foreach ( $value as $name ) {
			if ( ! is_scalar( $name ) ) {
				return null;
			}
			$name = Write::plain_text( (string) $name );
			if ( '' !== $name ) {
				$out[ $name ] = $name;
			}
		}
		return array_values( $out );
	}
}
