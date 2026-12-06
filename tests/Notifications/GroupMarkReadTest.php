<?php // phpcs:disable Squiz.Commenting.FunctionComment.Missing -- concise, self-describing test methods.
/**
 * Reading a grouped notification reads every row in the group (card 10570367613).
 *
 * The list folds unread rows of one type about one object into one entry. Mark as
 * read sent that entry's id and marked one row, so 20 grouped reactions took the
 * unread count from 63 to 62.
 *
 * @package BuddyNext\Tests\Notifications
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Notifications;

use BuddyNext\Notifications\NotificationService;
use WP_UnitTestCase;

class GroupMarkReadTest extends WP_UnitTestCase {

	private int $user;

	private int $post;

	private int $other_post;

	public function set_up(): void {
		parent::set_up();
		global $wpdb;
		$this->user = self::factory()->user->create();
		foreach ( array( 'post', 'other_post' ) as $prop ) {
			$wpdb->insert(
				$wpdb->prefix . 'bn_posts',
				array(
					'user_id' => $this->user,
					'content' => 'Mine',
					'status'  => 'published',
				)
			);
			$this->$prop = (int) $wpdb->insert_id;
		}
	}

	/**
	 * Unread reactions on one post, each from a different member.
	 *
	 * @return int[] Ids, newest first.
	 */
	private function reactions( int $post_id, int $count ): array {
		global $wpdb;
		$ids = array();
		foreach ( self::factory()->user->create_many( $count ) as $i => $sender ) {
			$wpdb->insert(
				$wpdb->prefix . 'bn_notifications',
				array(
					'recipient_id' => $this->user,
					'sender_id'    => $sender,
					'type'         => 'bn.post_reacted',
					'object_type'  => 'post',
					'object_id'    => $post_id,
					'is_read'      => 0,
					'in_app'       => 1,
					'created_at'   => gmdate( 'Y-m-d H:i:s', time() - $i ),
				)
			);
			array_unshift( $ids, (int) $wpdb->insert_id );
		}
		return $ids;
	}

	public function test_the_list_shows_the_group_as_one_entry(): void {
		$this->reactions( $this->post, 20 );
		$items = ( new NotificationService() )->list_for_user( $this->user, null, 50 )['items'];

		$this->assertCount( 1, $items );
		$this->assertSame( 20, $items[0]['group_size'] );
	}

	public function test_mark_read_on_the_group_drops_unread_by_the_group_size(): void {
		$group   = $this->reactions( $this->post, 20 );
		$other   = $this->reactions( $this->other_post, 1 );
		$service = new NotificationService();
		$entries = array_column( $service->list_for_user( $this->user, null, 50 )['items'], null, 'group_size' );
		$entry   = (int) $entries[20]['id'];
		$this->assertSame( 21, $service->unread_count( $this->user ) );

		$this->assertSame( 20, $service->mark_read( $entry, $this->user ) );

		$this->assertSame( 1, $service->unread_count( $this->user ), 'the whole group is read, the other post is not' );
		$this->assertSame( 0, (int) $service->get( $other[0] )['is_read'] );
		$this->assertCount( 20, $group );
	}

	public function test_rest_read_marks_the_group(): void {
		$this->reactions( $this->post, 5 );
		$service = new NotificationService();
		$entry   = (int) $service->list_for_user( $this->user, null, 50 )['items'][0]['id'];
		wp_set_current_user( $this->user );

		$response = rest_do_request( new \WP_REST_Request( 'POST', '/buddynext/v1/me/notifications/' . $entry . '/read' ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 0, $service->unread_count( $this->user ) );
	}

	public function test_a_group_spread_over_two_pages_reads_whole_and_says_how_many(): void {
		$this->reactions( $this->post, 30 );
		$service = new NotificationService();
		$page    = $service->list_for_user( $this->user, null, 10 )['items'];
		$this->assertSame( 10, $page[0]['group_size'], 'precondition: the first page shows only part of the group' );
		wp_set_current_user( $this->user );

		$response = rest_do_request( new \WP_REST_Request( 'POST', '/buddynext/v1/me/notifications/' . (int) $page[0]['id'] . '/read' ) );

		$this->assertSame( 30, $response->get_data()['read'], 'the count the client subtracts is the rows updated' );
		$this->assertSame( 0, $service->unread_count( $this->user ) );

		$again = rest_do_request( new \WP_REST_Request( 'POST', '/buddynext/v1/me/notifications/' . (int) $page[0]['id'] . '/read' ) );
		$this->assertSame( 0, $again->get_data()['read'], 'reading it again clears nothing' );
	}

	public function test_an_ungroupable_type_reads_one_row(): void {
		add_filter( 'buddynext_notification_ungroupable_types', static fn() => array( 'bn.post_reacted' ) );
		$ids     = $this->reactions( $this->post, 3 );
		$service = new NotificationService();

		$service->mark_read( $ids[0], $this->user );

		$this->assertSame( 2, $service->unread_count( $this->user ) );
	}

	public function test_another_member_cannot_read_the_group(): void {
		$ids      = $this->reactions( $this->post, 3 );
		$stranger = self::factory()->user->create();
		$service  = new NotificationService();

		$this->assertWPError( $service->mark_read( $ids[0], $stranger ) );
		$this->assertSame( 3, $service->unread_count( $this->user ) );
	}
}
