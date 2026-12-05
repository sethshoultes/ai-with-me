<?php
/**
 * Site info ability.
 *
 * @package AIWithMe
 */

namespace AIWithMe\Abilities;

defined( 'ABSPATH' ) || exit;

final class SiteInfo {

	public const NAME = 'ai-with-me/site-info';

	/** @return array<string,mixed> */
	public static function execute(): array {
		$user = wp_get_current_user();
		return array(
			'name'        => wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
			'description' => wp_specialchars_decode( get_bloginfo( 'description' ), ENT_QUOTES ),
			'url'         => home_url( '/' ),
			'timezone'    => wp_timezone_string(),
			'language'    => get_bloginfo( 'language' ),
			'categories'  => self::terms( 'category', array( 'hide_empty' => false ) ),
			'tags'        => self::terms(
				'post_tag',
				array(
					'orderby'    => 'count',
					'order'      => 'DESC',
					'number'     => 100,
					'hide_empty' => false,
				)
			),
			'you'         => array(
				'id'           => (int) $user->ID,
				'display_name' => (string) $user->display_name,
			),
		);
	}

	/**
	 * @param string              $taxonomy Taxonomy name.
	 * @param array<string,mixed> $args     Extra get_terms arguments.
	 * @return list<array{id:int,name:string,slug:string,count:int}>
	 */
	private static function terms( string $taxonomy, array $args ): array {
		$terms = get_terms( array_merge( array( 'taxonomy' => $taxonomy ), $args ) );
		if ( ! is_array( $terms ) ) {
			return array();
		}
		return array_values(
			array_map(
				static fn( $t ) => array(
					'id'    => (int) $t->term_id,
					'name'  => wp_specialchars_decode( $t->name, ENT_QUOTES ),
					'slug'  => $t->slug,
					'count' => (int) $t->count,
				),
				$terms
			)
		);
	}
}
