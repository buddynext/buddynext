<?php // phpcs:disable WordPress.Files.FileName.NotHyphenatedLowercase,WordPress.Files.FileName.InvalidClassFileName,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- PSR-4 naming; all queries use custom bn_* tables.
/**
 * Hashtag service.
 *
 * Extracts hashtags from content, keeps the bn_hashtags registry up to date,
 * and maintains the bn_post_hashtags link table. Re-syncing a post replaces
 * the old tag set with the new one (old links deleted, new ones inserted).
 *
 * @package BuddyNext\Hashtags
 */

declare( strict_types=1 );

namespace BuddyNext\Hashtags;

use BuddyNext\Core\CursorCodec;

/**
 * Handles hashtag extraction, sync, and lookup.
 */
class HashtagService {

	/**
	 * Cache group.
	 */
	private const CACHE_GROUP = 'buddynext_hashtags';

	/**
	 * Object-cache TTL in seconds (within-request + persistent object cache).
	 */
	private const CACHE_TTL = 300;

	/**
	 * Transient TTL for trending data.
	 *
	 * On sites without a persistent object cache (Memcached / Redis), the
	 * in-memory wp_cache hits only last for the duration of one PHP request.
	 * A transient ensures the expensive trending JOIN is skipped for ~30 min
	 * across requests on any installation, replacing the old 30-min cron.
	 */
	private const TRENDING_TRANSIENT_TTL = 30 * MINUTE_IN_SECONDS;

	/**
	 * Option holding the trending-cache version. Bumped to invalidate every
	 * trending entry at once — see bust_trending_cache().
	 *
	 * @var string
	 */
	private const TRENDING_VERSION_OPTION = 'buddynext_trending_cache_version';

	/**
	 * How far back related() looks for co-occurring tags.
	 *
	 * "Related" means "tags that recently appeared alongside this one", not "ever". A
	 * window keeps the signal current AND bounds the self-join: without it, an old tag
	 * scans every post it has ever appeared on. 90 days is wide enough to stay meaningful
	 * for a quiet tag and narrow enough to cap the scan on a busy one; the
	 * hashtag_feed (hashtag_id, created_at) key makes it a range scan either way.
	 */
	private const RELATED_WINDOW_DAYS = 90;

	/**
	 * The single hashtag detection pattern, shared by extraction, the banned-tag
	 * scan, and the content linkifier (buddynext_format_content) so all three
	 * agree on what a tag is: a letter-first slug of up to 50 letters/numbers/
	 * underscores drawn from ANY script (the /u flag makes \p{L}\p{N} match
	 * Unicode). Filterable via buddynext_hashtag_pattern; a replacement MUST keep
	 * a single capture group (group 1) carrying the tag body without the '#'.
	 *
	 * @return string PCRE pattern (u-flagged); capture group 1 = tag body.
	 */
	public static function pattern(): string {
		return (string) apply_filters( 'buddynext_hashtag_pattern', '/#([\p{L}][\p{L}\p{N}_]{0,49})/u' );
	}

	/**
	 * Canonical hashtag slug normalizer — the ONE rule every hashtag surface
	 * (extraction, registry upsert, sync, lookup, autocomplete, follow map, and
	 * the content linkifier) routes through, so a tag composed as text, stored in
	 * the registry, rendered as a link, and looked up from a URL all resolve to
	 * the exact same slug.
	 *
	 * Previously each surface normalized differently: extract() kept Unicode via a
	 * \p{L} regex while sync()/register()/get_by_slug()/autocomplete() ran
	 * sanitize_key(), which strips every non-[a-z0-9_] byte — so "#café" was
	 * stored as "caf" and "#日本語" was dropped entirely. This folds case
	 * Unicode-aware (mb_strtolower) and keeps letters/numbers/underscore from any
	 * script, mirroring the [\p{L}\p{N}_] class of pattern() exactly.
	 *
	 * @param string $tag Raw tag text, with or without a leading '#'.
	 * @return string Normalized slug (lowercased; Unicode letters/numbers/
	 *                underscore only; max 50 chars), or '' when nothing survives.
	 */
	public static function normalize_slug( string $tag ): string {
		$tag = ltrim( trim( $tag ), '#' );
		if ( '' === $tag ) {
			return '';
		}

		$tag = function_exists( 'mb_strtolower' ) ? mb_strtolower( $tag, 'UTF-8' ) : strtolower( $tag );

		// Keep letters, numbers, and underscore from every script; drop the rest.
		$stripped = preg_replace( '/[^\p{L}\p{N}_]+/u', '', $tag );
		if ( ! is_string( $stripped ) || '' === $stripped ) {
			return '';
		}

		// Bound to the same 50-char limit the extraction regex enforces.
		return function_exists( 'mb_substr' ) ? mb_substr( $stripped, 0, 50, 'UTF-8' ) : substr( $stripped, 0, 50 );
	}

	/**
	 * The hashtag slug the current /activity/hashtag/{slug}/ request names.
	 *
	 * The one reader of the bn_hashtag query var. It may arrive percent-encoded
	 * (a link written for a Korean or Japanese tag), so it is decoded once and then
	 * normalized exactly as the tag was when it was stored. sanitize_title() must
	 * never touch a hashtag slug: it percent-encodes Hangul and strips accents, so
	 * the result can never match the stored Unicode slug.
	 *
	 * @return string Normalized slug, or '' when the request names none.
	 */
	public static function slug_from_request(): string {
		return self::slug_from_param( get_query_var( 'bn_hashtag', '' ) );
	}

	/**
	 * Normalize a hashtag slug taken from a URL path segment.
	 *
	 * WordPress hands both the page query var and a REST path parameter over still
	 * percent-encoded, so a Korean tag arrives as %ED%95%9C... Decode once, then
	 * normalize. Also the sanitize_callback of every REST {slug} argument:
	 * sanitize_text_field() there stripped the %XX octets and left nothing to find.
	 *
	 * @param mixed $value Raw slug from the URL.
	 * @return string Normalized slug, or '' when nothing survives.
	 */
	public static function slug_from_param( $value ): string {
		return self::normalize_slug( rawurldecode( (string) $value ) );
	}

	/**
	 * Deprecated: extract unique hashtag slugs from a string.
	 *
	 * @deprecated 1.3.1 Use HashtagService::extract().
	 * @param string $text Raw text that may contain #tags.
	 * @return string[] Lowercased, deduplicated array of tag slugs (no leading #).
	 */
	public function extract_from_text( string $text ): array {
		_deprecated_function( __METHOD__, '1.3.1', 'HashtagService::extract()' );
		return $this->extract( $text );
	}

	/**
	 * Return the first banned hashtag present in a text, or '' when clean.
	 *
	 * Lets the pre-submit safeguard REJECT posts carrying a banned tag, as the
	 * admin hint promises - previously banned tags were only silently skipped
	 * at indexing time while the post itself published.
	 *
	 * @param string $text Raw post text.
	 * @return string Banned slug found, or '' when none.
	 */
	public function first_banned_in_text( string $text ): string {
		$banned = $this->banned_hashtag_slugs();
		if ( empty( $banned ) ) {
			return '';
		}
		// Raw pattern, NOT extract(): extract() strips banned slugs from its
		// result set, so it can never report one.
		preg_match_all( self::pattern(), $text, $matches );
		foreach ( (array) ( $matches[1] ?? array() ) as $raw ) {
			$slug = self::normalize_slug( $raw );
			if ( '' !== $slug && in_array( $slug, $banned, true ) ) {
				return $slug;
			}
		}
		return '';
	}

