<?php // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- test fixtures.
/**
 * A scheduled post an admin cancels is not hidden from its author: it stays on their Scheduled tab as a draft.
 *
 * Cancelling reverts a post to 'draft', and no other screen lists a member's drafts, so the member
 * saw it nowhere. The tab and its badge count queued posts and drafts taken out of the queue; a card
 * a media source withdrew (also 'draft') and other members' drafts stay out.
 *
 * @package BuddyNext\Tests\Feed
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Feed;

use BuddyNext\Core\Installer;
use BuddyNext\Feed\PostService;

/**
 * Queue = scheduled + drafts returned from it.
 *
 * @covers \BuddyNext\Feed\PostService::user_scheduled_posts
 * @covers \BuddyNext\Feed\PostService::user_scheduled_count
 */
class QueuedDraftsTest extends \WP_UnitTestCase {

	/**
	 * Tables.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();
		Installer::run();
	}

	/**
	 * A post for a member, in a given state.
	 *
	 * @param int    $user_id Author.
	 * @param string $status  Status.
	 * @param string $meta    link_meta JSON or ''.
	 * @return int
	 */
	private function post( int $user_id, string $status, string $meta = '' ): int {
		global $wpdb;
		$id = ( new PostService() )->create( $user_id, array( 'content' => 'Text ' . $status, 'privacy' => 'public' ) );
		$this->assertIsInt( $id );
		$row = array( 'status' => $status );
		if ( 'scheduled' === $status ) {
			$row['scheduled_at'] = '2030-01-01 00:00:00';
		}
		if ( '' !== $meta ) {
			$row['link_meta'] = $meta;
		}
		$wpdb->update( $wpdb->prefix . 'bn_posts', $row, array( 'id' => $id ) );
		return $id;
	}

	/**
	 * Cancelled (draft) posts show with the scheduled ones, only for their author.
	 *
	 * @return void
	 */
	public function test_a_cancelled_post_stays_visible_to_its_author(): void {
		$author  = self::factory()->user->create();
		$other   = self::factory()->user->create();
		$service = new PostService();

		$queued    = $this->post( $author, 'scheduled' );
		$cancelled = $this->post( $author, 'scheduled' );
		$this->assertTrue( $service->clear_schedule( $cancelled ) );
		$this->post( $author, 'draft', '{"media_withdrawn":1}' );
		$this->post( $other, 'draft' );
		$this->post( $author, 'published' );

		$ids = array_map( 'intval', array_column( $service->user_scheduled_posts( $author, 20 )['items'], 'id' ) );
		sort( $ids );
		$this->assertSame( array( $queued, $cancelled ), $ids );
		$this->assertSame( 2, $service->user_scheduled_count( $author ) );
		$this->assertSame( 1, $service->user_scheduled_count( $other ), "the other member's own draft is theirs to see" );
	}

	/**
	 * An integration card a partner unpublished is a 'draft' too, but not the author's to
	 * manage: it stays off their Scheduled tab and out of its count.
	 *
	 * @return void
	 */
	public function test_an_unpublished_integration_card_is_not_in_the_queue(): void {
		global $wpdb;
		$author  = self::factory()->user->create();
		$service = new PostService();

		$queued = $this->post( $author, 'scheduled' );
		$card   = $this->post( $author, 'draft' );
		$wpdb->update( $wpdb->prefix . 'bn_posts', array( 'type' => 'discussion' ), array( 'id' => $card ) );

		$ids = array_map( 'intval', array_column( $service->user_scheduled_posts( $author, 20 )['items'], 'id' ) );
		$this->assertSame( array( $queued ), $ids );
		$this->assertSame( 1, $service->user_scheduled_count( $author ) );
	}
}
