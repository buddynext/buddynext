<?php
/**
 * Tests that a second-factor plugin whose class is present but whose expected method is not counts as yes.
 *
 * @package BuddyNext\Tests\Auth
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Auth;

use BuddyNext\Core\Installer;

/**
 * A class cannot be undefined, so each case runs in its own process.
 *
 * @covers \BuddyNext\Auth\AuthController::login
 */
class AppPasswordFailClosedTest extends \WP_UnitTestCase {

	/**
	 * Sign in from the app as a plain member while the stubbed plugin class is present.
	 */
	private function app_login_status(): int {
		Installer::run();
		add_filter( 'wp_is_application_passwords_available', '__return_true' );
		add_filter( 'buddynext_app_enabled', '__return_true' );
		$user = get_userdata( (int) self::factory()->user->create( array( 'role' => 'subscriber', 'user_pass' => 'right-password-123!' ) ) );
		$request = new \WP_REST_Request( 'POST', '/buddynext/v1/auth/login' );
		$request->set_param( 'user', $user->user_login );
		$request->set_param( 'password', 'right-password-123!' );
		$request->set_param( 'issue_app_password', true );

		return rest_do_request( $request )->get_status();
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_two_factor_class_without_its_method_fails_closed(): void {
		eval( 'final class Two_Factor_Core {}' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- stub of an optional plugin, missing the method.
		$this->assertSame( 409, $this->app_login_status() );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_wp2fa_class_without_its_method_fails_closed(): void {
		eval( 'namespace WP2FA\Admin\Helpers; final class User_Helper { public static function is_user_using_two_factor( $id ): bool { return false; } }' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- stub, missing is_enforced.
		$this->assertSame( 409, $this->app_login_status() );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_wordfence_object_without_requires_2fa_fails_closed(): void {
		eval( 'namespace WordfenceLS; final class Controller_Users { public static function shared(): self { return new self(); } public function has_2fa_active( $u ): bool { return false; } }' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- stub, missing requires_2fa.
		$this->assertSame( 409, $this->app_login_status() );
	}
}
