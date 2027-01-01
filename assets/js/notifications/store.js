/**
 * BuddyNext — Notifications Interactivity API store.
 *
 * Powers both the on-page list (`/notifications/`) and the mobile nav badge.
 * Exposes a reactive `state.unreadCount` so the badge updates live after
 * markAsRead / markAllRead without a page refresh, with optimistic UI and
 * rollback on 4xx.
 *
 * Companion service: includes/Notifications/NotificationMessageService.php.
 */
import { store, getContext, withSyncEvent } from '@wordpress/interactivity';
import { restFetch, toastRestError } from '@buddynext/rest-client';
import { onNavReady } from '@buddynext/nav-init';

// Relation-removal handler for the Muted-list sidecard's Unmute button
// (Pattern D-15). Side-effect import — installs a single document-level
// click listener that any data-bn-relation-remove button can use.
import '@buddynext/relation-remove';

/* -- i18n -------------------------------------------------------------- */
/* Translated strings are injected server-side into the Interactivity state
 * (AssetService::i18n_notifications) because Script Modules cannot use
 * wp_set_script_translations(). The dictionary is read once from the
 * buddynext/notifications namespace below; each lookup keeps the English
 * literal as a fallback so the UI never breaks if the state is absent. fmt()
 * fills sprintf-style '%s'/'%d' placeholders. */
let I18N = {};
function t( k, fb ) { return ( I18N && I18N[ k ] ) || fb; }
function fmt( tpl, ...vals ) { let i = 0; return String( null == tpl ? '' : tpl ).replace( /%(?:(\d+)\$)?[sd]/g, ( m, pos ) => String( vals[ pos ? pos - 1 : i++ ] ?? '' ) ); }

/**
 * Format an unread count for display: empty when zero, "99+" when over 99.
 *
 * @param {number} count Raw unread count.
 * @return {string} Display label.
 */
function formatBadge( count ) {
	if ( ! count || count <= 0 ) {
		return '';
	}
	if ( count > 99 ) {
		return '99+';
	}
	return String( count );
}

/**
 * Adjust the reactive unread filter-tab counts by `delta`.
 *
 * Every notification belongs to All + Unread, so both always move. When a row
 * type is supplied, its dedicated tab (Mentions / Reactions / Comments /
 * Spaces / …) is moved too, so every visible count stays in step without a
 * reload. Mutating ctx.tabCounts re-renders the tab badges via the reactive
 * data-wp-text / data-wp-bind--hidden bindings on the filter bar — no DOM
 * paint loop. The rail bell badge tracks ctx.unreadCount separately.
 *
 * @param {Object} ctx    Interactivity context (carries tabCounts).
 * @param {number} delta  Amount to add (use -1 when marking one read).
 * @param {string} [type] Raw notification type, to also move its type tab.
 */
/**
 * Keep each day group's "N unread" label equal to the unread rows under it.
 *
 * The label is printed by the server. Every way a row stops being unread or
 * leaves the list (read, read all, delete, delete selected) changes the rows
 * themselves, so the label is recounted from them instead of each action
 * keeping its own tally.
 */
function syncGroupUnreadLabels() {
	document.querySelectorAll( '.bn-notif-group' ).forEach( function ( group ) {
		var head = group.querySelector( '.bn-notif-group__head' );
		if ( ! head ) { return; }
		var n     = group.querySelectorAll( '.bn-notif-row--unread' ).length;
		var label = head.querySelector( '.bn-notif-group__meta' );
		if ( n > 0 && ! label ) {
			label = document.createElement( 'span' );
			label.className = 'bn-notif-group__meta';
			head.appendChild( label );
		}
		if ( ! label ) { return; }
		var text = n > 0 ? fmt( t( 'unreadBadge', '%s unread' ), String( n ) ) : '';
		if ( label.textContent.trim() !== text ) { label.textContent = text; }
		label.hidden = n <= 0;
		// A group whose last row was deleted has nothing left to head.
		group.hidden = ! group.querySelector( '.bn-notif-row' );
	} );
}

/**
 * Bring the counts in line with what a read actually cleared on the server.
 *
 * A grouped entry reads every unread row of its group, on any page, so the
 * server's count ({ read: N }) is the truth; the optimistic guess is replaced by it.
 *
 * @param {Object}       ctx     Store context.
 * @param {Element|null} row     Notification row.
 * @param {number}       guessed Rows already taken off optimistically.
 * @param {Object}       res     restFetch result.
 */
function settleRead( ctx, row, guessed, res ) {
	var extra = ( parseInt( res && res.data && res.data.read, 10 ) || 0 ) - guessed;
	if ( ! extra || ! ctx ) { return; }
	ctx.unreadCount = Math.max( 0, ( ctx.unreadCount || 0 ) - extra );
	adjustUnreadTabBadges( ctx, -extra, row ? row.dataset.notifType : '' );
}

/**
 * Take deleted rows off the "This week" notifications figure.
 *
 * That figure counts notifications received in the last seven days, so only a
 * deleted row from that window lowers it.
 *
 * @param {Element[]} rows Rows that were deleted on the server.
 */
function takeFromWeekTile( rows ) {
	var tile = document.querySelector( '[data-bn-week-notifs]' );
	if ( ! tile ) { return; }
	var weekAgo = Date.now() - 7 * 24 * 60 * 60 * 1000;
	var gone    = rows.filter( function ( row ) {
		var time = row.querySelector( 'time[datetime]' );
		return time && Date.parse( time.getAttribute( 'datetime' ) ) >= weekAgo;
	} ).length;
	var left = Math.max( 0, ( parseInt( tile.getAttribute( 'data-bn-week-notifs' ), 10 ) || 0 ) - gone );
	tile.setAttribute( 'data-bn-week-notifs', String( left ) );
	// The server shortens large figures (1.2k); those wait for the next load.
	if ( left < 1000 ) { tile.textContent = String( left ); }
}

