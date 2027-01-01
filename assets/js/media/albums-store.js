/**
 * BuddyNext albums store (Interactivity API, `buddynext/media-albums`).
 *
 * Drives the Media-tab sub-nav (Media | Albums) and the entire albums surface:
 * the album cards grid, the create-album modal, the album detail view, and the
 * add-media picker. It is a SEPARATE island from the upload composer
 * (`buddynext/media`) so the composer stays self-contained; this one wraps it and
 * toggles the two views. All engine access is via the BuddyNext album endpoints
 * (buddynext/v1/*), owner-gated server-side.
 */

import { store, getContext } from '@wordpress/interactivity';
import { restFetch, toastRestError } from '@buddynext/rest-client';
import { onNavReady } from '@buddynext/nav-init';
import { bnToast, bnConfirm } from '@buddynext/shell-dialog';
// The SAME upload path the composer uses. The picker must not grow a second way to
// upload a file — one endpoint, one validation, one set of limits.
import { uploadMedia, validateMedia } from '@buddynext/upload-core';

let cfg = { nonce: '', owner: 0, t: {} };

/* Server-injected dictionary (AssetService::i18n_media) for the strings this
 * store renders imperatively but the template's data-wp-context does not carry.
 * Populated at the bottom of the module from the store's own state. */
let I18N = {};

/* The currently-open album id, mirrored for document-delegated handlers
 * (cover/reorder) that run outside the island context. */
let currentAlbumId = 0;

function t( key, fallback ) {
	if ( cfg.t && Object.prototype.hasOwnProperty.call( cfg.t, key ) ) {
		return cfg.t[ key ];
	}
	if ( I18N && I18N[ key ] ) {
		return I18N[ key ];
	}
	return fallback;
}

/**
 * Escape a plain string for safe interpolation into an innerHTML template.
 *
 * @param {string} value Raw text.
 * @return {string} HTML-escaped text.
 */
function escHtml( value ) {
	const span = document.createElement( 'span' );
	span.textContent = String( value == null ? '' : value );
	return span.innerHTML;
}

/* Map an API album summary to a display row (per-item display strings, since
 * Interactivity directives resolve a property path, not an expression). */
function toCard( a ) {
	const count = Number( a.media_count ) || 0;
	return {
		id:          Number( a.id ) || 0,
		title:       String( a.title || '' ),
		description: String( a.description || '' ),
		cover:       String( a.cover_url || '' ),
		hasCover:    !! a.cover_url,
		privacy:     String( a.privacy || 'public' ),
		countLabel:  count === 1
			? ( cfg.t.oneItem || '1 item' )
			: ( cfg.t.nItems || '%d items' ).replace( '%d', String( count ) ),
	};
}

/* WP Interactivity's data-wp-bind--value does not drive a <select>'s selected
 * option, so the privacy select is set imperatively when a modal opens. Deferred
 * one tick so it runs AFTER the modal subtree's (first-open) render, which would
 * otherwise reset the select to its default option. The select stays uncontrolled
 * (no value binding), so subsequent renders never touch it. */
function setPrivacySelect( value ) {
	const apply = () => {
		const sel = document.querySelector( '[data-wp-interactive="buddynext/media-albums"] .bn-album-privacy-select' );
		if ( sel ) { sel.value = value || 'public'; }
	};
	apply();
	setTimeout( apply, 0 );
}

// Where this album list lives. A space album collection and a member's own are
// the same UI over the same summaries; only the owner differs, so the scope is
// resolved here rather than by forking the store - two album stores is how two
// behaviours drift apart.
function albumsRoot( ctx ) {
	const spaceId = Number( ctx.spaceId ) || 0;
	return spaceId > 0
		? '/spaces/' + spaceId + '/albums'
		: '/users/' + ( Number( ctx.ownerId ) || 0 ) + '/albums';
}

// Where a NEW album is created, and where an existing one is edited. Editing
// stays on /me/albums/{id} for both scopes: that route is already id-scoped and
// its permission callback knows about space albums.
function albumCreateRoot( ctx ) {
	const spaceId = Number( ctx.spaceId ) || 0;
	return spaceId > 0 ? '/spaces/' + spaceId + '/albums' : '/me/albums';
}

/* The privacy to stamp on MEDIA uploaded into this album, and on the feed post
 * that announces the batch.
 *
 * Deliberately NOT ctx.activeAlbumPrivacy for a space album. A space album has no
 * privacy of its own, so the API now reports 'space' for one - a value that means
 * "the space decides" and is not a media-row privacy. Passing it through here
 * would send 'space' to the media repo and the composer.
 *
 * 'private' is what a space album already stored (create_space_album() hardcodes
 * it as the fail-closed default), so this keeps upload and feed-post privacy
 * exactly as they are today. Restricted-space media is clamped to private
 * server-side regardless; whether an OPEN space's album uploads should instead be
 * public is a separate question about existing behaviour, not something this
 * change decides. */
