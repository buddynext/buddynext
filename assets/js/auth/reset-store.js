/* BuddyNext — Password-reset Interactivity API store.
 *
 * Powers templates/auth/reset.php, which has two modes:
 *   1. Request:  no key in the URL -> POST /auth/lost-password (sends the email).
 *   2. Set new:  ?key=...&login=... -> POST /auth/reset-password (commits it).
 *
 * Security lives in WordPress core (retrieve_password / check_password_reset_key
 * / reset_password); this store only drives the branded screen. Mirrors the
 * signup store: same rest() helper, inline field errors, generic messaging.
 *
 * When the site's security settings block REST for logged-out visitors, both
 * modes hand over to WordPress's own screens (wp-login.php lostpassword / rp),
 * so a member can still reset their password.
 */
import { store, getContext, withSyncEvent } from '@wordpress/interactivity';
import { refusedBeforeBuddyNext, restError, restFetch, submitFormNatively } from '@buddynext/rest-client';
import { passwordProblem } from '@buddynext/password-strength';

/* -- i18n -------------------------------------------------------------- */
/* Translated strings are injected server-side into the Interactivity state
 * (AssetService::i18n_auth_reset) because Script Modules cannot use
 * wp_set_script_translations(). The dictionary is read once from the
 * buddynext/auth-reset namespace below; each lookup keeps the English literal
 * as a fallback so the UI never breaks if the state is absent. fmt() fills
 * sprintf-style '%s'/'%d' placeholders. */
let I18N = {};
function t( k, fb ) { return ( I18N && I18N[ k ] ) || fb; }
function fmt( tpl, ...vals ) { let i = 0; return String( null == tpl ? '' : tpl ).replace( /%(?:(\d+)\$)?[sd]/g, ( m, pos ) => String( vals[ pos ? pos - 1 : i++ ] ?? '' ) ); }

function ctx() {
	try {
		return getContext();
	} catch ( _e ) {
		return {};
	}
}

function rest( c, path, opts ) {
	opts = opts || {};
	const init = {
		base: c.restUrl || '/wp-json/buddynext/v1/',
		nonce: c.restNonce || '',
		method: opts.method,
		toastOnError: false,
	};
	if ( typeof opts.body !== 'undefined' ) {
		init.body = opts.body;
	}
	return restFetch( '/' + String( path ).replace( /^\//, '' ), init );
}

function toast( message, tone ) {
	if ( typeof window.bnToast === 'function' ) {
		window.bnToast( message, tone || 'info' );
	}
}

const resetStore = store( 'buddynext/auth-reset', {
	state: {
		get error() { return ctx().error || ''; },
		get notice() { return ctx().notice || ''; },
		get submitting() { return !! ctx().submitting; },
		get done() { return !! ctx().done; },
		get loginError() {
			const c = ctx();
			return ( c.fieldErrors && c.fieldErrors.user_login ) || '';
		},
		get passwordError() {
			const c = ctx();
			return ( c.fieldErrors && c.fieldErrors.password ) || '';
		},
		get passwordInvalid() { return !! this.passwordError; },
	},
	actions: {
		setLogin( event ) {
			const c = ctx();
			c.login = event && event.target ? String( event.target.value || '' ) : '';
		},
		setPassword( event ) {
			const c = ctx();
			c.password = event && event.target ? String( event.target.value || '' ) : '';
		},

		// Mode 1 — request a reset link.
		requestReset: withSyncEvent( function* ( event ) {
			if ( event && typeof event.preventDefault === 'function' ) {
				event.preventDefault();
			}
			const form = event && event.target && 'FORM' === event.target.tagName ? event.target : null;
			const c = ctx();
			if ( c.submitting ) { return; }
			if ( ! ( c.login || '' ).trim() ) {
				c.error = t( 'enterEmailOrUsername', 'Please enter your email or username.' );
				return;
			}
			c.submitting = true;
			c.error = '';
			try {
				const r = yield rest( c, 'auth/lost-password', {
					method: 'POST',
					body:   { user_login: c.login || '', redirect_to: c.redirectTo || '' },
				} );
				const data = r.data;
				// Blocked before BuddyNext: post the same field to wp-login.php's
				// lost-password form (the form's action).
				if ( refusedBeforeBuddyNext( r ) && form ) {
					c.error = c.blockedMessage || '';
					submitFormNatively( form );
					return;
				}
				c.submitting = false;
				// A refusal (the rate limit) is not "the link is on its way": nothing was
				// sent, so keep the form up. Every accepted request still gets the same
				// generic success, so this reveals nothing about which accounts exist.
				if ( ! r.ok ) {
					c.error = restError( r, t( 'somethingWentWrong', 'Something went wrong. Try again.' ) );
					return;
				}
				c.done = true;
				c.notice = ( data && data.message ) || t( 'resetLinkSent', 'If an account matches, a reset link is on its way.' );
			} catch ( _e ) {
				c.submitting = false;
				c.error = t( 'somethingWentWrong', 'Something went wrong. Try again.' );
			}
		} ),

		// Mode 2 — set the new password from the emailed key.
		setNewPassword: withSyncEvent( function* ( event ) {
			if ( event && typeof event.preventDefault === 'function' ) {
				event.preventDefault();
			}
			const c = ctx();
			if ( c.submitting ) { return; }
			if ( ! ( c.password || '' ) ) {
				c.error = t( 'chooseNewPassword', 'Please choose a new password.' );
				return;
			}
			const problem = passwordProblem( c.password, [ c.resetLogin ] );
			if ( problem ) {
				c.error       = '';
				c.fieldErrors = { password: problem };
				return;
			}
			c.submitting = true;
			c.error = '';
			c.fieldErrors = {};
			try {
				const r = yield rest( c, 'auth/reset-password', {
					method: 'POST',
					body:   {
						key:      c.resetKey || '',
						login:    c.resetLogin || '',
						password: c.password || '',
						redirect_to: c.redirectTo || '',
					},
				} );
				const data = r.data;
				if ( ! r.ok || ! ( data && data.success ) ) {
					// Blocked before BuddyNext: WordPress's own reset screen takes the
					// same emailed key, and the member chooses the password there.
					if ( refusedBeforeBuddyNext( r ) && c.coreResetUrl ) {
						c.error = c.blockedMessage || '';
						window.location.href = c.coreResetUrl;
						return;
					}
					if ( data && data.data && data.data.fields ) {
						c.fieldErrors = data.data.fields;
					}
					c.error = ( data && data.message ) || t( 'couldNotResetPassword', 'Could not reset your password.' );
					c.submitting = false;
					return;
				}
				toast( t( 'passwordUpdated', 'Password updated. Please sign in.' ), 'success' );
				window.location.href = ( data && data.redirect_to ) || '/login/';
			} catch ( _e ) {
				c.submitting = false;
				c.error = t( 'somethingWentWrong', 'Something went wrong. Try again.' );
			}
		} ),
	},
} );

I18N = ( resetStore.state && resetStore.state.i18n ) || {};
