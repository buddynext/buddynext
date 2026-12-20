<?php
/**
 * Tests for the idempotency key on REST creates.
 *
 * @package BuddyNext\Tests\REST
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\REST;

use BuddyNext\Core\Installer;
use BuddyNext\REST\Router;
use WP_REST_Request;
use WP_REST_Server;

/**
 * Cross-cutting: POST /posts and POST /comments share BuddyNext\REST\Idempotency (MASTER-PLAN
 * decision 5). A retried create with the same key returns the first item (200, same id) and
 * writes no second row; a busy key answers 409 bn_request_in_progress; no key creates as before.
 *
 * @covers \BuddyNext\REST\Idempotency
 * @covers \BuddyNext\Feed\PostController::create_post
 * @covers \BuddyNext\Comments\CommentController::create
 */
class IdempotencyTest extends \WP_UnitTestCase {

	private int $alice;
	private int $bob;

	public function set_up(): void {
		parent::set_up();
		Installer::run();

		global $wp_rest_server;
		$wp_rest_server = new WP_REST_Server(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		( new Router() )->register();
		do_action( 'rest_api_init' );

		$this->alice = self::factory()->user->create();
		$this->bob   = self::factory()->user->create();
	}

	public function tear_down(): void {
		global $wp_rest_server;
		$wp_rest_server = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		parent::tear_down();
	}

	/**
	 * @param array<string,mixed> $params Body params.
	 * @param string              $header Idempotency-Key header ('' for none).
	 */
	private function post( array $params, string $header = '' ): \WP_REST_Response {
		$request = new WP_REST_Request( 'POST', '/buddynext/v1/posts' );
		$request->set_body_params( $params + array( 'type' => 'text', 'privacy' => 'public' ) );
		if ( '' !== $header ) {
			$request->set_header( 'Idempotency-Key', $header );
		}

		return rest_get_server()->dispatch( $request );
	}

	private function count_posts( int $user_id ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}bn_posts WHERE user_id = %d", $user_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	public function test_a_retried_post_returns_the_first_one(): void {
		wp_set_current_user( $this->alice );
		$key = wp_generate_uuid4();

		$first  = $this->post( array( 'content' => 'Retry me', 'client_request_id' => $key ) );
		$second = $this->post( array( 'content' => 'Retry me', 'client_request_id' => $key ) );

		$this->assertSame( 201, $first->get_status() );
		$this->assertSame( 200, $second->get_status(), 'A repeat answers 200, not a second 201.' );
		$this->assertSame( (int) $first->get_data()['id'], (int) $second->get_data()['id'] );
		$this->assertSame( 1, $this->count_posts( $this->alice ), 'One row, however often the app retries.' );
	}

	public function test_the_header_works_like_the_param(): void {
		wp_set_current_user( $this->alice );
		$key = wp_generate_uuid4();

		$first  = $this->post( array( 'content' => 'Header key' ), $key );
		$second = $this->post( array( 'content' => 'Header key' ), $key );

		$this->assertSame( 201, $first->get_status() );
		$this->assertSame( 200, $second->get_status() );
		$this->assertSame( 1, $this->count_posts( $this->alice ) );
	}

	public function test_no_key_creates_every_time(): void {
		wp_set_current_user( $this->alice );

		$this->assertSame( 201, $this->post( array( 'content' => 'One' ) )->get_status() );
		$this->assertSame( 201, $this->post( array( 'content' => 'Two' ) )->get_status() );
		$this->assertSame( 2, $this->count_posts( $this->alice ) );
	}

	public function test_keys_are_per_member(): void {
		$key = wp_generate_uuid4();

		wp_set_current_user( $this->alice );
		$alice = $this->post( array( 'content' => 'Alice', 'client_request_id' => $key ) );
		wp_set_current_user( $this->bob );
		$bob = $this->post( array( 'content' => 'Bob', 'client_request_id' => $key ) );

		$this->assertSame( 201, $bob->get_status(), "The same key from another member is that member's own create." );
		$this->assertNotSame( $alice->get_data()['id'], $bob->get_data()['id'] );
	}

	public function test_a_deleted_first_post_lets_the_retry_create(): void {
		wp_set_current_user( $this->alice );
		$key   = wp_generate_uuid4();
		$first = $this->post( array( 'content' => 'Gone soon', 'client_request_id' => $key ) );
		rest_get_server()->dispatch( new WP_REST_Request( 'DELETE', '/buddynext/v1/posts/' . (int) $first->get_data()['id'] ) );

		$retry = $this->post( array( 'content' => 'Gone soon', 'client_request_id' => $key ) );

		$this->assertSame( 201, $retry->get_status(), 'A deleted post is not replayed.' );
	}

	public function test_a_busy_key_answers_409(): void {
		global $wpdb;
		wp_set_current_user( $this->alice );
		$key  = wp_generate_uuid4();
		$lock = 'bn_idem_' . md5( $wpdb->prefix . md5( 'post|' . $this->alice . '|' . $key ) );

		// The first request still creating: another connection holds the key's lock.
		$other = new \wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$this->assertSame( '1', (string) $other->get_var( $other->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) ) );

		$busy = $this->post( array( 'content' => 'In flight', 'client_request_id' => $key ) );
		$other->query( $other->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		$other->close();

		$this->assertSame( 409, $busy->get_status() );
		$this->assertSame( 'bn_request_in_progress', $busy->get_data()['code'] );
		$this->assertSame( 0, $this->count_posts( $this->alice ) );
		$this->assertSame( 201, $this->post( array( 'content' => 'In flight', 'client_request_id' => $key ) )->get_status(), 'Once free, the retry creates.' );
	}

	public function test_a_malformed_key_is_refused(): void {
		wp_set_current_user( $this->alice );

		$this->assertSame( 400, $this->post( array( 'content' => 'Bad header' ), 'short' )->get_status() );
		$this->assertSame( 400, $this->post( array( 'content' => 'Bad param', 'client_request_id' => 'has spaces in it' ) )->get_status() );
		$this->assertSame( 0, $this->count_posts( $this->alice ) );
	}

	public function test_a_retried_comment_returns_the_first_one(): void {
		wp_set_current_user( $this->alice );
		$post_id = (int) $this->post( array( 'content' => 'Comment on me' ) )->get_data()['id'];
		$key     = wp_generate_uuid4();

		$send = function () use ( $post_id, $key ): \WP_REST_Response {
			$request = new WP_REST_Request( 'POST', '/buddynext/v1/comments' );
			$request->set_body_params(
				array(
					'object_type'       => 'post',
					'object_id'         => $post_id,
					'content'           => 'Only once',
					'client_request_id' => $key,
				)
			);
			return rest_get_server()->dispatch( $request );
		};
		$first  = $send();
		$second = $send();

		global $wpdb;
		$this->assertSame( 201, $first->get_status() );
		$this->assertSame( 200, $second->get_status() );
		$this->assertSame( $first->get_data()['id'], $second->get_data()['id'] );
		$this->assertSame( 1, (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}bn_comments WHERE object_id = %d", $post_id ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}
}
