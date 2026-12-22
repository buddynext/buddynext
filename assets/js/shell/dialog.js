/* BuddyNext — Shared dialog primitives.
 *
 * Provides accessible replacements for the native window.confirm,
 * window.prompt, and ad-hoc toast surfaces. Built on the v2 design system
 * primitives in assets/css/bn-base.css:
 *
 *   .bn-modal-backdrop  +  .bn-modal__panel[data-tone]
 *   .bn-toast-container +  .bn-toast--{success,error}
 *
 * All three helpers are framework-agnostic — they use plain DOM APIs so
 * they work both inside WP Interactivity generator actions (via `yield`)
 * and inside ordinary async event handlers (via `await`).
 *
 * Security: all caller-supplied strings (title, body, button labels,
 * placeholders) are written via .textContent / .placeholder / .value
 * setters. No innerHTML is used on translated or user-controlled text.
 */

import { trapFocus, returnFocus, dialogOpener } from '@buddynext/focus-trap';

export { trapFocus, dialogOpener };

/**
 * Read a shell-level translated string from window.bnShellData.i18n, falling
 * back to the English literal when the dictionary (or key) is absent.
 *
 * dialog.js is framework-agnostic — it is NOT an Interactivity Script Module, so
 * it cannot read a per-store wp_interactivity_state() i18n dict. Its own default
 * labels, and the report-reason list that no caller can reach, are translated
 * server-side in PageRouter ($bn_shell_data['i18n']) and read here. Callers that
 * pass a translated opt still override the default; this only localizes the
 * fallbacks and the internal report-reason strings.
 *
 * @param {string} key      Dictionary key (see PageRouter $bn_shell_data['i18n']).
 * @param {string} fallback English fallback when the dictionary is unavailable.
 * @return {string}
 */
function si( key, fallback ) {
	const dict = ( typeof window !== 'undefined' && window.bnShellData && window.bnShellData.i18n ) || {};
	return ( typeof dict[ key ] === 'string' && dict[ key ] ) ? dict[ key ] : fallback;
}

/**
 * Build the modal frame shared by bnConfirm and bnPrompt.
 *
 * @param {Object} opts
 * @param {string} opts.title         Modal title (required).
 * @param {string} [opts.body]        Optional body copy. `message` is accepted as an alias.
 * @param {string} [opts.message]     Alias for `body` — tolerated so a caller that passes the
 *                                    common `{ message }` shape can never render an empty modal.
 * @param {string} [opts.tone]        'danger' | 'default'.
 * @param {string} [opts.confirmLabel]
 * @param {string} [opts.cancelLabel]
 * @param {HTMLElement} [opts.extraNode] Optional node inserted into the body (e.g. textarea).
 * @return {{ backdrop: HTMLElement, panel: HTMLElement, confirmBtn: HTMLButtonElement, cancelBtn: HTMLButtonElement, closeBtn: HTMLButtonElement, titleId: string }}
 */
function buildModalFrame( opts ) {
	const tone         = opts.tone || 'default';
	const confirmLabel = opts.confirmLabel || si( 'confirm', 'Confirm' );
	const cancelLabel  = opts.cancelLabel || si( 'cancel', 'Cancel' );

	const titleId = 'bn-modal-title-' + Math.random().toString( 36 ).slice( 2, 10 );

	const backdrop = document.createElement( 'div' );
	backdrop.className = 'bn-modal-backdrop';

	const panel = document.createElement( 'div' );
	panel.className = 'bn-modal__panel';
	panel.setAttribute( 'role', 'dialog' );
	panel.setAttribute( 'aria-modal', 'true' );
	panel.setAttribute( 'aria-labelledby', titleId );
	if ( tone === 'danger' ) {
		panel.setAttribute( 'data-tone', 'danger' );
	}
	// A confirm or prompt is the compact tier (420px); a form keeps the default 480px.
	if ( opts.size ) {
		panel.setAttribute( 'data-size', opts.size );
	}

	// Head.
	const head = document.createElement( 'div' );
	head.className = 'bn-modal__head';

	const titleEl = document.createElement( 'h2' );
	titleEl.className = 'bn-modal__title';
	titleEl.id = titleId;
	titleEl.textContent = opts.title || '';
	head.appendChild( titleEl );

	const closeBtn = document.createElement( 'button' );
	closeBtn.type = 'button';
	closeBtn.className = 'bn-modal__close';
	closeBtn.setAttribute( 'aria-label', si( 'close', 'Close' ) );
	closeBtn.innerHTML = CLOSE_ICON; // Lucide x, constant markup (declared below with the toast icons).
	head.appendChild( closeBtn );

	panel.appendChild( head );

	// Body.
	const body = document.createElement( 'div' );
	body.className = 'bn-modal__body';

	// `message` is a tolerated alias for `body`: several callers historically pass
	// `{ message }` (the natural word for confirm copy), which would otherwise render
	// a contentless dialog. Prefer `body`, fall back to `message`.
	const bodyText = opts.body || opts.message;
	if ( bodyText ) {
		const para = document.createElement( 'p' );
		para.textContent = bodyText;
		para.style.margin = '0';
		body.appendChild( para );
	}

	if ( opts.extraNode ) {
		body.appendChild( opts.extraNode );
	}

	panel.appendChild( body );

	// Foot.
	const foot = document.createElement( 'div' );
	foot.className = 'bn-modal__foot';

	const cancelBtn = document.createElement( 'button' );
	cancelBtn.type = 'button';
	cancelBtn.className = 'bn-btn';
	cancelBtn.setAttribute( 'data-variant', 'ghost' );
	cancelBtn.setAttribute( 'data-bn-confirm-cancel', '' ); // Stable hook for journeys and add-ons.
	cancelBtn.textContent = cancelLabel;
	foot.appendChild( cancelBtn );

	const confirmBtn = document.createElement( 'button' );
	confirmBtn.type = 'button';
	confirmBtn.className = 'bn-btn';
	confirmBtn.setAttribute( 'data-variant', tone === 'danger' ? 'danger' : 'primary' );
	confirmBtn.setAttribute( 'data-bn-confirm-ok', '' ); // Stable hook for journeys and add-ons.
	confirmBtn.textContent = confirmLabel;
	foot.appendChild( confirmBtn );

	panel.appendChild( foot );

	backdrop.appendChild( panel );

	return { backdrop, panel, confirmBtn, cancelBtn, closeBtn, titleId };
}

// trapFocus lives in focus-trap.js (side-effect free, so wp-admin can load it
// without this module's window.bnConfirm/bnToast). Re-exported for importers.

/**
 * Present a confirm dialog. Resolves true on confirm, false on cancel
 * (cancel button, close button, backdrop click, or Escape key).
 *
 * @param {Object} opts
 * @param {string} opts.title
 * @param {string} [opts.body]
 * @param {string} [opts.tone]         'danger' | 'default'. Default 'danger'.
 * @param {string} [opts.confirmLabel] Default 'Confirm'.
 * @param {string} [opts.cancelLabel]  Default 'Cancel'.
 * @return {Promise<boolean>}
 */
