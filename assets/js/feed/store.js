/* BuddyNext — Feed Interactivity API store. */
import { store, getContext, getElement, withSyncEvent } from '@wordpress/interactivity';
import { restFetch } from '@buddynext/rest-client';
import { onNavReady, bnFetchPage } from '@buddynext/nav-init';
import { setI18N, setTz, t, fmt, bnApplyFilters, escapeHtml, siteTzOffset, clearField, autoResizeTextarea, toUtcSqlDatetime, toSiteInputValue, siteNowInputValue, bnEmojiAssetBase } from '@buddynext/feed-shared';

// Store concerns split into their own files by responsibility. Side-effect
// imports: each registers its namespace when this module loads, so they load
// exactly where @buddynext/feed is enqueued — the file moved, the loading did not.
import '@buddynext/feed-tabs';
import '@buddynext/feed-share-modal';
import '@buddynext/feed-composer';
import '@buddynext/feed-post-card';

/* ── Continuous-scroll observer (module-level, re-armable) ──────────────────
 * The Load-more control auto-advances the feed when it scrolls near the
 * viewport. It used to rely on data-wp-init re-running on a freshly swapped-in
 * control after each page, but the Interactivity router REUSES the same <a>
 * node across a region swap, so data-wp-init never fired again and auto-scroll
 * stalled after the first automatic load until the member clicked (card
 * 10312822451). A single module-level observer, re-armed by loadMore() after
 * every swap, keeps it going; when the last page renders no control, the
 * re-arm finds nothing and auto-advance stops cleanly. */
const LOAD_MORE_SELECTOR = '#bn-load-more .bn-load-more__btn';
let bnLoadMoreObserver = null;
let bnLoadMoreFiring   = false;

/* ── Prefetch the next page (card 10171389945) ─────────────────────────────
 * Load more swaps in the server render of ?shown=N; its cost is the render
 * (0.5-0.9s), not the bytes (about 90-110 KB gzipped). Appending only the new
 * cards is not possible: a card is an island the API hydrates at first paint,
 * and the router replaces a region, never adds to one. So the router fetches
 * the next URL while the button is still a few screens away and the click
 * swaps from its cache. Once per URL; skipped on Save-Data or 2G. The copy is
 * stale, and loadMore() refetches, when it is older than BN_PREFETCH_TTL, after
 * any click or form change in the feed, or after a navigation: so a reaction
 * made meanwhile is never rolled back, and a reader who lingers gets current counts. */
const BN_PREFETCH_TTL = 60000;
const bnPrefetched = new Map(); // href => { at: Date.now(), html: Promise<string> }.
const FEED_REGION = 'buddynext/feed';
let bnPrefetchObserver = null;

function bnPrefetchFresh( href ) {
	return bnPrefetched.has( href ) && Date.now() - bnPrefetched.get( href ).at < BN_PREFETCH_TTL;
}

function bnPrefetchHref( el ) {
	return el && el.href ? el.href.split( '#' )[ 0 ] : '';
}

function bnArmPrefetch() {
	if ( bnPrefetchObserver ) {
		bnPrefetchObserver.disconnect();
	}
	const conn = navigator.connection;
	if ( typeof window.IntersectionObserver !== 'function' || ( conn && ( conn.saveData || /2g/.test( conn.effectiveType || '' ) ) ) ) {
		return;
	}
	const el = document.querySelector( LOAD_MORE_SELECTOR );
	const href = bnPrefetchHref( el );
	if ( ! href || bnPrefetchFresh( href ) ) {
		return;
	}
	bnPrefetchObserver = new window.IntersectionObserver(
		( entries ) => {
			if ( ! entries.some( ( e ) => e.isIntersecting ) || bnPrefetchFresh( href ) ) {
				return;
			}
			bnPrefetchObserver.disconnect();
			const html = bnFetchPage( href, FEED_REGION );
			bnPrefetched.set( href, { at: Date.now(), html } );
			html.catch( () => bnPrefetched.delete( href ) );
		},
		{ rootMargin: '2000px 0px' }
	);
	bnPrefetchObserver.observe( el );
}

// Anything the member does in the feed after a prefetch may change what the server renders.
[ 'click', 'change', 'submit' ].forEach( ( type ) => document.addEventListener( type, ( event ) => {
	if ( event.target.closest && ! event.target.closest( LOAD_MORE_SELECTOR ) && event.target.closest( '[data-wp-router-region="buddynext/feed"]' ) ) {
		bnPrefetched.clear();
	}
}, true ) );
document.addEventListener( 'buddynext:navigated', () => bnPrefetched.clear() );

function bnArmLoadMore() {
	bnArmPrefetch();
	if ( typeof window.IntersectionObserver !== 'function' ) {
		return; // No observer support: the link still works as a click.
	}
	// Honour reduced-motion by leaving auto-advance off — an unexpected stream of
	// new content is exactly the motion that setting asks us not to start.
	if ( window.matchMedia && window.matchMedia( '(prefers-reduced-motion: reduce)' ).matches ) {
		return;
	}
	// Only the growing "Load more" (#bn-load-more). Past the six-page ceiling the
	// control is a plain "Older posts" link with the same button class; it starts a
	// fresh page, so it must wait for a click. Auto-clicking it reloaded the feed
	// under a member who was just scrolling and threw away the posts they had read.
	const el = document.querySelector( LOAD_MORE_SELECTOR );
	if ( bnLoadMoreObserver ) {
		bnLoadMoreObserver.disconnect();
	}
	if ( ! el ) {
		return; // No control (last page reached): nothing left to auto-load.
	}
	bnLoadMoreFiring   = false;
	bnLoadMoreObserver = new window.IntersectionObserver(
		( entries ) => {
			if ( bnLoadMoreFiring || ! entries.some( ( e ) => e.isIntersecting ) ) {
				return;
			}
			const cur = document.querySelector( LOAD_MORE_SELECTOR );
			if ( ! cur || ! cur.isConnected ) {
				bnLoadMoreObserver.disconnect();
				return;
			}
			// Guard against a second fetch while one swap is in flight; loadMore()
			// re-arms after it settles. rootMargin fetches a screen early.
			bnLoadMoreFiring = true;
			bnLoadMoreObserver.disconnect();
			cur.click();
		},
		{ rootMargin: '600px 0px' }
	);
	bnLoadMoreObserver.observe( el );
}

/* -- i18n -------------------------------------------------------------- */
/* t(), fmt() and the shared i18n table now live in ./shared.js so every split
 * store file (tabs.js, share-modal.js, …) reads one instance. The dictionary is
 * still read once from the buddynext/feed state below and handed to setI18N(). */

// The post-card `openShare` dispatches a `bn-open-share-modal` document event;
// the share-modal store receives it via its `data-wp-on-document--` directive
// (actions.receiveOpen), which runs inside the store so it can write the LIVE
// context. (A plain document listener here could only mutate the inert
// data-wp-context attribute, leaving the reactive store's postId at 0.)

/* ── Explore facet chips + search bar (buddynext/feed namespace) ──────────
 *
 * The explore template binds chips to actions.setFilter and the search input
 * to actions.onSearch under the buddynext/feed namespace. These wire facet
 * clicks to the search results page so chips actually filter, and the search
 * input routes to the search results page on submit.
 *
 * URLs come from the server-injected state (AssetService::i18n_feed) so
 * renamed hub slugs are honoured; the default-slug literal is only the
 * fallback for a stale cached state.
 */
const bnFeedUrl = ( key, fallbackPath ) => {
	const urls = feedStore.state && feedStore.state.urls;
	return ( urls && urls[ key ] ) || window.location.origin + fallbackPath;
};

