/**
 * BuddyNext beside MediaVerse's floating chat.
 *
 * Loaded on every page for a logged-in member (WPMediaVerseBridge::enqueue_message_bridge).
 *
 * 1. The profile Message button fires mvs:open-conversation. Where the chat panel is on the
 *    page it opens the conversation in place; where it is not (BuddyNext Messages, or a
 *    MediaVerse older than 2.8.0), this opens it on BuddyNext Messages.
 * 2. The chat fires mvs:unread-changed with its live unread count; every Messages badge
 *    (header, rail, phone bar) shows it.
 */
( function () {
	var cfg = window.bnMediaVerseChat || {};
	var base = cfg.messagesUrl || '';
	if ( ! base ) {
		return;
	}
	var messagesPath = new URL( base, window.location.href ).pathname;

	function openConversation( e ) {
		var detail = e && e.detail;
		// MediaVerse fires its 2.8.0 name and the legacy one with the same detail: act once.
		if ( ! detail || detail.bnHandled ) {
			return;
		}
		detail.bnHandled = true;
		if ( document.querySelector( '.mvs-chat-panel' ) ) {
			return;
		}
		var userId = parseInt( detail.userId, 10 );
		if ( userId > 0 ) {
			window.location.href = base + ( base.indexOf( '?' ) === -1 ? '?' : '&' ) + 'to=' + userId;
		}
	}
	document.addEventListener( 'mvs:open-conversation', openConversation );
	// shortcut: the pre-2.8.0 name, for older MediaVerse installs; drop once BuddyNext requires MediaVerse 2.9.0.
	document.addEventListener( 'mvs-open-conversation', openConversation );

	function isMessagesLink( el ) {
		var link = el && el.closest( 'a[href]' );
		return !! link && link.pathname === messagesPath;
	}

	function setBadge( holder, selector, className, label, count ) {
		var badge = holder.querySelector( selector );
		if ( ! badge && count > 0 ) {
			badge = document.createElement( 'span' );
			badge.className = className;
			holder.appendChild( badge );
		}
		if ( badge ) {
			badge.textContent = label;
			badge.hidden = count <= 0;
		}
	}

	function paint( count ) {
		var label = count > 99 ? '99+' : String( count );
		var i18n = window.wp && window.wp.i18n;

		document.querySelectorAll( 'a.bn-header-msg' ).forEach( function ( link ) {
			if ( ! isMessagesLink( link ) ) {
				return;
			}
			setBadge( link.querySelector( '.bn-header-msg__icon' ) || link, '.bn-header-msg__badge', 'bn-badge bn-header-msg__badge', label, count );
			var badge = link.querySelector( '.bn-header-msg__badge' );
			if ( badge ) {
				badge.setAttribute( 'data-tone', 'danger' );
				badge.setAttribute( 'aria-hidden', 'true' );
			}
			if ( i18n ) {
				link.setAttribute(
					'aria-label',
					count > 0
						/* translators: %d: unread direct-message count */
						? i18n.sprintf( i18n._n( '%d unread message', '%d unread messages', count, 'buddynext' ), count )
						: i18n.__( 'Messages', 'buddynext' )
				);
			}
		} );
		document.querySelectorAll( 'a.bn-rail__item' ).forEach( function ( item ) {
			if ( isMessagesLink( item ) ) {
				setBadge( item, '.bn-rail__badge', 'bn-rail__badge', label, count );
			}
		} );
		// The phone bar prints its badge (hidden at 0) only on the slots that carry one.
		document.querySelectorAll( '.bn-mobile-nav__badge' ).forEach( function ( badge ) {
			if ( isMessagesLink( badge ) ) {
				badge.textContent = label;
				badge.hidden = count <= 0;
			}
		} );
		// Messages in the phone bar's More sheet: its row, and the sum More shows.
		document.querySelectorAll( 'a.bn-mobile-more__link' ).forEach( function ( link ) {
			if ( ! isMessagesLink( link ) ) {
				return;
			}
			var more = document.querySelector( '[data-bn-more-toggle]' );
			var sum = Math.max( 0, ( parseInt( more && more.dataset.bnBadge, 10 ) || 0 ) - ( parseInt( link.dataset.bnBadge, 10 ) || 0 ) + count );
			link.dataset.bnBadge = String( count );
			setBadge( link, '.bn-mobile-more__badge', 'bn-badge bn-mobile-more__badge', label, count );
			link.querySelector( '.bn-mobile-more__badge' )?.setAttribute( 'data-tone', 'danger' );
			if ( more ) {
				more.dataset.bnBadge = String( sum );
				setBadge( more, '.bn-mobile-nav__badge', 'bn-mobile-nav__badge', sum > 99 ? '99+' : String( sum ), sum );
			}
		} );
	}

	document.addEventListener( 'mvs:unread-changed', function ( e ) {
		var count = parseInt( e && e.detail && e.detail.unread, 10 );
		if ( count >= 0 ) {
			paint( count );
		}
	} );
} )();
