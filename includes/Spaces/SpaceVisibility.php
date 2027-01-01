<?php
/**
 * The canonical "can this viewer see this space?" resolver.
 *
 * ONE decision point, consumed by EVERY surface — server-rendered template and
 * REST alike — so the page and the app can never disagree. Before this class,
 * each surface re-implemented the check (templates/spaces/members.php had none
 * at all; the REST roster/pinned/sub-space routes only tested the SECRET case
 * and never private membership), which leaked private + secret rosters to
 * logged-out visitors while the REST contract correctly refused them.
 *
 * The three questions a surface can ask, all derived from the space type's
 * visibility level via SpaceTypeRegistry (so a custom registered type works
 * without touching this class):
 *
 *   can_view_space()   — may the viewer know this space EXISTS?
 *                        Secret: members / owner / site admins only (404 otherwise).
 *                        Private + open: yes. Private is LISTED but GATED —
 *                        a stranger must be able to see what the space is in
 *                        order to decide to request to join.
 *   can_view_roster()  — may the viewer see WHO IS IN THE ROOM (the member list)?
 *                        Private + secret: members / moderators / owner / site
 *                        admins only. Re-openable per site via the
 *                        `buddynext_space_can_view_roster` filter.
 *   can_view_content() — may the viewer see the space's CONTENT (feed, pinned
 *                        posts, sub-spaces)? Private + secret: members only.
 *
 * What stays PUBLIC on a private space: name, description, house rules, avatar,
 * cover, category, the member COUNT, the owner + moderator list (who is in
 * CHARGE, which a stranger legitimately needs before requesting to join), and
 * its place in the directory + search.
 *
 * SCALE: every check here is O(1) — an indexed, object-cached single-row
 * membership lookup. Callers apply the answer BEFORE fetching a roster, never
 * by fetching 100k rows and filtering them in PHP.
 *
 * @package BuddyNext\Spaces
 */

declare( strict_types=1 );

namespace BuddyNext\Spaces;

defined( 'ABSPATH' ) || exit;

/**
 * Resolves space visibility for a viewer.
 */
final class SpaceVisibility {

	/**
	 * Request-scoped set of space IDs unlocked for viewing by a valid invite link.
	 *
	 * Populated once per request by SpaceInviteLinkService::prime_from_request()
	 * when a valid ?invite= token is opened, so a link-holder may reach a hidden
	 * (secret/invite-only) space's home page — header + About + a Join button —
	 * without being able to see it in listings or read its members-only content
	 * (can_view_content is deliberately NOT unlocked here).
	 *
	 * @var array<int, true>
	 */
	private static array $invite_unlocked = array();

	/**
	 * Mark a space as viewable for this request because a valid invite link was opened.
	 *
	 * @param int $space_id Space unlocked by the link.
	 * @return void
	 */
	public static function unlock_via_invite( int $space_id ): void {
		if ( $space_id > 0 ) {
			self::$invite_unlocked[ $space_id ] = true;
		}
	}

	/**
	 * Whether a space was unlocked for this request by a valid invite link.
	 *
	 * @param int $space_id Space to check.
	 * @return bool
	 */
	public static function is_unlocked_via_invite( int $space_id ): bool {
		return isset( self::$invite_unlocked[ $space_id ] );
	}

	/**
	 * Whether the viewer may know the space exists (and open its pages).
	 *
	 * Secret (hidden) spaces are leak-proof: a non-member gets a hard 404 and we
	 * never confirm the slug. Every other type — including private — is visible,
	 * because "private" means listed-but-gated, not hidden.
	 *
	 * @param array<string, mixed>|null $space     Hydrated space row (SpaceService::get()), or null.
	 * @param int                       $viewer_id Viewer user ID (0 = logged out).
	 * @return bool True when the viewer may see that the space exists.
	 */
	public static function can_view_space( ?array $space, int $viewer_id ): bool {
		if ( null === $space ) {
			return false;
		}

		// A Space being deleted in the background is gone for everyone, the invite
		// link and its owner included: its pages must never open half empty.
		if ( SpaceService::is_deleting( (int) ( $space['id'] ?? 0 ) ) ) {
			return false;
		}

		// A valid invite link opened this request unlocks the space's home page
		// (header + About + Join) for any type, including hidden ones — the owner
		// chose to share it. Content/roster gates are unchanged.
		if ( self::is_unlocked_via_invite( (int) ( $space['id'] ?? 0 ) ) ) {
			return true;
		}

		if ( ! SpaceTypeRegistry::instance()->is_hidden_from_non_members( self::type( $space ) ) ) {
			return true;
		}

		return self::is_privileged( $space, $viewer_id );
	}

