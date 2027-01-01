/**
 * BuddyNext native messaging store (`buddynext/messages`).
 *
 * BuddyNext owns the /messages/ UI end-to-end and consumes the WPMediaVerse
 * messaging engine at the API level only (mvs/v1) — no MVS screens are embedded.
 * The conversation rail and thread are server-rendered via the dm-* partials;
 * this store drives the live interactions: sending, polling for new messages,
 * read receipts, reactions, replies, and conversation delete. Opening a
 * conversation, switching tabs, and search use the rail's real <a href> links
 * (server re-render), so the store only renders message bubbles client-side.
 *
 * Config arrives via the wrapper's data-wp-context: { mvsRest, nonce, userId,
 * activeConvId, messagesUrl }.
 *
 * @package BuddyNext
 */

import { store, getContext, getElement, withSyncEvent } from '@wordpress/interactivity';
import { bnConfirm, bnBlockConfirm, bnReportDialog, bnToast } from '@buddynext/shell-dialog';
import { restError, restFetch, toastRestError } from '@buddynext/rest-client';
// Shared client-side thumbnail only — DM upload stays on MediaVerse's own
// conversation-scoped (privacy:'dm') endpoint; this just unifies the fast
// small preview so a large attachment doesn't decode full-res into the chip.
import { mediaPreview, dataUrlToBlob } from '@buddynext/upload-core';

/* -- i18n -------------------------------------------------------------- */
/* Translated strings are injected server-side into the Interactivity state
 * (AssetService::i18n_messages) because Script Modules cannot use
 * wp_set_script_translations(). The dictionary is read once from the
 * buddynext/messages namespace below; each lookup keeps the English literal as
 * a fallback so the UI never breaks if the state is absent. fmt() fills
 * sprintf-style '%s'/'%d' placeholders. */
let I18N = {};
// Every reaction on the site, slug => { url, label } (AssetService::i18n_messages).
let REACTIONS = {};
// Debounce handle for the in-conversation message search.
let dmSearchTimer = null;
function t( k, fb ) { return ( I18N && I18N[ k ] ) || fb; }
function fmt( tpl, ...vals ) { let i = 0; return String( null == tpl ? '' : tpl ).replace( /%[sd]/g, () => String( vals[ i++ ] ?? '' ) ); }

/**
 * What a member typed, as the HTML the messages route reads. Sent raw, "a<b then c" is an
 * unfinished tag there and everything after the "<" is dropped.
 *
 * @param {string} text Typed text.
 * @return {string} HTML with the same text.
 */
function typedHtml( text ) {
	return text.replace( /&/g, '&amp;' ).replace( /</g, '&lt;' ).replace( />/g, '&gt;' );
}

/**
 * A stored message or member name as the text a reader sees ("R&amp;D" is "R&D"). The parsed document is inert:
 * no script runs and nothing loads.
 *
 * @param {string} html Stored message HTML.
 * @return {string} Plain text.
 */
function messageText( html ) {
	const source = String( html == null ? '' : html ).replace( /<br\s*\/?>\n?/gi, '\n' );
	return /[<&]/.test( source ) ? new DOMParser().parseFromString( source, 'text/html' ).body.textContent : source;
}

/**
 * Append plain text to an element, converting newlines to <br> via real DOM
 * nodes (no innerHTML — the body can never inject markup).
 *
 * @param {HTMLElement} el    Target element.
 * @param {string}      value Raw text.
 * @return {void}
 */
function appendText( el, value ) {
	const lines = ( value == null ? '' : String( value ) ).split( '\n' );
	lines.forEach( ( line, i ) => {
		if ( i > 0 ) {
			el.appendChild( document.createElement( 'br' ) );
		}
		el.appendChild( document.createTextNode( line ) );
	} );
}

/**
 * An avatar image URL safe to put in an <img src>: http(s) or a data:image (the
 * default avatar), never any other scheme. '' when it is neither.
 *
 * @param {string} url Avatar URL from the server.
 * @return {string} The URL, or ''.
 */
function avatarSrc( url ) {
	return /^(https?:\/\/|data:image\/)/i.test( String( url || '' ) ) ? String( url ) : '';
}

/**
 * The thread message-log element (append target), or null.
 *
 * @return {HTMLElement|null} Log element.
 */
function logEl() {
	return document.querySelector( '[data-wp-interactive="buddynext/messages"] [role="log"]' );
}

// Debounce timer for the New-message recipient search.
let composeSearchTimer = 0;

// Open-thread polling state. Only ONE conversation polls at a time: switching
// threads (or closing one under client-side nav) must replace the previous
// interval, never stack a second one that keeps hitting the old conversation
// forever. Held at module scope because data-wp-init gives no teardown hook.
let threadPollTimer          = null; // window.setInterval id for the open thread.
let threadPollFn             = null; // The current thread's poll function (for refocus catch-up).
let threadPollVisibilityBound = false; // visibilitychange and realtime listeners bound once.

const POLL_INTERVAL      = 5000;
// With Pro realtime connected and ctx.changesAnnounced, a change arrives as bn:realtime:message-*, so the timer is only a safety net.
const LIVE_POLL_INTERVAL = 30000;

// Throttle outbound typing pings. The engine stores typing in wp_cache with a 5s
// TTL, so one ping per few seconds while the composer is active keeps the pip
// alive without a request per keystroke.
let lastTypingPing = 0;

/**
 * Stop the open-thread poll, if any.
 *
 * @return {void}
 */
/**
 * Re-read the conversation list from the server-rendered page, so the Pinned and
 * Recent sections, their order and their headers match what the server now has.
 * The rail rows carry no directives, so swapping their markup is safe. The counts beside the title and
 * on the tabs come along; the open conversation, the search filter and the keyboard focus stay.
 *
 * @param {number} activeConvId Open conversation ID.
 * @return {Promise<void>}
 */
async function refreshRailList( activeConvId ) {
	const list = document.querySelector( '.bn-dm-rail__list' );
	if ( ! list ) {
		return;
	}
	try {
		const res = await fetch( window.location.href, { credentials: 'same-origin' } );
		if ( ! res.ok ) {
			return;
		}
		const doc   = new DOMParser().parseFromString( await res.text(), 'text/html' );
		const fresh = doc.querySelector( '.bn-dm-rail__list' );
		if ( ! fresh ) {
			return;
		}
		const focused = list.contains( document.activeElement ) ? document.activeElement.dataset.convId : 0;
		list.innerHTML = fresh.innerHTML;
		[ '.bn-dm-rail__head', '.bn-dm-rail__tabs [data-tab="unread"]', '.bn-dm-rail__tabs [data-tab="requests"]' ].forEach( ( part ) => {
			const now = doc.querySelector( part );
			const old = document.querySelector( part );
			if ( now && old ) {
				old.innerHTML = now.innerHTML;
			}
		} );
		list.querySelector( '[aria-current]' )?.removeAttribute( 'aria-current' );
		list.querySelector( '[data-conv-id="' + activeConvId + '"]' )?.setAttribute( 'aria-current', 'true' );
		if ( focused ) {
			list.querySelector( '[data-conv-id="' + focused + '"]' )?.focus();
		}
		document.getElementById( 'bn-dm-search' )?.dispatchEvent( new Event( 'input' ) );
	} catch ( e ) {
		// The list catches up on the next page load.
	}
}

function stopThreadPoll() {
	if ( threadPollTimer ) {
		window.clearInterval( threadPollTimer );
		threadPollTimer = null;
	}
	threadPollFn = null;
}

// Curated common emoji for the composer picker. Emoji are message content, so
// the set lives here in JS rather than in PHP chrome.
const EMOJI_SET = [
	'😀', '😁', '😂', '🤣', '😊', '😍', '😘', '😎', '🤩', '🤗',
	'🤔', '😐', '😴', '😢', '😭', '😡', '👍', '👎', '👏', '🙌',
	'🙏', '💪', '🔥', '✨', '🎉', '❤️', '💔', '💯', '👀', '🚀',
	'☕', '🍕', '🎂', '🌟', '✅', '❌', '⚡', '💬', '👋', '🤝',
];

/**
 * Insert text at the cursor in a textarea, keep focus, and refresh autosize.
 *
 * @param {HTMLTextAreaElement|null} el   Target textarea.
 * @param {string}                   text Text to insert.
 * @return {void}
 */
function insertAtCursor( el, text ) {
	if ( ! el ) {
		return;
	}
	const start = el.selectionStart != null ? el.selectionStart : el.value.length;
	const end   = el.selectionEnd != null ? el.selectionEnd : el.value.length;
	el.value    = el.value.slice( 0, start ) + text + el.value.slice( end );
	const pos   = start + text.length;
	el.focus();
	el.setSelectionRange( pos, pos );
	el.style.height = 'auto';
	el.style.height = Math.min( el.scrollHeight, 160 ) + 'px';
}

/**
 * Build a non-result status line for the recipient picker (hint / empty).
 *
 * @param {string} text Message text.
 * @return {HTMLElement} The <li> node.
 */
function composeMessage( text ) {
	const li = document.createElement( 'li' );
	li.className = 'bn-dm-compose__hint';
	li.textContent = text || '';
	return li;
}

/**
 * Build one tile in the "your photos" media grid (DOM only).
 *
 * @param {Object} media Media item { id, thumbnail_url|file_url, title }.
 * @return {HTMLElement} The <li> tile.
 */
function buildMediaTile( media ) {
	const thumb = media.thumbnail_url || media.file_url || '';
	const li = document.createElement( 'li' );
	li.className = 'bn-dm-media__tile';
	li.setAttribute( 'role', 'option' );
	li.tabIndex = 0;
	li.dataset.mediaId = String( media.id || 0 );
	li.dataset.thumb   = thumb;
	li.dataset.title   = media.title || '';
	const img = document.createElement( 'img' );
	img.src = thumb;
	img.alt = media.title || '';
	img.loading = 'lazy';
	li.appendChild( img );
	return li;
}

/**
 * Fill the conversation info panel's "Shared photos" grid from the image media
 * already rendered in the thread — no extra request, just reads the loaded
 * `.bn-dm-msg__media` thumbnails. Covers media in messages loaded so far. For
 * the full conversation history (and the app) use GET /conversations/{id}/media.
 *
 * @return {void}
 */
function collectSharedMedia() {
	const grid = document.querySelector( '.bn-dm-info__media' );
	if ( ! grid ) {
		return;
	}

	const imgs = document.querySelectorAll( '.bn-dm-msg__media[data-type="image"] .bn-media-tile__img' );
	grid.textContent = '';

	if ( ! imgs.length ) {
		const empty = document.createElement( 'li' );
		empty.className = 'bn-dm-info__media-empty';
		empty.textContent = t( 'noPhotosShared', 'No photos shared yet.' );
		grid.appendChild( empty );
		return;
	}

	imgs.forEach( ( img ) => {
		const li   = document.createElement( 'li' );
		li.className = 'bn-dm-info__media-tile';
		const a    = document.createElement( 'a' );
		const link = img.closest( 'a' );
		a.href   = ( link && link.href ) || img.src;
		a.target = '_blank';
		a.rel    = 'noopener';
		const thumb = document.createElement( 'img' );
		thumb.src     = img.src;
		thumb.alt     = img.alt || '';
		thumb.loading = 'lazy';
		a.appendChild( thumb );
		li.appendChild( a );
		grid.appendChild( li );
	} );
}

/**
 * Build a hint/empty line for the media grid.
 *
 * @param {string} text Message.
 * @return {HTMLElement} The <li> node.
 */
function mediaHint( text ) {
	const li = document.createElement( 'li' );
	li.className = 'bn-dm-media__hint';
	li.textContent = text || '';
	return li;
}

/**
 * Build one recipient-picker result row (DOM nodes only — no innerHTML).
 *
 * @param {Object} member Member row { user_id, display_name, handle, avatar_url }.
 * @return {HTMLElement} The <li> option node.
 */
function buildComposeResult( member ) {
	const li = document.createElement( 'li' );
	li.className = 'bn-dm-compose__result';
	li.setAttribute( 'role', 'option' );
	li.tabIndex = 0;
	li.dataset.userId = String( member.user_id || 0 );
	li.dataset.userName = messageText( member.display_name );

	const avatar = document.createElement( 'span' );
	avatar.className = 'bn-avatar';
	avatar.dataset.size = 'sm';
	if ( avatarSrc( member.avatar_url ) ) {
		const img = document.createElement( 'img' );
		img.src = avatarSrc( member.avatar_url );
		img.alt = '';
		img.width = 28;
		img.height = 28;
		img.loading = 'lazy';
		avatar.appendChild( img );
	}

	const meta = document.createElement( 'span' );
	meta.className = 'bn-dm-compose__result-meta';
	const name = document.createElement( 'span' );
	name.className = 'bn-dm-compose__result-name';
	name.textContent = messageText( member.display_name );
	const handle = document.createElement( 'span' );
	handle.className = 'bn-dm-compose__result-handle';
	handle.textContent = member.handle ? '@' + member.handle : '';
	meta.appendChild( name );
	meta.appendChild( handle );

	li.appendChild( avatar );
	li.appendChild( meta );
	return li;
}

/**
 * Map a mvs-pro group participant list into the enriched roster shape the
 * members panel renders (mirrors MessagesData::roster on the PHP side).
 *
 * @param {Array}  participants Engine participants ({ id|user_id, role, display_name }).
 * @param {number} userId       Viewing user id.
 * @return {{ viewerIsAdmin: boolean, members: Array }}
 */
function mapGroupMembers( participants, userId ) {
	const list = Array.isArray( participants ) ? participants : [];
	const uid  = parseInt( userId, 10 );
	const me   = list.find( ( p ) => parseInt( p.id != null ? p.id : p.user_id, 10 ) === uid );
	const viewerIsAdmin = !! me && me.role === 'admin';
	const members = list.map( ( p ) => {
		const id      = parseInt( p.id != null ? p.id : p.user_id, 10 ) || 0;
		const isAdmin = p.role === 'admin';
		const isSelf  = id === uid;
		return {
			id,
			name: messageText( p.display_name || p.name ),
			role: p.role || 'member',
			role_label: isAdmin ? t( 'roleAdmin', 'Admin' ) : t( 'roleMember', 'Member' ),
			role_action_label: isAdmin ? t( 'makeMember', 'Make member' ) : t( 'makeAdmin', 'Make admin' ),
			is_admin: isAdmin,
			is_self: isSelf,
			can_manage: viewerIsAdmin && ! isSelf,
		};
	} );
	return { viewerIsAdmin, members };
}

/**
 * Update the live group context (roster, admin flag, member count) from a
 * mvs-pro group response shape.
 *
 * @param {Object} ctx  Interactivity context.
 * @param {Object} data Group shape ({ participants, member_count }).
 * @return {boolean} True when applied.
 */
function applyGroupShape( ctx, data ) {
	if ( ! data || ! Array.isArray( data.participants ) ) {
		return false;
	}
	const mapped = mapGroupMembers( data.participants, ctx.userId );
	ctx.activeMembers = mapped.members;
	ctx.activeIsAdmin = mapped.viewerIsAdmin;
	ctx.memberCount = data.member_count || mapped.members.length;
	return true;
}

/**
 * Normalise a message's media into { type, thumbnail, url, title }, or null.
 * Handles the local optimistic shape (msg.media), mvs media_share, and the
 * legacy WP attachment shape.
 *
 * @param {Object} msg Message row.
 * @return {Object|null} Normalised media.
 */
