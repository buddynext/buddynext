<?php // phpcs:disable WordPress.Files.FileName.NotHyphenatedLowercase,WordPress.Files.FileName.InvalidClassFileName -- PSR-4 naming used throughout this plugin.
/**
 * 4-layer permission model.
 *
 * Layer 1 — WP site admin: manage_options holders pass every check.
 * Layer 2 — Community role: role hierarchy checked against ROLE_MAP defaults.
 * Layer 3 — Explicit ability grant: user_meta key bn_ability_{slug} with the
 *           expiry encoded as an int unix timestamp (0 = never expires).
 * Layer 4 — Developer filter: buddynext_user_can can override in either direction.
 *
 * All permission checks in BuddyNext flow through buddynext_can(), which calls
 * PermissionService::can(). Never bypass this class with direct capability checks.
 *
 * @package BuddyNext\Core
 */

declare( strict_types=1 );

namespace BuddyNext\Core;

/**
 * Resolves user permissions against BuddyNext capabilities.
 */
class PermissionService {

	/**
	 * What a member banned from a space is told, on a page, in a form and over REST.
	 *
	 * @since 1.3.6
	 *
	 * @return string
	 */
	public static function space_ban_message(): string {
		return __( 'You were removed from this space by a moderator, so you can read it but not post or join.', 'buddynext' );
	}

	/**
	 * The refusal for a capability a member does not hold.
	 *
	 * One place for the REST permission error and for a template that offers the
	 * way forward instead of a button: when a plan, not the role, withheld the
	 * capability, Pro's listener rewords it and adds `upgrade_url` to its data.
	 *
	 * @since 1.3.1 Moved from BaseRestController::require_cap().
	 *
	 * @param int                  $user_id    Member refused.
	 * @param string               $capability Capability slug.
	 * @param array<string, mixed> $context    Capability context (e.g. space_id).
	 * @return \WP_Error
	 */
	public static function denied_error( int $user_id, string $capability, array $context = array() ): \WP_Error {
		if ( isset( $context['space_id'] ) && buddynext_service( 'permissions' )->is_space_banned( $user_id, (int) $context['space_id'] ) ) {
			return new \WP_Error(
				'space_banned',
				self::space_ban_message(),
				array( 'status' => 403 )
			);
		}

		// Whoever is not in the Space is missing a membership, not a role.
		$message = __( 'Your role does not permit this action.', 'buddynext' );
		if ( 'buddynext-spaces/post' === $capability && $user_id > 0 && isset( $context['space_id'] ) && ! buddynext_service( 'space_members' )->is_member( (int) $context['space_id'], $user_id ) ) {
			$message = __( 'Join this Space to post in it.', 'buddynext' );
		}

		$error = new \WP_Error(
			'rest_forbidden',
			$message,
			array( 'status' => user_can( $user_id, 'read' ) ? 403 : 401 )
		);

		/**
		 * Filter the WP_Error returned when a capability check denies a REST action.
		 *
		 * Free's default message attributes the refusal to the member's ROLE, which is
		 * the only reason Free itself can deny for. A listener that denies the same
		 * capability for a different reason must be able to say so — Pro answers
		 * `buddynext_user_can` with the member's plan entitlements, and leaving the
		 * default message would tell a member whose PLAN withheld a feature that their
		 * role was at fault, sending them to the wrong place to fix it.
		 *
		 * Listeners MUST return a WP_Error.
		 *
		 * @since 1.0.8
		 *
		 * @param \WP_Error            $error      The denial error.
		 * @param string               $capability Capability slug that was denied.
		 * @param int                  $user_id    The member denied.
		 * @param array<string, mixed> $context    Capability context (e.g. space_id).
		 */
		return apply_filters( 'buddynext_capability_denied_error', $error, $capability, $user_id, $context );
	}

