<?php
/**
 * The profile REST payload and the profile page show one post count.
 *
 * @package BuddyNext\Tests\Profile
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Profile;

use BuddyNext\Feed\PostService;

/**
 * @covers \BuddyNext\Profile\ProfileController
 */
class ProfilePostCountTest extends \WP_UnitTestCase {

	public function test_rest_count_matches_the_web_count_and_skips_drafts(): void {
		global $wpdb;
		$user = (int) self::factory()->user->create();
		$this->assertIsInt( ( new PostService() )->create( $user, array( 'content' => 'Published', 'type' => 'text' ) ) );
		foreach ( array( 'draft', 'scheduled', 'deleted' ) as $status ) {
			$wpdb->insert(
				$wpdb->prefix . 'bn_posts',
				array(
					'user_id'    => $user,
					'type'       => 'text',
					'content'    => $status,
					'status'     => $status,
					'privacy'    => 'public',
					'created_at' => current_time( 'mysql', true ),
				)
			);
		}

		wp_set_current_user( $user );
		$response = rest_do_request( new \WP_REST_Request( 'GET', "/buddynext/v1/users/{$user}/profile" ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 1, ( new PostService() )->user_post_count( $user ) );
		$this->assertSame( 1, (int) $response->get_data()['post_count'] );
	}
}
