<?php // phpcs:disable WordPress.Files.FileName.NotHyphenatedLowercase,WordPress.Files.FileName.InvalidClassFileName -- PSR-4 naming used throughout this plugin.
/**
 * BuddyNext shortcode registration service — Hub + Endpoint model.
 *
 * Registers eight hub shortcodes. Each shortcode reads the current
 * hub query vars (set by PageRouter::set_hub_vars) and routes to the correct
 * template for the active endpoint.
 *
 *   [buddynext_activity]        Activity hub — feed, explore, hashtag, search, leaderboard
 *   [buddynext_people]          People hub   — directory, profile, edit, connections
 *   [buddynext_spaces]          Spaces hub   — directory, space home, members, settings, etc.
 *   [buddynext_messages]        Messages hub — list, thread, requests (auth-gated)
 *   [buddynext_notifications]   Notifications (auth-gated)
 *   [buddynext_auth]            Auth — login, register, password reset
 *   [buddynext_community_admin] Community admin surface
 *   [buddynext_search]          Global search
 *
 * @package BuddyNext\Shortcodes
 * @since   1.0.0
 */

declare( strict_types=1 );

namespace BuddyNext\Shortcodes;

use BuddyNext\Core\Container;
use BuddyNext\Core\PageRouter;

/**
 * Registers and handles BuddyNext hub shortcodes.
 */
class ShortcodeService {

	// ── Boot ──────────────────────────────────────────────────────────────────

	/**
	 * Register all hub shortcodes.
	 *
	 * @return void
	 */
	public function init(): void {
		add_shortcode( 'buddynext_activity', array( $this, 'render_activity' ) );
		add_shortcode( 'buddynext_people', array( $this, 'render_people' ) );
		add_shortcode( 'buddynext_spaces', array( $this, 'render_spaces' ) );
		add_shortcode( 'buddynext_messages', array( $this, 'render_messages' ) );
		add_shortcode( 'buddynext_notifications', array( $this, 'render_notifications' ) );
		add_shortcode( 'buddynext_auth', array( $this, 'render_auth' ) );
		add_shortcode( 'buddynext_community_admin', array( $this, 'render_community_admin' ) );
		add_shortcode( 'buddynext_search', array( $this, 'render_search' ) );
	}

	// ── Shortcode handlers ────────────────────────────────────────────────────