/**
 * Total UNREAD notifications, as maintained for the filter-bar tabs.
 *
 * @param {Object} ctx Interactivity context.
 * @return {number} Unread total, 0 when the context has no tab counts.
 */
function unreadTotal( ctx ) {
	if ( ! ctx || ! ctx.tabCounts ) {
		return 0;
	}
	return parseInt( ctx.tabCounts.unread, 10 ) || 0;
}

function adjustUnreadTabBadges( ctx, delta, type ) {
	if ( ! ctx || ! ctx.tabCounts ) {
		return;
	}
	var filters = [ 'all', 'unread' ];
	var typeKey =
		( type && ctx.tabOfType && ctx.tabOfType[ type ] ) ||
		( type && ctx.tabOfSource && ctx.tabOfSource[ String( type ).split( '.' )[ 0 ] ] ) ||
		'';
	if ( typeKey ) {
		filters.push( typeKey );
	}
	filters.forEach( function ( filter ) {
		var current = parseInt( ctx.tabCounts[ filter ], 10 ) || 0;
		ctx.tabCounts[ filter ] = Math.max( 0, current + delta );
	} );
}

/**
 * Minimal toast helper. Uses a global `window.bnToast` when the shell
 * provides one (assets/js/shell/extras.js), otherwise falls back to a
 * console warning so the rollback signal is at least visible to developers.
 *
 * @param {string} message Message body.
 * @param {string} tone    'success' | 'error' | 'info'.
 */
function toast( message, tone ) {
	if ( typeof window !== 'undefined' && typeof window.bnToast === 'function' ) {
		window.bnToast( message, tone );
		return;
	}
	if ( typeof window !== 'undefined' && window.console ) {
		window.console.warn( '[buddynext]', tone, message );
	}
}

