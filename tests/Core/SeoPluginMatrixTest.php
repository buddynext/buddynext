<?php
/**
 * BuddyNext lets the SEO plugin work instead of fighting it.
 *
 * The rule, surface by surface, for no SEO plugin and for each supported one
 * (Yoast SEO, Rank Math, All in One SEO, SEOPress):
 *
 * - With an SEO plugin, BuddyNext prints no title, description, canonical, og:
 *   or robots tag and never touches the document title. An item the plugin
 *   cannot know about (a profile, a space, a post) reaches it through the
 *   plugin's own filters; a hub page keeps the plugin's values untouched; a
 *   regular WordPress page is not BuddyNext's at all.
 * - Without one, BuddyNext gives the page exactly one title, description,
 *   canonical and og: set, and twitter:card only.
 * - A robots rule exists for two pages only: community search results and a
 *   member's own opt-out.
 *
 * The SEO plugins are not installed in the test suite. Detection is checked per
 * plugin in a separate process (its real marker defined); the matrix turns a
 * plugin on through `buddynext_seo_plugin_active` and reads back that plugin's
 * documented filters the way the plugin calls them.
 *
 * @package BuddyNext\Tests\Core
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Core;

use BuddyNext\Core\HeadMeta;
use BuddyNext\Core\Installer;
use BuddyNext\Core\PageRouter;
use BuddyNext\Feed\PostService;
use BuddyNext\Spaces\SpaceService;

/**
 * @covers \BuddyNext\Core\HeadMeta
 * @covers \BuddyNext\Core\SurfaceMeta
 * @covers \BuddyNext\Core\PageRouter::dispatch_hub_template
 */
class SeoPluginMatrixTest extends \WP_UnitTestCase {

	/**
	 * What a plugin filter returns when BuddyNext handed it nothing.
	 */
	private const UNTOUCHED = 'PLUGIN-OWN';

	/**
	 * Fixture ids.
	 *
	 * @var array<string,int>
	 */
	private array $ids = array();

	public function set_up(): void {
		parent::set_up();
		Installer::run();
		HeadMeta::reset();
		global $wp_rewrite;
		$wp_rewrite->set_permalink_structure( '/%postname%/' );
		( new PageRouter() )->register_rewrites();
		flush_rewrite_rules();
		update_option( 'blogname', 'Matrix Site' );
		delete_option( 'buddynext_site_name' );
		update_option( 'buddynext_description', 'A community for matrix tests.' );

		$this->ids['member'] = self::factory()->user->create(
			array(
				'user_login'   => 'ada_matrix',
				'display_name' => 'Ada Matrix',
			)
		);
		$this->ids['space']  = (int) ( new SpaceService() )->create(
			$this->ids['member'],
			array(
				'name'        => 'Matrix Space',
				'slug'        => 'matrix-space',
				'type'        => 'open',
				'description' => 'Where the matrix meets.',
			)
		);
		$this->ids['post']   = (int) ( new PostService() )->create(
			$this->ids['member'],
			array(
				'content' => 'Matrix post body',
				'privacy' => 'public',
				'type'    => 'text',
			)
		);
		$hub              = get_page_by_path( 'members' );
		$this->ids['hub'] = $hub instanceof \WP_Post ? $hub->ID : self::factory()->post->create(
			array(
				'post_type'  => 'page',
				'post_title' => 'Members',
				'post_name'  => 'members',
			)
		);
		update_option( 'buddynext_page_people', $this->ids['hub'] );
		$this->ids['page'] = self::factory()->post->create(
			array(
				'post_type'  => 'page',
				'post_title' => 'About us',
			)
		);
		wp_set_current_user( 0 );
	}

	public function tear_down(): void {
		global $wp_rewrite;
		$wp_rewrite->set_permalink_structure( '' );
		HeadMeta::reset();
		parent::tear_down();
	}

	/**
	 * Every surface, for no SEO plugin and each supported one.
	 *
	 * @return array<string,array{0:string,1:string}>
	 */
	public static function matrix(): array {
		$cases = array();
		foreach ( array( 'none', 'yoast', 'rank_math', 'aioseo', 'seopress' ) as $plugin ) {
			foreach ( array( 'profile', 'profile_opted_out', 'space', 'post', 'search', 'hub_root', 'wp_page' ) as $surface ) {
				$cases[ "$plugin / $surface" ] = array( $plugin, $surface );
			}
		}
		return $cases;
	}

