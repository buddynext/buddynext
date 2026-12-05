<?php // phpcs:disable Squiz.Commenting.FunctionComment.Missing, Squiz.Commenting.VariableComment.Missing, Generic.Commenting.DocComment.MissingShort -- concise, self-describing test methods and fixtures.
/**
 * Tests for ShareService.
 *
 * @package BuddyNext\Tests\Feed
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Feed;

use BuddyNext\Core\Installer;
use BuddyNext\Feed\PostService;
use BuddyNext\Feed\ShareService;

/**
 * @covers \BuddyNext\Feed\ShareService
 */
class ShareServiceTest extends \WP_UnitTestCase {

	/**
	 * The post ids this user has shared.
	 *
	 * These three tests were the ONLY callers of ShareService::user_shares() — an unbounded
	 * "every id you ever shared" method with zero production callers. Deleting it without
	 * repointing them would have red-ed the suite, which is exactly the trap that keeps dead
	 * code alive: it looks load-bearing because something calls it, and the only thing calling
	 * it is the test written to prove it works.
	 *
	 * @param int $user_id Sharer.
	 * @return int[]
	 */
	private function shared_post_ids( int $user_id ): array {
		$page = $this->service->user_shares_paginated( $user_id, 100, 1 );

		return array_map(
			static fn( array $row ): int => (int) $row['post_id'],
			(array) $page['items']
		);
	}

	private ShareService $service;
	private PostService $posts;
	private int $alice;
	private int $bob;
	private int $post_id;

	public function set_up(): void {
		parent::set_up();
		Installer::run();
		$this->posts   = new PostService();
		$this->service = new ShareService();
		$this->alice   = self::factory()->user->create();
		$this->bob     = self::factory()->user->create();
		$this->post_id = $this->posts->create(
			$this->alice,
			array(
				'type'    => 'text',
				'content' => 'Original post',
			)
		);
	}

	public function test_the_note_is_cleaned_by_the_service_not_the_controller(): void {
		$this->assertIsInt( $this->service->share( $this->bob, $this->post_id, "  nice \x07<3 ->  " ) );
		global $wpdb;
		$this->assertSame( 'nice <3 ->', (string) $wpdb->get_var( $wpdb->prepare( "SELECT content FROM {$wpdb->prefix}bn_shares WHERE user_id = %d", $this->bob ) ) );
	}

	public function test_share_creates_row(): void {
		$share_id = $this->service->share( $this->bob, $this->post_id, '' );

		$this->assertIsInt( $share_id );
		$this->assertGreaterThan( 0, $share_id );
	}

	public function test_share_with_note(): void {
		$share_id = $this->service->share( $this->bob, $this->post_id, 'Great post!' );
		$shares   = $this->shared_post_ids( $this->bob );

		$this->assertContains( $this->post_id, $shares );
	}

	public function test_share_increments_post_share_count(): void {
		$this->service->share( $this->bob, $this->post_id, '' );

		$post = $this->posts->get( $this->post_id );
		$this->assertSame( 1, $post['share_count'] );
	}

	public function test_unshare_removes_row(): void {
		$this->service->share( $this->bob, $this->post_id, '' );
		$this->service->unshare( $this->bob, $this->post_id );

		$shares = $this->shared_post_ids( $this->bob );
		$this->assertNotContains( $this->post_id, $shares );
	}

	public function test_unshare_decrements_share_count(): void {
		$this->service->share( $this->bob, $this->post_id, '' );
		$this->service->unshare( $this->bob, $this->post_id );

		$post = $this->posts->get( $this->post_id );
		$this->assertSame( 0, $post['share_count'] );
	}

	public function test_user_shares_returns_list(): void {
		$post2 = $this->posts->create(
			$this->alice,
			array(
				'type'    => 'text',
				'content' => 'Post 2',
			)
		);
		$this->service->share( $this->bob, $this->post_id, '' );
		$this->service->share( $this->bob, $post2, '' );

		$shares = $this->shared_post_ids( $this->bob );

		$this->assertContains( $this->post_id, $shares );
		$this->assertContains( $post2, $shares );
	}

	public function test_duplicate_share_returns_error(): void {
		$this->service->share( $this->bob, $this->post_id, '' );
		$result = $this->service->share( $this->bob, $this->post_id, 'Again' );

		$this->assertWPError( $result );
		$this->assertSame( 'already_shared', $result->get_error_code() );
		$this->assertSame(
			409,
			$result->get_error_data()['status'] ?? 0,
			'A duplicate share is a conflict, not a bad request. The status must come from the service: share() is reached from wp-cli and internal callers too, and an error with no status becomes a 500 for them. The feed store already branches on 409.'
		);
	}

	public function test_share_count_does_not_go_negative(): void {
		$this->service->unshare( $this->bob, $this->post_id );

		$post = $this->posts->get( $this->post_id );
		$this->assertSame( 0, $post['share_count'] );
	}

	public function test_recount_counters_reconciles_drifted_share_count(): void {
		global $wpdb;

		$this->service->share( $this->bob, $this->post_id, '' ); // share_count -> 1.

		// Corrupt the denormalized counter to simulate drift.
		$wpdb->update(
			$wpdb->prefix . 'bn_posts',
			array( 'share_count' => 42 ),
			array( 'id' => $this->post_id )
		);

		$this->posts->recount_counters( array( $this->post_id ) );

		$post = $this->posts->get( $this->post_id );
		$this->assertSame( 1, $post['share_count'], 'share_count reconciled from bn_shares (S2(c)).' );
	}

	/**
	 * The member's repost card of a post.
	 *
	 * @param int $user_id Sharer.
	 * @return int Repost id, 0 when none.
	 */
	private function repost_id( int $user_id ): int {
		global $wpdb;
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT id FROM {$wpdb->prefix}bn_posts WHERE user_id = %d AND type = 'share' AND shared_post_id = %d",
				$user_id,
				$this->post_id
			)
		);
	}

	public function test_deleting_the_repost_unshares(): void {
		$this->service->share( $this->bob, $this->post_id, 'Look at this' );
		$repost = $this->repost_id( $this->bob );
		$this->assertGreaterThan( 0, $repost );

		$this->assertTrue( $this->posts->delete( $repost, $this->bob ) );

		$this->assertSame( 0, $this->posts->get( $this->post_id )['share_count'], 'count drops with the repost' );
		$this->assertNotContains( $this->post_id, $this->shared_post_ids( $this->bob ), 'share record removed' );
		$this->assertIsInt( $this->service->share( $this->bob, $this->post_id, '' ), 'the member can share it again' );
	}

	public function test_moderator_deleting_a_repost_unshares_for_its_author(): void {
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->service->share( $this->bob, $this->post_id, '' );

		$this->assertTrue( $this->posts->delete( $this->repost_id( $this->bob ), $admin ) );

		$this->assertNotContains( $this->post_id, $this->shared_post_ids( $this->bob ) );
		$this->assertSame( 0, $this->posts->get( $this->post_id )['share_count'] );
	}

	public function test_unshare_removes_the_repost_card(): void {
		$this->service->share( $this->bob, $this->post_id, 'Look at this' );
		$this->service->unshare( $this->bob, $this->post_id );

		$this->assertSame( 0, $this->repost_id( $this->bob ), 'no repost card left in the feed' );
		$this->assertSame( 0, $this->posts->get( $this->post_id )['share_count'] );
	}
}