	/**
	 * Minimum community role required per capability.
	 *
	 * Null = no role-based default; the capability must be explicitly granted
	 * via a bn_ability_{slug} user_meta entry (or via the developer filter).
	 *
	 * Space-scoped capabilities (buddynext-moderate-space, buddynext-manage-space)
	 * bypass the generic role-map path and are resolved by dedicated methods that
	 * query bn_space_members directly.
	 *
	 * @var array<string, string|null>
	 */
	private const ROLE_MAP = array(
		'buddynext-profile/edit-own'                => 'member',
		'buddynext-profile/edit-any'                => 'admin',
		'buddynext-profile/view'                    => null,
		'buddynext-feed/create-post'                => 'member',
		// Umbrella "may engage with content" ability for the lightweight
		// interaction controls that have no cap of their own (react, share,
		// bookmark, poll-vote). Member-level so every member in good standing
		// holds it; because it routes through can(), a suspended member is denied
		// it along with every other write, which is how those controls hide.
		// Decoupled from create-post on purpose: an owner who restricts posting
		// should not thereby strip reactions, and an owner who wants a read-only
		// community can map THIS to a higher role to hide them all at once.
		'buddynext-feed/interact'                   => 'member',
		// There was no comment capability at all. Pro's AI reply checked buddynext_can( $u,
		// 'comment' ) — an unmapped slug, so passes_role_check() returned false for every
		// member and the feature was dead for exactly the people it was for. It is NOT a
		// typo to be corrected to an existing cap: there was nothing to correct it to, and
		// mapping it to create-post would tie replying to POST-creation rights (and drag in
		// unrelated plan gating). So Free builds the door rather than Pro reaching through a
		// wall.
		'buddynext-comments/create'                 => 'member',
		'buddynext-feed/delete-own-post'            => 'member',
		'buddynext-feed/delete-any-post'            => 'moderator',
		// Editing someone else's post or comment, and hiding a post: a site
		// administrator's correction power, delegable to the community admin role
		// rather than tied to manage_options. Distinct from delete-any-post on
		// purpose: a moderator removes, they do not rewrite what a member said.
		'buddynext-feed/edit-any-post'              => 'admin',
		// Post and end site-wide announcements. A space announcement follows the
		// space role instead (buddynext-moderate-space).
		'buddynext-feed/announce'                   => 'admin',
		'buddynext-feed/schedule-post'              => 'member',
		'buddynext-spaces/create'                   => 'member',
		'buddynext-spaces/join'                     => 'member',
		'buddynext-spaces/join-gated'               => null,
		'buddynext-spaces/post'                     => 'member',
		'buddynext-spaces/moderate'                 => 'moderator',
		'buddynext-spaces/manage-settings'          => 'moderator',
		'buddynext-spaces/delete'                   => 'moderator',
		// File a space under a category a plugin reserved (buddynext_space_category_choices).
		'buddynext-spaces/use-any-category'         => 'admin',
		'buddynext-connections/follow'              => 'member',
		'buddynext-connections/connect'             => 'member',
		'buddynext-moderation/report'               => 'member',
		'buddynext-moderation/review-queue'         => 'moderator',
		// Acting on a report (dismiss / resolve / escalate / remove content). Its own
		// ability, distinct from review-queue (seeing the queue), so an owner can let
		// a role read the queue without resolving reports. The moderation queue's
		// Dismiss / Remove buttons render from this ability and ModerationService
		// authorises report actions against it, so the two never diverge (card
		// 10264294189).
		'buddynext-moderation/dismiss'              => 'moderator',
		'buddynext-moderation/issue-strike'         => 'moderator',
		// Site-wide moderators have full moderation authority (product decision):
		// suspend is a moderator power, not admin-only. Space-scoped suspension is
		// still resolved separately per space.
		'buddynext-moderation/suspend-user'         => 'moderator',
		// A suspension with no end date stays with the admins (card 10264294189);
		// moderators suspend for a set number of days.
		'buddynext-moderation/suspend-indefinitely' => 'admin',
		// Reading and deciding appeals reviews a moderator's own decision, so it
		// sits one level above them by default. buddynext_can_resolve_appeals
		// still filters the answer.
		'buddynext-moderation/resolve-appeals'      => 'admin',
		// Changing members' community roles on the Community Admin panel. Granting
		// the Admin role itself stays with site administrators (RoleController).
		'buddynext-community/assign-roles'          => 'admin',
		// Space-scoped capabilities — resolved by can_moderate_space() /
		// can_manage_space() / can_own_space().
		'buddynext-moderate-space'                  => null,
		'buddynext-manage-space'                    => null,
		'buddynext-own-space'                       => null,
	);