function normalizeMedia( msg ) {
	if ( msg.media && typeof msg.media === 'object' ) {
		return msg.media;
	}
	if ( msg.media_share && typeof msg.media_share === 'object' ) {
		const s = msg.media_share;
		// MediaVerse signs `url`/`download_url` through its access-controlled
		// serve endpoint for the conversation viewer; `permalink` is legacy
		// fallback only (no longer shipped for 'dm' media).
		return {
			id: parseInt( s.id, 10 ) || 0,
			type: s.type || 'image',
			thumbnail: s.thumbnail || '',
			url: s.url || s.permalink || '',
			downloadUrl: s.download_url || s.url || s.permalink || '',
			title: s.title || '',
			detail: s.detail || '',
			duration: parseInt( s.duration, 10 ) || 0,
			// The item's own answer when the engine sends one; a just-sent item
			// otherwise follows the site switch, as its per-item flag is fresh.
			noDownload: false === s.allow_download || false === messagesStore.state.downloads,
		};
	}
	if ( msg.attachment && typeof msg.attachment === 'object' ) {
		const a = msg.attachment;
		const isImg = ( a.mime || '' ).indexOf( 'image/' ) === 0;
		return { type: isImg ? 'image' : 'file', thumbnail: a.thumbnail || a.url || '', url: a.url || '', title: a.name || '' };
	}
	return null;
}

/**
 * Server timestamps are UTC. created_at is a bare MySQL datetime ("2026-09-25 00:52:00"),
 * which Date() would read as browser-local, so it gets a Z; epoch seconds and ISO strings
 * pass through.
 *
 * @param {string|number} raw Server timestamp.
 * @return {Date} The instant.
 */
function parseServerDate( raw ) {
	if ( ! raw ) {
		return new Date();
	}
	const str = String( raw );
	if ( /^\d+$/.test( str ) ) {
		return new Date( Number( str ) * 1000 );
	}
	return new Date( /[zZ]$|[+-]\d\d:?\d\d$/.test( str ) ? str : str.replace( ' ', 'T' ) + 'Z' );
}

/**
 * An instant exactly as the server prints it: a WP time_format or date_format in the site zone.
 * Handles the tokens those formats use and backslash escapes.
 * ponytail: offset is today's; a message from across a DST switch reads 1h off until reload.
 * ponytail: am/pm is English, wp_date() localizes it; map through i18n if a locale asks.
 *
 * @param {Date}   date     Instant to print.
 * @param {string} [format] PHP format; the site's time format by default.
 * @return {string} Formatted text.
 */
function siteClock( date, format ) {
	const clock = ( messagesStore.state && messagesStore.state.clock ) || {};
	const d     = new Date( date.getTime() + ( clock.offset || 0 ) * 1000 );
	const h     = d.getUTCHours();
	const pad   = ( n ) => String( n ).padStart( 2, '0' );
	const map   = {
		g: h % 12 || 12,
		G: h,
		h: pad( h % 12 || 12 ),
		H: pad( h ),
		i: pad( d.getUTCMinutes() ),
		s: pad( d.getUTCSeconds() ),
		a: h < 12 ? 'am' : 'pm',
		A: h < 12 ? 'AM' : 'PM',
	};
	if ( format ) {
		const names = clock.names || {};
		const day   = d.getUTCDate();
		const month = d.getUTCMonth();
		Object.assign( map, {
			d: pad( day ),
			j: day,
			m: pad( month + 1 ),
			n: month + 1,
			Y: d.getUTCFullYear(),
			y: pad( d.getUTCFullYear() % 100 ),
			F: ( names.month || [] )[ month ],
			M: ( names.monthShort || [] )[ month ],
			l: ( names.day || [] )[ d.getUTCDay() ],
			D: ( names.dayShort || [] )[ d.getUTCDay() ],
			S: 10 < day && day < 14 ? 'th' : ( [ 'th', 'st', 'nd', 'rd' ][ day % 10 ] || 'th' ),
		} );
	}
	return String( format || clock.format || 'g:i A' ).replace( /\\?./g, ( ch ) => ( ch.length > 1 ? ch[ 1 ] : String( ch in map ? map[ ch ] : ch ) ) );
}

/**
 * The site-zone day of an instant, as dm-message.php prints data-day.
 *
 * @param {Date} date Instant.
 * @return {string} Y-m-d.
 */
function siteDay( date ) {
	return siteClock( date, 'Y-m-d' );
}

/**
 * One day line above the first message of each day, as dm-thread-messages.php draws them. Run after messages are added
 * or removed: it adds missing lines, drops spare ones and renames "Today" once the day has passed.
 *
 * @param {HTMLElement} log Message log.
 * @return {void}
 */
function syncDayLines( log ) {
	const today = siteDay( new Date() );
	const names = { [ today ]: t( 'today', 'Today' ), [ siteDay( new Date( Date.now() - 86400000 ) ) ]: t( 'yesterday', 'Yesterday' ) };
	const clock = messagesStore.state.clock || {};
	const spare = new Set( log.querySelectorAll( '.bn-dm-divider' ) );
	let last    = '';
	log.querySelectorAll( '.bn-dm-msg[data-day]' ).forEach( ( msg ) => {
		const day = msg.dataset.day;
		if ( ! day || day === last ) {
			return;
		}
		last     = day;
		let line = msg.previousElementSibling;
		if ( ! line || ! line.classList.contains( 'bn-dm-divider' ) ) {
			line           = document.createElement( 'div' );
			line.className = 'bn-dm-divider';
			line.setAttribute( 'role', 'separator' );
			line.appendChild( document.createElement( 'time' ) );
			log.insertBefore( line, msg );
		}
		spare.delete( line );
		const time       = line.querySelector( 'time' );
		time.dateTime    = day;
		// Noon UTC minus the offset siteClock() adds, so the label is that same day in every zone.
		time.textContent = names[ day ] || siteClock( new Date( Date.parse( day + 'T12:00:00Z' ) - ( clock.offset || 0 ) * 1000 ), clock.dateFormat || 'F j, Y' );
	} );
	spare.forEach( ( line ) => line.remove() );
}

/**
 * A drawn message with its day, ready for syncDayLines().
 *
 * @param {Object} msg    Message row.
 * @param {number} viewer Viewing user ID.
 * @return {HTMLElement} The bubble node.
 */
function dayMessageNode( msg, viewer ) {
	const node       = buildMessageNode( msg, viewer );
	node.dataset.day = siteDay( parseServerDate( msg.created_at_gmt || msg.created_at ) );
	return node;
}

/**
 * Render a message bubble matching templates/parts/dm-message.php.
 *
 * @param {Object} msg    Message row { id, sender_id, content|body, created_at }.
 * @param {number} viewer Viewing user ID.
 * @return {HTMLElement} The bubble node.
 */
/**
 * A file in a message: icon, name and an optional second line. Mirrors templates/parts/dm-message.php;
 * a plain name when the viewer may not open it.
 *
 * @param {Object} media Normalised media.
 * @return {HTMLElement} Link or span.
 */
function buildFileRow( media ) {
	const link = 'document' === media.type ? media.url : ( media.downloadUrl || media.url );
	const row  = document.createElement( link ? 'a' : 'span' );
	row.className = 'bn-dm-msg__file';
	if ( link ) {
		row.href   = link;
		row.target = '_blank';
		row.rel    = 'noopener';
	}
	row.appendChild( strokeIcon( 'bn-icon', [ 'M15 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V7Z', 'M14 2v4a2 2 0 0 0 2 2h4', 'M10 9H8', 'M16 13H8', 'M16 17H8' ] ) );
	const text = document.createElement( 'span' );
	text.className = 'bn-dm-msg__file-text';
	const name = document.createElement( 'span' );
	name.className = 'bn-dm-msg__file-name';
	name.textContent = media.title || t( 'attachment', 'Attachment' );
	text.appendChild( name );
	if ( media.detail ) {
		const detail = document.createElement( 'span' );
		detail.className = 'bn-dm-msg__file-detail';
		detail.textContent = media.detail;
		text.appendChild( detail );
	}
	row.appendChild( text );
	return row;
}

/**
 * A line icon as DOM nodes, for bubbles drawn in the browser.
 *
 * @param {string}   className Class list.
 * @param {string[]} paths     Path data on a 24x24 grid.
 * @return {SVGElement} The icon.
 */
function strokeIcon( className, paths ) {
	const svgNs = 'http://www.w3.org/2000/svg';
	const svg = document.createElementNS( svgNs, 'svg' );
	svg.setAttribute( 'class', className );
	svg.setAttribute( 'viewBox', '0 0 24 24' );
	svg.setAttribute( 'fill', 'none' );
	svg.setAttribute( 'stroke', 'currentColor' );
	svg.setAttribute( 'stroke-width', '2' );
	svg.setAttribute( 'stroke-linecap', 'round' );
	svg.setAttribute( 'stroke-linejoin', 'round' );
	svg.setAttribute( 'aria-hidden', 'true' );
	paths.forEach( ( d ) => {
		const path = document.createElementNS( svgNs, 'path' );
		path.setAttribute( 'd', d );
		svg.appendChild( path );
	} );
	return svg;
}

/**
 * The play overlay on a video tile, as MediaRenderer prints it (assets/icons/play.svg).
 *
 * @return {HTMLElement} Overlay span.
 */
function buildPlayOverlay() {
	const svg = strokeIcon( 'bn-icon bn-media-tile__play-icon', [ 'M6 3 L20 12 L6 21 Z' ] );
	const span = document.createElement( 'span' );
	span.className = 'bn-media-tile__play';
	span.setAttribute( 'aria-hidden', 'true' );
	span.appendChild( svg );
	return span;
}

/**
 * How long an audio or video file is, read from the file in the browser before it uploads.
 *
 * The chat upload route does not answer with a length, so the bubble that appears the moment the message is
 * sent gets it from here instead of waiting for a reload.
 *
 * @param {File} file The attachment.
 * @return {Promise<number>} Whole seconds, or 0 when unknown (not audio or video, or the browser cannot read it).
 */
// The file whose length is wanted now: a slower read for an earlier pick must not land on a newer one.
let durationFor = null;

function fileDuration( file ) {
	return new Promise( ( resolve ) => {
		if ( ! /^(audio|video)\//.test( file.type || '' ) ) {
			resolve( 0 );
			return;
		}
		const el  = document.createElement( 0 === file.type.indexOf( 'video/' ) ? 'video' : 'audio' );
		const url = URL.createObjectURL( file );
		// Metadata that never fires must not hold the element and blob for good.
		const timer = window.setTimeout( () => done( 0 ), 8000 );
		const done = ( seconds ) => {
			window.clearTimeout( timer );
			el.onloadedmetadata = el.onerror = null;
			el.removeAttribute( 'src' );
			el.load();
			URL.revokeObjectURL( url );
			resolve( seconds );
		};
		el.preload = 'metadata';
		el.onloadedmetadata = () => done( isFinite( el.duration ) ? Math.round( el.duration ) : 0 );
		el.onerror = () => done( 0 );
		el.src = url;
	} );
}

/**
 * A length as a clock (1:42), like MediaRenderer::duration_label().
 *
 * @param {number} seconds Length in seconds.
 * @return {string} '' when unknown.
 */
function clockLabel( seconds ) {
	const s = Math.max( 0, Math.floor( Number( seconds ) || 0 ) );
	if ( ! s ) {
		return '';
	}
	const h = Math.floor( s / 3600 ), m = Math.floor( ( s % 3600 ) / 60 ), r = s % 60;
	return ( h ? h + ':' + String( m ).padStart( 2, '0' ) : String( m ) ) + ':' + String( r ).padStart( 2, '0' );
}

/**
 * The length badge on a video tile, as MediaRenderer::length_badge() prints it.
 *
 * @param {number} seconds Length in seconds.
 * @return {HTMLElement|null} Badge, or null when the length is unknown.
 */
function buildLengthBadge( seconds ) {
	const label = clockLabel( seconds );
	if ( ! label ) {
		return null;
	}
	const span = document.createElement( 'span' );
	span.className = 'bn-media-card__length';
	span.textContent = label;
	return span;
}

/**
 * An audio clip in a bubble: play button, progress bar and time. Mirrors MediaRenderer::chat_audio()
 * (templates/parts/dm-message.php) - change the two together; assets/js/media/card-player.js drives both.
 *
 * @param {Object} media Normalised media ({ url, noDownload, duration }).
 * @return {HTMLElement} The row.
 */
function buildAudioRow( media ) {
	const svgNs = 'http://www.w3.org/2000/svg';
	const icon = ( cls, children ) => {
		const svg = document.createElementNS( svgNs, 'svg' );
		svg.setAttribute( 'class', 'bn-icon bn-media-card__icon ' + cls );
		svg.setAttribute( 'viewBox', '0 0 24 24' );
		svg.setAttribute( 'fill', 'none' );
		svg.setAttribute( 'stroke', 'currentColor' );
		svg.setAttribute( 'stroke-width', '2' );
		svg.setAttribute( 'stroke-linecap', 'round' );
		svg.setAttribute( 'stroke-linejoin', 'round' );
		children.forEach( ( c ) => {
			const el = document.createElementNS( svgNs, c.tag );
			Object.keys( c.attrs ).forEach( ( k ) => el.setAttribute( k, c.attrs[ k ] ) );
			svg.appendChild( el );
		} );
		return svg;
	};

	const row = document.createElement( 'div' );
	row.className = 'bn-dm-audio';
	row.setAttribute( 'data-bn-media-card', 'audio' );

	const play = document.createElement( 'button' );
	play.type = 'button';
	play.className = 'bn-media-card__play';
	play.setAttribute( 'data-bn-card-play', '' );
	play.setAttribute( 'data-label-play', t( 'playAudio', 'Play audio' ) );
	play.setAttribute( 'data-label-pause', t( 'pauseAudio', 'Pause' ) );
	play.setAttribute( 'aria-label', t( 'playAudio', 'Play audio' ) );
	play.appendChild( icon( 'bn-media-card__icon--play', [ { tag: 'path', attrs: { d: 'M6 3 L20 12 L6 21 Z' } } ] ) );
	play.appendChild( icon( 'bn-media-card__icon--pause', [
		{ tag: 'rect', attrs: { x: '6', y: '4', width: '4', height: '16', rx: '1' } },
		{ tag: 'rect', attrs: { x: '14', y: '4', width: '4', height: '16', rx: '1' } },
	] ) );
	row.appendChild( play );

	const audio = document.createElement( 'audio' );
	audio.className = 'bn-media-card__media';
	audio.preload = 'none';
	if ( media.noDownload ) { audio.setAttribute( 'controlsList', 'nodownload' ); }
	audio.src = media.url;
	row.appendChild( audio );

	const seek = document.createElement( 'input' );
	seek.type = 'range';
	seek.className = 'bn-media-card__seek';
	seek.min = '0';
	seek.max = '100';
	seek.step = '0.1';
	seek.value = '0';
	seek.disabled = true;
	seek.setAttribute( 'aria-label', t( 'seek', 'Seek' ) );
	row.appendChild( seek );

	const label = clockLabel( media.duration );
	const time = document.createElement( 'span' );
	time.className = 'bn-media-card__time';
	time.setAttribute( 'data-length', label );
	time.setAttribute( 'data-error', t( 'cannotPlay', 'Can\'t play this' ) );
	time.textContent = label;
	row.appendChild( time );
	return row;
}

