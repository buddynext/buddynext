<?php // phpcs:disable WordPress.Files.FileName.NotHyphenatedLowercase,WordPress.Files.FileName.InvalidClassFileName -- PSR-4 naming used throughout this plugin.
/**
 * A space's membership is run by its own team and WordPress administrators.
 *
 * Community moderators work reports from every space in Community Admin; they
 * do not approve or remove inside a space they are not part of, the same line
 * as who may see inside a private space (card 10322714806, phase 2). Banning is
 * the one exception: a site moderator may ban and unban a member below them in
 * any space, never the space owner (owner decision, card 10553074873).
 *
 * @package BuddyNext\Tests\Spaces
 * @since 1.2.6
 */

declare(strict_types=1);

namespace BuddyNext\Tests\Spaces;

use BuddyNext\Spaces\SpaceMemberService;
use BuddyNext\Spaces\SpaceService;
use WP_UnitTestCase;

/**
 * Locks who moderates inside a space.
 */
class CommunityModeratorSpacePowersTest extends WP_UnitTestCase {

	/**
	 * A verified member holding a community role.
	 *
	 * @param string $role Community role.
	 * @param string $wp   WordPress role.
	 * @return int
	 */
	private function member( string $role = 'member', string $wp = 'subscriber' ): int {
		$id = self::factory()->user->create( array( 'role' => $wp ) );
		update_user_meta( $id, 'bn_community_role', $role );
		update_user_meta( $id, 'bn_email_verified', '1' );
		return $id;
	}

	/**
	 * The space moderator and a WordPress administrator ban; a community
	 * moderator from outside the space does not, and nobody bans the owner.
	 *
	 * @return void
	 */
	public function test_space_membership_stays_with_the_space_team(): void {
		$owner    = $this->member();
		$members  = new SpaceMemberService();
		$space_id = ( new SpaceService() )->create(
			$owner,
			array(
				'name' => 'Riverside Allotment Growers',
				'slug' => 'riverside-allotment-growers',
				'type' => 'private',
			)
		);
		$this->assertIsInt( $space_id );

		$space_mod = $this->member();
		$members->join( $space_id, $space_mod );
		$this->assertTrue( $members->change_role( $space_id, $space_mod, 'moderator', $owner ) );

		$spammer = $this->member();
		$members->join( $space_id, $spammer );
		$this->assertTrue( $members->ban_from_space( $space_id, $spammer, $space_mod, 'Posting payday-loan links' ) );

		$second = $this->member();
		$members->join( $space_id, $second );
		$this->assertTrue( $members->ban_from_space( $space_id, $second, $this->member( 'member', 'administrator' ) ) );
		$this->assertWPError( $members->ban_from_space( $space_id, $owner, $space_mod ), 'The owner is never banned.' );
	}

