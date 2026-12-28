/**
 * BuddyNext post composer store.
 *
 * Split out of feed/store.js: registers buddynext/post-composer - compose,
 * schedule, polls, media upload, drafts (site slot + local buffer), link-preview detection and
 * the share-to-feed / ?compose= mention prefill. Loaded as a relative side-effect
 * import from feed/store.js, so it registers exactly where @buddynext/feed is
 * enqueued; the file moved, the loading did not.
 *
 * The site-timezone + field helpers it shares with the post-card and feed stores
 * live in ./shared.js (one module instance); the composer-only helpers and the
 * _mediaState / _linkPreviewState singletons stay here.
 *
 * @package BuddyNext
 */

import { store, getContext, getElement, withScope, withSyncEvent } from '@wordpress/interactivity';
import { bnToast } from '@buddynext/shell-dialog';
import { restError, restFetch , toastRestError } from '@buddynext/rest-client';
import { onNavReady } from '@buddynext/nav-init';
import { mediaPreview, mediaKind, uploadMedia, deleteMedia, validateMedia } from '@buddynext/upload-core';
import { t, fmt, bnShowPosted, clearField, autoResizeTextarea, toUtcSqlDatetime, siteNowInputValue, siteTzOffset } from '@buddynext/feed-shared';
import { bnClampPopoverToViewport } from '@buddynext/popover';

/* ── Post composer ───────────────────────────────────────────────────────── */

// Module-level media state — shared between native event handler and store actions.
// WP Interactivity API getContext() doesn't work in native addEventListener callbacks.
// `uploading` counts files still on their way up, so Post can wait for them
// instead of posting without them.
const _mediaState = { ids: [], previews: [], uploading: 0 };

// Mirror the in-flight count into the composer context (reactive) and drop the
// "wait for the upload" notice once nothing is left uploading.
function syncUploading( ctx ) {
	if ( ! ctx ) {
		return;
	}
	ctx.mediaUploading = _mediaState.uploading;
	if ( _mediaState.uploading <= 0 && ! ctx.documentUploading ) {
		ctx.waitNotice = false;
	}
}

// A human byte size for the document size-limit message. Integer units are
// enough here (the ceiling is always a round MB), so no decimals to localise.
function formatBytes( bytes ) {
	const n = Number( bytes ) || 0;
	if ( n >= 1073741824 ) { return Math.round( n / 1073741824 ) + ' GB'; }
	if ( n >= 1048576 ) { return Math.round( n / 1048576 ) + ' MB'; }
	if ( n >= 1024 ) { return Math.round( n / 1024 ) + ' KB'; }
	return n + ' B';
}

/**
 * Map a WPMediaVerse document-upload refusal to a member-facing line.
 *
 * The upload endpoint can answer with ~23 distinct WP_Error codes, and naming
 * all of them here would be a maintenance treadmill against a plugin we do not
 * version. So this names only the ones where MediaVerse's own wording gives the
 * member the WRONG IDEA, and lets the rest through — MV's message is specific
 * and already translated, which is better than a generic line of ours.
 *
 * Three groups earn a translation:
 *
 *   permission  - "try again" is the one instruction guaranteed not to work.
 *                 A refusal stays refused however many times you retry, and
 *                 telling someone otherwise wastes their time twice.
 *   server-fault - a failed insert or a failed store is OURS. Phrasing it like
 *                 the member did something wrong sends them hunting for a
 *                 problem with their file that does not exist.
 *   type        - "not allowed" (the owner disallowed it) and "unsupported"
 *                 (we cannot read it) are different facts with different
 *                 remedies, and were previously collapsed into one.
 *
 * The final fallback deliberately no longer promises a retry: new codes keep
 * arriving from a plugin we do not control, and "Please try again" is the wrong
 * default for a refusal.
 *
 * @param {string} code          WPMediaVerse error code.
 * @param {string} serverMessage MediaVerse's own message, already translated.
 * @return {string}
 */
function documentErrorMessage( code, serverMessage ) {
	switch ( code ) {
		case 'mvs_documents_unavailable':
			return t( 'documentsUnavailable', 'Documents are not available on your account.' );
		case 'mvs_document_too_large':
			return t( 'documentTooLargeServer', 'That document is over the size limit.' );
		case 'mvs_document_type_not_allowed':
			return t( 'documentTypeNotAllowed', 'That file type is not allowed here.' );
		case 'mvs_document_type_unsupported':
		case 'mvs_document_type_mismatch':
			return t( 'documentTypeUnsupported', 'That file type cannot be read, so it cannot be attached.' );
		case 'mvs_document_scan_failed':
			return t( 'documentScanFailed', 'That file could not be accepted.' );
		case 'mvs_documents_read_only':
			return t( 'documentsReadOnly', 'Document uploads are paused on this site right now. You can still view existing documents.' );

		// Permission. Retrying never helps, so the message must not suggest it.
		case 'mvs_document_forbidden':
		case 'mvs_document_unauthorized':
		case 'mvs_document_upload_forbidden':
		case 'mvs_document_drive_forbidden':
		case 'mvs_document_folder_forbidden':
			return t( 'documentNotPermitted', 'You do not have permission to add documents here.' );

		// Ours, not theirs.
		case 'mvs_document_insert_failed':
		case 'mvs_document_store_failed':
		case 'mvs_document_upload_failed':
			return t( 'documentServerFault', 'Something went wrong on our side and the document was not saved. Nothing you did caused this.' );
	}

	return serverMessage || t( 'documentUploadFailed', 'That document could not be uploaded.' );
}

// Inline SVG for a media KIND with no visual frame — a video whose poster could
// not be captured, or an audio file. Matches the icon set (play / music) rather
// than showing a broken <img>, mirroring the WPMediaVerse upload dialogs. viewBox
// 0 0 24 24, currentColor stroke so it inherits the tile's colour.
function bnMediaKindIconSvg( kind ) {
	const svg = document.createElementNS( 'http://www.w3.org/2000/svg', 'svg' );
	svg.setAttribute( 'viewBox', '0 0 24 24' );
	svg.setAttribute( 'width', '28' );
	svg.setAttribute( 'height', '28' );
	svg.setAttribute( 'aria-hidden', 'true' );
	const paths = 'audio' === kind
		? [ [ 'path', { d: 'M9 18V5l12-2v13', fill: 'none', stroke: 'currentColor', 'stroke-width': '2', 'stroke-linecap': 'round', 'stroke-linejoin': 'round' } ],
			[ 'circle', { cx: '6', cy: '18', r: '3', fill: 'none', stroke: 'currentColor', 'stroke-width': '2' } ],
			[ 'circle', { cx: '18', cy: '16', r: '3', fill: 'none', stroke: 'currentColor', 'stroke-width': '2' } ] ]
		: [ [ 'path', { d: 'M6 4l15 8-15 8V4z', fill: 'currentColor', stroke: 'none' } ] ];
	paths.forEach( ( [ tag, attrs ] ) => {
		const el = document.createElementNS( 'http://www.w3.org/2000/svg', tag );
		Object.keys( attrs ).forEach( ( k ) => el.setAttribute( k, attrs[ k ] ) );
		svg.appendChild( el );
	} );
	return svg;
}

/* ── Link preview detection ──────────────────────────────────────────────
 * As the user types, the first http(s) URL in the composer is detected and
 * its Open Graph card fetched (debounced) from buddynext/v1/link-preview.
 * The result is stored on the composer context so the preview card renders
 * and link_url/link_meta ride along in the submit payload. A dismissed URL
 * is remembered so it isn't re-fetched on the next keystroke.
 */
const _linkPreviewState = { url: '', dismissed: '', timer: null, pending: null, resolvePending: null };
const LINK_PREVIEW_DEBOUNCE_MS = 700;

/**
 * How long submit() will wait for an in-flight preview before posting without it.
 *
 * A member who pastes a link and posts immediately would otherwise beat the
 * debounced fetch and get a bare card that only fills in on the next page load.
 * Waiting briefly closes that gap without ever making the post depend on the
 * remote host: when the wait expires the post goes out regardless, and the
 * server-side queue resolves the preview afterwards.
 */
const LINK_PREVIEW_SUBMIT_WAIT_MS = 2500;

/**
 * Promise that settles when the in-flight preview fetch finishes, or null when
 * none is running. Re-armed by maybeDetectLink() on every new URL.
 *
 * @return {Promise|null} Pending preview promise.
 */
function pendingLinkPreview() {
	return _linkPreviewState.pending;
}

function armPendingPreview() {
	if ( _linkPreviewState.resolvePending ) {
		_linkPreviewState.resolvePending();
	}
	_linkPreviewState.pending = new Promise( ( resolve ) => {
		_linkPreviewState.resolvePending = resolve;
	} );
}

function settlePendingPreview() {
	if ( _linkPreviewState.resolvePending ) {
		_linkPreviewState.resolvePending();
		_linkPreviewState.resolvePending = null;
	}
	_linkPreviewState.pending = null;
}
const URL_RE = /(https?:\/\/[^\s<>"']+)/i;

function detectFirstUrl( text ) {
	const m = URL_RE.exec( String( text || '' ) );
	if ( ! m ) { return ''; }
	// Trim trailing punctuation that is unlikely to be part of the URL.
	return m[ 1 ].replace( /[.,;:!?)\]]+$/, '' );
}

function maybeDetectLink( ctx ) {
	// Respect the site-owner toggle exposed on the composer context.
	if ( ! ctx.linkPreviewEnabled ) { return; }

	const url = detectFirstUrl( ctx.content );

	// No URL anymore → clear any shown card (unless it was manually dismissed).
	if ( ! url ) {
		if ( ctx.linkUrl ) {
			ctx.linkUrl = ''; ctx.linkTitle = ''; ctx.linkDesc = ''; ctx.linkThumb = ''; ctx.linkMeta = null;
		}
		_linkPreviewState.url = '';
		settlePendingPreview();
		return;
	}

	// Same URL already previewed or explicitly dismissed → nothing to do.
	if ( url === ctx.linkUrl || url === _linkPreviewState.dismissed || url === _linkPreviewState.url ) {
		return;
	}

	_linkPreviewState.url = url;
	// Arm the gate BEFORE the debounce, not inside it: a member who pastes and
	// posts within the debounce window must still be waited for, and at that
	// point the fetch has not started yet.
	armPendingPreview();
	clearTimeout( _linkPreviewState.timer );
	// withScope() restores the Interactivity scope for a callback that runs from
	// a timer, outside the call stack — required for `ctx.*` writes to be seen
	// reactively.
	//
	// NOTE: this alone does NOT make the composer preview render. Confirmed
	// still broken with it in place: /link-preview returns 200 with full
	// title/description/thumbnail, and the card stays display:none with an empty
	// title. Root cause not yet identified — do not assume it is the scope.
	_linkPreviewState.timer = setTimeout( withScope( async () => {
		// Bail if the URL changed again during the debounce window.
		if ( detectFirstUrl( ctx.content ) !== url ) { settlePendingPreview(); return; }
		try {
			const res  = await restFetch(
				'/link-preview?url=' + encodeURIComponent( url ),
				{ nonce: ctx.restNonce, toastOnError: false }
			);
			if ( ! res.ok ) { return; }
			const data = res.data;
			// Only render a card if the URL is still the active one.
			if ( detectFirstUrl( ctx.content ) !== url ) { return; }
			ctx.linkUrl   = url;
			ctx.linkTitle = data.title || '';
			ctx.linkDesc  = data.description || '';
			ctx.linkThumb = data.thumbnail || '';
			ctx.linkMeta  = {
				title:       data.title || '',
				description: data.description || '',
				thumbnail:   data.thumbnail || '',
				thumb_w:     data.thumb_w || 0,
				thumb_h:     data.thumb_h || 0,
				sig:         data.sig || '',
			};
		} catch ( _e ) {
			// Network/preview failure degrades silently — the URL still posts as text.
		} finally {
			// Release submit()'s gate on every outcome, including the early
			// returns above. A gate that can be left armed would hold the member
			// on "Posting…" for the full wait on a failure — trading one stall
			// for a smaller one.
			settlePendingPreview();
		}
	} ), LINK_PREVIEW_DEBOUNCE_MS );
}

// Resolved at call time (not module-eval time) so the injected i18n dictionary —
// read from the buddynext/feed store further down — is already populated.
function privacyLabels() {
	return {
		public:        t( 'privacyPublic', 'Public' ),
		followers:     t( 'privacyFollowers', 'Followers' ),
		connections:   t( 'privacyConnections', 'Connections' ),
		members:       t( 'privacyMembers', 'Members only' ),
		private:       t( 'privacyPrivate', 'Only me' ),
		space_members: t( 'privacySpaceMembers', 'Space members' ),
	};
}

/**
 * Resolve the composer's audience selection into the server payload.
 *
 * 'members' (Members only) is a composer PSEUDO-audience: it means privacy=public
 * plus a members_only teaser flag, and the bn_posts.privacy ENUM has no 'members'.
 * Every send path must map it here instead of sending 'members' raw — the voice
 * submit and a restored draft used to send it raw, which the server truncated to
 * an empty privacy and destroyed the post's audience (card 10284912236 item 3).
 * The server normalises as a backstop; this keeps the two client send paths from
 * drifting apart again.
 *
 * @param {string} p Selected privacy value.
 * @return {{ privacy: string, membersOnly: boolean }}
 */
