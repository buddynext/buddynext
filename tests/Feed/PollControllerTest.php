<?php
/**
 * Poll routes report the vote as it stands and whether it can still change.
 *
 * @package BuddyNext\Tests\Feed
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Feed;

use BuddyNext\Core\Installer;
use BuddyNext\Feed\PostService;

/**
 * POST /posts/{id}/vote, GET /posts/{id}/my-vote and GET /posts/{id}/poll.
 *
 * @covers \BuddyNext\Feed\PollController
 */
class PollControllerTest extends \WP_UnitTestCase {

	private int $voter;
	private int $poll_id;
	private int $option_a;

	public function set_up(): void {
		parent::set_up();
		Installer::run();
		$author        = self::factory()->user->create();
		$this->voter   = self::factory()->user->create();
		$this->poll_id = ( new PostService() )->create(
			$author,
			array(
				'type'    => 'poll',
				'content' => 'Pick one',
				'options' => array( 'A', 'B' ),
			)
		);
		$this->option_a = (int) ( new PostService() )->get( $this->poll_id )['poll_options'][0]['id'];
		wp_set_current_user( $this->voter );
	}

	private function vote(): array {
		$request = new \WP_REST_Request( 'POST', "/buddynext/v1/posts/{$this->poll_id}/vote" );
		$request->set_param( 'option_id', $this->option_a );
		return rest_do_request( $request )->get_data();
	}

	/**
	 * The same option again takes the vote back, and the answer says so (it said voted:true).
	 */
	public function test_taking_a_vote_back_answers_not_voted(): void {
		$first = $this->vote();
		$this->assertTrue( $first['voted'] );
		$this->assertSame( $this->option_a, $first['option_id'] );
		$this->assertFalse( $first['vote_final'] );

		$again = $this->vote();
		$this->assertFalse( $again['voted'] );
		$this->assertNull( $again['option_id'] );
	}

	/**
	 * After the deadline the vote is final, on every poll route and on the feed card.
	 */
	public function test_a_closed_poll_reports_the_vote_as_final(): void {
		$this->vote();
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update( $wpdb->prefix . 'bn_poll_options', array( 'end_date' => gmdate( 'Y-m-d H:i:s', time() - 60 ) ), array( 'post_id' => $this->poll_id ) );
		PostService::flush_cache( $this->poll_id );

		$mine = rest_do_request( new \WP_REST_Request( 'GET', "/buddynext/v1/posts/{$this->poll_id}/my-vote" ) )->get_data();
		$this->assertTrue( $mine['vote_final'] );
		$this->assertSame( $this->option_a, $mine['option_id'] );

		$poll = rest_do_request( new \WP_REST_Request( 'GET', "/buddynext/v1/posts/{$this->poll_id}/poll" ) )->get_data();
		$this->assertTrue( $poll['vote_final'] );

		$card = rest_do_request( new \WP_REST_Request( 'GET', "/buddynext/v1/posts/{$this->poll_id}" ) )->get_data();
		$this->assertTrue( $card['vote_final'] ?? null, 'The feed card carries vote_final.' );

		$this->assertSame( 403, rest_do_request( ( function () {
			$r = new \WP_REST_Request( 'POST', "/buddynext/v1/posts/{$this->poll_id}/vote" );
			$r->set_param( 'option_id', $this->option_a );
			return $r;
		} )() )->get_status(), 'A final vote cannot be taken back.' );
	}

	/**
	 * An open poll is not final on the card.
	 */
	public function test_an_open_poll_card_is_not_final(): void {
		$card = rest_do_request( new \WP_REST_Request( 'GET', "/buddynext/v1/posts/{$this->poll_id}" ) )->get_data();
		$this->assertFalse( $card['vote_final'] );
	}
}