	/**
	 * A space moderator keeps the members below them in order but cannot ban or
	 * remove a WordPress administrator, whichever primitive the call comes through.
	 * A peer is fair game and the automated system actor (0) is exempt.
	 *
	 * @return void
	 */
	public function test_space_moderator_cannot_sanction_someone_who_outranks_them(): void {
		$owner    = $this->member();
		$members  = new SpaceMemberService();
		$space_id = ( new SpaceService() )->create(
			$owner,
			array(
				'name' => 'Harbour Road Swimmers',
				'slug' => 'harbour-road-swimmers',
				'type' => 'open',
			)
		);
		$this->assertIsInt( $space_id );

		$space_mod = $this->member();
		$members->join( $space_id, $space_mod );
		$this->assertTrue( $members->change_role( $space_id, $space_mod, 'moderator', $owner ) );

		$admin = $this->member( 'member', 'administrator' );
		$members->join( $space_id, $admin );

		$banned = $members->ban_from_space( $space_id, $admin, $space_mod );
		$this->assertWPError( $banned );
		$this->assertSame( 'forbidden', $banned->get_error_code() );
		$this->assertTrue( $members->is_member( $space_id, $admin ), 'The administrator is still in the space.' );

		$peer = $this->member();
		$members->join( $space_id, $peer );
		$this->assertTrue( $members->ban_from_space( $space_id, $peer, $space_mod ), 'A peer is not above the moderator.' );

		$other = $this->member();
		$members->join( $space_id, $other );
		$this->assertTrue( $members->ban_from_space( $space_id, $other, 0 ), 'Automated moderation has no rank to compare.' );

		wp_set_current_user( $space_mod );
		$request = new \WP_REST_Request( 'DELETE', '/buddynext/v1/spaces/' . $space_id . '/members/' . $admin );
		$request->set_param( 'id', $space_id );
		$request->set_param( 'user_id', $admin );
		$removed = ( new \BuddyNext\Spaces\SpaceController() )->remove_member( $request );
		$this->assertWPError( $removed );
		$this->assertSame( 'forbidden', $removed->get_error_code() );
		$this->assertTrue( $members->is_member( $space_id, $admin ) );
	}
	/**
	 * A space with an owner and one ordinary member.
	 *
	 * @param string $slug Space slug.
	 * @return array{0:int,1:int,2:int} Space id, owner id, member id.
	 */
	private function space_with_member( string $slug ): array {
		$owner    = $this->member();
		$space_id = ( new SpaceService() )->create(
			$owner,
			array(
				'name' => ucwords( str_replace( '-', ' ', $slug ) ),
				'slug' => $slug,
				'type' => 'open',
			)
		);
		$this->assertIsInt( $space_id );
		$member = $this->member();
		( new SpaceMemberService() )->join( $space_id, $member );
		return array( $space_id, $owner, $member );
	}

	/**
	 * Dispatch a REST request as a user (0 = logged out).
	 *
	 * @param string               $method Method.
	 * @param string               $route  Route under buddynext/v1.
	 * @param array<string, mixed> $params Params.
	 * @param int                  $as     User.
	 * @return \WP_REST_Response
	 */
	private function rest( string $method, string $route, array $params, int $as ): \WP_REST_Response {
		// A fresh server fires rest_api_init again: the hook reset between tests drops
		// the Space existence gate a server built by an earlier test had added.
		$GLOBALS['wp_rest_server'] = null;
		wp_set_current_user( $as );
		$request = new \WP_REST_Request( $method, '/buddynext/v1' . $route );
		foreach ( $params as $key => $value ) {
			$request->set_param( $key, $value );
		}
		return rest_do_request( $request );
	}

