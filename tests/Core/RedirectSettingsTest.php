<?php
/**
 * Tests for the login/logout redirect resolver.
 *
 * The `login_redirect` filter keeps community members on the front end: a member
 * has no wp-admin to land on, so the default admin bounce is overridden to the
 * configured login destination. Admins keep their destination, and an explicit
 * front-end request is honoured.
 *
 * @package BuddyNext\Tests\Core
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Core;

use BuddyNext\Core\PageRouter;
use BuddyNext\Core\RedirectSettings;

/**
 * Exercises the login_redirect filter's member/admin/explicit-request branches.
 *
 * @covers \BuddyNext\Core\RedirectSettings
 */
class RedirectSettingsTest extends \WP_UnitTestCase {

	/**
	 * Reset the login-destination option between tests.
	 */
	public function tear_down(): void {
		delete_option( RedirectSettings::OPT_LOGIN );
		delete_option( RedirectSettings::OPT_ONBOARDING );
		parent::tear_down();
	}

	/**
	 * A non-admin community member.
	 *
	 * @return \WP_User
	 */
	private function member(): \WP_User {
		return self::factory()->user->create_and_get( array( 'role' => 'subscriber' ) );
	}

	/**
	 * A site administrator.
	 *
	 * @return \WP_User
	 */
	private function admin(): \WP_User {
		return self::factory()->user->create_and_get( array( 'role' => 'administrator' ) );
	}

	/**
	 * A member with no explicit target is pulled off the admin bounce.
	 */
	public function test_member_default_admin_bounce_goes_to_front_end(): void {
		$result = RedirectSettings::filter_login_redirect( admin_url(), '', $this->member() );
		$this->assertSame( PageRouter::activity_url(), $result, 'member with no explicit target lands on the activity feed, not wp-admin' );
	}

	/**
	 * An admin still lands in wp-admin.
	 */
	public function test_admin_keeps_intended_destination(): void {
		$result = RedirectSettings::filter_login_redirect( admin_url(), '', $this->admin() );
		$this->assertSame( admin_url(), $result, 'an admin still lands in wp-admin' );
	}

	/**
	 * A member who requested a front-end page keeps it.
	 */
	public function test_member_explicit_front_end_request_is_honoured(): void {
		$target = home_url( '/spaces/book-club/' );
		$result = RedirectSettings::filter_login_redirect( $target, $target, $this->member() );
		$this->assertSame( $target, $result, 'a member who asked for a specific front-end page keeps it' );
	}

	/**
	 * The configured login destination wins over the built-in default.
	 */
	public function test_member_target_respects_configured_login_option(): void {
		update_option( RedirectSettings::OPT_LOGIN, home_url( '/onboarding/' ) );
		$result = RedirectSettings::filter_login_redirect( admin_url(), '', $this->member() );
		$this->assertSame( home_url( '/onboarding/' ), $result, 'the configured login destination wins over the default' );
	}

	/**
	 * "Sign in to confirm" on a privacy request link sends the member back to that link after signing in, through
	 * wp-login.php and through BuddyNext's own login page; the log out question still gives way to the setting.
	 */
	public function test_member_returns_to_a_core_confirmation_link(): void {
		$member  = $this->member();
		$confirm = add_query_arg(
			array(
				'action'      => 'confirmaction',
				'request_id'  => 12,
				'confirm_key' => 'abc',
			),
			site_url( 'wp-login.php' )
		);
		$this->assertSame( $confirm, RedirectSettings::filter_login_redirect( $confirm, $confirm, $member ), 'wp-login.php keeps the confirmation link' );
		$this->assertSame( $confirm, \BuddyNext\Auth\AuthController::safe_destination( $confirm, (int) $member->ID ), 'the BuddyNext login page keeps the confirmation link' );
		$logout = site_url( 'wp-login.php?action=logout' );
		$this->assertSame( PageRouter::activity_url(), RedirectSettings::filter_login_redirect( $logout, $logout, $member ), 'the log out question still goes to the setting' );
	}

	/**
	 * A failed login (WP_Error instead of a user) passes through untouched.
	 */
	public function test_non_wp_user_passthrough(): void {
		$err = new \WP_Error( 'bad', 'nope' );
		$this->assertSame( admin_url(), RedirectSettings::filter_login_redirect( admin_url(), '', $err ), 'a failed login (WP_Error) is passed through untouched' );
	}

	/**
	 * An off-site address the owner saved is where the member goes, as the field
	 * promises ("or a full address"); before, it was saved and silently dropped.
	 *
	 * The host is NOT allowed site-wide: a visitor-supplied redirect_to on that
	 * host stays refused, so the setting is not an open redirect. Only the login
	 * filter returning the owner's own address lets core's wp_safe_redirect()
	 * follow it.
	 */
	public function test_saved_off_site_address_is_honoured_but_not_opened_site_wide(): void {
		RedirectSettings::register();
		update_option( RedirectSettings::OPT_ONBOARDING, RedirectSettings::sanitize( 'https://partner.example.com/after' ) );
		update_option( RedirectSettings::OPT_LOGIN, RedirectSettings::sanitize( 'https://partner.example.com/welcome' ) );

		$this->assertSame( 'https://partner.example.com/after', RedirectSettings::onboarding( home_url( '/members/x/' ) ) );
		$this->assertSame( 'fallback', wp_validate_redirect( 'https://partner.example.com/phish', 'fallback' ), 'saving an address must not open its host to every redirect_to' );

		// A visitor asks to be sent somewhere on that host: passed through untouched, and still refused by core.
		$phish = RedirectSettings::filter_login_redirect( 'https://partner.example.com/phish', 'https://partner.example.com/phish', $this->member() );
		$this->assertSame( 'fallback', wp_validate_redirect( $phish, 'fallback' ) );

		// The default bounce becomes the owner's address, which core may now follow.
		$owner = RedirectSettings::filter_login_redirect( admin_url(), '', $this->member() );
		$this->assertSame( 'https://partner.example.com/welcome', $owner );
		$this->assertSame( $owner, wp_validate_redirect( $owner, 'fallback' ) );
	}
}
