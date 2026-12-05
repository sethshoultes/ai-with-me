<?php
/**
 * Site info ability.
 *
 * @package AIWithMe
 */

namespace AIWithMe\Abilities;

use AIWithMe\Features;
use AIWithMe\Plugin;

defined( 'ABSPATH' ) || exit;

final class SiteInfo {

	public const NAME = 'ai-with-me/site-info';

	/** @return array<string,mixed> */
	public static function execute(): array {
		$user = wp_get_current_user();
		$info = array(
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
			'plugin'      => self::plugin(),
		);
		// A term list that could not be read is left out, so it never reads as a site with no terms.
		return array_filter( $info, static fn( $value ) => null !== $value );
	}

	/**
	 * The plugin version, the feature contract version and the switched-on features, as site-info and the MCP
	 * initialize result report them.
	 *
	 * @return array{version: string, contract: int, features: string[]}
	 */
	public static function plugin(): array {
		return array(
			'version'  => Plugin::VERSION,
			'contract' => Features::CONTRACT,
			'features' => array_column( Features::listed(), 'id' ),
		);
	}

	/**
	 * @param string              $taxonomy Taxonomy name.
	 * @param array<string,mixed> $args     Extra get_terms arguments.
	 * @return list<array{id:int,name:string,slug:string,count:int}>|null Null when the terms could not be read.
	 */
	private static function terms( string $taxonomy, array $args ): ?array {
		$terms = get_terms( array_merge( array( 'taxonomy' => $taxonomy ), $args ) );
		if ( ! is_array( $terms ) ) {
			return null;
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
