<?php // phpcs:disable WordPress.Files.FileName.NotHyphenatedLowercase,WordPress.Files.FileName.InvalidClassFileName -- PSR-4 naming used throughout this plugin.
/**
 * The message email waits, so it asks again before it goes.
 *
 * @package BuddyNext\Tests\Notifications
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Notifications;

use BuddyNext\Core\Installer;

/**
 * @covers \BuddyNext\Notifications\EmailDispatchListener::on_send_notification_email
 * @covers \BuddyNext\Notifications\NotificationService::unread_message_sender
 */
class DelayedMessageEmailTest extends \WP_UnitTestCase {

	private int $reader;
	private int $writer;
	private int $notice;
	private int $sent = 0;

	public function set_up(): void {
		parent::set_up();
		Installer::run();
		global $wpdb;
		$this->reader = self::factory()->user->create();
		$this->writer = self::factory()->user->create();
		$wpdb->insert( $wpdb->prefix . 'bn_notifications', array( 'recipient_id' => $this->reader, 'sender_id' => $this->writer, 'type' => 'bn.new_message', 'is_read' => 0 ) );
		$this->notice = (int) $wpdb->insert_id;
		add_filter(
			'pre_wp_mail',
			function () {
				++$this->sent;
				return true;
			}
		);
	}

	private function due( string $hook = 'buddynext_send_notification_email' ): int {
		$this->sent = 0;
		do_action( $hook, $this->reader, 'bn.new_message', array( 'notification_id' => $this->notice, 'sender_id' => $this->writer, 'type' => 'bn.new_message' ) );
		return $this->sent;
	}

	public function test_an_unread_message_still_sends(): void {
		$this->assertSame( 1, $this->due() );
	}

	public function test_nothing_goes_once_the_reader_does_not_want_it(): void {
		buddynext_service( 'blocks' )->block( $this->reader, $this->writer );
		$this->assertSame( 0, $this->due(), 'blocked' );
		$this->assertSame( 0, $this->due( 'buddynext_retry_notification_email' ), 'blocked, on the retry' );
		buddynext_service( 'blocks' )->unblock( $this->reader, $this->writer );
		$this->assertSame( 1, $this->due(), 'unblocked' );

		buddynext_service( 'blocks' )->mute( $this->reader, $this->writer );
		$this->assertSame( 0, $this->due(), 'muted' );
		buddynext_service( 'blocks' )->unmute( $this->reader, $this->writer );

		buddynext_service( 'notification_prefs' )->set_pref( $this->reader, 'bn.new_message', array( 'on_site' => 1, 'email_freq' => 'off' ) );
		$this->assertSame( 0, $this->due(), 'email switched off' );
	}

	public function test_nothing_goes_once_the_chat_was_read(): void {
		global $wpdb;
		$wpdb->update( $wpdb->prefix . 'bn_notifications', array( 'is_read' => 1 ), array( 'id' => $this->notice ) );
		$this->assertSame( 0, $this->due() );
	}
}
