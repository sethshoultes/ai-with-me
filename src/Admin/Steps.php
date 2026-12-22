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
use AIWithMe\OAuth\Clients;
use AIWithMe\OAuth\Metadata;
use AIWithMe\Plugin;

defined( 'ABSPATH' ) || exit;

final class Steps {

	public const QUERY_VAR = 'aiwm_steps';

	/** The app a missing or unknown slug shows. */
	private const FALLBACK = 'other';

	/**
	 * Slug => name, A to Z with Other last, the three steps, and an optional note shown under the steps. A step that only
	 * works on the web says "(on the web)"; `text` in backticks shows as code.
	 *
	 * @return array<string,array{name:string,steps:list<string>,note?:string}>
	 */
	public static function apps(): array {
		$paste = __( 'Paste the address below.', 'ai-with-me' );
		$allow = __( "Sign in to this site and you'll see an Allow screen.", 'ai-with-me' );
		return array(
			'chatgpt'     => array(
				'name'  => 'ChatGPT',
				'steps' => array( __( 'In ChatGPT (on the web), open Settings, then Apps and Connectors, turn on Developer mode, then Create.', 'ai-with-me' ), $paste, $allow ),
				'note'  => __( 'If ChatGPT says "Unknown tool" when it saves or looks up a note, remove AI With Me from its apps and add it again.', 'ai-with-me' ), // ChatGPT turns the call down itself; it never reaches us.
			),
			'claude'      => array(
				'name'  => 'Claude',
				'steps' => array( __( 'In Claude on the web or desktop, open Settings, then Connectors, then Add custom connector.', 'ai-with-me' ), $paste, $allow ),
				'note'  => __( "Anthropic's AI app, on the web, desktop and phone. Once added on the web, it shows in the phone app.", 'ai-with-me' ),
			),
			'claude-code' => array(
				'name'  => 'Claude Code',
				/* translators: %s: the connector address. */
				'steps' => array( sprintf( __( 'In your terminal run: claude mcp add --transport http ai-with-me %s', 'ai-with-me' ), Server::url() ), __( 'Run /mcp in Claude Code and pick ai-with-me.', 'ai-with-me' ), $allow ),
				'note'  => __( "Anthropic's coding tool, in a terminal.", 'ai-with-me' ),
			),
			'codex'       => array(
				'name'  => 'Codex',
				/* translators: %s: the connector address. */
				'steps' => array( sprintf( __( 'In a terminal, run: `codex mcp add ai-with-me --url %s`', 'ai-with-me' ), Server::url() ), __( "Run `codex mcp login ai-with-me`. A browser opens this site: sign in and you'll see an Allow screen.", 'ai-with-me' ), __( 'Pick what Codex may do. Done.', 'ai-with-me' ) ),
				'note'  => __( "OpenAI's coding tool, in a terminal.", 'ai-with-me' ),
			),
			'gemini'      => array(
				'name'  => 'Gemini',
				'steps' => array( __( 'On gemini.google.com, open Apps, then add a custom app with the address below.', 'ai-with-me' ), $allow, __( 'Pick what Gemini may do. Done.', 'ai-with-me' ) ),
				'note'  => __( "Google's AI app. Needs a personal Google account in the US; work and school accounts can't add it. On Gemini Enterprise, your admin can. Add it on the web; then it works in the phone app.", 'ai-with-me' ), // Personal US accounts only (Google's help), as the hosted steps say.
			),
			'grok'        => array(
				'name'  => 'Grok',
				'steps' => array( __( 'On grok.com (on the web), open Connectors, then New Connector, then Custom.', 'ai-with-me' ), $paste, $allow ),
			),
			'muse'        => array(
				'name'      => 'Muse',
				/* translators: %s: the connector address. */
				'steps'     => array( sprintf( __( 'In Muse, ask: "Create a custom connector for %s"', 'ai-with-me' ), Server::url() ), __( "Muse opens this site: sign in and you'll see an Allow screen.", 'ai-with-me' ), __( 'Pick what Muse may do. Done.', 'ai-with-me' ) ),
				'callbacks' => array( \AIWithMe\OAuth\Redirects::MUSE ),
			),
			'other'       => array(
				'name'  => __( 'Other', 'ai-with-me' ),
				'steps' => array( __( 'Find "add MCP server" or "custom connector" in your app.', 'ai-with-me' ), $paste, $allow ),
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
		$ids   = '';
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
			$ids   .= self::client_id( $slug, $slug === $app );
		}
		$host = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		// A standalone page served before WordPress builds its template, so there is no wp_head: WordPress prints the handles here.
		wp_register_style( 'aiwm-admin', plugins_url( 'assets/admin.css', Plugin::FILE ), array(), Plugin::VERSION );
		wp_register_script( 'aiwm-admin', plugins_url( 'assets/admin.js', Plugin::FILE ), array(), Plugin::VERSION, array( 'strategy' => 'defer' ) );
		ob_start();
		wp_print_styles( 'aiwm-admin' );
		wp_print_scripts( 'aiwm-admin' );
		$assets = (string) ob_get_clean();
		return sprintf(
			'<!DOCTYPE html><html lang="%1$s"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex"><title>%2$s</title>%3$s</head>'
			. '<body class="aiwm-phone"><main class="aiwm aiwm-steps-page" data-aiwm-picker><h1>%4$s</h1><nav class="aiwm-pills" aria-label="%5$s">%6$s</nav>%7$s'
			. '<div class="aiwm-address-block"><p class="aiwm-address-text" id="aiwm-addr">%8$s</p><button type="button" class="aiwm-primary" data-aiwm-copy="%9$s" data-aiwm-copied="%10$s">%11$s</button></div>%12$s</main></body></html>',
			esc_attr( get_bloginfo( 'language' ) ),
			/* translators: 1: an AI app's name, 2: this site's address without https://. */
			esc_html( sprintf( __( 'Connect %1$s to %2$s', 'ai-with-me' ), $apps[ $app ]['name'], $host ) ),
			$assets,
			/* translators: 1: an AI app's name, 2: this site's address without https://. */
			sprintf( esc_html__( 'Connect %1$s to %2$s', 'ai-with-me' ), '<span data-aiwm-name>' . esc_html( $apps[ $app ]['name'] ) . '</span>', esc_html( $host ) ),
			esc_attr__( 'AI app', 'ai-with-me' ),
			$pills,
			$steps,
			esc_html( Server::url() ),
			esc_attr( Server::url() ),
			esc_attr__( 'Copied', 'ai-with-me' ),
			esc_html__( 'Copy', 'ai-with-me' ),
			$ids
		);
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

	/** $slug's Client ID line (Muse message 62), hidden unless $shown; '' when none. Only the signed-in Your AI apps box $make s it. */
	public static function client_id( string $slug, bool $shown, bool $make = false ): string {
		$app = self::apps()[ $slug ];
		$id  = isset( $app['callbacks'] ) ? Clients::site_client( $app['name'], $app['callbacks'], $make ) : null;
		/* translators: %s: an AI app's name. */
		$ask = sprintf( __( 'If %s on your phone asks for a Client ID, use this:', 'ai-with-me' ), $app['name'] );
		return null === $id ? '' : sprintf( '<p class="aiwm-client-id" data-app="%1$s"%2$s>%3$s <code>%4$s</code> <button type="button" class="aiwm-link" data-aiwm-copy="%4$s" data-aiwm-copied="%5$s" aria-label="%6$s">%7$s</button></p>', esc_attr( $slug ), $shown ? '' : ' hidden', esc_html( $ask ), esc_attr( $id ), esc_attr__( 'Copied', 'ai-with-me' ), esc_attr__( 'Copy Client ID', 'ai-with-me' ), esc_html__( 'Copy', 'ai-with-me' ) );
	}

	/** The easy way first (#362, as the service's Home): a prompt naming this site's MCP address, with Copy. */
	public static function prompt(): string {
		/* translators: %s: this site's MCP address. */
		$text = sprintf( __( 'Connect yourself to AI With Me on my WordPress site, at %s. If you can add an MCP connector yourself, add it now and sign me in. If you can\'t, tell me the exact steps for this app, one at a time, and wait for me after each.', 'ai-with-me' ), Server::url() );
		return sprintf( '<p class="aiwm-prompt-lead">%1$s</p><div class="aiwm-address aiwm-prompt"><p class="aiwm-address-text" id="aiwm-prompt" aria-label="%1$s">%2$s</p><button type="button" class="aiwm-primary" data-aiwm-copy="%3$s" data-aiwm-copied="%4$s" aria-label="%7$s">%5$s</button></div><p class="aiwm-muted">%6$s</p>', esc_html__( 'The easy way: copy this to your AI app', 'ai-with-me' ), esc_html( $text ), esc_attr( $text ), esc_attr__( 'Copied', 'ai-with-me' ), esc_html__( 'Copy', 'ai-with-me' ), esc_html__( 'ChatGPT, Claude, Gemini and Grok walk you through the steps. Claude Code, Codex and Muse add it for you.', 'ai-with-me' ), esc_attr__( 'Copy the prompt', 'ai-with-me' ) );
	}

	/** The connector address, as text that wraps so the whole of it shows, and a Copy button. */
	public static function address(): string {
		return sprintf( '<div class="aiwm-address"><p class="aiwm-address-text" id="aiwm-addr" aria-label="%1$s">%2$s</p><button type="button" class="aiwm-primary" data-aiwm-copy="%3$s" data-aiwm-copied="%4$s" aria-label="%6$s">%5$s</button></div>', esc_attr__( 'Connector address', 'ai-with-me' ), esc_html( Server::url() ), esc_attr( Server::url() ), esc_attr__( 'Copied', 'ai-with-me' ), esc_html__( 'Copy', 'ai-with-me' ), esc_attr__( 'Copy the address', 'ai-with-me' ) );
	}
}
