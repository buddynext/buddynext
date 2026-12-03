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
	 * A suspended member still reads Learnomy and Eventonomy content, on a write request too.
	 *
	 * @return void
	 */
	public function test_a_plain_suspension_never_denies_reading_partner_content(): void {
		$member = self::factory()->user->create();
		( new \BuddyNext\Moderation\ModerationService() )->suspend_user( $member, 0, 'test', array( 'duration_days' => 30 ) );
		wp_set_current_user( $member );
		$_SERVER['REQUEST_METHOD'] = 'POST';

		$this->assertTrue( PrivateCommunity::can_access_user( true, $member ) );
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
	 * A guest still goes to the login page.
	 *
	 * @return void
	 */
	public function test_a_guest_goes_to_login(): void {
		$this->assertSame( PageRouter::login_url( '' ), PrivateCommunity::partner_login_url() );
	}
}
