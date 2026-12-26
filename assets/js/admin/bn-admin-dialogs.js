/**
 * BuddyNext admin — shared dialog helpers (confirm modal + toast).
 *
 * Replaces native browser `confirm()` / `alert()` per Wbcom plugin-dev rule:
 * "NEVER emit browser alerts. Global toast utility only" and
 * "No `window.alert()` / `window.confirm()` anywhere".
 *
 * Usage:
 *   1. Declarative (no JS): add `data-bn-confirm="Are you sure?"` to any
 *      <a>, <button>, or <form>. Click is intercepted; user gets a modal.
 *      Optional: data-bn-confirm-tone="danger" | "warn" | "neutral",
 *                data-bn-confirm-title="…",
 *                data-bn-confirm-ok="Delete",
 *                data-bn-confirm-cancel="Cancel",
 *                data-bn-confirm-require="DELETE" (the owner types it to enable the button),
 *                data-bn-confirm-require-label="Type DELETE to confirm",
 *                data-bn-confirm-when="<selector>" (ask only while the element's form
 *                matches it, e.g. a destructive checkbox being switched on).
 *   A form input marked data-bn-confirm-field receives the -require word once the
 *   owner confirms, so the server can insist on it too.
 *
 *   2. Imperative:
 *      bnConfirm({ title, message, tone, okLabel, cancelLabel })
 *        .then(ok => ok && doThing());
 *      The front-end shell's keys work too: body, confirmLabel, tone 'default'.
 *      bnToast('Saved', 'success' | 'error' | 'info');
 *      bnToast('Saved', { tone: 'success', timeout: 3000, persist: false }); // the front-end shape
 *
 * Loaded by AssetService on every BuddyNext admin page so handlers fire
 * regardless of which tab is rendering.
 */
