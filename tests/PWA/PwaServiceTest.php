<?php
/**
 * Tests for the BuddyNext PWA service.
 *
 * @package BuddyNext\Tests\PWA
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\PWA;

use BuddyNext\PWA\PwaService;

/**
 * Verifies manifest output and service worker registration.
 *
 * @covers \BuddyNext\PWA\PwaService
 */
class PwaServiceTest extends \WP_UnitTestCase {

	/**
	 * System under test.
	 *
	 * @var PwaService
	 */
	private PwaService $pwa;

	/**
	 * Create a fresh instance before each test.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->pwa = new PwaService();
	}

	/**
	 * init() attaches the wp_head hook.
	 */
	public function test_init_adds_wp_head_hook(): void {
		$this->pwa->init();
		$this->assertNotFalse(
			has_action( 'wp_head', array( $this->pwa, 'output_manifest_link' ) )
		);
	}

	/**
	 * init() registers the manifest REST route.
	 */
	public function test_init_adds_rest_api_init_hook(): void {
		$this->pwa->init();
		$this->assertNotFalse(
			has_action( 'rest_api_init', array( $this->pwa, 'register_routes' ) )
		);
	}

	/**
	 * get_manifest() returns an array.
	 */
	public function test_get_manifest_returns_array(): void {
		$manifest = $this->pwa->get_manifest();
		$this->assertIsArray( $manifest );
	}

	/**
	 * get_manifest() includes required PWA keys.
	 */
	public function test_get_manifest_has_required_keys(): void {
		$manifest = $this->pwa->get_manifest();
		foreach ( array( 'name', 'short_name', 'start_url', 'display', 'icons' ) as $key ) {
			$this->assertArrayHasKey( $key, $manifest );
		}
	}

	/**
	 * get_manifest() display is one of the standard values.
	 */
	public function test_get_manifest_display_is_valid(): void {
		$manifest = $this->pwa->get_manifest();
		$this->assertContains(
			$manifest['display'],
			array( 'standalone', 'fullscreen', 'minimal-ui', 'browser' )
		);
	}

	/**
	 * buddynext_pwa_manifest filter can override manifest values.
	 */
	public function test_filter_can_override_manifest(): void {
		add_filter(
			'buddynext_pwa_manifest',
			function ( array $manifest ): array {
				$manifest['name'] = 'My Custom App';
				return $manifest;
			}
		);

		$manifest = $this->pwa->get_manifest();
		$this->assertEquals( 'My Custom App', $manifest['name'] );

		remove_all_filters( 'buddynext_pwa_manifest' );
	}

	/**
	 * output_manifest_link() emits a <link> tag.
	 */
	public function test_output_manifest_link_emits_link_tag(): void {
		ob_start();
		$this->pwa->output_manifest_link();
		$output = ob_get_clean();
		$this->assertStringContainsString( '<link rel="manifest"', $output );
	}

	/**
	 * get_service_worker_script() returns a non-empty string.
	 */
	public function test_get_service_worker_script_returns_string(): void {
		$script = $this->pwa->get_service_worker_script();
		$this->assertIsString( $script );
		$this->assertNotEmpty( $script );
	}

	/**
	 * The worker precaches the SHELL, not just "/".
	 *
	 * Precaching only "/" meant the single cached page rendered with 61 failed
	 * assets — a raw unstyled list of links. If this ever regresses, the offline
	 * page loses its styling and looks broken rather than deliberate.
	 *
	 * @return void
	 */
	public function test_service_worker_precaches_the_offline_shell(): void {
		$script = $this->pwa->get_service_worker_script();

		// Asserted via the service's own resolution rather than a hardcoded path:
		// rest_url() differs between pretty and plain permalinks, and pinning one
		// shape here would pass on the test site while missing the other.
		$this->assertStringContainsString( 'OFFLINE_URL', $script, 'The offline page must be precached.' );
		$this->assertMatchesRegularExpression(
			'/OFFLINE_URL = "[^"]*pwa[^"]*offline[^"]*"/',
			$script,
			'OFFLINE_URL must resolve to the offline route under either permalink style.'
		);
		$this->assertStringContainsString( 'bn-base.css', $script, 'Base tokens must be precached or the offline page is unstyled.' );
		$this->assertStringContainsString( 'bn-shell.css', $script );
	}

