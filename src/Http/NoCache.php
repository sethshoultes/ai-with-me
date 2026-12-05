<?php
/**
 * Keeps page and object caches away from plugin responses.
 *
 * @package AIWithMe
 */

namespace AIWithMe\Http;

use AIWithMe\Plugin;

defined( 'ABSPATH' ) || exit;

final class NoCache {

	public static function register(): void {
		add_filter( 'rest_post_dispatch', array( self::class, 'filter_rest' ), 10, 3 );
	}

	/**
	 * Adds no-cache headers to answers from this plugin's REST namespace only.
	 *
	 * @param mixed            $result  Response.
	 * @param \WP_REST_Server  $server  Server.
	 * @param \WP_REST_Request $request Request.
	 * @return mixed
	 */
	public static function filter_rest( $result, $server, $request ) {
		if ( ! $result instanceof \WP_HTTP_Response || ! preg_match( '#^/' . preg_quote( Plugin::REST_NS, '#' ) . '(/|$)#', $request->get_route() ) ) {
			return $result;
		}
		self::flag();
		foreach ( wp_get_nocache_headers() as $name => $value ) {
			if ( empty( $value ) ) {
				continue;
			}
			$result->header( $name, $value );
		}
		return $result;
	}

	/** For answers sent outside the REST server. */
	public static function send(): void {
		self::flag();
		nocache_headers();
	}

	private static function flag(): void {
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- page caches read this name.
		}
		do_action( 'litespeed_control_set_nocache', 'ai-with-me' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LiteSpeed Cache's hook.
	}
}
