/* BuddyNext — Spaces Interactivity API store. */
import { store, getContext, withSyncEvent } from '@wordpress/interactivity';
import { restFetch, toastRestError } from '@buddynext/rest-client';
import { onNavReady, bnPageUrl } from '@buddynext/nav-init';
import { bnClampPopoverToViewport } from '@buddynext/popover';
import { openCoverReposModal } from '@buddynext/cover-reposition';
import { foldAccents } from '@buddynext/slug';
import { bnConfirm, bnMarkReported, bnReloadWithToast, bnReportDialog, bnToast } from '@buddynext/shell-dialog';

/* -- i18n -------------------------------------------------------------- */
/* Translated strings are injected server-side into the Interactivity state
 * (AssetService::i18n_spaces) because Script Modules cannot use
 * wp_set_script_translations(). The dictionary is read once from the
 * buddynext/spaces namespace below; each lookup keeps the English literal as a
 * fallback so the UI never breaks if the state is absent. fmt() fills
 * sprintf-style '%s'/'%d' placeholders. */
let I18N = {};
function t( k, fb ) { return ( I18N && I18N[ k ] ) || fb; }
function fmt( tpl, ...vals ) { let i = 0; return String( null == tpl ? '' : tpl ).replace( /%[sd]/g, () => String( vals[ i++ ] ?? '' ) ); }

/* ── Shared helpers ────────────────────────────────────────────────── */

/**
 * The space-settings form the user last touched (the one the reactive savebar
 * submits / rolls back). Set by the savebarMarkDirty action; read by the
 * savebar submit/cancel actions and the beforeunload guard.
 *
 * @type {HTMLFormElement|null}
 */
var bnSavebarDirtyForm = null;

/**
 * Roll a space-settings form back to its captured pristine values (data-bn-default).
 *
 * @param {HTMLFormElement} form Form to restore.
 */
function bnSavebarRollback( form ) {
	if ( ! form ) { return; }
	var inputs = form.querySelectorAll( 'input, textarea, select' );
	for ( var i = 0; i < inputs.length; i++ ) {
		var el = inputs[ i ];
		if ( 'hidden' === el.type ) { continue; }
		if ( ! ( 'bnDefault' in el.dataset ) ) { continue; }
		if ( 'checkbox' === el.type || 'radio' === el.type ) {
			el.checked = '1' === el.dataset.bnDefault;
		} else {
			el.value = el.dataset.bnDefault;
		}
	}
}

/**
 * Show a child settings row only while its parent switch is on
 * (data-bn-follows="<parent input name>"). A hidden row still posts its value,
 * so the stored choice is kept.
 *
 * @param {HTMLFormElement} form Settings form.
 */
function bnSyncFollowers( form ) {
	if ( ! form ) { return; }
	form.querySelectorAll( '[data-bn-follows]' ).forEach( function ( row ) {
		var parent = form.querySelector( 'input[name="' + row.dataset.bnFollows + '"]' );
		row.hidden = !! parent && ! parent.checked;
	} );
}

/* ── Discussion-link typeahead (Integrations panel) ────────────────────── */

/** Debounce handle for the Discussion search box. @type {number} */
var discussionSearchTimer = null;
// Latest discussion search per picker; an older answer that lands later is dropped.
var discussionSearchSeq   = 0;
var parentSearchTimer     = null;

/**
 * Candidate parents the server returns per page (SpaceService::ELIGIBLE_PARENTS_PAGE).
 * A full page is the signal that more matches exist, so the picker offers a "keep
 * typing" affordance. Injected server-side into the buddynext/spaces state (read
 * below, once the store is created) so it can never drift from the server default;
 * this literal is only the fallback used if that state is absent.
 * @type {number}
 */
var PARENT_PAGE = 20;

/**
 * Mark the space-settings form that owns `el` dirty so the sticky savebar
 * appears — used by the Discussion picker, which mutates a hidden field the
 * form's input/change listeners don't otherwise see.
 *
 * @param {Element} el Any element inside the settings form.
 */
function markSettingsDirty( el ) {
	var form = el && el.closest ? el.closest( 'form' ) : null;
	if ( ! form ) { return; }
	bnSavebarDirtyForm = form;
	storeInstance.state.savebarPhase = 'dirty';
}

/**
 * Hide + empty a Discussion picker's results listbox.
 *
 * @param {Element} picker The [data-bn-discussion-picker] wrapper.
 */
function closeDiscussionResults( picker ) {
	var list  = picker && picker.querySelector( '[data-bn-discussion-results]' );
	var input = picker && picker.querySelector( '[data-bn-discussion-search]' );
	if ( list ) { list.innerHTML = ''; list.setAttribute( 'hidden', '' ); }
	if ( input ) { input.setAttribute( 'aria-expanded', 'false' ); }
}

/**
 * Fetch + render discussion search results into a picker's listbox. Each result
 * links its jt_spaces id + title; clicking one fills the search box, sets the
 * hidden bn_discussion_link_id and marks the form dirty. The endpoint scopes
 * results by role server-side, so this never returns another owner's private
 * discussions to a space owner.
 *
 * @param {Element} picker The [data-bn-discussion-picker] wrapper.
 * @param {string}  q      Title query.
 */
async function renderDiscussionResults( picker, q ) {
	var list    = picker.querySelector( '[data-bn-discussion-results]' );
	var spaceId = picker.getAttribute( 'data-space-id' );
	if ( ! list || ! spaceId ) { return; }

	var seq = ++discussionSearchSeq;
	var res = await restFetch(
		'/spaces/' + spaceId + '/discussion-search?q=' + encodeURIComponent( q ),
		{ method: 'GET', nonce: resolveNonce(), toastOnError: false }
	);
	if ( seq !== discussionSearchSeq ) { return; }

	// A failed request (network / REST error) is NOT the same as "no matches".
	// restFetch runs with toastOnError:false, so surface a manual danger toast
	// here instead of falling through to an empty list — otherwise the picker just
	// closes with no feedback and reads as "no discussions found" on a real error.
	if ( ! res.ok ) {
		toastRestError( res, t( 'discussionSearchFailed', 'Could not search discussions. Check your connection and try again.' ) );
		closeDiscussionResults( picker );
		return;
	}

	var results = ( res.data && res.data.results ) || [];

	list.innerHTML = '';
	var input = picker.querySelector( '[data-bn-discussion-search]' );
	if ( ! results.length ) {
		// Say so. The list used to just stay shut, so an owner could not tell "you
		// have no discussion to link" from "the search did not run".
		var none = document.createElement( 'li' );
		none.className = 'bn-space-settings__discussion-empty';
		none.setAttribute( 'role', 'option' );
		none.setAttribute( 'aria-disabled', 'true' );
		none.textContent = t( 'discussionNoMatch', 'No discussions found. Leave this empty to create a new one.' );
		list.appendChild( none );
		list.removeAttribute( 'hidden' );
		if ( input ) { input.setAttribute( 'aria-expanded', 'true' ); }
		return;
	}

	results.forEach( function ( row ) {
		var li = document.createElement( 'li' );
		li.className = 'bn-space-settings__discussion-result';
		li.setAttribute( 'role', 'option' );
		li.setAttribute( 'tabindex', '0' );
		li.setAttribute( 'data-id', String( row.id ) );
		li.textContent = row.title;
		li.addEventListener( 'click', function () { pickDiscussion( picker, row ); } );
		li.addEventListener( 'keydown', function ( ev ) {
			if ( 'Enter' === ev.key || ' ' === ev.key ) { ev.preventDefault(); pickDiscussion( picker, row ); }
		} );
		list.appendChild( li );
	} );

	list.removeAttribute( 'hidden' );
	if ( input ) { input.setAttribute( 'aria-expanded', 'true' ); }
}

// The open list closes on Escape (focus back in the box) and on a click outside
// the picker, like every other listbox on the site. It stayed open over the rest
// of the tab until a result was picked.
document.addEventListener( 'keydown', function ( event ) {
	if ( 'Escape' !== event.key || ! event.target || ! event.target.closest ) { return; }
	var picker = event.target.closest( '[data-bn-discussion-picker]' );
	var list   = picker && picker.querySelector( '[data-bn-discussion-results]' );
	if ( ! list || list.hidden ) { return; }
	event.preventDefault();
	discussionSearchSeq++;
	clearTimeout( discussionSearchTimer );
	closeDiscussionResults( picker );
	var input = picker.querySelector( '[data-bn-discussion-search]' );
	if ( input ) { input.focus(); }
} );
document.addEventListener( 'click', function ( event ) {
	document.querySelectorAll( '[data-bn-discussion-picker]' ).forEach( function ( picker ) {
		if ( picker.contains( event.target ) ) { return; }
		var list = picker.querySelector( '[data-bn-discussion-results]' );
		if ( list && ! list.hidden ) {
			discussionSearchSeq++;
			closeDiscussionResults( picker );
		}
	} );
} );

/**
 * Commit a chosen discussion to a picker: fill the search box, set the hidden
 * link id, reveal the clear button, close the list and mark the form dirty.
 *
 * @param {Element} picker The [data-bn-discussion-picker] wrapper.
 * @param {{id:number,title:string}} row Chosen discussion.
 */
function pickDiscussion( picker, row ) {
	var input  = picker.querySelector( '[data-bn-discussion-search]' );
	var hidden = picker.querySelector( '[data-bn-discussion-link-id]' );
	var clear  = picker.querySelector( '[data-bn-discussion-clear]' );
	if ( input ) { input.value = row.title; }
	if ( hidden ) { hidden.value = String( row.id ); }
	if ( clear ) { clear.removeAttribute( 'hidden' ); }
	// Picking a discussion implies "enable this Space's discussion" — flip the
	// toggle on so the owner does not have to toggle separately after choosing.
	setDiscussionEnabled( picker, true );
	closeDiscussionResults( picker );
	markSettingsDirty( input || picker );
}

/**
 * Set the Discussion enable toggle that pairs with a picker.
 *
 * @param {Element} picker  The [data-bn-discussion-picker] wrapper.
 * @param {boolean} enabled Desired checked state.
 */
function setDiscussionEnabled( picker, enabled ) {
	// The toggle row closes before the picker, so look in the settings panel.
	var panel  = picker && picker.closest( 'form' );
	var toggle = panel && panel.querySelector( 'input[name="bn_discussion_enabled"]' );
	if ( toggle ) { toggle.checked = !! enabled; }
}

/**
 * Search-as-you-type for the "move under parent" picker. Fetches bounded,
 * permission-scoped candidate parents from the server and rebuilds the select's
 * dynamic options, keeping the pinned ones (Top level + the current parent) so a
 * save can never silently detach. Server-side LIMIT keeps this fast at 20k+
 * spaces — the picker never loads every root space.
 *
 * @param {Element} picker The [data-bn-parent-picker] wrapper.
 * @param {string}  q      Name query.
 */
async function renderParentResults( picker, q ) {
	var select  = picker.querySelector( '[data-bn-parent-select]' );
	var spaceId = picker.getAttribute( 'data-space-id' );
	if ( ! select || ! spaceId ) { return; }

	var res = await restFetch(
		'/spaces/' + spaceId + '/eligible-parents?q=' + encodeURIComponent( q ),
		{ method: 'GET', nonce: resolveNonce(), toastOnError: false }
	);
	if ( ! res.ok ) {
		toastRestError( res, t( 'parentSearchFailed', 'Could not search spaces. Check your connection and try again.' ) );
		return;
	}

	var items    = ( res.data && res.data.items ) || [];
	var selected = select.value;

	// Drop the previous result options; keep the pinned Top-level + current parent.
	Array.prototype.slice.call( select.options ).forEach( function ( opt ) {
		if ( 'true' !== opt.getAttribute( 'data-pinned' ) ) { select.removeChild( opt ); }
	} );

	items.forEach( function ( row ) {
		if ( select.querySelector( 'option[value="' + row.id + '"]' ) ) { return; }
		var opt = document.createElement( 'option' );
		opt.value = String( row.id );
		opt.textContent = row.name;
		select.appendChild( opt );
	} );

	// Preserve the current selection when it survived the rebuild.
	if ( select.querySelector( 'option[value="' + selected + '"]' ) ) { select.value = selected; }

	// Empty / partial-page affordance. Without it, a search that matches nothing
	// and a search that matched more than one page both just show a short list,
	// and the owner cannot tell "no such space" from "keep typing" — the exact
	// ambiguity the RFT verdict flagged. The server returns up to PARENT_PAGE
	// eligible candidates (cap now filtered in SQL, so a full page really means
	// more exist), so length is a reliable signal.
	var status = picker.querySelector( '[data-bn-parent-status]' );
	if ( status ) {
		var qShown = q.trim();
		if ( 0 === items.length && '' !== qShown ) {
			status.textContent = t( 'parentNoMatch', 'No top-level spaces you manage match that name.' );
			status.hidden = false;
		} else if ( items.length >= PARENT_PAGE ) {
			status.textContent = t( 'parentMoreExist', 'Showing the first matches: keep typing to narrow the list.' );
			status.hidden = false;
		} else {
			status.textContent = '';
			status.hidden = true;
		}
	}
}

/**
 * Resolve nonce. Tries the Interactivity API context first (works when
 * called inside a directive callback), then reads the data-wp-context
 * attribute from the root interactive element (works from plain DOM
 * event listeners where getContext() has no active element scope), then
 * falls back to the global wpApiSettings nonce.
 */
function resolveNonce() {
	try {
		var ctx = getContext();
		if ( ctx && ctx.restNonce ) { return ctx.restNonce; }
	} catch ( _e ) {}
	try {
		var root = document.querySelector( '[data-wp-interactive="buddynext/spaces"]' );
		if ( root && root.dataset.wpContext ) {
			var rootCtx = JSON.parse( root.dataset.wpContext );
			if ( rootCtx && rootCtx.restNonce ) { return rootCtx.restNonce; }
		}
	} catch ( _e ) {}
	return ( window.wpApiSettings && window.wpApiSettings.nonce ) || '';
}

/**
 * Walk up the DOM from `el` and return the first element that has a
 * `data-space-id` attribute.  The home template puts it on the wrapper
 * div; the directory template puts it directly on the button.
 *
 * @param {Element|null} el Starting element.
 * @return {string} The space ID string, or '' if not found.
 */
/**
 * Width / height of the Space hero cover that holds `el`, so the framing window
 * has the cover's real shape on this screen; 0 lets the window pick its default.
 *
 * @param {Element|null} el An element inside the hero cover.
 * @return {number}
 */
function spaceHeroAspect( el ) {
	var cover = el && el.closest( '.bn-sh-hero__cover' );
	var box   = cover ? cover.getBoundingClientRect() : null;
	return box && box.height > 0 ? box.width / box.height : 0;
}

function resolveSpaceId( el ) {
	var node = el;
	while ( node && node !== document.body ) {
		if ( node.dataset && node.dataset.spaceId ) {
			return node.dataset.spaceId;
		}
		node = node.parentElement;
	}
	return '';
}

/**
 * Walk up from `el` to find the nearest element with `data-post-id`.
 *
 * @param {Element|null} el Starting element.
 * @return {string} The post ID string, or '' if not found.
 */
function resolvePostId( el ) {
	var node = el;
	while ( node && node !== document.body ) {
		if ( node.dataset && node.dataset.postId ) {
			return node.dataset.postId;
		}
		node = node.parentElement;
	}
	return '';
}

/**
 * Swap the visual state of a membership button after a successful API
 * call, so the UI reflects the new state without a page reload. Drives
 * the v2 attribute API (`.bn-btn[data-variant]`) and falls back to the
 * legacy class set when the button hasn't been swept yet.
 *
 * @param {Element} btn      The button that was clicked.
 * @param {string}  newState One of 'joined' | 'pending' | 'join' | 'request'.
 */
function swapButtonState( btn, newState ) {
	if ( ! btn ) { return; }

	var variantMap = {
		joined:  'secondary',
		pending: 'secondary',
		join:    'primary',
		request: 'secondary',
	};
	var labelMap = {
		joined:  t( 'labelJoined', 'Joined' ),
		pending: t( 'labelRequested', 'Requested' ),
		join:    t( 'labelJoin', 'Join' ),
		request: t( 'labelRequestToJoin', 'Request to join' ),
	};
	var actionMap = {
		joined:  'leaveSpace',
		pending: 'cancelJoinRequest',
		join:    'joinSpace',
		request: 'requestJoin',
	};
	var legacyClassMap = {
		joined:  'bn-btn-joined',
		pending: 'bn-btn-pending',
		join:    'bn-btn-join',
		request: 'bn-btn-request',
	};

	// v2 path — drive data-variant on .bn-btn.
	if ( btn.classList.contains( 'bn-btn' ) ) {
		btn.setAttribute( 'data-variant', variantMap[ newState ] );
	} else {
		// Legacy path — swap class set.
		Object.values( legacyClassMap ).forEach( function ( cls ) { btn.classList.remove( cls ); } );
		btn.classList.add( legacyClassMap[ newState ] );
	}

	// Update visible label. The SSR "Joined" button leads with a check icon;
	// the other states are text-only. Rebuild that icon on swap (instead of
	// clobbering it with a text-only textContent) so a client-side join doesn't
	// leave the button visually half-rendered until the next reload.
	var newLabel = labelMap[ newState ];
	// An event teaser's button keeps its size across Join / Requested / Joined, so it never gets the icon.
	var iconCheck = 'joined' === newState && ! btn.closest( '.bn-event-teaser__join' ) ? t( 'iconCheck', '' ) : '';
	if ( iconCheck ) {
		btn.textContent = '';
		var iconTpl = document.createElement( 'template' );
		iconTpl.innerHTML = iconCheck.trim();
		if ( iconTpl.content.firstChild ) {
			btn.appendChild( iconTpl.content.firstChild );
			btn.appendChild( document.createTextNode( ' ' + newLabel ) );
		} else {
			btn.textContent = newLabel;
		}
	} else {
		btn.textContent = newLabel;
	}

	btn.setAttribute( 'data-wp-on--click', 'actions.' + actionMap[ newState ] );
	btn.dataset.currentState = newState;
	btn.disabled             = false;
}

/**
 * Detect a gated-space join denial in a REST error body.
 *
 * Free returns `code: 'cannot_join_space'` for gate denials. Pro enriches the
 * error data with a `paywall` object carrying CTA + tier metadata + rendered
 * HTML. Either signal is sufficient to treat the response as a paywall denial.
 *
 * @param {Object} data Parsed JSON error body.
 * @return {boolean} True when this is a gated-space denial.
 */
function isGatedDenial( data ) {
	if ( ! data || typeof data !== 'object' ) { return false; }
	if ( data.code === 'cannot_join_space' ) { return true; }
	if ( data.data && data.data.paywall ) { return true; }
	return false;
}

/**
 * Surface the paywall for a gated-space denial.
 *
 * Prefers the server-rendered HTML in `data.data.paywall.html` (single source
 * of truth with the SSR template). Injects it into the space hero, replacing
 * the join action cluster, and wires the checkout button if present. Falls back
 * to a minimal CTA built from the paywall metadata when no HTML was returned
 * (e.g. an older Pro build). When there is no paywall payload at all, surfaces a
 * neutral members-only notice so the click is never a silent dead end.
 *
 * @param {Element|null} btn     The join/request button that was clicked.
 * @param {string}       spaceId The space ID.
 * @param {Object}       data    Parsed JSON error body.
 */
function surfacePaywall( btn, spaceId, data ) {
	var paywall = ( data && data.data && data.data.paywall ) ? data.data.paywall : null;

	// Mount point: the hero action cluster the button lives in, else the hero.
	var mount = null;
	if ( btn ) {
		mount = btn.closest( '.bn-sh-hero__actions' ) || btn.closest( '.bn-sh-hero' ) || btn.parentElement;
	}
	if ( ! mount ) {
		mount = document.querySelector( '.bn-sh-hero' ) || document.body;
	}

	// If a paywall is already on the page (SSR), just reveal/scroll to it.
	var existing = document.querySelector( '.bn-paywall' );
	if ( existing ) {
		if ( btn ) { btn.disabled = true; btn.setAttribute( 'hidden', '' ); }
		existing.scrollIntoView( { behavior: 'smooth', block: 'center' } );
		return;
	}

	if ( paywall && typeof paywall.html === 'string' && paywall.html.trim() ) {
		// Trusted, server-rendered HTML: built entirely in the Free
		// spaces/paywall.php template with esc_html/esc_url/esc_attr and
		// returned by our own REST endpoint — not user-controlled input. Parse
		// via <template> and append.
		var tpl = document.createElement( 'template' );
		tpl.innerHTML = paywall.html.trim();
		var node = tpl.content.firstElementChild;
		if ( node ) {
			if ( btn ) { btn.setAttribute( 'hidden', '' ); }
			mount.appendChild( node );
			node.scrollIntoView( { behavior: 'smooth', block: 'center' } );
			return;
		}
	}

	// Fallback: build a minimal paywall from metadata using safe DOM APIs.
	var wrap = document.createElement( 'div' );
	wrap.className = 'bn-paywall';
	wrap.dataset.spaceId = String( spaceId );

	var body = document.createElement( 'div' );
	body.className = 'bn-paywall__body';

	var h = document.createElement( 'h2' );
	h.className = 'bn-paywall__heading';
	h.textContent = ( paywall && paywall.heading ) ? paywall.heading : t( 'paywallMembersOnly', 'This space is available to members only.' );
	body.appendChild( h );

	if ( paywall && paywall.description ) {
		var p = document.createElement( 'p' );
		p.className = 'bn-paywall__description';
		p.textContent = paywall.description;
		body.appendChild( p );
	}

	var label = ( paywall && paywall.cta_label ) ? paywall.cta_label : t( 'seePlans', 'See plans' );

	if ( paywall && paywall.cta_url ) {
		var a = document.createElement( 'a' );
		a.className = 'bn-btn bn-paywall__cta';
		a.setAttribute( 'data-variant', 'primary' );
		a.href = paywall.cta_url;
		a.textContent = label;
		body.appendChild( a );
	} else {
		var note = document.createElement( 'p' );
		note.className = 'bn-paywall__unconfigured';
		note.textContent = t( 'paywallNotConfigured', 'Membership purchase is not configured yet. Please check back soon.' );
		body.appendChild( note );
	}

	wrap.appendChild( body );
	if ( btn ) { btn.setAttribute( 'hidden', '' ); }
	mount.appendChild( wrap );
	wrap.scrollIntoView( { behavior: 'smooth', block: 'center' } );
}

