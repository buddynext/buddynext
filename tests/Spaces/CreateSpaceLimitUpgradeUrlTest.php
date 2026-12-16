<?php
/**
 * A plan-limit refusal on create keeps the upgrade_url a filter attached.
 *
 * @package BuddyNext\Tests\Spaces
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Spaces;

use BuddyNext\Core\Installer;
use BuddyNext\REST\Router;
use WP_REST_Request;
use WP_REST_Server;

/**
 * @covers \BuddyNext\Spaces\SpaceController
 */
class CreateSpaceLimitUpgradeUrlTest extends \WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		Installer::run();

		global $wp_rest_server;
		$wp_rest_server = new WP_REST_Server();
		( new Router() )->register();
		do_action( 'rest_api_init' );
	}

	public function tear_down(): void {
		global $wp_rest_server;
		$wp_rest_server = null;
		remove_all_filters( 'buddynext_plan_limit_error' );
		parent::tear_down();
	}

	public function test_limit_refusal_keeps_the_upgrade_url_in_data(): void {
		global $wpdb;
		$member = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		update_option( 'buddynext_space_max_per_member', 1 );
		$wpdb->insert(
			$wpdb->prefix . 'bn_spaces',
			array(
				'name'       => 'Owned',
				'slug'       => 'owned-' . wp_generate_password( 6, false ),
				'type'       => 'open',
				'owner_id'   => $member,
				'created_at' => current_time( 'mysql', true ),
			)
		);

		// What Pro's EntitlementGates::gate_limit_error() does.
		add_filter(
			'buddynext_plan_limit_error',
			static function ( \WP_Error $error ): \WP_Error {
				$data                = (array) $error->get_error_data();
				$data['upgrade_url'] = 'https://example.test/plans/';
				return new \WP_Error( $error->get_error_code(), 'You can create 1 space.', $data );
			}
		);

		wp_set_current_user( $member );
		$request = new WP_REST_Request( 'POST', '/buddynext/v1/spaces' );
		$request->set_param( 'name', 'One too many' );
		$data = rest_get_server()->dispatch( $request )->get_data();

		$this->assertSame( 'max_spaces_per_member', $data['code'] );
		$this->assertSame( 'https://example.test/plans/', $data['data']['upgrade_url'] ?? null );
		$this->assertSame( 422, $data['data']['status'] );
		$this->assertSame( array(), $data['data']['params'] );
	}

	public function test_an_archived_space_does_not_count_toward_the_cap(): void {
		$member = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		update_option( 'buddynext_space_max_per_member', 1 );
		$spaces = buddynext_service( 'spaces' );

		$first = $spaces->create( $member, array( 'name' => 'First space', 'slug' => 'first-space' ) );
		$this->assertIsInt( $first );
		$this->assertTrue( $spaces->archive( $first, $member ) );

		$second = $spaces->create( $member, array( 'name' => 'Second space', 'slug' => 'second-space' ) );
		$this->assertIsInt( $second, 'With the first archived, the member is under the cap.' );
		$this->assertInstanceOf( \WP_Error::class, $spaces->create( $member, array( 'name' => 'Third space', 'slug' => 'third-space' ) ), 'The live one counts.' );
	}

	public function test_sub_spaces_do_not_count_toward_the_member_cap(): void {
		// A member capped at one space runs one parent with sub-spaces; "Maximum sub-spaces per parent" governs those.
		$member = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		update_option( 'buddynext_space_max_per_member', 1 );
		update_option( 'buddynext_space_allow_sub', '1' );
		$spaces = buddynext_service( 'spaces' );

		$parent = $spaces->create( $member, array( 'name' => 'Artists United', 'slug' => 'artists-united' ) );
		$this->assertIsInt( $parent );

		$this->assertIsInt( $spaces->create( $member, array( 'name' => 'Painters', 'slug' => 'painters', 'parent_id' => $parent ) ), 'A sub-space of their own space is allowed at the cap.' );
		$this->assertIsInt( $spaces->create( $member, array( 'name' => 'Sculptors', 'slug' => 'sculptors', 'parent_id' => $parent ) ), 'Sub-spaces do not use up the cap.' );

		$refused = $spaces->create( $member, array( 'name' => 'Second community', 'slug' => 'second-community' ) );
		$this->assertInstanceOf( \WP_Error::class, $refused, 'A second top-level space is still over the cap.' );
		$this->assertSame( 'max_spaces_per_member', $refused->get_error_code() );
	}

	public function test_a_sub_space_cannot_be_moved_to_the_top_level_past_the_cap(): void {
		$member = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		update_option( 'buddynext_space_max_per_member', 1 );
		update_option( 'buddynext_space_allow_sub', '1' );
		$spaces = buddynext_service( 'spaces' );
		$parent = $spaces->create( $member, array( 'name' => 'Hub', 'slug' => 'cap-hub' ) );
		$child  = $spaces->create( $member, array( 'name' => 'Room', 'slug' => 'cap-room', 'parent_id' => $parent ) );
		$this->assertIsInt( $child );

		$moved = $spaces->update( $child, $member, array( 'parent_id' => 0 ) );
		$this->assertInstanceOf( \WP_Error::class, $moved, 'Detaching would make a second top-level space.' );
		$this->assertSame( 'max_spaces_per_member', $moved->get_error_code() );
		$this->assertSame( $parent, (int) ( $spaces->get( $child )['parent_id'] ?? 0 ), 'The sub-space stays where it was.' );

		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->assertNotInstanceOf( \WP_Error::class, $spaces->update( $child, $admin, array( 'parent_id' => 0 ) ), 'An admin may still do it.' );
	}

	public function test_restoring_an_archived_space_respects_the_cap(): void {
		$member = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		update_option( 'buddynext_space_max_per_member', 1 );
		$spaces = buddynext_service( 'spaces' );
		$old = $spaces->create( $member, array( 'name' => 'Old', 'slug' => 'cap-old' ) );
		$this->assertTrue( $spaces->archive( $old, $member ) );
		$this->assertIsInt( $spaces->create( $member, array( 'name' => 'New', 'slug' => 'cap-new' ) ) );

		$restored = $spaces->unarchive( $old, $member );
		$this->assertInstanceOf( \WP_Error::class, $restored, 'Restoring would make a second top-level space.' );
		$this->assertSame( 'max_spaces_per_member', $restored->get_error_code() );
	}

	public function test_deleting_a_parent_cannot_push_its_sub_spaces_past_the_cap(): void {
		$member = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		update_option( 'buddynext_space_max_per_member', 1 );
		update_option( 'buddynext_space_allow_sub', '1' );
		$spaces = buddynext_service( 'spaces' );
		$parent = $spaces->create( $member, array( 'name' => 'Hub', 'slug' => 'del-hub' ) );
		$spaces->create( $member, array( 'name' => 'Room A', 'slug' => 'del-room-a', 'parent_id' => $parent ) );
		$spaces->create( $member, array( 'name' => 'Room B', 'slug' => 'del-room-b', 'parent_id' => $parent ) );

		$deleted = $spaces->delete( $parent, $member );
		$this->assertInstanceOf( \WP_Error::class, $deleted, 'Two sub-spaces would become two top-level spaces.' );
		$this->assertSame( 'max_spaces_per_member', $deleted->get_error_code() );
		$this->assertNotNull( $spaces->get( $parent ), 'Nothing is deleted.' );
	}

	public function test_deleting_a_parent_with_one_sub_space_stays_within_the_cap(): void {
		$member = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		update_option( 'buddynext_space_max_per_member', 1 );
		update_option( 'buddynext_space_allow_sub', '1' );
		$spaces = buddynext_service( 'spaces' );
		$parent = $spaces->create( $member, array( 'name' => 'Solo', 'slug' => 'del-solo' ) );
		$spaces->create( $member, array( 'name' => 'Only room', 'slug' => 'del-only-room', 'parent_id' => $parent ) );

		$this->assertNotInstanceOf( \WP_Error::class, $spaces->delete( $parent, $member ), 'The parent leaves as its one sub-space arrives.' );
	}

	public function test_a_space_cannot_be_handed_to_a_member_at_the_cap(): void {
		$giver    = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$receiver = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		update_option( 'buddynext_space_max_per_member', 1 );
		$spaces = buddynext_service( 'spaces' );
		$given  = $spaces->create( $giver, array( 'name' => 'Gift', 'slug' => 'xfer-gift' ) );
		$spaces->create( $receiver, array( 'name' => 'Own', 'slug' => 'xfer-own' ) );

		// The REST route calls assign_owner(); the deprecated transfer_ownership() forwards to it.
		$moved = $spaces->assign_owner( $given, $receiver, $giver );
		$this->assertInstanceOf( \WP_Error::class, $moved, 'The receiver already runs their one space.' );
		$this->assertSame( 'max_spaces_per_member', $moved->get_error_code() );
		$this->assertSame( $giver, (int) $spaces->get( $given )['owner_id'] );
		$this->assertTrue( $spaces->assign_owner( $given, $receiver ), 'Succession (no actor) is exempt.' );
	}

	public function test_another_members_cap_never_blocks_the_owners_delete(): void {
		$owner = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$mod   = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		update_option( 'buddynext_space_allow_sub', '1' );
		$spaces = buddynext_service( 'spaces' );
		$parent = $spaces->create( $owner, array( 'name' => 'Shared', 'slug' => 'del-shared' ) );
		$spaces->create( $mod, array( 'name' => 'Mod own', 'slug' => 'del-mod-own' ) );
		global $wpdb;
		// A sub-space the moderator owns under the owner's space.
		$sub = $spaces->create( $owner, array( 'name' => 'Mod room', 'slug' => 'del-mod-room', 'parent_id' => $parent ) );
		$wpdb->update( $wpdb->prefix . 'bn_spaces', array( 'owner_id' => $mod ), array( 'id' => $sub ) );
		update_option( 'buddynext_space_max_per_member', 1 );
		wp_cache_flush();

		$this->assertNotInstanceOf( \WP_Error::class, $spaces->delete( $parent, $owner ), "The moderator's limit does not stop the owner deleting their own space." );
		wp_cache_flush();
		$room = $spaces->get( $sub );
		$this->assertNotNull( $room, 'The sub-space is kept.' );
		$this->assertSame( 0, (int) ( $room['parent_id'] ?? 0 ), 'It is top-level now.' );
		$this->assertNotEmpty( $room['is_archived'], 'It arrives archived, so the moderator stays within their limit.' );
		$this->assertInstanceOf( \WP_Error::class, $spaces->unarchive( $sub, $mod ), 'Restoring it checks the limit.' );
	}

	public function test_another_members_sub_space_within_their_limit_stays_live(): void {
		$owner = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$mod   = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		update_option( 'buddynext_space_allow_sub', '1' );
		update_option( 'buddynext_space_max_per_member', 1 );
		$spaces = buddynext_service( 'spaces' );
		$parent = $spaces->create( $owner, array( 'name' => 'Open hub', 'slug' => 'del-open-hub' ) );
		$sub    = $spaces->create( $owner, array( 'name' => 'Free room', 'slug' => 'del-free-room', 'parent_id' => $parent ) );
		global $wpdb;
		$wpdb->update( $wpdb->prefix . 'bn_spaces', array( 'owner_id' => $mod ), array( 'id' => $sub ) );
		wp_cache_flush();

		$this->assertNotInstanceOf( \WP_Error::class, $spaces->delete( $parent, $owner ) );
		wp_cache_flush();
		$this->assertEmpty( $spaces->get( $sub )['is_archived'], 'A member with room under their limit keeps it live.' );
	}

	public function test_the_transfer_route_refuses_a_receiver_at_the_cap(): void {
		$giver    = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$receiver = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		update_option( 'buddynext_space_max_per_member', 1 );
		$spaces = buddynext_service( 'spaces' );
		$given  = $spaces->create( $giver, array( 'name' => 'Route gift', 'slug' => 'route-gift' ) );
		$spaces->create( $receiver, array( 'name' => 'Route own', 'slug' => 'route-own' ) );
		// The route hands a space only to an active member of it.
		$this->assertTrue( ( new \BuddyNext\Spaces\SpaceMemberService() )->join( $given, $receiver ) );

		wp_set_current_user( $giver );
		$request = new \WP_REST_Request( 'POST', "/buddynext/v1/spaces/{$given}/transfer-ownership" );
		$request->set_param( 'new_owner_id', $receiver );
		$response = rest_do_request( $request );
		$this->assertSame( 422, $response->get_status(), 'The REST route refuses it too.' );
		$this->assertSame( 'max_spaces_per_member', $response->as_error()->get_error_code() );
		$this->assertSame( $giver, (int) $spaces->get( $given )['owner_id'] );
	}
}
