<?php
/**
 * A reaction on a message shows its picture, or the emoji itself, never an empty count.
 *
 * @package BuddyNext\Tests\Messages
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Messages;

use BuddyNext\Reactions\ReactionService;

/**
 * @covers \BuddyNext\Reactions\ReactionService::pictures
 */
class MessageReactionChipTest extends \WP_UnitTestCase {

	public function test_named_reaction_has_its_picture_and_a_bare_emoji_shows_itself(): void {
		$html = $this->chips( array( 'love', "\u{1F64F}", 'gone_custom' ) );

		$this->assertStringContainsString( 'love.svg', $html );
		$this->assertStringContainsString( 'aria-label="Love (1)"', $html );
		$this->assertStringContainsString( "aria-label=\"\u{1F64F} (1)\"", $html );
		$this->assertMatchesRegularExpression( "/>\s*\u{1F64F}\s*<span/u", $html, 'The emoji is drawn, not an empty "1".' );
		$this->assertStringContainsString( 'aria-label="Reaction (1)"', $html, 'A removed custom reaction never shows its raw name.' );
	}

	public function test_the_live_chip_has_reactions_the_viewer_cannot_pick(): void {
		add_filter( 'buddynext_reaction_types', static fn(): array => array( 'like' ) );

		$this->assertSame( array( 'like' ), ReactionService::reaction_types() );
		$this->assertStringContainsString( 'angry.svg', ReactionService::pictures()['angry']['url'] );
		$this->assertSame( 'Angry', ReactionService::pictures()['angry']['label'] );
	}

	/**
	 * One message with these reactions, one member each.
	 *
	 * @param string[] $slugs Stored reactions.
	 */
	private function chips( array $slugs ): string {
		$message = array(
			'id'        => 5,
			'sender_id' => 2,
			'content'   => 'Hello',
			'reactions' => array_map( static fn( string $slug ): array => array( 'slug' => $slug, 'count' => 1, 'mine' => false ), $slugs ),
		);
		ob_start();
		buddynext_get_template( 'parts/dm-message.php', array( 'message' => $message, 'current_user_id' => 1 ) );
		return (string) ob_get_clean();
	}
}
