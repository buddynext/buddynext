<?php // phpcs:disable Squiz.Commenting.FunctionComment.Missing -- concise, self-describing test methods.
/**
 * A rule about who may see or do something gives one answer, whichever screen, route or notice asks it.
 *
 * @package BuddyNext\Tests\Spaces
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Spaces;

use BuddyNext\Core\Installer;
use BuddyNext\Notifications\NotificationListener;
use BuddyNext\Spaces\SpaceMemberService;
use BuddyNext\Spaces\SpaceService;
use BuddyNext\Spaces\SpaceTypeRegistry;
use WP_REST_Request;

class OneAnswerEverywhereTest extends \WP_UnitTestCase {

	private int $owner;
	private int $member;
	private int $other;

	public function set_up(): void {
		parent::set_up();
		Installer::run();
		$this->owner  = self::factory()->user->create();
		$this->member = self::factory()->user->create();
		$this->other  = self::factory()->user->create();
	}

	private function space( string $type = 'open', array $members = array() ): int {
		$id = (int) ( new SpaceService() )->create(
			$this->owner,
			array(
				'name' => 'One ' . wp_rand(),
				'slug' => 'one-' . wp_rand( 10000, 999999 ),
				'type' => $type,
			)
		);
		foreach ( $members as $user_id ) {
			$this->add( $id, $user_id );
		}
		return $id;
	}

	private function add( int $space_id, int $user_id, string $role = 'member' ): void {
		global $wpdb;
		$wpdb->replace( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prefix . 'bn_space_members',
			array(
				'space_id' => $space_id,
				'user_id'  => $user_id,
				'role'     => $role,
				'status'   => 'active',
			)
		);
		wp_cache_flush();
	}

	private function ban( int $space_id, int $user_id ): void {
		global $wpdb;
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prefix . 'bn_space_bans',
			array(
				'space_id'   => $space_id,
				'user_id'    => $user_id,
				'banned_by'  => $this->owner,
				'created_at' => current_time( 'mysql', true ),
			)
		);
		wp_cache_flush();
		do_action( 'buddynext_space_member_banned', $space_id, $user_id, $this->owner );
	}

	private function post( int $author, int $space_id, string $privacy = 'space_members' ): int {
		$id = buddynext_service( 'post_service' )->create(
			$author,
			array(
				'type'     => 'text',
				'content'  => 'Post ' . wp_rand(),
				'space_id' => $space_id,
				'privacy'  => $privacy,
			)
		);
		$this->assertIsInt( $id );
		return (int) $id;
	}

	private function comment( int $author, int $post_id ): int {
		$id = buddynext_service( 'comments' )->create( $author, 'post', $post_id, 'Comment ' . wp_rand() );
		$this->assertIsInt( $id );
		return (int) $id;
	}

	private function bells( int $user_id ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}bn_notifications WHERE recipient_id = %d AND type = 'bn.space_new_post'", $user_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	public function test_nobody_is_told_about_a_space_post_they_may_not_open(): void {
		$space = $this->space( 'private', array( $this->member, $this->other ) );
		buddynext_service( 'follows' )->follow( $this->other, $this->owner );

		$this->post( $this->owner, $space, 'private' );
		$this->assertSame( 0, $this->bells( $this->member ) );
		$this->assertSame( 0, $this->bells( $this->other ) );

		$this->post( $this->owner, $space, 'followers' );
		$this->assertSame( 0, $this->bells( $this->member ), 'Not a follower.' );
		$this->assertSame( 1, $this->bells( $this->other ), 'A follower.' );

		$this->post( $this->owner, $space );
		$this->assertSame( 1, $this->bells( $this->member ), 'A post for the whole space is told to everyone.' );
	}

	public function test_an_announcement_keeps_to_the_posts_audience(): void {
		$space = $this->space( 'private', array( $this->member ) );
		$post  = $this->post( $this->owner, $space, 'private' );
		$read  = new \ReflectionMethod( NotificationListener::class, 'announcement_page' );
		$page  = $read->invoke( new NotificationListener(), $post, $space, $this->owner, 0, 100 );
		$this->assertSame( array(), $page['bell'] );
		$this->assertSame( array(), $page['all_ids'] );
	}

	public function test_the_new_posts_count_leaves_out_what_the_feed_leaves_out(): void {
		$space = $this->space( 'open', array( $this->member ) );
		$first = $this->post( $this->owner, $space );
		$this->post( $this->owner, $space, 'private' );
		$feed  = buddynext_service( 'feed' );
		$count = static fn( int $viewer ): int => (int) $feed->space_feed_new_count( $viewer, $space, $first )['count'];

		$this->assertSame( 0, $count( $this->member ) );
		$this->post( $this->owner, $space );
		wp_cache_flush();
		$this->assertSame( 1, $count( $this->member ) );
	}

	public function test_a_ban_ends_comments_and_reactions(): void {
		$space = $this->space( 'open', array( $this->member ) );
		$post  = $this->post( $this->owner, $space );
		$this->comment( $this->member, $post );
		$this->ban( $space, $this->member );

		foreach ( array( buddynext_service( 'comments' )->create( $this->member, 'post', $post, 'Still here' ), buddynext_service( 'reactions' )->react( $this->member, 'post', $post, 'like' ) ) as $answer ) {
			$this->assertWPError( $answer );
			$this->assertSame( 'space_banned', $answer->get_error_code() );
		}
	}

	public function test_whoever_runs_the_space_may_delete_its_comments_and_the_thread_says_so(): void {
		$space = $this->space( 'open', array( $this->member, $this->other ) );
		$mod   = self::factory()->user->create();
		$this->add( $space, $mod, 'moderator' );
		$post    = $this->post( $this->owner, $space );
		$comment = $this->comment( $this->member, $post );
		$flag    = static fn( int $viewer ): bool => (bool) ( new \BuddyNext\Comments\CommentThread() )->one( $comment, $viewer )['can_delete'];

		$this->assertFalse( $flag( $this->other ) );
		$this->assertWPError( buddynext_service( 'comments' )->delete( $comment, $this->other ) );
		$this->assertTrue( $flag( $this->member ) );
		$this->assertTrue( $flag( $mod ) );
		$this->assertTrue( buddynext_service( 'comments' )->delete( $comment, $mod ) );
	}

	public function test_a_moderator_of_one_space_deletes_nothing_in_another(): void {
		$mod = self::factory()->user->create();
		$this->add( $this->space(), $mod, 'moderator' );
		$comment = $this->comment( $this->member, $this->post( $this->owner, $this->space( 'open', array( $this->member ) ) ) );
		$this->assertWPError( buddynext_service( 'comments' )->delete( $comment, $mod ) );
	}

	public function test_an_owner_sees_every_reactor_in_their_space_a_member_does_not(): void {
		$space = $this->space( 'open', array( $this->member, $this->other ) );
		$post  = $this->post( $this->owner, $space );
		buddynext_service( 'reactions' )->react( $this->member, 'post', $post, 'like' );
		buddynext_service( 'blocks' )->block( $this->owner, $this->member );
		buddynext_service( 'blocks' )->block( $this->other, $this->member );
		$reactions = buddynext_service( 'reactions' );
		$one       = static fn( int $viewer ): array => array_map( 'intval', array_column( $reactions->get_reactors( 'post', $post, 10, $viewer ), 'user_id' ) );
		$faces     = static fn( int $viewer ): array => array_column( $reactions->top_reactors_map( 'post', array( $post ), array(), 3, $viewer )[ $post ], 'user_id' );

		$this->assertSame( array( $this->member ), $one( $this->owner ) );
		$this->assertSame( array( $this->member ), $faces( $this->owner ), 'The faces on the card and the list agree.' );
		$this->assertSame( array(), $one( $this->other ) );
		$this->assertSame( array(), $faces( $this->other ) );
	}

	public function test_join_is_not_offered_where_it_would_be_refused(): void {
		$space   = $this->space();
		$row     = (array) buddynext_service( 'spaces' )->get( $space );
		$members = new SpaceMemberService();
		$this->assertTrue( $members->can_join( $row, $this->other ) );

		buddynext_service( 'blocks' )->block( $this->owner, $this->other );
		$this->assertWPError( $members->join( $space, $this->other ) );
		$this->assertFalse( $members->can_join( $row, $this->other ) );
	}

	public function test_an_archived_space_offers_no_invite_even_to_an_admin(): void {
		$space = $this->space();
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->assertTrue( buddynext_service( 'space_members' )->can_invite( $space, $admin ) );
		buddynext_service( 'spaces' )->archive( $space, $this->owner );
		$this->assertFalse( buddynext_service( 'space_members' )->can_invite( $space, $admin ) );
	}

	/**
	 * @dataProvider feed_answers
	 *
	 * @param string $type   Space type.
	 * @param string $viewer Who asks.
	 * @param int    $status Expected status.
	 */
	public function test_the_space_feed_route_answers_as_the_space_does( string $type, string $viewer, int $status ): void {
		$space = $this->space( $type, array( $this->member ) );
		$this->post( $this->owner, $space );
		wp_set_current_user( 'guest' === $viewer ? 0 : $this->$viewer );
		$this->assertSame( $status, rest_do_request( new WP_REST_Request( 'GET', "/buddynext/v1/spaces/{$space}/feed" ) )->get_status() );
	}

	public static function feed_answers(): array {
		return array(
			'open, guest'       => array( 'open', 'guest', 200 ),
			'private, outsider' => array( 'private', 'other', 403 ),
			'private, member'   => array( 'private', 'member', 200 ),
			'private, owner'    => array( 'private', 'owner', 200 ),
			'secret, outsider'  => array( 'secret', 'other', 404 ),
			'secret, member'    => array( 'secret', 'member', 200 ),
		);
	}

	public function test_public_means_what_the_type_registry_says(): void {
		$registry = SpaceTypeRegistry::instance();
		$this->assertSame( "s.type IN ( 'open' )", $registry->public_sql( 's.type' ) );
		foreach ( $registry->keys() as $type ) {
			$this->assertSame( ! $registry->content_requires_membership( $type ), str_contains( $registry->public_sql(), "'{$type}'" ), $type );
		}
	}

	public function test_a_secret_parents_name_is_kept_from_an_outsider(): void {
		$parent = $this->space( 'secret', array( $this->member ) );
		$this->assertNull( ( new SpaceService() )->parent_summary( $parent, $this->other ) );
		$this->assertSame( $parent, ( new SpaceService() )->parent_summary( $parent, $this->member )['id'] );
	}
}
