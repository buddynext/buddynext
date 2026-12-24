<?php
/**
 * The "Posting is restricted" notice names who may post, from the space's own setting.
 *
 * In a space set to "Owner only", a moderator (who cannot post) was told "Only the
 * space owner and moderators can post here." (card 10611350840): one sentence for
 * both restricted modes.
 *
 * @package BuddyNext\Tests\Spaces
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Spaces;

use BuddyNext\Spaces\SpaceMemberService;
use BuddyNext\Spaces\SpaceService;

/**
 * Space feed posting notice.
 */
class PostingRestrictedNoticeTest extends \WP_UnitTestCase {

	/**
	 * Render the feed panel for a member who may not post, with Who can post set to $who.
	 *
	 * @param string $who 'owner' | 'mods' | 'members'.
	 * @return string
	 */
	private function notice( string $who ): string {
		$owner    = self::factory()->user->create();
		$space_id = (int) ( new SpaceService() )->create(
			$owner,
			array(
				'name' => 'Notice ' . $who,
				'slug' => 'notice-' . $who . '-' . wp_generate_password( 4, false ),
				'type' => 'public',
			)
		);
		$member   = self::factory()->user->create();
		( new SpaceMemberService() )->join( $space_id, $member );
		update_space_meta( $space_id, 'who_can_post', $who );

		ob_start();
		buddynext_get_template(
			'parts/space-feed-panel.php',
			array(
				'space'     => ( new SpaceService() )->get( $space_id ),
				'space_id'  => $space_id,
				'viewer_id' => $member,
				'is_member' => true,
				'can_post'  => false,
				'posts'     => array(),
			)
		);
		return (string) ob_get_clean();
	}

	/**
	 * Each mode says its own rule.
	 *
	 * @return void
	 */
	public function test_the_notice_names_who_may_post(): void {
		$owner = $this->notice( 'owner' );
		$this->assertStringContainsString( 'Only the space owner can post here.', $owner );
		$this->assertStringNotContainsString( 'and moderators', $owner, 'An owner-only space told members that moderators can post.' );

		$this->assertStringContainsString( 'Only the space owner and moderators can post here.', $this->notice( 'mods' ) );

		$this->assertStringContainsString( 'You cannot post here right now.', $this->notice( 'members' ) );
	}
}