const notificationsStore = store( 'buddynext/notifications', {
	state: {
		// Select mode: how many rows are ticked, and whether Delete has anything to do.
		get selectedLabel() {
			var ctx = getContext();
			return t( 'selectedCount', '%d selected' ).replace( '%d', String( ( ctx && ctx.selectedCount ) || 0 ) );
		},
		get noneSelected() {
			var ctx = getContext();
			return ! ctx || ! ctx.selectedCount;
		},
		get unreadLabel() {
			var ctx = getContext();
			return formatBadge( ctx && ctx.unreadCount ? ctx.unreadCount : 0 );
		},
		get badgeHidden() {
			var ctx = getContext();
			return ! ctx || ! ctx.unreadCount || ctx.unreadCount <= 0;
		},
		// The "N new" pill beside the page title. It counts UNREAD notifications,
		// which is a different number from ctx.unreadCount — that one is the bell's
		// UNSEEN count, seeded from unseen_count() and refreshed from
		// GET /me/notifications/unread-count, which returns unseen by design
		// (NotificationController::unread_count). Opening this page marks everything
		// seen, so unseen is almost always 0 here: the pill was server-rendered as
		// "25 new" from the unread total and then hydration replaced it with
		// formatBadge(0) === '', leaving an empty accent-coloured blob next to the
		// heading while the Unread tab correctly read 25.
		//
		// Reads tabCounts.unread rather than introducing another counter to keep in
		// sync: markAllRead zeroes it and adjustUnreadTabBadges decrements it on
		// every mark-read path already, so the pill tracks them for free.
		get unreadTotalLabel() {
			var n = unreadTotal( getContext() );
			if ( n <= 0 ) {
				return '';
			}
			// Same translated string the server renders, so the pill does not change
			// its wording the instant the page hydrates.
			return fmt( t( 'unreadBadge', '%s unread' ), formatBadge( n ) );
		},
		get unreadTotalHidden() {
			return unreadTotal( getContext() ) <= 0;
		},
		get hasError() {
			var ctx = getContext();
			return !! ( ctx && ctx.hasError );
		},
		// Filter-bar tab derived state. Each .bn-tab carries its own
		// { tabKey } context; these getters resolve that key against the
		// shared activeFilter + tabCounts so the active highlight and unread
		// badge are reactive (no querySelector paint, no setFilter handler —
		// the real <a href> routes through the shell's navigate action).
		get tabIsActive() {
			var ctx = getContext();
			return !! ( ctx && ctx.tabKey && ctx.activeFilter === ctx.tabKey );
		},
		get tabCountLabel() {
			var ctx = getContext();
			if ( ! ctx || ! ctx.tabKey || ! ctx.tabCounts ) { return ''; }
			var n = parseInt( ctx.tabCounts[ ctx.tabKey ], 10 ) || 0;
			return n > 99 ? '99+' : String( n );
		},
		// The count binds hidden to !state.tabHasCount, so a missing store keeps the server's choice.
		get tabHasCount() {
			var ctx = getContext();
			return !! ( ctx && ctx.tabKey && ctx.tabCounts ) && ( parseInt( ctx.tabCounts[ ctx.tabKey ], 10 ) || 0 ) > 0;
		},
		/** @deprecated 1.3.1, removal planned 1.5.0. Bind hidden to !state.tabHasCount. */
		get tabCountHidden() {
			var ctx = getContext();
			if ( ! ctx || ! ctx.tabKey || ! ctx.tabCounts ) { return true; }
			return ( parseInt( ctx.tabCounts[ ctx.tabKey ], 10 ) || 0 ) <= 0;
		},
	},

	actions: {
		markAllRead: async function () {
			var ctx = getContext();
			if ( ! ctx || ! ctx.restUrl ) {
				return;
			}
			var previous     = ctx.unreadCount || 0;
			var prevCounts   = ctx.tabCounts ? JSON.parse( JSON.stringify( ctx.tabCounts ) ) : null;
			// Optimistic update. Zeroing tabCounts re-renders every tab badge
			// reactively via the filter bar's data-wp-text bindings.
			ctx.unreadCount = 0;
			ctx.markedAll   = true;
			if ( ctx.tabCounts ) {
				Object.keys( ctx.tabCounts ).forEach( function ( key ) {
					ctx.tabCounts[ key ] = 0;
				} );
			}

			try {
				var res = await restFetch( '/read-all', {
					base: ctx.restUrl,
					nonce: ctx.nonce,
					method: 'POST',
					toastOnError: false,
				} );
				if ( ! res.ok ) {
					throw new Error( 'http_' + res.status );
				}
				// Clear the per-row unread presentation on the visible list.
				// These rows are server-rendered (not in the reactive context),
				// so toggling their unread class/pulse here is the legitimate
				// path — the badge counts are already reactive above.
				var pulses = document.querySelectorAll( '.bn-notif-row__pulse' );
				pulses.forEach( function ( el ) { el.hidden = true; } );
				var rows = document.querySelectorAll( '.bn-notif-row--unread' );
				rows.forEach( function ( el ) { el.classList.remove( 'bn-notif-row--unread' ); } );
				// The per-row "Mark as read" buttons have nothing left to do.
				document.querySelectorAll( '[data-wp-on--click="actions.markReadOnly"]' ).forEach( function ( el ) { el.remove(); } );
				// The "this week" tile: everything counted that week is read now.
				var weekAll  = document.querySelector( '[data-bn-week-notifs]' );
				var weekRead = document.querySelector( '[data-bn-week-read]' );
				if ( weekAll && weekRead ) {
					weekRead.textContent = weekAll.textContent;
					var weekLabel = document.querySelector( '[data-bn-week-read-label]' );
					if ( weekLabel ) { weekLabel.textContent = weekLabel.textContent.replace( /\(\s*[\d.,]+\s*%\s*\)/, '(100%)' ); }
				}
			} catch ( _e ) {
				// Rollback.
				ctx.unreadCount = previous;
				ctx.markedAll   = false;
				if ( prevCounts ) {
					ctx.tabCounts = prevCounts;
				}
				toast( t( 'markAllReadFailed', 'Could not mark all as read.' ), 'error' );
			}
		},

		markRead: withSyncEvent( async function ( event ) {
			var ctx     = getContext();
			var row     = event.target.closest( '[data-notif-id]' );
			var notifId = row ? row.dataset.notifId : null;
			var linkUrl = row ? row.dataset.notifLink : null;
			if ( ! notifId ) { return; }
			// Inline action buttons own their own behaviour.
			if ( event.target.closest( '.bn-notif-row__actions' ) ) {
				return;
			}
			// Select mode: a click anywhere on the row ticks it, and opens nothing.
			var selCtx = getContext();
			if ( selCtx && selCtx.selecting ) {
				var box = row.querySelector( '[data-bn-notif-select]' );
				if ( box && event.target !== box ) {
					event.preventDefault();
					box.checked = ! box.checked;
				}
				selCtx.selectedCount = document.querySelectorAll( '[data-bn-notif-select]:checked' ).length;
				return;
			}
			var wasUnread = row.classList.contains( 'bn-notif-row--unread' );
			var previous  = ctx ? ( ctx.unreadCount || 0 ) : 0;

			// Optimistic.
			if ( wasUnread ) {
				var pulse = row.querySelector( '.bn-notif-row__pulse' );
				if ( pulse ) { pulse.hidden = true; }
				row.classList.remove( 'bn-notif-row--unread' );
				if ( ctx && ctx.unreadCount > 0 ) {
					ctx.unreadCount = ctx.unreadCount - 1;
				}
				adjustUnreadTabBadges( ctx, -1, row.dataset.notifType );
			}

			try {
				var res = await restFetch( '/' + notifId + '/read', {
					base: ctx.restUrl,
					nonce: ctx.nonce,
					method: 'POST',
					toastOnError: false,
				} );
				if ( ! res.ok ) {
					throw res;
				}
				settleRead( ctx, row, wasUnread ? 1 : 0, res );
			} catch ( e ) {
				if ( wasUnread ) {
					row.classList.add( 'bn-notif-row--unread' );
					var pulse2 = row.querySelector( '.bn-notif-row__pulse' );
					if ( pulse2 ) { pulse2.hidden = false; }
					if ( ctx ) {
						ctx.unreadCount = previous;
					}
					adjustUnreadTabBadges( ctx, 1, row ? row.dataset.notifType : '' );
				}
				toastRestError( e, t( 'markReadFailed', 'Could not mark this notification as read.' ) );
				return;
			}

			if ( linkUrl ) {
				window.location.href = linkUrl;
			}
		} ),

		markReadOnly: withSyncEvent( async function ( event ) {
			var ctx     = getContext();
			var btn     = event.target.closest( '[data-notif-id]' );
			var row     = event.target.closest( '.bn-notif-row' );
			var notifId = btn ? btn.dataset.notifId : null;
			if ( ! notifId ) { return; }
			event.stopPropagation();

			var wasUnread = row ? row.classList.contains( 'bn-notif-row--unread' ) : false;
			var previous  = ctx ? ( ctx.unreadCount || 0 ) : 0;

			if ( row && wasUnread ) {
				var pulse = row.querySelector( '.bn-notif-row__pulse' );
				if ( pulse ) { pulse.hidden = true; }
				row.classList.remove( 'bn-notif-row--unread' );
				if ( ctx && ctx.unreadCount > 0 ) {
					ctx.unreadCount = ctx.unreadCount - 1;
				}
				adjustUnreadTabBadges( ctx, -1, row.dataset.notifType );
				if ( btn ) {
					var parent = btn.parentElement;
					btn.remove();
					if ( parent && 0 === parent.children.length ) {
						parent.remove();
					}
				}
			}

			try {
				var res = await restFetch( '/' + notifId + '/read', {
					base: ctx.restUrl,
					nonce: ctx.nonce,
					method: 'POST',
					toastOnError: false,
				} );
				if ( ! res.ok ) {
					throw res;
				}
				settleRead( ctx, row, wasUnread ? 1 : 0, res );
			} catch ( e ) {
				if ( ctx ) {
					ctx.unreadCount = previous;
				}
				if ( wasUnread ) {
					adjustUnreadTabBadges( ctx, 1, row ? row.dataset.notifType : '' );
				}
				toastRestError( e, t( 'markReadFailed', 'Could not mark this notification as read.' ) );
			}
		} ),

		// Select mode on / off. Leaving it unticks everything.
		toggleSelect: function () {
			var ctx = getContext();
			if ( ! ctx ) { return; }
			ctx.selecting = ! ctx.selecting;
			ctx.selectedCount = 0;
			document.querySelectorAll( '[data-bn-notif-select], [data-bn-notif-select-all]' ).forEach( function ( box ) { box.checked = false; } );
		},

		// "Select all" ticks every notification on this page.
		selectAll: function ( event ) {
			var ctx   = getContext();
			var boxes = document.querySelectorAll( '[data-bn-notif-select]' );
			boxes.forEach( function ( box ) { box.checked = !! event.target.checked; } );
			if ( ctx ) { ctx.selectedCount = event.target.checked ? boxes.length : 0; }
		},

		// Delete every ticked notification in one request, after a confirmation.
		deleteSelected: async function () {
			var ctx = getContext();
			var ids = Array.prototype.map.call( document.querySelectorAll( '[data-bn-notif-select]:checked' ), function ( box ) { return parseInt( box.value, 10 ); } );
			if ( ! ctx || ! ids.length ) { return; }

			if ( typeof window.bnConfirm === 'function' ) {
				var ok = await window.bnConfirm( {
					title:        t( 'deleteSelectedTitle', 'Delete notifications' ),
					body:         t( 'deleteSelectedBody', '%d selected notifications will be deleted. This cannot be undone.' ).replace( '%d', String( ids.length ) ),
					tone:         'danger',
					confirmLabel: t( 'deleteSelectedOk', 'Delete' ),
				} );
				if ( ! ok ) { return; }
			}

			try {
				var res = await restFetch( '', {
					base: ctx.restUrl,
					nonce: ctx.nonce,
					method: 'DELETE',
					body: { ids: ids },
					toastOnError: false,
				} );
				if ( ! res.ok ) { throw res; }
			} catch ( e ) {
				toastRestError( e, t( 'deleteSelectedFailed', 'Could not delete the notifications. Try again.' ) );
				return;
			}

			// Same bookkeeping as deleting one row: unread rows leave the counts.
			var deletedRows = [];
			ids.forEach( function ( id ) {
				var row = document.querySelector( '.bn-notif-row[data-notif-id="' + id + '"]' );
				if ( ! row ) { return; }
				deletedRows.push( row );
				if ( row.classList.contains( 'bn-notif-row--unread' ) ) {
					if ( ctx.unreadCount > 0 ) { ctx.unreadCount = ctx.unreadCount - 1; }
					adjustUnreadTabBadges( ctx, -1, row.dataset.notifType );
				}
				row.remove();
			} );
			takeFromWeekTile( deletedRows );
			ctx.selecting     = false;
			ctx.selectedCount = 0;
			document.querySelectorAll( '[data-bn-notif-select-all]' ).forEach( function ( box ) { box.checked = false; } );

			// Nothing left on this page: load it again so the next rows (or the
			// empty state) and the paging are right.
			if ( ! document.querySelector( '.bn-notif-row' ) ) {
				window.location.reload();
				return;
			}
			toast( t( 'deleteSelectedDone', '%d notifications deleted.' ).replace( '%d', String( ids.length ) ), 'success' );
		},

		dismiss: withSyncEvent( async function ( event ) {
			// Per-row delete — DELETE /me/notifications/{id}. Optimistically
			// removes the row from the DOM and decrements the badge if the
			// row was unread. Restores on error.
			var ctx     = getContext();
			var btn     = event.target.closest( '[data-notif-id]' );
			var row     = event.target.closest( '.bn-notif-row' );
			var notifId = btn ? btn.dataset.notifId : null;
			if ( ! notifId || ! row || ! ctx ) { return; }
			event.stopPropagation();

			var wasUnread = row.classList.contains( 'bn-notif-row--unread' );
			var previousUnread = ctx.unreadCount || 0;
			var parent = row.parentNode;
			var nextSibling = row.nextSibling;

			row.remove();
			if ( wasUnread && ctx.unreadCount > 0 ) {
				ctx.unreadCount = ctx.unreadCount - 1;
			}
			if ( wasUnread ) {
				// markRead does this and dismiss did not, so dismissing an unread
				// notification deleted it server-side while the Unread tab kept counting
				// it — measured: 21 rows dismissed to 20, database at 20, tab still 21,
				// and it stayed wrong until a reload.
				adjustUnreadTabBadges( ctx, -1, row.dataset.notifType );
			}

			try {
				var res = await restFetch( '/' + notifId, {
					base: ctx.restUrl,
					nonce: ctx.nonce,
					method: 'DELETE',
					toastOnError: false,
				} );
				if ( ! res.ok ) {
					throw res;
				}
			} catch ( e ) {
				if ( parent ) {
					parent.insertBefore( row, nextSibling );
				}
				ctx.unreadCount = previousUnread;
				if ( wasUnread ) {
					adjustUnreadTabBadges( ctx, 1, row.dataset.notifType );
				}
				toastRestError( e, t( 'dismissFailed', 'Could not dismiss the report. Try again.' ) );
				return;
			}
			takeFromWeekTile( [ row ] );
		} ),

		// Accept a space invitation straight from its notification. POSTs to the
		// space join endpoint (which promotes the 'invited' row to active), marks
		// the notification read, and follows the notification link to the space.
		/**
		 * Approve or decline every join request behind a COLLAPSED row.
		 *
		 * One request to /members/decide-bulk, not one per member. Looping the
		 * per-member endpoint from here would just move an N-round-trip fan-out
		 * into the browser, which is the same mistake with a different victim.
		 *
		 * Partial outcomes are reported rather than smoothed over: between the
		 * page rendering and this click, a request can be withdrawn or decided by
		 * another moderator, and telling someone "8 accepted" when 6 were is worse
		 * than telling them the truth.
		 */
		decideJoinRequests: withSyncEvent( async function ( event ) {
			var ctx = getContext();
			var btn = event.target.closest( '[data-space-id]' );
			var row = event.target.closest( '.bn-notif-row' );
			if ( ! btn || ! row || ! ctx ) { return; }
			event.stopPropagation();

			var spaceId  = btn.dataset.spaceId;
			var decision = btn.dataset.decision === 'decline' ? 'decline' : 'approve';
			var userIds  = ( btn.dataset.userIds || '' )
				.split( ',' )
				.map( function ( id ) { return parseInt( id, 10 ); } )
				.filter( function ( id ) { return id > 0; } );

			if ( ! spaceId || ! userIds.length ) { return; }

			var buttons = row.querySelectorAll( '.bn-notif-row__actions button' );
			for ( var i = 0; i < buttons.length; i++ ) { buttons[ i ].disabled = true; }

			var apiBase = ctx.restUrl.replace( /(\/buddynext\/v1)\/.*$/, '$1' );

			try {
				var res = await restFetch( '/spaces/' + spaceId + '/members/decide-bulk', {
					base: apiBase,
					nonce: ctx.nonce,
					method: 'POST',
					body: { user_ids: userIds, decision: decision },
					toastOnError: false,
				} );
				var data = res.data || {};

				if ( ! res.ok ) {
					for ( var j = 0; j < buttons.length; j++ ) { buttons[ j ].disabled = false; }
					toast( data.message || t( 'bulkDecideFailed', 'Could not update those requests.' ), 'danger' );
					return;
				}

				var decided = ( data.decided || [] ).length;
				var failed  = ( data.failed || [] ).length;

				toast(
					failed > 0
						? t( 'bulkDecidedPartial', '%1$d handled, %2$d no longer pending.' )
							.replace( '%1$d', decided ).replace( '%2$d', failed )
						: ( decision === 'approve'
							? t( 'bulkApproved', '%d members approved.' ).replace( '%d', decided )
							: t( 'bulkDeclined', '%d requests declined.' ).replace( '%d', decided ) ),
					failed > 0 ? 'info' : 'success'
				);

				if ( row.classList.contains( 'bn-notif-row--unread' ) ) {
					if ( ctx.unreadCount > 0 ) { ctx.unreadCount = ctx.unreadCount - 1; }
					adjustUnreadTabBadges( ctx, -1, row.dataset.notifType );
				}
				row.remove();
			} catch ( e ) {
				for ( var k = 0; k < buttons.length; k++ ) { buttons[ k ].disabled = false; }
				toast( t( 'bulkDecideFailed', 'Could not update those requests.' ), 'danger' );
			}
		} ),

		acceptSpaceInvite: withSyncEvent( async function ( event ) {
			var ctx     = getContext();
			var btn     = event.target.closest( '[data-object-id]' );
			var row     = event.target.closest( '.bn-notif-row' );
			if ( ! btn || ! row || ! ctx ) { return; }
			event.stopPropagation();

			var spaceId = btn.dataset.objectId;
			var notifId = btn.dataset.notifId;
			if ( ! spaceId ) { return; }

			var buttons = row.querySelectorAll( '.bn-notif-row__actions button' );
			for ( var i = 0; i < buttons.length; i++ ) { buttons[ i ].disabled = true; }

			// restUrl is the notifications collection (…/buddynext/v1/me/notifications);
			// reduce it to the buddynext/v1 root to reach the spaces endpoints.
			var apiBase = ctx.restUrl.replace( /(\/buddynext\/v1)\/.*$/, '$1' );

			try {
				var res  = await restFetch( '/spaces/' + spaceId + '/join', {
					base: apiBase,
					nonce: ctx.nonce,
					method: 'POST',
					toastOnError: false,
				} );
				var data = res.data || {};

				if ( res.ok && data.joined ) {
					if ( notifId ) {
						restFetch( '/' + notifId + '/read', { base: ctx.restUrl, nonce: ctx.nonce, method: 'POST', toastOnError: false } );
						if ( row.classList.contains( 'bn-notif-row--unread' ) ) {
							row.classList.remove( 'bn-notif-row--unread' );
							if ( ctx.unreadCount > 0 ) { ctx.unreadCount = ctx.unreadCount - 1; }
							adjustUnreadTabBadges( ctx, -1, row.dataset.notifType );
						}
					}
					toast( t( 'inviteAccepted', 'Invitation accepted: you have joined the space.' ), 'success' );
					if ( row.dataset.notifLink ) {
						window.location.href = row.dataset.notifLink;
					} else {
						row.remove();
					}
				} else {
					for ( var j = 0; j < buttons.length; j++ ) { buttons[ j ].disabled = false; }
					toast( ( data && data.message ) || t( 'inviteAcceptFailed', 'Could not accept the invitation.' ), 'error' );
				}
			} catch ( _e ) {
				for ( var k = 0; k < buttons.length; k++ ) { buttons[ k ].disabled = false; }
				toast( t( 'networkError', 'Network error. Try again.' ), 'error' );
			}
		} ),

		// Decline a space invitation from its notification. POSTs to the space
		// leave endpoint (removes the 'invited' row), marks the notification read,
		// and removes the row.
		declineSpaceInvite: withSyncEvent( async function ( event ) {
			var ctx     = getContext();
			var btn     = event.target.closest( '[data-object-id]' );
			var row     = event.target.closest( '.bn-notif-row' );
			if ( ! btn || ! row || ! ctx ) { return; }
			event.stopPropagation();

			var spaceId = btn.dataset.objectId;
			var notifId = btn.dataset.notifId;
			if ( ! spaceId ) { return; }

			var buttons = row.querySelectorAll( '.bn-notif-row__actions button' );
			for ( var i = 0; i < buttons.length; i++ ) { buttons[ i ].disabled = true; }

			var apiBase = ctx.restUrl.replace( /(\/buddynext\/v1)\/.*$/, '$1' );

			try {
				var res = await restFetch( '/spaces/' + spaceId + '/leave', {
					base: apiBase,
					nonce: ctx.nonce,
					method: 'POST',
					toastOnError: false,
				} );

				if ( res.ok ) {
					if ( notifId ) {
						restFetch( '/' + notifId + '/read', { base: ctx.restUrl, nonce: ctx.nonce, method: 'POST', toastOnError: false } );
						if ( row.classList.contains( 'bn-notif-row--unread' ) && ctx.unreadCount > 0 ) {
							ctx.unreadCount = ctx.unreadCount - 1;
							adjustUnreadTabBadges( ctx, -1, row.dataset.notifType );
						}
					}
					toast( t( 'inviteDeclined', 'Invitation declined.' ), 'info' );
					row.remove();
				} else {
					for ( var j = 0; j < buttons.length; j++ ) { buttons[ j ].disabled = false; }
					toastRestError( res, t( 'inviteDeclineFailed', 'Could not decline the invitation.' ) );
				}
			} catch ( _e ) {
				for ( var k = 0; k < buttons.length; k++ ) { buttons[ k ].disabled = false; }
				toast( t( 'networkError', 'Network error. Try again.' ), 'error' );
			}
		} ),

		openAndMark: async function ( event ) {
			// Anchor's native navigation handles the URL; we only need to
			// fire the mark-as-read request so the badge updates before
			// the page transitions.
			var ctx     = getContext();
			var btn     = event.target.closest( '[data-notif-id]' );
			var notifId = btn ? btn.dataset.notifId : null;
			if ( ! notifId || ! ctx ) { return; }
			try {
				var res = await restFetch( '/' + notifId + '/read', {
					base: ctx.restUrl,
					nonce: ctx.nonce,
					method: 'POST',
					toastOnError: false,
				} );
				if ( res.ok ) {
					settleRead( ctx, event.target.closest( '.bn-notif-row' ), 0, res );
				}
			} catch ( _e ) {
				// Swallow — navigation will still occur. Worst case the
				// badge re-renders on the next page load.
			}
		},

		retry: async function () {
			var ctx = getContext();
			if ( ctx ) {
				ctx.hasError = false;
			}
			window.location.reload();
		},

		// Filter-tab switching is handled entirely by the shell's `navigate`
		// action (assets/js/shell/navigate.js): each .bn-tab is a real <a href>
		// inside the data-wp-router-region="buddynext/main" region, so a click
		// swaps that region via the Interactivity Router and the server
		// re-renders the active tab + counts. The previous hand-rolled
		// fetch + DOMParser + pushState SPA router was removed in favour of it.

		refreshUnreadCount: async function () {
			var ctx = getContext();
			if ( ! ctx || ! ctx.restUrl ) { return; }
			try {
				var res = await restFetch( '/unread-count', {
					base: ctx.restUrl,
					nonce: ctx.nonce || '',
					method: 'GET',
					toastOnError: false,
				} );
				if ( ! res.ok ) { return; }
				var json = res.data;
				if ( json && typeof json.count !== 'undefined' ) {
					ctx.unreadCount = Number( json.count ) || 0;
				}
			} catch ( _e ) {
				// Silent — the badge keeps showing the previous count.
			}
		},
	},
} );

