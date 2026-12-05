<?php
/**
 * A card for signed-in members only: the 'members' audience of bn_posts.privacy.
 *
 * A partner card (an Eventonomy event at the members level) published with the members flag reaches
 * an active signed-in member and nobody else: not a guest, not a held or suspended member. Every
 * surface that reads a post is checked: home, Explore, profile and Space feeds, REST, the post gate.
 *
 * @package BuddyNext\Tests\Feed
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Feed;

use BuddyNext\Core\Installer;
use BuddyNext\Feed\ExploreService;
use BuddyNext\Feed\FeedService;
use BuddyNext\Feed\IntegrationActivity;
use BuddyNext\Feed\PostService;
use BuddyNext\Spaces\SpaceService;
use WP_REST_Request;

/**
 * @covers \BuddyNext\Feed\FeedService::explore_space_where
 * @covers \BuddyNext\Feed\FeedService::post_audience_clause
 * @covers \BuddyNext\Feed\PostService::visibility_error
 * @covers \BuddyNext\Feed\PostService::filter_visible
 * @covers \BuddyNext\Feed\IntegrationActivity::set_audience_by_meta
 */
class MembersAudienceCardTest extends \WP_UnitTestCase {

	private int $author;
	private int $member;
	private int $held;
	private int $suspended;
	private int $space;

	public function set_up(): void {
		parent::set_up();
		Installer::run();
		$this->author    = self::factory()->user->create();
		$this->member    = self::factory()->user->create();
		$this->held      = self::factory()->user->create();
		$this->suspended = self::factory()->user->create();
		$held            = $this->held;
		add_filter( 'buddynext_member_hold', static fn( $h, $uid ) => (int) $uid === $held ? array( 'url' => home_url( '/hold/' ) ) : $h, 10, 2 );
		buddynext_service( 'moderation' )->suspend_user( $this->suspended, self::factory()->user->create( array( 'role' => 'administrator' ) ), 'test' );
		$this->space = (int) ( new SpaceService() )->create( $this->author, array( 'name' => 'Open ' . wp_generate_password( 5, false ), 'slug' => 'open-' . strtolower( wp_generate_password( 8, false ) ), 'type' => 'open' ) );
		// The partner is active, so its card type is not an orphan and Explore lists it.
		add_filter( 'buddynext_render_post_body_event', static fn( $html ) => $html );
		ExploreService::flush_decks();
	}

