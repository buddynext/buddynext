<?php
/**
 * A file is seen only where its post or space can be seen (card 10638320427).
 *
 * @package BuddyNext\Tests\Bridges
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Bridges;

use BuddyNext\Bridges\MediaPrivacyRepairCommand;
use BuddyNext\Bridges\WPMediaVerseBridge;
use BuddyNext\Core\Installer;
use BuddyNext\Feed\PostService;

/**
 * Runs against the real MediaVerse (T_PARTNERS=wpmediaverse); skipped without it.
 *
 * @covers \BuddyNext\Bridges\WPMediaVerseBridge
 * @covers \BuddyNext\Bridges\MediaPrivacyRepairCommand
 */
class FilesFollowPostTest extends \WP_UnitTestCase {

	private int $author = 0;

	/** @var object */
	private $repo;

	public function set_up(): void {
		parent::set_up();
		if ( ! class_exists( '\WPMediaVerse\Core\Plugin' ) || ! method_exists( '\WPMediaVerse\Services\PrivacyService', 'staff_sees' ) ) {
			$this->markTestSkipped( 'Needs MediaVerse.' );
		}
		Installer::run();
		$this->author = self::factory()->user->create();
		$this->repo   = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' );
		wp_set_current_user( $this->author );
	}

	private function file( string $privacy = 'private', string $type = 'image', array $extra = array() ): int {
		return (int) $this->repo->insert(
			$extra + array(
				'title'             => 'File',
				'post_author'       => $this->author,
				'status'            => 'publish',
				'privacy'           => $privacy,
				'moderation_status' => 'approved',
				'media_type'        => $type,
				'file_type'         => 'document' === $type ? 'application/pdf' : 'image/jpeg',
				'file_path'         => '2026/12/follow-' . wp_generate_uuid4() . '.jpg',
			)
		);
	}

	private function level( int $id ): string {
		return (string) $this->repo->get( $id, 'privacy' );
	}

	private function space( string $type ): int {
		return (int) buddynext_service( 'spaces' )->create( $this->author, array( 'name' => 'S', 'slug' => 's-' . wp_generate_uuid4(), 'type' => $type ) );
	}

	private function post( array $media, array $extra = array() ): int {
		$id = ( new PostService() )->create( $this->author, $extra + array( 'type' => 'photo', 'content' => 'x', 'media_ids' => $media, 'privacy' => 'public' ) );
		$this->assertIsInt( $id );
		return $id;
	}

