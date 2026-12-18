<?php
/**
 * Every consent line, app link and cookie banner names only legal pages a
 * logged-out visitor can open.
 *
 * @package BuddyNext\Tests\Auth
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Auth;

use BuddyNext\Auth\PendingSignup;
use BuddyNext\Core\Installer;
use BuddyNext\Privacy\CookieConsentService;

/**
 * @covers \BuddyNext\Auth\RegistrationPolicy::legal_page_url
 */
class LegalConsentTest extends \WP_UnitTestCase {

	private int $terms;
	private int $privacy;

	public function set_up(): void {
		parent::set_up();
		Installer::run();
		wp_set_current_user( 0 );
		update_option( 'users_can_register', '1' );
		update_option( 'buddynext_reg_mode', 'open' );
		update_option( 'buddynext_require_terms', '1' );
		$this->terms   = self::factory()->post->create( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Terms' ) );
		$this->privacy = self::factory()->post->create( array( 'post_type' => 'page', 'post_status' => 'draft', 'post_title' => 'Privacy' ) );
		update_option( 'buddynext_terms_page_id', $this->terms );
		update_option( 'wp_page_for_privacy_policy', $this->privacy );
	}

	public function tear_down(): void {
		unset( $_GET['bn_pending'] );
		parent::tear_down();
	}

	public function test_social_completion_names_only_the_readable_document(): void {
		$html = $this->render_complete();
		$this->assertStringContainsString( 'name="terms_agreed"', $html );
		$this->assertStringContainsString( get_permalink( $this->terms ), $html );
		$this->assertStringNotContainsString( 'Privacy Policy', $html, 'A draft page is not named.' );
	}

	public function test_social_completion_has_no_consent_for_a_password_protected_terms_page(): void {
		wp_update_post( array( 'ID' => $this->terms, 'post_password' => 'secret' ) );
		$this->assertStringNotContainsString( 'name="terms_agreed"', $this->render_complete() );
	}

	public function test_app_gets_no_link_to_an_unreadable_page(): void {
		wp_update_post( array( 'ID' => $this->terms, 'post_status' => 'draft' ) );
		$data = (array) rest_get_server()->dispatch( new \WP_REST_Request( 'GET', '/buddynext/v1/app/config' ) )->get_data();
		$this->assertSame( '', $data['legal']['terms_url'] );
		$this->assertSame( '', $data['legal']['privacy_url'] );
	}

	public function test_cookie_banner_has_no_link_to_a_password_protected_policy(): void {
		wp_update_post( array( 'ID' => $this->privacy, 'post_status' => 'publish', 'post_password' => 'secret' ) );
		ob_start();
		( new CookieConsentService() )->render();
		$html = (string) ob_get_clean();
		$this->assertStringNotContainsString( (string) get_permalink( $this->privacy ), $html );
	}

	private function render_complete(): string {
		$_GET['bn_pending'] = PendingSignup::park(
			array(
				'provider'       => 'google',
				'uid'            => 'uid-' . wp_generate_password( 6, false ),
				'email'          => 'social_' . wp_generate_password( 6, false ) . '@example.com',
				'email_verified' => true,
				'name'           => 'Social Person',
				'picture'        => '',
			)
		);
		ob_start();
		include BUDDYNEXT_DIR . 'templates/auth/complete.php';
		return (string) ob_get_clean();
	}
}
