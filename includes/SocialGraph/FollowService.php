<?php // phpcs:disable WordPress.Files.FileName.NotHyphenatedLowercase,WordPress.Files.FileName.InvalidClassFileName -- PSR-4 naming used throughout this plugin.
/**
 * Follow relationship service.
 *
 * Manages one-directional follow relationships between users. All reads are
 * cache-backed (group: buddynext_follows, TTL: 10 min); writes invalidate
 * the relevant cache keys. The buddynext_user_followed action is only fired
 * when a new row is inserted (not on duplicate follows).
 *
 * @package BuddyNext\SocialGraph
 */

declare( strict_types=1 );

namespace BuddyNext\SocialGraph;

use BuddyNext\Core\CacheService;
use WP_Error;

/**
 * Handles follow, unfollow, and follow-graph queries.
 */
class FollowService {

	/**
	 * Cache group for all follow data.
	 */
	private const CACHE_GROUP = 'buddynext_follows';

	/**
	 * Ceiling on a whole-relation list read (followers() / following()).
	 *
	 * Not a product limit — a memory guard. The paged reads are the correct answer for anything
	 * user-facing. Filterable via `buddynext_relation_list_cap`.
	 */
	private const RELATION_LIST_CAP = 5000;

	/**
	 * Cache TTL in seconds (10 minutes).
	 */
	private const CACHE_TTL = 600;

	/**
	 * User_meta key holding the per-user "private account" toggle. When set
	 * to a truthy value, follow attempts land as `pending` and must be
	 * approved by the owner before the follower sees protected content.
	 */
	public const PRIVATE_META = 'bn_account_private';

	/**
	 * User_meta key holding a member's "Not now" choices on who-to-follow: a map of
	 * user id => UTC time it was dismissed, the newest DISMISS_CAP kept. Private to
	 * the member; the dismissed person is never told.
	 */
	public const DISMISSED_META = 'bn_follow_suggestions_dismissed';

	/**
	 * Most dismissals kept per member (the newest), so the stored value stays small.
	 */
	public const DISMISS_CAP = 500;

	/**
	 * Fewer candidates than this left means the rail has run dry for now.
	 */
	public const EXHAUSTED_BELOW = 3;

	/**
	 * Cache group for the ranked follow-suggestion candidate lists (separate
	 * from the relationship cache so a version-salt bust never touches the
	 * hot follow lookups).
	 */
	private const SUGGEST_CACHE_GROUP = 'buddynext_follow_suggestions';

	/**
	 * Suggestion cache TTL in seconds (5 minutes) — backstop behind the
	 * explicit busts on follow/unfollow and interest edits.
	 */
	private const SUGGEST_CACHE_TTL = 300;

	/**
	 * Bound on the friends-of-friends candidate query.
	 */
	private const FOF_LIMIT = 200;

	/**
	 * Bound on the interest-overlap candidate query.
	 */
	private const INTEREST_LIMIT = 50;

	/**
	 * Cap on the viewer's picks used for matching (their rarest N).
	 */
	private const INTEREST_PICK_CAP = 10;

	/**
	 * Minimum absolute member count before the selectivity ceiling can
	 * exclude a category — keeps small communities (where 10% of members is
	 * a handful) from losing the interest signal entirely.
	 */
	private const INTEREST_CEILING_FLOOR = 20;

	/**
	 * Ranking weight for a friend-of-friend hit (social proof stays king,
	 * matching the space engine's weighting).
	 */
	private const W_FOF = 3;

	/**
	 * Ranking weight per shared interest category.
	 */
	private const W_INTEREST = 2;

	/**
	 * Return true when the target user has marked their account private.
	 *
	 * @param int $user_id Target user.
	 * @return bool
	 */
	public function is_private_account( int $user_id ): bool {
		return (bool) get_user_meta( $user_id, self::PRIVATE_META, true );
	}

	/**
	 * Follow a user.
	 *
	 * A duplicate follow is silently ignored (INSERT IGNORE). When the
	 * target account is private the row is stored with status='pending'
	 * and the buddynext_follow_requested action fires instead of
	 * buddynext_user_followed — the relationship doesn't count as
	 * "following" until the owner approves it.
	 *
	 * @param int         $follower_id  ID of the user doing the following.
	 * @param int         $following_id ID of the user being followed.
	 * @param string|null $created_at   Optional backdated UTC timestamp (importer
	 *                                  seam — see Core\Backdate). When null the
	 *                                  column default applies, as before.
	 * @return true|WP_Error True on success; WP_Error on self-follow attempt.
	 */
	public function follow( int $follower_id, int $following_id, ?string $created_at = null ): bool|WP_Error {
		if ( $follower_id === $following_id ) {
			return new WP_Error(
				'cannot_follow_self',
				__( 'You cannot follow yourself.', 'buddynext' )
			);
		}

		$unreachable = \BuddyNext\Profile\AccountDeletionService::unreachable( $following_id, $follower_id );
		if ( $unreachable ) {
			return $unreachable;
		}

		// Honour the target's who_can_follow preference (and block) via the
		// canonical privacy gate — previously this preference was never consulted.
		$privacy = function_exists( 'buddynext_service' ) ? buddynext_service( 'privacy' ) : null;
		if ( $privacy && method_exists( $privacy, 'can_follow' ) && ! $privacy->can_follow( $follower_id, $following_id ) ) {
			$error = new WP_Error(
				'follow_not_allowed',
				__( 'This member does not allow follows from you.', 'buddynext' ),
				array( 'status' => 403 )
			);

			/**
			 * Filter the WP_Error returned when a follow or connection request is denied.
			 *
			 * Free's default message attributes the refusal to the TARGET's privacy
			 * preference, which is the only reason Free itself can deny for. A listener
			 * that denies for a different reason must be able to say so — Pro gates both
			 * actions on the `social.follow_connect` plan entitlement, and leaving the
			 * default message would tell a member their plan blocked them that the other
			 * person had rejected them. That is a worse failure than a plain refusal.
			 *
			 * Listeners MUST return a WP_Error.
			 *
			 * @since 1.0.8
			 *
			 * @param WP_Error $error     The denial error.
			 * @param string   $action    'follow' or 'connect'.
			 * @param int      $actor_id  The member attempting the action.
			 * @param int      $target_id The member on the receiving end.
			 */
			return apply_filters( 'buddynext_social_denied_error', $error, 'follow', $follower_id, $following_id );
		}

		// Service-layer block guard for direct callers (the controller checks
		// earlier with a friendlier 403). Use the shared, per-request-memoised
		// BlockService check rather than a standalone raw query, so the earlier
		// controller call makes this effectively free.
		$blocks = function_exists( 'buddynext_service' ) ? buddynext_service( 'blocks' ) : null;
		if ( $blocks && method_exists( $blocks, 'is_blocking_either' )
			&& $blocks->is_blocking_either( $follower_id, $following_id ) ) {
			return new WP_Error(
				'blocked',
				__( 'You cannot follow a blocked member.', 'buddynext' )
			);
		}

		// Follow cap. Bounds a member's following set so the home-feed
		// "people I follow" subquery (FeedService) can never degrade for someone
		// following tens of thousands of accounts. 5,000 matches the mainstream
		// social norm (Facebook/X/LinkedIn sit in this range); filterable per
		// site, and 0 disables the cap. The count is the cached approved-following
		// total, so this guard is effectively free. Skipped when re-following an
		// already-followed account (INSERT IGNORE is a no-op there anyway).
		$cap = (int) apply_filters( 'buddynext_max_following', 5000, $follower_id );
		if ( $cap > 0
			&& ! $this->is_following( $follower_id, $following_id )
			&& $this->following_count( $follower_id ) >= $cap ) {
			return new WP_Error(
				'follow_limit_reached',
				sprintf(
					/* translators: %s: maximum number of accounts a member may follow. */
					__( 'You can follow up to %s accounts. Unfollow someone to follow more.', 'buddynext' ),
					number_format_i18n( $cap )
				),
				array( 'status' => 422 )
			);
		}

		global $wpdb;

		$status = $this->is_private_account( $following_id ) ? 'pending' : 'approved';

		// Importer seam: a supplied backdate wins; otherwise stamp UTC now (the
		// column DEFAULT would use the DB server's local clock).
		if ( null !== $created_at && '' !== $created_at ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->query(
				$wpdb->prepare(
					"INSERT IGNORE INTO {$wpdb->prefix}bn_follows (follower_id, following_id, status, created_at)
					 VALUES (%d, %d, %s, %s)",
					$follower_id,
					$following_id,
					$status,
					\BuddyNext\Core\Backdate::resolve( $created_at )
				)
			);
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->query(
				$wpdb->prepare(
					"INSERT IGNORE INTO {$wpdb->prefix}bn_follows (follower_id, following_id, status, created_at)
					 VALUES (%d, %d, %s, UTC_TIMESTAMP())",
					$follower_id,
					$following_id,
					$status
				)
			);
		}
		$inserted = $wpdb->rows_affected > 0;

		$this->invalidate_follow_cache( $follower_id, $following_id );

		if ( $inserted && 'pending' === $status ) {
			/**
			 * Fires when a follow request lands on a private account.
			 *
			 * @param int $follower_id  Requester.
			 * @param int $following_id Owner whose approval is required.
			 */
			do_action( 'buddynext_follow_requested', $follower_id, $following_id );

			return true;
		}

		if ( $inserted ) {
			// Maintain the denormalised follow counters in O(1) — this branch is
			// reached only for a NEW approved edge (the pending path returned above).
			$counters = buddynext_service( 'counters' );
			$counters->adjust_user_counter( $following_id, 'bn_follower_count', 1 );
			$counters->adjust_user_counter( $follower_id, 'bn_following_count', 1 );

			// Re-bust AFTER the counters are written — the bust above ran before them,
			// so a racing reader could have re-cached the pre-increment count.
			$this->invalidate_follow_counts( $follower_id, $following_id );

			/**
			 * Fires after a new follow relationship is created.
			 *
			 * @param int $follower_id  ID of the follower.
			 * @param int $following_id ID of the user being followed.
			 */
			do_action( 'buddynext_user_followed', $follower_id, $following_id );

			/**
			 * Fires from the followee's perspective when they gain a follower.
			 *
			 * Mirror of `buddynext_user_followed` with the argument order
			 * flipped so gamification plugins can award the recipient
			 * (followee) without swapping parameters.
			 *
			 * @param int $followee_id ID of the user being followed (recipient).
			 * @param int $follower_id ID of the new follower (actor).
			 */
			do_action( 'buddynext_follower_gained', $following_id, $follower_id );

			$this->fire_first_follow( $follower_id, $following_id );
		}

		return true;
	}