	/**
	 * Whether the viewer may see the space's member roster.
	 *
	 * THE single decision point for the member list, on the template AND the REST
	 * path. A private space's roster is members-only by default — a non-member is
	 * refused whether they are logged out or logged in — exactly like a secret
	 * space's. A site owner who wants Facebook-style open rosters re-opens them
	 * with ONE `add_filter()`, which changes the page and the app together
	 * because both read the answer from here.
	 *
	 * @param array<string, mixed>|null $space     Hydrated space row (SpaceService::get()), or null.
	 * @param int                       $viewer_id Viewer user ID (0 = logged out).
	 * @return bool True when the viewer may see the member roster.
	 */
	public static function can_view_roster( ?array $space, int $viewer_id ): bool {
		if ( null === $space ) {
			return false;
		}

		$type     = self::type( $space );
		$can_view = ! SpaceTypeRegistry::instance()->content_requires_membership( $type )
			|| self::is_privileged( $space, $viewer_id );

		/**
		 * Filter whether a viewer may see a space's member roster.
		 *
		 * Default: true for open spaces; false for private and secret spaces
		 * unless the viewer is an active member, a moderator, the owner, or a
		 * site admin. Return true to re-open private rosters Facebook-style.
		 *
		 * This is the SINGLE decision point behind both the server-rendered
		 * members page and `GET /buddynext/v1/spaces/{id}/members`, so one
		 * add_filter() changes the page and the app at the same time.
		 *
		 * @param bool   $can_view  Whether the roster is visible to this viewer.
		 * @param int    $space_id  Space ID.
		 * @param int    $viewer_id Viewer user ID (0 = logged out).
		 * @param string $type      Space type slug ('open', 'private', 'secret', or a custom type).
		 */
		return (bool) apply_filters(
			'buddynext_space_can_view_roster',
			$can_view,
			(int) ( $space['id'] ?? 0 ),
			$viewer_id,
			$type
		);
	}

	/**
	 * Whether the viewer may see the space's content (feed, pinned posts, sub-spaces).
	 *
	 * Two questions, and for a long time this answered only the first.
	 *
	 * 1. Does the space's TYPE let this viewer in? Public content is open to all;
	 *    private and secret content is members-only.
	 * 2. Does the space carry a PLAN GATE the viewer does not hold? Free knows
	 *    nothing about plans, so it asks through `buddynext_can_view_space_content`
	 *    — the same seam `FeedService::space_feed()` fires and Pro already answers.
	 *
	 * Skipping the second question is why gating a space protected almost nothing.
	 * `FeedService` asked it, so the space FEED was gated; this method did not, and
	 * eleven other surfaces resolve through here — pinned posts, sub-spaces, the
	 * roster, single posts fetched by id, media albums, the sidebar. On an OPEN
	 * space carrying `required_ability`, a member without the plan (and a logged-out
	 * visitor) got `true` from every one of them. Reproduced on the site: for a
	 * free-plan member the feed gate answered false while this answered true.
	 *
	 * Asking through the filter rather than reading `required_ability` here is
	 * deliberate. Free has no way to evaluate an ability, the rule lives in Pro's
	 * `GatedSpacesIntegration`, and duplicating it would put two answers to one
	 * question in two plugins — which is exactly how the join gate and the read
	 * gate came apart in the first place.
	 *
	 * The filter can only NARROW: a type-based `false` is passed in as `false` and
	 * Pro honours it, so this never widens access.
	 *
	 * @param array<string, mixed>|null $space     Hydrated space row (SpaceService::get()), or null.
	 * @param int                       $viewer_id Viewer user ID (0 = logged out).
	 * @return bool True when the viewer may see the space's content.
	 */
	public static function can_view_content( ?array $space, int $viewer_id ): bool {
		if ( null === $space ) {
			return false;
		}

		$can = ! SpaceTypeRegistry::instance()->content_requires_membership( self::type( $space ) )
			|| self::is_privileged( $space, $viewer_id );

		// Short-circuit on a type-based denial, so the filter is only ever asked to
		// NARROW. Passing a false through and trusting every listener to return it
		// unchanged would make this seam a way into private spaces for any plugin
		// on the site — a bigger hole than the one it was added to close. Pro's own
		// gate honours an incoming false, but the guarantee has to live here, not
		// in the good manners of the listener.
		if ( ! $can ) {
			return false;
		}

		/**
		 * Filter whether this viewer may see the space's content.
		 *
		 * Documented on `FeedService::space_feed()`, which fires the same filter for
		 * the space feed. Pro answers false when the space carries a
		 * `required_ability` the viewer does not hold.
		 *
		 * @since 1.1.6
		 *
		 * Only reached when the space's type already allows the read, so a listener
		 * can refuse but cannot grant.
		 *
		 * @param bool $can       Always true here; the type-based denial returns above.
		 * @param int  $space_id  Space being read.
		 * @param int  $viewer_id Viewer, 0 for logged out.
		 */
		return (bool) apply_filters(
			'buddynext_can_view_space_content',
			true,
			(int) ( $space['id'] ?? 0 ),
			$viewer_id
		);
	}

