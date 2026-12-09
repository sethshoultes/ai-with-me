<?php
/**
 * Which AI providers the site's own Settings → Connectors has a key for (WordPress 7.0+).
 *
 * @package AIWithMe
 */

namespace AIWithMe\Abilities;

defined( 'ABSPATH' ) || exit;

final class SiteAi {

	/**
	 * The names of the AI providers connected in Settings → Connectors whose plugin is active. Keys-safe: it reads only
	 * the source word core's _wp_connectors_get_api_key_source() returns (env, constant, database or none), never a key.
	 * Keyed by connector id, which core makes the AI client's
	 * own provider id (_wp_connectors_register_default_ai_providers()), so it is what using_provider() takes.
	 *
	 * @return array<string,string> Provider id => name, in Connectors' order.
	 */
	public static function connected(): array {
		if ( ! function_exists( 'wp_get_connectors' ) || ! function_exists( '_wp_connectors_get_api_key_source' ) ) {
			return array();
		}
		$names = array();
		foreach ( wp_get_connectors() as $id => $c ) {
			$auth = $c['authentication'] ?? array();
			if ( 'ai_provider' !== ( $c['type'] ?? '' ) || 'api_key' !== ( $auth['method'] ?? '' ) || empty( $auth['setting_name'] ) ) {
				continue;
			}
			$source = _wp_connectors_get_api_key_source( (string) $auth['setting_name'], (string) ( $auth['env_var_name'] ?? '' ), (string) ( $auth['constant_name'] ?? '' ) );
			$active = $c['plugin']['is_active'] ?? null;
			if ( 'none' !== $source && ( ! is_callable( $active ) || call_user_func( $active ) ) ) {
				$names[ (string) $id ] = (string) ( $c['name'] ?? $id );
			}
		}
		return $names;
	}
}
