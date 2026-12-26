<?php
/**
 * A deleted message leaves a note in its place, with nothing left to read or press.
 *
 * @package BuddyNext\Tests\Messages
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Messages;

use BuddyNext\Core\Installer;
use BuddyNext\Messages\MessagesData;

/**
 * @covers \BuddyNext\Messages\MessagesData::thread
 */
class DeletedMessageRenderTest extends \WP_UnitTestCase {

	public function test_deleted_message_is_a_note_and_an_unsent_one_is_gone(): void {
		Installer::run();
		$viewer = (int) self::factory()->user->create();
		$bob    = (int) self::factory()->user->create( array( 'display_name' => 'Bob Baker' ) );
		add_filter(
			'buddynext_media_service',
			static fn( $svc, $key ) => 'messaging' !== $key ? $svc : new class( $viewer, $bob ) {
				public function __construct( private int $viewer, private int $bob ) {}

				public function get_conversation( int $id ): object {
					$one = static fn( int $uid ): object => (object) array( 'id' => $uid, 'status' => 'active', 'display_name' => 'x' );
					return (object) array( 'id' => $id, 'type' => 'direct', 'participants' => array( $one( $this->viewer ), $one( $this->bob ) ) );
				}

				public function get_messages(): array {
					$row = static fn( array $more ): object => (object) ( $more + array( 'content' => '', 'created_at' => '2026-12-01 10:00:00' ) );
					return array(
						$row( array( 'id' => 1, 'sender_id' => $this->bob, 'is_deleted' => '1', 'media_id' => 7, 'reactions' => array( array( 'emoji' => 'like', 'count' => 1, 'user_ids' => array( 3 ) ) ) ) ),
						$row( array( 'id' => 2, 'sender_id' => $this->bob, 'deleted_for_all' => '1' ) ),
						$row( array( 'id' => 3, 'sender_id' => $this->viewer, 'content' => 'Sure', 'parent_preview' => array( 'id' => 1, 'content' => 'This message was deleted' ) ) ),
					);
				}
			},
			10,
			2
		);

		$messages = MessagesData::thread( 9, $viewer )['messages'];
		$this->assertSame( array( 1, 3 ), array_column( $messages, 'id' ), 'Unsend leaves no trace.' );

		$html = array();
		foreach ( $messages as $message ) {
			ob_start();
			buddynext_get_template( 'parts/dm-message.php', array( 'message' => $message, 'current_user_id' => $viewer ) );
			$html[ $message['id'] ] = (string) ob_get_clean();
		}
		$this->assertStringContainsString( 'This message was deleted', $html[1] );
		$this->assertStringContainsString( 'is-deleted', $html[1] );
		$this->assertStringNotContainsString( 'data-bn-action', $html[1], 'No reaction, reply or delete on a deleted message.' );
		$this->assertStringNotContainsString( 'no longer available', $html[1] );
		$this->assertStringContainsString( 'data-bn-action="react"', $html[3], 'Other messages keep their actions.' );
		$this->assertStringContainsString( 'data-quote-id="1"', $html[3], 'An open conversation finds the quote by the message it quotes.' );
	}
}