function mediaPrivacyFor( ctx ) {
	if ( ( Number( ctx.spaceId ) || 0 ) > 0 ) { return 'private'; }
	return ctx.activeAlbumPrivacy || 'public';
}

/* Albums and album pictures load a page at a time (the REST routes cap a page at 60). The first page is 48; Load more
 * asks for the next, so a member with many albums, or an album with many pictures, can reach all of them. */
const ALBUM_PAGE = 48;

async function fetchAlbums( ctx, page = 1 ) {
	try {
		const res = await restFetch( albumsRoot( ctx ) + '?per_page=' + ALBUM_PAGE + '&page=' + page, {
			method: 'GET', nonce: ctx.restNonce, toastOnError: false,
		} );
		const list = ( res.ok && res.data && Array.isArray( res.data.albums ) ) ? res.data.albums : [];
		ctx.albums = page > 1 ? ctx.albums.concat( list.map( toCard ) ) : list.map( toCard );
		ctx.hasAlbums = ctx.albums.length > 0;
		ctx.albumsPage = page;
		// The server says whether another page exists: a page the viewer may see only part of comes back short and is not the last.
		ctx.albumsHasMore = !! ( res.ok && res.data && res.data.has_more );
	} catch ( e ) {
		if ( page === 1 ) {
			ctx.albums = [];
			ctx.hasAlbums = false;
		}
		ctx.albumsHasMore = false;
	}
}

