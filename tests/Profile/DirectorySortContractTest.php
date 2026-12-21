<?php
/**
 * The member directory sort contract: one set of sorts, one order on every surface.
 *
 * The server-rendered page and the REST cursor pages must list members in the
 * same order for every sort; aliases from old links and API clients resolve to
 * the sort they mean; a sort the viewer is not offered falls back to the default;
 * and the recently-active order never ranks a member who hides their status by
 * when they were last seen, except for staff.
 *
 * @package BuddyNext\Tests\Profile
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Profile;

use BuddyNext\Core\Installer;
use BuddyNext\Profile\MemberDirectoryService;
use BuddyNext\Realtime\PresenceService;
use WP_UnitTestCase;

/**
 * @covers \BuddyNext\Profile\MemberDirectoryService
 */
class DirectorySortContractTest extends WP_UnitTestCase {

	private MemberDirectoryService $service;
	private int $viewer_id;
	private int $staff_id;
	/** @var int[] Members by last seen, most recent first. */
	private array $by_activity = array();

	public function set_up(): void {
		parent::set_up();
		Installer::run();
		global $wpdb;

		$this->service   = new MemberDirectoryService();
		$this->viewer_id = self::factory()->user->create();
		$this->staff_id  = self::factory()->user->create( array( 'role' => 'administrator' ) );

		$now = time();
		foreach ( range( 1, 7 ) as $i ) {
			$uid                 = self::factory()->user->create( array( 'display_name' => 'Member ' . chr( 72 - $i ) ) );
			$this->by_activity[] = $uid;
			$wpdb->replace(
				$wpdb->prefix . 'bn_presence',
				array(
					'user_id'     => $uid,
					'last_active' => $now - ( $i * 300 ),
				)
			);
		}

		add_filter( 'buddynext_member_directory_per_page', static fn(): int => 3 );
	}

	/**
	 * Every member id the REST pages return, in order.
	 *
	 * @param int    $viewer Viewer.
	 * @param string $sort   Requested sort.
	 * @return int[]
	 */
	private function rest_ids( int $viewer, string $sort ): array {
		$ids    = array();
		$cursor = null;
		do {
			$page = $this->service->list_members( $viewer, $cursor, 3, array( 'sort' => $sort ) );
			foreach ( $page['items'] as $item ) {
				$ids[] = (int) ( $item['user_id'] ?? $item['id'] );
			}
			$cursor = $page['next_cursor'];
		} while ( null !== $cursor && count( $ids ) < 100 );
		return $ids;
	}

	/**
	 * The ids the server-rendered page shows for one page.
	 *
	 * @param int                 $viewer  Viewer.
	 * @param array<string,mixed> $request Query args.
	 * @param int                 $page    Page number.
	 * @return int[]
	 */
	private function ssr_ids( int $viewer, array $request, int $page ): array {
		$req = $this->service->ssr_request( $viewer, $request, $page );
		return $this->service->ssr_page_user_ids( $viewer, $req['query_args'], $req['filters'] );
	}

	public function test_server_page_matches_rest_order_for_every_sort(): void {
		foreach ( array( 'newest', 'alphabetical', 'online' ) as $sort ) {
			$rest = $this->rest_ids( $this->viewer_id, $sort );
			$this->assertSame( array_slice( $rest, 0, 3 ), $this->ssr_ids( $this->viewer_id, array( 'sort' => $sort ), 1 ), "$sort page 1" );
			$this->assertSame( array_slice( $rest, 3, 3 ), $this->ssr_ids( $this->viewer_id, array( 'sort' => $sort ), 2 ), "$sort page 2" );
		}
	}

	public function test_online_orders_by_last_seen(): void {
		$rest = $this->rest_ids( $this->viewer_id, 'online' );
		$this->assertSame( $this->by_activity, array_slice( $rest, 0, count( $this->by_activity ) ) );
	}

