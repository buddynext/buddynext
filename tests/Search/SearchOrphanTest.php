<?php
/**
 * Search never shows a row whose content is gone.
 *
 * A topic, job, listing or event deleted past its owner's delete hook (direct SQL,
 * a cleanup script) leaves its bn_search_index row behind. Search asks the type's
 * owner whether the object exists (ObjectLabels / buddynext_object_exists) and drops
 * and deindexes a row only on a definite "gone". "Cannot tell" keeps the row.
 *
 * @package BuddyNext\Tests\Search
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Search;

use BuddyNext\Bridges\JetonomyBridge;
use BuddyNext\Core\Installer;
use BuddyNext\Core\ObjectLabels;
use BuddyNext\Search\SearchIndexRepairCommand;
use BuddyNext\Search\SearchService;

/**
 * @covers \BuddyNext\Search\SearchService::search
 * @covers \BuddyNext\Search\SearchIndexRepairCommand
 * @covers \BuddyNext\Bridges\JetonomyBridge::existing_discussion_ids
 * @covers \BuddyNext\Core\ObjectLabels::answer_for
 */
class SearchOrphanTest extends \WP_UnitTestCase {

	private SearchService $search;
	private int $author;

	public function set_up(): void {
		parent::set_up();
		Installer::run();
		ObjectLabels::flush();
		$this->create_jt_posts();
		( new JetonomyBridge() )->init();
		$this->search = new SearchService();
		$this->author = self::factory()->user->create();
	}

