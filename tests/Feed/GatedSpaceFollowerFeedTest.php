<?php // phpcs:disable Squiz.Commenting.FunctionComment.Missing -- concise, self-describing test methods.
/**
 * A post in a plan-gated Space reaches a follower only when they read the Space as a member.
 *
 * @package BuddyNext\Tests\Feed
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Feed;

use BuddyNext\Core\Installer;
use BuddyNext\Feed\FeedService;
use BuddyNext\Feed\PostService;
use BuddyNext\Hashtags\HashtagService;
use BuddyNext\SocialGraph\FollowService;
use BuddyNext\Spaces\SpaceVisibility;

/**
 * The follow (and connection) arms of the home feed matched an author's posts with no Space
 * clause, so a follower who neither joined nor paid read a plan-gated Space's posts in For you
 * and Following. They now carry the same Space rule as the profile feed: no Space, an open
 * ungated Space, or a Space the viewer reads as a member (SpaceVisibility::member_spaces_sql()).
 *
 * @covers \BuddyNext\Feed\FeedService::home_feed
 */
class GatedSpaceFollowerFeedTest extends \WP_UnitTestCase {

	private FeedService $feed;
	private int $author;
	private int $follower;
	private int $payer;
	private int $space;
	private int $post;

	public function set_up(): void {
		parent::set_up();
		Installer::run();
		global $wpdb;
		$this->feed     = buddynext_service( 'feed' );
		$this->author   = self::factory()->user->create();
		$this->follower = self::factory()->user->create();
		$this->payer    = self::factory()->user->create();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery
		$wpdb->insert(
			$wpdb->prefix . 'bn_spaces',
			array(
				'name'             => 'Paid',
				'slug'             => 'paid-' . wp_rand(),
				'type'             => 'open',
				'owner_id'         => $this->author,
				'required_ability' => 'tier:pro',
			)
		);
		$this->space = (int) $wpdb->insert_id;
		foreach ( array( $this->author, $this->payer ) as $uid ) {
			$wpdb->insert( $wpdb->prefix . 'bn_space_members', array( 'space_id' => $this->space, 'user_id' => $uid, 'role' => 'member', 'status' => 'active' ) );
		}
		$wpdb->insert(
			$wpdb->prefix . 'bn_posts',
			array(
				'user_id'    => $this->author,
				'space_id'   => $this->space,
				'type'       => 'text',
				'content'    => 'Paid space post #paidcheck',
				'status'     => 'published',
				'privacy'    => 'public',
				'created_at' => current_time( 'mysql', true ),
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery
		$this->post = (int) $wpdb->insert_id;
		( new HashtagService() )->sync( 'post', $this->post, array( 'paidcheck' ) );
		$follows = new FollowService();
		$follows->follow( $this->follower, $this->author );
		$follows->follow( $this->payer, $this->author );
		wp_cache_flush();
	}

	/** @return int[] */
	private function home( int $viewer, string $filter ): array {
		( new \ReflectionProperty( SpaceVisibility::class, 'hidden_memo' ) )->setValue( null, array() );
		$this->feed->flush_home_cache( $viewer );
		return array_map( 'intval', wp_list_pluck( (array) ( $this->feed->home_feed( $viewer, null, 50, $filter )['items'] ?? array() ), 'id' ) );
	}

	public function test_a_follower_without_the_plan_does_not_get_the_post_in_any_feed(): void {
		$this->assertNotContains( $this->post, $this->home( $this->follower, 'for-you' ), 'For you' );
		$this->assertNotContains( $this->post, $this->home( $this->follower, 'following' ), 'Following' );

		wp_set_current_user( $this->follower );
		foreach ( array( 'for-you', 'following' ) as $filter ) {
			$request = new \WP_REST_Request( 'GET', '/buddynext/v1/feed/home' );
			$request->set_param( 'filter', $filter );
			$rest = array_map( 'intval', wp_list_pluck( (array) ( rest_do_request( $request )->get_data()['items'] ?? array() ), 'id' ) );
			$this->assertNotContains( $this->post, $rest, "REST /feed/home {$filter}" );
		}

		$profile = array_map( 'intval', wp_list_pluck( (array) ( $this->feed->profile_feed( $this->author, $this->follower, null, 50 )['items'] ?? array() ), 'id' ) );
		$this->assertNotContains( $this->post, $profile, 'Profile activity tab' );
		$tag = array_map( 'intval', wp_list_pluck( (array) ( ( new HashtagService() )->get_feed( 'paidcheck', array( 'viewer_id' => $this->follower ) )['items'] ?? array() ), 'id' ) );
		$this->assertNotContains( $this->post, $tag, 'Hashtag feed' );

		$this->assertSame( 0, (int) ( $this->feed->home_feed_new_count( $this->follower, 0, 'following' )['count'] ?? 0 ), 'New posts pill' );
	}

	public function test_a_joined_member_holding_the_plan_gets_the_post(): void {
		$this->assertContains( $this->post, $this->home( $this->payer, 'for-you' ) );
		$this->assertContains( $this->post, $this->home( $this->payer, 'following' ) );
	}

	public function test_a_member_whose_plan_lapsed_does_not_get_the_post(): void {
		$space = $this->space;
		$payer = $this->payer;
		$hide  = static fn( $ids, $user ) => $user === $payer ? array_merge( (array) $ids, array( $space ) ) : $ids;
		add_filter( 'buddynext_feed_hidden_space_ids', $hide, 10, 2 );
		$this->assertNotContains( $this->post, $this->home( $this->payer, 'for-you' ) );
		$this->assertNotContains( $this->post, $this->home( $this->payer, 'following' ) );
		remove_filter( 'buddynext_feed_hidden_space_ids', $hide, 10 );
	}

	public function test_a_follower_gets_no_notification_carrying_the_post(): void {
		global $wpdb;
		do_action( 'buddynext_post_created', $this->post, $this->author, 'text' );
		$rows = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}bn_notifications WHERE recipient_id = %d AND object_id = %d", $this->follower, $this->post ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertSame( 0, $rows, 'No bell row, so no digest line either (digests are built from bell rows).' );
	}

	public function test_the_gated_event_teaser_rule_is_unchanged(): void {
		global $wpdb;
		$wpdb->insert( $wpdb->prefix . 'bn_posts', array( 'user_id' => $this->author, 'space_id' => $this->space, 'type' => 'event', 'content' => 'event card', 'privacy' => 'public', 'status' => 'published', 'created_at' => current_time( 'mysql', true ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$event = (int) $wpdb->insert_id;

		$this->assertNotContains( $event, $this->home( $this->follower, 'for-you' ), 'No teaser partner: the card stays out.' );
		add_filter( 'buddynext_explore_keeps_gated_event_cards', '__return_true' );
		$this->assertContains( $event, $this->home( $this->follower, 'for-you' ), 'A teaser partner keeps the card in For you.' );
		remove_filter( 'buddynext_explore_keeps_gated_event_cards', '__return_true' );
	}
}
