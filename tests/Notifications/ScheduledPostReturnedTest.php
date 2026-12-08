<?php
/**
 * A scheduled post that gives up after failed publishes tells its author where it went.
 *
 * QA bounce on 10578621218 item 2: buddynext_scheduled_publish_failed fired with no listener,
 * so the post vanished from the author's queue without a word.
 *
 * @package BuddyNext\Tests\Notifications
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Notifications;

use BuddyNext\Core\Installer;
use BuddyNext\Core\PageRouter;
use BuddyNext\Notifications\NotificationMessageService;

/**
 * @covers \BuddyNext\Notifications\NotificationListener::on_scheduled_publish_failed
 */
class ScheduledPostReturnedTest extends \WP_UnitTestCase {

	private int $author;
	private int $post;

	public function set_up(): void {
		parent::set_up();
		Installer::run();
		$this->author = self::factory()->user->create();
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->insert( $wpdb->prefix . 'bn_posts', array( 'user_id' => $this->author, 'type' => 'text', 'content' => 'later', 'privacy' => 'public', 'status' => 'draft', 'created_at' => current_time( 'mysql', true ) ) );
		$this->post = (int) $wpdb->insert_id;
	}

	private function rows(): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}bn_notifications WHERE recipient_id = %d AND type = 'bn.scheduled_post_returned'", $this->author ), ARRAY_A );
	}

	public function test_failed_publish_tells_the_author(): void {
		do_action( 'buddynext_scheduled_publish_failed', $this->post, 3 );

		$rows = $this->rows();
		$this->assertCount( 1, $rows );
		$this->assertSame( 0, (int) $rows[0]['sender_id'] );

		$out = ( new NotificationMessageService() )->compose( $rows[0] );
		$this->assertSame( 'Your scheduled post could not be published. It is back in your drafts.', $out['message'] );
		$this->assertSame( trailingslashit( PageRouter::profile_url( $this->author ) ) . 'scheduled/', $out['url'] );
	}

	public function test_admin_cancel_names_the_admin(): void {
		$admin = self::factory()->user->create( array( 'display_name' => 'Site Admin' ) );
		$out   = ( new NotificationMessageService() )->compose(
			array(
				'type'         => 'bn.scheduled_post_returned',
				'sender_id'    => $admin,
				'recipient_id' => $this->author,
				'object_id'    => $this->post,
				'data'         => array( 'reason' => 'cancelled' ),
			)
		);
		$this->assertSame( 'Site Admin cancelled your scheduled post. It is back in your drafts.', $out['message'] );
	}

	public function test_a_missing_post_tells_no_one(): void {
		do_action( 'buddynext_scheduled_publish_failed', 999999, 3 );
		$this->assertCount( 0, $this->rows() );
	}
}