	public function tear_down(): void {
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/**
	 * A card for event $eid. $members false makes the ordinary public card used as the control.
	 */
	private function card( int $eid, bool $members, int $space = 0 ): int {
		$args = array( $this->author, 'scheduled an event', 'https://example.test/event/' . $eid, 'Audience event ' . $eid, 'event', 'Excerpt', $space, array( 'event_id' => $eid ) );
		$id   = $members ? IntegrationActivity::publish_for_members( ...$args ) : IntegrationActivity::publish( ...$args );
		$this->assertIsInt( $id );
		$this->assertGreaterThan( 0, $id );
		ExploreService::flush_decks();
		return $id;
	}

	/**
	 * @param array{items:array<int,array<string,mixed>>} $page Feed page.
	 * @return int[]
	 */
	private function ids( array $page ): array {
		return array_map( static fn( $i ) => (int) ( $i['id'] ?? ( $i['post']['id'] ?? 0 ) ), $page['items'] );
	}

	private function explore_ids( int $viewer ): array {
		wp_set_current_user( $viewer );
		return $this->ids( ( new FeedService( new \BuddyNext\SocialGraph\FollowService(), new PostService() ) )->explore_feed( null, 50, 'all', false ) );
	}

	private function rest_status( int $viewer, string $route ): int {
		wp_set_current_user( $viewer );
		return rest_do_request( new WP_REST_Request( 'GET', $route ) )->get_status();
	}

	public function test_the_card_is_stored_at_the_members_audience_and_a_member_post_cannot_claim_it(): void {
		$id = $this->card( 7001, true );
		$this->assertSame( 'members', ( new PostService() )->get( $id )['privacy'] );

		// The composer's "Members only" chip still means public: only a partner publish may store 'members'.
		$mine = ( new PostService() )->create( $this->member, array( 'content' => 'my post', 'privacy' => 'members' ) );
		$this->assertSame( 'public', ( new PostService() )->get( (int) $mine )['privacy'] );
	}

	public function test_a_guest_never_gets_it_anywhere_and_the_public_control_shows(): void {
		$id      = $this->card( 7002, true );
		$control = $this->card( 7003, false );
		$feed    = new FeedService( new \BuddyNext\SocialGraph\FollowService(), new PostService() );

		$this->assertNotContains( $id, $this->explore_ids( 0 ), 'Not on Explore for a guest.' );
		$this->assertContains( $control, $this->explore_ids( 0 ), 'Control: a public card is on Explore for a guest.' );
		$this->assertNotContains( $id, $this->ids( $feed->profile_feed( $this->author, 0, null, 50 ) ), 'Not on the author profile for a guest.' );
		$this->assertContains( $control, $this->ids( $feed->profile_feed( $this->author, 0, null, 50 ) ) );

		$deck = $this->rest_deck( 0 );
		$this->assertNotContains( $id, $deck );
		$this->assertContains( $control, $deck );

		$this->assertSame( 403, $this->rest_status( 0, '/buddynext/v1/posts/' . $id ), 'REST single post.' );
		$this->assertSame( 200, $this->rest_status( 0, '/buddynext/v1/posts/' . $control ) );
		$this->assertInstanceOf( \WP_Error::class, ( new PostService() )->visibility_error( $id, 0 ), 'The post page gate.' );
		$this->assertNull( ( new PostService() )->visibility_error( $control, 0 ) );
		$this->assertSame( array(), ( new PostService() )->filter_visible( array( $id ), 0 ) );
	}

	public function test_a_card_in_an_open_space_is_not_in_its_feed_for_a_guest(): void {
		$id      = $this->card( 7004, true, $this->space );
		$control = $this->card( 7005, false, $this->space );
		$feed    = new FeedService( new \BuddyNext\SocialGraph\FollowService(), new PostService() );

		$guest = $this->ids( $feed->space_feed( $this->space, 0, null, 50 ) );
		$this->assertNotContains( $id, $guest );
		$this->assertContains( $control, $guest, 'Control: the ordinary card is in the open Space feed.' );
		$this->assertContains( $id, $this->ids( $feed->space_feed( $this->space, $this->member, null, 50 ) ), 'A member sees it in the Space feed.' );
		$this->assertNotContains( $id, $this->explore_ids( 0 ) );
	}

	public function test_an_active_member_gets_it_everywhere(): void {
		$id   = $this->card( 7006, true );
		$feed = new FeedService( new \BuddyNext\SocialGraph\FollowService(), new PostService() );

		$this->assertContains( $id, $this->explore_ids( $this->member ), 'Explore.' );
		$this->assertContains( $id, $this->ids( $feed->home_feed( $this->member, null, 50 ) ), 'Home For you.' );
		$this->assertContains( $id, $this->ids( $feed->profile_feed( $this->author, $this->member, null, 50 ) ), 'Author profile.' );
		$this->assertContains( $id, $this->rest_deck( $this->member ), 'Explore REST deck.' );
		$this->assertSame( 200, $this->rest_status( $this->member, '/buddynext/v1/posts/' . $id ), 'REST single post.' );
		$this->assertNull( ( new PostService() )->visibility_error( $id, $this->member ), 'The post page gate.' );
		$this->assertSame( array( $id ), ( new PostService() )->filter_visible( array( $id ), $this->member ) );
	}

	public function test_a_held_or_suspended_member_does_not_get_it(): void {
		$id   = $this->card( 7007, true );
		$feed = new FeedService( new \BuddyNext\SocialGraph\FollowService(), new PostService() );

		foreach ( array( 'held' => $this->held, 'suspended' => $this->suspended ) as $label => $viewer ) {
			$this->assertNotContains( $id, $this->explore_ids( $viewer ), "$label: Explore." );
			$this->assertNotContains( $id, $this->ids( $feed->home_feed( $viewer, null, 50 ) ), "$label: home." );
			$this->assertSame( 403, $this->rest_status( $viewer, '/buddynext/v1/posts/' . $id ), "$label: REST." );
			$this->assertInstanceOf( \WP_Error::class, ( new PostService() )->visibility_error( $id, $viewer ), "$label: post gate." );
			$this->assertSame( array(), ( new PostService() )->filter_visible( array( $id ), $viewer ), "$label: filter." );
		}
		// The author always reads their own card.
		$this->assertNull( ( new PostService() )->visibility_error( $id, $this->author ) );
	}

	public function test_the_audience_follows_the_level_both_ways_and_survives_a_space_move(): void {
		$id = $this->card( 7008, false );
		$this->assertContains( $id, $this->explore_ids( 0 ) );

		$this->assertSame( 1, IntegrationActivity::set_audience_by_meta( 'event', 'event_id', 7008, true ) );
		ExploreService::flush_decks();
		$this->assertSame( 'members', ( new PostService() )->get( $id )['privacy'] );
		$this->assertNotContains( $id, $this->explore_ids( 0 ), 'Withdrawn from guests.' );
		$this->assertSame( 0, IntegrationActivity::set_audience_by_meta( 'event', 'event_id', 7008, true ), 'Already at the audience: untouched.' );

		// Moving the card into an open Space keeps it for members.
		IntegrationActivity::set_space_by_meta( 'event', 'event_id', 7008, $this->space );
		$this->assertSame( 'members', ( new PostService() )->get( $id )['privacy'] );

		$this->assertSame( 1, IntegrationActivity::set_audience_by_meta( 'event', 'event_id', 7008, false ) );
		ExploreService::flush_decks();
		$this->assertSame( 'space_members', ( new PostService() )->get( $id )['privacy'], 'Back to the audience a card in a Space gets.' );
		$this->assertContains( $id, $this->explore_ids( 0 ), 'Open-Space card is public again.' );
	}

	/**
	 * @return int[] Post ids of the all-types Explore deck over REST.
	 */
	private function rest_deck( int $viewer ): array {
		wp_set_current_user( $viewer );
		ExploreService::flush_decks();
		$request = new WP_REST_Request( 'GET', '/buddynext/v1/feed/explore/deck' );
		$request->set_param( 'filter', 'all' );
		$data = rest_do_request( $request )->get_data();
		return array_map( static fn( $i ) => (int) ( $i['post']['id'] ?? 0 ), (array) ( $data['items'] ?? array() ) );
	}
}
