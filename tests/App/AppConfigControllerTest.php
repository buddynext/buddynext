<?php
/**
 * Tests for the mobile app's bootstrap config endpoint.
 *
 * @package BuddyNext\Tests\App
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\App;

/**
 * GET /buddynext/v1/app/config — the handshake a native client makes first.
 *
 * @covers \BuddyNext\App\AppConfigController
 */
class AppConfigControllerTest extends \WP_UnitTestCase {

	/**
	 * The route under test.
	 *
	 * @var string
	 */
	private string $route = '/buddynext/v1/app/config';

	/**
	 * Clear any branding a previous test set.
	 *
	 * Routes are NOT registered here: REST\Router wires this controller on
	 * rest_api_init, and rest_get_server() fires that. Registering by hand would
	 * both duplicate the plugin's own wiring and trip core's "routes must be
	 * registered on rest_api_init" notice — and it would test a route the plugin
	 * never actually serves.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();
		delete_option( 'buddynext_brand_color' );
		delete_option( 'buddynext_default_theme' );
		delete_option( 'buddynext_logo_url' );
		remove_all_filters( 'buddynext_app_config' );
	}

	/**
	 * The plugin's own Router serves the route — not a hand-registered copy.
	 *
	 * @return void
	 */
	public function test_route_is_registered_by_the_plugin(): void {
		$this->assertArrayHasKey(
			'/buddynext/v1/app/config',
			rest_get_server()->get_routes( 'buddynext/v1' ),
			'REST\Router must wire the controller, or the app has no bootstrap on a real site.'
		);
	}

	/**
	 * The theme's logo stands in until the owner uploads one under Appearance.
	 *
	 * @return void
	 */
	public function test_the_themes_logo_is_sent_until_the_owner_sets_one(): void {
		$logo_url = static fn(): string => rest_do_request( new \WP_REST_Request( 'GET', '/buddynext/v1/app/config' ) )->get_data()['branding']['logo_url'];
		$this->assertSame( '', $logo_url() );

		$logo = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/test-image.jpg' );
		set_theme_mod( 'custom_logo', $logo );
		$this->assertNotEmpty( $logo_url() );
		$this->assertSame( wp_get_attachment_image_url( $logo, 'medium' ), $logo_url() );

		update_option( 'buddynext_logo_url', 'https://example.org/own.png' );
		$this->assertSame( 'https://example.org/own.png', $logo_url() );
	}

	/**
	 * The site's marks: Site Icon, light logo (Custom Logo) and the theme's dark logo (Reign's setting, then the filter).
	 *
	 * @return void
	 */
	public function test_branding_sends_site_icon_and_light_and_dark_logos(): void {
		$branding = static fn(): array => rest_do_request( new \WP_REST_Request( 'GET', '/buddynext/v1/app/config' ) )->get_data()['branding'];
		$logo     = self::factory()->attachment->create_object( 'logo.png', 0, array( 'post_mime_type' => 'image/png' ) );
		$dark     = self::factory()->attachment->create_object( 'logo-dark.png', 0, array( 'post_mime_type' => 'image/png' ) );
		$icon     = static fn(): string => 'https://example.test/icon-512.png';
		add_filter( 'get_site_icon_url', $icon );
		set_theme_mod( 'custom_logo', $logo );
		set_theme_mod( 'reign_dark_mode_logo', $dark );

		$sent = $branding();
		$this->assertSame( 'https://example.test/icon-512.png', $sent['site_icon_url'] );
		$this->assertSame( wp_get_attachment_url( $logo ), $sent['logo_light_url'] );
		$this->assertSame( wp_get_attachment_url( $dark ), $sent['logo_dark_url'], 'Reign stores its dark logo as an attachment id.' );

		$other = static fn(): string => 'https://example.test/other-theme-dark.png';
		add_filter( 'buddynext_app_dark_logo_url', $other );
		$sent = $branding();
		remove_filter( 'buddynext_app_dark_logo_url', $other );
		remove_filter( 'get_site_icon_url', $icon );
		remove_theme_mods();
		$this->assertSame( 'https://example.test/other-theme-dark.png', $sent['logo_dark_url'] );
	}

	/**
	 * The owner's own Appearance logo is the light logo, and no dark logo is sent.
	 *
	 * @return void
	 */
	public function test_owners_own_logo_is_the_light_logo_with_no_dark_logo(): void {
		set_theme_mod( 'custom_logo', self::factory()->attachment->create_object( 'logo.png', 0, array( 'post_mime_type' => 'image/png' ) ) );
		set_theme_mod( 'reign_dark_mode_logo', 'https://example.test/reign-dark.png' );
		update_option( 'buddynext_logo_url', 'https://example.test/own-logo.png' );

		$sent = rest_do_request( new \WP_REST_Request( 'GET', '/buddynext/v1/app/config' ) )->get_data()['branding'];
		remove_theme_mods();
		$this->assertSame( 'https://example.test/own-logo.png', $sent['logo_url'] );
		$this->assertSame( 'https://example.test/own-logo.png', $sent['logo_light_url'] );
		$this->assertSame( '', $sent['logo_dark_url'] );
	}

	/**
	 * Tear down filters so one test cannot leak a config into the next.
	 *
	 * @return void
	 */
	public function tear_down(): void {
		remove_all_filters( 'buddynext_app_config' );
		remove_all_filters( 'buddynext_min_app_version' );
		remove_all_filters( 'buddynext_app_legal' );
		delete_option( 'buddynext_terms_page_id' );
		delete_option( 'buddynext_email_reply_to' );
		parent::tear_down();
	}

