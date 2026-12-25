<?php // phpcs:disable WordPress.Files.FileName.NotHyphenatedLowercase,WordPress.Files.FileName.InvalidClassFileName -- PSR-4 naming used throughout this plugin.
/**
 * Sidebar widget data service.
 *
 * Owns the three core sidebar widgets that render in the shell's right
 * column on every BN hub: trending hashtags, suggested follows, joined
 * spaces. Each method is cached via WidgetCache.
 *
 * Layer 2 — Feature module per docs/specs/MODULAR-ARCHITECTURE.md.
 *
 * @package BuddyNext\Sidebar
 * @since 1.2.0
 */

declare( strict_types=1 );

namespace BuddyNext\Sidebar;

/**
 * Returns the data sets each sidebar widget renders.
 */
class WidgetService {

	/**
	 * Cache layer.
	 *
	 * @var WidgetCache
	 */
	private WidgetCache $cache;

	/**
	 * Inject dependencies.
	 *
	 * @param WidgetCache $cache Cache layer.
	 */
	public function __construct( WidgetCache $cache ) {
		$this->cache = $cache;
	}

	/**
	 * The hashtags most used over the last week, for the Trending Topics card.
	 *
	 * Ranked by posts in the window (HashtagService::get_trending()), not by the
	 * all-time total: the card is captioned "This week", and an all-time ranking
	 * kept a tag that was busy a year ago at the top for good. A tag with no
	 * publicly listed post is left out, and the number shown is that public
	 * count. An empty result hides the card, which is the honest answer for a
	 * week in which nothing was tagged.
	 *
	 * @param int $limit Max rows.
	 * @return array<int,object> Rows with slug and post_count.
	 */
	public function trending_hashtags( int $limit = 5 ): array {
		// get_trending() is empty when Hashtags is off; checking here too keeps that empty list out of the widget cache.
		if ( ! buddynext_feature_enabled( 'hashtags' ) ) {
			return array();
		}
		$limit = max( 1, min( $limit, 20 ) );
		return (array) $this->cache->get(
			WidgetCache::key_trending( $limit ),
			WidgetCache::GROUP_GLOBAL,
			WidgetCache::TTL_TRENDING,
			static function () use ( $limit ): array {
				// The window (and its filter) live with the cache key, so the two agree.
				$hours = WidgetCache::trending_hours();

				$rows = array();
				// Ask for a few extra so tags with no public post can be dropped.
				foreach ( buddynext_service( 'hashtags' )->get_trending( $limit * 2, $hours ) as $tag ) {
					if ( (int) ( $tag['post_count'] ?? 0 ) <= 0 ) {
						continue;
					}
					$rows[] = (object) array(
						'slug'       => (string) $tag['slug'],
						// The number under "this week" is this window's count, not the
						// tag's all-time total (which is what ranked it before 1.2.5).
						'post_count' => (int) ( $tag['recent_count'] ?? $tag['post_count'] ),
					);
					if ( count( $rows ) >= $limit ) {
						break;
					}
				}

				return $rows;
			}
		);
	}