	/**
	 * Whether the viewer counts as a MEMBER of the space, for a feature that is members-only.
	 *
	 * Not the same as can_view_content(): an open space shows its content to everyone, so "can see inside"
	 * would make every signed-in visitor a member. A member here is signed in and is the space's owner or a
	 * site admin (always), or otherwise:
	 *  - on a space that carries a plan gate while Pro is answering it: whoever passes that gate NOW, which
	 *    is a holder of the plan (joined or not) and never a member whose plan lapsed, the same live rule the
	 *    space's own posts, roster and leaderboard follow;
	 *  - on any other space: an active member (which covers moderators).
	 *
	 * Pro stays the only place that evaluates a plan: the gate is asked through can_view_content(), and when
	 * no plan evaluator is registered (Pro absent) a gated space falls back to its roster.
	 *
	 * @since 1.3.0
	 *
	 * @param array<string, mixed>|null $space     Hydrated space row (SpaceService::get()), or null.
	 * @param int                       $viewer_id Viewer user ID (0 = logged out).
	 * @return bool
	 */
	public static function has_member_access( ?array $space, int $viewer_id ): bool {
		if ( null === $space || $viewer_id <= 0 ) {
			return false;
		}
		if ( (int) ( $space['owner_id'] ?? 0 ) === $viewer_id || self::is_site_admin( $viewer_id ) ) {
			return true;
		}
		if ( '' !== (string) ( $space['required_ability'] ?? '' ) && has_filter( 'buddynext_can_view_space_content' ) ) {
			return self::can_view_content( $space, $viewer_id );
		}
		return ( new SpaceMemberService() )->is_member( (int) ( $space['id'] ?? 0 ), $viewer_id );
	}

	/**
	 * Whether the viewer is one of the people who may see inside the space:
	 * the owner, an active member (which covers moderators), or a site admin.
	 *
	 * The owner is checked off the denormalised bn_spaces.owner_id column as well
	 * as the membership table, so a space whose owner row is missing (repairable
	 * via `wp buddynext repair-space-owners`) never locks its own owner out.
	 *
	 * @param array<string, mixed> $space     Hydrated space row.
	 * @param int                  $viewer_id Viewer user ID (0 = logged out).
	 * @return bool True when the viewer is the owner, an active member, or a site admin.
	 */
	private static function is_privileged( array $space, int $viewer_id ): bool {
		if ( $viewer_id <= 0 ) {
			return false;
		}

		if ( (int) ( $space['owner_id'] ?? 0 ) === $viewer_id ) {
			return true;
		}

		if ( self::is_site_admin( $viewer_id ) ) {
			return true;
		}

		// Indexed, object-cached single-row lookup — safe on a 100k-member space.
		return ( new SpaceMemberService() )->is_member( (int) ( $space['id'] ?? 0 ), $viewer_id );
	}

