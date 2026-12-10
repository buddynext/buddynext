/**
 * Avatar crop dialog: the picture on a canvas under a circular mask. The member
 * drags (or uses the arrow keys) to position it and scrolls or slides to zoom.
 * Resolves to a 512x512 JPEG blob for POST /me/avatar, or null when cancelled.
 *
 * Shared by Edit Profile (buddynext/profile) and "Use as profile photo" in the
 * media viewer (media/use-photo.js), so both crop the same way.
 * No external library: Canvas API and pointer events only.
 *
 * @package BuddyNext
 */

import { bnToast, trapFocus } from '@buddynext/shell-dialog';

/**
 * Open the crop dialog.
 *
 * @param {Blob}     file   Picture to crop.
 * @param {Function} [t]    Translator `(key, fallback) => string`; fallbacks are used when omitted.
 * @param {Object}   [opts]
 * @param {Element}  [opts.opener] Control that focus returns to on close (defaults to the focused element).
 * @return {Promise<Blob|null>} The cropped JPEG, or null when cancelled or unreadable.
 */
export function openAvatarCropModal( file, t, opts ) {
	const tr     = 'function' === typeof t ? t : ( k, fb ) => fb;
	const opener = ( opts && opts.opener ) || null;
	return new Promise( ( resolve ) => {
		const url = URL.createObjectURL( file );
		const img = new Image();
		const unreadable = () => {
			URL.revokeObjectURL( url );
			bnToast( tr( 'avatarUnreadable', 'That picture could not be opened. Choose a different JPG, PNG, GIF or WebP file.' ), { tone: 'danger' } );
			resolve( null );
		};
		// A source the browser never finishes decoding must not leave the member waiting on nothing.
		const giveUp = window.setTimeout( unreadable, 20000 );
		img.onload = () => {
			window.clearTimeout( giveUp );
			// Past ~50 megapixels a canvas copy can run the tab out of memory (the server refuses such files too).
			if ( img.naturalWidth * img.naturalHeight > 50000000 ) {
				unreadable();
				return;
			}
			URL.revokeObjectURL( url );
			renderCropModal( img, resolve, tr, opener );
		};
		img.onerror = () => {
			window.clearTimeout( giveUp );
			unreadable();
		};
		img.src = url;
	} );
}

