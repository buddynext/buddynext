<?php
/**
 * Tests for SpaceMemberService.
 *
 * @package BuddyNext\Tests\Spaces
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Spaces;

use BuddyNext\Core\Installer;
use BuddyNext\Spaces\SpaceMemberService;
use BuddyNext\Spaces\SpaceService;

/**
 * @covers \BuddyNext\Spaces\SpaceMemberService
 */
class SpaceMemberServiceTest extends \WP_UnitTestCase {

	private SpaceMemberService $service;
	private SpaceService $spaces;
	private int $owner_id;
	private int $space_id;

	public function set_up(): void {
		parent::set_up();
		Installer::run();
		$this->spaces   = new SpaceService();
		$this->service  = new SpaceMemberService();
		$this->owner_id = self::factory()->user->create();
		$this->space_id = $this->spaces->create(
			$this->owner_id,
			array(
				'name' => 'Test Space',
				'slug' => 'test-space-members',
				'type' => 'open',
			)
		);
	}

	public function test_join_open_space(): void {
		$user_id = self::factory()->user->create();

		$result = $this->service->join( $this->space_id, $user_id );

		$this->assertTrue( $result );
		$this->assertTrue( $this->service->is_member( $this->space_id, $user_id ) );
	}

	public function test_new_member_hears_new_posts_in_the_bell_by_default(): void {
		// Owner ruling, 12 Oct 2026 (card 10393846811), replacing card 10294398101
		// item 7: a member who joins a space hears from it. New posts reach the
		// bell until they turn it down, and by default never their inbox.
		$user_id = self::factory()->user->create();

		$this->service->join( $this->space_id, $user_id );

		$this->assertSame(
			'all',
			$this->service->get_notification_pref( $this->space_id, $user_id ),
			'A member joining a space (owner default unset) hears about new posts.'
		);

		$catalogue = ( new \BuddyNext\Notifications\NotificationPrefCatalogue() )->all();
		$this->assertTrue( (bool) $catalogue['bn.space_new_post']['default_on_site'], 'In the bell.' );
		$this->assertSame( 'off', $catalogue['bn.space_new_post']['default_email_freq'], 'Not by email unless the member asks.' );
	}

	public function test_space_owner_can_still_set_a_quieter_default(): void {
		update_space_meta( $this->space_id, 'default_notification_pref', 'mentions_only' );
		$user_id = self::factory()->user->create();

		$this->service->join( $this->space_id, $user_id );

		$this->assertSame( 'mentions_only', $this->service->get_notification_pref( $this->space_id, $user_id ) );
	}

	public function test_duplicate_join_is_safe(): void {
		$user_id = self::factory()->user->create();

		$this->service->join( $this->space_id, $user_id );
		$result = $this->service->join( $this->space_id, $user_id );

		$this->assertTrue( $result );
		$this->assertSame( 1, $this->service->member_count( $this->space_id ) - 1 ); // -1 for owner
	}

	public function test_leave_removes_member(): void {
		$user_id = self::factory()->user->create();

		$this->service->join( $this->space_id, $user_id );
		$this->service->leave( $this->space_id, $user_id );

		$this->assertFalse( $this->service->is_member( $this->space_id, $user_id ) );
	}

	public function test_owner_cannot_leave(): void {
		$result = $this->service->leave( $this->space_id, $this->owner_id );

		$this->assertWPError( $result );
		$this->assertSame( 'owner_cannot_leave', $result->get_error_code() );
	}

	public function test_get_role_returns_correct_value(): void {
		$user_id = self::factory()->user->create();
		$this->service->join( $this->space_id, $user_id );

		$role = $this->service->get_role( $this->space_id, $user_id );

		$this->assertSame( 'member', $role );
	}

	public function test_get_role_returns_owner_for_creator(): void {
		$role = $this->service->get_role( $this->space_id, $this->owner_id );

		$this->assertSame( 'owner', $role );
	}

	public function test_change_role_by_owner(): void {
		$user_id = self::factory()->user->create();
		$this->service->join( $this->space_id, $user_id );

		$result = $this->service->change_role( $this->space_id, $user_id, 'moderator', $this->owner_id );

		$this->assertTrue( $result );
		$this->assertSame( 'moderator', $this->service->get_role( $this->space_id, $user_id ) );
	}