const feedStore = store( 'buddynext/feed', {
	state: {
		get guestBannerDismissed() {
			try { return !! getContext().guestBannerDismissed; } catch ( _e ) { return false; }
		},
	},
	actions: {
		/**
		 * Load the next page of the feed WITHOUT a page load, and with every card alive.
		 *
		 * A post card is an Interactivity island, and the API only hydrates islands present
		 * at first paint — so the old infinite scroll, which injected the next page's cards,
		 * left every card past the first screen inert: React, Comment, Share and Save all
		 * did nothing, silently, for the rest of the session.
		 *
		 * The Interactivity Router is the one thing that CAN hydrate: it fetches a URL and
		 * swaps the matching data-wp-router-region, hydrating what it swapped. So this
		 * follows the link's own href (?shown=N — the cumulative server render) and lets the
		 * router replace the feed region. One PHP renderer, no injected HTML, no dead cards.
		 *
		 * Mirrors the shell's navigate action, including the modified-click bail-outs so a
		 * middle-click or cmd-click still opens a normal tab. Any failure falls through to
		 * the browser's own navigation, because the control is a real <a href> — the same
		 * progressive-enhancement contract the rest of the shell uses.
		 *
		 * @param {MouseEvent} event Click on the Load-more link.
		 */
		loadMore: withSyncEvent( function* ( event ) {
			const link = event && event.target ? event.target.closest( 'a[href]' ) : null;
			if ( ! link || ! link.href ) {
				return;
			}
			// Let the browser handle anything that is not a plain left-click, and anything
			// pointing off-site — same rules as the shell navigate action.
			if (
				event.ctrlKey ||
				event.metaKey ||
				event.shiftKey ||
				event.altKey ||
				event.button !== 0 ||
				link.target === '_blank' ||
				link.origin !== window.location.origin
			) {
				return;
			}

			event.preventDefault();

			// Drop the #bn-load-more fragment. It exists for the no-JS path, where a full
			// page load would otherwise drop the member at the top of the feed; on the
			// router path nothing moves, so honouring the anchor would yank them from where
			// they were reading down to the button. Keeping position is the whole point.
			const href = link.href.split( '#' )[ 0 ];

			// Where the member is reading. A region swap is not a navigation, so nothing
			// SHOULD move — but the swap replaces the focused Load-more button, and the
			// browser scrolls the re-created element into view, which lands them at the
			// bottom of the newly-loaded batch with 15 unseen cards above. Measured: 1200 ->
			// 4165. Restore the offset so new posts simply appear below them, which is what
			// continuous scrolling feels like everywhere else.
			const scrollY = window.scrollY;

			try {
				const router = yield import( '@wordpress/interactivity-router' );
				// The prefetched copy only while it is still fresh (see bnArmPrefetch()).
				link.setAttribute( 'aria-busy', 'true' );
				const html = yield bnPrefetchFresh( href ) ? bnPrefetched.get( href ).html : bnFetchPage( href, FEED_REGION );
				yield router.actions.navigate( href, { force: true, html } );
				link.removeAttribute( 'aria-busy' ); // The router can keep this node.

				// After the swap, and again on the next frame: the router settles focus and
				// the browser can adjust once more after layout.
				window.scrollTo( 0, scrollY );
				window.requestAnimationFrame( () => window.scrollTo( 0, scrollY ) );

				// Same signal a shell navigation emits, so anything that re-initialises on
				// navigation (nav chevrons, shell offsets) also runs after a feed swap.
				document.dispatchEvent(
					new CustomEvent( 'buddynext:navigated', { detail: { href } } )
				);

				// Re-arm continuous scroll on the swapped-in control (the router reuses
				// the same node, so its data-wp-init does not fire again). On the last
				// page there is no control and bnArmLoadMore() stops cleanly. Deferred a
				// frame so it observes the settled post-swap layout. (Card 10312822451.)
				window.requestAnimationFrame( () => bnArmLoadMore() );
			} catch ( _e ) {
				// Router unavailable or the swap failed — do what the link would have done.
				window.location.href = href;
			}
		} ),

		/**
		 * Turn the Load-more control into continuous scroll.
		 *
		 * Bound with data-wp-init on the control, so it arrives with every region swap —
		 * including the swapped-in copy, which is what keeps the behaviour going page after
		 * page without re-registering anything by hand.
		 *
		 * Every mainstream network scrolls rather than asking you to click, so the click is
		 * the fallback, not the design. The link stays real and keyboard-reachable: a member
		 * on a keyboard, or with the observer unsupported, still has a focusable control.
		 *
		 * `rootMargin` starts the fetch a screen early so the next cards are usually there
		 * before the reader arrives. A guard flag stops a second fetch while one is in
		 * flight — the sentinel can stay intersecting across the swap.
		 */
		initLoadMore() {
			// First paint arms the module-level observer; loadMore() re-arms it after
			// each region swap (the router reuses this node, so data-wp-init does not
			// run again). See bnArmLoadMore().
			bnArmLoadMore();
		},

		setFilter: withSyncEvent( function ( event ) {
			if ( event && event.preventDefault ) { event.preventDefault(); }
			const ctx    = getContext();
			const target = event && event.target ? event.target.closest( '[data-filter]' ) : null;
			const filter = target ? target.getAttribute( 'data-filter' ) : '';
			if ( ! filter ) { return; }

			// Hashtag chip — go straight to that hashtag's feed page.
			if ( filter.indexOf( 'tag:' ) === 0 ) {
				const slug = filter.slice( 4 );
				if ( ! slug ) { return; }
				window.location.href = bnFeedUrl( 'hashtagBase', '/activity/hashtag/' ) + encodeURIComponent( slug ) + '/';
				return;
			}

			// People and Spaces have fully-featured directories (search, sort,
			// pagination). Send those chips there rather than routing to an empty
			// search facet. The URLs are resolved server-side into the context so
			// custom hub slugs are honoured.
			if ( 'people' === filter || 'members' === filter ) {
				if ( ctx && ctx.peopleUrl ) { window.location.href = ctx.peopleUrl; }
				return;
			}
			if ( 'spaces' === filter ) {
				if ( ctx && ctx.spacesUrl ) { window.location.href = ctx.spacesUrl; }
				return;
			}

			// Post-grid facets (all / posts / media) stay on the explore page and
			// reload it with ?filter= so the server-rendered grid stays the single
			// source of truth (see docs/specs/UI-CONTRACT.md). 'all' clears the
			// facet. Legacy ?type=/?q= params are dropped so no stale search state
			// leaks onto the explore URL.
			const url = new URL( window.location.href );
			url.searchParams.delete( 'cursor' );
			url.searchParams.delete( 'type' );
			url.searchParams.delete( 'q' );
			if ( 'all' === filter ) {
				url.searchParams.delete( 'filter' );
			} else {
				url.searchParams.set( 'filter', filter );
			}
			window.location.href = url.toString();
		} ),

		/**
		 * Submit the explore search input as a unified search query.
		 *
		 * Debounced; triggers only on Enter to avoid jumping away on every
		 * keystroke. Empty queries are ignored.
		 */
		onSearch( event ) {
			// Only act on Enter to keep typing fluid.
			const ev = event;
			const isInput = ev && ev.target && ev.target.tagName === 'INPUT';
			if ( ! isInput ) { return; }
			if ( ev.type === 'input' || ev.type === 'change' ) {
				// Stash on context for reactive use; do not navigate yet.
				try { getContext().query = ev.target.value || ''; } catch ( _e ) {}
				return;
			}
			if ( ev.type === 'keydown' && ev.key !== 'Enter' ) { return; }

			const q = ( ev.target.value || '' ).trim();
			if ( '' === q ) { return; }

			const target_url = new URL( bnFeedUrl( 'search', '/activity/search/' ) );
			target_url.searchParams.set( 'q', q );
			window.location.href = target_url.toString();
		},

		/**
		 * Dismiss the guest join banner for the rest of the session.
		 *
		 * Persisted in sessionStorage so the banner stays hidden across page
		 * loads until the browsing session ends (re-shows in a new session).
		 */
		dismissGuestBanner: withSyncEvent( function ( event ) {
			if ( event && event.preventDefault ) { event.preventDefault(); }
			try {
				getContext().guestBannerDismissed = true;
				window.sessionStorage.setItem( 'bnGuestBannerDismissed', '1' );
			} catch ( _e ) {}
		} ),
	},
	callbacks: {
		/**
		 * Restore a prior dismissal on load so the banner does not flash back
		 * after a navigation within the same session.
		 */
		initGuestBanner() {
			try {
				if ( '1' === window.sessionStorage.getItem( 'bnGuestBannerDismissed' ) ) {
					getContext().guestBannerDismissed = true;
				}
			} catch ( _e ) {}
		},
	},
} );

// The server merges the injected dictionary into this namespace's state; read
// it once here so every store + vanilla-DOM builder in this file shares one
// translated table.
setI18N( ( feedStore && feedStore.state && feedStore.state.i18n ) || {} );
setTz( ( feedStore && feedStore.state && feedStore.state.tz ) || {} );

/* ── Wire Enter-to-search on the explore search input ─────────────────── */

