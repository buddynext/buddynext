<?php
/**
 * Being added to a group chat notifies the member added, and no one else.
 *
 * MediaVerse 2.8.0 records "X added Y" as a system message in the chat. As a
 * message it rang every member's bell ("X sent you a message"), scored the actor
 * DM points and ran the moderation scan. Owner decision (1.3.2): the line notifies
 * no one; the member added gets one "X added you to a group chat" row, like
 * Messenger and WhatsApp.
 *
 * @package BuddyNext\Tests\Bridges
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Bridges;

use BuddyNext\Bridges\WPMediaVerseBridge;
use BuddyNext\Core\Installer;

/**
 * @covers \BuddyNext\Bridges\WPMediaVerseBridge
 */
class GroupChatAddedNotificationTest extends \WP_UnitTestCase {

	private int $actor;
	private int $member;
	private int $other;

	public function set_up(): void {
		parent::set_up();
		Installer::run();
		$this->actor  = self::factory()->user->create();
		$this->member = self::factory()->user->create();
		$this->other  = self::factory()->user->create();
	}

	/**
	 * Rows of one type for one recipient.
	 *
	 * @param int    $user Recipient.
	 * @param string $type Type.
	 * @return int
	 */
	private function rows( int $user, string $type ): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}bn_notifications WHERE recipient_id = %d AND type = %s", $user, $type ) );
	}

	public function test_system_line_rings_no_bell_and_scores_nothing(): void {
		$fired = 0;
		$count = static function () use ( &$fired ): void {
			++$fired;
		};
		add_action( 'buddynext_dm_sent', $count );
		add_action( 'buddynext_dm_received', $count );

		( new WPMediaVerseBridge() )->on_message_sent( 91, 5150, $this->actor, array( $this->member, $this->other ), 'system' );

		$this->assertSame( 0, $this->rows( $this->member, 'bn.new_message' ) );
		$this->assertSame( 0, $this->rows( $this->other, 'bn.new_message' ) );
		$this->assertSame( 0, $fired, 'No DM points or DM events for a system line.' );

		// A real message still notifies (positive control).
		( new WPMediaVerseBridge() )->on_message_sent( 92, 5150, $this->actor, array( $this->member ), 'text' );
		$this->assertSame( 1, $this->rows( $this->member, 'bn.new_message' ) );
		$this->assertGreaterThan( 0, $fired );
	}

	public function test_member_added_to_a_chat_is_told_once(): void {
		wp_set_current_user( $this->actor );
		( new WPMediaVerseBridge() )->on_participant_added( 5150, $this->member );

		$this->assertSame( 1, $this->rows( $this->member, 'bn.dm_added' ) );
		$this->assertSame( 0, $this->rows( $this->actor, 'bn.dm_added' ) );
	}

	public function test_new_group_tells_each_member_but_not_the_creator(): void {
		( new WPMediaVerseBridge() )->on_group_created( 5151, $this->actor, array( $this->actor, $this->member, $this->other ), array() );

		$this->assertSame( 1, $this->rows( $this->member, 'bn.dm_added' ) );
		$this->assertSame( 1, $this->rows( $this->other, 'bn.dm_added' ) );
		$this->assertSame( 0, $this->rows( $this->actor, 'bn.dm_added' ) );
	}

	public function test_space_chat_and_import_add_no_one(): void {
		$bridge = new WPMediaVerseBridge();
		$bridge->on_group_created( 5152, $this->actor, array( $this->actor, $this->member ), array( 'container_type' => 'space' ) );
		$bridge->on_group_created( 5153, $this->actor, array( $this->actor, $this->member ), array( 'created_at' => '2025-01-01 00:00:00' ) );

		$this->assertSame( 0, $this->rows( $this->member, 'bn.dm_added' ) );
	}

	public function test_joining_by_yourself_notifies_no_one(): void {
		wp_set_current_user( $this->member );
		( new WPMediaVerseBridge() )->on_participant_added( 5150, $this->member );
		wp_set_current_user( 0 );
		( new WPMediaVerseBridge() )->on_participant_added( 5150, $this->member );

		$this->assertSame( 0, $this->rows( $this->member, 'bn.dm_added' ) );
	}

	public function test_added_row_reads_and_links_to_the_chat(): void {
		$svc  = new \BuddyNext\Notifications\NotificationMessageService();
		$name = get_userdata( $this->actor )->display_name;
		$out  = $svc->compose(
			array(
				'type'         => 'bn.dm_added',
				'sender_id'    => $this->actor,
				'recipient_id' => $this->member,
				'object_id'    => 5150,
			)
		);
		$this->assertSame( $name . ' added you to a group chat.', $out['message'] );
		$this->assertSame( \BuddyNext\Core\PageRouter::conversation_url( 5150 ), $out['url'] );
		$this->assertSame( 'users', $out['icon'] );
	}
}
