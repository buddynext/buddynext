/**
 * BuddyNext - one open-a-panel pattern for every popup that fetches its rows.
 *
 * Used by the notification bell (header/user-menu.js) and the "who reacted"
 * popover (feed/post-card.js). Rules, in one place:
 *
 *   - prefetch() starts the request on hover, focus or touchstart of the
 *     trigger, so the list is usually ready at the click. One request per
 *     intent: an in-flight or fresh (< TTL) entry is reused. Nothing runs at
 *     page load and nothing polls.
 *   - open() paints the cached rows at once and refreshes them quietly; the
 *     caller re-renders from the same show() callback when the new rows land.
 *   - With nothing cached it waits PENDING_MS before calling pending(), so a
 *     fast load never flashes a placeholder.
 *
 * Classic script exposing window.bnPanel. Every caller falls back to a plain
 * fetch when it is missing (an optimiser dropped it), so a panel never breaks.
 *
 * @package BuddyNext
 */

( function () {
	'use strict';

	var PENDING_MS = 150;
	var TTL_MS     = 5000; // a hover-then-click shares one request; a later reopen refreshes
	var entries    = {};

	/**
	 * Start (or reuse) the request for a key.
	 *
	 * @param {string}   key   Cache key, per list.
	 * @param {Function} fetch Returns a Promise of the data; rejects on error.
	 * @return {Promise<*>} The data.
	 */
	function load( key, fetch ) {
		var e = entries[ key ] || ( entries[ key ] = { data: null, at: 0, flight: null } );

		if ( e.flight ) {
			return e.flight;
		}
		if ( e.data && Date.now() - e.at < TTL_MS ) {
			return Promise.resolve( e.data );
		}
		e.flight = fetch().then( function ( data ) {
			e.data   = data;
			e.at     = Date.now();
			e.flight = null;
			return data;
		}, function ( err ) {
			e.flight = null;
			throw err;
		} );
		return e.flight;
	}

	window.bnPanel = {
		/**
		 * Warm a list on intent. Errors are ignored: the click retries.
		 *
		 * @param {string}   key   Cache key.
		 * @param {Function} fetch Returns a Promise of the data.
		 * @return {void}
		 */
		prefetch: function ( key, fetch ) {
			load( key, fetch ).catch( function () {} );
		},

		/**
		 * Open a panel: cached rows first, then a quiet refresh.
		 *
		 * @param {string}   key   Cache key.
		 * @param {Function} fetch Returns a Promise of the data.
		 * @param {Object}   cb    show( data ), pending(), fail( err ).
		 * @param {Object}   opts  Optional. fresh: ignore cached rows older than the TTL.
		 * @return {void}
		 */
		open: function ( key, fetch, cb, opts ) {
			var e     = entries[ key ];
			// opts.fresh: rows older than the TTL are no cache (a thread must not show a stale paint).
			var shown = !! ( e && e.data && ( ! ( opts && opts.fresh ) || Date.now() - e.at < TTL_MS ) );
			var timer = 0;

			if ( shown ) {
				cb.show( e.data );
			} else if ( cb.pending ) {
				timer = window.setTimeout( cb.pending, PENDING_MS );
			}
			load( key, fetch ).then( function ( data ) {
				window.clearTimeout( timer );
				cb.show( data );
			}, function ( err ) {
				window.clearTimeout( timer );
				// A failed quiet refresh keeps the rows already on screen.
				if ( ! shown ) {
					cb.fail( err );
				}
			} );
		},

		/**
		 * Forget a key after a write, so the next open fetches.
		 *
		 * @param {string} key Cache key.
		 * @return {void}
		 */
		invalidate: function ( key ) {
			delete entries[ key ];
		},

		/**
		 * The cached data for a key, or null. Callers may update it in place
		 * (a mark-all-as-read) so the next open paints the right state.
		 *
		 * @param {string} key Cache key.
		 * @return {*} Cached data.
		 */
		peek: function ( key ) {
			return entries[ key ] ? entries[ key ].data : null;
		},
	};
}() );