	/**
	 * @dataProvider matrix
	 *
	 * @param string $plugin  'none' or the SEO plugin.
	 * @param string $surface The page rendered.
	 * @return void
	 */
	public function test_the_seo_rule( string $plugin, string $surface ): void {
		if ( 'none' !== $plugin ) {
			add_filter( 'buddynext_seo_plugin_active', '__return_true' );
		}
		$expect = $this->render( $surface );

		if ( 'none' === $plugin ) {
			$this->assert_minimal_head( $surface, $expect );
		} else {
			$this->assert_seo_plugin_head( $plugin, $surface, $expect );
		}
	}

	/**
	 * Render a surface as a logged-out visitor (a crawler) and say what it is.
	 *
	 * @param string $surface Surface key.
	 * @return array{url:string,doc_title:string,title:string,description:string,item:bool,noindex:bool,buddynext:bool}
	 */
	private function render( string $surface ): array {
		$member = $this->ids['member'];
		$item   = array(
			'item'      => true,
			'noindex'   => false,
			'buddynext' => true,
		);
		switch ( $surface ) {
			case 'profile_opted_out':
				update_user_meta( $member, 'bn_privacy_search_indexable', '0' );
				// Falls through: the same profile, now opted out.
			case 'profile':
				$expect = array(
					'url'         => PageRouter::profile_url( $member ),
					'doc_title'   => 'Ada Matrix · Profile',
					'title'       => 'Ada Matrix',
					'description' => 'Ada Matrix on Matrix Site.',
					'noindex'     => 'profile_opted_out' === $surface,
				) + $item;
				break;
			case 'space':
				$expect = array(
					'url'         => PageRouter::space_url( $this->ids['space'] ),
					'doc_title'   => 'Matrix Space · Spaces',
					'title'       => 'Matrix Space',
					'description' => 'Where the matrix meets.',
				) + $item;
				break;
			case 'post':
				$expect = array(
					'url'         => PageRouter::post_url( $this->ids['post'] ),
					'doc_title'   => 'Ada Matrix: "Matrix post body"',
					'title'       => 'Ada Matrix: "Matrix post body"',
					'description' => 'Matrix post body',
				) + $item;
				break;
			case 'search':
				$expect = array(
					'url'         => PageRouter::activity_url() . 'search/',
					'doc_title'   => 'Search: hello',
					'title'       => 'Search',
					'description' => 'A community for matrix tests.',
					'item'        => false,
					'noindex'     => true,
					'buddynext'   => true,
				);
				break;
			case 'hub_root':
				$expect = array(
					'url'         => (string) get_permalink( $this->ids['hub'] ),
					'doc_title'   => 'Members',
					'title'       => 'Members',
					'description' => 'A community for matrix tests.',
					'item'        => false,
					'noindex'     => false,
					'buddynext'   => true,
				);
				break;
			default:
				$expect = array(
					'url'         => (string) get_permalink( $this->ids['page'] ),
					// Not BuddyNext's: WordPress's own title parts pass through untouched.
					'doc_title'   => 'WordPress title',
					'title'       => '',
					'description' => '',
					'item'        => false,
					'noindex'     => false,
					'buddynext'   => false,
				);
		}

		$address = 'search' === $surface ? add_query_arg( 'q', 'hello', $expect['url'] ) : $expect['url'];
		$this->go_to( $address );
		ob_start();
		( new PageRouter() )->dispatch_hub_template();
		ob_end_clean();
		if ( $expect['buddynext'] ) {
			$this->assertNotSame( '', (string) get_query_var( 'bn_hub' ), "precondition: $address is a BuddyNext route" );
		}
		return $expect;
	}

	/**
	 * The head WordPress prints for this request.
	 *
	 * @param bool $seo_plugin Strip what an SEO plugin takes over from core (canonical, robots, title, shortlink).
	 * @return string
	 */
	private function head( bool $seo_plugin ): string {
		if ( $seo_plugin ) {
			remove_action( 'wp_head', 'rel_canonical' );
			remove_action( 'wp_head', 'wp_robots', 1 );
			remove_action( 'wp_head', '_wp_render_title_tag', 1 );
			remove_action( 'wp_head', 'wp_shortlink_wp_head', 10 );
		}
		ob_start();
		do_action( 'wp_head' );
		return (string) ob_get_clean();
	}

