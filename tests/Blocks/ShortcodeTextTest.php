<?php
/**
 * What our shortcodes print is final: no later pass reads typed text as a block.
 *
 * @package BuddyNext\Tests\Blocks
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Blocks;

use BuddyNext\Blocks\BlockOutput;

/**
 * @covers \BuddyNext\Blocks\BlockOutput
 */
class ShortcodeTextTest extends \WP_UnitTestCase {

	public function test_typed_block_markup_stays_text_in_a_block_template(): void {
		$typed = '<p><!-- wp:site-title /--> <!--<!-- wp:site-title /--> wp:site-title /--> ok</p>';
		$this->assertStringContainsString( get_bloginfo( 'name' ), do_blocks( $typed ), 'The markup runs when nothing stops it.' );

		$html = do_blocks( BlockOutput::shortcode( $typed, 'buddynext_feed' ) );
		$this->assertStringNotContainsString( get_bloginfo( 'name' ), $html );
		$this->assertStringContainsString( ' ok</p>', $html );
		$this->assertSame( $typed, BlockOutput::shortcode( $typed, 'gallery' ), 'Other shortcodes are left alone.' );
	}
}
