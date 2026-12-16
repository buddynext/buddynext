<?php // phpcs:disable WordPress.Files.FileName.NotHyphenatedLowercase,WordPress.Files.FileName.InvalidClassFileName -- PSR-4 naming used throughout this plugin.
/**
 * Email Templates: the Plain and Preview tabs show no empty card above them.
 *
 * @package BuddyNext\Tests\Theme
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Theme;

/**
 * The admin hub cards every form, and the email editor's save form holds only the
 * HTML panel. On the other tabs that panel is hidden, so the carded form showed as
 * an empty bordered bar above the preview. The form is hidden whenever it has no
 * visible panel.
 *
 * @coversNothing
 */
class EmailEditorSaveFormCardTest extends \WP_UnitTestCase {

	public function test_the_save_form_hides_when_its_panel_is_hidden(): void {
		$editor = (string) file_get_contents( BUDDYNEXT_DIR . 'includes/Admin/EmailEditor.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$this->assertMatchesRegularExpression( '/<form\s+id="bn-email-save-form"/', $editor, 'The rule below targets this form.' );

		$css = (string) file_get_contents( BUDDYNEXT_DIR . 'assets/css/bn-admin-email.css' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$css = (string) preg_replace( '#/\*.*?\*/#s', '', $css );
		$this->assertMatchesRegularExpression(
			'/#bn-email-save-form:not\(:has\(>\s*\.bn-email-editor__panel:not\(\[hidden\]\)\)\)\s*\{[^}]*display\s*:\s*none/',
			$css
		);
	}
}
