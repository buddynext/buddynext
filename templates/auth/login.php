<?php
/**
 * BuddyNext — Login template (v2 design system).
 *
 * Centered single-column auth card with brand-gradient hero, sign-in
 * form (email/username + password + Remember-me + Forgot-password +
 * Sign-in primary), optional social SSO row (when third-party providers
 * have registered via the buddynext_auth_social_providers filter), and
 * a "New here?" link to /signup/.
 *
 * Form submit posts to POST /buddynext/v1/auth/login via the
 * buddynext/auth-login Interactivity store. Errors surface inline
 * without a page reload. The form itself is a standard POST to
 * wp-login.php (log / pwd / rememberme / redirect_to), which is what the
 * store hands it to when a security plugin blocks REST for logged-out
 * visitors, and what a browser does if the store never loads.
 * Credentials never go into a URL.
 *
 * Already-logged-in users are redirected upstream in
 * PageRouter::dispatch_hub_template().
 *
 * @package BuddyNext
 * @since   1.0.0
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

// Only advertise "Create an account" when a stranger can actually sign up
// (closed and invite-only have no public sign-up; invitees use their link).
$registration_open = \BuddyNext\Auth\RegistrationPolicy::public_signup_open();

// Pre-fill from query params (e.g. ?login=failed redirect).
$login_error = '';
if ( isset( $_GET['login'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	$login_param = sanitize_text_field( wp_unslash( $_GET['login'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	if ( 'failed' === $login_param ) {
		$login_error = __( 'Incorrect username or password. Try again.', 'buddynext' );
	} elseif ( 'invalidcombo' === $login_param ) {
		$login_error = __( 'No account found with that email address.', 'buddynext' );
	}
}

if ( isset( $_GET['registration'] ) && 'disabled' === sanitize_key( $_GET['registration'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	$login_error = __( 'Registration is currently closed. Please sign in with an existing account.', 'buddynext' );
}

// Social sign-in failures (and the approval / takeover-guard notices) are passed
// back here by SocialLogin::bail() as a CODE, never as a message. The code is
// resolved against a server-side allowlist, so anything else in the query string
// collapses to one generic sentence.
//
// This used to render whatever text it found in ?bn_social_error=, which meant
// anyone could hand out a link that put their own words — "your account is
// locked, call this number" — inside a role="alert" banner on the real login page
// of the real domain. Escaped, so never XSS, but a ready-made phishing primitive
// on the most trust-sensitive page in the product.
if ( isset( $_GET['bn_social_error'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	$login_error = \BuddyNext\Auth\SocialLogin::error_message(
		sanitize_key( wp_unslash( (string) $_GET['bn_social_error'] ) ) // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	);
}

// Priority chain: explicit ?redirect_to= > the same-site page the visitor came
// from (AuthController::referer_destination) > owner option
// (RedirectSettings::login) > activity feed. An empty value here hands the last
// two to the server-side resolver in AuthController.
$redirect_to = isset( $_GET['redirect_to'] ) ? sanitize_url( wp_unslash( $_GET['redirect_to'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
if ( '' === $redirect_to ) {
	$redirect_to = \BuddyNext\Auth\AuthController::referer_destination();
}

// A door that cannot show the code step itself (social sign-in) sends a 2FA member
// here with ?bn_2fa=<ticket>. Open the existing code step for a live ticket; anything
// else (expired, made up) falls back to the plain form with the same notice.
$twofa_ticket = '';
if ( isset( $_GET['bn_2fa'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	$twofa_ticket = \BuddyNext\Auth\TwoFactorService::pending_ticket( sanitize_text_field( wp_unslash( (string) $_GET['bn_2fa'] ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	if ( '' === $twofa_ticket ) {
		$login_error = __( 'Your sign-in session expired. Please sign in again.', 'buddynext' );
	}
}

/**
 * Filter — third-party social-login providers.
 *
 * @param array<int,array<string,string>> $providers Provider list.
 */
$social_providers = (array) apply_filters( 'buddynext_auth_social_providers', array() );

