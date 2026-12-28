<?php // phpcs:disable WordPress.Files.FileName.NotHyphenatedLowercase,WordPress.Files.FileName.InvalidClassFileName -- PSR-4 naming.
/**
 * Minimal Jetonomy tables for tests that run on the Jetonomy stand-ins.
 *
 * @package BuddyNext\Tests\Support
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Support;

/**
 * The stand-in Jetonomy classes make the bridge believe Jetonomy is active, so it reads
 * Jetonomy's tables. A test that reaches those reads creates these in set_up() and drops
 * them in tear_down(): inside a test they are TEMPORARY tables, which outlive the test
 * that made them until dropped.
 */
trait JetonomyShadowTables {

	/**
	 * Without the real Jetonomy, the bridge reads discussion title/content/author from
	 * jt_posts, a table this plugin doesn't ship: minimal shadow tables stand in.
	 */
	private function create_jetonomy_shadow_tables(): void {
		if ( ! self::jetonomy_stand_in() ) {
			return;
		}
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query(
			"CREATE TABLE IF NOT EXISTS {$wpdb->prefix}jt_posts (
				id BIGINT UNSIGNED NOT NULL,
				space_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				author_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				slug VARCHAR(200) NOT NULL DEFAULT '',
				title TEXT NULL,
				content_plain LONGTEXT NULL,
				is_private TINYINT(1) NOT NULL DEFAULT 0,
				is_anonymous TINYINT(1) NOT NULL DEFAULT 0,
				reply_count INT NOT NULL DEFAULT 0,
				vote_score INT NOT NULL DEFAULT 0,
				is_sticky TINYINT(1) NOT NULL DEFAULT 0,
				is_closed TINYINT(1) NOT NULL DEFAULT 0,
				is_resolved TINYINT(1) NOT NULL DEFAULT 0,
				accepted_reply_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
				status VARCHAR(20) NOT NULL DEFAULT 'publish',
				PRIMARY KEY (id)
			) DEFAULT CHARSET=utf8mb4"
		);
		// Real Jetonomy forums carry join_policy; another test's shadow table may lack it, so the
		// temporary table is remade each time. DROP and CREATE TEMPORARY do not commit; an ALTER would.
		$wpdb->query( "DROP TEMPORARY TABLE IF EXISTS {$wpdb->prefix}jt_spaces" );
		$wpdb->query(
			"CREATE TABLE IF NOT EXISTS {$wpdb->prefix}jt_spaces (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				slug VARCHAR(200) NOT NULL DEFAULT '',
				title VARCHAR(200) NOT NULL DEFAULT '',
				visibility VARCHAR(20) NOT NULL DEFAULT 'public',
				join_policy VARCHAR(20) NOT NULL DEFAULT 'open',
				author_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				status VARCHAR(20) NOT NULL DEFAULT 'active',
				PRIMARY KEY (id)
			) DEFAULT CHARSET=utf8mb4"
		);
		$wpdb->query(
			"CREATE TABLE IF NOT EXISTS {$wpdb->prefix}jt_replies (
				id BIGINT UNSIGNED NOT NULL,
				post_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				author_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				content LONGTEXT NULL,
				content_plain LONGTEXT NULL,
				is_private TINYINT(1) NOT NULL DEFAULT 0,
				is_anonymous TINYINT(1) NOT NULL DEFAULT 0,
				parent_id BIGINT UNSIGNED NULL,
				is_accepted TINYINT(1) NOT NULL DEFAULT 0,
				status VARCHAR(20) NOT NULL DEFAULT 'publish',
				PRIMARY KEY (id)
			) DEFAULT CHARSET=utf8mb4"
		);
		$wpdb->query(
			"CREATE TABLE IF NOT EXISTS {$wpdb->prefix}jt_space_members (
				space_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				source VARCHAR(20) NOT NULL DEFAULT 'manual',
				PRIMARY KEY (space_id, user_id)
			) DEFAULT CHARSET=utf8mb4"
		);
		// Topic lists read each topic's tags, and a forum join reads its approved request:
		// both tables ship with every Jetonomy, so the stand-in has them too.
		$wpdb->query(
			"CREATE TABLE IF NOT EXISTS {$wpdb->prefix}jt_tags (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				name VARCHAR(255) NOT NULL DEFAULT '',
				slug VARCHAR(255) NOT NULL DEFAULT '',
				PRIMARY KEY (id)
			) DEFAULT CHARSET=utf8mb4"
		);
		$wpdb->query(
			"CREATE TABLE IF NOT EXISTS {$wpdb->prefix}jt_post_tags (
				post_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				tag_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				PRIMARY KEY (post_id, tag_id)
			) DEFAULT CHARSET=utf8mb4"
		);
		$wpdb->query(
			"CREATE TABLE IF NOT EXISTS {$wpdb->prefix}jt_join_requests (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				space_id BIGINT UNSIGNED NOT NULL,
				user_id BIGINT UNSIGNED NOT NULL,
				status VARCHAR(20) NOT NULL DEFAULT 'pending',
				reviewed_by BIGINT UNSIGNED NULL,
				reviewed_at DATETIME NULL,
				PRIMARY KEY (id),
				UNIQUE KEY space_user_status (space_id, user_id, status)
			) DEFAULT CHARSET=utf8mb4"
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Drop the tables create_jetonomy_shadow_tables() made.
	 */
	private function drop_jetonomy_shadow_tables(): void {
		if ( ! self::jetonomy_stand_in() ) {
			return;
		}
		global $wpdb;
		foreach ( array( 'jt_posts', 'jt_spaces', 'jt_replies', 'jt_space_members', 'jt_tags', 'jt_post_tags', 'jt_join_requests' ) as $table ) {
			$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}{$table}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
	}

	/**
	 * Whether the stand-in Jetonomy is loaded (the real plugin ships its own tables).
	 */
	private static function jetonomy_stand_in(): bool {
		return property_exists( '\\Jetonomy\\Models\\Space', 'rows' );
	}
}
