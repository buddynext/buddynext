<?php
/**
 * Native private-community lockdown.
 *
 * When enabled (Settings → Privacy & Data → Private Community), every
 * BuddyNext-routed front-end page AND its REST data require login — only the auth
 * surface (login / register / password-reset / verify) stays public. This closes
 * the gap a paying customer hit (Zoho #40662): BuddyNext serves its pages through
 * its own routing, so a membership plugin (Paid Memberships Pro / WP Fusion) that
 * only gates WordPress pages never saw those routes and the community leaked to
 * logged-out visitors. Rather than depend on a third-party gate reaching our
 * routes, we make the pages + data unreachable when logged out, natively.
 *
 * Two seams:
 *   - Pages: PageRouter::dispatch_hub_template() redirects logged-out hub visitors
 *            to the auth page (this class only supplies is_enabled()).
 *   - REST:  gate_rest() below returns 401 (403 to a signed-in member) for any buddynext(-pro)/v1 route except
 *            the /auth/ surface, so the data cannot be read out from under the pages.
 *
 * @package BuddyNext\Core
 */

declare( strict_types=1 );

namespace BuddyNext\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Private-community access control.
 */
final class PrivateCommunity {

	/**
	 * Option storing the on/off toggle (registered via the Privacy settings
	 * descriptor; default off — communities are public unless the owner opts in).
	 *
	 * @var string
	 */
	public const OPTION = 'buddynext_private_community';

	/**
	 * Whether private-community mode is on.
	 *
	 * @return bool
	 */
	public static function is_enabled(): bool {
		return (bool) get_option( self::OPTION, false );
	}

	/**
	 * Blocks a guest needs to join or sign in, small ones that print nothing for a guest, and one file the owner put on a page.
	 */
	private const OPEN_BLOCKS = array(
		'buddynext/membership-*',
		'buddynext/header-user-menu',
		'buddynext/search-bar',
		'buddynext/notification-bell',
		'buddynext/profile-completion-bar',
		'buddynext/follow-button',
		'buddynext/connection-button',
		'wb-gamification/user-status-bar',
		'mvs/media-player',
		'mvs/pdf-viewer',
		'mvs/pro-document-embed',
	);

	/**
	 * The same for shortcodes. members_only is the owner's own page content.
	 */
	private const OPEN_SHORTCODES = array(
		'buddynext_auth',
		'buddynext_user_menu',
		'buddynext_membership_*',
		'buddynext_my_membership',
		'buddynext_plan_button',
		'buddynext_members_only',
		'mvs_player',
		'mvs_pdf_viewer',
		'mvs_document',
		'mvs_lock_overlay',
	);

	/**
	 * Learnomy's private-academy gate: on when Learnomy's own toggle is on OR
	 * this community is private.
	 *
	 * @param bool $required Learnomy's own require-login setting.
	 * @return bool
	 */
	public static function require_login_for_learnomy( $required ): bool {
		return self::require_login( $required );
	}

	/**
	 * A partner's own "require login for content" gate with this community's added.
	 *
	 * On when the partner's own setting is on OR this community is private. It adds to the partner's value
	 * and never replaces it, so an owner who runs a public academy or event calendar inside a private
	 * community can still return false from the partner's filter after this one.
	 *
	 * @since 1.3.0
	 *
	 * @param mixed $required The partner's own require-login setting.
	 * @return bool
	 */
	public static function require_login( $required ): bool {
		return (bool) $required || self::is_enabled();
	}

