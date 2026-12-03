<?php
/**
 * Tests for SpaceMemberService::get_space_bans.
 *
 * @package BuddyNext\Tests\Spaces
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Spaces;

use BuddyNext\Core\Installer;
use BuddyNext\Spaces\SpaceMemberService;

/**
 * @covers \BuddyNext\Spaces\SpaceMemberService::get_space_bans
 * @covers \BuddyNext\Spaces\SpaceMemberService::ban_from_space
 */
class SpaceBansListTest extends \WP_UnitTestCase {

	private SpaceMemberService $service;

	public function set_up(): void {
		parent::set_up();
		Installer::run();
		$this->service = new SpaceMemberService();
	}

	/**
	 * A real Space to ban from (a ban needs the Space to exist).
	 *
	 * @return int
	 */
	private function space(): int {
		$owner = self::factory()->user->create();
		$id    = ( new \BuddyNext\Spaces\SpaceService() )->create( $owner, array( 'name' => 'Ban list ' . $owner, 'slug' => 'ban-list-' . $owner, 'type' => 'open' ) );
		$this->assertIsInt( $id );
		return $id;
	}

	public function test_get_space_bans_returns_banned_users(): void {
		$space_id = $this->space();
		$user_id  = self::factory()->user->create();
		$admin    = self::factory()->user->create( array( 'role' => 'administrator' ) );

		$this->service->ban_from_space( $space_id, $user_id, $admin, 'spam' );

		$bans = $this->service->get_space_bans( $space_id );
		$this->assertCount( 1, $bans );
		$this->assertSame( $user_id, (int) $bans[0]['user_id'] );
		$this->assertSame( $space_id, (int) $bans[0]['space_id'] );
	}

	public function test_get_space_bans_empty_for_clean_space(): void {
		$this->assertSame( array(), $this->service->get_space_bans( 999 ) );
	}

	public function test_get_space_bans_caps_results(): void {
		$bans = $this->service->get_space_bans( 1, 50 );
		$this->assertLessThanOrEqual( 50, count( $bans ) );
	}

	public function test_ban_with_no_actor_persists(): void {
		$space_id = $this->space();
		$user_id  = self::factory()->user->create();

		// System ban (no actor): banned_by defaults to 0. Column is NOT NULL.
		$result = $this->service->ban_from_space( $space_id, $user_id );
		$this->assertTrue( $result );

		$bans = $this->service->get_space_bans( $space_id );
		$this->assertCount( 1, $bans );
		$this->assertSame( 0, (int) $bans[0]['banned_by'] );
	}

	/**
	 * Card 10435625577: a repeat ban (a double-click, or two racing requests) is
	 * one ban with one log row and one hook, and a ban on nobody is refused.
	 */
	public function test_repeat_ban_logs_and_fires_once(): void {
		global $wpdb;

		$space_id = $this->space();
		$user_id  = self::factory()->user->create();
		$admin    = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$fired    = 0;
		$listener = static function () use ( &$fired ): void {
			++$fired;
		};
		add_action( 'buddynext_space_user_banned', $listener );

		$this->assertTrue( $this->service->ban_from_space( $space_id, $user_id, $admin ) );
		$this->assertTrue( $this->service->ban_from_space( $space_id, $user_id, $admin ) );
		$this->assertTrue( $this->service->ban_from_space( $space_id, $user_id, $admin ) );
		remove_action( 'buddynext_space_user_banned', $listener );

		$logged = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->prefix}bn_mod_log WHERE action = 'space_ban' AND actor_id = %d",
				$admin
			)
		);
		$this->assertSame( 1, $logged, 'One ban, one log row.' );
		$this->assertSame( 1, $fired, 'One ban, one banned hook.' );
		$this->assertCount( 1, $this->service->get_space_bans( $space_id ) );
	}

	public function test_ban_of_missing_user_is_refused(): void {
		$admin  = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$result = $this->service->ban_from_space( 4, 9999999, $admin );

		$this->assertWPError( $result );
		$this->assertSame( 'invalid_user', $result->get_error_code() );
		$this->assertSame( array(), $this->service->get_space_bans( 4 ) );
	}

	public function test_ban_removes_membership_and_fires_removed(): void {
		$owner    = self::factory()->user->create();
		$space_id = (int) ( new \BuddyNext\Spaces\SpaceService() )->create( $owner, array( 'name' => 'Ban room', 'slug' => 'ban-room', 'type' => 'open' ) );
		$user_id  = self::factory()->user->create();
		$this->service->join( $space_id, $user_id );

		$removed  = 0;
		$listener = static function () use ( &$removed ): void {
			++$removed;
		};
		add_action( 'buddynext_space_member_removed', $listener );
		$this->assertTrue( $this->service->ban_from_space( $space_id, $user_id, $owner ) );
		remove_action( 'buddynext_space_member_removed', $listener );

		$this->assertSame( 1, $removed, 'Listeners that revoke membership grants (forum access) must hear the ban.' );
		$this->assertFalse( $this->service->is_member( $space_id, $user_id ) );
	}

	public function test_a_long_reason_is_capped_on_the_server(): void {
		$user_id = self::factory()->user->create();
		$admin   = self::factory()->user->create( array( 'role' => 'administrator' ) );

		$space_id = $this->space();
		$this->service->ban_from_space( $space_id, $user_id, $admin, str_repeat( 'x', 1000 ) );

		$bans = $this->service->get_space_bans( $space_id );
		$this->assertSame( SpaceMemberService::BAN_REASON_MAX, mb_strlen( (string) $bans[0]['reason'] ) );
	}

	public function test_nobody_can_ban_themselves(): void {
		$admin  = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$space  = $this->space();
		$result = $this->service->ban_from_space( $space, $admin, $admin, 'oops' );

		$this->assertWPError( $result );
		$this->assertSame( 'cannot_ban_self', $result->get_error_code() );
		$this->assertSame( array(), $this->service->get_space_bans( $space ) );
	}

	public function test_a_member_cannot_remove_themselves(): void {
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->assertFalse( $this->service->remove( 9, $admin, $admin ) );
	}

	/**
	 * banned_user_ids() walks a space's bans in id order, one keyset page at a time.
	 *
	 * @return void
	 */
	public function test_banned_user_ids_pages_by_id(): void {
		$owner = self::factory()->user->create();
		$space = (int) ( new \BuddyNext\Spaces\SpaceService() )->create(
			$owner,
			array(
				'name' => 'Ban pages',
				'slug' => 'ban-pages-' . wp_rand( 1000, 9999 ),
				'type' => 'open',
			)
		);
		$svc = new \BuddyNext\Spaces\SpaceMemberService();
		$ids = self::factory()->user->create_many( 3 );
		foreach ( $ids as $uid ) {
			$svc->join( $space, $uid );
			$this->assertTrue( true === $svc->ban_from_space( $space, $uid, $owner ) );
		}
		sort( $ids );

		$this->assertSame( array_slice( $ids, 0, 2 ), $svc->banned_user_ids( $space, 0, 2 ) );
		$this->assertSame( array( $ids[2] ), $svc->banned_user_ids( $space, $ids[1], 2 ) );
		$this->assertSame( array(), $svc->banned_user_ids( $space + 999999 ) );
	}
}