function initExploreSearch() {
	const input = document.getElementById( 'bn-explore-search-input' );
	if ( ! input || input.dataset.bnSearchWired ) { return; }
	input.dataset.bnSearchWired = '1';
	input.addEventListener( 'keydown', ( e ) => {
		if ( e.key !== 'Enter' ) { return; }
		e.preventDefault();
		const q = ( input.value || '' ).trim();
		if ( '' === q ) { return; }
		const target_url = new URL( bnFeedUrl( 'search', '/activity/search/' ) );
		target_url.searchParams.set( 'q', q );
		window.location.href = target_url.toString();
	} );
}

onNavReady( initExploreSearch );

/*
   Composer enhancements — char counter, image drag-drop, and @ / # typeahead.
   Bound via onNavReady (Flavor A) so every page that ships the post-composer
   partial gets these features on initial load AND after a client-side
   navigation. Per-textarea dataset.bnEnhanced keeps re-runs idempotent.
   ---------------------------------------------------------------- */
const COMPOSER_CHAR_MAX = 5000;

function initComposerEnhancements() {
	const composers = document.querySelectorAll( '[data-wp-interactive="buddynext/post-composer"]' );
	composers.forEach( ( el ) => {
		const textarea = el.querySelector( '.bn-composer__prompt' );
		if ( ! textarea || textarea.dataset.bnEnhanced ) {
			return;
		}
		textarea.dataset.bnEnhanced = '1';

		attachCharCounter( textarea );
		attachImageDragDrop( textarea, el );
		attachMentionHashtagTypeahead( textarea );

		// Size the field to any content already present (a restored draft or a
		// share/@mention prefill lands without firing an input event).
		autoResizeTextarea( textarea );
	} );

	// Comment forms — pick up the @ / # typeahead and char counter
	// (cap at 1000 chars for replies; matches Twitter/LinkedIn norms).
	// New comment forms are appended by the JS itself when a thread
	// opens, so this runs at init *and* via a mutation observer.
	enhanceCommentForms();
}

function enhanceCommentForms( root ) {
	const scope = root || document;
	const inputs = scope.querySelectorAll( '.bn-comment-form__input' );
	inputs.forEach( ( textarea ) => {
		if ( textarea.dataset.bnEnhanced ) { return; }
		textarea.dataset.bnEnhanced = '1';
		// 1000-char cap is a separate constant from the post composer's 5000;
		// override the global by passing the desired max via a data attr.
		textarea.dataset.bnCharMax = '1000';
		attachCharCounter( textarea );
		attachMentionHashtagTypeahead( textarea );
		// Grow the field with its content (up to the CSS max-height, then it scrolls
		// internally) so a multi-line comment is fully visible, the way the post
		// composer's textarea does — it was never wired here, so the comment box stayed
		// one row and clipped/scrolled longer comments.
		textarea.addEventListener( 'input', () => autoResizeTextarea( textarea ) );
		autoResizeTextarea( textarea );
	} );
}

// Other boxes whose text is saved with @mentions and #hashtags, built by
// post-card.js when the member opens them: the post edit form and the reply
// to a comment. They take the typeahead only; the comment box's counter and
// auto-grow are not theirs (card 10470038669).
const TYPEAHEAD_FIELDS = '.bn-post-card__edit-input, .bn-comment__reply-input';

function enhanceTypeaheadFields( root ) {
	( root || document ).querySelectorAll( TYPEAHEAD_FIELDS ).forEach( ( textarea ) => {
		if ( textarea.dataset.bnTypeahead ) { return; }
		textarea.dataset.bnTypeahead = '1';
		attachMentionHashtagTypeahead( textarea );
	} );
}

// Comment forms, post edit forms and reply forms appear after the initial DOM
// (thread opens, Edit or Reply clicked). Watch the body and enhance any that land.
if ( typeof MutationObserver !== 'undefined' && typeof document !== 'undefined' ) {
	const cmtObserver = new MutationObserver( ( mutations ) => {
		mutations.forEach( ( m ) => {
			m.addedNodes.forEach( ( n ) => {
				if ( n.nodeType !== 1 || ! n.querySelectorAll ) { return; }
				// The parent, so a textarea added on its own is found as well.
				const scope = n.parentElement || n;
				enhanceCommentForms( scope );
				enhanceTypeaheadFields( scope );
			} );
		} );
	} );
	if ( document.body ) {
		cmtObserver.observe( document.body, { childList: true, subtree: true } );
	} else {
		document.addEventListener( 'DOMContentLoaded', () => cmtObserver.observe( document.body, { childList: true, subtree: true } ) );
	}
}

function attachCharCounter( textarea ) {
	const max = parseInt( textarea.dataset.bnCharMax, 10 ) || COMPOSER_CHAR_MAX;
	// Prefer a slot the template owns (composer toolbar) so the counter
	// renders inline next to Share instead of stealing its own row.
	const root = textarea.closest( '.bn-composer, .bn-comment-form' ) || textarea.parentElement;
	let counter = root ? root.querySelector( '.bn-composer__char-counter-slot, .bn-comment-form__char-counter-slot' ) : null;
	if ( ! counter ) {
		counter = document.createElement( 'span' );
		counter.className = 'bn-composer__char-counter';
		counter.setAttribute( 'aria-live', 'polite' );
		textarea.insertAdjacentElement( 'afterend', counter );
	}

	const update = () => {
		const len = ( textarea.value || '' ).length;
		// Nothing typed yet -> render nothing. update() runs once on attach, so the
		// counter used to read "0 / 1000" before the member had touched the field:
		// noise in the composer toolbar, and on the comment form a permanently
		// non-empty element that the :empty rule could never hide, stealing width
		// from the input it sits beside.
		counter.textContent = len ? `${ len } / ${ max }` : '';
		counter.dataset.state = len > max
			? 'over'
			: ( len > max * 0.9 ? 'near' : 'ok' );
	};
	textarea.addEventListener( 'input', update );
	update();
}

function attachImageDragDrop( textarea, composerEl ) {
	let depth = 0;
	const dropZone = textarea.closest( '.bn-composer, .bn-composer__inner' ) || textarea;
	const setActive = ( on ) => dropZone.classList.toggle( 'bn-composer--dragover', on );

	dropZone.addEventListener( 'dragenter', ( e ) => {
		if ( ! e.dataTransfer || ! Array.from( e.dataTransfer.items || [] ).some( i => i.kind === 'file' ) ) {
			return;
		}
		depth++;
		setActive( true );
	} );
	dropZone.addEventListener( 'dragleave', () => {
		depth = Math.max( 0, depth - 1 );
		if ( depth === 0 ) { setActive( false ); }
	} );
	dropZone.addEventListener( 'dragover', ( e ) => {
		if ( e.dataTransfer && Array.from( e.dataTransfer.items || [] ).some( i => i.kind === 'file' ) ) {
			e.preventDefault();
		}
	} );
	dropZone.addEventListener( 'drop', ( e ) => {
		depth = 0;
		setActive( false );
		if ( ! e.dataTransfer ) { return; }
		const files = Array.from( e.dataTransfer.files || [] ).filter( f => f.type.startsWith( 'image/' ) );
		if ( files.length === 0 ) { return; }
		e.preventDefault();
		// Find the existing file input the composer uses for the Image button
		// and inject the dropped files so the existing upload pipeline picks
		// them up. Composer JS listens to the input's change event.
		const fileInput = composerEl.querySelector( 'input[type="file"]' );
		if ( ! fileInput ) { return; }
		const dt = new DataTransfer();
		files.forEach( f => dt.items.add( f ) );
		fileInput.files = dt.files;
		fileInput.dispatchEvent( new Event( 'change', { bubbles: true } ) );
	} );

	// Image paste — same target, paste from clipboard.
	textarea.addEventListener( 'paste', ( e ) => {
		const items = e.clipboardData?.items;
		if ( ! items ) { return; }
		const imageItems = Array.from( items ).filter( i => i.kind === 'file' && i.type.startsWith( 'image/' ) );
		if ( imageItems.length === 0 ) { return; }
		const fileInput = composerEl.querySelector( 'input[type="file"]' );
		if ( ! fileInput ) { return; }
		const dt = new DataTransfer();
		imageItems.forEach( i => {
			const f = i.getAsFile();
			if ( f ) { dt.items.add( f ); }
		} );
		if ( dt.files.length === 0 ) { return; }
		e.preventDefault();
		fileInput.files = dt.files;
		fileInput.dispatchEvent( new Event( 'change', { bubbles: true } ) );
	} );
}

/* @ + # typeahead — minimal autocomplete dropdown. Fires when the cursor
   sits inside an unterminated @foo or #bar token at least 2 chars long.
   Uses the existing /search?type=members and /hashtags/autocomplete REST
   endpoints, both already permission_callback=__return_true. */
