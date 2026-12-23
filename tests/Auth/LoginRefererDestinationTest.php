<?php
/**
 * A login opened without ?redirect_to= returns the visitor to the page they came from.
 *
 * @package BuddyNext\Tests\Auth
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Auth;

use BuddyNext\Auth\AuthController;
use BuddyNext\Core\PageRouter;

/**
 * AuthController::referer_destination().
 *
 * @covers \BuddyNext\Auth\AuthController::referer_destination
 */
class LoginRefererDestinationTest extends \WP_UnitTestCase {

	/**
	 * Resolve the destination for a given referrer.
	 *
	 * @param string $referer Referrer URL ('' for none).
	 * @return string
	 */
	private function from( string $referer ): string {
		$_SERVER['REQUEST_URI'] = '/login/';
		if ( '' === $referer ) {
			unset( $_SERVER['HTTP_REFERER'] );
		} else {
			$_SERVER['HTTP_REFERER'] = $referer;
		}
		return AuthController::referer_destination();
	}

	/**
	 * Same-site pages count; the front page, auth pages, admin and other sites do not.
	 *
	 * @return void
	 */
	public function test_only_a_same_site_page_is_returned_to(): void {
		$page = home_url( '/spaces/book-club/' );

		$this->assertSame( $page, $this->from( $page ) );
		$this->assertSame( '', $this->from( '' ), 'No referrer: the owner setting decides.' );
		$this->assertSame( '', $this->from( home_url( '/' ) ), 'The front page leaves the owner setting in charge.' );
		$this->assertSame( '', $this->from( PageRouter::auth_url() ) );
		$this->assertSame( '', $this->from( PageRouter::signup_url() ) );
		$this->assertSame( '', $this->from( admin_url( 'index.php' ) ) );
		$this->assertSame( '', $this->from( 'https://evil.example/phish' ) );
		$this->assertSame( '', $this->from( site_url( 'wp-login.php?action=logout' ) ), 'The log out question is not a page to return to.' );

		add_filter( 'buddynext_default_login_redirect', '__return_empty_string' );
		$this->assertSame( '', $this->from( $page ), 'Owners can opt out.' );
		remove_filter( 'buddynext_default_login_redirect', '__return_empty_string' );
		unset( $_SERVER['HTTP_REFERER'] );
	}

	/**
	 * A log out address is refused on every way in, for members and administrators.
	 *
	 * @return void
	 */
	public function test_nobody_is_sent_back_to_the_log_out_question(): void {
		$logout = site_url( 'wp-login.php?action=logout' );
		$page   = home_url( '/spaces/book-club/' );
		$after  = \BuddyNext\Core\RedirectSettings::login( PageRouter::activity_url() );

		foreach ( array( 'subscriber', 'administrator' ) as $role ) {
			$user = self::factory()->user->create_and_get( array( 'role' => $role ) );
			$this->assertSame( $after, AuthController::safe_destination( $logout, $user->ID ), $role );
			$this->assertSame( $after, AuthController::safe_destination( '/wp-login.php?action=logout', $user->ID ), $role );
			$this->assertSame( $after, \BuddyNext\Core\RedirectSettings::filter_login_redirect( $logout, $logout, $user ), $role );
			$this->assertSame( $page, AuthController::safe_destination( $page, $user->ID ), $role );
			$this->assertSame( $page, \BuddyNext\Core\RedirectSettings::filter_login_redirect( $page, $page, $user ), $role );
		}
		$this->assertSame( admin_url(), \BuddyNext\Core\RedirectSettings::filter_login_redirect( admin_url(), admin_url(), $user ), 'An administrator still gets to wp-admin.' );
	}

	/**
	 * wp-login.php keeps the page in its hidden redirect_to; an explicit value is untouched.
	 *
	 * @return void
	 */
	public function test_wp_login_form_carries_the_page(): void {
		$page = home_url( '/spaces/book-club/' );
		unset( $_REQUEST['redirect_to'] );
		$this->from( $page );
		\BuddyNext\Core\RedirectSettings::seed_wp_login_return();
		$this->assertSame( $page, $_REQUEST['redirect_to'] );

		$_REQUEST['redirect_to'] = home_url( '/spaces/' );
		\BuddyNext\Core\RedirectSettings::seed_wp_login_return();
		$this->assertSame( home_url( '/spaces/' ), $_REQUEST['redirect_to'], 'An explicit redirect wins.' );

		unset( $_REQUEST['redirect_to'], $_SERVER['HTTP_REFERER'] );
		\BuddyNext\Core\RedirectSettings::seed_wp_login_return();
		$this->assertArrayNotHasKey( 'redirect_to', $_REQUEST, 'No referrer: core default stays.' );
	}
}
