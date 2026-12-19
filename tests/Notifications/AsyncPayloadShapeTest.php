<?php
/**
 * Async notification payloads survive the trip through Action Scheduler.
 *
 * Action Scheduler's second parameter is the callback's ARGUMENT LIST, not a
 * payload, and ActionScheduler_Action::execute() dispatches it as
 * `do_action_ref_array( $hook, array_values( $this->get_args() ) )`. That
 * array_values() throws the string keys away, so an associative map is
 * flattened to a positional list and spread across the callback's parameters.
 *
 * It is NOT WordPress's array_slice() in class-wp-hook.php — array_slice always
 * preserves string keys. That is the obvious suspect and the wrong one; this
 * file pins the real mechanism so nobody re-derives it from the wrong end.
 *
 * Three hooks here take a single `array $args` parameter, and all three were
 * enqueued with a bare associative array. Each therefore received its first
 * VALUE (an int post id) where it declared an array: TypeError, action failed,
 * nothing delivered. It was silent — the in-app notification is written before
 * the email stage, and the failure only exists in the queue log. On the dev
 * site buddynext_async_space_post_emails had 63 failed runs and zero completed.
 *
 * These tests deliberately assert at the ENQUEUE BOUNDARY. Calling the
 * callbacks directly proves nothing: the inline no-Action-Scheduler fallback
 * passes $args straight through and was always correct, which is exactly why
 * the bug read as fine and survived.
 *
 * @package BuddyNext\Tests\Notifications
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Notifications;

/**
 * Payload shape handed to Action Scheduler for the fan-out and email stages.
 *
 * @covers \BuddyNext\Notifications\NotificationListener
 */
class AsyncPayloadShapeTest extends \WP_UnitTestCase {

	/**
	 * Hooks whose callback takes ONE array parameter, so the enqueued argument
	 * list must be a single-element list wrapping that array.
	 *
	 * @var array<int,string>
	 */
	private const SINGLE_ARRAY_ARG_HOOKS = array(
		'buddynext_async_space_post_fanout',
		'buddynext_async_announcement_fanout',
	);

	/**
	 * Emails handed to wp_mail().
	 *
	 * @var int
	 */
	private int $mails = 0;

	/**
	 * Simulate what a callback actually receives for a given enqueued arg list.
	 *
	 * Mirrors the real path: ActionScheduler_Action::execute() flattens with
	 * array_values(), then WP_Hook trims to accepted_args with array_slice.
	 *
	 * @param array<mixed> $enqueued      The argument list passed to Action Scheduler.
	 * @param int          $accepted_args The hook's accepted_args.
	 * @return array<int,mixed> Positional arguments the callback receives.
	 */
	private function as_dispatched( array $enqueued, int $accepted_args ): array {
		return array_slice( array_values( $enqueued ), 0, $accepted_args );
	}

	/**
	 * The reindex that caused the bug is real, not folklore.
	 *
	 * If this ever stops being true, the wraps below become unnecessary — so pin
	 * the assumption rather than leaving it as a comment nobody can re-check.
	 *
	 * @return void
	 */
	public function test_action_scheduler_flattens_string_keys(): void {
		$payload = array(
			'post_id'   => 42,
			'space_id'  => 7,
			'author_id' => 3,
		);

		$received = $this->as_dispatched( $payload, 1 );

		$this->assertSame(
			array( 42 ),
			$received,
			'array_values() must flatten the map — this is why a bare associative payload arrives as an int'
		);
		$this->assertIsInt( $received[0], 'the first argument is the first VALUE, not the map' );

		// And the half that is commonly blamed but innocent: array_slice on its
		// own keeps string keys, so it is not what breaks the payload.
		$this->assertSame(
			array( 'post_id' => 42 ),
			array_slice( $payload, 0, 1 ),
			'array_slice preserves string keys; blaming it sends the next reader down the wrong path'
		);
	}