function attachMentionHashtagTypeahead( textarea ) {
	let dropdown = null;
	let activeIndex = 0;
	let suggestions = [];
	let activeKind = null; // '@' or '#'
	let activeStart = -1;
	let activeToken = '';
	let fetchAbort = null;
	let suggestTimer = null;
	const SUGGEST_DEBOUNCE_MS = 200;

	// Closing also cancels the pending lookup: the token it was for is gone, so a
	// late answer must not reopen the list (a pick from it inserted "null").
	const closeDropdown = () => {
		clearTimeout( suggestTimer );
		if ( fetchAbort ) {
			fetchAbort.abort();
			fetchAbort = null;
		}
		if ( dropdown ) {
			dropdown.remove();
			dropdown = null;
		}
		suggestions = [];
		activeKind = null;
		activeStart = -1;
		activeToken = '';
	};

	/**
	 * Put the suggestion list under the CARET, the way X and LinkedIn do.
	 *
	 * The list is absolutely positioned inside .bn-composer__input and carried no
	 * `top` at all, so it landed at the container's origin - which is the
	 * textarea's first line. Typing "Testing hashtag autocomplete #des" dropped
	 * the "#design" suggestion straight over the words being written, leaving
	 * "lete #des" visible beside it. Nothing was wrong with the text; it was
	 * covered. That is what got reported as garbled output.
	 *
	 * A textarea exposes no caret geometry, so the position is measured with the
	 * standard mirror technique: a hidden div that copies the textarea's box and
	 * type metrics, filled with the text up to the trigger character, with a
	 * marker span at the end to read off. Measured rather than declared in CSS
	 * because the composer auto-grows and wraps - any fixed offset is right at
	 * one height and one line count only.
	 *
	 * @return {void}
	 */
	const positionAtCaret = () => {
		if ( ! dropdown ) {
			return;
		}

		const cs     = window.getComputedStyle( textarea );
		const mirror = document.createElement( 'div' );

		// Copy every property that affects where a glyph lands.
		[
			'boxSizing', 'width', 'paddingTop', 'paddingRight', 'paddingBottom', 'paddingLeft',
			'borderTopWidth', 'borderRightWidth', 'borderBottomWidth', 'borderLeftWidth',
			'fontFamily', 'fontSize', 'fontWeight', 'fontStyle', 'letterSpacing',
			'lineHeight', 'textTransform', 'wordSpacing', 'textIndent', 'whiteSpace', 'wordWrap',
		].forEach( ( prop ) => {
			mirror.style[ prop ] = cs[ prop ];
		} );

		mirror.style.position   = 'absolute';
		mirror.style.visibility = 'hidden';
		mirror.style.whiteSpace = 'pre-wrap';
		mirror.style.wordWrap   = 'break-word';
		mirror.style.top        = '0';
		mirror.style.left       = '0';

		// Text up to the trigger character, then a zero-width marker to measure.
		const upto   = textarea.value.slice( 0, activeStart >= 0 ? activeStart : textarea.selectionStart );
		const marker = document.createElement( 'span' );

		mirror.textContent = upto;
		marker.textContent = '\u200b';
		mirror.appendChild( marker );
		textarea.parentElement.appendChild( mirror );

		const lineHeight = parseFloat( cs.lineHeight ) || ( parseFloat( cs.fontSize ) * 1.4 );

		// Measured as a DIFFERENCE of bounding rects, not with offsetTop: the
		// composer's input wrapper is position:static, so offsetTop on the marker
		// resolves against a further-up ancestor and silently double-counts the
		// mirror's own origin - which pinned the list near the top of the box
		// however far down the caret actually was.
		const mirrorRect = mirror.getBoundingClientRect();
		const markerRect = marker.getBoundingClientRect();
		const caretTop   = markerRect.top - mirrorRect.top;
		const caretLeft  = markerRect.left - mirrorRect.left;

		mirror.remove();

		// One line below the caret, and never left of the textarea.
		let top  = textarea.offsetTop + caretTop - textarea.scrollTop + lineHeight;
		let left = textarea.offsetLeft + caretLeft;

		// Keep the whole list inside the composer rather than letting it hang off
		// the right edge on a caret near the end of a long line.
		const containerWidth = textarea.parentElement.clientWidth;
		const listWidth      = dropdown.offsetWidth || 220;
		if ( left + listWidth > containerWidth ) {
			left = Math.max( 0, containerWidth - listWidth );
		}

		// If the caret sits low enough that the list would overflow the composer,
		// flip it above the caret line instead of pushing the page taller.
		const listHeight = dropdown.offsetHeight || 0;
		const spaceBelow = ( textarea.offsetTop + textarea.offsetHeight ) - ( top - textarea.offsetTop );
		if ( listHeight > 0 && spaceBelow < listHeight && top - lineHeight - listHeight > 0 ) {
			top = top - lineHeight - listHeight;
		}

		// Never cover the field's own buttons. The comment editor is a two-line
		// box with its Save and Cancel icons right under it, so the list opened
		// over Save and stayed there until Esc: the member could not save the
		// edit they were making. When the list would overlap a button of the same
		// form, open it above the caret line instead, as long as that stays on
		// screen (the list is an overlay, so it may extend above the box).
		// With no room above (the field at the top of the viewport), drop it
		// below the buttons it would have covered instead.
		const op = dropdown.offsetParent;
		if ( op && listHeight > 0 ) {
			const base    = op.getBoundingClientRect();
			const box     = {
				top: base.top + top,
				bottom: base.top + top + listHeight,
				left: base.left + left,
				right: base.left + left + listWidth,
			};
			const owner   = textarea.closest( 'form' ) || textarea.parentElement;
			const covered = Array.from( owner.querySelectorAll( 'button' ) )
				.filter( ( b ) => ! dropdown.contains( b ) )
				.map( ( b ) => b.getBoundingClientRect() )
				.filter( ( r ) => r.width > 0 && r.top < box.bottom && r.bottom > box.top && r.left < box.right && r.right > box.left );
			if ( covered.length ) {
				const above = top - lineHeight - listHeight;
				top = base.top + above >= 0
					? above
					: Math.max( ...covered.map( ( r ) => r.bottom ) ) - base.top + 4;
			}
		}

		dropdown.style.top  = Math.round( top ) + 'px';
		dropdown.style.left = Math.round( left ) + 'px';
	};

	const renderDropdown = () => {
		if ( ! dropdown ) {
			dropdown = document.createElement( 'div' );
			dropdown.className = 'bn-composer__typeahead';
			dropdown.setAttribute( 'role', 'listbox' );
			textarea.parentElement.appendChild( dropdown );
		}
		// s.label / s.handle are user-controlled (member display name + login,
		// or hashtag) so they MUST be HTML-escaped before going into innerHTML —
		// otherwise a name like `<img src=x onerror=...>` would execute in the
		// typeahead of anyone who @-mentions that member (stored XSS). avatar is a
		// WP avatar URL but is escaped for the attribute context too.
		const isMember = '@' === activeKind;
		dropdown.innerHTML = suggestions.map( ( s, i ) => {
			const avatarHtml = isMember && s.avatar
				? `<img class="bn-composer__typeahead-avatar" src="${ escapeHtml( s.avatar ) }" alt="" width="28" height="28" loading="lazy">`
				: '';
			const handleHtml = isMember && s.handle
				? `<span class="bn-composer__typeahead-handle">@${ escapeHtml( s.handle ) }</span>`
				: '';
			// Hashtags keep the "#" prefix on the name; members lead with the
			// display name (the handle shows on its own line below).
			const namePrefix = isMember ? '' : escapeHtml( activeKind );

			// Show what has been TYPED in normal weight and the remainder in bold,
			// the way X does it: the eye lands on the part it is about to gain
			// rather than re-reading the part it just wrote. Falls back to the
			// plain label when the match is not a prefix (a fuzzy or mid-word hit),
			// so nothing is emphasised misleadingly.
			const typed  = activeToken || '';
			const label  = String( s.label );
			const isPre  = typed.length > 0 && label.toLowerCase().startsWith( typed.toLowerCase() );
			const nameHtml = isPre
				? escapeHtml( label.slice( 0, typed.length ) ) +
					'<b class="bn-composer__typeahead-match">' + escapeHtml( label.slice( typed.length ) ) + '</b>'
				: escapeHtml( label );

			return `
			<button type="button" role="option" class="bn-composer__typeahead-item" data-i="${ i }"
					aria-selected="${ i === activeIndex ? 'true' : 'false' }">
				${ avatarHtml }
				<span class="bn-composer__typeahead-text">
					<span class="bn-composer__typeahead-name">${ namePrefix }${ nameHtml }</span>
					${ handleHtml }
				</span>
			</button>
		`;
		} ).join( '' );
		positionAtCaret();

		dropdown.querySelectorAll( '.bn-composer__typeahead-item' ).forEach( ( btn ) => {
			btn.addEventListener( 'mousedown', ( e ) => {
				e.preventDefault();
				selectSuggestion( parseInt( btn.dataset.i, 10 ) );
			} );
		} );
	};

	const selectSuggestion = ( idx ) => {
		const s = suggestions[ idx ];
		if ( ! s || ! activeKind ) { return; }
		const value = textarea.value;
		const cursorPos = textarea.selectionStart;
		const before = value.slice( 0, activeStart );
		const after = value.slice( cursorPos );
		const insertion = activeKind + s.token + ' ';
		textarea.value = before + insertion + after;
		const newPos = ( before + insertion ).length;
		textarea.setSelectionRange( newPos, newPos );
		textarea.dispatchEvent( new Event( 'input', { bubbles: true } ) );
		closeDropdown();
	};

	const fetchSuggestions = async ( kind, query ) => {
		if ( fetchAbort ) { fetchAbort.abort(); }
		fetchAbort = new AbortController();
		const url = kind === '@'
			? `/members?search=${ encodeURIComponent( query ) }&per_page=5`
			: `/hashtags/autocomplete?q=${ encodeURIComponent( query ) }&limit=5`;
		try {
			const r = await restFetch( url, { signal: fetchAbort.signal, toastOnError: false } );
			const data = r.data;
			if ( kind === '@' ) {
				const items = Array.isArray( data.items ) ? data.items : [];
				return items.slice( 0, 5 ).map( ( m ) => {
					const handle = m.handle || m.user_login || m.username || '';
					return {
						token:  handle,
						label:  m.display_name || handle,
						handle,
						avatar: m.avatar_url || '',
					};
				} ).filter( s => s.token );
			}
			const items = Array.isArray( data ) ? data : ( data.items || [] );
			return items.slice( 0, 5 ).map( ( h ) => ( {
				token:  h.slug || h.name || '',
				label:  h.slug || h.name || '',
				handle: '',
				avatar: '',
			} ) ).filter( s => s.token );
		} catch ( _e ) {
			return [];
		}
	};

	// Where a handle ends. Injected from \BuddyNext\Profile\Handle::CHARSET so this
	// walk and the PHP mention parsers share ONE definition — a local copy that
	// drifted would let the composer offer a mention the server cannot resolve.
	// The literal is only a fallback for a page that rendered without state.
	const handleChars = new RegExp(
		'[' + ( ( feedStore.state && feedStore.state.handleCharset ) || 'a-zA-Z0-9_-' ) + ']'
	);

	textarea.addEventListener( 'input', () => {
		const value = textarea.value;
		const cursorPos = textarea.selectionStart;
		// Walk back from the cursor to find an unterminated @ or # token.
		let i = cursorPos - 1;
		while ( i >= 0 && handleChars.test( value[ i ] ) ) { i--; }
		// Token-detection runs synchronously so the dropdown closes instantly when
		// there is no active token; only the network search is debounced.
		const bail = closeDropdown;
		if ( i < 0 ) { bail(); return; }
		const trigger = value[ i ];
		if ( trigger !== '@' && trigger !== '#' ) { bail(); return; }
		// Boundary: the char before the trigger must not be word-like.
		if ( i > 0 && /[a-zA-Z0-9_]/.test( value[ i - 1 ] ) ) { bail(); return; }
		const token = value.slice( i + 1, cursorPos );
		if ( token.length < 2 ) { bail(); return; }
		activeKind = trigger;
		activeStart = i;
		activeToken = token;
		// Debounce the suggestion fetch so a fast typist fires one request after a
		// short pause instead of one per keystroke (the in-flight request is also
		// aborted in fetchSuggestions). ~200ms is below the perceptible-lag bar.
		clearTimeout( suggestTimer );
		suggestTimer = setTimeout( async () => {
			const results = await fetchSuggestions( trigger, token );
			// Answer for a token the member has since changed or ended: drop it.
			if ( activeKind !== trigger || activeStart !== i || activeToken !== token ) { return; }
			if ( results.length === 0 ) { closeDropdown(); return; }
			suggestions = results;
			activeIndex = 0;
			renderDropdown();
		}, SUGGEST_DEBOUNCE_MS );
	} );

	textarea.addEventListener( 'keydown', ( e ) => {
		if ( ! dropdown || suggestions.length === 0 ) { return; }
		if ( e.key === 'ArrowDown' ) {
			e.preventDefault();
			activeIndex = ( activeIndex + 1 ) % suggestions.length;
			renderDropdown();
		} else if ( e.key === 'ArrowUp' ) {
			e.preventDefault();
			activeIndex = ( activeIndex - 1 + suggestions.length ) % suggestions.length;
			renderDropdown();
		} else if ( e.key === 'Enter' || e.key === 'Tab' ) {
			e.preventDefault();
			selectSuggestion( activeIndex );
		} else if ( e.key === 'Escape' ) {
			closeDropdown();
		}
	} );

	textarea.addEventListener( 'blur', () => setTimeout( closeDropdown, 150 ) );
}

