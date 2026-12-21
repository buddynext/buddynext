<?php
/**
 * GET /me/data-export answers 429 with a Retry-After header while throttled.
 *
 * @package BuddyNext\Tests\Profile
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Profile;

use BuddyNext\Core\RateLimiter;
use WP_REST_Request;

/**
 * @covers \BuddyNext\Profile\ProfileController::export_my_data
 */
class DataExportRetryAfterTest extends \WP_UnitTestCase {

	private int $member;

	public function set_up(): void {
		parent::set_up();
		do_action( 'rest_api_init' );
		delete_option( 'buddynext_allow_data_export' );
		$this->member = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		wp_set_current_user( $this->member );
	}

	public function tear_down(): void {
		RateLimiter::clear( 'bn_data_export_' . $this->member );
		parent::tear_down();
	}

	private function export() {
		return rest_do_request( new WP_REST_Request( 'GET', '/buddynext/v1/me/data-export' ) );
	}

	/** First call succeeds with no Retry-After; the repeat is 429 with the seconds left. */
	public function test_throttled_export_sends_retry_after(): void {
		$first = $this->export();
		$this->assertSame( 200, $first->get_status() );
		$this->assertArrayNotHasKey( 'Retry-After', $first->get_headers() );

		$second = $this->export();
		$this->assertSame( 429, $second->get_status() );
		$wait = (int) ( $second->get_headers()['Retry-After'] ?? 0 );
		$this->assertGreaterThan( 0, $wait );
		$this->assertLessThanOrEqual( 5 * MINUTE_IN_SECONDS, $wait );
		$this->assertSame( $wait, $second->get_data()['data']['retry_after'] ?? null );
	}

	/** The wait shrinks as the window runs down, and a marker from before this change reads as the full window. */
	public function test_retry_after_counts_down_and_tolerates_a_legacy_marker(): void {
		RateLimiter::set( 'bn_data_export_' . $this->member, time() + 90, 90 );
		$wait = (int) $this->export()->get_headers()['Retry-After'];
		$this->assertGreaterThan( 80, $wait );
		$this->assertLessThanOrEqual( 90, $wait );

		RateLimiter::mark( 'bn_data_export_' . $this->member, 300 );
		$this->assertSame( 300, (int) $this->export()->get_headers()['Retry-After'] );
	}
}
