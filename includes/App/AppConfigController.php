<?php
/**
 * App config REST controller — the mobile app's bootstrap handshake.
 *
 * @package BuddyNext
 */

declare(strict_types=1);

namespace BuddyNext\App;

use BuddyNext\Core\FeatureRegistry;
use WP_REST_Request;
use WP_Error;
use WP_REST_Response;

/**
 * Serves the one call a native client makes before it does anything else:
 * whether the app may run here, how to theme itself, and which features exist.
 *
 * Public on purpose. The app reads this BEFORE authenticating — it has to theme
 * the connect and sign-in screens in the site's colours, and it has to be able to
 * say "this site doesn't have the app" without asking for credentials first.
 * There is nothing here a logged-out visitor cannot already read off the page.
 *
 * ── Why this lives in Free ────────────────────────────────────────────────────
 *
 * The app is a Pro benefit, so the obvious home is Pro (and PRO-ROADMAP.md:623
 * proposed exactly that: GET /buddynext-pro/v1/mobile/config). It is the wrong
 * home, for two reasons.
 *
 * First, the flag source is Free's. FeatureRegistry is a Free class; routing its
 * own catalogue out through a Pro endpoint would make Free's features
 * unreadable without Pro.
 *
 * Second, and decisively: a Pro-only route does not exist on a free-only site, so
 * the app would get a 404 — indistinguishable from a wrong URL, a firewall, or a
 * site that isn't BuddyNext at all. The app cannot tell "no Pro" from "no site",
 * and the member gets the wrong error. Answering 200 with app_enabled:false is
 * the difference between "this community doesn't have the app" and "something is
 * broken". Free flag off is a 403; Pro flag off is a 404 — so never infer a
 * capability from a probe. This endpoint is the reason the app never has to.
 *
 * Pro extends by filter (Pro CLAUDE.md rule 3): it answers buddynext_app_enabled
 * from its licence (see app_enabled()), adds its legal block, and may override branding. That mirrors Jetonomy
 * 1.6.0, which is the shipped reference for this handshake.
 *
 * @since 1.0.9
 */
class AppConfigController {

	/**
	 * Payload shape version.
	 *
	 * Bumped when a field's MEANING changes, never for additive fields. The app
	 * refuses a contract it does not understand rather than guessing at a payload
	 * whose semantics moved under it.
	 *
	 * @var int
	 */
	private const CONTRACT_VERSION = 1;

	/**
	 * Most keys one POST /app/strings may ask for. The app sends its whole English
	 * catalogue in one request (about 1,100 keys in 1.3.1), so this leaves it room.
	 *
	 * @var int
	 */
	public const MAX_STRINGS = 2000;

	/**
	 * The lowest app version a site serves by default: the first store release of
	 * the shared app train. A site raises it with buddynext_min_app_version.
	 *
	 * @var string
	 */
	public const MIN_APP_VERSION = '1.0.0';

	/**
	 * POST /app/strings requests one address may make per minute. The app asks once
	 * per launch; each request reads a whole .mo catalogue.
	 *
	 * @var int
	 */
	// One call per app launch or language change; generous so a school or office sharing one address is not refused (the app keeps its English strings if it is).
	private const STRINGS_PER_MINUTE = 120;

	/**
	 * May the mobile app connect to this site? The ONE answer (Rule book 14a).
	 *
	 * `/app/config` reports it as `app_enabled`, and every door that mints an app credential
	 * (POST /auth/login with issue_app_password, POST /auth/app-password, POST /auth/app-connect)
	 * refuses with app_disabled_error() when it is false. Fails closed: Free alone answers false.
	 * Pro answers true while Pro is active and its licence is valid. A licence past its saved date stays on
	 * for 7 days while the store has not answered; expired, disabled or invalid turns it off at once. Web
	 * sign-in never reads it.
	 *
	 * @since 1.3.5
	 *
	 * @return bool
	 */
	public static function app_enabled(): bool {
		/**
		 * May the mobile app connect to this site?
		 *
		 * Fails closed: the app is admitted only on `=== true`. Pro answers from its cached licence state.
		 *
		 * @since 1.3.5
		 *
		 * @param bool $enabled Whether the app may connect. Default false.
		 */
		return true === apply_filters( 'buddynext_app_enabled', false );
	}

	/**
	 * Why the app is refused, as `{code, message}` the app shows as-is.
	 *
	 * @since 1.3.5
	 *
	 * @return array{code:string,message:string}
	 */
	public static function disabled_reason(): array {
		return array(
			'code'    => 'app_disabled_no_license',
			'message' => __( 'This community has not turned on the app.', 'buddynext' ),
		);
	}

	/**
	 * The refusal every credential door returns while the app is off: 403 with the config's own `disabled.code`.
	 *
	 * @since 1.3.5
	 *
	 * @return WP_Error
	 */
	public static function app_disabled_error(): WP_Error {
		$reason = self::disabled_reason();

		return new WP_Error( $reason['code'], $reason['message'], array( 'status' => 403 ) );
	}

