<?php
/**
 * The Members admin list prints each row's cells in the same order as its headers.
 *
 * The cells carried the right data-colname but sat in a different order from the
 * thead, so on desktop the Member type column showed community roles and the
 * Community role column showed member types (the stacked mobile view, which reads
 * data-colname, looked right and hid the bug).
 *
 * @package BuddyNext\Tests\Admin
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Admin;

use BuddyNext\Admin\Members;
use BuddyNext\Core\Installer;

/**
 * @covers \BuddyNext\Admin\Members::render_content
 */
class MembersColumnOrderTest extends \WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		Installer::run();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$types = buddynext_service( 'member_types' );
		$type  = $types->create( array( 'slug' => 'qa-col', 'name' => 'QA Column Type' ) );
		$types->assign_type( self::factory()->user->create( array( 'display_name' => 'Column Person' ) ), (int) $type );
	}

	public function test_every_row_cell_sits_under_its_own_header(): void {
		$_GET['page'] = 'buddynext-members';
		ob_start();
		$render = new \ReflectionMethod( Members::class, 'render_content' );
		$render->invoke( new Members() );
		$html = (string) ob_get_clean();
		unset( $_GET['page'] );

		$doc = new \DOMDocument();
		libxml_use_internal_errors( true );
		$doc->loadHTML( '<?xml encoding="utf-8"?>' . $html );
		libxml_clear_errors();
		$xpath = new \DOMXPath( $doc );

		$headers = array();
		foreach ( $xpath->query( '//table//thead/tr/th[not(contains(@class,"check-column"))]' ) as $th ) {
			$headers[] = trim( $th->textContent );
		}
		$cells = array();
		foreach ( $xpath->query( '(//table//tbody/tr[td[@data-colname]])[1]/td[@data-colname]' ) as $td ) {
			$cells[] = $td->getAttribute( 'data-colname' );
		}

		$this->assertContains( 'Member type', $headers );
		$this->assertContains( 'Community role', $headers );
		// Compare the shared columns in order: the header row may carry a column the
		// row prints without data-colname (the name cell), so match on the labels both have.
		$shared = array_values( array_intersect( $headers, $cells ) );
		$this->assertSame( $shared, array_values( array_intersect( $cells, $headers ) ) );
	}
	/**
	 * Where Member type and Community role step aside to fit a laptop-width card, the
	 * name's muted sub-line still names a non-default community role.
	 *
	 * @return void
	 */
	public function test_sub_line_names_a_non_default_community_role(): void {
		$mod = self::factory()->user->create( array( 'display_name' => 'Sub Moderator' ) );
		buddynext_service( 'roles' )->set_role( $mod, 'moderator' );

		$_GET['page'] = 'buddynext-members';
		ob_start();
		( new \ReflectionMethod( Members::class, 'render_content' ) )->invoke( new Members() );
		$html = (string) ob_get_clean();
		unset( $_GET['page'] );

		$doc = new \DOMDocument();
		libxml_use_internal_errors( true );
		$doc->loadHTML( '<?xml encoding="utf-8"?>' . $html );
		libxml_clear_errors();
		$xpath = new \DOMXPath( $doc );
		$sub   = static fn( string $name ): string => trim( (string) $xpath->query( '//tr[.//div[@class="bn-member-name" and normalize-space()="' . $name . '"]]//*[contains(@class,"bn-member-sub")]' )->item( 0 )?->textContent );

		$this->assertStringContainsString( 'Community role: Moderator', $sub( 'Sub Moderator' ) );
		$this->assertStringNotContainsString( 'Community role', $sub( 'Column Person' ), 'The default role adds no line.' );
	}
}
