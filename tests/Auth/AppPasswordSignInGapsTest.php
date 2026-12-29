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
		remove_filter( 'wp_is_application_passwords_available', '__return_true' );
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	private function member( string $role, array $extra = array() ): \WP_User {
		$id = (int) self::factory()->user->create( array_merge( array( 'role' => $role, 'user_pass' => self::PASSWORD ), $extra ) );
		return get_userdata( $id );
	}

	private function app_login( string $user, string $password = self::PASSWORD ): \WP_REST_Response {
		wp_set_current_user( 0 );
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
}