const albumsStore = store( 'buddynext/media-albums', {
	state: {
		get pickerPercentText() {
			const c   = getContext();
			const pct = ( c.pickerPercent || 0 ) + '%';
			// With several files, say which one: "42% · File 2 of 3".
			return c.pickerTotal > 1
				? pct + ' · ' + t( 'uploadingFileOf', 'File %1$d of %2$d' ).replace( '%1$d', c.pickerIndex ).replace( '%2$d', c.pickerTotal )
				: pct;
		},
		get viewIsMedia()  { return getContext().view !== 'albums'; },
		get viewIsAlbums() { return getContext().view === 'albums'; },
		get hasAlbums()    { return !! getContext().hasAlbums; },
		get albumOpen()    { return !! getContext().albumOpen; },
		get listVisible()  { const c = getContext(); return c.view === 'albums' && ! c.albumOpen; },
		get createValid()  { return ( getContext().createTitle || '' ).trim().length > 0; },
		get isEditing()    { return !! getContext().editingAlbumId; },
	},
	actions: {
		showMedia()  { getContext().view = 'media'; },
		async loadMoreAlbums() {
			const ctx = getContext();
			if ( ctx.albumsLoadingMore ) { return; }
			ctx.albumsLoadingMore = true;
			await fetchAlbums( ctx, ( Number( ctx.albumsPage ) || 1 ) + 1 );
			ctx.albumsLoadingMore = false;
		},
		showAlbums() {
			const ctx = getContext();
			ctx.view = 'albums';
			if ( ! ctx.albumsLoaded ) {
				ctx.albumsLoaded = true;
				fetchAlbums( ctx );
			}
		},

		/* ── Create / edit album ────────────────────────────────────────── */
		openCreateAlbum() {
			const ctx = getContext();
			ctx.editingAlbumId = 0;
			ctx.createTitle = '';
			ctx.createDesc = '';
			ctx.createPrivacy = 'public';
			ctx.createOpen = true;
			setPrivacySelect( 'public' );
		},
		openEditAlbum() {
			const ctx = getContext();
			ctx.editingAlbumId = ctx.activeAlbumId;
			ctx.createTitle = ctx.activeAlbumTitle || '';
			ctx.createDesc = ctx.activeAlbumDesc || '';
			ctx.createPrivacy = ctx.activeAlbumPrivacy || 'public';
			ctx.createOpen = true;
			setPrivacySelect( ctx.createPrivacy );
		},
		closeCreateAlbum() {
			const ctx = getContext();
			ctx.createOpen = false;
			ctx.editingAlbumId = 0;
		},
		setCreateTitle( e ) { getContext().createTitle = e.target.value; },
		setCreateDesc( e )  { getContext().createDesc = e.target.value; },
		setCreatePrivacy( e ) { getContext().createPrivacy = e.target.value; },
		async submitCreateAlbum() {
			const ctx = getContext();
			const title = ( ctx.createTitle || '' ).trim();
			if ( ! title || ctx.creating ) { return; }
			ctx.creating = true;
			const editing = Number( ctx.editingAlbumId ) || 0;
			// A space album has no privacy of its own - the space decides. Sending
			// one had it stored by the /me/albums/{id} edit route and reported back
			// as if in force. The server refuses it too; this just stops asking.
			const body = { title, description: ctx.createDesc || '' };
			// Nor when the site owner has locked it: the form shows no choice then, and the engine
			// refuses an album edit that changes the level.
			if ( ( Number( ctx.spaceId ) || 0 ) === 0 && false !== ctx.canChoosePrivacy ) {
				body.privacy = ctx.createPrivacy || 'public';
			}
			try {
				const res = await restFetch( editing ? ( '/me/albums/' + editing ) : albumCreateRoot( ctx ), {
					method: editing ? 'PUT' : 'POST', nonce: ctx.restNonce, toastOnError: false, body,
				} );
				if ( res.ok && res.data && res.data.id ) {
					const card = toCard( res.data );
					if ( editing ) {
						ctx.albums = ( ctx.albums || [] ).map( ( a ) => ( a.id === editing ? card : a ) );
						ctx.activeAlbumTitle = card.title;
						ctx.activeAlbumDesc = card.description;
						ctx.activeAlbumPrivacy = card.privacy;
						bnToast( t( 'albumSaved', 'Album updated' ), { tone: 'success' } );
					} else {
						ctx.albums = [ card, ...( ctx.albums || [] ) ];
						ctx.hasAlbums = true;
						bnToast( t( 'albumCreated', 'Album created' ), { tone: 'success' } );
					}
					ctx.createOpen = false;
					ctx.editingAlbumId = 0;
				} else {
					bnToast( ( res.data && res.data.message ) || t( 'createFailed', 'Could not save the album.' ), { tone: 'danger' } );
				}
			} catch ( e ) {
				bnToast( t( 'createFailed', 'Could not save the album.' ), { tone: 'danger' } );
			}
			ctx.creating = false;
		},
		async deleteAlbum() {
			const ctx = getContext();
			const id = Number( ctx.activeAlbumId ) || 0;
			if ( ! id ) { return; }
			const ok = await bnConfirm( {
				title:        t( 'confirmDeleteAlbumTitle', 'Delete this album?' ),
				body:         t( 'confirmDeleteAlbumBody', 'The photos stay in your media.' ),
				confirmLabel: t( 'delete', 'Delete' ),
				tone:         'danger',
			} );
			if ( ! ok ) { return; }
			try {
				const res = await restFetch( '/me/albums/' + id, { method: 'DELETE', nonce: ctx.restNonce, toastOnError: false } );
				if ( res.ok ) {
					ctx.albums = ( ctx.albums || [] ).filter( ( a ) => a.id !== id );
					ctx.hasAlbums = ctx.albums.length > 0;
					ctx.albumOpen = false;
					ctx.activeAlbumId = 0;
					bnToast( t( 'albumDeleted', 'Album deleted' ), { tone: 'success' } );
				} else {
					toastRestError( res, t( 'deleteFailed', 'Could not delete the album.' ) );
				}
			} catch ( e ) {
				bnToast( t( 'deleteFailed', 'Could not delete the album.' ), { tone: 'danger' } );
			}
		},

		/* ── Album detail ───────────────────────────────────────────────── */
		async openAlbum( e ) {
			const ctx = getContext();
			const card = e.target.closest( '[data-album-id]' );
			const id = card ? parseInt( card.getAttribute( 'data-album-id' ), 10 ) : 0;
			if ( ! id ) { return; }
			const meta = ( ctx.albums || [] ).find( ( a ) => a.id === id );
			ctx.activeAlbumId = id;
			ctx.activeAlbumTitle = meta ? meta.title : '';
			ctx.activeAlbumCount = meta ? meta.countLabel : '';
			ctx.activeAlbumDesc = meta ? meta.description : '';
			ctx.activeAlbumPrivacy = meta ? meta.privacy : 'public';
			ctx.activeAlbumIsOwner = false;
			ctx.activeAlbumCanAdd = false;
			ctx.activeAlbumCanDelete = false;
			ctx.albumOpen = true;
			await loadAlbumDetail( ctx );
		},
		closeAlbum() {
			const ctx = getContext();
			ctx.albumOpen = false;
			ctx.activeAlbumId = 0;
		},

		/* ── Add media picker ───────────────────────────────────────────── */
		async openAddMedia() {
			const ctx = getContext();
			clearPickerSel();
			ctx.pickerOpen = true;
			await loadPicker( ctx );
		},
		closeAddMedia() { clearPickerSel(); getContext().pickerOpen = false; },

		/**
		 * Upload straight from the device, from inside the picker.
		 *
		 * The picker used to show ONLY already-uploaded media, so a member adding a
		 * photo to an album had to leave the album, upload it on the Media tab, come
		 * back, reopen the picker and hunt for it. That is a dead end dressed up as a
		 * workflow.
		 *
		 * Uploads go through the composer's uploadMedia() — the SAME endpoint, the same
		 * validation, the same limits. The picker does not grow a second way to upload.
		 *
		 * Once the files are in, the grid is reloaded FROM THE SERVER rather than having
		 * tiles built here: MediaRenderer emits a different tile per media type (image /
		 * video / audio), and a hand-rolled client copy of that markup would drift the
		 * first time the renderer changed. The newly uploaded ids are then pre-selected,
		 * so "Add" includes them without the member having to find them again.
		 *
		 * Failures are per-file: one rejected file does not lose the rest of the batch.
		 */
		async uploadToPicker( event ) {
			const ctx   = getContext();
			const input = event && event.target;
			const files = input && input.files ? Array.from( input.files ) : [];
			if ( ! files.length ) { return; }

			ctx.pickerUploading = true;

			const uploaded = [];

			ctx.pickerTotal = files.length;
			ctx.pickerIndex = 0;
			for ( const file of files ) {
				ctx.pickerIndex++;
				const invalid = validateMedia( file, {
					maxSizeMB:   ctx.maxSizeMB,
					badTypeMsg:  t( 'badType', 'Only images, video and audio can be uploaded.' ),
					tooLargeMsg: t( 'tooLarge', 'File is larger than the %d MB allowed.' ).replace( '%d', String( Number( ctx.maxSizeMB ) || 0 ) ),
				} );
				if ( invalid ) {
					bnToast( invalid, { tone: 'danger' } );
					continue;
				}

				ctx.pickerPercent = 0;
				const res = await uploadMedia( file, {
					nonce:   ctx.restNonce,
					privacy: mediaPrivacyFor( ctx ),
					onProgress: ( percent ) => { ctx.pickerPercent = percent; },
				} );
				if ( ! res.ok || ! res.mediaId ) {
					bnToast( res.message || t( 'uploadFailed', 'Could not upload that file.' ), { tone: 'danger' } );
					continue;
				}

				uploaded.push( res.mediaId );
			}

			// Let the member choose the same file again after a failure — without this the
			// input keeps its value and re-selecting it fires no change event at all.
			if ( input ) { input.value = ''; }

			if ( uploaded.length ) {
				// The whole batch becomes ONE feed post carrying all the media — the
				// mainstream-social model (uploading photos = posting them), identical
				// to the composer and the Media-tab uploader: five photos make one
				// post, not five. Without this the album picker would be the ONE upload
				// surface that leaves media with no source activity, so its single-media
				// page (/media/{slug}/) would have nothing to resolve to and would
				// bounce. Selecting EXISTING media never reaches this branch (no upload
				// happened), so an already-shared item is not double-posted. The post
				// inherits the album's privacy so a private album's new photos are not
				// broadcast publicly.
				let posted = false;
				try {
					const pres = await restFetch( '/posts', {
						method:       'POST',
						nonce:        ctx.restNonce,
						body:         {
							type:      'photo',
							content:   '',
							media_ids: uploaded,
							privacy:   mediaPrivacyFor( ctx ),
						},
						toastOnError: false,
					} );
					posted = !! ( pres && pres.ok );
				} catch ( e ) {
					// A failed feed post must not lose the upload — the media is already
					// stored and still gets added to the album below. It just falls back
					// to the pre-fix behaviour (no source activity) rather than breaking
					// the whole add-to-album flow.
					posted = false;
				}

				await loadPicker( ctx );
				selectPickerIds( uploaded );

				// Tell the member the truth. If the feed post went through, say it was
				// shared (matching the Media-tab uploader — the album picker must not
				// silently post to the feed behind a "selected" wording). If it did
				// not, fall back to the neutral message.
				const single = 1 === uploaded.length;
				let msg;
				if ( posted ) {
					msg = single
						? t( 'uploadedSharedOne', 'Uploaded and shared to your feed. Choose Add to also put it in the album.' )
						: t( 'uploadedSharedMany', 'Uploaded and shared to your feed. Choose Add to also put them in the album.' );
				} else {
					msg = single
						? t( 'uploadedOne', 'Uploaded and selected. Choose Add to put it in the album.' )
						: t( 'uploadedMany', 'Uploaded and selected. Choose Add to put them in the album.' );
				}
				bnToast( msg, { tone: 'success' } );
			}

			ctx.pickerUploading = false;
		},

		async confirmAddMedia() {
			const ctx = getContext();
			const ids = pickerSel.slice();
			if ( ! ids.length || ! ctx.activeAlbumId ) { return; }
			try {
				const res = await restFetch( '/me/albums/' + ctx.activeAlbumId + '/items', {
					method: 'POST', nonce: ctx.restNonce, toastOnError: false,
					body: { media_ids: ids },
				} );
				if ( res.ok ) {
					clearPickerSel();
					ctx.pickerOpen = false;
					bnToast( t( 'added', 'Added to album' ), { tone: 'success' } );
					await loadAlbumDetail( ctx );
					syncCountFromServer( ctx, res.data );
				} else {
					toastRestError( res, t( 'addFailed', 'Could not add media.' ) );
				}
			} catch ( e ) {
				bnToast( t( 'addFailed', 'Could not add media.' ), { tone: 'danger' } );
			}
		},
	},
	callbacks: {
		initAlbums() {
			const ctx = getContext();
			ctx.view = ctx.view || 'media';
			ctx.albums = ctx.albums || [];
			ctx.hasAlbums = false;
			ctx.albumsLoaded = false;
			ctx.albumOpen = false;
			ctx.createOpen = false;
			ctx.pickerOpen = false;
			cfg = { nonce: ctx.restNonce, owner: Number( ctx.ownerId ) || 0, t: ctx.t || {} };
			onNavReady( () => { bindDetailDelete( ctx ); bindDetailCover( ctx ); bindDetailRetry( ctx ); bindPicker(); } );
		},
	},
} );

