<?php
/**
 * Tests for automated (system-actor) moderation sanctions.
 *
 * @package BuddyNext\Tests\Moderation
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Moderation;

use BuddyNext\Core\Installer;
use BuddyNext\Moderation\ModerationService;

/**
 * An automatic sanction must actually apply, and be attributed to the system.
 *
 * @covers \BuddyNext\Moderation\ModerationService::suspend
 * @covers \BuddyNext\Moderation\ModerationService::suspend_user
 * @covers \BuddyNext\Moderation\ModerationListener::on_strike_issued
 */
class AutomatedSanctionTest extends \WP_UnitTestCase {

	/**
	 * Service under test.
	 *
	 * @var ModerationService
	 */
	private ModerationService $service;

	/**
	 * Install the schema.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();
		Installer::run();
		$this->service = new ModerationService();
	}

	/**
	 * The strike-threshold path suspends the member instead of doing nothing.
	 *
	 * suspended_by is BIGINT UNSIGNED NOT NULL and this path wrote NULL into it,
	 * so MySQL rejected the INSERT ("Column 'suspended_by' cannot be null") and
	 * every automatic sanction was a no-op. This primitive is reached ONLY from
	 * the automated path, which always passes actor 0 — so it never worked.
	 *
	 * @return void
	 */
	public function test_system_suspension_is_actually_applied(): void {
		$user_id = self::factory()->user->create();

		$this->assertFalse( $this->service->is_suspended( $user_id ), 'precondition' );

		$result = $this->service->suspend( $user_id, 'Automatic suspension: strike threshold reached.', 0, false, 0 );

		$this->assertNotWPError( $result );
		$this->assertTrue( $this->service->is_suspended( $user_id ) );
	}

	/**
	 * The system actor is stored as 0, matching the sibling column.
	 *
	 * bn_user_suspensions has two actor columns and they disagreed: lifted_by
	 * coerced a missing actor to 0, suspended_by coerced the same case to NULL.
	 * 0 is this codebase's system-actor convention.
	 *
	 * @return void
	 */
	public function test_system_actor_is_stored_as_zero(): void {
		global $wpdb;

		$user_id = self::factory()->user->create();
		$this->service->suspend( $user_id, 'system sanction', 0, false, 0 );

		$row = $wpdb->get_row(
			$wpdb->prepare( "SELECT suspended_by FROM {$wpdb->prefix}bn_user_suspensions WHERE user_id = %d", $user_id ),
			ARRAY_A
		);

		$this->assertNotNull( $row, 'the suspension row must exist' );
		$this->assertSame( '0', (string) $row['suspended_by'] );
	}

	/**
	 * A system sanction is never attributed to whoever happened to trigger it.
	 *
	 * The actor fell back to get_current_user_id(), so an automatic ban was
	 * credited in the append-only audit trail to the member whose request tripped
	 * the threshold — often the offender themselves.
	 *
	 * @return void
	 */
	public function test_system_sanction_is_not_attributed_to_the_ambient_user(): void {
		global $wpdb;

		$bystander = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $bystander );

		$user_id = self::factory()->user->create();
		$this->service->suspend( $user_id, 'automatic', 0, false, 0 );

