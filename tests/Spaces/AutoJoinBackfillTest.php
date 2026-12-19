<?php
/**
 * Adding existing members to an auto-join Space.
 *
 * @package BuddyNext\Tests\Spaces
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Spaces;

use BuddyNext\Core\CacheService;
use BuddyNext\MemberTypes\MemberTypeService;
use BuddyNext\Spaces\AutoJoinBackfill;
use BuddyNext\Spaces\SpaceMemberService;
use BuddyNext\Spaces\SpaceService;

/**
 * @covers \BuddyNext\Spaces\AutoJoinBackfill
 */
class AutoJoinBackfillTest extends \WP_UnitTestCase {

	/**
	 * Space owner.
	 *
	 * @var int
	 */
	private int $owner;

	/**
	 * Set up an owner.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();
		$this->owner = (int) self::factory()->user->create();
	}

	/**
	 * A Space with auto-join on.
	 *
	 * @param string $types Comma-joined member-type filter.
	 * @return int
	 */
	private function space( string $types = '' ): int {
		$id = ( new SpaceService() )->create(
			$this->owner,
			array(
				'name' => 'Backfill ' . wp_generate_password( 6, false ),
				'slug' => 'backfill-' . strtolower( wp_generate_password( 6, false ) ),
			)
		);
		$this->assertIsInt( $id );
		update_space_meta( $id, 'auto_join_on_signup', '1' );
		update_space_meta( $id, 'auto_join_member_types', $types );
		return $id;
	}

