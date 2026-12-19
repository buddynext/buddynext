<?php
/**
 * Demo people carry no website or social link.
 *
 * @package BuddyNext\Tests\Admin
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Admin;

use BuddyNext\Core\Installer;
use BuddyNext\Demo\DemoDataService;

/**
 * A made-up address (https://alexrivera.example) never resolves, and a made-up
 * handle on a real network can open a stranger's account, so the demo seeds no
 * link of either kind.
 */
class DemoDataNoDeadLinksTest extends \WP_UnitTestCase {

	public function test_demo_members_seed_no_links(): void {
		Installer::run();
		$result = ( new DemoDataService() )->seed();
		$this->assertNotEmpty( $result );

		global $wpdb;
		$seeded = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}bn_profile_values" );
		$this->assertGreaterThan( 0, $seeded, 'The demo fills profile fields.' );

		$links = $wpdb->get_results(
			"SELECT f.field_key, v.value FROM {$wpdb->prefix}bn_profile_values v
			INNER JOIN {$wpdb->prefix}bn_profile_fields f ON f.id = v.field_id
			WHERE ( f.field_key = 'website' OR f.field_key LIKE 'social\\_%' OR v.value LIKE 'http%' ) AND v.value <> ''",
			ARRAY_A
		);
		$this->assertSame( array(), $links, 'A demo member was given a website or social link.' );
	}
}