	/**
	 * Page HTML and REST responses are never cached.
	 *
	 * A community page is personalised. Storing rendered HTML would let one
	 * member's feed, notifications or DMs be replayed to whoever opens the browser
	 * next, and would present stale content as current. This is a privacy
	 * boundary, not a performance choice.
	 *
	 * @return void
	 */
	public function test_service_worker_never_caches_personalised_responses(): void {
		$script = $this->pwa->get_service_worker_script();

		/*
		 * Asserted through the injected path constants rather than literal
		 * `indexOf('/wp-json/')` matches, which is what this used to do.
		 *
		 * Those literals were the bug: a hardcoded leading "/wp-admin" only matches
		 * a site at the origin root, so on a subdirectory install the bail never
		 * fired and the worker cached wp-admin. Pinning the literal here meant this
		 * test PASSED against that bug and then FAILED against its fix — it was
		 * describing the implementation, not the boundary the docblock above claims.
		 *
		 * The boundary is: each of these paths is excluded, whatever the site's
		 * layout. ServiceWorkerAdminBailTest covers the subdirectory case itself.
		 */
		$this->assertStringContainsString( 'indexOf(REST_PATH)', $script, 'REST must be excluded from the worker.' );
		$this->assertStringContainsString( 'indexOf(ADMIN_PATH)', $script, 'wp-admin must never be intercepted.' );
		$this->assertStringContainsString( 'indexOf(LOGIN_PATH)', $script, 'The login screen must never be intercepted.' );
		// Not asserted as "wp-json": with plain permalinks rest_url() has no such
		// path and REST_PATH is "/", which the worker deliberately ignores in favour
		// of the rest_route query check. Asserting the literal would pin one
		// permalink setting.
		$this->assertStringContainsString( 'const REST_PATH', $script, 'REST_PATH must be injected.' );
		$this->assertStringContainsString( "REST_PATH !== '/'", $script, 'A path-less REST root must not bail on every request.' );
		// Wrapped in browserPath() so the worker encodes them the browser's way.
		$this->assertMatchesRegularExpression( '~ADMIN_PATH\s*=\s*(?:browserPath\()?"[^"]*wp-admin~', $script, 'ADMIN_PATH must point at the admin.' );
		$this->assertMatchesRegularExpression( '~LOGIN_PATH\s*=\s*(?:browserPath\()?"[^"]*wp-login~', $script, 'LOGIN_PATH must point at wp-login.php.' );

		// The navigate branch falls back to the OFFLINE page and nothing else: it
		// must not read a stored copy of the page that was requested.
		$navigate = substr( $script, (int) strpos( $script, "request.mode === 'navigate'" ) );
		$navigate = substr( $navigate, 0, (int) strpos( $navigate, 'Static sub-resources' ) );

		$this->assertStringContainsString( 'OFFLINE_URL', $navigate, 'A failed navigation must serve the offline page.' );
		$this->assertStringNotContainsString( 'cache.put', $navigate, 'A navigation response must never be written to the cache.' );
	}

	/**
	 * The redirect guards survive. They are what fixed the P1 outage.
	 *
	 * @return void
	 */
	public function test_service_worker_keeps_the_redirect_guards(): void {
		$script = $this->pwa->get_service_worker_script();

		$this->assertStringContainsString( 'bnCacheable', $script );
		$this->assertStringContainsString( 'response.redirected', $script, 'Redirected responses must still be rebuilt before caching.' );
		$this->assertStringContainsString( '.redirected', $script, 'Cached redirected responses must still be refused.' );
	}

	/**
	 * The runtime asset cache is bounded.
	 *
	 * Unbounded growth on a member's device gets the WHOLE origin evicted when
	 * storage runs low — including the shell that makes offline work at all.
	 *
	 * @return void
	 */
	public function test_asset_cache_is_capped(): void {
		$script = $this->pwa->get_service_worker_script();

		$this->assertStringContainsString( 'ASSET_CACHE_LIMIT', $script );
		$this->assertMatchesRegularExpression( '/ASSET_CACHE_LIMIT\s*=\s*\d+/', $script );
		$this->assertStringContainsString( 'bnTrim', $script );
	}

