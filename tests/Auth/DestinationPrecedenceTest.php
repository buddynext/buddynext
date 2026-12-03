<?php
/**
 * After login / After onboarding against the page a member came from.
 *
 * @package BuddyNext\Tests\Auth
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Auth;

use BuddyNext\Auth\AuthController;
use BuddyNext\Core\PageRouter;
use BuddyNext\Core\RedirectSettings;

/**
 * Owner ruling 2026-12-03 (cards 10549957108, 10550079463): a specific deep link wins;
 * a generic return (home page, a main hub page) goes to the owner's setting.
 *
 * @covers \BuddyNext\Core\PageRouter::is_generic_destination
 */
class DestinationPrecedenceTest extends \WP_UnitTestCase {

	/**
	 * Owner settings: After login /blogs/, After onboarding /welcome/.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();
		update_option( RedirectSettings::OPT_LOGIN, home_url( '/blogs/' ) );
		update_option( RedirectSettings::OPT_ONBOARDING, home_url( '/welcome/' ) );
	}

	/**
	 * Clear the referrer.
	 *
	 * @return void
	 */
	public function tear_down(): void {
		unset( $_SERVER['HTTP_REFERER'], $_REQUEST['_wp_http_referer'] );
		parent::tear_down();
	}

	/**
	 * The REST login resolver (private) for a request.
	 *
	 * @param string $requested redirect_to.
	 * @param int    $user_id   Member signing in.
	 * @return string
	 */
	private function login_to( string $requested, int $user_id ): string {
		$m = new \ReflectionMethod( AuthController::class, 'safe_destination' );
		$m->setAccessible( true );

		return (string) $m->invoke( null, $requested, $user_id );
	}

	/**
	 * Generic pages: the home page and the main hubs.
	 *
	 * @return array<string, array{0: string}>
	 */
	public function generic_pages(): array {
		return array(
			'home'          => array( 'home' ),
			'activity'      => array( 'activity' ),
			'people'        => array( 'people' ),
			'spaces'        => array( 'spaces' ),
			'notifications' => array( 'notifications' ),
			'messages'      => array( 'messages' ),
		);
	}

	/**
	 * URL of a named generic page.
	 *
	 * @param string $name Name.
	 * @return string
	 */
	private function generic_url( string $name ): string {
		return 'home' === $name ? home_url( '/' ) : (string) call_user_func( array( PageRouter::class, $name . '_url' ) );
	}

	/**
	 * Login with no return page goes to After login.
	 *
	 * @return void
	 */
	public function test_login_without_a_return_page_uses_the_setting(): void {
		$this->assertSame( home_url( '/blogs/' ), $this->login_to( '', self::factory()->user->create() ) );
	}

	/**
	 * Login with a deep link goes there.
	 *
	 * @return void
	 */
	public function test_login_deep_link_wins(): void {
		$this->assertSame( home_url( '/spaces/book-club/' ), $this->login_to( home_url( '/spaces/book-club/' ), self::factory()->user->create() ) );
	}

	/**
	 * A link with a query is specific, even on the home page or a hub (a plain permalink, a filtered directory).
	 *
	 * @return array<string, array{0: string}>
	 */
	public function specific_links_with_a_query(): array {
		return array(
			'plain permalink'     => array( '/?p=42' ),
			'filtered directory'  => array( 'people?type=coach' ),
			'hub with a tab'      => array( 'spaces?tab=mine' ),
		);
	}

	/**
	 * Resolve a fixture path ("people?type=coach" is the people hub plus that query).
	 *
	 * @param string $path Fixture.
	 * @return string
	 */
	private function query_url( string $path ): string {
		if ( '/' === $path[0] ) {
			return home_url( $path );
		}
		list( $hub, $query ) = explode( '?', $path, 2 );

		return call_user_func( array( PageRouter::class, $hub . '_url' ) ) . '?' . $query;
	}

	/**
	 * Login back to a specific link with a query.
	 *
	 * @dataProvider specific_links_with_a_query
	 * @param string $path Fixture.
	 * @return void
	 */
	public function test_login_link_with_a_query_wins( string $path ): void {
		$url = $this->query_url( $path );
		$this->assertFalse( PageRouter::is_generic_destination( $url ) );
		$this->assertSame( $url, $this->login_to( $url, self::factory()->user->create() ) );
	}

	/**
	 * Onboarding back to a specific link with a query.
	 *
	 * @dataProvider specific_links_with_a_query
	 * @param string $path Fixture.
	 * @return void
	 */
	public function test_onboarding_link_with_a_query_wins( string $path ): void {
		$url = $this->query_url( $path );
		$u   = self::factory()->user->create();
		AuthController::remember_signup_return( $u, $url );
		$this->assertSame( $url, AuthController::take_signup_return( $u, RedirectSettings::onboarding( '' ) ) );
	}

