<?php
/**
 * A guest's "my Spaces" (mine, managed, joined) is an empty set on every door.
 *
 * @package BuddyNext\Tests\Spaces
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Spaces;

use BuddyNext\Core\Installer;
use BuddyNext\Spaces\SpaceService;
use WP_REST_Request;
use WP_REST_Server;

/**
 * SpaceService answers a member scope for user 0 with nothing, never the directory.
 */
class GuestMySpacesTest extends \WP_UnitTestCase {

	private SpaceService $spaces;

	public function set_up(): void {
		parent::set_up();
		Installer::run();
		global $wp_rest_server;
		$wp_rest_server = new WP_REST_Server();
		do_action( 'rest_api_init' );
		$this->spaces = new SpaceService();
		$owner        = self::factory()->user->create();
		for ( $i = 1; $i <= 3; $i++ ) {
			$this->spaces->create(
				$owner,
				array(
					'name' => "Guest Scope {$i}",
					'slug' => "guest-scope-{$i}",
					'type' => 'open',
				)
			);
		}
		wp_set_current_user( 0 );
	}

	public function test_member_zero_is_an_empty_set_for_the_service(): void {
		$this->assertGreaterThanOrEqual( 3, (int) $this->spaces->list_spaces_with_total( array( 'viewer' => 0 ) )['total'], 'the public directory has the spaces' );

		foreach ( array( '', 'manage', 'joined' ) as $role ) {
			$args = array(
				'viewer'      => 0,
				'member'      => 0,
				'member_role' => $role,
			);
			$this->assertSame( 0, (int) $this->spaces->list_spaces_with_total( $args )['total'], "member 0 / {$role}: total" );
			$this->assertSame( array(), $this->spaces->list_spaces( $args ), "member 0 / {$role}: rows" );
			$this->assertSame( array(), $this->spaces->search( 'Guest', $args ), "member 0 / {$role}: search" );
		}
	}

	public function test_guest_directory_page_with_the_mine_scope_lists_nothing(): void {
		foreach ( array( '', 'managed', 'joined' ) as $membership ) {
			$parsed = $this->spaces->directory_request(
				0,
				false,
				array(
					'bn_scope'      => 'mine',
					'bn_membership' => $membership,
				),
				1
			);
			$this->assertFalse( $parsed['is_mine'], 'a guest gets no My Spaces sections' );
			$this->assertSame( 0, (int) $this->spaces->list_spaces_with_total( $parsed['query_args'] )['total'], "mine/{$membership}" );
		}
	}

	public function test_guest_rest_mine_and_membership_are_empty(): void {
		foreach ( array( array( 'mine' => '1' ), array( 'membership' => 'managed' ), array( 'membership' => 'joined' ) ) as $params ) {
			$request = new WP_REST_Request( 'GET', '/buddynext/v1/spaces' );
			$request->set_query_params( $params + array( 'paginate' => '1' ) );
			$data = rest_get_server()->dispatch( $request )->get_data();
			$this->assertSame( 0, (int) $data['total'], (string) wp_json_encode( $params ) );
			$this->assertSame( array(), $data['items'], (string) wp_json_encode( $params ) );
		}
	}
}