/**
 * Approve or decline a pending join request from the space moderation queue.
 *
 * Shared body for the `approveJoinRequest` / `declineJoinRequest` store actions.
 * Reads `data-user-id` and `data-space-id` off the clicked button (the moderation
 * template puts both on each Approve/Decline button), POSTs to the spec-conformant
 * member route, and on success removes the request row and decrements the pending
 * counters (see syncPendingCounters). Degrades gracefully: any missing element is simply skipped,
 * and a network/permission failure re-enables the row's buttons and surfaces a
 * toast when one is available — never a silent dead end, never a fatal.
 *
 * @param {Event}  event  Click event from the Approve/Decline button.
 * @param {string} action Either 'approve' or 'decline'.
 * @return {Promise<void>} Resolves once the request settles.
 */
async function moderateJoinRequest( event, action ) {
	var btn = event && event.target && event.target.closest( 'button' );
	if ( ! btn ) { return; }

	var spaceId = btn.getAttribute( 'data-space-id' );
	var userId  = btn.getAttribute( 'data-user-id' );
	if ( ! spaceId || ! userId ) { return; }

	var row     = btn.closest( '.bn-space-mod__pending-row' );
	var rowBtns = row ? row.querySelectorAll( 'button' ) : [ btn ];

	// Lock the whole row while the request is in flight.
	for ( var i = 0; i < rowBtns.length; i++ ) { rowBtns[ i ].disabled = true; }
	if ( row ) { row.style.opacity = '0.5'; }

	try {
		var res = await restFetch(
			'/spaces/' + spaceId + '/members/' + userId + '/' + action,
			{
				method:  'POST',
				nonce:   resolveNonce(),
				toastOnError: false,
			}
		);
		var data = res.data || {};

		var ok = res.ok && ( ( 'approve' === action ) ? data.approved : data.declined );

		// Another moderator already handled it: the row is stale, every retry would
		// fail the same way. Take it off the list and say so.
		if ( 404 === res.status || 409 === res.status ) {
			if ( row && row.parentNode ) { row.parentNode.removeChild( row ); }
			syncPendingCounters();
			toastRestError( res );
			if ( ! document.querySelector( '.bn-space-mod__pending-row' ) ) { window.location.reload(); }
			return;
		}

		if ( ok ) {
			// Remove the request row, then sync the counters to the live count.
			if ( row && row.parentNode ) { row.parentNode.removeChild( row ); }

			syncPendingCounters();

			var decided = ( 'approve' === action )
				? t( 'requestApproved', 'Request approved.' )
				: t( 'requestDeclined', 'Request declined.' );

			// This page is done: the reload brings the next requests, or the empty state.
			if ( ! document.querySelector( '.bn-space-mod__pending-row' ) ) {
				bnReloadWithToast( decided, 'success' );
				return;
			}

			if ( window.bnToast ) {
				window.bnToast( decided, 'success' );
			}
			return;
		}

		// Failure: unlock the row and surface a reason.
		if ( row ) { row.style.opacity = '1'; }
		for ( var j = 0; j < rowBtns.length; j++ ) { rowBtns[ j ].disabled = false; }
		if ( window.bnToast ) {
			toastRestError( res, ( 'approve' === action )
				? t( 'couldNotApproveRequest', 'Could not approve the request.' )
				: t( 'couldNotDeclineRequest', 'Could not decline the request.' ) );
		}
	} catch ( _e ) {
		if ( row ) { row.style.opacity = '1'; }
		for ( var k = 0; k < rowBtns.length; k++ ) { rowBtns[ k ].disabled = false; }
		if ( window.bnToast ) { window.bnToast( t( 'networkError', 'Network error. Try again.' ), 'danger' ); }
	}
}

/**
 * Count one decided request off every pending counter: the sub-nav badge, the
 * stat tile, the "N awaiting approval" badge and the Moderation tab total.
 *
 * Decrements the server's COUNT rather than reading the rows on screen, which are
 * one page of the total. A sub-nav badge at zero is removed, matching the server.
 *
 * @return {void}
 */
function syncPendingCounters() {
	document.querySelectorAll( '[data-bn-pending-count]' ).forEach( function ( el ) {
		var left = Math.max( 0, ( parseInt( el.getAttribute( 'data-bn-pending-count' ), 10 ) || 0 ) - 1 );
		el.setAttribute( 'data-bn-pending-count', String( left ) );
		if ( el.hasAttribute( 'data-bn-pending-label' ) ) {
			el.textContent = t( 'pendingAwaiting', '%s awaiting approval' ).replace( '%s', left.toLocaleString() );
		} else if ( 0 === left && el.classList.contains( 'bn-subnav__count' ) ) {
			el.remove();
		} else {
			el.textContent = String( left );
		}
	} );
}

/* Route a membership click to the action that matches the button's LIVE state.
 *
 * The membership button is re-stated client-side by swapButtonState(), which
 * rewrites data-wp-on--click imperatively. The WP Interactivity API binds the
 * directive at hydration and does not re-bind an out-of-band attribute change,
 * so a button swapped from "Join" to "Joined" still invokes the hydration-time
 * action (joinSpace) on the next click. Each of the four membership actions
 * therefore routes by the button's current data-current-state first: whichever
 * action the stale binding fires, the correct one runs. Returns true when the
 * click was delegated (caller must stop). */
var MEMBERSHIP_ACTION_FOR_STATE = {
	join:    'joinSpace',
	request: 'requestJoin',
	joined:  'leaveSpace',
	pending: 'cancelJoinRequest',
};
function routeMembership( event, ownState ) {
	var btn   = event && event.target && event.target.closest( 'button' );
	var state = btn ? ( btn.dataset.currentState || '' ) : '';
	if ( ! state || state === ownState ) { return false; }
	var fn = MEMBERSHIP_ACTION_FOR_STATE[ state ] && storeInstance.actions[ MEMBERSHIP_ACTION_FOR_STATE[ state ] ];
	if ( fn ) { fn( event ); return true; }
	return false;
}

/* ── Membership DOM read-back helpers ──────────────────────────────────
 *
 * Every space card — the SSR directory card (templates/parts/space-directory-card.php),
 * the block card (templates/blocks/space-card.php), and buildSpaceCard() below —
 * uses the `bn-sd-card` namespace. The membership actions used to read back
 * `.bn-space-card*` selectors, which exist nowhere in the markup, so every lookup
 * returned null: the member count never moved and leaving a private space always
 * showed "Join" instead of "Request to join". */

/**
 * The space card that owns a membership button.
 *
 * Note the button itself carries data-space-id, so `closest('[data-space-id]')`
 * would return the BUTTON, not its card.
 *
 * @param {Element|null} btn Membership button.
 * @return {Element|null} The directory or featured-row card, or null outside a card (e.g. the space hero).
 */
function spaceCardFor( btn ) {
	return btn ? btn.closest( '.bn-sd-card, .bn-sd-featured-strip__card' ) : null;
}

/**
 * Whether joining this space needs approval (request/invite) rather than a direct join.
 *
 * Preferred signal is an explicit data-join-method on the card. Otherwise it is
 * read from the privacy badge's tone, which SpaceTypeRegistry assigns per type:
 * open -> 'success' (the ONLY direct-join built-in), private -> 'warn',
 * secret -> 'danger', custom types -> 'info' by default. So only 'success' means
 * a plain "Join"; every other tone means "Request to join".
 *
 * The badge is found by walking up from the button to the nearest ancestor whose
 * subtree contains one — that is the card on a directory/block card and the hero
 * root on a space page, and it can never match a sibling card's badge.
 *
 * @param {Element|null} btn Membership button.
 * @return {boolean} True when the space requires a join request.
 */
function spaceNeedsRequest( btn ) {
	var card = spaceCardFor( btn );
	if ( card && card.dataset.joinMethod ) {
		return 'direct' !== card.dataset.joinMethod;
	}

	var node  = btn;
	var badge = null;
	while ( node && node !== document.body && ! badge ) {
		badge = node.querySelector ? node.querySelector( '.bn-badge[data-tone]' ) : null;
		node  = node.parentElement;
	}
	if ( ! badge ) { return false; }

	var tone = badge.getAttribute( 'data-tone' );
	if ( tone ) { return 'success' !== tone; }

	// Legacy markup with no tone: fall back to the label text.
	return badge.textContent.toLowerCase().indexOf( 'open' ) === -1;
}

/**
 * Nudge a card's member-count stat by `delta` without a reload.
 *
 * The first .bn-sd-card__stat span is the member count. No-ops when the button is
 * not inside a card (the space hero renders its counts elsewhere).
 *
 * @param {Element|null} card  The .bn-sd-card element.
 * @param {number}       delta +1 on join, -1 on leave.
 * @return {void}
 */
function bumpMemberCount( card, delta ) {
	var countEl = card ? card.querySelector( '.bn-sd-card__stats span, .bn-sd-featured-strip__count' ) : null;
	if ( ! countEl ) { return; }

	// Digits only: the server groups thousands the site's way ("1,234", "1.234").
	var curr = parseInt( countEl.textContent.replace( /\D/g, '' ), 10 );
	if ( isNaN( curr ) ) { return; }

	countEl.textContent = membersText( Math.max( 0, curr + delta ) );
}

/**
 * "1 member" / "12 members". Both forms come from PHP, so the words are the translator's.
 *
 * @param {number} count Members.
 * @return {string}
 */
function membersText( count ) {
	return 1 === count
		? t( 'membersCountSingular', '1 member' )
		: fmt( t( 'membersCount', '%d members' ), count.toLocaleString() );
}

/**
 * Re-render the current space page after joining it.
 *
 * The hero's Join button is client-side (swapButtonState), but the feed panel's
 * composer gate is pure server-rendered PHP — templates/parts/space-feed-panel.php
 * branches on $is_member with no Interactivity binding at all. So joining flipped
 * the header to "Joined" while the panel below kept showing "Join the conversation"
 * and a second Join button. The member WAS joined — member count, Members tab and
 * post visibility were all correct — but they could not post until they reloaded.
 *
 * Two approaches were tried and rejected before this one:
 *
 *   - Duplicating the composer into the DOM for non-members and toggling it.
 *     That puts a composer on screen for people who may not post, and splits
 *     "can this member post" across two sources again — the exact shape of the
 *     bug being fixed.
 *   - Re-running the server render through @wordpress/interactivity-router.
 *     Verified in the browser: actions.navigate() resolves without error but
 *     does NOT swap this region, for the current URL or a cache-busted one. The
 *     space route is not served by the router region, so there is nothing for it
 *     to replace.
 *
 * So: reload. It is what the member is doing by hand today, it is guaranteed to
 * be correct because the server stays the only source of truth, and it happens
 * once, immediately after an explicit action whose whole point is to change what
 * this page offers.
 *
 * No-op anywhere the gate is not on screen — the spaces directory, a card in a
 * list — so joining from those surfaces still just swaps the button, no reload.
 *
 * @return {void}
 */
function refreshSpacePageAfterJoin( message ) {
	// Only when the composer gate is actually on this page. Elsewhere (a space
	// card in a list) the confirmation is shown in place.
	if ( ! document.querySelector( '.bn-sh-guest-cta' ) ) {
		if ( message && window.bnToast ) { window.bnToast( message, 'success' ); }
		return;
	}

	// Let the "Joined" button state paint first, so the reload reads as a page
	// catching up rather than a click that did nothing. The confirmation, which
	// says what the member will now hear from the space, survives the reload.
	window.setTimeout( function () {
		if ( message ) {
			bnReloadWithToast( message, 'success' );
			return;
		}
		window.location.reload();
	}, 350 );
}

/* ── Store ─────────────────────────────────────────────────────────── */

/**
 * Create/reset (POST) or revoke (DELETE) a space's invite link, then reload so
 * the settings tab re-renders the new state. Shared by all three actions.
 *
 * @param {string}      spaceId Space ID.
 * @param {Object|null} body    { expires, max_uses } to create/reset; null to revoke.
 * @param {HTMLElement} trigger The clicked element (its button is disabled while busy).
 * @return {Promise<void>}
 */
async function saveInviteLink( spaceId, body, trigger ) {
	if ( ! spaceId ) { return; }
	var btn = trigger && trigger.closest ? trigger.closest( 'button' ) : null;
	if ( btn ) { btn.disabled = true; }
	try {
		var opts = { method: body ? 'POST' : 'DELETE', nonce: resolveNonce(), toastOnError: false };
		if ( body ) { opts.body = body; }
		var res = await restFetch( '/spaces/' + spaceId + '/invite-link', opts );
		if ( res.ok && res.data && ( body ? res.data.invite_link : null === res.data.invite_link ) ) {
			bnReloadWithToast( body ? t( 'inviteSaved', 'Invite link ready.' ) : t( 'inviteRevoked', 'Invite link turned off.' ), 'success' );
			return;
		}
		if ( btn ) { btn.disabled = false; }
		if ( window.bnToast ) { window.bnToast( ( res.data && res.data.message ) || t( 'inviteSaveFailed', 'Could not save the invite link.' ), 'danger' ); }
	} catch ( _e ) {
		if ( btn ) { btn.disabled = false; }
		if ( window.bnToast ) { window.bnToast( t( 'networkError', 'Network error. Try again.' ), 'danger' ); }
	}
}

