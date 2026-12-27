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

		$this->assertTrue( $this->spaces->unarchive( $this->parent, $this->owner ) );
		$this->assertIsInt( buddynext_service( 'post_service' )->create( $this->member, $post ), 'Restoring the parent opens it again.' );
		$this->assertSame( $was_listed, $this->listed() );
	}

	public function test_a_sub_space_is_not_restored_under_an_archived_parent(): void {
		$this->spaces->archive( $this->child, $this->owner );
		$this->spaces->archive( $this->parent, $this->owner );
		$this->assertSame( 'parent_archived', $this->spaces->unarchive( $this->child, $this->owner )->get_error_code() );
		$this->spaces->unarchive( $this->parent, $this->owner );
		$this->assertTrue( $this->spaces->is_archived( $this->child ), 'Its own archive outlives the parent being restored.' );
	}

	public function test_the_delete_warning_names_only_sub_spaces_the_viewer_can_see(): void {
		$this->space( 'Hidden bed', $this->parent, 'secret' );
		$this->assertStringContainsString( 'Roses', $this->spaces->delete_note( $this->parent, $this->owner ) );
		$note = $this->spaces->delete_note( $this->parent, $this->member );
		$this->assertStringContainsString( 'Roses and 1 sub-space', $note );
		$this->assertStringNotContainsString( 'Hidden bed', $note );
		$this->assertStringNotContainsString( 'top-level', $this->spaces->delete_note( $this->child, $this->owner ) );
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