export function bnConfirm( opts, legacyOpts ) {
	// Canonical signature is ONE options object ({ title, body, confirmLabel,
	// tone }). Some callers historically passed ( message, opts ) — a bare
	// string first — which Object.assign would spread into useless indexed
	// characters, rendering an EMPTY dialog (blank title and body). Normalize
	// the legacy shape so a drifted caller can never show a contentless
	// confirm again.
	if ( 'string' === typeof opts ) {
		opts = Object.assign( { body: opts }, legacyOpts || {} );
	}
	const cfg = Object.assign( { tone: 'danger', size: 'sm' }, opts || {} );

	return new Promise( function ( resolve ) {
		const trigger = dialogOpener();
		const frame   = buildModalFrame( cfg );

		const releaseTrap = trapFocus( frame.panel );

		function close( result ) {
			window.removeEventListener( 'keydown', onEscape, true );
			releaseTrap();
			frame.backdrop.remove();
			returnFocus( trigger );
			resolve( result );
		}

		function onEscape( ev ) {
			if ( ev.key === 'Escape' ) {
				ev.preventDefault();
				close( false );
			}
		}

		frame.confirmBtn.addEventListener( 'click', function () { close( true ); } );
		frame.cancelBtn.addEventListener( 'click', function () { close( false ); } );
		frame.closeBtn.addEventListener( 'click', function () { close( false ); } );
		frame.backdrop.addEventListener( 'click', function ( ev ) {
			if ( ev.target === frame.backdrop ) {
				close( false );
			}
		} );
		window.addEventListener( 'keydown', onEscape, true );

		document.body.appendChild( frame.backdrop );

		// Focus after paint so screen readers announce the dialog first. A danger
		// dialog focuses Cancel (WAI-ARIA APG alertdialog: the least destructive
		// action), so a stray Enter never deletes, revokes or trashes anything.
		const initialFocus = 'danger' === cfg.tone ? frame.cancelBtn : frame.confirmBtn;
		window.requestAnimationFrame( function () { initialFocus.focus(); } );
	} );
}

/**
 * The one "Block this member?" confirmation. The profile page, the member directory card
 * and the message thread all call this, so the wording, the list of what a block does and
 * the button live in one place instead of three.
 *
 * @param {string} [displayName] Who is being blocked; the title names them when given.
 * @return {Promise<boolean>} true when the member confirmed.
 */
export function bnBlockConfirm( displayName ) {
	const details = document.createElement( 'div' );
	const list    = document.createElement( 'ul' );
	[
		si( 'blockHidePosts', 'Hide their posts, comments, reactions and profile from you, and yours from them.' ),
		si( 'blockStopContact', 'Stop them following, messaging, inviting or notifying you.' ),
		si( 'blockRemoveLinks', 'Remove any connection or follow between you.' ),
		// What it also hides in the partner plugins that are on, one line each.
		...si( 'blockAlso', '' ).split( '\n' ).filter( Boolean ),
	].forEach( function ( line ) {
		const li = document.createElement( 'li' );
		li.textContent = line;
		list.appendChild( li );
	} );
	const help = document.createElement( 'p' );
	help.textContent = si( 'blockHelp', 'You can unblock from your settings at any time.' );
	details.appendChild( list );
	details.appendChild( help );

	return bnConfirm( {
		title:        displayName ? si( 'blockTitleNamed', 'Block %s?' ).replace( '%s', displayName ) : si( 'blockTitleGeneric', 'Block this member?' ),
		body:         si( 'blockIntro', 'Blocking this person will:' ),
		extraNode:    details,
		confirmLabel: si( 'block', 'Block' ),
		tone:         'danger',
	} );
}

/**
 * Confirm removing a connection. Every "Connected" control routes here, so a
 * single click never removes a connection that takes the other person's
 * approval to restore. Resolves true on confirm.
 *
 * @param {string} displayName The member's display name ('' for a generic title).
 * @return {Promise<boolean>}
 */
export function bnConfirmDisconnect( displayName ) {
	return bnConfirm( {
		title:        displayName ? si( 'disconnectTitleNamed', 'Remove your connection with %s?' ).replace( '%s', displayName ) : si( 'disconnectTitleGeneric', 'Remove this connection?' ),
		body:         si( 'disconnectBody', 'To connect again you will need to send a new request and wait for them to accept.' ),
		confirmLabel: si( 'disconnectConfirm', 'Remove connection' ),
		tone:         'danger',
	} );
}

/**
 * Present a prompt dialog with a text input. Resolves the entered string
 * on confirm (possibly empty), null on cancel.
 *
 * @param {Object} opts
 * @param {string} opts.title
 * @param {string} [opts.body]
 * @param {string} [opts.placeholder]
 * @param {string} [opts.defaultValue]
 * @param {string} [opts.confirmLabel]
 * @param {string} [opts.cancelLabel]
 * @param {string} [opts.inputType]  'textarea' (default) or an <input> type such
 *                                   as 'password'. A single-line secret must not
 *                                   render as a resizable textarea that echoes
 *                                   what is typed, so the account-deletion
 *                                   re-auth asks for 'password' here rather than
 *                                   growing its own dialog.
 * @param {string} [opts.autocomplete] autocomplete hint for the input.
 * @param {number} [opts.maxLength]  Most characters the input takes.
 * @param {string} [opts.inputLabel] Accessible name for the input.
 * @param {Function} [opts.validate] ( value ) => error string, or '' when valid.
 *                                   An error shows under the input and the
 *                                   dialog stays open, so nothing typed is lost.
 * @return {Promise<string|null>}
 */
export function bnPrompt( opts ) {
	const cfg = Object.assign( { tone: 'default', size: 'sm' }, opts || {} );

	const isTextarea = 'textarea' === ( cfg.inputType || 'textarea' );
	const input = document.createElement( isTextarea ? 'textarea' : 'input' );
	input.className = 'bn-input';
	if ( isTextarea ) {
		input.rows = 3;
		input.style.resize = 'vertical';
	} else {
		input.type = cfg.inputType;
		if ( cfg.autocomplete ) { input.autocomplete = cfg.autocomplete; }
	}
	input.placeholder = cfg.placeholder || '';
	input.value = cfg.defaultValue || '';
	if ( cfg.maxLength ) { input.maxLength = cfg.maxLength; }
	if ( cfg.inputLabel ) { input.setAttribute( 'aria-label', cfg.inputLabel ); }
	input.style.marginTop = '12px';
	input.style.width = '100%';

	const field = document.createElement( 'div' );
	field.appendChild( input );
	const errorEl = document.createElement( 'p' );
	errorEl.className = 'bn-modal__error';
	errorEl.id = 'bn-prompt-error-' + Math.random().toString( 36 ).slice( 2, 10 );
	errorEl.setAttribute( 'role', 'alert' );
	errorEl.hidden = true;
	field.appendChild( errorEl );

	cfg.extraNode = field;

	return new Promise( function ( resolve ) {
		const trigger = dialogOpener();
		const frame   = buildModalFrame( cfg );

		const releaseTrap = trapFocus( frame.panel );

		function close( result ) {
			window.removeEventListener( 'keydown', onEscape, true );
			releaseTrap();
			frame.backdrop.remove();
			returnFocus( trigger );
			resolve( result );
		}

		function onEscape( ev ) {
			if ( ev.key === 'Escape' ) {
				ev.preventDefault();
				close( null );
			}
		}

		function submit() {
			const error = 'function' === typeof cfg.validate ? String( cfg.validate( input.value ) || '' ) : '';
			if ( error ) {
				errorEl.textContent = error;
				errorEl.hidden = false;
				input.setAttribute( 'aria-invalid', 'true' );
				input.setAttribute( 'aria-describedby', errorEl.id );
				input.focus();
				return;
			}
			close( input.value );
		}

		// Enter submits a single-line field; a textarea keeps Enter for new lines
		// and submits on Ctrl/Cmd+Enter.
		input.addEventListener( 'keydown', function ( ev ) {
			if ( 'Enter' === ev.key && ! ev.isComposing && ( ! isTextarea || ev.metaKey || ev.ctrlKey ) ) {
				ev.preventDefault();
				submit();
			}
		} );
		input.addEventListener( 'input', function () {
			if ( ! errorEl.hidden ) {
				errorEl.hidden = true;
				input.removeAttribute( 'aria-invalid' );
			}
		} );

		frame.confirmBtn.addEventListener( 'click', submit );
		frame.cancelBtn.addEventListener( 'click', function () { close( null ); } );
		frame.closeBtn.addEventListener( 'click', function () { close( null ); } );
		frame.backdrop.addEventListener( 'click', function ( ev ) {
			if ( ev.target === frame.backdrop ) {
				close( null );
			}
		} );
		window.addEventListener( 'keydown', onEscape, true );

		document.body.appendChild( frame.backdrop );

		window.requestAnimationFrame( function () { input.focus(); } );
	} );
}