function audiencePayload( p ) {
	const isMembers = 'members' === p;
	return { privacy: isMembers ? 'public' : ( p || 'public' ), membersOnly: isMembers };
}

/* ── Composer drafts ──────────────────────────────────────────────────────
 * The member's drafts live on the site at /me/drafts, shared with the app: one per
 * place, and `spaceId` says which (0 = their own feed, home and profile alike).
 * A copy is kept in localStorage at `bn_composer_draft_{user_id}_{context}` as
 * the offline buffer; `synced: true` marks a copy the site has. Writes are
 * debounced 1.5s after the last keystroke. Publish or discard clears both.
 */

const DRAFT_DEBOUNCE_MS = 1500;
const _draftTimers      = new Map();
let   _draftStatusTimer = null;

/**
 * Where a composer lives: `space-{id}`, `home` or `profile`. Read from the server
 * context, never guessed from the URL. Empty means "unknown", and an unknown
 * context neither saves nor restores (fail closed, e.g. old cached HTML).
 *
 * @param {Object} ctx Composer context.
 * @return {string}
 */
function draftContext( ctx ) {
	const spaceId = parseInt( ctx && ctx.spaceId, 10 ) || 0;
	if ( spaceId > 0 ) {
		return 'space-' + spaceId;
	}
	const c = ctx && ctx.draftContext;
	return 'home' === c || 'profile' === c ? c : '';
}

function draftKey( userId, dctx ) {
	return 'bn_composer_draft_' + ( parseInt( userId, 10 ) || 0 ) + '_' + dctx;
}

function legacyDraftKey( userId ) {
	return 'bn_composer_draft_' + ( parseInt( userId, 10 ) || 0 );
}

/**
 * Read the draft written in this context. A draft saved before drafts were keyed
 * by context (1.1.2 / 1.3.0) lives at the bare per-user key and records
 * `spaceId`: > 0 belongs to that Space, 0 to the home feed. It is moved into its
 * own context key the first time that context reads it, so it restores once and
 * never elsewhere. Any other shape cannot be placed, so it is removed.
 */
function readDraft( userId, dctx ) {
	if ( ! dctx ) {
		return null;
	}
	try {
		const ls  = window.localStorage;
		const old = legacyDraftKey( userId );
		const raw = ls.getItem( old );
		if ( raw ) {
			let legacy = null;
			try { legacy = JSON.parse( raw ); } catch ( _e ) {}
			const sid  = legacy && Number.isInteger( legacy.spaceId ) && legacy.spaceId >= 0 ? legacy.spaceId : -1;
			const home = sid < 0 ? '' : ( sid > 0 ? 'space-' + sid : 'home' );
			if ( '' === home ) {
				ls.removeItem( old );
			} else if ( home === dctx && ! ls.getItem( draftKey( userId, dctx ) ) ) {
				ls.setItem( draftKey( userId, dctx ), raw );
				ls.removeItem( old );
			} else if ( home === dctx ) {
				ls.removeItem( old );
			}
		}
		const own = ls.getItem( draftKey( userId, dctx ) );
		return own ? JSON.parse( own ) : null;
	} catch ( _e ) {
		return null;
	}
}

function writeDraft( userId, dctx, payload ) {
	try {
		window.localStorage.setItem( draftKey( userId, dctx ), JSON.stringify( payload ) );
		return true;
	} catch ( _e ) {
		return false;
	}
}

function clearDraft( userId, dctx ) {
	if ( ! dctx ) {
		return;
	}
	try {
		window.localStorage.removeItem( draftKey( userId, dctx ) );
	} catch ( _e ) {}
}

/** The /me/drafts path for a composer's own place. */
function draftPath( dctx ) {
	return '/me/drafts?space_id=' + ( parseInt( dctx.replace( 'space-', '' ), 10 ) || 0 );
}

/**
 * Choose what a composer restores once the site draft for its place is known. The site
 * is the source. A local copy the site never got (saved offline) wins while it is newer,
 * and is pushed up. No site draft means it was published or discarded on another device,
 * so a copy the site had is dropped.
 *
 * @param {Object|null} local readDraft() result.
 * @param {Object|null} slot  Site draft payload ({} when empty).
 * @return {{draft:Object|null, push?:boolean, store?:boolean, drop?:boolean}}
 */
function pickDraft( local, slot ) {
	const own   = local && local.content ? local : null;
	const empty = ! slot || 'string' !== typeof slot.content || '' === slot.content.trim();
	const at    = ( d ) => parseInt( d && d.savedAt, 10 ) || 0;
	if ( own && ! own.synced && ( empty || at( own ) > at( slot ) ) ) {
		return { draft: own, push: true };
	}
	return empty ? { draft: null, drop: !! own } : { draft: slot, store: true };
}

// Last site write per composer, so a delete queues behind an in-flight save
// instead of racing it (a late save would bring a published draft back).
const _draftSync = new Map();

/**
 * Save the draft to the site and mark the local copy synced once it lands.
 *
 * @param {Object} ctx     Composer context.
 * @param {string} dctx    draftContext().
 * @param {Object} payload Draft payload.
 */
function pushDraft( ctx, dctx, payload ) {
	const userId = parseInt( ctx.userId, 10 );
	const key    = userId + ':' + dctx;
	const send   = Object.assign( {}, payload );
	delete send.synced;
	const p = ( _draftSync.get( key ) || Promise.resolve() ).then( () => restFetch( '/me/drafts', {
		method: 'POST',
		nonce:  ctx.restNonce,
		silent: true,
		body:   { payload: send },
	} ) ).then( ( res ) => {
		const cur = readDraft( userId, dctx );
		if ( res && res.ok && cur && cur.savedAt === payload.savedAt ) {
			writeDraft( userId, dctx, Object.assign( {}, payload, { synced: true } ) );
		}
	} ).catch( () => {} );
	_draftSync.set( key, p );
}

/**
 * Resolve once the member can see an element: filling the box while they read further
 * down grows it above them, which moves the posts under their finger.
 *
 * @param {Element|null} el Element.
 * @return {Promise<void>}
 */
function whenOnScreen( el ) {
	return new Promise( ( resolve ) => {
		if ( ! el || ! window.IntersectionObserver ) {
			resolve();
			return;
		}
		const seen = new IntersectionObserver( ( entries ) => {
			if ( entries.some( ( entry ) => entry.intersectionRatio >= 0.9 ) ) {
				seen.disconnect();
				resolve();
			}
		}, { threshold: 0.9 } );
		seen.observe( el );
	} );
}

/**
 * Clear this place's site draft after a publish or discard, when this composer saved
 * or restored one (hasDraft).
 *
 * @param {Object}  ctx      Composer context.
 * @param {string}  dctx     draftContext().
 * @param {boolean} hadDraft ctx.hasDraft before the reset.
 */
function dropSiteDraft( ctx, dctx, hadDraft ) {
	if ( ! hadDraft || ! dctx ) {
		return;
	}
	const key = parseInt( ctx.userId, 10 ) + ':' + dctx;
	const p   = ( _draftSync.get( key ) || Promise.resolve() ).then( () => restFetch( draftPath( dctx ), {
		method: 'DELETE',
		nonce:  ctx.restNonce,
		silent: true,
	} ) ).catch( () => {} );
	_draftSync.set( key, p );
}

function setDraftStatus( ctx, status, transient ) {
	if ( ! ctx ) {
		return;
	}
	ctx.draftStatus = status;
	if ( _draftStatusTimer ) {
		clearTimeout( _draftStatusTimer );
		_draftStatusTimer = null;
	}
	if ( transient ) {
		_draftStatusTimer = setTimeout( () => {
			ctx.draftStatus = '';
		}, 2000 );
	}
}

/**
 * The site timezone's name as the server reports it ("Asia/Kolkata" or "+05:30").
 *
 * @param {Object} ctx Composer context.
 * @return {string} Zone name.
 */
function tzWords( ctx ) {
	return ctx.tzName || '';
}

/** @param {string} sql UTC "Y-m-d H:i:s". @return {number} ms, or 0. */
function utcMs( sql ) {
	return sql ? new Date( sql.replace( ' ', 'T' ) + 'Z' ).getTime() || 0 : 0;
}

/** The one tool a post carries: 'document', 'poll', 'announcement' or ''. */
function carriedTool( ctx ) {
	if ( ( ctx.documentId || 0 ) > 0 || ctx.documentUploading ) { return 'document'; }
	return 'poll' === ctx.composerType || 'announcement' === ctx.composerType ? ctx.composerType : '';
}

/** Remove a preview tile and free the blob URL its audio player holds. */
function dropThumb( el ) {
	el.querySelectorAll( 'audio' ).forEach( ( a ) => { if ( 0 === a.src.indexOf( 'blob:' ) ) { URL.revokeObjectURL( a.src ); } } );
	el.remove();
}

function toolName( kind ) {
	return {
		poll:         t( 'toolPoll', 'poll' ),
		announcement: t( 'toolAnnouncement', 'announcement' ),
		document:     t( 'toolDocument', 'document' ),
	}[ kind ] || '';
}

/**
 * Ask before a tool replaces another. A post is a poll, an announcement or has a document,
 * never two: the composer used to close one silently and submit dropped the poll or the
 * announcement when a document was attached. Returns false (and opens the question) on a clash.
 *
 * @param {Object} ctx    Composer context.
 * @param {string} target Tool being opened.
 * @return {boolean} True when nothing is in the way.
 */
function toolFree( ctx, target ) {
	const cur = carriedTool( ctx );
	if ( cur && cur !== target ) {
		ctx.conflictTarget = target;
		return false;
	}
	ctx.conflictTarget = '';
	return true;
}

/**
 * A tile that stays in the attachment row for a file that could not be attached, until the member
 * removes it. A toast alone vanished and Post then published the text without the file, silently.
 *
 * @param {HTMLElement|null} area    The preview row.
 * @param {File}             file    The rejected file.
 * @param {string}           message Why it was rejected.
 * @return {void}
 */
function addFailedTile( area, file, message ) {
	if ( ! area ) { return; }
	area.hidden = false;
	const tile = document.createElement( 'div' );
	tile.className = 'bn-composer__media-failed';
	tile.setAttribute( 'role', 'alert' );
	const text = document.createElement( 'span' );
	text.className = 'bn-composer__media-failed-text';
	const name = document.createElement( 'b' );
	name.textContent = file.name || '';
	text.append( name, document.createTextNode( ' ' + message ) );
	const remove = document.createElement( 'button' );
	remove.type = 'button';
	remove.className = 'bn-modal__close bn-composer__media-failed-remove';
	remove.setAttribute( 'aria-label', fmt( t( 'removeFailedFile', 'Remove %s' ), file.name || '' ) );
	remove.textContent = '×';
	remove.addEventListener( 'click', () => {
		tile.remove();
		if ( ! area.children.length ) { area.hidden = true; }
	} );
	tile.append( text, remove );
	area.appendChild( tile );
}

/** @param {number} seconds Length. @return {string} m:ss */
function clock( seconds ) {
	const s = Math.max( 0, Math.round( seconds ) );
	return Math.floor( s / 60 ) + ':' + String( s % 60 ).padStart( 2, '0' );
}

const POLL_MAX_OPTIONS = 5;
const POLL_DAYS        = { '1d': 1, '3d': 3, '1w': 7 };

/**
 * Poll deadline as UTC "Y-m-d H:i:s" from the chosen duration ('' = no end).
 * Presets count from now, so the end is fresh at the moment the post is sent.
 *
 * @param {Object} ctx Composer context.
 * @return {string} UTC datetime or ''.
 */
function pollEndUtc( ctx ) {
	// Page cached before the update: its markup has no duration chips, only the date input.
	if ( undefined === ctx.pollDuration ) {
		const legacy = document.querySelector( '.bn-composer__poll-end-input' );
		return legacy && legacy.value ? toUtcSqlDatetime( legacy.value ) : '';
	}
	if ( 'custom' === ctx.pollDuration ) {
		return ctx.pollEndUtc || '';
	}
	const days = POLL_DAYS[ ctx.pollDuration ];
	return days ? new Date( Date.now() + days * 86400000 ).toISOString().slice( 0, 19 ).replace( 'T', ' ' ) : '';
}

/**
 * The poll end in words, in SITE time (the site offset applied to a UTC clock).
 *
 * @param {Object} ctx Composer context.
 * @return {string} Sentence for under the duration chips.
 */
function pollEndWords( ctx ) {
	if ( 'none' === ctx.pollDuration ) {
		return t( 'pollStaysOpen', 'The poll stays open.' );
	}
	const utc = pollEndUtc( ctx );
	if ( ! utc ) {
		return t( 'pollPickDate', 'Pick when voting closes.' );
	}
	const site = new Date( new Date( utc.replace( ' ', 'T' ) + 'Z' ).getTime() + siteTzOffset() * 1000 );
	const when = new Intl.DateTimeFormat( document.documentElement.lang || undefined, {
		weekday: 'short', day: 'numeric', month: 'short', hour: 'numeric', minute: '2-digit', timeZone: 'UTC',
	} ).format( site );
	/* translators: %s: date and time, e.g. "Tue, 8 Dec, 5:00 pm" */
	return t( 'pollVoteUntil', 'Members can vote until %1$s, site time (%2$s).' ).replace( '%1$s', when ).replace( '%2$s', tzWords( ctx ) );
}

