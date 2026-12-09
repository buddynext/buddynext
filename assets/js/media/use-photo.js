/**
 * "Use as profile photo" / "Use as cover photo" from the media viewer.
 *
 * The viewer (media/lightbox.js, a classic script) fires `bn:use-photo` with
 * { kind: 'avatar'|'cover', src, nonce, strings } for a photo the member uploaded.
 * The photo is read back as a file and goes through the same crop (avatar) or
 * reposition (cover) window and the same POST /me/avatar or /me/cover as a new
 * upload, so storage, orientation and validation stay one path. The crop
 * windows load on first use only.
 *
 * @package BuddyNext
 */

document.addEventListener( 'bn:use-photo', async function ( event ) {
	const d       = event.detail || {};
	const strings = d.strings || {};
	const t       = ( k, fb ) => strings[ k ] || fb;
	const kind    = 'cover' === d.kind ? 'cover' : 'avatar';

	const [ { restFetch }, { bnToast, bnReloadWithToast } ] = await Promise.all( [
		import( '@buddynext/rest-client' ),
		import( '@buddynext/shell-dialog' ),
	] );
	const failed = t( 'cover' === kind ? 'coverSaveFailed' : 'avatarSaveFailed', 'cover' === kind ? 'Cover could not be saved' : 'Avatar could not be saved' );

	let file;
	try {
		const res = await fetch( d.src, { credentials: 'same-origin' } );
		const blob = res.ok ? await res.blob() : null;
		if ( ! blob || ! /^image\//.test( blob.type ) ) { throw new Error( 'unavailable' ); }
		file = blob;
	} catch ( e ) {
		bnToast( t( 'photoUnavailable', 'This photo could not be opened. Try again.' ), { tone: 'danger' } );
		return;
	}

	const send = ( fd ) => restFetch( '/me/' + kind, { method: 'POST', nonce: d.nonce, body: fd, toastOnError: false } );
	const done = () => bnReloadWithToast( t( 'cover' === kind ? 'coverPhotoUpdated' : 'profilePhotoUpdated', 'cover' === kind ? 'Cover photo updated.' : 'Profile photo updated.' ), { tone: 'success' } );

	if ( 'cover' === kind ) {
		const { openCoverReposModal } = await import( '@buddynext/cover-reposition' );
		// Apply saves from inside the window: a refused save keeps it open with the reason.
		// Frame to the real cover shape when the profile hero is on this page; elsewhere the window's default.
		const hero  = document.querySelector( '[data-bn-hero-cover]' );
		const focal = await openCoverReposModal( file, t, {
			aspect: hero && hero.clientHeight ? hero.clientWidth / hero.clientHeight : 0,
			onApply: ( f ) => {
				const fd = new FormData();
				fd.append( 'cover', file, 'cover.' + ( { 'image/png': 'png', 'image/webp': 'webp', 'image/gif': 'gif' }[ file.type ] || 'jpg' ) );
				fd.append( 'focal_x', String( f.x ) );
				fd.append( 'focal_y', String( f.y ) );
				fd.append( 'focal_zoom', String( f.zoom ) );
				return send( fd ).then( ( res ) => {
					if ( ! res.ok ) { throw new Error( ( res.data && res.data.message ) || failed ); }
				} );
			},
		} );
		if ( focal ) { done(); }
		return;
	}

	const { openAvatarCropModal } = await import( '@buddynext/avatar-crop' );
	const cropped = await openAvatarCropModal( file, t );
	if ( ! cropped ) { return; }
	const fd = new FormData();
	fd.append( 'avatar', cropped, 'avatar.jpg' );
	const res = await send( fd ).catch( () => null );
	if ( res && res.ok ) {
		done();
		return;
	}
	bnToast( ( res && res.data && res.data.message ) || failed, { tone: 'danger' } );
} );
