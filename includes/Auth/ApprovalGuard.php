<?php
/**
 * Admin-approval hold enforcement on sign-in.
 *
 * @package BuddyNext
 */

declare(strict_types=1);

namespace BuddyNext\Auth;

use BuddyNext\Contracts\ListenerInterface;
use WP_Error;
use WP_User;

/**
 * Refuses a sign-in for an account still awaiting administrator approval.
 *
 * The hold is set at registration when `buddynext_reg_mode` is `approval`, and
 * cleared by `POST /auth/approve/{id}`. Until then the account exists and its
 * password is valid — the only thing standing between it and a session is this
 * guard, so every door to a session has to run it.
 *
 * Enforcement binds to TWO hooks, because the doors do not share a chain:
 *
 *   `wp_authenticate_user` (priority 10)
 *       wp-login.php, BuddyNext's REST /auth/login, and SessionIssuer (social
 *       login, two-factor completion). Priority 10 leaves room for LoginGuard's
 *       network refusal at 5 to answer first — a blocked IP is not something a
 *       member can resolve by waiting to be approved.
 *
 *   `wp_authenticate_application_password_errors`
 *       Application passwords, which reach neither of the above. Core resolves a
 *       REST `Authorization: Basic` credential on `determine_current_user` via
 *       `wp_validate_application_password()`, and that function calls
 *       `wp_authenticate_application_password()` directly instead of running the
 *       `authenticate` chain — so no filter on `authenticate`, and nothing on
 *       `wp_authenticate_user`, fires for a mobile client at all.
 *
 * That second binding is the whole point of this class existing. The hold used to
 * live as an inline closure on `wp_authenticate_user` in Plugin::init(), which
 * meant an account held for approval was refused at the login form and admitted
 * over REST: it could mint an application password through
 * `POST /auth/login {issue_app_password}` — a route whose own permission gate the
 * hold did fire on — and then use that credential indefinitely, while the site
 * owner watched an approval queue that no longer had any bearing on access. An
 * approval hold that only holds the front door is not an approval hold.
 *
 * One exception (owner, 2026-12-23): someone who waits for approval may still buy and
 * take a course. A partner plugin names its own page for them on the filter
 * `buddynext_pending_member_page`; they are then signed in on that plugin's pages and
 * REST routes only. Everywhere else the same session counts as signed out, for every
 * plugin, so the community stays closed until the approval.
 *
 * @see LoginGuard for the same two-door problem, one layer out.
 */
final class ApprovalGuard implements ListenerInterface {

	/**
	 * Where the current sign-in is heading; null refuses a held account whatever the page.
	 *
	 * @var string|null
	 */
	private static ?string $destination = '';

	/**
	 * The held account behind this request, treated as signed out until a partner claims the request.
	 *
	 * @var int
	 */
	private static int $signed_out_as = 0;

	/**
	 * Bind the hold to every chain that can mint a session.
	 *
	 * @return void
	 */
	public function register(): void {
		add_filter( 'wp_authenticate_user', array( $this, 'refuse_pending_approval' ), 10, 1 );
		add_action( 'wp_authenticate_application_password_errors', array( $this, 'refuse_pending_approval_app_password' ), 10, 2 );
		// Last, after cookies, application passwords and partner tokens have named the account.
		add_filter( 'determine_current_user', array( $this, 'sign_out_outside_partner_pages' ), PHP_INT_MAX );
		// WooCommerce asks who is signed in while plugins still load, before this filter exists.
		$current = $GLOBALS['current_user'] ?? null;
		if ( $current instanceof WP_User && $current->ID > 0 && false === $this->sign_out_outside_partner_pages( $current->ID ) ) {
			wp_set_current_user( 0 );
		}
		// First, before core serves a REST request on the same action.
		add_action( 'parse_request', array( $this, 'sign_in_on_partner_request' ), 0 );
		add_filter( 'login_redirect', array( $this, 'login_redirect' ), 999, 3 );
	}

	/**
	 * Name where this sign-in is heading, before the password is checked.
	 *
	 * @since 1.3.5
	 *
	 * @param string|null $url Requested page, or null when only the community can use the session (its app).
	 * @return void
	 */
	public static function heading_to( ?string $url ): void {
		self::$destination = $url;
	}

