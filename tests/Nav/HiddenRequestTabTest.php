<?php
/**
 * A hidden Connections or Followers tab still opens for its owner while requests wait.
 *
 * @package BuddyNext\Tests\Nav
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Nav;

use BuddyNext\Core\PageRouter;
use BuddyNext\Nav\NavContext;
use BuddyNext\Nav\NavRegistry;

/**
 * Card 10579845986 (Zoho #43170): with the Connections tab hidden in Settings >
 * Navigation, the "wants to connect" bell link opened a 404, so the member could not
 * accept the request. The tab stays hidden (no strip tab, no metric pill, not in the
 * REST tabs); only its route answers, and only for its owner with requests waiting.
 *
 * @covers \BuddyNext\Nav\NavOverrides::apply_nav_items
 * @covers \BuddyNext\Nav\ResolvedNav::routable_ids
 * @covers \BuddyNext\Core\PageRouter::is_unknown_tab
 */
class HiddenRequestTabTest extends \WP_UnitTestCase {

	private int $owner;
	private int $other;

	public function set_up(): void {
		parent::set_up();
		$this->owner = (int) self::factory()->user->create();
		$this->other = (int) self::factory()->user->create();
		update_option(
			'buddynext_nav_overrides_profile',
			array(
				'connections' => array( 'hidden' => 1 ),
				'followers'   => array( 'hidden' => 1 ),
			)
		);
		NavRegistry::instance()->reset();
	}

	public function tear_down(): void {
		delete_option( 'buddynext_nav_overrides_profile' );
		NavRegistry::instance()->reset();
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/**
	 * Run the router gate for a profile tab as a viewer.
	 *
	 * @param int    $viewer Viewer id (0 = guest).
	 * @param string $tab    Tab slug.
	 * @return bool
	 */
	private function unknown( int $viewer, string $tab ): bool {
		wp_set_current_user( $viewer );
		NavRegistry::instance()->reset();
		set_query_var( 'bn_profile_action', $tab );
		$method = new \ReflectionMethod( PageRouter::class, 'is_unknown_tab' );
		return (bool) $method->invoke( new PageRouter(), 'people', array( 'user_id' => $this->owner ) );
	}

	public function test_hidden_tabs_without_requests_stay_unknown(): void {
		$this->assertTrue( $this->unknown( $this->owner, 'connections' ) );
		$this->assertTrue( $this->unknown( $this->owner, 'followers' ) );
	}

	public function test_owner_with_a_connection_request_reaches_the_hidden_tab(): void {
		$this->assertTrue( true === buddynext_service( 'connections' )->send_request( $this->other, $this->owner ) );

		$this->assertFalse( $this->unknown( $this->owner, 'connections' ), 'The owner opens their request list.' );
		$this->assertTrue( $this->unknown( $this->other, 'connections' ), 'Another member still gets a 404.' );
		$this->assertTrue( $this->unknown( 0, 'connections' ), 'A guest still gets a 404.' );
		$this->assertTrue( $this->unknown( $this->owner, 'followers' ), 'Only the tab with requests opens.' );
	}

	public function test_owner_with_a_follow_request_reaches_the_hidden_followers_tab(): void {
		global $wpdb;
		$wpdb->insert(
			$wpdb->prefix . 'bn_follows',
			array(
				'follower_id'  => $this->other,
				'following_id' => $this->owner,
				'status'       => 'pending',
			)
		);

		$this->assertFalse( $this->unknown( $this->owner, 'followers' ) );
		$this->assertTrue( $this->unknown( $this->other, 'followers' ) );
	}

	public function test_a_route_only_tab_is_drawn_nowhere(): void {
		buddynext_service( 'connections' )->send_request( $this->other, $this->owner );
		wp_set_current_user( $this->owner );
		$nav = buddynext_nav( new NavContext( 'profile', $this->owner, $this->owner ) );

		$drawn = array();
		foreach ( $nav->layer( 'primary' ) as $item ) {
			$drawn[] = $item->id;
			foreach ( $item->children as $child ) {
				$drawn[] = $child->id;
			}
		}
		foreach ( $nav->layer( 'metric' ) as $item ) {
			$drawn[] = $item->id;
		}

		$this->assertNotContains( 'connections', $drawn, 'No tab, sub-tab or metric pill: the REST tabs read these layers too.' );
		$this->assertContains( 'connections', $nav->routable_ids() );
	}

	public function test_my_connections_link_drops_when_the_tab_is_hidden(): void {
		$method = new \ReflectionMethod( \BuddyNext\Nav\UserLinks::class, 'core_url' );
		$this->assertSame( '', $method->invoke( null, '#bn-connections', $this->owner ) );

		delete_option( 'buddynext_nav_overrides_profile' );
		$this->assertNotSame( '', $method->invoke( null, '#bn-connections', $this->owner ) );
	}
}
