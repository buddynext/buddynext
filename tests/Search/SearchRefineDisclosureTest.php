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
	private function render( array $get ): string {
		wp_set_current_user( self::factory()->user->create() );
		$_GET = array_merge( array( 'q' => 'alice' ), $get );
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
}
