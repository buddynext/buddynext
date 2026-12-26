<?php // phpcs:disable WordPress.Files.FileName.NotHyphenatedLowercase,WordPress.Files.FileName.InvalidClassFileName -- PSR-4 naming used throughout this plugin.
/**
 * Member directory service.
 *
 * Returns a cursor-paginated list of WordPress users for the member directory.
 * Each item includes core WP fields plus computed social-graph data.
 * The viewer is excluded from results. Cursor encodes a composite
 * (sort_key_value, user_id) pair as base64 JSON so that every sort mode
 * supports stable keyset pagination.
 *
 * @package BuddyNext\Profile
 */

declare( strict_types=1 );

namespace BuddyNext\Profile;

use BuddyNext\Auth\ApprovalGuard;
use BuddyNext\Core\CacheService;
use BuddyNext\Realtime\PresenceService;

/**
 * Handles paginated member directory reads.
 */
class MemberDirectoryService {

	/**
	 * Default members per page.
	 */
	private const DEFAULT_LIMIT = 24;

	/**
	 * The part of a bio that the headline has not already said.
	 *
	 * A member card shows a headline and, under it, a bio. People routinely write a
	 * headline and then start their bio with that same sentence, so the card
	 * rendered the line twice - "Trail runner, data scientist, plant collector"
	 * followed by "Trail runner, data scientist, plant collector. Data Scientist
	 * at ...".
	 *
	 * The previous guard was `strcasecmp()`, exact equality. It caught a bio that
	 * IS the headline and missed the prefix case, which is the one that actually
	 * occurs.
	 *
	 * Returns the remainder rather than hiding the bio outright, because the tail
	 * is usually the only new information on the card. When nothing meaningful is
	 * left - the bio was just the headline, or what remains is a stray fragment -
	 * it returns '' and the caller renders nothing.
	 *
	 * Entities are decoded before comparing so an encoded ampersand on one side
	 * ("&amp;" vs "&") cannot defeat the match, and comparison is
	 * case-insensitive on trimmed values.
	 *
	 * @since 1.1.6
	 *
	 * @param string $bio      Member bio.
	 * @param string $headline Member headline.
	 * @return string Bio text worth showing, or '' when there is none.
	 */
	public static function bio_beyond_headline( string $bio, string $headline ): string {
		$bio_text = trim( html_entity_decode( $bio, ENT_QUOTES ) ); // decode-ok: plain text; the member card prints it with esc_html().

		if ( '' === $bio_text ) {
			return '';
		}

		$headline_text = trim( html_entity_decode( $headline, ENT_QUOTES ) ); // decode-ok: plain text; the member card prints it with esc_html().

		if ( '' === $headline_text ) {
			return $bio;
		}

		if ( 0 === strcasecmp( $bio_text, $headline_text ) ) {
			return '';
		}

		// Not a prefix: the bio says something else entirely, show it as written.
		if ( 0 !== stripos( $bio_text, $headline_text ) ) {
			return $bio;
		}

		$remainder = substr( $bio_text, strlen( $headline_text ) );

		// Drop the punctuation and space that joined the two, so the remainder does
		// not start with ". " or "- ".
		$remainder = ltrim( (string) $remainder, " \t\n\r\0\x0B.,;:—–-" );

		/**
		 * Shortest remainder still worth showing under the headline.
		 *
		 * Below this a card gains a line and no information.
		 *
		 * @since 1.1.6
		 *
		 * @param int $length Minimum characters.
		 */
		$minimum = (int) apply_filters( 'buddynext_member_card_min_bio_remainder', 12 );

		// Back to the stored form, as the other returns are: a caller that shortens it strips tags.
		return strlen( $remainder ) >= $minimum ? str_replace( '<', '&lt;', $remainder ) : '';
	}

