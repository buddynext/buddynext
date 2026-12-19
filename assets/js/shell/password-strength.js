/**
 * Password strength, the same on sign-up, reset and the account password change.
 *
 * Scored by WordPress core's zxcvbn (the zxcvbn-async script loads it), as WooCommerce
 * does. The required score and the refusal text come from the server
 * (PasswordPolicy::min_strength(), filter buddynext_password_min_strength) as this
 * module's data, so the browser and the REST check ask for the same thing. Until
 * zxcvbn has loaded the meter falls back to a character-mix estimate and nothing is
 * refused here: the server still checks.
 */

let settings = null;

function data() {
	if ( null === settings ) {
		settings = {};
		const el = document.getElementById( 'wp-script-module-data-@buddynext/password-strength' );
		try {
			settings = ( el && JSON.parse( el.textContent ) ) || {};
		} catch ( e ) {
			settings = {};
		}
	}
	return settings;
}

const MIN_LENGTH = 8;

/**
 * Strength from 0 (very weak) to 4 (strong).
 *
 * @param {string}   password Password.
 * @param {string[]} inputs   The member's name, email, username: a password made of them scores low.
 * @return {number} Score.
 */
export function passwordScore( password, inputs = [] ) {
	// The server trims, as WordPress does at sign-in; score what will be stored.
	password = ( password || '' ).trim();
	if ( ! password ) {
		return 0;
	}
	if ( 'function' === typeof window.zxcvbn ) {
		return window.zxcvbn( password, inputs.filter( Boolean ) ).score;
	}
	let s = 0;
	if ( password.length >= MIN_LENGTH ) { s++; }
	if ( /[A-Z]/.test( password ) && /[a-z]/.test( password ) ) { s++; }
	if ( /\d/.test( password ) ) { s++; }
	if ( /[^A-Za-z0-9]/.test( password ) ) { s++; }
	return s;
}

/**
 * Why the password would be refused, or '' when it may be sent.
 *
 * @param {string}   password Password.
 * @param {string[]} inputs   Name, email, username.
 * @return {string} Message.
 */
export function passwordProblem( password, inputs = [] ) {
	const d = data();
	password = ( password || '' ).trim();
	if ( password.length < MIN_LENGTH ) {
		return d.short || 'Use at least 8 characters.';
	}
	const min = Number( d.min ) || 0;
	if ( min > 0 && 'function' === typeof window.zxcvbn && passwordScore( password, inputs ) < min ) {
		return d.weak || 'Choose a stronger password.';
	}
	return '';
}
