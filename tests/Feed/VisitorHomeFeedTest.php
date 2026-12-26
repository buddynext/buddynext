<?php
/**
 * The home feed never speaks to a signed-out visitor as if they were a member.
 *
 * @package BuddyNext\Tests
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Feed;

use BuddyNext\Core\Installer;
use BuddyNext\Core\PageRouter;
use WP_UnitTestCase;

/**
 * @coversNothing Covers templates/feed/home.php.
 */
class VisitorHomeFeedTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		Installer::run();
	}

	public function tear_down(): void {
		unset( $_GET['filter'] );
		parent::tear_down();
	}

	private function render( int $viewer, string $mode, string $filter = 'for-you' ): string {
		update_option( 'buddynext_reg_mode', $mode );
		update_option( 'users_can_register', 'closed' === $mode ? '0' : '1' );
		wp_set_current_user( $viewer );
		$_GET['filter'] = $filter;
		ob_start();
		buddynext_get_template( 'feed/home.php', array( 'current_user_id' => $viewer ) );
		return (string) ob_get_clean();
	}

	public function test_visitor_gets_no_personal_tabs_and_a_way_in(): void {
		foreach ( array( 'for-you', 'following', 'network', 'spaces' ) as $filter ) {
			$html = $this->render( 0, 'open', $filter );
			$this->assertStringNotContainsString( 'buddynext/feed-tabs', $html, $filter );
			$this->assertStringContainsString( 'No posts yet', $html, $filter );
			$this->assertStringContainsString( 'Join the community', $html, $filter );
		}
	}

	public function test_visitor_is_not_offered_a_closed_door(): void {
		foreach ( array( 'closed', 'invite' ) as $mode ) {
			$html = $this->render( 0, $mode );
			$this->assertStringNotContainsString( 'Join the community', $html, $mode );
			$this->assertStringContainsString( 'Sign in', $html, $mode );
		}
	}

	public function test_feed_as_the_front_page_shows_a_visitor_explore(): void {
		$page = self::factory()->post->create( array( 'post_type' => 'page' ) );
		update_option( 'buddynext_page_activity', $page );
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $page );
		$pending = new \ReflectionProperty( PageRouter::class, 'pending_render' );
		foreach ( array(
			'feed/explore.php' => 0,
			'feed/home.php'    => self::factory()->user->create(),
		) as $template => $viewer ) {
			wp_set_current_user( $viewer );
			$this->go_to( home_url( '/' ) );
			$router = new PageRouter();
			$router->dispatch_hub_template();
			$this->assertSame( $template, $pending->getValue( $router )[1] );
		}
	}

	public function test_member_keeps_the_tabs(): void {
		$html = $this->render( self::factory()->user->create(), 'open', 'following' );
		$this->assertStringContainsString( 'data-filter="network"', $html );
		$this->assertStringContainsString( 'following anyone yet', $html );
	}
}
