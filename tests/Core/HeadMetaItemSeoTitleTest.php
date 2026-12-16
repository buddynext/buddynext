<?php
/**
 * An item route (profile, space, post) shares its hub page's id, so an SEO plugin would title every item
 * with that page's name. The item's own title goes to the SEO plugin; a hub root keeps theirs.
 *
 * @package BuddyNext\Tests\Core
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Core;

use BuddyNext\Core\HeadMeta;

/**
 * @covers \BuddyNext\Core\HeadMeta::emit
 */
class HeadMetaItemSeoTitleTest extends \WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		HeadMeta::reset();
		remove_all_filters( 'wpseo_title' );
		remove_all_filters( 'rank_math/frontend/title' );
		add_action( 'wp_head', 'wp_shortlink_wp_head', 10, 0 );
		add_filter( 'buddynext_seo_plugin_active', '__return_true' );
	}

	public function tear_down(): void {
		HeadMeta::reset();
		remove_all_filters( 'wpseo_title' );
		remove_all_filters( 'rank_math/frontend/title' );
		parent::tear_down();
	}

	public function test_an_item_gives_the_seo_plugin_its_own_title_and_drops_the_hub_shortlink(): void {
		HeadMeta::emit(
			array(
				'url'   => home_url( '/members/amina/' ),
				'title' => 'Amina Diallo',
				'item'  => true,
			)
		);
		$yoast = (string) apply_filters( 'wpseo_title', 'Members - Hub' );
		$this->assertStringStartsWith( 'Amina Diallo ', $yoast );
		$this->assertStringContainsString( buddynext_site_name(), $yoast );
		$this->assertSame( $yoast, apply_filters( 'rank_math/frontend/title', 'Members - Hub' ) );
		$this->assertFalse( has_action( 'wp_head', 'wp_shortlink_wp_head' ) );
	}

	public function test_a_hub_root_keeps_the_seo_plugins_title(): void {
		HeadMeta::emit(
			array(
				'url'   => home_url( '/members/' ),
				'title' => 'Members',
			)
		);
		$this->assertSame( 'Members - Hub', apply_filters( 'wpseo_title', 'Members - Hub' ) );
		$this->assertSame( 10, has_action( 'wp_head', 'wp_shortlink_wp_head' ) );
	}
}