/**
 * Swap a Report control for its "Reported" twin after a report (or a 409).
 *
 * The template renders both inside one `[data-bn-report-slot]`: the control
 * with `data-bn-report` and the disabled label with `data-bn-reported`, the
 * server's `hidden` already matching whether this viewer has reported.
 *
 * @param {Element|null} el Any element inside the slot (usually the trigger).
 * @return {void}
 */
export function bnMarkReported( el ) {
	const slot = el && el.closest ? el.closest( '[data-bn-report-slot]' ) : null;
	if ( ! slot ) {
		return;
	}
	slot.querySelectorAll( '[data-bn-report]' ).forEach( ( n ) => { n.hidden = true; } );
	slot.querySelectorAll( '[data-bn-reported]' ).forEach( ( n ) => { n.hidden = false; } );
}

/**
 * Categorized report dialog — promise-based, mirrors bnPrompt() but
 * adds a reason `<select>` above the optional notes textarea. The
 * dropdown matches the canonical reason list used by the profile +
 * member-card report modals so triage stays consistent across
 * surfaces.
 *
 * Resolves to `{ reason: 'spam'|'harassment'|..., notes: string }`
 * on submit, `null` on cancel/Escape/backdrop click.
 *
 * @param {Object} [opts]
 * @param {string} [opts.title] Dialog title.
 * @param {string} [opts.body]  Helper paragraph below the title.
 * @param {string} [opts.confirmLabel] Submit-button label.
 * @param {Array<[string,string]>} [opts.reasons] Reason pairs [value, label]. Defaults to
 *        BuddyNext's own set. Pass the target queue's enum when reporting somewhere else.
 * @return {Promise<{reason:string, notes:string}|null>}
 */
export function bnReportDialog( opts ) {
	const cfg = Object.assign( {
		title:        si( 'reportTitle', 'Report' ),
		body:         si( 'reportBody', 'Reports are reviewed by moderators. The person you report is not notified.' ),
		confirmLabel: si( 'reportSubmit', 'Submit report' ),
		cancelLabel:  si( 'cancel', 'Cancel' ),
		tone:         'default',
	}, opts || {} );

	// The default reason set is BuddyNext's own (it must match the buddynext_report_reasons
	// filter, which is what /reports validates against). A caller reporting to a DIFFERENT
	// moderation queue has to pass that queue's reasons — WPMediaVerse's media report endpoint
	// validates against its own enum (it has nudity / violence / copyright, and no
	// inappropriate / impersonation), so sending ours would be rejected as an invalid reason.
	// The server sends the whole vocabulary as ordered [ slug, label ] pairs, so a
	// reason added through buddynext_report_reasons is OFFERED here rather than
	// merely accepted on submission. This list used to be hardcoded, which is why
	// the filter was invisible to every JS surface — and the copy had drifted too,
	// missing `fake` while the profile modal offered it.
	//
	// The literal below is a last-resort fallback for a page whose shell data did
	// not load; it is deliberately NOT the source of truth.
	const shellReasons = ( typeof window !== 'undefined' && window.bnShellData && window.bnShellData.reportReasons ) || null;
	const REASONS = ( Array.isArray( cfg.reasons ) && cfg.reasons.length )
		? cfg.reasons
		: ( Array.isArray( shellReasons ) && shellReasons.length )
			? shellReasons
			: [
				[ 'spam',           si( 'reasonSpam', 'Spam' ) ],
				[ 'harassment',     si( 'reasonHarassment', 'Harassment or hate speech' ) ],
				[ 'misinformation', si( 'reasonMisinformation', 'Misinformation' ) ],
				[ 'inappropriate',  si( 'reasonInappropriate', 'Inappropriate content' ) ],
				[ 'impersonation',  si( 'reasonImpersonation', 'Impersonation' ) ],
				[ 'other',          si( 'reasonOther', 'Something else' ) ],
			];

	const wrap = document.createElement( 'div' );
	wrap.style.display = 'flex';
	wrap.style.flexDirection = 'column';
	wrap.style.gap = '12px';
	wrap.style.marginTop = '12px';

	const reasonLabel = document.createElement( 'label' );
	reasonLabel.textContent = si( 'reportReasonLabel', 'Reason' );
	reasonLabel.style.fontWeight = '600';
	reasonLabel.style.fontSize = '13px';
	const select = document.createElement( 'select' );
	select.className = 'bn-input';
	REASONS.forEach( function ( pair ) {
		const opt = document.createElement( 'option' );
		opt.value = pair[ 0 ];
		opt.textContent = pair[ 1 ];
		select.appendChild( opt );
	} );

	const notesLabel = document.createElement( 'label' );
	notesLabel.textContent = si( 'reportNotesLabel', 'Additional details (optional)' );
	notesLabel.style.fontWeight = '600';
	notesLabel.style.fontSize = '13px';
	const notes = document.createElement( 'textarea' );
	notes.className = 'bn-textarea';
	notes.rows = 3;
	notes.maxLength = 500;
	notes.placeholder = si( 'reportNotesPlaceholder', 'Tell us more about what you saw…' );
	notes.style.width = '100%';
	notes.style.resize = 'vertical';

	wrap.appendChild( reasonLabel );
	wrap.appendChild( select );
	wrap.appendChild( notesLabel );
	wrap.appendChild( notes );

	cfg.extraNode = wrap;

	return new Promise( function ( resolve ) {
		const trigger = dialogOpener();
		const frame   = buildModalFrame( cfg );
		const releaseTrap = trapFocus( frame.panel );

		function close( result ) {
			window.removeEventListener( 'keydown', onEscape, true );
			releaseTrap();
			frame.backdrop.remove();
			returnFocus( trigger );
			resolve( result );
		}
		function onEscape( ev ) {
			if ( ev.key === 'Escape' ) { ev.preventDefault(); close( null ); }
		}

		frame.confirmBtn.addEventListener( 'click', function () {
			close( { reason: select.value || 'other', notes: notes.value || '' } );
		} );
		frame.cancelBtn.addEventListener( 'click', function () { close( null ); } );
		frame.closeBtn.addEventListener( 'click', function () { close( null ); } );
		frame.backdrop.addEventListener( 'click', function ( ev ) {
			if ( ev.target === frame.backdrop ) { close( null ); }
		} );
		window.addEventListener( 'keydown', onEscape, true );

		document.body.appendChild( frame.backdrop );

		window.requestAnimationFrame( function () { select.focus(); } );
	} );
}

