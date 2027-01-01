<?php
/**
 * Tests for OnboardingController REST endpoints.
 *
 * @package BuddyNext\Tests\Onboarding
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Onboarding;

use BuddyNext\Core\Installer;
use WP_REST_Request;

/**
 * Covers route registration, auth gating, and the four onboarding actions.
 *
 * @covers \BuddyNext\Onboarding\OnboardingController
 */
class OnboardingControllerTest extends \WP_Test_REST_TestCase {

	/**
	 * Test user provisioned in set_up().
	 *
	 * @var int
	 */
	private int $user_id;

	/**
	 * Boot the installer and create a fresh test user before each test.
	 */
	public function set_up(): void {
		parent::set_up();
		Installer::run();
		$this->user_id = self::factory()->user->create();
	}

	// ── Route registration ────────────────────────────────────────────────────

	/**
	 * POST /me/onboarding/step is registered.
	 */
	public function test_step_route_is_registered(): void {
		$routes = rest_get_server()->get_routes( 'buddynext/v1' );
		$this->assertArrayHasKey( '/buddynext/v1/me/onboarding/step', $routes );
	}

	/**
	 * POST /me/onboarding/skip is registered.
	 */
	public function test_skip_route_is_registered(): void {
		$routes = rest_get_server()->get_routes( 'buddynext/v1' );
		$this->assertArrayHasKey( '/buddynext/v1/me/onboarding/skip', $routes );
	}

	/**
	 * POST /me/onboarding/complete is registered.
	 */
	public function test_complete_route_is_registered(): void {
		$routes = rest_get_server()->get_routes( 'buddynext/v1' );
		$this->assertArrayHasKey( '/buddynext/v1/me/onboarding/complete', $routes );
	}

	/**
	 * POST /me/interests is registered.
	 */
	public function test_interests_route_is_registered(): void {
		$routes = rest_get_server()->get_routes( 'buddynext/v1' );
		$this->assertArrayHasKey( '/buddynext/v1/me/interests', $routes );
	}

	// ── Auth gating ───────────────────────────────────────────────────────────

	/**
	 * Step endpoint rejects unauthenticated callers.
	 */
	public function test_step_requires_auth(): void {
		wp_set_current_user( 0 );
		$request = new WP_REST_Request( 'POST', '/buddynext/v1/me/onboarding/step' );
		$request->set_param( 'step', 1 );
		$response = rest_do_request( $request );
		$this->assertSame( 401, $response->get_status() );
	}

	/**
	 * Skip endpoint rejects unauthenticated callers.
	 */
	public function test_skip_requires_auth(): void {
		wp_set_current_user( 0 );
		$response = rest_do_request( new WP_REST_Request( 'POST', '/buddynext/v1/me/onboarding/skip' ) );
		$this->assertSame( 401, $response->get_status() );
	}

	/**
	 * Complete endpoint rejects unauthenticated callers.
	 */
	public function test_complete_requires_auth(): void {
		wp_set_current_user( 0 );
		$response = rest_do_request( new WP_REST_Request( 'POST', '/buddynext/v1/me/onboarding/complete' ) );
		$this->assertSame( 401, $response->get_status() );
	}

	// ── POST /me/onboarding/step ─────────────────────────────────────────────

	/**
	 * Saving step 1 persists display_name and advances the step counter.
	 */
	public function test_save_step_advances_and_responds(): void {
		wp_set_current_user( $this->user_id );
		$request = new WP_REST_Request( 'POST', '/buddynext/v1/me/onboarding/step' );
		$request->set_param( 'step', 1 );
		$request->set_param( 'data', array( 'display_name' => 'Alice' ) );
		$response = rest_do_request( $request );
		$this->assertSame( 200, $response->get_status() );
		$data = $response->get_data();
		$this->assertTrue( $data['saved'] );
		$this->assertSame( 2, $data['next_step'] );
		$this->assertSame( 'Alice', get_userdata( $this->user_id )->display_name );
	}