	/**
	 * Up to N suggested users to follow for a given viewer.
	 *
	 * Excludes the viewer + already-followed users + blocked-either-direction
	 * pairs. The discovery backfill samples the primary key from a random entry point
	 * (see random_discovery_fill()) rather than sorting the community by RAND().
	 *
	 * This docblock used to say "ORDER BY RAND() is expensive at scale; the cache absorbs
	 * the worst case", and that sentence is why the query survived as long as it did. The
	 * cache does not absorb it: a cold cache is the normal state for the first viewer of
	 * every TTL window, and the project's own standard is that everything must hold up
	 * with the object cache OFF. A cache is not a fix for a full scan, it is a place for
	 * the full scan to hide.
	 *
	 * P2.1 (AI signals) will replace this with a precomputed affinity-ranked candidate
	 * pool when AI Feed is enabled.
	 *
	 * @param int $user_id   Viewer user ID. 0 returns empty.
	 * @param int $limit     Max rows.
	 * @param int $on_screen Member whose profile is open, left out of the rows. 0 for none.
	 * @return array<int,object>
	 */
	public function suggested_follows( int $user_id, int $limit = 3, int $on_screen = 0 ): array {
		$user_id = max( 0, $user_id );
		$limit   = max( 1, min( $limit, 20 ) );
		if ( 0 === $user_id ) {
			return array();
		}
		// Over-fetch a ranked, hydrated candidate POOL and cache THAT — then draw the
		// per-load display sample from the cached pool OUTSIDE the cache below. A
		// sample taken inside the cache closure would be frozen for the whole TTL on
		// a persistent-object-cache site (Redis/Memcached), showing the same picks on
		// every reload; sampling on each render keeps the widget rotating regardless
		// of the object cache — matching the uncached space-suggestion sidebar.
		$pool_size = WidgetCache::pool_size( $limit );
		// v3 key: caches the POOL (not the display sample). Built by WidgetCache
		// so the read and the invalidation cannot drift apart again - they did
		// once, and a stale delete fails silently.
		$pool = (array) $this->cache->get(
			WidgetCache::key_suggested( $user_id, $limit ),
			WidgetCache::GROUP_USER,
			WidgetCache::TTL_USER,
			static function () use ( $user_id, $pool_size ): array {
				global $wpdb;

				// Prefer the friends-of-friends suggestions — the same algorithm the
				// GET /follow-suggestions REST endpoint serves (FollowService::
				// suggestions(), which already excludes self, current follows and
				// suspended/shadow-banned users) — so the web widget and the app
				// share one source. Backfill with a random discovery pool when the
				// graph is too sparse to fill the slots.
				$candidate_ids = array();
				$follow_svc    = buddynext_service( 'follows' );
				if ( is_object( $follow_svc ) && method_exists( $follow_svc, 'suggestions' ) ) {
					// Take the TOP of the ranked pool (deterministic here) — the
					// per-load rotation happens when suggested_follows() samples this
					// cached pool on each render, not inside the cache.
					$candidate_ids = array_slice( array_map( 'intval', (array) $follow_svc->suggestions( $user_id ) ), 0, $pool_size );
				}

				if ( count( $candidate_ids ) < $pool_size ) {
					$need = $pool_size - count( $candidate_ids );
					// A member skipped with "Not now" is not back through the random fill either.
					$exclude       = array_merge( array( $user_id ), $candidate_ids, is_object( $follow_svc ) ? $follow_svc->dismissed_ids( $user_id ) : array() );
					$candidate_ids = array_merge(
						$candidate_ids,
						self::random_discovery_fill( $user_id, $need, $exclude )
					);
				}

				if ( empty( $candidate_ids ) ) {
					return array();
				}

				// Hydrate display fields, preserving candidate order (FoF first).
				// $ids_ph is a "%d,..." string from array_fill( count( $candidate_ids ) ),
				// bound through the $candidate_ids array; the literal placeholders live
				// inside it, so the analyser reports UnfinishedPrepare.
				$ids_ph = implode( ',', array_fill( 0, count( $candidate_ids ), '%d' ) );
				// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
				$hydrated = $wpdb->get_results(
					$wpdb->prepare(
						'SELECT u.ID, u.display_name, u.user_login, u.user_nicename FROM ' . $wpdb->users . ' u WHERE u.ID IN (' . $ids_ph . ')',
						$candidate_ids
					)
				);
				// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare

				$by_id = array();
				foreach ( (array) $hydrated as $h ) {
					$by_id[ (int) $h->ID ] = $h;
				}
				$rows = array();
				foreach ( $candidate_ids as $cid ) {
					if ( isset( $by_id[ $cid ] ) ) {
						$rows[] = $by_id[ $cid ];
					}
				}

				return $rows;
			}
		);

		// After the cache, so every page shares one pool.
		if ( $on_screen > 0 ) {
			$pool = array_values( array_filter( $pool, static fn( $r ): bool => (int) ( $r->ID ?? 0 ) !== $on_screen ) );
		}

		// Per-load rotation: sample the display set from the top of the cached POOL
		// on every render, so the widget varies each load even when the pool is
		// served from a persistent object cache (the sample is never itself cached).
		// Follow status is worked out on every render, for the shown sample only: it
		// changes the moment the viewer acts, so it cannot live in the cached pool.
		$rows = $this->hydrate_follow_status( $user_id, buddynext_sample_ranked( $pool, $limit ) );

		// Why each shown person is suggested ("Followed by Maya"), live for the sample
		// only, like follow status: privacy and membership change between renders.
		$follow_svc = buddynext_service( 'follows' );
		if ( $rows && is_object( $follow_svc ) && method_exists( $follow_svc, 'suggestion_reasons' ) ) {
			$reasons = $follow_svc->suggestion_reasons( $user_id, array_map( static fn( $r ) => (int) ( $r->ID ?? 0 ), $rows ) );
			foreach ( $rows as $row ) {
				$row->reason_label = (string) ( $reasons[ (int) ( $row->ID ?? 0 ) ]['reason_label'] ?? '' );
			}
		}

		return $rows;
	}