		$actor = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT actor_id FROM {$wpdb->prefix}bn_mod_log WHERE target_user_id = %d ORDER BY id DESC LIMIT 1",
				$user_id
			)
		);

		$this->assertSame( '0', (string) $actor, 'a system sanction is logged as the system, not the current user' );
		$this->assertNotSame( (string) $bystander, (string) $actor );
	}

	/**
	 * A human suspension still records the human.
	 *
	 * @return void
	 */
	public function test_a_human_actor_is_preserved(): void {
		global $wpdb;

		$admin   = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$user_id = self::factory()->user->create();

		$this->service->suspend( $user_id, 'manual', 0, false, $admin );

		$row = $wpdb->get_row(
			$wpdb->prepare( "SELECT suspended_by FROM {$wpdb->prefix}bn_user_suspensions WHERE user_id = %d", $user_id ),
			ARRAY_A
		);

		$this->assertSame( (string) $admin, (string) $row['suspended_by'] );
	}

	/**
	 * Active suspension rows of a member.
	 *
	 * @param int $user_id Member.
	 * @return array<int,array<string,mixed>>
	 */
	private function active_rows( int $user_id ): array {
		global $wpdb;
		return (array) $wpdb->get_results(
			$wpdb->prepare( "SELECT * FROM {$wpdb->prefix}bn_user_suspensions WHERE user_id = %d AND lifted_at IS NULL", $user_id ),
			ARRAY_A
		);
	}

	/**
	 * Count buddynext_user_suspended while running a callback.
	 *
	 * @param callable $run Callback.
	 * @return int
	 */
	private function count_suspended_hooks( callable $run ): int {
		$fired    = 0;
		$listener = static function () use ( &$fired ): void {
			++$fired;
		};
		add_action( 'buddynext_user_suspended', $listener );
		$run();
		remove_action( 'buddynext_user_suspended', $listener );
		return $fired;
	}

	/**
	 * Card 10556576711: reaching the permanent-ban threshold while the plain
	 * strike suspension is active upgrades that row (content hidden), with no
	 * second row, one hook and one perma_ban audit row.
	 *
	 * @return void
	 */
	public function test_ban_threshold_upgrades_an_active_strike_suspension(): void {
		global $wpdb;

		update_option( 'buddynext_strike_warn_threshold', 2 );
		update_option( 'buddynext_strike_suspend_threshold', 3 );
		update_option( 'buddynext_strike_perma_ban_threshold', 4 );
		add_filter( 'pre_wp_mail', '__return_true' );

		$admin   = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$user_id = self::factory()->user->create();

		for ( $i = 1; $i <= 3; $i++ ) {
			$this->service->issue_strike( $user_id, $admin, 'strike ' . $i );
		}
		$rows = $this->active_rows( $user_id );
		$this->assertCount( 1, $rows, 'The third strike suspends.' );
		$this->assertSame( '0', (string) $rows[0]['hide_posts'] );

		$fired = $this->count_suspended_hooks(
			function () use ( $user_id, $admin ): void {
				$this->service->issue_strike( $user_id, $admin, 'strike 4' );
			}
		);

		$rows = $this->active_rows( $user_id );
		$this->assertCount( 1, $rows, 'No second active row.' );
		$this->assertSame( '1', (string) $rows[0]['hide_posts'], 'The ban hides the member\'s content.' );
		$this->assertNull( $rows[0]['expires_at'] );
		$this->assertStringContainsString( 'permanent ban', (string) $rows[0]['reason'] );
		$this->assertTrue( $this->service->hides_posts( $user_id ) );
		$this->assertSame( 1, $fired, 'The member is told once.' );
		$this->assertSame(
			1,
			(int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}bn_mod_log WHERE target_user_id = %d AND action = 'perma_ban' AND actor_id = %d", $user_id, $admin ) )
		);

		// A fifth strike changes nothing more: no hook, no audit row.
		$fired = $this->count_suspended_hooks(
			function () use ( $user_id, $admin ): void {
				$this->service->issue_strike( $user_id, $admin, 'strike 5' );
			}
		);
		$this->assertSame( 0, $fired );
		$this->assertSame( 1, (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}bn_mod_log WHERE target_user_id = %d AND action = 'perma_ban'", $user_id ) ) );

		remove_filter( 'pre_wp_mail', '__return_true' );
	}

	/**
	 * A direct ban still inserts when the member is not suspended.
	 *
	 * @return void
	 */
	public function test_direct_ban_without_a_suspension_inserts_one_row(): void {
		$user_id = self::factory()->user->create();
		$this->assertTrue( $this->service->suspend( $user_id, 'ban', 0, true, 0 ) );
		$rows = $this->active_rows( $user_id );
		$this->assertCount( 1, $rows );
		$this->assertSame( '1', (string) $rows[0]['hide_posts'] );
	}

	/**
	 * Manual suspensions only ever get stronger: longer replaces shorter, shorter
	 * is a no-op, and the row keeps a human issuer.
	 *
	 * @return void
	 */
	public function test_manual_resuspend_only_strengthens(): void {
		$admin   = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$other   = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$user_id = self::factory()->user->create();

		$id = $this->service->suspend_user( $user_id, $admin, 'seven days', array( 'duration_days' => 7 ) );
		$this->assertIsInt( $id );
		$seven = (string) $this->active_rows( $user_id )[0]['expires_at'];

		$fired = $this->count_suspended_hooks(
			function () use ( $user_id, $other, $id ): void {
				$this->assertSame( $id, $this->service->suspend_user( $user_id, $other, 'thirty days', array( 'duration_days' => 30 ) ) );
			}
		);
		$rows = $this->active_rows( $user_id );
		$this->assertCount( 1, $rows );
		$this->assertGreaterThan( $seven, (string) $rows[0]['expires_at'], 'Longer replaces shorter.' );
		$this->assertSame( 'thirty days', $rows[0]['reason'] );
		$this->assertSame( (string) $admin, (string) $rows[0]['suspended_by'], 'The original issuer stays.' );
		$this->assertSame( 1, $fired );

		$thirty = (string) $rows[0]['expires_at'];
		$fired  = $this->count_suspended_hooks(
			function () use ( $user_id, $admin ): void {
				$this->service->suspend_user( $user_id, $admin, 'three days', array( 'duration_days' => 3 ) );
			}
		);
		$this->assertSame( 0, $fired, 'A weaker request is a no-op.' );
		$this->assertSame( $thirty, (string) $this->active_rows( $user_id )[0]['expires_at'] );
		$this->assertSame( 'thirty days', $this->active_rows( $user_id )[0]['reason'] );
	}

	/**
	 * A system suspension that a person strengthens takes that person as issuer.
	 *
	 * @return void
	 */
	public function test_system_row_takes_the_strengthening_actor(): void {
		$admin   = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$user_id = self::factory()->user->create();

		$this->service->suspend( $user_id, 'auto', 3, false, 0 );
		$this->service->suspend( $user_id, 'ban', 0, true, $admin );

		$row = $this->active_rows( $user_id )[0];
		$this->assertSame( (string) $admin, (string) $row['suspended_by'] );
		$this->assertNull( $row['expires_at'] );
	}

	/**
	 * Run strengthen_active_suspension() with a row the caller read earlier.
	 *
	 * @param array<string,mixed> $stale         The row as read before a concurrent change.
	 * @param string|null         $expires_at    New expiry.
	 * @param int|null            $duration_days New length.
	 * @param bool                $hide          New hide flag.
	 * @return bool
	 */
	private function strengthen_from( array $stale, ?string $expires_at, ?int $duration_days, bool $hide ): bool {
		$method = new \ReflectionMethod( ModerationService::class, 'strengthen_active_suspension' );
		$method->setAccessible( true );
		return (bool) $method->invoke( $this->service, $stale, 1, 'concurrent', $expires_at, $duration_days, $hide, 'suspend_user', array() );
	}

	/**
	 * A sanction decided on a stale read never weakens what another one wrote first.
	 *
	 * @return void
	 */
	public function test_a_stale_read_does_not_overwrite_a_permanent_ban(): void {
		global $wpdb;

		$user_id = self::factory()->user->create();
		$this->service->suspend( $user_id, 'timed', 3, false, 0 );
		$stale = $this->service->get_active_suspension( $user_id );
		// A concurrent ban lands first.
		$wpdb->update( $wpdb->prefix . 'bn_user_suspensions', array( 'expires_at' => null, 'hide_posts' => 1 ), array( 'id' => $stale['id'] ) );

		$fired = $this->count_suspended_hooks(
			function () use ( $stale ): void {
				$this->assertFalse( $this->strengthen_from( $stale, gmdate( 'Y-m-d H:i:s', time() + 30 * DAY_IN_SECONDS ), 30, false ) );
			}
		);

		$row = $this->active_rows( $user_id )[0];
		$this->assertNull( $row['expires_at'], 'The ban stays permanent.' );
		$this->assertSame( '1', (string) $row['hide_posts'] );
		$this->assertSame( 0, $fired );
	}

	/**
	 * A suspension lifted between the read and the write is not re-imposed or announced.
	 *
	 * @return void
	 */
	public function test_a_lift_between_read_and_write_fires_nothing(): void {
		$user_id = self::factory()->user->create();
		$this->service->suspend( $user_id, 'timed', 3, false, 0 );
		$stale = $this->service->get_active_suspension( $user_id );
		$this->service->unsuspend( $user_id );

		$fired = $this->count_suspended_hooks(
			function () use ( $stale ): void {
				$this->assertFalse( $this->strengthen_from( $stale, null, null, true ) );
			}
		);

		$this->assertSame( array(), $this->active_rows( $user_id ) );
		$this->assertSame( 0, $fired );
	}

	/**
	 * An administrator who turns a moderator's suspension into a ban owns the ban:
	 * the moderator can no longer lift it, the administrator can.
	 *
	 * @return void
	 */
	public function test_a_higher_rank_upgrade_takes_ownership_of_the_ban(): void {
		$admin     = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$moderator = self::factory()->user->create();
		buddynext_service( 'roles' )->set_role( $moderator, 'moderator' );
		$user_id = self::factory()->user->create();

		$this->assertIsInt( $this->service->suspend_user( $user_id, $moderator, 'three days', array( 'duration_days' => 3 ) ) );
		$this->service->suspend_user( $user_id, $admin, 'permanent', array( 'hide_posts' => true ) );

		$row = $this->active_rows( $user_id )[0];
		$this->assertNull( $row['expires_at'] );
		$this->assertSame( (string) $admin, (string) $row['suspended_by'], 'The administrator now owns the ban.' );

		$refused = $this->service->unsuspend_user( $user_id, $moderator );
		$this->assertWPError( $refused );
		$this->assertSame( 403, $refused->get_error_data()['status'] );
		$this->assertTrue( $this->service->is_suspended( $user_id ) );

		$this->assertTrue( $this->service->unsuspend_user( $user_id, $admin ) );
	}

	/**
	 * A lower rank that strengthens an administrator's suspension never takes it over.
	 *
	 * @return void
	 */
	public function test_a_lower_rank_upgrade_keeps_the_higher_issuer(): void {
		$admin     = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$moderator = self::factory()->user->create();
		buddynext_service( 'roles' )->set_role( $moderator, 'moderator' );
		$user_id = self::factory()->user->create();

		$this->service->suspend_user( $user_id, $admin, 'three days', array( 'duration_days' => 3 ) );
		$this->service->suspend_user( $user_id, $moderator, 'thirty days', array( 'duration_days' => 30 ) );

		$this->assertSame( (string) $admin, (string) $this->active_rows( $user_id )[0]['suspended_by'] );
	}

	/**
	 * A weaker request that only turns hiding on keeps the ban's reason and term.
	 *
	 * @return void
	 */
	public function test_a_hide_only_upgrade_keeps_the_stronger_reason(): void {
		$admin   = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$user_id = self::factory()->user->create();

		$this->service->suspend_user( $user_id, $admin, 'permanent', array() );
		$this->service->suspend_user( $user_id, $admin, 'sixty days', array( 'duration_days' => 60, 'hide_posts' => true ) );

		$row = $this->active_rows( $user_id )[0];
		$this->assertSame( '1', (string) $row['hide_posts'], 'Hiding turned on.' );
		$this->assertNull( $row['expires_at'], 'The term stays permanent.' );
		$this->assertSame( 'permanent', $row['reason'], 'The reason of the stronger sanction stays.' );
	}
}
