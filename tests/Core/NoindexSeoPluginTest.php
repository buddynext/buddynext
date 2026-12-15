<?php
/**
 * A page BuddyNext keeps out of search engines says so through the SEO plugin too.
 *
 * The site indexing setting, a member's "hide my profile from search engines"
 * choice and a restricted surface (private space, restricted post, private
 * community) added noindex only through core's wp_robots filter or a tag of
 * BuddyNext's own. Rank Math prints its own robots tag and never sees either,
 * so those pages carried "noindex, nofollow" and Rank Math's "index, follow".
 *
 * @package BuddyNext\Tests\Core
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Core;

use BuddyNext\Core\HeadMeta;
use BuddyNext\Core\PageRouter;

/**
 * @covers \BuddyNext\Core\HeadMeta::force_noindex
 * @covers \BuddyNext\Core\PageRouter::dispatch_hub_template
 */
class NoindexSeoPluginTest extends \WP_UnitTestCase {

	/**
	 * A member whose profile is rendered.
	 *
	 * @var int
	 */
	private int $member;

	public function set_up(): void {
		parent::set_up();
		global $wp_rewrite;
		$wp_rewrite->set_permalink_structure( '/%postname%/' );
		( new PageRouter() )->register_rewrites();
		flush_rewrite_rules();
		if ( ! class_exists( '\RankMath\Paper\Paper' ) ) {
			eval( 'namespace RankMath\Paper; class Paper { public static int $resets = 0; public static function reset(): void { self::$resets++; } }' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- test double for an absent plugin.
		}
		$this->member = self::factory()->user->create( array( 'user_login' => 'noindex_member' ) );
	}

	public function tear_down(): void {
		global $wp_rewrite;
		$wp_rewrite->set_permalink_structure( '' );
		parent::tear_down();
	}

	/**
	 * Render the member's profile route.
	 *
	 * @return void
	 */
	private function render_profile(): void {
		$this->go_to( PageRouter::profile_url( $this->member ) );
		ob_start();
		( new PageRouter() )->dispatch_hub_template();
		ob_end_clean();
	}

	/**
	 * Assert both SEO plugins were handed noindex, nofollow.
	 *
	 * @return void
	 */
	private function assert_seo_plugins_noindex(): void {
		$rank_math = (array) apply_filters(
			'rank_math/frontend/robots',
			array(
				'index'  => 'index',
				'follow' => 'follow',
			)
		);
		$this->assertSame( 'noindex', $rank_math['index'] );
		$this->assertSame( 'nofollow', $rank_math['follow'] );
		$this->assertSame( 'noindex, nofollow', apply_filters( 'wpseo_robots', 'index, follow' ) );
		$this->assertArrayHasKey( 'noindex', (array) apply_filters( 'wp_robots', array() ) );
	}

	/**
	 * Default setting ("only posts"): a profile is noindex, and Rank Math and Yoast say so.
	 *
	 * @return void
	 */
	public function test_the_site_indexing_setting_reaches_the_seo_plugins(): void {
		update_option( 'buddynext_google_indexing', 'public_posts' );
		$resets = \RankMath\Paper\Paper::$resets;

		$this->render_profile();

		$this->assert_seo_plugins_noindex();
		$this->assertGreaterThan( $resets, \RankMath\Paper\Paper::$resets, 'Rank Math built its robots at `wp`; it must rebuild.' );
	}

	/**
	 * A member who hid their profile from search engines is noindex under the SEO plugins too.
	 *
	 * @return void
	 */
	public function test_a_members_opt_out_reaches_the_seo_plugins(): void {
		update_option( 'buddynext_google_indexing', 'all' );
		update_user_meta( $this->member, 'bn_privacy_search_indexable', '0' );

		$this->render_profile();

		$this->assert_seo_plugins_noindex();
	}

	/**
	 * Community search results stay out of search engines on every indexing setting,
	 * as WordPress core keeps its own search results out (wp_robots_noindex_search).
	 *
	 * @dataProvider indexing_values
	 *
	 * @param string $indexing The "Allow search engines to index" value.
	 * @return void
	 */
	public function test_community_search_is_noindex_on_every_setting( string $indexing ): void {
		update_option( 'buddynext_google_indexing', $indexing );
		$this->go_to( add_query_arg( 'q', 'hello', PageRouter::activity_url() . 'search/' ) );
		ob_start();
		( new PageRouter() )->dispatch_hub_template();
		ob_end_clean();

		$this->assert_seo_plugins_noindex();
	}

	/**
	 * Every value of the indexing setting.
	 *
	 * @return array<string, array{0:string}>
	 */
	public static function indexing_values(): array {
		return array(
			'everything'        => array( 'all' ),
			'public posts only' => array( 'public_posts' ),
			'nothing'           => array( 'none' ),
		);
	}

	/**
	 * An indexable profile leaves the SEO plugins' robots alone.
	 *
	 * @return void
	 */
	public function test_an_indexable_profile_keeps_the_seo_plugins_values(): void {
		update_option( 'buddynext_google_indexing', 'all' );

		$this->render_profile();

		$rank_math = (array) apply_filters( 'rank_math/frontend/robots', array( 'index' => 'index' ) );
		$this->assertSame( 'index', $rank_math['index'] );
		$this->assertSame( 'index, follow', apply_filters( 'wpseo_robots', 'index, follow' ) );
	}

	/**
	 * Assert BuddyNext handed WordPress and both SEO plugins no robots rule.
	 *
	 * @param string $context What was rendered, for the failure message.
	 * @return void
	 */
	private function assert_no_buddynext_robots_rule( string $context ): void {
		$rank_math = (array) apply_filters(
			'rank_math/frontend/robots',
			array(
				'index'  => 'index',
				'follow' => 'follow',
			)
		);
		$this->assertSame( 'index', $rank_math['index'], "Rank Math was told noindex: $context" );
		$this->assertSame( 'index, follow', apply_filters( 'wpseo_robots', 'index, follow' ), "Yoast was told noindex: $context" );
		$this->assertArrayNotHasKey( 'noindex', (array) apply_filters( 'wp_robots', array() ), "Core was told noindex: $context" );
	}

	/**
	 * A surface descriptor never adds a robots rule, even one that still carries the old `noindex` key: a
	 * page a guest cannot open is already a login redirect or a 404.
	 *
	 * @return void
	 */
	public function test_a_surface_descriptor_adds_no_robots_rule(): void {
		HeadMeta::emit(
			array(
				'url'     => 'https://example.test/spaces/private/',
				'title'   => 'Private',
				'noindex' => true,
			)
		);
		ob_start();
		do_action( 'wp_head' );
		$head = (string) ob_get_clean();

		$this->assertStringNotContainsString( 'noindex', $head, $head );
		$this->assert_no_buddynext_robots_rule( 'a descriptor with noindex' );
	}

	/**
	 * Regular WordPress pages never get a BuddyNext robots rule, under every value of the indexing setting
	 * and with the private community on or off, including a regular page set as the front page.
	 *
	 * @dataProvider site_settings
	 *
	 * @param string $indexing The "Allow search engines to index" value.
	 * @param bool   $private  Whether the community is private.
	 * @return void
	 */
	public function test_regular_wordpress_pages_never_get_noindex( string $indexing, bool $private ): void {
		update_option( 'buddynext_google_indexing', $indexing );
		update_option( \BuddyNext\Core\PrivateCommunity::OPTION, $private );
		$page = self::factory()->post->create(
			array(
				'post_type'  => 'page',
				'post_title' => 'About us',
			)
		);
		$post = self::factory()->post->create( array( 'post_title' => 'A blog post' ) );

		foreach ( array( get_permalink( $page ), get_permalink( $post ) ) as $url ) {
			$this->go_to( $url );
			( new PageRouter() )->dispatch_hub_template();
			$this->assert_no_buddynext_robots_rule( $url );
		}

		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $page );
		$this->go_to( home_url( '/' ) );
		( new PageRouter() )->dispatch_hub_template();
		$this->assert_no_buddynext_robots_rule( 'a regular front page' );
	}

