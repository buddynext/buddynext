<?php // phpcs:disable WordPress.Files.FileName.NotHyphenatedLowercase,WordPress.Files.FileName.InvalidClassFileName -- PSR-4 naming used throughout this plugin.
/**
 * A post that waited for a photo's approval stops waiting when the photo is deleted or trashed.
 *
 * @package BuddyNext\Tests\Bridges
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Bridges;

use BuddyNext\Core\Installer;
use BuddyNext\Feed\PostService;

/**
 * Runs against the real MediaVerse (BUDDYNEXT_TEST_PARTNERS=wpmediaverse); skipped without it.
 *
 * @covers \BuddyNext\Bridges\WPMediaVerseBridge
 */
class WaitingFileRemovedTest extends \WP_UnitTestCase {

	private int $author;

	/** @var \WPMediaVerse\Repository\MediaRepository */
	private $repo;

	public function set_up(): void {
		parent::set_up();
		if ( ! class_exists( \WPMediaVerse\Core\Plugin::class ) || ! method_exists( \WPMediaVerse\Core\Plugin::class, 'container' ) || ! class_exists( \WPMediaVerse\Repository\MediaRepository::class ) ) {
			$this->markTestSkipped( 'Needs the real MediaVerse.' );
		}
		Installer::run();
		$this->author = self::factory()->user->create();
		$this->repo   = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' );
		wp_set_current_user( $this->author );
	}

	private function file( string $state ): int {
		return (int) $this->repo->insert( array( 'title' => 'F', 'post_author' => $this->author, 'status' => 'publish', 'privacy' => 'private', 'moderation_status' => $state, 'media_type' => 'image', 'file_type' => 'image/jpeg', 'file_path' => '2026/12/p-' . wp_generate_uuid4() . '.jpg' ) );
	}

	private function post( array $files, string $words = 'words' ): int {
		$id = ( new PostService() )->create( $this->author, array( 'type' => 'photo', 'content' => $words, 'media_ids' => $files, 'privacy' => 'public' ) );
		$this->assertIsInt( $id );
		$this->assertSame( 'pending', $this->status( $id ) );
		return $id;
	}

	private function status( int $id ): string {
		global $wpdb;
		return (string) $wpdb->get_var( $wpdb->prepare( "SELECT status FROM {$wpdb->prefix}bn_posts WHERE id = %d", $id ) );
	}

	public function test_deleting_or_trashing_the_waiting_photo_publishes_the_rest(): void {
		foreach ( array( 'delete_cascade', 'trash' ) as $how ) {
			$waiting = $this->file( 'pending' );
			$post    = $this->post( array( $waiting, $this->file( 'approved' ) ) );
			$this->repo->$how( $waiting );
			$this->assertSame( 'published', $this->status( $post ), $how );
		}
	}

	public function test_a_post_still_waits_for_its_other_photo(): void {
		$waiting = $this->file( 'pending' );
		$post    = $this->post( array( $waiting, $this->file( 'pending' ) ) );
		$this->repo->delete_cascade( $waiting );
		$this->assertSame( 'pending', $this->status( $post ) );
	}

	public function test_a_post_that_is_only_the_photo_waits_for_it_to_come_back(): void {
		$waiting = $this->file( 'pending' );
		$post    = $this->post( array( $waiting ), '' );
		$this->repo->trash( $waiting );
		$this->assertSame( 'pending', $this->status( $post ) );
	}

	/** A post held for its words is not let out by removing a photo nobody was waiting for. */
	public function test_removing_an_approved_photo_releases_nothing(): void {
		global $wpdb;
		$approved = $this->file( 'approved' );
		$post     = ( new PostService() )->create( $this->author, array( 'type' => 'photo', 'content' => 'words', 'media_ids' => array( $approved, $this->file( 'approved' ) ), 'privacy' => 'public' ) );
		$wpdb->update( $wpdb->prefix . 'bn_posts', array( 'status' => 'pending' ), array( 'id' => $post ) );
		wp_cache_flush();
		$this->repo->delete_cascade( $approved );
		$this->assertSame( 'pending', $this->status( $post ) );
	}
}