	public function test_change_role_by_non_owner_returns_error(): void {
		$user_id    = self::factory()->user->create();
		$other_user = self::factory()->user->create();
		$this->service->join( $this->space_id, $user_id );
		$this->service->join( $this->space_id, $other_user );

		$result = $this->service->change_role( $this->space_id, $user_id, 'moderator', $other_user );

		$this->assertWPError( $result );
	}

	public function test_member_count_increments_on_join(): void {
		$initial = $this->service->member_count( $this->space_id );
		$user_id = self::factory()->user->create();

		$this->service->join( $this->space_id, $user_id );

		$this->assertSame( $initial + 1, $this->service->member_count( $this->space_id ) );
	}

	public function test_member_count_decrements_on_leave(): void {
		$user_id = self::factory()->user->create();
		$this->service->join( $this->space_id, $user_id );
		$after_join = $this->service->member_count( $this->space_id );

		$this->service->leave( $this->space_id, $user_id );

		$this->assertSame( $after_join - 1, $this->service->member_count( $this->space_id ) );
	}

	public function test_get_members_returns_list(): void {
		$user_id = self::factory()->user->create();
		$this->service->join( $this->space_id, $user_id );

		$members = $this->service->get_members( $this->space_id );

		$user_ids = array_column( $members, 'user_id' );
		$this->assertContains( $user_id, $user_ids );
		$this->assertContains( $this->owner_id, $user_ids );
	}

	// ── request_join ────────────────────────────────────────────────────────

	public function test_request_join_creates_pending_status(): void {
		$user_id    = self::factory()->user->create();
		$private_id = $this->spaces->create(
			$this->owner_id,
			array(
				'name' => 'Private Space',
				'slug' => 'private-space-req',
				'type' => 'private',
			)
		);

		$this->service->request_join( $private_id, $user_id );

		$this->assertSame( 'pending', $this->service->get_status( $private_id, $user_id ) );
		$this->assertFalse( $this->service->is_member( $private_id, $user_id ) );
	}

	public function test_request_join_is_idempotent(): void {
		$user_id    = self::factory()->user->create();
		$private_id = $this->spaces->create(
			$this->owner_id,
			array(
				'name' => 'Private Idempotent',
				'slug' => 'private-idempotent',
				'type' => 'private',
			)
		);

		$this->service->request_join( $private_id, $user_id );
		$result = $this->service->request_join( $private_id, $user_id );

		$this->assertTrue( $result );
	}

	// ── invite ──────────────────────────────────────────────────────────────

	public function test_invite_creates_invited_status(): void {
		$user_id   = self::factory()->user->create();
		$secret_id = $this->spaces->create(
			$this->owner_id,
			array(
				'name' => 'Secret Space',
				'slug' => 'secret-space-invite',
				'type' => 'secret',
			)
		);

		$result = $this->service->invite( $secret_id, $this->owner_id, $user_id );

		$this->assertTrue( $result );
		$this->assertSame( 'invited', $this->service->get_status( $secret_id, $user_id ) );
	}

	public function test_invite_by_non_mod_returns_error(): void {
		$user_a    = self::factory()->user->create();
		$user_b    = self::factory()->user->create();
		$secret_id = $this->spaces->create(
			$this->owner_id,
			array(
				'name' => 'Secret Perm',
				'slug' => 'secret-perm-invite',
				'type' => 'secret',
			)
		);
		$this->service->join( $secret_id, $user_a ); // force join for test.

		$result = $this->service->invite( $secret_id, $user_a, $user_b );

		$this->assertWPError( $result );
		$this->assertSame( 'forbidden', $result->get_error_code() );
	}

	// ── approve_request ─────────────────────────────────────────────────────

	public function test_approve_request_makes_member_active(): void {
		$user_id    = self::factory()->user->create();
		$private_id = $this->spaces->create(
			$this->owner_id,
			array(
				'name' => 'Private Approve',
				'slug' => 'private-approve',
				'type' => 'private',
			)
		);
		$this->service->request_join( $private_id, $user_id );

		$result = $this->service->approve_request( $private_id, $this->owner_id, $user_id );

		$this->assertTrue( $result );
		$this->assertTrue( $this->service->is_member( $private_id, $user_id ) );
		$this->assertSame( 'active', $this->service->get_status( $private_id, $user_id ) );
	}

