<?php
/**
 * Withdrawing a MediaVerse lightbox comment finds its card copy in both stored forms:
 * 1.3.1 stores plain text, earlier versions stored wp_kses_post markup.
 *
 * @package BuddyNext\Tests\Bridges
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Bridges;

use BuddyNext\Bridges\WPMediaVerseBridge;
use BuddyNext\Core\Installer;

/**
 * @covers \BuddyNext\Bridges\WPMediaVerseBridge::withdraw_lightbox_comment
 */
class LightboxMirrorLookupTest extends \WP_UnitTestCase {

	private const MEDIA = 1777;

	private int $member = 0;
	private int $post   = 0;

	public function set_up(): void {
		parent::set_up();
		Installer::run();
		$this->member = self::factory()->user->create();
		$this->post   = buddynext_service( 'post_service' )->create( $this->member, array( 'type' => 'text', 'content' => 'A photo', 'privacy' => 'public' ) );
		$this->assertGreaterThan( 0, $this->post );
	}

	private function mirror( string $stored ): int {
		global $wpdb;
		$wpdb->insert(
			$wpdb->prefix . 'bn_comments',
			array( 'object_type' => 'post', 'object_id' => $this->post, 'user_id' => $this->member, 'content' => $stored, 'media_id' => self::MEDIA )
		);
		return (int) $wpdb->insert_id;
	}

	private function lightbox_comment( string $markup ): int {
		$id = (int) wp_insert_comment(
			array( 'comment_post_ID' => $this->post, 'user_id' => $this->member, 'comment_content' => $markup, 'comment_approved' => 1 )
		);
		add_comment_meta( $id, 'mvs_media_id', self::MEDIA );
		return $id;
	}

	private function is_deleted( int $bn_id ): bool {
		global $wpdb;
		return '1' === (string) $wpdb->get_var( $wpdb->prepare( "SELECT is_deleted FROM {$wpdb->prefix}bn_comments WHERE id = %d", $bn_id ) );
	}

	public function test_a_mirror_written_before_1_3_1_is_withdrawn(): void {
		$markup = 'Salt & pepper <a href="https://example.com/r">recipe</a>';
		$old    = $this->mirror( wp_kses_post( $markup ) ); // What 1.3.0 stored.
		( new WPMediaVerseBridge() )->withdraw_lightbox_comment( $this->lightbox_comment( $markup ) );
		$this->assertTrue( $this->is_deleted( $old ), 'The old-form copy leaves the feed.' );
	}

	public function test_a_mirror_in_the_current_form_is_withdrawn(): void {
		$markup = 'Salt &amp; pepper <a href="https://example.com/r">recipe</a>';
		$new    = $this->mirror( buddynext_incoming_member_text( $markup, 'html' ) );
		( new WPMediaVerseBridge() )->withdraw_lightbox_comment( $this->lightbox_comment( $markup ) );
		$this->assertTrue( $this->is_deleted( $new ) );
	}

	/**
	 * Trash or spam, then restore, through the real WordPress hooks the bridge listens on.
	 *
	 * @dataProvider provide_removals
	 */
	public function test_a_restored_lightbox_comment_brings_its_copy_back_once( string $remove, string $restore ): void {
		$bridge = new WPMediaVerseBridge();
		foreach ( array( 'trashed_comment', 'spammed_comment' ) as $hook ) {
			add_action( $hook, array( $bridge, 'withdraw_lightbox_comment' ) );
		}
		foreach ( array( 'untrashed_comment', 'unspammed_comment' ) as $hook ) {
			add_action( $hook, array( $bridge, 'restore_lightbox_comment' ) );
		}
		$markup = '&lt;3 &amp; so good';
		$id     = (int) wp_insert_comment(
			array( 'comment_post_ID' => self::factory()->post->create(), 'user_id' => $this->member, 'comment_content' => $markup, 'comment_approved' => 1 )
		);
		add_comment_meta( $id, 'mvs_media_id', self::MEDIA );
		$copy   = $this->mirror( buddynext_incoming_member_text( $markup, 'html' ) );
		global $wpdb;
		$wpdb->update( $wpdb->prefix . 'bn_comments', array( 'created_at' => get_comment( $id )->comment_date_gmt ), array( 'id' => $copy ) );

		$remove( $id );
		$this->assertTrue( $this->is_deleted( $copy ), 'The copy leaves the feed.' );
		$restore( $id );
		$this->assertFalse( $this->is_deleted( $copy ), 'The copy is back.' );
		$this->assertSame( '<3 & so good', (string) $wpdb->get_var( $wpdb->prepare( "SELECT content FROM {$wpdb->prefix}bn_comments WHERE id = %d", $copy ) ) );
		$this->assertSame( 1, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}bn_comments WHERE media_id = " . self::MEDIA . ' AND is_deleted = 0' ), 'One live copy, not two.' );

		$restore( $id ); // A second restore finds nothing withdrawn and changes nothing.
		$this->assertSame( 1, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}bn_comments WHERE media_id = " . self::MEDIA ) );
	}

	/** @return array<string,array{0:callable,1:callable}> */
	public static function provide_removals(): array {
		return array(
			'trash' => array( 'wp_trash_comment', 'wp_untrash_comment' ),
			'spam'  => array( 'wp_spam_comment', 'wp_unspam_comment' ),
		);
	}

	public function test_withdrawing_a_reply_refreshes_the_bell_count_of_the_member_it_answered(): void {
		$answered = self::factory()->user->create();
		$parent   = (int) wp_insert_comment( array( 'comment_post_ID' => $this->post, 'user_id' => $answered, 'comment_content' => 'Nice shot', 'comment_approved' => 1 ) );
		$reply    = (int) wp_insert_comment( array( 'comment_post_ID' => $this->post, 'user_id' => $this->member, 'comment_content' => 'Thanks', 'comment_parent' => $parent, 'comment_approved' => 1 ) );
		add_comment_meta( $reply, 'mvs_media_id', self::MEDIA );
		// A badge cached one too high, as it was before the reply went away.
		wp_cache_set( "unread_{$answered}", 7, 'buddynext_notifications' );

		( new WPMediaVerseBridge() )->withdraw_lightbox_comment( $reply );

		$this->assertFalse( wp_cache_get( "unread_{$answered}", 'buddynext_notifications' ), 'The answered member\'s cached count is dropped.' );
	}
}
