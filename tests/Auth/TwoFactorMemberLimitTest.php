<?php
/**
 * The code step limits wrong codes per member, not only per ticket, and accepts an authenticator code once.
 *
 * Each correct password mints a fresh ticket, so a per-ticket limit alone let someone holding a member's password
 * keep guessing the six-digit code. And a code stayed valid for about 90 seconds, so it could be used twice.
 *
 * @package BuddyNext\Tests\Auth
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Auth;

use BuddyNext\Auth\TwoFactorService;
use WP_UnitTestCase;

/**
 * @covers \BuddyNext\Auth\TwoFactorService::verify_login_challenge
 * @covers \BuddyNext\Auth\TwoFactorService::verify_login_code
 */
class TwoFactorMemberLimitTest extends WP_UnitTestCase {

	private const SECRET = 'JBSWY3DPEHPK3PXP';

	private function member(): int {
		$user_id = (int) self::factory()->user->create();
		update_user_meta( $user_id, 'bn_2fa_enabled', '1' );
		update_user_meta( $user_id, 'bn_2fa_secret', self::SECRET );
		return $user_id;
	}

	/**
	 * The authenticator code for a time step (0 = now).
	 *
	 * @param int $offset Steps from now.
	 * @return string
	 */
	private function code( int $offset = 0 ): string {
		$decode = new \ReflectionMethod( TwoFactorService::class, 'base32_decode' );
		$hotp   = new \ReflectionMethod( TwoFactorService::class, 'hotp' );
		return (string) $hotp->invoke( null, $decode->invoke( null, self::SECRET ), (int) floor( time() / 30 ) + $offset );
	}

	/** A code no step will match: six digits, never one of the three live codes. */
	private function wrong(): string {
		$live = array( $this->code( -1 ), $this->code(), $this->code( 1 ) );
		foreach ( array( '000000', '111111', '222222', '333333' ) as $guess ) {
			if ( ! in_array( $guess, $live, true ) ) {
				return $guess;
			}
		}
		return '444444';
	}

	private function attempt( int $user_id, string $code ) {
		$ticket = TwoFactorService::issue_login_challenge( $user_id, false );
		return TwoFactorService::verify_login_challenge( $ticket, $user_id, $code );
	}

	public function test_a_fresh_ticket_does_not_reset_the_member_count(): void {
		$user_id = $this->member();

		// Three wrong on one ticket, two on another: no single ticket reaches its own limit.
		$first = TwoFactorService::issue_login_challenge( $user_id, false );
		foreach ( range( 1, 3 ) as $n ) {
			$this->assertSame( 'bn_2fa_failed', TwoFactorService::verify_login_challenge( $first, $user_id, $this->wrong() )->get_error_code() );
		}
		$second = TwoFactorService::issue_login_challenge( $user_id, false );
		foreach ( range( 1, 2 ) as $n ) {
			$this->assertSame( 'bn_2fa_failed', TwoFactorService::verify_login_challenge( $second, $user_id, $this->wrong() )->get_error_code() );
		}

		// A third, fresh ticket with the right code is still refused, with the step's usual lock answer.
		$result = $this->attempt( $user_id, $this->code() );
		$this->assertWPError( $result );
		$this->assertSame( 'bn_2fa_locked', $result->get_error_code() );

		// A backup code is refused too: the lock is on the code step, not one factor.
		$codes = TwoFactorService::generate_backup_codes( $user_id );
		$this->assertSame( 'bn_2fa_locked', $this->attempt( $user_id, (string) reset( $codes ) )->get_error_code() );
		$this->assertSame( 10, TwoFactorService::backup_codes_remaining( $user_id ), 'and is not spent' );
	}

	public function test_the_lock_ends_with_its_window_and_touches_no_one_else(): void {
		$user_id = $this->member();
		$other   = $this->member();
		foreach ( range( 1, 5 ) as $n ) {
			$this->attempt( $user_id, $this->wrong() );
		}
		$this->assertSame( 'bn_2fa_locked', $this->attempt( $user_id, $this->code() )->get_error_code() );

		$this->assertTrue( $this->attempt( $other, $this->code() ), 'another member signs in' );

		// The window ends: the transient expires.
		update_option( '_transient_timeout_bn_2fa_fail_' . $user_id, time() - 1 );
		$this->assertTrue( $this->attempt( $user_id, $this->code() ) );
	}

