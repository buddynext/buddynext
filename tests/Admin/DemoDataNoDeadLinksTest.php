<?php
/**
 * Demo people carry no website or social link.
 *
 * @package BuddyNext\Tests\Admin
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Admin;

use BuddyNext\Demo\DemoDataService;

/**
 * A made-up address (https://alexrivera.example) never resolves, and a made-up
 * handle on a real network can open a stranger's account, so the demo seeds no
 * link of either kind.
 */
class DemoDataNoDeadLinksTest extends \WP_UnitTestCase {

	public function test_demo_members_seed_no_links(): void {
		$members = ( new \ReflectionClassConstant( DemoDataService::class, 'MEMBERS' ) )->getValue();
		array_walk_recursive(
			$members,
			function ( $value, $key ): void {
				$this->assertDoesNotMatchRegularExpression( '#^https?://#i', (string) $value, "Demo member field {$key} is a link." );
			}
		);

		$source = (string) file_get_contents( BUDDYNEXT_DIR . 'includes/Demo/DemoDataService.php' );
		$this->assertDoesNotMatchRegularExpression( "#'(website|social_[a-z]+)'\\s*=>#", $source, 'The seeder writes no website or social field.' );
	}
}
