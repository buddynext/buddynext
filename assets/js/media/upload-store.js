/**
 * BuddyNext member media upload store (Interactivity API).
 *
 * Powers the owner-only upload composer on the profile Media tab. BuddyNext owns
 * 100% of this experience — no WPMediaVerse CSS/JS is loaded. Files POST to
 * buddynext/v1/me/media, which hands them to the engine's ingestion service
 * server-side; on success the gallery region is refreshed from
 * buddynext/v1/users/{id}/media so tile markup stays single-sourced in PHP
 * (MediaRenderer). Owner tiles get a hover delete control wired by delegation.
 *
 * All config + translated strings arrive via the island's data-wp-context
 * (seeded server-side), so there are no window globals and no inline scripts.
 *
 * Store namespace: buddynext/media
 */

import { store, getContext, withSyncEvent } from '@wordpress/interactivity';
import { restFetch } from '@buddynext/rest-client';
import { onNavReady } from '@buddynext/nav-init';
import { bnToast, bnConfirm } from '@buddynext/shell-dialog';
import { validateMedia, mediaPreview, mediaKind, uploadMedia, deleteMedia } from '@buddynext/upload-core';

/* Staged File objects are not reactive state (only their display metadata is),
 * so they live in a module buffer keyed by the island element. */
const fileBuffers = new WeakMap();

/* Captured from the island context at init so the document-delegated delete
 * handler (which runs outside any element context) has the nonce + strings. */
let cfg = { nonce: '', owner: 0, t: {} };

function t( key, fallback ) {
	return cfg.t && Object.prototype.hasOwnProperty.call( cfg.t, key ) ? cfg.t[ key ] : fallback;
}

function islandEl() {
	return document.querySelector( '[data-wp-interactive="buddynext/media"]' );
}

function buffer() {
	const el = islandEl();
	if ( ! el ) {
		return [];
	}
	if ( ! fileBuffers.has( el ) ) {
		fileBuffers.set( el, [] );
	}
	return fileBuffers.get( el );
}

/* Validate a File via the shared core, threading this composer's i18n strings. */
function validate( file, ctx ) {
	return validateMedia( file, {
		maxSizeMB:   ctx.maxSizeMB,
		badTypeMsg:  ctx.t.badType,
		tooLargeMsg: ( ctx.t.tooLarge || 'File is larger than the %d MB allowed.' ).replace( '%d', String( Number( ctx.maxSizeMB ) || 0 ) ),
	} );
}

/* Mirror the File buffer into reactive display state. Per-item booleans are
 * precomputed because Interactivity directives resolve a property path, not an
 * expression (no `status === 'done'` in the template). */
function syncStaged( ctx ) {
	ctx.staged = buffer().map( ( s, i ) => ( {
		idx:         i,
		name:        s.name,
		preview:     s.preview,
		kind:        s.kind,
		status:      s.status,
		error:       s.error || '',
		isImage:      !! s.preview,
		isImageKind:  s.kind === 'image',
		thumbLoading: ( s.kind === 'image' || s.kind === 'video' ) && ! s.preview,
		isQueued:     s.status === 'queued',
		isUploading:  s.status === 'uploading',
		// A queued file in a running batch says it is next, like the composer.
		percentText:  s.status === 'uploading' ? ( s.percent || 0 ) + '%' : ( s.status === 'queued' && ctx.uploading ? ( ctx.t.waiting || 'Waiting' ) : '' ),
		showPercent:  s.status === 'uploading' || ( s.status === 'queued' && !! ctx.uploading ),
		isDone:       s.status === 'done',
		isError:      s.status === 'error',
	} ) );
	ctx.hasStaged = ctx.staged.length > 0;
}

function addFiles( ctx, fileList ) {
	const buf = buffer();
	const maxFiles = Number( ctx.maxFiles ) || 10;
	let rejected = '';
	const fresh = [];
	for ( const file of Array.from( fileList ) ) {
		if ( buf.length >= maxFiles ) {
			rejected = ( ctx.t.tooMany || 'You can upload up to %d files at once.' ).replace( '%d', String( maxFiles ) );
			break;
		}
		const err = validate( file, ctx );
		const kind = mediaKind( file );
		const item = {
			file,
			name:    file.name,
			kind,
			preview: '',
			status:  err ? 'error' : 'queued',
			error:   err,
		};
		buf.push( item );
		if ( ! err && ( 'image' === kind || 'video' === kind ) ) {
			fresh.push( item );
		}
	}
	ctx.errorMsg = rejected;
	syncStaged( ctx );

	// Generate the small thumbnails asynchronously so a large source image never
	// blocks staging or upload; the tile shows its placeholder until ready.
	fresh.forEach( ( item ) => {
		mediaPreview( item.file ).then( ( url ) => {
			item.preview = url;
			syncStaged( ctx );
		} );
	} );
}

