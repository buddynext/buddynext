<?php
/**
 * A public WPMediaVerse album is ONE feed card that stores a reference and reads its title,
 * cover and count for the viewer; BuddyNext only ever removes its own card.
 *
 * @package BuddyNext\Tests\Bridges
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Bridges;

use BuddyNext\Bridges\MediaVerseAlbumCards;
use BuddyNext\Core\Installer;
use BuddyNext\Feed\IntegrationActivity;

/**
 * @covers \BuddyNext\Bridges\MediaVerseAlbumCards
 */
class MediaVerseAlbumCardsTest extends \WP_UnitTestCase {

	/** @var array<int,int> Fake MediaVerse: media id => album id. */
	public static array $album_of = array();
	/** @var int[] Album ids each prime_list() call was given, one entry per call. */
	public static array $primed = array();

	private int $owner = 0;

	public function set_up(): void {
		parent::set_up();
		Installer::run();
		self::$album_of = array();
		self::$primed   = array();
		$this->owner    = self::factory()->user->create();

		add_filter(
			'buddynext_media_service',
			static function ( $service, string $key ) {
				if ( 'albums' !== $key ) {
					return $service;
				}
				return new class() {
					public function get_privacy( int $id ): string {
						$v = (string) get_post_meta( $id, '_mvs_privacy', true );
						return '' !== $v ? $v : 'public';
					}
					public function album_of( int $media_id ): int {
						return (int) ( MediaVerseAlbumCardsTest::$album_of[ $media_id ] ?? 0 );
					}
					public function prime_list( array $ids, ?int $viewer = null ): void {
						MediaVerseAlbumCardsTest::$primed[] = $ids;
					}
					public function viewable_item_count( int $id, ?int $viewer = null ): int {
						return 3;
					}
					public function get_cover_url( int $id, string $size = 'large' ): ?string {
						return 'https://example.test/cover.jpg';
					}
				};
			},
			10,
			2
		);
		( new MediaVerseAlbumCards() )->register();
	}

	private function album( string $privacy = 'public' ): int {
		$id = (int) wp_insert_post(
			array(
				'post_type'   => 'mvs_album',
				'post_status' => 'publish',
				'post_title'  => 'Summer trip',
				'post_author' => $this->owner,
			)
		);
		if ( 'public' !== $privacy ) {
			update_post_meta( $id, '_mvs_privacy', $privacy );
		}
		return $id;
	}

