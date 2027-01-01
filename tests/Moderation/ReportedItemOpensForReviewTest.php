<?php // phpcs:disable Squiz.Commenting.FunctionComment.Missing,WordPress.DB.DirectDatabaseQuery -- concise, self-describing test methods.
/**
 * A moderator can read what is reported while the report is open, and nothing more; a block refuses taking part everywhere.
 *
 * @package BuddyNext\Tests\Moderation
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Moderation;

use BuddyNext\Comments\CommentService;
use BuddyNext\Comments\CommentThread;
use BuddyNext\Core\Installer;
use BuddyNext\Feed\PostService;
use BuddyNext\Moderation\InteractionGuard;
use BuddyNext\Moderation\ModerationService;

class ReportedItemOpensForReviewTest extends \WP_UnitTestCase {

	private int $author;
	private int $reader;
	private int $moderator;
	private ModerationService $mod;
	private PostService $posts;

	public function set_up(): void {
		parent::set_up();
		Installer::run();
		list( $this->author, $this->reader, $this->moderator ) = self::factory()->user->create_many( 3 );
		( new \BuddyNext\Core\RoleService() )->set_role( $this->moderator, 'moderator' );
		buddynext_service( 'follows' )->follow( $this->reader, $this->author );
		$this->mod   = buddynext_service( 'moderation' );
		$this->posts = buddynext_service( 'post_service' );
		do_action( 'rest_api_init' );
	}

	private function post( string $privacy = 'followers', int $space = 0 ): int {
		$id = $this->posts->create( $this->author, array( 'type' => 'text', 'content' => 'Reported words', 'privacy' => $privacy ) + ( $space ? array( 'space_id' => $space ) : array() ) );
		$this->assertIsInt( $id );
		return $id;
	}

	private function rest( string $method, string $route, array $body = array() ): \WP_REST_Response {
		$request = new \WP_REST_Request( $method, '/buddynext/v1' . $route );
		$request->set_body_params( $body );
		return rest_do_request( $request );
	}

	public function test_a_reported_post_opens_for_a_moderator_until_the_report_is_closed(): void {
		$post  = $this->post();
		$other = $this->post();
		wp_set_current_user( $this->moderator );
		$this->assertSame( 403, $this->rest( 'GET', "/posts/{$post}" )->get_status(), 'Before any report.' );

		$report = $this->mod->report( $this->reader, 'post', $post, 'spam' );
		$this->assertIsInt( $report );
		$read = $this->rest( 'GET', "/posts/{$post}" );
		$this->assertSame( 200, $read->get_status() );
		$this->assertStringContainsString( 'Reported words', wp_json_encode( $read->get_data() ) );
		$this->assertFalse( $read->get_data()['viewer_state']['can_interact'] );
		$this->assertFalse( $read->get_data()['viewer_state']['can_comment'] );
		$this->assertWPError( InteractionGuard::check( $this->moderator, 'post', $post ), 'Reading, not taking part.' );
		$this->assertNotSame( 200, $this->rest( 'POST', "/posts/{$post}/bookmark" )->get_status() );
		$this->assertNotNull( $this->posts->visibility_error( $post, $this->moderator ), 'Lists and notices still leave it out.' );
		$this->assertSame( 403, $this->rest( 'GET', "/posts/{$other}" )->get_status(), 'Nothing else of that member.' );

		wp_set_current_user( self::factory()->user->create() );
		$this->assertSame( 403, $this->rest( 'GET', "/posts/{$post}" )->get_status(), 'Not for other members.' );

		$this->assertTrue( $this->mod->dismiss( $report, $this->moderator ) );
		wp_set_current_user( $this->moderator );
		$this->assertSame( 403, $this->rest( 'GET', "/posts/{$post}" )->get_status(), 'Closed again.' );
	}

	public function test_a_moderators_own_report_opens_nothing(): void {
		global $wpdb;
		$post = $this->post();
		$wpdb->insert( $wpdb->prefix . 'bn_reports', array( 'reporter_id' => $this->moderator, 'object_type' => 'post', 'object_id' => $post, 'reason' => 'spam', 'status' => 'pending' ) );
		ModerationService::forget_open_reports();
		$this->assertNotNull( $this->posts->read_error( $post, $this->moderator ) );
	}

	public function test_a_reported_comment_opens_its_post_and_a_deleted_post_stays_gone(): void {
		global $wpdb;
		$post    = $this->post();
		$comment = buddynext_service( 'comments' )->create( $this->reader, 'post', $post, 'Bad words' );
		$comment = is_array( $comment ) ? (int) $comment['id'] : (int) $comment;
		$this->assertIsInt( $this->mod->report( $this->author, 'comment', $comment, 'spam' ) );
		$this->assertNull( $this->posts->read_error( $post, $this->moderator ) );

		$wpdb->update( $wpdb->prefix . 'bn_posts', array( 'status' => 'under_review' ), array( 'id' => $post ) );
		PostService::flush_cache( $post );
		$this->assertNull( $this->posts->read_error( $post, $this->moderator ), 'Held because of its reports.' );
		$wpdb->update( $wpdb->prefix . 'bn_posts', array( 'status' => 'deleted' ), array( 'id' => $post ) );
		PostService::flush_cache( $post );
		$this->assertNotNull( $this->posts->read_error( $post, $this->moderator ) );
	}

	public function test_a_block_hides_the_buttons_it_refuses_for_staff_too(): void {
		$post = $this->post( 'public' );
		$row  = $this->posts->get( $post );
		$this->assertTrue( PostService::viewer_can_interact( $row, $this->moderator ) );
		buddynext_service( 'blocks' )->block( $this->author, $this->moderator );
		$this->assertFalse( PostService::viewer_can_interact( $row, $this->moderator ) );
		$this->assertFalse( CommentService::viewer_can_comment( $row, $this->moderator ) );
		wp_set_current_user( $this->moderator );
		$this->assertSame( 403, $this->rest( 'POST', "/posts/{$post}/bookmark" )->get_status(), 'Save gives the same answer.' );
		$this->assertTrue( PostService::viewer_can_interact( $row, $this->reader ) );
	}

	public function test_react_and_reply_are_not_offered_on_a_blocked_members_comment(): void {
		$space = (int) buddynext_service( 'spaces' )->create( $this->author, array( 'name' => 'S', 'slug' => 's-' . wp_generate_uuid4(), 'type' => 'open' ) );
		buddynext_service( 'space_members' )->join( $space, $this->reader );
		$post = $this->post( 'space_members', $space );
		foreach ( array( $this->reader, $this->author ) as $who ) {
			$made = buddynext_service( 'comments' )->create( $who, 'post', $post, "Words of {$who}" );
			$this->assertNotWPError( $made );
		}
		buddynext_service( 'blocks' )->block( $this->reader, $this->author );
		wp_set_current_user( $this->author );
		$items = ( new CommentThread() )->page( 'post', $post, $this->author, 1, 20 )['items'];
		$this->assertCount( 2, $items, 'Whoever runs the space still sees both.' );
		foreach ( $items as $item ) {
			$own = (int) $item['user_id'] === $this->author;
			$this->assertSame( array( $own, $own ), array( $item['can_react'], $item['can_reply'] ) );
			$html = CommentThread::render( array( $item ), $post, $this->author );
			$this->assertSame( $own, str_contains( $html, 'bn-comment__reply-btn' ) );
			$this->assertSame( $own, str_contains( $html, 'bn-comment__like-btn' ) );
			$this->assertStringContainsString( 'bn-comment__delete-btn', $html );
		}
	}

	public function test_an_archived_space_says_so_when_someone_invites(): void {
		$space = (int) buddynext_service( 'spaces' )->create( $this->author, array( 'name' => 'S', 'slug' => 's-' . wp_generate_uuid4(), 'type' => 'open' ) );
		wp_set_current_user( $this->author );
		$form = static function () use ( $space ): bool {
			ob_start();
			buddynext_get_template( 'parts/space-settings-panel-members.php', array( 'space' => (object) buddynext_service( 'spaces' )->get( $space ), 'members_data' => array( 'space_id' => $space, 'members' => array() ) ) );
			return str_contains( (string) ob_get_clean(), 'data-bn-invite-form' );
		};
		$this->assertTrue( $form() );
		$this->assertSame( 200, $this->rest( 'POST', "/spaces/{$space}/invite-link" )->get_status() );

		$this->assertTrue( buddynext_service( 'spaces' )->archive( $space, $this->author ) );
		$this->assertFalse( $form() );
		$this->assertSame( 'space_archived', buddynext_service( 'space_members' )->invite_refusal( $space, $this->author )->get_error_code() );
		$this->assertSame( 403, $this->rest( 'POST', "/spaces/{$space}/invite-link" )->get_status() );
		$this->assertSame( 200, $this->rest( 'DELETE', "/spaces/{$space}/invite-link" )->get_status(), 'An old link can still be turned off.' );
	}
}
