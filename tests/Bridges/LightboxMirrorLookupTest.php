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
}
