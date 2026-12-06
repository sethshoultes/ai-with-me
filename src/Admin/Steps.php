<?php
/**
 * Each AI app's connect steps, shared by the admin page and the public steps page the QR code opens on a phone. That
 * page shows only what is public anyway: the steps and the connector address.
 *
 * @package AIWithMe
 */

namespace AIWithMe\Admin;

use AIWithMe\Http\Reply;
use AIWithMe\Mcp\Server;
use AIWithMe\OAuth\Metadata;
use AIWithMe\Plugin;

defined( 'ABSPATH' ) || exit;

final class Steps {

	public const QUERY_VAR = 'aiwm_steps';

	/** The app a missing or unknown slug shows. */
	private const FALLBACK = 'other';

	/**
	 * Slug => name, the three steps, the one-line hint the first-run page shows (null: not on that page), and an
	 * optional note shown under the steps. A step that only works on the web says "(on the web)"; `text` in backticks
	 * shows as code.
	 *
	 * @return array<string,array{name:string,steps:list<string>,hint:?string,note?:string}>
	 */
	public static function apps(): array {
		$paste = __( 'Paste the address below.', 'ai-with-me' );
		$allow = __( "Sign in to this site and you'll see an Allow screen.", 'ai-with-me' );
		return array(
			'muse'        => array(
				'name'  => 'Muse',
				/* translators: %s: the connector address. */
				'steps' => array( sprintf( __( 'In Muse, ask: "Create a custom connector for %s"', 'ai-with-me' ), Server::url() ), __( "Muse opens this site: sign in and you'll see an Allow screen.", 'ai-with-me' ), __( 'Pick what Muse may do. Done.', 'ai-with-me' ) ),
				'hint'  => __( 'Connectors, then Add custom connector.', 'ai-with-me' ),
				'note'  => __( "Meta's AI app.", 'ai-with-me' ),
			),
			'claude'      => array(
				'name'  => 'Claude',
				'steps' => array( __( 'In Claude on the web or desktop, open Settings, then Connectors, then Add custom connector.', 'ai-with-me' ), $paste, $allow ),
				'hint'  => __( 'On the web or desktop: Settings, then Connectors, then Add custom connector.', 'ai-with-me' ),
				'note'  => __( "Anthropic's AI app, on the web, desktop and phone. Once added on the web, it shows in the phone app.", 'ai-with-me' ),
			),
			'chatgpt'     => array(
				'name'  => 'ChatGPT',
				'steps' => array( __( 'In ChatGPT (on the web), open Settings, then Apps and Connectors, turn on Developer mode, then Create.', 'ai-with-me' ), $paste, $allow ),
				'hint'  => __( 'On the web: Settings, then Apps and Connectors, with Developer mode on, then Create.', 'ai-with-me' ),
			),
			'grok'        => array(
				'name'  => 'Grok',
				'steps' => array( __( 'On grok.com (on the web), open Connectors, then New Connector, then Custom.', 'ai-with-me' ), $paste, $allow ),
				'hint'  => null,
			),
			'gemini'      => array(
				'name'  => 'Gemini',
				'steps' => array( __( 'On gemini.google.com, open Apps, then add a custom app with the address below.', 'ai-with-me' ), $allow, __( 'Pick what Gemini may do. Done.', 'ai-with-me' ) ),
				'hint'  => null,
				'note'  => __( 'Web only; then it works in the Gemini phone app.', 'ai-with-me' ),
			),
			'claude-code' => array(
				'name'  => 'Claude Code',
				/* translators: %s: the connector address. */
				'steps' => array( sprintf( __( 'In your terminal run: claude mcp add --transport http aiwm %s', 'ai-with-me' ), Server::url() ), __( 'Run /mcp in Claude Code and pick aiwm.', 'ai-with-me' ), $allow ),
				'hint'  => null,
				'note'  => __( "Anthropic's coding tool, in a terminal.", 'ai-with-me' ),
			),
			'codex'       => array(
				'name'  => 'Codex',
				/* translators: %s: the connector address. */
				'steps' => array( sprintf( __( 'In a terminal, run: `codex mcp add ai-with-me --url %s`', 'ai-with-me' ), Server::url() ), __( "Run `codex mcp login ai-with-me`. A browser opens this site: sign in and you'll see an Allow screen.", 'ai-with-me' ), __( 'Pick what Codex may do. Done.', 'ai-with-me' ) ),
				'hint'  => null,
				'note'  => __( "OpenAI's coding tool, in a terminal.", 'ai-with-me' ),
			),
			'other'       => array(
				'name'  => __( 'Other', 'ai-with-me' ),
				'steps' => array( __( 'Find "add MCP server" or "custom connector" in your app.', 'ai-with-me' ), $paste, $allow ),
				'hint'  => __( 'Find "add MCP server" or "custom connector" in your app.', 'ai-with-me' ),
			),
		);
	}

	/** The public steps page for $app: a query var at the home page, which works under every permalink setting. */
	public static function url( string $app ): string {
		return add_query_arg(
			array(
				self::QUERY_VAR => '1',
				'app'           => $app,
			),
			home_url( '/' )
		);
	}

	/** The QR code that opens $app's steps page. */
	public static function qr( string $app ): string {
		return Qr::svg( self::url( $app ), __( 'QR code that opens this connection on your phone', 'ai-with-me' ) );
	}

	/** On parse_request at priority 1: answers a request for the steps page and stops. */
	public static function serve(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a public page that reads only which app to show.
		$reply = self::route( $_SERVER, $_GET );
		if ( null !== $reply ) {
			$reply->send();
		}
	}

