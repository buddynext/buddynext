<?php // phpcs:disable WordPress.Files.FileName.NotHyphenatedLowercase,WordPress.Files.FileName.InvalidClassFileName -- PSR-4 naming used throughout this plugin.
/**
 * Archiving a space makes its sub-spaces read-only with it, and deleting it says what happens to them.
 *
 * @package BuddyNext\Tests\Spaces
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Spaces;

use BuddyNext\Core\Installer;
use BuddyNext\Core\PermissionService;
use BuddyNext\Spaces\SpaceMemberService;
use BuddyNext\Spaces\SpaceService;
use WP_UnitTestCase;

/**
 * @covers \BuddyNext\Spaces\SpaceService::is_archived
 */
class ArchivedParentTest extends WP_UnitTestCase {

	private SpaceService $spaces;
	private int $owner;
	private int $member;
	private int $parent;
	private int $child;

	public function set_up(): void {
		parent::set_up();
		Installer::install_schema();
		$this->spaces = buddynext_service( 'spaces' );
		$this->owner  = (int) self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->member = (int) self::factory()->user->create();
		$this->parent = $this->space( 'Gardens' );
		$this->child  = $this->space( 'Roses', $this->parent );
	}

	private function space( string $name, ?int $parent_id = null, string $type = 'open' ): int {
		return (int) $this->spaces->create(
			$this->owner,
			array(
				'name'      => $name,
				'slug'      => sanitize_title( $name ) . '-' . wp_rand( 1000, 99999 ),
				'type'      => $type,
				'parent_id' => $parent_id,
			)
		);
	}

	private function listed(): bool {
		$rows = $this->spaces->list_spaces( array( 'viewer' => $this->member, 'per_page' => 50 ) );
		return in_array( $this->child, array_map( 'intval', array_column( $rows['items'] ?? $rows, 'id' ) ), true );
	}