const mediaStore = store( 'buddynext/media', {
	state: {
		get privacyIsPublic() { return getContext().privacy === 'public'; },
		get canUpload() {
			const c = getContext();
			return c.hasStaged && ! c.uploading && c.staged.some( ( s ) => s.status === 'queued' );
		},
	},
	actions: {
		openPicker() {
			const input = islandEl()?.querySelector( '.bn-mu-input' );
			if ( input ) {
				input.click();
			}
		},
		onDragOver: withSyncEvent( function ( event ) {
			event.preventDefault();
			getContext().dragOver = true;
		} ),
		onDragLeave() {
			getContext().dragOver = false;
		},
		onDrop: withSyncEvent( function ( event ) {
			event.preventDefault();
			const ctx = getContext();
			ctx.dragOver = false;
			if ( event.dataTransfer && event.dataTransfer.files ) {
				addFiles( ctx, event.dataTransfer.files );
			}
		} ),
		onFileSelect( event ) {
			const ctx = getContext();
			if ( event.target.files && event.target.files.length ) {
				addFiles( ctx, event.target.files );
			}
			event.target.value = '';
		},
		removeStaged( event ) {
			const ctx = getContext();
			const idx = parseInt( event.target.closest( '[data-index]' )?.getAttribute( 'data-index' ) || '-1', 10 );
			const buf = buffer();
			if ( idx >= 0 && idx < buf.length ) {
				if ( buf[ idx ].preview ) {
					URL.revokeObjectURL( buf[ idx ].preview );
				}
				buf.splice( idx, 1 );
				syncStaged( ctx );
			}
		},
		setPrivacy( event ) {
			getContext().privacy = event.target.value;
		},
		clearStaged() {
			const ctx = getContext();
			buffer().forEach( ( s ) => s.preview && URL.revokeObjectURL( s.preview ) );
			buffer().length = 0;
			ctx.errorMsg = '';
			syncStaged( ctx );
		},

		/* Upload queued files sequentially via the shared REST client, then
		 * refresh the gallery from the server. Failed files are kept + marked so
		 * the member can retry; the batch never aborts on one failure. */
		async startUpload() {
			const ctx = getContext();
			if ( ctx.uploading ) {
				return;
			}
			const buf = buffer();
			if ( ! buf.some( ( s ) => s.status === 'queued' ) ) {
				return;
			}

			ctx.uploading = true;
			ctx.errorMsg = '';
			syncStaged( ctx ); // Queued tiles now read "Waiting".
			let okCount = 0;
			let dupCount = 0;

			for ( const item of buf ) {
				if ( item.status !== 'queued' ) {
					continue;
				}
				item.status = 'uploading';
				item.percent = 0;
				syncStaged( ctx );

				// Uploaded on an earlier try whose post was refused: only the post is left to do.
				const out = item.mediaId ? { ok: true, mediaId: item.mediaId } : await uploadMedia( item.file, {
					nonce:     ctx.restNonce,
					// Percent sent; re-sync only when the whole number changes.
					onProgress: ( percent ) => {
						if ( percent !== item.percent ) {
							item.percent = percent;
							syncStaged( ctx );
						}
					},
					privacy:   ctx.privacy || 'public',
					// Send the captured frame so a posterless video keeps its real poster in the feed.
					thumbnail: 'video' === item.kind ? item.preview : '',
					// Present when this staging surface belongs to a space; 0 on the
					// profile Media tab, which is a personal drive by definition.
					spaceId:   parseInt( ctx.spaceId, 10 ) || 0,
				} );
				if ( out.ok ) {
					item.status = 'done';
					item.mediaId = out.mediaId;
					okCount++;
					if ( out.duplicate ) {
						dupCount++;
					}
				} else {
					item.status = 'error';
					item.error = out.message || ( ctx.t.failed || 'Upload failed.' );
				}
				syncStaged( ctx );
			}

			ctx.uploading = false;

			if ( okCount > 0 ) {
				// The whole batch becomes ONE feed post carrying all the media —
				// the mainstream-social model (uploading photos = posting them).
				// The media also surfaces in the Media tab via the author gallery.
				const postedIds = buf
					.filter( ( s ) => s.status === 'done' && s.mediaId )
					.map( ( s ) => s.mediaId );
				let posted = false;
				let refusal = '';
				if ( postedIds.length ) {
					try {
						const postSpaceId = parseInt( ctx.spaceId, 10 ) || 0;
						const postBody = {
							type:      'photo',
							content:   '',
							media_ids: postedIds,
							// A space post's audience is the space's members, so it carries
							// the POST-privacy value `space_members` (not the media-privacy
							// `space` the file itself was stored with). The bridge derives
							// each attached photo's privacy from this on post-create
							// (media_privacy_for_post: space_members -> space); sending the
							// media value here instead lands on the map's `private` default
							// and the space could not see its own photo.
							privacy:   postSpaceId > 0 ? 'space_members' : ( ctx.privacy || 'public' ),
						};
						// A space upload posts to the space, not the global feed. The
						// controller reads `space_id`; without it the post lands with
						// space_id null and renders site-wide (feed/composer.js does the
						// same for its space posts).
						if ( postSpaceId > 0 ) {
							postBody.space_id = postSpaceId;
						}
						const pres = await restFetch( '/posts', {
							method:       'POST',
							nonce:        ctx.restNonce,
							body:         postBody,
							toastOnError: false,
						} );
						posted = !! ( pres && pres.ok );
						refusal = ( pres && pres.data && pres.data.message ) || '';
					} catch ( e ) {
						posted = false;
					}
				}

				if ( postedIds.length && ! posted ) {
					// No post, so nothing shows in the feed or a space yet: keep the files here and say so.
					buf.forEach( ( s ) => {
						if ( s.status === 'done' ) {
							s.status = 'queued';
						}
					} );
					ctx.errorMsg = ( refusal ? refusal + ' ' : '' ) + ( ctx.t.notShared || 'Your files are uploaded, but the post was not shared. Press Upload to try again.' );
					syncStaged( ctx );
					return;
				}

				await refreshGallery( ctx );
				for ( let i = buf.length - 1; i >= 0; i-- ) {
					if ( buf[ i ].status === 'done' ) {
						if ( buf[ i ].preview ) {
							URL.revokeObjectURL( buf[ i ].preview );
						}
						buf.splice( i, 1 );
					}
				}
				syncStaged( ctx );

				let msg = posted
					? ( ctx.t.shared || '%d uploaded and shared to your feed.' ).replace( '%d', String( okCount ) )
					: ( ctx.t.uploaded || '%d uploaded.' ).replace( '%d', String( okCount ) );
				if ( dupCount > 0 ) {
					msg += ' ' + ( ctx.t.dup || '%d already in your library.' ).replace( '%d', String( dupCount ) );
				}
				bnToast( msg, { tone: 'success' } );
			}

			if ( buf.some( ( s ) => s.status === 'error' ) ) {
				bnToast( ctx.t.someFailed || 'Some files could not be uploaded.', { tone: 'danger' } );
			}
		},
	},
	callbacks: {
		initComposer() {
			const ctx = getContext();
			ctx.staged = ctx.staged || [];
			ctx.hasStaged = false;
			ctx.dragOver = false;
			ctx.uploading = false;
			ctx.errorMsg = '';
			ctx.privacy = ctx.privacy || 'public';
			// Capture config for the document-delegated delete handler.
			cfg = { nonce: ctx.restNonce, owner: Number( ctx.ownerId ) || 0, t: ctx.t || {} };
			onNavReady( () => {
				enhanceOwnerTiles();
				bindRegionDelete();
			} );
		},
	},
} );

