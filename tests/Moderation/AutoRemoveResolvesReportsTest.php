<?php // phpcs:disable Squiz.Commenting.FunctionComment.Missing, Squiz.Commenting.VariableComment.Missing, Generic.Commenting.DocComment.MissingShort -- concise, self-describing test methods and fixtures.
/**
 * An automated rule's takedown resolves the content's open reports as the
 * system, like a manual removal (card 10556665592), and the 1.3.1 upgrade step
 * resolves the reports such takedowns left open before.
 *
 * @package BuddyNext\Tests\Moderation
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Moderation;

use BuddyNext\Comments\CommentService;
use BuddyNext\Core\Installer;
use BuddyNext\Feed\PostService;
use BuddyNext\Moderation\ModerationService;

/**
 * @covers \BuddyNext\Moderation\ModerationService::report
 * @covers \BuddyNext\Moderation\ModerationService::resolve_reports_on_removed_content
 */
class AutoRemoveResolvesReportsTest extends \WP_UnitTestCase {

	private ModerationService $service;
	private int $post_id;

	public function set_up(): void {
		parent::set_up();
		Installer::run();
		update_option( 'buddynext_auto_hide_threshold', 0 );
		$this->service = new ModerationService();
		$this->post_id = (int) ( new PostService() )->create( self::factory()->user->create(), array( 'content' => 'reported', 'type' => 'text' ) );
	}

	public function tear_down(): void {
		remove_all_filters( 'buddynext_moderation_auto_actions' );
		parent::tear_down();
	}

	private function reports( string $type, int $id ): array {
		global $wpdb;
		return (array) $wpdb->get_results(
			$wpdb->prepare( "SELECT status, resolved_by FROM {$wpdb->prefix}bn_reports WHERE object_type = %s AND object_id = %d", $type, $id ),
			ARRAY_A
		);
	}

	private function auto_remove_on_next_report(): void {
		add_filter(
			'buddynext_moderation_auto_actions',
			static fn() => array(
				array(
					'action'     => 'remove',
					'reason'     => 'reported too often',
					'audit_note' => 'rule X',
				),
			)
		);
	}

	public function test_auto_removal_resolves_every_open_report_as_system(): void {
		global $wpdb;

		$this->service->report( self::factory()->user->create(), 'post', $this->post_id, 'spam' );
		$this->auto_remove_on_next_report();
		$this->service->report( self::factory()->user->create(), 'post', $this->post_id, 'spam' );

		$this->assertSame( 'deleted', $wpdb->get_var( $wpdb->prepare( "SELECT status FROM {$wpdb->prefix}bn_posts WHERE id = %d", $this->post_id ) ) );
		foreach ( $this->reports( 'post', $this->post_id ) as $row ) {
			$this->assertSame( 'resolved', $row['status'] );
			$this->assertSame( '0', (string) $row['resolved_by'] );
		}
		$this->assertSame(
			1,
			(int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}bn_mod_log WHERE actor_id = 0 AND action = 'remove_content' AND note LIKE 'Automated rule removal: rule X%'" )
		);
	}

	public function test_auto_removal_of_a_comment_resolves_its_reports(): void {
		$comment = (int) ( new CommentService() )->create( self::factory()->user->create(), 'post', $this->post_id, 'bad' );
		$this->auto_remove_on_next_report();
		$this->service->report( self::factory()->user->create(), 'comment', $comment, 'spam' );

		$this->assertSame( 1, (int) ( new CommentService() )->get( $comment )['is_deleted'] );
		$this->assertSame( array( 'resolved' ), array_unique( wp_list_pluck( $this->reports( 'comment', $comment ), 'status' ) ) );
	}

	public function test_a_rule_that_removes_nothing_leaves_reports_open(): void {
		$this->auto_remove_on_next_report();
		$this->service->report( self::factory()->user->create(), 'user', self::factory()->user->create(), 'spam' );

		global $wpdb;
		$this->assertSame( 'pending', $wpdb->get_var( "SELECT status FROM {$wpdb->prefix}bn_reports ORDER BY id DESC LIMIT 1" ) );
	}

