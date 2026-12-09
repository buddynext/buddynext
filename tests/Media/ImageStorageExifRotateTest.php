<?php
/**
 * A phone photo is stored upright.
 *
 * Phones save a portrait shot as landscape pixels plus an EXIF Orientation
 * tag. Avatars and covers skip the attachment pipeline (where core rotates
 * them), and the WebP output drops the tag, so without the rotation in
 * ImageStorageService::store() the picture was stored sideways for every
 * caller: onboarding, the app, the profile cover and Space images.
 *
 * @package BuddyNext\Tests\Media
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Media;

use BuddyNext\Media\ImageStorageService;

/**
 * EXIF rotation tests.
 *
 * @covers \BuddyNext\Media\ImageStorageService
 */
class ImageStorageExifRotateTest extends \WP_UnitTestCase {

	/**
	 * Owner id used for the stored files.
	 *
	 * @var int
	 */
	private int $owner = 987655;

	/**
	 * Remove the files the test wrote.
	 *
	 * @return void
	 */
	public function tear_down(): void {
		$images = new ImageStorageService();
		$images->delete( 'cover', 'user', $this->owner );
		$images->delete( 'cover', 'space', $this->owner );
		parent::tear_down();
	}

	/**
	 * Size of the file behind a stored URL.
	 *
	 * @param string $url Stored URL.
	 * @return array{0:int,1:int}
	 */
	private function size_of( string $url ): array {
		$uploads = wp_upload_dir();
		$size    = getimagesize( str_replace( $uploads['baseurl'], $uploads['basedir'], $url ) );
		$this->assertIsArray( $size );

		return array( (int) $size[0], (int) $size[1] );
	}

	/**
	 * Data: each owner a cover is stored for.
	 *
	 * @return array<string, array{0:string}>
	 */
	public function owners(): array {
		return array(
			'member cover' => array( 'user' ),
			'space cover'  => array( 'space' ),
		);
	}

	/**
	 * A landscape file tagged "rotate 90" (a phone's portrait shot) is stored portrait.
	 *
	 * @dataProvider owners
	 *
	 * @param string $owner 'user' | 'space'.
	 * @return void
	 */
	public function test_a_rotated_photo_is_stored_upright( string $owner ): void {
		// canola.jpg is 640x480 with no tag; report Orientation 6 as a phone would.
		add_filter( 'wp_image_maybe_exif_rotate', static fn() => 6 );

		$url = ( new ImageStorageService() )->store( DIR_TESTDATA . '/images/canola.jpg', 'cover', $owner, $this->owner );
		$this->assertIsString( $url );

		list( $width, $height ) = $this->size_of( (string) $url );
		$this->assertLessThan( $height, $width, 'The stored cover should be portrait, as the phone took it.' );
	}

	/**
	 * A photo with no rotation tag keeps its shape.
	 *
	 * @return void
	 */
	public function test_an_untagged_photo_keeps_its_shape(): void {
		$url = ( new ImageStorageService() )->store( DIR_TESTDATA . '/images/canola.jpg', 'cover', 'user', $this->owner );
		$this->assertIsString( $url );

		list( $width, $height ) = $this->size_of( (string) $url );
		$this->assertGreaterThan( $height, $width );
	}
}
