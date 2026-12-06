<?php
/**
 * A held member refused by a partner's gate is told why, not to log in.
 *
 * @package BuddyNext\Tests\Auth
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Auth;

use BuddyNext\Auth\RestHoldGate;
use BuddyNext\Core\Installer;
use WP_Error;
use WP_REST_Request;

/**
 * Card 10552473233: MediaVerse's gate learns only "no" from mvs_rest_can_access,
 * so a suspended member's DM came back 401 "This community is private. Please log
 * in" (on a public community too), with no appeal link.
 *
 * @covers \BuddyNext\Auth\RestHoldGate::explain_partner_refusal
 */
class PartnerRefusalReasonTest extends \WP_UnitTestCase {

	/**
	 * The gate under test.
	 *
	 * @var RestHoldGate
	 */
	private RestHoldGate $gate;

	/**
	 * Register the gate.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();
		Installer::run();
		$this->gate = new RestHoldGate();
		$this->gate->register();
	}

	/**
	 * Drop the filters this test registered.
	 *
	 * @return void
	 */
	public function tear_down(): void {
		remove_all_filters( 'mvs_rest_require_auth' );
		remove_all_filters( 'mvs_rest_can_access' );
		remove_filter( 'rest_pre_dispatch', array( $this->gate, 'gate' ), 11 );
		remove_filter( 'rest_pre_dispatch', array( $this->gate, 'explain_partner_refusal' ), 12 );
		unset( $_SERVER['REQUEST_METHOD'] );
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/**
	 * What the partner's gate answered, then BuddyNext's pass over it, for a request.
	 *
	 * @param string $method HTTP method.
	 * @return mixed
	 */
	private function partner_answer( string $method ) {
		$_SERVER['REQUEST_METHOD'] = $method;
		$request                   = new WP_REST_Request( $method, '/mvs/v1/conversations' );
		// Exactly what MediaVerse's CommunityPrivacyGate returns when can_access is false.
		$refused = apply_filters( 'mvs_rest_can_access', is_user_logged_in(), $request )
			? null
			: new WP_Error( 'mvs_community_private', 'This community is private. Please log in to view it.', array( 'status' => 401 ) );

		return apply_filters( 'rest_pre_dispatch', $refused, rest_get_server(), $request );
	}

	/**
	 * Suspend a member.
	 *
	 * @return int
	 */
	private function suspended_member(): int {
		$user_id = self::factory()->user->create();
		( new \BuddyNext\Moderation\ModerationService() )->suspend_user( $user_id, 0, 'test', array( 'duration_days' => 30 ) );
		wp_set_current_user( $user_id );
		return $user_id;
	}

	/**
	 * A suspended member's partner write gets the suspension notice and appeal link.
	 *
	 * @return void
	 */
	public function test_a_suspended_member_is_told_they_are_suspended(): void {
		$this->suspended_member();

		$answer = $this->partner_answer( 'POST' );

		$this->assertInstanceOf( WP_Error::class, $answer );
		$this->assertSame( 'forbidden', $answer->get_error_code() );
		$data = (array) $answer->get_error_data();
		$this->assertSame( 403, $data['status'] );
		$this->assertSame( \BuddyNext\Core\PageRouter::account_status_url(), $data['appeal_url'] );
	}

	/**
	 * Reading stays normal for a plain suspension (owner decision, plan section 0).
	 *
	 * @return void
	 */
	public function test_a_suspended_member_still_reads(): void {
		$this->suspended_member();

		$this->assertNull( $this->partner_answer( 'GET' ) );
	}

	/**
	 * A write the client dressed as a read (?_method=GET on a POST, a batch) still gets the suspension notice.
	 *
	 * @return void
	 */
	public function test_a_write_sent_as_a_read_still_names_the_suspension(): void {
		$this->suspended_member();
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$request                   = new WP_REST_Request( 'GET', '/mvs/v1/conversations' );
		$refused                   = new WP_Error( 'mvs_community_private', 'This community is private. Please log in to view it.', array( 'status' => 401 ) );

		$answer = apply_filters( 'rest_pre_dispatch', $refused, rest_get_server(), $request );

		$this->assertSame( 'forbidden', $answer->get_error_code() );
		$this->assertArrayHasKey( 'appeal_url', (array) $answer->get_error_data() );
	}

	/**
	 * A guest keeps the partner's own login message.
	 *
	 * @return void
	 */
	public function test_a_guest_keeps_the_login_message(): void {
		add_filter( 'mvs_rest_can_access', '__return_false', 1 );

		$answer = $this->partner_answer( 'POST' );

		$this->assertSame( 'mvs_community_private', $answer->get_error_code() );
		$this->assertSame( 401, $answer->get_error_data()['status'] );
	}
}
