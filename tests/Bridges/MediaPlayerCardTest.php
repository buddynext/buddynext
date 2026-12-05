<?php
/**
 * An upload from the MediaVerse library plays in its feed card, for the viewers who may open it.
 *
 * @package BuddyNext\Tests\Bridges
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Bridges;

use BuddyNext\Bridges\WPMediaVerseBridge;

/**
 * @covers \BuddyNext\Bridges\WPMediaVerseBridge::live_media_cards
 * @covers \BuddyNext\Bridges\WPMediaVerseBridge::render_feed_card
 * @covers \BuddyNext\Media\MediaRenderer::feed_card
 * @covers \BuddyNext\Media\MediaRenderer::grid
 */
class MediaPlayerCardTest extends \WP_UnitTestCase {

	/**
	 * Fake engine repository: media 1 video, 2 audio, 3 private video; 2 forbids downloads.
	 *
	 * @var object
	 */
	private $repo;

	/**
	 * Fake privacy service: media 3 is closed to everyone but its owner.
	 *
	 * @var object
	 */
	private $privacy;

	/**
	 * Install the fakes and clear the per-request answers.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->repo    = new class() {
			/**
			 * Prefetch calls, for the constant-query check.
			 *
			 * @var int
			 */
			public $prefetches = 0;

			/**
			 * Read a field.
			 *
			 * @param int    $id  Media id.
			 * @param string $key Field.
			 * @return mixed
			 */
			public function get( int $id, string $key ) {
				return array(
					'media_type'        => 2 === $id ? 'audio' : ( 4 === $id ? 'image' : 'video' ),
					'status'            => 'publish',
					'title'             => 'Clip ' . $id,
					'duration'          => '102',
					'moderation_status' => 'approved',
					'allow_download'    => 2 === $id ? '0' : '1',
				)[ $key ] ?? '';
			}

			/**
			 * Load a page of rows at once.
			 *
			 * @param array $ids Media ids.
			 * @return void
			 */
			public function prefetch( array $ids ): void {
				unset( $ids );
				++$this->prefetches;
			}

			/**
			 * Downloads answer, like the engine's.
			 *
			 * @param int $id Media id.
			 * @return bool
			 */
			public function downloads_allowed( int $id ): bool {
				return 2 !== $id;
			}

			/**
			 * Signed file address.
			 *
			 * @param int $id Media id.
			 * @return string
			 */
			public function get_broadcast_url( int $id ): string {
				return 'https://files.test/secret-' . $id . '.mp4';
			}

			/**
			 * Page address.
			 *
			 * @param int $id Media id.
			 * @return string
			 */
			public function get_permalink( int $id ): string {
				return 'https://example.test/media/' . $id . '/';
			}

