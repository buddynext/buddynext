<?php
/**
 * The space cover has one shape wherever it is shown or framed.
 *
 * @package BuddyNext\Tests
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Spaces;

/**
 * The reposition window, the Space page and the settings page agree on the cover's shape and framing.
 */
class SpaceCoverShapeTest extends \WP_UnitTestCase {

	/**
	 * The window's number and the stylesheet's are the same.
	 *
	 * @return void
	 */
	public function test_the_window_and_the_page_use_one_shape(): void {
		$root = dirname( __DIR__, 2 );
		$js   = (string) file_get_contents( $root . '/assets/js/media/cover-reposition.js' );
		$css  = (string) file_get_contents( $root . '/assets/css/bn-spaces.css' );

		$this->assertSame( 1, preg_match( '/SPACE_COVER_ASPECT = (\d+)/', $js, $window ) );
		$this->assertSame( 1, preg_match( '/bn-sh-hero__cover--has-image,[^{]*\{[^}]*aspect-ratio: (\d+) \/ 1/', $css, $page ) );
		$this->assertSame( $window[1], $page[1] );
	}

	/**
	 * The settings page frames the picture with the same style as the Space page, zoom included.
	 *
	 * @return void
	 */
	public function test_the_settings_header_uses_the_page_framing(): void {
		$space = (int) buddynext_service( 'spaces' )->create( self::factory()->user->create(), array( 'name' => 'Cover shape', 'slug' => 'cover-shape', 'type' => 'open' ) );
		$style = \BuddyNext\Spaces\SpaceService::cover_frame_style( $space );

		ob_start();
		buddynext_get_template( 'parts/space-manage-cover.php', array( 'space' => (object) array( 'id' => $space, 'name' => 'Cover shape', 'cover_image_url' => 'https://example.org/c.jpg' ) ) );
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'bn-sh-cover has-image', $html );
		$this->assertStringContainsString( esc_attr( $style ), $html );
	}
}
