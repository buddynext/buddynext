<?php // phpcs:disable WordPress.Files.FileName.NotHyphenatedLowercase,WordPress.Files.FileName.InvalidClassFileName -- PSR-4 naming used throughout this plugin.
/**
 * The Recent Activity widget lists only what the public feed lists.
 *
 * It used to read the newest published rows straight from bn_posts, so a
 * signed-out visitor saw only-me posts, followers-only posts and posts from
 * secret Spaces in the sidebar. It now reads explore_feed(), the same source
 * as the Community activity block.
 *
 * @package BuddyNext\Tests\Widgets
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Widgets;

use BuddyNext\Core\Installer;
use BuddyNext\Feed\PostService;
use BuddyNext\SocialGraph\FollowService;
use BuddyNext\Spaces\SpaceService;
use BuddyNext\Widgets\RecentActivityWidget;
use WP_UnitTestCase;

/**
 * Recent Activity audience.
 */
class RecentActivityAudienceTest extends WP_UnitTestCase {

	/**
	 * Post bodies keyed by audience.
	 *
	 * @var array<string, string>
	 */
	private array $bodies = array(
		'public'    => 'Widgetprobe public body',
		'private'   => 'Widgetprobe onlyme body',
		'followers' => 'Widgetprobe followers body',
		'secret'    => 'Widgetprobe secretspace body',
	);

	/**
	 * Viewers keyed by role.
	 *
	 * @var array<string, int>
	 */
	private array $viewers = array();

	/**
	 * Seed one post per audience by one author.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();
		Installer::run();

		$author   = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$follower = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$stranger = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		( new FollowService() )->follow( $follower, $author );

		$this->viewers = array(
			'guest'    => 0,
			'stranger' => $stranger,
			'follower' => $follower,
			'author'   => $author,
		);

		$posts = new PostService();
		$space = ( new SpaceService() )->create(
			$author,
			array(
				'name' => 'Widget Secret Space',
				'slug' => 'widget-secret-space',
				'type' => 'secret',
			)
		);
		$this->assertIsInt( $space );

		foreach ( $this->bodies as $audience => $body ) {
			$data = array(
				'content' => $body,
				'privacy' => 'secret' === $audience ? 'public' : $audience,
				'type'    => 'text',
			);
			if ( 'secret' === $audience ) {
				$data['space_id'] = $space;
			}
			$this->assertIsInt( $posts->create( $author, $data ), 'Could not seed the ' . $audience . ' post.' );
		}

		wp_cache_flush();
	}

	/**
	 * Render the widget for one viewer.
	 *
	 * @param int $viewer Viewer (0 = signed out).
	 * @return string
	 */
	private function render_for( int $viewer ): string {
		wp_set_current_user( $viewer );
		ob_start();
		( new RecentActivityWidget() )->widget(
			array(
				'before_widget' => '',
				'after_widget'  => '',
				'before_title'  => '',
				'after_title'   => '',
			),
			array( 'limit' => 10 )
		);
		return (string) ob_get_clean();
	}

	/**
	 * A signed-out visitor sees the public post and nothing else.
	 *
	 * @return void
	 */
	public function test_guest_sees_only_public_posts(): void {
		$out = $this->render_for( 0 );

		$this->assertStringContainsString( $this->bodies['public'], $out );
		$this->assertStringNotContainsString( $this->bodies['private'], $out, 'Only-me post leaked to a guest.' );
		$this->assertStringNotContainsString( $this->bodies['followers'], $out, 'Followers-only post leaked to a guest.' );
		$this->assertStringNotContainsString( $this->bodies['secret'], $out, 'Secret Space post leaked to a guest.' );
	}

	/**
	 * Every viewer sees exactly the posts the public feed gives them, and the
	 * list is not shared between viewers through the cache.
	 *
	 * @return void
	 */
	public function test_each_viewer_matches_the_feed(): void {
		foreach ( $this->viewers as $role => $viewer ) {
			$out = $this->render_for( $viewer );

			$feed = array_map(
				static fn( array $item ): string => (string) $item['content'],
				buddynext_service( 'feed' )->explore_feed( null, 10 )['items']
			);

			foreach ( $this->bodies as $audience => $body ) {
				$this->assertSame(
					in_array( $body, $feed, true ),
					str_contains( $out, $body ),
					sprintf( 'The %s post: widget and feed disagree for the %s.', $audience, $role )
				);
			}
		}
	}

	/**
	 * Listing posts in the widget or the Community activity block records no
	 * post view; the explore feed itself still does.
	 *
	 * @return void
	 */
	public function test_compact_lists_record_no_views(): void {
		wp_set_current_user( $this->viewers['stranger'] );

		$before = did_action( 'buddynext_post_impression' );
		$this->render_for( $this->viewers['stranger'] );
		( new \BuddyNext\Blocks\BlockRegistrar() )->render_community_activity( array( 'count' => 10 ) );
		$this->assertSame( $before, did_action( 'buddynext_post_impression' ), 'A compact list recorded post views.' );

		buddynext_service( 'feed' )->explore_feed( null, 10 );
		$this->assertGreaterThan( $before, did_action( 'buddynext_post_impression' ), 'The explore feed stopped recording views.' );
	}

	/**
	 * An article card stores no text: its row names the action and the title
	 * instead of a blank "name:".
	 *
	 * @return void
	 */
	public function test_article_card_reads_its_title(): void {
		global $wpdb;
		$wpdb->insert(
			$wpdb->prefix . 'bn_posts',
			array(
				'user_id'    => $this->viewers['author'],
				'type'       => 'article',
				'content'    => '',
				'privacy'    => 'public',
				'status'     => 'published',
				'link_url'   => 'https://example.org/widget-article',
				'link_meta'  => wp_json_encode( array( 'title' => 'Widgetprobe article title' ) ),
				'created_at' => gmdate( 'Y-m-d H:i:s', time() + 60 ),
			)
		);
		wp_cache_flush();

		$out = $this->render_for( 0 );

		$this->assertStringContainsString( 'published an article: Widgetprobe article title', $out );
		$this->assertDoesNotMatchRegularExpression( '#</strong>:\s*</li>#', $out, 'A row printed only "name:".' );
	}
}
