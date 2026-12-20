<?php
/**
 * The apps' account deletion: a WordPress personal-data erasure request.
 *
 * @package BuddyNext\Tests\Profile
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Profile;

use WP_REST_Request;

/**
 * POST /me/account/erasure-request creates core's remove_personal_data request,
 * follows the "Allow account deletion" setting, and agrees with /app/config.
 *
 * @covers \BuddyNext\Profile\ProfileController::request_account_erasure
 */
class AccountErasureRequestTest extends \WP_UnitTestCase {

	/**
	 * Member under test.
	 *
	 * @var int
	 */
	private int $member;

	/**
	 * A signed-in member, deletion allowed.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();
		do_action( 'rest_api_init' );
		delete_option( 'buddynext_allow_account_deletion' );
		$this->member = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		wp_set_current_user( $this->member );
	}

	/**
	 * Restore the setting.
	 *
	 * @return void
	 */
	public function tear_down(): void {
		delete_option( 'buddynext_allow_account_deletion' );
		parent::tear_down();
	}

	/**
	 * Send the request.
	 *
	 * @return \WP_REST_Response
	 */
	private function request() {
		return rest_do_request( new WP_REST_Request( 'POST', '/buddynext/v1/me/account/erasure-request' ) );
	}

	/**
	 * The member gets one pending core erasure request; a repeat answers the open one.
	 *
	 * @return void
	 */
	public function test_creates_one_core_erasure_request(): void {
		$first = $this->request();
		$this->assertSame( 201, $first->get_status() );
		$this->assertSame( 'requested', $first->get_data()['status'] );

		$email    = get_userdata( $this->member )->user_email;
		$requests = get_posts(
			array(
				'post_type'   => 'user_request',
				'post_name'   => 'remove_personal_data',
				'title'       => $email,
				'post_status' => 'any',
				'numberposts' => 5,
			)
		);
		$this->assertCount( 1, $requests );
		$this->assertSame( 'remove_personal_data', $requests[0]->post_name );

		$again = $this->request();
		$this->assertSame( 200, $again->get_status(), 'A second request is not an error.' );
		$this->assertSame( 'pending', $again->get_data()['status'] );
		$this->assertTrue( (bool) get_userdata( $this->member ), 'The account is never deleted by the request itself.' );
	}

	/**
	 * The setting off refuses the request and the config says so.
	 *
	 * @return void
	 */
	public function test_setting_off_refuses_and_config_agrees(): void {
		update_option( 'buddynext_allow_account_deletion', '0' );

		$response = $this->request();
		$this->assertSame( 403, $response->get_status() );
		$this->assertSame( 'deletion_disabled', $response->get_data()['code'] );

		$account = rest_do_request( new WP_REST_Request( 'GET', '/buddynext/v1/app/config' ) )->get_data()['account'];
		$this->assertFalse( $account['deletion_allowed'] );
		$this->assertSame( 'request', $account['deletion_mode'] );
		$this->assertSame( '/buddynext/v1/me/account/erasure-request', $account['deletion_request_path'] );
		$this->assertIsBool( $account['data_export_allowed'] );
	}

	/**
	 * A guest cannot ask.
	 *
	 * @return void
	 */
	public function test_guest_is_refused(): void {
		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->request()->get_status() );
	}
}