/**
 * Count the filled poll options into the context (drives the Post button).
 *
 * @param {Object} ctx Composer context.
 * @return {void}
 */
function syncPollFilled( ctx ) {
	let filled = 0;
	document.querySelectorAll( '.bn-composer__poll-option' ).forEach( ( el ) => {
		if ( el.value.trim() && ! el.closest( '.bn-composer__poll-row' ).hidden ) { filled++; }
	} );
	ctx.pollFilled = filled;
	if ( filled >= 2 ) { ctx.pollError = ''; }
}

/**
 * Clear every composer sub-form — the context state AND the DOM inputs.
 *
 * The composer has three sub-forms (schedule, poll, announcement) and their
 * reset coverage had drifted apart. submit() cleared only the schedule; cancel()
 * cleared none of them beyond flipping composerType. That left two ways for a
 * post to inherit the previous one's settings:
 *
 *   - After posting a poll the panel stayed open with the old options and end
 *     date, so the next post silently reused them.
 *   - After cancelling, composerType went back to 'text' — which merely HIDES
 *     the poll and announcement panels — while the typed values sat in the DOM
 *     waiting to reappear the moment the panel was reopened.
 *
 * Clearing state is not enough on its own: the poll options and the three
 * date inputs are plain DOM, not bound to context (submit() reads the options
 * with querySelectorAll), so they have to be emptied explicitly.
 *
 * Everything lives here rather than inline at each call site, because the
 * inline version is exactly how this drifted: the schedule reset was added when
 * someone hit the bug with schedules, and poll and announcement kept it.
 *
 * @param {Object} ctx Interactivity context for the composer.
 * @return {void}
 */
function resetComposerSubForms( ctx ) {
	if ( ! ctx ) {
		return;
	}

	// Back to the default mode. This is what closes the poll and announcement
	// panels, both of which are shown by composerType.
	ctx.composerType = 'text';

	ctx.scheduleOpen          = false;
	ctx.scheduledAt           = '';
	ctx.announcementExpiresAt = '';

	ctx.pollRows     = 2;
	ctx.pollFilled   = 0;
	ctx.pollDuration = '3d';
	ctx.pollEndUtc   = '';
	ctx.pollError    = '';
	ctx.conflictTarget = '';

	ctx.membersOnly = false;
	ctx.addToStory  = false;

	// Clear any attached document so the next post starts empty.
	ctx.documentId        = 0;
	ctx.documentName      = '';
	ctx.documentUploading = false;

	document.querySelectorAll(
		'#bn-composer-schedule-at, #bn-composer-announce-expiry, #bn-composer-poll-end, .bn-composer__poll-option'
	).forEach( function ( el ) {
		el.value = '';
	} );
}

function scheduleDraftSave( ctx ) {
	const userId = parseInt( ctx.userId, 10 );
	if ( userId <= 0 ) {
		return;
	}
	const dctx = draftContext( ctx );
	if ( ! dctx ) {
		return;
	}
	const key = userId + ':' + dctx;
	if ( _draftTimers.has( key ) ) {
		clearTimeout( _draftTimers.get( key ) );
	}
	setDraftStatus( ctx, t( 'savingDraft', 'Saving draft…' ), false );
	const draftTimer = setTimeout( () => {
		/*
		 * The draft deliberately does NOT carry composerType.
		 *
		 * A draft exists to stop a member losing what they TYPED. The panel they
		 * happened to have open is not data: poll options and the announcement and
		 * schedule dates are plain DOM read at submit time (see
		 * resetComposerSubForms), so none of them are in this payload. Restoring
		 * composerType therefore restored an EMPTY poll -- a panel with none of the
		 * content that would have justified bringing it back.
		 *
		 * Worse, it could not be turned off. Only onInput() saves a draft, so
		 * togglePoll / toggleAnnouncement / openLink changed the live state without
		 * rewriting storage; the draft stayed pinned at whatever panel was open the
		 * last time the member typed, and restoreDraftsOnLoad re-applied it on every
		 * page load, on every surface that renders a composer -- the main feed and
		 * inside every space. One customer downgraded to escape it (Zoho #41288).
		 *
		 * Adding a save call to each toggle would have fixed the symptom and left
		 * the trap: the next panel someone adds forgets again, silently. Not storing
		 * it removes the whole class -- poll, announcement, link and photo at once --
		 * and existing poisoned drafts heal themselves on the next load, because the
		 * restore below no longer reads the field.
		 */
		// The link, poll and warning an app draft carries are not edited here; they
		// ride along so a web edit does not wipe what the member built in the app.
		const prev    = readDraft( userId, dctx ) || {};
		const payload = {
			content:      ctx.content || '',
			privacy:      ctx.privacy || 'public',
			spaceId:      ctx.spaceId || 0,
			savedAt:      Date.now(),
		};
		[ 'linkUrl', 'pollOptions', 'contentWarning', 'contentWarningType' ].forEach( ( k ) => {
			if ( undefined !== prev[ k ] ) {
				payload[ k ] = prev[ k ];
			}
		} );
		if ( ( payload.content || '' ).trim() === '' ) {
			// Empty content -> drop any stale draft instead of saving '' forever.
			clearDraft( userId, dctx );
			dropSiteDraft( ctx, dctx, ctx.hasDraft );
			ctx.hasDraft = false;
			setDraftStatus( ctx, '', false );
		} else {
			writeDraft( userId, dctx, payload );
			pushDraft( ctx, dctx, payload );
			ctx.hasDraft = true;
			setDraftStatus( ctx, t( 'draftSaved', 'Draft saved' ), true );
		}
		_draftTimers.delete( key );
	}, DRAFT_DEBOUNCE_MS );
	_draftTimers.set( key, draftTimer );
}

// "Share to feed" from a member profile lands on the feed with ?mention=<handle>.
// Captured once at module load (before any draft/hydration callback) so the
// prefill is order-independent and survives stripping the param from the URL.
let pendingMentionHandle = '';
try {
	const bnMentionParam = new URLSearchParams( window.location.search ).get( 'mention' );
	if ( bnMentionParam ) {
		pendingMentionHandle = bnMentionParam.replace( /^@+/, '' ).trim();
	}
} catch ( _e ) {}

// Restore drafts into composers on initial DOM load. Composers stamp the
// user_id into their data-wp-context so we don't have to query a separate
// global. Each composer is keyed by the user_id of the current viewer so
// switching accounts on the same browser keeps drafts isolated.
function restoreDraftsOnLoad() {
	// ?compose= deep-link target. Written by the mobile "Create post" nav item,
	// the hashtag "post with this tag" action, and the share/extras entry points,
	// but previously had no consumer (silent no-op). "1" = just open the composer;
	// any other value pre-fills that text (e.g. "#tag ").
	let composeParam = null;
	try { composeParam = new URLSearchParams( window.location.search ).get( 'compose' ); }
	catch ( _e ) { composeParam = null; }

	const composers = document.querySelectorAll( '[data-wp-interactive="buddynext/post-composer"]:not([data-bn-draft-wired])' );
	composers.forEach( ( el ) => {
		el.dataset.bnDraftWired = '1';
		let ctxData;
		try { ctxData = JSON.parse( el.getAttribute( 'data-wp-context' ) || '{}' ); }
		catch ( _e ) { return; }
		const userId = parseInt( ctxData.userId, 10 );
		if ( userId <= 0 ) {
			return;
		}

		const textarea = el.querySelector( '.bn-composer__prompt' );

		// Share-to-feed: open the main feed composer pre-filled with the
		// @mention and focused, so the member just adds their words and posts.
		// Takes precedence over any stored draft (the click is an explicit
		// fresh-post intent) and only targets the general feed composer, never
		// a space composer.
		if ( pendingMentionHandle && ( ctxData.spaceId === null || ctxData.spaceId === undefined ) ) {
			const prefill = '@' + pendingMentionHandle + ' ';
			if ( textarea ) {
				textarea.value = prefill;
			}
			ctxData.content = prefill;
			try { el.setAttribute( 'data-wp-context', JSON.stringify( ctxData ) ); }
			catch ( _e ) {}
			if ( textarea ) {
				window.requestAnimationFrame( () => {
					textarea.focus();
					try { textarea.setSelectionRange( prefill.length, prefill.length ); } catch ( _e ) {}
					textarea.scrollIntoView( { block: 'center' } );
				} );
			}
			return;
		}

		// ?compose= deep-link: open the general feed composer ready to type.
		// "?compose=1" focuses it; "?compose=<text>" pre-fills that text (the
		// hashtag "post with this tag" flow). General feed composer only, never
		// a space composer. Focus runs in rAF so it lands after the value is set.
		if ( composeParam !== null && ( ctxData.spaceId === null || ctxData.spaceId === undefined ) ) {
			const composePrefill = '1' === composeParam ? '' : composeParam;
			if ( composePrefill && textarea ) {
				textarea.value  = composePrefill;
				ctxData.content = composePrefill;
				try { el.setAttribute( 'data-wp-context', JSON.stringify( ctxData ) ); }
				catch ( _e ) {}
			}
			if ( textarea ) {
				window.requestAnimationFrame( () => {
					textarea.focus();
					const composeEnd = textarea.value.length;
					try { textarea.setSelectionRange( composeEnd, composeEnd ); } catch ( _e ) {}
					textarea.scrollIntoView( { block: 'center' } );
				} );
			}
			// A text prefill is an explicit "start this post" intent — skip the
			// draft restore so it isn't overwritten. A bare "?compose=1" falls
			// through so any saved draft is still restored under the focus.
			if ( composePrefill ) {
				return;
			}
		}

		const draft = readDraft( userId, draftContext( ctxData ) );
		if ( ! draft || ! draft.content ) {
			return;
		}
		// Pre-fill the textarea so the user sees their draft immediately,
		// even before WP Interactivity hydrates the store.
		if ( textarea ) {
			textarea.value = draft.content;
		}
		// Patch the data-wp-context JSON so the hydrated state matches.
		ctxData.content      = draft.content;
		// composerType is deliberately NOT restored -- see scheduleDraftSave().
		// A draft from before this change may still carry one; ignoring it here is
		// what heals those drafts without a migration.
		// Privacy is restored only because the draft is from this very context.
		ctxData.privacy      = draft.privacy || ctxData.privacy;
		ctxData.hasDraft     = true;
		ctxData.draftStatus  = t( 'draftRestored', 'Draft restored' );
		try { el.setAttribute( 'data-wp-context', JSON.stringify( ctxData ) ); }
		catch ( _e ) {}
	} );

	// Drop ?mention= from the URL so a refresh / shared link doesn't re-trigger
	// the prefill. The handle is already captured in pendingMentionHandle.
	if ( pendingMentionHandle ) {
		try {
			const url = new URL( window.location.href );
			url.searchParams.delete( 'mention' );
			window.history.replaceState( {}, '', url.toString() );
		} catch ( _e ) {}
	}

	// Drop ?compose= for the same reason — a refresh or shared link shouldn't
	// re-open/re-prefill the composer once it's been consumed.
	if ( composeParam !== null ) {
		try {
			const url = new URL( window.location.href );
			url.searchParams.delete( 'compose' );
			window.history.replaceState( {}, '', url.toString() );
		} catch ( _e ) {}
	}
}

onNavReady( restoreDraftsOnLoad );