onNavReady( initComposerEnhancements );

/*
   Realtime "new posts" pill — listens for Pro's bn:realtime:post-new
   custom events (fired by buddynext-pro/assets/js/realtime/store.js
   when Soketi delivers a post.new message on the subscribed feed
   channel). Accumulates the count, shows a sticky pill at the top
   of the feed list, and reloads the feed when clicked.

   No-op when no realtime layer is active (the event never fires).
   ---------------------------------------------------------------- */
const POLL_INTERVAL = 60000;

// Ceiling for the pill label. Mirrors FeedService::NEW_COUNT_CAP, which bounds the
// server-side count to CAP + 1 rows — so a value above this means "at least this
// many", and printing the raw number would be both meaningless and a lie about
// precision we deliberately stopped paying for.
const BN_PILL_CAP = 99;

// Per-page state for the pill. Re-seeded on every (re-)init so the once-bound
// document listeners always read the freshly-swapped feed / watermark / nonce.
const bnPill = {
	spaceId:   0, // non-zero on a Space page: the poll counts that Space's own posts.
	feed:      null,
	pill:      null,
	pendingIds: new Set(),
	watermark: 0,
	// The watermark the page rendered with. `watermark` moves on with every
	// poll; the posts to show on a click are the ones above THIS id.
	baseWatermark: 0,
	// Newest id a click already put on the page. The watermark the server printed
	// sits outside the swapped region, so it is older than this after a swap.
	shownUpTo: 0,
	filter:    'for-you',
	restUrl:   '',
	restNonce: '',
	pollTimer: null,
	enabled:   true,
	pollMs:    POLL_INTERVAL,
	realtimeActive: false,
};

function bnPillRender() {
	if ( bnPill.pendingIds.size === 0 ) {
		if ( bnPill.pill ) { bnPill.pill.remove(); bnPill.pill = null; }
		return;
	}
	if ( ! bnPill.feed ) { return; }
	if ( ! bnPill.pill ) {
		const pill = document.createElement( 'button' );
		pill.type = 'button';
		pill.className = 'bn-feed-new-pill';
		pill.setAttribute( 'role', 'status' );
		pill.setAttribute( 'aria-live', 'polite' );
		pill.addEventListener( 'click', bnPillShowNew );
		bnPill.feed.parentElement.insertBefore( pill, bnPill.feed );
		bnPill.pill = pill;
	}
	// Cap the label. Nobody acts on "3,412 new posts" differently than on "99+" —
	// a raw four-digit count is noise, and it makes a healthy community read as
	// overwhelming rather than alive. Every mainstream platform caps this (X:
	// "Show N posts"; Facebook / LinkedIn: just "New posts"). The server counts a
	// bounded window (FeedService::NEW_COUNT_CAP + 1) so anything at or above the
	// ceiling means "at least this many", not "exactly this many".
	const n      = bnPill.pendingIds.size;
	const capped = n > BN_PILL_CAP;

	if ( capped ) {
		bnPill.pill.textContent = fmt( t( 'manyNewPostsCapped', '%d+ new posts: click to show' ), BN_PILL_CAP );
	} else if ( n === 1 ) {
		bnPill.pill.textContent = t( 'oneNewPost', '1 new post: click to show' );
	} else {
		bnPill.pill.textContent = fmt( t( 'manyNewPosts', '%d new posts: click to show' ), n );
	}
}

