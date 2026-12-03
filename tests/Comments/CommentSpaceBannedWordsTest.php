<?php // phpcs:disable Squiz.Commenting.FunctionComment.Missing -- concise, self-describing test methods.
/**
 * A Space's own banned words cover the comments written in that Space.
 *
 * @package BuddyNext\Tests\Comments
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Comments;

use BuddyNext\Comments\CommentService;
use BuddyNext\Core\Installer;
use BuddyNext\Spaces\SpaceService;

/**
 * Feed comments (create and edit) and the comment mirrored from a media lightbox.
 */
class CommentSpaceBannedWordsTest extends \WP_UnitTestCase {

	private int $author;
	private int $listed_space;
	private int $other_space;

	public function set_up(): void {
		parent::set_up();
		Installer::run();
		$this->author = self::factory()->user->create();
		$spaces       = new SpaceService();
		foreach ( array( 'listed_space', 'other_space' ) as $prop ) {
			$this->{$prop} = (int) $spaces->create( $this->author, array( 'name' => $prop, 'slug' => str_replace( '_', '-', $prop ) . '-' . wp_rand( 1000, 99999 ), 'type' => 'open' ) );
		}
		update_space_meta( $this->listed_space, 'banned_words', 'zzspaceword' );
	}

	/**
	 * A published post in a Space (0 = the site feed).
	 *
	 * @param int $space_id Space.
	 * @return int Post id.
	 */
	private function post_in( int $space_id ): int {
		global $wpdb;
		$wpdb->insert(
			$wpdb->prefix . 'bn_posts',
			array(
				'user_id'    => $this->author,
				'type'       => 'text',
				'content'    => 'A post',
				'status'     => 'published',
				'privacy'    => 'public',
				'space_id'   => $space_id,
				'created_at' => gmdate( 'Y-m-d H:i:s' ),
			)
		);
		return (int) $wpdb->insert_id;
	}

	public function test_a_comment_in_the_space_meets_the_space_list_and_only_there(): void {
		$comments = new CommentService();

		$refused = $comments->create( $this->author, 'post', $this->post_in( $this->listed_space ), 'this has zzspaceword in it' );
		$this->assertWPError( $refused, 'A comment under a post in the Space passed its banned words.' );
		$this->assertStringNotContainsString( 'zzspaceword', $refused->get_error_message(), 'The refusal named the word.' );
		$this->assertStringContainsString( 'comment', $refused->get_error_message(), 'The refusal names the object.' );

		$this->assertIsInt( $comments->create( $this->author, 'post', $this->post_in( 0 ), 'this has zzspaceword in it' ), 'The site feed does not inherit a Space list.' );
		$this->assertIsInt( $comments->create( $this->author, 'post', $this->post_in( $this->other_space ), 'this has zzspaceword in it' ), 'Another Space does not inherit it.' );
	}

	public function test_editing_a_comment_into_the_space_word_is_refused_in_that_space_only(): void {
		$comments = new CommentService();
		$in_space = $comments->create( $this->author, 'post', $this->post_in( $this->listed_space ), 'a clean comment' );
		$this->assertIsInt( $in_space );
		$this->assertWPError( $comments->update( $in_space, $this->author, 'edited into zzspaceword' ) );

		$elsewhere = $comments->create( $this->author, 'post', $this->post_in( $this->other_space ), 'a clean comment' );
		$this->assertTrue( $comments->update( $elsewhere, $this->author, 'edited into zzspaceword' ) );
	}

	public function test_the_site_list_still_applies_in_every_space(): void {
		update_option( 'buddynext_banned_words', 'zzsiteword' );
		$comments = new CommentService();
		$this->assertWPError( $comments->create( $this->author, 'post', $this->post_in( $this->other_space ), 'a zzsiteword here' ) );
		$this->assertWPError( $comments->create( $this->author, 'post', $this->post_in( 0 ), 'a zzsiteword here' ) );
		delete_option( 'buddynext_banned_words' );
	}

	public function test_a_lightbox_comment_mirrored_onto_a_space_card_meets_the_space_list(): void {
		global $wpdb;
		$bridge = new \BuddyNext\Bridges\WPMediaVerseBridge();
		$mirror = function ( int $space_id, string $text ) use ( $bridge, $wpdb ): int {
			$media = self::factory()->post->create();
			$card  = $this->post_in( $space_id );
			$wpdb->insert( $wpdb->prefix . 'bn_post_media', array( 'post_id' => $card, 'media_id' => $media ) );
			$wp_comment = (int) wp_insert_comment(
				array(
					'comment_post_ID'  => $media,
					'user_id'          => $this->author,
					'comment_content'  => $text,
					'comment_approved' => 1,
				)
			);
			$bridge->sync_lightbox_comment( $media, $this->author, $wp_comment );
			return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}bn_comments WHERE object_type = 'post' AND object_id = %d", $card ) );
		};

		$this->assertSame( 1, $mirror( $this->other_space, 'nice zzspaceword shot' ), 'Control: the mirror copies a comment onto a card in another Space.' );
		$this->assertSame( 0, $mirror( $this->listed_space, 'nice zzspaceword shot' ), 'A banned comment reached the Space card.' );
		$this->assertSame( 1, $mirror( $this->listed_space, 'nice shot' ), 'A clean comment still reaches the Space card.' );
	}
}
