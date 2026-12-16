<?php
/**
 * Deleting a parent space tells each sub-space owner where their space went.
 *
 * @package BuddyNext\Tests\Notifications
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Notifications;

use BuddyNext\Core\Installer;
use WP_UnitTestCase;

/**
 * @covers \BuddyNext\Notifications\NotificationListener::on_subspaces_rehomed
 */
class SubspaceRehomedNotificationTest extends WP_UnitTestCase {

	private const TYPE = 'bn.space_parent_deleted';

	/**
	 * Email payloads handed to the notification hook, by recipient.
	 *
	 * @var array<int,array<string,mixed>>
	 */
	private array $emailed = array();

	public function set_up(): void {
		parent::set_up();
		Installer::run();
		update_option( 'buddynext_space_allow_sub', '1' );
		update_option( 'buddynext_space_max_per_member', 1 );
		add_action( 'buddynext_notification_created', array( $this, 'capture' ), 10, 3 );
	}

	public function tear_down(): void {
		remove_action( 'buddynext_notification_created', array( $this, 'capture' ), 10 );
		parent::tear_down();
	}

	/**
	 * Keep what the email stage receives.
	 *
	 * @param int                 $id        Notification id.
	 * @param int                 $recipient Recipient.
	 * @param array<string,mixed> $data      Payload.
	 * @return void
	 */
	public function capture( int $id, int $recipient, array $data ): void {
		if ( self::TYPE === ( $data['type'] ?? '' ) ) {
			$this->emailed[ $recipient ] = $data;
		}
	}