// Most posts one click places in the list. Mirrors FeedService::NEW_ITEMS_LIMIT.
const BN_PILL_INLINE_MAX = 20;

/*
   Clicking the pill puts the posts it counted at the top of the list.

   It used to reload the page. On For you a reload re-ranks: a post from someone
   the member is not connected to sits below every connection's post, often off
   page one, so the pill said "1 new post", the member clicked, and nothing new
   was there. So the server renders exactly those posts on top (?new_after=).

   Through the router, never injected: a post card is an Interactivity island and
   only the router can hydrate one, see the loadMore action. A long backlog, or any
   failure, is a full page load of the same URL, which draws the same list.
 */
async function bnPillShowNew() {
	const feed = bnPill.feed;
	if ( ! feed || bnPill.spaceId || bnPill.baseWatermark <= 0 || bnPill.pendingIds.size > BN_PILL_INLINE_MAX ) {
		// Back to the first page: a continuation page (?cursor=) has no new posts.
		const top = new URL( window.location.href );
		top.hash  = '';
		top.searchParams.delete( 'cursor' );
		top.searchParams.delete( 'shown' );
		window.location.replace( top.href );
		return;
	}
	const url = new URL( window.location.href );
	url.hash = '';
	url.searchParams.delete( 'cursor' );
	url.searchParams.set( 'filter', bnPill.filter );
	url.searchParams.set( 'new_after', String( bnPill.baseWatermark ) );

	bnPill.shownUpTo = bnPill.watermark;

	// The pill lives inside the router region: out of the DOM before the swap.
	bnPill.pendingIds = new Set();
	bnPillRender();

	if ( ! feed.closest( '[data-wp-router-region]' ) ) {
		window.location.href = url.href;
		return;
	}
	try {
		await bnFeedSwap( url.href );
		// To the top of the page: the new cards start right under the composer.
		window.scrollTo( { top: 0, behavior: window.matchMedia( '(prefers-reduced-motion: reduce)' ).matches ? 'auto' : 'smooth' } );
	} catch ( _e ) {
		window.location.href = url.href;
	}
}

/**
 * Re-render the feed region from `href` through the Interactivity Router.
 *
 * The one way to add cards that work: the router hydrates what it swaps (see the
 * loadMore action). Shared by the new-posts pill and a member's own new post.
 *
 * @param {string} href Same-page URL to render.
 * @return {Promise<void>} Rejects when the router or the fetch fails.
 */
async function bnFeedSwap( href ) {
	const router = await import( '@wordpress/interactivity-router' );
	// force: a cached copy of this URL would not have the post just made.
	await router.actions.navigate( href, { replace: true, force: true, html: await bnFetchPage( href, FEED_REGION ) } );
	bnPill.feed = document.querySelector( '.bn-feed-list' ) || bnPill.feed;
	document.dispatchEvent( new CustomEvent( 'buddynext:navigated', { detail: { href } } ) );
	window.requestAnimationFrame( () => bnArmLoadMore() );
}

/*
   A post or repost the member just made goes on top of the feed they are on,
   with no reload (cards 10553026610, 10171389945). Answers shared.js
   bnShowPosted(): the same URL is rendered again with new_after just below the
   new post, so the home feed puts it first on every filter (the viewer's own
   posts are included there, FeedService::home_feed_new_items); the profile and
   Space feeds are newest first, so it is first there anyway. The scroll position
   is kept, as Load more keeps it.

   Left unanswered (the caller then reloads): a page with no feed region (a
   single post, a page without the feed, buddynext_feed_client_pagination off).
   A continuation page (?cursor=, past six pages of Load more) is not where the
   new post is, so that one case goes back to the first page, at the top.
 */
function bnShowPosted( event ) {
	const detail = event.detail || {};
	const id     = Number( detail.postId ) || 0;
	if ( id <= 0 || ! document.querySelector( '[data-wp-router-region="buddynext/feed"]' ) ) {
		return;
	}
	event.preventDefault();

	const url = new URL( window.location.href );
	url.hash  = '';
	// Narrowed to one partner's cards, the feed would not hold the new post: back to everything.
	url.searchParams.delete( 'card_type' );
	const deep = url.searchParams.has( 'cursor' );
	if ( deep ) {
		url.searchParams.delete( 'cursor' );
		url.searchParams.delete( 'shown' );
	}
	// Keep what an earlier post or pill click already put on top: take the lower line.
	const prev = Number( url.searchParams.get( 'new_after' ) ) || 0;
	url.searchParams.set( 'new_after', String( prev > 0 ? Math.min( prev, id - 1 ) : id - 1 ) );

	// The confirmation now: the server render of the feed can take a few seconds.
	window.bnToast( detail.message, detail.opts );
	const scrollY = deep ? 0 : window.scrollY;
	bnFeedSwap( url.href ).then(
		() => {
			window.scrollTo( 0, scrollY );
			window.requestAnimationFrame( () => window.scrollTo( 0, scrollY ) );
		},
		() => window.location.reload()
	);
}
document.addEventListener( 'buddynext:posted', bnShowPosted );

// The partner card type this page is narrowed to by the "Show" menu, '' for the mixed feed.
const bnCardType = () => new URL( window.location.href ).searchParams.get( 'card_type' ) || '';

// The "Show" menu (parts/feed-card-filter.php): open the chosen type from its first page.
document.addEventListener( 'change', ( event ) => {
	if ( event.target.id !== 'bn-feed-card-type' ) { return; }
	const url = new URL( window.location.href );
	url.hash  = '';
	[ 'card_type', 'cursor', 'shown', 'new_after' ].forEach( ( arg ) => url.searchParams.delete( arg ) );
	if ( event.target.value ) { url.searchParams.set( 'card_type', event.target.value ); }
	window.location.href = url.href;
} );

async function bnPillPoll() {
	if ( ! bnPill.enabled || document.hidden || ! bnPill.restUrl ) { return; }
	try {
		const url = bnPill.restUrl + '/feed/new-count?after_id=' + encodeURIComponent( bnPill.watermark ) +
			'&filter=' + encodeURIComponent( bnPill.filter ) + ( bnPill.spaceId ? '&space_id=' + encodeURIComponent( bnPill.spaceId ) : '' ) +
			( bnCardType() ? '&card_type=' + encodeURIComponent( bnCardType() ) : '' );
		const res = await restFetch( url, { nonce: bnPill.restNonce || '', toastOnError: false } );
		if ( ! res.ok ) { return; }
		const json = res.data;
		if ( ! json || typeof json.count === 'undefined' ) { return; }
		const fresh = Number( json.count ) || 0;
		const newestId = Number( json.newest_id ) || bnPill.watermark;
		if ( fresh > 0 && newestId > bnPill.watermark ) {
			// Synthesize ids above the watermark so the pill counts the delta
			// without needing the individual ids. The renderer keys off a Set,
			// so distinct synthetic ids are sufficient for an accurate count.
			for ( let i = 1; i <= fresh; i++ ) {
				document.dispatchEvent( new CustomEvent( 'bn:realtime:post-new', {
					detail: { post_id: bnPill.watermark + i, user_id: 0, polled: true },
				} ) );
			}
			bnPill.watermark = newestId;
		}
	} catch ( _e ) {
		// Network failure — retry next tick.
	}
}

function bnPillSchedule() {
	if ( bnPill.pollTimer ) { window.clearTimeout( bnPill.pollTimer ); bnPill.pollTimer = null; }
	// No background poll when the indicator is off, the interval is 0 (disabled
	// via the buddynext_feed_new_count_interval filter), or a realtime layer is
	// already pushing post.new events (Pro websockets) — the poll is redundant then.
	if ( ! bnPill.enabled || bnPill.pollMs <= 0 || bnPill.realtimeActive ) { return; }
	bnPill.pollTimer = window.setTimeout( function () {
		bnPillPoll().finally( bnPillSchedule );
	}, bnPill.pollMs );
}

