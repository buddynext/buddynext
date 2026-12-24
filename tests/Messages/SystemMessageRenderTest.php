<?php
/**
 * A messaging-engine system line ("X added Y") renders as a note, not a chat bubble.
 *
 * MediaVerse 2.8.0 stores group events as messages with message_type = system, sent
 * by the member who acted. Drawn as a bubble, "Jordan added Priya" read as if Jordan
 * had typed it, with reply and react actions on it. The same note is built live by
 * buildMessageNode() in assets/js/messages/store.js.
 *
 * @package BuddyNext\Tests\Messages
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Messages;

use WP_UnitTestCase;

/**
 * @coversNothing
 */
class SystemMessageRenderTest extends WP_UnitTestCase {

	/**
	 * Render one thread row.
	 *
	 * @param string $type   message_type.
	 * @param int    $sender Sender id.
	 * @param int    $viewer Viewer id.
	 * @return string
	 */
	private function render( string $type, int $sender, int $viewer ): string {
		ob_start();
		buddynext_get_template(
			'parts/dm-message.php',
			array(
				'message'         => array(
					'id'           => 77,
					'body'         => 'Jordan Ellis added Priya Nair',
					'message_type' => $type,
					'sender_id'    => $sender,
					'created_at'   => '2026-12-08 10:00:00',
				),
				'current_user_id' => $viewer,
			)
		);
		return (string) ob_get_clean();
	}

	public function test_system_line_is_a_note_for_everyone(): void {
		foreach ( array( 5, 9 ) as $viewer ) {
			$html = $this->render( 'system', 5, $viewer );
			$this->assertMatchesRegularExpression( '#<div class="bn-dm-msg bn-dm-msg--system" data-msg-id="77" data-day="2026-12-08" role="note">Jordan Ellis added Priya Nair</div>#', $html );
			$this->assertStringNotContainsString( 'is-mine', $html, 'Not the sender\'s own message.' );
			$this->assertStringNotContainsString( 'bn-dm-bubble', $html );
			$this->assertStringNotContainsString( 'bn-dm-avatar', $html );
			$this->assertStringNotContainsString( 'data-bn-action', $html, 'No reply, react or delete on a system line.' );
		}
	}

	public function test_ordinary_message_keeps_its_bubble(): void {
		$html = $this->render( 'text', 5, 5 );
		$this->assertStringContainsString( 'bn-dm-bubble is-mine', $html );
		$this->assertStringContainsString( 'data-bn-action', $html );
		$this->assertStringNotContainsString( 'bn-dm-msg--system', $html );
	}
}
