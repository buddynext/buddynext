<?php // phpcs:disable WordPress.Files.FileName.NotHyphenatedLowercase,WordPress.Files.FileName.InvalidClassFileName -- PSR-4 naming used throughout this plugin.
/**
 * BuddyNext front-end URL router — Hub + Endpoint model.
 *
 * Five configurable-slug hubs, each with sub-endpoints:
 *
 *   Activity hub  /activity/          → home feed
 *                 /activity/explore/  → explore
 *                 /activity/hashtag/{tag}/ → hashtag feed
 *                 /activity/search/   → search results
 *                 /activity/leaderboard/ → leaderboard
 *
 *   People hub    /members/           → member directory
 *                 /members/{slug}/    → profile view
 *                 /members/{slug}/edit/        → profile edit
 *                 /members/{slug}/connections/ → connections
 *
 *   Spaces hub    /spaces/            → spaces directory
 *                 /spaces/{slug}/     → space home
 *                 /spaces/{slug}/members/    → members list
 *                 /spaces/{slug}/settings/   → settings
 *                 /spaces/{slug}/moderation/ → moderation
 *                 /spaces/{slug}/admin/      → admin panel
 *
 *   Messages hub  /messages/          → conversation list
 *                 /messages/requests/ → message requests
 *                 /messages/{id}/     → conversation thread
 *
 *   Notifications hub /notifications/ → notifications
 *
 * Hub slugs are configurable via options and flush rewrite rules on change.
 *
 * @package BuddyNext\Core
 * @since   1.0.0
 */

declare( strict_types=1 );

namespace BuddyNext\Core;

use WP_Query;
use WP_User;

/**
 * Manages BuddyNext rewrite rules and URL builders for all five community hubs.
 */
class PageRouter {

	/**
	 * BuddyNext's own profile tabs that are a single page (no /page/N/ of their
	 * own). Articles is the one that pages; it is handled separately.
	 *
	 * @var string[]
	 */
	private const PROFILE_SINGLE_PAGE_TABS = array( 'posts', 'about', 'replies', 'media', 'files', 'likes', 'network', 'connections', 'followers', 'following', 'scheduled', 'pending', 'edit' );

	/**
	 * The hub render deferred to core's template stage: [ hub, template, context ].
	 *
	 * Populated by dispatch_hub_template() once every gate has passed. Consumed by
	 * the loader template returned from the `template_include` filter.
	 *
	 * @var array{0:string,1:string,2:array<string,mixed>}|null
	 */
	private ?array $pending_render = null;

	/**
	 * The instance holding a pending render, for the loader template to reach.
	 *
	 * The loader is a plain PHP file `include`d by core, so it has no reference to
	 * the router. It cannot construct one either: the pending render lives on the
	 * instance whose gates just ran.
	 *
	 * @var self|null
	 */
	private static ?self $rendering = null;

	// ── Boot ──────────────────────────────────────────────────────────────────

	/**
	 * Register WordPress hooks.
	 *
	 * @return void
	 */
	public function init(): void {
		add_action( 'init', array( $this, 'register_rewrites' ) );
		add_action( 'init', array( $this, 'maybe_flush_rewrites' ), 20 );
		add_action( 'pre_get_posts', array( $this, 'set_hub_vars' ) );

		// Flush rewrites whenever any hub slug changes (sourced from the registry).
		// Deferred to init:1 — the registry is populated on init:0 (see
		// Plugin::init(); moved off plugins_loaded so the descriptors' translated
		// titles don't trip WP 6.7's _load_textdomain_just_in_time notice). The
		// update_option_* hooks only ever fire on admin saves, long after init.
		add_action(
			'init',
			function (): void {
				foreach ( HubRegistry::instance()->all() as $bn_hub ) {
					add_action( 'update_option_' . $bn_hub->slug_option, array( $this, 'flush_on_slug_change' ) );
					add_action( 'add_option_' . $bn_hub->slug_option, array( $this, 'flush_on_slug_change' ) );
					// Remember the slug a hub is leaving so its old links 301 (see
					// redirect_renamed_hub()). The option write is the one place every
					// rename passes: Settings > Pages, the setup wizard, the installer,
					// WP-CLI. A first rename creates the option, so its old slug is the default.
					add_action(
						'update_option_' . $bn_hub->slug_option,
						static function ( $old_slug, $new_slug ) use ( $bn_hub ): void {
							self::remember_hub_slug( $bn_hub, (string) $old_slug, (string) $new_slug );
						},
						10,
						2
					);
					add_action(
						'add_option_' . $bn_hub->slug_option,
						static function ( $option, $new_slug ) use ( $bn_hub ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- add_option_{name} passes the name first.
							self::remember_hub_slug( $bn_hub, $bn_hub->default_slug, (string) $new_slug );
						},
						10,
						2
					);
				}
			},
			1
		);

		add_filter( 'request', array( $this, 'suppress_default_query' ) );
		add_filter( 'query_vars', array( $this, 'register_directory_query_vars' ) );
		add_filter( 'redirect_canonical', array( $this, 'keep_paged_query_without_page_route' ), 10, 2 );

		// Any theme's or plugin's Log in / Register / Lost password link reaches the
		// BuddyNext screens, with the page carried, instead of wp-login.php. Front
		// end only; wp-admin and wp-login.php itself keep core's own addresses.
		// Priority 30: themes that pointed these at BuddyNext themselves (BuddyX, at
		// 20) did it without the return page, and BuddyNext owns sign-in.
		add_filter( 'login_url', array( self::class, 'core_login_url' ), 30, 2 );
		add_filter( 'register_url', array( self::class, 'core_register_url' ), 30 );
		add_filter( 'lostpassword_url', array( self::class, 'core_lostpassword_url' ), 30 );

		// Make a mapped hub page answer is_page()/is_singular() BEFORE
		// template_redirect runs, so any code that keys on conditional tags at that
		// point sees the real page. The critical consumer is a membership/access
		// gate: "redirect non-members to the login page, exempt it via is_page()"
		// only works if is_page() is true on the login hub. dispatch_hub_template()
		// (template_redirect) is too late - a gate on the same hook, registered from
		// an mu-plugin, runs first - so this sits on `wp`, which fires once after the
		// query is resolved and before any template_redirect handler. Without it a
		// gate cannot recognise its own login target and redirects it to itself
		// forever: ERR_TOO_MANY_REDIRECTS (card 10317628894).
		add_action( 'wp', array( $this, 'align_hub_page_conditionals' ) );
		add_action( 'wp', array( $this, 'detach_front_page_from_subroute' ), 1 );

		add_action( 'template_redirect', array( $this, 'dispatch_hub_template' ) );
		// Before redirect_canonical (10), which would otherwise guess at a 404.
		add_action( 'template_redirect', array( $this, 'redirect_renamed_hub' ), 9 );

		// The theme's search results page links to the community results.
		add_action( 'loop_start', array( $this, 'community_search_note' ) );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_community_search_note_style' ) );
		add_filter( 'render_block_core/query-no-results', array( $this, 'prepend_community_search_note' ) );
		add_filter( 'render_block_core/query', array( $this, 'prepend_community_search_note_to_query' ), 10, 2 );
		add_action( 'get_template_part', array( $this, 'community_search_note_on_no_results' ), 10, 2 );

		// Hub pages render from a virtual WP_Post (ID 0), so core's admin-bar
		// "Edit Page" resolves to wp-admin/edit.php. Drop that node on hub routes.
		add_action( 'admin_bar_menu', array( $this, 'remove_hub_edit_node' ), 999 );
	}

	/**
	 * Whether the community results note was printed on this page.
	 *
	 * @var bool
	 */
	private static bool $search_note_printed = false;

	/**
	 * Auth URL filters currently running (buddynext_login_url and friends), so a
	 * nested call during one returns the plain address instead of looping.
	 *
	 * @var array<string,bool>
	 */
	private static array $resolving_auth_url = array();

	/**
	 * The "community results" link for the theme's own search results page.
	 *
	 * Members, spaces and posts live in BuddyNext's tables, so a core search
	 * cannot list them; this points the searcher at the community search for the
	 * same terms. Only on an unscoped front-end search (a WooCommerce product or
	 * other post-type search is about that catalogue), and only once per page.
	 *
	 * @return string The note markup, or '' when it does not apply.
	 */
	private function community_search_note_html(): string {
		$term = (string) get_search_query( false );
		// 'any' (set by themes/plugins on a plain search) is still unscoped.
		$post_type = get_query_var( 'post_type', '' );
		$scoped    = ! in_array( $post_type, array( '', 'any', array() ), true );
		if ( self::$search_note_printed || ! is_search() || is_admin() || '' === trim( $term ) || $scoped ) {
			return '';
		}
		self::$search_note_printed = true;
		return sprintf(
			'<div class="bn-community-search-note" role="note"><span>%1$s</span> <a href="%2$s">%3$s</a></div>',
			esc_html__( 'Looking for people, spaces or community posts?', 'buddynext' ),
			esc_url( self::search_url( $term ) ),
			/* translators: %s: the search terms. */
			sprintf( esc_html__( 'See community results for &#8220;%s&#8221;', 'buddynext' ), esc_html( $term ) )
		);
	}

	/**
	 * Style the community results note on the theme's search page.
	 *
	 * The note sits inside the theme's markup, so it takes the theme's font and
	 * colours and draws its frame from currentColor: right on any theme, light or
	 * dark, without BuddyNext's token sheet on a non-BuddyNext page.
	 *
	 * @return void
	 */
	public function enqueue_community_search_note_style(): void {
		if ( ! is_search() ) {
			return;
		}
		wp_register_style( 'buddynext-search-note', false, array(), BUDDYNEXT_VERSION );
		wp_enqueue_style( 'buddynext-search-note' );
		wp_add_inline_style(
			'buddynext-search-note',
			'.bn-community-search-note{box-sizing:border-box;display:flex;flex-wrap:wrap;align-items:baseline;gap:.25em .5em;margin:0 0 1.5em;padding:.75em 1em;'
			. 'border:1px solid color-mix(in srgb,currentColor 18%,transparent);border-radius:8px;'
			. 'background:color-mix(in srgb,currentColor 4%,transparent);font-size:.9375em;line-height:1.5}'
			. '.bn-community-search-note a{font-weight:600;text-decoration:underline;text-underline-offset:.2em}'
		);
	}

