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
	}
}
