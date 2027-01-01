<?php // phpcs:disable WordPress.Files.FileName.NotHyphenatedLowercase,WordPress.Files.FileName.InvalidClassFileName -- PSR-4 naming used throughout this plugin.
/**
 * Feed aggregation and pagination service.
 *
 * Builds the home, profile, explore, and space feeds using cursor-based pagination.
 * The cursor encodes the created_at datetime and post id of the last seen item
 * so that new posts inserted between pages do not cause duplicates or gaps.
 *
 * Home-feed sources:
 *   - The viewer's own posts (any privacy) are always included.
 *   - Public or followers posts from followed users are shown.
 *   - Posts from spaces the viewer has joined (status = 'active' in bn_space_members).
 *   - Posts from posts that contain a hashtag the viewer follows (bn_hashtag_follows).
 *   - Scheduled posts (scheduled_at in the future) are excluded.
 *
 * @package BuddyNext\Feed
 */

declare( strict_types=1 );

namespace BuddyNext\Feed;

use BuddyNext\Feed\PostService;
use BuddyNext\SocialGraph\FollowService;
use BuddyNext\SocialGraph\ConnectionService;
use BuddyNext\Core\CacheService;
use BuddyNext\Core\CursorCodec;
use BuddyNext\Media\MediaClient;

/**
 * Aggregates posts into paginated feed responses.
 */
class FeedService {

	/**
	 * Default posts per page.
	 */
	private const DEFAULT_LIMIT = 20;

	/**
	 * Hard ceiling on rows any single feed read may return.
	 *
	 * This is NOT the REST page size. Each feed route declares per_page 1-50 with
	 * its own validate_callback, so an external caller is bounded at the route
	 * long before it reaches here; this ceiling exists for the server-rendered
	 * feed, which is a different shape of caller.
	 *
	 * "Load more" re-renders the region with a CUMULATIVE count (?shown=15, 30,
	 * 45 ...) because appended cards would arrive un-hydrated - so the feed
	 * legitimately asks for more rows than a REST page. It was silently cut off
	 * at 50: the templates intend six pages (up to 90), the service returned 50,
	 * and the member simply stopped receiving new posts after the third click
	 * with nothing on screen to say why. Two ceilings disagreeing, and the lower
	 * one invisible.
	 *
	 * The templates now derive their own limit from this constant, so the two
	 * cannot drift apart again. Raise this and the feed can render further;
	 * lower it and the templates follow.
	 */
	public const MAX_PER_PAGE = 100;

	/**
	 * Object-cache group for short-lived feed reads.
	 */
	private const CACHE_GROUP = 'buddynext_feed';

	/**
	 * TTL (seconds) for the new-count poll memo. Short enough that the "N new
	 * posts" hint stays near-live, long enough to collapse the repeated polls a
	 * single open tab fires on its stable after_id.
	 */
	private const NEW_COUNT_TTL = 30;

	/**
	 * TTL for the cached announcement id lists. A backstop only — every write that can
	 * add an announcement bumps the version below, so this never has to be short.
	 */
	private const ANNOUNCEMENT_TTL = HOUR_IN_SECONDS;

	/**
	 * How many recent announcements are considered per scope.
	 *
	 * Announcements are a handful per space at most, so this is not a real limit — but
	 * it is a stated one rather than an unbounded read. If a scope somehow holds more
	 * than this many LIVE announcements at once, only the newest 20 are candidates.
	 */
	private const ANNOUNCEMENT_CANDIDATES = 20;

	/**
	 * Ceiling for the "N new posts" pill.
	 *
	 * Two jobs, one number.
	 *
	 * DISPLAY: nobody acts on "3,412 new posts" differently than on "99+". A raw
	 * four-digit count is noise, and it makes a healthy community read as
	 * overwhelming. Every mainstream platform caps this (X: "Show N posts";
	 * Facebook / LinkedIn: just "New posts").
	 *
	 * SCALE: the count query used to be an unbounded COUNT(*) over every post newer
	 * than the member's watermark — so the further behind a member was, the more
	 * rows it scanned, and the cost fell on exactly the members we most want back:
	 * the ones returning after time away. Counting a bounded window instead means
	 * the work is the same whether they missed 50 posts or 50,000.
	 *
	 * We count up to CAP + 1 so the caller can tell "exactly 99" from "99 or more".
	 */
	private const NEW_COUNT_CAP = 99;

	/**
	 * Most posts one pill click loads in place. More than this and the page
	 * reloads instead of rendering a long batch of cards on a click.
	 */
	public const NEW_ITEMS_LIMIT = 20;

	/**
	 * TTL (seconds) for the home-tab count memo. The four per-tab COUNT(*) are
	 * heavy on a large bn_posts, so collapse the repeat loads (nav re-render,
	 * poll, multiple tabs) onto one set of counts. A nav badge tolerates this much
	 * staleness; the feed itself always reflects live content.
	 */
	private const HOME_COUNTS_TTL = 60;

	/**
	 * User_meta key storing the list of announcement post IDs the user has
	 * dismissed. Value is a flat array of integer post IDs.
	 */
	public const DISMISSED_ANNOUNCEMENTS_META = 'bn_dismissed_announcements';

	/**
	 * Max dismissed-announcement IDs kept per user. Bounds the serialized usermeta
	 * array and the NOT IN() clause in active_announcement(). Only a handful of
	 * announcements are ever live, so the oldest ids (expired/deleted announcements
	 * that can no longer surface) age out safely.
	 *
	 * @var int
	 */
	private const MAX_DISMISSED_ANNOUNCEMENTS = 100;

	/**
	 * Follow graph service — used to resolve the home-feed author list.
	 *
	 * @var FollowService
	 */
	private FollowService $follows;

	/**
	 * Post service — used to hydrate raw database rows.
	 *
	 * @var PostService
	 */
	private PostService $post_service;

	/**
	 * Optional cache layer for first-page reads.
	 *
	 * Per docs/specs/SCALE-CONTRACT.md the home feed page 1 is the
	 * single highest-traffic query in the plugin. Cache wraps it via
	 * FeedCache. Null when the feature is disabled — service falls
	 * through to direct queries.
	 *
	 * @var FeedCache|null
	 */
	private ?FeedCache $cache;

	/**
	 * Inject dependencies.
	 *
	 * @param FollowService  $follows      Follow service instance.
	 * @param PostService    $post_service Post service instance.
	 * @param FeedCache|null $cache        Optional cache layer.
	 */
	public function __construct( FollowService $follows, PostService $post_service, ?FeedCache $cache = null ) {
		$this->follows      = $follows;
		$this->post_service = $post_service;
		$this->cache        = $cache;
	}

	/**
	 * Connection service, created on first use.
	 *
	 * Not a constructor dependency: FeedService is instantiated from three call
	 * sites with different arities, and the connection check is only needed on
	 * the profile-feed path, so it is resolved lazily here rather than threaded
	 * through every constructor. ConnectionService is stateless.
	 *
	 * @var ConnectionService|null
	 */
	private ?ConnectionService $connections = null;

	/**
	 * Whether two users are accepted connections.
	 *
	 * @param int $viewer_id       Viewer user ID.
	 * @param int $profile_user_id Profile owner user ID.
	 * @return bool
	 */
	private function are_connected( int $viewer_id, int $profile_user_id ): bool {
		if ( $viewer_id <= 0 || $profile_user_id <= 0 || $viewer_id === $profile_user_id ) {
			return false;
		}
		if ( null === $this->connections ) {
			$this->connections = new ConnectionService();
		}
		return $this->connections->are_connected( $viewer_id, $profile_user_id );
	}

	/**
	 * The 'members' audience as an extra IN() value: ", 'members'" for an active signed-in member, else ''.
	 *
	 * A post at the members audience (an Eventonomy members-level event card) is for any signed-in,
	 * active member. A guest never gets the value, so every query that lists audiences for a guest stays
	 * fail-closed; a held or suspended member does not get it either (MemberHold::is_active_member()).
	 *
	 * @param int $viewer_id Viewer user ID (0 = guest).
	 * @return string SQL fragment to append inside an IN() list.
	 */
	private function members_tier( int $viewer_id ): string {
		return \BuddyNext\Auth\MemberHold::is_active_member( $viewer_id ) ? ",'members'" : '';
	}

	/**
	 * Privacy IN(...) clause for a viewer looking at a profile owner's posts.
	 *
	 * The viewer's audience is additive: 'public' always, plus 'followers' if
	 * they follow the owner, plus 'connections' if they are an accepted
	 * connection. Before this, a connections-only post was hidden from the very
	 * connection it was addressed to on the owner's profile — 'connections' was
	 * honoured on the Network feed alone. Shared by profile_feed() and
	 * profile_pinned_posts() so the audience can never drift between them.
	 *
	 * Returns '' for the owner (sees everything). Every literal is hardcoded —
	 * no user data enters the SQL.
	 *
	 * @param int $viewer_id       Viewer user ID (0 = anonymous).
	 * @param int $profile_user_id Profile owner user ID.
	 * @return string SQL fragment prefixed with AND, or '' for the owner.
	 */
	private function profile_privacy_clause( int $viewer_id, int $profile_user_id ): string {
		if ( $viewer_id === $profile_user_id ) {
			return '';
		}
		$following = $viewer_id > 0 && $this->follows->is_following( $viewer_id, $profile_user_id );
		$connected = $this->are_connected( $viewer_id, $profile_user_id );

		$members = $this->members_tier( $viewer_id );
		if ( $following && $connected ) {
			return "AND privacy IN ('public','followers','connections'{$members})";
		}
		if ( $following ) {
			return "AND privacy IN ('public','followers'{$members})";
		}
		if ( $connected ) {
			return "AND privacy IN ('public','connections'{$members})";
		}
		return "AND privacy IN ('public'{$members})";
	}

	/**
	 * Explore's audience predicate: which posts a public-discovery surface may show.
	 *
	 * Space privacy wins over post privacy. A post in a PRIVATE or SECRET space
	 * never appears on Explore, whatever its own `privacy` value says (this is the
	 * leak fix: integration/seed rows stamped 'public' inside a private space used
	 * to surface here). A post in an OPEN space DOES appear, because anyone may
	 * read an open space - owner decision 2026-09-17, card 10313019984 - as long as
	 * the author has not narrowed it below member-readable ('public'/'space_members'
	 * both mean "anyone" in an open space; 'followers'/'connections'/'private' are
	 * narrower and stay out). A non-space post shows when it is 'public', unchanged.
	 *
	 * A private account narrows it further: its posts are for approved followers,
	 * so discovery leaves them out for everyone else (FollowService::private_author_where()).
	 * That holds for an open-space post too - it stays readable inside its space,
	 * which the space feed decides, but is not promoted here (owner decision
	 * 2026-10-11, card 10392816788).
	 *
	 * When a partner says so (buddynext_explore_keeps_gated_event_cards, default false), an
	 * event card of an open Space stays in even when a plan gates that Space: it shows
	 * non-members only as a teaser (title, date, See plans or Log in to join), which the
	 * partner builds in buddynext_explore_deck_posts and drops when there is none. The
	 * Space's other posts stay out.
	 *
	 * Bracketed, bare column refs on bn_posts, no params - replaces the old bare
	 * `privacy = 'public'` on the Explore grid and its matching pulse count.
	 *
	 * @param int|null $viewer_id Viewer the surface is built for; null reads the
	 *                            current user, 0 is a logged-out visitor.
	 * @return string SQL fragment (a single bracketed boolean expression).
	 */
	public function explore_space_where( ?int $viewer_id = null ): string {
		global $wpdb;

		$viewer        = $viewer_id ?? get_current_user_id();
		$private_where = FollowService::private_author_where( $viewer );
		$members       = $this->members_tier( $viewer );

		/**
		 * Whether an event card of a plan-gated open Space may stay on Explore and For you.
		 *
		 * Only a partner that turns such a card into a teaser (and drops it when it has none) may say yes, so the
		 * full card is never shown. False: a gated Space's event cards stay out like the rest of its posts.
		 *
		 * @since 1.3.1
		 *
		 * @param bool $keeps Default false.
		 */
		$public_types = \BuddyNext\Spaces\SpaceTypeRegistry::instance()->public_sql();
		$gated_events = (bool) apply_filters( 'buddynext_explore_keeps_gated_event_cards', false )
			? "OR (
					type = 'event'
					AND space_id IN ( SELECT id FROM {$wpdb->prefix}bn_spaces WHERE {$public_types} )
					AND privacy IN ( 'public', 'space_members'{$members} )
				)"
			: '';