	/**
	 * @return array<string,array{0:string,1:bool}>
	 */
	public static function site_settings(): array {
		$cases = array();
		foreach ( array( 'all', 'public_posts', 'none', '' ) as $indexing ) {
			foreach ( array( false, true ) as $private ) {
				$cases[ "indexing '$indexing', private " . ( $private ? 'on' : 'off' ) ] = array( $indexing, $private );
			}
		}
		return $cases;
	}

	/**
	 * A signed-in member a section is closed to gets the "not available" page with no robots rule: a guest
	 * is sent to log in first, so no crawler ever reaches it.
	 *
	 * @return void
	 */
	public function test_a_section_closed_to_the_member_adds_no_robots_rule(): void {
		update_option( 'buddynext_google_indexing', 'all' );
		update_option( 'buddynext_nav_overrides', array( 'spaces' => array( 'visibility' => 'admins' ) ) );
		wp_set_current_user( $this->member );

		$this->go_to( home_url( '/spaces/' ) );
		ob_start();
		( new PageRouter() )->dispatch_hub_template();
		ob_end_clean();

		$this->assert_no_buddynext_robots_rule( 'a closed section' );
	}

	/**
	 * Under Rank Math, core prints no robots tag of its own: Rank Math clears every wp_robots filter when
	 * it sets up its head and prints one tag from rank_math/frontend/robots, so a wp_robots filter added
	 * after that clear made core print a second tag. A separate process, so the stand-in Head class does
	 * not leak into the tests that run with no SEO plugin.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 * @return void
	 */
	public function test_under_rank_math_core_prints_no_second_robots_tag(): void {
		eval( 'namespace RankMath\\Frontend; class Head { public function head(): void {} }' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- test double for an absent plugin.
		remove_all_filters( 'wp_robots' ); // What Rank Math's head setup does.
		$core = static function (): string {
			ob_start();
			wp_robots();
			return (string) ob_get_clean();
		};

		HeadMeta::force_noindex();

		// Rank Math installed but its head not hooked on this request: core keeps the noindex.
		$this->assertStringContainsString( 'noindex', $core(), 'The noindex was lost when Rank Math was not printing.' );

		// Its head hooked: core prints nothing beside it, and Rank Math says noindex.
		add_action( 'wp_head', array( new \RankMath\Frontend\Head(), 'head' ), 1 );
		$this->assertSame( '', $core(), 'Core printed a robots tag beside Rank Math\'s.' );
		$rank_math = (array) apply_filters( 'rank_math/frontend/robots', array( 'index' => 'index' ) );
		$this->assertSame( 'noindex', $rank_math['index'] );
	}
}