	/**
	 * Dispatch the route and return the payload.
	 *
	 * @return array<string,mixed>
	 */
	private function get_config(): array {
		$response = rest_get_server()->dispatch( new \WP_REST_Request( 'GET', $this->route ) );

		$this->assertSame( 200, $response->get_status() );

		return (array) $response->get_data();
	}

	/**
	 * The config exposes the site's time contract so the app can render
	 * timestamps in the owner's WordPress timezone (self-hosted, not per-device).
	 *
	 * @return void
	 */
	public function test_config_exposes_the_site_time_contract(): void {
		update_option( 'timezone_string', 'Asia/Kolkata' );
		update_option( 'gmt_offset', 5.5 );

		$time = $this->get_config()['time'] ?? null;

		$this->assertIsArray( $time );
		$this->assertSame( 'Asia/Kolkata', $time['site_timezone'] );
		$this->assertSame( 5.5, $time['gmt_offset'] );
		// server_utc is UTC ISO-8601 with a Z suffix (the transport format).
		$this->assertMatchesRegularExpression(
			'/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/',
			(string) $time['server_utc']
		);

		delete_option( 'timezone_string' );
		delete_option( 'gmt_offset' );
	}

	/**
	 * Readable with no session at all.
	 *
	 * The app reads this before it has credentials — to theme the sign-in screen,
	 * and to say "this site doesn't have the app" without asking anyone to log in.
	 *
	 * @return void
	 */
	public function test_is_public(): void {
		wp_set_current_user( 0 );

		$data = $this->get_config();

		$this->assertArrayHasKey( 'app_enabled', $data );
	}

	/**
	 * The whole point of the endpoint: 200, not 404.
	 *
	 * A Pro-only route would 404 on a free site, which the app cannot tell apart
	 * from a wrong URL, a firewall, or a site that is not BuddyNext. Answering
	 * honestly is what lets the app say "this community doesn't have the app"
	 * instead of "something went wrong".
	 *
	 * @return void
	 */
	public function test_free_site_answers_200_with_app_disabled_rather_than_404(): void {
		$response = rest_get_server()->dispatch( new \WP_REST_Request( 'GET', $this->route ) );

		$this->assertSame( 200, $response->get_status(), 'A free site must answer, not 404.' );
		$this->assertFalse( $response->get_data()['app_enabled'] );
	}

	/**
	 * Fail closed, and strictly.
	 *
	 * The app unlocks on === true. A truthy-but-not-true value must not read as
	 * yes, or a site could unlock the app by accident.
	 *
	 * @return void
	 */
	public function test_app_enabled_is_false_without_pro(): void {
		$data = $this->get_config();

		$this->assertFalse( $data['app_enabled'] );
		$this->assertNotSame( 1, $data['app_enabled'], 'app_enabled must be a strict bool, not truthy.' );
	}

	/**
	 * Pro's seam. Free ships the door; this proves it opens.
	 *
	 * @return void
	 */
	public function test_pro_can_flip_app_enabled_through_the_filter(): void {
		add_filter( 'buddynext_app_enabled', '__return_true' );

		$this->assertNull( $this->get_config()['disabled'] );
		$this->assertTrue( $this->get_config()['app_enabled'] );
		remove_filter( 'buddynext_app_enabled', '__return_true' );
	}

	/**
	 * An unset accent stays unset.
	 *
	 * Appearance treats empty as "inherit the theme's palette" — it is opt-in. If
	 * this defaulted to a colour, every site that never chose a brand would ship
	 * the app in a colour its owner never picked.
	 *
	 * @return void
	 */
	/**
	 * app_name is the owner's own name, '' when none: a stored copy of the Site Title (the old pre-filled field) is
	 * none, so the app follows a later Site Title change. The Site Title travels as site_name.
	 */
	public function test_app_name_is_empty_until_the_owner_names_the_community(): void {
		update_option( 'blogname', 'Harbour Site' );
		$name = static function (): array {
			$b = rest_do_request( new \WP_REST_Request( 'GET', '/buddynext/v1/app/config' ) )->get_data()['branding'];
			return array( $b['app_name'], $b['site_name'] ?? null );
		};

		delete_option( 'buddynext_site_name' );
		$this->assertSame( array( '', 'Harbour Site' ), $name(), 'Nothing saved: no app name.' );

		update_option( 'buddynext_site_name', 'Harbour Site' );
		$this->assertSame( array( '', 'Harbour Site' ), $name(), 'A stored copy of the Site Title is not a name.' );
		$this->assertSame( 'Harbour Site', buddynext_site_name(), 'The website shows the same name as before.' );

		update_option( 'buddynext_site_name', 'Harbour Club' );
		$this->assertSame( array( 'Harbour Club', 'Harbour Site' ), $name() );
		delete_option( 'buddynext_site_name' );
	}

	/**
	 * Settings > General shows the field empty with the Site Title as its hint, so a save stores no copy of it.
	 */
	public function test_community_name_field_is_empty_with_the_site_title_as_placeholder(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		update_option( 'blogname', 'Harbour Site' );
		update_option( 'buddynext_site_name', 'Harbour Site' );
		ob_start();
		( new \ReflectionMethod( \BuddyNext\Admin\Settings::class, 'render_tab_general' ) )->invoke( new \BuddyNext\Admin\Settings() );
		$html = (string) ob_get_clean();
		delete_option( 'buddynext_site_name' );

		$this->assertMatchesRegularExpression( '/name="buddynext_site_name"\s+value=""\s+placeholder="Harbour Site"/', $html );
	}