const { state, actions } = store( 'buddynext/post-composer', {
	state: {
		get open() {
			try { return !! getContext().composerOpen; } catch ( _e ) { return false; }
		},
		get submitting() {
			try { return !! getContext().submitting; } catch ( _e ) { return false; }
		},
		get isPoll() {
			try { return getContext().composerType === 'poll'; } catch ( _e ) { return false; }
		},
		/** @deprecated 1.3.1, removal planned 1.5.0. Bind hidden to !state.isPoll. */
		get isNotPoll() {
			try { return getContext().composerType !== 'poll'; } catch ( _e ) { return true; }
		},
		get promptPlaceholder() {
			try {
				const ctx = getContext();
				return 'poll' === ctx.composerType ? t( 'pollQuestionPlaceholder', 'Ask your question…' ) : ctx.defaultPlaceholder;
			} catch ( _e ) { return ''; }
		},
		get submitDisabled() {
			try {
				const ctx = getContext();
				if ( ctx.submitting ) { return true; }
				if ( ctx.scheduleOpen && state.scheduleError ) { return true; }
				if ( 'announcement' === ctx.composerType && state.announceError ) { return true; }
				return 'poll' === ctx.composerType && ( ! ( ctx.content || '' ).trim() || ctx.pollFilled < 2 );
			} catch ( _e ) { return false; }
		},
		get pollRow3Shown() {
			try { return getContext().pollRows >= 3; } catch ( _e ) { return false; }
		},
		get pollRow4Shown() {
			try { return getContext().pollRows >= 4; } catch ( _e ) { return false; }
		},
		get pollRow5Shown() {
			try { return getContext().pollRows >= 5; } catch ( _e ) { return false; }
		},
		get pollFull() {
			try { return getContext().pollRows >= POLL_MAX_OPTIONS; } catch ( _e ) { return false; }
		},
		get pollAddLabel() {
			try {
				const left = POLL_MAX_OPTIONS - getContext().pollRows;
				return left < POLL_MAX_OPTIONS - 2
					? t( 'pollAddOptionLeft', 'Add option (%d left)' ).replace( '%d', String( left ) )
					: t( 'pollAddOption', 'Add option' );
			} catch ( _e ) { return ''; }
		},
		get pollChip_none() {
			try { return getContext().pollDuration === 'none' ? 'true' : 'false'; } catch ( _e ) { return 'false'; }
		},
		get pollChip_1d() {
			try { return getContext().pollDuration === '1d' ? 'true' : 'false'; } catch ( _e ) { return 'false'; }
		},
		get pollChip_3d() {
			try { return getContext().pollDuration === '3d' ? 'true' : 'false'; } catch ( _e ) { return 'false'; }
		},
		get pollChip_1w() {
			try { return getContext().pollDuration === '1w' ? 'true' : 'false'; } catch ( _e ) { return 'false'; }
		},
		get pollChip_custom() {
			try { return getContext().pollDuration === 'custom' ? 'true' : 'false'; } catch ( _e ) { return 'false'; }
		},
		get pollCustom() {
			try { return 'custom' === getContext().pollDuration; } catch ( _e ) { return false; }
		},
		get pollError() {
			try { return getContext().pollError || ''; } catch ( _e ) { return ''; }
		},
		get pollEndWords() {
			try { return pollEndWords( getContext() ); } catch ( _e ) { return ''; }
		},
		get scheduleError() {
			try {
				const ctx = getContext();
				if ( ctx.scheduleOpen && ctx.scheduleTried && ! ctx.scheduledAt ) { return t( 'schedulePickTime', 'Pick a date and time.' ); }
				const ms = utcMs( ctx.scheduledAt );
				return ms && ms < Date.now() - 60000 ? t( 'schedulePickFuture', 'Pick a time in the future.' ) : '';
			} catch ( _e ) { return ''; }
		},
		get scheduleInvalid() {
			try { return state.scheduleError ? 'true' : 'false'; } catch ( _e ) { return 'false'; }
		},
		get announceError() {
			try {
				const ctx = getContext();
				const exp = utcMs( ctx.announcementExpiresAt );
				return exp && exp <= Math.max( utcMs( ctx.scheduleOpen ? ctx.scheduledAt : '' ), Date.now() ) ? t( 'announceAfterPublish', 'Choose a time after the publish time.' ) : '';
			} catch ( _e ) { return ''; }
		},
		get announceInvalid() {
			try { return state.announceError ? 'true' : 'false'; } catch ( _e ) { return 'false'; }
		},
		get conflictText() {
			try {
				const ctx = getContext();
				if ( ! ctx.conflictTarget ) { return ''; }
				return t( 'toolConflict', 'A post can have a poll, an announcement or a document, not two of them. Remove the %1$s to add the %2$s?' )
					.replace( '%1$s', toolName( carriedTool( ctx ) ) ).replace( '%2$s', toolName( ctx.conflictTarget ) );
			} catch ( _e ) { return ''; }
		},
		get conflictKeep() {
			try { return t( 'toolKeep', 'Keep the %s' ).replace( '%s', toolName( carriedTool( getContext() ) ) ); } catch ( _e ) { return ''; }
		},
		get conflictSwitch() {
			try { return t( 'toolSwitch', 'Remove and add the %s' ).replace( '%s', toolName( getContext().conflictTarget ) ); } catch ( _e ) { return ''; }
		},
		get isScheduled() {
			try { return !! getContext().scheduleOpen; } catch ( _e ) { return false; }
		},
		/** @deprecated 1.3.1, removal planned 1.5.0. Bind hidden to !state.isScheduled. */
		get isNotScheduled() {
			try { return ! getContext().scheduleOpen; } catch ( _e ) { return true; }
		},
		get isAnnouncement() {
			try { return getContext().composerType === 'announcement'; } catch ( _e ) { return false; }
		},
		get membersOnly() {
			try { return !! getContext().membersOnly; } catch ( _e ) { return false; }
		},
		/** @deprecated 1.3.1, removal planned 1.5.0. Bind hidden to !state.isAnnouncement. */
		get isNotAnnouncement() {
			try { return getContext().composerType !== 'announcement'; } catch ( _e ) { return true; }
		},
		get privacyOpen() {
			try { return !! getContext().privacyOpen; } catch ( _e ) { return false; }
		},
		// Tools folded behind More on a phone that are switched on, so the button can say so.
		get moreActiveTools() {
			try {
				const ctx = getContext();
				return [
					ctx.composerType === 'poll' ? toolName( 'poll' ) : '',
					ctx.scheduleOpen ? t( 'toolSchedule', 'schedule' ) : '',
					ctx.composerType === 'announcement' ? toolName( 'announcement' ) : '',
					ctx.membersOnly ? t( 'toolMembersOnly', 'members only' ) : '',
				].filter( Boolean );
			} catch ( _e ) { return []; }
		},
		get moreActive() {
			try { return state.moreActiveTools.length > 0; } catch ( _e ) { return false; }
		},
		get moreLabel() {
			const base = t( 'moreTools', 'More tools' );
			try {
				const on = state.moreActiveTools;
				return on.length ? t( 'moreToolsOn', '%1$s, %2$s on' ).replace( '%1$s', base ).replace( '%2$s', on.join( ', ' ) ) : base;
			} catch ( _e ) { return base; }
		},
		get moreOpen() {
			try { return !! getContext().moreOpen; } catch ( _e ) { return false; }
		},
		get hasMedia() {
			try { return ( getContext().mediaIds || [] ).length > 0; } catch ( _e ) { return false; }
		},
		// "Also add to my story": home feed, stories on, an image or video
		// attached, and a Public audience (a story is public; a narrower post
		// must not widen who sees it). Not while the files wait for approval: a
		// held post never reaches the story.
		get canAddToStory() {
			try {
				const ctx = getContext();
				return !! ctx.storiesUrl && ! ctx.spaceId && 'public' === ctx.privacy && ! ctx.mediaHeld && ( ctx.mediaCount || 0 ) > 0;
			} catch ( _e ) { return false; }
		},
		// A file attached now waits for approval, so the post will wait too.
		get showsApprovalNote() {
			try { return !! getContext().mediaHeld && ( getContext().mediaCount || 0 ) > 0; } catch ( _e ) { return false; }
		},
		get mediaPreviews() {
			try { return getContext().mediaPreviews || []; } catch ( _e ) { return []; }
		},
		get hasDocument() {
			try { return ( getContext().documentId || 0 ) > 0; } catch ( _e ) { return false; }
		},
		get documentName() {
			try { return getContext().documentName || ''; } catch ( _e ) { return ''; }
		},
		get documentUploading() {
			try { return !! getContext().documentUploading; } catch ( _e ) { return false; }
		},
		get hasLinkPreview() {
			try { return !! ( getContext().linkUrl || '' ); } catch ( _e ) { return false; }
		},
		get hasLinkThumb() {
			try { return !! ( getContext().linkThumb || '' ); } catch ( _e ) { return false; }
		},
		get linkDomain() {
			try {
				const u = getContext().linkUrl || '';
				if ( ! u ) { return ''; }
				return new URL( u ).hostname.replace( /^www\./, '' );
			} catch ( _e ) { return ''; }
		},
		get errorMessage() {
			try { return getContext().errorMessage || ''; } catch ( _e ) { return ''; }
		},
		get waitNoticeText() {
			try {
				const ctx = getContext();
				if ( ! ctx.waitNotice ) { return ''; }
				return ( ctx.mediaUploading || 0 ) > 0
					? t( 'mediaStillUploading', 'Wait for the upload to finish, then post.' )
					: t( 'documentStillUploading', 'Wait for the document to finish uploading.' );
			} catch ( _e ) { return ''; }
		},
		get retryHidden() {
			// Hide the Retry button when there's no error, OR when the error is
			// non-retryable (e.g. a 403 — retrying can never succeed).
			try {
				const ctx = getContext();
				return ! ( ctx.errorMessage || '' ) || false === ctx.errorRetryable;
			} catch ( _e ) { return true; }
		},
		/** @deprecated 1.3.1, removal planned 1.5.0. Bind hidden to !state.errorMessage. */
		get hasNoError() {
			try { return ! ( getContext().errorMessage || '' ); } catch ( _e ) { return true; }
		},
		// Show-getters for the hidden binds: the template negates them once
		// (`!state.canRetry`), so a missing or stale store leaves the server's
		// hidden attribute in place instead of opening every panel.
		get canRetry() {
			return ! state.retryHidden;
		},
		get canResendVerify() {
			return ! state.resendVerifyHidden;
		},
		get resendVerifyHidden() {
			// Show the "Resend verification email" affordance only when the block
			// was specifically an unverified-email 403.
			try { return ! getContext().errorEmailUnverified; } catch ( _e ) { return true; }
		},
		/** @deprecated 1.3.1, removal planned 1.5.0. Bind hidden to !state.appealUrl. */
		get appealHidden() {
			// Show the appeal link only when the server said the block was a
			// suspension, which it signals by shipping the URL in the error data.
			try { return ! getContext().errorAppealUrl; } catch ( _e ) { return true; }
		},
		get appealUrl() {
			try { return getContext().errorAppealUrl || ''; } catch ( _e ) { return ''; }
		},
		get hasNoVoiceError() {
			try { return ! ( getContext().voiceError || '' ); } catch ( _e ) { return true; }
		},
		get voiceError() {
			try { return getContext().voiceError || ''; } catch ( _e ) { return ''; }
		},
		get privacyLabel() {
			try {
				const ctx = getContext();
				return privacyLabels()[ ctx.privacy ] || t( 'privacyPublic', 'Public' );
			} catch ( _e ) { return t( 'privacyPublic', 'Public' ); }
		},
		get isPrivacyPublic() {
			try { return getContext().privacy === 'public'; } catch ( _e ) { return false; }
		},
		get isPrivacyFollowers() {
			try { return getContext().privacy === 'followers'; } catch ( _e ) { return false; }
		},
		get isPrivacyConnections() {
			try { return getContext().privacy === 'connections'; } catch ( _e ) { return false; }
		},
		get isPrivacyMembers() {
			try { return getContext().privacy === 'members'; } catch ( _e ) { return false; }
		},
		get isPrivacyPrivate() {
			try { return getContext().privacy === 'private'; } catch ( _e ) { return false; }
		},
		get submitLabel() {
			try {
				const ctx = getContext();
				if ( ctx.submitting ) { return t( 'posting', 'Posting…' ); }
				return ctx.scheduleOpen ? t( 'schedule', 'Schedule' ) : t( 'post', 'Post' );
			} catch ( _e ) { return t( 'post', 'Post' ); }
		},
		/** @deprecated 1.3.1, removal planned 1.5.0. Bind hidden to !state.draftStatus and !state.hasDraft. */
		get draftStatusHidden() {
			try { return ! ( getContext().draftStatus || '' ); } catch ( _e ) { return true; }
		},
		get draftDiscardHidden() {
			try { return ! getContext().hasDraft; } catch ( _e ) { return true; }
		},
		get draftStatus() {
			try { return getContext().draftStatus || ''; } catch ( _e ) { return ''; }
		},
		get hasDraft() {
			try { return !! getContext().hasDraft; } catch ( _e ) { return false; }
		},
		// The draft row holds the timed status AND the discard button, so it stays while a draft exists.
		get draftRowVisible() {
			try {
				const ctx = getContext();
				return !! ( ctx.hasDraft || ctx.draftStatus );
			} catch ( _e ) { return false; }
		},
		get voiceSubmitLabel() {
			try { return getContext().submitting ? t( 'scheduling', 'Scheduling…' ) : t( 'scheduleRoom', 'Schedule room' ); } catch ( _e ) { return t( 'scheduleRoom', 'Schedule room' ); }
		},
		// Post / Article tabs (partials/composer.php). `mode` lives on the
		// .bn-composer-switch context only; nothing is remembered between visits.
		get isPostMode() {
			try { return 'article' !== getContext().mode; } catch ( _e ) { return true; }
		},
		get isArticleMode() {
			try { return 'article' === getContext().mode; } catch ( _e ) { return false; }
		},
		get postTabIndex() {
			return state.isPostMode ? 0 : -1;
		},
		get articleTabIndex() {
			return state.isArticleMode ? 0 : -1;
		},
	},
	actions: {
		/**
		 * Select the clicked Post / Article tab. Both are type="button", so this
		 * never submits anything, and the Post panel is only hidden, so its text,
		 * media and draft survive the switch.
		 *
		 * @param {MouseEvent} event Click on a [data-mode] tab.
		 */
		selectMode: withSyncEvent( function ( event ) {
			getContext().mode = 'article' === event.currentTarget.dataset.mode ? 'article' : 'post';
		} ),
		/**
		 * Tab-list keyboard: Left / Right move to the other tab (two tabs, so the
		 * direction is the same in RTL), Home selects Post, End selects Article.
		 * Selection follows focus, and focus moves to the newly selected tab.
		 *
		 * @param {KeyboardEvent} event Keydown on the tablist.
		 */
		switchKeydown: withSyncEvent( function ( event ) {
			if ( ! [ 'ArrowLeft', 'ArrowRight', 'Home', 'End' ].includes( event.key ) ) {
				return;
			}
			event.preventDefault();
			const ctx = getContext();
			let mode = 'article' === ctx.mode ? 'post' : 'article';
			if ( 'Home' === event.key ) {
				mode = 'post';
			} else if ( 'End' === event.key ) {
				mode = 'article';
			}
			ctx.mode = mode;
			const tab = getElement()?.ref?.querySelector( '[data-mode="' + mode + '"]' );
			if ( tab ) {
				tab.focus();
			}
		} ),
		open() {
			getContext().composerOpen = true;
		},
		openOnEnter( event ) {
			if ( event.key === 'Enter' || event.key === ' ' ) {
				getContext().composerOpen = true;
			}
		},
		openPhoto() {
			const ctx        = getContext();
			ctx.composerOpen = true;
			ctx.composerType = 'photo';
		},

		/**
		 * Trigger the hidden file input from a dedicated "add media" button.
		 * Separated from openPhoto() to avoid file picker firing on page load.
		 */
		pickMedia() {
			// Captured now, in the action's scope: the native change handler below
			// runs outside it, where getContext() is not available.
			const composerCtx = getContext();
			const composerEl = document.querySelector( '.bn-composer[data-wp-interactive="buddynext/post-composer"]' );
			const fileInput  = document.querySelector( '.bn-composer__file-input' );
			if ( ! fileInput || ! composerEl ) {
				return;
			}

			// Read REST config from the composer element's data-wp-context.
			const ctxData = JSON.parse( composerEl.getAttribute( 'data-wp-context' ) || '{}' );
			const nonce   = ctxData.restNonce || '';

			// Defensive guard: uploads route through WPMediaVerse. The Image button
			// is only rendered when the engine is active (server-side check in
			// composer.php), but if pickMedia is reached while disabled, degrade
			// gracefully instead of POSTing to a non-existent mvs/v1 route.
			if ( false === ctxData.mediaEnabled ) {
				bnToast( t( 'imageUploadsUnavailable', 'Image uploads are not available on this site.' ), { tone: 'info' } );
				return;
			}

			// Wire the change handler natively — WP Interactivity API directives
			// don't reliably fire on hidden inputs triggered via .click().
			if ( ! fileInput._bnWired ) {
				fileInput._bnWired = true;
				fileInput.addEventListener( 'change', async function () {
					const files     = fileInput.files;
					const MAX_MEDIA = Number( ctxData.mediaMaxCount );

					if ( ! files || ! files.length ) {
						return;
					}

					// Files still uploading count toward the limit too, or picking again
					// mid-upload could attach more than MAX_MEDIA.
					const remaining = MAX_MEDIA - _mediaState.ids.length - _mediaState.uploading;
					if ( remaining <= 0 ) {
						bnToast( fmt( t( 'maxImagesPerPost', 'You can attach at most %d files per post.' ), MAX_MEDIA ), { tone: 'info' } );
						return;
					}
					if ( files.length > remaining ) {
						bnToast(
							remaining === 1
								? t( 'oneMoreImage', 'Only 1 more file can be added.' )
								: fmt( t( 'moreImages', 'Only %d more files can be added.' ), remaining ),
							{ tone: 'info' }
						);
					}

					// Show preview area.
					const previewArea = document.querySelector( '.bn-composer__media-preview' );
					if ( previewArea ) {
						previewArea.hidden = false;
					}

					const uploadCount = Math.min( files.length, remaining );

					// Two passes. First every chosen file gets its tile at once ("Waiting"),
					// then they upload one at a time. Building and uploading each file in
					// turn showed only the first tile while it uploaded, so three videos
					// looked like one. The whole batch counts as in flight from here, so Post
					// waits for the last file (it used to slip through between files).
					_mediaState.uploading += uploadCount;
					syncUploading( composerCtx );
					const jobs = [];
					for ( let i = 0; i < uploadCount; i++ ) {
						const file = files[ i ];

						// Validate type + size client-side BEFORE the upload — the same
						// guard the media-gallery and album pickers already run. Without
						// it the composer streamed oversized/wrong-type files all the way
						// to the server before rejection (wasted bandwidth, no feedback).
						// The limit is the site's real ceiling (WPMediaVerse's configured
						// max, clamped to the server's own upload_max_filesize/post_max_size
						// — see WPMediaVerseBridge::media_max_bytes()), never a hardcoded
						// number: a hardcoded 64MB here used to reject files the server
						// would gladly have accepted.
						const maxSizeMB = Number( ctxData.mediaMaxMB ) || 0;
						const invalid = validateMedia( file, {
							maxSizeMB,
							badTypeMsg:  t( 'mediaBadType', 'Only images, video and audio can be attached.' ),
							tooLargeMsg: fmt( t( 'mediaTooLarge', 'File is larger than the %d MB allowed.' ), maxSizeMB ),
						} );
						if ( invalid ) {
							bnToast( invalid, { tone: 'danger' } );
							addFailedTile( previewArea, file, invalid );
							_mediaState.uploading--;
							syncUploading( composerCtx );
							continue;
						}

						// Shared upload core: one BuddyNext-owned, owner-gated path
						// (buddynext/v1/me/media) for every surface, plus a fast small
						// client preview so a large file never blanks the tile. The
						// engine REST is never called directly from the client.
						// mediaPreview() returns an image thumbnail OR a captured video
						// frame; '' for audio (and for a video whose frame can't be
						// grabbed), where we paint a kind icon instead of a broken <img>.
						const kind     = mediaKind( file );
						const thumbUrl = await mediaPreview( file );

						// Show the tile IMMEDIATELY with a spinner overlay, using the
						// local thumbnail — the member sees the image the instant they
						// pick it, with a clear in-flight state, instead of a blank gap
						// until the upload round-trip returns (the old code appended the
						// tile only AFTER the await). The tile is finalized (spinner
						// cleared, remove wired) on success, or removed on failure. Built
						// via DOM (not innerHTML) so a URL/id can never break out of an
						// attribute.
						let thumb       = null;
						let thumbRemove = null;
						let thumbImg    = null;
						if ( previewArea ) {
							thumb = document.createElement( 'div' );
							thumb.className = 'bn-composer__media-thumb is-uploading bn-composer__media-thumb--' + kind;
							// A visual poster (image thumb or captured video frame) renders
							// as an <img>; audio and un-grabbable video render a kind icon so
							// the tile is never a broken image. A video with a frame also
							// carries the --video class for the CSS play badge overlay.
							if ( thumbUrl ) {
								thumbImg = document.createElement( 'img' );
								thumbImg.src = thumbUrl;
								thumbImg.alt = '';
								thumbImg.width = 80;
								thumbImg.height = 80;
								thumbImg.loading = 'lazy';
								thumbImg.decoding = 'async';
								thumb.appendChild( thumbImg );
							} else {
								const icon = document.createElement( 'span' );
								icon.className = 'bn-composer__media-kind';
								icon.appendChild( bnMediaKindIconSvg( kind ) );
								thumb.appendChild( icon );
							}
							if ( 'audio' === kind ) {
								// A note icon alone says nothing: show the file name, its length and a player.
								const meta = document.createElement( 'span' );
								meta.className = 'bn-composer__media-audio';
								const label = document.createElement( 'span' );
								label.className = 'bn-composer__media-audio-name';
								label.textContent = file.name || '';
								const length = document.createElement( 'span' );
								length.className = 'bn-composer__media-audio-length';
								const player = document.createElement( 'audio' );
								player.controls = true;
								player.preload = 'metadata';
								player.src = URL.createObjectURL( file );
								player.setAttribute( 'aria-label', file.name || '' );
								player.addEventListener( 'loadedmetadata', () => {
									if ( isFinite( player.duration ) ) { length.textContent = clock( player.duration ); }
								} );
								meta.append( label, length, player );
								thumb.appendChild( meta );
							}
							const spinner = document.createElement( 'span' );
							spinner.className = 'bn-composer__media-spinner';
							spinner.setAttribute( 'aria-hidden', 'true' );
							spinner.hidden = true; // Shown when this file's upload starts.
							thumbRemove = document.createElement( 'button' );
							thumbRemove.className = 'bn-composer__media-remove';
							thumbRemove.type = 'button';
							thumbRemove.textContent = '×';
							// No removing until the upload lands and has a real media id.
							thumbRemove.hidden = true;
							// How much of the file has been sent. A large video takes a
							// while; a bare spinner made members think nothing was happening.
							const progress = document.createElement( 'span' );
							progress.className = 'bn-composer__media-progress';
							progress.setAttribute( 'role', 'progressbar' );
							progress.setAttribute( 'aria-label', fmt( t( 'uploadingFile', 'Uploading %s' ), file.name || '' ) );
							progress.setAttribute( 'aria-valuemin', '0' );
							progress.setAttribute( 'aria-valuemax', '100' );
							progress.setAttribute( 'aria-valuenow', '0' );
							progress.textContent = t( 'uploadWaiting', 'Waiting' );
							// The poster/icon is already appended above; add the overlays.
							thumb.append( spinner, progress, thumbRemove );
							previewArea.appendChild( thumb );
						}
						jobs.push( { file, kind, thumbUrl, thumb, thumbRemove, thumbImg } );
					}

					for ( const { file, kind, thumbUrl, thumb, thumbRemove, thumbImg } of jobs ) {
						const progressEl = thumb ? thumb.querySelector( '.bn-composer__media-progress' ) : null;
						if ( progressEl ) { progressEl.textContent = '0%'; }
						const spinnerEl = thumb ? thumb.querySelector( '.bn-composer__media-spinner' ) : null;
						if ( spinnerEl ) { spinnerEl.hidden = false; }
						let out;
						try {
						out = await uploadMedia( file, {
							nonce,
							onProgress: ( percent ) => {
								if ( progressEl ) {
									progressEl.textContent = percent + '%';
									progressEl.setAttribute( 'aria-valuenow', String( percent ) );
								}
							},
							// Stage every composer upload PRIVATE, whatever the privacy
							// picker currently says. The file lands before the member has
							// finished choosing an audience — and may never be posted at
							// all — so anything else publishes it during a decision that
							// has not been made. The bridge derives the real privacy from
							// the post on create and on edit
							// (WPMediaVerseBridge::on_post_privacy_changed), so a public
							// post still opens its own media; this only closes the window
							// in between, and the one an abandoned draft leaves open
							// forever.
							privacy: 'private',
							// Send the captured video frame so the feed uses the real
							// poster, not the engine's default film-strip fallback.
							thumbnail: ( 'video' === kind && thumbUrl ) ? thumbUrl : '',
							// The space this composer is posting into, so the engine files
							// the media on that space's drive. Without it the file lands on
							// the uploader's personal drive, where the post's space_members
							// privacy has nothing to resolve against. ctxData is the parsed
							// composer context from this scope (line 727) — a bare `ctx`
							// here is a ReferenceError that aborts the whole upload.
							spaceId: parseInt( ctxData.spaceId, 10 ) || 0,
						} );
						} finally {
							_mediaState.uploading--;
							syncUploading( composerCtx );
						}

						if ( out.ok ) {
							const mediaId = out.mediaId;
							const preview = thumbUrl || out.thumb || '';

							_mediaState.ids.push( mediaId );
							_mediaState.previews.push( { id: mediaId, url: preview, name: file.name } );
							composerCtx.mediaHeld = composerCtx.mediaHeld || out.held;
							// _mediaState is not reactive; this count is what the
							// "Also add to my story" row reads.
							composerCtx.mediaCount = _mediaState.ids.length;

							// Finalize the tile: clear the uploading state and wire the
							// remove button now that a real media id exists.
							if ( thumb ) {
								thumb.classList.remove( 'is-uploading' );
								thumb.dataset.mediaId = mediaId;
								const spin = thumb.querySelector( '.bn-composer__media-spinner' );
								if ( spin ) { spin.remove(); }
								if ( progressEl ) { progressEl.remove(); }
								// If we showed a kind icon (no client frame - audio, or a
								// video whose frame we could not grab) but the engine
								// produced a real poster, upgrade the tile to that image.
								if ( ! thumbImg && out.thumb ) {
									const kindEl = thumb.querySelector( '.bn-composer__media-kind' );
									if ( kindEl ) { kindEl.remove(); }
									const posterImg = document.createElement( 'img' );
									posterImg.src = out.thumb;
									posterImg.alt = '';
									posterImg.width = 80;
									posterImg.height = 80;
									posterImg.loading = 'lazy';
									posterImg.decoding = 'async';
									thumb.insertBefore( posterImg, thumb.firstChild );
								}
								if ( thumbRemove ) {
									thumbRemove.hidden = false;
									thumbRemove.dataset.mediaId = mediaId;
									thumbRemove.addEventListener( 'click', function () {
										_mediaState.ids = _mediaState.ids.filter( ( id ) => id !== mediaId );
										_mediaState.previews = _mediaState.previews.filter( ( p ) => p.id !== mediaId );
										composerCtx.mediaCount = _mediaState.ids.length;
										dropThumb( thumb );
										if ( ! _mediaState.ids.length && previewArea && ! previewArea.querySelector( '.bn-composer__media-failed' ) ) {
											previewArea.hidden = true;
										}
										// Delete the already-uploaded file so removing the preview
										// doesn't orphan it on the server (best-effort).
										deleteMedia( mediaId, nonce );
									} );
								}
							}
						} else {
							// Upload failed: drop the placeholder tile so a broken image
							// is not left behind, then surface why.
							if ( thumb ) {
								dropThumb( thumb );
							}
							// Surface the real status. 404 = media engine inactive.
							// eslint-disable-next-line no-console
							console.error( '[BuddyNext] Media upload failed:', out.status );
							const failMsg = 404 === out.status
								? t( 'mediaEngineInactive', 'Image uploads are unavailable (media engine not active).' )
								: fmt( t( 'uploadFailedError', 'Could not upload %s (error %d).' ), ( file.name || t( 'image', 'image' ) ), out.status || 0 );
							bnToast( failMsg, { tone: 'danger' } );
							addFailedTile( previewArea, file, failMsg );
						}
					}

					fileInput.value = '';
				} );
			}

			fileInput.click();
		},

		removeMedia( event ) {
			const ctx     = getContext();
			const btn     = event.target.closest( '[data-media-id]' );
			const mediaId = btn ? parseInt( btn.dataset.mediaId, 10 ) : 0;
			if ( ! mediaId ) {
				return;
			}
			ctx.mediaIds     = ( ctx.mediaIds || [] ).filter( ( id ) => id !== mediaId );
			ctx.mediaPreviews = ( ctx.mediaPreviews || [] ).filter( ( p ) => p.id !== mediaId );
			_mediaState.ids      = _mediaState.ids.filter( ( id ) => id !== mediaId );
			_mediaState.previews = _mediaState.previews.filter( ( p ) => p.id !== mediaId );
			ctx.mediaCount       = _mediaState.ids.length;
			// Delete the orphaned upload from the server (best-effort, BN endpoint).
			deleteMedia( mediaId, ctx.restNonce );
		},
		/**
		 * Attach a document. Uploads straight to WPMediaVerse's document endpoint
		 * (not BN's /me/media) and keeps only the returned id — the feed card is
		 * resolved per-viewer, so the composer never holds a title it might render
		 * to the wrong audience. One document per post.
		 */
		pickDocument() {
			if ( ! toolFree( getContext(), 'document' ) ) { return; }
			const composerEl = document.querySelector( '.bn-composer[data-wp-interactive="buddynext/post-composer"]' );
			const docInput   = document.querySelector( '.bn-composer__doc-input' );
			if ( ! docInput || ! composerEl ) {
				return;
			}
			const ctxData = JSON.parse( composerEl.getAttribute( 'data-wp-context' ) || '{}' );
			if ( false === ctxData.docEnabled ) {
				bnToast( t( 'documentsUnavailable', 'Documents are not available on your account.' ), { tone: 'info' } );
				return;
			}
			const nonce   = ctxData.restNonce || '';
			const maxSize = ctxData.docMaxSize || 0;
			// The document route's address comes from the server (rest_url), not from
			// rewriting BuddyNext's own REST root, which broke as soon as either
			// plugin's namespace or the permalink shape differed.
			const uploadUrl = String( ctxData.docUploadUrl || '' );
			if ( ! uploadUrl ) {
				bnToast( t( 'documentsUnavailable', 'Documents are not available on your account.' ), { tone: 'info' } );
				return;
			}

			if ( ! docInput._bnWired ) {
				docInput._bnWired = true;
				// withScope restores the Interactivity scope so getContext() works
				// inside this native change handler (it does not otherwise).
				docInput.addEventListener( 'change', withScope( async function () {
					const file = docInput.files && docInput.files[ 0 ];
					if ( ! file ) {
						return;
					}
					if ( maxSize > 0 && file.size > maxSize ) {
						bnToast( fmt( t( 'documentTooLarge', 'That document is over the %s limit.' ), formatBytes( maxSize ) ), { tone: 'info' } );
						docInput.value = '';
						return;
					}

					const ctx = getContext();
					ctx.documentUploading = true;
					ctx.documentName      = file.name;
					ctx.documentId        = 0;

					try {
						const fd = new FormData();
						fd.append( 'file', file );
						const res  = await fetch( uploadUrl, {
							method: 'POST',
							credentials: 'same-origin',
							headers: { 'X-WP-Nonce': nonce },
							body: fd,
						} );
						const data = await res.json().catch( () => ( {} ) );

						if ( res.ok && data && data.id ) {
							ctx.documentId   = data.id;
							ctx.documentName = data.title || file.name;
						} else {
							ctx.documentId   = 0;
							ctx.documentName = '';
							bnToast( documentErrorMessage( data && data.code, data && data.message ), { tone: 'error' } );
						}
					} catch ( _e ) {
						ctx.documentId   = 0;
						ctx.documentName = '';
						bnToast( t( 'documentUploadFailed', 'That document could not be uploaded. Try again.' ), { tone: 'error' } );
					} finally {
						ctx.documentUploading = false;
						docInput.value        = '';
						syncUploading( ctx );
					}
				} ) );
			}
			docInput.click();
		},
		removeDocument() {
			const ctx             = getContext();
			ctx.documentId        = 0;
			ctx.documentName      = '';
			ctx.documentUploading = false;
		},
		togglePoll() {
			const ctx        = getContext();
			ctx.composerOpen = true;
			if ( 'poll' !== ctx.composerType && ! toolFree( ctx, 'poll' ) ) { return; }
			ctx.composerType = ctx.composerType === 'poll' ? 'text' : 'poll';
			syncPollFilled( ctx );
		},
		onPollOption() {
			syncPollFilled( getContext() );
		},
		checkPollOptions() {
			const ctx = getContext();
			syncPollFilled( ctx );
			// Someone started the poll but has only one option: say so beside the fields.
			ctx.pollError = 1 === ctx.pollFilled ? t( 'pollSecondOption', 'Add a second option.' ) : ctx.pollError;
		},
		addPollOption() {
			const ctx = getContext();
			if ( ctx.pollRows >= POLL_MAX_OPTIONS ) { return; }
			ctx.pollRows++;
			const row = document.querySelector( '.bn-composer__poll-row[data-row="' + ctx.pollRows + '"] .bn-composer__poll-option' );
			if ( row ) { row.focus(); }
		},
		removePollOption: withSyncEvent( function ( event ) {
			const ctx    = getContext();
			const rows   = Array.prototype.slice.call( document.querySelectorAll( '.bn-composer__poll-row' ) );
			const at     = rows.indexOf( event.currentTarget.closest( '.bn-composer__poll-row' ) );
			const values = rows.map( ( r ) => r.querySelector( '.bn-composer__poll-option' ).value );
			values.splice( at, 1 );
			values.push( '' );
			rows.forEach( ( r, i ) => { r.querySelector( '.bn-composer__poll-option' ).value = values[ i ]; } );
			ctx.pollRows = Math.max( 2, ctx.pollRows - 1 );
			syncPollFilled( ctx );
		} ),
		setPollDuration: withSyncEvent( function ( event ) {
			const ctx        = getContext();
			ctx.pollDuration = event.currentTarget.dataset.duration;
			ctx.pollError    = ctx.pollFilled >= 2 || 1 !== ctx.pollFilled ? '' : ctx.pollError;
			if ( 'custom' === ctx.pollDuration ) {
				const input = document.querySelector( '.bn-composer__poll-end-input' );
				if ( input ) { input.min = siteNowInputValue(); input.focus(); }
			}
		} ),
		onPollEnd( event ) {
			const ctx = getContext();
			const utc = toUtcSqlDatetime( event.target.value );
			const ms  = utc ? new Date( utc.replace( ' ', 'T' ) + 'Z' ).getTime() : 0;
			if ( utc && ms <= Date.now() ) {
				ctx.pollEndUtc = '';
				ctx.pollError  = t( 'pollEndPast', 'Pick a poll end time in the future.' );
				return;
			}
			ctx.pollEndUtc = utc;
			ctx.pollError  = '';
		},
		dismissConflict() {
			getContext().conflictTarget = '';
		},
		confirmConflict() {
			const ctx    = getContext();
			const target = ctx.conflictTarget;
			const cur    = carriedTool( ctx );
			ctx.conflictTarget = '';
			if ( 'document' === cur ) {
				actions.removeDocument();
			} else if ( 'poll' === cur || 'announcement' === cur ) {
				ctx.composerType = 'text';
				ctx.announcementExpiresAt = '';
				document.querySelectorAll( '.bn-composer__poll-option, #bn-composer-announce-expiry, #bn-composer-poll-end' ).forEach( ( el ) => { el.value = ''; } );
				ctx.pollRows = 2; ctx.pollFilled = 0; ctx.pollError = ''; ctx.pollDuration = '3d'; ctx.pollEndUtc = '';
			}
			if ( 'poll' === target ) { actions.togglePoll(); }
			else if ( 'announcement' === target ) { actions.toggleAnnouncement(); }
			else if ( 'document' === target ) { actions.pickDocument(); }
		},
		toggleSchedule() {
			const ctx          = getContext();
			ctx.composerOpen   = true;
			ctx.scheduleOpen   = ! ctx.scheduleOpen;
			ctx.scheduleTried  = false;
			if ( ctx.scheduleOpen ) {
				const when = document.querySelector( '#bn-composer-schedule-at' );
				if ( when ) { when.min = siteNowInputValue(); }
			}
			// Clear any chosen datetime when the affordance is closed so a
			// re-opened-then-cancelled composer never silently schedules.
			if ( ! ctx.scheduleOpen ) {
				ctx.scheduledAt = '';
				const input = document.querySelector( '.bn-composer__schedule-input' );
				if ( input ) { input.value = ''; }
			}
		},
		setScheduledAt( event ) {
			// <input type="datetime-local"> yields local wall-clock time with no
			// zone (e.g. "2026-06-01T14:30"). Convert to a UTC "Y-m-d H:i:s"
			// string — the format the Free PostService / Pro integration expect.
			const ctx = getContext();
			const raw = ( event && event.target && event.target.value ) || '';
			ctx.scheduledAt = raw ? toUtcSqlDatetime( raw ) : '';
		},
		openLink() {
			const ctx        = getContext();
			ctx.composerOpen = true;
			ctx.composerType = 'link';
		},
		toggleAnnouncement() {
			const ctx        = getContext();
			ctx.composerOpen = true;
			if ( 'announcement' !== ctx.composerType && ! toolFree( ctx, 'announcement' ) ) { return; }
			ctx.composerType = ctx.composerType === 'announcement' ? 'text' : 'announcement';
			if ( ctx.composerType !== 'announcement' ) {
				ctx.announcementExpiresAt = '';
				const input = document.querySelector( '#bn-composer-announce-expiry' );
				if ( input ) { input.value = ''; }
			}
		},
		setAnnouncementExpiry( event ) {
			// <input type="datetime-local"> → UTC "Y-m-d H:i:s" (what PostService expects).
			const ctx = getContext();
			const raw = ( event && event.target && event.target.value ) || '';
			ctx.announcementExpiresAt = raw ? toUtcSqlDatetime( raw ) : '';
		},
		toggleMembersOnly() {
			const ctx       = getContext();
			ctx.membersOnly = ! ctx.membersOnly;
		},
		onInput( event ) {
			const ctx     = getContext();
			ctx.content   = event.target.value;
			// The member is fixing the thing the error complained about — retract
			// the banner as they type, don't leave it up until the next Post click.
			if ( ctx.errorMessage ) {
				ctx.errorMessage   = '';
				ctx.errorAppealUrl = '';
				ctx.errorRetryable = true;
			}
			autoResizeTextarea( event.target );
			scheduleDraftSave( ctx );
			maybeDetectLink( ctx );
		},
		removeLinkPreview() {
			const ctx = getContext();
			// User dismissed the card — clear it and remember the URL so we don't
			// immediately re-fetch the same link on the next keystroke.
			_linkPreviewState.dismissed = ctx.linkUrl || '';
			ctx.linkUrl   = '';
			ctx.linkTitle = '';
			ctx.linkDesc  = '';
			ctx.linkThumb = '';
			ctx.linkMeta  = null;
		},
		discardDraft() {
			const ctx = getContext();
			const userId = parseInt( ctx.userId, 10 );
			if ( userId > 0 ) {
				const dctx = draftContext( ctx );
				if ( _draftTimers.has( userId + ':' + dctx ) ) {
					clearTimeout( _draftTimers.get( userId + ':' + dctx ) );
					_draftTimers.delete( userId + ':' + dctx );
				}
				clearDraft( userId, dctx );
				dropSiteDraft( ctx, dctx, ctx.hasDraft );
			}
			ctx.content     = '';
			ctx.hasDraft    = false;
			setDraftStatus( ctx, '', false );
			const textarea = document.querySelector( '[data-wp-interactive="buddynext/post-composer"] .bn-composer__prompt' );
			if ( textarea ) {
				clearField( textarea );
				autoResizeTextarea( textarea );
			}
		},
		* submit() {
			const ctx     = getContext();
			// This composer only: a second one on the page must not block (or be blocked by) it.
			const root    = getElement()?.ref?.closest( '[data-wp-interactive="buddynext/post-composer"]' ) || document;
			const content = ( ctx.content || '' ).trim();
			// Already submitting: swallow the repeat click, no message.
			if ( ctx.submitting ) {
				return;
			}
			// A photo, video or document still on its way up has no id yet, so
			// posting now would publish without it (or call the post empty). Say so
			// as a neutral notice, not an error; it clears itself when the last
			// upload lands (see clearWaitNotice()).
			if ( _mediaState.uploading > 0 || ctx.documentUploading ) {
				ctx.errorMessage = '';
				ctx.waitNotice   = true;
				return;
			}
			// A file that did not attach stays visible in the row. Posting now would publish the text
			// alone with no word of it, so stop and say what to do.
			if ( root.querySelector( '.bn-composer__media-failed' ) ) {
				ctx.errorMessage   = t( 'failedFileBlocksPost', 'A file did not attach. Remove it, or add it again, before you post.' );
				ctx.errorRetryable = false;
				ctx.submitting     = false;
				return;
			}
			// Allow media-only posts, but an empty composer (no text AND no attached
			// media) must not silently no-op — surface a validation message so the
			// member gets feedback, mirroring the poll-options check below. For a
			// poll the "title" the tester expects is the main question textarea.
			if ( ! content && ! _mediaState.ids.length && ! ( ( ctx.documentId || 0 ) > 0 ) ) {
				ctx.errorMessage   = 'poll' === ctx.composerType
					? t( 'pollNeedsQuestion', 'Add a question for your poll.' )
					: t( 'composerEmpty', 'Write something to share.' );
				ctx.errorRetryable = false;
				return;
			}
			// Scheduling with no time picked: say so by the field, which clears itself once one is picked.
			if ( ctx.scheduleOpen && ! ctx.scheduledAt ) {
				ctx.scheduleTried = true;
				root.querySelector( '.bn-composer__schedule-input' )?.focus();
				return;
			}
			ctx.errorMessage = '';
			ctx.errorAppealUrl = '';
			ctx.errorRetryable = true;
			ctx.submitting   = true;

			// The member pasted a link and hit Post before the debounced preview
			// fetch resolved. Wait for it — briefly — so the card posts complete
			// instead of appearing bare and filling in on the next page load.
			//
			// The wait is capped and the post goes out either way: the server
			// queues the scrape when link_meta is empty, so the preview still
			// arrives, just later. Nothing here can make posting depend on the
			// remote host answering — that was the original defect.
			if ( ctx.linkPreviewEnabled && ! ctx.linkMeta && detectFirstUrl( content ) ) {
				const inFlight = pendingLinkPreview();
				if ( inFlight ) {
					yield Promise.race( [
						inFlight,
						new Promise( ( resolve ) => setTimeout( resolve, LINK_PREVIEW_SUBMIT_WAIT_MS ) ),
					] );
				}
			}

			// "Members only" is folded into the audience list (main feed) as a fifth
			// option: it is a paywall on top of PUBLIC visibility (publicly listed,
			// non-members see a teaser), not a distinct visibility scope. audiencePayload()
			// maps the selection back to privacy=public + members_only for the server,
			// which still takes the two fields separately — the SAME helper the voice
			// path uses, so the two cannot drift (card 10284912236 item 3).
			const audience         = audiencePayload( ctx.privacy );
			const isMembersAudience = audience.membersOnly;

			// Collect poll options and media attachments.
			const body = {
				content,
				privacy: audience.privacy,
				type:    ctx.composerType || 'text',
			};

			// When the composer is rendered inside a space, post INTO that space —
			// the context carries spaceId (composer partial), and the REST
			// controller reads `space_id`. Without this the post silently landed
			// in the global feed (space_id null) instead of the space.
			const composerSpaceId = parseInt( ctx.spaceId, 10 ) || 0;
			if ( composerSpaceId > 0 ) {
				body.space_id = composerSpaceId;
			}

			// Admin announcement: carry the optional auto-expire datetime.
			if ( ctx.composerType === 'announcement' && ctx.announcementExpiresAt ) {
				body.announcement_expires_at = ctx.announcementExpiresAt;
			}

			// Members-only paywall. Set either from the main-feed audience selection
			// ('members') or the in-space lock toggle (ctx.membersOnly). Only meaningful
			// for a gating author — the server re-checks — so send it only when set.
			if ( isMembersAudience || ctx.membersOnly ) {
				body.members_only = true;
			}

			// The images/videos to add to the member's story once the post is live.
			const storyIds = ( ctx.addToStory && ctx.storiesUrl && ! ctx.spaceId && 'public' === ctx.privacy ) ? [ ..._mediaState.ids ] : [];

			// Attach media IDs from WPMediaVerse uploads (stored in module-level state).
			if ( _mediaState.ids.length ) {
				body.media_ids = [ ..._mediaState.ids ];
				if ( body.type === 'photo' || body.type === 'text' ) {
					body.type = 'photo';
				}
			}
			// A document attachment: send its id and type the post 'document' so
			// the feed renders the link-out card (the server resolves the card per
			// viewer from this id). Document wins the type over a bare text post.
			if ( ( ctx.documentId || 0 ) > 0 ) {
				body.document_id = ctx.documentId;
				body.type        = 'document';
			}
			if ( ctx.composerType === 'poll' ) {
				const optionInputs = document.querySelectorAll( '.bn-composer__poll-option' );
				const options = [];
				optionInputs.forEach( ( el ) => {
					const val = el.value.trim();
					if ( val ) {
						options.push( { label: val } );
					}
				} );
				if ( options.length < 2 ) {
					ctx.submitting   = false;
					ctx.pollError    = t( 'pollMinOptions', 'Add at least two poll options.' );
					return;
				}
				body.options = options.map( ( o ) => o.label );

				// Poll deadline: a preset duration or the picked date, sent as UTC
				// "Y-m-d H:i:s". After it the server rejects votes and the card shows closed.
				if ( 'custom' === ctx.pollDuration && ! ctx.pollEndUtc ) {
					ctx.submitting = false;
					ctx.pollError  = t( 'pollPickDate', 'Pick when voting closes.' );
					return;
				}
				const endUtc = pollEndUtc( ctx );
				if ( endUtc ) {
					const endMs = new Date( endUtc.replace( ' ', 'T' ) + 'Z' ).getTime();
					let endError = '';
					if ( endMs <= Date.now() ) {
						endError = t( 'pollEndPast', 'Pick a poll end time in the future.' );
					} else if ( ctx.scheduledAt && endMs <= new Date( ctx.scheduledAt.replace( ' ', 'T' ) + 'Z' ).getTime() ) {
						endError = t( 'pollEndBeforePublish', 'The poll would end before the post is published. Pick a later end time or an earlier publish time.' );
					}
					if ( endError ) {
						ctx.submitting = false;
						ctx.pollError  = endError;
						return;
					}
					body.poll_end_date = endUtc;
				}
			}

			// Link preview: when a card was resolved for a URL in the content,
			// carry link_url + link_meta so the post stores and renders the
			// preview immediately. When link_meta is empty the server QUEUES the
			// scrape (it no longer fetches inline — that made saving a post
			// depend on a third-party server answering), so the preview arrives
			// shortly after instead of never.
			if ( ctx.linkUrl ) {
				body.link_url = ctx.linkUrl;
				if ( ctx.linkMeta ) {
					body.link_meta = ctx.linkMeta;
				}
				if ( body.type === 'text' ) {
					body.type = 'link';
				}
			} else if ( ctx.linkPreviewEnabled ) {
				// The preview did not resolve within the wait above (cold cache, a
				// slow host, or an unreachable one). Attach the URL anyway so the
				// server can queue the scrape and the card fills in — losing the
				// embed entirely would be worse than showing it a moment late. A
				// manually dismissed URL is respected and still posts as plain text.
				const pendingUrl = detectFirstUrl( ctx.content );
				if ( pendingUrl && pendingUrl !== _linkPreviewState.dismissed ) {
					body.link_url = pendingUrl;
					if ( body.type === 'text' ) {
						body.type = 'link';
					}
				}
			}

			// Scheduled posts: when a future publish datetime is set, send it as a
			// UTC "Y-m-d H:i:s" string. The Free PostService stores it (status flips
			// to "scheduled"); Pro's ScheduledPostsIntegration intercepts the row.
			const scheduledAt = ( ctx.scheduledAt || '' ).trim();
			if ( ctx.scheduleOpen && scheduledAt ) {
				body.scheduled_at = scheduledAt;
			}

			try {
				const res = yield restFetch( '/posts', {
					method:  'POST',
					nonce:   ctx.restNonce,
					toastOnError: false,
					body,
				} );
				if ( res.ok ) {
					const userId = parseInt( ctx.userId, 10 );
					if ( userId > 0 ) {
						// Cancel any pending debounced draft save first — otherwise
						// it fires after clearDraft() and re-writes the draft, so the
						// content reappears in the composer after the reload.
						const timerKey = userId + ':' + draftContext( ctx );
						if ( _draftTimers.has( timerKey ) ) {
							clearTimeout( _draftTimers.get( timerKey ) );
							_draftTimers.delete( timerKey );
						}
						clearDraft( userId, draftContext( ctx ) );
						dropSiteDraft( ctx, draftContext( ctx ), ctx.hasDraft );
					}
					// Empty the composer right away. The prompt textarea is
					// input-only (no data-wp-bind--value), so resetting ctx.content
					// alone leaves the typed text on screen — and the browser would
					// restore it on reload. Clear both so the field is visibly empty
					// and a duplicate submit is not invited.
					ctx.content     = '';
					ctx.hasDraft    = false;
					setDraftStatus( ctx, '', false );
					document.querySelectorAll( '[data-wp-interactive="buddynext/post-composer"] .bn-composer__prompt' ).forEach( function ( ta ) { clearField( ta ); autoResizeTextarea( ta ); } );

					// The media was consumed into the post — clear the staged set and its
					// previews WITHOUT deleting from the server (the post now owns them).
					// This also stops a later cancel()/removeMedia from orphan-deleting a
					// posted file, and clears lingering preview thumbs after a post.
					_mediaState.ids      = [];
					_mediaState.previews = [];
					ctx.mediaCount       = 0;
					ctx.mediaHeld        = false;
					document.querySelectorAll( '.bn-composer__media-preview' ).forEach( function ( area ) {
						area.hidden = true;
						area.querySelectorAll( '.bn-composer__media-thumb, .bn-composer__media-failed' ).forEach( dropThumb );
					} );

					// Reset every sub-form — schedule, poll and announcement — so the next
					// post cannot inherit this one's settings. Previously only the
					// schedule was cleared, which left a posted poll's panel open with its
					// options and end date intact.
					resetComposerSubForms( ctx );

					const created     = res.data || {};
					const isScheduled = !! body.scheduled_at || 'scheduled' === created.status;
					// Pre-moderation can hold the post (status=pending): it is NOT
					// published, so say so instead of claiming "Post published".
					const isPending   = 'pending' === created.status;
					// Only a live post goes into the story: a held post is not published
					// yet, and a scheduled one is not up yet. A failed story call never
					// undoes the post; the member is told and nothing retries.
					let storyFailed = false;
					if ( storyIds.length && ! isPending && ! isScheduled ) {
						for ( const id of storyIds ) {
							const story = yield restFetch( ctx.storiesUrl + id + '/story', { method: 'POST', nonce: ctx.restNonce, toastOnError: false, body: {} } );
							storyFailed = storyFailed || ! story.ok;
						}
					}
					ctx.addToStory = false;
					let postedMsg  = '';
					let postedTone = 'success';
					{
						let msg = t( 'postPublished', 'Post published' );
						if ( isPending ) {
							msg = t( 'postSubmittedForReview', 'Your post was submitted for review.' );
						} else if ( isScheduled ) {
							msg = t( 'postScheduled', 'Post scheduled' );
						} else if ( storyIds.length ) {
							msg = storyFailed
								? t( 'storyAddFailed', 'Your post is up. It could not be added to your story.' )
								: t( 'postedToStory', 'Posted and added to your story.' );
						}
						postedMsg  = msg;
						postedTone = storyIds.length && storyFailed && ! isPending && ! isScheduled ? 'info' : 'success';
					}

					// A live post goes on top of the feed through the router (bnShowPosted). Held and
					// scheduled posts are not in the live feed: the toast is the whole answer.
					ctx.submitting = false;
					if ( isPending || isScheduled ) {
						bnToast( postedMsg, { tone: postedTone } );
					} else {
						bnShowPosted( created.id, postedMsg, { tone: postedTone } );
					}
					return;
				}
				const data = res.data;
				// A 401/403 (or rest_forbidden) means the user cannot post here, so show a
				// permission message. Whether Retry is offered is decided below.
				const noPermission = res.status === 401 || res.status === 403 || ( data && data.code === 'rest_forbidden' );
				// Retry is for a failure that can pass on a second try: the server (5xx), a request
				// timeout, or a rate limit. A 4xx answer (banned word, blocked link, bad input) is a
				// refusal of THIS text; the member edits it, and the text is kept.
				const nonRetryable = noPermission || ( res.status >= 400 && res.status < 500 && 408 !== res.status && 429 !== res.status );
				// An unverified email is a recoverable block: the member can resend
				// the verification link and post once verified. Surface a resend
				// affordance instead of a dead-end permission message.
				const emailUnverified = !! ( data && data.code === 'email_unverified' );
				let msg = noPermission
					? t( 'noPermissionToPost', 'You don’t have permission to post here.' )
					: t( 'postPublishFailed', 'Could not publish your post. Try again.' );
				if ( data && data.message ) { msg = data.message; }
				ctx.errorMessage       = msg;
				ctx.errorRetryable     = ! nonRetryable;
				ctx.errorEmailUnverified = emailUnverified;
				// A suspension is a dead end for Retry but not for the member:
				// the server ships the appeal URL so we can offer the way out.
				ctx.errorAppealUrl     = ( data && data.data && data.data.appeal_url ) || '';
				ctx.submitting         = false;
			} catch ( _e ) {
				ctx.errorMessage   = t( 'networkError', 'Network error. Try again.' );
				ctx.errorRetryable = true;
				ctx.submitting     = false;
			}
		},
		/**
		 * Arrow keys, Home and End move between the "Posting to" choices (the popover is a listbox).
		 *
		 * @param {KeyboardEvent} event The keydown event on the list.
		 */
		privacyKeys: withSyncEvent( function ( event ) {
			const keys = { ArrowDown: 1, ArrowRight: 1, ArrowUp: -1, ArrowLeft: -1 };
			const list = event.currentTarget;
			if ( ! list || ! ( event.key in keys || 'Home' === event.key || 'End' === event.key ) ) {
				return;
			}
			const opts = Array.prototype.slice.call( list.querySelectorAll( '.bn-composer__privacy-opt' ) );
			if ( ! opts.length ) {
				return;
			}
			event.preventDefault();
			const at   = opts.indexOf( document.activeElement );
			let next   = at + ( keys[ event.key ] || 0 );
			if ( 'Home' === event.key ) { next = 0; }
			if ( 'End' === event.key ) { next = opts.length - 1; }
			opts[ ( next + opts.length ) % opts.length ].focus();
		} ),
		togglePrivacy() {
			const ctx        = getContext();
			ctx.privacyOpen  = ! ctx.privacyOpen;
			if ( ctx.privacyOpen ) {
				// Keyboard users land on the current choice, as in any listbox.
				const trigger0 = getElement().ref;
				requestAnimationFrame( function () {
					const wrap = trigger0 ? trigger0.closest( '.bn-composer__privacy-wrap' ) : null;
					const sel  = wrap ? ( wrap.querySelector( '[role="option"][aria-selected="true"] .bn-composer__privacy-opt' ) || wrap.querySelector( '.bn-composer__privacy-opt' ) ) : null;
					if ( sel && sel.getClientRects().length && document.activeElement === trigger0 ) { sel.focus(); }
				} );
				// Keep the popover inside the viewport. The "Posting to" chip's
				// position shifts with the action-row layout, so a static CSS inset
				// overflows one edge or the other on mobile — the shared clamp
				// measures after paint and nudges it back in (either edge).
				try {
					const trigger = getElement().ref;
					const wrap    = trigger ? trigger.closest( '.bn-composer__privacy-wrap' ) : null;
					const pop     = wrap ? wrap.querySelector( '.bn-composer__privacy-pop' ) : null;
					bnClampPopoverToViewport( pop );
				} catch ( _e ) {}
			}
		},
		resendVerification: withSyncEvent( function* ( event ) {
			if ( event && typeof event.preventDefault === 'function' ) { event.preventDefault(); }
			const ctx = getContext();
			const btn = event && event.target ? event.target.closest( 'button' ) : null;
			if ( btn ) { btn.disabled = true; }
			try {
				const res = yield restFetch( '/auth/verify/resend', {
					method:       'POST',
					nonce:        ctx.restNonce,
					toastOnError: false,
				} );
				if ( res.ok ) {
					bnToast( t( 'verifyResent', 'Verification email sent. Check your inbox.' ), { tone: 'success' } );
				} else {
					const data = res.data || {};
					toastRestError( res, t( 'verifyResendFailed', 'Could not resend the verification email. Try again.' ) );
				}
			} catch ( _e ) {
				bnToast( t( 'verifyResendFailed', 'Could not resend the verification email. Try again.' ), { tone: 'danger' } );
			} finally {
				if ( btn ) { btn.disabled = false; }
			}
		} ),
		* submitVoice() {
			const ctx = getContext();
			if ( ctx.submitting ) { return; }
			const fields = {};
			document.querySelectorAll( '[data-bn-voice-field]' ).forEach( ( el ) => {
				fields[ el.dataset.bnVoiceField ] = el.value.trim();
			} );
			if ( ! fields.title || ! fields.scheduled_at ) {
				ctx.voiceError = t( 'voiceTitleTimeRequired', 'Title and start time are required.' );
				return;
			}
			ctx.voiceError = '';
			ctx.submitting = true;
			// Map the audience like the text path — never send 'members' raw.
			const voiceAudience = audiencePayload( ctx.privacy );
			const body = {
				type:      'voice_room',
				content:   ( fields.title + ( fields.description ? '\n\n' + fields.description : '' ) ).trim(),
				privacy:   voiceAudience.privacy,
				link_meta: {
					title:        fields.title,
					scheduled_at: fields.scheduled_at,
					duration:     parseInt( fields.duration || '30', 10 ),
				},
			};
			if ( voiceAudience.membersOnly ) {
				body.members_only = true;
			}
			// Carry the space context so a scheduled voice room lands in the space
			// feed (mirrors submit()); otherwise space_id is null and it only
			// shows in the global feed.
			const voiceSpaceId = parseInt( ctx.spaceId, 10 ) || 0;
			if ( voiceSpaceId > 0 ) {
				body.space_id = voiceSpaceId;
			}
			try {
				const res = yield restFetch( '/posts', {
					method:  'POST',
					nonce:   ctx.restNonce,
					toastOnError: false,
					body,
				} );
				if ( res.ok ) {
					if ( window.bnToast ) { window.bnToast( t( 'voiceRoomScheduled', 'Voice room scheduled' ), 'success' ); }
					// A scheduled voice room is not in the live feed (it surfaces at
					// its start time), so there is nothing to prepend — just reset the
					// form instead of a jarring full-page reload.
					ctx.voiceError = '';
					ctx.submitting = false;
					document.querySelectorAll( '[data-bn-voice-field]' ).forEach( ( el ) => { el.value = ''; } );
					return;
				}
				ctx.voiceError = restError( res, t( 'voiceScheduleFailed', 'Could not schedule the voice room. Try again.' ) );
				ctx.submitting = false;
			} catch ( _e ) {
				ctx.voiceError = t( 'networkError', 'Network error. Try again.' );
				ctx.submitting = false;
			}
		},
		cancel() {
			const ctx          = getContext();
			const root         = getElement()?.ref?.closest( '[data-wp-interactive="buddynext/post-composer"]' ) || document;
			ctx.composerOpen   = false;
			ctx.content        = '';
			ctx.submitting     = false;
			// Sets composerType back to 'text' AND empties the sub-form inputs.
			// Flipping composerType alone only hides the poll/announcement panels;
			// the typed values are plain DOM and would reappear on reopen.
			resetComposerSubForms( ctx );
			// Abandoning the composer: delete any staged-but-unposted uploads so they
			// don't orphan on the server (best-effort). submit() consumes the ids into
			// the post and resets _mediaState itself, so nothing is deleted post-post.
			if ( _mediaState.ids.length ) {
				_mediaState.ids.forEach( ( id ) => deleteMedia( id, ctx.restNonce ) );
			}
			// Clear module-level media state + remove DOM previews.
			_mediaState.ids      = [];
			_mediaState.previews = [];
			ctx.mediaCount       = 0;
			ctx.mediaHeld        = false;
			const previewArea = root.querySelector( '.bn-composer__media-preview' );
			if ( previewArea ) {
				previewArea.hidden = true;
				previewArea.querySelectorAll( '.bn-composer__media-thumb, .bn-composer__media-failed' ).forEach( dropThumb );
			}
		},
		toggleStory( event ) {
			getContext().addToStory = !! ( event && event.target && event.target.checked );
		},
		setPrivacy( event ) {
			const ctx    = getContext();
			const target = event && event.target ? event.target.closest( '[data-privacy]' ) : null;
			const value  = target ? target.getAttribute( 'data-privacy' ) : ( event && event.target ? event.target.value : '' );
			if ( value ) {
				ctx.privacy = value;
			}
			// Leaving Public unticks "Also add to my story"; coming back does not re-tick it.
			if ( 'public' !== ctx.privacy ) {
				ctx.addToStory = false;
			}
			ctx.privacyOpen = false;
		},
		/**
		 * Dismiss the privacy dropdown when a click lands outside its wrapper —
		 * including on another composer tool (Poll, Schedule, Event, Media), the
		 * textarea, or anywhere else on the page. Bound to the document via
		 * data-wp-on-document--click on the composer root, mirroring the
		 * post-card closePopups() pattern so the audience selector behaves like a
		 * standard popover (Facebook/LinkedIn) rather than lingering open.
		 *
		 * @param {MouseEvent} event The document click event.
		 */
		/**
		 * The phone-width More button: opens or closes the extra tools row.
		 */
		toggleMore() {
			const ctx    = getContext();
			ctx.moreOpen = ! ctx.moreOpen;
		},
		/**
		 * Escape closes the "Posting to" popover, or the More tools row, and hands
		 * focus back to the control that opened it.
		 *
		 * @param {KeyboardEvent} event The document keydown event.
		 */
		closePrivacyOnEscape( event ) {
			if ( ! event || 'Escape' !== event.key ) {
				return;
			}
			const ctx = getContext();
			if ( ! ctx || ! ( ctx.privacyOpen || ctx.moreOpen ) ) {
				return;
			}
			const ref     = getElement()?.ref || null;
			const trigger = ref ? ref.querySelector( ctx.privacyOpen ? '.bn-composer__privacy-chip' : '.bn-composer__more' ) : null;
			ctx.privacyOpen = false;
			ctx.moreOpen    = false;
			if ( trigger ) {
				trigger.focus();
			}
		},
		closePrivacyOnOutside( event ) {
			const ctx = getContext();
			if ( ! ctx || ! ( ctx.privacyOpen || ctx.moreOpen ) ) {
				return;
			}
			const ref = getElement()?.ref || null;
			if ( ! ref ) {
				return;
			}
			const wrap = ref.querySelector( '.bn-composer__privacy-wrap' );
			if ( ctx.privacyOpen && ( ! wrap || ! wrap.contains( event.target ) ) ) {
				ctx.privacyOpen = false;
			}
			// The More button and its row both sit in the tool group, so a click on either keeps it open.
			const group = ref.querySelector( '.bn-composer__tool-group' );
			if ( ctx.moreOpen && ( ! group || ! group.contains( event.target ) ) ) {
				ctx.moreOpen = false;
			}
		},
	},
	callbacks: {
		// Re-apply a restored draft into the LIVE store once Interactivity has
		// hydrated. restoreDraftsOnLoad() patches the data-wp-context attribute
		// on initial load / nav, but if Interactivity hydrates first the live
		// context keeps draftStatus='' (and the textarea binding wins), so the
		// "Draft restored" status never appears. Running here via data-wp-init
		// (post-hydration) sets the live context directly, so the status +
		// restored content are reliable regardless of hydration ordering.
		restoreDraft() {
			const ctx = getContext();
			const userId = parseInt( ctx.userId, 10 );
			if ( ! ( userId > 0 ) ) {
				return;
			}
			// A share-to-feed mention prefill wins over a stored draft — don't
			// clobber the @mention the member just chose to share.
			if ( pendingMentionHandle && ( ctx.spaceId === null || ctx.spaceId === undefined ) ) {
				return;
			}
			const dctx  = draftContext( ctx );
			const local = readDraft( userId, dctx );
			if ( local && local.content ) {
				ctx.content      = local.content;
				// composerType deliberately not restored -- see scheduleDraftSave().
				// This is the store-side twin of the same restore in
				// restoreDraftsOnLoad(); both had to stop reading the field or the
				// pinned panel would simply come back through the other one.
				ctx.privacy      = local.privacy || ctx.privacy;
				ctx.hasDraft     = true;
				ctx.draftStatus  = t( 'draftRestored', 'Draft restored' );
			}
			// No context, or text that is not a draft (a ?compose= prefill): leave it.
			if ( ! dctx || ( ctx.content && ! ( local && local.content === ctx.content ) ) ) {
				return;
			}
			// Then the site slot (shared with the app), which is the source.
			const shown    = ctx.content || '';
			const textarea = getElement()?.ref?.querySelector( '.bn-composer__prompt' );
			restFetch( draftPath( dctx ), { nonce: ctx.restNonce, silent: true } ).then( async ( res ) => {
				if ( ! res || ! res.ok ) {
					return; // Offline or refused: the local copy stands.
				}
				await whenOnScreen( textarea );
				// The member started typing meanwhile: what they type wins.
				if ( ( ctx.content || '' ) !== shown ) {
					return;
				}
				const pick = pickDraft( local, ( res.data && res.data.payload ) || {} );
				if ( pick.drop ) {
					clearDraft( userId, dctx );
				}
				if ( pick.store ) {
					writeDraft( userId, dctx, Object.assign( {}, pick.draft, { synced: true } ) );
				}
				if ( pick.push ) {
					pushDraft( ctx, dctx, pick.draft );
				}
				const text = pick.draft ? pick.draft.content : '';
				if ( text !== shown ) {
					ctx.content = text;
					if ( textarea ) {
						textarea.value = text;
						autoResizeTextarea( textarea );
					}
				}
				ctx.hasDraft = !! text;
				if ( pick.draft ) {
					ctx.privacy     = pick.draft.privacy || ctx.privacy;
					ctx.draftStatus = t( 'draftRestored', 'Draft restored' );
				} else {
					ctx.draftStatus = '';
				}
			} ).catch( () => {} );
		},
	},
} );
