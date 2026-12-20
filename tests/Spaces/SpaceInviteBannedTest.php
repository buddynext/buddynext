<?php // phpcs:disable Squiz.Commenting.FunctionComment.Missing -- concise, self-describing test methods.
/**
 * A ban wins over an invitation (card 10624570418). Inviting a banned member is
 * refused, named only to an inviter who can read the ban list; the invite picker
 * leaves banned members out for that inviter; and an `invited` row already sitting
 * beside a ban reads as banned, so the member never sees a dead Accept button.
 *
 * @package BuddyNext\Tests\Spaces
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Spaces;

use BuddyNext\Core\Installer;
use BuddyNext\Spaces\SpaceMemberService;
use BuddyNext\Spaces\SpaceService;
use WP_REST_Request;

/**
 * @covers \BuddyNext\Spaces\SpaceController::invite_member
 * @covers \BuddyNext\Spaces\SpaceMemberService::invite
 * @covers \BuddyNext\Spaces\SpaceMemberService::get_status
 * @covers \BuddyNext\Spaces\SpaceMemberService::membership_map
 * @covers \BuddyNext\Profile\MemberDirectoryService::list_members
 */
class SpaceInviteBannedTest extends \WP_Test_REST_TestCase {

	private int $owner;
	private int $space_id;
	private int $banned;
	private SpaceMemberService $members;

	public function set_up(): void {
		parent::set_up();
		Installer::run();

		$this->members  = new SpaceMemberService();
		$this->owner    = self::factory()->user->create();
		$this->space_id = (int) ( new SpaceService() )->create(
			$this->owner,
			array(
				'name' => 'Ban room',
				'slug' => 'ban-room',
				'type' => 'open',
			)
		);
		$this->banned   = self::factory()->user->create( array( 'display_name' => 'Zqban Banned' ) );
		$this->members->join( $this->space_id, $this->banned );
		$this->assertTrue( $this->members->ban_from_space( $this->space_id, $this->banned, $this->owner ) );
	}

	private function invite_as( int $inviter ): \WP_REST_Response {
		wp_set_current_user( $inviter );
		$request = new WP_REST_Request( 'POST', "/buddynext/v1/spaces/{$this->space_id}/invite" );
		$request->set_body_params( array( 'user_id' => $this->banned ) );
		return rest_do_request( $request );
	}

	public function test_owner_is_told_the_member_is_banned_and_no_invite_row_is_written(): void {
		$res = $this->invite_as( $this->owner );

		$this->assertSame( 409, $res->get_status(), wp_json_encode( $res->get_data() ) );
		$this->assertSame( 'space_banned', $res->get_data()['code'] );
		$this->assertNotSame( 'invited', $this->members->get_status( $this->space_id, $this->banned ) );
	}

	// A member allowed to invite cannot read the ban list, so the ban is not named to them.
	public function test_lesser_inviter_gets_the_neutral_refusal(): void {
		$member = self::factory()->user->create();
		$this->members->join( $this->space_id, $member );
		add_filter( 'buddynext_space_can_invite', '__return_true' );

		$res = $this->invite_as( $member );

		remove_filter( 'buddynext_space_can_invite', '__return_true' );
		$this->assertSame( 409, $res->get_status(), wp_json_encode( $res->get_data() ) );
		$this->assertSame( 'invite_not_sent', $res->get_data()['code'] );
	}

	// Rows already on sites: an `invited` row written beside the ban before this fix.
	public function test_stale_invite_row_beside_a_ban_reads_banned(): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$wpdb->insert(
			$wpdb->prefix . 'bn_space_members',
			array(
				'space_id'  => $this->space_id,
				'user_id'   => $this->banned,
				'role'      => 'member',
				'status'    => 'invited',
				'joined_at' => current_time( 'mysql', true ),
			)
		);
		wp_cache_flush();

		// The space home's invite banner reads get_status(); the app reads membership_status.
		$this->assertSame( 'banned', $this->members->get_status( $this->space_id, $this->banned ) );
		$this->assertSame( 'banned', $this->members->membership_map( $this->banned, array( $this->space_id ) )[ $this->space_id ]['status'] ?? null );

		wp_set_current_user( $this->banned );
		$res = rest_do_request( new WP_REST_Request( 'GET', "/buddynext/v1/spaces/{$this->space_id}" ) );
		$this->assertSame( 200, $res->get_status() );
		$this->assertSame( 'banned', $res->get_data()['membership_status'] ?? null );
	}

	private function picker_ids( int $viewer ): array {
		wp_set_current_user( $viewer );
		$req = new WP_REST_Request( 'GET', '/buddynext/v1/members' );
		$req->set_param( 'search', 'Zqban' );
		$req->set_param( 'exclude_space', $this->space_id );
		$data = (array) rest_do_request( $req )->get_data();
		return array_map( static fn( $i ) => (int) $i['user_id'], (array) ( $data['items'] ?? array() ) );
	}

	public function test_owner_picker_leaves_out_the_banned_member(): void {
		$this->assertNotContains( $this->banned, $this->picker_ids( $this->owner ) );
	}

	// A viewer who cannot read the ban list must not learn of it from a missing name.
	public function test_picker_keeps_banned_member_for_a_viewer_without_the_ban_list(): void {
		$member = self::factory()->user->create();
		$this->members->join( $this->space_id, $member );
		$this->assertContains( $this->banned, $this->picker_ids( $member ) );
	}
}
