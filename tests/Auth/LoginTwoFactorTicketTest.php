<?php
/**
 * The login page opens the existing code step for a live `?bn_2fa=<ticket>`.
 *
 * Social sign-in redirects a two-factor member to `{auth}/?bn_2fa=<ticket>`
 * (SocialLogin::handle_callback). Nothing read that argument, so the member landed on
 * a blank password form with a ticket nobody used: social sign-in with 2FA was a dead
 * end. The page now seeds the code step's own context from a ticket that is still live.
 *
 * @package BuddyNext\Tests\Auth
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Auth;

use BuddyNext\Auth\TwoFactorService;
use WP_UnitTestCase;

/**
 * @covers \BuddyNext\Auth\TwoFactorService::pending_ticket
 */
class LoginTwoFactorTicketTest extends WP_UnitTestCase {

	/**
	 * Reset the query string.
	 *
	 * @return void
	 */
	public function tear_down(): void {
		unset( $_GET['bn_2fa'] );
		parent::tear_down();
	}

	/**
	 * Render the login template and return the Interactivity context it printed.
	 *
	 * @return array<string,mixed>
	 */
	private function login_context(): array {
		ob_start();
		buddynext_get_template( 'auth/login.php', array() );
		$html = (string) ob_get_clean();

		$this->assertSame( 1, preg_match( '/data-wp-context=\'([^\']+)\'/', $html, $m ), 'login card carries a context' );

		return array( 'ctx' => (array) json_decode( $m[1], true ) );
	}

	/**
	 * A live ticket opens the code step with that ticket.
	 */
	public function test_live_ticket_opens_the_code_step(): void {
		$user_id = self::factory()->user->create();
		$ticket  = TwoFactorService::issue_login_challenge( $user_id, true );

		$_GET['bn_2fa'] = $ticket;
		$out            = $this->login_context();

		$this->assertTrue( $out['ctx']['twofaStep'] );
		$this->assertSame( $ticket, $out['ctx']['twofaToken'] );
		$this->assertSame( '', $out['ctx']['error'] );
	}

	/**
	 * Negative: no argument, a made-up value and an expired ticket leave the plain form.
	 */
	public function test_missing_unknown_or_spent_ticket_does_not_open_it(): void {
		$out = $this->login_context();
		$this->assertFalse( $out['ctx']['twofaStep'], 'no argument' );

		$_GET['bn_2fa'] = 'not-a-real-ticket';
		$out            = $this->login_context();
		$this->assertFalse( $out['ctx']['twofaStep'], 'made-up ticket' );
		$this->assertSame( '', $out['ctx']['twofaToken'] );
		$this->assertNotSame( '', $out['ctx']['error'], 'tells the member the session expired' );

		$user_id = self::factory()->user->create();
		$ticket  = TwoFactorService::issue_login_challenge( $user_id, false );
		TwoFactorService::consume_login_challenge( $ticket );
		$_GET['bn_2fa'] = $ticket;
		$out            = $this->login_context();
		$this->assertFalse( $out['ctx']['twofaStep'], 'a spent ticket' );
	}

	/**
	 * The validator itself.
	 */
	public function test_pending_ticket_returns_only_a_live_ticket(): void {
		$user_id = self::factory()->user->create();
		$ticket  = TwoFactorService::issue_login_challenge( $user_id, false );

		$this->assertSame( $ticket, TwoFactorService::pending_ticket( $ticket ) );
		$this->assertSame( '', TwoFactorService::pending_ticket( '' ) );
		$this->assertSame( '', TwoFactorService::pending_ticket( 'expired' ) );
	}

	/**
	 * The login card offers two seams for another sign-in door.
	 */
	public function test_login_template_fires_the_door_seams(): void {
		$fired = array();
		add_action( 'buddynext_login_after_form', static function () use ( &$fired ): void { $fired[] = 'after_form'; } );
		add_action( 'buddynext_login_panels', static function () use ( &$fired ): void { $fired[] = 'panels'; } );

		$this->login_context();

		$this->assertSame( array( 'after_form', 'panels' ), $fired );
	}
}