	/**
	 * No SEO plugin: one title, description, canonical and og set; twitter:card only; robots only when asked.
	 *
	 * @param string              $surface Surface key.
	 * @param array<string,mixed> $expect  What the surface is.
	 * @return void
	 */
	private function assert_minimal_head( string $surface, array $expect ): void {
		$head  = $this->head( false );
		$count = static fn( string $pattern ): int => (int) preg_match_all( $pattern, $head );
		$parts = (array) apply_filters( 'document_title_parts', array( 'title' => 'WordPress title', 'site' => 'Matrix Site' ) );

		$this->assertSame( $expect['doc_title'], $parts['title'] ?? '', "$surface: document title" );
		$this->assertSame( 1, $count( '/<link rel=["\']canonical["\']/' ), "$surface: one canonical\n$head" );
		$this->assertStringContainsString( 'href="' . $expect['url'] . '"', $head, "$surface: canonical URL" );
		$this->assertSame( 0, $count( '/name="twitter:(title|description|image)"/' ), "$surface: X reads og:\n$head" );

		if ( $expect['buddynext'] ) {
			foreach ( array( 'name="description"', 'property="og:type"', 'property="og:url"', 'property="og:site_name"', 'property="og:title"', 'property="og:description"', 'property="og:image"', 'name="twitter:card"' ) as $tag ) {
				$this->assertSame( 1, substr_count( $head, $tag ), "$surface: exactly one $tag\n$head" );
			}
			$this->assertStringContainsString( 'property="og:title" content="' . esc_attr( $expect['title'] ) . '"', $head, "$surface: og:title" );
			$this->assertStringContainsString( 'name="description" content="' . esc_attr( $expect['description'] ) . '"', $head, "$surface: description" );
		} else {
			$this->assertSame( 0, $count( '/property="og:|name="description"|name="twitter:/' ), "$surface: not a BuddyNext page\n$head" );
		}

		$robots = (array) apply_filters( 'wp_robots', array() );
		$this->assertSame( $expect['noindex'], ! empty( $robots['noindex'] ), "$surface: robots" );
	}

	/**
	 * An SEO plugin: BuddyNext prints nothing and the plugin's filters carry the item's values.
	 *
	 * @param string              $plugin  Plugin key.
	 * @param string              $surface Surface key.
	 * @param array<string,mixed> $expect  What the surface is.
	 * @return void
	 */
	private function assert_seo_plugin_head( string $plugin, string $surface, array $expect ): void {
		$head = $this->head( true );
		$this->assertSame( 0, (int) preg_match_all( '/<title|rel=["\']canonical|name=["\']robots|name="description"|property="og:|name="twitter:/', $head ), "$plugin / $surface: BuddyNext printed a head tag\n$head" );

		$parts = array(
			'title' => 'WordPress title',
			'site'  => 'Matrix Site',
		);
		$this->assertSame( $parts, apply_filters( 'document_title_parts', $parts ), "$plugin / $surface: the document title is the SEO plugin's" );

		$got = $this->seo_plugin_values( $plugin );
		if ( $expect['item'] ) {
			$this->assertSame( $expect['doc_title'] . ' - Matrix Site', $got['title'], "$plugin / $surface: title" );
			$this->assertSame( $expect['description'], $got['description'], "$plugin / $surface: description" );
			$this->assertSame( $expect['url'], $got['canonical'], "$plugin / $surface: canonical" );
			$this->assertSame( $expect['title'], $got['og_title'], "$plugin / $surface: og:title" );
		} else {
			$this->assertSame( self::UNTOUCHED, $got['title'], "$plugin / $surface: title untouched" );
			$this->assertSame( self::UNTOUCHED, $got['description'], "$plugin / $surface: description untouched" );
			$this->assertSame( self::UNTOUCHED, $got['og_title'], "$plugin / $surface: og:title untouched" );
			// A sub-route of a hub page (search) has its own address; the hub page and a WordPress page keep theirs.
			$this->assertSame( 'search' === $surface ? $expect['url'] : self::UNTOUCHED, $got['canonical'], "$plugin / $surface: canonical" );
		}
		$this->assertSame( $expect['noindex'], $got['noindex'], "$plugin / $surface: robots" );
	}