/* ── Imperative detail / picker helpers ───────────────────────────────────── */

function detailGridEl() { return document.querySelector( '[data-bn-album-grid]' ); }

let detailPage = 1;
let detailPages = 1;

/* The Load more button under an open album: shown while there is a next page. */
function syncDetailMore() {
	const wrap = document.querySelector( '[data-bn-album-more-wrap]' );
	if ( wrap ) { wrap.hidden = detailPage >= detailPages; }
}

async function loadMoreDetail( ctx ) {
	const grid = detailGridEl();
	if ( ! grid || detailPage >= detailPages ) { return; }
	const btn = document.querySelector( '[data-bn-album-more]' );
	if ( btn ) { btn.disabled = true; }
	try {
		const res = await restFetch( '/albums/' + ctx.activeAlbumId + '?per_page=' + ALBUM_PAGE + '&page=' + ( detailPage + 1 ), {
			method: 'GET', nonce: ctx.restNonce, toastOnError: false,
		} );
		if ( res.ok && res.data && res.data.html ) {
			grid.insertAdjacentHTML( 'beforeend', res.data.html );
			if ( res.data.is_owner ) { enhanceDetailTiles( grid ); }
			detailPage = Number( res.data.page ) || detailPage + 1;
			detailPages = Number( res.data.total_pages ) || detailPages;
		}
	} catch ( e ) {
		// Leave the button for another try.
	}
	if ( btn ) { btn.disabled = false; }
	syncDetailMore();
}

