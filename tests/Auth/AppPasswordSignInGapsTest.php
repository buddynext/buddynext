<?php
/**
 * Tests for who may mint an app credential through the password route, and which logins reach an account.
 *
 * @package BuddyNext\Tests\Auth
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Auth;

use BuddyNext\Core\Installer;

/**
 * POST /auth/login with issue_app_password: members who must sign in on the website are refused before any
 * session exists, and a login core would rewrite never reaches an account under a bucket of its own.
 *
 * @covers \BuddyNext\Auth\AuthController::login
 */
class AppPasswordSignInGapsTest extends \WP_UnitTestCase {

	private const PASSWORD = 'right-password-123!';

	public function set_up(): void {
		parent::set_up();
		Installer::run();
		add_filter( 'wp_is_application_passwords_available', '__return_true' );
		add_filter( 'buddynext_app_enabled', '__return_true' );
	}

	public function tear_down(): void {
		remove_all_filters( 'buddynext_app_enabled' );
		remove_all_filters( 'buddynext_app_password_requires_interactive' );
		remove_all_filters( 'buddynext_auth_rate_limit' );
		remove_all_filters( 'buddynext_client_ip' );
		delete_option( 'buddynext_2fa_required' );
		remove_filter( 'wp_is_application_passwords_available', '__return_true' );
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	private function member( string $role, array $extra = array() ): \WP_User {
		$id = (int) self::factory()->user->create( array_merge( array( 'role' => $role, 'user_pass' => self::PASSWORD ), $extra ) );
		return get_userdata( $id );
	}

	private function app_login( string $user, string $password = self::PASSWORD, string $ip = '' ): \WP_REST_Response {
		wp_set_current_user( 0 );
		if ( '' !== $ip ) {
			$_SERVER['REMOTE_ADDR'] = $ip;
		}
		$request = new \WP_REST_Request( 'POST', '/buddynext/v1/auth/login' );
		$request->set_param( 'user', $user );
		$request->set_param( 'password', $password );
		$request->set_param( 'issue_app_password', true );
		return rest_do_request( $request );
	}

	public function test_a_member_still_mints(): void {
		$user = $this->member( 'subscriber' );
		$this->assertSame( 200, $this->app_login( $user->user_login )->get_status() );
		$this->assertCount( 1, \WP_Application_Passwords::get_user_application_passwords( $user->ID ) );
	}

	public function test_staff_are_sent_to_the_website_with_no_session_and_no_credential(): void {
		foreach ( array( 'administrator', 'editor' ) as $role ) {
			$user     = $this->member( $role );
			$response = $this->app_login( $user->user_login );

			$this->assertSame( 409, $response->get_status(), $role );
			$this->assertSame( 'bn_second_factor', $response->as_error()->get_error_code() );
			$this->assertCount( 0, \WP_Application_Passwords::get_user_application_passwords( $user->ID ), $role );
			$this->assertCount( 0, \WP_Session_Tokens::get_instance( $user->ID )->get_all(), $role . ': no session left behind' );
		}
	}

	public function test_a_second_factor_from_another_plugin_is_sent_to_the_website(): void {
		$user = $this->member( 'subscriber' );
		add_filter( 'buddynext_app_password_requires_interactive', '__return_true' );
		$response = $this->app_login( $user->user_login );

		$this->assertSame( 409, $response->get_status() );
		$this->assertCount( 0, \WP_Application_Passwords::get_user_application_passwords( $user->ID ) );
		$this->assertCount( 0, \WP_Session_Tokens::get_instance( $user->ID )->get_all() );
	}

	/**
	 * A login core would rewrite is refused with the generic answer, even with the right password.
	 *
	 * @dataProvider rewritten_logins
	 */
	public function test_a_login_core_would_rewrite_never_reaches_the_account( string $suffix ): void {
		$user     = $this->member( 'subscriber', array( 'user_login' => 'bnmember', 'user_email' => 'bnmember@example.org' ) );
		$response = $this->app_login( $suffix );

		$this->assertSame( 401, $response->get_status(), $suffix );
		$this->assertSame( 'rest_login_failed', $response->as_error()->get_error_code() );
		$this->assertCount( 0, \WP_Application_Passwords::get_user_application_passwords( $user->ID ) );
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public static function rewritten_logins(): array {
		return array(
			'entity'      => array( 'bnmember@example.org&amp;' ),
			'nbsp entity' => array( 'bnmember@example.org&nbsp;' ),
			'octet'       => array( 'bnmember%4&a;1@example.org' ),
			'double'      => array( 'bnmember%4%4&a;11' ),
			'too long'    => array( str_repeat( 'a', 101 ) ),
		);
	}

	public function test_the_app_path_keeps_no_web_session_and_the_credential_is_not_cacheable(): void {
		$user     = $this->member( 'subscriber' );
		$response = $this->app_login( $user->user_login );

		$this->assertSame( 200, $response->get_status() );
		$this->assertCount( 0, \WP_Session_Tokens::get_instance( $user->ID )->get_all(), 'no web session for the app' );
		$this->assertSame( 'no-store', $response->get_headers()['Cache-Control'] );
	}

	public function test_a_failed_mint_is_an_error_not_a_200(): void {
		$user = $this->member( 'subscriber' );
		add_filter( 'wp_is_application_passwords_available_for_user', '__return_false' );
		$response = $this->app_login( $user->user_login );
		remove_filter( 'wp_is_application_passwords_available_for_user', '__return_false' );

		$this->assertGreaterThanOrEqual( 400, $response->get_status() );
	}

	public function test_a_role_that_must_enrol_a_second_factor_signs_in_on_the_website(): void {
		$user = $this->member( 'subscriber' );
		update_option( 'buddynext_2fa_required', 'all' );
		$response = $this->app_login( $user->user_login );

		$this->assertSame( 409, $response->get_status() );
		$this->assertCount( 0, \WP_Application_Passwords::get_user_application_passwords( $user->ID ) );
	}

	public function test_blank_input_gets_the_uniform_401_on_the_app_path(): void {
		$user = $this->member( 'subscriber' );
		foreach ( array( array( '', self::PASSWORD ), array( $user->user_login, '' ), array( $user->user_login, '   ' ) ) as $pair ) {
			$response = $this->app_login( $pair[0], $pair[1] );
			$this->assertSame( 401, $response->get_status() );
			$this->assertSame( 'rest_login_failed', $response->as_error()->get_error_code() );
		}
	}

	/** The login budget is per IP and typed login: an account that exists and one that does not answer alike. */
	public function test_the_login_budget_does_not_tell_an_account_from_a_ghost(): void {
		$user = $this->member( 'subscriber' );
		add_filter( 'buddynext_auth_rate_limit', static fn( $max, $action ) => 'login' === $action ? 3 : $max, 10, 2 );

		$seen = array();
		foreach ( array( $user->user_login, 'nobody-by-that-name' ) as $login ) {
			$statuses = array();
			foreach ( range( 1, 5 ) as $n ) {
				$statuses[] = $this->app_login( $login, 'wrong-' . $n, '203.0.113.' . ( 'nobody-by-that-name' === $login ? 20 : 10 ) )->get_status();
			}
			$seen[] = $statuses;
		}

		$this->assertSame( array( 401, 401, 401, 429, 429 ), $seen[0] );
		$this->assertSame( $seen[0], $seen[1] );
	}

	/** An address that cannot be resolved shares one budget instead of skipping the limit. */
	public function test_an_unresolvable_address_is_still_limited(): void {
		add_filter( 'buddynext_client_ip', '__return_empty_string' );
		add_filter( 'buddynext_auth_rate_limit', static fn( $max, $action ) => 'login_ip' === $action ? 2 : $max, 10, 2 );

		$statuses = array();
		foreach ( array( 'u-one', 'u-two', 'u-three' ) as $login ) {
			$statuses[] = $this->app_login( $login, 'wrong' )->get_status();
		}

		$this->assertSame( array( 401, 401, 429 ), $statuses );
	}

	/** A success never counts: 25 correct sign-ins from one address all succeed, app and cookie. */
	public function test_correct_sign_ins_never_count_against_the_ip(): void {
		$user = $this->member( 'subscriber' );
		foreach ( range( 1, 25 ) as $n ) {
			$this->assertSame( 200, $this->app_login( $user->user_login, self::PASSWORD, '198.51.100.120' )->get_status(), 'app ' . $n );

			wp_set_current_user( 0 );
			$request = new \WP_REST_Request( 'POST', '/buddynext/v1/auth/login' );
			$request->set_param( 'user', $user->user_login );
			$request->set_param( 'password', self::PASSWORD );
			$this->assertSame( 200, rest_do_request( $request )->get_status(), 'cookie ' . $n );
		}
	}

	/** The IP counts failures only: 30 failures (different logins) lock the 31st. */
	public function test_thirty_failures_from_one_ip_lock_the_thirty_first(): void {
		$statuses = array();
		foreach ( range( 1, 31 ) as $n ) {
			$statuses[] = $this->app_login( 'ghost' . $n, 'wrong', '198.51.100.121' )->get_status();
		}

		$this->assertSame( 401, $statuses[29] );
		$this->assertSame( 429, $statuses[30] );
	}

	public function test_the_per_ip_ceiling_filter_applies_to_the_app(): void {
		$user = $this->member( 'subscriber' );
		add_filter( 'buddynext_auth_rate_limit', static fn( $max, $action ) => 'login_ip' === $action ? 2 : $max, 10, 2 );

		$statuses = array();
		foreach ( array( 'a-one', 'a-two', 'a-three' ) as $login ) {
			$statuses[] = $this->app_login( $login, 'wrong', '198.51.100.77' )->get_status();
		}

		$this->assertSame( array( 401, 401, 429 ), $statuses );
		$this->assertCount( 0, \WP_Application_Passwords::get_user_application_passwords( $user->ID ) );
	}

	/** The ceiling covers every login on the route, not only the app's. */
	public function test_the_per_ip_ceiling_filter_applies_to_the_website_login(): void {
		add_filter( 'buddynext_auth_rate_limit', static fn( $max, $action ) => 'login_ip' === $action ? 2 : $max, 10, 2 );

		$statuses = array();
		foreach ( array( 'c-one', 'c-two', 'c-three' ) as $login ) {
			wp_set_current_user( 0 );
			$_SERVER['REMOTE_ADDR'] = '198.51.100.88';
			$request                = new \WP_REST_Request( 'POST', '/buddynext/v1/auth/login' );
			$request->set_param( 'user', $login );
			$request->set_param( 'password', 'wrong' );
			$statuses[] = rest_do_request( $request )->get_status();
		}

		$this->assertSame( array( 401, 401, 429 ), $statuses );
	}

	/** A success mid-run does not reset the IP (29 wrong, 1 right, 1 wrong: the next try is 429), and it clears the typed login. */
	public function test_a_success_mid_run_does_not_reset_the_ip_and_clears_the_typed_login(): void {
		$user = $this->member( 'subscriber' );
		foreach ( range( 1, 29 ) as $n ) {
			$this->app_login( 'ghost' . $n, 'wrong', '198.51.100.140' );
		}
		$this->assertSame( 200, $this->app_login( $user->user_login, self::PASSWORD, '198.51.100.140' )->get_status() );
		$this->assertSame( 401, $this->app_login( 'ghost30', 'wrong', '198.51.100.140' )->get_status() );
		$this->assertSame( 429, $this->app_login( 'ghost31', 'wrong', '198.51.100.140' )->get_status() );

		$other = $this->member( 'subscriber' );
		foreach ( range( 1, 4 ) as $n ) {
			$this->app_login( $other->user_login, 'wrong' . $n, '198.51.100.' . ( 150 + $n ) );
		}
		$this->assertSame( 200, $this->app_login( $other->user_login, self::PASSWORD, '198.51.100.160' )->get_status() );
		foreach ( range( 1, 4 ) as $n ) {
			$this->assertSame( 401, $this->app_login( $other->user_login, 'wrong' . $n, '198.51.100.' . ( 160 + $n ) )->get_status(), 'cleared: ' . $n );
		}
	}
}