/**
 * Suspend dialog: a reason the member will see, an optional note (required for
 * "other"), a length, and whether to hide their posts.
 *
 * Mirrors the wp-admin suspend modal field for field, and the server composes the
 * member-facing text from reason_code + note (ModerationService::compose_suspension_reason()),
 * so where a member was suspended from never changes what they read.
 *
 * Resolves to `{ reason_code, note, duration_days, hide_posts }`, or `null` on cancel.
 *
 * @param {Object} opts
 * @param {Array<[string,string]>} opts.reasons     [code, label] pairs (server list).
 * @param {boolean} [opts.allowIndefinite]          Offer "Indefinite" (admins only).
 * @param {number}  [opts.noteMax]                  Note length cap.
 * @param {Object}  [opts.labels]                   Translated labels (see keys below).
 * @return {Promise<Object|null>}
 */
export function bnSuspendDialog( opts ) {
	const o = opts || {};
	const L = Object.assign( {
		reason: 'Reason (shown to the member)',
		pick: 'Choose a reason',
		note: 'Note (optional, required for Other)',
		length: 'Suspension length',
		indefinite: 'Indefinite (until lifted)',
		oneDay: '1 day',
		days: '%d days',
		hide: 'Hide their posts while suspended',
		needReason: 'Choose a reason. The member will see it.',
		needNote: 'Add a note to explain the reason when you choose Other.',
	}, o.labels || {} );
	const cfg = Object.assign( {
		title: si( 'suspendTitle', 'Suspend this member?' ),
		body: '',
		confirmLabel: si( 'suspend', 'Suspend' ),
		cancelLabel: si( 'cancel', 'Cancel' ),
		tone: 'danger',
	}, o );

	const wrap = document.createElement( 'div' );
	wrap.className = 'bn-suspend-dialog';

	function field( labelText, control ) {
		const row = document.createElement( 'div' );
		row.className = 'bn-suspend-dialog__field';
		const label = document.createElement( 'label' );
		label.className = 'bn-suspend-dialog__label';
		label.textContent = labelText;
		const id = 'bn-sd-' + Math.random().toString( 36 ).slice( 2 );
		control.id = id;
		label.htmlFor = id;
		row.appendChild( label );
		row.appendChild( control );
		wrap.appendChild( row );
	}

	const reason = document.createElement( 'select' );
	reason.className = 'bn-input';
	[ [ '', L.pick ] ].concat( Array.isArray( o.reasons ) ? o.reasons : [] ).forEach( function ( pair ) {
		const opt = document.createElement( 'option' );
		opt.value = pair[ 0 ];
		opt.textContent = pair[ 1 ];
		reason.appendChild( opt );
	} );
	field( L.reason, reason );

	const note = document.createElement( 'textarea' );
	note.className = 'bn-textarea';
	note.rows = 3;
	note.maxLength = o.noteMax || 300;
	field( L.note, note );

	const length = document.createElement( 'select' );
	length.className = 'bn-input';
	const lengths = [ [ '1', L.oneDay ], [ '7', L.days.replace( '%d', '7' ) ], [ '30', L.days.replace( '%d', '30' ) ], [ '90', L.days.replace( '%d', '90' ) ] ];
	if ( o.allowIndefinite ) {
		lengths.push( [ '0', L.indefinite ] );
	}
	lengths.forEach( function ( pair ) {
		const opt = document.createElement( 'option' );
		opt.value = pair[ 0 ];
		opt.textContent = pair[ 1 ];
		length.appendChild( opt );
	} );
	length.value = '7';
	field( L.length, length );

	const hideRow = document.createElement( 'label' );
	hideRow.className = 'bn-suspend-dialog__check';
	const hide = document.createElement( 'input' );
	hide.type = 'checkbox';
	// Unticked by default, as in wp-admin: a suspension is a time-out, and
	// blanking a member's whole history is a separate, deliberate choice.
	hide.checked = false;
	hideRow.appendChild( hide );
	hideRow.appendChild( document.createTextNode( ' ' + L.hide ) );
	wrap.appendChild( hideRow );

	const error = document.createElement( 'p' );
	error.className = 'bn-suspend-dialog__error';
	error.setAttribute( 'role', 'alert' );
	error.hidden = true;
	wrap.appendChild( error );

	// A fixed field clears the error at once, rather than waiting for the next submit.
	function clearError() {
		error.hidden = true;
		reason.removeAttribute( 'aria-invalid' );
		note.removeAttribute( 'aria-invalid' );
	}
	reason.addEventListener( 'change', clearError );
	note.addEventListener( 'input', clearError );

	cfg.extraNode = wrap;

	return new Promise( function ( resolve ) {
		const trigger = dialogOpener();
		const frame = buildModalFrame( cfg );
		const releaseTrap = trapFocus( frame.panel );

		function close( result ) {
			window.removeEventListener( 'keydown', onEscape, true );
			releaseTrap();
			frame.backdrop.remove();
			returnFocus( trigger );
			resolve( result );
		}
		function onEscape( ev ) {
			if ( ev.key === 'Escape' ) { ev.preventDefault(); close( null ); }
		}
		function fail( msg, focusEl ) {
			error.textContent = msg;
			error.hidden = false;
			focusEl.setAttribute( 'aria-invalid', 'true' );
			focusEl.focus();
		}

		frame.confirmBtn.addEventListener( 'click', function () {
			reason.removeAttribute( 'aria-invalid' );
			note.removeAttribute( 'aria-invalid' );
			if ( '' === reason.value ) { fail( L.needReason, reason ); return; }
			if ( 'other' === reason.value && '' === note.value.trim() ) { fail( L.needNote, note ); return; }
			close( {
				reason_code: reason.value,
				note: note.value.trim(),
				duration_days: parseInt( length.value, 10 ) || 0,
				hide_posts: hide.checked,
			} );
		} );
		frame.cancelBtn.addEventListener( 'click', function () { close( null ); } );
		frame.closeBtn.addEventListener( 'click', function () { close( null ); } );
		frame.backdrop.addEventListener( 'click', function ( ev ) {
			if ( ev.target === frame.backdrop ) { close( null ); }
		} );
		window.addEventListener( 'keydown', onEscape, true );

		document.body.appendChild( frame.backdrop );
		window.requestAnimationFrame( function () { reason.focus(); } );
	} );
}