	/**
	 * A site moderator bans and unbans in a space they hold no role in, and both
	 * are logged against them.
	 *
	 * @return void
	 */
	public function test_site_moderator_bans_and_unbans_in_any_space(): void {
		list( $space_id, , $member ) = $this->space_with_member( 'canal-path-runners' );
		$site_mod                    = $this->member( 'moderator' );
		$members                     = new SpaceMemberService();

		$this->assertTrue( $members->ban_from_space( $space_id, $member, $site_mod, 'Spam links' ) );
		$this->assertTrue( $members->is_banned_from_space( $space_id, $member ) );
		$this->assertTrue( $members->unban_from_space( $space_id, $member, $site_mod ) );
		$this->assertFalse( $members->is_banned_from_space( $space_id, $member ) );

		global $wpdb;
		$logged = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}bn_mod_log WHERE actor_id = %d AND action = 'space_ban' AND target_user_id = %d", $site_mod, $member ) );
		$this->assertSame( 1, $logged, 'The ban is in the moderation log under the site moderator.' );
	}

	/**
	 * A site moderator never bans the space owner in their own space, a
	 * WordPress administrator, a community admin, or a peer moderator.
	 *
	 * @return void
	 */
	public function test_site_moderator_cannot_ban_owner_admin_or_peer(): void {
		list( $space_id, $owner ) = $this->space_with_member( 'hilltop-chess-club' );
		$site_mod                 = $this->member( 'moderator' );
		$members                  = new SpaceMemberService();

		foreach (
			array(
				'the space owner'      => $owner,
				'a WordPress admin'    => $this->member( 'member', 'administrator' ),
				'a community admin'    => $this->member( 'admin' ),
				'a peer moderator'     => $this->member( 'moderator' ),
			) as $who => $target
		) {
			if ( $target !== $owner ) {
				$members->join( $space_id, $target );
			}
			$result = $members->ban_from_space( $space_id, $target, $site_mod );
			$this->assertWPError( $result, "A site moderator cannot ban $who." );
			$this->assertFalse( $members->is_banned_from_space( $space_id, $target ), "$who is not banned." );
		}
		$this->assertFalse( $members->site_ban_allowed( $site_mod, $site_mod ), 'Nobody bans themselves through the site path.' );
	}

	/**
	 * The ban routes: a site moderator passes in any space, a space moderator
	 * keeps their own space only, a plain member is refused and a guest is
	 * asked to log in. The member's bans list follows the same line.
	 *
	 * @return void
	 */
	public function test_ban_routes_by_role(): void {
		list( $space_id, $owner, $member ) = $this->space_with_member( 'northside-book-swap' );
		list( $other_id )                  = $this->space_with_member( 'quayside-photo-walks' );
		$members                           = new SpaceMemberService();
		$space_mod                         = $this->member();
		$members->join( $space_id, $space_mod );
		$this->assertTrue( $members->change_role( $space_id, $space_mod, 'moderator', $owner ) );
		$site_mod = $this->member( 'moderator' );
		$plain    = $this->member();

		$this->assertSame( 401, $this->rest( 'POST', "/spaces/$space_id/bans", array( 'user_id' => $member ), 0 )->get_status() );
		$this->assertSame( 403, $this->rest( 'POST', "/spaces/$space_id/bans", array( 'user_id' => $member ), $plain )->get_status() );
		$this->assertSame( 403, $this->rest( 'POST', "/spaces/$other_id/bans", array( 'user_id' => $member ), $space_mod )->get_status(), 'A space moderator has no power in another space.' );
		$this->assertSame( 403, $this->rest( 'POST', "/spaces/$space_id/bans", array( 'user_id' => $owner ), $site_mod )->get_status(), 'Never the owner in their own space.' );

		$this->assertSame( 200, $this->rest( 'POST', "/spaces/$space_id/bans", array( 'user_id' => $member ), $site_mod )->get_status() );
		$listed = $this->rest( 'GET', "/users/$member/spaces", array( 'status' => 'banned' ), $site_mod );
		$this->assertSame( 200, $listed->get_status() );
		$this->assertSame( array( $space_id ), array_column( $listed->get_data(), 'id' ) );
		$this->assertSame( 403, $this->rest( 'GET', "/users/$member/spaces", array( 'status' => 'banned' ), $plain )->get_status() );
		$this->assertSame( 401, $this->rest( 'GET', "/users/$member/spaces", array( 'status' => 'banned' ), 0 )->get_status() );

		$this->assertSame( 403, $this->rest( 'DELETE', "/spaces/$space_id/bans/$member", array(), $plain )->get_status() );
		$this->assertSame( 200, $this->rest( 'DELETE', "/spaces/$space_id/bans/$member", array(), $site_mod )->get_status() );
		$this->assertSame( 200, $this->rest( 'POST', "/spaces/$space_id/bans", array( 'user_id' => $member ), $space_mod )->get_status(), 'A space moderator still bans in their own space.' );
		$this->assertSame( 200, $this->rest( 'DELETE', "/spaces/$space_id/bans/$member", array(), $space_mod )->get_status() );
	}

	/**
	 * A member only in a secret Space the moderator is not in, who has blocked the
	 * moderator, still gets a picker row and a working ban: the ban lists ignore
	 * Space visibility, profile privacy and blocks. The row control (reach) and
	 * the picker agree, and owned or archived Spaces are left out of both.
	 *
	 * @return void
	 */
	public function test_bannable_picker_covers_secret_spaces_and_blocks(): void {
		$owner    = $this->member();
		$site_mod = $this->member( 'moderator' );
		$members  = new SpaceMemberService();
		$spaces   = new SpaceService();
		$secret   = $spaces->create(
			$owner,
			array(
				'name' => 'Quiet Fern Circle',
				'slug' => 'quiet-fern-circle',
				'type' => 'secret',
			)
		);
		$this->assertIsInt( $secret );
		global $wpdb;
		// Secret Spaces are invite-only; seat the member directly.
		$seat   = static function ( int $space_id, int $user_id ) use ( $wpdb ): void {
			$wpdb->insert(
				$wpdb->prefix . 'bn_space_members',
				array(
					'space_id'  => $space_id,
					'user_id'   => $user_id,
					'role'      => 'member',
					'status'    => 'active',
					'joined_at' => current_time( 'mysql', true ),
				)
			);
		};
		$member = $this->member();
		$seat( $secret, $member );
		$this->assertTrue( $members->is_member( $secret, $member ) );
		$this->assertTrue( buddynext_service( 'blocks' )->block( $member, $site_mod ) );

		$reach = $members->space_ban_reach( array( $member, $owner ), $site_mod );
		$this->assertSame( array( $member ), $reach['member'], 'The row offers Ban from a Space; the owner of their only Space gets none.' );

		$list = $this->rest( 'GET', "/users/$member/spaces", array( 'status' => 'bannable' ), $site_mod );
		$this->assertSame( 200, $list->get_status() );
		$this->assertSame( array( $secret ), array_column( $list->get_data(), 'id' ), 'The picker lists the secret Space.' );
		$this->assertSame( 403, $this->rest( 'GET', "/users/$member/spaces", array( 'status' => 'bannable' ), $this->member() )->get_status() );
		$this->assertSame( 401, $this->rest( 'GET', "/users/$member/spaces", array( 'status' => 'bannable' ), 0 )->get_status() );

		$this->assertSame( 404, $this->rest( 'GET', "/spaces/$secret", array(), $site_mod )->get_status(), 'The secret Space itself stays hidden from the moderator.' );
		$this->assertSame( 404, $this->rest( 'GET', "/spaces/$secret/bans", array(), $site_mod )->get_status(), 'Reading its ban list stays hidden too: only POST and DELETE open.' );

		// A plain member cannot tell a secret Space from a missing one through the ban route.
		$plain   = $this->member();
		$hidden  = $this->rest( 'POST', "/spaces/$secret/bans", array( 'user_id' => $member ), $plain );
		$missing = $this->rest( 'POST', '/spaces/987654/bans', array( 'user_id' => $member ), $plain );
		$this->assertSame( 404, $hidden->get_status() );
		$this->assertSame( 'space_not_found', $hidden->get_data()['code'] );
		$this->assertSame( array( $missing->get_status(), $missing->get_data()['code'] ), array( $hidden->get_status(), $hidden->get_data()['code'] ), 'A secret Space answers exactly like a missing one.' );
		$this->assertSame( 200, $this->rest( 'POST', "/spaces/$secret/bans", array( 'user_id' => $member ), $site_mod )->get_status(), 'Its ban route does not.' );
		$this->assertTrue( $members->is_banned_from_space( $secret, $member ) );

		// Archived Spaces drop out of both lists together.
		$other = $this->member();
		$seat( $secret, $other );
		$wpdb->update( $wpdb->prefix . 'bn_spaces', array( 'is_archived' => 1 ), array( 'id' => $secret ) );
		$this->assertSame( array(), $members->space_ban_reach( array( $other ), $site_mod )['member'] );
		$this->assertSame( array(), $members->bannable_space_rows( $other ) );
	}

	/**
	 * A site moderator lifts only Space bans placed by someone at or below them;
	 * a ban an administrator placed is out of reach, and the Lift control and
	 * the banned list say so. The Space's own team keeps its power to lift it.
	 *
	 * @return void
	 */
	public function test_site_moderator_cannot_lift_a_space_ban_from_above(): void {
		list( $space_id, $owner, $member ) = $this->space_with_member( 'tidewater-kayak-club' );
		$site_mod                          = $this->member( 'moderator' );
		$admin                             = $this->member( 'member', 'administrator' );
		$members                           = new SpaceMemberService();

		$this->assertTrue( $members->ban_from_space( $space_id, $member, $admin, 'Ban evasion' ) );
		$this->assertSame( array(), $members->space_ban_reach( array( $member ), $site_mod )['banned'], 'No Lift control.' );
		$this->assertSame( array(), $members->banned_space_rows( $member, 50, $site_mod ) );
		$refused = $members->unban_from_space( $space_id, $member, $site_mod );
		$this->assertWPError( $refused );
		$this->assertSame( 403, $refused->get_error_data()['status'] );
		$this->assertSame( 403, $this->rest( 'DELETE', "/spaces/$space_id/bans/$member", array(), $site_mod )->get_status() );
		$this->assertTrue( $members->is_banned_from_space( $space_id, $member ) );

		$this->assertSame( array( $member ), $members->space_ban_reach( array( $member ), $admin )['banned'] );
		$this->assertTrue( $members->unban_from_space( $space_id, $member, $owner ), 'The Space owner still lifts it.' );

		$this->assertTrue( $members->ban_from_space( $space_id, $member, $this->member( 'moderator' ) ) );
		$this->assertSame( array( $member ), $members->space_ban_reach( array( $member ), $site_mod )['banned'], 'A peer\'s ban is liftable.' );
		$this->assertTrue( $members->unban_from_space( $space_id, $member, $site_mod ) );
	}

	/**
	 * An administrator banning a member a site moderator already banned takes the
	 * ban over, so the moderator can no longer lift it. A peer banning again
	 * changes nothing and still succeeds.
	 *
	 * @return void
	 */
	public function test_stronger_re_ban_takes_over_the_ban(): void {
		list( $space_id, , $member ) = $this->space_with_member( 'harbour-rowing-club' );
		$site_mod                    = $this->member( 'moderator' );
		$admin                       = $this->member( 'member', 'administrator' );
		$members                     = new SpaceMemberService();
		global $wpdb;
		$row = static fn() => $wpdb->get_row( $wpdb->prepare( "SELECT banned_by, reason FROM {$wpdb->prefix}bn_space_bans WHERE space_id = %d AND user_id = %d", $space_id, $member ), ARRAY_A );

		$this->assertTrue( $members->ban_from_space( $space_id, $member, $site_mod, 'Spam links' ) );
		$this->assertSame( 200, $this->rest( 'POST', "/spaces/$space_id/bans", array( 'user_id' => $member, 'reason' => 'Ban evasion' ), $admin )->get_status() );
		$this->assertSame( array( 'banned_by' => (string) $admin, 'reason' => 'Ban evasion' ), $row() );
		$this->assertSame( array(), $members->space_ban_reach( array( $member ), $site_mod )['banned'], 'No Lift control for the moderator.' );
		$this->assertSame( 403, $this->rest( 'DELETE', "/spaces/$space_id/bans/$member", array(), $site_mod )->get_status() );
		$this->assertSame( 1, (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}bn_mod_log WHERE actor_id = %d AND action = 'space_ban' AND target_user_id = %d", $admin, $member ) ), 'The takeover is logged as a ban.' );

		$this->assertTrue( $members->ban_from_space( $space_id, $member, $this->member( 'member', 'administrator' ), 'Other' ), 'A peer banning again still succeeds.' );
		$this->assertSame( array( 'banned_by' => (string) $admin, 'reason' => 'Ban evasion' ), $row(), 'and leaves the row as it was.' );
	}

	/**
	 * Banning from a Space that does not exist is a 404 and writes no ban row.
	 *
	 * @return void
	 */
	public function test_ban_from_a_missing_space_is_not_found(): void {
		$site_mod = $this->member( 'moderator' );
		$member   = $this->member();
		$missing  = 987654;

		$result = ( new SpaceMemberService() )->ban_from_space( $missing, $member, $site_mod );
		$this->assertWPError( $result );
		$this->assertSame( 'space_not_found', $result->get_error_code() );
		$this->assertSame( 404, $result->get_error_data()['status'] );
		global $wpdb;
		$this->assertSame( 0, (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}bn_space_bans WHERE space_id = %d", $missing ) ) );
	}
}
