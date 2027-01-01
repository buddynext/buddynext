<?php // phpcs:disable WordPress.Files.FileName.NotHyphenatedLowercase,WordPress.Files.FileName.InvalidClassFileName -- PSR-4 naming used throughout this plugin.
/**
 * A CAPTCHA plugin's refusal sends the member to the WordPress form, and never tells who has an account.
 *
 * @package BuddyNext\Tests\Auth
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Auth;

/**
 * @covers \BuddyNext\Auth\AuthController::lost_password
 */
class LostPasswordCaptchaTest extends \WP_UnitTestCase {

	private string $login;

	public function set_up(): void {
		parent::set_up();
		$this->login = get_userdata( self::factory()->user->create() )->user_login;
		reset_phpmailer_instance();
	}

	private function ask( string $login ): array {
		$request = new \WP_REST_Request( 'POST', '/buddynext/v1/auth/lost-password' );
		$request->set_param( 'user_login', $login );
		$response = rest_do_request( $request );
		return array( $response->get_status(), $response->get_data() );
	}

	private function mails(): int {
		return count( tests_retrieve_phpmailer_instance()->mock_sent );
	}

	public function test_without_a_captcha_every_login_gets_the_same_answer_and_the_real_one_an_email(): void {
		$real = $this->ask( $this->login );
		$this->assertSame( 200, $real[0] );
		$this->assertSame( 1, $this->mails() );
		$this->assertSame( $real, $this->ask( 'nobody-here' ) );
		$this->assertSame( 1, $this->mails() );
	}

	public function test_a_captcha_refusal_is_said_and_carries_no_buddynext_mark(): void {
		add_action( 'lostpassword_post', static fn( $errors ) => $errors->add( 'captcha_invalid', 'Tick the box.' ) );
		$real = $this->ask( $this->login );
		$this->assertSame( 403, $real[0] );
		$this->assertArrayNotHasKey( 'data', $real[1], 'The mark would keep the page from opening the WordPress form.' );
		$this->assertSame( $real, $this->ask( 'nobody-here' ) );
		$this->assertSame( 0, $this->mails() );
	}

	/** A plugin that words "no such account" its own way must not make the two answers differ. */
	public function test_a_plugin_that_answers_for_missing_accounts_reveals_nothing(): void {
		add_filter( 'lostpassword_errors', static fn( $errors, $user ) => $user ? $errors : new \WP_Error( 'check_your_inbox', 'Check your inbox.' ), 10, 2 );
		$this->assertSame( $this->ask( $this->login ), $this->ask( 'nobody-here' ) );
	}

	/** A plugin that refuses one real account only is not said either. */
	public function test_a_refusal_for_one_account_stays_unsaid(): void {
		add_filter( 'allow_password_reset', '__return_false' );
		$this->assertSame( $this->ask( 'nobody-here' ), $this->ask( $this->login ) );
	}
}
