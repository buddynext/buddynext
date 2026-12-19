<?php
/**
 * Tests that all bn_* tables are created by the Installer.
 *
 * @package BuddyNext\Tests\Core
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Core;

use BuddyNext\Core\Installer;
use BuddyNext\Core\PluginIsolation;

/**
 * Installer test suite.
 *
 * @covers \BuddyNext\Core\Installer
 */
class InstallerTest extends \WP_UnitTestCase {

	/**
	 * Run the installer before each test.
	 */
	public function set_up(): void {
		parent::set_up();
		Installer::run();
	}

	/**
	 * Verify each bn_* table exists after Installer::run().
	 *
	 * WP test suite converts CREATE TABLE → CREATE TEMPORARY TABLE so
	 * SHOW TABLES LIKE cannot find them. SELECT 1 produces a DB error
	 * only when the table is absent, which is what we assert on.
	 *
	 * @dataProvider table_provider
	 * @param string $table Unprefixed table name.
	 */
	public function test_table_exists( string $table ): void {
		global $wpdb;

		$full = $wpdb->prefix . $table;

		$wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->get_results( "SELECT 1 FROM `{$full}` LIMIT 1" );
		$last_error = $wpdb->last_error;
		$wpdb->suppress_errors( false );

		$this->assertEmpty( $last_error, "Table {$table} should exist after Installer::run(). DB error: {$last_error}" );
	}

	/**
	 * Verify that bn_posts has the content_warning and content_warning_type columns.
	 */
	public function test_posts_has_content_warning_columns(): void {
		global $wpdb;

		$table = $wpdb->prefix . 'bn_posts';

		$wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->get_results( "SELECT content_warning, content_warning_type FROM `{$table}` LIMIT 1" );
		$last_error = $wpdb->last_error;
		$wpdb->suppress_errors( false );

		$this->assertEmpty( $last_error, "bn_posts must have content_warning and content_warning_type columns. DB error: {$last_error}" );
	}

	/**
	 * Leave no drop-in behind: the default is isolation off.
	 */
	public function tear_down(): void {
		Installer::remove_mu_plugin();
		parent::tear_down();
	}

	// ── mu-plugin lifecycle ───────────────────────────────────────────────────

