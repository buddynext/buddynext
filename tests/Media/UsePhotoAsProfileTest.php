<?php
/**
 * "Use as profile photo / cover photo" in the media viewer.
 *
 * @package BuddyNext
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Media;

use BuddyNext\Media\MediaAssets;

/**
 * @covers \BuddyNext\Media\MediaAssets
 */
class UsePhotoAsProfileTest extends \WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		// The module queue is global: another test's member page load may have queued it already.
		wp_dequeue_script_module( '@buddynext/use-photo' );
	}

	public function tear_down(): void {
		wp_dequeue_script_module( '@buddynext/use-photo' );
		wp_dequeue_script( 'bn-media-lightbox' );
		parent::tear_down();
	}

	private function queued(): array {
		$queue = new \ReflectionProperty( \WP_Script_Modules::class, 'queue' );
		return (array) $queue->getValue( wp_script_modules() );
	}

	public function test_a_member_gets_the_use_photo_module_and_both_viewer_actions(): void {
		wp_set_current_user( self::factory()->user->create() );

		( new MediaAssets() )->enqueue();
		$this->assertContains( '@buddynext/use-photo', $this->queued() );

		$strings = wp_scripts()->get_data( 'bn-media-lightbox', 'data' );
		$this->assertStringContainsString( '"profilePhotoUpdated"', (string) $strings );

		ob_start();
		( new MediaAssets() )->render_shell();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'data-bn-lb-use-photo="avatar"', $html );
		$this->assertStringContainsString( 'data-bn-lb-use-photo="cover"', $html );
	}

	public function test_a_visitor_gets_neither(): void {
		wp_set_current_user( 0 );

		( new MediaAssets() )->enqueue();
		$this->assertNotContains( '@buddynext/use-photo', $this->queued() );

		ob_start();
		( new MediaAssets() )->render_shell();
		$this->assertStringNotContainsString( 'data-bn-lb-use-photo', (string) ob_get_clean() );
	}
}
