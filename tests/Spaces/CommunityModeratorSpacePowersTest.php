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
}