	public function test_unset_accent_is_emitted_empty_not_defaulted(): void {
		$data = $this->get_config();

		$this->assertSame( '', $data['branding']['accent_color'] );
	}

	/**
	 * The legacy default means the same as unset.
	 *
	 * Appearance's own rule (`Theme/Appearance.php`): empty OR #0073aa means the
	 * owner never chose, so the theme palette stands. The app must see the same
	 * absence the web does.
	 *
	 * @return void
	 */
	public function test_legacy_default_accent_is_treated_as_unset(): void {
		update_option( 'buddynext_brand_color', '#0073aa' );

		$this->assertSame( '', $this->get_config()['branding']['accent_color'] );
	}

	/**
	 * A real accent is passed through.
	 *
	 * @return void
	 */
	public function test_accent_is_emitted_when_set(): void {
		update_option( 'buddynext_brand_color', '#7C3AED' );

		$this->assertSame( '#7C3AED', $this->get_config()['branding']['accent_color'] );
	}

	/**
	 * Junk in the option must not reach the app.
	 *
	 * @return void
	 */
	public function test_malformed_accent_is_sanitized_away(): void {
		update_option( 'buddynext_brand_color', 'javascript:alert(1)' );

		$this->assertSame( '', $this->get_config()['branding']['accent_color'] );
	}

	/**
	 * The scheme default is tri-state and must survive as one.
	 *
	 * 'auto' means follow the device, which is what the web does for a visitor who
	 * has not chosen. Collapsing it to light would open the app light on a site
	 * whose owner set dark.
	 *
	 * @return void
	 */
	public function test_color_scheme_default_is_auto_when_unset(): void {
		$this->assertSame( 'auto', $this->get_config()['branding']['color_scheme_default'] );
	}

	/**
	 * A dark default reaches the app.
	 *
	 * @return void
	 */
	public function test_color_scheme_default_honours_a_dark_site(): void {
		update_option( 'buddynext_default_theme', 'dark' );

		$this->assertSame( 'dark', $this->get_config()['branding']['color_scheme_default'] );
	}

	/**
	 * An unknown scheme falls back to auto, not to a guess.
	 *
	 * @return void
	 */
	public function test_unknown_color_scheme_falls_back_to_auto(): void {
		update_option( 'buddynext_default_theme', 'sepia' );

		$this->assertSame( 'auto', $this->get_config()['branding']['color_scheme_default'] );
	}

	/**
	 * Flags come from the registry, so the app sees what the site resolves.
	 *
	 * @return void
	 */
	public function test_features_reflect_the_registry(): void {
		$features = $this->get_config()['features'];

		$this->assertIsArray( $features );
		$this->assertArrayHasKey( 'feed', $features );
		$this->assertTrue( $features['feed'], 'feed is mandatory and must resolve true.' );
		$this->assertArrayHasKey( 'webhooks', $features );
		$this->assertFalse( $features['webhooks'], 'webhooks is opt-in and off by default.' );
	}

	/**
	 * Integration bridges are NOT reported in the features payload.
	 *
	 * Bridges gate on the Integrations toggle, not the Features tab, so they are
	 * not FeatureRegistry entries and never appear in /app/config features. The app
	 * reads them from the sibling `integrations` block instead, which carries the
	 * owner's nav toggle and the partner's version.
	 *
	 * @return void
	 */
	public function test_bridges_are_not_in_the_features_payload(): void {
		$features = $this->get_config()['features'];

		foreach ( array( 'career_board', 'jetonomy', 'gamification', 'wpmediaverse' ) as $bridge ) {
			$this->assertArrayNotHasKey(
				$bridge,
				$features,
				"{$bridge} is a bridge, not a feature — it must not appear in the features payload."
			);
		}
	}

	/**
	 * The version floor fails OPEN.
	 *
	 * The asymmetry with app_enabled is deliberate: a licence gate that fails open
	 * leaks revenue, but a version gate that fails closed walls off a whole
	 * community behind an update that may not exist.
	 *
	 * @return void
	 */
	public function test_min_app_version_defaults_to_the_constant(): void {
		$this->assertSame( \BuddyNext\App\AppConfigController::MIN_APP_VERSION, $this->get_config()['min_app_version'] );
		$this->assertSame( '1.0.0', \BuddyNext\App\AppConfigController::MIN_APP_VERSION, 'The default floor is the first store release, so it walls off no one.' );
	}

	/**
	 * A site can set a floor.
	 *
	 * @return void
	 */
	public function test_min_app_version_is_filterable(): void {
		add_filter( 'buddynext_min_app_version', static fn(): string => '1.2.0' );

		$this->assertSame( '1.2.0', $this->get_config()['min_app_version'] );
	}

	/**
	 * The contract version is present so the app can refuse a payload it does not
	 * understand rather than guess at moved semantics.
	 *
	 * @return void
	 */
	public function test_contract_version_is_emitted(): void {
		$this->assertSame( 1, $this->get_config()['contract_version'] );
	}

	/**
	 * The legal block always has its shape, so the app can rely on the keys.
	 *
	 * @return void
	 */
	public function test_legal_block_shape_is_stable(): void {
		$legal = $this->get_config()['legal'];

		foreach ( array( 'privacy_url', 'terms_url', 'eula_url', 'guidelines_url', 'abuse_contact' ) as $key ) {
			$this->assertArrayHasKey( $key, $legal );
			$this->assertIsString( $legal[ $key ] );
		}
	}

