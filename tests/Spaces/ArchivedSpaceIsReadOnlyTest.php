<?php // phpcs:disable Squiz.Commenting.FunctionComment.Missing -- concise, self-describing test methods.
/**
 * An archived space takes no new reaction, comment or vote, and nothing offers one.
 *
 * @package BuddyNext\Tests\Spaces
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Spaces;

use BuddyNext\Bridges\WPMediaVerseBridge;
use BuddyNext\Comments\CommentThread;
use BuddyNext\Core\Installer;
use BuddyNext\Feed\PollService;
use BuddyNext\Feed\PostService;
use BuddyNext\Spaces\SpaceService;

class ArchivedSpaceIsReadOnlyTest extends \WP_UnitTestCase {

	private int $owner;
	private int $space;

	public function set_up(): void {
		parent::set_up();
		Installer::run();
		$this->owner = self::factory()->user->create();
		$this->space = (int) ( new SpaceService() )->create(
			$this->owner,
			array(
				'name' => 'Archive ' . wp_rand(),
				'slug' => 'archive-' . wp_rand( 10000, 999999 ),
				'type' => 'open',
			)
		);
	}

	private function post( string $type = 'text', array $extra = array() ): int {
		$id = buddynext_service( 'post_service' )->create(
			$this->owner,
			$extra + array(
				'type'     => $type,
				'content'  => 'Words',
				'space_id' => $this->space,
			)
		);
		$this->assertIsInt( $id );
		return (int) $id;
	}

	private function archive(): void {
		$this->assertTrue( ( new SpaceService() )->archive( $this->space, $this->owner ) );
		wp_cache_flush();
	}

	public function test_reactions_comments_and_votes_are_refused_with_one_reason(): void {
		$post    = $this->post();
		$poll    = $this->post( 'poll', array( 'options' => array( 'A', 'B' ) ) );
		$option  = (int) $GLOBALS['wpdb']->get_var( $GLOBALS['wpdb']->prepare( "SELECT id FROM {$GLOBALS['wpdb']->prefix}bn_poll_options WHERE post_id = %d LIMIT 1", $poll ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$comment = buddynext_service( 'comments' )->create( $this->owner, 'post', $post, 'Before' );
		$this->assertIsInt( $comment );
		$this->assertGreaterThan( 0, $option );
		$this->archive();

		foreach ( array(
			'reaction'         => buddynext_service( 'reactions' )->toggle( $this->owner, 'post', $post, 'like' ),
			'comment reaction' => buddynext_service( 'reactions' )->toggle( $this->owner, 'comment', $comment, 'like' ),
			'comment'          => buddynext_service( 'comments' )->create( $this->owner, 'post', $post, 'After' ),
			'vote'             => ( new PollService() )->vote( $this->owner, $poll, $option ),
		) as $what => $answer ) {
			$this->assertWPError( $answer, $what );
			$this->assertSame( 'space_archived', $answer->get_error_code(), $what );
		}
	}

	public function test_the_offer_follows_the_rule_and_sharing_stays_open(): void {
		$post    = $this->post();
		$row     = (array) buddynext_service( 'post_service' )->get( $post );
		$comment = array( 'id' => 5, 'user_id' => $this->owner, 'content_html' => 'Hi', 'created_at' => '2026-12-01 10:00:00' );
		$this->assertTrue( PostService::viewer_can_react( $row, $this->owner ) );
		$this->assertStringContainsString( 'bn-comment__like-btn', CommentThread::render( array( $comment ), $post, $this->owner ) );

		$this->archive();
		$this->assertFalse( PostService::viewer_can_react( $row, $this->owner ) );
		$this->assertTrue( PostService::viewer_can_interact( $row, $this->owner ), 'Sharing and saving stay open.' );
		$this->assertStringNotContainsString( 'bn-comment__like-btn', CommentThread::render( array( $comment ), $post, $this->owner ) );
	}

	public function test_a_file_no_open_place_shows_is_closed_and_the_earlier_answer_stands(): void {
		$bridge = new WPMediaVerseBridge();
		$this->assertTrue( $bridge->space_takes_activity( true, 999999, $this->owner ), 'A file in no space is untouched.' );
		$this->assertFalse( $bridge->space_takes_activity( false, 999999, $this->owner ), 'A refusal is never widened.' );

		if ( ! defined( 'MVS_VERSION' ) ) {
			return; // The rest needs real files: run with BUDDYNEXT_TEST_PARTNERS=wpmediaverse.
		}
		$repo = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' );
		$file = fn(): int => (int) $repo->insert( array( 'title' => 'F', 'post_author' => $this->owner, 'status' => 'publish', 'privacy' => 'public', 'moderation_status' => 'approved', 'media_type' => 'image', 'file_type' => 'image/jpeg', 'file_path' => '2026/12/' . wp_generate_uuid4() . '.jpg' ) );
		wp_set_current_user( $this->owner );
		$inside = $file();
		$both   = $file();
		$this->post( 'photo', array( 'media_ids' => array( $inside, $both ) ) );
		$outside = buddynext_service( 'post_service' )->create( $this->owner, array( 'type' => 'photo', 'content' => 'Mine', 'media_ids' => array( $both ) ) );
		$this->assertIsInt( $outside );
		$this->assertTrue( $bridge->space_takes_activity( true, $inside, $this->owner ) );

		$this->archive();
		$this->assertFalse( $bridge->space_takes_activity( true, $inside, $this->owner ) );
		$this->assertTrue( $bridge->space_takes_activity( true, $both, $this->owner ), 'Also posted outside the space.' );
	}
}
