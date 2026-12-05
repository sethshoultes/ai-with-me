<?php
/**
 * A plain HTTP answer sent outside the REST server.
 *
 * @package AIWithMe
 */

namespace AIWithMe\Http;

defined( 'ABSPATH' ) || exit;

final class Reply {

	/**
	 * @param int                   $status  HTTP status.
	 * @param array<string,string>  $headers Headers.
	 * @param string                $body    Body.
	 */
	public function __construct( public int $status, public array $headers, public string $body ) {}

	public function send(): never {
		NoCache::send();
		status_header( $this->status );
		foreach ( $this->headers as $name => $value ) {
			// A cookie is added beside any another plugin set earlier in the request, never in place of it.
			$replace = 'set-cookie' !== strtolower( $name );
			header( $name . ': ' . $value, $replace );
		}
		echo $this->body; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- caller supplies a finished body.
		exit;
	}
}
