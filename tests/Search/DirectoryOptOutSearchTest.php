<?php
/**
 * A member who turned off "Show me in the member directory" is not found by member search either.
 *
 * Owner decision: every member list and search uses the directory's one listing rule
 * (MemberDirectoryService::exclusion_clauses()). They were already off the directory,
 * @mention and the DM picker, but /activity/search and the search suggestions still
 * listed them. Their profile still opens by direct link and their posts are still found.
 *
 * @package BuddyNext\Tests\Search
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Search;

use BuddyNext\Profile\MemberDirectoryService;
use BuddyNext\Search\SearchService;

/**
 * Directory opt-out across member search surfaces.
 *
 * @covers \BuddyNext\Search\SearchService::search
 * @covers \BuddyNext\Profile\MemberDirectoryService::listable_ids
 */
class DirectoryOptOutSearchTest extends \WP_UnitTestCase {

	/**
	 * Member who opted out.
	 *
	 * @var int
	 */
	private int $hidden;

	/**
	 * Member who did not.
	 *
	 * @var int
	 */
	private int $listed;

	/**
	 * Two indexed members, one opted out of the directory.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->hidden = (int) $this->factory->user->create( array( 'user_login' => 'zorbhidden', 'display_name' => 'Zorb Hidden' ) );
		$this->listed = (int) $this->factory->user->create( array( 'user_login' => 'zorblisted', 'display_name' => 'Zorb Listed' ) );
		update_user_meta( $this->hidden, 'bn_privacy_show_in_directory', '0' );
		do_action( 'buddynext_index_user', $this->hidden );
		do_action( 'buddynext_index_user', $this->listed );
		wp_cache_flush();
	}

	/**
	 * Member ids a search for "zorb" returns.
	 *
	 * @param int $viewer Viewer.
	 * @return int[]
	 */
	private function found( int $viewer ): array {
		$items = ( new SearchService() )->search( 'zorb', 'user', 20, 1, $viewer )['items'] ?? array();
		return array_map( 'intval', array_column( (array) $items, 'object_id' ) );
	}

	/**
	 * Search (the /activity/search page and REST /search) leaves the opted-out member out.
	 *
	 * @return void
	 */
	public function test_member_search_leaves_out_a_directory_opt_out(): void {
		$viewer = (int) $this->factory->user->create();

		foreach ( array( 0, $viewer ) as $who ) {
			$found = $this->found( $who );
			$this->assertContains( $this->listed, $found, 'precondition: the listed member is found' );
			$this->assertNotContains( $this->hidden, $found, 'A member hidden from the directory was found by member search.' );
		}
	}

	/**
	 * The id-list form of the same rule (widgets, cached pools).
	 *
	 * @return void
	 */
	public function test_listable_ids_applies_the_same_rule(): void {
		$this->assertSame( array( $this->listed ), MemberDirectoryService::listable_ids( array( $this->hidden, $this->listed ), 0 ) );
	}

	/**
	 * The directory itself agrees.
	 *
	 * @return void
	 */
	public function test_the_directory_agrees(): void {
		$ids = array_map( 'intval', array_column( ( new MemberDirectoryService() )->list_members( 0, null, 50, array( 'search' => 'zorb' ) )['items'] ?? array(), 'user_id' ) );
		$this->assertContains( $this->listed, $ids );
		$this->assertNotContains( $this->hidden, $ids );
	}
}
