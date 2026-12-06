<?php // phpcs:disable Squiz.Commenting.FunctionComment.Missing -- concise, self-describing test methods.
/**
 * A post carries one of poll, announcement or document, and the schedule and announcement panels fail closed.
 *
 * The composer used to close a poll or an announcement without a word, and the submit typed a post
 * 'document' and dropped the poll options or the announcement. The client now asks first; the server
 * refuses the combination so the app and REST callers cannot lose data either.
 *
 * @package BuddyNext\Tests\Feed
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Feed;

use BuddyNext\Core\Installer;

/**
 * Tool conflicts and panel markup.
 */
class ComposerToolConflictTest extends \WP_UnitTestCase {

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

	public function test_a_document_with_a_poll_or_an_announcement_is_refused_not_dropped(): void {
		foreach ( array( 'poll', 'announcement' ) as $type ) {
			$res = $this->post( array( 'type' => $type, 'content' => 'x', 'options' => array( 'a', 'b' ), 'document_id' => 123 ) );
			$this->assertSame( 400, $res->get_status(), $type );
			$this->assertSame( 'tool_conflict', $res->get_data()['code'] ?? '', $type );
		}
	}

	public function test_a_poll_alone_is_still_accepted(): void {
		$res = $this->post( array( 'type' => 'poll', 'content' => 'Which?', 'options' => array( 'a', 'b' ) ) );
		$this->assertLessThan( 300, $res->get_status() );
	}

	public function test_schedule_and_announcement_panels_render_shut_with_negated_binds(): void {
		wp_set_current_user( $this->author );
		ob_start();
		buddynext_get_template( 'partials/composer.php', array( 'space_id' => null, 'current_user_id' => $this->author ) );
		$html = (string) ob_get_clean();
		$this->assertMatchesRegularExpression( '/class="bn-composer__schedule"\s+hidden\s+role="group"[^>]*data-wp-bind--hidden="!state\.isScheduled"/s', $html );
		$this->assertMatchesRegularExpression( '/class="bn-composer__schedule bn-composer__announce"\s+hidden[^>]*data-wp-bind--hidden="!state\.isAnnouncement"/s', $html );
		$this->assertMatchesRegularExpression( '/class="bn-composer__conflict"[^>]*\shidden[^>]*data-wp-bind--hidden="!state\.conflictText"/s', $html, 'The question is shut until a clash asks it.' );
	}

}
