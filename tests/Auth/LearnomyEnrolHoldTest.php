<?php
/**
 * A suspended member cannot enrol in a Learnomy course, whatever the request method.
 *
 * @package BuddyNext\Tests\Auth
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Auth;

/**
 * BuddyNext's half of the Learnomy seam: learnomy_pre_enroll (Learnomy's own
 * filter, run for every enrolment). The GET enrol link passes the method-based
 * hold, so suspension is checked directly.
 *
 * @covers \BuddyNext\Auth\RestHoldGate::refuse_suspended_enrolment
 */
class LearnomyEnrolHoldTest extends \WP_UnitTestCase {

	/**
	 * Tables.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();
		\BuddyNext\Core\Installer::run();
		$_SERVER['REQUEST_METHOD'] = 'GET';
	}

	/**
	 * Restore.
	 *
	 * @return void
	 */
	public function tear_down(): void {
		unset( $_SERVER['REQUEST_METHOD'] );
		parent::tear_down();
	}

	/**
	 * A suspended member.
	 *
	 * @return int
	 */
	private function suspended(): int {
		$member = self::factory()->user->create();
		( new \BuddyNext\Moderation\ModerationService() )->suspend_user( $member, 0, 'test', array( 'duration_days' => 30 ) );

		return $member;
	}

	/**
	 * A suspended member enrolling themselves (GET link) is refused with the appeal link.
	 *
	 * @return void
	 */
	public function test_a_suspended_member_cannot_enrol(): void {
		$member = $this->suspended();
		wp_set_current_user( $member );

		$answer = apply_filters( 'learnomy_pre_enroll', true, $member, 7, 'free' );

		$this->assertWPError( $answer );
		$this->assertSame( 'forbidden', $answer->get_error_code() );
		$this->assertArrayHasKey( 'appeal_url', (array) $answer->get_error_data() );
	}

	/**
	 * A member in good standing enrols.
	 *
	 * @return void
	 */
	public function test_a_member_in_good_standing_enrols(): void {
		$member = self::factory()->user->create();
		wp_set_current_user( $member );
		$this->assertTrue( apply_filters( 'learnomy_pre_enroll', true, $member, 7, 'free' ) );
	}

	/**
	 * An administrator enrolling a suspended member (or a paid-order webhook with no session) is not refused:
	 * the person acting is judged, like Eventonomy registrations.
	 *
	 * @return void
	 */
	public function test_someone_else_enrolling_the_member_is_not_refused(): void {
		$member = $this->suspended();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertTrue( apply_filters( 'learnomy_pre_enroll', true, $member, 7, 'manual' ) );
		wp_set_current_user( 0 );
		$this->assertTrue( apply_filters( 'learnomy_pre_enroll', true, $member, 7, 'purchase' ) );
	}

	/**
	 * Deny by default: every self-service or unknown source is refused for a suspended member,
	 * including a purchase or subscription with no paid record (a free checkout).
	 *
	 * @return void
	 */
	public function test_a_suspended_member_is_refused_on_every_untrusted_source(): void {
		$member = $this->suspended();
		wp_set_current_user( $member );
		foreach ( array( 'learning_path', 'cohort', 'purchase', 'subscription', 'membership', 'a_future_source' ) as $source ) {
			$this->assertWPError( apply_filters( 'learnomy_pre_enroll', true, $member, 7, $source ), $source );
		}
	}

	/**
	 * The trusted sources (an admin or integration acting) go through even in the member's own request.
	 *
	 * @return void
	 */
	public function test_trusted_sources_go_through(): void {
		$member = $this->suspended();
		wp_set_current_user( $member );
		foreach ( array( 'manual', 'grant', 'provision', 'lti' ) as $source ) {
			$this->assertTrue( apply_filters( 'learnomy_pre_enroll', true, $member, 7, $source ), $source );
		}
	}

	/**
	 * A gateway webhook runs with no session: the actor is not the enrollee, so it goes through.
	 *
	 * @return void
	 */
	public function test_a_webhook_purchase_goes_through(): void {
		$member = $this->suspended();
		wp_set_current_user( 0 );
		$this->assertTrue( apply_filters( 'learnomy_pre_enroll', true, $member, 7, 'purchase' ) );
	}

	/**
	 * Joining a Space by invite code enrols through source "space": a self-service join, refused.
	 *
	 * @return void
	 */
	public function test_a_suspended_member_joining_by_code_is_refused(): void {
		$member = $this->suspended();
		wp_set_current_user( $member );
		$this->assertWPError( apply_filters( 'learnomy_pre_enroll', true, $member, 7, 'space' ) );
	}

	/**
	 * The enrollee is judged, not the actor: a suspended instructor enrolling someone else
	 * is not refused, and a member in good standing is never refused for someone else's state.
	 *
	 * @return void
	 */
	public function test_actor_and_enrollee_differ(): void {
		$instructor = $this->suspended();
		$student    = self::factory()->user->create();
		wp_set_current_user( $instructor );
		$this->assertTrue( apply_filters( 'learnomy_pre_enroll', true, $student, 7, 'manual' ) );
		$this->assertTrue( apply_filters( 'learnomy_pre_enroll', true, $student, 7, 'free' ) );
	}

	/**
	 * A refusal another plugin already gave is kept.
	 *
	 * @return void
	 */
	public function test_an_earlier_refusal_is_kept(): void {
		$member = self::factory()->user->create();
		wp_set_current_user( $member );
		$earlier = new \WP_Error( 'full', 'Course full' );
		$this->assertSame( $earlier, apply_filters( 'learnomy_pre_enroll', $earlier, $member, 7, 'free' ) );
	}
}
