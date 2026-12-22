<?php
/**
 * When a connection stops working (#228): the daily job's emails at 7 days left, 1 day left and once stopped, each at
 * most once per grant and started over by a refresh; none with the switch off or for a grant a person disconnected; and
 * a stopped grant left listed, with its day, until REVOKED_KEEP has passed.
 *
 * @package AIWithMe
 */

use AIWithMe\Admin\Connections;
use AIWithMe\Admin\Menu;
use AIWithMe\OAuth\Ceiling;
use AIWithMe\OAuth\Clients;
use AIWithMe\OAuth\Expiry;
use AIWithMe\OAuth\Tokens;
use AIWithMe\Schema;

class ExpiryTest extends WP_UnitTestCase {

	private int $author;
	private int $other;

	/** @var list<array> What wp_mail() sent. */
	private array $mails = array();

	/** False makes wp_mail() fail, as a site whose mail is down. */
	private bool $mail_works = true;

	public function set_up(): void {
		parent::set_up();
		Schema::install();
		update_option( 'blogname', 'Garden Notes' );
		update_option( 'date_format', 'F j, Y' );
		$this->author = self::factory()->user->create(
			array(
				'role'       => 'author',
				'user_email' => 'author@example.org',
			)
		);
		$this->other  = self::factory()->user->create(
			array(
				'role'       => 'author',
				'user_email' => 'other@example.org',
			)
		);
		$this->mails  = array();
		add_filter(
			'pre_wp_mail',
			function ( $sent, array $atts ) {
				if ( $this->mail_works ) {
					$this->mails[] = $atts;
				}
				return $this->mail_works;
			},
			10,
			2
		);
	}

