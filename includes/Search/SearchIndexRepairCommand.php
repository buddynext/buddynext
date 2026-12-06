<?php
/**
 * WP-CLI: remove search index rows whose object is gone.
 *
 * @package BuddyNext\Search
 */

declare( strict_types=1 );

namespace BuddyNext\Search;

use BuddyNext\Core\ObjectLabels;
use WP_CLI;

/**
 * Walks bn_search_index and removes every row whose object no longer exists.
 *
 * Search already drops such a row when it meets one (SearchService::drop_gone_objects()),
 * so this is for an owner who wants the whole index clean at once, after a bulk delete
 * that skipped the owning plugin's hooks. Existence is the same ObjectLabels answer search
 * uses: a type whose owner is off or cannot tell (null) is never touched. Keyset batches,
 * one existence read per type per batch.
 */
class SearchIndexRepairCommand {

	/**
	 * Index rows read per batch.
	 */
	private const BATCH = 500;

	/**
	 * Remove search index rows whose content no longer exists.
	 *
	 * ## OPTIONS
	 *
	 * [--type=<type>]
	 * : Only check one object type (discussion, job, listing, event, post, space, user).
	 *
	 * [--dry-run]
	 * : Count what would be removed without deleting anything.
	 *
	 * ## EXAMPLES
	 *
	 *     wp buddynext repair-search-index --dry-run
	 *     wp buddynext repair-search-index --type=discussion
	 *
	 * @param array $args       Positional args (unused - WP-CLI signature).
	 * @param array $assoc_args Associative args.
	 * @return void
	 */
	public function __invoke( array $args, array $assoc_args ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- WP-CLI signature.
		$dry_run = isset( $assoc_args['dry-run'] );
		$type    = sanitize_key( (string) ( $assoc_args['type'] ?? '' ) );
		$result  = self::run( $type, $dry_run );

		foreach ( $result['by_type'] as $object_type => $count ) {
			WP_CLI::log( sprintf( '%s: %d', $object_type, $count ) );
		}
		WP_CLI::success(
			sprintf(
				'%s %d of %d checked row(s).',
				$dry_run ? 'Would remove' : 'Removed',
				$result['removed'],
				$result['checked']
			)
		);
	}

	/**
	 * Walk the index and remove (or count) rows whose object is gone.
	 *
	 * @param string $type    Object type to check, or '' for all.
	 * @param bool   $dry_run Count only.
	 * @return array{checked:int, removed:int, by_type:array<string,int>}
	 */
	public static function run( string $type = '', bool $dry_run = false ): array {
		global $wpdb;

		$index   = $wpdb->prefix . 'bn_search_index';
		$after   = 0;
		$checked = 0;
		$removed = 0;
		$by_type = array();

		do {
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $index is the prefixed table name.
			$rows = '' === $type
				? $wpdb->get_results( $wpdb->prepare( "SELECT id, object_type, object_id FROM {$index} WHERE id > %d ORDER BY id ASC LIMIT %d", $after, self::BATCH ), ARRAY_A )
				: $wpdb->get_results( $wpdb->prepare( "SELECT id, object_type, object_id FROM {$index} WHERE object_type = %s AND id > %d ORDER BY id ASC LIMIT %d", $type, $after, self::BATCH ), ARRAY_A );
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

			$rows    = (array) $rows;
			$fetched = count( $rows );
			if ( ! $fetched ) {
				break;
			}
			$after    = (int) end( $rows )['id'];
			$checked += $fetched;

			// Answers are per request; drop the last batch's so a long walk keeps flat memory.
			ObjectLabels::flush();
			ObjectLabels::prime( array_map( static fn( array $r ): array => array( self::existence_type( $r ), (int) $r['object_id'] ), $rows ) );

			$gone = array();
			foreach ( $rows as $row ) {
				if ( false === ObjectLabels::exists( self::existence_type( $row ), (int) $row['object_id'] ) ) {
					$gone[]                         = (int) $row['id'];
					$by_type[ $row['object_type'] ] = ( $by_type[ $row['object_type'] ] ?? 0 ) + 1;
				}
			}

			$removed += count( $gone );
			if ( $gone && ! $dry_run ) {
				$placeholders = implode( ', ', array_fill( 0, count( $gone ), '%d' ) );
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- counted "%d, ..." list, every id bound.
				$wpdb->query( $wpdb->prepare( "DELETE FROM {$index} WHERE id IN ( {$placeholders} )", ...$gone ) );
			}
		} while ( self::BATCH === $fetched );

		if ( $removed && ! $dry_run ) {
			wp_cache_delete( 'search_object_types', SearchService::CACHE_GROUP );
		}

		return array(
			'checked' => $checked,
			'removed' => $removed,
			'by_type' => $by_type,
		);
	}

	/**
	 * The ObjectLabels type for an index row (a 'member' row is a user).
	 *
	 * @param array<string,mixed> $row Index row.
	 * @return string
	 */
	private static function existence_type( array $row ): string {
		return 'member' === $row['object_type'] ? 'user' : (string) $row['object_type'];
	}
}
