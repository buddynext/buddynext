<?php
/**
 * The search page folds its filters behind a "Refine" disclosure on phones.
 *
 * @package BuddyNext\Tests
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Search;

/**
 * On a phone the Date and Sort cards stacked above the results and pushed the
 * first one two screens down. The aside now sits in one native <details>
 * (.bn-refine) whose label carries the number of filters applied, computed on
 * the server so it is right with no JavaScript.
 */
class SearchRefineDisclosureTest extends \WP_UnitTestCase {

	/**
	 * Render the search page for a query string.
	 *
	 * @param array<string,string> $get Query args.
	 * @return string
	 */
	private function render( array $get, string $q = 'alice' ): string {
		// A member to find, so the page has results and its filters to refine them.
		if ( ! get_user_by( 'login', 'alice_refine' ) ) {
			self::factory()->user->create( array( 'user_login' => 'alice_refine', 'display_name' => 'Alice Refine' ) );
		}
		wp_set_current_user( self::factory()->user->create() );
		$_GET = array_merge( array( 'q' => $q ), $get );
		ob_start();
		buddynext_get_template( 'search/results.php' );
		$html = (string) ob_get_clean();
		$_GET = array();
		return $html;
	}

	/**
	 * The label text of the toggle.
	 *
	 * @param string $html Rendered page.
	 * @return string
	 */
	private function label( string $html ): string {
		$this->assertStringContainsString( '<details class="bn-refine">', $html );
		$this->assertMatchesRegularExpression( '#<summary class="bn-refine__toggle">\s*<span class="bn-refine__label">\s*([^<]*?)\s*</span>#', $html );
		preg_match( '#<span class="bn-refine__label">\s*([^<]*?)\s*</span>#', $html, $m );
		return $m[1];
	}

	public function test_no_filters_reads_plain_refine(): void {
		$this->assertSame( 'Refine', $this->label( $this->render( array() ) ) );
	}

	public function test_one_filter_is_counted(): void {
		$this->assertStringContainsString( 'Refine · 1 active', $this->label( $this->render( array( 'sort' => 'recent' ) ) ) );
	}

	public function test_two_filters_are_counted_and_panel_holds_the_controls(): void {
		$html = $this->render( array( 'sort' => 'recent', 'date' => 'week' ) );
		$this->assertStringContainsString( 'Refine · 2 active', $this->label( $html ) );
		$this->assertMatchesRegularExpression( '#<div class="bn-refine__panel">.*name="bn_date_filter".*name="bn_sort_filter"#s', $html );
	}

	public function test_nothing_found_says_so_once_and_offers_only_what_can_help(): void {
		$html = $this->render( array(), 'zzqqnomatch' );
		$this->assertSame( 1, substr_count( $html, 'Nothing found for' ), 'One empty state.' );
		$this->assertStringNotContainsString( 'No results for', $html, 'The hero does not repeat it.' );
		$this->assertStringContainsString( 'Check the spelling', $html );
		$this->assertStringNotContainsString( 'Search the entire community', $html );
		$this->assertStringNotContainsString( 'Clear filters', $html );
		$this->assertStringNotContainsString( 'bn-search-aside', $html, 'No filters to refine an empty list.' );

		$filtered = $this->render( array( 'date' => 'week' ), 'zzqqnomatch' );
		$this->assertStringContainsString( 'Clear filters', $filtered );
		$this->assertStringContainsString( 'bn-search-aside', $filtered, 'The filter that emptied the list stays to undo.' );
		$this->assertMatchesRegularExpression( '#href="[^"]*search/\?q=zzqqnomatch"#', $filtered, 'Clearing keeps the query.' );
	}

	public function test_an_empty_tab_says_so_while_other_tabs_have_matches(): void {
		$html = $this->render( array( 'type' => 'posts' ), 'alice' );
		$this->assertSame( 1, substr_count( $html, 'Nothing found for' ), 'The empty tab is not a blank area.' );
		$this->assertStringContainsString( 'other tabs have matches', $html );
		$this->assertMatchesRegularExpression( '#href="[^"]*search/\?q=alice"[^>]*>\s*See all results#', $html );
		$this->assertStringNotContainsString( 'bn-search-aside', $html, 'No filters for an empty tab.' );

		$filtered = $this->render( array( 'type' => 'posts', 'date' => 'week' ), 'alice' );
		$this->assertStringContainsString( 'Clear filters', $filtered );
		$this->assertStringNotContainsString( 'See all results', $filtered );
		$this->assertMatchesRegularExpression( '#href="[^"]*search/\?q=alice&(amp;|\#038;)type=posts"#', $filtered, 'Clearing stays on the tab.' );
	}
}
