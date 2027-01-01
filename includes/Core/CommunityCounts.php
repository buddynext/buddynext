<?php
/**
 * BuddyNext — the community's headline counts, one definition each.
 *
 * Explore's pulse, the Community Admin overview and the Insights tab (with Pro's
 * suite below it) each counted members, Spaces and posts their own way, so one
 * site read 264, 262 and 264 members, and 37, 40 and 43 Spaces. Every surface
 * that shows one of these totals reads it here. Callers cache.
 *
 * @package BuddyNext\Core
 * @since   1.3.1
 */

declare( strict_types=1 );

namespace BuddyNext\Core;

use BuddyNext\Profile\MemberDirectoryService;

/**
 * Members, Spaces and posts, counted the same way everywhere.
 */
final class CommunityCounts {

	/**
	 * Members anyone may find: the member directory's rule as a guest sees it
	 * (not awaiting approval, not hidden by moderation, not "Only me", not opted
	 * out of the directory; on a network, members of the main site).
	 *
	 * @return int
	 */
	public static function members(): int {
		global $wpdb;
		$where = implode( ' AND ', MemberDirectoryService::exclusion_clauses( 'u.ID', 0 ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- gate-ok: $where is literal SQL from MemberDirectoryService::exclusion_clauses() (ints only, no request value), and SQL fragments cannot be prepared; callers cache.
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->users} u WHERE {$where}" );
	}

	/**
	 * Spaces that are open: not archived, nor inside an archived one.
	 *
	 * @return int
	 */
	public static function spaces(): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- callers cache.
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}bn_spaces WHERE " . \BuddyNext\Spaces\SpaceService::not_archived_sql() ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- predicate without values.
	}

	/**
	 * Published posts (no drafts, scheduled, pending, under-review or deleted rows),
	 * optionally only those published since a UTC time.
	 *
	 * @param string $since_utc 'Y-m-d H:i:s' UTC lower bound, or '' for all time.
	 * @return int
	 */
	public static function posts( string $since_utc = '' ): int {
		global $wpdb;
		if ( '' === $since_utc ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- callers cache.
			return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}bn_posts WHERE status = 'published'" );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- callers cache.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}bn_posts WHERE status = 'published' AND created_at >= %s", $since_utc ) );
	}
}
