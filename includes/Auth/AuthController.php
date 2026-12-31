<?php // phpcs:disable WordPress.Files.FileName.NotHyphenatedLowercase,WordPress.Files.FileName.InvalidClassFileName -- PSR-4 naming used throughout this plugin.
/**
 * REST controller for authentication-related endpoints.
 *
 * Routes (all under buddynext/v1):
 *   POST /auth/login          — log a user in by email/username + password
 *   POST /auth/register       — create a new user account
 *   POST /auth/verify/resend  — resend email verification for current user
 *   GET  /auth/verify/status  — check email verification status for current user
 *
 * @package BuddyNext\Auth
 */

declare( strict_types=1 );

namespace BuddyNext\Auth;

use BuddyNext\Auth\VerificationService;
use BuddyNext\Core\RateLimiter;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Handles email verification REST endpoints.
 */
class AuthController {

	/**
	 * Shortest password BuddyNext accepts: sign-up, reset, change and the People screen.
	 */
	public const MIN_PASSWORD_LENGTH = PasswordPolicy::MIN_LENGTH;

	/**
	 * What core's sign-in chain says about credentials: never a gate.
	 */
	private const LOGIN_CREDENTIAL_CODES = array( 'invalid_username', 'invalid_email', 'incorrect_password', 'empty_username', 'empty_email', 'empty_password', 'application_passwords_disabled', 'application_passwords_disabled_for_user' );

