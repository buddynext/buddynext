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
 * @covers \BuddyNext\Core\Installer::maybe_migrate_members_cards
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

		$this->assertSame( 404, $this->rest_status( 0, '/buddynext/v1/posts/' . $id ), 'REST single post.' );
		$this->assertSame( 200, $this->rest_status( 0, '/buddynext/v1/posts/' . $control ) );
		$this->assertInstanceOf( \WP_Error::class, ( new PostService() )->visibility_error( $id, 0 ), 'The post page gate.' );
		$this->assertNull( ( new PostService() )->visibility_error( $control, 0 ) );
		$this->assertSame( array(), ( new PostService() )->filter_visible( array( $id ), 0 ) );
	}

	public function test_the_members_card_is_stored_as_members_in_strict_and_non_strict_sql_mode(): void {
		global $wpdb;
		$mode = (string) $wpdb->get_var( 'SELECT @@SESSION.sql_mode' );
		foreach ( array( 7030 => 'STRICT_ALL_TABLES', 7031 => '' ) as $eid => $set ) {
			$wpdb->query( $wpdb->prepare( 'SET SESSION sql_mode = %s', $set ) );
			$id = $this->card( $eid, true );
			$this->assertSame( 'members', (string) $wpdb->get_var( $wpdb->prepare( "SELECT privacy FROM {$wpdb->prefix}bn_posts WHERE id = %d", $id ) ), "sql_mode '$set'." );
		}
		$wpdb->query( $wpdb->prepare( 'SET SESSION sql_mode = %s', $mode ) );
	}

	public function test_an_account_awaiting_approval_is_not_an_active_member(): void {
		$id      = $this->card( 7040, true );
		$pending = self::factory()->user->create();
		update_user_meta( $pending, 'bn_pending_approval', '1' );
		$this->assertFalse( \BuddyNext\Auth\MemberHold::is_active_member( $pending ) );
		$this->assertSame( 404, ( new PostService() )->visibility_error( $id, $pending )->get_error_data()['status'] );
		$this->assertSame( array(), ( new PostService() )->filter_visible( array( $id ), $pending ) );
		delete_user_meta( $pending, 'bn_pending_approval' );
		do_action( 'buddynext_member_approved', $pending );
		$this->assertTrue( \BuddyNext\Auth\MemberHold::is_active_member( $pending ), 'Approved: an active member again.' );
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
			// A held member is refused every BuddyNext REST route by RestHoldGate (same 403 for a public post), so
			// that answer reveals nothing about this card; the post gate itself answers 404 for both.
			$expect = 'held' === $label ? $this->rest_status( $viewer, '/buddynext/v1/posts/' . $this->card( 7008, false ) ) : 404;
			$this->assertSame( $expect, $this->rest_status( $viewer, '/buddynext/v1/posts/' . $id ), "$label: REST." );
			$gate = ( new PostService() )->visibility_error( $id, $viewer );
			$this->assertInstanceOf( \WP_Error::class, $gate, "$label: post gate." );
			$this->assertSame( 404, $gate->get_error_data()['status'], "$label: post gate is 404." );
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

	/**
	 * Blank a row's privacy the way non-strict SQL mode did (ENUM index 0).
	 */
	private function blank_privacy( int $id ): void {
		global $wpdb;
		$t    = $wpdb->prefix . 'bn_posts';
		$mode = (string) $wpdb->get_var( 'SELECT @@SESSION.sql_mode' );
		$wpdb->query( "SET SESSION sql_mode = ''" );
		$wpdb->query( $wpdb->prepare( "UPDATE {$t} SET privacy = '' WHERE id = %d", $id ) );
		$wpdb->query( $wpdb->prepare( 'SET SESSION sql_mode = %s', $mode ) );
		$this->assertSame( '0', (string) $wpdb->get_var( $wpdb->prepare( "SELECT privacy + 0 FROM {$t} WHERE id = %d", $id ) ), 'Precondition: the row is invalid.' );
	}

	private function privacy_of( int $id ): string {
		global $wpdb;
		return (string) $wpdb->get_var( $wpdb->prepare( "SELECT privacy FROM {$wpdb->prefix}bn_posts WHERE id = %d", $id ) );
	}

	/**
	 * The v81 step: a blank event card becomes 'members', any other blank row (a text post) becomes
	 * 'private' and is never widened, a public row is left alone, and a second pass changes nothing.
	 */
	public function test_the_upgrade_step_repairs_blank_rows_without_widening_them(): void {
		$event  = $this->card( 7020, true );
		$public = $this->card( 7021, false );
		$text   = (int) ( new PostService() )->create( $this->author, array( 'content' => 'only me, blanked by an import', 'privacy' => 'private' ) );
		$this->blank_privacy( $event );
		$this->blank_privacy( $text );

		$run = new \ReflectionMethod( Installer::class, 'maybe_migrate_members_cards' );
		$run->setAccessible( true );
		$run->invoke( null, 80 );

		$this->assertSame( 'members', $this->privacy_of( $event ), 'A blank event card is a members card.' );
		$this->assertSame( 'private', $this->privacy_of( $text ), 'A blank text post is never widened to members.' );
		$this->assertSame( 'public', $this->privacy_of( $public ), 'A public card is unaffected.' );
		$run->invoke( null, 80 );
		$this->assertSame( 'members', $this->privacy_of( $event ), 'Idempotent.' );
		$this->assertSame( 'private', $this->privacy_of( $text ), 'Idempotent.' );
		$this->assertSame( 'public', $this->privacy_of( $public ) );
		wp_cache_flush();
		$this->assertSame( 404, $this->rest_status( 0, '/buddynext/v1/posts/' . $event ), 'A guest gets 404.' );
		$this->assertSame( 200, $this->rest_status( $this->member, '/buddynext/v1/posts/' . $event ), 'An active member reads the event card.' );
		$this->assertNotSame( 200, $this->rest_status( $this->member, '/buddynext/v1/posts/' . $text ), 'A member does not read the blanked text post.' );
		$this->assertSame( 200, $this->rest_status( $this->author, '/buddynext/v1/posts/' . $text ), 'Its author still does.' );
	}

	/**
	 * An author PATCH that re-sends a members card's own audience keeps it; an explicit other audience still applies.
	 */
	public function test_an_author_update_resending_members_keeps_the_members_audience(): void {
		$id      = $this->card( 7050, true );
		$service = new PostService();
		$result  = $service->update( $id, $this->author, array( 'privacy' => 'members' ) );
		$this->assertTrue( true === $result, is_wp_error( $result ) ? $result->get_error_code() : '' );
		$this->assertSame( 'members', $this->privacy_of( $id ), 'Re-sent members stays members.' );
		$service->update( $id, $this->author, array( 'privacy' => 'private' ) );
		$this->assertSame( 'private', $this->privacy_of( $id ), 'An explicit different audience applies.' );
	}

	/**
	 * Active-member answers are remembered per request and forgotten when a suspension or approval changes.
	 */
	public function test_active_member_answer_is_remembered_until_a_suspension_changes_it(): void {
		$calls = 0;
		$count = static function ( $h ) use ( &$calls ) {
			++$calls;
			return $h;
		};
		add_filter( 'buddynext_member_hold', $count );
		$this->assertTrue( \BuddyNext\Auth\MemberHold::is_active_member( $this->member ) );
		$this->assertTrue( \BuddyNext\Auth\MemberHold::is_active_member( $this->member ) );
		$this->assertSame( 1, $calls, 'The hold filter ran once for two asks.' );
		remove_filter( 'buddynext_member_hold', $count );
		buddynext_service( 'moderation' )->suspend_user( $this->member, self::factory()->user->create( array( 'role' => 'administrator' ) ), 'test' );
		$this->assertFalse( \BuddyNext\Auth\MemberHold::is_active_member( $this->member ), 'A suspension in the same request is seen.' );
	}

	/**
	 * The Congratulate prefill has no dangling comma when the author cannot be read.
	 */
	public function test_congratulate_prefill_without_an_author_has_no_name_slot(): void {
		$m = new \ReflectionMethod( IntegrationActivity::class, 'congratulate_state' );
		$m->setAccessible( true );
		$this->assertSame( 'Congratulations! 🎉', $m->invoke( null, array( 'id' => 1, 'user_id' => 0 ), $this->member )['prefill'] );
		$named = self::factory()->user->create( array( 'display_name' => 'Asha Rao' ) );
		$this->assertSame( 'Congratulations, Asha! 🎉', $m->invoke( null, array( 'id' => 1, 'user_id' => $named ), $this->member )['prefill'] );
	}
}
