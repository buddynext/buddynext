<?php
/**
 * Tests that a member with a second factor never gets an auth cookie from a bare password, and the app-config flag.
 *
 * @package BuddyNext\Tests\Auth
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Auth;

use BuddyNext\Auth\TwoFactorLoginGuard;
use BuddyNext\Core\Installer;

/**
 * wp_signon() queues valid auth cookies before wp_login fires, so any caller (wp-login.php, a login form,
 * My Account) used to hand a two-factor member a full session on the password alone.
 *
 * @covers \BuddyNext\Auth\TwoFactorLoginGuard::hold_cookies
 * @covers \BuddyNext\App\AppConfigController
 */
class TwoFactorCookieHoldTest extends \WP_UnitTestCase {

	private const PASSWORD = 'right-password-123!';

	public function set_up(): void {
		parent::set_up();
		Installer::run();
		// The WordPress test library cannot send headers, so cookie sending is off; the session token core
		// creates is what shows whether a session was held back.
		add_filter( 'send_auth_cookies', '__return_false', 1 );
		( new TwoFactorLoginGuard() )->register();
	}

	/**
	 * Enable the second factor for a member (confirmed flag plus a secret, as TwoFactorService reads them).
	 */
	private function two_factor_member(): \WP_User {
		$user = get_userdata( (int) self::factory()->user->create( array( 'role' => 'subscriber', 'user_pass' => self::PASSWORD ) ) );
		update_user_meta( $user->ID, 'bn_2fa_enabled', '1' );
		update_user_meta( $user->ID, 'bn_2fa_secret', 'JBSWY3DPEHPK3PXP' );
		return $user;
	}

	public function test_a_password_alone_gives_a_second_factor_member_no_cookie_and_no_session(): void {
		$user = $this->two_factor_member();
		wp_signon( array( 'user_login' => $user->user_login, 'user_password' => self::PASSWORD ) );

		$this->assertCount( 0, \WP_Session_Tokens::get_instance( $user->ID )->get_all(), 'and the session token core created is destroyed' );
	}

	public function test_a_member_without_a_second_factor_still_gets_a_session(): void {
		$user = get_userdata( (int) self::factory()->user->create( array( 'role' => 'subscriber', 'user_pass' => self::PASSWORD ) ) );
		wp_signon( array( 'user_login' => $user->user_login, 'user_password' => self::PASSWORD ) );

		$this->assertCount( 1, \WP_Session_Tokens::get_instance( $user->ID )->get_all() );
	}

	public function test_buddynext_own_session_step_is_let_through(): void {
		$user = $this->two_factor_member();
		buddynext_service( 'session' )->sign_in( $user, false );

		$this->assertCount( 1, \WP_Session_Tokens::get_instance( $user->ID )->get_all(), 'after the challenge BuddyNext opens the session itself' );
	}

	public function test_app_config_offers_the_password_form_only_when_the_route_accepts_it(): void {
		$read = static function () {
			$ctrl = new \BuddyNext\App\AppConfigController();
			$m    = new \ReflectionMethod( $ctrl, 'auth' );
			return $m->invoke( $ctrl )['password'];
		};

		add_filter( 'wp_is_application_passwords_available', '__return_true' );
		add_filter( 'buddynext_app_enabled', '__return_true' );
		$on = $read();
		remove_all_filters( 'buddynext_app_enabled' );
		$off = $read();
		add_filter( 'buddynext_app_enabled', '__return_true' );
		remove_filter( 'wp_is_application_passwords_available', '__return_true' );
		add_filter( 'wp_is_application_passwords_available', '__return_false' );
		$no_https = $read();

		$this->assertTrue( $on );
		$this->assertFalse( $off, 'app off' );
		$this->assertFalse( $no_https, 'no https' );
	}

	/** A signed-in second-factor member changing their own password keeps their session (core re-issues the same token). */
	public function test_a_two_factor_member_changing_their_own_password_stays_signed_in(): void {
		$user    = $this->two_factor_member();
		$manager = \WP_Session_Tokens::get_instance( $user->ID );
		$expires = time() + HOUR_IN_SECONDS;
		$token   = $manager->create( $expires );
		$_COOKIE[ LOGGED_IN_COOKIE ] = wp_generate_auth_cookie( $user->ID, $expires, 'logged_in', $token );
		wp_set_current_user( $user->ID );

		wp_update_user( array( 'ID' => $user->ID, 'user_pass' => 'a-new-password-456!' ) );

		$this->assertNotNull( $manager->get( $token ), 'the live session survives the password change' );
		unset( $_COOKIE[ LOGGED_IN_COOKIE ] );
	}
}