	private function document_post( int $doc, string $status = 'published', int $space = 0 ): int {
		global $wpdb;
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prefix . 'bn_posts',
			array( 'user_id' => $this->author, 'type' => 'document', 'status' => $status, 'privacy' => 'private', 'space_id' => $space ? $space : null, 'content' => '', 'link_meta' => wp_json_encode( array( 'doc_id' => $doc ) ), 'created_at' => current_time( 'mysql', true ) )
		);
		return (int) $wpdb->insert_id;
	}

	public function test_deleting_a_post_closes_its_photo_unless_it_is_used_elsewhere(): void {
		$alone  = $this->file();
		$shared = $this->file();
		$post   = $this->post( array( $alone, $shared ) );
		$this->post( array( $shared ) );
		$this->assertSame( 'public', $this->level( $alone ), 'Published: the photo opens with its post.' );

		$this->assertTrue( ( new PostService() )->delete( $post, $this->author ) );
		$this->assertSame( 'private', $this->level( $alone ) );
		$this->assertSame( 'public', $this->level( $shared ), 'Another post still shows it.' );
		$this->assertTrue( $this->repo->exists( $alone ), 'Nothing is deleted.' );
	}

	public function test_deleting_a_document_post_closes_the_document(): void {
		$doc = $this->file( 'public', 'document' );
		$this->assertTrue( ( new PostService() )->delete( $this->document_post( $doc ), $this->author ) );
		$this->assertSame( 'private', $this->level( $doc ) );
	}

	public function test_what_is_left_comes_in_to_the_smallest_audience(): void {
		$photo = $this->file();
		$open  = $this->post( array( $photo ) );
		$this->post( array( $photo ), array( 'privacy' => 'followers' ) );
		$this->repo->set( $photo, 'privacy', 'public' );
		$this->assertTrue( ( new PostService() )->delete( $open, $this->author ) );
		$this->assertSame( 'followers', $this->level( $photo ) );
	}

	public function test_two_different_crowds_leave_the_photo_to_its_owner(): void {
		$photo = $this->file();
		$open  = $this->post( array( $photo ) );
		$this->post( array( $photo ), array( 'privacy' => 'followers' ) );
		$this->post( array( $photo ), array( 'privacy' => 'connections' ) );
		$this->repo->set( $photo, 'privacy', 'public' );
		$this->assertTrue( ( new PostService() )->delete( $open, $this->author ) );
		$this->assertSame( 'private', $this->level( $photo ) );
	}

	public function test_a_space_owner_opens_the_photo_of_a_member_who_blocked_them(): void {
		$runner = self::factory()->user->create();
		$other  = self::factory()->user->create();
		$space  = (int) buddynext_service( 'spaces' )->create( $runner, array( 'name' => 'S', 'slug' => 's-' . wp_generate_uuid4(), 'type' => 'open' ) );
		buddynext_service( 'space_members' )->join( $space, $this->author );
		$photo = $this->file();
		$mine  = $this->file();
		$this->post( array( $photo ), array( 'space_id' => $space, 'privacy' => 'space_members' ) );
		$this->post( array( $mine ) );
		foreach ( array( $runner, $other ) as $who ) {
			buddynext_service( 'blocks' )->block( $this->author, $who );
		}
		$privacy = \WPMediaVerse\Core\Plugin::container()->get( 'privacy' );
		$privacy->flush_cache();
		$this->assertTrue( $privacy->can_view( $photo, $runner ) );
		$this->assertFalse( $privacy->can_view( $mine, $runner ), 'Outside the space the block holds.' );
		$this->assertFalse( $privacy->can_view( $photo, $other ) );
	}

	public function test_a_photo_taken_off_a_post_closes(): void {
		$keep = $this->file();
		$gone = $this->file();
		$post = $this->post( array( $keep, $gone ) );
		$this->assertTrue( ( new PostService() )->update( $post, $this->author, array( 'media_ids' => array( $keep ) ) ) );
		$this->assertSame( 'public', $this->level( $keep ) );
		$this->assertSame( 'private', $this->level( $gone ) );
	}

	public function test_posting_someone_elses_file_never_changes_who_sees_it(): void {
		$doc     = $this->file( 'public', 'document' );
		$photo   = $this->file( 'public' );
		$closed  = $this->file( 'private' );
		$sharer  = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$service = new PostService();
		$owner   = $this->author;

		$this->author = $sharer;
		wp_set_current_user( $sharer );
		$with_doc   = $this->document_post( $doc );
		$secret_doc = $this->file( 'private', 'document', array( 'post_author' => $owner ) );
		global $wpdb;
		$public_card = $this->document_post( $secret_doc );
		$wpdb->update( $wpdb->prefix . 'bn_posts', array( 'privacy' => 'public' ), array( 'id' => $public_card ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		do_action( 'buddynext_post_updated', $public_card, $sharer, array() );
		$this->assertSame( 'private', $this->level( $secret_doc ), 'Sharing a member\'s private document does not open it.' );
		$with_photo = $this->post( array( $photo, $closed ), array( 'privacy' => 'private' ) );
		$this->assertSame( 0, MediaPrivacyRepairCommand::run()['changed'] );
		$this->assertTrue( $service->update( $with_photo, $sharer, array( 'privacy' => 'public' ) ) );
		$this->assertSame( 'private', $this->level( $closed ), 'An admin repost does not open a private photo.' );
		$this->assertTrue( $service->delete( $with_doc, $sharer ) );
		$this->assertTrue( $service->delete( $with_photo, $sharer ) );
		$this->assertSame( 'public', $this->level( $doc ) );
		$this->assertSame( 'public', $this->level( $photo ) );
		$this->author = $owner;
	}

	public function test_an_unpublished_post_keeps_its_photo_closed_through_an_edit(): void {
		$photo = $this->file();
		$post  = $this->post( array( $photo ), array( 'scheduled_at' => gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ) ) );
		$this->assertTrue( ( new PostService() )->update( $post, $this->author, array( 'content' => 'edited' ) ) );
		$this->assertSame( 'scheduled', ( new PostService() )->get( $post )['status'] );
		$this->assertSame( 'private', $this->level( $photo ) );

		// The photo another post already shows stays open.
		$open = $this->file();
		$this->post( array( $open ) );
		$this->post( array( $open ), array( 'scheduled_at' => gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ) ) );
		$this->assertSame( 'public', $this->level( $open ) );
	}

	public function test_files_follow_a_space_both_ways_and_keep_a_narrower_choice(): void {
		$space  = $this->space( 'open' );
		$photo  = $this->file();
		$narrow = $this->file();
		$this->post( array( $photo ), array( 'space_id' => $space, 'privacy' => 'space_members' ) );
		$this->post( array( $narrow ), array( 'space_id' => $space, 'privacy' => 'space_members' ) );
		$this->repo->set( $photo, 'privacy', 'public' );
		$this->repo->set( $narrow, 'privacy', 'private' );
		$tab_photo = $this->file( 'public', 'image', array( 'drive_type' => 'space', 'drive_id' => $space ) );

		$spaces = buddynext_service( 'spaces' );
		$this->assertTrue( $spaces->update( $space, $this->author, array( 'type' => 'private' ) ) );
		$this->assertTrue( \BuddyNext\Core\CronScheduler::is_scheduled( WPMediaVerseBridge::RESYNC_SPACE_HOOK, array( $space, 0 ) ) || (bool) wp_next_scheduled( WPMediaVerseBridge::RESYNC_SPACE_HOOK, array( $space, 0 ) ), 'The change queues the walk.' );
		do_action( WPMediaVerseBridge::RESYNC_SPACE_HOOK, $space, 0 );
		$this->assertSame( 'space', $this->level( $photo ) );
		$this->assertSame( 'space', $this->level( $tab_photo ), 'A photo added on the Media tab has no post.' );
		$this->assertSame( 'private', $this->level( $narrow ), "The member's own choice stays." );

		$this->assertTrue( $spaces->update( $space, $this->author, array( 'type' => 'open' ) ) );
		do_action( WPMediaVerseBridge::RESYNC_SPACE_HOOK, $space, 0 );
		$this->assertSame( 'private', $this->level( $narrow ) );
	}

	public function test_the_repair_closes_documents_unpublished_files_and_space_uploads_once_and_logs_them(): void {
		global $wpdb;
		$space     = $this->space( 'private' );
		$doc       = $this->file( 'public', 'document' );
		$waiting   = $this->file();
		$tab_photo = $this->file( 'public', 'image', array( 'drive_type' => 'space', 'drive_id' => $space ) );
		$library   = $this->file( 'public' );
		$this->document_post( $doc );
		$this->post( array( $waiting ), array( 'scheduled_at' => gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ) ) );
		$this->repo->set( $waiting, 'privacy', 'public' );

		$dry = MediaPrivacyRepairCommand::run( true );
		$this->assertSame( 3, $dry['changed'] );
		$this->assertSame( 'public', $this->level( $doc ), 'A dry run writes nothing.' );

		$this->assertSame( 3, MediaPrivacyRepairCommand::run()['changed'] );
		$this->assertSame( 'private', $this->level( $doc ) );
		$this->assertSame( 'private', $this->level( $waiting ) );
		$this->assertSame( 'space', $this->level( $tab_photo ) );
		$this->assertSame( 'public', $this->level( $library ), 'A photo with no post is not touched.' );
		$this->assertSame( 3, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}bn_mod_log WHERE action = 'close_file'" ) ); // phpcs:ignore
		$this->assertSame( 0, MediaPrivacyRepairCommand::run()['changed'], 'Running it again changes nothing.' );
	}
}