	/**
	 * Whether the current visitor may access the private community.
	 *
	 * The single access seam for membership plugins. Defaults to
	 * is_user_logged_in(); Paid Memberships Pro, WP Fusion, MemberPress, and the
	 * like filter `buddynext_private_community_can_access` to decide on their own
	 * terms — e.g. only a logged-in member with an active plan / required tag
	 * passes. Return false for a logged-in non-member to send them to the login
	 * (or upgrade) page like a guest; return true to grant access. Applied to BOTH
	 * the page redirect and the REST 401 gate, so one hook controls the whole
	 * surface. A deeper first-party PMP / WP Fusion integration is planned; this
	 * filter is the stable seam it (and any custom membership logic) hangs off.
	 *
	 * @param bool|null $prior Value decided by a previous callback when used as a
	 *                         filter, or null when called directly. A denial is
	 *                         never widened — see the note in the body.
	 * @return bool
	 */
	public static function can_access( $prior = null ): bool {
		/**
		 * Filter whether the current visitor may access a private community.
		 *
		 * @since 1.0.7
		 *
		 * @param bool $can_access Default: whether the visitor is logged in.
		 */
		$allowed = (bool) apply_filters( 'buddynext_private_community_can_access', is_user_logged_in() );

		/*
		 * This method is BOTH a direct call (gate_rest, with no argument) and a
		 * filter callback on the partner contract (mvs_rest_can_access, which
		 * passes the value decided so far). It used to take no parameter at all, so
		 * as a filter it silently DISCARDED whatever a previous callback decided and
		 * answered is_user_logged_in() — turning another gate's denial back into an
		 * allow.
		 *
		 * That made RestHoldGate's hold enforcement depend on filter REGISTRATION
		 * ORDER: the hold survived only because it happens to be added after this
		 * one. Re-order boot and an unverified member silently regains the partner
		 * surface. A gate must not be load-order-sensitive.
		 *
		 * So: never widen. A denial already made stands, whoever made it; this
		 * method can only ever add its own.
		 */
		if ( null !== $prior && ! $prior ) {
			return false;
		}

		return $allowed;
	}

	/**
	 * MediaVerse's REST gate: can_access(), except that a signed-in member may always remove their own phone.
	 *
	 * @since 1.3.5
	 *
	 * @param mixed $prior   Decision so far; a refusal stands.
	 * @param mixed $request Current REST request, or null outside one.
	 * @return bool
	 */
	public static function partner_rest_allows( $prior, $request = null ): bool {
		return self::is_own_device_removal( $request ) ? (bool) $prior : self::can_access( $prior );
	}

	/**
	 * Whether a signed-in member is only taking their own phone off push, which no membership rule may stop:
	 * signing out asks once, and a refusal leaves the phone showing their notifications.
	 *
	 * @param mixed $request Current REST request, or null outside one.
	 * @return bool
	 */
	private static function is_own_device_removal( $request ): bool {
		return is_user_logged_in() && \BuddyNext\Auth\RestHoldGate::removes_own_device( $request );
	}

