<?php // phpcs:disable Squiz.Commenting.FunctionComment.Missing -- concise, self-describing test methods.
/**
 * A banned viewer reads 'banned' (card 10624585368). A ban deletes the membership
 * row, so the status must come from bn_space_bans: get_status(), membership_map()
 * and every REST membership_status say 'banned' with no row, a lifted ban reads as
 * no standing, and a directory page asks once however many spaces it holds.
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
 * @covers \BuddyNext\Spaces\SpaceMemberService::get_status
 * @covers \BuddyNext\Spaces\SpaceMemberService::membership_map
 * @covers \BuddyNext\Spaces\SpaceMemberService::ban_from_space
 * @covers \BuddyNext\Spaces\SpaceController::get_space
 * @covers \BuddyNext\Spaces\SpaceController::list_spaces
 */
class SpaceBannedViewerStatusTest extends \WP_Test_REST_TestCase {

	private int $owner;
	private int $banned;
	private SpaceMemberService $members;

	public function set_up(): void {
		parent::set_up();
		Installer::run();

		$this->members = new SpaceMemberService();
		$this->owner   = self::factory()->user->create();
		$this->banned  = self::factory()->user->create();
	}

	private function banned_space( string $slug ): int {
		$space_id = (int) ( new SpaceService() )->create(
			$this->owner,
			array(
				'name' => 'Zqbv ' . $slug,
				'slug' => $slug,
				'type' => 'open',
			)
		);
		$this->members->join( $space_id, $this->banned );
		$this->assertTrue( $this->members->ban_from_space( $space_id, $this->banned, $this->owner ) );
		return $space_id;
	}

	private function list_statuses( int $per_page ): array {
		wp_set_current_user( $this->banned );
		$req = new WP_REST_Request( 'GET', '/buddynext/v1/spaces' );
		$req->set_param( 'search', 'Zqbv' );
		$req->set_param( 'per_page', $per_page );
		$data = (array) rest_do_request( $req )->get_data();
		return array_column( (array) ( $data['items'] ?? $data ), 'membership_status', 'id' );
	}

	public function test_normal_ban_with_no_row_reads_banned_on_single_and_list(): void {
		$space_id = $this->banned_space( 'zqbv-one' );
		wp_cache_flush();

		$this->assertSame( 'banned', $this->members->get_status( $space_id, $this->banned ) );

		wp_set_current_user( $this->banned );
		$res = rest_do_request( new WP_REST_Request( 'GET', "/buddynext/v1/spaces/{$space_id}" ) );
		$this->assertSame( 200, $res->get_status() );
		$this->assertSame( 'banned', $res->get_data()['membership_status'] ?? null );

		$this->assertSame( 'banned', $this->list_statuses( 10 )[ $space_id ] ?? null );
	}

	// The ban deletes an active row, so the count drops by one.
	public function test_ban_takes_the_member_off_the_count(): void {
		$space_id = $this->banned_space( 'zqbv-count' );
		$this->assertSame( 1, (int) ( ( new SpaceService() )->get( $space_id )['member_count'] ?? -1 ) );
	}

	public function test_lifted_ban_reads_no_standing(): void {
		$space_id = $this->banned_space( 'zqbv-lift' );
		$this->assertSame( 'banned', $this->list_statuses( 10 )[ $space_id ] ?? null );
		// The reader primed the status cache with 'banned'; lifting the ban must clear it.
		$this->assertTrue( $this->members->unban_from_space( $space_id, $this->banned, $this->owner ) );
		$this->assertNull( $this->members->get_status( $space_id, $this->banned ) );
		wp_cache_flush();

		$this->assertNull( $this->members->get_status( $space_id, $this->banned ) );
		wp_set_current_user( $this->banned );
		$res = rest_do_request( new WP_REST_Request( 'GET', "/buddynext/v1/spaces/{$space_id}" ) );
		$this->assertSame( '', $res->get_data()['membership_status'] ?? null );
		$this->assertSame( '', $this->list_statuses( 10 )[ $space_id ] ?? null );
	}

	public function test_membership_map_asks_once_for_any_page_size(): void {
		$ids = array();
		for ( $i = 0; $i < 6; $i++ ) {
			$ids[] = $this->banned_space( 'zqbv-page-' . $i );
		}

		global $wpdb;
		$count = function ( array $page ) use ( $wpdb ): int {
			wp_cache_flush();
			$before = $wpdb->num_queries;
			$map    = $this->members->membership_map( $this->banned, $page );
			$this->assertSame( array_fill_keys( $page, 'banned' ), array_map( static fn( $m ) => $m['status'], $map ) );
			return $wpdb->num_queries - $before;
		};

		$this->assertSame( $count( array_slice( $ids, 0, 2 ) ), $count( $ids ) );
	}
}