	private function indexed(): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}bn_search_index WHERE object_type = 'space' AND object_id = %d", $this->child ) );
	}

	public function test_archiving_a_parent_closes_its_sub_spaces_until_it_is_restored(): void {
		$members = new SpaceMemberService();
		$this->assertTrue( $members->join( $this->child, $this->member ) );
		$post = array(
			'content'  => 'Hello',
			'space_id' => $this->child,
		);
		$this->assertIsInt( buddynext_service( 'post_service' )->create( $this->member, $post ) );
		$was_listed = $this->listed();

		$this->assertTrue( $this->spaces->archive( $this->parent, $this->owner ) );

		$refused = buddynext_service( 'post_service' )->create( $this->member, $post );
		$this->assertWPError( $refused );
		$this->assertSame( 'space_archived', $refused->get_error_code() );
		$this->assertFalse( \BuddyNext\Comments\CommentService::viewer_can_comment( array( 'space_id' => $this->child ), $this->member ), 'Comment is not offered where it is refused.' );
		$other = (int) self::factory()->user->create();
		$this->assertSame( 'space_archived', $members->join( $this->child, $other )->get_error_code() );
		$this->assertFalse( $members->can_join( (array) $this->spaces->get( $this->child ), $other ) );
		$this->assertSame( 'none', $members->join_state( (array) $this->spaces->get( $this->child ), 0 ) );
		$this->assertFalse( $this->listed(), 'A closed sub-space is not offered in the directory.' );
		$this->assertTrue( rest_do_request( new \WP_REST_Request( 'GET', '/buddynext/v1/spaces/' . $this->child ) )->get_data()['is_archived'], 'The API gives the answer the page gives.' );
		$this->assertSame( 0, $this->indexed(), 'Search leaves it out too.' );

		$this->assertTrue( $this->spaces->unarchive( $this->parent, $this->owner ) );
		$this->assertIsInt( buddynext_service( 'post_service' )->create( $this->member, $post ), 'Restoring the parent opens it again.' );
		$this->assertSame( $was_listed, $this->listed() );
		$this->assertSame( 1, $this->indexed() );
	}

	public function test_a_sub_space_is_not_restored_under_an_archived_parent(): void {
		$this->spaces->archive( $this->child, $this->owner );
		$this->spaces->archive( $this->parent, $this->owner );
		$this->assertSame( 'parent_archived', $this->spaces->unarchive( $this->child, $this->owner )->get_error_code() );
		$this->spaces->unarchive( $this->parent, $this->owner );
		$this->assertTrue( $this->spaces->is_archived( $this->child ), 'Its own archive outlives the parent being restored.' );
	}

	public function test_the_sub_spaces_owner_cannot_move_it_out_of_an_archived_parent(): void {
		global $wpdb;
		$wpdb->update( $wpdb->prefix . 'bn_spaces', array( 'owner_id' => $this->member ), array( 'id' => $this->child ) );
		$wpdb->replace(
			$wpdb->prefix . 'bn_space_members',
			array(
				'space_id' => $this->child,
				'user_id'  => $this->member,
				'role'     => 'owner',
				'status'   => 'active',
			)
		);
		wp_cache_flush();
		$this->spaces->archive( $this->parent, $this->owner );

		$moved = $this->spaces->update( $this->child, $this->member, array( 'parent_id' => 0 ) );
		$this->assertWPError( $moved );
		$this->assertSame( 'parent_archived', $moved->get_error_code() );
		$this->assertTrue( $this->spaces->is_archived( $this->child ) );
		$this->assertStringNotContainsString( 'Gardens', $moved->get_error_message(), 'The owner may not know the parent.' );

		$this->assertTrue( $this->spaces->update( $this->child, $this->owner, array( 'parent_id' => 0 ) ), 'Whoever may restore the parent may move it out.' );
	}

	public function test_a_waiting_request_is_not_approved_while_archived(): void {
		$private = $this->space( 'Orchard', null, 'private' );
		$members = new SpaceMemberService();
		$this->assertTrue( $members->request_join( $private, $this->member ) );
		$this->spaces->archive( $private, $this->owner );
		$this->assertSame( 'space_archived', $members->approve_request( $private, $this->owner, $this->member )->get_error_code() );
		$this->assertSame( 'pending', $members->get_status( $private, $this->member ), 'The request waits for the space to reopen.' );
	}

	public function test_the_delete_warning_names_only_sub_spaces_the_viewer_can_see(): void {
		$this->space( 'Hidden bed', $this->parent, 'secret' );
		$this->assertStringContainsString( 'Roses', $this->spaces->delete_note( $this->parent, $this->owner ) );
		$note = $this->spaces->delete_note( $this->parent, $this->member );
		$this->assertStringContainsString( 'Roses and 1 sub-space', $note );
		$this->assertStringNotContainsString( 'Hidden bed', $note );
		$this->assertStringNotContainsString( 'top-level', $this->spaces->delete_note( $this->child, $this->owner ) );
	}

	public function test_the_delete_warning_counts_archived_sub_spaces(): void {
		$this->space( 'Hidden bed', $this->parent, 'secret' );
		$old = $this->space( 'Old bed', $this->parent );
		$this->assertTrue( $this->spaces->archive( $old, $this->owner ) );
		$note = $this->spaces->delete_note( $this->parent, $this->owner );
		foreach ( array( 'Roses', 'Hidden bed', 'Old bed (archived)' ) as $name ) {
			$this->assertStringContainsString( $name, $note );
		}
		$this->assertStringContainsString( 'and 1 sub-space.', $this->spaces->delete_note( $this->parent, $this->member ) );
	}

	public function test_removing_a_member_is_written_in_the_log(): void {
		$members = new SpaceMemberService();
		$members->join( $this->parent, $this->member );
		$this->assertTrue( $members->remove( $this->parent, $this->member, $this->owner ) );
		$log = ( new \BuddyNext\Moderation\ModerationLogService() )->get_log( array( 'action' => 'space_remove' ) )['items'];
		$this->assertSame( array( 1, $this->owner, $this->member, $this->parent ), array( count( $log ), (int) $log[0]['actor_id'], (int) $log[0]['target_user_id'], (int) $log[0]['space_id'] ) );
	}

	public function test_every_space_reply_names_the_callers_role(): void {
		$members = new SpaceMemberService();
		$child   = $this->child;
		$banned  = self::factory()->user->create();
		$members->join( $child, $this->member );
		$members->change_role( $child, $this->member, 'moderator', $this->owner );
		$this->assertTrue( $members->ban_from_space( $child, $banned, $this->owner ) );
		do_action( 'rest_api_init' );

		foreach ( array( $this->owner => 'owner', $this->member => 'moderator', $banned => null, 0 => null ) as $user => $role ) {
			wp_set_current_user( $user );
			foreach ( array( "spaces/{$this->parent}/subspaces", "users/{$this->owner}/spaces", 'spaces', "spaces/{$child}" ) as $path ) {
				$request = new \WP_REST_Request( 'GET', '/buddynext/v1/' . $path );
				$request->set_query_params( array( 'include_subspaces' => '1' ) );
				$data = rest_do_request( $request )->get_data();
				$rows = isset( $data['id'] ) ? array( $data ) : ( $data['subspaces'] ?? $data );
				$row  = array_values( array_filter( $rows, fn( $s ): bool => (int) $s['id'] === $child ) )[0] ?? null;
				$this->assertNotNull( $row, "$path has the sub-space" );
				$this->assertArrayHasKey( 'viewer_role', $row, $path );
				$this->assertSame( $role, $row['viewer_role'], "$path for " . ( $role ?? 'nobody' ) );
			}
		}
	}

	public function test_the_edit_flag_and_the_write_give_a_moderator_one_answer(): void {
		( new SpaceMemberService() )->join( $this->parent, $this->member );
		$this->assertTrue( ( new SpaceMemberService() )->change_role( $this->parent, $this->member, 'moderator', $this->owner ) );
		do_action( 'rest_api_init' );
		foreach ( array( $this->owner => true, $this->member => false ) as $user => $may ) {
			wp_set_current_user( $user );
			$one  = rest_do_request( new \WP_REST_Request( 'GET', "/buddynext/v1/spaces/{$this->parent}" ) )->get_data();
			$list = rest_do_request( new \WP_REST_Request( 'GET', '/buddynext/v1/spaces' ) )->get_data();
			$row  = array_values( array_filter( $list['items'] ?? $list, fn( $s ): bool => (int) $s['id'] === $this->parent ) )[0];
			$this->assertSame( array( $may, $may, true, $may ? 'owner' : 'moderator' ), array( $one['can_edit_space'], $row['can_edit_space'], $one['can_manage'], $one['viewer_role'] ) );
			$this->assertSame( $may, true === $this->spaces->update( $this->parent, $user, array( 'description' => 'New words' ) ) );
		}
	}

	public function test_a_banned_member_is_told_they_were_removed(): void {
		$members = new SpaceMemberService();
		$members->join( $this->child, $this->member );
		$this->assertTrue( $members->ban_from_space( $this->child, $this->member, $this->owner ) );
		$error = PermissionService::denied_error( $this->member, 'buddynext-spaces/post', array( 'space_id' => $this->child ) );
		$this->assertSame( 'space_banned', $error->get_error_code() );
		$this->assertStringContainsString( 'removed from this space', $error->get_error_message() );
	}

	public function test_only_a_real_member_is_linked_when_mentioned(): void {
		self::factory()->user->create( array( 'user_login' => 'realperson' ) );
		$html = buddynext_format_content( 'Hello @realperson and @nonexistentuser' );
		$this->assertStringContainsString( 'class="bn-mention">@realperson</a>', $html );
		$this->assertStringContainsString( 'and @nonexistentuser', $html );
	}
}
