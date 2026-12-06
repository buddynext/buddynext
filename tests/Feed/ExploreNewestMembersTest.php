<?php // phpcs:disable WordPress.Files.FileName.NotHyphenatedLowercase,WordPress.Files.FileName.InvalidClassFileName -- PSR-4 naming used throughout this plugin.
/**
 * Explore "Newest members" is ordered by user ID and paged by keyset.
 *
 * @package BuddyNext\Tests\Feed
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Feed;

use BuddyNext\Core\Installer;
use BuddyNext\Feed\ExploreService;
use WP_UnitTestCase;

/**
 * Sorting by user_registered read and sorted every user (wp_users has no index on it).
 * Newest is now the highest ID, read down the primary key, and the next page continues
 * below the last ID shown.
 *
 * @covers \BuddyNext\Feed\ExploreService::deck
 */
class ExploreNewestMembersTest extends WP_UnitTestCase {

	/**
	 * Schema and a clean cache.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();
		Installer::run();
		wp_cache_flush();
	}

	/**
	 * Member ids on a members-deck page.
	 *
	 * @param array<string, mixed> $deck Deck payload.
	 * @return array<int, int>
	 */
	private function ids( array $deck ): array {
		return array_map( static fn( $c ) => (int) $c['user_id'], (array) $deck['items'] );
	}

	/**
	 * A higher ID is newer even with an older join date, and page two continues without overlap.
	 *
	 * @return void
	 */
	public function test_newest_members_follow_user_id_and_page_by_keyset(): void {
		$viewer = self::factory()->user->create();
		$recent = self::factory()->user->create( array( 'user_registered' => gmdate( 'Y-m-d H:i:s' ) ) );
		$old    = self::factory()->user->create( array( 'user_registered' => '2001-01-01 00:00:00' ) );
		wp_set_current_user( $viewer );

		$service = new ExploreService();
		$first   = $service->deck( 'members', null, 2 );
		$this->assertSame( array( $old, $recent ), $this->ids( $first ), 'the highest ID leads, whatever its join date' );
		$this->assertNotNull( $first['next_cursor'] );

		$second = $service->deck( 'members', $first['next_cursor'], 2 );
		$this->assertNotEmpty( $this->ids( $second ) );
		$this->assertSame( array(), array_intersect( $this->ids( $first ), $this->ids( $second ) ), 'page two repeats nobody' );
		$this->assertLessThan( $recent, max( $this->ids( $second ) ), 'page two continues below the last ID shown' );
	}

	/**
	 * A blocked and a held member inside the ID range are left out, and paging
	 * through every page shows each other member once, in ID order, with no gap.
	 *
	 * @return void
	 */
	public function test_keyset_pages_skip_excluded_members_without_repeats_or_gaps(): void {
		$viewer  = self::factory()->user->create();
		$a       = self::factory()->user->create();
		$blocked = self::factory()->user->create();
		$b       = self::factory()->user->create();
		$held    = self::factory()->user->create();
		$c       = self::factory()->user->create();
		$d       = self::factory()->user->create();
		buddynext_service( 'blocks' )->block( $viewer, $blocked );
		update_user_meta( $held, 'bn_pending_approval', '1' );
		wp_set_current_user( $viewer );
		wp_cache_flush();

		$service = new ExploreService();
		$seen    = array();
		$cursor  = null;
		$pages   = 0;
		do {
			$deck   = $service->deck( 'members', $cursor, 2 );
			$seen   = array_merge( $seen, $this->ids( $deck ) );
			$cursor = $deck['next_cursor'];
		} while ( null !== $cursor && ++$pages < 50 );

		$this->assertNotContains( $blocked, $seen, 'a blocked member is listed' );
		$this->assertNotContains( $held, $seen, 'a held member is listed' );
		$this->assertNotContains( $viewer, $seen, 'the viewer is listed' );
		$this->assertSame( array_values( array_unique( $seen ) ), $seen, 'a member repeats across pages' );
		$sorted = $seen;
		rsort( $sorted );
		$this->assertSame( $sorted, $seen, 'pages are not in descending ID order' );
		$this->assertSame( array( $d, $c, $b, $a ), array_values( array_intersect( $seen, array( $a, $b, $c, $d ) ) ), 'a member fell into a gap between pages' );
	}
}
