<?php
/**
 * The seam that lets a partner narrow its own search rows to what the viewer may open.
 *
 * `buddynext_search_viewable_ids` is called once per type per page, narrows only, and what it drops leaves
 * `total` as well, so a count never reveals a hidden row.
 *
 * @package BuddyNext\Tests\Search
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Search;

use BuddyNext\Core\Installer;
use BuddyNext\Search\SearchService;

/**
 * @covers \BuddyNext\Search\SearchService::search
 */
class SearchViewableIdsFilterTest extends \WP_UnitTestCase {

	private SearchService $search;

	public function set_up(): void {
		parent::set_up();
		Installer::run();
		$this->search = new SearchService();
		$author       = self::factory()->user->create();
		$this->search->index( 'gizmo', 9101, 'Zorblax open gizmo', 'body', $author, 'public' );
		$this->search->index( 'gizmo', 9102, 'Zorblax shut gizmo', 'body', $author, 'public' );
	}

	/**
	 * @return int[]
	 */
	private function ids( array $result ): array {
		return array_map( 'intval', array_column( $result['items'], 'object_id' ) );
	}

	public function test_with_nobody_listening_results_are_unchanged(): void {
		$result = $this->search->search( 'Zorblax', 'gizmo', 20, 1, 0 );
		$this->assertEqualsCanonicalizing( array( 9101, 9102 ), $this->ids( $result ) );
		$this->assertSame( 2, $result['total'] );
	}

	public function test_the_owner_narrows_a_page_and_the_total_follows(): void {
		$calls = array();
		add_filter(
			'buddynext_search_viewable_ids',
			static function ( $viewable, $type, $ids ) use ( &$calls ) {
				$calls[] = array( $type, $ids );
				return 'gizmo' === $type ? array( 9101 ) : $viewable;
			},
			10,
			3
		);

		$result = $this->search->search( 'Zorblax', 'gizmo', 20, 1, 0 );

		$this->assertSame( array( 9101 ), $this->ids( $result ) );
		$this->assertSame( 1, $result['total'], 'A dropped row is not counted.' );
		$this->assertCount( 1, $calls, 'One call per type per page, not one per row.' );
	}

	public function test_null_means_no_opinion_and_the_seam_cannot_add_rows(): void {
		add_filter( 'buddynext_search_viewable_ids', static fn() => null );
		$this->assertCount( 2, $this->ids( $this->search->search( 'Zorblax', 'gizmo', 20, 1, 0 ) ) );

		remove_all_filters( 'buddynext_search_viewable_ids' );
		add_filter( 'buddynext_search_viewable_ids', static fn() => array( 9101, 424242 ) );
		$this->assertSame( array( 9101 ), $this->ids( $this->search->search( 'Zorblax', 'gizmo', 20, 1, 0 ) ), 'An id the page never held is ignored.' );
	}

	/**
	 * A gone object must leave the index even when its owner also answers the viewable seam.
	 *
	 * The owner's viewable answer omits a deleted object, so if that gate ran first the row would be hidden
	 * but never reach the existence check that deindexes it.
	 */
	public function test_a_gone_object_is_deindexed_even_when_the_owner_answers_viewable(): void {
		\BuddyNext\Core\ObjectLabels::answer_for( 'gizmo', static fn( array $ids ): array => array_values( array_intersect( $ids, array( 9101 ) ) ) );
		\BuddyNext\Core\ObjectLabels::flush();
		add_filter( 'buddynext_search_viewable_ids', static fn( $v, $type ) => 'gizmo' === $type ? array( 9101 ) : $v, 10, 2 );

		$result = $this->search->search( 'Zorblax', 'gizmo', 20, 1, 0 );

		$this->assertSame( array( 9101 ), $this->ids( $result ) );
		$this->assertSame( 1, $result['total'] );
		$this->assertSame( 0, (int) $GLOBALS['wpdb']->get_var( $GLOBALS['wpdb']->prepare( "SELECT COUNT(*) FROM {$GLOBALS['wpdb']->prefix}bn_search_index WHERE object_type = %s AND object_id = %d", 'gizmo', 9102 ) ), 'The gone row is removed from the index.' );
	}

	public function tear_down(): void {
		\BuddyNext\Core\ObjectLabels::flush();
		parent::tear_down();
	}
}