	/**
	 * Rows of the new type for a member.
	 *
	 * @param int $user_id Member.
	 * @return array<int,array<string,mixed>>
	 */
	private function rows_for( int $user_id ): array {
		global $wpdb;
		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}bn_notifications WHERE recipient_id = %d AND type = %s", $user_id, self::TYPE ), ARRAY_A );
	}

	/**
	 * A sub-space under the parent, owned by someone else.
	 *
	 * @param int    $parent Parent space.
	 * @param int    $by     Creator (the parent's owner).
	 * @param int    $owner  Owner to hand it to.
	 * @param string $name   Name.
	 * @return int
	 */
	private function sub( int $parent, int $by, int $owner, string $name ): int {
		global $wpdb;
		$id = (int) buddynext_service( 'spaces' )->create( $by, array( 'name' => $name, 'slug' => sanitize_title( $name ) . '-' . strtolower( wp_generate_password( 5, false ) ), 'parent_id' => $parent ) );
		$wpdb->update( $wpdb->prefix . 'bn_spaces', array( 'owner_id' => $owner ), array( 'id' => $id ) );
		return $id;
	}

	public function test_each_other_owner_gets_one_notice_naming_the_move_and_any_archive(): void {
		$deleter = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$roomy   = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$full    = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$spaces  = buddynext_service( 'spaces' );

		$parent = $spaces->create( $deleter, array( 'name' => 'Parent hub', 'slug' => 'rh-parent' ) );
		$spaces->create( $deleter, array( 'name' => 'Deleter room', 'slug' => 'rh-own', 'parent_id' => $parent ) );
		$this->sub( $parent, $deleter, $roomy, 'Roomy room' );
		$first = $this->sub( $parent, $deleter, $full, 'Full room one' );
		$this->sub( $parent, $deleter, $full, 'Full room two' );
		$spaces->create( $full, array( 'name' => 'Full own', 'slug' => 'rh-full-own' ) );
		wp_cache_flush();

		$this->assertTrue( $spaces->delete( $parent, $deleter ) );

		$this->assertSame( array(), $this->rows_for( $deleter ), 'The person deleting is not told.' );

		$compose = buddynext_service( 'notification_message' );

		$roomy_rows = $this->rows_for( $roomy );
		$this->assertCount( 1, $roomy_rows );
		$message = $compose->compose( $roomy_rows[0] )['message'];
		$this->assertSame( 'The space your sub-space was in has been deleted, so Roomy room is now a top-level space.', $message );
		$this->assertSame( $message, $this->emailed[ $roomy ]['message'] ?? '', 'The email says the same as the bell.' );

		$full_rows = $this->rows_for( $full );
		$this->assertCount( 1, $full_rows, 'One notice per owner, not one per sub-space.' );
		$this->assertSame( $first, (int) $full_rows[0]['object_id'] );
		$this->assertSame(
			'The space your sub-spaces were in has been deleted, so Full room one and 1 other sub-space are now top-level spaces. 2 of them were archived because you\'re at your limit; restore them once you\'re under it.',
			$compose->compose( $full_rows[0] )['message']
		);
	}

	public function test_a_single_archived_sub_space_says_so(): void {
		$deleter = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$full    = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$spaces  = buddynext_service( 'spaces' );
		$parent  = $spaces->create( $deleter, array( 'name' => 'Lone hub', 'slug' => 'rh-lone' ) );
		$this->sub( $parent, $deleter, $full, 'Only room' );
		$spaces->create( $full, array( 'name' => 'Already own', 'slug' => 'rh-already' ) );
		wp_cache_flush();

		$this->assertTrue( $spaces->delete( $parent, $deleter ) );

		$rows = $this->rows_for( $full );
		$this->assertCount( 1, $rows );
		$this->assertSame(
			'The space your sub-space was in has been deleted, so Only room is now a top-level space. It was archived because you\'re at your limit; restore it once you\'re under it.',
			buddynext_service( 'notification_message' )->compose( $rows[0] )['message']
		);
	}

	public function test_a_member_who_turned_it_off_is_not_told(): void {
		$deleter = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$owner   = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$spaces  = buddynext_service( 'spaces' );
		$parent  = $spaces->create( $deleter, array( 'name' => 'Quiet hub', 'slug' => 'rh-quiet' ) );
		$this->sub( $parent, $deleter, $owner, 'Quiet room' );
		buddynext_service( 'notification_prefs' )->set_pref( $owner, self::TYPE, array( 'on_site' => false, 'email_freq' => 'off' ) );
		wp_cache_flush();

		$this->assertTrue( $spaces->delete( $parent, $deleter ) );
		$this->assertSame( array(), $this->rows_for( $owner ) );
	}

	public function test_one_of_several_archived_uses_the_singular_archive_line(): void {
		update_option( 'buddynext_space_max_per_member', 2 );
		$deleter = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$owner   = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$spaces  = buddynext_service( 'spaces' );
		$parent  = $spaces->create( $deleter, array( 'name' => 'Pair hub', 'slug' => 'rh-pair' ) );
		$this->sub( $parent, $deleter, $owner, 'Pair room one' );
		$this->sub( $parent, $deleter, $owner, 'Pair room two' );
		$spaces->create( $owner, array( 'name' => 'Pair own', 'slug' => 'rh-pair-own' ) );
		wp_cache_flush();

		$this->assertTrue( $spaces->delete( $parent, $deleter ) );

		$rows = $this->rows_for( $owner );
		$this->assertCount( 1, $rows );
		$this->assertSame(
			'The space your sub-spaces were in has been deleted, so Pair room one and 1 other sub-space are now top-level spaces. 1 of them was archived because you\'re at your limit; restore it once you\'re under it.',
			buddynext_service( 'notification_message' )->compose( $rows[0] )['message']
		);
	}

	/**
	 * Digest frequencies for this notice.
	 *
	 * @return array<string,array{0:string}>
	 */
	public function digest_provider(): array {
		return array(
			'daily'  => array( 'daily' ),
			'weekly' => array( 'weekly' ),
		);
	}

	/**
	 * A member on a daily or weekly digest gets the notice in that digest, not at once.
	 *
	 * @dataProvider digest_provider
	 *
	 * @param string $freq Email frequency.
	 */
	public function test_a_digest_member_gets_it_in_their_digest_not_at_once( string $freq ): void {
		update_option( 'buddynext_digest_frequency', 'weekly' );
		$deleter = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$owner   = self::factory()->user->create(
			array(
				'role'       => 'subscriber',
				'user_email' => 'rehome-digest@example.test',
			)
		);
		buddynext_service( 'notification_prefs' )->set_pref( $owner, self::TYPE, array( 'email_freq' => $freq ) );
		$spaces = buddynext_service( 'spaces' );
		$parent = $spaces->create( $deleter, array( 'name' => 'Digest hub', 'slug' => 'rh-digest' ) );
		$this->sub( $parent, $deleter, $owner, 'Digest room' );
		wp_cache_flush();

		$queued = array();
		$watch  = static function ( $user_id, $type, $data ) use ( &$queued ) {
			$queued[] = array( (int) $user_id, $type, $data['email_freq'] ?? '' );
		};
		add_action( 'buddynext_queue_email_digest', $watch, 10, 3 );
		$mails   = array();
		$capture = static function ( $short, $atts ) use ( &$mails ) {
			$mails[] = (string) $atts['message'];
			return true;
		};
		add_filter( 'pre_wp_mail', $capture, 10, 2 );

		$this->assertTrue( $spaces->delete( $parent, $deleter ) );
		$this->assertSame( array( array( $owner, self::TYPE, $freq ) ), $queued, 'Routed to the digest, not sent at once.' );
		$this->assertSame( array(), $mails );

		$cron = new \BuddyNext\Core\CronService();
		'daily' === $freq ? $cron->handle_daily_digest() : $cron->handle_weekly_digest();

		remove_action( 'buddynext_queue_email_digest', $watch, 10 );
		remove_filter( 'pre_wp_mail', $capture, 10 );
		$this->assertCount( 1, $mails, 'One digest email.' );
		$this->assertStringContainsString( 'so Digest room is now a top-level space.', $mails[0] );
	}
}
