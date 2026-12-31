<?php
/**
 * WPMediaVerse's Messages switch is the only one: the Features state and the
 * bell follow it, whatever BuddyNext once stored (card 10344001598).
 *
 * @package BuddyNext\Tests\Messages
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Messages;

use BuddyNext\Core\Installer;

/**
 * @covers \BuddyNext\Messages\MessagesData::entry_enabled
 * @covers \BuddyNext\Core\FeatureRegistry::is_enabled
 * @covers \BuddyNext\Notifications\NotificationService::unread_count
 */
class MessagingSwitchTest extends \WP_UnitTestCase {

	private bool $messaging_on = false;

	public function set_up(): void {
		parent::set_up();
		Installer::run();
		add_filter(
			'buddynext_media_service',
			function ( $svc, $key ) {
				if ( 'messaging' !== $key ) {
					return $svc;
				}
				return $this->messaging_on ? new class() {
					public function get_conversations(): array {
						return array();
					}
				} : null;
			},
			10,
			2
		);
	}

	private function notify( int $to, string $type ): void {
		buddynext_service( 'notifications' )->create(
			array( 'recipient_id' => $to, 'sender_id' => self::factory()->user->create(), 'type' => $type, 'object_type' => 'user', 'object_id' => 0 )
		);
	}

	public function test_features_and_bell_follow_the_mediaverse_switch(): void {
		$member = self::factory()->user->create();
		$this->notify( $member, 'bn.new_message' );
		$this->notify( $member, 'bn.mention' );
		$features      = buddynext_service( 'features' );
		$notifications = buddynext_service( 'notifications' );

		// Off in WPMediaVerse, even though BuddyNext's old option says on.
		update_option( 'buddynext_features', array( 'messages' => true ) );
		$this->messaging_on = false;
		wp_cache_flush();
		$this->assertFalse( $features->is_enabled( 'messages' ) );
		$this->assertSame( 1, $notifications->unread_count( $member ), 'message notification left out while off' );
		$types = wp_list_pluck( $notifications->list_for_user( $member )['items'], 'type' );
		$this->assertNotContains( 'bn.new_message', $types );

		// On in WPMediaVerse, even though BuddyNext's old option says off.
		update_option( 'buddynext_features', array( 'messages' => false ) );
		$this->messaging_on = true;
		wp_cache_flush();
		$this->assertTrue( $features->is_enabled( 'messages' ) );
		$this->assertSame( 2, $notifications->unread_count( $member ), 'it comes back when on' );
	}

	/**
	 * With the provider missing (not switched off by the owner) a member is told
	 * messages aren't available, never that the community turned them off (card 10619885617).
	 *
	 * @return void
	 */
	public function test_member_is_not_told_messages_were_turned_off_when_the_provider_is_missing(): void {
		$this->messaging_on = false;
		add_filter( 'buddynext_media_service', static fn( $svc, $key ) => 'messaging' === $key ? null : $svc, 20, 2 );
		$this->assertFalse( \BuddyNext\Messages\MessagesData::switched_off(), 'Precondition: the owner did not switch Messages off.' );
		wp_set_current_user( self::factory()->user->create() );

		ob_start();
		include BUDDYNEXT_DIR . 'templates/messages/native.php';
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'This community does not have messages', $html );
		$this->assertStringContainsString( 'Go to the activity feed', $html, 'The page offers a next step.' );
		$this->assertStringNotContainsString( 'turned off', $html );
	}

	/**
	 * A 1:1 thread offers Pin conversation; a message request (not in the inbox yet) does not.
	 */
	public function test_info_panel_offers_pin_except_on_a_request(): void {
		$render = static function ( bool $is_request ): string {
			ob_start();
			buddynext_get_template(
				'parts/dm-info-panel.php',
				array(
					'display_name'  => 'Sam',
					'other_user_id' => 0,
					'profile_url'   => '',
					'avatar_html'   => '',
					'initials'      => 'S',
					'tone'          => '1',
					'is_request'    => $is_request,
				)
			);
			return (string) ob_get_clean();
		};

		$this->assertStringContainsString( 'actions.togglePin', $render( false ) );
		$this->assertStringNotContainsString( 'actions.togglePin', $render( true ) );
	}

	/** Without a MediaVerse that announces edits, reactions and typing, an open thread keeps its fast poll. */
	public function test_thread_poll_slows_only_when_changes_are_announced(): void {
		$context = \BuddyNext\Messages\MessagesData::thread_context( null, self::factory()->user->create() );
		$this->assertSame( defined( 'MVS_VERSION' ), $context['changesAnnounced'] );
	}
}
