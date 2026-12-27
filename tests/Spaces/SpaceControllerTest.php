<?php
/**
 * Tests for SpaceController REST endpoints.
 *
 * @package BuddyNext\Tests\Spaces
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Spaces;

use BuddyNext\Core\Installer;
use BuddyNext\Spaces\SpaceService;
use WP_REST_Request;

/**
 * @covers \BuddyNext\Spaces\SpaceController
 */
class SpaceControllerTest extends \WP_Test_REST_TestCase {

	private int $owner_id;
	private SpaceService $space_service;

	public function set_up(): void {
		parent::set_up();
		Installer::run();
		$this->space_service = new SpaceService();
		$this->owner_id      = self::factory()->user->create();
	}

	public function test_create_space_requires_auth(): void {
		$request = new WP_REST_Request( 'POST', '/buddynext/v1/spaces' );
		$request->set_body_params(
			array(
				'name' => 'Test',
				'slug' => 'test',
				'type' => 'open',
			)
		);
		$response = rest_do_request( $request );

		$this->assertSame( 401, $response->get_status() );
	}

	public function test_create_space_returns_201(): void {
		wp_set_current_user( $this->owner_id );

		$request = new WP_REST_Request( 'POST', '/buddynext/v1/spaces' );
		$request->set_body_params(
			array(
				'name' => 'New Space',
				'slug' => 'new-space-201',
				'type' => 'open',
			)
		);
		$response = rest_do_request( $request );

		$this->assertSame( 201, $response->get_status() );
	}

	public function test_get_space_returns_200(): void {
		$space_id = $this->space_service->create(
			$this->owner_id,
			array(
				'name' => 'Public Space',
				'slug' => 'public-space-get',
				'type' => 'open',
			)
		);

		$request  = new WP_REST_Request( 'GET', '/buddynext/v1/spaces/' . $space_id );
		$response = rest_do_request( $request );

		$this->assertSame( 200, $response->get_status() );
	}

	/**
	 * A space row, in the directory and alone, carries its page's own address.
	 */
	public function test_space_rows_carry_their_page_url(): void {
		$space_id = $this->space_service->create(
			$this->owner_id,
			array(
				'name' => 'Url Space',
				'slug' => 'url-space-get',
				'type' => 'open',
			)
		);
		wp_set_current_user( $this->owner_id );
		$expected = \BuddyNext\Core\PageRouter::space_url( $space_id );

		$one = rest_do_request( new WP_REST_Request( 'GET', '/buddynext/v1/spaces/' . $space_id ) )->get_data();
		$this->assertSame( $expected, $one['url'] ?? null );
		$this->assertStringContainsString( 'url-space-get', $expected );

		$list = rest_do_request( new WP_REST_Request( 'GET', '/buddynext/v1/spaces' ) )->get_data();
		$rows = array_column( (array) ( $list['items'] ?? $list ), null, 'id' );
		$this->assertSame( $expected, $rows[ $space_id ]['url'] ?? null );
	}

	public function test_get_space_returns_404_for_missing(): void {
		$request  = new WP_REST_Request( 'GET', '/buddynext/v1/spaces/999999' );
		$response = rest_do_request( $request );

		$this->assertSame( 404, $response->get_status() );
	}

	/**
	 * PUT /permissions rejects require_join_approval on a NON-direct space.
	 *
	 * Class-preventing guard for card 10264293210: require_join_approval is only
	 * meaningful on a direct-join space (the web panel renders + writes the checkbox
	 * only then). A private space joins by 'request', so the REST route must not
	 * write an inert flag — it returns 422, matching the web form's guard.
	 *
	 * @return void
	 */
	public function test_permissions_rejects_join_approval_on_non_direct_space(): void {
		wp_set_current_user( $this->owner_id );

		$space_id = $this->space_service->create(
			$this->owner_id,
			array(
				'name' => 'Private Space',
				'slug' => 'private-space-perm',
				'type' => 'private', // join_method = 'request', not 'direct'.
			)
		);

		$request = new WP_REST_Request( 'PUT', '/buddynext/v1/spaces/' . $space_id . '/permissions' );
		$request->set_body_params( array( 'require_join_approval' => true ) );
		$response = rest_do_request( $request );

		$this->assertSame( 422, $response->get_status() );
		$this->assertSame( 'require_join_approval_not_applicable', $response->get_data()['code'] ?? '' );
	}

