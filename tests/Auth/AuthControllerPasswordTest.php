<?php
/**
 * Tests for the POST /auth/change-password REST endpoint.
 *
 * @package BuddyNext\Tests\Auth
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Auth;

use BuddyNext\Core\Installer;
use WP_REST_Request;

/**
 * @covers \BuddyNext\Auth\AuthController::change_password
 */
class AuthControllerPasswordTest extends \WP_Test_REST_TestCase {

	private int $user_id;
	private string $current_password = 'OldP@ssw0rd!';

	public function set_up(): void {
		parent::set_up();
		Installer::run();

		$this->user_id = self::factory()->user->create(
			array(
				'user_pass'  => $this->current_password,
				'user_login' => 'pwtester' . uniqid(),
			)
		);
		wp_set_current_user( $this->user_id );
	}

	private function post( array $body ) {
		$request = new WP_REST_Request( 'POST', '/buddynext/v1/auth/change-password' );
		$request->set_body_params( $body );
		return rest_do_request( $request );
	}

	public function test_happy_path_changes_password_and_returns_200(): void {
		$response = $this->post(
			array(
				'current_password' => $this->current_password,
				'new_password'     => 'NewP@ssw0rd!',
			)
		);

		$this->assertSame( 200, $response->get_status() );
		$data = $response->get_data();
		$this->assertTrue( $data['saved'] );

		// New password must verify; the old one must not.
		$fresh = get_userdata( $this->user_id );
		$this->assertTrue( wp_check_password( 'NewP@ssw0rd!', $fresh->user_pass, $this->user_id ) );
		$this->assertFalse( wp_check_password( $this->current_password, $fresh->user_pass, $this->user_id ) );
	}

	public function test_wrong_current_password_returns_422(): void {
		$response = $this->post(
			array(
				'current_password' => 'NotMyPassword',
				'new_password'     => 'NewP@ssw0rd!',
			)
		);

		$this->assertSame( 422, $response->get_status() );
		$body = $response->get_data();
		$this->assertFalse( $body['saved'] );
		$this->assertArrayHasKey( 'current_password', $body['errors'] );
	}

	/**
	 * A social-only member never saw their password (we generated it), so setting a
	 * first one must not demand a "current" they cannot possibly supply. This is the
	 * ONLY case where the current-password check stands down, and it stands down on
	 * positive evidence — the bn_password_generated marker — not on the absence of a
	 * flag. test_wrong_current_password_returns_422() is the other half of the pair:
	 * an account with no marker at all (a user who predates the plugin, an
	 * admin-created user, a BuddyPress migration) must still prove its password.
	 *
	 * @return void
	 */
	public function test_generated_password_member_can_set_a_first_password(): void {
		\BuddyNext\Auth\AuthController::mark_password_generated( $this->user_id );

		$response = $this->post( array( 'new_password' => 'NewP@ssw0rd!' ) );

		$this->assertSame( 200, $response->get_status() );
		$body = $response->get_data();
		$this->assertTrue( $body['saved'] );

		$fresh = get_userdata( $this->user_id );
		$this->assertTrue( wp_check_password( 'NewP@ssw0rd!', $fresh->user_pass, $this->user_id ) );
	}

	public function test_same_as_current_password_returns_422(): void {
		$response = $this->post(
			array(
				'current_password' => $this->current_password,
				'new_password'     => $this->current_password,
			)
		);

		$this->assertSame( 422, $response->get_status() );
		$body = $response->get_data();
		$this->assertFalse( $body['saved'] );
		$this->assertArrayHasKey( 'new_password', $body['errors'] );
	}

	public function test_short_new_password_returns_422(): void {
		$response = $this->post(
			array(
				'current_password' => $this->current_password,
				'new_password'     => 'short',
			)
		);

		$this->assertSame( 422, $response->get_status() );
		$body = $response->get_data();
		$this->assertArrayHasKey( 'new_password', $body['errors'] );
	}

	/**
	 * Weak 8+ character passwords are refused on change and on sign-up; the filter
	 * turns the strength rule off and a mixed password still passes.
	 */
	public function test_weak_passwords_are_refused(): void {
		$login = get_userdata( $this->user_id )->user_login;
		foreach ( array( 'password', '12345678', 'qwertyuiop', 'abcdefgh', 'aaaaaaaa1', $login . '2026', 'password   ', 'abcd    ' ) as $weak ) {
			$response = $this->post(
				array(
					'current_password' => $this->current_password,
					'new_password'     => $weak,
				)
			);
			$this->assertSame( 422, $response->get_status(), $weak );
		}

		$request = new WP_REST_Request( 'POST', '/buddynext/v1/auth/register' );
		$request->set_body_params(
			array(
				'email'    => 'weak' . uniqid() . '@example.com',
				'password' => '12345678',
			)
		);
		$data = rest_do_request( $request )->get_data();
		$this->assertArrayHasKey( 'password', $data['data']['fields'] ?? $data['errors'] ?? array() );

		// A reset link is checked before the password: no rule is revealed without a valid key.
		$reset = new WP_REST_Request( 'POST', '/buddynext/v1/auth/reset-password' );
		$reset->set_body_params(
			array(
				'key'      => 'not-a-key',
				'login'    => $login,
				'password' => '12345678',
			)
		);
		$this->assertSame( 400, rest_do_request( $reset )->get_status() );

		add_filter( 'buddynext_password_min_strength', '__return_zero' );
		$this->assertSame( '', \BuddyNext\Auth\PasswordPolicy::error( 'password' ) );
		remove_filter( 'buddynext_password_min_strength', '__return_zero' );
		$this->assertSame( '', \BuddyNext\Auth\PasswordPolicy::error( 'Tide-Lantern-42' ) );
	}

	public function test_unauthenticated_returns_401(): void {
		wp_set_current_user( 0 );
		$response = $this->post(
			array(
				'current_password' => $this->current_password,
				'new_password'     => 'NewP@ssw0rd!',
			)
		);
		$this->assertSame( 401, $response->get_status() );
	}
}
