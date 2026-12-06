<?php
/**
 * Feed and notification abilities answer each viewer exactly as their REST
 * routes do: guest, member, blocked member, held member, secret-Space outsider,
 * private-community guest. Each write is allowed for the right member and
 * refused (like REST) for a guest and for the wrong member.
 *
 * @package BuddyNext\Tests\Abilities
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Abilities;

use BuddyNext\Core\PrivateCommunity;

/**
 * @covers \BuddyNext\Abilities\FeedAbilities
 * @covers \BuddyNext\Abilities\Registry
 */
class FeedAbilitiesParityTest extends AbilityParityTestCase {

	/**
	 * Post author.
	 *
	 * @var int
	 */
	private int $author;

	/**
	 * Another member.
	 *
	 * @var int
	 */
	private int $viewer;

	/**
	 * The author's public post.
	 *
	 * @var int
	 */
	private int $post;

	public function set_up(): void {
		parent::set_up();
		$this->author = $this->member( 'Post Author' );
		$this->viewer = $this->member( 'Viewer' );
		$created      = $this->rest( $this->author, 'POST', '/buddynext/v1/posts', array( 'content' => 'Public post for parity' ) )->get_data();
		$this->assertArrayHasKey( 'id', (array) $created, 'The post fixture is created: ' . wp_json_encode( $created ) );
		$this->post = (int) $created['id'];
		$this->assertGreaterThan( 0, $this->post );
	}

	public function test_annotations_are_honest(): void {
		$this->assert_annotations(
			array(
				'buddynext-feed/get-home-feed'   => array( true, false ),
				'buddynext-feed/create-post'     => array( false, false ),
				'buddynext-feed/update-post'     => array( false, false ),
				'buddynext-feed/delete-post'     => array( false, true ),
				'buddynext-feed/list-comments'   => array( true, false ),
				'buddynext-feed/add-comment'     => array( false, false ),
				'buddynext-feed/delete-comment'  => array( false, true ),
				'buddynext-feed/toggle-reaction' => array( false, false ),
				'buddynext-feed/bookmark-post'   => array( false, false ),
				'buddynext-feed/remove-bookmark' => array( false, false ),
				'buddynext-feed/list-bookmarks'  => array( true, false ),
			),
			'buddynext-feed'
		);
		$this->assert_annotations(
			array(
				'buddynext-notifications/list-notifications'          => array( true, false ),
				'buddynext-notifications/get-unread-count'            => array( true, false ),
				'buddynext-notifications/mark-notification-read'      => array( false, false ),
				'buddynext-notifications/mark-all-notifications-read' => array( false, false ),
			),
			'buddynext-notifications'
		);
	}

	public function test_reads_match_rest_for_every_viewer(): void {
		$blocked = $this->member();
		buddynext_service( 'blocks' )->block( $this->author, $blocked );

		$reads = array(
			array( 'buddynext-feed/get-home-feed', array( 'filter' => 'following' ), '/buddynext/v1/feed/home' ),
			array( 'buddynext-feed/list-comments', array( 'object_type' => 'post', 'object_id' => $this->post ), '/buddynext/v1/comments' ),
			array( 'buddynext-feed/list-bookmarks', array(), '/buddynext/v1/me/bookmarks' ),
			array( 'buddynext-notifications/list-notifications', array(), '/buddynext/v1/me/notifications' ),
			array( 'buddynext-notifications/get-unread-count', array(), '/buddynext/v1/me/notifications/unread-count' ),
		);
		$viewers = array(
			'guest'          => 0,
			'member'         => $this->viewer,
			'blocked member' => $blocked,
		);
		foreach ( $reads as list( $name, $input, $path ) ) {
			foreach ( $viewers as $who => $viewer ) {
				$this->assert_read_parity( $viewer, $name, $input, $path, null, $who );
			}
		}

		// Last: turning verification on holds every account made after it.
		$held = $this->held_member();
		foreach ( $reads as list( $name, $input, $path ) ) {
			$answer = $this->assert_read_parity( $held, $name, $input, $path, null, 'held member' );
			$this->assertWPError( $answer, "$name: a held member gets nothing." );
		}

		update_option( PrivateCommunity::OPTION, 1 );
		foreach ( $reads as list( $name, $input, $path ) ) {
			$answer = $this->assert_read_parity( 0, $name, $input, $path, null, 'private-community guest' );
			$this->assertWPError( $answer, "$name: a private-community guest gets nothing." );
		}
	}

