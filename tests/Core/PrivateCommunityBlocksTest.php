<?php
/**
 * A private community is closed on ordinary pages too: blocks, shortcodes and widgets.
 *
 * @package BuddyNext\Tests\Core
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Core;

use BuddyNext\Core\PrivateCommunity;

/**
 * Blocks, shortcodes, widgets and the partner answer.
 *
 * @covers \BuddyNext\Core\PrivateCommunity::close_block
 * @covers \BuddyNext\Core\PrivateCommunity::close_shortcode
 * @covers \BuddyNext\Core\PrivateCommunity::close_widget
 * @covers \BuddyNext\Core\PrivateCommunity::can_access_user
 */
class PrivateCommunityBlocksTest extends \WP_UnitTestCase {

	/**
	 * Restore.
	 *
	 * @return void
	 */
	public function tear_down(): void {
		delete_option( PrivateCommunity::OPTION );
		remove_all_filters( 'buddynext_private_community_can_access' );
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/**
	 * Which of the given blocks are replaced by the "private" line for this visitor.
	 *
	 * @param string[] $names Block names.
	 * @return string[]
	 */
	private function closed( array $names ): array {
		return array_values( array_filter( $names, static fn( string $name ): bool => null !== PrivateCommunity::close_block( null, array( 'blockName' => $name ) ) ) );
	}

	/**
	 * Every block that can name a member, a post or a Space is closed to a guest, a new one included.
	 *
	 * @return void
	 */
	public function test_a_guest_sees_no_community_block(): void {
		$community = array( 'buddynext/activity-feed', 'buddynext/community-activity', 'buddynext/member-directory', 'buddynext/members-showcase', 'buddynext/member-card', 'buddynext/profile-header', 'buddynext/profile-fields', 'buddynext/space-directory', 'buddynext/spaces-showcase', 'buddynext/space-card', 'buddynext/trending-hashtags', 'buddynext/a-future-block', 'wb-gamification/leaderboard', 'mvs/explore-feed' );
		$open      = array( 'buddynext/membership-pricing', 'buddynext/header-user-menu', 'buddynext/search-bar', 'mvs/pro-document-embed', 'core/paragraph', 'woocommerce/checkout' );

		$this->assertSame( array(), $this->closed( $community ), 'Community open: nothing changes.' );

		update_option( PrivateCommunity::OPTION, 1 );
		$this->assertSame( $community, $this->closed( $community ) );
		$this->assertSame( array(), $this->closed( $open ), 'What a guest needs to join, and other plugins, stay.' );
		$this->assertStringContainsString( 'This community is private.', render_block( array( 'blockName' => 'buddynext/activity-feed', 'attrs' => array(), 'innerBlocks' => array(), 'innerHTML' => '', 'innerContent' => array() ) ), 'Wired to WordPress.' );

		wp_set_current_user( self::factory()->user->create() );
		$this->assertSame( array(), $this->closed( $community ), 'A member sees them.' );
		add_filter( 'buddynext_private_community_can_access', '__return_false' );
		$this->assertSame( $community, $this->closed( $community ), 'A member the wall refuses sees what a guest sees.' );
	}

	/**
	 * Shortcodes and widgets follow the same rule.
	 *
	 * @return void
	 */
	public function test_shortcodes_and_widgets_follow(): void {
		update_option( PrivateCommunity::OPTION, 1 );
		foreach ( array( 'buddynext_activity', 'buddynext_people', 'buddynext_spaces', 'buddynext_search', 'wb_gam_leaderboard', 'mvs_documents' ) as $tag ) {
			$this->assertIsString( PrivateCommunity::close_shortcode( false, $tag ), $tag );
		}
		foreach ( array( 'buddynext_auth', 'buddynext_membership_pricing', 'buddynext_members_only', 'mvs_document', 'gallery' ) as $tag ) {
			$this->assertFalse( PrivateCommunity::close_shortcode( false, $tag ), $tag );
		}
		$this->assertFalse( PrivateCommunity::close_widget( array( 'title' => 'x' ), new \BuddyNext\Widgets\RecentActivityWidget() ) );
		$this->assertIsArray( PrivateCommunity::close_widget( array( 'title' => 'x' ), new \WP_Widget_Text() ) );
	}

	/**
	 * While the community is open, the membership rule does not lock a member out of a partner with its own
	 * private setting, and a partner's refusal is never turned into access.
	 *
	 * @return void
	 */
	public function test_an_open_community_leaves_the_partner_answer_alone(): void {
		$member = self::factory()->user->create();
		wp_set_current_user( $member );
		add_filter( 'buddynext_private_community_can_access', '__return_false' );

		$this->assertTrue( PrivateCommunity::can_access_user( true, $member ), 'Open: the partner lets them in.' );
		$this->assertFalse( PrivateCommunity::can_access_user( false, $member ), 'Open: a refusal stays.' );
		update_option( PrivateCommunity::OPTION, 1 );
		$this->assertFalse( PrivateCommunity::can_access_user( true, $member ), 'Private: refused.' );
		remove_all_filters( 'buddynext_private_community_can_access' );
		$this->assertFalse( PrivateCommunity::can_access_user( false, $member ), 'Private: a refusal stays.' );
	}
}
