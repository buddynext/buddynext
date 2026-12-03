<?php
/**
 * Points, rank and level follow WB Gamification's own rule when it publishes one.
 *
 * @package BuddyNext\Tests\Bridges
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Bridges;

use BuddyNext\Bridges\GamificationBridge;
use BuddyNext\Core\Installer;

/**
 * Gamification 1.7.1 publishes wb_gam_can_view_standing(), the one answer to "may this viewer see the member's
 * level and points". The data plugin owns that rule, so BuddyNext asks it instead of reading the member's
 * preference row itself; the preference read stays only for older Gamification versions without the function.
 *
 * @covers \BuddyNext\Bridges\GamificationBridge::can_view_points
 */
class GamificationStandingRuleTest extends \WP_UnitTestCase {

	/**
	 * Define the partner's function once, as a stand-in the test drives through $GLOBALS.
	 *
	 * With no override it answers the way Gamification does (the member, an administrator, or show_rank on), so
	 * other tests that only set show_rank keep their meaning whatever order the suite runs in.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();
		Installer::run();
		if ( ! function_exists( 'wb_gam_can_view_standing' ) ) {
			// phpcs:ignore Squiz.PHP.Eval.Discouraged -- a stand-in for the partner function, which is not loaded in these tests.
			eval(
				'function wb_gam_can_view_standing( int $user_id ): bool {
					if ( isset( $GLOBALS["wb_gam_test"]["standing_rule"][ $user_id ] ) ) {
						return (bool) $GLOBALS["wb_gam_test"]["standing_rule"][ $user_id ];
					}
					$viewer = get_current_user_id();
					return $viewer === $user_id || ( $viewer > 0 && user_can( $viewer, "manage_options" ) ) || ( $GLOBALS["wb_gam_test"]["show_rank"][ $user_id ] ?? true );
				}'
			);
		}
	}

	/**
	 * Clear the overrides.
	 *
	 * @return void
	 */
	public function tear_down(): void {
		unset( $GLOBALS['wb_gam_test']['standing_rule'], $GLOBALS['wb_gam_test']['show_rank'] );
		parent::tear_down();
	}

	/**
	 * The partner says no while the preference row says yes: the partner wins.
	 *
	 * @return void
	 */
	public function test_the_partner_rule_hides_what_it_hides(): void {
		$member = self::factory()->user->create();
		$viewer = self::factory()->user->create();
		wp_set_current_user( $viewer );

		$this->assertTrue( GamificationBridge::can_view_points( $member ), 'Fixture is wrong: points show by default.' );

		$GLOBALS['wb_gam_test']['standing_rule'][ $member ] = false;
		$this->assertFalse( GamificationBridge::can_view_points( $member ), 'BuddyNext showed points the partner rule hides.' );
	}

	/**
	 * The partner says yes: BuddyNext does not add a second, stricter rule of its own.
	 *
	 * @return void
	 */
	public function test_the_partner_rule_shows_what_it_shows(): void {
		$member = self::factory()->user->create();
		$viewer = self::factory()->user->create();
		wp_set_current_user( $viewer );

		$GLOBALS['wb_gam_test']['show_rank'][ $member ]     = false;
		$GLOBALS['wb_gam_test']['standing_rule'][ $member ] = true;
		$this->assertTrue( GamificationBridge::can_view_points( $member ) );
	}

	/**
	 * The member always sees their own standing, whatever the rule says for others.
	 *
	 * @return void
	 */
	public function test_the_member_always_sees_their_own(): void {
		$member = self::factory()->user->create();
		wp_set_current_user( $member );
		$GLOBALS['wb_gam_test']['standing_rule'][ $member ] = false;

		$this->assertTrue( GamificationBridge::can_view_points( $member ) );
	}
}