async function loadAlbumDetail( ctx ) {
	const grid = detailGridEl();
	if ( ! grid ) { return; }
	currentAlbumId = Number( ctx.activeAlbumId ) || 0;
	grid.innerHTML = '<div class="bn-album-detail__loading"></div>';
	try {
		const res = await restFetch( '/albums/' + ctx.activeAlbumId + '?per_page=' + ALBUM_PAGE + '&page=1', {
			method: 'GET', nonce: ctx.restNonce, toastOnError: false,
		} );
		if ( res.ok && res.data ) {
			// Server-rendered, pre-escaped MediaRenderer markup (same as the gallery).
			grid.innerHTML = res.data.html || emptyAlbum();
			if ( res.data.is_owner ) { enhanceDetailTiles( grid ); }
			ctx.activeAlbumIsOwner = true === res.data.is_owner;
			ctx.activeAlbumCanAdd = true === res.data.can_add;
			ctx.activeAlbumCanDelete = true === res.data.can_delete;
			detailPage = Number( res.data.page ) || 1;
			detailPages = Number( res.data.total_pages ) || 1;
			syncDetailMore();
		} else {
			// restFetch resolves { ok:false } on 403/500/offline — it never throws —
			// so without this branch the loading spinner was the terminal state and
			// the member waited on a load that had already failed.
			grid.innerHTML = errorState( 'detail', ( res.data && res.data.message ) || '' );
		}
	} catch ( e ) {
		grid.innerHTML = errorState( 'detail', '' );
	}
}

function emptyAlbum() {
	return '<div class="bn-empty-state"><div class="bn-empty-title">' + escHtml( t( 'emptyAlbum', 'This album is empty.' ) ) + '</div></div>';
}

/**
 * Error state for the album detail grid / the add-media picker grid, with a
 * retry button so a transient failure is recoverable in place.
 *
 * @param {string} scope   'detail' or 'picker' — which loader the retry re-runs.
 * @param {string} message Optional server-supplied reason.
 * @return {string} Markup.
 */
function errorState( scope, message ) {
	const title = 'picker' === scope
		? t( 'pickerFailed', 'Could not load your media.' )
		: t( 'detailFailed', 'Could not load this album.' );
	const body = message || t( 'loadFailedBody', 'Something went wrong. Check your connection and try again.' );
	return '<div class="bn-empty-state">' +
		'<div class="bn-empty-title">' + escHtml( title ) + '</div>' +
		'<p class="bn-empty-text">' + escHtml( body ) + '</p>' +
		'<button type="button" class="bn-btn" data-variant="secondary" data-size="sm" data-bn-album-retry="' + escHtml( scope ) + '">' +
		escHtml( t( 'retry', 'Try again' ) ) +
		'</button></div>';
}

/* Retry affordance inside the detail / picker error states. Delegated on the
 * document because both grids are re-rendered imperatively. */
