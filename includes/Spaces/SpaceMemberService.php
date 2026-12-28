<?php // phpcs:disable WordPress.Files.FileName.NotHyphenatedLowercase,WordPress.Files.FileName.InvalidClassFileName -- PSR-4 naming used throughout this plugin.
/**
 * Space membership service.
 *
 * Manages join, leave, invite, ban, and role changes for space members.
 * Member counts are kept in sync with the denormalized bn_spaces.member_count
 * column. The owner cannot leave — they must delete or transfer ownership.
 *
 * Membership lifecycle by space type:
 *   Open    — user calls join() → status='active' immediately.
 *   Private — user calls request_join() → status='pending';
 *             owner/mod calls approve_request() → status='active'.
 *   Secret  — owner/mod calls invite() → status='invited';
 *             user calls join() → status converted to 'active'.
 *
 * @package BuddyNext\Spaces
 */

declare( strict_types=1 );

namespace BuddyNext\Spaces;

use BuddyNext\Core\CacheService;
use WP_Error;

/**
 * Handles space membership operations.
 */
class SpaceMemberService {

	/**
	 * Longest ban reason kept, in characters.
	 *
	 * @var int
	 */
	public const BAN_REASON_MAX = 500;

	/**
	 * Which memberships a site moderator can ban from (sm = bn_space_members,
	 * s = bn_spaces): active, not the owner, in an unarchived Space. Shared by
	 * bannable_space_rows() and space_ban_reach() so the button and its picker agree.
	 *
	 * @var string
	 */
	private const BANNABLE_WHERE = "sm.status = 'active' AND sm.role <> 'owner' AND s.owner_id <> sm.user_id AND s.is_archived = 0";


	/**
	 * Cache group.
	 */
	private const CACHE_GROUP = 'buddynext_space_members';

	/**
	 * Cache TTL in seconds.
	 */
	private const CACHE_TTL = 600;

	/**
	 * Valid member roles.
	 */
	private const ALLOWED_ROLES = array( 'owner', 'moderator', 'member' );

	/**
	 * Hard cap on rows returned by a single roster read — a member list is ALWAYS
	 * bounded so no caller can load a full 50k roster into memory. Paginate via
	 * $offset for more. The historic $limit = 0 "all" default now clamps to this.
	 */
	private const MAX_MEMBERS_PER_QUERY = 200;

	/**
	 * Hard cap on an ID-ONLY roster page ({@see get_member_ids()}). Higher than
	 * MAX_MEMBERS_PER_QUERY because a bare user_id column is cheap to read where a
	 * hydrated roster row (name, nicename, avatar) is not — this is the read a
	 * consumer walks in batches to compute a subset over a large space's whole
	 * membership. Still bounded, so no caller loads a 50k roster in one query.
	 */
	private const MAX_MEMBER_IDS_PER_QUERY = 1000;

	// ── Public membership API ───────────────────────────────────────────────

	/**
	 * Resolve the space's configured default notification preference for new
	 * members, used by every membership-creation path (join / request / invite)
	 * so the owner's "Default notifications for new members" setting is honoured
	 * once, in one place.
	 *
	 * @param int $space_id Space ID.
	 * @return string One of 'all' | 'mentions_only' | 'none'.
	 */
	private function default_notification_pref( int $space_id ): string {
		$pref = (string) buddynext_get_space_field( $space_id, 'default_notification_pref' );

		// Fallback mirrors the field default (CoreSpaceFields): a new member hears
		// about new posts in the bell until they turn it down (owner ruling,
		// card 10393846811).
		return in_array( $pref, array( 'all', 'mentions_only', 'none' ), true ) ? $pref : 'all';
	}

	/**
	 * Why join() would refuse this member now, or null when it would let them in.
	 *
	 * The one rule for a direct join: the space exists and is not archived, its
	 * owner has not blocked the member, `buddynext_can_join_space` allows it, and
	 * the member is not banned. Callers that only need the answer (an email that
	 * names the community a member is about to join) ask this instead of joining.
	 *
	 * @param int $space_id Space.
	 * @param int $user_id  Member.
	 * @return WP_Error|null
	 */
	public function join_refusal( int $space_id, int $user_id ): ?WP_Error {
		// Pre-load space row so listeners on buddynext_can_join_space (including
		// Pro's gated-space gate) receive the actual required_ability + type.
		$space = $this->load_space_row( $space_id );

		// A missing space (just deleted, or a bad ID) must 404 before any DB write —
		// otherwise load_space_row's empty array slips past the archived check and a
		// membership row is inserted for a space_id that no longer exists.
		if ( empty( $space ) ) {
			return new WP_Error(
				'space_not_found',
				__( 'This space no longer exists.', 'buddynext' ),
				array( 'status' => 404 )
			);
		}

		// An archived space is read-only — it accepts no new members or requests.
		if ( buddynext_service( 'spaces' )->is_archived( $space_id ) ) {
			return new WP_Error(
				'space_archived',
				__( 'This space is archived and is not accepting new members.', 'buddynext' ),
				array( 'status' => 403 )
			);
		}

		$owner_refusal = $this->owner_block_refusal( $space, $user_id );
		if ( null !== $owner_refusal ) {
			return $owner_refusal;
		}

		/**
		 * Filter whether the user is permitted to join a space.
		 *
		 * Pro can return false to block access for non-members of a gated tier.
		 * When false is returned the method short-circuits with a WP_Error before
		 * any DB work is performed.
		 *
		 * @since 1.0.0
		 *
		 * @param bool   $can      Whether the user may proceed. Default true.
		 * @param array  $space    Space row from bn_spaces (empty array when row missing).
		 * @param int    $user_id  User attempting to join.
		 * @param string $action   Action being performed: 'join' here, 'request' from
		 *                         request_join(), 'approve' when an admin approves a request.
		 */
		$can = (bool) apply_filters( 'buddynext_can_join_space', true, $space, $user_id, 'join' );
		if ( ! $can ) {
			return $this->denied_join_error( $space_id, $user_id, $space, 'join' );
		}

		// Check hard ban (bn_space_bans) as well as soft ban (member status).
		if ( $this->is_hard_banned( $space_id, $user_id ) ) {
			return new WP_Error(
				'user_banned',
				\BuddyNext\Core\PermissionService::space_ban_message()
			);
		}

		if ( 'banned' === $this->get_status( $space_id, $user_id ) ) {
			return new WP_Error(
				'user_banned',
				\BuddyNext\Core\PermissionService::space_ban_message()
			);
		}

		return null;
	}

	/**
	 * Join a space directly (open spaces or accepting an invitation).
	 *
	 * For open spaces the status is set to 'active' immediately. If the user
	 * was previously invited (status='invited') their row is promoted to
	 * 'active'. A banned user cannot rejoin.
	 *
	 * @param int         $space_id  Space to join.
	 * @param int         $user_id   User joining.
	 * @param string|null $joined_at UTC join time (see Core\Backdate). Null means now.
	 * @return true|WP_Error
	 */
	public function join( int $space_id, int $user_id, ?string $joined_at = null ): bool|WP_Error {
		$refusal = $this->join_refusal( $space_id, $user_id );
		if ( null !== $refusal ) {
			return $refusal;
		}

		$status = $this->get_status( $space_id, $user_id );
		if ( 'active' === $status ) {
			return true; // Already a member — idempotent.
		}

		global $wpdb;

		if ( null !== $status ) {
			// Row exists (pending/invited) — promote to active.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$fields = array( 'status' => 'active' );
			if ( ! empty( $joined_at ) ) {
				$fields['joined_at'] = \BuddyNext\Core\Backdate::resolve( $joined_at );
			}
			$wpdb->update(
				$wpdb->prefix . 'bn_space_members',
				$fields,
				array(
					'space_id' => $space_id,
					'user_id'  => $user_id,
				),
				'%s',
				array( '%d', '%d' )
			);
		} else {
			// New member — seed notification preference from the space default.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->query(
				$wpdb->prepare(
					"INSERT IGNORE INTO {$wpdb->prefix}bn_space_members (space_id, user_id, role, status, notification_pref, joined_at)
					 VALUES (%d, %d, 'member', 'active', %s, %s)",
					$space_id,
					$user_id,
					$this->default_notification_pref( $space_id ),
					\BuddyNext\Core\Backdate::resolve( $joined_at )
				)
			);

			if ( 0 === $wpdb->rows_affected ) {
				return true; // Race condition — already inserted.
			}
		}

		$this->adjust_member_count( $space_id, 1 );
		$this->invalidate_cache( $space_id, $user_id );

		/**
		 * Fires after a user becomes an active space member.
		 *
		 * @param int    $space_id Space joined.
		 * @param int    $user_id  Joining user.
		 * @param string $role     Member role assigned (always 'member' on direct join).
		 */
		do_action( 'buddynext_space_member_joined', $space_id, $user_id, 'member' );

