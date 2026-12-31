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

	/** A post from before 1.3.6, when a file could go into a second post for different people. */
	private function older_post( array $media, array $extra ): int {
		global $wpdb;
		$id = $this->post( array(), array( 'type' => 'text' ) + $extra );
		$wpdb->update( $wpdb->prefix . 'bn_posts', array( 'type' => 'photo', 'media_ids' => wp_json_encode( $media ) ), array( 'id' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		foreach ( $media as $file ) {
			$wpdb->insert( $wpdb->prefix . 'bn_post_media', array( 'post_id' => $id, 'media_id' => $file ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		PostService::flush_cache( $id );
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
		$this->older_post( array( $photo ), array( 'privacy' => 'followers' ) );
		$this->repo->set( $photo, 'privacy', 'public' );
		$this->assertTrue( ( new PostService() )->delete( $open, $this->author ) );
		$this->assertSame( 'followers', $this->level( $photo ) );
	}

	public function test_two_different_crowds_leave_the_photo_to_its_owner(): void {
		$photo = $this->file();
		$open  = $this->post( array( $photo ) );
		$this->older_post( array( $photo ), array( 'privacy' => 'followers' ) );
		$this->older_post( array( $photo ), array( 'privacy' => 'connections' ) );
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

	public function test_the_report_that_hides_a_photo_still_reaches_the_queue(): void {
		$photo = $this->file();
		$this->repo->set( $photo, 'moderation_status', 'flagged' );
		$reporter = self::factory()->user->create();
		( new WPMediaVerseBridge() )->queue_media_report( 1, $reporter, 'media', $photo, 'spam' );
		$this->assertGreaterThan( 0, buddynext_service( 'moderation' )->open_report_id_for( 'media', $photo ) );
		$this->assertWPError( buddynext_service( 'moderation' )->report( self::factory()->user->create(), 'media', $photo, 'spam' ), 'Reported directly, a hidden photo still answers as missing.' );
	}

	public function test_a_card_withdrawn_with_its_photo_keeps_the_photo_following_the_space(): void {
		$space = $this->space( 'private' );
		$photo = $this->file();
		$post  = $this->post( array( $photo ), array( 'space_id' => $space, 'privacy' => 'space_members' ) );
		$this->assertSame( 'space', $this->level( $photo ) );
		( new PostService() )->set_media_withdrawn( $post, true );
		$this->assertTrue( buddynext_service( 'spaces' )->update( $space, $this->author, array( 'type' => 'secret' ) ) );
		do_action( WPMediaVerseBridge::RESYNC_SPACE_HOOK, $space, 0 );
		( new PostService() )->set_media_withdrawn( $post, false );
		$this->assertSame( 'space', $this->level( $photo ), 'Restored, it opens for the space again.' );
	}

	public function test_a_post_under_review_keeps_its_photo_when_another_post_is_deleted(): void {
		global $wpdb;
		$photo = $this->file();
		$first = $this->post( array( $photo ) );
		$held  = $this->post( array( $photo ) );
		$wpdb->update( $wpdb->prefix . 'bn_posts', array( 'status' => 'under_review' ), array( 'id' => $held ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		PostService::flush_cache( $held );
		( new PostService() )->delete( $first, $this->author );
		$this->assertSame( 'public', $this->level( $photo ) );
	}

	public function test_a_space_change_leaves_another_spaces_photo_alone(): void {
		$one   = $this->space( 'private' );
		$two   = $this->space( 'secret' );
		$photo = $this->file();
		$this->post( array( $photo ), array( 'space_id' => $one, 'privacy' => 'space_members' ) );
		$this->older_post( array( $photo ), array( 'space_id' => $two, 'privacy' => 'space_members' ) );
		$this->repo->set( $photo, 'drive_id', $two );
		foreach ( array( 'secret', 'open' ) as $type ) {
			$this->assertTrue( buddynext_service( 'spaces' )->update( $one, $this->author, array( 'type' => $type ) ) );
			do_action( WPMediaVerseBridge::RESYNC_SPACE_HOOK, $one, 0 );
			$this->assertSame( array( 'space', $two ), array( $this->level( $photo ), (int) $this->repo->get( $photo, 'drive_id' ) ), $type );
		}
	}

	public function test_a_library_document_linked_into_a_private_space_keeps_its_own_audience(): void {
		$links = \BuddyNext\Media\MediaClient::space_links();
		if ( ! is_object( $links ) || ! method_exists( $links, 'link' ) ) {
			$this->markTestSkipped( 'Needs the space links of WPMediaVerse.' );
		}
		$space = $this->space( 'private' );
		$doc   = $this->file( 'public', 'document' );
		$links->link( $doc, $space, $this->author );
		WPMediaVerseBridge::narrow_space_drive( $space );
		$this->assertSame( 'public', $this->level( $doc ) );
	}

	public function test_the_background_repair_carries_on_where_it_stopped_and_agrees_with_one_pass(): void {
		$space  = $this->space( 'private' );
		$shared = $this->file();
		$first  = $this->post( array( $shared ), array( 'privacy' => 'followers' ) );
		$this->older_post( array( $shared ), array( 'privacy' => 'private' ) );
		$this->repo->set( $shared, 'privacy', 'public' );
		$tab = $this->file( 'public', 'image', array( 'drive_type' => 'space', 'drive_id' => $space ) );

		$next  = array( 'posts', $first - 1 );
		$steps = 0;
		do {
			$next = MediaPrivacyRepairCommand::run_for( 0, ...$next );
			++$steps;
		} while ( $next && $steps < 50 );

		$this->assertSame( array(), $next, 'It ends.' );
		$this->assertGreaterThan( 2, $steps, 'It ran in several goes.' );
		$this->assertSame( 'private', $this->level( $shared ), 'The smallest audience of its posts.' );
		$this->assertSame( 'space', $this->level( $tab ) );
		$this->assertSame( 0, MediaPrivacyRepairCommand::run()['changed'] );
	}

	public function test_a_photo_of_one_space_is_reported_to_that_spaces_moderators(): void {
		$space    = $this->space( 'private' );
		$reporter = self::factory()->user->create();
		$mod      = buddynext_service( 'moderation' );
		list( $here, $both, $album ) = array( $this->file( 'public' ), $this->file( 'public' ), $this->file( 'public' ) );
		$this->post( array( $here, $both, $album ), array( 'space_id' => $space, 'privacy' => 'space_members' ) );
		$this->repo->set( $album, 'album_id', self::factory()->post->create( array( 'post_type' => 'mvs_album' ) ) );
		$this->post( array( $both ) );
		add_filter( 'buddynext_report_target_hidden', '__return_false', 99 );
		foreach ( array( $here => $space, $both => 0, $album => 0 ) as $file => $expected ) {
			$id = $mod->report( $reporter, 'media', $file, 'spam' );
			$this->assertIsInt( $id );
			$this->assertSame( $expected, (int) $mod->get_report( $id )['space_id'] );
		}
	}

	public function test_the_log_says_who_can_still_open_a_repaired_file(): void {
		global $wpdb;
		$space = $this->space( 'private' );
		$name  = buddynext_service( 'spaces' )->get( $space )['name'];
		$photo = $this->file();
		$this->post( array( $photo ), array( 'space_id' => $space, 'privacy' => 'space_members' ) );
		$alone = $this->file();
		$this->post( array( $alone ), array( 'privacy' => 'private' ) );
		foreach ( array( $photo, $alone ) as $id ) {
			$this->repo->set( $id, 'privacy', 'public' );
		}
		( new MediaPrivacyRepairCommand() )->run();
		$notes = $wpdb->get_results( "SELECT object_id, note FROM {$wpdb->prefix}bn_mod_log WHERE action = 'close_file'", OBJECT_K ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertSame( "Changed from Public to the members of {$name} to match its post or space.", $notes[ $photo ]->note );
		$this->assertSame( 'Changed from Public to only its author to match its post or space.', $notes[ $alone ]->note );
	}

	private function opens( int $file, int $viewer ): bool {
		$privacy = \WPMediaVerse\Core\Plugin::container()->get( 'privacy' );
		$privacy->flush_cache();
		return $privacy->can_view( $file, $viewer );
	}

	/** Card 10638562305: hidden with its post, back with it, exactly as it was. */
	public function test_a_photo_is_out_of_sight_while_its_post_is_under_review(): void {
		$admin  = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$member = self::factory()->user->create();
		$posts  = new PostService();
		$photo  = $this->file();
		$twice  = $this->file();
		$album  = $this->file( 'public', 'image', array( 'album_id' => self::factory()->post->create( array( 'post_type' => 'mvs_album' ) ) ) );
		$post   = $this->post( array( $photo, $twice, $album ) );
		$second = $this->post( array( $twice ) );

		$this->assertTrue( $posts->set_hidden( $post, true, $admin ) );
		foreach ( array( 0, $member ) as $viewer ) {
			$this->assertFalse( $this->opens( $photo, $viewer ) );
			$this->assertTrue( $this->opens( $twice, $viewer ), 'Another post shows it.' );
			$this->assertTrue( $this->opens( $album, $viewer ), 'An album shows it.' );
		}
		$this->assertTrue( $this->opens( $photo, $this->author ) );
		$this->assertNotContains( $photo, array_map( 'intval', wp_list_pluck( $this->repo->query( array( 'privacy' => 'explore', 'moderation_status' => 'approved', 'viewer_id' => $member, 'author_id' => $this->author ) ), 'media_id' ) ) );

		$this->assertTrue( $posts->set_hidden( $second, true, $admin ) );
		$this->assertFalse( $this->opens( $twice, $member ), 'Now nothing visible shows it.' );

		$this->assertTrue( $posts->set_hidden( $post, false, $admin ) );
		$this->assertTrue( $this->opens( $photo, 0 ) );
		$this->assertTrue( $this->opens( $twice, 0 ) );
		$this->assertSame( 'public', $this->level( $photo ) );

		$posts->set_hidden( $post, true, $admin );
		wp_set_current_user( $this->author );
		$posts->delete( $post, $this->author );
		$this->assertFalse( $this->opens( $photo, $member ), 'Gone with its post.' );
	}

	/** A moderator's removal leaves the photo with its author, as the author's own delete does. */
	public function test_a_post_a_moderator_removes_leaves_its_photo_to_its_author(): void {
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$photo = $this->file();
		$held  = $this->file();
		$twice = $this->file();
		$post  = $this->post( array( $photo, $twice ) );
		$under = $this->post( array( $held ) );
		$this->post( array( $twice ) );
		( new PostService() )->set_hidden( $under, true, $admin );
		foreach ( array( $post, $under ) as $id ) {
			$this->assertTrue( apply_filters( 'buddynext_content_removal_handled', false, 'post', $id, $admin ) );
		}
		$this->assertSame( array( 'private', 'private', 'public' ), array_map( array( $this, 'level' ), array( $photo, $held, $twice ) ) );
		$this->assertSame( 'approved', \WPMediaVerse\Core\Plugin::container()->get( 'moderation' )->get_status( $held ), 'Nothing left to review.' );

		// One taken down before 1.3.6: the one-time repair closes it.
		$this->repo->set( $photo, 'privacy', 'public' );
		MediaPrivacyRepairCommand::run();
		$this->assertSame( array( 'private', 'public' ), array_map( array( $this, 'level' ), array( $photo, $twice ) ) );
	}

	public function test_a_hold_that_is_not_ours_stays_when_the_post_comes_back(): void {
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$holds = \WPMediaVerse\Core\Plugin::container()->get( 'moderation' );
		$photo = $this->file();
		$post  = $this->post( array( $photo ) );
		( new PostService() )->set_hidden( $post, true, $admin );
		$holds->set_status( $photo, 'flagged' ); // Its own scan flags it meanwhile.
		( new PostService() )->set_hidden( $post, false, $admin );
		$this->assertSame( 'flagged', $holds->get_status( $photo ) );
	}

	public function test_a_space_moderator_still_sees_the_photo_of_the_post_they_review(): void {
		$boss   = self::factory()->user->create();
		$member = self::factory()->user->create();
		$space  = (int) buddynext_service( 'spaces' )->create( $boss, array( 'name' => 'S', 'slug' => 's-' . wp_generate_uuid4(), 'type' => 'open' ) );
		buddynext_service( 'space_members' )->join( $space, $this->author );
		$photo = $this->file();
		$post  = $this->post( array( $photo ), array( 'space_id' => $space ) );
		$this->assertTrue( ( new PostService() )->set_hidden( $post, true, $boss ) );
		$this->assertFalse( $this->opens( $photo, $member ) );
		$this->assertTrue( $this->opens( $photo, $boss ) );
	}

	/** A photo shared further after the report is no longer one space's to act on. */
	public function test_a_space_moderator_acts_on_a_photo_only_while_their_space_is_its_one_place(): void {
		$space    = $this->space( 'private' );
		$other    = $this->space( 'private' );
		$reporter = self::factory()->user->create();
		$mod      = buddynext_service( 'moderation' );
		$photo    = $this->file( 'public' );
		$this->post( array( $photo ), array( 'space_id' => $space, 'privacy' => 'space_members' ) );
		add_filter( 'buddynext_report_target_hidden', '__return_false', 99 );
		$report = $mod->report( $reporter, 'media', $photo, 'spam' );
		$this->assertTrue( $mod->can_action_report( $this->author, $report ) );
		\BuddyNext\Media\MediaClient::space_links()->link( $photo, $other, $this->author );
		$this->assertFalse( $mod->can_action_report( $this->author, $report ), 'Also in the Files of another space.' );
		$this->assertSame( 0, (int) apply_filters( 'buddynext_report_space', 0, 'media', $photo ) );
	}

	/** Card 10638562359: the preview and the run list the same files. */
	public function test_a_dry_run_counts_what_the_run_changes(): void {
		$space   = $this->space( 'private' );
		$album   = self::factory()->post->create( array( 'post_type' => 'mvs_album' ) );
		$waiting = $this->file( 'public', 'image', array( 'drive_type' => 'space', 'drive_id' => $space ) );
		$inside  = $this->file();
		$this->post( array( $inside ), array( 'privacy' => 'followers' ) );
		$this->post( array( $waiting ), array( 'privacy' => 'private' ) );
		$this->repo->set( $waiting, 'privacy', 'public' );
		$this->repo->set( $inside, 'privacy', 'public' );
		$this->repo->set( $inside, 'album_id', $album );

		$dry  = MediaPrivacyRepairCommand::run( true );
		$real = MediaPrivacyRepairCommand::run();
		$this->assertSame( $real['changes'], $dry['changes'] );
		$this->assertSame( array( $real['changed'], $real['correct'] ), array( $dry['changed'], $dry['correct'] ) );
		$this->assertSame( 1, $real['changed'] );
	}
}
