<?php
/**
 * Tests for NotificationController REST endpoints.
 *
 * @package BuddyNext\Tests\Notifications
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Notifications;

use BuddyNext\Core\Installer;
use BuddyNext\Notifications\NotificationService;
use WP_REST_Request;

/**
 * @covers \BuddyNext\Notifications\NotificationController
 */
class NotificationControllerTest extends \WP_Test_REST_TestCase {

	private NotificationService $notif_service;
	private int $user_id;
	private int $sender_id;

	public function set_up(): void {
		parent::set_up();
		Installer::run();
		$this->notif_service = new NotificationService();
		$this->user_id       = self::factory()->user->create();
		$this->sender_id     = self::factory()->user->create();
	}

	public function test_list_notifications_requires_auth(): void {
		$request  = new WP_REST_Request( 'GET', '/buddynext/v1/me/notifications' );
		$response = rest_do_request( $request );

		$this->assertSame( 401, $response->get_status() );
	}

	/**
	 * DELETE /me/notifications removes the member's own rows in one request and
	 * cannot touch anyone else's.
	 *
	 * @return void
	 */
	public function test_bulk_delete_removes_only_the_members_own_rows(): void {
		global $wpdb;
		$make = fn( int $recipient, int $object ): int => (int) $this->notif_service->create(
			array(
				'recipient_id' => $recipient,
				'sender_id'    => $recipient === $this->user_id ? $this->sender_id : $this->user_id,
				'type'         => 'bn.new_follower',
				'object_type'  => 'user',
				'object_id'    => $object,
			)
		);
		$mine   = array( $make( $this->user_id, 101 ), $make( $this->user_id, 102 ), $make( $this->user_id, 103 ) );
		$theirs = $make( $this->sender_id, 104 );
		$exists = static fn( int $id ): bool => (bool) $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$wpdb->prefix}bn_notifications WHERE id = %d", $id ) );

		$guest = new WP_REST_Request( 'DELETE', '/buddynext/v1/me/notifications' );
		$guest->set_param( 'ids', array( $mine[0] ) );
		$this->assertSame( 401, rest_do_request( $guest )->get_status() );