function buildMessageNode( msg, viewer ) {
	const isMine = parseInt( msg.sender_id, 10 ) === parseInt( viewer, 10 );
	const body   = messageText( msg.body != null ? msg.body : msg.content );

	// The engine's own line ("X added Y"): a centred note, no avatar, bubble,
	// actions or receipt. Matches templates/parts/dm-message.php.
	if ( 'system' === msg.message_type ) {
		const note = document.createElement( 'div' );
		note.className = 'bn-dm-msg bn-dm-msg--system';
		note.dataset.msgId = String( msg.id || 0 );
		note.setAttribute( 'role', 'note' );
		note.textContent = body;
		return note;
	}

	const wrap = document.createElement( 'div' );
	wrap.className = 'bn-dm-msg' + ( isMine ? ' is-mine' : '' ) + ( msg.edit_until_gmt ? ' is-editable' : '' );
	wrap.dataset.msgId = String( msg.id || 0 );

	const content = document.createElement( 'div' );
	content.className = 'bn-dm-msg__content';

	// An incoming bubble shows its own author, as templates/parts/dm-message.php
	// does: the sender's avatar (the engine sends its URL, a data:image for the default one), else their initials,
	// and in a group thread their name above the bubble.
	const senderName = messageText( msg.sender_name );
	if ( ! isMine ) {
		const avatar = document.createElement( 'span' );
		avatar.className = 'bn-avatar bn-dm-avatar bn-dm-tone-' + ( ( ( parseInt( msg.sender_id, 10 ) || 0 ) % 8 ) + 1 );
		avatar.dataset.size = 'sm';
		avatar.setAttribute( 'aria-hidden', 'true' );
		if ( avatarSrc( msg.sender_avatar ) ) {
			const img = document.createElement( 'img' );
			img.className = 'avatar';
			img.src = avatarSrc( msg.sender_avatar );
			img.alt = '';
			img.width = 40;
			img.height = 40;
			img.loading = 'lazy';
			avatar.appendChild( img );
		} else {
			const parts = senderName.trim().split( /\s+/ );
			const initials = document.createElement( 'span' );
			initials.className = 'bn-avatar__initials';
			initials.textContent = ( ( parts[ 0 ] || '' ).charAt( 0 ) + ( parts[ 1 ] || '' ).charAt( 0 ) ).toUpperCase() || 'U';
			avatar.appendChild( initials );
		}
		wrap.appendChild( avatar );

		const log = logEl();
		if ( senderName && log && log.hasAttribute( 'data-bn-group' ) ) {
			const who = document.createElement( 'span' );
			who.className = 'bn-dm-msg__sender';
			who.textContent = senderName;
			content.appendChild( who );
		}
	}

	// Media renders BARE (outside the text bubble) — image/video/audio/file get
	// their own presentation, never the blue chat-bubble wrap. Matches
	// templates/parts/dm-message.php.
	const media = normalizeMedia( msg );
	if ( media ) {
		const wrapM = document.createElement( 'div' );
		wrapM.className = 'bn-dm-msg__media';
		wrapM.dataset.type = media.type;
		if ( 'video' === media.type && media.id && media.url ) {
			// Mirrors templates/parts/dm-message.php: a poster only when the engine
			// made one (a video URL is not an image), the play overlay either way.
			const tile = document.createElement( 'button' );
			tile.type = 'button';
			tile.className = 'bn-media-tile bn-media-tile--video' + ( media.thumbnail ? '' : ' bn-media-tile--no-poster' );
			tile.setAttribute( 'data-bn-media-id', String( media.id ) );
			tile.setAttribute( 'data-media-type', 'video' );
			tile.setAttribute( 'data-media-src', media.url );
			tile.setAttribute( 'data-bn-dm', '1' );
			tile.setAttribute( 'aria-label', t( 'playVideo', 'Play video' ) );
			if ( media.noDownload ) { tile.setAttribute( 'data-no-download', '1' ); }
			if ( media.thumbnail ) {
				const poster = document.createElement( 'img' );
				poster.className = 'bn-media-tile__img';
				poster.src = media.thumbnail;
				poster.alt = media.title || '';
				poster.loading = 'lazy';
				tile.appendChild( poster );
			}
			tile.appendChild( buildPlayOverlay() );
			const badge = buildLengthBadge( media.duration );
			if ( badge ) { tile.appendChild( badge ); }
			wrapM.appendChild( tile );
		} else if ( 'image' === media.type && media.id && ( media.thumbnail || media.url ) ) {
			// Canonical BN media tile so the shared lightbox
			// (assets/js/media/lightbox.js) opens it IN-PAGE. data-bn-dm flags it
			// as private DM media so the lightbox hides the social chrome.
			const tile = document.createElement( 'button' );
			tile.type = 'button';
			tile.className = 'bn-media-tile bn-media-tile--' + media.type;
			tile.setAttribute( 'data-bn-media-id', String( media.id ) );
			tile.setAttribute( 'data-media-type', media.type );
			tile.setAttribute( 'data-media-src', media.url || media.thumbnail );
			tile.setAttribute( 'data-bn-dm', '1' );
			if ( media.noDownload ) { tile.setAttribute( 'data-no-download', '1' ); }
			const img = document.createElement( 'img' );
			img.className = 'bn-media-tile__img';
			img.src = media.thumbnail || media.url;
			img.alt = media.title || '';
			img.loading = 'lazy';
			tile.appendChild( img );
			wrapM.appendChild( tile );
		} else if ( 'image' === media.type && ( media.thumbnail || media.url ) ) {
			// Mirrors templates/parts/dm-message.php: a legacy photo stored as a plain
			// WordPress attachment has no MediaVerse id for the lightbox, so the
			// same tile opens the full image in a new tab.
			const link = document.createElement( 'a' );
			link.className = 'bn-media-tile bn-media-tile--image';
			link.href = media.url || media.thumbnail;
			link.target = '_blank';
			link.rel = 'noopener';
			const img = document.createElement( 'img' );
			img.className = 'bn-media-tile__img';
			img.src = media.thumbnail || media.url;
			img.alt = media.title || '';
			img.loading = 'lazy';
			link.appendChild( img );
			wrapM.appendChild( link );
		} else if ( 'audio' === media.type && media.url ) {
			wrapM.appendChild( buildAudioRow( media ) );
		} else if ( media.url || 'document' === media.type ) {
			wrapM.appendChild( buildFileRow( media ) );
		}
		if ( wrapM.firstChild ) {
			content.appendChild( wrapM );
		}
	} else if ( msg.media_missing || ( parseInt( msg.media_id, 10 ) > 0 && ! msg.media_share ) ) {
		// It carried media that no longer resolves: say so, like the server bubble.
		const gone = document.createElement( 'div' );
		gone.className = 'bn-dm-bubble bn-dm-bubble--gone' + ( isMine ? ' is-mine' : '' );
		gone.textContent = t( 'attachmentGone', 'This attachment is no longer available.' );
		content.appendChild( gone );
	}

	// Text bubble — emitted only when there is actual text (a media-only message
	// is just the bare media, no empty blue bubble).
	if ( body && '' !== body.trim() ) {
		const bubble = document.createElement( 'div' );
		bubble.className = 'bn-dm-bubble' + ( isMine ? ' is-mine' : '' );
		// Plain text + <br> via DOM nodes (no innerHTML) — a sent bubble can
		// never inject markup.
		const parent = msg.parent_preview;
		if ( parent && parent.content ) {
			const quoted = document.createElement( 'div' );
			quoted.className = 'bn-dm-bubble__quoted';
			quoted.dataset.quoteId = String( parent.id || 0 );
			quoted.textContent = quoteText( messageText( parent.content ) );
			bubble.appendChild( quoted );
		}
		appendText( bubble, body );
		if ( msg.edited_at_gmt ) {
			bubble.appendChild( editedLabel() );
		}
		content.appendChild( bubble );
	}

	// Hover action bar — cloned from the server-rendered <template> so the icon,
	// label, and markup have a single source of truth and reply works on
	// client-built (sent/polled) messages. Clicks go through onThreadClick.
	const tpl = document.getElementById( 'bn-dm-msg-actions-tpl' );
	if ( tpl && 'content' in tpl ) {
		content.appendChild( tpl.content.cloneNode( true ) );
	}

	// Empty reactions container (hidden until the viewer reacts), matching the
	// server markup so applyReaction can append chips on a just-sent bubble.
	const reactions = document.createElement( 'div' );
	reactions.className = 'bn-dm-msg__reactions';
	reactions.hidden = true;
	content.appendChild( reactions );

	const meta = document.createElement( 'div' );
	meta.className = 'bn-dm-msg__meta';
	const time = document.createElement( 'time' );
	time.className = 'bn-dm-msg__time';
	const ts = parseServerDate( msg.created_at_gmt || msg.created_at );
	time.dateTime = ts.toISOString();
	time.textContent = siteClock( ts );
	meta.appendChild( time );
	content.appendChild( meta );

	wrap.appendChild( content );
	if ( isGone( msg ) ) {
		markDeleted( wrap );
	}
	return wrap;
}

/**
 * Turn a drawn message into the note a deleted one leaves, as
 * templates/parts/dm-message.php draws it: no words, media, actions or reactions.
 *
 * @param {HTMLElement} msgEl The .bn-dm-msg element.
 * @return {void}
 */
function markDeleted( msgEl ) {
	const content = msgEl.querySelector( '.bn-dm-msg__content' );
	if ( ! content || msgEl.classList.contains( 'is-deleted' ) ) {
		return;
	}
	msgEl.classList.add( 'is-deleted' );
	content.querySelectorAll( '.bn-dm-bubble, .bn-dm-msg__media, .bn-dm-msg__actions, .bn-dm-msg__reactions, .bn-dm-msg__receipt' ).forEach( ( el ) => el.remove() );
	const bubble = document.createElement( 'div' );
	bubble.className = 'bn-dm-bubble bn-dm-bubble--gone' + ( msgEl.classList.contains( 'is-mine' ) ? ' is-mine' : '' );
	bubble.textContent = t( 'msgDeleted', 'This message was deleted' );
	content.insertBefore( bubble, content.querySelector( '.bn-dm-msg__meta' ) );
}

/**
 * The note under the words of an edited message, as templates/parts/dm-message.php draws it.
 *
 * @return {HTMLElement} Label.
 */
function editedLabel() {
	const label = document.createElement( 'span' );
	label.className = 'bn-dm-msg__edited';
	label.textContent = t( 'msgEdited', 'Edited' );
	return label;
}

/**
 * A drawn message's own words: without the message it quotes and the edited note.
 *
 * @param {HTMLElement} msgEl The .bn-dm-msg element.
 * @return {string} Text.
 */
function ownText( msgEl ) {
	const bubble = msgEl.querySelector( '.bn-dm-bubble' )?.cloneNode( true );
	bubble?.querySelectorAll( '.bn-dm-bubble__quoted, .bn-dm-msg__edited' ).forEach( ( el ) => el.remove() );
	return bubble ? messageText( bubble.innerHTML ).trim() : '';
}

/**
 * A message in the open conversation was edited: its bubble and every quote of it show the new words.
 *
 * @param {number} msgId Message ID.
 * @param {string} html  New stored text.
 * @return {void}
 */
function showEdited( msgId, html ) {
	const log    = logEl();
	const text   = messageText( html );
	const bubble = log?.querySelector( '.bn-dm-msg[data-msg-id="' + msgId + '"]:not(.is-deleted) .bn-dm-bubble' );
	if ( bubble ) {
		const quoted = bubble.querySelector( '.bn-dm-bubble__quoted' );
		bubble.replaceChildren( ...( quoted ? [ quoted ] : [] ) );
		appendText( bubble, text );
		bubble.appendChild( editedLabel() );
	}
	log?.querySelectorAll( '.bn-dm-bubble__quoted[data-quote-id="' + msgId + '"]' ).forEach( ( el ) => {
		el.textContent = quoteText( text );
	} );
}

/**
 * Put text in the message field and size the field to it.
 *
 * @param {HTMLTextAreaElement} input Message field.
 * @param {string}              text  Text.
 * @return {void}
 */
function setComposerText( input, text ) {
	input.value = text;
	input.style.height = 'auto';
	input.style.height = Math.min( input.scrollHeight, 160 ) + 'px';
}

/**
 * Leave editing: the message field gets back what was being written before it.
 *
 * @param {Object} ctx Page context.
 * @return {void}
 */
function endEdit( ctx ) {
	const input   = document.getElementById( 'bn-dm-input' );
	ctx.editingId = 0;
	if ( input ) {
		setComposerText( input, ctx.draftText || '' );
		input.focus();
	}
	ctx.draftText = '';
}

/**
 * The first words of a quoted message.
 *
 * @param {string} text Message text.
 * @return {string} At most 15 words.
 */
function quoteText( text ) {
	const words = text.trim().split( /\s+/ );
	return words.slice( 0, 15 ).join( ' ' ) + ( words.length > 15 ? '…' : '' );
}

/**
 * A message in the open conversation was deleted: its bubble and every quote of it say so.
 *
 * @param {number} msgId Message ID.
 * @return {void}
 */
function showDeleted( msgId ) {
	const log = logEl();
	if ( ! log ) {
		return;
	}
	const msgEl = log.querySelector( '.bn-dm-msg[data-msg-id="' + msgId + '"]' );
	if ( msgEl ) {
		markDeleted( msgEl );
	}
	log.querySelectorAll( '.bn-dm-bubble__quoted[data-quote-id="' + msgId + '"]' ).forEach( ( el ) => {
		el.textContent = t( 'msgDeleted', 'This message was deleted' );
	} );
}

/**
 * Bring the list row of a conversation up to date after a message in it: MediaVerse's own preview text, the
 * time, and its place at the top of the recent ones.
 *
 * @param {Object} ctx    Page context (mvsRest, nonce).
 * @param {number}  convId Conversation ID.
 * @param {boolean} [isNew] False when a message was only edited or removed: the time and place stay.
 * @return {Promise<void>}
 */
async function refreshRailRow( ctx, convId, isNew = true ) {
	const row = document.querySelector( '.bn-dm-rail__item[data-conv-id="' + convId + '"]' );
	const res = row ? await restFetch( '/conversations/' + convId, { base: ctx.mvsRest, nonce: ctx.nonce, silent: true } ) : null;
	if ( ! res || ! res.ok || ! res.data ) {
		return;
	}
	row.querySelector( '.bn-dm-rail__item-preview' ).textContent = messageText( res.data.last_message_preview );
	if ( ! isNew ) {
		return;
	}
	const time = row.querySelector( '.bn-dm-rail__item-time' );
	time.dateTime    = new Date().toISOString();
	time.textContent = t( 'justNow', 'Just now' );
	row.parentElement.prepend( row );
}

/**
 * The open conversation was read: its row loses its unread mark, and the page's unread totals drop by as many.
 *
 * @param {number} convId Conversation ID.
 * @return {void}
 */
function clearRailUnread( convId ) {
	const row  = document.querySelector( '.bn-dm-rail__item.is-unread[data-conv-id="' + convId + '"]' );
	const read = row ? parseInt( row.dataset.unread, 10 ) || 0 : 0;
	if ( ! read ) {
		return;
	}
	row.classList.remove( 'is-unread' );
	row.querySelector( '.bn-dm-rail__item-meta .bn-badge' )?.remove();
	document.querySelectorAll( '[data-bn-dm-unread]' ).forEach( ( badge ) => {
		const left = ( parseInt( badge.dataset.bnDmUnread, 10 ) || 0 ) - read;
		if ( left <= 0 ) {
			badge.remove();
			return;
		}
		badge.dataset.bnDmUnread = String( left );
		badge.textContent = String( Math.min( left, 99 ) );
		if ( badge.hasAttribute( 'aria-label' ) ) {
			badge.setAttribute( 'aria-label', t( 'unreadCount', '%d unread' ).replace( '%d', String( left ) ) );
		}
	} );
}

/**
 * Tell the Messages badges (assets/js/shell/mediaverse-chat.js) the member's unread count, and any chat
 * panel a site keeps on this page to re-count (mvs:unread-refresh).
 *
 * @param {Object} ctx Page context (mvsRest, nonce).
 * @return {Promise<void>}
 */
async function announceUnread( ctx ) {
	const count = await restFetch( '/me/messages/unread-count', { base: ctx.mvsRest, nonce: ctx.nonce, silent: true } );
	if ( count.ok && count.data ) {
		document.dispatchEvent( new CustomEvent( 'mvs:unread-changed', {
			detail: { unread: parseInt( count.data.unread, 10 ) || 0, requests: parseInt( count.data.requests, 10 ) || 0 },
		} ) );
	}
	document.dispatchEvent( new CustomEvent( 'mvs:unread-refresh' ) );
}

/**
 * Mark the open conversation read, and take it off every unread count on the page.
 *
 * @param {Object} ctx Page context (activeConvId, mvsRest, nonce).
 * @return {Promise<void>}
 */
async function markThreadRead( ctx ) {
	const convId = parseInt( ctx.activeConvId, 10 ) || 0;
	if ( ! convId ) {
		return;
	}
	const read = await restFetch( '/conversations/' + convId + '/read', {
		base: ctx.mvsRest,
		nonce: ctx.nonce,
		method: 'POST',
		toastOnError: false,
	} );
	if ( read.ok ) {
		clearRailUnread( convId );
		await announceUnread( ctx );
	}
}

