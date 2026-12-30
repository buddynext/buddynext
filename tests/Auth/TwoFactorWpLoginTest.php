<?php
/**
 * Tests that BuddyNext's two-step guard follows the core-team Two Factor plugin: it interposes on wp_login.
 *
 * @package BuddyNext\Tests\Auth
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Auth;

use BuddyNext\Auth\TwoFactorLoginGuard;
use BuddyNext\Auth\TwoFactorService;
use BuddyNext\Core\Installer;

/**
 * Every form that signs in with wp_signon fires wp_login. For a member with a second factor the session token just
 * issued is destroyed, the cookies are taken back, and the member goes to the challenge; flows that do not fire
 * wp_login are left alone.
 *
 * @covers \BuddyNext\Auth\TwoFactorLoginGuard
 */
class TwoFactorWpLoginTest extends \WP_UnitTestCase {

	private const PASSWORD = 'right-password-123!';

	/**
	 * The guard under test, with its exit and JSON refusal observable.
	 *
	 * @var TwoFactorLoginGuard
	 */
	private TwoFactorLoginGuard $guard;

	/**
	 * Whether the guard refused a JSON client.
	 *
	 * @var bool
	 */
	public bool $refused = false;

	public static function set_up_before_class(): void {
		parent::set_up_before_class();
		// wp-login.php defines these; the test process never loads that file.
		// phpcs:disable Squiz.PHP.Eval.Discouraged -- stand-ins for functions that only exist inside wp-login.php.
		if ( ! function_exists( 'login_header' ) ) {
			eval( 'function login_header( $title = "", $message = "", $wp_error = null ) { echo "<div>"; }' );
		}
		if ( ! function_exists( 'login_footer' ) ) {
			eval( 'function login_footer( $input_id = "" ) { echo "</div>"; }' );
		}
		// phpcs:enable Squiz.PHP.Eval.Discouraged
	}

	public function set_up(): void {
		parent::set_up();
		Installer::run();
		remove_all_actions( 'wp_login' );
		remove_all_actions( 'set_logged_in_cookie' );
		remove_all_filters( 'send_auth_cookies' );
		// The WordPress test library cannot send headers; the session token core creates shows whether a session exists.
		add_filter( 'send_auth_cookies', '__return_false' );

		$test        = $this;
		$this->guard = new class( $test ) extends TwoFactorLoginGuard {
			/**
			 * The test case.
			 *
			 * @var TwoFactorWpLoginTest
			 */
			private TwoFactorWpLoginTest $test;

			/**
			 * Constructor.
			 *
			 * @param TwoFactorWpLoginTest $test Test case.
			 */
			public function __construct( TwoFactorWpLoginTest $test ) {
				$this->test = $test;
			}

			protected function halt(): void {
				throw new \RuntimeException( 'halt' );
			}

			protected function refuse_json(): void {
				$this->test->refused = true;
			}
		};
		$this->guard->register();
	}

	public function tear_down(): void {
		unset( $GLOBALS['pagenow'], $_REQUEST['redirect_to'], $_REQUEST['bn_2fa_token'], $_POST['bn_2fa_code'], $_POST['redirect'], $_SERVER['HTTP_REFERER'], $_SERVER['REQUEST_URI'] );
		unset( $_COOKIE[ LOGGED_IN_COOKIE ] );
		// Restored, not unset: core's nonce check reads it in later tests.
		$_SERVER['REQUEST_METHOD'] = 'GET';
		parent::tear_down();
	}

	private function member( bool $two_step ): \WP_User {
		$user = get_userdata( (int) self::factory()->user->create( array( 'role' => 'subscriber', 'user_pass' => self::PASSWORD ) ) );
		if ( $two_step ) {
			update_user_meta( $user->ID, 'bn_2fa_enabled', '1' );
			update_user_meta( $user->ID, 'bn_2fa_secret', 'JBSWY3DPEHPK3PXP' );
		}
		return $user;
	}