	/**
	 * Terms resolve from the page the registration form already links.
	 *
	 * @return void
	 */
	public function test_terms_url_resolves_from_the_terms_page(): void {
		$page_id = self::factory()->post->create( array( 'post_type' => 'page' ) );
		update_option( 'buddynext_terms_page_id', $page_id );

		$this->assertSame( get_permalink( $page_id ), $this->get_config()['legal']['terms_url'] );

		delete_option( 'buddynext_terms_page_id' );
	}

	/**
	 * The viewer-state ceiling is knowable.
	 *
	 * The route silently truncates over 100 ids, so the app has to be told the
	 * number rather than discover it as cards rendering un-reacted.
	 *
	 * @return void
	 */
	public function test_limits_expose_the_viewer_state_ceiling(): void {
		$this->assertSame( 100, $this->get_config()['limits']['viewer_state_max_ids'] );
	}

	/**
	 * The app is told the numbers the server enforces, and the owner's note switch.
	 *
	 * @return void
	 */
	public function test_limits_carry_the_note_and_username_rules(): void {
		$limits = $this->get_config()['limits'];
		$this->assertSame( 280, $limits['connect_note_max_length'] );
		$this->assertFalse( $limits['connect_note_ask'] );
		$this->assertSame( \BuddyNext\Profile\Handle::MIN_LENGTH, $limits['username_min_length'] );
		$this->assertSame( \BuddyNext\Profile\Handle::MAX_LENGTH, $limits['username_max_length'] );

		update_option( 'buddynext_connection_require_note', '1' );
		add_filter( 'buddynext_connect_note_max_length', static fn() => 900 );
		add_filter( 'buddynext_handle_length_bounds', static fn() => array( 5, 12 ) );
		$limits = $this->get_config()['limits'];
		$this->assertSame( 280, $limits['connect_note_max_length'], 'A filter cannot promise more than the server keeps.' );
		$this->assertTrue( $limits['connect_note_ask'] );
		$this->assertSame( array( 5, 12 ), array( $limits['username_min_length'], $limits['username_max_length'] ) );
	}

	/**
	 * The composer block carries the viewer's article provider: the WordPress
	 * editor for a member who can use it, null for a guest or a subscriber.
	 *
	 * @return void
	 */
	public function test_posting_carries_the_article_provider(): void {
		$this->assertArrayHasKey( 'article_provider', $this->get_config()['posting'] );
		$this->assertNull( $this->get_config()['posting']['article_provider'], 'Guest.' );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertNull( $this->get_config()['posting']['article_provider'], 'Subscriber, no provider.' );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$provider = $this->get_config()['posting']['article_provider'];
		$this->assertSame( \BuddyNext\Feed\ArticleProvider::for_user( get_current_user_id() ), array_diff_key( $provider, array( 'counts' => true ) ) );
		$this->assertTrue( $provider['can_write'] );
	}

	/**
	 * The composer controls follow the web composer: only an admin may gate a main-feed post,
	 * scheduling follows its feature, and the file limit follows the owner's filter.
	 *
	 * @return void
	 */
	public function test_posting_says_what_the_viewer_may_use(): void {
		$guest = $this->get_config()['posting'];
		$this->assertFalse( $guest['can_schedule'], 'Guest.' );
		$this->assertFalse( $guest['can_members_only'], 'Guest.' );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$member = $this->get_config()['posting'];
		$this->assertTrue( $member['can_schedule'], 'Member, feature on.' );
		$this->assertFalse( $member['can_members_only'], 'Member.' );
		$this->assertSame( \BuddyNext\Feed\PostService::max_media_per_post(), $member['media_max_count'] );

		$ten = static fn() => 10;
		add_filter( 'buddynext_max_media_per_post', $ten );
		$this->assertSame( 10, $this->get_config()['posting']['media_max_count'] );
		remove_filter( 'buddynext_max_media_per_post', $ten );

		$saved = get_option( 'buddynext_features', array() );
		update_option( 'buddynext_features', array_merge( (array) $saved, array( 'scheduled-posts' => false ) ) );
		$this->assertFalse( $this->get_config()['posting']['can_schedule'], 'Feature off.' );
		update_option( 'buddynext_features', $saved );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertTrue( $this->get_config()['posting']['can_members_only'], 'Admin.' );
	}

	/**
	 * The app gets the composer counts with the provider for a writer, and no
	 * provider (no links, no counts) for anyone who cannot write.
	 *
	 * @return void
	 */
	public function test_article_provider_counts_per_persona(): void {
		$writer = self::factory()->user->create( array( 'role' => 'author' ) );
		self::factory()->post->create(
			array(
				'post_author' => $writer,
				'post_status' => 'draft',
			)
		);
		self::factory()->post->create(
			array(
				'post_author' => $writer,
				'post_status' => 'private',
			)
		);
		$pending = self::factory()->post->create(
			array(
				'post_author' => $writer,
				'post_status' => 'pending',
			)
		);
		self::factory()->post->create(
			array(
				'post_author' => $writer,
				'post_status' => 'future',
				'post_date'   => gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ),
			)
		);

