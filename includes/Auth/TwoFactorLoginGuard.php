<?php // phpcs:disable WordPress.Files.FileName.NotHyphenatedLowercase,WordPress.Files.FileName.InvalidClassFileName -- PSR-4 naming used throughout this plugin.
/**
 * Enforce two-factor authentication on WordPress's native sign-in paths.
 *
 * BuddyNext's REST login (AuthController) already interposes a 2FA challenge
 * between the password step and the session, but wp-login.php and XML-RPC go
 * straight through WordPress core's authenticate chain and set the auth cookie
 * without ever asking for a second factor — so a member who turned 2FA on could
 * still be signed in with just a password through those paths. That is the
 * bypass this guard closes:
 *
 *   - wp_login : every form that signs in with wp_signon (wp-login.php, My Account, a custom form)
 *     fires it after the password verifies. For a 2FA member the session token core just
 *     issued is destroyed, its cookies are taken back and the member goes to an interim
 *     TOTP/email/backup-code screen (the form itself on wp-login.php, a redirect to it
 *     elsewhere, a 409 for a JSON client); the session is only issued once a code verifies.
 *     Flows that do not fire wp_login are left alone, as the core-team Two Factor plugin does.
 *   - XML-RPC      : an interactive second factor is impossible over XML-RPC, so
 *     password auth is refused for 2FA accounts (use an application password).
 *
 * The challenge reuses TwoFactorService's existing login-challenge ticket
 * primitives, so the wp-login.php flow and the REST flow share one code path.
 *
 * @package BuddyNext\Auth
 */

declare( strict_types=1 );

namespace BuddyNext\Auth;

use BuddyNext\Contracts\ListenerInterface;
use WP_Error;
use WP_User;

defined( 'ABSPATH' ) || exit;

/**
 * Closes the wp-login.php / XML-RPC two-factor bypass.
 */
class TwoFactorLoginGuard implements ListenerInterface {

	/**
	 * The wp-login.php action that renders / validates the interim challenge.
	 */
	private const ACTION = 'bn_2fa';

	/**
	 * Session tokens issued on this request, by member.
	 *
	 * @var array<int, string[]>
	 */
	private array $tokens = array();

	/**
	 * Whether the cookie core just issued was a remembered one, by member: what wp_signon() was asked for, from any form.
	 *
	 * @var array<int, bool>
	 */
	private array $remember = array();

	/**
	 * Register the native-login guards.
	 *
	 * @return void
	 */
	public function register(): void {
		// Late on the chain so $user is the resolved WP_User (password verified).
		add_filter( 'authenticate', array( $this, 'block_xmlrpc' ), 100, 1 );
		add_action( 'set_logged_in_cookie', array( $this, 'note_session_token' ), 10, 6 );
		// First on wp_login, so no later listener (a last-login stamp, a welcome redirect) acts on a password-only sign-in.
		add_action( 'wp_login', array( $this, 'interpose_challenge' ), 1, 2 );
		add_action( 'login_form_' . self::ACTION, array( $this, 'handle_challenge' ) );
	}

	/**
	 * Remember the session token core just issued, so a two-step member's first, password-only session can be destroyed.
	 *
	 * @param string $cookie     Logged-in cookie value.
	 * @param int    $expire     Cookie expiry.
	 * @param int    $expiration Session expiry.
	 * @param int    $user_id    Member.
	 * @param string $scheme     Cookie scheme.
	 * @param string $token      Session token.
	 * @return void
	 */
	public function note_session_token( $cookie, $expire = 0, $expiration = 0, $user_id = 0, $scheme = '', $token = '' ): void {
		if ( (int) $user_id > 0 && '' !== (string) $token ) {
			$this->tokens[ (int) $user_id ][] = (string) $token;
			$this->remember[ (int) $user_id ] = (int) $expire > 0; // Core sends a session cookie (expire 0) unless remembered.
		}
	}

	/**
	 * Refuse password sign-in over XML-RPC for accounts with 2FA enabled.
	 *
	 * XML-RPC carries the account password and cannot prompt for a second
	 * factor, so allowing it would defeat 2FA. Application passwords remain the
	 * supported mechanism for programmatic access.
	 *
	 * @param mixed $user Result of the authenticate chain so far.
	 * @return mixed Original value, or WP_Error to block.
	 */
	public function block_xmlrpc( $user ) {
		if ( $user instanceof WP_User
			&& defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST
			&& TwoFactorService::is_enabled( (int) $user->ID )
		) {
			return new WP_Error(
				'bn_2fa_xmlrpc_blocked',
				__( 'This account uses two-factor authentication and cannot sign in over XML-RPC. Use an application password instead.', 'buddynext' )
			);
		}
		return $user;
	}

