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
}
