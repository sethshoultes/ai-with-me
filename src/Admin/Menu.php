<?php
/**
 * The AI With Me page: one menu item, one page. With a connection it shows Connect, the connected apps, Memory and
 * More; with none, the three first-run steps and More. Add-on pages stay registered but leave the sidebar; More links
 * to them.
 *
 * @package AIWithMe
 */

namespace AIWithMe\Admin;

use AIWithMe\Abilities\Publish;
use AIWithMe\Features;
use AIWithMe\Plugin;
use AIWithMe\Store\Stores;

defined( 'ABSPATH' ) || exit;

final class Menu {

	/** The page slug; add-ons put their pages under it. */
	public const SLUG = 'ai-with-me';

	/** The slug of the Settings page this menu replaced. */
	private const OLD_SLUG = 'ai-with-me-connections';

	/** Add-on pages More names, linked once registered. */
	public const AGENT_LOGIN = 'ai-with-me-agent-login';
	public const STORE_POSTS = 'ai-with-me-store-posts';
	public const MEMORY      = 'ai-with-me-memory';

	/** The apps the first-run page offers. */
	private const FIRST_RUN_APPS = array( 'chatgpt', 'claude', 'muse', 'other' );

	/** Where a released add-on may still register its page: under Settings, before core had a menu. */
	private const SETTINGS = 'options-general.php';

	/** @var array<string,array{0:string,1:string,2:string}> Add-on pages taken out of the sidebar: slug => [title, capability, parent]. */
	private static array $addons = array();