	/**
	 * Interpose the interim 2FA form on any sign-in that fires wp_login.
	 *
	 * Fires on wp_login, where wp_signon has already verified the password and
	 * set the auth cookie. For a 2FA account we destroy that session and present the
	 * challenge instead, so no usable session exists until a code verifies: the form
	 * itself on wp-login.php, a redirect to it from any other page, a 409 for a JSON
	 * client. BuddyNext's own sign-ins (SessionIssuer, after its code step) are left alone.
	 *
	 * @param string       $user_login Username.
	 * @param WP_User|null $user       Authenticated user.
	 * @return void
	 */
	public function interpose_challenge( $user_login, $user = null ): void {
		if ( ! $user instanceof WP_User || SessionIssuer::is_issuing( (int) $user->ID ) ) {
			return;
		}
		if ( ! TwoFactorService::is_enabled( (int) $user->ID ) ) {
			return;
		}

		// The login form's nonce was already validated by wp_signon before this
		// action fired, so reading the submitted remember/redirect values here is
		// safe; we only echo them back after sanitising.
		// phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended
		$remember = $this->remember[ (int) $user->ID ] ?? ! empty( $_POST['rememberme'] );
		// WooCommerce's login form names its destination `redirect`; complete() validates whichever arrives.
		$redirect_to = isset( $_REQUEST['redirect_to'] ) || isset( $_POST['redirect'] )
			? esc_url_raw( wp_unslash( (string) ( $_REQUEST['redirect_to'] ?? $_POST['redirect'] ) ) )
			: '';
		// phpcs:enable WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended
		// A form with no destination field (WooCommerce My Account): back to the page it was on, when that is on this
		// site and is not wp-login.php itself.
		if ( '' === $redirect_to ) {
			// Raw: wp_get_referer() drops a referer equal to the current URL, and this form posts to its own page.
			$referer = (string) wp_get_raw_referer();
			if ( '' !== $referer && ! str_contains( (string) wp_parse_url( $referer, PHP_URL_PATH ), 'wp-login.php' ) ) {
				$redirect_to = esc_url_raw( wp_validate_redirect( $referer, '' ) );
			}
		}

		// The password alone is not a session: destroy the one core just issued and take its cookies back, including
		// any Set-Cookie already queued on this response.
		$manager = \WP_Session_Tokens::get_instance( (int) $user->ID );
		foreach ( $this->tokens[ (int) $user->ID ] ?? array() as $session_token ) {
			$manager->destroy( $session_token );
		}
		unset( $this->tokens[ (int) $user->ID ], $this->remember[ (int) $user->ID ] );
		$this->drop_queued_auth_cookies();
		wp_clear_auth_cookie();

		$token = TwoFactorService::issue_login_challenge( (int) $user->ID, $remember );

		if ( wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || wp_is_json_request() || ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) ) {
			// Nothing to redirect: a client of this route cannot show the challenge, so it is refused.
			$this->refuse_json();
			return;
		}

		if ( 'wp-login.php' === ( $GLOBALS['pagenow'] ?? '' ) ) {
			$this->render_form( $token, $redirect_to, '', self::blocked_notice() );
			$this->halt();
			return;
		}