/* ── Gallery region helpers (imperative, sibling DOM outside the island) ───── */

function regionEl() {
	return document.querySelector( '[data-bn-media-region]' );
}

async function refreshGallery( ctx ) {
	const region = regionEl();
	if ( ! region ) {
		return;
	}
	// A space Media grid is server-rendered from the space's posts (there is no
	// per-space media REST list to fetch tiles from, unlike a member's own drive),
	// so reload to show the just-shared photo — the same honest refresh the Files
	// tab uses after an upload.
	if ( ( parseInt( ctx.spaceId, 10 ) || 0 ) > 0 ) {
		window.location.reload();
		return;
	}
	const owner = Number( ctx.ownerId ) || 0;
	try {
		const res = await restFetch( '/users/' + owner + '/media?page=1&per_page=24', {
			method:       'GET',
			nonce:        ctx.restNonce,
			toastOnError: false,
		} );
		if ( res.ok && res.data ) {
			const html = res.data.html || '';
			// `html` is BuddyNext's own server-rendered, pre-escaped MediaRenderer
			// markup from our endpoint (every URL/attr escaped server-side) — the
			// same string the PHP template echoes. Not user free-text.
			region.innerHTML = html
				? '<div class="bn-card bn-profile-media-card">' + html + '</div>'
				: emptyState();
			enhanceOwnerTiles();
		}
	} catch ( e ) {
		/* Keep the existing grid on a refresh failure. */
	}
}

