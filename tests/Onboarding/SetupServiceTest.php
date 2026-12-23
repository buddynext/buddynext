<?php
/**
 * get-setup-state and run-setup: what is missing is made once, the owner's choices stay,
 * a wrong value changes nothing, and only a site administrator gets in.
 *
 * @package BuddyNext\Tests\Onboarding
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Onboarding;

use BuddyNext\Onboarding\SetupService;
use BuddyNext\Tests\Abilities\AbilityParityTestCase;

/**
 * @covers \BuddyNext\Onboarding\SetupService
 * @covers \BuddyNext\Onboarding\SetupController
 */
class SetupServiceTest extends AbilityParityTestCase {

	protected function setUp(): void {
		parent::setUp();
		wp_set_current_user( $this->admin() );
		foreach ( array( 'site_name', 'brand_color', 'reg_mode', 'email_verify', 'private_community', 'setup_complete', 'page_activity', 'page_people', 'page_spaces' ) as $name ) {
			delete_option( 'buddynext_' . $name );
		}
		update_option( 'show_on_front', 'posts' );
		$this->set_permalink_structure( '/%postname%/' );
	}

	public function test_setup_makes_what_is_missing_and_a_second_run_changes_nothing(): void {
		$service = new SetupService();
		$this->assertFalse( $service->state()['complete'] );

		$input = array(
			'site_name'        => 'Oak Street Makers',
			'reg_mode'         => 'invite',
			'space_categories' => array( 'Woodwork', 'Ceramics' ),
			'front_page'       => true,
		);
		$dry = $service->run( $input, true );
		$this->assertNotEmpty( $dry['pages'] );
		$this->assertFalse( $dry['complete'] );
		$this->assertFalse( get_option( 'buddynext_site_name' ) );
		$this->assertSame( 0, (int) get_option( 'buddynext_page_activity', 0 ) );

		$done = $service->run( $input );
		$this->assertTrue( $done['complete'], wp_json_encode( $done['steps'] ) );
		$this->assertSame( $dry['pages'], $done['pages'] );
		$this->assertSame( array( 'site_name', 'reg_mode' ), $done['saved'] );
		$this->assertSame( array( 'Woodwork', 'Ceramics' ), $done['space_categories'] );
		$this->assertTrue( $done['front_page'] );
		$this->assertSame( 'invite', get_option( 'buddynext_reg_mode' ) );
		$this->assertSame( 'Oak Street Makers', get_option( 'blogname' ) );
		$this->assertSame( (int) get_option( 'buddynext_page_activity' ), (int) get_option( 'page_on_front' ) );
		$this->assertSame( '1', get_option( 'buddynext_setup_complete' ) );

		$pages = wp_count_posts( 'page' )->publish;
		$again = $service->run( array( 'site_name' => 'Another name', 'reg_mode' => 'open' ) + $input );
		$this->assertSame( array( 'site_name', 'reg_mode' ), $again['kept'] );
		$this->assertSame( array( array(), array(), array(), false, false ), array( $again['pages'], $again['saved'], $again['space_categories'], $again['menu'], $again['front_page'] ) );
		$this->assertSame( 'invite', get_option( 'buddynext_reg_mode' ) );
		$this->assertSame( 'Oak Street Makers', get_option( 'buddynext_site_name' ) );
		$this->assertSame( $pages, wp_count_posts( 'page' )->publish );
	}

	public function test_a_wrong_value_is_refused_and_changes_nothing(): void {
		foreach ( array( array( 'reg_mode' => 'everyone' ), array( 'brand_color' => 'blue-ish' ) ) as $bad ) {
			$answer = $this->rest( get_current_user_id(), 'POST', '/buddynext/v1/admin/setup', $bad + array( 'site_name' => 'X' ) );
			$this->assertSame( 400, $answer->get_status() );
		}
		$this->assertFalse( get_option( 'buddynext_site_name' ) );
		$this->assertSame( 0, (int) get_option( 'buddynext_page_activity', 0 ) );
	}

	public function test_only_a_site_administrator_gets_in(): void {
		foreach ( array( 0, self::factory()->user->create( array( 'role' => 'editor' ) ) ) as $viewer ) {
			$this->assertContains( $this->rest( $viewer, 'GET', '/buddynext/v1/admin/setup' )->get_status(), array( 401, 403 ) );
			$this->assertContains( $this->rest( $viewer, 'POST', '/buddynext/v1/admin/setup' )->get_status(), array( 401, 403 ) );
			$this->assertWPError( $this->run_ability( $viewer, 'buddynext/run-setup', array() ) );
		}
		$this->assertSame( 0, (int) get_option( 'buddynext_page_activity', 0 ) );
		$this->assertTrue( $this->run_ability( $this->admin(), 'buddynext/run-setup', array( 'reg_mode' => 'open' ) )['complete'] );
		$this->assertTrue( $this->run_ability( $this->admin(), 'buddynext/get-setup-state', array() )['complete'] );
	}
}
