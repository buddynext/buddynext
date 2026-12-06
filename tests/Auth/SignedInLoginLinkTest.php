<?php
/**
 * A signed-in member who opens a "Log in" link goes where the link points, not to the feed.
 *
 * @package BuddyNext\Tests\Auth
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Auth;

use BuddyNext\Core\PageRouter;
use BuddyNext\Core\RedirectSettings;

/**
 * Card 10553075011 reach: the login page bounced every signed-in visitor to the
 * activity feed, so a member opening an emailed or stale "Log in" link to a Space
 * lost the destination the link carried.
 *
 * @covers \BuddyNext\Core\PageRouter::dispatch_hub_template
 */
class SignedInLoginLinkTest extends \WP_UnitTestCase {

	/**
	 * Restore.
	 *
	 * @return void
	 */
	public function tear_down(): void {
		set_query_var( 'bn_hub', '' );
		set_query_var( 'bn_auth_action', '' );
		unset( $_GET['redirect_to'] );
		delete_option( RedirectSettings::OPT_LOGIN );
		parent::tear_down();
	}

	/**
	 * Open the login page as a signed-in member and return where it sends them.
	 *
	 * @param string $redirect_to The link's redirect_to, '' for none.
	 * @return string
	 */
	private function bounce( string $redirect_to ): string {
		wp_set_current_user( self::factory()->user->create() );
		set_query_var( 'bn_hub', 'auth' );
		if ( '' !== $redirect_to ) {
			$_GET['redirect_to'] = $redirect_to;
		}
		$throw = static function ( $location ) {
			throw new \RuntimeException( (string) $location );
		};
		add_filter( 'wp_redirect', $throw );
		try {
			( new PageRouter() )->dispatch_hub_template();
		} catch ( \RuntimeException $e ) {
			return $e->getMessage();
		} finally {
			remove_filter( 'wp_redirect', $throw );
		}

		return '';
	}

	/**
	 * A specific page the link carries wins.
	 *
	 * @return void
	 */
	public function test_signed_in_member_goes_to_the_link_destination(): void {
		$this->assertSame( home_url( '/spaces/book-club/' ), $this->bounce( home_url( '/spaces/book-club/' ) ) );
	}

	/**
	 * No destination, or a generic one: the owner's After login page, else the feed.
	 *
	 * @return void
	 */
	public function test_no_or_generic_destination_uses_the_after_login_setting(): void {
		$this->assertSame( PageRouter::activity_url(), $this->bounce( '' ) );
		update_option( RedirectSettings::OPT_LOGIN, home_url( '/blogs/' ) );
		$this->assertSame( home_url( '/blogs/' ), $this->bounce( PageRouter::people_url() ) );
	}

	/**
	 * An off-site destination is never followed.
	 *
	 * @return void
	 */
	public function test_off_site_destination_is_dropped(): void {
		$this->assertSame( PageRouter::activity_url(), $this->bounce( 'https://evil.example/' ) );
	}
}