var storeInstance = store( 'buddynext/spaces', {

	/* ── Reactive UI state (single source) ─────────────────────────────────
	 *
	 * Drives the Space Settings sticky savebar and the danger-zone modals via
	 * data-wp-bind--hidden — replacing the old imperative showState() dataset/
	 * .hidden paint loop and the openSpaceModal()/.hidden modal toggles. The
	 * settings page is a single global instance, so these live on global store
	 * state (not per-element context); getters derive the per-phase booleans
	 * because directives can't evaluate === inline (only one leading !).
	 *
	 * savebarPhase: 'idle' | 'dirty' | 'saving' | 'saved'
	 * ─────────────────────────────────────────────────────────────────────── */
	state: {
		savebarPhase:  'idle',
		// True once the page has a settings form: the bar (with Save) then stays
		// visible, as on Edit Profile, instead of appearing only after an edit.
		savebarHasForm: false,
		modalTransferOpen: false,
		modalArchiveOpen:  false,

		// Savebar: the bar is hidden only in the idle phase; each status pill is
		// hidden unless its phase is the active one.
		/** @deprecated 1.3.1, removal planned 1.5.0. Bind hidden to !state.savebarHasForm. */
		get savebarHidden() { return ! storeInstance.state.savebarHasForm; },
		get savebarDirtyHidden() { return 'dirty' !== storeInstance.state.savebarPhase; },
		/** @deprecated 1.3.1, removal planned 1.5.0. Bind hidden to !state.savebarSaving and !state.savebarSaved. */
		get savebarSavingHidden() { return 'saving' !== storeInstance.state.savebarPhase; },
		get savebarSavedHidden() { return 'saved' !== storeInstance.state.savebarPhase; },
		// Show-getters: settings.php negates them once so a missing store keeps the bar hidden.
		get savebarSaving() { return 'saving' === storeInstance.state.savebarPhase; },
		get savebarSaved() { return 'saved' === storeInstance.state.savebarPhase; },

		// Danger-zone modals: hidden is the negation of the open flag.
		/** @deprecated 1.3.1, removal planned 1.5.0. Bind hidden to !state.modalTransferOpen and !state.modalArchiveOpen. */
		get modalTransferHidden() { return ! storeInstance.state.modalTransferOpen; },
		get modalArchiveHidden() { return ! storeInstance.state.modalArchiveOpen; },
	},

	actions: {

		/**
		 * Join an open (public) space immediately.
		 * Updates the button to "Joined" and increments the member count
		 * shown in the card's stat line without reloading.
		 */
		joinSpace: async function ( event ) {
			if ( routeMembership( event, 'join' ) ) { return; }
			var btn     = event && event.target && event.target.closest( 'button' );
			var spaceId = resolveSpaceId( btn );
			if ( ! spaceId ) { return; }

			var origText  = btn ? btn.textContent : '';
			if ( btn ) { btn.disabled = true; btn.textContent = '\u2026'; }

			try {
				// Carry a shareable invite token (from ?invite= on the space URL) so
				// the server takes the direct-join path (skips approval / invite-only)
				// for a valid link. Absent on a normal join.
				var inviteToken = '';
				try { inviteToken = new URLSearchParams( window.location.search ).get( 'invite' ) || ''; } catch ( _e ) { inviteToken = ''; }
				var joinOpts = { method: 'POST', nonce: resolveNonce(), toastOnError: false };
				if ( inviteToken ) { joinOpts.body = { invite: inviteToken }; }

				var res  = await restFetch( '/spaces/' + spaceId + '/join', joinOpts );
				var data = res.data || {};

				if ( res.ok && data.joined ) {
					swapButtonState( btn, 'joined' );
					// Update the member count in the same card (no-op off-card).
					bumpMemberCount( spaceCardFor( btn ), 1 );
					// ...and re-render the space page, if that is where we are.
					refreshSpacePageAfterJoin( data.message || '' );
				} else if ( res.ok && ( data.requested || data.pending ) ) {
					// Open space with "require approval to join": the server accepted
					// the join REQUEST and returns 200 {requested:true} (not joined).
					// Reflect a pending state instead of falsely erroring.
					swapButtonState( btn, 'pending' );
					if ( window.bnToast ) {
						window.bnToast( ( data && data.message ) || t( 'joinRequested', 'Request sent: you’ll be notified when it’s approved.' ), 'success' );
					}
				} else if ( isGatedDenial( data ) ) {
					surfacePaywall( btn, spaceId, data );
				} else if ( btn ) {
					btn.textContent = origText;
					btn.disabled    = false;
					if ( window.bnToast ) {
						window.bnToast( ( data && data.message ) || t( 'couldNotJoin', 'Could not join this space.' ), 'danger' );
					}
				}
			} catch ( _e ) {
				if ( btn ) { btn.textContent = origText; btn.disabled = false; }
				if ( window.bnToast ) { window.bnToast( t( 'networkError', 'Network error. Try again.' ), 'danger' ); }
			}
		},

		/**
		 * Create the space's shareable invite link from the create-form selects,
		 * then reload the tab so the new link renders.
		 */
		createInviteLink: async function ( event ) {
			var root = event && event.target && event.target.closest( '[data-bn-invite-panel]' );
			if ( ! root ) { return; }
			var spaceId = root.getAttribute( 'data-space-id' );
			var expSel  = root.querySelector( '[data-bn-invite-expires]' );
			var maxSel  = root.querySelector( '[data-bn-invite-max]' );
			var expires = expSel ? expSel.value : '7d';
			var maxUses = parseInt( maxSel ? maxSel.value : '0', 10 ) || 0;
			await saveInviteLink( spaceId, { expires: expires, max_uses: maxUses }, event.target );
		},

		/**
		 * Reset (regenerate) the link with the same settings, after a confirm.
		 * The old link stops working the moment the new one is stored.
		 */
		resetInviteLink: async function ( event ) {
			var root = event && event.target && event.target.closest( '[data-bn-invite-panel]' );
			if ( ! root ) { return; }
			if ( window.bnConfirm ) {
				var ok = await window.bnConfirm( {
					tone:         'danger',
					title:        t( 'inviteResetTitle', 'Reset the invite link?' ),
					body:         t( 'inviteResetBody', 'The current link stops working immediately and a new one is created.' ),
					confirmLabel: t( 'inviteResetConfirm', 'Reset link' ),
				} );
				if ( ! ok ) { return; }
			}
			var spaceId = root.getAttribute( 'data-space-id' );
			var expires = root.getAttribute( 'data-bn-invite-expires-current' ) || '7d';
			var maxUses = parseInt( root.getAttribute( 'data-bn-invite-max-current' ) || '0', 10 ) || 0;
			await saveInviteLink( spaceId, { expires: expires, max_uses: maxUses }, event.target );
		},

		/**
		 * Revoke the link after a confirm: the old URL stops working and no new
		 * link is issued; the panel returns to its create form.
		 */
		revokeInviteLink: async function ( event ) {
			var root = event && event.target && event.target.closest( '[data-bn-invite-panel]' );
			if ( ! root ) { return; }
			if ( window.bnConfirm ) {
				var ok = await window.bnConfirm( {
					tone:         'danger',
					title:        t( 'inviteRevokeTitle', 'Turn off the invite link?' ),
					body:         t( 'inviteRevokeBody', 'The current link stops working immediately and can’t be restored. People who already joined stay members.' ),
					confirmLabel: t( 'inviteRevokeConfirm', 'Turn off link' ),
				} );
				if ( ! ok ) { return; }
			}
			await saveInviteLink( root.getAttribute( 'data-space-id' ), null, event.target );
		},

		/**
		 * Add the members who signed up before auto-join was switched on (site admins).
		 * The first page is added now; the server queues the rest.
		 */
		applyAutoJoin: async function ( event ) {
			var btn = event && event.target && event.target.closest( '[data-bn-auto-join-apply]' );
			if ( ! btn ) { return; }
			if ( window.bnConfirm ) {
				var ok = await window.bnConfirm( {
					tone:         'default',
					title:        t( 'autoJoinApplyTitle', 'Add existing members to this space?' ),
					body:         t( 'autoJoinApplyBody', '' ),
					confirmLabel: t( 'autoJoinApplyConfirm', 'Add members' ),
				} );
				if ( ! ok ) { return; }
			}
			btn.disabled = true;
			try {
				var res = await restFetch( '/spaces/' + btn.getAttribute( 'data-space-id' ) + '/auto-join/apply', { method: 'POST', nonce: resolveNonce(), toastOnError: false } );
				if ( res.ok ) {
					var msg = res.data && res.data.running ? t( 'autoJoinApplyStarted', '' )
						: ( res.data && res.data.added > 0 ? t( 'autoJoinApplyDone', '' ) : t( 'autoJoinApplyNone', '' ) );
					bnReloadWithToast( msg, res.data && ( res.data.running || res.data.added > 0 ) ? 'success' : 'info' );
					return;
				}
				btn.disabled = false;
				if ( window.bnToast ) { window.bnToast( ( res.data && res.data.message ) || t( 'autoJoinApplyFailed', '' ), 'danger' ); }
			} catch ( _e ) {
				btn.disabled = false;
				if ( window.bnToast ) { window.bnToast( t( 'networkError', 'Network error. Try again.' ), 'danger' ); }
			}
		},

		/**
		 * Remove one link from the "Linked to" panel after a confirm. The space and
		 * its members stay; the tab reloads to show what is left.
		 */
		removeSpaceLink: async function ( event ) {
			var btn  = event && event.target && event.target.closest( '[data-bn-link-remove]' );
			var root = btn && btn.closest( '[data-bn-links-panel]' );
			if ( ! root ) { return; }
			if ( window.bnConfirm ) {
				var ok = await window.bnConfirm( {
					tone:         'danger',
					title:        t( 'linkRemoveTitle', 'Remove this link?' ),
					body:         t( 'linkRemoveBody', 'Members stay in the space. New people who get access to it will no longer be added, and nobody is removed when they lose it.' ),
					confirmLabel: t( 'linkRemoveConfirm', 'Remove link' ),
				} );
				if ( ! ok ) { return; }
			}
			btn.disabled = true;
			try {
				var q   = '?source=' + encodeURIComponent( btn.getAttribute( 'data-source' ) ) +
					'&type=' + encodeURIComponent( btn.getAttribute( 'data-type' ) ) +
					'&object=' + encodeURIComponent( btn.getAttribute( 'data-object' ) );
				var res = await restFetch( '/spaces/' + root.getAttribute( 'data-space-id' ) + '/links' + q, { method: 'DELETE', nonce: resolveNonce(), toastOnError: false } );
				if ( res.ok ) {
					bnReloadWithToast( t( 'linkRemoved', 'Link removed.' ), 'success' );
					return;
				}
				btn.disabled = false;
				if ( window.bnToast ) { window.bnToast( ( res.data && res.data.message ) || t( 'linkRemoveFailed', 'Could not remove the link.' ), 'danger' ); }
			} catch ( _e ) {
				btn.disabled = false;
				if ( window.bnToast ) { window.bnToast( t( 'networkError', 'Network error. Try again.' ), 'danger' ); }
			}
		},

		/**
		 * Select the whole invite URL when the read-only field is focused, so a
		 * keyboard/manual copy grabs the full link. Replaces an inline onfocus
		 * handler (CSP-friendly).
		 */
		selectInviteUrl: function ( event ) {
			var input = event && event.target;
			if ( input && typeof input.select === 'function' ) { input.select(); }
		},

		/**
		 * Copy the invite link URL to the clipboard with feedback.
		 */
		copyInviteLink: async function ( event ) {
			var root  = event && event.target && event.target.closest( '[data-bn-invite-panel]' );
			var input = root && root.querySelector( '[data-bn-invite-url]' );
			var url   = input ? input.value : '';
			if ( ! url ) { return; }
			try {
				if ( navigator.clipboard && navigator.clipboard.writeText ) {
					await navigator.clipboard.writeText( url );
				} else if ( input ) {
					input.select();
					document.execCommand( 'copy' );
				}
				if ( window.bnToast ) { window.bnToast( t( 'inviteCopied', 'Copied' ), 'success' ); }
			} catch ( _e ) {
				if ( window.bnToast ) { window.bnToast( t( 'inviteCopyFailed', 'Could not copy. Select the link and copy it manually.' ), 'danger' ); }
			}
		},

		/**
		 * Edit cover on the Space page: pick a picture, frame it in the reposition
		 * window, then upload it with that framing and reload to show it. Cancel in
		 * the window uploads nothing. Shown only to someone who may manage the Space.
		 */
		pickHeroCover: function ( event ) {
			var btn     = event.target.closest( 'button' );
			var spaceId = resolveSpaceId( btn );
			if ( ! btn || ! spaceId || 'true' === btn.getAttribute( 'aria-busy' ) ) { return; }
			var nonce  = resolveNonce();
			var picker = document.createElement( 'input' );
			picker.type   = 'file';
			picker.accept = 'image/jpeg,image/png,image/webp'; // Covers refuse GIF on the server.
			picker.hidden = true; // Attached to the page: Safari never fires change on a detached file input.
			picker.addEventListener( 'cancel', function () { picker.remove(); } );
			picker.addEventListener( 'change', function () {
				var file = picker.files && picker.files[ 0 ];
				picker.remove();
				if ( ! file ) { return; }
				openCoverReposModal( file, t, { aspect: spaceHeroAspect( btn ) } ).then( function ( focal ) {
					if ( ! focal ) { return; }
					var body = new FormData();
					body.append( 'image', file );
					body.append( 'focal_x', String( focal.x ) );
					body.append( 'focal_y', String( focal.y ) );
					body.append( 'focal_zoom', String( focal.zoom ) );
					btn.setAttribute( 'aria-busy', 'true' );
					restFetch( '/spaces/' + spaceId + '/cover', { method: 'POST', nonce: nonce, body: body, toastOnError: false } )
						.then( function ( res ) {
							if ( res.ok ) {
								bnReloadWithToast( t( 'coverUpdated', 'Cover updated' ), { tone: 'success' } );
								return;
							}
							btn.removeAttribute( 'aria-busy' );
							bnToast( ( res.data && res.data.message ) || t( 'couldNotUploadCover', 'Could not upload cover.' ), { tone: 'danger' } );
						} )
						.catch( function () {
							btn.removeAttribute( 'aria-busy' );
							bnToast( t( 'couldNotUploadCover', 'Could not upload cover.' ), { tone: 'danger' } );
						} );
				} );
			} );
			document.body.appendChild( picker );
			picker.click();
		},

		/**
		 * Reposition on the Space page: the same window as Space settings, opened on
		 * the cover and its saved framing. Apply saves at once through
		 * POST /spaces/{id}/cover/position; a failed save keeps the window open with
		 * the reason, Cancel changes nothing.
		 */
		repositionHeroCover: function ( event ) {
			var btn     = event.target.closest( 'button' );
			var spaceId = resolveSpaceId( btn );
			var hero    = btn && btn.closest( '.bn-sh-hero__cover' );
			var img     = hero && hero.querySelector( '[data-bn-hero-cover]' );
			if ( ! spaceId || ! img ) { return; }
			var nonce = resolveNonce();
			var num   = function ( v, fallback ) { var n = parseFloat( v ); return isFinite( n ) ? n : fallback; };
			openCoverReposModal( img.getAttribute( 'src' ), t, {
				initial: { x: num( img.dataset.focalX, 50 ), y: num( img.dataset.focalY, 50 ), zoom: num( img.dataset.focalZoom, 1 ) },
				aspect:  spaceHeroAspect( btn ),
				onApply: function ( focal ) {
					var body = new FormData();
					body.append( 'focal_x', String( focal.x ) );
					body.append( 'focal_y', String( focal.y ) );
					body.append( 'focal_zoom', String( focal.zoom ) );
					return restFetch( '/spaces/' + spaceId + '/cover/position', { method: 'POST', nonce: nonce, body: body, toastOnError: false } ).then( function ( res ) {
						if ( ! res.ok ) {
							throw new Error( ( res.data && res.data.message ) || t( 'coverPositionFailed', 'Could not save the position. Try again.' ) );
						}
					} );
				},
			} ).then( function ( focal ) {
				if ( ! focal ) { return; }
				img.style.objectPosition = focal.x + '% ' + focal.y + '%';
				img.style.transform      = 'scale(' + focal.zoom + ')';
				img.dataset.focalX       = String( focal.x );
				img.dataset.focalY       = String( focal.y );
				img.dataset.focalZoom    = String( focal.zoom );
				bnToast( t( 'coverPositionSaved', 'Cover position saved.' ), { tone: 'success' } );
			} );
		},

		/**
		 * Accept a pending space invitation. POSTs to /spaces/{id}/join, which
		 * promotes the invited membership row to active (same endpoint a normal
		 * join uses). Reloads on success so the full member view renders.
		 */
		acceptInvite: async function ( event ) {
			var btn     = event && event.target && event.target.closest( 'button' );
			var spaceId = resolveSpaceId( btn );
			if ( ! spaceId ) { return; }

			var origText = btn ? btn.textContent : '';
			if ( btn ) { btn.disabled = true; btn.textContent = '…'; }

			try {
				var res  = await restFetch( '/spaces/' + spaceId + '/join', {
					method:  'POST',
					nonce:   resolveNonce(),
					toastOnError: false,
				} );
				var data = res.data || {};

				if ( res.ok && data.joined ) {
					bnReloadWithToast( t( 'invitationAccepted', 'Invitation accepted.' ), 'success' );
				} else if ( btn ) {
					btn.textContent = origText;
					btn.disabled    = false;
					if ( window.bnToast ) {
						window.bnToast( ( data && data.message ) || t( 'couldNotAcceptInvite', 'Could not accept the invitation.' ), 'danger' );
					}
				}
			} catch ( _e ) {
				if ( btn ) { btn.textContent = origText; btn.disabled = false; }
			}
		},

		/**
		 * Decline a pending space invitation. POSTs to /spaces/{id}/leave, which
		 * removes the invited membership row. Reloads on success.
		 */
		declineInvite: async function ( event ) {
			var btn     = event && event.target && event.target.closest( 'button' );
			var spaceId = resolveSpaceId( btn );
			if ( ! spaceId ) { return; }

			var origText = btn ? btn.textContent : '';
			if ( btn ) { btn.disabled = true; btn.textContent = '…'; }

			try {
				var res = await restFetch( '/spaces/' + spaceId + '/leave', {
					method:  'POST',
					nonce:   resolveNonce(),
					toastOnError: false,
				} );

				if ( res.ok ) {
					bnReloadWithToast( t( 'invitationDeclined', 'Invitation declined.' ), 'info' );
				} else if ( btn ) {
					btn.textContent = origText;
					btn.disabled    = false;
					toastRestError( res, t( 'couldNotDeclineInvite', 'Could not decline the invitation.' ) );
				}
			} catch ( _e ) {
				if ( btn ) { btn.textContent = origText; btn.disabled = false; }
			}
		},

		/**
		 * Request to join a private or invite-only space.
		 * The endpoint returns { pending: true } on success.
		 *
		 * The failure branch MUST report itself: restFetch opts out of the shared
		 * error toast here (toastOnError: false), so a rejected request \u2014 a banned
		 * member, a space that stopped accepting requests \u2014 used to only revert the
		 * button and say nothing at all. The member saw a flicker and no reason.
		 * Mirrors joinSpace: surface data.message when the server sent one.
		 */
		requestJoin: async function ( event ) {
			if ( routeMembership( event, 'request' ) ) { return; }
			var btn     = event && event.target && event.target.closest( 'button' );
			var spaceId = resolveSpaceId( btn );
			if ( ! spaceId ) { return; }

			var origText = btn ? btn.textContent : '';
			if ( btn ) { btn.disabled = true; btn.textContent = '\u2026'; }

			try {
				var res  = await restFetch( '/spaces/' + spaceId + '/join', {
					method:  'POST',
					nonce:   resolveNonce(),
					toastOnError: false,
				} );
				var data = res.data || {};

				if ( res.ok && ( data.pending || data.requested ) ) {
					swapButtonState( btn, 'pending' );
					bnToast( data.message || t( 'joinRequested', 'Request sent: you’ll be notified when it’s approved.' ), { tone: 'success' } );
				} else if ( isGatedDenial( data ) ) {
					surfacePaywall( btn, spaceId, data );
				} else {
					if ( btn ) {
						btn.textContent = origText;
						btn.disabled    = false;
					}
					if ( window.bnToast ) {
						window.bnToast( ( data && data.message ) || t( 'couldNotRequestJoin', 'Could not send your request.' ), 'danger' );
					}
				}
			} catch ( _e ) {
				if ( btn ) { btn.textContent = origText; btn.disabled = false; }
				if ( window.bnToast ) { window.bnToast( t( 'networkError', 'Network error. Try again.' ), 'danger' ); }
			}
		},

		/**
		 * Leave a space the current user is already a member of.
		 * Reverts the button to "Join" (public) or "Request to join"
		 * (private/secret) and decrements the displayed member count.
		 */
		/**
		 * Report this space to the site moderators (the site queue only).
		 */
		reportSpace: async function ( event ) {
			var trigger = event && event.target && event.target.closest( 'button' );
			var spaceId = resolveSpaceId( trigger );
			if ( ! spaceId ) { return; }
			var result = await bnReportDialog( { title: t( 'reportSpaceTitle', 'Report this space' ) } );
			if ( ! result ) { return; }
			var res = await restFetch( '/reports', {
				method:       'POST',
				nonce:        resolveNonce(),
				toastOnError: false,
				body:         { object_type: 'space', object_id: parseInt( spaceId, 10 ), reason: result.reason || 'other', notes: result.notes || '' },
			} );
			var data = res.data || {};
			// 409 = already reported: the report is on file, so show it as reported too.
			if ( res.ok || 409 === res.status ) {
				var done = t( 'toastReportSubmitted', 'Report submitted. Thanks for keeping the community safe.' );
				bnMarkReported( trigger );
				bnToast( res.ok ? done : ( data.message || done ), { tone: res.ok ? 'success' : 'info' } );
				return;
			}
			toastRestError( res, t( 'toastCouldNotReport', 'Could not submit report. Try again.' ) );
		},

		leaveSpace: async function ( event ) {
			if ( routeMembership( event, 'joined' ) ) { return; }
			var btn     = event && event.target && event.target.closest( 'button' );
			var spaceId = resolveSpaceId( btn );
			if ( ! spaceId ) { return; }

			// Confirm at the ACTION seam, not per template: the hero, the directory
			// card, the space-directory block and the client-rendered cards all
			// dispatch here, so a mis-tap is guarded on every one of them by
			// construction — no data-bn-confirm attribute to add (or, on the hero,
			// to break) route by route (card 10294398101 item 1).
			// A space the member cannot simply rejoin (request or invite only) says so before they are locked out.
			var joinScope  = btn && btn.closest( '[data-join-method]' );
			var joinMethod = joinScope ? joinScope.dataset.joinMethod : 'join';
			var lockedOut  = 'request' === joinMethod || 'invite' === joinMethod;
			// A moderator who leaves comes back as an ordinary member, so the confirm says so.
			var viewerRole = joinScope ? ( joinScope.dataset.bnViewerRole || '' ) : '';
			var loseRole   = 'moderator' === viewerRole ? ' ' + t( 'leaveSpaceLoseRole', 'You will also lose your moderator role here, and it is not restored if you join again.' ) : '';
			var confirmed = await bnConfirmDialog( {
				title:   t( 'leaveSpaceTitle', 'Leave this space?' ),
				message: ( lockedOut
					? ( 'invite' === joinMethod
						? t( 'leaveSpaceInviteOnly', 'You will lose access to its posts, and you will need a new invitation to come back.' )
						: t( 'leaveSpaceRequestOnly', 'You will lose access to its posts, and you will have to ask to join again and be approved.' ) )
					: t( 'leaveSpaceConfirm', 'You will stop seeing its posts and can join again later.' ) ) + loseRole,
				ok:      t( 'leaveSpaceOk', 'Leave' ),
				cancel:  t( 'cancel', 'Cancel' ),
				// Leaving is reversible (the member can join again), so it is not a danger dialog.
				tone:    'default',
			} );
			if ( ! confirmed ) { return; }

			var origText = btn ? btn.textContent : '';
			if ( btn ) { btn.disabled = true; btn.textContent = '\u2026'; }

			try {
				var res = await restFetch( '/spaces/' + spaceId + '/leave', {
					method:  'POST',
					nonce:   resolveNonce(),
					toastOnError: false,
				} );
				var data = res.data || {};

				if ( res.ok && data.left ) {
					// Re-offer the correct entry route: "Join" for a direct-join space,
					// "Request to join" for a request space, nothing for invite-only.
					var leftScope = btn && btn.closest( '[data-join-method]' );
					if ( leftScope && 'invite' === leftScope.dataset.joinMethod ) {
						btn.remove();
					} else {
						swapButtonState( btn, spaceNeedsRequest( btn ) ? 'request' : 'join' );
					}

					bumpMemberCount( spaceCardFor( btn ), -1 );

					// A moderator's card also carried Manage, which they just lost.
					var leftManage = btn && btn.parentNode && btn.parentNode.querySelector( '[data-bn-card-manage]' );
					if ( leftManage ) { leftManage.remove(); }

					// On the space's own page everything under the hero (feed, composer,
					// member tabs) was drawn for a member: redraw it for a non-member. A
					// card in a list has nothing else to change.
					var leftMsg = t( 'leftSpace', 'You left this space.' );
					if ( spaceCardFor( btn ) ) {
						bnToast( leftMsg, { tone: 'info' } );
					} else {
						bnReloadWithToast( leftMsg, { tone: 'info' } );
					}
				} else {
					if ( btn ) { btn.textContent = origText; btn.disabled = false; }
					toastRestError( res, t( 'couldNotLeave', 'Could not leave this space. Try again.' ) );
				}
			} catch ( _e ) {
				if ( btn ) { btn.textContent = origText; btn.disabled = false; }
				toastRestError( null, t( 'networkError', 'Network error. Try again.' ) );
			}
		},

		/**
		 * Cancel a pending join request (uses the leave endpoint, which
		 * the REST controller handles for pending-status members too).
		 */
		cancelJoinRequest: async function ( event ) {
			if ( routeMembership( event, 'pending' ) ) { return; }
			var btn     = event && event.target && event.target.closest( 'button' );
			var spaceId = resolveSpaceId( btn );
			if ( ! spaceId ) { return; }

			var origText = btn ? btn.textContent : '';
			if ( btn ) { btn.disabled = true; btn.textContent = '\u2026'; }

			try {
				var res  = await restFetch( '/spaces/' + spaceId + '/leave', {
					method:  'POST',
					nonce:   resolveNonce(),
					toastOnError: false,
				} );
				var data = res.data || {};

				if ( res.ok && ( data.left || data.cancelled ) ) {
					swapButtonState( btn, 'request' );
					bnToast( t( 'joinRequestCancelled', 'Join request cancelled.' ), { tone: 'info' } );
				} else {
					if ( btn ) { btn.textContent = origText; btn.disabled = false; }
					toastRestError( res, t( 'couldNotCancelRequest', 'Could not cancel your request. Try again.' ) );
				}
			} catch ( _e ) {
				if ( btn ) { btn.textContent = origText; btn.disabled = false; }
				toastRestError( null, t( 'networkError', 'Network error. Try again.' ) );
			}
		},

		/**
		 * Approve a pending join request from the space moderation queue.
		 *
		 * Bound on the moderation template's "Approve" button
		 * (`templates/spaces/moderation.php`), which carries `data-user-id`
		 * and `data-space-id`. POSTs to the spec route
		 * `POST /spaces/{id}/members/{user}/approve` (returns `{approved:true}`),
		 * then removes the row and decrements the pending counters so the queue
		 * reflects the new state without a reload.
		 *
		 * @param {Event} event Click on a `data-wp-on--click="actions.approveJoinRequest"` button.
		 */
		approveJoinRequest: async function ( event ) {
			await moderateJoinRequest( event, 'approve' );
		},

		/**
		 * Decline a pending join request from the space moderation queue.
		 *
		 * Mirror of {@link approveJoinRequest} for the "Decline" button. POSTs to
		 * `POST /spaces/{id}/members/{user}/decline` (returns `{declined:true}`).
		 *
		 * @param {Event} event Click on a `data-wp-on--click="actions.declineJoinRequest"` button.
		 */
		declineJoinRequest: async function ( event ) {
			await moderateJoinRequest( event, 'decline' );
		},

		/**
		 * Open the post composer panel.
		 * Used both as a click handler (Post button) and a focus handler
		 * (clicking into the text input stub).
		 */
		openComposer: function () {
			var composer = document.querySelector( '.bn-composer' );
			if ( ! composer ) { return; }
			composer.classList.add( 'bn-composer--open' );

			// Replace the read-only stub input with an editable textarea on
			// first open, so users can actually type their post content.
			var stub = composer.querySelector( '.bn-composer__input[readonly]' );
			if ( stub ) {
				var ta = document.createElement( 'textarea' );
				ta.className   = 'bn-composer__textarea';
				ta.rows        = 4;
				ta.placeholder = stub.placeholder;
				ta.id          = 'bn-composer-content';
				stub.parentNode.replaceChild( ta, stub );
				ta.focus();
			} else {
				var existingTa = composer.querySelector( '#bn-composer-content' );
				if ( existingTa ) { existingTa.focus(); }
			}

			// Inject a minimal submit form if it does not exist yet.
			if ( ! composer.querySelector( '.bn-composer__actions' ) ) {
				var actions = document.createElement( 'div' );
				actions.className = 'bn-composer__actions';

				var submitBtn = document.createElement( 'button' );
				submitBtn.type      = 'button';
				submitBtn.className = 'bn-btn-primary bn-composer__submit';
				submitBtn.textContent = t( 'post', 'Post' );
				submitBtn.addEventListener( 'click', function ( ev ) {
					storeInstance.actions.submitPost( ev );
				} );

				var cancelBtn = document.createElement( 'button' );
				cancelBtn.type      = 'button';
				cancelBtn.className = 'bn-btn-secondary bn-composer__cancel';
				cancelBtn.textContent = t( 'cancel', 'Cancel' );
				cancelBtn.addEventListener( 'click', function () {
					storeInstance.actions.closeComposer();
				} );

				actions.appendChild( cancelBtn );
				actions.appendChild( submitBtn );
				composer.appendChild( actions );
			}
		},

		/**
		 * Close the post composer panel and clear any typed content.
		 */
		closeComposer: function () {
			var composer = document.querySelector( '.bn-composer' );
			if ( ! composer ) { return; }
			composer.classList.remove( 'bn-composer--open' );

			var ta = composer.querySelector( '#bn-composer-content' );
			if ( ta ) { ta.value = ''; }
		},

		/**
		 * Submit a new post to the space feed.
		 * Reads content from the composer textarea and posts to
		 * /buddynext/v1/posts with the current space_id.
		 */
		submitPost: async function ( event ) {
			var composer = document.querySelector( '.bn-composer' );
			if ( ! composer ) { return; }

			var ta = composer.querySelector( '#bn-composer-content' );
			if ( ! ta ) { return; }

			var content = ta.value.trim();
			if ( ! content ) { return; }

			// Resolve space_id from the root interactive container.
			var root    = document.querySelector( '[data-wp-interactive="buddynext/spaces"][data-space-id]' );
			var spaceId = root ? root.dataset.spaceId : resolveSpaceId( event && event.target );
			if ( ! spaceId ) { return; }

			var submitBtn = composer.querySelector( '.bn-composer__submit' );
			if ( submitBtn ) { submitBtn.disabled = true; submitBtn.textContent = t( 'posting', 'Posting…' ); }

			try {
				var res  = await restFetch( '/posts', {
					method:  'POST',
					nonce:   resolveNonce(),
					body: {
						content:  content,
						space_id: parseInt( spaceId, 10 ),
						type:     'text',
					},
					toastOnError: false,
				} );

				if ( res.ok ) {
					// Close the composer and clear the field.
					ta.value = '';
					if ( composer ) { composer.classList.remove( 'bn-composer--open' ); }

					// Reload the page so the new post appears in the feed.
					// A full SPA update is out of scope for the initial store;
					// a page reload is the reliable fallback here.
					window.location.reload();
				} else {
					if ( submitBtn ) { submitBtn.disabled = false; submitBtn.textContent = t( 'post', 'Post' ); }
					toastRestError( res, t( 'couldNotPost', 'Could not post. Try again.' ) );
				}
			} catch ( _e ) {
				if ( submitBtn ) { submitBtn.disabled = false; submitBtn.textContent = t( 'post', 'Post' ); }
			}
		},

		/**
		 * Toggle a reaction on a post via POST /reactions/toggle.
		 * The endpoint handles both add and remove based on current state.
		 * Updates the displayed count optimistically.
		 */
		toggleReaction: async function ( event ) {
			var btn    = event && event.target && event.target.closest( 'button' );
			var postId = resolvePostId( btn );
			if ( ! postId || ! btn ) { return; }

			var countEl    = btn.querySelector( '.bn-reaction-count' );
			var hasReacted = btn.classList.contains( 'bn-reacted' );
			var count      = countEl ? ( parseInt( countEl.textContent, 10 ) || 0 ) : 0;

			// Optimistic update.
			if ( hasReacted ) {
				count = Math.max( 0, count - 1 );
				btn.classList.remove( 'bn-reacted' );
			} else {
				count = count + 1;
				btn.classList.add( 'bn-reacted' );
			}
			if ( countEl ) { countEl.textContent = String( count ); }

			try {
				var res = await restFetch( '/reactions/toggle', {
					method:  'POST',
					nonce:   resolveNonce(),
					body: {
						object_type: 'post',
						object_id:   parseInt( postId, 10 ),
						emoji:       'love',
					},
					toastOnError: false,
				} );
				if ( ! res.ok ) { throw res; }
			} catch ( e ) {
				toastRestError( e, t( 'couldNotReact', 'Could not update your reaction. Try again.' ) );
				// Revert optimistic update on network failure.
				if ( hasReacted ) {
					count = count + 1;
					btn.classList.add( 'bn-reacted' );
				} else {
					count = Math.max( 0, count - 1 );
					btn.classList.remove( 'bn-reacted' );
				}
				if ( countEl ) { countEl.textContent = String( count ); }
			}
		},

		/**
		 * Navigate to the post's comment thread.
		 * The template does not render an inline comment area, so this
		 * action redirects to the canonical post permalink with the
		 * comments anchor.
		 */
		viewComments: function ( event ) {
			var btn    = event && event.target && event.target.closest( 'button' );
			var postId = resolvePostId( btn );
			if ( ! postId ) { return; }

			// Build the post permalink from the REST API response or fall
			// back to adding a query-var anchor to the current page.
			var root    = document.querySelector( '[data-wp-interactive="buddynext/spaces"]' );
			var spaceId = root ? root.dataset.spaceId : '';

			if ( spaceId ) {
				window.location.href = window.location.pathname +
					'?bn_post=' + encodeURIComponent( postId ) +
					'&bn_space=' + encodeURIComponent( spaceId ) +
					'#comments';
			} else {
				window.location.href = window.location.pathname +
					'?bn_post=' + encodeURIComponent( postId ) +
					'#comments';
			}
		},

		/**
		 * Toggle the "more options" dropdown menu on a post card.
		 * Closes all other open menus first, then opens/closes the
		 * target menu.
		 */
		openPostMenu: function ( event ) {
			var btn    = event && event.target && event.target.closest( 'button' );
			var postId = resolvePostId( btn );
			if ( ! btn ) { return; }

			// Close any already-open post menus.
			document.querySelectorAll( '.bn-post-card__menu-dropdown--open' ).forEach( function ( el ) {
				if ( el !== btn.nextElementSibling ) {
					el.classList.remove( 'bn-post-card__menu-dropdown--open' );
				}
			} );

			// Find or create the dropdown for this post.
			var dropdown = btn.nextElementSibling;
			if ( ! dropdown || ! dropdown.classList.contains( 'bn-post-card__menu-dropdown' ) ) {
				dropdown = document.createElement( 'div' );
				dropdown.className      = 'bn-post-card__menu-dropdown';
				dropdown.dataset.postId = postId;

				var reportItem = document.createElement( 'button' );
				reportItem.type        = 'button';
				reportItem.textContent = t( 'reportPost', 'Report this post' );
				reportItem.className   = 'bn-post-card__menu-item';
				reportItem.addEventListener( 'click', function () {
					dropdown.classList.remove( 'bn-post-card__menu-dropdown--open' );
					restFetch( '/reports', {
						method:  'POST',
						nonce:   resolveNonce(),
						body:    { object_type: 'post', object_id: parseInt( postId, 10 ) },
						toastOnError: false,
					} ).then( function ( res ) {
						if ( res.ok || res.status === 201 ) {
							if ( window.bnToast ) { window.bnToast( t( 'reportSubmitted', 'Report submitted. Thanks for keeping the community safe.' ), { tone: 'success' } ); }
							return;
						}
						// Surface the server's reason (e.g. 409 already reported).
						toastRestError( res, t( 'couldNotSubmitReport', 'Could not submit report. Try again.' ) );
					} ).catch( function () {
						if ( window.bnToast ) { window.bnToast( t( 'couldNotSubmitReport', 'Could not submit report. Try again.' ), { tone: 'danger' } ); }
					} );
				} );

				dropdown.appendChild( reportItem );
				btn.parentNode.insertBefore( dropdown, btn.nextSibling );
			}

			dropdown.classList.toggle( 'bn-post-card__menu-dropdown--open' );

			// Close on outside click.
			if ( dropdown.classList.contains( 'bn-post-card__menu-dropdown--open' ) ) {
				var closeOnOutside = function ( e ) {
					if ( ! dropdown.contains( e.target ) && e.target !== btn ) {
						dropdown.classList.remove( 'bn-post-card__menu-dropdown--open' );
						document.removeEventListener( 'click', closeOnOutside );
					}
				};
				setTimeout( function () {
					document.addEventListener( 'click', closeOnOutside );
				}, 0 );
			}
		},

		/**
		 * Share a post. Calls POST /buddynext/v1/posts/{id}/share.
		 * Shows a brief "Shared!" label on the button after success.
		 */
		sharePost: async function ( event ) {
			var btn    = event && event.target && event.target.closest( 'button' );
			var postId = resolvePostId( btn );
			if ( ! postId || ! btn ) { return; }

			var origText = btn.textContent;
			btn.disabled = true;

			try {
				var res = await restFetch( '/posts/' + postId + '/share', {
					method:  'POST',
					nonce:   resolveNonce(),
					body:    {},
					toastOnError: false,
				} );

				if ( res.ok ) {
					btn.textContent = t( 'shared', 'Shared' );
					setTimeout( function () {
						btn.textContent = origText;
						btn.disabled    = false;
					}, 2500 );
				} else {
					btn.textContent = origText;
					btn.disabled    = false;
					toastRestError( res, t( 'couldNotShare', 'Could not share this post. Try again.' ) );
				}
			} catch ( _e ) {
				btn.textContent = origText;
				btn.disabled    = false;
			}
		},

		/* ── Settings: transfer ownership ─────────────────────────────── */

		/**
		 * Open the transfer-ownership confirm modal (reactive flag).
		 */
		openTransferOwnershipModal: function () {
			storeInstance.state.modalTransferOpen = true;
			focusFirstInModal( 'transfer-ownership' );
		},

		/**
		 * Confirm a transfer-ownership submission. Reads target user id
		 * from the modal's `[data-bn-transfer-target]` select and POSTs
		 * to /spaces/{id}/transfer.
		 *
		 * @param {Event} event Click on the modal's confirm button.
		 */
		transferOwnership: async function ( event ) {
			var btn = event && event.target && event.target.closest( 'button' );
			if ( ! btn ) { return; }
			var modal = document.querySelector( '[data-bn-modal="transfer-ownership"]' );
			if ( ! modal ) { return; }
			var spaceId    = modal.getAttribute( 'data-bn-space-id' );
			var targetSel  = modal.querySelector( '[data-bn-transfer-target]' );
			var newOwnerId = targetSel ? targetSel.value : '';
			if ( ! spaceId || ! newOwnerId ) {
				var err = modal.querySelector( '[data-bn-transfer-error]' );
				if ( err ) { err.textContent = t( 'chooseNewOwner', 'Choose a new owner.' ); err.removeAttribute( 'hidden' ); }
				return;
			}

			btn.disabled = true;
			try {
				var res = await restFetch( '/spaces/' + spaceId + '/transfer', {
					method:  'POST',
					nonce:   resolveNonce(),
					body:    { new_owner_id: parseInt( newOwnerId, 10 ) },
					toastOnError: false,
				} );
				if ( res.ok ) {
					closeAllSpaceModals();
					bnReloadWithToast( t( 'ownershipTransferred', 'Ownership transferred.' ), 'success' );
				} else {
					var data = res.data || {};
					var errEl = modal.querySelector( '[data-bn-transfer-error]' );
					if ( errEl ) {
						errEl.textContent = ( data && data.message ) || t( 'couldNotTransfer', 'Could not transfer ownership.' );
						errEl.removeAttribute( 'hidden' );
					}
					btn.disabled = false;
				}
			} catch ( _e ) {
				btn.disabled = false;
			}
		},

		/* ── Settings: Discussion (Jetonomy) link typeahead ────────────────
		 *
		 * The Discussion picker in the Integrations panel. Leaving the field
		 * empty creates a new discussion on enable; searching + picking links an
		 * existing one. Results come from GET /spaces/{id}/discussion-search,
		 * scoped by role server-side (site admin: all; space owner: their own),
		 * so it scales past a bounded <select> on large sites.
		 * ─────────────────────────────────────────────────────────────────── */

		/**
		 * Debounced search as the owner types in the Discussion picker. Renders
		 * matching discussions into the results listbox; picking one sets the
		 * hidden bn_discussion_link_id and marks the settings form dirty.
		 *
		 * @param {Event} event input/focus on the search box.
		 */
		/**
		 * Unlink the space's discussion (DELETE /spaces/{id}/discussion). The forum,
		 * its posts and the space's members stay; new forum activity stops arriving.
		 */
		unlinkDiscussion: async function ( event ) {
			var btn     = event && event.target && event.target.closest( 'button' );
			var spaceId = btn && btn.getAttribute( 'data-space-id' );
			if ( ! spaceId ) { return; }
			var ok = await bnConfirmDialog( {
				title:   t( 'unlinkDiscussionTitle', 'Unlink this discussion?' ),
				message: t( 'unlinkDiscussionBody', 'The discussion and its posts stay where they are, and everyone who is a member of this space stays a member. New discussion posts stop appearing in this space. You can turn Discussion on again later to create or link one.' ),
				ok:      t( 'unlinkDiscussionOk', 'Unlink' ),
			} );
			if ( ! ok ) { return; }
			btn.disabled = true;
			var res = await restFetch( '/spaces/' + spaceId + '/discussion', { method: 'DELETE', nonce: resolveNonce() } );
			if ( res.ok ) {
				bnReloadWithToast( t( 'discussionUnlinked', 'Discussion unlinked.' ), 'success' );
				return;
			}
			btn.disabled = false;
		},

		discussionSearch: function ( event ) {
			var input = event && event.target && event.target.closest( '[data-bn-discussion-search]' );
			if ( ! input ) { return; }
			var picker = input.closest( '[data-bn-discussion-picker]' );
			if ( ! picker ) { return; }

			var q = ( input.value || '' ).trim();
			// Typing a fresh query invalidates any previously picked link: an empty
			// or hand-edited field means "create a new discussion" (id 0) until the
			// owner explicitly picks a result again.
			var hidden = picker.querySelector( '[data-bn-discussion-link-id]' );
			var clear  = picker.querySelector( '[data-bn-discussion-clear]' );
			if ( hidden && '0' !== hidden.value ) {
				hidden.value = '0';
				if ( clear ) { clear.setAttribute( 'hidden', '' ); }
				markSettingsDirty( input );
			}

			clearTimeout( discussionSearchTimer );
			discussionSearchTimer = setTimeout( function () {
				renderDiscussionResults( picker, q );
			}, 250 );
		},

		/**
		 * Debounced search as the owner types in the parent-space picker.
		 * Rebuilds the select from a bounded, permission-scoped server query so
		 * the picker scales to very large communities.
		 *
		 * @param {Event} event input on the parent search box.
		 */
		parentSearch: function ( event ) {
			var input = event && event.target && event.target.closest( '[data-bn-parent-search]' );
			if ( ! input ) { return; }
			var picker = input.closest( '[data-bn-parent-picker]' );
			if ( ! picker ) { return; }

			var q = ( input.value || '' ).trim();
			clearTimeout( parentSearchTimer );
			parentSearchTimer = setTimeout( function () {
				renderParentResults( picker, q );
			}, 250 );
		},

		/**
		 * Clear the picked discussion — revert to "create a new discussion".
		 *
		 * @param {Event} event click on the clear button.
		 */
		discussionClear: function ( event ) {
			var btn    = event && event.target && event.target.closest( '[data-bn-discussion-clear]' );
			var picker = btn && btn.closest( '[data-bn-discussion-picker]' );
			if ( ! picker ) { return; }
			var input  = picker.querySelector( '[data-bn-discussion-search]' );
			var hidden = picker.querySelector( '[data-bn-discussion-link-id]' );
			if ( input ) { input.value = ''; }
			if ( hidden ) { hidden.value = '0'; }
			btn.setAttribute( 'hidden', '' );
			closeDiscussionResults( picker );
			markSettingsDirty( input || picker );
		},

		/* ── Settings: delete with name-confirm gate ───────────────────── */

		/**
		 * Open the delete-space gated-confirm modal (name-typing gate).
		 */
		openDeleteSpaceConfirm: function () {
			openSpaceModal( 'delete-space-confirm' );
			var gate = document.querySelector( '[data-bn-delete-gate]' );
			if ( gate ) {
				gate.value = '';
				gate.focus();
			}
			var submit = document.querySelector( '[data-bn-delete-submit]' );
			if ( submit ) { submit.disabled = true; }
		},

		/**
		 * Execute the delete request once the gate has been satisfied.
		 *
		 * @param {Event} event Click on the modal's delete button.
		 */
		deleteSpaceConfirmed: async function ( event ) {
			var btn = event && event.target && event.target.closest( 'button' );
			if ( ! btn ) { return; }
			var modal = document.querySelector( '[data-bn-modal="delete-space-confirm"]' );
			if ( ! modal ) { return; }
			var spaceId  = modal.getAttribute( 'data-bn-space-id' );
			var expected = modal.getAttribute( 'data-bn-space-name' );
			var gate     = modal.querySelector( '[data-bn-delete-gate]' );
			var typed    = gate ? gate.value.trim() : '';
			var errEl    = modal.querySelector( '[data-bn-delete-error]' );

			if ( ! spaceId || typed !== expected ) {
				if ( errEl ) {
					errEl.textContent = t( 'nameDoesNotMatch', 'The name does not match.' );
					errEl.removeAttribute( 'hidden' );
				}
				return;
			}

			btn.disabled = true;
			try {
				var res = await restFetch( '/spaces/' + spaceId, {
					method:  'DELETE',
					nonce:   resolveNonce(),
					// Header values must be ISO-8859-1; a Korean or Arabic name throws in fetch().
					headers: { 'X-BN-Confirm-Space-Name': encodeURIComponent( expected ) },
					toastOnError: false,
				} );
				if ( res.ok ) {
					if ( window.bnToast ) { window.bnToast( t( 'spaceDeleted', 'Space deleted.' ), 'success' ); }
					var dest = ( window.bnSpaces && window.bnSpaces.directoryUrl )
						? window.bnSpaces.directoryUrl
						: '/spaces/';
					setTimeout( function () { window.location.href = dest; }, 500 );
				} else {
					if ( errEl ) {
						errEl.textContent = t( 'couldNotDelete', 'Could not delete the space.' );
						errEl.removeAttribute( 'hidden' );
					}
					btn.disabled = false;
				}
			} catch ( _e ) {
				btn.disabled = false;
			}
		},

		/**
		 * Open the archive-space confirm modal (reactive flag).
		 */
		openArchiveSpaceModal: function () {
			storeInstance.state.modalArchiveOpen = true;
			focusFirstInModal( 'archive-space' );
		},

		/**
		 * Confirm archiving the space. POSTs to /spaces/{id}/archive (owner/admin
		 * enforced server-side) and reloads so the space renders in its read-only
		 * state. Bound to the archive modal's confirm button.
		 *
		 * @param {Event} event Click event from the confirm button (carries data-space-id).
		 */
		archiveSpace: async function ( event ) {
			var btn = event && event.target && event.target.closest( 'button' );
			if ( ! btn ) { return; }
			var spaceId = btn.getAttribute( 'data-space-id' );
			if ( ! spaceId ) { return; }
			btn.disabled = true;
			try {
				var res = await restFetch( '/spaces/' + spaceId + '/archive', {
					method:  'POST',
					nonce:   resolveNonce(),
					toastOnError: false,
				} );
				if ( res.ok ) {
					bnReloadWithToast( t( 'spaceArchived', 'Space archived.' ), 'success' );
				} else {
					btn.disabled = false;
					toastRestError( res, t( 'couldNotArchive', 'Could not archive the space. Try again.' ) );
				}
			} catch ( _e ) {
				btn.disabled = false;
				if ( window.bnToast ) { window.bnToast( t( 'couldNotArchive', 'Could not archive the space. Try again.' ), 'danger' ); }
			}
		},

		/**
		 * Restore an archived space — the way back out of Archive.
		 *
		 * The REST route (DELETE /spaces/{id}/archive) already existed; nothing in the
		 * front end ever called it, so a member-owner who archived a space had no way
		 * to reopen it. wp-admin's unarchive is gated on manage_options, which a
		 * member-owner does not have, leaving permanent Delete as their only exit.
		 *
		 * No confirm modal: unlike Archive and Delete, restoring is not destructive.
		 *
		 * @param {Event} event Click event from the Restore button.
		 */
		unarchiveSpace: async function ( event ) {
			var btn = event && event.target && event.target.closest( 'button' );
			if ( ! btn ) { return; }
			var spaceId = btn.getAttribute( 'data-space-id' );
			if ( ! spaceId ) { return; }
			btn.disabled = true;
			try {
				var res = await restFetch( '/spaces/' + spaceId + '/archive', {
					method:  'DELETE',
					nonce:   resolveNonce(),
					toastOnError: false,
				} );
				if ( res.ok ) {
					bnReloadWithToast( t( 'spaceRestored', 'Space restored.' ), 'success' );
				} else {
					btn.disabled = false;
					toastRestError( res, t( 'couldNotRestore', 'Could not restore the space. Try again.' ) );
				}
			} catch ( _e ) {
				btn.disabled = false;
				if ( window.bnToast ) { window.bnToast( t( 'couldNotRestore', 'Could not restore the space. Try again.' ), 'danger' ); }
			}
		},

		/* ── Settings: reactive sticky savebar ─────────────────────────────
		 *
		 * Replaces the old imperative showState() dataset/.hidden paint loop.
		 * Each settings form fires input/change → savebarMarkDirty flips
		 * state.savebarPhase to 'dirty' (the bar + the dirty pill bind their
		 * hidden off that phase). Save submits the dirty form; Cancel rolls it
		 * back to the captured defaults. */

		/**
		 * Mark the touched settings form dirty and surface the savebar.
		 *
		 * @param {Event} event input/change event from a settings form.
		 */
		savebarMarkDirty: withSyncEvent( function ( event ) {
			var form = event && event.currentTarget
				? event.currentTarget
				: ( event && event.target ? event.target.closest( 'form' ) : null );
			if ( ! form ) { return; }
			// A box with no name submits nothing, so typing in it changes nothing
			// that Save would keep: the Discussion and parent-space search boxes.
			// Counting it read as "Unsaved changes" and warned on reload. A pick
			// from either sets a named field, and that marks the form itself.
			var src = event && event.target;
			if ( src && src.matches && src.matches( 'input:not([name]):not([type="checkbox"]):not([type="radio"])' ) ) { return; }
			bnSavebarDirtyForm = form;
			storeInstance.state.savebarPhase = 'dirty';
			bnSyncFollowers( form );
		} ),

		/**
		 * Submit the currently-dirty settings form (native POST preserves the
		 * wp_nonce field + validation). Flips to the 'saving' phase first.
		 */
		savebarSubmit: function () {
			// Nothing edited yet: Save still saves the tab's form as shown.
			var form = bnSavebarDirtyForm || document.querySelector( '.bn-space-settings form.bn-space-settings__form' );
			if ( ! form ) { return; }
			if ( ! form.reportValidity || form.reportValidity() ) {
				storeInstance.state.savebarPhase = 'saving';
				// Let the beforeunload guard pass the POST through.
				form.dataset.bnSubmitting = '1';
				form.submit();
			}
		},

		/**
		 * Roll back unsaved edits and settle the savebar back to idle.
		 */
		savebarCancel: function () {
			if ( bnSavebarDirtyForm ) { bnSavebarRollback( bnSavebarDirtyForm ); bnSyncFollowers( bnSavebarDirtyForm ); }
			bnSavebarDirtyForm = null;
			storeInstance.state.savebarPhase = 'idle';
		},

		/* ── Space home: notification pref + tab switch ──────────────────── */

		/**
		 * Toggle the notification-preference popover open/closed.
		 *
		 * @param {Event} event Click on the bell button.
		 */
		toggleNotifPopover: function ( event ) {
			var trigger = event && event.target && event.target.closest( '[data-bn-notif-trigger]' );
			if ( ! trigger ) { return; }
			var popover = trigger.closest( '[data-bn-notif-popover]' );
			if ( ! popover ) { return; }
			var list = popover.querySelector( '[data-bn-notif-list]' );
			if ( ! list ) { return; }
			if ( list.hasAttribute( 'hidden' ) ) {
				list.removeAttribute( 'hidden' );
				trigger.setAttribute( 'aria-expanded', 'true' );
				// The bell is the FIRST control in the hero action row, so
				// end-pinning puts the 200px list ~127px off the start edge at
				// 390px — a blank sliver, which is how this was reported.
				bnClampPopoverToViewport( list );
			} else {
				list.setAttribute( 'hidden', '' );
				trigger.setAttribute( 'aria-expanded', 'false' );
			}
		},

		/**
		 * Set the per-space notification preference for the current user.
		 *
		 * @param {Event} event Click on a `[data-bn-notif-pref]` option.
		 */
		setNotificationPref: async function ( event ) {
			var btn = event && event.target && event.target.closest( '[data-bn-notif-pref]' );
			if ( ! btn ) { return; }
			var pref    = btn.getAttribute( 'data-bn-notif-pref' );
			var spaceId = resolveSpaceId( btn ) ||
				( document.querySelector( '[data-wp-interactive="buddynext/spaces"][data-space-id]' ) || {} ).dataset?.spaceId;
			if ( ! pref || ! spaceId ) { return; }

			var options = document.querySelectorAll( '[data-bn-notif-pref]' );
			var previousSelected = null;
			for ( var i = 0; i < options.length; i++ ) {
				if ( options[ i ].getAttribute( 'aria-selected' ) === 'true' ) { previousSelected = options[ i ]; }
				options[ i ].setAttribute(
					'aria-selected',
					options[ i ] === btn ? 'true' : 'false'
				);
			}

			// Close popover after selection.
			var list    = document.querySelector( '[data-bn-notif-list]' );
			var trigger = document.querySelector( '[data-bn-notif-trigger]' );
			if ( list ) { list.setAttribute( 'hidden', '' ); }
			if ( trigger ) { trigger.setAttribute( 'aria-expanded', 'false' ); }

			try {
				var res = await restFetch( '/spaces/' + spaceId + '/notification-pref', {
					method:  'POST',
					nonce:   resolveNonce(),
					body:    { pref: pref },
					toastOnError: false,
				} );
				if ( ! res.ok ) {
					// Rollback.
					if ( previousSelected ) {
						for ( var j = 0; j < options.length; j++ ) {
							options[ j ].setAttribute(
								'aria-selected',
								options[ j ] === previousSelected ? 'true' : 'false'
							);
						}
					}
					toastRestError( res, t( 'couldNotUpdateNotifPref', 'Could not update notification preference.' ) );
				} else if ( window.bnToast ) {
					window.bnToast( t( 'notifPrefSaved', 'Notification preference saved.' ), 'success' );
				}
			} catch ( _e ) {
				if ( previousSelected ) {
					for ( var k = 0; k < options.length; k++ ) {
						options[ k ].setAttribute(
							'aria-selected',
							options[ k ] === previousSelected ? 'true' : 'false'
						);
					}
				}
			}
		},

		/**
		 * Switch the active space-home tab. Falls back to a navigation
		 * when the tab href is set on an anchor; otherwise updates the
		 * URL query var without a reload (where supported).
		 *
		 * @param {Event} event Click on a tab.
		 */
		setTab: function ( event ) {
			var link = event && event.target && event.target.closest( 'a' );
			if ( ! link || ! link.href ) { return; }
			// Default behaviour navigates; intentional so the new tab body is server-rendered.
		},

		/**
		 * Open the invite modal (owner/mod only).
		 */
		openInviteModal: function () {
			openSpaceModal( 'invite-member' );
			var input = document.querySelector( '[data-bn-invite-identifier]' );
			if ( input ) {
				input.value = '';
				input.focus();
			}
			var err = document.querySelector( '[data-bn-invite-error]' );
			if ( err ) {
				err.textContent = '';
				err.setAttribute( 'hidden', '' );
			}
		},

		/**
		 * Submit the invite modal: resolve the typed username/email and POST
		 * to /spaces/{id}/invite. Mirrors the settings-panel invite form.
		 *
		 * @param {Event} event Click on the modal's submit button.
		 */
		inviteMember: async function ( event ) {
			var btn = event && event.target && event.target.closest( 'button' );
			if ( ! btn ) { return; }
			var modal = document.querySelector( '[data-bn-modal="invite-member"]' );
			if ( ! modal ) { return; }
			var spaceId    = modal.getAttribute( 'data-bn-space-id' );
			var input      = modal.querySelector( '[data-bn-invite-identifier]' );
			var identifier = input ? input.value.trim() : '';
			var errEl      = modal.querySelector( '[data-bn-invite-error]' );

			if ( ! spaceId || '' === identifier ) {
				if ( errEl ) {
					errEl.textContent = t( 'enterUsernameOrEmail', 'Enter a username or email address.' );
					errEl.removeAttribute( 'hidden' );
				}
				return;
			}

			btn.disabled = true;
			if ( errEl ) {
				errEl.textContent = '';
				errEl.setAttribute( 'hidden', '' );
			}

			try {
				var res = await restFetch( '/spaces/' + spaceId + '/invite', {
					method:  'POST',
					nonce:   resolveNonce(),
					body:    { identifier: identifier },
					toastOnError: false,
				} );
				if ( res.ok ) {
					// An attached invite sent nothing new: the server words it, and it is not a success toast.
					if ( window.bnToast ) { window.bnToast( ( res.data && res.data.message ) || t( 'invitationSent', 'Invitation sent' ), res.data && res.data.attached ? 'info' : 'success' ); }
					// The modal is reused for the next invite, so the button must be live again.
					btn.disabled = false;
					closeAllSpaceModals();
				} else {
					var data = res.data || {};
					if ( errEl ) {
						errEl.textContent = ( data && data.message ) || t( 'couldNotSendInvite', 'Could not send the invitation.' );
						errEl.removeAttribute( 'hidden' );
					}
					btn.disabled = false;
				}
			} catch ( _e ) {
				if ( errEl ) {
					errEl.textContent = t( 'couldNotSendInvite', 'Could not send the invitation.' );
					errEl.removeAttribute( 'hidden' );
				}
				btn.disabled = false;
			}
		},

		/**
		 * Submit the invite modal when Enter is pressed in the identifier field.
		 *
		 * @param {Event} event Keydown event from the identifier input.
		 */
		inviteMemberKeydown: withSyncEvent( function ( event ) {
			if ( ! event || 'Enter' !== event.key ) { return; }
			event.preventDefault();
			var submit = document.querySelector( '[data-bn-modal="invite-member"] [data-bn-invite-submit]' );
			if ( submit ) { submit.click(); }
		} ),

		/* ── Directory: reactive filter / sort / search ────────────────── */

		/**
		 * Apply the current filter state and re-render the grid.
		 */
		applyFilter: function () {
			applySpacesFilter();
		},

		/**
		 * Select a scope/category chip and re-apply the filter.
		 *
		 * One single-select row: All Spaces / My Spaces / category chips. Lighting
		 * the clicked chip and clearing every other `[data-bn-scope-chip]` is what
		 * guarantees exactly one active filter (no "two chips lit" state).
		 *
		 * @param {Event} event Click event from a `[data-bn-scope-chip]`.
		 */
		setScope: function ( event ) {
			var btn = event && event.target && event.target.closest( '[data-bn-scope-chip]' );
			if ( ! btn ) { return; }
			var chips = document.querySelectorAll( '[data-bn-scope-chip]' );
			for ( var i = 0; i < chips.length; i++ ) {
				chips[ i ].setAttribute(
					'aria-selected',
					chips[ i ] === btn ? 'true' : 'false'
				);
			}
			applySpacesFilter();
		},

		/**
		 * Choose a sort option from the popover.
		 *
		 * @param {Event} event Click event from a `[data-bn-sort-value]`.
		 */
		setSort: function ( event ) {
			var btn = event && event.target && event.target.closest( '[data-bn-sort-value]' );
			if ( ! btn ) { return; }
			var nextSort = btn.getAttribute( 'data-bn-sort-value' ) || 'popular';
			var label    = btn.textContent.trim();
			closeSortPopover();
			var trigger   = document.querySelector( '[data-bn-sort-trigger]' );
			var labelHost = document.querySelector( '[data-bn-sort-label]' );
			if ( trigger ) { trigger.setAttribute( 'data-current-sort', nextSort ); }
			if ( labelHost ) { labelHost.textContent = label; }
			var options = document.querySelectorAll( '[data-bn-sort-value]' );
			for ( var i = 0; i < options.length; i++ ) {
				options[ i ].setAttribute(
					'aria-selected',
					options[ i ] === btn ? 'true' : 'false'
				);
			}
			applySpacesFilter();
		},

		/**
		 * Toggle the visible state of the sort popover.
		 *
		 * @param {Event} event Click event from the trigger.
		 */
		toggleSortPopover: function ( event ) {
			var trigger = event && event.target && event.target.closest( '[data-bn-sort-trigger]' );
			if ( ! trigger ) { return; }
			var popover = trigger.closest( '[data-bn-sort-popover]' );
			if ( ! popover ) { return; }
			var list = popover.querySelector( '[data-bn-sort-list]' );
			if ( ! list ) { return; }
			var open = list.hasAttribute( 'hidden' );
			if ( open ) {
				list.removeAttribute( 'hidden' );
				trigger.setAttribute( 'aria-expanded', 'true' );
				// The chip is full-width below 480px (end-pinning correct), a
				// 128px chip at the start of the row from 481px (list lands at
				// -80px), and sidebar-indented from ~1024px (correct again).
				// No static inset covers all three - measure and shift, inside its own row.
				bnClampPopoverToViewport( list, popover.parentElement );
			} else {
				list.setAttribute( 'hidden', '' );
				trigger.setAttribute( 'aria-expanded', 'false' );
			}
		},

		/**
		 * Reset all filter state to defaults and re-apply.
		 */
		resetFilters: function () {
			var searchInput = document.querySelector( 'input[name="bn_search"]' );
			if ( searchInput ) { searchInput.value = ''; }
			// Reset the single-select row back to "All Spaces"; scope and category
			// are reactive now, so this clears everything without a page reload.
			var chips = document.querySelectorAll( '[data-bn-scope-chip]' );
			for ( var i = 0; i < chips.length; i++ ) {
				chips[ i ].setAttribute(
					'aria-selected',
					chips[ i ].getAttribute( 'data-bn-scope-chip' ) === 'all' ? 'true' : 'false'
				);
			}
			applySpacesFilter();
		},

		/* ── Directory: create-space modal ─────────────────────────────── */

		/**
		 * Open the create-space modal partial.
		 */
		openCreate: function () {
			openSpaceModal( 'create-space' );
			var name = document.querySelector( '[data-bn-create-space-name]' );
			if ( name ) { name.focus(); }
		},

		/**
		 * Close the create-space modal.
		 */
		closeCreate: function () {
			closeAllSpaceModals();
		},

		/**
		 * Submit the create-space modal form to POST /buddynext/v1/spaces.
		 *
		 * @param {Event} event Click on the submit button.
		 */
		submitCreate: async function ( event ) {
			var btn  = event && event.target && event.target.closest( 'button' );
			var form = document.querySelector( '[data-bn-create-space-form]' );
			if ( ! form ) { return; }

			clearCreateSpaceErrors( form );

			var name        = ( form.querySelector( '[name="name"]' ) || {} ).value || '';
			var slug        = ( form.querySelector( '[name="slug"]' ) || {} ).value || '';
			var type        = ( form.querySelector( '[name="type"]' ) || {} ).value || 'open';
			var description = ( form.querySelector( '[name="description"]' ) || {} ).value || '';
			var categoryEl  = form.querySelector( '[name="category_id"]' );
			var categoryId  = categoryEl ? categoryEl.value : '';

			if ( ! name.trim() ) {
				showCreateSpaceError( form, 'name', t( 'enterName', 'Please enter a name.' ) );
				return;
			}

			if ( btn ) { btn.disabled = true; btn.dataset.bnOrigText = btn.textContent; btn.textContent = t( 'creating', 'Creating…' ); }

			var payload = {
				name:        name.trim(),
				slug:        slug.trim(),
				type:        type,
				description: description.trim(),
			};
			if ( categoryId ) { payload.category_id = parseInt( categoryId, 10 ); }
			var bnParentEl = form.querySelector( '[name="parent_id"]' );
			if ( bnParentEl && parseInt( bnParentEl.value || '0', 10 ) > 0 ) { payload.parent_id = parseInt( bnParentEl.value, 10 ); }

			try {
				var res = await restFetch( '/spaces', {
					method:  'POST',
					nonce:   resolveNonce(),
					body:    payload,
					toastOnError: false,
				} );
				var data = res.data || {};

				if ( res.ok && data && data.id ) {
					if ( window.bnToast ) { window.bnToast( t( 'spaceCreated', 'Space created.' ), 'success' ); }
					var slugOut = data.slug || slug;
					if ( slugOut ) {
						window.location.href = ( window.bnSpaces && window.bnSpaces.spaceUrlBase )
							? window.bnSpaces.spaceUrlBase.replace( '__slug__', slugOut )
							: ( window.location.origin + '/spaces/' + slugOut + '/' );
					} else {
						window.location.reload();
					}
					return;
				}

				// An empty params array is truthy, so test for real field errors: a refusal
				// with no field (limit reached, sub-spaces off) must reach its message.
				if ( data && data.data && data.data.params && Object.keys( data.data.params ).length ) {
					Object.keys( data.data.params ).forEach( function ( field ) {
						showCreateSpaceError( form, field, data.data.params[ field ] );
					} );
				} else if ( data && data.message ) {
					showCreateSpaceError( form, '_global', data.message, data.data && data.data.upgrade_url );
				} else {
					showCreateSpaceError( form, '_global', t( 'couldNotCreateSpace', 'Could not create the space.' ) );
				}
			} catch ( _e ) {
				showCreateSpaceError( form, '_global', t( 'networkErrorRetry', 'Network error. Try again.' ) );
			} finally {
				if ( btn ) {
					btn.disabled    = false;
					btn.textContent = btn.dataset.bnOrigText || t( 'createSpace', 'Create space' );
				}
			}
		},

	},
} );

