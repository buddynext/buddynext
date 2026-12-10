<?php
/**
 * People > Edit password tools: set a new password, send a reset link.
 *
 * @package BuddyNext\Tests\Admin\Members
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Admin\Members;

use BuddyNext\Admin\Members;

class MemberPasswordToolsTest extends \WP_UnitTestCase {

	private int $member = 0;

	public function set_up(): void {
		parent::set_up();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		if ( is_multisite() ) {
			grant_super_admin( get_current_user_id() );
		}
		$this->member = self::factory()->user->create(
			array(
				'user_login' => 'pw_member_' . wp_generate_password( 6, false ),
				'user_email' => 'pw-member-' . wp_generate_password( 6, false ) . '@example.org',
				'user_pass'  => 'old-password-1',
			)
		);
		add_filter( 'wp_redirect', array( $this, 'stop_redirect' ) );
		reset_phpmailer_instance();
	}

	public function tear_down(): void {
		remove_filter( 'wp_redirect', array( $this, 'stop_redirect' ) );
		$_POST    = array();
		$_REQUEST = array();
		parent::tear_down();
	}

	/**
	 * Turn the handler's redirect into an exception carrying its location.
	 *
	 * @param string $location Redirect target.
	 * @throws \RuntimeException Always.
	 */
	public function stop_redirect( $location ) {
		throw new \RuntimeException( (string) $location );
	}

	private function post( string $action, array $fields ): string {
		$_POST    = array_merge( array( 'user_id' => (string) $this->member, '_wpnonce' => wp_create_nonce( $action ) ), $fields );
		$_REQUEST = $_POST;
		try {
			$members = new Members();
			'bn_send_member_reset' === $action ? $members->handle_send_password_reset() : $members->handle_save_member_profile();
		} catch ( \RuntimeException $redirect ) {
			return $redirect->getMessage();
		}
		$this->fail( 'the handler did not redirect' );
	}

	public function test_a_new_password_is_set_and_the_member_can_sign_in_with_it(): void {
		$to = $this->post( 'bn_save_member_profile', array( 'bn_new_password' => 'brand-new-pass-9' ) );

		$this->assertStringContainsString( 'saved=1', $to );
		$this->assertStringNotContainsString( 'bn_error', $to );
		$this->assertInstanceOf( \WP_User::class, wp_authenticate( get_userdata( $this->member )->user_login, 'brand-new-pass-9' ) );
	}

	public function test_a_short_password_is_refused_and_the_old_one_still_works(): void {
		$to = $this->post( 'bn_save_member_profile', array( 'bn_new_password' => 'short' ) );

		$this->assertStringContainsString( 'bn_error=password_short', $to );
		$this->assertInstanceOf( \WP_User::class, wp_authenticate( get_userdata( $this->member )->user_login, 'old-password-1' ) );
	}

	public function test_a_blank_password_field_changes_nothing(): void {
		$this->post( 'bn_save_member_profile', array( 'bn_new_password' => '' ) );

		$this->assertInstanceOf( \WP_User::class, wp_authenticate( get_userdata( $this->member )->user_login, 'old-password-1' ) );
	}

	public function test_without_edit_user_the_password_is_refused(): void {
		$deny = function ( array $caps, string $cap, int $user_id, array $args ): array {
			return 'edit_user' === $cap && (int) ( $args[0] ?? 0 ) === $this->member ? array( 'do_not_allow' ) : $caps;
		};
		add_filter( 'map_meta_cap', $deny, 10, 4 );
		$to = $this->post( 'bn_save_member_profile', array( 'bn_new_password' => 'brand-new-pass-9' ) );
		remove_filter( 'map_meta_cap', $deny, 10 );

		$this->assertStringContainsString( 'bn_error=account_forbidden', $to );
		$this->assertInstanceOf( \WP_User::class, wp_authenticate( get_userdata( $this->member )->user_login, 'old-password-1' ) );
	}

	public function test_a_reset_link_is_emailed_to_the_member(): void {
		$to   = $this->post( 'bn_send_member_reset', array() );
		$mail = tests_retrieve_phpmailer_instance()->get_sent();

		$this->assertStringContainsString( 'bn_notice=reset_sent', $to );
		$this->assertStringContainsString( 'view=edit-member', $to );
		$this->assertNotFalse( $mail );
		$this->assertSame( get_userdata( $this->member )->user_email, $mail->to[0][0] );
		$this->assertNotSame( '', (string) get_userdata( $this->member )->user_activation_key, 'core stored a reset key' );
	}

	public function test_reset_links_to_one_member_are_limited(): void {
		for ( $i = 0; $i < 3; $i++ ) {
			$this->assertStringContainsString( 'reset_sent', $this->post( 'bn_send_member_reset', array() ) );
		}
		$this->assertStringContainsString( 'bn_error=reset_limited', $this->post( 'bn_send_member_reset', array() ) );
	}

	public function test_an_admin_cannot_send_a_reset_to_their_own_account(): void {
		$this->member = get_current_user_id();
		$this->expectException( \WPDieException::class );
		$this->post( 'bn_send_member_reset', array() );
	}

	public function test_a_member_without_admin_rights_cannot_send_a_reset(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->expectException( \WPDieException::class );
		$this->post( 'bn_send_member_reset', array() );
	}
}
