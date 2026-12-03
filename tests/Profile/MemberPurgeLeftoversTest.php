<?php
/**
 * What a deleted member leaves behind in other members' threads and polls.
 *
 * Card 10570367781: deleting a member hard-deleted their comments, so other
 * members' replies kept a parent_id naming no row and vanished from the thread
 * while comment_count still counted them; and their poll vote rows were swept
 * without recounting the option, so a poll kept a vote nobody cast.
 *
 * @package BuddyNext\Tests\Profile
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Profile;

use BuddyNext\Comments\CommentService;
use BuddyNext\Feed\PollService;
use BuddyNext\Feed\PostService;
use BuddyNext\Profile\MemberCleanupService;

/**
 * @covers \BuddyNext\Profile\MemberCleanupService
 * @covers \BuddyNext\Comments\CommentService::remove_member_chunk
 * @covers \BuddyNext\Feed\PollService::recount_polls
 */
class MemberPurgeLeftoversTest extends \WP_UnitTestCase {

	/**
	 * Post author, commenter (removed) and replier.
	 *
	 * @var int
	 */
	private int $author;

	/**
	 * Member being removed.
	 *
	 * @var int
	 */
	private int $leaver;

	/**
	 * Member whose reply must survive.
	 *
	 * @var int
	 */
	private int $replier;

	/**
	 * Three members.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();
		$this->author  = (int) self::factory()->user->create();
		$this->leaver  = (int) self::factory()->user->create();
		$this->replier = (int) self::factory()->user->create();
	}

	/**
	 * A text post by the author.
	 *
	 * @return int
	 */
	private function post(): int {
		$id = ( new PostService() )->create(
			$this->author,
			array(
				'content' => 'A thread',
				'type'    => 'text',
			)
		);
		$this->assertIsInt( $id );
		return $id;
	}

	/**
	 * Replies under a removed member's comment stay in the thread under a tombstone.
	 *
	 * @return void
	 */
	public function test_replies_under_a_removed_members_comment_stay_visible(): void {
		global $wpdb;
		$cs      = new CommentService();
		$post_id = $this->post();
		$parent  = (int) $cs->create( $this->leaver, 'post', $post_id, 'Their comment' );
		$reply   = (int) $cs->create( $this->replier, 'post', $post_id, 'My reply', $parent );
		$lone    = (int) $cs->create( $this->leaver, 'post', $post_id, 'No one answered' );

		( new MemberCleanupService() )->purge_user_relations( $this->leaver, 'delete' );
		wp_cache_flush();

		$row = $wpdb->get_row( $wpdb->prepare( "SELECT user_id, is_deleted, content FROM {$wpdb->prefix}bn_comments WHERE id = %d", $parent ), ARRAY_A );
		$this->assertNotNull( $row, 'A comment with replies is kept as a tombstone, not deleted.' );
		$this->assertSame( array( '0', '1', '' ), array( $row['user_id'], $row['is_deleted'], $row['content'] ) );
		$this->assertNull( $cs->get( $lone ), 'A comment with no replies is deleted.' );
		$this->assertSame( 0, (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}bn_comments WHERE user_id = %d", $this->leaver ) ), 'Nothing stays keyed to the removed member.' );

		$items = $cs->list( 'post', $post_id )['items'];
		$this->assertCount( 1, $items );
		$this->assertSame( $parent, (int) $items[0]['id'] );
		$this->assertTrue( $items[0]['is_deleted'] );
		$this->assertSame( array( $reply ), array_map( static fn( array $c ): int => (int) $c['id'], $items[0]['replies'] ) );

		$count = (int) $wpdb->get_var( $wpdb->prepare( "SELECT comment_count FROM {$wpdb->prefix}bn_posts WHERE id = %d", $post_id ) );
		$this->assertSame( 1, $count, 'comment_count counts only the surviving reply.' );
	}

	/**
	 * The purge still reaches done when every comment of the member had replies.
	 *
	 * @return void
	 */
	public function test_purge_completes_when_every_comment_is_tombstoned(): void {
		$cs      = new CommentService();
		$post_id = $this->post();
		$parent  = (int) $cs->create( $this->leaver, 'post', $post_id, 'Theirs' );
		$cs->create( $this->replier, 'post', $post_id, 'Reply', $parent );

		$slice = ( new MemberCleanupService() )->purge_slice( $this->leaver, 'delete' );

		$this->assertTrue( $slice['done'] );
		$this->assertSame( array(), array_filter( ( new MemberCleanupService() )->residue( $this->leaver ) ) );
	}

	/**
	 * A removed member's poll vote leaves the option count.
	 *
	 * @return void
	 */
	public function test_removed_members_poll_vote_is_recounted(): void {
		global $wpdb;
		$poll = ( new PostService() )->create(
			$this->author,
			array(
				'content' => 'Pick one',
				'type'    => 'poll',
				'options' => array( 'Yes', 'No' ),
			)
		);
		$this->assertIsInt( $poll );
		$option = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}bn_poll_options WHERE post_id = %d ORDER BY id LIMIT 1", $poll ) );
		$this->assertTrue( ( new PollService() )->vote( $this->leaver, $poll, $option ) );
		$this->assertTrue( ( new PollService() )->vote( $this->replier, $poll, $option ) );

		$this->assertSame( 2, (int) array_sum( wp_list_pluck( ( new PollService() )->results( $poll ), 'vote_count' ) ), 'Results cached with both votes.' );

		( new MemberCleanupService() )->purge_user_relations( $this->leaver, 'delete' );

		$this->assertSame( 1, (int) $wpdb->get_var( $wpdb->prepare( "SELECT vote_count FROM {$wpdb->prefix}bn_poll_options WHERE id = %d", $option ) ) );
		$this->assertSame( 1, (int) array_sum( wp_list_pluck( ( new PollService() )->results( $poll ), 'vote_count' ) ), 'The cached results were dropped.' );
	}
}