	/**
	 * Read back what a plugin would print, by calling its documented filters as it does.
	 *
	 * @param string $plugin Plugin key.
	 * @return array{title:string,description:string,canonical:string,og_title:string,noindex:bool}
	 */
	private function seo_plugin_values( string $plugin ): array {
		$own = self::UNTOUCHED;
		switch ( $plugin ) {
			case 'yoast':
				return array(
					'title'       => (string) apply_filters( 'wpseo_title', $own ),
					'description' => (string) apply_filters( 'wpseo_metadesc', $own ),
					'canonical'   => (string) apply_filters( 'wpseo_canonical', $own ),
					'og_title'    => (string) apply_filters( 'wpseo_opengraph_title', $own ),
					'noindex'     => str_contains( (string) apply_filters( 'wpseo_robots', 'index, follow' ), 'noindex' ),
				);
			case 'rank_math':
				$robots = (array) apply_filters( 'rank_math/frontend/robots', array( 'index' => 'index', 'follow' => 'follow' ) );
				return array(
					'title'       => (string) apply_filters( 'rank_math/frontend/title', $own ),
					'description' => (string) apply_filters( 'rank_math/frontend/description', $own ),
					'canonical'   => (string) apply_filters( 'rank_math/frontend/canonical', $own ),
					'og_title'    => (string) apply_filters( 'rank_math/opengraph/facebook/og_title', $own ),
					'noindex'     => 'noindex' === ( $robots['index'] ?? '' ),
				);
			case 'aioseo':
				$og     = (array) apply_filters( 'aioseo_facebook_tags', array( 'og:title' => $own ) );
				$robots = (array) apply_filters( 'aioseo_robots_meta', array( 'noindex' => '', 'nofollow' => '' ) );
				return array(
					'title'       => (string) apply_filters( 'aioseo_title', $own ),
					'description' => (string) apply_filters( 'aioseo_description', $own ),
					'canonical'   => (string) apply_filters( 'aioseo_canonical_url', $own ),
					'og_title'    => (string) ( $og['og:title'] ?? '' ),
					'noindex'     => 'noindex' === ( $robots['noindex'] ?? '' ),
				);
			default:
				// SEOPress filters the whole tag; read the attribute back out of it.
				$attr = static function ( string $html, string $name ) use ( $own ): string {
					return $own === $html ? $own : ( preg_match( '/' . $name . '="([^"]*)"/', $html, $m ) ? html_entity_decode( $m[1], ENT_QUOTES ) : '' );
				};
				return array(
					'title'       => (string) apply_filters( 'seopress_titles_title', $own ),
					'description' => (string) apply_filters( 'seopress_titles_desc', $own ),
					'canonical'   => $attr( (string) apply_filters( 'seopress_titles_canonical', $own ), 'href' ),
					'og_title'    => $attr( (string) apply_filters( 'seopress_social_og_title', $own ), 'content' ),
					'noindex'     => str_contains( (string) apply_filters( 'seopress_titles_robots', '<meta name="robots" content="index, follow" />' ), 'noindex' ),
				);
		}
	}

	/**
	 * Each supported plugin is detected by its own marker; any other SEO plugin counts as none.
	 *
	 * @dataProvider detection_markers
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 *
	 * @param string $marker PHP that does what loading the plugin does.
	 * @param bool   $active Whether BuddyNext should step back.
	 * @return void
	 */
	public function test_each_supported_seo_plugin_is_detected( string $marker, bool $active ): void {
		$this->assertFalse( HeadMeta::seo_plugin_active(), 'precondition: no SEO plugin in the test suite' );
		eval( $marker ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- stands in for a plugin the suite does not install.
		$this->assertSame( $active, HeadMeta::seo_plugin_active() );
	}

	/**
	 * @return array<string,array{0:string,1:bool}>
	 */
	public static function detection_markers(): array {
		return array(
			'Yoast SEO'          => array( "define( 'WPSEO_VERSION', '99.0' );", true ),
			'Rank Math'          => array( "class RankMath {} do_action( 'rank_math/frontend/loaded' );", true ),
			// Activated with the setup wizard skipped: Rank Math prints no head, so BuddyNext prints its own.
			'Rank Math, setup skipped' => array( 'class RankMath {}', false ),
			'All in One SEO'     => array( 'function aioseo() { return null; }', true ),
			'SEOPress'           => array( "define( 'SEOPRESS_VERSION', '99.0' );", true ),
			'The SEO Framework'  => array( "define( 'THE_SEO_FRAMEWORK_VERSION', '99.0' );", false ),
		);
	}
}