		return true;
	}

	/**
	 * Submit a join request for a private space (status='pending').
	 *
	 * A duplicate request is silently accepted (idempotent). A banned user
	 * cannot request to join.
	 *
	 * @param int         $space_id  Space to request membership in.
	 * @param int         $user_id   User requesting membership.
	 * @param string|null $joined_at UTC request time (see Core\Backdate). Null means now.
	 * @return true|WP_Error
	 */
	public function request_join( int $space_id, int $user_id, ?string $joined_at = null ): bool|WP_Error {
		// Pre-load space row so listeners receive the actual required_ability + type.
		$space = $this->load_space_row( $space_id );

		// A missing space (just deleted, or a bad ID) must 404 before any DB write —
		// otherwise load_space_row's empty array slips past the archived check and a
		// membership row is inserted for a space_id that no longer exists.
		if ( empty( $space ) ) {
			return new WP_Error(
				'space_not_found',
				__( 'This space no longer exists.', 'buddynext' ),
				array( 'status' => 404 )
			);
		}

		// An archived space is read-only — it accepts no new members or requests.
		if ( buddynext_service( 'spaces' )->is_archived( $space_id ) ) {
			return new WP_Error(
				'space_archived',
				__( 'This space is archived and is not accepting new members.', 'buddynext' ),
				array( 'status' => 403 )
			);
		}

		$owner_refusal = $this->owner_block_refusal( $space, $user_id );
		if ( null !== $owner_refusal ) {
			return $owner_refusal;
		}

		/**
		 * Filter whether the user is permitted to request membership in a space.
		 *
		 * Pro can return false to block access for non-members of a gated tier.
		 * When false is returned the method short-circuits with a WP_Error before
		 * any DB work is performed.
		 *
		 * @since 1.0.0
		 *
		 * @param bool   $can     Whether the user may proceed. Default true.
		 * @param array  $space   Space row from bn_spaces (empty array when row missing).
		 * @param int    $user_id User attempting to request membership.
		 * @param string $action  Action being performed — always 'request' from this method.
		 */
		$can = (bool) apply_filters( 'buddynext_can_join_space', true, $space, $user_id, 'request' );
		if ( ! $can ) {
			return $this->denied_join_error( $space_id, $user_id, $space, 'request' );
		}

		if ( $this->is_hard_banned( $space_id, $user_id ) ) {
			return new WP_Error(
				'user_banned',
				\BuddyNext\Core\PermissionService::space_ban_message()
			);
		}

		$status = $this->get_status( $space_id, $user_id );

		if ( 'banned' === $status ) {
			return new WP_Error(
				'user_banned',
				\BuddyNext\Core\PermissionService::space_ban_message()
			);
		}

		if ( 'active' === $status || 'pending' === $status ) {
			return true; // Already a member or request already pending.
		}

		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO {$wpdb->prefix}bn_space_members (space_id, user_id, role, status, notification_pref, joined_at)
				 VALUES (%d, %d, 'member', 'pending', %s, %s)",
				$space_id,
				$user_id,
				$this->default_notification_pref( $space_id ),
				\BuddyNext\Core\Backdate::resolve( $joined_at )
			)
		);

		$this->invalidate_cache( $space_id, $user_id );

		/**
		 * Fires when a user requests to join a private space.
		 *
		 * @param int $space_id Space requested.
		 * @param int $user_id  Requesting user.
		 */
		do_action( 'buddynext_space_join_requested', $space_id, $user_id );

		return true;
	}

	/**
	 * Why a user may not invite to a space, or null when they may: can_invite() with its reason.
	 *
	 * @since 1.3.6
	 *
	 * @param int $space_id   Space ID.
	 * @param int $inviter_id User who would send the invitation.
	 * @return WP_Error|null
	 */
	public function invite_refusal( int $space_id, int $inviter_id ): ?WP_Error {
		if ( $this->can_invite( $space_id, $inviter_id ) ) {
			return null;
		}
		if ( buddynext_service( 'spaces' )->is_archived( $space_id ) ) {
			return new WP_Error( 'space_archived', __( 'This space is archived and is not accepting new members.', 'buddynext' ), array( 'status' => 403 ) );
		}
		$message = array(
			'members' => __( 'Only members of this space can invite others.', 'buddynext' ),
			'owner'   => __( 'Only the space owner can invite members.', 'buddynext' ),
		)[ (string) buddynext_get_space_field( $space_id, 'who_can_invite' ) ] ?? __( 'Only the space owner or a moderator can invite members.', 'buddynext' );

		return new WP_Error( 'forbidden', $message, array( 'status' => 403 ) );
	}

	/**
	 * Whether a user may invite members to a space (owner, moderator, or admin).
	 *
	 * @param int $space_id   Space ID.
	 * @param int $inviter_id User who would send the invitation.
	 * @return bool
	 */
	public function can_invite( int $space_id, int $inviter_id ): bool {
		// An archived space takes no new members, whoever asks.
		if ( buddynext_service( 'spaces' )->is_archived( $space_id ) ) {
			return false;
		}
		if ( user_can( $inviter_id, 'manage_options' ) ) {
			return true;
		}

		$inviter_role = (string) $this->get_role( $space_id, $inviter_id );
		if ( '' === $inviter_role ) {
			return false; // Not a member of the space.
		}

		// Honour the per-space "who can invite" setting (members | mods | owner),
		// using the shared role-rank model (SpaceRoles) — same gate as who_can_post.
		$who = (string) buddynext_get_space_field( $space_id, 'who_can_invite' );
		$can = SpaceRoles::meets( $inviter_role, $who, 2 );

		/**
		 * Filter whether a user may invite others to a space, after the per-space
		 * who_can_invite gate.
		 *
		 * @param bool   $can          Whether inviting is allowed.
		 * @param int    $space_id     Space ID.
		 * @param int    $inviter_id   User attempting to invite.
		 * @param string $inviter_role The inviter's role in the space.
		 */
		return (bool) apply_filters( 'buddynext_space_can_invite', $can, $space_id, $inviter_id, $inviter_role );
	}

	/**
	 * Refuse a join or a join request when the space owner and the member have
	 * blocked each other, either way. Only the block counts here: a suspension
	 * or shadow ban is enforced on what the member writes, not on joining.
	 *
	 * @param array<string,mixed> $space   Space row.
	 * @param int                 $user_id Member joining.
	 * @return WP_Error|null 403 when refused, null otherwise.
	 */
	private function owner_block_refusal( array $space, int $user_id ): ?WP_Error {
		$owner_id = (int) ( $space['owner_id'] ?? 0 );
		if ( $owner_id <= 0 || $owner_id === $user_id || ! in_array( $owner_id, buddynext_service( 'blocks' )->block_related_ids( $user_id ), true ) ) {
			return null; // Asked per card by can_join(): one cached list per member, not a query per owner.
		}
		return new WP_Error(
			'space_join_blocked',
			__( 'You cannot join this space.', 'buddynext' ),
			array( 'status' => 403 )
		);
	}

	/**
	 * Invite an existing member to a space (status='invited').
	 *
	 * @param int $space_id        Space to invite into.
	 * @param int $inviter_id      Acting user (must be owner/mod or admin).
	 * @param int $invited_user_id User being invited.
	 * @return true|WP_Error True only when a row was written and the invitation fired.
	 */
	public function invite( int $space_id, int $inviter_id, int $invited_user_id ): bool|WP_Error {
		$space = $this->load_space_row( $space_id );
		if ( empty( $space ) ) {
			return new WP_Error(
				'space_not_found',
				__( 'This space no longer exists.', 'buddynext' ),
				array( 'status' => 404 )
			);
		}

		$refusal = $this->invite_refusal( $space_id, $inviter_id );
		if ( null !== $refusal ) {
			return $refusal;
		}

		// An account that does not exist, or one hidden from the inviter, cannot
		// be invited. The controller gives non-staff the same answer as any other
		// invite not sent, so the reason is never visible to them.
		if ( false === get_userdata( $invited_user_id ) || buddynext_service( 'privacy' )->is_hidden_from( $invited_user_id, $inviter_id ) ) {
			return new WP_Error(
				'member_not_found',
				__( 'Member not found.', 'buddynext' ),
				array( 'status' => 404 )
			);
		}

		$current_status = $this->get_status( $space_id, $invited_user_id );

		// A ban wins over an invitation, or the invite would be one join() refuses.
		if ( 'banned' === $current_status || $this->is_hard_banned( $space_id, $invited_user_id ) ) {
			return new WP_Error(
				'space_banned',
				__( 'This member is banned from this space. Lift the ban first.', 'buddynext' ),
				array( 'status' => 409 )
			);
		}

		if ( 'active' === $current_status ) {
			return new WP_Error(
				'already_member',
				__( 'Already a member of this space, so no invitation was sent.', 'buddynext' ),
				array( 'status' => 409 )
			);
		}

		if ( 'invited' === $current_status ) {
			return new WP_Error(
				'already_invited',
				__( 'Already invited to this space, so no new invitation was sent.', 'buddynext' ),
				array( 'status' => 409 )
			);
		}

		global $wpdb;

		if ( null !== $current_status ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->update(
				$wpdb->prefix . 'bn_space_members',
				array( 'status' => 'invited' ),
				array(
					'space_id' => $space_id,
					'user_id'  => $invited_user_id,
				),
				array( '%s' ),
				array( '%d', '%d' )
			);
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->query(
				$wpdb->prepare(
					"INSERT IGNORE INTO {$wpdb->prefix}bn_space_members (space_id, user_id, role, status, notification_pref, joined_at)
					 VALUES (%d, %d, 'member', 'invited', %s, %s)",
					$space_id,
					$invited_user_id,
					$this->default_notification_pref( $space_id ),
					current_time( 'mysql', true )
				)
			);
		}

		$this->invalidate_cache( $space_id, $invited_user_id );

		/**
		 * Fires when a user is invited to a space.
		 *
		 * @param int $invited_user_id Invited user.
		 * @param int $space_id        Space ID.
		 * @param int $inviter_id      User who sent the invitation.
		 */
		do_action( 'buddynext_space_member_invited', $invited_user_id, $space_id, $inviter_id );

		return true;
	}

	/**
	 * Approve a pending join request.
	 *
	 * Only the owner, a moderator, or a user with manage_options can approve.
	 *
	 * @param int $space_id Space ID.
	 * @param int $actor_id User approving the request.
	 * @param int $user_id  User whose request is being approved.
	 * @return true|WP_Error
	 */
	public function approve_request( int $space_id, int $actor_id, int $user_id ): bool|WP_Error {
		$refused = $this->approval_refusal( $space_id, $actor_id, $user_id );
		if ( null !== $refused ) {
			return $refused;
		}

		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update(
			$wpdb->prefix . 'bn_space_members',
			array( 'status' => 'active' ),
			array(
				'space_id' => $space_id,
				'user_id'  => $user_id,
			),
			array( '%s' ),
			array( '%d', '%d' )
		);

		$this->adjust_member_count( $space_id, 1 );
		$this->invalidate_cache( $space_id, $user_id );

		/**
		 * Fires after a join request is approved.
		 *
		 * @param int $space_id    Space ID.
		 * @param int $user_id     Newly approved member.
		 * @param int $by_user_id  Moderator / owner who approved the request.
		 */
		do_action( 'buddynext_space_join_approved', $space_id, $user_id, $actor_id );

		/**
		 * Fires after a user becomes an active space member (via approval).
		 *
		 * @param int    $space_id Space joined.
		 * @param int    $user_id  Joining user.
		 * @param string $role     Member role assigned.
		 */
		do_action( 'buddynext_space_member_joined', $space_id, $user_id, 'member' );

		return true;
	}

	/**
	 * Why approve_request() would refuse this approval, or null when it would pass.
	 *
	 * The one set of approval rules, shared with the linked forum's own queue: an
	 * approval made there admits the member here, so it must pass the same checks.
	 *
	 * @param int  $space_id      Space ID.
	 * @param int  $actor_id      User approving the request.
	 * @param int  $user_id       User whose request is being approved.
	 * @param bool $needs_pending False when the request is still to be recorded here
	 *                            (no row yet, or an invitation): only a member or a
	 *                            banned row is refused then.
	 * @return WP_Error|null
	 */
	public function approval_refusal( int $space_id, int $actor_id, int $user_id, bool $needs_pending = true ): ?WP_Error {
		$space = $this->load_space_row( $space_id );
		if ( empty( $space ) ) {
			return new WP_Error(
				'space_not_found',
				__( 'This space no longer exists.', 'buddynext' ),
				array( 'status' => 404 )
			);
		}

		if ( ! SpaceRoles::can_moderate( $this->get_role( $space_id, $actor_id ), $actor_id ) ) {
			return new WP_Error(
				'forbidden',
				__( 'Only the space owner or a moderator can approve join requests.', 'buddynext' )
			);
		}

		// Approval is a join, and an archived space takes no new members. The request stays pending.
		if ( buddynext_service( 'spaces' )->is_archived( $space_id ) ) {
			return new WP_Error(
				'space_archived',
				__( 'This space is archived and is not accepting new members.', 'buddynext' ),
				array( 'status' => 403 )
			);
		}

		$status = $this->get_status( $space_id, $user_id );
		if ( $needs_pending ? 'pending' !== $status : in_array( $status, array( 'active', 'banned' ), true ) ) {
			return new WP_Error(
				'no_pending_request',
				__( 'No pending join request found for this member.', 'buddynext' )
			);
		}

		// Approval is a join: the same buddynext_can_join_space gate join() and
		// request_join() run (seat caps, paid plans, invite-only rules), or an admin
		// approval bypassed every limit. A refused request stays pending.
		/** This filter is documented in includes/Spaces/SpaceMemberService.php (join()). */
		if ( ! (bool) apply_filters( 'buddynext_can_join_space', true, $space, $user_id, 'approve' ) ) {
			return $this->denied_join_error( $space_id, $user_id, $space, 'approve' );
		}

		return null;
	}

	/**
	 * Decline a pending join request.
	 *
	 * Only the owner, a moderator, or a user with manage_options can decline.
	 * The pending membership row is deleted so the user may re-apply later.
	 *
	 * @param int $space_id Space ID.
	 * @param int $actor_id User declining the request.
	 * @param int $user_id  User whose request is being declined.
	 * @return true|WP_Error
	 */
	public function decline_request( int $space_id, int $actor_id, int $user_id ): bool|WP_Error {
		$actor_role = $this->get_role( $space_id, $actor_id );

		if ( ! SpaceRoles::can_moderate( $actor_role, $actor_id ) ) {
			return new WP_Error(
				'forbidden',
				__( 'Only the space owner or a moderator can decline join requests.', 'buddynext' )
			);
		}

		$current_status = $this->get_status( $space_id, $user_id );

		if ( 'pending' !== $current_status ) {
			return new WP_Error(
				'no_pending_request',
				__( 'No pending join request found for this member.', 'buddynext' )
			);
		}

		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->delete(
			$wpdb->prefix . 'bn_space_members',
			array(
				'space_id' => $space_id,
				'user_id'  => $user_id,
			),
			array( '%d', '%d' )
		);

		$this->invalidate_cache( $space_id, $user_id );

		/**
		 * Fires after a join request is declined.
		 *
		 * @param int $space_id  Space ID.
		 * @param int $user_id   User whose request was declined.
		 * @param int $actor_id  User who declined.
		 */
		do_action( 'buddynext_space_join_declined', $space_id, $user_id, $actor_id );

		return true;
	}

	/**
	 * Leave a space.
	 *
	 * The owner of a space cannot leave.
	 *
	 * @param int $space_id Space to leave.
	 * @param int $user_id  User leaving.
	 * @return true|WP_Error
	 */
	public function leave( int $space_id, int $user_id ): bool|WP_Error {
		global $wpdb;

		// What this removes decides which event fires and whether the count moves, so
		// it reads the row itself, not the cache, and deletes only the status it read.
		// A moderator can approve in between: then nothing matches, so read once more.
		for ( $attempt = 0; $attempt < 2; $attempt++ ) {
			$this->forget_cached_membership( $space_id, $user_id );

			if ( 'owner' === $this->get_role( $space_id, $user_id ) ) {
				return new WP_Error(
					'owner_cannot_leave',
					__( 'The space owner cannot leave. Delete the space or transfer ownership first.', 'buddynext' )
				);
			}

			$status = (string) $this->get_status( $space_id, $user_id );

			// Nothing to leave, or a ban from before 1.2.7, which lives on this row
			// and would be lifted by deleting it.
			if ( '' === $status || 'banned' === $status ) {
				return true;
			}

			// The hero and the directory card cancel a request through this route.
			// Someone who was never in the space has not left it.
			if ( 'pending' === $status ) {
				$cancelled = $this->cancel_request( $space_id, $user_id );
				if ( is_wp_error( $cancelled ) ) {
					continue;
				}
				return true;
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$deleted = (int) $wpdb->delete(
				$wpdb->prefix . 'bn_space_members',
				array(
					'space_id' => $space_id,
					'user_id'  => $user_id,
					'status'   => $status,
				),
				array( '%d', '%d', '%s' )
			);

			if ( $deleted <= 0 ) {
				continue;
			}

			$this->invalidate_cache( $space_id, $user_id );

			// A declined invitation also deletes its row here, without ever being a member.
			if ( 'active' === $status ) {
				$this->adjust_member_count( $space_id, -1 );

				/**
				 * Fires after an active member leaves a space. Not for a cancelled
				 * join request (buddynext_space_join_request_cancelled) or a declined
				 * invitation.
				 *
				 * @param int $space_id Space left.
				 * @param int $user_id  User who left.
				 */
				do_action( 'buddynext_space_member_left', $space_id, $user_id );
			}

			return true;
		}

		$this->forget_cached_membership( $space_id, $user_id );

		return new WP_Error(
			'membership_changed',
			__( 'Your membership just changed. Reload the page and try again.', 'buddynext' ),
			array( 'status' => 409 )
		);
	}

	// ── Queries ─────────────────────────────────────────────────────────────

	/**
	 * Whether a user owns or moderates at least one space (an active membership).
	 *
	 * @param int $user_id User to check.
	 * @return bool
	 */
	public function moderates_any_space( int $user_id ): bool {
		global $wpdb;
		if ( $user_id <= 0 ) {
			return false;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one indexed (user_id, role) probe on the prefs screen.
		return (bool) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT 1 FROM {$wpdb->prefix}bn_space_members WHERE user_id = %d AND role IN ( 'owner', 'moderator' ) AND status = 'active' LIMIT 1",
				$user_id
			)
		);
	}

	/**
	 * Check whether a user is an active member of a space.
	 *
	 * @param int $space_id Space to check.
	 * @param int $user_id  User to check.
	 * @return bool
	 */
	public function is_member( int $space_id, int $user_id ): bool {
		return null !== $this->get_role( $space_id, $user_id );
	}

	/**
	 * Allowed notification preferences for a space membership.
	 */
	private const NOTIFICATION_PREFS = array( 'all', 'mentions_only', 'none' );

	/**
	 * Set the per-space notification preference for an active member.
	 *
	 * Writes to bn_space_members.notification_pref. Returns a WP_Error when
	 * the user is not an active member of the space or the requested pref is
	 * not in the allow-list.
	 *
	 * @param int    $space_id Space ID.
	 * @param int    $user_id  User changing their own preference.
	 * @param string $pref     One of 'all', 'mentions_only', 'none'.
	 * @return true|WP_Error
	 */
	public function set_notification_pref( int $space_id, int $user_id, string $pref ): bool|WP_Error {
		if ( ! in_array( $pref, self::NOTIFICATION_PREFS, true ) ) {
			return new WP_Error(
				'invalid_pref',
				__( 'Invalid notification preference.', 'buddynext' )
			);
		}

		if ( ! $this->is_member( $space_id, $user_id ) ) {
			return new WP_Error(
				'not_a_member',
				__( 'You must be a member of the space to change notification preferences.', 'buddynext' )
			);
		}

		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update(
			$wpdb->prefix . 'bn_space_members',
			array( 'notification_pref' => $pref ),
			array(
				'space_id' => $space_id,
				'user_id'  => $user_id,
				'status'   => 'active',
			),
			array( '%s' ),
			array( '%d', '%d', '%s' )
		);

		$this->invalidate_cache( $space_id, $user_id );

		/**
		 * Fires after a member updates their per-space notification preference.
		 *
		 * @param int    $space_id Space ID.
		 * @param int    $user_id  User who changed the preference.
		 * @param string $pref     New preference ('all', 'mentions_only', 'none').
		 */
		do_action( 'buddynext_space_notification_pref_updated', $space_id, $user_id, $pref );

		return true;
	}

	/**
	 * Get the per-space notification preference for a user.
	 *
	 * @param int $space_id Space ID.
	 * @param int $user_id  User ID.
	 * @return string Notification preference; defaults to 'all'.
	 */
	public function get_notification_pref( int $space_id, int $user_id ): string {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$pref = (string) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT notification_pref FROM {$wpdb->prefix}bn_space_members
				 WHERE space_id = %d AND user_id = %d AND status = 'active'",
				$space_id,
				$user_id
			)
		);

		return in_array( $pref, self::NOTIFICATION_PREFS, true ) ? $pref : 'all';
	}

	/**
	 * Alias for request_join() to satisfy the documented public method name.
	 *
	 * @param int $space_id Space ID.
	 * @param int $user_id  User requesting access.
	 * @return true|WP_Error
	 */
	public function cancel_request( int $space_id, int $user_id ): bool|WP_Error {
		$status = $this->get_status( $space_id, $user_id );
		if ( 'pending' !== $status ) {
			return new WP_Error(
				'no_pending_request',
				__( 'There is no pending request to cancel.', 'buddynext' )
			);
		}

		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$deleted = (int) $wpdb->delete(
			$wpdb->prefix . 'bn_space_members',
			array(
				'space_id' => $space_id,
				'user_id'  => $user_id,
				'status'   => 'pending',
			),
			array( '%d', '%d', '%s' )
		);

		$this->invalidate_cache( $space_id, $user_id );

		// The cached status was stale: a moderator already decided this request.
		if ( $deleted <= 0 ) {
			return new WP_Error(
				'no_pending_request',
				__( 'There is no pending request to cancel.', 'buddynext' )
			);
		}

		/**
		 * Fires after a member cancels their pending join request.
		 *
		 * @param int $space_id Space ID.
		 * @param int $user_id  User whose request was cancelled.
		 */
		do_action( 'buddynext_space_join_request_cancelled', $space_id, $user_id );

		return true;
	}

	/**
	 * Return the user's role in a space, or null if not an active member.
	 *
	 * @param int $space_id Space ID.
	 * @param int $user_id  User ID.
	 * @return string|null Role string ('owner', 'moderator', 'member') or null.
	 */
	/**
	 * Prime the per-pair role cache for one viewer across a page of spaces.
	 *
	 * The directory batch-fetches the viewer's memberships in one query and then
	 * calls can_invite() / get_role() per row - which each read the
	 * "role_{space}_{user}" cache this service owns. Without priming, the batch
	 * fed a local array only and every row still missed cache (~3 uncached
	 * permission resolutions per row at directory scale). The caller hands over
	 * what its batch already knows; misses are cached as '' on purpose - "not an
	 * active member" is an answer, and the empty string is how get_role()
	 * distinguishes it from a cache miss.
	 *
	 * @param int                $user_id       Viewer whose roles are known.
	 * @param array<int, string> $role_by_space space_id => active role, or '' when
	 *                                          the viewer is not an ACTIVE member
	 *                                          (get_role()'s own semantics).
	 * @return void
	 */
	public function prime_viewer_roles( int $user_id, array $role_by_space ): void {
		if ( $user_id <= 0 ) {
			return;
		}

		foreach ( $role_by_space as $space_id => $role ) {
			wp_cache_set( 'role_' . (int) $space_id . '_' . $user_id, (string) $role, self::CACHE_GROUP, self::CACHE_TTL );
		}
	}

	/**
	 * Load many spaces and one member's standing in each, so asking per space afterwards runs no query.
	 *
	 * @since 1.3.6
	 *
	 * @param int                    $user_id   Member.
	 * @param array<int, int|string> $space_ids Space ids.
	 * @return void
	 */
	public function prime_spaces_for( int $user_id, array $space_ids ): void {
		$space_ids = array_map( 'intval', $space_ids );
		$roles     = array_fill_keys( $space_ids, '' );
		foreach ( $this->membership_map( $user_id, $space_ids ) as $space_id => $membership ) {
			$roles[ $space_id ] = 'active' === $membership['status'] ? $membership['role'] : '';
		}
		buddynext_service( 'spaces' )->prime( $space_ids );
		$this->prime_viewer_roles( $user_id, $roles );
	}

	/**
	 * A member's role in a space, or null when they are not a member.
	 *
	 * Cached per (space, user) in CACHE_GROUP; the cache is dropped whenever the
	 * membership row changes.
	 *
	 * @param int $space_id Space id.
	 * @param int $user_id  User id.
	 * @return string|null Role slug (owner|moderator|member), or null.
	 */
	public function get_role( int $space_id, int $user_id ): ?string {
		$cache_key = "role_{$space_id}_{$user_id}";
		$cached    = wp_cache_get( $cache_key, self::CACHE_GROUP );

		if ( false !== $cached ) {
			return ( '' === $cached ) ? null : (string) $cached;
		}

		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$role = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT role FROM {$wpdb->prefix}bn_space_members
				 WHERE space_id = %d AND user_id = %d AND status = 'active'",
				$space_id,
				$user_id
			)
		);

		// Cache empty string for "not an active member" to distinguish from cache miss.
		wp_cache_set( $cache_key, $role ?? '', self::CACHE_GROUP, self::CACHE_TTL );

		return $role;
	}

	/**
	 * Return the viewer's standing in a space, or null when they have none.
	 *
	 * Read through membership_map(), the one reader, so this answer and the
	 * membership_status every REST response carries can never differ.
	 *
	 * @param int $space_id Space ID.
	 * @param int $user_id  User ID.
	 * @return string|null 'active', 'pending', 'invited', 'banned', or null. A
	 *                     bn_space_bans row reads 'banned' whether or not a
	 *                     membership row exists: the ban wins.
	 */
	public function get_status( int $space_id, int $user_id ): ?string {
		$cached = wp_cache_get( "status_{$space_id}_{$user_id}", self::CACHE_GROUP );

		if ( false !== $cached ) {
			return ( 'none' === $cached ) ? null : (string) $cached;
		}

		return $this->membership_map( $user_id, array( $space_id ) )[ $space_id ]['status'] ?? null;
	}

	/**
	 * Remove a member from a space (non-ban forceful removal).
	 *
	 * Only the space owner, a moderator, or a site admin may remove members.
	 * The owner of a space cannot be removed. On success the member_count is
	 * decremented and the `buddynext_space_member_removed` action fires.
	 *
	 * @param int $space_id       Space ID.
	 * @param int $user_id        User to remove.
	 * @param int $acting_user_id User performing the removal.
	 * @return bool True on success, false if no row deleted or permission denied.
	 */
	public function remove( int $space_id, int $user_id, int $acting_user_id ): bool {
		$acting_role = $this->get_role( $space_id, $acting_user_id );

		if ( ! SpaceRoles::can_moderate( $acting_role, $acting_user_id ) ) {
			return false;
		}

		if ( 'owner' === $this->get_role( $space_id, $user_id ) ) {
			return false;
		}

		// Removing yourself is leaving; a moderator doing it here would drop their own role with no confirm.
		if ( $user_id === $acting_user_id ) {
			return false;
		}

		$was_active = ( 'active' === $this->get_status( $space_id, $user_id ) );

		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->delete(
			$wpdb->prefix . 'bn_space_members',
			array(
				'space_id' => $space_id,
				'user_id'  => $user_id,
			),
			array( '%d', '%d' )
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		if ( 0 === $wpdb->rows_affected ) {
			return false;
		}

		if ( $was_active ) {
			$this->adjust_member_count( $space_id, -1 );
			( new \BuddyNext\Moderation\ModerationLogService() )->log(
				$acting_user_id,
				'space_remove',
				array(
					'target_user_id' => $user_id,
					'space_id'       => $space_id,
				)
			);
		}

		$this->invalidate_cache( $space_id, $user_id );

		/**
		 * Fires after a member is forcefully removed from a space.
		 *
		 * Canonical removal hook (also fired by ban_from_space()); consumed by the sidebar
		 * widget cache buster. Replaces the orphan buddynext_member_removed_from_space.
		 *
		 * @param int $space_id       Space ID.
		 * @param int $user_id        Removed user.
		 * @param int $acting_user_id User who performed the removal.
		 */
		do_action( 'buddynext_space_member_removed', $space_id, $user_id, $acting_user_id );

		return true;
	}

	/**
	 * Whether a user may promote or demote this space's members.
	 *
	 * The space owner and site administrators. The one predicate the service, the
	 * REST route, the Members panel and the app payload all read, so a control is
	 * never offered that the server will refuse.
	 *
	 * @param int $space_id Space ID.
	 * @param int $actor_id User asking.
	 * @return bool
	 */
	public function can_change_roles( int $space_id, int $actor_id ): bool {
		return $space_id > 0 && $actor_id > 0 && buddynext_can( $actor_id, 'buddynext-own-space', array( 'space_id' => $space_id ) );
	}

	/**
	 * Change a member's role within a space.
	 *
	 * Only the owner or a site administrator can promote/demote members.
	 *
	 * @param int    $space_id  Space ID.
	 * @param int    $target_id User whose role is being changed.
	 * @param string $new_role  New role: 'owner', 'moderator', or 'member'.
	 * @param int    $actor_id  User performing the change.
	 * @return true|WP_Error
	 */
	public function change_role( int $space_id, int $target_id, string $new_role, int $actor_id ): bool|WP_Error {
		if ( ! in_array( $new_role, self::ALLOWED_ROLES, true ) ) {
			return new WP_Error( 'invalid_role', __( 'Invalid role.', 'buddynext' ) );
		}

		if ( ! $this->can_change_roles( $space_id, $actor_id ) ) {
			return new WP_Error( 'forbidden', __( 'Only the space owner can change member roles.', 'buddynext' ), array( 'status' => 403 ) );
		}

		// A role belongs to an active member; changing a stranger's would report success for nothing.
		if ( null === $this->get_role( $space_id, $target_id ) ) {
			return new WP_Error( 'not_a_member', __( 'That person is not a member of this space.', 'buddynext' ), array( 'status' => 404 ) );
		}

		// Ownership does not move through this method, in either direction.
		//
		// This is a lockout guard, not tidiness. `bn_spaces.owner_id` and the
		// `role = 'owner'` row in bn_space_members are two records of the same fact,
		// and only assign_owner() moves them together (see SpaceAssignOwnerTest,
		// "both tables must move together - this is the divergence bug"). This method
		// writes bn_space_members alone.
		//
		// Reproduced before adding this: an owner demoting THEMSELVES to member
		// succeeded, leaving 0 rows with role='owner' while bn_spaces.owner_id still
		// named them. Every space gate resolves through get_role(), which reads
		// bn_space_members - so the ex-owner immediately lost both
		// buddynext-manage-space and buddynext-own-space, and the space could no
		// longer be managed, deleted or transferred by anyone short of a site admin.
		// One click, from the members screen, permanently.
		//
		// Promoting TO owner is refused for the mirror reason: it would mint a second
		// owner row that bn_spaces.owner_id does not know about. Callers that mean to
		// transfer ownership call assign_owner(), which demotes the outgoing owner and
		// updates both tables in one transaction.
		if ( 'owner' === $new_role ) {
			return new WP_Error(
				'cannot_promote_to_owner',
				__( 'Ownership is transferred, not assigned as a role. Use the transfer-ownership action.', 'buddynext' )
			);
		}

		if ( 'owner' === $this->get_role( $space_id, $target_id ) ) {
			return new WP_Error(
				'cannot_change_owner_role',
				__( 'The space owner\'s role cannot be changed here. Transfer ownership first.', 'buddynext' )
			);
		}

		// Re-assigning the current role is a no-op — skip the write and the
		// buddynext_space_role_changed hook (it promises an actual change, so
		// consumers may notify or award on it).
		if ( $this->get_role( $space_id, $target_id ) === $new_role ) {
			return true;
		}

		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update(
			$wpdb->prefix . 'bn_space_members',
			array( 'role' => $new_role ),
			array(
				'space_id' => $space_id,
				'user_id'  => $target_id,
				'status'   => 'active',
			),
			array( '%s' ),
			array( '%d', '%d', '%s' )
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		$this->invalidate_cache( $space_id, $target_id );

		/**
		 * Fires after a space member's role changes.
		 *
		 * The only SpaceMemberService mutation that previously fired no hook, so
		 * webhooks / notifications could not react to a promotion or demotion.
		 *
		 * @param int    $space_id  Space ID.
		 * @param int    $target_id Member whose role changed.
		 * @param string $new_role  The new role slug.
		 * @param int    $actor_id  User who performed the change.
		 */
		do_action( 'buddynext_space_role_changed', $space_id, $target_id, $new_role, $actor_id );

		return true;
	}

	/**
	 * Return the denormalized member count for a space.
	 *
	 * @param int $space_id Space ID.
	 * @return int
	 */
	public function member_count( int $space_id ): int {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT member_count FROM {$wpdb->prefix}bn_spaces WHERE id = %d",
				$space_id
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	}

	/**
	 * How many DISTINCT people are in these spaces, counted once each.
	 *
	 * The batched answer an owner dashboard needs, and the reason it has to exist:
	 * summing `bn_spaces.member_count` across spaces double-counts anyone who
	 * belongs to two of them, and the error grows with exactly the communities that
	 * are working - active members join more spaces. "412 members" when the real
	 * number is 300 is not a rounding problem, it is a different claim.
	 *
	 * The alternative available before this was a loop of `member_count()` calls,
	 * which is an N+1 AND still double-counts. There was no correct option.
	 *
	 * Counts `status = 'active'` only: invited, pending and banned rows are not
	 * members. That matches `member_count()`'s denormalised column, so the batched
	 * and singular answers agree for a single space.
	 *
	 * @since 1.1.6
	 *
	 * @param array<int,int> $space_ids Spaces to count across.
	 * @return int Distinct active members, 0 when the list is empty.
	 */
	public function count_distinct_members( array $space_ids ): int {
		$space_ids = array_values( array_unique( array_filter( array_map( 'absint', $space_ids ) ) ) );

		if ( empty( $space_ids ) ) {
			return 0;
		}

		global $wpdb;

		$placeholders = implode( ',', array_fill( 0, count( $space_ids ), '%d' ) );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(DISTINCT user_id) FROM {$wpdb->prefix}bn_space_members
				 WHERE space_id IN ($placeholders) AND status = 'active'",
				$space_ids
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
	}

	/**
	 * List DISTINCT active members across a set of spaces, paginated — the
	 * cross-space companion to count_distinct_members().
	 *
	 * An addon hub (e.g. Wellbee Circles) needs a platform-wide, paginated member
	 * list scoped to ITS category's spaces without querying bn_space_members
	 * directly (card 10264292... 10276234622). count_distinct_members() gives the
	 * count; every list method was single-space. One user in several of the spaces
	 * is ONE row: GROUP BY user_id, earliest joined_at, highest role (owner >
	 * moderator > member, which is also the alphabetical MAX), and the set of space
	 * ids they belong to. Names join wp_users in the same query — no per-row lookup
	 * (big-site: real COUNT for total, bounded LIMIT/OFFSET, indexed (space_id,
	 * status), one user query).
	 *
	 * @param array<string,mixed> $args Keys: space_ids (int[], the spaces to list
	 *                                  across, takes precedence); category_id (int,
	 *                                  resolve space_ids from this non-archived space
	 *                                  category when space_ids is empty); page (int,
	 *                                  1-based, default 1); per_page (int, 1-100,
	 *                                  default 20); role (string, restrict to one
	 *                                  membership role); search (string, LIKE match on
	 *                                  display_name / user_nicename).
	 * @return array{items: array<int, array{user_id:int, space_ids:int[], role:string, joined_at:string, display_name:string, user_nicename:string}>, total: int}
	 */
	public function list_members_across_spaces( array $args ): array {
		global $wpdb;

		$space_ids = isset( $args['space_ids'] ) ? (array) $args['space_ids'] : array();
		$space_ids = array_values( array_unique( array_filter( array_map( 'absint', $space_ids ) ) ) );

		// Resolve a category to its (non-archived) space ids when space_ids was not
		// given directly, so the addon can pass its circle category and nothing else.
		$category_id = isset( $args['category_id'] ) ? absint( $args['category_id'] ) : 0;
		if ( empty( $space_ids ) && $category_id > 0 ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$space_ids = array_map(
				'intval',
				(array) $wpdb->get_col(
					$wpdb->prepare( "SELECT id FROM {$wpdb->prefix}bn_spaces WHERE category_id = %d AND " . SpaceService::not_archived_sql(), $category_id ) // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- predicate without values.
				)
			);
		}

		if ( empty( $space_ids ) ) {
			return array(
				'items' => array(),
				'total' => 0,
			);
		}

		$per_page = max( 1, min( 100, isset( $args['per_page'] ) ? (int) $args['per_page'] : 20 ) );
		$page     = max( 1, isset( $args['page'] ) ? (int) $args['page'] : 1 );
		$offset   = ( $page - 1 ) * $per_page;
		$role     = isset( $args['role'] ) ? sanitize_key( (string) $args['role'] ) : '';
		$search   = isset( $args['search'] ) ? trim( (string) $args['search'] ) : '';

		// One WHERE, shared by the COUNT and the page, so total always matches the
		// list under the same role/search filter.
		$placeholders = implode( ',', array_fill( 0, count( $space_ids ), '%d' ) );
		$where        = "sm.space_id IN ($placeholders) AND sm.status = 'active'";
		$params       = $space_ids;

		if ( '' !== $role ) {
			$where   .= ' AND sm.role = %s';
			$params[] = $role;
		}
		if ( '' !== $search ) {
			// Never user_login: a sign-in credential, often an email address.
			// WordPress stores a name's & as &amp;.
			$like     = '%' . $wpdb->esc_like( wp_kses_normalize_entities( $search ) ) . '%';
			$where   .= ' AND ( u.display_name LIKE %s OR u.user_nicename LIKE %s )';
			$params[] = $like;
			$params[] = $like;
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		$total = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(DISTINCT sm.user_id)
				 FROM {$wpdb->prefix}bn_space_members sm
				 JOIN {$wpdb->users} u ON u.ID = sm.user_id
				 WHERE {$where}",
				$params
			)
		);

		$rows = $total > 0 ? (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT sm.user_id,
				        MIN(sm.joined_at) AS joined_at,
				        MAX(sm.role) AS role,
				        GROUP_CONCAT(DISTINCT sm.space_id) AS space_ids,
				        u.display_name, u.user_nicename
				 FROM {$wpdb->prefix}bn_space_members sm
				 JOIN {$wpdb->users} u ON u.ID = sm.user_id
				 WHERE {$where}
				 GROUP BY sm.user_id, u.display_name, u.user_nicename
				 ORDER BY joined_at ASC, sm.user_id ASC
				 LIMIT %d OFFSET %d",
				array_merge( $params, array( $per_page, $offset ) )
			),
			ARRAY_A
		) : array();
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

		$items = array();
		foreach ( $rows as $r ) {
			$items[] = array(
				'user_id'       => (int) $r['user_id'],
				'space_ids'     => array_values( array_filter( array_map( 'intval', explode( ',', (string) ( $r['space_ids'] ?? '' ) ) ) ) ),
				'role'          => (string) ( $r['role'] ?? '' ),
				'joined_at'     => (string) ( $r['joined_at'] ?? '' ),
				'display_name'  => (string) ( $r['display_name'] ?? '' ),
				'user_nicename' => (string) ( $r['user_nicename'] ?? '' ),
			);
		}

		return array(
			'items' => $items,
			'total' => $total,
		);
	}

	/**
	 * Pending join requests waiting across these spaces, in one query.
	 *
	 * The batched sibling of `count_pending_requests( int $space_id )` further down,
	 * named `_for_spaces` to match `ModerationService::count_open_reports_for_spaces()`.
	 * Singular takes an int, plural takes an array - one rule across both services.
	 *
	 * Rows rather than distinct people, deliberately, and the opposite call from
	 * `count_distinct_members()` above: this is a queue length. One person asking to
	 * join three spaces is three decisions an owner has to make, and collapsing them
	 * to one would under-report the work waiting.
	 *
	 * @since 1.1.6
	 *
	 * @param array<int,int> $space_ids Spaces to count across.
	 * @return int Pending requests, 0 when the list is empty.
	 */
	public function count_pending_requests_for_spaces( array $space_ids ): int {
		$space_ids = array_values( array_unique( array_filter( array_map( 'absint', $space_ids ) ) ) );

		if ( empty( $space_ids ) ) {
			return 0;
		}

		global $wpdb;

		$placeholders = implode( ',', array_fill( 0, count( $space_ids ), '%d' ) );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->prefix}bn_space_members
				 WHERE space_id IN ($placeholders) AND status = 'pending'",
				$space_ids
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
	}

	/**
	 * The roster's visibility fragment: members hidden from the viewer (a block
	 * either way, a hide-posts suspension or a shadow ban; nothing for staff) and
	 * members held back from the community. Viewer 0 gets the guest form.
	 * Shared by every roster read so a count always matches its rows.
	 *
	 * The space's owner and moderators see every member, blocks and suspensions included: they are
	 * the ones who remove or ban.
	 *
	 * @param int $viewer_id Viewing user ID (0 = none).
	 * @param int $space_id  Space.
	 * @return string SQL fragment with a leading space.
	 */
	private function roster_where( int $viewer_id, int $space_id ): string {
		$privacy = buddynext_service( 'privacy' );

		return ' ' . ( $privacy->runs_space( $viewer_id, $space_id ) ? '' : $privacy->hidden_members_where( 'sm.user_id', $viewer_id ) )
			. ' AND ' . \BuddyNext\Auth\ApprovalGuard::held_where( 'sm.user_id' );
	}

	/**
	 * Return active members of a space with their roles.
	 *
	 * Pagination is opt-in: pass $limit > 0 to bound the result with LIMIT/OFFSET
	 * (a large space would otherwise load its full roster into memory). The
	 * default $limit = 0 preserves the original unbounded behaviour for existing
	 * callers. Use count_members() for the matching total.
	 *
	 * The projection now also carries display_name and user_nicename (joined from
	 * wp_users) so the members template can render and link a member without a
	 * per-row lookup. Existing callers that only read user_id/role/joined_at are
	 * unaffected.
	 *
	 * Optional $args refine the roster (all default to the original behaviour):
	 *   search (string)  — match display_name / user_nicename (LIKE).
	 *   role   (string)  — restrict to one role: 'owner' | 'moderator' | 'member'.
	 *
	 * @param int                  $space_id  Space ID.
	 * @param int                  $viewer_id Viewing user ID (0 = guest form); see roster_where().
	 * @param int                  $limit     Max rows to return; 0 = no limit.
	 * @param int                  $offset    Row offset (applied only when $limit > 0).
	 * @param array<string, mixed> $args      Optional search / role refinements.
	 * @return array[] Each item: user_id, role, joined_at, display_name, user_nicename.
	 */
	public function get_members( int $space_id, int $viewer_id = 0, int $limit = 0, int $offset = 0, array $args = array() ): array {
		// Always bounded — $limit <= 0 (the historic "all") clamps to the cap, a larger
		// ask clamps down, so a full 50k roster is never loaded in one read.
		$limit = ( $limit <= 0 ) ? self::MAX_MEMBERS_PER_QUERY : min( $limit, self::MAX_MEMBERS_PER_QUERY );

		// Cache the roster page under a per-space version salt (the membership_rows()
		// idiom): invalidate_cache() bumps that salt on every join / leave / role
		// change, retiring all variants at once. Keyed on the full arg set (viewer +
		// role/search filters + limit + offset) so no two shapes collide. Finishes a
		// previously half-wired cache — invalidate_cache() already dropped a members_*
		// key, but nothing ever wrote it, so every space-page roster read hit the DB.
		$cache_key = 'members_v' . $this->roster_salt( $space_id ) . '_'
			. md5( (string) wp_json_encode( array( $space_id, $viewer_id, $limit, max( 0, $offset ), $args ) ) );
		$cached    = wp_cache_get( $cache_key, self::CACHE_GROUP );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		global $wpdb;

		$block_where = $this->roster_where( $viewer_id, $space_id );

		// Optional role filter (validated against the allow-list).
		$role_where = '';
		$role       = isset( $args['role'] ) ? (string) $args['role'] : '';
		if ( in_array( $role, self::ALLOWED_ROLES, true ) ) {
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$role_where = $wpdb->prepare( ' AND sm.role = %s', $role );
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}

		// Optional search by name or handle (never the login, a credential).
		$search_where = '';
		$search       = isset( $args['search'] ) ? trim( (string) $args['search'] ) : '';
		if ( '' !== $search ) {
			$like = '%' . $wpdb->esc_like( wp_kses_normalize_entities( $search ) ) . '%';
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$search_where = $wpdb->prepare(
				' AND ( u.display_name LIKE %s OR u.user_nicename LIKE %s )',
				$like,
				$like
			);
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}

		// $limit was clamped to the cap at the top (before the cache key was built).
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$limit_sql = $wpdb->prepare( ' LIMIT %d OFFSET %d', $limit, max( 0, $offset ) );
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT sm.user_id, sm.role, sm.joined_at, u.display_name, u.user_nicename
				 FROM {$wpdb->prefix}bn_space_members sm
				 INNER JOIN {$wpdb->users} u ON u.ID = sm.user_id
				 WHERE sm.space_id = %d AND sm.status = 'active'
				   {$block_where}{$role_where}{$search_where}
				 ORDER BY sm.joined_at ASC{$limit_sql}",
				$space_id
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		$this->prime_roster_users( (array) $rows );

		$members = array_map(
			fn( $r ) => array(
				'user_id'       => (int) $r['user_id'],
				'role'          => $r['role'],
				'joined_at'     => $r['joined_at'],
				'display_name'  => (string) ( $r['display_name'] ?? '' ),
				'user_nicename' => (string) ( $r['user_nicename'] ?? '' ),
				// Included so a native app can render the member list without a
				// per-user avatar fetch (client-side N+1).
				'avatar_url'    => get_avatar_url( (int) $r['user_id'], array( 'size' => 96 ) ),
			),
			(array) $rows
		);

		// The mapped rows carry display_name + avatar_url, so a hit needs no
		// re-priming — the whole page is self-contained.
		wp_cache_set( $cache_key, $members, self::CACHE_GROUP, $this->roster_ttl() );

		return $members;
	}

	/**
	 * A stable, ID-only page of a space's active member user IDs.
	 *
	 * The cheap read that lets a consumer walk EVERY member of a large space in
	 * batches. get_members() clamps each page to MAX_MEMBERS_PER_QUERY (200) and
	 * hydrates every row (name, nicename, avatar), so it cannot be used to compute
	 * a SUBSET over a space past 200 members — e.g. intersecting the membership
	 * with an external paid-enrolment set to split paid/free (Basecamp 10229921690).
	 * That undercounted silently once a space passed 200; count_members() stayed
	 * correct (COUNT(*)), so only the subset split was wrong.
	 *
	 * Returns only user_ids, ORDERED BY user_id so successive offsets never repeat
	 * or skip a row (joined_at can tie; user_id is unique), and applies the SAME
	 * active / block / role / suspension gates as get_members()/count_members() so
	 * a full walk and count_members() agree. Walk until a page returns fewer than
	 * `$limit` ids.
	 *
	 * @param int                  $space_id  Space ID.
	 * @param int                  $viewer_id Viewing user ID (0 = guest form); see roster_where().
	 * @param int                  $limit     Page size (>0). Clamped to MAX_MEMBER_IDS_PER_QUERY (1000); 0 uses the cap.
	 * @param int                  $offset    Row offset.
	 * @param array<string, mixed> $args      Optional role refinements (same keys as count_members()).
	 * @return int[] Member user IDs for this page, ascending.
	 */
	public function get_member_ids( int $space_id, int $viewer_id = 0, int $limit = 0, int $offset = 0, array $args = array() ): array {
		$limit  = ( $limit <= 0 ) ? self::MAX_MEMBER_IDS_PER_QUERY : min( $limit, self::MAX_MEMBER_IDS_PER_QUERY );
		$offset = max( 0, $offset );

		// Per-space version salt (the membership_rows() idiom) — invalidate_cache()
		// bumps it on every join / leave / role change, retiring all pages at once.
		$cache_key = 'member_ids_v' . $this->roster_salt( $space_id ) . '_'
			. md5( (string) wp_json_encode( array( $space_id, $viewer_id, $limit, $offset, $args ) ) );
		$cached    = wp_cache_get( $cache_key, self::CACHE_GROUP );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		global $wpdb;

		$block_where = $this->roster_where( $viewer_id, $space_id );

		$role_where = '';
		$role       = isset( $args['role'] ) ? (string) $args['role'] : '';
		if ( in_array( $role, self::ALLOWED_ROLES, true ) ) {
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$role_where = $wpdb->prepare( ' AND sm.role = %s', $role );
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT sm.user_id
				 FROM {$wpdb->prefix}bn_space_members sm
				 WHERE sm.space_id = %d AND sm.status = 'active'
				   {$block_where}{$role_where}
				 ORDER BY sm.user_id ASC
				 LIMIT %d OFFSET %d",
				$space_id,
				$limit,
				$offset
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		$ids = array_map( 'intval', (array) $ids );

		wp_cache_set( $cache_key, $ids, self::CACHE_GROUP, $this->roster_ttl() );

		return $ids;
	}

	/**
	 * Build the shared active-member filter WHERE fragment (block + role +
	 * optional search + optional suspension), so the keyset readers below apply
	 * the SAME gates as get_members()/count_members() without re-authoring them.
	 *
	 * Search touches the joined wp_users columns (u.*), so it is only valid where
	 * the caller's query joins wp_users — get_member_ids has no join, so it passes
	 * $with_search = false.
	 *
	 * @param int                  $space_id    Space.
	 * @param int                  $viewer_id   Viewer (0 = guest form); see roster_where().
	 * @param array<string, mixed> $args        role / search refinements.
	 * @param bool                 $with_search Whether to apply the u.* name search.
	 * @return string SQL fragment beginning with a leading space, or ''.
	 */
	private function member_filters_sql( int $space_id, int $viewer_id, array $args, bool $with_search ): string {
		global $wpdb;

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$sql  = $this->roster_where( $viewer_id, $space_id );
		$role = isset( $args['role'] ) ? (string) $args['role'] : '';
		if ( in_array( $role, self::ALLOWED_ROLES, true ) ) {
			$sql .= $wpdb->prepare( ' AND sm.role = %s', $role );
		}
		if ( $with_search ) {
			$search = isset( $args['search'] ) ? trim( (string) $args['search'] ) : '';
			if ( '' !== $search ) {
				$like = '%' . $wpdb->esc_like( wp_kses_normalize_entities( $search ) ) . '%';
				$sql .= $wpdb->prepare(
					' AND ( u.display_name LIKE %s OR u.user_nicename LIKE %s )',
					$like,
					$like
				);
			}
		}
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return $sql;
	}

	/**
	 * Keyset roster page — the scale replacement for get_members()'s OFFSET read.
	 *
	 * Same gates and same hydrated row shape as get_members(), but seeks to the
	 * cursor on (joined_at, user_id) instead of skipping OFFSET rows, so page N of
	 * a 50k roster costs the same as page 1. The original ORDER BY was joined_at
	 * only (non-unique); the keyset adds sm.user_id as the tiebreak so pages never
	 * skip or repeat a member who shares a joined_at. Card 10284805802.
	 *
	 * @param int                  $space_id  Space ID.
	 * @param int                  $viewer_id Viewer (0 = none).
	 * @param string|null          $cursor    Prior page's cursor, or null for page 1.
	 * @param int                  $per_page  Rows per page (clamped to MAX_MEMBERS_PER_QUERY).
	 * @param array<string, mixed> $args      role / search refinements.
	 * @return array{items: array<int,array<string,mixed>>, next_cursor: string|null}
	 */
	public function get_members_keyset( int $space_id, int $viewer_id = 0, ?string $cursor = null, int $per_page = 24, array $args = array() ): array {
		$space_id = absint( $space_id );
		$per_page = ( $per_page <= 0 ) ? 24 : min( $per_page, self::MAX_MEMBERS_PER_QUERY );
		if ( $space_id <= 0 ) {
			return array(
				'items'       => array(),
				'next_cursor' => null,
			);
		}

		$cache_key = 'members_ks_v' . $this->roster_salt( $space_id ) . '_'
			. md5( (string) wp_json_encode( array( $space_id, $viewer_id, $per_page, (string) $cursor, $args ) ) );
		$cached    = wp_cache_get( $cache_key, self::CACHE_GROUP );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		global $wpdb;

		$filters     = $this->member_filters_sql( $space_id, $viewer_id, $args, true );
		$cursor_data = ( null !== $cursor && '' !== $cursor ) ? \BuddyNext\Core\CursorCodec::decode( $cursor ) : null;

		// Owner, then moderators, then members, as a group's member list reads
		// everywhere else. The staff are a handful of rows, so they are read on
		// their own and put at the top of the first page; the members below keep
		// paging on the (joined_at, user_id) index. Sorting the whole roster by
		// role instead would sort every member of a 100k space on each page.
		// When the caller filters by one role there is nothing to arrange.
		$by_role = ! in_array( (string) ( $args['role'] ?? '' ), self::ALLOWED_ROLES, true );
		$staff   = array();
		if ( $by_role ) {
			if ( null === $cursor_data ) {
				// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- $filters is built from prepared fragments.
				$staff = (array) $wpdb->get_results(
					$wpdb->prepare(
						"SELECT sm.user_id, sm.role, sm.joined_at, u.display_name, u.user_nicename
						 FROM {$wpdb->prefix}bn_space_members sm
						 INNER JOIN {$wpdb->users} u ON u.ID = sm.user_id
						 WHERE sm.space_id = %d AND sm.status = 'active' AND sm.role IN ( 'owner', 'moderator' )
						   {$filters}
						 ORDER BY ( sm.role = 'owner' ) DESC, sm.joined_at ASC, sm.user_id ASC
						 LIMIT %d",
						$space_id,
						$per_page
					),
					ARRAY_A
				);
				// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			}
			$filters .= " AND sm.role NOT IN ( 'owner', 'moderator' )";
		}
		$member_slots  = max( 0, $per_page - count( $staff ) );
		$cursor_where  = '';
		$cursor_params = array();
		if ( null !== $cursor_data ) {
			$cursor_where  = ' AND ( sm.joined_at > %s OR ( sm.joined_at = %s AND sm.user_id > %d ) )';
			$cursor_params = array( $cursor_data['created_at'], $cursor_data['created_at'], $cursor_data['id'] );
		}

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT sm.user_id, sm.role, sm.joined_at, u.display_name, u.user_nicename
				 FROM {$wpdb->prefix}bn_space_members sm
				 INNER JOIN {$wpdb->users} u ON u.ID = sm.user_id
				 WHERE sm.space_id = %d AND sm.status = 'active'
				   {$filters}{$cursor_where}
				 ORDER BY sm.joined_at ASC, sm.user_id ASC
				 LIMIT %d",
				...array_merge( array( $space_id ), $cursor_params, array( $member_slots + 1 ) )
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

		$rows        = (array) $rows;
		$has_more    = count( $rows ) > $member_slots;
		$rows        = $has_more ? array_slice( $rows, 0, $member_slots ) : $rows;
		$next_cursor = null;
		if ( $has_more ) {
			// With a first page filled by staff alone there is no member row to
			// continue from; the epoch start means "every member".
			$last        = ! empty( $rows ) ? end( $rows ) : array(
				'joined_at' => '1970-01-01 00:00:00',
				'user_id'   => 0,
			);
			$next_cursor = \BuddyNext\Core\CursorCodec::encode( (string) $last['joined_at'], (int) $last['user_id'] );
		}
		$rows = array_merge( $staff, $rows );

		$this->prime_roster_users( $rows );

		$items = array_map(
			fn( $r ) => array(
				'user_id'       => (int) $r['user_id'],
				'role'          => $r['role'],
				'joined_at'     => $r['joined_at'],
				'display_name'  => (string) ( $r['display_name'] ?? '' ),
				'user_nicename' => (string) ( $r['user_nicename'] ?? '' ),
				'avatar_url'    => get_avatar_url( (int) $r['user_id'], array( 'size' => 96 ) ),
			),
			$rows
		);

		$result = array(
			'items'       => $items,
			'next_cursor' => $next_cursor,
		);
		wp_cache_set( $cache_key, $result, self::CACHE_GROUP, $this->roster_ttl() );

		return $result;
	}

	/**
	 * Keyset ID-only page — the scale replacement for get_member_ids()'s OFFSET
	 * walk. ORDER BY sm.user_id (unique), so the cursor is a single user_id and a
	 * full walk never repeats or skips a row. Card 10284805802.
	 *
	 * @param int                  $space_id  Space ID.
	 * @param int                  $viewer_id Viewer (0 = none).
	 * @param string|null          $cursor    Prior page's cursor, or null for page 1.
	 * @param int                  $per_page  Page size (clamped to MAX_MEMBER_IDS_PER_QUERY).
	 * @param array<string, mixed> $args      role refinements.
	 * @return array{ids: int[], next_cursor: string|null}
	 */
	public function get_member_ids_keyset( int $space_id, int $viewer_id = 0, ?string $cursor = null, int $per_page = 0, array $args = array() ): array {
		$space_id = absint( $space_id );
		$per_page = ( $per_page <= 0 ) ? self::MAX_MEMBER_IDS_PER_QUERY : min( $per_page, self::MAX_MEMBER_IDS_PER_QUERY );
		if ( $space_id <= 0 ) {
			return array(
				'ids'         => array(),
				'next_cursor' => null,
			);
		}

		$cache_key = 'member_ids_ks_v' . $this->roster_salt( $space_id ) . '_'
			. md5( (string) wp_json_encode( array( $space_id, $viewer_id, $per_page, (string) $cursor, $args ) ) );
		$cached    = wp_cache_get( $cache_key, self::CACHE_GROUP );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		global $wpdb;

		$filters       = $this->member_filters_sql( $space_id, $viewer_id, $args, false );
		$cursor_data   = ( null !== $cursor && '' !== $cursor ) ? \BuddyNext\Core\CursorCodec::decode( $cursor ) : null;
		$cursor_where  = '';
		$cursor_params = array();
		if ( null !== $cursor_data ) {
			$cursor_where  = ' AND sm.user_id > %d';
			$cursor_params = array( $cursor_data['id'] );
		}

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT sm.user_id
				 FROM {$wpdb->prefix}bn_space_members sm
				 WHERE sm.space_id = %d AND sm.status = 'active'
				   {$filters}{$cursor_where}
				 ORDER BY sm.user_id ASC
				 LIMIT %d",
				...array_merge( array( $space_id ), $cursor_params, array( $per_page + 1 ) )
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

		$ids         = array_map( 'intval', (array) $ids );
		$has_more    = count( $ids ) > $per_page;
		$ids         = $has_more ? array_slice( $ids, 0, $per_page ) : $ids;
		$next_cursor = null;
		if ( $has_more && ! empty( $ids ) ) {
			// user_id-only keyset: encode with an empty created_at slot; decode reads id.
			$next_cursor = \BuddyNext\Core\CursorCodec::encode( '', (int) end( $ids ) );
		}

		$result = array(
			'ids'         => $ids,
			'next_cursor' => $next_cursor,
		);
		wp_cache_set( $cache_key, $result, self::CACHE_GROUP, $this->roster_ttl() );

		return $result;
	}

	/**
	 * Prime the user cache for a roster page.
	 *
	 * The get_avatar_url() call resolves the user behind each id, so mapping it over a page of
	 * members was one user lookup PER ROW. Bounded (MAX_MEMBERS_PER_QUERY caps the page), so it never
	 * ran away — it was just up to 200 avoidable queries per roster page. One batched fetch,
	 * and every get_avatar_url() below is served from cache.
	 *
	 * @param array<int,array<string,mixed>> $rows Roster rows carrying user_id.
	 * @return void
	 */
	private function prime_roster_users( array $rows ): void {
		$ids = array_values(
			array_unique(
				array_filter(
					array_map( static fn( $r ): int => (int) ( $r['user_id'] ?? 0 ), $rows )
				)
			)
		);

		if ( ! empty( $ids ) ) {
			\BuddyNext\Profile\AvatarService::prime( $ids );
		}
	}

	/**
	 * Map a user's membership across a set of spaces in one query.
	 *
	 * Powers the directory grid, which previously ran an inline IN(...) query to
	 * decorate each card with the viewer's role/status. Returns only the spaces
	 * the user has a row or a ban in; absent space IDs mean "not a member". A ban
	 * (bn_space_bans) reads 'banned' with or without a membership row, since a
	 * ban deletes the row: the viewer must still be told they are banned.
	 *
	 * @param int   $user_id   Member to look up.
	 * @param int[] $space_ids Space IDs to check.
	 * @return array<int, array{role: string, status: string}> Keyed by space_id.
	 */
	public function membership_map( int $user_id, array $space_ids ): array {
		$user_id   = absint( $user_id );
		$space_ids = array_values( array_unique( array_filter( array_map( 'absint', $space_ids ) ) ) );

		if ( $user_id <= 0 || empty( $space_ids ) ) {
			return array();
		}

		global $wpdb;

		// $placeholders is a "%d,%d,..." string from array_fill( count( $space_ids ) ),
		// bound through ...$space_ids; the analyser only counts the one literal %d, so
		// it reports ReplacementsWrongNumber even though every value is bound.
		$placeholders = implode( ', ', array_fill( 0, count( $space_ids ), '%d' ) );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT space_id, role, status
				 FROM {$wpdb->prefix}bn_space_members
				 WHERE user_id = %d AND space_id IN ( {$placeholders} )
				 UNION ALL
				 SELECT space_id, '' AS role, 'banned' AS status
				 FROM {$wpdb->prefix}bn_space_bans
				 WHERE user_id = %d AND space_id IN ( {$placeholders} )",
				$user_id,
				...array_merge( $space_ids, array( $user_id ), $space_ids )
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

		$map = array();
		foreach ( (array) $rows as $row ) {
			$id   = (int) $row['space_id'];
			$prev = $map[ $id ] ?? array(
				'role'   => '',
				'status' => '',
			);
			// A space can come back twice (a row and a ban): the ban wins, the row keeps its role.
			$map[ $id ] = array(
				'role'   => '' !== (string) $row['role'] ? (string) $row['role'] : $prev['role'],
				'status' => 'banned' === $prev['status'] ? 'banned' : (string) $row['status'],
			);
		}

		// The answer is known for every space asked about, rows or not, so fill
		// get_status()'s cache with it: the per-card Join gate (can_join() ->
		// is_space_banned() -> get_status()) was one query per card on a cold cache.
		foreach ( $space_ids as $space_id ) {
			wp_cache_set( "status_{$space_id}_{$user_id}", $map[ $space_id ]['status'] ?? 'none', self::CACHE_GROUP, self::CACHE_TTL );
		}

		return $map;
	}

	/**
	 * Return active members eligible to receive ownership of a space.
	 *
	 * Everyone except the current owner — the candidate list a settings screen
	 * offers when transferring ownership. Joined to wp_users so the picker can
	 * render a name without a per-row lookup.
	 *
	 * @param int $space_id        Space ID.
	 * @param int $exclude_owner_id Current owner to leave out of the list.
	 * @return array[] Each item: user_id, role, display_name.
	 */
	public function transfer_candidates( int $space_id, int $exclude_owner_id ): array {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				// Bounded + moderators first so the likely transfer targets are always
				// in the (capped) candidate set, even on a large space. A very large
				// space would want a search-backed picker (follow-up); the cap keeps the
				// read safe meanwhile.
				"SELECT sm.user_id, sm.role, u.display_name
				 FROM {$wpdb->prefix}bn_space_members sm
				 INNER JOIN {$wpdb->users} u ON u.ID = sm.user_id
				 WHERE sm.space_id = %d AND sm.status = 'active' AND sm.user_id <> %d
				 ORDER BY FIELD(sm.role, 'owner', 'moderator', 'member'), u.display_name ASC
				 LIMIT 200",
				$space_id,
				$exclude_owner_id
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		// A suspended member could not run the space, so they are not offered.
		$suspended = buddynext_service( 'moderation' )->filter_active_suspended( array_column( (array) $rows, 'user_id' ) );
		$rows      = array_filter( (array) $rows, static fn( $r ) => ! in_array( (int) $r['user_id'], $suspended, true ) );

		return array_map(
			static fn( $r ) => array(
				'user_id'      => (int) $r['user_id'],
				'role'         => (string) $r['role'],
				'display_name' => (string) $r['display_name'],
			),
			array_values( $rows )
		);
	}

	/**
	 * Return the space IDs a user is an active member of.
	 *
	 * A bulk accessor for "is the viewer in any of these spaces" decorations
	 * (e.g. onboarding's joined-set) so a template never loops get_status().
	 * Ordered newest-joined first.
	 *
	 * @param int $user_id Member to look up.
	 * @return int[] Active space IDs.
	 */
	public function spaces_for_user( int $user_id ): array {
		$user_id = absint( $user_id );
		if ( $user_id <= 0 ) {
			return array();
		}

		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT space_id FROM {$wpdb->prefix}bn_space_members
				 WHERE user_id = %d AND status = 'active'
				 ORDER BY joined_at DESC",
				$user_id
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		return array_map( 'intval', (array) $ids );
	}

	/**
	 * Return the spaces a user actively belongs to, joined to the space row so
	 * each result carries the id, name, slug and the member's role.
	 *
	 * Powers the profile "Spaces" sidebar/strip, which needs the display fields
	 * (name/slug) plus the viewer's role per space without a per-row lookup.
	 * Ordered newest-joined first; capped by $limit.
	 *
	 * Pass $viewer_id when someone else is looking (another member's profile):
	 * secret/unlisted spaces are then dropped unless the viewer belongs to them
	 * too, or is a site admin. The member's own rail passes no viewer.
	 *
	 * @param int      $user_id   Member to look up.
	 * @param int      $limit     Max rows (1-50). Default 5.
	 * @param int|null $viewer_id Who is looking; null = the member themselves.
	 * @return object[] Each row: id, name, slug, type, role.
	 */
	public function membership_rows( int $user_id, int $limit = 5, ?int $viewer_id = null ): array {
		$user_id = absint( $user_id );
		if ( $user_id <= 0 ) {
			return array();
		}
		$limit = max( 1, min( 50, $limit ) );

		// Over-fetch a bounded ceiling so the addon filter below (which drops
		// category-flagged spaces, e.g. Wellbee Circles) sees the FULL membership set
		// BEFORE the cap. Filtering an already-LIMITed list left the flyout short of
		// its own badge — the badge counts the same visible set (card 10276700689).
		// The rail only ever renders a handful; count_memberships() gives the true
		// total for the "See all" link.
		$fetch = 200; // ponytail: fixed ceiling; keyset if a member ever exceeds it.

		// The "My spaces" rail flyout runs this on EVERY hub page a logged-in member
		// loads, alongside its count. Two queries on every page of the site, for a list
		// that only changes when the member joins or leaves something. Cache the
		// unfiltered ceiling once per member (not per requested limit); the addon
		// filter + the slice run per call so an exclusion change is never served stale.
		$cache_key = 'membership_rows4_v' . CacheService::last_changed( self::CACHE_GROUP, "membership:{$user_id}" ) . "_{$user_id}"; // v4: rows carry parent_id and avatar_url.
		$cached    = wp_cache_get( $cache_key, self::CACHE_GROUP );

		if ( is_array( $cached ) ) {
			$rows = $cached;
		} else {
			global $wpdb;

			// s.category_id is selected so a consumer of the filter below can drop a
			// category-flagged space (an addon hub, e.g. Wellbee Circles) without a
			// per-row lookup — the row already carries the category.
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT s.id, s.name, s.slug, s.type, s.category_id, s.parent_id, s.avatar_url, sm.role
					 FROM {$wpdb->prefix}bn_spaces s
					 INNER JOIN {$wpdb->prefix}bn_space_members sm ON sm.space_id = s.id
					 WHERE sm.user_id = %d AND sm.status = 'active'
					 ORDER BY sm.joined_at DESC
					 LIMIT %d",
					$user_id,
					$fetch
				)
			);
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

			$rows = is_array( $rows ) ? $rows : array();

			wp_cache_set( $cache_key, $rows, self::CACHE_GROUP, self::CACHE_TTL );
		}

		/**
		 * Filter the member's "My spaces" summary rows before they render — the rail
		 * flyout (templates/shell/rail.php), the profile "Member of" list, and the
		 * profile sidebar all read this method, so filtering here covers every
		 * surface at once. An addon hub drops its own category-flagged spaces so they
		 * do not leak into the native Spaces UI; each row carries category_id, so the
		 * exclusion needs no extra query. Applied on both the cached and freshly
		 * queried path (card 10276700689).
		 *
		 * @since 1.2.0
		 *
		 * @param array<int,object> $rows    Space rows (id, name, slug, type, category_id, parent_id, role).
		 * @param int               $user_id The member whose spaces these are.
		 * @param int               $limit   Row cap the caller requested.
		 */
		$rows = apply_filters( 'buddynext_membership_rows', $rows, $user_id, $limit );

		// A category hidden from the directory hides its spaces from every spaces list, this one
		// included, as /spaces/mine/ does. Read per call, so a toggle is never served stale.
		$hidden = array_flip( ( new SpaceCategoryService() )->get_hidden_ids() );
		if ( array() !== $hidden ) {
			$rows = array_values( array_filter( $rows, static fn( $row ): bool => ! isset( $hidden[ (int) ( $row->category_id ?? 0 ) ] ) ) );
		}

		// Space privacy wins: another viewer never learns a secret space exists
		// unless they are in it too (a logged-out visitor saw them all).
		if ( null !== $viewer_id && $viewer_id !== $user_id && ! user_can( $viewer_id, 'manage_options' ) ) {
			$types  = SpaceTypeRegistry::instance();
			$shared = $viewer_id > 0 ? array_flip( $this->spaces_for_user( $viewer_id ) ) : array();
			$rows   = array_values(
				array_filter(
					$rows,
					static fn( $row ): bool => $types->is_listed( (string) ( $row->type ?? '' ) ) || isset( $shared[ (int) $row->id ] )
				)
			);

			// An archived space is retired everywhere else (directory, Explore,
			// Featured, joining), so another viewer is not sent to it either. Read
			// fresh, not from the cached rows: archiving does not bump the membership
			// version those rows are keyed on. The member still sees it in their own list.
			if ( array() !== $rows ) {
				global $wpdb;
				$ids          = array_map( static fn( $row ): int => (int) $row->id, $rows );
				$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
				// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
				$archived = array_flip(
					array_map(
						'intval',
						(array) $wpdb->get_col(
							$wpdb->prepare( "SELECT id FROM {$wpdb->prefix}bn_spaces WHERE id IN ({$placeholders}) AND NOT " . SpaceService::not_archived_sql(), ...$ids )
						)
					)
				);
				// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
				if ( array() !== $archived ) {
					$rows = array_values( array_filter( $rows, static fn( $row ): bool => ! isset( $archived[ (int) $row->id ] ) ) );
				}
			}
		}

		// Slice to the requested cap AFTER the exclusions, so a member always
		// sees up to $limit VISIBLE spaces, not $limit-minus-hidden.
		return array_slice( $rows, 0, $limit );
	}

	/**
	 * Count the spaces a user actively belongs to.
	 *
	 * The rail "My spaces" flyout shows a capped preview of membership_rows(); this
	 * gives it the TRUE total so the count badge is accurate and a "See all" link can
	 * appear once the member belongs to more spaces than the preview shows. A single
	 * COUNT(*) on the (user_id, status) index — big-site safe at thousands of spaces.
	 *
	 * @param int $user_id User ID.
	 * @return int
	 */
	public function count_memberships( int $user_id ): int {
		$user_id = absint( $user_id );
		if ( $user_id <= 0 ) {
			return 0;
		}

		// Spaces in a category hidden from the directory are not counted, as membership_rows()
		// drops them; the hidden set is in the key, so a toggle is never served stale.
		$hidden    = ( new SpaceCategoryService() )->get_hidden_ids();
		$cache_key = 'membership_count_v' . CacheService::last_changed( self::CACHE_GROUP, "membership:{$user_id}" ) . "_{$user_id}_" . md5( implode( ',', $hidden ) );
		$cached    = wp_cache_get( $cache_key, self::CACHE_GROUP );

		if ( false !== $cached ) {
			$count = (int) $cached;
		} else {
			global $wpdb;

			$hidden_sql = array() === $hidden ? '' : ' AND ( s.category_id IS NULL OR s.category_id NOT IN (' . implode( ',', array_map( 'absint', $hidden ) ) . ') )';
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the hidden ids are absint-cast.
			$count = (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(*) FROM {$wpdb->prefix}bn_space_members sm
					 INNER JOIN {$wpdb->prefix}bn_spaces s ON s.id = sm.space_id
					 WHERE sm.user_id = %d AND sm.status = 'active'{$hidden_sql}",
					$user_id
				)
			);
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

			wp_cache_set( $cache_key, $count, self::CACHE_GROUP, self::CACHE_TTL );
		}

		/**
		 * Filter the member's active-membership count — the "My spaces" badge — so it
		 * stays consistent with buddynext_membership_rows(): an addon hub that hides
		 * its category-flagged spaces from the list nets the same spaces out of the
		 * count here, or the badge reads a total the list does not show (card
		 * 10276700689).
		 *
		 * @since 1.2.0
		 *
		 * @param int $count   Active membership count.
		 * @param int $user_id The member.
		 */
		return (int) apply_filters( 'buddynext_membership_count', $count, $user_id );
	}

	/**
	 * Count active members of a space (respecting the same block filter as
	 * get_members()), without loading the rows. Powers paginated totals.
	 *
	 * Accepts the same optional $args refinements as get_members() so a filtered
	 * roster (search / role) reports a matching total — the
	 * members template paginates on this count, so any divergence from the listed
	 * rows skews the page count. When a name search is active the wp_users JOIN is
	 * added so the search columns resolve.
	 *
	 * @param int                  $space_id  Space ID.
	 * @param int                  $viewer_id Viewing user ID (0 = guest form); see roster_where().
	 * @param array<string, mixed> $args      Optional search / role refinements.
	 * @return int
	 */
	public function count_members( int $space_id, int $viewer_id = 0, array $args = array() ): int {
		global $wpdb;

		$block_where = $this->roster_where( $viewer_id, $space_id );

		// Optional role filter (validated against the allow-list) — mirrors get_members().
		$role_where = '';
		$role       = isset( $args['role'] ) ? (string) $args['role'] : '';
		if ( in_array( $role, self::ALLOWED_ROLES, true ) ) {
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$role_where = $wpdb->prepare( ' AND sm.role = %s', $role );
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}

		// Optional search by name or handle, never the login — needs the JOIN.
		$search_where = '';
		$search_join  = '';
		$search       = isset( $args['search'] ) ? trim( (string) $args['search'] ) : '';
		if ( '' !== $search ) {
			$search_join = " INNER JOIN {$wpdb->users} u ON u.ID = sm.user_id";
			$like        = '%' . $wpdb->esc_like( wp_kses_normalize_entities( $search ) ) . '%';
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$search_where = $wpdb->prepare(
				' AND ( u.display_name LIKE %s OR u.user_nicename LIKE %s )',
				$like,
				$like
			);
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*)
				 FROM {$wpdb->prefix}bn_space_members sm{$search_join}
				 WHERE sm.space_id = %d AND sm.status = 'active'
				   {$block_where}{$role_where}{$search_where}",
				$space_id
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	}

	/**
	 * Return pending join requests for a space.
	 *
	 * Pagination is opt-in (see get_members()): $limit = 0 keeps the original
	 * unbounded behaviour; pass $limit > 0 for LIMIT/OFFSET. Use
	 * count_pending_requests() for the matching total.
	 *
	 * @param int $space_id Space ID.
	 * @param int $limit    Max rows to return; 0 = no limit.
	 * @param int $offset   Row offset (applied only when $limit > 0).
	 * @return array[] Each item: user_id, requested_at (request date).
	 */
	public function get_pending_requests( int $space_id, int $limit = 0, int $offset = 0 ): array {
		global $wpdb;

		$limit_sql = '';
		if ( $limit > 0 ) {
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$limit_sql = $wpdb->prepare( ' LIMIT %d OFFSET %d', $limit, max( 0, $offset ) );
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT user_id, joined_at
				 FROM {$wpdb->prefix}bn_space_members
				 WHERE space_id = %d AND status = 'pending'
				 ORDER BY joined_at ASC{$limit_sql}",
				$space_id
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		return array_map(
			fn( $r ) => array(
				'user_id'      => (int) $r['user_id'],
				'requested_at' => $r['joined_at'],
			),
			(array) $rows
		);
	}

	/**
	 * Count pending join requests for a space without loading the rows.
	 *
	 * @param int $space_id Space ID.
	 * @return int
	 */
	public function count_pending_requests( int $space_id ): int {
		global $wpdb;

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*)
				 FROM {$wpdb->prefix}bn_space_members
				 WHERE space_id = %d AND status = 'pending'",
				$space_id
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	}

	// ── Helpers ─────────────────────────────────────────────────────────────

	/**
	 * Increment or decrement the member_count on the space row.
	 *
	 * The canonical member_count mutator — the only place that writes
	 * bn_spaces.member_count. Public so other services (e.g. SpaceService's
	 * assign_owner(), which upserts bn_space_members directly and therefore
	 * bypasses join()/leave()) can keep the denormalised count correct
	 * instead of duplicating this SQL.
	 *
	 * Uses GREATEST(1, member_count) - 1 to floor at zero WITHOUT underflowing
	 * the UNSIGNED column (member_count - 1 on a 0 value would wrap to ~1.8e19
	 * before GREATEST sees it).
	 *
	 * @param int $space_id Space ID.
	 * @param int $delta    +1 to increment, -1 to decrement.
	 * @return void
	 */
	public function adjust_member_count( int $space_id, int $delta ): void {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		if ( $delta > 0 ) {
			$wpdb->query(
				$wpdb->prepare(
					"UPDATE {$wpdb->prefix}bn_spaces SET member_count = member_count + 1 WHERE id = %d",
					$space_id
				)
			);
		} else {
			$wpdb->query(
				$wpdb->prepare(
					"UPDATE {$wpdb->prefix}bn_spaces SET member_count = GREATEST(1, member_count) - 1 WHERE id = %d",
					$space_id
				)
			);
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		wp_cache_delete( "space_{$space_id}", 'buddynext_spaces' );

		// A join or leave changes the member_count, and the directory's DEFAULT sort is
		// by member_count - so a join reorders the grid for everyone, not just for the
		// member who joined. Routed through the owning service rather than deleting its
		// keys with a literal group from over here.
		SpaceService::flush_space_lists();
	}

	/**
	 * Forget the cached role and status, so the next read comes from the row.
	 *
	 * @param int $space_id Space ID.
	 * @param int $user_id  User ID.
	 * @return void
	 */
	private function forget_cached_membership( int $space_id, int $user_id ): void {
		wp_cache_delete( "role_{$space_id}_{$user_id}", self::CACHE_GROUP );
		wp_cache_delete( "status_{$space_id}_{$user_id}", self::CACHE_GROUP );
	}

	/**
	 * Invalidate role, status, and member-list cache keys for a space/user pair.
	 *
	 * @param int $space_id Space ID.
	 * @param int $user_id  User ID.
	 * @return void
	 */
	private function invalidate_cache( int $space_id, int $user_id ): void {
		$this->forget_cached_membership( $space_id, $user_id );
		// Roster list: bump the per-space version salt (not a single fixed-key
		// delete) — get_members() is parameterised by viewer/role/limit/offset, so
		// it lives under many keys; one bump retires them all.
		CacheService::set_last_changed( self::CACHE_GROUP, "members:{$space_id}" );

		// The member's own "My spaces" rail. It is rebuilt from these same rows, so it
		// goes stale on exactly the events this method already handles — joining, leaving,
		// being removed, a role change. Busting it here rather than at the call sites
		// means a new membership path cannot forget it: everything that changes a
		// membership already comes through this choke point.
		self::invalidate_membership_summary( $user_id );
	}

	/**
	 * Version salt of a space's cached rosters: its membership writes plus the
	 * read-rule version (a block, suspension, shadow ban or approval hold moves
	 * who is listed without a membership write; one bump retires every roster).
	 *
	 * @param int $space_id Space.
	 * @return string
	 */
	private function roster_salt( int $space_id ): string {
		return CacheService::last_changed( self::CACHE_GROUP, "members:{$space_id}" ) . '.'
			. \BuddyNext\SocialGraph\PrivacyService::rule_version();
	}

	/**
	 * Lifetime of a cached roster. A hide-posts suspension ends by time alone (no
	 * hook fires), so a roster is never kept past the soonest such expiry.
	 *
	 * @return int Seconds.
	 */
	private function roster_ttl(): int {
		$left = buddynext_service( 'moderation' )->seconds_until_next_hide_expiry();
		return $left > 0 ? min( self::CACHE_TTL, $left ) : self::CACHE_TTL;
	}

	/**
	 * Drop the cached "My spaces" rail summary for one member.
	 *
	 * A version bump rather than keyed deletes, because membership_rows() takes an
	 * arbitrary limit (1-50) and is therefore cached under an arbitrary number of keys.
	 * Deleting a fixed list of them would quietly miss whichever limit a caller picked
	 * next, and the rail would keep showing a space the member had left.
	 *
	 * @param int $user_id Member.
	 * @return void
	 */
	private static function invalidate_membership_summary( int $user_id ): void {
		CacheService::set_last_changed( self::CACHE_GROUP, "membership:{$user_id}" );
	}

	/**
	 * Flush the membership / ban cache for a set of users in a space.
	 *
	 * Used when a space is deleted: the bulk row deletes do not fire per-user
	 * hooks, so the cached role / status entries (and anything keyed off the ban
	 * rows) would otherwise survive the space. Public so SpaceService can call it
	 * with the affected user set captured before the cascade.
	 *
	 * @param int        $space_id Space ID.
	 * @param array<int> $user_ids Affected user IDs.
	 * @return void
	 */
	public function flush_user_caches( int $space_id, array $user_ids ): void {
		foreach ( $user_ids as $user_id ) {
			$this->invalidate_cache( $space_id, (int) $user_id );
		}
	}

	/**
	 * Check whether a user is permanently banned from a space.
	 *
	 * @param int $space_id Space ID.
	 * @param int $user_id  User to check.
	 * @return bool
	 */
	public function is_banned_from_space( int $space_id, int $user_id ): bool {
		return $this->is_hard_banned( $space_id, $user_id );
	}

	// ── Block 2 — service-layer ban API (callers own capability checks) ─────

	/**
	 * Ban a user from a space. The one ban path: the REST moderation route, space
	 * settings and automated moderation all land here.
	 *
	 * Writes the bn_space_bans row (the authoritative ban), removes any membership
	 * row and its count, revokes what membership granted (member_removed), records
	 * the actor's ban in the moderation log, and fires the banned hook. Repeating a
	 * ban, or two requests racing, changes nothing and logs nothing.
	 *
	 * @param int    $space_id  Space ID.
	 * @param int    $user_id   User to ban.
	 * @param int    $banned_by Actor user ID (0 = system).
	 * @param string $reason    Optional ban reason.
	 * @return bool|WP_Error True when the user is banned (now or already), WP_Error otherwise.
	 */
	public function ban_from_space( int $space_id, int $user_id, int $banned_by = 0, string $reason = '' ): bool|WP_Error {
		if ( $space_id <= 0 || $user_id <= 0 ) {
			return new WP_Error( 'invalid_args', __( 'Invalid space or user ID.', 'buddynext' ) );
		}

		if ( ! get_userdata( $user_id ) ) {
			return new WP_Error( 'invalid_user', __( 'That member does not exist.', 'buddynext' ), array( 'status' => 404 ) );
		}

		// An actor-initiated ban must come from someone who can moderate the space,
		// or a site moderator. $banned_by === 0 is a system ban.
		$refused = $this->ban_authority_error( $space_id, $user_id, $banned_by, __( 'You do not have permission to ban members from this space.', 'buddynext' ) );
		if ( null !== $refused ) {
			return $refused;
		}

		// A space moderator cannot ban the administrators above them ($banned_by 0 = system, exempt).
		$outranked = ( new \BuddyNext\Core\RoleService() )->outranked_error( $user_id, $banned_by );
		if ( null !== $outranked ) {
			return $outranked;
		}

		global $wpdb;

		// The space owner can never be banned from their own space, not even by
		// automated moderation. Guard on the authoritative bn_spaces.owner_id, not
		// the membership role row this method deletes below: losing that row would
		// strip the owner's own/manage-space rights permanently.
		$bn_owner_id = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT owner_id FROM {$wpdb->prefix}bn_spaces WHERE id = %d LIMIT 1", // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$space_id
			)
		);
		// No Space, no ban: an orphan bn_space_bans row would block a Space that never existed.
		if ( null === $bn_owner_id ) {
			return new WP_Error( 'space_not_found', __( 'Space not found.', 'buddynext' ), array( 'status' => 404 ) );
		}
		$bn_owner_id = (int) $bn_owner_id;
		if ( $bn_owner_id > 0 && $bn_owner_id === $user_id ) {
			return new WP_Error( 'cannot_ban_owner', __( 'The space owner cannot be banned from their own space.', 'buddynext' ), array( 'status' => 403 ) );
		}

		// Nobody bans themselves: a moderator doing it would just strip their own role (leaving is the way out).
		if ( $banned_by > 0 && $banned_by === $user_id ) {
			return new WP_Error( 'cannot_ban_self', __( 'You cannot ban yourself from a space. Leave it instead.', 'buddynext' ), array( 'status' => 403 ) );
		}

		$reason = mb_substr( sanitize_textarea_field( $reason ), 0, self::BAN_REASON_MAX );

		// The standing before the ban: once the ban row exists get_status() reads 'banned'.
		$status = $this->get_status( $space_id, $user_id );

		// INSERT IGNORE on the (space_id, user_id) key: a repeat or a racing second
		// request inserts nothing, and only the request that wrote the row goes on.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$inserted = $wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO {$wpdb->prefix}bn_space_bans (space_id, user_id, banned_by, reason, created_at) VALUES (%d, %d, %d, %s, %s)",
				$space_id,
				$user_id,
				max( 0, $banned_by ),
				$reason,
				current_time( 'mysql', true )
			)
		);

		if ( false === $inserted ) {
			return new WP_Error( 'db_error', $wpdb->last_error );
		}
		if ( 0 === (int) $inserted ) {
			$this->take_over_space_ban( $space_id, $user_id, $banned_by, $reason );
			return true; // Already banned.
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->delete(
			$wpdb->prefix . 'bn_space_members',
			array(
				'space_id' => $space_id,
				'user_id'  => $user_id,
			),
			array( '%d', '%d' )
		);

		if ( 'active' === $status ) {
			$this->adjust_member_count( $space_id, -1 );
		}

		$this->invalidate_cache( $space_id, $user_id );

		if ( $banned_by > 0 ) {
			( new \BuddyNext\Moderation\ModerationLogService() )->log(
				$banned_by,
				'space_ban',
				array(
					'target_user_id' => $user_id,
					'space_id'       => $space_id,
					// Kept in the log so the reason survives an unban (which deletes the ban row).
					'note'           => '' !== $reason ? $reason : null,
				)
			);
		}

		if ( null !== $status ) {
			/** This action is documented in includes/Spaces/SpaceMemberService.php */
			do_action( 'buddynext_space_member_removed', $space_id, $user_id, $banned_by );
		}

		/**
		 * Fires after a user is banned from a space (once per ban, never on a repeat).
		 *
		 * @param int $space_id  Space ID.
		 * @param int $user_id   Banned user.
		 * @param int $banned_by Actor user ID (0 = system).
		 */
		do_action( 'buddynext_space_user_banned', $space_id, $user_id, $banned_by );

		return true;
	}

	/**
	 * Hand an existing ban to a stronger actor who bans again.
	 *
	 * The strongest actor owns the sanction (the strengthen_active_suspension() rule):
	 * an actor who outranks the stored banned_by, or any person over a system ban,
	 * becomes its owner, so the lower-rank issuer can no longer lift it. Same or lower
	 * rank leaves the row alone. Compare-and-set on the banned_by that was read, so a
	 * lift or takeover that got in between is never overwritten.
	 *
	 * @param int    $space_id  Space ID.
	 * @param int    $user_id   Banned user.
	 * @param int    $banned_by Actor banning again (0 = system, takes over nothing).
	 * @param string $reason    Sanitized reason; kept from the old row when empty.
	 */
	private function take_over_space_ban( int $space_id, int $user_id, int $banned_by, string $reason ): void {
		if ( $banned_by <= 0 ) {
			return;
		}

		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$issuer = $wpdb->get_var( $wpdb->prepare( "SELECT banned_by FROM {$wpdb->prefix}bn_space_bans WHERE space_id = %d AND user_id = %d", $space_id, $user_id ) );
		if ( null === $issuer ) {
			return;
		}
		$issuer = (int) $issuer;
		if ( 0 !== $issuer && ! ( new \BuddyNext\Core\RoleService() )->outranks( $banned_by, $issuer ) ) {
			return;
		}

		$data = array( 'banned_by' => $banned_by );
		if ( '' !== $reason ) {
			$data['reason'] = $reason;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$updated = $wpdb->update(
			$wpdb->prefix . 'bn_space_bans',
			$data,
			array(
				'space_id'  => $space_id,
				'user_id'   => $user_id,
				'banned_by' => $issuer,
			)
		);
		if ( ! $updated ) {
			return;
		}

		$this->invalidate_cache( $space_id, $user_id );
		( new \BuddyNext\Moderation\ModerationLogService() )->log(
			$banned_by,
			'space_ban',
			array(
				'target_user_id' => $user_id,
				'space_id'       => $space_id,
				'note'           => '' !== $reason ? $reason : null,
			)
		);
	}

	/**
	 * Remove a ban from a user for a given space by deleting the bn_space_bans row.
	 *
	 * Self-guards when an actor is supplied: an actor-initiated unban must come
	 * from someone who can moderate the space. $actor_id === 0 is a system unban
	 * and is exempt.
	 *
	 * @param int $space_id Space ID.
	 * @param int $user_id  User to unban.
	 * @param int $actor_id Acting user (0 = system).
	 * @return bool|WP_Error True if a row was deleted, false if none existed,
	 *                       WP_Error when the actor lacks permission.
	 */
	public function unban_from_space( int $space_id, int $user_id, int $actor_id = 0 ): bool|WP_Error {
		if ( $space_id <= 0 || $user_id <= 0 ) {
			return false;
		}

		$refused = $this->ban_authority_error( $space_id, $user_id, $actor_id, __( 'You do not have permission to unban members from this space.', 'buddynext' ) );
		if ( null !== $refused ) {
			return $refused;
		}

		global $wpdb;

		// A site moderator acting outside the Space's own team cannot lift a ban
		// placed by someone above them (the can_lift_suspension() rule for Spaces).
		if ( $actor_id > 0 && ! buddynext_service( 'permissions' )->can( $actor_id, 'buddynext-moderate-space', array( 'space_id' => $space_id ) ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$banned_by = $wpdb->get_var( $wpdb->prepare( "SELECT banned_by FROM {$wpdb->prefix}bn_space_bans WHERE space_id = %d AND user_id = %d", $space_id, $user_id ) );
			if ( null !== $banned_by && ! $this->can_lift_space_ban( $actor_id, (int) $banned_by ) ) {
				return new WP_Error(
					'forbidden',
					__( 'You cannot take moderation action against someone with more authority than you.', 'buddynext' ),
					array(
						'status' => 403,
						'reason' => 'outranked',
					)
				);
			}
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$deleted = $wpdb->delete(
			$wpdb->prefix . 'bn_space_bans',
			array(
				'space_id' => $space_id,
				'user_id'  => $user_id,
			),
			array( '%d', '%d' )
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		// No row removed (no active ban, or a DB error): report failure rather than
		// busting cache and firing the unbanned hook for a no-op.
		if ( empty( $deleted ) ) {
			return false;
		}

		// Clear any SOFT ban row too. Releases up to 1.2.6 banned through a second
		// path that flipped the member row to status='banned', which is_space_banned()
		// and join() still honour, so leaving it would keep the member locked out.
		// Delete it rather than revive it: an unban restores the right to ask, not
		// the old membership.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->delete(
			$wpdb->prefix . 'bn_space_members',
			array(
				'space_id' => $space_id,
				'user_id'  => $user_id,
				'status'   => 'banned',
			),
			array( '%d', '%d', '%s' )
		);

		$this->invalidate_cache( $space_id, $user_id );

		/**
		 * Fires after a space ban is lifted.
		 *
		 * @param int $space_id Space ID.
		 * @param int $user_id  Unbanned user.
		 */
		do_action( 'buddynext_space_user_unbanned', $space_id, $user_id );

		return true;
	}

	/**
	 * Banned member ids for a space, one keyset page (PRIMARY KEY space_id, user_id).
	 *
	 * @since 1.3.0
	 *
	 * @param int $space_id Space ID.
	 * @param int $after_id Return ids above this one (0 for the first page).
	 * @param int $limit    Page size, 1 to 500.
	 * @return int[] Ascending user ids.
	 */
	public function banned_user_ids( int $space_id, int $after_id = 0, int $limit = 500 ): array {
		global $wpdb;

		if ( $space_id <= 0 ) {
			return array();
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT user_id FROM {$wpdb->prefix}bn_space_bans WHERE space_id = %d AND user_id > %d ORDER BY user_id ASC LIMIT %d",
				$space_id,
				max( 0, $after_id ),
				max( 1, min( 500, $limit ) )
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		return array_map( 'intval', (array) $ids );
	}

	/**
	 * Whether a site moderator may ban or unban this member in any Space.
	 *
	 * Site moderators (the suspend-user ability) act in every Space from the
	 * community admin, but only on members below them: never a peer, a site
	 * administrator or anyone else at or above their own rank. The Space owner
	 * guard in ban_from_space() applies on top.
	 *
	 * @param int $actor_id Acting user.
	 * @param int $user_id  Member the action is aimed at.
	 * @return bool
	 */
	public function site_ban_allowed( int $actor_id, int $user_id ): bool {
		if ( $actor_id <= 0 || $user_id <= 0 || $actor_id === $user_id ) {
			return false;
		}
		if ( ! buddynext_service( 'permissions' )->can( $actor_id, 'buddynext-moderation/suspend-user' ) ) {
			return false;
		}
		$roles = new \BuddyNext\Core\RoleService();
		return $roles->rank( $user_id ) < $roles->rank( $actor_id );
	}

	/**
	 * Whether a site moderator may lift a Space ban placed by this person.
	 *
	 * Mirrors ModerationService::can_lift_suspension(): never a ban from someone
	 * above the viewer. banned_by 0 (the system) outranks no one.
	 *
	 * @param int $viewer_id Acting site moderator.
	 * @param int $banned_by Who placed the ban.
	 * @return bool
	 */
	public function can_lift_space_ban( int $viewer_id, int $banned_by ): bool {
		return $banned_by <= 0 || ! ( new \BuddyNext\Core\RoleService() )->outranks( $banned_by, $viewer_id );
	}

	/**
	 * Refuse a ban or unban the actor holds no authority for.
	 *
	 * Authority is the Space's own team (owner or moderator, and site admins),
	 * or a site moderator acting on a member below them (site_ban_allowed()).
	 * Actor 0 is the system and always passes.
	 *
	 * @param int    $space_id Space ID.
	 * @param int    $user_id  Member the action is aimed at.
	 * @param int    $actor_id Acting user (0 = system).
	 * @param string $message  Refusal text.
	 * @return WP_Error|null Null when the actor may act.
	 */
	private function ban_authority_error( int $space_id, int $user_id, int $actor_id, string $message ): ?WP_Error {
		if ( $actor_id <= 0
			|| buddynext_service( 'permissions' )->can( $actor_id, 'buddynext-moderate-space', array( 'space_id' => $space_id ) )
			|| $this->site_ban_allowed( $actor_id, $user_id )
		) {
			return null;
		}
		return new WP_Error( 'forbidden', $message, array( 'status' => 403 ) );
	}

	/**
	 * Which of these members a community-admin row can offer Space ban controls for.
	 *
	 * One query per list for a page of members: 'member' holds those
	 * bannable_space_rows() would list a Space for (same conditions), 'banned'
	 * those with a Space ban the viewer may lift (same rule as banned_space_rows()).
	 *
	 * @param int[] $user_ids  Member IDs on the page.
	 * @param int   $viewer_id Site moderator looking at the page.
	 * @return array{member: int[], banned: int[]}
	 */
	public function space_ban_reach( array $user_ids, int $viewer_id ): array {
		$user_ids = array_values( array_filter( array_map( 'absint', $user_ids ) ) );
		if ( empty( $user_ids ) ) {
			return array(
				'member' => array(),
				'banned' => array(),
			);
		}

		global $wpdb;
		$in = implode( ',', array_fill( 0, count( $user_ids ), '%d' ) );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.NotPrepared
		$member = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT sm.user_id FROM {$wpdb->prefix}bn_space_members sm
				 INNER JOIN {$wpdb->prefix}bn_spaces s ON s.id = sm.space_id
				 WHERE sm.user_id IN ({$in}) AND " . self::BANNABLE_WHERE,
				...$user_ids
			)
		);
		$bans   = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT DISTINCT b.user_id, b.banned_by FROM {$wpdb->prefix}bn_space_bans b
				 INNER JOIN {$wpdb->prefix}bn_spaces s ON s.id = b.space_id
				 WHERE b.user_id IN ({$in})",
				...$user_ids
			)
		);
		$banned = array();
		foreach ( (array) $bans as $ban ) {
			if ( $this->can_lift_space_ban( $viewer_id, (int) $ban->banned_by ) ) {
				$banned[] = (int) $ban->user_id;
			}
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.NotPrepared

		return array(
			'member' => array_map( 'absint', (array) $member ),
			'banned' => array_values( array_unique( $banned ) ),
		);
	}

	/**
	 * The Spaces a member is banned from, newest ban first.
	 *
	 * Same row shape as membership_rows() (role is 'banned') so the member-spaces
	 * route serves both lists. With a viewer, only the bans they may lift
	 * (can_lift_space_ban()).
	 *
	 * @param int $user_id   Member.
	 * @param int $limit     Max rows (1-50).
	 * @param int $viewer_id Site moderator the list is for (0 = unfiltered).
	 * @return object[] Each row: id, name, slug, type, parent_id, role.
	 */
	public function banned_space_rows( int $user_id, int $limit = 50, int $viewer_id = 0 ): array {
		if ( $user_id <= 0 ) {
			return array();
		}
		global $wpdb;

		// shortcut: the lift filter runs in PHP over the newest 200 bans; a member with more than that would need it in SQL.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT s.id, s.name, s.slug, s.type, s.parent_id, 'banned' AS role, b.banned_by
				 FROM {$wpdb->prefix}bn_space_bans b
				 INNER JOIN {$wpdb->prefix}bn_spaces s ON s.id = b.space_id
				 WHERE b.user_id = %d
				 ORDER BY b.created_at DESC
				 LIMIT 200",
				$user_id
			)
		);
		$rows = is_array( $rows ) ? $rows : array();
		if ( $viewer_id > 0 ) {
			$rows = array_values( array_filter( $rows, fn( $row ): bool => $this->can_lift_space_ban( $viewer_id, (int) $row->banned_by ) ) );
		}

		return array_slice( $rows, 0, max( 1, min( 50, $limit ) ) );
	}

	/**
	 * The Spaces a site moderator can ban this member from, newest membership first.
	 *
	 * Every active, unarchived Space they belong to and do not own, secret ones
	 * included: site moderators act on all Spaces (owner decision 2026-12-03), so
	 * the list is never narrowed to what the viewer may see. space_ban_reach()
	 * uses the same conditions, so the button shows only when this list has a row.
	 *
	 * @param int $user_id Member.
	 * @param int $limit   Max rows (1-50).
	 * @return object[] Each row: id, name, slug, type, parent_id, role.
	 */
	public function bannable_space_rows( int $user_id, int $limit = 50 ): array {
		if ( $user_id <= 0 ) {
			return array();
		}
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT s.id, s.name, s.slug, s.type, s.parent_id, sm.role
				 FROM {$wpdb->prefix}bn_space_members sm
				 INNER JOIN {$wpdb->prefix}bn_spaces s ON s.id = sm.space_id
				 WHERE sm.user_id = %d AND " . self::BANNABLE_WHERE . '
				 ORDER BY sm.joined_at DESC
				 LIMIT %d',
				$user_id,
				max( 1, min( 50, $limit ) )
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * List active bans for a space, oldest first.
	 *
	 * @param int $space_id Space ID.
	 * @param int $limit    Max rows (scale contract: capped at 50).
	 * @return array<int,array<string,mixed>> Ban rows.
	 */
	public function get_space_bans( int $space_id, int $limit = 50 ): array {
		global $wpdb;

		if ( $space_id <= 0 ) {
			return array();
		}

		$limit = max( 1, min( 50, $limit ) );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		// Join wp_users so the ban list is renderable on its own — a banned user is no
		// longer a member, so the members projection can't supply their name. Mirrors the
		// members list's shape (display_name + get_avatar_url) so the app reuses one row type.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT b.space_id, b.user_id, b.banned_by, b.reason, b.created_at, u.display_name, u.user_nicename
				 FROM {$wpdb->prefix}bn_space_bans b
				 LEFT JOIN {$wpdb->users} u ON u.ID = b.user_id
				 WHERE b.space_id = %d
				 ORDER BY b.created_at ASC, b.user_id ASC
				 LIMIT %d",
				$space_id,
				$limit
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		if ( ! is_array( $rows ) ) {
			return array();
		}

		return array_map(
			static function ( array $r ): array {
				$uid = (int) $r['user_id'];
				return array(
					'space_id'      => (int) ( $r['space_id'] ?? 0 ),
					'user_id'       => $uid,
					'display_name'  => (string) ( $r['display_name'] ?? '' ),
					'user_nicename' => (string) ( $r['user_nicename'] ?? '' ),
					'avatar_url'    => get_avatar_url( $uid, array( 'size' => 96 ) ),
					'reason'        => (string) ( $r['reason'] ?? '' ),
					'created_at'    => (string) ( $r['created_at'] ?? '' ),
					'banned_by'     => (int) ( $r['banned_by'] ?? 0 ),
				);
			},
			$rows
		);
	}

	/**
	 * Check the permanent ban table for a space+user combination.
	 *
	 * @param int $space_id Space ID.
	 * @param int $user_id  User to check.
	 * @return bool
	 */
	private function is_hard_banned( int $space_id, int $user_id ): bool {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$count = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->prefix}bn_space_bans
				 WHERE space_id = %d AND user_id = %d",
				$space_id,
				$user_id
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		return $count > 0;
	}

	/**
	 * Would this user be allowed to join, without attempting it?
	 *
	 * Read-only evaluation of the same `buddynext_can_join_space` gate that
	 * join() and request_join() run, so a surface can ask the question before
	 * offering the button.
	 *
	 * This exists because the space templates offered "Join space" to everyone
	 * looking at an open space, including members a listener was certain to
	 * refuse. On a plan-gated space that produced a screen telling the member
	 * they needed a paid plan while two buttons beside it invited them to join
	 * anyway. Asking the gate is the only way to be sure the offer is real —
	 * Free cannot know what Pro will decide.
	 *
	 * @param array|object $space   Space row (array from bn_spaces, or the object
	 *                              the templates carry).
	 * @param int          $user_id User being considered, 0 for logged out.
	 * @return bool
	 */
	public function can_join( array|object $space, int $user_id ): bool {
		$space_row = is_object( $space ) ? (array) $space : $space;
		$space_id  = (int) ( $space_row['id'] ?? 0 );

		// An archived space takes no new members (join()/request_join()/invite()
		// refuse it), so no surface may offer Join, Request or "Log in to join" -
		// for anyone, guests included (card 10343780329). The row alone cannot say
		// it: a sub-space is archived with its parent.
		if ( ! empty( $space_row['is_archived'] ) || buddynext_service( 'spaces' )->is_archived( $space_id ) ) {
			return false;
		}

		// A suspended member reads spaces but cannot join one (POST /spaces/{id}/join
		// 403s at RestHoldGate), so the Join / Request CTA must hide rather than 403
		// on click. Routed through the same buddynext_can() seam every other write
		// hides on; the space_id context also lets a space-banned member be refused
		// here. Guests (user_id 0) are unaffected — they get the "Log in to join" CTA.
		if ( $user_id > 0 && function_exists( 'buddynext_can' )
			&& ! buddynext_can( $user_id, 'buddynext-spaces/join', array( 'space_id' => $space_id ) ) ) {
			return false;
		}

		// join() refuses a member the owner has blocked, or who blocked the owner, so nothing offers it.
		if ( $user_id > 0 && null !== $this->owner_block_refusal( isset( $space_row['owner_id'] ) ? $space_row : (array) buddynext_service( 'spaces' )->get( $space_id ), $user_id ) ) {
			return false;
		}

		return (bool) apply_filters( 'buddynext_can_join_space', true, $space_row, $user_id, 'join' );
	}

	/**
	 * What a Space offers one viewer as a membership action: one word every surface reads the same way.
	 *
	 * The directory card, a card that points into a Space (an event teaser) and the REST payload of such a card all
	 * ask this, so a rule changes in one place. 'login' (a guest may sign in to join), 'manage' (owner or moderator),
	 * 'joined', 'pending' (a request is waiting), 'join' (direct), 'request' (needs approval), 'plans' (a signed-in
	 * non-member a plan keeps out: show See plans, with join_plans_url()), or 'none' (nothing to offer: an archived
	 * Space for a guest, a hold or ban that refuses them, an invite-only Space). A guest of a plan-gated Space still
	 * gets 'login': signing in lets a subscriber straight in, and anyone without the plan then meets the Space's paywall.
	 *
	 * @since 1.3.1
	 *
	 * @param array<string, mixed>      $space      Space row.
	 * @param int                       $viewer_id  Viewer (0 = logged out).
	 * @param array<string, mixed>|null $membership Viewer's membership for this Space (`role`, `status`); null when none.
	 * @return string
	 */
	public function join_state( array $space, int $viewer_id, ?array $membership = null ): string {
		if ( $viewer_id <= 0 ) {
			return ! empty( $space['is_archived'] ) || buddynext_service( 'spaces' )->is_archived( (int) ( $space['id'] ?? 0 ) ) ? 'none' : 'login';
		}
		$status = (string) ( $membership['status'] ?? '' );
		if ( 'active' === $status ) {
			return in_array( (string) ( $membership['role'] ?? '' ), array( 'moderator', 'owner' ), true ) ? 'manage' : 'joined';
		}
		if ( 'pending' === $status ) {
			return 'pending';
		}
		if ( ! $this->can_join( $space, $viewer_id ) ) {
			// A plan is what stops this member: offer the plans, not a dead end. Asked through the same
			// `buddynext_space_gate_plan_name` seam the Space page uses, so Free never names a Pro class.
			return '' !== (string) apply_filters( 'buddynext_space_gate_plan_name', '', $space, $viewer_id ) ? 'plans' : 'none';
		}
		$method = \BuddyNext\Spaces\SpaceTypeRegistry::instance()->join_method( (string) ( $space['type'] ?? 'open' ) );
		if ( 'invite' === $method ) {
			return 'none';
		}
		// An open Space that asks owners to approve joins takes a request, as the join route does.
		if ( 'direct' === $method && ! buddynext_get_space_field( (int) ( $space['id'] ?? 0 ), 'require_join_approval' ) ) {
			return 'join';
		}
		return 'request';
	}

	/**
	 * Where "See plans" goes, and what the button says, for a Space a plan keeps this member out of.
	 *
	 * Reads the paywall a listener attaches to the join-denial payload (the same `cta_url` and `cta_label` the Space
	 * page and the REST 403 carry, so the owner's per-Space-then-global button label shows on every plan button);
	 * without one, the Space page itself, which carries the paywall, and "See plans".
	 *
	 * @since 1.3.1
	 *
	 * @param array<string, mixed> $space     Space row.
	 * @param int                  $viewer_id Viewer.
	 * @return array{url:string,label:string}
	 */
	public function join_plans( array $space, int $viewer_id ): array {
		$data  = (array) apply_filters( 'buddynext_space_join_denied_data', array( 'status' => 403 ), (int) ( $space['id'] ?? 0 ), $viewer_id, $space, 'join' );
		$url   = (string) ( $data['paywall']['cta_url'] ?? '' );
		$label = (string) ( $data['paywall']['cta_label'] ?? '' );
		return array(
			'url'   => '' !== $url ? $url : (string) \BuddyNext\Core\PageRouter::space_url( (int) ( $space['id'] ?? 0 ) ),
			'label' => '' !== $label ? $label : __( 'See plans', 'buddynext' ),
		);
	}

	/**
	 * Where "See plans" goes for a Space a plan keeps this member out of.
	 *
	 * @since 1.3.1
	 *
	 * @param array<string, mixed> $space     Space row.
	 * @param int                  $viewer_id Viewer.
	 * @return string URL.
	 */
	public function join_plans_url( array $space, int $viewer_id ): string {
		return $this->join_plans( $space, $viewer_id )['url'];
	}

	/**
	 * Build the WP_Error returned when a join/request is denied by the
	 * buddynext_can_join_space gate.
	 *
	 * The error data carries a `status` (403, since this is an authorization
	 * denial rather than a malformed request) plus any `paywall` metadata that a
	 * listener attaches via the buddynext_space_join_denied_data filter. Pro's
	 * gated-spaces integration hooks that filter to inject the paywall HTML, CTA
	 * url/label, required tier slug/name, and the space id — so both the REST
	 * response body and the Interactivity store can render an upgrade path
	 * instead of a bare "you cannot join" message. WP_REST_Server serialises the
	 * error data into the JSON response under `data`, making the payload
	 * available to every client (web + app).
	 *
	 * When no listener attaches anything the error degrades to the original
	 * generic message with no paywall keys — no fatal, no behaviour change for
	 * sites without Pro.
	 *
	 * @param int                  $space_id Space the user was denied.
	 * @param int                  $user_id  User attempting to join.
	 * @param array<string, mixed> $space    Space row (may be empty on miss).
	 * @param string               $action   'join' or 'request'.
	 * @return WP_Error
	 */
	private function denied_join_error( int $space_id, int $user_id, array $space, string $action ): WP_Error {
		$data = array( 'status' => 403 );

		/**
		 * Filter the data payload attached to a gated join/request denial.
		 *
		 * Listeners (notably Pro's gated-spaces paywall) may add a `paywall`
		 * sub-array carrying rendered HTML and CTA metadata. The returned array
		 * is set verbatim as the WP_Error data, so it surfaces in the REST
		 * response body under `data` for both web and app clients.
		 *
		 * @since 1.0.0
		 *
		 * @param array<string, mixed> $data     Error data. Always includes `status`.
		 * @param int                  $space_id Space the user was denied.
		 * @param int                  $user_id  User attempting to join.
		 * @param array<string, mixed> $space    Space row (may be empty on miss).
		 * @param string               $action   'join', 'request' or 'approve' (an admin approving a request).
		 */
		$data = (array) apply_filters( 'buddynext_space_join_denied_data', $data, $space_id, $user_id, $space, $action );

		if ( ! isset( $data['status'] ) ) {
			$data['status'] = 403;
		}

		$default = 'approve' === $action
			? __( 'This member cannot join this space, so the request stays pending.', 'buddynext' )
			: __( 'You cannot join this space.', 'buddynext' );
		$message = isset( $data['message'] ) && is_string( $data['message'] ) && '' !== $data['message']
			? $data['message']
			: $default;
		unset( $data['message'] );

		return new WP_Error( 'cannot_join_space', $message, $data );
	}

	/**
	 * Load a single bn_spaces row as an associative array. Returns [] on miss.
	 *
	 * Used by join() / request_join() to give the buddynext_can_join_space
	 * filter listeners the actual space data (notably required_ability for the
	 * Pro gated-spaces gate).
	 *
	 * @param int $space_id Space ID.
	 * @return array<string, mixed>
	 */
	private function load_space_row( int $space_id ): array {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$wpdb->prefix}bn_spaces WHERE id = %d",
				$space_id
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

		return is_array( $row ) ? $row : array();
	}
}