	/**
	 * The steps page, or null for any other request.
	 *
	 * @param array<string,mixed> $server $_SERVER.
	 * @param array<string,mixed> $get    $_GET.
	 */
	public static function route( array $server, array $get ): ?Reply {
		$path = Metadata::relative( (string) wp_parse_url( (string) wp_unslash( $server['REQUEST_URI'] ?? '' ), PHP_URL_PATH ) );
		if ( ! isset( $get[ self::QUERY_VAR ] ) || ! in_array( $path, array( '', '/index.php' ), true ) ) {
			return null;
		}
		$app = is_string( $get['app'] ?? null ) ? sanitize_key( $get['app'] ) : '';
		return new Reply(
			200,
			array(
				'Content-Type'    => 'text/html; charset=utf-8',
				'X-Robots-Tag'    => 'noindex',
				'X-Frame-Options' => 'DENY',
			),
			self::page( $app )
		);
	}

	/**
	 * The page body: a pill per app, each a real link to its own steps page, with $app's steps showing (Other when it
	 * is not one of ours); a tap switches them in place. Then the address, as text that wraps, and Copy.
	 */
	public static function page( string $app ): string {
		$apps  = self::apps();
		$app   = isset( $apps[ $app ] ) ? $app : self::FALLBACK;
		$pills = '';
		$steps = '';
		foreach ( $apps as $slug => $one ) {
			$pills .= sprintf(
				'<a class="aiwm-pill" href="%s" data-aiwm-pick="%s" data-aiwm-label="%s"%s>%s</a>',
				esc_url( self::url( $slug ) ),
				esc_attr( $slug ),
				esc_attr( $one['name'] ),
				$slug === $app ? ' aria-current="page"' : '',
				esc_html( $one['name'] )
			);
			$steps .= sprintf( '<ol class="aiwm-steps" data-app="%s"%s>', esc_attr( $slug ), $slug === $app ? '' : ' hidden' );
			foreach ( $one['steps'] as $step ) {
				$steps .= '<li>' . self::step( $step ) . '</li>';
			}
			$steps .= '</ol>' . self::note( $slug, $slug === $app );
		}
		$host  = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		$asset = static fn( string $file ): string => esc_url( plugins_url( 'assets/' . $file, Plugin::FILE ) . '?ver=' . Plugin::VERSION );
		// phpcs:disable WordPress.WP.EnqueuedResources.NonEnqueuedStylesheet, WordPress.WP.EnqueuedResources.NonEnqueuedScript -- a standalone page served before WordPress builds its template, so there is no wp_head to enqueue into.
		$page = sprintf(
			'<!DOCTYPE html><html lang="%1$s"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex"><title>%2$s</title><link rel="stylesheet" href="%3$s"><script src="%4$s" defer></script></head>'
			. '<body class="aiwm-phone"><main class="aiwm aiwm-steps-page" data-aiwm-picker><h1>%5$s</h1><nav class="aiwm-pills" aria-label="%6$s">%7$s</nav>%8$s'
			. '<div class="aiwm-address-block"><p class="aiwm-address-text" id="aiwm-addr">%9$s</p><button type="button" class="aiwm-primary" data-aiwm-copy="%10$s" data-aiwm-copied="%11$s">%12$s</button></div></main></body></html>',
			esc_attr( get_bloginfo( 'language' ) ),
			/* translators: 1: an AI app's name, 2: this site's address without https://. */
			esc_html( sprintf( __( 'Connect %1$s to %2$s', 'ai-with-me' ), $apps[ $app ]['name'], $host ) ),
			$asset( 'admin.css' ),
			$asset( 'admin.js' ),
			/* translators: 1: an AI app's name, 2: this site's address without https://. */
			sprintf( esc_html__( 'Connect %1$s to %2$s', 'ai-with-me' ), '<span data-aiwm-name>' . esc_html( $apps[ $app ]['name'] ) . '</span>', esc_html( $host ) ),
			esc_attr__( 'AI app', 'ai-with-me' ),
			$pills,
			$steps,
			esc_html( Server::url() ),
			esc_attr( Server::url() ),
			esc_attr__( 'Copied', 'ai-with-me' ),
			esc_html__( 'Copy', 'ai-with-me' )
		);
		// phpcs:enable WordPress.WP.EnqueuedResources.NonEnqueuedStylesheet, WordPress.WP.EnqueuedResources.NonEnqueuedScript
		return $page;
	}

	/** One step, escaped, with `text` in backticks as code. */
	public static function step( string $step ): string {
		return (string) preg_replace( '/`([^`]+)`/', '<code>$1</code>', esc_html( $step ) );
	}

	/** $slug's note under its steps, hidden unless $shown; '' for an app with none. */
	public static function note( string $slug, bool $shown ): string {
		$note = self::apps()[ $slug ]['note'] ?? '';
		return '' === $note ? '' : sprintf( '<p class="aiwm-step-note" data-app="%s"%s>%s</p>', esc_attr( $slug ), $shown ? '' : ' hidden', esc_html( $note ) );
	}

	/** The connector address, as text that wraps so the whole of it shows, and a Copy button. */
	public static function address(): string {
		return sprintf(
			'<div class="aiwm-address"><p class="aiwm-address-text" id="aiwm-addr" aria-label="%1$s">%2$s</p><button type="button" class="aiwm-primary" data-aiwm-copy="%3$s" data-aiwm-copied="%4$s">%5$s</button></div>',
			esc_attr__( 'Connector address', 'ai-with-me' ),
			esc_html( Server::url() ),
			esc_attr( Server::url() ),
			esc_attr__( 'Copied', 'ai-with-me' ),
			esc_html__( 'Copy', 'ai-with-me' )
		);
	}
}
