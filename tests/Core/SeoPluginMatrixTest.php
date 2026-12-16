<?php
/**
 * BuddyNext lets the SEO plugin work instead of fighting it.
 *
 * The rule, surface by surface, for no SEO plugin and for each supported one
 * (Yoast SEO, Rank Math, All in One SEO, SEOPress, The SEO Framework, Slim SEO):
 *
 * - With an SEO plugin, BuddyNext prints no title, description, canonical, og:
 *   or robots tag and never touches the document title. An item the plugin
 *   cannot know about (a profile, a space, a post) reaches it through the
 *   plugin's own filters; a hub page keeps the plugin's values untouched; a
 *   regular WordPress page is not BuddyNext's at all.
 * - Without one, BuddyNext gives the page exactly one title, description,
 *   canonical and og: set, and twitter:card only.
 * - With any other SEO plugin, BuddyNext prints only the tags that plugin did
 *   not print itself: never a second canonical, description or og: tag.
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
		foreach ( array( 'none', 'yoast', 'rank_math', 'aioseo', 'seopress', 'tsf', 'slim_seo' ) as $plugin ) {
			foreach ( array( 'profile', 'profile_opted_out', 'profile_private', 'profile_followers', 'profile_connections', 'space', 'post', 'search', 'hub_root', 'wp_page' ) as $surface ) {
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
			case 'profile_private':
			case 'profile_followers':
			case 'profile_connections':
				// A profile a logged-out visitor cannot see shows a crawler a lock line under the
				// member's name, even with "Show my profile to search engines" left on.
				update_user_meta( $member, 'bn_privacy_profile_visibility', substr( $surface, 8 ) );
				// Falls through: the same profile, locked to guests.
			case 'profile_opted_out':
				if ( 'profile_opted_out' === $surface ) {
					update_user_meta( $member, 'bn_privacy_search_indexable', '0' );
				}
				// Falls through: the same profile, now kept out of search engines.
			case 'profile':
				$expect = array(
					'url'         => PageRouter::profile_url( $member ),
					'doc_title'   => 'Ada Matrix · Profile',
					'title'       => 'Ada Matrix',
					'description' => 'Ada Matrix on Matrix Site.',
					'noindex'     => 'profile' !== $surface,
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
		// The plugin prints its own canonical, as a real one does; BuddyNext must add nothing beside it.
		$plugins_canonical = '<link rel="canonical" href="https://plugin.test/own/" />';
		add_action(
			'wp_head',
			static function () use ( $plugins_canonical ): void {
				echo $plugins_canonical . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixture markup.
			},
			1
		);
		$head = str_replace( $plugins_canonical, '', $this->head( true ) );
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
			case 'tsf':
				$tags = (array) apply_filters(
					'the_seo_framework_meta_render_data',
					array(
						'canonical'   => array(
							'tag'        => 'link',
							'attributes' => array(
								'rel'  => 'canonical',
								'href' => $own,
							),
						),
						'og:title'    => array(
							'attributes' => array(
								'property' => 'og:title',
								'content'  => $own,
							),
						),
						'description' => array(
							'attributes' => array(
								'name'    => 'description',
								'content' => $own,
							),
						),
					)
				);
				return array(
					'title'       => (string) apply_filters( 'the_seo_framework_pre_get_document_title', $own, 0 ),
					'description' => (string) ( $tags['description']['attributes']['content'] ?? $own ),
					'canonical'   => (string) ( $tags['canonical']['attributes']['href'] ?? '' ),
					'og_title'    => (string) ( $tags['og:title']['attributes']['content'] ?? '' ),
					'noindex'     => str_contains( (string) ( $tags['robots']['attributes']['content'] ?? '' ), 'noindex' ),
				);
			case 'slim_seo':
				return array(
					'title'       => (string) apply_filters( 'slim_seo_meta_title', $own, 0 ),
					'description' => (string) apply_filters( 'slim_seo_meta_description', $own, 0 ),
					'canonical'   => (string) apply_filters( 'slim_seo_canonical_url', $own, 0 ),
					'og_title'    => (string) apply_filters( 'slim_seo_open_graph_title', $own, 'og:title' ),
					'noindex'     => ! apply_filters( 'slim_seo_robots_index', true, 0 ),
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
	 * An SEO plugin BuddyNext has no filters for prints its own canonical and og: set: BuddyNext adds no second
	 * copy of any of them, keeps the tags that plugin left out, and changes nothing it printed.
	 *
	 * @dataProvider other_plugin_surfaces
	 *
	 * @param string $surface The page rendered.
	 * @return void
	 */
	public function test_another_seo_plugin_never_gets_a_second_tag( string $surface ): void {
		$expect = $this->render( $surface );
		$theirs = '<link rel="canonical" href="https://other.test/theirs/" />' . "\n"
			. "<meta property='og:title' content='Their title' />\n"
			. '<meta content="https://other.test/theirs/" property="og:url">' . "\n"
			. '<meta name="description" content="Their description">' . "\n"
			. '<meta name="twitter:card" content="summary">' . "\n";
		// Printed after BuddyNext's tags, as most SEO plugins do: the check must see tags printed later too.
		add_action(
			'wp_head',
			static function () use ( $theirs ): void {
				echo $theirs; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixture markup.
			},
			20
		);
		$head  = $this->head( true );
		$count = static fn( string $pattern ): int => (int) preg_match_all( $pattern, $head );

		$this->assertStringContainsString( $theirs, $head, "$surface: the other plugin's tags are untouched" );
		$this->assertSame( 1, $count( '/rel=["\']canonical/' ), "$surface: one canonical\n$head" );
		$this->assertSame( 1, $count( '/property=["\']og:title/' ), "$surface: one og:title\n$head" );
		$this->assertSame( 1, $count( '/property=["\']og:url/' ), "$surface: one og:url\n$head" );
		$this->assertSame( 1, $count( '/name=["\']description/' ), "$surface: one description\n$head" );
		$this->assertSame( 1, $count( '/name=["\']twitter:card/' ), "$surface: one twitter:card\n$head" );
		// What the other plugin left out still comes from BuddyNext.
		$this->assertSame( 1, $count( '/property="og:site_name"/' ), "$surface: og:site_name kept\n$head" );
		$this->assertSame( 1, $count( '/property="og:description"/' ), "$surface: og:description kept\n$head" );
		$this->assertSame( $expect['noindex'], 1 === $count( '/name="robots" content="noindex/' ), "$surface: noindex survives a plugin that replaced core's robots tag\n$head" );
	}

	/**
	 * A supported SEO plugin that drops its canonical on a noindex page (Slim SEO does) still leaves the page
	 * exactly one canonical, the page's own; one that keeps its canonical gets no second one.
	 *
	 * @dataProvider noindex_surfaces
	 *
	 * @param string $surface The noindex page rendered.
	 * @return void
	 */
	public function test_a_noindex_page_keeps_one_canonical_with_a_supported_seo_plugin( string $surface ): void {
		add_filter( 'buddynext_seo_plugin_active', '__return_true' );
		$expect = $this->render( $surface );
		$this->assertTrue( $expect['noindex'], "precondition: $surface is noindex" );

		$head = $this->head( true );
		$this->assertSame( 1, (int) preg_match_all( '/rel=["\']canonical/', $head ), "$surface: one canonical when the plugin prints none\n$head" );
		$this->assertStringContainsString( 'rel="canonical" href="' . esc_url( $expect['url'] ) . '"', $head, "$surface: the canonical is the page's own" );

		$theirs = '<link rel="canonical" href="' . esc_url( $expect['url'] ) . '">';
		add_action(
			'wp_head',
			static function () use ( $theirs ): void {
				echo $theirs . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixture markup.
			},
			20
		);
		$head = $this->head( true );
		$this->assertSame( 1, (int) preg_match_all( '/rel=["\']canonical/', $head ), "$surface: no second canonical beside the plugin's\n$head" );
	}

	/**
	 * SmartCrawl (no canonical value filter) names the hub page as the canonical of a profile or space. On a
	 * public, indexable one it skips its canonical through wds_process_canonical and the page's own is printed;
	 * a noindex one, a private space and pages that are not BuddyNext items keep SmartCrawl's (owner, 2026-12-16).
	 *
	 * @dataProvider smartcrawl_surfaces
	 *
	 * @param string $surface The page rendered.
	 * @param bool   $own     Whether the canonical must be the page's own (else SmartCrawl's).
	 * @return void
	 */
	public function test_smartcrawl_public_items_get_their_own_canonical( string $surface, bool $own ): void {
		if ( 'private_space' === $surface ) {
			$private = (int) ( new SpaceService() )->create(
				$this->ids['member'],
				array(
					'name'        => 'Matrix Private',
					'slug'        => 'matrix-private',
					'type'        => 'private',
					'description' => 'Members only.',
				)
			);
			$url = PageRouter::space_url( $private );
			$this->go_to( $url );
			ob_start();
			( new PageRouter() )->dispatch_hub_template();
			ob_end_clean();
			$expect = array(
				'url'     => $url,
				'noindex' => false,
			);
		} else {
			$expect = $this->render( $surface );
		}

		$smartcrawl = '<link rel="canonical" href="https://smartcrawl.test/hub/" />';
		// SmartCrawl's canonical, printed at its usual wp_head priority unless its switch is off.
		add_action(
			'wp_head',
			static function () use ( $smartcrawl ): void {
				if ( apply_filters( 'wds_process_canonical', true ) ) {
					echo $smartcrawl . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixture markup.
				}
			},
			10
		);
		$head = $this->head( true );

		$this->assertSame( 1, (int) preg_match_all( '/rel=["\']canonical/', $head ), "$surface: one canonical\n$head" );
		if ( $own ) {
			$this->assertStringContainsString( 'rel="canonical" href="' . esc_url( $expect['url'] ) . '"', $head, "$surface: its own canonical" );
		} else {
			$this->assertStringContainsString( $smartcrawl, $head, "$surface: SmartCrawl's canonical is left alone" );
		}
		$robots = (array) apply_filters( 'wp_robots', array() );
		$this->assertSame( $expect['noindex'], ! empty( $robots['noindex'] ), "$surface: robots unchanged" );
	}

	/**
	 * SmartCrawl describes the hub page a profile or space is served from ("Members", /members/). On a public,
	 * indexable one it is handed, through its own filters, the title and address the supported plugins get:
	 * document title, og:title, twitter:title, and the canonical meta its og:url prints. Everywhere else its own
	 * values are untouched.
	 *
	 * @dataProvider smartcrawl_surfaces
	 *
	 * @param string $surface The page rendered.
	 * @param bool   $own     Whether the values must be the page's own (else SmartCrawl's).
	 * @return void
	 */
	public function test_smartcrawl_public_items_get_their_own_title_and_address( string $surface, bool $own ): void {
		if ( 'private_space' === $surface ) {
			$private = (int) ( new SpaceService() )->create(
				$this->ids['member'],
				array(
					'name' => 'Matrix Private',
					'slug' => 'matrix-private',
					'type' => 'private',
				)
			);
			$this->go_to( PageRouter::space_url( $private ) );
			ob_start();
			( new PageRouter() )->dispatch_hub_template();
			ob_end_clean();
			$expect = array();
		} else {
			$expect = $this->render( $surface );
		}
		$this->head( true );

		// What SmartCrawl reads when it prints: its title filters, and its canonical meta (og:url) on the page.
		$doc_title = apply_filters( 'smartcrawl_get_meta_title', 'Members | Matrix Site' );
		$og_title  = apply_filters( 'smartcrawl_get_opengraph_title', 'Members | Matrix Site' );
		$x_title   = apply_filters( 'smartcrawl_get_twitter_title', 'Members | Matrix Site' );
		$og_url    = get_post_meta( (int) get_queried_object_id(), '_wds_canonical', true );

		if ( $own ) {
			$this->assertSame( $expect['doc_title'] . ' - Matrix Site', $doc_title, "$surface: title" );
			$this->assertSame( $expect['title'], $og_title, "$surface: og:title" );
			$this->assertSame( $expect['title'], $x_title, "$surface: twitter:title" );
			$this->assertSame( $expect['url'], $og_url, "$surface: og:url is the canonical" );
		} else {
			$this->assertSame( array( 'Members | Matrix Site', 'Members | Matrix Site', 'Members | Matrix Site' ), array( $doc_title, $og_title, $x_title ), "$surface: SmartCrawl's titles" );
			$this->assertSame( '', $og_url, "$surface: SmartCrawl's og:url" );
		}
	}

	/**
	 * @return array<string,array{0:string,1:bool}>
	 */
	public static function smartcrawl_surfaces(): array {
		return array(
			'public profile'          => array( 'profile', true ),
			'open space'              => array( 'space', true ),
			'profile hidden (noindex)' => array( 'profile_opted_out', false ),
			'profile only me (noindex)' => array( 'profile_private', false ),
			'private space'           => array( 'private_space', false ),
			'members page'            => array( 'hub_root', false ),
			'WordPress page'          => array( 'wp_page', false ),
		);
	}

	/**
	 * @return array<string,array{0:string}>
	 */
	public static function noindex_surfaces(): array {
		return array(
			'profile_opted_out'   => array( 'profile_opted_out' ),
			'profile_private'     => array( 'profile_private' ),
			'profile_followers'   => array( 'profile_followers' ),
			'profile_connections' => array( 'profile_connections' ),
			'search'              => array( 'search' ),
		);
	}

	/**
	 * @return array<string,array{0:string}>
	 */
	public static function other_plugin_surfaces(): array {
		return array(
			'profile'           => array( 'profile' ),
			'profile_opted_out' => array( 'profile_opted_out' ),
			'space'             => array( 'space' ),
			'post'              => array( 'post' ),
			'hub_root'          => array( 'hub_root' ),
		);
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
			'The SEO Framework'  => array( "define( 'THE_SEO_FRAMEWORK_VERSION', '99.0' );", true ),
			'Slim SEO'           => array( "define( 'SLIM_SEO_VER', '99.0' );", true ),
			// Any other SEO plugin: BuddyNext prints, but never a tag it already printed (test_another_seo_plugin_*).
			'SmartCrawl'         => array( "define( 'SMARTCRAWL_VERSION', '99.0' );", false ),
		);
	}
}