I18N = ( notificationsStore.state && notificationsStore.state.i18n ) || {};

/**
 * Recount the day group labels whenever the rows under them change.
 *
 * Runs on every client navigation as well as the first load: a member who lands
 * on Notifications from another page gets a freshly swapped list, and a watcher
 * bound only once at load is attached to nothing there. A list already watched is
 * skipped, so a repeat run never stacks a second observer on the same DOM.
 */
function watchNotifGroups() {
	if ( typeof MutationObserver === 'undefined' ) { return; }
	var observer = new MutationObserver( syncGroupUnreadLabels );
	document.querySelectorAll( '.bn-notif-group .bn-notif-list' ).forEach( function ( list ) {
		if ( list.dataset.bnNotifWatched ) { return; }
		list.dataset.bnNotifWatched = '1';
		observer.observe( list, { childList: true, subtree: true, attributes: true, attributeFilter: [ 'class' ] } );
	} );
}
onNavReady( watchNotifGroups );

/**
 * Background unread-count polling.
 *
 * C1 from the notifications completion walk. Keeps the mobile nav badge
 * (and any future header dropdown) in sync with server state without
 * relying on the user revisiting the /notifications/ page.
 *
 * Cadence:
 *   - 30s when the tab is idle
 *   - 5s for the first 60s after a user action ("hot" mode)
 *   - paused when document.hidden (browser tab in background)
 *   - every 5 minutes, with no hot mode, while Pro Realtime is connected
 *
 * Pro Realtime dispatches two document events (assets/js/realtime/store.js):
 * `bn:realtime:connection` ({ state }) on every connection state change, and
 * `bn:realtime:notification-new` when a notification arrives. A new
 * notification refreshes the count at once; the slow poll is only a safety net
 * for an event the socket missed. Any state other than 'connected' returns to
 * the normal cadence, so a site without realtime keeps its timing.
 */
