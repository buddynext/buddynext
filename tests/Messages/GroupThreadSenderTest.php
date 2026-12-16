<?php
/**
 * In a group thread every incoming message names its sender and shows the
 * sender's own avatar, not the group's initials.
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
class GroupThreadSenderTest extends \WP_UnitTestCase {

	private int $viewer = 0;
	private int $bob    = 0;
	private int $erin   = 0;

	public function set_up(): void {
		parent::set_up();
		Installer::run();
		$this->viewer = (int) self::factory()->user->create( array( 'display_name' => 'Fiona Owner' ) );
		$this->bob    = (int) self::factory()->user->create( array( 'display_name' => 'Bob Baker' ) );
		$this->erin   = (int) self::factory()->user->create( array( 'display_name' => 'Erin Evans' ) );

		$ids = array( $this->viewer, $this->bob, $this->erin );
		add_filter(
			'buddynext_media_service',
			static function ( $svc, $key ) use ( $ids ) {
				if ( 'messaging' !== $key ) {
					return $svc;
				}
				return new class( $ids ) {
					/** @param int[] $ids Viewer, Bob, Erin. */
					public function __construct( private array $ids ) {}

					public function get_conversations(): array {
						return array();
					}

					public function get_conversation( int $id ): object {
						return (object) array(
							'id'           => $id,
							'type'         => 'group',
							'title'        => 'Quarter Goals',
							'participants' => array_map(
								static fn( int $uid ): object => (object) array( 'id' => $uid, 'status' => 'active', 'role' => 'member', 'display_name' => get_userdata( $uid )->display_name ),
								$this->ids
							),
						);
					}

					public function get_messages(): array {
						return array(
							(object) array( 'id' => 1, 'sender_id' => $this->ids[0], 'content' => 'Kick-off', 'created_at' => '2026-12-01 10:00:00' ),
							(object) array( 'id' => 2, 'sender_id' => $this->ids[1], 'content' => 'From Bob', 'created_at' => '2026-12-01 10:01:00' ),
							(object) array( 'id' => 3, 'sender_id' => $this->ids[2], 'content' => 'From Erin', 'created_at' => '2026-12-01 10:02:00' ),
						);
					}
				};
			},
			10,
			2
		);
	}

	public function test_each_incoming_group_message_names_its_sender(): void {
		$thread = MessagesData::thread( 9, $this->viewer );
		$this->assertIsArray( $thread );
		$this->assertTrue( $thread['is_group'] );
		$this->assertSame( array( 'Fiona Owner', 'Bob Baker', 'Erin Evans' ), array_column( $thread['messages'], 'sender_name' ) );

		ob_start();
		buddynext_get_template(
			'parts/dm-thread-messages.php',
			array(
				'messages'           => $thread['messages'],
				'current_user_id'    => $this->viewer,
				'thread_tone'        => 1,
				'thread_initials'    => 'QG',
				'thread_avatar_html' => '',
				'is_group'           => true,
			)
		);
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'data-bn-group', $html, 'The client renderer reads the group flag from the log.' );
		$this->assertSame( 2, substr_count( $html, 'class="bn-dm-msg__sender"' ), 'One name per incoming message, none on my own.' );
		$this->assertStringContainsString( '>Bob Baker</span>', $html );
		$this->assertStringContainsString( '>Erin Evans</span>', $html );
		$this->assertStringNotContainsString( '>QG<', $html, 'No bubble uses the group initials as its avatar.' );
	}
}
