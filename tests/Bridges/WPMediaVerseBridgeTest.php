<?php
/**
 * Tests for the WPMediaVerse bridge.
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
class WPMediaVerseBridgeTest extends \WP_UnitTestCase {

	private WPMediaVerseBridge $bridge;
	private int $sender_id;
	private int $recipient_id;

	public function set_up(): void {
		parent::set_up();
		Installer::run();
		// Plugin class stub is registered in tests/bootstrap.php.
		$this->bridge = new WPMediaVerseBridge();
		// Mirror Plugin::init(): the DM safety gates are wired independently of
		// the display half, so a test that only called init() would no longer see
		// mvs_can_send_message and would be asserting against the wrong wiring.
		$this->bridge->init_dm_gates();
		$this->bridge->init();
		$this->sender_id    = self::factory()->user->create();
		$this->recipient_id = self::factory()->user->create();
		// The suite runs in random order: reset the stub's static so one
		// media_max_bytes test's configured size cannot leak into the next.
		if ( class_exists( StubSettingsHelper::class, false ) ) {
			StubSettingsHelper::$max_upload_size = 104857600;
		}
	}

	public function test_buddynext_active_filter_returns_true(): void {
		$result = apply_filters( 'mvs_buddynext_active', false );

		$this->assertTrue( $result );
	}

	/**
	 * The Features toggle must not be able to un-gate DM.
	 *
	 * BuddyNext's /messages/ hub reaches the engine through MessagesData ->
	 * MediaClient -> the engine's own container, never through this bridge. So
	 * when an owner switches Platform -> Features -> WPMediaVerse off, messaging
	 * carries on: the hub renders, shell-nav still emits the item, and the store
	 * still posts to mvs/v1. Wiring check_block() behind that toggle therefore
	 * disabled the check and not the messaging — a member who had blocked someone
	 * kept receiving their DMs while the Block control went on claiming otherwise.
	 *
	 * This asserts the gates hold with the display half never initialised.
	 */
	public function test_dm_gates_hold_when_the_integration_display_is_toggled_off(): void {
		// A bridge whose display half is never wired — i.e. init() is not called,
		// exactly as Plugin::init() leaves it when the Features toggle is off.
		$display_off = new WPMediaVerseBridge();
		$display_off->init_dm_gates();

		$this->assertNotFalse(
			has_filter( 'mvs_can_send_message', array( $display_off, 'check_block' ) ),
			'bn_blocks must gate DM with the integration display off; BuddyNext still serves /messages/.'
		);
		$this->assertNotFalse(
			has_filter( 'mvs_message_content_check', array( $display_off, 'moderate_dm_content' ) ),
			'DM auto-moderation must survive the display toggle.'
		);
	}

	/**
	 * A follow BuddyNext decides is never approved by the bridge: a refusal
	 * already made upstream stays refused, and a private account's follow turns
	 * into a pending request so MediaVerse records nothing.
	 */
	public function test_can_follow_defers_to_buddynext(): void {
		$target   = self::factory()->user->create();
		$follower = self::factory()->user->create();

		$this->assertFalse( $this->bridge->can_follow( false, $follower, $target ) );

		update_user_meta( $target, \BuddyNext\SocialGraph\FollowService::PRIVATE_META, 1 );
		// A request is reported as pending (WPMediaVerse answers "follow requested"), never as a refusal.
		$this->assertSame( 'pending', $this->bridge->can_follow( true, $follower, $target ) );
		$this->assertSame( 'pending', $this->bridge->can_follow( true, $follower, $target ), 'Asking again still reads as pending.' );

		// The first try left a pending request; a different member follows the
		// same account once it is public again.
		delete_user_meta( $target, \BuddyNext\SocialGraph\FollowService::PRIVATE_META );
		$this->assertTrue( $this->bridge->can_follow( true, self::factory()->user->create(), $target ) );
	}

	/**
	 * MediaVerse's profile button asks whether a request is waiting, so it reads Requested after a reload.
	 */
	public function test_a_waiting_follow_request_is_reported_to_mediaverse(): void {
		$target   = self::factory()->user->create();
		$follower = self::factory()->user->create();

		$this->assertFalse( $this->bridge->follow_is_requested( false, $follower, $target ), 'Nothing waiting.' );
		$this->assertTrue( (bool) apply_filters( 'mvs_follow_is_requested', true, $follower, $target ), 'The earlier answer stands.' );

		update_user_meta( $target, \BuddyNext\SocialGraph\FollowService::PRIVATE_META, 1 );
		$this->bridge->can_follow( true, $follower, $target ); // A follow of a private account becomes a request.

		$this->assertTrue( $this->bridge->follow_is_requested( false, $follower, $target ), 'The pending request is reported.' );
		$this->assertTrue( (bool) apply_filters( 'mvs_follow_is_requested', false, $follower, $target ), 'The bridge answers the filter.' );
		$this->assertFalse( $this->bridge->follow_is_requested( false, self::factory()->user->create(), $target ), 'Only the member who asked.' );
	}

	/**
	 * Cancelling a private account's request from a MediaVerse client removes the pending request.
	 */
	public function test_mediaverse_unfollow_withdraws_a_pending_request(): void {
		$target   = self::factory()->user->create();
		$follower = self::factory()->user->create();
		$bn       = new \BuddyNext\SocialGraph\FollowService();

		update_user_meta( $target, \BuddyNext\SocialGraph\FollowService::PRIVATE_META, 1 );
		$bn->follow( $follower, $target );
		$this->assertTrue( $bn->has_pending_request( $follower, $target ) );

		$mirrored = 0;
		$count    = static function () use ( &$mirrored ): void {
			++$mirrored;
		};
		add_action( 'mvs_user_unfollowed', $count );

		$this->bridge->withdraw_pending_follow( $follower, $target );

		remove_action( 'mvs_user_unfollowed', $count );
		$this->assertFalse( $bn->has_pending_request( $follower, $target ), 'The request is gone, so the owner can no longer approve it.' );
		$this->assertSame( 0, $mirrored, 'Nothing bounces back into MediaVerse.' );

		// Nothing pending: nothing happens.
		$this->bridge->withdraw_pending_follow( $follower, $target );
		$this->assertFalse( $bn->has_pending_request( $follower, $target ) );
	}

	/**
	 * A media report becomes a row in the BuddyNext queue; a MediaVerse-only reason
	 * folds into the nearest BuddyNext one and keeps its name in the note; a member
	 * who does not exist and a photo comment add no row.
	 */
	public function test_media_report_lands_in_the_buddynext_queue(): void {
		add_filter( 'buddynext_report_target_hidden', '__return_false', 20 ); // The stand-in MediaVerse cannot say who sees what.
		global $wpdb;
		$reporter = self::factory()->user->create();
		$exists   = static fn( $found, $type, $id ) => 'media' === $type && 9002 === $id ? true : $found;
		add_filter( 'buddynext_object_exists', $exists, 20, 3 );

		$this->bridge->queue_media_report( 1, $reporter, 'user', 9002, 'spam' );
		$this->bridge->queue_media_report( 1, $reporter, 'comment', 9002, 'spam' );
		$this->assertSame( 0, (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}bn_reports WHERE reporter_id = %d", $reporter ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		$this->bridge->queue_media_report( 1, $reporter, 'media', 9002, 'violence', 'Look at the second photo.' );
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT object_type, object_id, reason, notes FROM {$wpdb->prefix}bn_reports WHERE reporter_id = %d", $reporter ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		remove_filter( 'buddynext_object_exists', $exists, 20 );

		$this->assertSame( 'media', $row['object_type'] );
		$this->assertSame( '9002', $row['object_id'] );
		$this->assertSame( 'inappropriate', $row['reason'] );
		$this->assertStringContainsStringIgnoringCase( 'violence', $row['notes'] );
		$this->assertStringContainsString( 'Look at the second photo.', $row['notes'] );
	}

	/**
	 * A report closed on the MediaVerse side closes the BuddyNext row on the same
	 * target, and an unrelated target is left alone.
	 */
	public function test_closing_a_media_report_in_mediaverse_closes_the_buddynext_row(): void {
		add_filter( 'buddynext_report_target_hidden', '__return_false', 20 ); // The stand-in MediaVerse cannot say who sees what.
		global $wpdb;
		$reporter = self::factory()->user->create();
		$mod      = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $mod );
		$exists = static fn( $found, $type, $id ) => 'media' === $type && 9003 === $id ? true : $found;
		add_filter( 'buddynext_object_exists', $exists, 20, 3 );

		$this->bridge->queue_media_report( 1, $reporter, 'media', 9003, 'spam' );
		$status = fn() => $wpdb->get_var( "SELECT status FROM {$wpdb->prefix}bn_reports WHERE object_type = 'media' AND object_id = 9003" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertSame( 'pending', $status() );

		$this->bridge->close_bn_media_report( 1, $reporter, 'resolved', 'user', 9003 );
		$this->assertSame( 'pending', $status(), 'Another kind of report is not ours to close.' );

		$this->bridge->close_bn_media_report( 1, $reporter, 'dismissed', 'media', 9003 );
		remove_filter( 'buddynext_object_exists', $exists, 20 );
		$this->assertSame( 'dismissed', $status() );
	}

	/**
	 * Photos on a deleted space's drive are trashed with it; documents and other
	 * spaces' media are left alone.
	 */
	public function test_deleting_a_space_trashes_its_drive_media(): void {
		global $wpdb;
		if ( ! \BuddyNext\Media\MediaClient::available() || ! is_object( \BuddyNext\Media\MediaClient::repo() ) || ! method_exists( \BuddyNext\Media\MediaClient::repo(), 'space_drive_media_ids' ) ) {
			$this->markTestSkipped( 'Needs MediaVerse 2.6.5.' );
		}
		$table = $wpdb->prefix . 'mvs_media_index';
		$row   = array(
			'post_author' => 1,
			'media_type'  => 'image',
			'status'      => 'publish',
			'drive_type'  => 'space',
			'drive_id'    => 777001,
		);
		// MediaVerse keys the index on a unique slug, so each row needs its own.
		$wpdb->insert( $table, array_merge( $row, array( 'slug' => 'drive-mine' ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$mine = (int) $wpdb->insert_id;
		$wpdb->insert( $table, array_merge( $row, array( 'drive_id' => 777002, 'slug' => 'drive-other' ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$other = (int) $wpdb->insert_id;
		$wpdb->insert( $table, array_merge( $row, array( 'media_type' => 'document', 'slug' => 'drive-doc' ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$doc = (int) $wpdb->insert_id;
		$this->assertNotContains( 0, array( $mine, $other, $doc ), 'Every fixture row was written.' );

		$this->bridge->trash_space_drive_media( 777001 );

		$status = fn( $id ) => $wpdb->get_var( $wpdb->prepare( "SELECT status FROM {$table} WHERE media_id = %d", $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertSame( 'trash', $status( $mine ) );
		$this->assertSame( 'publish', $status( $other ), 'Another space drive is untouched.' );
		$this->assertSame( 'publish', $status( $doc ), 'Documents are the document engine\'s to clear.' );
	}

	/**
	 * A drive whose first 250 items cannot be trashed still has every other item
	 * trashed: each run starts after the last id it saw, and the chain ends with
	 * the drive. Stubbed repository (the MediaVerse contract with $after_id).
	 */
	public function test_untrashable_media_do_not_stop_the_space_drive_chain(): void {
		$repo = new class() {
			/** @var array<int,string> */
			public array $status = array();
			public function space_drive_media_ids( int $space_id, int $limit = 100, int $after_id = 0 ): array {
				unset( $space_id );
				$out = array();
				foreach ( $this->status as $id => $st ) {
					if ( 'publish' === $st && $id > $after_id ) {
						$out[] = $id;
					}
					if ( count( $out ) >= $limit ) {
						break;
					}
				}
				return $out;
			}
			public function get( int $id, string $field ): string {
				unset( $field );
				return $this->status[ $id ];
			}
			public function trash( int $id ): bool {
				if ( $id <= 250 ) {
					return false;
				}
				$this->status[ $id ] = 'trash';
				return true;
			}
		};
		for ( $id = 1; $id <= 450; $id++ ) {
			$repo->status[ $id ] = 'publish';
		}
		$seam = static fn( $svc, $key ) => 'media_repository' === $key ? $repo : $svc;
		add_filter( 'buddynext_media_service', $seam, 10, 2 );
		as_unschedule_all_actions( WPMediaVerseBridge::DRIVE_MEDIA_HOOK );

		$this->bridge->trash_space_drive_media( 777003 );
		for ( $run = 0; $run < 10; $run++ ) {
			$next = as_get_scheduled_actions( array( 'hook' => WPMediaVerseBridge::DRIVE_MEDIA_HOOK, 'status' => 'pending', 'per_page' => 5 ) );
			if ( array() === $next ) {
				break;
			}
			$action = reset( $next );
			as_unschedule_all_actions( WPMediaVerseBridge::DRIVE_MEDIA_HOOK );
			$this->bridge->trash_space_drive_media( ...$action->get_args() );
		}
		remove_filter( 'buddynext_media_service', $seam, 10 );

		$left = array_keys( array_filter( $repo->status, static fn( $st ) => 'publish' === $st ) );
		$this->assertSame( range( 1, 250 ), $left, 'Every trashable item is trashed; the blocked 250 are left.' );
		$this->assertLessThan( 10, $run, 'The chain ends with the drive.' );
	}

	/**
	 * The same walk against MediaVerse's real repository query (its cursor read):
	 * 450 items on a space drive, the first 250 refused by trash(), every other
	 * item trashed. Only trash() is wrapped, to refuse the blocked ids.
	 */
	public function test_untrashable_media_walk_uses_the_real_mediaverse_cursor(): void {
		global $wpdb;
		$real = \BuddyNext\Media\MediaClient::available() ? \BuddyNext\Media\MediaClient::repo() : null;
		if ( ! is_object( $real ) || ! method_exists( $real, 'space_drive_media_ids' ) || 3 > ( new \ReflectionMethod( $real, 'space_drive_media_ids' ) )->getNumberOfParameters() ) {
			$this->markTestSkipped( 'Needs MediaVerse 2.6.5 with the $after_id cursor.' );
		}
		$table = $wpdb->prefix . 'mvs_media_index';
		$ids   = array();
		for ( $i = 0; $i < 450; $i++ ) {
			$wpdb->insert( $table, array( 'post_author' => 1, 'media_type' => 'image', 'status' => 'publish', 'drive_type' => 'space', 'drive_id' => 777004, 'slug' => 'drive-walk-' . $i ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$ids[] = (int) $wpdb->insert_id;
		}
		$blocked = array_flip( array_slice( $ids, 0, 250 ) );
		$repo    = new class( $real, $blocked ) {
			/**
			 * @param object         $real    MediaVerse repository.
			 * @param array<int,int> $blocked Ids trash() refuses.
			 */
			public function __construct( private object $real, private array $blocked ) {}
			public function space_drive_media_ids( int $space_id, int $limit = 100, int $after_id = 0 ): array {
				return $this->real->space_drive_media_ids( $space_id, $limit, $after_id );
			}
			public function get( int $id, string $field ): string {
				return (string) $this->real->get( $id, $field );
			}
			public function trash( int $id ): bool {
				return isset( $this->blocked[ $id ] ) ? false : (bool) $this->real->trash( $id );
			}
		};
		$seam = static fn( $svc, $key ) => 'media_repository' === $key ? $repo : $svc;
		add_filter( 'buddynext_media_service', $seam, 10, 2 );
		as_unschedule_all_actions( WPMediaVerseBridge::DRIVE_MEDIA_HOOK );

		$this->bridge->trash_space_drive_media( 777004 );
		for ( $run = 0; $run < 10; $run++ ) {
			$next = as_get_scheduled_actions( array( 'hook' => WPMediaVerseBridge::DRIVE_MEDIA_HOOK, 'status' => 'pending', 'per_page' => 5 ) );
			if ( array() === $next ) {
				break;
			}
			$action = reset( $next );
			as_unschedule_all_actions( WPMediaVerseBridge::DRIVE_MEDIA_HOOK );
			$this->bridge->trash_space_drive_media( ...$action->get_args() );
		}
		remove_filter( 'buddynext_media_service', $seam, 10 );

		$left = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT media_id FROM {$table} WHERE drive_id = %d AND status = 'publish' ORDER BY media_id", 777004 ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertSame( array_slice( $ids, 0, 250 ), $left, 'Every trashable item is trashed; the blocked 250 are left.' );
		$this->assertLessThan( 10, $run, 'The chain ends with the drive.' );
	}

	/**
	 * BuddyNext's read rule closes media both ways across a block and hides either
	 * side from the other's lists; a shadow-banned author's media is closed to
	 * guests and members too (1.3.1).
	 */
	public function test_bn_block_refuses_media_and_hides_lists(): void {
		$blocker = self::factory()->user->create();
		$blocked = self::factory()->user->create();
		$other   = self::factory()->user->create();
		$args    = array( 'author_id' => $blocker );

		$this->assertFalse( $this->bridge->bn_block_refuses_media( false, 1, $blocked, $args ) );

		buddynext_service( 'blocks' )->block( $blocker, $blocked );

		$this->assertTrue( $this->bridge->bn_block_refuses_media( false, 1, $blocked, $args ) );
		$this->assertFalse( $this->bridge->bn_block_refuses_media( false, 1, $other, $args ) );
		$this->assertTrue( $this->bridge->bn_block_refuses_media( false, 1, $blocker, array( 'author_id' => $blocked ) ) );
		$this->assertTrue( $this->bridge->bn_block_refuses_media( true, 1, $other, $args ) );

		$this->assertSame( array( $blocked ), $this->bridge->bn_blocked_ids( array(), $blocker ) );
		$this->assertSame( array( $blocker ), $this->bridge->bn_blocked_ids( array(), $blocked ) );
		$this->assertSame( array(), $this->bridge->bn_blocked_ids( array(), $other ) );

		update_user_meta( $other, 'bn_shadow_banned', '1' );
		$this->assertTrue( $this->bridge->bn_block_refuses_media( false, 1, 0, array( 'author_id' => $other ) ) );
		$this->assertTrue( $this->bridge->bn_block_refuses_media( false, 1, $blocker, array( 'author_id' => $other ) ) );
		$this->assertFalse( $this->bridge->bn_block_refuses_media( false, 1, $other, array( 'author_id' => $other ) ) );
		$this->assertContains( $other, $this->bridge->bn_blocked_ids( array(), 0 ) );
	}

	/**
	 * Prove the gate actually refuses, not merely that a filter is attached.
	 *
	 * Attachment alone is a weak assertion — it would still pass if check_block()
	 * were gutted to `return $allowed`. This drives a real block all the way
	 * through the display-off wiring, and pins the regression the Features toggle
	 * used to cause: engine default allows, so only the gate can produce false.
	 */
	public function test_display_off_bridge_still_refuses_a_blocked_sender(): void {
		global $wpdb;

		// Recipient has blocked sender.
		$wpdb->insert(
			$wpdb->prefix . 'bn_blocks',
			array(
				'blocker_id' => $this->recipient_id,
				'blocked_id' => $this->sender_id,
			),
			array( '%d', '%d' )
		);

		// The un-gated engine default: without BuddyNext's filter, the send is
		// allowed. That is precisely what the site was left with when the owner
		// switched the integration display off, and it is what makes the
		// assertion below meaningful rather than vacuous.
		$this->assertTrue(
			apply_filters( 'mvs_can_send_message_unbridged', true, $this->sender_id, $this->recipient_id ),
			'Fixture check: an unhooked filter must pass the engine default through.'
		);

		$result = apply_filters( 'mvs_can_send_message', true, $this->sender_id, $this->recipient_id );

		$this->assertFalse(
			$result,
			'A blocked sender must still be refused when only init_dm_gates() has run.'
		);
	}

	public function test_can_send_message_allows_when_not_blocked(): void {
		$result = apply_filters( 'mvs_can_send_message', true, $this->sender_id, $this->recipient_id );

		$this->assertTrue( $result );
	}

	public function test_can_send_message_blocks_when_recipient_blocked_sender(): void {
		global $wpdb;

		// Recipient has blocked sender.
		$wpdb->insert(
			$wpdb->prefix . 'bn_blocks',
			array(
				'blocker_id' => $this->recipient_id,
				'blocked_id' => $this->sender_id,
			),
			array( '%d', '%d' )
		);

		$result = apply_filters( 'mvs_can_send_message', true, $this->sender_id, $this->recipient_id );

		$this->assertFalse( $result );
	}

	public function test_can_send_message_does_not_affect_unrelated_pair(): void {
		global $wpdb;

		$third_user = self::factory()->user->create();

		// Block an unrelated pair — should not affect sender/recipient.
		$wpdb->insert(
			$wpdb->prefix . 'bn_blocks',
			array(
				'blocker_id' => $third_user,
				'blocked_id' => $this->sender_id,
			),
			array( '%d', '%d' )
		);

		$result = apply_filters( 'mvs_can_send_message', true, $this->sender_id, $this->recipient_id );

		$this->assertTrue( $result );
	}

	public function test_message_sent_creates_notification(): void {
		global $wpdb;

		do_action( 'mvs_message_sent', 1, 10, $this->sender_id, array( $this->recipient_id ) );

		$count = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->prefix}bn_notifications
				 WHERE recipient_id = %d AND type = 'bn.new_message'",
				$this->recipient_id
			)
		);

		$this->assertGreaterThan( 0, $count );
	}

	public function test_message_sent_skips_notification_for_sender(): void {
		global $wpdb;

		// Sender should not receive a notification about their own message.
		do_action( 'mvs_message_sent', 1, 10, $this->sender_id, array( $this->sender_id ) );

		$count = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->prefix}bn_notifications
				 WHERE recipient_id = %d AND type = 'bn.new_message'",
				$this->sender_id
			)
		);

		$this->assertSame( 0, $count );
	}

	public function test_media_delete_withdraws_the_feed_card(): void {
		global $wpdb;
		$url = home_url( '/media/my-clip/' );

		// A media card as on_media_uploaded would publish it (non-photo media).
		\BuddyNext\Feed\IntegrationActivity::publish( $this->sender_id, 'shared a video', $url, '', 'media', '' );
		$before = (int) $wpdb->get_var(
			$wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}bn_posts WHERE type = 'media' AND link_url = %s", $url )
		);
		$this->assertSame( 1, $before, 'the media card is published' );

		// Source media deleted → mvs_media_deleted carries the pre-delete permalink.
		do_action( 'mvs_media_deleted', 55, $this->sender_id, $url );

		$after = (int) $wpdb->get_var(
			$wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}bn_posts WHERE type = 'media' AND link_url = %s", $url )
		);
		$this->assertSame( 0, $after, 'the card is withdrawn with its source' );
	}

	/**
	 * A composer document card is withdrawn with its trashed document and comes
	 * back, the same card, when the document is restored.
	 *
	 * @return void
	 */
	public function test_document_card_follows_trash_and_restore(): void {
		global $wpdb;
		\BuddyNext\Feed\IntegrationActivity::publish( $this->sender_id, 'shared a file', home_url( '/files/q3-report/' ), 'Q3', 'document', '', 0, array( 'doc_id' => 77 ) );
		$card   = ( new \BuddyNext\Feed\PostService() )->get_id_by_link( 'document', home_url( '/files/q3-report/' ) );
		$status = static fn() => (string) $wpdb->get_var( $wpdb->prepare( "SELECT status FROM {$wpdb->prefix}bn_posts WHERE id = %d", $card ) );
		$this->assertSame( 'published', $status() );

		$this->bridge->on_media_trashed( 77, $this->sender_id, '' );
		$this->assertSame( 'draft', $status(), 'a trashed document withdraws its card' );

		$this->bridge->on_media_restored( 77, 0, '' );
		$this->assertSame( 'published', $status(), 'restore brings back the same card' );
	}

	/**
	 * MediaVerse 2.8.2+ is told which types BuddyNext shows in its bell; it still pushes them to its own app.
	 *
	 * @return void
	 */
	public function test_mediaverse_2_8_2_keeps_the_push_for_types_buddynext_shows(): void {
		$types = $this->bridge->host_owned_mvs_types( array( 'other_host_type' ) );
		foreach ( array( 'new_follower', 'media_comment', 'media_favorite', 'new_message', 'other_host_type' ) as $type ) {
			$this->assertContains( $type, $types, $type );
		}
		$this->assertNotContains( 'media_reaction', $types );
	}

	/**
	 * The follow, media comment, favorite and DM types belong to MediaVerse for the push; other types do not.
	 *
	 * @return void
	 */
	public function test_mediaverse_events_are_named_for_the_push_check(): void {
		foreach ( array( 'bn.new_message', 'bn.new_follower', 'bn.media_commented', 'bn.media_favorited' ) as $type ) {
			$this->assertSame( 'mediaverse', $this->bridge->product_of_type( '', $type ), $type );
		}
		$this->assertSame( '', $this->bridge->product_of_type( '', 'bn.post_commented' ) );
	}

	/**
	 * An older WPMediaVerse skips the notifications BuddyNext sends itself, and keeps its
	 * own reactions and mentions.
	 *
	 * @return void
	 */
	public function test_mediaverse_skips_notifications_buddynext_sends(): void {
		foreach ( array( 'new_follower', 'media_comment', 'media_favorite', 'new_message' ) as $type ) {
			$this->assertFalse( $this->bridge->skip_duplicate_mvs_notification( true, 1, $type ), $type );
		}
		foreach ( array( 'media_reaction', 'media_mention' ) as $type ) {
			$this->assertTrue( $this->bridge->skip_duplicate_mvs_notification( true, 1, $type ), $type );
		}
	}

	public function test_media_delete_without_permalink_is_a_noop(): void {
		// A legacy 2-arg dispatch (no permalink) must not throw or wipe anything.
		$this->bridge->on_media_deleted( 55, $this->sender_id, '' );
		$this->assertTrue( true );
	}

	/**
	 * A bridge media card renders through the typed seam, not the photo grid.
	 *
	 * `media` shared the 'photo' branch of post-body.php until 1.1.6, which is
	 * wrong in a way only the bridge's cards expose: a NATIVE photo post owns its
	 * files and carries media_ids, while a bridge `media` card owns nothing — the
	 * file is in the engine and the card holds a link. The grid drew nothing and
	 * the card rendered as its verb alone, "shared a video" (Basecamp 10242691205).
	 *
	 * This asserts the seam is wired. The template half — that `media` is no
	 * longer caught by the photo branch — is what makes the filter reachable, and
	 * is covered by the render assertion below.
	 *
	 * @return void
	 */
	public function test_media_registers_the_typed_card_seam(): void {
		$this->assertNotFalse(
			has_filter( 'buddynext_render_post_body_media' ),
			'The bridge must answer the typed-card seam, as every other bridge does.'
		);
	}

	/**
	 * The card carries the upload's title and links to it.
	 *
	 * Both were published as '' before, so the renderer fell back to printing the
	 * verb as the headline and the card read "Media / shared a video".
	 *
	 * @return void
	 */
	public function test_media_card_renders_title_and_link(): void {
		$html = (string) apply_filters(
			'buddynext_render_post_body_media',
			'',
			array(
				'bn_post_type' => 'media',
				'post_content' => 'shared a video',
				'link_preview' => array(
					'url'   => 'https://example.test/media/walkthrough/',
					'title' => 'Quarterly product walkthrough',
				),
			)
		);

		$this->assertStringContainsString( 'bn-post-card__bridge-card--media', $html );
		$this->assertStringContainsString( 'Quarterly product walkthrough', $html );
		$this->assertStringContainsString( 'https://example.test/media/walkthrough/', $html );
	}

	/**
	 * No link, no card — the body falls back to plain text rather than vanishing.
	 *
	 * @return void
	 */
	public function test_media_card_without_a_link_declines(): void {
		$html = (string) apply_filters(
			'buddynext_render_post_body_media',
			'',
			array(
				'bn_post_type' => 'media',
				'post_content' => 'shared a video',
				'link_preview' => array(),
			)
		);

		$this->assertSame( '', $html );
	}

	/**
	 * The Media feed switch stops automatic upload cards. A document post is one a
	 * member wrote, so it still draws its card (here the unavailable line, as no
	 * document engine runs under test) rather than an empty body.
	 *
	 * @return void
	 */
	public function test_media_feed_off_keeps_a_members_document_card(): void {
		update_option( 'buddynext_integration_media_feed', '0' );
		$html = ( new WPMediaVerseBridge() )->render_document_card( '', array( 'link_meta' => array( 'doc_id' => 7 ) ) );
		delete_option( 'buddynext_integration_media_feed' );

		$this->assertStringContainsString( 'bn-post-card__bridge-card--document', $html );
	}

	/**
	 * When MVS's configured max is BELOW the server ceiling, that lower number
	 * wins — it is what MVS will actually accept.
	 *
	 * @return void
	 */
	/**
	 * Set MediaVerse's configured upload limit: its real option when the plugin is loaded, else the stand-in.
	 *
	 * @param int $bytes Limit in bytes.
	 * @return void
	 */
	private function set_mediaverse_max( int $bytes ): void {
		if ( class_exists( StubSettingsHelper::class, false ) ) {
			StubSettingsHelper::$max_upload_size = $bytes;
			return;
		}
		update_option( 'mvs_max_upload_size', $bytes );
	}

	public function test_media_max_bytes_uses_mediaverses_setting_when_it_is_the_lower_number(): void {
		remove_all_filters( 'buddynext_media_max_bytes' );
		// Below the REAL server ceiling, whatever this runner's php.ini sets it to
		// (a bare PHP CLI often defaults upload_max_filesize to 2M) — the point is
		// the lower of the two numbers, not a specific absolute size.
		$configured                          = (int) max( 1, intdiv( wp_max_upload_size(), 2 ) );
		$this->set_mediaverse_max( $configured );

		$this->assertSame( $configured, WPMediaVerseBridge::media_max_bytes() );
	}

	/**
	 * The bug this card reported, inverted: an owner who raises MVS's setting
	 * PAST the server's real upload_max_filesize/post_max_size must not have the
	 * composer advertise a size the server will refuse — the server ceiling wins.
	 *
	 * @return void
	 */
	public function test_media_max_bytes_clamps_to_server_ceiling_when_mediaverse_is_set_higher(): void {
		remove_all_filters( 'buddynext_media_max_bytes' );
		$this->set_mediaverse_max( wp_max_upload_size() + ( 50 * MB_IN_BYTES ) );

		$this->assertSame( wp_max_upload_size(), WPMediaVerseBridge::media_max_bytes() );
	}

	/**
	 * buddynext_media_max_bytes is the one extension seam — a site can still cap
	 * it further than either number.
	 *
	 * @return void
	 */
	public function test_media_max_bytes_honors_the_developer_filter(): void {
		$this->set_mediaverse_max( wp_max_upload_size() );
		add_filter(
			'buddynext_media_max_bytes',
			static function () {
				return 2 * MB_IN_BYTES;
			}
		);

		$this->assertSame( 2 * MB_IN_BYTES, WPMediaVerseBridge::media_max_bytes() );

		remove_all_filters( 'buddynext_media_max_bytes' );
	}

	/**
	 * The whole-MB value the upload contexts receive rounds DOWN: a 2.6 MB
	 * ceiling offered as 3 MB would let the client accept a file the server
	 * then refuses after the whole upload.
	 *
	 * @return void
	 */
	public function test_media_max_mb_rounds_down(): void {
		add_filter(
			'buddynext_media_max_bytes',
			static function () {
				return (int) ( 2.6 * MB_IN_BYTES );
			}
		);

		$this->assertSame( 2, WPMediaVerseBridge::media_max_mb() );

		remove_all_filters( 'buddynext_media_max_bytes' );
	}

	/**
	 * A block closes a direct message thread for both people, and unblocking
	 * reopens it for both. It used to stop only the blocked person.
	 */
	public function test_a_block_stops_messages_in_both_directions(): void {
		\BuddyNext\Core\Installer::run();
		$blocker = self::factory()->user->create();
		$blocked = self::factory()->user->create();
		$other   = self::factory()->user->create();
		$admin   = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$bridge  = new WPMediaVerseBridge();
		$blocks  = buddynext_service( 'blocks' );

		$this->assertTrue( $bridge->check_block( true, $blocker, $blocked ), 'No block yet.' );

		$blocks->block( $blocker, $blocked );
		$this->assertFalse( $bridge->check_block( true, $blocked, $blocker ), 'The blocked person cannot write.' );
		$this->assertFalse( $bridge->check_block( true, $blocker, $blocked ), 'Neither can the one who blocked.' );
		$this->assertTrue( $bridge->check_block( true, $blocker, $other ), 'Other threads are untouched.' );
		$this->assertTrue( $bridge->check_block( true, $admin, $blocker ), 'Site staff can still reach a member.' );
		$this->assertFalse( $bridge->check_block( false, $blocker, $other ), 'An earlier refusal stands.' );

		$blocks->unblock( $blocker, $blocked );
		$this->assertTrue( $bridge->check_block( true, $blocker, $blocked ) );
		$this->assertTrue( $bridge->check_block( true, $blocked, $blocker ) );
	}

	/**
	 * What the privacy sync stores for a file, from what it holds and what its
	 * post asks: never wider than it was, never handed to a different crowd.
	 *
	 * @return void
	 */
	public function test_settle_level_never_widens_and_never_swaps_crowds(): void {
		$cases = array(
			// current, target, expected ('' = leave alone).
			array( 'public', 'followers', 'followers' ),
			array( 'members', 'space', 'space' ),
			array( 'public', 'private', 'private' ),
			array( '', 'followers', 'followers' ),
			array( 'members', 'public', '' ),
			array( 'followers', 'public', '' ),
			array( 'private', 'followers', '' ),
			array( 'custom', 'space', '' ),
			array( 'followers', 'followers', '' ),
			array( 'friends', 'followers', 'private' ),
			array( 'followers', 'friends', 'private' ),
			array( 'followers', 'space', 'private' ),
			array( 'space', 'friends', 'private' ),
			array( 'public', 'banana', 'private' ),
			array( 'followers', 'banana', 'private' ),
			array( 'private', 'banana', '' ),
		);
		foreach ( $cases as $case ) {
			$this->assertSame( $case[2], WPMediaVerseBridge::settle_level( $case[0], $case[1] ), "{$case[0]} -> {$case[1]}" );
		}
	}

	/**
	 * The floating chat's "full inbox" opens BuddyNext Messages.
	 *
	 * @return void
	 */
	public function test_the_chat_inbox_link_opens_buddynext_messages(): void {
		$this->assertSame(
			\BuddyNext\Core\PageRouter::messages_url(),
			$this->bridge->chat_inbox_url( 'http://example.org/mvs-messages/' )
		);
	}

	/**
	 * No floating chat on BuddyNext Messages; every other page keeps MediaVerse's answer.
	 *
	 * @return void
	 */
	public function test_the_chat_stays_off_the_messages_and_sign_in_pages_only(): void {
		set_query_var( 'bn_hub', 'messages' );
		$this->assertFalse( $this->bridge->hide_chat_on_messages_page( true ), 'The chat showed on BuddyNext Messages.' );

		set_query_var( 'bn_hub', 'auth' );
		$this->assertFalse( $this->bridge->hide_chat_on_messages_page( true ), 'The chat showed around the question to connect an app.' );

		set_query_var( 'bn_hub', 'feed' );
		$this->assertTrue( $this->bridge->hide_chat_on_messages_page( true ) );
		$this->assertFalse( $this->bridge->hide_chat_on_messages_page( false ), 'A page MediaVerse hides the chat on must stay hidden.' );

		set_query_var( 'bn_hub', '' );
		$this->assertTrue( $this->bridge->hide_chat_on_messages_page( true ), 'A page BuddyNext does not own lost the chat.' );
	}
}

// The "WPMediaVerse absent" fallback of media_max_bytes() is deliberately not
// tested in this file: this stub is aliased to WPMediaVerse's SettingsHelper as
// soon as the file loads, so that branch cannot be reached in-process. A test
// that claimed to cover it only compared the runner's upload_max_filesize with
// the stub's 100 MB default, and failed on any machine allowing more.
if ( ! class_exists( '\WPMediaVerse\Core\SettingsHelper' ) ) {
	/**
	 * Minimal stand-in for WPMediaVerse's real SettingsHelper so
	 * WPMediaVerseBridge::media_max_bytes() can be tested without the whole
	 * WPMediaVerse plugin loaded. Only the one method the bridge calls.
	 */
	class StubSettingsHelper {
		/** @var int */
		public static int $max_upload_size = 104857600;

		public static function get_max_upload_size( int $user_id = 0 ): int {
			return self::$max_upload_size;
		}
	}
	class_alias( StubSettingsHelper::class, '\WPMediaVerse\Core\SettingsHelper' );
}