/**
 * Append a message node (skipping duplicates), keeping the reader's place.
 *
 * Auto-scroll to the bottom only when forced (the reader's own send) or when
 * they were already at the bottom before the append. A polled incoming message
 * must never yank a reader who has scrolled up to reread history back down —
 * the same "only if at bottom" rule the typing pip uses (< 80px threshold).
 *
 * @param {Object}  msg    Message row.
 * @param {number}  viewer Viewing user ID.
 * @param {boolean} [force] Force scroll to bottom (use for the reader's own send).
 * @return {void}
 */
function appendMessage( msg, viewer, force ) {
	const log = logEl();
	if ( ! log ) {
		return;
	}
	const existing = log.querySelector( '.bn-dm-msg[data-msg-id="' + ( msg.id || 0 ) + '"]' );

	// The poll serves an unsent message again for a short window, blanked: the
	// drawn one becomes the note, and one this page never drew is not added.
	if ( isGone( msg ) ) {
		if ( existing ) {
			showDeleted( msg.id );
		}
		return;
	}

	if ( existing ) {
		if ( msg.edited_at_gmt ) { // edited within the seconds the poll sends again
			showEdited( msg.id, msg.content );
		}
		return; // already rendered (e.g. our own send echoed back by the poll)
	}
	// The "no messages yet" placeholder is SERVER-rendered, by a plain PHP
	// `if ( empty( $messages_iter ) )` in parts/dm-thread-messages.php with no
	// binding on it. So the first message of a thread appended here left the
	// member reading "No messages yet. Say hello to start the conversation."
	// directly above the message they had just sent, until they reloaded.
	//
	// Dropped rather than hidden: the thread cannot become empty again from here.
	const emptyState = log.querySelector( '.bn-dm-pane__empty-state' )
		|| ( log.parentElement && log.parentElement.querySelector( '.bn-dm-pane__empty-state' ) );
	if ( emptyState ) {
		emptyState.remove();
	}

	const atBottom = ( log.scrollHeight - log.scrollTop - log.clientHeight ) < 80;
	log.appendChild( dayMessageNode( msg, viewer ) );
	syncDayLines( log );
	if ( force || atBottom ) {
		log.scrollTop = log.scrollHeight;
	}
}

/**
 * Put the Read mark under the newest own message the other member has read, or take it away.
 *
 * The server leaves the read time out across a block and for a member who hides their online status.
 *
 * @param {HTMLElement} threadEl    Open one-to-one thread; any other has no template to copy from.
 * @param {Object}      onlineUsers The poll's other members, by id.
 * @return {void}
 */
function showRead( threadEl, onlineUsers ) {
	const tpl = threadEl?.querySelector( '[data-bn-read-tpl]' );
	if ( ! tpl ) {
		return;
	}
	const other  = Object.values( onlineUsers || {} )[ 0 ];
	const readAt = Date.parse( other?.last_read_at_gmt || '' ) || 0;
	const target = [ ...threadEl.querySelectorAll( '.bn-dm-msg.is-mine:not(.is-deleted)' ) ]
		.filter( ( el ) => Date.parse( el.querySelector( '.bn-dm-msg__time' )?.dateTime ) <= readAt ).pop();
	const mark   = threadEl.querySelector( '.bn-dm-msg__receipt' );
	if ( mark && target?.contains( mark ) ) {
		return;
	}
	const log      = logEl();
	const atBottom = log && ( log.scrollHeight - log.scrollTop - log.clientHeight ) < 80;
	mark?.remove();
	target?.querySelector( '.bn-dm-msg__content' ).appendChild( tpl.content.cloneNode( true ) );
	if ( atBottom ) {
		log.scrollTop = log.scrollHeight;
	}
}

/**
 * Whether a message row was deleted or unsent by its sender: only a note is left to draw.
 *
 * @param {Object} msg Message row.
 * @return {boolean} True when nobody may read it any more.
 */
function isGone( msg ) {
	return !! msg && [ msg.is_deleted, msg.deleted_for_all ].some( ( flag ) => true === flag || 1 === parseInt( flag, 10 ) );
}

/**
 * Close every open reaction picker in the thread.
 *
 * @return {void}
 */
function closeReactPops() {
	document.querySelectorAll( '.bn-dm-msg__react-wrap.is-open, .bn-dm-msg__react-wrap.is-down' ).forEach( ( w ) => w.classList.remove( 'is-open', 'is-down' ) );
}

/**
 * Hide the composer emoji picker and detach its outside-click / Esc listeners.
 *
 * @param {HTMLElement} pop The .bn-dm-emoji-pop element.
 * @return {void}
 */
function closeEmojiPop( pop ) {
	if ( ! pop || pop.hidden ) {
		return;
	}
	pop.hidden = true;
	if ( pop._bnDismiss ) {
		document.removeEventListener( 'mousedown', pop._bnDismiss, true );
		document.removeEventListener( 'keydown', pop._bnDismiss, true );
		pop._bnDismiss = null;
	}
}

/**
 * Read/round a reaction chip's count.
 *
 * @param {HTMLElement} chip Chip element.
 * @return {number} Count.
 */
function chipCount( chip ) {
	const el = chip.querySelector( '.bn-dm-msg__reaction-count' );
	return el ? parseInt( el.textContent, 10 ) || 0 : 0;
}

/**
 * Apply a reaction to a message: optimistic chip update + mvs/v1 call.
 *
 * MVS stores one reaction per user, so picking a new slug replaces the old one
 * in a single POST; picking the same slug again removes it (DELETE).
 *
 * @param {Object}      ctx   Interactivity context.
 * @param {HTMLElement} msgEl The .bn-dm-msg element.
 * @param {string}      slug  Reaction slug.
 * @return {void}
 */
function applyReaction( ctx, msgEl, slug ) {
	if ( ! msgEl || ! slug ) {
		return;
	}
	const msgId = parseInt( msgEl.dataset.msgId, 10 ) || 0;
	const box   = msgEl.querySelector( '.bn-dm-msg__reactions' );
	if ( ! msgId || ! box ) {
		return;
	}

	const chipOf  = ( s ) => box.querySelector( '.bn-dm-msg__reaction[data-slug="' + CSS.escape( s ) + '"]' );
	const mineNow = box.querySelector( '.bn-dm-msg__reaction.is-mine' );
	const mySlug  = mineNow ? mineNow.dataset.slug : null;

	const removeChip = ( chip ) => {
		const n = chipCount( chip ) - 1;
		if ( n <= 0 ) {
			chip.remove();
		} else {
			chip.querySelector( '.bn-dm-msg__reaction-count' ).textContent = String( n );
			chip.classList.remove( 'is-mine' );
			chip.setAttribute( 'aria-pressed', 'false' );
		}
	};

	if ( mySlug === slug ) {
		// Toggle my reaction off.
		removeChip( mineNow );
		restFetch( '/messages/' + msgId + '/reactions?emoji=' + encodeURIComponent( slug ), {
			base: ctx.mvsRest,
			nonce: ctx.nonce,
			method: 'DELETE',
			toastOnError: false,
		} ).then( reactionSaved );
	} else {
		// Drop my previous reaction (if any), then add/boost the new one.
		if ( mineNow ) {
			removeChip( mineNow );
		}
		let chip = chipOf( slug );
		if ( chip ) {
			chip.querySelector( '.bn-dm-msg__reaction-count' ).textContent = String( chipCount( chip ) + 1 );
			chip.classList.add( 'is-mine' );
			chip.setAttribute( 'aria-pressed', 'true' );
		} else {
			chip = buildReactionChip( slug, 1, true );
			if ( chip ) {
				box.appendChild( chip );
			}
		}
		restFetch( '/messages/' + msgId + '/reactions', {
			base: ctx.mvsRest,
			nonce: ctx.nonce,
			method: 'POST',
			body: { emoji: slug },
			toastOnError: false,
		} ).then( reactionSaved );
	}

	box.hidden = ! box.querySelector( '.bn-dm-msg__reaction' );
}

/**
 * The chips are painted before the server answers. On a refusal say so; the next
 * poll's reaction_updates puts the chip back to what the server holds.
 *
 * @param {Object} res restFetch result.
 */
function reactionSaved( res ) {
	if ( ! res.ok ) {
		toastRestError( res, t( 'reactionFailed', 'Could not save your reaction. Try again.' ) );
	}
}

/**
 * Build a reaction chip, the same as templates/parts/dm-message.php draws it.
 *
 * @param {string}      slug   Reaction slug.
 * @param {number}      count  Chip count (default 1).
 * @param {boolean}     isMine Whether the viewer is among the reactors.
 * @return {HTMLElement} The chip.
 */
function buildReactionChip( slug, count, isMine ) {
	const n   = count > 0 ? count : 1;
	const known = REACTIONS[ slug ];
	// An emoji that has no reaction here is its own picture and name; a removed custom one gets a plain word.
	const label = known ? known.label : ( /^[a-z0-9_-]+$/.test( slug ) ? t( 'reaction', 'Reaction' ) : slug );
	const btn = document.createElement( 'button' );
	btn.type = 'button';
	btn.className = 'bn-dm-msg__reaction' + ( isMine ? ' is-mine' : '' );
	btn.dataset.bnAction = 'react-toggle';
	btn.dataset.slug = slug;
	btn.setAttribute( 'aria-pressed', isMine ? 'true' : 'false' );
	btn.setAttribute( 'aria-label', label + ' (' + n + ')' );
	if ( known && known.url ) {
		const img = document.createElement( 'img' );
		img.src = known.url;
		img.className = 'bn-emoji';
		img.alt = '';
		img.width = 20;
		img.height = 20;
		btn.appendChild( img );
	} else {
		btn.appendChild( document.createTextNode( label ) );
	}
	const countEl = document.createElement( 'span' );
	countEl.className = 'bn-dm-msg__reaction-count';
	countEl.textContent = String( n );
	btn.appendChild( countEl );
	return btn;
}

/**
 * Rebuild a message's reaction chips from server data.
 *
 * Used when the OTHER participant reacts to an already-delivered message: the
 * poll's reaction_updates carries the fresh reaction set for that message (a
 * reaction never moves created_at, so it does not arrive as a new message).
 * Without this the chip only appeared after a full reload (card 10122929662).
 *
 * The viewer's OWN in-flight optimistic changes are not clobbered: this runs on
 * the poll, and applyReaction already reconciled the local chip before its REST
 * call. The server set is authoritative for everyone else's reactions.
 *
 * @param {HTMLElement} msgEl     The .bn-dm-msg element.
 * @param {Array}       reactions Server reactions: {emoji, count, user_ids}.
 * @param {number}      myUserId  Current viewer id, to flag "mine".
 * @return {void}
 */
function renderReactions( msgEl, reactions, myUserId ) {
	const box = msgEl ? msgEl.querySelector( '.bn-dm-msg__reactions' ) : null;
	if ( ! box ) {
		return;
	}

	box.textContent = '';

	( reactions || [] ).forEach( ( r ) => {
		const slug = r.emoji || r.slug;
		if ( ! slug ) {
			return;
		}
		const ids    = Array.isArray( r.user_ids ) ? r.user_ids.map( ( x ) => parseInt( x, 10 ) ) : [];
		const isMine = myUserId ? ids.indexOf( parseInt( myUserId, 10 ) ) !== -1 : false;
		const chip   = buildReactionChip( slug, parseInt( r.count, 10 ) || 1, isMine );
		if ( chip ) {
			box.appendChild( chip );
		}
	} );

	box.hidden = ! box.querySelector( '.bn-dm-msg__reaction' );
}