		// Any other form that signs in with wp_signon (My Account, a custom form): the challenge screen.
		wp_safe_redirect(
			add_query_arg(
				array(
					'action'       => self::ACTION,
					'bn_2fa_token' => rawurlencode( $token ),
					'redirect_to'  => rawurlencode( $redirect_to ),
				),
				site_url( 'wp-login.php', 'login' )
			)
		);
		$this->halt();
	}

	/**
	 * Remove the auth cookies already queued on this response, leaving every other Set-Cookie alone.
	 *
	 * @return void
	 */
	private function drop_queued_auth_cookies(): void {
		if ( headers_sent() ) {
			return;
		}
		$names = array( constant( 'AUTH_COOKIE' ), constant( 'SECURE_AUTH_COOKIE' ), constant( 'LOGGED_IN_COOKIE' ) );
		$keep  = array();
		foreach ( headers_list() as $header ) {
			if ( 0 !== stripos( $header, 'Set-Cookie:' ) ) {
				continue;
			}
			$value = ltrim( substr( $header, 11 ) );
			foreach ( $names as $name ) {
				if ( 0 === strpos( $value, $name . '=' ) ) {
					continue 2;
				}
			}
			$keep[] = $header;
		}
		header_remove( 'Set-Cookie' );
		foreach ( $keep as $header ) {
			header( $header, false );
		}
	}

	/**
	 * Answer a request that cannot show the challenge: 409, in JSON.
	 *
	 * @return void
	 */
	protected function refuse_json(): void {
		$body = array(
			'code'    => 'bn_second_factor',
			'message' => __( 'This account uses two-factor authentication. Sign in on the website to finish.', 'buddynext' ),
			'data'    => array( 'status' => 409 ),
		);
		// What wp_send_json() sends, without its doing-it-wrong notice when this fires inside a REST request.
		if ( ! headers_sent() ) {
			status_header( 409 );
			header( 'Content-Type: application/json; charset=' . get_option( 'blog_charset' ) );
		}
		echo wp_json_encode( $body );
		$this->halt();
	}

	/**
	 * Stop the request after a redirect or a rendered form.
	 *
	 * @return void
	 */
	protected function halt(): void {
		exit;
	}

	/**
	 * Why the code is being asked for again: the community sign-in was blocked at the code step and
	 * handed over to this screen (the login store adds bn_signin_notice to that post). '' otherwise.
	 *
	 * @return string
	 */
	public static function blocked_notice(): string {
		// A display hint only: the password was already verified by wp_signon before this runs.
		// phpcs:disable WordPress.Security.NonceVerification.Missing
		$tag = isset( $_POST['bn_signin_notice'] ) ? sanitize_key( wp_unslash( (string) $_POST['bn_signin_notice'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		if ( 'blocked' !== $tag ) {
			return '';
		}
		return __( 'Your site\'s security settings blocked the community sign-in. Enter your code once more to finish signing in.', 'buddynext' );
	}

	/**
	 * Render or validate the interim challenge at wp-login.php?action=bn_2fa.
	 *
	 * @return void
	 */
	public function handle_challenge(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$token       = isset( $_REQUEST['bn_2fa_token'] )
			? sanitize_text_field( wp_unslash( (string) $_REQUEST['bn_2fa_token'] ) )
			: '';
		$redirect_to = isset( $_REQUEST['redirect_to'] )
			? esc_url_raw( wp_unslash( (string) $_REQUEST['redirect_to'] ) )
			: '';
		$send_email  = ! empty( $_GET['bn_2fa_send_email'] );
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$ticket = '' !== $token ? TwoFactorService::peek_login_challenge( $token ) : null;
		if ( null === $ticket ) {
			wp_safe_redirect( add_query_arg( 'bn_2fa', 'expired', wp_login_url( $redirect_to ) ) );
			$this->halt();
			return;
		}

		// Email-code fallback: mail a one-time code, then re-show the form. The
		// per-ticket resend cooldown (shared with the REST flow) absorbs repeat
		// clicks so this can't be turned into an email-bomb; the notice stays the
		// same either way so it never reveals the cooldown state.
		if ( $send_email ) {
			if ( TwoFactorService::can_resend_email_code( $token ) ) {
				TwoFactorService::send_email_code( $ticket['user'] );
			}
			$this->render_form(
				$token,
				$redirect_to,
				'',
				__( 'We emailed a one-time code to the address on your account.', 'buddynext' )
			);
			$this->halt();
		}

		$is_post = isset( $_SERVER['REQUEST_METHOD'] ) && 'POST' === $_SERVER['REQUEST_METHOD'];
		if ( $is_post ) {
			// The bn_2fa_token IS the CSRF credential: a 32-char, single-use,
			// short-TTL server-side ticket minted only after the password verified
			// (same model as the REST /auth/2fa flow). A WP nonce can't be used
			// here because interpose_challenge clears the auth cookie, so the POST
			// arrives as user 0 and a user-bound nonce would never match.
			// phpcs:disable WordPress.Security.NonceVerification.Missing
			$code = isset( $_POST['bn_2fa_code'] )
				? sanitize_text_field( wp_unslash( (string) $_POST['bn_2fa_code'] ) )
				: '';
			// phpcs:enable WordPress.Security.NonceVerification.Missing

			// Verify under the shared per-ticket brute-force throttle: after
			// TwoFactorService::TRY_MAX wrong codes the ticket locks out until the
			// member re-enters their password and a fresh ticket is issued.
			$verified = TwoFactorService::verify_login_challenge( $token, (int) $ticket['user'], $code );
			if ( true === $verified ) {
				TwoFactorService::consume_login_challenge( $token );
				$this->complete( (int) $ticket['user'], ! empty( $ticket['remember'] ), $redirect_to );
			}

			$this->render_form(
				$token,
				$redirect_to,
				$verified instanceof WP_Error
					? $verified->get_error_message()
					: __( 'That code was not correct. Try again, or use a backup code.', 'buddynext' )
			);
			$this->halt();
		}

		$this->render_form( $token, $redirect_to );
		$this->halt();
	}

	/**
	 * Establish the session once the second factor has verified, then redirect.
	 *
	 * Opens the session through SessionIssuer, whose wp_login this guard leaves alone.
	 *
	 * @param int    $user_id     Verified user ID.
	 * @param bool   $remember    Persistent cookie.
	 * @param string $redirect_to Post-login destination (validated).
	 * @return void
	 */
	private function complete( int $user_id, bool $remember, string $redirect_to ): void {
		// SessionIssuer replays the approval and blocked-network gates: the ticket
		// can be minutes old, so the member may have been held since it was issued.
		$session = buddynext_service( 'session' )->finish_second_factor( $user_id, $remember );
		if ( is_wp_error( $session ) ) {
			wp_die(
				esc_html( SessionIssuer::refusal_message( $session ) ),
				'',
				array(
					'response'  => 403,
					'back_link' => true,
				)
			);
		}

		$dest = '' !== $redirect_to ? $redirect_to : admin_url();
		wp_safe_redirect( wp_validate_redirect( $dest, admin_url() ) );
		$this->halt();
	}

	/**
	 * Render the interim challenge form in the native wp-login.php chrome.
	 *
	 * @param string $token       Challenge ticket token.
	 * @param string $redirect_to Post-login destination.
	 * @param string $error       Optional error message.
	 * @param string $notice      Optional info notice.
	 * @return void
	 */
	private function render_form( string $token, string $redirect_to, string $error = '', string $notice = '' ): void {
		$action_url = site_url( 'wp-login.php?action=' . self::ACTION, 'login_post' );
		$email_url  = add_query_arg(
			array(
				'action'            => self::ACTION,
				'bn_2fa_token'      => rawurlencode( $token ),
				'bn_2fa_send_email' => '1',
				'redirect_to'       => rawurlencode( $redirect_to ),
			),
			site_url( 'wp-login.php', 'login' )
		);

		// The ticket can be in this page's address: never hand it to another site in a Referer.
		if ( ! headers_sent() ) {
			header( 'Referrer-Policy: no-referrer' );
		}

		$wp_error = new WP_Error();
		if ( '' !== $error ) {
			$wp_error->add( 'bn_2fa_error', $error );
		}

		login_header( __( 'Two-Factor Verification', 'buddynext' ), '', $wp_error );

		if ( '' !== $notice ) {
			echo '<p class="message">' . esc_html( $notice ) . '</p>';
		}
		?>
		<form name="bn_2fa_form" id="loginform" action="<?php echo esc_url( $action_url ); ?>" method="post">
			<p><?php esc_html_e( 'Enter the code from your authenticator app, an emailed code, or a backup code to finish signing in.', 'buddynext' ); ?></p>
			<p>
				<label for="bn_2fa_code"><?php esc_html_e( 'Verification code', 'buddynext' ); ?></label>
				<input type="text" name="bn_2fa_code" id="bn_2fa_code" class="input" value="" size="20"
					autocomplete="one-time-code" inputmode="numeric" autocapitalize="off" autofocus="autofocus" />
			</p>
			<input type="hidden" name="bn_2fa_token" value="<?php echo esc_attr( $token ); ?>" />
			<input type="hidden" name="redirect_to" value="<?php echo esc_url( $redirect_to ); ?>" />
			<p class="submit">
				<input type="submit" name="wp-submit" id="wp-submit" class="button button-primary button-large"
					value="<?php esc_attr_e( 'Verify', 'buddynext' ); ?>" />
			</p>
		</form>
		<p id="nav">
			<a href="<?php echo esc_url( $email_url ); ?>"><?php esc_html_e( 'Email me a code instead', 'buddynext' ); ?></a>
		</p>
		<?php
		login_footer( 'bn_2fa_code' );
		$this->halt();
	}
}
