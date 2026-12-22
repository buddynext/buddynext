<?php
/**
 * The picture beside a media search result.
 *
 * @package BuddyNext\Tests\Media
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Media;

use BuddyNext\Media\MediaUrlResolver;

/**
 * Search result picture tests.
 *
 * @covers \BuddyNext\Media\MediaUrlResolver::with_pictures
 */
class SearchResultPictureTest extends \WP_UnitTestCase {

	/**
	 * A library item shows itself, a post its first file; a file the viewer may not open and a post behind a warning show nothing.
	 *
	 * @return void
	 */
	public function test_each_result_gets_the_picture_its_viewer_may_see(): void {
		global $wpdb;

		$repo = new class() {
			/**
			 * Ids loaded in one go.
			 *
			 * @var array<int, array<int, int>>
			 */
			public $loaded = array();

			/**
			 * One preload for the page.
			 *
			 * @param array<int, int> $ids Media ids.
			 */
			public function prefetch( array $ids ): void {
				$this->loaded[] = $ids;
			}

			/**
			 * A field.
			 *
			 * @param int    $id  Media id.
			 * @param string $key Field.
			 * @return string
			 */
			public function get( int $id, string $key ): string {
				return 'media_type' === $key ? ( 12 === $id ? 'video' : 'image' ) : '';
			}

			/**
			 * The viewer may not open item 13.
			 *
			 * @param int    $id   Media id.
			 * @param string $size Size.
			 * @return string
			 */
			public function get_thumbnail_url_for_viewer( int $id, string $size ): string {
				return 13 === $id ? '' : "https://example.org/{$id}-{$size}.jpg";
			}
		};
		$swap = static fn( $service, string $name ) => 'media_repository' === $name ? $repo : $service;
		add_filter( 'buddynext_media_service', $swap, 10, 2 );

		$posts = array();
		foreach ( array( '[12,11]', '[13]', null, '[11]' ) as $i => $media_ids ) {
			$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prefix . 'bn_posts',
				array(
					'user_id'         => 1,
					'content'         => 'x',
					'media_ids'       => $media_ids,
					'content_warning' => 3 === $i ? 1 : 0,
				)
			);
			$posts[] = (int) $wpdb->insert_id;
		}
		$row  = static fn( string $type, int $id ) => (object) array(
			'type'      => $type,
			'object_id' => $id,
		);
		$rows = MediaUrlResolver::with_pictures( array( $row( 'media', 11 ), $row( 'post', $posts[0] ), $row( 'post', $posts[1] ), $row( 'post', $posts[2] ), $row( 'media', 13 ), $row( 'post', $posts[3] ) ) );
		remove_filter( 'buddynext_media_service', $swap, 10 );

		$none = array(
			'kind' => '',
			'src'  => '',
		);
		$this->assertSame(
			array(
				array(
					'kind' => 'image',
					'src'  => 'https://example.org/11-thumb_medium.jpg',
				),
				array(
					'kind' => 'video',
					'src'  => 'https://example.org/12-thumb_medium.jpg',
				),
				$none,
				$none,
				$none,
				$none,
			),
			array_column( $rows, 'picture' )
		);
		$this->assertSame( array( array( 11, 12, 13 ) ), $repo->loaded );
	}
}
