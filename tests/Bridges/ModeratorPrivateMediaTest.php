<?php
/**
 * A site moderator opens a member's private media only when it needs a moderator (card 10638353338).
 *
 * @package BuddyNext\Tests\Bridges
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Bridges;

use BuddyNext\Core\Installer;

/**
 * Runs against the real MediaVerse when it is loaded, like NarrowAuthorLibraryTest's siblings; skipped without it.
 *
 * @covers \BuddyNext\Bridges\WPMediaVerseBridge::grant_media_moderation
 */
class ModeratorPrivateMediaTest extends \WP_UnitTestCase {

	/** @var int */
	private $owner = 0;

	/** @var int */
	private $moderator = 0;

	public function set_up(): void {
		parent::set_up();
		if ( ! class_exists( '\WPMediaVerse\Core\Plugin' ) || ! method_exists( '\WPMediaVerse\Services\PrivacyService', 'staff_sees' ) ) {
			$this->markTestSkipped( 'Needs MediaVerse 2.8.3 or later.' );
		}
		Installer::run();
		$this->owner     = self::factory()->user->create();
		$this->moderator = self::factory()->user->create();
		buddynext_service( 'roles' )->set_role( $this->moderator, 'moderator' );
	}

	private function photo( string $privacy, string $moderation = 'approved' ): int {
		return (int) \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->insert(
			array(
				'title'             => 'Photo',
				'post_author'       => $this->owner,
				'status'            => 'publish',
				'privacy'           => $privacy,
				'moderation_status' => $moderation,
				'media_type'        => 'image',
				'file_type'         => 'image/jpeg',
				'file_path'         => '2026/12/moderator-test.jpg',
			)
		);
	}

	private function opens( int $media_id ): bool {
		$privacy = \WPMediaVerse\Core\Plugin::container()->get( 'privacy' );
		$privacy->flush_cache(); // The report and the moderator's visit are separate requests.
		return $privacy->can_view( $media_id, $this->moderator );
	}

	private function report( string $type, int $id, int $by = 0 ): void {
		global $wpdb;
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prefix . 'bn_reports',
			array(
				'reporter_id' => $by ? $by : $this->owner,
				'object_type' => $type,
				'object_id'   => $id,
				'reason'      => 'other',
				'status'      => 'pending',
			)
		);
		\BuddyNext\Moderation\ModerationService::forget_open_reports(); // As report() does.
	}

	public function test_private_media_stays_closed_until_it_is_reported(): void {
		foreach ( array( 'private', 'custom', 'followers', 'friends', 'space', 'dm' ) as $privacy ) {
			$id = $this->photo( $privacy );
			$this->assertFalse( $this->opens( $id ), "A moderator opened {$privacy} media nobody reported." );
			$this->report( 'media', $id );
			$this->assertTrue( $this->opens( $id ), "Reported {$privacy} media must open for the moderator." );
		}
	}

	public function test_a_moderators_own_report_opens_nothing(): void {
		$id = $this->photo( 'private' );
		$this->report( 'media', $id, $this->moderator );
		$this->assertFalse( $this->opens( $id ) );
	}

	/** The real report door: only what the member can see, and the same answer as a missing item (card 10638332304). */
	public function test_a_member_reports_only_what_they_can_see(): void {
		global $wpdb;
		$service  = buddynext_service( 'moderation' );
		$outsider = self::factory()->user->create();
		foreach ( array( $this->moderator, $outsider ) as $member ) {
			$refused = $service->report( $member, 'media', $this->photo( 'private' ), 'spam' );
			$this->assertWPError( $refused );
			$this->assertSame( 'object_not_found', $refused->get_error_code() );
		}
		$this->assertIsInt( $service->report( $outsider, 'media', $this->photo( 'public' ), 'spam' ) );

		$wpdb->insert( $wpdb->prefix . 'mvs_conversation_participants', array( 'conversation_id' => 77, 'user_id' => $outsider, 'role' => 'member', 'status' => 'active', 'joined_at' => current_time( 'mysql', true ) ) ); // phpcs:ignore
		$wpdb->insert( $wpdb->prefix . 'mvs_messages', array( 'conversation_id' => 77, 'sender_id' => $this->owner, 'content' => 'Hi', 'message_type' => 'text', 'created_at' => current_time( 'mysql', true ) ) ); // phpcs:ignore
		$message = (int) $wpdb->insert_id;
		$this->assertWPError( $service->report( $this->moderator, 'message', $message, 'spam' ), 'Not in the conversation.' );
		$this->assertIsInt( $service->report( $outsider, 'message', $message, 'spam' ), 'In the conversation.' );
	}

	public function test_open_and_held_media_is_reachable(): void {
		$this->assertTrue( $this->opens( $this->photo( 'public' ) ) );
		$this->assertTrue( $this->opens( $this->photo( 'members' ) ) );
		$this->assertTrue( $this->opens( $this->photo( 'private', 'pending' ) ) );
		$this->assertTrue( $this->opens( $this->photo( 'private', 'flagged' ) ) );
	}

	public function test_a_photo_opens_with_the_reported_message_that_carries_it(): void {
		global $wpdb;
		$id = $this->photo( 'dm' );
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prefix . 'mvs_messages',
			array(
				'conversation_id' => 1,
				'sender_id'       => $this->owner,
				'media_id'        => $id,
				'message_type'    => 'image',
				'created_at'      => current_time( 'mysql', true ),
			)
		);
		$message = (int) $wpdb->insert_id;
		$this->assertFalse( $this->opens( $id ) );
		$this->report( 'message', $message );
		$this->assertTrue( $this->opens( $id ) );
	}

	public function test_the_moderators_lists_leave_private_media_out(): void {
		$this->photo( 'private' );
		$this->photo( 'public' );
		$repo = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' );
		$this->assertSame( 1, $repo->count_visible_by_author( $this->owner, $this->moderator ) );
		$this->assertCount( 1, $repo->query( array( 'privacy' => 'explore', 'viewer_id' => $this->moderator, 'author_id' => $this->owner ) ) );
		$this->assertTrue( user_can( $this->moderator, 'moderate_mvs_media' ), 'The moderation screens stay open to them.' );
	}

	public function test_an_administrator_still_sees_everything(): void {
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		get_userdata( $admin )->add_cap( 'moderate_mvs_media' );
		$this->assertTrue( \WPMediaVerse\Core\Plugin::container()->get( 'privacy' )->can_view( $this->photo( 'private' ), $admin ) );
	}

	public function test_a_photo_opens_with_the_reported_post_that_carries_it_and_the_report_links_to_it(): void {
		$id    = $this->photo( 'followers' );
		$other = $this->photo( 'followers' );
		$post  = ( new \BuddyNext\Feed\PostService() )->create( $this->owner, array( 'type' => 'photo', 'content' => 'x', 'media_ids' => array( $id ), 'privacy' => 'followers' ) );
		$this->assertIsInt( $post );
		$this->assertFalse( $this->opens( $id ) );
		$this->report( 'post', $post );
		$this->assertTrue( $this->opens( $id ) );
		$this->assertFalse( $this->opens( $other ), 'Nothing else of that member.' );
		$this->assertStringContainsString( 'http', \BuddyNext\Core\ObjectLabels::view_url( 'media', $id ) );
		\WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->set( $id, 'title', 'Garden walk' );
		$this->assertSame( 'Garden walk', \BuddyNext\Core\ObjectLabels::excerpt( 'media', $id ) );
	}
}