function bootstrapNotifPolling() {
	if ( typeof window === 'undefined' || typeof document === 'undefined' ) { return; }
	if ( window.__bnNotifPollInstalled ) { return; }
	window.__bnNotifPollInstalled = true;

	var COLD_INTERVAL = 30000;
	var HOT_INTERVAL  = 5000;
	var HOT_DURATION  = 60000;
	// Live: a 2-minute safety poll, so a socket that is up but delivers nothing is caught soon.
	var LIVE_INTERVAL = 120000;
	var CHIME_GAP     = 3000;

	// True while Pro Realtime reports its user channel subscribed. Pro may have
	// connected before this store loaded, so start from the state it left on <html>.
	var realtimeLive = 'connected' === document.documentElement.dataset.bnRealtime;
	var lastChime    = 0;

	var hotUntil = 0;
	var timerId  = null;
	// Last unread count seen by the poll, so a count increase (a newly-arrived
	// notification) can trigger the sound. Null until the first poll seeds it —
	// a page load with pre-existing unread items must not chime.
	var lastPolledCount = null;

	function findContext() {
		var wrap = document.querySelector( '[data-wp-interactive="buddynext/notifications"]' );
		return wrap || null;
	}

	// Resolve the REST base + nonce for the unread-count poll. On the
	// /notifications/ page this reads the Interactivity wrapper's context
	// (so paintBadge can also mutate ctx.unreadCount and re-render the list's
	// reactive badges). Everywhere else that wrapper is absent, so fall back to
	// window.bnShellData — present on every hub — which lets the desktop header
	// bell badge stay fresh site-wide, not just on the notifications page.
	function readRestData() {
		var wrap = findContext();
		if ( wrap ) {
			var raw = wrap.getAttribute( 'data-wp-context' );
			if ( raw ) {
				try {
					return JSON.parse( raw );
				} catch ( _e ) {
					// Fall through to the shell-data fallback below.
				}
			}
		}

		var shell = ( typeof window !== 'undefined' && window.bnShellData ) || null;
		if ( ! shell ) { return null; }
		// restNotifsUrl is the notifications collection with a query string
		// (…/me/notifications?per_page=5); strip the query to get the base the
		// restFetch '/unread-count' path is appended to.
		var base = ( shell.restNotifsUrl || '' ).split( '?' )[ 0 ];
		if ( ! base ) { return null; }
		return { restUrl: base, nonce: shell.restNonce || '' };
	}

	function paintBadge( count ) {
		var label = count > 99 ? '99+' : String( count );

		// The same number on the phone nav and on the left rail. Matched by the
		// notifications page's own address (as header/user-menu.js does), so a
		// badge on another item is never touched; the phone nav's first badge is
		// the fallback when the page has no bell to read the address from.
		var bell      = document.querySelector( '.bn-notification-bell-link' );
		var notifPath = bell ? bell.pathname : '';
		var phone     = document.querySelectorAll( '.bn-mobile-nav__badge' );
		Array.prototype.forEach.call( phone, function ( badge, index ) {
			var link = badge.closest( 'a[href]' );
			if ( notifPath ? ( link && link.pathname === notifPath ) : 0 === index ) {
				badge.textContent = label;
				badge.hidden = ! count || count <= 0;
			}
		} );
		if ( notifPath ) {
			// The rail prints its badge only when the count is above zero, so one is
			// made here when a first notification arrives in an open page.
			document.querySelectorAll( 'a.bn-rail__item[href]' ).forEach( function ( item ) {
				if ( item.pathname !== notifPath ) { return; }
				var railBadge = item.querySelector( '.bn-rail__badge' );
				if ( count > 0 && ! railBadge ) {
					railBadge = document.createElement( 'span' );
					railBadge.className = 'bn-rail__badge';
					item.appendChild( railBadge );
				}
				if ( railBadge ) {
					railBadge.textContent = label;
					railBadge.hidden = ! count || count <= 0;
				}
			} );
		}
		// Header pill (legacy bn-shell dropdown badge), if rendered by host theme.
		var pill = document.querySelector( '.bn-nav-notif-wrap .bn-nav-pill' );
		if ( pill ) {
			if ( count > 0 ) {
				pill.textContent = count > 99 ? '99+' : String( count );
				pill.hidden = false;
			} else {
				pill.hidden = true;
			}
		}
		// Desktop header bell badge (templates/blocks/notification-bell.php).
		// The badge element is only server-rendered when the count is > 0, so it
		// is updated in place when present, hidden when the count drops to 0, and
		// created inside the bell icon when a count first arrives — keeping it
		// live site-wide rather than only on the /notifications/ page.
		// Every bell on the page, not the first one: a theme may print the header
		// twice (BuddyX has a hidden small-screen copy before the visible one), and
		// updating only the first left the bell the member can see stale until a
		// reload.
		document.querySelectorAll( '.bn-notification-bell-link' ).forEach( function ( bellLink ) {
			var bellBadge = bellLink.querySelector( '.bn-notification-badge' );
			if ( count > 0 ) {
				if ( ! bellBadge ) {
					bellBadge = document.createElement( 'span' );
					bellBadge.className = 'bn-badge bn-notification-badge';
					bellBadge.setAttribute( 'data-tone', 'danger' );
					( bellLink.querySelector( '.bn-notification-bell-icon' ) || bellLink ).appendChild( bellBadge );
				}
				bellBadge.textContent = label;
				bellBadge.hidden = false;
			} else if ( bellBadge ) {
				bellBadge.hidden = true;
			}
		} );
		// Any data-wp-text="state.unreadLabel" elements will re-render
		// when ctx.unreadCount is mutated by the store; this paint pass
		// covers no-Interactivity DOM (the header pill + bell badge).
	}

	// silent: the caller plays the sound itself (a realtime notification).
	async function poll( silent ) {
		if ( document.hidden ) { return; }
		var ctx = readRestData();
		if ( ! ctx || ! ctx.restUrl ) { return; }

		try {
			var res = await restFetch( '/unread-count', {
				base: ctx.restUrl,
				nonce: ctx.nonce || '',
				method: 'GET',
				toastOnError: false,
			} );
			if ( ! res.ok ) { return; }
			var json = res.data;
			if ( ! json || typeof json.count === 'undefined' ) { return; }

			var fresh = Number( json.count ) || 0;
			paintBadge( fresh );

			// Play the notification sound when the poll detects newly-arrived
			// notifications (the count went up), so the "Play a sound" channel
			// works without realtime. A realtime notification plays it itself and
			// polls silently, so it never chimes twice. The first poll
			// only seeds lastPolledCount so an initial load with existing unread
			// items doesn't chime.
			if ( ! silent && null !== lastPolledCount && fresh > lastPolledCount ) {
				maybePlaySound();
			}
			lastPolledCount = fresh;

			// Sync the Interactivity context (in-place mutation) so
			// state.unreadLabel and state.badgeHidden re-evaluate.
			var wrap = findContext();
			if ( wrap ) {
				var current = readRestData();
				if ( current && current.unreadCount !== fresh ) {
					current.unreadCount = fresh;
					wrap.setAttribute( 'data-wp-context', JSON.stringify( current ) );
				}
			}
		} catch ( _e ) {
			// Network failure — try again next tick.
		}
	}

	function schedule() {
		if ( timerId ) { window.clearTimeout( timerId ); }
		var interval = realtimeLive ? LIVE_INTERVAL : ( ( Date.now() < hotUntil ) ? HOT_INTERVAL : COLD_INTERVAL );
		timerId = window.setTimeout( function () {
			poll().finally( schedule );
		}, interval );
	}

	function kickHot() {
		hotUntil = Date.now() + HOT_DURATION;
		// Reset the schedule so the next poll lands on the hot cadence. Not while
		// realtime is live: there is no hot mode then, and a reset on every click
		// would keep pushing the safety-net poll away.
		if ( ! realtimeLive ) {
			schedule();
		}
	}

	// Pro realtime seam. Sound: a soft chime when channels.sound is on and the
	// tab is visible; the asset is optional (bnShellData.notifSoundUrl).
	document.addEventListener( 'bn:realtime:notification-new', function () {
		poll( true );
		maybePlaySound();
	} );
	document.addEventListener( 'bn:realtime:connection', function ( event ) {
		var live = !! ( event && event.detail && 'connected' === event.detail.state );
		if ( live !== realtimeLive ) {
			realtimeLive = live;
			schedule();
		}
	} );

	var soundEnabledCache = null;
	async function getSoundEnabled() {
		if ( null !== soundEnabledCache ) { return soundEnabledCache; }
		try {
			var ctx = readRestData();
			if ( ! ctx || ! ctx.restUrl ) { return false; }
			// restUrl points at /me/notifications — derive the channels URL.
			var base = ctx.restUrl.replace( /\/me\/notifications.*$/, '/me/notification-channels' );
			var res = await restFetch( '', {
				base: base,
				nonce: ctx.nonce || '',
				method: 'GET',
				toastOnError: false,
			} );
			if ( ! res.ok ) { soundEnabledCache = false; return false; }
			var json = res.data;
			soundEnabledCache = !! ( json && json.channels && json.channels.sound );
			return soundEnabledCache;
		} catch ( _e ) {
			soundEnabledCache = false;
			return false;
		}
	}

	function maybePlaySound() {
		// A push and a poll can report the same notification moments apart: chime once.
		if ( document.hidden || Date.now() - lastChime < CHIME_GAP ) { return; }
		lastChime = Date.now();
		getSoundEnabled().then( function ( enabled ) {
			if ( ! enabled ) { return; }
			try {
				// Optional asset — paths under wp-content. If the file is
				// 404 the browser logs a warning; we swallow the rejection.
				var url = ( window.bnShellData && window.bnShellData.notifSoundUrl ) || '';
				if ( ! url ) { return; }
				var audio = new Audio( url );
				audio.volume = 0.4;
				var p = audio.play();
				if ( p && typeof p.catch === 'function' ) {
					p.catch( function () { /* autoplay blocked — ignore */ } );
				}
			} catch ( _e ) {
				// no-op
			}
		} );
	}

	// Re-poll on tab focus so the badge is fresh the moment the user
	// returns to the app.
	document.addEventListener( 'visibilitychange', function () {
		if ( ! document.hidden ) {
			poll();
			schedule();
		}
	} );

	// Mark a user action as a hot trigger (clicks, keypresses) so the
	// next 60s of polling runs at 5s cadence.
	document.addEventListener( 'click', kickHot, { passive: true, capture: true } );

	// Bootstrap the polling schedule (singleton — installed once above).
	schedule();
}

onNavReady( bootstrapNotifPolling, { once: true } );
