<?php
/**
 * The phone bottom bar on partner pages.
 *
 * @package BuddyNext
 */

namespace BuddyNext\Tests\Nav;

use BuddyNext\Nav\PartnerMobileBar;

/**
 * Partner pages get the bar; the owner's front page, ordinary pages and full-screen lessons do not.
 */
class PartnerMobileBarTest extends \WP_UnitTestCase {

	/**
	 * Whether the bar is added on the current request.
	 */
	private function added(): bool {
		$bar = new PartnerMobileBar();
		$bar->maybe_add();
		return false !== has_action( 'wp_footer', array( $bar, 'render' ) );
	}

	/**
	 * Pages, routes, the owner's switch and the front page.
	 */
	public function test_only_partner_pages_get_the_bar(): void {
		$events = self::factory()->post->create( array( 'post_type' => 'page', 'post_content' => '<!-- wp:eventonomy/calendar /-->' ) );
		$plain  = self::factory()->post->create( array( 'post_type' => 'page', 'post_content' => 'About our events.' ) );

		$this->go_to( get_permalink( $events ) );
		$this->assertTrue( $this->added() );
		$this->go_to( get_permalink( $plain ) );
		$this->assertFalse( $this->added() );

		set_query_var( 'learnomy_route', 'course' );
		$this->assertTrue( $this->added() );
		update_option( 'buddynext_integration_learnomy_nav', '0' );
		$this->assertFalse( $this->added(), 'Navigation switched off for this plugin.' );

		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $events );
		$this->go_to( home_url( '/' ) );
		$this->assertFalse( $this->added(), 'The front page is the owner\'s own.' );
	}

	/**
	 * A full-screen lesson owns the whole screen.
	 */
	public function test_a_full_screen_lesson_has_no_bar(): void {
		$this->go_to( home_url( '/' ) );
		set_query_var( 'learnomy_route', 'lesson' );
		$bar = new PartnerMobileBar();
		$bar->maybe_add();
		apply_filters( 'learnomy_distraction_free_route', false, 'lesson' );
		$this->assertNotFalse( has_action( 'wp_footer', array( $bar, 'render' ) ) );
		apply_filters( 'learnomy_distraction_free_route', true, 'lesson' );
		$this->assertFalse( has_action( 'wp_footer', array( $bar, 'render' ) ) );
	}
}
