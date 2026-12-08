<?php
/**
 * A deep-link submenu entry (License) is the highlighted one on the tab it opens.
 *
 * @package BuddyNext\Tests\Admin
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Admin;


/**
 * @covers \BuddyNext\Admin\AdminHub::filter_submenu_file
 */
class AdminHubSubmenuHighlightTest extends \WP_UnitTestCase {

	public function tear_down(): void {
		unset( $_GET['page'], $_GET['tab'], $GLOBALS['submenu'][ 'buddynext' ] );
		parent::tear_down();
	}

	public function test_the_entry_naming_this_page_and_tab_is_highlighted(): void {
		$license = esc_url( admin_url( 'admin.php?page=buddynext&tab=license' ) );
		$GLOBALS['submenu'][ 'buddynext' ] = array(
			array( 'Home', 'manage_options', 'buddynext' ),
			array( 'License', 'manage_options', $license ),
		);
		$hub = new \BuddyNext\Admin\AdminHub();

		$_GET['page'] = 'buddynext';
		$_GET['tab']  = 'license';
		$this->assertSame( $license, $hub->filter_submenu_file( null ) );

		$_GET['tab'] = 'overview';
		$this->assertNull( $hub->filter_submenu_file( null ), 'Another tab keeps what core resolved.' );
	}
}