let detailRetryBound = false;
function bindDetailRetry( ctx ) {
	if ( detailRetryBound ) { return; }
	detailRetryBound = true;
	document.addEventListener( 'click', ( e ) => {
		const more = e.target.closest( '[data-bn-album-more]' );
		if ( more ) {
			e.preventDefault();
			loadMoreDetail( ctx );
			return;
		}
		const btn = e.target.closest( '[data-bn-album-retry]' );
		if ( ! btn ) { return; }
		e.preventDefault();
		e.stopPropagation();
		if ( 'picker' === btn.getAttribute( 'data-bn-album-retry' ) ) {
			loadPicker( ctx );
		} else {
			loadAlbumDetail( ctx );
		}
	} );
}

/* Owner detail tiles get hover controls (set-cover + remove) and become
 * draggable for reordering. */
function enhanceDetailTiles( grid ) {
	grid.querySelectorAll( '.bn-media-gallery > .bn-media-tile[data-bn-media-id]' ).forEach( ( tile ) => {
		const id = tile.getAttribute( 'data-bn-media-id' );
		const cell = document.createElement( 'div' );
		cell.className = 'bn-media-cell';
		cell.setAttribute( 'draggable', 'true' );
		cell.setAttribute( 'data-bn-cell-media', id );
		tile.parentNode.insertBefore( cell, tile );
		cell.appendChild( tile );

		const cover = document.createElement( 'button' );
		cover.type = 'button';
		cover.className = 'bn-media-cell__cover';
		cover.setAttribute( 'data-bn-album-cover', id );
		cover.setAttribute( 'aria-label', t( 'setCover', 'Set as cover' ) );
		cover.title = t( 'setCover', 'Set as cover' );
		cover.textContent = '★';
		cell.appendChild( cover );

		const del = document.createElement( 'button' );
		del.type = 'button';
		del.className = 'bn-media-cell__delete';
		del.setAttribute( 'data-bn-album-remove', id );
		del.setAttribute( 'aria-label', t( 'removeFromAlbum', 'Remove from album' ) );
		del.title = t( 'removeFromAlbum', 'Remove from album' );
		del.textContent = '×';
		cell.appendChild( del );

		// Keyboard and touch, where dragging is not possible.
		[ [ 'back', 'moveEarlier', 'Move earlier', '←' ], [ 'on', 'moveLater', 'Move later', '→' ] ].forEach( ( [ way, key, label, sign ] ) => {
			const move = document.createElement( 'button' );
			move.type = 'button';
			move.className = 'bn-media-cell__move';
			move.setAttribute( 'data-bn-album-move', way );
			move.setAttribute( 'aria-label', t( key, label ) );
			move.title = t( key, label );
			move.textContent = sign;
			cell.appendChild( move );
		} );
	} );
	bindDetailDnD( grid );
}

/* Native drag-reorder on the detail grid (mouse). Persists the new order on
 * dragend. Bound once on the persistent grid element. */
let detailDnDBound = false;
let dragCell = null;
/* Order captured at dragstart — the truth to roll back to when the server
 * rejects the reorder. */
let orderBeforeDrag = [];
function bindDetailDnD( grid ) {
	if ( detailDnDBound ) { return; }
	detailDnDBound = true;
	grid.addEventListener( 'click', ( e ) => {
		const btn = e.target.closest( '[data-bn-album-move]' );
		if ( ! btn ) { return; }
		e.preventDefault();
		e.stopPropagation();
		const cell = btn.closest( '.bn-media-cell' );
		const back = 'back' === btn.getAttribute( 'data-bn-album-move' );
		const other = back ? cell.previousElementSibling : cell.nextElementSibling;
		if ( ! other || ! other.matches( '.bn-media-cell' ) ) { return; }
		orderBeforeDrag = currentOrder( grid );
		cell.parentNode.insertBefore( cell, back ? other : other.nextSibling );
		btn.focus(); // Moving an element drops its focus.
		persistOrder( grid );
	} );
	grid.addEventListener( 'dragstart', ( e ) => {
		const cell = e.target.closest( '.bn-media-cell' );
		if ( ! cell ) { return; }
		dragCell = cell;
		orderBeforeDrag = currentOrder( grid );
		cell.classList.add( 'is-dragging' );
		try {
			e.dataTransfer.effectAllowed = 'move';
			e.dataTransfer.setData( 'text/plain', cell.getAttribute( 'data-bn-cell-media' ) || '' );
		} catch ( x ) { /* some browsers restrict dataTransfer */ }
	} );
	grid.addEventListener( 'dragover', ( e ) => {
		if ( ! dragCell ) { return; }
		e.preventDefault();
		const over = e.target.closest( '.bn-media-cell' );
		if ( over && over !== dragCell && over.parentNode ) {
			const rect = over.getBoundingClientRect();
			const after = ( e.clientY - rect.top ) > rect.height / 2;
			over.parentNode.insertBefore( dragCell, after ? over.nextSibling : over );
		}
	} );
	grid.addEventListener( 'drop', ( e ) => e.preventDefault() );
	grid.addEventListener( 'dragend', () => {
		if ( ! dragCell ) { return; }
		dragCell.classList.remove( 'is-dragging' );
		dragCell = null;
		persistOrder( grid );
	} );
}

