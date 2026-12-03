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

	/**
	 * A comment held for review that other members replied to: the placeholder must not hide the replies.
	 *
	 * @return void
	 */
	public function test_hidden_comment_tombstone_still_shows_replies_to_members(): void {
		global $wpdb;
		$cs      = new CommentService();
		$post_id = $this->post();
		$parent  = (int) $cs->create( $this->leaver, 'post', $post_id, 'Held for review' );
		$reply   = (int) $cs->create( $this->replier, 'post', $post_id, 'Visible reply', $parent );
		$wpdb->update( "{$wpdb->prefix}bn_comments", array( 'is_hidden' => 1 ), array( 'id' => $parent ) );
		$cs->set_sync_reply_id( $parent, 987654 );

		( new MemberCleanupService() )->purge_user_relations( $this->leaver, 'delete' );
		wp_cache_flush();

		$viewer = (int) self::factory()->user->create();
		$items  = $cs->list( 'post', $post_id, array( 'viewer_id' => $viewer ) )['items'];
		$this->assertCount( 1, $items, 'The placeholder is shown to an ordinary member.' );
		$this->assertTrue( $items[0]['is_deleted'] );
		$this->assertSame( array( $reply ), array_map( static fn( array $c ): int => (int) $c['id'], $items[0]['replies'] ) );
		$this->assertSame( 1, (int) $wpdb->get_var( $wpdb->prepare( "SELECT comment_count FROM {$wpdb->prefix}bn_posts WHERE id = %d", $post_id ) ) );

		// Forum/blog restore resolves through the sync link; the placeholder must not answer it.
		$this->assertNull( $cs->find_by_sync_reply_id( 987654 ), 'The placeholder is unlinked from its forum or blog copy.' );
	}

	/**
	 * A held comment deleted by its author: members see the placeholder and its replies, and a
	 * restore (forum re-publish) is still held for review.
	 *
	 * @return void
	 */
	public function test_soft_deleted_held_comment_shows_replies_and_restore_stays_held(): void {
		global $wpdb;
		$cs      = new CommentService();
		$post_id = $this->post();
		$parent  = (int) $cs->create( $this->leaver, 'post', $post_id, 'Held' );
		$reply   = (int) $cs->create( $this->replier, 'post', $post_id, 'Reply', $parent );
		$wpdb->update( "{$wpdb->prefix}bn_comments", array( 'is_hidden' => 1 ), array( 'id' => $parent ) );
		$viewer = (int) self::factory()->user->create();

		$this->assertTrue( $cs->soft_delete( $parent, $this->leaver ) );
		wp_cache_flush();
		$items = $cs->list( 'post', $post_id, array( 'viewer_id' => $viewer ) )['items'];
		$this->assertSame( array( $parent ), array_map( static fn( array $c ): int => (int) $c['id'], $items ), 'Members see the placeholder.' );
		$this->assertSame( array( $reply ), array_map( static fn( array $c ): int => (int) $c['id'], $items[0]['replies'] ) );

		$cs->restore( $parent, 'Back again' );
		wp_cache_flush();
		$items = $cs->list( 'post', $post_id, array( 'viewer_id' => $viewer ) )['items'];
		$this->assertNotContains( $parent, array_map( static fn( array $c ): int => (int) $c['id'], $items ), 'A restored comment is still held for review.' );
	}

	/**
	 * A comment only the removed member replied to leaves no placeholder (default chunk: both rows in one).
	 *
	 * @return void
	 */
	public function test_own_reply_chain_leaves_no_placeholder(): void {
		global $wpdb;
		$cs      = new CommentService();
		$post_id = $this->post();
		$top     = (int) $cs->create( $this->leaver, 'post', $post_id, 'Mine' );
		$cs->create( $this->leaver, 'post', $post_id, 'Also mine', $top );

		$this->assertTrue( ( new MemberCleanupService() )->purge_slice( $this->leaver, 'delete' )['done'] );

		$this->assertSame( 0, (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}bn_comments WHERE object_type = 'post' AND object_id = %d", $post_id ) ) );
	}

	/**
	 * A held comment deleted by its author is the plain placeholder to guests and members:
	 * no "Under review" label over REST or in the rendered thread.
	 *
	 * @return void
	 */
	public function test_deleted_held_comment_carries_no_review_label(): void {
		global $wpdb;
		$cs      = new CommentService();
		$post_id = $this->post();
		$parent  = (int) $cs->create( $this->leaver, 'post', $post_id, 'Held' );
		$cs->create( $this->replier, 'post', $post_id, 'Reply', $parent );
		$wpdb->update( "{$wpdb->prefix}bn_comments", array( 'is_hidden' => 1 ), array( 'id' => $parent ) );
		$this->assertTrue( $cs->soft_delete( $parent, $this->leaver ) );
		$member = (int) self::factory()->user->create();

		foreach ( array( 0, $member ) as $viewer ) {
			wp_cache_flush();
			wp_set_current_user( $viewer );
			$request = new \WP_REST_Request( 'GET', '/buddynext/v1/comments' );
			$request->set_param( 'object_type', 'post' );
			$request->set_param( 'object_id', $post_id );
			$data  = rest_do_request( $request )->get_data();
			$items = $data['items'] ?? $data;
			$this->assertSame( $parent, (int) $items[0]['id'], "Viewer {$viewer} sees the placeholder." );
			$this->assertTrue( (bool) $items[0]['is_deleted'] );
			$this->assertFalse( (bool) $items[0]['is_hidden'], "Viewer {$viewer}: a placeholder is not under review over REST." );

			$html = \BuddyNext\Comments\CommentThread::render( $items, $post_id, $viewer );
			$this->assertStringContainsString( 'This comment was deleted', $html );
			$this->assertStringNotContainsString( 'Under review', $html, "Viewer {$viewer}: no review badge on the placeholder." );
		}
		wp_set_current_user( 0 );

		// The hold is kept on the row, so a restore comes back held (see the restore test above).
		$this->assertSame( '1', (string) $wpdb->get_var( $wpdb->prepare( "SELECT is_hidden FROM {$wpdb->prefix}bn_comments WHERE id = %d", $parent ) ) );
	}

	/**
	 * The 1.3.1 upgrade recounts polls a pre-1.3.1 member delete left inflated, and only those.
	 *
	 * @return void
	 */
	public function test_upgrade_recounts_only_drifted_polls(): void {
		global $wpdb;
		$make = function () use ( $wpdb ): array {
			$poll = ( new PostService() )->create(
				$this->author,
				array(
					'content' => 'Pick',
					'type'    => 'poll',
					'options' => array( 'Yes', 'No' ),
				)
			);
			$this->assertIsInt( $poll );
			$opt = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}bn_poll_options WHERE post_id = %d ORDER BY id LIMIT 1", $poll ) );
			return array( $poll, $opt );
		};
		global $wpdb;
		list( $drifted, $d_opt ) = $make();
		list( $clean, $c_opt )   = $make();
		( new PollService() )->vote( $this->replier, $clean, $c_opt );
		// What an old member delete left: the count says 1, no vote row backs it.
		$wpdb->update( "{$wpdb->prefix}bn_poll_options", array( 'vote_count' => 1 ), array( 'id' => $d_opt ) );
		$clean_updated = $wpdb->get_var( $wpdb->prepare( "SELECT vote_count FROM {$wpdb->prefix}bn_poll_options WHERE id = %d", $c_opt ) );

		$listener = new \BuddyNext\SocialGraph\UserCleanupListener();
		$listener->on_repair_leftovers( 'polls', min( $drifted, $clean ) - 1 );

		$this->assertSame( 0, (int) $wpdb->get_var( $wpdb->prepare( "SELECT vote_count FROM {$wpdb->prefix}bn_poll_options WHERE id = %d", $d_opt ) ) );
		$this->assertSame( (string) $clean_updated, (string) $wpdb->get_var( $wpdb->prepare( "SELECT vote_count FROM {$wpdb->prefix}bn_poll_options WHERE id = %d", $c_opt ) ) );
		$this->assertSame( 1, ( new PollService() )->recount_drifted_polls( 0 ) > 0 ? 1 : 0, 'Returns a cursor while polls remain.' );
		$this->assertSame( 0, ( new PollService() )->recount_drifted_polls( max( $drifted, $clean ) ), 'Returns 0 when nothing is left.' );
	}

	/**
	 * No path can sign a comment with an account that no longer exists: the blog and
	 * Discussions mirrors both create through CommentService::create().
	 *
	 * @return void
	 */
	public function test_a_deleted_account_cannot_author_a_comment(): void {
		require_once ABSPATH . 'wp-admin/includes/user.php';
		$post_id = $this->post();
		wp_delete_user( $this->leaver );

		$result = ( new CommentService() )->create( $this->leaver, 'post', $post_id, 'Mirrored back' );
		$this->assertWPError( $result );
		$this->assertSame( 'invalid_author', $result->get_error_code() );
	}
}
