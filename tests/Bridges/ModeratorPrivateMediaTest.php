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

	/** @return array<string,int> Status of each write on the photo, as the member. */
	private function writes( int $media_id, int $member ): array {
		wp_set_current_user( $member );
		\WPMediaVerse\Core\Plugin::container()->get( 'privacy' )->flush_cache();
		$status = array();
		foreach ( array( 'reactions' => array( 'reaction_type' => 'like' ), 'comments' => array( 'content' => 'Nice ' . wp_generate_uuid4() ), 'favorite' => array(), 'share' => array() ) as $what => $params ) {
			$request = new \WP_REST_Request( 'POST', "/mvs/v1/media/{$media_id}/{$what}" );
			$request->set_body_params( $params );
			$status[ $what ] = rest_do_request( $request )->get_status();
		}
		return $status;
	}

	/** Card 10638353338: opened to look at a report is not an audience. */
	public function test_a_photo_opened_only_for_review_takes_nothing_from_the_moderator(): void {
		$private = $this->photo( 'private' );
		$public  = $this->photo( 'public' );
		foreach ( array( $private, $public ) as $id ) {
			$this->report( 'media', $id );
		}
		$this->assertTrue( $this->opens( $private ) );
		$this->assertSame( array( 403 ), array_values( array_unique( $this->writes( $private, $this->moderator ) ) ) );
		$this->assertSame( array(), array_filter( $this->writes( $public, $this->moderator ), static fn( int $code ): bool => $code >= 300 ), 'A photo everyone sees is theirs to like.' );
		$this->assertSame( array(), array_filter( $this->writes( $private, $this->owner ), static fn( int $code ): bool => $code >= 300 ), 'The owner keeps everything.' );

		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->assertTrue( apply_filters( 'mvs_can_take_part', true, $private, $admin ) );
	}

	/** Card 10638332251: the owner of a space sees the photo of someone who blocked them, and only sees it. */
	public function test_a_block_stops_every_write_on_a_photo_its_space_owner_can_see(): void {
		$boss   = self::factory()->user->create();
		$space  = (int) buddynext_service( 'spaces' )->create( $boss, array( 'name' => 'S', 'slug' => 's-' . wp_generate_uuid4(), 'type' => 'private' ) );
		$repo   = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' );
		$photo  = $this->photo( 'space' );
		$repo->set( $photo, 'drive_type', 'space' );
		$repo->set( $photo, 'drive_id', $space );
		$blocks = buddynext_service( 'blocks' );
		$this->assertTrue( $blocks->block( $this->owner, $boss ) );
		$this->assertSame( array( 403 ), array_values( array_unique( $this->writes( $photo, $boss ) ) ) );
		$item = rest_do_request( new \WP_REST_Request( 'GET', "/mvs/v1/media/{$photo}" ) );
		$this->assertSame( 200, $item->get_status(), 'They still see it.' );
		$this->assertSame( array( false, false, false ), array( $item->get_data()['can_take_part'], $item->get_data()['can_react'], $item->get_data()['can_comment'] ) );

		$blocks->unblock( $this->owner, $boss );
		$this->assertSame( array(), array_filter( $this->writes( $photo, $boss ), static fn( int $code ): bool => $code >= 300 ) );
	}
}