	/**
	 * Cached, EXACT directory total for a viewer + filter set.
	 *
	 * The server-rendered directory used to compute this itself, by running a SECOND
	 * WP_User_Query purely to count -- uncached, on every directory page load. That is
	 * what A5 is: the SSR directory building its own uncached copy of a number the cached
	 * service should own.
	 *
	 * It also CAPPED that count at 1,000 and rendered the capped figure flat, so a
	 * 100k-member community announced "1,000 members in the community". WordPress itself
	 * counts users without flinching -- the Users screen shows the real figure on a site of
	 * any size -- and the measured reality here agrees: the exact filtered count over
	 * 100k members is ~70ms cold (an unfiltered COUNT is instant, on the PK), and this is
	 * cached for a minute, so it amortises to nothing. A cap that trades a truthful number
	 * for a saving that small is not worth the lie. The count is exact now, like core's.
	 *
	 * Cached under the SAME per-viewer version salt as the list pages, so a block, an
	 * unblock, or any membership change that busts the directory busts this total too.
	 *
	 * @param int                  $viewer_id Current viewer (0 = logged out).
	 * @param array<string, mixed> $filters   Same filter keys the directory pages use
	 *                                         (member_type, online_only).
	 * @return int Exact number of members the directory would show this viewer.
	 */
	public function directory_total( int $viewer_id, array $filters = array() ): int {
		global $wpdb;

		$cache_ver = CacheService::last_changed( self::CACHE_GROUP, 'dir:' . $viewer_id );
		$cache_key = 'bn_dir_total_' . md5( (string) wp_json_encode( array( $viewer_id, $filters, $cache_ver ) ) );
		$cached    = wp_cache_get( $cache_key, self::CACHE_GROUP ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.NoCaching

		if ( false !== $cached ) {
			return (int) $cached;
		}

		// The header's community size differs from the grid's total only by the
		// viewer (count_viewer drops the self-exclusion). Counting the whole user
		// table twice for that one row cost ~230ms per page at 100k members with
		// no object cache. The grid total plus a primary-key check of the viewer's
		// own row (same clauses, so the same answer) gives the exact number.
		if ( ! empty( $filters['count_viewer'] ) && $viewer_id > 0 && empty( $filters['viewer_row_only'] ) ) {
			$grid_filters = $filters;
			unset( $grid_filters['count_viewer'] );
			$viewer_set = isset( $filters['include'] ) && is_array( $filters['include'] )
				? ( in_array( $viewer_id, array_map( 'intval', $filters['include'] ), true ) ? array( $viewer_id ) : array() )
				: array( $viewer_id );
			$total      = $this->directory_total( $viewer_id, $grid_filters )
				+ ( $viewer_set ? $this->directory_total(
					$viewer_id,
					array_merge(
						$filters,
						array(
							'include'         => $viewer_set,
							'viewer_row_only' => true,
						)
					)
				) : 0 );
			wp_cache_set( $cache_key, $total, self::CACHE_GROUP, self::CACHE_TTL ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.NoCaching
			return $total;
		}

		$user_col = $wpdb->users . '.ID';

		// Same exclusion set the GRID uses, or the number will not match what it shows.
		// exclusion_clauses() drops members hidden from this viewer and directory
		// opt-out and held members (param-free NOT EXISTS strings); directory_filter_sql()
		// adds the viewer-self, member_type and online_only clauses. list_members() combines
		// exactly these two for its own count -- reusing both here is what keeps the header
		// total and the grid honest with each other.
		$clauses = self::exclusion_clauses( $user_col, $viewer_id );

		list( $frag, $frag_params ) = $this->directory_filter_sql( $viewer_id, $filters, $user_col );
		if ( '' !== trim( (string) $frag ) ) {
			$clauses[] = ! empty( $frag_params )
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				? $wpdb->prepare( $frag, ...$frag_params )
				: $frag;
		}

		/*
		 * The id-set constraint the SSR grid applies through WP_User_Query's
		 * `include` — the member SEARCH term and the relation tabs (following /
		 * connections). Those never reached this method, so the comment above was
		 * only two-thirds true: member_type and online_only were honoured while
		 * relation and search were not. Measured on a seeded site,
		 * /members/?relation=following rendered 7 cards under a header reading
		 * "227 members in the community".
		 *
		 * It arrives through $filters so the cache key varies with it; a total
		 * computed for one relation tab must never be served to another.
		 */
		if ( isset( $filters['include'] ) && is_array( $filters['include'] ) ) {
			$bn_include = array_values( array_unique( array_map( 'intval', $filters['include'] ) ) );

			if ( empty( $bn_include ) ) {
				// An explicit empty set means "nothing matched", not "no constraint".
				return 0;
			}

			$bn_placeholders = implode( ', ', array_fill( 0, count( $bn_include ), '%d' ) );
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- counted "%d, ..." list; every id is bound.
			$clauses[] = $wpdb->prepare( "{$user_col} IN ( {$bn_placeholders} )", ...$bn_include );
		}

		$where = empty( $clauses ) ? '1=1' : implode( "\n   AND ", $clauses );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		// gate-ok: every entry in $clauses was built with $wpdb->prepare() above (or is a fixed predicate), so $where carries only bound values.
		$total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->users} WHERE {$where}" );
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		wp_cache_set( $cache_key, $total, self::CACHE_GROUP, self::CACHE_TTL ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.NoCaching

		return $total;
	}

	/**
	 * Object-cache key for the viewer-independent, discovery-gated per-type member
	 * counts (see type_member_counts()). Stored in the 'buddynext' group and busted
	 * by MemberTypeService on the same events as its own counts cache (type
	 * create/update/delete, member assign/remove).
	 */
	/**
	 * Object-cache group.
	 */
	private const CACHE_GROUP = 'buddynext_directory';

	/**
	 * Directory-page cache lifetime, in seconds.
	 */
	private const CACHE_TTL = 60;

	public const TYPE_COUNTS_CACHE_KEY = 'bn_dir_type_counts';

	/**
	 * TTL for the gated per-type count cache. Event-busted, so this only bounds
	 * staleness from raw user deletion (which can orphan an assignment row without
	 * firing a member-type event) — the INNER JOIN wp_users already keeps orphans
	 * out of the number, this just refreshes the cached snapshot.
	 */
	private const TYPE_COUNTS_TTL = 3600;

	/**
	 * Members shown per directory page.
	 *
	 * 24 divides evenly into the 1, 2, 3 and 4 column grids, so no page ends on a
	 * part-filled row that reads as the end of the list. The server-rendered
	 * page, the pager and the REST default all read this one value.
	 *
	 * @return int Between 1 and 50.
	 */
	public static function page_size(): int {
		/**
		 * Filters how many members one directory page shows.
		 *
		 * Pick a multiple of 12 to keep every grid width full.
		 *
		 * @since 1.3.1
		 *
		 * @param int $per_page Members per page, default 24.
		 */
		return max( 1, min( 50, (int) apply_filters( 'buddynext_member_directory_per_page', self::DEFAULT_LIMIT ) ) );
	}

	/**
	 * Return a cursor-paginated list of members.
	 *
	 * Supported $filters keys:
	 *   'search'            (string)  — OR LIKE match against display_name, user_login,
	 *                                   and every searchable field's privacy-safe
	 *                                   `bn_field_{key}` usermeta mirror. Because the
	 *                                   mirror only holds values whose effective
	 *                                   visibility resolves to public (written by
	 *                                   ProfileService per the searchable_mirror
	 *                                   contract), matching the mirror needs no
	 *                                   per-row visibility check.
	 *   'location'          (string)  — LIKE match against the location mirrors the viewer
	 *                                   may read: public for everyone, members-only too
	 *                                   for a logged-in viewer.
	 *   'space_id'          (int)     — restrict to active members of this space.
	 *   'exclude_space_id'  (int)     — leave out active members of this space (the invite
	 *                                   picker). The caller gates it on the roster.
	 *   'exclude_space_bans' (bool)    — with exclude_space_id, also leave out users banned
	 *                                   from it. The caller gates it on the ban list.
	 *   'connection_status' (string)  — 'connections' restricts to accepted connections
	 *                                   of the viewer. 'everyone' (default) applies no filter.
	 *   'online_only'       (bool)    — restrict to users active within PresenceService::online_window().
	 *   'sort'              (string)  — a key of sort_options(): 'newest', 'alphabetical' or
	 *                                   'online' (recently active). Aliases resolve through
	 *                                   normalize_sort() ('most_active' is 'online'); an unknown
	 *                                   or hidden sort falls back to default_sort().
	 *   'with_total'        (bool)    — false skips the exact COUNT (total is null) for
	 *                                   callers that never show it. Default true.
	 *
	 * @param int         $viewer_id ID of the viewing user (excluded from results).
	 * @param string|null $cursor    Opaque pagination cursor from a previous page.
	 * @param int         $per_page  Number of members per page (max 50).
	 * @param array       $filters   Optional associative filter/sort options.
	 * @return array{items: array[], next_cursor: string|null, total: int|null} total is null when $filters['with_total'] is false.
	 */
	public function list_members( int $viewer_id = 0, ?string $cursor = null, int $per_page = 0, array $filters = array() ): array {
		global $wpdb;

		$per_page    = min( $per_page > 0 ? $per_page : self::page_size(), 50 );
		$cursor_data = $this->decode_cursor( $cursor );

		// Normalise filter values.
		$search   = isset( $filters['search'] ) ? trim( (string) $filters['search'] ) : '';
		$location = isset( $filters['location'] ) ? trim( (string) $filters['location'] ) : '';
		// An owner who turned Location Off must not leave members filterable by it.
		// Dropped from $filters too, because the result cache below is keyed on them.
		if ( '' !== $location && buddynext_service( 'profiles' )->field_is_off( 'location' ) ) {
			$location = '';
			unset( $filters['location'] );
		}
		$member_type       = isset( $filters['member_type'] ) ? sanitize_key( (string) $filters['member_type'] ) : '';
		$space_id          = isset( $filters['space_id'] ) ? (int) $filters['space_id'] : 0;
		$exclude_space_id  = isset( $filters['exclude_space_id'] ) ? (int) $filters['exclude_space_id'] : 0;
		$connection_status = isset( $filters['connection_status'] ) ? (string) $filters['connection_status'] : 'everyone';
		$relation          = isset( $filters['relation'] ) ? (string) $filters['relation'] : '';
		$online_only       = ! empty( $filters['online_only'] );
		// Presence is hidden from logged-out visitors (owner decision). "Online
		// only" narrows the list to currently-online members, which discloses
		// presence indirectly, so it is ignored for a viewer who can't see it.
		if ( $online_only && ! PresenceService::visible_to_viewer( (int) $viewer_id ) ) {
			$online_only = false;
		}
		$sort = $this->normalize_sort( (string) ( $filters['sort'] ?? '' ), (int) $viewer_id );

		/**
		 * Filter the member-directory query args before the SQL is built.
		 *
		 * Adjust pagination or the sort mode (Pro can add tier/role filtering).
		 * To register an entirely new ordering, combine the returned 'sort' with
		 * the buddynext_member_directory_order_by filter below.
		 *
		 * @param array  $query_args { per_page:int, sort:string, filters:array }.
		 * @param string $scope      Always 'member_directory'.
		 * @param int    $viewer_id  Viewing user ID.
		 */
		$query_args = (array) apply_filters(
			'buddynext_member_directory_query_args',
			array(
				'per_page' => $per_page,
				'sort'     => $sort,
				'filters'  => $filters,
			),
			'member_directory',
			$viewer_id
		);
		$per_page   = min( (int) ( $query_args['per_page'] ?? $per_page ), 50 );
		$sort       = (string) ( $query_args['sort'] ?? $sort );

		// 'online' is a SORT (most-recently-active first), NOT a filter — it must
		// show every member, just ordered by presence. Restricting to online-only
		// here made the option silently duplicate the separate "Online only"
		// checkbox AND, because the directory excludes the viewer, produced a
		// confusing empty list when the viewer was the only one online. Online-only
		// filtering now happens solely via the explicit checkbox ($online_only).
		// The activity-meta JOIN + ORDER BY for 'online' sort are unaffected.

		// Result-set cache — keyed on all normalised inputs that shape the output.
		// A per-viewer version salt (bumped by bust_viewer() on block/unblock)
		// invalidates a blocker's cached pages the instant their block list changes
		// — without enumerating every cursor/filter key, and works with or without a
		// persistent object cache. 60-second TTL otherwise balances freshness vs load.
		$cache_ver     = CacheService::last_changed( self::CACHE_GROUP, 'dir:' . $viewer_id );
		$cache_key     = 'bn_dir_' . md5( (string) wp_json_encode( array( $viewer_id, $cursor, $per_page, $filters, $cache_ver ) ) );
		$cached_result = wp_cache_get( $cache_key, self::CACHE_GROUP ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.NoCaching
		if ( false !== $cached_result ) {
			return (array) $cached_result;
		}

		// ------------------------------------------------------------------ //
		// Build SELECT — scalar subqueries for computed card fields.
		// ------------------------------------------------------------------ //

		// follower_count is resolved after the main query from the denormalised
		// bn_follower_count usermeta (T9), so it matches FollowService::follower_count()
		// exactly instead of a second, divergent per-row COUNT(*) subquery that also
		// counted pending follows. is_online is resolved from the last_active column the
		// always-present bn_presence JOIN selects (see below). Both SELECT columns are
		// omitted from the scalar-subquery block here.

		// mutual_connection_count is computed post-query to avoid the MySQL 5.7
		// "Can't reopen table" error that occurs when bn_connections is referenced
		// twice inside a correlated SELECT-list subquery (even with different aliases).
		$viewer_id_safe = (int) $viewer_id;

		// ------------------------------------------------------------------ //
		// Build JOIN clauses.
		// ------------------------------------------------------------------ //

		$joins  = array();
		$params = array( $viewer_id );

		// Space membership JOIN — restrict to active members of a specific space.
		if ( $space_id > 0 ) {
			$joins[] = $wpdb->prepare(
				"INNER JOIN {$wpdb->prefix}bn_space_members sm
				 ON sm.user_id = u.ID AND sm.space_id = %d AND sm.status = 'active'",
				$space_id
			);
		}

		// Connection filter JOIN — restrict to accepted connections of the viewer.
		if ( 'connections' === $connection_status && $viewer_id > 0 ) {
			$joins[] = $wpdb->prepare(
				"INNER JOIN {$wpdb->prefix}bn_connections bcon
				 ON bcon.status = 'accepted'
				 AND (
				     (bcon.requester_id = %d AND bcon.recipient_id = u.ID)
				     OR (bcon.recipient_id = %d AND bcon.requester_id = u.ID)
				 )",
				$viewer_id,
				$viewer_id
			);
		}

		// Following filter JOIN — restrict to users the viewer follows. Applied as
		// a native JOIN (not a post-query filter) so the COUNT/total and cursor
		// reflect only followed users.
		if ( 'following' === $relation && $viewer_id > 0 ) {
			// Only ACCEPTED follows (status='approved'). A request to follow a
			// private account is stored status='pending' until approved; without
			// this filter the directory "Following" tab listed those pending
			// accounts, diverging from every other following surface.
			$joins[] = $wpdb->prepare(
				"INNER JOIN {$wpdb->prefix}bn_follows bfol
				 ON bfol.follower_id = %d AND bfol.following_id = u.ID AND bfol.status = 'approved'",
				$viewer_id
			);
		}

		// bn_presence LEFT JOIN — always present. The online filter/sort use the
		// indexed INT last_active column (sargable, unlike the old CAST(meta_value)
		// usermeta scan), AND every card's is_online dot reads last_active straight
		// from the row. That folds what was a per-card last_active_at() lookup (an N+1
		// across the page) into this one query; bn_presence.user_id is the PK, so the
		// join is a single index lookup per row.
		$joins[]         = "LEFT JOIN {$wpdb->prefix}bn_presence AS pres ON pres.user_id = u.ID";
		$presence_select = ', COALESCE(pres.last_active, 0) AS last_active';

		// $joins always carries at least the bn_presence JOIN above, so no empty guard.
		$join_sql = "\n" . implode( "\n", $joins );

		// ------------------------------------------------------------------ //
		// Build WHERE clauses.
		// ------------------------------------------------------------------ //

		// Exclude members hidden from this viewer (blocks either way, hide-posts,
		// shadow ban) and directory-opted-out and held members. NOT EXISTS (not NOT IN)
		// both avoids the MySQL 5.7 "Can't reopen table" error with the self-joined
		// mutual subquery AND stays bounded at scale. The canonical set shared with
		// the server-rendered directory (exclusion_clauses) so the two never diverge.
		$where_clauses = array_merge(
			array( 'u.ID != %d' ),
			self::exclusion_clauses( 'u.ID', $viewer_id )
		);

		$pin_id = 0;
		if ( '' !== $search ) {
			// Route through the shared FULLTEXT bn_search_index engine (the same
			// SearchService::match_member_ids() primitive the SSR directory, unified
			// search, Explore, and /search/members use) so EVERY member-search surface
			// returns the same members for a query. Matched on indexed content (display
			// name + bio + headline + public searchable fields), not a per-mirror
			// leading-wildcard usermeta scan. The suspended/shadowban/dir-opt-out/block
			// gate already lives in $where_clauses above; this adds only the match set
			// (intval-interpolated, no placeholders). An empty match → no results.
			// The viewer is passed so a logged-in member's search also reaches
			// members-visibility profile values, exactly as Explore does. Anonymous
			// callers resolve to 0 and never touch that column.
			$match_ids = buddynext_service( 'search' )->match_member_ids( $search, 500, get_current_user_id() );
			if ( empty( $match_ids ) ) {
				$where_clauses[] = '1 = 0';
			} else {
				$where_clauses[] = 'u.ID IN ( ' . implode( ',', array_map( 'intval', $match_ids ) ) . ' )';
				$pin_id          = $this->pinned_handle_id( $search, $match_ids );
			}
		}

		if ( '' !== $location ) {
			// Match only the mirrors this viewer may read. sync_search_mirror() already
			// resolved each value's effective visibility into one key: public values in
			// bn_field_location, members-only in bn_mfield_location, connections/private
			// in neither. EXISTS (not a JOIN) so a member with both rows counts once;
			// MySQL runs it as a semijoin on the meta_key index range of these keys.
			$loc_keys = array( 'bn_field_location' );
			if ( $viewer_id > 0 ) {
				$loc_keys[] = ProfileService::MEMBERS_MIRROR_PREFIX . 'location';
			}
			$where_clauses[] = "EXISTS ( SELECT 1 FROM {$wpdb->usermeta} AS um_loc
				WHERE um_loc.user_id = u.ID
				AND um_loc.meta_key IN ( " . implode( ', ', array_fill( 0, count( $loc_keys ), '%s' ) ) . ' )
				AND um_loc.meta_value LIKE %s )';
			array_push( $params, ...$loc_keys );
			$params[] = '%' . $wpdb->esc_like( $location ) . '%';
		}

		if ( '' !== $member_type ) {
			// Filter via the indexed bn_member_type_assignments table (idx_type_id)
			// instead of the unindexable bn_member_type usermeta value scan. An
			// unknown slug resolves to type_id 0 → matches nobody (correct empty set).
			$mt_row          = buddynext_service( 'member_types' )->get_by_slug( $member_type );
			$mt_id           = ( is_array( $mt_row ) && isset( $mt_row['id'] ) ) ? (int) $mt_row['id'] : 0;
			$where_clauses[] = "EXISTS ( SELECT 1 FROM {$wpdb->prefix}bn_member_type_assignments mta WHERE mta.user_id = u.ID AND mta.type_id = %d )";
			$params[]        = $mt_id;
		}

		if ( $exclude_space_id > 0 ) {
			// In SQL, before the count snapshot, so pages stay full and the total matches.
			// A primary-key (space_id, user_id) probe per row.
			$where_clauses[] = "NOT EXISTS ( SELECT 1 FROM {$wpdb->prefix}bn_space_members sx WHERE sx.space_id = %d AND sx.user_id = u.ID AND sx.status = 'active' )";
			$params[]        = $exclude_space_id;
			if ( ! empty( $filters['exclude_space_bans'] ) ) {
				// Primary-key (space_id, user_id) probe, as above.
				$where_clauses[] = "NOT EXISTS ( SELECT 1 FROM {$wpdb->prefix}bn_space_bans bx WHERE bx.space_id = %d AND bx.user_id = u.ID )";
				$params[]        = $exclude_space_id;
			}
		}

		if ( $online_only ) {
			$where_clauses[] = 'pres.last_active > UNIX_TIMESTAMP() - ' . PresenceService::online_window() . PresenceService::hidden_sql( 'u.ID', (int) $viewer_id );
		}

		// Snapshot the filter-only WHERE for the bounded total (A6e): the count must NOT
		// carry the keyset cursor added below, or the "N members" label would shrink as
		// the client pages deeper. Same filter set + cap as the page query, no cursor.
		$count_clauses = $where_clauses;
		$count_params  = $params;

		// The exact-handle member is pinned to row 1 of page 1 (see ORDER BY below),
		// so every later page leaves them out of the keyset instead of repeating them.
		if ( $pin_id > 0 && null !== $cursor_data ) {
			$where_clauses[] = 'u.ID <> ' . (int) $pin_id;
		}

		// ------------------------------------------------------------------ //
		// Cursor WHERE — per-sort composite keyset.
		// ------------------------------------------------------------------ //

		if ( null !== $cursor_data ) {
			switch ( $sort ) {
				case 'alphabetical':
					if ( isset( $cursor_data['name'], $cursor_data['id'] ) ) {
						$where_clauses[] = '(u.display_name > %s OR (u.display_name = %s AND u.ID > %d))';
						$params[]        = $cursor_data['name'];
						$params[]        = $cursor_data['name'];
						$params[]        = (int) $cursor_data['id'];
					}
					break;

				case 'most_active':
				case 'online':
					if ( isset( $cursor_data['id'] ) ) {
						// The cursor carries only the pivot member's id, never their raw
						// last_active. A card shows presence as a privacy-aware boolean
						// (is_user_online_at), so putting the exact timestamp in the cursor
						// leaked a precision the card withholds — and did so even for a
						// member who has HIDDEN their presence. Resolve the pivot value
						// server-side from the id instead: a PRIMARY-KEY lookup on
						// bn_presence (user_id is the PK), not a scan, so no new cost at
						// scale. A legacy cursor that still carries last_active is honoured
						// directly so pages in flight during deploy do not break.
						$pivot_id     = (int) $cursor_data['id'];
						$pivot_active = isset( $cursor_data['last_active'] )
							? (int) $cursor_data['last_active']
							// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
							: (int) $wpdb->get_var( $wpdb->prepare( 'SELECT ' . $this->activity_sort_sql( 'u.ID', 'pres.last_active', (int) $viewer_id ) . " FROM {$wpdb->users} u LEFT JOIN {$wpdb->prefix}bn_presence pres ON pres.user_id = u.ID WHERE u.ID = %d", $pivot_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the sort key is built from fixed column names and constants.

						// The sort key must mirror the ORDER BY — a user with no bn_presence
						// row is NULL from the LEFT JOIN, and a NULL comparison yields NULL
						// (never TRUE), so the row would slip past the cursor and repeat on
						// every page (infinite loop). The key COALESCEs to 0, keeping the keyset total.
						$bn_key          = $this->activity_sort_sql( 'u.ID', 'pres.last_active', (int) $viewer_id );
						$where_clauses[] = "({$bn_key} < %d OR ({$bn_key} = %d AND u.ID < %d))";
						$params[]        = $pivot_active;
						$params[]        = $pivot_active;
						$params[]        = $pivot_id;
					}
					break;

				case 'newest':
				default:
					// Keyset on the PRIMARY KEY: for an AUTO_INCREMENT users table ID
					// order IS registration order, so `u.ID < cursor` is a clean index
					// range (no filesort, no unindexed user_registered range). A legacy
					// cursor that still carries 'registered' is honoured via its 'id'.
					if ( isset( $cursor_data['id'] ) ) {
						$where_clauses[] = 'u.ID < %d';
						$params[]        = (int) $cursor_data['id'];
					}
					break;
			}
		}

		$where_sql = implode( "\n   AND ", $where_clauses );

		// ------------------------------------------------------------------ //
		// Build ORDER BY clause.
		// ------------------------------------------------------------------ //

		switch ( $sort ) {
			case 'alphabetical':
				// Opt-in, non-default sort. wp_users has no index on display_name (core
				// indexes ID / user_login / user_nicename / user_email only), and it is a
				// CORE table we do not ALTER, so this filesorts the filtered candidate set.
				// Accepted at current scale per the directory-UX ruling: the DEFAULT sort
				// (newest) is filesort-free, and A-Z browsing is a deliberate minority
				// action over a set already narrowed by search/type/location filters. If
				// A-Z ever becomes a primary entry point, denormalise a sort_name column
				// into an own table and key it — do NOT index wp_users.
				$order_sql = 'ORDER BY u.display_name ASC, u.ID ASC';
				break;

			case 'most_active':
			case 'online':
				// Opt-in, non-default sort. last_active lives in the LEFT-JOINed
				// bn_presence, and the COALESCE (required so never-present users don't
				// break the keyset — see the cursor comment above) makes any index on
				// pres.last_active unusable for this ORDER BY, so it filesorts the filtered
				// set. Accepted at current scale per the same ruling: default is
				// filesort-free, this is a minority sort, and the alternative — driving the
				// query INNER from bn_presence(last_active) — would trade the correctness of
				// the NULL-safe keyset for speed on a non-primary path. Denormalise a
				// last_active column onto the directory row if this becomes primary.
				$order_sql = 'ORDER BY ' . $this->activity_sort_sql( 'u.ID', 'pres.last_active', (int) $viewer_id ) . ' DESC, u.ID DESC';
				break;

			case 'newest':
			default:
				// ID DESC == newest-first on an AUTO_INCREMENT users table, and ID is
				// the PRIMARY KEY — a pure backward index scan, no filesort (wp_users
				// has no index on user_registered). This is the DEFAULT, so the hot path
				// is filesort-free; the two opt-in sorts above accept a bounded filesort.
				$order_sql = 'ORDER BY u.ID DESC';
				break;
		}

		/**
		 * Filter the member-directory ORDER BY clause (keyword stripped).
		 *
		 * The returned fragment is interpolated directly into the SQL, so it MUST
		 * contain only safe column references and ASC/DESC keywords — never user
		 * input. It MUST end with `u.ID ASC|DESC` as a tie-breaker, or keyset
		 * cursor pagination will silently skip/duplicate rows past page 1.
		 *
		 * @param string $order_by   Default clause without the leading 'ORDER BY'.
		 * @param int    $viewer_id  Viewing user ID.
		 * @param array  $query_args Resolved query args from buddynext_member_directory_query_args.
		 */
		$order_by  = (string) apply_filters(
			'buddynext_member_directory_order_by',
			(string) preg_replace( '/^ORDER BY /', '', $order_sql ),
			$viewer_id,
			$query_args
		);
		$order_sql = '' !== trim( $order_by ) ? 'ORDER BY ' . $order_by : $order_sql;
		if ( $pin_id > 0 && null === $cursor_data ) {
			$order_sql = 'ORDER BY u.ID = ' . (int) $pin_id . ' DESC, ' . (string) preg_replace( '/^ORDER BY /', '', $order_sql );
		}

		$params[] = $per_page + 1;

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT u.ID, u.display_name, u.user_registered{$presence_select}
				 FROM {$wpdb->users} u
				 {$join_sql}
				 WHERE {$where_sql}
				 {$order_sql}
				 LIMIT %d",
				...$params
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

		// EXACT total for the same filter set — no cap. This once stopped at 1,000 to avoid
		// scanning the match set, and the server-rendered directory matched it, so a
		// 100k community reported "1,000 members". WordPress counts users exactly on a site
		// of any size; measured here the filtered count over 100k members is ~70ms cold and
		// this whole method is cached, so it runs at most once per cache window. Use the
		// pre-cursor snapshot (A6e) so the total is stable across pages.
		// $count_params always carries at least the viewer id (the self-exclusion's %d), so
		// the prepare() path is always the right one -- there is no param-free case here.
		$count_where_sql = implode( "\n   AND ", $count_clauses );
		// The %d/%s placeholders live in the interpolated $count_where_sql fragment,
		// so phpcs can't see them in the literal string — UnfinishedPrepare is a
		// false positive here.
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		// A caller that never shows the total (the sidebar's newest-members widgets)
		// passes with_total => false: at 100k members this COUNT is the most
		// expensive query on the page when there is no persistent object cache.
		$total = ( ! array_key_exists( 'with_total', $filters ) || ! empty( $filters['with_total'] ) )
			? (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(*) FROM {$wpdb->users} u {$join_sql} WHERE {$count_where_sql}",
					...$count_params
				)
			)
			: null;
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare

		$rows     = (array) $rows;
		$has_more = count( $rows ) > $per_page;

		if ( $has_more ) {
			$rows = array_slice( $rows, 0, $per_page );
		}

		// Prefetch all user meta in one query to avoid N+1 lookups in the map below.
		$user_ids = wp_list_pluck( $rows, 'ID' );
		if ( ! empty( $user_ids ) ) {
			update_meta_cache( 'user', $user_ids );
		}

		// Compute mutual connection counts post-query in a single batch to avoid
		// the MySQL 5.7 "Can't reopen table" error that would occur if bn_connections
		// were referenced twice in correlated SELECT-list subqueries.
		// The viewer's peer set stays in SQL as a derived table. It used to be SELECTed into
		// a PHP array and then interpolated back as an IN(...) list: for a member with 10k
		// connections that is 10,000 ints round-tripped and a ~80KB SQL string, rebuilt
		// uncached on every directory page view. The cost is O(viewer's degree), so it is
		// the hubs — community managers, the people with the biggest graphs — who melt, on
		// the surface every member loads.
		//
		// NOT paginated, deliberately. The card asks for a LIMIT on this query; a truncated
		// peer set silently produces WRONG mutual counts, which is worse than a slow correct
		// one. The fix is to stop materialising the set, not to cut it short.
		$mutual_counts = array();
		if ( $viewer_id_safe > 0 && ! empty( $user_ids ) ) {
			$uid_in = implode( ',', array_map( 'intval', $user_ids ) );

			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$m_rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT t.target_id, COUNT(*) AS cnt
					   FROM (
					       SELECT CASE WHEN c.requester_id IN ({$uid_in}) THEN c.requester_id ELSE c.recipient_id END AS target_id,
					              CASE WHEN c.requester_id IN ({$uid_in}) THEN c.recipient_id ELSE c.requester_id END AS peer_id
					         FROM {$wpdb->prefix}bn_connections c
					        WHERE c.status = 'accepted'
					          AND ( c.requester_id IN ({$uid_in}) OR c.recipient_id IN ({$uid_in}) )
					   ) t
					   INNER JOIN (
					       SELECT CASE WHEN v.requester_id = %d THEN v.recipient_id ELSE v.requester_id END AS uid
					         FROM {$wpdb->prefix}bn_connections v
					        WHERE v.status = 'accepted'
					          AND ( v.requester_id = %d OR v.recipient_id = %d )
					   ) vp ON vp.uid = t.peer_id
					  GROUP BY t.target_id",
					$viewer_id_safe,
					$viewer_id_safe,
					$viewer_id_safe
				),
				ARRAY_A
			);
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

			foreach ( (array) $m_rows as $mr ) {
				$mutual_counts[ (int) $mr['target_id'] ] = (int) $mr['cnt'];
			}
		}

		$blocks = buddynext_service( 'blocks' );

		// Prime the user + usermeta caches for the whole page in two queries so the
		// per-row get_avatar_url() (user/email lookup) and get_user_meta() (bio) below
		// are cache hits rather than an N+1 across the page. Presence is already on the
		// row via the bn_presence JOIN, and follower counts are batch-resolved below.
		$row_ids = array_values( array_filter( array_map( static fn( $r ) => (int) $r['ID'], $rows ) ) );
		if ( $row_ids ) {
			\BuddyNext\Profile\AvatarService::prime( $row_ids );
			update_meta_cache( 'user', $row_ids );
			// Warm the viewer→peer restrict cache so the per-row is_user_online()
			// guard below resolves from cache instead of one query per member.
			$blocks->prime_restricted_cache( $viewer_id, $row_ids );
		}

		// Resolve follower counts from the denormalised bn_follower_count usermeta
		// (primed by update_meta_cache above), keeping the directory consistent with the
		// profile + O(1) per card. Any member whose counter row isn't seeded yet is
		// recounted once here, so the directory self-heals a page at a time (bounded to
		// the page size) instead of re-scanning bn_follows on every load forever.
		$follower_counts = array();
		$needs_recount   = array();
		foreach ( $row_ids as $uid ) {
			$meta = get_user_meta( $uid, 'bn_follower_count', true );
			if ( '' === $meta ) {
				$needs_recount[] = $uid;
			} else {
				$follower_counts[ $uid ] = (int) $meta;
			}
		}
		if ( $needs_recount ) {
			$counters = buddynext_service( 'counters' );
			foreach ( $needs_recount as $uid ) {
				$counters->recount_follow_counts( $uid );
				$follower_counts[ $uid ] = (int) get_user_meta( $uid, 'bn_follower_count', true );
			}
		}

		// Batched, and reduced to what this viewer may read: the card must not show
		// what the profile page hides.
		// ponytail: this result sits in the 60s bn_dir_ cache, so hiding a field can take
		// up to 60s to reach a list on a site with a persistent object cache.
		$identity = buddynext_service( 'profiles' )->card_identity_for( $viewer_id, $row_ids );

		$items = array_map(
			static function ( $r ) use ( $mutual_counts, $follower_counts, $viewer_id, $blocks, $identity ) {
				$uid = (int) $r['ID'];
				return array(
					'user_id'                 => $uid,
					'display_name'            => $r['display_name'],
					'avatar_url'              => get_avatar_url( $uid, array( 'size' => 96 ) ),
					'registered_at'           => $r['user_registered'],
					'headline'                => (string) ( $identity[ $uid ]['headline'] ?? '' ),
					'bio'                     => (string) ( $identity[ $uid ]['bio'] ?? '' ),
					// last_active comes from the always-present bn_presence JOIN, so this
					// resolves with no per-card presence query (restrict gate still applies).
					'is_online'               => $blocks->is_user_online_at( $viewer_id, $uid, (int) ( $r['last_active'] ?? 0 ) ),
					'follower_count'          => $follower_counts[ $uid ] ?? 0,
					'mutual_connection_count' => $mutual_counts[ $uid ] ?? 0,
				);
			},
			$rows
		);

		/**
		 * Filter the member-directory items before they are returned.
		 *
		 * Rerank or enrich the hydrated member rows. Removing items here does NOT
		 * adjust `total` or the cursor (both come from the unfiltered query), so
		 * use buddynext_member_directory_query_args for server-side exclusion and
		 * reserve this filter for reordering/enrichment.
		 *
		 * @param array  $items     Hydrated member rows for this page.
		 * @param string $scope     Always 'member_directory'.
		 * @param int    $viewer_id Viewing user ID.
		 * @param array  $query_args Resolved query args.
		 */
		$items = (array) apply_filters(
			'buddynext_member_directory_items',
			$items,
			'member_directory',
			$viewer_id,
			$query_args
		);

		$next_cursor = null;
		if ( $has_more && ! empty( $rows ) ) {
			$last = end( $rows );
			// shortcut: a page holding only the pinned member (per_page 1) keys the next
			// page on that member's sort position; no UI asks for one row per page.
			$next_cursor = $this->encode_cursor( $last, $sort );
		}

		$result = array(
			'items'       => $items,
			'next_cursor' => $next_cursor,
			'total'       => $total,
		);

		wp_cache_set( $cache_key, $result, self::CACHE_GROUP, self::CACHE_TTL ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.NoCaching

		return $result;
	}


	/**
	 * The members among $ids this viewer may see in a member list: the same rule as the
	 * directory (exclusion_clauses()), for a list that starts from ids (an online widget,
	 * a cached pool). One query; order kept.
	 *
	 * @param int[] $ids       Member ids.
	 * @param int   $viewer_id Viewer; 0 for a guest.
	 * @return int[]
	 */
	public static function listable_ids( array $ids, int $viewer_id ): array {
		global $wpdb;

		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
		if ( array() === $ids ) {
			return array();
		}

		$where = implode( ' AND ', self::exclusion_clauses( 'u.ID', $viewer_id ) );
		$in    = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- $where is literal SQL from exclusion_clauses(); $in is placeholders.
		$keep = array_flip(
			array_map(
				'intval',
				(array) $wpdb->get_col( $wpdb->prepare( "SELECT u.ID FROM {$wpdb->users} u WHERE u.ID IN ({$in}) AND {$where}", $ids ) )
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		return array_values( array_filter( $ids, static fn( int $id ): bool => isset( $keep[ $id ] ) ) );
	}

	/**
	 * Who may be FOUND: the one rule every member-discovery surface applies.
	 *
	 * The directory, its search, "People to follow" (friends-of-friends, shared
	 * interests and the random fill) and the Explore people deck all read this,
	 * so a member hidden from one is hidden from all. Excluded: a member hidden
	 * from this viewer by the read rule (PrivacyService::hidden_members_where(): a
	 * block either way, a hide-posts suspension or a shadow ban; nothing for site
	 * staff), a profile set to "Only me" (PrivacyService::unlisted_where(); the
	 * member and staff still see it), the "Show me in the member directory" opt-out, and an account still
	 * waiting for administrator approval (ApprovalGuard::held_where()). A plain
	 * suspension locks actions only and does not hide the member (1.3.1).
	 * Each is a correlated NOT EXISTS on an indexed key, so the cost is bounded per
	 * candidate row and there is no materialised id list. NOT EXISTS rather than
	 * NOT IN: a NOT IN subquery cannot be reopened beside the directory's
	 * self-joined mutual-connection subquery on MySQL 5.7.
	 *
	 * @since 1.3.0 Public, shared by every suggestion source; adds the approval hold.
	 * @since 1.3.1 Takes the viewer; the read rule replaces the suspension arms.
	 *
	 * @param string $user_col  Correlated user-id column of the outer query, always
	 *                          table-qualified (`u.ID`, `f.following_id`).
	 * @param int    $viewer_id Viewer; 0 for a guest or a cache shared across viewers.
	 * @return string[] Literal SQL clauses (no placeholders), plus the network member scope.
	 */
	public static function exclusion_clauses( string $user_col, int $viewer_id ): array {
		global $wpdb;

		$user_col = (string) preg_replace( '/[^a-zA-Z0-9_.]/', '', $user_col );

		$clauses = array(
			"NOT EXISTS (
			    SELECT 1 FROM {$wpdb->usermeta} um_dir
			    WHERE um_dir.user_id = {$user_col}
			      AND um_dir.meta_key = 'bn_privacy_show_in_directory'
			      AND um_dir.meta_value = '0'
			  )",
			ApprovalGuard::held_where( $user_col ),
		);

		$privacy = buddynext_service( 'privacy' );
		foreach ( array( $privacy->hidden_members_where( $user_col, $viewer_id, true ), $privacy->unlisted_where( $user_col, $viewer_id ) ) as $hidden ) {
			if ( '' !== $hidden ) {
				$clauses[] = $hidden;
			}
		}

		// Network only: a member is a user with a role on the main site.
		$scope = buddynext_member_scope_sql( $user_col );
		if ( '' !== $scope ) {
			$clauses[] = $scope;
		}

		return $clauses;
	}

	/**
	 * Per-member-type counts that MATCH the directory listing exactly.
	 *
	 * Counts are computed with the SAME predicate list_members() applies for a
	 * `member_type` filter: an INNER JOIN to wp_users (so assignment rows left
	 * behind for deleted users never inflate the number) plus the shared
	 * suspended / shadow-banned / directory-opt-out discovery gate, then the viewer
	 * is removed from their own type(s) to mirror list_members()'s `u.ID != viewer`.
	 * The net effect: clicking a "By type" facet of N lands on a list of exactly N
	 * members.
	 *
	 * Caching split: the heavy grouped scan is VIEWER-INDEPENDENT (discovery gate
	 * only) so it is cached once under TYPE_COUNTS_CACHE_KEY and shared by every
	 * viewer; the per-viewer part is only a single indexed lookup of the viewer's
	 * own type ids, subtracted at read time — so no per-viewer cache entry is
	 * needed. (The viewer's bidirectional blocks are NOT folded in here, unlike the
	 * live list, because that would make the count viewer-specific and defeat the
	 * shared cache; blocks in the directory are rare and only ever shift a facet by
	 * the count of blocked members in that one type.)
	 *
	 * @param int $viewer_id Viewing user (removed from their own type counts).
	 * @return array<int,int> type_id => visible member count.
	 */
	public function type_member_counts( int $viewer_id = 0 ): array {
		$counts = $this->gated_type_member_counts();

		if ( $viewer_id > 0 ) {
			foreach ( $this->viewer_directory_type_ids( $viewer_id ) as $type_id ) {
				if ( isset( $counts[ $type_id ] ) && $counts[ $type_id ] > 0 ) {
					--$counts[ $type_id ];
				}
			}
		}

		return $counts;
	}

	/**
	 * Viewer-independent, discovery-gated member count per type_id.
	 *
	 * One grouped query: assignment rows INNER JOINed to wp_users (orphan-free)
	 * and filtered by the shared directory discovery gate, GROUP BY type_id. Cached
	 * in the 'buddynext' group; MemberTypeService busts TYPE_COUNTS_CACHE_KEY on
	 * every type/assignment change so the snapshot stays fresh.
	 *
	 * @return array<int,int> type_id => gated member count (types with no gated members are absent).
	 */
	private function gated_type_member_counts(): array {
		$cached = wp_cache_get( self::TYPE_COUNTS_CACHE_KEY, self::CACHE_GROUP ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.NoCaching
		if ( is_array( $cached ) ) {
			return $cached;
		}

		global $wpdb;

		// The gate fragments carry NO placeholders (they interpolate only trusted
		// table names / literal meta keys), so they are safe to embed directly. The
		// guest form: the counts are shared by every viewer.
		$exclusions = implode( "\n     AND ", self::exclusion_clauses( 'u.ID', 0 ) );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results(
			"SELECT mta.type_id AS type_id, COUNT(*) AS member_count
			   FROM {$wpdb->prefix}bn_member_type_assignments mta
			   INNER JOIN {$wpdb->users} u ON u.ID = mta.user_id
			  WHERE {$exclusions}
			  GROUP BY mta.type_id",
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$counts = array();
		foreach ( (array) $rows as $row ) {
			$counts[ (int) $row['type_id'] ] = (int) $row['member_count'];
		}

		wp_cache_set( self::TYPE_COUNTS_CACHE_KEY, $counts, self::CACHE_GROUP, self::TYPE_COUNTS_TTL ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.NoCaching

		return $counts;
	}

	/**
	 * The type ids the viewer is discovery-visible under (usually one in Free).
	 *
	 * Returns a type id ONLY when the viewer both holds that type AND passes the
	 * discovery gate — i.e. exactly the rows that were counted in
	 * gated_type_member_counts() — so subtracting one per returned id can never
	 * push a facet negative or double-subtract a gated-out viewer. Single indexed
	 * lookup on the viewer's user_id; not cached (already O(1)).
	 *
	 * @param int $viewer_id Viewing user.
	 * @return int[] Type ids to decrement for this viewer.
	 */
	private function viewer_directory_type_ids( int $viewer_id ): array {
		global $wpdb;

		$exclusions = implode( "\n     AND ", self::exclusion_clauses( 'u.ID', 0 ) );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT mta.type_id
				   FROM {$wpdb->prefix}bn_member_type_assignments mta
				   INNER JOIN {$wpdb->users} u ON u.ID = mta.user_id
				  WHERE mta.user_id = %d
				    AND {$exclusions}",
				$viewer_id
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return array_map( 'intval', (array) $ids );
	}

	/**
	 * Build the directory WHERE-injection fragment for the server-rendered page
	 * (templates/directory/members.php). Returns the SAME exclusion + filter logic
	 * list_members() applies — exclusion_clauses() (members hidden from the viewer by
	 * the read rule: a block either way, a hide-posts suspension or a shadow ban, none
	 * for staff; held accounts; directory opt-out), the member-type filter (indexed
	 * bn_member_type_assignments, NOT a usermeta value scan), and the online filter
	 * (indexed bn_presence EXISTS) — as correlated subqueries, never as a
	 * materialised IN / NOT IN id list. The SSR injects the prepared fragment via a
	 * `pre_user_query` clause so the WP_User_Query (and its COUNT) stay bounded at
	 * 50k members.
	 *
	 * @param int    $viewer_id Viewing user (folds in their block relationships).
	 * @param array  $args      { member_type?: string slug, online_only?: bool }.
	 * @param string $user_col  Correlated user-id column (e.g. "wp_users.ID").
	 * @return array{0:string,1:array} [ SQL fragment with %d/%s placeholders, prepare params ].
	 */
	public function directory_filter_sql( int $viewer_id, array $args, string $user_col ): array {
		global $wpdb;

		/*
		 * Exclude the viewer themselves (matches list_members' `u.ID != %d`; for a
		 * logged-out viewer this is `!= 0`, which excludes nobody), then the shared
		 * suspended / shadow-banned / directory-opt-out subqueries.
		 *
		 * `count_viewer` opts OUT of the self-exclusion. It exists for the HEADER
		 * count, which states the size of the community rather than the length of
		 * the grid: a member is part of their own community even though the
		 * directory does not show them their own card. The grid, its pagination
		 * and its empty states all keep the exclusion, so only the headline number
		 * differs — deliberately, and by exactly one.
		 */
		$bn_count_viewer = ! empty( $args['count_viewer'] );

		$clauses = $bn_count_viewer
			? self::exclusion_clauses( $user_col, $viewer_id )
			: array_merge(
				array( "{$user_col} != %d" ),
				self::exclusion_clauses( $user_col, $viewer_id )
			);
		$params  = $bn_count_viewer ? array() : array( $viewer_id );

		// Member-type filter via the indexed assignments table (idx_type_id) rather
		// than the unindexable bn_member_type usermeta value scan. An unknown slug
		// resolves to type_id 0 → matches nobody (correct empty result).
		$member_type = isset( $args['member_type'] ) ? (string) $args['member_type'] : '';
		if ( '' !== $member_type ) {
			$type_row  = buddynext_service( 'member_types' )->get_by_slug( $member_type );
			$type_id   = ( is_array( $type_row ) && isset( $type_row['id'] ) ) ? (int) $type_row['id'] : 0;
			$clauses[] = "EXISTS ( SELECT 1 FROM {$wpdb->prefix}bn_member_type_assignments mta WHERE mta.user_id = {$user_col} AND mta.type_id = %d )";
			$params[]  = $type_id;
		}

		// Online filter — indexed bn_presence range, EXISTS not a 30-50k IN list.
		// Skipped for a viewer who can't see presence (logged-out, owner decision),
		// so the count path matches list_members' own gated online_only and an
		// anonymous visitor cannot narrow the community to its online members.
		if ( ! empty( $args['online_only'] ) && PresenceService::visible_to_viewer( $viewer_id ) ) {
			$online_window = PresenceService::online_window();
			$clauses[]     = "EXISTS ( SELECT 1 FROM {$wpdb->prefix}bn_presence p_on WHERE p_on.user_id = {$user_col} AND p_on.last_active > UNIX_TIMESTAMP() - {$online_window} )" . PresenceService::hidden_sql( $user_col, (int) $viewer_id );
		}

		return array( implode( ' AND ', $clauses ), $params );
	}

	/**
	 * A ready `pre_user_query` callback that injects the bounded directory filter
	 * into a WP_User_Query's WHERE clause.
	 *
	 * The server-rendered directory (templates/directory/members.php) adds this so
	 * its member grid AND its SQL_CALC_FOUND_ROWS count apply the same exclusions
	 * and filters as the REST list_members() — without the template ever touching
	 * $wpdb. All SQL preparation stays in the service layer; the caller only wires
	 * the returned callback onto the `pre_user_query` action around its query.
	 *
	 * @param int   $viewer_id Viewing user (folds in their block relationships).
	 * @param array $args      { member_type?: string slug, online_only?: bool }.
	 * @return callable A `pre_user_query` callback: fn( \WP_User_Query ): void.
	 */
	public function pre_user_query_callback( int $viewer_id, array $args ): callable {
		global $wpdb;

		list( $frag, $frag_params ) = $this->directory_filter_sql( $viewer_id, $args, $wpdb->users . '.ID' );

		return static function ( $query ) use ( $frag, $frag_params ): void {
			if ( '' === trim( (string) $frag ) ) {
				return;
			}
			global $wpdb;
			$clause              = ! empty( $frag_params )
				? $wpdb->prepare( $frag, ...$frag_params ) // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				: $frag;
			$query->query_where .= ' AND ' . $clause; // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		};
	}

	/**
	 * Old sort words that still arrive (saved links, REST and block values) => the sort they mean.
	 */
	private const SORT_ALIASES = array(
		'registered'   => 'newest',
		'display_name' => 'alphabetical',
		'post_count'   => 'online',
		'most_active'  => 'online',
		'active'       => 'online',
	);

	/**
	 * The sorts the directory offers this viewer, key => label.
	 *
	 * 'online' orders by when members were last seen, so a viewer who cannot see
	 * presence is not offered it, whatever the filter returns.
	 *
	 * @param int $viewer_id Viewing user (0 = logged out).
	 * @return array<string,string>
	 */
	public function sort_options( int $viewer_id ): array {
		$options = array(
			'newest'       => __( 'Newest first', 'buddynext' ),
			'alphabetical' => __( 'Alphabetical', 'buddynext' ),
			'online'       => __( 'Recently active', 'buddynext' ),
		);

		/**
		 * Filter the member directory sort options.
		 *
		 * Remove a key to hide that sort. A key list_members() does not know also
		 * needs buddynext_member_directory_order_by to order by it.
		 *
		 * @param array<string,string> $options   Sort key => label.
		 * @param int                  $viewer_id Viewing user (0 = logged out).
		 */
		$options = (array) apply_filters( 'buddynext_member_directory_sort_options', $options, $viewer_id );

		if ( ! PresenceService::visible_to_viewer( $viewer_id ) ) {
			unset( $options['online'] );
		}

		return empty( $options ) ? array( 'newest' => __( 'Newest first', 'buddynext' ) ) : $options;
	}

	/**
	 * The sort the directory opens on for this viewer: one of sort_options().
	 *
	 * @param int $viewer_id Viewing user (0 = logged out).
	 * @return string
	 */
	public function default_sort( int $viewer_id ): string {
		$options = $this->sort_options( $viewer_id );

		/**
		 * Filter the member directory's default sort.
		 *
		 * @param string $sort      Default 'newest'. Must be a sort_options() key.
		 * @param int    $viewer_id Viewing user (0 = logged out).
		 */
		$sort = (string) apply_filters( 'buddynext_member_directory_default_sort', 'newest', $viewer_id );

		return isset( $options[ $sort ] ) ? $sort : (string) array_key_first( $options );
	}

	/**
	 * Resolve a requested sort for this viewer: aliases mapped, anything not offered becomes the default.
	 *
	 * @param string $sort      Requested sort, any vocabulary.
	 * @param int    $viewer_id Viewing user (0 = logged out).
	 * @return string A sort_options() key.
	 */
	public function normalize_sort( string $sort, int $viewer_id ): string {
		$sort = self::SORT_ALIASES[ $sort ] ?? $sort;
		return isset( $this->sort_options( $viewer_id )[ $sort ] ) ? $sort : $this->default_sort( $viewer_id );
	}

	/**
	 * Which filter-bar controls the directory shows this viewer.
	 *
	 * @param int $viewer_id Viewing user (0 = logged out).
	 * @return array{search:bool, type:bool, online:bool, relation:bool, sort:bool, view:bool}
	 */
	public function controls( int $viewer_id ): array {
		$defaults = array(
			'search'   => true,
			'type'     => true,
			'online'   => true,
			'relation' => true,
			'sort'     => true,
			'view'     => true,
		);

		/**
		 * Filter which member directory controls render.
		 *
		 * Set a key to false to hide that control. Online only and the relation tabs
		 * stay hidden where they cannot work (presence hidden, logged out).
		 *
		 * @param array<string,bool> $controls  search, type, online, relation, sort, view.
		 * @param int                $viewer_id Viewing user (0 = logged out).
		 */
		$controls = array_merge( $defaults, array_map( 'boolval', (array) apply_filters( 'buddynext_member_directory_controls', $defaults, $viewer_id ) ) );

		$controls['online']   = $controls['online'] && PresenceService::visible_to_viewer( $viewer_id );
		$controls['relation'] = $controls['relation'] && $viewer_id > 0;

		return array_intersect_key( $controls, $defaults );
	}

	/**
	 * SQL for the recently-active sort key: last seen, 0 for never seen.
	 *
	 * A member who hides their status sorts as never seen for anyone but staff,
	 * or the order would give away what their online dot hides.
	 *
	 * @param string $user_col   Column holding the member ID.
	 * @param string $active_col Column holding bn_presence.last_active.
	 * @param int    $viewer_id  Viewing user.
	 * @return string
	 */
	private function activity_sort_sql( string $user_col, string $active_col, int $viewer_id ): string {
		$key = "COALESCE({$active_col}, 0)";
		if ( '' === PresenceService::hidden_sql( $user_col, $viewer_id ) ) {
			return $key;
		}
		return "IF( {$user_col} IN ( " . PresenceService::hidden_subquery() . " ), 0, {$key} )";
	}

	/**
	 * The member to pin first for a search typed as an exact handle, or 0.
	 *
	 * Only a member already in the filtered match set qualifies, so the pin changes
	 * order and never who is shown: blocked or suspended members stay out.
	 *
	 * @param string $search    Search text.
	 * @param int[]  $match_ids Members the search matched.
	 * @return int
	 */
	private function pinned_handle_id( string $search, array $match_ids ): int {
		$handle_id = buddynext_service( 'search' )->handle_user_id( $search );
		return $handle_id > 0 && in_array( $handle_id, array_map( 'intval', $match_ids ), true ) ? $handle_id : 0;
	}

	/**
	 * Turn a directory request into the query the server-rendered page runs.
	 *
	 * One place for it, because two callers need the same answer: the directory
	 * template, to render the page, and PageRouter, which must know BEFORE any
	 * output whether /members/page/N/ is past the end (a real 404, as core does
	 * for /blog/page/999/). Two copies of this parsing would drift, and the
	 * router would then 404 a page the template could render, or the reverse.
	 *
	 * @param int                  $viewer_id Viewing user (0 = logged out).
	 * @param array<string, mixed> $request   Raw query args ($_GET): s, sort (legacy: orderby), relation, online, type.
	 * @param int                  $page      1-based page number.
	 * @return array{page:int, per_page:int, search:string, sort:string, relation:string, online_only:bool, member_type:string, filters_active:bool, query_args:array<string,mixed>, filters:array<string,mixed>}
	 */
	public function ssr_request( int $viewer_id, array $request, int $page ): array {
		$page   = max( 1, $page );
		$search = sanitize_text_field( wp_unslash( (string) ( $request['s'] ?? '' ) ) );
		// ?sort= is the REST vocabulary the store writes; ?orderby= is read for old links.
		$sort        = $this->normalize_sort( sanitize_key( (string) ( $request['sort'] ?? $request['orderby'] ?? '' ) ), $viewer_id );
		$relation    = sanitize_key( (string) ( $request['relation'] ?? 'all' ) );
		$online_only = '1' === sanitize_key( wp_unslash( (string) ( $request['online'] ?? '' ) ) )
			// A viewer who cannot see presence gets no Online only filter (the bar
			// hides it), so a shared ?online=1 link shows them no filters-active state.
			&& PresenceService::visible_to_viewer( $viewer_id );
		// Member type comes from ?type=, the one filter contract on this screen.
		$member_type = sanitize_key( wp_unslash( (string) ( $request['type'] ?? '' ) ) );

		$relation = in_array( $relation, array( 'all', 'following', 'connections' ), true ) ? $relation : 'all';

		$query_args = array(
			'number'      => self::page_size(),
			'paged'       => $page,
			'orderby'     => 'ID',
			'order'       => 'DESC',
			// Read by ssr_page_user_ids(), which orders the page exactly as list_members() does.
			'bn_sort'     => $sort,
			'fields'      => 'all',
			// No SQL_CALC_FOUND_ROWS: directory_total() sizes the pager, cached.
			'count_total' => false,
		);

		// Search resolves to user IDs so the server render matches REST exactly
		// (name/login/email + searchable field mirrors). A term that matches
		// nobody forces zero results.
		$search_ids = null;
		if ( '' !== $search ) {
			$search_ids = $this->matching_user_ids( $search );
			if ( empty( $search_ids ) ) {
				$search_ids = array( 0 );
			}
			// Read by ssr_page_user_ids(); it orders the page and is not a WP_User_Query arg.
			$query_args['bn_pin_id'] = $this->pinned_handle_id( $search, $search_ids );
		}

		// Following / Connections only mean something when logged in. Approved
		// follows only, matching list_members()'s following JOIN.
		if ( $viewer_id > 0 && 'all' !== $relation ) {
			$relation_ids = 'following' === $relation
				? buddynext_service( 'follows' )->following( $viewer_id )
				: buddynext_service( 'connections' )->connections( $viewer_id, 500, 0 );
			$relation_ids = array_map( 'intval', (array) $relation_ids );

			$query_args['include'] = empty( $relation_ids ) ? array( 0 ) : $relation_ids;
		}

		// Search intersects any relation constraint (most restrictive wins).
		if ( null !== $search_ids ) {
			if ( isset( $query_args['include'] ) ) {
				$both                  = array_values( array_intersect( $query_args['include'], $search_ids ) );
				$query_args['include'] = empty( $both ) ? array( 0 ) : $both;
			} else {
				$query_args['include'] = $search_ids;
			}
		}

		$filters = array(
			'member_type' => $member_type,
			'online_only' => $online_only,
		);
		// The total counts the same population the grid renders, or the header
		// says "227 members" over 7 Following cards.
		if ( isset( $query_args['include'] ) ) {
			$filters['include'] = $query_args['include'];
		}

		return array(
			'page'           => $page,
			'per_page'       => self::page_size(),
			'search'         => $search,
			'sort'           => $sort,
			'relation'       => $relation,
			'online_only'    => $online_only,
			'member_type'    => $member_type,
			'filters_active' => '' !== $search || 'all' !== $relation || $online_only || '' !== $member_type,
			'query_args'     => $query_args,
			'filters'        => $filters,
		);
	}

	/**
	 * Ordered member IDs for the server-rendered directory landing page, cached
	 * under the SAME versioned `bn_dir_` salt as the REST list_members().
	 *
	 * The landing's first paint ran an uncached WP_User_Query on every load while
	 * only the REST re-fetches were cached. This runs that query (with the same
	 * pre_user_query filter injection) once behind the per-viewer last-changed
	 * salt, so a block / membership / directory-opt-out change busts BOTH surfaces
	 * together. Returns IDs only (count_total off — the total comes from the
	 * already-cached directory_total()); the caller hydrates WP_User objects from
	 * the primed user cache.
	 *
	 * @param int                 $viewer_id  Viewing user.
	 * @param array<string,mixed> $query_args The WP_User_Query args (orderby, paged, number, include, …).
	 * @param array<string,mixed> $filter_args { member_type?: string, online_only?: bool } for the WHERE injection.
	 * @return int[] Ordered member IDs for the page.
	 */
	public function ssr_page_user_ids( int $viewer_id, array $query_args, array $filter_args ): array {
		$cache_ver = CacheService::last_changed( self::CACHE_GROUP, 'dir:' . $viewer_id );
		$cache_key = 'bn_dir_ssr_' . md5( (string) wp_json_encode( array( $viewer_id, $query_args, $filter_args, $cache_ver ) ) );

		$cached = wp_cache_get( $cache_key, self::CACHE_GROUP );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		global $wpdb;

		$pin_id = (int) ( $query_args['bn_pin_id'] ?? 0 );
		$sort   = $this->normalize_sort( (string) ( $query_args['bn_sort'] ?? '' ), $viewer_id );
		unset( $query_args['bn_pin_id'], $query_args['bn_sort'] );

		$callback = $this->pre_user_query_callback( $viewer_id, $filter_args );
		// The same ORDER BY as list_members(), so the painted page and the REST pages agree.
		$users      = $wpdb->users;
		$sort_from  = '';
		$sort_order = "ORDER BY {$users}.ID DESC";
		if ( 'alphabetical' === $sort ) {
			$sort_order = "ORDER BY {$users}.display_name ASC, {$users}.ID ASC";
		} elseif ( 'online' === $sort ) {
			$sort_from  = " LEFT JOIN {$wpdb->prefix}bn_presence bn_pres ON bn_pres.user_id = {$users}.ID";
			$sort_order = 'ORDER BY ' . $this->activity_sort_sql( "{$users}.ID", 'bn_pres.last_active', $viewer_id ) . " DESC, {$users}.ID DESC";
		}
		$sort_callback = static function ( $query ) use ( $sort_from, $sort_order ): void {
			$query->query_from   .= $sort_from;
			$query->query_orderby = $sort_order;
		};
		// Exact-handle member first, then the chosen sort (offset paging keeps pages consistent).
		$pin_callback = static function ( $query ) use ( $pin_id ): void {
			global $wpdb;
			$query->query_orderby = 'ORDER BY ' . $wpdb->users . '.ID = ' . $pin_id . ' DESC, ' . (string) preg_replace( '/^\s*ORDER BY /', '', (string) $query->query_orderby );
		};
		add_action( 'pre_user_query', $callback );
		// Before the pin, which prefixes whatever ORDER BY it finds.
		add_action( 'pre_user_query', $sort_callback );
		if ( $pin_id > 0 ) {
			add_action( 'pre_user_query', $pin_callback );
		}
		$query = new \WP_User_Query(
			array_merge(
				$query_args,
				array(
					'fields'      => 'ID',
					'count_total' => false,
				)
			)
		);
		remove_action( 'pre_user_query', $callback );
		remove_action( 'pre_user_query', $sort_callback );
		remove_action( 'pre_user_query', $pin_callback );

		$ids = array_map( 'intval', (array) $query->get_results() );
		wp_cache_set( $cache_key, $ids, self::CACHE_GROUP, self::CACHE_TTL );

		return $ids;
	}

	/**
	 * User IDs active within the online window (PresenceService::online_window()).
	 *
	 * Used to apply the "Online only" filter to the server-rendered first page's
	 * WP_User_Query (include set) so the rendered members AND the pager total
	 * reflect it, matching the REST online_only filter exactly.
	 *
	 * @return int[] Online user IDs.
	 */
	public function online_user_ids(): array {
		// Indexed range scan over bn_presence (was a non-sargable CAST(meta_value)
		// scan over wp_usermeta).
		return PresenceService::online_ids();
	}

	/**
	 * Of a page of member IDs, which are active within the online window (PresenceService::online_window()).
	 *
	 * One bounded `IN` query over the indexed bn_presence table, replacing the
	 * per-card `PresenceService::last_active_at()` lookup (uncached, one query each)
	 * the server-rendered grid issued per member — the cold-cache online-dot N+1.
	 *
	 * @param int[] $user_ids Page member IDs.
	 * @return array<int,true> Online subset as a user_id => true lookup map.
	 */
	public function online_among( array $user_ids ): array {
		global $wpdb;

		// Presence is hidden from logged-out visitors (owner decision). The SSR
		// member cards and the REST list read their online dot from here, so gate
		// this batch producer the same as the per-row is_user_online_at() seam.
		if ( ! PresenceService::visible_to_viewer( get_current_user_id() ) ) {
			return array();
		}

		$ids = array_values( array_unique( array_filter( array_map( 'intval', $user_ids ) ) ) );
		if ( empty( $ids ) ) {
			return array();
		}

		$in = implode( ',', $ids );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT user_id FROM {$wpdb->prefix}bn_presence WHERE user_id IN ({$in}) AND last_active >= %d",
				time() - PresenceService::online_window()
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		// Members who hide their status show no dot (staff still see it).
		$map = array();
		foreach ( PresenceService::without_hidden( array_map( 'intval', (array) $rows ), get_current_user_id() ) as $uid ) {
			$map[ (int) $uid ] = true;
		}
		return $map;
	}

	/**
	 * For a page of member IDs, return each member's mutual connections with the
	 * viewer (connection peers shared by BOTH the viewer and that member).
	 *
	 * Two batched queries (the viewer's accepted peers, then the shared-peer join)
	 * for the whole page, replacing the per-card `mutual_connections()` self-join
	 * the grid issued per member — the cold-cache mutual N+1. Mirrors the set-based
	 * mutual logic list_members() uses, but returns the peer IDs (the grid derives
	 * both the count and the first-N avatar pile from them).
	 *
	 * @param int   $viewer_id  Viewing user.
	 * @param int[] $member_ids Page member IDs.
	 * @return array<int,int[]> member_id => mutual peer user IDs.
	 */
	public function mutual_peers_for_page( int $viewer_id, array $member_ids ): array {
		global $wpdb;

		$member_ids = array_values( array_unique( array_filter( array_map( 'intval', $member_ids ) ) ) );
		if ( $viewer_id <= 0 || empty( $member_ids ) ) {
			return array();
		}

		$uid_in = implode( ',', $member_ids );

		// The viewer's peer set stays in SQL as a derived table, rather than being SELECTed
		// into PHP and interpolated back as an IN(...) list. Same reason as list_members():
		// a 10k-connection member produced a ~80KB SQL string, rebuilt on every page view.
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT t.target_id, t.peer_id
				   FROM (
				       SELECT CASE WHEN c.requester_id IN ({$uid_in}) THEN c.requester_id ELSE c.recipient_id END AS target_id,
				              CASE WHEN c.requester_id IN ({$uid_in}) THEN c.recipient_id ELSE c.requester_id END AS peer_id
				         FROM {$wpdb->prefix}bn_connections c
				        WHERE c.status = 'accepted'
				          AND ( c.requester_id IN ({$uid_in}) OR c.recipient_id IN ({$uid_in}) )
				   ) t
				   INNER JOIN (
				       SELECT CASE WHEN v.requester_id = %d THEN v.recipient_id ELSE v.requester_id END AS uid
				         FROM {$wpdb->prefix}bn_connections v
				        WHERE v.status = 'accepted'
				          AND ( v.requester_id = %d OR v.recipient_id = %d )
				   ) vp ON vp.uid = t.peer_id",
				$viewer_id,
				$viewer_id,
				$viewer_id
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		// A mutual the viewer cannot see is not shown as one (one batch for the page).
		$hidden = array_flip( buddynext_service( 'privacy' )->hidden_member_ids( $viewer_id, array_column( (array) $rows, 'peer_id' ) ) );

		$map = array();
		foreach ( (array) $rows as $r ) {
			if ( ! isset( $hidden[ (int) $r['peer_id'] ] ) ) {
				$map[ (int) $r['target_id'] ][] = (int) $r['peer_id'];
			}
		}
		return $map;
	}

	/**
	 * The directory header's count line, worded for what the list is showing.
	 *
	 * Unfiltered it states the community size ("1,225 members in the community").
	 * With a filter on, that wording claimed the filtered number was the whole
	 * community, and with Online only it did not say the people were online at
	 * all. The members store words the same line for a live filter change from the
	 * matching i18n keys (AssetService, buddynext/members: subtitle*).
	 *
	 * @param int  $total       The count the header states.
	 * @param bool $online_only Online only is on.
	 * @param bool $filtered    Any filter is on (search, relation, member type, online).
	 * @return string
	 */
	public static function directory_subtitle( int $total, bool $online_only, bool $filtered ): string {
		$count = number_format_i18n( $total );
		if ( $online_only ) {
			/* translators: %s: formatted number of members online. */
			return sprintf( _n( '%s member online', '%s members online', $total, 'buddynext' ), $count );
		}
		if ( $filtered ) {
			/* translators: %s: formatted number of members matching the filters. */
			return sprintf( _n( '%s member found', '%s members found', $total, 'buddynext' ), $count );
		}
		/* translators: %s: formatted member count. */
		return sprintf( _n( '%s member in the community', '%s members in the community', $total, 'buddynext' ), $count );
	}

	/**
	 * Most-recently-active members for the "Online now" sidebar widget.
	 *
	 * Returns lightweight rows (ID, display_name, handle) for users active
	 * within the online window, newest-active first, capped at $limit. The block
	 * restrict gate is applied so the viewer never sees a member who blocked
	 * them. Replaces the raw widget query the directory template carried inline.
	 *
	 * The handle is the member's PUBLIC slug — bn_profile_slug ?: user_nicename —
	 * never user_login. user_login is a credential; publishing it on this public
	 * sidebar aids username enumeration (WP accepts login by username), and WP core
	 * itself never exposes it. This matches MemberDirectoryController::shape_item()
	 * and PageRouter::resolve_user(), so the SSR sidebar and the REST payload
	 * resolve the same handle for a member.
	 *
	 * @param int $viewer_id Viewing user (block restrict applied for them).
	 * @param int $limit     Max rows to return.
	 * @return array<int,array{ID:int,display_name:string,handle:string}>
	 */
	public function online_now( int $viewer_id = 0, int $limit = 6 ): array {
		global $wpdb;

		// Presence is hidden from logged-out visitors (owner decision). The sidebar
		// passes viewer 0 for an anonymous request; return nothing so the provider
		// drops the "Online now" card entirely rather than exposing who is online.
		if ( ! PresenceService::visible_to_viewer( $viewer_id ) ) {
			return array();
		}

		$limit = max( 1, min( 50, $limit ) );

		// Over-fetch so block-restricted rows can be dropped while still
		// returning up to $limit visible members.
		$fetch = $limit * 3;

		// Same discovery gate the directory queries use (the read rule for this
		// viewer, opt-out, held), in SQL so hidden rows are gone before the LIMIT and
		// the over-fetch still returns up to $limit visible members.
		$exclusions = implode( ' AND ', self::exclusion_clauses( 'u.ID', $viewer_id ) );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		// The viewer is not a discovery result. "Online Now" answers "who else is
		// around", and a member already knows they are here - listing themselves
		// is noise, and on a quiet community it was the ENTIRE widget: one row,
		// the person reading it, under the heading "Online Now (1)".
		//
		// Excluded in SQL rather than after the fetch, for the same reason the
		// block exclusion is: the over-fetch trims to $limit further down, so a
		// row dropped afterwards would silently cost the widget a real member.
		$self_where = $viewer_id > 0
			? $wpdb->prepare( ' AND u.ID <> %d', $viewer_id )
			: '';
		// Members who hide their status are not listed as online (staff still see them).
		$hidden_where = PresenceService::hidden_sql( 'u.ID', (int) $viewer_id );

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT u.ID, u.display_name, u.user_nicename
				   FROM {$wpdb->users} u
				   JOIN {$wpdb->prefix}bn_presence pres ON pres.user_id = u.ID
				  WHERE pres.last_active >= %d
				    AND {$exclusions}
				    {$self_where}
				    {$hidden_where}
				  ORDER BY pres.last_active DESC
				  LIMIT %d",
				time() - PresenceService::online_window(),
				$fetch
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		// Prime the usermeta cache for the whole fetched set so the per-row
		// bn_profile_slug lookup below is a cache hit, not a query each (no N+1).
		$fetched_ids = array_map( static fn ( $r ) => (int) $r->ID, (array) $rows );
		if ( array() !== $fetched_ids ) {
			update_meta_cache( 'user', $fetched_ids );
		}

		$blocks = buddynext_service( 'blocks' );
		$out    = array();

		foreach ( (array) $rows as $row ) {
			$uid = (int) $row->ID;
			if ( $viewer_id > 0 && method_exists( $blocks, 'is_restricted' ) && $blocks->is_restricted( $viewer_id, $uid ) ) {
				continue;
			}

			// Public handle: the member's custom slug if set, else user_nicename
			// (WP's public author slug). NEVER user_login — see the method docblock.
			$handle = \BuddyNext\Core\PageRouter::member_handle( $uid );

			$out[] = array(
				'ID'           => $uid,
				'display_name' => (string) $row->display_name,
				'handle'       => $handle,
			);
			if ( count( $out ) >= $limit ) {
				break;
			}
		}

		return $out;
	}

	/**
	 * Return the member IDs matching a free-text directory-search term.
	 *
	 * Routes through the shared `SearchService::match_member_ids()` — the same
	 * FULLTEXT `bn_search_index` primitive the unified search + Explore + the
	 * `/search/members` endpoint use — so the directory search box and the unified
	 * search return the SAME members for a query (consistency), matched on indexed
	 * content (display name + bio + headline + public searchable fields, written by
	 * ProfileService::index_user) instead of a per-mirror leading-wildcard usermeta
	 * scan. The directory's own query applies the suspended / shadow-banned / blocked /
	 * directory-opt-out gate on top of these ids (directory_filter_sql for the SSR
	 * page; list_members() for REST), so this stays a pure, reusable term-match.
	 *
	 * @param string   $term      Search term.
	 * @param int|null $viewer_id Viewer, or null to use the current user. A non-zero
	 *                            viewer also matches members-visibility profile
	 *                            values, matching Explore.
	 * @return int[] Matching member user IDs (empty when the term is blank or matches nothing).
	 */
	public function matching_user_ids( string $term, ?int $viewer_id = null ): array {
		$term = trim( $term );
		if ( '' === $term ) {
			return array();
		}

		$viewer_id = null === $viewer_id ? get_current_user_id() : $viewer_id;

		return buddynext_service( 'search' )->match_member_ids( $term, 500, $viewer_id );
	}

	/**
	 * Per-request memo of the searchable mirror keys.
	 *
	 * Was a `static $keys` INSIDE the method, which nothing could reach — so the wp_cache key was
	 * invalidated when a field changed and this memo was not. Anything that had already asked in
	 * the same request went on indexing with the pre-edit key list, and a newly-searchable field
	 * silently missed the index. A cache you cannot invalidate is not a cache, it is a bug with a
	 * speed benefit.
	 *
	 * @var array<int,string>|null
	 */
	private static ?array $mirror_keys_memo = null;

	/**
	 * Drop the per-request memo. Call wherever the mirror-key cache is invalidated.
	 *
	 * @return void
	 */
	/**
	 * Drop the members-per-type counts. Called by whoever changes a member's type.
	 *
	 * MemberTypeService used to do `$this->cache->delete( MemberDirectoryService::TYPE_COUNTS_CACHE_KEY )`
	 * from five separate call-sites — one class reaching for another class's key name AND its
	 * cache group. The key is a public const, so it was a declared contract rather than a
	 * private poke, but it still meant this class could not change how it caches its own
	 * counts without breaking a class that does not own them.
	 *
	 * The owner exposes the flush; the caller asks for it. Five call-sites now depend on a
	 * method name instead of a storage detail.
	 *
	 * @return void
	 */
	public static function flush_type_counts(): void {
		wp_cache_delete( self::TYPE_COUNTS_CACHE_KEY, self::CACHE_GROUP );
	}

	/**
	 * Drop the per-request mirror-key memo. Call wherever a field definition changes.
	 *
	 * @return void
	 */
	public static function flush_mirror_keys_memo(): void {
		self::$mirror_keys_memo = null;
	}

	/**
	 * Build the list of `bn_field_{key}` usermeta keys whose mirrors are
	 * eligible for free-text directory search.
	 *
	 * A field qualifies only when it is flagged searchable by the admin AND its
	 * type is free-text searchable per FieldType::is_text_searchable(). The
	 * resulting mirror rows are written by ProfileService exclusively for values
	 * whose effective visibility resolves to public (searchable_mirror contract),
	 * so matching them carries no privacy risk and needs no per-row checks.
	 *
	 * Memoised per request. The 5-minute wp_cache layer that used to sit under this memo is
	 * GONE: it wrapped get_fields(), which is ALREADY object-cached for 600 seconds, so it
	 * saved no query at all. It filtered an already-cached array in PHP and charged a whole
	 * staleness class for it.
	 *
	 * The per-request memo STAYS, and deliberately. It is not the over-engineering — it is a
	 * FIX. See $mirror_keys_memo: the original memo was a `static $keys` inside the method
	 * that nothing could reach, so when a field changed, the wp_cache key was invalidated and
	 * the memo was not, and anything that had already asked in the same request went on
	 * indexing with the pre-edit key list. A newly-searchable field silently missed the index.
	 * Deleting this memo would reintroduce that bug.
	 *
	 * @return string[] Usermeta keys, e.g. array( 'bn_field_skills', 'bn_field_role' ).
	 */
	public function searchable_mirror_keys(): array {
		if ( null !== self::$mirror_keys_memo ) {
			return self::$mirror_keys_memo;
		}

		$keys     = array();
		$profiles = buddynext_service( 'profiles' );

		if ( is_object( $profiles ) && method_exists( $profiles, 'get_fields' ) ) {
			// get_fields() returns GROUPS, each with a nested 'fields' array —
			// flatten to the field rows (which carry field_key + is_searchable).
			$fields = array();
			foreach ( (array) $profiles->get_fields() as $grp ) {
				if ( is_array( $grp ) && isset( $grp['fields'] ) && is_array( $grp['fields'] ) ) {
					foreach ( $grp['fields'] as $gf ) {
						$fields[] = $gf;
					}
				} elseif ( is_array( $grp ) && isset( $grp['field_key'] ) ) {
					$fields[] = $grp; // Defensive: already a flat field row.
				}
			}

			foreach ( $fields as $field ) {
				if ( ! is_array( $field ) ) {
					continue;
				}

				if ( empty( $field['is_searchable'] ) ) {
					continue;
				}

				$type = isset( $field['type'] ) ? (string) $field['type'] : 'text';
				if ( ! FieldType::is_text_searchable( $type ) ) {
					continue;
				}

				$field_key = isset( $field['field_key'] ) ? sanitize_key( (string) $field['field_key'] ) : '';
				if ( '' === $field_key ) {
					continue;
				}

				$keys[] = 'bn_field_' . $field_key;
			}

			$keys = array_values( array_unique( $keys ) );
		}

		self::$mirror_keys_memo = $keys;

		return $keys;
	}

	/**
	 * Encode a cursor from the last row in a page.
	 *
	 * The cursor format depends on sort mode so that keyset pagination is stable
	 * across all sort orders. All cursors are base64-encoded JSON objects.
	 *
	 * Formats:
	 *   newest:       { "registered": "2024-01-15 10:00:00", "id": 42 }
	 *   alphabetical: { "name": "John Smith",                "id": 42 }
	 *   most_active:  { "last_active": "1705312800",         "id": 42 }
	 *   online:       { "last_active": "1705312800",         "id": 42 }
	 *
	 * @param array  $row  Row returned from the SELECT query.
	 * @param string $sort Active sort mode.
	 * @return string Opaque base64-encoded JSON cursor.
	 */
	private function encode_cursor( array $row, string $sort ): string {
		switch ( $sort ) {
			case 'alphabetical':
				$data = array(
					'name' => $row['display_name'],
					'id'   => (int) $row['ID'],
				);
				break;

			case 'most_active':
			case 'online':
				// Only the pivot member's id — NOT their last_active. A cursor is
				// handed to the client, and the raw presence timestamp is more than a
				// card reveals (it shows a privacy-aware online dot, not a time), so it
				// must not travel in the cursor. list_members() resolves the boundary
				// value from this id by a PRIMARY-KEY lookup on bn_presence.
				$data = array(
					'id' => (int) $row['ID'],
				);
				break;

			case 'newest':
			default:
				// ID-only keyset (see the newest WHERE/ORDER BY — ID is registration
				// order on wp_users and the PRIMARY KEY, so no filesort).
				$data = array(
					'id' => (int) $row['ID'],
				);
				break;
		}

		return base64_encode( wp_json_encode( $data ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	}

	/**
	 * Decode a cursor string into its component parts.
	 *
	 * Accepts both the new base64-JSON format and (for backwards compatibility)
	 * the legacy pipe-delimited format used before GAP-9 was fixed.
	 *
	 * @param string|null $cursor Opaque cursor or null.
	 * @return array<string, mixed>|null Null when the cursor is missing or invalid.
	 */
	private function decode_cursor( ?string $cursor ): ?array {
		if ( null === $cursor || '' === $cursor ) {
			return null;
		}

		$raw = base64_decode( $cursor, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode

		if ( false === $raw ) {
			return null;
		}

		// Try JSON first (new format).
		$data = json_decode( $raw, true );

		if ( is_array( $data ) ) {
			return $data;
		}

		// Legacy pipe-delimited fallback: "2024-01-15 10:00:00|42".
		$parts = explode( '|', $raw, 2 );

		if ( 2 !== count( $parts ) ) {
			return null;
		}

		return array(
			'registered' => $parts[0],
			'id'         => (int) $parts[1],
		);
	}

	/**
	 * Invalidate a viewer's cached directory pages by bumping their version salt.
	 *
	 * Block/unblock changes viewer-aware exclusion, so a blocker's (and the
	 * blocked user's) cached pages must reflect it immediately rather than after
	 * the 60s TTL. Bumping the salt makes every existing key for that viewer
	 * unreachable without enumerating cursor/filter permutations.
	 *
	 * @param int $viewer_id Viewer whose directory cache to invalidate.
	 * @return void
	 */
	public static function bust_viewer( int $viewer_id ): void {
		if ( $viewer_id <= 0 ) {
			return;
		}
		CacheService::set_last_changed( self::CACHE_GROUP, 'dir:' . $viewer_id );
	}

	/**
	 * Bust both participants' directory caches on a block/unblock.
	 *
	 * @param int $blocker_id User performing the (un)block.
	 * @param int $blocked_id User being (un)blocked.
	 * @return void
	 */
	public static function on_block_change( int $blocker_id, int $blocked_id ): void {
		self::bust_viewer( $blocker_id );
		self::bust_viewer( $blocked_id );
	}

	/**
	 * Register directory-cache invalidation on relationship changes.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'buddynext_block', array( __CLASS__, 'on_block_change' ), 10, 2 );
		add_action( 'buddynext_unblock', array( __CLASS__, 'on_block_change' ), 10, 2 );
	}
}