	/**
	 * Wire the REST gate. The page gate lives in
	 * PageRouter::dispatch_hub_template() (it needs the resolved hub).
	 *
	 * @return void
	 */
	public static function register(): void {
		add_filter( 'rest_pre_dispatch', array( self::class, 'gate_rest' ), 10, 3 );

		// WordPress lists anyone with a published post of any type, so a member who posted a job or an album
		// was named to guests. The blog stays public, and so do the people who write it.
		add_filter( 'rest_user_query', array( self::class, 'only_blog_writers' ) );
		add_filter( 'wp_sitemaps_users_query_args', array( self::class, 'only_blog_writers' ) );
		add_filter( 'oembed_response_data', array( self::class, 'unnamed_link_preview' ), 10, 2 );
		add_filter( 'the_author', array( self::class, 'unnamed_feed_author' ) );
		add_filter( 'get_the_author_user_url', array( self::class, 'unnamed_feed_website' ), 10, 2 );
		add_action( 'template_redirect', array( self::class, 'gate_author_page' ), 1 ); // Before redirect_canonical() names the member of ?author=5.

		// Blocks, shortcodes and widgets print the community on the site's ordinary pages, which no hub gate covers.
		add_filter( 'pre_render_block', array( self::class, 'close_block' ), 10, 2 );
		add_filter( 'pre_do_shortcode_tag', array( self::class, 'close_shortcode' ), 10, 2 );
		add_filter( 'widget_display_callback', array( self::class, 'close_widget' ), 10, 2 );

		// Extend the same lockdown to MediaVerse's REST surface. The BN gate above
		// only covers the buddynext(-pro)/v1 namespace, so mvs/v1 (media, DMs,
		// tags, profiles) stayed readable logged-out on a private community. Rather
		// than reach into another plugin's namespace, we drive MediaVerse's OWN
		// gate through the filters it exposes — so this one setting seals both, and
		// MediaVerse standalone (nobody setting these) is unaffected. Any other
		// integration can adopt the same two-filter contract.
		add_filter( 'mvs_rest_require_auth', array( self::class, 'is_enabled' ) );
		add_filter( 'mvs_rest_can_access', array( self::class, 'partner_rest_allows' ), 10, 2 );

		// MediaVerse's page-layer gate (2.3.2+) turns guests away from its
		// server-rendered pages when the filters above arm it. Send them to
		// BN's login page — the same place BN's own gated hubs send guests,
		// buddynext_login_url included — instead of wp-login.php.
		add_filter( 'mvs_community_login_url', array( self::class, 'partner_login_url' ), 10, 2 );

		// Same contract, same reason, for Learnomy. A private community whose
		// courses stayed world-readable is the same leak as the MediaVerse one:
		// the owner switched the community private and the catalog, category
		// pages and course REST went on answering logged-out visitors, because
		// Learnomy has its own private-academy toggle nobody had connected.
		//
		// Driving Learnomy's own gate rather than reaching into its routes keeps
		// this reversible from either side: an owner who genuinely runs a public
		// academy inside a private community returns false from
		// learnomy_require_login_for_content, and standalone Learnomy never sees
		// these filters at all. The filter ADDS this gate to Learnomy's own
		// toggle, never replaces it: is_enabled() as the callback threw away the
		// value Learnomy passed, so its private-academy toggle did nothing on any
		// site running BuddyNext.
		add_filter( 'learnomy_require_login_for_content', array( self::class, 'require_login_for_learnomy' ) );
		add_filter( 'learnomy_content_can_access', array( self::class, 'can_access_user' ), 10, 2 );

		// Eventonomy 2.0.0 exposes the same pair, and the wall it raises covers the event page, the embed, the
		// calendar and place pages, the event lists, REST, ICS and the sitemaps. Its pages are served outside
		// BuddyNext's page router, so these filters are the only wall they have. A guest is sent through
		// wp_login_url(), which BuddyNext already points at the community login (PageRouter::core_login_url),
		// and returns to the event afterwards. Inert on an Eventonomy that never asks.
		add_filter( 'evnm_require_login_for_content', array( self::class, 'require_login' ) );
		add_filter( 'evnm_content_can_access', array( self::class, 'can_access_user' ), 10, 2 );

		// The same pair in Career Board (jobs, companies, resumes), Listora (listings) and Jetonomy (forums).
		// Inert until the installed version asks.
		foreach ( array( 'wcb', 'wb_listora', 'jetonomy' ) as $partner ) {
			add_filter( "{$partner}_require_login_for_content", array( self::class, 'require_login' ) );
			add_filter( "{$partner}_content_can_access", array( self::class, 'can_access_user' ), 10, 2 );
		}

		// Where a held member clears the hold, asked before a partner says "contact the site owner". Not
		// partner_login_url(): its login page answer would loop a signed-in member who has no hold.
		foreach ( array( 'evnm', 'wcb', 'wb_listora' ) as $partner ) {
			add_filter( "{$partner}_hold_page_url", array( self::class, 'partner_hold_url' ) );
		}
	}

	/**
	 * Where MediaVerse sends a visitor its page gate turns away.
	 *
	 * A held member (unverified, forced 2FA, an add-on's plan hold) goes to the
	 * page that clears the hold, as BuddyNext's own gates send them; telling a
	 * signed-in member to log in was a dead end. Everyone else goes to BuddyNext's
	 * login page, which brings them back to the page they asked for.
	 *
	 * @param string $url         Address so far (unused: BuddyNext's login page answers).
	 * @param string $destination The page the visitor asked for.
	 * @return string
	 */
	public static function partner_login_url( $url = '', $destination = '' ): string {
		$hold = ( new \BuddyNext\Auth\RestHoldGate() )->hold_page_url();
		return '' !== $hold ? $hold : PageRouter::login_url( (string) $destination );
	}

