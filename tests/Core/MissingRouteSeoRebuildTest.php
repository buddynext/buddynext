<?php
/**
 * A route found missing after the SEO plugin set up the request as its hub page tells that plugin so.
 *
 * An SEO plugin decides at `wp` which page it is describing, before BuddyNext has routed. A missing profile
 * (a real 404) and BuddyNext's own not-found page in the community layout (a soft 404) hand it, through its
 * documented filters, the title "Page not found" and no canonical. The 404 status keeps them out of search
 * engines, so no robots rule is added.
 *
 * @package BuddyNext\Tests\Core
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Core;

use BuddyNext\Core\HeadMeta;
use BuddyNext\Core\PageRouter;

/**
 * @covers \BuddyNext\Core\HeadMeta::emit_not_found
 * @covers \BuddyNext\Core\PageRouter::dispatch_hub_template
 */
class MissingRouteSeoRebuildTest extends \WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		HeadMeta::reset();
		global $wp_rewrite;
		$wp_rewrite->set_permalink_structure( '/%postname%/' );
		( new PageRouter() )->register_rewrites();
		flush_rewrite_rules();
		add_filter( 'buddynext_seo_plugin_active', '__return_true' );
	}

	public function tear_down(): void {
		global $wp_rewrite;
		$wp_rewrite->set_permalink_structure( '' );
		HeadMeta::reset();
		parent::tear_down();
	}

	/**
	 * Assert every supported SEO plugin was told "Page not found", no canonical and no robots rule.
	 *
	 * @return void
	 */
	private function assert_seo_plugins_told_not_found(): void {
		foreach ( array( 'wpseo_canonical', 'wpseo_opengraph_url', 'rank_math/frontend/canonical', 'aioseo_canonical_url', 'seopress_titles_canonical', 'seopress_social_og_url' ) as $hook ) {
			$this->assertSame( '', apply_filters( $hook, home_url( '/members/' ) ), $hook );
		}
		foreach ( array( 'wpseo_title', 'rank_math/frontend/title', 'aioseo_title', 'seopress_titles_title' ) as $hook ) {
			$this->assertStringStartsWith( 'Page not found', (string) apply_filters( $hook, 'Members' ), $hook );
		}
		foreach ( array( 'wpseo_opengraph_title', 'wpseo_twitter_title', 'rank_math/opengraph/facebook/og_title', 'rank_math/opengraph/twitter/twitter_title' ) as $hook ) {
			$this->assertSame( 'Page not found', apply_filters( $hook, 'Members' ), $hook );
		}
		$og = (array) apply_filters( 'aioseo_facebook_tags', array( 'og:url' => home_url( '/members/' ) ) );
		$this->assertSame( '', $og['og:url'] );

		$this->assertSame( 'index, follow', apply_filters( 'wpseo_robots', 'index, follow' ) );
		$this->assertSame( 'index', apply_filters( 'rank_math/frontend/robots', array( 'index' => 'index' ) )['index'] );
		$this->assertArrayNotHasKey( 'noindex', (array) apply_filters( 'wp_robots', array() ) );
	}

	public function test_a_missing_profile_tells_the_seo_plugin_it_is_not_found(): void {
		$this->go_to( home_url( '/members/no-such-user-qa/' ) );
		$this->assertSame( 'people', (string) get_query_var( 'bn_hub' ) );

		( new PageRouter() )->dispatch_hub_template();

		$this->assertTrue( is_404() );
		$this->assert_seo_plugins_told_not_found();
	}

	/**
	 * @dataProvider soft_404_urls
	 *
	 * @param string $path Address.
	 * @return void
	 */
	public function test_a_soft_404_tells_the_seo_plugin_it_is_not_found( string $path ): void {
		$this->go_to( home_url( $path ) );

		ob_start();
		( new PageRouter() )->dispatch_hub_template();
		ob_end_clean();

		$this->assert_seo_plugins_told_not_found();
	}

	/**
	 * @return array<string,array{0:string}>
	 */
	public static function soft_404_urls(): array {
		return array(
			'past the last page' => array( '/members/page/999/' ),
			'missing post'       => array( '/p/999999999/' ),
		);
	}

	/**
	 * Without an SEO plugin the tab reads "Page not found", without a page number, and core prints no canonical.
	 *
	 * @return void
	 */
	public function test_without_an_seo_plugin_the_title_says_not_found(): void {
		remove_filter( 'buddynext_seo_plugin_active', '__return_true' );
		$this->go_to( home_url( '/members/page/999/' ) );

		ob_start();
		( new PageRouter() )->dispatch_hub_template();
		ob_end_clean();

		$parts = (array) apply_filters( 'document_title_parts', array( 'title' => 'Members', 'page' => 'Page 999' ) );
		$this->assertSame( 'Page not found', $parts['title'] );
		$this->assertArrayNotHasKey( 'page', $parts );
		$this->assertFalse( has_action( 'wp_head', 'rel_canonical' ) );
	}
}