	public static function register(): void {
		// Before add-ons (priority 10): a plugin earlier in the active list than this one must find the parent already there.
		add_action( 'admin_menu', array( self::class, 'add_page' ), 9 );
		add_action( 'admin_menu', array( self::class, 'collect_addons' ), PHP_INT_MAX );
		// Not on admin_menu: admin.php resolves an add-on's page hook through $submenu after it, so a page removed
		// there would not load. admin_head runs after that and before the sidebar is drawn.
		add_action( 'admin_head', array( self::class, 'hide_addons' ) );
		add_action( 'admin_page_access_denied', array( self::class, 'redirect_old' ) );
		add_action( 'load-toplevel_page_' . self::SLUG, array( self::class, 'redirect_tab' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue' ) );
	}

	public static function url(): string {
		return admin_url( 'admin.php?page=' . self::SLUG );
	}

	public static function add_page(): void {
		add_menu_page( 'AI With Me', 'AI With Me', 'edit_posts', self::SLUG, array( self::class, 'render' ), 'dashicons-format-chat', 81 );
	}

	/**
	 * On admin_menu, last: notes every add-on page under the menu, and the add-on pages More names that an older
	 * release still puts under Settings, for More to link to.
	 */
	public static function collect_addons(): void {
		global $submenu;
		foreach ( $submenu[ self::SLUG ] ?? array() as $item ) {
			if ( self::SLUG !== $item[2] ) {
				self::$addons[ $item[2] ] = array( wp_strip_all_tags( $item[0] ), $item[1], self::SLUG );
			}
		}
		foreach ( $submenu[ self::SETTINGS ] ?? array() as $item ) {
			if ( in_array( $item[2], array( self::AGENT_LOGIN, self::STORE_POSTS, self::MEMORY ), true ) ) {
				self::$addons[ $item[2] ] = array( wp_strip_all_tags( $item[0] ), $item[1], self::SETTINGS );
			}
		}
	}

	/**
	 * On admin_head: the add-on pages leave the sidebar; they stay registered, so their addresses still load. So does
	 * the copy of the page itself WordPress adds as the first item once an add-on registers, so the menu is one item.
	 */
	public static function hide_addons(): void {
		foreach ( self::$addons as $slug => $addon ) {
			remove_submenu_page( $addon[2], $slug );
		}
		remove_submenu_page( self::SLUG, self::SLUG );
	}

	/** On admin_page_access_denied: the old Settings address is no longer a page, so send it to the new one. */
	public static function redirect_old(): void {
		global $pagenow;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- compared with a fixed slug, nothing is done with it.
		if ( 'options-general.php' === $pagenow && isset( $_GET['page'] ) && self::OLD_SLUG === $_GET['page'] ) {
			wp_safe_redirect( self::url() );
			exit;
		}
	}

	/** On the page's load hook: the tabs are gone, so a saved ?tab= address goes to the page, Notes and Add-ons to More. */
	public static function redirect_tab(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- compared with fixed names, nothing is done with it.
		if ( isset( $_GET['tab'] ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			wp_safe_redirect( self::url() . ( in_array( $_GET['tab'], array( 'notes', 'addons' ), true ) ? '#more' : '' ) );
			exit;
		}
	}

	/** On admin_enqueue_scripts: the page's own style and script, on this page only. */
	public static function enqueue( string $hook ): void {
		if ( 'toplevel_page_' . self::SLUG !== $hook ) {
			return;
		}
		wp_enqueue_style( 'aiwm-admin', plugins_url( 'assets/admin.css', Plugin::FILE ), array(), Plugin::VERSION );
		wp_enqueue_script( 'aiwm-admin', plugins_url( 'assets/admin.js', Plugin::FILE ), array(), Plugin::VERSION, true );
	}

	public static function render(): void {
		$viewer = get_current_user_id();
		echo '<div class="wrap aiwm">';
		Connections::notice();
		Connections::has_live( $viewer ) ? self::connected( $viewer ) : self::first_run();
		self::more( $viewer );
		echo '</div>';
	}

	/** The display name of the user's first role, or '' when they have none (the roles array need not start at key 0). */
	public static function role_name( \WP_User $user ): string {
		$roles = $user->roles;
		$role  = reset( $roles );
		return false === $role || ! isset( wp_roles()->role_names[ $role ] ) ? '' : translate_user_role( wp_roles()->role_names[ $role ] );
	}

	/** Page A: the header, Connect an AI app, Your AI apps and Memory. */
	private static function connected( int $viewer ): void {
		printf(
			'<header class="aiwm-header"><div><h1>AI With Me</h1><p>%s</p></div><a href="#more" class="aiwm-more-link"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="12" cy="12" r="3"/><path d="%s"/></svg>%s</a></header>',
			esc_html__( 'Your AI apps remember you and work on this site.', 'ai-with-me' ),
			'M19.4 15a1.7 1.7 0 0 0 .3 1.8l.1.1a2 2 0 1 1-2.8 2.8l-.1-.1a1.7 1.7 0 0 0-1.8-.3 1.7 1.7 0 0 0-1 1.5V21a2 2 0 1 1-4 0v-.1a1.7 1.7 0 0 0-1.1-1.5 1.7 1.7 0 0 0-1.8.3l-.1.1a2 2 0 1 1-2.8-2.8l.1-.1a1.7 1.7 0 0 0 .3-1.8 1.7 1.7 0 0 0-1.5-1H3a2 2 0 1 1 0-4h.1a1.7 1.7 0 0 0 1.5-1.1 1.7 1.7 0 0 0-.3-1.8l-.1-.1a2 2 0 1 1 2.8-2.8l.1.1a1.7 1.7 0 0 0 1.8.3H9a1.7 1.7 0 0 0 1-1.5V3a2 2 0 1 1 4 0v.1a1.7 1.7 0 0 0 1 1.5 1.7 1.7 0 0 0 1.8-.3l.1-.1a2 2 0 1 1 2.8 2.8l-.1.1a1.7 1.7 0 0 0-.3 1.8V9a1.7 1.7 0 0 0 1.5 1H21a2 2 0 1 1 0 4h-.1a1.7 1.7 0 0 0-1.5 1z',
			esc_html__( 'More', 'ai-with-me' )
		);

		echo '<section id="connect" class="aiwm-card aiwm-connect" aria-labelledby="aiwm-connect-h" data-aiwm-picker>';
		printf( '<div class="aiwm-title"><h2 id="aiwm-connect-h">%s</h2><p>%s</p></div>', esc_html__( 'Connect an AI app', 'ai-with-me' ), esc_html__( 'Pick your app. It connects as you, with no sign-up and no new user.', 'ai-with-me' ) );
		$apps = Steps::apps();
		self::pills( array_keys( $apps ) );
		echo '<div class="aiwm-connect-body"><div class="aiwm-connect-main">';
		foreach ( $apps as $slug => $app ) {
			printf( '<ol class="aiwm-steps" data-app="%s"%s>', esc_attr( $slug ), array_key_first( $apps ) === $slug ? '' : ' hidden' );
			foreach ( $app['steps'] as $step ) {
				echo '<li>' . Steps::step( $step ) . '</li>'; // phpcs:ignore WordPress.Security.EscapeOutput -- escaped where built.
			}
			echo '</ol>' . Steps::note( $slug, array_key_first( $apps ) === $slug ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped where built.
		}
		echo Steps::address(); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped where built.
		$user = get_userdata( $viewer );
		/* translators: %s: the person's display name, as the Allow screen's "Signed in as" shows it. */
		echo self::learn_more( sprintf( esc_html__( 'This is your site\'s MCP address, the standard way AI apps reach a site. When the Allow screen (this site\'s own approval page) opens, check it says Signed in as %s. If a phone app asks for a Client ID, close that screen and connect from your computer.', 'ai-with-me' ), '<strong>' . esc_html( $user ? $user->display_name : '' ) . '</strong>' ), 'aiwm-connecting-as' ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped where built.
		// Part of the connect card that says what the app may do when it asks to be allowed.
		do_action( 'aiwm_connect_card_roles' );
		echo '</div>';
		$named = wp_sprintf( '%l', array_column( array_diff_key( $apps, array( 'other' => true ) ), 'name' ) );
		/* translators: %s: the AI apps' names, as a list. */
		$caption = esc_html( sprintf( __( 'On your phone? Scan to open the steps for %s, or any other app, with the address ready to copy.', 'ai-with-me' ), $named ) ) . self::learn_more( esc_html__( 'ChatGPT, Claude, Gemini and Grok add connectors on the web first, then they work on the phone.', 'ai-with-me' ) );
		$codes   = self::qr_codes( array_keys( $apps ), $caption );
		echo '' === $codes ? '' : '<div class="aiwm-qr-slot">' . $codes . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput -- escaped where built.
		echo '</div></section>';

		$rows  = Connections::rows( $viewer );
		$intro = __( 'May do: the most this app can do on your site. It saves as soon as you pick.', 'ai-with-me' );
		$more  = __( 'Each connection keeps what it was given when it connected, so two rows for one app can differ. A greyed role under May do is above what the app\'s person can do. Acts as: whose account the app uses. Only that person can widen what it does, not an administrator. To have an app act as you, connect it again while signed in as yourself.', 'ai-with-me' );
		if ( Features::is_on( 'publish' ) ) {
			$more .= ' ' . __( 'Publishing is its own switch, separate from May do: only the person an app acts as can turn it on, since it publishes under their name, with Let it publish next to the app. No Let it publish? The app acts as someone else, and only they see it. Can\'t publish yet means its May do doesn\'t include publishing, or its switch is off.', 'ai-with-me' );
		}
		printf( '<section id="aiwm-apps" class="aiwm-card aiwm-apps" aria-labelledby="aiwm-apps-h"><div class="aiwm-title"><h2 id="aiwm-apps-h">%s</h2><p>%s</p>%s</div>', esc_html__( 'Your AI apps', 'ai-with-me' ), esc_html( $intro ), self::learn_more( esc_html( $more ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped where built.
		echo '<div class="aiwm-app-list">';
		foreach ( $rows as $row ) {
			printf(
				'<div class="aiwm-app-row"><span class="aiwm-app-name">%s%s%s</span><span class="aiwm-app-when">%s</span><span class="aiwm-app-controls">%s</span><span class="aiwm-app-disconnect">%s%s</span></div>',
				esc_html( $row['app'] ),
				self::acts_as( $row ), // phpcs:ignore WordPress.Security.EscapeOutput -- escaped where built.
				Connections::reconnect_link( $row ), // phpcs:ignore WordPress.Security.EscapeOutput -- escaped where built.
				esc_html( Connections::last_used( $row['last_used'] ) ),
				Connections::row_controls( $row ), // phpcs:ignore WordPress.Security.EscapeOutput -- escaped where built.
				Connections::disconnect_button( $row ), // phpcs:ignore WordPress.Security.EscapeOutput -- escaped where built.
				Connections::disconnect_all_button( $row ) // phpcs:ignore WordPress.Security.EscapeOutput -- escaped where built.
			);
			if ( $row['total'] > 1 ) {
				self::older_grants( $row );
			}
		}
		echo '</div></section>';

		$count = self::notes_count( $viewer );
		$text  = null === $count
			? __( 'Notes your AI apps saved are kept on this site.', 'ai-with-me' )
			/* translators: %s: how many notes. */
			: sprintf( _n( '%s note your AI apps saved, kept on this site.', '%s notes your AI apps saved, kept on this site.', $count, 'ai-with-me' ), number_format_i18n( $count ) );
		printf(
			'<section class="aiwm-card aiwm-memory" aria-labelledby="aiwm-mem-h"><div class="aiwm-title"><h2 id="aiwm-mem-h">%s</h2><p>%s</p>%s</div><a class="aiwm-soft-button" href="%s">%s</a></section>',
			esc_html__( 'Memory', 'ai-with-me' ),
			esc_html( $text ),
			self::learn_more( esc_html__( 'Apps given memory when they connected can read and add to them. The Memory add-on adds Site memory to this menu, for notes your team approves, and Note storage sets where all notes are kept.', 'ai-with-me' ) ), // phpcs:ignore WordPress.Security.EscapeOutput -- escaped where built.
			'#aiwm-notes',
			esc_html__( 'See notes', 'ai-with-me' )
		);
	}

	/** A Learn more disclosure around $html (escaped), with an extra class when given. */
	private static function learn_more( string $html, string $css_class = '' ): string {
		return '<details class="aiwm-learn' . ( '' === $css_class ? '' : ' ' . esc_attr( $css_class ) ) . '"><summary>' . esc_html__( 'Learn more', 'ai-with-me' ) . '</summary><p>' . $html . '</p></details>';
	}

	/** "Acts as <name>": whose account the app works as, on every row ($row as Connections::rows() returns it, or a grant). */
	private static function acts_as( array $row ): string {
		/* translators: %s: a person's display name. */
		return '<span class="aiwm-muted">' . esc_html( sprintf( __( 'Acts as %s', 'ai-with-me' ), $row['user'] ) ) . '</span>';
	}

	/**
	 * The older live grants that share a name row's name, folded, the same client's and other clients' alike: each its
	 * own row with the name, whose account, when it connected and was last used, its own controls and Disconnect.
	 */
	private static function older_grants( array $row ): void {
		$older = array_slice( $row['grants'], 1 );
		/* translators: %d: how many older connections. */
		printf( '<details class="aiwm-fold"><summary>%s</summary>', esc_html( sprintf( _n( '%d older connection', '%d older connections', count( $older ), 'ai-with-me' ), count( $older ) ) ) );
		foreach ( $older as $c ) {
			printf(
				'<div class="aiwm-app-row aiwm-folded"><span class="aiwm-app-name">%s%s%s</span><span class="aiwm-app-when">%s<br>%s</span><span class="aiwm-app-controls">%s</span><span class="aiwm-app-disconnect">%s</span></div>',
				esc_html( $c['app'] ),
				self::acts_as( $c ), // phpcs:ignore WordPress.Security.EscapeOutput -- escaped where built.
				Connections::reconnect_link( $c ), // phpcs:ignore WordPress.Security.EscapeOutput -- escaped where built.
				/* translators: %s: a date and time. */
				esc_html( sprintf( __( 'Connected %s', 'ai-with-me' ), wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) strtotime( $c['connected'] . ' UTC' ) ) ) ),
				esc_html( Connections::last_used( $c['last_used'] ) ),
				Connections::row_controls( $c ), // phpcs:ignore WordPress.Security.EscapeOutput -- escaped where built.
				Connections::disconnect_button( $c ) // phpcs:ignore WordPress.Security.EscapeOutput -- escaped where built.
			);
		}
		echo '</details>';
	}

	/** Page B: no connection yet, so three steps, and the page moves on by itself once one arrives. */
	private static function first_run(): void {
		$apps = array_intersect_key( Steps::apps(), array_flip( self::FIRST_RUN_APPS ) );
		printf(
			'<div class="aiwm-first" data-aiwm-picker data-aiwm-poll="%s" data-aiwm-nonce="%s"><div class="aiwm-first-title"><h1>%s</h1><p>%s</p></div><ol class="aiwm-first-steps">',
			esc_url( admin_url( 'admin-ajax.php' ) ),
			esc_attr( wp_create_nonce( 'aiwm_connected' ) ),
			esc_html__( 'Bring your AI to your site.', 'ai-with-me' ),
			esc_html__( 'Three steps. About a minute.', 'ai-with-me' )
		);
		printf( '<li><span class="aiwm-step-n">1</span><h2>%s</h2>', esc_html__( 'Pick your app', 'ai-with-me' ) );
		self::pills( array_keys( $apps ) );
		$name = '<span data-aiwm-name>' . esc_html( reset( $apps )['name'] ) . '</span>';
		/* translators: %s: an AI app's name. */
		printf( '</li><li><span class="aiwm-step-n">2</span><h2>%s</h2>', sprintf( esc_html__( 'Paste this in %s, then come back here', 'ai-with-me' ), $name ) ); // phpcs:ignore WordPress.Security.EscapeOutput -- $name is fixed markup.
		foreach ( $apps as $slug => $app ) {
			printf( '<p class="aiwm-muted" data-app="%s"%s>%s</p>', esc_attr( $slug ), array_key_first( $apps ) === $slug ? '' : ' hidden', esc_html( (string) $app['hint'] ) );
		}
		printf(
			'<button type="button" class="aiwm-primary" data-aiwm-copy="%s" data-aiwm-copied="%s">%s</button>',
			esc_attr( \AIWithMe\Mcp\Server::url() ),
			esc_attr__( 'Copied', 'ai-with-me' ),
			esc_html__( 'Copy address', 'ai-with-me' )
		);
		$codes = self::qr_codes( array_keys( $apps ), '' );
		if ( '' !== $codes ) {
			printf(
				'<p class="aiwm-small">%s <button type="button" class="aiwm-link" data-aiwm-toggle="aiwm-first-qr">%s</button></p><div id="aiwm-first-qr" hidden>%s</div>',
				esc_html__( 'On your phone?', 'ai-with-me' ),
				esc_html__( 'Scan the code', 'ai-with-me' ),
				$codes // phpcs:ignore WordPress.Security.EscapeOutput -- escaped where built.
			);
		}
		printf(
			'</li><li><span class="aiwm-step-n">3</span><h2>%s</h2><p class="aiwm-muted">%s</p></li></ol><div role="status" class="aiwm-status"><span aria-hidden="true"></span><span>%s</span></div></div>',
			esc_html__( 'Allow it', 'ai-with-me' ),
			/* translators: %s: an AI app's name. */
			sprintf( esc_html__( "You'll see an Allow screen. Choose what %s may do: write drafts, publish, edit anything, or everything you can. No email, no extra user.", 'ai-with-me' ), $name ), // phpcs:ignore WordPress.Security.EscapeOutput -- $name is fixed markup.
			/* translators: %s: an AI app's name. */
			sprintf( esc_html__( 'Waiting for %s… this page moves on by itself when it connects.', 'ai-with-me' ), $name ) // phpcs:ignore WordPress.Security.EscapeOutput -- $name is fixed markup.
		);
	}

	/**
	 * The app pills; the first is chosen.
	 *
	 * @param list<string> $slugs App slugs from Steps::apps().
	 */
	private static function pills( array $slugs ): void {
		$apps = Steps::apps();
		echo '<div role="tablist" aria-label="' . esc_attr__( 'AI app', 'ai-with-me' ) . '" class="aiwm-pills">';
		foreach ( $slugs as $i => $slug ) {
			printf( '<button type="button" role="tab" class="aiwm-pill" aria-selected="%s" data-aiwm-pick="%s" data-aiwm-label="%s">%s</button>', 0 === $i ? 'true' : 'false', esc_attr( $slug ), esc_attr( $apps[ $slug ]['name'] ), esc_html( $apps[ $slug ]['name'] ) );
		}
		echo '</div>';
	}

	/**
	 * One QR code per app with its caption, all but the first hidden. An app whose address is too long for a code gets
	 * nothing, caption included; '' when no app has one.
	 *
	 * @param list<string> $slugs   App slugs.
	 * @param string       $caption Escaped caption, or ''.
	 */
	private static function qr_codes( array $slugs, string $caption ): string {
		$out = '';
		foreach ( $slugs as $i => $slug ) {
			$svg  = Steps::qr( $slug );
			$out .= '' === $svg ? '' : sprintf( '<div class="aiwm-qr" data-app="%s"%s>%s%s</div>', esc_attr( $slug ), 0 === $i ? '' : ' hidden', $svg, '' === $caption ? '' : '<div class="aiwm-qr-caption">' . $caption . '</div>' );
		}
		return $out;
	}

	/** The most notes the list shows, newest first. */
	private const NOTES_SHOWN = 50;

	/**
	 * The stores of the switched-on features that keep notes, or null when one uses a store other than the site's own
	 * tables, which this page does not read.
	 *
	 * @return list<\AIWithMe\Store\Store>|null
	 */
	private static function note_stores(): ?array {
		$stores = array();
		foreach ( Features::all() as $f ) {
			if ( null === Features::store_fields( $f['id'] ) || ! Features::is_on( $f['id'] ) ) {
				continue;
			}
			if ( Stores::DEFAULT !== Stores::active( $f['id'] ) || ! Stores::has_provider( Stores::DEFAULT ) ) {
				return null;
			}
			$stores[] = Stores::for( $f['id'] );
		}
		return $stores;
	}

	/**
	 * How many of $viewer's notes the switched-on features keep, or null when that cannot be counted: no feature keeps notes, one
	 * uses a store other than the site's own tables, or the count fails.
	 */
	private static function notes_count( int $viewer ): ?int {
		$stores = self::note_stores();
		if ( null === $stores || array() === $stores ) {
			return null;
		}
		$n = 0;
		foreach ( $stores as $store ) {
			$count = $store->count( array( 'owner' => $viewer ) );
			if ( is_wp_error( $count ) ) {
				return null;
			}
			$n += $count;
		}
		return $n;
	}

	/**
	 * $viewer's newest notes, newest first, one more than the list shows so it can say there are more; or null when
	 * they cannot be read here (as notes_count()).
	 *
	 * @return list<\AIWithMe\Store\Record>|null
	 */
	private static function notes_list( int $viewer ): ?array {
		$stores = self::note_stores();
		if ( null === $stores || array() === $stores ) {
			return null;
		}
		$notes = array();
		foreach ( $stores as $store ) {
			$found = $store->query( array( 'owner' => $viewer ), self::NOTES_SHOWN + 1 );
			if ( is_wp_error( $found ) ) {
				return null;
			}
			$notes = array_merge( $notes, $found );
		}
		usort( $notes, static fn( $a, $b ) => strcmp( $b->updated, $a->updated ) );
		return array_slice( $notes, 0, self::NOTES_SHOWN + 1 );
	}

	/** Your notes: the viewer's own, newest first, each with its text, topics and date; or why there are none. */
	private static function your_notes( int $viewer ): void {
		$notes = self::notes_list( $viewer );
		if ( null === $notes ) {
			echo '<p>' . esc_html__( 'Your notes cannot be listed here.', 'ai-with-me' ) . '</p>';
			return;
		}
		if ( array() === $notes ) {
			echo '<p>' . esc_html__( 'No notes yet. When an AI app saves a note, it shows here.', 'ai-with-me' ) . '</p>';
			return;
		}
		echo '<ul class="aiwm-notes-list">';
		foreach ( array_slice( $notes, 0, self::NOTES_SHOWN ) as $note ) {
			$topics = is_array( $note->fields['topics'] ?? null ) ? implode( ', ', $note->fields['topics'] ) : '';
			$date   = wp_date( (string) get_option( 'date_format' ), (int) strtotime( $note->updated . ' UTC' ) );
			printf( '<li><p class="aiwm-note-text">%s</p><p class="aiwm-muted">%s</p></li>', esc_html( $note->body ), esc_html( '' === $topics ? $date : $topics . ' · ' . $date ) );
		}
		echo '</ul>';
		if ( count( $notes ) > self::NOTES_SHOWN ) {
			/* translators: %d: how many notes are shown. */
			echo '<p>' . esc_html( sprintf( __( 'Showing your newest %d.', 'ai-with-me' ), self::NOTES_SHOWN ) ) . '</p>';
		}
	}

	/** More: everything else, one plain section each. */
	private static function more( int $viewer ): void {
		echo '<section id="more" class="aiwm-more">';
		printf( '<details id="aiwm-notes"><summary>%s</summary>', esc_html__( 'Your notes', 'ai-with-me' ) );
		self::your_notes( $viewer );
		self::notes();
		do_action( 'aiwm_notes_page' );
		$posts = self::addon_link( self::STORE_POSTS );
		if ( '' !== $posts ) {
			printf( '<p><a href="%s">%s</a></p>', esc_url( $posts ), esc_html( self::$addons[ self::STORE_POSTS ][0] ) );
		}
		echo '</details>';

		printf( '<details id="aiwm-addons"><summary>%s</summary>', esc_html__( 'Add-ons', 'ai-with-me' ) );
		self::addons();
		echo '</details>';

		$sign_in = self::addon_link( self::AGENT_LOGIN );
		if ( '' !== $sign_in ) {
			printf( '<a class="aiwm-more-row" href="%s">%s<span>%s</span></a>', esc_url( $sign_in ), esc_html__( 'Agent sign-in', 'ai-with-me' ), esc_html__( 'For an AI that opens your site in its own browser, instead of connecting as an app.', 'ai-with-me' ) );
		}

		ob_start();
		Publish::render_record( $viewer );
		$record = (string) ob_get_clean();
		printf(
			'<details id="aiwm-undo"><summary>%s</summary><p>%s</p>%s</details>',
			esc_html__( 'Undo what an AI published', 'ai-with-me' ),
			esc_html__( 'Posts an app published itself. A post made from a team note in Site memory is listed there instead.', 'ai-with-me' ),
			'' === $record ? '<p>' . esc_html__( 'Nothing an AI app published is listed yet.', 'ai-with-me' ) . '</p>' : $record // phpcs:ignore WordPress.Security.EscapeOutput -- escaped where built.
		);
		if ( current_user_can( 'manage_options' ) ) {
			printf( '<details id="aiwm-features"><summary>%s</summary>', esc_html__( 'Features', 'ai-with-me' ) );
			Connections::features_form();
			echo '</details>';
		}
		echo '</section>';
	}

	private static function notes(): void {
		$any = false;
		foreach ( Features::all() as $f ) {
			if ( null === Features::store_fields( $f['id'] ) || ! Features::is_on( $f['id'] ) ) {
				continue;
			}
			$any   = true;
			$store = Stores::active( $f['id'] );
			/* translators: %s: where notes are kept. */
			$saved = Stores::DEFAULT === $store ? __( "notes are kept in this site's database, until another store is chosen for them.", 'ai-with-me' ) : sprintf( __( 'notes are kept in %s.', 'ai-with-me' ), $store );
			if ( ! Stores::has_provider( $store ) ) {
				/* translators: %s: the name of a store. */
				$saved = sprintf( __( 'notes are kept in a store that is not available right now (its add-on may be inactive): %s', 'ai-with-me' ), $store );
			}
			printf( '<p><strong>%s</strong>: %s</p>', esc_html( $f['label'] ), esc_html( $saved ) );
		}
		echo '<p>' . ( $any // phpcs:ignore WordPress.Security.EscapeOutput -- escaped here.
			? esc_html__( 'A store add-on changes this only once it is chosen for a feature on its own page: Note storage in this menu for posts, or Settings, AI With Me: GitHub.', 'ai-with-me' )
			: esc_html__( 'No feature that keeps notes is switched on yet. When one is (for example the Memory add-on), this says where its notes are saved.', 'ai-with-me' ) ) . '</p>';
	}

	/**
	 * Our add-ons, each Installed (linked to its page when the viewer may open it; Memory to Your notes) or Not
	 * installed, then any other add-on page under the menu. Installed means its plugin is active, by folder name, or
	 * its page is registered.
	 */
	private static function addons(): void {
		$active = array_map( 'dirname', array_merge( (array) get_option( 'active_plugins', array() ), array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) ) );
		$ours   = array(
			self::MEMORY      => __( 'Memory', 'ai-with-me' ),
			self::STORE_POSTS => __( 'Note storage', 'ai-with-me' ),
			self::AGENT_LOGIN => __( 'Agent sign-in', 'ai-with-me' ),
		);
		$links  = '';
		foreach ( $ours as $slug => $name ) {
			$on     = in_array( $slug, $active, true ) || isset( self::$addons[ $slug ] );
			$link   = self::MEMORY === $slug ? '#aiwm-notes' : self::addon_link( $slug );
			$links .= sprintf(
				'<li>%s <span class="aiwm-muted">%s</span></li>',
				$on && '' !== $link ? '<a href="' . esc_url( $link ) . '">' . esc_html( $name ) . '</a>' : esc_html( $name ),
				$on ? esc_html__( 'Installed', 'ai-with-me' ) : esc_html__( 'Not installed', 'ai-with-me' )
			);
		}
		foreach ( array_diff_key( self::$addons, $ours ) as $slug => $addon ) {
			if ( current_user_can( $addon[1] ) ) {
				$links .= sprintf( '<li><a href="%s">%s</a> <span class="aiwm-muted">%s</span></li>', esc_url( self::addon_url( $slug ) ), esc_html( $addon[0] ), esc_html__( 'Installed', 'ai-with-me' ) );
			}
		}
		printf(
			'<p>%s</p><ul class="aiwm-addon-list">%s</ul><p><a href="https://ai-with-me.com/add-ons/">%s</a></p>',
			esc_html__( 'An add-on is a plugin that gives your AI app more to do, or changes how AI With Me works.', 'ai-with-me' ),
			$links, // phpcs:ignore WordPress.Security.EscapeOutput -- escaped above.
			esc_html__( 'Find add-ons', 'ai-with-me' )
		);
	}

	/** An add-on page's address, when it is registered under the menu and the viewer may open it; else ''. */
	private static function addon_link( string $slug ): string {
		return isset( self::$addons[ $slug ] ) && current_user_can( self::$addons[ $slug ][1] ) ? self::addon_url( $slug ) : '';
	}

	/** The address of an add-on's page: a file slug such as edit.php?post_type=x is its own address. */
	private static function addon_url( string $slug ): string {
		if ( str_contains( $slug, '.php' ) ) {
			return admin_url( $slug );
		}
		return admin_url( ( self::SETTINGS === ( self::$addons[ $slug ][2] ?? '' ) ? self::SETTINGS : 'admin.php' ) . '?page=' . $slug );
	}
}
