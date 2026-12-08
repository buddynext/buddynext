<?php
/**
 * The profile header names each field it shows.
 *
 * A header item is an icon and a value. When two items share an icon (two location
 * fields both get the pin) a visitor cannot tell "Where from" from "Location", so
 * those items print their field label. Every item carries the label as a tooltip and
 * for screen readers either way.
 *
 * @package BuddyNext\Tests\Profile
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Profile;

use WP_UnitTestCase;

/**
 * @coversNothing
 */
class HeroMetaLabelTest extends WP_UnitTestCase {

	/**
	 * Render the hero meta row for the given items.
	 *
	 * @param array<int,array<string,string>> $items Hero meta items.
	 * @return string The .bn-pf-meta markup.
	 */
	private function meta_row( array $items ): string {
		$uid = self::factory()->user->create();
		ob_start();
		buddynext_get_template(
			'parts/profile-hero.php',
			array(
				'profile_user_id' => $uid,
				'viewer_id'       => 0,
				'display_name'    => 'Hero Test',
				'username'        => 'herotest',
				'hero_meta'       => $items,
				'joined'          => 'Jul 2026',
			)
		);
		$html  = (string) ob_get_clean();
		$start = strpos( $html, 'class="bn-pf-meta"' );
		$this->assertNotFalse( $start );
		return substr( $html, $start, (int) strpos( $html, '</div>', $start ) - $start );
	}

	public function test_items_sharing_an_icon_show_their_label(): void {
		$row = $this->meta_row(
			array(
				array( 'key' => 'location', 'label' => 'Location', 'type' => 'text', 'value' => 'Bristol, UK' ),
				array( 'key' => 'where_from', 'label' => 'Where from', 'type' => 'location', 'value' => 'Lisbon, Portugal' ),
				array( 'key' => 'website', 'label' => 'Website', 'type' => 'url', 'value' => 'https://example.com' ),
			)
		);

		$this->assertMatchesRegularExpression( '#<span class="bn-pf-meta__label">\s*Location:\s*</span>#', $row );
		$this->assertMatchesRegularExpression( '#<span class="bn-pf-meta__label">\s*Where from:\s*</span>#', $row );
		// The website's link icon is its own, so its label stays out of sight.
		$this->assertDoesNotMatchRegularExpression( '#bn-pf-meta__label">\s*Website#', $row );
		$this->assertMatchesRegularExpression( '#<span class="screen-reader-text">\s*Website:\s*</span>#', $row );
	}

	public function test_every_item_carries_its_label_as_a_tooltip(): void {
		$row = $this->meta_row(
			array(
				array( 'key' => 'location', 'label' => 'Location', 'type' => 'text', 'value' => 'Bristol, UK' ),
				array( 'key' => 'website', 'label' => 'Website', 'type' => 'url', 'value' => 'https://example.com' ),
			)
		);

		$this->assertStringContainsString( 'title="Location"', $row );
		$this->assertStringContainsString( 'title="Website"', $row );
		$this->assertStringNotContainsString( 'bn-pf-meta__label', $row, 'No two items share an icon, so no visible label.' );
	}

	public function test_a_field_with_no_label_renders_no_empty_label(): void {
		$row = $this->meta_row(
			array(
				array( 'key' => 'a', 'label' => '', 'type' => 'text', 'value' => 'One' ),
				array( 'key' => 'b', 'label' => 'Second', 'type' => 'text', 'value' => 'Two' ),
			)
		);

		$this->assertStringNotContainsString( 'title=""', $row );
		$this->assertDoesNotMatchRegularExpression( '#bn-pf-meta__label">\s*</span>#', $row );
		$this->assertMatchesRegularExpression( '#bn-pf-meta__label">\s*Second:\s*</span>#', $row );
	}
}