	/**
	 * Approving is a join: a buddynext_can_join_space refusal (seat cap, plan,
	 * invite-only) is shown to the admin and the member stays pending.
	 *
	 * @return void
	 */
	public function test_approve_request_honours_the_join_gate(): void {
		$user_id    = self::factory()->user->create();
		$private_id = $this->spaces->create(
			$this->owner_id,
			array(
				'name' => 'Gated Approve',
				'slug' => 'gated-approve-' . wp_rand( 1000, 9999 ),
				'type' => 'private',
			)
		);
		$this->service->request_join( $private_id, $user_id );

		$seen = '';
		$deny = static function ( $can, $space, $uid, $action ) use ( &$seen ) {
			$seen = $action;
			return false;
		};
		add_filter( 'buddynext_can_join_space', $deny, 10, 4 );
		$result = $this->service->approve_request( $private_id, $this->owner_id, $user_id );
		remove_filter( 'buddynext_can_join_space', $deny, 10 );

		$this->assertWPError( $result );
		$this->assertSame( 'cannot_join_space', $result->get_error_code() );
		$this->assertStringContainsString( 'stays pending', $result->get_error_message() );
		$this->assertSame( 'approve', $seen, 'Listeners can tell an approval from a self-join.' );
		$this->assertSame( 'pending', $this->service->get_status( $private_id, $user_id ) );
	}

	public function test_approve_request_no_pending_returns_error(): void {
		$user_id = self::factory()->user->create();

		$result = $this->service->approve_request( $this->space_id, $this->owner_id, $user_id );

		$this->assertWPError( $result );
		$this->assertSame( 'no_pending_request', $result->get_error_code() );
	}

	// ── ban ─────────────────────────────────────────────────────────────────

