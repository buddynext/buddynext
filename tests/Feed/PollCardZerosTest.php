<?php // phpcs:disable Squiz.Commenting.FunctionComment.Missing -- concise, self-describing test methods.
/**
 * A new poll card hides its zeros until the first vote.
 *
 * @package BuddyNext\Tests\Feed
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Feed;

use BuddyNext\Core\Installer;

/**
 * Poll card zeros.
 */
class PollCardZerosTest extends \WP_UnitTestCase {

	/**
	 * Admin author.
	 *
	 * @var int
	 */
	private $author = 0;

	public function set_up(): void {
		parent::set_up();
		Installer::install_schema();
		update_option( 'buddynext_features', array( 'polls' => 1, 'announcements' => 1, 'scheduled-posts' => 1 ) );
		$this->author = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $this->author );
		do_action( 'rest_api_init' );
	}

	private function post( array $body ): \WP_REST_Response {
		$request = new \WP_REST_Request( 'POST', '/buddynext/v1/posts' );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_body( (string) wp_json_encode( $body ) );
		return rest_do_request( $request );
	}

	public function test_a_new_poll_card_hides_its_zeros_until_the_first_vote(): void {
		$src = (string) file_get_contents( BUDDYNEXT_DIR . 'templates/parts/post-body.php' );
		$this->assertStringContainsString( "data-wp-bind--hidden=\"!state.pollHasVotes\"", $src );
		$this->assertStringContainsString( "'Be the first to vote'", $src );
	}

}