	private function sessions( \WP_User $user ): int {
		return count( \WP_Session_Tokens::get_instance( $user->ID )->get_all() );
	}

	/**
	 * Sign in with wp_signon and return what the guard did: the rendered form, or the redirect target.
	 *
	 * @return array{0: string, 1: string} Output, redirect location.
	 */
	private function signon( \WP_User $user, bool $remember = false ): array {
		$location = '';
		$capture  = static function ( $to ) use ( &$location ) {
			$location = (string) $to;
			return false;
		};
		add_filter( 'wp_redirect', $capture );
		ob_start();
		try {
			wp_signon( array( 'user_login' => $user->user_login, 'user_password' => self::PASSWORD, 'remember' => $remember ) );
		} catch ( \RuntimeException $e ) {
			unset( $e );
		}
		$out = (string) ob_get_clean();
		remove_filter( 'wp_redirect', $capture );

		return array( $out, $location );
	}

	public function test_wp_login_php_shows_the_challenge_and_the_code_completes_the_login(): void {
		$user                    = $this->member( true );
		$GLOBALS['pagenow']      = 'wp-login.php';
		$_REQUEST['redirect_to'] = admin_url( 'profile.php' );

		list( $out, ) = $this->signon( $user );

		$this->assertStringContainsString( 'bn_2fa_token', $out, 'the challenge is shown' );
		$this->assertSame( 0, $this->sessions( $user ), 'and the password alone left no session' );

		preg_match( '/name="bn_2fa_token"[^>]*value="([^"]+)"/', $out, $m );
		$this->assertNotEmpty( $m[1] ?? '', 'the form carries a ticket' );
		$codes = TwoFactorService::generate_backup_codes( $user->ID );

		$_REQUEST['bn_2fa_token']  = $m[1];
		$_POST['bn_2fa_code']      = (string) reset( $codes );
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$location                  = '';
		add_filter(
			'wp_redirect',
			static function ( $to ) use ( &$location ) {
				$location = (string) $to;
				return false;
			}
		);
		try {
			$this->guard->handle_challenge();
		} catch ( \RuntimeException $e ) {
			unset( $e );
		}

		$this->assertSame( admin_url( 'profile.php' ), $location, 'the code redirects to redirect_to' );
		$this->assertSame( 1, $this->sessions( $user ), 'and issues the real session' );
	}

	public function test_a_wp_signon_from_a_custom_form_loses_the_session_and_goes_to_the_challenge(): void {
		$user                    = $this->member( true );
		$GLOBALS['pagenow']      = 'index.php';
		$_REQUEST['redirect_to'] = home_url( '/my-account/' );

		list( , $location ) = $this->signon( $user );

		$this->assertStringContainsString( 'action=bn_2fa', $location );
		$this->assertStringContainsString( 'bn_2fa_token=', $location );
		$this->assertSame( 0, $this->sessions( $user ) );
	}

	public function test_a_json_client_is_refused_instead_of_redirected(): void {
		$user = $this->member( true );
		add_filter( 'wp_doing_ajax', '__return_true' );

		$this->signon( $user );

		$this->assertTrue( $this->refused );
		$this->assertSame( 0, $this->sessions( $user ) );
	}

	public function test_a_member_without_a_second_factor_still_gets_a_session(): void {
		$user = $this->member( false );

		list( , $location ) = $this->signon( $user );

		$this->assertSame( '', $location );
		$this->assertSame( 1, $this->sessions( $user ) );
	}

	public function test_a_direct_cookie_for_a_second_factor_member_is_untouched(): void {
		$user = $this->member( true );

		wp_set_auth_cookie( $user->ID );

		$this->assertSame( 1, $this->sessions( $user ), 'no wp_login, so no interposition, as Two Factor does' );
	}