	/**
	 * Caches are version-keyed so a plugin update cannot serve stale assets.
	 *
	 * @return void
	 */
	public function test_caches_are_version_keyed_and_old_ones_purged(): void {
		$script = $this->pwa->get_service_worker_script();
		$version = defined( 'BUDDYNEXT_VERSION' ) ? BUDDYNEXT_VERSION : '1.0.0';

		$this->assertStringContainsString( 'buddynext-shell-' . $version, $script );
		$this->assertStringContainsString( 'buddynext-assets-own-' . $version, $script );
		$this->assertStringContainsString( 'caches.delete', $script, 'activate must purge caches from older versions.' );
	}

	/**
	 * The offline page is a real HTML document, styled, and honest about itself.
	 *
	 * @return void
	 */
	public function test_offline_page_is_a_styled_document(): void {
		$html = $this->pwa->get_offline_page();

		$this->assertStringStartsWith( '<!doctype html>', $html );
		$this->assertStringContainsString( 'bn-base.css', $html, 'Must link the precached tokens or it renders unstyled.' );
		$this->assertStringContainsString( 'data-bn-offline-retry', $html, 'Retry is wired by attribute, never inline script.' );
		$this->assertStringNotContainsString( 'onclick', $html, 'Inline handlers are a blocked pattern (ux-audit F2).' );
		$this->assertStringContainsString( get_bloginfo( 'name' ), $html, 'The member should see whose community this is.' );
	}

	/**
	 * The offline page carries the site's colour choice.
	 *
	 * Without this a dark community flashes a white page the moment the network
	 * drops, which reads as a different site rather than the same one offline.
	 *
	 * @return void
	 */
	public function test_offline_page_follows_the_site_theme(): void {
		update_option( 'buddynext_default_theme', 'dark' );
		$this->assertStringContainsString( 'data-bn-theme="dark"', $this->pwa->get_offline_page() );

		update_option( 'buddynext_default_theme', 'auto' );
		$this->assertStringContainsString( 'data-bn-theme="auto"', $this->pwa->get_offline_page() );

		// An unknown stored value must not reach the attribute verbatim.
		update_option( 'buddynext_default_theme', 'neon' );
		$this->assertStringContainsString( 'data-bn-theme="auto"', $this->pwa->get_offline_page() );

		delete_option( 'buddynext_default_theme' );
	}

	/**
	 * The shell list is filterable, so a theme can add its own stylesheet.
	 *
	 * @return void
	 */
	public function test_shell_assets_are_filterable(): void {
		add_filter(
			'buddynext_pwa_shell_assets',
			static function ( array $shell ): array {
				$shell[] = 'https://example.test/theme.css';
				return $shell;
			}
		);

		$this->assertStringContainsString( 'theme.css', $this->pwa->get_service_worker_script() );

		remove_all_filters( 'buddynext_pwa_shell_assets' );
	}

	/**
	 * The app is named after the community, so a blank Site Title (common when an
	 * SEO plugin owns titles) no longer blanks the name and blocks install
	 * (card 10436265906).
	 */
	public function test_manifest_is_named_after_the_community(): void {
		$saved = get_option( 'blogname' );
		update_option( 'blogname', '' );
		update_option( 'buddynext_site_name', 'Weesocio Community Hub' );

		$manifest = $this->pwa->get_manifest();

		update_option( 'blogname', $saved );
		delete_option( 'buddynext_site_name' );

		$this->assertSame( 'Weesocio Community Hub', $manifest['name'] );
		$this->assertSame( 'Weesocio', $manifest['short_name'] );
	}

	/**
	 * Manifest colours follow the owner's settings; an unset brand colour still gives
	 * a real colour, never an empty value or the unused sentinel blue.
	 *
	 * @dataProvider manifest_colours
	 *
	 * @param string|false $brand    buddynext_brand_color, false for unset.
	 * @param string|false $scheme   buddynext_default_theme, false for unset.
	 * @param string       $theme    Expected theme_color.
	 * @param string       $splash   Expected background_color.
	 */
	public function test_manifest_colours_follow_settings( $brand, $scheme, string $theme, string $splash ): void {
		delete_option( 'buddynext_brand_color' );
		delete_option( 'buddynext_default_theme' );
		if ( false !== $brand ) {
			update_option( 'buddynext_brand_color', $brand );
		}
		if ( false !== $scheme ) {
			update_option( 'buddynext_default_theme', $scheme );
		}

		$manifest = $this->pwa->get_manifest();

		delete_option( 'buddynext_brand_color' );
		delete_option( 'buddynext_default_theme' );

		$this->assertSame( $theme, $manifest['theme_color'] );
		$this->assertSame( $splash, $manifest['background_color'] );
	}

