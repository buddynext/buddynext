/* BuddyNext — Space Members Interactivity API store. */
import { store, getContext, withSyncEvent } from '@wordpress/interactivity';
import { bnConfirm, bnPrompt, bnReloadWithToast, bnToast } from '@buddynext/shell-dialog';
import { restError, restFetch, toastRestError } from '@buddynext/rest-client';

/* -- i18n -------------------------------------------------------------- */
/* Translated strings are injected server-side into the Interactivity state
 * (AssetService::i18n_space_members) because Script Modules cannot use
 * wp_set_script_translations(). The dictionary is read once from the
 * buddynext/space-members namespace below; each lookup keeps the English
 * literal as a fallback so the UI never breaks if the state is absent.
 * fmt() fills sprintf-style '%s'/'%d' placeholders. */
let I18N = {};
function t( k, fb ) { return ( I18N && I18N[ k ] ) || fb; }
/** The name of the member a row's button acts on, so a confirm names the person instead of "this member". */
function memberNameOf( btn ) {
	const row = btn && btn.closest ? btn.closest( '.bn-space-settings__member-row, .bn-md-card, li, article' ) : null;
	const el  = row && row.querySelector( '.bn-space-settings__member-name, .bn-md-card__name, [class*="__name"]' );
	return el ? ( el.textContent || '' ).trim() : '';
}
function fmt( tpl, ...vals ) { let i = 0; return String( null == tpl ? '' : tpl ).replace( /%(?:(\d+)\$)?[sd]/g, ( m, pos ) => String( vals[ pos ? pos - 1 : i++ ] ?? '' ) ); }

/**
 * Report a failed member action. 404/409 mean the row is stale (someone else got
 * there first), so redraw the list rather than leave a row every retry fails on.
 *
 * @param {Object} res      restFetch result.
 * @param {string} fallback Text for a retryable failure.
 */
function memberActionFailed( res, fallback ) {
	if ( 404 === res.status || 409 === res.status ) {
		bnReloadWithToast( restError( res ), { tone: 'info' } );
		return;
	}
	toastRestError( res, fallback );
}

