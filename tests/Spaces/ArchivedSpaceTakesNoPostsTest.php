<?php // phpcs:disable WordPress.Files.FileName.NotHyphenatedLowercase,WordPress.Files.FileName.InvalidClassFileName -- PSR-4 naming used throughout this plugin.
/**
 * An archived Space takes no new posts or sub-spaces, by any door.
 *
 * @package BuddyNext\Tests\Spaces
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Spaces;

use BuddyNext\Core\Installer;
use BuddyNext\Feed\ScheduledPostsPublisher;

/**
 * @covers \BuddyNext\Feed\ScheduledPostsPublisher::author_may_publish
 * @covers \BuddyNext\Feed\PostService::approve_pending
 * @covers \BuddyNext\Feed\PostService::publish_scheduled_now
 * @covers \BuddyNext\Spaces\SpaceService::update
 */
class ArchivedSpaceTakesNoPostsTest extends \WP_UnitTestCase {

	private int $owner;
	private int $member;
	private int $parent;
	private int $child;

	public function set_up(): void {
		parent::set_up();
		Installer::run();
		$this->owner  = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->member = self::factory()->user->create();
		$this->parent = $this->space( 'Gardens' );
		$this->child  = $this->space( 'Roses', $this->parent );
		buddynext_service( 'space_members' )->join( $this->child, $this->member );
	}

	private function space( string $name, ?int $parent_id = null ): int {
		return (int) buddynext_service( 'spaces' )->create( $this->owner, array( 'name' => $name, 'slug' => sanitize_title( $name ) . '-' . wp_generate_uuid4(), 'type' => 'open', 'parent_id' => $parent_id ) );
	}

	private function post( string $status ): int {
		global $wpdb;
		$id = buddynext_service( 'post_service' )->create( $this->member, array( 'content' => 'Hi there', 'space_id' => $this->child ) );
		$this->assertIsInt( $id );
		$wpdb->update( $wpdb->prefix . 'bn_posts', array( 'status' => $status, 'scheduled_at' => 'scheduled' === $status ? gmdate( 'Y-m-d H:i:s', time() - 60 ) : null ), array( 'id' => $id ) );
		wp_cache_flush();
		return $id;
	}

	private function status( int $id ): string {
		global $wpdb;
		return (string) $wpdb->get_var( $wpdb->prepare( "SELECT status FROM {$wpdb->prefix}bn_posts WHERE id = %d", $id ) );
	}

	public function test_a_scheduled_post_goes_back_to_drafts_and_its_author_is_told(): void {
		global $wpdb;
		$id = $this->post( 'scheduled' );
		buddynext_service( 'spaces' )->archive( $this->parent, $this->owner );

		ScheduledPostsPublisher::publish_due();

		$this->assertSame( 'draft', $this->status( $id ) );
		$this->assertSame( 1, (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}bn_notifications WHERE recipient_id = %d AND type = 'bn.scheduled_post_returned'", $this->member ) ) );
	}

	public function test_publish_now_is_refused_and_the_post_stays_scheduled(): void {
		$id = $this->post( 'scheduled' );
		buddynext_service( 'spaces' )->archive( $this->child, $this->owner );
		$this->assertFalse( buddynext_service( 'post_service' )->publish_scheduled_now( $id ) );
		$this->assertSame( 'scheduled', $this->status( $id ) );
	}

	public function test_approving_a_held_post_says_why_and_works_after_a_restore(): void {
		$id = $this->post( 'pending' );
		buddynext_service( 'spaces' )->archive( $this->child, $this->owner );
		wp_set_current_user( $this->owner );
		$approve = static fn() => rest_do_request( new \WP_REST_Request( 'POST', '/buddynext/v1/posts/' . $id . '/approve' ) );

		$answer = $approve();
		$this->assertSame( array( 403, 'space_archived' ), array( $answer->get_status(), $answer->get_data()['code'] ) );
		$this->assertSame( 'pending', $this->status( $id ) );

		buddynext_service( 'spaces' )->unarchive( $this->child, $this->owner );
		$this->assertSame( 200, $approve()->get_status() );
		$this->assertSame( 'published', $this->status( $id ) );
	}

	public function test_a_space_cannot_be_moved_under_an_archived_one(): void {
		$root = $this->space( 'Loner' );
		buddynext_service( 'spaces' )->archive( $this->parent, $this->owner );
		$result = buddynext_service( 'spaces' )->update( $root, $this->owner, array( 'parent_id' => $this->parent ) );
		$this->assertWPError( $result );
		$this->assertSame( 'parent_archived', $result->get_error_code() );
	}
}