	public function test_a_secret_space_post_stays_invisible_to_an_outsider(): void {
		$owner  = $this->admin();
		$space  = $this->secret_space( $owner );
		$hidden = (int) $this->rest( $owner, 'POST', '/buddynext/v1/posts', array( 'content' => 'Inside the secret space', 'space_id' => $space ) )->get_data()['id'];
		$this->assertGreaterThan( 0, $hidden );

		$this->assert_read_parity( $this->viewer, 'buddynext-feed/list-comments', array( 'object_type' => 'post', 'object_id' => $hidden ), '/buddynext/v1/comments', null, 'secret-Space outsider' );

		$this->assert_refused_like_rest( $this->viewer, 'buddynext-feed/add-comment', array( 'object_type' => 'post', 'object_id' => $hidden, 'content' => 'x' ), 'POST', '/buddynext/v1/comments', array( 'object_type' => 'post', 'object_id' => $hidden, 'content' => 'x' ), 'secret-Space outsider' );
		$this->assert_refused_like_rest( $this->viewer, 'buddynext-feed/toggle-reaction', array( 'object_type' => 'post', 'object_id' => $hidden ), 'POST', '/buddynext/v1/reactions/toggle', array( 'object_type' => 'post', 'object_id' => $hidden ), 'secret-Space outsider' );
		$this->assert_refused_like_rest( $this->viewer, 'buddynext-feed/create-post', array( 'content' => 'x', 'space_id' => $space ), 'POST', '/buddynext/v1/posts', array( 'content' => 'x', 'space_id' => $space ), 'secret-Space outsider' );
		$this->assert_refused_like_rest( $this->viewer, 'buddynext-feed/bookmark-post', array( 'id' => $hidden ), 'POST', '/buddynext/v1/posts/' . $hidden . '/bookmark', array(), 'secret-Space outsider' );
	}

	public function test_posts_allowed_refused_and_wrong_member(): void {
		// Refused: guest, as REST.
		$this->assert_refused_like_rest( 0, 'buddynext-feed/create-post', array( 'content' => 'x' ), 'POST', '/buddynext/v1/posts', array( 'content' => 'x' ), 'guest' );

		// Wrong member: someone else's post cannot be edited or deleted.
		$this->assert_refused_like_rest( $this->viewer, 'buddynext-feed/update-post', array( 'id' => $this->post, 'content' => 'hijack' ), 'PUT', '/buddynext/v1/posts/' . $this->post, array( 'content' => 'hijack' ), 'wrong member' );
		$this->assert_refused_like_rest( $this->viewer, 'buddynext-feed/delete-post', array( 'id' => $this->post ), 'DELETE', '/buddynext/v1/posts/' . $this->post, array(), 'wrong member' );
		$this->assert_refused_like_rest( 0, 'buddynext-feed/delete-post', array( 'id' => $this->post ), 'DELETE', '/buddynext/v1/posts/' . $this->post, array(), 'guest' );

		// Allowed.
		$created = $this->assert_allowed( $this->viewer, 'buddynext-feed/create-post', array( 'content' => 'Written by an assistant' ) );
		$this->assertSame( $this->viewer, (int) $created['user_id'] );
		$edited = $this->assert_allowed( $this->author, 'buddynext-feed/update-post', array( 'id' => $this->post, 'content' => 'Edited text' ) );
		$this->assertSame( 'Edited text', wp_strip_all_tags( (string) $edited['content'] ) );
		$this->assertSame( array( 'deleted' => true ), $this->assert_allowed( $this->author, 'buddynext-feed/delete-post', array( 'id' => $this->post ) ) );
		$this->assertSame( 404, $this->rest( $this->author, 'GET', '/buddynext/v1/posts/' . $this->post )->get_status(), 'The post is gone.' );

		// Refused: a held member, as REST (last: it holds every account made after it).
		$held = $this->held_member();
		$this->assert_refused_like_rest( $held, 'buddynext-feed/create-post', array( 'content' => 'x' ), 'POST', '/buddynext/v1/posts', array( 'content' => 'x' ), 'held member' );
	}