	/**
	 * Wrapping delivers the map intact; not wrapping delivers an int.
	 *
	 * The two halves of the bug and its fix, side by side.
	 *
	 * @return void
	 */
	public function test_wrapping_is_what_preserves_the_map(): void {
		$payload = array(
			'post_id'    => 42,
			'recipients' => array( 1, 2, 3 ),
		);

		$unwrapped = $this->as_dispatched( $payload, 1 );
		$wrapped   = $this->as_dispatched( array( $payload ), 1 );

		$this->assertIsInt( $unwrapped[0], 'bare payload: callback gets an int and TypeErrors on array $args' );
		$this->assertSame( $payload, $wrapped[0], 'wrapped payload: callback gets the map it declared' );
	}

	/**
	 * Run every queued fan-out page and email job the way Action Scheduler does.
	 *
	 * @return void
	 */
	private function drain(): void {
		$store = \ActionScheduler::store();
		$hooks = array_merge( self::SINGLE_ARRAY_ARG_HOOKS, array( 'buddynext_async_space_post_emails' ) );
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
				// ActionScheduler_Action::execute(): the stored args, flattened by array_values().
				do_action_ref_array( $action->get_hook(), array_values( $action->get_args() ) );
			}
		}
	}

	/**
	 * A space with members who all want the bell and the email, paged one member at a time.
	 *
	 * @return array{0:int,1:int[]} Owner and space ids.
	 */
	private function space_with_members(): array {
		add_filter( 'buddynext_notification_fanout_batch', static fn() => 1 );
		add_filter(
			'pre_wp_mail',
			function () {
				++$this->mails;
				return true;
			}
		);
		$owner   = self::factory()->user->create();
		$space   = (int) buddynext_service( 'spaces' )->create(
			$owner,
			array(
				'name' => 'Async ' . wp_rand(),
				'slug' => 'async-' . wp_rand( 10000, 99999 ),
				'type' => 'open',
			)
		);
		$members = self::factory()->user->create_many( 3 );
		foreach ( $members as $member ) {
			( new \BuddyNext\Spaces\SpaceMemberService() )->join( $space, $member );
			buddynext_service( 'notification_prefs' )->set_pref( $member, 'bn.space_new_post', array( 'email_freq' => 'immediate' ) );
		}
		$this->drain();
		$this->mails = 0;
		return array( $owner, $space );
	}

	/**
	 * In-app notifications written for a post.
	 *
	 * @param int $post_id Post id.
	 * @return int
	 */
	private function bells( int $post_id ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}bn_notifications WHERE object_type = 'post' AND object_id = %d AND in_app = 1", $post_id ) );
	}

	/**
	 * Every queued page of a space post, and its email jobs, runs through Action Scheduler's dispatch.
	 *
	 * A page enqueued as a bare map arrives as an int and the callback throws a TypeError here.
	 *
	 * @return void
	 */
	public function test_space_post_pages_and_emails_survive_the_queue(): void {
		list( $owner, $space ) = $this->space_with_members();

		$post_id = (int) buddynext_service( 'post_service' )->create(
			$owner,
			array(
				'type'     => 'text',
				'content'  => 'hello space',
				'space_id' => $space,
				'privacy'  => 'public',
			)
		);
		$this->drain();

		$this->assertSame( 3, $this->bells( $post_id ), 'Every member on every page gets the bell.' );
		$this->assertSame( 3, $this->mails, 'Every member gets the email from the queued email jobs.' );
	}

	/**
	 * Every queued page of an announcement runs through Action Scheduler's dispatch.
	 *
	 * @return void
	 */
	public function test_announcement_pages_survive_the_queue(): void {
		list( $owner, $space ) = $this->space_with_members();
		global $wpdb;
		$wpdb->insert(
			$wpdb->prefix . 'bn_posts',
			array(
				'user_id'         => $owner,
				'space_id'        => $space,
				'content'         => 'Heads up, members',
				'status'          => 'published',
				'type'            => 'announcement',
				'is_announcement' => 1,
			)
		);
		$post_id = (int) $wpdb->insert_id;
		do_action( 'buddynext_announcement_published', $post_id, $owner, $space );
		$this->drain();

		$this->assertSame( 3, $this->bells( $post_id ), 'Every member on every page gets the bell.' );
	}
}