	public function test_a_two_factor_member_changing_their_own_password_stays_signed_in(): void {
		$user    = $this->member( true );
		$manager = \WP_Session_Tokens::get_instance( $user->ID );
		$expires = time() + HOUR_IN_SECONDS;
		$token   = $manager->create( $expires );
		$_COOKIE[ LOGGED_IN_COOKIE ] = wp_generate_auth_cookie( $user->ID, $expires, 'logged_in', $token );
		wp_set_current_user( $user->ID );

		wp_update_user( array( 'ID' => $user->ID, 'user_pass' => 'a-new-password-456!' ) );

		$this->assertNotNull( $manager->get( $token ), 'the live session survives the password change' );
	}

	public function test_the_guard_runs_first_on_wp_login(): void {
		$this->assertSame( 1, has_action( 'wp_login', array( $this->guard, 'interpose_challenge' ) ) );

		// So a later listener never sees a password-only sign-in of a two-step member.
		$seen = 0;
		add_action(
			'wp_login',
			static function () use ( &$seen ) {
				++$seen;
			},
			5
		);
		$GLOBALS['pagenow'] = 'index.php';
		$this->signon( $this->member( true ) );
		$this->assertSame( 0, $seen );
	}

	public function test_a_programmatic_remember_and_a_woocommerce_redirect_carry_through_the_code_step(): void {
		$user               = $this->member( true );
		$GLOBALS['pagenow'] = 'index.php';
		$_POST['redirect']  = home_url( '/my-account/orders/' );

		list( , $location ) = $this->signon( $user, true );

		$this->assertStringContainsString( rawurlencode( home_url( '/my-account/orders/' ) ), $location, 'the Woo destination rides along' );
		parse_str( (string) wp_parse_url( $location, PHP_URL_QUERY ), $query );
		$ticket = TwoFactorService::peek_login_challenge( rawurldecode( (string) $query['bn_2fa_token'] ) );
		$this->assertTrue( $ticket['remember'], 'wp_signon was asked to remember' );

		// Negative: without remember the ticket says so.
		unset( $_POST['redirect'] );
		list( , $location ) = $this->signon( $this->member( true ), false );
		parse_str( (string) wp_parse_url( $location, PHP_URL_QUERY ), $query );
		$this->assertFalse( TwoFactorService::peek_login_challenge( rawurldecode( (string) $query['bn_2fa_token'] ) )['remember'] );
	}

	public function test_the_issuing_marker_covers_only_the_member_being_signed_in(): void {
		$member = $this->member( true );
		$other  = $this->member( true );
		$seen   = array();
		add_action(
			'wp_login',
			static function () use ( &$seen, $member, $other ) {
				$seen = array( \BuddyNext\Auth\SessionIssuer::is_issuing( $member->ID ), \BuddyNext\Auth\SessionIssuer::is_issuing( $other->ID ) );
			},
			0
		);

		( new \BuddyNext\Auth\SessionIssuer() )->sign_in( $member, false );

		$this->assertSame( array( true, false ), $seen );
		$this->assertFalse( \BuddyNext\Auth\SessionIssuer::is_issuing( $member->ID ), 'and ends with the sign-in' );
		$this->assertSame( 1, $this->sessions( $member ), 'BuddyNext\'s own sign-in is not interposed' );
	}

	/** A form with no destination field (WooCommerce My Account) returns to the page it was on, never off-site or to wp-login.php. */
	public function test_a_form_without_a_destination_returns_to_its_own_page(): void {
		$GLOBALS['pagenow']      = 'index.php';
		// The My Account form posts to the page it is on, so the referer equals the current URL.
		$_SERVER['REQUEST_URI']  = '/my-account/orders/';
		$cases                   = array(
			home_url( '/my-account/orders/' )   => true,
			'https://evil.example/phish'         => false,
			site_url( 'wp-login.php?loggedout' ) => false,
		);
		foreach ( $cases as $referer => $kept ) {
			$_SERVER['HTTP_REFERER'] = $referer;
			list( , $location )      = $this->signon( $this->member( true ) );
			parse_str( (string) wp_parse_url( $location, PHP_URL_QUERY ), $query );
			$this->assertSame( $kept ? $referer : '', rawurldecode( (string) ( $query['redirect_to'] ?? '' ) ), $referer );
		}
	}
}