	/**
	 * Print the community results link at the top of the theme's results loop.
	 *
	 * @param \WP_Query $query The loop's query.
	 * @return void
	 */
	public function community_search_note( $query ): void {
		// A block theme renders its whole template to a string before printing
		// it, so an echo here would land above the header; the query block
		// carries the note there instead (prepend_community_search_note_to_query()).
		if ( wp_is_block_theme() ) {
			return;
		}
		if ( $query instanceof \WP_Query && $query->is_main_query() ) {
			echo $this->community_search_note_html(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in community_search_note_html().
		}
	}

	/**
	 * Print the community results link above a classic theme's "nothing found" part.
	 *
	 * With zero hits the loop never starts, so loop_start cannot carry the link;
	 * classic themes load a no-results part instead (`content-none` in Reign and
	 * the Twenty* line, `content/error` in BuddyX). A member searching a person's
	 * name lands here most often, so this is the case that matters.
	 *
	 * @param string      $slug Template part slug.
	 * @param string|null $name Template part name.
	 * @return void
	 */
	public function community_search_note_on_no_results( $slug, $name = null ): void {
		global $wp_query;
		if ( ! $wp_query instanceof \WP_Query || $wp_query->post_count > 0 ) {
			return;
		}
		if ( ! preg_match( '/(^|[-\/])(none|error|no-results)$/', (string) $slug . ( $name ? '-' . $name : '' ) ) ) {
			return;
		}
		echo $this->community_search_note_html(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in community_search_note_html().
	}

	/**
	 * Add the community results link inside a block theme's search results.
	 *
	 * Only the query block that inherits the main (search) query; any other
	 * query block on the page is left alone.
	 *
	 * @param string               $content Rendered block content.
	 * @param array<string, mixed> $block   Parsed block.
	 * @return string
	 */
	public function prepend_community_search_note_to_query( $content, $block = array() ): string {
		if ( empty( $block['attrs']['query']['inherit'] ) ) {
			return (string) $content;
		}
		// The query wrapper is usually full width; core's constrained layout
		// gives the note the theme's own content width and side padding.
		return $this->prepend_community_search_note( $content, 'has-global-padding is-layout-constrained' );
	}

	/**
	 * Add the community results link to a block theme's "no results" block.
	 *
	 * @param string $content Rendered block content.
	 * @param string $layout  Optional wrapper classes (core layout) for the note.
	 * @return string
	 */
	public function prepend_community_search_note( $content, string $layout = '' ): string {
		$content = (string) $content;
		// The no-results block runs this filter with empty content when there
		// ARE results; the note belongs to the query block then, not here.
		if ( '' === trim( $content ) ) {
			return $content;
		}
		$note = $this->community_search_note_html();
		if ( '' === $note ) {
			return $content;
		}
		if ( '' !== $layout ) {
			$note = '<div class="' . esc_attr( $layout ) . '">' . $note . '</div>';
		}
		// Inside the block's wrapper, so the note shares its content edges.
		$open = strpos( $content, '>' );
		return ( 0 === strpos( ltrim( $content ), '<div' ) && false !== $open )
			? substr_replace( $content, $note, $open + 1, 0 )
			: $note . $content;
	}

	/**
	 * Remove the admin-bar "Edit Page" node on BuddyNext hub routes.
	 *
	 * Hubs are not editable as a single post (the rendered WP_Post is virtual,
	 * ID 0), so the core edit link points at wp-admin/edit.php. Removing the node
	 * avoids a dead-end link for admins viewing a hub.
	 *
	 * @param \WP_Admin_Bar $wp_admin_bar The admin bar instance.
	 * @return void
	 */
	public function remove_hub_edit_node( \WP_Admin_Bar $wp_admin_bar ): void {
		if ( ! self::is_bn_route() ) {
			return;
		}
		$wp_admin_bar->remove_node( 'edit' );
	}

	/**
	 * Auto-flush rewrite rules when the rule set changes between deploys.
	 *
	 * The constant ROUTER_VERSION below is bumped whenever this file's
	 * rewrite rule registration changes. On a request after deploy the
	 * stored option mismatches the constant and we flush exactly once.
	 *
	 * @return void
	 */
	public function maybe_flush_rewrites(): void {
		$stored = (string) get_option( 'buddynext_router_version', '' );
		if ( self::ROUTER_VERSION === $stored ) {
			return;
		}
		flush_rewrite_rules( false );
		update_option( 'buddynext_router_version', self::ROUTER_VERSION, true );
	}

	/**
	 * Version sentinel for rewrite rule set. Bump when register_rewrites()
	 * emits a new rule so deploys auto-flush.
	 */
	private const ROUTER_VERSION = '2026-10-02-hub-page-n-feed';

	// ── Request filter ────────────────────────────────────────────────────────

	/**
	 * Suppress the default WP_Query for BuddyNext hub requests.
	 *
	 * No backing WordPress pages are needed. The hub route is handled
	 * entirely by dispatch_hub_template() at template_redirect. This
	 * method simply prevents WP from running a pointless slug-based
	 * query that would return a 404.
	 *
	 * @param array<string,mixed> $query_vars Parsed query vars from WP::parse_request().
	 * @return array<string,mixed>
	 */
	public function suppress_default_query( array $query_vars ): array {
		if ( ! isset( $query_vars['bn_hub'] ) ) {
			return $query_vars;
		}

		// Strip slug-based lookups so WP_Query does not try to resolve a
		// page by post_name (which would 404 since no backing page exists).
		unset( $query_vars['pagename'], $query_vars['name'], $query_vars['page'] );

		// Return an empty query — dispatch_hub_template() handles output.
		$query_vars['post__in'] = array( 0 );

		return $query_vars;
	}

	/**
	 * Let core's ?paged=N -> /page/N/ redirect happen only where a route answers it.
	 *
	 * Core's redirect_canonical() rewrites `?paged=N` into `/…/page/N/` on every URL.
	 * BuddyNext hubs answer that address only where a `/page/N/` rewrite rule
	 * exists (the directories, profile tabs, notifications, space tabs); anywhere
	 * else the redirect lands on a 404 or on the wrong view. So the redirect goes
	 * ahead only when the target matches one of BuddyNext's own page rules - the
	 * same first-match test WordPress applies - and otherwise `?paged=N` stays as
	 * it was. A hub that gains a page rule gets the pretty address automatically.
	 *
	 * @param string|false $redirect_url  Canonical URL core wants to send the visitor to.
	 * @param string       $requested_url URL that was requested.
	 * @return string|false
	 */
	public function keep_paged_query_without_page_route( $redirect_url, $requested_url ) {
		if ( ! is_string( $redirect_url ) || '' === (string) get_query_var( 'bn_hub', '' ) ) {
			return $redirect_url;
		}

		// Already a BuddyNext /page/N/ address: it is canonical as it is. Core
		// otherwise "corrects" some of them - it treats the space Feed tab's
		// `/feed/` segment as the RSS endpoint and drops it, landing page 2 of a
		// space search on the space's landing tab.
		if ( self::is_page_route( (string) wp_parse_url( (string) $requested_url, PHP_URL_PATH ) ) ) {
			return false;
		}

		$target = (string) wp_parse_url( $redirect_url, PHP_URL_PATH );
		if ( ! preg_match( '#/page/\d+/?$#', $target ) || false === strpos( (string) wp_parse_url( (string) $requested_url, PHP_URL_QUERY ), 'paged=' ) ) {
			return $redirect_url;
		}

		return self::is_page_route( $target ) ? $redirect_url : false;
	}

	/**
	 * Does this URL path resolve to one of BuddyNext's /page/N/ rewrite rules?
	 *
	 * Resolves the path against the live rule set with the same first-match
	 * rule WP::parse_request() uses, so it answers for any hub that registers a
	 * page rule, including ones added later or by an addon.
	 *
	 * @param string $path URL path (with or without the home path prefix).
	 * @return bool
	 */
	private static function is_page_route( string $path ): bool {
		if ( ! preg_match( '#/page/\d+/?$#', $path ) ) {
			return false;
		}
		$home = rtrim( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ), '/' );
		if ( '' !== $home && 0 === strpos( $path, $home ) ) {
			$path = (string) substr( $path, strlen( $home ) );
		}
		$path = ltrim( $path, '/' );
		foreach ( (array) $GLOBALS['wp_rewrite']->wp_rewrite_rules() as $regex => $query ) {
			if ( preg_match( '#' . $regex . '#', $path ) || preg_match( '#' . $regex . '#', urldecode( $path ) ) ) {
				return false !== strpos( (string) $query, 'bn_hub=' ) && false !== strpos( (string) $query, 'paged=' );
			}
		}
		return false;
	}

	// ── Template dispatcher ───────────────────────────────────────────────────

	/**
	 * Resolve the hub slug when a BuddyNext hub page is the static front page.
	 *
	 * Returns '' unless the request is the front page, the site shows a static
	 * page on front, and that page is one assigned to a BuddyNext hub via the
	 * buddynext_page_* options. Lets "/" render the assigned hub (Activity,
	 * Members, Spaces, …) instead of an empty page.
	 *
	 * @return string Hub slug (a bn_hub value), or '' when not applicable.
	 */
	private function hub_for_front_page(): string {
		if ( ! is_front_page() || 'page' !== (string) get_option( 'show_on_front' ) ) {
			return '';
		}
		$front_id = (int) get_option( 'page_on_front' );
		if ( $front_id <= 0 ) {
			return '';
		}

		// buddynext_page_* option → hub key, built from the registry so every
		// page-backed hub participates (the old hardcoded map omitted auth, so a
		// site with the Auth page set as the WP front page never resolved "/" to
		// login, and addon hubs were invisible here too).
		$map = array();
		foreach ( HubRegistry::instance()->all() as $bn_descriptor ) {
			if ( $bn_descriptor->backing_page ) {
				$map[ $bn_descriptor->page_option ] = $bn_descriptor->key;
			}
		}
		// Explore is a sub-route of the Activity hub with its own page option but no
		// registry descriptor of its own.
		$map['buddynext_page_explore'] = 'feed';

		foreach ( $map as $option => $slug ) {
			if ( (int) get_option( $option ) === $front_id ) {
				return $slug;
			}
		}

		return '';
	}

	/**
	 * Align conditional tags with a hub's mapped page, on `wp` (before
	 * template_redirect).
	 *
	 * A hub whose slug maps to a real page IS that page for is_page()/is_singular()
	 * purposes. The BuddyNext rewrite deliberately blanks pagename and sets
	 * post__in=[0] so the synthetic hub post renders, which leaves is_page() FALSE.
	 * dispatch_hub_template() restores the page identity, but only on
	 * template_redirect - after a membership gate on the same hook (loaded from an
	 * mu-plugin, so registered first) has already run its is_page() check and failed
	 * it. Doing it here, on `wp`, means the gate sees the login hub as its own login
	 * page and exempts it, instead of redirecting it to itself forever
	 * (ERR_TOO_MANY_REDIRECTS - card 10317628894). Only touches the query
	 * conditionals; the synthetic post still backs the render.
	 *
	 * @return void
	 */
	public function align_hub_page_conditionals(): void {
		if ( is_admin() ) {
			return;
		}

		$hub = (string) get_query_var( 'bn_hub', '' );
		if ( '' === $hub ) {
			// A hub page set as the static front page matches no rewrite rule, so
			// resolve it once here, on `wp`, ahead of every template_redirect gate
			// (MemberHold at 8, entitlement and onboarding gates). Dispatch used to
			// do it at priority 10, after those gates had already read an empty hub.
			$hub = $this->hub_for_front_page();
			if ( '' === $hub ) {
				return;
			}
			set_query_var( 'bn_hub', $hub );
		}

		$page_id = self::hub_page_id( $hub );
		if ( $page_id <= 0 ) {
			return;
		}

		$page = get_post( $page_id );
		if ( ! $page instanceof \WP_Post ) {
			return;
		}

		global $wp_query;
		$wp_query->queried_object    = $page;
		$wp_query->queried_object_id = $page_id;
		$wp_query->is_page           = true;
		$wp_query->is_singular       = true;
		$wp_query->is_home           = false;
		$wp_query->is_404            = false;

		// is_singular() with no $post makes `wp` consumers (Divi's dynamic assets at 999)
		// read ->ID on null. Back it with the mapped page until dispatch swaps in the
		// virtual post, which carries the same ID.
		if ( ! $wp_query->post instanceof \WP_Post ) {
			$GLOBALS['post'] = $page; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- see above.
			$wp_query->post  = $page;
		}
	}

	/**
	 * A front-page hub's deeper routes are not the front page.
	 *
	 * The align_hub_page_conditionals() method gives every route of a hub its
	 * mapped page as the queried object (themes read layout settings from it).
	 * When that page is the static front page, WordPress then answers
	 * is_front_page() true on
	 * /activity/leaderboard/, /me/account-status/ or /members/alice/ too: core
	 * 301s them to "/" (redirect_canonical), titles drop the site name, the body
	 * gets .home, and front-page-only theme/SEO output leaks onto every sub-route.
	 * For the rest of such a request page_on_front reads 0, so only the hub root
	 * is the front page while the queried object (and its layout meta) stays.
	 *
	 * @return void
	 */
	public function detach_front_page_from_subroute(): void {
		if ( $this->is_front_hub_subroute() ) {
			add_filter( 'pre_option_page_on_front', '__return_zero' );
		}
	}

	/**
	 * Whether this request is a route deeper than the root of the hub that is
	 * set as the static front page.
	 *
	 * @return bool
	 */
	private function is_front_hub_subroute(): bool {
		$hub = (string) get_query_var( 'bn_hub', '' );
		if ( '' === $hub || 'page' !== (string) get_option( 'show_on_front' ) ) {
			return false;
		}
		$page_id = self::hub_page_id( $hub );
		if ( $page_id <= 0 || (int) get_option( 'page_on_front' ) !== $page_id ) {
			return false;
		}
		$descriptor = HubRegistry::instance()->get( $hub );
		$root       = $descriptor instanceof HubDescriptor ? self::hub_slug( $descriptor->slug_option, $descriptor->default_slug ) : '';

		global $wp;
		$path = trim( (string) $wp->request, '/' );
		return '' !== $path && $path !== $root;
	}


	/**
	 * Resolve the BuddyNext hub for this request and queue it for rendering.
	 *
	 * Hooked on template_redirect — the stage for gates, redirects and head-meta
	 * that must precede wp_head(). It runs the legacy /search/ → /activity/search/
	 * redirect, the private-community and per-feature route guards, resolves the
	 * hub template + context, then DEFERS the render: it stores the pending hub
	 * and points core's `template_include` at templates/hub-loader.php, which
	 * calls render_pending(). The render therefore happens inside core's normal
	 * template stage — so template_include, wp_before_include_template and the
	 * output-buffer filters all fire — with the active theme's header and footer.
	 * This method never emits the document itself. See GH #137.
	 *
	 * @return void
	 */
	public function dispatch_hub_template(): void {
		// Legacy /search/ → canonical /activity/search/ (301), preserving ?q=.
		if ( '' !== (string) get_query_var( 'bn_legacy_search', '' ) ) {
			$q = isset( $_GET['q'] ) // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				? sanitize_text_field( wp_unslash( $_GET['q'] ) ) // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				: '';
			wp_safe_redirect( self::search_url( $q ), 301 );
			exit;
		}

		// Paged lists were ?bn_page=N before 1.2.4 (the spaces directory and a
		// member's Articles tab). Old links and bookmarks get a 301 to the /page/N/
		// address with their other query args kept: one rule for the legacy
		// param, so no list reads it silently while another redirects it.
		if ( isset( $_GET['bn_page'] ) // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			&& ( ( 'spaces' === (string) get_query_var( 'bn_hub', '' ) && '' === (string) get_query_var( 'bn_space_slug', '' ) )
				|| ( 'people' === (string) get_query_var( 'bn_hub', '' ) && 'articles' === (string) get_query_var( 'bn_profile_action', '' ) ) )
		) {
			$page = absint( $_GET['bn_page'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			wp_safe_redirect( self::page_url( remove_query_arg( 'bn_page' ), $page ), 301 );
			exit;
		}

		// Core search (?s=) belongs to WordPress and the theme: WooCommerce product
		// search, CPT directories and the blog all run through it, and BuddyNext's
		// own search cannot see wp_posts. So it is left alone; the theme's results
		// page carries a link to the community results instead (see
		// community_search_note()). An owner who wants the whole site search to be
		// the community search can opt back in.
		if ( is_search() && is_main_query()
			&& '' === (string) get_query_var( 'bn_hub', '' )
			/**
			 * Filters whether the core ?s= search redirects to BuddyNext's search.
			 *
			 * @since 1.2.1
			 * @since 1.2.4 Defaults to false: core search stays with WordPress.
			 *
			 * @param bool $route True to send every front-end ?s= search to /activity/search/.
			 */
			&& apply_filters( 'buddynext_route_core_search', false )
		) {
			wp_safe_redirect( self::search_url( get_search_query() ) );
			exit;
		}

		$hub = (string) get_query_var( 'bn_hub', '' );
		if ( '' === $hub ) {
			// When a BuddyNext hub page is set as the WordPress static front
			// page, the rewrite rules don't fire for "/", so bn_hub is never
			// populated and the hub would render blank. Detect that case and
			// resolve the hub from the assigned page so the homepage renders the
			// hub (e.g. Activity) instead of an empty page.
			$hub = $this->hub_for_front_page();
			if ( '' === $hub ) {
				return;
			}
			set_query_var( 'bn_hub', $hub );
		}

		// Private-community lockdown: when enabled, every hub requires login except
		// the auth hub (login / register / reset / verify). A logged-out visitor on
		// any other hub — feed, members, a single profile, spaces, notifications,
		// settings, search … — is sent to the auth page with a redirect_to back to
		// the page they wanted. This closes the routing gap where BuddyNext's own
		// pages bypassed membership plugins: they are simply unreachable when logged
		// out. The matching REST data gate lives in PrivateCommunity::gate_rest().
		/**
		 * Filters whether a hub stays reachable by guests on a private community.
		 *
		 * A guest must be able to reach a few hubs to join at all: the auth hub, and
		 * an add-on's sales page (Pro's membership pricing). Default: only auth.
		 *
		 * @since 1.2.4
		 *
		 * @param bool   $public Whether guests may open this hub.
		 * @param string $hub    Hub key (bn_hub).
		 */
		$bn_public_hub = (bool) apply_filters( 'buddynext_private_community_public_hub', 'auth' === $hub, $hub );
		if ( ! $bn_public_hub
			&& PrivateCommunity::is_enabled()
			&& ! PrivateCommunity::can_access()
		) {
			global $wp;
			$return = home_url( user_trailingslashit( (string) ( $wp->request ?? '' ) ) );
			wp_safe_redirect( self::login_url( $return ) );
			exit;
		}

		// Feature guard: a whole hub whose FeatureRegistry feature the admin has
		// disabled must not render — send visitors to the activity hub instead of
		// showing a hub the site turned off. The gated hubs declare their feature
		// on the descriptor (spaces => 'spaces', onboarding => 'onboarding', both
		// default-on), so this one guard replaces the former per-hub copies and
		// any add-on hub that sets `feature` is covered automatically. Sub-route
		// gates (hashtag, bookmarks, messages availability) stay specific below.
		$bn_hub_desc = HubRegistry::instance()->get( $hub );
		if ( $bn_hub_desc
			&& null !== $bn_hub_desc->feature
			&& function_exists( 'buddynext_service' )
			&& ! buddynext_service( 'features' )->is_enabled( $bn_hub_desc->feature )
		) {
			wp_safe_redirect( self::hub_url( 'buddynext_slug_activity', 'buddynext_page_activity' ) );
			exit;
		}

		// Hashtag guard: the hashtag feed (/activity/hashtag/{tag}/) belongs to
		// the toggleable Hashtags feature (FeatureRegistry 'hashtags',
		// default-on). When the owner turns it off, the per-tag feed must not
		// render — send visitors to the activity hub.
		if ( 'feed' === $hub
			&& 'hashtag' === (string) get_query_var( 'bn_activity_action', '' )
			&& function_exists( 'buddynext_service' )
			&& ! buddynext_service( 'features' )->is_enabled( 'hashtags' )
		) {
			wp_safe_redirect( self::hub_url( 'buddynext_slug_activity', 'buddynext_page_activity' ) );
			exit;
		}

		// Public-explore guard: the explore feed (/activity/explore/) is guest-
		// readable by default. When the site owner turns "Public explore feed"
		// off (buddynext_public_explore), explore becomes members-only — send
		// logged-out visitors to the auth page. Logged-in members are never
		// affected. Mirrors the FeedController::require_public_explore REST gate.
		if ( 'feed' === $hub
			&& 'explore' === (string) get_query_var( 'bn_activity_action', '' )
			&& ! is_user_logged_in()
			&& ! (bool) get_option( 'buddynext_public_explore', true )
		) {
			// Return to explore after login rather than a dead-end auth screen
			// (card 10281747733).
			global $wp;
			$bn_return = home_url( user_trailingslashit( (string) ( $wp->request ?? '' ) ) );
			wp_safe_redirect( self::login_url( $bn_return ) );
			exit;
		}

		/*
		 * Direct messaging unavailable: EXPLAIN, do not bounce.
		 *
		 * This used to redirect to the activity hub whenever DMs were off or the
		 * WPMediaVerse engine was absent. The visitor clicked Messages and landed
		 * on the feed with nothing said — and templates/messages/native.php has
		 * carried a purpose-built notice for exactly this state all along, with
		 * separate copy for administrators ("Direct messaging requires
		 * WPMediaVerse") and for members ("Messaging isn't available right now").
		 * The redirect fired first, so ALL of it was unreachable: the card
		 * reported the admin half, but neither branch could ever render.
		 *
		 * A silent redirect is the worst of the options. It looks like a broken
		 * link to the member and hides the cause from the one person who can fix
		 * it. The template already knows what to say to each of them.
		 *
		 * The nav is unaffected — the entry points already hide themselves through
		 * the same entry_enabled() gate, so nothing links here while it is off.
		 * This is only about what happens when someone arrives anyway: a bookmark,
		 * a shared link, or the page-list fallback on a site with no menu.
		 */

		// Bookmarks guard: the personal Bookmarks list (feed hub, bn_feed_section
		// 'bookmarks') is the toggleable Bookmarks feature (FeatureRegistry
		// 'bookmarks', default-on). When the owner turns it off, the list must not
		// render — send visitors to the activity hub, mirroring the guards above.
		if ( 'feed' === $hub
			&& 'bookmarks' === (string) get_query_var( 'bn_feed_section', '' )
			&& function_exists( 'buddynext_service' )
			&& ! buddynext_service( 'features' )->is_enabled( 'bookmarks' )
		) {
			wp_safe_redirect( self::hub_url( 'buddynext_slug_activity', 'buddynext_page_activity' ) );
			exit;
		}

		$template = $this->resolve_hub_template( $hub );
		if ( null === $template ) {
			return;
		}

		$context = $this->build_hub_context( $hub );

		$bn_redirect = self::pre_output_redirect( $template );
		if ( '' !== $bn_redirect ) {
			wp_safe_redirect( $bn_redirect );
			exit;
		}

		// Auth hub: redirect logged-in users away from login + signup
		// surfaces. Verify-email stays accessible because a logged-in but
		// unverified user must still see the "check your inbox" state, and
		// connect-app because its approve screen exists FOR the signed-in
		// member — bouncing them to the feed would make the app bridge
		// unreachable for exactly the people who can complete it.
		if ( 'auth' === $hub && is_user_logged_in() ) {
			$auth_action = (string) get_query_var( 'bn_auth_action', '' );
			if ( ! in_array( $auth_action, array( 'verify', 'connect-app' ), true ) ) {
				// Loop guard. A membership/access gate can redirect a logged-in
				// non-member TO the login page and then reject the activity feed we
				// bounce them to, sending them straight back - an infinite auth <->
				// feed ping-pong that locks the user out (card 10317628894, Loop B).
				// We cannot see the gate, so we detect our OWN repeated bounce: after
				// bouncing once we drop a short-lived per-user marker; if the same
				// user returns to the auth hub while it is still set, we stop bouncing
				// and let the auth hub render, breaking the loop. A normal signed-in
				// visitor is bounced exactly once, as before. Filterable so a site can
				// disable the bounce outright.
				// ponytail: 15s transient loop-breaker; good enough because the loop
				// resolves within one round-trip. A gate that bounces slower than 15s
				// is not a loop a human would hit.
				$bn_uid        = get_current_user_id();
				$bn_bounce_key = 'bn_auth_bounce_' . $bn_uid;
				$bn_looping    = false !== get_transient( $bn_bounce_key );

				/**
				 * Filter whether a signed-in visitor is redirected off the auth hub.
				 *
				 * Default true on the first visit, false once a bounce loop is
				 * detected. Return false to keep signed-in users on the login/signup
				 * surface (e.g. a site whose membership gate renders an upgrade
				 * prompt there).
				 *
				 * @since 1.2.1
				 *
				 * @param bool $redirect Whether to redirect to the activity feed.
				 * @param int  $user_id  The signed-in user.
				 */
				$bn_should_bounce = (bool) apply_filters( 'buddynext_redirect_logged_in_from_auth', ! $bn_looping, $bn_uid );

				if ( $bn_should_bounce ) {
					set_transient( $bn_bounce_key, 1, 15 );
					// Where the link was going, by the same rule as a fresh login (a stale or emailed "Log in" link).
					$bn_link_to = isset( $_GET['redirect_to'] ) ? sanitize_url( wp_unslash( $_GET['redirect_to'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only redirect target, validated by safe_destination().
					wp_safe_redirect( \BuddyNext\Auth\AuthController::safe_destination( $bn_link_to, $bn_uid ) );
					exit;
				}

				// Loop detected: fall through and let the auth hub render. The marker
				// is left to expire on its own, so every hit inside the window
				// resolves to a rendered page instead of re-arming the bounce and
				// re-entering the loop.
			}
		}

		// Connect-app for a LOGGED-OUT visitor: send them through this site's
		// own sign-in (password, social, 2FA — whatever the site runs) with the
		// full bridge URL as the destination, so approving lands them straight
		// back here. When the app asked for a specific ready provider, skip the
		// chooser and start that provider's OAuth flow directly.
		if ( 'auth' === $hub
			&& 'connect-app' === (string) get_query_var( 'bn_auth_action', '' )
			&& ! is_user_logged_in()
		) {
			nocache_headers();

			// Read-only routing params; the one-time bridge token gates the
			// actual mint, not this hop.
			$bridge_query = array();
			foreach ( array( 'app_name', 'app_id', 'scheme', 'state', 'provider' ) as $bn_param ) {
				if ( isset( $_GET[ $bn_param ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
					$bridge_query[ $bn_param ] = sanitize_text_field( wp_unslash( (string) $_GET[ $bn_param ] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				}
			}
			$bn_provider = (string) ( $bridge_query['provider'] ?? '' );
			unset( $bridge_query['provider'] );

			$bridge_url = add_query_arg( array_map( 'rawurlencode', $bridge_query ), \BuddyNext\App\AppConnectService::connect_url() );

			$ready_ids = array_column( \BuddyNext\Auth\SocialLogin::ready_providers(), 'id' );
			if ( '' !== $bn_provider && in_array( $bn_provider, $ready_ids, true ) ) {
				wp_safe_redirect( add_query_arg( 'redirect_to', rawurlencode( $bridge_url ), home_url( '/oauth/' . rawurlencode( $bn_provider ) . '/' ) ) ); // bn-route-ok: plugin-registered fixed /oauth/ rewrite.
				exit;
			}

			wp_safe_redirect( add_query_arg( 'redirect_to', rawurlencode( $bridge_url ), self::auth_url() ) );
			exit;
		}

		// Auth hub /signup/: bounce to /login/?registration=disabled when WP
		// registration is closed. The login template already handles the
		// query param with a friendly notice. Doing this here keeps the
		// redirect before wp_head so no PHP warnings surface.
		if ( 'auth' === $hub
			&& 'signup' === (string) get_query_var( 'bn_auth_action', '' )
			&& ! (bool) get_option( 'users_can_register' )
		) {
			wp_safe_redirect( add_query_arg( 'registration', 'disabled', self::auth_url() ) );
			exit;
		}

		// Login-required hubs: redirect logged-out visitors to /auth/login/
		// BEFORE any output starts. Previously each template handled this
		// itself, but a template runs after wp_head() has emitted CSS, so
		// the late wp_safe_redirect() produced "headers already sent"
		// warnings. Doing it here keeps the redirect clean and routes every
		// gated surface to BN's auth page (not WP's wp-login.php).
		if ( ! is_user_logged_in() ) {
			$feed_section          = (string) get_query_var( 'bn_feed_section', '' );
			$activity_action       = (string) get_query_var( 'bn_activity_action', '' );
			$guarded_feed_sections = array( '', 'home', 'bookmarks', 'saved', 'account-status' );

			// The explore feed shares the 'feed' hub with an empty feed_section,
			// so it would otherwise be swept up by the guarded-section check
			// below. Its guest access is governed solely by the public-explore
			// guard above (buddynext_public_explore) — exempt it here so that,
			// when explore is public, guests actually reach it.
			$is_explore = ( 'feed' === $hub && 'explore' === $activity_action );

			// A feed-hub sub-route that NAMES an activity action — hashtag, search,
			// leaderboard, explore — is its own public surface, not the member's
			// personalised home feed. Only the bare feed is guarded below.
			//
			// Both guards used to key on $feed_section being empty, which every one
			// of those sub-routes also satisfies (they set bn_activity_action, never
			// bn_feed_section). So a guest was swept off ALL of them: hashtag and
			// search and leaderboard 302'd to Explore when public-explore was on, and
			// to /login/ when it was off — unreachable either way. Hashtag pages are
			// meant to be a public share surface, every #tag in every post links to
			// one for guests too, and /search/'s own REST routes are registered with
			// permission_callback => __return_true.
			//
			// Testing the ACTION rather than adding a per-route carve-out is the
			// point: $is_explore was a one-item allowlist, so each new sub-route
			// inherited the bug by default. Bookmarks / saved / account-status set a
			// feed_section and no action, so they stay guarded exactly as before.
			$is_home_feed = ( 'feed' === $hub && '' === $activity_action );

			// Honour the per-tab "Login required" option from Settings → Navigation
			// (buddynext_nav_overrides, main scope, keyed by hub slug). Hiding the
			// nav link alone never stopped a guest visiting the hub URL directly, so
			// the option appeared to do nothing for hubs like Spaces — enforce it at
			// the route. Explore keeps its own public-explore gate above, so it is
			// exempt here even if the Feed tab is marked login-required.
			$nav_overrides = (array) get_option( 'buddynext_nav_overrides', array() );
			// Explore is a sub-route of the feed hub with its own Navigation row, so it is
			// judged by that row, not by the Feed's.
			$nav_key      = $is_explore ? 'explore' : $hub;
			$hub_override = isset( $nav_overrides[ $nav_key ] ) ? (array) $nav_overrides[ $nav_key ] : array();
			// A section limited to members, admins or a capability also sends a guest to
			// log in first (a member who then lacks access sees the page below).
			$override_login = ! empty( $hub_override['login_required'] ) || 'all' !== (string) ( $hub_override['visibility'] ?? 'all' );

			// Public explore landing: when "Public explore feed" is on and the Feed
			// tab is not explicitly login-required, a guest hitting the personalised
			// base feed (/activity/ or its Home view) should land on the public
			// explore feed rather than the login wall — that is the whole point of
			// the setting. Personal sections (bookmarks/saved) still require login.
			if ( $is_home_feed
				&& in_array( $feed_section, array( '', 'home' ), true )
				&& ! $override_login
				&& (bool) get_option( 'buddynext_public_explore', true )
			) {
				if ( is_front_page() ) {
					// The feed hub IS the site's front page (Settings > Reading).
					// Redirecting a guest off "/" would make the canonical home
					// URL effectively /activity/explore/ — every logged-out
					// visitor and crawler 302'd off the root, with the SEO and
					// social-preview consequences the owner never opted into,
					// and an owner testing while logged in would never see it.
					// Render the explore view IN PLACE instead: the guest still
					// gets public content (the point of the setting) and the
					// homepage stays the homepage. /activity/ itself keeps the
					// redirect below, exactly as before.
					set_query_var( 'bn_activity_action', 'explore' );
					$is_home_feed = false; // Now the public explore surface, not the guarded home feed.
				} else {
					wp_safe_redirect( self::explore_url() );
					exit;
				}
			}

			$needs_login =
				$override_login
				|| in_array( $hub, array( 'messages', 'notifications', 'onboarding', 'settings' ), true )
				|| ( $is_home_feed && in_array( $feed_section, $guarded_feed_sections, true ) );

			if ( $needs_login ) {
				// Carry the requested page as redirect_to so login lands the guest back
				// where they were headed — not on a dead-end auth screen. Fixes every
				// guest link caught by this gate at once (a member-card avatar/name link
				// to a profile on a login-required People hub, say), rather than each
				// template having to append redirect_to itself (card 10281747733). Same
				// capture the private-community gate above uses.
				global $wp;
				$bn_return = home_url( user_trailingslashit( (string) ( $wp->request ?? '' ) ) );
				wp_safe_redirect( self::login_url( $bn_return ) );
				exit;
			}
		}

		// Onboarding hub: skip the wizard when the user has already finished
		// it. The `?redo=1` query keeps the back-door so admins can re-run
		// the wizard on their own account. Mirrors the gate above so the
		// redirect runs before any template output.
		if ( 'onboarding' === $hub && is_user_logged_in() ) {
			$redo = isset( $_GET['redo'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			if ( ! $redo && (bool) get_user_meta( get_current_user_id(), 'bn_onboarding_complete', true ) ) {
				wp_safe_redirect( self::activity_url() );
				exit;
			}
			// The member is starting the wizard: make sure their reminder nudges exist (once).
			( new \BuddyNext\Onboarding\OnboardingListener() )->ensure_nudges( get_current_user_id() );
		}

		// ── No-cache: token-bearing pages ─────────────────────────────────
		// The auth hub (login / signup / reset / verify) is server-rendered for
		// anonymous visitors and embeds per-request security tokens: the wp_rest
		// nonce and, on signup, the RegistrationGuard time-trap token plus the
		// human-check challenge token (both minted at render time). A full-page
		// cache (WP Rocket, Varnish, Cloudflare) would serve every anonymous
		// visitor the same copy with a FROZEN token timestamp; once that copy is
		// older than the token TTL, every sign-up posted from it is scored as
		// automated and rejected — a site-wide registration outage. Mark the whole
		// hub uncacheable before any output: the general rule for any
		// nonce/token-bearing form page, not just signup.
		//
		// The same holds for EVERY hub a member is logged in on: their feed,
		// inbox, notifications, profile and onboarding step are rendered for them
		// and carry their nonce. A page cache that also caches logged-in visitors
		// (LiteSpeed private cache, WP Super Cache for known users) served the
		// onboarding wizard's reload from cache, so Next after Interests bounced
		// back to step 1 (card 10344282503). Guest views of public hubs stay
		// cacheable, which is where a page cache earns its keep. Proven against
		// WP Super Cache, W3 Total Cache, WP Rocket and LiteSpeed Cache (all
		// honour DONOTCACHEPAGE alone) by docker/cache-test/check.sh.
		if ( 'auth' === $hub || is_user_logged_in() ) {
			if ( ! defined( 'DONOTCACHEPAGE' ) ) {
				define( 'DONOTCACHEPAGE', true ); // Honoured by WP Rocket, W3TC, WP Super Cache, LiteSpeed, Batcache.
			}
			nocache_headers(); // Cache-Control: no-store … — reverse proxies (Varnish, Cloudflare) and browsers.
		}

		// Every route of a hub reports its mapped page as the queried object (see
		// align_hub_page_conditionals()), so /activity/explore/ or /members/alice/
		// never equals get_permalink() of that page. WP Rocket reads that mismatch
		// as a junk URL and neither caches nor optimises the page, so guests never
		// got a cached profile, post or sub-route. These are BuddyNext's own
		// routes, valid by construction: skip the check for this request only.
		// DONOTCACHEPAGE above still keeps member pages out of the cache.
		add_filter( 'rocket_disable_url_validation', '__return_true' );

		// The owner handed the leaderboard to Jetonomy: send the BuddyNext route
		// to Jetonomy's board rather than showing a second ranking.
		if ( 'feed' === $hub && 'leaderboard' === (string) get_query_var( 'bn_activity_action', '' ) ) {
			$jetonomy_board = \BuddyNext\Bridges\GamificationBridge::deferred_leaderboard_url();
			if ( '' !== $jetonomy_board ) {
				wp_safe_redirect( $jetonomy_board, 302 );
				exit;
			}
		}

		// ── Space visibility gate ─────────────────────────────────────────
		// A hidden (secret) space must answer with a REAL 404 status header, not a
		// 200 carrying a not-found body. The gate used to live inside
		// templates/spaces/home.php, which runs AFTER get_header() has flushed the
		// document — so its status_header( 404 ) came too late and every secret
		// space URL replied "200 OK". Enforcing it here, before any output, is the
		// only place the header can still be set. The decision itself comes from
		// the canonical resolver, so this route and the REST contract agree.
		if ( 'spaces' === $hub && ! empty( $context['space_id'] ) ) {
			$bn_gate_space = ( new \BuddyNext\Spaces\SpaceService() )->get( (int) $context['space_id'] );
			if ( ! \BuddyNext\Spaces\SpaceVisibility::can_view_space( $bn_gate_space, get_current_user_id() ) ) {
				// A link-bearing URL to a space the viewer still cannot see means the
				// invite link is invalid, expired, reset, or used up (a valid one is
				// unlocked by SpaceInviteLinkService::prime_from_request before this
				// gate). For a PRIVATE space — whose name is already public in the
				// directory and search — answer with a 200 "no longer valid" page
				// rather than a dead-end 404, so someone the owner meant to let in can
				// ask for a fresh link.
				//
				// A SECRET space is different: its whole model is non-discoverability,
				// so an invalid token must behave exactly like no token — a 404 — or
				// appending any ?invite=x to the URL turns a 404 into a 200 and
				// confirms the secret slug is a real space (an existence oracle, and
				// the head meta then named it). A valid token unlocks a secret space
				// before this gate, so only a genuine invite ever reveals it.
				// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Public shareable invite link (GET navigation), not a state change.
				$bn_has_invite = '' !== ( isset( $_GET['invite'] ) ? sanitize_text_field( wp_unslash( $_GET['invite'] ) ) : '' );
				$bn_is_secret  = is_array( $bn_gate_space )
					&& \BuddyNext\Spaces\SpaceService::TYPE_SECRET === (string) ( $bn_gate_space['type'] ?? '' );
				if ( $bn_has_invite && ! $bn_is_secret ) {
					$template = 'spaces/invite-invalid.php';
				} else {
					$this->send_404();
					return;
				}
			}
		}

		// ── Space existence gate ──────────────────────────────────────────
		// A slug that resolves to NO space must also answer here, for the same
		// before-any-output reason as the two gates around it. Without this the
		// request fell through to the template, whose wp_die( 'Space not
		// found.' ) guard replies with wp_die's default status — HTTP 500 — so
		// every stale or mistyped space URL read as a server failure to
		// monitoring, crawlers, and anyone reading the status line.
		// space_id is 0 only when a slug was supplied and matched nothing; the
		// bare /spaces/ directory sets no slug and never reaches this branch.
		if ( 'spaces' === $hub
			&& '' !== (string) ( $context['space_slug'] ?? '' )
			&& empty( $context['space_id'] ) ) {
			$this->send_404();
			return;
		}

		// ── Member existence gate ─────────────────────────────────────────
		// /members/{slug}/ for a slug that resolves to nobody answered "200 OK"
		// with an empty shell — the theme chrome and the nav, and no content at
		// all. A blank 200 is the worst of both outcomes: the visitor gets no
		// explanation, and search engines index the empty page as real.
		//
		// It has to be decided HERE for the same reason the space gate above does:
		// the virtual-page setup immediately below sets is_404 = false, so any
		// later attempt to 404 produces a soft "200 with a not-found body".
		//
		// user_id is 0 only when a slug was supplied and resolve_user() matched
		// nothing — the bare /members/ directory sets no slug and never reaches
		// this branch.
		if ( 'people' === $hub
			&& '' !== (string) get_query_var( 'bn_user_slug', '' )
			&& empty( $context['user_id'] ) ) {
			$this->send_404();
			return;
		}

		// A member hidden from this viewer (a block either way, a hide-posts
		// suspension or a shadow ban) is not found, the same answer as no member at
		// all. The member themself and site staff still open it.
		if ( 'people' === $hub && ! empty( $context['user_id'] )
			&& buddynext_service( 'privacy' )->is_hidden_from( (int) $context['user_id'], get_current_user_id() ) ) {
			$this->send_404();
			return;
		}

		// ── Unknown tab gate ──────────────────────────────────────────────
		// /members/lena/zzzz/ and /spaces/x/zzzz/ showed the profile or the Space with a 200: the
		// first unknown path level was read as "open the default tab". A made-up tab, and a real one
		// this viewer cannot see, now answer 404 like any other dead link. Decided here, before any
		// output, for the same reason as the gates around it.
		if ( $this->is_unknown_tab( $hub, $context ) ) {
			$this->send_404();
			return;
		}

		// ── Community Admin gate ──────────────────────────────────────────
		// Whoever may review the moderation queue (Roles tab row; community
		// moderators by default) and administrators. This is the same
		// check the panel template uses at templates/community-admin.php:23, so
		// route, nav visibility and template gate never drift: buddynext_can()
		// already treats manage_options as an allow (PermissionService::can()),
		// and also honours per-user ability grants and the buddynext_user_can
		// filter — things a bare RoleService::is_moderator() call would miss.
		// A logged-out user resolves to false and gets a clean 404, not a fatal.
		if ( 'community_admin' === $hub
			&& ! buddynext_can( get_current_user_id(), 'buddynext-moderation/review-queue' ) ) {
			$this->send_404();
			return;
		}

		// ── Navigation visibility gate ────────────────────────────────────
		// Settings → Navigation "Visibility" (Admins only / Logged-in / capability)
		// used to hide the link and nothing else, so the page stayed open by URL.
		// Guests were already sent to log in above; a signed-in viewer who lacks
		// access gets an explained page, not a bounce or a bare 404.
		$bn_not_available = false;
		if ( is_user_logged_in()
			&& ( new \BuddyNext\Nav\NavOverrides() )->denies_hub( 'feed' === $hub && 'explore' === (string) get_query_var( 'bn_activity_action', '' ) ? 'explore' : $hub )
		) {
			$bn_not_available = true;
			nocache_headers();
			add_filter( 'wp_robots', 'wp_robots_no_robots' );
			$template = 'parts/not-available.php';
		}

		// ── Past-the-end gate ─────────────────────────────────────────────
		// /members/page/999/ answered 200 with an empty grid: a soft 404 for
		// crawlers, and old /page/N/ links indexed from the 1.2.2 redirects reach
		// it. WordPress answers 404 for a page past the end of an archive
		// (/blog/page/999/), so the directories do too. Decided here for the same
		// before-output reason as the gates above.
		// The status is 404 (crawlers drop the dead URL), but a person who followed
		// an old link gets BuddyNext's own page in the community layout with a way
		// back to page 1 of that list, not the theme's generic 404.
		$bn_past_last_page = $this->is_past_last_page( $hub, $context );
		if ( $bn_past_last_page ) {
			status_header( 404 );
			nocache_headers();
			add_filter( 'wp_robots', 'wp_robots_no_robots' );
			remove_action( 'wp_head', 'rel_canonical' );
			$template = 'parts/past-last-page.php';
		}

		// ── Virtual page setup ────────────────────────────────────────────
		// No backing WordPress pages exist. Tell WP this is a real page so
		// it sends 200, generates correct <title>, and themes render their
		// full-width layout. Same technique BuddyPress uses for component
		// pages without cluttering the site owner's Pages list.
		global $wp_query;
		$wp_query->is_404  = false;
		$wp_query->is_page = true;
		// Present every hub page as a singular page, on page 1 AND when paginated
		// (?paged=2). Without this, paged>1 flips the underlying query to
		// non-home/non-singular, so themes (e.g. Reign) fall through to their
		// generic page-header branch and render a sub-header on page 2 only —
		// the inconsistency QA saw on the members directory. is_home /
		// is_front_page are intentionally left untouched so a hub set as the
		// static front page still resolves correctly.
		$wp_query->is_singular = true;
		$wp_query->is_archive  = false;
		$wp_query->is_paged    = false;

		/*
		 * A hub is a page, so it is NOT the blog home — unless the owner really
		 * did set it as the static front page.
		 *
		 * These two flags used to be left set. On a default install
		 * (show_on_front = posts) the main query for a URL that matches no post
		 * falls through to the blog index, so is_home stayed true, and
		 * is_front_page() is true whenever is_home() is on a posts-front-page
		 * site. The result was a query that claimed to be BOTH a singular page
		 * and the blog home, and every consumer that asks WordPress "what page
		 * is this?" believed the second answer: SEO plugins computed HOMEPAGE
		 * title, canonical and og:url for every community URL (two conflicting
		 * canonicals on a single post, the wrong one first), and core built a
		 * front-page-shaped document title with no site name in it.
		 *
		 * hub_for_front_page() already knows when a hub genuinely is the front
		 * page; that case keeps both flags so it still resolves correctly. It
		 * must be read BEFORE the flags are cleared — it calls is_front_page()
		 * itself, so clearing first would always answer ''.
		 */
		$front_hub = $this->hub_for_front_page();
		if ( '' === $front_hub || $front_hub !== $hub ) {
			$wp_query->is_home       = false;
			$wp_query->is_front_page = false;
		}

		// Because we present the hub as singular (is_singular = true), the theme's
		// header runs WP's singular code path — body_class() reads $post->ID /
		// post_type / post_parent off the global $post. On these virtual routes
		// there is no backing post, so without a stub the global $post is null and
		// WP emits "Attempt to read property ... on null" warnings from
		// post-template.php on every hub page. Prime a lightweight virtual WP_Post
		// (and point the query's queried object at it) so every singular-path
		// consumer has a valid object to read. Mirrors how BuddyPress stubs a
		// dummy post for its component pages.
		$virtual_post = new \WP_Post(
			(object) array(
				'ID'             => 0,
				'post_author'    => 0,
				'post_title'     => '',
				'post_name'      => $hub,
				'post_type'      => 'page',
				'post_status'    => 'publish',
				'post_parent'    => 0,
				'comment_status' => 'closed',
				'ping_status'    => 'closed',
				'filter'         => 'raw',
			)
		);
		// A BuddyNext hub page has no real WP post, but theme template tags and
		// the_post()-style helpers read $GLOBALS['post']. Assigning the virtual
		// post here is the documented way to make a synthetic page render; it is
		// intentional, not an accidental global mutation.

		/*
		 * Point the query at the hub's MAPPED page when the owner has one.
		 *
		 * With queried_object_id left at 0 an SEO plugin has no page to read, so
		 * a title the owner typed into Yoast on the mapped Members page could
		 * never be found — BuddyNext stepping back from the title (above) would
		 * then leave them with the bare site name, which is worse than the
		 * problem it fixed. Naming the real page lets the plugin resolve that
		 * page's own settings, which is exactly what the customer asked for
		 * (Zoho #41057, Basecamp 10173643793).
		 *
		 * The virtual post still backs the render — themes read $GLOBALS['post']
		 * for body classes and template tags — so only the IDENTITY changes, and
		 * only when a mapped page actually exists.
		 */
		$bn_hub_page_id = self::hub_page_id( $hub );
		if ( $bn_hub_page_id > 0 ) {
			$virtual_post->ID = $bn_hub_page_id;
		}

		$GLOBALS['post']             = $virtual_post; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- intentional virtual post for synthetic hub page rendering.
		$wp_query->post              = $virtual_post;
		$wp_query->posts             = array( $virtual_post );
		$wp_query->queried_object    = $bn_hub_page_id > 0 ? get_post( $bn_hub_page_id ) : $virtual_post;
		$wp_query->queried_object_id = $bn_hub_page_id;
		$wp_query->post_count        = 1;
		$wp_query->found_posts       = 1;

		// A page past the end of its list keeps the 404 set above.
		status_header( $bn_past_last_page ? 404 : ( $bn_not_available ? 403 : 200 ) );

		// Set the document <title> via the standard wp_title parts filter.
		$hub_titles = array(
			'feed'            => __( 'Activity Feed', 'buddynext' ),
			'post'            => __( 'Post', 'buddynext' ),
			'people'          => __( 'Members', 'buddynext' ),
			'spaces'          => __( 'Spaces', 'buddynext' ),
			'messages'        => __( 'Messages', 'buddynext' ),
			'notifications'   => __( 'Notifications', 'buddynext' ),
			'auth'            => __( 'Login', 'buddynext' ),
			'onboarding'      => __( 'Get Started', 'buddynext' ),
			'community_admin' => __( 'Community Admin', 'buddynext' ),
		);

		$hub_title = $hub_titles[ $hub ] ?? ucfirst( $hub );

		// Auth hub has three actions (login / signup / verify) — give each
		// its own document title so the browser tab and SEO bot see the
		// right surface name.
		if ( 'auth' === $hub ) {
			$auth_action = (string) get_query_var( 'bn_auth_action', '' );
			if ( 'signup' === $auth_action ) {
				$hub_title = __( 'Create an account', 'buddynext' );
			} elseif ( 'verify' === $auth_action ) {
				$hub_title = __( 'Verify your email', 'buddynext' );
			} elseif ( 'connect-app' === $auth_action ) {
				$hub_title = __( 'Connect the app', 'buddynext' );
			}
		}

		// Feed hub sub-surfaces each get their own document title, so the browser
		// tab, the SEO bot and the screen-reader page announcement name the right
		// surface instead of the bare "Activity Feed" hub default. Mirrors the
		// per-action auth titles above and follows the same resolution order as
		// resolve_feed_template(). 'search' sets its own title from the search
		// template, and the default (feed/home.php) keeps the "Activity Feed" title.
		if ( 'feed' === $hub ) {
			$feed_section = (string) get_query_var( 'bn_feed_section', '' );
			$feed_action  = (string) get_query_var( 'bn_activity_action', '' );
			if ( 'bookmarks' === $feed_section ) {
				$hub_title = __( 'Bookmarks', 'buddynext' );
			} elseif ( 'account-status' === $feed_section ) {
				$hub_title = __( 'Account status', 'buddynext' );
			} elseif ( 'explore' === $feed_action ) {
				$hub_title = __( 'Explore', 'buddynext' );
			} elseif ( 'leaderboard' === $feed_action ) {
				$hub_title = __( 'Leaderboard', 'buddynext' );
			} elseif ( 'hashtag' === $feed_action ) {
				$hub_title = __( 'Hashtag', 'buddynext' );
			}
		}

		// Specialise the title for per-space surfaces. Mirrors the
		// document_title_parts pattern used for Profile titles below so a
		// space URL renders "{Space} · Spaces" / "Settings · {Space}" /
		// "Members · {Space}" / "About · {Space}" instead of the bare
		// "Spaces" hub fallback. Secret spaces stay leak-proof: the slug
		// resolver only finds rows in bn_spaces, so unresolved slugs fall
		// back to the bare hub title.
		if ( 'spaces' === $hub && ! empty( $context['space_slug'] ) ) {
			$space_record = ( new \BuddyNext\Spaces\SpaceService() )->get_by_slug( (string) $context['space_slug'] );
			// Leak-proof: a secret/unlisted space's name must not appear in the page
			// <title> for a viewer who cannot see it (existence + name disclosure).
			// The route gate above already 404s such a request; this keeps the title
			// honest for any other path into this branch, and reads its answer from
			// the same canonical resolver rather than re-deriving the rule.
			if ( ! \BuddyNext\Spaces\SpaceVisibility::can_view_space( $space_record, get_current_user_id() ) ) {
				$space_record = null;
			}
			if ( null !== $space_record ) {
				$space_name = (string) ( $space_record['name'] ?? '' );
				// Clean URLs: the tab is always bn_space_action now (no ?bn_tab=).
				$space_action  = (string) ( $context['space_action'] ?? '' );
				$section_label = '';
				switch ( $space_action ) {
					case 'settings':
						$section_label = __( 'Settings', 'buddynext' );
						break;
					case 'moderation':
						$section_label = __( 'Moderation', 'buddynext' );
						break;
					case 'admin':
						$section_label = __( 'Admin', 'buddynext' );
						break;
					case 'members':
						$section_label = __( 'Members', 'buddynext' );
						break;
					case 'about':
						$section_label = __( 'About', 'buddynext' );
						break;
					case 'media':
						$section_label = __( 'Media', 'buddynext' );
						break;
				}

				if ( '' !== $section_label && '' !== $space_name ) {
					$hub_title = sprintf(
						/* translators: 1: section name (Settings/Members/About/Moderation), 2: space name. */
						__( '%1$s · %2$s', 'buddynext' ),
						$section_label,
						$space_name
					);
				} elseif ( '' !== $space_name ) {
					$hub_title = sprintf(
						/* translators: %s: space name. */
						__( '%s · Spaces', 'buddynext' ),
						$space_name
					);
				}
			}
		}

		// Viewing your notifications list clears the badge — the count is expected
		// to reset when you look at them (every mainstream app does this). Done
		// before the title + rail render (both read the badge count) so the tab
		// title, rail badge, and mobile-bar badge all show 0 on this same page
		// load. This marks the list SEEN (advances a last-seen timestamp and busts
		// the badge cache) — it does NOT mark rows read: the items stay unread/bold
		// and the Unread tab stays populated until an explicit click or "Mark all
		// read", exactly like GitHub / Slack / X.
		//
		// The preferences form no longer needs excluding by hand: it is a Settings
		// tab (bn_hub=settings), so this block cannot fire for it. That is load
		// bearing, not incidental — marking a member's notifications seen because
		// they opened a settings page would be worse than the layout bug this move
		// fixes. Covered by a test.
		if ( 'notifications' === $hub
			&& is_user_logged_in()
			&& function_exists( 'buddynext_service' ) ) {
			buddynext_service( 'notifications' )->mark_seen( get_current_user_id() );
		}

		// The Notifications TAB in Settings keeps its own title; it is a preferences
		// form, not "Settings". Set here beside the other hub titles rather than in
		// the template, which is where every other hub resolves its title.
		if ( 'settings' === $hub
			&& 'notifications' === (string) get_query_var( 'bn_settings_section', '' ) ) {
			$hub_title = __( 'Notification preferences', 'buddynext' );
		}

		// Specialise the Notifications hub title:
		// - List with unread > 0 → "Notifications (3)" / "Notifications (99+)".
		// Mirrors the Profile / Spaces patterns above so the document <title>
		// reflects the active sub-route and the live unread count. The unread
		// count read is cheap (single COUNT on an indexed column) and only
		// fires when the hub matches.
		if ( 'notifications' === $hub ) {
			if ( is_user_logged_in() ) {
				$notif_user_id = get_current_user_id();
				// Badge-family count (unseen), consistent with the bell/rail badges —
				// this is 0 right after the list is marked seen above, not the raw
				// unread total (which now persists in the Unread tab).
				$unread_for_title = ( new \BuddyNext\Notifications\NotificationService() )->unseen_count( $notif_user_id );
				if ( $unread_for_title > 0 ) {
					$unread_display = $unread_for_title > 99 ? '99+' : (string) $unread_for_title;
					$hub_title      = sprintf(
						/* translators: %s: unread notification count (formatted, e.g. "3" or "99+"). */
						__( 'Notifications (%s)', 'buddynext' ),
						$unread_display
					);
				}
			}
		}

		// Search results — specialise the title to "Search: {query}" so
		// browser history, bookmarks, and tab strips show what the user
		// looked for instead of the generic "Activity Feed" hub fallback.
		// Read `q` from the request directly since search lives under the
		// activity hub.
		if ( 'feed' === $hub && 'search' === (string) get_query_var( 'bn_activity_action', '' ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only display
			$bn_search_q = isset( $_GET['q'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['q'] ) ) : '';
			$hub_title   = '' !== $bn_search_q
				? sprintf(
					/* translators: %s: search query string. */
					__( 'Search: %s', 'buddynext' ),
					$bn_search_q
				)
				: __( 'Search', 'buddynext' );
		}

		// Specialise the title when the template gives us a richer label,
		// e.g. "Edit Profile : Varun" instead of the bare hub fallback.
		if ( 'people' === $hub && ! empty( $context['user_id'] ) ) {
			$profile_user_id = (int) $context['user_id'];
			$profile_userobj = get_userdata( $profile_user_id );
			$profile_name    = $profile_userobj ? $profile_userobj->display_name : '';

			if ( 'profile/edit.php' === $template ) {
				$hub_title = '' !== $profile_name
					? sprintf( /* translators: %s: member display name. */ __( 'Edit Profile · %s', 'buddynext' ), $profile_name )
					: __( 'Edit Profile', 'buddynext' );
			} elseif ( 'profile/view.php' === $template ) {
				$hub_title = '' !== $profile_name
					? sprintf( /* translators: %s: member display name. */ __( '%s · Profile', 'buddynext' ), $profile_name )
					: __( 'Profile', 'buddynext' );
			}
		}

		// Site-wide search-engine indexing policy (Settings → Privacy → "Allow
		// search engines to index"). Only ever ADDS noindex so it composes with
		// the per-profile/space privacy opt-outs below; it never forces a page to
		// be indexable. 'all' = public hubs indexable, 'public_posts' = only the
		// feed/posts, 'none' = noindex every BuddyNext page. Private hubs
		// (messages/notifications/auth/onboarding) are never indexable.
		$indexing = (string) get_option( 'buddynext_google_indexing', 'public_posts' );
		// 'post' is the hub key for the /p/{id}/ PERMALINK — the canonical,
		// shareable URL for a single post, and the page BuddyNext emits a full
		// Open Graph card for. It was in neither list below, so under every
		// value of this setting (including 'all', whose own label is "public
		// hubs indexable") a public post permalink shipped noindex,nofollow:
		// there was no configuration in which it could be indexed. The setting
		// that reads "only the feed/posts" meant the feed HUB, never the posts.
		$is_posts      = ( 'feed' === $hub || 'activity' === $hub || 'post' === $hub );
		$is_public     = ( $is_posts || 'people' === $hub || 'spaces' === $hub );
		$force_noindex = ( 'none' === $indexing )
			|| ( 'public_posts' === $indexing && ! $is_posts )
			|| ( 'all' === $indexing && ! $is_public );
		if ( $force_noindex ) {
			add_filter(
				'wp_robots',
				static function ( array $robots ): array {
					$robots['noindex']  = true;
					$robots['nofollow'] = true;
					unset( $robots['index'], $robots['follow'] );
					return $robots;
				}
			);
		}

		// Per-profile search-engine opt-out. Members are indexable by default;
		// only an explicit '0' on bn_privacy_search_indexable opts out. Runs
		// here (before get_header()/wp_head) so the wp_robots filter applies.
		if ( 'people' === $hub && 'profile/view.php' === $template && ! empty( $context['user_id'] ) ) {
			if ( '0' === (string) get_user_meta( (int) $context['user_id'], 'bn_privacy_search_indexable', true ) ) {
				add_filter(
					'wp_robots',
					static function ( array $robots ): array {
						$robots['noindex']  = true;
						$robots['nofollow'] = true;
						unset( $robots['index'], $robots['follow'] );
						return $robots;
					}
				);
			}
		}

		/*
		 * Set the hub title ONLY when no SEO plugin owns the head.
		 *
		 * An owner who installs Yoast and types a title into it has made an
		 * explicit choice about their own site; overwriting it unconditionally
		 * silently discarded that choice (Zoho #41057, Basecamp 10173643793).
		 * The meta-description path in this same file has always deferred
		 * correctly — this is the same rule applied to the title, so BuddyNext
		 * keeps its title on the default install (no SEO plugin, and the right
		 * default) and stops fighting the owner on sites that have one.
		 */
		if ( $bn_past_last_page ) {
			$hub_title = __( 'Page not found', 'buddynext' );
		}
		$title_frozen = (string) apply_filters( 'buddynext_document_title', $hub_title, $hub );
		if ( '' !== $title_frozen && ! self::seo_plugin_active() ) {
			self::$title_claimed = true;
			add_filter(
				'document_title_parts',
				static function ( array $parts ) use ( $title_frozen, $bn_past_last_page ): array {
					$parts['title'] = $title_frozen;
					if ( $bn_past_last_page ) {
						unset( $parts['page'] ); // Not "Page not found - Page 50".
					}
					// As the static front page, WordPress titles the root "Site - Tagline";
					// a hub there reads "Hub - Site" like every other community page
					// (card 10343760220). The community name, if set, replaces the site
					// part in apply_community_name_to_title().
					if ( is_front_page() ) {
						$parts['site'] = (string) get_bloginfo( 'name' );
						unset( $parts['tagline'] );
					}
					return $parts;
				}
			);
		}

		self::apply_community_name_to_title();

		// Enqueue hub-specific asset bundles before wp_head() fires (which
		// happens inside get_header() → theme's header.php).
		$this->enqueue_hub_assets( $hub );

		// Inject BuddyNext body classes via the standard body_class filter so
		// the active theme's <body> tag carries them alongside its own classes.
		// 'bn-page' is the BuddyX signal (see BuddyXBridge + header.php);
		// 'no-sidebar' is kept for other themes that honour it.
		$hub_snapshot = $hub;
		add_filter(
			'body_class',
			static function ( array $classes ) use ( $hub_snapshot ): array {
				$classes[] = 'bn-page';
				$classes[] = 'bn-hub-' . $hub_snapshot;
				$classes[] = 'no-sidebar';
				// Boxed layout (Appearance > Layout). Not on sign-up and onboarding,
				// which keep their own full-viewport shell.
				if ( ! in_array( $hub_snapshot, array( 'auth', 'onboarding' ), true )
					&& \BuddyNext\Theme\Appearance::container_width() > 0 ) {
					$classes[] = 'bn-width-boxed';
				}
				return $classes;
			}
		);

		// v2 token system reads density/theme/text-scale modes off <html>
		// via [data-bn-*] selectors. Density is stamped server-side because
		// it's not user-configurable yet. Theme is owned by
		// assets/js/shell/font-scale.js (head-blocking script) which reads
		// localStorage `bn_theme` and `prefers-color-scheme`; the :root rule
		// in bn-base.css already aliases to light tokens, so the brief
		// pre-script moment paints with the correct light defaults.
		add_filter(
			'language_attributes',
			static function ( string $output ): string {
				if ( false !== strpos( $output, 'data-bn-density=' ) ) {
					return $output;
				}
				return $output . ' data-bn-density="comfortable"';
			}
		);

		// Single-post permalink (/p/{id}/): wire OG / Twitter / canonical
		// head meta tags BEFORE get_header() fires wp_head. Without this hook,
		// the template can't influence <head> because by the time it runs,
		// wp_head() has already been emitted. Gates mirror the template so
		// private / followers-only / secret-space / blocked posts never leak
		// OG previews to scrapers.
		if ( 'post' === $hub ) {
			$this->maybe_register_single_post_meta( (int) ( $context['post_id'] ?? 0 ) );
		}

		// Social + canonical head for every OTHER shareable surface — spaces,
		// profiles, directories. Until 1.1.3 the single-post permalink above was
		// the only surface that emitted anything, so a shared space or profile
		// rendered as a bare imageless link everywhere (Basecamp 10181599620).
		// Runs before wp_head for the same reason the post meta above does.
		if ( ! $bn_past_last_page ) {
			// No canonical or social card for a page that does not exist.
			SurfaceMeta::register( $hub, $context );
		}

		// Community description (Settings → General) as the page meta description
		// on every BN hub — the help text promises it appears "in meta tags".
		// SurfaceMeta already emits a description for the hubs it describes; this
		// stays for any surface it does not, and both defer to an SEO plugin.
		$this->maybe_register_community_meta_description();

		do_action( 'buddynext_before_hub', $hub, $template );

		// BuddyNext sits *inside* the active theme's chrome. The theme owns
		// the document — DOCTYPE / <html> / <head> / wp_head() / <body> /
		// wp_body_open() / wp_footer() / </html> all come from the theme via
		// get_header() and get_footer(). BuddyNext only renders the .bn-app
		// canvas in between. The canvas bursts to 100vw in CSS so it stays
		// edge-to-edge regardless of whatever container the theme wraps
		// content in. There is no opt-out filter; the host theme's header +
		// footer always render on BN-mapped slugs.
		// Hand the RENDER to core's template stage; do not render here and exit.
		//
		// Everything above this line still runs at template_redirect, which is
		// where it belongs: the gates, the redirects, and the head-meta
		// registration that has to precede wp_head().
		//
		// The render itself used to happen here, followed by exit. That ended the
		// request in the middle of core's template pipeline, so three things that
		// come AFTER template_redirect never ran on any BuddyNext page:
		//
		// apply_filters( 'template_include' ) - template-loader.php:114;
		// do_action( 'wp_before_include_template' ) - template-loader.php:130;
		// and any template_redirect callback at priority > 10.
		//
		// The second of those is what starts core's template-enhancement output
		// buffer, so `wp_template_enhancement_output_buffer` filters - image
		// optimisation, lazy-loading, any HTML post-processing - silently did
		// nothing on /activity/, /members/, /spaces/ and the rest. Verified with a
		// probe before and after: on a BuddyNext page only template_redirect fired;
		// on an ordinary page all five did.
		//
		// Core's own docblock above the template_redirect hook warns against this
		// exact pattern (template-loader.php:16-17) and names template_include as
		// the correct alternative. See github.com/buddynext/buddynext/issues/137.
		$this->pending_render = array( $hub, $template, $context );
		self::$rendering      = $this;

		add_filter( 'template_include', array( $this, 'use_hub_loader' ) );
		// Page builders that override the template for "All Pages" (Divi's Theme Builder
		// body at 98) would replace a hub, which answers is_page(). Re-assert the same
		// claim late; header and footer still come from get_header()/get_footer().
		add_filter( 'template_include', array( $this, 'use_hub_loader' ), 9999 );
	}

	/**
	 * Point core's template loader at the BuddyNext loader file.
	 *
	 * Registered only once a hub render is pending, so a request this router did
	 * not claim keeps whatever template the theme resolved.
	 *
	 * @param string $template Template core resolved.
	 * @return string
	 */
	public function use_hub_loader( string $template ): string {
		return null === $this->pending_render
			? $template
			: BUDDYNEXT_DIR . 'templates/hub-loader.php';
	}

	/**
	 * Render the pending hub. Called by the loader template.
	 *
	 * @return void
	 */
	public static function render_pending(): void {
		$router = self::$rendering;
		if ( ! $router instanceof self || null === $router->pending_render ) {
			return;
		}

		[ $hub, $template, $context ] = $router->pending_render;

		// Cleared before rendering, not after: the shell fires hooks, and a
		// listener that somehow re-entered here would otherwise render twice.
		$router->pending_render = null;
		self::$rendering        = null;

		// Icons on a hub page are drawn once, in a sprite printed at the end of it.
		IconService::open_sprite();

		$router->render_shell_with_theme_chrome( $hub, $template, $context );
	}

	/**
	 * Whether this request is a directory page past the last one.
	 *
	 * Page 1 is never past the end (an empty directory is an empty state, not a
	 * 404). Any later page with no rows on it is, which is the rule core applies
	 * to archives. Each hub asks its own service, through the same request
	 * method its template renders from, so the two cannot disagree. The totals
	 * are the cached ones the templates already read.
	 *
	 * @param string               $hub     Active bn_hub.
	 * @param array<string, mixed> $context Hub context.
	 * @return bool
	 */
	private function is_past_last_page( string $hub, array $context ): bool {
		$page = absint( get_query_var( 'paged', 0 ) );
		if ( $page <= 1 ) {
			return false;
		}

		$viewer = get_current_user_id();

		// A member's profile. Only the Articles tab pages (/members/{slug}/articles/page/N/);
		// every other BuddyNext tab, and the profile itself, is one page, so any page N
		// there is a page that does not exist. A tab another plugin adds may page on
		// its own terms, so it is left alone unless it answers the filter below.
		if ( 'people' === $hub && '' !== (string) get_query_var( 'bn_user_slug', '' ) ) {
			$action  = (string) get_query_var( 'bn_profile_action', '' );
			$user_id = (int) ( $context['user_id'] ?? 0 );
			if ( 'articles' === $action ) {
				return $user_id > 0
					&& ( new \BuddyNext\Bridges\MemberBlogBridge() )->article_total( $user_id ) <= ( $page - 1 ) * \BuddyNext\Bridges\MemberBlogBridge::articles_per_page();
			}
			if ( '' === $action || in_array( $action, self::PROFILE_SINGLE_PAGE_TABS, true ) ) {
				return true;
			}

			/**
			 * Whether page N of a profile tab another plugin added is past its last page.
			 *
			 * Return true to answer 404 (with BuddyNext's "page doesn't exist" view),
			 * false to render the tab; null (the default) leaves it to the tab.
			 *
			 * @since 1.2.4
			 *
			 * @param bool|null $past    Default null.
			 * @param string    $action  Tab slug (bn_profile_action).
			 * @param int       $user_id Profile owner.
			 * @param int       $page    Requested page.
			 */
			return true === apply_filters( 'buddynext_profile_tab_past_last_page', null, $action, $user_id, $page );
		}

		// The members directory.
		if ( 'people' === $hub && '' === (string) get_query_var( 'bn_user_slug', '' ) ) {
			$directory = buddynext_service( 'member_directory' );
			$request   = $directory->ssr_request( $viewer, wp_unslash( $_GET ), $page ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only directory filters.
			return $directory->directory_total( $viewer, $request['filters'] ) <= ( $page - 1 ) * $request['per_page'];
		}

		// The spaces directory. /spaces/{slug}/feed/page/N/ is the in-space search.
		if ( 'spaces' === $hub && '' === (string) ( $context['space_slug'] ?? '' ) ) {
			$spaces  = new \BuddyNext\Spaces\SpaceService();
			$request = $spaces->directory_request( $viewer, current_user_can( 'manage_options' ), \BuddyNext\Spaces\SpaceService::directory_request_input(), $page );
			if ( 'sections' === $request['mode'] ) {
				return true; // My spaces sections are one page; "View all" pages each group.
			}
			if ( 'search' === $request['mode'] ) {
				return (int) $spaces->search_with_total( $request['search'], $request['query_args'] )['total'] <= ( $page - 1 ) * $request['per_page'];
			}
			return (int) $spaces->list_spaces_with_total( $request['query_args'] )['total'] <= ( $page - 1 ) * $request['per_page'];
		}

		if ( 'notifications' === $hub && $viewer > 0 ) {
			$inbox = ( new \BuddyNext\Notifications\NotificationService() )->inbox_page(
				$viewer,
				isset( $_GET['filter'] ) ? sanitize_key( wp_unslash( $_GET['filter'] ) ) : 'all', // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				$page,
				false
			);
			return $inbox['total'] <= ( $page - 1 ) * $inbox['per_page'];
		}

		return false;
	}

	/**
	 * Whether the address names a profile or Space tab that does not exist for this viewer.
	 *
	 * A tab is valid when it is in the navigation this viewer gets for that profile or Space (the same
	 * resolved nav the page renders, memoised per request, so this costs the page nothing extra), or it
	 * is one of the few routes with a page of their own. Anything else, a typo or a tab hidden from this
	 * viewer, is not found. The default (no tab in the address) is always valid.
	 *
	 * @param string              $hub     Hub key ('people' or 'spaces' are checked).
	 * @param array<string,mixed> $context Resolved route context (user_id / space_id).
	 * @return bool True when the address should answer 404.
	 */
	private function is_unknown_tab( string $hub, array $context ): bool {
		$viewer = get_current_user_id();

		if ( 'people' === $hub && ! empty( $context['user_id'] ) ) {
			$tab = sanitize_key( (string) get_query_var( 'bn_profile_action', '' ) );
			// The edit screen is a page of its own (it handles who may open it).
			if ( '' === $tab || 'edit' === $tab ) {
				return false;
			}
			$nav   = buddynext_nav( new \BuddyNext\Nav\NavContext( 'profile', (int) $context['user_id'], (int) $viewer ) );
			$known = array();
			foreach ( $nav->layer( 'primary' ) as $item ) {
				$known[] = (string) $item->id;
				foreach ( $item->children as $child ) {
					$known[] = (string) $child->id;
				}
			}
			foreach ( $nav->layer( 'metric' ) as $item ) {
				$known[] = (string) $item->id;
			}
			$surface = 'profile';
		} elseif ( 'spaces' === $hub && ! empty( $context['space_id'] ) ) {
			$tab = sanitize_key( (string) get_query_var( 'bn_space_action', '' ) );
			// The core tabs and pages keep answering for everyone: each explains access itself (the
			// join prompt on a private Space, the manager screens check their own permission).
			if ( '' === $tab || in_array( $tab, array( 'feed', 'about', 'members', 'moderation', 'settings', 'admin' ), true ) ) {
				return false;
			}
			$space_id = (int) $context['space_id'];
			$members  = new \BuddyNext\Spaces\SpaceMemberService();
			$active   = $viewer > 0 && 'active' === (string) $members->get_status( $space_id, $viewer );
			$role     = $active ? (string) $members->get_role( $space_id, $viewer ) : '';
			$nav      = buddynext_nav( new \BuddyNext\Nav\NavContext( 'space', $space_id, (int) $viewer, $role ) );
			$known    = array();
			foreach ( $nav->layer( 'primary' ) as $item ) {
				$known[] = (string) $item->id;
				foreach ( $item->children as $child ) {
					$known[] = (string) $child->id;
				}
			}
			$surface = 'space';
		} else {
			return false;
		}

		$is_known = in_array( $tab, $known, true );

		/**
		 * Filter whether a profile or Space tab address is a real route.
		 *
		 * Lets an add-on that serves a tab outside the navigation (a deep link its own page handles)
		 * keep it from answering 404.
		 *
		 * @since 1.3.0
		 *
		 * @param bool                $is_known Whether the tab is in the viewer's navigation.
		 * @param string              $surface  'profile' or 'space'.
		 * @param string              $tab      The tab slug in the address.
		 * @param array<string,mixed> $context  Resolved route context.
		 */
		return ! (bool) apply_filters( 'buddynext_route_tab_exists', $is_known, $surface, $tab, $context );
	}

	/**
	 * Send a real WordPress 404 for a BuddyNext route and stop.
	 *
	 * Called at template_redirect — BEFORE get_header() flushes the document — so
	 * the status line actually carries 404 instead of the soft "200 OK with a
	 * not-found body" a late status_header() call produces. Renders the active
	 * theme's 404 template so the visitor sees the site's own not-found page.
	 *
	 * @return void Never returns: exits.
	 */
	private function send_404(): void {
		global $wp_query;

		$wp_query->set_404();
		status_header( 404 );
		nocache_headers();

		// Set the state and hand back to core; do not load the template here.
		//
		// This used to call get_404_template() and exit, which produced a correct
		// 404 status but skipped the rest of core's pipeline for the SAME reason
		// the hub render did: template_include and wp_before_include_template come
		// after template_redirect. Measured directly - a core 404
		// (/definitely-not-real/) ran the full pipeline while a BuddyNext 404
		// (/members/nobody-here/) ran only template_redirect, so the 404 page was
		// invisible to the template-enhancement buffer and to any other plugin
		// filtering the template.
		//
		// With is_404 set and no render pending, core resolves the 404 template
		// itself through get_query_template(), applies template_include to it, and
		// includes it inside the buffer. Both callers return immediately after
		// this, so nothing further in dispatch runs.
	}

	/**
	 * Render the .bn-app shell wrapped by the active theme's header + footer.
	 *
	 * Extracted from dispatch_hub_template() so unit tests can exercise the
	 * render path without hitting the trailing exit. Production code always
	 * reaches this through dispatch_hub_template(), which then exits.
	 *
	 * @param string               $hub      Active bn_hub query var.
	 * @param string               $template Relative template path resolved for the hub.
	 * @param array<string, mixed> $context  Template context built by build_hub_context().
	 * @return void
	 */
	public function render_shell_with_theme_chrome( string $hub, string $template, array $context ): void {
		$shell_context = array_merge(
			$context,
			array(
				'inner_template' => $template,
				'hub'            => $hub,
				'context'        => $context,
			)
		);

		// Auth surfaces (login, signup, verify-email) use a slim centered
		// single-column shell — not the rail + main + sidebar feed shell.
		// Auth + onboarding share the slim, full-viewport shell — both are
		// focused wizards the user must complete linearly and should not
		// see the BN navigation rail while doing so. Every other hub uses
		// the standard two-column hub shell with the navigation visible.
		$shell_template = in_array( $hub, array( 'auth', 'onboarding' ), true )
			? 'shell/auth-shell.php'
			: 'shell/hub-shell.php';

		// A block theme ships no header.php / footer.php, so locate_template() resolves
		// to core's deprecated Kubrick fallback inside wp-includes. get_header() would
		// load it (a deprecation line in the log on every hub load, and the theme's own
		// header and footer template parts never render), so those themes get the
		// block document instead.
		if ( wp_is_block_theme() && 0 === strpos( wp_normalize_path( (string) locate_template( 'header.php' ) ), wp_normalize_path( ABSPATH . 'wp-includes' ) ) ) {
			$this->render_shell_in_block_document( $shell_template, $shell_context );
			return;
		}

		// The theme's header usually opens its own <main> (it closes in footer.php).
		// Capture the header so the shell can render its content region as a plain
		// <div> when the host already provides the page's single main landmark.
		ob_start();
		get_header();
		$theme_header = (string) ob_get_clean();
		echo $theme_header; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the theme's own header output, replayed unchanged.

		$shell_context['host_has_main'] = (bool) preg_match( '/<main[\s>]/i', $theme_header );
		buddynext_get_template( $shell_template, $shell_context );
		get_footer();
	}

	/**
	 * Render the shell between a block theme's header and footer template parts.
	 *
	 * Mirrors what the block template canvas outputs (head, body, the theme's
	 * header part, content, the footer part, wp_footer) so the theme's own
	 * chrome, global styles and wp_head output all apply.
	 *
	 * @param string               $shell_template Relative shell template.
	 * @param array<string, mixed> $shell_context  Shell template context.
	 * @return void
	 */
	private function render_shell_in_block_document( string $shell_template, array $shell_context ): void {
		?>
<!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
	<meta charset="<?php bloginfo( 'charset' ); ?>">
		<?php wp_head(); ?>
</head>
<body <?php body_class(); ?>>
		<?php wp_body_open(); ?>
<div class="wp-site-blocks">
		<?php
		block_template_part( 'header' );
		buddynext_get_template( $shell_template, $shell_context );
		block_template_part( 'footer' );
		?>
</div>
		<?php wp_footer(); ?>
</body>
</html>
		<?php
	}

	/**
	 * Answer 404 for a post this viewer cannot read, else register its head-meta tags.
	 *
	 * Called from dispatch_hub_template() at template_redirect (before
	 * get_header() fires wp_head). Mirrors the visibility gates in
	 * templates/feed/single-post.php so we never emit OG / Twitter previews
	 * for private, blocked, followers-only, or secret-space posts.
	 *
	 * @param int $post_id Post ID resolved from the /p/{id}/ rewrite.
	 * @return void
	 */
	private function maybe_register_single_post_meta( int $post_id ): void {
		$posts     = new \BuddyNext\Feed\PostService();
		$post      = $post_id > 0 ? $posts->get( $post_id ) : null;
		$viewer_id = get_current_user_id();

		// The template shows the not-found state, but its own status_header() runs
		// too late on a block theme, so the page answered 200. Same gates, set here.
		if ( null === $post
			|| ( 'published' !== ( $post['status'] ?? 'published' ) && (int) $post['user_id'] !== $viewer_id )
			|| null !== $posts->visibility_error( $post_id, $viewer_id ) ) {
			status_header( 404 );
			nocache_headers();
			return;
		}

		if ( ! class_exists( \BuddyNext\Feed\SinglePostMeta::class ) ) {
			return;
		}

		// Who may read the post is decided in ONE place, PostService::visibility_error(),
		// the gate the page itself and the REST read use. This method used to keep
		// its own copy (status, block, space, followers, private, hidden authors), and a copy goes
		// stale: it never learned that a private account's posts are followers-only,
		// nor about connections-only posts, so the page answered 404 while its head
		// still printed the author's name and the full text in the description,
		// og: and twitter: tags, for crawlers and anyone who views source.
		\BuddyNext\Feed\SinglePostMeta::emit_for_post( $post );
	}

	/**
	 * Emit the community description as the page <meta name="description"> on
	 * BN hubs, fulfilling the Settings → General help text ("shown on the
	 * community landing page and in meta tags").
	 *
	 * Skips when the owner left the description blank, and when a major SEO
	 * plugin is active (Yoast, Rank Math, AIOSEO, SEOPress, The SEO Framework)
	 * so we never emit a duplicate meta description alongside the plugin's own.
	 * Filterable via `buddynext_meta_description` for full per-site control.
	 *
	 * @return void
	 */
	/**
	 * Put the Community Name in the tab title's site half, on BuddyNext pages.
	 *
	 * The Community Name field's own hint promises the browser title, and it
	 * never reached it: both head emitters set `$parts['title']` and nothing
	 * ever touched `$parts['site']`, which WordPress fills from the WP Site
	 * Title. So an owner renaming their community saw every BuddyNext page keep
	 * announcing the WordPress site name in the tab and in bookmarks, with no
	 * indication the setting had only done half its job.
	 *
	 * Only the site half, and only on BuddyNext's own surfaces: the WP Site
	 * Title is what a blog post or a shop page should carry, and renaming the
	 * community is not a request to rename WordPress.
	 *
	 * Deferred when an SEO plugin owns the head, for the same reason the title
	 * half is (Zoho #41057, Basecamp 10173643793) - an owner who typed a title
	 * into Yoast made an explicit choice, and this is not the place to overrule
	 * it.
	 *
	 * @return void
	 */
	public static function apply_community_name_to_title(): void {
		if ( self::seo_plugin_active() ) {
			return;
		}

		$community = buddynext_site_name();

		// Identical to the WP Site Title is the common case, and re-stating it
		// through a filter buys nothing.
		if ( '' === $community || (string) get_bloginfo( 'name' ) === $community ) {
			return;
		}

		add_filter(
			'document_title_parts',
			static function ( array $parts ) use ( $community ): array {
				$parts['site'] = $community;
				return $parts;
			}
		);
	}

	/**
	 * Whether a hub render has claimed the document title this request.
	 *
	 * @var bool
	 */
	private static bool $title_claimed = false;

	/**
	 * Has a hub render already claimed the document title?
	 *
	 * The hub title is the MEMBER-facing one ("Notifications (99+)"), and it is
	 * more specific than the social descriptor HeadMeta emits afterwards. Both
	 * used to claim `document_title_parts` at priority 10, so registration order
	 * decided and HeadMeta - registered second - silently won, costing every hub
	 * its real title and printing a bare site name on messages and notifications.
	 *
	 * @return bool True when render_hub() has already filtered the title.
	 */
	public static function title_claimed(): bool {
		return self::$title_claimed;
	}

	/**
	 * Clear the document-title claim. Test seam only.
	 *
	 * @return void
	 */
	public static function reset_title_claim(): void {
		self::$title_claimed = false;
	}

	/**
	 * Is a major SEO plugin managing this site's head?
	 *
	 * The single answer both BuddyNext head emitters ask before overriding
	 * anything the owner may have configured. It used to be inlined in the
	 * meta-description path only, which is why the description deferred
	 * correctly while the document TITLE was overwritten unconditionally — the
	 * inconsistency a paying customer reported (Zoho #41057, Basecamp
	 * 10173643793): they typed a title into Yoast and BuddyNext discarded it.
	 *
	 * @return bool
	 */
	public static function seo_plugin_active(): bool {
		$active = defined( 'WPSEO_VERSION' )              // Yoast SEO.
			|| class_exists( 'RankMath' )                 // Rank Math.
			|| defined( 'AIOSEO_VERSION' )                // All in One SEO.
			|| defined( 'SEOPRESS_VERSION' )              // SEOPress.
			|| defined( 'THE_SEO_FRAMEWORK_VERSION' );    // The SEO Framework.

		/**
		 * Filter whether BuddyNext should treat the head as owned by an SEO plugin.
		 *
		 * @since 1.1.3
		 *
		 * @param bool $active Whether a known SEO plugin is active.
		 */
		return (bool) apply_filters( 'buddynext_seo_plugin_active', $active );
	}

	/**
	 * Emit the community meta description on hubs that have no richer one.
	 *
	 * @return void
	 */
	private function maybe_register_community_meta_description(): void {
		$description = trim( (string) get_option( 'buddynext_description', '' ) );

		/**
		 * Filter the BuddyNext community meta description.
		 *
		 * Return an empty string to suppress the tag entirely.
		 *
		 * @param string $description Community description (Settings → General).
		 */
		$description = (string) apply_filters( 'buddynext_meta_description', $description );
		if ( '' === $description ) {
			return;
		}

		// Defer to SurfaceMeta when it has already described this response.
		// Both emitters hook wp_head at priority 1, so without this guard every
		// BuddyNext URL shipped TWO <meta name="description"> tags — and on a
		// profile or a single post they made two DIFFERENT claims (the member's
		// own description, plus the site-wide community blurb). This fallback
		// now only covers surfaces SurfaceMeta does not describe.
		if ( HeadMeta::has_emitted() ) {
			return;
		}

		// Defer to an active SEO plugin — emitting our own tag would duplicate
		// the head meta description.
		if ( self::seo_plugin_active() ) {
			return;
		}

		add_action(
			'wp_head',
			static function () use ( $description ): void {
				echo '<meta name="description" content="' . esc_attr( $description ) . '">' . "\n";
			},
			1
		);
	}

	/**
	 * Enqueue the CSS/JS bundle(s) for the current hub before wp_head() fires.
	 *
	 * Called from dispatch_hub_template() once the active hub is known, so
	 * per-hub asset decisions can be made accurately.
	 *
	 * @param string $hub Active bn_hub value.
	 * @return void
	 */
	private function enqueue_hub_assets( string $hub ): void {
		$assets = buddynext_service( 'assets' );

		// Shell CSS + font-scale script — required on every BN hub so the
		// .bn-app wrapper and rail render correctly. The active theme's
		// get_header() is the only top navigation; BN no longer owns a topbar.
		wp_enqueue_style( 'bn-shell' );
		wp_enqueue_script( 'bn-shell-font-scale' );
		wp_enqueue_script( 'bn-shell-extras' );
		// The one toast (bnToast) lives in this module; it replaces the queueing stub
		// in shell/extras.js as soon as it runs, so every hub has a real toast.
		wp_enqueue_script_module( '@buddynext/shell-dialog' );
		// The search overlay built by shell/extras.js is a .bn-modal-backdrop and
		// relies on modal-a11y for Escape, the Tab trap and focus return. Enqueue it
		// directly rather than trusting the nav-init side-effect import to be
		// pulled in by some other store on this hub.
		wp_enqueue_script_module( '@buddynext/modal-a11y' );

		// Social-buttons store powers the standalone Follow + Connect partials
		// (sidebar widgets, block-rendered buttons, etc.) on every BN hub.
		wp_enqueue_script_module( '@buddynext/social-buttons' );

		// Notifications store runs the background unread-count poll on every hub
		// so the header bell badge (.bn-notification-badge, rendered site-wide)
		// and the mobile nav badge stay live everywhere — not just on the
		// /notifications/ page. The poll reads its REST base/nonce from
		// window.bnShellData when the on-page Interactivity wrapper is absent.
		if ( is_user_logged_in() ) {
			wp_enqueue_script_module( '@buddynext/notifications' );
		}

		// Client-side navigation action — owns the .bn-app navigate handler and
		// lazy-loads the Interactivity router. Loaded ONLY when client-nav is
		// enabled. While it is off (the rollout default), hub-shell.php does not
		// render the navigate directive, so the module would have no consumer —
		// shipping it would be a dead asset on every visitor's page. Gate on the
		// same buddynext_client_nav_enabled filter the shell reads so the enqueue
		// and the directive stay in lockstep.
		$bn_client_nav = (bool) apply_filters( 'buddynext_client_nav_enabled', false );
		if ( $bn_client_nav ) {
			wp_enqueue_script_module( '@buddynext/navigate' );
		}

		// Localize REST endpoints + nav URLs for shell/extras.js.
		//
		// This method runs at template_redirect, which fires BEFORE the
		// wp_enqueue_scripts hook where bn-shell-extras is registered (priority
		// 10). Attaching localized data to an unregistered handle is a silent
		// no-op (WP_Dependencies::add_data() bails when the handle is unknown),
		// so a direct wp_localize_script() here would drop window.bnShellData
		// entirely — and with it the hover card, search overlay, and notif
		// dropdown all lose their REST config. Defer the attach to
		// wp_enqueue_scripts (priority 20), once the handle exists.
		$bn_shell_data = array(
			'restNonce'          => wp_create_nonce( 'wp_rest' ),
			// Shell-level string dictionary for the framework-agnostic JS helpers
			// (assets/js/shell/dialog.js, assets/js/social/relation-remove.js).
			// Those helpers build DOM directly and are not Interactivity Script
			// Modules, so they cannot read a per-store wp_interactivity_state() dict.
			// They read window.bnShellData.i18n.<key> here (English literal kept as a
			// JS fallback). The report-reason list in particular is internal to
			// dialog.js and unreachable from any caller — this is its only translatable
			// source. Keep in sync with the keys read in those two files.
			'i18n'               => array(
				// Profile bio collapse (shell/extras.js).
				'bioShowMore'            => __( 'Show more', 'buddynext' ),
				'bioShowLess'            => __( 'Show less', 'buddynext' ),
				// Shared modal frame.
				'close'                  => __( 'Close', 'buddynext' ),
				'confirm'                => __( 'Confirm', 'buddynext' ),
				'cancel'                 => __( 'Cancel', 'buddynext' ),
				// Block confirmation (bnBlockConfirm).
				/* translators: %s: member display name. */
				'blockTitleNamed'        => __( 'Block %s?', 'buddynext' ),
				'blockTitleGeneric'      => __( 'Block this member?', 'buddynext' ),
				'blockIntro'             => __( 'Blocking this person will:', 'buddynext' ),
				'blockHidePosts'         => __( 'Hide their posts, comments, reactions and profile from you, and yours from them.', 'buddynext' ),
				'blockStopContact'       => __( 'Stop them following, messaging, inviting or notifying you.', 'buddynext' ),
				'blockRemoveLinks'       => __( 'Remove any connection or follow between you.', 'buddynext' ),
				'blockHelp'              => __( 'You can unblock from your settings at any time.', 'buddynext' ),
				// Remove-connection confirmation (bnConfirmDisconnect).
				/* translators: %s: the member's display name */
				'disconnectTitleNamed'   => __( 'Remove your connection with %s?', 'buddynext' ),
				'disconnectTitleGeneric' => __( 'Remove this connection?', 'buddynext' ),
				'disconnectBody'         => __( 'To connect again you will need to send a new request and wait for them to accept.', 'buddynext' ),
				'disconnectConfirm'      => __( 'Remove connection', 'buddynext' ),
				'follow'                 => __( 'Follow', 'buddynext' ),
				'following'              => __( 'Following', 'buddynext' ),
				'requested'              => __( 'Requested', 'buddynext' ),
				'upgrade'                => __( 'Upgrade', 'buddynext' ),
				/* translators: %s: the member's public handle. */
				'hoverFollowed'          => __( 'Now following @%s', 'buddynext' ),
				/* translators: %s: the member's public handle. */
				'hoverUnfollowed'        => __( 'Unfollowed @%s', 'buddynext' ),
				/* translators: %s: the member's public handle. */
				'hoverRequested'         => __( 'Follow request sent to @%s', 'buddynext' ),
				/* translators: %s: the member's public handle. */
				'hoverCancelled'         => __( 'Follow request to @%s cancelled', 'buddynext' ),
				'genericError'           => __( 'Something went wrong. Try again.', 'buddynext' ),
				'actionRefused'          => __( 'That is not possible any more. Reload the page to see the latest.', 'buddynext' ),
				/* translators: %d: page number of a document preview. */
				'pageNumber'             => __( 'Page %d', 'buddynext' ),
				'block'                  => __( 'Block', 'buddynext' ),
				// Toast: the close control on a toast that stays, and the default link label.
				'dismiss'                => __( 'Dismiss', 'buddynext' ),
				'view'                   => __( 'View', 'buddynext' ),
				// Report dialog.
				'reportTitle'            => __( 'Report', 'buddynext' ),
				'reportBody'             => __( 'Reports are reviewed by moderators. The person you report is not notified.', 'buddynext' ),
				'reportSubmit'           => __( 'Submit report', 'buddynext' ),
				'reportReasonLabel'      => __( 'Reason', 'buddynext' ),
				'reportNotesLabel'       => __( 'Additional details (optional)', 'buddynext' ),
				'reportNotesPlaceholder' => __( 'Tell us more about what you saw…', 'buddynext' ),
				// Individual reason strings used to live here as a fifth copy of the
				// list — and it had already drifted, missing `fake` entirely, so
				// "Fake account" was offered in the profile modal and nowhere else.
				// The dialog now receives the whole vocabulary as `reportReasons`
				// below, which is what makes buddynext_report_reasons reach the JS
				// surfaces at all. These keys remain as a fallback for a cached
				// script still reading them by name.
				'reasonSpam'             => __( 'Spam', 'buddynext' ),
				'reasonHarassment'       => __( 'Harassment or hate speech', 'buddynext' ),
				'reasonMisinformation'   => __( 'Misinformation', 'buddynext' ),
				'reasonInappropriate'    => __( 'Inappropriate content', 'buddynext' ),
				'reasonImpersonation'    => __( 'Impersonation', 'buddynext' ),
				'reasonOther'            => __( 'Something else', 'buddynext' ),
				// Connection-note dialog.
				'connectTitle'           => __( 'Add a note', 'buddynext' ),
				'connectBody'            => __( 'Add a personal message to your connection request, or send it without one.', 'buddynext' ),
				'connectSubmit'          => __( 'Send request', 'buddynext' ),
				'connectPlaceholder'     => __( 'For example: We met at the design meetup: I’d love to stay connected.', 'buddynext' ),
				// Generic fallback toast (relation-remove.js).
				'updateFailed'           => __( 'Could not update. Try again.', 'buddynext' ),
			),
			// The report vocabulary as ordered [ slug, label ] pairs — the single
			// source every surface reads, so a reason added through
			// buddynext_report_reasons is OFFERED and not merely accepted.
			'reportReasons'      => array_map(
				static function ( $bn_slug, $bn_label ): array {
					return array( (string) $bn_slug, (string) $bn_label );
				},
				array_keys( \BuddyNext\Moderation\ModerationService::reason_choices() ),
				array_values( \BuddyNext\Moderation\ModerationService::reason_choices() )
			),
			'restSearchUrl'      => esc_url_raw( rest_url( 'buddynext/v1/search' ) ),
			'restNotifsUrl'      => esc_url_raw( rest_url( 'buddynext/v1/me/notifications?per_page=5' ) ),
			'restNotifsReadUrl'  => esc_url_raw( rest_url( 'buddynext/v1/me/notifications/read-all' ) ),
			'restUserUrl'        => esc_url_raw( rest_url( 'buddynext/v1/users/' ) ),
			'feedUrl'            => self::activity_url(),
			// Soft chime played by notifications/store.js maybePlaySound() when the
			// member has the "Play a sound" channel enabled. The asset previously
			// did not exist and this key was never injected, so the sound channel
			// was a dead toggle.
			'notifSoundUrl'      => defined( 'BUDDYNEXT_URL' ) ? esc_url_raw( BUDDYNEXT_URL . 'assets/sounds/notif.wav' ) : '',
			'navUrls'            => array(
				'feed'          => self::activity_url(),
				'members'       => self::people_url(),
				'spaces'        => self::spaces_url(),
				'notifications' => self::notifications_url(),
				'messages'      => self::messages_url(),
			),
			/**
			 * Whether the single-key shortcuts are active (n, /, g+f and friends).
			 *
			 * On by default: they cost nothing to ignore and readers who want them
			 * expect them. But a single unmodified keypress is a surprisingly
			 * strong claim on someone's keyboard - it fires for anyone who is not
			 * focused in a field, including assistive-technology users navigating
			 * by character, and on a site where the community is not the whole
			 * product an owner may simply not want them.
			 *
			 * A filter rather than a setting: this is a per-site preference an
			 * owner either holds or does not, and it does not deserve a control
			 * every other owner has to read past.
			 *
			 *     add_filter( 'buddynext_keyboard_shortcuts_enabled', '__return_false' );
			 *
			 * @param bool $enabled Whether to bind the shortcut handler.
			 */
			// Emitted as '1'/'0', NOT as a bool. wp_localize_script() casts every
			// value to a string, so `false` arrives in JS as the empty string ''
			// and a `!== false` test on the other side is never true - the filter
			// would return false, the handler would bind anyway, and the whole
			// option would be decorative. Caught by switching the filter on and
			// watching the shortcut still fire.
			'shortcuts'          => apply_filters( 'buddynext_keyboard_shortcuts_enabled', true ) ? '1' : '0',
			// Rollout master switch for client-side navigation. OFF until the
			// per-surface init() handlers are made nav-aware (Phase 3) and
			// browser-verified (Phase 5) — enabling client-nav before a surface
			// is hardened would let its imperative setup die after a swap (the
			// exact bug class the standard prevents). The navigate action is
			// wired and inert until this flips true. Filterable for staged
			// activation once surfaces are verified.
			'clientNav'          => $bn_client_nav,
			// Deny-list path prefixes for the client-side navigate action.
			// Routes matching these full-load instead of client-navigating
			// (rich editors + security-sensitive flows). Resolved server-side
			// because hub slugs are admin-configurable — the action cannot
			// assume fixed path segments. Default = client-nav (deny-list, not
			// allow-list), so new routes are fast by default.
			/**
			 * Client-nav deny-list: path prefixes that must FULL-LOAD instead of
			 * client-navigating. Routes here render in their own Interactivity
			 * router region (or are rich/secure flows), so the buddynext/main
			 * router cannot swap them in — a client-side swap would inject
			 * region-less HTML and break the page.
			 *
			 * Filterable so integrations whose surfaces live OUTSIDE buddynext/main
			 * (Career Board jobs/companies/resumes, Listora listings, Learnomy
			 * courses, Gamification) register their own bases — otherwise links to
			 * those pages break under client-nav. Each value is a path prefix or an
			 * array of prefixes; the navigate action full-loads any matching prefix.
			 *
			 * @param array<string,string|string[]> $deny Deny-list keyed by surface.
			 */
			'navDeny'            => apply_filters(
				'buddynext_client_nav_deny',
				array(
					'auth'        => wp_parse_url( self::auth_url(), PHP_URL_PATH ),
					'signup'      => wp_parse_url( self::signup_url(), PHP_URL_PATH ),
					'verify'      => wp_parse_url( self::verify_url(), PHP_URL_PATH ),
					'reset'       => wp_parse_url( self::reset_url(), PHP_URL_PATH ),
					'onboarding'  => wp_parse_url( self::onboarding_url(), PHP_URL_PATH ),
					'spaces'      => wp_parse_url( self::spaces_url(), PHP_URL_PATH ),
					'people'      => wp_parse_url( self::people_url(), PHP_URL_PATH ),
					// Partner-plugin surfaces (WPMediaVerse, Jetonomy) render in their
					// OWN router region, not buddynext/main, so they must FULL-LOAD.
					// Both bases are ADMIN-CONFIGURABLE, so resolve them from each
					// plugin's own config — never hardcode /media/ or /community/.
					'media'       => self::wpmediaverse_deny_paths(),
					'discussions' => self::jetonomy_deny_paths(),
				)
			),
			// Rich-route deny PATTERNS — sub-routes that must FULL-LOAD because they
			// host a rich editor / their own router region (NOT whole-surface bases,
			// which live in navDeny above). Owned here because PageRouter defines these
			// routes; emitted as JS-RegExp source strings tested against the path, so
			// the transport carries ZERO hardcoded route literals. Built from the live,
			// admin-configurable people/space bases so a renamed base stays accurate.
			'navDenyPatterns'    => array_values(
				array_filter(
					(array) apply_filters(
						'buddynext_client_nav_deny_patterns',
						array(
							// Profile edit — rich uploader + repeater fields.
							preg_quote( rtrim( (string) wp_parse_url( self::people_url(), PHP_URL_PATH ), '/' ), '/' ) . '/[^/]+/edit/?$',
							// Space settings / admin — cover-icon upload + forms.
							preg_quote( rtrim( (string) wp_parse_url( self::spaces_url(), PHP_URL_PATH ), '/' ), '/' ) . '/[^/]+/(settings|admin)/?$',
							// Single-post permalink — rich reply composer.
							'/p/\\d+/?$',
							// Membership checkout — Stripe Embedded Checkout mounts here.
							'/(checkout|membership/checkout)/?$',
						)
					),
					static fn( $p ): bool => is_string( $p ) && '' !== $p
				)
			),
			// Connect-request style. Default false = 1-click connect (Facebook).
			// When the owner turns on buddynext_connection_require_note, the
			// Connect button opens a note dialog (LinkedIn) and the note is shown
			// to the recipient in their connection-request inbox, next to Accept
			// and Decline. Read once here so every connect surface shares one
			// source of truth instead of threading the flag through each button's
			// data-wp-context.
			//
			// No delivery dependency any more. This used to be AND-ed with the
			// messaging engine being active, because the note was stored but never
			// rendered and a DM was the only way it reached anyone — so with the
			// engine off, turning the setting on asked members to write notes that
			// reached nobody (Basecamp 10185178801). The request inbox now renders
			// the note itself, so the note always has a reader and the setting
			// means what it says on every site (Basecamp 10244757451).
			'connectRequireNote' => '1' === (string) get_option( 'buddynext_connection_require_note', '0' ),
			// The owner's emoji-picker switch, for editors built in the browser (post
			// and comment edit) that have no server-rendered trigger to copy.
			'emojiPicker'        => (bool) get_option( 'buddynext_enable_emoji_picker', true ),
		);
		// Base config for the shared REST client module (@buddynext/rest-client).
		// Emitted on bn-shell-extras (always enqueued on every hub) so the
		// inline classic script runs before the deferred store modules read
		// window.buddynextRestData. restNonce is the fallback; it self-refreshes
		// via GET /auth/nonce when a 403 rest_cookie_invalid_nonce is hit.
		$bn_rest_data = array(
			'restBase'  => esc_url_raw( rest_url( 'buddynext/v1' ) ),
			'restNonce' => wp_create_nonce( 'wp_rest' ),
		);
		add_action(
			'wp_enqueue_scripts',
			static function () use ( $bn_shell_data, $bn_rest_data ): void {
				wp_localize_script( 'bn-shell-extras', 'bnShellData', $bn_shell_data );
				wp_localize_script( 'bn-shell-extras', 'buddynextRestData', $bn_rest_data );
			},
			20
		);

		// Client-side navigation swaps <main> without re-running this method, so
		// the destination hub's store module + CSS must already be present on the
		// page the user navigates FROM. When client-nav is active, load the
		// region-content union on every hub. Gated on the rollout flag so that
		// while client-nav is off the lighter per-hub enqueue below is unchanged.
		if ( (bool) apply_filters( 'buddynext_client_nav_enabled', false ) ) {
			foreach ( array( 'feed', 'profile', 'spaces', 'members', 'messages', 'notifications', 'search', 'hashtags', 'gamification', 'moderation', 'space-members' ) as $bn_union_feature ) {
				$assets->enqueue( $bn_union_feature );
			}
			// Explore reuses the feed store; only its stylesheet is separate.
			wp_enqueue_style( 'bn-explore' );
		}

		switch ( $hub ) {
			case 'feed':
				$assets->enqueue( 'feed' );
				// Account-status (the viewer's own moderation standing) reuses the
				// moderation stylesheet for its banner + detail-row chrome and the
				// moderation Interactivity store for the appeal-submission form.
				if ( 'account-status' === (string) get_query_var( 'bn_feed_section', '' ) ) {
					$assets->enqueue( 'moderation' );
				}
				// Explore is BuddyNext's signature discovery surface — its own
				// stylesheet (bn-explore.css) so the masonry grid + varied cards
				// evolve independently of the activity feed (bn-feed.css).
				if ( 'explore' === (string) get_query_var( 'bn_activity_action', '' ) ) {
					wp_enqueue_style( 'bn-explore' );
				}
				// Hashtag feed additionally needs the hashtag store module.
				if ( 'hashtag' === (string) get_query_var( 'bn_activity_action', '' ) ) {
					$assets->enqueue( 'hashtags' );
				}
				// Search results live under the activity hub
				// (/activity/search/) — pull in the search store so
				// the date/sort filters, `/` keyboard shortcut, and
				// recent-searches panel hydrate.
				if ( 'search' === (string) get_query_var( 'bn_activity_action', '' ) ) {
					$assets->enqueue( 'search' );
				}
				// Leaderboard lives under the activity hub (/activity/leaderboard/)
				// — load the gamification bundle so the board styles + period
				// tabs hydrate.
				if ( 'leaderboard' === (string) get_query_var( 'bn_activity_action', '' ) ) {
					$assets->enqueue( 'gamification' );
				}
				break;

			case 'post':
				// Single-post permalink page reuses the feed bundle — post cards,
				// composer (for the reply form), and the share modal are all
				// driven by the feed Interactivity store.
				$assets->enqueue( 'feed' );
				break;

			case 'people':
				// Single-profile view/edit vs. member directory. Gate on the
				// user-slug query var, not $context['user_id'] — the own-profile
				// edit route (/members/{slug}/edit/) resolves to the current user
				// and leaves $context['user_id'] empty, which previously dropped
				// bn-profile.css and left the entire edit hero (.bn-ep-* avatar,
				// cover, and field chrome) unstyled.
				if ( '' !== (string) get_query_var( 'bn_user_slug', '' ) ) {
					$assets->enqueue( 'profile' );
					// Not only CSS: the feed module owns the profile Share button
					// (buddynext/share-modal) and, on the activity tab, the post-card
					// react/comment/share/bookmark actions. Verified 2026-08-04 — a
					// profile renders a live share-modal island with zero post-cards,
					// so bn-feed.js is a behavioural dependency here, not just styling.
					$assets->enqueue( 'feed' );
					$assets->enqueue( 'media-upload' ); // Owner-only upload composer on the Media tab.
					$assets->enqueue( 'media-albums' ); // Media | Albums sub-nav + albums UI.
					// Followers / Following / Connections render as in-page tabs in
					// the profile shell (parts/member-grid.php, server-rendered and
					// toggled client-side), so the shared member cards are always in
					// the DOM. Always load bn-members.css (grid + card-action styling)
					// and the @buddynext/members store (card follow/connect + overflow
					// menus) so the panels are never unstyled.
					$assets->enqueue( 'members' );
					// The Files tab renders BuddyNext's own document drive + the
					// single-document reader (bn-space-files.css + the
					// @buddynext/space-files preview island), same as the space
					// Files tab. Scoped to the files action so no other profile
					// tab pays for it.
					if ( 'files' === (string) get_query_var( 'bn_profile_action', '' ) ) {
						$assets->enqueue( 'space-files' );
						// The Files-tab uploader (drag/click a document straight into
						// this drive) is its own small module beside the reader island.
						$assets->enqueue( 'file-upload' );
					}
				} else {
					$assets->enqueue( 'members' );
				}
				break;

			case 'spaces':
				$assets->enqueue( 'spaces' );
				// Not only CSS: a space feed runs the FULL feed module —
				// buddynext/post-card, post-composer and share-modal islands are
				// live in-space with react/comment/share/compose all wired
				// (verified 2026-08-04). bn-feed.js is a behavioural dependency on
				// space pages, identical to the activity hub.
				$assets->enqueue( 'feed' );
				// Cover/icon uploads on the settings sub-route POST directly to the
				// REST API (ImageStorageService) — no wp.media / attachment picker.
				$space_action_v = (string) get_query_var( 'bn_space_action', '' );
				// Space moderation sub-page reuses the buddynext/moderation store
				// for its report-action buttons (dismiss/warn/remove/remove-from-
				// space), so the module must load here too — the spaces store does
				// not define those actions.
				if ( 'moderation' === $space_action_v ) {
					$assets->enqueue( 'moderation' );
				}
				// The members sub-view AND the settings "Members" panel render
				// Remove / Change-role / Ban / Invite buttons bound to the
				// buddynext/space-members store, so that module must load on both —
				// without it the buttons render but never hydrate.
				$bn_space_tab = isset( $_GET['bn_tab'] ) ? sanitize_key( wp_unslash( $_GET['bn_tab'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				if ( in_array( $space_action_v, array( 'members', 'settings' ), true ) || 'members' === $bn_space_tab ) {
					$assets->enqueue( 'space-members' );
				}
				// The space Media tab renders the SAME gallery template as a
				// profile, so it needs the same two modules. Without them the
				// Media | Albums toggle and the upload dropzone are in the DOM but
				// never hydrate: the buttons do nothing and the grid stays empty,
				// which is exactly how the tab looked before this line existed.
				if ( 'media' === $space_action_v || 'media' === $bn_space_tab ) {
					$assets->enqueue( 'media-upload' );
					$assets->enqueue( 'media-albums' );
				}
				// The space Files tab is a server-rendered document-drive browser
				// (no store) — it needs only its stylesheet, keyed on the action.
				// Space Leaderboard tab renders the shared leaderboard template.
				if ( 'leaderboard' === $space_action_v || 'leaderboard' === $bn_space_tab ) {
					$assets->enqueue( 'gamification' );
				}
				if ( 'files' === $space_action_v || 'files' === $bn_space_tab ) {
					$assets->enqueue( 'space-files' );
					// The Files-tab uploader (drag/click a document straight into this
					// space drive) rides beside the reader island.
					$assets->enqueue( 'file-upload' );
				}
				// The settings "Custom fields" panel saves registered space fields
				// over REST via the buddynext/space-fields store.
				if ( 'settings' === $space_action_v ) {
					$assets->enqueue( 'space-fields' );
				}
				// Localize the spaces URL base + i18n so the spaces store can
				// rebuild URLs without reloading the page (reactive directory,
				// create-space redirect target). Deferred to wp_enqueue_scripts
				// for the same reason as bnShellData above — bn-shell-extras is
				// not registered yet at template_redirect, so an inline script
				// attached now would be dropped.
				$bn_spaces_data = wp_json_encode(
					array(
						'spaceUrlBase' => esc_url_raw( self::spaces_url() . '__slug__/' ),
						'directoryUrl' => esc_url_raw( self::spaces_url() ),
						'restNonce'    => wp_create_nonce( 'wp_rest' ),
						'restUrl'      => esc_url_raw( rest_url( 'buddynext/v1' ) ),
					)
				);
				add_action(
					'wp_enqueue_scripts',
					static function () use ( $bn_spaces_data ): void {
						wp_add_inline_script(
							'bn-shell-extras',
							'window.bnSpaces = window.bnSpaces || ' . $bn_spaces_data . ';',
							'before'
						);
					},
					20
				);
				break;

			case 'messages':
				$assets->enqueue( 'messages' );
				break;

			case 'notifications':
				$assets->enqueue( 'notifications' );
				break;

			case 'settings':
				// Relocated account/privacy/appearance sections reuse the profile
				// editor's `.bn-ep-*` styles, plus the shared settings-tab chrome.
				$assets->enqueue( 'profile' );
				$assets->enqueue( 'settings' );

				// The preferences form's own store. This used to live in the
				// `notifications` case gated on bn_notif_section === 'prefs', with a
				// comment already admitting "the prefs page is the Settings hub's
				// Notifications tab" — the intent was right and the routing was not.
				if ( 'notifications' === (string) get_query_var( 'bn_settings_section', '' ) ) {
					$assets->enqueue( 'notification-prefs' );
				}
				break;

			case 'auth':
				$assets->enqueue( 'auth' );
				$auth_action = (string) get_query_var( 'bn_auth_action', '' );
				switch ( $auth_action ) {
					case 'signup':
					case 'complete':
						// The finish-signup form reuses the signup store: same field
						// collection, same inline 422 handling, different endpoint.
						wp_enqueue_script_module( '@buddynext/auth-signup' );
						break;
					case 'verify':
						wp_enqueue_script_module( '@buddynext/auth-verify' );
						break;
					case 'reset':
						wp_enqueue_script_module( '@buddynext/auth-reset' );
						break;
					case 'connect-app':
						wp_enqueue_script_module( '@buddynext/auth-connect-app' );
						break;
					case 'login':
					default:
						wp_enqueue_script_module( '@buddynext/auth-login' );
						break;
				}
				break;

			case 'community_admin':
				// The panel's .bn-ca-* chrome lives in bn-moderation.css and its
				// Appeals approve/deny controls run on the buddynext/moderation
				// store — the same assets the [buddynext_community_admin] shortcode
				// enqueues via enqueue_shell( 'moderation' ). Without this the
				// routed hub renders the panel unstyled.
				$assets->enqueue( 'moderation' );
				// The Members view's role controls run on the buddynext/community-admin store.
				$assets->enqueue( 'community-admin' );
				break;

			case 'onboarding':
				$assets->enqueue( 'onboarding' );
				break;
		}
	}

	/**
	 * Resolve the WPMediaVerse client-nav deny-list paths.
	 *
	 * WPMediaVerse renders its surfaces in its OWN Interactivity router region,
	 * so links to them must full-load (not client-swap into buddynext/main). BN's
	 * only WPMediaVerse nav target is the admin-mapped Explore Media page (option
	 * mvs_page_explore) — resolved from config so a renamed page still denies it —
	 * plus the /media/ rewrite base for any media-item permalink in BN content.
	 *
	 * @return string[] Path prefixes that must full-load (empty when MVS inactive).
	 */
	private static function wpmediaverse_deny_paths(): array {
		if ( ! class_exists( '\\WPMediaVerse\\Core\\Plugin' ) ) {
			return array();
		}
		// BN links to ONE WPMediaVerse surface — the Explore Media page (the Media
		// nav tab). My Media / Upload are not BN nav targets (BN renders its own
		// media tab on the member profile + uploads via its composer), so they are
		// deliberately not denied. The /media/ rewrite base is kept so a media-item
		// permalink surfaced in BN content still full-loads.
		$paths      = array( '/media/' );
		$explore_id = (int) get_option( 'mvs_page_explore', 0 );
		if ( $explore_id > 0 ) {
			$bn_path = wp_parse_url( (string) get_permalink( $explore_id ), PHP_URL_PATH );
			if ( is_string( $bn_path ) && '' !== $bn_path ) {
				$paths[] = $bn_path;
			}
		}
		return array_values( array_unique( array_filter( $paths ) ) );
	}

	/**
	 * Resolve the Jetonomy client-nav deny-list paths.
	 *
	 * Jetonomy renders in its own router region under an admin-configurable
	 * Community Base URL (default /community/); read it from Jetonomy's own
	 * base_url() so a renamed base is still denied.
	 *
	 * @return string[] Path prefixes that must full-load (empty when Jetonomy inactive).
	 */
	private static function jetonomy_deny_paths(): array {
		if ( ! function_exists( 'Jetonomy\\base_url' ) ) {
			return array();
		}
		$bn_path = wp_parse_url( (string) \Jetonomy\base_url(), PHP_URL_PATH );
		return ( is_string( $bn_path ) && '' !== $bn_path ) ? array( $bn_path ) : array( '/community/' );
	}

	/**
	 * Build the template context array for the current hub request.
	 *
	 * Resolves URL-segment query vars (user slugs, space slugs, conversation
	 * IDs) into the scalar values each template expects as local variables.
	 *
	 * @param string $hub The active bn_hub query var value.
	 * @return array<string,mixed>
	 */
	private function build_hub_context( string $hub ): array {
		global $wpdb;

		$context = array();

		switch ( $hub ) {
			case 'people':
				$user_slug = (string) get_query_var( 'bn_user_slug', '' );
				if ( '' !== $user_slug ) {
					// resolve_user() honours a member's custom bn_profile_slug
					// (then user-{id}, then user_nicename); get_user_by('slug')
					// alone only matches user_nicename, so a custom profile URL
					// would soft-404 to the members directory.
					$user               = $this->resolve_user( $user_slug );
					$context['user_id'] = $user instanceof WP_User ? (int) $user->ID : 0;
				}
				$context['profile_action'] = (string) get_query_var( 'bn_profile_action', '' );
				break;

			case 'spaces':
				$space_slug = (string) get_query_var( 'bn_space_slug', '' );
				if ( '' !== $space_slug ) {
					// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
					$space_id = (int) $wpdb->get_var(
						$wpdb->prepare(
							"SELECT id FROM {$wpdb->prefix}bn_spaces WHERE slug = %s LIMIT 1",
							$space_slug
						)
					);
					// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
					$context['space_id'] = $space_id;
				}
				$context['space_slug']   = $space_slug;
				$context['space_action'] = (string) get_query_var( 'bn_space_action', '' );
				break;

			case 'messages':
				$context['conv_id']    = (int) get_query_var( 'bn_conv_id', 0 );
				$context['msg_action'] = (string) get_query_var( 'bn_msg_action', '' );
				break;

			case 'feed':
				$context['activity_action'] = (string) get_query_var( 'bn_activity_action', '' );
				$context['hashtag']         = \BuddyNext\Hashtags\HashtagService::slug_from_request();
				$context['feed_section']    = (string) get_query_var( 'bn_feed_section', '' );
				break;

			case 'post':
				$context['post_id'] = (int) get_query_var( 'bn_post_id', 0 );
				break;
		}

		return $context;
	}

	/**
	 * Register the feed hub's rewrite rules (activity routes + the /me/ sections).
	 *
	 * The feed hub owns both the activity routes (home / explore / hashtag /
	 * search / leaderboard, plus the legacy /search/ redirect) and the personal
	 * /me/bookmarks + /me/account-status sections, so its descriptor callback
	 * registers both. (The single-post /p/{id}/ route is not a hub — it stays a
	 * direct call in register_rewrites().)
	 *
	 * @return void
	 */
	public static function register_feed_rules(): void {
		self::register_activity_rules();
		self::register_bookmarks_rules();
	}

	/**
	 * Resolve the feed hub template from its sub-route query vars.
	 *
	 * @param string $hub The bn_hub value (always 'feed' here).
	 * @return string|null
	 */
	public static function resolve_feed_template( string $hub ): ?string {
		unset( $hub );
		$section = (string) get_query_var( 'bn_feed_section', '' );
		if ( 'bookmarks' === $section ) {
			return 'feed/bookmarks.php';
		}
		if ( 'account-status' === $section ) {
			return 'moderation/account-status.php';
		}
		$action = (string) get_query_var( 'bn_activity_action', '' );
		switch ( $action ) {
			case 'explore':
				return 'feed/explore.php';
			case 'hashtag':
				return 'hashtags/feed.php';
			case 'search':
				return 'search/results.php';
			case 'leaderboard':
				return 'gamification/leaderboard.php';
			default:
				return 'feed/home.php';
		}
	}

	/**
	 * Resolve the people (members) hub template.
	 *
	 * @param string $hub The bn_hub value (always 'people' here).
	 * @return string|null
	 */
	public static function resolve_people_template( string $hub ): ?string {
		unset( $hub );
		$user_slug = (string) get_query_var( 'bn_user_slug', '' );
		if ( '' !== $user_slug ) {
			$profile_action = (string) get_query_var( 'bn_profile_action', '' );
			switch ( $profile_action ) {
				case 'edit':
					return 'profile/edit.php';
				default:
					// `media` (and any other profile action without a dedicated
					// template) opens the profile view; view.php deep-links the
					// matching tab from bn_profile_action.
					return 'profile/view.php';
			}
		}
		return 'directory/members.php';
	}

	/**
	 * Where a visitor must go instead of this template, or '' to render it.
	 *
	 * Decided here because a template runs after the page has started printing: a
	 * redirect from inside one does nothing, and its exit leaves a blank page.
	 *
	 * @param string $template Template path relative to templates/.
	 * @return string URL, or '' when the template should render.
	 */
	public static function pre_output_redirect( string $template ): string {
		if ( 'profile/edit.php' === $template && ! is_user_logged_in() ) {
			global $wp;
			return self::login_url( home_url( user_trailingslashit( (string) ( $wp->request ?? '' ) ) ) );
		}

		// A result link (bn_verified, bn_email_changed) always shows.
		if ( 'auth/verify.php' !== $template || isset( $_GET['bn_verified'] ) || isset( $_GET['bn_email_changed'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return '';
		}

		// Nothing is mailed while verification is not required, so "check your inbox"
		// would be a dead end.
		if ( ! \BuddyNext\Auth\VerificationService::is_required() ) {
			return self::activity_url();
		}

		$user_id = get_current_user_id();
		if ( $user_id > 0 ) {
			return get_user_meta( $user_id, 'buddynext_email_verified', true ) ? self::activity_url() : '';
		}

		// A guest who just signed up has the address in the link; nobody else has an
		// inbox to check.
		return empty( $_GET['email'] ) ? self::login_url( '' ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	}

	/**
	 * Resolve the spaces hub template.
	 *
	 * @param string $hub The bn_hub value (always 'spaces' here).
	 * @return string|null
	 */
	public static function resolve_spaces_template( string $hub ): ?string {
		unset( $hub );
		$space_slug = (string) get_query_var( 'bn_space_slug', '' );
		if ( '' !== $space_slug ) {
			$space_action = (string) get_query_var( 'bn_space_action', '' );
			switch ( $space_action ) {
				case 'members':
					return 'spaces/members.php';
				case 'moderation':
					return 'spaces/moderation.php';
				case 'settings':
					return 'spaces/settings.php';
				case 'admin':
					return 'spaces/admin.php';
				default:
					// feed / about / media (+ any in-page integration tab) render
					// the space home, which reads bn_space_action for the active
					// tab. Members + Moderation keep their richer standalone pages.
					return 'spaces/home.php';
			}
		}
		return 'spaces/directory.php';
	}

	/**
	 * Resolve the messages hub template.
	 *
	 * @param string $hub The bn_hub value (always 'messages' here).
	 * @return string|null
	 */
	public static function resolve_messages_template( string $hub ): ?string {
		unset( $hub );
		$conv_id    = (int) get_query_var( 'bn_conv_id', 0 );
		$msg_action = (string) get_query_var( 'bn_msg_action', '' );
		if ( $conv_id > 0 ) {
			return 'messages/thread.php';
		}
		if ( 'requests' === $msg_action ) {
			return 'messages/requests.php';
		}
		return 'messages/list.php';
	}

	/**
	 * Resolve the notifications hub template.
	 *
	 * @param string $hub The bn_hub value (always 'notifications' here).
	 * @return string|null
	 */
	public static function resolve_notifications_template( string $hub ): ?string {
		unset( $hub );
		// No prefs branch: the preferences form is the Settings hub's
		// Notifications tab and renders settings/notifications.php.
		return 'notifications/index.php';
	}

	/**
	 * Resolve the auth hub template.
	 *
	 * @param string $hub The bn_hub value (always 'auth' here).
	 * @return string|null
	 */
	public static function resolve_auth_template( string $hub ): ?string {
		unset( $hub );
		$auth_action = (string) get_query_var( 'bn_auth_action', '' );
		switch ( $auth_action ) {
			case 'signup':
				return 'auth/signup.php';
			case 'complete':
				return 'auth/complete.php';
			case 'verify':
				return 'auth/verify.php';
			case 'reset':
				return 'auth/reset.php';
			case 'connect-app':
				return 'auth/connect-app.php';
			case 'login':
			default:
				return 'auth/login.php';
		}
	}

	/**
	 * Resolve the onboarding hub template.
	 *
	 * @param string $hub The bn_hub value (always 'onboarding' here).
	 * @return string|null
	 */
	public static function resolve_onboarding_template( string $hub ): ?string {
		unset( $hub );
		return 'onboarding/index.php';
	}

	/**
	 * Map a hub + active sub-action query vars to a relative template path.
	 *
	 * Returns null when the hub value is not recognised, which causes
	 * dispatch_hub_template() to fall through and let WordPress handle the
	 * request normally (e.g. during unit tests or misconfigured setups).
	 *
	 * @param string $hub The bn_hub query var value.
	 * @return string|null Relative path without extension, e.g. 'feed/home'.
	 */
	private function resolve_hub_template( string $hub ): ?string {
		// Non-hub routes without a descriptor resolve here: the single-post
		// permalink and the settings sub-tabs (post folds into feed; settings gets
		// a descriptor — plan Phase 4). Every
		// hub, core or addon, resolves through its descriptor's resolve_template
		// callback in the default branch, so there is one path.
		switch ( $hub ) {
			case 'post':
				return 'feed/single-post.php';

			case 'settings':
				$settings_section = (string) get_query_var( 'bn_settings_section', '' );
				if ( ! in_array( $settings_section, array( 'account', 'privacy', 'appearance', 'notifications' ), true ) ) {
					$settings_section = 'account';
				}
				return 'settings/' . $settings_section . '.php';

			default:
				$bn_descriptor = HubRegistry::instance()->get( $hub );
				if ( null !== $bn_descriptor && is_callable( $bn_descriptor->resolve_template ) ) {
					return ( $bn_descriptor->resolve_template )( $hub );
				}
				return null;
		}
	}

	// ── Rewrite registration ──────────────────────────────────────────────────

	/**
	 * Register all rewrite tags and hub rewrite rules.
	 *
	 * Called on the 'init' action. Specific patterns are always registered
	 * before catch-all patterns so WordPress matches them first ('top' priority).
	 *
	 * @return void
	 */
	public function register_rewrites(): void {
		// ── Rewrite tags ──────────────────────────────────────────────────────
		add_rewrite_tag( '%bn_hub%', '([a-z]+)' );
		add_rewrite_tag( '%bn_activity_action%', '([^/]*)' );
		add_rewrite_tag( '%bn_hashtag%', '([^/]+)' );
		add_rewrite_tag( '%bn_user_slug%', '([^/]+)' );
		add_rewrite_tag( '%bn_profile_action%', '([^/]*)' );
		// A third profile path segment for a tab that addresses one entity by a
		// clean URL — today the Files tab's document view
		// (/members/{slug}/files/{id}/), mirroring %bn_space_sub% for spaces.
		add_rewrite_tag( '%bn_profile_sub%', '([^/]+)' );
		add_rewrite_tag( '%bn_space_slug%', '([^/]+)' );
		add_rewrite_tag( '%bn_space_action%', '([^/]*)' );
		// A third path segment for a tab that addresses a single entity by a clean
		// URL — today the Files tab's document view (/spaces/{slug}/files/{id}/).
		// Generic on purpose so any tab can adopt one without a new rule.
		add_rewrite_tag( '%bn_space_sub%', '([^/]+)' );
		add_rewrite_tag( '%bn_conv_id%', '([0-9]+)' );
		add_rewrite_tag( '%bn_msg_action%', '([^/]*)' );
		add_rewrite_tag( '%bn_auth_action%', '([a-z-]+)' );
		add_rewrite_tag( '%bn_settings_section%', '([a-z-]+)' );
		add_rewrite_tag( '%bn_post_id%', '([0-9]+)' );
		add_rewrite_tag( '%bn_feed_section%', '([a-z-]+)' );
		add_rewrite_tag( '%bn_legacy_search%', '([01])' );

		// Non-hub routes that have no descriptor: single-post permalink and the
		// settings sub-tabs. These stay explicit until they gain their own
		// descriptors (post folds into feed; settings gets one — plan Phase 4).
		self::register_post_rules();
		self::register_settings_rules();

		// Every hub — core and addon — registers its own rewrite rules through
		// its descriptor's register_rules callback. Core hubs now ride the exact
		// same seam an addon does (CoreHubs wires register_feed_rules,
		// register_people_rules, … onto their descriptors), so there is one path,
		// not a parallel hardcoded call list that could drift.
		foreach ( HubRegistry::instance()->all() as $bn_hub ) {
			if ( is_callable( $bn_hub->register_rules ) ) {
				( $bn_hub->register_rules )();
			}
		}
	}

	/**
	 * Register Activity hub rewrite rules.
	 *
	 * @return void
	 */
	public static function register_activity_rules(): void {
		$a = self::hub_slug( 'buddynext_slug_activity', 'activity' );

		add_rewrite_rule(
			'^' . preg_quote( $a, '/' ) . '/explore/?$',
			'index.php?bn_hub=feed&bn_activity_action=explore',
			'top'
		);
		add_rewrite_rule(
			'^' . preg_quote( $a, '/' ) . '/hashtag/([^/]+)/?$',
			'index.php?bn_hub=feed&bn_activity_action=hashtag&bn_hashtag=$matches[1]',
			'top'
		);
		add_rewrite_rule(
			'^' . preg_quote( $a, '/' ) . '/search/?$',
			'index.php?bn_hub=feed&bn_activity_action=search',
			'top'
		);
		add_rewrite_rule(
			'^' . preg_quote( $a, '/' ) . '/leaderboard/?$',
			'index.php?bn_hub=feed&bn_activity_action=leaderboard',
			'top'
		);
		add_rewrite_rule(
			'^' . preg_quote( $a, '/' ) . '/?$',
			'index.php?bn_hub=feed',
			'top'
		);

		// Legacy /search/ → canonical /activity/search/. Search lives under the
		// activity hub; this bare top-level rule catches bookmarks and hand-added
		// nav-menu links so they 301 to the real surface instead of 404ing. The
		// redirect (with ?q= preserved) is issued in dispatch_hub_template().
		add_rewrite_rule(
			'^search/?$',
			'index.php?bn_legacy_search=1',
			'top'
		);
	}

	/**
	 * Register single-post permalink rule.
	 *
	 * /p/{id}/ resolves to the post hub, which renders a dedicated single-post
	 * page with breadcrumb, full post card, OG meta tags, and expanded comment
	 * thread. The short /p/ slug intentionally avoids the activity-hub prefix
	 * so the URL stays compact for sharing.
	 *
	 * @return void
	 */
	private function register_post_rules(): void {
		add_rewrite_rule(
			'^p/([0-9]+)/?$',
			'index.php?bn_hub=post&bn_post_id=$matches[1]',
			'top'
		);
	}

	/**
	 * Register the personal /me/ section rewrite rules.
	 *
	 * /me/bookmarks/ resolves to the feed hub's bookmarks section (the viewer's
	 * saved-post list); /me/account-status/ resolves to the account-status
	 * section (the viewer's own moderation standing — suspensions, strikes,
	 * warnings, appeals). Both are login-gated upstream in
	 * dispatch_hub_template() via $guarded_feed_sections.
	 *
	 * @return void
	 */
	public static function register_bookmarks_rules(): void {
		add_rewrite_rule(
			'^me/bookmarks/?$',
			'index.php?bn_hub=feed&bn_feed_section=bookmarks',
			'top'
		);
		add_rewrite_rule(
			'^me/account-status/?$',
			'index.php?bn_hub=feed&bn_feed_section=account-status',
			'top'
		);
	}

	/**
	 * Register People hub rewrite rules.
	 *
	 * @return void
	 */
	public static function register_people_rules(): void {
		$p = self::hub_slug( 'buddynext_slug_people', 'members' );

		// WordPress-style pagination, the same /page/N/ shape every archive uses:
		// /members/page/N/ and any paginated profile tab /members/{slug}/{tab}/page/N/.
		// Registered first so "page" is never read as a username (as core does
		// for /author/page/N/). core's redirect_canonical() sends ?paged=N here.
		add_rewrite_rule(
			'^' . preg_quote( $p, '/' ) . '/page/([0-9]+)/?$',
			'index.php?bn_hub=people&paged=$matches[1]',
			'top'
		);
		add_rewrite_rule(
			'^' . preg_quote( $p, '/' ) . '/([^/]+)/([^/]+)/page/([0-9]+)/?$',
			'index.php?bn_hub=people&bn_user_slug=$matches[1]&bn_profile_action=$matches[2]&paged=$matches[3]',
			'top'
		);

		// Generic profile sub-route: ANY tab slug becomes a pretty URL
		// (/members/{slug}/{tab}/). Replaces the per-action rules so core tabs
		// (edit, connections, followers, following, media, badges, replies,
		// likes, about, discussions) AND integration tabs (portfolio, …) all
		// deep-link without a ?tab= query arg. resolve_hub_template() sends
		// 'edit' to the edit template; every other action renders the profile
		// view, which activates the matching tab from bn_profile_action.
		// Three-segment tab entity: /members/{slug}/files/{doc_id}/ deep-links the
		// Files tab's single-document view. Registered BEFORE the two-segment rule
		// so /members/x/files/882/ is not swallowed as a two-segment match.
		add_rewrite_rule(
			'^' . preg_quote( $p, '/' ) . '/([^/]+)/files/([^/]+)/?$',
			'index.php?bn_hub=people&bn_user_slug=$matches[1]&bn_profile_action=files&bn_profile_sub=$matches[2]',
			'top'
		);
		add_rewrite_rule(
			'^' . preg_quote( $p, '/' ) . '/([^/]+)/([^/]+)/?$',
			'index.php?bn_hub=people&bn_user_slug=$matches[1]&bn_profile_action=$matches[2]',
			'top'
		);
		add_rewrite_rule(
			'^' . preg_quote( $p, '/' ) . '/([^/]+)/?$',
			'index.php?bn_hub=people&bn_user_slug=$matches[1]',
			'top'
		);
		// There is deliberately NO /members/{type-slug}/ rule.
		//
		// One lived here, registered 'bottom', with a comment claiming the
		// user-slug rules took precedence and that bn_member_type was only stored
		// "when no user was resolved". Rewrite rules do not work that way: they
		// match on the PATTERN, not on whether the capture resolves to anything.
		// The 'top' rule directly above has the identical shape, so it always won
		// and bn_member_type was never populated — the rule never appeared in the
		// generated rewrite_rules option at all. /members/staff/ was therefore
		// handled as a profile URL for a member named "staff", which is exactly
		// why it rendered blank.
		//
		// The pretty form cannot be made to work: /members/{type}/ is
		// indistinguishable from /members/{username}/, and usernames must win.
		// Member-type filtering is the ?type= query argument, which the directory
		// already reads and PageRouter::member_type_url() already emits.
		add_rewrite_rule(
			'^' . preg_quote( $p, '/' ) . '/?$',
			'index.php?bn_hub=people',
			'top'
		);
	}

	/**
	 * Register Spaces hub rewrite rules.
	 *
	 * @return void
	 */
	/**
	 * Whitelist the spaces-directory scope query vars so the pretty /spaces/mine/
	 * rewrite rules below can pass them through (WP strips unknown vars).
	 *
	 * @param array<int,string> $vars Registered public query vars.
	 * @return array<int,string>
	 */
	public function register_directory_query_vars( array $vars ): array {
		$vars[] = 'bn_scope';
		$vars[] = 'bn_membership';
		foreach ( HubRegistry::instance()->all() as $bn_hub ) {
			foreach ( $bn_hub->query_vars as $bn_qv ) {
				$vars[] = $bn_qv;
			}
		}
		return $vars;
	}

	/**
	 * Register Spaces hub rewrite rules (directory, /spaces/mine/ views, and the
	 * generic /spaces/{slug}/{action}/ space routes).
	 *
	 * @return void
	 */
	public static function register_spaces_rules(): void {
		$s = self::hub_slug( 'buddynext_slug_spaces', 'spaces' );

		// WordPress-style directory pagination: /spaces/page/N/. First, so "page"
		// is not read as a space slug.
		add_rewrite_rule(
			'^' . preg_quote( $s, '/' ) . '/page/([0-9]+)/?$',
			'index.php?bn_hub=spaces&paged=$matches[1]',
			'top'
		);
		// Pages of the in-space search on the Feed tab: /spaces/{slug}/feed/page/N/.
		// Only the Feed tab numbers its pages (Members pages by cursor), so only it
		// gets a page rule - and with it core's ?paged redirect (see
		// keep_paged_query_without_page_route()).
		add_rewrite_rule(
			'^' . preg_quote( $s, '/' ) . '/([^/]+)/feed/page/([0-9]+)/?$',
			'index.php?bn_hub=spaces&bn_space_slug=$matches[1]&bn_space_action=feed&paged=$matches[2]',
			'top'
		);

		// Pretty "My Spaces" directory views: /spaces/mine/ (sectioned managed +
		// joined) and /spaces/mine/managed|joined/ (one bucket, paginated). Added
		// No dedicated /spaces/mine/ rule any more. It matched BEFORE the generic
		// {slug} rules and set bn_scope directly, bypassing slug resolution
		// entirely — which is why a space slugged "mine" could never be opened. The
		// generic rules below capture it now and parse_query decides: a real space
		// wins, and only an unclaimed word falls back to the My-Spaces view. Same
		// URLs, one code path, entity first.

		// One generic rule for every space sub-route: /spaces/{slug}/{action}/.
		// The dispatcher (get_template_for) routes by action — content tabs
		// (feed/members/about/media/moderation) all render spaces/home.php so the
		// space nav is one consistent clean-URL surface; settings/admin keep their
		// own config screens. Any action slug (incl. integration tabs) is captured.
		// A tab that addresses one entity by a clean URL: /spaces/{slug}/{action}/{sub}/.
		// Anchored, so it never overlaps the two-segment tab rule below. The tab's
		// render callback reads bn_space_sub (the Files tab treats it as a document id).
		add_rewrite_rule(
			'^' . preg_quote( $s, '/' ) . '/([^/]+)/([^/]+)/([^/]+)/?$',
			'index.php?bn_hub=spaces&bn_space_slug=$matches[1]&bn_space_action=$matches[2]&bn_space_sub=$matches[3]',
			'top'
		);
		add_rewrite_rule(
			'^' . preg_quote( $s, '/' ) . '/([^/]+)/([^/]+)/?$',
			'index.php?bn_hub=spaces&bn_space_slug=$matches[1]&bn_space_action=$matches[2]',
			'top'
		);
		add_rewrite_rule(
			'^' . preg_quote( $s, '/' ) . '/([^/]+)/?$',
			'index.php?bn_hub=spaces&bn_space_slug=$matches[1]',
			'top'
		);
		add_rewrite_rule(
			'^' . preg_quote( $s, '/' ) . '/?$',
			'index.php?bn_hub=spaces',
			'top'
		);
	}

	/**
	 * Register Messages hub rewrite rules.
	 *
	 * @return void
	 */
	public static function register_messages_rules(): void {
		$m = self::hub_slug( 'buddynext_slug_messages', 'messages' );

		add_rewrite_rule(
			'^' . preg_quote( $m, '/' ) . '/requests/?$',
			'index.php?bn_hub=messages&bn_msg_action=requests',
			'top'
		);
		add_rewrite_rule(
			'^' . preg_quote( $m, '/' ) . '/([0-9]+)/?$',
			'index.php?bn_hub=messages&bn_conv_id=$matches[1]',
			'top'
		);
		add_rewrite_rule(
			'^' . preg_quote( $m, '/' ) . '/?$',
			'index.php?bn_hub=messages',
			'top'
		);
	}

	/**
	 * Register Notifications hub rewrite rules.
	 *
	 * @return void
	 */
	public static function register_notifications_rules(): void {
		$n = self::hub_slug( 'buddynext_slug_notifications', 'notifications' );

		// WordPress-style pages of the inbox: /notifications/page/N/.
		add_rewrite_rule(
			'^' . preg_quote( $n, '/' ) . '/page/([0-9]+)/?$',
			'index.php?bn_hub=notifications&paged=$matches[1]',
			'top'
		);

		// /notifications/preferences/ — the legacy alias. It resolves to the SETTINGS
		// hub now, like /settings/notifications/, so the old URL keeps working while
		// `bn_notif_section=prefs` ceases to exist anywhere. Leaving it pointing at
		// this hub would have kept the second code path alive for one route — which
		// is exactly the shape that produced the bug this card removes.
		add_rewrite_rule(
			'^' . preg_quote( $n, '/' ) . '/preferences/?$',
			'index.php?bn_hub=settings&bn_settings_section=notifications',
			'top'
		);

		// NOTE: /settings/notifications/ is NOT registered here any more. It is a
		// Settings tab and now resolves through register_settings_rules() like its
		// three siblings. Routing it through this hub is what made the sidebar
		// surface fall back to `notifications` and fill a preferences form's right
		// column with Quick filters / By type / Unread only — controls that filter a
		// list the page does not have.
		add_rewrite_rule(
			'^' . preg_quote( $n, '/' ) . '/?$',
			'index.php?bn_hub=notifications',
			'top'
		);
	}

	/**
	 * Register the Settings hub rewrite rules.
	 *
	 * The Settings hub is a tabbed home for per-user preferences. All four tabs —
	 * account, privacy, appearance and notifications — resolve here, through the
	 * same loop, to `bn_hub=settings`. `/settings/` defaults to the Account tab.
	 *
	 * Notifications used to be the exception, routed through the notifications hub
	 * as `bn_notif_section=prefs`. That mismatch generated a real bug rather than
	 * merely looking untidy: anything keying off the hub got the wrong answer for
	 * this one tab, and the sidebar surface did exactly that.
	 *
	 * @return void
	 */
	private function register_settings_rules(): void {
		foreach ( array( 'account', 'privacy', 'appearance', 'notifications' ) as $section ) {
			add_rewrite_rule(
				'^settings/' . $section . '/?$',
				'index.php?bn_hub=settings&bn_settings_section=' . $section,
				'top'
			);
		}

		// `/settings/` lands on the Account tab.
		add_rewrite_rule(
			'^settings/?$',
			'index.php?bn_hub=settings&bn_settings_section=account',
			'top'
		);
	}

	/**
	 * Register Auth hub rewrite rules.
	 *
	 * One auth namespace, one slug: login is the hub root and signup + verify
	 * are sub-routes beneath it, so renaming the auth slug moves all three
	 * together and the admin "Login / Register" mapping is truthful. URLs:
	 *   /{auth}/         -> login
	 *   /{auth}/signup/  -> register
	 *   /{auth}/verify/  -> verify email
	 *
	 * @return void
	 */
	public static function register_auth_rules(): void {
		$a = self::hub_slug( 'buddynext_slug_auth', 'login' );

		// Sub-routes first (more specific), bare hub last. The `$` anchors mean
		// they never overlap, but ordering keeps intent clear.
		add_rewrite_rule(
			'^' . preg_quote( $a, '/' ) . '/signup/?$',
			'index.php?bn_hub=auth&bn_auth_action=signup',
			'top'
		);
		add_rewrite_rule(
			'^' . preg_quote( $a, '/' ) . '/verify/?$',
			'index.php?bn_hub=auth&bn_auth_action=verify',
			'top'
		);
		// Finish a social sign-up that the provider could not complete on its own
		// (terms consent, required profile fields). No account exists yet.
		add_rewrite_rule(
			'^' . preg_quote( $a, '/' ) . '/complete/?$',
			'index.php?bn_hub=auth&bn_auth_action=complete',
			'top'
		);
		// The native-app connect bridge: the mobile app opens this in a browser
		// auth session; after any sign-in method, the approve screen mints an
		// Application Password and deep-links it back to the app.
		add_rewrite_rule(
			'^' . preg_quote( $a, '/' ) . '/connect-app/?$',
			'index.php?bn_hub=auth&bn_auth_action=connect-app',
			'top'
		);
		add_rewrite_rule(
			'^' . preg_quote( $a, '/' ) . '/reset/?$',
			'index.php?bn_hub=auth&bn_auth_action=reset',
			'top'
		);
		add_rewrite_rule(
			'^' . preg_quote( $a, '/' ) . '/?$',
			'index.php?bn_hub=auth&bn_auth_action=login',
			'top'
		);
	}

	/**
	 * Register Onboarding hub rewrite rules.
	 *
	 * Single rule — the onboarding hub has no sub-endpoints.
	 *
	 * @return void
	 */
	public static function register_onboarding_rules(): void {
		$o = self::hub_slug( 'buddynext_slug_onboarding', 'onboarding' );

		add_rewrite_rule(
			'^' . preg_quote( $o, '/' ) . '/?$',
			'index.php?bn_hub=onboarding',
			'top'
		);
	}

	// ── Query filter ──────────────────────────────────────────────────────────

	/**
	 * Resolve hub query vars on the main query and store resolved IDs.
	 *
	 * Resolves bn_user_slug → bn_resolved_user_id
	 * Resolves bn_space_slug → bn_resolved_space_id
	 *
	 * @param WP_Query $query Current WordPress query.
	 * @return void
	 */
	public function set_hub_vars( WP_Query $query ): void {
		if ( ! $query->is_main_query() ) {
			return;
		}

		$raw_user_slug = (string) $query->get( 'bn_user_slug', '' );
		if ( '' !== $raw_user_slug ) {
			$user    = $this->resolve_user( sanitize_title( $raw_user_slug ) );
			$user_id = $user instanceof WP_User ? $user->ID : 0;
			$query->set( 'bn_resolved_user_id', $user_id );
		}

		$raw_space_slug = (string) $query->get( 'bn_space_slug', '' );
		if ( '' !== $raw_space_slug ) {
			// THE ENTITY WINS. A path segment in entity position is a space slug
			// first and a directory-scope word only if no space owns it.
			//
			// This used to be the other way round: "mine" short-circuited to the
			// My-Spaces view before resolve_space() was ever asked, so a space
			// actually slugged "mine" was unreachable at its own URL — measured
			// before the fix, /spaces/mine/ served the Spaces LISTING while
			// /spaces/open-discussion/ served its space. Nothing stopped that space
			// being created, either: bn_spaces.slug is UNIQUE but carries no
			// reserved-word guard, so the owner got a space they could not open.
			//
			// Resolving first costs one indexed lookup on a route that already does
			// one for every other slug, and it keeps the legacy URL working: with no
			// space named "mine", /spaces/mine/ still lands on My Spaces exactly as
			// before. No redirect, no broken links, and the word stops being
			// reserved — it is simply a slug nobody has taken.
			$space_id = $this->resolve_space( sanitize_title( $raw_space_slug ) );

			if ( $space_id > 0 ) {
				$query->set( 'bn_resolved_space_id', $space_id );
			} else {
				/**
				 * Directory-scope words that /spaces/{word}/ falls back to when no
				 * space owns that slug.
				 *
				 * @since 1.0.0
				 *
				 * @param string[] $scopes Fallback scope words.
				 */
				$scopes = (array) apply_filters( 'buddynext_reserved_space_slugs', array( 'mine' ) );

				if ( in_array( $raw_space_slug, $scopes, true ) ) {
					$query->set( 'bn_scope', 'mine' );
					$action = sanitize_key( (string) $query->get( 'bn_space_action', '' ) );
					if ( 'managed' === $action || 'joined' === $action ) {
						$query->set( 'bn_membership', $action );
					}
					$query->set( 'bn_space_slug', '' );
					$query->set( 'bn_space_action', '' );
				} else {
					// A genuinely unknown slug still resolves to 0, which is what
					// the "Space not found" surface reads.
					$query->set( 'bn_resolved_space_id', $space_id );
				}
			}
		}
	}

	// ── Slug-change flush ─────────────────────────────────────────────────────

	/**
	 * Flush rewrite rules after a hub slug option changes.
	 *
	 * Registered on update_option_buddynext_slug_{hub} for all five hubs.
	 *
	 * @return void
	 */
	public function flush_on_slug_change(): void {
		// SOFT flush: this hook fires inside the save request, AFTER
		// register_rewrites (init:10) already registered rules built from the
		// OLD slug - an immediate flush_rewrite_rules() would regenerate and
		// persist those stale rules, so the new slug 404s until a manual
		// flush. Deleting the option instead makes the NEXT request rebuild
		// the rules with the fresh option values.
		delete_option( 'rewrite_rules' );
	}

	/**
	 * Post meta holding the slugs a hub's backing page answered to before.
	 *
	 * WordPress core's own key for a post's previous slugs. Core records and
	 * redirects it only for non-hierarchical posts, never for pages, so the hub
	 * writes it (remember_hub_slug()) and answers it (redirect_renamed_hub()).
	 */
	public const OLD_SLUG_META = '_wp_old_slug';

	/**
	 * Record the slug a hub is leaving on its backing page.
	 *
	 * Renaming back to a slug clears it from the history (no redirect loop), and
	 * a slug another hub takes over is cleared from every hub, so an old link
	 * never points past the hub that now owns that address. Without a backing
	 * page there is nowhere to keep the history, and old links simply 404.
	 *
	 * @since 1.3.0
	 *
	 * @param HubDescriptor $hub Hub being renamed.
	 * @param string        $old_slug Previous slug option value.
	 * @param string        $new_slug New slug option value.
	 * @return void
	 */
	public static function remember_hub_slug( HubDescriptor $hub, string $old_slug, string $new_slug ): void {
		$old = trim( $old_slug );
		$new = trim( $new_slug );
		$old = '' !== $old ? $old : $hub->default_slug;
		$new = '' !== $new ? $new : $hub->default_slug;
		if ( $old === $new ) {
			return;
		}

		foreach ( HubRegistry::instance()->all() as $other ) {
			$other_page = self::hub_page_id( $other->key );
			if ( $other_page > 0 ) {
				delete_post_meta( $other_page, self::OLD_SLUG_META, $new );
			}
		}

		$page_id = self::hub_page_id( $hub->key );
		if ( $page_id > 0 && ! in_array( $old, get_post_meta( $page_id, self::OLD_SLUG_META, false ), true ) ) {
			add_post_meta( $page_id, self::OLD_SLUG_META, $old );
		}
	}

	/**
	 * Send a link to a renamed hub's old address to the same place under its new one.
	 *
	 * /members/jane/?tab=about becomes /people/jane/?tab=about with a 301, so
	 * bookmarks, emailed links and search results keep working after an owner
	 * renames a hub. Runs only on a 404: an address that a page, a post, another
	 * hub or a core route (/feed/, /wp-json/) answers is never touched.
	 *
	 * @since 1.3.0
	 *
	 * @return void
	 */
	public function redirect_renamed_hub(): void {
		$target = is_404() ? self::renamed_hub_url( (string) wp_unslash( $_SERVER['REQUEST_URI'] ?? '' ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- parsed into path segments and compared to stored slugs; the target is built from home_url().
		if ( '' === $target ) {
			return;
		}

		wp_safe_redirect( $target, 301 );
		exit;
	}

	/**
	 * Where a request URI under a hub's old slug lives now, or '' when it is not one.
	 *
	 * @since 1.3.0
	 *
	 * @param string $request_uri Request URI (path and query).
	 * @return string
	 */
	public static function renamed_hub_url( string $request_uri ): string {
		$home_path = trailingslashit( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ) );
		$path      = (string) wp_parse_url( $request_uri, PHP_URL_PATH );
		$query     = (string) wp_parse_url( $request_uri, PHP_URL_QUERY );
		if ( 0 !== strpos( $path, $home_path ) ) {
			return '';
		}

		$parts = explode( '/', substr( $path, strlen( $home_path ) ), 2 );
		$first = strtolower( rawurldecode( $parts[0] ) );
		if ( '' === $first ) {
			return '';
		}

		$pages = array();
		foreach ( HubRegistry::instance()->all() as $hub ) {
			$page_id = self::hub_page_id( $hub->key );
			if ( $page_id > 0 ) {
				$pages[ $page_id ] = $hub;
			}
		}
		update_meta_cache( 'post', array_keys( $pages ) );

		foreach ( $pages as $page_id => $hub ) {
			if ( ! in_array( $first, get_post_meta( $page_id, self::OLD_SLUG_META, false ), true ) ) {
				continue;
			}
			$slug = self::hub_slug( $hub->slug_option, $hub->default_slug );
			if ( $slug === $first ) {
				return '';
			}
			$url = home_url( '/' . $slug . '/' . ( $parts[1] ?? '' ) );
			return '' !== $query ? $url . '?' . $query : $url;
		}

		return '';
	}

	/**
	 * Return true when the current request is a BuddyNext hub route.
	 *
	 * Safe to call from any hook after parse_request.
	 *
	 * @return bool
	 */
	public static function is_bn_route(): bool {
		return '' !== (string) get_query_var( 'bn_hub', '' );
	}

	// ── Static URL builders ───────────────────────────────────────────────────

	/**
	 * Build the base URL for a hub using its page option.
	 *
	 * Falls back to home_url('/hub-slug/') when the page option is not set
	 * so that URL builders always return a usable string.
	 *
	 * @param string $slug_option The option name for the hub's slug.
	 * @param string $page_option The option name for the hub's page ID.
	 * @return string Trailing-slashed absolute URL.
	 */
	public static function hub_url( string $slug_option, string $page_option ): string { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- $page_option is retained for public-API stability; the slug is now the canonical URL source (see below).
		// Always use the configurable slug — the WP page is a backing object
		// for WP_Query resolution, not the canonical URL source.
		$slug = self::hub_slug( $slug_option, self::default_slug( $slug_option ) );
		return trailingslashit( home_url( '/' . $slug ) );
	}

	/**
	 * The WordPress page mapped to a hub, if the owner has one.
	 *
	 * Hubs render virtually, but each is backed by a real page the owner can
	 * open in wp-admin — which is where they configure SEO settings. This is
	 * the bridge between the two.
	 *
	 * @param string $hub Hub key.
	 * @return int Page ID, or 0 when the hub has no mapped page.
	 */
	public static function hub_page_id( string $hub ): int {
		// Resolve the page option from the hub registry, not a hardcoded core-only
		// map: any hub registered with backing_page:true (including addon hubs via
		// buddynext_register_hubs) then resolves its SEO/queried-object page, and a
		// non-page-backed hub (onboarding, community-admin) correctly returns 0.
		$descriptor = HubRegistry::instance()->get( $hub );
		if ( ! $descriptor instanceof HubDescriptor || ! $descriptor->backing_page ) {
			return 0;
		}

		$page_id = (int) get_option( $descriptor->page_option, 0 );

		return ( $page_id > 0 && 'page' === get_post_type( $page_id ) ) ? $page_id : 0;
	}

	/**
	 * Return the Activity hub base URL.
	 *
	 * @return string
	 */
	public static function activity_url(): string {
		return self::hub_url( 'buddynext_slug_activity', 'buddynext_page_activity' );
	}

	/**
	 * Return the Explore sub-page URL.
	 *
	 * @return string
	 */
	public static function explore_url(): string {
		return self::activity_url() . 'explore/';
	}

	/**
	 * Return the hashtag feed URL for a given hashtag.
	 *
	 * @param string $hashtag Hashtag slug (without the # character).
	 * @return string
	 */
	public static function hashtag_feed_url( string $hashtag ): string {
		// The stored slug is Unicode (한국어, café): normalize it the same way and
		// encode it once. sanitize_title() percent-encoded Hangul, so rawurlencode()
		// then encoded the % again and every non-Latin hashtag link went to "not found".
		return self::activity_url() . 'hashtag/' . rawurlencode( \BuddyNext\Hashtags\HashtagService::normalize_slug( $hashtag ) ) . '/';
	}

	/**
	 * Return the search results URL, optionally pre-filling the query string.
	 *
	 * @param string $query Search query to append as ?q=...
	 * @return string
	 */
	public static function search_url( string $query = '' ): string {
		$url = self::activity_url() . 'search/';
		if ( '' !== $query ) {
			$url = add_query_arg( 'q', rawurlencode( $query ), $url );
		}
		return $url;
	}

	/**
	 * Return the Leaderboard page URL.
	 *
	 * @return string
	 */
	public static function leaderboard_url(): string {
		return self::activity_url() . 'leaderboard/';
	}

	/**
	 * Return the canonical permalink URL for a single post.
	 *
	 * Compact `/p/{id}/` form — chosen over `/activity/post/{id}/` so the
	 * URL stays share-friendly. Used by post-card timestamps, share modal,
	 * notifications, email links, and OG og:url meta tags.
	 *
	 * @param int $post_id Post primary key.
	 * @return string Absolute trailing-slashed URL, or empty string when post_id <= 0.
	 */
	public static function post_url( int $post_id ): string {
		if ( $post_id <= 0 ) {
			return '';
		}

		return trailingslashit( home_url( '/p/' . $post_id ) );
	}

	/**
	 * Return the Bookmarks hub URL for the active user.
	 *
	 * Path is /me/bookmarks/ — same for every viewer; the bookmarks template
	 * reads the current user's saved-post list directly.
	 *
	 * @return string Absolute trailing-slashed URL.
	 */
	public static function bookmarks_url(): string {
		return trailingslashit( home_url( '/me/bookmarks' ) );
	}

	/**
	 * Return the Account Status URL for the active user.
	 *
	 * Path is /me/account-status/ — same for every viewer; the template reads
	 * the current user's own moderation standing (active suspension, strikes,
	 * warnings, appeals). This is the destination for moderation notifications
	 * about the recipient's own account, so a suspended/warned member lands on a
	 * page that explains the action instead of their profile's Posts tab.
	 *
	 * @return string Absolute trailing-slashed URL.
	 */
	public static function account_status_url(): string {
		return trailingslashit( home_url( '/me/account-status' ) );
	}

	/**
	 * Return the People (member directory) hub base URL.
	 *
	 * @return string
	 */
	public static function people_url(): string {
		return self::hub_url( 'buddynext_slug_people', 'buddynext_page_people' );
	}

	/**
	 * Return the canonical profile URL for a user.
	 *
	 * Slug priority:
	 *   1. bn_profile_slug usermeta (custom slug chosen by the member)
	 *   2. user_nicename (URL-safe, human-readable)
	 *   3. user-{id} (safe fallback — never exposes WP credentials)
	 *
	 * @param int $user_id WordPress user ID.
	 * @return string Absolute URL, or empty string when user_id is invalid.
	 */
	public static function profile_url( int $user_id ): string {
		if ( $user_id <= 0 ) {
			return '';
		}

		return self::people_url() . rawurlencode( self::profile_slug( $user_id ) ) . '/';
	}

	/**
	 * The profile URL segment for a user: bn_profile_slug, then user_nicename,
	 * then user-{ID}. The one chain behind every profile URL and the @handle.
	 *
	 * @param int $user_id User ID (> 0).
	 * @return string Unencoded slug.
	 */
	private static function profile_slug( int $user_id ): string {
		$custom_slug = (string) get_user_meta( $user_id, 'bn_profile_slug', true );
		if ( '' !== $custom_slug ) {
			return $custom_slug;
		}

		$user = get_userdata( $user_id );

		return ( $user instanceof WP_User && '' !== $user->user_nicename ) ? $user->user_nicename : 'user-' . $user_id;
	}

	/**
	 * Return the Edit Profile URL for a user.
	 *
	 * When $user_id is 0, uses the currently logged-in user.
	 * Falls back to the WP admin profile page when the page option is not set.
	 *
	 * @param int $user_id WordPress user ID (0 = current user).
	 * @return string Absolute URL.
	 */
	public static function edit_profile_url( int $user_id = 0 ): string {
		if ( 0 === $user_id ) {
			$user_id = get_current_user_id();
		}

		if ( $user_id <= 0 ) {
			return get_edit_profile_url( 0 );
		}

		return self::people_url() . rawurlencode( self::profile_slug( $user_id ) ) . '/edit/';
	}

	/**
	 * Return the Connections page URL for a user.
	 *
	 * @param int $user_id WordPress user ID.
	 * @return string Absolute URL.
	 */
	public static function connections_url( int $user_id ): string {
		return self::profile_subroute_url( $user_id, 'connections' );
	}

	/**
	 * Return the canonical URL for a user's followers list.
	 *
	 * @param int $user_id User whose followers list is being linked.
	 * @return string Absolute trailing-slashed URL.
	 */
	public static function followers_url( int $user_id ): string {
		return self::profile_subroute_url( $user_id, 'followers' );
	}

	/**
	 * Return the canonical URL for a user's following list.
	 *
	 * @param int $user_id User whose following list is being linked.
	 * @return string Absolute trailing-slashed URL.
	 */
	public static function following_url( int $user_id ): string {
		return self::profile_subroute_url( $user_id, 'following' );
	}

	/**
	 * Build a profile sub-route URL (e.g. /members/{slug}/{section}/) for any user.
	 *
	 * Falls back through bn_profile_slug → user_nicename → user-{ID} so the URL
	 * always resolves, even when a member has no friendly nicename.
	 *
	 * @param int    $user_id User ID.
	 * @param string $section Sub-route segment (e.g. 'connections', 'followers').
	 * @return string Absolute trailing-slashed URL.
	 */
	private static function profile_subroute_url( int $user_id, string $section ): string {
		if ( $user_id <= 0 ) {
			return self::people_url();
		}

		return self::people_url() . rawurlencode( self::profile_slug( $user_id ) ) . '/' . trim( $section, '/' ) . '/';
	}

	/**
	 * The member's public @handle — the single source of truth for the mention.
	 *
	 * Returns bn_profile_slug ?: user_nicename, never user_login. user_login is a
	 * CREDENTIAL: WordPress accepts login by username, publishing a confirmed-valid
	 * username on a public surface aids enumeration, and WP core itself never exposes
	 * it (its REST API returns the nicename as `slug`). This is the same value
	 * profile_url()/resolve_user() build the profile URL from, so the @handle a
	 * member sees always resolves to that member's profile.
	 *
	 * Every surface that renders an "@handle" (member cards, space member lists, the
	 * profile hero, the "online now" sidebar) must resolve it here, so the credential
	 * can never leak and the two never drift. Prime the usermeta cache
	 * (`\BuddyNext\Profile\AvatarService::prime()` / `update_meta_cache( 'user', $ids )`) before a loop of these.
	 *
	 * @param int $user_id User ID.
	 * @return string Public handle without the leading '@', or '' for an invalid user.
	 */
	public static function member_handle( int $user_id ): string {
		if ( $user_id <= 0 || ! get_userdata( $user_id ) ) {
			return '';
		}

		return self::profile_slug( $user_id );
	}

	/**
	 * Return the member directory URL filtered to a specific member type.
	 *
	 * Uses the `?type=` query argument — the single member-type filter contract
	 * the directory already reads (members.php reads get_query_var/`$_GET['type']`)
	 * and the reactive JS filter and the "By role" facet already emit. A pretty
	 * `/members/{slug}/` URL cannot be used here: it is indistinguishable from a
	 * profile URL (`/members/{username}/`), and the user-slug rewrite always wins,
	 * so such a link dead-ends on a blank profile instead of the filtered list.
	 *
	 * @param string $type_slug Member type slug (lowercase alphanumeric + hyphens).
	 * @return string Absolute directory URL, filtered by type when a slug is given.
	 */
	public static function member_type_url( string $type_slug ): string {
		$type_slug = sanitize_key( $type_slug );
		if ( '' === $type_slug ) {
			return self::people_url();
		}

		return add_query_arg( 'type', $type_slug, self::people_url() );
	}

	/**
	 * Return the Spaces hub base URL.
	 *
	 * @return string
	 */
	public static function spaces_url(): string {
		return self::hub_url( 'buddynext_slug_spaces', 'buddynext_page_spaces' );
	}

	/**
	 * Return the canonical URL for a single space.
	 *
	 * Queries the bn_spaces table for the space's slug by ID.
	 *
	 * @param int $space_id Space primary key.
	 * @return string Absolute URL, or spaces hub URL when space not found.
	 */
	public static function space_url( int $space_id ): string {
		if ( $space_id <= 0 ) {
			return self::spaces_url();
		}

		if ( ! array_key_exists( $space_id, self::$space_slugs ) ) {
			self::prime_space_urls( array( $space_id ) );
		}
		$slug = self::$space_slugs[ $space_id ] ?? '';

		if ( '' === $slug ) {
			return self::spaces_url();
		}

		// The stored slug is sanitize_title() output, already URL-safe (see
		// buddynext_space_url()). Encoding it again broke every non-Latin space.
		return self::spaces_url() . sanitize_title( $slug ) . '/';
	}

	/**
	 * Space id => slug, as read during this request ('' = no such space).
	 *
	 * @var array<int, string>
	 */
	private static array $space_slugs = array();

	/**
	 * Forget the remembered address of a space (or of all of them).
	 *
	 * Called when a space is created, renamed or deleted, so a link built later
	 * in the same request (the redirect after a rename) uses the new address.
	 *
	 * @param int $space_id Space id, or 0 for all.
	 * @return void
	 */
	public static function forget_space_url( int $space_id = 0 ): void {
		if ( $space_id > 0 ) {
			unset( self::$space_slugs[ $space_id ] );
			return;
		}
		self::$space_slugs = array();
	}

	/**
	 * Read the slugs of several spaces in one query, for space_url().
	 *
	 * A list that links many spaces (search results, a directory) calls this
	 * once instead of paying one query per row. Remembered for the request only.
	 *
	 * @param int[] $space_ids Space ids.
	 * @return void
	 */
	public static function prime_space_urls( array $space_ids ): void {
		$space_ids = array_values( array_diff( array_unique( array_filter( array_map( 'absint', $space_ids ) ) ), array_keys( self::$space_slugs ) ) );
		if ( ! $space_ids ) {
			return;
		}

		global $wpdb;
		$in = implode( ',', array_fill( 0, count( $space_ids ), '%d' ) );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $in is a list of %d placeholders.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, slug FROM {$wpdb->prefix}bn_spaces WHERE id IN ({$in})", $space_ids ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare

		foreach ( $space_ids as $space_id ) {
			self::$space_slugs[ $space_id ] = '';
		}
		foreach ( (array) $rows as $row ) {
			self::$space_slugs[ (int) $row->id ] = (string) $row->slug;
		}
	}

	/**
	 * Return the Messages hub base URL.
	 *
	 * @return string
	 */
	public static function messages_url(): string {
		return self::hub_url( 'buddynext_slug_messages', 'buddynext_page_messages' );
	}

	/**
	 * Return the URL for a specific conversation thread.
	 *
	 * @param int $conv_id Conversation ID.
	 * @return string Absolute URL.
	 */
	public static function conversation_url( int $conv_id ): string {
		if ( $conv_id <= 0 ) {
			return self::messages_url();
		}

		return self::messages_url() . $conv_id . '/';
	}

	/**
	 * The same address on page 1: drops a /page/N/ segment (and ?paged=N), keeps
	 * every filter in the query string.
	 *
	 * For links that change WHAT a list shows (a filter tab, a toggle). Built
	 * from the current URL, they kept /page/2/, so the new list opened on its
	 * page 2, which is past the end of a shorter list and now answers 404.
	 *
	 * @param string $url Address to reset; '' means the current request.
	 * @return string
	 */
	public static function first_page( string $url = '' ): string {
		if ( '' === $url ) {
			// Absolute, on the site's own host (never the Host header), with the
			// request's query string so every filter survives.
			$query = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_parse_url( (string) add_query_arg( array() ), PHP_URL_QUERY ) : ''; // No request URI under CLI or cron.
			$url   = self::current_url() . ( '' !== $query ? '?' . $query : '' );
		}
		$url = (string) preg_replace( '~/page/\d+/?(?=[?#]|$)~', '/', remove_query_arg( 'paged', $url ) );
		return $url;
	}

	/**
	 * The address of page N of a list: the one builder for /page/N/ links.
	 *
	 * Starts from first_page() (any /page/N/ segment and ?paged dropped, every
	 * filter kept), then adds /page/N/ to the path for N > 1, ahead of the query
	 * string and any #fragment. Page 1 is the bare address, never /page/1/.
	 *
	 * Lists used to build this four ways (core's get_pagenum_link(), closures,
	 * hand-joined 'page/' . $n), and a fix to one never reached the others. Not
	 * get_pagenum_link(): on BuddyNext's virtual hub pages the router resets the
	 * paged query for themes, so core cannot be relied on to know the page.
	 *
	 * @param string $url  Any address of the list; '' means the current request.
	 * @param int    $page Page number; values below 2 give page 1.
	 * @return string
	 */
	public static function page_url( string $url, int $page ): string {
		$url = self::first_page( $url );
		if ( $page < 2 ) {
			return $url;
		}

		$tail = '';
		$cut  = strcspn( $url, '?#' );
		if ( $cut < strlen( $url ) ) {
			$tail = substr( $url, $cut );
			$url  = substr( $url, 0, $cut );
		}

		return trailingslashit( $url ) . user_trailingslashit( 'page/' . $page, 'paged' ) . $tail;
	}

	/**
	 * Return the Notifications hub base URL.
	 *
	 * @return string
	 */
	public static function notifications_url(): string {
		return self::hub_url( 'buddynext_slug_notifications', 'buddynext_page_notifications' );
	}

	/**
	 * Return the Notification preferences URL.
	 *
	 * Uses the canonical `/settings/notifications/` entry point, which is
	 * served by the same template + Interactivity store as
	 * `/notifications/preferences/`.
	 *
	 * @return string
	 */
	public static function notification_prefs_url(): string {
		return trailingslashit( home_url( '/settings/notifications' ) );
	}

	/**
	 * The Settings hub's sections: slug => tab label, add-on sections included.
	 *
	 * The one list behind the web tab strip (parts/settings-nav.php) and the app
	 * config. Each slug resolves through settings_url().
	 *
	 * @param string $active Active section slug ('' when none, e.g. the app).
	 * @return array<string,string>
	 */
	public static function settings_tabs( string $active = '' ): array {
		$tabs = array(
			'account'       => __( 'Account', 'buddynext' ),
			'notifications' => __( 'Notifications', 'buddynext' ),
			'privacy'       => __( 'Privacy', 'buddynext' ),
			'appearance'    => __( 'Appearance', 'buddynext' ),
		);

		/**
		 * Filter the Settings hub tab strip so addons can register their own sections.
		 *
		 * Each entry is `section-slug => Tab label`. The slug must resolve through
		 * PageRouter::settings_url() (a bare slug maps to /settings/{slug}/) and the
		 * addon is responsible for routing that URL + providing its section template.
		 *
		 * @param array<string,string> $tabs   Section slug => tab label.
		 * @param string               $active Active section slug.
		 */
		return (array) apply_filters( 'buddynext_settings_tabs', $tabs, $active );
	}

	/**
	 * Return a Settings hub URL.
	 *
	 * `/settings/` (default → Account), or `/settings/{section}/` for a specific
	 * tab. Notifications resolve to the canonical notification_prefs_url().
	 *
	 * @param string $section '', 'account', 'notifications', 'privacy', 'appearance'.
	 * @return string Absolute trailing-slashed URL.
	 */
	public static function settings_url( string $section = '' ): string {
		$section = sanitize_key( $section );
		if ( 'notifications' === $section ) {
			return self::notification_prefs_url();
		}
		if ( '' === $section || 'account' === $section ) {
			return trailingslashit( home_url( '/settings' ) );
		}
		return trailingslashit( home_url( '/settings/' . $section ) );
	}

	/**
	 * Return the Auth (login/register) hub base URL.
	 *
	 * @return string
	 */
	public static function auth_url(): string {
		return self::hub_url( 'buddynext_slug_auth', 'buddynext_page_auth' );
	}

	/**
	 * URL of the page being viewed, from the request path - the return URL for a
	 * "Log in" link. get_permalink() is wrong for this on any hub sub-route (it
	 * answers the hub's mapped page, e.g. /people/ for a profile) and on a virtual
	 * route (it answers the site's first post).
	 *
	 * @return string
	 */
	public static function current_url(): string {
		global $wp;
		return home_url( user_trailingslashit( (string) ( $wp->request ?? '' ) ) );
	}

	/**
	 * A "Log in" link that brings the visitor back afterwards.
	 *
	 * Without redirect_to the login page can only guess the return page from the
	 * Referer header, which a browser may strip and which never counts from the
	 * signup page, so a "Sign in" there lost the visitor's destination.
	 *
	 * Every BuddyNext "Log in" link, the guest gates and the sign-in link in emails
	 * come through here, so `buddynext_login_url` moves all of them at once.
	 *
	 * @param string|null $destination Where to land after login. null = the page being
	 *                            viewed (front-end only); '' = no redirect_to, so
	 *                            login uses its own default.
	 * @return string
	 */
	public static function login_url( ?string $destination = null ): string {
		$destination = self::auth_destination( null === $destination ? self::return_destination() : $destination );

		/**
		 * Filter the login page BuddyNext sends visitors to.
		 *
		 * Return the address of another login page (a membership plugin's, a custom
		 * page) and every BuddyNext Log in link and guest gate goes there instead;
		 * the BuddyNext login screen itself keeps working. redirect_to is appended
		 * after this filter, so return the bare page. Return '' to use WordPress's
		 * own login (wp-login.php).
		 *
		 * @since 1.2.6
		 *
		 * @param string $url         BuddyNext login page, or '' when none is set up.
		 * @param string $destination Where the visitor goes after login; '' for the default.
		 */
		$auth = self::filter_auth_url( 'buddynext_login_url', self::auth_url(), $destination );
		if ( '' === $auth ) {
			// Core's address, without BuddyNext answering it (that would land back here).
			self::$resolving_auth_url['core'] = true;
			try {
				return wp_login_url( $destination );
			} finally {
				unset( self::$resolving_auth_url['core'] );
			}
		}

		return '' === $destination ? $auth : add_query_arg( 'redirect_to', rawurlencode( $destination ), $auth );
	}

	/**
	 * Whether a core login / register / lost password address should be answered
	 * with the BuddyNext screen: a front-end page view on a site that has an auth
	 * page. wp-admin, wp-login.php, REST, AJAX and cron keep core's addresses, so
	 * the dashboard login and anything that posts to wp-login.php still work.
	 *
	 * @return bool
	 */
	private static function owns_core_auth_links(): bool {
		$takes_over = ! is_admin() && ! wp_doing_ajax() && ! wp_is_serving_rest_request() && ! wp_doing_cron()
			&& 'wp-login.php' !== ( $GLOBALS['pagenow'] ?? '' )
			&& '' !== self::auth_url();

		/**
		 * Filter whether BuddyNext answers core's login, register and lost password
		 * addresses on the front end.
		 *
		 * @since 1.2.5
		 *
		 * @param bool $takes_over Default true on a front-end page view.
		 */
		return (bool) apply_filters( 'buddynext_owns_core_auth_links', $takes_over );
	}

	/**
	 * Filter for core's `login_url`: BuddyNext's login page, with the return page.
	 *
	 * @param string $url      Core's login address.
	 * @param string $redirect Return page the caller asked for, if any.
	 * @return string
	 */
	public static function core_login_url( $url, $redirect = '' ): string {
		return self::answer_core( $url, static fn() => self::login_url( '' !== (string) $redirect ? (string) $redirect : null ) );
	}

	/**
	 * Filter for core's `register_url`: BuddyNext's signup page, with the page.
	 *
	 * @param string $url Core's registration address.
	 * @return string
	 */
	public static function core_register_url( $url ): string {
		return self::answer_core( $url, static fn() => self::signup_url( null ) );
	}

	/**
	 * Filter for core's `lostpassword_url`: BuddyNext's reset page.
	 *
	 * @param string $url Core's lost password address.
	 * @return string
	 */
	public static function core_lostpassword_url( $url ): string {
		return self::answer_core( $url, static fn() => self::reset_url() );
	}

	/**
	 * Answer one of core's auth addresses with the BuddyNext one, unless one of
	 * BuddyNext's auth URL filters is running: a snippet that returns
	 * wp_login_url() from buddynext_login_url means "WordPress's login page".
	 *
	 * @param string   $url    Core's address.
	 * @param callable $answer Builds the BuddyNext address.
	 * @return string
	 */
	private static function answer_core( $url, callable $answer ): string {
		if ( self::$resolving_auth_url || ! self::owns_core_auth_links() ) {
			return (string) $url;
		}

		return (string) $answer();
	}

	/**
	 * Run a login / signup / reset URL filter once. A callback that ends up back
	 * here - its own wp_login_url() call, or a theme's login_url filter that calls
	 * PageRouter (BuddyX and Reign do) - gets the unfiltered address instead of
	 * recursing until PHP runs out of stack.
	 *
	 * @param string $hook    Filter name.
	 * @param string $url     Unfiltered address.
	 * @param mixed  ...$args Extra filter arguments.
	 * @return string
	 */
	private static function filter_auth_url( string $hook, string $url, ...$args ): string {
		if ( isset( self::$resolving_auth_url[ $hook ] ) ) {
			return $url;
		}
		self::$resolving_auth_url[ $hook ] = true;
		try {
			return (string) apply_filters( $hook, $url, ...$args );
		} finally {
			unset( self::$resolving_auth_url[ $hook ] );
		}
	}

	/**
	 * Where a "Log in" or "Register" link on this page should bring the visitor
	 * back to: the page being viewed, or on a login/signup screen the page they
	 * were already heading for. Empty outside the front end.
	 *
	 * @return string
	 */
	private static function return_destination(): string {
		// Before WordPress builds its query (another plugin calling wp_login_url() at
		// plugins_loaded) no page is being viewed, and get_query_var() would fatal.
		if ( ! isset( $GLOBALS['wp_query'] ) || is_admin() || wp_doing_ajax() || wp_is_serving_rest_request() || wp_doing_cron() ) {
			return '';
		}
		if ( 'auth' === get_query_var( 'bn_hub', '' ) ) {
			// On login/signup the page being viewed is the auth screen itself: pass
			// on where the visitor was going instead, or nothing.
			return isset( $_GET['redirect_to'] ) ? wp_validate_redirect( sanitize_url( wp_unslash( $_GET['redirect_to'] ) ), '' ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only redirect target, validated.
		}

		return self::first_page(); // The page with its query (a filtered directory stays filtered).
	}

	/**
	 * Return the registration (signup) URL — a sub-route of the auth hub.
	 *
	 * @param string|null $destination Where the new member should land once signed
	 *                                 up. '' (default) = the plain signup address,
	 *                                 for emails, invites and redirects. null = the
	 *                                 page being viewed, for a "Register" link on a
	 *                                 front-end page (never the front page or the
	 *                                 onboarding wizard).
	 * @return string
	 */
	public static function signup_url( ?string $destination = '' ): string {
		/**
		 * Filter the registration URL.
		 *
		 * @param string $url Default {auth}/signup/ URL.
		 */
		$url = self::filter_auth_url( 'buddynext_signup_url', trailingslashit( self::auth_url() ) . 'signup/' );

		if ( null === $destination ) {
			$destination = self::return_destination();
			if ( '' === $destination || trailingslashit( $destination ) === trailingslashit( home_url() ) || 'onboarding' === get_query_var( 'bn_hub', '' ) ) {
				$destination = '';
			}
		}

		$destination = self::auth_destination( $destination );

		return '' === $destination ? $url : add_query_arg( 'redirect_to', rawurlencode( $destination ), $url );
	}

	/**
	 * Where a login or signup link sends the visitor afterwards: a page on this
	 * site, never a login screen.
	 *
	 * A link built on the login page (a theme header, a block) passed the login
	 * page itself, which already carried redirect_to, so the link nested
	 * redirect_to inside redirect_to. A login, signup or reset screen as the
	 * destination is replaced by the page it was going to return to.
	 *
	 * @param string $destination Requested destination.
	 * @return string Same-site URL, or ''.
	 */
	private static function auth_destination( string $destination ): string {
		$auth_path = trailingslashit( (string) wp_parse_url( self::auth_url(), PHP_URL_PATH ) );
		for ( $hops = 0; '' !== $destination && $hops < 5; $hops++ ) {
			$destination = wp_validate_redirect( $destination, '' );
			$path        = trailingslashit( (string) wp_parse_url( $destination, PHP_URL_PATH ) );
			// The app-connect and verify screens are real destinations under the auth hub.
			$is_login = str_ends_with( untrailingslashit( $path ), '/wp-login.php' )
				|| ( '/' !== $auth_path && str_starts_with( $path, $auth_path )
					&& ! in_array( strtok( substr( $path, strlen( $auth_path ) ), '/' ), array( 'connect-app', 'verify' ), true ) );
			if ( ! $is_login ) {
				return $destination;
			}
			parse_str( (string) wp_parse_url( $destination, PHP_URL_QUERY ), $args );
			$destination = is_string( $args['redirect_to'] ?? null ) ? $args['redirect_to'] : '';
		}

		return '';
	}

	/**
	 * Query args that mark a URL for one page view rather than choose what it shows:
	 * BuddyNext's own notice, status, error and token flags, plus WordPress one-shot
	 * keys. They never make a landing page specific and are never replayed from a
	 * stored return. A new flag goes here; tests/Core/OneShotArgsTest fails until
	 * every arg BuddyNext adds is classed as one-shot or as content. Stripping a token
	 * loses nothing: a Space invite rides SpaceInviteLinkService's pending list (guest
	 * cookie, then usermeta), and reset or verify keys are single-use.
	 *
	 * @var string[]
	 */
	public const ONE_SHOT_ARGS = array(
		\BuddyNext\Auth\SessionIssuer::FIRST_PAGE_ARG,
		'bn_notice',
		'bn_conflict_hub',
		'bn_conflict_kind',
		'bn_conflict_other',
		'bn_conflict_page',
		'bn_conflict_slug',
		'bn_error',
		'bn_verified',
		'bn_email_changed',
		'bn_unsub_status',
		'bn_social_error',
		'bn_provision_error',
		'bn_invite',
		'bn_demo',
		'bn_isolation',
		'bn_bulk',
		'bn_bulk_done',
		'bn_bulk_failed',
		'cat_msg',
		'deleted',
		'delete_error',
		'archived',
		'bn_pf_notice',
		'bn_sent',
		'bn_provision_forum',
		'msg',
		'saved',
		'wizard',
		'kudos_err',
		'registration',
		'bn_verify',
		'bn_verify_email',
		'bn_pending',
		'bn_unsub',
		'uid',
		'sig',
		'redo',
		'_step',
		'invite',
		'key',
		'autologin',
		'_wpnonce',
		'redirect_to',
		'action',
		'loggedout',
	);

	/**
	 * A URL without tracking keys (utm_*, fbclid, gclid, msclkid, ref) or the
	 * one-shot args in ONE_SHOT_ARGS.
	 *
	 * A Space invite still reaches signup through its own pending list, not through
	 * the return URL.
	 *
	 * @param string $url URL.
	 * @return string
	 */
	public static function without_noise_args( string $url ): string {
		$query = (string) wp_parse_url( $url, PHP_URL_QUERY );
		if ( '' === $query ) {
			return $url;
		}
		wp_parse_str( $query, $args );
		$noise = array_merge( array( 'fbclid', 'gclid', 'msclkid', 'ref' ), self::ONE_SHOT_ARGS );
		foreach ( array_keys( $args ) as $name ) {
			if ( 0 === strpos( (string) $name, 'utm_' ) ) {
				$noise[] = (string) $name;
			}
		}

		return remove_query_arg( $noise, $url );
	}

	/**
	 * Whether a return page is generic: the home page or a main hub (activity, people,
	 * spaces, notifications, messages index).
	 *
	 * Owner ruling 2026-12-03: after logging in or onboarding, a specific page the
	 * member was going to (a Space, a post, a profile) wins, and a generic one gives
	 * way to the owner's After login / After onboarding setting. Paths come from the
	 * page mapping, so a renamed hub is still recognised. A query makes a link
	 * specific (/?p=42, /members/?type=coach).
	 *
	 * @param string $url Return page.
	 * @return bool
	 */
	public static function is_generic_destination( string $url ): bool {
		if ( '' !== (string) wp_parse_url( self::without_noise_args( $url ), PHP_URL_QUERY ) ) {
			return false;
		}
		$path = untrailingslashit( (string) wp_parse_url( $url, PHP_URL_PATH ) );
		foreach ( array( home_url( '/' ), self::activity_url(), self::people_url(), self::spaces_url(), self::notifications_url(), self::messages_url() ) as $hub ) {
			if ( untrailingslashit( (string) wp_parse_url( $hub, PHP_URL_PATH ) ) === $path ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Return the email-verification screen URL — a sub-route of the auth hub.
	 *
	 * This is the status screen the verification + email-change flows redirect
	 * to. The tokenized link inside the verification email is separate (it rides
	 * a query var on home_url so it works regardless of this slug).
	 *
	 * @return string
	 */
	public static function verify_url(): string {
		/**
		 * Filter the email-verification screen URL.
		 *
		 * @param string $url Default {auth}/verify/ URL.
		 */
		return (string) apply_filters( 'buddynext_verify_url', trailingslashit( self::auth_url() ) . 'verify/' );
	}

	/**
	 * Return the password-reset URL — a sub-route of the auth hub.
	 *
	 * Serves both steps: the request form (no query args) and the
	 * set-new-password form (reached with ?key=...&login=... from the email).
	 *
	 * @return string
	 */
	public static function reset_url(): string {
		/**
		 * Filter the "Forgot password?" page BuddyNext links to.
		 *
		 * The link in the reset email always opens the BuddyNext reset screen
		 * (reset_screen_url()), because only that screen reads its key.
		 *
		 * @param string $url Default {auth}/reset/ URL.
		 */
		return self::filter_auth_url( 'buddynext_reset_url', self::reset_screen_url() );
	}

	/**
	 * The BuddyNext reset screen itself, never filtered: the set-new-password step
	 * (?key=...&login=... from the email) only works there.
	 *
	 * @return string
	 */
	public static function reset_screen_url(): string {
		return trailingslashit( self::auth_url() ) . 'reset/';
	}

	/**
	 * Return the Onboarding hub base URL.
	 *
	 * @return string
	 */
	public static function onboarding_url(): string {
		return self::hub_url( 'buddynext_slug_onboarding', 'buddynext_page_onboarding' );
	}

	/**
	 * Return the Community Admin Panel URL.
	 *
	 * @return string
	 */
	public static function community_admin_url(): string {
		return self::hub_url( 'buddynext_slug_community_admin', 'buddynext_page_community_admin' );
	}

	/**
	 * Return the Community Admin report queue URL (the panel opens on space moderation).
	 *
	 * @return string
	 */
	public static function community_admin_moderation_url(): string {
		return trailingslashit( self::community_admin_url() ) . 'moderation/';
	}

	/**
	 * Check whether a profile slug is available for a given user to claim.
	 *
	 * THE RULE: this must refuse everything resolve_user() can resolve. The two
	 * are a matched pair — one decides who owns a URL, the other decides who may
	 * take one — and when they disagree the gap is claimable.
	 *
	 * They did disagree. resolve_user() has always resolved by bn_profile_slug,
	 * then user-{id}, then user_nicename. This checked only the FIRST of the
	 * three, so every member without a custom slug — who routes by nicename, the
	 * default for a whole site — read as "available" and another member could
	 * take their profile URL. Verified before the fix: is_slug_available(
	 * 'sim_member', $other ) returned true and PUT /me/profile-slug returned 200
	 * with the victim's own URL (Basecamp 10251987462).
	 *
	 * Every writer funnels through here — the REST set and check routes, the
	 * admin member editor, ProfileService::save and onboarding — so the union is
	 * enforced once rather than five times.
	 *
	 * A slug is unavailable when:
	 *   - Another user already holds it as bn_profile_slug usermeta.
	 *   - Another user holds it as their user_nicename.
	 *   - It matches the reserved "user-{numeric_id}" pattern for another user.
	 *   - It is a reserved word (see buddynext_reserved_profile_slugs).
	 *
	 * @since 1.0.0
	 *
	 * @since 1.3.0 Added $is_admin_actor.
	 *
	 * @param string $slug           Proposed slug (sanitized with sanitize_title internally).
	 * @param int    $user_id        User requesting the slug (excluded from conflict checks).
	 * @param bool   $is_admin_actor True when a site administrator assigns the slug
	 *                               (wp-admin Edit Member): impersonation words are
	 *                               allowed, route words still are not.
	 * @return bool True when the slug is available.
	 */
	public static function is_slug_available( string $slug, int $user_id, bool $is_admin_actor = false ): bool {
		return null === self::slug_refusal( $slug, $user_id, $is_admin_actor );
	}

	/**
	 * Why a profile slug cannot be claimed by this user, or null when it can.
	 *
	 * The same checks as is_slug_available(), with the answer a member needs:
	 * an unusable handle (Handle::validate()'s own error), a reserved word
	 * (`handle_reserved`) or one somebody holds (`slug_taken`). A reserved word
	 * used to read as "already taken", which sent people hunting for a free
	 * variant of a name nobody may use.
	 *
	 * @since 1.3.0
	 *
	 * @param string $slug           Proposed slug (sanitized with sanitize_title internally).
	 * @param int    $user_id        User requesting the slug.
	 * @param bool   $is_admin_actor True when a site administrator assigns the slug.
	 * @return \WP_Error|null
	 */
	public static function slug_refusal( string $slug, int $user_id, bool $is_admin_actor = false ): ?\WP_Error {
		$slug = sanitize_title( $slug );
		if ( '' === $slug ) {
			return \BuddyNext\Profile\Handle::taken_error();
		}

		// Usable at all? Charset and length, before any uniqueness lookup — an
		// unusable handle is not "taken", it is not a handle. Handle::validate()
		// owns both rules so the five writers that reach this function cannot
		// disagree about what a handle is.
		//
		// The charset half matters more than it looks: sanitize_title() PERCENT-
		// ENCODES anything outside Latin, so an emoji became %f0%9f%98%80 and a
		// non-Latin script became a run of %-escapes. Both were accepted with a
		// 200, produced a double-encoded profile URL, and were unmentionable —
		// Handle::mention_regex() stops at `%`, so the member could never be
		// @mentioned again. HandleRepair already used is_safe() to repair
		// nicenames in that state; nothing stopped a member creating one here.
		$valid = \BuddyNext\Profile\Handle::validate( $slug );
		if ( is_wp_error( $valid ) ) {
			return $valid;
		}

		// Block the reserved "user-{id}" pattern for any other user's ID.
		if ( preg_match( '/^user-(\d+)$/', $slug, $m ) && (int) $m[1] !== $user_id ) {
			return \BuddyNext\Profile\Handle::taken_error();
		}

		if ( self::is_reserved_profile_slug( $slug, $is_admin_actor ) ) {
			return \BuddyNext\Profile\Handle::reserved_error();
		}

		// A handle somebody USED to hold stays theirs. Without this, Alice renames,
		// Bob takes @alice, and every mention of @alice written before the rename
		// silently becomes a mention of Bob — which bites harder in a small
		// community, where people trust the handle precisely because everyone is
		// known. No timer and no cooldown: the history is the protection, and it
		// is the same record that keeps her old links working.
		$previous_owner = \BuddyNext\Profile\Handle::previous_owner( $slug );
		if ( $previous_owner instanceof \WP_User && (int) $previous_owner->ID !== $user_id ) {
			return \BuddyNext\Profile\Handle::taken_error();
		}

		// Another member's username. Sign-in and mentions fall back to the login, so
		// handing it out would split one name between two people. It also keeps a
		// new member's never-shown login-shaped nicename reserved (Handle::apply_default()).
		$login_owner = get_user_by( 'login', $slug );
		if ( $login_owner instanceof \WP_User && (int) $login_owner->ID !== $user_id ) {
			return \BuddyNext\Profile\Handle::taken_error();
		}

		// user_nicename. Checked EVEN IF that member also has a custom slug: the
		// nicename stays a live fallback in resolve_user(), so their old URL still
		// reaches them and handing it to someone else would silently redirect it.
		$nicename_owner = get_user_by( 'slug', $slug );
		if ( $nicename_owner instanceof \WP_User && (int) $nicename_owner->ID !== $user_id ) {
			return \BuddyNext\Profile\Handle::taken_error();
		}

		// Check bn_profile_slug usermeta (indexed; slow-query warning is a false positive).
		// phpcs:disable WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value
		$taken_by_meta = get_users(
			array(
				'meta_key'   => 'bn_profile_slug',
				'meta_value' => $slug,
				'exclude'    => array( $user_id ),
				'number'     => 1,
				'fields'     => 'ID',
			)
		);
		// phpcs:enable WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value

		return empty( $taken_by_meta ) ? null : \BuddyNext\Profile\Handle::taken_error();
	}

	/**
	 * Route words: no one may hold these, administrators included.
	 *
	 * Each is, or is about to be, a path segment BuddyNext routes itself:
	 * /me/..., /members/page/N/ (the directory pager), and the listing words a
	 * members-base route would claim (search, new, all...). A member holding one
	 * shadows the route, and by then the word is in links people have shared.
	 *
	 * @since 1.3.0
	 */
	public const RESERVED_ROUTE_SLUGS = array( 'me', 'edit', 'settings', 'admin', 'search', 'new', 'all', 'page' );

	/**
	 * Impersonation words: a member may not take these, an administrator may assign them.
	 *
	 * Handles a member could use to pose as the site or its staff ("@support",
	 * "@moderator") or as one of its doors. A community that runs a real support
	 * account gives it the handle from wp-admin > Edit Member. Every page's slug
	 * (hub_profile_slugs()) joins this tier, read from the page mapping.
	 *
	 * @since 1.3.0
	 * @since 1.3.1 Page slugs come from the hub registry, not this list; adds the brand.
	 */
	public const RESERVED_IMPERSONATION_SLUGS = array(
		'administrator',
		'moderator',
		'mod',
		'support',
		'help',
		'staff',
		'team',
		'official',
		'system',
		'root',
		'login',
		'logout',
		'register',
		'api',
		'wp-admin',
		'buddynext',
	);

	/**
	 * Profile slugs the given actor may not claim.
	 *
	 * The ONE reserved-names list, in two tiers: route words block everyone;
	 * impersonation words block members but an administrator may assign them.
	 * Every handle door reads it through is_slug_available(),
	 * is_reserved_profile_slug(), Handle::set() or the registration checks, so
	 * the sign-up form, the email-derived login, profile edit, REST and
	 * wp-admin cannot disagree.
	 *
	 * The list gates CLAIMS, not holders: a member who already holds a word
	 * keeps it (Handle::set() lets a member keep their own handle).
	 *
	 * Owners extend it through the filter (a brand term, a landing page they
	 * intend to add); an owner who wants none of it can return an empty array.
	 *
	 * @since 1.1.6
	 * @since 1.3.0 Two tiers; added $is_admin_actor.
	 *
	 * @param bool $is_admin_actor True when a site administrator assigns the slug.
	 * @return string[] Sanitized, lowercase slugs.
	 */
	public static function reserved_profile_slugs( bool $is_admin_actor = false ): array {
		$reserved = $is_admin_actor
			? self::RESERVED_ROUTE_SLUGS
			: array_merge( self::RESERVED_ROUTE_SLUGS, self::RESERVED_IMPERSONATION_SLUGS, self::hub_profile_slugs() );

		/**
		 * Filter the profile slugs no member may claim.
		 *
		 * @since 1.1.6
		 * @since 1.3.0 Added $is_admin_actor. The default list for an
		 *              administrator holds route words only.
		 *
		 * @param string[] $reserved       Reserved slugs for this actor.
		 * @param bool     $is_admin_actor True when a site administrator assigns the slug.
		 */
		$reserved = (array) apply_filters( 'buddynext_reserved_profile_slugs', $reserved, $is_admin_actor );

		return array_values( array_filter( array_map( 'sanitize_title', $reserved ) ) );
	}

	/**
	 * Every page's slug, from the page mapping: each registered hub (Free, Pro and
	 * bridges) at its current slug and its default one, so renaming a page
	 * reserves the new word. Before the registry fills, the core map stands in.
	 *
	 * @since 1.3.1
	 *
	 * @return string[]
	 */
	private static function hub_profile_slugs(): array {
		$pairs = array();
		foreach ( HubRegistry::instance()->all() as $hub ) {
			$pairs[ $hub->slug_option ] = $hub->default_slug;
		}
		if ( array() === $pairs ) {
			$pairs = CoreHubs::DEFAULT_SLUGS;
		}

		// From the autoloaded options (a saved slug is autoloaded), so a hub whose slug
		// was never saved costs no query; sign-up derives logins in a tight budget.
		$saved = wp_load_alloptions();
		$slugs = array();
		foreach ( $pairs as $option => $default ) {
			$slugs[] = $default;
			$slugs[] = trim( (string) ( $saved[ $option ] ?? '' ) );
		}
		return array_filter( $slugs );
	}

	/**
	 * Whether a handle or login is reserved for the given actor.
	 *
	 * Normalised the way WordPress turns a login into a nicename
	 * (sanitize_title), so "Support", "support." and "SUPPORT" all match.
	 *
	 * @since 1.3.0
	 *
	 * @param string $slug           Proposed handle or login.
	 * @param bool   $is_admin_actor True when a site administrator assigns it.
	 * @return bool
	 */
	public static function is_reserved_profile_slug( string $slug, bool $is_admin_actor = false ): bool {
		$slug = sanitize_title( $slug );
		return '' !== $slug && in_array( $slug, self::reserved_profile_slugs( $is_admin_actor ), true );
	}

	// ── Private helpers ───────────────────────────────────────────────────────

	/**
	 * Resolve a URL slug to a WordPress user.
	 *
	 * Check order:
	 *   1. bn_profile_slug usermeta (custom slug set by the member).
	 *   2. Reserved "user-{id}" pattern (system default).
	 *   3. user_nicename fallback.
	 *
	 * @param string $slug URL-decoded, sanitized slug.
	 * @return WP_User|null
	 */
	private function resolve_user( string $slug ): ?WP_User {
		// 1. Custom slug set by the member (meta lookup is intentional — indexed column).
		// phpcs:disable WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value
		$by_meta = get_users(
			array(
				'meta_key'   => 'bn_profile_slug',
				'meta_value' => $slug,
				'number'     => 1,
			)
		);
		// phpcs:enable WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value
		if ( ! empty( $by_meta ) ) {
			return $by_meta[0] instanceof WP_User ? $by_meta[0] : null;
		}

		// 2. Reserved "user-{id}" pattern.
		if ( preg_match( '/^user-(\d+)$/', $slug, $m ) ) {
			$by_id = get_user_by( 'ID', (int) $m[1] );
			return $by_id instanceof WP_User ? $by_id : null;
		}

		// 3. user_nicename fallback.
		$by_nicename = get_user_by( 'slug', $slug );
		if ( $by_nicename instanceof WP_User ) {
			return $by_nicename;
		}

		// 4. A handle this member used before. Nobody else can take it
		// (is_slug_available()), and mentions already resolve it (Handle::resolve()),
		// so the old profile address keeps reaching the same person, as the Handle
		// field promises - unless it was built from their email address.
		return \BuddyNext\Profile\Handle::linked_previous_owner( $slug );
	}

	/**
	 * Resolve a space URL slug to its primary-key ID.
	 *
	 * @param string $slug URL-decoded, sanitized slug.
	 * @return int Space ID, or 0 when not found.
	 */
	private function resolve_space( string $slug ): int {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$space_id = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT id FROM {$wpdb->prefix}bn_spaces WHERE slug = %s LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$slug
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		return (int) $space_id;
	}

	/**
	 * Read a hub's slug from options, falling back to a sensible default.
	 *
	 * @param string $option_name The option key, e.g. 'buddynext_slug_activity'.
	 * @param string $fallback    Default slug value when option is empty.
	 * @return string
	 */
	private static function hub_slug( string $option_name, string $fallback ): string {
		$slug = (string) get_option( $option_name, $fallback );
		$slug = trim( $slug );
		return '' !== $slug ? $slug : $fallback;
	}

	/**
	 * Return the built-in default slug for a hub slug option.
	 *
	 * @param string $option_name The option key.
	 * @return string
	 */
	private static function default_slug( string $option_name ): string {
		// The registry covers core and addon hubs. Before init it is still empty,
		// so core hubs fall back to their plain map; an option neither knows is a
		// caller bug, not a hub with a 'community' slug.
		foreach ( HubRegistry::instance()->all() as $hub ) {
			if ( $hub->slug_option === $option_name ) {
				return $hub->default_slug;
			}
		}
		if ( isset( CoreHubs::DEFAULT_SLUGS[ $option_name ] ) ) {
			return CoreHubs::DEFAULT_SLUGS[ $option_name ];
		}
		// Unknown option: surface it in debug rather than silently routing to a
		// slug no hub owns. Empty means "no default", so hub_slug() falls back to
		// whatever the option stores (or '').
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			_doing_it_wrong( __METHOD__, esc_html( "No registered hub owns slug option '{$option_name}'." ), '1.2.0' );
		}
		return '';
	}
}
