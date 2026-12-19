<?php
/**
 * Tests for the member onboarding wizard service.
 *
 * @package BuddyNext\Tests\Onboarding
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Onboarding;

use BuddyNext\Core\Installer;
use BuddyNext\Onboarding\OnboardingService;

/**
 * Verifies member onboarding step handling and completion flow.
 *
 * @covers \BuddyNext\Onboarding\OnboardingService
 */
class OnboardingServiceTest extends \WP_UnitTestCase {

	/**
	 * System under test.
	 *
	 * @var OnboardingService
	 */
	private OnboardingService $service;

	/**
	 * Test user ID.
	 *
	 * @var int
	 */
	private int $user_id;

	/**
	 * Create a fresh service and test user before each test.
	 */
	public function set_up(): void {
		parent::set_up();
		Installer::run();
		$this->service = new OnboardingService();
		$this->user_id = self::factory()->user->create();
		delete_user_meta( $this->user_id, 'bn_onboarding_complete' );
		delete_user_meta( $this->user_id, 'bn_onboarding_step' );
	}

	/**
	 * New users have not completed onboarding.
	 */
	public function test_is_complete_returns_false_for_new_user(): void {
		$this->assertFalse( $this->service->is_complete( $this->user_id ) );
	}

	/**
	 * New users start at step 1.
	 */
	public function test_get_step_returns_one_for_new_user(): void {
		$this->assertSame( 1, $this->service->get_step( $this->user_id ) );
	}

	/**
	 * Step 1 saves display_name to the WP user.
	 */
	public function test_save_step1_persists_display_name(): void {
		$this->service->save_step(
			$this->user_id,
			1,
			array( 'display_name' => 'Alice Smith' )
		);
		$user = get_userdata( $this->user_id );
		$this->assertSame( 'Alice Smith', $user->display_name );
	}

	/**
	 * Saving step 1 advances the stored step to 2.
	 */
	public function test_save_step1_advances_step(): void {
		$this->service->save_step( $this->user_id, 1, array( 'display_name' => 'Alice' ) );
		$this->assertSame( 2, $this->service->get_step( $this->user_id ) );
	}

	/**
	 * Interest picks land in the 'interests' profile field (one
	 * bn_profile_values row per pick) and round-trip via get_interest_ids —
	 * never in user meta (the legacy bn_onboarding_interests store is gone).
	 */
	public function test_save_interest_ids_stores_profile_field_rows(): void {
		$cat_id = $this->create_category( 'Chess Club' );

		$stored = $this->service->save_interest_ids( $this->user_id, array( $cat_id, $cat_id, 0 ) );

		$this->assertSame( array( $cat_id ), $stored );
		$this->assertSame( array( $cat_id ), $this->service->get_interest_ids( $this->user_id ) );
		$this->assertSame( '', (string) get_user_meta( $this->user_id, 'bn_onboarding_interests', true ) );
		$this->assertSame( '', (string) get_user_meta( $this->user_id, 'bn_interests', true ) );
	}

	/**
	 * Step 2 no longer persists anything — it only advances the step pointer.
	 */
	public function test_save_step2_only_advances_step(): void {
		$this->service->save_step( $this->user_id, 2, array( 'interest_ids' => array( 3, 7 ) ) );
		$this->assertSame( 3, $this->service->get_step( $this->user_id ) );
		$this->assertSame( '', (string) get_user_meta( $this->user_id, 'bn_onboarding_interests', true ) );
	}

	/**
	 * The step_list() method includes the Interests step when categories exist and drops
	 * it (contiguous 4-step numbering) when the owner has none — the
	 * server-side auto-skip contract.
	 */
	public function test_step_list_auto_skips_interests_without_categories(): void {
		$this->create_category( 'Autoskip Check' );
		$with = $this->service->step_list();
		$this->assertContains( 'interests', array_column( $with, 'key' ) );

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query( "DELETE FROM {$wpdb->prefix}bn_space_categories" );
		wp_cache_flush();

		$without = $this->service->step_list();
		$this->assertNotContains( 'interests', array_column( $without, 'key' ) );
		$this->assertCount( count( $with ) - 1, $without );
		$this->assertSame( range( 1, count( $without ) ), array_keys( $without ) );
	}

