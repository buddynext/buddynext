<?php // phpcs:disable Squiz.Commenting.FunctionComment.Missing -- concise, self-describing test methods.
/**
 * Shadow-banning is offered where the service accepts it, and the list can be narrowed to it.
 *
 * @package BuddyNext\Tests\Moderation
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Moderation;

use BuddyNext\Admin\Members;
use BuddyNext\Core\Installer;

class ShadowBanScreensTest extends \WP_UnitTestCase {

	private int $admin;
	private int $member;

	public function set_up(): void {
		parent::set_up();
		Installer::run();
		$this->admin  = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->member = self::factory()->user->create();
		wp_set_current_user( $this->admin );
	}

	public function test_refusals_name_the_shadow_ban_and_the_write_asks_the_same_rule(): void {
		$mod = buddynext_service( 'moderation' );
		foreach ( array( array( $this->admin, $this->admin ), array( $this->admin, $this->member ), array( $this->member, 0 ) ) as list( $target, $actor ) ) {
			$refusal = $mod->shadow_ban_refusal( $target, $actor );
			$this->assertWPError( $refusal );
			$this->assertStringContainsString( 'shadow-ban', $refusal->get_error_message() );
			$this->assertWPError( $mod->shadow_ban( $target, $actor ) );
			$this->assertFalse( $mod->is_shadow_banned( $target ) );
		}
		$this->assertNull( $mod->shadow_ban_refusal( $this->member, $this->admin ) );
	}

	public function test_the_members_list_marks_and_filters_shadow_banned_members(): void {
		$this->assertTrue( buddynext_service( 'moderation' )->shadow_ban( $this->member, $this->admin ) );
		$list = ( new Members() )->list_members( array( 'status' => 'shadow_banned' ) );
		$this->assertSame( array( $this->member ), array_map( 'intval', array_column( $list['members'], 'id' ) ) );
		$this->assertTrue( $list['members'][0]['shadow_banned'] );

		$active = ( new Members() )->list_members( array( 'status' => 'active', 'per_page' => 100 ) );
		$this->assertContains( $this->member, array_map( 'intval', array_column( $active['members'], 'id' ) ), 'A shadow-banned member is still active.' );
	}

	public function test_a_moderator_lifts_neither_their_own_ban_nor_one_set_above_them(): void {
		$mod = buddynext_service( 'moderation' );
		$ids = self::factory()->user->create_many( 2 );
		foreach ( $ids as $id ) {
			( new \BuddyNext\Core\RoleService() )->set_role( $id, 'moderator' );
		}
		list( $one, $two ) = $ids;

		$this->assertTrue( $mod->shadow_ban( $one, $two ) );
		$this->assertWPError( $mod->unshadow_ban( $one, $one ), 'Not their own.' );
		$this->assertTrue( $mod->unshadow_ban( $one, $two ) );

		$this->assertTrue( $mod->shadow_ban( $this->member, $this->admin ) );
		$this->assertTrue( $mod->shadow_ban( $this->member, $one ), 'Repeating a ban changes nothing.' );
		$this->assertFalse( $mod->can_lift_shadow_ban( $one, $this->member ) );
		$this->assertWPError( $mod->unshadow_ban( $this->member, $one ), 'Not one an administrator set.' );
		$this->assertTrue( $mod->is_shadow_banned( $this->member ) );
		$this->assertTrue( $mod->unshadow_ban( $this->member, $this->admin ) );
		$this->assertTrue( $mod->can_lift_shadow_ban( $this->admin, $this->admin ), 'The only administrator is never locked out.' );
	}
}