	/**
	 * The page where the current member clears the hold that keeps them out, else the address given.
	 *
	 * @param string $url Address so far.
	 * @return string
	 */
	public static function partner_hold_url( $url = '' ): string {
		$hold = ( new \BuddyNext\Auth\RestHoldGate() )->hold_page_url();
		return '' !== $hold ? $hold : (string) $url;
	}

	/**
	 * Answer Learnomy's per-viewer half of the private-academy gate.
	 *
	 * Learnomy asks about a SPECIFIC user - `can_view_course()` is routinely
	 * asked about someone other than the current visitor - while this class only
	 * knows about the visitor making the request. Answering the community rule
	 * for a question about somebody else would apply the wrong person's
	 * membership, so anything that is not about the current viewer passes
	 * through untouched.
	 *
	 * @param bool $allowed Decision so far.
	 * @param int  $user_id Viewer Learnomy is asking about; 0 for anonymous.
	 * @return bool
	 */
	public static function can_access_user( $allowed, $user_id = 0 ): bool {
		// Community open: the partner asks because of its own private setting, so its own answer stands.
		if ( ! self::is_enabled() || get_current_user_id() !== (int) $user_id ) {
			return (bool) $allowed;
		}

		// A member held out of the community (an unverified email, a plan the community requires) is held out of
		// a partner's pages too: the private community wall is about who may be inside, not only who is signed in.
		// A suspension counts only on a write (current_member_is_held() reads the real HTTP method): reading
		// stays open, and a partner write that asks this wall (a Learnomy enrolment, review or lesson
		// completion) is still refused.
		if ( ( new \BuddyNext\Auth\RestHoldGate() )->current_member_is_held() ) {
			return false;
		}

		return self::can_access( $allowed );
	}

	/**
	 * Block BuddyNext REST data for logged-out visitors while private mode is on.
	 *
	 * The /auth/ surface stays open so a guest can still log in, register, reset a
	 * password, verify email, or refresh a nonce; every other buddynext(-pro)/v1
	 * route returns 401. Other namespaces are not touched, except one member's record
	 * in wp/v2/users. Runs before dispatch so no controller callback executes.
	 *
	 * @param mixed            $result  Pre-dispatch short-circuit (WP_Error/response) or null.
	 * @param \WP_REST_Server  $server  REST server (unused).
	 * @param \WP_REST_Request $request Current request.
	 * @return mixed Unchanged result, or a 401 WP_Error for a gated route.
	 */
	public static function gate_rest( $result, $server, $request ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- $server is part of the rest_pre_dispatch signature.
		if ( null !== $result || ! self::is_enabled() || self::can_access() ) {
			return $result;
		}
		if ( ! $request instanceof \WP_REST_Request || self::is_own_device_removal( $request ) ) {
			return $result;
		}

		// Normalise the route: WordPress dispatches routes case-insensitively, so a
		// case-sensitive namespace test here read /BuddyNext/v1/Spaces as "not ours"
		// and let it reach a __return_true controller — the private-community bypass
		// (Zoho #41763). Matched against lower-cased literals below via the same seam.
		$route = RestRoute::normalize( $request );
		// One member by number, from WordPress's own list (see only_blog_writers()).
		if ( preg_match( '#^/wp/v2/users/(\d+)$#', $route, $user ) && self::is_hidden_member( (int) $user[1] ) ) {
			return self::rest_refusal();
		}
		// Only our namespaces.
		if ( ! preg_match( '#^/buddynext(?:-pro)?/v1/#', $route ) ) {
			return $result;
		}
		/**
		 * Route prefixes EXEMPT from the private-community gate.
		 *
		 * For routes whose caller is legitimately never logged in. This started
		 * as one hardcoded literal for /auth, then a second for /pwa, and each
		 * time the NEXT caller was already broken — Pro's payment webhooks and
		 * its guest-facing membership routes were being 401'd on every private
		 * community, so a paid signup took the money and silently provisioned
		 * nothing (Basecamp 10180597390). A namespace-wide gate cannot keep a
		 * hand-maintained list of every public route in a namespace it does not
		 * own, so the list is now declarative and Pro adds its own.
		 *
		 * Built-ins: /auth so a guest can sign in at all (the whole point of a
		 * login page), /pwa because browsers fetch the manifest without
		 * credentials and the service worker without a nonce — app-shell assets
		 * only, no member data — and the native app's pre-sign-in handshake,
		 * /app/config and /app/strings (site identity, colours, feature flags,
		 * translations: what the sign-in screen needs, no member data). Without
		 * them the app could not even show its sign-in screen on a private
		 * community. Other /app routes stay gated.
		 *
		 * @since 1.1.3
		 * @since 1.3.0 /app/config and /app/strings are exempt by default.
		 *
		 * @param string[]         $exempt  Exempt route prefixes.
		 * @param \WP_REST_Request $request Current request.
		 */
		$exempt = (array) apply_filters(
			'buddynext_private_community_exempt_routes',
			array( '/buddynext/v1/auth', '/buddynext/v1/pwa', '/buddynext/v1/app/config', '/buddynext/v1/app/strings' ),
			$request
		);

		foreach ( $exempt as $prefix ) {
			// Normalise each prefix the same way as the route, so a mixed-case
			// exempt route (or one an add-on registered in another case) still
			// resolves as exempt rather than being wrongly gated.
			$prefix = RestRoute::normalize( (string) $prefix );
			if ( '' === $prefix ) {
				continue;
			}
			// Match the segment, not a bare prefix, so /pwabogus is still gated.
			if ( $route === $prefix || 0 === strpos( $route, $prefix . '/' ) ) {
				return $result;
			}
		}
		return self::rest_refusal();
	}