	/**
	 * Fire the first-follow hook when this approved edge is the follower's only one.
	 *
	 * An edge becomes approved in follow() or, for a private account, when the owner
	 * approves the request. Without the second, a first follow that waited for
	 * approval never fired, and a later follow could not either.
	 *
	 * @param int $follower_id  The user who follows.
	 * @param int $following_id The user being followed.
	 * @return void
	 */
	private function fire_first_follow( int $follower_id, int $following_id ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$follow_count = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->prefix}bn_follows
				 WHERE follower_id = %d AND status = 'approved'",
				$follower_id
			)
		);

		if ( 1 === $follow_count ) {
			/**
			 * Fires the first time a user follows anyone.
			 *
			 * Distinct lifecycle event used by onboarding flows (welcome
			 * drips, "you've started exploring" milestones). Fires
			 * on the row that brings their follow count to 1.
			 *
			 * @param int $follower_id  The user whose first follow this is.
			 * @param int $following_id The user being followed.
			 */
			do_action( 'buddynext_user_followed_first_time', $follower_id, $following_id );
		}
	}

	/**
	 * Remove a follow relationship.
	 *
	 * @param int $follower_id  ID of the user doing the unfollowing.
	 * @param int $following_id ID of the user being unfollowed.
	 * @return bool True when a row was deleted, false if no relationship existed.
	 */
	public function unfollow( int $follower_id, int $following_id ): bool {
		global $wpdb;

		// Capture the edge's status before deleting: only an APPROVED follow was ever
		// counted, so only an approved one decrements the denormalised counters — a
		// withdrawn pending request must leave the displayed counts untouched.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$was_approved = 'approved' === (string) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT status FROM {$wpdb->prefix}bn_follows WHERE follower_id = %d AND following_id = %d",
				$follower_id,
				$following_id
			)
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->delete(
			$wpdb->prefix . 'bn_follows',
			array(
				'follower_id'  => $follower_id,
				'following_id' => $following_id,
			),
			array( '%d', '%d' )
		);

		$deleted = $wpdb->rows_affected > 0;

		if ( $deleted ) {
			// Only invalidate caches + fire the hook when a row actually went
			// away. A no-op unfollow (e.g. the double unfollow BlockService runs
			// during block cleanup) must not evict still-valid follower/following
			// counts. Mirrors the approve/reject_follow_request pattern below.
			$this->invalidate_follow_cache( $follower_id, $following_id );

			// Decrement the denormalised counters only for an approved edge.
			if ( $was_approved ) {
				$counters = buddynext_service( 'counters' );
				$counters->adjust_user_counter( $following_id, 'bn_follower_count', -1 );
				$counters->adjust_user_counter( $follower_id, 'bn_following_count', -1 );

				// Re-bust AFTER the counters are written — see invalidate_follow_counts().
				$this->invalidate_follow_counts( $follower_id, $following_id );
			}

			/**
			 * Fires after a follow relationship is removed.
			 *
			 * Only fires when a row was actually deleted, so listeners
			 * (notifications, webhooks, email) never run for a no-op unfollow.
			 *
			 * @param int $follower_id  ID of the unfollowing user.
			 * @param int $following_id ID of the user being unfollowed.
			 */
			do_action( 'buddynext_user_unfollowed', $follower_id, $following_id );
		}

		return $deleted;
	}

	/**
	 * Check whether one user follows another.
	 *
	 * @param int $follower_id  ID of the potential follower.
	 * @param int $following_id ID of the potential followee.
	 * @return bool
	 */
	public function is_following( int $follower_id, int $following_id ): bool {
		global $wpdb;

		$cache_key = "is_following_{$follower_id}_{$following_id}";
		$cached    = wp_cache_get( $cache_key, self::CACHE_GROUP );

		if ( false !== $cached ) {
			return (bool) $cached;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$exists = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*)
				 FROM {$wpdb->prefix}bn_follows
				 WHERE follower_id = %d AND following_id = %d AND status = 'approved'",
				$follower_id,
				$following_id
			)
		);

		wp_cache_set( $cache_key, $exists, self::CACHE_GROUP, self::CACHE_TTL );

		return $exists > 0;
	}

	/**
	 * Resolve approved follow-state for a viewer against many targets at once.
	 *
	 * Batches what a per-row is_following() loop would otherwise run, so callers
	 * rendering a list (search results, member grids) avoid an N+1 of follow
	 * lookups. Returns a map keyed by target user ID with bool values; targets
	 * the viewer does not follow are present with `false`.
	 *
	 * @param int   $follower_id Viewer doing the following.
	 * @param int[] $target_ids  Target user IDs to test.
	 * @return array<int,bool> Map of target_id => is the viewer following them.
	 */
	public function following_map( int $follower_id, array $target_ids ): array {
		$follower_id = absint( $follower_id );
		$target_ids  = array_values( array_unique( array_filter( array_map( 'absint', $target_ids ) ) ) );

		$map = array();
		foreach ( $target_ids as $tid ) {
			$map[ $tid ] = false;
		}

		if ( $follower_id <= 0 || empty( $target_ids ) ) {
			return $map;
		}

		global $wpdb;

		$placeholders = implode( ', ', array_fill( 0, count( $target_ids ), '%d' ) );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $placeholders is a generated %d list; $follower_id plus the spread $target_ids bind each placeholder.
		$rows = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT following_id
				 FROM {$wpdb->prefix}bn_follows
				 WHERE follower_id = %d
				   AND status = 'approved'
				   AND following_id IN ( {$placeholders} )",
				$follower_id,
				...$target_ids
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

		foreach ( (array) $rows as $tid ) {
			$map[ (int) $tid ] = true;
		}

		// Prime the per-pair keys the single-pair lookup reads, so each card's
		// check after this is a cache hit, not a query.
		foreach ( $map as $tid => $hit ) {
			wp_cache_set( "is_following_{$follower_id}_{$tid}", $hit ? 1 : 0, self::CACHE_GROUP, self::CACHE_TTL );
		}
		return $map;
	}

	/**
	 * Resolve PENDING follow-request state for a viewer against many targets.
	 *
	 * The batched twin of has_pending_request(), and the missing half of
	 * following_map(): a list renderer could already batch "am I following
	 * them?" but still had to ask "did I request?" one row at a time, so the
	 * N+1 only ever halved. Same shape and same contract as following_map() -
	 * every requested target is present, non-pending ones as `false`.
	 *
	 * @param int   $follower_id Viewer who may have requested.
	 * @param int[] $target_ids  Target user IDs to test.
	 * @return array<int,bool> Map of target_id => does the viewer have a pending request.
	 */
	public function pending_map( int $follower_id, array $target_ids ): array {
		$follower_id = absint( $follower_id );
		$target_ids  = array_values( array_unique( array_filter( array_map( 'absint', $target_ids ) ) ) );

		$map = array();
		foreach ( $target_ids as $tid ) {
			$map[ $tid ] = false;
		}

		if ( $follower_id <= 0 || empty( $target_ids ) ) {
			return $map;
		}

		global $wpdb;

		$placeholders = implode( ', ', array_fill( 0, count( $target_ids ), '%d' ) );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $placeholders is a generated %d list; $follower_id plus the spread $target_ids bind each placeholder.
		$rows = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT following_id
				 FROM {$wpdb->prefix}bn_follows
				 WHERE follower_id = %d
				   AND status = 'pending'
				   AND following_id IN ( {$placeholders} )",
				$follower_id,
				...$target_ids
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

		foreach ( (array) $rows as $tid ) {
			$map[ (int) $tid ] = true;
		}

		// Prime the per-pair keys the single-pair lookup reads, so each card's
		// check after this is a cache hit, not a query.
		foreach ( $map as $tid => $hit ) {
			wp_cache_set( "pending_{$follower_id}_{$tid}", $hit ? 1 : 0, self::CACHE_GROUP, self::CACHE_TTL );
		}
		return $map;
	}

	/**
	 * Return true when the follower has a pending request to the target.
	 *
	 * @param int $follower_id Requester.
	 * @param int $following_id Target.
	 * @return bool
	 */
	public function has_pending_request( int $follower_id, int $following_id ): bool {
		// follow-button.php calls this for each distinct user across the feed and
		// sidebar. Cached per directed pair in the request cache (pending_map() primes
		// a whole page; invalidate_follow_cache() clears it on every follow change).
		$cache_key = "pending_{$follower_id}_{$following_id}";
		$cached    = wp_cache_get( $cache_key, self::CACHE_GROUP );
		if ( false !== $cached ) {
			return (bool) $cached;
		}

		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$pending = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT 1
				 FROM {$wpdb->prefix}bn_follows
				 WHERE follower_id = %d AND following_id = %d AND status = 'pending'
				 LIMIT 1",
				$follower_id,
				$following_id
			)
		);
		wp_cache_set( $cache_key, $pending, self::CACHE_GROUP, self::CACHE_TTL );

		return $pending > 0;
	}

	/**
	 * Return the list of user IDs who follow the given user.
	 *
	 * Only includes approved relationships — pending follow requests are
	 * excluded so callers (feed audience, follower counts, etc.) never
	 * see an unapproved follower as a follower.
	 *
	 * @param int $user_id User being followed.
	 * @return int[]
	 */
	public function followers( int $user_id ): array {
		global $wpdb;

		$cache_key = "followers_{$user_id}";
		$cached    = wp_cache_get( $cache_key, self::CACHE_GROUP );

		if ( false !== $cached ) {
			$result = (array) $cached;
		} else {
			$cap = $this->relation_list_cap( 'followers', $user_id );

			// Ask for one more than we can keep, so an overflow is detectable rather than assumed.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$rows = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT follower_id
					 FROM {$wpdb->prefix}bn_follows
					 WHERE following_id = %d AND status = 'approved'
					 ORDER BY created_at DESC
					 LIMIT %d",
					$user_id,
					$cap + 1
				)
			);

			$result = $this->cap_relation_list( array_map( 'intval', (array) $rows ), $cap, __METHOD__, 'paged_followers()' );

			wp_cache_set( $cache_key, $result, self::CACHE_GROUP, self::CACHE_TTL );
		}

		/**
		 * Filter the follower id list for a user.
		 *
		 * @param int[] $result  Follower user IDs (approved follows), newest first.
		 * @param int   $user_id The user whose followers these are.
		 */
		return (array) apply_filters( 'buddynext_followers', $result, $user_id );
	}

	/**
	 * Return the list of user IDs that the given user follows.
	 *
	 * @param int $user_id The following user.
	 * @return int[]
	 */
	public function following( int $user_id ): array {
		global $wpdb;

		$cache_key = "following_{$user_id}";
		$cached    = wp_cache_get( $cache_key, self::CACHE_GROUP );

		if ( false !== $cached ) {
			$result = (array) $cached;
		} else {
			$cap = $this->relation_list_cap( 'following', $user_id );

			// Ask for one more than we can keep, so an overflow is detectable rather than assumed.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$rows = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT following_id
					 FROM {$wpdb->prefix}bn_follows
					 WHERE follower_id = %d AND status = 'approved'
					 ORDER BY created_at DESC
					 LIMIT %d",
					$user_id,
					$cap + 1
				)
			);

			$result = $this->cap_relation_list( array_map( 'intval', (array) $rows ), $cap, __METHOD__, 'paged_following()' );

			wp_cache_set( $cache_key, $result, self::CACHE_GROUP, self::CACHE_TTL );
		}

		/**
		 * Filter the following id list for a user.
		 *
		 * @param int[] $result  User IDs the user follows (approved), newest first.
		 * @param int   $user_id The follower.
		 */
		return (array) apply_filters( 'buddynext_following', $result, $user_id );
	}

	/**
	 * Return the total number of followers for a user.
	 *
	 * @param int $user_id The user being followed.
	 * @return int
	 */
	public function follower_count( int $user_id ): int {
		$cache_key = "follower_count_{$user_id}";
		$cached    = wp_cache_get( $cache_key, self::CACHE_GROUP );

		if ( false !== $cached ) {
			return (int) $cached;
		}

		// Read the denormalised counter (O(1)) rather than COUNT(*)-ing bn_follows on
		// every cache-cold call (P-A: counts must hold up cache-cold). A missing key —
		// first read, or a member who followed before this counter shipped — lazy
		// recounts so the store self-heals; the write paths keep it current after.
		$meta = get_user_meta( $user_id, 'bn_follower_count', true );
		if ( '' === $meta ) {
			buddynext_service( 'counters' )->recount_follow_counts( $user_id );
			$meta = get_user_meta( $user_id, 'bn_follower_count', true );
		}
		$count = (int) $meta;

		wp_cache_set( $cache_key, $count, self::CACHE_GROUP, self::CACHE_TTL );

		return $count;
	}

	/**
	 * Return the total number of users the given user follows.
	 *
	 * @param int $user_id The following user.
	 * @return int
	 */
	public function following_count( int $user_id ): int {
		$cache_key = "following_count_{$user_id}";
		$cached    = wp_cache_get( $cache_key, self::CACHE_GROUP );

		if ( false !== $cached ) {
			return (int) $cached;
		}

		// Denormalised counter read with lazy-recount self-heal — see follower_count().
		$meta = get_user_meta( $user_id, 'bn_following_count', true );
		if ( '' === $meta ) {
			buddynext_service( 'counters' )->recount_follow_counts( $user_id );
			$meta = get_user_meta( $user_id, 'bn_following_count', true );
		}
		$count = (int) $meta;

		wp_cache_set( $cache_key, $count, self::CACHE_GROUP, self::CACHE_TTL );

		return $count;
	}

	/**
	 * Return the paginated list of user IDs who follow the given user.
	 *
	 * Spec-named alias for followers(). Supports optional pagination/limit args:
	 *   'per_page' (int, default 20) — number of IDs to return.
	 *   'page'     (int, default 1)  — 1-based page offset.
	 *
	 * @param int   $user_id User being followed.
	 * @param array $args    Optional query args (per_page, page).
	 * @return int[]
	 */
	public function get_followers( int $user_id, array $args = array() ): array {
		$per_page = isset( $args['per_page'] ) ? max( 1, (int) $args['per_page'] ) : 20;
		$page     = isset( $args['page'] ) ? max( 1, (int) $args['page'] ) : 1;

		// Page IN SQL. This used to call followers(), which materialises EVERY approved
		// follower row, and then array_slice() twenty of them out in PHP. On a popular
		// account that is a full index scan of 100k+ rows to render one page — and it
		// ran on every view of the followers tab.
		return $this->paged_followers( $user_id, $per_page, ( $page - 1 ) * $per_page );
	}

	/**
	 * One page of a user's followers, newest first, paged IN SQL.
	 *
	 * LIMIT/OFFSET against the (following_id, status, created_at) index, so the rows
	 * examined are bounded by the page — not by how popular the account is. The index
	 * already existed; nothing was using it for this read.
	 *
	 * @param int $user_id  The user being followed.
	 * @param int $per_page Rows to return.
	 * @param int $offset   Rows to skip.
	 * @return int[] Follower user IDs, newest first.
	 */
	public function paged_followers( int $user_id, int $per_page, int $offset = 0 ): array {
		global $wpdb;

		$user_id  = absint( $user_id );
		$per_page = max( 1, min( 100, $per_page ) );
		$offset   = max( 0, $offset );

		if ( $user_id <= 0 ) {
			return array();
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT follower_id
				 FROM {$wpdb->prefix}bn_follows
				 WHERE following_id = %d AND status = 'approved'
				 ORDER BY created_at DESC, follower_id DESC
				 LIMIT %d OFFSET %d",
				$user_id,
				$per_page,
				$offset
			)
		);

		return array_map( 'intval', (array) $rows );
	}

	/**
	 * The ceiling on a "give me every relation" read.
	 *
	 * `followers()` and `following()` return the whole list. `following()` is soft-bounded by the
	 * WRITE cap (`buddynext_max_following`, default 5,000) — but that cap is filterable to 0, i.e.
	 * unlimited, so it is not a ceiling on the READ.
	 *
	 * `followers()` has no write cap and cannot have one: **you do not control who follows you**. A
	 * popular account genuinely has 100k+ followers, and this read would have pulled every one of
	 * them into a PHP array.
	 *
	 * @since 1.0.8
	 *
	 * @param string $relation 'followers' or 'following'.
	 * @param int    $user_id  The member whose list it is.
	 * @return int Maximum ids to return.
	 */
	private function relation_list_cap( string $relation, int $user_id ): int {
		/**
		 * Filter the ceiling on a whole-relation list read.
		 *
		 * Raise it only if you know the memory is there. The paged reads
		 * (`paged_followers()` / `paged_following()`) are the correct answer for anything
		 * user-facing.
		 *
		 * @since 1.0.8
		 *
		 * @param int    $cap      Default RELATION_LIST_CAP.
		 * @param string $relation 'followers' or 'following'.
		 * @param int    $user_id  The member whose list it is.
		 */
		$cap = (int) apply_filters( 'buddynext_relation_list_cap', self::RELATION_LIST_CAP, $relation, $user_id );

		return max( 1, $cap );
	}

	/**
	 * Trim a relation list to the ceiling — and say so if it had to.
	 *
	 * A silent cap on a "give me everything" API is the worst outcome: the caller receives a
	 * partial answer and has no way to know it is partial. So when the cap bites we say it, out
	 * loud, and name the paged method that does not have this problem.
	 *
	 * `_doing_it_wrong()` only surfaces under WP_DEBUG, which is exactly right: it is a message for
	 * the developer who called the wrong method, not a runtime error for the member.
	 *
	 * @since 1.0.8
	 *
	 * @param array<int,int> $ids         Rows fetched (cap + 1 of them, if the list overflowed).
	 * @param int            $cap         The ceiling.
	 * @param string         $method      Calling method, for the notice.
	 * @param string         $alternative The paged method to use instead.
	 * @return array<int,int> At most $cap ids.
	 */
	private function cap_relation_list( array $ids, int $cap, string $method, string $alternative ): array {
		if ( count( $ids ) <= $cap ) {
			return $ids;
		}

		_doing_it_wrong(
			esc_html( $method ),
			sprintf(
				/* translators: 1: cap, 2: the paged method to use instead */
				esc_html__( 'This member has more relations than the %1$d-row ceiling, so the list was truncated. Use %2$s for anything user-facing: it pages in SQL and does not load the whole set.', 'buddynext' ),
				(int) $cap,
				esc_html( $alternative )
			),
			'1.0.8'
		);

		return array_slice( $ids, 0, $cap );
	}

	/**
	 * One page of the people a user follows.
	 *
	 * The sibling of `paged_followers()`, and it should have been written at the same time.
	 *
	 * That method carries a comment explaining exactly why loading the whole set and slicing was
	 * wrong ("On a popular account the old form scanned 100k+ rows to build a list it then threw
	 * away") — and three lines below it, the `following` branch of ProfileNav went on doing
	 * precisely that, because there was no paged read to call. The fix was written down next to
	 * the bug and never applied sideways.
	 *
	 * LIMIT/OFFSET against the (follower_id, status, created_at) index, so the rows examined are
	 * bounded by the page rather than by how many people the member follows.
	 *
	 * @since 1.0.8
	 *
	 * @param int $user_id  The user doing the following.
	 * @param int $per_page Rows to return.
	 * @param int $offset   Rows to skip.
	 * @return int[] Followed user IDs, newest first.
	 */
	public function paged_following( int $user_id, int $per_page, int $offset = 0 ): array {
		global $wpdb;

		$user_id  = absint( $user_id );
		$per_page = max( 1, min( 100, $per_page ) );
		$offset   = max( 0, $offset );

		if ( $user_id <= 0 ) {
			return array();
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT following_id
				 FROM {$wpdb->prefix}bn_follows
				 WHERE follower_id = %d AND status = 'approved'
				 ORDER BY created_at DESC, following_id DESC
				 LIMIT %d OFFSET %d",
				$user_id,
				$per_page,
				$offset
			)
		);

		return array_map( 'intval', (array) $rows );
	}

	/**
	 * How many approved followers a user has.
	 *
	 * A COUNT(*) — never count( followers() ), which builds the whole list to measure it.
	 *
	 * Note: this counts follow rows, so a follower the VIEWER has blocked is still in
	 * the total even though they are filtered out of the rendered page. That is the
	 * deliberate trade: the alternative is scanning every follower row on every page
	 * view to make the number agree with a per-viewer filter. Blocks are rare; an
	 * unbounded scan on a 100k-follower account is not.
	 *
	 * @param int $user_id The user being followed.
	 * @return int
	 */
	public function count_followers( int $user_id ): int {
		global $wpdb;

		$user_id = absint( $user_id );
		if ( $user_id <= 0 ) {
			return 0;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->prefix}bn_follows
				 WHERE following_id = %d AND status = 'approved'",
				$user_id
			)
		);
	}

	/**
	 * Return the paginated list of user IDs that the given user follows.
	 *
	 * Supports optional pagination args:
	 *   'per_page' (int, default 20) — number of IDs to return.
	 *   'page'     (int, default 1)  — 1-based page offset.
	 *   'offset'   (int)             — explicit offset, overrides 'page'.
	 *
	 * This used to be `array_slice( $this->following( $user_id ), $offset, $per_page )` — it read
	 * the member's ENTIRE follow set out of the database and threw nearly all of it away. Page 40
	 * of a 5,000-follow list read all 5,000 rows to hand back 20. It now pages in SQL.
	 *
	 * @param int   $user_id The following user.
	 * @param array $args    Optional query args (per_page, page, offset).
	 * @return int[]
	 */
	public function get_following( int $user_id, array $args = array() ): array {
		$per_page = isset( $args['per_page'] ) ? max( 1, (int) $args['per_page'] ) : 20;
		$page     = isset( $args['page'] ) ? max( 1, (int) $args['page'] ) : 1;
		$offset   = isset( $args['offset'] )
			? max( 0, (int) $args['offset'] )
			: ( $page - 1 ) * $per_page;

		return $this->paged_following( $user_id, $per_page, $offset );
	}

	/**
	 * Return ranked follow suggestions.
	 *
	 * Two additive candidate sources, merged and scored in PHP:
	 *   1. Friends-of-friends (weight 3) — users followed by people the viewer
	 *      already follows. Social proof stays king, matching the space
	 *      engine's weighting.
	 *   2. Interest overlap (weight 2 per shared category) — users sharing
	 *      picked space categories with the viewer, via the system 'interests'
	 *      profile field riding the (field_id, value) index on
	 *      bn_profile_values. Blank interests leave the engine exactly as the
	 *      friends-of-friends graph alone (additive signal, never a
	 *      dependency); the interest branch solves the cold start — a new
	 *      member with picks and zero follows no longer gets an empty list.
	 *
	 * The ranked candidate list is cached per viewer (short TTL + explicit
	 * busts on follow/unfollow and interest edits, see InterestListener). The
	 * block filter and the buddynext_follow_suggestions seam run on every
	 * call, outside the cache, so blocks apply instantly and Pro reranking is
	 * never frozen into Free's cache.
	 *
	 * @param int $user_id The user requesting suggestions.
	 * @return int[]
	 */
	public function suggestions( int $user_id ): array {
		$ids = $this->ranked_suggestion_ids( $user_id );

		if ( empty( $ids ) && empty( $this->following( $user_id ) ) ) {
			// True cold start with no signal at all (no follows, no interest
			// matches) — preserve the historical contract: an empty result
			// without firing the rerank seam.
			return array();
		}

		// Never suggest a member hidden from the viewer (PrivacyService read rule:
		// a block either way, a hide-posts suspension or a shadow ban). Applied after
		// the ranked-id cache, so a block made since is honoured at once, in one
		// batch for the whole list. The ranked ids are cached per viewer, and a
		// suspension or shadow ban does not bust that cache, so this re-check stays.
		if ( $ids ) {
			$hidden = array_flip( buddynext_service( 'privacy' )->hidden_member_ids( $user_id, $ids ) );
			if ( $hidden ) {
				$ids = array_values(
					array_filter( $ids, static fn( int $id ): bool => ! isset( $hidden[ $id ] ) )
				);
			}
		}

		// "Not now": the member's own dismissals still inside their window. Outside the
		// ranked-id cache, so a dismissal hides the person at once.
		$dismissed = array_flip( $this->dismissed_ids( $user_id ) );
		if ( $dismissed && $ids ) {
			$ids = array_values(
				array_filter( $ids, static fn( int $id ): bool => ! isset( $dismissed[ $id ] ) )
			);
		}

		/**
		 * Filter the "who to follow" suggestion id list.
		 *
		 * @param int[] $ids     Suggested user IDs (block-filtered), in rank order.
		 * @param int   $user_id The user the suggestions are for.
		 */
		return (array) apply_filters( 'buddynext_follow_suggestions', $ids, $user_id );
	}

	/**
	 * Why each suggested member is suggested: the strongest signal per candidate.
	 *
	 * For a page of suggestions (the displayed sample, not the whole pool), in a fixed
	 * number of queries whatever the page size:
	 *   1. followed_by  - people the viewer follows who follow the candidate (one query
	 *      on the bn_follows primary key). A follow is named or counted only when the
	 *      viewer may see both the friend's and the candidate's follow lists
	 *      (PrivacyService::connections_visible_ids, batched); with none left the
	 *      candidate falls through to a shared space.
	 *   2. shared_space - a space both belong to, the smallest first. Never a secret or
	 *      archived space (two queries: the viewer's spaces, then the candidates in them).
	 * A candidate with neither has no entry. Worked out live, outside the ranked-id
	 * cache, so a block, a privacy change or a leave shows at once.
	 *
	 * @param int   $viewer_id     Viewer.
	 * @param int[] $candidate_ids Suggested member ids (one page).
	 * @return array<int, array{reason: array<string,mixed>, reason_label: string}>
	 */
	public function suggestion_reasons( int $viewer_id, array $candidate_ids ): array {
		$candidates = array_values( array_unique( array_filter( array_map( 'intval', $candidate_ids ) ) ) );
		if ( $viewer_id <= 0 || empty( $candidates ) ) {
			return array();
		}

		global $wpdb;
		$privacy = buddynext_service( 'privacy' );
		$out     = array();
		$cand_ph = implode( ', ', array_fill( 0, count( $candidates ), '%d' ) );

		// 1. Friends of the viewer who follow each candidate (the same bounded follow
		// sample the ranking draws friends-of-friends from).
		$following = array_slice( $this->following( $viewer_id ), 0, self::FOF_LIMIT );
		if ( $following ) {
			$friends_ph = implode( ', ', array_fill( 0, count( $following ), '%d' ) );
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- generated %d lists, every id bound via array_merge().
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT follower_id, following_id FROM {$wpdb->prefix}bn_follows
					 WHERE follower_id IN ({$friends_ph}) AND following_id IN ({$cand_ph}) AND status = 'approved'",
					array_merge( $following, $candidates )
				)
			);
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare

			$by = array();
			foreach ( (array) $rows as $row ) {
				$by[ (int) $row->following_id ][] = (int) $row->follower_id;
			}
			if ( $by ) {
				$friend_ids = array_values( array_unique( array_merge( ...array_values( $by ) ) ) );
				// Only follows the viewer may see are named or counted: the friend's
				// follow list AND the candidate's follower list. One batch for both.
				$visible = array_flip( $privacy->connections_visible_ids( $viewer_id, array_merge( $friend_ids, array_keys( $by ) ) ) );
				cache_users( $friend_ids );
				$rank = array_flip( $following ); // The viewer's own follow order decides who is named.
				foreach ( $by as $cid => $friends ) {
					if ( ! isset( $visible[ $cid ] ) ) {
						continue;
					}
					$friends = array_values(
						array_filter(
							$friends,
							static fn( int $fid ): bool => isset( $visible[ $fid ] ) && false !== get_userdata( $fid )
						)
					);
					if ( ! $friends ) {
						continue; // No visible link: fall through to a shared space.
					}
					usort( $friends, static fn( int $a, int $b ): int => $rank[ $a ] <=> $rank[ $b ] );
					$reason      = array(
						'type'  => 'followed_by',
						'name'  => \BuddyNext\Profile\FieldType::plain_text( (string) get_userdata( $friends[0] )->display_name ),
						'count' => count( $friends ),
					);
					$out[ $cid ] = array(
						'reason'       => $reason,
						'reason_label' => self::reason_label( $reason ),
					);
				}
			}
		}

		// 2. A shared space for the candidates no friend follows.
		$rest = array_values( array_diff( $candidates, array_keys( $out ) ) );
		if ( $rest ) {
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$spaces = array_map(
				'intval',
				(array) $wpdb->get_col(
					$wpdb->prepare(
						"SELECT space_id FROM {$wpdb->prefix}bn_space_members WHERE user_id = %d AND status = 'active' LIMIT %d",
						$viewer_id,
						self::FOF_LIMIT
					)
				)
			);
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			if ( $spaces ) {
				$space_ph = implode( ', ', array_fill( 0, count( $spaces ), '%d' ) );
				$rest_ph  = implode( ', ', array_fill( 0, count( $rest ), '%d' ) );
				$listed   = \BuddyNext\Spaces\SpaceTypeRegistry::instance()->listed_sql( 's.type' );
				$open     = \BuddyNext\Spaces\SpaceService::not_archived_sql( 's' );
				// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- generated %d lists, every id bound via array_merge().
				$rows = $wpdb->get_results(
					$wpdb->prepare(
						"SELECT m.user_id, s.name FROM {$wpdb->prefix}bn_space_members m
						 INNER JOIN {$wpdb->prefix}bn_spaces s ON s.id = m.space_id
						 WHERE m.space_id IN ({$space_ph}) AND m.user_id IN ({$rest_ph}) AND m.status = 'active'
						   AND {$listed} AND {$open}
						 ORDER BY s.member_count ASC, s.id ASC",
						array_merge( $spaces, $rest )
					)
				);
				// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
				foreach ( (array) $rows as $row ) {
					$cid = (int) $row->user_id;
					if ( isset( $out[ $cid ] ) ) {
						continue; // Smallest space first: the most specific thing in common.
					}
					$reason      = array(
						'type'       => 'shared_space',
						'space_name' => (string) $row->name,
					);
					$out[ $cid ] = array(
						'reason'       => $reason,
						'reason_label' => self::reason_label( $reason ),
					);
				}
			}
		}

		return $out;
	}

	/**
	 * The one place a suggestion reason becomes words (web widget and app alike).
	 *
	 * @param array<string,mixed> $reason A reason from suggestion_reasons().
	 * @return string Unescaped label, or '' for an unknown reason.
	 */
	public static function reason_label( array $reason ): string {
		$type = (string) ( $reason['type'] ?? '' );
		if ( 'shared_space' === $type ) {
			/* translators: %s: space name. */
			return sprintf( __( 'In %s with you', 'buddynext' ), (string) ( $reason['space_name'] ?? '' ) );
		}
		if ( 'followed_by' !== $type ) {
			return '';
		}
		$count = max( 1, (int) ( $reason['count'] ?? 1 ) );
		$name  = (string) ( $reason['name'] ?? '' );
		if ( '' === $name ) {
			return '';
		}
		if ( 1 === $count ) {
			/* translators: %s: name of someone the viewer follows. */
			return sprintf( __( 'Followed by %s', 'buddynext' ), $name );
		}
		$others = $count - 1;
		/* translators: 1: name of someone the viewer follows, 2: how many more people the viewer follows. */
		return sprintf( _n( 'Followed by %1$s and %2$d other', 'Followed by %1$s and %2$d others', $others, 'buddynext' ), $name, $others );
	}

	/**
	 * Members this member said "Not now" to whose dismissal is still active.
	 *
	 * A dismissal lasts `buddynext_follow_suggestion_dismiss_days` (default 90; 0 =
	 * forever, for a matching site where Skip is a decision), so a small community
	 * never runs out of people for good.
	 *
	 * @param int $user_id Member.
	 * @return int[]
	 */
	public function dismissed_ids( int $user_id ): array {
		$map = $user_id > 0 ? get_user_meta( $user_id, self::DISMISSED_META, true ) : array();
		if ( ! is_array( $map ) || ! $map ) {
			return array();
		}
		$cutoff = $this->dismiss_cutoff();
		$ids    = array();
		foreach ( $map as $id => $at ) {
			if ( null === $cutoff || (int) $at > $cutoff ) {
				$ids[] = (int) $id;
			}
		}
		return $ids;
	}

	/**
	 * Oldest dismissal time still in force, or null when dismissals never expire.
	 *
	 * @return int|null UTC timestamp.
	 */
	private function dismiss_cutoff(): ?int {
		/**
		 * Filter how many days a "Not now" on who-to-follow lasts.
		 *
		 * @param int $days Days. 0 = forever.
		 */
		$days = max( 0, (int) apply_filters( 'buddynext_follow_suggestion_dismiss_days', 90 ) );
		return 0 === $days ? null : time() - $days * DAY_IN_SECONDS;
	}

	/**
	 * Say "Not now" to a suggestion. Silent: nobody is notified.
	 *
	 * @param int $user_id   The member dismissing.
	 * @param int $target_id The suggested member.
	 * @return true|WP_Error
	 */
	public function dismiss_suggestion( int $user_id, int $target_id ): bool|WP_Error {
		if ( $user_id <= 0 || $target_id === $user_id ) {
			return new WP_Error( 'invalid_target', __( 'You cannot skip yourself.', 'buddynext' ), array( 'status' => 400 ) );
		}
		if ( $target_id <= 0 || ! get_userdata( $target_id ) ) {
			return new WP_Error( 'user_not_found', __( 'Member not found.', 'buddynext' ), array( 'status' => 404 ) );
		}
		$map = get_user_meta( $user_id, self::DISMISSED_META, true );
		$map = is_array( $map ) ? $map : array();
		unset( $map[ $target_id ] ); // Re-dismissing moves it to the newest.
		$map[ $target_id ] = time();
		arsort( $map );
		update_user_meta( $user_id, self::DISMISSED_META, array_slice( $map, 0, self::DISMISS_CAP, true ) );
		$this->after_dismissals_changed( $user_id );
		return true;
	}

	/**
	 * Bring every skipped suggestion back ("Reset skipped suggestions").
	 *
	 * @param int $user_id Member.
	 * @return void
	 */
	public function reset_dismissed( int $user_id ): void {
		if ( $user_id <= 0 ) {
			return;
		}
		delete_user_meta( $user_id, self::DISMISSED_META );
		$this->after_dismissals_changed( $user_id );
	}

	/**
	 * Drop the cached lists a dismissal or reset changes.
	 *
	 * @param int $user_id Member.
	 * @return void
	 */
	private function after_dismissals_changed( int $user_id ): void {
		$this->flush_suggestions_for( $user_id );
		/**
		 * A member's skipped who-to-follow suggestions changed (the sidebar drops its cached pool).
		 *
		 * @param int $user_id Member.
		 */
		do_action( 'buddynext_follow_suggestions_dismissals_changed', $user_id );
	}

	/**
	 * Flush a viewer's cached suggestion candidates.
	 *
	 * Called on the viewer's own follow/unfollow (a just-followed account must
	 * drop out immediately) and by InterestListener on interest edits.
	 *
	 * @param int $user_id Viewer user ID.
	 * @return void
	 */
	public function flush_suggestions_for( int $user_id ): void {
		if ( $user_id <= 0 ) {
			return;
		}
		CacheService::set_last_changed( self::SUGGEST_CACHE_GROUP, 'suggest:' . $user_id );
	}

	/**
	 * Ranked suggestion candidate ids for a viewer, cached per user.
	 *
	 * @param int $user_id Viewer user ID.
	 * @return int[] Candidate user IDs in rank order.
	 */
	private function ranked_suggestion_ids( int $user_id ): array {
		$cache_key = $user_id . ':' . CacheService::last_changed( self::SUGGEST_CACHE_GROUP, 'suggest:' . $user_id );
		$cached    = wp_cache_get( $cache_key, self::SUGGEST_CACHE_GROUP );
		if ( is_array( $cached ) ) {
			return array_map( 'intval', $cached );
		}

		// Bound the friend-of-friend sample: a user following thousands draws
		// candidates from (and excludes) the first 200 follows, so neither the
		// IN-list nor the NOT-IN exclude grows into a multi-thousand-literal query.
		$following = array_slice( $this->following( $user_id ), 0, self::FOF_LIMIT );
		$exclude   = array_merge( $following, array( $user_id ) );

		$scores = array();
		foreach ( $this->fof_candidate_ids( $following, $exclude, $user_id ) as $id ) {
			$scores[ $id ] = self::W_FOF;
		}
		foreach ( $this->interest_overlap_counts( $user_id, $exclude ) as $id => $shared ) {
			$scores[ $id ] = ( $scores[ $id ] ?? 0 ) + ( self::W_INTEREST * $shared );
		}

		// Stable descending sort (PHP 8 sorts are stable): equal-score
		// candidates keep source order, so a friends-of-friends-only result
		// is bit-identical to the pre-ranking engine's output.
		arsort( $scores );
		$ids = array_keys( $scores );

		wp_cache_set( $cache_key, $ids, self::SUGGEST_CACHE_GROUP, self::SUGGEST_CACHE_TTL );

		return $ids;
	}

	/**
	 * Friends-of-friends candidate ids.
	 *
	 * The viewer's own following list comes from the cache-backed following()
	 * (one query, usually cached). The second-degree lookup is then a single
	 * query that scans bn_follows once — `follower_id IN (friends)` minus the
	 * exclusion set — instead of one following() call per friend. This removes
	 * the old N+1 (1 + one query per followed user) while keeping the query to
	 * a single table reference, so it stays clear of MySQL's "Can't reopen
	 * table" restriction on the WP test suite's tables.
	 *
	 * @param int[] $following Viewer's (bounded) followed-user ids.
	 * @param int[] $exclude   Ids to exclude (followed set + self).
	 * @param int   $viewer_id Viewer the suggestions are for.
	 * @return int[]
	 */
	private function fof_candidate_ids( array $following, array $exclude, int $viewer_id ): array {
		if ( empty( $following ) ) {
			return array();
		}

		global $wpdb;
		$table = $wpdb->prefix . 'bn_follows';

		$friends_ph = implode( ', ', array_fill( 0, count( $following ), '%d' ) );
		$exclude_ph = implode( ', ', array_fill( 0, count( $exclude ), '%d' ) );

		// A suggestion is someone the member directory would show: the directory's
		// own rule for this viewer (hidden members, directory opt-out, awaiting
		// approval), so the LIMIT counts only members that can be shown.
		// Private accounts ARE intentionally suggestible: bn_account_private
		// gates activity visibility, not discoverability.
		$moderation_where = 'AND ' . implode( ' AND ', \BuddyNext\Profile\MemberDirectoryService::exclusion_clauses( 'f.following_id', $viewer_id ) );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $friends_ph/$exclude_ph are generated %d lists bound via array_merge(); $moderation_where is a self-built, word-char-sanitised fragment with no placeholders.
		$rows = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT f.following_id
				 FROM {$table} f
				 WHERE f.follower_id IN ({$friends_ph})
				   AND f.status = 'approved'
				   AND f.following_id NOT IN ({$exclude_ph})
				   {$moderation_where}
				 LIMIT %d",
				array_merge( $following, $exclude, array( self::FOF_LIMIT ) )
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare

		return array_map( 'intval', (array) $rows );
	}

	/**
	 * Candidate user id => shared-interest count for the viewer.
	 *
	 * One indexed query on bn_profile_values riding the (field_id, value)
	 * index: range-scans ONLY the rows for the viewer's categories, never all
	 * members. Guards that keep it flat at 100k members:
	 *   - selectivity ceiling: categories held by more than ~10% of members
	 *     are excluded from matching (a category everyone shares carries no
	 *     signal, and it is also the only case that makes the scan expensive);
	 *   - the IN-list is capped at the viewer's ~10 rarest picks;
	 *   - the result is bounded (LIMIT 50) and cached by the caller.
	 *
	 * Returns an empty map when the viewer has no picks, the interests field
	 * is absent, or nothing overlaps — the engine then falls back to the
	 * friends-of-friends signal alone (never a dependency, never a throw).
	 *
	 * @param int   $user_id Viewer user ID.
	 * @param int[] $exclude Ids to exclude (followed set + self).
	 * @return array<int,int> Candidate user id => shared category count.
	 */
	private function interest_overlap_counts( int $user_id, array $exclude ): array {
		$field_id = $this->interests_field_id();
		if ( $field_id <= 0 ) {
			return array();
		}

		global $wpdb;

		// Viewer's own picks — bounded by the pick count, rides the
		// user_field_entry index.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$picks = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT value FROM {$wpdb->prefix}bn_profile_values
				  WHERE user_id = %d AND field_id = %d
				  ORDER BY entry_index ASC",
				$user_id,
				$field_id
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		$picks = array_values( array_unique( array_filter( array_map( 'absint', (array) $picks ) ) ) );
		if ( empty( $picks ) ) {
			return array();
		}

		$stats  = $this->interest_category_stats( $field_id );
		$counts = $stats['counts'];

		/**
		 * Filter the selectivity ceiling fraction for interest matching.
		 *
		 * Categories picked by more than this fraction of members are excluded
		 * from suggestion matching — a near-universal pick carries no signal
		 * and is the only case that makes the overlap scan expensive.
		 *
		 * @param float $fraction Ceiling fraction of total members (default 0.10).
		 * @param int   $user_id  The viewer the suggestions are for.
		 */
		$fraction = (float) apply_filters( 'buddynext_interest_match_ceiling', 0.10, $user_id );
		$fraction = min( 1.0, max( 0.001, $fraction ) );
		$ceiling  = max( self::INTEREST_CEILING_FLOOR, (int) ceil( $stats['total_members'] * $fraction ) );

		$picks = array_values(
			array_filter(
				$picks,
				static fn( int $cat ): bool => ( $counts[ $cat ] ?? 0 ) <= $ceiling
			)
		);
		if ( empty( $picks ) ) {
			return array();
		}

		// Cap the IN-list at the viewer's rarest picks — the rarest categories
		// carry the most signal (TF-IDF logic) and scan the fewest rows.
		if ( count( $picks ) > self::INTEREST_PICK_CAP ) {
			usort(
				$picks,
				static fn( int $a, int $b ): int => ( $counts[ $a ] ?? 0 ) <=> ( $counts[ $b ] ?? 0 )
			);
			$picks = array_slice( $picks, 0, self::INTEREST_PICK_CAP );
		}

		// Category ids are stored as strings in the value column — bind as %s
		// so the comparison stays on the (field_id, value) index.
		$pick_values = array_map( 'strval', $picks );
		$picks_ph    = implode( ', ', array_fill( 0, count( $pick_values ), '%s' ) );
		$exclude_ph  = implode( ', ', array_fill( 0, count( $exclude ), '%d' ) );

		// The member directory's "who may be found" rule, as for friends-of-friends.
		$moderation_where = 'AND ' . implode( ' AND ', \BuddyNext\Profile\MemberDirectoryService::exclusion_clauses( 'pv.user_id', $user_id ) );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $picks_ph/$exclude_ph are generated placeholder lists; every placeholder is bound via one array_merge() argument; $moderation_where is a self-built, word-char-sanitised fragment with no placeholders.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT pv.user_id, COUNT(*) AS shared
				 FROM {$wpdb->prefix}bn_profile_values pv
				 WHERE pv.field_id = %d
				   AND pv.value IN ({$picks_ph})
				   AND pv.user_id NOT IN ({$exclude_ph})
				   {$moderation_where}
				 GROUP BY pv.user_id
				 ORDER BY shared DESC
				 LIMIT %d",
				array_merge( array( $field_id ), $pick_values, $exclude, array( self::INTEREST_LIMIT ) )
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

		$out = array();
		foreach ( (array) $rows as $row ) {
			$out[ (int) $row['user_id'] ] = (int) $row['shared'];
		}
		return $out;
	}

	/**
	 * Per-category pick counts + total member count for the selectivity ceiling.
	 *
	 * One cheap grouped COUNT over the interests field (bounded by the number
	 * of authored categories) plus the users-table count, object-cached for
	 * 5 minutes — ceiling statistics may lag interest edits by the TTL, which
	 * is harmless for a tuning guard.
	 *
	 * @param int $field_id Interests field id.
	 * @return array{total_members:int, counts:array<int,int>}
	 */
	private function interest_category_stats( int $field_id ): array {
		$cache_key = 'interest_stats:' . $field_id;
		$cached    = wp_cache_get( $cache_key, self::SUGGEST_CACHE_GROUP );
		if ( is_array( $cached ) && isset( $cached['total_members'], $cached['counts'] ) ) {
			return $cached;
		}

		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
		$rows  = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT value, COUNT(*) AS c FROM {$wpdb->prefix}bn_profile_values
				  WHERE field_id = %d GROUP BY value",
				$field_id
			),
			ARRAY_A
		);
		$total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->users}" . buddynext_member_scope_sql( $wpdb->users . '.ID', ' WHERE ' ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared

		$counts = array();
		foreach ( (array) $rows as $row ) {
			$cat = absint( $row['value'] );
			if ( $cat > 0 ) {
				$counts[ $cat ] = (int) $row['c'];
			}
		}

		$stats = array(
			'total_members' => $total,
			'counts'        => $counts,
		);
		wp_cache_set( $cache_key, $stats, self::SUGGEST_CACHE_GROUP, self::SUGGEST_CACHE_TTL );

		return $stats;
	}

	/**
	 * Resolve the system 'interests' profile field id (0 when absent).
	 *
	 * Missing or Off field (deleted install state, owner choice, isolation harness) simply
	 * disables the interest branch — never a throw (no-fatal contract).
	 *
	 * @return int
	 */
	private function interests_field_id(): int {
		$cache_key = 'interests_field_id_' . \BuddyNext\Profile\ProfileService::definitions_stamp();
		$cached    = wp_cache_get( $cache_key, self::SUGGEST_CACHE_GROUP );
		if ( false !== $cached ) {
			return (int) $cached; // A persistent cache returns the int as a numeric string.
		}

		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$field_id = (int) $wpdb->get_var(
			"SELECT id FROM {$wpdb->prefix}bn_profile_fields
			  WHERE field_key = 'interests' AND type = 'category_multiselect' AND is_active = 1
			  LIMIT 1"
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		if ( '' === $wpdb->last_error ) { // A failed read is served but never cached.
			wp_cache_set( $cache_key, $field_id, self::SUGGEST_CACHE_GROUP, self::SUGGEST_CACHE_TTL );
		}

		return $field_id;
	}

	/**
	 * Return the IDs of users with pending follow requests TO this user.
	 *
	 * Used by the followers-page request inbox so the owner can see who
	 * is waiting on approval.
	 *
	 * @param int $owner_id Owner of the private account.
	 * @param int $limit    Max rows (default 200, hard-capped at 200) — the inbox is
	 *                      bounded so a follow-request bot-flood can't load thousands.
	 *                      Use pending_followers_count() for the true total.
	 * @param int $offset   Pagination offset.
	 * @return int[] Follower user IDs ordered oldest-first.
	 */
	public function pending_followers( int $owner_id, int $limit = 200, int $offset = 0 ): array {
		global $wpdb;

		$limit  = ( $limit <= 0 ) ? 200 : min( $limit, 200 );
		$offset = max( 0, $offset );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT follower_id
				 FROM {$wpdb->prefix}bn_follows
				 WHERE following_id = %d AND status = 'pending'
				 ORDER BY created_at ASC
				 LIMIT %d OFFSET %d",
				$owner_id,
				$limit,
				$offset
			)
		);

		return array_map( 'intval', (array) $rows );
	}

	/**
	 * Keyset page of a bn_follows relation — the scale replacement for the
	 * OFFSET readers above (paged_followers / paged_following / pending_followers).
	 *
	 * Deep OFFSET walks and discards every skipped row (page 4,000 of a 100k
	 * follower list reads 96,000 index entries to return 24). Keyset seeks
	 * straight to the cursor on the (match_col, status, created_at) index and
	 * reads only the page. The cursor is the last row's (created_at, id) via the
	 * canonical CursorCodec, so pages never skip or repeat a row even as rows are
	 * inserted between requests.
	 *
	 * @param string      $select_col The projected + tiebreak id column ('follower_id'|'following_id').
	 * @param string      $match_col  The filtered owner column ('following_id'|'follower_id').
	 * @param int         $user_id    Owner of the relation.
	 * @param string      $status     'approved' | 'pending'.
	 * @param string      $direction  'DESC' (newest first) | 'ASC' (oldest first, pending inbox).
	 * @param string|null $cursor     Opaque cursor from a prior page, or null for page 1.
	 * @param int         $per_page   Rows per page.
	 * @param int         $max        Ceiling on per_page.
	 * @return array{ids: int[], next_cursor: string|null}
	 */
	private function follows_keyset_page( string $select_col, string $match_col, int $user_id, string $status, string $direction, ?string $cursor, int $per_page, int $max = 100 ): array {
		global $wpdb;

		$user_id  = absint( $user_id );
		$per_page = max( 1, min( $max, $per_page ) );
		if ( $user_id <= 0 ) {
			return array(
				'ids'         => array(),
				'next_cursor' => null,
			);
		}

		// $select_col, $match_col and $direction are internal literals from this
		// class's own callers (never request input), so they are safe to
		// interpolate; every value is bound through prepare().
		$op            = ( 'ASC' === $direction ) ? '>' : '<';
		$cursor_data   = ( null !== $cursor && '' !== $cursor ) ? \BuddyNext\Core\CursorCodec::decode( $cursor ) : null;
		$cursor_where  = '';
		$cursor_params = array();
		if ( null !== $cursor_data ) {
			$cursor_where  = "AND ( created_at {$op} %s OR ( created_at = %s AND {$select_col} {$op} %d ) )";
			$cursor_params = array( $cursor_data['created_at'], $cursor_data['created_at'], $cursor_data['id'] );
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT {$select_col} AS rel_id, created_at
				 FROM {$wpdb->prefix}bn_follows
				 WHERE {$match_col} = %d AND status = %s
				 {$cursor_where}
				 ORDER BY created_at {$direction}, {$select_col} {$direction}
				 LIMIT %d",
				...array_merge( array( $user_id, $status ), $cursor_params, array( $per_page + 1 ) )
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

		$rows        = (array) $rows;
		$has_more    = count( $rows ) > $per_page;
		$rows        = $has_more ? array_slice( $rows, 0, $per_page ) : $rows;
		$next_cursor = null;
		if ( $has_more && ! empty( $rows ) ) {
			$last        = end( $rows );
			$next_cursor = \BuddyNext\Core\CursorCodec::encode( (string) $last['created_at'], (int) $last['rel_id'] );
		}

		return array(
			'ids'         => array_map( static fn ( array $r ): int => (int) $r['rel_id'], $rows ),
			'next_cursor' => $next_cursor,
		);
	}

	/**
	 * Keyset page of a user's approved followers, newest first.
	 *
	 * The scale replacement for paged_followers(): a load-more cursor page instead
	 * of a deep OFFSET. Card 10284805802.
	 *
	 * @param int         $user_id  The user being followed.
	 * @param string|null $cursor   Prior page's cursor, or null for page 1.
	 * @param int         $per_page Rows per page.
	 * @return array{ids: int[], next_cursor: string|null} Follower user IDs, newest first.
	 */
	public function paged_followers_keyset( int $user_id, ?string $cursor = null, int $per_page = 24 ): array {
		return $this->follows_keyset_page( 'follower_id', 'following_id', $user_id, 'approved', 'DESC', $cursor, $per_page );
	}

	/**
	 * Keyset page of the people a user follows, newest first.
	 *
	 * The scale replacement for paged_following(). Card 10284805802.
	 *
	 * @param int         $user_id  The user doing the following.
	 * @param string|null $cursor   Prior page's cursor, or null for page 1.
	 * @param int         $per_page Rows per page.
	 * @return array{ids: int[], next_cursor: string|null} Followed user IDs, newest first.
	 */
	public function paged_following_keyset( int $user_id, ?string $cursor = null, int $per_page = 24 ): array {
		return $this->follows_keyset_page( 'following_id', 'follower_id', $user_id, 'approved', 'DESC', $cursor, $per_page );
	}

	/**
	 * Keyset page of pending follow requests TO this user, oldest first.
	 *
	 * The scale replacement for pending_followers(). Oldest-first so the owner
	 * works the inbox in arrival order; the 200 ceiling stays. Card 10284805802.
	 *
	 * @param int         $owner_id Owner of the private account.
	 * @param string|null $cursor   Prior page's cursor, or null for page 1.
	 * @param int         $per_page Rows per page (ceiling 200).
	 * @return array{ids: int[], next_cursor: string|null} Follower user IDs, oldest first.
	 */
	public function pending_followers_keyset( int $owner_id, ?string $cursor = null, int $per_page = 200 ): array {
		return $this->follows_keyset_page( 'follower_id', 'following_id', $owner_id, 'pending', 'ASC', $cursor, $per_page, 200 );
	}

	/**
	 * Number of pending follow requests for the user.
	 *
	 * Cheap dedicated count used by the request-inbox badge.
	 *
	 * @param int $owner_id Owner of the private account.
	 * @return int
	 */
	public function pending_followers_count( int $owner_id ): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*)
				 FROM {$wpdb->prefix}bn_follows
				 WHERE following_id = %d AND status = 'pending'",
				$owner_id
			)
		);
	}

	/**
	 * Approve a pending follow request.
	 *
	 * Flips the row from `pending` to `approved` and fires
	 * buddynext_user_followed / buddynext_follower_gained at that point —
	 * downstream listeners (gamification, notifications) should treat
	 * approval as the moment the follow "happened" because that's when
	 * the relationship becomes visible.
	 *
	 * @param int $owner_id    Owner of the private account (must be acting user).
	 * @param int $follower_id Requester being approved.
	 * @return bool True when a pending row was promoted; false otherwise.
	 */
	public function approve_follow_request( int $owner_id, int $follower_id ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$affected = (int) $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->prefix}bn_follows
				 SET status = 'approved'
				 WHERE follower_id = %d AND following_id = %d AND status = 'pending'",
				$follower_id,
				$owner_id
			)
		);

		if ( $affected <= 0 ) {
			return false;
		}

		$this->invalidate_follow_cache( $follower_id, $owner_id );

		// The pending edge just became approved — now it counts.
		$counters = buddynext_service( 'counters' );
		$counters->adjust_user_counter( $owner_id, 'bn_follower_count', 1 );
		$counters->adjust_user_counter( $follower_id, 'bn_following_count', 1 );

		// Re-bust AFTER the counters are written — see invalidate_follow_counts().
		$this->invalidate_follow_counts( $follower_id, $owner_id );

		/** Mirrors the same hooks the public follow() path fires. */
		do_action( 'buddynext_user_followed', $follower_id, $owner_id );
		do_action( 'buddynext_follower_gained', $owner_id, $follower_id );
		$this->fire_first_follow( $follower_id, $owner_id );

		/**
		 * Fires when an owner approves a pending follow request.
		 *
		 * @param int $owner_id    Approver.
		 * @param int $follower_id Approved requester.
		 */
		do_action( 'buddynext_follow_request_approved', $owner_id, $follower_id );

		return true;
	}

	/**
	 * Keep a private account's posts off a discovery surface for non-followers.
	 *
	 * "Only approved followers see your posts" is the promise the Private account
	 * switch makes. The profile feed and search already keep it; this is the same
	 * rule for surfaces that show posts outside the follow graph (Explore, the
	 * public part of For You, hashtag pages). The author, an approved follower and
	 * an administrator are not affected.
	 *
	 * A subquery, never a PHP id list, so it holds on a 100k-member site. The viewer
	 * id is an int cast, so the fragment carries no placeholder and can be dropped
	 * into a statement that is prepared afterwards.
	 *
	 * Static so the hashtag count repair in the Installer, which runs before the
	 * service container exists, can use the same clause.
	 *
	 * @param int    $viewer_id Viewer user ID (0 = logged-out visitor).
	 * @param string $column    Author column of the posts being filtered, with its
	 *                          table alias when the query uses one. Code-supplied.
	 * @return string SQL fragment starting with AND, or '' for an administrator.
	 */
	public static function private_author_where( int $viewer_id, string $column = 'user_id' ): string {
		global $wpdb;

		if ( $viewer_id > 0 && user_can( $viewer_id, 'manage_options' ) ) {
			return '';
		}

		$private_authors = sprintf(
			"SELECT user_id FROM {$wpdb->usermeta} WHERE meta_key = '%s' AND meta_value NOT IN ( '', '0' )",
			esc_sql( self::PRIVATE_META )
		);

		if ( $viewer_id <= 0 ) {
			return " AND {$column} NOT IN ( {$private_authors} )";
		}

		return sprintf(
			" AND (
				{$column} NOT IN ( {$private_authors} )
				OR {$column} = %1\$d
				OR {$column} IN (
					SELECT following_id FROM {$wpdb->prefix}bn_follows WHERE follower_id = %1\$d AND status = 'approved'
				)
			)",
			$viewer_id
		);
	}

	/**
	 * Approve every follow request waiting on an account.
	 *
	 * Called when a private account is switched back to public: from then on
	 * anyone may follow it in one click, so a request left waiting would be the
	 * only follow the owner still has to approve by hand. Each row goes through
	 * approve_follow_request(), so counters, caches and the follow hooks behave
	 * exactly as for a single approval.
	 *
	 * @param int $owner_id Account whose waiting requests are approved.
	 * @return int Requests approved.
	 */
	public function approve_pending_requests( int $owner_id ): int {
		$approved = 0;

		// ponytail: handled in the request, 200 at a time, at most 1000. An account
		// holding more waiting requests than that keeps the rest in its inbox; move
		// this to Action Scheduler if such accounts turn out to exist.
		for ( $batch = 0; $batch < 5; $batch++ ) {
			$follower_ids = $this->pending_followers( $owner_id );
			if ( ! $follower_ids ) {
				break;
			}
			foreach ( $follower_ids as $follower_id ) {
				if ( $this->approve_follow_request( $owner_id, (int) $follower_id ) ) {
					++$approved;
				}
			}
		}

		return $approved;
	}

	/**
	 * Reject a pending follow request.
	 *
	 * Deletes the pending row outright (no rejected-history kept for
	 * privacy — the requester just sees the request go away).
	 *
	 * @param int $owner_id    Owner of the private account.
	 * @param int $follower_id Requester being rejected.
	 * @return bool True when a pending row was removed; false otherwise.
	 */
	public function reject_follow_request( int $owner_id, int $follower_id ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$affected = (int) $wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->prefix}bn_follows
				 WHERE follower_id = %d AND following_id = %d AND status = 'pending'",
				$follower_id,
				$owner_id
			)
		);

		if ( $affected <= 0 ) {
			return false;
		}

		$this->invalidate_follow_cache( $follower_id, $owner_id );

		/**
		 * Fires when an owner rejects a pending follow request.
		 *
		 * @param int $owner_id    Rejecter.
		 * @param int $follower_id Rejected requester.
		 */
		do_action( 'buddynext_follow_request_rejected', $owner_id, $follower_id );

		return true;
	}

	/**
	 * Invalidate all cache keys affected by a follow or unfollow event.
	 *
	 * @param int $follower_id  The follower.
	 * @param int $following_id The followee.
	 */
	private function invalidate_follow_cache( int $follower_id, int $following_id ): void {
		wp_cache_delete( "is_following_{$follower_id}_{$following_id}", self::CACHE_GROUP );
		wp_cache_delete( "pending_{$follower_id}_{$following_id}", self::CACHE_GROUP );
		wp_cache_delete( "followers_{$following_id}", self::CACHE_GROUP );
		wp_cache_delete( "following_{$follower_id}", self::CACHE_GROUP );

		$this->invalidate_follow_counts( $follower_id, $following_id );

		// The follower's ranked suggestion candidates depend on their follow
		// set — bust so a just-followed account drops out immediately instead
		// of lingering for the cache TTL.
		$this->flush_suggestions_for( $follower_id );
	}

	/**
	 * Bust ONLY the denormalised follow-count keys.
	 *
	 * Separate from invalidate_follow_cache() because it has to run at a different
	 * moment. The edge caches (is_following / followers / following) are correct the
	 * instant the bn_follows row is written, so they are busted right after the write.
	 * The COUNT keys are not: they are backed by the bn_follower_count / bn_following_count
	 * usermeta counters, which CounterService::adjust_user_counter() writes a few lines
	 * LATER.
	 *
	 * Busting the count keys before that counter write opens a race. follower_count()
	 * falls back to the usermeta value on a cache miss, so a concurrent request landing
	 * in the window reads the PRE-increment counter and re-caches the old number — and
	 * nothing busts it again, so the wrong follower count sticks for the whole TTL.
	 * adjust_user_counter() cannot save us: it only busts WP's 'user_meta' cache, never
	 * this service's own group.
	 *
	 * So the write paths call this a SECOND time, after the counters are written. The
	 * pre-write bust clears any already-stale entry; this post-write bust closes the
	 * race window. Deleting an absent key is a no-op, so the double bust costs nothing.
	 *
	 * It is deliberately NOT solved by moving the invalidate_follow_cache() call after
	 * the counters: the pending-follow-request branch returns early, before any counter
	 * runs, and would then never bust its edge caches at all.
	 *
	 * @param int $follower_id  The follower.
	 * @param int $following_id The followee.
	 */
	private function invalidate_follow_counts( int $follower_id, int $following_id ): void {
		wp_cache_delete( "follower_count_{$following_id}", self::CACHE_GROUP );
		wp_cache_delete( "following_count_{$follower_id}", self::CACHE_GROUP );
	}
}
