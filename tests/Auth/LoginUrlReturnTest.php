<?php
/**
 * "Log in" links carry the page to come back to.
 *
 * @package BuddyNext\Tests\Auth
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Auth;

use BuddyNext\Core\PageRouter;

/**
 * PageRouter::login_url() (cards 10370404355, 10553075011).
 *
 * @covers \BuddyNext\Core\PageRouter::login_url
 */
class LoginUrlReturnTest extends \WP_UnitTestCase {

	/**
	 * Restore the request between tests.
	 *
	 * @return void
	 */
	/**
	 * REQUEST_URI before the test.
	 *
	 * @var string|null
	 */
	private ?string $saved_uri = null;

	/**
	 * Remember REQUEST_URI.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();
		$this->saved_uri = isset( $_SERVER['REQUEST_URI'] ) ? (string) $_SERVER['REQUEST_URI'] : null;
	}

		public function tear_down(): void {
		$GLOBALS['wp']->request = '';
		set_query_var( 'bn_hub', '' );
		unset( $_GET['redirect_to'] );
		$_SERVER['REQUEST_URI'] = $this->saved_uri;
		if ( null === $this->saved_uri ) {
			unset( $_SERVER['REQUEST_URI'] );
		}
		set_current_screen( 'front' );
		parent::tear_down();
	}

	/**
	 * Read redirect_to off a login URL.
	 *
	 * @param string $url Login URL.
	 * @return string '' when absent.
	 */
	private function redirect_of( string $url ): string {
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $args );
		return (string) ( $args['redirect_to'] ?? '' );
	}

	/**
	 * Default: the page being viewed; explicit: that page; '' : none.
	 *
	 * @return void
	 */
	public function test_returns_to_current_page_explicit_page_or_none(): void {
		$GLOBALS['wp']->request = 'members';
		$_SERVER['REQUEST_URI'] = '/members/';

		$this->assertSame( home_url( user_trailingslashit( 'members' ) ), $this->redirect_of( PageRouter::login_url() ) );
		$this->assertSame( home_url( '/spaces/' ), $this->redirect_of( PageRouter::login_url( home_url( '/spaces/' ) ) ) );
		$this->assertSame( '', $this->redirect_of( PageRouter::login_url( '' ) ) );
	}

	/**
	 * A "Log in" link on a filtered page brings the visitor back with the filter.
	 *
	 * @return void
	 */
	public function test_returns_with_the_query(): void {
		$GLOBALS['wp']->request = 'members';
		$saved                  = $_SERVER['REQUEST_URI'] ?? null;
		$_SERVER['REQUEST_URI'] = '/members/?type=coach';
		try {
			$this->assertSame( add_query_arg( 'type', 'coach', home_url( user_trailingslashit( 'members' ) ) ), $this->redirect_of( PageRouter::login_url() ) );
		} finally {
			if ( null === $saved ) {
				unset( $_SERVER['REQUEST_URI'] );
			} else {
				$_SERVER['REQUEST_URI'] = $saved;
			}
		}
	}

	/**
	 * On login/signup the link passes on the visitor's destination, not the auth page.
	 *
	 * Card 10372616252: /login/signup/?redirect_to=/members/ built a "Log in" link
	 * back to /login/signup/, so signing in from it dropped the destination.
	 *
	 * @return void
	 */
	public function test_auth_screens_pass_on_the_incoming_destination(): void {
		$GLOBALS['wp']->request = 'login/signup';
		set_query_var( 'bn_hub', 'auth' );

		$_GET['redirect_to'] = home_url( '/members/' );
		$this->assertSame( home_url( '/members/' ), $this->redirect_of( PageRouter::login_url() ) );

		$_GET['redirect_to'] = 'https://elsewhere.example/phish';
		$this->assertSame( '', $this->redirect_of( PageRouter::login_url() ), 'An off-site destination is dropped.' );

		unset( $_GET['redirect_to'] );
		$this->assertSame( '', $this->redirect_of( PageRouter::login_url() ), 'No destination: no redirect_to at all.' );
	}

	/**
	 * A login screen as the destination is replaced by the page it returns to.
	 *
	 * Card 10553075011: a theme "Log in" link on /login/?redirect_to=X passed the
	 * login page itself, so the link carried redirect_to inside redirect_to.
	 *
	 * @return void
	 */
	public function test_a_login_screen_destination_never_nests(): void {
		$space  = home_url( '/spaces/team/' );
		$nested = add_query_arg( 'redirect_to', rawurlencode( $space ), PageRouter::auth_url() );

		$this->assertSame( $space, $this->redirect_of( PageRouter::login_url( $nested ) ), 'BuddyNext login page as destination.' );
		$this->assertSame( $space, $this->redirect_of( PageRouter::login_url( add_query_arg( 'redirect_to', rawurlencode( $nested ), $nested ) ) ), 'Doubly nested.' );
		$this->assertSame( $space, $this->redirect_of( PageRouter::login_url( add_query_arg( 'redirect_to', rawurlencode( $space ), site_url( 'wp-login.php' ) ) ) ), 'wp-login.php as destination.' );
		$this->assertSame( $space, $this->redirect_of( PageRouter::signup_url( $nested ) ), 'Signup link too.' );
		$this->assertSame( '', $this->redirect_of( PageRouter::login_url( PageRouter::auth_url() ) ), 'A bare login page is no destination.' );
		$this->assertSame( '', $this->redirect_of( PageRouter::login_url( add_query_arg( 'redirect_to', rawurlencode( 'https://elsewhere.example/x' ), PageRouter::auth_url() ) ) ), 'An off-site inner destination is dropped.' );

		foreach ( array( '//evil.example/x', 'https:/\\evil.example/x' ) as $hostile ) {
			$this->assertSame( '', $this->redirect_of( PageRouter::login_url( $hostile ) ), "Off-site $hostile is dropped." );
			$this->assertSame( '', $this->redirect_of( PageRouter::login_url( add_query_arg( 'redirect_to', rawurlencode( $hostile ), PageRouter::auth_url() ) ) ), "Nested off-site $hostile is dropped." );
		}

		$connect = trailingslashit( PageRouter::auth_url() ) . 'connect-app/?state=abc';
		$this->assertSame( $connect, $this->redirect_of( PageRouter::login_url( $connect ) ), 'The app-connect screen stays a destination.' );
	}

	/**
	 * No page to return to in wp-admin: plain login link.
	 *
	 * @return void
	 */
	public function test_admin_context_adds_no_return(): void {
		$GLOBALS['wp']->request = 'members';
		set_current_screen( 'dashboard' );

		$this->assertSame( '', $this->redirect_of( PageRouter::login_url() ) );
	}
}