function emptyState() {
	const span = document.createElement( 'span' );
	span.textContent = t( 'empty', 'No media uploaded yet.' );
	return '<div class="bn-empty-state"><div class="bn-empty-title">' + span.innerHTML + '</div></div>';
}

/* Wrap each owner tile in a positioned cell with a hover delete control. A tile
 * is a <button>, so the delete control must be a SIBLING overlay, not a child. */
function enhanceOwnerTiles() {
	const region = regionEl();
	if ( ! region || region.getAttribute( 'data-bn-owner' ) !== '1' || region.getAttribute( 'data-bn-can-delete' ) !== '1' ) {
		return;
	}
	region.querySelectorAll( '.bn-media-gallery > .bn-media-tile[data-bn-media-id]' ).forEach( ( tile ) => {
		const id = tile.getAttribute( 'data-bn-media-id' );
		const cell = document.createElement( 'div' );
		cell.className = 'bn-media-cell';
		tile.parentNode.insertBefore( cell, tile );
		cell.appendChild( tile );
		const del = document.createElement( 'button' );
		del.type = 'button';
		del.className = 'bn-media-cell__delete';
		del.setAttribute( 'data-bn-media-delete', id );
		// Same word as its confirm ("Remove this media?"), shown on hover too.
		del.setAttribute( 'aria-label', t( 'remove', 'Remove' ) );
		del.title = t( 'remove', 'Remove' );
		del.textContent = '×';
		cell.appendChild( del );
	} );
}

let regionDeleteBound = false;
function bindRegionDelete() {
	if ( regionDeleteBound ) {
		return;
	}
	regionDeleteBound = true;
	document.addEventListener( 'click', async ( e ) => {
		const btn = e.target.closest( '[data-bn-media-delete]' );
		if ( ! btn ) {
			return;
		}
		e.preventDefault();
		e.stopPropagation();
		const id = parseInt( btn.getAttribute( 'data-bn-media-delete' ), 10 ) || 0;
		if ( ! id ) {
			return;
		}
		// A photo shared into a space is still the member's to delete, but it is
		// also sitting in somebody's shared album. Say so BEFORE the delete, or
		// the space's gallery quietly develops holes and nobody knows why.
		let body = t( 'confirmDeleteBody', '' );
		try {
			const usage = await restFetch( '/me/media/' + id + '/usage', {
				method: 'GET', nonce: cfg.nonce, toastOnError: false,
			} );
			const albums = ( usage.ok && usage.data && Array.isArray( usage.data.space_albums ) )
				? usage.data.space_albums
				: [];
			if ( albums.length ) {
				body += ' ' + t( 'confirmDeleteInSpaces', 'It will also be removed from these space albums: %s' )
					.replace( '%s', albums.map( ( a ) => a.title ).join( ', ' ) );
			}
			if ( usage.ok && usage.data && usage.data.in_post ) {
				body += ' ' + t( 'confirmDeleteInPost', '' );
			}
		} catch ( e ) {
			// The warning is a courtesy; never block a delete because it failed.
		}

		const ok = await bnConfirm( {
			title:        t( 'confirmDeleteTitle', 'Remove this media?' ),
			body:         body,
			confirmLabel: t( 'remove', 'Remove' ),
			tone:         'danger',
		} );
		if ( ! ok ) {
			return;
		}
		const removed = await deleteMedia( id, cfg.nonce );
		if ( removed ) {
			const cell = btn.closest( '.bn-media-cell' );
			if ( cell ) {
				cell.remove();
			}
			bnToast( t( 'removed', 'Media removed' ), { tone: 'success' } );
		} else {
			bnToast( t( 'removeFailed', 'Could not remove.' ), { tone: 'danger' } );
		}
	} );
}

export default mediaStore;
