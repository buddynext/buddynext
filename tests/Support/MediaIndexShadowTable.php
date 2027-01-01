<?php // phpcs:disable WordPress.Files.FileName.NotHyphenatedLowercase,WordPress.Files.FileName.InvalidClassFileName -- PSR-4 naming.
/**
 * A minimal WPMediaVerse media index for tests that swap in a stand-in repository.
 *
 * @package BuddyNext\Tests\Support
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Support;

/**
 * Library search asks MediaVerse's index which held members have media, in SQL. With a
 * stand-in repository there is no index, so a test that searches the library creates this
 * one with its own rows. Inside a test it is a TEMPORARY table, dropped in tear_down().
 */
trait MediaIndexShadowTable {

	/**
	 * Whether this test made the table (a real MediaVerse ships its own).
	 *
	 * @var bool
	 */
	private bool $media_index_made = false;

	/**
	 * Create the index with one row per [media_id => author].
	 *
	 * @param array<int,int> $authors Media id => author id.
	 */
	private function create_media_index( array $authors ): void {
		global $wpdb;
		$table = $wpdb->prefix . 'mvs_media_index';
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) === $table ) {
			return;
		}
		$wpdb->query( "CREATE TABLE {$table} ( id BIGINT UNSIGNED NOT NULL, post_author BIGINT UNSIGNED NOT NULL DEFAULT 0, PRIMARY KEY (id), KEY post_author (post_author) )" );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$this->media_index_made = true;
		foreach ( $authors as $id => $author ) {
			$wpdb->insert( $table, array( 'id' => $id, 'post_author' => $author ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		}
	}

	/**
	 * Drop the index this test made.
	 */
	private function drop_media_index(): void {
		global $wpdb;
		if ( $this->media_index_made ) {
			$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}mvs_media_index" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$this->media_index_made = false;
		}
	}
}
