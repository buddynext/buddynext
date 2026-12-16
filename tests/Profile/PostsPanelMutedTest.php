<?php
/**
 * A muted member's Posts tab says they are muted, not that they never posted.
 *
 * The viewer's mute hides that member's posts from them, as the feed does, so the
 * tab was empty and read "Ada has not posted anything yet." (card 10611361077).
 *
 * @package BuddyNext\Tests\Profile
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Profile;

/**
 * Profile posts panel empty states.
 */
class PostsPanelMutedTest extends \WP_UnitTestCase {

	/**
	 * Render the Posts panel with no rows, as the viewer.
	 *
	 * @param int $viewer  Viewer.
	 * @param int $subject Profile owner.
	 * @return string
	 */
	private function panel( int $viewer, int $subject ): string {
		wp_set_current_user( $viewer );
		ob_start();
		buddynext_get_template(
			'parts/profile/posts-panel.php',
			array(
				'kind'         => 'posts',
				'posts'        => array(),
				'viewer_id'    => $viewer,
				'is_owner'     => $viewer === $subject,
				'display_name' => 'Ada Muted',
				'subject_id'   => $subject,
			)
		);
		return (string) ob_get_clean();
	}

	/**
	 * Muted: says so and offers Unmute through the shared relation control.
	 *
	 * @return void
	 */
	public function test_a_muted_member_reads_as_muted_with_unmute(): void {
		$viewer  = self::factory()->user->create();
		$subject = self::factory()->user->create();
		$this->assertTrue( true === buddynext_service( 'blocks' )->mute( $viewer, $subject ) );

		$html = $this->panel( $viewer, $subject );

		$this->assertStringNotContainsString( 'has not posted anything yet', $html );
		$this->assertStringContainsString( 'You muted Ada Muted.', $html );
		$this->assertStringContainsString( 'data-relation="mute"', $html );
		$this->assertStringContainsString( 'data-user-id="' . $subject . '"', $html );
		$this->assertStringContainsString( 'data-bn-relation-remove', $html );
	}

	/**
	 * Not muted: the plain empty state stays.
	 *
	 * @return void
	 */
	public function test_an_unmuted_member_with_no_posts_keeps_the_plain_line(): void {
		$viewer  = self::factory()->user->create();
		$subject = self::factory()->user->create();

		$html = $this->panel( $viewer, $subject );

		$this->assertStringContainsString( 'Ada Muted has not posted anything yet.', $html );
		$this->assertStringNotContainsString( 'data-bn-relation-remove', $html );
	}
}
