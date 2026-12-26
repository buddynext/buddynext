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
		$this->assertStringNotContainsString( 'January', $during, 'The card never prints the end date.' );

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

	/**
	 * The card names the Pro plugins this site has and shows only the others; with all of them it is gone.
	 *
	 * @return void
	 */
	public function test_the_card_fits_what_the_site_already_owns(): void {
		$some = get_echo( array( CollectionOffer::class, 'render_card' ), array( null, array( 'buddynext', 'jetonomy' ) ) );
		$this->assertStringContainsString( 'BuddyNext Pro and Jetonomy Pro', $some );
		$this->assertStringNotContainsString( 'companions/jetonomy.svg', $some );
		$this->assertStringContainsString( 'companions/learnomy.svg', $some );

		$all = array( 'buddynext', 'wpmediaverse', 'jetonomy', 'learnomy', 'eventonomy', 'wb-listora', 'wp-career-board' );
		$this->assertSame( '', get_echo( array( CollectionOffer::class, 'render_card' ), array( null, $all ) ) );
	}
}
