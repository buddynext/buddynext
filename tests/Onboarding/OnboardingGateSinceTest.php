<?php
/**
 * The onboarding cut-off is stamped when onboarding goes live, not when the gate first runs.
 *
 * The gate grandfathers members who registered before onboarding went live. It used
 * to stamp that moment on its own first call, so the first member to register after
 * onboarding was turned on was compared against a cut-off taken a moment after their
 * registration and was treated as an existing member: the recurring gate never pulled
 * them back to the wizard (card 10590137237).
 *
 * @package BuddyNext\Tests\Onboarding
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Onboarding;

use BuddyNext\Core\Installer;
use BuddyNext\Onboarding\OnboardingService;

/**
 * @covers \BuddyNext\Onboarding\OnboardingService::is_required_for
 * @covers \BuddyNext\Onboarding\OnboardingService::stamp_gate_since
 * @covers \BuddyNext\Onboarding\OnboardingListener::stamp_gate_on_register
 * @covers \BuddyNext\Onboarding\OnboardingListener::stamp_gate_on_features_save
 */
class OnboardingGateSinceTest extends \WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		delete_option( 'buddynext_features' );
		delete_option( OnboardingService::GATE_SINCE_OPTION );
	}

	/**
	 * A member created with a given registration time, through the real user_register path.
	 *
	 * @param int $registered Unix time.
	 * @return int
	 */
	private function member_registered_at( int $registered ): int {
		return self::factory()->user->create( array( 'user_registered' => gmdate( 'Y-m-d H:i:s', $registered ) ) );
	}

	public function test_the_first_member_after_onboarding_goes_live_must_onboard(): void {
		// Registered a few seconds before any page view reached the gate.
		$member = $this->member_registered_at( time() - 5 );

		$this->assertTrue( buddynext_service( 'onboarding' )->is_required_for( $member ), 'a new member is not grandfathered' );
	}

	public function test_members_registered_before_onboarding_went_live_stay_exempt(): void {
		Installer::run();
		$this->assertGreaterThan( 0, (int) get_option( OnboardingService::GATE_SINCE_OPTION ), 'activation stamps the cut-off' );

		// An existing member (or one imported with their original date) is the back catalogue.
		$existing = $this->member_registered_at( time() - DAY_IN_SECONDS );
		$this->assertFalse( buddynext_service( 'onboarding' )->is_required_for( $existing ) );

		// Positive control: a member registering now must onboard.
		$this->assertTrue( buddynext_service( 'onboarding' )->is_required_for( $this->member_registered_at( time() ) ) );
	}

	public function test_turning_onboarding_on_stamps_the_cut_off_and_off_does_not(): void {
		update_option( 'buddynext_features', array( 'onboarding' => false ) );
		$this->assertFalse( get_option( OnboardingService::GATE_SINCE_OPTION ), 'nothing goes live while onboarding is off' );

		update_option( 'buddynext_features', array( 'onboarding' => true ) );
		$since = (int) get_option( OnboardingService::GATE_SINCE_OPTION );
		$this->assertEqualsWithDelta( time(), $since, 5, 'the Features save that turns onboarding on stamps it' );

		update_option( 'buddynext_features', array( 'onboarding' => false ) );
		update_option( 'buddynext_features', array( 'onboarding' => true ) );
		$this->assertSame( $since, (int) get_option( OnboardingService::GATE_SINCE_OPTION ), 'the first stamp is never moved' );
	}

	public function test_an_unknown_member_is_never_required(): void {
		$this->assertFalse( buddynext_service( 'onboarding' )->is_required_for( 999999 ) );
	}
}
