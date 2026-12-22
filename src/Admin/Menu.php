<?php
/**
 * The AI With Me page: one menu item, one page in tabs, each a plain link with its own &tab= address (#176). Your AI
 * apps opens first: one box to connect an app and see what is connected (#317). Add-on pages stay registered but
 * leave the sidebar; More links to them. Memory is one tab: the Memory add-on adds its team parts to it (#302).
 *
 * @package AIWithMe
 */

namespace AIWithMe\Admin;

use AIWithMe\Abilities\FeaturedImage;
use AIWithMe\Abilities\Publish;
use AIWithMe\Abilities\Settings;
use AIWithMe\Abilities\Writes;
use AIWithMe\Features;
use AIWithMe\OAuth\Expiry;
use AIWithMe\Plugin;
use AIWithMe\Store\Record;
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
	public const MEMORY_HOOK = 'aiwm_memory_page'; // On the Memory tab after Your notes, with the viewer's id: the Memory add-on's team parts, never a tab (#302).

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
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue' ) );
		// The next step right after activating, on the plugin's own row (#192).
		add_filter( 'plugin_action_links_' . plugin_basename( Plugin::FILE ), fn( $links ) => array_merge( array( '<a href="' . esc_url( self::url( 'apps' ) ) . '">' . esc_html__( 'Connect an AI app', 'ai-with-me' ) . '</a>' ), $links ) );
	}

	/** The page's address, or one tab's. */
	public static function url( string $tab = '' ): string {
		return admin_url( 'admin.php?page=' . self::SLUG . ( '' === $tab ? '' : '&tab=' . $tab ) );
	}

	/** Your AI apps with $slug's pill picked. */
	public static function pill_url( string $slug ): string {
		return add_query_arg( 'app', $slug, self::url( 'apps' ) );
	}

	/** The pill a connection of $app sits under: an agent's own sign-in, and a name no listed app has, sit under Other. */
	public static function pill_of( string $app, bool $outside ): string {
		$apps  = Steps::apps();
		$named = array_combine( array_map( 'strtolower', array_column( $apps, 'name' ) ), array_keys( $apps ) );
		return $outside ? (string) array_key_last( $apps ) : ( $named[ strtolower( $app ) ] ?? (string) array_key_last( $apps ) );
	}

	/** $asked as a pill's slug when it is one of Steps::apps() (Other is one), else ''. */
	public static function pill( mixed $asked ): string {
		$asked = is_string( $asked ) ? sanitize_key( wp_unslash( $asked ) ) : '';
		return isset( Steps::apps()[ $asked ] ) ? $asked : '';
	}

	public static function add_page(): void {
		add_menu_page( 'AI With Me', 'AI With Me', 'edit_posts', self::SLUG, array( self::class, 'render' ), 'dashicons-format-chat', 81 );
	}

	/** On admin_menu, last: notes each add-on page under the menu, and those More names an older release puts under Settings. */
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

	/** On admin_head: add-on pages, and WordPress's copy of this page, leave the sidebar but stay registered, so they load. */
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

	/** On admin_enqueue_scripts: the page's own style and script, on this page only. */
	public static function enqueue( string $hook ): void {
		if ( 'toplevel_page_' . self::SLUG !== $hook ) {
			return;
		}
		wp_enqueue_style( 'aiwm-admin', plugins_url( 'assets/admin.css', Plugin::FILE ), array(), Plugin::VERSION );
		wp_enqueue_script( 'aiwm-admin', plugins_url( 'assets/admin.js', Plugin::FILE ), array(), Plugin::VERSION, true );
	}

	/** The tabs, in order, id => label; Features only for an administrator. */
	private static function tabs(): array {
		$waiting = (int) apply_filters( 'aiwm_memory_tab_count', 0 ); // What the Memory add-on has waiting for this viewer to approve (#302).
		$tabs    = array(
			'apps'   => __( 'Your AI apps', 'ai-with-me' ),
			'memory' => 0 < $waiting ? sprintf( /* translators: %s: how many suggestions wait for approval. */ __( 'Memory (%s waiting)', 'ai-with-me' ), number_format_i18n( $waiting ) ) : __( 'Memory', 'ai-with-me' ),
		);
		return $tabs + ( current_user_can( 'manage_options' ) ? array( 'features' => __( 'Settings', 'ai-with-me' ) ) : array() ) + array( 'more' => __( 'More', 'ai-with-me' ) );
	}

	/** The ?tab= asked for (an older notes or addons address is now Memory or More), else Your AI apps. */
	public static function tab(): string {
		$asked = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- which tab to show, nothing more.
		$asked = 'notes' === $asked ? 'memory' : ( 'addons' === $asked ? 'more' : $asked );
		return isset( self::tabs()[ $asked ] ) ? $asked : 'apps';
	}

	public static function render(): void {
		$viewer = get_current_user_id();
		$tab    = self::tab();
		printf( '<div class="wrap aiwm"><header class="aiwm-header"><div><h1>AI With Me</h1><p>%s</p></div></header><nav class="aiwm-tabs" aria-label="%s">', esc_html__( 'Your AI apps remember you and work on this site.', 'ai-with-me' ), esc_attr__( 'AI With Me sections', 'ai-with-me' ) );
		foreach ( self::tabs() as $id => $label ) {
			printf( '<a class="aiwm-tab" href="%s"%s>%s</a>', esc_url( self::url( $id ) ), $tab === $id ? ' aria-current="page"' : '', esc_html( $label ) );
		}
		echo '</nav>';
		Connections::notice();
		echo 'apps' === $tab ? Health::connect_notice() : ''; // phpcs:ignore WordPress.Security.EscapeOutput -- escaped where built.
		match ( $tab ) {
			'apps'     => self::apps( $viewer ),
			'memory'   => self::memory( $viewer ),
			'features' => self::features(),
			default    => self::more( $viewer ),
		};
		echo '</div>';
	}

	/** The display name of the user's first role, or '' when they have none (the roles array need not start at key 0). */
	public static function role_name( \WP_User $user ): string {
		$roles = $user->roles;
		$role  = reset( $roles );
		return false === $role || ! isset( wp_roles()->role_names[ $role ] ) ? '' : translate_user_role( wp_roles()->role_names[ $role ] );
	}

	/**
	 * Your AI apps, one box as the service's Home (#317): the pills, the chosen app's steps, address, Client ID and QR code,
	 * and under a connected app its connections. The chosen pill is the one ?app= names, else the first connected, else the
	 * first; the picker switches the rest in place.
	 */
	private static function apps( int $viewer ): void {
		$apps  = Steps::apps();
		$other = (string) array_key_last( $apps ); // Other, last.
		$mine  = array();
		foreach ( Connections::rows( $viewer ) as $row ) {
			$mine[ self::pill_of( $row['app'], ! empty( $row['outside'] ) ) ][] = $row;
		}
		$asked  = self::pill( wp_unslash( $_GET['app'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- which pill to show, sanitized in pill().
		$chosen = '' !== $asked ? $asked : (string) ( array_key_first( array_intersect_key( $apps, $mine ) ) ?? array_key_first( $apps ) );
		$more   = __( 'May do: the most this app can do on your site. Pick, then press Save. Acts as: an app works as the person who connected it, so it can do only what they can.', 'ai-with-me' ) . ' ' . __( 'Each connection keeps what it was given when it connected, so two rows for one app can differ. A greyed role under May do is above what the app\'s person can do. Acts as: whose account the app uses. Only that person can widen what it does, not an administrator. To have an app act as you, connect it again while signed in as yourself.', 'ai-with-me' );
		if ( Features::is_on( 'publish' ) ) {
			$more .= ' ' . __( 'Publishing is its own switch, separate from May do: only the person an app acts as can turn it on, since it publishes under their name, with Let it publish on its row under Your AI apps, and Stop publishing to turn it off. No Let it publish? The app acts as someone else, and only they see it. Publishing is off means its May do doesn\'t include publishing, or its switch is off.', 'ai-with-me' );
		}
		printf( '<section id="aiwm-apps" class="aiwm-card aiwm-connect" aria-labelledby="aiwm-apps-h" data-aiwm-picker><div class="aiwm-title"><h2 id="aiwm-apps-h">%s</h2><p>%s</p>%s</div>', esc_html__( 'Your AI apps', 'ai-with-me' ), esc_html__( 'Copy this, or pick your app for its steps. It connects as whoever signs in on the Allow screen.', 'ai-with-me' ), self::learn_more( __( 'What May do and Acts as mean', 'ai-with-me' ), esc_html( $more ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped where built.
		echo Steps::prompt(); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped where built.
		// #362, as the hosted Home with its pills kept in view (the lead's ruling): the prompt, the pills, then a fold with
		// each app's note and numbered steps, the address and the QR code beside them. It opens on a pick, an app asked
		// for, or a connected app, so no connection's controls hide.
		self::pills( $apps, $chosen, $mine );
		printf( '<details class="aiwm-appsteps"%s><summary>%s</summary><div class="aiwm-connect-body"><div class="aiwm-connect-main">', '' !== $asked || array() !== $mine ? ' open' : '', esc_html__( 'Step by step for each app', 'ai-with-me' ) );
		foreach ( $apps as $slug => $app ) {
			echo Steps::note( $slug, $chosen === $slug ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped where built.
			printf( '<ol class="aiwm-steps" data-app="%s"%s>', esc_attr( $slug ), $chosen === $slug ? '' : ' hidden' );
			foreach ( $app['steps'] as $step ) {
				echo '<li>' . Steps::step( $step ) . '</li>'; // phpcs:ignore WordPress.Security.EscapeOutput -- escaped where built.
			}
			echo '</ol>';
		}
		echo Steps::address(); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped where built.
		foreach ( array_keys( $apps ) as $slug ) {
			echo Steps::client_id( $slug, $chosen === $slug, true ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped where built.
		}
		$user = get_userdata( $viewer );
		/* translators: %s: the person's display name, as the Allow screen's "Signed in as" shows it. */
		echo self::learn_more( __( 'What this address is', 'ai-with-me' ), sprintf( esc_html__( 'This is your site\'s MCP address, the standard way AI apps reach a site. When the Allow screen (this site\'s own approval page) opens, check it says Signed in as %s.', 'ai-with-me' ), '<strong>' . esc_html( $user ? $user->display_name : '' ) . '</strong>' ), 'aiwm-connecting-as' ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped where built.
		// For an add-on's part of the connect card. Core puts no role choice here: the Allow screen is where it's made (#228).
		do_action( 'aiwm_connect_card_roles' );
		echo '</div>';
		$codes = self::qr_codes( array_keys( $apps ), $chosen, esc_html__( 'On your phone? Scan to open these steps.', 'ai-with-me' ) );
		echo '' === $codes ? '' : '<div class="aiwm-qr-slot">' . $codes . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput -- escaped where built.
		echo '</div></details>';
		foreach ( $mine as $slug => $rows ) { // Below one rule, and switched with its pill.
			printf( '<div class="aiwm-conn" data-app="%s"%s>%s</div>', esc_attr( $slug ), $chosen === $slug ? '' : ' hidden', self::connected_block( $rows, $slug, $other ) ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped where built.
		}
		echo '</section>';
	}

	/**
	 * A connected app's block, escaped: one connection's line, controls and buttons; or a list of them. Several of one app
	 * are each headed by the day they connected; Other's are each named as they named themselves, an agent's own sign-in
	 * tagged. In any list, a line every item says is said once, above it; of where publishing stands, only the words move,
	 * since each item's button acts on its own connection.
	 */
	private static function connected_block( array $rows, string $slug, string $other ): string {
		$all = array();
		foreach ( $rows as $row ) { // The newest of each name keeps its Reconnect and Disconnect all, as its row did (#221).
			foreach ( $row['grants'] as $i => $c ) {
				$all[] = $c + array(
					'top'  => 0 === $i ? $row + array( 'pill' => $slug ) : null,
					'pill' => $slug, // Its forms return to this pill.
				);
			}
		}
		$many   = count( $all ) > 1;
		$dated  = $many && $other !== $slug;
		$shared = $many ? array_intersect( ...array_map( array( self::class, 'says' ), $all ) ) : array();
		$words  = array_unique( array_map( array( Connections::class, 'publishing_words' ), $all ) );
		$lift   = $many && 1 === count( $words ) && '' !== reset( $words );
		$back   = self::pill_url( $slug );
		$one    = fn( array $c ): string => '<p class="aiwm-muted">' . esc_html( self::used( $c, $dated ) ) . '</p>' . Expiry::line( $c ) . implode( '', array_diff( self::says( $c ), $shared ) ) . Connections::row_controls( $c, ! $lift )
			. '<div class="aiwm-acts">' . ( null !== $c['top'] && get_current_user_id() === $c['user_id'] ? Connections::reconnect_link( $c ) . Connections::reconnect_button( $c ) : '' ) . Connections::disconnect_button( $c, $back ) . ( null === $c['top'] ? '' : Connections::disconnect_all_button( $c['top'], $back ) ) . '</div>';
		if ( 1 === count( $all ) && $other !== $slug ) {
			return $one( $all[0] );
		}
		$items = '';
		foreach ( $all as $c ) {
			/* translators: 1: an AI app's name, 2: the day it connected. */
			$items .= sprintf( '<li><p><strong>%s</strong>%s</p>%s</li>', esc_html( $dated ? sprintf( __( '%1$s, connected %2$s', 'ai-with-me' ), $c['app'], self::day( $c['connected'] ) ) : $c['app'] ), $c['outside'] ? ' <span class="aiwm-tag">' . esc_html__( 'Agent sign-in', 'ai-with-me' ) . '</span>' : '', $one( $c ) );
		}
		return implode( '', $shared ) . ( $lift ? '<p class="description aiwm-publishing">' . esc_html( reset( $words ) ) . '</p>' : '' ) . '<ul class="aiwm-conn-list">' . $items . '</ul>';
	}

	/** The lines a connection says of itself: whose account it acts as and, on someone else's, who can reconnect it. */
	private static function says( array $c ): array {
		return array_filter( array( self::acts_as( $c ), null !== $c['top'] && get_current_user_id() !== $c['user_id'] ? '<p>' . Connections::reconnect_link( $c ) . '</p>' : '' ) );
	}

	/** Memory: how many notes, then the viewer's own notes and where they are kept. */
	private static function memory( int $viewer ): void {
		$count = self::notes_count( $viewer );
		$text  = ( null === $count ? __( 'Your own notes, saved by your AI apps.', 'ai-with-me' )
			/* translators: %s: how many notes. */
			: sprintf( _n( 'You have %s note of your own, saved by your AI apps.', 'You have %s notes of your own, saved by your AI apps.', $count, 'ai-with-me' ), number_format_i18n( $count ) ) );
		printf(
			'<section class="aiwm-card aiwm-memory" aria-labelledby="aiwm-mem-h"><div class="aiwm-title"><h2 id="aiwm-mem-h">%s</h2><p>%s</p>%s</div></section>',
			esc_html__( 'Memory', 'ai-with-me' ),
			array() === self::note_stores() ? sprintf( /* translators: %s: "Memory add-on", linked to its page. */ esc_html__( 'Saving notes needs the %s. Once an administrator switches Memory on under Settings, connect your app again so it can save and recall notes.', 'ai-with-me' ), '<a href="https://ai-with-me.com/add-ons/">' . esc_html__( 'Memory add-on', 'ai-with-me' ) . '</a>' ) : esc_html( $text ), // #289: with nothing keeping notes, say what's needed.
			self::learn_more( __( 'How your notes work', 'ai-with-me' ), esc_html__( 'Apps given memory when they connected can read and add to them. The Memory add-on adds team notes and skills to this tab, for notes your team approves, and Note storage sets where all notes are kept.', 'ai-with-me' ) ), // phpcs:ignore WordPress.Security.EscapeOutput -- escaped where built.
		);
		/* translators: %s: how many notes of their own the viewer has. */
		$heading = null !== $count && $count > 0 ? sprintf( __( 'Your notes (%s)', 'ai-with-me' ), number_format_i18n( $count ) ) : __( 'Your notes', 'ai-with-me' ); // The count in the heading, as #325's tables do.
		printf( '<section id="aiwm-notes" class="aiwm-card aiwm-notes" aria-labelledby="aiwm-notes-h"><h2 id="aiwm-notes-h">%s</h2>', esc_html( $heading ) );
		self::your_notes( $viewer );
		self::notes();
		do_action( 'aiwm_notes_page' );
		$posts = self::addon_link( self::STORE_POSTS );
		if ( '' !== $posts ) {
			printf( '<p><a href="%s">%s</a></p>', esc_url( $posts ), esc_html( self::$addons[ self::STORE_POSTS ][0] ) );
		}
		echo '</section>';
		do_action( self::MEMORY_HOOK, $viewer );
	}

	/** Features: the switches, for an administrator. */
	private static function features(): void {
		echo '<section class="aiwm-card aiwm-features">';
		Connections::features_form();
		echo '</section>';
	}

	/** A disclosure around $html (escaped), its summary naming what opens, never a bare "Learn more" (#221), with an extra class when given. */
	private static function learn_more( string $summary, string $html, string $css_class = '' ): string {
		return '<details class="aiwm-learn' . ( '' === $css_class ? '' : ' ' . esc_attr( $css_class ) ) . '"><summary>' . esc_html( $summary ) . '</summary><p>' . $html . '</p></details>';
	}

	/** "Acts as you (login, role)", or "Acts as <name> (login, role)": whose account the app works as. */
	private static function acts_as( array $row ): string {
		$user = get_userdata( (int) $row['user_id'] );
		$who  = get_current_user_id() === (int) $row['user_id'] ? __( 'you', 'ai-with-me' ) : $row['user'];
		$also = $user ? implode( ', ', array_filter( array( $user->user_login, self::role_name( $user ) ) ) ) : '';
		/* translators: 1: "you", or a person's display name, 2: their login and WordPress role (#228: never a display name alone). */
		return '<p class="aiwm-muted">' . esc_html( '' === $also ? sprintf( __( 'Acts as %s', 'ai-with-me' ), $who ) : sprintf( __( 'Acts as %1$s (%2$s)', 'ai-with-me' ), $who, $also ) ) . '</p>'; // An agent's own sign-in is tagged by its name, under Other.
	}

	/** A stored UTC time in the site's time zone, with the zone named: every date on these screens, and add-ons' (#237). */
	public static function when( string $utc ): string {
		$t = (int) strtotime( $utc . ' UTC' );
		// A site on UTC (or a +00:00 offset) reads "UTC", not PHP's "GMT+0000".
		return in_array( wp_timezone_string(), array( 'UTC', '+00:00' ), true ) ? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $t ) . ' UTC' : (string) wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) . ' T', $t );
	}

	/** A stored UTC time's day, in the site's time zone: a connection's line says the day, as the service's does. */
	private static function day( string $utc ): string {
		return (string) wp_date( get_option( 'date_format' ), (int) strtotime( $utc . ' UTC' ) );
	}

	/** "Last used <day>"; until it has been, "Not used yet" and the day it connected, unless its heading says that day. */
	private static function used( array $c, bool $dated ): string {
		/* translators: %s: a day. */
		return null !== $c['last_used'] ? sprintf( __( 'Last used %s', 'ai-with-me' ), self::day( $c['last_used'] ) ) : ( $dated ? __( 'Not used yet', 'ai-with-me' ) : sprintf( /* translators: %s: a day. */ __( 'Not used yet · connected %s', 'ai-with-me' ), self::day( $c['connected'] ) ) );
	}

	/** The app pills, from Steps::apps(): $chosen is selected, and a connected app's says so. Each is a link to its own pill, so they work with no script. */
	private static function pills( array $apps, string $chosen, array $mine ): void {
		echo '<div role="tablist" aria-label="' . esc_attr__( 'AI app', 'ai-with-me' ) . '" class="aiwm-pills">';
		foreach ( $apps as $slug => $app ) {
			printf( '<a role="tab" class="aiwm-pill" href="%s" aria-selected="%s" data-aiwm-pick="%s" data-aiwm-label="%s"%s>%s%s</a>', esc_url( self::pill_url( $slug ) ), $chosen === $slug ? 'true' : 'false', esc_attr( $slug ), esc_attr( $app['name'] ), isset( $mine[ $slug ] ) ? ' data-connected' : '', esc_html( $app['name'] ), isset( $mine[ $slug ] ) ? '<span class="screen-reader-text"> ' . esc_html__( '(connected)', 'ai-with-me' ) . '</span>' : '' ); // Connected: a green dot (#362), the word for a screen reader.
		}
		echo '</div>';
	}

	/**
	 * One QR code per app with its caption, all but $chosen's hidden. An app whose address is too long for a code gets
	 * nothing, caption included; '' when no app has one.
	 *
	 * @param list<string> $slugs   App slugs.
	 * @param string       $chosen  The chosen app's slug.
	 * @param string       $caption Escaped caption.
	 */
	private static function qr_codes( array $slugs, string $chosen, string $caption ): string {
		$out = '';
		foreach ( $slugs as $slug ) {
			$svg  = Steps::qr( $slug );
			$out .= '' === $svg ? '' : sprintf( '<div class="aiwm-qr" data-app="%s"%s>%s<div class="aiwm-qr-caption">%s</div></div>', esc_attr( $slug ), $chosen === $slug ? '' : ' hidden', $svg, $caption );
		}
		return $out;
	}

	/** The most notes the list reads when it is shown in full (Table::all); otherwise Table::SHOWN (#325). */
	private const NOTES_ALL = 1000;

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
	 * $ask's answer from each store of the switched-on features that keep notes, or null when they cannot be read here: no
	 * feature keeps notes, one uses a store other than the site's own tables, or an answer is an error.
	 */
	private static function from_stores( callable $ask ): ?array {
		$out = array_map( $ask, self::note_stores() ?? array() );
		return array() === $out || array() !== array_filter( $out, 'is_wp_error' ) ? null : $out;
	}

	/** How many of $viewer's notes there are, or null when they cannot be counted (from_stores()). */
	private static function notes_count( int $viewer ): ?int {
		$n = self::from_stores( static fn( $store ) => $store->count( array( 'owner' => $viewer ) ) );
		return null === $n ? null : (int) array_sum( $n );
	}

	/**
	 * $viewer's newest notes, newest first, up to $limit; or null when they cannot be read here (from_stores()).
	 *
	 * @return list<\AIWithMe\Store\Record>|null
	 */
	private static function notes_list( int $viewer, int $limit ): ?array {
		$found = self::from_stores( static fn( $store ) => $store->query( array( 'owner' => $viewer ), $limit ) );
		$notes = null === $found ? array() : array_merge( ...$found );
		usort( $notes, static fn( $a, $b ) => strcmp( $b->updated, $a->updated ) );
		return null === $found ? null : array_slice( $notes, 0, $limit );
	}

	/**
	 * Your notes (#325): the viewer's own as a table (Table), newest first, one row each with its first line, topics,
	 * the app that saved it and when; the row opens to the whole note.
	 */
	private static function your_notes( int $viewer ): void {
		$notes = self::notes_list( $viewer, Table::all( 'notes' ) ? self::NOTES_ALL : Table::SHOWN );
		if ( null === $notes ) {
			echo '<p>' . esc_html( array() === self::note_stores() ? __( 'No notes yet.', 'ai-with-me' ) : __( 'Your notes cannot be listed here.', 'ai-with-me' ) ) . '</p>'; // #192: none on yet is no notes, not an error
			return;
		}
		if ( array() === $notes ) {
			echo '<p>' . esc_html__( 'No notes yet. When an AI app saves a note, it shows here.', 'ai-with-me' ) . '</p>';
			return;
		}
		global $wpdb;
		$live = $wpdb->get_col( $wpdb->prepare( 'SELECT client_name FROM %i WHERE user_id = %d AND revoked_at IS NULL', $wpdb->prefix . Plugin::PREFIX . 'grants', $viewer ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the apps this person still has, so a note can say its connection ended.
		$rows = array();
		foreach ( $notes as $note ) {
			$line = trim( (string) strtok( trim( $note->body ), "\n" ) );
			$src  = is_string( $note->fields['source'] ?? null ) ? $note->fields['source'] : '';
			// translators: %s: the AI app that saved the note.
			$by     = '' === $src ? __( 'You, in WordPress', 'ai-with-me' ) : ( in_array( $src, $live, true ) || str_starts_with( $src, 'Imported from ' ) ? $src : ( 'Email' === $src ? __( 'A forwarded email', 'ai-with-me' ) : ( 'Form' === $src ? __( 'A form entry', 'ai-with-me' ) : sprintf( __( '%s, no longer connected', 'ai-with-me' ), $src ) ) ) ); // No app saved it, or the person edited it here; an email, form entry or import was never a connection (#431).
			$rows[] = array(
				'<p class="aiwm-note-line">' . esc_html( mb_strlen( $line ) > 90 ? rtrim( mb_substr( $line, 0, 89 ) ) . '…' : $line ) . '</p><details class="aiwm-open"><summary>' . esc_html__( 'Read it all', 'ai-with-me' ) . '</summary><p class="aiwm-note-text">' . esc_html( $note->body ) . '</p></details><div class="aiwm-acts">' // Then Edit and Forget, as buttons (#356, the designer).
				. '<details class="aiwm-ask"><summary class="button">' . esc_html__( 'Edit', 'ai-with-me' ) . '</summary>' . self::note_form( $note->id, '<textarea name="text" rows="4" class="large-text" aria-label="' . esc_attr__( 'Edit this note', 'ai-with-me' ) . '">' . esc_textarea( $note->body ) . '</textarea><button type="submit" class="button">' . esc_html__( 'Save', 'ai-with-me' ) . '</button>' ) . '</details> '
				. '<details class="aiwm-ask"><summary class="button">' . esc_html__( 'Forget', 'ai-with-me' ) . '</summary><span class="aiwm-ask-text">' . esc_html__( 'Every app stops seeing this note. It cannot be undone.', 'ai-with-me' ) . '</span> ' . self::note_form( $note->id, '<button type="submit" class="button">' . esc_html__( 'Forget it', 'ai-with-me' ) . '</button>' ) . '</details></div>',
				esc_html( is_array( $note->fields['topics'] ?? null ) ? implode( ', ', $note->fields['topics'] ) : '' ),
				esc_html( $by ),
				'<span class="aiwm-muted">' . esc_html( self::when( $note->updated ) ) . '</span>', // With its time and zone: the app writes a body in its person's own day (#237).
			);
		}
		echo Table::render( 'notes', array( __( 'Note', 'ai-with-me' ), __( 'Topics', 'ai-with-me' ), __( 'Saved by', 'ai-with-me' ), __( 'Saved', 'ai-with-me' ) ), $rows, self::url( 'memory' ), self::notes_count( $viewer ) ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped where built.
	}

	/** A form posting to aiwm_note for note $id, with its nonce, around $inner: Save with a text, Forget without one. */
	private static function note_form( string $id, string $inner ): string {
		return '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="aiwm_note"><input type="hidden" name="note" value="' . esc_attr( $id ) . '">' . wp_nonce_field( 'aiwm_note_' . $id, '_wpnonce', true, false ) . $inner . '</form>';
	}

	/** $viewer's own note $id gets $text (its fields kept; an app's source dropped, a third-party one kept: the hosted list, ai-with-me-cloud src/third-party.ts), or is forgotten when $text is null (#356). */
	public static function note( string $id, int $viewer, ?string $text ): bool|\WP_Error {
		foreach ( self::note_stores() ?? array() as $store ) {
			$r = $store->get( $id );
			if ( ! $r instanceof Record || $viewer !== $r->owner || $store->read_only() ) {
				continue;
			}
			$text = null === $text ? null : trim( $text );
			$done = null === $text ? $store->delete( $id ) : ( '' === $text || mb_strlen( $text ) > 8000 ? new \WP_Error( 'aiwm_note_text', __( 'A note needs some text, at most 8,000 characters.', 'ai-with-me' ), array( 'status' => 400 ) ) : $store->put( new Record( $r->id, $r->owner, ( in_array( $r->fields['source'] ?? null, array( 'Email', 'Form', 'Imported from ChatGPT', 'Imported from Claude', 'Imported from Gemini', 'Zapier', 'Make', 'AI With Me for Chrome' ), true ) ? $r->fields : array_diff_key( $r->fields, array( 'source' => 0 ) ) ), $text, $r->created, gmdate( 'Y-m-d H:i:s' ) ) ) );
			return is_wp_error( $done ) ? $done : true;
		}
		return new \WP_Error( 'aiwm_no_note', __( 'That note does not exist, or it is not yours.', 'ai-with-me' ) );
	}

	/** More: add-ons, agent sign-in and the undo list, one plain section each. */
	private static function more( int $viewer ): void {
		echo '<section id="more" class="aiwm-more">';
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
			'<details id="aiwm-undo"%s><summary>%s</summary><p>%s</p>%s</details>',
			Table::all( 'publishes' ) ? ' open' : '', // Show all opens it on its list (#325)
			esc_html__( 'Undo what an AI published', 'ai-with-me' ),
			esc_html__( 'Posts an app published itself. A post made from a team note is listed with it, on the Memory tab, instead.', 'ai-with-me' ),
			'' === $record ? '<p>' . esc_html__( 'Nothing an AI app published is listed yet.', 'ai-with-me' ) . '</p>' : $record // phpcs:ignore WordPress.Security.EscapeOutput -- escaped where built.
		);
		printf( '<details id="aiwm-writes"%s><summary>%s</summary>%s</details>', Table::all( 'writes' ) ? ' open' : '', esc_html__( 'What AI apps changed', 'ai-with-me' ), self::writes( $viewer ) ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped where built (#344).
		// Settings changes by AI apps (#177), for an administrator, always, so an empty list says so (#208).
		if ( current_user_can( 'manage_options' ) ) {
			printf( '<details id="aiwm-setting-changes"%s><summary>%s</summary>', Table::all( 'setting-changes' ) ? ' open' : '', esc_html__( 'Undo a settings change by an AI', 'ai-with-me' ) );
			Settings::render_record( $viewer );
			echo '</details>';
		}
		echo defined( 'DB_ENGINE' ) && 'sqlite' === DB_ENGINE ? '<p class="aiwm-muted">' . esc_html__( 'This site runs on SQLite. AI With Me works with it, as it does with MySQL and MariaDB.', 'ai-with-me' ) . '</p>' : ''; // SQLite has no screen of its own: a note for the whole tab (#221).
		echo '</section>';
	}

	/** What AI apps changed besides publishing (#344): $viewer's own rows, or every row for an administrator, as the publish list shows them. */
	private static function writes( int $viewer ): string {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE (%d = 1 OR user_id = %d) AND (done_at IS NOT NULL OR created_at < %s) AND created_at >= %s ORDER BY id DESC', Writes::table(), (int) user_can( $viewer, 'manage_options' ), $viewer, gmdate( 'Y-m-d H:i:s', time() - MINUTE_IN_SECONDS ), gmdate( 'Y-m-d H:i:s', time() - Writes::KEEP ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( array() === $rows ) {
			return '<p>' . esc_html__( 'Nothing an AI app changed is listed yet.', 'ai-with-me' ) . '</p>';
		}
		$what  = array_combine( array( 'create', 'edit', 'image', 'terms', 'undo' ), array( __( 'Made a draft', 'ai-with-me' ), __( 'Edited', 'ai-with-me' ), __( 'Added an image', 'ai-with-me' ), __( 'Set categories and tags', 'ai-with-me' ), __( 'Undid an AI change', 'ai-with-me' ) ) );
		$says  = array_combine( array( 'undone', 'changed', 'in-use' ), array( __( 'Undone', 'ai-with-me' ), __( 'Changed since', 'ai-with-me' ), __( 'In use', 'ai-with-me' ) ) );
		$shown = $wpdb->get_col( $wpdb->prepare( "SELECT meta_value FROM %i WHERE meta_key = '_thumbnail_id' AND FIND_IN_SET(meta_value, %s)", $wpdb->postmeta, implode( ',', array_map( 'intval', array_column( array_filter( $rows, static fn( $r ) => 'image' === $r->action && null === $r->undone_at ), 'post_id' ) ) ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- one indexed lookup: a featured image says In use up front; the full scan stays at Undo (the designer).
		$cells = array();
		$all   = array_column( $rows, null, 'id' );
		foreach ( $rows as $r ) {
			$user = get_userdata( (int) $r->user_id );
			/* translators: 1: the app's own name for itself, 2: the person it acts as; or 1: who undid it. */
			$by      = $user ? sprintf( 'undo' === $r->action ? __( 'Undone by %1$s', 'ai-with-me' ) : __( '%1$s, as %2$s', 'ai-with-me' ), 'undo' === $r->action ? $user->display_name : $r->client_name, $user->display_name ) : $r->client_name;
			$src     = 'undo' === $r->action && isset( $all[ $r->prior ] ) ? $all[ $r->prior ] : $r; // An undo names what its row named.
			$post    = (int) $src->post_id;
			$gone    = 'image' === $src->action && null === get_post( $post ); // Deleted by its undo: the name it was recorded with.
			$name    = $gone ? (string) $src->prior : get_the_title( $post );
			$from    = 'image' === $src->action && ! $gone ? (int) get_post_field( 'post_parent', $post ) : 0; // An image names the post it went to (the designer).
			$file    = 'image' !== $r->action || $gone ? '' : ( 0 !== $from ? $name : __( 'Media Library', 'ai-with-me' ) ) . ' · ';
			$cells[] = array( esc_html( 0 !== $from ? get_the_title( $from ) : $name ) . '<span class="aiwm-muted">' . esc_html( $file . $by ) . '</span>', esc_html( ( $what[ $r->action ] ?? $r->action ) . ( null === $r->done_at ? ' ' . __( '(not confirmed)', 'ai-with-me' ) : '' ) ), '<span class="aiwm-muted">' . esc_html( self::when( $r->created_at ) ) . '</span>' );
			$state   = Writes::state( $r );
			$state   = 'undo' === $state && 'image' === $r->action && in_array( (string) $r->post_id, $shown, true ) ? 'in-use' : $state;
			ob_start();
			if ( 'undo' === $state ) {
				/* translators: %s: the file or post title. */
				$ask = array_combine( array( 'image', 'create' ), array( __( 'If no post uses it, this deletes %s from the Media Library for good.', 'ai-with-me' ), 'attachment' === get_post_type( (int) get_post_meta( $post, FeaturedImage::META, true ) ) ? __( 'This moves %s to the trash, with the featured image made for it.', 'ai-with-me' ) : __( 'This moves %s to the trash.', 'ai-with-me' ) ) );
				Connections::button( 'aiwm_write_undo', (int) $r->id, __( 'Undo', 'ai-with-me' ), 'button', isset( $ask[ $r->action ] ) ? sprintf( $ask[ $r->action ], $name ) : '' ); // Asked first where it can't be undone here (the designer).
			}
			$cells[ count( $cells ) - 1 ][] = (string) ob_get_clean() . esc_html( $says[ $state ] ?? '' ); // As the publish list says it: no Undo that can only fail.
		}
		/* translators: %s: how many changes AI apps made. */
		return sprintf( '<h2 id="aiwm-writes-h">%s</h2>', esc_html( sprintf( __( 'Changes by AI apps (%s)', 'ai-with-me' ), number_format_i18n( count( $rows ) ) ) ) ) . '<p>' . esc_html__( 'Undo puts back what the app changed, while nobody has changed it since. A draft goes to the trash, and an image is deleted only while no post uses it.', 'ai-with-me' ) . '</p>' . Table::render( 'writes', array( __( 'Post', 'ai-with-me' ), __( 'What', 'ai-with-me' ), __( 'When', 'ai-with-me' ), '' ), $cells, self::url( 'more' ) );
	}

	private static function notes(): void {
		echo '<details class="aiwm-learn"><summary>' . esc_html__( 'Where your notes are kept', 'ai-with-me' ) . '</summary>';
		$any = array(); // the store each switched-on feature keeps its notes in
		foreach ( Features::all() as $f ) {
			if ( null === Features::store_fields( $f['id'] ) || ! Features::is_on( $f['id'] ) ) {
				continue;
			}
			$store = Stores::active( $f['id'] );
			$any[] = $store;
			/* translators: %s: where notes are kept. */
			$saved = Stores::DEFAULT === $store ? __( "notes are kept in this site's database.", 'ai-with-me' ) : sprintf( __( 'notes are kept in %s.', 'ai-with-me' ), $store );
			if ( ! Stores::has_provider( $store ) ) {
				/* translators: %s: the name of a store. */
				$saved = sprintf( __( 'notes are kept in a store that is not available right now (its add-on may be inactive): %s', 'ai-with-me' ), $store );
			}
			printf( '<p><strong>%s</strong>: %s</p>', esc_html( $f['label'] ), esc_html( $saved ) );
		}
		$github = 'ai-with-me-store-github/github'; // the GitHub store add-on's provider: named only while it is active and not already chosen (#208)
		$line   = array() === $any ? __( 'No feature that keeps notes is switched on yet. When one is (for example the Memory add-on), this says where its notes are saved.', 'ai-with-me' ) : ( Stores::has_provider( $github ) && ! in_array( $github, $any, true ) ? __( 'Notes can move to GitHub once you turn that on in Settings, AI With Me: GitHub.', 'ai-with-me' ) : '' );
		echo ( '' === $line ? '' : '<p>' . esc_html( $line ) . '</p>' ) . '</details>';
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
			$link   = self::MEMORY === $slug ? self::url( 'memory' ) : self::addon_link( $slug );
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
