<?php
/**
 * Everything under /settings/ sends a guest to log in, whichever hub renders it.
 *
 * Pro's Settings > Membership tab is routed to the membership hub, not the settings
 * hub, so a gate keyed on hub names let a guest open it (1.3.2 smoke walk). Pro is not
 * loaded here, so the tests serve a guest-readable Free hub (People) under /settings/:
 * the same shape, a hub guests may open rendering a settings tab.
 *
 * @package BuddyNext\Tests\Core
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Core;

use BuddyNext\Core\PageRouter;

/**
 * The guest gate reads the request path as well as the hub.
 */
class SettingsPathGuestGateTest extends \WP_UnitTestCase {

	/**
	 * Request path saved before each test.
	 *
	 * @var string
	 */
	private string $request = '';

	public function set_up(): void {
		parent::set_up();
		global $wp;
		$this->request = (string) ( $wp->request ?? '' );
		wp_set_current_user( 0 );
		add_filter( 'wp_redirect', array( $this, 'stop_at_redirect' ), 1 );
	}

	public function tear_down(): void {
		global $wp;
		$wp->request = $this->request;
		remove_filter( 'wp_redirect', array( $this, 'stop_at_redirect' ), 1 );
		set_query_var( 'bn_hub', '' );
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/**
	 * Turn the redirect into an exception so the router's exit never runs.
	 *
	 * @param string $location Redirect target.
	 * @return string
	 * @throws \RuntimeException Always.
	 */
	public function stop_at_redirect( $location ) {
		throw new \RuntimeException( 'redirect:' . $location );
	}

	/**
	 * Run the hub dispatcher for a path and hub; answer the redirect target, or '' when none.
	 *
	 * @param string $path Request path.
	 * @param string $hub  Hub key.
	 * @return string
	 */
	private function dispatch( string $path, string $hub ): string {
		global $wp;
		$wp->request = $path;
		set_query_var( 'bn_hub', $hub );
		ob_start();
		try {
			( new PageRouter() )->dispatch_hub_template();
		} catch ( \RuntimeException $e ) {
			ob_end_clean();
			return 0 === strpos( $e->getMessage(), 'redirect:' ) ? substr( $e->getMessage(), 9 ) : '';
		}
		ob_end_clean();
		return '';
	}

	public function test_a_guest_on_an_add_on_settings_tab_is_sent_to_log_in_and_back(): void {
		$to = $this->dispatch( 'settings/membership', 'people' );
		$this->assertStringContainsString( 'redirect_to=', $to, 'A guest on /settings/membership/ is sent to log in.' );
		$this->assertStringContainsString( rawurlencode( home_url( user_trailingslashit( 'settings/membership' ) ) ), $to, 'The login returns them to the tab.' );
	}

	public function test_a_member_on_the_same_tab_is_not_sent_away(): void {
		wp_set_current_user( self::factory()->user->create() );
		$to = $this->dispatch( 'settings/membership', 'people' );
		$this->assertStringNotContainsString( 'redirect_to=', $to, 'A signed-in member stays on the tab.' );
	}

	public function test_a_path_that_only_starts_with_the_word_is_not_gated(): void {
		$to = $this->dispatch( 'settings-guide', 'people' );
		$this->assertStringNotContainsString( 'redirect_to=', $to, 'Only the /settings/ segment is gated, not a page whose slug begins with it.' );
	}
}
