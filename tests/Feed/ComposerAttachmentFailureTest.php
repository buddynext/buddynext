<?php // phpcs:disable Squiz.Commenting.FunctionComment.Missing -- concise, self-describing test methods.
/**
 * A rejected attachment stays in the row and blocks Post.
 *
 * @package BuddyNext\Tests\Feed
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Feed;

use BuddyNext\Core\Installer;

/**
 * Attachment failures.
 */
class ComposerAttachmentFailureTest extends \WP_UnitTestCase {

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

	public function test_a_file_that_failed_to_attach_blocks_post(): void {
		$js = (string) file_get_contents( BUDDYNEXT_DIR . 'assets/js/feed/composer.js' );
		$this->assertStringContainsString( ".bn-composer__media-failed", $js );
		$this->assertMatchesRegularExpression( "/document\.querySelector\( '\.bn-composer__media-failed' \) \) \{\s+ctx\.errorMessage/", $js, 'Submit stops while a rejected file is still in the row.' );
	}
}