	/**
	 * Abilities in ROLE_MAP an owner cannot remap, and why. Everything else in
	 * the map is owner-facing and is listed on Roles & Capabilities; a test holds
	 * the screen to exactly that set, so a new ability lands on the screen or
	 * here, never in neither.
	 *
	 * @var array<string, string>
	 */
	private const FIXED_ABILITIES = array(
		'buddynext-profile/edit-own'        => 'A member always edits their own profile.',
		'buddynext-profile/view'            => 'Decided by profile privacy, not by role.',
		'buddynext-feed/delete-own-post'    => 'A member always deletes their own post.',
		'buddynext-spaces/join-gated'       => 'Decided by the space and the membership plan.',
		'buddynext-spaces/manage-settings'  => 'Owner-scoped: decided per space.',
		'buddynext-spaces/delete'           => 'Owner-scoped: decided per space.',
		'buddynext-moderate-space'          => 'Space-scoped: decided by the space role.',
		'buddynext-manage-space'            => 'Space-scoped: decided by the space role.',
		'buddynext-own-space'               => 'Space-scoped: decided by the space role.',
		'buddynext-community/assign-roles'  => 'Role changes stay with community admins, so a moderator can never promote themselves.',
		'buddynext-spaces/use-any-category' => 'Matters only when a plugin reserves a space category.',
	);

	/**
	 * The abilities an owner can remap on Roles & Capabilities.
	 *
	 * @return string[]
	 */
	public static function owner_facing_abilities(): array {
		return array_keys( array_diff_key( self::ROLE_MAP, self::FIXED_ABILITIES ) );
	}

	/**
	 * Memoised, filtered capability → required-role map (per request).
	 *
	 * @var array<string, string|null>|null
	 */
	private static ?array $role_map_cache = null;

	/**
	 * Hard-ban answers for this request, keyed "space_id:user_id".
	 *
	 * @var array<string,bool>
	 */
	private static array $hard_ban_memo = array();

	/**
	 * Whether the hooks that forget $hard_ban_memo are registered.
	 *
	 * @var bool
	 */
	private static bool $ban_memo_hooked = false;

	/**
	 * The capability → required-role map, filterable via buddynext_role_map.
	 *
	 * Composes with the layer-4 buddynext_user_can filter: this map sets the
	 * baseline role each capability needs (fires once, memoised), while
	 * buddynext_user_can runs on every check for fine-grained overrides. Add a
	 * capability by returning it here mapped to a role slug ('member'..'owner'),
	 * or null for "no role gate".
	 *
	 * @return array<string, string|null>
	 */
	public static function get_role_map(): array {
		if ( null === self::$role_map_cache ) {
			self::$role_map_cache = self::build_role_map();
		}

		return self::$role_map_cache;
	}

	/**
	 * Build the role map fresh, bypassing the memo. The Roles & Capabilities tab
	 * uses it to preview what "Restore defaults" would produce.
	 *
	 * @return array<string, string|null>
	 */
	public static function build_role_map(): array {
		// An auto-updated site may serve requests before admin_init runs the schema 70
		// step; converge on first read so a stricter "who can create spaces" never lapses.
		if ( false !== get_option( 'buddynext_space_creation_role' ) ) {
			Installer::maybe_migrate_space_creation_role();
		}

		return (array) apply_filters( 'buddynext_role_map', self::ROLE_MAP );
	}