/* The tile ids in their current DOM order. */
function currentOrder( grid ) {
	return Array.from( grid.querySelectorAll( '.bn-media-cell[data-bn-cell-media]' ) )
		.map( ( c ) => parseInt( c.getAttribute( 'data-bn-cell-media' ), 10 ) || 0 )
		.filter( Boolean );
}

/* Put the tiles back in `ids` order — the DOM must never keep showing an order
 * the server refused. */
function restoreOrder( grid, ids ) {
	const cells = new Map();
	grid.querySelectorAll( '.bn-media-cell[data-bn-cell-media]' ).forEach( ( c ) => {
		cells.set( parseInt( c.getAttribute( 'data-bn-cell-media' ), 10 ) || 0, c );
	} );
	ids.forEach( ( id ) => {
		const cell = cells.get( id );
		if ( cell && cell.parentNode ) { cell.parentNode.appendChild( cell ); }
	} );
}

function persistOrder( grid ) {
	const ids = currentOrder( grid );
	const previous = orderBeforeDrag.slice();
	if ( ! ids.length || ! currentAlbumId ) { return; }
	// Nothing actually moved — don't spend a request (or risk a false failure).
	if ( previous.length === ids.length && previous.every( ( id, i ) => id === ids[ i ] ) ) { return; }
	const failed = () => {
		restoreOrder( grid, previous );
		bnToast( t( 'reorderFailed', 'Could not save the new order. Your photos were put back.' ), { tone: 'danger' } );
	};
	restFetch( '/me/albums/' + currentAlbumId + '/reorder', {
		method: 'PUT', nonce: cfg.nonce, toastOnError: false, body: { order: ids },
	} ).then( ( res ) => {
		// restFetch never throws on an HTTP error — an unchecked result meant the
		// member kept seeing an order the server had rejected.
		if ( ! res || ! res.ok ) { failed(); }
	} ).catch( failed );
}

let detailDeleteBound = false;
function bindDetailDelete( ctx ) {
	if ( detailDeleteBound ) { return; }
	detailDeleteBound = true;
	document.addEventListener( 'click', async ( e ) => {
		const btn = e.target.closest( '[data-bn-album-remove]' );
		if ( ! btn ) { return; }
		e.preventDefault();
		e.stopPropagation();
		const id = parseInt( btn.getAttribute( 'data-bn-album-remove' ), 10 ) || 0;
		if ( ! id || ! ctx.activeAlbumId ) { return; }
		const ok = await bnConfirm( {
			title:        t( 'confirmRemove', 'Remove this from the album?' ),
			confirmLabel: t( 'removeFromAlbum', 'Remove from album' ),
			tone:         'danger',
		} );
		if ( ! ok ) { return; }
		try {
			const res = await restFetch( '/me/albums/' + ctx.activeAlbumId + '/items/' + id, {
				method: 'DELETE', nonce: cfg.nonce, toastOnError: false,
			} );
			if ( res.ok ) {
				const cell = btn.closest( '.bn-media-cell' );
				if ( cell ) { cell.remove(); }
				syncCountFromServer( ctx, res.data );
				bnToast( t( 'removedFromAlbum', 'Removed from album' ), { tone: 'success' } );
			} else {
				toastRestError( res, t( 'removeFailed', 'Could not remove.' ) );
			}
		} catch ( err ) {
			bnToast( t( 'removeFailed', 'Could not remove.' ), { tone: 'danger' } );
		}
	} );
}

let detailCoverBound = false;
function bindDetailCover( ctx ) {
	if ( detailCoverBound ) { return; }
	detailCoverBound = true;
	document.addEventListener( 'click', async ( e ) => {
		const btn = e.target.closest( '[data-bn-album-cover]' );
		if ( ! btn ) { return; }
		e.preventDefault();
		e.stopPropagation();
		const id = parseInt( btn.getAttribute( 'data-bn-album-cover' ), 10 ) || 0;
		if ( ! id || ! ctx.activeAlbumId ) { return; }
		try {
			const res = await restFetch( '/me/albums/' + ctx.activeAlbumId, {
				method: 'PUT', nonce: cfg.nonce, toastOnError: false, body: { cover_media_id: id },
			} );
			if ( res.ok && res.data ) {
				ctx.albums = ( ctx.albums || [] ).map( ( a ) => ( a.id === ctx.activeAlbumId ? toCard( res.data ) : a ) );
				bnToast( t( 'coverSet', 'Cover updated' ), { tone: 'success' } );
			} else {
				toastRestError( res, t( 'coverFailed', 'Could not set the cover.' ) );
			}
		} catch ( err ) {
			bnToast( t( 'coverFailed', 'Could not set the cover.' ), { tone: 'danger' } );
		}
	} );
}

