<?php
/**
 * "Not now" on who-to-follow: stored on the member, honoured by the one suggestions source.
 *
 * @package BuddyNext\Tests\SocialGraph
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\SocialGraph;

use BuddyNext\SocialGraph\FollowService;
use WP_REST_Request;

/**
 * @covers \BuddyNext\SocialGraph\FollowService::dismiss_suggestion
 * @covers \BuddyNext\SocialGraph\FollowService::reset_dismissed
 * @covers \BuddyNext\SocialGraph\FollowService::suggestions
 * @covers \BuddyNext\SocialGraph\FollowController::dismiss_suggestion
 */
class FollowSuggestionDismissTest extends \WP_UnitTestCase {

	private FollowService $service;

	private int $viewer;

	/** @var int[] People the viewer can be suggested (friends of the one they follow). */
	private array $candidates = array();

	public function set_up(): void {
		parent::set_up();
		\BuddyNext\Core\Installer::run();
		do_action( 'rest_api_init' );
		$this->service = new FollowService();
		$this->viewer  = self::factory()->user->create();
		$friend        = self::factory()->user->create();
		$this->service->follow( $this->viewer, $friend );
		for ( $i = 0; $i < 5; $i++ ) {
			$id = self::factory()->user->create();
			$this->service->follow( $friend, $id );
			$this->candidates[] = $id;
		}
		$this->service->flush_suggestions_for( $this->viewer );
		wp_set_current_user( $this->viewer );
	}

	private function rest( string $method, string $route ) {
		return rest_do_request( new WP_REST_Request( $method, '/buddynext/v1' . $route ) );
	}

	public function test_a_dismissed_member_leaves_the_suggestions_over_rest(): void {
		$gone = $this->candidates[0];
		$this->assertContains( $gone, $this->service->suggestions( $this->viewer ) );

		$res = $this->rest( 'POST', "/follow-suggestions/{$gone}/dismiss" );
		$this->assertSame( 200, $res->get_status() );

		$this->assertNotContains( $gone, $this->service->suggestions( $this->viewer ) );
		$this->assertNotContains( $gone, $this->rest( 'GET', '/follow-suggestions' )->get_data()['ids'] );
	}

	public function test_the_sidebar_pool_drops_a_dismissed_member_at_once(): void {
		$widgets = buddynext_service( 'sidebar_widgets' );
		// Warm the cached pool first: the dismissal must bust it, not wait for the TTL.
		$widgets->suggested_follows( $this->viewer, 3 );
		$gone = $this->candidates[0];
		$this->rest( 'POST', "/follow-suggestions/{$gone}/dismiss" );
		// The card shows a random 3 of the pool, so draw it repeatedly.
		for ( $i = 0; $i < 12; $i++ ) {
			$this->assertNotContains( $gone, array_map( 'intval', wp_list_pluck( $widgets->suggested_follows( $this->viewer, 3 ), 'ID' ) ) );
		}
	}

	public function test_the_dismissal_ends_after_the_window(): void {
		$gone = $this->candidates[0];
		$this->service->dismiss_suggestion( $this->viewer, $gone );
		update_user_meta( $this->viewer, FollowService::DISMISSED_META, array( $gone => time() - 91 * DAY_IN_SECONDS ) );
		$this->assertContains( $gone, $this->service->suggestions( $this->viewer ), 'Back after 90 days.' );

		update_user_meta( $this->viewer, FollowService::DISMISSED_META, array( $gone => time() - 89 * DAY_IN_SECONDS ) );
		$this->assertNotContains( $gone, $this->service->suggestions( $this->viewer ), 'Still skipped inside 90 days.' );
	}

