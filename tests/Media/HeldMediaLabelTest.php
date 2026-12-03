<?php
/**
 * A media item MediaVerse holds for review carries a "Pending review" label wherever BuddyNext draws it.
 *
 * @package BuddyNext\Tests\Media
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Media;

use BuddyNext\Media\MediaRenderer;
use BuddyNext\Media\MediaUrlResolver;

/**
 * Held media label tests.
 *
 * @covers \BuddyNext\Media\MediaUrlResolver::descriptor
 * @covers \BuddyNext\Media\MediaRenderer::grid
 * @covers \BuddyNext\Media\MediaRenderer::gallery
 */
class HeldMediaLabelTest extends \WP_UnitTestCase {

	/**
	 * Swap callback for the media repository.
	 *
	 * @var callable|null
	 */
	private $swap = null;

	/**
	 * Item 1 is held (pending), item 2 is approved; MediaVerse answers both for this viewer.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();
		$repo       = new class() {
			/**
			 * Read a field.
			 *
			 * @param int    $id  Media id.
			 * @param string $key Field.
			 * @return mixed
			 */
			public function get( int $id, string $key ) {
				return array(
					'media_type'        => 'image',
					'status'            => 'publish',
					'title'             => 'Photo ' . $id,
					'moderation_status' => 1 === $id ? 'pending' : 'approved',
				)[ $key ] ?? '';
			}

			/**
			 * Signed URL for the viewer.
			 *
			 * @param int $id Media id.
			 * @return string
			 */
			public function get_url_for_viewer( int $id ): string {
				return 'https://example.test/' . $id . '.png';
			}
		};
		$this->swap = static function ( $resolved, $key ) use ( $repo ) {
			return 'media_repository' === $key ? $repo : $resolved;
		};
		add_filter( 'buddynext_media_service', $this->swap, 10, 2 );
	}

	/**
	 * Remove the swap.
	 *
	 * @return void
	 */
	public function tear_down(): void {
		remove_filter( 'buddynext_media_service', $this->swap, 10 );
		parent::tear_down();
	}

	/**
	 * The descriptor reports MediaVerse's held state and nothing else decides it.
	 *
	 * @return void
	 */
	public function test_descriptor_reports_the_held_state(): void {
		$this->assertTrue( MediaUrlResolver::descriptor( 1 )['held'] );
		$this->assertFalse( MediaUrlResolver::descriptor( 2 )['held'] );
	}

	/**
	 * Feed grid and Media-tab gallery label the held tile only, in text and for screen readers.
	 *
	 * @return void
	 */
	public function test_held_tile_is_labelled_and_approved_one_is_not(): void {
		foreach ( array( MediaRenderer::grid( array( 1, 2 ) ), MediaRenderer::gallery( array( 1, 2 ) ) ) as $html ) {
			$this->assertSame( 1, substr_count( $html, 'class="bn-media-tile__held"' ), 'one label, on the held tile' );
			$this->assertStringContainsString( 'Pending review', $html );
			$this->assertMatchesRegularExpression( '/data-bn-media-id="1"[^>]*data-bn-held="1"/', $html );
			$this->assertDoesNotMatchRegularExpression( '/data-bn-media-id="2"[^>]*data-bn-held/', $html );
			$this->assertMatchesRegularExpression( '/aria-label="Photo 1, pending review"/', $html );
		}
	}
}
