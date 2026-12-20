<?php // phpcs:disable Squiz.Commenting.FunctionComment.Missing -- concise, self-describing test methods.
/**
 * The space invite picker (GET /members?exclude_space=ID) never offers someone who is
 * already an active member of the space (App card 10624555140). The exclusion is SQL,
 * so a page stays full when the newest matches are members.
 *
 * @package BuddyNext\Tests\Profile
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Profile;

use BuddyNext\Core\Installer;
use BuddyNext\Spaces\SpaceMemberService;
use BuddyNext\Spaces\SpaceService;
use WP_REST_Request;

/**
 * @covers \BuddyNext\Profile\MemberDirectoryController::list_members
 * @covers \BuddyNext\Profile\MemberDirectoryService::list_members
 */
class MemberSearchExcludeSpaceTest extends \WP_Test_REST_TestCase {

	private int $owner;
	private int $space_id;
	private int $member;
	private int $outsider;

	public function set_up(): void {
		parent::set_up();
		Installer::run();

		$this->owner    = self::factory()->user->create();
		$this->space_id = (int) ( new SpaceService() )->create(
			$this->owner,
			array(
				'name' => 'Exclude room',
				'slug' => 'exclude-room',
				'type' => 'secret',
			)
		);

		// The member is NEWER, so the default newest sort puts them on page 1.
		$this->outsider = self::factory()->user->create(
			array(
				'display_name'    => 'Zqexcl Outsider',
				'user_registered' => '2020-01-01 00:00:00',
			)
		);
		$this->member   = self::factory()->user->create(
			array(
				'display_name'    => 'Zqexcl Member',
				'user_registered' => '2024-01-01 00:00:00',
			)
		);
		( new SpaceMemberService() )->join( $this->space_id, $this->member );
	}

	private function ids( int $viewer, int $exclude_space ): array {
		wp_set_current_user( $viewer );
		$req = new WP_REST_Request( 'GET', '/buddynext/v1/members' );
		$req->set_param( 'search', 'Zqexcl' );
		$req->set_param( 'per_page', 1 );
		if ( $exclude_space > 0 ) {
			$req->set_param( 'exclude_space', $exclude_space );
		}
		$data = (array) rest_do_request( $req )->get_data();
		return array_map( static fn( $i ) => (int) $i['user_id'], (array) ( $data['items'] ?? array() ) );
	}

	public function test_without_the_parameter_the_member_is_on_page_one(): void {
		$this->assertSame( array( $this->member ), $this->ids( $this->owner, 0 ) );
	}

	public function test_owner_picker_leaves_out_members_and_keeps_the_page_full(): void {
		$this->assertSame( array( $this->outsider ), $this->ids( $this->owner, $this->space_id ) );
	}

	// A secret roster cannot be probed: a viewer who cannot see it gets the plain search.
	public function test_viewer_without_roster_access_gets_the_parameter_ignored(): void {
		$stranger = self::factory()->user->create();
		$this->assertSame( array( $this->member ), $this->ids( $stranger, $this->space_id ) );
	}
}
