<?php // phpcs:disable Squiz.Commenting.FunctionComment.Missing -- concise, self-describing test methods.
/**
 * Which Spaces' posts the site feed, Explore and the hashtag feeds show to everyone.
 *
 * @package BuddyNext\Tests\Spaces
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Spaces;

use BuddyNext\Feed\PostService;
use BuddyNext\Spaces\SpaceVisibility;
use WP_UnitTestCase;

class PublicOpenSpacesSqlTest extends WP_UnitTestCase {

	private function space( int $owner, string $type, string $ability = '' ): int {
		global $wpdb;
		$id = (int) buddynext_service( 'spaces' )->create(
			$owner,
			array(
				'name' => 'Vis ' . $type . wp_rand(),
				'slug' => 'vis-' . $type . '-' . wp_rand( 10000, 99999 ),
				'type' => $type,
			)
		);
		if ( '' !== $ability ) {
			$wpdb->update( $wpdb->prefix . 'bn_spaces', array( 'required_ability' => $ability ), array( 'id' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			wp_cache_flush();
		}
		return $id;
	}

	public function test_only_open_spaces_without_a_gate_are_public(): void {
		global $wpdb;
		$owner = self::factory()->user->create();
		$open  = $this->space( $owner, 'open' );
		$gated = $this->space( $owner, 'open', 'tier:pro' );
		$priv  = $this->space( $owner, 'private' );

		$ids = array_map( 'intval', (array) $wpdb->get_col( SpaceVisibility::public_open_spaces_sql() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared

		$this->assertContains( $open, $ids );
		$this->assertNotContains( $gated, $ids, 'A plan-gated open Space is members-only in practice.' );
		$this->assertNotContains( $priv, $ids );
	}

	public function test_a_stranger_does_not_see_a_gated_spaces_posts_in_explore(): void {
		global $wpdb;
		$owner    = self::factory()->user->create();
		$stranger = self::factory()->user->create();
		$posts    = new PostService();
		$open_id  = $posts->create(
			$owner,
			array(
				'type'     => 'text',
				'content'  => 'open space post',
				'space_id' => $this->space( $owner, 'open' ),
				'privacy'  => 'public',
			)
		);
		$gate_id  = $posts->create(
			$owner,
			array(
				'type'     => 'text',
				'content'  => 'gated space post',
				'space_id' => $this->space( $owner, 'open', 'tier:pro' ),
				'privacy'  => 'public',
			)
		);

		$where = buddynext_service( 'feed' )->explore_space_where( $stranger );
		$seen  = array_map( 'intval', (array) $wpdb->get_col( "SELECT id FROM {$wpdb->prefix}bn_posts WHERE {$where}" ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$this->assertContains( (int) $open_id, $seen );
		$this->assertNotContains( (int) $gate_id, $seen );
	}

	/** @return array{0:int,1:int,2:int} Event card ids: gated open Space, private Space, plain open Space. */
	private function event_cards( int $owner ): array {
		global $wpdb;
		$card = function ( int $space ) use ( $wpdb, $owner ): int {
			$wpdb->insert( $wpdb->prefix . 'bn_posts', array( 'user_id' => $owner, 'space_id' => $space, 'type' => 'event', 'content' => 'event card', 'privacy' => 'public', 'status' => 'published' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			return (int) $wpdb->insert_id;
		};
		return array( $card( $this->space( $owner, 'open', 'tier:pro' ) ), $card( $this->space( $owner, 'private', 'tier:pro' ) ), $card( $this->space( $owner, 'open' ) ) );
	}

	/** @return int[] Ids Explore and For you would read for this viewer. */
	private function explore_ids( int $viewer ): array {
		global $wpdb;
		$where = buddynext_service( 'feed' )->explore_space_where( $viewer );
		return array_map( 'intval', (array) $wpdb->get_col( "SELECT id FROM {$wpdb->prefix}bn_posts WHERE {$where}" ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	public function test_without_a_teaser_partner_a_gated_spaces_event_card_stays_off_explore_and_for_you_for_guest_and_non_member(): void {
		$owner = self::factory()->user->create();
		list( $gated, $private, $open ) = $this->event_cards( $owner );

		foreach ( array( 0, self::factory()->user->create() ) as $viewer ) {
			$seen = $this->explore_ids( $viewer );
			$this->assertNotContains( $gated, $seen, 'No teaser partner: the gated Space keeps its event cards.' );
			$this->assertNotContains( $private, $seen );
			$this->assertContains( $open, $seen );
		}
	}

	public function test_with_a_teaser_partner_a_gated_open_spaces_event_card_stays_but_a_private_spaces_does_not(): void {
		add_filter( 'buddynext_explore_keeps_gated_event_cards', '__return_true' );
		$owner = self::factory()->user->create();
		list( $gated, $private ) = $this->event_cards( $owner );

		foreach ( array( 0, self::factory()->user->create() ) as $viewer ) {
			$seen = $this->explore_ids( $viewer );
			$this->assertContains( $gated, $seen );
			$this->assertNotContains( $private, $seen );
		}
		remove_filter( 'buddynext_explore_keeps_gated_event_cards', '__return_true' );
	}

	public function test_the_teaser_partner_replaces_the_full_link_meta_of_the_kept_card_on_the_explore_deck(): void {
		global $wpdb;
		add_filter( 'buddynext_explore_keeps_gated_event_cards', '__return_true' );
		$stub = static function ( array $posts ): array {
			foreach ( $posts as $i => $post ) {
				if ( 'event' === ( $post['type'] ?? '' ) ) {
					$posts[ $i ]['link_meta'] = array( 'teaser' => true, 'title' => 'Teaser' );
				}
			}
			return $posts;
		};
		add_filter( 'buddynext_explore_deck_posts', $stub );
		add_filter( 'buddynext_render_post_body_event', '__return_empty_string' );
		add_filter( 'buddynext_integration_card_types', static fn( array $t ): array => $t + array( 'event' => array( 'label' => 'Event', 'icon' => 'calendar' ) ) );

		$owner = self::factory()->user->create();
		list( $gated ) = $this->event_cards( $owner );
		$wpdb->update( $wpdb->prefix . 'bn_posts', array( 'link_meta' => wp_json_encode( array( 'event_id' => 9, 'organizer_id' => 1, 'start_utc' => 'x' ) ) ), array( 'id' => $gated ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		\BuddyNext\Feed\ExploreService::flush_decks();
		wp_set_current_user( 0 );

		$deck  = ( new \BuddyNext\Feed\ExploreService() )->deck( 'all' );
		$found = array_values( array_filter( (array) $deck['items'], static fn( $c ) => (int) ( $c['post']['id'] ?? 0 ) === $gated ) );

		$this->assertNotEmpty( $found, 'The kept card reaches the deck.' );
		$meta = $found[0]['post']['link_meta'];
		$meta = is_string( $meta ) ? json_decode( $meta, true ) : $meta;
		$this->assertTrue( $meta['teaser'] );
		$this->assertArrayNotHasKey( 'organizer_id', $meta );
		remove_all_filters( 'buddynext_explore_deck_posts' );
		remove_filter( 'buddynext_render_post_body_event', '__return_empty_string' );
		remove_filter( 'buddynext_explore_keeps_gated_event_cards', '__return_true' );
	}

	public function test_a_space_an_add_on_hides_for_one_viewer_leaves_their_home_feed(): void {
		$owner  = self::factory()->user->create();
		$viewer = self::factory()->user->create();
		$space  = $this->space( $owner, 'open' );
		buddynext_service( 'space_members' )->join( $space, $viewer );
		$post = ( new PostService() )->create( $owner, array( 'type' => 'text', 'content' => 'a joined space post', 'space_id' => $space, 'privacy' => 'public' ) );
		$ids  = static function ( int $user ): array {
			return array_map( static fn( $item ) => (int) ( $item['id'] ?? 0 ), (array) ( buddynext_service( 'feed' )->home_feed( $user )['items'] ?? array() ) );
		};

		$this->assertContains( (int) $post, $ids( $viewer ), 'A joined Space shows in the home feed by default.' );

		$hide = static fn( $found, $user ) => $user === $viewer ? array_merge( (array) $found, array( $space ) ) : $found;
		add_filter( 'buddynext_feed_hidden_space_ids', $hide, 10, 2 );
		wp_cache_flush();
		// The hidden-space list is remembered per request; a filter added mid-request needs a fresh read.
		( new \ReflectionProperty( \BuddyNext\Spaces\SpaceVisibility::class, 'hidden_memo' ) )->setValue( null, array() );
		$this->assertNotContains( (int) $post, $ids( $viewer ), 'An add-on can close a Space for this viewer.' );
		$this->assertContains( (int) $post, $ids( $owner ), 'Other viewers are not affected.' );
		remove_filter( 'buddynext_feed_hidden_space_ids', $hide, 10 );
	}
}