// The server merges the injected dictionary into this namespace's state; read
// it once here so every helper above (via t()/fmt()) shares one translated table.
I18N = ( storeInstance.state && storeInstance.state.i18n ) || {};

// Parent-picker page size, injected server-side (SpaceService::ELIGIBLE_PARENTS_PAGE)
// so the "keep typing to narrow" affordance stays in step with the server. Falls
// back to the literal default above when the state is absent.
if ( storeInstance.state && Number( storeInstance.state.parentPage ) > 0 ) {
	PARENT_PAGE = Number( storeInstance.state.parentPage );
}

/* ── Spaces directory filter helpers ─────────────────────────────── */

var bnSpacesFilterTimer = null;
var bnSpacesFilterAbort = null;

/**
 * Derive the current filter state from the live DOM.
 *
 * @return {Object} URL-encodable filter values.
 */
function readSpacesFilterState() {
	var search = document.querySelector( 'input[name="bn_search"]' );
	var sortEl = document.querySelector( '[data-bn-sort-trigger]' );
	var sort   = sortEl && sortEl.getAttribute( 'data-current-sort' );
	if ( ! sort ) {
		var selected = document.querySelector( '[data-bn-sort-value][aria-selected="true"]' );
		sort         = selected ? selected.getAttribute( 'data-bn-sort-value' ) : 'popular';
	}
	// One single-select chip drives scope + category. "mine" maps to the REST
	// `mine` flag; a category chip carries both its id (REST `category_id`) and
	// slug (for the shareable URL + the SSR highlight on reload). They are
	// mutually exclusive — only one chip is ever lit.
	var scopeChip    = document.querySelector( '[data-bn-scope-chip][aria-selected="true"]' );
	var scope        = scopeChip ? ( scopeChip.getAttribute( 'data-bn-scope-chip' ) || 'all' ) : 'all';
	var isCat        = ( 'cat' === scope && scopeChip );
	// The "Include sub-spaces" opt-in is an SSR link (no JS needed); the reactive
	// path preserves it by reading the current URL so a filter/sort doesn't silently
	// drop it.
	var includeSubspaces = '1' === new URLSearchParams( window.location.search ).get( 'bn_subspaces' );
	return {
		q:                search ? search.value : '',
		mine:             ( 'mine' === scope ),
		categoryId:       isCat ? ( scopeChip.getAttribute( 'data-bn-cat-id' ) || '' ) : '',
		categorySlug:     isCat ? ( scopeChip.getAttribute( 'data-bn-cat-slug' ) || '' ) : '',
		sort:             sort || 'popular',
		includeSubspaces: includeSubspaces,
	};
}