/*
   Realtime "new posts" pill — listens for Pro's bn:realtime:post-new
   custom events (fired by buddynext-pro/assets/js/realtime/store.js
   when Soketi delivers a post.new message on the subscribed feed
   channel). Accumulates the count, shows a sticky pill at the top
   of the feed list, and reloads the feed when clicked.

   No-op when no realtime layer is active (the event never fires).

   Flavor B hybrid singleton: the document `bn:realtime:post-new` and
   `visibilitychange` listeners install ONCE behind window.__bnPillInited
   (they read the module-level bnPill state, so a swapped feed is covered
   without re-binding). On every (re-)init the per-page state is re-seeded
   and the existing poll timer is cleared before a fresh one is scheduled —
   so a client navigation never stacks a second poll chain or listener.
   ---------------------------------------------------------------- */
function initRealtimeNewPostsPill() {
	const feed = document.querySelector( '.bn-feed-list, .bn-explore-grid, .bn-space-feed-panel[data-bn-space-pill] .bn-sh-feed' );
	// Skip explore — it ranks by engagement, not chrono; a "new post"
	// at the top makes no sense there.
	if ( ! feed || feed.classList.contains( 'bn-explore-grid' ) ) {
		// Tear down any pill carried over from a previous (feed) page.
		if ( bnPill.pollTimer ) { window.clearTimeout( bnPill.pollTimer ); bnPill.pollTimer = null; }
		if ( bnPill.pill ) { bnPill.pill.remove(); bnPill.pill = null; }
		bnPill.feed = null;
		bnPill.pendingIds = new Set();
		return;
	}

	// Re-seed per-page state for the freshly-rendered feed.
	bnPill.feed = feed;
	bnPill.pendingIds = new Set();
	if ( bnPill.pill ) { bnPill.pill.remove(); bnPill.pill = null; }

	// REST root + nonce come from the always-present composer context; the feed
	// page on /activity renders the composer for every logged-in member.
	const composerEl = document.querySelector( '.bn-composer[data-wp-interactive="buddynext/post-composer"]' );
	bnPill.restUrl   = '';
	bnPill.restNonce = '';
	if ( composerEl ) {
		try {
			const cfg = JSON.parse( composerEl.dataset.wpContext || '{}' );
			bnPill.restUrl   = cfg.restUrl || '';
			bnPill.restNonce = cfg.restNonce || '';
		} catch ( _e ) {}
	}

	// Active home-feed filter (defaults to for-you). The new-count query must
	// scope to the same source blend the user is actually viewing.
	const activeTab = document.querySelector( '.bn-feed-filter-tab[aria-current="true"]' );
	bnPill.filter = ( activeTab && activeTab.dataset.filter ) || 'for-you';

	// Seed the watermark from the SERVER, not from the rendered cards.
	//
	// For-you is tier-ordered (own post, connections, interest spaces, then
	// everyone else), so the highest id on page one is not the highest id that
	// exists. An older, lower-tier post could sit above it, get counted as new,
	// and raise the pill on a feed nobody had posted to - and refreshing did not
	// clear it, because the ranking that kept the post off page one was unchanged.
	//
	// The DOM scan stays as the fallback for any surface that renders the feed
	// without the attribute; it is only ever wrong in the direction above.
	// A Space page counts that Space's own posts: its panel carries the watermark, the cadence and the Space id.
	const bnSpacePanel = feed.closest( '.bn-space-feed-panel[data-bn-space-pill]' );
	bnPill.spaceId     = bnSpacePanel ? parseInt( bnSpacePanel.dataset.spaceId || '', 10 ) || 0 : 0;
	const bnStack    = bnSpacePanel || document.querySelector( '.bn-feed-stack' );
	const bnSeeded   = bnStack ? parseInt( bnStack.dataset.bnWatermark || '', 10 ) : NaN;
	bnPill.watermark = Number.isNaN( bnSeeded ) ? 0 : bnSeeded;
	// A Space lists newest first, so there every card on the page counts as shown
	// (Load more renders the list again, posts made since included).
	if ( Number.isNaN( bnSeeded ) || bnSpacePanel ) {
		feed.querySelectorAll( '[data-post-id]' ).forEach( ( card ) => {
			const cardId = parseInt( card.dataset.postId, 10 );
			if ( cardId > bnPill.watermark ) { bnPill.watermark = cardId; }
		} );
	}
	bnPill.watermark     = Math.max( bnPill.watermark, bnPill.shownUpTo );
	bnPill.baseWatermark = bnPill.watermark;

	// Resolve the new-posts indicator config from the feed shell. The server
	// encodes the poll cadence in ms: -1 = indicator off, 0 = no background poll
	// (realtime pills only), > 0 = poll interval. A missing attr keeps the default.
	const bnRawMs = bnStack ? parseInt( bnStack.dataset.bnNewPollMs || '', 10 ) : NaN;
	bnPill.enabled = Number.isNaN( bnRawMs ) ? true : bnRawMs >= 0;
	bnPill.pollMs  = Number.isNaN( bnRawMs ) ? POLL_INTERVAL : Math.max( 0, bnRawMs );

	// Install the document-delegated listeners exactly once.
	if ( ! window.__bnPillInited ) {
		window.__bnPillInited = true;

		document.addEventListener( 'bn:realtime:post-new', ( e ) => {
			if ( ! bnPill.feed || ! bnPill.enabled ) { return; }
			// A realtime layer is live (Pro websockets): stop the redundant
			// background poll and let pushed events drive the pill from here on.
			// The poll reports through this same event, and must not stop itself.
			if ( ! e.detail?.polled ) {
				bnPill.realtimeActive = true;
				if ( bnPill.pollTimer ) { window.clearTimeout( bnPill.pollTimer ); bnPill.pollTimer = null; }
			}
			const id = parseInt( e.detail?.post_id, 10 );
			const author = parseInt( e.detail?.user_id, 10 );
			if ( ! id ) { return; }
			// A pushed post this feed would not list: another type than the chosen one, or one the owner
			// left out of the main feed. A polled count already follows both rules.
			if ( ! e.detail?.polled ) {
				const chosen = bnCardType();
				const out    = ( bnPill.feed.closest( '[data-bn-types-out]' )?.dataset.bnTypesOut || '' ).split( ' ' );
				if ( chosen ? chosen !== e.detail?.type : out.includes( e.detail?.type ) ) { return; }
			}
			// Skip the viewer's own posts — they're shown immediately
			// by the composer's local insertion logic.
			const composer = document.querySelector( '.bn-composer[data-wp-interactive="buddynext/post-composer"]' );
			let viewerId = 0;
			if ( composer ) {
				try { viewerId = parseInt( JSON.parse( composer.dataset.wpContext || '{}' ).userId, 10 ); } catch ( _e ) {}
			}
			if ( author === viewerId ) { return; }
			bnPill.pendingIds.add( id );
			bnPillRender();
		} );

		// Re-poll immediately when the tab regains focus after being hidden.
		document.addEventListener( 'visibilitychange', function () {
			if ( ! document.hidden ) { bnPillPoll(); }
		} );
	}

	// Clear any in-flight poll chain before reseeding so navigations never
	// stack a second timer feeding the same listener.
	bnPillSchedule();
}

onNavReady( initRealtimeNewPostsPill );


/* ── Emoji insert picker (composer + comment editor) ─────────────────────
 * Inserts a Unicode emoji at the caret of a target textarea/input. The
 * trigger is any `.bn-emoji-trigger[data-bn-emoji-target]` (a CSS selector
 * resolved relative to the trigger's nearest composer/comment container, or
 * the document). Gated server-side by buddynext_enable_emoji_picker — when
 * the option is off the trigger button is never rendered.
 *
 * The slug→character map lives here in the data layer (NOT in PHP markup) so
 * no emoji characters are hardcoded in templates. Glyphs render from the
 * bundled SVGs for cross-platform consistency, mirroring the reaction picker.
 *
 * Keep the count a multiple of the popover's 8 columns (32 today) so the last row is
 * never a lone glyph.
 */
const BN_EMOJI_MAP = {
	grin: '😀', haha: '😂', rofl: '🤣', wink: '😉', hearteyes: '😍',
	starstruck: '🤩', cool: '😎', thinking: '🤔', mindblown: '🤯',
	partyface: '🥳', pleading: '🥺', cry: '😢', angry: '😠',
	like: '👍', thumbsdown: '👎', love: '❤️', fire: '🔥', hundred: '💯',
	clap: '👏', raisedhands: '🙌', pray: '🙏', muscle: '💪', peace: '✌️',
	eyes: '👀', wow: '😮', celebrate: '🎉', sparkles: '✨', star: '⭐',
	rocket: '🚀', trophy: '🏆', gift: '🎁', check: '✅',
};

