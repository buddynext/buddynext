<?php
/**
 * The leaderboard lists members by the member lists' one listing rule: a member
 * who turned off "Show me in the member directory", or whose profile is "Only
 * me", is not on it.
 *
 * @package BuddyNext\Tests\Bridges
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Bridges;

use BuddyNext\Bridges\GamificationBridge;
use BuddyNext\Core\Installer;

/**
 * @covers \BuddyNext\Bridges\GamificationBridge::leaderboard_skips_hidden
 */
class LeaderboardListingRuleTest extends \WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		Installer::run();
	}

	public function test_members_off_the_directory_are_off_the_board(): void {
		global $wpdb;

		$listed   = (int) self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$opted    = (int) self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$only_me  = (int) self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$privacy  = buddynext_service( 'privacy' );
		update_user_meta( $opted, 'bn_privacy_show_in_directory', '0' );
		$privacy->set_preference( $only_me, 'profile_visibility', 'private' );

		[ $sql, $values ] = ( new GamificationBridge() )->leaderboard_skips_hidden( array( ' AND 1 = 1', array() ), 'lb' );
		$this->assertSame( array(), $values );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		$ids = array_map( 'intval', $wpdb->get_col( "SELECT lb.user_id FROM ( SELECT ID AS user_id FROM {$wpdb->users} WHERE ID IN ( {$listed}, {$opted}, {$only_me} ) ) lb WHERE 1 = 1 {$sql}" ) );

		$this->assertSame( array( $listed ), $ids );
	}
}
