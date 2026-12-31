<?php
/**
 * Tests that only a cookie-authenticated request gets its login cookie renewed.
 *
 * @package BuddyNext\Tests\Auth
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Auth;

use BuddyNext\Core\Installer;

/**
 * POST /auth/sign-out-everywhere and /auth/change-password re-issue the current device's cookie. A request
 * authenticated by an Application Password has no session token and must not be handed a login cookie.
 *
 * @covers \BuddyNext\Auth\SessionIssuer::reissue_cookie
 */
class ReissueCookieTest extends \WP_UnitTestCase {

	private const PASSWORD = 'right-password-123!';

	public function set_up(): void {
		parent::set_up();
		Installer::run();
		// Every real request has one, and core's cookie check reads it; several other tests unset it.
		$_SERVER['REQUEST_METHOD'] = 'POST';
	}

	public function tear_down(): void {
		$_SERVER['REQUEST_METHOD'] = 'GET';
		unset( $_COOKIE[ LOGGED_IN_COOKIE ] );
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	private function member(): \WP_User {
		return get_userdata( (int) self::factory()->user->create( array( 'role' => 'subscriber', 'user_pass' => self::PASSWORD ) ) );
	}

	/**
	 * Authenticate the request the way the site would: by session cookie, or by an Application Password (no cookie).
	 */
	private function authenticate( \WP_User $user, bool $with_cookie ): void {
		if ( $with_cookie ) {
			$expires                     = time() + HOUR_IN_SECONDS;
			$token                       = \WP_Session_Tokens::get_instance( $user->ID )->create( $expires );
			$_COOKIE[ LOGGED_IN_COOKIE ] = wp_generate_auth_cookie( $user->ID, $expires, 'logged_in', $token );
		}
		wp_set_current_user( $user->ID );
	}

	private function sessions( \WP_User $user ): int {
		return count( \WP_Session_Tokens::get_instance( $user->ID )->get_all() );
	}

	public function test_sign_out_everywhere_by_app_password_issues_no_session(): void {
		$user = $this->member();
		$this->authenticate( $user, false );

		$response = rest_do_request( new \WP_REST_Request( 'POST', '/buddynext/v1/auth/sign-out-everywhere' ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 0, $this->sessions( $user ), 'no login cookie, so no new session token' );
	}

	public function test_sign_out_everywhere_by_cookie_still_renews_this_device(): void {
		$user = $this->member();
		$this->authenticate( $user, true );

		$response = rest_do_request( new \WP_REST_Request( 'POST', '/buddynext/v1/auth/sign-out-everywhere' ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 1, $this->sessions( $user ), 'this device keeps a session' );
	}

	public function test_change_password_by_app_password_issues_no_session(): void {
		$user = $this->member();
		$this->authenticate( $user, false );
		$request = new \WP_REST_Request( 'POST', '/buddynext/v1/auth/change-password' );
		$request->set_param( 'current_password', self::PASSWORD );
		$request->set_param( 'new_password', 'a-brand-new-Password-789!' );

		$response = rest_do_request( $request );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 0, $this->sessions( $user ) );
	}

	public function test_change_password_by_cookie_still_renews_this_device(): void {
		$user = $this->member();
		$this->authenticate( $user, true );
		$request = new \WP_REST_Request( 'POST', '/buddynext/v1/auth/change-password' );
		$request->set_param( 'current_password', self::PASSWORD );
		$request->set_param( 'new_password', 'a-brand-new-Password-789!' );

		$response = rest_do_request( $request );

		$this->assertSame( 200, $response->get_status() );
		$this->assertGreaterThan( 0, $this->sessions( $user ), 'this device keeps a session' );
	}

	/** One rule for every path: an Application Password request never sends auth cookies (core's wp_update_user() included). */
	public function test_an_application_password_request_never_sends_auth_cookies(): void {
		$user = $this->member();
		remove_all_filters( 'send_auth_cookies' );
		$this->assertTrue( apply_filters( 'send_auth_cookies', true, 0, 0, $user->ID, 'auth', '' ) );

		do_action( 'application_password_did_authenticate', $user, array() );

		$this->assertFalse( apply_filters( 'send_auth_cookies', true, 0, 0, $user->ID, 'auth', '' ) );
	}

	/** The stop wins over any other filter on the cookie, so it is registered last. */
	public function test_the_app_password_stop_wins_over_a_later_filter(): void {
		$user = $this->member();
		remove_all_filters( 'send_auth_cookies' );
		add_filter( 'send_auth_cookies', '__return_true', 99999 );

		do_action( 'application_password_did_authenticate', $user, array() );

		$this->assertFalse( apply_filters( 'send_auth_cookies', true, 0, 0, $user->ID, 'auth', '' ) );
	}

	/** A cookie for someone else on the request is not a browser session for the member the request authenticated as. */
	public function test_another_members_cookie_does_not_make_the_request_a_browser_session(): void {
		$other  = $this->member();
		$member = $this->member();
		$this->authenticate( $other, true );
		wp_set_current_user( $member->ID );

		rest_do_request( new \WP_REST_Request( 'POST', '/buddynext/v1/auth/sign-out-everywhere' ) );

		$this->assertSame( 0, $this->sessions( $member ), 'no cookie is issued for the member the app password authenticated' );
	}

	/** A token or sign-in step that adds and removes its own cookie stop must not take the app-password guard off. */
	public function test_a_temporary_stop_elsewhere_does_not_lift_the_app_password_guard(): void {
		$user = $this->member();
		remove_all_filters( 'send_auth_cookies' );
		wp_set_current_user( $user->ID );
		do_action( 'application_password_did_authenticate', $user, array() );

		// Another step in the same request stops cookies for itself and then lets go.
		add_filter( 'send_auth_cookies', '__return_false', PHP_INT_MAX );
		remove_filter( 'send_auth_cookies', '__return_false', PHP_INT_MAX );

		$seen = array();
		add_action(
			'set_logged_in_cookie',
			static function ( $cookie, $expire, $expiration, $user_id, $scheme, $token ) use ( &$seen ) {
				$seen[] = apply_filters( 'send_auth_cookies', true, $expire, $expiration, $user_id, $scheme, $token );
			},
			10,
			6
		);

		wp_update_user( array( 'ID' => $user->ID, 'user_pass' => 'another-new-password-321!' ) );

		$this->assertNotEmpty( $seen, 'core re-issued the cookie on the password change' );
		$this->assertSame( array_fill( 0, count( $seen ), false ), $seen, 'and the guard still stopped it' );
	}
}