	/**
	 * Numeric weight for each community role.
	 *
	 * @var array<string, int>
	 */
	private const ROLE_HIERARCHY = array(
		'owner'     => 4,
		'admin'     => 3,
		'moderator' => 2,
		'member'    => 1,
	);

	/**
	 * The only capabilities a suspended member keeps. Everything else is a write
	 * and is denied while the member is suspended. This is an allow-list on
	 * purpose: an unclassified new capability defaults to "write", so adding one
	 * without touching this list fails safe (a suspended member cannot use it)
	 * rather than fails open.
	 *
	 * @var string[]
	 */
	private const READ_CAPS = array(
		'buddynext-profile/view',
	);

	/**
	 * Check whether a user holds a capability.
	 *
	 * @param int    $user_id    WordPress user ID.
	 * @param string $capability Capability slug.
	 * @param array  $context    Optional context (e.g. ['space_id' => 42]).
	 * @return bool
	 */
	public function can( int $user_id, string $capability, array $context = array() ): bool {
		$user = get_userdata( $user_id );

		// Hard-deny: space-banned users cannot perform any space action.
		if ( isset( $context['space_id'] ) && str_starts_with( $capability, 'buddynext-spaces/' ) ) {
			if ( $this->is_space_banned( $user_id, (int) $context['space_id'] ) ) {
				return false;
			}
		}

		if ( $user_id <= 0 ) {
			// A logged-out visitor holds nothing. Decided once, here, rather than
			// left to the resolvers below — two of them independently defaulted a
			// guest to a granted state (the role map's `?: 'member'`, and
			// has_active_grant()'s reading of get_user_meta( 0 ) === false as a
			// permanent grant). Both are fixed at source, but this makes the
			// invariant explicit so a third resolver cannot reintroduce it.
			//
			// Set rather than returned, so `buddynext_user_can` still runs and a
			// site that deliberately wants to grant a guest something (a public
			// read ability, say) keeps that seam.
			$result = false;
		} elseif ( $user && $user->has_cap( 'manage_options' ) ) {
			$result = true;
		} elseif ( ( new NetworkMembership() )->refuses( $user_id ) ) {
			// Network only: awaiting approval, or not a member of a closed community.
			$result = false;
		} elseif ( $this->is_write_capability( $capability ) && $this->writer_is_held( $user_id ) ) {
			// A suspended member keeps read access and the appeal flow but is denied
			// every write ability. Enforced at this single seam - every permission
			// gate in the plugin flows through can() - so the UI (which reads
			// buddynext_can() to decide whether to render a write control) and the
			// service (which reads it to allow the action) cannot disagree: the
			// control hides AND the write refuses from one source of truth, instead
			// of a control that renders then 403s on click. Admins are exempt above;
			// the appeal and auth flows do not gate on buddynext_can().
			$result = false;
		} elseif ( 'buddynext-moderate-space' === $capability ) {
			$space_id = isset( $context['space_id'] ) ? (int) $context['space_id'] : 0;
			$result   = $space_id > 0 && $this->can_moderate_space( $user_id, $space_id );
		} elseif ( 'buddynext-manage-space' === $capability ) {
			$space_id = isset( $context['space_id'] ) ? (int) $context['space_id'] : 0;
			$result   = $space_id > 0 && $this->can_manage_space( $user_id, $space_id );
		} elseif ( 'buddynext-own-space' === $capability ) {
			$space_id = isset( $context['space_id'] ) ? (int) $context['space_id'] : 0;
			$result   = $space_id > 0 && $this->can_own_space( $user_id, $space_id );
		} else {
			$result = $this->passes_role_check( $user_id, $capability, $context );

			if ( ! $result ) {
				$result = $this->has_active_grant( $user_id, $capability );
			}
		}

		/**
		 * Filters the resolved permission result.
		 *
		 * Return true to grant, false to deny, regardless of the resolved value.
		 *
		 * @param bool   $result     Current resolved result.
		 * @param int    $user_id    User being checked.
		 * @param string $capability Capability slug.
		 * @param array  $context    Optional context array.
		 */
		return (bool) apply_filters( 'buddynext_user_can', $result, $user_id, $capability, $context );
	}

