<?php
/**
 * Space responses carry `can_post`, and it matches what POST /posts answers.
 *
 * @package BuddyNext\Tests\Spaces
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Spaces;

use BuddyNext\Core\Installer;
use BuddyNext\Spaces\SpaceMemberService;
use BuddyNext\Spaces\SpaceService;
use WP_REST_Request;

/**
 * @covers \BuddyNext\Spaces\SpacePostGuard::can_create_post
 */
class SpaceCanPostFlagTest extends \WP_Test_REST_TestCase {

	private int $owner;

	private int $space_id;

	public function set_up(): void {
		parent::set_up();
		Installer::run();
		$this->owner    = self::factory()->user->create();
		$this->space_id = $this->space( 'open' );
	}

	private function space( string $type ): int {
		return (int) ( new SpaceService() )->create(
			$this->owner,
			array(
				'name' => 'Can post ' . $type,
				'slug' => 'can-post-' . $type . '-' . wp_rand( 1000, 99999 ),
				'type' => $type,
			)
		);
	}

	/** `can_post` on GET /spaces/{id}, GET /spaces/slug/{slug} and the GET /spaces row for this viewer. */
	private function flags( int $viewer, int $space_id ): array {
		wp_set_current_user( $viewer );
		wp_cache_flush();
		$single = rest_do_request( new WP_REST_Request( 'GET', "/buddynext/v1/spaces/{$space_id}" ) )->get_data();
		$slug   = rest_do_request( new WP_REST_Request( 'GET', '/buddynext/v1/spaces/slug/' . $single['slug'] ) )->get_data();
		$list   = new WP_REST_Request( 'GET', '/buddynext/v1/spaces' );
		$list->set_param( 'per_page', 50 );
		$rows = (array) rest_do_request( $list )->get_data();
		$rows = $rows['items'] ?? $rows;
		$row  = current( array_filter( $rows, static fn( $r ) => (int) ( $r['id'] ?? 0 ) === $space_id ) );
		return array(
			'single' => $single['can_post'] ?? null,
			'slug'   => $slug['can_post'] ?? null,
			'list'   => false === $row ? 'absent' : ( $row['can_post'] ?? null ),
		);
	}

	/** Whether POST /posts into the space succeeds for this viewer. */
	private function post_succeeds( int $viewer, int $space_id ): bool {
		wp_set_current_user( $viewer );
		wp_cache_flush();
		$request = new WP_REST_Request( 'POST', '/buddynext/v1/posts' );
		$request->set_body_params(
			array(
				'content'  => 'Can post check ' . wp_rand(),
				'space_id' => $space_id,
			)
		);
		$status = rest_do_request( $request )->get_status();
		return $status >= 200 && $status < 300;
	}

	private function assert_agrees( int $viewer, int $space_id, bool $expected, string $who ): void {
		$flags = $this->flags( $viewer, $space_id );
		$this->assertSame( $expected, $flags['single'], "{$who}: single" );
		$this->assertSame( $expected, $flags['slug'], "{$who}: slug route" );
		if ( 'absent' !== $flags['list'] ) {
			$this->assertSame( $expected, $flags['list'], "{$who}: directory row" );
		}
		$this->assertSame( $expected, $this->post_succeeds( $viewer, $space_id ), "{$who}: POST /posts must agree with can_post" );
	}

	public function test_member_may_post(): void {
		$member = self::factory()->user->create();
		( new SpaceMemberService() )->join( $this->space_id, $member );
		$this->assert_agrees( $member, $this->space_id, true, 'member' );
	}

	public function test_non_member_may_not_post(): void {
		$this->assert_agrees( self::factory()->user->create(), $this->space_id, false, 'non-member' );
	}

	public function test_guest_may_not_post(): void {
		$this->assertSame( false, $this->flags( 0, $this->space_id )['single'] );
		$this->assertFalse( $this->post_succeeds( 0, $this->space_id ) );
	}

	public function test_banned_member_may_not_post(): void {
		$member = self::factory()->user->create();
		( new SpaceMemberService() )->join( $this->space_id, $member );
		( new SpaceMemberService() )->ban_from_space( $this->space_id, $member, $this->owner );
		$this->assert_agrees( $member, $this->space_id, false, 'banned' );
	}

	public function test_pending_requester_may_not_post(): void {
		$space_id = $this->space( 'private' );
		$member   = self::factory()->user->create();
		( new SpaceMemberService() )->request_join( $space_id, $member );
		$this->assertSame( 'pending', ( new SpaceMemberService() )->get_status( $space_id, $member ) );
		$this->assert_agrees( $member, $space_id, false, 'pending' );
	}

