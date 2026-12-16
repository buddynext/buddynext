<?php
/**
 * MediaVerse's floating chat button clears the sticky Save bar.
 *
 * MediaVerse places its chat button at bottom: 20px + --mvs-chat-offset-bottom and
 * exposes the variable for the host to set. BuddyNext set it to the phone tab bar
 * only, so on profile edit and notification preferences the 48px button sat on the
 * Save button and a tap on its right quarter opened the chat (card 10611343922).
 *
 * @package BuddyNext\Tests\Theme
 */

namespace BuddyNext\Tests\Theme;

/**
 * Chat offset rules in bn-base.css.
 */
class ChatButtonClearsSaveBarTest extends \WP_UnitTestCase {

	/**
	 * Both widths add the Save bar's height to the chat offset while the bar is on the page.
	 *
	 * @return void
	 */
	public function test_the_chat_offset_includes_the_save_bar(): void {
		$css = (string) preg_replace( '/\s+/', ' ', (string) file_get_contents( BUDDYNEXT_DIR . 'assets/css/bn-base.css' ) );

		$this->assertMatchesRegularExpression( '/body:has\(\.bn-ep-save-bar\) \{ --mvs-chat-offset-bottom: var\(--bn-save-bar-h\); \}/', $css, 'Desktop: the chat button does not clear the Save bar.' );
		$this->assertMatchesRegularExpression( '/body:has\(\.bn-mobile-nav\):has\(\.bn-ep-save-bar\) \{ --mvs-chat-offset-bottom: calc\(var\(--bn-mobile-nav-h[^;]*\+ var\(--bn-save-bar-h\)\); \}/', $css, 'Phone: the chat button does not clear the tab bar plus the Save bar.' );
	}
}
