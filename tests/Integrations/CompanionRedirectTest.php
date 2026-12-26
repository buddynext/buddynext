<?php
/**
 * A companion installed from our wizard never opens its own setup over it.
 *
 * @package BuddyNext\Tests
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Integrations;

use BuddyNext\Integrations\CompanionInstaller;
use WP_UnitTestCase;

/**
 * Covers CompanionInstaller::defuse_activation_redirect().
 */
class CompanionRedirectTest extends WP_UnitTestCase {

	/**
	 * Both kinds of flag are cleared: WB Gamification keeps an option, the others a transient.
	 *
	 * @return void
	 */
	public function test_option_and_transient_flags_are_cleared(): void {
		update_option( 'wb_gam_pending_setup_redirect', '1' );
		set_transient( 'wb_listora_show_wizard_redirect', 1, 60 );

		$defuse = new \ReflectionMethod( CompanionInstaller::class, 'defuse_activation_redirect' );
		$defuse->invoke( null, 'wb-gamification/wb-gamification.php' );
		$defuse->invoke( null, 'wb-listora/wb-listora.php' );

		$this->assertFalse( get_option( 'wb_gam_pending_setup_redirect' ) );
		$this->assertFalse( get_transient( 'wb_listora_show_wizard_redirect' ) );
	}
}