const messagesStore = store( 'buddynext/messages', {
	state: {
		// ── Compose modal (DM ↔ group) ────────────────────────────────────────
		get composeIsGroup() { return getContext().composeMode === 'group'; },
		get attachmentPercentText() { return ( getContext().attachmentPercent || 0 ) + '%'; },
		get composeIsDm() { return getContext().composeMode !== 'group'; },
		get composeTitle() {
			return getContext().composeMode === 'group'
				? t( 'composeNewGroup', 'New group' )
				: t( 'composeNewMessage', 'New message' );
		},
		get groupHasNoMembers() { return ( getContext().groupMembers || [] ).length === 0; },
		get createGroupDisabled() {
			const ctx = getContext();
			return !! ctx.groupBusy || ( ctx.groupMembers || [] ).length < 1;
		},
		// Live group thread-header values (kept in sync by the members panel).
		get headerGroupName() { return getContext().activeGroupName || ''; },
		get headerGroupStatus() {
			const n = parseInt( getContext().memberCount, 10 ) || 0;
			return n === 1
				? t( 'memberCountSingular', '1 member' )
				: fmt( t( 'memberCountPlural', '%d members' ), n );
		},
	},
	actions: {
		// ── Composer ──────────────────────────────────────────────────────────
		onMessageInput( event ) {
			const el = event.target;
			el.style.height = 'auto';
			el.style.height = Math.min( el.scrollHeight, 160 ) + 'px';
			// Only ping while there is actual content. Clearing the textarea
			// (or a send that empties it) must NOT renew the server's typing
			// TTL, or the recipient's "typing…" pip lingers for ~5s after the
			// member stops. Match the Messenger/LinkedIn instant-clear feel.
			if ( '' !== el.value.trim() ) {
				actions.signalTyping();
			}
		},
		// Tell the engine this user is typing, throttled. The other side's poll
		// reads it back (data.typing) and shows the indicator. Fire-and-forget —
		// a dropped ping just means the pip blinks off until the next keystroke.
		signalTyping() {
			const ctx    = getContext();
			const convId = parseInt( ctx.activeConvId, 10 ) || 0;
			if ( ! convId ) {
				return;
			}
			const now = Date.now();
			if ( now - lastTypingPing < 3000 ) {
				return;
			}
			lastTypingPing = now;
			restFetch( '/conversations/' + convId + '/typing', {
				base: ctx.mvsRest,
				nonce: ctx.nonce,
				method: 'POST',
				toastOnError: false,
			} );
		},
		onInputKeydown: withSyncEvent( function ( event ) {
			if ( 'Escape' === event.key && getContext().editingId ) {
				actions.cancelEdit();
				return;
			}
			// Enter sends; Shift+Enter inserts a newline.
			if ( 'Enter' === event.key && ! event.shiftKey ) {
				event.preventDefault();
				actions.sendMessage( event );
			}
		} ),
		sendMessage: withSyncEvent( function* ( event ) {
			if ( event && event.preventDefault ) {
				event.preventDefault();
			}
			const ctx     = getContext();
			let convId    = parseInt( ctx.activeConvId, 10 ) || 0;
			const input   = document.getElementById( 'bn-dm-input' );
			const text    = input ? input.value.trim() : '';
			const mediaId = parseInt( ctx.attachmentId, 10 ) || 0;
			if ( ctx.editingId ) {
				yield actions.saveEdit( text );
				return;
			}
			// A message needs either text or an attachment.
			if ( '' === text && ! mediaId ) {
				return;
			}

			// Compose-pending: no thread exists yet (a "Message" deep-link or the
			// New-message picker). Create it on THIS first send, so merely opening a
			// composer never left an empty ghost thread in the recipient's inbox.
			// MVS find_or_create reuses the pair's existing thread if there is one.
			const wasPending = ! convId;
			if ( ! convId ) {
				const pendingId = parseInt( ctx.pendingRecipientId, 10 ) || 0;
				if ( ! pendingId ) {
					return;
				}
				const created = yield restFetch( '/conversations', {
					base: ctx.mvsRest,
					nonce: ctx.nonce,
					method: 'POST',
					body: { recipient_id: pendingId },
					toastOnError: false,
				} );
				convId = created.ok
					? ( parseInt( created.data && created.data.conversation && created.data.conversation.id, 10 ) || 0 )
					: 0;
				if ( ! convId ) {
					// Reason-aware deny notice, mirroring the send path's mapping.
					const dReason = ( created.data && created.data.error ) || '';
					let dMsg;
					switch ( dReason ) {
						case 'blocked':
							dMsg = t( 'sendDeniedBlocked', 'You can no longer message this person.' );
							break;
						case 'dms_disabled':
							dMsg = t( 'sendDeniedDmsDisabled', 'This person isn’t accepting messages right now.' );
							break;
						case 'mutual_follow_required':
							dMsg = t( 'sendDeniedMutualFollow', 'This person only accepts messages from people they follow back.' );
							break;
						case 'rate_limited':
							dMsg = t( 'sendDeniedRateLimited', 'You’re sending messages too quickly: please wait a moment.' );
							break;
						default:
							dMsg = restError( created, t( 'sendFailed', 'Could not send. Try again.' ) );
							break;
					}
					bnToast( dMsg, { tone: 'danger' } );
					return;
				}
				ctx.activeConvId       = convId;
				ctx.pendingRecipientId = 0;
			}

			const payload = { content: typedHtml( text ) };
			if ( ctx.replyToId ) {
				payload.parent_id = parseInt( ctx.replyToId, 10 );
			}
			if ( mediaId ) {
				payload.media_id = mediaId;
			}

			// Snapshot everything so a failed send can be fully restored — never
			// silently eat a member's text or attachment on a flaky connection.
			const snapshot = {
				text: text,
				replyToId: ctx.replyToId,
				replyToText: ctx.replyToText,
				attachmentId: ctx.attachmentId,
				attachmentName: ctx.attachmentName,
				attachmentPreview: ctx.attachmentPreview,
			};
			// Taken before the composer clears: the bubble shows the length the moment it appears.
			const sentDuration = parseInt( ctx.attachmentDuration, 10 ) || 0;
			const pendingMedia = mediaId
				? { type: 'image', thumbnail: ctx.attachmentPreview || '', url: '', title: ctx.attachmentName || '' }
				: null;

			// Optimistically clear the composer for a snappy feel.
			if ( input ) {
				input.value = '';
				input.style.height = 'auto';
			}
			actions.clearReply();
			actions.clearAttachment();

			let ok = false;
			const res = yield restFetch( '/conversations/' + convId + '/messages', {
				base: ctx.mvsRest,
				nonce: ctx.nonce,
				method: 'POST',
				body: payload,
				toastOnError: false,
			} );
			if ( res.ok ) {
				ok = true;
				const msg = res.data || {};
				if ( pendingMedia && ! msg.media && ! msg.media_share ) {
					msg.media = pendingMedia;
				}
				// MediaVerse's reply carries no length; fill it from the file when the answer has none.
				const sentMedia = msg.media_share || msg.media;
				if ( sentDuration && sentMedia && ! parseInt( sentMedia.duration, 10 ) ) {
					sentMedia.duration = sentDuration;
				}
				// Force scroll: the reader just sent this, so jump them to it.
					appendMessage( msg, ctx.userId, true );
					refreshRailRow( ctx, convId );
				// First message of a brand-new conversation: reload into the
				// fully-initialised thread (polling, read receipts, rail entry) —
				// the compose-only pane was never wired for live updates.
				if ( wasPending ) {
					const cbase = ctx.messagesUrl || '/messages/';
					window.location.href = cbase + ( cbase.indexOf( '?' ) === -1 ? '?' : '&' ) + 'conversation=' + convId;
					return;
				}
			}

			// The dedupe guard: the first copy went through, so this is not a failed
			// send. Restoring the text would invite a third copy.
			if ( ! ok && 'duplicate_message' === ( res.data && res.data.error ) ) {
				bnToast( t( 'sendAlreadySent', 'Already sent.' ), { tone: 'info' } );
				if ( threadPollFn ) { threadPollFn(); }
				return;
			}

			if ( ! ok ) {
				// Restore the composer so the member can retry — no data loss.
				if ( input ) {
					setComposerText( input, snapshot.text );
					input.focus();
				}
				ctx.replyToId         = snapshot.replyToId;
				ctx.replyToText       = snapshot.replyToText;
				ctx.attachmentId      = snapshot.attachmentId;
				ctx.attachmentName    = snapshot.attachmentName;
				ctx.attachmentPreview = snapshot.attachmentPreview;
				ctx.attachmentVisible = !! ( parseInt( snapshot.attachmentId, 10 ) || 0 );

				// Surface a reason-aware notice so a denied send is never silent —
				// the recipient may have blocked the sender or hit a limit after the
				// thread opened. Reasons mirror the mvs/v1 send endpoint error codes.
				const reason = ( res.data && res.data.error ) || '';
				let denyMsg;
				switch ( reason ) {
					case 'blocked':
						denyMsg = t( 'sendDeniedBlocked', 'You can no longer message this person.' );
						break;
					case 'dms_disabled':
						denyMsg = t( 'sendDeniedDmsDisabled', 'This person isn’t accepting messages right now.' );
						break;
					case 'mutual_follow_required':
						denyMsg = t( 'sendDeniedMutualFollow', 'This person only accepts messages from people they follow back.' );
						break;
					case 'rate_limited':
						denyMsg = t( 'sendDeniedRateLimited', 'You’re sending messages too quickly: please wait a moment.' );
						break;
					case 'content_too_long':
						denyMsg = t( 'sendDeniedTooLong', 'That message is too long to send.' );
						break;
					case 'not_participant':
						denyMsg = t( 'sendDeniedNotParticipant', 'You can no longer post to this conversation.' );
						break;
					default:
						denyMsg = restError( res, t( 'sendDeniedGeneric', 'Your message couldn’t be sent. Try again.' ) );
						break;
				}
				if ( ! res.suspended ) {
					bnToast( denyMsg, { tone: 'danger' } );
				}
			}
		} ),

		// ── Message action bar (delegated) ──────────────────────────────────────
		// One click handler on the server-rendered log covers both server- and
		// client-rendered messages, since the Interactivity API does not hydrate
		// nodes appended at runtime. Buttons carry a data-bn-action verb.
		onThreadClick( event ) {
			const trigger = event.target.closest( '[data-bn-action]' );
			if ( ! trigger ) {
				closeReactPops(); // Click elsewhere in the log dismisses any open picker.
				// Touch: a tap on a message's own text or time row reveals its actions
				// (CSS keeps them collapsed under hover:none). Links, media and players
				// keep their own behaviour; one message is open at a time.
				// Only the bubble or time row counts as the message; blank space beside it is empty thread and closes the open bar.
				const tapped = event.target.closest( '.bn-dm-bubble, .bn-dm-msg__meta' ) ? event.target.closest( '.bn-dm-msg' ) : null;
				const open   = document.querySelector( '.bn-dm-msg.is-actions-open' );
				if ( open && open !== tapped ) {
					open.classList.remove( 'is-actions-open' );
				}
				if ( tapped && ! event.target.closest( 'a, button, audio, video, input, .bn-dm-msg__media, .bn-dm-msg__actions' ) ) {
					// Opening the bar on the last message grows the log below the fold; bring it into view.
					if ( tapped.classList.toggle( 'is-actions-open' ) ) {
						tapped.querySelector( '.bn-dm-msg__actions' )?.scrollIntoView( { block: 'nearest' } );
					}
				}
				return;
			}
			const action = trigger.dataset.bnAction;
			const msgEl  = trigger.closest( '.bn-dm-msg' );

			// Touch: a finished action folds the bar back; opening the picker keeps it.
			if ( msgEl && 'react' !== action ) {
				msgEl.classList.remove( 'is-actions-open' );
			}

			if ( 'reply' === action ) {
				actions.setReply( trigger );
			} else if ( 'react' === action ) {
				const wrap = trigger.closest( '.bn-dm-msg__react-wrap' );
				const open = wrap && wrap.classList.contains( 'is-open' );
				closeReactPops();
				if ( wrap && ! open ) {
					wrap.classList.add( 'is-open' );
					// Flip the picker below the trigger when there is not enough
					// room above it inside the scrolling log (topmost messages),
					// so it never clips at the top of the thread pane.
					const pop = wrap.querySelector( '.bn-dm-msg__react-pop' );
					const log = logEl();
					if ( pop && log ) {
						const need = pop.offsetHeight + 8;
						const room = trigger.getBoundingClientRect().top - log.getBoundingClientRect().top;
						wrap.classList.toggle( 'is-down', room < need );

						// Horizontal clamp. The CSS anchors the picker to the sender's
						// edge (leftward for sent bubbles, rightward for received) and
						// caps its width so extra reactions wrap. But a bubble near the
						// far edge can still push the picker past the log, whose
						// overflow clips it — so nudge it back inside if either edge
						// spills. Guarantees every reaction stays visible + tappable
						// regardless of bubble position or how many reactions exist.
						pop.style.transform = '';
						const logRect = log.getBoundingClientRect();
						const popRect = pop.getBoundingClientRect();
						let shift = 0;
						if ( popRect.left < logRect.left + 4 ) {
							shift = ( logRect.left + 4 ) - popRect.left;
						} else if ( popRect.right > logRect.right - 4 ) {
							shift = ( logRect.right - 4 ) - popRect.right;
						}
						if ( shift ) {
							pop.style.transform = 'translateX(' + Math.round( shift ) + 'px)';
						}
					}
				}
			} else if ( 'react-pick' === action ) {
				applyReaction( getContext(), msgEl, trigger.dataset.slug || '' );
				closeReactPops();
			} else if ( 'react-toggle' === action ) {
				applyReaction( getContext(), msgEl, trigger.dataset.slug || '' );
			} else if ( 'report' === action ) {
				closeReactPops();
				actions.reportMessage( msgEl );
			} else if ( 'delete' === action ) {
				closeReactPops();
				actions.deleteMessage( msgEl );
			} else if ( 'remove' === action ) {
				closeReactPops();
				actions.removeMessage( msgEl );
			} else if ( 'edit' === action ) {
				closeReactPops();
				actions.startEdit( msgEl );
			}
		},

		// ── Report a message ──────────────────────────────────────────────────
		// The moderation queue already handles object_type=message server-side
		// (ModerationController → bn_reports); this is the missing member-facing
		// surface to CREATE such a report. Posts to the BuddyNext /reports
		// endpoint (default base + global nonce — not the mvs messaging base).
		async reportMessage( msgEl ) {
			const msgId = msgEl ? ( parseInt( msgEl.dataset.msgId, 10 ) || 0 ) : 0;
			if ( ! msgId ) {
				return;
			}
			const result = await bnReportDialog( { title: t( 'reportMessageTitle', 'Report this message' ) } );
			if ( result === null ) {
				return; // Cancelled.
			}
			try {
				const res = await restFetch( '/reports', {
					method:       'POST',
					toastOnError: false,
					body:         {
						object_type: 'message',
						object_id:   msgId,
						reason:      result.reason,
						notes:       result.notes,
					},
				} );
				if ( res.ok || res.status === 201 ) {
					bnToast( t( 'reportMessageSuccess', 'Message reported. Our moderators will review it.' ), { tone: 'success' } );
				} else if ( 409 === res.status ) {
					// Already reported: the report is on file, as on every other report surface.
					bnToast( restError( res ), { tone: 'info' } );
				} else {
					toastRestError( res, t( 'reportMessageFailed', 'Could not report this message. Try again.' ) );
				}
			} catch ( _e ) {
				bnToast( t( 'reportMessageFailed', 'Could not report this message. Try again.' ), { tone: 'danger' } );
			}
		},

		// ── Delete a message for everyone ─────────────────────────────────────
		// Sender-only in the WPMediaVerse engine (mvsRest base); leaves the "message was deleted" note.
		async deleteMessage( msgEl ) {
			const ctx   = getContext();
			const msgId = msgEl ? ( parseInt( msgEl.dataset.msgId, 10 ) || 0 ) : 0;
			if ( ! msgId ) {
				return;
			}
			const ok = await bnConfirm( {
				title:        t( 'deleteMsgTitle', 'Delete this message?' ),
				body:         t( 'deleteMsgBody', 'This removes the message for everyone and leaves a "message deleted" note. This cannot be undone.' ),
				confirmLabel: t( 'deleteMsgConfirm', 'Delete' ),
				tone:         'danger',
			} );
			if ( ! ok ) {
				return;
			}
			try {
				const res = await restFetch( '/messages/' + msgId, {
					base:         ctx.mvsRest,
					nonce:        ctx.nonce,
					method:       'DELETE',
					toastOnError: false,
				} );
				if ( res.ok ) {
					// Tombstone the bubble in place; a later poll/load shows the
					// server-rendered deleted state consistently for both sides.
					showDeleted( msgId );
				} else if ( res.status === 403 ) {
					bnToast( t( 'deleteMsgNotSender', 'You can only delete your own messages.' ), { tone: 'danger' } );
				} else {
					toastRestError( res, t( 'deleteMsgFailed', 'Could not delete the message. Try again.' ) );
				}
			} catch ( _e ) {
				bnToast( t( 'deleteMsgFailed', 'Could not delete the message. Try again.' ), { tone: 'danger' } );
			}
		},

		// ── Edit a message ────────────────────────────────────────────────────
		// The words go into the composer and Send saves them; MediaVerse decides who, how long and what.
		startEdit( msgEl ) {
			const ctx   = getContext();
			const input = document.getElementById( 'bn-dm-input' );
			if ( ! msgEl || ! input ) {
				return;
			}
			actions.clearReply();
			// Not a half-written message: it comes back when the edit ends.
			if ( ! ctx.editingId ) {
				ctx.draftText = input.value;
			}
			ctx.editingId = parseInt( msgEl.dataset.msgId, 10 ) || 0;
			setComposerText( input, ownText( msgEl ) );
			input.focus();
		},
		cancelEdit() {
			endEdit( getContext() );
		},
		async saveEdit( text ) {
			const ctx   = getContext();
			const msgId = ctx.editingId;
			if ( '' === text || ctx.savingEdit ) {
				return;
			}
			ctx.savingEdit = true;
			const res = await restFetch( '/messages/' + msgId, {
				base:         ctx.mvsRest,
				nonce:        ctx.nonce,
				method:       'PATCH',
				body:         { content: typedHtml( text ) },
				toastOnError: false,
			} );
			ctx.savingEdit = false;
			if ( ! res.ok ) {
				bnToast( restError( res, t( 'editMsgFailed', 'Could not save the edit. Try again.' ) ), { tone: 'danger' } );
				// Too late, or gone: no longer offered. Anything else keeps the words for another try.
				if ( 410 === res.status || 404 === res.status ) {
					logEl()?.querySelector( '.bn-dm-msg[data-msg-id="' + msgId + '"]' )?.classList.remove( 'is-editable' );
				}
				return;
			}
			if ( res.data?.edited_at_gmt ) {
				showEdited( msgId, res.data.content );
			}
			endEdit( ctx );
			await refreshRailRow( ctx, parseInt( ctx.activeConvId, 10 ) || 0, false );
		},

		// ── Remove a message for yourself ─────────────────────────────────────
		async removeMessage( msgEl ) {
			const ctx   = getContext();
			const msgId = msgEl ? ( parseInt( msgEl.dataset.msgId, 10 ) || 0 ) : 0;
			const ok    = msgId && await bnConfirm( {
				title:        t( 'removeMsgTitle', 'Remove this message for you?' ),
				body:         t( 'removeMsgBody', 'It disappears from your view only. Everyone else in the conversation still sees it. This cannot be undone.' ),
				confirmLabel: t( 'removeMsgConfirm', 'Remove' ),
				tone:         'danger',
			} );
			if ( ! ok ) {
				return;
			}
			const res = await restFetch( '/messages/' + msgId + '?for=me', {
				base:         ctx.mvsRest,
				nonce:        ctx.nonce,
				method:       'DELETE',
				toastOnError: false,
			} );
			if ( ! res.ok ) {
				bnToast( restError( res, t( 'removeMsgFailed', 'Could not remove the message. Try again.' ) ), { tone: 'danger' } );
				return;
			}
			const log = logEl();
			msgEl.remove();
			log?.querySelectorAll( '.bn-dm-bubble__quoted[data-quote-id="' + msgId + '"]' ).forEach( ( el ) => el.remove() );
			if ( log ) {
				syncDayLines( log );
			}
			await refreshRailRow( ctx, parseInt( ctx.activeConvId, 10 ) || 0, false );
		},

		// ── Reply ─────────────────────────────────────────────────────────────
		setReply( trigger ) {
			const ctx = getContext();
			const msg = trigger.closest( '.bn-dm-msg' );
			if ( ! msg ) {
				return;
			}
			ctx.replyToId   = parseInt( msg.dataset.msgId, 10 ) || 0;
			ctx.replyToText = ownText( msg ).replace( /\s+/g, ' ' ).slice( 0, 120 );
			if ( ctx.editingId ) {
				actions.cancelEdit();
			}
			const input = document.getElementById( 'bn-dm-input' );
			if ( input ) {
				input.focus();
			}
		},
		clearReply() {
			const ctx = getContext();
			ctx.replyToId = 0;
			ctx.replyToText = '';
		},

		// Reactions are handled by applyReaction() via the delegated onThreadClick
		// (data-bn-action react / react-pick / react-toggle).

		// ── Delete conversation ──────────────────────────────────────────────────
		openDeleteConfirm() {
			const ctx = getContext();
			// The info panel hands off to the confirm: both are top-layer modals, so
			// leaving the panel open would cover the confirm and swallow its clicks.
			ctx.infoPanelOpen = false;
			ctx.confirmOpen   = true;
		},
		closeDeleteConfirm() {
			getContext().confirmOpen = false;
		},

		// ── Conversation info panel (1:1) ─────────────────────────────────────────
		openInfoPanel() {
			const ctx = getContext();
			ctx.infoPanelOpen = true;
			// Fill the shared-photos grid from the images already loaded in the thread.
			collectSharedMedia();
		},
		closeInfoPanel() {
			getContext().infoPanelOpen = false;
		},
		async blockRecipient() {
			const ctx = getContext();
			const uid = parseInt( ctx.recipientId, 10 ) || 0;
			if ( ctx.infoBusy || ! uid ) {
				return;
			}
			const name = ctx.recipientName || t( 'thisMember', 'this member' );
			const ok = await bnBlockConfirm( name );
			if ( ! ok ) {
				return;
			}
			ctx.infoBusy = true;
			try {
				const res = await restFetch( '/users/' + uid + '/block', { method: 'POST', toastOnError: false } );
				if ( res.ok || res.status === 201 ) {
					bnToast( fmt( t( 'blockSuccess', '%s blocked' ), name ), { tone: 'success' } );
					ctx.infoPanelOpen = false;
					// Reload the thread: the server draws it read-only with an Unblock option.
					window.location.reload();
				} else {
					toastRestError( res, fmt( t( 'blockFailed', 'Could not block. Try again.' ), name ) );
				}
			} catch ( _e ) {
				bnToast( fmt( t( 'blockFailed', 'Could not block. Try again.' ), name ), { tone: 'danger' } );
			} finally {
				ctx.infoBusy = false;
			}
		},
		async unblockRecipient() {
			const ctx = getContext();
			const uid = parseInt( ctx.recipientId, 10 ) || 0;
			if ( ctx.infoBusy || ! uid ) {
				return;
			}
			const name = ctx.recipientName || t( 'thisMember', 'this member' );
			ctx.infoBusy = true;
			try {
				const res = await restFetch( '/users/' + uid + '/block', { method: 'DELETE', toastOnError: false } );
				if ( res.ok ) {
					bnToast( fmt( t( 'unblockSuccess', '%s unblocked' ), name ), { tone: 'success' } );
					// Reload the thread so the composer comes back.
					window.location.reload();
					return;
				}
				toastRestError( res, fmt( t( 'unblockFailed', 'Could not unblock %s. Try again.' ), name ) );
			} catch ( _e ) {
				bnToast( fmt( t( 'unblockFailed', 'Could not unblock %s. Try again.' ), name ), { tone: 'danger' } );
			} finally {
				ctx.infoBusy = false;
			}
		},
		async reportRecipient() {
			const ctx = getContext();
			const uid = parseInt( ctx.recipientId, 10 ) || 0;
			if ( ctx.infoBusy || ! uid ) {
				return;
			}
			const result = await bnReportDialog( { title: t( 'reportConversationTitle', 'Report this conversation' ) } );
			if ( result === null ) {
				return;
			}
			ctx.infoBusy = true;
			try {
				const res = await restFetch( '/reports', {
					method:       'POST',
					toastOnError: false,
					body:         {
						object_type: 'user',
						object_id:   uid,
						reason:      result.reason,
						notes:       result.notes,
					},
				} );
				if ( res.ok || res.status === 201 ) {
					bnToast( t( 'reportConversationSuccess', 'Reported. Our moderators will review it.' ), { tone: 'success' } );
					ctx.infoPanelOpen = false;
				} else if ( 409 === res.status ) {
					bnToast( restError( res ), { tone: 'info' } );
					ctx.infoPanelOpen = false;
				} else {
					toastRestError( res, t( 'reportConversationFailed', 'Could not submit the report. Try again.' ) );
				}
			} catch ( _e ) {
				bnToast( t( 'reportConversationFailed', 'Could not submit the report. Try again.' ), { tone: 'danger' } );
			} finally {
				ctx.infoBusy = false;
			}
		},
		stopPropagation: withSyncEvent( function ( event ) {
			event.stopPropagation();
		} ),
		*confirmDeleteConversation() {
			const ctx    = getContext();
			const convId = parseInt( ctx.activeConvId, 10 ) || 0;
			if ( ! convId || ctx.deleting ) {
				return;
			}
			ctx.deleting = true;
			const res = yield restFetch( '/conversations/' + convId, {
				base: ctx.mvsRest,
				nonce: ctx.nonce,
				method: 'DELETE',
				toastOnError: false,
			} );
			ctx.deleting = false;
			// Only leave the thread once the delete actually succeeded. Redirecting
			// unconditionally landed the member on the inbox with the conversation
			// still there — a delete that looked done but wasn't.
			if ( res && res.ok ) {
				window.location.href = ctx.messagesUrl || '?';
				return;
			}
			// Keep the confirm modal open so Delete is one click away for a retry.
			toastRestError( res, t( 'deleteConversationFailed', 'Could not delete this conversation. Try again.' ) );
		},

		// Mute / unmute this conversation. The engine's PATCH sets the participant's
		// is_muted flag, which its NotificationListener + total-unread count both
		// already honour — so muting silences this thread's bell/badge without any
		// member-level block.
		*toggleMute() {
			const ctx    = getContext();
			const convId = parseInt( ctx.activeConvId, 10 ) || 0;
			if ( ! convId ) {
				return;
			}
			const next   = ! ctx.isMuted;
			ctx.infoBusy = true;
			const res    = yield restFetch( '/conversations/' + convId, {
				base: ctx.mvsRest,
				nonce: ctx.nonce,
				method: 'PATCH',
				body: { is_muted: next ? 1 : 0 },
				toastOnError: false,
			} );
			ctx.infoBusy = false;
			if ( res && res.ok ) {
				ctx.isMuted = next;
				bnToast( next ? t( 'conversationMuted', 'Conversation muted' ) : t( 'conversationUnmuted', 'Conversation unmuted' ), { tone: 'success' } );
			} else {
				toastRestError( res, t( 'conversationMuteFailed', 'Could not update this conversation. Try again.' ) );
			}
		},

		// Pin or unpin for this member only. The server keeps the order (pinned first) and the
		// cap, so the rail is re-read from the page rather than rebuilt here.
		*togglePin() {
			const ctx    = getContext();
			const convId = parseInt( ctx.activeConvId, 10 ) || 0;
			if ( ! convId ) {
				return;
			}
			const next   = ! ctx.isPinned;
			ctx.infoBusy = true;
			const res    = yield restFetch( '/conversations/' + convId, {
				base: ctx.mvsRest,
				nonce: ctx.nonce,
				method: 'PATCH',
				body: { is_pinned: next ? 1 : 0 },
				toastOnError: false,
			} );
			ctx.infoBusy = false;
			if ( res && res.ok ) {
				ctx.isPinned = next;
				bnToast( next ? t( 'conversationPinned', 'Conversation pinned' ) : t( 'conversationUnpinned', 'Conversation unpinned' ), { tone: 'success' } );
				yield refreshRailList( convId );
			} else if ( next && res && 400 === res.status ) {
				// The only way a valid pin is refused is the per-member cap.
				bnToast( t( 'conversationPinLimit', 'You have pinned as many conversations as you can. Unpin one first.' ), { tone: 'info' } );
			} else {
				toastRestError( res, t( 'conversationPinFailed', 'Could not update this conversation. Try again.' ) );
			}
		},

		// Toggle the in-conversation message search bar.
		toggleSearch() {
			const ctx      = getContext();
			ctx.searchOpen = ! ctx.searchOpen;
			if ( ctx.searchOpen ) {
				setTimeout( () => {
					const input = document.querySelector( '[data-bn-dm-search-input]' );
					if ( input ) {
						input.focus();
					}
				}, 0 );
			} else {
				const results = document.querySelector( '[data-bn-dm-search-results]' );
				if ( results ) {
					results.replaceChildren();
				}
			}
		},

		// Debounced in-conversation search. Queries the engine's per-conversation
		// message search and renders clickable results; clicking a hit scrolls to
		// (and briefly highlights) that message when it is loaded in the thread.
		searchMessages( event ) {
			const ctx     = getContext();
			const convId  = parseInt( ctx.activeConvId, 10 ) || 0;
			const term    = ( event.target.value || '' ).trim();
			const results = document.querySelector( '[data-bn-dm-search-results]' );
			if ( ! results || ! convId ) {
				return;
			}
			if ( dmSearchTimer ) {
				clearTimeout( dmSearchTimer );
			}
			if ( term.length < 2 ) {
				results.replaceChildren();
				return;
			}
			dmSearchTimer = setTimeout( () => {
				restFetch(
					'/conversations/' + convId + '/messages/search?q=' + encodeURIComponent( term ) + '&per_page=30',
					{ base: ctx.mvsRest, nonce: ctx.nonce, method: 'GET', toastOnError: false }
				).then( ( res ) => {
					results.replaceChildren();
					const list = ( res && res.ok && res.data && res.data.results ) || [];
					if ( ! list.length ) {
						const empty = document.createElement( 'li' );
						empty.className = 'bn-dm-search__empty';
						empty.textContent = results.dataset.emptyText || 'No matching messages.';
						results.appendChild( empty );
						return;
					}
					list.forEach( ( m ) => {
						const li  = document.createElement( 'li' );
						const btn = document.createElement( 'button' );
						btn.type      = 'button';
						btn.className = 'bn-dm-search__result';
						// Show who said it — a bare snippet is ambiguous in group
						// threads. sender_name comes from the enriched REST result.
						if ( m.sender_name ) {
							const who = document.createElement( 'span' );
							who.className = 'bn-dm-search__sender';
							who.textContent = messageText( m.sender_name );
							btn.appendChild( who );
						}
						const snippet = document.createElement( 'span' );
						snippet.className = 'bn-dm-search__snippet';
						snippet.textContent = messageText( m.content );
						btn.appendChild( snippet );
						btn.addEventListener( 'click', () => {
							const node = document.querySelector( '.bn-dm-msg[data-msg-id="' + ( m.id || 0 ) + '"]' );
							if ( node ) {
								node.scrollIntoView( { behavior: 'smooth', block: 'center' } );
								node.classList.add( 'is-search-hit' );
								setTimeout( () => node.classList.remove( 'is-search-hit' ), 1600 );
							}
						} );
						li.appendChild( btn );
						results.appendChild( li );
					} );
				} );
			}, 300 );
		},

		// ── Rail search / tabs (progressive enhancement over server links) ───────
		onPanelSearchInput( event ) {
			const term = ( event.target.value || '' ).toLowerCase().trim();
			document.querySelectorAll( '.bn-dm-rail__item' ).forEach( ( item ) => {
				const hit = ! term || ( item.textContent || '' ).toLowerCase().includes( term );
				item.style.display = hit ? '' : 'none';
			} );
		},
		switchPanelTab() {
			// The tab is a real <a href> — let the browser navigate (server re-render).
		},

		// ── Composer extras (graceful: focus the input; rich picker/upload is Pro) ─
		openEmojiPicker( event ) {
			const wrap = event.target.closest( '.bn-dm-emoji-wrap' );
			const pop  = wrap ? wrap.querySelector( '.bn-dm-emoji-pop' ) : null;
			if ( ! pop ) {
				return;
			}
			if ( ! pop.dataset.built ) {
				// Close (×) control — always visible, themed via CSS so it reads in
				// light + dark and on mobile (previously there was no close button).
				const close = document.createElement( 'button' );
				close.type = 'button';
				close.className = 'bn-dm-emoji-pop__close';
				close.setAttribute( 'aria-label', t( 'emojiPickerClose', 'Close emoji picker' ) );
				close.textContent = '×';
				pop.appendChild( close );

				// Emoji grid lives in its own child so the close button is not a grid
				// cell (which would shove a column off and break containment).
				const grid = document.createElement( 'div' );
				grid.className = 'bn-dm-emoji-pop__grid';
				EMOJI_SET.forEach( ( ch ) => {
					const b = document.createElement( 'button' );
					b.type = 'button';
					b.className = 'bn-dm-emoji-pop__item';
					b.dataset.emojiChar = ch;
					b.textContent = ch;
					grid.appendChild( b );
				} );
				pop.appendChild( grid );

				pop.dataset.built = '1';
				pop.addEventListener( 'click', ( e ) => {
					if ( e.target.closest( '.bn-dm-emoji-pop__close' ) ) {
						closeEmojiPop( pop );
						return;
					}
					const opt = e.target.closest( '[data-emoji-char]' );
					if ( opt ) {
						// Keep the picker open for several picks (the close button,
						// outside-click and Esc still dismiss it); refocus the input so
						// the caret stays put. (Card 10258511674.)
						const dmInput = document.getElementById( 'bn-dm-input' );
						insertAtCursor( dmInput, opt.dataset.emojiChar );
						if ( dmInput && typeof dmInput.focus === 'function' ) {
							dmInput.focus();
						}
					}
				} );
			}

			if ( pop.hidden ) {
				pop.hidden = false;
				// Dismiss on outside-click or Esc, like every FB/IG popover. The
				// listeners are deferred a tick so the opening click itself doesn't
				// immediately close it, and detached again by closeEmojiPop().
				pop._bnDismiss = ( e ) => {
					if ( 'keydown' === e.type ) {
						if ( 'Escape' === e.key ) {
							closeEmojiPop( pop );
						}
						return;
					}
					if ( ! e.target.closest || ! e.target.closest( '.bn-dm-emoji-wrap' ) ) {
						closeEmojiPop( pop );
					}
				};
				setTimeout( () => {
					document.addEventListener( 'mousedown', pop._bnDismiss, true );
					document.addEventListener( 'keydown', pop._bnDismiss, true );
				}, 0 );
			} else {
				closeEmojiPop( pop );
			}
		},
		// Open the "share a photo" picker (your media + upload new).
		async openMediaPicker() {
			const ctx = getContext();
			ctx.mediaPickerOpen = true;
			const grid = document.querySelector( '.bn-dm-media__grid' );
			if ( ! grid || grid.dataset.loaded ) {
				return;
			}
			try {
				const res = await restFetch(
					'/media?per_page=24&author=' + ( parseInt( ctx.userId, 10 ) || 0 ),
					{ base: ctx.mvsRest, nonce: ctx.nonce, toastOnError: false }
				);
				if ( ! res.ok ) {
					return;
				}
				const data  = res.data;
				const list  = Array.isArray( data ) ? data : ( data.items || [] );
				const items = list.filter( ( m ) => ( m.media_type || 'image' ) === 'image' && ( m.thumbnail_url || m.file_url ) );
				grid.dataset.loaded = '1';
				grid.replaceChildren(
					...( items.length ? items.map( buildMediaTile ) : [ mediaHint( t( 'mediaEmpty', 'No photos to share yet.' ) ) ] )
				);
			} catch ( _e ) {}
		},
		closeMediaPicker() {
			getContext().mediaPickerOpen = false;
		},
		onMediaPick( event ) {
			const tile = event.target.closest( '[data-media-id]' );
			if ( ! tile ) {
				return;
			}
			const ctx = getContext();
			ctx.attachmentId      = parseInt( tile.dataset.mediaId, 10 ) || 0;
			ctx.attachmentPreview = tile.dataset.thumb || '';
			ctx.attachmentName    = tile.dataset.title || '';
			ctx.attachmentVisible = !! ctx.attachmentId;
			ctx.mediaPickerOpen   = false; // Reuse existing media — no duplicate upload.
		},
		openAttachment() {
			const f = document.getElementById( 'bn-dm-file' );
			if ( f ) {
				f.click();
			}
		},
		// Generator, not `async` — deliberately, and it must stay one. The
		// Interactivity API only re-enters the action's scope around a `yield`; in
		// an `async` action everything after the first `await` runs with an empty
		// scope stack, so any nested action that calls getContext() blows up with
		// "Cannot read properties of undefined (reading 'context')".
		// clearAttachment() does exactly that, and every failure branch below calls
		// it *after* the upload round-trip — so as an async action all three threw:
		// the optimistic chip stayed on screen advertising a file that never
		// uploaded, and no message was ever shown. Yielding keeps the scope alive,
		// matching every other round-trip action in this store (*sendMessage,
		// *acceptRequest, …).
		*onFileSelected( event ) {
			const ctx   = getContext();
			const input = event.target;
			const file  = input.files && input.files[ 0 ];
			if ( ! file ) {
				return;
			}
			ctx.attachmentName    = file.name;
			ctx.attachmentVisible = true;
			ctx.attachmentId      = 0;
			ctx.attachmentDuration = 0;
			durationFor = file;
			fileDuration( file ).then( ( seconds ) => { if ( durationFor === file ) { ctx.attachmentDuration = seconds; } } );
			// Fast small client preview (shared core) — replaces a full-res object
			// URL so a large image doesn't decode megapixels into the tiny chip.
			let preview = '';
			if ( file.type.indexOf( 'image/' ) === 0 || file.type.indexOf( 'video/' ) === 0 ) {
				preview = yield mediaPreview( file );
			}
			ctx.attachmentPreview = preview;
			// In flight: drives the chip spinner and disables Send so the member can
			// neither send the message before the media id lands nor double-submit
			// the attachment. Cleared on both terminal paths below (and by
			// clearAttachment on the early failure return).
			ctx.attachmentUploading = true;
			ctx.attachmentPercent   = 0;

			// MediaVerse's chat upload route locks the file to the conversation by
			// itself. The value is still sent: if a route ever stopped setting it, an
			// attachment would otherwise fall to the default and become public.
			const fd = new FormData();
			fd.append( 'file', file );
			fd.append( 'privacy', 'dm' );
			// The captured frame rides along so a chat video keeps a real poster (BuddyNext stages it on the way through).
			const posterBlob = file.type.indexOf( 'video/' ) === 0 ? dataUrlToBlob( preview ) : null;
			if ( posterBlob ) {
				fd.append( 'thumbnail', posterBlob, 'poster.jpg' );
			}

			// Undo the optimistic chip and tell the member why. toastOnError:false
			// suppresses restFetch's own toast, so this handler owns the failure UX:
			// without it an oversize / disallowed / over-quota file just leaves the
			// chip behind with no explanation. The server's own reason wins when it
			// sends one (it names the actual limit); the generic line is the fallback.
			const failAttachment = ( message ) => {
				bnToast( message || t( 'attachmentUploadFailed', 'Could not attach that file. Try a different one.' ), { tone: 'danger' } );
				actions.clearAttachment();
			};

			try {
				// The chat upload route, not the general media route: any member who
				// may message may attach, where the media route needs the upload
				// capability and answered 403 to a role without it, in chat only.
				// FormData sets its own multipart Content-Type boundary — pass it through untouched.
				const res = yield restFetch( '/messages/upload', {
					base: ctx.mvsRest,
					nonce: ctx.nonce,
					method: 'POST',
					body: fd,
					toastOnError: false,
					onUploadProgress: ( loaded, total ) => {
						ctx.attachmentPercent = total ? Math.min( 100, Math.round( ( loaded / total ) * 100 ) ) : 0;
					},
				} );
				if ( ! res.ok ) {
					failAttachment( res.data && res.data.message );
					return;
				}
				const media = res.data || {};
				ctx.attachmentId = parseInt( media.id || media.media_id || 0, 10 ) || 0;
				// The file's own URL is a usable preview only for an image; a video or
				// audio URL in the chip's <img> is a broken image.
				const isImage = 0 === file.type.indexOf( 'image/' );
				const thumb = media.thumbnail || media.thumbnail_url || media.thumb_large || ( isImage ? ( media.source_url || media.file_url || media.url ) : '' ) || '';
				if ( thumb ) {
					ctx.attachmentPreview = thumb;
				}
				if ( ctx.attachmentId ) {
					ctx.mediaPickerOpen = false; // Uploaded — close the picker, show the composer chip.
				} else {
					// 2xx but no usable media id — the upload did not land either.
					failAttachment( '' );
				}
			} catch ( _e ) {
				failAttachment( '' );
			}
			ctx.attachmentUploading = false;
			input.value = '';
		},
		clearAttachment() {
			const ctx = getContext();
			ctx.attachmentId        = 0;
			ctx.attachmentDuration  = 0;
			ctx.attachmentName      = '';
			ctx.attachmentPreview   = '';
			ctx.attachmentVisible   = false;
			ctx.attachmentUploading = false;
			const f = document.getElementById( 'bn-dm-file' );
			if ( f ) {
				f.value = '';
			}
		},

		// ── Message requests ────────────────────────────────────────────────────
		*acceptRequest() {
			const ctx    = getContext();
			const convId = parseInt( ctx.activeConvId, 10 ) || 0;
			if ( ! convId ) {
				return;
			}
			const res = yield restFetch( '/conversations/' + convId + '/accept', {
				base: ctx.mvsRest,
				nonce: ctx.nonce,
				method: 'POST',
			} );
			if ( res.ok ) {
				// Reload so the composer replaces the request banner.
				window.location.href = ctx.messagesUrl + convId + '/';
			}
		},
		*declineRequest() {
			const ctx    = getContext();
			const convId = parseInt( ctx.activeConvId, 10 ) || 0;
			if ( ! convId ) {
				return;
			}
			const res = yield restFetch( '/conversations/' + convId + '/decline', {
				base: ctx.mvsRest,
				nonce: ctx.nonce,
				method: 'POST',
			} );
			// Only leave the thread once the decline actually succeeded — navigating
			// unconditionally made a failed decline look done (restFetch surfaces the
			// error toast, which a redirect would otherwise discard).
			if ( res.ok ) {
				window.location.href = ctx.messagesUrl || '?';
			}
		},

		// ── New message (recipient picker) ──────────────────────────────────────
		openCompose() {
			getContext().composeOpen = true;
			// Focus the search field once the modal is shown.
			setTimeout( () => {
				const input = document.getElementById( 'bn-dm-compose-search' );
				if ( input ) {
					input.focus();
				}
			}, 0 );
		},
		closeCompose() {
			getContext().composeOpen = false;
		},
		setComposeDm() {
			getContext().composeMode = 'dm';
		},
		setComposeGroup() {
			getContext().composeMode = 'group';
		},
		setGroupName( event ) {
			getContext().groupName = String( event.target.value || '' );
		},
		removeGroupMember( event ) {
			const btn = event.target.closest( '[data-id]' );
			if ( ! btn ) { return; }
			const id  = parseInt( btn.dataset.id, 10 ) || 0;
			const ctx = getContext();
			ctx.groupMembers = ( ctx.groupMembers || [] ).filter( ( m ) => parseInt( m.id, 10 ) !== id );
		},
		*createGroup() {
			const ctx     = getContext();
			const members = ( ctx.groupMembers || [] ).map( ( m ) => parseInt( m.id, 10 ) ).filter( Boolean );
			if ( ctx.groupBusy || members.length < 1 ) { return; }
			ctx.groupBusy = true;
			try {
				const res = yield restFetch( '/groups', {
					base: ctx.mvsProRest,
					nonce: ctx.nonce,
					method: 'POST',
					body: {
						title: String( ctx.groupName || '' ).trim(),
						participant_ids: members,
					},
					toastOnError: false,
				} );
				const data = res.data;
				if ( res.ok && data && data.id ) {
					const base = ctx.messagesUrl || '?';
					window.location.href = base + ( base.indexOf( '?' ) === -1 ? '?' : '&' ) + 'conversation=' + data.id;
					return;
				}
				ctx.groupBusy = false;
				// The server says why (a plan's group-size limit, a block); show that.
				bnToast( ( data && data.message ) || t( 'groupCreateFailed', 'Could not create the group.' ), { tone: 'danger' } );
			} catch ( _e ) {
				ctx.groupBusy = false;
				bnToast( t( 'groupCreateFailed', 'Could not create the group.' ), { tone: 'danger' } );
			}
		},

		// ── Group members panel (manage) ──────────────────────────────────────
		openGroupPanel() {
			getContext().groupPanelOpen = true;
		},
		closeGroupPanel() {
			getContext().groupPanelOpen = false;
		},
		onGroupNameInput( event ) {
			getContext().activeGroupName = String( event.target.value || '' );
		},
		*groupApi( method, path, body ) {
			const ctx = getContext();
			const opts = { base: ctx.mvsProRest, nonce: ctx.nonce, method, toastOnError: false };
			if ( body ) { opts.body = body; }
			const res  = yield restFetch( '/groups/' + ctx.activeConvId + path, opts );
			return res;
		},
		*renameGroup() {
			const ctx = getContext();
			if ( ctx.groupBusy ) { return; }
			ctx.groupBusy = true;
			try {
				const r = yield actions.groupApi( 'PUT', '', { title: String( ctx.activeGroupName || '' ).trim() } );
				ctx.groupBusy = false;
				if ( r.ok ) { applyGroupShape( ctx, r.data ); bnToast( t( 'groupRenamed', 'Group renamed' ), { tone: 'success' } ); }
				else { toastRestError( r, t( 'groupActionFailed', 'Something went wrong.' ) ); }
			} catch ( _e ) {
				ctx.groupBusy = false;
				bnToast( t( 'groupActionFailed', 'Something went wrong.' ), { tone: 'danger' } );
			}
		},
		*toggleMemberRole( event ) {
			const btn = event.target.closest( '[data-id]' );
			if ( ! btn ) { return; }
			const ctx  = getContext();
			if ( ctx.groupBusy ) { return; }
			const id   = parseInt( btn.dataset.id, 10 ) || 0;
			const next = btn.dataset.role === 'admin' ? 'member' : 'admin';
			ctx.groupBusy = true;
			try {
				const r = yield actions.groupApi( 'PUT', '/participants/' + id + '/role', { role: next } );
				ctx.groupBusy = false;
				if ( r.ok ) { applyGroupShape( ctx, r.data ); }
				else { toastRestError( r, t( 'groupActionFailed', 'Something went wrong.' ) ); }
			} catch ( _e ) {
				ctx.groupBusy = false;
				bnToast( t( 'groupActionFailed', 'Something went wrong.' ), { tone: 'danger' } );
			}
		},
		*removeMember( event ) {
			const btn = event.target.closest( '[data-id]' );
			if ( ! btn ) { return; }
			const ctx = getContext();
			if ( ctx.groupBusy ) { return; }
			const id  = parseInt( btn.dataset.id, 10 ) || 0;
			ctx.groupBusy = true;
			try {
				const r = yield actions.groupApi( 'DELETE', '/participants/' + id, null );
				ctx.groupBusy = false;
				if ( r.ok ) { applyGroupShape( ctx, r.data ); }
				else { toastRestError( r, t( 'groupActionFailed', 'Something went wrong.' ) ); }
			} catch ( _e ) {
				ctx.groupBusy = false;
				bnToast( t( 'groupActionFailed', 'Something went wrong.' ), { tone: 'danger' } );
			}
		},
		onGroupAddSearch( event ) {
			const ctx  = getContext();
			const term = ( event.target.value || '' ).trim();
			const list = document.querySelector( '.bn-dm-group__add-results' );
			if ( ! list ) { return; }
			clearTimeout( composeSearchTimer );
			if ( '' === term ) { list.replaceChildren(); return; }
			composeSearchTimer = setTimeout( async () => {
				try {
					// messageable=1: never offer somebody the site would then refuse; a group
					// (for_group) also refuses people who only take message requests.
					const res = await restFetch( '/members?per_page=8&messageable=1&for_group=1&search=' + encodeURIComponent( term ), {
						base: ctx.bnRest,
						nonce: ctx.nonce,
						toastOnError: false,
					} );
					if ( ! res.ok ) { return; }
					const data = res.data;
					const have = new Set( ( ctx.activeMembers || [] ).map( ( m ) => parseInt( m.id, 10 ) ) );
					const members = ( data && data.items ? data.items : [] ).filter(
						( m ) => ! have.has( parseInt( m.user_id, 10 ) )
					);
					list.replaceChildren( ...members.map( buildComposeResult ) );
				} catch ( _e ) {}
			}, 250 );
		},
		*onGroupAddResultClick( event ) {
			const row = event.target.closest( '[data-user-id]' );
			if ( ! row ) { return; }
			const ctx = getContext();
			if ( ctx.groupBusy ) { return; }
			const uid = parseInt( row.dataset.userId, 10 ) || 0;
			if ( ! uid ) { return; }
			ctx.groupBusy = true;
			try {
				const r = yield actions.groupApi( 'POST', '/participants', { user_id: uid } );
				ctx.groupBusy = false;
				if ( r.ok ) {
					applyGroupShape( ctx, r.data );
					const search = document.getElementById( 'bn-dm-group-add' );
					if ( search ) { search.value = ''; }
					const list = document.querySelector( '.bn-dm-group__add-results' );
					if ( list ) { list.replaceChildren(); }
				} else {
					toastRestError( r, t( 'groupActionFailed', 'Something went wrong.' ) );
				}
			} catch ( _e ) {
				ctx.groupBusy = false;
				bnToast( t( 'groupActionFailed', 'Something went wrong.' ), { tone: 'danger' } );
			}
		},
		*leaveGroup() {
			const ctx = getContext();
			if ( ctx.groupBusy ) { return; }
			const ok = yield bnConfirm( {
				title: t( 'groupLeaveConfirm', 'Leave this group?' ),
				body: t( 'groupLeaveBody', 'You will stop receiving messages from this conversation.' ),
				confirmLabel: t( 'groupLeaveOk', 'Leave' ),
				tone: 'danger',
			} );
			if ( ! ok ) { return; }
			ctx.groupBusy = true;
			try {
				const res = yield restFetch( '/groups/' + ctx.activeConvId + '/leave', {
					base: ctx.mvsProRest,
					nonce: ctx.nonce,
					method: 'POST',
					toastOnError: false,
				} );
				if ( ! res.ok ) {
					ctx.groupBusy = false;
					toastRestError( res, t( 'groupActionFailed', 'Something went wrong.' ) );
					return;
				}
				window.location.href = ctx.messagesUrl || '/messages/';
			} catch ( _e ) {
				ctx.groupBusy = false;
				bnToast( t( 'groupActionFailed', 'Something went wrong.' ), { tone: 'danger' } );
			}
		},
		onComposeSearch( event ) {
			const ctx  = getContext();
			const term = ( event.target.value || '' ).trim();
			const list = document.querySelector( '.bn-dm-compose__results' );
			if ( ! list ) {
				return;
			}

			clearTimeout( composeSearchTimer );

			if ( '' === term ) {
				list.replaceChildren( composeMessage( t( 'composeHint', 'Search for a person to message.' ) ) );
				return;
			}

			composeSearchTimer = setTimeout( async () => {
				try {
					// messageable=1: never offer somebody the site would then refuse; a group
					// (for_group) also refuses people who only take message requests.
					const res = await restFetch( '/members?per_page=8&messageable=1' + ( 'group' === ctx.composeMode ? '&for_group=1' : '' ) + '&search=' + encodeURIComponent( term ), {
						base: ctx.bnRest,
						nonce: ctx.nonce,
						toastOnError: false,
					} );
					if ( ! res.ok ) {
						// Keep toastOnError:false — an inline hint inside the open
						// dropdown reads better here than a global toast. But the
						// dropdown must NOT keep showing the previous query's rows
						// (or a stale "No people found.") as if they answered this
						// search: replace them with an explicit error state.
						list.replaceChildren( composeMessage( restError( res, t( 'composeError', 'Could not search right now. Try again.' ) ) ) );
						return;
					}
					const data    = res.data;
					const members = ( data && data.items ? data.items : [] ).filter(
						( m ) => parseInt( m.user_id, 10 ) !== parseInt( ctx.userId, 10 )
					);
					if ( ! members.length ) {
						list.replaceChildren( composeMessage( t( 'composeNone', 'No people found.' ) ) );
						return;
					}
					list.replaceChildren( ...members.map( buildComposeResult ) );
				} catch ( _e ) {
					// Same in-list error state for anything that threw (render/DOM),
					// so no failure path leaves stale results on screen.
					list.replaceChildren( composeMessage( t( 'composeError', 'Could not search right now. Try again.' ) ) );
				}
			}, 250 );
		},
		onComposeResultClick( event ) {
			const row = event.target.closest( '[data-user-id]' );
			if ( ! row ) {
				return;
			}
			const uid = parseInt( row.dataset.userId, 10 ) || 0;
			if ( ! uid ) {
				return;
			}
			const ctx = getContext();

			// Group mode: collect the member as a chip instead of navigating.
			if ( ctx.composeMode === 'group' ) {
				const existing = ( ctx.groupMembers || [] ).some( ( m ) => parseInt( m.id, 10 ) === uid );
				if ( ! existing ) {
					ctx.groupMembers = [ ...( ctx.groupMembers || [] ), { id: uid, name: row.dataset.userName || '' } ];
				}
				const search = document.getElementById( 'bn-dm-compose-search' );
				if ( search ) {
					search.value = '';
					search.focus();
				}
				const list = document.querySelector( '.bn-dm-compose__results' );
				if ( list ) {
					list.replaceChildren( composeMessage( t( 'composeHint', 'Search for a person to message.' ) ) );
				}
				return;
			}

			const base = ctx.messagesUrl || '?';
			window.location.href = base + ( base.indexOf( '?' ) === -1 ? '?' : '&' ) + 'to=' + uid;
		},

		// ── Read receipts ─────────────────────────────────────────────────────────
		*markRead() {
			yield markThreadRead( getContext() );
		},

		// Load an older page of messages and prepend them, keeping the reader's
		// place. The engine exposes a `before` cursor, so we page from the oldest
		// message currently in the DOM. Removes the control when a short page
		// returns (no more history). Fixes a thread being stuck at the newest 50.
		*loadOlder() {
			const ctx    = getContext();
			const convId = parseInt( ctx.activeConvId, 10 ) || 0;
			const log    = logEl();
			if ( ! convId || ! log ) {
				return;
			}
			const first    = log.querySelector( '.bn-dm-msg[data-msg-id]' );
			const beforeId = first ? ( parseInt( first.dataset.msgId, 10 ) || 0 ) : 0;
			if ( ! beforeId ) {
				return;
			}
			const wrap = log.querySelector( '[data-bn-dm-loadolder]' );
			if ( wrap ) {
				wrap.setAttribute( 'aria-busy', 'true' );
			}
			const prevHeight = log.scrollHeight;
			const prevTop    = log.scrollTop;

			const res = yield restFetch(
				'/conversations/' + convId + '/messages?before=' + beforeId + '&per_page=50',
				{ base: ctx.mvsRest, nonce: ctx.nonce, method: 'GET', toastOnError: false }
			);
			if ( wrap ) {
				wrap.removeAttribute( 'aria-busy' );
			}
			if ( ! res || ! res.ok ) {
				return;
			}
			const data = res.data || {};
			let list   = Array.isArray( data ) ? data : ( data.messages || data.items || [] );
			if ( ! Array.isArray( list ) || ! list.length ) {
				if ( wrap ) {
					wrap.remove();
				}
				return;
			}
			// Oldest first, inserted just below the control (or at the top).
			list = list.slice().sort( ( a, b ) => ( parseInt( a.id, 10 ) || 0 ) - ( parseInt( b.id, 10 ) || 0 ) );
			const anchor = wrap ? wrap.nextSibling : log.firstChild;
			list.forEach( ( m ) => {
				if ( log.querySelector( '.bn-dm-msg[data-msg-id="' + ( m.id || 0 ) + '"]' ) ) {
					return;
				}
				log.insertBefore( dayMessageNode( m, ctx.userId ), anchor );
			} );
			syncDayLines( log );
			// Keep the same message under the viewport (no scroll jump).
			log.scrollTop = prevTop + ( log.scrollHeight - prevHeight );
			if ( list.length < 50 && wrap ) {
				wrap.remove();
			}
		},
	},
	callbacks: {
		// Anchor the messages two-pane to the viewport. The plugin renders inside
		// the active theme's chrome (admin bar + theme header) of variable height,
		// so 100vh-based CSS overflows. Measure the root's actual top offset and
		// feed it to the CSS height formula as --bn-msg-chrome, keeping the rail
		// list + thread body as the only scrollers (composer / compose CTA stay
		// in view). Re-measures on resize.
		fitViewport() {
			const { ref } = getElement();
			if ( ! ref ) {
				return;
			}
			// The page is scroll-locked on tall phones (bn-messages.css), so it must rest at the top or the pane head is out of reach.
			// Browser scroll restoration, focus and anchoring can still move a locked page: put it back, except while a field is
			// focused (iOS scrolls the page to keep the composer above the keyboard).
			const lock = window.matchMedia( '(max-width: 768px) and (min-height: 640px)' );
			const pin  = () => {
				if ( ! ref.isConnected ) {
					window.removeEventListener( 'scroll', pin );
					return;
				}
				if ( lock.matches && window.scrollY && ! document.activeElement?.matches( 'input, textarea, [contenteditable]' ) ) {
					window.scrollTo( 0, 0 );
				}
			};
			pin();
			window.addEventListener( 'scroll', pin, { passive: true } );
			const sync = () => {
				// A theme's sticky/fixed header can paint over the pane's top (Reign's
				// stays stuck below the toolbar even at scroll 0). Measure what really
				// covers the pane's top edge and push the pane below it, so the head
				// and back button stay clickable. Only measurable at scroll 0.
				if ( 0 === window.scrollY ) {
					ref.style.removeProperty( '--bn-msg-cover' );
					const box   = ref.getBoundingClientRect();
					let cover   = 0;
					if ( box.top >= 0 && box.top < window.innerHeight ) {
						document.elementsFromPoint( box.left + box.width / 2, box.top + 1 ).forEach( ( el ) => {
							if ( el.contains( ref ) || ref.contains( el ) || 'HTML' === el.tagName ) {
								return;
							}
							const pos = getComputedStyle( el ).position;
							if ( 'fixed' !== pos && 'sticky' !== pos ) {
								return;
							}
							// Chrome only: a header or nav, or a bar across the viewport. A cookie notice or a corner widget is not.
							const r = el.getBoundingClientRect();
							if ( el.matches( 'header, nav, [role="banner"], [role="navigation"], .site-header, #masthead' ) || r.width >= window.innerWidth * 0.8 ) {
								cover = Math.max( cover, Math.min( 160, Math.ceil( r.bottom - box.top ) ) );
							}
						} );
					}
					ref.style.setProperty( '--bn-msg-cover', cover + 'px' );
				}
				const cover = parseInt( ref.style.getPropertyValue( '--bn-msg-cover' ), 10 ) || 0;
				const top   = Math.round( ref.getBoundingClientRect().top + window.scrollY ) - cover;
				// Include the content column's bottom padding so nothing sits below
				// the pane (the page never scrolls), and on mobile that padding is
				// the bottom-nav clearance (88px) — keeping the composer above it.
				const main = ref.closest( '.bn-app__main' );
				const padB = main ? ( parseInt( getComputedStyle( main ).paddingBottom, 10 ) || 0 ) : 0;
				ref.style.setProperty( '--bn-msg-chrome', ( top + cover + padB ) + 'px' );
			};
			sync();
			window.addEventListener( 'resize', sync, { passive: true } );
		},

		// Mark the open thread read on mount, then poll for new messages.
		*initThread() {
			const ctx    = getContext();
			const convId = parseInt( ctx.activeConvId, 10 ) || 0;
			if ( ! convId ) {
				return;
			}
			const log = logEl();
			if ( log ) {
				log.scrollTop = log.scrollHeight;
			}
			// On a phone the newest thread is prepared behind the list: it is read once it is on screen.
			if ( getElement().ref?.getClientRects().length ) {
				yield actions.markRead();
			}

			// A blocked thread is read-only and the poll is refused, so do not start it.
			if ( ctx.threadBlocked ) {
				return;
			}

			// The thread element this poll belongs to. When client-side nav swaps
			// it out (back to the rail, or a different conversation) the ref goes
			// disconnected, which is our cue to stop polling a closed thread.
			const { ref: threadEl } = getElement();

			let since  = new Date().toISOString();
			let lastId = 0; // The poll sends the last seconds again: act on a message once.
			let lastPoll = Date.now();
			const seenChanges = new Set();
			const poll = async () => {
				lastPoll = Date.now();
				try {
					const res = await restFetch(
						'/messages/poll?since=' + encodeURIComponent( since ) + '&conversation_id=' + convId,
						{ base: ctx.mvsRest, nonce: ctx.nonce, toastOnError: false }
					);
					if ( res.ok ) {
						const data = res.data || {};
						( data.messages || [] ).forEach( ( m ) => {
							if ( parseInt( m.conversation_id, 10 ) === convId ) {
								appendMessage( m, ctx.userId );
							}
						} );
						// The poll carries every conversation of the member. One that is on screen is
						// read as it arrives; any other raises the list and the counts. On a phone
						// the newest thread is prepared behind the list, so it is not on screen.
						const onScreen = !! threadEl?.getClientRects().length;
						const isOpen   = ( m ) => onScreen && parseInt( m.conversation_id, 10 ) === convId;
						const news     = ( data.messages || [] ).filter( ( m ) => parseInt( m.id, 10 ) > lastId );
						lastId         = Math.max( lastId, ...news.map( ( m ) => parseInt( m.id, 10 ) ) );
						if ( news.some( isOpen ) ) {
							await refreshRailRow( ctx, convId );
						}
						if ( news.some( ( m ) => isOpen( m ) && parseInt( m.sender_id, 10 ) !== parseInt( ctx.userId, 10 ) ) ) {
							await markThreadRead( ctx );
						}
						if ( news.some( ( m ) => ! isOpen( m ) ) ) {
							await refreshRailList( convId );
							await announceUnread( ctx );
						}
						// A deleted or edited message changes its conversation's row, open or not. One changed
						// within seconds of being sent comes back among the messages. Act on a change once.
						const changed = [ ...( data.messages || [] ), ...( data.reaction_updates || [] ) ].filter( ( u ) => {
							const gone = u.deleted || isGone( u );
							const key  = u.id + ':' + ( gone ? 'deleted' : u.edited_at_gmt || '' );
							return ( gone || u.edited_at_gmt ) && ! seenChanges.has( key ) && seenChanges.add( key );
						} );
						if ( changed.some( ( u ) => parseInt( u.conversation_id, 10 ) !== convId ) ) {
							await refreshRailList( convId );
							await announceUnread( ctx );
						} else if ( changed.length ) {
							await refreshRailRow( ctx, convId, false );
						}
						// A reaction on an already-delivered message does not arrive as
						// a new message (it never moves created_at), so the server sends
						// it separately. Re-render just that message's chips — this is
						// what makes the other participant's reaction appear live
						// instead of only after a reload.
						( data.reaction_updates || [] ).forEach( ( u ) => {
							if ( parseInt( u.conversation_id, 10 ) !== convId ) {
								return;
							}
							if ( u.deleted ) { // WPMediaVerse 2.8.2+.
								showDeleted( parseInt( u.id, 10 ) );
								return;
							}
							if ( u.edited_at_gmt ) {
								showEdited( parseInt( u.id, 10 ), u.content );
							}
							const msgEl = threadEl
								? threadEl.querySelector( '.bn-dm-msg[data-msg-id="' + parseInt( u.id, 10 ) + '"]' )
								: null;
							if ( msgEl && false !== ctx.reactionsEnabled ) {
								renderReactions( msgEl, u.reactions, ctx.userId );
							}
						} );
						if ( data.server_time ) {
							since = data.server_time;
						}
						showRead( threadEl, data.online_users );
						// Live typing indicator: the engine returns the IDs of other
						// participants currently typing. Toggle the always-present
						// pip, and keep it in view only if the reader is already at
						// the bottom (never yank someone scrolled up reading history).
						const typingEl = threadEl ? threadEl.querySelector( '[data-bn-typing]' ) : null;
						if ( typingEl ) {
							const someoneTyping = Array.isArray( data.typing ) && data.typing.length > 0;
							if ( someoneTyping && typingEl.hidden ) {
								const log = logEl();
								const atBottom = log && ( log.scrollHeight - log.scrollTop - log.clientHeight ) < 80;
								typingEl.hidden = false;
								if ( atBottom && log ) {
									log.scrollTop = log.scrollHeight;
								}
							} else if ( ! someoneTyping ) {
								typingEl.hidden = true;
							}
						}
					}
				} catch ( _e ) {}
			};

			// Replace any poll left running for a previously open conversation so
			// switching threads never stacks intervals.
			stopThreadPoll();
			threadPollFn = poll;
			threadPollTimer = window.setInterval( () => {
				// Thread closed/swapped out — stop hitting the server for it.
				if ( threadEl && ! threadEl.isConnected ) {
					stopThreadPoll();
					return;
				}
				// Backgrounded tab: skip the request. A hidden DM thread does not
				// need 12 polls/min, and that idle traffic is real at scale. We
				// catch up immediately on refocus via the listener below.
				if ( document.hidden ) {
					return;
				}
				if ( ctx.changesAnnounced && 'connected' === document.documentElement.dataset.bnRealtime && Date.now() - lastPoll < LIVE_POLL_INTERVAL ) {
					return;
				}
				poll();
			}, POLL_INTERVAL );

			// Bind once: on refocus, poll straight away so the thread is current
			// without waiting for the next 5s tick.
			if ( ! threadPollVisibilityBound ) {
				document.addEventListener( 'visibilitychange', () => {
					if ( ! document.hidden && threadPollFn ) {
						threadPollFn();
					}
				} );
				// Pro realtime seam. One message can reach a tab on two channels: ask the server once.
				let liveTimer   = 0;
				let typingTimer = 0;
				const catchUp   = () => {
					if ( ! document.hidden && threadPollFn ) {
						threadPollFn();
					}
				};
				const onLive = () => {
					window.clearTimeout( liveTimer );
					liveTimer = window.setTimeout( catchUp, 150 );
				};
				document.addEventListener( 'bn:realtime:message-new', onLive );
				document.addEventListener( 'bn:realtime:message-changed', onLive );
				document.addEventListener( 'bn:realtime:message-typing', () => {
					onLive();
					window.clearTimeout( typingTimer );
					typingTimer = window.setTimeout( catchUp, 7000 ); // The typing note lasts 6 seconds: take it down.
				} );
				threadPollVisibilityBound = true;
			}
		},
	},
} );

// The server merges the injected dictionary into this namespace's state; read
// it once here so every t()/fmt() lookup above resolves against translated copy.
I18N = ( messagesStore.state && messagesStore.state.i18n ) || {};
REACTIONS = ( messagesStore.state && messagesStore.state.reactions ) || {};

// Local alias so action methods can call sibling actions (sendMessage, etc.).
const { actions } = messagesStore;