		wp_set_current_user( $writer );
		$provider = $this->get_config()['posting']['article_provider'];
		$this->assertIsArray( $provider );
		$this->assertTrue( $provider['can_write'] );
		$this->assertSame( admin_url( 'edit.php?post_status=pending&author=' . $writer ), $provider['pending_url'] );
		$this->assertSame(
			array(
				'drafts'   => 1,
				'articles' => 1,
				'pending'  => 1,
			),
			$provider['counts']
		);
		$this->assertSame( \BuddyNext\Feed\ArticleProvider::composer_summary( $writer ), $provider['counts'], 'Same numbers as the website composer.' );
		foreach ( array( 'key', 'label', 'icon', 'can_write', 'new_url', 'drafts_url', 'my_articles_url', 'title_arg', 'supports_space' ) as $key ) {
			$this->assertArrayHasKey( $key, $provider, "Existing key {$key} unchanged." );
		}
		$this->assertSame( \BuddyNext\Feed\ArticleProvider::for_user( $writer ), array_diff_key( $provider, array( 'counts' => true ) ) );

		wp_publish_post( $pending );
		$this->assertSame( 0, $this->get_config()['posting']['article_provider']['counts']['pending'], 'Refreshed after a status change: the only post held for review went live.' );
		$this->assertSame( 2, $this->get_config()['posting']['article_provider']['counts']['articles'] );

		wp_set_current_user( 0 );
		$this->assertNull( $this->get_config()['posting']['article_provider'], 'Guest.' );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertNull( $this->get_config()['posting']['article_provider'], 'A role that cannot write.' );

		$suspended = self::factory()->user->create( array( 'role' => 'author' ) );
		$this->assertIsInt( buddynext_service( 'moderation' )->suspend_user( $suspended, 1, 'phpunit' ) );
		wp_set_current_user( $suspended );
		$this->assertNull( $this->get_config()['posting']['article_provider'], 'Suspended.' );

