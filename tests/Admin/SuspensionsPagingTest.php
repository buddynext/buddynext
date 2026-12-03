<?php
/**
 * The Suspensions tab pages through every active suspension (card 10570663043, large-site gap).
 *
 * @package BuddyNext\Tests\Admin
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Admin;

use BuddyNext\Admin\ModerationQueue;
use BuddyNext\Core\Installer;
use BuddyNext\Moderation\ModerationService;

/**
 * get_active_suspensions() capped at 100 rows with no way past them, so on a site with more suspended members the
 * rest could not be seen or lifted from wp-admin, and the count badge said 100. The tab now pages 50 at a time
 * with the shared admin paginator and counts with COUNT(*).
 *
 * @covers \BuddyNext\Moderation\ModerationService::get_active_suspensions
 * @covers \BuddyNext\Moderation\ModerationService::count_active_suspensions
 * @covers \BuddyNext\Admin\ModerationQueue::render_suspensions
 */
class SuspensionsPagingTest extends \WP_UnitTestCase {

	/**
	 * 160 active suspensions, plus one lifted and one expired that must not count.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();
		Installer::run();
		global $wpdb;
		$table = $wpdb->prefix . 'bn_user_suspensions';
		$wpdb->query( "DELETE FROM {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- test table name.
		for ( $i = 1; $i <= 160; $i++ ) {
			$wpdb->insert( $table, array( 'user_id' => 900000 + $i, 'suspended_by' => 0, 'reason' => "Row {$i}" ) );
		}
		$wpdb->insert( $table, array( 'user_id' => 1, 'suspended_by' => 0, 'lifted_at' => gmdate( 'Y-m-d H:i:s' ) ) );
		$wpdb->insert( $table, array( 'user_id' => 2, 'suspended_by' => 0, 'expires_at' => gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ) ) );
	}

	/**
	 * Leave no request state behind.
	 *
	 * @return void
	 */
	public function tear_down(): void {
		unset( $_GET['sus_page'] );
		parent::tear_down();
	}

	/**
	 * Every active row is reachable, once each, newest first.
	 *
	 * @return void
	 */
	public function test_pages_reach_every_active_suspension(): void {
		$service = new ModerationService();
		$this->assertSame( 160, $service->count_active_suspensions() );

		$seen = array();
		for ( $offset = 0; $offset < 200; $offset += 50 ) {
			foreach ( $service->get_active_suspensions( 50, $offset ) as $row ) {
				$seen[] = $row['id'];
			}
		}
		$this->assertCount( 160, $seen );
		$this->assertCount( 160, array_unique( $seen ), 'A row showed on two pages.' );
		$sorted = $seen;
		rsort( $sorted );
		$this->assertSame( $sorted, $seen, 'Pages are not newest first.' );
	}

	/**
	 * The tab shows the full count, the last page's rows, and the shared paginator.
	 *
	 * @return void
	 */
	public function test_tab_shows_the_total_and_the_last_page(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$_GET['sus_page'] = '4';

		ob_start();
		( new ModerationQueue() )->render_suspensions();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( '<span class="bn-ss-count">160</span>', $html, 'The count badge stopped at the page size.' );
		$this->assertSame( 10, substr_count( $html, 'Row ' ), 'Page 4 of 160 at 50 a page holds 10 rows.' );
		$this->assertStringContainsString( 'Row 10<', $html );
		$this->assertStringContainsString( 'class="bn-pagination"', $html );
		$this->assertStringContainsString( 'rel="prev"', $html );
	}
}
