<?php // phpcs:disable WordPress.Files.FileName.NotHyphenatedLowercase,WordPress.Files.FileName.InvalidClassFileName -- PSR-4 naming used throughout this plugin.
/**
 * The Explore pulse counts members without scanning usermeta.
 *
 * @package BuddyNext\Tests\Feed
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Feed;

use BuddyNext\Core\Installer;
use BuddyNext\Feed\ExploreService;
use WP_UnitTestCase;

/**
 * count_users() LIKE-scans every usermeta row once per role, so the request that rebuilds the
 * pulse paid for the whole user table. The member figure now comes from core's stored count.
 *
 * @covers \BuddyNext\Feed\ExploreService::pulse
 */
class ExplorePulseCountTest extends WP_UnitTestCase {

	/**
	 * The rebuild runs no usermeta role scan, and the figure matches the real count.
	 *
	 * @return void
	 */
	public function test_pulse_member_count_skips_the_usermeta_role_scan(): void {
		if ( is_multisite() ) {
			$this->markTestSkipped( 'Multisite keeps count_users(): the stored count is network-wide.' );
		}
		Installer::install_schema();
		self::factory()->user->create_many( 3 );
		wp_update_user_counts();
		delete_transient( 'buddynext_explore_pulse' );

		$queries = array();
		$spy     = static function ( $sql ) use ( &$queries ) {
			$queries[] = $sql;
			return $sql;
		};
		add_filter( 'query', $spy );
		$pulse = ( new ExploreService() )->pulse();
		remove_filter( 'query', $spy );

		$scans = array_filter( $queries, static fn( $sql ) => false !== stripos( $sql, 'meta_value` LIKE' ) );
		$this->assertSame( array(), array_values( $scans ), 'pulse() ran a usermeta role scan' );
		$this->assertSame( (int) count_users()['total_users'], $pulse['members'] );
	}
}