	/**
	 * Whether a capability is a write/action (anything not in READ_CAPS).
	 *
	 * @param string $capability Capability slug.
	 * @return bool
	 */
	private function is_write_capability( string $capability ): bool {
		return ! in_array( $capability, self::READ_CAPS, true );
	}

	/**
	 * Whether the member is currently suspended, so write abilities are withheld.
	 *
	 * Read through the moderation service (the data-access owner) rather than a
	 * raw query, so suspension has one definition. Guests are never "held" here -
	 * their zero-grant is decided in can().
	 *
	 * @param int $user_id Member.
	 * @return bool
	 */
	private function writer_is_held( int $user_id ): bool {
		if ( $user_id <= 0 ) {
			return false;
		}
		$moderation = buddynext_service( 'moderation' );
		return is_object( $moderation )
			&& method_exists( $moderation, 'is_suspended' )
			&& $moderation->is_suspended( $user_id );
	}

	/**
	 * Check the community role hierarchy.
	 *
	 * @param int    $user_id    WordPress user ID.
	 * @param string $capability Capability slug.
	 * @param array  $context    Optional context (e.g. ['space_id' => 42]).
	 * @return bool
	 */
	private function passes_role_check( int $user_id, string $capability, array $context = array() ): bool {
		// A logged-out visitor holds no community role. Without this guard the
		// read below resolves to the DEFAULT 'member' for user 0 — get_user_meta( 0 )
		// returns '' and the `?:` fills in 'member' — so every capability mapped to
		// 'member' (10 of them: create-post, comments/create, spaces/create,
		// spaces/join, spaces/post, connections/follow, connections/connect,
		// moderation/report, feed/delete-own-post, feed/schedule-post) returned TRUE
		// for a guest. REST was never exposed: every route puts require_auth() in
		// front, which is why this surfaced as a UI bug rather than a breach. But
		// any TEMPLATE gating on buddynext_can( get_current_user_id(), … ) rendered
		// member-only controls to logged-out visitors — the "Create a space" button
		// on the spaces directory being the one somebody reported.
		//
		// Guarding here rather than in each template is deliberate: there are 7 such
		// call sites across 4 templates today, and the next one added would inherit
		// the bug again.
		if ( $user_id <= 0 ) {
			return false;
		}

		$required = self::get_role_map()[ $capability ] ?? null;

		if ( null === $required ) {
			return false;
		}

		$req_level = self::ROLE_HIERARCHY[ $required ];

		// Space-scoped check: when a space_id is in context, resolve the user's
		// role within that specific space from bn_space_members.
		if (
			isset( $context['space_id'] )
			&& str_starts_with( $capability, 'buddynext-spaces/' )
			// "join" is an entry capability performed by a non-member, who by
			// definition has no in-space role yet — so it is gated by the
			// community role below, not the in-space role. The space type
			// (open/request/invite) is still enforced separately in the join
			// flow, so this never lets anyone into private or secret spaces.
			&& 'buddynext-spaces/join' !== $capability
		) {
			$space_role  = $this->get_space_role( $user_id, (int) $context['space_id'] );
			$space_level = self::ROLE_HIERARCHY[ $space_role ] ?? 0;
			// Membership is the floor: a non-member does nothing inside the space.
			if ( $space_level <= 0 ) {
				return false;
			}
			// Owner-scoped abilities (space settings, deleting the space) stay with the
			// space's own team: no community rank reaches them.
			if ( isset( self::FIXED_ABILITIES[ $capability ] ) ) {
				return $space_level >= $req_level;
			}
			// On a Roles tab row a member keeps their community rank inside every space
			// they belong to, so the higher of the two roles meets its member/moderator/admin scale.
			$community_level = self::ROLE_HIERARCHY[ (string) get_user_meta( $user_id, 'bn_community_role', true ) ] ?? 1;
			return max( $space_level, $community_level ) >= $req_level;
		}

		$user_role  = (string) ( get_user_meta( $user_id, 'bn_community_role', true ) ?: 'member' ); // phpcs:ignore Universal.Operators.DisallowShortTernary.Found
		$user_level = self::ROLE_HIERARCHY[ $user_role ] ?? 1;

		return $user_level >= $req_level;
	}