	public function test_a_right_code_clears_the_member_count(): void {
		$user_id = $this->member();
		foreach ( range( 1, 4 ) as $n ) {
			$this->attempt( $user_id, $this->wrong() );
		}
		$this->assertTrue( $this->attempt( $user_id, $this->code() ) );

		// Four more wrong after the reset are under the limit, so the next step's code still works.
		foreach ( range( 1, 4 ) as $n ) {
			$this->attempt( $user_id, $this->wrong() );
		}
		$this->assertTrue( $this->attempt( $user_id, $this->code( 1 ) ) );
	}

	public function test_an_authenticator_code_is_accepted_once(): void {
		$user_id = $this->member();
		$code    = $this->code();

		$this->assertTrue( $this->attempt( $user_id, $code ) );
		$this->assertSame( 'bn_2fa_failed', $this->attempt( $user_id, $code )->get_error_code(), 'the same code on a fresh ticket' );
		$this->assertSame( 'bn_2fa_failed', $this->attempt( $user_id, $this->code( -1 ) )->get_error_code(), 'an older step' );
		$this->assertTrue( $this->attempt( $user_id, $this->code( 1 ) ), 'a later step still works' );

		// Each member has their own last step.
		$this->assertTrue( $this->attempt( $this->member(), $code ) );
	}

	public function test_the_enrolment_code_cannot_also_finish_a_sign_in(): void {
		$user_id = (int) self::factory()->user->create();
		update_user_meta( $user_id, 'bn_2fa_pending_secret', self::SECRET );

		$this->assertIsArray( TwoFactorService::confirm_enrollment( $user_id, $this->code() ) );
		$this->assertSame( 'bn_2fa_failed', $this->attempt( $user_id, $this->code() )->get_error_code() );
	}

	public function test_the_ticket_is_stored_under_a_hash_not_the_token(): void {
		$user_id = $this->member();
		$ticket  = TwoFactorService::issue_login_challenge( $user_id, true );

		$this->assertFalse( get_transient( 'bn_2fa_login_' . $ticket ) );
		$this->assertSame( array( 'user' => $user_id, 'remember' => true ), TwoFactorService::peek_login_challenge( $ticket ) );
	}

	/** A request holding the member's lock: a second request in parallel tests no code and counts as wrong. */
	private function hold_lock( int $user_id, int $since ): void {
		global $wpdb;
		$wpdb->insert( $wpdb->options, array( 'option_name' => 'bn_2fa_lock_' . $user_id, 'option_value' => (string) $since, 'autoload' => 'off' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
	}

	private function lock_held( int $user_id ): bool {
		global $wpdb;
		return null !== $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", 'bn_2fa_lock_' . $user_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	public function test_a_parallel_attempt_is_refused_and_counted(): void {
		$user_id = $this->member();
		$this->hold_lock( $user_id, time() );

		// Five parallel requests while another holds the lock: even the right code is refused, and each counts.
		foreach ( range( 1, 5 ) as $n ) {
			$this->assertSame( 'bn_2fa_failed', $this->attempt( $user_id, $this->code() )->get_error_code() );
		}
		$this->assertTrue( $this->lock_held( $user_id ), 'the other request keeps its lock' );

		// Once it is released, the five count: the member is locked out.
		delete_option( 'bn_2fa_lock_' . $user_id );
		$this->assertSame( 'bn_2fa_locked', $this->attempt( $user_id, $this->code() )->get_error_code() );
		$this->assertFalse( $this->lock_held( $user_id ), 'and every check releases its lock' );
	}

	public function test_a_stale_lock_is_cleared_and_the_code_checked(): void {
		$user_id = $this->member();
		$this->hold_lock( $user_id, time() - 60 );

		$this->assertTrue( $this->attempt( $user_id, $this->code() ) );
		$this->assertFalse( $this->lock_held( $user_id ) );
	}

	/** The lock tells the member to wait, the same words on every door, and never to re-enter the password. */
	public function test_the_locked_answer_says_to_wait_on_every_door(): void {
		$user_id = $this->member();
		foreach ( range( 1, 5 ) as $n ) {
			$this->attempt( $user_id, $this->wrong() );
		}
		$words = 'Too many incorrect codes. Try again in 15 minutes.';

		$service = $this->attempt( $user_id, $this->code() );
		$this->assertSame( $words, $service->get_error_message(), 'wp-login.php shows this message' );
		$this->assertStringNotContainsString( 'password', $service->get_error_message() );

		$request = new \WP_REST_Request( 'POST', '/buddynext/v1/auth/2fa' );
		$request->set_param( 'twofa_token', TwoFactorService::issue_login_challenge( $user_id, false ) );
		$request->set_param( 'code', $this->code() );
		$response = rest_do_request( $request );
		$this->assertSame( 429, $response->get_status() );
		$this->assertSame( $words, $response->as_error()->get_error_message(), 'the REST answer the community login shows' );
	}
}