function buildJoinedButton( spaceId ) {
	var btn = document.createElement( 'button' );
	btn.className = 'bn-btn';
	btn.dataset.variant      = 'secondary';
	btn.dataset.size         = 'sm';
	btn.dataset.currentState = 'joined';
	btn.setAttribute( 'data-wp-on--click', 'actions.leaveSpace' );
	btn.dataset.spaceId      = String( spaceId );
	btn.setAttribute( 'aria-label', t( 'ariaJoinedClickToLeave', 'Joined - click to leave' ) );
	btn.textContent = t( 'labelJoined', 'Joined' );
	return btn;
}

/**
 * Build a single space card in the DOM from a REST row.
 * Mirrors the SSR markup of templates/spaces/directory.php using
 * createElement + textContent so injected strings are never interpreted
 * as HTML.
 *
 * @param {Object} row Space row from /buddynext/v1/spaces.
 * @return {HTMLElement} Article element ready to be appended to the grid.
 */
function buildSpaceCard( row ) {
	var name        = row.name || '';
	var slug        = row.slug || '';
	// HTML-safe text ("&lt;" for "<"); the parsed document is inert, nothing in it runs or loads.
	var description = row.description ? new DOMParser().parseFromString( row.description, 'text/html' ).body.textContent : '';
	var memberCount = ( row.member_count != null ) ? row.member_count : 0;
	var type        = row.type || 'open';
	var spaceId     = row.id;

	// Privacy label/tone come from the server (type_label/type_tone) so the
	// reactive card matches the SSR card exactly, including custom space types.
	// Fallback tones mirror SpaceTypeRegistry::defaults(): open=success,
	// private=warn, secret=danger.
	var privacyLabel = row.type_label || t( 'labelPublic', 'Public' );
	var privacyTone  = row.type_tone || ( 'open' === type ? 'success' : ( 'private' === type ? 'warn' : 'danger' ) );

	// Authoritative join route for this card. Published on the card so the
	// membership actions can re-offer the right CTA after a leave without
	// inferring it from the badge tone (which custom space types can override).
	var cardJoinMethod = row.join_method || ( 'open' === type ? 'direct' : 'request' );

	var coverTone = row.cover_tone || 'sky';

	var baseUrl = ( window.bnSpaces && window.bnSpaces.spaceUrlBase )
		? window.bnSpaces.spaceUrlBase.replace( '__slug__', slug )
		: ( '/spaces/' + slug + '/' );

	var article = document.createElement( 'article' );
	article.className = 'bn-card bn-sd-card';
	article.setAttribute( 'role', 'listitem' );
	article.setAttribute( 'aria-label', name + ' (' + privacyLabel + ')' );
	article.dataset.spaceId     = String( spaceId );
	article.dataset.joinMethod  = cardJoinMethod;
	article.dataset.interactive = '';

	// ── Cover (+ optional image) + emblem ──────────────────────────────
	var coverLink = document.createElement( 'a' );
	coverLink.href = baseUrl;
	coverLink.setAttribute( 'tabindex', '-1' );
	coverLink.setAttribute( 'aria-hidden', 'true' );
	coverLink.className = 'bn-sd-card__cover-link';

	var cover = document.createElement( 'div' );
	cover.className   = 'bn-sd-card__cover';
	cover.dataset.tone = coverTone;
	if ( row.cover_image_url ) {
		var coverImg = document.createElement( 'img' );
		coverImg.src     = row.cover_image_url;
		coverImg.alt     = '';
		coverImg.loading = 'lazy';
		// The owner's framing, as SpaceService::cover_frame_style( $id, false ) draws it.
		if ( row.cover_focal ) {
			var focalX = Number( row.cover_focal.x );
			var focalY = Number( row.cover_focal.y );
			coverImg.style.objectPosition = ( isFinite( focalX ) ? focalX : 50 ) + '% ' + ( isFinite( focalY ) ? focalY : 50 ) + '%';
		}
		cover.appendChild( coverImg );
	}

	// Emblem fallback chain: avatar image → category-icon (cloned from an
	// existing SSR card when available) → first-letter glyph. Never empty.
	var emblem = document.createElement( 'div' );
	emblem.className = 'bn-sd-card__emblem';
	emblem.setAttribute( 'aria-hidden', 'true' );
	if ( row.avatar_url ) {
		var avImg = document.createElement( 'img' );
		avImg.src     = row.avatar_url;
		avImg.alt     = '';
		avImg.loading = 'lazy';
		emblem.appendChild( avImg );
	} else {
		var letter = document.createElement( 'span' );
		letter.className   = 'bn-sd-card__emblem-letter';
		letter.textContent = ( name.charAt( 0 ) || '' ).toUpperCase();
		emblem.appendChild( letter );
	}
	cover.appendChild( emblem );
	coverLink.appendChild( cover );
	article.appendChild( coverLink );

	// ── Body ───────────────────────────────────────────────────────────
	var body = document.createElement( 'div' );
	body.className = 'bn-sd-card__body';

	var nameLink = document.createElement( 'a' );
	nameLink.href = baseUrl;
	nameLink.className = 'bn-sd-card__name-link';
	var h2 = document.createElement( 'h2' );
	h2.className = 'bn-sd-card__name';
	h2.setAttribute( 'aria-label', name + ' (' + privacyLabel + ')' );
	h2.appendChild( document.createTextNode( name ) );
	var badge = document.createElement( 'span' );
	badge.className = 'bn-badge';
	badge.dataset.tone = privacyTone;
	badge.textContent  = privacyLabel;
	h2.appendChild( badge );
	nameLink.appendChild( h2 );
	body.appendChild( nameLink );

	// "in {parent}" for a sub-space (REST row.parent, hidden parents already left
	// out server-side), matching space-directory-card.php.
	if ( row.parent && row.parent.name ) {
		var parentLine = document.createElement( 'p' );
		parentLine.className = 'bn-sd-card__parent';
		var parentLink = document.createElement( 'a' );
		parentLink.href = row.parent.url || '#';
		parentLink.textContent = row.parent.name;
		var parentParts = t( 'labelInParent', 'in %s' ).split( '%s' );
		parentLine.appendChild( document.createTextNode( parentParts[ 0 ] || '' ) );
		parentLine.appendChild( parentLink );
		parentLine.appendChild( document.createTextNode( parentParts[ 1 ] || '' ) );
		body.appendChild( parentLine );
	}

	// Category line (icon cloned from a live SSR card if one exists).
	if ( row.category_name ) {
		var cat = document.createElement( 'div' );
		cat.className = 'bn-sd-card__category';
		var refIcon = document.querySelector( '.bn-sd-card__category svg' );
		if ( refIcon ) { cat.appendChild( refIcon.cloneNode( true ) ); }
		cat.appendChild( document.createTextNode( ' ' + row.category_name ) );
		body.appendChild( cat );
	}

	if ( description ) {
		var desc = document.createElement( 'p' );
		desc.className = 'bn-sd-card__desc';
		desc.textContent = description;
		body.appendChild( desc );
	}

	var stats = document.createElement( 'div' );
	stats.className = 'bn-sd-card__stats';
	var stat = document.createElement( 'span' );
	stat.className   = 'bn-sd-card__stat';
	stat.textContent = membersText( Number( memberCount ) );
	stats.appendChild( stat );

	// Sub-space count chip (pre-join discovery) — mirrors space-directory-card.php.
	var subCount = ( row.subspace_count != null ) ? parseInt( row.subspace_count, 10 ) : 0;
	if ( subCount > 0 ) {
		var subStat = document.createElement( 'span' );
		subStat.className   = 'bn-sd-card__stat';
		var subTpl          = ( 1 === subCount ) ? t( 'subspaceCountOne', '%d sub-space' ) : t( 'subspacesCount', '%d sub-spaces' );
		subStat.textContent = fmt( subTpl, subCount );
		stats.appendChild( subStat );
	}

	body.appendChild( stats );

	// ── Foot: membership-aware CTA, mirroring directory.php ────────────
	var role        = row.membership_role || '';
	var status      = row.membership_status || '';
	var isAdminMod  = ( 'active' === status ) && ( 'owner' === role || 'moderator' === role );
	var isMember    = ( 'active' === status );
	var isPending   = ( 'pending' === status );
	var joinMethod  = cardJoinMethod;

	var foot = document.createElement( 'div' );
	foot.className = 'bn-sd-card__foot';

	var ctaEl;
	if ( isAdminMod ) {
		ctaEl = document.createElement( 'a' );
		ctaEl.href = baseUrl + 'admin/';
		ctaEl.className = 'bn-btn';
		ctaEl.dataset.variant = 'secondary';
		ctaEl.dataset.size    = 'sm';
		ctaEl.textContent     = t( 'labelManage', 'Manage' );
		ctaEl.setAttribute( 'data-bn-card-manage', '' );
		foot.appendChild( ctaEl );
		ctaEl = 'moderator' === role ? buildJoinedButton( spaceId ) : null;
	} else if ( isMember ) {
		ctaEl = buildJoinedButton( spaceId );
	} else if ( isPending ) {
		ctaEl = document.createElement( 'button' );
		ctaEl.className = 'bn-btn';
		ctaEl.dataset.variant      = 'secondary';
		ctaEl.dataset.size         = 'sm';
		ctaEl.dataset.currentState = 'pending';
		ctaEl.setAttribute( 'data-wp-on--click', 'actions.cancelJoinRequest' );
		ctaEl.dataset.spaceId      = String( spaceId );
		ctaEl.setAttribute( 'aria-label', t( 'ariaRequestPendingClickToCancel', 'Request pending - click to cancel' ) );
		ctaEl.textContent = t( 'labelRequested', 'Requested' );
	} else if ( 'invite' === joinMethod ) {
		// Invite-only (hidden) space: members get in by invitation, so no join
		// action - same rule as the server card (space-directory-card.php).
		ctaEl = null;
	} else if ( 'direct' === joinMethod ) {
		ctaEl = document.createElement( 'button' );
		ctaEl.className = 'bn-btn';
		ctaEl.dataset.variant      = 'primary';
		ctaEl.dataset.size         = 'sm';
		ctaEl.dataset.currentState = 'join';
		ctaEl.setAttribute( 'data-wp-on--click', 'actions.joinSpace' );
		ctaEl.dataset.spaceId      = String( spaceId );
		ctaEl.textContent = t( 'labelJoin', 'Join' );
	} else {
		ctaEl = document.createElement( 'button' );
		ctaEl.className = 'bn-btn';
		ctaEl.dataset.variant      = 'secondary';
		ctaEl.dataset.size         = 'sm';
		ctaEl.dataset.currentState = 'request';
		ctaEl.setAttribute( 'data-wp-on--click', 'actions.requestJoin' );
		ctaEl.dataset.spaceId      = String( spaceId );
		ctaEl.textContent = t( 'labelRequestToJoin', 'Request to join' );
	}
	// This card is created after initial hydration, so its
	// data-wp-on--click directive is inert (the Interactivity API only binds
	// directives present in the server-rendered HTML). Mark the CTA so the
	// delegated click handler in the wiring section dispatches it instead.
	if ( ctaEl ) {
		ctaEl.setAttribute( 'data-bn-dyn', '1' );
		foot.appendChild( ctaEl );
	}
	body.appendChild( foot );

	article.appendChild( body );
	return article;
}

