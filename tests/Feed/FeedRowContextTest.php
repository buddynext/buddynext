<?php
/**
 * A feed row tells a client where it was posted and what the member did.
 *
 * @package BuddyNext\Tests\Feed
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Feed;

use BuddyNext\Core\Installer;
use BuddyNext\Feed\BlogPostListener;
use BuddyNext\Feed\PostService;
use BuddyNext\REST\Router;
use BuddyNext\Spaces\SpaceService;
use WP_REST_Request;
use WP_REST_Server;

/**
 * @covers \BuddyNext\Feed\PostService::hydrate
 * @covers \BuddyNext\Feed\FeedController
 */
class FeedRowContextTest extends \WP_UnitTestCase {

	/**
	 * REST server for the request under test.
	 *
	 * @var WP_REST_Server
	 */
	private WP_REST_Server $server;

	/**
	 * The post author.
	 *
	 * @var int
	 */
	private int $author;

	/**
	 * Boot REST and an author.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();
		Installer::run();

		global $wp_rest_server;
		$wp_rest_server = new WP_REST_Server();
		$this->server   = $wp_rest_server;
		( new Router() )->register();
		do_action( 'rest_api_init' );

		$this->author = self::factory()->user->create();
		wp_set_current_user( $this->author );
	}

	/**
	 * Reset the server.
	 *
	 * @return void
	 */
	public function tear_down(): void {
		global $wp_rest_server;
		$wp_rest_server = null;
		parent::tear_down();
	}

	/**
	 * The author's profile feed, keyed by post id.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private function items(): array {
		$response = $this->server->dispatch( new WP_REST_Request( 'GET', '/buddynext/v1/users/' . $this->author . '/feed' ) );
		$this->assertSame( 200, $response->get_status() );
		return array_column( (array) ( $response->get_data()['items'] ?? array() ), null, 'id' );
	}

	/**
	 * A space post names its space; a profile post names none.
	 *
	 * @return void
	 */
	public function test_a_space_post_names_its_space(): void {
		$space_id = (int) ( new SpaceService() )->create(
			$this->author,
			array(
				'name' => 'Night Owls',
				'slug' => 'night-owls',
				'type' => 'open',
			)
		);
		$posts    = new PostService();
		$in_space = (int) $posts->create(
			$this->author,
			array(
				'content'  => 'Up late again',
				'type'     => 'text',
				'space_id' => $space_id,
			)
		);
		$profile  = (int) $posts->create(
			$this->author,
			array(
				'content' => 'On my own wall',
				'type'    => 'text',
			)
		);

		$items = $this->items();
		$this->assertSame( 'Night Owls', $items[ $in_space ]['space_name'] );
		$this->assertSame( 'night-owls', $items[ $in_space ]['space_slug'] );
		$this->assertSame( '', $items[ $profile ]['space_name'] );
		$this->assertSame( '', $items[ $profile ]['space_slug'] );
	}

	/**
	 * An article card carries the verb the web card header shows; an ordinary post carries none.
	 *
	 * @return void
	 */
	public function test_an_article_card_says_what_the_member_did(): void {
		global $wpdb;
		$posts = new PostService();
		$plain = (int) $posts->create(
			$this->author,
			array(
				'content' => 'Just words',
				'type'    => 'text',
			)
		);
		// An article card as BlogPostListener stores it: no content, the article in link_meta.
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			$wpdb->prefix . 'bn_posts',
			array(
				'user_id'    => $this->author,
				'type'       => BlogPostListener::TYPE,
				'content'    => '',
				'link_url'   => 'https://example.org/trail-notes',
				'link_meta'  => wp_json_encode(
					array(
						'url'         => 'https://example.org/trail-notes',
						'title'       => 'Trail notes',
						'description' => 'Three days on the ridge.',
					)
				),
				'privacy'    => 'public',
				'status'     => 'published',
				'created_at' => current_time( 'mysql', true ),
			)
		);
		$article = (int) $wpdb->insert_id;

		$items = $this->items();
		$this->assertSame( 'published an article', $items[ $article ]['action_line'] );
		$this->assertSame( '', $items[ $plain ]['action_line'] );
	}

	/**
	 * A guest locked out of a members-only article gets no verb read from the withheld title.
	 *
	 * @return void
	 */
	public function test_a_locked_card_carries_no_action_line(): void {
		global $wpdb;
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			$wpdb->prefix . 'bn_posts',
			array(
				'user_id'      => $this->author,
				'type'         => BlogPostListener::TYPE,
				'content'      => '',
				'link_url'     => 'https://example.org/members-notes',
				'link_meta'    => wp_json_encode(
					array(
						'url'   => 'https://example.org/members-notes',
						'title' => 'Members notes',
					)
				),
				'privacy'      => 'public',
				'members_only' => 1,
				'status'       => 'published',
				'created_at'   => current_time( 'mysql', true ),
			)
		);
		$article = (int) $wpdb->insert_id;

		$this->assertSame( 'published an article', $this->items()[ $article ]['action_line'], 'The author sees it.' );

		wp_set_current_user( 0 );
		$response = $this->server->dispatch( new WP_REST_Request( 'GET', '/buddynext/v1/posts/' . $article ) );
		$this->assertSame( 200, $response->get_status() );
		$data = (array) $response->get_data();
		$post = (array) ( $data['post'] ?? $data );
		$this->assertTrue( (bool) $post['is_locked'], 'A guest is locked out: the fixture.' );
		$this->assertSame( '', $post['action_line'] );
	}
}