	/**
	 * The Spaces step exists only when there is an open space to offer, and it
	 * stays once the member has joined every one (positions must not shift
	 * between page loads of the wizard).
	 */
	public function test_spaces_step_only_with_an_open_space_and_stays_after_joining(): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query( "DELETE FROM {$wpdb->prefix}bn_spaces" );
		wp_cache_flush();
		$this->assertNotContains( 'spaces', array_column( $this->service->step_list( $this->user_id ), 'key' ), 'No open space: no Spaces step.' );

		$space_id = ( new \BuddyNext\Spaces\SpaceService() )->create(
			self::factory()->user->create(),
			array(
				'name' => 'Garden club',
				'slug' => 'garden-club',
				'type' => 'open',
			)
		);
		$this->next_request();
		$this->assertContains( 'spaces', array_column( $this->service->step_list( $this->user_id ), 'key' ) );

		buddynext_service( 'space_members' )->join( (int) $space_id, $this->user_id );
		$this->next_request();
		$this->assertContains( 'spaces', array_column( $this->service->step_list( $this->user_id ), 'key' ), 'Joined every open space: the step stays.' );
		$this->assertSame( array( (int) $space_id ), array_map( 'intval', array_column( $this->service->recommended_spaces( $this->user_id ), 'id' ) ) );

