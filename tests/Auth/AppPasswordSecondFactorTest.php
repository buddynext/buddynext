<?php
/**
 * Tests for the one second-factor check behind the app's password sign-in, and the cookie stand-in.
 *
 * @package BuddyNext\Tests\Auth
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Auth;

use BuddyNext\Core\Installer;

/**
 * Every second-factor plugin is asked of every member, whoever owns the bridge; a plugin that throws counts as
 * yes; and an auth cookie on the request never stands in for the typed login.
 *
 * @covers \BuddyNext\Auth\AuthController::login
 */
class AppPasswordSecondFactorTest extends \WP_UnitTestCase {

	private const PASSWORD = 'right-password-123!';

	public static function set_up_before_class(): void {
		parent::set_up_before_class();
		// phpcs:disable Squiz.PHP.Eval.Discouraged -- stubs of optional third-party plugins, with a static switch each.
		if ( ! class_exists( '\WordfenceLS\Controller_Users', false ) ) {
			eval( 'namespace WordfenceLS; final class Controller_Users { public static bool $active = false; public static bool $requires = false; public static function shared(): self { return new self(); } public function has_2fa_active( $u ): bool { return self::$active; } public function requires_2fa( $u ): bool { return self::$requires; } }' );
		}
		if ( ! class_exists( '\WP2FA\Admin\Helpers\User_Helper', false ) ) {
			eval( 'namespace WP2FA\Admin\Helpers; final class User_Helper { public static bool $using = false; public static bool $enforced = false; public static function is_user_using_two_factor( $id ): bool { return self::$using; } public static function is_enforced( $id, $x = false ): bool { return self::$enforced; } }' );
		}
		if ( ! class_exists( 'ITSEC_Two_Factor', false ) ) {
			eval( 'final class ITSEC_Two_Factor { public static bool $requires = false; public static function get_instance(): self { return new self(); } public function is_user_using_two_factor( $id ): bool { return false; } public function user_requires_two_factor( $id ): bool { return self::$requires; } }' );
		}
		if ( ! class_exists( 'Two_Factor_Core', false ) ) {
			eval( 'final class Two_Factor_Core { public static bool $throw = false; public static function is_user_using_two_factor( $id ): bool { if ( self::$throw ) { throw new \RuntimeException( "boom" ); } return false; } }' );
		}
		// phpcs:enable Squiz.PHP.Eval.Discouraged
	}

	public function set_up(): void {
		parent::set_up();
		Installer::run();
		add_filter( 'wp_is_application_passwords_available', '__return_true' );
		add_filter( 'buddynext_app_enabled', '__return_true' );
	}

	public function tear_down(): void {
		\WordfenceLS\Controller_Users::$active  = false;
		\WordfenceLS\Controller_Users::$requires = false;
		\WP2FA\Admin\Helpers\User_Helper::$using = false;
		\WP2FA\Admin\Helpers\User_Helper::$enforced = false;
		\ITSEC_Two_Factor::$requires = false;
		\Two_Factor_Core::$throw     = false;
		unset( $GLOBALS['simba_two_factor_authentication'] );
		delete_option( 'buddynext_2fa_required' );
		remove_all_filters( 'buddynext_app_enabled' );
		remove_filter( 'wp_is_application_passwords_available', '__return_true' );
		unset( $_COOKIE[ AUTH_COOKIE ] );
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	private function app_login( string $user, string $password ): \WP_REST_Response {
		wp_set_current_user( 0 );
		$request = new \WP_REST_Request( 'POST', '/buddynext/v1/auth/login' );
		$request->set_param( 'user', $user );
		$request->set_param( 'password', $password );
		$request->set_param( 'issue_app_password', true );
		return rest_do_request( $request );
	}

	/**
	 * @return array<string, array{0: callable}>
	 */
	public static function second_factors(): array {
		return array(
			'wordfence role'    => array( static function (): void {
				\WordfenceLS\Controller_Users::$requires = true;
			} ),
			'wordfence active'  => array( static function (): void {
				\WordfenceLS\Controller_Users::$active = true;
			} ),
			'wp2fa enforced'    => array( static function (): void {
				\WP2FA\Admin\Helpers\User_Helper::$enforced = true;
			} ),
			'solid required'    => array( static function (): void {
				\ITSEC_Two_Factor::$requires = true;
			} ),
			'aios'              => array( static function (): void {
				$GLOBALS['simba_two_factor_authentication'] = new class() {
					public function is_activated_for_user( $id ): bool {
						return true;
					}
					public function is_activated_by_user( $id ): bool {
						return false;
					}
					public function is_required_for_user( $id ): bool {
						return true;
					}
				};
			} ),
			'aios, a version we cannot ask' => array( static function (): void {
				$GLOBALS['simba_two_factor_authentication'] = new \stdClass();
			} ),
			'buddynext required' => array( static function (): void {
				update_option( 'buddynext_2fa_required', 'all' );
			} ),
			'plugin that throws' => array( static function (): void {
				\Two_Factor_Core::$throw = true;
			} ),
		);
	}

	/**
	 * @dataProvider second_factors
	 */
	public function test_a_second_factor_sends_the_member_to_the_website( callable $setup ): void {
		$user = get_userdata( (int) self::factory()->user->create( array( 'role' => 'subscriber', 'user_pass' => self::PASSWORD ) ) );
		$setup();

		$response = $this->app_login( $user->user_login, self::PASSWORD );

		$this->assertSame( 409, $response->get_status() );
		$this->assertCount( 0, \WP_Application_Passwords::get_user_application_passwords( $user->ID ) );
	}

	public function test_with_no_second_factor_the_member_still_signs_in(): void {
		$user = get_userdata( (int) self::factory()->user->create( array( 'role' => 'subscriber', 'user_pass' => self::PASSWORD ) ) );

		$this->assertSame( 200, $this->app_login( $user->user_login, self::PASSWORD )->get_status() );
	}

	/** A valid auth cookie on the request never stands in for the typed login ("0" counts as blank). */
	public function test_an_auth_cookie_never_stands_in_for_the_login(): void {
		$user = get_userdata( (int) self::factory()->user->create( array( 'role' => 'subscriber', 'user_pass' => self::PASSWORD ) ) );
		$_COOKIE[ AUTH_COOKIE ] = wp_generate_auth_cookie( $user->ID, time() + HOUR_IN_SECONDS, 'auth' );

		foreach ( array( array( '0', '0' ), array( $user->user_login, '0' ), array( '0', self::PASSWORD ) ) as $pair ) {
			$response = $this->app_login( $pair[0], $pair[1] );
			$this->assertSame( 401, $response->get_status(), implode( '/', $pair ) );
		}
		$this->assertCount( 0, \WP_Application_Passwords::get_user_application_passwords( $user->ID ) );
	}

	public function test_the_mint_route_is_not_cacheable(): void {
		$user = get_userdata( (int) self::factory()->user->create( array( 'role' => 'subscriber', 'user_pass' => self::PASSWORD ) ) );
		wp_set_current_user( $user->ID );
		$response = rest_do_request( new \WP_REST_Request( 'POST', '/buddynext/v1/auth/app-password' ) );

		$this->assertSame( 201, $response->get_status() );
		$this->assertSame( 'no-store', $response->get_headers()['Cache-Control'] );
	}
}