	/**
	 * Tracking and one-shot keys that do not make a landing page specific.
	 *
	 * @return array<string, array{0: string}>
	 */
	public function noise_queries(): array {
		$rows = array();
		foreach ( array( 'utm_source=x', 'utm_campaign=y', 'fbclid=abc', 'gclid=abc', 'msclkid=abc', 'ref=email', 'invite=tok', 'key=k', 'autologin=1', '_wpnonce=n', 'redirect_to=%2Fx%2F', 'action=logout', 'loggedout=true', 'utm_source=x&fbclid=y' ) as $q ) {
			$rows[ $q ] = array( $q );
		}
		return $rows;
	}

	/**
	 * A hub reached through a tracking or one-shot link is still the hub.
	 *
	 * @dataProvider noise_queries
	 * @param string $query Query string.
	 * @return void
	 */
	public function test_tracking_and_one_shot_keys_stay_generic( string $query ): void {
		foreach ( array( home_url( '/' ), PageRouter::people_url() ) as $hub ) {
			$url = $hub . '?' . $query;
			$this->assertTrue( PageRouter::is_generic_destination( $url ), $url );
			$this->assertSame( home_url( '/blogs/' ), $this->login_to( $url, self::factory()->user->create() ), $url );
		}
	}

	/**
	 * The stored signup return keeps the real filter but never a tracking or one-shot key.
	 *
	 * @return void
	 */
	public function test_stored_return_drops_tracking_and_one_shot_keys(): void {
		$u = self::factory()->user->create();
		AuthController::remember_signup_return( $u, home_url( '/spaces/book-club/?tab=files&invite=tok&utm_source=x&_wpnonce=n&key=k&autologin=1' ) );
		$this->assertSame( home_url( '/spaces/book-club/?tab=files' ), AuthController::take_signup_return( $u, 'fallback' ) );
	}

	/**
	 * Login with an explicit generic return goes to After login.
	 *
	 * @dataProvider generic_pages
	 * @param string $name Generic page.
	 * @return void
	 */
	public function test_login_generic_return_uses_the_setting( string $name ): void {
		$this->assertSame( home_url( '/blogs/' ), $this->login_to( $this->generic_url( $name ), self::factory()->user->create() ) );
	}

	/**
	 * An administrator keeps the page they asked for.
	 *
	 * @return void
	 */
	public function test_admin_keeps_their_destination(): void {
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->assertSame( PageRouter::activity_url(), $this->login_to( PageRouter::activity_url(), $admin ) );
	}

	/**
	 * A generic referrer is not a return page; a specific one is.
	 *
	 * @return void
	 */
	public function test_referrer_return_is_only_a_specific_page(): void {
		$_SERVER['HTTP_REFERER'] = PageRouter::people_url();
		$this->assertSame( '', AuthController::referer_destination() );
		$_SERVER['HTTP_REFERER'] = home_url( '/spaces/book-club/' );
		$this->assertSame( home_url( '/spaces/book-club/' ), AuthController::referer_destination() );
	}

	/**
	 * wp-login.php: a member's generic return goes to After login, a deep link is kept.
	 *
	 * @return void
	 */
	public function test_wp_login_member_generic_return_uses_the_setting(): void {
		$member = get_user_by( 'id', self::factory()->user->create() );
		$this->assertSame( home_url( '/blogs/' ), RedirectSettings::filter_login_redirect( PageRouter::spaces_url(), PageRouter::spaces_url(), $member ) );
		$this->assertSame( home_url( '/p/9/' ), RedirectSettings::filter_login_redirect( home_url( '/p/9/' ), home_url( '/p/9/' ), $member ) );
	}

	/**
	 * Onboarding with no remembered page goes to After onboarding.
	 *
	 * @return void
	 */
	public function test_onboarding_without_a_return_page_uses_the_setting(): void {
		$this->assertSame( home_url( '/welcome/' ), AuthController::take_signup_return( self::factory()->user->create(), RedirectSettings::onboarding( '' ) ) );
	}

	/**
	 * Onboarding with a remembered deep link goes there.
	 *
	 * @return void
	 */
	public function test_onboarding_deep_link_wins(): void {
		$u = self::factory()->user->create();
		AuthController::remember_signup_return( $u, home_url( '/spaces/book-club/' ) );
		$this->assertSame( home_url( '/spaces/book-club/' ), AuthController::take_signup_return( $u, RedirectSettings::onboarding( '' ) ) );
	}

	/**
	 * Onboarding with a remembered generic page goes to After onboarding, and the page is forgotten.
	 *
	 * @dataProvider generic_pages
	 * @param string $name Generic page.
	 * @return void
	 */
	public function test_onboarding_generic_return_uses_the_setting( string $name ): void {
		$u = self::factory()->user->create();
		AuthController::remember_signup_return( $u, $this->generic_url( $name ) );
		$this->assertSame( home_url( '/welcome/' ), AuthController::take_signup_return( $u, RedirectSettings::onboarding( '' ) ) );
		$this->assertSame( '', (string) get_user_meta( $u, AuthController::SIGNUP_RETURN_META, true ) );
	}
}
