<?php // phpcs:disable Squiz.Commenting.FunctionComment.Missing -- concise, self-describing test methods.
/**
 * A post deleted or held before its queued fan-out runs notifies nobody (card 10570367436).
 *
 * Announcements fan out entirely in Action Scheduler, and a space post's later pages and
 * its email stage do too. Those jobs used to run against whatever was queued: an
 * announcement deleted before the queue ran still sent every member a bell and an email
 * with an empty excerpt and a link to the deleted post.
 *
 * @package BuddyNext\Tests\Notifications
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Notifications;

use WP_UnitTestCase;

class AnnouncementDeletedBeforeFanoutTest extends WP_UnitTestCase {

	/** @var int */
	private int $mails = 0;

	private int $owner;

	private int $space;

	/** @var int[] */
	private array $members;

	public function set_up(): void {
		parent::set_up();
		$this->owner   = self::factory()->user->create();
		$this->space   = (int) buddynext_service( 'spaces' )->create( $this->owner, array( 'name' => 'Fan ' . wp_rand(), 'slug' => 'fan-' . wp_rand( 10000, 99999 ), 'type' => 'open' ) );
		$this->members = self::factory()->user->create_many( 3 );
		foreach ( $this->members as $member ) {
			( new \BuddyNext\Spaces\SpaceMemberService() )->join( $this->space, $member );
			buddynext_service( 'notification_prefs' )->set_pref( $member, 'bn.space_new_post', array( 'email_freq' => 'immediate' ) );
		}
		$this->drain();
		$this->mails = 0;
		add_filter(
			'pre_wp_mail',
			function () {
				++$this->mails;
				return true;
			}
		);
	}

	private function drain(): void {
		$store = \ActionScheduler::store();
		$hooks = array( 'buddynext_async_announcement_fanout', 'buddynext_async_space_post_fanout', 'buddynext_async_space_post_emails' );
		for ( $guard = 0; $guard < 50; $guard++ ) {
			$actions = array();
			foreach ( $hooks as $hook ) {
				$actions += as_get_scheduled_actions(
					array(
						'hook'     => $hook,
						'status'   => 'pending',
						'per_page' => 50,
					)
				);
			}
			if ( array() === $actions ) {
				return;
			}
			foreach ( $actions as $id => $action ) {
				$store->mark_complete( $id );
				do_action_ref_array( $action->get_hook(), array_values( $action->get_args() ) );
			}
		}
	}

	private function announcement(): int {
		global $wpdb;
		$wpdb->insert(
			$wpdb->prefix . 'bn_posts',
			array(
				'user_id'         => $this->owner,
				'space_id'        => $this->space,
				'content'         => 'Heads up, members',
				'status'          => 'published',
				'type'            => 'announcement',
				'is_announcement' => 1,
			)
		);
		$post_id = (int) $wpdb->insert_id;
		do_action( 'buddynext_announcement_published', $post_id, $this->owner, $this->space );
		return $post_id;
	}

	private function bells( int $post_id ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}bn_notifications WHERE object_type = 'post' AND object_id = %d AND in_app = 1", $post_id ) );
	}

	public function test_published_announcement_reaches_every_member(): void {
		$post_id = $this->announcement();
		$this->drain();

		$this->assertSame( 3, $this->bells( $post_id ), 'positive control: one bell per member' );
		$this->assertSame( 3, $this->mails, 'positive control: one email per member' );
	}

	/** Someone still waiting for approval hears nothing from inside: site-wide, Space announcement or Space post. */
	public function test_a_person_awaiting_approval_gets_no_bell_and_no_email(): void {
		global $wpdb;
		$held = $this->members[1];
		update_user_meta( $held, 'bn_pending_approval', '1' );
		$to = array();
		add_filter(
			'pre_wp_mail',
			static function ( $sent, array $mail ) use ( &$to ) {
				$to = array_merge( $to, (array) $mail['to'] );
				return true;
			},
			20,
			2
		);

		$in_space = $this->announcement();
		$wpdb->insert(
			$wpdb->prefix . 'bn_posts',
			array(
				'user_id'         => $this->owner,
				'content'         => 'Heads up, everyone',
				'status'          => 'published',
				'type'            => 'announcement',
				'is_announcement' => 1,
			)
		);
		$site_wide = (int) $wpdb->insert_id;
		do_action( 'buddynext_announcement_published', $site_wide, $this->owner, 0 );
		$post = (int) buddynext_service( 'post_service' )->create( $this->owner, array( 'type' => 'text', 'content' => 'New in the Space', 'space_id' => $this->space ) );
		$this->drain();

		foreach ( array( $in_space, $site_wide, $post ) as $id ) {
			$told = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT recipient_id FROM {$wpdb->prefix}bn_notifications WHERE object_type = 'post' AND object_id = %d", $id ) ) );
			$this->assertContains( $this->members[0], $told, 'positive control: a member is told' );
			$this->assertContains( $this->members[2], $told, 'and the member after the held one' );
			$this->assertNotContains( $held, $told, 'no row for the person awaiting approval' );
		}
		$this->assertContains( get_userdata( $this->members[0] )->user_email, $to );
		$this->assertNotContains( get_userdata( $held )->user_email, $to );
	}

	public function test_announcement_deleted_before_the_queue_runs_sends_nothing(): void {
		$post_id = $this->announcement();
		buddynext_service( 'post_service' )->delete( $post_id, $this->owner );
		$this->drain();

		$this->assertSame( 0, $this->bells( $post_id ) );
		$this->assertSame( 0, $this->mails );
	}

	public function test_announcement_held_before_the_queue_runs_sends_nothing(): void {
		global $wpdb;
		$post_id = $this->announcement();
		$wpdb->update( $wpdb->prefix . 'bn_posts', array( 'status' => 'pending' ), array( 'id' => $post_id ) );
		$this->drain();

		$this->assertSame( 0, $this->bells( $post_id ) );
		$this->assertSame( 0, $this->mails );
	}

	public function test_space_post_held_before_its_queued_pages_and_emails_run(): void {
		global $wpdb;
		// One member per page: the first page is written inline, the rest is queued.
		add_filter( 'buddynext_notification_fanout_batch', static fn() => 1 );
		$post_id = (int) buddynext_service( 'post_service' )->create( $this->owner, array( 'type' => 'text', 'content' => 'hello space', 'space_id' => $this->space, 'privacy' => 'public' ) );
		$this->assertSame( 1, $this->bells( $post_id ), 'precondition: only the inline page is written' );

		$wpdb->update( $wpdb->prefix . 'bn_posts', array( 'status' => 'pending' ), array( 'id' => $post_id ) );
		$this->drain();

		$this->assertSame( 1, $this->bells( $post_id ), 'the queued pages wrote no more bells' );
		$this->assertSame( 0, $this->mails, 'the queued email stage sent nothing' );
	}
}