	/**
	 * Stamp each suggested row with the viewer's follow status.
	 *
	 * @param int           $user_id Viewer user ID.
	 * @param array<object> $rows    Suggested user rows (ID, display fields).
	 * @return array<object> Same rows with follow_status: unfollowed | requested | following.
	 */
	private function hydrate_follow_status( int $user_id, array $rows ): array {
		global $wpdb;

		// "following" covers a member the viewer followed since the pool was
		// cached. "requested" reads a pending follow request, or a pending
		// connection request the viewer sent to that user.
		// Both reads are constrained to the handful of candidate rows —
		// the unconstrained versions loaded the viewer's ENTIRE
		// following / pending sets on every logged-in sidebar render,
		// growing with their follow count, only to in_array() them
		// against these few candidates.
		if ( ! empty( $rows ) ) {
			$row_ids = array_map( static fn( $r ) => (int) ( $r->ID ?? 0 ), $rows );
			$row_ph  = implode( ',', array_fill( 0, count( $row_ids ), '%d' ) );

			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- live per render (never cached); $row_ph is a counted "%d,..." list; every value is bound.
			$pending = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT recipient_id FROM {$wpdb->prefix}bn_connections
					 WHERE requester_id = %d AND status = 'pending'
					   AND recipient_id IN ( {$row_ph} )",
					array_merge( array( $user_id ), $row_ids )
				)
			);
			$pending = array_map( 'intval', (array) $pending );