( function () {
	'use strict';

	var { __ } = wp.i18n;

	function el( tag, attrs, text ) {
		var node = document.createElement( tag );
		if ( attrs ) {
			Object.keys( attrs ).forEach( function ( key ) {
				if ( key === 'class' ) {
					node.className = attrs[ key ];
				} else if ( key === 'role' || key.indexOf( 'aria-' ) === 0 || key.indexOf( 'data-' ) === 0 ) {
					node.setAttribute( key, attrs[ key ] );
				} else {
					node[ key ] = attrs[ key ];
				}
			} );
		}
		if ( text != null ) {
			node.textContent = text;
		}
		return node;
	}

	// ── Modal ─────────────────────────────────────────────────────────────

	function ensureRoot( id, className ) {
		var root = document.getElementById( id );
		if ( root ) {
			return root;
		}
		root = el( 'div', { id: id, 'class': className || '' } );
		document.body.appendChild( root );
		return root;
	}

	function createModal( opts ) {
		var tone = ( opts.tone || 'neutral' ).toString();

		var backdrop = el( 'div', { 'class': 'bn-dialog-backdrop', role: 'dialog', 'aria-modal': 'true', 'aria-labelledby': 'bn-dialog-title' } );
		var dialog   = el( 'div', { 'class': 'bn-dialog bn-dialog--' + tone } );

		var head  = el( 'header', { 'class': 'bn-dialog__head' } );
		var title = el( 'h2', { 'class': 'bn-dialog__title', id: 'bn-dialog-title' }, opts.title || __( 'Confirm', 'buddynext' ) );
		head.appendChild( title );

		// message is text by default (textContent, injection-safe). A caller that has
		// already escaped its dynamic values can pass html:true to render a small
		// structured body (e.g. a list of what a reset would change).
		var body = el( 'div', { 'class': 'bn-dialog__body' } );
		if ( opts.html ) {
			body.innerHTML = opts.message || '';
		} else {
			body.textContent = opts.message || '';
		}

		// Typed confirmation. When `requireText` is set the dialog grows a text
		// input and the confirm button stays disabled until the typed value
		// matches it exactly. Used as the SECOND gate on bulk destructive
		// actions: a second plain "are you sure?" trains people to double-click,
		// whereas you cannot type "47" without having read that it is 47.
		var confirmInput = null;
		if ( opts.requireText ) {
			var inputId = 'bn-dialog-confirm-input';
			var field   = el( 'div', { 'class': 'bn-dialog__confirm-field' } );

			if ( opts.requireLabel ) {
				field.appendChild( el( 'label', { 'class': 'bn-dialog__confirm-label', htmlFor: inputId }, opts.requireLabel ) );
			}

			confirmInput = el( 'input', {
				type: 'text',
				id: inputId,
				'class': 'bn-dialog__confirm-input',
				autocomplete: 'off',
				// Digits are the common case (a count) but the field also takes
				// names, so keep the keyboard generic rather than numeric-only.
				'aria-describedby': 'bn-dialog-title',
			} );
			field.appendChild( confirmInput );
			body.appendChild( field );
		}

		var foot = el( 'footer', { 'class': 'bn-dialog__foot' } );
		// An EXPLICIT empty cancelLabel requests a single-button, dismiss-only dialog
		// (e.g. a "nothing to do" acknowledgement) — otherwise the empty label fell
		// through to the default "Cancel" and sat next to an ok button whose label was
		// also "Cancel", showing two identical buttons (card 10320607233). Omitting
		// cancelLabel entirely still gives the default Cancel.
		var cancelBtn = '' === opts.cancelLabel
			? null
			: el( 'button', { type: 'button', 'class': 'bn-dialog__cancel' }, opts.cancelLabel || __( 'Cancel', 'buddynext' ) );
		var okBtn     = el( 'button', { type: 'button', 'class': 'bn-dialog__ok',     'data-tone': tone }, opts.okLabel || __( 'Confirm', 'buddynext' ) );
		if ( cancelBtn ) { foot.appendChild( cancelBtn ); }
		foot.appendChild( okBtn );

		dialog.appendChild( head );
		dialog.appendChild( body );
		dialog.appendChild( foot );
		backdrop.appendChild( dialog );

		var root = ensureRoot( 'bn-admin-dialog-root' );
		while ( root.firstChild ) {
			root.removeChild( root.firstChild );
		}
		root.appendChild( backdrop );

		return {
			backdrop: backdrop,
			okBtn:    okBtn,
			cancelBtn: cancelBtn,
			confirmInput: confirmInput,
			destroy:  function () {
				while ( root.firstChild ) {
					root.removeChild( root.firstChild );
				}
			},
		};
	}

	/**
	 * Accept the front-end shell's bnConfirm keys too ({ title, body, tone,
	 * confirmLabel, cancelLabel }, assets/js/shell/dialog.js), so an add-on that
	 * follows the documented signature gets its text and labels in wp-admin as
	 * well: body for message, confirmLabel for okLabel, and the shell's
	 * 'default' tone as this dialog's 'neutral'.
	 *
	 * @param {Object} opts Caller options.
	 * @return {Object} Options in this dialog's keys.
	 */
	function normaliseOpts( opts ) {
		var out = Object.assign( {}, opts || {} );
		if ( undefined === out.message && undefined !== out.body ) {
			out.message = out.body;
		}
		if ( undefined === out.okLabel && undefined !== out.confirmLabel ) {
			out.okLabel = out.confirmLabel;
		}
		if ( 'default' === out.tone ) {
			out.tone = 'neutral';
		}
		return out;
	}

	function bnConfirm( opts ) {
		opts = normaliseOpts( opts );
		return new Promise( function ( resolve ) {
			var m = createModal( opts );
			// WebKit does not focus a button on click, so activeElement is <body>: the click being dispatched names the opener.
			var lastActive = document.activeElement;
			if ( ! lastActive || lastActive === document.body ) {
				var openerEvent = window.event;
				lastActive = openerEvent && openerEvent.target && openerEvent.target.closest
					? openerEvent.target.closest( 'button, a[href], [role="button"], input, select, textarea, [tabindex]' )
					: null;
			}

			// Tab stays inside the dialog (aria-modal promises it). The shared trap is
			// set by the modal-a11y module on BuddyNext screens; off-hub screens that
			// only load this script keep Escape and focus return.
			var releaseTrap = 'function' === typeof window.bnTrapFocus ? window.bnTrapFocus( m.backdrop ) : null;

			function close( result ) {
				document.removeEventListener( 'keydown', onKey );
				if ( releaseTrap ) {
					releaseTrap();
				}
				m.destroy();
				if ( lastActive && typeof lastActive.focus === 'function' ) {
					lastActive.focus();
				}
				resolve( result );
			}

			// When requireText is set, "confirmed" means the typed value matches.
			// Enter is gated on the SAME predicate as the button — otherwise the
			// typed gate would be defeated by the key that dismisses the first
			// dialog, which is exactly the double-click reflex it exists to stop.
			var requireText = opts.requireText ? String( opts.requireText ) : '';
			var input       = m.confirmInput;

			function satisfied() {
				return '' === requireText || ( !! input && input.value.trim() === requireText );
			}

			function syncOk() {
				if ( '' !== requireText ) {
					m.okBtn.disabled = ! satisfied();
				}
			}

			function onKey( e ) {
				if ( e.key === 'Escape' ) {
					close( false );
				} else if ( e.key === 'Enter' && satisfied() && ! ( e.target && e.target.closest && e.target.closest( 'button' ) ) ) {
					// Enter on a button is that button's own press: Enter on Cancel cancels, it never confirms.
					close( true );
				}
			}

			m.okBtn.addEventListener( 'click', function () {
				if ( satisfied() ) { close( true ); }
			} );
			if ( m.cancelBtn ) { m.cancelBtn.addEventListener( 'click', function () { close( false ); } ); }
			m.backdrop.addEventListener( 'click', function ( e ) {
				if ( e.target === m.backdrop ) { close( false ); }
			} );
			document.addEventListener( 'keydown', onKey );

			if ( input ) {
				syncOk();
				input.addEventListener( 'input', syncOk );
			}

			// Focus the field the member has to act on, not the button they
			// cannot use yet.
			// A destructive or warning confirm with nothing to type opens on Cancel, the safe choice, not on the button that destroys.
			setTimeout( function () {
				( input || ( ( 'danger' === opts.tone || 'warn' === opts.tone ) && m.cancelBtn ? m.cancelBtn : m.okBtn ) ).focus();
			}, 0 );
		} );
	}

	// ── Toast ─────────────────────────────────────────────────────────────

	/*
	 * One signature on both surfaces: the front-end shell's bnToast( message, opts ), where
	 * opts is a tone string or { tone|type, timeout, persist }, and the older positional
	 * bnToast( message, tone, timeoutMs ) that admin screens still use.
	 */
	function bnToast( message, tone, timeoutMs ) {
		var cfg = ( tone && 'object' === typeof tone ) ? tone : { tone: tone, timeout: timeoutMs };
		var name = cfg.tone || cfg.type || 'info';
		var kind = ( 'error' === name || 'danger' === name ) ? 'error'
			: ( 'warn' === name || 'warning' === name ) ? 'warning'
			: ( 'success' === name ? 'success' : 'info' );
		var root = ensureRoot( 'bn-admin-toast-root', 'bn-toast-root' );
		var toast = el( 'div', { 'class': 'bn-toast bn-toast--' + kind, role: 'error' === kind ? 'alert' : 'status' }, message );
		root.appendChild( toast );

		// Force reflow so the transition fires.
		// eslint-disable-next-line no-unused-expressions
		toast.offsetWidth;
		toast.classList.add( 'is-visible' );

		var close = function () {
			toast.classList.remove( 'is-visible' );
			setTimeout( function () {
				if ( toast.parentNode ) { toast.parentNode.removeChild( toast ); }
			}, 250 );
		};
		if ( true === cfg.persist ) {
			toast.addEventListener( 'click', close );
			return;
		}
		setTimeout( close, typeof cfg.timeout === 'number' ? cfg.timeout : ( 'error' === kind ? 6000 : 4000 ) );
	}

	// ── Declarative click interception ────────────────────────────────────

	function delegate( e ) {
		var target = e.target.closest( '[data-bn-confirm]' );
		if ( ! target ) {
			return;
		}
		if ( target.dataset.bnConfirmed === '1' ) {
			delete target.dataset.bnConfirmed;
			return;
		}

		/*
		 * This dialog's contract is `data-bn-confirm="<the message>"` - the attribute VALUE is
		 * the text we show. A screen with a richer dialog of its own uses the attribute as a
		 * FLAG instead (data-bn-confirm="1") and puts the real content in -title / -body /
		 * -label, sometimes with extra fields (the Members screen collects a suspension reason).
		 *
		 * We delegate on CLICK; those screens bind on SUBMIT. Click wins. So this handler was
		 * intercepting their forms, calling stopImmediatePropagation(), and rendering the flag
		 * itself as the message - the admin got a generic "Confirm action / Are you sure?" (or a
		 * bare "1") and never saw WHICH MEMBER they were about to suspend. Their own modal, with
		 * the member's name already in it, never opened.
		 *
		 * A bare flag is not a message. If there is no message here, this element is not ours -
		 * leave it for the dialog that owns it.
		 */
		var message = target.dataset.bnConfirm;
		if ( ! message || message === '1' || message === 'true' ) {
			return;
		}

		var when = target.dataset.bnConfirmWhen;
		if ( when && ! ( target.form || target.closest( 'form' ) || document ).querySelector( when ) ) {
			return;
		}

		e.preventDefault();
		e.stopImmediatePropagation();

		bnConfirm( {
			title:       target.dataset.bnConfirmTitle  || __( 'Confirm action', 'buddynext' ),
			message:     message,
			tone:        target.dataset.bnConfirmTone   || 'neutral',
			okLabel:     target.dataset.bnConfirmOk     || __( 'Confirm', 'buddynext' ),
			cancelLabel: target.dataset.bnConfirmCancel || __( 'Cancel', 'buddynext' ),
			requireText:  target.dataset.bnConfirmRequire || '',
			requireLabel: target.dataset.bnConfirmRequireLabel || '',
		} ).then( function ( ok ) {
			if ( ! ok ) {
				return;
			}
			target.dataset.bnConfirmed = '1';
			// A form that checks the typed word on the server gets it in its
			// [data-bn-confirm-field] input.
			var field = target.dataset.bnConfirmRequire ? ( target.form || target.closest( 'form' ) || document ).querySelector( '[data-bn-confirm-field]' ) : null;
			if ( field ) {
				field.value = target.dataset.bnConfirmRequire;
			}
			if ( target.tagName === 'FORM' ) {
				target.submit();
			} else {
				target.click();
			}
		} );
	}

	// ── Notice handling — auto-clear URL params + auto-fade ───────────────

	/**
	 * One-shot "flash" query params — the result of a POST → redirect → GET.
	 *
	 * Every BN admin screen signals the outcome of an action by redirecting
	 * back with a param the next render turns into a notice. That param has
	 * done its job the moment the page paints, so it is stripped from the
	 * address bar; leaving it there means a refresh (or a bookmark, or the
	 * browser restoring the tab) re-shows "Space archived." for a space
	 * nobody just archived.
	 *
	 * This list is the DEFAULT on any BN admin screen (`?page=buddynext…`) — a
	 * screen does not have to opt in. It exists because the opt-in attribute
	 * alone was whack-a-mole: every new admin surface re-introduced the bug
	 * until someone remembered the attribute.
	 *
	 * Rules for adding to it:
	 * - Only params that carry an OUTCOME (saved / deleted / error / msg).
	 * - NEVER a param that carries STATE — page, tab, view, paged, s,
	 *   orderby, status, type, scope, or any entity id. Stripping one of
	 *   those silently changes what the screen shows on refresh.
	 * - Prefer reusing a name already on this list over inventing a new one;
	 *   a new surface that redirects with `?saved=1` is covered for free.
	 *
	 * Anything genuinely unusual can still opt in per-notice with
	 * `data-bn-clear-param="foo bar"` (space-separated), which is merged in
	 * below.
	 *
	 * @type {string[]}
	 */
	var FLASH_PARAMS = [
		// Generic outcome verbs.
		'saved', 'updated', 'created', 'deleted', 'removed', 'toggled',
		'archived', 'restored', 'reset', 'revoked', 'cancelled', 'refunded',
		'extended', 'dispatched', 'queued', 'applied', 'duplicated',
		'imported', 'exported', 'sent', 'tested', 'bulk_done',
		// Outcome carriers.
		'done', 'error', 'fail', 'ok', 'success', 'notice', 'message', 'msg',
		// Surface-specific outcomes already in use.
		'test_sent', 'step_added', 'order_added', 'tax_saved', 'coupon_saved',
		'coupon_error', 'gate_saved', 'gate_error', 'refund_error',
		'extend_err', 'reminders', 'cat_msg',
		// BN-namespaced outcomes.
		'bn_done', 'bn_error', 'bn_msg', 'bn_notice', 'bn_appearance',
		'bn_tools', 'bn_roles', 'bn_recommended', 'bn_pf_notice',
		'bn_isolation', 'bn_intctl', 'bn_skipped', 'bn_sent',
		'bn_conflict_hub', 'bn_conflict_kind', 'bn_conflict_other',
		'bn_conflict_page', 'bn_conflict_slug'
	];

	/**
	 * Params that carry STATE — which screen you are on and what it is showing.
	 *
	 * The complement of FLASH_PARAMS, and the safety rail for the sweep below.
	 * Stripping one of these silently changes what the screen shows on refresh —
	 * a lost filter, tab or page — which is worse than the notice this whole
	 * mechanism exists to suppress. Anything here is never removed.
	 *
	 * @type {string[]}
	 */
	var STATE_PARAMS = [
		// Navigation.
		'page', 'tab', 'subtab', 'view', 'section',
		// Listing state.
		'paged', 's', 'orderby', 'order', 'status', 'type', 'scope', 'role', 'filter',
		'log_type', 'log_page', 'inv_status', 'inv_paged', 'gated_paged',
		'mod_type', 'mod_sort', 'mod_reason', 'mod_page', 'space_q',
		'bn_page', 'bn_nav_scope', 'bn_event_page', 'bn_event_bucket',
		'bn_files_page', 'bn_folder', 'bn_folder_page', 'bn_q', 'bn_sf_q', 'bn_tab',
		// The thing being acted on.
		'action', 'edit', 'edit_post', 'edit_cat', 'edit_type', 'add_group',
		'user_id', 'uid', 'sid', 'bid', 'tier_id', 'space_id', 'subscription_id',
		'session_id', 'invoice', 'plan', 'author_id', 'category_id', 'parent_id', 'id',
		'date_from', 'date_to', 'from', 'to', 'window', 'until',
		// WordPress' own.
		'_wpnonce', '_wp_http_referer', 'token'
	];

	/**
	 * Strip one-shot flash params from the current URL via
	 * history.replaceState so a refresh doesn't re-show the notice.
	 *
	 * Strips `FLASH_PARAMS` by default, plus anything a notice opts into with
	 * `data-bn-clear-param="updated tested reset"` (space-separated list).
	 */
	function stripNoticeParams() {
		if ( ! window.history || ! window.history.replaceState ) {
			return;
		}
		var url = new URL( window.location.href );

		// The default list applies to BN-owned admin screens only. This helper
		// also loads on the three Learnomy screens the community-link card
		// renders on (by script dependency) — rewriting another plugin's URL
		// from a list we maintain is not ours to do. An opt-in
		// `data-bn-clear-param` still works everywhere, because there the
		// screen asked for it.
		var page   = url.searchParams.get( 'page' ) || '';
		var onBnScreen = 0 === page.indexOf( 'buddynext' );
		var params     = onBnScreen ? FLASH_PARAMS.slice() : [];

		/*
		 * The sweep, and the reason this is not just a longer list.
		 *
		 * FLASH_PARAMS only covers names someone thought to enumerate. It shipped
		 * without `bn_demo`, so "Demo data installed." kept re-showing on every
		 * refresh of Platform -> Tools — the same bug the list was meant to end,
		 * on the one screen nobody re-tested. A list of instances cannot close a
		 * class.
		 *
		 * So: when a BN admin screen has actually rendered a notice, anything in
		 * the URL that is not known STATE has done its job and comes out, named or
		 * not. A flash param invented next year is handled the first time it shows
		 * a notice, with nobody having to remember anything.
		 *
		 * Gated on a notice being present so an ordinary page load never has its
		 * URL touched, and floored by STATE_PARAMS so the sweep can never take a
		 * filter or a page number with it.
		 */
		if ( onBnScreen && document.querySelector( '.bn-notice' ) ) {
			// A field of a filter (GET) form on this screen is state too, so a
			// screen's own filters survive without being listed above.
			var state = STATE_PARAMS.slice();
			document.querySelectorAll( 'form:not([method="post" i]) [name]' ).forEach( function ( field ) {
				state.push( field.name );
			} );
			url.searchParams.forEach( function ( _value, key ) {
				if ( state.indexOf( key ) === -1 && params.indexOf( key ) === -1 ) {
					params.push( key );
				}
			} );
		}

		document.querySelectorAll( '[data-bn-clear-param]' ).forEach( function ( node ) {
			node.getAttribute( 'data-bn-clear-param' ).split( /\s+/ ).forEach( function ( p ) {
				if ( p ) {
					params.push( p );
				}
			} );
		} );
		var changed = false;
		params.forEach( function ( p ) {
			if ( url.searchParams.has( p ) ) {
				url.searchParams.delete( p );
				changed = true;
			}
		} );
		if ( changed ) {
			window.history.replaceState( {}, '', url.toString() );
		}
	}

	/**
	 * Auto-dismiss notices that opt in with `data-bn-auto-dismiss="ms"`
	 * (default 5000ms). Smoothly fades + removes the element.
	 */
	function autoDismissNotices() {
		document.querySelectorAll( '[data-bn-auto-dismiss]' ).forEach( function ( node ) {
			var ms = parseInt( node.getAttribute( 'data-bn-auto-dismiss' ), 10 );
			if ( isNaN( ms ) || ms <= 0 ) { ms = 5000; }
			setTimeout( function () {
				node.style.transition = 'opacity 250ms ease, transform 250ms ease';
				node.style.opacity    = '0';
				node.style.transform  = 'translateY(-4px)';
				setTimeout( function () {
					if ( node.parentNode ) { node.parentNode.removeChild( node ); }
				}, 280 );
			}, ms );
		} );
	}

	/**
	 * Make every admin flash notice dismissible.
	 *
	 * A `.bn-notice` is rendered from a `?msg=` flash after a save or a delete and
	 * then sat on screen forever: no close control, no timeout, so the only way to
	 * clear "Member type deleted." was to navigate away. Core's own notices have
	 * had a dismiss button since 4.2 and owners expect one.
	 *
	 * Applied here rather than in each of the eleven render sites so a new notice
	 * anywhere inherits the behaviour without remembering to ask for it. The
	 * button is added by script on purpose: with JS off there is nothing to press,
	 * and a dead × would be worse than none.
	 *
	 * Only success auto-dismisses: it is the one tone that is always a transient
	 * "that worked" flash. Error, warning and info stay until dismissed. An error
	 * the owner has not read is the reason they are still on the screen, and a
	 * warning or info is often a standing statement about current state (the
	 * App Store 4.8 "Apple sign-in missing" caution, a missing free plan) that
	 * vanished 12s after load before anyone scrolled to it. A non-success notice
	 * that really is transient opts in with `data-bn-auto-dismiss`
	 * (autoDismissNotices()).
	 */
	function initNotices() {
		// Long enough to still be there when an owner looks back after clicking
		// away. A success flash that clears in a couple of seconds is the same
		// complaint in reverse -- they see something appear and never learn what
		// it said. The hover/focus pause below covers the reader who is slower
		// still, and the dismiss button covers everyone who wants it gone now.
		var AUTO_DISMISS_MS = 12000;

		document.querySelectorAll( '.bn-notice' ).forEach( function ( notice ) {
			if ( notice.dataset.bnNoticeWired ) {
				return;
			}
			notice.dataset.bnNoticeWired = '1';

			var isError     = notice.classList.contains( 'bn-notice-error' );
			var isTransient = notice.classList.contains( 'bn-notice-success' );

			// Announce it: a flash the owner never sees is the same bug in a
			// different form. Errors assert so a screen reader interrupts.
			if ( ! notice.hasAttribute( 'role' ) ) {
				notice.setAttribute( 'role', isError ? 'alert' : 'status' );
			}

			var close = document.createElement( 'button' );
			close.type      = 'button';
			close.className = 'bn-notice__dismiss';
			close.setAttribute( 'aria-label', wp.i18n.__( 'Dismiss this notice', 'buddynext' ) );
			close.innerHTML = '<span aria-hidden="true">&times;</span>';

			function dismiss() {
				if ( ! notice.parentNode ) {
					return;
				}
				notice.remove();
			}

			close.addEventListener( 'click', dismiss );
			notice.appendChild( close );

			if ( isTransient ) {
				var timer = window.setTimeout( dismiss, AUTO_DISMISS_MS );
				// Reading it should not race the timer.
				notice.addEventListener( 'mouseenter', function () {
					window.clearTimeout( timer );
				} );
				notice.addEventListener( 'focusin', function () {
					window.clearTimeout( timer );
				} );
			}
		} );
	}

	// ── Restore-defaults: list what changes, then submit ──────────────────

	function restoreDefaults( e ) {
		var btn = e.target.closest( '[data-bn-restore-defaults]' );
		if ( ! btn || btn.dataset.bnConfirmed === '1' ) {
			if ( btn ) { delete btn.dataset.bnConfirmed; }
			return;
		}
		e.preventDefault();
		e.stopImmediatePropagation();

		var data;
		try {
			data = JSON.parse( btn.dataset.bnRestoreDefaults || '{}' );
		} catch ( err ) {
			data = { changes: [], i18n: {} };
		}
		var t = data.i18n || {};

		// Nothing differs from default — say so and do nothing (no reset submitted).
		if ( ! data.changes || ! data.changes.length ) {
			bnConfirm( {
				title:       t.title || __( 'Restore default settings?', 'buddynext' ),
				message:     t.noChange || __( 'This tab already uses the default settings.', 'buddynext' ),
				tone:        'neutral',
				// One dismiss button. Nothing changes, so this is an acknowledgement,
				// not a choice — a distinct "Close", never a second "Cancel".
				okLabel:     t.close || __( 'Close', 'buddynext' ),
				cancelLabel: '',
			} );
			return;
		}

		// Build the "what changes" list: label, current -> default, for each.
		var rows = data.changes.map( function ( c ) {
			return '<li><strong>' + esc( c.label ) + '</strong>: ' +
				esc( t.current || 'now' ) + ' ' + esc( c.current ) + ' → ' +
				esc( t.toDefault || 'default' ) + ' ' + esc( c.default ) + '</li>';
		} ).join( '' );
		var message = '<p>' + esc( t.intro || 'These settings will return to their defaults:' ) + '</p>' +
			'<ul class="bn-restore-list">' + rows + '</ul>' +
			'<p class="bn-restore-owner-note">' + esc( t.ownerNote || '' ) + '</p>';

		bnConfirm( {
			title:       t.title || __( 'Restore default settings?', 'buddynext' ),
			message:     message,
			html:        true,
			tone:        'warn',
			okLabel:     t.confirm || __( 'Restore defaults', 'buddynext' ),
			cancelLabel: t.cancel || __( 'Cancel', 'buddynext' ),
		} ).then( function ( ok ) {
			if ( ! ok ) {
				return;
			}
			btn.dataset.bnConfirmed = '1';
			if ( btn.form ) {
				btn.form.submit();
			}
		} );
	}

	/**
	 * Escape a string for safe insertion into the dialog markup.
	 *
	 * @param {string} s Raw text.
	 * @return {string} Escaped text.
	 */
	function esc( s ) {
		var d = document.createElement( 'div' );
		d.textContent = s == null ? '' : String( s );
		return d.innerHTML;
	}

	function init() {
		document.addEventListener( 'click',  restoreDefaults, true );
		document.addEventListener( 'click',  delegate, true );
		document.addEventListener( 'submit', delegate, true );

		initNotices();

		document.querySelectorAll( '[data-bn-toast]' ).forEach( function ( node ) {
			bnToast( node.dataset.bnToast, node.dataset.bnToastTone || 'info' );
			node.removeAttribute( 'data-bn-toast' );
		} );

		stripNoticeParams();
		autoDismissNotices();

		// Navigate-on-change select (used by Hub's wide-layout picker).
		document.querySelectorAll( '[data-bn-navigate-on-change]' ).forEach( function ( select ) {
			select.addEventListener( 'change', function () {
				if ( select.value ) {
					window.location.href = select.value;
				}
			} );
		} );

		// Rail filter — type-to-narrow a list. Looks up the controlled
		// container via aria-controls and hides items whose visible text
		// doesn't contain the query. Group headings hide when every item
		// in their group is filtered out (computed via the next-siblings
		// chain — a group is a .bn-email-editor__rail-group followed by
		// .bn-split__rail-item rows until the next group div).
		document.querySelectorAll( '[data-bn-rail-filter]' ).forEach( function ( input ) {
			var targetId = input.getAttribute( 'aria-controls' );
			var target   = targetId ? document.getElementById( targetId ) : null;
			if ( ! target ) { return; }

			input.addEventListener( 'input', function () {
				var q = input.value.trim().toLowerCase();
				var items = target.querySelectorAll( '.bn-split__rail-item' );
				items.forEach( function ( a ) {
					var text = a.textContent.toLowerCase();
					a.hidden = q !== '' && text.indexOf( q ) === -1;
				} );
				// Toggle group visibility based on whether any sibling is shown.
				target.querySelectorAll( '.bn-email-editor__rail-group' ).forEach( function ( g ) {
					var any = false;
					var sib = g.nextElementSibling;
					while ( sib && ! sib.classList.contains( 'bn-email-editor__rail-group' ) ) {
						if ( ! sib.hidden ) { any = true; break; }
						sib = sib.nextElementSibling;
					}
					g.hidden = ! any;
				} );
			} );
		} );
	}

	window.bnConfirm = bnConfirm;
	window.bnToast   = bnToast;

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
} )();
