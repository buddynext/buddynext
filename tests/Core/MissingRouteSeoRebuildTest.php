<?php
/**
 * A missing profile is turned into a 404 after Rank Math built its head at `wp`; it must rebuild, or the
 * 404 page keeps the hub's title, canonical and og:url.
 *
 * @package BuddyNext\Tests\Core
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Core;

use BuddyNext\Core\PageRouter;

/**
 * @covers \BuddyNext\Core\PageRouter::dispatch_hub_template
 * @covers \BuddyNext\Core\HeadMeta::rebuild_seo_plugin_head
 * @covers \BuddyNext\Core\HeadMeta::emit_not_found
 */
class MissingRouteSeoRebuildTest extends \WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		global $wp_rewrite;
		$wp_rewrite->set_permalink_structure( '/%postname%/' );
		( new PageRouter() )->register_rewrites();
		flush_rewrite_rules();
		if ( ! class_exists( '\RankMath\Paper\Paper' ) ) {
			eval( 'namespace RankMath\Paper; class Paper { public static int $resets = 0; public static function reset(): void { self::$resets++; } }' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- test double for an absent plugin.
		}
	}

	public function tear_down(): void {
		global $wp_rewrite;
		$wp_rewrite->set_permalink_structure( '' );
		parent::tear_down();
	}

	public function test_a_missing_profile_makes_rank_math_rebuild_after_the_404(): void {
		$this->go_to( home_url( '/members/no-such-user-qa/' ) );
		$this->assertSame( 'people', (string) get_query_var( 'bn_hub' ) );
		$resets = \RankMath\Paper\Paper::$resets;

		( new PageRouter() )->dispatch_hub_template();

		$this->assertTrue( is_404() );
		$this->assertGreaterThan( $resets, \RankMath\Paper\Paper::$resets, 'Rank Math keeps the hub head it built at `wp`.' );
		// The 404 status keeps it out of search engines; BuddyNext adds no robots rule of its own.
		$this->assertArrayNotHasKey( 'noindex', (array) apply_filters( 'wp_robots', array() ) );
		$this->assertSame( 'index, follow', apply_filters( 'wpseo_robots', 'index, follow' ) );
		$this->assertSame( 'index', apply_filters( 'rank_math/frontend/robots', array( 'index' => 'index' ) )['index'] );
	}

	/**
	 * Soft 404s (BuddyNext's own not-found page in the community layout) tell an SEO plugin there is no
	 * canonical and that it is "Page not found". The 404 status keeps them out of search engines, so
	 * BuddyNext adds no robots rule; the indexing setting is set to "Everything" so it cannot add one.
	 *
	 * @dataProvider soft_404_urls
	 */
	public function test_a_soft_404_hands_seo_plugins_no_canonical_and_no_robots_rule( string $path ): void {
		update_option( 'buddynext_google_indexing', 'all' );
		$this->go_to( home_url( $path ) );
		$resets = \RankMath\Paper\Paper::$resets;

		ob_start();
		( new PageRouter() )->dispatch_hub_template();
		ob_end_clean();

		$this->assertSame( '', apply_filters( 'wpseo_canonical', home_url( '/members/' ) ) );
		$this->assertSame( '', apply_filters( 'rank_math/frontend/canonical', home_url( '/members/' ) ) );
		$this->assertSame( '', apply_filters( 'wpseo_opengraph_url', home_url( '/members/' ) ) );
		$this->assertSame( 'index', apply_filters( 'rank_math/frontend/robots', array( 'index' => 'index', 'follow' => 'follow' ) )['index'] );
		$this->assertSame( 'index, follow', apply_filters( 'wpseo_robots', 'index, follow' ) );
		$this->assertArrayNotHasKey( 'noindex', (array) apply_filters( 'wp_robots', array() ) );
		$this->assertStringStartsWith( 'Page not found', (string) apply_filters( 'rank_math/frontend/title', 'Members' ) );
		foreach ( array( 'wpseo_opengraph_title', 'wpseo_twitter_title', 'rank_math/opengraph/facebook/og_title', 'rank_math/opengraph/twitter/twitter_title' ) as $hook ) {
			$this->assertSame( 'Page not found', apply_filters( $hook, 'Members' ), $hook );
		}
		$this->assertGreaterThan( $resets, \RankMath\Paper\Paper::$resets );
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
}