			// One read of the follow rows: an approved follow is "following",
			// a request to a private account still waiting is "requested". It
			// used to read every row as following, then no pending row at all.
			$follow_rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT following_id, status FROM {$wpdb->prefix}bn_follows
					 WHERE follower_id = %d
					   AND following_id IN ( {$row_ph} )",
					array_merge( array( $user_id ), $row_ids )
				)
			);
			$following   = array();
			foreach ( (array) $follow_rows as $follow_row ) {
				if ( 'approved' === $follow_row->status ) {
					$following[] = (int) $follow_row->following_id;
				} elseif ( 'pending' === $follow_row->status ) {
					$pending[] = (int) $follow_row->following_id;
				}
			}
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare

			foreach ( $rows as &$row ) {
				$row_id             = (int) ( $row->ID ?? 0 );
				$row->follow_status = in_array( $row_id, $following, true )
					? 'following'
					: ( in_array( $row_id, $pending, true ) ? 'requested' : 'unfollowed' );
			}
			unset( $row );
		}

		return $rows;
	}

	/**
	 * "This week" engagement stat block for the notifications sidebar.
	 *
	 * Returns the four week-over-week metrics the sidebar-this-week-stats
	 * part renders, plus the derived WoW delta + read-rate labels, so the
	 * template stays SQL-free. Each metric still passes through its
	 * buddynext_user_weekly_* filter first, letting a gamification plugin
	 * (wb-gamification) supply the canonical value before BN's inline COUNT
	 * runs as a fallback.
	 *
	 * @param int $user_id Viewer user ID. 0 returns an empty block.
	 * @return array{
	 *     notifications:int,
	 *     read:int,
	 *     new_followers:int,
	 *     engagement:int|null,
	 *     wow_delta_label:string,
	 *     wow_trend:string,
	 *     read_rate_label:string
	 * }
	 */
	public function weekly_stats( int $user_id ): array {
		$user_id = max( 0, $user_id );
		if ( 0 === $user_id ) {
			return array(
				'notifications'   => 0,
				'read'            => 0,
				'new_followers'   => 0,
				'engagement'      => 0,
				'wow_delta_label' => '',
				'wow_trend'       => 'flat',
				'read_rate_label' => '',
			);
		}

		$reactions_on = buddynext_feature_enabled( 'reactions' );
		$comments_on  = buddynext_feature_enabled( 'comments' );

		// The switches are in the key, so turning one on or off never serves a stale tally.
		return (array) $this->cache->get(
			'weekly-stats:' . $user_id . ':' . (int) $reactions_on . (int) $comments_on,
			WidgetCache::GROUP_USER,
			WidgetCache::TTL_USER,
			static function () use ( $user_id, $reactions_on, $comments_on ): array {
				global $wpdb;

				// Notifications received this week + the prior week (for the WoW
				// delta). Each metric goes through a buddynext_user_weekly_*
				// filter so a gamification plugin can replace BN's inline COUNT
				// with its canonical value. The default branch runs only when the
				// filter returns null (meaning: nobody overrode it).
				// The notification counts are the list's own rule (NotificationService::count_between()),
				// so a row the list hides (a lapsed learner's course notice) is not counted here either.
				$notifications = buddynext_service( 'notifications' );
				$week_ago      = time() - WEEK_IN_SECONDS;
				$notifs_7d     = apply_filters( 'buddynext_user_weekly_notifications_count', null, $user_id );
				if ( null === $notifs_7d ) {
					$notifs_7d = $notifications->count_between( $user_id, $week_ago );
				}
				$notifs_7d = (int) $notifs_7d;

				$notifs_prev_7d = apply_filters( 'buddynext_user_weekly_notifications_prev_count', null, $user_id );
				if ( null === $notifs_prev_7d ) {
					$notifs_prev_7d = $notifications->count_between( $user_id, $week_ago - WEEK_IN_SECONDS, $week_ago );
				}
				$notifs_prev_7d = (int) $notifs_prev_7d;

				$read_7d = apply_filters( 'buddynext_user_weekly_notifications_read_count', null, $user_id );
				if ( null === $read_7d ) {
					$read_7d = $notifications->count_between( $user_id, $week_ago, 0, true );
				}
				$read_7d = (int) $read_7d;

				$new_followers_7d = apply_filters( 'buddynext_user_weekly_followers_gained', null, $user_id );
				if ( null === $new_followers_7d ) {
					// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
					$new_followers_7d = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}bn_follows WHERE following_id = %d AND status = 'approved' AND created_at >= DATE_SUB( UTC_TIMESTAMP(), INTERVAL 7 DAY )", $user_id ) );
					// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				}
				$new_followers_7d = (int) $new_followers_7d;

				$engagement_in_7d = apply_filters( 'buddynext_user_weekly_engagement_received', null, $user_id );
				if ( null === $engagement_in_7d && ( $reactions_on || $comments_on ) ) {
					// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
					// Each count runs only while its feature is on; the tile names what it counted.
					$reactions_in_7d  = ! $reactions_on ? 0 : (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}bn_reactions r INNER JOIN {$wpdb->prefix}bn_posts p ON p.id = r.object_id WHERE r.object_type = 'post' AND p.user_id = %d AND r.user_id != %d AND r.created_at >= DATE_SUB( UTC_TIMESTAMP(), INTERVAL 7 DAY )", $user_id, $user_id ) );
					$comments_in_7d   = ! $comments_on ? 0 : (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}bn_comments c INNER JOIN {$wpdb->prefix}bn_posts p ON p.id = c.object_id WHERE c.object_type = 'post' AND p.user_id = %d AND c.user_id != %d AND c.is_deleted = 0 AND c.is_hidden = 0 AND c.created_at >= DATE_SUB( UTC_TIMESTAMP(), INTERVAL 7 DAY )", $user_id, $user_id ) );
					$engagement_in_7d = $reactions_in_7d + $comments_in_7d;
					// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				}
				// null = nothing to count (Reactions and Comments both off): the tile is omitted.
				$engagement_in_7d = null === $engagement_in_7d ? null : (int) $engagement_in_7d;

				// Week-over-week delta percent. Suppressed when prior-week is 0
				// (can't divide by zero, and "first week" deltas are misleading), and
				// when this week is 0: "0 notifications -100%" is correct arithmetic
				// that reads like something broke, on what is only a quiet week.
				$wow_delta_label = '';
				$wow_trend       = 'flat';
				if ( $notifs_prev_7d > 0 && $notifs_7d > 0 ) {
					$pct = (int) round( ( ( $notifs_7d - $notifs_prev_7d ) / $notifs_prev_7d ) * 100 );
					if ( 0 !== $pct ) {
						$wow_delta_label = ( $pct > 0 ? '+' : '' ) . $pct . '%';
						$wow_trend       = $pct > 0 ? 'up' : 'down';
					}
				}

				// Read-rate as a percent label. Empty when no notifs to read.
				$read_rate_label = '';
				if ( $notifs_7d > 0 ) {
					$read_rate_label = (int) round( ( $read_7d / $notifs_7d ) * 100 ) . '%';
				}

				return array(
					'notifications'   => $notifs_7d,
					'read'            => $read_7d,
					'new_followers'   => $new_followers_7d,
					'engagement'      => $engagement_in_7d,
					'wow_delta_label' => $wow_delta_label,
					'wow_trend'       => $wow_trend,
					'read_rate_label' => $read_rate_label,
				);
			}
		);
	}

	/**
	 * Up to N spaces relevant to the viewer.
	 *
	 * Logged-in viewers see joined spaces sorted by member count. Guests
	 * see top open spaces.
	 *
	 * @param int $user_id Viewer user ID. 0 = guest.
	 * @param int $limit   Max rows.
	 * @return array<int,object>
	 */
	public function joined_spaces( int $user_id, int $limit = 4 ): array {
		$user_id = max( 0, $user_id );
		$limit   = max( 1, min( $limit, 20 ) );
		$rows    = (array) $this->cache->get(
			WidgetCache::key_spaces( $user_id, $limit ),
			WidgetCache::GROUP_USER,
			WidgetCache::TTL_USER,
			static function () use ( $user_id, $limit ): array {
				global $wpdb;
				if ( $user_id > 0 ) {
					// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
					// Detect optional unread_count column on bn_space_members so the
					// sidebar can render an unread dot without breaking on schemas
					// that have not yet added the column. SHOW COLUMNS is cheap and
					// doesn't trip InnoDB transaction-DDL deadlocks the way
					// INFORMATION_SCHEMA can on shared test runners.
					$columns_cache_key = 'unread_count_col_exists';
					$has_unread        = wp_cache_get( $columns_cache_key, WidgetCache::GROUP_GLOBAL );
					if ( false === $has_unread ) {
						$row        = $wpdb->get_row(
							"SHOW COLUMNS FROM {$wpdb->prefix}bn_space_members LIKE 'unread_count'"
						);
						$has_unread = null !== $row ? 1 : 0;
						// cache-ttl-only: caches whether a COLUMN exists (SHOW COLUMNS). Schema introspection, correctly global, and it changes only on upgrade.
						wp_cache_set( $columns_cache_key, $has_unread, WidgetCache::GROUP_GLOBAL, HOUR_IN_SECONDS );
					}
					$has_unread = (bool) $has_unread;

					if ( $has_unread ) {
						$rows = $wpdb->get_results(
							$wpdb->prepare(
								'SELECT s.id, s.name, s.slug, s.member_count, s.avatar_url, sm.unread_count
								 FROM ' . $wpdb->prefix . 'bn_spaces s
								 INNER JOIN ' . $wpdb->prefix . 'bn_space_members sm
								   ON sm.space_id = s.id AND sm.user_id = %d AND sm.status = %s
								 ORDER BY s.member_count DESC
								 LIMIT %d',
								$user_id,
								'active',
								$limit
							)
						);
					} else {
						$rows = $wpdb->get_results(
							$wpdb->prepare(
								'SELECT s.id, s.name, s.slug, s.member_count, s.avatar_url
								 FROM ' . $wpdb->prefix . 'bn_spaces s
								 INNER JOIN ' . $wpdb->prefix . 'bn_space_members sm
								   ON sm.space_id = s.id AND sm.user_id = %d AND sm.status = %s
								 ORDER BY s.member_count DESC
								 LIMIT %d',
								$user_id,
								'active',
								$limit
							)
						);
					}
					// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				} else {
					// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
					$rows = $wpdb->get_results(
						$wpdb->prepare(
							'SELECT id, name, slug, member_count, avatar_url
							 FROM ' . $wpdb->prefix . 'bn_spaces
							 WHERE type = %s
							 ORDER BY member_count DESC
							 LIMIT %d',
							'open',
							$limit
						)
					);
					// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				}
				return is_array( $rows ) ? $rows : array();
			}
		);

		return $this->with_live_member_counts( $rows );
	}

	/**
	 * Put the current member count on rows read from the per-user cache.
	 *
	 * The cached rows hold which spaces the viewer is in, their names and order. The member count is
	 * the one field that other people change (every join and leave), and it cannot be cleared per viewer
	 * when someone joins a space of 100k members, so a viewer kept reading the number from the day the
	 * row was cached. One primary-key lookup on at most 20 ids reads it fresh.
	 *
	 * @param array<int,object> $rows Rows from the cache.
	 * @return array<int,object>
	 */
	private function with_live_member_counts( array $rows ): array {
		$ids = array_values( array_filter( array_map( static fn( $row ): int => is_object( $row ) ? (int) ( $row->id ?? 0 ) : 0, $rows ) ) );
		if ( empty( $ids ) ) {
			return $rows;
		}

		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		$live = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id, member_count FROM ' . $wpdb->prefix . 'bn_spaces WHERE id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')',
				$ids
			),
			OBJECT_K
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare

		foreach ( $rows as $i => $row ) {
			if ( is_object( $row ) && isset( $live[ (int) ( $row->id ?? 0 ) ] ) ) {
				$row               = clone $row;
				$row->member_count = (int) $live[ (int) $row->id ]->member_count;
				$rows[ $i ]        = $row;
			}
		}
		return $rows;
	}

	/**
	 * Fill the "people to follow" slots with a random-ish sample of members.
	 *
	 * This used to be `ORDER BY RAND()` over wp_users with two correlated NOT EXISTS
	 * subqueries — on the sidebar, which renders on EVERY logged-in page. RAND() cannot use
	 * an index: MySQL materialises the whole filtered set, stamps a random number on every
	 * row and filesorts the lot, in order to keep three of them. On a 100k-member community
	 * that is a full scan plus a filesort on the hottest path on the site, and it was masked
	 * only by a wp_cache the project explicitly forbids depending on — the standard is that
	 * everything must hold up with the object cache OFF.
	 *
	 * Instead: jump to a random point in the PRIMARY KEY and read forward. Both the range
	 * and the order come from the PK, so there is no filesort and the rows examined are
	 * bounded by the LIMIT rather than by the size of the community. When the random entry
	 * point lands near the end of the table — or in a run of members who are all excluded —
	 * it wraps to the start, so a member does not get an empty widget because of where the
	 * dice fell.
	 *
	 * This is a SAMPLE, not a shuffle. Two members can be offered the same faces, and the
	 * spread is only as even as the id space is dense. That is the right trade for a
	 * discovery widget: nobody can tell, and nobody should pay for a filesort of the whole
	 * community to make "people you might like" statistically pure.
	 *
	 * @param int             $user_id Viewer.
	 * @param int             $need    How many ids are still needed.
	 * @param array<int, int> $exclude Ids already spoken for (self + the FoF suggestions).
	 * @return array<int, int>
	 */
	private static function random_discovery_fill( int $user_id, int $need, array $exclude ): array {
		global $wpdb;

		if ( $need < 1 ) {
			return array();
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$max_id = (int) $wpdb->get_var( "SELECT MAX(ID) FROM {$wpdb->users}" );

		if ( $max_id < 1 ) {
			return array();
		}

		$start = wp_rand( 1, $max_id );
		$found = array();

		// Never suggest anyone in a block, mute or restrict relation with the viewer, either way.
		[ $relations, $relation_params ] = buddynext_service( 'privacy' )->block_exclude_sql( $user_id, 'u.ID', null, null );
		$relations                       = '' !== $relations ? $relations : '1 = 1';

		// The directory's own "who may be found" rule for this viewer (blocks either
		// way, hidden members, directory opt-out, awaiting approval, network scope),
		// so a member the directory hides is never offered as someone to follow.
		$discoverable = implode( ' AND ', \BuddyNext\Profile\MemberDirectoryService::exclusion_clauses( 'u.ID', $user_id ) );

		// Pass 1 reads forward from the random point; pass 2 wraps around to the start and
		// picks up whatever is still missing.
		foreach ( array( array( '>=', $start ), array( '<', $start ) ) as $pass ) {
			$still_need = $need - count( $found );

			if ( $still_need < 1 ) {
				break;
			}

			list( $op, $boundary ) = $pass;

			$skip    = array_values( array_unique( array_merge( $exclude, $found ) ) );
			$skip_ph = implode( ',', array_fill( 0, count( $skip ), '%d' ) );

			// $skip_ph is a counted "%d,..." list and $op is one of two literals chosen
			// here, never user input; every value is bound through the merged array.
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
			$ids = $wpdb->get_col(
				$wpdb->prepare(
					'SELECT u.ID
					 FROM ' . $wpdb->users . ' u
					 WHERE u.ID ' . $op . ' %d
					   AND u.ID NOT IN (' . $skip_ph . ')
					   AND ' . $discoverable . '
					   AND ' . $relations . '
					   AND NOT EXISTS (
						   SELECT 1 FROM ' . $wpdb->prefix . 'bn_follows f
						   WHERE f.follower_id = %d AND f.following_id = u.ID
					   )
					 ORDER BY u.ID ASC
					 LIMIT %d',
					array_merge(
						array( $boundary ),
						$skip,
						$relation_params,
						array( $user_id, $still_need )
					)
				)
			);
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

			$found = array_merge( $found, array_map( 'intval', (array) $ids ) );
		}

		return $found;
	}
}
