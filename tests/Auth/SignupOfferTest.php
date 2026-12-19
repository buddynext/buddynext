<?php
/**
 * Guests are offered a way to sign up only when a stranger can sign up.
 *
 * Registration closed (the BuddyNext mode or WordPress's own switch) or
 * invite-only: no Register link, no "Sign up free" card, no hashtag sign-up
 * button, and the app is told the real mode. Invite links still reach the form.
 *
 * @package BuddyNext\Tests\Auth
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Auth;

use BuddyNext\Auth\RegistrationPolicy;
use BuddyNext\Nav\UserLinks;

/**
 * @covers \BuddyNext\Auth\RegistrationPolicy::signup_mode
 * @covers \BuddyNext\Auth\RegistrationPolicy::public_signup_open
 */
class SignupOfferTest extends \WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		wp_set_current_user( 0 );
	}

	public function tear_down(): void {
		delete_option( 'buddynext_reg_mode' );
		delete_option( 'users_can_register' );
		parent::tear_down();
	}

	private function set_mode( string $mode, bool $wp_open ): void {
		update_option( 'buddynext_reg_mode', $mode );
		update_option( 'users_can_register', $wp_open ? 1 : 0 );
	}

	/**
	 * @return array<string, array{0:string,1:bool,2:string,3:bool}>
	 */
	public function mode_matrix(): array {
		return array(
			'open'                 => array( 'open', true, 'open', true ),
			'approval'             => array( 'approval', true, 'approval', true ),
			'invite'               => array( 'invite', true, 'invite', false ),
			'closed'               => array( 'closed', true, 'closed', false ),
			'open, WordPress off'  => array( 'open', false, 'closed', false ),
			'invite, WordPress off' => array( 'invite', false, 'closed', false ),
		);
	}

	/**
	 * @dataProvider mode_matrix
	 */
	public function test_mode_and_offer( string $mode, bool $wp_open, string $expect_mode, bool $expect_open ): void {
		$this->set_mode( $mode, $wp_open );
		$this->assertSame( $expect_mode, RegistrationPolicy::signup_mode() );
		$this->assertSame( $expect_open, RegistrationPolicy::public_signup_open() );
		$this->assertSame( $expect_open, '' !== UserLinks::resolve( '#bn-register', 0 ), 'Register link follows the offer.' );
	}

	public function test_guest_card_offers_log_in_only_when_signup_is_not_open(): void {
		$this->set_mode( 'invite', true );
		$html = $this->render( 'parts/guest-cta.php', array( 'lede' => 'Create an account to join spaces.' ) );
		$this->assertStringNotContainsString( 'Sign up free', $html );
		$this->assertStringNotContainsString( 'Create an account', $html );
		$this->assertStringContainsString( 'Log in', $html );

		$this->set_mode( 'open', true );
		$this->assertStringContainsString( 'Sign up free', $this->render( 'parts/guest-cta.php', array() ) );
	}

	public function test_hashtag_empty_state_sends_guests_to_log_in_when_closed(): void {
		$this->set_mode( 'closed', true );
		$html = $this->render( 'parts/hashtag-empty-state.php', array( 'hashtag_slug' => 'qa' ) );
		$this->assertStringNotContainsString( 'Join to post', $html );
		$this->assertStringContainsString( 'Log in to post', $html );
	}

	public function test_partner_sign_up_links_are_dropped_when_closed(): void {
		$this->set_mode( 'closed', true );
		$this->assertSame( '', apply_filters( 'wb_listora_login_modal_register_url', 'https://example.test/register', 0, '' ) );
		$this->set_mode( 'open', true );
		$this->assertSame( 'https://example.test/register', apply_filters( 'wb_listora_login_modal_register_url', 'https://example.test/register', 0, '' ) );
	}

	public function test_app_is_told_the_real_mode(): void {
		$this->set_mode( 'closed', true );
		$auth = $this->app_auth();
		$this->assertFalse( $auth['register'] );
		$this->assertSame( 'closed', $auth['register_mode'] );

		$this->set_mode( 'invite', true );
		$auth = $this->app_auth();
		$this->assertTrue( $auth['register'], 'Invite links still create accounts.' );
		$this->assertSame( 'invite', $auth['register_mode'] );
	}

	/**
	 * @param string               $part Template part.
	 * @param array<string, mixed> $args Template args.
	 */
	private function render( string $part, array $args ): string {
		ob_start();
		buddynext_get_template( $part, $args );
		return (string) ob_get_clean();
	}

	/**
	 * @return array<string, mixed>
	 */
	private function app_auth(): array {
		$data = (array) rest_get_server()->dispatch( new \WP_REST_Request( 'GET', '/buddynext/v1/app/config' ) )->get_data();
		return (array) ( $data['auth'] ?? array() );
	}
}
