<?php
/**
 * A publish time and an announcement expiry must make sense.
 *
 * The composer accepted a publish date in the past (the post went live at once and kept
 * a 2020 scheduled_at) and an announcement that expired before it was published. Every
 * writer goes through PostService, so that is where it is refused.
 *
 * @package BuddyNext\Tests\Feed
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Feed;

use BuddyNext\Core\Installer;
use BuddyNext\Feed\PostService;

/**
 * Past schedules and backwards announcement windows.
 *
 * @covers \BuddyNext\Feed\PostService::create
 * @covers \BuddyNext\Feed\PostService::update
 * @covers \BuddyNext\Feed\PostService::schedule_window_error
 */
class ScheduleWindowTest extends \WP_UnitTestCase {

	/**
	 * Admin author (may announce).
	 *
	 * @var int
	 */
	private $author = 0;

	/**
	 * Service under test.
	 *
	 * @var PostService
	 */
	private $posts;

	/**
	 * Admin author, announcements and scheduling on.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();
		Installer::install_schema();
		update_option( 'buddynext_features', array( 'announcements' => 1, 'scheduled-posts' => 1 ) );
		$this->author = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $this->author );
		$this->posts = new PostService();
	}

	/**
	 * UTC "Y-m-d H:i:s" at an offset from now.
	 *
	 * @param int $seconds Offset.
	 * @return string
	 */
	private function in( int $seconds ): string {
		return gmdate( 'Y-m-d H:i:s', time() + $seconds );
	}

	/**
	 * Count posts by this author.
	 *
	 * @return int
	 */
	private function post_count(): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}bn_posts WHERE user_id = %d", $this->author ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * A past publish date is refused with a 400 and nothing is written.
	 *
	 * @return void
	 */
	public function test_past_publish_date_is_refused(): void {
		$result = $this->posts->create( $this->author, array( 'content' => 'Late', 'scheduled_at' => '2020-01-01 09:00:00' ) );

		$this->assertWPError( $result );
		$this->assertSame( 'schedule_in_past', $result->get_error_code() );
		$this->assertSame( 400, $result->get_error_data()['status'] );
		$this->assertSame( 'Choose a publish time in the future.', $result->get_error_message() );
		$this->assertSame( 0, $this->post_count() );
	}

	/**
	 * Expiry before publish is refused.
	 *
	 * @return void
	 */
	public function test_expiry_before_publish_is_refused(): void {
		$result = $this->posts->create(
			$this->author,
			array(
				'type'                    => 'announcement',
				'content'                 => 'Backwards',
				'scheduled_at'            => $this->in( 20 * DAY_IN_SECONDS ),
				'announcement_expires_at' => $this->in( 10 * DAY_IN_SECONDS ),
			)
		);

		$this->assertWPError( $result );
		$this->assertSame( 'announcement_expiry_before_publish', $result->get_error_code() );
		$this->assertSame( 400, $result->get_error_data()['status'] );
		$this->assertSame( 0, $this->post_count() );
	}

	/**
	 * Expiry equal to publish is refused.
	 *
	 * @return void
	 */
	public function test_expiry_equal_to_publish_is_refused(): void {
		$when   = $this->in( 5 * DAY_IN_SECONDS );
		$result = $this->posts->create(
			$this->author,
			array(
				'type'                    => 'announcement',
				'content'                 => 'Equal',
				'scheduled_at'            => $when,
				'announcement_expires_at' => $when,
			)
		);

		$this->assertWPError( $result );
		$this->assertSame( 'announcement_expiry_before_publish', $result->get_error_code() );
	}

	/**
	 * A valid future schedule with a later expiry is accepted and stored as scheduled.
	 *
	 * @return void
	 */
	public function test_valid_future_schedule_is_accepted(): void {
		$id = $this->posts->create(
			$this->author,
			array(
				'type'                    => 'announcement',
				'content'                 => 'Fine',
				'scheduled_at'            => $this->in( 5 * DAY_IN_SECONDS ),
				'announcement_expires_at' => $this->in( 9 * DAY_IN_SECONDS ),
			)
		);

		$this->assertIsInt( $id );
		$this->assertSame( 'scheduled', $this->posts->get( $id )['status'] );
	}

	/**
	 * An unscheduled announcement with a future expiry is accepted; a past expiry is not.
	 *
	 * @return void
	 */
	public function test_unscheduled_announcement_with_future_expiry_is_accepted(): void {
		$ok = $this->posts->create(
			$this->author,
			array(
				'type'                    => 'announcement',
				'content'                 => 'Now',
				'announcement_expires_at' => $this->in( DAY_IN_SECONDS ),
			)
		);
		$this->assertIsInt( $ok );

		$past = $this->posts->create(
			$this->author,
			array(
				'type'                    => 'announcement',
				'content'                 => 'Already over',
				'announcement_expires_at' => $this->in( -DAY_IN_SECONDS ),
			)
		);
		$this->assertWPError( $past );
	}

	/**
	 * A publish time a few seconds old is clock skew: it publishes now, with no stale schedule.
	 *
	 * @return void
	 */
	public function test_clock_skew_grace_publishes_now(): void {
		$id = $this->posts->create( $this->author, array( 'content' => 'Skew', 'scheduled_at' => $this->in( -20 ) ) );

		$this->assertIsInt( $id );
		$row = $this->posts->get( $id );
		$this->assertSame( 'published', $row['status'] );
		$this->assertEmpty( $row['scheduled_at'] );
	}

	/**
	 * Editing a scheduled post into the past, or past its announcement's expiry, is refused.
	 *
	 * @return void
	 */
	public function test_editing_a_scheduled_post_into_an_invalid_state_is_refused(): void {
		$id = $this->posts->create(
			$this->author,
			array(
				'type'                    => 'announcement',
				'content'                 => 'Edit me',
				'scheduled_at'            => $this->in( 5 * DAY_IN_SECONDS ),
				'announcement_expires_at' => $this->in( 9 * DAY_IN_SECONDS ),
			)
		);
		$this->assertIsInt( $id );

		$past = $this->posts->update( $id, $this->author, array( 'scheduled_at' => '2020-01-01 09:00:00' ) );
		$this->assertWPError( $past );
		$this->assertSame( 'schedule_in_past', $past->get_error_code() );

		$after_expiry = $this->posts->update( $id, $this->author, array( 'scheduled_at' => $this->in( 12 * DAY_IN_SECONDS ) ) );
		$this->assertWPError( $after_expiry );
		$this->assertSame( 'announcement_expiry_before_publish', $after_expiry->get_error_code() );

		$this->assertNotWPError( $this->posts->update( $id, $this->author, array( 'scheduled_at' => $this->in( 6 * DAY_IN_SECONDS ) ) ) );
	}
}
