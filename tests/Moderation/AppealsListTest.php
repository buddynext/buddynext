<?php
/**
 * Tests for the admin pending-appeals list endpoint.
 *
 * @package BuddyNext\Tests\Moderation
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Moderation;

use BuddyNext\Core\Installer;
use BuddyNext\Moderation\ModerationService;
use WP_REST_Request;

/**
 * @covers \BuddyNext\Moderation\ModerationController::list_appeals
 * @covers \BuddyNext\Moderation\ModerationService::get_pending_appeals
 * @covers \BuddyNext\Moderation\ModerationService::count_pending_appeals
 */
class AppealsListTest extends \WP_Test_REST_TestCase {

	private ModerationService $service;

	public function set_up(): void {
		parent::set_up();
		Installer::run();
		$this->service = new ModerationService();
	}

	private function seed_pending_appeal(): int {
		$user  = self::factory()->user->create();
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->service->suspend_user( $user, $admin, 'spam' );
		$this->service->create_appeal( $user, 'Please reconsider' );
		return $user;
	}

	public function test_list_appeals_requires_admin(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$request = new WP_REST_Request( 'GET', '/buddynext/v1/appeals' );
		$request->set_param( 'per_page', 20 );
		$request->set_param( 'page', 1 );
		$response = rest_do_request( $request );
		$this->assertContains( $response->get_status(), array( 401, 403 ) );
	}

	public function test_list_appeals_returns_envelope_for_admin(): void {
		$this->seed_pending_appeal();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$request = new WP_REST_Request( 'GET', '/buddynext/v1/appeals' );
		$request->set_param( 'per_page', 20 );
		$request->set_param( 'page', 1 );
		$response = rest_do_request( $request );

		$this->assertSame( 200, $response->get_status() );
		$data = $response->get_data();
		$this->assertArrayHasKey( 'items', $data );
		$this->assertArrayHasKey( 'total', $data );
		$this->assertSame( 1, $data['total'] );
		$this->assertCount( 1, $data['items'] );
		$this->assertArrayHasKey( 'message', $data['items'][0] );
		$this->assertSame( 'pending', $data['items'][0]['status'] );
	}

	/** A moderator reads what the appeal is about, not the message alone. */
	public function test_each_appeal_names_the_suspension(): void {
		$user = $this->seed_pending_appeal();
		$row  = $this->service->get_pending_appeals()[0];
		$this->assertSame( $user, $row['user_id'] );
		$this->assertSame( 'Suspended (no end date). spam', $row['suspension'] );
	}

	/** An appeal waits only while its suspension runs, however that ends. */
	public function test_an_appeal_leaves_the_queue_when_its_suspension_ends(): void {
		global $wpdb;
		$admin   = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$lifted  = $this->seed_pending_appeal();
		$expired = $this->seed_pending_appeal();
		$running = $this->seed_pending_appeal();
		$ids     = array_column( $this->service->get_pending_appeals(), 'id', 'user_id' );

		$this->assertTrue( $this->service->unsuspend_user( $lifted, $admin ) );
		$wpdb->update( $wpdb->prefix . 'bn_user_suspensions', array( 'expires_at' => gmdate( 'Y-m-d H:i:s', time() - 60 ) ), array( 'user_id' => $expired ) );

		$this->assertSame( array( $running ), array_column( $this->service->get_pending_appeals(), 'user_id' ) );
		$this->assertSame( 1, $this->service->count_pending_appeals() );
		$this->assertSame( array(), $this->service->get_user_appeals( $lifted ), 'The member no longer reads "pending".' );
		$this->assertCount( 1, $this->service->get_user_appeals( $running ) );

		// A page opened before that cannot send "denied" after "restored".
		$told = did_action( 'buddynext_appeal_resolved' );
		foreach ( array( $lifted, $expired ) as $user ) {
			$this->assertSame( 'bn_not_suspended', $this->service->resolve_appeal( $ids[ $user ], $admin, 'denied' )->get_error_code() );
		}
		$this->assertSame( $told, did_action( 'buddynext_appeal_resolved' ) );
		$this->assertTrue( $this->service->resolve_appeal( $ids[ $running ], $admin, 'approved' ) );
		$this->assertCount( 1, $this->service->get_user_appeals( $running ), 'A decided appeal stays in their history.' );
	}

	public function test_count_pending_appeals(): void {
		$this->seed_pending_appeal();
		$this->seed_pending_appeal();
		$this->assertSame( 2, $this->service->count_pending_appeals() );
	}
}