function bnInsertAtCaret( field, text ) {
	if ( ! field ) { return; }
	field.focus();
	const start = typeof field.selectionStart === 'number' ? field.selectionStart : field.value.length;
	const end   = typeof field.selectionEnd === 'number' ? field.selectionEnd : field.value.length;
	const before = field.value.slice( 0, start );
	const after  = field.value.slice( end );
	field.value = before + text + after;
	const caret = start + text.length;
	field.setSelectionRange( caret, caret );
	// Notify any listeners (draft autosave, link detection, char counter).
	field.dispatchEvent( new Event( 'input', { bubbles: true } ) );
}

function initEmojiPicker() {
	// Flavor B singleton — the delegated document click/keydown + window
	// resize/scroll listeners and the lazily body-appended panel cover content
	// swapped in by a client-side navigation. Install once behind the window
	// flag so a re-run adds no duplicate listeners and no duplicate body panel.
	if ( window.__bnEmojiPickerInited ) { return; }
	window.__bnEmojiPickerInited = true;

	let panel = null;
	let activeTrigger = null;

	const COLUMNS = 8;

	const closePanel = ( restoreFocus ) => {
		const trigger = activeTrigger;
		const hadFocus = panel && panel.contains( document.activeElement );
		if ( panel ) { panel.hidden = true; }
		if ( trigger ) { trigger.setAttribute( 'aria-expanded', 'false' ); }
		activeTrigger = null;
		// Focus that was inside the picker goes back to the control that opened it, never to <body>.
		if ( ( true === restoreFocus || hadFocus ) && trigger && document.contains( trigger ) && 'function' === typeof trigger.focus ) {
			trigger.focus();
		}
	};

	/** The picker's emoji buttons, in order. */
	const options = () => ( panel ? Array.prototype.slice.call( panel.querySelectorAll( '.bn-emoji-popover__option' ) ) : [] );

	/** Roving focus: exactly one option is a Tab stop, the one that has focus. */
	const focusOption = ( list, i ) => {
		const n = Math.max( 0, Math.min( list.length - 1, i ) );
		list.forEach( ( b, k ) => { b.tabIndex = k === n ? 0 : -1; } );
		list[ n ].focus();
	};

	const buildPanel = () => {
		const base = bnEmojiAssetBase();
		const p = document.createElement( 'div' );
		p.className = 'bn-emoji-popover';
		p.setAttribute( 'role', 'group' );
		p.setAttribute( 'aria-label', t( 'insertEmoji', 'Insert emoji' ) );
		p.hidden = true;
		// On a phone the picker is a sheet along the bottom: a visible Close ends it (hidden on desktop by CSS).
		const closeBtn = document.createElement( 'button' );
		closeBtn.type = 'button';
		closeBtn.className = 'bn-emoji-popover__close';
		closeBtn.textContent = t( 'close', 'Close' );
		p.appendChild( closeBtn );
		Object.keys( BN_EMOJI_MAP ).forEach( ( slug ) => {
			const btn = document.createElement( 'button' );
			btn.type = 'button';
			btn.className = 'bn-emoji-popover__option';
			btn.dataset.emojiChar = BN_EMOJI_MAP[ slug ];
			btn.tabIndex = -1; // Roving focus: the picker is one Tab stop, the arrow keys move inside it.
			btn.setAttribute( 'aria-label', slug );
			btn.title = slug;
			if ( base ) {
				const img = document.createElement( 'img' );
				img.src = base + slug + '.svg';
				img.alt = '';
				img.width = 22;
				img.height = 22;
				btn.appendChild( img );
			} else {
				btn.textContent = BN_EMOJI_MAP[ slug ];
			}
			p.appendChild( btn );
		} );
		document.body.appendChild( p );
		return p;
	};

	const resolveTarget = ( trigger ) => {
		const sel = trigger.dataset.bnEmojiTarget;
		if ( ! sel ) { return null; }
		// Prefer a match within the nearest composer / comment container so
		// multiple composers on a page each target their own field.
		const scope = trigger.closest( '.bn-composer, .bn-comment__edit-form, .bn-comment-form, form, .bn-post-card' );
		return ( scope && scope.querySelector( sel ) ) || document.querySelector( sel );
	};

	document.addEventListener( 'click', ( e ) => {
		if ( e.target.closest( '.bn-emoji-popover__close' ) ) {
			e.preventDefault();
			closePanel( true );
			return;
		}
		const option = e.target.closest( '.bn-emoji-popover__option' );
		if ( option && panel && ! panel.hidden && activeTrigger ) {
			e.preventDefault();
			const emojiTarget = resolveTarget( activeTrigger );
			bnInsertAtCaret( emojiTarget, option.dataset.emojiChar );
			// Keep the picker open for several picks in a row (the behaviour of
			// Facebook, X and LinkedIn); outside-click, Escape and the trigger toggle
			// still dismiss it. Refocus the field so the caret stays where the next
			// pick or keystroke lands. (Card 10258511674.)
			// A keyboard pick (detail 0) stays on the emoji so the next one is an arrow key away; a pointer pick returns to
			// the field so typing carries on.
			if ( 0 === e.detail ) {
				option.focus();
			} else if ( emojiTarget && typeof emojiTarget.focus === 'function' ) {
				emojiTarget.focus();
			}
			return;
		}

		const trigger = e.target.closest( '.bn-emoji-trigger' );
		if ( ! trigger ) {
			if ( panel && ! panel.hidden && ! e.target.closest( '.bn-emoji-popover' ) ) {
				closePanel();
			}
			return;
		}
		e.preventDefault();
		if ( ! panel ) { panel = buildPanel(); }
		if ( activeTrigger === trigger && ! panel.hidden ) {
			closePanel();
			return;
		}
		activeTrigger = trigger;
		trigger.setAttribute( 'aria-expanded', 'true' );
		// Position the panel under the trigger, CLAMPED to the viewport.
		//
		// This used to set top/left straight from the trigger rect with no
		// measurement of the panel and no flip. Opening the picker on a comment box
		// near the bottom-right of the window put it 240px past the right edge and
		// 184px past the bottom — measured at 1440x900. Near the bottom of a feed
		// that is every comment box on screen.
		//
		// Unhide first: the panel is display:none while hidden, so it has no
		// measurable size and any clamp computed before this is meaningless.
		panel.hidden = false;
		panel.style.position = 'absolute';

		const r      = trigger.getBoundingClientRect();
		const pr     = panel.getBoundingClientRect();
		const margin = 8;

		// Horizontal: prefer trigger-aligned, clamp into [margin, right edge].
		const viewW   = document.documentElement.clientWidth || window.innerWidth; // without the scrollbar
		const maxLeft = Math.max( margin, viewW - pr.width - margin );
		const left    = Math.min( Math.max( r.left, margin ), maxLeft );

		// Vertical: flip above the trigger when it does not fit below. A popover is
		// SUPPOSED to paint over the content behind it — the card's "overlaps the
		// post below" is a consequence of never flipping, not of a missing backdrop.
		const fitsBelow = r.bottom + 6 + pr.height + margin <= window.innerHeight;
		const top       = fitsBelow
			? r.bottom + 6
			: Math.max( margin, r.top - 6 - pr.height );

		panel.style.top  = ( window.scrollY + top ) + 'px';
		panel.style.left = ( window.scrollX + left ) + 'px';
		// Opened from the keyboard: focus goes into the picker (the pointer keeps it in the field).
		if ( 0 === e.detail ) { focusOption( options(), 0 ); }
	} );

	document.addEventListener( 'keydown', ( e ) => {
		if ( e.key === 'Escape' ) { closePanel( true ); return; }
		if ( ! panel || panel.hidden || ! panel.contains( document.activeElement ) ) { return; }
		const list = options();
		const at   = list.indexOf( document.activeElement );
		const jump = { ArrowRight: 1, ArrowLeft: -1, ArrowDown: COLUMNS, ArrowUp: -COLUMNS }[ e.key ];
		if ( undefined !== jump ) {
			e.preventDefault();
			focusOption( list, at + jump );
		} else if ( 'Home' === e.key ) {
			e.preventDefault();
			focusOption( list, 0 );
		} else if ( 'End' === e.key ) {
			e.preventDefault();
			focusOption( list, list.length - 1 );
		} else if ( 'Tab' === e.key ) {
			// Leaving the picker with Tab closes it and carries on from its trigger.
			closePanel( true );
		}
	} );
	window.addEventListener( 'resize', closePanel );
	window.addEventListener( 'scroll', closePanel, true );
}

onNavReady( initEmojiPicker, { once: true } );
