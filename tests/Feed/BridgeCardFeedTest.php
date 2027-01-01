<?php
/**
 * Partner cards in the feeds: the owner's "Show in the main feed" switch and the member's "Show" menu.
 *
 * @package BuddyNext\Tests\Feed
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Feed;

use BuddyNext\Core\Installer;
use BuddyNext\Feed\ExploreService;
use BuddyNext\Feed\FeedService;
use BuddyNext\Feed\IntegrationActivity;
use WP_REST_Request;

/**
 * @covers \BuddyNext\Feed\FeedService::only
 * @covers \BuddyNext\Feed\IntegrationActivity::bridge_types
 * @covers \BuddyNext\Feed\IntegrationActivity::types_out_of_main_feed
 */
class BridgeCardFeedTest extends \WP_UnitTestCase {

	private FeedService $feed;
	private int $author;
	private int $viewer;
	private int $space;

	/**
	 * Post ids by name.
	 *
	 * @var array<string,int>
	 */
	private array $ids = array();

	public function set_up(): void {
		parent::set_up();
		Installer::run();
		add_filter(
			'buddynext_integration_card_types',
			static fn( $types ) => array(
				'event'    => array( 'label' => 'Event', 'icon' => 'calendar', 'integration' => 'eventonomy' ),
				'job'      => array( 'label' => 'Job', 'icon' => 'briefcase', 'integration' => 'careerboard' ),
				'plain'    => array( 'label' => 'Plain', 'icon' => 'link' ),
				'media'    => array( 'label' => 'Media', 'icon' => 'image' ),
				'document' => array( 'label' => 'Document', 'icon' => 'file-text' ),
			)
		);
		// A running partner draws its cards; without this they are orphans, which Explore leaves out.
		add_filter( 'buddynext_render_post_body_event', '__return_empty_string' );
		add_filter( 'buddynext_render_post_body_job', '__return_empty_string' );
		$this->feed   = buddynext_service( 'feed' );
		$this->author = self::factory()->user->create();
		$this->viewer = self::factory()->user->create();
		$this->space  = (int) buddynext_service( 'spaces' )->create( $this->author, array( 'name' => 'Feed space', 'slug' => 'feed-space', 'type' => 'open' ) );

		foreach ( array( 'text', 'event', 'job', 'media' ) as $type ) {
			$this->ids[ $type ] = $this->insert( $type );
		}
		$this->ids['space_event'] = $this->insert( 'event', $this->space );
		wp_set_current_user( $this->viewer );
	}