function setDirectoryUiState( state ) {
	var loading = document.querySelector( '[data-bn-loading]' );
	var error   = document.querySelector( '[data-bn-error]' );
	var grid    = document.querySelector( '[data-bn-sd-grid]' );
	var empty   = document.querySelector( '[data-bn-sd-empty]' );
	var status  = document.querySelector( '[data-bn-filter-status]' );

	if ( loading ) {
		if ( state === 'loading' ) { loading.removeAttribute( 'hidden' ); }
		else { loading.setAttribute( 'hidden', '' ); }
	}
	if ( error ) {
		if ( state === 'error' ) { error.removeAttribute( 'hidden' ); }
		else { error.setAttribute( 'hidden', '' ); }
	}
	if ( status ) {
		if ( state === 'loading' ) { status.removeAttribute( 'hidden' ); }
		else { status.setAttribute( 'hidden', '' ); }
	}

	if ( state === 'empty' ) {
		if ( grid ) { grid.style.display = 'none'; }
		if ( empty ) { empty.style.display = ''; }
	} else if ( state === 'ready' ) {
		if ( grid ) { grid.style.display = ''; }
		if ( empty ) { empty.style.display = 'none'; }
	}
}

function applySpacesFilter() {
	if ( bnSpacesFilterTimer ) { clearTimeout( bnSpacesFilterTimer ); }
	bnSpacesFilterTimer = setTimeout( function () {
		executeSpacesFilter();
	}, 250 );
}

/* Rebuild the directory pager for the reactive (filtered) result set. The reactive
 * view always lands on page 1; pages 2+ are SSR <a> links carrying the current
 * filters at /spaces/page/N/, so they reload server-side via the indexed OFFSET (no reactive
 * deep-offset fetches). Markup mirrors parts/pagination.php (.bn-pagination/.bn-page-btn). */
function rebuildReactivePager( totalPages ) {
	var container = document.querySelector( '[data-bn-sd-pager]' );
	if ( ! container ) { return; }
	while ( container.firstChild ) { container.removeChild( container.firstChild ); }
	totalPages = parseInt( totalPages, 10 ) || 1;
	if ( totalPages < 2 ) { return; }

	function href( n ) {
		return bnPageUrl( window.location.href, n );
	}
	function item( label, n, isCurrent, isDots ) {
		var el;
		if ( isCurrent || isDots ) {
			el = document.createElement( 'span' );
			el.className = 'bn-page-btn' + ( isCurrent ? ' current' : ' dots' );
			if ( isCurrent ) { el.setAttribute( 'aria-current', 'page' ); }
		} else {
			el = document.createElement( 'a' );
			el.className = 'bn-page-btn';
			el.href = href( n );
		}
		el.textContent = label;
		return el;
	}

	var nav = document.createElement( 'nav' );
	nav.className = 'bn-pagination';
	nav.setAttribute( 'aria-label', t( 'pagerLabel', 'Spaces directory pages' ) );

	var current = 1; // reactive filter resets to page 1 of the filtered set.
	var win = 2, start = Math.max( 1, current - win ), end = Math.min( totalPages, current + win );
	if ( start > 1 ) {
		nav.appendChild( item( '1', 1, false, false ) );
		if ( start > 2 ) { nav.appendChild( item( '…', 0, false, true ) ); }
	}
	for ( var p = start; p <= end; p++ ) { nav.appendChild( item( String( p ), p, p === current, false ) ); }
	if ( end < totalPages ) {
		if ( end < totalPages - 1 ) { nav.appendChild( item( '…', 0, false, true ) ); }
		nav.appendChild( item( String( totalPages ), totalPages, false, false ) );
	}
	nav.appendChild( item( t( 'nextPage', 'Next ›' ), current + 1, false, false ) );

	container.appendChild( nav );
}

/**
 * Update the directory header count to match the currently rendered grid.
 * Scoped to the spaces directory head so it never touches another section head.
 * Uses singular/plural pairs from the i18n dictionary (the store has no plural
 * engine) and says "N results" while a filter is active, "N spaces available"
 * otherwise — the same two-numbers-one-source rule the members roster uses.
 *
 * @param {boolean} filtered Whether any search/scope/category filter is active.
 * @param {number}  count    The count to show, from the same response as the rows.
 */
function updateDirectorySubtitle( filtered, count ) {
	var el = document.querySelector( '.bn-sd-stack .bn-section-head__subtitle' );
	if ( ! el ) { return; }
	var one  = filtered ? t( 'sdResultsOne', '1 result' ) : t( 'sdAvailableOne', '1 space available' );
	var many = filtered ? t( 'sdResultsMany', '%s results' ) : t( 'sdAvailableMany', '%s spaces available' );
	var tpl  = ( 1 === count ) ? one : many;
	var num  = ( count && count.toLocaleString ) ? count.toLocaleString() : String( count );
	el.textContent = tpl.replace( '%s', num );
}

async function executeSpacesFilter() {
	if ( bnSpacesFilterAbort ) {
		try { bnSpacesFilterAbort.abort(); } catch ( _e ) {}
	}
	bnSpacesFilterAbort = ( typeof AbortController === 'function' ) ? new AbortController() : null;

	var state = readSpacesFilterState();
	setDirectoryUiState( 'loading' );

	var params = new URLSearchParams();
	if ( state.q ) { params.set( 'search', state.q ); }
	if ( state.mine ) { params.set( 'mine', '1' ); }
	if ( state.categoryId ) { params.set( 'category_id', state.categoryId ); }
	if ( state.sort ) { params.set( 'orderby', state.sort ); }
	if ( state.includeSubspaces ) { params.set( 'include_subspaces', '1' ); }
	// A search follows the same "Include sub-spaces" control as the list; the REST
	// default for a bare search is to surface them. My Spaces lists every membership.
	if ( state.q && ! state.includeSubspaces && ! state.mine ) { params.set( 'roots_only', '1' ); }
	params.set( 'per_page', '18' );
	// Ask for the total so the pager can be rebuilt for the filtered set.
	params.set( 'paginate', '1' );

	try {
		var res = await restFetch( '/spaces?' + params.toString(), {
			method:  'GET',
			nonce:   resolveNonce(),
			signal:  bnSpacesFilterAbort ? bnSpacesFilterAbort.signal : undefined,
			toastOnError: false,
		} );

		if ( ! res.ok ) {
			// A superseded keystroke aborts the in-flight request; restFetch
			// resolves it to { ok:false, status:0 } rather than throwing, so a
			// status of 0 means "aborted/network" — never flash the error state
			// when the abort controller is the cause.
			if ( bnSpacesFilterAbort && bnSpacesFilterAbort.signal && bnSpacesFilterAbort.signal.aborted ) {
				return;
			}
			setDirectoryUiState( 'error' );
			return;
		}

		var payload    = res.data;
		var rows       = Array.isArray( payload ) ? payload : ( ( payload && payload.items ) || [] );
		var totalPages = ( payload && payload.total_pages ) ? parseInt( payload.total_pages, 10 ) : 1;

		var grid = document.querySelector( '[data-bn-sd-grid]' );
		if ( ! grid ) {
			// Grid not present (page was server-rendered empty). Reload to
			// pick up the SSR grid scaffold on the next request.
			window.location.search = params.toString();
			return;
		}

		// Clear current grid contents.
		while ( grid.firstChild ) { grid.removeChild( grid.firstChild ); }

		// NO early return on the empty branch. Everything below - the URL state
		// and the pager rebuild - has to run for a zero-result filter too.
		//
		// It used to return here, which left the SSR pager from the unfiltered
		// page sitting under the "no spaces match" empty state, still offering
		// 1 2 3 ... 5 Next. A member reads that as "there are results, they are
		// on the other pages", and clicking page 2 reloads the unfiltered list
		// server-side, so their search silently disappears. The same return also
		// skipped the history update, so a zero-result search was lost on reload
		// rather than being a shareable URL like every other filter state.
		if ( 0 === rows.length ) {
			setDirectoryUiState( 'empty' );
		} else {
			for ( var i = 0; i < rows.length; i++ ) {
				grid.appendChild( buildSpaceCard( rows[ i ] ) );
			}
			setDirectoryUiState( 'ready' );
		}

		// Keep the header count honest. It is SSR-rendered once and would otherwise
		// keep the unfiltered "N spaces available" while the grid below re-renders to
		// a filtered set (card 10297104779). Write it from the SAME response that
		// produced the rows, which carries payload.total on every path.
		var isFiltered    = !! ( state.q || state.mine || state.categoryId );
		var subtitleCount = ( payload && 'number' === typeof payload.total ) ? payload.total : rows.length;
		updateDirectorySubtitle( isFiltered, subtitleCount );

		// Update URL state without reload for shareable links. Scope + category
		// are written as bn_scope / bn_cat (slug) so a reload re-renders the same
		// filtered grid server-side and re-lights the matching chip.
		try {
			var url = new URL( window.location.href );
			if ( state.q ) { url.searchParams.set( 'bn_search', state.q ); }
			else { url.searchParams.delete( 'bn_search' ); }
			if ( state.mine ) { url.searchParams.set( 'bn_scope', 'mine' ); }
			else { url.searchParams.delete( 'bn_scope' ); }
			if ( state.categorySlug ) { url.searchParams.set( 'bn_cat', state.categorySlug ); }
			else { url.searchParams.delete( 'bn_cat' ); }
			url.searchParams.delete( 'bn_type' );
			if ( state.sort && 'popular' !== state.sort ) { url.searchParams.set( 'bn_sort', state.sort ); }
			else { url.searchParams.delete( 'bn_sort' ); }
			// A filter change lands on page 1.
			window.history.replaceState( {}, '', bnPageUrl( url.toString(), 1 ) );
		} catch ( _e ) {}

		// Rebuild the pager AFTER the URL is updated so its SSR page-links carry the
		// just-applied filters (a reactive filter resets to page 1; pages 2+ reload
		// server-side via the indexed OFFSET).
		rebuildReactivePager( totalPages );
	} catch ( err ) {
		if ( err && 'AbortError' === err.name ) { return; }
		setDirectoryUiState( 'error' );
	}
}