	/**
	 * PUT /permissions accepts require_join_approval on a direct-join space.
	 *
	 * The complement to the guard: an open space joins directly, so the flag is
	 * meaningful and the write succeeds.
	 *
	 * @return void
	 */
	public function test_permissions_accepts_join_approval_on_direct_space(): void {
		wp_set_current_user( $this->owner_id );

		$space_id = $this->space_service->create(
			$this->owner_id,
			array(
				'name' => 'Open Space',
				'slug' => 'open-space-perm',
				'type' => 'open', // join_method = 'direct'.
			)
		);

		$request = new WP_REST_Request( 'PUT', '/buddynext/v1/spaces/' . $space_id . '/permissions' );
		$request->set_body_params( array( 'require_join_approval' => true ) );
		$response = rest_do_request( $request );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 1, (int) ( $response->get_data()['require_join_approval'] ?? 0 ) );
	}

	public function test_update_space_requires_auth(): void {
		$space_id = $this->space_service->create(
			$this->owner_id,
			array(
				'name' => 'Space',
				'slug' => 'space-auth-check',
				'type' => 'open',
			)
		);

		$request = new WP_REST_Request( 'PUT', '/buddynext/v1/spaces/' . $space_id );
		$request->set_body_params( array( 'name' => 'Updated' ) );
		$response = rest_do_request( $request );

		$this->assertSame( 401, $response->get_status() );
	}

	public function test_delete_space_by_owner_returns_200(): void {
		wp_set_current_user( $this->owner_id );

		$space_id = $this->space_service->create(
			$this->owner_id,
			array(
				'name' => 'Delete Space',
				'slug' => 'delete-space-rest',
				'type' => 'open',
			)
		);

		$request  = new WP_REST_Request( 'DELETE', '/buddynext/v1/spaces/' . $space_id );
		$response = rest_do_request( $request );

		$this->assertSame( 200, $response->get_status() );
	}

	public function test_join_space_requires_auth(): void {
		$space_id = $this->space_service->create(
			$this->owner_id,
			array(
				'name' => 'Join Space',
				'slug' => 'join-space-auth',
				'type' => 'open',
			)
		);

		$request  = new WP_REST_Request( 'POST', '/buddynext/v1/spaces/' . $space_id . '/join' );
		$response = rest_do_request( $request );

		$this->assertSame( 401, $response->get_status() );
	}

	public function test_join_space_returns_200(): void {
		$user_id = self::factory()->user->create();
		wp_set_current_user( $user_id );

		$space_id = $this->space_service->create(
			$this->owner_id,
			array(
				'name' => 'Joinable Space',
				'slug' => 'joinable-space',
				'type' => 'open',
			)
		);

		$request  = new WP_REST_Request( 'POST', '/buddynext/v1/spaces/' . $space_id . '/join' );
		$response = rest_do_request( $request );

		$this->assertSame( 200, $response->get_status() );
		$this->assertTrue( $response->get_data()['joined'] );
	}

	public function test_join_private_space_returns_requested(): void {
		$user_id = self::factory()->user->create();
		wp_set_current_user( $user_id );

		$space_id = $this->space_service->create(
			$this->owner_id,
			array(
				'name' => 'Private Space',
				'slug' => 'private-space-join',
				'type' => 'private',
			)
		);

		$request  = new WP_REST_Request( 'POST', '/buddynext/v1/spaces/' . $space_id . '/join' );
		$response = rest_do_request( $request );

		$this->assertSame( 200, $response->get_status() );
		$this->assertTrue( $response->get_data()['requested'] );
	}

	public function test_join_secret_space_without_invite_returns_404(): void {
		$user_id = self::factory()->user->create();
		wp_set_current_user( $user_id );

		$space_id = $this->space_service->create(
			$this->owner_id,
			array(
				'name' => 'Secret Space',
				'slug' => 'secret-space-join',
				'type' => 'secret',
			)
		);

		// 404, not 403: a stranger cannot confirm a secret space exists
		// (SpaceController::hide_unseen_space). The gate is attached here so the answer
		// does not depend on whether an earlier test registered the routes.
		add_filter( 'rest_request_before_callbacks', array( \BuddyNext\Spaces\SpaceController::class, 'hide_unseen_space' ), 5, 3 );

		$request  = new WP_REST_Request( 'POST', '/buddynext/v1/spaces/' . $space_id . '/join' );
		$response = rest_do_request( $request );

		$this->assertSame( 404, $response->get_status() );
		$this->assertSame( 'space_not_found', $response->as_error()->get_error_code() );
	}

	public function test_list_spaces_returns_200(): void {
		$this->space_service->create(
			$this->owner_id,
			array(
				'name' => 'Listed Space',
				'slug' => 'listed-space',
				'type' => 'open',
			)
		);

		$request  = new WP_REST_Request( 'GET', '/buddynext/v1/spaces' );
		$response = rest_do_request( $request );

		$this->assertSame( 200, $response->get_status() );
		$this->assertIsArray( $response->get_data() );
	}

	public function test_get_space_members_returns_200(): void {
		$space_id = $this->space_service->create(
			$this->owner_id,
			array(
				'name' => 'Members Space',
				'slug' => 'members-space',
				'type' => 'open',
			)
		);

		$request  = new WP_REST_Request( 'GET', '/buddynext/v1/spaces/' . $space_id . '/members' );
		$response = rest_do_request( $request );

		$this->assertSame( 200, $response->get_status() );
	}

	/**
	 * Each roster row carries the viewer's follow state, so the roster can offer Follow.
	 */
	public function test_roster_rows_carry_the_viewers_follow_state(): void {
		$space_id = $this->space_service->create(
			$this->owner_id,
			array(
				'name' => 'Follow Roster',
				'slug' => 'follow-roster',
				'type' => 'open',
			)
		);
		$followed = self::factory()->user->create();
		$other    = self::factory()->user->create();
		$members  = new \BuddyNext\Spaces\SpaceMemberService();
		$members->join( $space_id, $followed );
		$members->join( $space_id, $other );
		buddynext_service( 'follows' )->follow( $this->owner_id, $followed );
		wp_set_current_user( $this->owner_id );

		$rows = array_column( rest_do_request( new WP_REST_Request( 'GET', '/buddynext/v1/spaces/' . $space_id . '/members' ) )->get_data(), null, 'user_id' );

		$this->assertTrue( $rows[ $followed ]['is_following'] ?? null );
		$this->assertTrue( $rows[ $followed ]['can_unfollow'] ?? null );
		$this->assertFalse( $rows[ $other ]['is_following'] ?? null );
		$this->assertTrue( $rows[ $other ]['can_follow'] ?? null );
		$this->assertFalse( $rows[ $this->owner_id ]['can_follow'] ?? null, 'The viewer is never offered to follow themself.' );
	}

	/**
	 * A legacy page=1 request still gets a bare JSON list of members, with the
	 * deprecation in the headers. A body key would turn the list into an object
	 * and empty the app's roster (card 10624535707).
	 */
	public function test_get_space_members_page_param_keeps_list_and_sends_deprecation_header(): void {
		$space_id = $this->space_service->create(
			$this->owner_id,
			array(
				'name' => 'Paged Members Space',
				'slug' => 'paged-members-space',
				'type' => 'open',
			)
		);

		$request = new WP_REST_Request( 'GET', '/buddynext/v1/spaces/' . $space_id . '/members' );
		$request->set_param( 'page', 1 );
		$response = rest_do_request( $request );
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'true', $response->get_headers()['Deprecation'] ?? null, 'page= is flagged in the Deprecation header.' );
		$this->assertTrue( is_array( $data ) && array_is_list( $data ), 'The roster stays a JSON list.' );
		$this->assertNotEmpty( $data, 'The owner is on the roster.' );
		$this->assertSame( wp_json_encode( array_values( $data ) ), wp_json_encode( $data ), 'Encodes as [..], not {"0":..}.' );
	}

	/* ── Surface 1 (directory) ─────────────────────────────────────── */

	/**
	 * The roster takes the web members tab's search and role filters, leaves
	 * suspended members out as the web does, and counts the filtered set.
	 *
	 * @return void
	 */
	public function test_get_space_members_search_role_and_suspended(): void {
		$owner    = self::factory()->user->create( array( 'display_name' => 'Owner Person' ) );
		$space_id = (int) ( new \BuddyNext\Spaces\SpaceService() )->create( $owner, array( 'name' => 'Roster', 'slug' => 'roster-' . wp_rand( 1000, 9999 ), 'type' => 'open' ) );
		$members  = buddynext_service( 'space_members' );
		$marla    = self::factory()->user->create( array( 'display_name' => 'Marla Stone' ) );
		$benny    = self::factory()->user->create( array( 'display_name' => 'Benny Fields' ) );
		$gone     = self::factory()->user->create( array( 'display_name' => 'Marlon Gone' ) );
		foreach ( array( $marla, $benny, $gone ) as $uid ) {
			$members->join( $space_id, $uid );
		}
		( new \BuddyNext\Moderation\ModerationService() )->suspend( $gone, 'test', 7, true ); // A suspension that hides their content (the roster rule).

		$get = static function ( array $query ) use ( $space_id ): \WP_REST_Response {
			$request = new WP_REST_Request( 'GET', '/buddynext/v1/spaces/' . $space_id . '/members' );
			$request->set_query_params( $query );
			return rest_do_request( $request );
		};
		wp_set_current_user( $owner );
		$this->assertSame( '4', (string) $get( array() )->get_headers()['X-WP-Total'], 'Whoever runs the space sees every member, to remove or ban them.' );
		wp_set_current_user( $benny );

		$all = $get( array() );
		$this->assertSame( '3', (string) $all->get_headers()['X-WP-Total'], 'Owner + two active members; the hidden-by-suspension one is left out, as on the web.' );

		$search = $get( array( 'search' => 'marl' ) );
		$this->assertSame( array( $marla ), array_map( 'intval', wp_list_pluck( $search->get_data(), 'user_id' ) ) );
		$this->assertSame( '1', (string) $search->get_headers()['X-WP-Total'] );

		$owners = $get( array( 'role' => 'owner' ) );
		$this->assertSame( array( $owner ), array_map( 'intval', wp_list_pluck( $owners->get_data(), 'user_id' ) ) );

		$this->assertSame( 400, $get( array( 'role' => 'banana' ) )->get_status() );
	}

	/**
	 * Roster rows carry the web card's extras: cover, add-on member fields via
	 * buddynext_rest_member_item, and joined_via_link for space managers only.
	 *
	 * @return void
	 */
	public function test_roster_rows_carry_card_fields(): void {
		$owner    = self::factory()->user->create();
		$member   = self::factory()->user->create();
		$space_id = (int) ( new \BuddyNext\Spaces\SpaceService() )->create( $owner, array( 'name' => 'Cards', 'slug' => 'cards-' . wp_rand( 1000, 9999 ), 'type' => 'open' ) );
		buddynext_service( 'space_members' )->join( $space_id, $member );
		$addon = static function ( array $item, int $uid ): array {
			$item['addon_field'] = 'for-' . $uid;
			return $item;
		};
		add_filter( 'buddynext_rest_member_item', $addon, 10, 2 );
		$rows = static fn(): array => rest_do_request( new WP_REST_Request( 'GET', '/buddynext/v1/spaces/' . $space_id . '/members' ) )->get_data();

		wp_set_current_user( $owner );
		foreach ( $rows() as $row ) {
			$this->assertArrayHasKey( 'cover_url', $row );
			$this->assertSame( 'for-' . $row['user_id'], $row['addon_field'], 'Add-ons (Pro labels) reach the roster.' );
			$this->assertArrayHasKey( 'joined_via_link', $row, 'The owner sees how members joined.' );
		}

		wp_set_current_user( $member );
		foreach ( $rows() as $row ) {
			$this->assertArrayNotHasKey( 'joined_via_link', $row, 'A member does not.' );
		}

		remove_filter( 'buddynext_rest_member_item', $addon, 10 );
	}

	public function test_create_space_invalid_type_returns_422(): void {
		wp_set_current_user( $this->owner_id );

		$request = new WP_REST_Request( 'POST', '/buddynext/v1/spaces' );
		$request->set_body_params(
			array(
				'name' => 'Bad',
				'slug' => 'bad',
				'type' => 'public-but-wrong',
			)
		);
		$response = rest_do_request( $request );

		$this->assertSame( 422, $response->get_status() );
		$data = $response->get_data();
		$this->assertArrayHasKey( 'data', $data );
		$this->assertArrayHasKey( 'params', $data['data'] );
		$this->assertArrayHasKey( 'type', $data['data']['params'] );
	}

	public function test_create_space_duplicate_slug_returns_422(): void {
		wp_set_current_user( $this->owner_id );

		$this->space_service->create(
			$this->owner_id,
			array(
				'name' => 'First',
				'slug' => 'dup-slug-422',
				'type' => 'open',
			)
		);

		$request = new WP_REST_Request( 'POST', '/buddynext/v1/spaces' );
		$request->set_body_params(
			array(
				'name' => 'Second',
				'slug' => 'dup-slug-422',
				'type' => 'open',
			)
		);
		$response = rest_do_request( $request );

		$this->assertSame( 422, $response->get_status() );
	}

	public function test_list_spaces_filters_by_type_enum(): void {
		$this->space_service->create(
			$this->owner_id,
			array(
				'name' => 'Open A',
				'slug' => 'open-a-filter',
				'type' => 'open',
			)
		);
		$this->space_service->create(
			$this->owner_id,
			array(
				'name' => 'Private B',
				'slug' => 'private-b-filter',
				'type' => 'private',
			)
		);

		$request = new WP_REST_Request( 'GET', '/buddynext/v1/spaces' );
		$request->set_query_params( array( 'type' => 'private' ) );
		$response = rest_do_request( $request );

		$this->assertSame( 200, $response->get_status() );
		$rows = $response->get_data();
		$this->assertNotEmpty( $rows );
		foreach ( $rows as $row ) {
			$this->assertSame( 'private', $row['type'] );
		}
	}

	public function test_list_spaces_caps_per_page_at_50(): void {
		$request = new WP_REST_Request( 'GET', '/buddynext/v1/spaces' );
		$request->set_query_params( array( 'per_page' => '500' ) );
		$response = rest_do_request( $request );

		$this->assertSame( 200, $response->get_status() );
		$rows = $response->get_data();
		$this->assertLessThanOrEqual( 50, count( $rows ) );
	}

	public function test_list_spaces_accepts_sort_alias_newest(): void {
		$this->space_service->create(
			$this->owner_id,
			array(
				'name' => 'Sort Alias',
				'slug' => 'sort-alias-newest',
				'type' => 'open',
			)
		);

		$request = new WP_REST_Request( 'GET', '/buddynext/v1/spaces' );
		$request->set_query_params( array( 'orderby' => 'newest' ) );
		$response = rest_do_request( $request );

		$this->assertSame( 200, $response->get_status() );
	}

	/* ── Surface 2 (space home) ────────────────────────────────────── */

	public function test_set_notification_pref_persists_for_member(): void {
		$user_id = self::factory()->user->create();
		wp_set_current_user( $user_id );

		$space_id = $this->space_service->create(
			$this->owner_id,
			array(
				'name' => 'Notif Space',
				'slug' => 'notif-pref-space',
				'type' => 'open',
			)
		);
		( new \BuddyNext\Spaces\SpaceMemberService() )->join( $space_id, $user_id );

		$request = new WP_REST_Request( 'POST', '/buddynext/v1/spaces/' . $space_id . '/notification-pref' );
		$request->set_body_params( array( 'pref' => 'mentions_only' ) );
		$response = rest_do_request( $request );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'mentions_only', $response->get_data()['pref'] );
	}

	public function test_set_notification_pref_invalid_returns_422(): void {
		$user_id = self::factory()->user->create();
		wp_set_current_user( $user_id );

		$space_id = $this->space_service->create(
			$this->owner_id,
			array(
				'name' => 'Notif Bad',
				'slug' => 'notif-pref-bad',
				'type' => 'open',
			)
		);
		( new \BuddyNext\Spaces\SpaceMemberService() )->join( $space_id, $user_id );

		$request = new WP_REST_Request( 'POST', '/buddynext/v1/spaces/' . $space_id . '/notification-pref' );
		$request->set_body_params( array( 'pref' => 'turbo' ) );
		$response = rest_do_request( $request );

		$this->assertSame( 422, $response->get_status() );
	}

	/* ── Surface 3 (settings) ──────────────────────────────────────── */

	public function test_change_member_role_promotes_to_moderator(): void {
		wp_set_current_user( $this->owner_id );

		$target_id = self::factory()->user->create();
		$space_id  = $this->space_service->create(
			$this->owner_id,
			array(
				'name' => 'Role Space',
				'slug' => 'role-space-promote',
				'type' => 'open',
			)
		);
		( new \BuddyNext\Spaces\SpaceMemberService() )->join( $space_id, $target_id );

		$request = new WP_REST_Request( 'PUT', '/buddynext/v1/spaces/' . $space_id . '/members/' . $target_id . '/role' );
		$request->set_body_params( array( 'role' => 'moderator' ) );
		$response = rest_do_request( $request );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'moderator', $response->get_data()['role'] );
	}

	public function test_transfer_ownership_updates_owner(): void {
		wp_set_current_user( $this->owner_id );

		$new_owner = self::factory()->user->create();
		$space_id  = $this->space_service->create(
			$this->owner_id,
			array(
				'name' => 'Xfer Space',
				'slug' => 'xfer-space-test',
				'type' => 'open',
			)
		);
		( new \BuddyNext\Spaces\SpaceMemberService() )->join( $space_id, $new_owner );

		$request = new WP_REST_Request( 'POST', '/buddynext/v1/spaces/' . $space_id . '/transfer' );
		$request->set_body_params( array( 'new_owner_id' => $new_owner ) );
		$response = rest_do_request( $request );

		$this->assertSame( 200, $response->get_status() );
		$updated = $this->space_service->get( $space_id );
		$this->assertSame( $new_owner, $updated['owner_id'] );
	}

	public function test_delete_space_with_matching_confirm_header_returns_200(): void {
		wp_set_current_user( $this->owner_id );

		$space_id = $this->space_service->create(
			$this->owner_id,
			array(
				'name' => 'Doomed Space',
				'slug' => 'doomed-space',
				'type' => 'open',
			)
		);

		$request = new WP_REST_Request( 'DELETE', '/buddynext/v1/spaces/' . $space_id );
		$request->add_header( 'X-BN-Confirm-Space-Name', 'Doomed Space' );
		$response = rest_do_request( $request );

		$this->assertSame( 200, $response->get_status() );
	}

	public function test_delete_space_with_mismatched_confirm_header_returns_422(): void {
		wp_set_current_user( $this->owner_id );

		$space_id = $this->space_service->create(
			$this->owner_id,
			array(
				'name' => 'Tough Space',
				'slug' => 'tough-space',
				'type' => 'open',
			)
		);

		$request = new WP_REST_Request( 'DELETE', '/buddynext/v1/spaces/' . $space_id );
		$request->add_header( 'X-BN-Confirm-Space-Name', 'Wrong Name' );
		$response = rest_do_request( $request );

		$this->assertSame( 422, $response->get_status() );
	}

	public function test_update_permissions_requires_owner(): void {
		$other = self::factory()->user->create();
		wp_set_current_user( $other );

		$space_id = $this->space_service->create(
			$this->owner_id,
			array(
				'name' => 'Perm Space',
				'slug' => 'perm-space-test',
				'type' => 'open',
			)
		);

		$request = new WP_REST_Request( 'PUT', '/buddynext/v1/spaces/' . $space_id . '/permissions' );
		$request->set_body_params( array( 'require_join_approval' => 1 ) );
		$response = rest_do_request( $request );

		$this->assertSame( 403, $response->get_status() );
	}
}