	/**
	 * The page of a partner plugin a held account may sign in to, or '' (refuse the sign-in).
	 *
	 * Never on a network: one session is shared by every site there, so it cannot be
	 * limited to one plugin's pages.
	 *
	 * @since 1.3.5
	 *
	 * @param int $user_id Account waiting for approval.
	 * @return string
	 */
	public static function partner_page( int $user_id ): string {
		// XML-RPC sets the current user itself, past sign_out_outside_partner_pages(), and has no partner page.
		if ( null === self::$destination || is_multisite() || ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) ) {
			return '';
		}
		if ( buddynext_service( 'moderation' )->is_suspended( $user_id ) ) {
			return '';
		}
		$requested = self::$destination;
		if ( '' === $requested && isset( $_REQUEST['redirect_to'] ) && is_string( $_REQUEST['redirect_to'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- where a sign-in goes, as core reads it.
			$requested = esc_url_raw( wp_unslash( $_REQUEST['redirect_to'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		}

		// On the way to connect an app: that screen never works for a held account, so say why here.
		if ( str_ends_with( (string) wp_parse_url( $requested, PHP_URL_PATH ), '/wp-admin/authorize-application.php' ) ) {
			return '';
		}

		/**
		 * Filter the page a member who waits for approval may sign in to.
		 *
		 * Answer with a page of your own plugin only (the requested one, or its home for
		 * someone who already bought there) and also answer `buddynext_pending_member_request`.
		 *
		 * @since 1.3.5
		 *
		 * @param string $page      URL, or '' to refuse the sign-in (default).
		 * @param int    $user_id   Account waiting for approval.
		 * @param string $requested Page the sign-in asked for; '' when none.
		 */
		return wp_validate_redirect( (string) apply_filters( 'buddynext_pending_member_page', '', $user_id, $requested ), '' );
	}

	/**
	 * Treat a held account's session as signed out.
	 *
	 * @since 1.3.5
	 *
	 * @param int|false $user_id Account the request authenticated as.
	 * @return int|false
	 */
	public function sign_out_outside_partner_pages( $user_id ) {
		// wp-login.php shows no content, and signing out there needs the session.
		if ( ! $user_id || is_multisite() || 'wp-login.php' === ( $GLOBALS['pagenow'] ?? '' ) || ! $this->is_pending( (int) $user_id ) ) {
			return $user_id;
		}
		self::$signed_out_as = (int) $user_id;
		return false;
	}

	/**
	 * Sign the held account back in when this request belongs to a partner plugin.
	 *
	 * @since 1.3.5
	 *
	 * @return void
	 */
	public function sign_in_on_partner_request(): void {
		$user_id = self::$signed_out_as;
		if ( $user_id <= 0 || is_user_logged_in() || buddynext_service( 'moderation' )->is_suspended( $user_id ) ) {
			return;
		}

		/**
		 * Filter whether this request is a partner plugin's own page or REST route.
		 *
		 * Answer true only for what your plugin itself renders: the member who waits for
		 * approval is signed in for the whole request.
		 *
		 * @since 1.3.5
		 *
		 * @param bool $own     Default false.
		 * @param int  $user_id Account waiting for approval.
		 */
		if ( apply_filters( 'buddynext_pending_member_request', false, $user_id ) ) {
			wp_set_current_user( $user_id );
		}
	}

	/**
	 * Land a held account on the partner's page after wp-login.php.
	 *
	 * @since 1.3.5
	 *
	 * @param string $redirect_to Destination.
	 * @param string $requested   Requested destination (unused).
	 * @param mixed  $user        Signed-in user, or an error.
	 * @return string
	 */
	public function login_redirect( $redirect_to, $requested = '', $user = null ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- the filter's signature.
		$page = $user instanceof WP_User && $this->is_pending( $user->ID ) ? self::partner_page( $user->ID ) : '';
		return '' !== $page ? $page : $redirect_to;
	}

	/**
	 * Whether the account is still waiting on an administrator.
	 *
	 * The single read of the hold, so the password door and the application-password
	 * door cannot answer differently.
	 *
	 * @param int $user_id User ID.
	 * @return bool
	 */
	public function is_pending( int $user_id ): bool {
		return (bool) get_user_meta( $user_id, 'bn_pending_approval', true );
	}

	/**
	 * User meta keys that hold a new account back from the community.
	 *
	 * The one list the welcome email and the member directory both read. Core holds
	 * the approval flag; a plugin that keeps its own accounts out until a step is done
	 * (an email it verifies itself, say) adds the user meta key it sets. The key must be
	 * set before `user_register` fires (the `insert_user_meta` filter or `meta_input`
	 * do that) and cleared when the member is released.
	 *
	 * @since 1.3.0
	 *
	 * @return string[] Meta keys; any non-empty value other than 0 holds the member.
	 */
	public static function hold_meta_keys(): array {
		$keys = (array) apply_filters( 'buddynext_member_hold_meta_keys', array( 'bn_pending_approval' ) );

		$keys = array_values( array_unique( array_filter( array_map( 'sanitize_key', array_map( 'strval', $keys ) ) ) ) );

		// A filter that empties the list must not switch the approval hold off.
		return array() === $keys ? array( 'bn_pending_approval' ) : $keys;
	}

	/**
	 * SQL that keeps held members out of a member list: the one copy of the hold
	 * gate every list (directory, roster, search) appends.
	 *
	 * A bare correlated NOT EXISTS predicate (no leading AND). The column must be
	 * table-qualified: a bare `user_id` would bind to usermeta's own column inside
	 * the subquery and hide everyone, so it fails closed with a notice.
	 *
	 * @since 1.3.1
	 *
	 * @param string $column Table-qualified member ID column, e.g. 'u.ID'.
	 * @return string Bare predicate, safe to embed.
	 */
	public static function held_where( string $column ): string {
		if ( ! preg_match( '/^[a-zA-Z0-9_]+\.[a-zA-Z0-9_]+$/', $column ) ) {
			_doing_it_wrong( __METHOD__, esc_html__( 'Pass a table-qualified column.', 'buddynext' ), '1.3.1' );
			return '0 = 1';
		}

		global $wpdb;
		$keys = implode( ', ', array_map( static fn( $k ) => "'" . esc_sql( $k ) . "'", self::hold_meta_keys() ) );

		return "NOT EXISTS (
			    SELECT 1 FROM {$wpdb->usermeta} bn_hold
			    WHERE bn_hold.user_id = {$column}
			      AND bn_hold.meta_key IN ( {$keys} )
			      AND bn_hold.meta_value NOT IN ( '', '0' )
			  )";
	}

	/**
	 * Whether a member is held back from the community (not listed, not welcomed).
	 *
	 * Wider than is_pending(): that is the admin-approval flag and drives the sign-in
	 * refusal message; this also covers a hold another plugin sets through
	 * hold_meta_keys().
	 *
	 * @since 1.3.0
	 *
	 * @param int $user_id User ID.
	 * @return bool
	 */
	public static function is_held( int $user_id ): bool {
		foreach ( self::hold_meta_keys() as $key ) {
			if ( (bool) get_user_meta( $user_id, $key, true ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether this is another plugin's own sign-in box (REST or AJAX) that names no destination.
	 *
	 * It reports success and reloads where it stands, so the held member would still look
	 * signed out there. BuddyNext's routes send them on, a partner's route is their page.
	 *
	 * @param int $user_id Account waiting for approval.
	 * @return bool
	 */
	private static function lands_nowhere( int $user_id ): bool {
		$route = (string) ( $GLOBALS['wp']->query_vars['rest_route'] ?? '' );
		if ( '' === $route ? ! wp_doing_ajax() : str_starts_with( $route, '/buddynext' ) ) {
			return false;
		}
		if ( ! empty( $_REQUEST['redirect_to'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- presence only.
			return false;
		}
		/** This filter is documented in sign_in_on_partner_request(). */
		return ! apply_filters( 'buddynext_pending_member_request', false, $user_id );
	}

	/**
	 * Refuse a password sign-in for an account awaiting approval.
	 *
	 * Anything that is not a signed-in user (null, an existing error) needs no
	 * further gate, so only a WP_User is inspected.
	 *
	 * @param null|WP_User|WP_Error $user User, error, or null from earlier filters.
	 * @return null|WP_User|WP_Error The user untouched, or a pending-approval error.
	 */
	public function refuse_pending_approval( $user ) {
		if ( ! $user instanceof WP_User || ! $this->is_pending( $user->ID )
			|| ( ! self::lands_nowhere( $user->ID ) && '' !== self::partner_page( $user->ID ) ) ) {
			return $user;
		}

		return new WP_Error(
			'bn_pending_approval',
			__( 'Your account is awaiting administrator approval.', 'buddynext' ),
			array( 'status' => 403 )
		);
	}

	/**
	 * Refuse an application password for an account awaiting approval.
	 *
	 * Core hands this action a WP_Error to add to; adding refuses the credential.
	 *
	 * @param WP_Error $error Error object to add to.
	 * @param WP_User  $user  The user the credential resolved to.
	 * @return void
	 */
	public function refuse_pending_approval_app_password( WP_Error $error, WP_User $user ): void {
		if ( $this->is_pending( $user->ID ) && '' === self::partner_page( $user->ID ) ) {
			$error->add(
				'bn_pending_approval',
				__( 'Your account is awaiting administrator approval.', 'buddynext' ),
				array( 'status' => 403 )
			);
		}
	}
}
