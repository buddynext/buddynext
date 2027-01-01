/* BuddyNext — interactive media lightbox.
 *
 * BN-owned UX (no WPMediaVerse JS). Binds to media tiles rendered by
 * BuddyNext\Media\MediaRenderer (`[data-bn-media-id]` image/video buttons),
 * opens the BN lightbox shell (templates/partials/media-lightbox.php) with a
 * media stage + an interaction panel, and drives the panel (author, views,
 * reactions, favorite, share, download, open, comments) by calling the engine
 * REST routes (mvs/v1/media/{id}/...) — API level only. Config + nonce come
 * from the localized `bnMedia` object.
 */
( function () {
	'use strict';

	// Translation: classic script reading from the global wp.i18n with a safe
	// identity fallback (bn-media-lightbox declares wp-i18n + wp_set_script_translations).
	var __ = ( window.wp && window.wp.i18n && window.wp.i18n.__ ) || function ( s ) { return s; };

	var cfg = window.bnMedia || {};
	var REST = ( cfg.mvsRest || '' ).replace( /\/$/, '' );
	var I18N = cfg.i18n || {};
	var LOGGED_IN = ( cfg.userId || 0 ) > 0;

	var overlay = null;
	var stage = null;
	var panel = {};
	var gallery = [];   // [{id,type,src,poster,alt}]
	var index = 0;
	var lastFocus = null;
	// Releases the Tab trap set on open (aria-modal: Tab must stay in the viewer).
	var releaseTrap = null;
	var current = null; // current media id

	function shell() {
		if ( overlay ) { return overlay; }
		overlay = document.querySelector( '.bn-lightbox' );
		if ( ! overlay ) { return null; }
		stage = overlay.querySelector( '[data-bn-lb-stage]' );
		panel = {
			author:   overlay.querySelector( '[data-bn-lb-author]' ),
			caption:  overlay.querySelector( '[data-bn-lb-caption]' ),
			time:     overlay.querySelector( '[data-bn-lb-time]' ),
			dmTime:   overlay.querySelector( '[data-bn-lb-dm-time]' ),
			views:    overlay.querySelector( '[data-bn-lb-views]' ),
			comments: overlay.querySelector( '[data-bn-lb-comments]' ),
			favorite: overlay.querySelector( '[data-bn-lb-favorite]' ),
			report:   overlay.querySelector( '[data-bn-lb-report]' ),
			block:    overlay.querySelector( '[data-bn-lb-block]' ),
			download: overlay.querySelector( '[data-bn-lb-download]' ),
			form:     overlay.querySelector( '[data-bn-lb-comment-form]' ),
			input:    overlay.querySelector( '[data-bn-lb-comment-input]' ),
			commentsOff: overlay.querySelector( '[data-bn-lb-comments-off]' ),
			save:     overlay.querySelector( '[data-bn-lb-save]' ),
			edit:     overlay.querySelector( '[data-bn-lb-edit]' ),
			usePhoto: overlay.querySelectorAll( '[data-bn-lb-use-photo]' ),
			del:      overlay.querySelector( '[data-bn-lb-delete]' ),
			unlink:   overlay.querySelector( '[data-bn-lb-unlink]' ),
			more:     overlay.querySelector( '[data-bn-lb-more]' ),
			moreWrap: overlay.querySelector( '[data-bn-lb-more-wrap]' ),
			menu:     overlay.querySelector( '[data-bn-lb-menu]' ),
			extra:    overlay.querySelector( '[data-bn-lb-panel]' ),
			fullscr:  overlay.querySelector( '[data-bn-lb-fullscreen]' ),
			// DM full-bleed chrome (sender + download float over the stage; the
			// side panel is hidden for private 1:1 media).
			dmAuthor:   overlay.querySelector( '[data-bn-lb-dm-author]' ),
			dmDownload: overlay.querySelector( '[data-bn-lb-dm-download]' ),
		};

		// Delegated controls (close / prev / next).
		overlay.addEventListener( 'click', function ( e ) {
			var t = e.target.closest( '[data-bn-lb-close],[data-bn-lb-prev],[data-bn-lb-next]' );
			if ( ! t ) { return; }
			if ( t.hasAttribute( 'data-bn-lb-close' ) ) { close(); }
			else if ( t.hasAttribute( 'data-bn-lb-prev' ) ) { step( -1 ); }
			else if ( t.hasAttribute( 'data-bn-lb-next' ) ) { step( 1 ); }
		} );

		// Reactions.
		overlay.querySelectorAll( '.bn-lightbox__reaction' ).forEach( function ( btn ) {
			btn.addEventListener( 'click', function () { react( btn.getAttribute( 'data-reaction' ) ); } );
		} );
		// Favorite + share.
		if ( panel.favorite ) { panel.favorite.addEventListener( 'click', favorite ); }
		// Only wire Report if the shared dialog is actually on the page. The button stays
		// hidden otherwise — a missing control beats one that does nothing when clicked.
		if ( panel.report && typeof window.bnReportDialog === 'function' ) {
			panel.report.addEventListener( 'click', report );
		}
		if ( panel.block ) { panel.block.addEventListener( 'click', blockAuthor ); }
		if ( panel.edit ) { panel.edit.addEventListener( 'click', openEditPanel ); }
		Array.prototype.forEach.call( panel.usePhoto, function ( btn ) { btn.addEventListener( 'click', usePhoto ); } );
		if ( panel.del ) { panel.del.addEventListener( 'click', deleteCurrent ); }
		// Choosing any item closes the menu first (capture phase) and parks focus on
		// the ⋯ trigger, so a dialog the item opens records a visible opener to
		// return focus to instead of a menu item that is now hidden.
		if ( panel.menu ) {
			panel.menu.addEventListener( 'click', function ( e ) {
				if ( e.target.closest( '[role="menuitem"]' ) ) {
					closeMenu();
					if ( panel.more ) { panel.more.focus(); }
				}
			}, true );
		}
		if ( panel.save ) { panel.save.addEventListener( 'click', toggleSave ); }
		if ( panel.unlink ) { panel.unlink.addEventListener( 'click', unlinkFromSpace ); }
		// The ⋯ overflow: toggle on the trigger, close on outside-click / Escape and
		// after any item is chosen.
		if ( panel.more ) {
			panel.more.addEventListener( 'click', function ( e ) { e.stopPropagation(); toggleMenu(); } );
		}
		document.addEventListener( 'click', function ( e ) {
			if ( panel.moreWrap && ! panel.moreWrap.contains( e.target ) ) { closeMenu(); }
		} );
		if ( panel.fullscr ) { panel.fullscr.addEventListener( 'click', toggleFullscreen ); }
		var shareBtn = overlay.querySelector( '[data-bn-lb-share]' );
		if ( shareBtn ) { shareBtn.addEventListener( 'click', share ); }
		// Comment submit.
		if ( panel.form ) {
			panel.form.addEventListener( 'submit', function ( e ) { e.preventDefault(); addComment(); } );
		}
		return overlay;
	}

	// ── REST ────────────────────────────────────────────────────────────────

	/*
	 * ONE PHOTO, ONE SET OF REACTIONS.
	 *
	 * A photo in the feed is two objects: a MediaVerse media item and the
	 * BuddyNext post it was posted in. Each has its own reaction store, and the
	 * lightbox used to write the media one - so a reaction left here was
	 * invisible on the feed card, and the post's own reactions were invisible
	 * here (Basecamp 10259250229). The comment side of the same split was
	 * already closed by mirroring lightbox comments into the post thread.
	 *
	 * So: when the media has a BuddyNext post parent, the lightbox reads and
	 * writes the POST reaction, which is the one a member sees everywhere else.
	 * Media with no post parent - the library, DM media - keeps the MediaVerse
	 * path, because there is no post to speak for it.
	 *
	 * currentPostId is resolved per item from /media/{id}/space-context, the
	 * call the lightbox already makes on every open.
	 */
	var currentPostId = 0;
	// Settles once the open item's post parent is known. A reaction waits on it:
	// a fast click on a tile that carried no post id used to be stored on the
	// media, then hidden when the post's (empty) reactions painted over it.
	var contextReady = Promise.resolve();
	var contextDone  = function () {};

	/**
	 * Paint the POST's reaction summary onto the chip strip.
	 *
	 * `forMediaId` guards against a stale response repainting a photo the
	 * viewer has already scrolled past.
	 */
	function paintPostReactions( forMediaId, postId ) {
		bnApi( '/reactions?object_type=post&object_id=' + postId ).then( function ( r ) {
			if ( forMediaId === current ) { applyReactions( bnReactionShape( r ) ); }
		} ).catch( function () {} );
	}

	// The BuddyNext namespace, for the objects BuddyNext owns. `api()` below
	// talks to the media engine.
	function bnApi( path, opts ) {
		opts = opts || {};
		var init = {
			nonce: cfg.nonce || '',
			method: opts.method,
			toastOnError: false,
		};
		if ( opts.json ) { init.body = opts.json; }
		return window.buddynextRest.restFetch( path, init ).then( function ( res ) {
			return res.ok ? ( res.data || {} ) : Promise.reject( res );
		} );
	}

	/** Normalise a BuddyNext reaction payload into the shape applyReactions() reads. */
	function bnReactionShape( r ) {
		var counts = {};
		( ( r && r.summary ) || [] ).forEach( function ( row ) {
			if ( row && row.slug ) { counts[ row.slug ] = parseInt( row.count, 10 ) || 0; }
		} );
		return { counts: counts, user_reaction: ( r && r.has_reacted ) ? ( r.emoji || null ) : null };
	}

	function api( path, opts ) {
		opts = opts || {};
		var init = {
			base: REST,
			nonce: cfg.nonce || '',
			method: opts.method,
			toastOnError: false,
		};
		if ( opts.json ) {
			init.body = opts.json;
		}
		return window.buddynextRest.restFetch( path, init ).then( function ( res ) {
			return res.ok ? ( res.data || {} ) : Promise.reject( res );
		} );
	}

	/** The engine sends names, titles and comments as stored ("a&lt;b"); shown and edited here as typed. */
	function typed( text ) {
		return new DOMParser().parseFromString( String( text || '' ), 'text/html' ).body.textContent;
	}

	/** A media item with its title and owner's name as typed. Its description stays filtered HTML. */
	function typedMedia( m ) {
		return Object.assign( {}, m, {
			title: typed( m.title ),
			author_name: typed( m.author_name || ( m.author_data && m.author_data.name ) ),
		} );
	}

	// ── Media stage ───────────────────────────────────────────────────────────
	function tileToItem( tile ) {
		var img = tile.querySelector( '.bn-media-tile__img' );
		return {
			id:     parseInt( tile.getAttribute( 'data-bn-media-id' ), 10 ) || 0,
			type:   tile.getAttribute( 'data-media-type' ) || 'image',
			src:    tile.getAttribute( 'data-media-src' ) || ( img ? img.src : '' ),
			poster: img ? img.src : '',
			alt:    tile.getAttribute( 'aria-label' ) || '',
			// Source post the media came from (present only when it was posted).
			// Drives Share: with a post id the lightbox opens that post's rich
			// Share modal; without one it falls back to Copy link.
			postId:    parseInt( tile.getAttribute( 'data-post-id' ), 10 ) || 0,
			permalink: tile.getAttribute( 'data-post-permalink' ) || '',
			// Private DM media: the lightbox hides social chrome (reactions,
			// comments, favorite, share) and skips those REST calls.
			dm:     '1' === tile.getAttribute( 'data-bn-dm' ),
			// The engine's download answer, printed on the tile so the player and
			// the error fallback follow it before the /media fetch returns.
			noDownload: '1' === tile.getAttribute( 'data-no-download' ),
			// MediaVerse holds it for review: the tile's own (translated) label is shown on the stage.
			held:   '1' === tile.getAttribute( 'data-bn-held' ) ? tile.querySelector( '.bn-media-tile__held' ) : null,
		};
	}

	function showVideoError( video, src, noDownload ) {
		var tpl = overlay && overlay.querySelector( 'template[data-bn-lb-video-error]' );
		if ( ! tpl || ! video.parentNode ) { return; }
		var box  = tpl.content.firstElementChild.cloneNode( true );
		var link = box.querySelector( '[data-bn-lb-error-download]' );
		if ( link && noDownload ) { link.remove(); } else if ( link ) { link.setAttribute( 'href', src ); }
		video.parentNode.replaceChild( box, video );
	}

	function renderMedia() {
		if ( ! stage || ! gallery.length ) { return; }
		var item = gallery[ index ];
		while ( stage.firstChild ) { stage.removeChild( stage.firstChild ); }
		var el;
		if ( 'video' === item.type ) {
			el = document.createElement( 'video' );
			el.controls = true; el.autoplay = true; el.playsInline = true;
			if ( item.poster ) { el.setAttribute( 'poster', item.poster ); }
			// A video the browser cannot play (unsupported codec, file gone,
			// network refused) left a blank player. Swap in a plain message
			// with a download link, from the template in media-lightbox.php.
			el.addEventListener( 'error', function () { showVideoError( el, item.src, item.noDownload ); } );
			el.setAttribute( 'src', item.src );
		} else if ( 'audio' === item.type ) {
			// No frame to show — a labelled player on the stage. Not autoplayed:
			// the tile may already be playing, and the lightbox is opened to manage
			// (privacy/delete) as often as to listen.
			el = document.createElement( 'audio' );
			el.controls = true;
			el.setAttribute( 'preload', 'metadata' );
			el.setAttribute( 'src', item.src );
		} else {
			el = document.createElement( 'img' );
			el.setAttribute( 'src', item.src );
			el.setAttribute( 'alt', item.alt || '' );
		}
		if ( item.noDownload && 'img' !== el.tagName.toLowerCase() ) { el.setAttribute( 'controlsList', 'nodownload' ); }
		el.className = 'bn-lightbox__media';
		stage.appendChild( el );
		if ( item.held ) {
			var held = item.held.cloneNode( true );
			held.classList.add( 'bn-lightbox__held' );
			stage.appendChild( held );
		}
		overlay.classList.toggle( 'bn-lightbox--has-nav', gallery.length > 1 );
		// Private DM media: switch the lightbox into its slimmed (no social
		// chrome) mode for this item.
		overlay.classList.toggle( 'bn-lightbox--dm', !! item.dm );
	}

	// One rule for the Download link and the native player menu, on open and after Save.
	function applyDownload( m, isDM ) {
		var canDownload = false !== m.allow_download;
		var dl = isDM ? panel.dmDownload : panel.download;
		if ( dl ) {
			dl.hidden = ! canDownload;
			if ( canDownload && m.file_url ) { dl.setAttribute( 'href', m.file_url ); }
		}
		setNoDownload( stage && stage.querySelector( 'video, audio' ), ! canDownload );
	}

	function setNoDownload( player, noDownload ) {
		if ( ! player ) { return; }
		if ( noDownload ) { player.setAttribute( 'controlsList', 'nodownload' ); } else { player.removeAttribute( 'controlsList' ); }
	}

	// After an owner saves: the item in the viewer and every tile of it on this page
	// follow, so stepping away and back, or playing the tile inline, tells the same story.
	function syncTileDownload( id, noDownload ) {
		gallery.forEach( function ( item ) {
			if ( item.id === id ) { item.noDownload = noDownload; }
		} );
		document.querySelectorAll( '.bn-media-tile[data-bn-media-id="' + id + '"], [data-bn-card-open][data-bn-media-id="' + id + '"]' ).forEach( function ( tile ) {
			if ( noDownload ) { tile.setAttribute( 'data-no-download', '1' ); } else { tile.removeAttribute( 'data-no-download' ); }
			setNoDownload( tile.querySelector( 'audio' ), noDownload );
			var card = tile.closest( '[data-bn-media-card]' );
			if ( card ) { setNoDownload( card.querySelector( 'video, audio' ), noDownload ); }
		} );
	}

	// ── Panel ───────────────────────────────────────────────────────────────
	function clear( node ) { if ( node ) { while ( node.firstChild ) { node.removeChild( node.firstChild ); } } }

	function loadPanel( id ) {
		current = id;
		// Pending from the moment the item opens, not from when the context
		// request starts (that waits on the media fetch below).
		contextReady = new Promise( function ( done ) { contextDone = done; } );
		// Private DM media has no social layer — skip reactions/comments/favorite/
		// views entirely (the chrome is also hidden via .bn-lightbox--dm).
		var isDM = !! ( gallery[ index ] && gallery[ index ].dm );
		// The post parent the tile names, set before anything reads it: the
		// comment thread loads below, before the meta fetch that re-seeds it in
		// applyAbuseControls(). Without this a second photo read the FIRST one's
		// post id and showed the wrong thread.
		currentPostId = ( gallery[ index ] && gallery[ index ].postId ) || 0;
		// reset transient state
		resetReactions();
		clear( panel.author );
		clear( panel.dmAuthor );
		renderCaption( null );
		clear( panel.comments );
		applyCommentsAllowed( null );
		if ( panel.views ) { panel.views.textContent = ''; }
		if ( panel.time ) { panel.time.textContent = ''; }
		if ( panel.dmTime ) { panel.dmTime.textContent = ''; }
		setFavorite( false );
		syncFavorite();
		// Download shows only once the engine says this item allows it.
		if ( panel.download ) { panel.download.hidden = true; }
		if ( panel.dmDownload ) { panel.dmDownload.hidden = true; }

		// Media meta (author, views, urls). DM media renders into the floating
		// stage chrome (sender + download); social media into the side panel.
		//
		// The view is recorded FIRST and the meta read after it. Both used to fire
		// together, so the total painted was the one from before this open: a photo
		// opened for the first time read "0 views" while it was on screen. DM media
		// records no view, so it reads straight away.
		var viewed = isDM ? Promise.resolve() : api( '/media/' + id + '/view', { method: 'POST' } ).catch( function () {} );
		viewed.then( function () { return api( '/media/' + id ); } ).then( function ( m ) {
			if ( current !== id ) { return; }
			m = typedMedia( m );
			renderAuthor( m, isDM ? panel.dmAuthor : panel.author );
			renderCaption( m );
			var time = isDM ? panel.dmTime : panel.time;
			if ( time ) {
				time.textContent = m.bn_time_label || '';
				time.setAttribute( 'datetime', m.date_gmt || '' );
			}
			applyAbuseControls( m );
			applyCommentsAllowed( m );
			if ( ! isDM ) {
				var views = ( m.stats && m.stats.views ) || 0;
				if ( panel.views ) {
					panel.views.textContent = views + ' ' + ( 1 === views ? ( I18N.view || 'view' ) : ( I18N.views || 'views' ) );
				}
			}
			// Open + Download both target the media file (signed URL) — never the
			// MediaVerse /media/ single page. That page is MediaVerse's own UX;
			// BuddyNext owns the UX and must not send users into the engine UI.
			// The engine's answer (site switch + the owner's per-item opt-out) decides
			// whether Download exists at all, and the native player's own save menu.
			applyDownload( m, isDM );
		} ).catch( function () { contextDone(); } );

		// DM media: no favorite / reactions / comments / view tracking. The image
		// and author (from the meta fetch above) are all that show.
		if ( isDM ) { return; }

		// Guests cannot WRITE: favorite/react/report controls are not rendered for
		// them (see media-lightbox.php) and those calls are auth-only, so skip
		// them — no 401 noise, no null panel.
		//
		// Comments are NOT in that group. GET /media/{id}/comments answers 200
		// with the thread to an anonymous caller, so a guest is shown the
		// conversation and a "Log in to comment." line instead of a media that
		// looks like nobody has ever said anything about it. Bailing before this
		// was the JS half of that bug; the template gated the panel, this gated
		// the fetch, and either alone was enough to hide the thread.
		if ( ! LOGGED_IN ) {
			loadComments( id );
			return;
		}

		// Favorite status — reflect the real state on open (the reset above is
		// just the optimistic default until this resolves).
		if ( panel.favorite ) {
			api( '/media/' + id + '/favorite' ).then( function ( r ) {
				if ( current === id && r && typeof r.favorited !== 'undefined' ) {
					setFavorite( !! r.favorited );
				}
			} ).catch( function () {} );
		}

		// Reactions. currentPostId is not known yet on the first paint (the
		// context call is in flight), so read the media's own reactions now and
		// let loadPostContext() re-read from the post when it turns out to have
		// one. The second read only happens for media that IS a post.
		api( '/media/' + id + '/reactions' ).then( function ( r ) {
			if ( current === id && 0 === currentPostId ) { applyReactions( r ); }
		} ).catch( function () {} );

		// Comments: the post's thread when the tile names its post, else the
		// media's own (loadPostContext re-reads once space-context answers).
		loadComments( id );
	}

	// The uploader of the media currently open. Needed for Block (which blocks the MEMBER, not
	// the file) and to hide both controls on your own media — nobody reports themselves.
	var currentAuthorId = 0;
	// The media payload for whatever is open — Edit prefills from it.
	var currentMedia = null;
	// The space this media sits on when the viewer may unlink it (0 otherwise).
	var currentSpaceId = 0;

	function openMenu() {
		if ( ! panel.menu || ! panel.more ) { return; }
		panel.menu.hidden = false;
		panel.more.setAttribute( 'aria-expanded', 'true' );
	}
	// Hands the photo to media/use-photo.js, which crops or frames it and saves it through
	// the profile upload. The viewer closes first so the crop window is the only dialog.
	function usePhoto( event ) {
		var item = gallery[ index ];
		if ( ! item || ! item.src ) { return; }
		var kind = event.currentTarget.getAttribute( 'data-bn-lb-use-photo' );
		closeMenu();
		close();
		document.dispatchEvent( new CustomEvent( 'bn:use-photo', {
			detail: { kind: kind, src: item.src, nonce: cfg.nonce || '', strings: cfg.i18n || {} },
		} ) );
	}

	function closeMenu() {
		if ( ! panel.menu || ! panel.more ) { return; }
		panel.menu.hidden = true;
		panel.more.setAttribute( 'aria-expanded', 'false' );
	}
	function toggleMenu() {
		if ( panel.menu && panel.menu.hidden ) { openMenu(); } else { closeMenu(); }
	}

	// Hide the ⋯ trigger entirely when every item in the menu is hidden for this
	// media — an empty overflow is noise, not an affordance.
	function syncMore() {
		if ( ! panel.moreWrap || ! panel.menu ) { return; }
		var anyVisible = Array.prototype.some.call(
			panel.menu.querySelectorAll( '[role="menuitem"]' ),
			function ( it ) { return ! it.hidden; }
		);
		panel.moreWrap.hidden = ! anyVisible;
		if ( ! anyVisible ) { closeMenu(); }
	}

	// Moderator "Remove from space" — returns the item to its owner's own drive
	// (kept, private), not a delete. The confirm + result strings come from the
	// server i18n dictionary. On success the item is gone from the space, so the
	// lightbox closes.
	function unlinkFromSpace() {
		if ( ! current || currentSpaceId <= 0 ) { return; }
		var msg = I18N.unlinkConfirm || 'Remove this from the space?';
		Promise.resolve(
			typeof window.bnConfirm === 'function'
				? window.bnConfirm( { title: msg, body: I18N.unlinkBody || '', confirmLabel: I18N.unlinkAction || 'Remove', tone: 'danger' } )
				// The accessible bnConfirm is exposed on window by shell/dialog.js.
				// If it is somehow not loaded we do NOT fall back to a native
				// window.confirm on a member-facing surface - skip the action, the
				// same way Block and Report no-op when their dialog is absent.
				: Promise.resolve( false )
		).then( function ( ok ) {
			if ( ! ok ) { return; }
			window.buddynextRest.restFetch( '/spaces/' + currentSpaceId + '/media/' + current + '/unlink', {
				nonce: cfg.nonce || '', method: 'POST', toastOnError: false,
			} ).then( function ( res ) {
				if ( res && res.ok ) {
					if ( typeof window.bnToast === 'function' ) { window.bnToast( I18N.unlinkDone || 'Removed from the space', { tone: 'success' } ); }
					close();
				} else {
					window.buddynextRest.toastRestError( res, I18N.unlinkFail || 'Could not remove it from the space. Try again.' );
				}
			} );
		} );
	}

	// Owner Delete: confirm, delete, then take the item out of the viewer and the page.
	function deleteCurrent() {
		if ( ! current || 'function' !== typeof window.bnConfirm ) { return; }
		var id = current;

		// Same warning as the tile's Remove. A courtesy: it never blocks the delete.
		window.buddynextRest.restFetch( '/me/media/' + id + '/usage', {
			nonce: cfg.nonce || '', method: 'GET', toastOnError: false,
		} ).catch( function () { return null; } ).then( function ( usage ) {
			var albums = ( usage && usage.ok && usage.data && Array.isArray( usage.data.space_albums ) ) ? usage.data.space_albums : [];
			var body   = [ I18N.deleteBody || '' ];
			if ( albums.length ) {
				body.push( ( I18N.deleteInSpaces || 'It will also be removed from these space albums: %s' ).replace( '%s', albums.map( function ( a ) { return a.title; } ).join( ', ' ) ) );
			}
			if ( usage && usage.ok && usage.data && usage.data.in_post ) { body.push( I18N.deleteInPost || '' ); }
			return window.bnConfirm( { title: I18N.deleteConfirm || 'Delete this media?', body: body.join( ' ' ), confirmLabel: I18N.deleteAction || 'Delete', tone: 'danger' } );
		} ).then( function ( ok ) {
			if ( ! ok ) { return; }
			// BuddyNext's route, not the engine's: that one deletes for good.
			window.buddynextRest.restFetch( '/me/media/' + id, {
				nonce: cfg.nonce || '', method: 'DELETE', toastOnError: false,
			} ).then( function ( res ) {
				if ( ! res || ! res.ok ) { throw res; }
				removeDeleted( id );
				if ( typeof window.bnToast === 'function' ) { window.bnToast( I18N.deleteDone || 'Media deleted', { tone: 'success' } ); }
			} ).catch( function ( res ) {
				window.buddynextRest.toastRestError( res, I18N.deleteFail || 'Could not delete this media. Try again.' );
			} );
		} );
	}

	// The server has already taken the item out of its post, and hidden the post if that
	// left it with no media, so the page follows without a reload.
	function removeDeleted( id ) {
		document.querySelectorAll( '.bn-media-tile[data-bn-media-id="' + id + '"]' ).forEach( function ( tile ) {
			var card = tile.closest( '.bn-post-card' );
			var grid = tile.closest( '.bn-post-card__media-grid' );
			( tile.closest( '.bn-media-cell' ) || tile ).remove();
			if ( card && ! card.querySelector( '.bn-media-tile' ) ) {
				card.remove();
			} else if ( grid ) {
				grid.className = grid.className.replace( /bn-post-card__media-grid--\d+/, 'bn-post-card__media-grid--' + Math.min( grid.querySelectorAll( '.bn-media-tile' ).length, 4 ) );
			}
		} );

		gallery = gallery.filter( function ( item ) { return item.id !== id; } );
		if ( ! gallery.length ) { close(); return; }
		index = index % gallery.length;
		renderMedia();
		if ( gallery[ index ].id ) { loadPanel( gallery[ index ].id ); }
	}

	function applyAbuseControls( m ) {
		// WPMediaVerse's media payload carries the uploader's numeric id as `author`
		// (MediaController: `'author' => $author_id_raw`, and its own code reads it back as
		// `$author_id = $data['author']`). Read THAT field — do not invent an alias for it.
		//
		// This first shipped keyed on `m.author_id`, which no released WPMediaVerse emits: the
		// id came back undefined, currentAuthorId fell to 0, `mine` was therefore true, and BOTH
		// controls stayed hidden on every site. It passed my own browser check only because the
		// plugin dir here is a symlink to a working copy in which I had added the alias — the
		// one environment on earth where it worked. QA caught it by reading the INSTALLED code.
		currentAuthorId = parseInt( ( m && m.author ) || 0, 10 ) || 0;

		currentMedia = m || null;
		closeExtraPanel();

		// Edit follows the engine's own `can_edit` on the media payload — viewer
		// relative, and computed by the same code that enforces PATCH. Measured:
		// owner true, another member false, anonymous false. Re-deriving "is this
		// mine" here would be a second copy of a rule the server already answers.
		if ( panel.edit ) { panel.edit.hidden = ! ( LOGGED_IN && m && m.can_edit ); }
		// Delete likewise: can_delete mirrors the permission check on DELETE /media/{id}.
		if ( panel.del ) { panel.del.hidden = ! ( LOGGED_IN && m && m.can_delete ) || 'function' !== typeof window.bnConfirm; }
		// Save bookmarks the POST this photo belongs to, so it lands in the same
		// saved list the feed card's Save writes to. Media with no post parent -
		// the library, DM media - has nothing to bookmark, so the control does not
		// render there at all rather than offering a save with no object. Revealed
		// by the space-context response once the post parent is known.
		if ( panel.save ) {
			panel.save.hidden = true;
			setSaved( false );
		}

		var mine = ! currentAuthorId || currentAuthorId === ( parseInt( cfg.userId, 10 ) || 0 );
		// cfg.canReport mirrors WPMediaVerse's `mvs_reports_enabled` filter. If a site turns
		// reporting off, the endpoint answers 403 — so the button must not be there at all.
		var canReport = LOGGED_IN && ! mine && !! cfg.canReport && typeof window.bnReportDialog === 'function';
		var canBlock  = LOGGED_IN && ! mine && currentAuthorId > 0;

		if ( panel.report ) { panel.report.hidden = ! canReport; }
		// Only the uploader's own photos: can_edit is not enough, a moderator may edit anyone's.
		var item     = gallery[ index ] || {};
		var ownPhoto = LOGGED_IN && currentAuthorId > 0 && currentAuthorId === ( parseInt( cfg.userId, 10 ) || 0 ) && 'image' === item.type && ! item.dm && !! item.src;
		Array.prototype.forEach.call( panel.usePhoto, function ( btn ) { btn.hidden = ! ownPhoto; } );
		if ( panel.block ) { panel.block.hidden = ! canBlock; }

		// Moderator unlink: hidden until a BN check says this media is on a space
		// drive AND the viewer may moderate that space. Reset first (the panel is
		// reused across media), then resolve async and re-sync the ⋯ visibility.
		currentSpaceId = 0;
		if ( panel.unlink ) { panel.unlink.hidden = true; }
		syncMore();
		// Seed the post parent from the TILE, which already carries it, instead of
		// waiting for space-context to tell us. The reaction state then paints one
		// request after open rather than two chained ones.
		//
		// Measured before this: the chip strip read "not reacted" for 200-300ms on
		// every open of a photo the member HAD reacted to, on a warm local site -
		// longer over a real network. A control that briefly states the opposite of
		// the truth is the thing our own standard forbids, and it is what made
		// J-562 (reaction persists across reopen) flaky.
		//
		// space-context still runs and still owns the answer: it is authoritative
		// for media reached without a tile (a direct link, the DM viewer) and it
		// corrects this seed if they ever disagree.
		var seededItem = gallery[ index ] || null;
		currentPostId  = ( seededItem && seededItem.postId ) ? seededItem.postId : 0;
		if ( LOGGED_IN && currentPostId > 0 ) {
			paintPostReactions( current, currentPostId );
		}
		// Runs for every viewer now, not only where an unlink control exists: the
		// same response carries the post parent that decides which object the
		// reactions belong to.
		var settle = contextDone;
		if ( ! ( LOGGED_IN && current ) ) {
			settle();
		}
		if ( LOGGED_IN && current ) {
			var forId = current;
			window.buddynextRest.restFetch( '/media/' + current + '/space-context', {
				nonce: cfg.nonce || '', method: 'GET', toastOnError: false,
			} ).then( function ( res ) {
				// Ignore a stale response if the viewer already moved to another item.
				if ( forId !== current || ! res || ! res.ok || ! res.data ) { return; }

				if ( panel.unlink && res.data.can_unlink ) {
					currentSpaceId = parseInt( res.data.space_id, 10 ) || 0;
					if ( currentSpaceId > 0 ) {
						panel.unlink.hidden = false;
						syncMore();
					}
				}

				var resolvedPostId = parseInt( res.data.post_id, 10 ) || 0;
				var alreadySeeded  = ( resolvedPostId > 0 && resolvedPostId === currentPostId );
				currentPostId      = resolvedPostId;
				syncFavorite();
				if ( currentPostId > 0 ) {
					// Only fetch when the tile did not already tell us, or told us
					// something different - otherwise this is a second request for an
					// answer already on screen.
					if ( ! alreadySeeded ) {
						paintPostReactions( forId, currentPostId );
						loadComments( forId );
					}

					// ...and the post's bookmark, which is what Save writes. The
					// same response carries it, so the control paints its real
					// state on first render instead of starting at "not saved"
					// and making the member's first click look like a no-op.
					if ( panel.save && cfg.canSavePost ) {
						panel.save.hidden = false;
						setSaved( !! res.data.bookmarked );
					}
				}
			} ).catch( function () {} ).then( settle );
		}
	}

	function renderAuthor( m, target ) {
		if ( ! target ) { return; }
		clear( target );
		var av = m.author_avatar || ( m.author_data && m.author_data.avatar ) || '';
		var name = m.author_name;
		// The REST API resolves this to the member profile (via BuddyNext's
		// mvs_user_profile_url filter), so link the author there instead of
		// leaving the name as plain text / the raw /media/@{login}/ fallback.
		var url = m.author_url || ( m.author_data && m.author_data.profile_url ) || '';

		var holder = url ? document.createElement( 'a' ) : document.createElement( 'span' );
		if ( url ) { holder.setAttribute( 'href', url ); }
		holder.className = 'bn-lightbox__author-link';

		if ( av && /^(https?:)?\//.test( av ) ) {
			var img = document.createElement( 'img' );
			img.className = 'bn-lightbox__author-avatar';
			img.setAttribute( 'src', av );
			img.setAttribute( 'alt', '' );
			holder.appendChild( img );
		}
		var sp = document.createElement( 'span' );
		sp.className = 'bn-lightbox__author-name';
		sp.textContent = name;
		holder.appendChild( sp );

		target.appendChild( holder );
	}

	/**
	 * The item's title and description, as plain text above the counts. Empty parts are left out.
	 * The title is text (typedMedia()), the description is filtered HTML ("&amp;" for "&").
	 *
	 * @param {Object|null} m Media REST response.
	 */
	function renderCaption( m ) {
		if ( ! panel.caption ) { return; }
		clear( panel.caption );
		[ [ 'h2', 'title' ], [ 'p', 'description' ] ].forEach( function ( part ) {
			var text = String( ( m && m[ part[ 1 ] ] ) || '' );
			if ( 'description' === part[ 1 ] ) { text = typed( text ); }
			text = text.trim();
			if ( ! text ) { return; }
			var el = document.createElement( part[ 0 ] );
			el.className = 'bn-lightbox__caption-' + part[ 1 ];
			el.textContent = text;
			panel.caption.appendChild( el );
		} );
		panel.caption.hidden = ! panel.caption.firstChild;
	}

	function resetReactions() {
		overlay.querySelectorAll( '.bn-lightbox__reaction' ).forEach( function ( btn ) {
			btn.setAttribute( 'aria-pressed', 'false' );
			btn.classList.remove( 'is-active' );
			var c = btn.querySelector( '[data-bn-lb-reaction-count]' );
			if ( c ) { c.hidden = true; c.textContent = '0'; }
		} );
	}

	function applyReactions( r ) {
		var counts = ( r && r.counts ) || {};
		var mine = r && r.user_reaction;
		overlay.querySelectorAll( '.bn-lightbox__reaction' ).forEach( function ( btn ) {
			var type = btn.getAttribute( 'data-reaction' );
			var n = parseInt( counts[ type ], 10 ) || 0;
			var c = btn.querySelector( '[data-bn-lb-reaction-count]' );
			if ( c ) { c.textContent = n; c.hidden = n <= 0; }
			var active = ( mine === type );
			btn.classList.toggle( 'is-active', active );
			btn.setAttribute( 'aria-pressed', active ? 'true' : 'false' );
		} );
	}

	function react( type ) {
		if ( ! requireLogin() || ! current ) { return; }
		var opened = current;
		contextReady.then( function () {
			if ( current === opened ) { reactNow( type ); }
		} );
	}

	function reactNow( type ) {
		var id = current;

		// A photo that is a feed post reacts as the POST, so the chip the member
		// leaves here is the chip they see on the card. BuddyNext's toggle is one
		// call that both flips and returns the new summary, and it is idempotent
		// per member, so there is no separate delete branch.
		if ( currentPostId > 0 ) {
			var postId = currentPostId;
			bnApi( '/reactions/toggle', {
				method: 'POST',
				json: { object_type: 'post', object_id: postId, emoji: type },
			} ).then( function ( r ) {
				if ( current === id ) { applyReactions( bnReactionShape( r ) ); }
				// Tell the post card behind the lightbox, which used to read
				// "React" and the old count until the page was reloaded.
				document.dispatchEvent( new CustomEvent( 'bn:post-reaction', {
					detail: { postId: postId, type: ( r && r.has_reacted ) ? ( r.emoji || null ) : null, body: r },
				} ) );
			} ).catch( function () {} );
			return;
		}

		var btn = overlay.querySelector( '.bn-lightbox__reaction[data-reaction="' + type + '"]' );
		var wasActive = btn && btn.classList.contains( 'is-active' );
		var req = wasActive
			? api( '/media/' + current + '/reactions', { method: 'DELETE' } )
			: api( '/media/' + current + '/reactions', { method: 'POST', json: { reaction_type: type } } );
		req.then( function () {
			return api( '/media/' + id + '/reactions' );
		} ).then( function ( r ) {
			if ( current === id ) { applyReactions( r ); }
		} ).catch( function () {} );
	}

	// One Save per item: a photo that belongs to a post is saved as the post (panel.save).
	function syncFavorite() {
		if ( panel.favorite ) { panel.favorite.hidden = !! cfg.canSavePost && currentPostId > 0; }
	}

	function setFavorite( on ) {
		paintSave( panel.favorite, on );
	}

	function paintSave( btn, on ) {
		if ( ! btn ) { return; }
		var label = on ? ( I18N.saved || 'Saved' ) : ( I18N.save || 'Save' );
		btn.setAttribute( 'aria-pressed', on ? 'true' : 'false' );
		btn.setAttribute( 'aria-label', label );
		btn.title = label;
	}

	/*
	 * Report a piece of media.
	 *
	 * Posts to WPMediaVerse's OWN queue (mvs/v1/media/{id}/report) — the same queue its native
	 * media page reports into, and the one moderators already work. BuddyNext does not keep a
	 * second media-report store; the engine owns media.
	 *
	 * The reason list is MVS's enum, not BuddyNext's: MVS accepts nudity / violence / copyright
	 * and has no inappropriate / impersonation, so posting our own set would be rejected as an
	 * invalid reason.
	 */
	function report() {
		if ( ! requireLogin() || ! current ) { return; }

		/*
		 * NOT BuddyNext's report vocabulary, and deliberately not read from the
		 * shared one. A media report goes to WPMediaVerse's endpoint, which
		 * validates against its OWN enum — nudity / violence / copyright, and no
		 * inappropriate / impersonation. Passing BuddyNext's list (or a reason an
		 * owner added through buddynext_report_reasons) would be rejected as an
		 * invalid reason, so this list belongs to the queue that receives it.
		 *
		 * Reviewed as part of unifying the other four copies (card 10244744986):
		 * this one is a different contract, not a duplicate.
		 */
		var reasons = [
			[ 'spam',           __( 'Spam', 'buddynext' ) ],
			[ 'harassment',     __( 'Harassment or hate speech', 'buddynext' ) ],
			[ 'nudity',         __( 'Nudity or sexual content', 'buddynext' ) ],
			[ 'violence',       __( 'Violence or graphic content', 'buddynext' ) ],
			[ 'copyright',      __( 'Copyright infringement', 'buddynext' ) ],
			[ 'misinformation', __( 'Misinformation', 'buddynext' ) ],
			[ 'other',          __( 'Something else', 'buddynext' ) ],
		];

		window.bnReportDialog( {
			title: __( 'Report this media', 'buddynext' ),
			reasons: reasons,
		} ).then( function ( result ) {
			if ( ! result ) { return; }

			var mediaId = current;

			return api( '/media/' + mediaId + '/report', {
				method: 'POST',
				json: { reason: result.reason, details: result.notes || '' },
			} ).then( function () {
				notify( __( 'Thanks, this has been sent to the moderators.', 'buddynext' ), 'success' );
			} ).catch( function ( res ) {
				notify( window.buddynextRest.restError( res, __( 'Could not send that report. Try again.', 'buddynext' ) ), 'error' );
			} );
		} );
	}

	/*
	 * Block the member who uploaded this media — BuddyNext's own social-graph block
	 * (buddynext/v1 users/{id}/block), not an MVS concept. It is the person being blocked, not
	 * the file, so it goes to our namespace rather than the engine's.
	 */
	function blockAuthor() {
		if ( ! requireLogin() || ! currentAuthorId ) { return; }

		var authorId = currentAuthorId;
		var confirmFn = window.bnBlockConfirm;

		// The ONE shared "Block this member?" dialog (shell/dialog.js) - same
		// wording, consequence list and button the profile page, member
		// directory and message thread already use. It names the person the
		// same way they do ("Block admin?"), from the author name the viewer
		// header already renders.
		var authorName = ( currentMedia && currentMedia.author_name ) || '';
		var proceed = typeof confirmFn === 'function'
			? confirmFn( authorName )
			// Exposed on window by shell/dialog.js. If it is somehow not
			// loaded we do NOT fall back to a native window.confirm on a
			// member-facing surface - skip the action, the same way the
			// Report button no-ops when its dialog is absent.
			: Promise.resolve( false );

		Promise.resolve( proceed ).then( function ( ok ) {
			if ( ! ok ) { return; }

			// BuddyNext's namespace, not the media engine's — so it cannot go through api(),
			// which is bound to the mvs/v1 base.
			return window.buddynextRest.restFetch( '/users/' + authorId + '/block', {
				method: 'POST',
				nonce: cfg.nonce || '', // wp_rest — valid for buddynext/v1 and mvs/v1 alike.
				toastOnError: false,
			} ).then( function ( res ) {
				if ( ! res.ok ) { throw res; }
				notify( __( 'Blocked. You will not see their content.', 'buddynext' ), 'success' );
				close();
			} ).catch( function ( res ) {
				notify( window.buddynextRest.restError( res, __( 'Could not block that member. Try again.', 'buddynext' ) ), 'error' );
			} );
		} );
	}

	function favorite() {
		if ( ! requireLogin() || ! current ) { return; }
		var on = panel.favorite.getAttribute( 'aria-pressed' ) === 'true';
		setFavorite( ! on ); // optimistic
		api( '/media/' + current + '/favorite', { method: 'POST' } ).then( function ( r ) {
			if ( r && typeof r.favorited !== 'undefined' ) {
				setFavorite( !! r.favorited );
			}
		} ).catch( function () { setFavorite( on ); } );
	}

	function share() {
		var item = gallery[ index ] || null;

		// DM media has no social layer (chrome is hidden) — never share it.
		if ( item && item.dm ) { return; }

		// When the media came from a post, open the SAME rich Share modal the
		// post cards use (Repost + Copy link), threading the source post id so
		// Repost works. The modal carries its own wp_rest nonce + buddynext/v1
		// restUrl, so the lightbox only supplies the post id + permalink.
		var modal = document.querySelector( '.bn-share-modal' );
		if ( item && item.postId && modal ) {
			// Hand off to the share modal — close the lightbox first so its
			// full-screen overlay does not sit on top of (and block) the modal.
			var detail = {
				postId:    item.postId,
				permalink: item.permalink || window.location.href,
				author:    '',
				excerpt:   '',
			};
			close();
			document.dispatchEvent( new CustomEvent( 'bn-open-share-modal', { detail: detail } ) );
			return;
		}

		// No source post (e.g. a direct upload) — copy the page link the media
		// lives on. Never a signed (expiring) file URL or the MediaVerse page.
		copyToClipboard( item && item.permalink ? item.permalink : window.location.href );
	}

	// Toast feedback that never goes silent: use the shared bnToast when it is
	// on the page, otherwise render a minimal toast (same DOM contract as
	// shell/extras.js) so a copy on a surface without bn-shell-extras still
	// tells the user it worked.
	function notify( msg, tone ) {
		if ( typeof window.bnToast === 'function' ) {
			// One key: the newest message takes the place of the last, so a solved error does not hold back 'Changes saved'.
			window.bnToast( { title: msg, tone: tone, key: 'lightbox' } );
			return;
		}
		var c = document.querySelector( '.bn-toast-container' );
		if ( ! c ) {
			c = document.createElement( 'div' );
			c.className = 'bn-toast-container';
			document.body.appendChild( c );
		}
		var t = document.createElement( 'div' );
		t.className = 'bn-toast' + ( 'success' === tone ? ' bn-toast--success' : ( 'info' === tone ? ' bn-toast--info' : '' ) );
		t.textContent = msg;
		c.appendChild( t );
		setTimeout( function () { t.remove(); }, 3000 );
	}

	function copyToClipboard( text ) {
		var done = function () {
			notify( __( 'Link copied', 'buddynext' ), 'success' );
		};
		if ( navigator.clipboard && window.isSecureContext ) {
			navigator.clipboard.writeText( text ).then( done ).catch( function () { legacyCopy( text, done ); } );
		} else {
			legacyCopy( text, done );
		}
	}

	function legacyCopy( text, done ) {
		try {
			var ta = document.createElement( 'textarea' );
			ta.value = text;
			ta.setAttribute( 'readonly', '' );
			ta.style.position = 'fixed';
			ta.style.top = '-1000px';
			ta.style.opacity = '0';
			document.body.appendChild( ta );
			ta.select();
			var ok = document.execCommand( 'copy' );
			document.body.removeChild( ta );
			if ( ok ) {
				if ( done ) { done(); }
				return;
			}
		} catch ( e ) {}
		// Last resort (no Clipboard API + execCommand failed): surface the link in
		// a toast for manual copy. No native prompt() — see the UX-audit F8 rule.
		notify( ( I18N.copyManual || 'Copy this link: ' ) + text, 'info' );
	}

	function renderComments( list, total ) {
		if ( ! panel.comments ) { return; }
		clear( panel.comments );
		if ( ! list.length ) {
			var empty = document.createElement( 'p' );
			empty.className = 'bn-lightbox__comments-empty';
			empty.textContent = I18N.noComments || 'No comments yet.';
			panel.comments.appendChild( empty );
			return;
		}
		list.forEach( function ( c ) { panel.comments.appendChild( commentEl( c ) ); } );
		// A long thread is read in pages; the rest is one click away on the post.
		var item = gallery[ index ] || {};
		if ( total > list.length && item.permalink ) {
			var more = document.createElement( 'a' );
			more.className = 'bn-lightbox__comments-more';
			more.href = item.permalink;
			more.textContent = I18N.allComments || __( 'View all comments on the post' );
			panel.comments.appendChild( more );
		}
	}

	/*
	 * ONE PHOTO, ONE THREAD.
	 *
	 * Same split as the reactions above. A photo posted in the feed carries its
	 * conversation on the BuddyNext post: comments left on the card live there,
	 * and lightbox comments were mirrored there too (WPMediaVerseBridge::
	 * sync_lightbox_comment). The lightbox read only the media's own thread, so a
	 * photo with 18 comments on its card opened to "No comments yet.".
	 *
	 * So with a post parent the lightbox reads and writes the POST thread through
	 * BuddyNext's own /comments routes, and a write publishes the stored total on
	 * buddynext:post-counts so the card under the viewer shows it at once. Media
	 * with no post parent keeps the engine's thread.
	 */
	var THREAD_PAGE = 50; // CommentController per_page maximum.

	function loadComments( id ) {
		var postId = currentPostId;
		var read = postId > 0
			? bnApi( '/comments?object_type=post&object_id=' + postId + '&per_page=' + THREAD_PAGE ).then( function ( r ) {
				var rows = [];
				( ( r && r.items ) || [] ).forEach( function ( c ) {
					rows.push( c );
					( c.replies || [] ).forEach( function ( reply ) { rows.push( reply ); } );
				} );
				return { list: rows, total: parseInt( r && r.total, 10 ) || rows.length };
			} )
			: api( '/media/' + id + '/comments' ).then( function ( list ) {
				var rows = ( Array.isArray( list ) ? list : ( list.comments || [] ) ).map( function ( c ) {
					return Object.assign( {}, c, { content: typed( c.content ), author_name: typed( c.author_name ) } );
				} );
				return { list: rows, total: rows.length };
			} );
		read.then( function ( res ) {
			if ( current === id && postId === currentPostId ) { renderComments( res.list, res.total ); }
		} ).catch( function () {
			if ( current === id ) { renderComments( [], 0 ); }
		} );
	}

	/**
	 * Tell every card for this post its stored comment total (post-card.js listens).
	 * `change` names the comment just added or removed, so an open thread under the
	 * viewer (the /p/ page) shows it in place instead of after a reload.
	 */
	function publishCommentCount( postId, data, change ) {
		var n = data && parseInt( data.comment_count, 10 );
		if ( ! postId || ! isFinite( n ) ) { return; }
		var detail = { postId: postId, comments: n };
		if ( change && change.added ) { detail.addedCommentId = change.added; }
		if ( change && change.removed ) { detail.removedCommentId = change.removed; }
		document.dispatchEvent( new CustomEvent( 'buddynext:post-counts', { detail: detail } ) );
	}

	/** True when the row came from the BuddyNext post thread, not the engine. */
	function isPostComment( c ) {
		return 'post' === ( c && c.object_type );
	}

	/**
	 * One comment row, with the controls the SERVER says this viewer may use.
	 *
	 * `can_edit` and `can_delete` come from the engine per comment and per
	 * viewer, computed from the same code that enforces the routes: author-only
	 * edit inside the `mvs_comment_edit_window`, delete for the author or a
	 * moderator. So this reads them rather than re-deriving ownership and the
	 * edit window here — a second copy of those rules is how a UI ends up
	 * offering a control that 403s, or hiding one the API allows.
	 */
	function commentEl( c ) {
		var row = document.createElement( 'div' );
		row.className = 'bn-lightbox__comment';

		// Avatar on the left. The engine sends author_avatar (a real get_avatar_url)
		// per comment; render it when present so the thread reads as a social
		// conversation, not flat text. The row still lays out correctly without one
		// (card 10268182721).
		var avatarUrl = c.author_avatar || c.author_avatar_url || ( c.author_data && c.author_data.avatar ) || '';
		if ( avatarUrl ) {
			var av = document.createElement( 'img' );
			av.className = 'bn-lightbox__comment-avatar';
			av.src = avatarUrl;
			av.alt = '';
			av.width = 32;
			av.height = 32;
			av.loading = 'lazy';
			row.appendChild( av );
		}

		// Author, text and actions grouped in a column beside the avatar, so the
		// author reads as a label above its comment and the Edit/Delete controls
		// sit underneath as secondary actions instead of inline with the text.
		var main = document.createElement( 'div' );
		main.className = 'bn-lightbox__comment-main';

		var name = document.createElement( 'strong' );
		name.className = 'bn-lightbox__comment-author';
		name.textContent = c.author_name || c.author || c.name || '';

		var body = document.createElement( 'span' );
		body.className = 'bn-lightbox__comment-text';
		body.textContent = c.content || c.comment_content || c.text || '';

		main.appendChild( name );
		main.appendChild( body );
		row.appendChild( main );

		if ( ! c.can_edit && ! c.can_delete ) {
			return row;
		}

		var actions = document.createElement( 'span' );
		actions.className = 'bn-lightbox__comment-actions';

		if ( c.can_edit ) {
			actions.appendChild( commentAction( __( 'Edit' ), 'edit', function () {
				startEditComment( row, c );
			} ) );
		}
		if ( c.can_delete ) {
			actions.appendChild( commentAction( __( 'Delete' ), 'delete', function () {
				deleteComment( row, c );
			} ) );
		}

		main.appendChild( actions );
		return row;
	}

	/** A micro text button for a comment row — not a full-size form button. */
	function commentAction( label, variant, onClick ) {
		var b = document.createElement( 'button' );
		b.type = 'button';
		b.className = 'bn-lightbox__comment-action bn-lightbox__comment-action--' + variant;
		b.textContent = label;
		b.addEventListener( 'click', onClick );
		return b;
	}
	// A real form button for the Edit / Save panels (primary or ghost), so their
	// footer reads as buttons, not the plain text-links the comment actions use.
	function panelBtn( label, variant, onClick ) {
		var b = document.createElement( 'button' );
		b.type = 'button';
		b.className = 'bn-btn';
		b.setAttribute( 'data-variant', variant );
		b.setAttribute( 'data-size', 'sm' );
		b.textContent = label;
		b.addEventListener( 'click', onClick );
		return b;
	}

	/** Swap a comment row for an inline edit field. */
	function startEditComment( row, c ) {
		if ( row.querySelector( '.bn-lightbox__comment-edit' ) ) { return; }

		var wrap = document.createElement( 'span' );
		wrap.className = 'bn-lightbox__comment-edit';

		var input = document.createElement( 'input' );
		input.type = 'text';
		input.className = 'bn-lightbox__comment-edit-input';
		input.value = c.content || '';
		input.setAttribute( 'aria-label', __( 'Edit comment' ) );

		var save = commentAction( __( 'Save' ), 'save', function () {
			var text = ( input.value || '' ).trim();
			if ( ! text || ! current ) { return; }
			var edit = isPostComment( c )
				? bnApi( '/comments/' + c.id, { method: 'PATCH', json: { content: text } } )
				: api( '/media/' + current + '/comments/' + c.id, { method: 'PATCH', json: { content: text } } );
			edit.then( reloadComments )
				.catch( function () {} );
		} );
		var cancel = commentAction( __( 'Cancel' ), 'cancel', reloadComments );

		wrap.appendChild( input );
		wrap.appendChild( save );
		wrap.appendChild( cancel );
		clear( row );
		row.appendChild( wrap );
		input.focus();
	}

	/**
	 * Delete, behind a two-step inline confirm.
	 *
	 * Inline rather than the shared modal: this script depends only on wp-i18n,
	 * so `window.bnConfirm` is not guaranteed to be on the page, and deleting on
	 * a single click when it happens to be absent is not an acceptable fallback.
	 * `window.confirm` is not an option either. Asking in the row itself needs
	 * nothing and cannot silently degrade.
	 */
	function deleteComment( row, c ) {
		if ( ! current ) { return; }

		var ask = document.createElement( 'span' );
		ask.className = 'bn-lightbox__comment-confirm';

		var label = document.createElement( 'span' );
		label.className = 'bn-lightbox__comment-confirm-text';
		label.textContent = __( 'Delete this comment?' );

		var yes = commentAction( __( 'Delete' ), 'delete', function () {
			var postId = isPostComment( c ) ? currentPostId : 0;
			var del = postId
				? bnApi( '/comments/' + c.id, { method: 'DELETE' } ).then( function ( data ) { publishCommentCount( postId, data, { removed: c.id } ); } )
				: api( '/media/' + current + '/comments/' + c.id, { method: 'DELETE' } );
			del.then( reloadComments ).catch( reloadComments );
		} );
		var no = commentAction( __( 'Cancel' ), 'cancel', reloadComments );

		ask.appendChild( label );
		ask.appendChild( yes );
		ask.appendChild( no );
		clear( row );
		row.appendChild( ask );
		yes.focus();
	}

	/** Re-read the thread from the engine so every row's flags are current. */
	/**
	 * Fullscreen: give the media the whole overlay and stand the side panel down.
	 *
	 * A CSS class rather than the Fullscreen API — requestFullscreen() takes over
	 * the whole screen and swallows Escape, so the viewer's own close-on-Escape
	 * would stop working and a member would have to press it twice to get out.
	 * This keeps every existing control behaving exactly as it does normally.
	 */
	function toggleFullscreen() {
		if ( ! overlay || ! panel.fullscr ) { return; }
		var on = ! overlay.classList.contains( 'bn-lightbox--fullscreen' );
		overlay.classList.toggle( 'bn-lightbox--fullscreen', on );
		panel.fullscr.setAttribute( 'aria-pressed', on ? 'true' : 'false' );
	}

	// ── Owner panel: Edit + Save ──────────────────────────────────────────────

	function closeExtraPanel() {
		if ( ! panel.extra ) { return; }
		clear( panel.extra );
		panel.extra.hidden = true;
	}

	function extraPanel() {
		if ( ! panel.extra ) { return null; }
		clear( panel.extra );
		panel.extra.hidden = false;
		return panel.extra;
	}

	function field( labelText, control ) {
		var wrap = document.createElement( 'label' );
		wrap.className = 'bn-lightbox__field';
		var span = document.createElement( 'span' );
		span.className = 'bn-lightbox__field-label';
		span.textContent = labelText;
		wrap.appendChild( span );
		wrap.appendChild( control );
		return wrap;
	}

	/**
	 * The people on a "Specific People" item: names with a remove button, and a member search to add more.
	 *
	 * @param {Array} start People now on the list, as { id, name }.
	 * @return {{el: HTMLElement, input: HTMLInputElement, ids: Function}} The field and the chosen ids.
	 */
	function peoplePicker( start ) {
		var chosen = start.slice();
		var timer = null;
		var asked = 0;

		var el = document.createElement( 'div' );
		el.className = 'bn-lightbox__field';
		el.setAttribute( 'role', 'group' );
		el.setAttribute( 'aria-label', I18N.people || 'People who can see this' );

		var chips = document.createElement( 'ul' );
		chips.className = 'bn-lightbox__people';

		var input = document.createElement( 'input' );
		input.type = 'search';
		input.className = 'bn-lightbox__field-input';
		input.autocomplete = 'off';
		input.placeholder = I18N.peopleSearch || 'Search members by name';

		var results = document.createElement( 'div' );
		results.className = 'bn-lightbox__people-results';
		results.setAttribute( 'role', 'status' );

		function note( text ) {
			results.textContent = '';
			if ( ! text ) { return; }
			var p = document.createElement( 'p' );
			p.className = 'bn-lightbox__field-hint';
			p.textContent = text;
			results.appendChild( p );
		}

		function drawChips() {
			chips.textContent = '';
			chips.hidden = 0 === chosen.length;
			chosen.forEach( function ( person ) {
				var li = document.createElement( 'li' );
				li.className = 'bn-lightbox__person';
				li.appendChild( document.createTextNode( person.name ) );
				var x = document.createElement( 'button' );
				x.type = 'button';
				x.textContent = '\u00d7';
				x.setAttribute( 'aria-label', ( I18N.peopleRemove || 'Remove %s' ).replace( '%s', function () { return person.name; } ) );
				x.addEventListener( 'click', function () {
					chosen = chosen.filter( function ( c ) { return c.id !== person.id; } );
					drawChips();
					input.focus();
				} );
				li.appendChild( x );
				chips.appendChild( li );
			} );
		}

		function drawResults( rows ) {
			note( '' );
			rows.forEach( function ( person ) {
				var b = panelBtn( person.name + ( person.handle ? ' @' + person.handle : '' ), 'secondary', function () {
					chosen.push( person );
					drawChips();
					input.value = '';
					note( '' );
					input.focus();
				} );
				results.appendChild( b );
			} );
			if ( ! rows.length ) { note( I18N.peopleNone || 'No members found.' ); }
		}

		input.addEventListener( 'input', function () {
			var q = input.value.trim();
			var mine = ++asked; // An answer to an older search is dropped.
			clearTimeout( timer );
			if ( q.length < 2 ) { note( '' ); return; }
			timer = setTimeout( function () {
				bnApi( '/members?search=' + encodeURIComponent( q ) + '&per_page=6' ).then( function ( data ) {
					if ( mine !== asked ) { return; }
					drawResults( ( data.items || [] ).map( function ( u ) {
						return { id: parseInt( u.id || u.user_id, 10 ), name: u.display_name || u.handle || '', handle: u.handle || '' };
					} ).filter( function ( u ) {
						return u.id && u.name && ! chosen.some( function ( c ) { return c.id === u.id; } );
					} ) );
				} ).catch( function () {
					if ( mine === asked ) { note( I18N.peopleFailed || 'Could not search members. Try again.' ); }
				} );
			}, 250 );
		} );

		el.appendChild( field( I18N.people || 'People who can see this', input ) );
		el.appendChild( results );
		el.appendChild( chips );
		drawChips();
		return { el: el, input: input, ids: function () { return chosen.map( function ( c ) { return c.id; } ); } };
	}

	/**
	 * Edit title / description / privacy / download, via PATCH on the media.
	 *
	 * The privacy choices come from the payload's `privacy_options` rather than a
	 * list hardcoded here: the engine owns which levels exist (a Space level was
	 * added in 2.4.0), and a copy on this side would be wrong the next time that
	 * set changes.
	 */
	function openEditPanel() {
		var m = currentMedia;
		var host = extraPanel();
		if ( ! host || ! m || ! current ) { return; }

		var title = document.createElement( 'input' );
		title.type = 'text';
		title.className = 'bn-lightbox__field-input';
		title.value = m.title || '';

		var desc = document.createElement( 'textarea' );
		desc.className = 'bn-lightbox__field-input';
		desc.rows = 2;
		// Read as a textarea's content: "&amp;" becomes "&", and any tag stays as typed instead of being dropped on save.
		desc.innerHTML = m.description || '';

		var privacy = document.createElement( 'select' );
		privacy.className = 'bn-lightbox__field-input';
		// MediaVerse Pro sends the levels with each media item; with MediaVerse Free alone, or when
		// Pro sends none, they come from its own list, handed over in the page config. Never a list
		// kept on this side. The site owner can lock privacy: then there is no choice to offer.
		var engineOpts = m.privacy_options && Object.keys( m.privacy_options ).length ? m.privacy_options : null;
		// wp_localize_script sends false as an empty string, so read it by truthiness; a config
		// without the key (an older cached page) is not a lock.
		var privacyLocked = ( 'canChoosePrivacy' in cfg ) && ! cfg.canChoosePrivacy;
		var opts = privacyLocked ? {} : ( engineOpts || cfg.privacyChoices || {} );
		var privacyTouched = false;
		privacy.addEventListener( 'change', function () { privacyTouched = true; } );
		// 'loggedin' is a stored synonym of 'members'.
		var current_level = 'loggedin' === m.privacy ? 'members' : m.privacy;
		// Sent only to those who may edit the item, by MediaVerse Pro 2.8.2+.
		var people = Array.isArray( m.custom_users ) ? peoplePicker( m.custom_users ) : null;
		var peopleBefore = people ? people.ids().join() : '';
		var levelShown = false;
		Object.keys( opts ).forEach( function ( k ) {
			var o = document.createElement( 'option' );
			var v = opts[ k ];
			// privacy_options arrives either as {value: label} or as a list of
			// {value,label} objects depending on the engine version; accept both
			// rather than guessing one shape.
			o.value = ( v && v.value ) ? v.value : k;
			o.textContent = ( v && v.label ) ? v.label : String( v );
			// MediaVerse Pro calls its friends level "Friends Only"; on this site that is Connections.
			if ( engineOpts && 'friends' === o.value && cfg.connectionsLabel ) { o.textContent = cfg.connectionsLabel; }
			// An older MediaVerse Pro does not say who is on the list, so there is nothing to edit it with.
			if ( 'custom' === o.value && ! people ) { return; }
			if ( o.value === current_level ) { o.selected = true; levelShown = true; }
			privacy.appendChild( o );
		} );
		// A level this list does not hold (a Space or message level): say so, rather than showing
		// the first option as if it were the item's setting. Nothing is sent unless the member picks.
		if ( privacy.options.length > 0 && ! levelShown ) {
			var keep = document.createElement( 'option' );
			keep.value = '';
			keep.disabled = true;
			keep.selected = true;
			keep.textContent = I18N.keepCurrent || 'Keep the current setting';
			privacy.insertBefore( keep, privacy.firstChild );
		}

		var dl = document.createElement( 'input' );
		dl.type = 'checkbox';
		dl.className = 'bn-lightbox__field-check';
		dl.checked = !! m.allow_download;

		// MediaVerse 2.8.1+ sends the item's comments switch and saves it on this same route;
		// an older MediaVerse sends no such field, so there is no switch to offer.
		var offerComments = 'allow_comments' in m;
		var comments = document.createElement( 'input' );
		comments.type = 'checkbox';
		comments.className = 'bn-lightbox__field-check';
		comments.checked = false !== m.allow_comments;

		host.appendChild( field( __( 'Title' ), title ) );
		host.appendChild( field( __( 'Description' ), desc ) );
		// No levels to offer: no select at all, rather than a blank one that would send nothing.
		if ( privacy.options.length > 0 ) {
			host.appendChild( field( __( 'Privacy' ), privacy ) );
			// An album decides who sees its photos (a space album does not: MediaVerse 2.8.3+ says which). A choice made
			// here would only wait until the photo leaves the album, so say who decides instead of taking it.
			if ( m.album && m.album.inherits_privacy ) {
				privacy.disabled = true;
				var albumHint = document.createElement( 'p' );
				albumHint.className = 'bn-lightbox__field-hint';
				albumHint.id = 'bn-lightbox-privacy-album';
				albumHint.textContent = ( I18N.privacyFollowsAlbum || 'The album "%s" sets who can see this. Change the album\'s privacy, or take this out of the album.' ).replace( '%s', function () { return typed( m.album.title ); } ) + ' ';
				if ( m.album.link ) {
					var albumLink = document.createElement( 'a' );
					albumLink.href = m.album.link;
					albumLink.textContent = I18N.openAlbum || 'Open the album';
					albumHint.appendChild( albumLink );
				}
				privacy.setAttribute( 'aria-describedby', albumHint.id );
				host.appendChild( albumHint );
			} else if ( people ) {
				var showPeople = function () { people.el.hidden = 'custom' !== privacy.value; };
				privacy.addEventListener( 'change', showPeople );
				showPeople();
				host.appendChild( people.el );
			}
		} else if ( privacyLocked ) {
			var lockHint = document.createElement( 'p' );
			lockHint.className = 'bn-lightbox__field-hint';
			lockHint.textContent = I18N.privacyLocked || 'The site owner sets who can see media.';
			host.appendChild( lockHint );
		}
		// With the site's downloads off no item can allow them, so the box would do nothing: leave it out.
		var offerDownload = !! cfg.downloadsOn; // wp_localize_script sends '1' or ''.
		if ( offerDownload ) {
			host.appendChild( field( __( 'Allow downloads' ), dl ) );
			// Say what the switch can and cannot do, so an owner does not rely on it as protection.
			var dlHint = document.createElement( 'p' );
			dlHint.className = 'bn-lightbox__field-hint';
			dlHint.textContent = __( 'Off removes the Download button and the player\'s download option. It cannot stop someone who can play or view it from saving or recording it.' );
			host.appendChild( dlHint );
		}

		if ( offerComments ) {
			host.appendChild( field( __( 'Allow comments on this media', 'buddynext' ), comments ) );
		}

		var actions = document.createElement( 'div' );
		actions.className = 'bn-lightbox__panel-actions';
		actions.appendChild( panelBtn( __( 'Save changes' ), 'primary', function () {
			var changes = {
				title: title.value,
				description: desc.value,
			};
			if ( offerDownload ) {
				changes.allow_download = dl.checked;
			}
			if ( offerComments ) {
				changes.allow_comments = comments.checked;
			}
			// Only a level the member actually chose is sent, so an item whose current level is not in
			// the list is never changed by pressing Save on something else.
			var forPeople = people && ! privacy.disabled && 'custom' === privacy.value;
			if ( forPeople && ! people.ids().length ) {
				notify( I18N.peopleEmpty || 'Add at least one person, or choose another privacy setting.', 'error' );
				people.input.focus();
				return;
			}
			var first = Promise.resolve();
			if ( forPeople && ( privacyTouched || people.ids().join() !== peopleBefore ) ) {
				// The list has its own route in MediaVerse Pro; the PATCH below takes a level only.
				first = window.buddynextRest.restFetch( '/media/' + current + '/privacy', {
					base: REST.replace( /\/mvs\/v1$/, '/mvs-pro/v1' ),
					nonce: cfg.nonce || '',
					method: 'PUT',
					body: { privacy: 'custom', custom_users: people.ids() },
					toastOnError: false,
				} ).then( function ( res ) { return res.ok ? res : Promise.reject( res ); } );
			} else if ( privacyTouched && ! forPeople && privacy.options.length > 0 ) {
				changes.privacy = privacy.value;
			}
			var editing = current;
			first.then( function () {
				return api( '/media/' + editing, { method: 'PATCH', json: changes } );
			} ).then( function ( updated ) {
				if ( updated && updated.id ) {
					updated = typedMedia( updated );
					currentMedia = updated;
					renderCaption( updated );
					applyDownload( updated, false );
					applyCommentsAllowed( updated );
					syncTileDownload( parseInt( updated.id, 10 ), false === updated.allow_download );
				}
				closeExtraPanel();
				notify( I18N.changesSaved || 'Changes saved', 'success' );
			} ).catch( function ( res ) {
				// The panel stays open with what the member typed; say why it did not save.
				notify( window.buddynextRest.restError( res, I18N.changesFailed || 'Could not save your changes. Try again.' ), 'error' );
			} );
		} ) );
		actions.appendChild( panelBtn( __( 'Cancel' ), 'ghost', closeExtraPanel ) );
		host.appendChild( actions );
		title.focus();
	}

	/**
	 * Save = bookmark the POST this photo belongs to.
	 *
	 * It used to open a MediaVerse Pro COLLECTIONS panel. That put two different
	 * stores behind one icon: the identical-looking Save on the feed card writes
	 * a BuddyNext bookmark, so a member who saved a photo from the lightbox found
	 * nothing in their saved list, and on a site without MediaVerse Pro the
	 * control answered its own 404 by deleting itself mid-click (Basecamp
	 * 10259604003). Collections are MediaVerse's feature and stay MediaVerse's;
	 * BuddyNext does not need one at this end, so this surface is gone rather
	 * than repaired.
	 *
	 * One icon, one object, one saved list. The button only renders when the
	 * media has a post parent - there is nothing to bookmark otherwise - so
	 * there is no unavailable state left to explain.
	 */
	function setSaved( on ) {
		paintSave( panel.save, on );
	}

	function toggleSave() {
		if ( ! requireLogin() || ! currentPostId ) { return; }

		var postId = currentPostId;
		var was    = panel.save && 'true' === panel.save.getAttribute( 'aria-pressed' );
		setSaved( ! was ); // Optimistic.

		bnApi( '/posts/' + postId + '/bookmark', { method: was ? 'DELETE' : 'POST' } )
			.then( function () {
				// A stale response must not repaint a photo the member has since
				// scrolled past.
				if ( postId !== currentPostId ) { return; }
				notify( was ? ( I18N.removedFromSaved || 'Removed from saved' ) : ( I18N.saved || 'Saved' ), 'success' );
			} )
			.catch( function () {
				if ( postId === currentPostId ) { setSaved( was ); }
			} );
	}

	/**
	 * MediaVerse owns whether an item takes comments and reactions and says so on the
	 * media: `allow_comments` (its switch), `can_comment`, `can_react` and `can_take_part` (this viewer).
	 * Closed, the composer goes and MediaVerse's note shows, and the reaction buttons
	 * stay as counts. Someone who may only look gets no Share, and no Save beyond taking one
	 * back (bn-media.css). null = not known yet.
	 *
	 * @param {Object|null} m Media REST response.
	 */
	function applyCommentsAllowed( m ) {
		var off = !! m && ( false === m.allow_comments || false === m.can_comment );
		overlay.querySelectorAll( '.bn-lightbox__reaction' ).forEach( function ( btn ) { btn.disabled = !! m && false === m.can_react; } );
		overlay.classList.toggle( 'bn-lightbox--look-only', !! m && false === m.can_take_part );
		if ( panel.form ) { panel.form.hidden = off; }
		if ( panel.commentsOff ) { panel.commentsOff.hidden = ! off; }
	}

	function reloadComments() {
		if ( current ) { loadComments( current ); }
	}

	function addComment() {
		if ( ! requireLogin() || ! current ) { return; }
		var val = ( panel.input.value || '' ).trim();
		if ( ! val ) { return; }
		var id     = current;
		var postId = currentPostId;
		panel.input.value = '';
		var write = postId > 0
			? bnApi( '/comments', { method: 'POST', json: { object_type: 'post', object_id: postId, content: val } } ).then( function ( data ) { publishCommentCount( postId, data, { added: data && data.id } ); } )
			: api( '/media/' + id + '/comments', { method: 'POST', json: { content: val } } );
		write.then( function () {
			if ( current === id ) { loadComments( id ); }
		} ).catch( function ( res ) {
			// Give the text back rather than losing what the member typed, and say
			// why (the server's own message, e.g. comments turned off for the item).
			if ( current === id && ! panel.input.value ) { panel.input.value = val; }
			notify( window.buddynextRest.restError( res, __( 'Could not post your comment. Try again.', 'buddynext' ) ), 'error' );
		} );
	}

	function requireLogin() {
		if ( LOGGED_IN ) { return true; }
		if ( window.bnToast ) { window.bnToast( I18N.loginPrompt || 'Log in to react and comment.', 'info' ); }
		return false;
	}

	// ── Open / close / nav ────────────────────────────────────────────────────
	function open( tiles, startIndex ) {
		if ( ! shell() ) { return; }
		gallery = tiles.map( tileToItem ).filter( function ( i ) { return i.src; } );
		if ( ! gallery.length ) { return; }
		index = Math.max( 0, Math.min( startIndex, gallery.length - 1 ) );
		lastFocus = document.activeElement;
		// Safari and Firefox on macOS do not focus a button or link on click: remember the tile that was pressed.
		if ( ( ! lastFocus || lastFocus === document.body ) && window.event && window.event.target && window.event.target.closest ) {
			lastFocus = window.event.target.closest( 'a, button, [tabindex], [role="button"]' ) || lastFocus;
		}
		renderMedia();
		if ( gallery[ index ].id ) { loadPanel( gallery[ index ].id ); }
		overlay.hidden = false;
		document.body.classList.add( 'bn-lightbox-open' );
		if ( ! releaseTrap && 'function' === typeof window.bnTrapFocus ) { releaseTrap = window.bnTrapFocus( overlay ); }
		var closeBtn = overlay.querySelector( '[data-bn-lb-close].bn-lightbox__close' );
		if ( closeBtn ) { closeBtn.focus(); }
	}

	function close() {
		if ( ! overlay ) { return; }
		overlay.hidden = true;
		document.body.classList.remove( 'bn-lightbox-open' );
		if ( releaseTrap ) { releaseTrap(); releaseTrap = null; }
		clear( stage ); // stop video playback
		gallery = [];
		current = null;
		if ( lastFocus && lastFocus.focus ) { lastFocus.focus(); }
	}

	function step( delta ) {
		if ( gallery.length < 2 ) { return; }
		index = ( index + delta + gallery.length ) % gallery.length;
		renderMedia();
		if ( gallery[ index ].id ) { loadPanel( gallery[ index ].id ); }
	}

	// Openable media types. Audio is included so it reaches the same detail/manage
	// surface as image/video (privacy, delete, reactions) — it was the one type with
	// no path to its privacy control (card 10268294892).
	function isOpenableType( type ) {
		return 'image' === type || 'video' === type || 'audio' === type;
	}

	// A tile whose chosen size is missing on the storage falls back to the
	// original, once. Errors do not bubble, so listen in the capture phase, and
	// sweep the images that already failed before this script ran.
	function useFallback( img ) {
		var src = img.getAttribute( 'data-bn-fallback-src' );
		if ( ! src ) { return; }
		img.removeAttribute( 'data-bn-fallback-src' );
		var pic = img.parentElement && 'PICTURE' === img.parentElement.tagName ? img.parentElement : null;
		if ( pic ) {
			Array.prototype.forEach.call( pic.querySelectorAll( 'source' ), function ( s ) { s.remove(); } );
		}
		img.removeAttribute( 'srcset' );
		img.src = src;
	}
	document.addEventListener( 'error', function ( e ) {
		var t = e.target;
		if ( t && 'IMG' === t.tagName && t.hasAttribute( 'data-bn-fallback-src' ) ) { useFallback( t ); }
	}, true );
	Array.prototype.forEach.call( document.querySelectorAll( 'img[data-bn-fallback-src]' ), function ( img ) {
		if ( img.complete && 0 === img.naturalWidth && img.currentSrc ) { useFallback( img ); }
	} );

	// Downloads off: our players (tiles, this viewer, DMs) carry
	// controlsList="nodownload", which drops Download from the browser's player
	// menu; refuse the right-click menu on them too, so "Save audio as" is not
	// one click away. A deterrent - anyone who can play the file can record it.
	document.addEventListener( 'contextmenu', function ( e ) {
		if ( e.target.closest && e.target.closest( 'audio[controlslist~="nodownload"], video[controlslist~="nodownload"]' ) ) {
			e.preventDefault();
		}
	} );

	// Delegated open. Audio keeps its inline native player, so a click on that
	// player must PLAY, not open — skip clicks that land inside an <audio>/<video>
	// element (its own controls). The music icon and the rest of the tile still open.
	document.addEventListener( 'click', function ( e ) {
		// A tile, or the title of a playable clip card (MediaRenderer::feed_card): one viewer for both.
		var tile = e.target.closest( '.bn-media-tile[data-bn-media-id], [data-bn-card-open]' );
		if ( ! tile ) { return; }
		if ( e.target.closest( 'audio, video, [data-bn-card-play]' ) ) { return; }
		if ( tile.href && ( e.metaKey || e.ctrlKey || e.shiftKey || e.altKey ) ) { return; } // A link opened in a new tab or window.
		var type = tile.getAttribute( 'data-media-type' );
		if ( ! isOpenableType( type ) ) { return; }
		e.preventDefault();
		var grid  = tile.closest( '[data-bn-media-grid]' ) || tile.parentElement;
		var tiles = Array.prototype.slice.call(
			grid.querySelectorAll( '.bn-media-tile[data-bn-media-id], [data-bn-card-open]' )
		).filter( function ( t ) {
			return isOpenableType( t.getAttribute( 'data-media-type' ) );
		} );
		open( tiles, tiles.indexOf( tile ) );
	} );

	// A link to one item on a Media tab (?bn_media=ID, a media notification's Open) opens it,
	// once the page has loaded: the REST client is a deferred module that runs after this script.
	function openLinked() {
		var linked = parseInt( new URLSearchParams( window.location.search ).get( 'bn_media' ), 10 );
		var linkedTile = linked > 0 ? document.querySelector( '.bn-media-tile[data-bn-media-id="' + linked + '"]' ) : null;
		if ( linkedTile ) { linkedTile.click(); }
	}
	if ( 'complete' === document.readyState ) { openLinked(); } else { window.addEventListener( 'load', openLinked ); }

	document.addEventListener( 'keydown', function ( e ) {
		if ( ! overlay || overlay.hidden ) { return; }
		// A dialog opened over the lightbox (Block, Report, Share) handles its own
		// keys in the capture phase and marks them handled - leave those alone, or
		// one Escape closes both the dialog and the photo behind it.
		if ( e.defaultPrevented ) { return; }
		// Don't hijack arrows while typing a comment.
		var typing = document.activeElement && document.activeElement.matches( 'input, textarea' );
		if ( 'Escape' === e.key ) {
			// Escape closes one layer: the open ⋯ menu first, the viewer after.
			if ( panel.menu && ! panel.menu.hidden ) {
				closeMenu();
				if ( panel.more ) { panel.more.focus(); }
				return;
			}
			close();
		}
		else if ( ! typing && 'ArrowLeft' === e.key ) { step( -1 ); }
		else if ( ! typing && 'ArrowRight' === e.key ) { step( 1 ); }
	} );
}() );