	public function tear_down(): void {
		global $wpdb;
		$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}jt_posts" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
		ObjectLabels::flush();
		parent::tear_down();
	}

	private function create_jt_posts(): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
		$wpdb->query( "CREATE TABLE IF NOT EXISTS {$wpdb->prefix}jt_posts ( id BIGINT UNSIGNED NOT NULL, title TEXT NULL, PRIMARY KEY (id) ) DEFAULT CHARSET=utf8mb4" );
	}

	private function topic( int $id, string $title ): void {
		global $wpdb;
		$wpdb->insert( $wpdb->prefix . 'jt_posts', array( 'id' => $id, 'title' => $title ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$this->search->index( 'discussion', $id, $title, $title . ' body', $this->author, 'public', 0 );
	}

	private function drop_topic_row( int $id ): void {
		global $wpdb;
		$wpdb->delete( $wpdb->prefix . 'jt_posts', array( 'id' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
	}

	private function index_row_exists( string $type, int $id ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}bn_search_index WHERE object_type = %s AND object_id = %d", $type, $id ) );
	}

	private function found_ids( string $query, string $type = '' ): array {
		return array_map( 'intval', array_column( $this->search->search( $query, $type, 20, 1, 0 )['items'], 'object_id' ) );
	}

	/**
	 * The card's case: a topic deleted straight from jt_posts is not found, and its row goes.
	 */
	public function test_topic_deleted_out_of_band_is_dropped_and_deindexed(): void {
		$this->topic( 8801, 'Quokkaplume orphan topic' );
		$this->topic( 8802, 'Quokkaplume live topic' );
		$this->assertSame( array( 8801, 8802 ), array_values( array_intersect( array( 8801, 8802 ), $this->found_ids( 'Quokkaplume' ) ) ) );

		$this->drop_topic_row( 8801 );
		ObjectLabels::flush();

		$result = $this->search->search( 'Quokkaplume', 'discussion', 20, 1, 0 );
		$ids    = array_map( 'intval', array_column( $result['items'], 'object_id' ) );
		$this->assertSame( 1, $result['total'], 'The removed row leaves the total on the same request.' );
		$this->assertNotContains( 8801, $ids, 'A topic whose jt_posts row is gone must not be a result.' );
		$this->assertContains( 8802, $ids, 'A live topic stays.' );
		$this->assertFalse( $this->index_row_exists( 'discussion', 8801 ), 'The read removes the orphan row.' );
		$this->assertTrue( $this->index_row_exists( 'discussion', 8802 ) );
	}

	/**
	 * The guard sits on search(), so grouped search and the typeahead are covered too.
	 */
	public function test_grouped_search_drops_the_orphan_too(): void {
		$this->topic( 8811, 'Wombatquill gone topic' );
		$this->drop_topic_row( 8811 );

		$groups = $this->search->grouped_search( 'Wombatquill', 0 );
		$ids    = array();
		foreach ( $groups['types'] as $group ) {
			$ids = array_merge( $ids, array_column( $group['results'], 'object_id' ) );
		}
		$this->assertNotContains( 8811, array_map( 'intval', $ids ) );
		$this->assertFalse( $this->index_row_exists( 'discussion', 8811 ) );
	}

	/**
	 * Jetonomy's table missing (uninstalled, or a failed read): "cannot tell", the row stays.
	 */
	public function test_table_absent_keeps_the_row(): void {
		$this->topic( 8821, 'Narwhalfig topic' );
		global $wpdb;
		// Another plugin's suite may have left a real jt_posts in the shared test database, so point the read elsewhere.
		add_filter( 'query', static fn( $sql ) => str_replace( "{$wpdb->prefix}jt_posts", "{$wpdb->prefix}jt_no_such_table", $sql ) );

		$this->assertNull( ObjectLabels::exists( 'discussion', 8821 ) );
		$this->assertContains( 8821, $this->found_ids( 'Narwhalfig' ) );
		$this->assertTrue( $this->index_row_exists( 'discussion', 8821 ), 'A missing table is not a delete.' );
	}

	/**
	 * Jetonomy switched off with its table present: no answerer, the row is hidden and kept.
	 */
	public function test_partner_off_hides_but_keeps_the_row(): void {
		$this->topic( 8831, 'Axolotlbrim topic' );
		$this->drop_topic_row( 8831 );
		remove_all_filters( 'buddynext_object_exists' );
		remove_all_actions( 'buddynext_object_exists_prime' );
		remove_all_filters( 'buddynext_discussion_card_url' );

		$this->assertContains( 'discussion', SearchService::orphaned_object_types() );
		$this->assertNotContains( 8831, $this->found_ids( 'Axolotlbrim' ) );
		$this->assertTrue( $this->index_row_exists( 'discussion', 8831 ), 'Plugin state is not a delete.' );
	}

	/**
	 * Query count does not grow with per_page: one existence read per type per page.
	 */
	public function test_query_count_is_constant_in_per_page(): void {
		for ( $i = 1; $i <= 40; $i++ ) {
			$this->topic( 9000 + $i, 'Pangolinmist topic ' . $i );
		}
		ObjectLabels::flush();

		global $wpdb;
		// Warm the per-request schema probes (FULLTEXT token size, index presence) so both runs compare like for like.
		$this->search->search( 'Pangolinmist', 'discussion', 5, 1, 0 );
		ObjectLabels::flush();
		$before = $wpdb->num_queries;
		$this->search->search( 'Pangolinmist', 'discussion', 5, 1, 0 );

		$small = $wpdb->num_queries - $before;

		ObjectLabels::flush();
		$before = $wpdb->num_queries;
		$this->search->search( 'Pangolinmist', 'discussion', 40, 1, 0 );

		$large = $wpdb->num_queries - $before;

		$this->assertSame( $small, $large, 'A page of 40 costs the same queries as a page of 5.' );
	}

	/**
	 * The repair command removes every orphan in keyset batches; dry run only counts.
	 */
	public function test_repair_command_removes_orphans_only(): void {
		global $wpdb;
		// The command walks the whole index, so rows another test committed (a DDL statement ends its
		// transaction) would be counted too. Start empty; the delete rolls back with this test.
		$wpdb->query( "DELETE FROM {$wpdb->prefix}bn_search_index" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->topic( 8841, 'Repair live' );
		$this->topic( 8842, 'Repair gone' );
		$this->drop_topic_row( 8842 );
		// An event row with no answerer (Eventonomy off) is never touched.
		$this->search->index( 'event', 8843, 'Repair event', 'x', $this->author, 'public', 0 );

		$dry = SearchIndexRepairCommand::run( '', true );
		$this->assertSame( 1, $dry['removed'] );
		$this->assertTrue( $this->index_row_exists( 'discussion', 8842 ), 'A dry run deletes nothing.' );

		$real = SearchIndexRepairCommand::run( 'discussion' );
		$this->assertSame( array( 'discussion' => 1 ), $real['by_type'] );
		$this->assertFalse( $this->index_row_exists( 'discussion', 8842 ) );
		$this->assertTrue( $this->index_row_exists( 'discussion', 8841 ) );
		$this->assertTrue( $this->index_row_exists( 'event', 8843 ) );
	}
}