	/**
	 * Register the controller's routes.
	 */
	public function register_routes(): void {
		add_filter( 'rest_request_after_callbacks', array( self::class, 'mark_own_refusal' ), 10, 3 );

		register_rest_route(
			'buddynext/v1',
			'/auth/login',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'login' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'user'        => array(
						'required' => true,
						'type'     => 'string',
					),
					'password'    => array(
						'required' => true,
						'type'     => 'string',
					),
					'remember'    => array(
						'required' => false,
						'type'     => 'boolean',
						'default'  => false,
					),
					'redirect_to' => self::redirect_to_arg(),
				),
			)
		);

		register_rest_route(
			'buddynext/v1',
			'/auth/2fa',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'verify_two_factor' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'twofa_token' => array(
						'required' => true,
						'type'     => 'string',
					),
					'code'        => array(
						'required' => true,
						'type'     => 'string',
					),
					'redirect_to' => self::redirect_to_arg(),
				),
			)
		);

		register_rest_route(
			'buddynext/v1',
			'/auth/2fa/email-code',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'send_two_factor_email' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'twofa_token' => array(
						'required' => true,
						'type'     => 'string',
					),
				),
			)
		);

		register_rest_route(
			'buddynext/v1',
			'/auth/register',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'register' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'email'            => array(
						'required' => true,
						'type'     => 'string',
					),
					// What the community DISPLAYS. Optional on the wire so an app or an
					// owner who does not want to ask for it still registers cleanly.
					'name'             => array(
						'required' => false,
						'type'     => 'string',
					),
					// No longer required. When it is absent we derive one from the email
					// (RegistrationService::unique_login), exactly as social signup has
					// always done — a member should not have to invent a handle to join a
					// community. An owner whose community wants handles chosen at the door
					// turns the field back on and the app can still send it.
					'user_login'       => array(
						'required' => false,
						'type'     => 'string',
					),
					'password'         => array(
						'required' => true,
						'type'     => 'string',
					),
					'terms_agreed'     => array(
						'required' => false,
						'type'     => 'boolean',
						'default'  => false,
					),
					'invite'           => array(
						'required' => false,
						'type'     => 'string',
					),
					// Guard bundle, obtained from GET /auth/register/config. Declared
					// so OPTIONS discovery is honest: a native app can see what the
					// spam gate expects instead of being rejected as a bot with no
					// way to find out why.
					'reg_token'        => array(
						'required' => false,
						'type'     => 'string',
					),
					'challenge_token'  => array(
						'required' => false,
						'type'     => 'string',
					),
					'challenge_answer' => array(
						'required' => false,
						'type'     => 'string',
					),
					'redirect_to'      => self::redirect_to_arg(),
				),
			)
		);

		// The signup contract + a fresh guard bundle. Without this a native app
		// cannot register at all: the time-trap token, the human-check question and
		// the honeypot field name are otherwise only minted inside the signup
		// template, so the API scores an app's submission as a bot and rejects it.
		register_rest_route(
			'buddynext/v1',
			'/auth/register/config',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'register_config' ),
				'permission_callback' => '__return_true',
			)
		);

		// Finish a parked social sign-up: collect the things OAuth cannot supply
		// (terms consent, required profile fields), then create the account.
		register_rest_route(
			'buddynext/v1',
			'/auth/register/complete',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'register_complete' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'pending_token' => array(
						'required' => true,
						'type'     => 'string',
					),
					'terms_agreed'  => array(
						'required' => false,
						'type'     => 'boolean',
						'default'  => false,
					),
				),
			)
		);

		register_rest_route(
			'buddynext/v1',
			'/auth/lost-password',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'lost_password' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'user_login'  => array(
						'required' => true,
						'type'     => 'string',
					),
					'redirect_to' => array(
						'type'      => 'string',
						'default'   => '',
						'maxLength' => 2000,
					),
				),
			)
		);

		register_rest_route(
			'buddynext/v1',
			'/auth/reset-password',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'reset_password' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'key'      => array(
						'required' => true,
						'type'     => 'string',
					),
					'login'    => array(
						'required' => true,
						'type'     => 'string',
					),
					'password' => array(
						'required' => true,
						'type'     => 'string',
					),
				),
			)
		);

		register_rest_route(
			'buddynext/v1',
			'/auth/approve/(?P<id>[\d]+)',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'approve_member' ),
				'permission_callback' => array( $this, 'require_admin' ),
			)
		);

		/*
		 * Redeem an email-verification token.
		 *
		 * The web has always been able to do this through the ?bn_verify=TOKEN
		 * link handler (VerificationListener::handle_verify_request), but that
		 * handler answers with a REDIRECT, which a native app cannot consume --
		 * it would have to open a web view mid-signup and read the result out of
		 * a query string. So a member could register in the app and then not
		 * finish verifying inside it (1.0 flow audit).
		 *
		 * PUBLIC on purpose, exactly like the link: the token IS the credential
		 * and the caller is by definition not logged in yet. The route is under
		 * /auth, which the private-community gate already exempts for the same
		 * reason -- a guest must be able to complete sign-in on a private site.
		 */
		register_rest_route(
			'buddynext/v1',
			'/auth/verify',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'verify_email_token' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'token' => array(
						'type'        => 'string',
						'required'    => true,
						'description' => __( 'Verification token from the emailed link.', 'buddynext' ),
					),
				),
			)
		);

		register_rest_route(
			'buddynext/v1',
			'/auth/verify/resend',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'resend_verification' ),
				'permission_callback' => array( $this, 'require_auth' ),
			)
		);

		/*
		 * An administrator confirming their OWN address without an email round-trip.
		 *
		 * The round-trip is not a security boundary for a user who holds
		 * manage_options: they can already set the usermeta directly, disable
		 * verification, or edit the row. Making them wait on an email buys nothing as
		 * a gate and costs them a task, so this is a deliberate exception rather than
		 * a hole — and it is scoped to the caller's own account, so an admin cannot
		 * attest for anybody else here.
		 */
		register_rest_route(
			'buddynext/v1',
			'/auth/verify/self',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'self_verify' ),
				'permission_callback' => static function () {
					return is_user_logged_in() && current_user_can( 'manage_options' );
				},
			)
		);

		register_rest_route(
			'buddynext/v1',
			'/auth/verify/status',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'verification_status' ),
				'permission_callback' => array( $this, 'require_auth' ),
			)
		);

		register_rest_route(
			'buddynext/v1',
			'/auth/change-password',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'change_password' ),
				'permission_callback' => array( $this, 'require_auth' ),
				'args'                => array(
					// Not required at the route: a social-only member has never been
					// given a password, so demanding the current one would make setting
					// a first password impossible — the trap that let them delete their
					// only way in. change_password() still requires it for everyone who
					// actually has a password.
					'current_password' => array(
						'required' => false,
						'type'     => 'string',
						'default'  => '',
					),
					'new_password'     => array(
						'required' => true,
						'type'     => 'string',
					),
				),
			)
		);

		register_rest_route(
			'buddynext/v1',
			'/auth/change-email',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'change_email' ),
				'permission_callback' => array( $this, 'require_auth' ),
				'args'                => array(
					'email' => array(
						'required' => true,
						'type'     => 'string',
					),
				),
			)
		);

		register_rest_route(
			'buddynext/v1',
			'/auth/sign-out-everywhere',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'sign_out_everywhere' ),
				'permission_callback' => array( $this, 'require_auth' ),
			)
		);

		register_rest_route(
			'buddynext/v1',
			'/auth/nonce',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'get_nonce' ),
				'permission_callback' => '__return_true',
			)
		);

		// Native-app token flow — mint / list / revoke Application Passwords.
		register_rest_route(
			'buddynext/v1',
			'/auth/app-password',
			array(
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'issue_app_password' ),
					'permission_callback' => array( $this, 'require_auth' ),
				),
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'list_app_passwords' ),
					'permission_callback' => array( $this, 'require_auth' ),
				),
			)
		);
		register_rest_route(
			'buddynext/v1',
			'/auth/app-password/(?P<uuid>[a-fA-F0-9-]+)',
			array(
				'methods'             => 'DELETE',
				'callback'            => array( $this, 'revoke_app_password' ),
				'permission_callback' => array( $this, 'require_auth' ),
			)
		);

		// The connect-app bridge's mint step: the approve screen at
		// {auth}/connect-app/ POSTs here over the member's fresh cookie session
		// (require_auth + core's wp_rest nonce), and gets back the credential
		// plus the deep link that returns it to the app.
		register_rest_route(
			'buddynext/v1',
			'/auth/app-connect',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'connect_app' ),
				'permission_callback' => array( $this, 'require_auth' ),
				'args'                => array(
					'scheme'       => array(
						'type'     => 'string',
						'required' => true,
					),
					'bridge_token' => array(
						'type'     => 'string',
						'required' => true,
					),
					'app_name'     => array(
						'type'     => 'string',
						'required' => false,
					),
					'app_id'       => array(
						'type'     => 'string',
						'required' => false,
					),
					'state'        => array(
						'type'     => 'string',
						'required' => false,
					),
				),
			)
		);
	}

	/**
	 * Mark a 401/403 from a BuddyNext auth route as BuddyNext's own answer.
	 *
	 * Security plugins and host firewalls that block REST for logged-out visitors
	 * answer before any route runs, often with a 401/403 that reads like a wrong
	 * password. Core skips this filter for those refusals (rest_authentication_errors,
	 * wp_die, a proxy's HTML page), so only a refusal from a route that actually ran
	 * carries `data.buddynext`. The auth screens read a 401/403 without it as "blocked
	 * by the site's security settings" and fall back to the WordPress form.
	 *
	 * @param mixed           $response Callback result.
	 * @param mixed           $handler  Route handler (unused).
	 * @param WP_REST_Request $request  Request.
	 * @return mixed
	 */
	public static function mark_own_refusal( $response, $handler, $request ) {
		unset( $handler );
		if ( ! $response instanceof WP_Error || ! $request instanceof WP_REST_Request || ! str_starts_with( strtolower( $request->get_route() ), '/buddynext/v1/auth/' ) ) {
			return $response;
		}

		$data = $response->get_error_data();
		if ( is_array( $data ) && in_array( (int) ( $data['status'] ?? 0 ), array( 401, 403 ), true ) ) {
			$response->add_data( array_merge( $data, array( 'buddynext' => true ) ) );
		}

		return $response;
	}

	/**
	 * POST /auth/app-connect — the bridge's mint step.
	 *
	 * Runs only for a member who is signed in IN THIS BROWSER and holds a
	 * live one-time bridge token from a freshly rendered approve screen. The
	 * response carries the deep link; the approve screen navigates to it
	 * client-side. Deliberately never a server 302 — a Location header holding
	 * a credential lands in proxy and access logs.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function connect_app( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$user_id = get_current_user_id();

		$scheme = sanitize_text_field( (string) $request->get_param( 'scheme' ) );
		if ( ! \BuddyNext\App\AppConnectService::allowed_scheme( $scheme ) ) {
			return new WP_Error(
				'bn_app_bad_scheme',
				__( 'This connection request came from an app this site does not recognise.', 'buddynext' ),
				array( 'status' => 400 )
			);
		}

		if ( ! \BuddyNext\App\AppConnectService::consume_bridge_token( (string) $request->get_param( 'bridge_token' ), $user_id ) ) {
			return new WP_Error(
				'bn_app_bridge_expired',
				__( 'This connection screen has expired. Go back to the app and try connecting again.', 'buddynext' ),
				array( 'status' => 410 )
			);
		}

		// A member should connect a handful of devices, ever. Anything past a
		// small hourly cap is a runaway retry loop or an abuse attempt, and
		// every excess mint is a live credential that then exists.
		if ( RateLimiter::hit( 'bn_app_connect_' . $user_id, HOUR_IN_SECONDS ) > 5 ) {
			return new WP_Error(
				'bn_auth_rate_limited',
				__( 'Too many connection attempts. Please wait a while and try again.', 'buddynext' ),
				array( 'status' => 429 )
			);
		}

		$minted = $this->mint_app_password(
			$user_id,
			(string) $request->get_param( 'app_name' ),
			(string) $request->get_param( 'app_id' )
		);
		if ( is_wp_error( $minted ) ) {
			return $minted;
		}

		// The state nonce is the APP's, echoed verbatim: it proves to the app
		// that this redirect answers a flow the app itself started.
		$state = sanitize_text_field( (string) $request->get_param( 'state' ) );

		$response = new WP_REST_Response(
			array(
				'site_url'   => home_url(),
				'user_login' => (string) $minted['username'],
				'uuid'       => (string) $minted['uuid'],
				'deep_link'  => \BuddyNext\App\AppConnectService::deep_link( $scheme, (string) $minted['username'], (string) $minted['password'], $state ),
			),
			201
		);
		// A response carrying a live credential must never be cached anywhere.
		$response->header( 'Cache-Control', 'no-store' );

		return $response;
	}

	/**
	 * GET /auth/nonce — mint a fresh wp_rest nonce for this session.
	 *
	 * Used by the shared front-end REST client to recover from a stale-nonce
	 * 403 without forcing a full page reload. Chicken-and-egg subtlety: the
	 * refresh request itself carries the stale nonce, so core's
	 * rest_cookie_check_errors() has already downgraded it to user 0 — minting
	 * here would produce an anonymous nonce that can never verify against the
	 * caller's logged-in cookie. Re-validate the auth cookie directly (the same
	 * trust basis core's own admin-ajax `rest-nonce` refresh uses: cookie alone,
	 * no nonce) and mint for that user. Safe: the response is a nonce usable only
	 * by the same session, and cross-origin callers cannot read it.
	 *
	 * @return WP_REST_Response
	 */
	public function get_nonce(): WP_REST_Response {
		if ( ! is_user_logged_in() ) {
			$cookie_user = wp_validate_auth_cookie( '', 'logged_in' );
			if ( $cookie_user ) {
				wp_set_current_user( $cookie_user );
			}
		}

		$response = new WP_REST_Response( array( 'nonce' => wp_create_nonce( 'wp_rest' ) ) );
		// A nonce response must never come from a page/CDN cache.
		$response->header( 'Cache-Control', 'no-cache, no-store, must-revalidate' );

		return $response;
	}

	/**
	 * POST /auth/change-password — set a new password after verifying the current one.
	 *
	 * Returns 422 with field-keyed errors on failure (mirrors update_profile).
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function change_password( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$user_id = get_current_user_id();
		$user    = get_userdata( $user_id );
		$current = (string) $request->get_param( 'current_password' );
		// Trimmed like core's own profile screen: wp_authenticate() trims at sign-in, so a stored edge space could never be typed back.
		$candidate = trim( (string) $request->get_param( 'new_password' ) );

		$errors = array();

		if ( ! $user ) {
			return new WP_Error(
				'rest_user_invalid',
				__( 'Account not found.', 'buddynext' ),
				array( 'status' => 404 )
			);
		}

		// A member who signed up through a social provider has never chosen a password
		// — create_member() gives the account a random one and never shows it to them.
		// Demanding the "current" password would make setting one impossible, which is
		// exactly what left social-only members unable to ever leave their provider.
		// With no password they know, this is a SET, not a CHANGE — and they are
		// already authenticated, which is the same standing every other password change
		// relies on.
		$is_first_password = ! self::has_known_password( $user_id );

		if ( ! $is_first_password ) {
			if ( '' === trim( $current ) ) {
				$errors['current_password'] = __( 'Enter your current password.', 'buddynext' );
			} elseif ( ! wp_check_password( $current, $user->user_pass, $user_id ) ) {
				$errors['current_password'] = __( 'Current password does not match.', 'buddynext' );
			}
		}

		$password_error = PasswordPolicy::error( $candidate, array( $user->user_login, $user->user_email, $user->display_name ) );
		if ( '' === trim( $candidate ) ) {
			$errors['new_password'] = __( 'Enter a new password.', 'buddynext' );
		} elseif ( '' !== $password_error ) {
			$errors['new_password'] = $password_error;
		} elseif ( $current === $candidate ) {
			$errors['new_password'] = __( 'New password must be different from current password.', 'buddynext' );
		}

		if ( ! empty( $errors ) ) {
			return new WP_REST_Response(
				array(
					'saved'  => false,
					'errors' => $errors,
				),
				422
			);
		}

		// Whether this request carries a valid login cookie for this member, judged BEFORE the sessions are destroyed.
		$browser = wp_validate_auth_cookie( '', 'logged_in' ) === $user_id;

		wp_set_password( $candidate, $user_id );
		self::mark_password_known( $user_id );

		// wp_set_password() destroys all session tokens — re-authenticate a browser so its cookie stays valid for the
		// response/redirect chain. A request authenticated any other way (an app password) gets no cookie.
		if ( $browser ) {
			SessionIssuer::reissue_cookie( $user_id );
		}

		return new WP_REST_Response(
			array( 'saved' => true ),
			200
		);
	}

	/**
	 * POST /auth/change-email — request an email change, sending verification.
	 *
	 * Stores the candidate in usermeta and triggers a verification token via
	 * the existing VerificationService. The swap only happens after the user
	 * clicks the link in the email (confirm-then-swap pattern).
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function change_email( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$user_id   = get_current_user_id();
		$user      = get_userdata( $user_id );
		$candidate = sanitize_email( (string) $request->get_param( 'email' ) );

		if ( ! $user ) {
			return new WP_Error(
				'rest_user_invalid',
				__( 'Account not found.', 'buddynext' ),
				array( 'status' => 404 )
			);
		}

		// Every request here fires a verification email to an attacker-supplied
		// address, so this is a mail-abuse / bombing surface like lost/reset —
		// throttle it the same way. per_ip_only so rotating the target inbox
		// cannot dodge the cap.
		$limited = $this->rate_limit_guard( 'change_email', (string) $user_id, true );
		if ( is_wp_error( $limited ) ) {
			return $limited;
		}

		$errors = array();

		if ( '' === $candidate || ! is_email( $candidate ) ) {
			$errors['email'] = __( 'Enter a valid email address.', 'buddynext' );
		} elseif ( strtolower( $candidate ) === strtolower( (string) $user->user_email ) ) {
			$errors['email'] = __( 'That is already your email.', 'buddynext' );
		} elseif ( email_exists( $candidate ) ) {
			$errors['email'] = __( 'An account with that email already exists.', 'buddynext' );
		}

		if ( ! empty( $errors ) ) {
			return new WP_REST_Response(
				array(
					'saved'  => false,
					'errors' => $errors,
				),
				422
			);
		}

		update_user_meta( $user_id, 'bn_pending_email', $candidate );

		/**
		 * Fires after a user has requested an email change. The default
		 * VerificationListener hooks here to send a confirmation email
		 * with a token-bearing link. Plugins can override to send via a
		 * branded template or alternative transport.
		 *
		 * @since 1.1.0
		 *
		 * @param int    $user_id   Account requesting the change.
		 * @param string $candidate Pending email address.
		 */
		do_action( 'buddynext_email_change_requested', $user_id, $candidate );

		return new WP_REST_Response(
			array(
				'saved'   => true,
				'pending' => $candidate,
				'message' => __( 'Check your inbox to confirm.', 'buddynext' ),
			),
			200
		);
	}

	/**
	 * POST /auth/sign-out-everywhere — destroy all session tokens, then re-auth
	 * the current request so the response stays valid.
	 *
	 * @return WP_REST_Response
	 */
	public function sign_out_everywhere(): WP_REST_Response {
		$user_id = get_current_user_id();

		// Whether this request carries a valid login cookie for this member, judged BEFORE the sessions are destroyed.
		$browser = wp_validate_auth_cookie( '', 'logged_in' ) === $user_id;

		\WP_Session_Tokens::get_instance( $user_id )->destroy_all();

		// Re-issue a cookie for the current device so the user can see the confirmation toast without being booted
		// on the response. A request authenticated any other way (an app password) gets no cookie.
		if ( $browser ) {
			SessionIssuer::reissue_cookie( $user_id );
		}

		return new WP_REST_Response(
			array( 'signed_out' => true ),
			200
		);
	}

	/**
	 * Storage key of a sign-in failure budget.
	 *
	 * @param string $action  `login_ip` (per address) or `login` (per login as typed).
	 * @param string $subject The IP address or the typed login.
	 * @return string
	 */
	private static function login_budget_key( string $action, string $subject ): string {
		return 'bn_auth_' . md5( $action . '|' . $subject );
	}

	/**
	 * Failures one budget tolerates in 15 minutes.
	 *
	 * @param string $action  `login_ip` or `login`.
	 * @param int    $default_max Default cap.
	 * @return int
	 */
	private static function login_budget( string $action, int $default_max ): int {
		/** This filter is documented in includes/Auth/AuthController.php (rate_limit_guard). */
		$max = (int) apply_filters( 'buddynext_auth_rate_limit', $default_max, $action );

		return $max > 0 ? $max : PHP_INT_MAX;
	}

	/**
	 * The 429 for a locked address or login.
	 *
	 * @return WP_Error
	 */
	private static function login_locked_error(): WP_Error {
		return new WP_Error(
			'bn_auth_rate_limited',
			__( 'Too many attempts. Please wait a few minutes and try again.', 'buddynext' ),
			array( 'status' => 429 )
		);
	}

	/**
	 * Rate-limit a raw credential REST endpoint by IP + submitted identifier.
	 *
	 * The login / lost-password / reset-password routes are an unmetered brute-force
	 * surface that also bypasses wp-login.php security plugins, so they get the same
	 * RateLimiter the registration / social / 2FA paths already use. Keying on
	 * IP + login means one targeted account throttles without locking a whole NAT
	 * out of unrelated logins.
	 *
	 * @param string $action      Short slug (login|lost|reset) for the key + filter.
	 * @param string $identifier  Submitted login / email (folded into the key).
	 * @param bool   $per_ip_only When true the key ignores $identifier, so all
	 *                            attempts from the IP share one budget — used for
	 *                            lost/reset-password so an attacker cannot dodge the
	 *                            limit by rotating the email (enumeration / reset spam).
	 * @return WP_Error|null 429 error when over the cap, else null.
	 */
	private function rate_limit_guard( string $action, string $identifier, bool $per_ip_only = false ): ?WP_Error {
		// One resolver for every IP reader (buddynext_client_ip applied, validated). An address that cannot be
		// resolved shares one 'unknown' budget instead of skipping the limit.
		$ip = \BuddyNext\Moderation\SafeguardService::client_ip();
		if ( '' === $ip ) {
			$ip = 'unknown';
		}

		/**
		 * Filter the per-15-minutes attempt cap for a credential endpoint.
		 *
		 * @param int    $max    Default cap (10 attempts / 15 min). 0 disables it.
		 * @param string $action login|login_ip|lost|reset, or admin_reset (reset links one member is sent from the People screen, default 3).
		 */
		$max = (int) apply_filters( 'buddynext_auth_rate_limit', 10, $action );
		if ( $max <= 0 ) {
			return null;
		}

		$subject = $per_ip_only ? $action : ( $action . '|' . strtolower( $identifier ) );
		$key     = 'bn_auth_' . md5( $ip . '|' . $subject );

		/*
		 * Increment FIRST, then compare what came back. Never read the count and
		 * increment as two steps.
		 *
		 * hit() is atomic, but that only guarantees the COUNTS are distinct — it
		 * does not make the DECISION atomic. Read-then-increment leaves the window
		 * open at the call site: a genuinely simultaneous burst all reads the same
		 * pre-burst count, all passes this check, and all then increments. Making
		 * the store atomic closed the smaller half of that; this is the half that
		 * actually gates login.
		 *
		 * Behaviourally identical to the old two-step form — attempts 1..$max pass
		 * and $max + 1 is refused either way — so this changes no limit, only
		 * whether the check can be raced. Nothing clears this key on a successful
		 * login, so "N attempts per window" is the intended semantic and a refused
		 * attempt counting toward it is correct.
		 */
		if ( RateLimiter::hit( $key, 15 * MINUTE_IN_SECONDS ) > $max ) {
			return new WP_Error(
				'bn_auth_rate_limited',
				__( 'Too many attempts. Please wait a few minutes and try again.', 'buddynext' ),
				array( 'status' => 429 )
			);
		}

		return null;
	}

	/**
	 * User meta recording that the member chose their own password.
	 *
	 * WordPress always stores a password hash, so the hash cannot tell us whether
	 * the member has ever SEEN a password: a social sign-up is created with a
	 * random one that is never shown to them. This marker is the only honest way to
	 * answer "can this person actually sign in with a password?", which is what
	 * stands between a social-only member and locking themselves out for good.
	 */
	private const META_PASSWORD_SET = 'bn_password_set';

	/**
	 * Marks an account whose password BuddyNext generated and never showed the member
	 * (social signup). The ONLY positive evidence that a member has no password they
	 * could type — see has_known_password().
	 *
	 * @var string
	 */
	private const META_PASSWORD_GENERATED = 'bn_password_generated';

	/**
	 * Whether the member has a password they actually know.
	 *
	 * False for an account created through a social provider that has never set
	 * one. Also false for accounts that predate this marker — deliberately, and on
	 * the safe side: the cost of a false negative is one extra "set a password"
	 * step, while a false positive would let someone delete their last way in.
	 *
	 * @param int $user_id Member.
	 * @return bool True when a password the member chose is on file.
	 */
	public static function has_known_password( int $user_id ): bool {
		// They chose one through a BuddyNext path (signup, change, reset).
		if ( get_user_meta( $user_id, self::META_PASSWORD_SET, true ) ) {
			return true;
		}

		// Otherwise assume they DO have a password, and only believe otherwise for
		// an account we know we generated the password for (social signup, where
		// the member never saw it).
		//
		// The default matters enormously and it used to be backwards. This read a
		// single positive flag that only BuddyNext's own paths ever set, so every
		// account BuddyNext did not create — users who predate the plugin, the whole
		// BuddyPress migration, admin-created users, WooCommerce imports — reported
		// "no known password". change_password() takes that to mean "this is a SET,
		// not a CHANGE" and skips the current-password check. A stolen session could
		// then change the password without knowing the old one, which is exactly the
		// re-authentication step that stops session theft from becoming account
		// takeover.
		//
		// Absence of evidence was being read as evidence of absence. Now only a
		// positive "we generated this" marker suppresses the check.
		return ! get_user_meta( $user_id, self::META_PASSWORD_GENERATED, true );
	}

	/**
	 * Record that this account's password was generated by us and never shown to
	 * the member — so they have none they could type.
	 *
	 * Set only where BuddyNext mints the password itself (social signup). Never set
	 * it for an account whose password the member chose.
	 *
	 * @param int $user_id Member.
	 * @return void
	 */
	public static function mark_password_generated( int $user_id ): void {
		update_user_meta( $user_id, self::META_PASSWORD_GENERATED, 1 );
	}

	/**
	 * Record that the member now has a password they chose themselves.
	 *
	 * Called from every path where a member sets one: signup, change-password, and
	 * a reset. Once this is set, unlinking their last social provider is safe.
	 *
	 * @param int $user_id Member.
	 * @return void
	 */
	public static function mark_password_known( int $user_id ): void {
		update_user_meta( $user_id, self::META_PASSWORD_SET, 1 );
	}

	/**
	 * Where the reset being requested should return the member, for its email link (lost_password()).
	 *
	 * @var string
	 */
	private static string $reset_destination = '';

	/**
	 * The reset's destination: from the REST request, or from the reset form posted
	 * to wp-login.php when a security plugin blocks REST. Validated by reset_screen_url().
	 *
	 * @return string
	 */
	private static function reset_destination(): string {
		if ( '' !== self::$reset_destination ) {
			return self::$reset_destination;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- core's lost-password form has no nonce; the value is only validated and echoed into the reset link.
		return isset( $_POST['bn_redirect_to'] ) ? substr( sanitize_url( wp_unslash( (string) $_POST['bn_redirect_to'] ) ), 0, 2000 ) : '';
	}

	/**
	 * Find the real reason a member with the CORRECT password was refused.
	 *
	 * The wp_authenticate() call runs the whole filter chain, so its WP_Error can mean
	 * "wrong password" or "a gate refused you". Telling a member who typed the right
	 * password that it is wrong is a lie they can never act on.
	 *
	 * Three rules keep this from becoming an oracle:
	 *
	 *  - Fail closed. Only codes on the buddynext_login_reportable_gate_codes list are
	 *    ever reported. Reporting any other refusal, an IP block or an anti-automation
	 *    check above all, would confirm the password to whoever is being refused.
	 *  - Prove the password first. Gates run BEFORE core checks it, so a gate's error
	 *    says nothing about the caller. Without proof the caller gets its generic failure.
	 *  - One password hash on every wrong-password path, so pending, ordinary and absent
	 *    accounts cost the same: core hashes for an account no gate refused, this method
	 *    hashes where core stopped at a gate, and an absent account hashes a dummy.
	 *
	 * The gates are asked directly rather than read from $error, because a later filter on
	 * the authenticate chain can replace a gate's error with a credential error.
	 *
	 * @param WP_Error $error      Error returned by wp_authenticate().
	 * @param string   $user_input Login or email the member typed.
	 * @param string   $password   Password they supplied.
	 * @return WP_Error|null The gate's own error when this was a reportable refusal, else null.
	 */
	private static function authenticate_gate_error( WP_Error $error, string $user_input, string $password ): ?WP_Error {
		$user = \BuddyNext\Profile\Handle::user_for_sign_in( $user_input );

		if ( ! $user instanceof \WP_User ) {
			wp_check_password( $password, self::absent_account_hash() );
			return null;
		}

		$gate      = apply_filters( 'wp_authenticate_user', $user, $password );
		$gate_shut = is_wp_error( $gate );
		$refusal   = $gate_shut ? $gate : $error;
		$code      = (string) $refusal->get_error_code();
		$allowed   = SessionIssuer::reportable_codes();

		// Every code in play must be harmless: a reportable gate must not speak over
		// something unreportable, such as an IP block, that also refused this sign-in.
		$reportable = in_array( $code, $allowed, true )
			&& ! array_diff( array_merge( $error->get_error_codes(), $refusal->get_error_codes() ), self::LOGIN_CREDENTIAL_CODES, $allowed );

		// No gate refused, so core already hashed once and nothing here needs proof.
		if ( ! $gate_shut && ! $reportable ) {
			return null;
		}

		// Hash before reading $reportable, so an unreportable gate costs the same. Trimmed
		// because wp_authenticate() trims what core checks.
		if ( ! wp_check_password( trim( $password ), $user->user_pass, $user->ID ) || ! $reportable ) {
			return null;
		}

		$message = wp_strip_all_tags( (string) $refusal->get_error_message() );
		if ( '' === $message ) {
			$message = __( 'This account cannot sign in right now.', 'buddynext' );
		}

		// 403, not 401: the password was correct — access is what is refused.
		return new WP_Error( $code, $message, array( 'status' => 403 ) );
	}

	/**
	 * Another plugin's refusal that answers the same whatever the password (a
	 * lockout on the `authenticate` chain), passed through so a locked member is
	 * told so instead of "not right".
	 *
	 * Proven password-independent by asking the chain again with an empty
	 * password: core stops before any user lookup or hash, so account-state gates
	 * (wp_authenticate_user) and gates that only fire on a correct password stay
	 * silent and the answer stays generic. It must also answer the same for a login
	 * that cannot exist, so it never tells an existing account from a missing one:
	 * a per-account lockout stays generic, a lockout of the visitor is shown.
	 * Credential codes never pass.
	 *
	 * @since 1.3.1
	 *
	 * @param WP_Error $error What wp_authenticate() returned.
	 * @param string   $login Login the chain was asked with.
	 * @return WP_Error|null The refusal to show, or null for the generic answer.
	 */
	private static function password_independent_refusal( WP_Error $error, string $login ): ?WP_Error {
		$codes = array_values( array_diff( $error->get_error_codes(), self::LOGIN_CREDENTIAL_CODES ) );
		if ( array() === $codes ) {
			return null;
		}

		// No application-password pass in the probe: it would hash every app password the account holds.
		// The same refusal must also come back for a login that cannot exist, so it is a lockout of the
		// visitor (for example by address), never something that tells an existing account from a missing one.
		add_filter( 'application_password_is_api_request', '__return_false', PHP_INT_MAX );
		$probe   = apply_filters( 'authenticate', null, $login, '' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's hook.
		$control = apply_filters( 'authenticate', null, 'bn-no-such-' . wp_generate_password( 12, false, false ), '' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's hook.
		remove_filter( 'application_password_is_api_request', '__return_false', PHP_INT_MAX );

		foreach ( array( $probe, $control ) as $answer ) {
			if ( ! is_wp_error( $answer ) || ! in_array( $codes[0], $answer->get_error_codes(), true ) ) {
				return null;
			}
		}

		$message = wp_strip_all_tags( (string) $error->get_error_message( $codes[0] ) );
		if ( '' === $message ) {
			$message = __( 'This account cannot sign in right now.', 'buddynext' );
		}

		return new WP_Error( $codes[0], $message, array( 'status' => 403 ) );
	}

	/**
	 * Hash checked when a sign-in names no account, so an absent account costs one password
	 * hash like a real one. Made on this site, and remade when its hash settings change,
	 * so its cost matches the hashes in the users table.
	 *
	 * @return string
	 */
	private static function absent_account_hash(): string {
		$hash = (string) get_option( 'buddynext_login_absent_hash', '' );

		if ( '' === $hash || wp_password_needs_rehash( $hash ) ) {
			$hash = wp_hash_password( wp_generate_password( 32 ) );
			update_option( 'buddynext_login_absent_hash', $hash, false );
		}

		return $hash;
	}

	/**
	 * POST /auth/login — authenticate a user.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function login( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$user_input = trim( (string) $request->get_param( 'user' ) );
		$password   = (string) $request->get_param( 'password' );
		$remember   = (bool) $request->get_param( 'remember' );

		$is_app = (bool) $request->get_param( 'issue_app_password' );

		// The app's one-shot sign-in mints an app credential, so it is refused, before any
		// credential is read, where the app is not turned on (Rule book 14a). Web sign-in
		// never sends issue_app_password and is unchanged.
		if ( $is_app && ! \BuddyNext\App\AppConfigController::app_enabled() ) {
			return \BuddyNext\App\AppConfigController::app_disabled_error();
		}

		// The owner's blocked-IP list. It governed POSTING only, so a blocklisted
		// IP could still sign in — which is not what anyone means when they block
		// an IP address.
		// The address the block itself reads (buddynext_client_ip), so behind a proxy a
		// blocked IP is refused here, whatever its password, and never reaches a gate.
		$blocked = ( new RegistrationGuard() )->check_ip( \BuddyNext\Moderation\SafeguardService::client_ip() );
		if ( is_wp_error( $blocked ) ) {
			return new WP_Error(
				'bn_login_ip',
				__( 'Sign-in from your network is not allowed.', 'buddynext' ),
				array( 'status' => 403 )
			);
		}

		// Failed sign-ins lock the IP address (30 in 15 minutes) and the login as typed (5), app or not, and only
		// those answer 429. A success never adds to either, so members behind one address cannot lock each other
		// out, and it clears the typed login only. The IP bucket is checked here, the typed one once it is known.
		$ip_key = self::login_budget_key( 'login_ip', \BuddyNext\Moderation\SafeguardService::client_ip() ?: 'unknown' );
		if ( RateLimiter::count( $ip_key ) >= self::login_budget( 'login_ip', 30 ) ) {
			return self::login_locked_error();
		}

		// empty() on the trimmed value, as core defines a missing password ('0' included):
		// core stops there without hashing, so it must not reach the chain. The app gets the uniform answer.
		if ( empty( $user_input ) || empty( trim( $password ) ) ) {
			if ( $is_app ) {
				return new WP_Error(
					'rest_login_failed',
					__( 'That email, username or password is not right.', 'buddynext' ),
					array( 'status' => 401 )
				);
			}
			return new WP_Error(
				'rest_missing_credentials',
				__( 'Please enter your email or username and your password.', 'buddynext' ),
				array( 'status' => 400 )
			);
		}

		// Core sanitizes the login again inside wp_authenticate(), so an input it would rewrite (entities, percent
		// octets) or one over 100 characters would reach an account under a bucket key of its own. Such a login is
		// refused with the generic answer before any lookup, so the bucket below is keyed on the login core tries.
		if ( strlen( $user_input ) > 100 || trim( sanitize_user( $user_input ) ) !== $user_input ) {
			return new WP_Error(
				'rest_login_failed',
				__( 'That email, username or password is not right.', 'buddynext' ),
				array( 'status' => 401 )
			);
		}

		$identified = \BuddyNext\Profile\Handle::user_for_sign_in( $user_input );
		$login      = $identified ? $identified->user_login : $user_input;
		// The app's session is for the community only, so a held account gets none.
		ApprovalGuard::heading_to( $is_app ? null : (string) $request->get_param( 'redirect_to' ) );

		// A budget per login AS TYPED, like wp-login.php. A budget per resolved account would answer 429 for an
		// account that exists and 401 for one that does not.
		// shortcut: counted, then hit, so tries sent at the same moment can pass the limit by a few; make it atomic if that is abused.
		$typed_key = self::login_budget_key( 'login', strtolower( $user_input ) );
		if ( RateLimiter::count( $typed_key ) >= self::login_budget( 'login', 5 ) ) {
			return self::login_locked_error();
		}

		// Verify the password (runs the full authenticate chain, including the
		// pending-approval gate) WITHOUT setting an auth cookie yet — so a 2FA
		// challenge can be interposed before the session is actually created.
		// The password field takes the account password only, as wp-login.php does. On a REST
		// request core would also accept an application password here, so a revocable device
		// credential could open a web session and mint a fresh credential that outlives it.
		add_filter( 'application_password_is_api_request', '__return_false', PHP_INT_MAX );
		// Core's cookie check would answer for a request that carries a valid auth cookie; this route
		// authenticates what was typed and nothing else.
		$cookie_prio = has_filter( 'authenticate', 'wp_authenticate_cookie' );
		if ( false !== $cookie_prio ) {
			remove_filter( 'authenticate', 'wp_authenticate_cookie', $cookie_prio );
		}
		try {
			$user = wp_authenticate( $login, $password );
		} finally {
			remove_filter( 'application_password_is_api_request', '__return_false', PHP_INT_MAX );
			if ( false !== $cookie_prio ) {
				add_filter( 'authenticate', 'wp_authenticate_cookie', $cookie_prio, 3 );
			}
		}

		if ( is_wp_error( $user ) ) {
			$gate = self::authenticate_gate_error( $user, $user_input, $password );
			if ( $gate instanceof WP_Error ) {
				return $gate;
			}

			$lockout = self::password_independent_refusal( $user, $login );
			if ( $lockout instanceof WP_Error ) {
				return $lockout;
			}

			// Genuine credential failure: counts against the IP and the typed login. The message stays
			// deliberately generic (never "no such user" / "wrong password") so the endpoint cannot be
			// used to enumerate which emails hold accounts.
			RateLimiter::hit( $ip_key, 15 * MINUTE_IN_SECONDS );
			RateLimiter::hit( $typed_key, 15 * MINUTE_IN_SECONDS );
			return new WP_Error(
				'rest_login_failed',
				__( 'That email, username or password is not right.', 'buddynext' ),
				array( 'status' => 401 )
			);
		}

		// A right password clears the typed login's count, never the IP's.
		RateLimiter::clear( $typed_key );

		$redirect_to = self::safe_destination( (string) $request->get_param( 'redirect_to' ), (int) $user->ID );

		// Two-factor gate (optional, per-user). When on, hold the session and
		// hand back a one-time challenge ticket; the cookie is only set once a
		// code verifies at /auth/2fa.
		if ( TwoFactorService::is_enabled( (int) $user->ID ) ) {
			$token    = TwoFactorService::issue_login_challenge( (int) $user->ID, $remember );
			$response = new WP_REST_Response(
				array(
					'success'        => true,
					'twofa_required' => true,
					'twofa_token'    => $token,
					'email_hint'     => self::mask_email( (string) $user->user_email ),
					'redirect_to'    => esc_url_raw( $redirect_to ),
				),
				200
			);
			$response->header( 'Cache-Control', 'no-store' ); // The ticket stands for a checked password.

			return $response;
		}

		// The app's password form never mints for a member who must sign in on the website: staff, and members whose
		// second factor comes from another plugin (its step runs after the password check). Refused before any
		// session exists. BuddyNext's own second factor was answered above.
		if ( $is_app && self::requires_interactive( $user ) ) {
			return new WP_Error(
				'bn_second_factor',
				__( 'This site needs another step to sign you in. Use the website to sign in instead.', 'buddynext' ),
				array( 'status' => 409 )
			);
		}

		// The app is stateless: its credential is the Application Password, so it gets no web session or cookie.
		if ( ! $is_app ) {
			buddynext_service( 'session' )->sign_in( $user, $remember );
		}

		$payload = array(
			'success'     => true,
			'user_id'     => (int) $user->ID,
			'redirect_to' => esc_url_raw( SessionIssuer::first_page_url( $redirect_to ) ),
			// A REST nonce so a just-logged-in client can immediately call the
			// authenticated routes (e.g. mint an app password) over its cookie.
			'rest_nonce'  => wp_create_nonce( 'wp_rest' ),
		);

		// One-shot native-app flow: mint an Application Password now so the app can
		// switch to stateless HTTP Basic auth and drop the cookie jar entirely.
		if ( $is_app ) {
			$minted = $this->mint_app_password( (int) $user->ID, (string) $request->get_param( 'device_name' ) );
			if ( is_wp_error( $minted ) ) {
				return $minted;
			}
			$payload['app_password'] = $minted;
			$response                = new WP_REST_Response( $payload, 200 );
			// A response carrying a live credential must never be cached.
			$response->header( 'Cache-Control', 'no-store' );

			return $response;
		}

		return new WP_REST_Response( $payload, 200 );
	}

	/**
	 * Does a second-factor plugin on this site want a step after the password for this member?
	 *
	 * Asked of every member, whoever owns the bridge: each plugin's second step runs after the password check, so
	 * wp_authenticate() succeeds for them. Every plugin is asked through callables inside try/catch, and a plugin
	 * that throws counts as yes. For any plugin not listed here, use `buddynext_app_password_requires_interactive`
	 * or turn the app's password sign-in off.
	 *
	 * @param \WP_User $user The member who passed the password check.
	 * @return bool
	 */
	private static function has_second_factor( \WP_User $user ): bool {
		$id   = (int) $user->ID;
		$asks = array(
			static fn(): bool => TwoFactorService::is_enabled( $id ) || TwoFactorService::is_required_for( $user ),
			// A plugin whose class is here but whose expected method is not callable is a version we cannot ask: count it as yes.
			static function () use ( $id ): bool {
				if ( ! class_exists( 'Two_Factor_Core' ) ) {
					return false;
				}
				return ! is_callable( array( 'Two_Factor_Core', 'is_user_using_two_factor' ) ) || (bool) call_user_func( array( 'Two_Factor_Core', 'is_user_using_two_factor' ), $id );
			},
			static function () use ( $user ): bool {
				if ( ! class_exists( '\\WordfenceLS\\Controller_Users' ) ) {
					return false;
				}
				if ( ! is_callable( array( '\\WordfenceLS\\Controller_Users', 'shared' ) ) ) {
					return true;
				}
				$wf = call_user_func( array( '\\WordfenceLS\\Controller_Users', 'shared' ) );
				if ( ! is_callable( array( $wf, 'has_2fa_active' ) ) || ! is_callable( array( $wf, 'requires_2fa' ) ) ) {
					return true;
				}
				return (bool) $wf->has_2fa_active( $user ) || (bool) $wf->requires_2fa( $user );
			},
			static function () use ( $id ): bool {
				if ( ! class_exists( '\\WP2FA\\Admin\\Helpers\\User_Helper' ) ) {
					return false;
				}
				if ( ! is_callable( array( '\\WP2FA\\Admin\\Helpers\\User_Helper', 'is_user_using_two_factor' ) ) || ! is_callable( array( '\\WP2FA\\Admin\\Helpers\\User_Helper', 'is_enforced' ) ) ) {
					return true;
				}
				return (bool) call_user_func( array( '\\WP2FA\\Admin\\Helpers\\User_Helper', 'is_user_using_two_factor' ), $id )
					|| (bool) call_user_func( array( '\\WP2FA\\Admin\\Helpers\\User_Helper', 'is_enforced' ), $id, true );
			},
			static function () use ( $id ): bool {
				if ( ! class_exists( 'ITSEC_Two_Factor' ) ) {
					return false;
				}
				if ( ! is_callable( array( 'ITSEC_Two_Factor', 'get_instance' ) ) ) {
					return true;
				}
				$solid = call_user_func( array( 'ITSEC_Two_Factor', 'get_instance' ) );
				return ! is_callable( array( $solid, 'is_user_using_two_factor' ) ) || (bool) $solid->is_user_using_two_factor( $id )
					|| ( is_callable( array( $solid, 'user_requires_two_factor' ) ) && (bool) $solid->user_requires_two_factor( $id ) );
			},
			static function () use ( $id ): bool {
				$simba = $GLOBALS['simba_two_factor_authentication'] ?? null;
				if ( ! is_object( $simba ) ) {
					return false;
				}
				if ( ! is_callable( array( $simba, 'is_activated_for_user' ) ) || ! is_callable( array( $simba, 'is_activated_by_user' ) ) ) {
					return true;
				}
				return (bool) $simba->is_activated_for_user( $id )
					&& ( (bool) $simba->is_activated_by_user( $id )
						|| ( is_callable( array( $simba, 'is_required_for_user' ) ) && (bool) $simba->is_required_for_user( $id ) ) );
			},
			static function () use ( $user ): bool {
				// Looked up by name: Shield is optional and its function is not known to static analysis.
				$getter = 'shield_security_get_plugin';
				if ( ! function_exists( $getter ) ) {
					return false;
				}
				// @phpstan-ignore-next-line -- Shield is optional; its function and component tree are not typed for us.
				$shield = $getter();
				return (bool) $shield->getController()->comps->mfa->isSubjectToLoginIntent( $user );
			},
			// miniOrange and Loginizer are site-wide: their step applies to every member.
			static fn(): bool => defined( 'MO2F_VERSION' ) && ( 1 === (int) get_site_option( 'mo2f_activate_plugin', 1 ) || 1 === (int) get_site_option( 'mo2f_allow_user_optin' ) ),
			static function (): bool {
				if ( ! defined( 'LOGINIZER_VERSION' ) ) {
					return false;
				}
				$conf = (array) get_option( 'loginizer_2fa', array() );
				foreach ( array( '2fa_app', '2fa_email', '2fa_email_force', '2fa_passkey', 'question' ) as $key ) {
					if ( ! empty( $conf[ $key ] ) ) {
						return true;
					}
				}
				return false;
			},
		);

		foreach ( $asks as $ask ) {
			try {
				if ( $ask() ) {
					return true;
				}
			} catch ( \Throwable $e ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Must this member sign in on the website instead of with the app's password form?
	 *
	 * Administrators and editors always do; so does a member with a second factor from Two Factor, Wordfence Login
	 * Security or WP 2FA, whose second step runs after the password check. BuddyNext's own second factor is handled
	 * by the challenge in login().
	 *
	 * @param \WP_User $user The member who passed the password check.
	 * @return bool
	 */
	private static function requires_interactive( \WP_User $user ): bool {
		// A role that must enrol a second factor does so on the website, never in the app.
		$needs = user_can( $user, 'activate_plugins' ) || user_can( $user, 'edit_others_posts' ) || self::has_second_factor( $user );

		/**
		 * Filter whether a member must sign in on the website instead of the app's password form.
		 *
		 * @param bool     $needs Whether the member has a second factor or must use the website.
		 * @param \WP_User $user  The member.
		 */
		return (bool) apply_filters( 'buddynext_app_password_requires_interactive', $needs, $user );
	}

	/**
	 * Mint a WordPress Application Password for a user (the native-app token).
	 *
	 * The plaintext password is returned ONCE; the app stores it and authenticates
	 * every subsequent REST call with HTTP Basic (username:app-password) — no cookie,
	 * no nonce. Returns a shape the app can persist, or WP_Error when app passwords
	 * are unavailable for the user (e.g. disabled or non-SSL policy) or the app is not
	 * turned on for this site (AppConfigController::app_enabled(), Rule book 14a).
	 *
	 * @param int    $user_id User to mint for.
	 * @param string $name    Device / app label (defaults to a generic BuddyNext label).
	 * @param string $app_id  The app's stable per-install UUID; matching rows are replaced on reconnect.
	 * @return array{password:string,uuid:string,name:string,username:string}|WP_Error
	 */
	private function mint_app_password( int $user_id, string $name = '', string $app_id = '' ) {
		if ( ! \BuddyNext\App\AppConfigController::app_enabled() ) {
			return \BuddyNext\App\AppConfigController::app_disabled_error();
		}

		if ( ! class_exists( '\WP_Application_Passwords' ) || ! wp_is_application_passwords_available_for_user( $user_id ) ) {
			return new WP_Error(
				'app_passwords_unavailable',
				__( 'Application passwords are not available on this site.', 'buddynext' ),
				array( 'status' => 403 )
			);
		}

		$name  = sanitize_text_field( $name );
		$label = '' !== $name ? $name : sprintf( /* translators: %s: community name. */ __( '%s app', 'buddynext' ), buddynext_site_name() );

		// The app's stable per-install UUID, same semantics as WP core's
		// authorize-application flow: with it, the site shows ONE credential
		// row per device across reconnects instead of a new row every time.
		$args   = array( 'name' => $label );
		$app_id = sanitize_text_field( $app_id );
		if ( '' !== $app_id && wp_is_uuid( $app_id ) ) {
			$args['app_id'] = $app_id;
		}

		// A RECONNECT replaces the device's credential rather than stacking a
		// new row beside the old one. Core's class does not dedupe (only its
		// REST controller refuses duplicate names), so left alone every
		// reconnect of the same device appends another live credential —
		// verified: two identical "BuddyNext" rows after two mints. Matching
		// is by the app's stable per-install app_id when it sent one, else by
		// label; the stale credential dies the moment its replacement is born,
		// which is also the right security outcome for a lost/reset device.
		foreach ( (array) \WP_Application_Passwords::get_user_application_passwords( $user_id ) as $existing ) {
			if ( empty( $existing['uuid'] ) ) {
				continue;
			}
			$same_app  = isset( $args['app_id'] ) && (string) ( $existing['app_id'] ?? '' ) === (string) $args['app_id'];
			$same_name = ! isset( $args['app_id'] ) && (string) ( $existing['name'] ?? '' ) === $label;
			if ( $same_app || $same_name ) {
				\WP_Application_Passwords::delete_application_password( $user_id, (string) $existing['uuid'] );
			}
		}

		$created = \WP_Application_Passwords::create_new_application_password( $user_id, $args );

		if ( is_wp_error( $created ) ) {
			return $created;
		}

		$user = get_userdata( $user_id );

		return array(
			'password' => (string) $created[0],
			'uuid'     => (string) ( $created[1]['uuid'] ?? '' ),
			'name'     => (string) ( $created[1]['name'] ?? $label ),
			'username' => $user ? $user->user_login : '',
		);
	}

	/**
	 * POST /auth/app-password — mint an Application Password for the current user.
	 *
	 * The plaintext password is in the 201 response ONCE; the app stores it and
	 * authenticates future REST calls with HTTP Basic (username:app-password).
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function issue_app_password( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$minted = $this->mint_app_password( get_current_user_id(), (string) $request->get_param( 'name' ) );
		if ( is_wp_error( $minted ) ) {
			return $minted;
		}

		$response = new WP_REST_Response( $minted, 201 );
		// A response carrying a live credential must never be cached anywhere.
		$response->header( 'Cache-Control', 'no-store' );

		return $response;
	}

	/**
	 * GET /auth/app-password — list the current user's Application Passwords.
	 *
	 * Never exposes the secret (only the metadata needed to show + revoke them).
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function list_app_passwords( WP_REST_Request $request ): WP_REST_Response { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
		$user_id = get_current_user_id();
		$items   = class_exists( '\WP_Application_Passwords' )
			? \WP_Application_Passwords::get_user_application_passwords( $user_id )
			: array();

		/*
		 * The credential THIS request authenticated with. WordPress records it on
		 * the request; without surfacing it the Devices screen cannot label
		 * "This device", and worse, cannot warn a member who is about to revoke
		 * the very credential they are signed in with and lock themselves out.
		 * Returns false for a cookie-authenticated request (the web UI), in which
		 * case no row is current — which is correct.
		 */
		$current_uuid = function_exists( 'rest_get_authenticated_app_password' )
			? rest_get_authenticated_app_password()
			: false;

		$out = array();
		foreach ( (array) $items as $item ) {
			$uuid = (string) ( $item['uuid'] ?? '' );

			$out[] = array(
				'uuid'      => $uuid,
				'name'      => (string) ( $item['name'] ?? '' ),
				'created'   => (int) ( $item['created'] ?? 0 ),
				'last_used' => isset( $item['last_used'] ) ? (int) $item['last_used'] : null,
				'current'   => is_string( $current_uuid ) && '' !== $uuid && $current_uuid === $uuid,
			);
		}

		return new WP_REST_Response( array( 'app_passwords' => $out ), 200 );
	}

	/**
	 * DELETE /auth/app-password/{uuid} — revoke one of the current user's tokens.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function revoke_app_password( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		if ( ! class_exists( '\WP_Application_Passwords' ) ) {
			return new WP_Error(
				'app_passwords_unavailable',
				__( 'Application passwords are not available on this site.', 'buddynext' ),
				array( 'status' => 403 )
			);
		}

		$uuid    = sanitize_text_field( (string) $request['uuid'] );
		$deleted = \WP_Application_Passwords::delete_application_password( get_current_user_id(), $uuid );

		if ( is_wp_error( $deleted ) ) {
			// Core's error carries no status, which REST answers as a 500.
			if ( 'application_password_not_found' === $deleted->get_error_code() ) {
				$deleted->add_data( array( 'status' => 404 ) );
			}
			return $deleted;
		}

		return new WP_REST_Response(
			array(
				'success' => true,
				'uuid'    => $uuid,
			),
			200
		);
	}

	/**
	 * POST /auth/2fa — complete a two-factor sign-in by verifying a code.
	 *
	 * Accepts a TOTP code, an emailed one-time code, or a single-use backup code.
	 * The challenge ticket is consumed only on success, so a mistyped code can be
	 * retried until the ticket expires.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function verify_two_factor( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$token = (string) $request->get_param( 'twofa_token' );
		$code  = (string) $request->get_param( 'code' );

		$ticket = TwoFactorService::peek_login_challenge( $token );
		if ( null === $ticket ) {
			return new WP_Error(
				'rest_2fa_expired',
				__( 'Your sign-in session expired. Please enter your password again.', 'buddynext' ),
				array( 'status' => 401 )
			);
		}

		$verified = TwoFactorService::verify_login_challenge( $token, $ticket['user'], $code );
		if ( is_wp_error( $verified ) ) {
			// 'bn_2fa_locked' once the per-ticket or per-member attempt cap is hit (429), otherwise
			// a wrong-code rejection (422). The throttle is shared with the wp-login
			// bn_2fa path so brute-force enforcement is identical on both surfaces.
			$locked = 'bn_2fa_locked' === $verified->get_error_code();
			return new WP_Error(
				$locked ? 'rest_2fa_locked' : 'rest_2fa_failed',
				$verified->get_error_message(),
				array(
					'status' => $locked ? 429 : 422,
					'fields' => array( 'code' => __( 'Incorrect or expired code.', 'buddynext' ) ),
				)
			);
		}

		TwoFactorService::consume_login_challenge( $token );

		// The ticket can be minutes old: replay the approval and blocked-network
		// gates before handing out the cookie, as every other door does.
		ApprovalGuard::heading_to( (string) $request->get_param( 'redirect_to' ) );
		$session = buddynext_service( 'session' )->finish_second_factor( (int) $ticket['user'], (bool) $ticket['remember'] );
		if ( is_wp_error( $session ) ) {
			return new WP_Error( 'rest_2fa_refused', SessionIssuer::refusal_message( $session ), array( 'status' => 403 ) );
		}

		$redirect_to = self::safe_destination( (string) $request->get_param( 'redirect_to' ), (int) $ticket['user'] );

		return new WP_REST_Response(
			array(
				'success'     => true,
				'user_id'     => (int) $ticket['user'],
				'redirect_to' => esc_url_raw( SessionIssuer::first_page_url( $redirect_to ) ),
			),
			200
		);
	}

	/**
	 * POST /auth/2fa/email-code — email a one-time fallback code to the user
	 * holding a valid challenge ticket. The response is deliberately generic so
	 * it never reveals whether the ticket or address is valid.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function send_two_factor_email( WP_REST_Request $request ): WP_REST_Response {
		$token  = (string) $request->get_param( 'twofa_token' );
		$ticket = TwoFactorService::peek_login_challenge( $token );
		// Only send when the ticket is valid AND past the per-ticket resend
		// cooldown, so the endpoint can't be used to mail-bomb a member. The
		// response stays generic either way so it never reveals ticket validity.
		if ( null !== $ticket && TwoFactorService::can_resend_email_code( $token ) ) {
			TwoFactorService::send_email_code( $ticket['user'] );
		}
		return new WP_REST_Response(
			array(
				'success' => true,
				'message' => __( 'If your session is still valid, a code is on its way to your email.', 'buddynext' ),
			),
			200
		);
	}

	/**
	 * Mask an email for a privacy-safe hint (e.g. "a***e@example.com").
	 *
	 * Public so a sibling sign-in door (Pro's emailed login link) hints the same way.
	 *
	 * @param string $email Email address.
	 * @return string
	 */
	public static function mask_email( string $email ): string {
		$at = strpos( $email, '@' );
		if ( false === $at || $at < 1 ) {
			return '';
		}
		$name   = substr( $email, 0, $at );
		$domain = substr( $email, $at );
		$first  = substr( $name, 0, 1 );
		$last   = strlen( $name ) > 1 ? substr( $name, -1 ) : '';
		return $first . '***' . $last . $domain;
	}

	/**
	 * POST /auth/register — create a new account.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function register( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$policy = buddynext_service( 'registration_policy' );

		$token      = sanitize_text_field( (string) $request->get_param( 'invite' ) );
		$email      = sanitize_email( (string) $request->get_param( 'email' ) );
		$user_login = sanitize_user( (string) $request->get_param( 'user_login' ), true );
		$password   = trim( (string) $request->get_param( 'password' ) ); // Sign-in trims; store what can be typed back.

		// 1) Access policy — registration mode (incl. closed), the invite
		// requirement, and the allowed-domain allowlist. Shared with every other
		// door, so what the owner configured here binds on all of them.
		$access = $policy->check_access( $email, '' !== $token ? $token : null, RegistrationPolicy::SOURCE_FORM );
		if ( is_wp_error( $access ) ) {
			// Preserve the codes and statuses this endpoint already returned: a
			// closed or invite-only community is a 403; a disallowed email domain
			// came out of the guard and was a 422.
			$map                        = array(
				'bn_reg_closed' => array( 'rest_registration_closed', 403 ),
				'bn_reg_invite' => array( 'rest_invite_required', 403 ),
				'bn_reg_domain' => array( 'rest_registration_failed', 422 ),
			);
			list( $rest_code, $status ) = $map[ $access->get_error_code() ] ?? array( 'rest_registration_failed', 403 );

			return new WP_Error( $rest_code, $access->get_error_message(), array( 'status' => $status ) );
		}

		// 2) Core account fields.
		$errors = array();

		if ( '' === $email || ! is_email( $email ) ) {
			$errors['email'] = __( 'Please enter a valid email address.', 'buddynext' );
		} elseif ( email_exists( $email ) ) {
			$errors['email'] = __( 'An account already exists with this email address.', 'buddynext' );
		}

		// An ABSENT username is not an invalid one.
		//
		// The username field is OFF BY DEFAULT — a member should not have to invent a
		// handle to join — and RegistrationService::create() derives one from the email
		// via unique_login(), exactly as social signup does. This route's own arg spec
		// says so ('user_login' => required: false) and the docblock above promises it.
		//
		// But this check rejected the empty string outright, so the promise was never
		// kept: on a DEFAULT install the form sent no username, the request was refused
		// with "Username must be at least 3 characters" — naming a field the visitor
		// could not even see — and NOBODY COULD REGISTER through the web form at all.
		//
		// So: validate the handle only when one was actually supplied. When it is
		// absent, let the service derive it.
		if ( '' !== $user_login ) {
			if ( strlen( $user_login ) < 3 ) {
				$errors['user_login'] = __( 'Username must be at least 3 characters.', 'buddynext' );
			} elseif ( ! validate_username( $user_login ) ) {
				$errors['user_login'] = __( 'Username contains invalid characters.', 'buddynext' );
			} elseif ( username_exists( $user_login ) ) {
				$errors['user_login'] = __( 'This username is already taken.', 'buddynext' );
			} elseif ( \BuddyNext\Core\PageRouter::is_reserved_profile_slug( $user_login ) ) {
				// The login becomes the @handle. Say it is reserved, not taken, so
				// nobody hunts for a free variant; the list itself is not named.
				$errors['user_login'] = __( 'This username is reserved. Please choose another.', 'buddynext' );
			}
		}

		// Refused here, while it can still be corrected. RegistrationService reports a flagged one once the account exists.
		$typed_names = array(
			'name'       => sanitize_text_field( (string) $request->get_param( 'name' ) ),
			'user_login' => $user_login,
		);
		foreach ( $typed_names as $name_field => $typed_name ) {
			$allowed = \BuddyNext\Profile\ProfileService::check_name( 0, $typed_name );
			if ( is_wp_error( $allowed ) && ! isset( $errors[ $name_field ] ) ) {
				$errors[ $name_field ] = $allowed->get_error_message();
			}
		}

		$password_error = PasswordPolicy::error( $password, array( $email, $user_login, (string) $request->get_param( 'name' ) ) );
		if ( '' !== $password_error ) {
			$errors['password'] = $password_error;
		}

		// 3) Everything the owner requires — terms consent and any profile field
		// flagged "ask for this on the registration form". A door that renders a
		// form must have collected them; social login, which cannot, parks a
		// pending signup instead (see SocialLogin::resolve_user).
		$params = $request->get_params();
		foreach ( $policy->missing( $params ) as $requirement ) {
			if ( 'terms' === $requirement ) {
				$errors['terms_agreed'] = __( 'You must accept the Terms of Service to continue.', 'buddynext' );
				continue;
			}
			/* translators: %s: field label. */
			$errors[ $requirement ] = sprintf( __( '%s is required.', 'buddynext' ), $policy->label_for( $requirement ) );
		}

		// 4) Field-type validation (format, options, ranges).
		$values = $policy->validate_data( $params );
		if ( is_wp_error( $values ) ) {
			$errors = array_merge( $errors, (array) ( $values->get_error_data()['fields'] ?? array() ) );
		}

		if ( ! empty( $errors ) ) {
			return new WP_Error(
				'rest_registration_failed',
				__( 'Please correct the errors below.', 'buddynext' ),
				array(
					'status' => 422,
					'fields' => $errors,
				)
			);
		}

		// 5) Spam / abuse gate (rate limit, honeypot, time-trap, human check).
		// Runs on well-formed input so humans see field validation first, then
		// the guard only gates real attempts before we create the account.
		$gate = ( new RegistrationGuard() )->check(
			array(
				'source'           => RegistrationPolicy::SOURCE_FORM,
				'email'            => $email,
				'user_login'       => $user_login,
				'ip'               => \BuddyNext\Moderation\SafeguardService::client_ip(),
				'honeypot'         => (string) $request->get_param( RegistrationGuard::honeypot_field() ),
				'token'            => (string) $request->get_param( 'reg_token' ),
				'challenge_token'  => (string) $request->get_param( 'challenge_token' ),
				'challenge_answer' => (string) $request->get_param( 'challenge_answer' ),
			)
		);
		if ( is_wp_error( $gate ) ) {
			$code   = $gate->get_error_code();
			$status = ( 'bn_reg_rate' === $code ) ? 429 : 422;
			// Surface the human-check failure inline on its field; other guard
			// rejections (rate limit, spam score) are deliberately top-level only.
			$fields = ( 'bn_reg_challenge' === $code )
				? array( 'challenge' => $gate->get_error_message() )
				: array();
			return new WP_Error(
				'rest_registration_failed',
				$gate->get_error_message(),
				array(
					'status' => $status,
					'fields' => $fields,
				)
			);
		}

		// 6) Create. Every post-create step (invite redemption + space join,
		// DM-privacy seed, profile fields, approval hold) lives in the one
		// pipeline, so no door can forget one.
		$user_id = buddynext_service( 'registration' )->create(
			array_merge(
				$params,
				array(
					'email'      => $email,
					'user_login' => $user_login,
					'password'   => $password,
					'invite'     => $token,
				)
			)
		);
		if ( is_wp_error( $user_id ) ) {
			return new WP_Error(
				'rest_registration_failed',
				$user_id->get_error_message(),
				array( 'status' => 500 )
			);
		}

		// This member typed their own password, so they can always get back in with
		// it. Social sign-ups go through the same RegistrationService door but are
		// handed a random password they never see — which is why the marker is set
		// here, at the door where a password is actually chosen, and not inside the
		// shared pipeline.
		self::mark_password_known( (int) $user_id );

		// The page the visitor was on when they chose to sign up. Kept with the
		// account, because verification or the welcome wizard may come first.
		self::remember_signup_return( (int) $user_id, (string) $request->get_param( 'redirect_to' ) );

		// Email verification is handled by VerificationListener::on_user_register,
		// which wp_create_user() inside the pipeline already triggered via the
		// user_register hook. Do NOT create a token here as well.

		// 7) Session. The admin-approval hold and two-factor both live on the core
		// authenticate chain, and SessionIssuer is the only thing allowed to hand
		// out a cookie — so neither can be skipped by any door.
		$session = buddynext_service( 'session' )->start( (int) $user_id, false );

		if ( is_wp_error( $session ) && 'bn_pending_approval' === $session->get_error_code() ) {
			return new WP_REST_Response(
				array(
					'success' => true,
					'pending' => true,
					'user_id' => (int) $user_id,
					'message' => __( 'Your account was created and is awaiting administrator approval.', 'buddynext' ),
				),
				200
			);
		}

		return new WP_REST_Response(
			array(
				'success'     => true,
				'user_id'     => (int) $user_id,
				'redirect_to' => esc_url_raw( SessionIssuer::first_page_url( self::post_register_redirect( (int) $user_id, $params ) ) ),
			),
			200
		);
	}

	/**
	 * GET /auth/register/config — the signup contract plus a fresh guard bundle.
	 *
	 * A native app previously could not register at all. The time-trap token, the
	 * human-check question and the honeypot field name are minted when the signup
	 * template renders, so an app that posted straight to /auth/register scored as
	 * a bot: the API answered "please solve the verification question" — a question
	 * there was no endpoint to fetch. The only workaround was for the owner to turn
	 * spam protection off entirely, which is not a workaround.
	 *
	 * This publishes exactly what the web form renders, so both surfaces read from
	 * one contract.
	 *
	 * @return WP_REST_Response
	 */
	public function register_config(): WP_REST_Response {
		$policy       = buddynext_service( 'registration_policy' );
		$requirements = $policy->requirements();

		$challenge = array();
		if ( RegistrationGuard::challenge_enabled() ) {
			$issued    = RegistrationGuard::issue_challenge();
			$challenge = array(
				'question' => $issued['question'],
				'token'    => $issued['token'],
			);
		}

		$fields = array();
		foreach ( $requirements['fields'] as $field ) {
			$fields[] = array(
				'key'         => (string) $field['field_key'],
				'label'       => (string) $field['label'],
				'type'        => (string) $field['type'],
				'required'    => ! empty( $field['is_required'] ),
				'options'     => $field['options'] ?? array(),
				'description' => (string) ( $field['description'] ?? '' ),
			);
		}

		return new WP_REST_Response(
			array(
				'mode'           => RegistrationPolicy::signup_mode(),
				'terms'          => $requirements['terms'],
				'terms_url'      => $requirements['terms_url'],
				// The same two owner levers the web signup form follows.
				'ask_name'       => ! empty( $requirements['ask_name'] ),
				'ask_username'   => ! empty( $requirements['ask_username'] ),
				'fields'         => $fields,
				'reg_token'      => RegistrationGuard::issue_token(),
				'honeypot_field' => RegistrationGuard::honeypot_field(),
				'challenge'      => $challenge,
			),
			200
		);
	}

	/**
	 * POST /auth/register/complete — finish a parked social sign-up.
	 *
	 * OAuth gives us an email and a name. It cannot give us terms consent, or the
	 * profile fields the owner marked required at registration. Rather than create
	 * the account anyway and patch the gaps afterwards — the ordering that produced
	 * the admin-approval bypass — the provider profile was parked and we collect
	 * the rest here. Only now does the member get created.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function register_complete( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$token   = (string) $request->get_param( 'pending_token' );
		$pending = PendingSignup::get( $token );

		if ( null === $pending ) {
			return new WP_Error(
				'bn_pending_expired',
				__( 'Your sign-up session expired. Please start again.', 'buddynext' ),
				array( 'status' => 410 )
			);
		}

		$policy = buddynext_service( 'registration_policy' );
		$params = array_merge( $request->get_params(), array( 'email' => (string) $pending['email'] ) );

		// Re-check the access policy: the community may have closed, or the owner
		// may have tightened the allowlist, since the sign-up was parked.
		//
		// Carry the parked INVITE into the re-check. Passing null here asked "may
		// this person join with no invitation?" — which on an invite-only site is
		// always no. And every invite-only social sign-up comes through this door,
		// because terms consent defaults on and OAuth cannot supply it. So the
		// invitation was accepted at the front door and then thrown away at the last
		// step, blocking exactly the people who had been invited.
		$invite = (string) ( $pending['invite'] ?? '' );
		$access = $policy->check_access(
			(string) $pending['email'],
			'' === $invite ? null : $invite,
			RegistrationPolicy::SOURCE_SOCIAL
		);
		if ( is_wp_error( $access ) ) {
			return new WP_Error(
				$access->get_error_code(),
				$access->get_error_message(),
				array( 'status' => 403 )
			);
		}

		$errors = array();
		foreach ( $policy->missing( $params ) as $requirement ) {
			if ( 'terms' === $requirement ) {
				$errors['terms_agreed'] = __( 'You must accept the Terms of Service to continue.', 'buddynext' );
				continue;
			}
			/* translators: %s: field label. */
			$errors[ $requirement ] = sprintf( __( '%s is required.', 'buddynext' ), $policy->label_for( $requirement ) );
		}

		$values = $policy->validate_data( $params );
		if ( is_wp_error( $values ) ) {
			$errors = array_merge( $errors, (array) ( $values->get_error_data()['fields'] ?? array() ) );
		}

		if ( ! empty( $errors ) ) {
			return new WP_Error(
				'rest_registration_failed',
				__( 'Please correct the errors below.', 'buddynext' ),
				array(
					'status' => 422,
					'fields' => $errors,
				)
			);
		}

		// Spend the token before creating anything: a replayed submit must not be
		// able to mint a second member from the same parked sign-up.
		PendingSignup::consume( $token );

		$user_id = ( new SocialLogin() )->create_member( $pending, $params );
		if ( is_wp_error( $user_id ) ) {
			return new WP_Error(
				'rest_registration_failed',
				$user_id->get_error_message(),
				array( 'status' => 500 )
			);
		}

		$session = buddynext_service( 'session' )->start( (int) $user_id, true );

		if ( is_wp_error( $session ) && 'bn_pending_approval' === $session->get_error_code() ) {
			return new WP_REST_Response(
				array(
					'success' => true,
					'pending' => true,
					'user_id' => (int) $user_id,
					'message' => __( 'Your account was created and is awaiting administrator approval.', 'buddynext' ),
				),
				200
			);
		}

		// A destination parked WITH the signup wins over the default landing.
		// The one real producer is the app-connect bridge: a first-ever social
		// sign-up through the app parks here for terms consent, and without
		// returning to the bridge the member finished signup into onboarding
		// while the app's auth sheet waited forever for an approve screen.
		// Same-origin only — wp_validate_redirect() returns '' for anything
		// off-host, and '' falls back to the normal landing.
		$parked_destination = wp_validate_redirect( (string) ( $pending['redirect_to'] ?? '' ), '' );

		return new WP_REST_Response(
			array(
				'success'     => true,
				'user_id'     => (int) $user_id,
				'redirect_to' => esc_url_raw(
					'' !== $parked_destination
						? $parked_destination
						: SessionIssuer::first_page_url( self::post_register_redirect( (int) $user_id, $params ) )
				),
			),
			200
		);
	}

	/**
	 * User meta holding the page a visitor signed up from, until they are sent back.
	 *
	 * @var string
	 */
	public const SIGNUP_RETURN_META = 'bn_signup_return';

	/**
	 * Remember the page a new member signed up from, or the page the onboarding
	 * gate turned them away from (OnboardingListener::maybe_redirect_to_onboarding).
	 *
	 * Same site only: anything else is dropped (wp_validate_redirect()).
	 *
	 * @since 1.2.5
	 *
	 * @param int    $user_id   The new account.
	 * @param string $requested The `redirect_to` the signup form carried.
	 * @return void
	 */
	public static function remember_signup_return( int $user_id, string $requested ): void {
		$url = '' !== $requested ? wp_validate_redirect( esc_url_raw( \BuddyNext\Core\PageRouter::without_noise_args( $requested ) ), '' ) : '';
		if ( $user_id > 0 && '' !== $url ) {
			update_user_meta( $user_id, self::SIGNUP_RETURN_META, $url );
		}
	}

	/**
	 * The page a new member signed up from, once.
	 *
	 * Called at the last step of signing up (registration itself, the verified
	 * screen, or the end of the welcome wizard, whichever comes last). Returns the
	 * fallback when nothing was remembered, and forgets the page once it is given.
	 *
	 * @since 1.2.5
	 *
	 * @param int    $user_id  The member.
	 * @param string $fallback Where to go when no page was remembered.
	 * @return string
	 */
	public static function take_signup_return( int $user_id, string $fallback ): string {
		$url = $user_id > 0 ? wp_validate_redirect( (string) get_user_meta( $user_id, self::SIGNUP_RETURN_META, true ), '' ) : '';
		if ( '' === $url ) {
			return $fallback;
		}
		delete_user_meta( $user_id, self::SIGNUP_RETURN_META );

		// A generic page (home, a main hub) gives way to the owner's destination.
		return \BuddyNext\Core\PageRouter::is_generic_destination( $url ) ? $fallback : $url;
	}

	/**
	 * Where a freshly registered member lands.
	 *
	 * Email verification, when enabled, takes precedence so the account is
	 * confirmed before anything else. Otherwise the welcome wizard when onboarding
	 * is on, else the activity feed. Members who arrive by other paths (admin
	 * created, social login) are caught by the OnboardingListener redirect gate.
	 *
	 * @param int                  $user_id The account that was just created (0 when unknown).
	 * @param array<string, mixed> $params  The registration request parameters.
	 * @return string
	 */
	public static function post_register_redirect( int $user_id = 0, array $params = array() ): string {
		if ( VerificationService::is_required() ) {
			$url = \BuddyNext\Core\PageRouter::hub_url(
				'buddynext_slug_auth',
				'buddynext_page_auth'
			) . 'verify/';
		} else {
			$onboarding_on = function_exists( 'buddynext_service' )
				&& buddynext_service( 'features' )->is_enabled( 'onboarding' );

			// Nothing stands between the new member and the community, so this is
			// the moment to take them back to the page they signed up from, or into
			// the space whose invite link they came with.
			$url = $onboarding_on
				? \BuddyNext\Core\PageRouter::onboarding_url()
				: self::take_signup_return( $user_id, \BuddyNext\Core\PageRouter::activity_url() );
			if ( ! $onboarding_on && $user_id > 0 ) {
				$space_id = ( new \BuddyNext\Spaces\SpaceInviteLinkService() )->settle_pending( $user_id );
				if ( $space_id > 0 ) {
					$url = \BuddyNext\Core\PageRouter::space_url( $space_id );
				}
			}
		}

		/**
		 * Filter where a freshly registered member is sent.
		 *
		 * Signup is otherwise blind to everything that happened before it. A visitor
		 * who chose a paid plan and was bounced here to make an account must be able
		 * to be handed straight back into that purchase — Pro's SignupPlanFlow uses
		 * this seam to resume checkout instead of dropping them on the feed. The
		 * registration params are passed so a listener can read whatever the door
		 * collected (e.g. a signed plan intent) without a second source of truth.
		 *
		 * @since 1.0.8
		 *
		 * @param string               $url     Default destination.
		 * @param int                  $user_id The account that was just created.
		 * @param array<string, mixed> $params  The registration request parameters.
		 */
		return (string) apply_filters( 'buddynext_post_register_redirect', $url, $user_id, $params );
	}

	/**
	 * POST /auth/lost-password — request a password-reset link.
	 *
	 * Drives WordPress core retrieve_password() so the secure reset key and
	 * delivery are owned by core; BuddyNext only provides the branded screen.
	 * The reset email's link is rewritten to the branded /{auth}/reset/ screen
	 * via the retrieve_password_message filter (registered in register()).
	 *
	 * Always returns the same answer whether or not the account exists — no
	 * account enumeration.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function lost_password( WP_REST_Request $request ): WP_REST_Response {
		$login = sanitize_text_field( (string) $request->get_param( 'user_login' ) );

		$generic = new WP_REST_Response(
			array(
				'success' => true,
				'message' => __( 'If an account matches that email or username, we have sent a link to reset its password.', 'buddynext' ),
			),
			200
		);

		if ( '' === $login ) {
			return $generic;
		}

		$limited = $this->rate_limit_guard( 'lost', $login, true );
		if ( $limited instanceof WP_Error ) {
			return new WP_REST_Response(
				array(
					'success' => false,
					'message' => $limited->get_error_message(),
				),
				429
			);
		}

		// A CAPTCHA or login-limit plugin refuses every reset it did not see its own field in. Asked with a made-up
		// login first, so the answer never depends on the account. The page then posts the same field to the
		// WordPress form, where that plugin's own check shows.
		$probe = retrieve_password( 'bn-' . wp_generate_password( 24, false ) );
		$core  = array( 'empty_username', 'invalid_email', 'invalidcombo', 'no_password_reset', 'retrieve_password_email_failure' );
		if ( is_wp_error( $probe ) && array_diff( $probe->get_error_codes(), $core ) ) {
			return new WP_REST_Response(
				array(
					'success' => false,
					'code'    => 'bn_reset_on_website',
					'message' => __( 'This site needs another step to reset a password. Use the website\'s lost password form.', 'buddynext' ),
				),
				403
			);
		}

		// retrieve_password() accepts a login or email; it sends the reset email
		// when the account exists and returns true, or a WP_Error otherwise. We
		// swallow the result so the response never reveals which.
		//
		// The email itself is branded globally by brand_reset_notification_email()
		// (hooked on retrieve_password_notification_email in
		// RegistrationEmailListener), so resets started here, from wp-login.php, or
		// programmatically all share the same branded shell, subject, From, and
		// /{auth}/reset/ link.
		// The emailed link carries where the member was signing in to (an app's sign-in), validated when the link is built.
		self::$reset_destination = (string) $request->get_param( 'redirect_to' );
		try {
			retrieve_password( $login );
		} finally {
			self::$reset_destination = '';
		}

		return $generic;
	}

	/**
	 * Brand WordPress core's password-reset email for EVERY reset path.
	 *
	 * Hooked globally on retrieve_password_notification_email (registered in
	 * RegistrationEmailListener) so resets initiated from wp-login.php, the BN
	 * REST endpoint, or programmatically all receive the same branded HTML shell,
	 * subject, From identity, and /{auth}/reset/ deep link. Setting the HTML
	 * Content-Type in this email's own headers keeps the change scoped — it never
	 * leaks into unrelated wp_mail() calls.
	 *
	 * @param array<string, mixed> $defaults   Email parts: to, subject, message, headers.
	 * @param string               $key        Password-reset key.
	 * @param string               $user_login Username of the account being reset.
	 * @param \WP_User|mixed       $user_data  User object for the account (unused).
	 * @return array<string, mixed>
	 */
	public static function brand_reset_notification_email( array $defaults, string $key, string $user_login, $user_data = null ): array {
		unset( $user_data );

		$site_name = wp_specialchars_decode( buddynext_site_name(), ENT_QUOTES ); // decode-ok: the site name as text; escaped at its sink (esc_html/esc_attr in HTML, plain in subjects and headers).

		$url = add_query_arg(
			array(
				'key'   => rawurlencode( $key ),
				'login' => rawurlencode( $user_login ),
			),
			\BuddyNext\Core\PageRouter::reset_screen_url( self::reset_destination() )
		);

		$body = sprintf(
			/* translators: 1: site name, 2: username, 3: reset URL, 4: button colour. */
			__( '<p>Someone requested a password reset for your %1$s account (<strong>%2$s</strong>).</p><p>If this was you, set a new password using the button below. If it wasn\'t, you can ignore this email and your password will stay the same.</p><p><a href="%3$s" style="display:inline-block;background:%4$s;color:#ffffff;text-decoration:none;padding:10px 20px;border-radius:6px;font-weight:600;">Reset my password</a></p><p style="font-size:13px;color:#6b7280;">Or paste this link into your browser:<br>%3$s</p>', 'buddynext' ),
			esc_html( $site_name ),
			esc_html( $user_login ),
			esc_url( $url ),
			esc_attr( \BuddyNext\Notifications\EmailSender::readable_brand( \BuddyNext\Theme\Appearance::display_brand() ) )
		);

		$subject = sprintf(
			/* translators: %s: site name. */
			__( 'Reset your %s password', 'buddynext' ),
			$site_name
		);

		$defaults['subject'] = $subject;
		$defaults['message'] = \BuddyNext\Notifications\EmailSender::brand_wrap( $body, $subject );
		$defaults['headers'] = self::account_email_headers();

		return $defaults;
	}

	/**
	 * Headers for an account email: HTML, the site's From identity and Reply-To.
	 *
	 * @return string[]
	 */
	private static function account_email_headers(): array {
		$headers      = array( 'Content-Type: text/html; charset=UTF-8' );
		$from_name    = \BuddyNext\Notifications\EmailSender::from_name();
		$from_address = \BuddyNext\Notifications\EmailSender::from_address();
		if ( '' !== $from_address && is_email( $from_address ) ) {
			$headers[] = '' !== $from_name
				? sprintf( 'From: %s <%s>', $from_name, $from_address )
				: 'From: ' . $from_address;
		}
		$reply_to = sanitize_email( (string) get_option( 'buddynext_email_reply_to', '' ) );
		if ( '' !== $reply_to && is_email( $reply_to ) ) {
			$headers[] = 'Reply-To: ' . $reply_to;
		}

		return $headers;
	}

	/**
	 * Email a member whose account was made for them a link to set their password.
	 *
	 * For an account created from outside (a purchase in another tool): the
	 * member has never seen the site and has no password. Same branded shell and
	 * the same /{auth}/reset/ screen as a password reset, worded as a welcome.
	 *
	 * @param \WP_User $user The new member.
	 * @return bool Whether the email was handed to the mailer.
	 */
	public static function send_set_password_email( \WP_User $user ): bool {
		return (bool) \BuddyNext\Notifications\EmailSender::in_recipient_locale( (int) $user->ID, static fn() => self::send_set_password_email_in_locale( $user ) );
	}

	/**
	 * Body of send_set_password_email(), run in the member's language.
	 *
	 * @param \WP_User $user The new member.
	 * @return bool
	 */
	private static function send_set_password_email_in_locale( \WP_User $user ): bool {
		$key = get_password_reset_key( $user );
		if ( is_wp_error( $key ) ) {
			return false;
		}

		$site_name = wp_specialchars_decode( buddynext_site_name(), ENT_QUOTES ); // decode-ok: the site name as text; escaped at its sink (esc_html/esc_attr in HTML, plain in subjects and headers).
		$url       = add_query_arg(
			array(
				'key'   => rawurlencode( $key ),
				'login' => rawurlencode( $user->user_login ),
			),
			\BuddyNext\Core\PageRouter::reset_screen_url()
		);
		$subject   = sprintf(
			/* translators: %s: site name. */
			__( 'Your %s account is ready', 'buddynext' ),
			$site_name
		);
		$body = sprintf(
			/* translators: 1: site name, 2: email address, 3: set-password URL. */
			__( '<p>Welcome. An account has been created for you on %1$s with the email address <strong>%2$s</strong>.</p><p>Choose a password to sign in for the first time.</p><p><a href="%3$s">Set your password</a></p><p>If the button does not work, copy this link into your browser:<br>%3$s</p>', 'buddynext' ),
			esc_html( $site_name ),
			esc_html( $user->user_email ),
			esc_url( $url )
		);

		return (bool) wp_mail( $user->user_email, $subject, \BuddyNext\Notifications\EmailSender::brand_wrap( $body, $subject ), self::account_email_headers() );
	}

	/**
	 * POST /auth/reset-password — set a new password from a reset key.
	 *
	 * Validates the key with WordPress core check_password_reset_key() and
	 * commits via reset_password(), so the security model is core's. The branded
	 * screen at /{auth}/reset/?key=...&login=... posts here.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function reset_password( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$key      = sanitize_text_field( (string) $request->get_param( 'key' ) );
		$login    = sanitize_text_field( (string) $request->get_param( 'login' ) );
		$password = trim( (string) $request->get_param( 'password' ) );

		$limited = $this->rate_limit_guard( 'reset', $login, true );
		if ( $limited instanceof WP_Error ) {
			return $limited;
		}

		// The key first: only the holder of a valid link learns anything about the password rule for that account.
		$user = check_password_reset_key( $key, $login );

		if ( is_wp_error( $user ) ) {
			return new WP_Error(
				'rest_reset_invalid',
				__( 'This password-reset link has expired or is invalid. Please request a new one.', 'buddynext' ),
				array( 'status' => 400 )
			);
		}

		$password_error = PasswordPolicy::error( $password, array( $user->user_login, $user->user_email, $user->display_name ) );
		if ( '' !== $password_error ) {
			return new WP_Error(
				'rest_reset_failed',
				__( 'Please correct the errors below.', 'buddynext' ),
				array(
					'status' => 422,
					'fields' => array( 'password' => $password_error ),
				)
			);
		}

		reset_password( $user, $password );
		self::mark_password_known( (int) $user->ID );

		return new WP_REST_Response(
			array(
				'success'     => true,
				'message'     => __( 'Your password has been reset. You can now sign in.', 'buddynext' ),
				'redirect_to' => \BuddyNext\Core\PageRouter::login_url( '' ),
			),
			200
		);
	}

	/**
	 * Resend the verification email for the currently logged-in user.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public function resend_verification(): WP_REST_Response|WP_Error {
		// Verification not required: the endpoint has nothing to do.
		if ( ! VerificationService::is_required() ) {
			return new WP_Error(
				'buddynext_verification_disabled',
				__( 'Email verification is not enabled on this community.', 'buddynext' ),
				array( 'status' => 404 )
			);
		}

		$user_id = get_current_user_id();
		$svc     = new VerificationService();
		$result  = $svc->resend( $user_id );

		if ( is_wp_error( $result ) ) {
			$result->add_data( array( 'status' => 400 ) );
			return $result;
		}

		return new WP_REST_Response(
			array( 'message' => __( 'Verification email sent.', 'buddynext' ) ),
			200
		);
	}

	/**
	 * Mark the CURRENT administrator's own email address verified, no token.
	 *
	 * Why this exists: `is_verified()` grandfathers members who registered before
	 * verification was switched on, so on any community that enabled it after launch
	 * the owner and every admin had proved nothing and carried no badge. They can
	 * grant themselves the usermeta by hand in half a minute; the email round-trip
	 * was friction, not a gate.
	 *
	 * Deliberately limited to the caller's OWN account. An admin marking somebody
	 * else verified would be asserting a fact about a mailbox they do not read, and
	 * the badge would stop meaning anything.
	 *
	 * What this does NOT prove, and the reason the email route stays available to
	 * admins too: that the mailbox actually receives mail. An owner whose address is
	 * wrong is the one person a site cannot afford to be unable to reach — password
	 * resets and every alert go there.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public function self_verify(): WP_REST_Response|WP_Error {
		if ( ! VerificationService::is_required() ) {
			return new WP_Error(
				'buddynext_verification_disabled',
				__( 'Email verification is not enabled on this community.', 'buddynext' ),
				array( 'status' => 404 )
			);
		}

		$user_id = get_current_user_id();

		if ( (bool) get_user_meta( $user_id, 'buddynext_email_verified', true ) ) {
			return new WP_REST_Response(
				array( 'message' => __( 'Your email address is already verified.', 'buddynext' ) ),
				200
			);
		}

		( new VerificationService() )->mark_verified( $user_id );

		return new WP_REST_Response(
			array(
				'verified' => true,
				'message'  => __( 'Your email address is now marked as verified.', 'buddynext' ),
			),
			200
		);
	}

	/**
	 * Return the email verification status for the currently logged-in user.
	 *
	 * @return WP_REST_Response
	 */
	/**
	 * POST /auth/verify — redeem an email-verification token.
	 *
	 * The REST twin of the ?bn_verify link handler, and deliberately routed
	 * through the SAME service call and the SAME action so the two can never
	 * diverge: anything listening for a verified email (welcome mail, approval
	 * flow, onboarding) fires identically whether the member tapped the link in
	 * a browser or in the app.
	 *
	 * Failure is intentionally not specific about WHY. A token is either good or
	 * it is not; distinguishing "expired" from "unknown" to an unauthenticated
	 * caller turns this into an oracle for probing tokens.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function verify_email_token( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		if ( ! VerificationListener::feature_active() ) {
			// Verification is switched off, so no token can be valid. Say so
			// plainly rather than failing as though the token were bad -- an app
			// on a site that does not verify should stop asking, not retry.
			return new WP_REST_Response(
				array(
					'verified' => true,
					'required' => false,
				),
				200
			);
		}

		$token = trim( (string) $request->get_param( 'token' ) );
		if ( '' === $token ) {
			return new WP_Error(
				'buddynext_verify_missing_token',
				__( 'A verification token is required.', 'buddynext' ),
				array( 'status' => 400 )
			);
		}

		$service = new VerificationService();
		$result  = $service->verify( $token );

		if ( is_wp_error( $result ) ) {
			return new WP_Error(
				'buddynext_verify_failed',
				__( 'This verification link is no longer valid. Request a new one.', 'buddynext' ),
				array( 'status' => 400 )
			);
		}

		/**
		 * Fires after a user's email address is successfully verified.
		 *
		 * Same hook the web link fires — see VerificationListener.
		 *
		 * @param int $user_id Verified WordPress user ID.
		 */
		do_action( 'buddynext_email_verified', $result );

		return new WP_REST_Response(
			array(
				'verified' => true,
				'required' => true,
				'user_id'  => (int) $result,
			),
			200
		);
	}

	/**
	 * REST: report the current member's verification and onboarding gate state.
	 *
	 * Reads the server-authoritative onboarding flag (bn_onboarding_complete user
	 * meta) so the answer follows the member across devices, and — when the
	 * Verification feature is enabled — whether the account has cleared email
	 * verification. With the feature disabled every account is reported as verified.
	 *
	 * @return WP_REST_Response Payload with `verified`, `enabled` and `onboarding_completed` flags.
	 */
	public function verification_status(): WP_REST_Response {
		// Onboarding completion is server-authoritative so it follows the member
		// across devices and survives a reinstall — a member who onboarded on the
		// web or another phone must never be walled behind the wizard again. The
		// native app keeps a local mirror only as an offline-first cache. Same meta
		// the web gate reads (PageRouter: 'bn_onboarding_complete').
		$user_id = get_current_user_id();
		// A member waiting for deletion is never sent to the wizard: its writes are refused while paused.
		$onboarding_completed = (bool) get_user_meta( $user_id, 'bn_onboarding_complete', true ) || \BuddyNext\Profile\AccountDeletionService::is_paused( $user_id );

		// Verification not required: there is no "unverified" state, so the caller
		// should treat every account as cleared rather than gating on a subsystem
		// the owner disabled.
		if ( ! VerificationService::is_required() ) {
			return new WP_REST_Response(
				array(
					'verified'             => true,
					'enabled'              => false,
					'onboarding_completed' => $onboarding_completed,
				),
				200
			);
		}

		$svc      = new VerificationService();
		$verified = $svc->is_verified( $user_id );

		return new WP_REST_Response(
			array(
				'verified'             => $verified,
				'enabled'              => true,
				'onboarding_completed' => $onboarding_completed,
			),
			200
		);
	}

	/**
	 * Persist registration profile-field values onto a freshly created account.
	 *
	 * All fields go through ProfileService::save_profile, which scans them. DB-backed
	 * fields land in bn_profile_values and the searchable usermeta mirror; fields
	 * registered in code have no row and land in usermeta as bn_field_{key}. Addons can
	 * take over storage entirely on the buddynext_registration_fields_saved action.
	 *
	 * @param int                             $user_id     New user id.
	 * @param array<int, array<string,mixed>> $reg_fields The registration field defs.
	 * @param array<string, mixed>            $reg_values  field_key => sanitised value.
	 * @param object|null                     $profile_svc Resolved ProfileService (or null).
	 * @return void
	 */
	public static function save_registration_fields( int $user_id, array $reg_fields, array $reg_values, $profile_svc ): void {
		if ( $user_id <= 0 || empty( $reg_fields ) ) {
			return;
		}

		// save_profile() stores fields registered in code too, and scans both kinds.
		$values = array_intersect_key( $reg_values, array_flip( array_column( $reg_fields, 'field_key' ) ) );

		if ( ! empty( $values ) && is_object( $profile_svc ) && method_exists( $profile_svc, 'save_profile' ) ) {
			$profile_svc->save_profile( $user_id, $values );
		}

		/**
		 * Fires after registration profile-field values are saved to a new account.
		 *
		 * @param int                  $user_id    New user id.
		 * @param array<string, mixed> $reg_values field_key => sanitised value.
		 * @param array                $reg_fields The registration field definitions.
		 */
		do_action( 'buddynext_registration_fields_saved', $user_id, $reg_values, $reg_fields );
	}

	/**
	 * Permission callback: require an authenticated user.
	 *
	 * @return true|WP_Error
	 */
	public function require_auth(): bool|WP_Error {
		if ( ! is_user_logged_in() ) {
			return new WP_Error(
				'rest_not_logged_in',
				__( 'You must be logged in.', 'buddynext' ),
				array( 'status' => 401 )
			);
		}

		return true;
	}

	/**
	 * Permission callback: require a site administrator.
	 *
	 * @return true|WP_Error
	 */
	public function require_admin(): bool|WP_Error {
		if ( ! current_user_can( 'manage_options' ) ) {
			return new WP_Error(
				'rest_forbidden',
				__( 'You do not have permission to do this.', 'buddynext' ),
				array( 'status' => 403 )
			);
		}

		return true;
	}

	/**
	 * POST /auth/approve/{id} — approve a pending (approval-mode) registration.
	 *
	 * Clears the bn_pending_approval flag so the account can sign in.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function approve_member( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$user_id = (int) $request['id'];

		if ( ! get_userdata( $user_id ) ) {
			return new WP_Error( 'rest_user_not_found', __( 'Member not found.', 'buddynext' ), array( 'status' => 404 ) );
		}

		if ( ! get_user_meta( $user_id, 'bn_pending_approval', true ) ) {
			return new WP_REST_Response(
				array(
					'approved' => true,
					'already'  => true,
				),
				200
			);
		}

		delete_user_meta( $user_id, 'bn_pending_approval' );

		/**
		 * Fires when an administrator approves a pending registration.
		 *
		 * @param int $user_id Approved user ID.
		 */
		do_action( 'buddynext_member_approved', $user_id );

		return new WP_REST_Response( array( 'approved' => true ), 200 );
	}

	/**
	 * Where a login opened without ?redirect_to= should return the visitor.
	 *
	 * Themes and plugins link to the login page without a redirect (Reign's and
	 * BuddyX's header Login, most plugins), so the visitor lost their place on
	 * every deep link. When they arrived from a page on this site, send them
	 * back there. The front page, wp-admin and the login, signup and reset pages
	 * are not "a place" and leave the owner's After login setting in charge, as
	 * does arriving with no referrer (typed URL, bookmark).
	 *
	 * @return string Same-site URL, or '' to defer to the owner's setting.
	 */
	public static function referer_destination(): string {
		$referer    = (string) wp_get_referer(); // Same-host only (wp_validate_redirect).
		$path       = (string) wp_parse_url( $referer, PHP_URL_PATH );
		$skip       = array(
			\BuddyNext\Core\PageRouter::auth_url(),
			\BuddyNext\Core\PageRouter::signup_url(),
			\BuddyNext\Core\PageRouter::reset_url(),
			admin_url(),
			wp_login_url(),
		);
		$is_skipped = '' === $referer || \BuddyNext\Core\PageRouter::is_generic_destination( $referer ) || \BuddyNext\Core\PageRouter::is_wp_login_screen( $referer );
		foreach ( $skip as $url ) {
			$skip_path  = (string) wp_parse_url( $url, PHP_URL_PATH );
			$is_skipped = $is_skipped || ( '' !== trim( $skip_path, '/' ) && str_starts_with( trailingslashit( $path ), trailingslashit( $skip_path ) ) );
		}

		/**
		 * Filter where a login without ?redirect_to= returns the visitor.
		 *
		 * Return '' to always use the owner's After login setting instead.
		 *
		 * @since 1.2.4
		 *
		 * @param string $destination The referring page, or '' when it does not count.
		 * @param string $referer     The raw same-site referrer ('' when none).
		 */
		return (string) apply_filters( 'buddynext_default_login_redirect', $is_skipped ? '' : $referer, $referer );
	}

	/**
	 * Resolve a caller-supplied post-login destination to a same-origin URL.
	 *
	 * `esc_url_raw()` sanitises characters; it does not restrict the HOST, and the
	 * login store assigns the value straight to `window.location.href` AFTER the
	 * session cookie is set. So `?redirect_to=https://evil.example/phish` signed a
	 * member in on the real site and then handed them to the attacker's, one step
	 * from a convincing "your session expired" page. `//evil.example/x` did the
	 * same while looking like a path.
	 *
	 * `wp_validate_redirect()` is the answer core already provides, and this class
	 * already used it for parked social signup - one path guarded, two not. It
	 * returns the fallback for anything off-origin, so a hostile value degrades to
	 * the site's configured landing page rather than erroring.
	 *
	 * @since 1.1.6
	 *
	 * A generic page (home, a main hub) gives way to the owner's After login setting;
	 * an administrator keeps the page they asked for.
	 *
	 * @param string $requested Destination asked for by the caller.
	 * @param int    $user_id   Member signing in.
	 * @return string Same-origin URL, or the configured default.
	 */
	public static function safe_destination( string $requested, int $user_id = 0 ): string {
		// Waiting for approval: only a partner's page (a course they bought) is open to them.
		$page = $user_id > 0 && ( new ApprovalGuard() )->is_pending( $user_id ) ? ApprovalGuard::partner_page( $user_id ) : '';
		if ( '' !== $page ) {
			return $page;
		}

		$fallback = \BuddyNext\Core\RedirectSettings::login( \BuddyNext\Core\PageRouter::activity_url() );

		if ( '' === $requested
			|| \BuddyNext\Core\PageRouter::is_wp_login_screen( $requested )
			|| ( \BuddyNext\Core\PageRouter::is_generic_destination( $requested ) && ! \BuddyNext\Core\RedirectSettings::keeps_own_destination( $user_id ) ) ) {
			return $fallback;
		}

		return wp_validate_redirect( $requested, $fallback );
	}

	/**
	 * The optional `redirect_to` argument of the login, 2FA and register routes.
	 *
	 * Declared so the spec and OPTIONS show it. The value stays the raw string the
	 * handler reads: safe_destination() and remember_signup_return() apply the
	 * redirect rules, so nothing is validated or rewritten here.
	 *
	 * @return array<string, mixed>
	 */
	private static function redirect_to_arg(): array {
		return array(
			'required'          => false,
			'type'              => 'string',
			'description'       => 'Where to send the member afterwards. Only a same-site address is followed; a generic page gives way to the After login setting.',
			'sanitize_callback' => static fn( $value ): string => is_scalar( $value ) ? (string) $value : '',
		);
	}

	/**
	 * Deprecated: the caller's IP address.
	 *
	 * @deprecated 1.3.0 Use \BuddyNext\Moderation\SafeguardService::client_ip().
	 * @return string
	 */
	public static function client_ip(): string {
		_deprecated_function( __METHOD__, '1.3.0', '\\BuddyNext\\Moderation\\SafeguardService::client_ip()' );
		return \BuddyNext\Moderation\SafeguardService::client_ip();
	}
}
