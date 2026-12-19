<?php
/**
 * Regression tests for the social-login bypasses.
 *
 * @package BuddyNext\Tests\Auth
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Auth;

use BuddyNext\Auth\PendingSignup;
use BuddyNext\Auth\SessionIssuer;
use BuddyNext\Auth\SocialLogin;
use BuddyNext\Auth\TwoFactorService;
use BuddyNext\Core\Installer;

/**
 * Social login used to reimplement registration: it called wp_create_user() and
 * wp_set_auth_cookie() directly, so it inherited none of the owner's policy and
 * skipped the whole authenticate chain.
 *
 * @covers \BuddyNext\Auth\SocialLogin
 */
class SocialLoginPolicyTest extends \WP_UnitTestCase {

	/**
	 * Fresh schema, open registration.
	 */
	public function set_up(): void {
		parent::set_up();
		Installer::run();
		wp_set_current_user( 0 );
		update_option( 'users_can_register', '1' );
		update_option( 'buddynext_reg_mode', 'open' );
	}

	/**
	 * A social sign-up is created through RegistrationService, so the owner's
	 * approval hold and the registration hooks apply to it like any other door.
	 */
	public function test_a_social_signup_is_held_for_approval_like_any_other(): void {
		update_option( 'buddynext_reg_mode', 'approval' );
		$pending = 0;
		add_action(
			'buddynext_registration_pending',
			static function ( int $user_id ) use ( &$pending ): void {
				$pending = $user_id;
			}
		);

		$user_id = ( new SocialLogin() )->create_member(
			array(
				'provider'       => 'google',
				'uid'            => 'g-55',
				'email'          => 'held@example.com',
				'email_verified' => true,
				'name'           => 'Held Person',
				'picture'        => '',
			)
		);

		$this->assertIsInt( $user_id );
		$this->assertSame( '1', get_user_meta( $user_id, 'bn_pending_approval', true ) );
		$this->assertSame( $user_id, $pending, 'The registration hook fired for the social sign-up.' );
		$this->assertSame( 0, get_current_user_id(), 'Creating the account signs no one in.' );
	}

	/**
	 * REGRESSION — the approval bypass.
	 *
	 * Clicking the social button twice used to sign you in: the provider link was
	 * written BEFORE the "awaiting approval" branch returned, so the second call
	 * matched an already-linked owner and returned early, past the gate. A member
	 * held for approval must never receive a session, whichever door asks.
	 */
	public function test_a_member_held_for_approval_is_never_signed_in(): void {
		update_option( 'buddynext_reg_mode', 'approval' );

		$user_id = self::factory()->user->create( array( 'user_email' => 'social@example.com' ) );
		update_user_meta( $user_id, 'bn_pending_approval', '1' );
		// The link exists — this is the state after the first social click.
		update_user_meta( $user_id, 'bn_social_google_id', '12345' );

		// Exactly what callback() now does for an already-linked owner.
		$session = ( new SessionIssuer() )->start( $user_id, true );

		$this->assertWPError( $session );
		$this->assertSame( 'bn_pending_approval', $session->get_error_code() );
		$this->assertSame( 0, get_current_user_id(), 'the second click must not sign them in' );
	}

	/**
	 * REGRESSION — the 2FA bypass.
	 *
	 * TwoFactorLoginGuard bails unless $pagenow is wp-login.php, and the OAuth
	 * callback runs on template_redirect — so a member with 2FA on had it fully
	 * bypassed by signing in with a linked provider.
	 */
	public function test_a_member_with_2fa_is_challenged_not_signed_in(): void {
		$user_id = self::factory()->user->create();
		update_user_meta( $user_id, 'bn_2fa_enabled', '1' );
		update_user_meta( $user_id, 'bn_2fa_secret', TwoFactorService::generate_secret() );
		update_user_meta( $user_id, 'bn_social_google_id', '67890' );

		$session = ( new SessionIssuer() )->start( $user_id, true );

		$this->assertWPError( $session );
		$this->assertSame( 'bn_2fa_required', $session->get_error_code() );
		$this->assertNotEmpty( $session->get_error_data()['ticket'] ?? '' );
		$this->assertSame( 0, get_current_user_id() );
	}

	/**
	 * A parked signup creates NO user. That ordering is the root fix: nothing
	 * exists to be matched, linked, or signed in until the signup completes.
	 */
	public function test_parking_a_signup_creates_no_account(): void {
		$token = PendingSignup::park(
			array(
				'provider'       => 'google',
				'uid'            => '12345',
				'email'          => 'parked@example.com',
				'email_verified' => true,
				'name'           => 'Parked Person',
				'picture'        => '',
			)
		);

		$this->assertNotEmpty( $token );
		$this->assertFalse( get_user_by( 'email', 'parked@example.com' ), 'no account may exist while a signup is pending' );

		$read = PendingSignup::get( $token );
		$this->assertSame( 'parked@example.com', $read['email'] );

		$consumed = PendingSignup::consume( $token );
		$this->assertSame( 'google', $consumed['provider'] );

		$this->assertNull( PendingSignup::get( $token ), 'the token must be single-use' );
	}
}