	/**
	 * Determine whether a user may moderate a specific space.
	 *
	 * A user can moderate a space when they are the space owner or a space
	 * moderator. Both roles are resolved per-space from bn_space_members for
	 * this space_id, so holding either role here is sufficient authority — the
	 * role assignment is itself the scoping mechanism.
	 *
	 * @param int $user_id  WordPress user ID.
	 * @param int $space_id Space ID.
	 * @return bool
	 */
	private function can_moderate_space( int $user_id, int $space_id ): bool {
		$role = $this->get_space_role( $user_id, $space_id );

		return in_array( $role, array( 'owner', 'moderator' ), true );
	}

	/**
	 * Determine whether a user may manage settings for a specific space.
	 *
	 * Owner OR moderator. Owner decision, 2026-07-30: "moderators have manage space,
	 * they just cannot remove the owner or delete the space."
	 *
	 * This used to be owner-only, which put it in direct conflict with the two places
	 * that build the space navigation — `SpaceNav` computed
	 * `in_array( $role, array( 'owner', 'moderator' ) )` and `role_at_least(
	 * 'moderator' )`. So a moderator was SHOWN the manage panel and its field tabs and
	 * then refused by the capability layer when they used them. Whether that surfaced
	 * as a dead control or a permission error depended on which layer the action went
	 * through, which is why it tended to be reported as "the moderator role does not
	 * work properly" rather than as a permissions bug.
	 *
	 * The two powers a moderator does NOT get are gated separately and deliberately
	 * NOT folded in here — see can_own_space(). They were both riding this capability,
	 * so widening it without splitting them first would have handed every moderator
	 * space deletion and ownership transfer.
	 *
	 * @param int $user_id  WordPress user ID.
	 * @param int $space_id Space ID.
	 * @return bool
	 */
	public function can_manage_space( int $user_id, int $space_id ): bool {
		return in_array( $this->get_space_role( $user_id, $space_id ), array( 'owner', 'moderator' ), true );
	}

	/**
	 * Determine whether a user holds OWNER authority over a specific space.
	 *
	 * The two things a moderator must never do: delete the space, and change who owns
	 * it. Both are irreversible from the moderator's side — a deleted space is gone,
	 * and a transferred space can only be transferred back by whoever now owns it —
	 * so they stay with the one member who cannot be removed from the space.
	 *
	 * Split out of can_manage_space() rather than layered on top of it: `delete()`,
	 * `transfer_ownership()` and `assign_owner()` all checked `buddynext-manage-space`,
	 * so the moment that capability included moderators these came with it. A separate
	 * gate is also the honest shape — "can configure this space" and "owns this space"
	 * are different questions, and conflating them is what produced the original
	 * divergence.
	 *
	 * Removing the OWNER as a member is refused independently, in
	 * SpaceController::remove_member() (`cannot_remove_owner`), and needs nothing here.
	 *
	 * @param int $user_id  WordPress user ID.
	 * @param int $space_id Space ID.
	 * @return bool
	 */
	public function can_own_space( int $user_id, int $space_id ): bool {
		return 'owner' === $this->get_space_role( $user_id, $space_id );
	}


