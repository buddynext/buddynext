<?php // phpcs:disable WordPress.Files.FileName.NotHyphenatedLowercase,WordPress.Files.FileName.InvalidClassFileName -- PSR-4 naming used throughout this plugin.
/**
 * Frontend and admin asset registration and enqueueing.
 *
 * Registers all BuddyNext CSS and JS handles on wp_enqueue_scripts.
 * Individual handles are enqueued lazily by the ShortcodeService,
 * template partials, or the Interactivity API stores.
 *
 * Admin assets (bn-admin.css) are enqueued on admin_enqueue_scripts
 * for any BuddyNext submenu page.
 *
 * Enqueue handles from any template:
 *   wp_enqueue_style( 'bn-feed' );
 *   wp_enqueue_script( 'bn-feed' );
 *
 * @package BuddyNext\Core
 */

declare( strict_types=1 );

namespace BuddyNext\Core;

/**
 * Registers and enqueues BuddyNext frontend assets.
 */
class AssetService {

	/**
	 * Plugin version string — used as cache-buster.
	 */
	private const VERSION = BUDDYNEXT_VERSION;

	/**
	 * Accent folding map for this request, built once by slug_fold_map().
	 *
	 * @var array<string, string>|null
	 */
	private static ?array $slug_fold_map = null;