	public function test_comments_and_reactions_allowed_refused_and_wrong_member(): void {
		$blocked = $this->member();
		buddynext_service( 'blocks' )->block( $this->author, $blocked );
		$comment_input = array(
			'object_type' => 'post',
			'object_id'   => $this->post,
			'content'     => 'A comment',
		);
		$react_input   = array(
			'object_type' => 'post',
			'object_id'   => $this->post,
		);

		$this->assert_refused_like_rest( 0, 'buddynext-feed/add-comment', $comment_input, 'POST', '/buddynext/v1/comments', $comment_input, 'guest' );
		$this->assert_refused_like_rest( $blocked, 'buddynext-feed/add-comment', $comment_input, 'POST', '/buddynext/v1/comments', $comment_input, 'blocked member' );
		$this->assert_refused_like_rest( 0, 'buddynext-feed/toggle-reaction', $react_input, 'POST', '/buddynext/v1/reactions/toggle', $react_input, 'guest' );
		$this->assert_refused_like_rest( $blocked, 'buddynext-feed/toggle-reaction', $react_input, 'POST', '/buddynext/v1/reactions/toggle', $react_input, 'blocked member' );

		$comment = $this->assert_allowed( $this->viewer, 'buddynext-feed/add-comment', $comment_input );
		$reply   = $this->assert_allowed( $this->author, 'buddynext-feed/add-comment', $comment_input + array( 'parent_id' => (int) $comment['id'] ) );
		$this->assertSame( (int) $comment['id'], (int) ( $reply['parent_id'] ?? 0 ), 'A reply hangs under its comment.' );

		$stranger = $this->member();
		$this->assert_refused_like_rest( $stranger, 'buddynext-feed/delete-comment', array( 'id' => (int) $comment['id'] ), 'DELETE', '/buddynext/v1/comments/' . (int) $comment['id'], array(), 'wrong member' );
		$this->assert_refused_like_rest( 0, 'buddynext-feed/delete-comment', array( 'id' => (int) $comment['id'] ), 'DELETE', '/buddynext/v1/comments/' . (int) $comment['id'], array(), 'guest' );
		$this->assertSame( true, $this->assert_allowed( $this->viewer, 'buddynext-feed/delete-comment', array( 'id' => (int) $comment['id'] ) )['deleted'] );

		$on  = $this->assert_allowed( $this->viewer, 'buddynext-feed/toggle-reaction', $react_input );
		$off = $this->assert_allowed( $this->viewer, 'buddynext-feed/toggle-reaction', $react_input );
		$this->assertTrue( $on['has_reacted'] );
		$this->assertFalse( $off['has_reacted'], 'The same reaction again removes it.' );
	}

	public function test_bookmarks_allowed_and_refused(): void {
		$this->assert_refused_like_rest( 0, 'buddynext-feed/bookmark-post', array( 'id' => $this->post ), 'POST', '/buddynext/v1/posts/' . $this->post . '/bookmark', array(), 'guest' );
		$this->assertTrue( $this->assert_allowed( $this->viewer, 'buddynext-feed/bookmark-post', array( 'id' => $this->post ) )['bookmarked'] );
		$listed = $this->assert_allowed( $this->viewer, 'buddynext-feed/list-bookmarks', array() );
		$this->assertContains( $this->post, array_map( 'intval', (array) ( $listed['ids'] ?? array() ) ) );
		$this->assertFalse( $this->assert_allowed( $this->viewer, 'buddynext-feed/remove-bookmark', array( 'id' => $this->post ) )['bookmarked'] );
	}

	public function test_notifications_allowed_refused_and_wrong_member(): void {
		$this->rest( $this->viewer, 'POST', '/buddynext/v1/comments', array( 'object_type' => 'post', 'object_id' => $this->post, 'content' => 'Ping the author' ) );
		$list = $this->assert_allowed( $this->author, 'buddynext-notifications/list-notifications', array() );
		$this->assertNotEmpty( $list['items'], 'The author was notified of the comment.' );
		$note = (int) $list['items'][0]['id'];

		$this->assert_refused_like_rest( 0, 'buddynext-notifications/mark-notification-read', array( 'id' => $note ), 'POST', '/buddynext/v1/me/notifications/' . $note . '/read', array(), 'guest' );
		$this->assert_refused_like_rest( $this->viewer, 'buddynext-notifications/mark-notification-read', array( 'id' => $note ), 'POST', '/buddynext/v1/me/notifications/' . $note . '/read', array(), 'wrong member' );
		$this->assert_refused_like_rest( 0, 'buddynext-notifications/mark-all-notifications-read', array(), 'POST', '/buddynext/v1/me/notifications/read-all', array(), 'guest' );

		$this->assertGreaterThan( 0, $this->assert_allowed( $this->author, 'buddynext-notifications/get-unread-count', array() )['count'] );
		$this->assertNotEmpty( $this->assert_allowed( $this->author, 'buddynext-notifications/mark-notification-read', array( 'id' => $note ) )['read'] );
		$this->assertTrue( $this->assert_allowed( $this->author, 'buddynext-notifications/mark-all-notifications-read', array() )['read'] );
		$this->assertSame( 0, $this->assert_allowed( $this->author, 'buddynext-notifications/get-unread-count', array() )['count'] );
	}

	public function test_input_is_checked_against_the_schema(): void {
		$answer = $this->run_ability( $this->viewer, 'buddynext-feed/add-comment', array( 'object_type' => 'space', 'object_id' => $this->post, 'content' => 'x' ) );
		$this->assertWPError( $answer );
		$this->assertSame( 'ability_invalid_input', $answer->get_error_code() );
		$this->assertTrue( $this->ability( $this->viewer, 'buddynext-notifications/get-unread-count' )->check_permissions( null ), 'An ability with no required input runs with none.' );
	}
}