	/**
	 * Resolve a user's active role within a specific space.
	 *
	 * Returns 'owner', 'moderator', or 'member' for active membership,
	 * or empty string when the user is not an active member.
	 *
	 * @param int $user_id  WordPress user ID.
	 * @param int $space_id Space row ID.
	 * @return string Role name or '' if not an active member.
	 */
	private function get_space_role( int $user_id, int $space_id ): string {
		// Delegate to SpaceMemberService::get_role() — the identical
		// status='active' role query, but object-cached with proper
		// invalidation on every membership write (join/leave/role-change/ban via
		// invalidate_cache()). A page that gates many capabilities for the same
		// (user, space) — nav build + REST gate + template gates — collapses onto
		// one cached read instead of one query per check. Not memoized in
		// can(), so the buddynext_user_can filter still runs on every call; and a
		// mid-request membership write busts the cache, so no stale role survives.
		return (string) ( buddynext_service( 'space_members' )->get_role( $space_id, $user_id ) ?? '' );
	}

	/**
	 * Answer is_space_banned()'s hard-ban half for a page of spaces in one query.
	 *
	 * A directory or feed page asked once per card (one COUNT per space). This
	 * fills the same request memo is_space_banned() reads, so the per-card calls
	 * are memo hits; it never touches the object cache, for the reason given
	 * there. The soft-ban half reads SpaceMemberService::get_status(), which
	 * membership_map() primes.
	 *
	 * @since 1.3.0
	 *
	 * @param int   $user_id   Viewer.
	 * @param int[] $space_ids Spaces about to render.
	 * @return void
	 */
	public function prime_space_bans( int $user_id, array $space_ids ): void {
		$space_ids = array_values( array_unique( array_filter( array_map( 'absint', $space_ids ) ) ) );
		if ( $user_id <= 0 || empty( $space_ids ) ) {
			return;
		}
		$this->hook_ban_memo();

		global $wpdb;
		$placeholders = implode( ', ', array_fill( 0, count( $space_ids ), '%d' ) );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- placeholders built from array_fill( %d ), every id bound.
		$banned = array_map(
			'intval',
			(array) $wpdb->get_col(
				$wpdb->prepare(
					"SELECT space_id FROM {$wpdb->prefix}bn_space_bans WHERE user_id = %d AND space_id IN ( {$placeholders} )",
					$user_id,
					...$space_ids
				)
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		foreach ( $space_ids as $space_id ) {
			self::$hard_ban_memo[ $space_id . ':' . $user_id ] = in_array( $space_id, $banned, true );
		}
	}

	/**
	 * Register, once, the hooks that forget the hard-ban memo on a ban write.
	 *
	 * @return void
	 */
	private function hook_ban_memo(): void {
		if ( self::$ban_memo_hooked ) {
			return;
		}
		self::$ban_memo_hooked = true;
		$forget                = static function (): void {
			self::$hard_ban_memo = array();
		};
		add_action( 'buddynext_space_user_banned', $forget );
		add_action( 'buddynext_space_user_unbanned', $forget );
	}

	/**
	 * Check whether a user is banned from a specific space.
	 *
	 * Checks both the bn_space_bans table (hard bans) and the
	 * bn_space_members status='banned' row (soft bans set via member management).
	 *
	 * @param int $user_id  WordPress user ID.
	 * @param int $space_id Space row ID.
	 * @return bool True when the user is banned from the space.
	 */
	public function is_space_banned( int $user_id, int $space_id ): bool {
		global $wpdb;

		// Hard ban (bn_space_bans) is never put in the object cache: it is a
		// security gate, and a persistent cache could report a banned user as
		// allowed. It is remembered for this request only, so a feed of posts from
		// one space asks once, and every ban/unban write (they all fire these
		// hooks) forgets it at once.
		$this->hook_ban_memo();

		$key = $space_id . ':' . $user_id;
		if ( ! isset( self::$hard_ban_memo[ $key ] ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			self::$hard_ban_memo[ $key ] = (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(*) FROM {$wpdb->prefix}bn_space_bans
					 WHERE space_id = %d AND user_id = %d",
					$space_id,
					$user_id
				)
			) > 0;
		}

		if ( self::$hard_ban_memo[ $key ] ) {
			return true;
		}

		// Soft ban (member status='banned') reads through SpaceMemberService's
		// cached get_status() — same value, but served from cache across the many
		// permission checks on a page and busted on every membership write.
		return 'banned' === buddynext_service( 'space_members' )->get_status( $space_id, $user_id );
	}

	/**
	 * Check for an unexpired explicit ability grant.
	 *
	 * @param int    $user_id  WordPress user ID.
	 * @param string $ability  Ability slug.
	 * @return bool
	 */
	private function has_active_grant( int $user_id, string $ability ): bool {
		$value = get_user_meta( $user_id, self::ability_meta_key( $ability ), true );

		// `false` HAS to be caught here, and it was not.
		//
		// get_user_meta() returns '' when a real user simply has no grant, but it
		// returns `false` when the object id is not a real user — user 0, i.e. every
		// logged-out visitor. `false` is neither '' nor null, so it fell through this
		// guard; `(int) false` is 0; and 0 is this function's own encoding for "no
		// expiry". A guest therefore held a permanent grant to EVERY ability, up to
		// and including buddynext-moderation/suspend-user and abilities that do not
		// exist at all — has_active_grant() never checks the slug against a registry,
		// it only reads a meta key that will never be set.
		//
		// Verified before and after with a wp eval of
		// buddynext_can( 0, 'buddynext-moderation/suspend-user' ), which returned
		// bool(true) and now returns bool(false).
		if ( '' === $value || null === $value || false === $value ) {
			return false;
		}

		// '0' = no expiry; otherwise unix timestamp (string from user_meta).
		$expires_at = (int) $value;

		return 0 === $expires_at || $expires_at > time();
	}

	/**
	 * Whether an ability is a BuddyNext power that only staff should hold.
	 *
	 * Granting such an ability by hand gives the member that power without the
	 * role, so a door that may not change roles must not hand these out either.
	 *
	 * Anything in BuddyNext's own capability namespace is staff-only unless the
	 * role map gives it to every member, or it is one of the two capabilities
	 * that exist to be granted (viewing profiles, joining a gated space). That
	 * includes a capability this map has never heard of: unknown is refused, not
	 * waved through. An owner's own abilities and plans (`early_access`,
	 * `tier:pro`, `badge:supporter`) are outside the namespace and unaffected.
	 *
	 * Compared on the stored form (ability_meta_key), because that is what a
	 * grant writes: "buddynext-profile/edit-any" and "buddynext_profile_edit_any"
	 * are the same grant.
	 *
	 * @param string $ability Ability or capability slug.
	 * @return bool
	 */
	public static function is_staff_ability( string $ability ): bool {
		$key = strtolower( self::ability_meta_key( $ability ) );
		if ( 0 !== strpos( $key, 'bn_ability_buddynext' ) ) {
			return false;
		}

		$grantable = array( 'buddynext-profile/view', 'buddynext-spaces/join-gated' );
		foreach ( self::ROLE_MAP as $capability => $role ) {
			if ( strtolower( self::ability_meta_key( $capability ) ) === $key ) {
				return 'member' !== $role && ! in_array( $capability, $grantable, true );
			}
		}

		return true;
	}

	/**
	 * Build the user_meta key for an ability grant.
	 *
	 * Ability slugs may contain '/' and '-' (e.g. "buddynext-feed/create-post"); we
	 * translate those into '_' so the resulting meta_key is readable and stable
	 * when inspecting wp_usermeta in phpMyAdmin: `bn_ability_buddynext_feed_create_post`.
	 *
	 * @param string $ability Ability slug.
	 * @return string user_meta key.
	 */
	public static function ability_meta_key( string $ability ): string {
		return 'bn_ability_' . preg_replace( '/[^a-z0-9_]+/i', '_', $ability );
	}
}