/**
 * Connection-note dialog — LinkedIn-style "Add a note" before sending a
 * connection request. Promise-based, mirrors bnPrompt() but adds a 280-char
 * cap matching ConnectionService::send_request() and a live character counter.
 * The note is optional: confirming with an empty textarea sends a note-less
 * request, so this doubles as the "Send without a note" path.
 *
 * Resolves to the note string (possibly empty) on submit, `null` on
 * cancel / close / backdrop / Escape.
 *
 * @param {Object} [opts]
 * @param {string} [opts.title]        Dialog title.
 * @param {string} [opts.body]         Helper paragraph below the title.
 * @param {string} [opts.confirmLabel] Submit-button label.
 * @param {string} [opts.placeholder]  Textarea placeholder.
 * @return {Promise<string|null>}
 */
export function bnConnectNoteDialog( opts ) {
	const cfg = Object.assign( {
		title:        si( 'connectTitle', 'Add a note' ),
		body:         si( 'connectBody', 'Add a personal message to your connection request, or send it without one.' ),
		confirmLabel: si( 'connectSubmit', 'Send request' ),
		cancelLabel:  si( 'cancel', 'Cancel' ),
		placeholder:  si( 'connectPlaceholder', 'For example: We met at the design meetup. I’d love to stay connected.' ),
		tone:         'default',
	}, opts || {} );

	const MAX = window.bnShellData?.connectNoteMax ?? 280;

	const wrap = document.createElement( 'div' );
	wrap.style.marginTop = '12px';

	const note = document.createElement( 'textarea' );
	note.className = 'bn-input';
	note.rows = 3;
	note.maxLength = MAX;
	note.placeholder = cfg.placeholder;
	note.style.width = '100%';
	note.style.resize = 'vertical';

	const counter = document.createElement( 'div' );
	counter.style.marginTop = '6px';
	counter.style.fontSize = '12px';
	counter.style.textAlign = 'right';
	counter.style.color = 'var(--bn-ink-soft, #646970)';
	function syncCounter() {
		counter.textContent = note.value.length + '/' + MAX;
	}
	syncCounter();
	note.addEventListener( 'input', syncCounter );

	wrap.appendChild( note );
	wrap.appendChild( counter );

	cfg.extraNode = wrap;

	return new Promise( function ( resolve ) {
		const trigger = dialogOpener();
		const frame   = buildModalFrame( cfg );
		const releaseTrap = trapFocus( frame.panel );

		function close( result ) {
			window.removeEventListener( 'keydown', onEscape, true );
			releaseTrap();
			frame.backdrop.remove();
			returnFocus( trigger );
			resolve( result );
		}
		function onEscape( ev ) {
			if ( ev.key === 'Escape' ) { ev.preventDefault(); close( null ); }
		}

		frame.confirmBtn.addEventListener( 'click', function () { close( note.value || '' ); } );
		frame.cancelBtn.addEventListener( 'click', function () { close( null ); } );
		frame.closeBtn.addEventListener( 'click', function () { close( null ); } );
		frame.backdrop.addEventListener( 'click', function ( ev ) {
			if ( ev.target === frame.backdrop ) { close( null ); }
		} );
		window.addEventListener( 'keydown', onEscape, true );

		document.body.appendChild( frame.backdrop );
		window.requestAnimationFrame( function () { note.focus(); } );
	} );
}

/**
 * Resolve the note for a connection request according to the site's connect
 * style, so every Connect surface behaves identically from one switch.
 *
 * Default (Facebook 1-click): resolves '' immediately, no dialog — the request
 * sends in a single click. When the owner enables connectRequireNote (LinkedIn
 * style), this opens the note dialog and resolves the entered note ('' if sent
 * blank, null if the member cancels). The flag is read from the shared
 * window.bnShellData so there is one source of truth across all connect buttons.
 *
 * @param {Object} [opts] Forwarded to bnConnectNoteDialog when the dialog shows.
 * @return {Promise<string|null>} Note text, '' when none/disabled, null on cancel.
 */
export function bnResolveConnectNote( opts ) {
	const data = ( typeof window !== 'undefined' && window.bnShellData ) || {};
	if ( ! data.connectRequireNote ) {
		return Promise.resolve( '' );
	}
	return bnConnectNoteDialog( opts );
}

/**
 * Show a transient toast. Auto-dismisses after `timeout` ms (default 4000, or 8000 with a button or for an error).
 * Multiple toasts stack inside a single .bn-toast-container.
 *
 * @param {string} message
 * @param {Object} [opts]
 * @param {('info'|'success'|'warn'|'danger')} [opts.tone] Default 'info'.
 * @param {number} [opts.timeout] Default 4000ms, 8000ms with a button or for an error.
 * @return {void}
 */
/**
 * Toast flow limits (docs/standards/toasts.md): two toasts on screen on a desktop, one on a phone, and a gap
 * between one showing and the next. A toast that does not fit waits its turn and is never dropped.
 */
const TOAST_GAP = 600;
const ONE_AT_A_TIME = '(max-width: 640px)';

/**
 * How many toasts may be on screen at once on this viewport.
 *
 * @return {number} One on a phone, two elsewhere.
 */
function maxVisibleToasts() {
	return window.matchMedia( ONE_AT_A_TIME ).matches ? 1 : 2;
}

/**
 * Identity of a toast: two toasts are "the same" when they say the same thing (title and
 * body) in the same tone. Used to collapse repeats rather than stack them.
 *
 * @param {string} message Toast text.
 * @param {string} tone    Toast tone.
 * @return {string} Stable key, safe for a selector.
 */
function toastKey( message, tone ) {
	let hash = 0;
	const raw = `${ tone }|${ message }`;
	for ( let i = 0; i < raw.length; i++ ) {
		hash = ( ( hash << 5 ) - hash + raw.charCodeAt( i ) ) | 0;
	}
	return `t${ Math.abs( hash ) }`;
}

/**
 * Status icons drawn in a toast's disc. Lucide, the same paths as assets/icons/, so the
 * toast needs no request and no server-rendered markup. The strings are constants: no
 * caller input ever reaches innerHTML.
 *
 * @type {Object<string,string>}
 */
const TOAST_ICONS = {
	success:     '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 6 9 17l-5-5"/></svg>',
	error:       '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M18 6 6 18"/><path d="m6 6 12 12"/></svg>',
	info:        '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 16v-4"/><path d="M12 8h.01"/></svg>',
	achievement: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.25" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="8" r="6"/><path d="M15.477 12.89 17 22l-5-3-5 3 1.523-9.11"/></svg>',
};

const CLOSE_ICON = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M18 6 6 18"/><path d="m6 6 12 12"/></svg>';

/**
 * The four toast statuses ('award' is the achievement look). Everything else a caller passes ('warn', 'warning',
 * 'danger', 'type') is folded onto one of them, so a toast is never drawn without an icon and there is
 * no fifth look to maintain.
 *
 * @param {string} tone Caller's tone.
 * @return {('success'|'error'|'info'|'achievement')}
 */
function toastStatus( tone ) {
	if ( 'award' === tone ) {
		return 'achievement';
	}
	if ( 'success' === tone || 'achievement' === tone ) {
		return tone;
	}
	return ( 'danger' === tone || 'error' === tone ) ? 'error' : 'info';
}

