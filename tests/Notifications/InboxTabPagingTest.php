<?php // phpcs:disable Squiz.Commenting.FunctionComment.Missing -- concise, self-describing test methods.
/**
 * A type tab pages over every notification of its types (card 10570367613).
 *
 * The tabs used to filter one bounded batch of the newest notifications in PHP, so
 * with 60 newer follows an older mention was not under Mentions at all.
 *
 * @package BuddyNext\Tests\Notifications
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Notifications;

use BuddyNext\Notifications\NotificationService;
use WP_UnitTestCase;

class InboxTabPagingTest extends WP_UnitTestCase {

	private int $user;

	private int $sender;

	public function set_up(): void {
		parent::set_up();
		$this->user   = self::factory()->user->create();
		$this->sender = self::factory()->user->create();
	}

	/**
	 * Insert notifications of one type, $minutes_ago apart going back.
	 *
	 * @return int[] Ids, newest first.
	 */
	private function seed( string $type, int $count, int $start_minutes_ago ): array {
		global $wpdb;
		$ids = array();
		for ( $i = 0; $i < $count; $i++ ) {
			$wpdb->insert(
				$wpdb->prefix . 'bn_notifications',
				array(
					'recipient_id' => $this->user,
					'sender_id'    => $this->sender,
					'type'         => $type,
					'is_read'      => 0,
					'in_app'       => 1,
					'created_at'   => gmdate( 'Y-m-d H:i:s', time() - 60 * ( $start_minutes_ago + $i ) ),
				)
			);
			$ids[] = (int) $wpdb->insert_id;
		}
		return $ids;
	}

	public function test_an_old_mention_is_under_mentions_behind_sixty_newer_follows(): void {
		$mention = $this->seed( 'bn.mention', 1, 500 );
		$this->seed( 'bn.new_follower', 60, 1 );

		$page = ( new NotificationService() )->inbox_page( $this->user, 'mention', 1 );

		$this->assertSame( 1, $page['total'] );
		$this->assertSame( $mention, array_map( static fn( $i ) => (int) $i['id'], $page['items'] ) );
	}

	public function test_a_tab_pages_in_sql_with_a_true_total(): void {
		$mentions = $this->seed( 'bn.mention', 30, 200 );
		$this->seed( 'bn.new_follower', 60, 1 );
		$service = new NotificationService();

		$first  = $service->inbox_page( $this->user, 'mention', 1 );
		$second = $service->inbox_page( $this->user, 'mention', 2 );

		$this->assertSame( 30, $first['total'] );
		$this->assertCount( NotificationService::INBOX_PER_PAGE, $first['items'] );
		$this->assertSame( array_slice( $mentions, NotificationService::INBOX_PER_PAGE ), array_map( static fn( $i ) => (int) $i['id'], $second['items'] ) );
		foreach ( array_merge( $first['items'], $second['items'] ) as $item ) {
			$this->assertSame( 'bn.mention', $item['type'], 'only the tab\'s types' );
		}
	}

	public function test_rest_filter_takes_a_tab(): void {
		$mention = $this->seed( 'bn.mention', 1, 500 );
		$this->seed( 'bn.new_follower', 60, 1 );
		wp_set_current_user( $this->user );

		$request = new \WP_REST_Request( 'GET', '/buddynext/v1/me/notifications' );
		$request->set_param( 'filter', 'mention' );
		$request->set_param( 'per_page', 20 );
		$response = rest_do_request( $request );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( $mention, array_map( static fn( $i ) => (int) $i['id'], $response->get_data()['items'] ) );
	}
}
