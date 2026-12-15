<?php
/**
 * BuddyNext keeps exactly two kinds of page out of search engines, in the page's one robots tag.
 *
 * Community search results (as core's wp_robots_noindex_search does for its own search) and a member's
 * profile when the member opted out. Without an SEO plugin the rule goes through core's wp_robots; with one,
 * through that plugin's robots filter only, so core is never handed a second tag. Every other page's indexing
 * belongs to WordPress (Settings > Reading) and the SEO plugin.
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
		HeadMeta::reset();
		global $wp_rewrite;
		$wp_rewrite->set_permalink_structure( '/%postname%/' );
		( new PageRouter() )->register_rewrites();
		flush_rewrite_rules();
		$this->member = self::factory()->user->create( array( 'user_login' => 'noindex_member' ) );
	}

	public function tear_down(): void {
		global $wp_rewrite;
		$wp_rewrite->set_permalink_structure( '' );
		HeadMeta::reset();
		parent::tear_down();
	}

	/**
	 * Render a route through the hub dispatcher.
	 *
	 * @param string $url Address.
	 * @return void
	 */
	private function render( string $url ): void {
		$this->go_to( $url );
		ob_start();
		( new PageRouter() )->dispatch_hub_template();
		ob_end_clean();
	}

	/**
	 * Whether each SEO plugin was told noindex, keyed by plugin.
	 *
	 * @return array<string,bool>
	 */
	private function seo_plugins_noindex(): array {
		$rank_math = (array) apply_filters( 'rank_math/frontend/robots', array( 'index' => 'index', 'follow' => 'follow' ) );
		$aioseo    = (array) apply_filters( 'aioseo_robots_meta', array( 'noindex' => '' ) );
		return array(
			'yoast'     => str_contains( (string) apply_filters( 'wpseo_robots', 'index, follow' ), 'noindex' ),
			'rank_math' => 'noindex' === $rank_math['index'],
			'aioseo'    => 'noindex' === $aioseo['noindex'],
			'seopress'  => str_contains( (string) apply_filters( 'seopress_titles_robots', '<meta name="robots" content="index, follow" />' ), 'noindex' ),
		);
	}

	/**
	 * Whether core's wp_robots says noindex.
	 *
	 * @return bool
	 */
	private function core_noindex(): bool {
		return ! empty( ( (array) apply_filters( 'wp_robots', array() ) )['noindex'] );
	}

	/**
	 * The two noindex pages, with and without an SEO plugin.
	 *
	 * @return array<string,array{0:string,1:bool}>
	 */
	public static function noindex_pages(): array {
		return array(
			'search, no SEO plugin'         => array( 'search', false ),
			'search, SEO plugin'            => array( 'search', true ),
			'opted-out profile, no plugin'  => array( 'opted_out', false ),
			'opted-out profile, SEO plugin' => array( 'opted_out', true ),
		);
	}

	/**
	 * @dataProvider noindex_pages
	 *
	 * @param string $page       Which page.
	 * @param bool   $seo_plugin Whether an SEO plugin prints the head.
	 * @return void
	 */
	public function test_search_and_an_opted_out_profile_are_noindex_in_one_tag( string $page, bool $seo_plugin ): void {
		if ( $seo_plugin ) {
			add_filter( 'buddynext_seo_plugin_active', '__return_true' );
		}
		if ( 'search' === $page ) {
			$this->render( add_query_arg( 'q', 'hello', PageRouter::activity_url() . 'search/' ) );
		} else {
			update_user_meta( $this->member, 'bn_privacy_search_indexable', '0' );
			$this->render( PageRouter::profile_url( $this->member ) );
		}

		$expected = array_fill_keys( array( 'yoast', 'rank_math', 'aioseo', 'seopress' ), $seo_plugin );
		$this->assertSame( $expected, $this->seo_plugins_noindex() );
		$this->assertSame( ! $seo_plugin, $this->core_noindex(), 'Core carries the rule only when no SEO plugin prints the head.' );
	}

	/**
	 * Core's own rule, not a copy: noindex, and follow on a public site.
	 *
	 * @return void
	 */
	public function test_the_rule_is_cores_own(): void {
		HeadMeta::force_noindex();
		$robots = (array) apply_filters( 'wp_robots', array() );
		$this->assertSame( wp_robots_no_robots( array() ), array_intersect_key( $robots, array_flip( array( 'noindex', 'nofollow', 'follow' ) ) ) );
	}

	/**
	 * Profiles, spaces, directories and the feed are indexable unless WordPress or the SEO plugin says
	 * otherwise: no site-wide setting adds noindex any more.
	 *
	 * @return void
	 */
	public function test_community_pages_get_no_robots_rule(): void {
		update_option( 'buddynext_google_indexing', 'none' ); // A value left behind by an earlier version.
		$space = (int) ( new \BuddyNext\Spaces\SpaceService() )->create( $this->member, array( 'name' => 'Indexable', 'slug' => 'indexable-space', 'type' => 'open' ) );

		foreach ( array( PageRouter::profile_url( $this->member ), PageRouter::space_url( $space ), home_url( '/members/' ), home_url( '/spaces/' ), PageRouter::activity_url() . 'explore/' ) as $url ) {
			HeadMeta::reset();
			$this->render( $url );
			$this->assertFalse( $this->core_noindex(), "Core was told noindex: $url" );
			$this->assertSame( array_fill_keys( array( 'yoast', 'rank_math', 'aioseo', 'seopress' ), false ), $this->seo_plugins_noindex(), $url );
		}
		delete_option( 'buddynext_google_indexing' );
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
		$this->assertFalse( $this->core_noindex() );
	}

	/**
	 * Regular WordPress pages never get a BuddyNext robots rule, with the private community on or off,
	 * including a regular page set as the front page.
	 *
	 * @dataProvider private_community
	 *
	 * @param bool $private Whether the community is private.
	 * @return void
	 */
	public function test_regular_wordpress_pages_never_get_noindex( bool $private ): void {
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
			$this->assertFalse( $this->core_noindex(), $url );
		}

		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $page );
		$this->go_to( home_url( '/' ) );
		( new PageRouter() )->dispatch_hub_template();
		$this->assertFalse( $this->core_noindex(), 'a regular front page' );
	}

	/**
	 * @return array<string,array{0:bool}>
	 */
	public static function private_community(): array {
		return array(
			'private off' => array( false ),
			'private on'  => array( true ),
		);
	}

	/**
	 * A signed-in member a section is closed to gets the "not available" page with no robots rule: a guest
	 * is sent to log in first, so no crawler ever reaches it.
	 *
	 * @return void
	 */
	public function test_a_section_closed_to_the_member_adds_no_robots_rule(): void {
		update_option( 'buddynext_nav_overrides', array( 'spaces' => array( 'visibility' => 'admins' ) ) );
		wp_set_current_user( $this->member );

		$this->render( home_url( '/spaces/' ) );

		$this->assertFalse( $this->core_noindex() );
	}
}
