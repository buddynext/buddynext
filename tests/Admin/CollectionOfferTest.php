<?php
/**
 * The Wbcom Collection offer stops its sale by itself, and one screen never sells two things.
 *
 * @package BuddyNext\Tests
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Admin;

use BuddyNext\Admin\CollectionOffer;
use WP_UnitTestCase;

/**
 * Covers CollectionOffer.
 */
class CollectionOfferTest extends WP_UnitTestCase {

	/**
	 * The code and the sale line leave one second after the sale ends; the card stays.
	 *
	 * @return void
	 */
	public function test_the_sale_ends_by_itself_and_the_card_stays(): void {
		$last = (int) strtotime( '2027-01-12T18:29:59Z' );

		$during = get_echo( array( CollectionOffer::class, 'render_card' ), array( $last ) );
		$this->assertStringContainsString( '25% off', $during );
		$this->assertStringContainsString( 'XMASSALE', $during );

		$after = get_echo( array( CollectionOffer::class, 'render_card' ), array( $last + 1 ) );
		$this->assertStringNotContainsString( '25% off', $after );
		$this->assertStringNotContainsString( 'XMASSALE', $after );
		$this->assertStringNotContainsString( 'xmas-2026', $after );
		$this->assertStringContainsString( 'downloads/wbcom-collection/', $after );
		$this->assertSame( '', get_echo( array( CollectionOffer::class, 'render_pro_sale_line' ), array( $last + 1 ) ) );
	}

	/**
	 * The Upgrade page line sells Pro only: it never names or links the Collection.
	 *
	 * @return void
	 */
	public function test_the_upgrade_page_line_never_sells_the_collection(): void {
		$line = get_echo( array( CollectionOffer::class, 'render_pro_sale_line' ), array( (int) strtotime( '2027-01-01T00:00:00Z' ) ) );
		$this->assertStringContainsString( '25% off Pro', $line );
		$this->assertStringNotContainsStringIgnoringCase( 'collection', $line );
	}
}