const spaceMembersStore = store( 'buddynext/space-members', {
	state: {
		// Per-card kebab menu — reads the card-scoped `menuOpen` context so
		// each member card opens its own overflow menu independently.
		get menuOpen() { return !! getContext().menuOpen; },
		get menuExpanded() { return getContext().menuOpen ? 'true' : 'false'; },
	},
	actions: {
		// Toggle the per-card overflow menu (View / Message stay primary;
		// the management actions live behind this kebab).
		toggleMenu: withSyncEvent( function ( event ) {
			if ( event && typeof event.stopPropagation === 'function' ) {
				event.stopPropagation();
			}
			const ctx = getContext();
			ctx.menuOpen = ! ctx.menuOpen;
		} ),

		// Close this card's menu when a click lands outside its wrapper.
		closeMenuOnOutside: withSyncEvent( function ( event ) {
			const ctx = getContext();
			if ( ! ctx.menuOpen ) { return; }
			// The kebab wrapper is emitted as .bn-md-card__menu-wrap (the shared
			// member-card menu), not .bn-space-members__menu-wrap — the old selector
			// never matched, so an inside-the-wrapper click that was not on a control
			// still closed the menu (card 10280272637 RFT round 4).
			const wrap = event && event.target
				? event.target.closest( '.bn-md-card__menu-wrap' )
				: null;
			const current = event && event.currentTarget ? event.currentTarget : null;
			if ( wrap && wrap === current ) { return; }
			ctx.menuOpen = false;
		} ),

		// Roster "Previous": keyset pages are forward-only, but every page is a real
		// navigation, so the browser's own Back lands on the exact previous page
		// fully hydrated. Use it when we arrived from a same-origin page; otherwise
		// let the link's href fall through to the first page (a deep link with no
		// usable history).
		goBack: withSyncEvent( function ( event ) {
			if ( event.metaKey || event.ctrlKey || event.shiftKey || event.altKey ) { return; }
			try {
				if ( document.referrer && 0 === document.referrer.indexOf( window.location.origin ) ) {
					if ( event && typeof event.preventDefault === 'function' ) { event.preventDefault(); }
					window.history.back();
				}
			} catch ( _e ) { /* fall through to the href. */ }
		} ),

		* removeMember( event ) {
			const ctx = getContext();
			const btn = event.target.closest( '[data-user-id]' );
			if ( ! btn || ! ctx.restNonce || ! ctx.spaceId ) { return; }
			ctx.menuOpen = false;
			const ok = yield bnConfirm( {
				title: memberNameOf( btn ) ? fmt( t( 'removeNamedTitle', 'Remove %s from this space?' ), memberNameOf( btn ) ) : t( 'removeMemberTitle', 'Remove this member?' ),
				body: t( 'removeMemberBody', 'They will lose access to this space immediately.' ),
				confirmLabel: t( 'remove', 'Remove' ),
				tone: 'danger',
			} );
			if ( ! ok ) { return; }
			try {
				const res = yield restFetch( '/spaces/' + ctx.spaceId + '/members/' + btn.dataset.userId, {
					method: 'DELETE',
					nonce: ctx.restNonce,
					toastOnError: false,
				} );
				if ( res.ok ) {
					window.location.reload();
				} else {
					memberActionFailed( res, t( 'removeMemberFailed', 'Could not remove member. Try again.' ) );
				}
			} catch ( _e ) {
				bnToast( t( 'removeMemberFailed', 'Could not remove member. Try again.' ), { tone: 'danger' } );
			}
		},

		* changeRole( event ) {
			const ctx  = getContext();
			const btn  = event.target.closest( '[data-user-id]' );
			const role = event.target.dataset.role || 'member';
			if ( ! btn || ! ctx.restNonce || ! ctx.spaceId ) { return; }
			ctx.menuOpen = false;
			try {
				const res = yield restFetch( '/spaces/' + ctx.spaceId + '/members/' + btn.dataset.userId + '/role', {
					method: 'PUT',
					nonce: ctx.restNonce,
					body: { role: role },
					toastOnError: false,
				} );
				if ( res.ok ) {
					window.location.reload();
				} else {
					memberActionFailed( res, t( 'updateRoleFailed', 'Could not update role. Try again.' ) );
				}
			} catch ( _e ) {
				bnToast( t( 'updateRoleFailed', 'Could not update role. Try again.' ), { tone: 'danger' } );
			}
		},

		* banMember( event ) {
			const ctx = getContext();
			const btn = event.target.closest( '[data-user-id]' );
			if ( ! btn || ! ctx.restNonce || ! ctx.spaceId ) { return; }
			ctx.menuOpen = false;
			// The reason is optional and is kept with the ban (the moderation log and the member's removed notice read it).
			const reason = yield bnPrompt( {
				title: memberNameOf( btn ) ? fmt( t( 'banNamedTitle', 'Ban %s from this space?' ), memberNameOf( btn ) ) : t( 'banMemberTitle', 'Ban this member?' ),
				body: t( 'banMemberBody', 'They will be removed and blocked from rejoining this space.' ),
				placeholder: t( 'banReasonPlaceholder', 'Reason (optional, kept in the moderation log)' ),
				inputLabel: t( 'banReasonLabel', 'Reason for the ban' ),
				maxLength: 500,
				confirmLabel: t( 'ban', 'Ban' ),
				tone: 'danger',
			} );
			if ( null === reason ) { return; }
			try {
				const res = yield restFetch( '/spaces/' + ctx.spaceId + '/bans', {
					method: 'POST',
					nonce: ctx.restNonce,
					body: { user_id: parseInt( btn.dataset.userId, 10 ), reason },
					toastOnError: false,
				} );
				if ( res.ok ) {
					window.location.reload();
				} else {
					memberActionFailed( res, t( 'banMemberFailed', 'Could not ban member. Try again.' ) );
				}
			} catch ( _e ) {
				bnToast( t( 'banMemberFailed', 'Could not ban member. Try again.' ), { tone: 'danger' } );
			}
		},

		* unbanMember( event ) {
			const ctx = getContext();
			const btn = event.target.closest( '[data-user-id]' );
			if ( ! btn || ! ctx.restNonce || ! ctx.spaceId ) { return; }
			const ok = yield bnConfirm( {
				title: t( 'unbanMemberTitle', 'Unban this member?' ),
				body: t( 'unbanMemberBody', 'They will be able to request or join this space again.' ),
				confirmLabel: t( 'unban', 'Unban' ),
				// Lifting a ban restores access; nothing is lost, so it is not a danger dialog.
				tone: 'default',
			} );
			if ( ! ok ) { return; }
			try {
				const res = yield restFetch( '/spaces/' + ctx.spaceId + '/bans/' + btn.dataset.userId, {
					method: 'DELETE',
					nonce: ctx.restNonce,
					toastOnError: false,
				} );
				if ( res.ok ) {
					window.location.reload();
				} else {
					memberActionFailed( res, t( 'unbanMemberFailed', 'Could not unban member. Try again.' ) );
				}
			} catch ( _e ) {
				bnToast( t( 'unbanMemberFailed', 'Could not unban member. Try again.' ), { tone: 'danger' } );
			}
		},

		inviteMember: withSyncEvent( function* ( event ) {
			// Bound to the form's submit, so Enter and the button both reach here.
			if ( event && typeof event.preventDefault === 'function' ) { event.preventDefault(); }
			const ctx = getContext();
			if ( ! ctx.restNonce || ! ctx.spaceId ) { return; }
			const root  = ( event.target.closest( '[data-bn-invite-form]' ) ) || document;
			const input = root.querySelector( '[data-bn-invite-identifier]' );
			const identifier = input ? String( input.value || '' ).trim() : '';
			if ( ! identifier ) {
				bnToast( t( 'enterIdentifier', 'Enter a username or email address.' ), { tone: 'danger' } );
				if ( input ) { input.focus(); }
				return;
			}
			const btn = root.querySelector( 'button' );
			if ( btn ) { btn.disabled = true; }
			try {
				const res = yield restFetch( '/spaces/' + ctx.spaceId + '/invite', {
					method: 'POST',
					nonce: ctx.restNonce,
					body: { identifier: identifier },
					toastOnError: false,
				} );
				if ( res.ok ) {
					// An attached invite sent nothing new: the server words it, and it is not a success toast.
					bnToast( ( res.data && res.data.message ) || t( 'inviteSent', 'Invitation sent' ), { tone: res.data && res.data.attached ? 'info' : 'success' } );
					if ( input ) { input.value = ''; }
				} else {
					const msg = ( res.data && res.data.message ) ? res.data.message : t( 'inviteFailed', 'Could not send the invitation.' );
					bnToast( msg, { tone: 'danger' } );
				}
			} catch ( _e ) {
				bnToast( t( 'inviteFailed', 'Could not send the invitation.' ), { tone: 'danger' } );
			} finally {
				if ( btn ) { btn.disabled = false; }
			}
		} ),
	},
} );

I18N = ( spaceMembersStore.state && spaceMembersStore.state.i18n ) || {};