function clearCreateSpaceErrors( form ) {
	var nodes = form.querySelectorAll( '[data-bn-error-for]' );
	for ( var i = 0; i < nodes.length; i++ ) {
		nodes[ i ].textContent = '';
		nodes[ i ].setAttribute( 'hidden', '' );
	}
}

function showCreateSpaceError( form, field, message, upgradeUrl ) {
	var node = form.querySelector( '[data-bn-error-for="' + field + '"]' );
	if ( ! node ) {
		node = form.querySelector( '[data-bn-error-for="_global"]' );
	}
	if ( ! node ) { return; }
	node.textContent = String( message );
	// A plan-limit refusal carries the page that lifts it.
	if ( upgradeUrl ) {
		var link = document.createElement( 'a' );
		link.href = upgradeUrl;
		link.textContent = t( 'seePlans', 'See plans' );
		node.append( ' ', link );
	}
	node.removeAttribute( 'hidden' );
}

function closeSortPopover() {
	var list    = document.querySelector( '[data-bn-sort-list]' );
	var trigger = document.querySelector( '[data-bn-sort-trigger]' );
	if ( list ) { list.setAttribute( 'hidden', '' ); }
	if ( trigger ) { trigger.setAttribute( 'aria-expanded', 'false' ); }
}

/* ── Wiring: reactive listeners on the spaces directory ─────────────── */

/*
 * Delegated dispatch for dynamically-rebuilt directory cards.
 *
 * Filtering by tab/search replaces the server-rendered card grid with cards
 * built in JS (buildSpaceCard), whose data-wp-on--click directives the
 * Interactivity API never binds — directives only hydrate from the initial
 * server HTML. Without this, Join / Leave / Request / Cancel buttons on
 * filtered results are inert. Bound once at module load (delegation works for
 * nodes added later), and reads the action name fresh on every click so a
 * state-swapped button (Join -> Joined/Leave) dispatches the correct action.
 * Server-rendered cards lack the data-bn-dyn marker, so they continue to run
 * through the Interactivity API with no double-binding.
 */
document.addEventListener( 'click', function ( event ) {
	var btn = ( event.target && event.target.closest )
		? event.target.closest( 'button[data-bn-dyn][data-wp-on--click]' )
		: null;
	if ( ! btn ) { return; }
	var name = ( btn.getAttribute( 'data-wp-on--click' ) || '' ).replace( /^actions\./, '' );
	if ( ! name || ! storeInstance || ! storeInstance.actions || typeof storeInstance.actions[ name ] !== 'function' ) {
		return;
	}
	storeInstance.actions[ name ]( event );
} );

/**
 * Escape a string for safe innerHTML insertion (member names/handles are
 * user-controlled, so they must be escaped before going into the dropdown).
 *
 * @param {*} str Raw value.
 * @return {string} HTML-escaped value.
 */
function bnInviteEscape( str ) {
	return String( null == str ? '' : str ).replace( /[&<>"']/g, function ( c ) {
		return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;' }[ c ];
	} );
}

/**
 * Wire a member typeahead onto an invite-identifier input. Suggests existing
 * members via the same GET /members?search= endpoint the composer @-mention
 * uses; selecting one fills the input with the @handle and the sibling hidden
 * target_user_id. Non-members are invited by typing a full email — no
 * suggestions are shown for addresses, and the existing submit path resolves
 * them by email. Keys are handled in the capture phase so the dropdown preempts
 * the hero modal's Interactivity keydown when it is open.
 *
 * @param {HTMLInputElement} input Invite identifier input.
 */
function attachInviteTypeahead( input ) {
	if ( input.dataset.bnInviteEnhanced ) {
		return;
	}
	input.dataset.bnInviteEnhanced = '1';
	input.setAttribute( 'autocomplete', 'off' );

	var wrap     = input.parentElement;
	if ( wrap && 'static' === getComputedStyle( wrap ).position ) {
		wrap.style.position = 'relative';
	}
	var hidden   = input.form ? input.form.querySelector( 'input[name="target_user_id"]' ) : null;
	var dropdown = null;
	var items    = [];
	var active   = 0;
	var timer    = null;
	var abort    = null;

	function close() {
		if ( dropdown ) {
			dropdown.remove();
			dropdown = null;
		}
		items  = [];
		active = 0;
	}

	function render() {
		if ( ! dropdown ) {
			dropdown = document.createElement( 'div' );
			dropdown.className = 'bn-composer__typeahead';
			dropdown.setAttribute( 'role', 'listbox' );
			( wrap || input.parentElement ).appendChild( dropdown );
		}
		dropdown.innerHTML = items.map( function ( m, i ) {
			var avatar = m.avatar
				? '<img class="bn-composer__typeahead-avatar" src="' + bnInviteEscape( m.avatar ) + '" alt="" width="28" height="28" loading="lazy">'
				: '';
			var handle = m.handle
				? '<span class="bn-composer__typeahead-handle">@' + bnInviteEscape( m.handle ) + '</span>'
				: '';
			return '<button type="button" role="option" class="bn-composer__typeahead-item" data-i="' + i + '" aria-selected="' + ( i === active ? 'true' : 'false' ) + '">' +
				avatar +
				'<span class="bn-composer__typeahead-text"><span class="bn-composer__typeahead-name">' + bnInviteEscape( m.label ) + '</span>' + handle + '</span>' +
				'</button>';
		} ).join( '' );
		// Sit below the field, not on top of it. The shared .bn-composer__typeahead
		// carries no `top`, so the list lands at the wrap's origin - which is the
		// input itself, covering what is being typed. This is a single-line input,
		// so unlike the post composer it needs no caret tracking: the line is the
		// field.
		dropdown.style.top = ( input.offsetTop + input.offsetHeight ) + 'px';

		dropdown.querySelectorAll( '.bn-composer__typeahead-item' ).forEach( function ( btn ) {
			btn.addEventListener( 'mousedown', function ( e ) {
				e.preventDefault();
				select( parseInt( btn.dataset.i, 10 ) );
			} );
		} );
	}

	function select( i ) {
		var m = items[ i ];
		if ( ! m ) {
			return;
		}
		input.value = m.handle || m.label;
		if ( hidden ) {
			hidden.value = m.id || 0;
		}
		close();
		input.focus();
	}

	function search( q ) {
		if ( abort ) {
			abort.abort();
		}
		abort = new AbortController();
		restFetch( '/members?search=' + encodeURIComponent( q ) + '&per_page=6', { signal: abort.signal, nonce: resolveNonce(), toastOnError: false } )
			.then( function ( res ) { return res.data; } )
			.then( function ( data ) {
				var rows = data && Array.isArray( data.items ) ? data.items : [];
				items = rows.map( function ( m ) {
					var handle = m.handle || m.user_login || m.username || '';
					return { id: m.id || m.user_id || 0, handle: handle, label: m.display_name || handle, avatar: m.avatar_url || '' };
				} ).filter( function ( m ) { return m.handle || m.label; } );
				active = 0;
				if ( items.length ) { render(); } else { close(); }
			} )
			.catch( function () {} );
	}

	input.addEventListener( 'input', function () {
		if ( hidden ) {
			hidden.value = '0'; // Typing invalidates a prior selection.
		}
		var q = input.value.trim();
		clearTimeout( timer );
		// Skip suggestions for email addresses — non-members are invited by email.
		if ( q.length < 2 || -1 !== q.indexOf( '@' ) ) {
			close();
			return;
		}
		timer = setTimeout( function () { search( q ); }, 200 );
	} );

	input.addEventListener( 'keydown', function ( e ) {
		if ( ! dropdown || ! items.length ) {
			return;
		}
		if ( 'ArrowDown' === e.key ) {
			e.preventDefault(); e.stopImmediatePropagation();
			active = ( active + 1 ) % items.length; render();
		} else if ( 'ArrowUp' === e.key ) {
			e.preventDefault(); e.stopImmediatePropagation();
			active = ( active - 1 + items.length ) % items.length; render();
		} else if ( 'Enter' === e.key ) {
			e.preventDefault(); e.stopImmediatePropagation();
			select( active );
		} else if ( 'Escape' === e.key ) {
			close();
		}
	}, true );

	document.addEventListener( 'click', function ( e ) {
		if ( dropdown && ! dropdown.contains( e.target ) && e.target !== input ) {
			close();
		}
	} );
}

/**
 * Attach the invite typeahead to the settings-panel form input and the hero
 * invite-modal input (both are present only on space pages).
 */
function initInviteTypeahead() {
	[
		document.getElementById( 'bn_invite_identifier' ),
		document.getElementById( 'bn-invite-identifier' ),
	].filter( Boolean ).forEach( attachInviteTypeahead );
}

function initSpacesImperative() {
	initInviteTypeahead();

	var searchInput = document.querySelector( 'input[name="bn_search"]' );
	if ( searchInput && ! searchInput.dataset.bnSpaceSearchWired ) {
		searchInput.dataset.bnSpaceSearchWired = '1';
		searchInput.addEventListener( 'input', function () {
			applySpacesFilter();
		} );
	}
	// The scope/category chips drive applySpacesFilter via actions.setScope;
	// the search box (above) and the sort popover are the other reactive inputs.

	// Suppress the form submit on reactive filter forms so Enter does
	// not reload the page. Per-form guard so a re-init after a client-side
	// navigation can never double-bind the submit listener.
	var reactiveForm = document.querySelector( '[data-bn-reactive]' );
	if ( reactiveForm && ! reactiveForm.dataset.bnSpaceFormWired ) {
		reactiveForm.dataset.bnSpaceFormWired = '1';
		reactiveForm.addEventListener( 'submit', function ( e ) {
			e.preventDefault();
			applySpacesFilter();
		} );
	}

	// Auto-derive slug from name in the create-space modal.
	var nameInput = document.querySelector( '[data-bn-create-space-name]' );
	var slugInput = document.querySelector( '[data-bn-create-space-slug]' );
	if ( nameInput && slugInput && ! nameInput.dataset.bnSpaceSlugWired ) {
		nameInput.dataset.bnSpaceSlugWired = '1';
		var slugTouched = false;
		slugInput.addEventListener( 'input', function () {
			slugTouched = true;
		} );
		nameInput.addEventListener( 'input', function () {
			if ( slugTouched ) { return; }
			// Accents fold first, with the table sanitize_title() uses on save.
			slugInput.value = foldAccents( nameInput.value )
				.toLowerCase()
				.replace( /[^a-z0-9]+/g, '-' )
				.replace( /^-+|-+$/g, '' )
				.slice( 0, 80 );
		} );
	}

	// Close sort popover on outside click. Document-level singleton — installed
	// once behind a window flag so re-init never stacks duplicate listeners.
	if ( ! window.__bnSpaceSortCloseBound ) {
		window.__bnSpaceSortCloseBound = true;
		document.addEventListener( 'click', function ( e ) {
			var popover = document.querySelector( '[data-bn-sort-popover]' );
			if ( ! popover ) { return; }
			var list = popover.querySelector( '[data-bn-sort-list]' );
			if ( ! list || list.hasAttribute( 'hidden' ) ) { return; }
			if ( ! popover.contains( e.target ) ) {
				closeSortPopover();
			}
		} );
	}

	// Close notif popover on outside click. Document-level singleton.
	if ( ! window.__bnSpaceNotifCloseBound ) {
		window.__bnSpaceNotifCloseBound = true;
		document.addEventListener( 'click', function ( e ) {
			var popover = document.querySelector( '[data-bn-notif-popover]' );
			if ( ! popover ) { return; }
			var list = popover.querySelector( '[data-bn-notif-list]' );
			if ( ! list || list.hasAttribute( 'hidden' ) ) { return; }
			if ( ! popover.contains( e.target ) ) {
				list.setAttribute( 'hidden', '' );
				var trigger = popover.querySelector( '[data-bn-notif-trigger]' );
				if ( trigger ) { trigger.setAttribute( 'aria-expanded', 'false' ); }
			}
		} );
	}

	// Delete-space gate: enable submit only when typed name matches.
	var gate = document.querySelector( '[data-bn-delete-gate]' );
	if ( gate && ! gate.dataset.bnSpaceGateWired ) {
		gate.dataset.bnSpaceGateWired = '1';
		gate.addEventListener( 'input', function () {
			var modal    = gate.closest( '[data-bn-modal="delete-space-confirm"]' );
			var submit   = modal ? modal.querySelector( '[data-bn-delete-submit]' ) : null;
			var expected = modal ? modal.getAttribute( 'data-bn-space-name' ) : '';
			if ( submit ) {
				submit.disabled = ( gate.value.trim() !== expected );
			}
			var err = modal ? modal.querySelector( '[data-bn-delete-error]' ) : null;
			if ( err ) { err.setAttribute( 'hidden', '' ); err.textContent = ''; }
		} );
	}
}

onNavReady( initSpacesImperative );

/* ── Delegated UI helpers (modal close + native-confirm bridge) ─────────
 *
 * Lives outside the Interactivity store so DOM-only buttons (those with
 * data-bn-modal-close / data-bn-confirm but no data-wp-on--click) still
 * work without registering one-off actions per surface.
 * ──────────────────────────────────────────────────────────────────── */

/**
 * Show a `[data-bn-modal="<name>"]` backdrop and trap initial focus.
 *
 * @param {string} name Modal name.
 */
function openSpaceModal( name ) {
	var modal = document.querySelector( '[data-bn-modal="' + name + '"]' );
	if ( ! modal ) { return; }
	modal.hidden = false;
	focusModalStart( modal );
}

/**
 * Put initial focus where the member starts: the first form field when the modal has
 * one, otherwise the first control. Landing on the header's close button (the first
 * focusable in DOM order) drew a heavy ring on an "x" and made a form modal feel
 * unfocused.
 *
 * @param {HTMLElement} modal Modal backdrop.
 */
function focusModalStart( modal ) {
	var target = modal.querySelector( 'input:not([type="hidden"]), select, textarea' ) ||
		modal.querySelector( 'button:not(.bn-modal__close), [href], [tabindex]:not([tabindex="-1"])' ) ||
		modal.querySelector( 'button' );
	if ( target ) { target.focus(); }
}

/**
 * Move initial focus into a reactive modal after the directive flips its
 * `hidden` binding. The bind runs on the next render tick, so defer the focus
 * to a microtask/raf so the element is focusable (not display:none) by then.
 *
 * @param {string} name Modal name (data-bn-modal value).
 */
function focusFirstInModal( name ) {
	requestAnimationFrame( function () {
		var modal = document.querySelector( '[data-bn-modal="' + name + '"]' );
		if ( ! modal || modal.hidden ) { return; }
		focusModalStart( modal );
	} );
}

/**
 * Hide every modal on the page.
 *
 * The danger-zone modals (transfer / delete / archive) are REACTIVE — their
 * `hidden` is bound to store state — so clear those flags rather than poking
 * `.hidden` (which the binding would immediately overwrite). The remaining
 * imperative modals (invite / create-space / delete-space-confirm) still toggle
 * `.hidden` directly.
 */
function closeAllSpaceModals() {
	if ( storeInstance && storeInstance.state ) {
		storeInstance.state.modalTransferOpen = false;
		storeInstance.state.modalArchiveOpen  = false;
	}
	var modals = document.querySelectorAll( '[data-bn-modal]' );
	for ( var i = 0; i < modals.length; i++ ) {
		// Skip the reactive danger modals — their binding owns `hidden`.
		var name = modals[ i ].getAttribute( 'data-bn-modal' );
		if ( 'transfer-ownership' === name || 'archive-space' === name ) {
			continue;
		}
		modals[ i ].hidden = true;
	}
}

/* ── Confirm ───────────────────────────────────────────────────────────
 *
 * The shared bnConfirm is the one confirm dialog (same shell, focus handling, Escape
 * and dark styling as every other). `data-bn-confirm="<message>"` on a button gates its
 * click behind it: on confirm the click is replayed on the same element with an
 * acknowledged flag, so the underlying pipeline (forms, Interactivity actions, links)
 * runs unchanged.
 * ──────────────────────────────────────────────────────────────────── */

var BN_CONFIRM_FLAG = 'data-bn-confirm-acknowledged';

/**
 * Confirm before a step. Any action can `await bnConfirmDialog(...)`, so every control
 * that dispatches to it is guarded by construction, with no per-template attribute to
 * forget.
 *
 * @param {Object} opts title, message, ok and cancel text; tone ('danger' by default).
 * @return {Promise<boolean>} Resolves true when confirmed.
 */
function bnConfirmDialog( opts ) {
	opts = opts || {};
	return bnConfirm( {
		title:        opts.title || t( 'pleaseConfirm', 'Please confirm' ),
		body:         opts.message || '',
		confirmLabel: opts.ok || t( 'confirm', 'Confirm' ),
		cancelLabel:  opts.cancel || t( 'cancel', 'Cancel' ),
		tone:         opts.tone || 'danger',
	} );
}

document.addEventListener( 'click', function ( event ) {
	// Gate: a button with data-bn-confirm asks first, then replays its click.
	var confirmEl = event.target.closest( '[data-bn-confirm]' );
	if ( confirmEl && ! confirmEl.hasAttribute( BN_CONFIRM_FLAG ) ) {
		event.preventDefault();
		event.stopImmediatePropagation();
		// A button can name its action: data-bn-confirm-title and data-bn-confirm-ok. Without
		// them the dialog falls back to the generic "Please confirm" / "Confirm".
		bnConfirmDialog( {
			title:   confirmEl.getAttribute( 'data-bn-confirm-title' ) || '',
			message: confirmEl.getAttribute( 'data-bn-confirm' ),
			ok:      confirmEl.getAttribute( 'data-bn-confirm-ok' ) || '',
		} ).then( function ( ok ) {
			if ( ! ok ) { return; }
			confirmEl.setAttribute( BN_CONFIRM_FLAG, '1' );
			confirmEl.click();
			confirmEl.removeAttribute( BN_CONFIRM_FLAG );
		} );
		return;
	}

	// Space-settings modal close — any element with data-bn-modal-close closes its modal.
	var closeEl = event.target.closest( '[data-bn-modal-close]' );
	if ( closeEl ) {
		event.preventDefault();
		closeAllSpaceModals();
		return;
	}

	// Backdrop click — clicking the backdrop (but not its panel) closes.
	var backdrop = event.target.closest( '.bn-modal-backdrop[data-bn-modal]' );
	if ( backdrop && event.target === backdrop ) {
		closeAllSpaceModals();
		return;
	}
}, true );

document.addEventListener( 'keydown', function ( event ) {
	if ( 'Escape' === event.key ) {
		var openBackdrop = document.querySelector( '[data-bn-modal]:not([hidden])' );
		if ( openBackdrop ) { closeAllSpaceModals(); }
	}
} );

/* ──────────────────────────────────────────────────────────────────────────
 * Sticky save bar (Space Settings — parity with Profile edit + Notif prefs).
 *
 * Each settings tab renders its own native <form>. The bar lives at the page
 * footer; on first input/change inside any settings form it surfaces, latches
 * to the form that was touched, and adopts the savebar status pills. Submit
 * forwards to the underlying form (preserving native validation + the wp_nonce
 * field), then flips to the "saved" status briefly. Cancel re-reads the form
 * default values from each input's data-bn-default attribute to roll back
 * unsaved edits without reload. A beforeunload guard prevents accidental loss
 * of work while the page is dirty.
 * ────────────────────────────────────────────────────────────────────────── */