	/** A connected grant with a live pair: its id, its client and the pair. */
	private function connect( int $user, string $app = 'Claude' ): array {
		$client = Clients::register(
			array(
				'client_name'   => $app,
				'redirect_uris' => array( 'https://claude.ai/api/mcp/auth_callback' ),
			)
		)['client_id'];
		$id     = Tokens::create_grant( $client, $user, array(), Ceiling::highest( $user ) );
		$pair   = Tokens::issue_pair( $id, null );
		$this->assertIsArray( $pair );
		global $wpdb;
		// Connected a month ago, so the daily job's other checks treat it as any old grant.
		$wpdb->update( $wpdb->prefix . 'aiwm_grants', array( 'created_at' => gmdate( 'Y-m-d H:i:s', time() - 31 * DAY_IN_SECONDS ) ), array( 'id' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return array( $id, $client, $pair );
	}

	/** Moves the grant's live refresh token's expiry to $seconds from now (negative: past), and its access token's too when past. */
	private function ends_in( int $grant, int $seconds ): int {
		global $wpdb;
		$at = time() + $seconds;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}aiwm_tokens SET expires_at = %s WHERE grant_id = %d AND (kind = 'refresh' AND used_at IS NULL AND revoked = 0 OR %d < 0)", gmdate( 'Y-m-d H:i:s', $at ), $grant, $seconds ) );
		return $at;
	}

	/** As if time passed: the same end, now $seconds away, with what was sent for it still sent. */
	private function later( int $grant, int $seconds ): int {
		$at                  = $this->ends_in( $grant, $seconds );
		$kept                = get_option( Expiry::OPTION );
		$kept[ $grant ]['e'] = $at;
		update_option( Expiry::OPTION, $kept, false );
		return $at;
	}

	private function revoked( int $grant ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return null !== $wpdb->get_var( $wpdb->prepare( "SELECT revoked_at FROM {$wpdb->prefix}aiwm_grants WHERE id = %d", $grant ) );
	}

	public function test_each_stage_is_emailed_once_to_the_person_it_acts_as(): void {
		list( $g ) = $this->connect( $this->other );
		$this->ends_in( $g, 8 * DAY_IN_SECONDS );
		do_action( 'aiwm_daily' );
		$this->assertSame( array(), $this->mails, '8 days left: nothing yet' );

		$at = $this->ends_in( $g, 7 * DAY_IN_SECONDS - 60 );
		do_action( 'aiwm_daily' );
		$this->assertCount( 1, $this->mails, '7 days left' );
		$day  = wp_date( 'F j, Y', $at );
		$mail = $this->mails[0];
		$this->assertSame( 'other@example.org', $mail['to'], 'the person the connection acts as' );
		$this->assertSame( "[Garden Notes] Claude stops working on $day", $mail['subject'] );
		foreach ( array( 'Claude', 'Garden Notes', $day, Menu::pill_url( 'claude' ), 'unless Claude is used before then', 'Sign in as usual' ) as $said ) {
			$this->assertStringContainsString( $said, $mail['message'], $said );
		}
		$this->assertStringNotContainsString( '<', $mail['message'], 'plain text' );
		do_action( 'aiwm_daily' );
		$this->assertCount( 1, $this->mails, 'not again on the next run' );

		$this->later( $g, DAY_IN_SECONDS - 60 );
		do_action( 'aiwm_daily' );
		$this->assertCount( 2, $this->mails, '1 day left' );
		$this->assertStringContainsString( 'stops working on', $this->mails[1]['subject'] );
		do_action( 'aiwm_daily' );
		$this->assertCount( 2, $this->mails, 'the 1-day email once' );

		$at = $this->later( $g, -60 );
		do_action( 'aiwm_daily' );
		$this->assertCount( 3, $this->mails, 'stopped' );
		$day = wp_date( 'F j, Y', $at );
		$this->assertSame( "[Garden Notes] Claude stopped working on $day", $this->mails[2]['subject'] );
		$this->assertStringContainsString( "stopped working on $day", $this->mails[2]['message'] );
		$this->assertStringContainsString( Menu::pill_url( 'claude' ), $this->mails[2]['message'] );
		do_action( 'aiwm_daily' );
		do_action( 'aiwm_daily' );
		$this->assertCount( 3, $this->mails, 'the stopped email once, though its tokens are gone' );
	}

	public function test_a_refresh_starts_the_stages_over(): void {
		list( $g, $client, $pair ) = $this->connect( $this->author );
		$this->ends_in( $g, 7 * DAY_IN_SECONDS - 60 );
		do_action( 'aiwm_daily' );
		$this->assertCount( 1, $this->mails );

		$this->assertArrayHasKey( 'access_token', Tokens::refresh( $pair['refresh_token'], $client ), 'the app refreshed: 30 days again' );
		do_action( 'aiwm_daily' );
		$this->assertCount( 1, $this->mails, 'a fresh end is not near' );
		$this->assertNull( get_option( Expiry::OPTION )[ $g ]['s'], 'the stage sent is cleared' );

		$this->ends_in( $g, 7 * DAY_IN_SECONDS - 60 );
		do_action( 'aiwm_daily' );
		$this->assertCount( 2, $this->mails, 'the new end gets its own 7-day email' );
	}

	public function test_no_email_with_the_switch_off_or_for_a_disconnected_grant(): void {
		list( $g )            = $this->connect( $this->author );
		list( $gone )         = $this->connect( $this->other );
		list( $stopped_gone ) = $this->connect( $this->other, 'Gemini' );
		$this->ends_in( $g, 7 * DAY_IN_SECONDS - 60 );
		$this->ends_in( $gone, DAY_IN_SECONDS - 60 );
		$this->ends_in( $stopped_gone, -60 );
		Tokens::revoke_grant( $gone );
		Tokens::revoke_grant( $stopped_gone );

		update_option( Expiry::EMAILS, '0' );
		$this->assertFalse( Expiry::emails_on() );
		do_action( 'aiwm_daily' );
		$this->assertSame( array(), $this->mails, 'off: no emails' );

		update_option( Expiry::EMAILS, '1' );
		do_action( 'aiwm_daily' );
		$this->assertSame( array( 'author@example.org' ), array_column( $this->mails, 'to' ), 'on: the live one only, never a disconnected one' );
		$this->assertArrayNotHasKey( $gone, get_option( Expiry::OPTION ) );
	}

	public function test_an_email_that_failed_is_tried_again_on_the_next_run(): void {
		list( $g ) = $this->connect( $this->author );
		$this->ends_in( $g, 7 * DAY_IN_SECONDS - 60 );
		$this->mail_works = false;
		do_action( 'aiwm_daily' );
		$this->assertNull( get_option( Expiry::OPTION )[ $g ]['s'], 'not recorded as sent' );
		$this->mail_works = true;
		do_action( 'aiwm_daily' );
		$this->assertCount( 1, $this->mails, 'sent on the next run' );
		$this->assertSame( 7, get_option( Expiry::OPTION )[ $g ]['s'] );
	}

	public function test_a_stopped_connection_stays_listed_with_its_day_until_revoked_keep(): void {
		list( $recent ) = $this->connect( $this->author );
		list( $long )   = $this->connect( $this->author, 'Gemini' );
		$at             = $this->ends_in( $recent, -60 );
		$this->ends_in( $long, -Tokens::REVOKED_KEEP - 60 );

		do_action( 'aiwm_daily' );

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertSame( '0', $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}aiwm_tokens WHERE grant_id = %d", $recent ) ), 'its expired tokens are purged' );
		$this->assertFalse( $this->revoked( $recent ), 'stopped by going unused: left for its person to see' );
		$this->assertSame( $at, Expiry::ends()[ $recent ], 'and its day is kept' );
		$this->assertSame( array( $recent ), array_column( Connections::rows( $this->author ), 'grant_id' ) );
		$this->assertTrue( $this->revoked( $long ), 'stopped more than REVOKED_KEEP ago: revoked as dead' );
	}
}
