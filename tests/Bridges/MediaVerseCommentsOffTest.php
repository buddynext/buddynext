<?php
/**
 * A post carrying a MediaVerse item with comments turned off offers no Comment
 * and refuses one, by MediaVerse's own answer (CommentService::can_comment()).
 *
 * @package BuddyNext\Tests\Bridges
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Bridges;

use BuddyNext\Bridges\WPMediaVerseBridge;
use BuddyNext\Comments\CommentService;
use BuddyNext\Core\Installer;
use BuddyNext\Feed\PostService;

/**
 * @covers \BuddyNext\Comments\CommentService::viewer_can_comment
 * @covers \BuddyNext\Bridges\WPMediaVerseBridge::comments_closed
 * @covers \BuddyNext\Bridges\WPMediaVerseBridge::refuse_comment_on_closed_media
 */
class MediaVerseCommentsOffTest extends \WP_UnitTestCase {

	/** The MediaVerse item whose owner turned comments off. */
	private const CLOSED = 677;

	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();
		// MediaVerse 2.8.1's answer, stubbed: item 677 takes no comments.
		if ( ! class_exists( '\\WPMediaVerse\\Social\\CommentService' ) ) {
			eval( 'namespace WPMediaVerse\\Social; class CommentService { public static function can_comment( int $media_id, int $user_id ): bool { return 677 !== $media_id; } }' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- stands in for MediaVerse, which the suite does not install.
		}
	}

	public function set_up(): void {
		parent::set_up();
		Installer::run();
	}

	/**
	 * A published post by a fresh member carrying these MediaVerse items.
	 *
	 * @param int[] $media_ids Media ids.
	 * @return int Post id.
	 */
	private function post_with_media( array $media_ids ): int {
		global $wpdb;
		$author = (int) self::factory()->user->create();
		$post   = ( new PostService() )->create( $author, array( 'content' => 'A photo' ) );
		$this->assertIsInt( $post );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update( $wpdb->prefix . 'bn_posts', array( 'media_ids' => wp_json_encode( $media_ids ) ), array( 'id' => $post ) );
		wp_cache_flush();
		return (int) $post;
	}

	public function test_the_bridge_asks_mediaverse_by_its_real_name(): void {
		// MediaVerse 2.8.1: includes/Social/CommentService.php, public static can_comment( int, int ): bool.
		$this->assertSame( '\\WPMediaVerse\\Social\\CommentService::can_comment', WPMediaVerseBridge::MVS_CAN_COMMENT );
	}

	public function test_a_closed_item_takes_no_comment_offer_or_write(): void {
		$member = (int) self::factory()->user->create();
		$closed = $this->post_with_media( array( 5, self::CLOSED ) );
		$open   = $this->post_with_media( array( 5 ) );
		$posts  = new PostService();

		$this->assertFalse( CommentService::viewer_can_comment( (array) $posts->get( $closed ), $member ), 'No Comment control on the closed item.' );
		$this->assertTrue( CommentService::viewer_can_comment( (array) $posts->get( $open ), $member ) );

		add_filter( 'buddynext_comment_before_save', array( new WPMediaVerseBridge(), 'refuse_comment_on_closed_media' ), 10, 3 );
		$refused = ( new CommentService() )->create( $member, 'post', $closed, 'Nice' );
		$this->assertWPError( $refused );
		$this->assertSame( 'mvs_comments_off', $refused->get_error_code() );
		$this->assertSame( 403, $refused->get_error_data()['status'] ?? 0 );
		$this->assertSame( 'Comments are turned off for this item.', $refused->get_error_message() );
		$this->assertIsInt( ( new CommentService() )->create( $member, 'post', $open, 'Nice' ) );
	}
}
