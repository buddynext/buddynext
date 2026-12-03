<?php
/**
 * Guard for "Show my level and points on my profile" (cards 10549331054, 10568585617).
 *
 * @package BuddyNext\Tests\Profile
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Profile;

use BuddyNext\Core\Installer;
use BuddyNext\Profile\GamificationAchievements;

/**
 * A member who switches the choice off hides points, rank and level from a guest and from other members, on the
 * Achievements tab (SSR) and on the REST achievements route the app reads. The member and an administrator keep
 * seeing them. Fails on code before f74ff586, where only profile privacy was checked.
 *
 * @covers \BuddyNext\Profile\GamificationAchievements
 * @covers \BuddyNext\Bridges\GamificationBridge::can_view_points
 */
class ShowPointsChoiceGuardTest extends \WP_UnitTestCase {

	/**
	 * The member who hides their standing.
	 *
	 * @var int
	 */
	private int $member;

	/**
	 * A member who switched the choice off, with points so the tiles have something to show.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();
		Installer::run();
		if ( ! class_exists( '\\WBGam\\Engine\\MemberPrefs' ) ) {
			// phpcs:ignore Squiz.PHP.Eval.Discouraged -- a stand-in for the partner class, which is not loaded in these tests.
			eval( 'namespace WBGam\\Engine; class MemberPrefs { public static function get( $id ) { return array( "show_rank" => $GLOBALS["wb_gam_test"]["show_rank"][ $id ] ?? true ); } }' );
		}
		$this->member                                      = self::factory()->user->create();
		$GLOBALS['wb_gam_test']['points'][ $this->member ] = 120;
	}

	/**
	 * Clear the partner stand-in data.
	 *
	 * @return void
	 */
	public function tear_down(): void {
		unset( $GLOBALS['wb_gam_test']['show_rank'], $GLOBALS['wb_gam_test']['points'][ $this->member ] );
		parent::tear_down();
	}

	/**
	 * The REST `standing` list and the SSR standing strip, as one viewer sees them.
	 *
	 * @param int $viewer Viewer, 0 for a guest.
	 * @return array{rest: array, ssr: string}
	 */
	private function seen_by( int $viewer ): array {
		wp_set_current_user( $viewer );
		$data = (array) rest_get_server()->dispatch( new \WP_REST_Request( 'GET', '/buddynext/v1/users/' . $this->member . '/achievements' ) )->get_data();
		ob_start();
		( new GamificationAchievements() )->render_panel( $this->member );
		return array(
			'rest' => (array) ( $data['standing'] ?? array() ),
			'ssr'  => (string) ob_get_clean(),
		);
	}

	/**
	 * Choice off: guest and member B see nothing; the member and an administrator still see the tiles.
	 *
	 * @return void
	 */
	public function test_choice_off_hides_standing_from_guest_and_members_only(): void {
		$member_b = self::factory()->user->create();
		$admin    = self::factory()->user->create( array( 'role' => 'administrator' ) );

		$this->assertNotEmpty( $this->seen_by( $member_b )['rest'], 'Fixture is wrong: standing shows by default.' );

		$GLOBALS['wb_gam_test']['show_rank'][ $this->member ] = false;

		foreach ( array( 'guest' => 0, 'member B' => $member_b ) as $who => $viewer ) {
			$seen = $this->seen_by( $viewer );
			$this->assertSame( array(), $seen['rest'], "REST standing leaked to the {$who}." );
			$this->assertStringNotContainsString( 'bn-achievements__standing', $seen['ssr'], "The standing strip leaked to the {$who}." );
		}
		foreach ( array( 'member' => $this->member, 'administrator' => $admin ) as $who => $viewer ) {
			$seen = $this->seen_by( $viewer );
			$this->assertNotEmpty( $seen['rest'], "The {$who} lost the REST standing." );
			$this->assertStringContainsString( 'bn-achievements__standing', $seen['ssr'], "The {$who} lost the standing strip." );
		}
	}
}
