<?php
/**
 * GET /me/connection-requests?filter=sent: the viewer's pending outgoing requests.
 *
 * @package BuddyNext\Tests\SocialGraph
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\SocialGraph;

use BuddyNext\Core\Installer;
use BuddyNext\SocialGraph\ConnectionController;
use WP_REST_Request;
use WP_REST_Server;

/**
 * @covers \BuddyNext\SocialGraph\ConnectionController::get_connection_requests
 * @covers \BuddyNext\SocialGraph\ConnectionService::pending_sent_rows
 * @covers \BuddyNext\SocialGraph\ConnectionService::pending_sent_count
 */
class SentConnectionRequestsTest extends \WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		Installer::run();

		global $wp_rest_server;
		$wp_rest_server = new WP_REST_Server();
		do_action( 'rest_api_init', $wp_rest_server );
		( new ConnectionController() )->register_routes();
	}

	public function tear_down(): void {
		global $wp_rest_server;
		$wp_rest_server = null;
		parent::tear_down();
	}

	private function get( array $params ): \WP_REST_Response {
		$request = new WP_REST_Request( 'GET', '/buddynext/v1/me/connection-requests' );
		foreach ( $params as $key => $value ) {
			$request->set_param( $key, $value );
		}
		return rest_do_request( $request );
	}

	public function test_sent_lists_outgoing_pending_newest_first_with_total_and_sent_at(): void {
		$me     = self::factory()->user->create();
		$others = self::factory()->user->create_many( 3 );
		$inbox  = self::factory()->user->create();
		$svc    = buddynext_service( 'connections' );

		$svc->send_request( $me, $others[0], '', '2026-01-01 10:00:00' );
		$svc->send_request( $me, $others[1], '', '2026-01-02 10:00:00' );
		$svc->send_request( $me, $others[2], '', '2026-01-03 10:00:00' );
		$svc->send_request( $inbox, $me ); // Received, never in the sent list.
		$svc->accept_request( $others[2], $me ); // Accepted, no longer pending.

		wp_set_current_user( $me );
		$response = $this->get(
			array(
				'filter'   => 'sent',
				'per_page' => 1,
			)
		);
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'sent', $data['filter'] );
		$this->assertSame( 2, $data['total'] );
		$this->assertSame( array( $others[1] ), $data['ids'] );
		$this->assertTrue( $data['has_more'] );
		$this->assertSame( '2026-01-02T10:00:00Z', ( (array) $data['sent_at'] )[ $others[1] ] );

		$page2 = $this->get(
			array(
				'filter'   => 'sent',
				'per_page' => 1,
				'page'     => 2,
			)
		)->get_data();
		$this->assertSame( array( $others[0] ), $page2['ids'] );
		$this->assertFalse( $page2['has_more'] );
	}

	public function test_default_filter_is_still_the_received_inbox(): void {
		$me   = self::factory()->user->create();
		$from = self::factory()->user->create();
		$to   = self::factory()->user->create();
		$svc  = buddynext_service( 'connections' );
		$svc->send_request( $from, $me );
		$svc->send_request( $me, $to );

		wp_set_current_user( $me );
		$data = $this->get( array() )->get_data();

		$this->assertSame( array( $from ), $data['ids'] );
		$this->assertArrayNotHasKey( 'sent_at', $data );
	}

	public function test_cancel_through_existing_withdraw_drops_it_from_sent_and_count(): void {
		$me  = self::factory()->user->create();
		$to  = self::factory()->user->create();
		$svc = buddynext_service( 'connections' );
		$svc->send_request( $me, $to );

		wp_set_current_user( $me );
		$this->assertSame( 1, $this->get( array( 'filter' => 'sent' ) )->get_data()['total'] );

		$delete = rest_do_request( new WP_REST_Request( 'DELETE', "/buddynext/v1/users/{$to}/connect" ) );
		$this->assertSame( 200, $delete->get_status() );

		$data = $this->get( array( 'filter' => 'sent' ) )->get_data();
		$this->assertSame( 0, $data['total'] );
		$this->assertSame( array(), $data['ids'] );
	}

	public function test_unknown_filter_is_rejected(): void {
		wp_set_current_user( self::factory()->user->create() );
		$this->assertSame( 400, $this->get( array( 'filter' => 'everything' ) )->get_status() );
	}
}