	/**
	 * Test that install_mu_plugin() writes the isolation file.
	 */
	public function test_install_mu_plugin_creates_file(): void {
		update_option( PluginIsolation::OPTION_ENABLED, '1', true );
		// Use a temp dir to avoid writing to real mu-plugins during tests.
		$tmp_dir = sys_get_temp_dir() . '/bn_test_mu_' . uniqid();
		mkdir( $tmp_dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir

		// Override WP_CONTENT_DIR by filtering the path inside install_mu_plugin.
		// Since we can't redefine the constant, test via the file system directly.
		// Call the method and verify it wrote something.
		\BuddyNext\Core\Installer::install_mu_plugin();
		$path = WP_CONTENT_DIR . '/mu-plugins/buddynext-isolation.php';

		// Only assert the file exists if mu-plugins dir is writable.
		if ( is_dir( WP_CONTENT_DIR . '/mu-plugins' ) ) {
			// phpcs:disable WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			$file_content = file_get_contents( $path );
			// phpcs:enable WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			$this->assertFileExists( $path );
			$this->assertStringContainsString( 'buddynext_mu_is_bn_request', $file_content );
			// Verify the correct people slug option key is embedded, not the old members key.
			$this->assertStringContainsString( 'buddynext_slug_people', $file_content );
		} else {
			$this->markTestSkipped( 'mu-plugins directory not writable in test environment' );
		}
	}

	/**
	 * Test that remove_mu_plugin() deletes the isolation file.
	 */
	public function test_remove_mu_plugin_deletes_file(): void {
		$path = WP_CONTENT_DIR . '/mu-plugins/buddynext-isolation.php';
		if ( ! is_dir( WP_CONTENT_DIR . '/mu-plugins' ) ) {
			$this->markTestSkipped( 'mu-plugins directory not writable in test environment' );
			return;
		}

		// Ensure the file exists first.
		update_option( PluginIsolation::OPTION_ENABLED, '1', true );
		\BuddyNext\Core\Installer::install_mu_plugin();
		$this->assertFileExists( $path );

		\BuddyNext\Core\Installer::remove_mu_plugin();
		$this->assertFileDoesNotExist( $path );
	}

	/**
	 * Route isolation is off by default: no drop-in is written, and a copy left
	 * from earlier is removed, so nothing loads on every request for no work.
	 */
	public function test_isolation_off_keeps_no_drop_in(): void {
		$path = WP_CONTENT_DIR . '/mu-plugins/buddynext-isolation.php';
		if ( ! is_dir( WP_CONTENT_DIR . '/mu-plugins' ) ) {
			$this->markTestSkipped( 'mu-plugins directory not writable in test environment' );
		}

		update_option( PluginIsolation::OPTION_ENABLED, '1', true );
		Installer::install_mu_plugin();
		$this->assertFileExists( $path );

		update_option( PluginIsolation::OPTION_ENABLED, '0', true );
		Installer::maybe_refresh_mu_plugin();
		$this->assertFileDoesNotExist( $path, 'An admin load removes the copy while isolation is off.' );

		Installer::install_mu_plugin();
		$this->assertFileDoesNotExist( $path, 'Activation writes nothing while isolation is off.' );
	}

	/**
	 * A ZIP update of a site that configured isolation under the old default-ON
	 * build keeps isolation on, and run() leaves its drop-in in place.
	 */
	public function test_upgrade_with_a_strip_list_keeps_the_drop_in(): void {
		$path = WP_CONTENT_DIR . '/mu-plugins/buddynext-isolation.php';
		if ( ! is_dir( WP_CONTENT_DIR . '/mu-plugins' ) ) {
			$this->markTestSkipped( 'mu-plugins directory not writable in test environment' );
		}

		Installer::remove_mu_plugin();
		delete_option( PluginIsolation::OPTION_ENABLED );
		update_option( PluginIsolation::OPTION_STRIP, array( 'hello-dolly/hello.php' ), false );

		Installer::run();

		$this->assertSame( '1', get_option( PluginIsolation::OPTION_ENABLED ) );
		$this->assertFileExists( $path );
	}

	/**
	 * Provides unprefixed table names to test_table_exists().
	 *
	 * @return array<int, array{string}>
	 */
	public static function table_provider(): array {
		return array_map(
			fn( string $t ) => array( $t ),
			array(
				'bn_follows',
				'bn_connections',
				'bn_blocks',
				'bn_posts',
				'bn_bookmarks',
				'bn_shares',
				'bn_spaces',
				'bn_space_members',
				'bn_space_categories',
				'bn_notifications',
				'bn_notification_prefs',
				'bn_email_templates',
				'bn_email_log',
				'bn_verify_tokens',
				'bn_reactions',
				'bn_comments',
				'bn_hashtags',
				'bn_post_hashtags',
				'bn_hashtag_follows',
				'bn_search_index',
				'bn_webhook_log',
				// DM tables (bn_conversations, bn_conversation_participants,
				// bn_messages, bn_message_reactions) deliberately removed —
				// DM is owned by WPMediaVerse per 14-wpmediaverse-bridge spec.
				// bn_activity_log is retired (Installer::LEGACY_TABLES).
				// BLOCK 1 additions.
				'bn_user_suspensions',
				'bn_appeals',
				'bn_space_bans',
				'bn_outbound_webhooks',
				'bn_outbound_webhook_log',
			)
		);
	}

	/**
	 * The memory Site Health test is registered and returns a recommendation
	 * below the floor, good at/above it, and good for an unlimited (-1) limit.
	 *
	 * Runs in a separate process: the cases lower memory_limit via ini_set, and
	 * PHP refuses to set it below the process's current usage - so in the full
	 * suite (a long-lived process that has grown past 128M) the low cases would
	 * silently not apply and read as the ambient limit. A fresh process keeps
	 * ini_set('128M') effective and the test order-independent.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 * @return void
	 */
	public function test_site_health_memory_test(): void {
		$original = ini_get( 'memory_limit' );

		$cases = array(
			'128M'  => 'recommended',
			'256M'  => 'recommended',
			'512M'  => 'good',
			'1024M' => 'good',
			'-1'    => 'good',
		);
		foreach ( $cases as $limit => $expected ) {
			@ini_set( 'memory_limit', $limit ); // phpcs:ignore WordPress.PHP.IniSet.memory_limit_Disallowed -- test-only, restored below.
			$result = Installer::site_health_memory_test();
			$this->assertSame( $expected, $result['status'], "memory_limit {$limit}" );
			$this->assertSame( 'buddynext_memory', $result['test'] );
		}

		@ini_set( 'memory_limit', (string) $original ); // phpcs:ignore WordPress.PHP.IniSet.memory_limit_Disallowed -- restore.

		$tests = apply_filters( 'site_status_tests', array( 'direct' => array() ) );
		$this->assertArrayHasKey( 'buddynext_memory', $tests['direct'] );
	}
}
