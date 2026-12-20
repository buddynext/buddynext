<?php
/**
 * Tests for GET /feed/home?since=<post id>.
 *
 * @package BuddyNext\Tests\Feed
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Feed;

use BuddyNext\Core\Installer;
use BuddyNext\Feed\FeedService;
use BuddyNext\REST\Router;
use WP_REST_Request;
use WP_REST_Server;

/**
 * The app refreshes the top of the feed with the newest id it holds instead of re-reading page one
 * (BNA-PL-16): only newer posts come back, enriched like any feed page, the viewer's own included.
 *
 * @covers \BuddyNext\Feed\FeedController::home_feed
 * @covers \BuddyNext\Feed\FeedService::home_feed_since
 */
class HomeFeedSinceTest extends \WP_UnitTestCase {

	private int $viewer;
	private int $author;

	public function set_up(): void {
		parent::set_up();
		Installer::run();
		global $wp_rest_server;
		$wp_rest_server = new WP_REST_Server(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		( new Router() )->register();
		do_action( 'rest_api_init' );

		$this->viewer = self::factory()->user->create();
		$this->author = self::factory()->user->create();
		buddynext_service( 'follows' )->follow( $this->viewer, $this->author );
	}

	public function tear_down(): void {
		global $wp_rest_server;
		$wp_rest_server = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		parent::tear_down();
	}

	private function post_as( int $user_id, string $content ): int {
		wp_set_current_user( $user_id );
		$request = new WP_REST_Request( 'POST', '/buddynext/v1/posts' );
		$request->set_body_params( array( 'type' => 'text', 'content' => $content, 'privacy' => 'public' ) );

		return (int) rest_get_server()->dispatch( $request )->get_data()['id'];
	}

	/**
	 * @return array<string,mixed>
	 */
	private function since( int $since, string $filter = 'following' ): array {
		wp_set_current_user( $this->viewer );
		$request = new WP_REST_Request( 'GET', '/buddynext/v1/feed/home' );
		$request->set_query_params( array( 'since' => $since, 'filter' => $filter ) );
		$response = rest_get_server()->dispatch( $request );
		$this->assertSame( 200, $response->get_status() );

		return $response->get_data();
	}

	public function test_only_newer_posts_come_back_enriched(): void {
		$old   = $this->post_as( $this->author, 'Already on screen' );
		$new   = $this->post_as( $this->author, 'Arrived later' );
		$mine  = $this->post_as( $this->viewer, 'Posted from my other phone' );
		$data  = $this->since( $old );
		$ids   = array_map( static fn( array $item ): int => (int) $item['id'], $data['items'] );

		$this->assertSame( array( $mine, $new ), $ids, 'Newer posts only, newest first, the viewer\'s own included.' );
		$this->assertArrayHasKey( 'viewer_state', $data['items'][0], 'Enriched like every feed page.' );
		$this->assertNull( $data['next_cursor'] );
		$this->assertFalse( $data['has_more'] );
	}

	public function test_nothing_new_is_an_empty_page(): void {
		$top  = $this->post_as( $this->author, 'Newest' );
		$data = $this->since( $top );

		$this->assertSame( array(), $data['items'] );
		$this->assertFalse( $data['has_more'] );
	}

	public function test_a_full_batch_says_reload_from_the_top(): void {
		$start = $this->post_as( $this->author, 'Start' );
		// Rows straight in: the posting rate limit would stop a burst through the route.
		global $wpdb;
		for ( $i = 0; $i < FeedService::NEW_ITEMS_LIMIT; $i++ ) {
			$wpdb->insert( $wpdb->prefix . 'bn_posts', array( 'user_id' => $this->author, 'type' => 'text', 'content' => "Burst {$i}", 'privacy' => 'public', 'status' => 'published', 'created_at' => gmdate( 'Y-m-d H:i:s' ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		wp_cache_flush();

		$data = $this->since( $start );

		$this->assertCount( FeedService::NEW_ITEMS_LIMIT, $data['items'] );
		$this->assertTrue( $data['has_more'] );
	}
}
