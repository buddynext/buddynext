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
}
