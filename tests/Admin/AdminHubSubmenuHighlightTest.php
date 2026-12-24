<?php
/**
 * A deep-link submenu entry (License) is the highlighted one on the tab it opens, and
 * names the browser title; any other tab of a section lights that section's entry.
 *
 * @package BuddyNext\Tests\Admin
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Admin;


/**
 * @covers \BuddyNext\Admin\AdminHub::filter_submenu_file
 * @covers \BuddyNext\Admin\AdminHub::filter_admin_title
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
		$this->assertSame( 'buddynext', $hub->filter_submenu_file( null ), 'Another tab of the page lights its section entry (Home).' );
	}

	public function test_a_section_tab_without_its_own_entry_lights_the_section(): void {
		$settings = esc_url( admin_url( 'admin.php?page=buddynext-settings&tab=general' ) );
		$GLOBALS['submenu'][ 'buddynext' ] = array(
			array( 'Home', 'manage_options', 'buddynext' ),
			array( 'Settings', 'manage_options', $settings ),
		);
		$_GET['page'] = 'buddynext-settings';
		$_GET['tab']  = 'ai';
		$this->assertSame( $settings, ( new \BuddyNext\Admin\AdminHub() )->filter_submenu_file( null ) );

		$_GET['page'] = 'some-other-plugin';
		$this->assertNull( ( new \BuddyNext\Admin\AdminHub() )->filter_submenu_file( null ), 'A page that is not ours keeps what core resolved.' );
	}

	public function test_a_deep_link_tab_is_titled_after_its_own_entry(): void {
		$GLOBALS['submenu'][ 'buddynext' ] = array(
			array( 'Home', 'manage_options', 'buddynext' ),
			array( 'License', 'manage_options', esc_url( admin_url( 'admin.php?page=buddynext&tab=license' ) ) ),
		);
		$hub          = new \BuddyNext\Admin\AdminHub();
		$_GET['page'] = 'buddynext';
		$_GET['tab']  = 'license';
		$this->assertSame( 'License &lsaquo; Site &#8212; WordPress', $hub->filter_admin_title( 'Get Started &lsaquo; Site &#8212; WordPress', 'Get Started' ) );

		$_GET['tab'] = 'home';
		$this->assertSame( 'Get Started &lsaquo; Site &#8212; WordPress', $hub->filter_admin_title( 'Get Started &lsaquo; Site &#8212; WordPress', 'Get Started' ), 'A tab with no entry of its own keeps its section title.' );
	}

	/**
	 * A tab on another section's page lights the group it is listed under, not the page's first entry.
	 */
	public function test_every_tab_lights_its_group(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$groups = new \ReflectionMethod( \BuddyNext\Admin\AdminHub::class, 'visible_groups' );
		$group  = new \ReflectionMethod( \BuddyNext\Admin\AdminHub::class, 'tab_group' );
		$tabs   = new \ReflectionProperty( \BuddyNext\Admin\AdminHub::class, 'tabs' );
		$before = $tabs->getValue();
		// Tab registrars only boot in wp-admin.
		buddynext_service( 'admin_settings' )->register();
		foreach ( array( 'ModerationQueue', 'AppearanceTab', 'ToolsTab', 'RolesTab', 'AnnouncementsAdmin', 'ActivityAdmin' ) as $screen ) {
			$screen = 'BuddyNext\\Admin\\' . $screen;
			( new $screen() )->register();
		}
		$listed = $groups->invoke( null );
		$this->assertNotEmpty( $listed );
		$GLOBALS['submenu']['buddynext'] = array_map( static fn( array $entry ): array => array( $entry['label'], 'read', esc_url( $entry['url'] ) ), array_values( $listed ) );

		$checked = 0;
		foreach ( \BuddyNext\Admin\AdminHub::sections() as $key => $section ) {
			foreach ( \BuddyNext\Admin\AdminHub::get_tabs( (string) $key ) as $slug => $tab ) {
				$own = $listed[ $group->invoke( null, (string) $key, $tab ) ] ?? null;
				if ( null === $own ) {
					continue;
				}
				$_GET['page'] = $section['slug'];
				$_GET['tab']  = $slug;
				$this->assertSame( esc_url( $own['url'] ), ( new \BuddyNext\Admin\AdminHub() )->filter_submenu_file( null ), $key . ' > ' . $slug );
				++$checked;
			}
		}
		$tabs->setValue( null, $before );
		$this->assertGreaterThan( 10, $checked );
	}
}