/**
 * Normalise every accepted call shape into one options object.
 *
 *   bnToast( 'Saved', 'success' )
 *   bnToast( 'Saved', { tone: 'success', timeout: 4000, action: { href, label } } )
 *   bnToast( { key, title, body, type, icon, href, linkLabel, timeout, persist, count } )
 *
 * `count: { from, to }` with the literal {count} in the title counts a number up inside the title.
 *
 * @param {(string|Object)} message Text, or the options object itself.
 * @param {(string|Object)} [opts]  Tone string or options.
 * @return {Object} { title, body, status, icon, action, count, persist, timeout, key }
 */
function toastOptions( message, opts ) {
	const cfg   = ( message && 'object' === typeof message ) ? message : ( ( 'string' === typeof opts ) ? { tone: opts } : ( opts || {} ) );
	const title = ( message && 'object' === typeof message ) ? String( cfg.title || cfg.message || '' ) : String( message );
	const tone  = cfg.tone || cfg.type || 'info';
	const status = toastStatus( tone );
	let action  = null;
	if ( cfg.action && ( cfg.action.href || 'function' === typeof cfg.action.onClick ) && cfg.action.label ) {
		action = cfg.action;
	} else if ( cfg.href ) {
		action = { href: cfg.href, label: cfg.linkLabel || si( 'view', 'View' ) };
	}
	// Auto-close: 4 seconds, or 8 when the toast carries a button (a member has to read it and reach for it) or is an
	// error (it holds a reason). An explicit timeout wins, and persist keeps a toast until it is closed. Hovering or
	// focusing a toast pauses its timer, so one being read is never cut off.
	const explicit = 'number' === typeof cfg.timeout;
	const count    = cfg.count && Number.isFinite( Number( cfg.count.to ) )
		? { from: Number.isFinite( Number( cfg.count.from ) ) ? Number( cfg.count.from ) : 0, to: Number( cfg.count.to ) }
		: null;
	return {
		title,
		body: cfg.body ? String( cfg.body ) : '',
		status,
		icon: 'string' === typeof cfg.icon && cfg.icon ? cfg.icon : status,
		action,
		count,
		persist: 'boolean' === typeof cfg.persist ? cfg.persist : false,
		timeout: explicit ? cfg.timeout : ( ( action || 'error' === status ) ? 8000 : 4000 ),
		key: cfg.key ? `k${ String( cfg.key ) }` : '',
	};
}

/**
 * The URL of a badge image drawn in the icon disc, or '' when the value is not a safe image URL.
 *
 * Only an http(s) URL, or a path on this site, is drawn. Anything else (javascript:, data:) is dropped, so a
 * caller can never put script or inline markup in the disc.
 *
 * @param {string} value Caller's icon value.
 * @return {string} Absolute URL, or ''.
 */
function toastImageUrl( value ) {
	if ( ! /^(https?:)?\/\//i.test( value ) && ! value.startsWith( '/' ) ) {
		return '';
	}
	try {
		const url = new URL( value, window.location.href );
		return ( 'https:' === url.protocol || 'http:' === url.protocol ) ? url.href : '';
	} catch ( e ) {
		return '';
	}
}

/**
 * Draw (or redraw) a toast's content from normalised options. Used for the first paint and
 * for an in-place update, so there is one place that knows what a toast looks like.
 *
 * @param {HTMLElement} toast Toast element.
 * @param {Object}      o     Options from toastOptions().
 * @param {Function}    dismiss Dismiss handler for the close control.
 */
function paintToast( toast, o, dismiss ) {
	toast.className = `bn-toast bn-toast--${ o.status }`;
	// An error announces assertively so a screen reader interrupts with the reason;
	// everything else is polite so a confirmation never talks over the member.
	toast.setAttribute( 'role', 'error' === o.status ? 'alert' : 'status' );
	toast.setAttribute( 'aria-live', 'error' === o.status ? 'assertive' : 'polite' );
	if ( toast._bnRaf ) {
		window.cancelAnimationFrame( toast._bnRaf );
	}
	toast.textContent = '';

	// The disc: a built-in icon by name, a badge image by URL, or the status icon.
	const icon = document.createElement( 'span' );
	icon.className = 'bn-toast__icon';
	const imageUrl = TOAST_ICONS[ o.icon ] ? '' : toastImageUrl( o.icon );
	if ( imageUrl ) {
		const img = document.createElement( 'img' );
		img.className = 'bn-toast__img';
		img.alt = '';
		img.src = imageUrl;
		// A picture that does not load leaves the status icon, never a broken-image glyph.
		img.addEventListener( 'error', function () {
			icon.innerHTML = TOAST_ICONS[ o.status ]; // Constant markup above, never caller input.
		} );
		icon.appendChild( img );
	} else {
		icon.innerHTML = TOAST_ICONS[ TOAST_ICONS[ o.icon ] ? o.icon : o.status ]; // Constant markup above, never caller input.
	}
	toast.appendChild( icon );

	const text = document.createElement( 'span' );
	text.className = 'bn-toast__text';
	const title = document.createElement( 'span' );
	title.className = 'bn-toast__title';
	paintToastTitle( toast, title, o );
	text.appendChild( title );
	if ( o.body ) {
		const body = document.createElement( 'span' );
		body.className = 'bn-toast__body';
		body.textContent = o.body;
		text.appendChild( body );
	}
	toast.appendChild( text );

	// Some refusals are not retryable and the member needs somewhere to GO: a suspension
	// says why and ships the appeal URL, and a toast that can only say "Try again" is worse
	// than useless because retrying can never succeed.
	if ( o.action ) {
		// A toast with an onClick is an Undo: a real button that runs the callback and dismisses the toast.
		const isUndo = 'function' === typeof o.action.onClick;
		const link = document.createElement( isUndo ? 'button' : 'a' );
		link.className = 'bn-toast__action';
		if ( isUndo ) {
			link.type = 'button';
		} else {
			link.href = o.action.href;
		}
		link.textContent = o.action.label;
		// A short note and a short button share one row ("Post deleted  Undo"); anything longer puts the button
		// under the text, so the button never squeezes a reason the member has to read.
		if ( o.title.length + ( o.body || '' ).length > 32 || String( o.action.label ).length > 12 ) {
			toast.classList.add( 'bn-toast--stacked' );
		}
		// A click on the toast dismisses it; let the link navigate instead of being swallowed.
		link.addEventListener( 'click', function ( e ) {
			e.stopPropagation();
			if ( isUndo ) {
				o.action.onClick();
				dismiss();
			}
		} );
		toast.appendChild( link );
	}

	// Every toast can be closed with a real button, not only by clicking it.
	const close = document.createElement( 'button' );
	close.type = 'button';
	close.className = 'bn-toast__close';
	close.setAttribute( 'aria-label', si( 'dismiss', 'Dismiss' ) );
	close.innerHTML = CLOSE_ICON; // Constant markup above.
	close.addEventListener( 'click', function ( e ) {
		e.stopPropagation();
		dismiss();
	} );
	toast.appendChild( close );
}

/**
 * Write a toast's title, counting a number up when the caller asked for it.
 *
 * With `count: { from, to }` and the literal {count} in the title, the number counts up over about 400ms. The
 * counting digits are hidden from screen readers and the final text is read once from a visually hidden copy,
 * so a reader hears "+30 points" once, not every step. Reduced motion shows the final number at once. A title with
 * the token and no count loses the token, so a caller written for this API never prints "{count}".
 *
 * @param {HTMLElement} toast Toast element (holds the animation frame id).
 * @param {HTMLElement} title Title element to fill.
 * @param {Object}      o     Options from toastOptions().
 * @return {void}
 */