	/**
	 * Settings and the manifest colours they must give.
	 *
	 * @return array<string, array<int, string|false>>
	 */
	public function manifest_colours(): array {
		return array(
			'nothing set'    => array( false, false, '#176bc7', '#fbfbfd' ),
			'sentinel, auto' => array( '#0073aa', 'auto', '#176bc7', '#fbfbfd' ),
			'brand, light'   => array( '#ff6b6b', 'light', '#ff6b6b', '#fbfbfd' ),
			'brand, dark'    => array( '#ff6b6b', 'dark', '#ff6b6b', '#15161f' ),
			'no brand, dark' => array( false, 'dark', '#176bc7', '#15161f' ),
		);
	}

	/**
	 * The theme-color tag prints the filtered manifest colour, so the two cannot differ.
	 */
	public function test_meta_theme_color_matches_the_manifest(): void {
		$filter = static function ( array $manifest ): array {
			$manifest['theme_color'] = '#123456';
			return $manifest;
		};
		add_filter( 'buddynext_pwa_manifest', $filter );

		ob_start();
		$this->pwa->output_manifest_link();
		$head = (string) ob_get_clean();

		remove_filter( 'buddynext_pwa_manifest', $filter );

		$this->assertStringContainsString( '<meta name="theme-color" content="#123456">', $head );
		$this->assertStringContainsString( 'rel="manifest"', $head );
	}

	/**
	 * The manifest is revalidated, so switching the app off answers 404 at once
	 * instead of a cached 200 for an hour, like the worker and the offline page.
	 *
	 * @return void
	 */
	public function test_manifest_is_revalidated_not_cached_for_an_hour(): void {
		$headers = $this->pwa->rest_manifest()->get_headers();
		$this->assertSame( 'no-cache', $headers['Cache-Control'] ?? '' );
	}

	/**
	 * The name under the app icon reads as words.
	 *
	 * @dataProvider short_names
	 *
	 * @param string $name     Community name.
	 * @param string $expected Name under the icon.
	 * @return void
	 */
	public function test_the_short_name_is_cut_at_a_whole_word( string $name, string $expected ): void {
		$filter = static fn() => $name;
		add_filter( 'pre_option_blogname', $filter );
		$short = $this->pwa->get_manifest()['short_name'];
		remove_filter( 'pre_option_blogname', $filter );

		$this->assertSame( $expected, $short );
	}

	/**
	 * Community names and what fits under an icon.
	 *
	 * @return array<string, array{0:string,1:string}>
	 */
	public static function short_names(): array {
		return array(
			'several words'       => array( 'Larchford Quilting Guild', 'Larchford' ),
			'fits'                => array( 'Quilt Guild', 'Quilt Guild' ),
			'word ends at twelve' => array( 'Twelveletter Club', 'Twelveletter' ),
			'one long word'       => array( 'Quiltingneighbours', 'Quiltingneig' ),
			'no loose sign'       => array( 'Photography & Film', 'Photography' ),
			'accents'             => array( 'Élèves Étrangers', 'Élèves' ),
		);
	}

	/**
	 * The offline page takes the brand colour, and a new colour renews the stored copy.
	 *
	 * @return void
	 */
	public function test_the_offline_page_follows_the_brand_colour(): void {
		$name = fn() => preg_match( '/buddynext-shell-[\w.\-]+/', $this->pwa->get_service_worker_script(), $m ) ? $m[0] : '';

		update_option( 'buddynext_brand_color', '#4d7c0f' );
		$green = $name();
		$this->assertStringContainsString( '--bn-accent:#4d7c0f', $this->pwa->get_offline_page() );

		update_option( 'buddynext_brand_color', '#9d174d' );
		$this->assertStringContainsString( '--bn-accent:#9d174d', $this->pwa->get_offline_page() );
		$this->assertNotSame( $green, $name() );
	}
}