	private function insert( string $type, int $space = 0 ): int {
		global $wpdb;
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prefix . 'bn_posts',
			array(
				'user_id'    => $this->author,
				'type'       => $type,
				'content'    => 'x ' . $type,
				// A partner card always links to its item, and Explore lists only cards that do.
				'link_url'   => 'text' === $type ? null : 'https://example.test/' . $type,
				'space_id'   => $space ? $space : null,
				'privacy'    => 'public',
				'status'     => 'published',
				'created_at' => gmdate( 'Y-m-d H:i:s', time() - 60 ),
			)
		);
		return (int) $wpdb->insert_id;
	}

	private function switch_off( string $key ): void {
		update_option( "buddynext_integration_{$key}_main_feed", '0' );
		wp_cache_flush();
	}

	/**
	 * Names of the seeded posts a feed answer holds, in seeding order.
	 */
	private function names( array $page ): array {
		return array_keys( array_intersect( $this->ids, array_map( 'intval', array_column( $page['items'], 'id' ) ) ) );
	}

	public function test_only_partner_types_are_listed_never_what_members_make(): void {
		$types = IntegrationActivity::bridge_types();

		$this->assertSame( array( 'event', 'job', 'plain' ), array_values( array_intersect( array( 'event', 'job', 'plain', 'media', 'document', 'text' ), array_keys( $types ) ) ) );
		$this->assertSame( 'eventonomy', $types['event']['integration'] );
		$this->assertSame( '', $types['plain']['integration'], 'An add-on that names only a label and icon still works.' );
	}

	public function test_by_default_every_card_is_in_every_feed(): void {
		$this->assertSame( array(), IntegrationActivity::types_out_of_main_feed() );
		$this->assertSame( array_keys( $this->ids ), $this->names( $this->feed->home_feed( $this->viewer ) ) );
	}

	public function test_a_partner_switched_off_leaves_home_and_explore_only(): void {
		$this->switch_off( 'eventonomy' );
		$kept = array( 'text', 'job', 'media' );

		$this->assertSame( $kept, $this->names( $this->feed->home_feed( $this->viewer ) ), 'Home' );
		$this->assertSame( $kept, $this->names( $this->feed->explore_feed() ), 'Explore' );
		$this->assertSame( array( 'space_event' ), $this->names( $this->feed->space_feed( $this->space, $this->viewer ) ), 'Space' );
		$this->assertSame( array_keys( $this->ids ), $this->names( $this->feed->profile_feed( $this->author, $this->viewer ) ), 'Profile' );
		$this->assertSame( array( 'event', 'space_event' ), $this->names( $this->feed->only( 'event' )->home_feed( $this->viewer ) ), 'Its own filter' );
	}

	public function test_a_switched_off_partner_stays_out_after_its_plugin_is_deactivated(): void {
		$this->ids['resume']  = $this->insert( 'resume' );
		$this->ids['article'] = $this->insert( 'article' );
		remove_all_filters( 'buddynext_integration_card_types' );
		$this->assertSame( array_keys( $this->ids ), $this->names( $this->feed->home_feed( $this->viewer ) ), 'Switch on: the old cards stay as they are.' );

		$this->switch_off( 'eventonomy' );
		$this->assertSame( array( 'text', 'job', 'media', 'resume', 'article' ), $this->names( $this->feed->home_feed( $this->viewer ) ), 'One card type' );

		$this->switch_off( 'careerboard' );
		$this->assertSame( array( 'text', 'media', 'article' ), $this->names( $this->feed->home_feed( $this->viewer ) ), 'Two card types' );

		$this->switch_off( 'blog' );
		$this->assertSame( array( 'text', 'media' ), $this->names( $this->feed->home_feed( $this->viewer ) ), 'Articles' );
		$this->assertSame( 0, $this->feed->home_feed_new_count( $this->viewer, $this->ids['media'] )['count'], 'Not counted as new posts' );
	}

	public function test_the_pill_and_watermark_follow_the_feed(): void {
		$this->switch_off( 'eventonomy' );

		$this->assertSame( 3, $this->feed->home_feed_new_count( $this->viewer, $this->ids['text'] - 1 )['count'] );
		$this->assertSame( $this->ids['media'], $this->feed->home_feed_watermark( $this->viewer ) );
		$this->assertCount( 3, $this->feed->home_feed_new_items( $this->viewer, $this->ids['text'] - 1 ) );
		$this->assertCount( 3, $this->feed->home_feed_new_items( $this->author, $this->ids['text'] - 1, 'for-you', 20, true ), 'The author\'s own event stays out as well.' );

		$events = $this->feed->only( 'event' );
		$this->assertSame( 2, $events->home_feed_new_count( $this->viewer, $this->ids['text'] - 1 )['count'], 'Not the mixed count from the cache.' );
		$this->assertSame( $this->ids['space_event'], $events->home_feed_watermark( $this->viewer ) );
		$this->assertSame( 0, $this->feed->only( 'job' )->space_feed_new_count( $this->viewer, $this->space, 0 )['count'] );
	}

	public function test_what_members_make_can_never_be_left_out(): void {
		add_filter( 'buddynext_types_out_of_main_feed', static fn() => array( 'text', 'media', 'job', "x' OR 1=1 -- " ) );

		$this->assertSame( array( 'job' ), IntegrationActivity::types_out_of_main_feed() );
	}

	public function test_an_unknown_or_core_type_gives_the_mixed_feed(): void {
		foreach ( array( 'text', 'media', 'nope', "event' OR '1'='1" ) as $type ) {
			$this->assertSame( array_keys( $this->ids ), $this->names( $this->feed->only( $type )->home_feed( $this->viewer ) ), $type );
		}
	}

	public function test_a_partner_whose_feed_switch_is_off_is_not_offered_as_a_filter(): void {
		update_option( 'buddynext_integration_eventonomy_feed', '0' );
		wp_cache_flush();

		$this->assertArrayNotHasKey( 'event', IntegrationActivity::filter_types() );
		$this->assertArrayHasKey( 'event', IntegrationActivity::bridge_types() );
	}

	public function test_a_filter_never_shows_more_than_the_viewer_may_see(): void {
		global $wpdb;
		$secret = (int) buddynext_service( 'spaces' )->create( $this->author, array( 'name' => 'Private', 'slug' => 'private-space', 'type' => 'private' ) );

		$this->ids['private_event'] = $this->insert( 'event', $secret );

		$events = $this->feed->only( 'event' );
		$this->assertNotContains( 'private_event', $this->names( $events->home_feed( $this->viewer ) ) );
		$this->assertNotContains( 'private_event', $this->names( $events->explore_feed() ) );
		$this->assertNotContains( 'private_event', $this->names( $events->profile_feed( $this->author, $this->viewer ) ) );
		$this->assertContains( 'private_event', $this->names( $events->home_feed( $this->author ) ) );

		buddynext_service( 'blocks' )->block( $this->viewer, $this->author );
		wp_cache_flush();
		$this->assertSame( array(), $this->names( $events->home_feed( $this->viewer ) ) );
	}

	public function test_paging_one_type_repeats_and_skips_nothing(): void {
		for ( $i = 0; $i < 7; $i++ ) {
			$this->ids[ "event_{$i}" ] = $this->insert( 'event' );
			$this->insert( 'text' );
		}
		$events = $this->feed->only( 'event' );
		$seen   = array();
		$cursor = null;
		do {
			$page   = $events->home_feed( $this->viewer, $cursor, 4 );
			$seen   = array_merge( $seen, array_column( $page['items'], 'id' ) );
			$cursor = $page['next_cursor'];
		} while ( null !== $cursor );

		$this->assertCount( 9, $seen );
		$this->assertCount( 9, array_unique( $seen ) );
	}

	public function test_the_explore_deck_of_one_type_is_not_the_cached_mixed_deck(): void {
		$service = new ExploreService( $this->feed );
		$service->deck( 'all' );
		$deck = $service->deck( 'members', null, 12, 'event' );

		$this->assertSame( array( 'event', 'space_event' ), $this->names( array( 'items' => array_column( $deck['items'], 'post' ) ) ) );
		$this->assertCount( 2, $deck['items'], 'No member or Space cards between them.' );
	}

	public function test_rest_takes_card_type_and_old_calls_answer_as_before(): void {
		$get = function ( string $route, array $params = array() ): array {
			$request = new WP_REST_Request( 'GET', '/buddynext/v1' . $route );
			$request->set_query_params( $params );
			$response = rest_do_request( $request );
			$this->assertSame( 200, $response->get_status(), $route );
			return (array) $response->get_data();
		};
		$one = array( 'card_type' => 'event' );

		$this->assertSame( array_keys( $this->ids ), $this->names( $get( '/feed/home' ) ) );
		$this->assertSame( array( 'event', 'space_event' ), $this->names( $get( '/feed/home', $one ) ) );
		$this->assertSame( array( 'event', 'space_event' ), $this->names( $get( '/feed/home', $one + array( 'since' => $this->ids['text'] ) ) ) );
		$this->assertSame( array( 'event', 'space_event' ), $this->names( $get( '/feed/explore', $one ) ) );
		$this->assertSame( array( 'event', 'space_event' ), $this->names( $get( "/users/{$this->author}/feed", $one ) ) );
		$this->assertSame( array( 'space_event' ), $this->names( $get( "/spaces/{$this->space}/feed", $one ) ) );
		$this->assertSame( array(), $this->names( $get( "/spaces/{$this->space}/feed", array( 'card_type' => 'job' ) ) ) );
		$this->assertSame( 2, $get( '/feed/new-count', $one + array( 'after_id' => 1 ) )['count'] );
		$this->assertContains( array( 'type' => 'event', 'label' => 'Event', 'icon' => 'calendar' ), $get( '/app/config' )['card_filters'] );
	}

	public function test_the_menu_is_absent_without_a_partner_and_lists_each_one_with(): void {
		$menu = static function (): string {
			ob_start();
			buddynext_get_template( 'parts/feed-card-filter.php' );
			return (string) ob_get_clean();
		};
		$this->assertStringContainsString( '<option value="event"', $menu() );
		$this->assertStringNotContainsString( 'value="media"', $menu() );

		remove_all_filters( 'buddynext_integration_card_types' );
		$left = array_keys( IntegrationActivity::filter_types() );
		$this->assertSame( array(), array_diff( $left, array( 'discussion', 'article' ) ), 'Only a partner this test run loads.' );
		if ( ! $left ) {
			$this->assertSame( '', trim( $menu() ) );
		}
	}
}
