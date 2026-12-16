<?php
/**
 * A member who blocked someone and opens their profile is told so, with the
 * way to undo it; the blocked member opening the blocker's profile still gets
 * a plain not-found, which says nothing about the block.
 *
 * @package BuddyNext\Tests\Core
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Core;

use BuddyNext\Core\HeadMeta;
use BuddyNext\Core\Installer;
use BuddyNext\Core\PageRouter;

/**
 * @covers \BuddyNext\Core\PageRouter::dispatch_hub_template
 */
class BlockedProfilePageTest extends \WP_UnitTestCase {

	private int $blocker = 0;
	private int $blocked = 0;

	public function set_up(): void {
		parent::set_up();
		Installer::run();
		HeadMeta::reset();
		global $wp_rewrite;
		$wp_rewrite->set_permalink_structure( '/%postname%/' );
		( new PageRouter() )->register_rewrites();
		flush_rewrite_rules();

		$this->blocker = (int) self::factory()->user->create( array( 'user_login' => 'qa_blocker_rb', 'display_name' => 'Rita Blocker' ) );
		$this->blocked = (int) self::factory()->user->create( array( 'user_login' => 'qa_blocked_tt', 'display_name' => 'Tom Target' ) );
		$this->assertTrue( buddynext_service( 'blocks' )->block( $this->blocker, $this->blocked ) );
	}

	public function tear_down(): void {
		global $wp_rewrite;
		$wp_rewrite->set_permalink_structure( '' );
		HeadMeta::reset();
		parent::tear_down();
	}

	/**
	 * Open a profile as a member; answer the inner template queued for render ('' when none).
	 *
	 * @param int    $viewer Viewing member.
	 * @param string $slug   Profile slug.
	 * @return string
	 */
	private function open_profile( int $viewer, string $slug ): string {
		wp_set_current_user( $viewer );
		$this->go_to( home_url( "/members/{$slug}/" ) );
		$router = new PageRouter();
		ob_start();
		$router->dispatch_hub_template();
		ob_end_clean();
		$pending = ( new \ReflectionProperty( PageRouter::class, 'pending_render' ) )->getValue( $router );
		return is_array( $pending ) ? (string) $pending[1] : '';
	}

	public function test_the_blocker_is_told_they_blocked_the_member(): void {
		$this->assertSame( 'parts/blocked-member.php', $this->open_profile( $this->blocker, 'qa_blocked_tt' ) );

		ob_start();
		buddynext_get_template( 'parts/blocked-member.php', array( 'user_id' => $this->blocked ) );
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'You blocked Tom Target', $html );
		$this->assertStringContainsString( '#bn-settings-relations', $html, 'Links to where the block is undone.' );
	}

	public function test_the_blocked_member_gets_a_plain_not_found(): void {
		$this->assertSame( '', $this->open_profile( $this->blocked, 'qa_blocker_rb' ) );
		$this->assertTrue( is_404() );
	}
}
