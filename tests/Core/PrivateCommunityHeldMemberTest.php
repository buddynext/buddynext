<?php
/**
 * Partner walls on a private community: a hold sends the member to their hold,
 * and a plain suspension never denies reading.
 *
 * @package BuddyNext\Tests\Core
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Core;

use BuddyNext\Core\PageRouter;
use BuddyNext\Core\PrivateCommunity;

/**
 * Card 10552473233 follow-ups.
 *
 * @covers \BuddyNext\Core\PrivateCommunity::can_access_user
 * @covers \BuddyNext\Core\PrivateCommunity::partner_login_url
 */
class PrivateCommunityHeldMemberTest extends \WP_UnitTestCase {

	/**
	 * Private community on.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();
		\BuddyNext\Core\Installer::run();
		update_option( PrivateCommunity::OPTION, 1 );
	}

	/**
	 * Restore.
	 *
	 * @return void
	 */
	public function tear_down(): void {
		delete_option( PrivateCommunity::OPTION );
		delete_option( 'buddynext_email_verify' );
		delete_option( 'buddynext_email_verify_enabled_at' );
		delete_option( 'buddynext_verify_enforcement' );
		unset( $_SERVER['REQUEST_METHOD'] );
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/**
	 * A suspended member reads Learnomy and Eventonomy content; the same member's write is refused.
	 *
	 * @return void
	 */
	public function test_a_plain_suspension_allows_reading_and_refuses_writing(): void {
		$member = self::factory()->user->create();
		( new \BuddyNext\Moderation\ModerationService() )->suspend_user( $member, 0, 'test', array( 'duration_days' => 30 ) );
		wp_set_current_user( $member );

		$_SERVER['REQUEST_METHOD'] = 'GET';
		$this->assertTrue( PrivateCommunity::can_access_user( true, $member ), 'A read is allowed.' );

		$_SERVER['REQUEST_METHOD'] = 'POST';
		$this->assertFalse( PrivateCommunity::can_access_user( true, $member ), 'A write (enrol, review, complete) is refused.' );
	}

	/**
	 * A hold whose page a filter blanks is still a hold, and the redirect falls back to the auth hub.
	 *
	 * @return void
	 */
	public function test_a_blanked_hold_page_never_opens_the_gate(): void {
		update_option( 'buddynext_email_verify', 1 );
		update_option( 'buddynext_email_verify_enabled_at', 1 );
		update_option( 'buddynext_verify_enforcement', 'full' );
		add_filter( 'buddynext_verify_url', '__return_empty_string' );
		$member = self::factory()->user->create();
		wp_set_current_user( $member );
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$gate = new \BuddyNext\Auth\RestHoldGate();

		try {
			$this->assertTrue( $gate->current_member_is_held(), 'Still held.' );
			$this->assertFalse( PrivateCommunity::can_access_user( true, $member ), 'Still refused at the partner wall.' );
			$this->assertFalse( $gate->partner_gate_allows( true ), 'Partner writes still refused.' );
			$this->assertSame( PageRouter::auth_url(), PrivateCommunity::partner_login_url(), 'The redirect falls back to the auth hub.' );
		} finally {
			remove_filter( 'buddynext_verify_url', '__return_empty_string' );
		}
	}

	/**
	 * An unverified member under full enforcement is still held out.
	 *
	 * @return void
	 */
	public function test_a_community_hold_still_denies(): void {
		update_option( 'buddynext_email_verify', 1 );
		update_option( 'buddynext_email_verify_enabled_at', 1 );
		update_option( 'buddynext_verify_enforcement', 'full' );
		$member = self::factory()->user->create();
		wp_set_current_user( $member );

		$this->assertFalse( PrivateCommunity::can_access_user( true, $member ) );
		$this->assertSame( PageRouter::verify_url(), PrivateCommunity::partner_login_url(), 'MediaVerse sends them to verify, not to log in.' );
	}

	/**
	 * Eventonomy, Career Board and Listora get the page that clears the hold, and nothing for a member without one.
	 *
	 * @return void
	 */
	public function test_partners_get_the_page_that_clears_the_hold(): void {
		update_option( 'buddynext_email_verify', 1 );
		update_option( 'buddynext_email_verify_enabled_at', 1 );
		update_option( 'buddynext_verify_enforcement', 'full' );
		PrivateCommunity::register();
		$held = self::factory()->user->create();
		$free = self::factory()->user->create( array( 'role' => 'administrator' ) );

		foreach ( array( 'evnm', 'wcb', 'wb_listora' ) as $partner ) {
			wp_set_current_user( $held );
			$this->assertSame( PageRouter::verify_url(), apply_filters( "{$partner}_hold_page_url", '' ), "{$partner}: held member." );
			wp_set_current_user( $free );
			$this->assertSame( '', apply_filters( "{$partner}_hold_page_url", '' ), "{$partner}: no hold, no redirect." );
			wp_set_current_user( 0 );
			$this->assertSame( '', apply_filters( "{$partner}_hold_page_url", '' ), "{$partner}: a guest." );
		}
	}

	/**
	 * A guest still goes to the login page.
	 *
	 * @return void
	 */
	public function test_a_guest_goes_to_login(): void {
		$this->assertSame( PageRouter::login_url( '' ), PrivateCommunity::partner_login_url() );
		$asked = home_url( '/album/trip/' );
		$this->assertSame( PageRouter::login_url( $asked ), PrivateCommunity::partner_login_url( '', $asked ), 'Login brings them back to the page they asked for.' );
	}

	/**
	 * A member shut out by a membership rule can still take their phone off push, and nothing else (card 10631845846).
	 *
	 * @return void
	 */
	public function test_a_member_without_access_can_still_remove_their_phone(): void {
		add_filter( 'buddynext_private_community_can_access', '__return_false' );
		wp_set_current_user( self::factory()->user->create() );
		$gate = static fn( string $method, string $route ) => PrivateCommunity::gate_rest( null, null, new \WP_REST_Request( $method, $route ) );
		$mvs  = static fn( string $method, string $route ): bool => (bool) apply_filters( 'mvs_rest_can_access', is_user_logged_in(), new \WP_REST_Request( $method, $route ) );

		$this->assertNull( $gate( 'DELETE', '/buddynext-pro/v1/me/push-tokens/7' ) );
		$this->assertSame( 403, $gate( 'POST', '/buddynext-pro/v1/me/push-tokens' )->get_error_data()['status'], 'Adding a phone stays refused.' );
		$this->assertWPError( $gate( 'GET', '/buddynext/v1/spaces' ) );
		foreach ( array( '/mvs/v1/me/devices', '/mvs-pro/v1/push/register-device' ) as $route ) {
			$this->assertTrue( $mvs( 'DELETE', $route ), $route );
			$this->assertFalse( $mvs( 'POST', $route ), "Adding stays refused: {$route}" );
		}
		$this->assertFalse( (bool) PrivateCommunity::partner_rest_allows( false, new \WP_REST_Request( 'DELETE', '/mvs/v1/me/devices' ) ), 'An earlier refusal stands.' );

		wp_set_current_user( 0 );
		$this->assertSame( 401, $gate( 'DELETE', '/buddynext-pro/v1/me/push-tokens/7' )->get_error_data()['status'], 'A visitor stays out.' );
		$this->assertFalse( $mvs( 'DELETE', '/mvs/v1/me/devices' ) );
		remove_filter( 'buddynext_private_community_can_access', '__return_false' );
	}
}