	/**
	 * Keep a community block from this visitor on a private community.
	 *
	 * @since 1.3.5
	 *
	 * @param string|null         $html  Earlier answer, or null to render the block.
	 * @param array<string,mixed> $block Parsed block.
	 * @return string|null
	 */
	public static function close_block( $html, $block ) {
		$name = (string) ( $block['blockName'] ?? '' );
		return null === $html && self::is_closed( $name, array( 'buddynext/*', 'wb-gamification/*', 'mvs/*' ), self::OPEN_BLOCKS ) ? self::closed_html() : $html;
	}

	/**
	 * The same for a shortcode.
	 *
	 * @since 1.3.5
	 *
	 * @param string|false $html Earlier answer, or false to run the shortcode.
	 * @param string       $tag  Shortcode name.
	 * @return string|false
	 */
	public static function close_shortcode( $html, $tag ) {
		return false === $html && self::is_closed( (string) $tag, array( 'buddynext_*', 'wb_gam_*', 'mvs_*' ), self::OPEN_SHORTCODES ) ? self::closed_html() : $html;
	}

	/**
	 * The same for a BuddyNext widget: a sidebar box goes with its title.
	 *
	 * @since 1.3.5
	 *
	 * @param array<string,mixed>|false $instance Widget settings, false hides it.
	 * @param \WP_Widget                $widget   Widget.
	 * @return array<string,mixed>|false
	 */
	public static function close_widget( $instance, $widget ) {
		// Forward slashes: fnmatch() reads a backslash as an escape.
		return self::is_closed( str_replace( '\\', '/', get_class( $widget ) ), array( 'BuddyNext/Widgets/*' ), array() ) ? false : $instance;
	}

	/**
	 * Whether a named piece of the community is closed to this visitor.
	 *
	 * @param string   $name      Block, shortcode or widget name.
	 * @param string[] $community Name patterns the community answers for.
	 * @param string[] $open      Name patterns that stay open.
	 * @return bool
	 */
	private static function is_closed( string $name, array $community, array $open ): bool {
		$matches = static fn( array $patterns ): bool => (bool) array_filter( $patterns, static fn( string $pattern ): bool => fnmatch( $pattern, $name ) );
		return $matches( $community ) && ! $matches( $open ) && self::is_enabled() && ! self::can_access();
	}