$rest_root  = esc_url_raw( rest_url( 'buddynext/v1/' ) );
$rest_nonce = wp_create_nonce( 'wp_rest' );
$signup_url = \BuddyNext\Core\PageRouter::signup_url( null ); // Carries the visitor's destination through.
?>
<div class="bn-auth-page">
	<div class="bn-auth-shell" data-panel="<?php echo (bool) get_option( 'buddynext_auth_panel_show', true ) ? 'on' : 'off'; ?>">
	<?php buddynext_get_template( 'auth/parts/auth-aside.php', array() ); ?>
	<div class="bn-auth-card"
		data-variant="login"
		data-wp-class--bn-2fa-active="state.twofaStep"
		data-wp-interactive="buddynext/auth-login"
		<?php
		// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped
		echo wp_interactivity_data_wp_context(
			array(
				'user'           => '',
				'password'       => '',
				'remember'       => false,
				'submitting'     => false,
				'error'          => $login_error,
				'restNonce'      => $rest_nonce,
				'restUrl'        => $rest_root,
				'redirectTo'     => esc_url_raw( $redirect_to ),
				'twofaStep'      => '' !== $twofa_ticket,
				'twofaToken'     => $twofa_ticket,
				'twofaCode'      => '',
				'twofaError'     => '',
				'emailHint'      => '',
				'emailSent'      => false,
				'blockedMessage' => __( 'Your site\'s security settings blocked the community sign-in. Taking you to the standard sign-in.', 'buddynext' ),
			)
		);
		// phpcs:enable WordPress.Security.EscapeOutput.OutputNotEscaped
		?>
		>

		<div class="bn-auth-body">
			<section class="bn-auth-panel" data-active>
				<?php buddynext_get_template( 'auth/parts/auth-form-logo.php', array() ); ?>
				<h1 class="bn-auth-title"><?php esc_html_e( 'Welcome back', 'buddynext' ); ?></h1>
				<p class="bn-auth-sub"><?php esc_html_e( 'Sign in to your account to continue.', 'buddynext' ); ?></p>

				<?php
				/** This filter is documented in wp-login.php */
				$bn_login_message = trim( (string) apply_filters( 'login_message', '' ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's own line above its sign-in form; this page replaces that form.
				if ( '' !== $bn_login_message ) :
					?>
					<div class="bn-auth-notice" role="status"><?php echo wp_kses_post( $bn_login_message ); ?></div>
				<?php endif; ?>

				<div class="bn-auth-field__msg" role="alert" aria-live="polite"
					data-wp-bind--hidden="!state.error"
					data-wp-text="state.error"></div>

				<form class="bn-auth-form"
					method="post"
					action="<?php echo esc_url( site_url( 'wp-login.php', 'login_post' ) ); ?>"
					novalidate
					data-wp-on--submit="actions.submitLogin">
					<?php if ( '' !== $redirect_to ) : ?>
						<input type="hidden" name="redirect_to" value="<?php echo esc_url( $redirect_to ); ?>" />
					<?php endif; ?>

					<div class="bn-auth-field">
						<label class="bn-auth-label" for="bn-login-user">
							<?php esc_html_e( 'Email or username', 'buddynext' ); ?>
						</label>
						<input class="bn-input"
							type="text"
							id="bn-login-user"
							name="log"
							autocomplete="username"
							required
							data-wp-bind--disabled="state.submitting"
							data-wp-on--input="actions.setUser" />
					</div>

					<div class="bn-auth-field">
						<label class="bn-auth-label" for="bn-login-password">
							<?php esc_html_e( 'Password', 'buddynext' ); ?>
						</label>
						<div class="bn-auth-pw">
							<input class="bn-input bn-auth-pw__input"
								type="password"
								id="bn-login-password"
								name="pwd"
								autocomplete="current-password"
								required
								data-wp-bind--disabled="state.submitting"
								data-wp-on--input="actions.setPassword" />
							<button type="button" class="bn-auth-pw__toggle"
								data-bn-pw-toggle
								aria-controls="bn-login-password"
								aria-pressed="false"
								aria-label="<?php esc_attr_e( 'Show password', 'buddynext' ); ?>"
								data-show-label="<?php esc_attr_e( 'Show', 'buddynext' ); ?>"
								data-hide-label="<?php esc_attr_e( 'Hide', 'buddynext' ); ?>"
								data-show-aria="<?php esc_attr_e( 'Show password', 'buddynext' ); ?>"
								data-hide-aria="<?php esc_attr_e( 'Hide password', 'buddynext' ); ?>"><?php esc_html_e( 'Show', 'buddynext' ); ?></button>
						</div>
					</div>

					<div class="bn-auth-field bn-auth-field--check">
						<label class="bn-auth-check">
							<input type="checkbox"
								name="rememberme"
								value="forever"
								data-wp-bind--checked="context.remember"
								data-wp-bind--disabled="state.submitting"
								data-wp-on--change="actions.toggleRemember" />
							<span><?php esc_html_e( 'Remember me', 'buddynext' ); ?></span>
						</label>
						<a class="bn-auth-link" href="<?php echo esc_url( \BuddyNext\Core\PageRouter::reset_url( $redirect_to ) ); ?>">
							<?php esc_html_e( 'Forgot password?', 'buddynext' ); ?>
						</a>
					</div>

					<button class="bn-btn"
						data-variant="primary"
						data-size="lg"
						data-full
						type="submit"
						data-wp-bind--disabled="state.submitDisabled">
						<span data-wp-bind--hidden="state.submitting"><?php esc_html_e( 'Sign in', 'buddynext' ); ?></span>
						<span data-wp-bind--hidden="!state.submitting" hidden><?php esc_html_e( 'Signing in...', 'buddynext' ); ?></span>
						<?php buddynext_icon( 'arrow-right' ); ?>
					</button>
				</form>

				<?php
				/**
				 * Fires under the password form, inside the sign-in panel.
				 *
				 * A place for another sign-in door (Pro's emailed login link) to add its entry point.
				 *
				 * @since 1.3.1
				 */
				do_action( 'buddynext_login_after_form' );
				?>

				<?php if ( ! empty( $social_providers ) ) : ?>
					<div class="bn-auth-divider"><?php esc_html_e( 'or continue with', 'buddynext' ); ?></div>
					<div class="bn-auth-social">
						<?php
						foreach ( $social_providers as $provider ) :
							$pid    = isset( $provider['id'] ) ? sanitize_key( $provider['id'] ) : '';
							$plabel = isset( $provider['label'] ) ? (string) $provider['label'] : '';
							$picon  = isset( $provider['icon'] ) ? sanitize_key( $provider['icon'] ) : 'globe';
							$purl   = isset( $provider['url'] ) ? esc_url_raw( $provider['url'] ) : '';
							if ( '' === $pid || '' === $purl ) {
								continue;
							}
							?>
							<a class="bn-btn" data-variant="secondary" data-size="lg"
								href="<?php echo esc_url( $purl ); ?>"
								aria-label="
								<?php
								/* translators: %s: provider name (e.g. Google). */
								echo esc_attr( sprintf( __( 'Continue with %s', 'buddynext' ), $plabel ) );
								?>
								">
								<?php buddynext_icon( $picon ); ?>
								<span><?php echo esc_html( $plabel ); ?></span>
							</a>
						<?php endforeach; ?>
					</div>
				<?php endif; ?>

				<?php if ( $registration_open ) : ?>
					<div class="bn-auth-foot">
						<?php esc_html_e( 'New here?', 'buddynext' ); ?>
						<a href="<?php echo esc_url( $signup_url ); ?>">
							<?php esc_html_e( 'Create an account', 'buddynext' ); ?>
						</a>
					</div>
				<?php endif; ?>
			</section>

			<!-- Two-step verification panel (shown only after a 2FA-enabled password check) -->
			<section class="bn-auth-panel bn-2fa-loginpanel">
				<h1 class="bn-auth-title"><?php esc_html_e( 'Two-step verification', 'buddynext' ); ?></h1>
				<p class="bn-auth-sub"><?php esc_html_e( 'Enter the 6-digit code from your authenticator app.', 'buddynext' ); ?></p>

				<div class="bn-auth-field__msg" role="alert" aria-live="polite"
					data-wp-bind--hidden="!state.twofaError"
					data-wp-text="state.twofaError"></div>

				<form class="bn-auth-form"
					method="post"
					novalidate
					data-wp-on--submit="actions.submitTwoFactor">

					<div class="bn-auth-field">
						<label class="bn-auth-label" for="bn-login-2fa-code">
							<?php esc_html_e( 'Verification code', 'buddynext' ); ?>
						</label>
						<input class="bn-input"
							type="text"
							id="bn-login-2fa-code"
							name="code"
							inputmode="numeric"
							autocomplete="one-time-code"
							maxlength="9"
							placeholder="123456"
							required
							data-wp-bind--disabled="state.submitting"
							data-wp-on--input="actions.setTwofaCode" />
						<span class="bn-auth-hint">
							<?php esc_html_e( 'Lost your device? Enter one of your backup codes instead.', 'buddynext' ); ?>
						</span>
					</div>

					<button class="bn-btn"
						data-variant="primary"
						data-size="lg"
						data-full
						type="submit"
						data-wp-bind--disabled="state.twofaDisabled">
						<span data-wp-bind--hidden="state.submitting"><?php esc_html_e( 'Verify and sign in', 'buddynext' ); ?></span>
						<span data-wp-bind--hidden="!state.submitting" hidden><?php esc_html_e( 'Verifying...', 'buddynext' ); ?></span>
						<?php buddynext_icon( 'arrow-right' ); ?>
					</button>
				</form>

				<div class="bn-auth-foot">
					<button type="button" class="bn-auth-linkbtn"
						data-wp-bind--disabled="state.emailSent"
						data-wp-on--click="actions.sendEmailCode">
						<span data-wp-bind--hidden="state.emailSent"><?php esc_html_e( 'Email me a code instead', 'buddynext' ); ?></span>
						<span data-wp-bind--hidden="!state.emailSent" hidden data-wp-text="state.emailHintText"></span>
					</button>
				</div>
			</section>

			<?php
			/**
			 * Fires after the sign-in and two-step panels, inside the login card.
			 *
			 * Panels printed here are siblings of the Free panels; an add-on shows one by
			 * hiding `.bn-auth-panel[data-active]` on the card the way `.bn-2fa-active` does.
			 * The card's Interactivity context (`buddynext/auth-login`) is readable from a
			 * nested store, so an add-on can open the two-step panel with a ticket.
			 *
			 * @since 1.3.1
			 */
			do_action( 'buddynext_login_panels' );
			?>
		</div>
	</div>
	</div>
</div>