	/**
	 * Render the Activity hub shortcode.
	 *
	 * Routes by bn_activity_action query var:
	 *   explore     → feed/explore.php
	 *   hashtag     → hashtags/feed.php  (bn_hashtag = sanitized tag slug)
	 *   search      → search/results.php (?q=… from GET)
	 *   leaderboard → gamification/leaderboard.php
	 *   (default)   → feed/home.php
	 *
	 * @param array<string, mixed>|string $_atts Shortcode attributes (unused).
	 * @return string HTML output.
	 */
	public function render_activity( $_atts ): string { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
		$this->enqueue_shell( 'feed', 'explore', 'hashtags', 'search', 'gamification' );

		$action = (string) get_query_var( 'bn_activity_action', '' );

		switch ( $action ) {
			case 'explore':
				return $this->capture( 'feed/explore.php', array() );

			case 'hashtag':
				return $this->capture(
					'hashtags/feed.php',
					array( 'hashtag_slug' => \BuddyNext\Hashtags\HashtagService::slug_from_request() )
				);

			case 'search':
				return $this->capture(
					'search/results.php',
					array( 'query' => sanitize_text_field( wp_unslash( $_GET['q'] ?? '' ) ) ) // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				);

			case 'leaderboard':
				return $this->capture( 'gamification/leaderboard.php', array() );

			default:
				return $this->capture( 'feed/home.php', array() );
		}
	}

	/**
	 * Render the People hub shortcode.
	 *
	 * When no user slug is present, shows the member directory.
	 * When a slug is resolved, routes by bn_profile_action:
	 *   edit        → profile/edit.php  (owner or edit-any holder; others see the profile)
	 *   connections → profile/connections.php
	 *   (default)   → profile/view.php
	 *
	 * @param array<string, mixed>|string $atts Shortcode attributes.
	 * @return string HTML output.
	 */
	public function render_people( $atts ): string {
		$this->enqueue_shell( 'members', 'profile', 'connections' );

		$atts      = shortcode_atts( array( 'view' => '' ), $atts, 'buddynext_people' );
		$view      = (string) $atts['view'];
		$user_slug = (string) get_query_var( 'bn_user_slug', '' );

		// No user slug — decide by view mode.
		if ( '' === $user_slug ) {
			// view=profile: show the current user's own profile (redirect guests to login).
			if ( 'profile' === $view ) {
				if ( ! is_user_logged_in() ) {
					return $this->login_required_html();
				}
				return $this->capture( 'profile/view.php', array( 'user_id' => get_current_user_id() ) );
			}
			// Default (members hub): show the member directory.
			return $this->capture( 'directory/members.php', array() );
		}

		$user_id = (int) get_query_var( 'bn_resolved_user_id', 0 );
		$action  = (string) get_query_var( 'bn_profile_action', '' );

		switch ( $action ) {
			case 'edit':
				if ( ! is_user_logged_in() ) {
					return $this->login_required_html();
				}

				// The profile owner, or someone holding "Edit anyone's profile" (the
				// same gate as profile/edit.php and the REST route).
				if ( get_current_user_id() !== $user_id && ! buddynext_can( get_current_user_id(), 'buddynext-profile/edit-any' ) ) {
					return $this->capture( 'profile/view.php', array( 'user_id' => $user_id ) );
				}

				return $this->capture( 'profile/edit.php', array( 'user_id' => $user_id ) );

			case 'connections':
				return $this->capture( 'profile/connections.php', array( 'user_id' => $user_id ) );

			default:
				return $this->capture( 'profile/view.php', array( 'user_id' => $user_id ) );
		}
	}

	/**
	 * Render the Spaces hub shortcode.
	 *
	 * When no space slug is present, shows the spaces directory.
	 * When a slug is resolved, routes by bn_space_action:
	 *   members    → spaces/members.php
	 *   settings   → spaces/settings.php
	 *   moderation → spaces/moderation.php
	 *   admin      → spaces/admin.php
	 *   (default)  → spaces/home.php
	 *
	 * @param array<string, mixed>|string $_atts Shortcode attributes (unused).
	 * @return string HTML output.
	 */
	public function render_spaces( $_atts ): string { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
		$this->enqueue_shell( 'spaces' );

		$space_slug = (string) get_query_var( 'bn_space_slug', '' );

		if ( '' === $space_slug ) {
			return $this->capture( 'spaces/directory.php', array() );
		}

		$space_id = (int) get_query_var( 'bn_resolved_space_id', 0 );
		$action   = (string) get_query_var( 'bn_space_action', '' );

		switch ( $action ) {
			case 'members':
				return $this->capture( 'spaces/members.php', array( 'space_id' => $space_id ) );

			case 'settings':
				return $this->capture( 'spaces/settings.php', array( 'space_id' => $space_id ) );

			case 'moderation':
				return $this->capture( 'spaces/moderation.php', array( 'space_id' => $space_id ) );

			case 'admin':
				return $this->capture( 'spaces/admin.php', array( 'space_id' => $space_id ) );

			default:
				return $this->capture( 'spaces/home.php', array( 'space_id' => $space_id ) );
		}
	}

	/**
	 * Render the Messages hub shortcode.
	 *
	 * Requires login. Routes by bn_msg_action / bn_conv_id:
	 *   bn_msg_action=requests → messages/requests.php
	 *   bn_conv_id > 0         → messages/thread.php
	 *   (default)              → messages/list.php
	 *
	 * @param array<string, mixed>|string $_atts Shortcode attributes (unused).
	 * @return string HTML output.
	 */
	public function render_messages( $_atts ): string { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
		$this->enqueue_shell( 'messages' );

		if ( ! is_user_logged_in() ) {
			return $this->login_required_html();
		}

		$action  = (string) get_query_var( 'bn_msg_action', '' );
		$conv_id = (int) get_query_var( 'bn_conv_id', 0 );

		if ( 'requests' === $action ) {
			return $this->capture( 'messages/requests.php', array() );
		}

		if ( $conv_id > 0 ) {
			return $this->capture( 'messages/thread.php', array( 'conv_id' => $conv_id ) );
		}

		return $this->capture( 'messages/list.php', array() );
	}

	/**
	 * Render the Notifications hub shortcode.
	 *
	 * Requires login.
	 *
	 * @param array<string, mixed>|string $_atts Shortcode attributes (unused).
	 * @return string HTML output.
	 */
	public function render_notifications( $_atts ): string { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
		$this->enqueue_shell( 'notifications' );

		if ( ! is_user_logged_in() ) {
			return $this->login_required_html();
		}

		return $this->capture( 'notifications/index.php', array() );
	}

	/**
	 * Render the Auth hub shortcode.
	 *
	 * Logged-in users get a line with a link to the Activity hub.
	 *
	 * Guests get one of two surfaces — they are separate templates, not one
	 * combined form: auth/login.php is sign-in only (it merely LINKS to
	 * /signup/), auth/signup.php is the create-account form. `view` picks:
	 *
	 *   [buddynext_auth]               → sign-in form (default)
	 *   [buddynext_auth view="signup"] → create-account form
	 *
	 * With no `view`, the routed hub's own action is honoured, so the shortcode
	 * still renders the right surface when it backs the /{auth}/… pages.
	 * `view="signup"` falls back to sign-in when WP registration is closed —
	 * the same gate PageRouter applies to /{auth}/signup/, so the shortcode
	 * cannot become a back door into a closed signup form.
	 *
	 * @param array<string, mixed>|string $atts Shortcode attributes. Accepts
	 *                                          'view' => 'login' | 'signup'.
	 * @return string HTML output.
	 */
	public function render_auth( $atts ): string {
		// Never redirect here: the editor and REST render shortcodes too. PageRouter sends members on from /login/.
		if ( is_user_logged_in() ) {
			$this->enqueue_shell();
			return $this->note_html( __( 'You are already logged in.', 'buddynext' ), PageRouter::activity_url(), __( 'Go to your activity feed', 'buddynext' ) );
		}

		$atts = shortcode_atts( array( 'view' => '' ), $atts, 'buddynext_auth' );
		$view = (string) $atts['view'];

		// No explicit view: on the routed auth hub follow the current action,
		// off-hub default to sign-in.
		if ( '' === $view ) {
			$view = (string) get_query_var( 'bn_auth_action', '' );
		}

		if ( 'signup' !== $view ) {
			$view = 'login';
		}

		// Mirrors PageRouter::dispatch_hub_template()'s /signup/ gate.
		if ( 'signup' === $view && 'closed' === \BuddyNext\Auth\RegistrationPolicy::signup_mode() ) {
			$view = 'login';
		}

		// Enqueue the auth stylesheet + the Interactivity module the rendered
		// template actually binds to. On the hub route PageRouter does this;
		// off-hub (inside [buddynext_auth] on an arbitrary page) nothing did, so
		// the form rendered unstyled and inert. One module per surface, matching
		// PageRouter — auth-signup on the login template was dead weight.
		$this->enqueue_shell( 'auth' );

		if ( 'signup' === $view ) {
			wp_enqueue_script_module( '@buddynext/auth-signup' );
			return $this->capture( 'auth/signup.php', array(), false );
		}

		wp_enqueue_script_module( '@buddynext/auth-login' );

		return $this->capture( 'auth/login.php', array(), false );
	}

	/**
	 * Render the Community Admin Panel shortcode.
	 *
	 * Site-wide admin overview for community managers. Requires manage_options
	 * or the buddynext-moderation/review-queue ability.
	 *
	 * @param array<string, mixed>|string $_atts Shortcode attributes (unused).
	 * @return string HTML output.
	 */
	public function render_community_admin( $_atts ): string { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
		if ( ! is_user_logged_in() ) {
			return $this->login_required_html();
		}

		// The Appeals section's approve/deny controls run on the buddynext/moderation
		// Interactivity store; enqueue it here (the panel is a shortcode page, not a
		// routed hub, so the hub union-enqueue never runs for it). Script modules
		// enqueued during the_content still print in the footer. The bn-moderation
		// stylesheet is already loaded for the panel's .bn-ca-* chrome.
		$this->enqueue_shell( 'moderation', 'community-admin' );

		// The panel's sidebar tabs are built from a base URL. Placed via shortcode it
		// lives on an arbitrary page, so the tabs must stay on THAT page — pass its
		// permalink. Falls back (in the template) to the routed hub URL when empty.
		$bn_ca_base = (string) get_permalink();

		return $this->capture( 'community-admin.php', array( 'admin_base' => $bn_ca_base ), false );
	}

	/**
	 * Render the community search-bar shortcode.
	 *
	 * [buddynext_search placeholder="Search the community…" type="members"]
	 *
	 * The shortcode form of the buddynext/search-bar block and the
	 * buddynext_search_bar() helper — all three render one markup (a GET form to
	 * the community search page). A classic-theme entry point into community
	 * search; it does NOT replace WordPress/WooCommerce ?s= search. Unlike the hub
	 * shortcodes this renders a single form, so it enqueues no shell — the helper
	 * pulls the one stylesheet it needs.
	 *
	 * @param array<string, mixed>|string $atts Shortcode attributes. Recognised:
	 *                                           `placeholder` and `type`
	 *                                           (all|members|spaces|posts).
	 * @return string HTML output.
	 */
	public function render_search( $atts ): string {
		$atts = shortcode_atts(
			array(
				'placeholder' => '',
				'type'        => 'all',
			),
			$atts,
			'buddynext_search'
		);

		return buddynext_search_bar(
			array(
				'placeholder' => (string) $atts['placeholder'],
				'search_in'   => (string) $atts['type'],
			)
		);
	}

	// ── Helpers ───────────────────────────────────────────────────────────────

	/**
	 * Return a login-required message whose link returns the visitor to this page.
	 *
	 * @return string Escaped HTML.
	 */
	private function login_required_html(): string {
		return $this->note_html( __( 'You must be logged in to view this page.', 'buddynext' ), PageRouter::login_url(), __( 'Log in', 'buddynext' ) );
	}

	/**
	 * One line of text with a button under it, in place of the shortcode's content.
	 *
	 * @param string $text  The line.
	 * @param string $url   Where the button goes.
	 * @param string $label Button label.
	 * @return string Escaped HTML.
	 */
	private function note_html( string $text, string $url, string $label ): string {
		return $this->wrap_embedded(
			sprintf(
				'<p class="bn-login-required">%s</p><p><a class="bn-btn" data-variant="primary" href="%s">%s</a></p>',
				esc_html( $text ),
				esc_url( $url ),
				esc_html( $label )
			),
			false
		);
	}

	/**
	 * Ensure the shell + feature stylesheets load for an embedded shortcode.
	 *
	 * On the routed hub, PageRouter::enqueue_hub_assets() loads bn-shell and the
	 * per-hub feature bundles before wp_head(). A [buddynext_*] shortcode on an
	 * arbitrary page never hits that path, so without this the wrap_embedded()
	 * `.bn-app` scope would have no stylesheet behind it and the content renders
	 * unstyled. Styles/modules enqueued during the_content print in the footer
	 * (WP late-styles), so this is effective even though shortcodes run after
	 * wp_head(). Idempotent: re-enqueuing an already-loaded handle is a no-op, so
	 * it is safe to call even when the shortcode sits on a routed hub page.
	 *
	 * @param string ...$features Feature slugs to enqueue (e.g. 'feed', 'profile').
	 * @return void
	 */
	private function enqueue_shell( string ...$features ): void {
		wp_enqueue_style( 'bn-shell' );

		$assets = buddynext_service( 'assets' );
		if ( ! is_object( $assets ) || ! method_exists( $assets, 'enqueue' ) ) {
			return;
		}
		foreach ( $features as $feature ) {
			$assets->enqueue( $feature );
		}
	}

	/**
	 * Wrap shortcode output in the BuddyNext scoping canvas.
	 *
	 * The hub-shell wrapper (templates/shell/hub-shell.php) is emitted only on the
	 * routed hub path. A [buddynext_*] shortcode placed on an arbitrary page renders
	 * the bare inner template with no `.bn-app` ancestor, so every `--bn-*` token,
	 * the `.bn-app *` box-sizing reset, and the `.bn-app__main` content column scoped
	 * in bn-shell.css fail to apply and the content looks unstyled. Re-create the
	 * minimal scope here: a class-only `.bn-app.bn-app--embedded` (no `id="bn-app"`,
	 * so two shortcodes on one page never collide on the id and client-nav never
	 * targets it). The `.bn-app--embedded` modifier neutralizes the full-bleed
	 * 100vw / 100vh canvas so the widget flows inside the host page's content column.
	 *
	 * @param string $html      Inner template HTML.
	 * @param bool   $with_main Wrap in the `.bn-app__main` content column (hub content
	 *                          templates). False for templates that carry their own
	 *                          full-bleed chrome (auth, community admin).
	 * @return string Wrapped HTML, or '' when $html is empty.
	 */
	private function wrap_embedded( string $html, bool $with_main = true ): string {
		if ( '' === $html ) {
			return '';
		}

		$open  = '<div class="bn-app bn-app--embedded" data-bn-embedded="1">';
		$open .= $with_main ? '<div class="bn-app__main">' : '';
		$close = ( $with_main ? '</div>' : '' ) . '</div>';

		return $open . $html . $close;
	}

	/**
	 * Render a template to a string using the TemplateLoader service.
	 *
	 * Returns the rendered HTML, or an empty string when the template is
	 * missing (caller handles fallback presentation if needed).
	 *
	 * The output is wrapped in the `.bn-app` scoping canvas via wrap_embedded() so
	 * the shell-scoped CSS applies even when the shortcode sits on an arbitrary page
	 * (off the routed hub path).
	 *
	 * @param string               $relative  Template path relative to the templates/ directory.
	 * @param array<string, mixed> $variables Variables to extract into template scope.
	 * @param bool                 $with_main Wrap in the `.bn-app__main` content column.
	 *                                        False for self-chroming templates (auth, community admin).
	 * @return string Rendered HTML.
	 */
	private function capture( string $relative, array $variables, bool $with_main = true ): string {
		$loader = Container::instance()->get( 'template_loader' );
		return $this->wrap_embedded( $loader->capture( $relative, $variables ), $with_main );
	}
}