function renderCropModal( img, resolve, t, avatarOpener ) {
	const SIZE   = 360; // canvas square side
	const OUTPUT = 512; // exported JPEG side

	// Where focus goes back on close: the control that opened the picker (remembered at the click, since the file
	// chooser runs between the click and here).
	const opener = avatarOpener || document.activeElement;

	const overlay = document.createElement( 'div' );
	overlay.className = 'bn-avatar-crop-overlay';
	overlay.setAttribute( 'role', 'dialog' );
	overlay.setAttribute( 'aria-modal', 'true' );
	overlay.setAttribute( 'aria-label', t( 'cropAvatar', 'Crop avatar' ) );

	const panel = document.createElement( 'div' );
	panel.className = 'bn-avatar-crop-panel';

	const title = document.createElement( 'h2' );
	title.className = 'bn-avatar-crop-title';
	title.textContent = t( 'positionAvatar', 'Position your avatar' );
	panel.appendChild( title );

	const stage = document.createElement( 'div' );
	stage.className = 'bn-avatar-crop-stage';
	stage.style.width  = SIZE + 'px';
	stage.style.height = SIZE + 'px';
	const canvas = document.createElement( 'canvas' );
	canvas.width  = SIZE;
	canvas.height = SIZE;
	canvas.className = 'bn-avatar-crop-canvas';
	// Keyboard framing: the arrow keys move the picture under the mask, as dragging does.
	canvas.tabIndex = 0;
	canvas.setAttribute( 'role', 'img' );
	canvas.setAttribute( 'aria-label', t( 'cropAvatarCanvas', 'Avatar preview. Use the arrow keys to move the picture.' ) );
	canvas.addEventListener( 'keydown', ( e ) => {
		const step = e.shiftKey ? 30 : 10;
		const move = { ArrowLeft: [ step, 0 ], ArrowRight: [ -step, 0 ], ArrowUp: [ 0, step ], ArrowDown: [ 0, -step ] }[ e.key ];
		if ( ! move ) { return; }
		e.preventDefault();
		tx += move[ 0 ];
		ty += move[ 1 ];
		draw();
	} );
	stage.appendChild( canvas );
	panel.appendChild( stage );

	const ctx = canvas.getContext( '2d' );

	// Fit the image inside the canvas with cover semantics.
	const minScale = Math.max( SIZE / img.width, SIZE / img.height );
	let scale = minScale;
	let tx = ( SIZE - img.width * scale ) / 2;
	let ty = ( SIZE - img.height * scale ) / 2;

	const clampOffsets = () => {
		const w = img.width * scale;
		const h = img.height * scale;
		// Constrain so the image always covers the canvas.
		tx = Math.min( 0, Math.max( SIZE - w, tx ) );
		ty = Math.min( 0, Math.max( SIZE - h, ty ) );
	};

	const draw = () => {
		clampOffsets();
		ctx.clearRect( 0, 0, SIZE, SIZE );
		ctx.drawImage( img, tx, ty, img.width * scale, img.height * scale );
		// Circular mask overlay — dim the corners.
		ctx.save();
		ctx.fillStyle = 'rgba(0,0,0,0.4)';
		ctx.fillRect( 0, 0, SIZE, SIZE );
		ctx.globalCompositeOperation = 'destination-out';
		ctx.beginPath();
		ctx.arc( SIZE / 2, SIZE / 2, SIZE / 2 - 8, 0, Math.PI * 2 );
		ctx.fill();
		ctx.restore();
		// Stroke the crop circle for definition.
		ctx.strokeStyle = '#fff';
		ctx.lineWidth = 2;
		ctx.beginPath();
		ctx.arc( SIZE / 2, SIZE / 2, SIZE / 2 - 8, 0, Math.PI * 2 );
		ctx.stroke();
	};

	// Pointer drag.
	let dragging = false;
	let lastX = 0;
	let lastY = 0;
	canvas.addEventListener( 'pointerdown', ( e ) => {
		dragging = true;
		lastX = e.clientX;
		lastY = e.clientY;
		canvas.setPointerCapture( e.pointerId );
	} );
	canvas.addEventListener( 'pointermove', ( e ) => {
		if ( ! dragging ) { return; }
		tx += e.clientX - lastX;
		ty += e.clientY - lastY;
		lastX = e.clientX;
		lastY = e.clientY;
		draw();
	} );
	canvas.addEventListener( 'pointerup', () => { dragging = false; } );
	canvas.addEventListener( 'pointercancel', () => { dragging = false; } );

	// Wheel zoom — zoom around the centre.
	canvas.addEventListener( 'wheel', ( e ) => {
		e.preventDefault();
		const factor = e.deltaY < 0 ? 1.05 : 0.95;
		const newScale = Math.max( minScale, Math.min( 5, scale * factor ) );
		// Keep canvas centre point under the cursor.
		const cx = SIZE / 2;
		const cy = SIZE / 2;
		tx = cx - ( ( cx - tx ) / scale ) * newScale;
		ty = cy - ( ( cy - ty ) / scale ) * newScale;
		scale = newScale;
		draw();
	}, { passive: false } );

	// Slider zoom for accessibility / non-wheel devices.
	const slider = document.createElement( 'input' );
	slider.type = 'range';
	// 100 == minScale == the image exactly covering the crop frame. Below that the
	// image is smaller than the frame and the uncovered area is not part of the
	// picture at all — which the JPEG export then bakes in as solid black. The
	// wheel handler already clamps to minScale; the slider was the one way in.
	// Every mainstream cropper (Instagram, X) clamps minimum zoom to "fills frame"
	// for the same reason.
	slider.min  = '100';
	slider.max  = '300';
	slider.value = '100';
	slider.className = 'bn-avatar-crop-zoom';
	slider.setAttribute( 'aria-label', t( 'zoom', 'Zoom' ) );
	slider.addEventListener( 'input', () => {
		// Defensive floor as well as the min attribute: a browser that ignores
		// min, or a future change to it, must not be able to reintroduce the
		// uncovered-area case.
		const newScale = Math.max( minScale, minScale * ( parseInt( slider.value, 10 ) / 100 ) );
		const cx = SIZE / 2;
		const cy = SIZE / 2;
		tx = cx - ( ( cx - tx ) / scale ) * newScale;
		ty = cy - ( ( cy - ty ) / scale ) * newScale;
		scale = newScale;
		draw();
	} );
	panel.appendChild( slider );

	// Action row.
	const actions = document.createElement( 'div' );
	actions.className = 'bn-avatar-crop-actions';
	const cancel = document.createElement( 'button' );
	cancel.type = 'button';
	cancel.className = 'bn-btn';
	cancel.dataset.variant = 'ghost';
	cancel.textContent = t( 'cancel', 'Cancel' );
	const apply = document.createElement( 'button' );
	apply.type = 'button';
	apply.className = 'bn-btn';
	apply.dataset.variant = 'primary';
	apply.textContent = t( 'apply', 'Apply' );
	actions.appendChild( cancel );
	actions.appendChild( apply );
	panel.appendChild( actions );

	// Tab stays inside the dialog (aria-modal promises it) and the focus goes back where it came from.
	let releaseTrap = null;
	const cleanup = ( value ) => {
		if ( releaseTrap ) { releaseTrap(); releaseTrap = null; }
		overlay.remove();
		document.removeEventListener( 'keydown', onKey );
		if ( opener && 'function' === typeof opener.focus && document.contains( opener ) ) { opener.focus(); }
		resolve( value );
	};

	cancel.addEventListener( 'click', () => cleanup( null ) );
	overlay.addEventListener( 'click', ( e ) => {
		if ( e.target === overlay ) { cleanup( null ); }
	} );

	apply.addEventListener( 'click', () => {
		// Render at OUTPUT × OUTPUT (no mask overlay) for upload.
		const out = document.createElement( 'canvas' );
		out.width  = OUTPUT;
		out.height = OUTPUT;
		const outCtx = out.getContext( '2d' );
		const ratio = OUTPUT / SIZE;
		// Fill before drawing. The context starts fully TRANSPARENT, and toBlob()
		// below encodes image/jpeg, which has no alpha — browsers composite those
		// untouched pixels onto BLACK, so any area the image does not cover is
		// baked black into the uploaded file before the request is even made.
		//
		// The min-zoom clamp above stops the large uncovered area, but this is not
		// redundant: at exactly minScale the drawn width is a float, and sub-pixel
		// rounding can leave a 1px uncovered seam on an edge — which JPEG renders
		// as a black hairline. It also keeps apply() correct by construction,
		// since it reads the raw tx/ty/scale closure vars and does not re-clamp.
		outCtx.fillStyle = '#ffffff';
		outCtx.fillRect( 0, 0, OUTPUT, OUTPUT );
		outCtx.drawImage(
			img,
			tx * ratio,
			ty * ratio,
			img.width * scale * ratio,
			img.height * scale * ratio
		);
		// toBlob can yield null if the browser fails to encode (rare, but real).
		// Surface it as an error instead of silently resolving null (which the
		// caller treats as a cancel), so the user knows the crop did not apply.
		out.toBlob( ( blob ) => {
			if ( ! blob ) {
				bnToast( t( 'couldNotProcessImage', 'Could not process the image. Try a different file.' ), { tone: 'danger' } );
				cleanup( null );
				return;
			}
			cleanup( blob );
		}, 'image/jpeg', 0.9 );
	} );

	const onKey = ( e ) => {
		if ( e.key === 'Escape' ) { cleanup( null ); }
		// Enter applies from the picture or the slider; on Cancel it is Cancel's own press.
		if ( e.key === 'Enter' && ! ( e.target && e.target.closest && e.target.closest( 'button' ) ) ) { apply.click(); }
	};
	document.addEventListener( 'keydown', onKey );

	overlay.appendChild( panel );
	document.body.appendChild( overlay );
	draw();
	// Focus goes in (the first control, the zoom slider) and Tab is held inside until the dialog closes.
	releaseTrap = trapFocus( overlay );
	slider.focus();
}