		wp_set_current_user( $this->user_id );
		$request = new WP_REST_Request( 'DELETE', '/buddynext/v1/me/notifications' );
		$request->set_param( 'ids', array( $mine[0], $mine[1], $theirs ) );
		$response = rest_do_request( $request );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 2, $response->get_data()['deleted'] );
		$this->assertFalse( $exists( $mine[0] ) );
		$this->assertFalse( $exists( $mine[1] ) );
		$this->assertTrue( $exists( $mine[2] ), 'A row that was not selected stays.' );
		$this->assertTrue( $exists( $theirs ), 'Another member\'s row is never deleted.' );
	}

	public function test_list_notifications_returns_200(): void {
		wp_set_current_user( $this->user_id );

		$request  = new WP_REST_Request( 'GET', '/buddynext/v1/me/notifications' );
		$response = rest_do_request( $request );

		$this->assertSame( 200, $response->get_status() );
	}

	public function test_list_notifications_response_shape(): void {
		wp_set_current_user( $this->user_id );

		$request  = new WP_REST_Request( 'GET', '/buddynext/v1/me/notifications' );
		$response = rest_do_request( $request );
		$data     = $response->get_data();

		$this->assertArrayHasKey( 'items', $data );
		$this->assertArrayHasKey( 'next_cursor', $data );
	}

	public function test_list_notifications_items_include_message(): void {
		wp_set_current_user( $this->user_id );

		$this->notif_service->create(
			array(
				'recipient_id' => $this->user_id,
				'sender_id'    => $this->sender_id,
				'type'         => 'bn.new_follower',
				'object_type'  => 'user',
				'object_id'    => $this->sender_id,
			)
		);

		$request  = new WP_REST_Request( 'GET', '/buddynext/v1/me/notifications' );
		$response = rest_do_request( $request );
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status() );
		$this->assertNotEmpty( $data['items'] );

		$first = $data['items'][0];
		$this->assertArrayHasKey( 'message', $first );
		$this->assertArrayHasKey( 'url', $first );
		$this->assertArrayHasKey( 'icon', $first );
		$this->assertArrayHasKey( 'tone', $first );
		$this->assertArrayHasKey( 'label', $first );
		$this->assertArrayHasKey( 'actor_name', $first );

		$this->assertNotSame( '', $first['message'] );
		$this->assertStringContainsString( 'started following you', $first['message'] );
		$this->assertStringNotContainsString( 'sent you a notification', $first['message'] );
	}

	/**
	 * A notice with no person behind it carries no actor name; one from a member keeps theirs.
	 *
	 * @return void
	 */
	public function test_a_system_notice_names_no_actor(): void {
		wp_set_current_user( $this->user_id );

		$this->notif_service->create(
			array(
				'recipient_id' => $this->user_id,
				'sender_id'    => 0,
				'type'         => 'bn.user_unsuspended',
				'object_type'  => 'user',
				'object_id'    => $this->user_id,
			)
		);
		$this->notif_service->create(
			array(
				'recipient_id' => $this->user_id,
				'sender_id'    => $this->sender_id,
				'type'         => 'bn.new_follower',
				'object_type'  => 'user',
				'object_id'    => $this->sender_id,
			)
		);

		$items  = (array) rest_do_request( new WP_REST_Request( 'GET', '/buddynext/v1/me/notifications' ) )->get_data()['items'];
		$by_type = array_column( $items, null, 'type' );

		$this->assertSame( '', $by_type['bn.user_unsuspended']['actor_name'], 'No actor: no "Someone".' );
		$this->assertNotSame( '', $by_type['bn.user_unsuspended']['label'], 'The type label leads instead.' );
		$this->assertSame( get_userdata( $this->sender_id )->display_name, $by_type['bn.new_follower']['actor_name'] );
	}

	public function test_unread_count_requires_auth(): void {
		$request  = new WP_REST_Request( 'GET', '/buddynext/v1/me/notifications/unread-count' );
		$response = rest_do_request( $request );

		$this->assertSame( 401, $response->get_status() );
	}

	public function test_unread_count_returns_correct_value(): void {
		wp_set_current_user( $this->user_id );

		$this->notif_service->create(
			array(
				'recipient_id' => $this->user_id,
				'sender_id'    => $this->sender_id,
				'type'         => 'bn.new_follower',
			)
		);

		$request  = new WP_REST_Request( 'GET', '/buddynext/v1/me/notifications/unread-count' );
		$response = rest_do_request( $request );
		$data     = $response->get_data();

		$this->assertArrayHasKey( 'count', $data );
		$this->assertSame( 1, $data['count'] );
	}

	public function test_mark_read_requires_auth(): void {
		$notif_id = $this->notif_service->create(
			array(
				'recipient_id' => $this->user_id,
				'sender_id'    => $this->sender_id,
				'type'         => 'bn.new_follower',
			)
		);

		$request  = new WP_REST_Request( 'POST', '/buddynext/v1/me/notifications/' . $notif_id . '/read' );
		$response = rest_do_request( $request );

		$this->assertSame( 401, $response->get_status() );
	}

	public function test_mark_all_read_returns_200(): void {
		wp_set_current_user( $this->user_id );

		$this->notif_service->create(
			array(
				'recipient_id' => $this->user_id,
				'sender_id'    => $this->sender_id,
				'type'         => 'bn.new_follower',
			)
		);

		$request  = new WP_REST_Request( 'POST', '/buddynext/v1/me/notifications/read-all' );
		$response = rest_do_request( $request );

		$this->assertSame( 200, $response->get_status() );
	}

	/**
	 * Channels endpoint now ships the sound toggle (notifications completion
	 * Wave C / D2). Defaults to false; PUT honours the boolean.
	 */
	public function test_channels_endpoint_includes_sound_key(): void {
		wp_set_current_user( $this->user_id );

		$request  = new WP_REST_Request( 'GET', '/buddynext/v1/me/notification-channels' );
		$response = rest_do_request( $request );
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status() );
		$this->assertArrayHasKey( 'channels', $data );
		$this->assertArrayHasKey( 'sound', $data['channels'] );
		$this->assertFalse( $data['channels']['sound'] );
	}

	/**
	 * PUT /me/notification-channels with sound=true persists across reads.
	 */
	public function test_channels_endpoint_persists_sound_toggle(): void {
		wp_set_current_user( $this->user_id );

		$put = new WP_REST_Request( 'PUT', '/buddynext/v1/me/notification-channels' );
		$put->set_header( 'Content-Type', 'application/json' );
		$put->set_body( wp_json_encode( array( 'sound' => true ) ) );

		$response = rest_do_request( $put );
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status() );
		$this->assertTrue( $data['channels']['sound'] );

		// Re-fetch and confirm persistence.
		$get      = new WP_REST_Request( 'GET', '/buddynext/v1/me/notification-channels' );
		$response = rest_do_request( $get );
		$data     = $response->get_data();
		$this->assertTrue( $data['channels']['sound'] );
	}

	/**
	 * Unread-count endpoint shape — relied on by the background poller (C1).
	 */
	public function test_unread_count_response_shape(): void {
		wp_set_current_user( $this->user_id );

		$request  = new WP_REST_Request( 'GET', '/buddynext/v1/me/notifications/unread-count' );
		$response = rest_do_request( $request );
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status() );
		$this->assertArrayHasKey( 'count', $data );
		$this->assertIsInt( $data['count'] );
	}

	/**
	 * The mark-all-read route also accepts PUT (REST verbs were both
	 * registered in Wave 1 so the in-app dropdown could use the canonical verb).
	 */
	public function test_mark_all_read_accepts_put(): void {
		wp_set_current_user( $this->user_id );

		$this->notif_service->create(
			array(
				'recipient_id' => $this->user_id,
				'sender_id'    => $this->sender_id,
				'type'         => 'bn.new_follower',
			)
		);

		$request  = new WP_REST_Request( 'PUT', '/buddynext/v1/me/notifications/read-all' );
		$response = rest_do_request( $request );

		$this->assertSame( 200, $response->get_status() );

		$count_req  = new WP_REST_Request( 'GET', '/buddynext/v1/me/notifications/unread-count' );
		$count_res  = rest_do_request( $count_req );
		$count_data = $count_res->get_data();
		$this->assertSame( 0, $count_data['count'] );
	}

	/**
	 * by_tab: the notifications page's per-tab unread badges.
	 *
	 * @return void
	 */
	public function test_unread_count_by_tab(): void {
		wp_set_current_user( $this->user_id );
		foreach ( array( 'bn.new_follower', 'bn.connection_accepted', 'bn.mention' ) as $type ) {
			$this->notif_service->create(
				array(
					'recipient_id' => $this->user_id,
					'sender_id'    => $this->sender_id,
					'type'         => $type,
				)
			);
		}

		$tabs = rest_do_request( new WP_REST_Request( 'GET', '/buddynext/v1/me/notifications/unread-count' ) )->get_data()['by_tab'];

		$this->assertSame( 3, $tabs['unread'] );
		$this->assertSame( 2, $tabs['follow'], 'Follows tab: a follow and a connection.' );
		$this->assertSame( 1, $tabs['mention'] );
		$this->assertSame( 0, $tabs['message'] );
		// The integration tabs (Jobs, Achievements) report alongside the fixed ones.
		$this->assertSame(
			array_merge( array( 'unread' ), array_keys( \BuddyNext\Notifications\NotificationService::TAB_TYPES ), array_keys( \BuddyNext\Notifications\NotificationService::SOURCE_TABS ) ),
			array_keys( $tabs )
		);
	}

	/**
	 * GET /me/notifications/this-week returns the sidebar card's numbers (or a
	 * clean 404 when the Sidebar feature, and so the card, is off). Never a fatal.
	 *
	 * @return void
	 */
	public function test_this_week_matches_the_sidebar_card(): void {
		wp_set_current_user( $this->user_id );
		$this->notif_service->create(
			array(
				'recipient_id' => $this->user_id,
				'sender_id'    => $this->sender_id,
				'type'         => 'bn.new_follower',
			)
		);

		$response = rest_do_request( new WP_REST_Request( 'GET', '/buddynext/v1/me/notifications/this-week' ) );
		$widgets  = buddynext_service( 'sidebar_widgets' );
		if ( $widgets instanceof \BuddyNext\Sidebar\WidgetService ) {
			$this->assertSame( 200, $response->get_status() );
			$this->assertSame( $widgets->weekly_stats( $this->user_id ), $response->get_data() );
			$this->assertSame( 1, $response->get_data()['notifications'] );
		} else {
			$this->assertSame( 404, $response->get_status() );
		}

		wp_set_current_user( 0 );
		$this->assertSame( 401, rest_do_request( new WP_REST_Request( 'GET', '/buddynext/v1/me/notifications/this-week' ) )->get_status() );
	}

	/**
	 * With the Sidebar feature off its service is never bound: the route answers
	 * a clean 404 and the card draws without a fatal.
	 *
	 * @return void
	 */
	public function test_this_week_is_a_clean_404_when_sidebar_is_off(): void {
		$container = \BuddyNext\Core\Container::instance();
		$bindings  = new \ReflectionProperty( $container, 'bindings' );
		$resolved  = new \ReflectionProperty( $container, 'resolved' );
		$saved     = array( $bindings->getValue( $container ), $resolved->getValue( $container ) );
		$off       = array( 'sidebar_widgets' => 1 );
		$bindings->setValue( $container, array_diff_key( $saved[0], $off ) );
		$resolved->setValue( $container, array_diff_key( $saved[1], $off ) );
		try {
			wp_set_current_user( $this->user_id );
			$response = rest_do_request( new WP_REST_Request( 'GET', '/buddynext/v1/me/notifications/this-week' ) );
			$this->assertSame( 404, $response->get_status() );
			$this->assertSame( 'bn_feature_disabled', $response->get_data()['code'] );

			ob_start();
			buddynext_get_template( 'parts/sidebar-this-week-stats.php', array( 'user_id' => $this->user_id ) );
			$this->assertIsString( ob_get_clean() );
		} finally {
			$bindings->setValue( $container, $saved[0] );
			$resolved->setValue( $container, $saved[1] );
		}
	}
}