	/**
	 * What stands in place of a closed block or shortcode.
	 *
	 * @return string
	 */
	private static function closed_html(): string {
		$html = esc_html__( 'This community is private.', 'buddynext' );
		if ( ! is_user_logged_in() ) {
			$html .= sprintf( ' <a href="%s">%s</a>', esc_url( PageRouter::login_url() ), esc_html__( 'Log in', 'buddynext' ) );
		}
		return '<p class="bn-login-required">' . $html . '</p>';
	}

	/**
	 * What a refused REST request is told.
	 *
	 * @return \WP_Error
	 */
	private static function rest_refusal(): \WP_Error {
		return new \WP_Error(
			'buddynext_private_community',
			is_user_logged_in() ? __( 'This community is private, and your account does not have access to it.', 'buddynext' ) : __( 'This community is private. Please log in to view it.', 'buddynext' ),
			// 403 for a signed-in member a membership plugin refuses: the apps end the session on a 401.
			array( 'status' => rest_authorization_required_code() )
		);
	}

	/**
	 * Keep members out of WordPress's own user lists (REST and sitemap) while the community is closed to this visitor.
	 *
	 * @since 1.3.5
	 *
	 * @param array<string,mixed> $args WP_User_Query arguments.
	 * @return array<string,mixed>
	 */
	public static function only_blog_writers( $args ): array {
		$args = (array) $args;
		if ( self::is_enabled() && ! self::can_access() ) {
			$args['has_published_posts'] = array( 'post' );
		}
		return $args;
	}

	/**
	 * Send a visitor who opens a member's author page to the login page. A blog writer's page stays public.
	 *
	 * @since 1.3.5
	 *
	 * @return void
	 */
	public static function gate_author_page(): void {
		if ( ! is_author() || ! self::is_enabled() || self::can_access() || ! self::is_hidden_member( (int) get_queried_object_id() ) ) {
			return;
		}
		wp_safe_redirect( self::partner_login_url() );
		exit;
	}

	/**
	 * Name the site, not the member, in WordPress's link preview of something a member published.
	 *
	 * @since 1.3.5
	 *
	 * @param array<string,mixed> $data Preview data.
	 * @param \WP_Post            $post Post being previewed.
	 * @return array<string,mixed>
	 */
	public static function unnamed_link_preview( $data, $post ): array {
		$data = (array) $data;
		if ( self::is_enabled() && ! self::can_access() && self::is_hidden_member( (int) $post->post_author ) ) {
			$data['author_name'] = buddynext_site_name(); // As core does for a post without an author.
			$data['author_url']  = get_home_url();
		}
		return $data;
	}

	/**
	 * Name the site, not the member, in WordPress's RSS and Atom feeds.
	 *
	 * @since 1.3.5
	 *
	 * @param string|null $name Author's display name.
	 * @return string|null
	 */
	public static function unnamed_feed_author( $name ) {
		if ( is_feed() && self::is_enabled() && ! self::can_access() && self::is_hidden_member( (int) get_the_author_meta( 'ID' ) ) ) {
			return buddynext_site_name();
		}
		return $name;
	}

	/**
	 * Leave the member's website out of WordPress's Atom feed.
	 *
	 * @since 1.3.5
	 *
	 * @param string   $url     Author's website.
	 * @param int|bool $user_id Author.
	 * @return string
	 */
	public static function unnamed_feed_website( $url, $user_id ): string {
		return is_feed() && self::is_enabled() && ! self::can_access() && self::is_hidden_member( (int) $user_id ) ? '' : (string) $url;
	}

	/**
	 * Whether this visitor may not be shown this member: not themselves, and not someone who writes the public blog.
	 *
	 * @param int $user_id Member.
	 * @return bool
	 */
	private static function is_hidden_member( int $user_id ): bool {
		return get_current_user_id() !== $user_id && 0 === (int) count_user_posts( $user_id, 'post', true );
	}
}
