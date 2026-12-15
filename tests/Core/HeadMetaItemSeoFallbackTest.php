<?php
/**
 * An item with no description or image of its own (a hashtag page) under an SEO plugin.
 *
 * The description falls back to the community description, as on a page with no SEO plugin. The image is the
 * SEO plugin's business: BuddyNext hands over an item's own image only, never the site image, and reads none
 * of the plugin's settings to decide.
 *
 * @package BuddyNext\Tests\Core
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Core;

use BuddyNext\Core\HeadMeta;

/**
 * @covers \BuddyNext\Core\HeadMeta::emit
 * @covers \BuddyNext\Core\HeadMeta::site_description
 */
class HeadMetaItemSeoFallbackTest extends \WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		HeadMeta::reset();
		update_option( 'buddynext_description', 'A community for weekend hikers.' );
		add_filter( 'buddynext_seo_plugin_active', '__return_true' );
		add_filter( 'buddynext_head_meta_image', static fn(): string => 'https://example.org/site-icon.png' );
	}

	public function tear_down(): void {
		HeadMeta::reset();
		delete_option( 'buddynext_description' );
		parent::tear_down();
	}

	private function emit_hashtag(): void {
		HeadMeta::emit(
			array(
				'url'   => home_url( '/activity/hashtag/hiking/' ),
				'title' => '#hiking',
				'item'  => true,
			)
		);
	}

	public function test_an_item_with_no_description_hands_over_the_community_description(): void {
		$this->emit_hashtag();
		foreach ( array( 'wpseo_metadesc', 'rank_math/frontend/description', 'aioseo_description', 'seopress_titles_desc' ) as $hook ) {
			$this->assertSame( 'A community for weekend hikers.', apply_filters( $hook, '' ), $hook );
		}
	}

	public function test_an_item_with_no_image_leaves_the_seo_plugins_image_alone(): void {
		$this->emit_hashtag();

		$this->assertFalse( has_filter( 'wpseo_add_opengraph_images' ), 'Yoast was handed an image.' );
		$this->assertFalse( has_action( 'rank_math/opengraph/facebook/add_images' ), 'Rank Math was handed an image.' );
		$this->assertSame( 'hub.jpg', apply_filters( 'seopress_social_og_thumb', 'hub.jpg' ) );
		$og = (array) apply_filters( 'aioseo_facebook_tags', array( 'og:image' => 'hub.jpg' ) );
		$this->assertSame( 'hub.jpg', $og['og:image'] );
	}
}