		// The owner makes it private mid-wizard: still the member's space, still listed.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update( $wpdb->prefix . 'bn_spaces', array( 'type' => 'private' ), array( 'id' => (int) $space_id ) );
		$this->next_request();
		$this->assertContains( 'spaces', array_column( $this->service->step_list( $this->user_id ), 'key' ), 'A joined space made private keeps the step.' );
	}

	/**
	 * Forget what this request computed, as the next page load would.
	 */
	private function next_request(): void {
		( new \ReflectionProperty( OnboardingService::class, 'suggestions' ) )->setValue( null, array() );
		wp_cache_flush();
	}

	/**
	 * Step 1 asks only for what sign-up did not collect.
	 */
	public function test_profile_fields_skip_what_sign_up_collected(): void {
		$generated = self::factory()->user->create( array( 'user_login' => 'maya_r', 'display_name' => 'maya_r' ) );
		$named     = self::factory()->user->create( array( 'display_name' => 'Maya Rivera' ) );

		$this->assertTrue( $this->service->profile_fields( $generated )['display_name'], 'A name equal to the login is not a real name.' );
		$this->assertFalse( $this->service->profile_fields( $named )['display_name'] );
		$this->assertTrue( $this->service->profile_fields( $named )['username'], 'Sign-up generated the username.' );

		$asks = static fn() => '1';
		add_filter( 'pre_option_buddynext_reg_ask_username', $asks );
		$this->assertFalse( $this->service->profile_fields( $named )['username'], 'Sign-up asked for the username.' );
		remove_filter( 'pre_option_buddynext_reg_ask_username', $asks );

		$no_name = static fn() => '0';
		add_filter( 'pre_option_buddynext_reg_ask_name', $no_name );
		$this->assertTrue( $this->service->profile_fields( $named )['display_name'], 'Sign-up did not ask for a name.' );
		remove_filter( 'pre_option_buddynext_reg_ask_name', $no_name );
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
	 * Calling skip() marks the wizard as complete without requiring all steps.
	 */
	public function test_skip_marks_complete(): void {
		$this->service->skip( $this->user_id );
		$this->assertTrue( $this->service->is_complete( $this->user_id ) );
	}

	/**
	 * Calling finish() marks the wizard as complete.
	 */
	public function test_finish_marks_complete(): void {
		$this->service->finish( $this->user_id );
		$this->assertTrue( $this->service->is_complete( $this->user_id ) );
	}

	/**
	 * Calling finish() fires buddynext_onboarding_completed with the user ID.
	 */
	public function test_finish_fires_buddynext_onboarding_completed(): void {
		$fired_user = 0;
		add_action(
			'buddynext_onboarding_completed',
			function ( int $uid ) use ( &$fired_user ): void {
				$fired_user = $uid;
			},
			10,
			1
		);
		$this->service->finish( $this->user_id );
		$this->assertSame( $this->user_id, $fired_user );
	}

	/**
	 * Calling finish() twice does not fire the action a second time.
	 */
	public function test_second_finish_does_not_double_fire(): void {
		$count = 0;
		add_action(
			'buddynext_onboarding_completed',
			function () use ( &$count ): void {
				++$count;
			}
		);
		$this->service->finish( $this->user_id );
		$this->service->finish( $this->user_id );
		$this->assertSame( 1, $count );
	}

	public function test_step_list_filter_appends_and_renumbers(): void {
		$filter = static function ( array $steps ): array {
			$steps[] = array(
				'key'   => 'plan',
				'label' => 'Membership',
				'icon'  => 'crown',
			);
			return $steps;
		};
		add_filter( 'buddynext_onboarding_steps', $filter );
		$steps = $this->service->step_list();
		remove_filter( 'buddynext_onboarding_steps', $filter );

		$last = $steps[ count( $steps ) ];
		$this->assertSame( 'plan', $last['key'] );
		// Positions stay contiguous 1..N after the filter.
		$this->assertSame( range( 1, count( $steps ) ), array_keys( $steps ) );
	}

	public function test_step_list_filter_drops_invalid_and_duplicate_entries(): void {
		$filter = static function ( array $steps ): array {
			$steps[] = array( 'label' => 'No key', 'icon' => 'x' );
			$steps[] = array(
				'key'   => 'profile', // Duplicates a core key.
				'label' => 'Impostor',
				'icon'  => 'user',
			);
			$steps[] = 'not-an-array';
			return $steps;
		};
		add_filter( 'buddynext_onboarding_steps', $filter );
		$steps = $this->service->step_list();
		remove_filter( 'buddynext_onboarding_steps', $filter );

		$keys = array_column( $steps, 'key' );
		$this->assertSame( array_unique( $keys ), $keys );
		$this->assertNotContains( 'Impostor', array_column( $steps, 'label' ) );
		$this->assertSame( range( 1, count( $steps ) ), array_keys( $steps ) );
	}

	/**
	 * An optional step removed through the filter drops out and the rest renumber
	 * contiguously — the supported "remove the People step" case.
	 */
	public function test_step_list_filter_removes_optional_step(): void {
		$filter = static function ( array $steps ): array {
			return array_values(
				array_filter(
					$steps,
					static fn( $s ): bool => 'people' !== ( $s['key'] ?? '' )
				)
			);
		};
		add_filter( 'buddynext_onboarding_steps', $filter );
		$steps = $this->service->step_list();
		remove_filter( 'buddynext_onboarding_steps', $filter );

		$keys = array_column( $steps, 'key' );
		$this->assertNotContains( 'people', $keys );
		$this->assertContains( 'profile', $keys );
		$this->assertContains( 'notifications', $keys );
		// Positions stay contiguous 1..N with the step gone.
		$this->assertSame( range( 1, count( $steps ) ), array_keys( $steps ) );
	}

	/**
	 * A filter that strips every step must not yield an empty wizard — the core
	 * list is used instead (also keeps the 1..N renumber well-formed).
	 */
	public function test_step_list_filter_removing_all_falls_back_to_default(): void {
		$filter = static fn( array $steps ): array => array();
		add_filter( 'buddynext_onboarding_steps', $filter );
		$steps = $this->service->step_list();
		remove_filter( 'buddynext_onboarding_steps', $filter );

		$this->assertNotEmpty( $steps );
		$this->assertContains( 'profile', array_column( $steps, 'key' ) );
		$this->assertSame( range( 1, count( $steps ) ), array_keys( $steps ) );
	}
}
