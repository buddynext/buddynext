<?php
/**
 * CronScheduler never asks Action Scheduler before it is ready.
 *
 * The schema upgrade runs on init priority 0 and Action Scheduler starts on init priority 1. A job
 * queued or looked up in that gap was refused with "called before the Action Scheduler data store
 * was initialized" (seen on a 1.3.0 -> 1.3.1 upgrade). enqueue_once() and cancel() now wait for
 * action_scheduler_init; the lookups answer "nothing" without asking.
 *
 * @package BuddyNext\Tests\Core
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Core;

use BuddyNext\Core\CronScheduler;

/**
 * Action Scheduler readiness.
 *
 * @covers \BuddyNext\Core\CronScheduler::enqueue_once
 * @covers \BuddyNext\Core\CronScheduler::cancel
 * @covers \BuddyNext\Core\CronScheduler::has_pending
 * @covers \BuddyNext\Core\CronScheduler::is_scheduled
 * @covers \BuddyNext\Core\CronScheduler::next_run
 * @covers \BuddyNext\Core\CronScheduler::find
 */
class CronSchedulerReadyTest extends \WP_UnitTestCase {

	private const HOOK = 'bn_test_ready_job';

	/**
	 * Saved readiness state.
	 *
	 * @var array{actions: mixed, filters: array}
	 */
	private array $saved;

	/**
	 * Clear the test hook's rows and remember the real readiness state.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();
		global $wp_actions, $wp_current_filter;
		as_unschedule_all_actions( self::HOOK );
		$this->saved = array(
			'actions' => $wp_actions['action_scheduler_init'] ?? null,
			'filters' => $wp_current_filter,
		);
	}

	/**
	 * Restore readiness and clear the test hook's rows.
	 *
	 * @return void
	 */
	public function tear_down(): void {
		global $wp_actions, $wp_current_filter;
		$wp_actions['action_scheduler_init'] = $this->saved['actions'];
		$wp_current_filter                   = $this->saved['filters'];
		remove_all_actions( 'action_scheduler_init' );
		as_unschedule_all_actions( self::HOOK );
		parent::tear_down();
	}

	/**
	 * Pretend this request is inside init, before Action Scheduler started.
	 *
	 * @return void
	 */
	private function before_ready(): void {
		global $wp_actions, $wp_current_filter;
		unset( $wp_actions['action_scheduler_init'] );
		$wp_current_filter[] = 'init';
	}

	/**
	 * A job queued before Action Scheduler is ready waits and is queued once it starts.
	 *
	 * @return void
	 */
	public function test_enqueue_before_ready_waits_for_action_scheduler(): void {
		$this->before_ready();

		$this->assertTrue( CronScheduler::enqueue_once( self::HOOK, array( 7 ) ) );
		$this->assertFalse( CronScheduler::has_pending( self::HOOK ), 'nothing asked or queued yet' );

		global $wp_actions, $wp_current_filter;
		array_pop( $wp_current_filter );
		$wp_actions['action_scheduler_init'] = 1;
		do_action( 'action_scheduler_init' );

		$this->assertTrue( CronScheduler::has_pending( self::HOOK, array( 7 ) ) );
	}

	/**
	 * Lookups made before Action Scheduler is ready answer "nothing" and raise no notice.
	 *
	 * @return void
	 */
	public function test_lookups_before_ready_ask_nothing(): void {
		as_enqueue_async_action( self::HOOK, array( 1 ), 'buddynext' );
		$this->before_ready();

		$this->assertFalse( CronScheduler::has_pending( self::HOOK ) );
		$this->assertFalse( CronScheduler::is_scheduled( self::HOOK ) );
		$this->assertFalse( CronScheduler::next_run( self::HOOK ) );
		$this->assertSame( array(), CronScheduler::find( array( 'hook' => self::HOOK ) ) );
	}

	/**
	 * A cancel made before Action Scheduler is ready runs once it starts.
	 *
	 * @return void
	 */
	public function test_cancel_before_ready_runs_once_ready(): void {
		as_enqueue_async_action( self::HOOK, array( 2 ), 'buddynext' );
		$this->before_ready();

		CronScheduler::cancel( self::HOOK, array( 2 ), 'buddynext' );

		global $wp_actions, $wp_current_filter;
		array_pop( $wp_current_filter );
		$wp_actions['action_scheduler_init'] = 1;
		$this->assertTrue( CronScheduler::has_pending( self::HOOK, array( 2 ) ), 'still queued until Action Scheduler starts' );
		do_action( 'action_scheduler_init' );

		$this->assertFalse( CronScheduler::has_pending( self::HOOK, array( 2 ) ) );
	}

	/**
	 * Loaded after init (a plugin activated in this request), nothing waits: the caller's fallback runs.
	 *
	 * @return void
	 */
	public function test_enqueue_after_init_without_action_scheduler_reports_nothing_queued(): void {
		global $wp_actions;
		unset( $wp_actions['action_scheduler_init'] );

		$this->assertFalse( CronScheduler::enqueue_once( self::HOOK, array( 3 ) ) );
	}

	/**
	 * Once ready, next_run() reports the pending run and is_scheduled() sees it.
	 *
	 * @return void
	 */
	public function test_ready_lookups_report_the_pending_run(): void {
		$at = time() + HOUR_IN_SECONDS;
		as_schedule_single_action( $at, self::HOOK, array( 4 ), 'buddynext' );

		$this->assertSame( $at, CronScheduler::next_run( self::HOOK, array( 4 ) ) );
		$this->assertTrue( CronScheduler::is_scheduled( self::HOOK, array( 4 ) ) );
	}
}
