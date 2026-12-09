<?php
/**
 * The social/canonical head contract.
 *
 * og:image must be something a third-party scraper can fetch anonymously.
 * BuddyNext's generated letter-avatars are data: URIs, which no platform
 * accepts — and the old code counted one as "has an image", so a text-only post
 * shipped an unloadable image AND claimed summary_large_image, rendering blank
 * (Basecamp 10181599620).
 *
 * @package BuddyNext\Tests
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Core;

use BuddyNext\Core\HeadMeta;
use WP_UnitTestCase;

/**
 * @covers \BuddyNext\Core\HeadMeta
 */
class HeadMetaTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		HeadMeta::reset();
	}

	public function tear_down(): void {
		HeadMeta::reset();
		remove_all_filters( 'buddynext_head_meta' );
		remove_all_filters( 'buddynext_head_meta_image' );
		parent::tear_down();
	}

	/**
	 * Render a descriptor and return the emitted head.
	 *
	 * @param array<string,mixed> $descriptor Descriptor.
	 * @return string
	 */
	private function render( array $descriptor ): string {
		HeadMeta::emit( $descriptor );
		ob_start();
		do_action( 'wp_head' );
		return (string) ob_get_clean();
	}

	/**
	 * The image contract: only absolute http(s) URLs survive.
	 */
	public function test_sanitize_image_rejects_everything_a_scraper_cannot_fetch(): void {
		$this->assertSame( '', HeadMeta::sanitize_image( 'data:image/svg+xml;base64,PHN2Zz48L3N2Zz4=' ), 'A data: URI is the exact bug — no platform fetches it.' );
		$this->assertSame( '', HeadMeta::sanitize_image( '/wp-content/uploads/a.png' ), 'A relative URL is not resolvable by a scraper.' );
		$this->assertSame( '', HeadMeta::sanitize_image( '//example.test/a.png' ), 'Protocol-relative is not safe to hand out.' );
		$this->assertSame( '', HeadMeta::sanitize_image( '' ) );

		$this->assertSame( 'https://example.test/a.png', HeadMeta::sanitize_image( 'https://example.test/a.png' ) );
		$this->assertSame( 'http://example.test/a.png', HeadMeta::sanitize_image( 'http://example.test/a.png' ) );
	}

	/**
	 * The ladder skips unusable rungs and takes the first real one.
	 */
	public function test_first_usable_image_walks_past_unusable_rungs(): void {
		$this->assertSame(
			'https://example.test/real.png',
			HeadMeta::first_usable_image(
				array(
					'',
					'data:image/svg+xml;base64,PHN2Zz48L3N2Zz4=',
					'https://example.test/real.png',
					'https://example.test/later.png',
				)
			)
		);

		$this->assertSame( '', HeadMeta::first_usable_image( array( '', 'data:image/png;base64,AAA' ) ) );
	}

	/**
	 * A data-URI image never reaches the page, and the card degrades honestly.
	 */
	public function test_data_uri_image_is_dropped_and_card_degrades_to_summary(): void {
		$out = $this->render(
			array(
				'url'   => 'https://example.test/p/1/',
				'title' => 'A post',
				'image' => 'data:image/svg+xml;base64,PHN2Zz48L3N2Zz4=',
			)
		);

		$this->assertStringNotContainsString( 'data:image', $out, 'A data URI must never be emitted as og:image.' );
		$this->assertStringContainsString( 'og:image', $out, 'The site fallback keeps the card from shipping imageless.' );
		$this->assertStringContainsString( '<meta name="twitter:card" content="summary" />', $out, 'A site logo fallback is not content and must not claim the wide card.' );
	}

	/**
	 * A real image is emitted and upgrades the card.
	 */
	public function test_real_image_emits_and_upgrades_the_card(): void {
		$out = $this->render(
			array(
				'url'   => 'https://example.test/p/1/',
				'title' => 'A post',
				'image' => 'https://example.test/photo.jpg',
			)
		);

		$this->assertStringContainsString( '<meta property="og:image" content="https://example.test/photo.jpg" />', $out );
		$this->assertStringContainsString( '<meta name="twitter:card" content="summary_large_image" />', $out );
	}

	/**
	 * Exactly one canonical and one og:title per response — duplicates are the
	 * failure mode that makes scrapers pick the wrong one.
	 */
	public function test_emits_exactly_one_canonical_and_title(): void {
		$out = $this->render(
			array(
				'url'   => 'https://example.test/spaces/design/',
				'title' => 'Design',
			)
		);

		$this->assertSame( 1, substr_count( $out, 'rel="canonical"' ) );
		$this->assertSame( 1, substr_count( $out, 'property="og:title"' ) );
	}

	/**
	 * A hub set as the static front page is canonical at the site root: its own
	 * slug 301s there, so pointing at it sends crawlers round a redirect
	 * (card 10343760220).
	 */
	public function test_front_page_hub_is_canonical_at_the_root(): void {
		$page = self::factory()->post->create( array( 'post_type' => 'page', 'post_name' => 'members' ) );
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $page );
		$this->go_to( home_url( '/' ) );
		$this->assertTrue( is_front_page() );

		$out = $this->render(
			array(
				'url'   => home_url( '/members/' ),
				'title' => 'Members',
			)
		);

		$this->assertStringContainsString( 'rel="canonical" href="' . home_url( '/' ) . '"', $out );
		$this->assertStringContainsString( 'property="og:url" content="' . home_url( '/' ) . '"', $out );
		$this->assertStringNotContainsString( '/members/"', $out );
	}

	/**
	 * Page N of a list is its own canonical, like any WordPress archive.
	 */
	public function test_paged_list_is_canonical_at_its_own_page(): void {
		$this->set_permalink_structure( '/%postname%/' );
		set_query_var( 'paged', 2 );
		$out = $this->render( array( 'url' => 'https://example.test/members/' ) );
		set_query_var( 'paged', 0 );

		$this->assertStringContainsString( 'rel="canonical" href="https://example.test/members/page/2/"', $out );
	}

	/**
	 * On a page-backed view core's rel_canonical() prints the tag; BuddyNext
	 * feeds it the surface URL instead of printing a second one.
	 */
	public function test_core_prints_the_only_canonical_on_a_page_backed_view(): void {
		$page = self::factory()->post->create( array( 'post_type' => 'page', 'post_name' => 'qa-page-backed' ) );
		$this->go_to( get_permalink( $page ) );
		$this->assertTrue( is_singular() );

		$out = $this->render( array( 'url' => 'https://example.test/members/alice/' ) );

		$this->assertSame( 1, substr_count( $out, 'rel="canonical"' ), $out );
		$this->assertStringContainsString( 'https://example.test/members/alice/', $out );
	}

	/**
	 * With an SEO plugin active BuddyNext prints no canonical of its own and
	 * hands the URL to the plugin's filter.
	 */
	public function test_seo_plugin_owns_the_canonical(): void {
		add_filter( 'buddynext_seo_plugin_active', '__return_true' );
		$out = $this->render( array( 'url' => 'https://example.test/spaces/design/' ) );
		$yoast = apply_filters( 'wpseo_canonical', 'https://example.test/spaces/' );
		remove_filter( 'buddynext_seo_plugin_active', '__return_true' );

		$this->assertSame( 0, substr_count( $out, 'rel="canonical"' ) );
		$this->assertSame( 'https://example.test/spaces/design/', $yoast );
	}

	/**
	 * With an SEO plugin active, it prints the only set of description, Open Graph
	 * and Twitter tags. BuddyNext removes none of its output and prints none of its
	 * own; an item's values reach it through its filters, and Rank Math is reset so
	 * it rebuilds its canonical with them (it caches at `wp`, before routing).
	 */
	public function test_seo_plugin_prints_the_social_tags_with_the_items_values(): void {
		if ( ! class_exists( '\\RankMath\\Paper\\Paper' ) ) {
			eval( 'namespace RankMath\\Paper; class Paper { public static int $resets = 0; public static function reset(): void { self::$resets++; } }' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- test double for an absent plugin.
		}
		$resets = \RankMath\Paper\Paper::$resets;
		add_action( 'rank_math/opengraph/facebook', '__return_true' );
		add_filter( 'buddynext_seo_plugin_active', '__return_true' );

		$out = $this->render(
			array(
				'url'         => 'https://example.test/members/alice/',
				'title'       => 'Alice',
				'description' => 'Trail runner.',
				'image'       => 'https://example.test/alice.jpg',
				'type'        => 'profile',
				'item'        => true,
			)
		);
		$images = new class() {
			/** @var string[] */
			public array $urls = array();
			public function add_image_by_url( string $url ): void {
				$this->urls[] = $url;
			}
		};
		$returned = apply_filters( 'wpseo_add_opengraph_images', $images );
		remove_filter( 'buddynext_seo_plugin_active', '__return_true' );

		$this->assertNotFalse( has_action( 'rank_math/opengraph/facebook', '__return_true' ), 'Rank Math social output must stay.' );
		$this->assertSame( 0, preg_match( '/og:|twitter:|name="description"|rel="canonical"/', $out ), $out );
		$this->assertSame( 'https://example.test/members/alice/', apply_filters( 'rank_math/frontend/canonical', 'https://example.test/members/' ) );
		$this->assertSame( 'https://example.test/members/alice/', apply_filters( 'wpseo_opengraph_url', 'https://example.test/members/' ) );
		$this->assertSame( 'Alice', apply_filters( 'wpseo_opengraph_title', 'Members' ) );
		$this->assertSame( 'Alice', apply_filters( 'rank_math/opengraph/twitter/twitter_title', 'Members' ) );
		$this->assertSame( 'Trail runner.', apply_filters( 'rank_math/frontend/description', 'Hub page.' ) );
		$this->assertSame( 'profile', apply_filters( 'wpseo_opengraph_type', 'article' ) );
		$this->assertSame( $images, $returned, 'Yoast reuses the container the filter returns.' );
		$this->assertSame( array( 'https://example.test/alice.jpg' ), $images->urls );
		$this->assertSame( $resets + 1, \RankMath\Paper\Paper::$resets, 'Rank Math keeps the canonical it cached at `wp`.' );

		// Rank Math: an extensionless image (a Gravatar) must arrive through its image filter, unvalidated.
		$rank_math = new class() {
			/** @var array<int,array<string,string>> */
			public array $added = array();
			public function add_image( string $attachment = '' ): void {
				$url = (string) apply_filters( 'rank_math/opengraph/facebook/image', $attachment );
				$this->added[] = (array) apply_filters( 'rank_math/opengraph/facebook/image_array', array( 'url' => $url, 'validated' => $url === $attachment ? 'yes' : 'no' ) );
			}
		};
		do_action( 'rank_math/opengraph/facebook/add_images', $rank_math );
		$this->assertSame( array( array( 'alt' => 'Alice', 'url' => 'https://example.test/alice.jpg', 'validated' => 'no' ) ), $rank_math->added );
		$this->assertSame( 'hub.jpg', apply_filters( 'rank_math/opengraph/facebook/image', 'hub.jpg' ), 'The hub page image is left alone.' );
	}

	/**
	 * A hub root keeps the SEO plugin's own description and social values; only the URL is BuddyNext's.
	 */
	public function test_seo_plugin_keeps_its_values_on_a_hub_root(): void {
		add_filter( 'buddynext_seo_plugin_active', '__return_true' );
		$this->render( array( 'url' => 'https://example.test/members/', 'title' => 'Members', 'description' => 'All members.' ) );
		remove_filter( 'buddynext_seo_plugin_active', '__return_true' );

		$this->assertSame( 'Owner title', apply_filters( 'wpseo_opengraph_title', 'Owner title' ) );
		$this->assertSame( 'Owner text', apply_filters( 'wpseo_metadesc', 'Owner text' ) );
	}

	/**
	 * When the site hands every tag to its SEO plugin, the plugin's social tags stay.
	 */
	public function test_seo_plugin_keeps_social_tags_when_buddynext_steps_back(): void {
		add_filter( 'buddynext_head_meta', '__return_empty_array' );
		add_action( 'rank_math/opengraph/facebook', '__return_true' );

		$this->render( array( 'url' => 'https://example.test/members/alice/', 'title' => 'Alice' ) );
		do_action( 'rank_math/head' );

		$this->assertNotFalse( has_action( 'rank_math/opengraph/facebook' ) );
	}

	/**
	 * A second surface cannot describe the same response.
	 */
	public function test_first_descriptor_wins(): void {
		HeadMeta::emit( array( 'url' => 'https://example.test/first/', 'title' => 'First' ) );
		HeadMeta::emit( array( 'url' => 'https://example.test/second/', 'title' => 'Second' ) );

		ob_start();
		do_action( 'wp_head' );
		$out = (string) ob_get_clean();

		$this->assertStringContainsString( 'First', $out );
		$this->assertStringNotContainsString( 'Second', $out );
		$this->assertSame( 1, substr_count( $out, 'rel="canonical"' ) );
	}

	/**
	 * noindex is emitted for restricted surfaces.
	 */
	public function test_noindex_is_emitted_when_requested(): void {
		$out = $this->render(
			array(
				'url'     => 'https://example.test/spaces/secret/',
				'title'   => 'Secret',
				'noindex' => true,
			)
		);

		// One robots tag: core's wp_robots, which HeadMeta::force_noindex() feeds.
		$this->assertSame( 1, preg_match_all( '/<meta name=[\'"]robots[\'"]/', $out ) );
		$this->assertMatchesRegularExpression( '/<meta name=[\'"]robots[\'"] content=[\'"][^\'"]*noindex, nofollow/', $out );
	}

	/**
	 * The whole head can be suppressed by a site that wants its SEO plugin to
	 * own every tag.
	 */
	public function test_head_can_be_suppressed_by_filter(): void {
		add_filter( 'buddynext_head_meta', '__return_empty_array' );

		$out = $this->render( array( 'url' => 'https://example.test/p/1/', 'title' => 'A post' ) );

		$this->assertStringNotContainsString( 'og:title', $out );
		$this->assertStringNotContainsString( 'rel="canonical"', $out );
	}

	/**
	 * Descriptions are collapsed and truncated to the card budget.
	 */
	public function test_description_is_plain_and_truncated(): void {
		$long = HeadMeta::prepare_description( '<p>Hello   <strong>world</strong></p>' . str_repeat( ' word', 100 ) );

		$this->assertStringNotContainsString( '<', $long );
		$this->assertLessThanOrEqual( 160, mb_strlen( $long ) );
		$this->assertStringStartsWith( 'Hello world', $long );
	}

	/**
	 * SVG fetches fine and still renders a blank card on Facebook, LinkedIn and
	 * X — the exact failure this class exists to prevent, one layer down.
	 */
	public function test_svg_is_rejected_because_platforms_do_not_render_it(): void {
		$this->assertSame( '', HeadMeta::sanitize_image( 'https://example.test/logo.svg' ) );
		$this->assertSame( '', HeadMeta::sanitize_image( 'https://example.test/logo.SVG' ) );
		$this->assertSame( '', HeadMeta::sanitize_image( 'https://example.test/logo.svgz' ) );
		$this->assertSame( 'https://example.test/logo.png', HeadMeta::sanitize_image( 'https://example.test/logo.png' ) );
	}

	/**
	 * Nothing ships blank: with no descriptor values at all, a complete card is
	 * still produced from what the site is known to have.
	 */
	public function test_bare_descriptor_still_produces_a_complete_card(): void {
		$out = $this->render( array( 'url' => 'https://example.test/anything/' ) );

		$this->assertStringContainsString( 'og:title', $out, 'Title falls back to the community name.' );
		$this->assertStringContainsString( 'og:image', $out, 'Image falls back through site icon, logo, then the bundled PWA icon.' );
		$this->assertStringContainsString( 'twitter:card', $out );
		$this->assertSame( 1, substr_count( $out, 'rel="canonical"' ) );
	}
}