	public function test_mods_only_space_refuses_members_and_admits_owner(): void {
		$member = self::factory()->user->create();
		( new SpaceMemberService() )->join( $this->space_id, $member );
		update_space_meta( $this->space_id, 'who_can_post', 'mods' );
		$this->assert_agrees( $member, $this->space_id, false, 'member in a mods-only space' );
		$this->assert_agrees( $this->owner, $this->space_id, true, 'owner in a mods-only space' );
	}

	public function test_owner_only_space_refuses_members(): void {
		$member = self::factory()->user->create();
		( new SpaceMemberService() )->join( $this->space_id, $member );
		update_space_meta( $this->space_id, 'who_can_post', 'owner' );
		$this->assert_agrees( $member, $this->space_id, false, 'member in an owner-only space' );
	}

	public function test_archived_space_refuses_the_owner(): void {
		( new SpaceService() )->archive( $this->space_id, $this->owner );
		$this->assertSame( false, $this->flags( $this->owner, $this->space_id )['single'] );
		$this->assertFalse( $this->post_succeeds( $this->owner, $this->space_id ) );
	}

	public function test_suspended_member_may_not_post(): void {
		$member = self::factory()->user->create();
		( new SpaceMemberService() )->join( $this->space_id, $member );
		buddynext_service( 'moderation' )->suspend( $member, 'test', 7 );
		$this->assert_agrees( $member, $this->space_id, false, 'suspended' );
	}

	/** `can_post_reason` on the single route and the directory row for this viewer. */
	private function reasons( int $viewer, int $space_id ): array {
		wp_set_current_user( $viewer );
		wp_cache_flush();
		$single = rest_do_request( new WP_REST_Request( 'GET', "/buddynext/v1/spaces/{$space_id}" ) )->get_data();
		$list   = new WP_REST_Request( 'GET', '/buddynext/v1/spaces' );
		$list->set_param( 'per_page', 50 );
		$rows = (array) rest_do_request( $list )->get_data();
		$rows = $rows['items'] ?? $rows;
		$row  = current( array_filter( $rows, static fn( $r ) => (int) ( $r['id'] ?? 0 ) === $space_id ) );
		$this->assertArrayHasKey( 'can_post_reason', $single );
		return array(
			'single' => $single['can_post_reason'],
			'list'   => false === $row ? 'absent' : ( array_key_exists( 'can_post_reason', $row ) ? $row['can_post_reason'] : 'missing' ),
		);
	}

	public function test_reason_is_null_when_the_member_may_post(): void {
		$member = self::factory()->user->create();
		( new SpaceMemberService() )->join( $this->space_id, $member );
		$r = $this->reasons( $member, $this->space_id );
		$this->assertNull( $r['single'] );
		$this->assertContains( $r['list'], array( null, 'absent' ), 'directory row' );
	}

	/** Each refusal carries the sentence the web composer / feed panel shows for it. */
	public function test_reason_names_each_refusal_in_the_web_wording(): void {
		$svc    = new SpaceMemberService();
		$member = self::factory()->user->create();
		$svc->join( $this->space_id, $member );

		$this->assertSame( 'Join the space to post and reply.', $this->reasons( self::factory()->user->create(), $this->space_id )['single'] );

		update_space_meta( $this->space_id, 'who_can_post', 'mods' );
		$this->assertSame( 'Only the space owner and moderators can post here. You can still react and reply.', $this->reasons( $member, $this->space_id )['single'] );
		update_space_meta( $this->space_id, 'who_can_post', 'owner' );
		$this->assertSame( 'Only the space owner can post here. You can still react and reply.', $this->reasons( $member, $this->space_id )['single'] );
		update_space_meta( $this->space_id, 'who_can_post', 'members' );

		buddynext_service( 'moderation' )->suspend( $member, 'test', 7 );
		$this->assertSame( 'Your account is suspended, so you cannot post right now.', $this->reasons( $member, $this->space_id )['single'] );

		$banned = self::factory()->user->create();
		$svc->join( $this->space_id, $banned );
		$svc->ban_from_space( $this->space_id, $banned, $this->owner );
		$this->assertSame( 'You were removed from this space by a moderator, so you can read it but not post or join.', $this->reasons( $banned, $this->space_id )['single'] );

		( new SpaceService() )->archive( $this->space_id, $this->owner );
		$this->assertStringStartsWith( 'This space is archived.', $this->reasons( $this->owner, $this->space_id )['single'] );
	}
}
