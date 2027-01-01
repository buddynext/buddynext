<?php
/**
 * A member who blocks the space owner is still seen and moderated in that space (card 10638332251).
 *
 * @package BuddyNext\Tests\Spaces
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Spaces;

use BuddyNext\Core\Installer;
use BuddyNext\Feed\PostService;

/**
 * @covers \BuddyNext\SocialGraph\PrivacyService::runs_space
 * @covers \BuddyNext\Feed\PostService::may_delete
 */
class SpaceRunnerSeesBlockedMembersTest extends \WP_UnitTestCase {

	private int $owner  = 0;
	private int $mod    = 0;
	private int $member = 0;
	private int $third  = 0;
	private int $space  = 0;
	private int $post   = 0;
	private int $note   = 0;

	public function set_up(): void {
		parent::set_up();
		Installer::run();
		foreach ( array( 'owner', 'mod', 'member', 'third' ) as $who ) {
			$this->$who = self::factory()->user->create();
		}
		$this->space = (int) buddynext_service( 'spaces' )->create( $this->owner, array( 'name' => 'Club', 'slug' => 'club-' . wp_generate_uuid4(), 'type' => 'private' ) );
		global $wpdb;
		foreach ( array( 'mod' => 'moderator', 'member' => 'member', 'third' => 'member' ) as $who => $role ) {
			$wpdb->insert( $wpdb->prefix . 'bn_space_members', array( 'space_id' => $this->space, 'user_id' => $this->$who, 'role' => $role, 'status' => 'active', 'joined_at' => current_time( 'mysql', true ) ) ); // phpcs:ignore
		}
		wp_cache_flush();
		$this->post = (int) ( new PostService() )->create( $this->member, array( 'type' => 'text', 'content' => 'in the club', 'space_id' => $this->space, 'privacy' => 'space_members' ) );
		$by_owner   = (int) ( new PostService() )->create( $this->third, array( 'type' => 'text', 'content' => 'welcome', 'space_id' => $this->space, 'privacy' => 'space_members' ) );
		$wpdb->insert( $wpdb->prefix . 'bn_comments', array( 'object_type' => 'post', 'object_id' => $by_owner, 'user_id' => $this->member, 'content' => 'hi', 'created_at' => current_time( 'mysql', true ) ) ); // phpcs:ignore
		$this->note = $by_owner;
		foreach ( array( 'owner', 'mod', 'third' ) as $who ) {
			$this->assertNotWPError( buddynext_service( 'blocks' )->block( $this->member, $this->$who ) );
		}
		wp_cache_flush();
	}

	/** @return array{roster:bool,count:int,feed:bool,post:bool,batch:bool,comments:int,preview:bool} */
	private function sees( int $viewer ): array {
		$members  = buddynext_service( 'space_members' );
		$posts    = new PostService();
		$comments = buddynext_service( 'comments' );
		wp_set_current_user( $viewer );
		return array(
			'roster'   => in_array( $this->member, array_map( 'intval', array_column( $members->get_members( $this->space, $viewer ), 'user_id' ) ), true ),
			'count'    => $members->count_members( $this->space, $viewer ),
			'feed'     => in_array( $this->post, array_map( 'intval', array_column( buddynext_service( 'feed' )->space_feed( $this->space, $viewer )['items'], 'id' ) ), true ),
			'post'     => null === $posts->visibility_error( $this->post, $viewer ),
			'batch'    => in_array( $this->post, array_map( 'intval', $posts->filter_visible( array( $this->post ), $viewer ) ), true ),
			'preview'  => null !== $comments->previews_for_posts( array( $this->note => $this->third ), $viewer )[ $this->note ],
		);
	}

	public function test_owner_and_moderator_see_the_member_and_others_do_not(): void {
		$all  = array( 'roster' => true, 'count' => 4, 'feed' => true, 'post' => true, 'batch' => true, 'preview' => true );
		$none = array( 'roster' => false, 'count' => 3, 'feed' => false, 'post' => false, 'batch' => false, 'preview' => false );
		$this->assertSame( $all, $this->sees( $this->owner ) );
		$this->assertSame( $all, $this->sees( $this->mod ) );
		$this->assertSame( $none, $this->sees( $this->third ) );
	}

	public function test_the_block_still_works_outside_the_space(): void {
		$outside = (int) ( new PostService() )->create( $this->member, array( 'type' => 'text', 'content' => 'mine', 'privacy' => 'public' ) );
		$this->assertNotNull( ( new PostService() )->visibility_error( $outside, $this->owner ) );
		$this->assertTrue( buddynext_service( 'privacy' )->is_hidden_from( $this->member, $this->owner ) );
	}

	public function test_the_block_still_refuses_save_share_and_vote(): void {
		do_action( 'rest_api_init' );
		foreach ( array( $this->owner, $this->mod ) as $runner ) {
			wp_set_current_user( $runner );
			foreach ( array( 'bookmark' => array(), 'share' => array(), 'vote' => array( 'option_id' => 1 ) ) as $route => $body ) {
				$request = new \WP_REST_Request( 'POST', "/buddynext/v1/posts/{$this->post}/{$route}" );
				$request->set_body_params( $body );
				$this->assertSame( 403, rest_do_request( $request )->get_status(), $route );
			}
		}
	}

	public function test_controls_the_block_refuses_are_not_offered(): void {
		$post = (array) ( new PostService() )->get( $this->post );
		$this->assertFalse( PostService::viewer_can_interact( $post, $this->owner ) );
		$this->assertFalse( \BuddyNext\Comments\CommentService::viewer_can_comment( $post, $this->owner ) );
		$this->assertTrue( PostService::may_delete( $post, $this->owner ) );
	}

	public function test_the_delete_route_follows_the_same_rule(): void {
		foreach ( array( $this->third => 403, $this->mod => 200 ) as $viewer => $status ) {
			wp_set_current_user( $viewer );
			$this->assertSame( $status, rest_do_request( new \WP_REST_Request( 'DELETE', '/buddynext/v1/posts/' . $this->post ) )->get_status() );
		}
	}
}
