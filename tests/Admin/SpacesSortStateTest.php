<?php
/**
 * The wp-admin Spaces list keeps its sort across paging, search and the type
 * filter, and pages deterministically when sort values tie.
 *
 * @package BuddyNext\Tests\Admin
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Admin;

use BuddyNext\Admin\Spaces;
use BuddyNext\Spaces\SpaceService;

/**
 * @covers \BuddyNext\Admin\Spaces
 */
class SpacesSortStateTest extends \WP_UnitTestCase {

	private Spaces $spaces;
	private int $owner_id;

	public function set_up(): void {
		parent::set_up();
		$this->spaces   = new Spaces();
		$this->owner_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $this->owner_id );
	}

	public function tear_down(): void {
		unset( $_GET['orderby'], $_GET['type'], $_GET['s'], $_GET['paged'] );
		$_SERVER['REQUEST_URI'] = '';
		parent::tear_down();
	}

	/**
	 * Seed an open space with fixed activity and creation times.
	 *
	 * @param string      $name        Space name.
	 * @param string|null $last_active Activity time or null.
	 * @param string      $created     Creation time.
	 * @return int Space id.
	 */
	private function seed( string $name, ?string $last_active, string $created ): int {
		global $wpdb;
		$id = (int) ( new SpaceService() )->create(
			$this->owner_id,
			array(
				'name' => $name,
				'slug' => sanitize_title( $name ),
				'type' => 'open',
			)
		);
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update(
			$wpdb->prefix . 'bn_spaces',
			array(
				'last_active_at' => $last_active,
				'created_at'     => $created,
			),
			array( 'id' => $id )
		);
		return $id;
	}

	/**
	 * Render the list screen for the current $_GET.
	 *
	 * @return string
	 */
	private function render(): string {
		$method = new \ReflectionMethod( Spaces::class, 'render_content' );
		$method->setAccessible( true );
		ob_start();
		$method->invoke( $this->spaces );
		return (string) ob_get_clean();
	}

	public function test_tied_sort_values_page_by_id_in_the_sort_direction(): void {
		$ids = array();
		for ( $i = 1; $i <= 3; $i++ ) {
			$ids[] = $this->seed( "Tie {$i}", '2026-09-01 10:00:00', '2026-01-01 00:00:00' );
		}
		rsort( $ids );

		foreach ( array( '', 'open' ) as $type ) {
			$paged = array();
			for ( $page = 1; $page <= 3; $page++ ) {
				$data = $this->spaces->list_spaces(
					array(
						'orderby'  => 'last_active_at',
						'type'     => $type,
						'per_page' => 1,
						'page'     => $page,
					)
				);
				$paged[] = (int) $data['spaces'][0]['id'];
			}
			$this->assertSame( $ids, $paged, "type='{$type}': ties must page id DESC with no skip or repeat" );
		}
	}

	public function test_sort_survives_type_links_search_form_and_pagination(): void {
		for ( $i = 1; $i <= 21; $i++ ) {
			$this->seed( "Sorted {$i}", '2026-09-' . str_pad( (string) $i, 2, '0', STR_PAD_LEFT ) . ' 10:00:00', '2026-01-01 00:00:00' );
		}
		$_GET['orderby'] = 'last_active_at';
		$_GET['type']    = 'open';

		$html = $this->render();

		$this->assertMatchesRegularExpression( '/<input type="hidden" name="orderby" value="last_active_at">/', $html, 'search form keeps the sort' );
		foreach ( array( 'private', 'secret', 'featured' ) as $type ) {
			$this->assertMatchesRegularExpression( '/href="[^"]*type=' . $type . '[^"]*orderby=last_active_at|href="[^"]*orderby=last_active_at[^"]*type=' . $type . '/', $html, "{$type} link keeps the sort" );
		}
		$this->assertMatchesRegularExpression( '/href="[^"]*paged=2[^"]*"/', $html, 'pagination renders' );
		preg_match( '/href="([^"]*paged=2[^"]*)"/', $html, $m );
		$this->assertStringContainsString( 'orderby=last_active_at', $m[1], 'pagination keeps the sort' );
	}

	public function test_column_header_sort_goes_to_page_one_and_keeps_the_filter(): void {
		$this->seed( 'Header', '2026-09-01 10:00:00', '2026-01-01 00:00:00' );
		$_GET['orderby']        = 'last_active_at';
		$_GET['type']           = 'open';
		$_GET['paged']          = '2';
		$_SERVER['REQUEST_URI'] = '/wp-admin/admin.php?page=buddynext-spaces&type=open&orderby=last_active_at&paged=2';

		$html = $this->render();

		preg_match_all( '/<a href="([^"]*)" class="bn-th-sort/', $html, $m );
		$this->assertCount( 2, $m[1], 'Last activity and Created headers' );
		foreach ( $m[1] as $href ) {
			$href = html_entity_decode( $href );
			$this->assertStringNotContainsString( 'paged=', $href, 'changing the sort starts at page 1' );
			$this->assertStringContainsString( 'page=buddynext-spaces', $href );
			$this->assertStringContainsString( 'type=open', $href, 'the type filter is kept' );
		}
		$this->assertStringContainsString( 'orderby=last_active_at', html_entity_decode( $m[1][0] ) );
		$this->assertStringContainsString( 'orderby=created_at', html_entity_decode( $m[1][1] ) );
	}

	public function test_default_sort_adds_no_orderby_to_links(): void {
		$this->seed( 'Plain', null, '2026-01-01 00:00:00' );
		$html = $this->render();
		$this->assertStringNotContainsString( 'name="orderby"', $html );
	}
}