function paintToastTitle( toast, title, o ) {
	if ( ! o.title.includes( '{count}' ) ) {
		title.textContent = o.title;
		return;
	}
	if ( ! o.count ) {
		title.textContent = o.title.split( '{count}' ).join( '' ).replace( /\s{2,}/g, ' ' ).trim();
		return;
	}

	const format = function ( n ) {
		try {
			return new Intl.NumberFormat( document.documentElement.lang || undefined ).format( Math.round( n ) );
		} catch ( e ) {
			return String( Math.round( n ) );
		}
	};
	const parts = o.title.split( '{count}' );
	const before = parts.shift();
	const after = parts.join( '{count}' );

	const reader = document.createElement( 'span' );
	reader.className = 'bn-sr-only';
	reader.textContent = before + format( o.count.to ) + after;

	const visual = document.createElement( 'span' );
	visual.setAttribute( 'aria-hidden', 'true' );
	const number = document.createElement( 'span' );
	number.className = 'bn-toast__count';
	visual.append( before, number, after );
	title.append( reader, visual );

	if ( window.matchMedia( '(prefers-reduced-motion: reduce)' ).matches || o.count.from === o.count.to ) {
		number.textContent = format( o.count.to );
		return;
	}
	const started = window.performance.now();
	const step = function ( now ) {
		const t = Math.min( 1, ( now - started ) / 400 );
		number.textContent = format( o.count.from + ( o.count.to - o.count.from ) * ( 1 - Math.pow( 1 - t, 3 ) ) );
		toast._bnRaf = t < 1 ? window.requestAnimationFrame( step ) : 0;
	};
	number.textContent = format( o.count.from );
	toast._bnRaf = window.requestAnimationFrame( step );
}

/**
 * Show a toast.
 *
 * Every plugin on a BuddyNext page calls this one function, so a member sees one toast
 * language: bottom-centre, inverted surface, a status disc, never a coloured fill.
 * Returns a handle so a caller can update the toast in place (merged points), dismiss it,
 * or reach the element (to add a celebration to it).
 *
 * @param {(string|Object)} message Text, or an options object (see toastOptions()).
 * @param {(string|Object)} [opts]  Tone string or options.
 * @return {{el: HTMLElement, update: Function, dismiss: Function}} Handle.
 */
export function bnToast( message, opts ) {
	return showToast( toastOptions( message, opts ) );
}

/**
 * Toasts waiting their turn, oldest first: { key, o, real, handle }.
 *
 * @type {Array<Object>}
 */
const waitingToasts = [];

/**
 * When the last toast was put on screen (ms), so the next one waits TOAST_GAP after it.
 *
 * @type {number}
 */
let lastToastShownAt = 0;

/**
 * The timer that will show the next waiting toast once the gap has passed.
 *
 * @type {number}
 */
let pumpTimer = 0;

/**
 * Queue a toast. Nothing is dropped: it shows when there is room and the gap has passed. The returned handle
 * forwards to the real toast once it shows; until then update() edits the queued options and keeps its place in
 * the line, and dismiss() takes it out.
 *
 * @param {Object} o   Options from toastOptions().
 * @param {string} key Toast identity.
 * @return {Object} Handle { el, waiting, update, dismiss }.
 */
function waitTurn( o, key ) {
	const same = waitingToasts.find( ( e ) => e.key === key );
	if ( same ) {
		if ( o.key ) {
			same.o = o;
		}
		return same.handle;
	}

	const entry = { key, o, real: null };
	entry.handle = {
		el: null,
		get waiting() {
			return ! entry.real && waitingToasts.includes( entry );
		},
		update( next ) {
			if ( entry.real ) {
				entry.real.update( next );
				return;
			}
			entry.o = Object.assign( {}, entry.o, next.title !== undefined ? next : toastOptions( next ) );
		},
		dismiss( immediate ) {
			if ( entry.real ) {
				entry.real.dismiss( immediate );
				return;
			}
			const at = waitingToasts.indexOf( entry );
			if ( -1 !== at ) {
				waitingToasts.splice( at, 1 );
			}
		},
	};
	waitingToasts.push( entry );

	// The toasts on screen must not hold the line: one that would stay open until closed
	// now times out like the rest.
	document.querySelectorAll( '.bn-toast-container > .bn-toast' ).forEach( function ( showing ) {
		if ( showing._bnYield ) {
			showing._bnYield();
		}
	} );
	return entry.handle;
}

/**
 * Show the next waiting toasts that fit: room for one more, and the gap since the last one has passed.
 *
 * @return {void}
 */
function nextToast() {
	window.clearTimeout( pumpTimer );
	if ( ! waitingToasts.length ) {
		return;
	}
	const container = document.querySelector( '.bn-toast-container' );
	if ( container && container.children.length >= maxVisibleToasts() ) {
		return; // A closing toast calls this again when it leaves.
	}
	const wait = lastToastShownAt + TOAST_GAP - Date.now();
	if ( wait > 0 ) {
		pumpTimer = window.setTimeout( nextToast, wait );
		return;
	}
	const entry = waitingToasts.shift();
	entry.real      = showToast( entry.o, true );
	entry.handle.el = entry.real.el;
	nextToast();
}

/**
 * Paint one toast from normalised options (see bnToast()).
 *
 * @param {Object}  o      Options from toastOptions().
 * @param {boolean} [turn] True when this call is the queue showing a waiting toast.
 * @return {Object} Handle { el, dismiss, update }.
 */