	/**
	 * The handle typed on step 1 is saved with the step, so the reload after the
	 * interests step (which rebuilds the wizard from stored values) keeps it.
	 */
	public function test_save_step_one_saves_the_chosen_handle(): void {
		wp_set_current_user( $this->user_id );
		$request = new WP_REST_Request( 'POST', '/buddynext/v1/me/onboarding/step' );
		$request->set_param( 'step', 1 );
		$request->set_param( 'data', array( 'display_name' => 'Zoe', 'slug' => 'zoe-fresh-handle' ) );
		$response = rest_do_request( $request );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'zoe-fresh-handle', \BuddyNext\Profile\Handle::current( $this->user_id ) );
	}

	/**
	 * A reserved handle is refused on step 1 with its own reason, and the step
	 * pointer does not move, so the member stays on the step that can fix it.
	 */
	public function test_save_step_one_refuses_a_reserved_handle_and_stays(): void {
		wp_set_current_user( $this->user_id );
		$before = \BuddyNext\Profile\Handle::current( $this->user_id );

		$request = new WP_REST_Request( 'POST', '/buddynext/v1/me/onboarding/step' );
		$request->set_param( 'step', 1 );
		$request->set_param( 'data', array( 'display_name' => 'Zoe', 'slug' => 'support' ) );
		$response = rest_do_request( $request );

		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'handle_reserved', $response->get_data()['code'] );
		$this->assertSame( $before, \BuddyNext\Profile\Handle::current( $this->user_id ) );
		$this->assertNotSame( 2, (int) get_user_meta( $this->user_id, 'bn_onboarding_step', true ) );
	}

	/**
	 * A bio with a blocked word is refused on step 1 with the reason, and the step does not move.
	 */
	public function test_save_step_one_refuses_a_blocked_bio_and_stays(): void {
		update_option( 'buddynext_banned_words', 'spamword' );
		wp_set_current_user( $this->user_id );

		$request = new WP_REST_Request( 'POST', '/buddynext/v1/me/onboarding/step' );
		$request->set_param( 'step', 1 );
		$request->set_param( 'data', array( 'description' => 'a spamword bio' ) );
		$response = rest_do_request( $request );

		$this->assertSame( 422, $response->get_status() );
		$this->assertNotEmpty( $response->get_data()['errors']['bio'] );
		$this->assertNotSame( 2, (int) get_user_meta( $this->user_id, 'bn_onboarding_step', true ) );
	}

	/**
	 * A handle another member holds is refused as taken, not reserved.
	 */
	public function test_save_step_one_refuses_a_taken_handle(): void {
		$other = self::factory()->user->create( array( 'user_nicename' => 'already-here' ) );
		$this->assertGreaterThan( 0, $other );
		wp_set_current_user( $this->user_id );

		$request = new WP_REST_Request( 'POST', '/buddynext/v1/me/onboarding/step' );
		$request->set_param( 'step', 1 );
		$request->set_param( 'data', array( 'slug' => 'already-here' ) );
		$response = rest_do_request( $request );

		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'handle_taken', $response->get_data()['code'] );
	}

	// ── POST /me/onboarding/skip ─────────────────────────────────────────────

	/**
	 * Skip marks the wizard complete for the current user.
	 */
	public function test_skip_marks_complete(): void {
		wp_set_current_user( $this->user_id );
		$response = rest_do_request( new WP_REST_Request( 'POST', '/buddynext/v1/me/onboarding/skip' ) );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( '1', (string) get_user_meta( $this->user_id, 'bn_onboarding_complete', true ) );
	}

	// ── POST /me/onboarding/complete ─────────────────────────────────────────

	/**
	 * Complete marks done, persists interest picks into the profile field
	 * (never user meta), and returns a redirect target.
	 */
	public function test_complete_marks_complete_and_stores_interests(): void {
		wp_set_current_user( $this->user_id );
		$cat_id  = $this->create_category( 'Web Dev' );
		$request = new WP_REST_Request( 'POST', '/buddynext/v1/me/onboarding/complete' );
		$request->set_param( 'interests', array( $cat_id ) );
		$response = rest_do_request( $request );
		$this->assertSame( 200, $response->get_status() );
		$data = $response->get_data();
		$this->assertTrue( $data['completed'] );
		$this->assertSame( '1', (string) get_user_meta( $this->user_id, 'bn_onboarding_complete', true ) );
		$this->assertSame( array( $cat_id ), ( new \BuddyNext\Onboarding\OnboardingService() )->get_interest_ids( $this->user_id ) );
		$this->assertSame( '', (string) get_user_meta( $this->user_id, 'bn_interests', true ) );
	}

	/**
	 * The complete endpoint fires buddynext_onboarding_completed exactly once.
	 */
	public function test_complete_fires_buddynext_onboarding_completed_once(): void {
		wp_set_current_user( $this->user_id );
		$count = 0;
		add_action(
			'buddynext_onboarding_completed',
			static function () use ( &$count ): void {
				++$count;
			}
		);
		rest_do_request( new WP_REST_Request( 'POST', '/buddynext/v1/me/onboarding/complete' ) );
		rest_do_request( new WP_REST_Request( 'POST', '/buddynext/v1/me/onboarding/complete' ) );
		$this->assertSame( 1, $count );
	}

	/**
	 * Finishing lands on the activity feed by default (it used to be the
	 * member's own profile), the owner's After onboarding setting wins over that,
	 * and a repeat submit answers the same as the first.
	 */
	public function test_complete_lands_on_the_feed_unless_the_owner_chose_a_page(): void {
		wp_set_current_user( $this->user_id );
		$complete = static fn(): string => (string) rest_do_request( new WP_REST_Request( 'POST', '/buddynext/v1/me/onboarding/complete' ) )->get_data()['redirect_to'];

		$this->assertSame( \BuddyNext\Core\PageRouter::activity_url(), $complete() );

		update_option( \BuddyNext\Core\RedirectSettings::OPT_ONBOARDING, home_url( '/spaces/' ) );
		$this->assertSame( home_url( '/spaces/' ), $complete(), 'the owner setting must win on a repeat submit too' );
		delete_option( \BuddyNext\Core\RedirectSettings::OPT_ONBOARDING );
	}

	// ── GET/POST /me/interests ───────────────────────────────────────────────

	/**
	 * POST stores category-ID picks in the profile field and echoes id+label
	 * pairs; GET round-trips the same payload. No user meta is written.
	 */
	public function test_interests_endpoint_round_trips_category_picks(): void {
		wp_set_current_user( $this->user_id );
		$cat_id = $this->create_category( 'AI and ML' );

		$post = new WP_REST_Request( 'POST', '/buddynext/v1/me/interests' );
		$post->set_param( 'interests', array( $cat_id ) );
		$response = rest_do_request( $post );
		$this->assertSame( 200, $response->get_status() );
		$data = $response->get_data();
		$this->assertTrue( $data['saved'] );
		$this->assertSame( $cat_id, (int) $data['interests'][0]['id'] );
		$this->assertSame( 'AI and ML', (string) $data['interests'][0]['name'] );

		$get      = new WP_REST_Request( 'GET', '/buddynext/v1/me/interests' );
		$response = rest_do_request( $get );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( $cat_id, (int) $response->get_data()['interests'][0]['id'] );
		$this->assertSame( '', (string) get_user_meta( $this->user_id, 'bn_interests', true ) );
	}

	/**
	 * Create (or resolve) a space category for interest tests.
	 *
	 * @param string $name Category name.
	 * @return int Category ID.
	 */
	private function create_category( string $name ): int {
		$id = ( new \BuddyNext\Spaces\SpaceCategoryService() )->create( array( 'name' => $name ) );
		if ( ! is_wp_error( $id ) ) {
			return (int) $id;
		}
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (int) $wpdb->get_var(
			$wpdb->prepare( "SELECT id FROM {$wpdb->prefix}bn_space_categories WHERE slug = %s", sanitize_title( $name ) )
		);
	}

	/**
	 * GET /me/onboarding lists the steps the web stepper draws, add-on steps included.
	 *
	 * @return void
	 */
	public function test_state_lists_the_steps(): void {
		$plan = static function ( array $steps ): array {
			$steps[] = array(
				'key'   => 'plan',
				'label' => 'Membership',
				'icon'  => 'crown',
			);
			return $steps;
		};
		add_filter( 'buddynext_onboarding_steps', $plan );
		wp_set_current_user( self::factory()->user->create() );

		$data = rest_do_request( new \WP_REST_Request( 'GET', '/buddynext/v1/me/onboarding' ) )->get_data();
		$this->assertSame( wp_list_pluck( array_values( buddynext_service( 'onboarding' )->step_list() ), 'key' ), wp_list_pluck( $data['steps'], 'key' ) );
		$this->assertSame( 'plan', end( $data['steps'] )['key'], 'An add-on step (Pro plan) is listed.' );
		$this->assertSame( count( $data['steps'] ), $data['total'] );
		$this->assertSame( array( 'display_name', 'username' ), array_keys( $data['profile_fields'] ), 'The app asks the same step-1 fields as the web.' );

		remove_filter( 'buddynext_onboarding_steps', $plan );
	}
}
