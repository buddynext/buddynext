<?php // phpcs:disable WordPress.Files.FileName.NotHyphenatedLowercase,WordPress.Files.FileName.InvalidClassFileName -- PSR-4 naming used throughout this plugin.
/**
 * A fresh site's first hour tells the owner the truth (card 10570368213).
 *
 * The wizard's registration step kept on its default wrote no option row, so Get
 * Started still listed "Registration & login" as not done; the starter space the
 * installer seeds counted as "Create your first space"; and the Community menu was
 * placed only in a location whose key contained "primary", which Reign's menu-1
 * does not.
 *
 * @package BuddyNext\Tests\Onboarding
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Onboarding;

use BuddyNext\Admin\SetupChecklist;
use BuddyNext\Core\Installer;
use BuddyNext\Onboarding\SetupWizard;
use WP_UnitTestCase;

/**
 * Wizard default save, seeded space, menu location.
 *
 * @covers \BuddyNext\Onboarding\SetupWizard::save_settings
 * @covers \BuddyNext\Admin\SetupChecklist::steps
 */
class FirstHourTruthTest extends WP_UnitTestCase {

	/**
	 * Menu locations registered before the test.
	 *
	 * @var array<string, string>
	 */
	private array $locations_before = array();

	/**
	 * Schema in place.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();
		Installer::run();
		$this->locations_before = get_registered_nav_menus();
	}

	/**
	 * Put the menu locations back as they were.
	 *
	 * @return void
	 */
	public function tear_down(): void {
		global $_wp_registered_nav_menus;
		$_wp_registered_nav_menus = $this->locations_before; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- restore the registry the test changed.
		remove_theme_mod( 'nav_menu_locations' );
		parent::tear_down();
	}

	/**
	 * The checklist row with this key.
	 *
	 * @param string $key Step key.
	 * @return array<string, mixed>
	 */
	private function step( string $key ): array {
		foreach ( SetupChecklist::steps() as $step ) {
			if ( $key === $step['key'] ) {
				return $step;
			}
		}
		$this->fail( "No checklist step {$key}." );
	}

	/**
	 * BuddyNext turns on without MediaVerse, and no setup step asks for a companion that is off.
	 *
	 * @return void
	 */
	public function test_mediaverse_is_optional(): void {
		$this->assertSame( '', get_file_data( dirname( __DIR__, 2 ) . '/buddynext.php', array( 'r' => 'Requires Plugins' ) )['r'], 'WordPress refuses to activate BuddyNext when this header names a store plugin.' );
		$this->assertNotContains( 'mediaverse', array_column( SetupChecklist::steps(), 'key' ) );
	}

	/**
	 * Keeping the registered default in the wizard still records the owner's choice.
	 *
	 * @return void
	 */
	public function test_wizard_default_choice_marks_registration_done(): void {
		global $wpdb;
		delete_option( 'buddynext_reg_mode' );
		register_setting( 'buddynext_registration', 'buddynext_reg_mode', array( 'default' => 'open' ) );

		$this->assertFalse( $this->step( 'registration' )['done'], 'Fresh install: registration is not done yet.' );

		( new SetupWizard() )->save_settings( array( 'reg_mode' => 'open' ) );

		$row = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", 'buddynext_reg_mode' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$this->assertSame( 'open', $row, 'The default choice wrote no option row.' );
		$this->assertTrue( $this->step( 'registration' )['done'], 'Get Started still says registration is not done.' );

		unregister_setting( 'buddynext_registration', 'buddynext_reg_mode' );
	}

	/**
	 * The starter space the installer seeds is not the owner's first space; a real one is.
	 *
	 * @return void
	 */
	public function test_seeded_space_does_not_count_as_first_space(): void {
		global $wpdb;
		$wpdb->query( "DELETE FROM {$wpdb->prefix}bn_spaces" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$owner = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$row   = array(
			'name'     => 'Open Discussion',
			'slug'     => Installer::SEEDED_SPACE_SLUG,
			'type'     => 'open',
			'owner_id' => $owner,
		);
		$wpdb->insert( $wpdb->prefix . 'bn_spaces', $row ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery

		$this->assertFalse( $this->step( 'space' )['done'], 'The seeded starter space counted as the owner\'s first space.' );

		$row['name'] = 'Book Club';
		$row['slug'] = 'book-club';
		$wpdb->insert( $wpdb->prefix . 'bn_spaces', $row ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery

		$this->assertTrue( $this->step( 'space' )['done'], 'A space the owner created does not count.' );
	}

	/**
	 * Build the Community menu through the wizard's own method.
	 *
	 * @param array<string, string> $locations Theme locations to register.
	 * @return int Menu id.
	 */
	private function build_menu( array $locations ): int {
		register_nav_menus( $locations );
		$page = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
			)
		);
		update_option( 'buddynext_page_activity', $page );
		$method = new \ReflectionMethod( SetupWizard::class, 'create_community_menu' );
		$method->invoke( new SetupWizard() );
		return (int) wp_get_nav_menu_object( 'Community' )->term_id;
	}

	/**
	 * A main-menu location named by its label (Reign: menu-1, "Primary - Logged in users") gets the menu.
	 *
	 * @return void
	 */
	public function test_menu_goes_to_a_location_labelled_primary(): void {
		$menu = $this->build_menu(
			array(
				'footer-menu' => 'Footer',
				'menu-1'      => 'Primary - Logged in users',
			)
		);

		$this->assertSame( $menu, get_nav_menu_locations()['menu-1'] ?? 0, 'The Community menu missed the theme\'s main header location.' );
		$this->assertArrayNotHasKey( 'footer-menu', get_nav_menu_locations() );
	}

	/**
	 * With no main-looking location nothing is assigned: a plugin's login widget or
	 * a footer is never a home for the community menu, and BuddyNext's own
	 * buddynext-community location is never a target.
	 *
	 * @return void
	 */
	public function test_menu_is_not_placed_without_a_main_location(): void {
		$this->build_menu(
			array(
				'pmpro-login-widget' => 'Log In Widget',
				'footer-menu'        => 'Footer',
			)
		);

		$this->assertSame( array(), array_filter( get_nav_menu_locations() ), 'The Community menu was placed in a non-header location.' );
	}

	/**
	 * A location the owner already filled is never replaced.
	 *
	 * @return void
	 */
	public function test_menu_never_replaces_an_owner_menu(): void {
		$owner_menu = wp_create_nav_menu( 'Owner menu' );
		set_theme_mod( 'nav_menu_locations', array( 'menu-1' => $owner_menu ) );

		$this->build_menu( array( 'menu-1' => 'Primary - Logged in users' ) );

		$this->assertSame( $owner_menu, get_nav_menu_locations()['menu-1'] ?? 0 );
	}
}