function showToast( o, turn ) {
	let container = document.querySelector( '.bn-toast-container' );

	// The same thing said again (a refused Save pressed four times, a rate limit the
	// server keeps refusing) collapses onto the toast already showing and restarts its
	// timer, instead of stacking a copy per attempt that a screen reader would read out
	// once each. No repeat counter: "x4" on a validation message was a count of the
	// member's own button presses (owner decision 2026-10-06). A caller-supplied key
	// means "update this toast": the content is repainted.
	// Title AND body: "+10 Points / Log in for the first time" and "+10 Points / Daily
	// login bonus" are two different things said, not one said twice.
	const key      = o.key || toastKey( o.body ? `${ o.title }\n${ o.body }` : o.title, o.status );
	const existing = container ? container.querySelector( `.bn-toast[data-bn-toast-key="${ key }"]` ) : null;
	if ( existing && existing._bnHandle ) {
		if ( o.key ) {
			existing._bnHandle.update( o );
		} else {
			existing._bnResetTimer();
		}
		return existing._bnHandle;
	}

	// Two on a desktop, one on a phone, a gap between them: a toast that does not fit waits its turn.
	if ( ! turn && ( waitingToasts.length || ( container && container.children.length >= maxVisibleToasts() ) || Date.now() < lastToastShownAt + TOAST_GAP ) ) {
		const handle = waitTurn( o, key );
		nextToast();
		return handle;
	}

	if ( ! container ) {
		container = document.createElement( 'div' );
		container.className = 'bn-toast-container';
		// A manual popover lives in the browser's top layer, so a toast raised while a
		// native <dialog> is open (a partner's confirm) is not painted underneath it.
		container.setAttribute( 'popover', 'manual' );
		document.body.appendChild( container );
	}
	lastToastShownAt = Date.now();

	const toast = document.createElement( 'div' );
	toast.setAttribute( 'data-bn-toast-key', key );

	let removeTimer;
	const dismiss = function ( immediate ) {
		window.clearTimeout( removeTimer );
		if ( toast._bnRaf ) {
			window.cancelAnimationFrame( toast._bnRaf );
		}
		const gone = function () {
			// A toast whose button had focus gives it back to where it was, so keyboard focus is not lost to the page.
			const back = toast._bnFocusBack;
			const hadFocus = toast.contains( document.activeElement );
			toast.remove();
			if ( container && ! container.children.length ) {
				try {
					container.hidePopover();
				} catch ( e ) { /* Not a popover, or already closed. */ }
				container.remove();
			}
			if ( hadFocus && back && back.isConnected && 'function' === typeof back.focus ) {
				back.focus();
			}
			nextToast();
		};
		if ( true === immediate ) {
			gone();
			return;
		}
		toast.classList.add( 'bn-toast--leaving' );
		window.setTimeout( gone, 250 );
	};

	// JS owns the lifetime so a message stays while it is still relevant. A persistent
	// toast has no timer; the rest pause while the pointer or focus is on them, so a
	// member reading one is never cut off.
	const startTimer = function () {
		window.clearTimeout( removeTimer );
		if ( ! o.persist ) {
			removeTimer = window.setTimeout( dismiss, o.timeout );
		}
	};
	const stopTimer = function () {
		window.clearTimeout( removeTimer );
	};
	toast._bnResetTimer = function () {
		toast.classList.remove( 'bn-toast--leaving' );
		startTimer();
	};
	toast._bnYield = function () {
		if ( o.persist ) {
			o = Object.assign( {}, o, { persist: false } );
			startTimer();
		}
	};

	toast._bnHandle = {
		el: toast,
		dismiss,
		update( next ) {
			o = Object.assign( {}, o, next.title !== undefined ? next : toastOptions( next ) );
			paintToast( toast, o, dismiss );
			toast._bnResetTimer();
		},
	};

	paintToast( toast, o, dismiss );
	toast.addEventListener( 'mouseenter', stopTimer );
	toast.addEventListener( 'focusin', function ( e ) {
		stopTimer();
		if ( e.relatedTarget && ! toast.contains( e.relatedTarget ) ) {
			toast._bnFocusBack = e.relatedTarget;
		}
	} );
	toast.addEventListener( 'mouseleave', startTimer );
	toast.addEventListener( 'focusout', startTimer );
	// Clicking a plain toast dismisses it so a lingering error can be cleared on demand.
	toast.addEventListener( 'click', function () {
		if ( ! o.persist ) {
			dismiss();
		}
	} );

	container.appendChild( toast );
	// Re-open the popover on every toast: top-layer order follows the moment of opening, so
	// this puts the stack above any dialog opened since the last one.
	try {
		if ( container.matches( ':popover-open' ) ) {
			container.hidePopover();
		}
		container.showPopover();
	} catch ( e ) { /* No popover support: the fixed container and --bn-z-toast still apply. */ }

	startTimer();
	return toast._bnHandle;
}

/**
 * Escape closes the newest toast, unless a dialog is open (Escape belongs to the dialog then).
 *
 * @param {KeyboardEvent} e Key event.
 * @return {void}
 */
function closeNewestToastOnEscape( e ) {
	if ( 'Escape' !== e.key || e.defaultPrevented || document.querySelector( 'dialog[open], .bn-modal-backdrop:not([hidden]):not(.is-hidden)' ) ) {
		return;
	}
	const newest = document.querySelector( '.bn-toast-container > .bn-toast:last-child' );
	if ( newest && newest._bnHandle ) {
		newest._bnHandle.dismiss();
	}
}

/**
 * sessionStorage key for a toast that must survive a page reload.
 *
 * @type {string}
 */
const PENDING_TOAST_KEY = 'bnPendingToast';

/**
 * Reload the page and show a toast on the reloaded page.
 *
 * A toast shown right before `location.reload()` is destroyed with the page before
 * it paints, so the member never learns the action worked. Park it in
 * sessionStorage instead; this module shows it once when the reloaded page loads
 * it. Blocked storage degrades to a plain reload.
 *
 * @param {string}        message Toast text.
 * @param {string|Object} [opts]  Same as bnToast(): a tone string or { tone, timeout }.
 * @return {void}
 */
export function bnReloadWithToast( message, opts ) {
	try {
		window.sessionStorage.setItem( PENDING_TOAST_KEY, JSON.stringify( { message, opts: opts || {} } ) );
	} catch ( e ) {}
	window.location.reload();
}

/**
 * Show (once) a toast parked by bnReloadWithToast() before the last reload.
 *
 * @return {void}
 */
function showPendingToast() {
	let pending = null;
	try {
		pending = JSON.parse( window.sessionStorage.getItem( PENDING_TOAST_KEY ) || 'null' );
		window.sessionStorage.removeItem( PENDING_TOAST_KEY );
	} catch ( e ) {
		return;
	}
	if ( pending && 'string' === typeof pending.message && pending.message ) {
		bnToast( pending.message, pending.opts );
	}
}

if ( typeof window !== 'undefined' && typeof document !== 'undefined' ) {
	// Modules run after parsing, so <body> exists for the toast container.
	showPendingToast();
}

/*
 * The media lightbox is a classic script (it predates the module graph and is enqueued with
 * only wp-i18n), so it cannot import from here. Expose the report dialog on the window so it
 * can offer the SAME reason picker as every other Report in the product rather than growing a
 * second one. The lightbox checks for it and simply does not wire its Report button if the
 * dialog is absent — a missing control beats a control that does nothing.
 */
if ( typeof window !== 'undefined' ) {
	window.bnReportDialog = bnReportDialog;
	// Same reason as the report dialog above: the media lightbox is a classic
	// script that cannot import this module, but a member-facing surface must
	// use the accessible confirm/prompt, never a native window.confirm. Expose
	// them so the lightbox (and any other classic script) can reach the real
	// dialog instead of falling back to the browser primitive.
	window.bnConfirm = bnConfirm;
	window.bnBlockConfirm = bnBlockConfirm;
	window.bnPrompt  = bnPrompt;
	// Classic scripts (e.g. Pro's Businesses tab) reload after an action and need
	// the toast to survive the reload.
	window.bnReloadWithToast = bnReloadWithToast;
	// Classic overlays (the media lightbox) keep Tab inside themselves with the same trap.
	window.bnTrapFocus = trapFocus;
	// One toast for every classic script and every plugin. shell/extras.js queues calls made
	// before this module has run; replay them now that the real function exists.
	const queued = window.__bnToastQueue || [];
	window.bnToast = bnToast;
	// What this stack can do, so a plugin on an older BuddyNext can fall back to plain text: the count-up, image
	// icons, the award look, queued toasts that keep their place, and the group key.
	bnToast.supports = Object.freeze( { count: true, icon: true, award: true, queue: true, key: true } );
	document.addEventListener( 'keydown', closeNewestToastOnEscape );
	delete window.__bnToastQueue;
	queued.forEach( function ( args ) {
		bnToast( args[ 0 ], args[ 1 ] );
	} );
}