		return "(
			(
				( ( space_id IS NULL OR space_id = 0 ) AND privacy IN ( 'public'{$members} ) )
				OR (
					space_id IN ( " . \BuddyNext\Spaces\SpaceVisibility::public_open_spaces_sql() . " )
					AND privacy IN ( 'public', 'space_members'{$members} )
				)
				{$gated_events}
			)
			{$private_where}
		)";
	}

	/**
	 * The accounts a viewer follows, as a subquery with one %d (the viewer).
	 *
	 * Approved follows only: a request to a private account is stored as 'pending'
	 * and is not a follow until the owner accepts it. Every feed clause that asks
	 * "does the viewer follow this author" goes through here so none can forget
	 * the status (card 10392935011: the Following and For You tabs did).
	 *
	 * @return string SQL subquery body, bare column refs, one %d placeholder.
	 */
	private function following_subquery(): string {
		global $wpdb;

		return "SELECT following_id FROM {$wpdb->prefix}bn_follows WHERE follower_id = %d AND status = 'approved'";
	}

	/**
	 * Space-readability guard for a viewer on a semi-public surface (a profile, and the
	 * follow and connection arms of the home feed).
	 *
	 * Space privacy wins: a post that belongs to a PRIVATE, SECRET or plan-gated space is
	 * shown only to a member who reads that space (or its own author); a non-space post or
	 * an ungated OPEN-space post is readable by anyone. AND-ed on TOP of the post-audience
	 * privacy clause, so the post's own audience still narrows further - this guard
	 * only ever removes private/secret-space posts from a viewer who cannot see the
	 * space. Prefixed with AND; two ordered %d params (both the viewer id).
	 *
	 * @param int $viewer_id Viewer user ID (0 = anonymous).
	 * @return array{0:string,1:array<int>} SQL fragment + ordered params.
	 */
	private function readable_space_where( int $viewer_id ): array {
		global $wpdb;

		$sql = 'AND (
			space_id IS NULL
			OR space_id = 0
			OR user_id = %d
			OR space_id IN ( ' . \BuddyNext\Spaces\SpaceVisibility::public_open_spaces_sql() . ' )
			OR space_id IN ( ' . \BuddyNext\Spaces\SpaceVisibility::member_spaces_sql( $viewer_id ) . ' )
		)';

		return array( $sql, array( $viewer_id, $viewer_id ) );
	}

	/**
	 * Build a SQL fragment that excludes authors hidden from the current viewer.
	 *
	 * PrivacyService::hidden_members_where(): a block either way, an active
	 * hide-posts suspension or a shadow ban. Prefixed with AND. Staff get no
	 * exclusion (they review that content), and the viewer's own posts are never
	 * excluded (card 10393846671).
	 *
	 * @param int $viewer_id Viewer the feed is built for (0 = logged out).
	 * @param int $space_id  The one space every row is in, or 0.
	 * @return string Raw SQL fragment — no user-supplied data, safe to embed.
	 */
	private function excluded_users_where( int $viewer_id, int $space_id = 0 ): string {
		// The one read rule (PrivacyService): authors hidden from this viewer by a
		// block either way, a hide-posts suspension or a shadow ban; staff and the
		// author see through it.
		return buddynext_service( 'privacy' )->hidden_members_where( 'user_id', $viewer_id, false, $space_id );
	}

	/**
	 * Build a viewer-scoped SQL fragment excluding muted authors and reported posts.
	 *
	 * Blocks are part of the read rule in excluded_users_where(). Mute is a
	 * one-directional soft hide on the feeds only: exclude authors the viewer
	 * muted; the muted user is unaffected and never told.
	 *
	 * Returns a [SQL, params] pair. The fragment is prefixed with AND so it can be
	 * appended directly to an existing WHERE clause, and uses a single NOT IN
	 * subquery against bn_blocks (no PHP-side ID array, no N+1). Returns an empty
	 * fragment for logged-out viewers (no relationship to resolve) and when the
	 * bn_blocks table is absent, so the feed degrades gracefully.
	 *
	 * Also drops posts THIS viewer reported. Reporting is a viewer-scoped hide in
	 * exactly the same sense as a mute: the reporter asked to stop seeing it, the
	 * author is unaffected and never told. It lives here rather than at the report
	 * endpoint because every feed query must honour it, and this is the one place
	 * they all pass through.
	 *
	 * @param int $viewer_id Viewing user ID (0 = anonymous).
	 * @return array{0:string,1:array<int>} SQL fragment + ordered params.
	 */
	private function viewer_hidden_where( int $viewer_id ): array {
		global $wpdb;

		// Blocks are in excluded_users_where() (the read rule). Mute is a feed-only
		// soft hide on top: authors the viewer muted, forward only.
		[ $predicate, $params ] = buddynext_service( 'privacy' )->block_exclude_sql(
			$viewer_id,
			'user_id',
			array( 'mute' ),
			array()
		);

		$where = '' === $predicate ? '' : 'AND ' . $predicate;

		if ( $viewer_id <= 0 ) {
			return array( $where, $params );
		}

		/**
		 * Report statuses that keep the reported content hidden from its reporter.
		 *
		 * Default: every status. Reporting something is a statement about what the
		 * member wants in their own feed, and a moderator disagreeing about the
		 * content does not change what that member asked for - so dismissing a
		 * report does not put the post back in front of the person who reported it.
		 * That matches Facebook, X and Instagram, and it matches the promise the UI
		 * already makes when it removes the card on report.
		 *
		 * An owner who reads a dismissal as "we checked, it is fine, show it again"
		 * can drop 'dismissed' (and/or 'resolved') from this list.
		 *
		 * @since 1.1.6
		 *
		 * @param string[] $statuses  Statuses that keep content hidden from the reporter.
		 * @param int      $viewer_id The viewer whose feed is being built.
		 */
		$statuses = (array) apply_filters(
			'buddynext_reporter_hidden_statuses',
			array( 'pending', 'escalated', 'dismissed', 'resolved' ),
			$viewer_id
		);

		$statuses = array_values(
			array_intersect(
				array_map( 'strval', $statuses ),
				array( 'pending', 'escalated', 'dismissed', 'resolved' )
			)
		);

		if ( array() === $statuses ) {
			return array( $where, $params );
		}

		// Correlated NOT EXISTS rather than a NOT IN list of post ids: the reporter
		// may have reported thousands of things over the years, and only the handful
		// on the page being built matter. bn_reports' `one_per_reporter` UNIQUE KEY
		// (reporter_id, object_type, object_id) makes this an index lookup per
		// candidate row, so it stays flat as that history grows.
		$placeholders = implode( ', ', array_fill( 0, count( $statuses ), '%s' ) );

		$where .= " AND NOT EXISTS (
				SELECT 1 FROM {$wpdb->prefix}bn_reports bn_r
				WHERE bn_r.reporter_id = %d
				  AND bn_r.object_type = 'post'
				  AND bn_r.object_id = {$wpdb->prefix}bn_posts.id
				  AND bn_r.status IN ( {$placeholders} )
			)";

		$params[] = $viewer_id;
		foreach ( $statuses as $bn_status ) {
			$params[] = $bn_status;
		}

		return array( $where, $params );
	}

	/**
	 * Up to $cap of the viewer's accepted-connection user IDs, for connections-
	 * first feed weighting (the spec's free "connections-first" ordering).
	 *
	 * Deliberately bounded: one indexed query capped at $cap, so the home-feed
	 * ORDER BY never builds an unbounded IN-list. Beyond the cap the weighting is
	 * simply incomplete (those connections rank chronologically) — the feed never
	 * does per-row work. Returns ints only, safe to embed in SQL.
	 *
	 * @param int $user_id Viewer ID.
	 * @param int $cap     Maximum IDs to return.
	 * @return int[]
	 */
	private function connection_ids_capped( int $user_id, int $cap = 500 ): array {
		if ( $user_id <= 0 ) {
			return array();
		}
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT CASE WHEN requester_id = %d THEN recipient_id ELSE requester_id END
				 FROM {$wpdb->prefix}bn_connections
				 WHERE status = 'accepted' AND ( requester_id = %d OR recipient_id = %d )
				 LIMIT %d",
				$user_id,
				$user_id,
				$user_id,
				$cap
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		return array_values( array_filter( array_map( 'absint', (array) $ids ) ) );
	}

	/**
	 * Allowed home-feed filter slugs.
	 *
	 * @var string[]
	 */
	public const HOME_FILTERS = array( 'for-you', 'following', 'spaces', 'network' );

	/**
	 * How long a member's own new post stays floated to the top of their own feed.
	 *
	 * Long enough that the member sees the post they just wrote (the confirmation
	 * every mainstream network gives), short enough that it is never a self-boost.
	 *
	 * @var int
	 */
	public const OWN_POST_FLOAT_MINUTES = 15;



	/**
	 * The one card type this instance reads, '' for the mixed feed. Set by only().
	 *
	 * @var string
	 */
	private string $card_type = '';

	/**
	 * This service narrowed to one partner card type: every feed, count and watermark it then returns holds
	 * that type only. A type no active partner offers gives the mixed feed.
	 *
	 * A copy, not another parameter: BuddyNext Pro overrides home_feed(), and a new parameter there is a fatal
	 * error on a site that updates BuddyNext first.
	 *
	 * @since 1.3.6
	 *
	 * @param string $card_type Card type (IntegrationActivity::filter_types()).
	 * @return static
	 */
	public function only( string $card_type ): static {
		$feed            = clone $this;
		$feed->card_type = isset( IntegrationActivity::filter_types()[ $card_type ] ) ? $card_type : '';
		return $feed;
	}

	/**
	 * The card-type condition of a feed query: the chosen type, else (in a mixed feed) none the owner left out.
	 *
	 * @param bool $main_feed Whether this is Home or Explore. A Space and a profile list everything they hold.
	 * @return string SQL starting with AND, or ''. Holds no placeholders.
	 */
	private function card_type_where( bool $main_feed ): string {
		if ( '' !== $this->card_type ) {
			return "AND type = '" . esc_sql( $this->card_type ) . "'";
		}
		$out = $main_feed ? IntegrationActivity::types_out_of_main_feed() : array();
		return $out ? "AND type NOT IN ('" . implode( "','", array_map( 'esc_sql', $out ) ) . "')" : '';
	}

	/**
	 * Return the home feed for the given user.
	 *
	 * @param int         $user_id  Viewing user ID.
	 * @param string|null $cursor   Opaque pagination cursor from a previous response.
	 * @param int         $per_page Number of posts to return (ceiling: MAX_PER_PAGE).
	 * @param string      $filter   Filter slug: for-you | following | spaces | network.
	 * @return array{items: array[], next_cursor: string|null}
	 */
	public function home_feed( int $user_id, ?string $cursor = null, int $per_page = self::DEFAULT_LIMIT, string $filter = 'for-you' ): array {
		if ( ! in_array( $filter, self::HOME_FILTERS, true ) ) {
			$filter = 'for-you';
		}
		// Page-1 cache wrap. Only first-page reads are cached (cursor is null);
		// subsequent pages bypass since the cursor encodes a unique position.
		if ( null !== $this->cache && null === $cursor && $user_id > 0 && 'for-you' === $filter && '' === $this->card_type ) {
			$key   = $this->cache->home_page_1_key( $user_id, $per_page );
			$cache = $this->cache;
			return (array) $cache->get(
				$key,
				FeedCache::GROUP_USER,
				FeedCache::TTL_HOME_PAGE_1,
				fn() => $this->home_feed_uncached( $user_id, null, $per_page, 'for-you' )
			);
		}
		return $this->home_feed_uncached( $user_id, $cursor, $per_page, $filter );
	}

	/**
	 * Uncached home feed query — internal callee of home_feed().
	 *
	 * @param int         $user_id  Viewing user ID.
	 * @param string|null $cursor   Pagination cursor.
	 * @param int         $per_page Page size.
	 * @param string      $filter   Filter slug: for-you | following | spaces | network.
	 * @return array{items: array[], next_cursor: string|null}
	 */
	private function home_feed_uncached( int $user_id, ?string $cursor, int $per_page, string $filter = 'for-you' ): array {
		global $wpdb;

		if ( ! in_array( $filter, self::HOME_FILTERS, true ) ) {
			$filter = 'for-you';
		}

		$per_page       = min( $per_page, self::MAX_PER_PAGE );
		$excluded_where = $this->excluded_users_where( $user_id );
		// $cursor_where is built AFTER the ORDER BY is resolved below — a tiered
		// ordering needs a tier-aware keyset, so the fragment depends on it.

		[ $hidden_where, $hidden_params ] = $this->viewer_hidden_where( $user_id );

		/**
		 * Filter the query args before SQL is built for the home feed.
		 *
		 * Use this filter to modify pagination or inject scope-specific IDs before
		 * the database query executes. Pro can use it for tier-based filtering.
		 *
		 * @since 1.0.0
		 *
		 * @param array  $args      Query args: per_page, cursor, user_id.
		 * @param string $scope     Feed scope — always 'home' for this method.
		 * @param int    $viewer_id Viewing user ID.
		 */
		$query_args = apply_filters(
			'buddynext_feed_query_args',
			array(
				'per_page' => $per_page,
				'cursor'   => $cursor,
				'user_id'  => $user_id,
			),
			'home',
			$user_id
		);

		$per_page = (int) ( $query_args['per_page'] ?? $per_page );
		$per_page = max( 1, min( $per_page, self::MAX_PER_PAGE ) );

		/**
		 * Filter the ORDER BY clause used by the home feed SQL.
		 *
		 * Allows Pro to swap the chronological ORDER BY for an affinity-weighted
		 * ordering (AI Feed ranking). The returned fragment is embedded directly
		 * into the SQL — it MUST contain only safe column references and
		 * direction keywords, never user data.
		 *
		 * @since 1.1.0
		 *
		 * @param string $order_by   Default ORDER BY clause (without the keyword).
		 * @param int    $user_id    Viewing user ID.
		 * @param array  $query_args Resolved query args after buddynext_feed_query_args.
		 */
		// Connections-first weighting on the blended "For you" feed (the free
		// ordering the spec calls for): rank posts from the viewer's connections
		// above the rest, then posts in open spaces matching the viewer's picked
		// interests (the tier-then-recency house pattern; the for-you catch-all
		// already INCLUDES all public open-space posts, so interests act on rank,
		// not inclusion), then
		// chronological. IDs are capped + absint'd, so the CASE stays index-safe
		// and carries no user data; the interest subquery is uncorrelated and
		// rides the bn_spaces category index. Blank interests / no connections
		// leave the ordering exactly as before (additive signal). Other filters
		// (following / spaces / network) keep the plain chronological order.
		// Home is strictly chronological (plus the for-you affinity tiers below).
		// Contextual pins (is_pinned) are NOT floated here: a member pinning their
		// own profile post — or any of a space's pins — used to bleed to the top of
		// every home timeline. Pins now surface only in their own context (profile
		// / space feeds); the admin announcement is the sole top-of-home surface.
		$default_order_by = 'created_at DESC, id DESC';
		$tier_expr        = null;
		$bn_boosts        = array();
		if ( 'for-you' === $filter && $user_id > 0 ) {
			global $wpdb;
			$bn_conn_ids     = $this->connection_ids_capped( $user_id );
			$bn_interest_ids = array_slice(
				( new \BuddyNext\Onboarding\OnboardingService() )->get_interest_ids( $user_id ),
				0,
				10
			);

			// Each boost condition is a WHEN of the tier CASE, in order: tier N = $bn_boosts[N].

			/*
			 * Your OWN post, just published, sits at the top of your own feed.
			 *
			 * You are not one of your own connections, so a post you just wrote fell
			 * into the ELSE tier — below every connection's post and every
			 * interest-space post. Measured on the model: a member's brand-new post
			 * landed at position 18 of 30 in their own For-you feed, i.e. off-screen.
			 * The member posts, looks at their feed, and cannot find it — which reads
			 * as "my post failed", and is the single most common thing anyone does
			 * here. Facebook, Instagram and LinkedIn all place your new post at the
			 * top of your own feed; this is that behaviour, not a new idea.
			 *
			 * Scoped to a short window so it stays a POSTING confirmation rather than
			 * a permanent self-boost: after the window the post ranks normally, so a
			 * member's feed never turns into a wall of their own writing. created_at
			 * is stored UTC, so the comparison uses UTC_TIMESTAMP().
			 */
			$bn_boosts[] = $wpdb->prepare(
				'user_id = %d AND created_at > DATE_SUB( UTC_TIMESTAMP(), INTERVAL %d MINUTE )',
				$user_id,
				self::OWN_POST_FLOAT_MINUTES
			);

			/**
			 * Filter how many days a post keeps its connections / interests priority
			 * in the For you feed.
			 *
			 * Without a window one active connection filled the whole first page
			 * with posts up to weeks old, above everything newer from everyone
			 * else. Past the window a post ranks by date like any other. Return 0
			 * for no window (the old behaviour).
			 *
			 * @since 1.2.5
			 *
			 * @param int $days    Days. Default 7.
			 * @param int $user_id Viewer.
			 */
			$bn_days   = max( 0, (int) apply_filters( 'buddynext_for_you_priority_days', 7, $user_id ) );
			$bn_recent = $bn_days > 0
				? sprintf( ' AND created_at > DATE_SUB( UTC_TIMESTAMP(), INTERVAL %d DAY )', $bn_days )
				: '';

			if ( ! empty( $bn_conn_ids ) ) {
				$bn_boosts[] = 'user_id IN (' . implode( ',', $bn_conn_ids ) . ')' . $bn_recent;
			}
			if ( ! empty( $bn_interest_ids ) ) {
				$bn_boosts[] = "space_id IN (SELECT id FROM {$wpdb->prefix}bn_spaces WHERE " . \BuddyNext\Spaces\SpaceTypeRegistry::instance()->public_sql() . ' AND category_id IN ('
					. implode( ',', array_map( 'absint', $bn_interest_ids ) )
					. ")){$bn_recent}";
			}
			// No emptiness guard: the own-post tier above is unconditional, so there is
			// always at least one WHEN. The guard this replaces dated from when every
			// tier was conditional on the member having connections or interests.
			$bn_tiers = array();
			foreach ( $bn_boosts as $bn_tier => $bn_boost ) {
				$bn_tiers[] = "WHEN {$bn_boost} THEN {$bn_tier}";
			}
			$tier_expr        = 'CASE ' . implode( ' ', $bn_tiers ) . ' ELSE ' . count( $bn_boosts ) . ' END';
			$default_order_by = $tier_expr . ' ASC, created_at DESC, id DESC';
		}

		$order_by = (string) apply_filters( 'buddynext_feed_order_by', $default_order_by, $user_id, $query_args );
		if ( '' === $order_by ) {
			$order_by = $default_order_by;
		}

		// A tiered ORDER BY needs a tier-aware keyset — a chronological cursor
		// under a tiered order re-emits floated rows on later pages (dup posts →
		// app key crash). Rebuild the cursor fragment now that the ordering is
		// final; if a filter replaced the tiered default (e.g. Pro AI ranking),
		// its own ordering contract applies and the chronological keyset stands.
		if ( null !== $tier_expr && $order_by !== $default_order_by ) {
			$tier_expr = null;
		}
		$cursor_where = $this->cursor_where( $cursor, $tier_expr );
		$tier_select  = null !== $tier_expr ? ", ({$tier_expr}) AS bn_tier" : '';

		// Source-blend WHERE built per filter. All branches use subqueries — no
		// PHP-side ID arrays, no interpolation. $cursor_where, $excluded_where,
		// $source_where contain only hardcoded SQL with %d placeholders — safe.
		// $order_by is filter-supplied; callers are contractually required to
		// return only hardcoded SQL column references + direction keywords.
		[ $source_where, $source_params ] = $this->home_source_clause( $filter, $user_id );

		$bn_cursor_tier = null === $cursor ? null : ( CursorCodec::decode( $cursor )['tier'] ?? null );
		if ( null !== $tier_expr && ! self::$single_query && ( null === $cursor || null !== $bn_cursor_tier ) ) {
			$rows = $this->for_you_rows( $bn_boosts, $tier_expr, $cursor, $bn_cursor_tier, $per_page + 1, $source_where, $excluded_where, $hidden_where, array_merge( $source_params, $hidden_params ) );
		} else {
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
			$sql = $wpdb->prepare(
				"SELECT *{$tier_select} FROM {$wpdb->prefix}bn_posts
				 WHERE status = 'published'
				   AND type <> 'announcement'
				   AND (scheduled_at IS NULL OR scheduled_at <= UTC_TIMESTAMP())
				   AND ({$source_where})
				   {$excluded_where}
				   {$hidden_where}
				   {$cursor_where}
				 ORDER BY {$order_by}
				 LIMIT %d",
				...array_merge( $source_params, $hidden_params, $this->cursor_params( $cursor, $tier_expr ), array( $per_page + 1 ) )
			);
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

			// $sql was fully prepared by $wpdb->prepare() in the block above.
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
			$rows = $wpdb->get_results( $sql, ARRAY_A );
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
		}

		$result = $this->paginate( (array) $rows, $per_page, $user_id );

		// Prepend the active site-wide announcement on the first page only, never above one card type.
		if ( null === $cursor && '' === $this->card_type ) {
			$announcement = $this->active_announcement( $user_id );
			if ( null !== $announcement ) {
				array_unshift( $result['items'], $announcement );
			}
		}

		/**
		 * Fire an impression event for each post shown in the home feed.
		 *
		 * Only fires when the viewer is a logged-in user (viewer_id > 0).
		 * Use: Pro post-reach analytics.
		 *
		 * @since 1.0.0
		 *
		 * @param int    $post_id   Post ID.
		 * @param int    $viewer_id Viewing user ID.
		 * @param string $surface   Feed surface — always 'home_feed' here.
		 */
		if ( $user_id > 0 ) {
			foreach ( $result['items'] as $item ) {
				do_action( 'buddynext_post_impression', (int) $item['id'], $user_id, 'home_feed' );
			}
		}

		/**
		 * Filter the home feed items immediately before they are returned.
		 *
		 * Allows Pro to rerank, inject sponsored posts, or remove items.
		 * The default value preserves the existing SQL-ordered result set.
		 *
		 * @since 1.0.0
		 *
		 * @param array  $items     Paginated item array (hydrated post arrays).
		 * @param string $scope     Feed scope — always 'home' for this method.
		 * @param int    $viewer_id Viewing user ID.
		 * @param array  $args      Original query args passed to home_feed().
		 */
		$result['items'] = apply_filters(
			'buddynext_feed_items',
			$result['items'],
			'home',
			$user_id,
			array(
				'per_page' => $per_page,
				'cursor'   => $cursor,
				'user_id'  => $user_id,
				'filter'   => $filter,
			)
		);

		return $result;
	}

	/**
	 * The per-viewer post-audience predicate, shared by the home 'spaces' blend and
	 * the single-space feed so both gate a narrowed-audience post identically, and
	 * by search for posts outside a Space (SearchService::search).
	 *
	 * A post inside a space still carries its own audience: 'public' / 'space_members'
	 * are visible to any space member, but 'followers' / 'connections' are limited to
	 * the author's followers / connections and 'private' to the author. Returns a
	 * bracketed SQL fragment (bare column refs on bn_posts, no alias) plus its ordered
	 * %d params, so it can be AND-ed onto any query already scoped to a space.
	 *
	 * @param int $viewer_id Viewer user ID.
	 * @return array{0:string,1:array<int>} SQL fragment + ordered params (5).
	 */
	public function post_audience_clause( int $viewer_id ): array {
		global $wpdb;

		$members = $this->members_tier( $viewer_id );
		$sql     = "(
			privacy IN ('public','space_members'{$members})
			OR user_id = %d
			OR ( privacy = 'followers' AND user_id IN ( {$this->following_subquery()} ) )
			OR ( privacy = 'connections' AND user_id IN (
				SELECT CASE WHEN requester_id = %d THEN recipient_id ELSE requester_id END
				FROM {$wpdb->prefix}bn_connections
				WHERE ( requester_id = %d OR recipient_id = %d ) AND status = 'accepted'
			) )
		)";

		return array( $sql, array( $viewer_id, $viewer_id, $viewer_id, $viewer_id, $viewer_id ) );
	}

	/**
	 * Build the source-blend WHERE clause + bound params for a home-feed filter.
	 *
	 * Returns a pair of [SQL fragment with %d placeholders, ordered params].
	 * SQL fragments only contain hardcoded table/column names — never user data.
	 *
	 * @param string $filter  One of for-you | following | spaces | network.
	 * @param int    $user_id Viewer user ID.
	 * @return array{0:string,1:array<int>} SQL fragment + ordered params.
	 */
	private function home_source_clause( string $filter, int $user_id ): array {
		global $wpdb;

		// Following an author (or being connected to them) decides WHOSE posts reach the
		// viewer, never which Spaces: a post in a private or plan-gated Space reaches them
		// only when they read that Space as a member. The same rule the profile feed applies.
		[ $space_where, $space_params ] = $this->readable_space_where( $user_id );

		switch ( $filter ) {
			case 'following':
				$sql    = "user_id IN ( {$this->following_subquery()} ) AND privacy IN ('public','followers'{$this->members_tier( $user_id )}) {$space_where}";
				$params = array_merge( array( $user_id ), $space_params );
				break;

			case 'spaces':
				// Membership scopes WHICH spaces, but a post's own audience still
				// applies inside a space: a 'followers'/'connections' post made into a
				// joined space must not be shown to every member, only to the author's
				// followers/connections (card 10264292078). The audience predicate is
				// shared with the single-space feed via post_audience_clause().
				[ $audience_sql, $audience_params ] = $this->post_audience_clause( $user_id );

				$sql    = "space_id IN (
					SELECT space_id FROM {$wpdb->prefix}bn_space_members
					WHERE user_id = %d AND status = 'active'
				) AND {$audience_sql}";
				$params = array_merge( array( $user_id ), $audience_params );
				break;

			case 'network':
				$sql = "user_id IN (
					SELECT CASE
					    WHEN requester_id = %d THEN recipient_id
					    ELSE requester_id
					 END
					 FROM {$wpdb->prefix}bn_connections
					 WHERE ( requester_id = %d OR recipient_id = %d )
					   AND status = 'accepted'
				) AND privacy IN ('public','followers','connections'{$this->members_tier( $user_id )})"
					// A private account's public post is for its approved followers; being
					// connected to its author is not the same thing.
					. FollowService::private_author_where( $user_id, 'user_id' )
					. " {$space_where}";
				$params = array_merge( array( $user_id, $user_id, $user_id ), $space_params );
				break;

			case 'for-you':
			default:
				// "For You" is the blended discovery feed (vs. the strict "Following"
				// tab): the viewer's follows, own posts, joined spaces and followed
				// hashtags, PLUS public community activity so the feed isn't empty for
				// users who follow no one. The public catch-all reuses
				// explore_space_where() — the same predicate Explore uses — so the two
				// surfaces never disagree about what an open space makes readable: a
				// non-space post needs privacy='public', while a post in an OPEN space
				// is readable at 'public' OR 'space_members' (anyone may join an open
				// space, so both mean "anyone" there - owner decision 2026-09-17, card
				// 10313019984). Before this shared call, this branch checked
				// privacy='public' only, so a 'space_members' post in an open space
				// showed on Explore but never on For You (card 10352917675).
				// Private/secret space posts are reached solely through the
				// joined-spaces branch, never leaked here. The followed-hashtag branch
				// carries the SAME scope — otherwise following a tag would surface a
				// post inside a private/secret space, or a narrower-than-open-space
				// post, to a viewer who is not a member/follower (the overarching guard
				// below only blocks 'private'). Member-space posts also reach the
				// viewer via joined-spaces, so the member clause here is
				// belt-and-suspenders, not the sole path. Block/mute/excluded
				// filtering is applied by the caller on top.
				//
				// Membership decides WHICH spaces reach the viewer, never WHO may read
				// a post inside one: a 'followers' or 'connections' post made into a
				// space the viewer belongs to is still for the author's followers or
				// connections only. Both member-space arms therefore AND the shared
				// post_audience_clause() - the rule the Spaces tab and the single-space
				// feed already apply (card 10264292078). Without it, For You showed
				// those posts to every member of the space (card 10354867102).
				[ $audience_sql, $audience_params ] = $this->post_audience_clause( $user_id );

				$sql = "(
					user_id IN ( {$this->following_subquery()} )
					AND privacy IN ('public','followers'{$this->members_tier( $user_id )})
					{$space_where}
				)
				OR user_id = %d
				OR (
					space_id IN (
						SELECT space_id FROM {$wpdb->prefix}bn_space_members
						WHERE user_id = %d AND status = 'active'
					)
					AND {$audience_sql}
				)
				OR (
					id IN (
						SELECT ph.post_id FROM {$wpdb->prefix}bn_post_hashtags ph
						WHERE ph.object_type = 'post'
						  AND ph.hashtag_id IN (
							SELECT hf.hashtag_id FROM {$wpdb->prefix}bn_hashtag_follows hf
							WHERE hf.user_id = %d
						)
					)
					AND (
						{$this->explore_space_where( $user_id )}
						OR (
							space_id IN (
								SELECT space_id FROM {$wpdb->prefix}bn_space_members
								WHERE user_id = %d AND status = 'active'
							)
							AND {$audience_sql}
						)
					)
				)
				OR {$this->explore_space_where( $user_id )}";
				// Placeholder order: follows, its Space rule (2), own, joined-space member,
				// joined-space audience (5), hashtag follow, hashtag member-space, its audience (5).
				$params = array_merge(
					array( $user_id ),
					$space_params,
					array( $user_id, $user_id ),
					$audience_params,
					array( $user_id, $user_id ),
					$audience_params
				);
				break;
		}

		// Overarching privacy guard. A 'private' ("Only Me") post is visible only
		// to its author. Branches like joined-spaces and followed-hashtags match
		// posts with no per-branch privacy filter, so without this an Only-Me post
		// would leak into other members' feeds through a shared space or a hashtag
		// they both follow. Scoped to 'private' only — it must not tighten the
		// public/followers/connections visibility the other branches already set,
		// and the author still sees their own Only-Me posts (user_id = %d).
		$sql      = "( {$sql} ) AND ( privacy <> 'private' OR user_id = %d )";
		$params[] = $user_id;

		// Honour each space's "Push space posts to activity feed" toggle: a space
		// the owner opted out of (bn_space_{id}_push_to_feed = 0) must not surface
		// in the home feed through ANY branch. Non-space posts are unaffected.
		$excluded_spaces = array_values( array_unique( array_merge( $this->feed_excluded_space_ids(), \BuddyNext\Spaces\SpaceVisibility::viewer_hidden_space_ids( $user_id ) ) ) );
		if ( ! empty( $excluded_spaces ) ) {
			$id_list = implode( ',', array_map( 'absint', $excluded_spaces ) );
			$sql     = "( {$sql} ) AND ( space_id IS NULL OR space_id = 0 OR space_id NOT IN ( {$id_list} ) )";
		}

		// The one place every home query (page, counts, pill, watermark) picks up the card-type rule.
		return array( "({$sql}) {$this->card_type_where( true )}", $params );
	}

	/**
	 * Per-request memo of the space ids opted out of the home feed.
	 *
	 * @var array|null
	 */
	private static ?array $excluded_space_ids = null;

	/**
	 * Space IDs whose owner disabled "Push space posts to activity feed".
	 *
	 * Reads the per-space push_to_feed field (default 1 = push) from bn_space_meta
	 * and returns the space IDs explicitly set to 0. Cached per request — the home
	 * feed builds its source clause once, and the opted-out set is small. The
	 * meta_key index makes the lookup a direct indexed scan.
	 *
	 * @return int[] Space IDs to exclude from the home feed.
	 */
	private function feed_excluded_space_ids(): array {
		if ( null !== self::$excluded_space_ids ) {
			return self::$excluded_space_ids;
		}

		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		self::$excluded_space_ids = array_map(
			'intval',
			(array) $wpdb->get_col(
				"SELECT bn_space_id FROM {$wpdb->bn_spacemeta}
				 WHERE meta_key = 'push_to_feed' AND meta_value = '0'"
			)
		);

		return self::$excluded_space_ids;
	}

	/**
	 * Return per-tab post counts for the home-feed filter strip.
	 *
	 * Numbers are clamped to a 24-hour window so the badge reflects "new" rather
	 * than total backlog. Each filter reuses home_source_clause() so totals stay
	 * consistent with what each tab actually renders.
	 *
	 * @param int $user_id Viewer user ID.
	 * @return array{for_you:int,following:int,spaces:int,network:int}
	 */
	public function home_feed_counts( int $user_id ): array {
		global $wpdb;

		$counts = array(
			'for_you'   => 0,
			'following' => 0,
			'spaces'    => 0,
			'network'   => 0,
		);

		if ( $user_id <= 0 ) {
			return $counts;
		}

		// Short-TTL memo: the four per-tab COUNT(*) over bn_posts are heavy at
		// scale and were re-run on every nav render. Collapse them for HOME_COUNTS_TTL.
		$cache_key = "home_counts_{$user_id}{$this->card_type}";
		$cached    = wp_cache_get( $cache_key, self::CACHE_GROUP );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		$excluded_where = $this->excluded_users_where( $user_id );

		[ $hidden_where, $hidden_params ] = $this->viewer_hidden_where( $user_id );

		$map = array(
			'for_you'   => 'for-you',
			'following' => 'following',
			'spaces'    => 'spaces',
			'network'   => 'network',
		);

		foreach ( $map as $key => $filter ) {
			[ $source_where, $source_params ] = $this->home_source_clause( $filter, $user_id );

			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQL.NotPrepared
			$count = (int) $wpdb->get_var(
				$wpdb->prepare(
					// Count the content actually available in each tab. The 24-hour
					// window that was here only counted last-day posts, so tabs
					// with no recent-but-existing content (Following / Spaces /
					// Network) showed no badge while the tab still rendered older
					// posts — the count must match what the feed shows.
					//
					// CAPPED at NEW_COUNT_CAP + 1. This is a nav-tab badge: nobody reads
					// "3,412" on it differently than "99+", but an uncapped COUNT(*) scans
					// the whole match set on every cache-miss, four times over. The inner
					// SELECT stops at CAP + 1, so the scan is bounded and the caller can
					// still tell an exact 99 from "99 or more".
					"SELECT COUNT(*) FROM (
					    SELECT 1 FROM {$wpdb->prefix}bn_posts
					    WHERE status = 'published'
					      AND (scheduled_at IS NULL OR scheduled_at <= UTC_TIMESTAMP())
					      AND ({$source_where})
					      {$excluded_where}
					      {$hidden_where}
					    LIMIT %d
					 ) _capped", // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
					...array_merge( $source_params, $hidden_params, array( self::NEW_COUNT_CAP + 1 ) )
				)
			);
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQL.NotPrepared

			$counts[ $key ] = $count;
		}

		wp_cache_set( $cache_key, $counts, self::CACHE_GROUP, self::HOME_COUNTS_TTL );

		return $counts;
	}

	/**
	 * The posts the new-posts pill counted, newest first.
	 *
	 * Same scope as {@see self::home_feed_new_count()}: published, due, in the
	 * viewer's source blend, newer than $after_id and not the viewer's own. The
	 * pill said "N new posts"; this is those N, so a click can put them on
	 * screen. Reloading instead re-ran the For you ranking, which places a
	 * non-connection's post below every connection's and often off page one:
	 * the member clicked and saw nothing new.
	 *
	 * Bounded by $limit; a caller with more to show than that reloads.
	 *
	 * With $include_own the viewer's own new posts come too, on every filter:
	 * the member who just posted sees the post on top, as every network does,
	 * even on a filter (Following, Spaces) whose sources leave their own posts
	 * out. The pill's count never includes them.
	 *
	 * @since 1.2.4
	 * @since 1.3.1 $include_own.
	 *
	 * @param int    $user_id     Viewing user ID.
	 * @param int    $after_id    Highest post id the client had when the page rendered.
	 * @param string $filter      Filter slug: for-you | following | spaces | network.
	 * @param int    $limit       Maximum rows (1 to NEW_ITEMS_LIMIT).
	 * @param bool   $include_own Also return the viewer's own posts, whatever the filter.
	 * @return array<int,array<string,mixed>> Post rows.
	 */
	public function home_feed_new_items( int $user_id, int $after_id, string $filter = 'for-you', int $limit = self::NEW_ITEMS_LIMIT, bool $include_own = false ): array {
		global $wpdb;

		if ( $user_id <= 0 || $after_id <= 0 ) {
			return array();
		}
		if ( ! in_array( $filter, self::HOME_FILTERS, true ) ) {
			$filter = 'for-you';
		}
		$limit = max( 1, min( self::NEW_ITEMS_LIMIT, $limit ) );

		$excluded_where = $this->excluded_users_where( $user_id );

		[ $hidden_where, $hidden_params ] = $this->viewer_hidden_where( $user_id );
		[ $source_where, $source_params ] = $this->home_source_clause( $filter, $user_id );
		// The viewer's own posts skip the source blend: they are theirs to see on any filter. Not the card-type
		// rule below, or their own new event would show in a feed that leaves events out.
		$author_where = $include_own ? "( user_id = %d OR ({$source_where}) )" : "user_id <> %d AND ({$source_where})";

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQL.NotPrepared
		$rows = (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT *
				 FROM {$wpdb->prefix}bn_posts
				 WHERE status = 'published'
				   AND type <> 'announcement'
				   AND (scheduled_at IS NULL OR scheduled_at <= UTC_TIMESTAMP())
				   AND id > %d
				   AND {$author_where}
				   {$this->card_type_where( true )}
				   {$excluded_where}
				   {$hidden_where}
				 ORDER BY id DESC
				 LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
				...array_merge( array( $after_id, $user_id ), $source_params, $hidden_params, array( $limit ) )
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQL.NotPrepared

		foreach ( $rows as $row ) {
			if ( (int) $row['user_id'] === $user_id ) {
				continue; // An author seeing their own post is not an impression.
			}
			/** This action is documented in includes/Feed/FeedService.php */
			do_action( 'buddynext_post_impression', (int) $row['id'], $user_id, 'home_feed' );
		}

		return $rows;
	}

	/**
	 * GET /feed/home?since=<post id>: the posts that arrived after the newest one the client holds.
	 *
	 * The same rows as the new-posts pill (home_feed_new_items(), primary-key range, bounded), the viewer's
	 * own new posts included, built into a page like home_feed() so the REST enrichment is identical.
	 * `has_more` is true when a full batch came back: more may be waiting, and the client reloads from the top.
	 *
	 * @since 1.3.5
	 *
	 * @param int    $user_id  Viewing user ID.
	 * @param int    $since_id Newest post id the client holds.
	 * @param string $filter   Filter slug: for-you | following | spaces | network.
	 * @return array{items: array[], next_cursor: string|null, has_more: bool} next_cursor is always null here.
	 */
	public function home_feed_since( int $user_id, int $since_id, string $filter = 'for-you' ): array {
		$rows             = $this->home_feed_new_items( $user_id, $since_id, $filter, self::NEW_ITEMS_LIMIT, true );
		$page             = $this->paginate( $rows, self::NEW_ITEMS_LIMIT, $user_id );
		$page['has_more'] = count( $rows ) >= self::NEW_ITEMS_LIMIT;

		return $page;
	}

	/**
	 * The newest published post id in one Space (any author), the starting point of its "new posts" pill.
	 *
	 * @param int $space_id Space ID.
	 * @return int Newest post id, or 0 when the Space has none.
	 */
	public function space_feed_watermark( int $space_id ): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COALESCE(MAX(id), 0) FROM {$wpdb->prefix}bn_posts WHERE space_id = %d AND status = 'published'", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$space_id
			)
		);
	}

	/**
	 * The newest published post id in one Space, and how many newer than $after_id exist.
	 *
	 * Feeds the "N new posts" pill on a Space page. The caller has already checked the viewer may see the Space.
	 * Counts a bounded window (NEW_COUNT_CAP + 1 rows) on the space_feed index, like the home feed does.
	 *
	 * @param int $user_id  Viewing user ID.
	 * @param int $space_id Space ID.
	 * @param int $after_id Count posts with an id above this one; 0 returns only the newest id.
	 * @return array{count:int,newest_id:int}
	 */
	public function space_feed_new_count( int $user_id, int $space_id, int $after_id ): array {
		global $wpdb;

		$cache_key = "space_new_count_{$user_id}_{$space_id}_{$after_id}{$this->card_type}";
		$cached    = wp_cache_get( $cache_key, self::CACHE_GROUP );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		$excluded_where                   = $this->excluded_users_where( $user_id, $space_id );
		[ $hidden_where, $hidden_params ] = $this->viewer_hidden_where( $user_id );
		[ $audience, $audience_params ]   = $this->post_audience_clause( $user_id );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQL.NotPrepared
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT COUNT(*) AS new_count, COALESCE(MAX(id), %d) AS newest_id
				 FROM (
				     SELECT id
				     FROM {$wpdb->prefix}bn_posts
				     WHERE space_id = %d
				       AND status = 'published'
				       AND (scheduled_at IS NULL OR scheduled_at <= UTC_TIMESTAMP())
				       AND id > %d
				       AND user_id <> %d
				       {$this->card_type_where( false )}
				       {$excluded_where}
				       {$hidden_where}
				       AND {$audience}
				     ORDER BY id DESC
				     LIMIT %d
				 ) AS bounded", // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
				...array_merge( array( $after_id, $space_id, $after_id, $user_id ), $hidden_params, $audience_params, array( self::NEW_COUNT_CAP + 1 ) )
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQL.NotPrepared

		$result = array(
			'count'     => isset( $row['new_count'] ) ? (int) $row['new_count'] : 0,
			'newest_id' => isset( $row['newest_id'] ) ? (int) $row['newest_id'] : $after_id,
		);
		wp_cache_set( $cache_key, $result, self::CACHE_GROUP, self::NEW_COUNT_TTL );

		return $result;
	}

	/**
	 * Count home-feed posts newer than a client-known id (Free new-posts pill).
	 *
	 * Powers the 60s poll behind the `/activity` "N new posts" pill. Counts only
	 * published, non-scheduled posts in the viewer's source blend (reusing
	 * {@see self::home_source_clause()}) whose id is greater than $after_id, and
	 * always excludes the viewer's own posts so the pill never fires on the
	 * member's own submission (the composer already inserts those locally).
	 *
	 * The count is CLAMPED to {@see self::NEW_COUNT_CAP} + 1 — a bound that is
	 * enforced in the SQL, not merely applied to the result. (This docblock claimed
	 * the clamp long before any code did it: the query was an unbounded COUNT(*)
	 * over the member's whole backlog, so the pill printed things like "5250 new
	 * posts" and the scan grew with every post the member missed.)
	 *
	 * Also returns the newest visible id so the poll can advance its watermark
	 * without a second query.
	 *
	 * Degrades to a zero count for logged-out callers (no source blend).
	 *
	 * @param int    $user_id  Viewing user ID.
	 * @param int    $after_id Highest post id the client has already rendered.
	 * @param string $filter   Filter slug: for-you | following | spaces | network.
	 * @return array{count:int,newest_id:int}
	 */
	public function home_feed_new_count( int $user_id, int $after_id, string $filter = 'for-you' ): array {
		global $wpdb;

		if ( $user_id <= 0 ) {
			return array(
				'count'     => 0,
				'newest_id' => $after_id,
			);
		}

		if ( ! in_array( $filter, self::HOME_FILTERS, true ) ) {
			$filter = 'for-you';
		}

		// Short-TTL memo: an open feed polls /feed/new-count on a stable after_id
		// every cycle, so without this each poll re-ran the COUNT(*). Keyed by the
		// three inputs the result depends on; time-expiry only (no event bust —
		// busting on every post at scale would defeat the cache, and a count this
		// soft tolerates up to NEW_COUNT_TTL of lag). On a site with no persistent
		// object cache this degrades to the previous per-request behaviour.
		$cache_key = "new_count_{$user_id}_{$filter}_{$after_id}{$this->card_type}";
		$cached    = wp_cache_get( $cache_key, self::CACHE_GROUP );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		$excluded_where = $this->excluded_users_where( $user_id );

		[ $hidden_where, $hidden_params ] = $this->viewer_hidden_where( $user_id );
		[ $source_where, $source_params ] = $this->home_source_clause( $filter, $user_id );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQL.NotPrepared
		// COUNT A BOUNDED WINDOW, NOT THE WHOLE TAIL.
		//
		// This was a plain COUNT(*) over every post newer than $after_id. The further
		// behind a member's watermark was, the more rows it examined — measured at
		// rows_examined=3025 on a 6k-post site, and it grows linearly with the gap.
		// So a member returning after a week on a busy community paid for a scan of
		// everything they missed, on a POLLING path, and the memo below cannot save
		// them: its key includes $after_id, so every returning member has their own.
		//
		// The inner LIMIT stops the scan at CAP + 1 rows. We only need to know
		// "how many, up to 99+" — so counting past that is work nobody reads.
		// MAX(id) over the same bounded window is still the true newest id, because
		// the window is ordered by id DESC.
		$limit = self::NEW_COUNT_CAP + 1;

		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT COUNT(*) AS new_count, COALESCE(MAX(id), %d) AS newest_id
				 FROM (
				     SELECT id
				     FROM {$wpdb->prefix}bn_posts
				     WHERE status = 'published'
				       AND (scheduled_at IS NULL OR scheduled_at <= UTC_TIMESTAMP())
				       AND id > %d
				       AND user_id <> %d
				       AND ({$source_where})
				       {$excluded_where}
				       {$hidden_where}
				     ORDER BY id DESC
				     LIMIT %d
				 ) AS bounded", // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
				...array_merge( array( $after_id, $after_id, $user_id ), $source_params, $hidden_params, array( $limit ) )
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQL.NotPrepared

		$result = array(
			'count'     => isset( $row['new_count'] ) ? (int) $row['new_count'] : 0,
			'newest_id' => isset( $row['newest_id'] ) ? (int) $row['newest_id'] : $after_id,
		);

		wp_cache_set( $cache_key, $result, self::CACHE_GROUP, self::NEW_COUNT_TTL );

		return $result;
	}

	/**
	 * The newest post id this member could see under a given filter.
	 *
	 * The pill's starting line. Without it the client seeds its watermark from the
	 * highest id among the RENDERED cards, which is only the same thing when the
	 * feed is ordered by id — and For-you is not: it is tier-ordered (own post,
	 * connections, interest spaces, then everyone else), with recency deciding only
	 * inside a tier.
	 *
	 * So a stranger's post could be the newest row in the table, rank below the
	 * fold, never appear on page one, and therefore sit ABOVE a page-derived
	 * watermark. `home_feed_new_count()` has no tier awareness, so it counted that
	 * existing post as news and the pill announced new posts on a feed nobody had
	 * posted to. Refreshing did not help either: the ranking is unchanged, so the
	 * post stayed off page one and the same pill came back.
	 *
	 * Deliberately mirrors `home_feed_new_count()`'s source, exclusion and
	 * block/mute clauses rather than approximating them with `MAX(id)` over the
	 * table: a watermark taken over a wider blend than the count uses would silence
	 * real news, and a narrower one would reintroduce the false positive on another
	 * tab. The viewer's OWN posts are included here (unlike the count, which
	 * excludes them) so that publishing does not leave the watermark behind their
	 * own newest post.
	 *
	 * @param int    $user_id Viewing user ID.
	 * @param string $filter  Filter slug: for-you | following | spaces | network.
	 * @return int Newest visible post id, or 0 when the member can see nothing.
	 */
	public function home_feed_watermark( int $user_id, string $filter = 'for-you' ): int {
		global $wpdb;

		if ( $user_id <= 0 ) {
			return 0;
		}

		if ( ! in_array( $filter, self::HOME_FILTERS, true ) ) {
			$filter = 'for-you';
		}

		$cache_key = "watermark_{$user_id}_{$filter}{$this->card_type}";
		$cached    = wp_cache_get( $cache_key, self::CACHE_GROUP );
		if ( false !== $cached ) {
			return (int) $cached;
		}

		$excluded_where = $this->excluded_users_where( $user_id );

		[ $hidden_where, $hidden_params ] = $this->viewer_hidden_where( $user_id );
		[ $source_where, $source_params ] = $this->home_source_clause( $filter, $user_id );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQL.NotPrepared
		$sql = "SELECT COALESCE(MAX(id), 0)
			 FROM {$wpdb->prefix}bn_posts
			 WHERE status = 'published'
			   AND (scheduled_at IS NULL OR scheduled_at <= UTC_TIMESTAMP())
			   AND ({$source_where})
			   {$excluded_where}
			   {$hidden_where}";

		$params = array_merge( $source_params, $hidden_params );

		$newest = (int) $wpdb->get_var(
			empty( $params ) ? $sql : $wpdb->prepare( $sql, ...$params ) // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQL.NotPrepared

		wp_cache_set( $cache_key, $newest, self::CACHE_GROUP, self::NEW_COUNT_TTL );

		return $newest;
	}

	/**
	 * Return the active site-wide announcement for a user, or null.
	 *
	 * Returns null when no published, unexpired announcement remains after
	 * filtering out the user's dismissals (stored in user_meta).
	 *
	 * @param int $user_id Viewing user ID.
	 * @return array|null Hydrated post array or null.
	 */
	public function active_announcement( int $user_id ): ?array {
		// Single enforcement point for the Announcements feature. Every consumer
		// (home-feed prepend, REST feed payload) flows through here, so gating it
		// once means no announcement surfaces anywhere when the site owner turns
		// the feature off — no per-template guards needed.
		if ( ! buddynext_feature_enabled( 'announcements' ) ) {
			return null;
		}

		$dismissed = self::dismissed_announcement_ids( $user_id );
		$ids       = $this->announcement_ids( null );

		// Priority: if the owner has featured a specific announcement (via the
		// Announcements admin), it leads the home feed as long as it is still a live
		// site-wide announcement the viewer hasn't dismissed. This is what stops a
		// newer announcement from silently displacing the one the owner wants on top;
		// with nothing featured we fall through to "newest active wins".
		//
		// The featured id is looked for in the candidate list rather than fetched with
		// its own query: being in that list IS the "still a live site-wide announcement"
		// test the separate query was doing, and live_announcement_row() re-checks the
		// rest. One less query on the busiest page on the site.
		$featured_id = (int) get_option( 'buddynext_featured_announcement', 0 );

		if ( $featured_id > 0
			&& ! in_array( $featured_id, $dismissed, true )
			&& in_array( $featured_id, $ids, true )
		) {
			$featured = $this->live_announcement_row( $featured_id );

			if ( null !== $featured ) {
				return $this->post_service->hydrate( $featured );
			}
		}

		return $this->first_visible_announcement( $ids, $dismissed );
	}

	/**
	 * Return the active announcement for a single space (or null).
	 *
	 * Space-scoped announcements never surface in the home feed (active_announcement
	 * filters space_id IS NULL); they show at the top of their own space instead.
	 * Respects the same dismissals + expiry + feature gate.
	 *
	 * @param int $space_id Space to check.
	 * @param int $user_id  Viewing user ID.
	 * @return array|null Hydrated post array or null.
	 */
	public function space_announcement( int $space_id, int $user_id ): ?array {
		if ( $space_id <= 0 || ! buddynext_feature_enabled( 'announcements' ) ) {
			return null;
		}

		return $this->first_visible_announcement(
			$this->announcement_ids( $space_id ),
			self::dismissed_announcement_ids( $user_id )
		);
	}

	/**
	 * Invalidate EVERY cached announcement id list, site-wide and per space, in O(1).
	 *
	 * Called from every write that can add or remove an announcement. A version bump is
	 * used rather than deleting individual keys because the writer usually does not know
	 * which scope it touched — PostService::end_announcement() has a post id and nothing
	 * else — and a bust that depends on the writer knowing the right key is a bust that
	 * eventually targets the wrong one.
	 *
	 * @return void
	 */
	public static function flush_announcement_ids(): void {
		CacheService::set_last_changed( self::CACHE_GROUP, 'announcement_ids' );
	}

	/**
	 * Ids of the announcements that could currently show in a scope, newest first.
	 *
	 * Only IDS are cached, never the rows. Everything that decides whether an
	 * announcement is still showable — status, is_announcement, expiry, deletion — is
	 * re-read per id through PostService::get(), which has its own cache and is busted on
	 * every post write. So a stale id list can only ever MISS a brand-new announcement
	 * (which the version bump on create prevents); it can never resurrect one that was
	 * ended, expired, or deleted. Caching the rows would have been able to do exactly
	 * that, and an announcement that will not go away is worse than one that arrives a
	 * moment late.
	 *
	 * @param int|null $space_id Space scope, or null for the site-wide announcements.
	 * @return array<int, int>
	 */
	private function announcement_ids( ?int $space_id ): array {
		$scope     = null === $space_id ? 'site' : 'space_' . $space_id;
		$cache_key = 'ann_ids_v' . CacheService::last_changed( self::CACHE_GROUP, 'announcement_ids' ) . '_' . $scope;
		$cached    = wp_cache_get( $cache_key, self::CACHE_GROUP );

		if ( is_array( $cached ) ) {
			return $cached;
		}

		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		if ( null === $space_id ) {
			$ids = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT id FROM {$wpdb->prefix}bn_posts
					 WHERE is_announcement = 1
					   AND type = 'announcement'
					   AND status = 'published'
					   AND space_id IS NULL
					 ORDER BY created_at DESC
					 LIMIT %d",
					self::ANNOUNCEMENT_CANDIDATES
				)
			);
		} else {
			$ids = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT id FROM {$wpdb->prefix}bn_posts
					 WHERE is_announcement = 1
					   AND type = 'announcement'
					   AND status = 'published'
					   AND space_id = %d
					 ORDER BY created_at DESC
					 LIMIT %d",
					$space_id,
					self::ANNOUNCEMENT_CANDIDATES
				)
			);
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		$ids = array_map( 'intval', (array) $ids );

		wp_cache_set( $cache_key, $ids, self::CACHE_GROUP, self::ANNOUNCEMENT_TTL );

		return $ids;
	}

	/**
	 * The newest announcement in the list that this viewer should actually see.
	 *
	 * The dismissal filter used to live INSIDE the SQL, under a LIMIT 1 — which means it
	 * was never "show the newest announcement unless dismissed", it was "show the newest
	 * announcement the viewer has not dismissed". Those differ: a member who dismissed
	 * the newest one is supposed to fall through to the one below it, not to nothing. So
	 * the candidates are walked here in the same order, and the first survivor wins.
	 *
	 * Expiry is re-checked here rather than in SQL, so an announcement that expires while
	 * the id list is cached disappears at the correct moment instead of at the TTL.
	 *
	 * @param array<int, int> $ids       Candidate announcement ids, newest first.
	 * @param array<int, int> $dismissed Announcement ids this viewer dismissed.
	 * @return array<string, mixed>|null
	 */
	private function first_visible_announcement( array $ids, array $dismissed ): ?array {
		foreach ( $ids as $id ) {
			if ( in_array( (int) $id, $dismissed, true ) ) {
				continue;
			}

			$row = $this->live_announcement_row( (int) $id );

			if ( null !== $row ) {
				return $this->post_service->hydrate( $row );
			}
		}

		return null;
	}

	/**
	 * Re-read one announcement and say whether it is still live.
	 *
	 * Read through PostService::get() (cached, and busted on every post write) so an
	 * ended, unpublished, deleted or expired announcement is filtered out immediately,
	 * however stale the id list is.
	 *
	 * @param int $post_id Announcement post id.
	 * @return array<string, mixed>|null Row when it is still showable, null otherwise.
	 */
	private function live_announcement_row( int $post_id ): ?array {
		$row = $this->post_service->get( $post_id );

		if ( ! is_array( $row ) ) {
			return null;
		}

		if ( 1 !== (int) ( $row['is_announcement'] ?? 0 )
			|| 'announcement' !== (string) ( $row['type'] ?? '' )
			|| 'published' !== (string) ( $row['status'] ?? '' )
			|| ! empty( $row['is_deleted'] )
		) {
			return null;
		}

		$expires = (string) ( $row['site_pin_expires_at'] ?? '' );

		if ( '' !== $expires && strtotime( $expires . ' UTC' ) <= time() ) {
			return null;
		}

		return $row;
	}

	/**
	 * List every announcement (any status) for the admin management surface.
	 *
	 * Returns raw rows (newest first) so the admin can compute active / scheduled /
	 * expired without hydrating the full post payload.
	 *
	 * Matched on type alone: before 1.2.4, ending an announcement from its card
	 * cleared is_announcement, so those rows would otherwise never show here.
	 * type leads the link_lookup index.
	 *
	 * @param int $limit Max rows (1-500).
	 * @return array<int,array<string,mixed>>
	 */
	public function list_all_announcements( int $limit = 100 ): array {
		global $wpdb;
		$limit = max( 1, min( 500, $limit ) );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, user_id, space_id, content, status, created_at, site_pin_expires_at, scheduled_at
				 FROM {$wpdb->prefix}bn_posts
				 WHERE type = 'announcement'
				 ORDER BY created_at DESC
				 LIMIT %d",
				$limit
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * End an announcement now (expire it) without deleting the post.
	 *
	 * Sets site_pin_expires_at to the current time so active_announcement() /
	 * space_announcement() stop surfacing it; the post itself stays in the feed.
	 * Clears the featured pointer if it named this announcement.
	 *
	 * @param int $post_id Announcement post ID.
	 * @return bool
	 */
	public function end_announcement_now( int $post_id ): bool {
		if ( $post_id <= 0 ) {
			return false;
		}
		// One writer for the row (PostService); this adds what ending means for the
		// whole community: the featured pointer and every cached home feed.
		$updated = $this->post_service->end_announcement( $post_id );

		if ( (int) get_option( 'buddynext_featured_announcement', 0 ) === $post_id ) {
			delete_option( 'buddynext_featured_announcement' );
		}

		// Ending an announcement changes what every home feed shows, so the cached feeds
		// have to go — exactly as they do when an announcement is PUBLISHED. Without this
		// the announcement stays pinned to the top of the community's feed after the owner
		// has ended it, which is the one moment they most need it gone (they usually end
		// an announcement because it is wrong or no longer true). Busted here, at the
		// write, so both callers — the admin screen and the REST route — are covered.
		// PostService::end_announcement() already drops the post's cached row and the
		// cached announcement candidate lists.
		$this->flush_all_home_caches();

		return $updated;
	}

	/**
	 * Return the array of announcement post IDs this user has dismissed.
	 *
	 * @param int $user_id Viewing user ID.
	 * @return int[]
	 */
	public static function dismissed_announcement_ids( int $user_id ): array {
		if ( $user_id <= 0 ) {
			return array();
		}
		$raw = get_user_meta( $user_id, self::DISMISSED_ANNOUNCEMENTS_META, true );
		if ( ! is_array( $raw ) ) {
			return array();
		}
		return array_values( array_unique( array_map( 'intval', $raw ) ) );
	}

	/**
	 * Mark an announcement as dismissed for a user (idempotent).
	 *
	 * @param int $user_id Viewing user ID.
	 * @param int $post_id Announcement post ID.
	 * @return void
	 */
	public static function dismiss_announcement( int $user_id, int $post_id ): void {
		if ( $user_id <= 0 || $post_id <= 0 ) {
			return;
		}
		$dismissed   = self::dismissed_announcement_ids( $user_id );
		$dismissed[] = $post_id;
		$dismissed   = array_values( array_unique( $dismissed ) );

		// Cap the list so it cannot grow without bound (post deletion cannot
		// efficiently prune every dismisser's usermeta, so keep only the most
		// recent ids — older ones are for announcements that can no longer surface).
		if ( count( $dismissed ) > self::MAX_DISMISSED_ANNOUNCEMENTS ) {
			$dismissed = array_slice( $dismissed, -self::MAX_DISMISSED_ANNOUNCEMENTS );
		}

		update_user_meta( $user_id, self::DISMISSED_ANNOUNCEMENTS_META, $dismissed );
	}

	/**
	 * Invalidate one user's first-page home feed cache.
	 *
	 * Used when a per-user change (e.g. dismissing an announcement) must reflect
	 * immediately rather than after the 30s page-1 TTL. No-op when the feed cache
	 * is disabled.
	 *
	 * @param int $user_id User whose home feed cache to bust.
	 * @return void
	 */
	public function flush_home_cache( int $user_id ): void {
		$this->cache?->invalidate_writer( $user_id );
	}

	/**
	 * Invalidate every user's first-page home feed cache at once.
	 *
	 * Used for site-wide changes (e.g. ending an announcement) so the change is
	 * visible to everyone immediately instead of after the 30s TTL.
	 *
	 * @return void
	 */
	public function flush_all_home_caches(): void {
		$this->cache?->invalidate_all_users();
	}

	/**
	 * Return the profile feed for a given user as seen by a viewer.
	 *
	 * Suspended and shadow-banned users' posts are hidden from every other viewer
	 * at the data layer rather than relying on template-level checks. The owner
	 * still sees their own (excluded_users_where): a shadow ban is meant to go
	 * unnoticed.
	 *
	 * @param int         $profile_user_id  User whose posts to show.
	 * @param int         $viewer_id        Viewing user ID (0 = anonymous).
	 * @param string|null $cursor           Pagination cursor.
	 * @param int         $per_page         Posts per page.
	 * @return array{items: array[], next_cursor: string|null}
	 */
	public function profile_feed( int $profile_user_id, int $viewer_id, ?string $cursor = null, int $per_page = self::DEFAULT_LIMIT ): array {
		$per_page = max( 1, min( $per_page, self::MAX_PER_PAGE ) );

		// Private-account gate FIRST, and deliberately OUTSIDE the cache. The owner sees
		// themselves; admins see everything; otherwise only approved followers see posts.
		// Running it on every request -- never from a cached value -- is what makes a
		// privacy flip take effect immediately: the moment the owner goes private (or drops
		// a follower), the very next request is denied here and never reaches the cached
		// feed. A denied viewer returns the empty payload and touches no cache at all.
		if ( $viewer_id !== $profile_user_id
			&& ! user_can( $viewer_id, 'manage_options' )
			&& ! buddynext_service( 'privacy' )->can_view_activity( $viewer_id, $profile_user_id )
		) {
			return array(
				'items'       => array(),
				'next_cursor' => null,
				'private'     => true,
			);
		}

		// Page-1 cache wrap (A9). First page only; the viewer is in the key so block/mute
		// scoping never leaks across viewers. The owner's post create/delete busts this via
		// invalidate_writer (the profile version salt), so a new post shows for every
		// allowed viewer at once. Same no-live-Pro-filter caveat as the space feed.
		if ( null !== $this->cache && null === $cursor && $profile_user_id > 0 && '' === $this->card_type ) {
			$key   = $this->cache->profile_page_1_key( $profile_user_id, $viewer_id, $per_page );
			$cache = $this->cache;
			return (array) $cache->get(
				$key,
				FeedCache::GROUP_USER,
				FeedCache::TTL_HOME_PAGE_1,
				fn() => $this->profile_feed_uncached( $profile_user_id, $viewer_id, null, $per_page )
			);
		}

		return $this->profile_feed_uncached( $profile_user_id, $viewer_id, $cursor, $per_page );
	}

	/**
	 * Uncached profile feed query — internal callee of profile_feed().
	 *
	 * The privacy gate lives in the public wrapper, not here: this is only ever reached
	 * once the viewer is already allowed to see the profile's activity.
	 *
	 * @param int         $profile_user_id Profile owner.
	 * @param int         $viewer_id       Viewer.
	 * @param string|null $cursor          Pagination cursor.
	 * @param int         $per_page        Page size.
	 * @return array{items: array[], next_cursor: string|null}
	 */
	private function profile_feed_uncached( int $profile_user_id, int $viewer_id, ?string $cursor = null, int $per_page = self::DEFAULT_LIMIT ): array {
		global $wpdb;

		$per_page = max( 1, min( $per_page, self::MAX_PER_PAGE ) );

		/**
		 * Filter the query args before SQL is built for the profile feed.
		 *
		 * Use this filter to modify pagination or inject scope-specific IDs before
		 * the database query executes. Pro can use it for tier-based filtering.
		 *
		 * @since 1.0.0
		 *
		 * @param array  $args      Query args: per_page, cursor, profile_user_id.
		 * @param string $scope     Feed scope — always 'profile' for this method.
		 * @param int    $viewer_id Viewing user ID.
		 */
		$query_args = apply_filters(
			'buddynext_feed_query_args',
			array(
				'per_page'        => $per_page,
				'cursor'          => $cursor,
				'profile_user_id' => $profile_user_id,
			),
			'profile',
			$viewer_id
		);

		$per_page = max( 1, min( (int) ( $query_args['per_page'] ?? $per_page ), self::MAX_PER_PAGE ) );

		// Additive audience: public, plus followers-only if the viewer follows the
		// owner, plus connections-only if they are an accepted connection — so a
		// connection sees a 'connections' post on the author's profile, not just
		// in the Network feed. See profile_privacy_clause().
		$privacy_clause = $this->profile_privacy_clause( $viewer_id, $profile_user_id );
		$privacy_params = array();

		// Space privacy wins: the owner's post that lives in a PRIVATE/SECRET space
		// must not surface on their profile to a viewer who is not a member of that
		// space, whatever the post's own privacy is (card 10312981296). Non-space and
		// open-space posts are unaffected; the owner still sees their own.
		[ $space_where, $space_params ] = $this->readable_space_where( $viewer_id );

		$cursor_where   = $this->cursor_where( $cursor );
		$excluded_where = $this->excluded_users_where( $viewer_id );

		// Apply the canonical viewer block/mute exclusion — the same gate home_feed
		// and explore_feed use — so a profile owner the viewer has blocked or muted
		// does not leak posts onto their own profile feed (self-block is impossible,
		// so the owner viewing their own profile is unaffected).
		[ $hidden_where, $hidden_params ] = $this->viewer_hidden_where( $viewer_id );

		// $privacy_clause is a hardcoded SQL constant — safe.
		// $cursor_where is either '' or the single hardcoded SQL constant — safe.
		// $excluded_where contains only table/column names — no user data, safe.
		// $hidden_where is the canonical viewer-scoped exclusion (blocks, mutes, and
		// posts this viewer reported); its params are bound below.
		//
		// status = 'published' is not decoration. Every other feed query in this
		// class has always carried it; the profile feed was the one that did not,
		// so it returned whatever status a row happened to hold. Measured on a
		// dev site: a post held by pre-moderation and a post the author had
		// DELETED were both returned to another member viewing the profile.
		//
		// That made pre-moderation ornamental on this surface — the hold kept a
		// post out of the home and space feeds and left it fully readable on the
		// author's profile — and it meant "delete" did not remove a post from the
		// place people are most likely to look for it.
		//
		// Scheduled posts were already covered, by the scheduled_at clause below
		// rather than by status, which is why the omission never showed up there.
		// (Basecamp 10239861865 — found while building the Pending tab, which is
		// where a held post is supposed to be visible, and only to its author.)
		//
		// A post hidden by reports ('under_review') stays out of everyone's view
		// except its author's: on their own profile they still see it, labelled, as
		// a comment in the same state already is. Without that it simply vanished,
		// with no word of why, and members reposted it (card 10393122331).
		$status_where = ( $viewer_id > 0 && $viewer_id === $profile_user_id )
			? "status IN ( 'published', 'under_review' )"
			: "status = 'published'";

		// Pins: only the ones actually shown above the list are left out of it.
		// Leaving out every pinned post made any pin beyond the shown ones appear
		// in neither place (card 10392935152). A member who holds more pins than
		// the top section shows, from before the ceiling, keeps them here by date.
		// One card type has no pinned section, so a pinned card stays in the list.
		$shown_pins = '' !== $this->card_type ? array() : array_map(
			static fn( array $pin ): int => (int) $pin['id'],
			$this->profile_pinned_posts( $profile_user_id, $viewer_id )
		);
		$pins_where = $shown_pins ? 'AND id NOT IN ( ' . implode( ',', $shown_pins ) . ' )' : '';

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		$sql = $wpdb->prepare(
			"SELECT * FROM {$wpdb->prefix}bn_posts
			 WHERE user_id = %d
			   AND {$status_where}
			   {$pins_where}
			   {$this->card_type_where( false )}
			   {$privacy_clause}
			   {$space_where}
			   AND (scheduled_at IS NULL OR scheduled_at <= UTC_TIMESTAMP())
			   {$excluded_where}
			   {$hidden_where}
			   {$cursor_where}
			 ORDER BY created_at DESC, id DESC
			 LIMIT %d",
			...array_merge( array( $profile_user_id ), $privacy_params, $space_params, $hidden_params, $this->cursor_params( $cursor ), array( $per_page + 1 ) )
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

		// $sql was fully prepared by $wpdb->prepare() in the block above.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
		$rows = $wpdb->get_results( $sql, ARRAY_A );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared

		$result = $this->paginate( (array) $rows, $per_page, $viewer_id );

		/**
		 * Fire an impression event for each post shown in the profile feed.
		 *
		 * Only fires when the viewer is a logged-in user (viewer_id > 0).
		 * Use: Pro post-reach analytics.
		 *
		 * @since 1.0.0
		 *
		 * @param int    $post_id   Post ID.
		 * @param int    $viewer_id Viewing user ID.
		 * @param string $surface   Feed surface — always 'profile_feed' here.
		 */
		if ( $viewer_id > 0 ) {
			foreach ( $result['items'] as $item ) {
				do_action( 'buddynext_post_impression', (int) $item['id'], $viewer_id, 'profile_feed' );
			}
		}

		/**
		 * Filter the profile feed items immediately before they are returned.
		 *
		 * Allows Pro to rerank or remove items. The default value preserves the
		 * existing SQL-ordered result set.
		 *
		 * @since 1.0.0
		 *
		 * @param array  $items     Paginated item array (hydrated post arrays).
		 * @param string $scope     Feed scope — always 'profile' for this method.
		 * @param int    $viewer_id Viewing user ID.
		 * @param array  $args      Original query args passed to profile_feed().
		 */
		$result['items'] = apply_filters(
			'buddynext_feed_items',
			$result['items'],
			'profile',
			$viewer_id,
			array(
				'per_page'        => $per_page,
				'cursor'          => $cursor,
				'profile_user_id' => $profile_user_id,
			)
		);

		return $result;
	}

	/**
	 * The profile owner's own pinned posts, hydrated and newest-first.
	 *
	 * Pinning is profile-only: a member pins their own posts to the top of their
	 * profile (is_pinned = 1 AND space_id IS NULL). The rows returned here are
	 * excluded from profile_feed_uncached()'s chronological query, so a shown pin
	 * lives in exactly one place and never doubles up or reappears on load-more.
	 *
	 * At most PostService::PIN_CEILING are shown. Pinned posts are an introduction,
	 * not a wall: a profile has to get to what the member posted lately (owner
	 * decision 2026-10-11).
	 *
	 * This list is viewer-scoped: it applies the SAME privacy and block/mute gate
	 * as profile_feed() so a followers-only post pinned
	 * to a profile never leaks to a non-follower. Because the row count is tiny (the
	 * per-user pin limit) and the result is viewer-specific, it is queried live
	 * rather than cached — the user_id index makes this a single cheap lookup.
	 *
	 * The caller is responsible for the higher-level "can this viewer see the
	 * profile at all" gate (profile_feed() runs it); by the time pins are fetched
	 * the viewer is already allowed to see the profile's activity.
	 *
	 * @param int $profile_user_id Profile owner.
	 * @param int $viewer_id       Viewing user ID.
	 * @param int $limit           Maximum pins to return (clamped to the pin ceiling).
	 * @return array<int,array<string,mixed>> Hydrated pinned post rows, newest first.
	 */
	public function profile_pinned_posts( int $profile_user_id, int $viewer_id, int $limit = PostService::PIN_CEILING ): array {
		if ( $profile_user_id <= 0 ) {
			return array();
		}

		$limit = max( 1, min( $limit, PostService::PIN_CEILING ) );

		// Same additive audience as the profile feed — a pinned 'connections' post
		// must be visible to the author's connections, not hidden from the very
		// people it was pinned for. See profile_privacy_clause().
		$privacy_clause = $this->profile_privacy_clause( $viewer_id, $profile_user_id );

		$excluded_where = $this->excluded_users_where( $viewer_id );

		[ $hidden_where, $hidden_params ] = $this->viewer_hidden_where( $viewer_id );

		global $wpdb;
		// $privacy_clause is a hardcoded SQL constant — safe.
		// $excluded_where contains only table/column names — no user data, safe.
		// The status rule of the list under it: a pin is a published post. One
		// hidden by reports stays visible to its author alone (with its label), and
		// to nobody else; a held or draft post is never shown as a pin. Without
		// this a post taken down by reports stayed at the top of the profile.
		$pin_status_where = ( $viewer_id > 0 && $viewer_id === $profile_user_id )
			? "status IN ('published', 'under_review')"
			: "status = 'published'";

		// $hidden_where is the canonical viewer-scoped exclusion (blocks, mutes, and
		// posts this viewer reported); its params are bound below.
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT id FROM {$wpdb->prefix}bn_posts
				 WHERE user_id = %d
				   AND space_id IS NULL
				   AND is_pinned = 1
				   AND {$pin_status_where}
				   {$privacy_clause}
				   AND (scheduled_at IS NULL OR scheduled_at <= UTC_TIMESTAMP())
				   {$excluded_where}
				   {$hidden_where}
				 ORDER BY created_at DESC
				 LIMIT %d",
				...array_merge( array( $profile_user_id ), $hidden_params, array( $limit ) )
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		$posts = array();

		foreach ( array_map( 'intval', (array) $ids ) as $id ) {
			$row = $this->post_service->get( $id );

			if ( ! is_array( $row )
				|| empty( $row['is_pinned'] )
				|| ! empty( $row['space_id'] )
				|| ! empty( $row['is_deleted'] )
				|| $this->post_service->media_withdrawn_from( $row, $viewer_id )
			) {
				continue;
			}

			$posts[] = $this->post_service->hydrate( $row );
		}

		return $posts;
	}

	/**
	 * Return the feed for a given space (published, non-scheduled posts only).
	 *
	 * Access control (space membership) is the caller's responsibility. Posts
	 * authored by suspended or shadow-banned users are always excluded, and the
	 * canonical viewer block/mute exclusion is applied so a blocked or muted
	 * co-member's posts never render in the space feed.
	 *
	 * @param int         $space_id  Space whose posts to show.
	 * @param int         $viewer_id Viewing user ID (reserved for future access checks).
	 * @param string|null $cursor    Pagination cursor.
	 * @param int         $per_page  Posts per page.
	 * @param string      $type      Only posts of this type ('' = every type). The
	 *                               Space Blog tab passes 'article'; the query then
	 *                               runs on the space_type_feed index.
	 * @return array{items: array[], next_cursor: string|null}
	 */
	public function space_feed( int $space_id, int $viewer_id, ?string $cursor = null, int $per_page = self::DEFAULT_LIMIT, string $type = '' ): array {
		/**
		 * Filter whether this viewer may read the space's posts at all.
		 *
		 * Free always allows: a space's own type already decides who can see it,
		 * and this seam exists for Pro's plan gating, which Free knows nothing
		 * about. Pro answers false when the space carries a `required_ability` the
		 * viewer does not hold, which is what stops a paywalled space rendering
		 * its posts underneath the upgrade prompt.
		 *
		 * Deliberately ABOVE the page-1 cache. A denial must never be written to
		 * the cache or served from it: short-circuiting here means a member who
		 * later buys the plan has no poisoned empty page waiting for them, and a
		 * member who loses it is refused immediately rather than at TTL. It is
		 * also the answer to the warning below about entitlement-dependent
		 * filters — the entitlement decides whether we reach the cache at all,
		 * rather than changing what gets stored in it.
		 *
		 * @since 1.1.5
		 *
		 * @param bool $can       Whether the viewer may read this space's posts.
		 * @param int  $space_id  Space being read.
		 * @param int  $viewer_id Viewer, 0 for logged out.
		 */
		if ( ! apply_filters( 'buddynext_can_view_space_content', true, $space_id, $viewer_id ) ) {
			return array(
				'items'       => array(),
				'next_cursor' => null,
			);
		}

		// Page-1 cache wrap (A9). Only the first page is cached (cursor null); deeper pages
		// are keyset-paginated and each cursor is a unique position, so caching them buys
		// nothing. The key carries the VIEWER, so one member's block/mute scoping never
		// leaks into another's feed. See FeedCache::space_page_1_key.
		//
		// Nothing in Pro currently hooks buddynext_feed_query_args / buddynext_feed_items,
		// so the result is a pure function of (space, viewer, page) plus content. If a
		// future Pro filter makes it depend on the viewer's ENTITLEMENTS, it must bump a
		// version on entitlement change (or accept the <=TTL lag), because the key cannot
		// see inside an arbitrary filter.
		// A typed page (the Blog tab) is not cached: one indexed read, and the cache
		// key has no room for the type.
		if ( null !== $this->cache && null === $cursor && $space_id > 0 && '' === $type && '' === $this->card_type ) {
			$key   = $this->cache->space_page_1_key( $space_id, $viewer_id, $per_page );
			$cache = $this->cache;
			return (array) $cache->get(
				$key,
				FeedCache::GROUP_USER,
				FeedCache::TTL_HOME_PAGE_1,
				fn() => $this->space_feed_uncached( $space_id, $viewer_id, null, $per_page )
			);
		}

		return $this->space_feed_uncached( $space_id, $viewer_id, $cursor, $per_page, $type );
	}

	/**
	 * Uncached space feed query — internal callee of space_feed().
	 *
	 * @param int         $space_id  Space.
	 * @param int         $viewer_id Viewer.
	 * @param string|null $cursor    Pagination cursor.
	 * @param int         $per_page  Page size.
	 * @param string      $type      Only posts of this type ('' = every type).
	 * @return array{items: array[], next_cursor: string|null}
	 */
	private function space_feed_uncached( int $space_id, int $viewer_id, ?string $cursor = null, int $per_page = self::DEFAULT_LIMIT, string $type = '' ): array {
		global $wpdb;

		$per_page       = min( $per_page, self::MAX_PER_PAGE );
		$cursor_where   = $this->cursor_where( $cursor );
		$excluded_where = $this->excluded_users_where( $viewer_id, $space_id );

		// Apply the canonical viewer block/mute exclusion — the same gate home_feed
		// and explore_feed use — so a co-member the viewer has blocked or muted does
		// not leak posts into a shared space feed.
		[ $hidden_where, $hidden_params ] = $this->viewer_hidden_where( $viewer_id );

		/**
		 * Filter the query args before SQL is built for the space feed.
		 *
		 * Use this filter to modify pagination or inject scope-specific IDs before
		 * the database query executes. Pro can use it for tier-based filtering.
		 *
		 * @since 1.0.0
		 *
		 * @param array  $args      Query args: per_page, cursor, space_id.
		 * @param string $scope     Feed scope — always 'space' for this method.
		 * @param int    $viewer_id Viewing user ID.
		 */
		$query_args = apply_filters(
			'buddynext_feed_query_args',
			array(
				'per_page' => $per_page,
				'cursor'   => $cursor,
				'space_id' => $space_id,
			),
			'space',
			$viewer_id
		);

		$per_page = max( 1, min( (int) ( $query_args['per_page'] ?? $per_page ), self::MAX_PER_PAGE ) );

		// Privacy gate, in SQL so pagination stays exact. The space scope alone would
		// list a post made INTO this space with a narrowed audience (connections /
		// followers / private) with its full body to every member — the single entry
		// points 403'd but the feed card printed the content (card 10264292078). The
		// audience predicate is the SAME one the home 'spaces' blend uses
		// (post_audience_clause), so both surfaces gate a post identically. Gating in
		// SQL (rather than filtering the fetched page) keeps the per_page+1 "has more"
		// sentinel honest — a page full of narrowed posts cannot truncate pagination.
		[ $audience_where, $audience_params ] = $this->post_audience_clause( $viewer_id );

		$type_where  = '' !== $type ? 'AND type = %s' : '';
		$type_params = '' !== $type ? array( $type ) : array();

		// $cursor_where and $excluded_where contain only table/column names — no user data, safe.
		// $hidden_where is the canonical viewer-scoped exclusion (blocks, mutes, and
		// posts this viewer reported); its params are bound below.
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		$sql = $wpdb->prepare(
			"SELECT * FROM {$wpdb->prefix}bn_posts
			 WHERE space_id = %d
			   {$type_where}
			   {$this->card_type_where( false )}
			   AND status = 'published'
			   AND {$audience_where}
			   AND (scheduled_at IS NULL OR scheduled_at <= UTC_TIMESTAMP())
			   {$excluded_where}
			   {$hidden_where}
			   {$cursor_where}
			 ORDER BY created_at DESC, id DESC
			 LIMIT %d",
			...array_merge( array( $space_id ), $type_params, $audience_params, $hidden_params, $this->cursor_params( $cursor ), array( $per_page + 1 ) )
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

		// $sql was fully prepared by $wpdb->prepare() in the block above.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
		$rows = (array) $wpdb->get_results( $sql, ARRAY_A );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared

		$result = $this->paginate( $rows, $per_page, $viewer_id );

		/**
		 * Fire an impression event for each post shown in the space feed.
		 *
		 * Only fires when the viewer is a logged-in user (viewer_id > 0).
		 * Use: Pro post-reach analytics.
		 *
		 * @since 1.0.0
		 *
		 * @param int    $post_id   Post ID.
		 * @param int    $viewer_id Viewing user ID.
		 * @param string $surface   Feed surface — always 'space_feed' here.
		 */
		if ( $viewer_id > 0 ) {
			foreach ( $result['items'] as $item ) {
				do_action( 'buddynext_post_impression', (int) $item['id'], $viewer_id, 'space_feed' );
			}
		}

		/**
		 * Filter the space feed items immediately before they are returned.
		 *
		 * Allows Pro to rerank or remove items. The default value preserves the
		 * existing SQL-ordered result set.
		 *
		 * @since 1.0.0
		 *
		 * @param array  $items     Paginated item array (hydrated post arrays).
		 * @param string $scope     Feed scope — always 'space' for this method.
		 * @param int    $viewer_id Viewing user ID.
		 * @param array  $args      Original query args passed to space_feed().
		 */
		$result['items'] = apply_filters(
			'buddynext_feed_items',
			$result['items'],
			'space',
			$viewer_id,
			array(
				'per_page' => $per_page,
				'cursor'   => $cursor,
				'space_id' => $space_id,
			)
		);

		return $result;
	}

	/**
	 * Shared SQL guard for the public Explore surface — used by the deck query AND
	 * the Explore pulse count so the stat always matches what the grid shows.
	 *
	 * Excludes reshares (amplification, not original discovery content; the Explore
	 * card cannot dereference shared_post_id), authorless rows (a deleted account
	 * otherwise renders as "Community member"), rows with nothing to show (no
	 * text, media, poll, or link), and document posts by default: Explore is the
	 * public discovery deck, a file has nothing to look at there, and it belongs
	 * next to its space (space feed and Files tab), where it still shows (owner
	 * decision 2026-09-27, card 10344283332).
	 *
	 * @return string A leading-" AND " WHERE fragment (excluded types bound via prepare).
	 */
	public function explore_renderable_where(): string {
		global $wpdb;

		/**
		 * Post types left off the public Explore deck and its pulse count.
		 *
		 * Reshares are always left off (a correctness rule, not a preference) and
		 * cannot be re-added here. Return an empty array to show document posts on
		 * Explore.
		 *
		 * @since 1.2.2
		 *
		 * @param string[] $types Post types to leave off. Default array( 'document' ).
		 */
		$excluded = (array) apply_filters( 'buddynext_explore_excluded_post_types', array( 'document' ) );
		// A card whose partner is gone has nothing to show: it stays off the deck rather
		// than teasing a title that opens onto "no longer available".
		$excluded     = array_merge( $excluded, array_filter( PostService::allowed_types(), array( PostService::class, 'is_orphaned_card' ) ) );
		$excluded     = array_values( array_filter( array_map( 'sanitize_key', $excluded ) ) );
		$excluded_sql = '';
		if ( $excluded ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- placeholders built from the count of sanitized keys.
			$excluded_sql = $wpdb->prepare( ' AND type NOT IN (' . implode( ',', array_fill( 0, count( $excluded ), '%s' ) ) . ')', $excluded );
		}

		return " AND type <> 'share'{$excluded_sql}
			   AND user_id IN ( SELECT ID FROM {$wpdb->users} )
			   AND (
			       TRIM( COALESCE( content, '' ) ) <> ''
			       OR ( media_ids IS NOT NULL AND media_ids <> '' AND media_ids <> '[]' )
			       OR type = 'poll'
			       OR ( link_url IS NOT NULL AND link_url <> '' )
			   )";
	}

	/**
	 * Whether this community has nobody in it yet, for a viewer who can fix that.
	 *
	 * Answers one question the empty states need and nothing else: is the person
	 * reading this looking at a community that has not started, rather than at
	 * their own quiet corner of a busy one? Those two need opposite advice -
	 * "discover members" is right in a populated community and absurd on day one,
	 * when the only member is the reader.
	 *
	 * BOTH halves matter. Emptiness alone would give a plain member on a new site
	 * an "invite members" button they may not be allowed to act on; capability
	 * alone would give an admin bootstrapping copy on a thriving community. And it
	 * deliberately does NOT read the onboarding-completed flag: an owner who
	 * finished onboarding on an empty site still needs to be told what to do next.
	 *
	 * Cheap enough to call on every empty render: two COUNTs behind a short
	 * transient. It only ever flips once per site - the moment a second member or
	 * a first post arrives - so a stale answer costs a few minutes of the wrong
	 * empty state and never a wrong page.
	 *
	 * @since 1.1.6
	 *
	 * @param int $viewer_id Viewer, 0 for logged out.
	 * @return bool
	 */
	public static function community_is_bootstrapping( int $viewer_id ): bool {
		if ( $viewer_id <= 0 ) {
			return false;
		}

		// Only someone who can invite may be told to invite; site invites are an
		// admin action (InviteController requires manage_options).
		if ( ! user_can( $viewer_id, 'manage_options' ) ) {
			return false;
		}

		$cached = get_transient( 'bn_community_bootstrapping' );
		if ( false !== $cached ) {
			return '1' === $cached;
		}

		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
		$members = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->users}" . buddynext_member_scope_sql( $wpdb->users . '.ID', ' WHERE ' ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$posts = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}bn_posts WHERE status = 'published'" );

		$bootstrapping = ( $members <= 1 ) || ( 0 === $posts );

		set_transient( 'bn_community_bootstrapping', $bootstrapping ? '1' : '0', 5 * MINUTE_IN_SECONDS );

		return $bootstrapping;
	}

	/**
	 * Return the public explore feed (all public posts, newest first).
	 *
	 * @param string|null $cursor      Pagination cursor.
	 * @param int         $per_page    Posts per page.
	 * @param string      $post_filter Sub-type facet: 'all' (default), 'media'
	 *                                 (posts with attachments), 'discussions'
	 *                                 (forum posts), or 'posts' (text/link, no
	 *                                 media, no forum). Unknown values fall back
	 *                                 to 'all'.
	 * @param bool        $record_views Fire buddynext_post_impression for the page.
	 *                                  False for compact lists (a sidebar widget, the
	 *                                  Community activity block): listing a post's
	 *                                  first words there is not a view of it.
	 * @return array{items: array[], next_cursor: string|null}
	 */
	public function explore_feed( ?string $cursor = null, int $per_page = self::DEFAULT_LIMIT, string $post_filter = 'all', bool $record_views = true ): array {
		global $wpdb;

		$per_page       = min( $per_page, self::MAX_PER_PAGE );
		$cursor_where   = $this->cursor_where( $cursor );
		$viewer_id      = get_current_user_id();
		$excluded_where = $this->excluded_users_where( $viewer_id );

		[ $hidden_where, $hidden_params ] = $this->viewer_hidden_where( $viewer_id );

		// Sub-type facet. Each clause is a static fragment selected by a
		// validated key — no user input is interpolated.
		$filter_where = '';
		switch ( $post_filter ) {
			case 'media':
				$filter_where = " AND media_ids IS NOT NULL AND media_ids <> '' AND media_ids <> '[]'";
				break;
			case 'discussions':
				$filter_where = " AND type IN ('discussion','forum_post','forum')";
				break;
			case 'posts':
				// An allowlist of what members write themselves. A denylist lost a type
				// every time an integration was deactivated (its card type left
				// card_types()), and a job or listing card then showed up as a "post".
				$filter_where = " AND type IN ('text','link','poll','announcement','file') AND ( media_ids IS NULL OR media_ids = '' OR media_ids = '[]' )";
				break;
		}

		// A named facet is a choice, like a card type: only the unfiltered grid leaves types out.
		$filter_where .= ' ' . $this->card_type_where( 'all' === $post_filter );

		// Public-discovery guard (shared with the Explore pulse count so the stat
		// matches the grid) — never surface a reshare, an authorless row, or a row
		// with nothing to show. See explore_renderable_where().
		$renderable_where = $this->explore_renderable_where();

		// Space privacy wins: non-space public posts + open-space posts only; a
		// private/secret space never surfaces on this public grid whatever a row's
		// own privacy says. Replaces the old bare `privacy = 'public'`. See card
		// 10312981296 (leak) + 10313019984 (open-space posts belong on Explore).
		$space_where = $this->explore_space_where();

		/*
		 * status = 'published' is not decoration - the same note the home and space
		 * feeds carry. Explore had the scheduled_at window but no status filter at
		 * all, which reads as covered and is not: the window says nothing about a
		 * draft, a post held for pre-moderation, one auto-hidden by the report
		 * threshold, or one its author deleted. All four were listed publicly, and
		 * Explore is the one feed a logged-out visitor can reach.
		 */
		// $cursor_where, $excluded_where, $filter_where and $renderable_where contain only table/column names — no user data, safe.
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		$sql = $wpdb->prepare(
			"SELECT * FROM {$wpdb->prefix}bn_posts
			 WHERE {$space_where}
			   AND status = 'published'
			   AND (scheduled_at IS NULL OR scheduled_at <= UTC_TIMESTAMP())
			   {$excluded_where}
			   {$hidden_where}
			   {$filter_where}
			   {$renderable_where}
			   {$cursor_where}
			 ORDER BY created_at DESC, id DESC
			 LIMIT %d",
			...array_merge( $hidden_params, $this->cursor_params( $cursor ), array( $per_page + 1 ) )
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

		// $sql was fully prepared by $wpdb->prepare() in the block above.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
		$rows = $wpdb->get_results( $sql, ARRAY_A );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared

		$result = $this->paginate( (array) $rows, $per_page, $viewer_id );

		/**
		 * Fire an impression event for each post shown in the explore feed.
		 *
		 * Only fires when the viewer is a logged-in user (viewer_id > 0).
		 * Use: Pro post-reach analytics.
		 *
		 * @since 1.0.0
		 *
		 * @param int    $post_id   Post ID.
		 * @param int    $viewer_id Viewing user ID.
		 * @param string $surface   Feed surface — always 'explore_feed' here.
		 */
		if ( $record_views && $viewer_id > 0 ) {
			foreach ( $result['items'] as $item ) {
				do_action( 'buddynext_post_impression', (int) $item['id'], $viewer_id, 'explore_feed' );
			}
		}

		return $result;
	}

	/**
	 * Encode a cursor from the last item in a page.
	 *
	 * Cursor format: base64( "{created_at}|{id}" ), plus the row's ORDER BY
	 * tier ("|{tier}") when the page was produced by a tiered ordering (the
	 * for-you affinity CASE) — see cursor_where() for why the tier must ride
	 * the cursor.
	 *
	 * @param array $row A hydrated post row (bn_tier present on tiered pages).
	 * @return string Opaque cursor string.
	 */
	public function encode_cursor( array $row ): string {
		return CursorCodec::encode(
			(string) $row['created_at'],
			(int) $row['id'],
			isset( $row['bn_tier'] ) ? (int) $row['bn_tier'] : null
		);
	}

	/**
	 * Test seam: true runs the For you feed as the old single tiered query, so a
	 * test can prove the two-read version returns the same pages.
	 *
	 * @var bool
	 */
	private static bool $single_query = false;

	/**
	 * Most posts the For you date read walks past before it falls back to a table
	 * scan (see for_you_rows()). A property, not a constant, so a test can shrink it.
	 *
	 * @var int
	 */
	private static int $scan_window = 2000;

	/**
	 * The For you rows for one page, in index-served reads instead of one tiered
	 * sort over every visible post.
	 *
	 * The tiered ORDER BY (a per-viewer CASE) cannot use an index, so the single
	 * query read and sorted the whole visible table on every page (230 ms at 100k
	 * posts). Each tier is plain date order inside itself, so the page is read in
	 * tier order: own recent posts and connections together (on user_feed), then
	 * the interest-space tier, then the rest, each stopping once the page is full.
	 * Same rows, same order and the same tier-aware cursor as the single query.
	 *
	 * The interest tier and the rest are read by a date walk, which passes posts
	 * outside the tier or hidden from the viewer. When that tier is sparse a walk
	 * of the whole index costs more than a sort, so it walks at most $scan_window
	 * posts and, if the page is still short, reads the tier on space_feed (the
	 * rest: the old table scan).
	 *
	 * @param string[]    $boosts         Boost conditions, tier N = $boosts[N].
	 * @param string      $tier_expr      The tier CASE built from $boosts.
	 * @param string|null $cursor         Cursor.
	 * @param int|null    $cursor_tier    Tier carried by the cursor.
	 * @param int         $limit          Rows wanted (page size + 1).
	 * @param string      $source_where   Source blend (with %d placeholders).
	 * @param string      $excluded_where Excluded authors.
	 * @param string      $hidden_where   Viewer-hidden posts (with placeholders).
	 * @param array       $params         Params for $source_where then $hidden_where.
	 * @return array<int,array<string,mixed>>
	 */
	private function for_you_rows( array $boosts, string $tier_expr, ?string $cursor, ?int $cursor_tier, int $limit, string $source_where, string $excluded_where, string $hidden_where, array $params ): array {
		global $wpdb;

		$rest  = count( $boosts ); // The ELSE tier.
		$from  = "{$wpdb->prefix}bn_posts";
		$where = "WHERE status = 'published'
			   AND type <> 'announcement'
			   AND (scheduled_at IS NULL OR scheduled_at <= UTC_TIMESTAMP())
			   AND ({$source_where})
			   {$excluded_where}
			   {$hidden_where}";
		$rows  = array();

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
		// The rows of one tier, newest first: walk at most $scan_window posts back
		// on post_created (cheap while the tier is dense), and when that leaves the
		// page short, read the tier on $fallback instead: the interest tier on
		// space_feed (sorts only its rows), the rest a table scan.
		$walk = function ( int $tier, string $cond, ?string $after_cursor, int $need, string $fallback ) use ( $wpdb, $from, $where, $params ): array {
			$after      = $this->cursor_where( $after_cursor );
			$after_args = $this->cursor_params( $after_cursor );
			$read       = static fn( string $index, string $window, array $window_args ): array => (array) $wpdb->get_results(
				$wpdb->prepare(
					"SELECT *, {$tier} AS bn_tier FROM {$from} {$index} {$where}
					   AND {$cond}
					   {$after}
					   {$window}
					 ORDER BY created_at DESC, id DESC
					 LIMIT %d",
					...array_merge( $params, $after_args, $window_args, array( $need ) )
				),
				ARRAY_A
			);

			// The date of the $scan_window-th post after the cursor (index only).
			$edge = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT created_at FROM {$from} WHERE 1 = 1 {$after} ORDER BY created_at DESC, id DESC LIMIT 1 OFFSET %d",
					...array_merge( $after_args, array( self::$scan_window ) )
				)
			);
			if ( null === $edge ) {
				return $read( '', '', array() ); // A small site: the whole table is one window.
			}
			$found = $read( 'FORCE INDEX (post_created)', 'AND created_at >= %s', array( $edge ) );

			return count( $found ) < $need ? $read( $fallback, '', array() ) : $found;
		};

		// Own recent posts and connections in one read: their conditions are on the
		// author, so user_feed serves it and sorts only those rows. Reading them as
		// separate tiers cost two to four more queries each carrying the connection
		// id list, and planning those dominated (QA: about 14 ms each at 100k).
		$direct = $rest - ( $rest > 0 && str_starts_with( $boosts[ $rest - 1 ], 'space_id' ) ? 1 : 0 );
		if ( null === $cursor || $cursor_tier < $direct ) {
			$rows = (array) $wpdb->get_results(
				$wpdb->prepare(
					"SELECT *, ({$tier_expr}) AS bn_tier FROM {$from} {$where}
					   AND ( (" . implode( ') OR (', array_slice( $boosts, 0, $direct ) ) . ") )
					   {$this->cursor_where( $cursor, $tier_expr )}
					 ORDER BY ({$tier_expr}) ASC, created_at DESC, id DESC
					 LIMIT %d",
					...array_merge( $params, $this->cursor_params( $cursor, $tier_expr ), array( $limit ) )
				),
				ARRAY_A
			);
		}

		// Then the interest-space tier, whose condition is on the space and which
		// table-scanned when OR'ed with the others, and the rest. A cursor inside one
		// of them continues it by date; a later tier starts from the top.
		for ( $tier = null === $cursor ? $direct : max( $direct, (int) $cursor_tier ); $tier <= $rest; $tier++ ) {
			$need = $limit - count( $rows );
			if ( $need <= 0 ) {
				break;
			}
			$cond     = $tier < $rest ? "({$boosts[ $tier ]}) AND ({$tier_expr}) = {$tier}" : "({$tier_expr}) = {$rest}";
			$fallback = $tier === $rest ? 'IGNORE INDEX (post_created)' : 'FORCE INDEX (space_feed)';
			$rows     = array_merge( $rows, $walk( $tier, $cond, $tier === $cursor_tier ? $cursor : null, $need, $fallback ) );
		}
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared

		return $rows;
	}

	/**
	 * Build the WHERE fragment for cursor-based pagination.
	 *
	 * Returns an empty string when no cursor is given (first page).
	 *
	 * With a $tier_expr (the for-you affinity CASE, already fully prepared SQL)
	 * AND a cursor that carries a tier, the keyset spans the FULL sort key
	 * (tier, created_at, id). A purely chronological keyset under a tiered
	 * ORDER BY re-emitted every tier-floated row on later pages — a
	 * connection's older post pulled onto page 1 still satisfied
	 * `created_at < cursor` on pages 2..n, which the app surfaced as the
	 * duplicate-React-key crash. A tierless (legacy) cursor degrades to the
	 * chronological fragment rather than erroring.
	 *
	 * @param string|null $cursor    Opaque cursor or null.
	 * @param string|null $tier_expr Prepared tier CASE SQL when the feed's ORDER BY is tiered.
	 * @return string SQL fragment (already safe to embed — placeholders handled separately).
	 */
	private function cursor_where( ?string $cursor, ?string $tier_expr = null ): string {
		if ( null === $cursor ) {
			return '';
		}

		$decoded = CursorCodec::decode( $cursor );
		if ( null === $decoded ) {
			return '';
		}

		if ( null !== $tier_expr && null !== $decoded['tier'] ) {
			return "AND ( ({$tier_expr}) > %d OR ( ({$tier_expr}) = %d AND (created_at < %s OR (created_at = %s AND id < %d)) ) )";
		}

		return 'AND (created_at < %s OR (created_at = %s AND id < %d))';
	}

	/**
	 * Return the ordered parameter values for cursor_where placeholders.
	 *
	 * MUST take the same $tier_expr the paired cursor_where() call took — the
	 * fragment choice (tiered vs chronological) decides the placeholder count.
	 *
	 * @param string|null $cursor    Opaque cursor or null.
	 * @param string|null $tier_expr Prepared tier CASE SQL when the feed's ORDER BY is tiered.
	 * @return array
	 */
	private function cursor_params( ?string $cursor, ?string $tier_expr = null ): array {
		if ( null === $cursor ) {
			return array();
		}

		$decoded = CursorCodec::decode( $cursor );
		if ( null === $decoded ) {
			return array();
		}

		if ( null !== $tier_expr && null !== $decoded['tier'] ) {
			return array( $decoded['tier'], $decoded['tier'], $decoded['created_at'], $decoded['created_at'], $decoded['id'] );
		}

		return array( $decoded['created_at'], $decoded['created_at'], $decoded['id'] );
	}

	/**
	 * Slice the result set and build a paginated response.
	 *
	 * Fetches $per_page + 1 rows to detect whether a next page exists, then
	 * trims to $per_page and encodes the cursor from the last item. A photo post whose every
	 * file the viewer may no longer open is left out (PostService::media_withdrawn_from()); the
	 * cursor still comes from the last row read, so the next page starts in the right place.
	 *
	 * @param array $rows     Raw rows from wpdb (ARRAY_A).
	 * @param int   $per_page Page size.
	 * @param int   $viewer   Viewer the page is built for (0 = guest).
	 * @return array{items: array[], next_cursor: string|null}
	 */
	private function paginate( array $rows, int $per_page, int $viewer ): array {
		$has_more = count( $rows ) > $per_page;

		if ( $has_more ) {
			$rows = array_slice( $rows, 0, $per_page );
		}

		BlogPostListener::prime_sources( $rows );
		// Each post in a space hydrates that space: one query for the page instead.
		buddynext_service( 'spaces' )->prime( array_map( static fn( $row ): int => (int) ( ( (array) $row )['space_id'] ?? 0 ), $rows ) );
		$items = array_map(
			fn( $row ) => $this->post_service->hydrate( $row ),
			$rows
		);
		$this->prime_media( $items );
		$items = array_values( array_filter( $items, fn( array $item ): bool => ! $this->post_service->media_withdrawn_from( $item, $viewer ) ) );

		$next_cursor = null;
		if ( $has_more && ! empty( $rows ) ) {
			$last        = end( $rows );
			$next_cursor = $this->encode_cursor( $last );
		}

		return array(
			'items'       => $items,
			'next_cursor' => $next_cursor,
		);
	}

	/**
	 * Return the pinned post for a space, hydrated, or null when none is pinned.
	 *
	 * Most recently pinned wins when more than one is flagged. Honours the
	 * published-status + scheduled-window guards the space feed uses, and maps
	 * the row through PostService::hydrate() so callers get the canonical shape
	 * rather than a hand-built row.
	 *
	 * @param int $space_id  Space ID.
	 * @param int $viewer_id Viewer user ID (0 = logged out). Gates the post's own
	 *                       audience so a pinned followers/connections post is not
	 *                       shown to a space member outside that audience (card
	 *                       10264292078).
	 * @return array<string,mixed>|null
	 */
	public function space_pinned_post( int $space_id, int $viewer_id ): ?array {
		if ( $space_id <= 0 ) {
			return null;
		}

		global $wpdb;
		[ $audience_sql, $audience_params ] = $this->post_audience_clause( $viewer_id );
		// Same two exclusions as the space feed, so a pinned post by a suspended or
		// viewer-blocked author never renders when this reader is revived (card
		// 10264292078).
		$excluded_where                   = $this->excluded_users_where( $viewer_id, $space_id );
		[ $hidden_where, $hidden_params ] = $this->viewer_hidden_where( $viewer_id );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$wpdb->prefix}bn_posts
				 WHERE space_id = %d AND is_pinned = 1 AND status = 'published'
				   AND (scheduled_at IS NULL OR scheduled_at <= UTC_TIMESTAMP())
				   AND {$audience_sql}
				   {$excluded_where}
				   {$hidden_where}
				 ORDER BY created_at DESC
				 LIMIT 1",
				array_merge( array( $space_id ), $audience_params, $hidden_params )
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

		$post = is_array( $row ) ? $this->post_service->hydrate( $row ) : null;
		return null !== $post && ! $this->post_service->media_withdrawn_from( $post, $viewer_id ) ? $post : null;
	}

	/**
	 * Load every media item a page of posts shows in two queries.
	 *
	 * Each card's photo, video or audio URL reads several MediaVerse fields
	 * (sizes, paths, privacy), one query per field per item when nothing is
	 * loaded: 80+ queries on one feed page. MediaVerse's prefetch() reads the
	 * index rows and all meta for the whole page at once, and every later read
	 * is a request-cache hit.
	 *
	 * @param array<int,array<string,mixed>> $items Hydrated posts (each may carry media_ids).
	 * @return void
	 */
	public function prime_media( array $items ): void {
		$ids = array();
		foreach ( $items as $item ) {
			foreach ( (array) ( is_array( $item ) ? ( $item['media_ids'] ?? array() ) : array() ) as $mid ) {
				$ids[] = (int) $mid;
			}
		}
		$ids  = array_values( array_unique( array_filter( $ids ) ) );
		$repo = $ids ? \BuddyNext\Media\MediaClient::repo() : null;
		if ( $repo && method_exists( $repo, 'prefetch' ) ) {
			$repo->prefetch( $ids );
		}
	}

	/**
	 * Warm every per-viewer cache the post-card reads, in one query per service for
	 * a whole page of feed items instead of ~3 per card.
	 *
	 * The post-card partial resolves viewer state per card — get_user_reaction() +
	 * is_bookmarked() + user_vote() + user_has_reported(); each now reads a cache
	 * this fills via a single batched query. MUST be called after a feed query and
	 * before the SSR post-card loop (home / profile / space / explore / bookmarks
	 * templates) as well as the REST render path — otherwise the first paint keeps
	 * the N+1 (the surface QA bounced 10062105921 for).
	 *
	 * @param array $items  Hydrated feed rows about to be rendered.
	 * @param int   $viewer Current user ID (0 when logged out — nothing to prime).
	 * @return void
	 */
	public function prime_viewer_state( array $items, int $viewer ): void {
		// Media is the same for every viewer, guests included, so it is primed
		// before the viewer check below.
		$this->prime_media( $items );

		/**
		 * Fires for every page of feed items about to render, guests included, so a bridge whose cards draw from
		 * their source plugin (an event card from Eventonomy) can load the whole page in one call instead of
		 * one call per card.
		 *
		 * @since 1.3.0
		 *
		 * @param array $items  Hydrated feed rows about to render.
		 * @param int   $viewer Current user ID (0 = logged out).
		 */
		do_action( 'buddynext_feed_items_primed', $items, $viewer );

		// The card's reaction chips, guests included.
		buddynext_service( 'reactions' )->counts_map( 'post', array_column( $items, 'id' ) );

		if ( $viewer <= 0 || empty( $items ) ) {
			return;
		}

		$post_ids   = array();
		$author_ids = array();
		$poll_ids   = array();
		foreach ( $items as $item ) {
			$pid = absint( $item['id'] ?? 0 );
			$aid = absint( $item['user_id'] ?? 0 );
			if ( $pid ) {
				$post_ids[] = $pid;
			}
			if ( $aid ) {
				$author_ids[] = $aid;
			}
			if ( $pid && 'poll' === ( $item['type'] ?? '' ) ) {
				$poll_ids[] = $pid;
			}
		}

		if ( empty( $post_ids ) ) {
			return;
		}

		if ( ! empty( $author_ids ) ) {
			\BuddyNext\Profile\AvatarService::prime( array_values( array_unique( $author_ids ) ) );

			// Each card's byline asks follow / pending / blocked / connection degree
			// about its author. Answer the whole page here, one query each, so the
			// per-card calls are cache hits instead of five queries per author.
			$peers = array_values( array_diff( array_unique( $author_ids ), array( $viewer ) ) );
			if ( $peers ) {
				buddynext_service( 'follows' )->following_map( $viewer, $peers );
				buddynext_service( 'follows' )->pending_map( $viewer, $peers );
				buddynext_service( 'blocks' )->blocking_either_map( $viewer, $peers );
				buddynext_service( 'connections' )->degrees_for( $viewer, $peers );
			}
		}

		$this->prime_space_standing( $items, $viewer );

		buddynext_service( 'reactions' )->get_user_emoji_map( $viewer, 'post', $post_ids );
		// Prime bookmark state for THIS PAGE only. The old call primed the viewer's
		// entire bookmark history (unbounded SELECT + filesort — bn_bookmarks has no
		// created_at index) on every single feed paint, and called it "one cached
		// query" — but the target deployment has no persistent object cache, so that
		// wp_cache is a no-op across requests and the query ran every time.
		buddynext_service( 'bookmarks' )->bookmarked_among( $viewer, $post_ids );
		buddynext_service( 'moderation' )->user_reported_map( $viewer, 'post', $post_ids );
		if ( ! empty( $poll_ids ) ) {
			buddynext_service( 'polls' )->user_votes_map( $viewer, $poll_ids );
		}

		/**
		 * Fires after core viewer-state is primed for a page of feed items, so add-ons
		 * (e.g. Pro member labels) can batch-prime their own per-author data in one
		 * query instead of an N+1 in the byline loop.
		 *
		 * @param array $items  Hydrated feed rows about to render.
		 * @param int   $viewer Current user ID.
		 */
		do_action( 'buddynext_feed_viewer_state_primed', $items, $viewer );
	}

	/**
	 * Answer "is the viewer banned from this post's space?" for a page of posts.
	 *
	 * A card in a space asks it to hide the write controls: two queries for the
	 * page, not two per card.
	 *
	 * @since 1.3.5
	 *
	 * @param array $items  Hydrated feed rows.
	 * @param int   $viewer Current user ID (0 when logged out: nothing to prime).
	 * @return void
	 */
	public function prime_space_standing( array $items, int $viewer ): void {
		$space_ids = array_values( array_unique( array_filter( array_map( static fn( $item ): int => absint( is_array( $item ) ? ( $item['space_id'] ?? 0 ) : 0 ), $items ) ) ) );
		if ( $viewer > 0 && $space_ids ) {
			buddynext_service( 'space_members' )->membership_map( $viewer, $space_ids );
			buddynext_service( 'permissions' )->prime_space_bans( $viewer, $space_ids );
		}
	}

	/**
	 * Count published, live (non-future) posts in a space.
	 *
	 * @param int $space_id  Space ID.
	 * @param int $viewer_id Viewer user ID (0 = logged out). The count is gated by
	 *                       the same per-post audience clause as the space feed, so
	 *                       the header/badge figure matches the list a viewer can
	 *                       actually see instead of over-counting narrowed-audience
	 *                       posts (card 10264292078).
	 * @return int
	 */
	public function space_post_count( int $space_id, int $viewer_id ): int {
		if ( $space_id <= 0 ) {
			return 0;
		}

		global $wpdb;
		[ $audience_sql, $audience_params ] = $this->post_audience_clause( $viewer_id );
		// Match space_feed_uncached() exactly: also drop suspended/shadow-banned
		// authors and the viewer's blocked/muted authors, so the header figure equals
		// the list length instead of over-counting (card 10264292078).
		$excluded_where                   = $this->excluded_users_where( $viewer_id, $space_id );
		[ $hidden_where, $hidden_params ] = $this->viewer_hidden_where( $viewer_id );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		$count = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->prefix}bn_posts
				 WHERE space_id = %d AND status = 'published'
				   AND (scheduled_at IS NULL OR scheduled_at <= UTC_TIMESTAMP())
				   AND {$audience_sql}
				   {$excluded_where}
				   {$hidden_where}",
				array_merge( array( $space_id ), $audience_params, $hidden_params )
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		return $count;
	}

	/**
	 * Leave out the members-only posts this viewer sees only as a teaser.
	 *
	 * For lists of a post's files. A feed keeps such a post, as its first words. The
	 * paywall answer is per viewer, as search asks it (SearchService::search()).
	 *
	 * @param int $viewer_id Viewer, 0 for a visitor.
	 * @return string SQL starting with AND, or '' when nothing is locked.
	 */
	private function paywall_where( int $viewer_id ): string {
		$locked = buddynext_service( 'post_service' )->members_only_gate( array( 'members_only' => 1 ), $viewer_id )['locked'];
		return $locked ? sprintf( 'AND ( members_only = 0 OR user_id = %d )', $viewer_id ) : '';
	}

	/**
	 * Count published, live posts in a space that carry at least one media
	 * attachment — the figure the space "Media" tab badge shows.
	 *
	 * @param int $space_id  Space ID.
	 * @param int $viewer_id Viewer user ID (0 = logged out). Gated by the same
	 *                       per-post audience clause as space_media_rows(), so the
	 *                       Media tab total matches the tiles the viewer can see
	 *                       (card 10264292078).
	 * @return int
	 */
	public function space_media_post_count( int $space_id, int $viewer_id ): int {
		if ( $space_id <= 0 ) {
			return 0;
		}

		global $wpdb;
		[ $audience_sql, $audience_params ] = $this->post_audience_clause( $viewer_id );
		// Same two exclusions as space_media_rows(), so the Media-tab badge equals the
		// tiles the viewer actually sees (card 10264292078).
		$paywall_where                    = $this->paywall_where( $viewer_id );
		$excluded_where                   = $this->excluded_users_where( $viewer_id, $space_id );
		[ $hidden_where, $hidden_params ] = $this->viewer_hidden_where( $viewer_id );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		$count = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->prefix}bn_posts
				 WHERE space_id = %d AND status = 'published'
				   AND (scheduled_at IS NULL OR scheduled_at <= UTC_TIMESTAMP())
				   AND media_ids IS NOT NULL AND media_ids != '[]' AND media_ids != ''
				   AND {$audience_sql}
				   {$excluded_where}
				   {$paywall_where}
				   {$hidden_where}",
				array_merge( array( $space_id ), $audience_params, $hidden_params )
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		return $count;
	}

	/**
	 * Return a flat, de-duplicated list of media IDs from a space's recent
	 * published posts, newest post first, capped at $limit. Powers the space
	 * "Media" gallery without the template touching bn_posts directly.
	 *
	 * Scans up to 60 recent media-bearing posts (the source rows can each carry
	 * several attachments) and flattens their media_ids JSON arrays before
	 * trimming to $limit unique IDs.
	 *
	 * @param int $space_id Space ID.
	 * @param int $limit    Max media IDs to return (1-100). Default 24.
	 * @return array<int,int>
	 */
	/**
	 * One page of a space's media-bearing posts, newest first.
	 *
	 * Pagination is over POSTS, not over individual attachments: `space_id +
	 * status + created_at` is indexed, so a page stays a bounded, index-backed
	 * query no matter how deep the caller goes. Flattening attachments in PHP
	 * with a media-level OFFSET would mean re-reading every earlier post on every
	 * page — fine on a demo space, quadratic on a five-year-old one.
	 *
	 * Each row carries the post it came from so the caller can deep-link a tile
	 * back to its post without a second query.
	 *
	 * @param int $space_id  Space ID.
	 * @param int $viewer_id Viewer user ID (0 = logged out). ANDs the shared
	 *                       per-post audience clause into the SQL so a
	 *                       followers/connections post's media never renders to a
	 *                       space member outside that audience, and pagination stays
	 *                       exact (card 10264292078).
	 * @param int $limit     Posts per page (1-100).
	 * @param int $offset    Post offset.
	 * @return array<int, array{post_id:int,user_id:int,created_at:string,media_ids:array<int,int>}>
	 */
	public function space_media_rows( int $space_id, int $viewer_id, int $limit = 24, int $offset = 0 ): array {
		if ( $space_id <= 0 ) {
			return array();
		}

		$limit  = max( 1, min( 100, $limit ) );
		$offset = max( 0, $offset );

		global $wpdb;
		[ $audience_sql, $audience_params ] = $this->post_audience_clause( $viewer_id );
		// The audience clause gates only NARROWED-audience posts (connections /
		// followers). The space feed drops two more sets that this reader must drop
		// too, or a blocked member's images still tile the Media tab and the count
		// over-reports (card 10264292078): posts by suspended / shadow-banned authors
		// (excluded_users_where) and posts by authors THIS viewer blocked or muted
		// (viewer_hidden_where). Same two fragments space_feed_uncached() ANDs in, so
		// the tiles, the media count and the feed can never disagree.
		$paywall_where                    = $this->paywall_where( $viewer_id );
		$excluded_where                   = $this->excluded_users_where( $viewer_id, $space_id );
		[ $hidden_where, $hidden_params ] = $this->viewer_hidden_where( $viewer_id );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, user_id, created_at, media_ids FROM {$wpdb->prefix}bn_posts
				 WHERE space_id = %d AND status = 'published'
				   AND (scheduled_at IS NULL OR scheduled_at <= UTC_TIMESTAMP())
				   AND media_ids IS NOT NULL AND media_ids != '[]' AND media_ids != ''
				   AND {$audience_sql}
				   {$excluded_where}
				   {$paywall_where}
				   {$hidden_where}
				 ORDER BY created_at DESC, id DESC
				 LIMIT %d OFFSET %d",
				array_merge( array( $space_id ), $audience_params, $hidden_params, array( $limit, $offset ) )
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

		$out = array();
		foreach ( (array) $rows as $row ) {
			$decoded = json_decode( (string) ( $row['media_ids'] ?? '' ), true );
			if ( ! is_array( $decoded ) ) {
				continue;
			}

			$ids = array();
			foreach ( $decoded as $mid ) {
				$mid = absint( $mid );
				if ( $mid > 0 ) {
					$ids[] = $mid;
				}
			}

			if ( empty( $ids ) ) {
				continue;
			}

			$out[] = array(
				'post_id'    => (int) ( $row['id'] ?? 0 ),
				'user_id'    => (int) ( $row['user_id'] ?? 0 ),
				'created_at' => (string) ( $row['created_at'] ?? '' ),
				'media_ids'  => $ids,
			);
		}

		return $out;
	}

	/**
	 * The media shared in a Space's posts, one page of posts at a time, newest first.
	 *
	 * The page is POSTS (each carries up to a few pictures), read by keyset on (created_at, id), so a Space with
	 * thousands of posts costs the same on page 2 as on page 1 and there is no total to count (the media sit inside a
	 * JSON column). `next_cursor` is the cursor after the last post on the page, or null at the end; pass it back for
	 * the next page. Each picture is then filtered by what THIS viewer may see: a photo whose owner made it private, or
	 * unlinked it from the Space, still hangs off its post and must not keep showing to everyone.
	 *
	 * @since 1.3.0
	 *
	 * @param int         $space_id  Space ID.
	 * @param int         $viewer_id Viewing member (0 = guest).
	 * @param int         $per_page  Posts per page (1-100). Default 24.
	 * @param string|null $cursor    Cursor from the previous page; null for the newest.
	 * @return array{ids: int[], next_cursor: string|null}
	 */
	public function space_media_page( int $space_id, int $viewer_id, int $per_page = 24, ?string $cursor = null ): array {
		$empty = array(
			'ids'         => array(),
			'next_cursor' => null,
		);
		if ( $space_id <= 0 ) {
			return $empty;
		}
		$per_page = max( 1, min( 100, $per_page ) );

		global $wpdb;
		[ $audience_sql, $audience_params ] = $this->post_audience_clause( $viewer_id );
		// Same two exclusions as space_media_rows() so the flat gallery never surfaces
		// a suspended or viewer-blocked author's media (card 10264292078).
		$paywall_where                    = $this->paywall_where( $viewer_id );
		$excluded_where                   = $this->excluded_users_where( $viewer_id, $space_id );
		[ $hidden_where, $hidden_params ] = $this->viewer_hidden_where( $viewer_id );
		$cursor_where                     = $this->cursor_where( $cursor );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, created_at, media_ids FROM {$wpdb->prefix}bn_posts
				 WHERE space_id = %d AND status = 'published'
				   AND (scheduled_at IS NULL OR scheduled_at <= UTC_TIMESTAMP())
				   AND media_ids IS NOT NULL AND media_ids != '[]' AND media_ids != ''
				   AND {$audience_sql}
				   {$excluded_where}
				   {$paywall_where}
				   {$hidden_where}
				   {$cursor_where}
				 ORDER BY created_at DESC, id DESC
				 LIMIT %d",
				array_merge( array( $space_id ), $audience_params, $hidden_params, $this->cursor_params( $cursor ), array( $per_page + 1 ) )
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

		$rows = is_array( $rows ) ? $rows : array();
		$more = count( $rows ) > $per_page;
		$rows = array_slice( $rows, 0, $per_page );
		if ( array() === $rows ) {
			return $empty;
		}

		$media_ids = array();
		foreach ( $rows as $row ) {
			$decoded = json_decode( (string) $row['media_ids'], true );
			if ( ! is_array( $decoded ) ) {
				continue;
			}
			foreach ( $decoded as $mid ) {
				$mid = absint( $mid );
				if ( $mid > 0 ) {
					$media_ids[] = $mid;
				}
			}
		}
		$media_ids = array_values( array_unique( $media_ids ) );

		// Filter through the engine's own per-viewer check (owner + admins always; otherwise the item's privacy).
		// Bounded by the page, so at most a page of checks, each memoised.
		$privacy = MediaClient::privacy();
		if ( null !== $privacy && is_callable( array( $privacy, 'can_view' ) ) ) {
			$viewer    = get_current_user_id();
			$media_ids = array_values( array_filter( $media_ids, static fn( int $mid ): bool => (bool) $privacy->can_view( $mid, $viewer ) ) );
		}

		return array(
			'ids'         => $media_ids,
			'next_cursor' => $more ? $this->encode_cursor( (array) end( $rows ) ) : null,
		);
	}

	/**
	 * The newest media shared in a Space, as a flat list of picture ids.
	 *
	 * Kept for callers that want one page and no cursor; the Space Media tab reads {@see space_media_page()}.
	 *
	 * @param int $space_id  Space ID.
	 * @param int $viewer_id Viewing member (0 = guest).
	 * @param int $limit     Most pictures to return (1-100).
	 * @return int[]
	 */
	public function space_media_ids( int $space_id, int $viewer_id, int $limit = 24 ): array {
		$limit = max( 1, min( 100, $limit ) );
		return array_slice( $this->space_media_page( $space_id, $viewer_id, $limit )['ids'], 0, $limit );
	}
}
