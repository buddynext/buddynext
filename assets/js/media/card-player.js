/* BuddyNext - playable video and audio feed cards.
 *
 * The card (MediaRenderer::feed_card) carries a preload="none" element, so nothing loads until play.
 * Delegated on document, so cards added by infinite scroll or client-side navigation work with no init.
 * One clip plays at a time. With JS blocked the play control is a plain link to the media page.
 */
( function () {
	'use strict';

	var SEL = '[data-bn-media-card]';

	function clock( s ) {
		s = Math.max( 0, Math.floor( s || 0 ) );
		var h = Math.floor( s / 3600 ), m = Math.floor( ( s % 3600 ) / 60 ), r = s % 60;
		return ( h ? h + ':' + ( m < 10 ? '0' : '' ) + m : m ) + ':' + ( r < 10 ? '0' : '' ) + r;
	}

	function parts( card ) {
		return {
			media: card.querySelector( '.bn-media-card__media' ),
			play: card.querySelector( '[data-bn-card-play]' ),
			seek: card.querySelector( '.bn-media-card__seek' ),
			time: card.querySelector( '.bn-media-card__time' )
		};
	}

	function label( p, playing ) {
		if ( p.play ) { p.play.setAttribute( 'aria-label', p.play.getAttribute( playing ? 'data-label-pause' : 'data-label-play' ) ); }
	}

	function paint( card ) {
		var p = parts( card ), m = p.media;
		if ( ! m || card.classList.contains( 'is-failed' ) ) { return; }
		var total = isFinite( m.duration ) && m.duration > 0 ? m.duration : 0;
		if ( p.seek && total ) { p.seek.value = String( ( m.currentTime / total ) * 100 ); }
		// A tile draws its thin progress line from this.
		if ( total ) { card.style.setProperty( '--bn-progress', ( ( m.currentTime / total ) * 100 ) + '%' ); }
		if ( ! p.time ) { return; }
		var len = p.time.getAttribute( 'data-length' ) || '';
		p.time.textContent = m.currentTime > 0 || ! m.paused ? clock( m.currentTime ) + ' / ' + ( total ? clock( total ) : len ) : len;
	}

	function toggle( card ) {
		var p = parts( card );
		if ( ! p.media ) { return; }
		if ( p.media.paused ) {
			var started = p.media.play();
			if ( started && started.catch ) { started.catch( function ( err ) {
				// A pause or another clip aborts a pending play(), and autoplay policy refuses it: neither is a bad file.
				// A real media failure also fires the element's error event, handled below.
				if ( err && 'NotSupportedError' === err.name ) { fail( card ); }
			} ); }
		} else {
			p.media.pause();
		}
	}

	// A file the browser cannot play: the control becomes the plain link it already is.
	function fail( card ) {
		var p = parts( card );
		card.setAttribute( 'data-failed', '1' );
		card.classList.remove( 'is-playing', 'is-started' );
		if ( p.media ) { p.media.removeAttribute( 'controls' ); }
		label( p, false );
		// A card with a media page opens it; a bubble or tile with none says so in place.
		var href = p.play && p.play.getAttribute( 'href' );
		if ( href ) {
			window.location.assign( href );
		} else if ( p.time ) {
			card.classList.add( 'is-failed' );
			if ( p.seek ) { p.seek.disabled = true; }
			p.time.textContent = p.time.getAttribute( 'data-error' ) || '';
		}
	}

	document.addEventListener( 'click', function ( e ) {
		var btn = e.target.closest && e.target.closest( '[data-bn-card-play]' );
		var card = btn && btn.closest( SEL );
		if ( ! card || card.getAttribute( 'data-failed' ) ) { return; }
		e.preventDefault();
		toggle( card );
	} );

	// A link answers Enter by itself; the button it plays as also answers Space.
	document.addEventListener( 'keydown', function ( e ) {
		if ( ' ' !== e.key || ! e.target.matches || ! e.target.matches( '[data-bn-card-play]' ) ) { return; }
		e.preventDefault();
		e.target.click();
	} );

	document.addEventListener( 'input', function ( e ) {
		var card = e.target.closest && e.target.closest( SEL );
		if ( ! card || ! e.target.classList.contains( 'bn-media-card__seek' ) ) { return; }
		var m = parts( card ).media;
		if ( m && isFinite( m.duration ) ) { m.currentTime = ( e.target.value / 100 ) * m.duration; paint( card ); }
	} );

	// Media events do not bubble: listen in the capture phase.
	document.addEventListener( 'play', function ( e ) {
		var m = e.target, card = m.closest && m.closest( SEL );
		// Only one clip at a time, ours or a tile's.
		Array.prototype.forEach.call( document.querySelectorAll( 'video, audio' ), function ( other ) {
			if ( other !== m && ! other.paused ) { other.pause(); }
		} );
		if ( ! card ) { return; }
		var p = parts( card );
		card.classList.add( 'is-playing', 'is-started' );
		if ( 'VIDEO' === m.tagName ) { m.controls = true; }
		if ( p.seek ) { p.seek.disabled = false; }
		label( p, true );
	}, true );

	document.addEventListener( 'pause', function ( e ) {
		var card = e.target.closest && e.target.closest( SEL );
		if ( ! card ) { return; }
		card.classList.remove( 'is-playing' );
		label( parts( card ), false );
		paint( card );
	}, true );

	document.addEventListener( 'ended', function ( e ) {
		var card = e.target.closest && e.target.closest( SEL );
		if ( card ) { card.classList.remove( 'is-playing' ); label( parts( card ), false ); paint( card ); }
	}, true );

	document.addEventListener( 'timeupdate', function ( e ) {
		var card = e.target.closest && e.target.closest( SEL );
		if ( card ) { paint( card ); }
	}, true );

	document.addEventListener( 'error', function ( e ) {
		var card = e.target.closest && e.target.closest( SEL );
		if ( card && e.target.matches && e.target.matches( '.bn-media-card__media' ) ) { fail( card ); }
	}, true );
}() );
