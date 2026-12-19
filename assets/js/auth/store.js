/* BuddyNext — password show/hide toggle shared by every auth screen. */
import { store } from '@wordpress/interactivity';

/* -- i18n -------------------------------------------------------------- */
/* Translated strings are injected server-side into the Interactivity state
 * (AssetService::i18n_auth) because Script Modules cannot use
 * wp_set_script_translations(). The dictionary is read once from the
 * buddynext/auth namespace below; each lookup keeps the English literal as a
 * fallback so the UI never breaks if the state is absent. */
let I18N = {};
function t( k, fb ) { return ( I18N && I18N[ k ] ) || fb; }

const authStore = store( 'buddynext/auth', {} );

I18N = ( authStore.state && authStore.state.i18n ) || {};

/*
 * Password show/hide toggle.
 *
 * Store-independent and delegated so the one handler serves both the login and
 * signup screens (both load this module). The button finds its input via the
 * enclosing .bn-auth-pw wrapper, falling back to aria-controls. Labels/aria are
 * read from data-* attributes so they stay translatable. Bound once.
 */
if ( typeof document !== 'undefined' && ! document.__bnPwToggleBound ) {
	document.addEventListener( 'click', function ( ev ) {
		var btn = ( ev.target && ev.target.closest ) ? ev.target.closest( '[data-bn-pw-toggle]' ) : null;
		if ( ! btn ) { return; }
		ev.preventDefault();

		var wrap  = btn.closest( '.bn-auth-pw' );
		var input = wrap ? wrap.querySelector( 'input' ) : null;
		if ( ! input ) {
			var id = btn.getAttribute( 'aria-controls' );
			input  = id ? document.getElementById( id ) : null;
		}
		if ( ! input ) { return; }

		var show   = input.type === 'password';
		input.type = show ? 'text' : 'password';
		btn.setAttribute( 'aria-pressed', show ? 'true' : 'false' );
		btn.textContent = show
			? ( btn.getAttribute( 'data-hide-label' ) || t( 'hide', 'Hide' ) )
			: ( btn.getAttribute( 'data-show-label' ) || t( 'show', 'Show' ) );
		var aria = show ? btn.getAttribute( 'data-hide-aria' ) : btn.getAttribute( 'data-show-aria' );
		if ( aria ) { btn.setAttribute( 'aria-label', aria ); }
	} );
	document.__bnPwToggleBound = true;
}