	/**
	 * Owner notices about this Space: [ per-member, summaries ].
	 *
	 * @param int $space_id Space.
	 * @return int[]
	 */
	private function owner_notices( int $space_id ): array {
		global $wpdb;
		$rows = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT data FROM {$wpdb->prefix}bn_notifications WHERE recipient_id = %d AND type = 'bn.space_join' AND object_id = %d",
				$this->owner,
				$space_id
			)
		);
		$summary = count( array_filter( $rows, static fn( $d ): bool => str_contains( (string) $d, 'auto_join_added' ) ) );
		return array( count( $rows ) - $summary, $summary );
	}

	/**
	 * Existing members are added, each join fires the normal hook (webhooks),
	 * and the owner gets one summary instead of a notice per member.
	 */
	public function test_existing_members_join_with_one_owner_summary(): void {
		// Members who signed up before auto-join was switched on.
		$users = self::factory()->user->create_many( 3 );
		$space = $this->space();
		$fired = 0;
		$count = static function () use ( &$fired ): void {
			++$fired;
		};
		add_action( 'buddynext_space_member_joined', $count );

		add_filter( 'buddynext_auto_join_backfill_page_size', static fn(): int => 2 );
		$added = ( new AutoJoinBackfill() )->start( $space, true );
		remove_action( 'buddynext_space_member_joined', $count );

		$members = new SpaceMemberService();
		foreach ( $users as $user_id ) {
			$this->assertTrue( $members->is_member( $space, (int) $user_id ) );
		}
		$this->assertGreaterThanOrEqual( 3, $added, 'Includes any other users the test site already has.' );
		$this->assertSame( $added, $fired, 'Every add fires buddynext_space_member_joined, so webhooks and bridges run.' );
		$this->assertSame( array( 0, 1 ), $this->owner_notices( $space ), 'No per-member notice, one summary.' );
		$this->assertSame( 0, ( new AutoJoinBackfill() )->count( $space ) );
	}

	/**
	 * Only members of a filtered type are added, and a banned member never is.
	 */
	public function test_type_filter_and_bans_are_respected(): void {
		$types   = new MemberTypeService( new CacheService() );
		$type_id = $types->create(
			array(
				'name' => 'Mentor',
				'slug' => 'mentor',
			)
		);
		$this->assertIsInt( $type_id );
		$mentor = (int) self::factory()->user->create();
		$banned = (int) self::factory()->user->create();
		$other  = (int) self::factory()->user->create();
		$types->assign_type( $mentor, $type_id );
		$types->assign_type( $banned, $type_id );
		$space = $this->space( 'mentor' );

		global $wpdb;
		$wpdb->insert(
			$wpdb->prefix . 'bn_space_members',
			array(
				'space_id' => $space,
				'user_id'  => $banned,
				'role'     => 'member',
				'status'   => 'banned',
			)
		);

		$this->assertSame( 1, ( new AutoJoinBackfill() )->count( $space ) );
		$this->assertSame( 1, ( new AutoJoinBackfill() )->start( $space, true ) );

		$members = new SpaceMemberService();
		$this->assertTrue( $members->is_member( $space, $mentor ) );
		$this->assertFalse( $members->is_member( $space, $banned ) );
		$this->assertFalse( $members->is_member( $space, $other ) );
	}

	/**
	 * A member awaiting approval, suspended or banned from the space is not added, and is not counted.
	 */
	public function test_held_and_suspended_members_are_skipped(): void {
		$held      = (int) self::factory()->user->create();
		$suspended = (int) self::factory()->user->create();
		$free      = (int) self::factory()->user->create();
		update_user_meta( $held, 'bn_pending_approval', '1' );
		$banned = (int) self::factory()->user->create();
		( new \BuddyNext\Moderation\ModerationService() )->suspend( $suspended, 'test', 7 );
		$space    = $this->space();
		$backfill = new AutoJoinBackfill();
		global $wpdb;
		$wpdb->insert(
			$wpdb->prefix . 'bn_space_bans',
			array(
				'space_id'  => $space,
				'user_id'   => $banned,
				'banned_by' => $this->owner,
			)
		);

		$before = $backfill->count( $space );
		$backfill->start( $space, true );

		$members = new SpaceMemberService();
		$this->assertTrue( $members->is_member( $space, $free ) );
		$this->assertFalse( $members->is_member( $space, $held ), 'An account awaiting approval is not added.' );
		$this->assertFalse( $members->is_member( $space, $suspended ), 'A suspended account is not added.' );
		$this->assertFalse( $members->is_member( $space, $banned ), 'A member banned from this space is not added.' );
		$this->assertSame( 0, $backfill->count( $space ), 'Held and suspended members are not counted, so nothing is left to offer.' );
		$this->assertGreaterThan( 0, $before );
	}

	/**
	 * A queued page stops when the member-type filter changed after the admin started the run.
	 */
	public function test_a_queued_page_stops_when_the_filter_changed(): void {
		$user  = (int) self::factory()->user->create();
		// The admin started the run limited to mentors; the owner has since cleared the filter (everyone).
		$space = $this->space();

		( new AutoJoinBackfill() )->run_page( $space, 0, 0, 'mentor' );

		$this->assertFalse( ( new SpaceMemberService() )->is_member( $space, $user ), 'The run stops instead of adding everyone.' );
		$this->assertSame( array( 0, 0 ), $this->owner_notices( $space ), 'Nobody was added, so no notice.' );
	}

	/**
	 * Nothing runs while auto-join is off, and the route is site-admin only.
	 */
	public function test_refused_when_off_and_for_non_admins(): void {
		$space = $this->space();
		update_space_meta( $space, 'auto_join_on_signup', '0' );
		$this->assertWPError( ( new AutoJoinBackfill() )->start( $space ) );

		update_space_meta( $space, 'auto_join_on_signup', '1' );
		wp_set_current_user( $this->owner );
		$request = new \WP_REST_Request( 'POST', '/buddynext/v1/spaces/' . $space . '/auto-join/apply' );
		$this->assertSame( 403, rest_do_request( $request )->get_status(), 'The space owner is not a site admin.' );

		wp_set_current_user( (int) self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$response = rest_do_request( $request );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 0, $response->get_data()['pending'] );
	}
}
