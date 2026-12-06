<?php
/**
 * The 1.3.1 upgrade step that brings back replies orphaned by older member deletes.
 *
 * @package BuddyNext\Tests\Comments
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Comments;

use BuddyNext\Comments\CommentService;
use BuddyNext\Feed\PostService;
use BuddyNext\SocialGraph\UserCleanupListener;

/**
 * @covers \BuddyNext\Comments\CommentService::promote_orphaned_replies
 * @covers \BuddyNext\SocialGraph\UserCleanupListener::on_repair_leftovers
 */
class OrphanedReplyPromotionTest extends \WP_UnitTestCase {

	public function test_orphaned_replies_move_to_the_top_level(): void {
		global $wpdb;
		$author  = (int) self::factory()->user->create();
		$replier = (int) self::factory()->user->create();
		$post_id = ( new PostService() )->create(
			$author,
			array(
				'content' => 'Thread',
				'type'    => 'text',
			)
		);
		$this->assertIsInt( $post_id );
		$cs     = new CommentService();
		$gone   = (int) $cs->create( $author, 'post', $post_id, 'Parent removed by an older build' );
		$orphan = (int) $cs->create( $replier, 'post', $post_id, 'Orphaned reply', $gone );
		$nested = (int) $cs->create( $author, 'post', $post_id, 'Reply to the orphan', $orphan );
		$kept   = (int) $cs->create( $author, 'post', $post_id, 'Healthy parent' );
		$child  = (int) $cs->create( $replier, 'post', $post_id, 'Healthy reply', $kept );

		// What builds before 1.3.1 did on member delete: a hard DELETE of the parent.
		$wpdb->delete( $wpdb->prefix . 'bn_comments', array( 'id' => $gone ) );
		$cs->list( 'post', $post_id ); // Prime the thread cache.

		$this->assertNotContains( $orphan, wp_list_pluck( $cs->list( 'post', $post_id )['items'], 'id' ), 'Before the step the reply is invisible.' );

		( new UserCleanupListener() )->on_repair_leftovers( 'replies', 0 );

		$parent_of = static fn( int $id ): ?string => $wpdb->get_var( $wpdb->prepare( "SELECT parent_id FROM {$wpdb->prefix}bn_comments WHERE id = %d", $id ) );
		$this->assertNull( $parent_of( $orphan ) );
		$this->assertSame( (string) $orphan, $parent_of( $nested ), 'A reply to the orphan stays under it.' );
		$this->assertSame( (string) $kept, $parent_of( $child ), 'Healthy replies are untouched.' );

		$items = $cs->list( 'post', $post_id )['items'];
		$this->assertContains( $orphan, array_map( 'intval', wp_list_pluck( $items, 'id' ) ), 'The thread cache was dropped and the reply shows.' );
	}

	public function test_step_walks_in_batches_and_ends(): void {
		$this->assertSame( 0, ( new CommentService() )->promote_orphaned_replies( PHP_INT_MAX - 1 ) );
	}
}