	public function test_zero_days_means_forever(): void {
		$gone = $this->candidates[0];
		update_user_meta( $this->viewer, FollowService::DISMISSED_META, array( $gone => time() - 5000 * DAY_IN_SECONDS ) );
		$this->assertContains( $gone, $this->service->suggestions( $this->viewer ), 'Default window has long passed.' );

		add_filter( 'buddynext_follow_suggestion_dismiss_days', '__return_zero' );
		$this->assertNotContains( $gone, $this->service->suggestions( $this->viewer ) );
		remove_filter( 'buddynext_follow_suggestion_dismiss_days', '__return_zero' );
	}

	public function test_reset_brings_everyone_back(): void {
		foreach ( $this->candidates as $id ) {
			$this->rest( 'POST', "/follow-suggestions/{$id}/dismiss" );
		}
		$this->assertSame( array(), $this->service->suggestions( $this->viewer ) );

		$this->assertSame( 200, $this->rest( 'DELETE', '/follow-suggestions/dismissed' )->get_status() );
		$this->assertEqualSets( $this->candidates, $this->service->suggestions( $this->viewer ) );
		$this->assertSame( '', get_user_meta( $this->viewer, FollowService::DISMISSED_META, true ) );
	}

	/** The route names the suggested member, never whose list: another member's skips are untouched, and a guest is refused. */
	public function test_dismissal_is_private_to_the_member(): void {
		$other = self::factory()->user->create();
		$this->service->follow( $other, $this->service->following( $this->viewer )[0] );
		$gone = $this->candidates[0];
		$this->rest( 'POST', "/follow-suggestions/{$gone}/dismiss" );
		$this->assertSame( array(), get_user_meta( $other, FollowService::DISMISSED_META ) );
		$this->service->flush_suggestions_for( $other );
		$this->assertContains( $gone, $this->service->suggestions( $other ) );

		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->rest( 'POST', "/follow-suggestions/{$gone}/dismiss" )->get_status() );
		$this->assertSame( 401, $this->rest( 'DELETE', '/follow-suggestions/dismissed' )->get_status() );
	}

	public function test_cannot_skip_yourself_or_a_stranger_id(): void {
		$this->assertSame( 400, $this->rest( 'POST', "/follow-suggestions/{$this->viewer}/dismiss" )->get_status() );
		$this->assertSame( 404, $this->rest( 'POST', '/follow-suggestions/99999999/dismiss' )->get_status() );
		$this->assertSame( '', get_user_meta( $this->viewer, FollowService::DISMISSED_META, true ) );
	}

	public function test_the_stored_list_keeps_the_newest_500(): void {
		$map = array();
		for ( $i = 1; $i <= FollowService::DISMISS_CAP; $i++ ) {
			$map[ 900000 + $i ] = 1000 + $i; // Oldest first.
		}
		update_user_meta( $this->viewer, FollowService::DISMISSED_META, $map );
		$this->service->dismiss_suggestion( $this->viewer, $this->candidates[0] );

		$stored = get_user_meta( $this->viewer, FollowService::DISMISSED_META, true );
		$this->assertCount( FollowService::DISMISS_CAP, $stored );
		$this->assertArrayHasKey( $this->candidates[0], $stored, 'The newest is kept.' );
		$this->assertArrayNotHasKey( 900001, $stored, 'The oldest is dropped.' );
	}

	public function test_exhausted_is_reported_when_fewer_than_three_remain(): void {
		$this->assertFalse( $this->rest( 'GET', '/follow-suggestions' )->get_data()['exhausted'] );

		foreach ( array_slice( $this->candidates, 0, 3 ) as $id ) {
			$this->rest( 'POST', "/follow-suggestions/{$id}/dismiss" );
		}
		$data = $this->rest( 'GET', '/follow-suggestions' )->get_data();
		$this->assertCount( 2, $data['ids'] );
		$this->assertTrue( $data['exhausted'] );
	}

	public function test_unfollowing_does_not_dismiss(): void {
		$id = $this->candidates[0];
		$this->service->follow( $this->viewer, $id );
		$this->service->unfollow( $this->viewer, $id );
		$this->assertSame( array(), $this->service->dismissed_ids( $this->viewer ) );
	}
}