		$held = self::factory()->user->create( array( 'role' => 'author' ) );
		update_user_meta( $held, 'bn_pending_approval', '1' );
		wp_set_current_user( $held );
		$this->assertNull( $this->get_config()['posting']['article_provider'], 'Pending approval.' );
	}

	/**
	 * Register one integration for the duration of a test.
	 *
	 * @param string      $key     Integration key.
	 * @param string|null $version Declared version, or null to declare none.
	 * @return void
	 */
	private function register_integration( string $key, ?string $version ): void {
		add_filter(
			'buddynext_integrations',
			static function ( array $items ) use ( $key, $version ): array {
				$items[ $key ] = array(
					'label'    => ucfirst( $key ),
					'version'  => $version,
					'has_nav'  => true,
					'has_feed' => true,
				);
				return $items;
			}
		);
		\BuddyNext\Integrations\IntegrationRegistry::instance()->reset();
	}

	/**
	 * Undo integration registration so the next test starts clean.
	 *
	 * @return void
	 */
	private function reset_integrations(): void {
		remove_all_filters( 'buddynext_integrations' );
		\BuddyNext\Integrations\IntegrationRegistry::instance()->reset();
	}

	/**
	 * A registered integration is projected as {enabled, version}.
	 *
	 * @return void
	 */
	public function test_integrations_expose_enabled_and_version(): void {
		$this->register_integration( 'testkit', '2.3.4' );

		$integrations = $this->get_config()['integrations'];

		$this->assertArrayHasKey( 'testkit', $integrations );
		$this->assertTrue( $integrations['testkit']['enabled'] );
		$this->assertSame( '2.3.4', $integrations['testkit']['version'] );

		$this->reset_integrations();
	}

	/**
	 * Partner panels and typed cards are advertised to the app.
	 *
	 * @return void
	 */
	public function test_config_advertises_profile_panels_and_card_types(): void {
		$this->register_integration( 'testkit', '1.0.0' );
		add_filter(
			'buddynext_integration_card_types',
			static fn() => array(
				'testkit_item' => array(
					'label' => 'Item',
					'icon'  => 'book',
				),
			)
		);

		$config = $this->get_config();

		$this->assertArrayHasKey( 'profile_panels', $config['integrations']['testkit'] );
		$this->assertArrayHasKey( 'testkit_item', (array) $config['card_types'] );

		remove_all_filters( 'buddynext_integration_card_types' );
		$this->reset_integrations();
	}

	/**
	 * Without Member Blog the Articles card still offers its Navigation switch
	 * (it turns the composer's Article tab off), but there is no profile panel
	 * for the app to fetch.
	 *
	 * @return void
	 */
	public function test_articles_without_member_blog_advertise_no_profile_panel(): void {
		$this->assertFalse( \BuddyNext\Bridges\MemberBlogBridge::available(), 'Runs without Member Blog.' );
		add_filter( 'buddynext_integrations', array( new \BuddyNext\Bridges\MemberBlogBridge(), 'register_integration' ), 20 );
		\BuddyNext\Integrations\IntegrationRegistry::instance()->reset();

		$integrations = $this->get_config()['integrations'];

		$this->assertArrayHasKey( 'blog', $integrations );
		$this->assertFalse( $integrations['blog']['profile_panels'] );

		$this->reset_integrations();
	}

	/**
	 * An integration that declares no version reports null, never a guess.
	 *
	 * Core cannot look the version up — partners name their constants differently —
	 * so "unknown" has to be representable. A client reading null must fall back to
	 * not version-gating rather than assuming a floor.
	 *
	 * @return void
	 */
	public function test_integration_without_a_declared_version_reports_null(): void {
		$this->register_integration( 'testkit', null );

		$this->assertNull( $this->get_config()['integrations']['testkit']['version'] );

		$this->reset_integrations();
	}

	/**
	 * The owner's nav toggle is what `enabled` reports.
	 *
	 * @return void
	 */
	public function test_integration_enabled_follows_the_owner_nav_toggle(): void {
		$this->register_integration( 'testkit', '1.0.0' );

		update_option( 'buddynext_integration_testkit_nav', '0' );
		$this->assertFalse(
			$this->get_config()['integrations']['testkit']['enabled'],
			'Turning the nav toggle off must close the module gate.'
		);

		update_option( 'buddynext_integration_testkit_nav', '1' );
		$this->assertTrue( $this->get_config()['integrations']['testkit']['enabled'] );

		delete_option( 'buddynext_integration_testkit_nav' );
		$this->reset_integrations();
	}

	/**
	 * The feed toggle must NOT close the nav gate.
	 *
	 * These are separate owner switches. Folding them together would mean an owner
	 * who only wanted to stop a partner posting activity cards would silently lose
	 * the module's tab as well.
	 *
	 * @return void
	 */
	public function test_feed_toggle_does_not_close_the_nav_gate(): void {
		$this->register_integration( 'testkit', '1.0.0' );

		update_option( 'buddynext_integration_testkit_feed', '0' );

		$this->assertTrue(
			$this->get_config()['integrations']['testkit']['enabled'],
			'enabled reports the nav aspect only — the feed switch is a different control.'
		);

		delete_option( 'buddynext_integration_testkit_feed' );
		$this->reset_integrations();
	}

	/**
	 * An integration whose plugin is not active is ABSENT, not present-and-false.
	 *
	 * Registration is gated on the partner being active, and the registry is an
	 * open filter — core cannot enumerate a fixed key list without hardcoding one,
	 * which would rot and would shut out third-party integrations. So a client must
	 * read an absent key exactly as it reads enabled:false. This test pins that
	 * contract, because a client that distinguishes them would break the moment a
	 * customer deactivates a plugin.
	 *
	 * @return void
	 */
	public function test_inactive_integration_is_absent_rather_than_disabled(): void {
		$this->reset_integrations();

		$this->assertArrayNotHasKey( 'testkit', $this->get_config()['integrations'] );
	}

	/**
	 * `features` keeps its map<string,bool> shape.
	 *
	 * This is the reason integrations got their own block rather than widening
	 * features: a client already parsing features as booleans must not meet an
	 * object there.
	 *
	 * @return void
	 */
	public function test_features_payload_remains_a_flat_bool_map(): void {
		foreach ( $this->get_config()['features'] as $slug => $value ) {
			$this->assertIsBool( $value, "Feature {$slug} must be a bool, not a structure." );
		}
	}

	/**
	 * The auth block tells the app how to sign a member in on THIS site: the
	 * bridge URL, the schemes it hands credentials to, and the ready social
	 * providers. Additive, so contract_version must NOT move — an older app
	 * reading version 1 keeps working, and an older PLUGIN simply has no
	 * `auth` key, which the app reads as "use the legacy authorize flow".
	 *
	 * @return void
	 */
	public function test_auth_block_shape_and_contract_stability(): void {
		$config = $this->get_config();

		$this->assertSame( 1, $config['contract_version'], 'the auth block is additive; the contract must not bump' );
		$this->assertArrayHasKey( 'auth', $config );

		$auth = $config['auth'];
		$this->assertSame( array(), $auth['social_providers'], 'nothing configured means an empty provider list' );
		$this->assertTrue( $auth['twofactor'] );
		$this->assertIsBool( $auth['register'] );
		$this->assertIsBool( $auth['app_passwords_available'] );
		$this->assertContains( 'buddynextapp', $auth['connect_schemes'] );
		$this->assertStringEndsWith( '/connect-app/', $auth['connect_url'] );
	}

	/**
	 * A configured-and-enabled provider appears in social_providers through
	 * the SAME readiness rules the web login uses (SocialLogin::is_ready),
	 * never a parallel derivation that could drift.
	 *
	 * @return void
	 */
	public function test_auth_block_lists_ready_providers(): void {
		update_option(
			'buddynext_social_login',
			array(
				'google' => array(
					'enabled'       => true,
					'client_id'     => 'gid',
					'client_secret' => 'gsecret',
				),
			)
		);

		$providers = $this->get_config()['auth']['social_providers'];
		delete_option( 'buddynext_social_login' );

		$this->assertSame(
			array(
				array(
					'id'    => 'google',
					'label' => 'Google',
				),
			),
			$providers
		);
	}

	/**
	 * connect_url follows the auth page mapping — a renamed auth slug moves
	 * the bridge with it, so the app never holds a hardcoded path.
	 *
	 * @return void
	 */
	public function test_connect_url_respects_the_auth_slug(): void {
		$this->assertSame(
			\BuddyNext\Core\PageRouter::auth_url() . 'connect-app/',
			$this->get_config()['auth']['connect_url']
		);
	}

	/**
	 * The composer defaults and report reasons the web uses reach the app.
	 *
	 * @return void
	 */
	public function test_posting_block_matches_the_web_sources(): void {
		update_option( 'buddynext_default_post_privacy', 'followers' );
		update_option( 'buddynext_post_edit_window', 15 );
		update_option( 'buddynext_enable_emoji_picker', '0' );
		add_filter(
			'buddynext_report_reasons',
			static function ( array $reasons ): array {
				$reasons[] = 'off_topic';
				return $reasons;
			}
		);
		$cache = new \ReflectionProperty( \BuddyNext\Moderation\ModerationService::class, 'reasons_cache' );
		$cache->setValue( null, null );

		$posting = rest_get_server()->dispatch( new \WP_REST_Request( 'GET', '/buddynext/v1/app/config' ) )->get_data()['posting'];

		$this->assertSame( 'followers', $posting['default_privacy'] );
		$this->assertSame( 15, $posting['edit_window_minutes'] );
		$this->assertFalse( $posting['emoji_picker'] );
		$this->assertTrue( $posting['link_preview'] );
		$this->assertSame(
			array_keys( \BuddyNext\Moderation\ModerationService::reason_choices() ),
			wp_list_pluck( $posting['report_reasons'], 'slug' ),
			'Same reasons, same order as the web report dialog.'
		);
		$this->assertContains( 'off_topic', wp_list_pluck( $posting['report_reasons'], 'slug' ), 'A filtered-in reason is offered.' );

		remove_all_filters( 'buddynext_report_reasons' );
		$cache->setValue( null, null );
	}

	/**
	 * The signup config says which identity fields the form asks for.
	 *
	 * @return void
	 */
	public function test_register_config_says_what_signup_asks(): void {
		update_option( 'buddynext_reg_ask_name', '0' );
		update_option( 'buddynext_reg_ask_username', true );

		$data = rest_get_server()->dispatch( new \WP_REST_Request( 'GET', '/buddynext/v1/auth/register/config' ) )->get_data();

		$this->assertFalse( $data['ask_name'] );
		$this->assertTrue( $data['ask_username'] );
	}

	/**
	 * The settings sections, add-on ones included, as the web tab strip lists them.
	 *
	 * @return void
	 */
	public function test_settings_tabs_match_the_web_strip(): void {
		$extra = static fn( array $tabs ): array => $tabs + array( 'addon' => 'Add-on' );
		add_filter( 'buddynext_settings_tabs', $extra );

		$tabs = rest_get_server()->dispatch( new \WP_REST_Request( 'GET', '/buddynext/v1/app/config' ) )->get_data()['settings_tabs'];
		$this->assertSame( array_keys( \BuddyNext\Core\PageRouter::settings_tabs() ), wp_list_pluck( $tabs, 'slug' ) );
		$this->assertContains( 'addon', wp_list_pluck( $tabs, 'slug' ), 'Add-on sections reach the app.' );

		remove_filter( 'buddynext_settings_tabs', $extra );
	}

	/**
	 * POST /app/strings with a map of the given size, from one address.
	 *
	 * @param array<string,string> $strings Key => English source.
	 * @return \WP_REST_Response
	 */
	private function post_strings( array $strings ) {
		$request = new \WP_REST_Request( 'POST', '/buddynext/v1/app/strings' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( (string) wp_json_encode( array( 'locale' => 'es', 'strings' => $strings ) ) );
		return rest_get_server()->dispatch( $request );
	}

	/**
	 * Over the cap is a 400, not a silent truncation; the app's whole catalogue fits.
	 *
	 * @return void
	 */
	public function test_app_strings_refuses_more_keys_than_the_cap(): void {
		$_SERVER['REMOTE_ADDR'] = '198.51.100.' . wp_rand( 1, 250 );
		$over = array();
		for ( $i = 0; $i <= \BuddyNext\App\AppConfigController::MAX_STRINGS; $i++ ) {
			$over[ 'k' . $i ] = 'Log in';
		}
		$response = $this->post_strings( $over );
		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'bn_app_strings_too_many', $response->get_data()['code'] );

		$ok = $this->post_strings( array( 'auth.login' => 'Log in' ) );
		$this->assertSame( 200, $ok->get_status() );
		$this->assertSame( 'Iniciar sesión', $ok->get_data()['auth.login'], 'es_ES says "Iniciar sesión", not "Conectar".' );
	}

	/**
	 * One address gets a bounded number of requests a minute.
	 *
	 * @return void
	 */
	public function test_app_strings_is_rate_limited_per_address(): void {
		$_SERVER['REMOTE_ADDR'] = '203.0.113.' . wp_rand( 1, 250 );
		$statuses = array();
		for ( $i = 0; $i < 125; $i++ ) {
			$statuses[] = $this->post_strings( array( 'a' => 'Log in' ) )->get_status();
		}
		$this->assertSame( 200, $statuses[0] );
		$this->assertContains( 429, $statuses );
	}

	/**
	 * The shared top-level shape: app_enabled, disabled, features, auth, time and links sit at the top level.
	 *
	 * @return void
	 */
	public function test_shared_top_level_shape(): void {
		$data = $this->get_config();

		foreach ( array( 'app_enabled', 'disabled', 'features', 'auth', 'time', 'links', 'contract_version', 'min_app_version', 'legal', 'branding' ) as $key ) {
			$this->assertArrayHasKey( $key, $data, $key );
		}
		$this->assertFalse( $data['app_enabled'], 'Free alone never admits the app.' );
		$this->assertSame( 'app_disabled_no_license', $data['disabled']['code'] );
		$this->assertNotSame( '', $data['disabled']['message'] );
		$this->assertSame( home_url( '/' ), $data['links']['home'] );
		$this->assertArrayHasKey( 'login', $data['links'] );
		$this->assertNotContains( '', $data['links'], 'Empty links are dropped, not sent.' );
	}

	/**
	 * The config answers with an ETag and a 304 for a matching If-None-Match, weak form included.
	 *
	 * @return void
	 */
	public function test_etag_and_not_modified(): void {
		$first = rest_get_server()->dispatch( new \WP_REST_Request( 'GET', $this->route ) );
		$etag  = $first->get_headers()['ETag'] ?? '';
		$this->assertMatchesRegularExpression( '/^"[a-f0-9]{32}"$/', $etag );

		$again = new \WP_REST_Request( 'GET', $this->route );
		$again->set_header( 'If-None-Match', $etag );
		$second = rest_get_server()->dispatch( $again );
		$this->assertSame( 304, $second->get_status() );
		$this->assertNull( $second->get_data() );
		$this->assertSame( $etag, $second->get_headers()['ETag'] );

		$weak = new \WP_REST_Request( 'GET', $this->route );
		$weak->set_header( 'If-None-Match', 'W/' . $etag );
		$this->assertSame( 304, rest_get_server()->dispatch( $weak )->get_status(), 'A proxy-weakened tag still matches.' );

		// A change to what the app reads changes the tag.
		add_filter( 'buddynext_min_app_version', static fn(): string => '9.9.9' );
		$changed = new \WP_REST_Request( 'GET', $this->route );
		$changed->set_header( 'If-None-Match', $etag );
		$this->assertSame( 200, rest_get_server()->dispatch( $changed )->get_status() );
	}

	/**
	 * The clock is not part of the tag, or no read could ever be a 304.
	 *
	 * @return void
	 */
	public function test_server_time_is_left_out_of_the_etag(): void {
		$a = rest_get_server()->dispatch( new \WP_REST_Request( 'GET', $this->route ) )->get_headers()['ETag'];
		add_filter(
			'buddynext_app_config',
			static function ( array $data ): array {
				$data['time']['server_utc'] = '2000-01-01T00:00:00Z';
				return $data;
			}
		);
		$b = rest_get_server()->dispatch( new \WP_REST_Request( 'GET', $this->route ) )->get_headers()['ETag'];

		$this->assertSame( $a, $b );
	}

	/**
	 * Legal fields come from existing settings: terms page (also the EULA) and the email reply-to.
	 *
	 * @return void
	 */
	public function test_legal_fields_read_existing_settings(): void {
		$page_id = self::factory()->post->create( array( 'post_type' => 'page', 'post_status' => 'publish' ) );
		update_option( 'buddynext_terms_page_id', $page_id );
		update_option( 'buddynext_email_reply_to', 'help@example.org' );

		$legal = $this->get_config()['legal'];

		$this->assertSame( get_permalink( $page_id ), $legal['eula_url'] );
		$this->assertSame( 'help@example.org', $legal['abuse_contact'] );
		$this->assertSame( '', $legal['guidelines_url'], 'No setting exists for guidelines; only the filter supplies one.' );
		$this->assertSame( get_permalink( $page_id ), $this->get_config()['links']['terms'] );
	}

	/**
	 * A draft terms page is never sent: the app would open a 404.
	 *
	 * @return void
	 */
	public function test_draft_terms_page_is_not_sent(): void {
		$page_id = self::factory()->post->create( array( 'post_type' => 'page', 'post_status' => 'draft' ) );
		update_option( 'buddynext_terms_page_id', $page_id );

		$data = $this->get_config();

		$this->assertSame( '', $data['legal']['eula_url'] );
		$this->assertArrayNotHasKey( 'terms', $data['links'] );
	}

	/**
	 * Empty settings send empty legal fields, and the filter can supply guidelines.
	 *
	 * @return void
	 */
	public function test_empty_legal_and_the_filter(): void {
		$legal = $this->get_config()['legal'];
		$this->assertSame( '', $legal['eula_url'] );
		$this->assertSame( '', $legal['abuse_contact'] );

		add_filter(
			'buddynext_app_legal',
			static function ( array $legal ): array {
				$legal['guidelines_url'] = 'https://example.org/guidelines/';
				return $legal;
			}
		);
		$this->assertSame( 'https://example.org/guidelines/', $this->get_config()['legal']['guidelines_url'] );
	}

	/**
	 * A member who may not create a space is told why, in the create route's own words,
	 * with no purchase link; one who may gets null.
	 *
	 * @return void
	 */
	public function test_spaces_carry_the_create_refusal_reason(): void {
		wp_set_current_user( self::factory()->user->create() );
		$this->assertTrue( $this->get_config()['spaces']['can_create'] );
		$this->assertNull( $this->get_config()['spaces']['create_blocked_reason'] );

		$deny = static fn( $allowed, $user_id, $capability ) => 'buddynext-spaces/create' === $capability ? false : $allowed;
		add_filter( 'buddynext_user_can', $deny, 10, 3 );
		$spaces = $this->get_config()['spaces'];
		remove_filter( 'buddynext_user_can', $deny, 10 );

		$this->assertFalse( $spaces['can_create'] );
		$this->assertSame( \BuddyNext\Core\PermissionService::denied_error( get_current_user_id(), 'buddynext-spaces/create' )->get_error_message(), $spaces['create_blocked_reason'] );
		$this->assertStringNotContainsString( 'http', (string) $spaces['create_blocked_reason'] );
	}

	/**
	 * `live` is true unless the integration declares it is not open to members yet.
	 *
	 * @return void
	 */
	public function test_integrations_report_whether_the_partner_is_live(): void {
		$this->register_integration( 'nolaunch', '1.0.0' );
		add_filter(
			'buddynext_integrations',
			static function ( array $items ): array {
				$items['prelaunch'] = array(
					'label' => 'Prelaunch',
					'live'  => false,
				);
				return $items;
			}
		);
		\BuddyNext\Integrations\IntegrationRegistry::instance()->reset();

		$integrations = $this->get_config()['integrations'];
		$this->assertTrue( $integrations['nolaunch']['live'] );
		$this->assertFalse( $integrations['prelaunch']['live'] );

		$this->reset_integrations();
	}
}