	public function test_ban_removes_from_active_members(): void {
		$user_id = self::factory()->user->create();
		$this->service->join( $this->space_id, $user_id );

		$this->service->ban_from_space( $this->space_id, $user_id, $this->owner_id );

		$this->assertFalse( $this->service->is_member( $this->space_id, $user_id ) );
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}bn_space_members WHERE space_id = %d AND user_id = %d", $this->space_id, $user_id ) );
		$this->assertSame( 0, $rows, 'The membership row goes; the ban lives in bn_space_bans.' );
		$this->assertSame( 'banned', $this->service->get_status( $this->space_id, $user_id ), 'The status reads the ban, row or not.' );
		$this->assertTrue( $this->service->is_banned_from_space( $this->space_id, $user_id ) );
	}

	public function test_ban_reason_is_kept_in_the_moderation_log(): void {
		global $wpdb;
		$user_id = self::factory()->user->create();
		$this->service->join( $this->space_id, $user_id );

		$this->service->ban_from_space( $this->space_id, $user_id, $this->owner_id, 'spam links' );
		$this->service->unban_from_space( $this->space_id, $user_id, $this->owner_id );

		$note = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT note FROM {$wpdb->prefix}bn_mod_log WHERE action = 'space_ban' AND target_user_id = %d AND space_id = %d",
				$user_id,
				$this->space_id
			)
		);
		$this->assertSame( 'spam links', $note, 'The reason must outlive the ban row.' );
	}

	public function test_banned_user_cannot_rejoin(): void {
		$user_id = self::factory()->user->create();
		$this->service->join( $this->space_id, $user_id );
		$this->service->ban_from_space( $this->space_id, $user_id, $this->owner_id );

		$result = $this->service->join( $this->space_id, $user_id );

		$this->assertWPError( $result );
		$this->assertSame( 'user_banned', $result->get_error_code() );
	}

	public function test_ban_owner_returns_error(): void {
		$result = $this->service->ban_from_space( $this->space_id, $this->owner_id, $this->owner_id );

		$this->assertWPError( $result );
		$this->assertSame( 'cannot_ban_owner', $result->get_error_code() );
	}

	// ── get_pending_requests ─────────────────────────────────────────────────

	public function test_get_pending_requests_returns_pending_users(): void {
		$user_a     = self::factory()->user->create();
		$user_b     = self::factory()->user->create();
		$private_id = $this->spaces->create(
			$this->owner_id,
			array(
				'name' => 'Private Pending',
				'slug' => 'private-pending-list',
				'type' => 'private',
			)
		);
		$this->service->request_join( $private_id, $user_a );
		$this->service->request_join( $private_id, $user_b );

		$requests = $this->service->get_pending_requests( $private_id );

		$user_ids = array_column( $requests, 'user_id' );
		$this->assertContains( $user_a, $user_ids );
		$this->assertContains( $user_b, $user_ids );
	}

	// ── get_status ───────────────────────────────────────────────────────────

	public function test_get_status_returns_null_for_unknown_user(): void {
		$user_id = self::factory()->user->create();

		$status = $this->service->get_status( $this->space_id, $user_id );

		$this->assertNull( $status );
	}

	public function test_get_status_active_after_join(): void {
		$user_id = self::factory()->user->create();
		$this->service->join( $this->space_id, $user_id );

		$status = $this->service->get_status( $this->space_id, $user_id );

		$this->assertSame( 'active', $status );
	}

	// ── hook contract tests ──────────────────────────────────────────────────

	public function test_join_fires_buddynext_space_member_joined(): void {
		$captured = null;
		$user_id  = self::factory()->user->create();
		add_action(
			'buddynext_space_member_joined',
			function ( int $space_id, int $user_id, string $role ) use ( &$captured ): void {
				$captured = array( $space_id, $user_id, $role );
			},
			10,
			3
		);

		$this->service->join( $this->space_id, $user_id );

		$this->assertSame( array( $this->space_id, $user_id, 'member' ), $captured );
	}

	public function test_cancelling_a_pending_request_through_leave_is_not_a_member_leaving(): void {
		$private = $this->spaces->create(
			$this->owner_id,
			array(
				'name' => 'Private Cancel',
				'slug' => 'private-cancel',
				'type' => 'private',
			)
		);
		$user_id = self::factory()->user->create();
		$this->service->request_join( $private, $user_id );

		$left      = did_action( 'buddynext_space_member_left' );
		$cancelled = did_action( 'buddynext_space_join_request_cancelled' );
		$count     = (int) $this->spaces->get( $private )['member_count'];

		$this->assertTrue( $this->service->leave( $private, $user_id ) );

		$this->assertSame( $left, did_action( 'buddynext_space_member_left' ) );
		$this->assertSame( $cancelled + 1, did_action( 'buddynext_space_join_request_cancelled' ) );
		$this->assertNull( $this->service->get_status( $private, $user_id ) );
		$this->assertSame( $count, (int) $this->spaces->get( $private )['member_count'] );
	}

	public function test_declining_a_request_or_an_invitation_is_not_a_member_leaving(): void {
		$private = $this->spaces->create(
			$this->owner_id,
			array(
				'name' => 'Private Decline',
				'slug' => 'private-decline',
				'type' => 'private',
			)
		);
		$requester = self::factory()->user->create();
		$invited   = self::factory()->user->create();
		$this->service->request_join( $private, $requester );
		$this->service->invite( $private, $this->owner_id, $invited );

		$left = did_action( 'buddynext_space_member_left' );

		$this->service->decline_request( $private, $this->owner_id, $requester );
		$this->service->leave( $private, $invited );

		$this->assertSame( $left, did_action( 'buddynext_space_member_left' ) );
		$this->assertNull( $this->service->get_status( $private, $invited ) );
	}

	public function test_a_real_leave_still_fires_and_a_legacy_ban_row_survives_leave(): void {
		$member = self::factory()->user->create();
		$this->service->join( $this->space_id, $member );
		$left = did_action( 'buddynext_space_member_left' );
		$this->service->leave( $this->space_id, $member );
		$this->assertSame( $left + 1, did_action( 'buddynext_space_member_left' ) );

		global $wpdb;
		$banned = self::factory()->user->create();
		$wpdb->insert(
			$wpdb->prefix . 'bn_space_members',
			array(
				'space_id'  => $this->space_id,
				'user_id'   => $banned,
				'role'      => 'member',
				'status'    => 'banned',
				'joined_at' => current_time( 'mysql', true ),
			)
		);
		$this->service->leave( $this->space_id, $banned );
		$this->assertSame( 'banned', $this->service->get_status( $this->space_id, $banned ) );
	}

	/**
	 * Plant a stale status: what leave() must not trust.
	 *
	 * @param int    $space_id Space.
	 * @param int    $user_id  User.
	 * @param string $status   Status to cache, whatever the row says.
	 * @return void
	 */
	private function cache_status( int $space_id, int $user_id, string $status ): void {
		wp_cache_set( "status_{$space_id}_{$user_id}", $status, 'buddynext_space_members' );
	}

	public function test_leave_acts_on_the_row_not_a_stale_cached_status(): void {
		// Approved a moment ago, cache still says pending: a real leave, counted.
		$approved = self::factory()->user->create();
		$this->service->join( $this->space_id, $approved );
		$this->cache_status( $this->space_id, $approved, 'pending' );
		$left  = did_action( 'buddynext_space_member_left' );
		$count = (int) $this->spaces->get( $this->space_id )['member_count'];

		$this->assertTrue( $this->service->leave( $this->space_id, $approved ) );
		$this->assertSame( $left + 1, did_action( 'buddynext_space_member_left' ) );
		$this->assertSame( $count - 1, (int) $this->spaces->get( $this->space_id )['member_count'] );

		// Row is pending, cache says active: no member_left and the count holds.
		$private = $this->spaces->create(
			$this->owner_id,
			array(
				'name' => 'Private Stale',
				'slug' => 'private-stale',
				'type' => 'private',
			)
		);
		$pending = self::factory()->user->create();
		$this->service->request_join( $private, $pending );
		$this->cache_status( $private, $pending, 'active' );
		$left  = did_action( 'buddynext_space_member_left' );
		$count = (int) $this->spaces->get( $private )['member_count'];

		$this->assertTrue( $this->service->leave( $private, $pending ) );
		$this->assertSame( $left, did_action( 'buddynext_space_member_left' ) );
		$this->assertSame( $count, (int) $this->spaces->get( $private )['member_count'] );

		// Row is a legacy ban, cache says active: the ban survives.
		global $wpdb;
		$banned = self::factory()->user->create();
		$wpdb->insert(
			$wpdb->prefix . 'bn_space_members',
			array(
				'space_id'  => $this->space_id,
				'user_id'   => $banned,
				'role'      => 'member',
				'status'    => 'banned',
				'joined_at' => current_time( 'mysql', true ),
			)
		);
		$this->cache_status( $this->space_id, $banned, 'active' );
		$left = did_action( 'buddynext_space_member_left' );
		$this->service->leave( $this->space_id, $banned );
		$this->assertSame( $left, did_action( 'buddynext_space_member_left' ) );
		$this->assertSame(
			'banned',
			$wpdb->get_var( $wpdb->prepare( "SELECT status FROM {$wpdb->prefix}bn_space_members WHERE space_id = %d AND user_id = %d", $this->space_id, $banned ) )
		);
	}

	public function test_cancel_request_on_a_stale_pending_cache_does_not_claim_a_cancel(): void {
		$member = self::factory()->user->create();
		$this->service->join( $this->space_id, $member );
		$this->cache_status( $this->space_id, $member, 'pending' );
		$cancelled = did_action( 'buddynext_space_join_request_cancelled' );

		$result = $this->service->cancel_request( $this->space_id, $member );

		$this->assertWPError( $result );
		$this->assertSame( $cancelled, did_action( 'buddynext_space_join_request_cancelled' ) );
		$this->assertSame( 'active', $this->service->get_status( $this->space_id, $member ) );
	}

	public function test_leave_fires_buddynext_space_member_left(): void {
		$user_id = self::factory()->user->create();
		$this->service->join( $this->space_id, $user_id );

		$captured = null;
		add_action(
			'buddynext_space_member_left',
			function ( int $space_id, int $user_id ) use ( &$captured ): void {
				$captured = array( $space_id, $user_id );
			},
			10,
			2
		);

		$this->service->leave( $this->space_id, $user_id );

		$this->assertSame( array( $this->space_id, $user_id ), $captured );
	}

	public function test_ban_fires_buddynext_space_member_removed(): void {
		$user_id = self::factory()->user->create();
		$this->service->join( $this->space_id, $user_id );

		$captured = null;
		add_action(
			'buddynext_space_member_removed',
			function ( int $space_id, int $user_id, int $by_user_id ) use ( &$captured ): void {
				$captured = array( $space_id, $user_id, $by_user_id );
			},
			10,
			3
		);

		$this->service->ban_from_space( $this->space_id, $user_id, $this->owner_id );

		$this->assertSame( array( $this->space_id, $user_id, $this->owner_id ), $captured );
	}

	public function test_request_join_fires_buddynext_space_join_requested(): void {
		$user_id    = self::factory()->user->create();
		$private_id = $this->spaces->create(
			$this->owner_id,
			array(
				'name' => 'Private Hook Test',
				'slug' => 'private-hook-test',
				'type' => 'private',
			)
		);

		$captured = null;
		add_action(
			'buddynext_space_join_requested',
			function ( int $space_id, int $user_id ) use ( &$captured ): void {
				$captured = array( $space_id, $user_id );
			},
			10,
			2
		);

		$this->service->request_join( $private_id, $user_id );

		$this->assertSame( array( $private_id, $user_id ), $captured );
	}

	public function test_approve_request_fires_buddynext_space_join_approved(): void {
		$user_id    = self::factory()->user->create();
		$private_id = $this->spaces->create(
			$this->owner_id,
			array(
				'name' => 'Private Approve Hook',
				'slug' => 'private-approve-hook',
				'type' => 'private',
			)
		);
		$this->service->request_join( $private_id, $user_id );

		$captured = null;
		add_action(
			'buddynext_space_join_approved',
			function ( int $space_id, int $user_id, int $by_user_id ) use ( &$captured ): void {
				$captured = array( $space_id, $user_id, $by_user_id );
			},
			10,
			3
		);

		$this->service->approve_request( $private_id, $this->owner_id, $user_id );

		$this->assertSame( array( $private_id, $user_id, $this->owner_id ), $captured );
	}

	/* ── Surface 2 + 3: notification pref + cache invalidation ────── */

	public function test_set_notification_pref_writes_and_invalidates_cache(): void {
		$user_id = self::factory()->user->create();
		$this->service->join( $this->space_id, $user_id );

		// Warm the role cache.
		$this->service->get_role( $this->space_id, $user_id );

		$result = $this->service->set_notification_pref( $this->space_id, $user_id, 'mentions_only' );
		$this->assertTrue( $result );

		$this->assertSame( 'mentions_only', $this->service->get_notification_pref( $this->space_id, $user_id ) );

		$cache_key = "role_{$this->space_id}_{$user_id}";
		$this->assertFalse( wp_cache_get( $cache_key, 'buddynext_space_members' ) );
	}

	public function test_set_notification_pref_rejects_invalid_value(): void {
		$user_id = self::factory()->user->create();
		$this->service->join( $this->space_id, $user_id );

		$result = $this->service->set_notification_pref( $this->space_id, $user_id, 'turbo' );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'invalid_pref', $result->get_error_code() );
	}

	public function test_set_notification_pref_rejects_non_member(): void {
		$user_id = self::factory()->user->create();
		$result  = $this->service->set_notification_pref( $this->space_id, $user_id, 'all' );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'not_a_member', $result->get_error_code() );
	}

	public function test_cancel_request_removes_pending_row_and_invalidates_cache(): void {
		$user_id    = self::factory()->user->create();
		$private_id = $this->spaces->create(
			$this->owner_id,
			array(
				'name' => 'Cancel Space',
				'slug' => 'cancel-request-space',
				'type' => 'private',
			)
		);

		$this->service->request_join( $private_id, $user_id );
		$this->assertSame( 'pending', $this->service->get_status( $private_id, $user_id ) );

		$this->service->get_status( $private_id, $user_id );

		$result = $this->service->cancel_request( $private_id, $user_id );
		$this->assertTrue( $result );

		$status_key = "status_{$private_id}_{$user_id}";
		$this->assertFalse( wp_cache_get( $status_key, 'buddynext_space_members' ) );

		$this->assertNull( $this->service->get_status( $private_id, $user_id ) );
	}

	public function test_change_role_invalidates_member_caches(): void {
		$user_id = self::factory()->user->create();
		$this->service->join( $this->space_id, $user_id );

		$this->service->get_role( $this->space_id, $user_id );

		$this->service->change_role( $this->space_id, $user_id, 'moderator', $this->owner_id );

		$role_key = "role_{$this->space_id}_{$user_id}";
		$this->assertFalse( wp_cache_get( $role_key, 'buddynext_space_members' ) );
		$this->assertSame( 'moderator', $this->service->get_role( $this->space_id, $user_id ) );
	}

	/**
	 * Unbanning must clear BOTH surfaces, or it does not actually unban.
	 *
	 * Releases up to 1.2.6 also flipped the membership row to status='banned',
	 * which is_space_banned() and join() still honour. An unban that cleared only
	 * the bn_space_bans row left those members locked out with nothing to explain why.
	 */
	public function test_unban_clears_soft_ban_and_member_can_rejoin(): void {
		global $wpdb;

		$user_id = self::factory()->user->create();
		$this->assertTrue( $this->service->ban_from_space( $this->space_id, $user_id, $this->owner_id ) );

		// The soft-ban row an earlier release would have left behind.
		$wpdb->insert(
			$wpdb->prefix . 'bn_space_members',
			array(
				'space_id'  => $this->space_id,
				'user_id'   => $user_id,
				'role'      => 'member',
				'status'    => 'banned',
				'joined_at' => current_time( 'mysql', true ),
			)
		);
		wp_cache_flush();
		$this->assertSame( 'banned', $this->service->get_status( $this->space_id, $user_id ) );

		$this->assertTrue( $this->service->unban_from_space( $this->space_id, $user_id, $this->owner_id ) );

		// Hard ban gone...
		$bans = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->prefix}bn_space_bans WHERE space_id = %d AND user_id = %d",
				$this->space_id,
				$user_id
			)
		);
		$this->assertSame( 0, $bans );

		// ...and the soft ban with it.
		$this->assertNotSame( 'banned', (string) $this->service->get_status( $this->space_id, $user_id ) );

		// The whole point: they can come back.
		$this->assertTrue( $this->service->join( $this->space_id, $user_id ) );
		$this->assertSame( 'member', $this->service->get_role( $this->space_id, $user_id ) );
	}

	/**
	 * get_member_ids() walks EVERY active member of a space past the 200-row cap
	 * that get_members() clamps to, in a stable order with no repeats or skips,
	 * and the full walk matches count_members(). Regression guard for Basecamp
	 * 10229921690: a consumer computing a subset over a large space's membership
	 * (paid/free split by intersecting with an external set) undercounted past 200
	 * because the only id source, get_members(), was capped.
	 *
	 * @covers \BuddyNext\Spaces\SpaceMemberService::get_member_ids
	 */
	public function test_get_member_ids_walks_the_whole_roster_past_the_cap(): void {
		global $wpdb;

		// Seed 250 active members directly. Id-only reads do not join wp_users, so
		// 250 factory users would be needless overhead — the row is all that counts.
		$now = current_time( 'mysql', true );
		for ( $u = 1001; $u <= 1250; $u++ ) {
			$wpdb->insert(
				$wpdb->prefix . 'bn_space_members',
				array(
					'space_id'  => $this->space_id,
					'user_id'   => $u,
					'role'      => 'member',
					'status'    => 'active',
					'joined_at' => $now,
				)
			);
		}

		$total = $this->service->count_members( $this->space_id );
		$this->assertGreaterThan( 200, $total, 'the seeded roster exceeds the hydrated-read cap' );

		// The hydrated read is still capped — this is the limitation the id read exists for.
		$this->assertLessThanOrEqual( 200, count( $this->service->get_members( $this->space_id, 0, 0 ) ) );

		// Walk id-only in pages and collect every id.
		$walked = array();
		$offset = 0;
		do {
			$page   = $this->service->get_member_ids( $this->space_id, 0, 100, $offset );
			$walked = array_merge( $walked, $page );
			$offset += 100;
		} while ( count( $page ) === 100 );

		$this->assertCount( $total, $walked, 'the id walk returns every member, past the 200 cap' );
		$this->assertSame( count( $walked ), count( array_unique( $walked ) ), 'no id repeats across pages' );

		$sorted = $walked;
		sort( $sorted, SORT_NUMERIC );
		$this->assertSame( $sorted, $walked, 'ids come back in a stable ascending order' );
	}
}
