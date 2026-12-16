<?php
/**
 * A photo post whose files were narrowed after posting is withdrawn, not left empty.
 *
 * A member posts a public photo, then sets the photo to Only me in WPMediaVerse.
 * The photo was hidden from everyone else, but the card stayed: author, time and
 * actions over an empty body, on the feeds, Explore and the post's own page
 * (card 10599914286). The card now follows its files for each viewer.
 *
 * @package BuddyNext\Tests\Feed
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Feed;

use BuddyNext\Bridges\WPMediaVerseBridge;
use BuddyNext\Core\CacheService;
use BuddyNext\Feed\FeedCache;

/**
 * @covers \BuddyNext\Feed\PostService::media_withdrawn_from
 * @covers \BuddyNext\Feed\PostService::visibility_error
 * @covers \BuddyNext\Feed\PostService::filter_visible
 * @covers \BuddyNext\Bridges\WPMediaVerseBridge::on_media_privacy_changed
 */
class MediaWithdrawnCardTest extends \WP_UnitTestCase {

	/**
	 * Media ids hidden from everyone but their owner.
	 *
	 * @var array<int,bool>
	 */
	private array $only_me = array();

	/**
	 * Owner of every media item.
	 *
	 * @var int
	 */
	private int $author = 0;

	/**
	 * Another member.
	 *
	 * @var int
	 */
	private int $member = 0;

	public function set_up(): void {
		parent::set_up();
		$this->author = self::factory()->user->create();
		$this->member = self::factory()->user->create();
		$this->only_me = array();

		$privacy = new class( $this ) {
			/**
			 * The test, for its privacy table.
			 *
			 * @var MediaWithdrawnCardTest
			 */
			private $test;

			public function __construct( $test ) {
				$this->test = $test;
			}

			public function can_view( int $media_id, int $user_id = 0 ): bool {
				return $this->test->can_view( $media_id, $user_id );
			}
		};
		add_filter( 'buddynext_media_service', static fn( $svc, $key ) => 'privacy' === $key ? $privacy : $svc, 10, 2 );
	}

	/**
	 * The stub's privacy rule: an Only me file is visible to its owner alone.
	 *
	 * @param int $media_id Media id.
	 * @param int $user_id  Viewer.
	 * @return bool
	 */
	public function can_view( int $media_id, int $user_id ): bool {
		return empty( $this->only_me[ $media_id ] ) || $user_id === $this->author;
	}

	/**
	 * A published public photo post carrying the given media, indexed as the composer does.
	 *
	 * @param int[]  $media   Media ids.
	 * @param string $content Caption.
	 * @return int
	 */
	private function photo_post( array $media, string $content = '' ): int {
		global $wpdb;
		$wpdb->insert(
			$wpdb->prefix . 'bn_posts',
			array(
				'user_id'    => $this->author,
				'content'    => $content,
				'type'       => 'photo',
				'privacy'    => 'public',
				'status'     => 'published',
				'media_ids'  => wp_json_encode( $media ),
				'created_at' => current_time( 'mysql', true ),
			)
		);
		$post_id = (int) $wpdb->insert_id;
		buddynext_service( 'post_service' )->index_media( $post_id, $media );
		return $post_id;
	}

	/**
	 * Post ids on Explore for a viewer.
	 *
	 * @param int $viewer Viewer (0 = guest).
	 * @return int[]
	 */
	private function explore_ids( int $viewer ): array {
		wp_set_current_user( $viewer );
		return array_map( 'intval', wp_list_pluck( buddynext_service( 'feed' )->explore_feed( null, 50, 'all', false )['items'], 'id' ) );
	}

	public function test_a_photo_narrowed_to_only_me_is_withdrawn_for_everyone_else(): void {
		$post_id = $this->photo_post( array( 901 ) );
		$posts   = buddynext_service( 'post_service' );

		$this->assertContains( $post_id, $this->explore_ids( $this->member ), 'positive control: a public photo is on Explore' );

		$this->only_me[901] = true;

		$this->assertNotContains( $post_id, $this->explore_ids( $this->member ), 'withdrawn from another member' );
		$this->assertNotContains( $post_id, $this->explore_ids( 0 ), 'withdrawn from a guest' );
		$this->assertContains( $post_id, $this->explore_ids( $this->author ), 'the author keeps their own post' );

		$error = $posts->visibility_error( $post_id, $this->member );
		$this->assertInstanceOf( \WP_Error::class, $error, 'the post page is refused, not an empty card' );
		$this->assertSame( 404, $error->get_error_data()['status'] ?? 0 );
		$this->assertNull( $posts->visibility_error( $post_id, $this->author ) );
		$this->assertSame( array(), $posts->filter_visible( array( $post_id ), 0 ), 'lists (bookmarks, search) drop it too' );

		unset( $this->only_me[901] );
		$this->assertContains( $post_id, $this->explore_ids( 0 ), 'the card comes back when the photo is public again' );
		$this->assertNull( $posts->visibility_error( $post_id, $this->member ) );
	}

	public function test_a_mixed_gallery_keeps_its_card_until_nothing_visible_is_left(): void {
		$post_id = $this->photo_post( array( 911, 912 ) );
		$posts   = buddynext_service( 'post_service' );

		$this->only_me[911] = true;
		$this->assertContains( $post_id, $this->explore_ids( $this->member ), 'one photo still visible: the card stays' );
		$this->assertSame( array( $post_id ), $posts->filter_visible( array( $post_id ), $this->member ) );

		$this->only_me[912] = true;
		$this->assertNotContains( $post_id, $this->explore_ids( $this->member ), 'nothing visible left: withdrawn' );
	}

	public function test_a_caption_keeps_the_card_when_its_photo_is_hidden(): void {
		$post_id            = $this->photo_post( array( 921 ), 'Our new office' );
		$this->only_me[921] = true;
		$this->assertNull( buddynext_service( 'post_service' )->visibility_error( $post_id, $this->member ), 'the member wrote something: the card is not empty' );
	}

	public function test_a_privacy_change_rebuilds_the_cached_feeds_that_show_the_file(): void {
		$this->photo_post( array( 931 ) );
		$before = CacheService::last_changed( FeedCache::GROUP_USER, 'home:' . $this->author );
		$decks  = CacheService::last_changed( 'buddynext_explore', 'explore_decks' );

		( new WPMediaVerseBridge() )->on_media_privacy_changed( 931 );

		$this->assertNotSame( $before, CacheService::last_changed( FeedCache::GROUP_USER, 'home:' . $this->author ), "the author's feeds and profile are rebuilt" );
		$this->assertNotSame( $decks, CacheService::last_changed( 'buddynext_explore', 'explore_decks' ), 'the Explore decks are rebuilt' );
	}
}