(function () {
	var savebar = document.querySelector( '[data-bn-space-settings-savebar]' );
	if ( ! savebar ) { return; }

	var root      = document.querySelector( '.bn-space-settings' );
	if ( ! root ) { return; }

	var forms     = root.querySelectorAll( 'form.bn-space-settings__form' );
	if ( ! forms.length ) { return; }

	function captureDefaults( form ) {
		var inputs = form.querySelectorAll( 'input, textarea, select' );
		for ( var i = 0; i < inputs.length; i++ ) {
			var el = inputs[ i ];
			if ( 'hidden' === el.type ) { continue; }
			if ( 'checkbox' === el.type || 'radio' === el.type ) {
				el.dataset.bnDefault = el.checked ? '1' : '0';
			} else {
				el.dataset.bnDefault = el.value || '';
			}
		}
	}

	// Capture each form's pristine values so Cancel can roll back without a
	// reload. Dirty-tracking, phase changes and submit are reactive now —
	// driven by the store's savebar* actions (data-wp-on--input/change/click in
	// the SSR markup), which set storeInstance.state.savebarPhase. This IIFE
	// only owns the pristine snapshot + the beforeunload guard.
	var editable = false;
	for ( var i = 0; i < forms.length; i++ ) {
		captureDefaults( forms[ i ] );
		// A read-only panel (Integrations for a moderator) has nothing to save.
		editable = editable || ! forms[ i ].hasAttribute( 'data-bn-readonly' );
	}
	storeInstance.state.savebarHasForm = editable;

	// If the page server-rendered with a success notice, flash "saved" briefly,
	// then settle back to idle — both via reactive state, no .hidden poke.
	if ( document.querySelector( '.bn-space-settings__notice[data-tone="success"]' ) ) {
		storeInstance.state.savebarPhase = 'saved';
		setTimeout( function () {
			if ( 'saved' === storeInstance.state.savebarPhase ) {
				storeInstance.state.savebarPhase = 'idle';
			}
		}, 2400 );
	}

	window.addEventListener( 'beforeunload', function ( event ) {
		var dirtyForm = bnSavebarDirtyForm;
		if ( dirtyForm && '1' !== dirtyForm.dataset.bnSubmitting && 'saving' !== storeInstance.state.savebarPhase ) {
			event.preventDefault();
			event.returnValue = '';
		}
	} );
})();

/* ──────────────────────────────────────────────────────────────────────────
 * Category level filter (create-space form + Space Settings → General).
 *
 * An owner can limit a category to main spaces or subspaces. Each option
 * carries data-level (both|main|sub); this hides the ones that do not fit the
 * form's current parent and re-checks when the parent changes. The category a
 * space already has stays offered at its own level (the server keeps it too).
 * SpaceService::resolve_category() is the real check; this only keeps the
 * form from offering a choice it would refuse.
 * ────────────────────────────────────────────────────────────────────────── */

(function () {
	var PARENT = '[name="parent_id"], [name="space_parent_id"]';

	function isSub( form ) {
		var parent = form ? form.querySelector( PARENT ) : null;
		return !! parent && parseInt( parent.value || '0', 10 ) > 0;
	}

	function sync( select ) {
		var sub         = isSub( select.closest( 'form' ) );
		var keepCurrent = String( sub ) === select.dataset.bnLevelAtLoad;
		var opts        = select.querySelectorAll( 'option[data-level]' );
		for ( var i = 0; i < opts.length; i++ ) {
			var level   = opts[ i ].getAttribute( 'data-level' );
			var allowed = 'both' === level || ( sub ? 'sub' : 'main' ) === level || ( keepCurrent && opts[ i ].defaultSelected );
			opts[ i ].hidden   = ! allowed;
			opts[ i ].disabled = ! allowed;
		}
		var chosen = select.options[ select.selectedIndex ];
		if ( chosen && chosen.disabled ) {
			select.value = '';
		}
	}

	var selects = document.querySelectorAll( 'select[data-bn-category-level]' );
	for ( var i = 0; i < selects.length; i++ ) {
		selects[ i ].dataset.bnLevelAtLoad = String( isSub( selects[ i ].closest( 'form' ) ) );
		sync( selects[ i ] );
	}

	// Create form: hide the types more open than the chosen parent (the server refuses them).
	function syncTypes( form ) {
		var select = form ? form.querySelector( 'select[data-bn-type-rank]' ) : null;
		var parent = form ? form.querySelector( PARENT ) : null;
		if ( ! select || ! parent ) { return; }
		var from = parent.options ? parent.options[ parent.selectedIndex ] : parent;
		var min  = parseInt( ( from && from.getAttribute( 'data-rank' ) ) || '0', 10 );
		var fits = null;
		for ( var i = 0; i < select.options.length; i++ ) {
			var opt = select.options[ i ];
			opt.hidden = opt.disabled = parseInt( opt.getAttribute( 'data-rank' ), 10 ) < min;
			if ( null === fits && ! opt.disabled ) { fits = i; }
		}
		if ( select.options[ select.selectedIndex ].disabled && null !== fits ) { select.selectedIndex = fits; }
		var hint = form.querySelector( '[data-bn-type-hint]' );
		if ( hint ) { hint.hidden = 0 === min; }
	}

	syncTypes( document.querySelector( '[data-bn-create-space-form]' ) );

	document.addEventListener( 'change', function ( event ) {
		var target = event.target;
		if ( ! target || ! target.matches || ! target.matches( PARENT ) ) { return; }
		var form   = target.closest( 'form' );
		syncTypes( form );
		var select = form ? form.querySelector( 'select[data-bn-category-level]' ) : null;
		if ( select ) { sync( select ); }
	} );
})();

/* ──────────────────────────────────────────────────────────────────────────
 * Space image uploaders (Space Settings → General): cover + icon (avatar).
 *
 * Front-end is 100% REST — no wp.media, no attachments. Picking a file POSTs
 * it directly (multipart) to:
 *   POST   /buddynext/v1/spaces/{id}/cover   (field `image`)
 *   POST   /buddynext/v1/spaces/{id}/avatar  (field `image`)
 * which store organized per-owner WebP variations via ImageStorageService and
 * persist the URL to bn_spaces. The endpoint saves immediately, so there is no
 * dependence on the General form's Save button (the cover URL was never part
 * of that PUT payload). DELETE on the same routes clears the image.
 * ────────────────────────────────────────────────────────────────────────── */

(function () {
	var generalForm = document.querySelector( '[data-bn-settings-general-form]' );
	var spaceId     = generalForm ? generalForm.getAttribute( 'data-space-id' ) : null;
	if ( ! spaceId ) { return; }

	// This IIFE runs outside the Interactivity store, so resolveNonce() can't
	// read ctx.restNonce and wpApiSettings isn't enqueued here — the form
	// carries a fresh wp_rest nonce we use for every cover/icon REST call.
	var imageNonce = ( generalForm.getAttribute( 'data-rest-nonce' ) ) || resolveNonce();

	// Brand colour: the picker is live only when "use a custom colour" is ticked,
	// so an owner never picks a colour the save then discards (an unticked save
	// stores ''). Owner-only is enforced server-side — when the checkbox itself is
	// disabled (a non-owner) we leave the picker's server-set disabled untouched.
	( function () {
		var enable = generalForm.querySelector( 'input[name="space_brand_color_enabled"]' );
		var picker = generalForm.querySelector( 'input[name="space_brand_color"]' );
		if ( ! enable || ! picker ) { return; }
		function syncBrandPicker() {
			if ( enable.disabled ) { return; }
			picker.disabled = ! enable.checked;
		}
		enable.addEventListener( 'change', syncBrandPicker );
		syncBrandPicker();
	}() );

	// A throwaway file input drives the OS picker; we never keep a value in it.
	// The accept list matches what REST takes for that kind: the icon (avatar)
	// accepts GIF, the cover does not (SpaceController::handle_space_image_upload).
	function pickFile( kind, onChosen ) {
		var picker = document.createElement( 'input' );
		picker.type   = 'file';
		picker.accept = 'avatar' === kind ? 'image/jpeg,image/png,image/webp,image/gif' : 'image/jpeg,image/png,image/webp';
		picker.style.display = 'none';
		picker.addEventListener( 'change', function () {
			var file = picker.files && picker.files[0];
			if ( file ) { onChosen( file ); }
			picker.remove();
		} );
		document.body.appendChild( picker );
		picker.click();
	}

	function uploadImage( kind, file, focal ) {
		var body = new FormData();
		body.append( 'image', file );
		// The cover carries an optional focal point (pan X/Y + zoom) from the
		// reposition modal, sent the same way the member cover does; the server
		// clamps and stores it. Absent focal = a plain, centred upload.
		if ( focal ) {
			body.append( 'focal_x', String( focal.x ) );
			body.append( 'focal_y', String( focal.y ) );
			body.append( 'focal_zoom', String( focal.zoom ) );
		}
		return restFetch( '/spaces/' + spaceId + '/' + kind, {
			method:  'POST',
			nonce:   imageNonce,
			body:    body,
			toastOnError: false,
		} );
	}

	function deleteImage( kind ) {
		return restFetch( '/spaces/' + spaceId + '/' + kind, {
			method:  'DELETE',
			nonce:   imageNonce,
			toastOnError: false,
		} );
	}

	/**
	 * Repaint the space header that sits at the top of the settings page.
	 *
	 * The upload handlers only ever refreshed the little preview inside the form,
	 * so the header kept the image it was rendered with and the change looked like
	 * it had not taken until you reloaded. The header is the thing the eye actually
	 * checks, so it is the thing that has to move.
	 *
	 * @param {string}       kind     'avatar' or 'cover'.
	 * @param {string}       url      New image URL (already cache-busted by the server),
	 *                                or '' when the image was removed.
	 * @param {HTMLElement=} fallback Optional <template> holding the markup to show when
	 *                                there is no image (the space's category icon). Without
	 *                                it a removal would leave the header an empty box until
	 *                                the next reload - swapping one stale-header bug for another.
	 */
	function paintSpaceHeader( kind, url, fallback, focal ) {
		var host = document.querySelector( 'avatar' === kind ? '.bn-sh-avatar' : '.bn-sh-cover' );
		if ( ! host ) { return; }

		if ( ! url ) {
			host.innerHTML = '';
			if ( fallback && fallback.content ) {
				host.appendChild( fallback.content.cloneNode( true ) );
			}
			host.classList.remove( 'has-image' );
			return;
		}

		var img = host.querySelector( 'img' );

		if ( ! img ) {
			host.innerHTML = '';
			img     = document.createElement( 'img' );
			img.alt = '';
			host.appendChild( img );
		}

		img.src = url;
		// Apply the cover's focal framing (pan + zoom) so the header matches the
		// public hero and the reposition modal exactly.
		if ( 'cover' === kind && focal ) {
			img.style.objectFit       = 'cover';
			img.style.objectPosition  = focal.x + '% ' + focal.y + '%';
			img.style.transform       = 'scale(' + focal.zoom + ')';
			img.style.transformOrigin = 'center';
		}
		host.classList.add( 'has-image' );
	}

	/* ── Cover ──────────────────────────────────────────────────────────── */
	(function () {
		var field = document.querySelector( '[data-bn-cover-field]' );
		if ( ! field ) { return; }

		var preview   = field.querySelector( '[data-bn-cover-preview]' );
		var input     = field.querySelector( '[data-bn-cover-input]' );
		var removeBtn = field.querySelector( '[data-bn-cover-remove]' );
		var uploadBtn = field.querySelector( '[data-bn-cover-upload]' );
		var repoBtn   = field.querySelector( '[data-bn-cover-reposition]' );
		var empty     = field.querySelector( '.bn-space-settings__cover-empty' );
		if ( ! preview ) { return; }

		// The cover as it is now, so Reposition opens on the picture and framing that are shown.
		var numAttr = function ( name, fallback ) { var n = parseFloat( preview.getAttribute( name ) ); return isFinite( n ) ? n : fallback; };
		var current = {
			url:   input ? input.value : '',
			focal: { x: numAttr( 'data-focal-x', 50 ), y: numAttr( 'data-focal-y', 50 ), zoom: numAttr( 'data-focal-zoom', 1 ) },
		};

		function paint( url, focal ) {
			if ( input ) { input.value = url || ''; }
			current.url   = url || '';
			current.focal = url && focal ? focal : { x: 50, y: 50, zoom: 1 };
			if ( repoBtn ) { repoBtn.hidden = ! url; }
			if ( url ) {
				preview.classList.add( 'has-image' );
				preview.style.backgroundImage    = "url('" + url.replace( /'/g, "\\'" ) + "')";
				// Reflect the focal framing on the drop-zone thumbnail: pan via
				// background-position, zoom via background-size (cover at 1x).
				if ( focal ) {
					preview.style.backgroundPosition = focal.x + '% ' + focal.y + '%';
					preview.style.backgroundSize     = focal.zoom > 1 ? ( focal.zoom * 100 ) + '%' : 'cover';
				} else {
					preview.style.backgroundSize     = 'cover';
					preview.style.backgroundPosition = 'center';
				}
				if ( empty ) { empty.hidden = true; }
				if ( removeBtn ) { removeBtn.hidden = false; }
			} else {
				preview.classList.remove( 'has-image' );
				preview.style.backgroundImage = '';
				if ( empty ) { empty.hidden = false; }
				if ( removeBtn ) { removeBtn.hidden = true; }
			}

			// Keep the page header cover in sync with the form preview so the change
			// is visible immediately, without a reload. The header markup carries an
			// <img> only when a cover is set (templates/spaces/settings.php).
			var headerCover = document.querySelector( '.bn-sh-cover' );
			if ( headerCover ) {
				var headerImg = headerCover.querySelector( 'img' );
				if ( url ) {
					if ( ! headerImg ) {
						headerImg = document.createElement( 'img' );
						headerImg.alt = '';
						headerImg.loading = 'lazy';
						headerCover.appendChild( headerImg );
					}
					headerImg.src = url;
					if ( focal ) {
						headerImg.style.objectFit       = 'cover';
						headerImg.style.objectPosition  = focal.x + '% ' + focal.y + '%';
						headerImg.style.transform       = 'scale(' + focal.zoom + ')';
						headerImg.style.transformOrigin = 'center';
					}
				} else if ( headerImg ) {
					headerImg.remove();
				}
			}
		}

		function choose() {
			pickFile( 'cover', function ( file ) {
				// Reposition first (drag to pan, scroll/slider to zoom) via the same
				// modal the member cover uses, then upload the image with the chosen
				// focal point. Cancelling the modal cancels the whole cover change -
				// nothing is uploaded.
				openCoverReposModal( file, t ).then( function ( focal ) {
					if ( ! focal ) { return; }
					preview.setAttribute( 'aria-busy', 'true' );
					uploadImage( 'cover', file, focal ).then( function ( res ) {
						if ( ! res.ok ) {
							// Surface the server's specific reason (image_too_large /
							// image_invalid_type / image_missing) rather than a generic failure.
							var msg = ( res.data && res.data.message ) ? res.data.message : t( 'couldNotUploadCover', 'Could not upload cover.' );
							return Promise.reject( new Error( msg ) );
						}
						return res.data;
					} ).then( function ( data ) {
						paint( data.cover_image_url || '', focal );
						paintSpaceHeader( 'cover', data.cover_image_url || '', undefined, focal );
						if ( window.bnToast ) { window.bnToast( t( 'coverUpdated', 'Cover updated' ), 'success' ); }
					} ).catch( function ( err ) {
						if ( window.bnToast ) { window.bnToast( ( err && err.message ) ? err.message : t( 'couldNotUploadCover', 'Could not upload cover.' ), 'danger' ); }
					} ).finally( function () {
						preview.removeAttribute( 'aria-busy' );
					} );
				} );
			} );
		}

		// Reposition the cover that is already set: same window, opened on the current picture and
		// framing. Apply saves the framing at once (no picture is re-uploaded); a failed save keeps
		// the window open with the reason and leaves the cover as it was.
		function reposition() {
			if ( ! current.url ) { return; }
			var header = document.querySelector( '.bn-sh-cover' );
			var box    = header ? header.getBoundingClientRect() : null;
			openCoverReposModal( current.url, t, {
				initial: current.focal,
				aspect:  box && box.height > 0 ? box.width / box.height : 0,
				onApply: function ( focal ) {
					var body = new FormData();
					body.append( 'focal_x', String( focal.x ) );
					body.append( 'focal_y', String( focal.y ) );
					body.append( 'focal_zoom', String( focal.zoom ) );
					return restFetch( '/spaces/' + spaceId + '/cover/position', {
						method: 'POST',
						nonce:  imageNonce,
						body:   body,
						toastOnError: false,
					} ).then( function ( res ) {
						if ( ! res.ok ) {
							throw new Error( ( res.data && res.data.message ) ? res.data.message : t( 'coverPositionFailed', 'Could not save the position. Try again.' ) );
						}
					} );
				},
			} ).then( function ( focal ) {
				if ( ! focal ) { return; }
				paint( current.url, focal );
				paintSpaceHeader( 'cover', current.url, undefined, focal );
				if ( window.bnToast ) { window.bnToast( t( 'coverPositionSaved', 'Cover position saved.' ), 'success' ); }
			} );
		}

		if ( uploadBtn ) { uploadBtn.addEventListener( 'click', function ( e ) { e.preventDefault(); choose(); } ); }
		if ( repoBtn )   { repoBtn.addEventListener( 'click', function ( e ) { e.preventDefault(); reposition(); } ); }

		preview.addEventListener( 'click', function ( e ) { e.preventDefault(); choose(); } );
		preview.addEventListener( 'keydown', function ( e ) {
			if ( 'Enter' === e.key || ' ' === e.key ) { e.preventDefault(); choose(); }
		} );

		if ( removeBtn ) {
			removeBtn.addEventListener( 'click', function ( e ) {
				e.preventDefault();
				removeBtn.disabled = true;
				deleteImage( 'cover' ).then( function ( res ) {
					if ( ! res.ok ) {
						var msg = ( res.data && res.data.message ) ? res.data.message : t( 'couldNotRemoveCover', 'Could not remove cover.' );
						return Promise.reject( new Error( msg ) );
					}
					paint( '' );
					paintSpaceHeader( 'cover', '' );
					if ( window.bnToast ) { window.bnToast( t( 'coverRemoved', 'Cover removed.' ), 'success' ); }
				} ).catch( function ( err ) {
					if ( window.bnToast ) { window.bnToast( ( err && err.message ) ? err.message : t( 'couldNotRemoveCover', 'Could not remove cover.' ), 'danger' ); }
				} ).finally( function () {
					removeBtn.disabled = false;
				} );
			} );
		}
	})();

	/* ── Icon (avatar) ──────────────────────────────────────────────────── */
	(function () {
		var btn = document.getElementById( 'bn_space_icon' );
		if ( ! btn ) { return; }
		var current   = document.querySelector( '.bn-space-settings__upload-current' );
		var removeBtn = document.querySelector( '[data-bn-icon-remove]' );
		var fallback  = document.querySelector( '.bn-space-settings__upload-fallback' );

		btn.addEventListener( 'click', function ( e ) {
			e.preventDefault();
			pickFile( 'avatar', function ( file ) {
				btn.disabled = true;
				var orig = btn.textContent;
				btn.textContent = t( 'uploading', 'Uploading…' );
				uploadImage( 'avatar', file ).then( function ( res ) {
					if ( ! res.ok ) {
						var msg = ( res.data && res.data.message ) ? res.data.message : t( 'couldNotUploadIcon', 'Could not upload icon.' );
						return Promise.reject( new Error( msg ) );
					}
					return res.data;
				} ).then( function ( data ) {
					if ( current && data.avatar_url ) {
						current.innerHTML = '';
						var img = document.createElement( 'img' );
						img.src = data.avatar_url;
						img.alt = '';
						current.appendChild( img );
					}
					// The header, not just the form preview — that is where the change is looked for.
					if ( data.avatar_url ) { paintSpaceHeader( 'avatar', data.avatar_url ); }
					if ( removeBtn ) { removeBtn.hidden = false; }
					if ( window.bnToast ) { window.bnToast( t( 'iconUpdated', 'Icon updated.' ), 'success' ); }
				} ).catch( function ( err ) {
					if ( window.bnToast ) { window.bnToast( ( err && err.message ) ? err.message : t( 'couldNotUploadIcon', 'Could not upload icon.' ), 'danger' ); }
				} ).finally( function () {
					btn.disabled = false;
					btn.textContent = orig;
				} );
			} );
		} );

		// Remove the uploaded icon and restore the category-icon fallback.
		if ( removeBtn ) {
			removeBtn.addEventListener( 'click', function ( e ) {
				e.preventDefault();
				removeBtn.disabled = true;
				deleteImage( 'avatar' ).then( function ( res ) {
					if ( ! res.ok ) {
						var msg = ( res.data && res.data.message ) ? res.data.message : t( 'couldNotRemoveIcon', 'Could not remove icon.' );
						return Promise.reject( new Error( msg ) );
					}
					if ( current ) {
						current.innerHTML = '';
						if ( fallback && fallback.content ) {
							current.appendChild( fallback.content.cloneNode( true ) );
						}
					}
					removeBtn.hidden = true;
					// Pass the fallback so the header shows the category icon again rather
					// than an empty box.
					paintSpaceHeader( 'avatar', '', fallback );
					if ( window.bnToast ) { window.bnToast( t( 'iconRemoved', 'Icon removed.' ), 'success' ); }
				} ).catch( function ( err ) {
					if ( window.bnToast ) { window.bnToast( ( err && err.message ) ? err.message : t( 'couldNotRemoveIcon', 'Could not remove icon.' ), 'danger' ); }
				} ).finally( function () {
					removeBtn.disabled = false;
				} );
			} );
		}
	})();
})();