	/** @return int[] Album cards pointing at an album, any status. */
	private function cards( int $album_id ): array {
		global $wpdb;
		return array_map(
			'intval',
			(array) $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}bn_posts WHERE type = 'album' AND CAST( JSON_UNQUOTE( JSON_EXTRACT( link_meta, '$.album_id' ) ) AS UNSIGNED ) = %d", $album_id ) )
		);
	}

	private function status( int $post_id ): string {
		global $wpdb;
		return (string) $wpdb->get_var( $wpdb->prepare( "SELECT status FROM {$wpdb->prefix}bn_posts WHERE id = %d", $post_id ) );
	}

	public function test_a_public_album_makes_one_card_and_a_second_addition_makes_none(): void {
		$album = $this->album();
		do_action( 'mvs_album_items_added', $album, $this->owner, array( 1, 2 ), 2 );
		$this->assertCount( 1, $this->cards( $album ) );
		do_action( 'mvs_album_items_added', $album, $this->owner, array( 3 ), 1 );
		$this->assertCount( 1, $this->cards( $album ) );
		$card = ( new \BuddyNext\Feed\PostService() )->get( $this->cards( $album )[0] );
		$this->assertSame( $this->owner, (int) $card['user_id'] );
		$meta = (array) $card['link_meta'];
		$this->assertSame( $album, (int) $meta['album_id'] );
		$this->assertSame( '', (string) ( $meta['title'] ?? '' ), 'a reference only: no title stored' );
		$this->assertSame( '', (string) ( $meta['thumbnail'] ?? '' ) . ( $meta['image'] ?? '' ), 'and no cover' );
	}

	public function test_a_private_album_makes_no_card(): void {
		$album = $this->album( 'private' );
		do_action( 'mvs_album_items_added', $album, $this->owner, array( 1 ), 1 );
		$this->assertSame( array(), $this->cards( $album ) );
	}

	public function test_an_import_that_does_not_announce_makes_no_card(): void {
		// MediaVerse's add_items( ..., array( 'announce' => false ) ) never fires the action.
		$album = $this->album();
		$this->assertSame( array(), $this->cards( $album ) );
	}

	public function test_deleting_the_album_removes_the_card_and_leaves_the_album(): void {
		$album = $this->album();
		do_action( 'mvs_album_items_added', $album, $this->owner, array( 1 ), 1 );
		$this->assertCount( 1, $this->cards( $album ) );
		do_action( 'mvs_album_deleted', $album );
		$this->assertSame( array(), $this->cards( $album ) );
		$this->assertSame( 'mvs_album', get_post_type( $album ), 'BuddyNext never deletes MediaVerse content' );
	}

	public function test_narrowing_withdraws_the_card_and_widening_restores_it(): void {
		$album = $this->album();
		do_action( 'mvs_album_items_added', $album, $this->owner, array( 1 ), 1 );
		$card = $this->cards( $album )[0];
		$this->assertSame( 'published', $this->status( $card ) );
		update_post_meta( $album, '_mvs_privacy', 'private' );
		$this->assertSame( 'draft', $this->status( $card ) );
		update_post_meta( $album, '_mvs_privacy', 'public' );
		$this->assertSame( 'published', $this->status( $card ) );
	}

	public function test_a_viewer_with_access_gets_title_count_and_cover_from_one_prime(): void {
		$a = $this->album();
		$b = $this->album();
		$answers = ( new MediaVerseAlbumCards() )->live_cards( array(), 'album', array( 11 => array( 'album_id' => $a ), 12 => array( 'album_id' => $b ) ), 0 );
		$this->assertSame( 'Summer trip', $answers[11]['title'] );
		$this->assertSame( 'album', $answers[11]['object_type'] );
		$this->assertSame( $a, $answers[11]['object_id'] );
		$this->assertSame( '3 items', $answers[11]['facts'][0]['text'] );
		$this->assertSame( 'https://example.test/cover.jpg', $answers[11]['image'] );
		$this->assertCount( 1, self::$primed, 'one prime for the whole page' );
		$this->assertSame( array( $a, $b ), self::$primed[0] );
	}

	public function test_a_viewer_without_access_gets_no_title_or_cover(): void {
		$album = $this->album();
		// A card that outlived a narrowing: the withdraw hook is off for this case.
		remove_all_actions( 'added_post_meta' );
		remove_all_actions( 'updated_post_meta' );
		update_post_meta( $album, '_mvs_privacy', 'private' );
		$cards   = array( 21 => array( 'album_id' => $album ) );
		$service = new MediaVerseAlbumCards();
		$this->assertSame( array(), $service->live_cards( array(), 'album', $cards, self::factory()->user->create() ), 'a stranger gets nothing' );
		$this->assertSame( array(), self::$primed, 'and nothing is read for them' );
		$this->assertArrayHasKey( 21, $service->live_cards( array(), 'album', $cards, $this->owner ), 'the owner still sees their own' );
		$this->assertSame( array( 'album_id' => $album ), $service->explore_card_preview( array( 'album_id' => $album ), 'album' ), 'Explore adds no title for a stranger' );
	}

	public function test_a_photo_added_through_a_public_album_gets_no_card_of_its_own(): void {
		$public  = $this->album();
		$private = $this->album( 'private' );
		self::$album_of = array( 501 => $public, 502 => $private );
		$this->assertTrue( MediaVerseAlbumCards::photo_belongs_to_public_album( 501 ) );
		$this->assertFalse( MediaVerseAlbumCards::photo_belongs_to_public_album( 502 ), 'a private album announces nothing, so its photos keep their own rule' );
		$this->assertFalse( MediaVerseAlbumCards::photo_belongs_to_public_album( 503 ), 'a photo in no album' );
		add_filter( 'buddynext_album_item_gets_own_card', '__return_true' );
		$this->assertFalse( MediaVerseAlbumCards::photo_belongs_to_public_album( 501 ), 'the owner may reverse the rule' );
	}

	public function test_member_cannot_create_an_album_card(): void {
		$result = ( new \BuddyNext\Feed\PostService() )->create( $this->owner, array( 'type' => 'album', 'content' => 'x' ) );
		$this->assertWPError( $result );
		$this->assertSame( 'partner_card_type', $result->get_error_code() );
	}

	public function test_the_rest_card_carries_the_live_title_count_and_cover(): void {
		$album = $this->album();
		do_action( 'mvs_album_items_added', $album, $this->owner, array( 1 ), 1 );
		$card = ( new \BuddyNext\Feed\PostService() )->get( $this->cards( $album )[0] );
		IntegrationActivity::prime_live( array( $card ), 0 );
		$out = IntegrationActivity::enrich_item( $card, 0 );
		$this->assertSame( 'Summer trip', $out['card']['title'] );
		$this->assertSame( 'https://example.test/cover.jpg', $out['card']['image'] );
		$this->assertSame( '3 items', $out['card']['facts'][0]['text'] );
		$html = IntegrationActivity::render_bridge_card(
			array(
				'bn_post_type' => 'album',
				'bn_post_id'   => (int) $card['id'],
				'link_preview' => array( 'url' => (string) get_permalink( $album ) ),
				'link_meta'    => (array) $card['link_meta'],
			)
		);
		$this->assertStringContainsString( 'cover.jpg', $html );
		$this->assertStringContainsString( 'Summer trip', $html );
	}
}