/* Keep the open album's count + the matching card count in sync after add/remove. */
function syncCountFromServer( ctx, data ) {
	if ( ! data || typeof data.media_count === 'undefined' ) { return; }
	const count = Number( data.media_count ) || 0;
	const label = count === 1 ? ( cfg.t.oneItem || '1 item' ) : ( cfg.t.nItems || '%d items' ).replace( '%d', String( count ) );
	ctx.activeAlbumCount = label;
	const card = ( ctx.albums || [] ).find( ( a ) => a.id === ctx.activeAlbumId );
	if ( card ) {
		ctx.albums = ctx.albums.map( ( a ) => ( a.id === ctx.activeAlbumId ? { ...a, countLabel: label } : a ) );
	}
}

/* ── Add-media picker (select from the owner's media grid) ─────────────────── */

function pickerGridEl() { return document.querySelector( '[data-bn-picker-grid]' ); }

/* Selection of media ids in the open picker (module-level, not reactive state). */
const pickerSel = [];

function clearPickerSel() {
	pickerSel.length = 0;
	syncPickerCount();
}

/**
 * Mark media as picked in the grid — used after an in-picker upload so the files the
 * member just chose are already selected and "Add" simply works.
 *
 * Applies the same class + selection array the click handler does, so a pre-selected
 * tile behaves exactly like a hand-picked one (clicking it deselects, the count is
 * right, Add sends it).
 *
 * @param {number[]} ids Media ids to select.
 */
function selectPickerIds( ids ) {
	const grid = pickerGridEl();
	if ( ! grid ) { return; }

	ids.forEach( ( id ) => {
		const tile = grid.querySelector( '.bn-media-tile[data-bn-media-id="' + id + '"]' );
		if ( ! tile ) { return; }
		tile.classList.add( 'is-picked' );
		if ( pickerSel.indexOf( id ) === -1 ) { pickerSel.push( id ); }
	} );

	syncPickerCount();
}

async function loadPicker( ctx ) {
	const grid = pickerGridEl();
	if ( ! grid ) { return; }
	grid.innerHTML = '<div class="bn-album-detail__loading"></div>';
	try {
		const res = await restFetch( '/users/' + ( Number( ctx.ownerId ) || 0 ) + '/media?per_page=48', {
			method: 'GET', nonce: ctx.restNonce, toastOnError: false,
		} );
		if ( ! res.ok ) {
			// A failed load is not an empty library — say so, and offer the retry.
			grid.innerHTML = errorState( 'picker', ( res.data && res.data.message ) || '' );
			return;
		}
		grid.innerHTML = ( res.data && res.data.html ) ? res.data.html : emptyAlbum();
	} catch ( e ) {
		grid.innerHTML = errorState( 'picker', '' );
	}
}

let pickerBound = false;
function bindPicker() {
	if ( pickerBound ) { return; }
	pickerBound = true;
	// Capture phase so this runs BEFORE the global lightbox's bubble-phase click
	// listener; stopImmediatePropagation then prevents the lightbox from opening
	// when a picker tile is tapped to select (the tile is a selection target here,
	// not a view target).
	document.addEventListener( 'click', ( e ) => {
		const grid = pickerGridEl();
		const picker = grid ? grid.closest( '.bn-album-picker' ) : null;
		if ( ! grid || ! picker || picker.hidden ) { return; }
		const tile = e.target.closest( '.bn-media-tile[data-bn-media-id]' );
		if ( ! tile || ! grid.contains( tile ) ) { return; }
		e.preventDefault();
		e.stopImmediatePropagation();
		const id = parseInt( tile.getAttribute( 'data-bn-media-id' ), 10 ) || 0;
		if ( ! id ) { return; }
		const picked = tile.classList.toggle( 'is-picked' );
		if ( picked ) {
			if ( pickerSel.indexOf( id ) === -1 ) { pickerSel.push( id ); }
		} else {
			const i = pickerSel.indexOf( id );
			if ( i !== -1 ) { pickerSel.splice( i, 1 ); }
		}
		syncPickerCount();
	}, true );
}

function syncPickerCount() {
	const island = document.querySelector( '[data-wp-interactive="buddynext/media-albums"]' );
	const btn = island ? island.querySelector( '[data-bn-picker-confirm]' ) : null;
	if ( btn ) {
		btn.disabled = pickerSel.length === 0;
		const label = btn.querySelector( '[data-bn-picker-count]' );
		if ( label ) { label.textContent = pickerSel.length ? ' (' + pickerSel.length + ')' : ''; }
	}
}

/* Strings the template's data-wp-context does not carry (imperative error/retry
 * copy) come from the server-injected state dictionary. Read once, after the
 * store is created; t() prefers the context dictionary and falls back to this. */
I18N = ( albumsStore.state && albumsStore.state.i18n ) || {};

export default albumsStore;
