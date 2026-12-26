<?php
/**
 * A mail's one main action is drawn as the brand button; Unsubscribe and inline links are not.
 *
 * @package BuddyNext\Tests\Notifications
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Notifications;

use BuddyNext\Notifications\EmailSender;
use WP_UnitTestCase;

/**
 * EmailSender::brand_wrap() main action.
 */
class EmailMainActionButtonTest extends WP_UnitTestCase {

	/**
	 * A paragraph holding only a link becomes a button.
	 *
	 * @return void
	 */
	public function test_a_link_only_paragraph_becomes_a_button(): void {
		$html = EmailSender::brand_wrap( '<p>Hi Bob,</p><p><a href="https://example.org/c/1">View comment</a></p>', 'Subject' );
		$this->assertMatchesRegularExpression( '#<a href="https://example.org/c/1" style="display:inline-block;background:[^"]+;color:\#ffffff#', $html );
	}

	/**
	 * Unsubscribe and links inside a sentence keep their plain look.
	 *
	 * @return void
	 */
	public function test_unsubscribe_and_inline_links_stay_plain(): void {
		$html = EmailSender::brand_wrap( '<p>See <a href="https://example.org/a">this</a> now.</p><p><a href="https://example.org/unsubscribe?t=1">Unsubscribe</a></p>', 'Subject' );
		$this->assertStringNotContainsString( 'href="https://example.org/a" style=', $html );
		$this->assertStringNotContainsString( 'href="https://example.org/unsubscribe?t=1" style=', $html );
	}

	/**
	 * Links follow the brand colour, a colour the owner typed stays, and both cards get a readable shade.
	 *
	 * @return void
	 */
	public function test_links_follow_the_brand_and_keep_a_typed_colour(): void {
		update_option( 'buddynext_brand_color', '#4d7c0f' );
		$html = EmailSender::brand_wrap( '<p>See <a href="https://example.org/a">this</a>, <a style="background-color:#eee" href="https://example.org/b">that</a> or <a href="https://example.org/c" style="color:#c00">red</a>.</p>', 'Subject' );
		$this->assertStringNotContainsString( '#8ab4f8', $html );
		$this->assertMatchesRegularExpression( '#<a [^>]*style="color:\#4d7c0f;" href="https://example.org/a"#', $html );
		$this->assertMatchesRegularExpression( '#<a [^>]*style="background-color:\#eee;color:\#4d7c0f;" href="https://example.org/b"#', $html );
		$this->assertStringContainsString( '<a href="https://example.org/c" style="color:#c00">red</a>', $html );

		foreach ( array( '#4d7c0f', '#ffee00', '#000', '#ffffff', '#176bc7' ) as $brand ) {
			update_option( 'buddynext_brand_color', $brand );
			$html = EmailSender::brand_wrap( '<p>See <a href="https://example.org/a">this</a> now.</p>', 'Subject' );
			$this->assertSame( 1, preg_match( '/\.bn-mail-body a:not\(\[style\*="color"\]\)\{color:(#[0-9a-f]{6});/', $html, $light ) );
			$this->assertSame( 1, preg_match( '/\{color:(#[0-9a-f]{6}) !important;\}\}/', $html, $dark ) );
			$this->assertSame( $light[1], buddynext_readable_text_color( '#ffffff', $light[1] ), $brand . ' on the light card' );
			$button = EmailSender::brand_wrap( '<p><a href="https://example.org/c">Go</a></p>', 'Subject' );
			$this->assertStringContainsString( 'background:' . $light[1] . ';color:#ffffff', $button, $brand . ' under the button text' );
			$this->assertSame( $dark[1], buddynext_readable_text_color( '#1f2937', $dark[1] ), $brand . ' on the dark card' );
		}
	}
}
