<?php
/**
 * An appeal decision writes one Moderation Log row that says what was decided,
 * about whom and on which appeal, whichever entry point decided it; an approval
 * that lifts the suspension also logs the lift.
 *
 * @package BuddyNext\Tests\Moderation
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Moderation;

use BuddyNext\Core\Installer;
use BuddyNext\Moderation\ModerationService;

/**
 * @covers \BuddyNext\Moderation\ModerationService::resolve_appeal
 */
class AppealDecisionLogTest extends \WP_UnitTestCase {

	private ModerationService $service;
	private int $member = 0;
	private int $admin  = 0;

	public function set_up(): void {
		parent::set_up();
		Installer::run();
		$this->service = new ModerationService();
		$this->member  = (int) self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$this->admin   = (int) self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $this->admin );
	}

	/**
	 * Log rows written for an appeal or its member since the appeal was filed.
	 *
	 * @param int $appeal_id Appeal id.
	 * @return array<int, array<string, mixed>>
	 */
	private function rows_after( int $appeal_id ): array {
		global $wpdb;
		return (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT action, object_type, object_id, target_user_id, note FROM {$wpdb->prefix}bn_mod_log
				 WHERE ( object_type = 'appeal' AND object_id = %d ) OR ( action IN ( 'unsuspend_user', 'resolve_appeal' ) AND target_user_id = %d )
				 ORDER BY id ASC",
				$appeal_id,
				$this->member
			),
			ARRAY_A
		);
	}

	private function file_appeal(): int {
		$this->service->suspend_user( $this->member, $this->admin, 'spam' );
		$appeal_id = $this->service->create_appeal( $this->member, 'Please review.' );
		$this->assertIsInt( $appeal_id );
		return $appeal_id;
	}

	public function test_approval_logs_the_decision_member_appeal_and_the_lift(): void {
		$appeal_id = $this->file_appeal();

		$this->assertTrue( $this->service->resolve_appeal( $appeal_id, $this->admin, 'approved', 'Fair point.' ) );

		$rows = $this->rows_after( $appeal_id );
		$this->assertSame( array( 'unsuspend_user', 'approve_appeal' ), array_column( $rows, 'action' ) );
		$this->assertSame( $this->member, (int) $rows[0]['target_user_id'], 'The lift names the member.' );
		$this->assertSame( 'appeal', $rows[1]['object_type'] );
		$this->assertSame( $appeal_id, (int) $rows[1]['object_id'] );
		$this->assertSame( $this->member, (int) $rows[1]['target_user_id'] );
		$this->assertSame( 'Fair point.', $rows[1]['note'] );
	}

	public function test_denial_logs_appeal_denied_for_the_member(): void {
		$appeal_id = $this->file_appeal();

		$this->assertTrue( $this->service->resolve_appeal( $appeal_id, $this->admin, 'denied', '' ) );

		$rows = $this->rows_after( $appeal_id );
		$this->assertSame( array( 'deny_appeal' ), array_column( $rows, 'action' ) );
		$this->assertSame( $this->member, (int) $rows[0]['target_user_id'] );
	}

	public function test_each_rest_route_logs_exactly_one_decision_row(): void {
		foreach ( array( 'approve' => 'approve_appeal', 'deny' => 'deny_appeal' ) as $route => $action ) {
			$this->service->unsuspend_user( $this->member, $this->admin );
			$appeal_id = $this->file_appeal();

			$response = rest_do_request( new \WP_REST_Request( 'POST', "/buddynext/v1/appeals/{$appeal_id}/{$route}" ) );
			$this->assertSame( 200, $response->get_status() );

			$decisions = array_values( array_filter( $this->rows_after( $appeal_id ), static fn( array $r ): bool => 'appeal' === $r['object_type'] ) );
			$this->assertSame( array( $action ), array_column( $decisions, 'action' ), "The {$route} route writes one row, not one per layer." );
			$this->assertSame( $this->member, (int) $decisions[0]['target_user_id'] );
		}
	}
}