	/**
	 * Parse the buddynext_banned_hashtags option into a list of normalized slugs.
	 *
	 * The option is a newline-separated textarea string, so the previous
	 * `(array) get_option(...)` cast produced a single-element array containing
	 * the whole blob — meaning the ban check only ever matched when exactly one
	 * tag was configured. Split on newlines and normalize each entry through the
	 * canonical normalize_slug() so matching is case-insensitive, #-agnostic, and
	 * Unicode-safe (a banned "#café" now actually matches the stored "café").
	 *
	 * @return array<int,string> Normalized banned slugs.
	 */
	private function banned_hashtag_slugs(): array {
		$raw = (string) get_option( 'buddynext_banned_hashtags', '' );
		if ( '' === trim( $raw ) ) {
			return array();
		}

		$slugs = array();
		$lines = preg_split( '/[\r\n]+/', $raw );
		if ( false === $lines ) {
			$lines = array();
		}
		foreach ( $lines as $line ) {
			$slug = self::normalize_slug( (string) $line );
			if ( '' !== $slug ) {
				$slugs[] = $slug;
			}
		}

		return array_values( array_unique( $slugs ) );
	}

	/**
	 * Ensure a hashtag exists and return its ID (spec-named registration method).
	 *
	 * If the hashtag already exists the existing row ID is returned. If not, a
	 * new row is created. Returns 0 when the slug is empty or banned.
	 *
	 * @param string $tag Hashtag slug (with or without leading #).
	 * @return int Hashtag ID, or 0 on failure.
	 */
	public function register( string $tag ): int {
		$slug = self::normalize_slug( $tag );

		if ( '' === $slug ) {
			return 0;
		}

		$banned = $this->banned_hashtag_slugs();
		if ( in_array( $slug, $banned, true ) ) {
			return 0;
		}

		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query(
			$wpdb->prepare(
				"INSERT INTO {$wpdb->prefix}bn_hashtags (name, slug, created_at)
				 VALUES (%s, %s, %s)
				 ON DUPLICATE KEY UPDATE name = VALUES(name)",
				$slug,
				$slug,
				current_time( 'mysql', true )
			)
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		);

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$hashtag_id = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT id FROM {$wpdb->prefix}bn_hashtags WHERE slug = %s",
				$slug
			)
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		);

		if ( $hashtag_id > 0 ) {
			wp_cache_delete( "hashtag_{$slug}", self::CACHE_GROUP );
		}

		return $hashtag_id;
	}

	/**
	 * Return the top trending hashtags (spec-named alias for get_trending()).
	 *
	 * Trending data is computed lazily on the first read within each cache window
	 * (transient ~30 min) rather than by a recurring cron job. The computation
	 * uses a live JOIN on bn_post_hashtags with a rolling window, so the result
	 * reflects actual recent activity regardless of the post_count column.
	 *
	 * @param int $limit Maximum number to return (1–50). Default 10.
	 * @param int $hours Rolling window in hours (1–720). Default 24.
	 * @return array[]
	 */
	public function trending( int $limit = 10, int $hours = 24 ): array {
		return $this->get_trending( $limit, $hours );
	}

	/**
	 * Return paginated public posts associated with a hashtag.
	 *
	 * Only public, published BuddyNext feed posts are surfaced here — the spec
	 * states that followers-only/private posts must not appear in hashtag feeds.
	 *
	 * @param string $tag  Hashtag slug (without #).
	 * @param array  $args Optional args:
	 *                     per_page (int, max 50),
	 *                     cursor (string),
	 *                     sort ('latest' default | 'top' | 'following'),
	 *                     viewer_id (int) — required for the 'following' sort,
	 *                       which restricts results to posts whose author the
	 *                       viewer follows.
	 * @return array{items: array[], next_cursor: string|null, hashtag: array|null}
	 */
	public function get_feed( string $tag, array $args = array() ): array {
		$slug    = self::normalize_slug( $tag );
		$hashtag = $this->get_by_slug( $slug );

		if ( null === $hashtag ) {
			return array(
				'items'       => array(),
				'next_cursor' => null,
				'hashtag'     => null,
			);
		}

		$per_page  = min( (int) ( $args['per_page'] ?? 20 ), 50 );
		$cursor    = ( isset( $args['cursor'] ) && is_string( $args['cursor'] ) ) ? $args['cursor'] : null;
		$sort      = (string) ( $args['sort'] ?? 'latest' );
		$sort      = in_array( $sort, array( 'latest', 'top', 'following' ), true ) ? $sort : 'latest';
		$viewer_id = isset( $args['viewer_id'] ) ? (int) $args['viewer_id'] : 0;

		// SCALE-CONTRACT §2: keyset cursor, never OFFSET. Key on the pivot's
		// (hashtag_id, created_at) index so every page is O(per_page) regardless
		// of depth. has_more is derived from a per_page+1 fetch, so no COUNT(*)
		// runs on the read path (SCALE-CONTRACT §3). The cursor is always the
		// recency keyset; 'top' re-orders within that window rather than paging
		// on a score, keeping the keyset stable across sorts.
		$cursor_where  = '';
		$cursor_params = array();
		$decoded       = ( null !== $cursor ) ? $this->decode_feed_cursor( $cursor ) : null;
		if ( null !== $decoded ) {
			$cursor_where  = ' AND ( ph.created_at < %s OR ( ph.created_at = %s AND ph.post_id < %d ) )';
			$cursor_params = array( $decoded['created_at'], $decoded['created_at'], $decoded['id'] );
		}

		// ORDER BY: 'top' ranks by engagement first (still tie-broken on the
		// recency keyset so pagination is deterministic); 'latest'/'following'
		// page purely by recency.
		$order_sql = ( 'top' === $sort )
			? '( p.reaction_count + p.comment_count + p.share_count ) DESC, ph.created_at DESC, ph.post_id DESC'
			: 'ph.created_at DESC, ph.post_id DESC';

		global $wpdb;

		$posts_tbl = $wpdb->prefix . 'bn_posts';
		$pivot_tbl = $wpdb->prefix . 'bn_post_hashtags';

		// 'following' restricts to posts whose author the viewer follows; with no
		// viewer (guest) it degrades to the latest feed rather than an empty list.
		$follow_join  = '';
		$follow_param = array();
		if ( 'following' === $sort && $viewer_id > 0 ) {
			$follow_join  = " INNER JOIN {$wpdb->prefix}bn_follows f ON f.following_id = p.user_id AND f.follower_id = %d AND f.status = 'approved'";
			$follow_param = array( $viewer_id );
		}

		// Space-visibility guard: keep public posts that live in private/secret
		// spaces off the public tag page (visible only to space members).
		[ $listable_where, $space_params ] = $this->listable_where( 'p', $viewer_id );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results(
			$wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Placeholder count is dynamic: the optional follow JOIN's %d, the space-visibility fragment's optional %d, and the variable $cursor_params are spread via array_merge() and match at runtime; the sniff cannot resolve the conditional/array args statically.
				"SELECT p.*, ph.created_at AS bn_cursor_ts
				 FROM {$pivot_tbl} ph
				 INNER JOIN {$posts_tbl} p ON p.id = ph.post_id
				 {$follow_join}
				 WHERE ph.hashtag_id  = %d
				   AND ph.object_type = 'post'
				   {$listable_where}
				   {$cursor_where}
				 ORDER BY {$order_sql}
				 LIMIT %d",
				...array_merge( $follow_param, array( $hashtag['id'] ), $space_params, $cursor_params, array( $per_page + 1 ) )
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$rows        = (array) $rows;
		$next_cursor = null;
		if ( count( $rows ) > $per_page ) {
			$rows        = array_slice( $rows, 0, $per_page );
			$last        = $rows[ count( $rows ) - 1 ];
			$next_cursor = $this->encode_feed_cursor( (string) $last['bn_cursor_ts'], (int) $last['id'] );
		}

		// Strip the internal cursor column from the returned items.
		foreach ( $rows as &$bn_row ) {
			unset( $bn_row['bn_cursor_ts'] );
		}
		unset( $bn_row );

		return array(
			'items'       => $rows,
			'next_cursor' => $next_cursor,
			'hashtag'     => $hashtag,
		);
	}

	/**
	 * Encode a keyset cursor for the hashtag feed.
	 *
	 * @param string $created_at Pivot row timestamp of the last returned post.
	 * @param int    $post_id    Post ID of the last returned post.
	 * @return string Opaque base64 cursor.
	 */
	private function encode_feed_cursor( string $created_at, int $post_id ): string {
		return CursorCodec::encode( $created_at, $post_id );
	}

	/**
	 * Decode a hashtag-feed keyset cursor.
	 *
	 * @param string $cursor Opaque cursor produced by encode_feed_cursor().
	 * @return array{created_at: string, id: int}|null Null when malformed.
	 */
	private function decode_feed_cursor( string $cursor ): ?array {
		return CursorCodec::decode( $cursor );
	}

	/**
	 * Extract unique hashtag slugs from a string.
	 *
	 * @param string $content Raw content that may contain #tags.
	 * @return string[] Lowercased, deduplicated array of tag slugs (no leading #).
	 */
	public function extract( string $content ): array {
		preg_match_all( self::pattern(), $content, $matches );

		if ( empty( $matches[1] ) ) {
			return array();
		}

		// Route every raw match through the canonical normalizer so extraction
		// yields the exact slug the registry will store (Unicode-safe). Drop any
		// that normalize to '' and de-duplicate.
		$slugs = array_map( array( self::class, 'normalize_slug' ), $matches[1] );
		$slugs = array_values( array_unique( array_filter( $slugs, static fn( string $s ): bool => '' !== $s ) ) );

		$banned = $this->banned_hashtag_slugs();
		if ( ! empty( $banned ) ) {
			$slugs = array_values( array_diff( $slugs, $banned ) );
		}

		return $slugs;
	}

	/**
	 * Synchronise hashtags for a post/object.
	 *
	 * Upserts each tag into bn_hashtags, then replaces the bn_post_hashtags
	 * link set for this object so that stale tags are removed automatically.
	 * Recomputes post_count for all affected hashtag IDs and busts trending cache.
	 *
	 * @param string   $object_type Object type (e.g. 'post', 'comment').
	 * @param int      $object_id   Object ID.
	 * @param string[] $slugs       Tag slugs to set (empty array removes all tags).
	 * @param string   $created_at  Optional UTC date to stamp every link with (the back-fill
	 *                              passes the post's own date). Without it a tag the object
	 *                              already carried keeps its stamp and a new tag is stamped now.
	 */
	public function sync( string $object_type, int $object_id, array $slugs, string $created_at = '' ): void {
		global $wpdb;

		$object_type = sanitize_key( $object_type );

		// Capture old links (and when each tag first appeared on this object) before
		// deleting, so counts can be recomputed and a re-sync does not re-date tags
		// the object already carried: Trending and Latest read this stamp.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$old_stamps = wp_list_pluck(
			(array) $wpdb->get_results(
				$wpdb->prepare(
					"SELECT hashtag_id, created_at FROM {$wpdb->prefix}bn_post_hashtags WHERE post_id = %d AND object_type = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$object_id,
					$object_type
				),
				OBJECT_K
			),
			'created_at'
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$old_hashtag_ids = array_keys( $old_stamps );
		// The tags the object carried before this change, so a page that listed it for a tag it no
		// longer has (deleted, edited away) can be refreshed too.
		$old_slugs = $this->slugs_for_ids( $old_hashtag_ids );

		// Remove all existing links for this object first.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->delete(
			$wpdb->prefix . 'bn_post_hashtags',
			array(
				'post_id'     => $object_id,
				'object_type' => $object_type,
			),
			array( '%d', '%s' )
		);

		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		// Recompute counts for tags that were previously linked to this object.
		foreach ( $old_hashtag_ids as $old_id ) {
			$old_id = (int) $old_id;
			if ( 0 === $old_id ) {
				continue;
			}
			$this->recount_hashtag( $old_id );
		}

		if ( empty( $slugs ) ) {
			$this->bust_trending_cache();
			/** This action is documented below. */
			do_action( 'buddynext_hashtags_synced', $object_type, $object_id, $old_slugs );
			return;
		}

		$new_hashtag_ids = array();

		foreach ( $slugs as $slug ) {
			$slug = self::normalize_slug( $slug );

			if ( '' === $slug ) {
				continue;
			}

			// Upsert the hashtag registry row.
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->query(
				$wpdb->prepare(
					"INSERT INTO {$wpdb->prefix}bn_hashtags (name, slug, created_at)
					 VALUES (%s, %s, %s)
					 ON DUPLICATE KEY UPDATE name = VALUES(name)",
					$slug,
					$slug,
					current_time( 'mysql', true )
				)
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			);

			// Retrieve the hashtag ID.
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$hashtag_id = (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT id FROM {$wpdb->prefix}bn_hashtags WHERE slug = %s",
					$slug
				)
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			);

			if ( 0 === $hashtag_id ) {
				continue;
			}

			// Insert the post↔hashtag link (ignore if it already exists).
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->query(
				$wpdb->prepare(
					"INSERT IGNORE INTO {$wpdb->prefix}bn_post_hashtags (post_id, object_type, hashtag_id, created_at)
					 VALUES (%d, %s, %d, %s)",
					$object_id,
					$object_type,
					$hashtag_id,
					'' !== $created_at ? $created_at : ( $old_stamps[ $hashtag_id ] ?? current_time( 'mysql', true ) )
				)
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			);

			$new_hashtag_ids[] = $hashtag_id;

			wp_cache_delete( "hashtag_{$slug}", self::CACHE_GROUP );
		}

		// Recompute counts for newly linked tags.
		foreach ( $new_hashtag_ids as $hashtag_id ) {
			$this->recount_hashtag( (int) $hashtag_id );
		}

		$this->bust_trending_cache();

		/**
		 * Fires once an object's hashtags are written to the index.
		 *
		 * Indexing runs a moment after a post is created (in the background), so this, not the post's
		 * creation, is when a hashtag page first lists it. The page cache listens here.
		 *
		 * @since 1.3.0
		 *
		 * @param string   $object_type Object type ('post', 'comment').
		 * @param int      $object_id   Object id.
		 * @param string[] $slugs       Every tag slug the change touched: the ones now on the object and
		 *                              the ones it had before (a removed or deleted tag's page lists it too).
		 */
		do_action( 'buddynext_hashtags_synced', $object_type, $object_id, array_values( array_unique( array_merge( array_map( array( self::class, 'normalize_slug' ), $slugs ), $old_slugs ) ) ) );
	}

	/**
	 * The slugs of some hashtag ids (one indexed read).
	 *
	 * @param int[] $ids Hashtag ids.
	 * @return string[]
	 */
	private function slugs_for_ids( array $ids ): array {
		$ids = array_values( array_filter( array_map( 'absint', $ids ) ) );
		if ( array() === $ids ) {
			return array();
		}

		global $wpdb;
		$in = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		// $in is a run of %d placeholders, one per int-cast id.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		$slugs = $wpdb->get_col( $wpdb->prepare( "SELECT slug FROM {$wpdb->prefix}bn_hashtags WHERE id IN ({$in})", $ids ) );
		// phpcs:enable

		return array_map( 'strval', (array) $slugs );
	}

	/**
	 * Follow a hashtag.
	 *
	 * @param int $user_id    User who wants to follow.
	 * @param int $hashtag_id Hashtag to follow.
	 * @return bool True if newly followed, false if already following.
	 */
	public function follow( int $user_id, int $hashtag_id ): bool {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$inserted = $wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO {$wpdb->prefix}bn_hashtag_follows (user_id, hashtag_id, created_at) VALUES (%d, %d, UTC_TIMESTAMP())",
				$user_id,
				$hashtag_id
			)
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		);

		if ( $inserted ) {
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->query(
				$wpdb->prepare(
					"UPDATE {$wpdb->prefix}bn_hashtags SET follower_count = follower_count + 1 WHERE id = %d",
					$hashtag_id
				)
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			);
			wp_cache_delete( "hashtag_following_{$user_id}_{$hashtag_id}", self::CACHE_GROUP );
			$this->bust_hashtag_row_cache( $hashtag_id );
		}

		return (bool) $inserted;
	}

	/**
	 * Unfollow a hashtag.
	 *
	 * @param int $user_id    User who wants to unfollow.
	 * @param int $hashtag_id Hashtag to unfollow.
	 * @return bool True if unfollowed, false if was not following.
	 */
	public function unfollow( int $user_id, int $hashtag_id ): bool {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$deleted = $wpdb->delete(
			$wpdb->prefix . 'bn_hashtag_follows',
			array(
				'user_id'    => $user_id,
				'hashtag_id' => $hashtag_id,
			),
			array( '%d', '%d' )
		);

		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		if ( $deleted ) {
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->query(
				$wpdb->prepare(
					"UPDATE {$wpdb->prefix}bn_hashtags SET follower_count = GREATEST(1, follower_count) - 1 WHERE id = %d",
					$hashtag_id
				)
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			);
			wp_cache_delete( "hashtag_following_{$user_id}_{$hashtag_id}", self::CACHE_GROUP );
			$this->bust_hashtag_row_cache( $hashtag_id );
		}

		return (bool) $deleted;
	}

	/**
	 * Check whether a user follows a given hashtag.
	 *
	 * @param int $user_id    User to check.
	 * @param int $hashtag_id Hashtag to check.
	 * @return bool
	 */
	public function is_following( int $user_id, int $hashtag_id ): bool {
		$cache_key = "hashtag_following_{$user_id}_{$hashtag_id}";
		$cached    = wp_cache_get( $cache_key, self::CACHE_GROUP );

		if ( false !== $cached ) {
			return (bool) $cached;
		}

		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$result = (bool) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT 1 FROM {$wpdb->prefix}bn_hashtag_follows WHERE user_id = %d AND hashtag_id = %d",
				$user_id,
				$hashtag_id
			)
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		);

		wp_cache_set( $cache_key, (int) $result, self::CACHE_GROUP, self::CACHE_TTL );

		return $result;
	}

	/**
	 * Return hashtag suggestions matching a prefix.
	 *
	 * @param string $prefix Search prefix (without #). Minimum 1 character.
	 * @param int    $limit  Maximum results (1–20). Default 10.
	 * @return array[]
	 */
	public function autocomplete( string $prefix, int $limit = 10 ): array {
		$prefix = self::normalize_slug( $prefix );
		// Themes list hashtags on the site's own search page, where the REST and page gates do not run.
		if ( '' === $prefix || ! \BuddyNext\Core\PrivateCommunity::can_access_user( true, get_current_user_id() ) ) {
			return array();
		}

		$limit = max( 1, min( 20, $limit ) );

		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, name, slug, post_count FROM {$wpdb->prefix}bn_hashtags WHERE slug LIKE %s ORDER BY post_count DESC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$wpdb->esc_like( $prefix ) . '%',
				$limit
			),
			ARRAY_A
		);

		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return array_map(
			static function ( array $row ): array {
				return array(
					'id'         => (int) $row['id'],
					'slug'       => $row['slug'],
					'name'       => $row['name'],
					'post_count' => (int) $row['post_count'],
				);
			},
			(array) $rows
		);
	}

	/**
	 * Return a hashtag by its slug, or null if not found.
	 *
	 * @param string $slug Hashtag slug (without leading #).
	 * @return array|null
	 */
	public function get_by_slug( string $slug ): ?array {
		$slug      = self::normalize_slug( $slug );
		$cache_key = "hashtag_{$slug}";
		$cached    = wp_cache_get( $cache_key, self::CACHE_GROUP );

		if ( false !== $cached ) {
			return empty( $cached ) ? null : (array) $cached;
		}

		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$wpdb->prefix}bn_hashtags WHERE slug = %s",
				$slug
			),
			ARRAY_A
		);

		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$hydrated = null !== $row ? $this->hydrate( $row ) : null;

		wp_cache_set( $cache_key, $hydrated ?? array(), self::CACHE_GROUP, self::CACHE_TTL );

		return $hydrated;
	}

	/**
	 * Return the top trending hashtags, ordered by activity in a recent window.
	 *
	 * Computed lazily on the first call within each cache window — no background
	 * cron required. The query joins bn_post_hashtags directly with a rolling
	 * window so the ranking reflects actual recent activity rather than the stale
	 * post_count column. Results are stored in two layers:
	 *
	 *   1. wp_cache (in-memory, within-request) — avoids repeated DB hits when
	 *      the trending widget and the REST endpoint both call this in one page load.
	 *   2. Transient (~30 min) — ensures the expensive JOIN is skipped across
	 *      requests on sites without a persistent object cache (Memcached / Redis).
	 *
	 * Both layers are versioned by bust_trending_cache(), so a post publish or a
	 * hashtag sync invalidates every window/limit combination at once.
	 *
	 * The window is a parameter rather than the constant it used to be because
	 * the Trending Hashtags block lets an owner choose it. 24 hours is right for
	 * a busy community and shows nothing at all on a quiet one, which is exactly
	 * where a landing-page block needs to show something. It stays a parameter on
	 * the SAME query — the WHERE already filtered on ph.created_at, and the
	 * dedicated index below serves any range — so no new query surface exists.
	 *
	 * @param int $limit Maximum number of hashtags to return (1–50). Default 10.
	 * @param int $hours Rolling window in hours (1–720, i.e. up to 30 days). Default 24.
	 * @return array[]
	 */
	public function get_trending( int $limit = 10, int $hours = 24 ): array {
		// The data source answers for the switch, so no caller (block, widget, sidebar, REST) can show hashtags the owner turned off.
		if ( ! buddynext_feature_enabled( 'hashtags' ) ) {
			return array();
		}
		$limit = max( 1, min( 50, $limit ) );
		$hours = max( 1, min( 720, $hours ) );

		// The version prefix is what makes the bust complete. The key space is
		// (limit x hours) and a bust used to delete a hardcoded list of three
		// limits — so any other value, including the block's own default, was
		// never explicitly invalidated and simply aged out with the transient.
		$version   = $this->trending_cache_version();
		$cache_key = "trending_{$version}_{$limit}_{$hours}";

		// Layer 1: in-memory object cache (within-request dedup).
		$cached = wp_cache_get( $cache_key, self::CACHE_GROUP );
		if ( false !== $cached ) {
			return (array) $cached;
		}

		// Layer 2: transient (cross-request persistence on all installations).
		$transient_key  = 'bn_trending_' . $version . '_' . $limit . '_' . $hours;
		$from_transient = get_transient( $transient_key ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_get_transient -- transient is the cache layer; not a DB query.
		if ( false !== $from_transient && is_array( $from_transient ) ) {
			wp_cache_set( $cache_key, $from_transient, self::CACHE_GROUP, self::CACHE_TTL );
			return $from_transient;
		}

		global $wpdb;

		// SCALE-CONTRACT: the rolling window filters on ph.created_at, which the
		// composite KEY hashtag_feed (hashtag_id, created_at) cannot serve (its
		// leading column is hashtag_id). The dedicated KEY trending_window
		// (created_at) on bn_post_hashtags turns this into a range scan over only
		// the recent rows instead of a full pivot scan — do NOT drop that index.
		// A wider window scans more of that range but uses the same index; it is
		// still bounded, and the result is cached for 30 minutes either way.
		//
		// Only what a logged-out visitor could open is counted: public posts, in
		// no space or an open one, not by a private account (public_listable_where).
		// The count used to take every pivot row in the window, so it included
		// posts in private spaces, "only me" posts and comments, and a card that
		// said "14 posts" opened onto two. One number for the card, the block, the
		// widget and REST, and one list shared by every reader of the cache.
		$public_where = self::public_listable_where( 'p' );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT h.id, h.name, h.slug, h.post_count, h.follower_count, h.created_at,
				        COUNT(ph.hashtag_id) AS recent_count
				 FROM {$wpdb->prefix}bn_hashtags h
				 INNER JOIN {$wpdb->prefix}bn_post_hashtags ph ON ph.hashtag_id = h.id AND ph.object_type = 'post'
				 INNER JOIN {$wpdb->prefix}bn_posts p ON p.id = ph.post_id
				 WHERE ph.created_at >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL %d HOUR)
				 {$public_where}
				 GROUP BY h.id
				 ORDER BY recent_count DESC, h.post_count DESC
				 LIMIT %d",
				$hours,
				$limit
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$results = array_map( array( $this, 'hydrate' ), (array) $rows );

		set_transient( $transient_key, $results, self::TRENDING_TRANSIENT_TTL );
		wp_cache_set( $cache_key, $results, self::CACHE_GROUP, self::CACHE_TTL );

		return $results;
	}

	/**
	 * Return hashtags frequently used alongside a given hashtag — the "related
	 * tags" rail on the hashtag feed — ordered by co-occurrence count.
	 *
	 * Finds posts carrying $slug, then the other hashtags on those same posts,
	 * ranked by how often they co-occur. The seed tag itself is excluded.
	 *
	 * @param string $slug  Hashtag slug (without #).
	 * @param int    $limit Max related tags (1-20). Default 6.
	 * @return array[] Hydrated hashtag rows (with a co_occurrence count).
	 */
	public function related( string $slug, int $limit = 6 ): array {
		$hashtag = $this->get_by_slug( $slug );
		if ( null === $hashtag ) {
			return array();
		}
		$limit = max( 1, min( 20, $limit ) );

		// This runs on the public REST route /hashtags/{slug}/related -- an anonymous,
		// cacheable surface -- and it is a self-join over bn_post_hashtags. It was
		// completely uncached and unbounded (every post the tag ever appeared on). The
		// result is pure tag metadata, not viewer-scoped, so it caches globally by
		// (slug, limit). Same two-layer shape as get_trending(): wp_cache within the
		// request, a transient across requests. No explicit bust: "related tags" is a soft
		// discovery signal where ~30 min of staleness is invisible, and per-slug keys
		// cannot be cleanly enumerated to bust on a tag write anyway.
		$cache_key = 'related_' . $slug . '_' . $limit;
		$cached    = wp_cache_get( $cache_key, self::CACHE_GROUP );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		$transient_key  = 'bn_related_' . md5( $slug . '_' . $limit );
		$from_transient = get_transient( $transient_key ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_get_transient -- transient is the cache layer, not a DB query.
		if ( false !== $from_transient && is_array( $from_transient ) ) {
			wp_cache_set( $cache_key, $from_transient, self::CACHE_GROUP, self::CACHE_TTL );
			return $from_transient;
		}

		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT h.id, h.name, h.slug, h.post_count, h.follower_count, h.created_at,
				        COUNT(*) AS co_occurrence
				 FROM {$wpdb->prefix}bn_post_hashtags seed
				 INNER JOIN {$wpdb->prefix}bn_post_hashtags other
				         ON other.post_id = seed.post_id
				        AND other.object_type = seed.object_type
				        AND other.hashtag_id <> seed.hashtag_id
				 INNER JOIN {$wpdb->prefix}bn_hashtags h ON h.id = other.hashtag_id
				 WHERE seed.hashtag_id = %d AND seed.object_type = 'post'
				   AND seed.created_at >= DATE_SUB( UTC_TIMESTAMP(), INTERVAL %d DAY )
				 GROUP BY h.id
				 ORDER BY co_occurrence DESC, h.post_count DESC
				 LIMIT %d",
				$hashtag['id'],
				self::RELATED_WINDOW_DAYS,
				$limit
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$result = array_map(
			function ( array $row ): array {
				$out                  = $this->hydrate( $row );
				$out['co_occurrence'] = isset( $row['co_occurrence'] ) ? (int) $row['co_occurrence'] : 0;
				return $out;
			},
			(array) $rows
		);

		set_transient( $transient_key, $result, self::TRENDING_TRANSIENT_TTL );
		wp_cache_set( $cache_key, $result, self::CACHE_GROUP, self::CACHE_TTL );

		return $result;
	}

	/**
	 * Recompute post_count for these hashtags, then refresh trending.
	 *
	 * For callers that remove post links in bulk (PostService's delete cascade),
	 * so a tag's count follows its posts.
	 *
	 * @param int[] $hashtag_ids Hashtag ids.
	 * @return void
	 */
	public function recount( array $hashtag_ids ): void {
		foreach ( array_unique( array_map( 'intval', $hashtag_ids ) ) as $hashtag_id ) {
			$this->recount_hashtag( $hashtag_id );
		}
		$this->bust_trending_cache();
	}

	/**
	 * Recompute one tag's stored post_count from the listable predicate.
	 *
	 * Both sync() recomputes used to carry a hand-written copy of the WHERE
	 * clause. They were semantically identical to listable_where() at the time,
	 * so the counts were right — but that is a property of the moment, not of the
	 * design: adding a condition to the helper would have left both copies
	 * behind, and the count/list drift this whole area exists to prevent would
	 * have come straight back.
	 *
	 * Written against viewer 0 deliberately. post_count is a single stored number
	 * shared by every reader, so it can only mean "how many posts a LOGGED-OUT
	 * visitor would see" — the public floor. A viewer-specific count would have to
	 * be computed per request, not stored.
	 *
	 * @param int $hashtag_id Tag to recompute.
	 * @return void
	 */
	private function recount_hashtag( int $hashtag_id ): void {
		global $wpdb;

		if ( $hashtag_id <= 0 ) {
			return;
		}

		[ $listable_where ] = $this->listable_where( 'p', 0 );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->prefix}bn_hashtags SET post_count = (
					SELECT COUNT(*)
					FROM {$wpdb->prefix}bn_post_hashtags ph
					INNER JOIN {$wpdb->prefix}bn_posts p ON p.id = ph.post_id
					WHERE ph.hashtag_id = %d
					  AND ph.object_type = 'post'
					  {$listable_where}
				) WHERE id = %d",
				$hashtag_id,
				$hashtag_id
			)
		);
		// The row get_by_slug() caches carries post_count; drop it so the tag page
		// shows the new count, not the cached one.
		$slug = (string) $wpdb->get_var( $wpdb->prepare( "SELECT slug FROM {$wpdb->prefix}bn_hashtags WHERE id = %d", $hashtag_id ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( '' !== $slug ) {
			wp_cache_delete( "hashtag_{$slug}", self::CACHE_GROUP );
		}
	}

	/**
	 * The SQL that decides whether a tagged post is LISTABLE by a given viewer.
	 *
	 * One predicate, used by the feed, the contributor stats and the stored
	 * post_count, because those three disagreeing is the whole of ticket #41066:
	 * the count was a bare COUNT(*) over the pivot with no filter at all, so it
	 * counted drafts, deleted rows and every privacy tier, while the feed
	 * listed only public published posts. The tag page read "2 posts" and
	 * rendered one.
	 *
	 * The customer proposed widening the feed instead — replacing the
	 * privacy='public' literal with a filterable tier list. That would leak:
	 * space_visibility_where() resolves SPACE membership only and says nothing
	 * about privacy, so 'followers' posts would show to non-followers and
	 * 'private' (author-only) posts to everyone. The count is what was wrong,
	 * not the list.
	 *
	 * @param string $alias     Table alias for bn_posts.
	 * @param int    $viewer_id Viewer user ID (0 = logged out).
	 * @return array{0:string,1:array<int,mixed>} [sql, params]
	 */
	private function listable_where( string $alias, int $viewer_id ): array {
		global $wpdb;

		if ( 0 === $viewer_id ) {
			return array( self::public_listable_where( $alias ), array() );
		}

		[ $space_where, $space_params ] = $this->space_visibility_where( $alias, $viewer_id );

		// A logged-in viewer sees a tagged post two ways: (1) it is PUBLIC and its
		// space is visible to them ($space_where), or (2) it is SPACE-MEMBERS and
		// they actually belong to that space. Before this, only clause (1) ran with
		// a hardcoded privacy = 'public', so a members-only space post never
		// reached the tag feed even for a member of the space (Basecamp 10231257381).
		//
		// The membership check on (2) is deliberate and must NOT be folded into
		// $space_where: that clause admits EVERY open space's posts to everyone,
		// which is correct for a public post but would leak a members-only post in
		// an open space to non-members. A space-members post needs membership, full
		// stop — verified: a non-member's query returns 0 rows for such a post.
		$member_of = " {$alias}.space_id IN ( " . \BuddyNext\Spaces\SpaceVisibility::member_spaces_sql( $viewer_id ) . ' )';

		// A tag page is discovery: a private account's public post is listed for
		// its approved followers only, the rule Explore applies.
		$private_where = \BuddyNext\SocialGraph\FollowService::private_author_where( $viewer_id, "{$alias}.user_id" );

		$sql = " AND {$alias}.status = 'published' AND ("
			. " ( {$alias}.privacy = 'public' {$space_where}{$private_where} )"
			. " OR ( {$alias}.privacy = 'space_members' AND{$member_of} )"
			. ' )';

		// An author hidden from this viewer (a block either way, a hide-posts
		// suspension or a shadow ban) stays off every tag surface, as in every feed.
		$sql .= ' ' . buddynext_service( 'privacy' )->hidden_members_where( "{$alias}.user_id", $viewer_id );

		$params = array_merge( $space_params, array( $viewer_id ) );

		return array( $sql, $params );
	}

	/**
	 * The guest half of listable_where(), reusable outside this service.
	 *
	 * The stored post_count is a single number every reader shares, so it can only
	 * mean "what a logged-out visitor would see". Both the live recount and the
	 * schema-upgrade repair need exactly that predicate, and the repair lives in
	 * Installer, which cannot reach a private instance method — so it had a
	 * hand-written copy, which is the third copy of this clause and the reason
	 * this method exists. Static and parameter-free apart from the alias, so
	 * there is nowhere for a copy to hide.
	 *
	 * Carries no bound parameters: for viewer 0 the space clause is literal.
	 *
	 * @param string $alias Table alias for bn_posts.
	 * @return string WHERE fragment with a leading AND.
	 */
	public static function public_listable_where( string $alias ): string {
		global $wpdb;

		return " AND {$alias}.status = 'published'"
			. " AND {$alias}.privacy = 'public'"
			. " AND ( {$alias}.space_id IS NULL"
			. " OR {$alias}.space_id = 0"
			. " OR {$alias}.space_id IN ( " . \BuddyNext\Spaces\SpaceVisibility::public_open_spaces_sql() . ' ) )'
			. \BuddyNext\SocialGraph\FollowService::private_author_where( 0, "{$alias}.user_id" )
			// And never a hidden-suspended or shadow-banned author's: the tag feed,
			// its counts, its contributors and the trending list all read this.
			. ' ' . buddynext_service( 'privacy' )->hidden_members_where( "{$alias}.user_id", 0 );
	}

	/**
	 * Space-visibility WHERE fragment for tag queries (with its bound params).
	 *
	 * A public-privacy post inside a private/secret space must NOT surface on the
	 * public tag page. This limits rows to non-space posts, posts in OPEN spaces,
	 * and — for a logged-in viewer — posts in private/secret spaces the viewer
	 * belongs to. get_feed / top_contributors / contributor_count all apply this
	 * identical rule so no tag surface can leak (one definition, no drift). For a
	 * guest (viewer 0) the fragment carries no bound params.
	 *
	 * @param string $alias     bn_posts table alias used by the caller.
	 * @param int    $viewer_id Current viewer id (0 = guest).
	 * @return array{0:string,1:array<int,int>} [ WHERE fragment (leading AND), params ].
	 */
	private function space_visibility_where( string $alias, int $viewer_id ): array {
		global $wpdb;

		$sql    = "AND (
			{$alias}.space_id IS NULL
			OR {$alias}.space_id = 0
			OR {$alias}.space_id IN ( " . \BuddyNext\Spaces\SpaceVisibility::public_open_spaces_sql() . ' )';
		$params = array();

		if ( $viewer_id > 0 ) {
			$sql     .= " OR {$alias}.space_id IN ( " . \BuddyNext\Spaces\SpaceVisibility::member_spaces_sql( $viewer_id ) . ' )';
			$params[] = $viewer_id;
		}

		$sql .= ' )';

		return array( $sql, $params );
	}

	/**
	 * Return the top contributors to a hashtag — the members who have posted the
	 * most posts carrying it that the current viewer's tag feed lists, most
	 * prolific first.
	 *
	 * @param int $hashtag_id Hashtag ID.
	 * @param int $limit      Max contributors (1-20). Default 5.
	 * @return array<int,array{user_id:int, display_name:string, post_count:int}>
	 */
	public function top_contributors( int $hashtag_id, int $limit = 5 ): array {
		if ( $hashtag_id <= 0 ) {
			return array();
		}
		$limit = max( 1, min( 20, $limit ) );

		global $wpdb;
		// The posts this viewer's tag feed lists, so a contributor is never someone
		// hidden from them and staff see who the feed shows them.
		[ $listable_where, $listable_params ] = $this->listable_where( 'p', get_current_user_id() );
		// The fragment's placeholders are bound from $listable_params, which the sniff cannot count.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT p.user_id, u.display_name, COUNT(*) AS post_count
				 FROM {$wpdb->prefix}bn_post_hashtags ph
				 INNER JOIN {$wpdb->prefix}bn_posts p ON p.id = ph.post_id
				 INNER JOIN {$wpdb->users} u ON u.ID = p.user_id
				 WHERE ph.hashtag_id = %d AND ph.object_type = 'post'
				   {$listable_where}
				 GROUP BY p.user_id
				 ORDER BY post_count DESC
				 LIMIT %d",
				array_merge( array( $hashtag_id ), $listable_params, array( $limit ) )
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

		return array_map(
			static function ( array $row ): array {
				return array(
					'user_id'      => (int) $row['user_id'],
					'display_name' => (string) $row['display_name'],
					'post_count'   => (int) $row['post_count'],
				);
			},
			(array) $rows
		);
	}

	/**
	 * Count the distinct members who have posted public, published posts under a
	 * hashtag. Backs the "N contributors" figure on the hashtag feed.
	 *
	 * @param int $hashtag_id Hashtag ID.
	 * @return int
	 */
	public function contributor_count( int $hashtag_id ): int {
		if ( $hashtag_id <= 0 ) {
			return 0;
		}

		global $wpdb;
		// Public tag page: exclude posts in private/secret spaces (guest scope).
		[ $listable_where ] = $this->listable_where( 'p', 0 );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(DISTINCT p.user_id)
				 FROM {$wpdb->prefix}bn_post_hashtags ph
				 INNER JOIN {$wpdb->prefix}bn_posts p ON p.id = ph.post_id
				 WHERE ph.hashtag_id = %d AND ph.object_type = 'post'
				   {$listable_where}",
				$hashtag_id
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Return a slug => bool map of which of the given hashtag slugs a user
	 * follows, resolved in a single query. Kills the per-row is_following() N+1
	 * in the hashtag sidebar's "related/trending" list.
	 *
	 * Slugs the user does not follow are present in the map with a false value,
	 * so callers can index by slug without an isset() guard.
	 *
	 * @param int               $user_id User to check.
	 * @param array<int,string> $slugs Hashtag slugs (without #).
	 * @return array<string,bool>
	 */
	public function following_map( int $user_id, array $slugs ): array {
		$normalized = array();
		foreach ( $slugs as $slug ) {
			$norm = self::normalize_slug( (string) $slug );
			if ( '' !== $norm ) {
				$normalized[ $norm ] = false;
			}
		}
		if ( $user_id <= 0 || empty( $normalized ) ) {
			return $normalized;
		}

		$slug_list    = array_keys( $normalized );
		$placeholders = implode( ',', array_fill( 0, count( $slug_list ), '%s' ) );

		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		$followed = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT h.slug
				 FROM {$wpdb->prefix}bn_hashtag_follows hf
				 INNER JOIN {$wpdb->prefix}bn_hashtags h ON h.id = hf.hashtag_id
				 WHERE hf.user_id = %d AND h.slug IN ({$placeholders})",
				...array_merge( array( $user_id ), $slug_list )
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

		foreach ( (array) $followed as $slug ) {
			$normalized[ (string) $slug ] = true;
		}

		return $normalized;
	}

	/**
	 * Return the hashtags a user follows, newest-follow first, paginated.
	 *
	 * Backs GET /me/hashtags (the app's "tags you follow" screen). The user
	 * lookup rides the bn_hashtag_follows PRIMARY (user_id, hashtag_id); has_more
	 * is derived from a limit+1 fetch so no COUNT(*) runs on the read path
	 * (SCALE-CONTRACT §3). A single member follows at most a handful of tags, so
	 * the recency sort over that small per-user set needs no dedicated index.
	 *
	 * @param int $user_id Follower user id.
	 * @param int $limit   Max rows (1-50). Default 20.
	 * @param int $offset  Row offset for pagination. Default 0.
	 * @return array{items: array<int,array>, has_more: bool}
	 */
	public function list_followed( int $user_id, int $limit = 20, int $offset = 0 ): array {
		if ( $user_id <= 0 ) {
			return array(
				'items'    => array(),
				'has_more' => false,
			);
		}

		$limit  = max( 1, min( 50, $limit ) );
		$offset = max( 0, $offset );

		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT h.id, h.name, h.slug, h.post_count, h.follower_count, h.created_at
				 FROM {$wpdb->prefix}bn_hashtag_follows hf
				 INNER JOIN {$wpdb->prefix}bn_hashtags h ON h.id = hf.hashtag_id
				 WHERE hf.user_id = %d
				 ORDER BY hf.created_at DESC, h.id DESC
				 LIMIT %d OFFSET %d",
				$user_id,
				$limit + 1,
				$offset
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$rows     = (array) $rows;
		$has_more = count( $rows ) > $limit;
		if ( $has_more ) {
			$rows = array_slice( $rows, 0, $limit );
		}

		return array(
			'items'    => array_map( array( $this, 'hydrate' ), $rows ),
			'has_more' => $has_more,
		);
	}

	/**
	 * Reconcile follows orphaned by the legacy sanitize_key() mangling (R11).
	 *
	 * Before normalize_slug(), a followed "#café" was stored as the ASCII row
	 * "caf". After the Unicode fix, fresh "#café" posts register a NEW "café" row,
	 * so the pre-existing follower of "caf" silently stops receiving posts. This
	 * moves those followers onto the correct row — but ONLY when the old row is
	 * provably pure wreckage, never when it might be a legitimate tag:
	 *
	 *   1. It must run AFTER the full post re-sync (resync_batch) so post_count is
	 *      authoritative.
	 *   2. The old row must have followers, an all-[a-z0-9_] slug, AND post_count
	 *      = 0 — i.e. every post that ever mapped to it has been repointed to a
	 *      Unicode row, so it was never a real ASCII tag (a genuine "#caf" would
	 *      still carry posts and is left untouched).
	 *   3. There must be EXACTLY ONE registry slug whose sanitize_key() equals the
	 *      old slug (the unambiguous Unicode counterpart). Two candidates (café,
	 *      cafē) is ambiguous → the old row simply decays, per R11's fallback.
	 *
	 * The emptied old row is kept (not deleted) so its URL still resolves.
	 *
	 * @return int Number of old→new follow merges performed.
	 */
	public function merge_mangled_follows(): int {
		global $wpdb;

		// Old wreckage candidates: followed, zero own posts, pure ASCII shape.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$old_rows = $wpdb->get_results(
			"SELECT id, slug FROM {$wpdb->prefix}bn_hashtags
			 WHERE follower_count > 0 AND post_count = 0 AND slug REGEXP '^[a-z0-9_]+$'",
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		if ( empty( $old_rows ) ) {
			return 0;
		}

		// Bucket every Unicode/mixed-case slug by its legacy sanitize_key() form so
		// the unambiguous 1:1 counterpart of each old slug can be found. Walked in
		// pages so a large registry never loads at once.
		$buckets = array();
		$offset  = 0;
		do {
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT id, slug FROM {$wpdb->prefix}bn_hashtags ORDER BY id LIMIT 500 OFFSET %d",
					$offset
				),
				ARRAY_A
			);
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			foreach ( (array) $rows as $r ) {
				$mangled = sanitize_key( (string) $r['slug'] );
				// Skip already-ASCII-clean slugs: sanitize_key is a no-op on them,
				// so they are not the Unicode counterpart of anything.
				if ( '' === $mangled || $mangled === (string) $r['slug'] ) {
					continue;
				}
				$buckets[ $mangled ][] = $r;
			}
			$offset += 500;
		} while ( ! empty( $rows ) );

		$merged = 0;
		foreach ( $old_rows as $old ) {
			$candidates = $buckets[ (string) $old['slug'] ] ?? array();
			if ( 1 !== count( $candidates ) ) {
				continue; // 0 = nothing to merge; >1 = ambiguous, let the old row decay.
			}
			$new_id = (int) $candidates[0]['id'];
			$old_id = (int) $old['id'];
			if ( $new_id === $old_id ) {
				continue;
			}
			$this->move_follows( $old_id, $new_id );
			++$merged;
		}

		return $merged;
	}

	/**
	 * Move every follower of one hashtag onto another and recount both rows.
	 *
	 * Used by the R11 reconciliation (merge_mangled_follows). INSERT IGNORE keeps
	 * users who already follow the target from double-counting.
	 *
	 * @param int $old_id Source hashtag id (emptied of followers).
	 * @param int $new_id Destination hashtag id.
	 * @return void
	 */
	private function move_follows( int $old_id, int $new_id ): void {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO {$wpdb->prefix}bn_hashtag_follows (user_id, hashtag_id, created_at)
				 SELECT user_id, %d, created_at FROM {$wpdb->prefix}bn_hashtag_follows WHERE hashtag_id = %d",
				$new_id,
				$old_id
			)
		);
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->prefix}bn_hashtag_follows WHERE hashtag_id = %d",
				$old_id
			)
		);
		foreach ( array( $old_id, $new_id ) as $hid ) {
			$wpdb->query(
				$wpdb->prepare(
					"UPDATE {$wpdb->prefix}bn_hashtags SET follower_count = (SELECT COUNT(*) FROM {$wpdb->prefix}bn_hashtag_follows WHERE hashtag_id = %d) WHERE id = %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$hid,
					$hid
				)
			);
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	}

	/**
	 * Hydrate a raw DB row into a typed hashtag array.
	 *
	 * @param array $row Raw ARRAY_A row.
	 * @return array
	 */
	private function hydrate( array $row ): array {
		$tag = array(
			'id'             => (int) $row['id'],
			'name'           => $row['name'],
			'slug'           => $row['slug'],
			'post_count'     => (int) $row['post_count'],
			'follower_count' => (int) $row['follower_count'],
			'created_at'     => $row['created_at'],
		);
		// Only the trending query counts a window. Kept so a card that says "this
		// week" can print this week's number; post_count is the all-time total.
		if ( isset( $row['recent_count'] ) ) {
			$tag['recent_count'] = (int) $row['recent_count'];
		}

		return $tag;
	}

	/**
	 * Current trending-cache version, mixed into every trending cache key.
	 *
	 * Autoloaded, so this is an array read after the first option load rather
	 * than a query per call.
	 *
	 * @return int
	 */
	private function trending_cache_version(): int {
		return (int) get_option( self::TRENDING_VERSION_OPTION, 1 );
	}

	/**
	 * Invalidate every trending cache entry, whatever its limit or window.
	 *
	 * Called whenever post_count values change (hashtag sync, post delete).
	 *
	 * Changing a version rather than deleting keys, because the keys cannot be
	 * enumerated: the key space is (limit x window) and both are caller-chosen.
	 * This used to delete a hardcoded `10, 20, 50`, so a widget or block asking
	 * for any other limit — including the Trending Hashtags block's own default —
	 * kept serving its stale entry until the 30-minute transient expired on its
	 * own. Nobody noticed because trending is a soft signal, but the bust simply
	 * did not do what its name said for most callers.
	 *
	 * The superseded entries are left to expire rather than deleted: they are
	 * unreachable the moment the version moves, and they carry the same 30-minute
	 * TTL they always did.
	 */
	private function bust_trending_cache(): void {
		// Always a new value, never old + 1, and not autoloaded: with a persistent cache a lost write left the
		// cached number one behind the database, so + 1 matched the stored row, WordPress saw no change, and
		// every later bust did nothing.
		update_option( self::TRENDING_VERSION_OPTION, (int) ( microtime( true ) * 1000000 ), false );
	}

	/**
	 * Invalidate the get_by_slug() row cache for a hashtag after its counters
	 * change.
	 *
	 * Follow and unfollow mutate follower_count on bn_hashtags, so the cached
	 * hashtag_{slug} row (which carries follower_count) would otherwise serve a
	 * stale count to the very next reader — e.g. the follow REST response, which
	 * reads the fresh count straight back. Resolves the slug from the id (the
	 * cache is keyed by slug) and clears that entry.
	 *
	 * @param int $hashtag_id Hashtag whose row cache to clear.
	 * @return void
	 */
	private function bust_hashtag_row_cache( int $hashtag_id ): void {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$slug = (string) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT slug FROM {$wpdb->prefix}bn_hashtags WHERE id = %d",
				$hashtag_id
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		if ( '' !== $slug ) {
			wp_cache_delete( "hashtag_{$slug}", self::CACHE_GROUP );
		}
	}
}