	/**
	 * SQL subquery of the Space ids whose posts anyone may read: open Spaces that carry no plan or
	 * ability gate.
	 *
	 * The site feed, Explore and the hashtag feeds all show an open Space's posts to everyone. A
	 * Space gated by a plan (its required_ability, kept in step with the plan rows by Pro) is
	 * members-only in practice, so its posts are left out here; a member who joined it still sees
	 * them through the joined-Spaces branch of the feed.
	 *
	 * @since 1.3.0
	 *
	 * @return string A subquery selecting `id`, ready to put inside `space_id IN ( ... )`.
	 */
	public static function public_open_spaces_sql(): string {
		global $wpdb;

		return "SELECT id FROM {$wpdb->prefix}bn_spaces WHERE " . SpaceTypeRegistry::instance()->public_sql() . " AND ( required_ability IS NULL OR required_ability = '' )";
	}

	/**
	 * Per-request memo of viewer_hidden_space_ids(), keyed by viewer.
	 *
	 * @var array<int, int[]>
	 */
	private static array $hidden_memo = array();

	/**
	 * Spaces a viewer belongs to but may not read posts from in feeds (for example a
	 * plan-gated Space whose plan lapsed). Pro fills it; Free hides nothing.
	 *
	 * @param int $user_id Viewer.
	 * @return int[]
	 */
	public static function viewer_hidden_space_ids( int $user_id ): array {
		if ( $user_id <= 0 ) {
			return array();
		}
		if ( ! isset( self::$hidden_memo[ $user_id ] ) ) {
			/**
			 * Filter the Spaces left out of one viewer's feeds although they are a member.
			 *
			 * Pro adds the plan-gated Spaces the viewer joined but is no longer entitled to.
			 * Applied by every feed read path (home, profile, hashtag, announcements) through
			 * SpaceVisibility::member_spaces_sql(). Only add ids; keep the answer cheap.
			 *
			 * @since 1.3.0
			 *
			 * @param int[] $space_ids Space ids to hide (default: none).
			 * @param int   $user_id   The viewer.
			 */
			$ids                           = apply_filters( 'buddynext_feed_hidden_space_ids', array(), $user_id );
			self::$hidden_memo[ $user_id ] = array_values( array_unique( array_filter( array_map( 'absint', (array) $ids ) ) ) );
		}
		return self::$hidden_memo[ $user_id ];
	}

	/**
	 * Subquery of the Spaces whose posts a viewer reads as a member, for `space_id IN ( ... )`.
	 *
	 * The one membership rule for feed reads: active membership, minus the Spaces
	 * viewer_hidden_space_ids() hides. Carries ONE %d placeholder: bind the viewer id.
	 *
	 * @param int $viewer_id Viewer (the hidden list is resolved for them now).
	 * @return string
	 */
	public static function member_spaces_sql( int $viewer_id ): string {
		global $wpdb;
		$hidden = self::viewer_hidden_space_ids( $viewer_id );
		return "SELECT space_id FROM {$wpdb->prefix}bn_space_members WHERE user_id = %d AND status = 'active'"
			. ( array() === $hidden ? '' : ' AND space_id NOT IN ( ' . implode( ',', $hidden ) . ' )' );
	}

	/**
	 * Read a space row's type slug, defaulting to the most restrictive-safe 'open'
	 * fallback the registry itself uses for unknown slugs.
	 *
	 * @param array<string, mixed> $space Hydrated space row.
	 * @return string Type slug.
	 */
	private static function type( array $space ): string {
		return (string) ( $space['type'] ?? 'open' );
	}

	/**
	 * Whether the viewer administers the whole site: the one site-owner boundary this class draws, kept in a single place.
	 *
	 * @param int $viewer_id Viewer user ID.
	 * @return bool
	 */
	public static function is_site_admin( int $viewer_id ): bool {
		return user_can( $viewer_id, 'manage_options' );
	}
}
