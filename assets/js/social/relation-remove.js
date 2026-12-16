/* BuddyNext — generic relation-removal click handler.
 *
 * Any markup that follows this contract gets unblock / unmute /
 * unrestrict behaviour for free, anywhere in the app:
 *
 *   <element data-relation="block|mute|restrict" data-user-id="123">
 *     ...
 *     <button data-bn-relation-remove>Unblock</button>
 *   </element>
 *
 * A row carrying data-bn-reload reloads the page on success instead (it stood
 * for content the relation hid, which only a fresh render can show).
 *
 * On click the handler DELETEs /buddynext/v1/users/{id}/{relation}.
 * On success it removes the row from the DOM, toasts the row's
 * data-bn-done text and, when the list is now empty, swaps it for the list's
 * data-bn-empty line; on failure it toasts the server's reason and re-enables
 * the button. The listener is attached to `document` once, so adding
 * relation rows later (e.g. via Interactivity hydration) works without
 * re-binding.
 *
 * Imported as a side-effect by every store/module that renders relation
 * rows: profile/store.js (Privacy section), notifications/store.js
 * (Muted sidebar widget). Idempotent — installing twice is harmless,
 * because the event listener is attached on a guard flag.
 */

import { bnToast } from '@buddynext/shell-dialog';
import { restFetch, toastRestError } from '@buddynext/rest-client';
import { onNavReady } from '@buddynext/nav-init';

const INSTALLED = '__bnRelationRemoveInstalled';

function installRelationRemove() {
	if ( window[ INSTALLED ] ) { return; }
	window[ INSTALLED ] = true;

	document.addEventListener( 'click', async ( e ) => {
		const btn = e.target.closest( '[data-bn-relation-remove]' );
		if ( ! btn ) { return; }
		const row = btn.closest( '[data-relation][data-user-id]' );
		if ( ! row ) { return; }
		const userId  = parseInt( row.dataset.userId, 10 );
		const action  = row.dataset.relation; // "block" | "mute" | "restrict"
		if ( ! userId || ! action ) { return; }

		btn.disabled = true;

		// Resolve the REST nonce. Three sources, in priority order:
		//   1. Row-level data-bn-nonce — the widget emits its own nonce
		//      so it works even when rendered outside its surface's
		//      data-wp-context (sidebar sidecards mounted via the shell's
		//      buddynext_right_sidebar action are siblings of, not
		//      descendants of, the page's main wp-context root).
		//   2. window.wpApiSettings.nonce — the wp-api stock nonce. Only
		//      present when wp-api is enqueued (e.g. profile-edit).
		//   3. Nearest data-wp-context ancestor — last resort.
		let wpNonce = row.dataset.bnNonce || window.wpApiSettings?.nonce || '';
		if ( ! wpNonce ) {
			const ctxEl = row.closest( '[data-wp-context]' );
			if ( ctxEl ) {
				try {
					const ctx = JSON.parse( ctxEl.getAttribute( 'data-wp-context' ) );
					wpNonce = ctx.restNonce || ctx.nonce || '';
				} catch ( _err ) {}
			}
		}

		try {
			const res     = await restFetch( `/users/${ userId }/${ action }`, {
				method:       'DELETE',
				nonce:        wpNonce,
				toastOnError: false,
			} );
			// Already cleared in another tab is the state the member asked for.
			if ( ! res.ok && 404 !== res.status ) { throw res; }
			const list  = row.parentElement;
			const empty = list && list.dataset.bnEmpty;
			row.remove();
			if ( row.dataset.bnDone ) {
				bnToast( row.dataset.bnDone, { tone: 'success' } );
			}
			// A row that stands for content the relation hid (a muted member's Posts
			// tab) reloads, so what the member can see again is drawn.
			if ( row.hasAttribute( 'data-bn-reload' ) ) {
				window.location.reload();
				return;
			}
			// The empty line is otherwise only drawn on a fresh page load.
			if ( empty && ! list.querySelector( '[data-relation]' ) ) {
				const line = document.createElement( 'p' );
				line.className   = 'bn-ep-relations__empty';
				line.textContent = empty;
				list.replaceWith( line );
			}
		} catch ( e ) {
			btn.disabled = false;
			// This side-effect module is not an Interactivity store, so it reads
			// its one string from the shell dictionary (PageRouter bnShellData.i18n)
			// with an English fallback — see assets/js/shell/dialog.js si().
			const dict = ( window.bnShellData && window.bnShellData.i18n ) || {};
			toastRestError( e, dict.updateFailed || 'Could not update. Try again.' );
		}
	} );
}

onNavReady( installRelationRemove, { once: true } );

export { installRelationRemove };