			/**
			 * Poster.
			 *
			 * @param int    $id   Media id.
			 * @param string $size Size.
			 * @return string
			 */
			public function get_thumbnail_url_for_viewer( int $id, string $size = '' ): string {
				unset( $size );
				return 5 === $id ? '' : 'https://files.test/poster-' . $id . '.jpg';
			}
		};
		$this->privacy = new class() {
			/**
			 * The one viewer who may open media 3.
			 *
			 * @var int
			 */
			public $owner = 0;

			/**
			 * Whether a viewer may open an item.
			 *
			 * @param int $id   Media id.
			 * @param int $user Viewer.
			 * @return bool
			 */
			public function can_view( int $id, int $user = 0 ): bool {
				return 3 !== $id || ( $this->owner > 0 && $this->owner === $user );
			}
		};
		add_filter(
			'buddynext_media_service',
			function ( $resolved, $key ) {
				return 'media_repository' === $key ? $this->repo : ( 'privacy' === $key ? $this->privacy : $resolved );
			},
			10,
			2
		);
		$prop = new \ReflectionProperty( WPMediaVerseBridge::class, 'players' );
		$prop->setValue( null, array() );
	}

	/**
	 * Render the card of a post the way the post body does.
	 *
	 * @param int $post_id  Post id.
	 * @param int $media_id Media id.
	 * @return string
	 */
	private function render( int $post_id, int $media_id ): string {
		return ( new WPMediaVerseBridge() )->render_feed_card(
			'',
			array(
				'bn_post_id'   => $post_id,
				'bn_post_type' => 'media',
				'link_preview' => array(
					'url'      => 'https://example.test/media/' . $media_id . '/',
					'media_id' => $media_id,
				),
				'link_meta'    => array( 'media_id' => $media_id ),
			)
		);
	}

	/**
	 * An existing card (a stored media id and nothing else) gets the player, loaded on play only.
	 */
	public function test_existing_card_gets_a_player_that_loads_on_play(): void {
		wp_set_current_user( self::factory()->user->create() );
		$html = $this->render( 10, 1 );
		$this->assertStringContainsString( 'data-bn-media-card="video"', $html );
		$this->assertStringContainsString( 'preload="none"', $html );
		$this->assertStringContainsString( '1:42', $html );
		$this->assertStringContainsString( 'href="https://example.test/media/1/"', $html );
		$this->assertStringNotContainsString( ' autoplay', $html );
	}

	/**
	 * A viewer who may not open the media gets the compact card and never the file address.
	 */
	public function test_no_file_url_for_a_viewer_without_access(): void {
		wp_set_current_user( self::factory()->user->create() );
		$html = $this->render( 11, 3 );
		$this->assertStringNotContainsString( 'secret-3', $html );
		$this->assertStringNotContainsString( 'data-bn-media-card', $html );
		$this->assertStringNotContainsString( 'Clip 3', $html );

		$answers = ( new WPMediaVerseBridge() )->live_media_cards( array(), 'media', array( 11 => array( 'media_id' => 3 ) ), get_current_user_id() );
		$this->assertArrayNotHasKey( 11, $answers );
	}

	/**
	 * The owner is allowed, so the same card plays for them.
	 */
	public function test_owner_gets_the_player(): void {
		$this->privacy->owner = self::factory()->user->create();
		wp_set_current_user( $this->privacy->owner );
		$this->assertStringContainsString( 'secret-3', $this->render( 11, 3 ) );
	}

	/**
	 * Downloads off: the player drops the browser's download control.
	 */
	public function test_download_off_has_no_download_control(): void {
		wp_set_current_user( self::factory()->user->create() );
		$audio = $this->render( 12, 2 );
		$this->assertStringContainsString( 'data-bn-media-card="audio"', $audio );
		$this->assertStringContainsString( 'controlsList="nodownload"', $audio );
		$this->assertStringNotContainsString( 'download=', $audio );
		$this->assertStringNotContainsString( 'controlsList', $this->render( 13, 1 ) );
	}

	/**
	 * A page of cards asks the engine for its rows once, however many there are.
	 */
	public function test_one_prime_for_a_whole_page(): void {
		wp_set_current_user( self::factory()->user->create() );
		$cards = array();
		for ( $i = 1; $i <= 30; $i++ ) {
			$cards[ 100 + $i ] = array( 'media_id' => 1 + ( $i % 2 ) );
		}
		$answers = ( new WPMediaVerseBridge() )->live_media_cards( array(), 'media', $cards, get_current_user_id() );
		$this->assertCount( 30, $answers );
		$this->assertSame( 1, $this->repo->prefetches );

		// Rendering the primed cards asks nothing more.
		$this->render( 105, 2 );
		$this->assertSame( 1, $this->repo->prefetches );
	}

	/**
	 * A clip posted from the composer is the same card as a library clip, with the old tile gone.
	 */
	public function test_composer_post_renders_the_same_card_as_the_library(): void {
		wp_set_current_user( self::factory()->user->create() );
		$library  = $this->render( 20, 1 );
		$composer = \BuddyNext\Media\MediaRenderer::grid( array( 1 ), 0 );
		$this->assertStringContainsString( 'data-bn-media-card="video"', $composer );
		$this->assertStringNotContainsString( 'bn-media-tile--video', $composer );
		$this->assertStringNotContainsString( '<audio class="bn-media-tile__audio-player"', \BuddyNext\Media\MediaRenderer::grid( array( 2 ), 0 ) );

		// Same card, apart from the lightbox hooks a post adds to the title.
		$strip = static fn( string $h ): string => (string) preg_replace( '/ data-[a-z-]+="[^"]*"| data-bn-card-open/', '', $h );
		$this->assertSame( $strip( $library ), $strip( $composer ) );

		$in_post = \BuddyNext\Media\MediaRenderer::grid( array( 1 ), 55 );
		$this->assertStringContainsString( 'data-bn-card-open', $in_post );
		$this->assertStringContainsString( 'data-post-id="55"', $in_post );
	}

	/**
	 * Photos keep the collage and a clip beside them is a card; download off holds for composer audio.
	 */
	public function test_photos_keep_their_grid_and_download_off_holds(): void {
		wp_set_current_user( self::factory()->user->create() );
		$html = \BuddyNext\Media\MediaRenderer::grid( array( 4, 2 ), 0 );
		$this->assertStringContainsString( 'bn-media-tile--image', $html );
		$this->assertStringContainsString( 'data-bn-media-card="audio"', $html );
		$this->assertStringContainsString( 'controlsList="nodownload"', $html );
	}

	/**
	 * A composer clip the viewer has no file for leaves no tile, title or poster behind.
	 */
	public function test_composer_clip_without_a_file_is_left_out(): void {
		wp_set_current_user( self::factory()->user->create() );
		add_filter( 'buddynext_media_service', fn( $r, $k ) => 'media_repository' === $k ? new class( $this->repo ) {
			/** @var object */
			private $inner;
			/** @param object $inner Wrapped repository. */
			public function __construct( $inner ) {
				$this->inner = $inner;
			}
			/** @param int $id Media id. @return string */
			public function get_broadcast_url( int $id ): string {
				unset( $id );
				return '';
			}
			/** @param string $name Method. @param array $args Arguments. @return mixed */
			public function __call( $name, $args ) {
				return $this->inner->$name( ...$args );
			}
		} : $r, 20, 2 );
		$html = \BuddyNext\Media\MediaRenderer::grid( array( 1 ), 9 );
		$this->assertStringNotContainsString( 'bn-media-tile', $html );
		$this->assertStringNotContainsString( 'Clip 1', $html );
	}

	/**
	 * A library video with no real preview is a compact row; one with a preview keeps the 16:9 card.
	 */
	public function test_video_without_a_preview_is_a_compact_row(): void {
		wp_set_current_user( self::factory()->user->create() );
		$row = $this->render( 30, 5 );
		$this->assertStringContainsString( 'bn-media-card--row', $row );
		$this->assertStringContainsString( 'data-bn-media-card="video"', $row );
		$this->assertStringContainsString( 'bn-media-card__slot', $row );
		$this->assertStringContainsString( '1:42', $row );
		$this->assertStringNotContainsString( 'bn-media-card__length', $row );
		$this->assertStringNotContainsString( 'poster=', $row );

		$card = $this->render( 31, 1 );
		$this->assertStringNotContainsString( 'bn-media-card--row', $card );
		$this->assertStringContainsString( 'bn-media-card__length', $card );
		$this->assertStringContainsString( 'poster="https://files.test/poster-1.jpg"', $card );

		// An audio clip is not a video row, whatever its poster.
		$this->assertStringNotContainsString( 'bn-media-card--row', $this->render( 32, 2 ) );
	}

	/**
	 * Gallery tiles: a video keeps its lightbox tile with the length; an audio clip plays in the tile.
	 */
	public function test_gallery_tiles_show_the_length_and_audio_plays_in_the_tile(): void {
		wp_set_current_user( self::factory()->user->create() );
		$html = \BuddyNext\Media\MediaRenderer::gallery( array( 1, 2 ) );
		$this->assertStringContainsString( 'bn-media-tile--video', $html );
		$this->assertStringContainsString( '<span class="bn-media-card__length">1:42</span>', $html );
		$this->assertStringContainsString( 'bn-media-tile--audio', $html );
		$this->assertStringContainsString( 'data-bn-card-play', $html );
		$this->assertStringContainsString( 'bn-media-tile__line', $html );
		// Downloads off on the audio clip: no native menu entry, and the old native bar is gone.
		$this->assertStringContainsString( 'controlsList="nodownload"', $html );
		$this->assertStringNotContainsString( 'controls ', $html );
		$this->assertStringNotContainsString( 'bn-media-tile__audio-player', $html );
	}

	/**
	 * A chat audio row has the 36px control, the bar and the time; the native player only inside noscript.
	 */
	public function test_chat_audio_row(): void {
		$row = \BuddyNext\Media\MediaRenderer::chat_audio( 'https://files.test/a.mp3', 62, true );
		$this->assertStringContainsString( 'class="bn-dm-audio"', $row );
		$this->assertStringContainsString( 'data-bn-card-play', $row );
		$this->assertStringContainsString( 'type="range"', $row );
		$this->assertStringContainsString( '>1:02<', $row );
		$this->assertStringContainsString( 'controlsList="nodownload"', $row );
		$this->assertMatchesRegularExpression( '#<noscript><audio [^>]*controls#', $row );
		$this->assertSame( '', \BuddyNext\Media\MediaRenderer::length_badge( 0 ) );
	}
}