	/**
	 * Register the public route.
	 *
	 * @return void
	 */
	public function register_routes(): void {
		register_rest_route(
			'buddynext/v1',
			'/app/config',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'get_config' ),
				// Public: read before login, to theme the sign-in screen and to
				// answer "does this site have the app" without credentials.
				'permission_callback' => '__return_true',
			)
		);

		// Translation delivery for the native app. The plugin is already 100%
		// translation-ready (text domain 'buddynext', full .po/.mo for 10 locales),
		// but wp_set_script_translations only serves enqueued browser scripts. This
		// exposes the SAME already-loaded translations to the app: it POSTs its
		// English source strings, we return them translated for the requested locale.
		// No new text domain, no new .pot — pure lookup against the existing catalogs.
		register_rest_route(
			'buddynext/v1',
			'/app/strings',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'get_strings' ),
				// Public like /app/config: translations are not sensitive, and the app
				// may localise the pre-auth sign-in screen.
				'permission_callback' => '__return_true',
				'args'                => array(
					'locale'  => array(
						'required'          => true,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'strings' => array(
						'required' => true,
						'type'     => 'object',
					),
				),
			)
		);
	}

	/**
	 * POST /app/strings — translate the app's English source strings for a locale.
	 *
	 * The app sends its bundled English catalogue as { key: "English source" }. We
	 * resolve each value through the existing 'buddynext' text domain for the
	 * requested locale and return { key: "translated" }. Strings the plugin has no
	 * msgid for come back unchanged (English), which the app already has bundled as
	 * its fallback. A site owner localises or overrides via the normal 'buddynext'
	 * Loco/.po workflow, or the buddynext_app_strings filter below.
	 *
	 * @param WP_REST_Request $request Incoming request (locale + strings map).
	 * @return WP_REST_Response|WP_Error 400 over MAX_STRINGS keys, 429 over the per-address budget.
	 */
	public function get_strings( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$locale  = (string) $request->get_param( 'locale' );
		$strings = (array) $request->get_param( 'strings' );

		// Public and unauthenticated: a bounded map, and a per-address budget.
		if ( count( $strings ) > self::MAX_STRINGS ) {
			return new WP_Error(
				'bn_app_strings_too_many',
				/* translators: %d: most strings one request may ask for. */
				sprintf( __( 'Ask for at most %d strings in one request.', 'buddynext' ), self::MAX_STRINGS ),
				array( 'status' => 400 )
			);
		}
		$ip = \BuddyNext\Moderation\SafeguardService::client_ip();
		if ( '' !== $ip && \BuddyNext\Core\RateLimiter::hit( 'bn_app_strings_' . md5( $ip ), MINUTE_IN_SECONDS ) > self::STRINGS_PER_MINUTE ) {
			return new WP_Error(
				'bn_app_strings_rate_limited',
				__( 'Too many attempts. Please wait a few minutes and try again.', 'buddynext' ),
				array( 'status' => 429 )
			);
		}

		// Resolve the app's BCP-47 code ('es', 'pt') to the locale the plugin's own
		// .mo is keyed by ('es_ES', 'pt_BR') and read that catalogue directly via the
		// MO class. This is deterministic and has NO side effect on the request locale
		// (switch_to_locale is unreliable outside a normal front-end context), and it
		// reads the plugin's OWN languages/ folder, which get_available_languages()
		// does not see.
		$mo = $this->load_plugin_mo( $this->map_app_locale( $locale ) );

		$out = array();
		foreach ( $strings as $key => $source ) {
			$source = (string) $source;
			// Untranslated (English source) when there is no catalogue or no entry —
			// the app already has that value bundled as its fallback.
			$out[ (string) $key ] = null !== $mo ? $mo->translate( $source ) : $source;
		}

		/**
		 * Filter the translated app strings, so a site can override or white-label
		 * specific keys per site without touching the shared catalogue.
		 *
		 * @since 1.1.2
		 *
		 * @param array<string,string> $out    Key => translated string.
		 * @param string               $locale Requested app locale.
		 * @param array<string,string> $strings Original key => English source.
		 */
		$out = (array) apply_filters( 'buddynext_app_strings', $out, $locale, $strings );

		return new WP_REST_Response( $out, 200 );
	}

	/**
	 * Map an app BCP-47 language code to the best-matching installed WP locale.
	 *
	 * The app sends short codes ('es', 'pt'); WP catalogues are 'es_ES', 'pt_BR'.
	 * Prefer an exact available locale, else the first installed locale whose language
	 * matches, else the code as-is.
	 *
	 * @param string $code App language code.
	 * @return string WP locale, or '' when nothing suitable is installed.
	 */
	private function map_app_locale( string $code ): string {
		$code = strtolower( str_replace( '-', '_', $code ) );
		if ( '' === $code || 'en' === $code || 0 === strpos( $code, 'en_' ) ) {
			return '';
		}

		$installed = $this->plugin_locales();
		// Exact match ('pt_br' → 'pt_BR').
		foreach ( $installed as $loc ) {
			if ( strtolower( $loc ) === $code ) {
				return $loc;
			}
		}
		// Language-only match ('es' → 'es_ES', 'pt' → 'pt_BR').
		$lang = explode( '_', $code )[0];
		foreach ( $installed as $loc ) {
			if ( strtolower( $loc ) === $lang || 0 === strpos( strtolower( $loc ), $lang . '_' ) ) {
				return $loc;
			}
		}
		return '';
	}

	/**
	 * Load the plugin's compiled catalogue for a locale as an MO object, or null.
	 *
	 * @param string $wp_locale Plugin locale (e.g. 'es_ES'), or '' for none.
	 * @return \MO|null
	 */
	private function load_plugin_mo( string $wp_locale ) {
		if ( '' === $wp_locale ) {
			return null;
		}
		$mofile = BUDDYNEXT_DIR . 'languages/buddynext-' . $wp_locale . '.mo';
		if ( ! is_readable( $mofile ) ) {
			return null;
		}
		require_once ABSPATH . 'wp-includes/pomo/mo.php';
		$mo = new \MO();
		if ( ! $mo->import_from_file( $mofile ) ) {
			return null;
		}
		return $mo;
	}

	/**
	 * Per-request memo of the locales the plugin ships a .mo for.
	 *
	 * @var array|null
	 */
	private static ?array $plugin_locales_memo = null;

	/**
	 * The locales the plugin ships a buddynext-<locale>.mo for, cached per request.
	 *
	 * @return string[]
	 */
	private function plugin_locales(): array {
		if ( null !== self::$plugin_locales_memo ) {
			return self::$plugin_locales_memo;
		}
		self::$plugin_locales_memo = array();
		foreach ( (array) glob( BUDDYNEXT_DIR . 'languages/buddynext-*.mo' ) as $path ) {
			$base = basename( (string) $path, '.mo' );
			$loc  = substr( $base, strlen( 'buddynext-' ) );
			if ( '' !== $loc ) {
				self::$plugin_locales_memo[] = $loc;
			}
		}
		return self::$plugin_locales_memo;
	}

	/**
	 * GET /app/config — the bootstrap payload.
	 *
	 * @param WP_REST_Request $request The config request.
	 * @return WP_REST_Response
	 */
	public function get_config( WP_REST_Request $request ): WP_REST_Response {
		$data = array(
			'contract_version' => self::CONTRACT_VERSION,

			// Placeholders: set from app_enabled() after the filter below, so the config and
			// every credential door give the same answer (Rule book 14a).
			'app_enabled'      => false,
			'disabled'         => self::disabled_reason(),

			'pro_active'       => defined( 'BUDDYNEXTPRO_VERSION' ),

			// Fails OPEN, unlike app_enabled: an empty or malformed floor must not
			// wall off every member of the site behind an update that may not
			// exist. A version gate that fails closed bricks a community over a typo.
			'min_app_version'  => $this->min_app_version(),

			'branding'         => $this->branding(),
			'features'         => $this->features(),
			'integrations'     => $this->integrations(),
			// Typed feed cards partners publish (post type => label, icon). Additive.
			'card_types'       => (object) \BuddyNext\Feed\IntegrationActivity::card_types(),
			// The partner card types a feed can be narrowed to with ?card_type=, in menu order. Additive.
			'card_filters'     => self::card_filters(),
			'limits'           => $this->limits(),
			'time'             => $this->time(),
			'locale'           => $this->locale(),

			'legal'            => $this->legal(),

			// Website pages the app may open, by name (the shared /app/config shape).
			'links'            => $this->links(),

			// What the member can do with their account from the app. Deletion waits
			// 7 days, paused, with Cancel; deletion_path takes the password or the
			// email method. deletion_request_path stays for older apps: it emails the
			// member's own confirmation link, which starts the same wait.
			'account'          => array(
				'deletion_allowed'      => \BuddyNext\Profile\ProfileController::deletion_allowed(),
				'deletion_mode'         => 'wait',
				'deletion_path'         => '/buddynext/v1/account/delete',
				'deletion_notice'       => \BuddyNext\Profile\AccountDeletionService::notice(),
				'deletion_request_path' => '/buddynext/v1/me/account/erasure-request',
				'data_export_allowed'   => \BuddyNext\Profile\ProfileController::export_allowed(),
			),

			// How the app signs a member in on THIS site. Additive block —
			// contract_version stays 1 by its own documented rule. An older
			// plugin simply has no `auth` key, which the app reads as "use the
			// legacy wp-admin authorize flow": absent means degrade, never
			// break.
			'auth'             => $this->auth(),

			// What the web composer and report dialog read, so the app posts and
			// reports the same way. Additive block.
			'posting'          => $this->posting(),

			// What the create-space form needs: may this viewer create one, the
			// types with their join rule, and the owner's defaults. Additive block.
			'spaces'           => $this->spaces(),

			// The Settings hub's sections, add-on sections (Pro Membership) included.
			'settings_tabs'    => array_map(
				static fn( string $slug, string $label ): array => array(
					'slug'  => $slug,
					'label' => $label,
					'url'   => \BuddyNext\Core\PageRouter::settings_url( $slug ),
				),
				array_keys( \BuddyNext\Core\PageRouter::settings_tabs() ),
				array_values( \BuddyNext\Core\PageRouter::settings_tabs() )
			),
		);

		/**
		 * Filter the mobile app's bootstrap config.
		 *
		 * Pro uses this to fill the legal block and add its own feature flags. Site
		 * owners can override branding. `app_enabled` and `disabled` are not set here:
		 * they follow buddynext_app_enabled, the filter every credential door reads.
		 *
		 * @since 1.0.9
		 *
		 * @param array           $data    The assembled config payload.
		 * @param WP_REST_Request $request The config request.
		 */
		$data = apply_filters( 'buddynext_app_config', $data, $request );

		$data['app_enabled'] = self::app_enabled();
		$data['disabled']    = $data['app_enabled'] ? null : self::disabled_reason();

		// ETag over the body minus the clock (server_utc), shared with the other app read routes.
		return \BuddyNext\REST\ConditionalGet::respond( $request, new WP_REST_Response( $data, 200 ) );
	}

	/**
	 * The create-space form's facts, from the sources the web form reads
	 * (directory Create button, partials/create-space-modal.php).
	 *
	 * @return array<string,mixed>
	 */
	private function spaces(): array {
		$types = array();
		foreach ( \BuddyNext\Spaces\SpaceTypeRegistry::instance()->all() as $key => $cfg ) {
			$types[] = array(
				'key'   => (string) $key,
				'label' => (string) ( $cfg['label'] ?? $key ),
				'join'  => (string) ( $cfg['join'] ?? '' ),
			);
		}

		$viewer     = get_current_user_id();
		$can_create = buddynext_can( $viewer, 'buddynext-spaces/create' );

		return array(
			'can_create'            => $can_create,
			// Why not, in the words the create route itself refuses with (Pro rewords a
			// plan refusal). Plain text only: no upgrade link in a store app (App Store 3.1.1).
			'create_blocked_reason' => $can_create ? null : \BuddyNext\Core\PermissionService::denied_error( $viewer, 'buddynext-spaces/create' )->get_error_message(),
			'types'                 => $types,
			'default_type'          => \BuddyNext\Spaces\SpaceTypeRegistry::instance()->default_type(),
			'default_category'      => buddynext_service( 'spaces' )->default_category_for( $viewer ),
			'sub_spaces'            => \BuddyNext\Spaces\SpaceService::sub_spaces_enabled(),
		);
	}

	/**
	 * Composer defaults and the report vocabulary, from the same sources the web
	 * composer (partials/composer.php) and report dialog (PageRouter) read.
	 *
	 * The media size limit is per viewer (a plan can raise it), so a guest gets the
	 * site default.
	 *
	 * @return array<string,mixed>
	 */
	private function posting(): array {
		$reasons = array();
		foreach ( \BuddyNext\Moderation\ModerationService::reason_choices() as $slug => $label ) {
			$reasons[] = array(
				'slug'  => (string) $slug,
				'label' => (string) $label,
			);
		}

		return array(
			'default_privacy'     => (string) get_option( 'buddynext_default_post_privacy', 'public' ),
			'edit_window_minutes' => max( 0, (int) get_option( 'buddynext_post_edit_window', 60 ) ),
			'link_preview'        => (bool) get_option( 'buddynext_enable_link_preview', true ),
			'emoji_picker'        => (bool) get_option( 'buddynext_enable_emoji_picker', true ),
			'media_max_mb'        => \BuddyNext\Bridges\WPMediaVerseBridge::media_max_mb( get_current_user_id() ),
			'media_max_count'     => \BuddyNext\Feed\PostService::max_media_per_post(),
			// Controls the web composer shows only to who may use them. In a space the viewer's role
			// there decides members-only as well (owner or moderator).
			'can_schedule'        => buddynext_feature_enabled( 'scheduled-posts' ) && buddynext_can( get_current_user_id(), 'buddynext-feed/schedule-post' ),
			'can_members_only'    => buddynext_service( 'post_service' )->can_gate_post( get_current_user_id(), 0 ),
			'report_reasons'      => $reasons,
			// Where this member writes an article (null: nowhere). One answer with the web.
			'article_provider'    => $this->article_provider(),
		);
	}

	/**
	 * The viewer's article provider with the composer's counts, or null when they
	 * cannot write (guest, a held member, a role the provider refuses).
	 *
	 * Same payload and counts the web composer reads (Feed\ArticleProvider), so the
	 * app and the website never disagree.
	 *
	 * @return array<string,mixed>|null
	 */
	private function article_provider(): ?array {
		$user_id  = get_current_user_id();
		$provider = \BuddyNext\Feed\ArticleProvider::for_user( $user_id );
		if ( null === $provider || ! $provider['can_write'] ) {
			return null;
		}
		$provider['counts'] = \BuddyNext\Feed\ArticleProvider::composer_summary( $user_id );
		return $provider;
	}

	/**
	 * Branding for the pre-auth screens.
	 *
	 * Every value here is already the site's answer on the web; this only exposes
	 * it. Note the empty-string cases are meaningful and must not be defaulted:
	 * Appearance treats an empty accent (or the legacy #0073aa) as "inherit the
	 * theme's palette", so emitting a colour there would invent a brand the owner
	 * never chose. The app reads empty as "use your own default".
	 *
	 * app_name has no option of its own yet, so it falls back to the site name —
	 * the same thing the web header shows.
	 *
	 * @return array{app_name:string,accent_color:string,logo_url:string,login_bg_url:string,site_icon_url:string,logo_light_url:string,logo_dark_url:string,color_scheme_default:string}
	 */
	private function branding(): array {
		// Pass "never picked an accent" through rather than dressing it up as a choice.
		$accent = \BuddyNext\Theme\Appearance::picked_brand();

		// auto | light | dark. The app has no host theme to match, so 'auto' (match
		// the theme) and 'system' (follow the device) both reach it as 'auto':
		// follow the device. The app contract keeps its three values.
		$scheme = (string) get_option( 'buddynext_default_theme', 'auto' );
		if ( 'system' === $scheme ) {
			$scheme = 'auto';
		}
		if ( ! in_array( $scheme, array( 'auto', 'light', 'dark' ), true ) ) {
			$scheme = 'auto';
		}

		// The theme's logo until the owner sets one under Appearance.
		$own_logo = (string) get_option( 'buddynext_logo_url', '' );
		$logo_url = $own_logo;
		if ( '' === $logo_url ) {
			$logo_url = (string) wp_get_attachment_image_url( (int) get_theme_mod( 'custom_logo' ), 'medium' );
		}

		return array(
			// The owner's own name, '' when none; the app then shows site_name (the same rule in every Wbcom app).
			'app_name'             => buddynext_app_name(),
			'site_name'            => (string) get_bloginfo( 'name' ),
			'accent_color'         => $accent,
			'logo_url'             => $logo_url,
			'login_bg_url'         => '',
			// The site's own marks for the app header and sign-in, the same three fields every Wbcom app reads.
			'site_icon_url'        => (string) get_site_icon_url( 512 ),
			// The owner's own Appearance logo is the light logo, with no dark logo so dark mode shows the same tile.
			'logo_light_url'       => '' !== $own_logo ? $own_logo : (string) wp_get_attachment_image_url( (int) get_theme_mod( 'custom_logo' ), 'full' ),
			'logo_dark_url'        => '' !== $own_logo ? '' : $this->dark_logo_url(),
			'color_scheme_default' => $scheme,
		);
	}

	/**
	 * The active theme's dark-mode logo, for the app's dark scheme.
	 *
	 * Reign keeps `reign_dark_mode_logo` (an attachment id or a URL); BuddyX and BuddyX Pro keep
	 * `dark_mode_logo` (a URL). Theme mods belong to the active theme, so only its key holds a value.
	 *
	 * @return string Absolute URL, or '' when the theme has none.
	 */
	private function dark_logo_url(): string {
		$logo = get_theme_mod( 'reign_dark_mode_logo' ) ?: get_theme_mod( 'dark_mode_logo' );
		$url  = is_numeric( $logo ) ? (string) wp_get_attachment_image_url( (int) $logo, 'full' ) : (string) $logo;

		/**
		 * Filter the dark-mode logo the app shows, so a theme BuddyNext does not know can supply its own.
		 *
		 * @since 1.3.6
		 * @param string $url Dark logo URL, or ''.
		 */
		return esc_url_raw( (string) apply_filters( 'buddynext_app_dark_logo_url', $url ) );
	}

	/**
	 * The feature flag set, keyed by slug.
	 *
	 * Resolved through FeatureRegistry rather than read off the option, so the
	 * app sees the same answer the site does: mandatory tiers, unmet dependencies
	 * and absent partner plugins are all already folded in. A bridge whose plugin
	 * is not installed reports false here, which is what stops the app mounting a
	 * module against routes that do not exist.
	 *
	 * @return array<string,bool>
	 */
	private function features(): array {
		$registry = buddynext_service( 'features' );
		if ( ! $registry instanceof FeatureRegistry ) {
			// No registry means no honest answer, and an empty set reads as "no
			// features" — which is the fail-closed direction.
			return array();
		}

		$flags = array();
		foreach ( array_keys( $registry->catalog() ) as $slug ) {
			$flags[ (string) $slug ] = $registry->is_enabled( (string) $slug );
		}

		return $flags;
	}

	/**
	 * The partner card types a feed can be narrowed to, as an ordered list.
	 *
	 * @return array<int,array{type:string,label:string,icon:string}>
	 */
	private static function card_filters(): array {
		$out = array();
		foreach ( \BuddyNext\Feed\IntegrationActivity::filter_types() as $type => $card ) {
			$out[] = array(
				'type'  => $type,
				'label' => $card['label'],
				'icon'  => $card['icon'],
			);
		}
		return $out;
	}

	/**
	 * Installed integrations, keyed by integration key.
	 *
	 * The app's module gate needs two facts per module — is it switched on, and is
	 * the partner new enough — and `features` can answer neither: its catalogue is
	 * BuddyNext's own features, so Messages, Discussions, Jobs, Courses, Events and
	 * Listings have no key there at all. It is also `map<string,bool>`, so the
	 * version cannot live in it without breaking that shape for clients already
	 * parsing it. Hence a separate block rather than a wider `features`.
	 *
	 * This introduces NO new setting. `enabled` is the owner's existing per-
	 * integration nav toggle from the Integrations screen, and `version` is the
	 * partner's own constant. Both already exist; only the projection is new.
	 *
	 * Only REGISTERED integrations appear, because an integration registers itself
	 * (and only while its plugin is active). Core cannot enumerate a fixed list
	 * without hardcoding one, which would both rot and shut out third-party
	 * integrations the open filter exists to welcome. A client must therefore read
	 * an ABSENT key exactly as it reads `enabled: false` — not installed, so stay
	 * silent. That is the same conclusion, so the gate needs no extra branch.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	private function integrations(): array {
		$out = array();

		foreach ( buddynext_integrations() as $key => $entry ) {
			$key = (string) $key;

			$out[ $key ] = array(
				// The nav aspect specifically: this gates whether the module is
				// reachable in navigation, which is the question a tab is asking.
				// Feed and search are separate owner switches and must not be
				// folded in, or turning off a module's activity cards would also
				// vanish its tab.
				'enabled'        => buddynext_integration_enabled( $key, 'nav' ),
				// False while the partner is installed but not open to members yet
				// (Gamification before launch answers members with 403 wb_gam_not_live).
				'live'           => (bool) ( $entry['live'] ?? true ),
				// isset() is doing the null check too: the registry normalizes an
				// undeclared version to null, and isset() is false for null.
				'version'        => isset( $entry['version'] ) ? (string) $entry['version'] : null,
				// Where the partner's own REST routes live, when it declares them.
				// BuddyNext does not proxy partner data (bridge contract:
				// reference, not embed), so this is how an app finds e.g. the
				// gamification leaderboard the engine already serves. Null means
				// "this integration exposes no namespace of its own", which a
				// client must treat as "nothing to call here" rather than guessing.
				'rest_namespace' => isset( $entry['rest_namespace'] ) ? (string) $entry['rest_namespace'] : null,
				// True when the partner adds panels to the member profile, served by
				// GET members/{id}/portfolio. Additive: an older server has no key.
				// An integration whose Navigation switch is not a profile tab declares
				// has_profile_panel; otherwise the switch implies the panel.
				'profile_panels' => (bool) ( $entry['has_profile_panel'] ?? $entry['has_nav'] ?? false ),
			);
		}

		return $out;
	}

	/**
	 * Server-side limits the app must respect locally.
	 *
	 * Emitted so the client can refuse over-long input before spending a round
	 * trip, and so a member is told the ceiling instead of discovering it as an
	 * opaque error.
	 *
	 * @return array<string,int|bool>
	 */
	private function limits(): array {
		list( $username_min, $username_max ) = \BuddyNext\Profile\Handle::bounds();

		return array(
			'connect_note_max_length' => \BuddyNext\SocialGraph\ConnectionService::note_max(),
			// The owner's "Ask for a note when connecting" switch. The note itself stays optional.
			'connect_note_ask'        => '1' === (string) get_option( 'buddynext_connection_require_note', '0' ),
			'username_min_length'     => $username_min,
			'username_max_length'     => $username_max,
			'max_connections'         => (int) apply_filters( 'buddynext_max_connections', \BuddyNext\SocialGraph\ConnectionService::MAX_CONNECTIONS, get_current_user_id() ),
			// Default MUST match FollowService's enforced write cap (same filter,
			// default 5000) — advertising 7500 here let the app promise a ceiling the
			// server then refused at 5000.
			'max_following'           => (int) apply_filters( 'buddynext_max_following', 5000, get_current_user_id() ),
			// The batch ceiling on GET /feed/viewer-state. The app chunks on this, so
			// it reads from the route's own constant — restating the literal here is
			// how the two drift and the app starts chunking at the wrong size.
			'viewer_state_max_ids'    => \BuddyNext\Feed\FeedController::VIEWER_STATE_MAX_IDS,
			// How many faces each feed item's top_reactors carries. The app derives the
			// "+N others" remainder from reaction_count minus this, so a client that
			// assumes a different size labels the stack wrongly on every card.
			'face_stack_size'         => \BuddyNext\Feed\FeedController::FACE_STACK_SIZE,
		);
	}

	/**
	 * Legal links. Required for App Store review.
	 *
	 * Sourced from what the site already has: WordPress's own privacy page, and
	 * the terms page the registration form already links (also the EULA), and the
	 * email reply-to address as the abuse contact. No new setting: with MediaVerse
	 * active its guidelines link and abuse email are used (WPMediaVerseBridge::app_legal()),
	 * and the buddynext_app_legal filter has the last word. An empty string is an
	 * honest "this site has not set one", which the app answers with Apple's
	 * standard EULA. A placeholder URL would be worse than nothing: it would pass
	 * review and then 404 for a member.
	 *
	 * @return array<string,string>
	 */
	private function legal(): array {
		// Only pages a logged-out visitor can open; a draft would 404 in the app.
		$terms = \BuddyNext\Auth\RegistrationPolicy::legal_page_url( (int) get_option( 'buddynext_terms_page_id', 0 ) );

		$legal = array(
			'privacy_url'    => \BuddyNext\Auth\RegistrationPolicy::legal_page_url( (int) get_option( 'wp_page_for_privacy_policy', 0 ) ),
			'terms_url'      => $terms,
			// The terms members accept at signup are the app's end-user licence.
			'eula_url'       => $terms,
			'guidelines_url' => '',
			// The reply-to address the owner already publishes in every email; '' when unset.
			'abuse_contact'  => sanitize_email( (string) get_option( 'buddynext_email_reply_to', '' ) ),
		);

		/**
		 * Filter the legal block of the mobile app config.
		 *
		 * Supply a community guidelines page or a different abuse contact without a
		 * new setting. Return '' for a key to withhold it.
		 *
		 * @since 1.3.5
		 *
		 * @param array<string,string> $legal privacy_url, terms_url, eula_url, guidelines_url, abuse_contact.
		 */
		$legal = (array) apply_filters( 'buddynext_app_legal', $legal );

		return array_map( 'strval', $legal );
	}

	/**
	 * Website pages the app may send a member to, by name (the shared shape every
	 * Wbcom product's /app/config sends). Sign-in pages come from PageRouter, not
	 * core's wp_login_url(): PageRouter answers core's filters on the front end
	 * only, so in REST core would return wp-login.php or another plugin's page.
	 * Empty values are dropped, so a key is present only when the site has that page.
	 *
	 * @return array<string,string>
	 */
	private function links(): array {
		$links = array(
			'home'           => home_url( '/' ),
			'login'          => \BuddyNext\Core\PageRouter::login_url( '' ),
			'lost_password'  => \BuddyNext\Core\PageRouter::reset_url(),
			'register'       => 'closed' !== \BuddyNext\Auth\RegistrationPolicy::signup_mode() ? \BuddyNext\Core\PageRouter::signup_url( '' ) : '',
			'privacy_policy' => \BuddyNext\Auth\RegistrationPolicy::legal_page_url( (int) get_option( 'wp_page_for_privacy_policy', 0 ) ),
			'terms'          => \BuddyNext\Auth\RegistrationPolicy::legal_page_url( (int) get_option( 'buddynext_terms_page_id', 0 ) ),
		);

		return array_filter( array_map( 'strval', $links ), static fn( string $url ): bool => '' !== $url );
	}

	/**
	 * The site's time contract for the app.
	 *
	 * We are self-hosted, not SaaS: the app renders timestamps in the SITE OWNER's
	 * WordPress timezone (Settings → General), not each viewer's device — so the
	 * app's times match what the web shows for the same content. The server is the
	 * source of the absolute instant (UTC), the app formats relative-then-absolute
	 * in this timezone.
	 *
	 *  - site_timezone : the WP `timezone_string` (e.g. "Asia/Kolkata"). May be ''
	 *    when the owner configured a raw UTC offset instead — the app then falls
	 *    back to gmt_offset.
	 *  - gmt_offset    : the WP `gmt_offset` in hours (float, e.g. 5.5), always set.
	 *  - server_utc    : the server's current instant as UTC ISO-8601 with Z, so
	 *    the app can correct for device-clock skew when computing "x minutes ago".
	 *
	 * @return array{site_timezone:string,gmt_offset:float,server_utc:string}
	 */
	private function time(): array {
		return array(
			'site_timezone' => (string) get_option( 'timezone_string', '' ),
			'gmt_offset'    => (float) get_option( 'gmt_offset', 0 ),
			'server_utc'    => gmdate( 'Y-m-d\TH:i:s\Z' ),
		);
	}

	/**
	 * The `locale` block — the site's language facts for the mobile app.
	 *
	 *  - default         : the site locale as a short code ('en', 'es'), seeding the
	 *    app's initial language when the member has no explicit choice and the device
	 *    language is unavailable.
	 *  - languages       : short codes the site actually ships a compiled catalogue for
	 *    ('en' is always present as the app's bundled fallback). Drives the Settings
	 *    language picker — a site only offers languages it can serve over the air.
	 *  - strings_version : a cache-bust key (newest .mo mtime) so the app refetches its
	 *    OTA strings when the site updates its translations. Filterable for sites that
	 *    prefer to pin it.
	 *
	 * Additive/optional: an app reading an older plugin simply sees no `locale` and
	 * falls back to its bundled languages, so this needs no contract-version bump.
	 *
	 * @return array{default:string,languages:array<int,string>,strings_version:int}
	 */
	private function locale(): array {
		$languages = array( 'en' );
		foreach ( $this->plugin_locales() as $wp_locale ) {
			$short = strtolower( explode( '_', $wp_locale )[0] );
			if ( '' !== $short && ! in_array( $short, $languages, true ) ) {
				$languages[] = $short;
			}
		}

		$default = strtolower( explode( '_', (string) get_locale() )[0] );
		if ( '' === $default ) {
			$default = 'en';
		}

		$version = 0;
		foreach ( (array) glob( BUDDYNEXT_DIR . 'languages/buddynext-*.mo' ) as $path ) {
			$version = max( $version, (int) filemtime( (string) $path ) );
		}

		return array(
			'default'         => $default,
			'languages'       => $languages,
			/**
			 * Filter the OTA strings cache-bust version. Bump (or pin) to control when
			 * the app refetches translated strings for this site.
			 *
			 * @param int $version Default: newest translation-file mtime.
			 */
			'strings_version' => (int) apply_filters( 'buddynext_app_strings_version', $version ),
		);
	}

	/**
	 * The lowest app version this site will serve.
	 *
	 * MIN_APP_VERSION by default (the first store release, so it walls off no one),
	 * raised by the buddynext_min_app_version filter. No owner setting: the floor is
	 * also a store matter. The app treats an empty or unparseable value as "no
	 * floor". See the fail-open note in get_config().
	 *
	 * @return string
	 */
	private function min_app_version(): string {
		/**
		 * Filter the lowest app version this site serves. The app asks for an update below it.
		 *
		 * @since 1.0.9
		 *
		 * @param string $version Semver floor, MIN_APP_VERSION by default.
		 */
		return (string) apply_filters( 'buddynext_min_app_version', self::MIN_APP_VERSION );
	}

	/**
	 * How a native client signs a member in on this site.
	 *
	 * The app renders its sign-in options FROM this block — a provider button
	 * appears only when this site can actually complete that flow, which is
	 * why social_providers reads SocialLogin::ready_providers() (the same
	 * readiness answer the web login uses) instead of re-deriving rules here.
	 *
	 * @return array<string, mixed>
	 */
	private function auth(): array {
		return array(
			// Providers a visitor can use right now: enabled, fully
			// configured, viable on this site. [ {id, label}, … ].
			'social_providers'        => \BuddyNext\Auth\SocialLogin::ready_providers(),

			// The site supports inline two-factor on POST /auth/login
			// (twofa_required + twofa_token in the response).
			'twofactor'               => true,

			// Whether any sign-up is accepted (invite links included), and how:
			// open, approval, invite or closed. The app shows Sign up only for
			// open and approval; invitees arrive through their link.
			'register'                => 'closed' !== \BuddyNext\Auth\RegistrationPolicy::signup_mode(),
			'register_mode'           => \BuddyNext\Auth\RegistrationPolicy::signup_mode(),

			'app_passwords_available' => wp_is_application_passwords_available(),

			// Whether the app's password form can work: the route's own conditions (the app is on, and the site is on
			// https so core issues Application Passwords). Otherwise the app would show a form that only answers 403.
			'password'                => self::app_enabled() && wp_is_application_passwords_available(),

			// The browser bridge: open connect_url in an auth session, sign in
			// by any method, approve, receive the credential on an allowlisted
			// scheme. The query contract is documented on AppConnectService.
			'connect_url'             => AppConnectService::connect_url(),
			'connect_schemes'         => AppConnectService::schemes(),
		);
	}
}
