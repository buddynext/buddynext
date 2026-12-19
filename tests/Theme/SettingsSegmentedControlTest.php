<?php // phpcs:disable WordPress.Files.FileName.NotHyphenatedLowercase,WordPress.Files.FileName.InvalidClassFileName -- PSR-4 naming used throughout this plugin.
/**
 * The Settings text-size control hugs its options.
 *
 * @package BuddyNext\Tests\Theme
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Theme;

/**
 * Inside the Appearance column (a flex column) the segmented control stretched to a
 * 1038px track holding three small buttons at one end.
 *
 * @coversNothing
 */
class SettingsSegmentedControlTest extends \WP_UnitTestCase {

	/**
	 * The control does not stretch across its column.
	 *
	 * @return void
	 */
	public function test_segmented_control_does_not_stretch_across_its_column(): void {
		$css = (string) file_get_contents( BUDDYNEXT_DIR . 'assets/css/bn-profile.css' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$this->assertMatchesRegularExpression( '/\.bn-ep-segmented\s*\{[^}]*align-self:\s*flex-start/', $css );
	}
}