	public function test_old_words_resolve_to_the_sort_they_mean(): void {
		$this->assertSame( 'online', $this->service->normalize_sort( 'most_active', $this->viewer_id ) );
		$this->assertSame( 'online', $this->service->normalize_sort( 'post_count', $this->viewer_id ) );
		$this->assertSame( 'online', $this->service->normalize_sort( 'active', $this->viewer_id ), 'The app asks for sort=active.' );
		$this->assertSame( 'newest', $this->service->normalize_sort( 'registered', $this->viewer_id ) );
		$this->assertSame( 'alphabetical', $this->service->normalize_sort( 'display_name', $this->viewer_id ) );
		$this->assertSame( 'newest', $this->service->normalize_sort( 'nonsense', $this->viewer_id ) );
		// A legacy ?orderby= link paints the same order as ?sort=.
		$this->assertSame( $this->ssr_ids( $this->viewer_id, array( 'sort' => 'online' ), 1 ), $this->ssr_ids( $this->viewer_id, array( 'orderby' => 'post_count' ), 1 ) );
	}

	public function test_hidden_member_sorts_as_never_seen_except_for_staff(): void {
		$hidden = $this->by_activity[0];
		update_user_meta( $hidden, PresenceService::HIDE_META, '1' );

		$member_order = $this->rest_ids( $this->viewer_id, 'online' );
		$this->assertNotSame( $hidden, $member_order[0], 'A member who hides their status must not lead the order.' );
		$this->assertGreaterThan( array_search( $this->by_activity[6], $member_order, true ), array_search( $hidden, $member_order, true ) );
		$this->assertSame( array_slice( $member_order, 0, 3 ), $this->ssr_ids( $this->viewer_id, array( 'sort' => 'online' ), 1 ) );

		$this->assertSame( $hidden, $this->rest_ids( $this->staff_id, 'online' )[0], 'Staff see real presence.' );
	}

	public function test_guest_is_not_offered_the_activity_sort(): void {
		$this->assertArrayNotHasKey( 'online', $this->service->sort_options( 0 ) );
		$this->assertSame( 'newest', $this->service->normalize_sort( 'online', 0 ) );
		$this->assertSame( $this->rest_ids( 0, 'newest' ), $this->rest_ids( 0, 'online' ) );
	}

	public function test_a_filtered_out_sort_is_rejected_everywhere(): void {
		add_filter(
			'buddynext_member_directory_sort_options',
			static function ( array $options ): array {
				unset( $options['alphabetical'] );
				return $options;
			}
		);
		$this->assertSame( 'newest', $this->service->normalize_sort( 'alphabetical', $this->viewer_id ) );
		$this->assertSame( $this->rest_ids( $this->viewer_id, 'newest' ), $this->rest_ids( $this->viewer_id, 'alphabetical' ) );
		$this->assertSame( 'newest', $this->service->ssr_request( $this->viewer_id, array( 'sort' => 'alphabetical' ), 1 )['sort'] );
	}

	public function test_default_sort_filter_drives_page_and_rest(): void {
		add_filter( 'buddynext_member_directory_default_sort', static fn(): string => 'alphabetical' );
		$this->assertSame( 'alphabetical', $this->service->ssr_request( $this->viewer_id, array(), 1 )['sort'] );
		$this->assertSame( $this->rest_ids( $this->viewer_id, 'alphabetical' ), $this->rest_ids( $this->viewer_id, '' ) );

		// A default the viewer is not offered falls back to the first option.
		add_filter( 'buddynext_member_directory_default_sort', static fn(): string => 'online', 20 );
		$this->assertSame( 'newest', $this->service->default_sort( 0 ) );
	}

	public function test_controls_filter_cannot_show_what_cannot_work(): void {
		add_filter(
			'buddynext_member_directory_controls',
			static function ( array $controls ): array {
				$controls['view'] = false;
				return $controls;
			}
		);
		$guest = $this->service->controls( 0 );
		$this->assertFalse( $guest['view'] );
		$this->assertFalse( $guest['online'], 'Guests cannot see presence.' );
		$this->assertFalse( $guest['relation'], 'Guests have no follows or connections.' );
		$member = $this->service->controls( $this->viewer_id );
		$this->assertTrue( $member['online'] );
		$this->assertTrue( $member['relation'] );
	}
}