	public function test_upgrade_step_resolves_only_reports_on_removed_content_without_notifying(): void {
		global $wpdb;

		$live    = (int) ( new PostService() )->create( self::factory()->user->create(), array( 'content' => 'live', 'type' => 'text' ) );
		$comment = (int) ( new CommentService() )->create( self::factory()->user->create(), 'post', $live, 'gone' );
		$r1      = self::factory()->user->create();
		$r2      = self::factory()->user->create();
		foreach ( array( array( 'post', $this->post_id ), array( 'post', $live ), array( 'comment', $comment ) ) as $target ) {
			$this->service->report( $r1, $target[0], $target[1], 'spam' );
			$this->service->report( $r2, $target[0], $target[1], 'spam' );
		}
		// The pre-1.3.1 state: removed by a rule, reports still open.
		$wpdb->update( $wpdb->prefix . 'bn_posts', array( 'status' => 'deleted' ), array( 'id' => $this->post_id ) );
		$wpdb->update( $wpdb->prefix . 'bn_comments', array( 'is_deleted' => 1 ), array( 'id' => $comment ) );
		$notes_before = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}bn_notifications" );

		$last = $this->service->resolve_reports_on_removed_content( 0 );
		$this->assertGreaterThan( 0, $last );
		$this->assertSame( 0, $this->service->resolve_reports_on_removed_content( $last ), 'Nothing is left.' );

		$this->assertSame( array( 'resolved' ), array_unique( wp_list_pluck( $this->reports( 'post', $this->post_id ), 'status' ) ) );
		$this->assertSame( array( 'resolved' ), array_unique( wp_list_pluck( $this->reports( 'comment', $comment ), 'status' ) ) );
		$this->assertSame( array( 'pending' ), array_unique( wp_list_pluck( $this->reports( 'post', $live ), 'status' ) ), 'Live content keeps its reports.' );
		$this->assertSame( $notes_before, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}bn_notifications" ), 'No reporter is notified.' );
		$this->assertSame(
			2,
			(int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}bn_mod_log WHERE actor_id = 0 AND action = 'resolve_report' AND note LIKE 'Closed on update%'" ),
			'One log row per removed item.'
		);
	}

	public function test_upgrade_queues_the_step_once_below_schema_79(): void {
		$hook = \BuddyNext\Moderation\ModerationListener::STALE_REPORTS_HOOK;
		$step = new \ReflectionMethod( Installer::class, 'maybe_migrate_removed_content_reports' );
		as_unschedule_all_actions( $hook );

		$step->invoke( null, 79 );
		$this->assertFalse( as_has_scheduled_action( $hook ), 'A site already on 79 queues nothing.' );

		$step->invoke( null, 78 );
		$this->assertTrue( as_has_scheduled_action( $hook, array( 0 ) ) );
		as_unschedule_all_actions( $hook );
	}

	public function test_a_failed_write_stops_the_clean_up_without_logging(): void {
		global $wpdb;

		$this->service->report( self::factory()->user->create(), 'post', $this->post_id, 'spam' );
		$wpdb->update( $wpdb->prefix . 'bn_posts', array( 'status' => 'deleted' ), array( 'id' => $this->post_id ) );
		$break = static fn( $sql ) => 0 === strpos( ltrim( $sql ), 'UPDATE' ) && false !== strpos( $sql, 'bn_reports' ) ? 'UPDATE bn_missing_table SET x = 1' : $sql;
		add_filter( 'query', $break );
		$suppress = $wpdb->suppress_errors( true );
		$logged   = ini_set( 'error_log', '/dev/null' ); // phpcs:ignore WordPress.PHP.IniSet.Risky

		$last = $this->service->resolve_reports_on_removed_content( 0 );

		ini_set( 'error_log', (string) $logged ); // phpcs:ignore WordPress.PHP.IniSet.Risky
		$wpdb->suppress_errors( $suppress );
		remove_filter( 'query', $break );

		$this->assertSame( 0, $last, 'The chain stops.' );
		$this->assertSame( array( 'pending' ), array_unique( wp_list_pluck( $this->reports( 'post', $this->post_id ), 'status' ) ) );
		$this->assertSame( 0, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}bn_mod_log WHERE note LIKE 'Closed on update%'" ), 'Nothing is logged for reports left open.' );
	}
}