	/**
	 * Base URL for plugin assets (with trailing slash).
	 *
	 * @var string
	 */
	private string $assets_url;

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->assets_url = BUDDYNEXT_URL . 'assets/';
	}

	/**
	 * Register assets and hook into wp_enqueue_scripts and admin_enqueue_scripts.
	 *
	 * @return void
	 */
	public function init(): void {
		add_action( 'wp_enqueue_scripts', array( $this, 'register_assets' ) );
		add_action( 'wp_enqueue_scripts', array( $this, 'register_script_modules' ) );
		add_action( 'wp_enqueue_scripts', array( $this, 'inject_interactivity_i18n' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_admin_assets' ) );

		/*
		 * Also register on enqueue_block_assets, which fires in the EDITOR as
		 * well as the front end.
		 *
		 * Every block.json names its stylesheet by handle (bn-spaces, bn-profile,
		 * bn-feed …). Those handles were only ever registered on
		 * wp_enqueue_scripts — a front-end-only hook — so inside the block editor
		 * they did not exist, and a block's `style`/`editorStyle` handle resolved
		 * to nothing. That is the real reason every server-rendered preview
		 * painted unstyled in the editor: not a missing declaration, a missing
		 * REGISTRATION (Basecamp 10182433255).
		 *
		 * wp_register_style() is a no-op for a handle that already exists, so
		 * running this in both contexts is safe and keeps one definition of every
		 * handle instead of a second admin-side copy that could drift.
		 */
		add_action( 'enqueue_block_assets', array( $this, 'register_assets' ) );

		// BuddyNext is the style-guide boss: always load bn-base (fonts + tokens)
		// on every frontend page so Jetonomy and WPMediaVerse pick up the design
		// system via their var() token chains regardless of which plugin's page
		// the visitor is on.
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_global_tokens' ), 15 );

		// Cache-bust every BuddyNext asset by its file mtime so CSS/JS edits
		// always reach the browser (the plugin version string stays fixed
		// pre-release). One filter covers all BN handles — front-end + admin.
		add_filter( 'script_module_data_@buddynext/slug', array( $this, 'slug_module_data' ) );
		add_filter( 'script_module_data_@buddynext/password-strength', array( $this, 'password_module_data' ) );
		add_filter( 'style_loader_src', array( $this, 'version_by_mtime' ), 20 );
		add_filter( 'script_loader_src', array( $this, 'version_by_mtime' ), 20 );
	}

	/**
	 * Stamp BuddyNext asset URLs with their file mtime as the `ver` query arg.
	 *
	 * Only rewrites URLs under the BuddyNext plugin directory; everything else
	 * passes through untouched.
	 *
	 * @param string $src Asset source URL.
	 * @return string
	 */
	public function version_by_mtime( string $src ): string {
		if ( ! defined( 'BUDDYNEXT_URL' ) || ! defined( 'BUDDYNEXT_DIR' ) ) {
			return $src;
		}
		$base = (string) constant( 'BUDDYNEXT_URL' );
		if ( 0 !== strpos( $src, $base ) ) {
			return $src;
		}
		$path = constant( 'BUDDYNEXT_DIR' ) . substr( strtok( $src, '?' ), strlen( $base ) );
		if ( is_file( $path ) ) {
			$base_ver = defined( 'BUDDYNEXT_VERSION' ) ? (string) BUDDYNEXT_VERSION : '';
			$src      = add_query_arg( 'ver', $base_ver . '.' . (string) filemtime( $path ), $src );
		}
		return $src;
	}

	/**
	 * Enqueue the base stylesheet (fonts + token attachment point) globally.
	 *
	 * Fires at priority 15 — after register_assets() (10) registers the handles,
	 * before TokenService::attach_tokens() (20) injects the inline CSS.
	 */
	public function enqueue_global_tokens(): void {
		if ( ! is_admin() ) {
			wp_enqueue_style( 'bn-base' );

			// Header chrome (search icon, guest Log In / Register, and for members the
			// bell + messages + avatar dropdown) can render in ANY theme's header — via
			// the block, the shortcode, or a per-theme auto-place shim — so its CSS
			// loads site-wide, for guests too.
			wp_enqueue_style( 'bn-header' );
			if ( is_user_logged_in() ) {
				// The account menu's open state is a real toggle, so its script
				// travels with the section's CSS rather than with a hub bundle.
				wp_enqueue_script( 'bn-header-user-menu' );
			}
		}
	}

	/**
	 * Register the shared admin dialog helper (and the tokens it renders against)
	 * on every admin screen.
	 *
	 * Registration only — nothing is emitted until a caller enqueues it, so this
	 * costs an unvisited admin page nothing. The point is reachability: a handle
	 * that is not registered cannot be depended on, and WordPress skips an
	 * unknown dependency silently rather than erroring, so the failure shows up
	 * as `window.bnConfirm is undefined` at runtime on a screen nobody tested.
	 *
	 * The token chain comes with it deliberately. bn-admin-dialogs.css is written
	 * against --bn-* tokens; loading it without bn-base would render the modal
	 * against unresolved var() fallbacks — a dialog with no surface colour is not
	 * an improvement on window.confirm().
	 *
	 * @return void
	 */
	private function register_admin_dialogs(): void {
		wp_register_style(
			'bn-fonts',
			$this->assets_url . 'css/bn-fonts.css',
			array(),
			self::VERSION
		);

		// The v2 --bn-* token source (canvas, ink, accent ramp, etc.). Without
		// this the admin surface renders against unresolved aliases.
		wp_register_style(
			'bn-base',
			$this->assets_url . 'css/bn-base.css',
			array( 'bn-fonts' ),
			self::VERSION
		);

		wp_register_style(
			'bn-admin-dialogs',
			$this->assets_url . 'css/bn-admin-dialogs.css',
			array( 'bn-base' ),
			self::VERSION
		);
		wp_register_script(
			'bn-admin-dialogs',
			$this->assets_url . 'js/admin/bn-admin-dialogs.js',
			array( 'wp-i18n' ),
			self::VERSION,
			true
		);
		wp_set_script_translations( 'bn-admin-dialogs', 'buddynext', BUDDYNEXT_DIR . 'languages' );
	}

	/**
	 * Register the two focus modules shared by the front end and wp-admin.
	 *
	 * `@buddynext/focus-trap` holds trapFocus(), keepFocus() and returnFocus() and has no side
	 * effects. `@buddynext/modal-a11y` is the ONE modal keyboard-accessibility
	 * primitive: focus-in, focus-trap, focus-return and Escape-to-close for every
	 * .bn-modal-backdrop, plus keepFocus() on the page so a busy or swapped button
	 * keeps focus. On the front end it is a side-effect import of nav-init, so it
	 * loads wherever any feature store loads and its observers persist across
	 * client navigations. In wp-admin it is enqueued directly on BuddyNext screens;
	 * it does not pull in shell-dialog, whose window.bnConfirm / bnToast would
	 * replace the admin versions (bn-admin-dialogs.js).
	 *
	 * @return void
	 */
	private function register_focus_modules(): void {
		wp_register_script_module(
			'@buddynext/focus-trap',
			$this->assets_url . 'js/shell/focus-trap.js',
			array(),
			$this->module_version( 'js/shell/focus-trap.js' )
		);
		wp_register_script_module(
			'@buddynext/modal-a11y',
			$this->assets_url . 'js/shell/modal-a11y.js',
			array( array( 'id' => '@buddynext/focus-trap' ) ),
			$this->module_version( 'js/shell/modal-a11y.js' )
		);
	}

	/**
	 * Enqueue BuddyNext admin CSS on BuddyNext admin pages.
	 *
	 * Only fires when the current admin page slug contains 'buddynext'
	 * (covers both the top-level page and all submenu pages).
	 *
	 * @param string $hook_suffix The hook suffix for the current admin page.
	 * @return void
	 */
	public function enqueue_admin_assets( string $hook_suffix ): void {
		// Register the shared dialog helper on EVERY admin screen, before the
		// BuddyNext-page gate below.
		//
		// Registering costs nothing — no markup is emitted until something
		// enqueues it — but it is what lets a surface OUTSIDE the BN admin
		// declare `bn-admin-dialogs` as a dependency and actually get it.
		// Without this the handle only existed on BN pages, so integration
		// screens that render on a partner's admin page (the Learnomy
		// community-link card sits on the Learnomy course/Space editor) could
		// not depend on it: WordPress skips an unregistered dependency in
		// silence, the script still loads, and `window.bnConfirm` is simply
		// undefined at runtime. That is exactly why that card still used
		// window.confirm()/alert() — the compliant option was unreachable
		// from where it renders.
		$this->register_admin_dialogs();

		if ( false === strpos( $hook_suffix, 'buddynext' ) ) {
			return;
		}

		// bn-fonts + bn-base (the --bn-* token source) are registered by
		// register_admin_dialogs() above, which runs before the page gate.

		// bn-admin.css holds tokens, shared components, and shared primitives.
		// Page-specific blocks (members, email editor, nav manager) used to
		// live in this file and have been split out below. Each is enqueued
		// only on the page it serves so we don't ship 1.5k lines of Members
		// CSS to the Email editor and vice versa.
		wp_enqueue_style(
			'bn-admin',
			$this->assets_url . 'css/bn-admin.css',
			array( 'bn-fonts', 'bn-base' ),
			self::VERSION
		);

		// Shared confirm-modal + toast helper — replaces browser
		// confirm()/alert() across every BN admin surface. Loaded site-wide
		// on BN admin so `data-bn-confirm` works regardless of which tab
		// rendered the link/button/form. Registration happens earlier (see
		// register_admin_dialogs) so off-hub surfaces can depend on it too.
		wp_enqueue_style( 'bn-admin-dialogs' );
		wp_enqueue_script( 'bn-admin-dialogs' );

		// Keyboard focus for every admin modal (.bn-modal-backdrop: Tab trap,
		// focus-in, focus-return, Escape) and for buttons that disable themselves
		// while they work. bn-admin-dialogs.js reaches the same trap through
		// window.bnTrapFocus, which this module sets.
		$this->register_focus_modules();
		wp_enqueue_script_module( '@buddynext/modal-a11y' );

		// Members admin (Members + Member Types + Profile Fields + Avatar
		// Settings + Member Type Field). Lives at ?page=buddynext-members.
		if ( false !== strpos( $hook_suffix, 'buddynext-members' ) ) {
			wp_enqueue_style(
				'bn-admin-members',
				$this->assets_url . 'css/bn-admin-members.css',
				array( 'bn-admin' ),
				self::VERSION
			);
		}

		// Shared taxonomy editor (Member Types tab + Spaces > Categories subtab).
		// Both surfaces render templates/parts/taxonomy-editor.php, so the editor
		// CSS + live-preview JS load on either page. The script is registered on
		// every BuddyNext screen so another editor form (Pro's member labels) can
		// enqueue the handle for its [data-bn-tax-editor] form instead of copying it.
		wp_register_script(
			'bn-admin-taxonomy',
			$this->assets_url . 'js/admin/taxonomy-editor.js',
			array( 'wp-i18n' ),
			self::VERSION,
			true
		);
		wp_set_script_translations( 'bn-admin-taxonomy', 'buddynext', BUDDYNEXT_DIR . 'languages' );
		wp_add_inline_script( 'bn-admin-taxonomy', 'var bnSlugFold = ' . wp_json_encode( self::slug_fold_map() ) . ';', 'before' );
		if ( false !== strpos( $hook_suffix, 'buddynext-members' )
			|| false !== strpos( $hook_suffix, 'buddynext-spaces' ) ) {
			wp_enqueue_style(
				'bn-admin-taxonomy',
				$this->assets_url . 'css/bn-admin-taxonomy.css',
				array( 'bn-admin' ),
				self::VERSION
			);
			wp_enqueue_script( 'bn-admin-taxonomy' );
		}

		// Shared media-library picker for single-image fields
		// (AdminPageBase::render_media_row). Registered on every BN admin page
		// so any consumer — including Pro's White-label tab — enqueues the same
		// handle instead of rolling its own; enqueued below only where free
		// renders a media row.
		wp_register_script(
			'bn-admin-media',
			$this->assets_url . 'js/admin/media-picker.js',
			array( 'wp-i18n' ),
			self::VERSION,
			true
		);
		wp_set_script_translations( 'bn-admin-media', 'buddynext', BUDDYNEXT_DIR . 'languages' );

		// Settings → Appearance: the media picker drives the Logo field, and the
		// core code editor (CodeMirror) upgrades the Custom CSS textarea. Both
		// fall back gracefully — plain URL input / plain textarea — when
		// unavailable (user disabled syntax highlighting, blocked JS).
		// The single-image media picker (AdminPageBase::render_media_row) drives the
		// Appearance Logo field AND the Registration auth-panel banner field, so it
		// is enqueued on either tab.
		if ( \BuddyNext\Admin\AdminHub::is_tab_active( 'appearance' )
			|| \BuddyNext\Admin\AdminHub::is_tab_active( 'registration' ) ) {
			wp_enqueue_media();
			wp_enqueue_script( 'bn-admin-media' );
		}

		// Appearance also upgrades the Custom CSS textarea with the core code editor.
		if ( \BuddyNext\Admin\AdminHub::is_tab_active( 'appearance' ) ) {
			$bn_editor = wp_enqueue_code_editor( array( 'type' => 'text/css' ) );
			if ( false !== $bn_editor ) {
				wp_add_inline_script(
					'code-editor',
					sprintf(
						'( function() { var bnInitCssEditor = function() { if ( window.wp && wp.codeEditor && document.getElementById( "bn-custom-css" ) ) { wp.codeEditor.initialize( "bn-custom-css", %s ); } }; if ( "loading" === document.readyState ) { document.addEventListener( "DOMContentLoaded", bnInitCssEditor ); } else { bnInitCssEditor(); } } )();',
						wp_json_encode( $bn_editor )
					)
				);
			}
		}

		// Email Templates editor — wherever the central placement map routes the
		// 'templates' tab (Notifications section). Gating on the tab slug keeps
		// its assets attached no matter which section owns it.
		if ( \BuddyNext\Admin\AdminHub::is_tab_active( 'templates' ) ) {
			wp_enqueue_style(
				'bn-admin-email',
				$this->assets_url . 'css/bn-admin-email.css',
				array( 'bn-admin' ),
				self::VERSION
			);
			wp_enqueue_script(
				'bn-email-editor',
				$this->assets_url . 'js/admin/email-editor.js',
				array( 'wp-i18n' ),
				self::VERSION,
				true
			);
			wp_set_script_translations( 'bn-email-editor', 'buddynext', BUDDYNEXT_DIR . 'languages' );

			// Pass the REAL branded shell + sample merge-tag values so the editor
			// preview is byte-identical to a genuine send (one uniform header +
			// footer) and never shows raw {{tokens}}.
			wp_localize_script(
				'bn-email-editor',
				'bnEmailEditorPreview',
				array(
					'shell'  => \BuddyNext\Notifications\EmailSender::brand_wrap( '{{BNBODY}}', '{{BNSUBJECT}}' ),
					'sample' => array(
						'site_name'       => wp_specialchars_decode( buddynext_site_name(), ENT_QUOTES ), // decode-ok: sample value for the admin-only email preview, whose body the same admin authors as HTML; real sends escape tokens in EmailSender.
						'site_url'        => home_url( '/' ),
						'user_name'       => __( 'Alex Rivera', 'buddynext' ),
						'first_name'      => __( 'Alex', 'buddynext' ),
						'user_email'      => 'alex@example.com',
						'actor_name'      => __( 'Jordan Lee', 'buddynext' ),
						'follower_name'   => __( 'Jordan Lee', 'buddynext' ),
						'connector_name'  => __( 'Jordan Lee', 'buddynext' ),
						'mentioner_name'  => __( 'Jordan Lee', 'buddynext' ),
						'reactor_name'    => __( 'Jordan Lee', 'buddynext' ),
						'commenter_name'  => __( 'Jordan Lee', 'buddynext' ),
						'sharer_name'     => __( 'Jordan Lee', 'buddynext' ),
						'login_url'       => class_exists( \BuddyNext\Core\PageRouter::class ) ? \BuddyNext\Core\PageRouter::login_url( '' ) : home_url( '/' ),
						'action_url'      => home_url( '/' ),
						'unsubscribe_url' => '#',
						'current_year'    => gmdate( 'Y' ),
					),
				)
			);
		}

		// Navigation Manager — wherever the 'navigation' tab is routed.
		if ( \BuddyNext\Admin\AdminHub::is_tab_active( 'navigation' ) ) {
			wp_enqueue_style(
				'bn-admin-nav',
				$this->assets_url . 'css/bn-admin-nav.css',
				array( 'bn-admin' ),
				self::VERSION
			);
		}

		// Stamp v2 theme + density attributes on the admin <html> so the
		// [data-bn-*] selectors fire on every BuddyNext admin page.
		add_filter(
			'language_attributes',
			static function ( string $output ): string {
				if ( false !== strpos( $output, 'data-bn-theme=' ) ) {
					return $output;
				}
				return $output . ' data-bn-theme="light" data-bn-density="comfortable"';
			}
		);
	}

	/**
	 * Register all CSS and JS handles.
	 *
	 * Nothing is enqueued here — handles are activated on demand by templates.
	 *
	 * @return void
	 */
	public function register_assets(): void {
		$v = self::VERSION;

		// ── Web fonts — self-hosted Inter + Plus Jakarta Sans ─────────────────
		// Fonts live in assets/fonts/ — no Google Fonts, no network dependency.
		// bn-base depends on this so fonts load whenever BuddyNext is active.
		// Theme override: if the active theme's theme.json defines a "body" or
		// "display" font-family preset, WordPress generates
		// --wp--preset--font-family--body / --wp--preset--font-family--display
		// which override --font-body / --font-display in TokenService.
		wp_register_style(
			'bn-fonts',
			$this->assets_url . 'css/bn-fonts.css',
			array(),
			$v
		);

		// ── Global base styles ─────────────────────────────────────────────────
		wp_register_style(
			'bn-base',
			$this->assets_url . 'css/bn-base.css',
			array( 'bn-fonts' ),
			$v
		);

		// ── Hub shell styles (full-viewport canvas, rail, optional right sidebar) ──
		// Loaded on every BuddyNext hub by PageRouter::enqueue_hub_assets().
		// Depends on bn-base for the token system.
		wp_register_style(
			'bn-shell',
			$this->assets_url . 'css/bn-shell.css',
			array( 'bn-base' ),
			$v
		);

		// ── Block frontend styles ──────────────────────────────────────────────
		// The same stylesheet the buddynext/* blocks load via block.json, exposed
		// as a first-class handle so the [buddynext_search] shortcode and the
		// buddynext_search_bar() helper can style themselves on a classic-theme
		// page that carries no block. Depends on bn-base for the --bn-* tokens
		// (which already load site-wide via enqueue_global_tokens()).
		wp_register_style(
			'bn-blocks',
			$this->assets_url . 'css/blocks.css',
			array( 'bn-base' ),
			$v
		);

		// ── Shell font-scale + theme bootstrap script ──────────────────────────
		// Classic script (not a module) — must run before the rail renders
		// so saved preferences are applied without a flash. Loaded in the
		// head and runs immediately. Themes that ship font-scale / theme
		// controls trigger updates via the data-bn-action attributes
		// documented in the script header.
		wp_register_script(
			'bn-shell-font-scale',
			$this->assets_url . 'js/shell/font-scale.js',
			array( 'wp-i18n' ),
			$v,
			false
		);
		wp_set_script_translations( 'bn-shell-font-scale', 'buddynext', BUDDYNEXT_DIR . 'languages' );

		// ── Shell extras (search overlay, notif dropdown, hover card, shortcuts) ─
		// Loaded in the footer so it can hydrate any shell-level UI surfaces.
		// Data is localized by PageRouter::enqueue_hub_assets() into
		// window.bnShellData before this script runs.
		// The bottom bar's More sheet, alone so the Jetonomy bridge can load it without the shell.
		wp_register_script(
			'bn-mobile-more',
			$this->assets_url . 'js/shell/mobile-more.js',
			array(),
			$v,
			true
		);
		wp_register_script(
			'bn-shell-extras',
			$this->assets_url . 'js/shell/extras.js',
			array( 'wp-i18n', 'bn-mobile-more' ),
			$v,
			true
		);
		wp_set_script_translations( 'bn-shell-extras', 'buddynext', BUDDYNEXT_DIR . 'languages' );

		// ── Account menu disclosure ────────────────────────────────────────────
		// Ships with the header CSS rather than the hub bundles: the header
		// section renders in ANY theme, through the block, the shortcode or a
		// per-theme shim, on ordinary theme pages as well as hub pages. Fully
		// delegated from the document, so it needs no data and no mount point and
		// survives a client-side navigation.
		// Open-a-panel pattern (prefetch on intent, cached reopen, delayed
		// placeholder). A classic script on window.bnPanel so the module post-card
		// reaches it too; every caller falls back to a plain fetch without it.
		wp_register_script(
			'bn-panel-cache',
			$this->assets_url . 'js/shell/panel-cache.js',
			array(),
			$this->module_version( 'js/shell/panel-cache.js' ),
			true
		);
		wp_register_script(
			'bn-header-user-menu',
			$this->assets_url . 'js/header/user-menu.js',
			array( 'bn-panel-cache' ),
			$this->module_version( 'js/header/user-menu.js' ),
			true
		);

		// ── Feature CSS (each depends on the base) ─────────────────────────────
		$feature_styles = array(
			'bn-feed',
			'bn-explore',
			'bn-profile',
			'bn-spaces',
			'bn-members',
			'bn-messages',
			'bn-notifications',
			'bn-notification-prefs',
			'bn-search',
			'bn-hashtags',
			'bn-auth',
			'bn-onboarding',
			'bn-gamification',
			'bn-moderation',
			// bn-connections removed: the file no longer exists (its styles moved into
			// bn-members / bn-profile), but the handle stayed registered here and 404'd
			// wherever it was pulled in. Nothing enqueues 'connections' as a feature, and
			// the connections sub-route already loads bn-profile, so there is nothing to
			// re-home.
			'bn-header',
			'bn-settings',
			'bn-media-upload',
			'bn-space-files',
		);

		// A few feature stylesheets reuse another feature's shared component and
		// therefore depend on it (not just bn-base). bn-spaces renders space
		// member cards through the shared .bn-md-card component, which lives in
		// bn-members.css — so it must load alongside bn-spaces. The media upload
		// composer styles the same tiles bn-media.css owns, so it loads after it.
		$extra_style_deps = array(
			'bn-spaces'       => array( 'bn-members' ),
			'bn-media-upload' => array( 'bn-media' ),
		);

		foreach ( $feature_styles as $handle ) {
			$slug = str_replace( 'bn-', '', $handle );
			$deps = array_merge( array( 'bn-base' ), $extra_style_deps[ $handle ] ?? array() );
			wp_register_style(
				$handle,
				$this->assets_url . 'css/' . $handle . '.css',
				$deps,
				$v
			);
		}
	}

	/**
	 * Register BuddyNext Interactivity API stores as WordPress Script Modules.
	 *
	 * WordPress 6.5+ uses the Script Modules system for the Interactivity API.
	 * Store files are ES modules that import from '@wordpress/interactivity'.
	 * Registered IDs follow the '@buddynext/{feature}' convention.
	 *
	 * @return void
	 */
	public function register_script_modules(): void {
		// Shared shell modules — used as dependencies by feature stores.
		// `@buddynext/shell-dialog` exposes bnConfirm/bnPrompt/bnToast for
		// stores that need accessible replacements for window.confirm/prompt.
		$this->register_focus_modules();
		wp_register_script_module(
			'@buddynext/shell-dialog',
			$this->assets_url . 'js/shell/dialog.js',
			array( array( 'id' => '@buddynext/focus-trap' ) ),
			$this->module_version( 'js/shell/dialog.js' )
		);

		// `@buddynext/rest-client` is the single front-end REST client
		// (restFetch + automatic stale-nonce refresh). Every feature store
		// imports it; it depends on shell-dialog for the error toast.
		wp_register_script_module(
			'@buddynext/rest-client',
			$this->assets_url . 'js/shell/rest-client.js',
			array( array( 'id' => '@buddynext/shell-dialog' ) ),
			$this->module_version( 'js/shell/rest-client.js' )
		);

		// `@buddynext/qrcode` — vendored QR encoder (qrcode-generator, MIT), used
		// by the two-factor enrolment panel to render the otpauth:// provisioning
		// URI as something a phone camera can read.
		//
		// Vendored rather than loaded from a CDN, deliberately: a member enrolling
		// in two-factor must not depend on a third-party host being reachable, and
		// the plugin has to work on a site with no outbound access. Same policy
		// libs/ follows for PHP. Provenance is recorded in assets/js/vendor/README.md.
		wp_register_script_module(
			'@buddynext/qrcode',
			$this->assets_url . 'js/vendor/qrcode.js',
			array(),
			$this->module_version( 'js/vendor/qrcode.js' )
		);

		// `@buddynext/popover` keeps an absolutely-positioned popover inside the
		// viewport. Chrome rather than feed logic — it lived in feed/shared.js
		// until the spaces sort + notification popovers needed it, and a spaces
		// store importing `@buddynext/feed-shared` for it would have implied a
		// dependency that is not really there.
		wp_register_script_module(
			'@buddynext/popover',
			$this->assets_url . 'js/shell/popover.js',
			array(),
			$this->module_version( 'js/shell/popover.js' )
		);

		// `@buddynext/slug` folds accents in live slug previews with the table
		// sanitize_title() uses, so a previewed address is the saved one.
		wp_register_script_module(
			'@buddynext/slug',
			$this->assets_url . 'js/shell/slug.js',
			array(),
			$this->module_version( 'js/shell/slug.js' )
		);

		// `@buddynext/password-strength` scores passwords with core's zxcvbn against the
		// server's minimum (PasswordPolicy), for sign-up, reset and the account change.
		wp_register_script_module(
			'@buddynext/password-strength',
			$this->assets_url . 'js/shell/password-strength.js',
			array(),
			$this->module_version( 'js/shell/password-strength.js' )
		);

		// `@buddynext/nav-init` exposes onNavReady() — the uniform init binder
		// every store uses so imperative setup re-runs after a client-side
		// navigation (buddynext:navigated), not only on DOMContentLoaded. It also
		// side-effect-imports modal-a11y so the modal primitive loads everywhere a
		// store does.
		wp_register_script_module(
			'@buddynext/nav-init',
			$this->assets_url . 'js/shell/nav-init.js',
			array( array( 'id' => '@buddynext/modal-a11y' ) ),
			$this->module_version( 'js/shell/nav-init.js' )
		);

		// `@buddynext/presence` keeps a signed-in member "online" across client
		// navigation, a tab coming back into view, and page-cached views: an
		// event-driven POST to /me/presence/heartbeat, at most once per ~4 minutes
		// per tab. No timer. Enqueued by PresenceService::enqueue_ping().
		wp_register_script_module(
			'@buddynext/presence',
			$this->assets_url . 'js/shell/presence.js',
			array( array( 'id' => '@buddynext/rest-client' ) ),
			$this->module_version( 'js/shell/presence.js' )
		);

		// `@buddynext/navigate` owns the bare-`buddynext` store's navigate
		// action. The Interactivity router loads as a dynamic dependency, so it
		// is fetched once on the first client-side navigation and reused.
		// Write hub (Member Blog's post page in the shell): fills Member Blog's
		// empty title field with the title typed in the composer's Article tab.
		// Enqueued by MemberBlogBridge::enqueue_title_prefill() only when there
		// is a title to carry.
		wp_register_script_module(
			'@buddynext/blog-write-prefill',
			$this->assets_url . 'js/blog/write-prefill.js',
			array(),
			$this->module_version( 'js/blog/write-prefill.js' )
		);

		// Write hub: the crop preview under Member Blog's featured-image box.
		wp_register_script_module(
			'@buddynext/blog-write-crop',
			$this->assets_url . 'js/blog/write-crop.js',
			array(),
			$this->module_version( 'js/blog/write-crop.js' )
		);

		wp_register_script_module(
			'@buddynext/navigate',
			$this->assets_url . 'js/shell/navigate.js',
			array(
				array( 'id' => '@wordpress/interactivity' ),
				array(
					'id'     => '@wordpress/interactivity-router',
					'import' => 'dynamic',
				),
			),
			$this->module_version( 'js/shell/navigate.js' )
		);

		// Feed + media sub-modules — split out of feed/store.js and media stores by
		// responsibility and pulled in as their static (side-effect / named) imports.
		// Registered as first-class script modules, rather than left as bare relative
		// imports, so WordPress emits VERSIONED import-map entries for them. Otherwise
		// the browser resolves '../media/upload-core.js' & './shared.js' to unversioned
		// URLs that stick in the 10-year immutable HTTP cache and break the whole page
		// after any release that edits them ("does not provide an export named …").
		// Versioning here mirrors the feature stores, so an edit always reaches the
		// browser via module_version()'s mtime-busted import-map URL.
		wp_register_script_module(
			'@buddynext/feed-shared',
			$this->assets_url . 'js/feed/shared.js',
			array(),
			$this->module_version( 'js/feed/shared.js' )
		);
		wp_register_script_module(
			'@buddynext/upload-core',
			$this->assets_url . 'js/media/upload-core.js',
			array( array( 'id' => '@buddynext/rest-client' ) ),
			$this->module_version( 'js/media/upload-core.js' )
		);
		// `@buddynext/relation-remove` is the unblock / unmute / unrestrict click
		// handler the profile and notifications stores pull in as a side effect.
		wp_register_script_module(
			'@buddynext/relation-remove',
			$this->assets_url . 'js/social/relation-remove.js',
			array(
				array( 'id' => '@buddynext/rest-client' ),
				array( 'id' => '@buddynext/nav-init' ),
			),
			$this->module_version( 'js/social/relation-remove.js' )
		);
		// `@buddynext/cover-reposition` is the single drag-to-pan / zoom modal
		// shared by the member profile cover and the space cover, so both frame a
		// cover identically. Pure DOM (no store internals), hence no deps.
		wp_register_script_module(
			'@buddynext/cover-reposition',
			$this->assets_url . 'js/media/cover-reposition.js',
			array(),
			$this->module_version( 'js/media/cover-reposition.js' )
		);
		// The avatar crop dialog, shared by Edit Profile and the media viewer's
		// "Use as profile photo".
		wp_register_script_module(
			'@buddynext/avatar-crop',
			$this->assets_url . 'js/media/avatar-crop.js',
			array( array( 'id' => '@buddynext/shell-dialog' ) ),
			$this->module_version( 'js/media/avatar-crop.js' )
		);
		// "Use as profile / cover photo" in the media viewer. Everything it needs is
		// imported on first use, so a page view loads only this small listener.
		wp_register_script_module(
			'@buddynext/use-photo',
			$this->assets_url . 'js/media/use-photo.js',
			array(
				array(
					'id'     => '@buddynext/rest-client',
					'import' => 'dynamic',
				),
				array(
					'id'     => '@buddynext/shell-dialog',
					'import' => 'dynamic',
				),
				array(
					'id'     => '@buddynext/avatar-crop',
					'import' => 'dynamic',
				),
				array(
					'id'     => '@buddynext/cover-reposition',
					'import' => 'dynamic',
				),
			),
			$this->module_version( 'js/media/use-photo.js' )
		);
		wp_register_script_module(
			'@buddynext/feed-tabs',
			$this->assets_url . 'js/feed/tabs.js',
			array( array( 'id' => '@wordpress/interactivity' ) ),
			$this->module_version( 'js/feed/tabs.js' )
		);
		wp_register_script_module(
			'@buddynext/feed-share-modal',
			$this->assets_url . 'js/feed/share-modal.js',
			array(
				array( 'id' => '@wordpress/interactivity' ),
				array( 'id' => '@buddynext/rest-client' ),
				array( 'id' => '@buddynext/feed-shared' ),
			),
			$this->module_version( 'js/feed/share-modal.js' )
		);
		// `@buddynext/initials` mirrors AvatarService::initials_for() for avatar
		// placeholders a store draws, so they match the server-rendered ones.
		wp_register_script_module(
			'@buddynext/initials',
			$this->assets_url . 'js/shell/initials.js',
			array(),
			$this->module_version( 'js/shell/initials.js' )
		);
		wp_register_script_module(
			'@buddynext/feed-post-card',
			$this->assets_url . 'js/feed/post-card.js',
			array(
				array( 'id' => '@wordpress/interactivity' ),
				array( 'id' => '@buddynext/shell-dialog' ),
				array( 'id' => '@buddynext/rest-client' ),
				array( 'id' => '@buddynext/upload-core' ),
				array( 'id' => '@buddynext/feed-shared' ),
				array( 'id' => '@buddynext/popover' ),
				array( 'id' => '@buddynext/initials' ),
			),
			$this->module_version( 'js/feed/post-card.js' )
		);
		wp_register_script_module(
			'@buddynext/feed-composer',
			$this->assets_url . 'js/feed/composer.js',
			array(
				array( 'id' => '@wordpress/interactivity' ),
				array( 'id' => '@buddynext/shell-dialog' ),
				array( 'id' => '@buddynext/rest-client' ),
				array( 'id' => '@buddynext/nav-init' ),
				array( 'id' => '@buddynext/upload-core' ),
				array( 'id' => '@buddynext/feed-shared' ),
				array( 'id' => '@buddynext/popover' ),
			),
			$this->module_version( 'js/feed/composer.js' )
		);

		$feature_modules = array(
			'@buddynext/feed'               => 'feed/store',
			'@buddynext/profile'            => 'profile/store',
			'@buddynext/spaces'             => 'spaces/store',
			'@buddynext/members'            => 'members/store',
			'@buddynext/messages'           => 'messages/store',
			'@buddynext/notifications'      => 'notifications/store',
			'@buddynext/notification-prefs' => 'notifications/prefs-store',
			'@buddynext/search'             => 'search/store',
			'@buddynext/hashtags'           => 'hashtags/store',
			'@buddynext/auth'               => 'auth/store',
			'@buddynext/auth-login'         => 'auth/login-store',
			'@buddynext/auth-signup'        => 'auth/signup-store',
			'@buddynext/auth-verify'        => 'auth/verify-store',
			'@buddynext/auth-reset'         => 'auth/reset-store',
			'@buddynext/auth-connect-app'   => 'auth/connect-app-store',
			'@buddynext/onboarding'         => 'onboarding/store',
			'@buddynext/gamification'       => 'gamification/store',
			'@buddynext/moderation'         => 'moderation/store',
			'@buddynext/space-members'      => 'space-members/store',
			'@buddynext/space-fields'       => 'space-fields/store',
			'@buddynext/social-buttons'     => 'social/follow-store',
			'@buddynext/media-upload'       => 'media/upload-store',
			'@buddynext/media-albums'       => 'media/albums-store',
			'@buddynext/community-admin'    => 'community-admin/store',
			'@buddynext/space-files'        => 'space-files/store',
			'@buddynext/file-upload'        => 'media/file-upload',
		);

		// Feature stores that import from ../shell/dialog.js need the
		// shell-dialog module declared as a dependency so WP emits the
		// correct import-map entry and the browser fetches it as a module.
		$shell_dialog_consumers = array(
			'@buddynext/feed',
			'@buddynext/moderation',
			'@buddynext/space-members',
			'@buddynext/space-fields',
			'@buddynext/profile',
			'@buddynext/members',
			'@buddynext/social-buttons',
			'@buddynext/messages',
			'@buddynext/media-upload',
			'@buddynext/media-albums',
			'@buddynext/community-admin',
			'@buddynext/file-upload',
			'@buddynext/spaces',
		);

		foreach ( $feature_modules as $id => $path ) {
			// Every store imports the shared REST client and the nav-init
			// helper, so both are declared as dependencies uniformly (the
			// browser still only fetches what a module actually imports).
			$deps = array(
				array( 'id' => '@wordpress/interactivity' ),
				array( 'id' => '@buddynext/rest-client' ),
				array( 'id' => '@buddynext/nav-init' ),
			);
			if ( in_array( $id, $shell_dialog_consumers, true ) ) {
				$deps[] = array( 'id' => '@buddynext/shell-dialog' );
			}
			// The spaces store clamps its sort + notification popovers back inside
			// the viewport; declared so WP emits the import-map entry.
			if ( '@buddynext/spaces' === $id ) {
				$deps[] = array( 'id' => '@buddynext/popover' );
			}
			// Every form where a member chooses a password scores it the same way.
			if ( in_array( $id, array( '@buddynext/auth-signup', '@buddynext/auth-reset', '@buddynext/profile' ), true ) ) {
				$deps[] = array( 'id' => '@buddynext/password-strength' );
			}
			if ( '@buddynext/onboarding' === $id ) {
				$deps[] = array( 'id' => '@buddynext/initials' );
			}
			// Profile and space covers share one reposition modal (drag-to-pan /
			// scroll-to-zoom), so both import @buddynext/cover-reposition.
			if ( '@buddynext/profile' === $id ) {
				$deps[] = array( 'id' => '@buddynext/avatar-crop' );
			}
			if ( '@buddynext/profile' === $id || '@buddynext/spaces' === $id ) {
				$deps[] = array( 'id' => '@buddynext/cover-reposition' );
				// The handle box and the new-space address preview their slug.
				$deps[] = array( 'id' => '@buddynext/slug' );
			}
			// The feed paginates by letting the Interactivity Router swap its region
			// (actions.loadMore) — the only supported way to add cards that are actually
			// hydrated, since the API hydrates islands present at first paint and injected
			// markup stays inert. Declared dynamic, exactly as @buddynext/navigate does, so
			// the router is fetched on the first Load-more click rather than on every feed
			// page view.
			// Feed pagination, and the owner's people list after accepting a
			// request (social/follow-store.js), re-render through the router.
			if ( '@buddynext/feed' === $id || '@buddynext/social-buttons' === $id ) {
				$deps[] = array(
					'id'     => '@wordpress/interactivity-router',
					'import' => 'dynamic',
				);
			}
			// The profile store renders the two-factor enrolment QR. Declared
			// dynamic so the 52KB encoder is fetched only when a member actually
			// opens enrolment, not on every profile page view.
			if ( '@buddynext/profile' === $id ) {
				$deps[] = array(
					'id'     => '@buddynext/qrcode',
					'import' => 'dynamic',
				);
			}
			// The feed store side-effect imports its split sub-modules (tabs,
			// share-modal, composer, post-card) and pulls shared helpers; declare
			// them so WP emits a versioned import-map entry for each (see the
			// sub-module registrations above). Without this the bare specifiers
			// would not resolve and the deep modules would stay unversioned.
			if ( '@buddynext/feed' === $id ) {
				$deps[] = array( 'id' => '@buddynext/feed-shared' );
				$deps[] = array( 'id' => '@buddynext/feed-tabs' );
				$deps[] = array( 'id' => '@buddynext/feed-share-modal' );
				$deps[] = array( 'id' => '@buddynext/feed-composer' );
				$deps[] = array( 'id' => '@buddynext/feed-post-card' );
			}
			// Media stores import the shared upload core (validate/preview/upload
			// helpers) — declare it so its import-map entry is versioned too.
			// The messages store previews attachments with it as well. It imported
			// the file by relative path until 1.2.5, which is exactly the stale-cache
			// failure described above: an old cached copy without mediaPreview broke
			// sending for good (card 10392657469).
			if ( in_array( $id, array( '@buddynext/media-upload', '@buddynext/media-albums', '@buddynext/messages' ), true ) ) {
				$deps[] = array( 'id' => '@buddynext/upload-core' );
			}
			if ( '@buddynext/profile' === $id || '@buddynext/notifications' === $id ) {
				$deps[] = array( 'id' => '@buddynext/relation-remove' );
			}
			wp_register_script_module(
				$id,
				$this->assets_url . 'js/' . $path . '.js',
				$deps,
				$this->module_version( 'js/' . $path . '.js' )
			);
		}
	}

	/**
	 * Hand the password module its minimum strength and messages, and load core's zxcvbn.
	 *
	 * @param array<string, mixed> $data Module data.
	 * @return array<string, mixed>
	 */
	public function password_module_data( array $data ): array {
		// Core's zxcvbn, loaded after the page so it never delays first paint.
		wp_enqueue_script( 'zxcvbn-async' );
		$data['min']   = \BuddyNext\Auth\PasswordPolicy::min_strength();
		$data['short'] = __( 'Use at least 8 characters.', 'buddynext' );
		$data['weak']  = \BuddyNext\Auth\PasswordPolicy::weak_message();
		return $data;
	}

	/**
	 * Hand the slug module its fold table (script_module_data_@buddynext/slug).
	 *
	 * @param array<string, mixed> $data Module data.
	 * @return array<string, mixed>
	 */
	public function slug_module_data( array $data ): array {
		$data['fold'] = self::slug_fold_map();
		return $data;
	}

	/**
	 * What remove_accents() makes of each accented Latin letter, for this site's
	 * locale: the exact folding sanitize_title() applies on save, including the
	 * letters Unicode does not decompose (Ø, Ł, Æ, ß) and locale rules (de: ä => ae).
	 *
	 * @return array<string, string> Letter => replacement.
	 */
	public static function slug_fold_map(): array {
		if ( null !== self::$slug_fold_map ) {
			return self::$slug_fold_map;
		}
		$map = array();
		foreach ( array( array( 0xC0, 0x24F ), array( 0x1E00, 0x1EFF ) ) as $range ) {
			for ( $cp = $range[0]; $cp <= $range[1]; $cp++ ) {
				// The entity form needs no mbstring extension (Plugin Check flagged it).
				$char = html_entity_decode( '&#' . $cp . ';', ENT_QUOTES, 'UTF-8' ); // decode-ok: one character from a code point for the transliteration map; no input.
				$out  = remove_accents( $char );
				if ( $out !== $char ) {
					$map[ $char ] = $out;
				}
			}
		}
		self::$slug_fold_map = $map;
		return $map;
	}

	/**
	 * Compute an mtime-based version string for a script module.
	 *
	 * Script modules are registered via wp_register_script_module() and emitted
	 * through the import-map, so they never pass through the script_loader_src
	 * filter that version_by_mtime() hooks. Without this, module JS edits keep
	 * the fixed BUDDYNEXT_VERSION query arg and stay cached in the browser. This
	 * mirrors version_by_mtime() so module edits also always reach the browser.
	 *
	 * @param string $relative Asset-relative path (e.g. 'js/feed/store.js').
	 * @return string Version string (base version plus file mtime when readable).
	 */
	private function module_version( string $relative ): string {
		$base = (string) self::VERSION;
		if ( ! defined( 'BUDDYNEXT_DIR' ) ) {
			return $base;
		}
		$path = constant( 'BUDDYNEXT_DIR' ) . 'assets/' . ltrim( $relative, '/' );
		if ( is_file( $path ) ) {
			return $base . '.' . (string) filemtime( $path );
		}
		return $base;
	}

	/**
	 * Enqueue a named feature bundle (CSS + Script Module together).
	 *
	 * Enqueues the CSS stylesheet and the WP Script Module for the given
	 * feature slug. Called from PageRouter before wp_head() fires so both
	 * assets are included in the page output.
	 *
	 * @param string $feature Feature slug without prefix (e.g. 'feed', 'profile').
	 * @return void
	 */
	/**
	 * Inject translated string dictionaries into the Interactivity API state so
	 * Script Modules can render localized copy. Script Modules cannot use
	 * wp_set_script_translations() (no per-module JED loading in core), so each
	 * feature's user-facing strings are translated server-side here and read in
	 * the store via state.i18n.<key> with the English literal as a JS fallback.
	 * Interpolated strings use sprintf-style placeholders (e.g. '@%s') so the
	 * full phrase stays translatable and word order is locale-controlled.
	 *
	 * @return void
	 */
	public function inject_interactivity_i18n(): void {
		if ( is_admin() || ! function_exists( 'wp_interactivity_state' ) ) {
			return;
		}
		$this->i18n_social();
		$this->i18n_feed();
		$this->i18n_profile();
		$this->i18n_members();
		$this->i18n_spaces();
		$this->i18n_messages();
		$this->i18n_media();
		$this->i18n_moderation();
		$this->i18n_onboarding();
		$this->i18n_notifications();
		$this->i18n_notification_prefs();
		$this->i18n_search();
		$this->i18n_hashtags();
		$this->i18n_space_members();
		$this->i18n_space_fields();
		$this->i18n_auth();
		$this->i18n_auth_login();
		$this->i18n_auth_signup();
		$this->i18n_auth_verify();
		$this->i18n_auth_reset();
		$this->i18n_auth_connect_app();
	}

	/**
	 * Auth/connect-app-store: the native-app connect approve screen.
	 *
	 * @return void
	 */
	private function i18n_auth_connect_app(): void {
		wp_interactivity_state(
			'buddynext/auth-connect-app',
			array(
				'i18n' => array(
					'expired'      => __( 'This connection screen has expired. Go back to the app and try connecting again.', 'buddynext' ),
					'rateLimited'  => __( 'Too many connection attempts. Please wait a while and try again.', 'buddynext' ),
					'genericError' => __( 'Something went wrong. Try again.', 'buddynext' ),
				),
			)
		);
	}

	/**
	 * Social/follow-store: Follow + Connect buttons and their request inboxes.
	 * One shared dictionary is read by all four social namespaces in the store.
	 *
	 * @return void
	 */
	private function i18n_social(): void {
		wp_interactivity_state(
			'buddynext/follow-button',
			array(
				'i18n' => array(
					// Follow button labels.
					'follow'                  => __( 'Follow', 'buddynext' ),
					'following'               => __( 'Following', 'buddynext' ),
					'requested'               => __( 'Requested', 'buddynext' ),
					'ariaFollow'              => __( 'Follow this member', 'buddynext' ),
					'ariaUnfollow'            => __( 'Unfollow this member', 'buddynext' ),
					'ariaCancelRequest'       => __( 'Cancel follow request', 'buddynext' ),
					/* translators: %s: the member's public handle. */
					'toastUnfollowed'         => __( 'Unfollowed @%s', 'buddynext' ),
					'undo'                    => __( 'Undo', 'buddynext' ),
					/* translators: %s: the member's public handle. */
					'toastRequestCancelled'   => __( 'Follow request to @%s cancelled', 'buddynext' ),
					/* translators: %s: the member's public handle. */
					'toastRequestSent'        => __( 'Follow request sent to @%s', 'buddynext' ),
					/* translators: %s: the member's public handle. */
					'toastNowFollowing'       => __( 'Now following @%s', 'buddynext' ),
					/* translators: %s: the member's public handle. */
					'toastCouldNotUnfollow'   => __( 'Could not unfollow @%s. Try again.', 'buddynext' ),
					/* translators: %s: the member's public handle. */
					'toastCouldNotFollow'     => __( 'Could not follow @%s. Try again.', 'buddynext' ),
					// Follow-request inbox.
					/* translators: %s: the member's public handle. */
					'toastCanFollowYou'       => __( '@%s can now follow you', 'buddynext' ),
					'toastApproveFailed'      => __( 'Could not approve request. Try again.', 'buddynext' ),
					/* translators: %s: the member's public handle. */
					'toastRequestDeclined'    => __( 'Request from @%s declined', 'buddynext' ),
					'toastDeclineFailed'      => __( 'Could not decline request. Try again.', 'buddynext' ),
					// Who to follow: "Not now".
					/* translators: %s: the member's public handle. */
					'toastSuggestionSkipped'  => __( 'We will not suggest @%s for now.', 'buddynext' ),
					'toastSkipFailed'         => __( 'Could not skip this suggestion. Try again.', 'buddynext' ),
					// Connection button labels.
					'connect'                 => __( 'Connect', 'buddynext' ),
					'connected'               => __( 'Connected', 'buddynext' ),
					'respond'                 => __( 'Respond', 'buddynext' ),
					/* translators: %s: the member's public handle. */
					'noteBody'                => __( 'Add a personal message to your request to @%s, or send it without one.', 'buddynext' ),
					/* translators: %s: the member's public handle. */
					'toastConnectionSent'     => __( 'Connection request sent to @%s', 'buddynext' ),
					'toastCouldNotConnect'    => __( 'Could not send connection request. Try again.', 'buddynext' ),
					/* translators: %s: the member's public handle. */
					'toastRequestWithdrawn'   => __( 'Request to @%s withdrawn', 'buddynext' ),
					'toastCouldNotWithdraw'   => __( 'Could not withdraw request. Try again.', 'buddynext' ),
					// Sent-requests section: cancel confirm.
					/* translators: %s: the member's public handle. */
					'cancelRequestTitle'      => __( 'Cancel your request to @%s?', 'buddynext' ),
					'cancelRequestBody'       => __( 'They will not be told. You can send a new request later.', 'buddynext' ),
					'cancelRequestConfirm'    => __( 'Cancel request', 'buddynext' ),
					'keepRequest'             => __( 'Keep request', 'buddynext' ),
					/* translators: %s: the member's public handle. */
					'toastConnectedWith'      => __( 'Connected with @%s', 'buddynext' ),
					'toastCouldNotAccept'     => __( 'Could not accept request. Try again.', 'buddynext' ),
					'toastCouldNotDecline'    => __( 'Could not decline request. Try again.', 'buddynext' ),
					/* translators: %s: the member's public handle. */
					'toastDisconnected'       => __( 'Disconnected from @%s', 'buddynext' ),
					'toastCouldNotDisconnect' => __( 'Could not disconnect. Try again.', 'buddynext' ),
				),
			)
		);
	}

	/**
	 * Feed/store: post cards, composer, comments, share modal, and realtime pills.
	 * One shared dictionary is read by every namespace + DOM builder in feed/store.js.
	 *
	 * @return void
	 */
	private function i18n_feed(): void {
		// Per-viewer values every post card needs. They used to ride in each card's
		// data-wp-context (a 20-card feed hydrated the same nonce, user id and REST
		// base 20 times); one state entry serves every card, including cards in
		// blocks on non-community pages.
		$viewer_id = get_current_user_id();
		// The follow and connection buttons share one store file and the same two
		// per-viewer values; one entry serves every button on the page.
		wp_interactivity_state(
			'buddynext/follow-button',
			array(
				'restNonce' => $viewer_id > 0 ? wp_create_nonce( 'wp_rest' ) : '',
				'restUrl'   => rest_url( 'buddynext/v1' ),
			)
		);

		wp_interactivity_state(
			'buddynext/post-card',
			array(
				'viewerId'          => $viewer_id,
				'restNonce'         => $viewer_id > 0 ? wp_create_nonce( 'wp_rest' ) : '',
				'restUrl'           => rest_url( 'buddynext/v1' ),
				'canUploadMedia'    => \BuddyNext\Media\MediaClient::can_upload( $viewer_id ),
				'mediaMaxMB'        => \BuddyNext\Bridges\WPMediaVerseBridge::media_max_mb( $viewer_id ),
				'mediaMaxCount'     => \BuddyNext\Feed\PostService::max_media_per_post(),
				'reactDefaultLabel' => __( 'Like', 'buddynext' ),
			)
		);

		wp_interactivity_state(
			'buddynext/feed',
			array(
				// Canonical hub URLs for client-side navigation. Resolved through
				// PageRouter so renamed hub slugs (buddynext_slug_*) are honoured —
				// the store must never hand-roll '/activity/...' paths.
				'urls'          => array(
					'search'      => \BuddyNext\Core\PageRouter::search_url(),
					'hashtagBase' => \BuddyNext\Core\PageRouter::activity_url() . 'hashtag/',
					'people'      => \BuddyNext\Core\PageRouter::people_url(),
					'spaces'      => \BuddyNext\Core\PageRouter::spaces_url(),
				),
				// Where a handle ends, per \BuddyNext\Profile\Handle — the same
				// definition the PHP mention parsers use. The composer typeahead
				// walks this set backwards from the cursor to find the token, so a
				// JS copy that drifted from PHP would offer the member a mention
				// the server then failed to resolve.
				'handleCharset' => \BuddyNext\Profile\Handle::CHARSET,
				// Scheduling speaks the SITE's timezone, not the browser's. A <input
				// type="datetime-local"> is browser-local by nature, so the store needs the
				// site's offset to translate both ways. Without it an author in IST picks
				// "12:50" and the post card — which renders with wp_date() in the site zone —
				// reports "7:20 am". Same instant, two numbers, and it reads as a bug.
				//
				// Seconds offset for the target instant, so DST is handled: a fixed offset
				// would drift by an hour for any site scheduling across a DST boundary.
				'tz'            => array(
					'offset' => (int) ( timezone_offset_get( wp_timezone(), new \DateTime( 'now', new \DateTimeZone( 'UTC' ) ) ) ),
					'label'  => wp_timezone()->getName(),
				),
				'i18n'          => array(
					// Reschedule control on the post-card edit form.
					'scheduledFor'              => __( 'Scheduled for', 'buddynext' ),
					/* translators: %s: the site's timezone, e.g. "Asia/Kolkata" or "+00:00". */
					'scheduledForTz'            => __( 'Scheduled for (%s)', 'buddynext' ),
					'scheduleInvalid'           => __( 'Pick a valid date and time.', 'buddynext' ),
					'schedulePast'              => __( 'Pick a time in the future.', 'buddynext' ),
					'timeJustNow'               => __( 'just now', 'buddynext' ),
					/* translators: %d: number of minutes. */
					'timeMinutesAgo'            => __( '%dm ago', 'buddynext' ),
					/* translators: %d: number of hours. */
					'timeHoursAgo'              => __( '%dh ago', 'buddynext' ),
					/* translators: %d: number of days. */
					'timeDaysAgo'               => __( '%dd ago', 'buddynext' ),
					'user'                      => __( 'Member', 'buddynext' ),
					'you'                       => __( 'You', 'buddynext' ),
					/* translators: %s: user ID */
					'userNumber'                => __( 'Member #%s', 'buddynext' ),
					'loading'                   => __( 'Loading…', 'buddynext' ),
					'retry'                     => __( 'Retry', 'buddynext' ),
					'save'                      => __( 'Save', 'buddynext' ),
					'cancel'                    => __( 'Cancel', 'buddynext' ),
					'edit'                      => __( 'Edit', 'buddynext' ),
					'delete'                    => __( 'Delete', 'buddynext' ),
					'reply'                     => __( 'Reply', 'buddynext' ),
					'report'                    => __( 'Report', 'buddynext' ),
					'pin'                       => __( 'Pin', 'buddynext' ),
					'unpin'                     => __( 'Unpin', 'buddynext' ),
					'pinned'                    => __( 'Pinned', 'buddynext' ),
					'edited'                    => __( '(edited)', 'buddynext' ),
					'cannotBeUndone'            => __( 'This cannot be undone.', 'buddynext' ),
					'networkError'              => __( 'Network error. Try again.', 'buddynext' ),
					'emoji'                     => __( 'Emoji', 'buddynext' ),
					'insertEmoji'               => __( 'Insert emoji', 'buddynext' ),
					'close'                     => __( 'Close', 'buddynext' ),
					'image'                     => __( 'image', 'buddynext' ),
					'react'                     => __( 'React', 'buddynext' ),
					'chooseReaction'            => __( 'Choose reaction', 'buddynext' ),
					'reactionLike'              => __( 'Like', 'buddynext' ),
					'reactionLove'              => __( 'Love', 'buddynext' ),
					'reactionHaha'              => __( 'Haha', 'buddynext' ),
					'reactionWow'               => __( 'Wow', 'buddynext' ),
					'reactionSad'               => __( 'Sad', 'buddynext' ),
					'reactionAngry'             => __( 'Angry', 'buddynext' ),
					'signInToReact'             => __( 'Sign in to react to comments.', 'buddynext' ),
					'reactionUpdateFailed'      => __( 'Could not update your reaction. Try again.', 'buddynext' ),
					'reactionsLoadFailed'       => __( 'Could not load reactions. Try again.', 'buddynext' ),
					'oneReaction'               => __( '1 reaction', 'buddynext' ),
					/* translators: %d: number of reactions */
					'manyReactions'             => __( '%d reactions', 'buddynext' ),
					'seeOneReaction'            => __( 'See 1 reaction', 'buddynext' ),
					/* translators: %d: total number of reactions */
					'seeAllReactions'           => __( 'See all %d reactions', 'buddynext' ),
					'writeReply'                => __( 'Write a reply...', 'buddynext' ),
					'postReply'                 => __( 'Post reply', 'buddynext' ),
					'commentDeleted'            => __( 'This comment was deleted.', 'buddynext' ),
					'commentDeletedToast'       => __( 'Comment deleted', 'buddynext' ),
					'commentUnderReview'        => __( 'Under review', 'buddynext' ),
					'commentDeleteFailed'       => __( 'Could not delete comment. Try again.', 'buddynext' ),
					'commentUpdated'            => __( 'Comment updated', 'buddynext' ),
					'commentUpdateFailed'       => __( 'Could not update comment. Try again.', 'buddynext' ),
					'commentAdded'              => __( 'Comment added', 'buddynext' ),
					'commentPostFailed'         => __( 'Could not post your comment. Try again.', 'buddynext' ),
					'commentsLoadFailed'        => __( 'Could not load comments. ', 'buddynext' ),
					'commentsNetworkError'      => __( 'Network error. Comments could not be loaded.', 'buddynext' ),
					'commentPinned'             => __( 'Comment pinned', 'buddynext' ),
					'commentUnpinned'           => __( 'Comment unpinned', 'buddynext' ),
					'pinStatusFailed'           => __( 'Could not change pin status. Try again.', 'buddynext' ),
					'replyFailed'               => __( 'Could not post reply. Try again.', 'buddynext' ),
					'deleteCommentTitle'        => __( 'Delete this comment?', 'buddynext' ),
					'reportComment'             => __( 'Report this comment', 'buddynext' ),
					'oneComment'                => __( '1 comment', 'buddynext' ),
					/* translators: %d: number of comments */
					'manyComments'              => __( '%d comments', 'buddynext' ),
					'reportPost'                => __( 'Report this post', 'buddynext' ),
					'reportSubmitted'           => __( 'Report submitted. Thanks for keeping the community safe.', 'buddynext' ),
					'reportedPostTitle'         => __( 'You reported this post.', 'buddynext' ),
					'reportedPostText'          => __( 'Moderators will review it. Thanks for keeping the community safe.', 'buddynext' ),
					'backToFeed'                => __( 'Back to feed', 'buddynext' ),
					'reportFailed'              => __( 'Could not submit report. Try again.', 'buddynext' ),
					'saved'                     => __( 'Saved', 'buddynext' ),
					'removedFromSaved'          => __( 'Removed from saved', 'buddynext' ),
					'bookmarkAddFailed'         => __( 'Could not save this post. Try again.', 'buddynext' ),
					'bookmarkRemoveFailed'      => __( 'Could not remove this post from saved. Try again.', 'buddynext' ),
					'deletePostTitle'           => __( 'Delete this post?', 'buddynext' ),
					'postDeleteFailed'          => __( 'Could not delete this post. Try again.', 'buddynext' ),
					'postNotEditable'           => __( 'This post cannot be edited.', 'buddynext' ),
					'editPostContent'           => __( 'Edit post content', 'buddynext' ),
					'postContentEmpty'          => __( 'Post content cannot be empty.', 'buddynext' ),
					'postUpdated'               => __( 'Post updated', 'buddynext' ),
					'postUpdateFailed'          => __( 'Could not update the post. Try again.', 'buddynext' ),
					'linkPreviewAttached'       => __( 'Link preview attached', 'buddynext' ),
					'removeLinkPreview'         => __( 'Remove link preview', 'buddynext' ),
					// Photos on the post-card edit form.
					'addPhotoOrVideo'           => __( 'Add photo or video', 'buddynext' ),
					'removeMedia'               => __( 'Remove from post', 'buddynext' ),
					'mediaUploadFailed'         => __( 'That file could not be uploaded.', 'buddynext' ),
					'postPinned'                => __( 'Post pinned', 'buddynext' ),
					'postUnpinned'              => __( 'Post unpinned', 'buddynext' ),
					'postPinFailed'             => __( 'Could not pin this post. Try again.', 'buddynext' ),
					'postUnpinFailed'           => __( 'Could not unpin this post. Try again.', 'buddynext' ),
					'voteRecorded'              => __( 'Vote recorded', 'buddynext' ),
					'voteRemoved'               => __( 'Vote removed', 'buddynext' ),
					'voteFailed'                => __( 'Could not record your vote. Try again.', 'buddynext' ),
					'announcementEnded'         => __( 'Announcement ended', 'buddynext' ),
					'announcementEndFailed'     => __( 'Could not end the announcement. Try again.', 'buddynext' ),
					'share'                     => __( 'Share', 'buddynext' ),
					'shared'                    => __( 'Shared', 'buddynext' ),
					/* translators: %d: share count */
					'shareWithCount'            => __( 'Share · %d', 'buddynext' ),
					/* translators: %d: share count */
					'sharedWithCount'           => __( 'Shared · %d', 'buddynext' ),
					// Document upload refusals. These are shown by
					// composer.js::documentErrorMessage(), which reads them through
					// t( key, fallback ) - and t() returns the ENGLISH fallback
					// whenever the key is missing here. None of them were injected,
					// so every one of these lines was hard-English on every locale,
					// and because they existed only as JS literals they never
					// reached buddynext.pot either - a translator could not see them
					// to translate them.
					'documentsUnavailable'      => __( 'Documents are not available on your account.', 'buddynext' ),
					/* translators: %s: maximum document size, e.g. "10 MB". */
					'documentTooLarge'          => __( 'That document is over the %s limit.', 'buddynext' ),
					'documentTooLargeServer'    => __( 'That document is over the size limit.', 'buddynext' ),
					'documentTypeNotAllowed'    => __( 'That file type is not allowed here.', 'buddynext' ),
					'documentTypeUnsupported'   => __( 'That file type cannot be read, so it cannot be attached.', 'buddynext' ),
					'documentScanFailed'        => __( 'That file could not be accepted.', 'buddynext' ),
					'documentsReadOnly'         => __( 'Document uploads are paused on this site right now. You can still view existing documents.', 'buddynext' ),
					'documentNotPermitted'      => __( 'You do not have permission to add documents here.', 'buddynext' ),
					'documentServerFault'       => __( 'Something went wrong on our side and the document was not saved. Nothing you did caused this.', 'buddynext' ),
					'documentUploadFailed'      => __( 'That document could not be uploaded.', 'buddynext' ),
					'documentStillUploading'    => __( 'Wait for the document to finish uploading.', 'buddynext' ),
					'mediaStillUploading'       => __( 'Wait for the upload to finish, then post.', 'buddynext' ),
					'uploadWaiting'             => __( 'Waiting', 'buddynext' ),
					/* translators: %s: file name. */
					'uploadingFile'             => __( 'Uploading %s', 'buddynext' ),
					'repost'                    => __( 'Repost', 'buddynext' ),
					'reposting'                 => __( 'Reposting…', 'buddynext' ),
					'reposted'                  => __( 'Reposted', 'buddynext' ),
					'repostFailed'              => __( 'Could not repost. Try again.', 'buddynext' ),
					'linkCopied'                => __( 'Link copied', 'buddynext' ),
					'linkCopyFailed'            => __( 'Could not copy link.', 'buddynext' ),
					'post'                      => _x( 'Post', 'verb: publish button', 'buddynext' ),
					'posting'                   => __( 'Posting…', 'buddynext' ),
					'postPublished'             => __( 'Post published', 'buddynext' ),
					'postedToStory'             => __( 'Posted and added to your story.', 'buddynext' ),
					'storyAddFailed'            => __( 'Your post is up. It could not be added to your story.', 'buddynext' ),
					'postScheduled'             => __( 'Post scheduled', 'buddynext' ),
					'postSubmittedForReview'    => __( 'Your post was submitted for review.', 'buddynext' ),
					'postPublishFailed'         => __( 'Could not publish your post. Try again.', 'buddynext' ),
					'noPermissionToPost'        => __( 'You don’t have permission to post here.', 'buddynext' ),
					'verifyResent'              => __( 'Verification email sent. Check your inbox.', 'buddynext' ),
					'verifyResendFailed'        => __( 'Could not resend the verification email. Try again.', 'buddynext' ),
					'resendVerification'        => __( 'Resend verification email', 'buddynext' ),
					'reviewAccountStatus'       => __( 'Review your account status', 'buddynext' ),
					'pollMinOptions'            => __( 'Add at least two poll options.', 'buddynext' ),
					'schedule'                  => __( 'Schedule', 'buddynext' ),
					/* translators: %s: file name */
					'removeFailedFile'          => __( 'Remove %s', 'buddynext' ),
					'failedFileBlocksPost'      => __( 'A file did not attach. Remove it, or add it again, before you post.', 'buddynext' ),
					'schedulePickTime'          => __( 'Pick a date and time.', 'buddynext' ),
					'schedulePickFuture'        => __( 'Pick a time in the future.', 'buddynext' ),
					'announceAfterPublish'      => __( 'Choose a time after the publish time.', 'buddynext' ),
					'toolPoll'                  => __( 'poll', 'buddynext' ),
					'toolAnnouncement'          => __( 'announcement', 'buddynext' ),
					'toolDocument'              => __( 'document', 'buddynext' ),
					'toolSchedule'              => __( 'schedule', 'buddynext' ),
					'toolMembersOnly'           => __( 'members only', 'buddynext' ),
					'moreTools'                 => __( 'More tools', 'buddynext' ),
					/* translators: 1: More tools, 2: the tools that are on, such as "schedule, announcement" */
					'moreToolsOn'               => __( '%1$s, %2$s on', 'buddynext' ),
					/* translators: 1: the tool already on the post, 2: the tool being added (poll, announcement or document) */
					'toolConflict'              => __( 'A post can have a poll, an announcement or a document, not two of them. Remove the %1$s to add the %2$s?', 'buddynext' ),
					/* translators: %s: poll, announcement or document */
					'toolKeep'                  => __( 'Keep the %s', 'buddynext' ),
					/* translators: %s: poll, announcement or document */
					'toolSwitch'                => __( 'Remove and add the %s', 'buddynext' ),
					'pollQuestionPlaceholder'   => __( 'Ask your question…', 'buddynext' ),
					'pollSecondOption'          => __( 'Add a second option.', 'buddynext' ),
					'pollAddOption'             => __( 'Add option', 'buddynext' ),
					/* translators: %d: number of options that can still be added */
					'pollAddOptionLeft'         => __( 'Add option (%d left)', 'buddynext' ),
					'pollStaysOpen'             => __( 'The poll stays open.', 'buddynext' ),
					'pollPickDate'              => __( 'Pick when voting closes.', 'buddynext' ),
					/* translators: 1: date and time in site time, e.g. Tue, 8 Dec, 5:00 pm; 2: timezone name, e.g. India Standard Time */
					'pollVoteUntil'             => __( 'Members can vote until %1$s, site time (%2$s).', 'buddynext' ),
					'pollEndPast'               => __( 'Pick a poll end time in the future.', 'buddynext' ),
					'pollEndBeforePublish'      => __( 'The poll would end before the post is published. Pick a later end time or an earlier publish time.', 'buddynext' ),
					'savingDraft'               => __( 'Saving draft…', 'buddynext' ),
					'draftSaved'                => __( 'Draft saved', 'buddynext' ),
					'draftRestored'             => __( 'Draft restored', 'buddynext' ),
					'scheduleRoom'              => __( 'Schedule room', 'buddynext' ),
					'scheduling'                => __( 'Scheduling…', 'buddynext' ),
					'voiceTitleTimeRequired'    => __( 'Title and start time are required.', 'buddynext' ),
					'voiceRoomScheduled'        => __( 'Voice room scheduled', 'buddynext' ),
					'voiceScheduleFailed'       => __( 'Could not schedule the voice room. Try again.', 'buddynext' ),
					'privacyPublic'             => __( 'Public', 'buddynext' ),
					'privacyMembers'            => __( 'Members only', 'buddynext' ),
					'privacyFollowers'          => __( 'Followers', 'buddynext' ),
					'privacyConnections'        => __( 'Connections', 'buddynext' ),
					'privacyPrivate'            => __( 'Only me', 'buddynext' ),
					'privacySpaceMembers'       => __( 'Space members', 'buddynext' ),
					'imageUploadsUnavailable'   => __( 'Image uploads are not available on this site.', 'buddynext' ),
					'mediaEngineInactive'       => __( 'Image uploads are unavailable (media engine not active).', 'buddynext' ),
					/* translators: %d: maximum number of files */
					'maxImagesPerPost'          => __( 'You can attach at most %d files per post.', 'buddynext' ),
					'oneMoreImage'              => __( 'Only 1 more file can be added.', 'buddynext' ),
					/* translators: %d: number of additional files */
					'moreImages'                => __( 'Only %d more files can be added.', 'buddynext' ),
					/* translators: 1: file name, 2: HTTP status code */
					'uploadFailedError'         => __( 'Could not upload %1$s (error %2$d).', 'buddynext' ),
					'joined'                    => __( 'Joined', 'buddynext' ),
					'oneNewPost'                => __( '1 new post: click to show', 'buddynext' ),
					/* translators: %d: number of new posts */
					'manyNewPosts'              => __( '%d new posts: click to show', 'buddynext' ),
					/* translators: %d: the display ceiling for the new-posts pill (e.g. "99+ new posts"). */
					'manyNewPostsCapped'        => __( '%d+ new posts: click to show', 'buddynext' ),
					'oneNewComment'             => __( '1 new comment: show', 'buddynext' ),
					/* translators: %d: number of new comments */
					'manyNewComments'           => __( '%d new comments: show', 'buddynext' ),
					// Report button + comment loader + poll results + composer validation.
					// These keys are read by feed/store.js via t() but were never injected,
					// so they always rendered the English JS fallback regardless of locale.
					'reported'                  => __( 'Reported', 'buddynext' ),
					'reportAlready'             => __( 'You already reported this.', 'buddynext' ),
					/* translators: %d: number of comments not shown yet. */
					'viewMoreCommentsCount'     => __( 'View more comments (%d)', 'buddynext' ),
					'loadingComments'           => __( 'Loading…', 'buddynext' ),
					'oneVote'                   => __( '1 vote', 'buddynext' ),
					'pollFirstVote'             => __( 'Be the first to vote', 'buddynext' ),
					/* translators: 1: poll option text, 2: percentage of votes. */
					'pollOptionYourVote'        => __( '%1$s: %2$d%%, your vote', 'buddynext' ),
					/* translators: %d: number of votes. */
					'manyVotes'                 => __( '%d votes', 'buddynext' ),
					'pollNeedsQuestion'         => __( 'Add a question for your poll.', 'buddynext' ),
					'composerEmpty'             => __( 'Write something to share.', 'buddynext' ),
					'shareFailed'               => __( 'Could not share this post. Try again.', 'buddynext' ),
					// Announcement dismiss (post-card.js) + composer media validation.
					// Read via t() but were never injected, so they always rendered
					// the English JS fallback regardless of locale.
					'announcementDismissFailed' => __( 'Could not dismiss this announcement. Try again.', 'buddynext' ),
					'mediaBadType'              => __( 'Only images, video and audio can be attached.', 'buddynext' ),
					/* translators: %d: maximum upload size in megabytes. */
					'mediaTooLarge'             => __( 'File is larger than the %d MB allowed.', 'buddynext' ),
					// post-card.js appends this on a comment thread that hit the
					// DESCENDANT_CAP so a capped thread no longer presents itself as
					// complete. It was read via t() but injected nowhere, so every
					// non-English site saw the English fallback (card 10294229408).
					'repliesTruncated'          => __( "Some replies aren't shown.", 'buddynext' ),
				),
			)
		);
	}

	/**
	 * Members/store: directory filter bar, JS-built cards, Follow/Connect/kebab
	 * actions, and the cross-surface Block + Report modals.
	 *
	 * @return void
	 */
	private function i18n_members(): void {
		wp_interactivity_state(
			'buddynext/members',
			array(
				'i18n' => array(
					'follow'                        => __( 'Follow', 'buddynext' ),
					'following'                     => __( 'Following', 'buddynext' ),
					'connect'                       => __( 'Connect', 'buddynext' ),
					'connected'                     => __( 'Connected', 'buddynext' ),
					'requested'                     => __( 'Requested', 'buddynext' ),
					'ariaCancelRequest'             => __( 'Cancel follow request', 'buddynext' ),
					/* translators: %s: the member's public handle. */
					'toastRequestSent'              => __( 'Follow request sent to @%s', 'buddynext' ),
					/* translators: %s: the member's public handle. */
					'toastRequestCancelled'         => __( 'Follow request to @%s cancelled', 'buddynext' ),
					'accept'                        => __( 'Accept', 'buddynext' ),
					'decline'                       => __( 'Decline', 'buddynext' ),
					'editProfile'                   => __( 'Edit profile', 'buddynext' ),
					'viewProfile'                   => __( 'View profile', 'buddynext' ),
					'message'                       => __( 'Message', 'buddynext' ),
					'mute'                          => __( 'Mute', 'buddynext' ),
					'unmute'                        => __( 'Unmute', 'buddynext' ),
					'block'                         => __( 'Block', 'buddynext' ),
					'report'                        => __( 'Report', 'buddynext' ),
					'reported'                      => __( 'Reported', 'buddynext' ),
					'youReportedMember'             => __( 'You reported this member', 'buddynext' ),
					'ariaMoreActions'               => __( 'More actions', 'buddynext' ),
					'degreeFirst'                   => __( '1st', 'buddynext' ),
					'degreeSecond'                  => __( '2nd', 'buddynext' ),
					'mutualConnectionSingular'      => __( '1 mutual connection', 'buddynext' ),
					/* translators: %d: number of mutual connections */
					'mutualConnectionPlural'        => __( '%d mutual connections', 'buddynext' ),
					'pagerNext'                     => __( 'Next »', 'buddynext' ),
					'memberFallback'                => __( 'member', 'buddynext' ),
					/* translators: %s: the member's public handle. */
					'toastUnfollowed'               => __( 'Unfollowed @%s', 'buddynext' ),
					'undo'                          => __( 'Undo', 'buddynext' ),
					/* translators: %s: the member's public handle. */
					'toastNowFollowing'             => __( 'Now following @%s', 'buddynext' ),
					/* translators: %s: the member's public handle. */
					'toastCouldNotUnfollow'         => __( 'Could not unfollow @%s. Try again.', 'buddynext' ),
					/* translators: %s: the member's public handle. */
					'toastCouldNotFollow'           => __( 'Could not follow @%s. Try again.', 'buddynext' ),
					/* translators: %s: the member's public handle. */
					'noteBody'                      => __( 'Add a personal message to your request to @%s, or send it without one.', 'buddynext' ),
					/* translators: %s: the member's public handle. */
					'toastConnectionSent'           => __( 'Connection request sent to @%s', 'buddynext' ),
					/* translators: %s: the member's public handle. */
					'toastCouldNotSendRequest'      => __( 'Could not send request to @%s. Try again.', 'buddynext' ),
					/* translators: %s: the member's public handle. */
					'toastRequestWithdrawn'         => __( 'Request to @%s withdrawn', 'buddynext' ),
					'toastCouldNotWithdraw'         => __( 'Could not withdraw request. Try again.', 'buddynext' ),
					/* translators: %s: the member's public handle. */
					'toastDisconnected'             => __( 'Disconnected from @%s', 'buddynext' ),
					'toastCouldNotDisconnect'       => __( 'Could not disconnect. Try again.', 'buddynext' ),
					'toastCouldNotUpdateConnection' => __( 'Could not update connection. Try again.', 'buddynext' ),
					/* translators: %s: the member's public handle. */
					'toastConnectedWith'            => __( 'Connected with @%s', 'buddynext' ),
					'toastCouldNotAccept'           => __( 'Could not accept request. Try again.', 'buddynext' ),
					/* translators: %s: the member's public handle. */
					'toastRequestDeclined'          => __( 'Request from @%s declined', 'buddynext' ),
					'toastCouldNotDecline'          => __( 'Could not decline request. Try again.', 'buddynext' ),
					/* translators: %s: the member's public handle. */
					'toastMuted'                    => __( 'Muted @%s', 'buddynext' ),
					/* translators: %s: the member's public handle. */
					'toastUnmuted'                  => __( 'Unmuted @%s', 'buddynext' ),
					'toastCouldNotUpdateMute'       => __( 'Could not update mute state. Try again.', 'buddynext' ),
					/* translators: %s: member display name. */
					'blockTitleNamed'               => __( 'Block %s?', 'buddynext' ),
					'blockTitleGeneric'             => __( 'Block this member?', 'buddynext' ),
					/* translators: %s: member display name. */
					'toastBlocked'                  => __( '%s blocked', 'buddynext' ),
					'toastCouldNotBlock'            => __( 'Could not block. Try again.', 'buddynext' ),
					'toastReportSubmitted'          => __( 'Report submitted. Thanks for keeping the community safe.', 'buddynext' ),
					'toastCouldNotReport'           => __( 'Could not submit report. Try again.', 'buddynext' ),
					'errorLoadMembers'              => __( 'Could not load members. Check your connection and try again.', 'buddynext' ),
					// Header count line on a live filter change; worded like
					// MemberDirectoryService::directory_subtitle(). One / many forms.
					/* translators: %s: formatted member count (exactly 1). */
					'subtitleCommunityOne'          => _n( '%s member in the community', '%s members in the community', 1, 'buddynext' ),
					/* translators: %s: formatted member count. */
					'subtitleCommunity'             => _n( '%s member in the community', '%s members in the community', 2, 'buddynext' ),
					/* translators: %s: formatted number of members online (exactly 1). */
					'subtitleOnlineOne'             => _n( '%s member online', '%s members online', 1, 'buddynext' ),
					/* translators: %s: formatted number of members online. */
					'subtitleOnline'                => _n( '%s member online', '%s members online', 2, 'buddynext' ),
					/* translators: %s: formatted number of members found (exactly 1). */
					'subtitleFoundOne'              => _n( '%s member found', '%s members found', 1, 'buddynext' ),
					/* translators: %s: formatted number of members found. */
					'subtitleFound'                 => _n( '%s member found', '%s members found', 2, 'buddynext' ),
				),
			)
		);
	}

	/**
	 * Spaces/store: directory, home, membership CTAs, settings, moderation,
	 * composer, invites, image uploaders and the shared confirm modal.
	 *
	 * @return void
	 */
	private function i18n_spaces(): void {
		wp_interactivity_state(
			'buddynext/spaces',
			array(
				'i18n'       => array(
					// Inline check-icon SVG so the JS membership-button swap can
					// rebuild the "Joined" state with its leading icon (matching the
					// SSR markup) instead of clobbering it with a text-only label.
					'iconCheck'                       => IconService::render( 'check' ),
					'labelJoin'                       => __( 'Join', 'buddynext' ),
					'labelJoined'                     => __( 'Joined', 'buddynext' ),
					'labelRequested'                  => __( 'Requested', 'buddynext' ),
					'labelRequestToJoin'              => __( 'Request to join', 'buddynext' ),
					/* translators: %s: name of the space this sub-space belongs to. */
					'labelInParent'                   => _x( 'in %s', 'sub-space parent label', 'buddynext' ),
					'labelManage'                     => __( 'Manage', 'buddynext' ),
					'labelPublic'                     => __( 'Public', 'buddynext' ),
					'ariaJoinedClickToLeave'          => __( 'Joined - click to leave', 'buddynext' ),
					'ariaRequestPendingClickToCancel' => __( 'Request pending - click to cancel', 'buddynext' ),
					'membersCountSingular'            => __( '1 member', 'buddynext' ),
					/* translators: %d: number of members. */
					'membersCount'                    => __( '%d members', 'buddynext' ),
					'paywallMembersOnly'              => __( 'This space is available to members only.', 'buddynext' ),
					'paywallNotConfigured'            => __( 'Membership purchase is not configured yet. Please check back soon.', 'buddynext' ),
					'couldNotJoin'                    => __( 'Could not join this space.', 'buddynext' ),
					// Invite-link panel (space settings).
					'inviteSaved'                     => __( 'Invite link ready.', 'buddynext' ),
					'inviteSaveFailed'                => __( 'Could not save the invite link.', 'buddynext' ),
					'inviteCopied'                    => __( 'Copied', 'buddynext' ),
					'inviteCopyFailed'                => __( 'Could not copy. Select the link and copy it manually.', 'buddynext' ),
					'inviteResetTitle'                => __( 'Reset the invite link?', 'buddynext' ),
					'inviteResetBody'                 => __( 'The current link stops working immediately and a new one is created.', 'buddynext' ),
					'inviteResetConfirm'              => __( 'Reset link', 'buddynext' ),
					'inviteRevokeTitle'               => __( 'Turn off the invite link?', 'buddynext' ),
					'autoJoinApplyTitle'              => __( 'Add existing members to this space?', 'buddynext' ),
					'autoJoinApplyBody'               => __( 'Every current member who matches auto-join is added now. Large communities are added in the background. You get one notice when it is done, and members can leave at any time.', 'buddynext' ),
					'autoJoinApplyConfirm'            => __( 'Add members', 'buddynext' ),
					'autoJoinApplyStarted'            => __( 'Adding existing members. You will get a notice when it is done.', 'buddynext' ),
					'autoJoinApplyDone'               => __( 'Existing members added.', 'buddynext' ),
					'autoJoinApplyFailed'             => __( 'Could not add existing members.', 'buddynext' ),
					'autoJoinApplyNone'               => __( 'Every existing member who matches auto-join is already in this space.', 'buddynext' ),
					'inviteRevokeBody'                => __( 'The current link stops working immediately and can’t be restored. People who already joined stay members.', 'buddynext' ),
					'inviteRevokeConfirm'             => __( 'Turn off link', 'buddynext' ),
					'inviteRevoked'                   => __( 'Invite link turned off.', 'buddynext' ),
					// Linked-to panel (space settings).
					'linkRemoveTitle'                 => __( 'Remove this link?', 'buddynext' ),
					'linkRemoveBody'                  => __( 'Members stay in the space. New people who get access to it will no longer be added, and nobody is removed when they lose it.', 'buddynext' ),
					'linkRemoveConfirm'               => __( 'Remove link', 'buddynext' ),
					'linkRemoved'                     => __( 'Link removed.', 'buddynext' ),
					'linkRemoveFailed'                => __( 'Could not remove the link.', 'buddynext' ),
					// requestJoin's failure branch. It suppresses the shared error
					// toast, so without this a rejected request (a banned member, say)
					// only flickered the button and said nothing.
					'couldNotRequestJoin'             => __( 'Could not send your request.', 'buddynext' ),
					'invitationAccepted'              => __( 'Invitation accepted.', 'buddynext' ),
					'couldNotAcceptInvite'            => __( 'Could not accept the invitation.', 'buddynext' ),
					'invitationDeclined'              => __( 'Invitation declined.', 'buddynext' ),
					'couldNotDeclineInvite'           => __( 'Could not decline the invitation.', 'buddynext' ),
					'leftSpace'                       => __( 'You left this space.', 'buddynext' ),
					'couldNotLeave'                   => __( 'Could not leave this space. Try again.', 'buddynext' ),
					'joinRequestCancelled'            => __( 'Join request cancelled.', 'buddynext' ),
					'couldNotCancelRequest'           => __( 'Could not cancel your request. Try again.', 'buddynext' ),
					'couldNotPost'                    => __( 'Could not post. Try again.', 'buddynext' ),
					'couldNotShare'                   => __( 'Could not share this post. Try again.', 'buddynext' ),
					'couldNotReact'                   => __( 'Could not update your reaction. Try again.', 'buddynext' ),
					'requestApproved'                 => __( 'Request approved.', 'buddynext' ),
					/* translators: %s: number of join requests still waiting. */
					'pendingAwaiting'                 => __( '%s awaiting approval', 'buddynext' ),
					'requestDeclined'                 => __( 'Request declined.', 'buddynext' ),
					'couldNotApproveRequest'          => __( 'Could not approve the request.', 'buddynext' ),
					'couldNotDeclineRequest'          => __( 'Could not decline the request.', 'buddynext' ),
					'post'                            => _x( 'Post', 'verb: publish button', 'buddynext' ),
					'cancel'                          => __( 'Cancel', 'buddynext' ),
					'posting'                         => __( 'Posting…', 'buddynext' ),
					// Cover-reposition modal (media/cover-reposition.js). The modal
					// takes its translator from whichever store opened it — profile
					// AND spaces (spaces/store.js:3322) — so its keys have to live in
					// both dictionaries. They were only in i18n_profile, so the space
					// cover modal rendered English on every locale (card 10294029304
					// Gap B).
					'repositionCover'                 => __( 'Reposition cover photo', 'buddynext' ),
					'coverDragHint'                   => __( 'Drag to reposition · scroll or use the slider to zoom', 'buddynext' ),
					'coverFraming'                    => __( 'Cover framing. Use the arrow keys to move the picture, plus and minus to zoom.', 'buddynext' ),
					'reposition'                      => __( 'Reposition', 'buddynext' ),
					'coverPositionFailed'             => __( 'Could not save the position. Try again.', 'buddynext' ),
					'coverPositionSaved'              => __( 'Cover position saved.', 'buddynext' ),
					'coverPositionReady'              => __( 'Position ready: click Save changes to keep it', 'buddynext' ),
					'zoom'                            => __( 'Zoom', 'buddynext' ),
					'apply'                           => __( 'Apply', 'buddynext' ),
					'reportPost'                      => __( 'Report post', 'buddynext' ),
					'reportSubmitted'                 => __( 'Report submitted. Thanks for keeping the community safe.', 'buddynext' ),
					'reportProfileTitle'              => __( 'Report this profile', 'buddynext' ),
					'couldNotSubmitReport'            => __( 'Could not submit report. Try again.', 'buddynext' ),
					'shared'                          => __( 'Shared!', 'buddynext' ),
					'roleUpdated'                     => __( 'Role updated.', 'buddynext' ),
					'roleModerator'                   => __( 'Moderator', 'buddynext' ),
					'roleMember'                      => __( 'Member', 'buddynext' ),
					'couldNotUpdateRole'              => __( 'Could not update role.', 'buddynext' ),
					'memberRemoved'                   => __( 'Member removed.', 'buddynext' ),
					'couldNotRemoveMember'            => __( 'Could not remove member.', 'buddynext' ),
					'memberBanned'                    => __( 'Member banned.', 'buddynext' ),
					'couldNotBanMember'               => __( 'Could not ban member.', 'buddynext' ),
					'chooseNewOwner'                  => __( 'Choose a new owner.', 'buddynext' ),
					'ownershipTransferred'            => __( 'Ownership transferred.', 'buddynext' ),
					'couldNotTransfer'                => __( 'Could not transfer ownership.', 'buddynext' ),
					'nameDoesNotMatch'                => __( 'The name does not match.', 'buddynext' ),
					'spaceDeleted'                    => __( 'Space deleted.', 'buddynext' ),
					'couldNotDelete'                  => __( 'Could not delete the space.', 'buddynext' ),
					'saving'                          => __( 'Saving…', 'buddynext' ),
					'changesSaved'                    => __( 'Changes saved.', 'buddynext' ),
					'couldNotSaveChanges'             => __( 'Could not save changes.', 'buddynext' ),
					'permissionsSaved'                => __( 'Permissions saved.', 'buddynext' ),
					'couldNotSavePermissions'         => __( 'Could not save permissions.', 'buddynext' ),
					'spaceArchived'                   => __( 'Space archived.', 'buddynext' ),
					'couldNotArchive'                 => __( 'Could not archive the space. Try again.', 'buddynext' ),
					'spaceRestored'                   => __( 'Space restored.', 'buddynext' ),
					'couldNotRestore'                 => __( 'Could not restore the space. Try again.', 'buddynext' ),
					'couldNotUpdateNotifPref'         => __( 'Could not update notification preference.', 'buddynext' ),
					'notifPrefSaved'                  => __( 'Notification preference saved.', 'buddynext' ),
					'enterUsernameOrEmail'            => __( 'Enter a username or email address.', 'buddynext' ),
					'invitationSent'                  => __( 'Invitation sent', 'buddynext' ),
					'couldNotSendInvite'              => __( 'Could not send the invitation.', 'buddynext' ),
					'enterName'                       => __( 'Please enter a name.', 'buddynext' ),
					'creating'                        => __( 'Creating…', 'buddynext' ),
					'spaceCreated'                    => __( 'Space created.', 'buddynext' ),
					'couldNotCreateSpace'             => __( 'Could not create the space.', 'buddynext' ),
					'seePlans'                        => __( 'See plans', 'buddynext' ),
					'createSpace'                     => __( 'Create space', 'buddynext' ),
					'confirmClose'                    => __( 'Close', 'buddynext' ),
					'pleaseConfirm'                   => __( 'Please confirm', 'buddynext' ),
					'confirm'                         => __( 'Confirm', 'buddynext' ),
					'leaveSpaceTitle'                 => __( 'Leave this space?', 'buddynext' ),
					'leaveSpaceConfirm'               => __( 'You will stop seeing its posts and can join again later.', 'buddynext' ),
					'leaveSpaceInviteOnly'            => __( 'You will lose access to its posts, and you will need a new invitation to come back.', 'buddynext' ),
					'leaveSpaceRequestOnly'           => __( 'You will lose access to its posts, and you will have to ask to join again and be approved.', 'buddynext' ),
					'leaveSpaceLoseRole'              => __( 'You will also lose your moderator role here, and it is not restored if you join again.', 'buddynext' ),
					'leaveSpaceOk'                    => __( 'Leave', 'buddynext' ),
					'reportSpaceTitle'                => __( 'Report this space', 'buddynext' ),
					'toastReportSubmitted'            => __( 'Report submitted. Thanks for keeping the community safe.', 'buddynext' ),
					'toastCouldNotReport'             => __( 'Could not submit report. Try again.', 'buddynext' ),
					// Directory subtitle count, kept in sync by the store after a
					// client-side re-render (SSR count would otherwise go stale on
					// search — card 10297104779). Singular/plural pairs so the JS can
					// pick the right form without a plural engine.
					'sdAvailableOne'                  => __( '1 space available', 'buddynext' ),
					/* translators: %s: number of spaces. */
					'sdAvailableMany'                 => __( '%s spaces available', 'buddynext' ),
					'sdResultsOne'                    => __( '1 result', 'buddynext' ),
					/* translators: %s: number of matching spaces. */
					'sdResultsMany'                   => __( '%s results', 'buddynext' ),
					'couldNotUploadCover'             => __( 'Could not upload cover.', 'buddynext' ),
					'coverUpdated'                    => __( 'Cover updated', 'buddynext' ),
					'couldNotRemoveCover'             => __( 'Could not remove cover.', 'buddynext' ),
					'coverRemoved'                    => __( 'Cover removed.', 'buddynext' ),
					'uploading'                       => __( 'Uploading…', 'buddynext' ),
					'couldNotUploadIcon'              => __( 'Could not upload icon.', 'buddynext' ),
					'iconUpdated'                     => __( 'Icon updated.', 'buddynext' ),
					'couldNotRemoveIcon'              => __( 'Could not remove icon.', 'buddynext' ),
					'iconRemoved'                     => __( 'Icon removed.', 'buddynext' ),
					'networkError'                    => __( 'Network error. Try again.', 'buddynext' ),
					'networkErrorRetry'               => __( 'Network error. Try again.', 'buddynext' ),
					// Spaces directory card meta + keyset pager. Read by spaces/store.js
					// via t() but never injected, so they always rendered English.
					/* translators: %d: number of sub-spaces */
					'subspaceCountOne'                => __( '%d sub-space', 'buddynext' ),
					/* translators: %d: number of sub-spaces */
					'subspacesCount'                  => __( '%d sub-spaces', 'buddynext' ),
					'pagerLabel'                      => __( 'Spaces directory pages', 'buddynext' ),
					'nextPage'                        => __( 'Next ›', 'buddynext' ),
					// Parent-space picker (space settings). Read by spaces/store.js via
					// t() but never injected, so they always fell through to English
					// (card 10264295263 round-3).
					'parentSearchFailed'              => __( 'Could not search spaces. Check your connection and try again.', 'buddynext' ),
					'parentNoMatch'                   => __( 'No top-level spaces you manage match that name.', 'buddynext' ),
					'parentMoreExist'                 => __( 'Showing the first matches: keep typing to narrow the list.', 'buddynext' ),
					// Space feed search + join request. Read by spaces/store.js via
					// t() but never injected, so they always rendered English.
					'discussionSearchFailed'          => __( 'Could not search discussions. Check your connection and try again.', 'buddynext' ),
					'discussionNoMatch'               => __( 'No discussions found. Leave this empty to create a new one.', 'buddynext' ),
					'unlinkDiscussionTitle'           => __( 'Unlink this discussion?', 'buddynext' ),
					'unlinkDiscussionBody'            => __( 'The discussion and its posts stay where they are, and everyone who is a member of this space stays a member. New discussion posts stop appearing in this space. You can turn Discussion on again later to create or link one.', 'buddynext' ),
					'unlinkDiscussionOk'              => __( 'Unlink', 'buddynext' ),
					'discussionUnlinked'              => __( 'Discussion unlinked.', 'buddynext' ),
					'joinRequested'                   => __( 'Request sent: you’ll be notified when it’s approved.', 'buddynext' ),
				),
				// Parent-picker page size, injected so the JS "keep typing to narrow"
				// affordance (fired when a full page returns) stays in step with the
				// server default instead of a hardcoded copy (card 10264295263).
				'parentPage' => \BuddyNext\Spaces\SpaceService::ELIGIBLE_PARENTS_PAGE,
			)
		);
	}

	/**
	 * Messages/store: native /messages/ UI — composer, thread actions, reactions,
	 * reports, block, group create / manage.
	 *
	 * @return void
	 */
	private function i18n_messages(): void {
		global $wp_locale;
		wp_interactivity_state(
			'buddynext/messages',
			array(
				// Live-drawn bubbles and day lines print their time like the server ones
				// (templates/parts/dm-message.php: wp_date( time_format ) in the site zone).
				'clock'     => array(
					'offset'     => (int) timezone_offset_get( wp_timezone(), new \DateTime( 'now', new \DateTimeZone( 'UTC' ) ) ),
					'format'     => (string) get_option( 'time_format', 'g:i A' ),
					'dateFormat' => (string) get_option( 'date_format', 'F j, Y' ),
					'names'      => array(
						'month'      => array_values( $wp_locale->month_genitive ),
						'monthShort' => array_values( $wp_locale->month_abbrev ),
						'day'        => array_values( $wp_locale->weekday ),
						'dayShort'   => array_values( $wp_locale->weekday_abbrev ),
					),
				),
				// The engine's site-wide download switch (no item = the switch alone),
				// for live-drawn media whose payload carries no per-item answer.
				'downloads' => \BuddyNext\Media\MediaClient::downloads_allowed( 0 ),
				// Picture and name of every reaction on the site: a live chip can carry one this viewer cannot pick.
				'reactions' => \BuddyNext\Reactions\ReactionService::pictures(),
				'i18n'      => array(
					'reaction'                  => __( 'Reaction', 'buddynext' ),
					'sendFailed'                => __( 'Could not send. Try again.', 'buddynext' ),
					'today'                     => __( 'Today', 'buddynext' ),
					'yesterday'                 => __( 'Yesterday', 'buddynext' ),
					/* translators: %d: number of unread messages. */
					'unreadCount'               => __( '%d unread', 'buddynext' ),
					'justNow'                   => buddynext_time_ago( gmdate( 'Y-m-d H:i:s' ) ),
					'composeNewGroup'           => __( 'New group', 'buddynext' ),
					'composeNewMessage'         => __( 'New message', 'buddynext' ),
					'composeHint'               => __( 'Search for a person to message.', 'buddynext' ),
					'composeNone'               => __( 'No people found.', 'buddynext' ),
					// Recipient search failed (403/429/500/offline). Rendered as an
					// in-list hint inside the open dropdown, not a toast, so the
					// picker never keeps showing the previous query's stale rows.
					'composeError'              => __( 'Could not search right now. Try again.', 'buddynext' ),
					'memberCountSingular'       => __( '1 member', 'buddynext' ),
					/* translators: %d: number of members. */
					'memberCountPlural'         => __( '%d members', 'buddynext' ),
					'roleAdmin'                 => __( 'Admin', 'buddynext' ),
					'roleMember'                => __( 'Member', 'buddynext' ),
					'makeMember'                => __( 'Make member', 'buddynext' ),
					'makeAdmin'                 => __( 'Make admin', 'buddynext' ),
					'groupRenamed'              => __( 'Group renamed', 'buddynext' ),
					'groupActionFailed'         => __( 'Something went wrong.', 'buddynext' ),
					'groupCreateFailed'         => __( 'Could not create the group.', 'buddynext' ),
					'groupLeaveConfirm'         => __( 'Leave this group?', 'buddynext' ),
					'groupLeaveBody'            => __( 'You will stop receiving messages from this conversation.', 'buddynext' ),
					'groupLeaveOk'              => __( 'Leave', 'buddynext' ),
					'attachment'                => __( 'Attachment', 'buddynext' ),
					'attachmentGone'            => __( 'This attachment is no longer available.', 'buddynext' ),
					'playVideo'                 => __( 'Play video', 'buddynext' ),
					'playAudio'                 => __( 'Play audio', 'buddynext' ),
					'pauseAudio'                => __( 'Pause', 'buddynext' ),
					'seek'                      => __( 'Seek', 'buddynext' ),
					'cannotPlay'                => __( 'Can\'t play this', 'buddynext' ),
					// DM attachment upload failed (too large, disallowed type, quota).
					// Fallback only — the server's own reason is preferred when present.
					'attachmentUploadFailed'    => __( 'Could not attach that file. Try a different one.', 'buddynext' ),
					'noPhotosShared'            => __( 'No photos shared yet.', 'buddynext' ),
					'mediaEmpty'                => __( 'No photos to share yet.', 'buddynext' ),
					'emojiPickerClose'          => __( 'Close emoji picker', 'buddynext' ),
					'sendDeniedBlocked'         => __( 'You can no longer message this person.', 'buddynext' ),
					'sendDeniedDmsDisabled'     => __( 'This person isn’t accepting messages right now.', 'buddynext' ),
					'sendDeniedMutualFollow'    => __( 'This person only accepts messages from people they follow back.', 'buddynext' ),
					'sendDeniedRateLimited'     => __( 'You’re sending messages too quickly: please wait a moment.', 'buddynext' ),
					'sendDeniedTooLong'         => __( 'That message is too long to send.', 'buddynext' ),
					'sendDeniedNotParticipant'  => __( 'You can no longer post to this conversation.', 'buddynext' ),
					'sendDeniedGeneric'         => __( 'Your message couldn’t be sent. Try again.', 'buddynext' ),
					'reportMessageTitle'        => __( 'Report this message', 'buddynext' ),
					'reportMessageSuccess'      => __( 'Message reported. Our moderators will review it.', 'buddynext' ),
					'reportMessageFailed'       => __( 'Could not report this message. Try again.', 'buddynext' ),
					'thisMember'                => __( 'this member', 'buddynext' ),
					/* translators: %s: member display name. */
					'blockTitle'                => __( 'Block %s?', 'buddynext' ),
					'blockBody'                 => __( 'You will not see each other’s posts, comments, reactions or profile, and they cannot message, invite or notify you. You can unblock them later from their profile.', 'buddynext' ),
					'blockConfirm'              => __( 'Block', 'buddynext' ),
					/* translators: %s: member display name. */
					'blockSuccess'              => __( '%s blocked', 'buddynext' ),
					/* translators: %s: member display name. */
					'blockFailed'               => __( 'Could not block %s. Try again.', 'buddynext' ),
					/* translators: %s: member display name. */
					'unblockSuccess'            => __( '%s unblocked', 'buddynext' ),
					/* translators: %s: member display name. */
					'unblockFailed'             => __( 'Could not unblock %s. Try again.', 'buddynext' ),
					'reportConversationTitle'   => __( 'Report this member', 'buddynext' ),
					'sendAlreadySent'           => __( 'Already sent.', 'buddynext' ),
					'conversationMuted'         => __( 'Conversation muted', 'buddynext' ),
					'conversationUnmuted'       => __( 'Conversation unmuted', 'buddynext' ),
					'conversationMuteFailed'    => __( 'Could not update this conversation. Try again.', 'buddynext' ),
					'conversationPinned'        => __( 'Conversation pinned', 'buddynext' ),
					'conversationUnpinned'      => __( 'Conversation unpinned', 'buddynext' ),
					'conversationPinLimit'      => __( 'You have pinned as many conversations as you can. Unpin one first.', 'buddynext' ),
					'conversationPinFailed'     => __( 'Could not update this conversation. Try again.', 'buddynext' ),
					'reactionFailed'            => __( 'Could not save your reaction. Try again.', 'buddynext' ),
					'reportConversationSuccess' => __( 'Reported. Our moderators will review it.', 'buddynext' ),
					'reportConversationFailed'  => __( 'Could not submit the report. Try again.', 'buddynext' ),
					// Delete + unsend message flow. Read by messages/store.js via t() but
					// never injected, so the entire delete/unsend UX rendered English.
					'deleteMsgTitle'            => __( 'Delete this message?', 'buddynext' ),
					'deleteMsgBody'             => __( 'This removes the message for everyone and leaves a "message deleted" note. This cannot be undone.', 'buddynext' ),
					'deleteMsgConfirm'          => __( 'Delete', 'buddynext' ),
					'msgDeleted'                => __( 'This message was deleted', 'buddynext' ),
					'deleteMsgNotSender'        => __( 'You can only delete your own messages.', 'buddynext' ),
					'deleteMsgFailed'           => __( 'Could not delete the message. Try again.', 'buddynext' ),
					'msgEdited'                 => __( 'Edited', 'buddynext' ),
					'editMsgFailed'             => __( 'Could not save the edit. Try again.', 'buddynext' ),
					'removeMsgTitle'            => __( 'Remove this message for you?', 'buddynext' ),
					'removeMsgBody'             => __( 'It disappears from your view only. Everyone else in the conversation still sees it. This cannot be undone.', 'buddynext' ),
					'removeMsgConfirm'          => __( 'Remove', 'buddynext' ),
					'removeMsgFailed'           => __( 'Could not remove the message. Try again.', 'buddynext' ),
					'unsendMsgTitle'            => __( 'Unsend this message?', 'buddynext' ),
					'unsendMsgBody'             => __( 'This removes the message for everyone and leaves a note in its place. Unsend only works for a short time after sending.', 'buddynext' ),
					'unsendMsgConfirm'          => __( 'Unsend', 'buddynext' ),
					'unsendMsgExpired'          => __( 'The time to unsend this message has passed. You can still delete it.', 'buddynext' ),
					'unsendMsgNotSender'        => __( 'You can only unsend your own messages.', 'buddynext' ),
					'unsendMsgFailed'           => __( 'Could not unsend the message. Try again.', 'buddynext' ),
					// Conversation delete failed (403/500/offline). The store keeps the
					// confirm modal open and toasts this instead of redirecting to the
					// inbox, which used to make a failed delete look done.
					'deleteConversationFailed'  => __( 'Could not delete this conversation. Try again.', 'buddynext' ),
				),
			)
		);
	}

	/**
	 * Media/albums store: strings the media-tab context does not carry because
	 * they are rendered imperatively into the detail / picker grids (error and
	 * retry copy, reorder rollback).
	 *
	 * @return void
	 */
	private function i18n_media(): void {
		wp_interactivity_state(
			'buddynext/media-albums',
			array(
				'i18n' => array(
					'detailFailed'            => __( 'Could not load this album.', 'buddynext' ),
					'pickerFailed'            => __( 'Could not load your media.', 'buddynext' ),
					'loadFailedBody'          => __( 'Something went wrong. Check your connection and try again.', 'buddynext' ),
					'retry'                   => __( 'Try again', 'buddynext' ),
					'reorderFailed'           => __( 'Could not save the new order. Your photos were put back.', 'buddynext' ),
					// Album CRUD + media picker toasts and dialogs. Read by
					// media/albums-store.js via t() but were never injected, so
					// they always rendered the English JS fallback.
					'albumCreated'            => __( 'Album created', 'buddynext' ),
					'albumSaved'              => __( 'Album updated', 'buddynext' ),
					'albumDeleted'            => __( 'Album deleted', 'buddynext' ),
					'createFailed'            => __( 'Could not save the album.', 'buddynext' ),
					'deleteFailed'            => __( 'Could not delete the album.', 'buddynext' ),
					'confirmDeleteAlbumTitle' => __( 'Delete this album?', 'buddynext' ),
					'confirmDeleteAlbumBody'  => __( 'The photos stay in your media.', 'buddynext' ),
					'delete'                  => __( 'Delete', 'buddynext' ),
					'emptyAlbum'              => __( 'This album is empty.', 'buddynext' ),
					'added'                   => __( 'Added to album', 'buddynext' ),
					'addFailed'               => __( 'Could not add media.', 'buddynext' ),
					'removeFromAlbum'         => __( 'Remove from album', 'buddynext' ),
					'confirmRemove'           => __( 'Remove this from the album?', 'buddynext' ),
					'removedFromAlbum'        => __( 'Removed from album', 'buddynext' ),
					'removeFailed'            => __( 'Could not remove.', 'buddynext' ),
					'setCover'                => __( 'Set as cover', 'buddynext' ),
					'moveEarlier'             => __( 'Move earlier', 'buddynext' ),
					'moveLater'               => __( 'Move later', 'buddynext' ),
					'coverSet'                => __( 'Cover updated', 'buddynext' ),
					'coverFailed'             => __( 'Could not set the cover.', 'buddynext' ),
					'uploadFailed'            => __( 'Could not upload that file.', 'buddynext' ),
					/* translators: 1: file number, 2: files being uploaded. */
					'uploadingFileOf'         => __( 'File %1$d of %2$d', 'buddynext' ),
					'uploadedOne'             => __( 'Uploaded and selected. Choose Add to put it in the album.', 'buddynext' ),
					'uploadedMany'            => __( 'Uploaded and selected. Choose Add to put them in the album.', 'buddynext' ),
					'uploadedSharedOne'       => __( 'Uploaded and shared to your feed. Choose Add to also put it in the album.', 'buddynext' ),
					'uploadedSharedMany'      => __( 'Uploaded and shared to your feed. Choose Add to also put them in the album.', 'buddynext' ),
				),
			)
		);
		// media/upload-store.js reads the buddynext/media namespace, which had no
		// i18n injected at all - every one of these rendered the English fallback.
		wp_interactivity_state(
			'buddynext/media',
			array(
				'i18n' => array(
					'empty'                 => __( 'No media uploaded yet.', 'buddynext' ),
					'remove'                => __( 'Remove', 'buddynext' ),
					'removed'               => __( 'Media removed', 'buddynext' ),
					'removeFailed'          => __( 'Could not remove.', 'buddynext' ),
					'confirmDeleteTitle'    => __( 'Remove this media?', 'buddynext' ),
					'confirmDeleteBody'     => __( 'This cannot be undone.', 'buddynext' ),
					/* translators: %s: comma-separated list of space album names. */
					'confirmDeleteInSpaces' => __( 'It will also be removed from these space albums: %s', 'buddynext' ),
				),
			)
		);
	}

	/**
	 * Profile/store: profile view + edit — crop/cover modals, repeater builder,
	 * validation, relationship actions, password + 2FA flows.
	 *
	 * @return void
	 */
	private function i18n_profile(): void {
		wp_interactivity_state(
			'buddynext/profile',
			array(
				'i18n' => array(
					'cropAvatar'                       => __( 'Crop avatar', 'buddynext' ),
					'cropAvatarCanvas'                 => __( 'Avatar preview. Use the arrow keys to move the picture.', 'buddynext' ),
					'avatarNotAnImage'                 => __( 'Choose a JPG, PNG, GIF or WebP picture.', 'buddynext' ),
					'twofaSecretCopied'                => __( 'Setup key copied', 'buddynext' ),
					'twofaBadgeOn'                     => __( 'On', 'buddynext' ),
					'twofaBadgeOff'                    => __( 'Off', 'buddynext' ),
					'twofaCodesCopied'                 => __( 'Backup codes copied', 'buddynext' ),
					'couldNotCopyManual'               => __( 'Could not copy. Select the text and copy it yourself.', 'buddynext' ),
					'avatarUnreadable'                 => __( 'That picture could not be opened. Choose a different JPG, PNG, GIF or WebP file.', 'buddynext' ),
					'positionAvatar'                   => __( 'Position your avatar', 'buddynext' ),
					'zoom'                             => __( 'Zoom', 'buddynext' ),
					'cancel'                           => __( 'Cancel', 'buddynext' ),
					'apply'                            => __( 'Apply', 'buddynext' ),
					'couldNotProcessImage'             => __( 'Could not process the image. Try a different file.', 'buddynext' ),
					'repositionCover'                  => __( 'Reposition cover photo', 'buddynext' ),
					'coverDragHint'                    => __( 'Drag to reposition · scroll or use the slider to zoom', 'buddynext' ),
					'coverFraming'                     => __( 'Cover framing. Use the arrow keys to move the picture, plus and minus to zoom.', 'buddynext' ),
					'saving'                           => __( 'Saving...', 'buddynext' ),
					'reposition'                       => __( 'Reposition', 'buddynext' ),
					'coverPositionFailed'              => __( 'Could not save the position. Try again.', 'buddynext' ),
					'coverPositionSaved'               => __( 'Cover position saved.', 'buddynext' ),
					'coverPositionReady'               => __( 'Position ready: click Save changes to keep it', 'buddynext' ),
					'thisField'                        => __( 'This field', 'buddynext' ),
					'avatarSaveFailed'                 => __( 'Avatar could not be saved', 'buddynext' ),
					'coverSaveFailed'                  => __( 'Cover could not be saved', 'buddynext' ),
					'photoUpdated'                     => __( 'Photo updated.', 'buddynext' ),
					'profileSaved'                     => __( 'Profile saved', 'buddynext' ),
					'fieldsNeedAttention'              => __( 'Some fields need attention', 'buddynext' ),
					'saveFailed'                       => __( 'Could not save. Try again.', 'buddynext' ),
					'handleReserved'                   => __( 'Reserved', 'buddynext' ),
					'handleTaken'                      => __( 'Taken', 'buddynext' ),
					'handleUnavailable'                => __( 'Not available', 'buddynext' ),
					'present'                          => __( 'Present', 'buddynext' ),
					'unmute'                           => __( 'Unmute', 'buddynext' ),
					'mute'                             => __( 'Mute', 'buddynext' ),
					'unrestrict'                       => __( 'Unrestrict', 'buddynext' ),
					'restrict'                         => __( 'Restrict', 'buddynext' ),
					'unblock'                          => __( 'Unblock', 'buddynext' ),
					'block'                            => __( 'Block', 'buddynext' ),
					/* translators: %d: number of remaining two-factor backup codes (singular). */
					'backupCodeLeftSingular'           => __( '%d backup code left.', 'buddynext' ),
					/* translators: %d: number of remaining two-factor backup codes (plural). */
					'backupCodesLeftPlural'            => __( '%d backup codes left.', 'buddynext' ),
					'dataExportDownloaded'             => __( 'Your data export has downloaded.', 'buddynext' ),
					'dataExportFailed'                 => __( 'Could not export your data. Try again.', 'buddynext' ),
					'skippedSuggestionsReset'          => __( 'Skipped suggestions are back.', 'buddynext' ),
					'skippedSuggestionsResetFailed'    => __( 'Could not reset skipped suggestions. Try again.', 'buddynext' ),
					'deleteAccountTitle'               => __( 'Delete your account?', 'buddynext' ),
					'deleteAccountMessage'             => __( 'This permanently deletes your account and removes your data. This cannot be undone.', 'buddynext' ),
					'deleteAccountConfirm'             => __( 'Delete my account', 'buddynext' ),
					// The re-auth step. Injected here rather than left to the JS
					// fallback, because a string that only exists as a default in
					// the store is invisible to the POT scanner and renders English
					// on every translated site (docs/standards/i18n.md).
					'deleteAccountPasswordPlaceholder' => __( 'Your password', 'buddynext' ),
					'deleteAccountPasswordRequired'    => __( 'Enter your password to confirm.', 'buddynext' ),
					'deleteAccountFailed'              => __( 'Could not delete your account.', 'buddynext' ),
					'deleteAccountFailedRetry'         => __( 'Could not delete your account. Try again.', 'buddynext' ),
					'profile'                          => __( 'Profile', 'buddynext' ),
					'profileLinkCopied'                => __( 'Profile link copied', 'buddynext' ),
					'couldNotCopyLongPress'            => __( 'Could not copy. Long-press the URL.', 'buddynext' ),
					/* translators: %s: profile URL. */
					'copyThisLink'                     => __( 'Copy this link: %s', 'buddynext' ),
					'socialUnlinked'                   => __( 'Account unlinked', 'buddynext' ),
					'connect'                          => __( 'Connect', 'buddynext' ),
					'socialUnlinkFailed'               => __( 'Could not unlink. Try again.', 'buddynext' ),
					'memberTypeSaved'                  => __( 'Member type updated', 'buddynext' ),
					'memberTypeFailed'                 => __( 'Could not update member type', 'buddynext' ),
					/* translators: %s: member type name */
					'memberTypeOnceTitle'              => __( 'Choose %s?', 'buddynext' ),
					'memberTypeOnceBody'               => __( 'You can only pick this once. After that, only an admin can change it.', 'buddynext' ),
					'memberTypeOnceConfirm'            => __( 'Choose', 'buddynext' ),
					'prefSaved'                        => __( 'Preference saved', 'buddynext' ),
					'displayNameRequired'              => __( 'Display name is required.', 'buddynext' ),
					'invalidUrl'                       => __( 'Enter a valid URL (https://example.com).', 'buddynext' ),
					/* translators: %s: field label. */
					'fieldRequired'                    => __( '%s is required.', 'buddynext' ),
					'avatarReady'                      => __( 'Avatar ready: click Save changes to keep it', 'buddynext' ),
					'couldNotPrepareImage'             => __( 'Could not prepare image. Try again.', 'buddynext' ),
					'removePhotoTitle'                 => __( 'Remove profile photo?', 'buddynext' ),
					'removePhotoBody'                  => __( 'Your photo will be replaced with your initials. You can upload a new one any time.', 'buddynext' ),
					'remove'                           => __( 'Remove', 'buddynext' ),
					'photoRemoved'                     => __( 'Profile photo removed', 'buddynext' ),
					'photoRemoveFailed'                => __( 'Could not remove your photo. Try again.', 'buddynext' ),
					'coverReady'                       => __( 'Cover ready: click Save changes to keep it', 'buddynext' ),
					'followed'                         => __( 'Followed', 'buddynext' ),
					'couldNotFollow'                   => __( 'Could not follow. Try again.', 'buddynext' ),
					'unfollowed'                       => __( 'Unfollowed', 'buddynext' ),
					'couldNotUnfollow'                 => __( 'Could not unfollow. Try again.', 'buddynext' ),
					'connectNoteBody'                  => __( 'Add a personal message to your connection request, or send it without one.', 'buddynext' ),
					'connectionSent'                   => __( 'Connection request sent', 'buddynext' ),
					'couldNotSendRequest'              => __( 'Could not send request', 'buddynext' ),
					'requestWithdrawn'                 => __( 'Request withdrawn', 'buddynext' ),
					'couldNotWithdrawRequest'          => __( 'Could not withdraw the request. Try again.', 'buddynext' ),
					'couldNotAcceptRequest'            => __( 'Could not accept the request. Try again.', 'buddynext' ),
					'couldNotDeclineRequest'           => __( 'Could not decline the request. Try again.', 'buddynext' ),
					'couldNotDisconnect'               => __( 'Could not disconnect. Try again.', 'buddynext' ),
					'connected'                        => __( 'Connected', 'buddynext' ),
					'requestDeclined'                  => __( 'Request declined', 'buddynext' ),
					'disconnected'                     => __( 'Disconnected', 'buddynext' ),
					'copyFailed'                       => __( 'Could not copy link.', 'buddynext' ),
					'unmuted'                          => __( 'Unmuted', 'buddynext' ),
					'muted'                            => __( 'Muted', 'buddynext' ),
					'muteFailed'                       => __( 'Could not update mute state', 'buddynext' ),
					'undo'                             => __( 'Undo', 'buddynext' ),
					'noLongerRestricted'               => __( 'No longer restricted', 'buddynext' ),
					'restricted'                       => __( 'Restricted. They can still see your profile, but their comments are hidden from others.', 'buddynext' ),
					'restrictFailed'                   => __( 'Could not update restrict state', 'buddynext' ),
					/* translators: %s: member display name. */
					'memberBlockedNamed'               => __( '%s blocked', 'buddynext' ),
					'memberBlocked'                    => __( 'Member blocked', 'buddynext' ),
					'blockFailed'                      => __( 'Could not block. Try again.', 'buddynext' ),
					'reportProfileTitle'               => __( 'Report this profile', 'buddynext' ),
					'reportFailed'                     => __( 'Could not submit report. Try again.', 'buddynext' ),
					'reportSubmitted'                  => __( 'Report submitted. Thanks for keeping the community safe.', 'buddynext' ),
					'checkInboxConfirm'                => __( 'Check your inbox to confirm.', 'buddynext' ),
					'verifyEmailFailed'                => __( 'Could not send verification email. Try again.', 'buddynext' ),
					// The "confirm my email with a code" path is a different action
					// from sending the email, but both call sites reused
					// verifyEmailFailed with a second English fallback ("Could not
					// verify."), so a translated site showed the send-email wording
					// where English showed the verify wording. Its own key so each
					// action reads correctly on every locale (card 10294029304 Gap C).
					'verifyConfirmFailed'              => __( 'Could not verify. Try again.', 'buddynext' ),
					'emailVerified'                    => __( 'Your email address is now marked as verified.', 'buddynext' ),
					'pwVeryWeak'                       => __( 'Very weak', 'buddynext' ),
					'pwWeak'                           => __( 'Weak', 'buddynext' ),
					'pwFair'                           => __( 'Fair', 'buddynext' ),
					'pwGood'                           => __( 'Good', 'buddynext' ),
					'pwStrong'                         => __( 'Strong', 'buddynext' ),
					'enterCurrentPassword'             => __( 'Enter your current password.', 'buddynext' ),
					'enterNewPassword'                 => __( 'Enter a new password.', 'buddynext' ),
					'passwordsNoMatch'                 => __( 'Passwords do not match.', 'buddynext' ),
					'passwordUpdated'                  => __( 'Password updated', 'buddynext' ),
					'passwordChangeFailed'             => __( 'Could not change password. Try again.', 'buddynext' ),
					'signedOutEverywhere'              => __( 'Signed out of every other session', 'buddynext' ),
					'signOutFailed'                    => __( 'Could not sign out everywhere. Try again.', 'buddynext' ),
					'twofaSetupFailed'                 => __( 'Could not start setup. Try again.', 'buddynext' ),
					'twofaCodeMismatch'                => __( 'That code did not match.', 'buddynext' ),
					'somethingWentWrong'               => __( 'Something went wrong. Try again.', 'buddynext' ),
					'twofaOn'                          => __( 'Two-factor authentication is on.', 'buddynext' ),
					'twofaQrAlt'                       => __( 'QR code for your authenticator app', 'buddynext' ),
					'enterPassword'                    => __( 'Enter your password.', 'buddynext' ),
					'twofaRegenFailed'                 => __( 'Could not regenerate codes.', 'buddynext' ),
					'twofaOff'                         => __( 'Two-factor authentication is off.', 'buddynext' ),
					'twofaDisableFailed'               => __( 'Could not turn off two-factor.', 'buddynext' ),
					'unblocked'                        => __( 'Unblocked', 'buddynext' ),
					'unblockFailed'                    => __( 'Could not unblock', 'buddynext' ),
					// Per-field visibility selector (edit profile). Read by profile/store.js
					// via t() but never injected, so the picker labels always rendered
					// English regardless of locale.
					'visWhoCanSee'                     => __( 'Who can see this field', 'buddynext' ),
					'visPublic'                        => __( 'Public', 'buddynext' ),
					'visMembers'                       => __( 'Members', 'buddynext' ),
					'visFollowers'                     => __( 'Followers', 'buddynext' ),
					'visConnections'                   => __( 'Connections', 'buddynext' ),
					'visPrivate'                       => __( 'Only me', 'buddynext' ),
					// Cover-photo remove dialog + follow-request toasts. Read by
					// profile/store.js via t() but never injected, so they always
					// rendered English. coverRemoved is profile-specific ("Cover photo
					// removed"); the spaces namespace has its own "Cover removed.".
					'removeCoverTitle'                 => __( 'Remove cover photo?', 'buddynext' ),
					'removeCoverBody'                  => __( 'Your cover photo will be cleared. You can upload a new one any time.', 'buddynext' ),
					'coverRemoved'                     => __( 'Cover photo removed', 'buddynext' ),
					'coverRemoveFailed'                => __( 'Could not remove your cover. Try again.', 'buddynext' ),
					'followRequested'                  => __( 'Follow request sent', 'buddynext' ),
					'followRequestWithdrawn'           => __( 'Follow request withdrawn', 'buddynext' ),
				),
			)
		);
	}

	/**
	 * Moderation/store: report queue, user sanctions, appeals, and space
	 * moderation dialogs/toasts.
	 *
	 * @return void
	 */
	private function i18n_moderation(): void {
		wp_interactivity_state(
			'buddynext/community-admin',
			array(
				'i18n' => array(
					'roleUpdated' => __( 'Member role updated.', 'buddynext' ),
					'roleFailed'  => __( 'Could not update the role. Try again.', 'buddynext' ),
				),
			)
		);

		wp_interactivity_state(
			'buddynext/moderation',
			array(
				'i18n'              => array(
					'dismissFailed'         => __( 'Could not dismiss the report. Try again.', 'buddynext' ),
					'warnPolicyReminder'    => __( 'Content policy reminder', 'buddynext' ),
					'warnTitle'             => __( 'Warn this member?', 'buddynext' ),
					'warnBody'              => __( 'They are notified and can read this message on their Account status page.', 'buddynext' ),
					'warnConfirm'           => __( 'Send warning', 'buddynext' ),
					'strikeTitle'           => __( 'Issue a strike?', 'buddynext' ),
					'strikeBody'            => __( 'They can read this reason on their Account status page. Strikes add up toward automatic suspension.', 'buddynext' ),
					'strikeConfirm'         => __( 'Issue strike', 'buddynext' ),
					'reasonRequired'        => __( 'Add a reason. The member will see it.', 'buddynext' ),
					'warnSpaceRule'         => __( 'Space rule violation', 'buddynext' ),
					'strikeReportedContent' => __( 'Strike issued for reported content', 'buddynext' ),
					'cwAdded'               => __( 'Content warning applied', 'buddynext' ),
					'cwCleared'             => __( 'Content warning cleared', 'buddynext' ),
					'cwFailed'              => __( 'Could not update the content warning. Try again.', 'buddynext' ),
					'removeContentTitle'    => __( 'Remove this content?', 'buddynext' ),
					'removeContentBody'     => __( 'The reported item will be taken down from public view and the report marked resolved.', 'buddynext' ),
					'removeLabel'           => __( 'Remove', 'buddynext' ),
					'contentRemoved'        => __( 'Content removed', 'buddynext' ),
					'removeContentFailed'   => __( 'Could not remove the content. Try again.', 'buddynext' ),
					'reportResolved'        => __( 'Report resolved', 'buddynext' ),
					'resolveFailed'         => __( 'Could not resolve the report. Try again.', 'buddynext' ),
					'reportEscalated'       => __( 'Report escalated', 'buddynext' ),
					'escalateFailed'        => __( 'Could not escalate the report. Try again.', 'buddynext' ),
					'warningSent'           => __( 'Warning sent.', 'buddynext' ),
					'warnUserFailed'        => __( 'Could not warn the member.', 'buddynext' ),
					'strikeIssued'          => __( 'Strike issued.', 'buddynext' ),
					'strikeUserFailed'      => __( 'Could not issue a strike.', 'buddynext' ),
					// Reverse strike — the counterpart to the above. The report row's
					// Reverse control shows/hides from the live count after every strike
					// or reversal.
					'strikeReversed'        => __( 'Strike reversed', 'buddynext' ),
					'reverseStrikeFailed'   => __( 'Could not reverse the strike. Try again.', 'buddynext' ),
					'noActiveStrikes'       => __( 'This member has no active strikes.', 'buddynext' ),
					/* translators: %d: number of active strikes. */
					'reverseStrikeAria'     => __( 'Reverse the most recent strike (%d active)', 'buddynext' ),
					'suspendUserTitle'      => __( 'Suspend this member?', 'buddynext' ),
					'suspendUserBody'       => __( 'They lose posting access, and see the reason you choose on their account page and in the suspension email.', 'buddynext' ),
					'suspendLabel'          => __( 'Suspend', 'buddynext' ),
					'suspendReasonLabel'    => __( 'Reason (shown to the member)', 'buddynext' ),
					'suspendReasonPick'     => __( 'Choose a reason', 'buddynext' ),
					'suspendNoteLabel'      => __( 'Note (optional, required for Other)', 'buddynext' ),
					'suspendLengthLabel'    => __( 'Suspension length', 'buddynext' ),
					'suspendIndefinite'     => __( 'Indefinite (until lifted)', 'buddynext' ),
					/* translators: %d: number of days. */
					'suspendDays'           => __( '%d days', 'buddynext' ),
					'suspendOneDay'         => __( '1 day', 'buddynext' ),
					'suspendHidePosts'      => __( 'Hide their posts while suspended', 'buddynext' ),
					'suspendNeedReason'     => __( 'Choose a reason. The member will see it.', 'buddynext' ),
					'suspendNeedNote'       => __( 'Add a note to explain the reason when you choose Other.', 'buddynext' ),
					'userSuspended'         => __( 'Member suspended.', 'buddynext' ),
					'suspendUserFailed'     => __( 'Could not suspend the member.', 'buddynext' ),
					/* translators: %s: member display name. */
					'unsuspendTitleNamed'   => __( 'Lift %s\'s suspension?', 'buddynext' ),
					'unsuspendTitle'        => __( 'Lift this suspension?', 'buddynext' ),
					'unsuspendBody'         => __( 'They can post and take part again straight away. This is recorded in the moderation log.', 'buddynext' ),
					'unsuspendLabel'        => __( 'Unsuspend', 'buddynext' ),
					'userUnsuspended'       => __( 'Suspension lifted.', 'buddynext' ),
					'alreadyUnsuspended'    => __( 'This suspension was already lifted.', 'buddynext' ),
					'unsuspendFailed'       => __( 'Could not lift the suspension. Try again.', 'buddynext' ),
					/* translators: %s: member display name. */
					'shadowBanTitle'        => __( 'Shadow-ban %s?', 'buddynext' ),
					'shadowBanBody'         => __( 'They can keep posting, but nobody else sees what they post and they are not told. Site moderators still see it.', 'buddynext' ),
					'shadowBanLabel'        => __( 'Shadow-ban', 'buddynext' ),
					'shadowBanned'          => __( 'Member shadow-banned. They are not told.', 'buddynext' ),
					'shadowBanLifted'       => __( 'Shadow ban lifted.', 'buddynext' ),
					'shadowBanFailed'       => __( 'Could not change the shadow ban. Try again.', 'buddynext' ),
					'spacesLoadFailed'      => __( 'Could not load this member\'s Spaces. Try again.', 'buddynext' ),
					'noSpacesToBan'         => __( 'This member is no longer in a Space you can ban them from.', 'buddynext' ),
					/* translators: %s: member display name. */
					'banFromSpaceTitle'     => __( 'Ban %s from a Space?', 'buddynext' ),
					'banFromSpaceBody'      => __( 'They leave the Space and cannot rejoin until the ban is lifted. This is recorded in the moderation log.', 'buddynext' ),
					'banLabel'              => __( 'Ban', 'buddynext' ),
					'spaceFieldLabel'       => __( 'Space', 'buddynext' ),
					'banReasonLabel'        => __( 'Reason (optional)', 'buddynext' ),
					'spaceBanned'           => __( 'Banned from the Space.', 'buddynext' ),
					'spaceBanFailed'        => __( 'Could not ban the member. Try again.', 'buddynext' ),
					'noSpaceBans'           => __( 'This member has no Space bans now.', 'buddynext' ),
					/* translators: %s: member display name. */
					'unbanFromSpaceTitle'   => __( 'Lift a Space ban for %s?', 'buddynext' ),
					'unbanFromSpaceBody'    => __( 'They can ask to join that Space again. This is recorded in the moderation log.', 'buddynext' ),
					'unbanLabel'            => __( 'Lift ban', 'buddynext' ),
					'spaceUnbanned'         => __( 'Space ban lifted.', 'buddynext' ),
					'alreadyUnbanned'       => __( 'That ban was already lifted.', 'buddynext' ),
					'spaceUnbanFailed'      => __( 'Could not lift the ban. Try again.', 'buddynext' ),
					'appealTooShort'        => __( 'Describe why you are appealing (at least 10 characters).', 'buddynext' ),
					'appealSubmitted'       => __( 'Your appeal has been submitted.', 'buddynext' ),
					'appealSubmitFailed'    => __( 'Could not submit your appeal. Try again.', 'buddynext' ),
					'approveAppealTitle'    => __( 'Approve this appeal?', 'buddynext' ),
					'approveAppealBody'     => __( 'The member’s suspension will be lifted and they will be notified.', 'buddynext' ),
					'approveLabel'          => __( 'Approve', 'buddynext' ),
					'appealApproved'        => __( 'Appeal approved: suspension lifted.', 'buddynext' ),
					'approveAppealFailed'   => __( 'Could not approve the appeal. Try again.', 'buddynext' ),
					'denyAppealTitle'       => __( 'Deny this appeal?', 'buddynext' ),
					'appealNotePlaceholder' => __( 'Optional note', 'buddynext' ),
					'appealNoteLabel'       => __( 'Note for the member (optional)', 'buddynext' ),
					'denyAppealBody'        => __( 'The suspension stays in place. The member will be notified of the decision.', 'buddynext' ),
					'denyLabel'             => __( 'Deny', 'buddynext' ),
					'appealDenied'          => __( 'Appeal denied', 'buddynext' ),
					'denyAppealFailed'      => __( 'Could not deny the appeal. Try again.', 'buddynext' ),
					'removeFromSpaceTitle'  => __( 'Remove this member from the space?', 'buddynext' ),
					'removeFromSpaceBody'   => __( 'They will lose access to this space immediately. This does not suspend their platform account.', 'buddynext' ),
					// Space moderation panel. These actions suppress the shared
					// error toast because they own their feedback, so every
					// outcome needs a string here or a failure (a 403, say) is
					// silent.
					'memberWarned'          => __( 'Warning sent.', 'buddynext' ),
					'warnMemberFailed'      => __( 'Could not warn the member.', 'buddynext' ),
					'removeFromSpaceFailed' => __( 'Could not remove the member from this space. Try again.', 'buddynext' ),
					'approveRequestFailed'  => __( 'Could not approve the join request. Try again.', 'buddynext' ),
					'declineRequestFailed'  => __( 'Could not decline the join request. Try again.', 'buddynext' ),
				),
				// The suspend dialog's reason list (one source: ModerationService) and
				// whether this viewer may suspend with no end date (the same ability
				// ModerationService::suspend_user() enforces).
				'suspensionReasons' => array_map(
					static fn( $code, $label ): array => array( (string) $code, (string) $label ),
					array_keys( \BuddyNext\Moderation\ModerationService::suspension_reasons() ),
					array_values( \BuddyNext\Moderation\ModerationService::suspension_reasons() )
				),
				'suspendNoteMax'    => \BuddyNext\Moderation\ModerationService::SUSPENSION_NOTE_MAX,
				'canSuspendForever' => buddynext_can( get_current_user_id(), 'buddynext-moderation/suspend-indefinitely' ),
			)
		);
	}

	/**
	 * Onboarding/store: 4-step wizard — step labels, profile preview, username
	 * availability, join/follow buttons, avatar upload, and completion.
	 *
	 * @return void
	 */
	private function i18n_onboarding(): void {
		wp_interactivity_state(
			'buddynext/onboarding',
			array(
				'i18n'         => array(
					/* translators: 1: current step number, 2: total step count */
					'stepLabel'                => __( 'Step %1$s of %2$s', 'buddynext' ),
					'displayNameError'         => __( 'Display name must be at least 2 characters.', 'buddynext' ),
					'previewName'              => __( 'Your name', 'buddynext' ),
					'previewHandle'            => __( '@username', 'buddynext' ),
					'previewBio'               => __( "Add a short bio so people know what you're into.", 'buddynext' ),
					'usernameChecking'         => __( 'Checking…', 'buddynext' ),
					'usernameAvailable'        => __( 'Available', 'buddynext' ),
					// Badge words by the server's refusal code: reserved and taken are
					// different advice (a free variant of a reserved word is still reserved).
					'usernameTaken'            => __( 'Taken', 'buddynext' ),
					'usernameReserved'         => __( 'Reserved', 'buddynext' ),
					'usernameUnavailable'      => __( 'Not available', 'buddynext' ),
					'btnJoin'                  => __( 'Join', 'buddynext' ),
					'btnJoined'                => __( 'Joined', 'buddynext' ),
					'btnFollow'                => __( 'Follow', 'buddynext' ),
					'btnFollowing'             => __( 'Following', 'buddynext' ),
					'btnRequested'             => __( 'Requested', 'buddynext' ),
					'toastRequested'           => __( 'Follow request sent.', 'buddynext' ),
					'toastJoinedSpace'         => __( 'Joined the space.', 'buddynext' ),
					'toastLeftSpace'           => __( 'Left the space.', 'buddynext' ),
					'toastSpaceUpdateFailed'   => __( 'Could not update space. Try again.', 'buddynext' ),
					'toastFollowing'           => __( 'Following.', 'buddynext' ),
					'toastUnfollowed'          => __( 'Unfollowed.', 'buddynext' ),
					'toastFollowUpdateFailed'  => __( 'Could not update follow. Try again.', 'buddynext' ),
					/* translators: %s: maximum upload size in megabytes. */
					'toastImageTooLarge'       => __( 'Image too large. Max %sMB.', 'buddynext' ),
					/* translators: 1: maximum megapixels, 2: maximum pixels on a single side */
					'toastImageDimensions'     => __( 'That image is too large to process (over %1$s megapixels or %2$s pixels on a side). Please choose a smaller photo.', 'buddynext' ),
					'toastPhotoUploadFailed'   => __( 'Could not upload photo. Try again.', 'buddynext' ),
					'toastPhotoUpdated'        => __( 'Profile photo updated.', 'buddynext' ),
					'toastAllSet'              => __( 'You are all set. Welcome aboard!', 'buddynext' ),
					'toastFinishFailed'        => __( 'Could not finish onboarding. Try again.', 'buddynext' ),
					'toastInterestsSaveFailed' => __( 'Could not save your interests. Try again.', 'buddynext' ),
					'errorGeneric'             => __( 'Something went wrong. Try again.', 'buddynext' ),
					// Finish-step failures. The wizard used to fire the profile / handle /
					// channel writes and forget them, so a rejected save still reached the
					// success screen. Each failure now keeps the member on the wizard with
					// the reason, so their data is never lost behind "You're all set".
					'errorProfileSaveFailed'   => __( 'Your profile could not be saved. Please check your details and try again.', 'buddynext' ),
					'errorHandleTaken'         => __( 'That username is not available. Please choose another.', 'buddynext' ),
					'errorChannelsSaveFailed'  => __( 'Your notification settings could not be saved. Try again.', 'buddynext' ),
				),

				/*
				 * The REAL upload limits, resolved through the same filters the server
				 * enforces, so the wizard's pre-check cannot disagree with the endpoint
				 * it is standing in front of.
				 *
				 * The pre-check used to hardcode 1024x1024 — the server cap at the time
				 * it was written. When the server moved to a megapixel budget, onboarding
				 * kept refusing an ordinary phone photo (4032x3024) in the browser and
				 * never sent the request, so the server never got to accept it and
				 * `buddynext_upload_max_megapixels` could not be reached from the one
				 * surface that most needed it. A filter that cannot be reached from the
				 * surface that needs it is a broken filter.
				 *
				 * Passing the resolved values rather than repeating the rule means the
				 * next change to the limits moves both sides at once.
				 */
				'uploadLimits' => array(
					'maxMegapixels' => (float) apply_filters( 'buddynext_upload_max_megapixels', 50.0, 'avatar' ),
					'maxDimension'  => (int) apply_filters( 'buddynext_upload_max_dimension', 10000, 'avatar' ),
					// The byte cap had the identical problem one branch earlier in the
					// same function: hardcoded 4MB in JS, matching the server's DEFAULT
					// but unreachable by buddynext_upload_max_bytes. An owner who raised
					// it got a browser that still refused the file.
					'maxBytes'      => (int) apply_filters( 'buddynext_upload_max_bytes', 4 * 1024 * 1024, 'avatar' ),
				),
			)
		);
	}

	/**
	 * Notifications/store: read/dismiss toasts, space-invite accept/decline, and
	 * the mark-all-read failure path.
	 *
	 * @return void
	 */
	private function i18n_notifications(): void {
		wp_interactivity_state(
			'buddynext/notifications',
			array(
				'i18n' => array(
					'markAllReadFailed'    => __( 'Could not mark all as read.', 'buddynext' ),
					/* translators: %d: number of selected notifications. */
					'selectedCount'        => __( '%d selected', 'buddynext' ),
					'deleteSelectedTitle'  => __( 'Delete notifications', 'buddynext' ),
					/* translators: %d: number of selected notifications. */
					'deleteSelectedBody'   => __( '%d selected notifications will be deleted. This cannot be undone.', 'buddynext' ),
					'deleteSelectedOk'     => __( 'Delete', 'buddynext' ),
					/* translators: %d: number of notifications deleted. */
					'deleteSelectedDone'   => __( '%d notifications deleted.', 'buddynext' ),
					'deleteSelectedFailed' => __( 'Could not delete the notifications. Try again.', 'buddynext' ),
					'markReadFailed'       => __( 'Could not mark this notification as read.', 'buddynext' ),
					'dismissFailed'        => __( 'Could not dismiss. Try again.', 'buddynext' ),
					'inviteAccepted'       => __( 'Invitation accepted: you have joined the space.', 'buddynext' ),
					'inviteAcceptFailed'   => __( 'Could not accept the invitation.', 'buddynext' ),
					'inviteDeclined'       => __( 'Invitation declined.', 'buddynext' ),
					'inviteDeclineFailed'  => __( 'Could not decline the invitation.', 'buddynext' ),
					'networkError'         => __( 'Network error. Try again.', 'buddynext' ),

					/*
					 * The "N new" pill beside the page title. It is server-rendered from the
					 * same string in parts/notifications-hero.php and re-rendered by the
					 * store as the count changes, so both paths must read from one
					 * translation — without this key the JS could only ever write a bare
					 * number, and the word silently disappeared on hydration.
					 */
					/* translators: %s is the formatted number of unread notifications (e.g. "12" or "99+"). */
					'unreadBadge'          => __( '%s unread', 'buddynext' ),
					// Bulk decide on join requests. Read by notifications/store.js via
					// t() but never injected, so they always rendered English.
					'bulkDecideFailed'     => __( 'Could not update those requests.', 'buddynext' ),
					/* translators: 1: number handled, 2: number no longer pending. */
					'bulkDecidedPartial'   => __( '%1$d handled, %2$d no longer pending.', 'buddynext' ),
					/* translators: %d: number of members approved. */
					'bulkApproved'         => __( '%d members approved.', 'buddynext' ),
					/* translators: %d: number of requests declined. */
					'bulkDeclined'         => __( '%d requests declined.', 'buddynext' ),
				),
			)
		);
	}

	/**
	 * Notifications/prefs-store: notification preferences save bar + toasts.
	 *
	 * @return void
	 */
	private function i18n_notification_prefs(): void {
		wp_interactivity_state(
			'buddynext/notification-prefs',
			array(
				'i18n' => array(
					'justNow'              => __( 'Just now', 'buddynext' ),
					/* translators: %d: number of seconds */
					'secondsAgo'           => __( '%ds ago', 'buddynext' ),
					/* translators: %d: number of minutes */
					'minutesAgo'           => __( '%d min ago', 'buddynext' ),
					/* translators: %d: number of hours. */
					'hoursAgo'             => __( '%dh ago', 'buddynext' ),
					'statusSaving'         => __( 'Saving...', 'buddynext' ),
					'statusUnsavedChanges' => __( 'Unsaved changes', 'buddynext' ),
					/* translators: %s: relative time the prefs were last saved (e.g. "2 min ago") */
					'statusSaved'          => __( 'Saved %s', 'buddynext' ),
					'spacePrefSaved'       => __( 'Space preference saved.', 'buddynext' ),
					'spacePrefSaveFailed'  => __( 'Could not save space preference.', 'buddynext' ),
					'prefsSaveFailed'      => __( 'Could not save preferences.', 'buddynext' ),
					'prefsSaved'           => __( 'Preferences saved.', 'buddynext' ),
					// Global broadcast opt-out — Pro renders the control inside the
					// Channels card, this store drives it (actions.setBroadcastOptOut).
					'broadcastsOptedOut'   => __( 'You will no longer receive newsletters or announcements.', 'buddynext' ),
					'broadcastsOptedIn'    => __( 'You will receive newsletters and announcements again.', 'buddynext' ),
					'broadcastsFailed'     => __( 'Could not update your broadcast email preference.', 'buddynext' ),
					'partnerPrefSaved'     => __( 'Email preference saved.', 'buddynext' ),
					'partnerPrefFailed'    => __( 'Could not save your email preference.', 'buddynext' ),
				),
			)
		);
	}

	/**
	 * Search/store: saved-search composer messages (name-required, saved
	 * confirmation, Pro-required failure notice).
	 *
	 * @return void
	 */
	private function i18n_search(): void {
		wp_interactivity_state(
			'buddynext/search',
			array(
				'i18n' => array(
					'nameSearchFirst'       => __( 'Please name this search first.', 'buddynext' ),
					'searchSaved'           => __( 'Search saved.', 'buddynext' ),
					'searchSaveProRequired' => __( 'Saving searches is not available right now.', 'buddynext' ),
					'searchSaveFailed'      => __( 'Could not save this search. Try again.', 'buddynext' ),
					'searchDeleteFailed'    => __( 'Could not delete this saved search. Try again.', 'buddynext' ),
					'followFailed'          => __( 'Could not update this follow. Try again.', 'buddynext' ),
					/* translators: %s: the member's public handle. */
					'toastNowFollowing'     => __( 'Now following @%s', 'buddynext' ),
					/* translators: %s: the member's public handle. */
					'toastUnfollowed'       => __( 'Unfollowed @%s', 'buddynext' ),
					/* translators: %s: the member's public handle. */
					'toastRequestSent'      => __( 'Follow request sent to @%s', 'buddynext' ),
					/* translators: %s: the member's public handle. */
					'toastRequestCancelled' => __( 'Follow request to @%s cancelled', 'buddynext' ),
					'membershipFailed'      => __( 'Could not update your membership. Try again.', 'buddynext' ),
					'recentSearchesLabel'   => __( 'Recent searches', 'buddynext' ),
					'recentSearchesTitle'   => __( 'Recent:', 'buddynext' ),
					'clear'                 => __( 'Clear', 'buddynext' ),
					'suggestionsLabel'      => __( 'Search suggestions', 'buddynext' ),
				),
			)
		);
	}

	/**
	 * Hashtags/store: hashtag follow toggle feedback. The store registers under
	 * buddynext/feed for directives but reads its strings from this dedicated
	 * buddynext/hashtags namespace so its small dictionary stays separate.
	 *
	 * @return void
	 */
	private function i18n_hashtags(): void {
		wp_interactivity_state(
			'buddynext/hashtags',
			array(
				// Canonical compose target (see the feed store's `urls` note).
				'urls' => array(
					'activity' => \BuddyNext\Core\PageRouter::activity_url(),
				),
				'i18n' => array(
					'followUpdateFailed' => __( 'Could not update follow state. Try again.', 'buddynext' ),
					/* translators: %s: hashtag slug (without the leading #) */
					'unfollowedHashtag'  => __( 'Unfollowed #%s', 'buddynext' ),
					/* translators: %s: hashtag slug (without the leading #) */
					'followingHashtag'   => __( 'Following #%s', 'buddynext' ),
					'networkError'       => __( 'Network error. Try again.', 'buddynext' ),
				),
			)
		);
	}

	/**
	 * Space-members/store: per-card kebab menu plus the Remove-member and
	 * Change-role management actions.
	 *
	 * @return void
	 */
	private function i18n_space_members(): void {
		wp_interactivity_state(
			'buddynext/space-members',
			array(
				'i18n' => array(
					'removeMemberTitle'    => __( 'Remove this member?', 'buddynext' ),
					/* translators: %s: the member's name. */
					'removeNamedTitle'     => __( 'Remove %s from this space?', 'buddynext' ),
					/* translators: %s: the member's name. */
					'banNamedTitle'        => __( 'Ban %s from this space?', 'buddynext' ),
					'banReasonPlaceholder' => __( 'Reason (optional, kept in the moderation log)', 'buddynext' ),
					'banReasonLabel'       => __( 'Reason for the ban', 'buddynext' ),
					'removeMemberBody'     => __( 'They will lose access to this space immediately.', 'buddynext' ),
					'remove'               => __( 'Remove', 'buddynext' ),
					'removeMemberFailed'   => __( 'Could not remove member. Try again.', 'buddynext' ),
					'updateRoleFailed'     => __( 'Could not update role. Try again.', 'buddynext' ),
					'banMemberTitle'       => __( 'Ban this member?', 'buddynext' ),
					'banMemberBody'        => __( 'They will be removed and blocked from rejoining this space.', 'buddynext' ),
					'ban'                  => __( 'Ban', 'buddynext' ),
					'banMemberFailed'      => __( 'Could not ban member. Try again.', 'buddynext' ),
					'unbanMemberTitle'     => __( 'Unban this member?', 'buddynext' ),
					'unbanMemberBody'      => __( 'They will be able to request or join this space again.', 'buddynext' ),
					'unban'                => __( 'Unban', 'buddynext' ),
					'unbanMemberFailed'    => __( 'Could not unban member. Try again.', 'buddynext' ),
					'enterIdentifier'      => __( 'Enter a username or email address.', 'buddynext' ),
					'inviteSent'           => __( 'Invitation sent', 'buddynext' ),
					'inviteFailed'         => __( 'Could not send the invitation.', 'buddynext' ),
				),
			)
		);
	}

	/**
	 * Store: the space custom-fields panel save/validation toasts.
	 *
	 * @return void
	 */
	private function i18n_space_fields(): void {
		wp_interactivity_state(
			'buddynext/space-fields',
			array(
				'i18n' => array(
					'saved'      => __( 'Fields saved', 'buddynext' ),
					'saveFailed' => __( 'Could not save the fields. Try again.', 'buddynext' ),
				),
			)
		);
	}

	/**
	 * Auth/store: login/register tab labels + password-strength meter + the
	 * password show/hide toggle.
	 *
	 * @return void
	 */
	private function i18n_auth(): void {
		wp_interactivity_state(
			'buddynext/auth',
			array(
				'i18n' => array(
					'hide' => __( 'Hide', 'buddynext' ),
					'show' => __( 'Show', 'buddynext' ),
				),
			)
		);
	}

	/**
	 * Auth/login-store: login form — validation, sign-in path, 2FA code step,
	 * and email-code fallback toasts.
	 *
	 * @return void
	 */
	private function i18n_auth_login(): void {
		wp_interactivity_state(
			'buddynext/auth-login',
			array(
				'i18n' => array(
					/* translators: %s: masked email address the code was sent to */
					'codeSentTo'         => __( 'Code sent to %s', 'buddynext' ),
					'codeSentCheckEmail' => __( 'Code sent: check your email', 'buddynext' ),
					'enterEmailPassword' => __( 'Enter your email and password to sign in.', 'buddynext' ),
					'invalidCredentials' => __( 'That email, username or password is not right.', 'buddynext' ),
					'signedIn'           => __( 'Signed in.', 'buddynext' ),
					'genericError'       => __( 'Something went wrong. Try again.', 'buddynext' ),
					'twofaIncorrect'     => __( 'That code was not correct.', 'buddynext' ),
					'emailCodeSent'      => __( 'If your session is still valid, a code is on its way.', 'buddynext' ),
					'emailCodeFailed'    => __( 'Could not send the code. Try your authenticator app.', 'buddynext' ),
				),
			)
		);
	}

	/**
	 * Auth/signup-store: registration form — inline field validation, the
	 * password-strength labels, and create-account toasts.
	 *
	 * @return void
	 */
	private function i18n_auth_signup(): void {
		wp_interactivity_state(
			'buddynext/auth-signup',
			array(
				'i18n' => array(
					'strengthVeryWeak' => __( 'Very weak', 'buddynext' ),
					'strengthWeak'     => __( 'Weak', 'buddynext' ),
					'strengthFair'     => __( 'Fair', 'buddynext' ),
					'strengthGood'     => __( 'Good', 'buddynext' ),
					'strengthStrong'   => __( 'Strong', 'buddynext' ),
					'fillPassword'     => __( 'Please enter a password.', 'buddynext' ),
					'fillEmail'        => __( 'Please enter your email address.', 'buddynext' ),
					'invalidEmail'     => __( 'Please enter a valid email address.', 'buddynext' ),
					'agreeTerms'       => __( 'You must accept the Terms of Service to continue.', 'buddynext' ),
					'answerChallenge'  => __( 'Please answer the verification question.', 'buddynext' ),
					'createFailed'     => __( 'Could not create your account.', 'buddynext' ),
					'accountCreated'   => __( 'Account created. Welcome aboard!', 'buddynext' ),
					'genericError'     => __( 'Something went wrong. Try again.', 'buddynext' ),
					// Username validation + pending-approval notice. Read by
					// auth/signup-store.js via t() but never injected, so they always
					// rendered English.
					'fillUsername'     => __( 'Please choose a username.', 'buddynext' ),
					'awaitingApproval' => __( 'Your account is awaiting administrator approval.', 'buddynext' ),
				),
			)
		);
	}

	/**
	 * Auth/verify-store: email-verification resend toasts.
	 *
	 * @return void
	 */
	private function i18n_auth_verify(): void {
		wp_interactivity_state(
			'buddynext/auth-verify',
			array(
				'i18n' => array(
					'verificationSent' => __( 'Verification email sent. Check your inbox.', 'buddynext' ),
					'genericError'     => __( 'Something went wrong. Try again.', 'buddynext' ),
				),
			)
		);
	}

	/**
	 * Auth/reset-store: password-reset request + set-new-password screens.
	 *
	 * @return void
	 */
	private function i18n_auth_reset(): void {
		wp_interactivity_state(
			'buddynext/auth-reset',
			array(
				'i18n' => array(
					'enterEmailOrUsername'  => __( 'Please enter your email or username.', 'buddynext' ),
					'resetLinkSent'         => __( 'If an account matches, a reset link is on its way.', 'buddynext' ),
					'somethingWentWrong'    => __( 'Something went wrong. Try again.', 'buddynext' ),
					'chooseNewPassword'     => __( 'Please choose a new password.', 'buddynext' ),
					'couldNotResetPassword' => __( 'Could not reset your password.', 'buddynext' ),
					'passwordUpdated'       => __( 'Password updated. Please sign in.', 'buddynext' ),
				),
			)
		);
	}

	/**
	 * Enqueue a feature's registered style and Interactivity script module.
	 *
	 * Resolves the feature slug to the `bn-<slug>` style handle and the
	 * `@buddynext/<slug>` script module, enqueuing both by handle so WordPress
	 * resolves them at print time. Features that ship only a script module (and
	 * reuse another feature's stylesheet) have no registered style handle, so
	 * the style enqueue is a harmless no-op.
	 *
	 * @param string $feature Feature slug to enqueue assets for.
	 * @return void
	 */
	public function enqueue( string $feature ): void {
		$slug   = sanitize_key( $feature );
		$handle = 'bn-' . $slug;
		// Route assets are enqueued on template_redirect, before the styles are
		// registered on wp_enqueue_scripts, so we must enqueue by handle
		// unconditionally and let WordPress resolve it at print time. Features
		// that ship only an Interactivity module and reuse another feature's
		// stylesheet (e.g. space-members → bn-spaces) simply have no registered
		// bn-<slug> handle, so this enqueue is a harmless no-op for them.
		wp_enqueue_style( $handle );
		wp_enqueue_script_module( '@buddynext/' . $slug );

		// The feed module extends its comment rendering through the classic
		// wp.hooks filter registry (bnApplyFilters -> window.wp.hooks.applyFilters,
		// hooks buddynext.comment / buddynext.commentNode). It reads the GLOBAL, not
		// an ES import, so an Interactivity script-module dependency cannot pull it
		// in — the classic `wp-hooks` script has to be enqueued separately. Without
		// this the global is present only incidentally (admin bar / heartbeat for
		// logged-in users) and both filter hooks silently no-op on a clean install,
		// which is the "if it renders, it is real" rule failing: a documented
		// extension point that is not guaranteed to fire. Scoped to the feed slug so
		// no other surface pays for a script it does not use.
		if ( 'feed' === $slug ) {
			wp_enqueue_script( 'wp-hooks' );
		}
	}
}
