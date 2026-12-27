/* BuddyNext — Moderation Interactivity API store.
 *
 * Powers Community Admin > Moderation (community-admin.php), the space-level
 * moderation panel (spaces/moderation.php) and the account-status appeal form.
 */
import { store, getContext, getElement, withSyncEvent } from '@wordpress/interactivity';
import { bnConfirm, bnPrompt, bnReloadWithToast, bnSuspendDialog, bnToast } from '@buddynext/shell-dialog';
import { restError, restFetch, toastRestError } from '@buddynext/rest-client';

/* -- i18n -------------------------------------------------------------- */
/* Translated strings are injected server-side into the Interactivity state
 * (AssetService::i18n_moderation) because Script Modules cannot use
 * wp_set_script_translations(). The dictionary is read once from the
 * buddynext/moderation namespace below and shared by every store in this file;
 * each lookup keeps the English literal as a fallback so the UI never breaks if
 * the state is absent. fmt() fills sprintf-style '%s'/'%d' placeholders. */
let I18N = {};
function t( k, fb ) { return ( I18N && I18N[ k ] ) || fb; }

/* The note field on both appeal decisions, matching wp-admin's appeal queue. */
function appealNoteField() {
	return {
		inputType: 'text',
		maxLength: 500,
		placeholder: t( 'appealNotePlaceholder', 'Optional note' ),
		inputLabel: t( 'appealNoteLabel', 'Note for the member (optional)' ),
	};
}
function fmt( tpl, ...vals ) { let i = 0; return String( null == tpl ? '' : tpl ).replace( /%(?:(\d+)\$)?[sd]/g, ( m, pos ) => String( vals[ pos ? pos - 1 : i++ ] ?? '' ) ); }

/**
 * Take a resolved report off the page: remove its whole row (a Community Admin
 * row or a space report card, never just the button that carries the id) and
 * count it off every open-reports counter, so the stats match without a reload.
 *
 * @param {number|string} reportId Report id.
 */
function dropReportRow( reportId ) {
	const hit = document.querySelector( '[data-report-id="' + reportId + '"]' );
	const row = hit && ( hit.closest( '.bn-ca-report-row, .bn-space-mod__report' ) || hit );
	if ( ! row ) { return; }
	row.remove();
	document.querySelectorAll( '[data-bn-open-reports]' ).forEach( ( el ) => {
		el.textContent = String( Math.max( 0, ( parseInt( el.textContent, 10 ) || 0 ) - 1 ) );
	} );
	// A space's tab pages its reports: an emptied page has the next ones behind it.
	if ( row.matches( '.bn-space-mod__report' ) && ! document.querySelector( '.bn-space-mod__report' ) ) {
		window.location.reload();
	}
}

/**
 * Report a failed row action. 404/409 mean another moderator got there first, so
 * the row is stale: every retry would fail the same way, take it off the page.
 *
 * @param {Object}        res      restFetch result.
 * @param {number|string} reportId Report id.
 * @param {string}        fallback Text for a retryable failure.
 */
function reportActionFailed( res, reportId, fallback ) {
	if ( 404 === res.status || 409 === res.status ) {
		dropReportRow( reportId );
	}
	toastRestError( res, fallback );
}

/**
 * A join request another moderator already handled answers 404: reload so the
 * stale row goes, with the server's reason, instead of a retry that cannot work.
 *
 * @param {Object} res      restFetch result.
 * @param {string} fallback Text for a retryable failure.
 */
function joinRequestFailed( res, fallback ) {
	if ( 404 === res.status || 409 === res.status ) {
		bnReloadWithToast( restError( res ), { tone: 'info' } );
		return;
	}
	toastRestError( res, fallback );
}

/**
 * A suspension resolves every open report ABOUT the member (ModerationService::
 * resolve_open_user_reports), so those profile-report rows are finished. A report on
 * their post stays open: the post still needs a decision.
 *
 * @param {number|string} userId Suspended member.
 */
function dropMemberReportRows( userId ) {
	document.querySelectorAll( '[data-bn-reported-member="' + userId + '"]' ).forEach( ( row ) => {
		dropReportRow( row.dataset.reportId );
	} );
}

/**
 * Ask a moderator to confirm an action against a member and give the reason
 * the member will read. The box opens with the standard wording, so pressing
 * Enter sends what one click used to send; editing it says why in plain words.
 *
 * @param {string} title        Dialog title.
 * @param {string} body         What happens next, for the moderator.
 * @param {string} defaultValue Standard wording.
 * @param {string} confirmLabel Confirm button label.
 * @return {Promise<string|null>} The reason, or null when cancelled.
 */
function askReason( title, body, defaultValue, confirmLabel ) {
	return bnPrompt( {
		title,
		body,
		defaultValue,
		confirmLabel,
		tone: 'danger',
		validate: ( value ) => ( String( value || '' ).trim() ? '' : t( 'reasonRequired', 'Add a reason. The member will see it.' ) ),
	} ).then( ( value ) => ( null === value ? null : String( value ).trim() ) );
}

/**
 * The Space field (and, for a ban, the optional reason) inside a confirm dialog.
 *
 * @param {Array<{id:number,name:string}>} spaces    Spaces to choose from.
 * @param {boolean}                        withReason Add the optional reason field.
 * @return {{node: HTMLElement, select: HTMLSelectElement, reason: HTMLTextAreaElement}}
 */
function spacePicker( spaces, withReason ) {
	const node = document.createElement( 'div' );
	node.className = 'bn-suspend-dialog';
	function field( labelText, control ) {
		const row = document.createElement( 'div' );
		row.className = 'bn-suspend-dialog__field';
		const label = document.createElement( 'label' );
		label.className = 'bn-suspend-dialog__label';
		label.textContent = labelText;
		control.id = 'bn-sp-' + Math.random().toString( 36 ).slice( 2 );
		label.htmlFor = control.id;
		row.appendChild( label );
		row.appendChild( control );
		node.appendChild( row );
	}
	const select = document.createElement( 'select' );
	select.className = 'bn-input';
	spaces.forEach( ( sp ) => {
		const opt = document.createElement( 'option' );
		opt.value = String( sp.id );
		opt.textContent = sp.parent && sp.parent.name ? sp.parent.name + ' / ' + sp.name : sp.name;
		select.appendChild( opt );
	} );
	field( t( 'spaceFieldLabel', 'Space' ), select );
	const reason = document.createElement( 'textarea' );
	reason.className = 'bn-textarea';
	reason.rows = 2;
	reason.maxLength = 500;
	if ( withReason ) {
		field( t( 'banReasonLabel', 'Reason (optional)' ), reason );
	}
	return { node, select, reason };
}

/**
 * Shadow-ban a member (POST) or lift it (DELETE), then reload the row.
 *
 * @param {Object} ctx    Row context: userId, restUrl, restNonce.
 * @param {string} method POST or DELETE.
 */
function* setShadowBan( ctx, method ) {
	const res = yield restFetch( 'users/' + ctx.userId + '/shadow-ban', { base: ctx.restUrl, nonce: ctx.restNonce, method, toastOnError: false } );
	if ( res.ok ) {
		bnReloadWithToast( 'POST' === method ? t( 'shadowBanned', 'Member shadow-banned. They are not told.' ) : t( 'shadowBanLifted', 'Shadow ban lifted.' ), { tone: 'success' } );
	} else {
		toastRestError( res, t( 'shadowBanFailed', 'Could not change the shadow ban. Try again.' ) );
	}
}

const moderationStore = store( 'buddynext/moderation', {

	/* ── Derived state: the offender's live strike standing ─────────────────
	 *
	 * Each queue row's context carries `strikes` — the offender's active
	 * (non-reversed) strike count, seeded server-side by the queue's enrich pass.
	 * strikeUser() and reverseStrike() write it back, so the Reverse control
	 * tracks the real standing without a reload. Interactivity directives cannot evaluate `!` or `>=` inline, so the
	 * booleans are derived here; getContext() resolves to the row the directive
	 * lives in. ────────────────────────────────────────────────────────────── */
	state: {
		get strikeCount() {
			const ctx = getContext();
			return Math.max( 0, parseInt( ( ctx && ctx.strikes ) || 0, 10 ) || 0 );
		},
		// Shows the Reverse control for a member with strikes (bound negated, so a missing store keeps it hidden). `hidden` is a real DOM property, so a plain
		// boolean is correct here.
		get hasStrikes() { return moderationStore.state.strikeCount > 0; },
		/** @deprecated 1.3.1, removal planned 1.5.0. Bind hidden to !state.hasStrikes. */
		get noStrikes() { return moderationStore.state.strikeCount < 1; },
		get reverseStrikeAria() {
			return fmt( t( 'reverseStrikeAria', 'Reverse the most recent strike (%d active)' ), moderationStore.state.strikeCount );
		},
	},

	actions: {
		/* ── Report-row actions (Community Admin) ─────────────────────── */

		* dismiss() {
			const ctx = getContext();
			if ( ! ctx.reportId || ! ctx.restNonce ) { return; }
			// Real route: POST /reports/{id}/dismiss (no body).
			const res = yield restFetch( 'reports/' + ctx.reportId + '/dismiss', {
				base: ctx.restUrl,
				nonce: ctx.restNonce,
				method: 'POST',
				toastOnError: false,
			} );
			if ( res.ok ) {
				dropReportRow( ctx.reportId );
			} else {
				reportActionFailed( res, ctx.reportId, t( 'dismissFailed', 'Could not dismiss the report. Try again.' ) );
			}
		},

		* removeContent() {
			const ctx = getContext();
			if ( ! ctx.reportId || ! ctx.restNonce ) { return; }
			const ok = yield bnConfirm( {
				title: t( 'removeContentTitle', 'Remove this content?' ),
				body: t( 'removeContentBody', 'The reported item will be taken down from public view and the report marked resolved.' ),
				confirmLabel: t( 'removeLabel', 'Remove' ),
				tone: 'danger',
			} );
			if ( ! ok ) { return; }
			// Real route: POST /reports/{id}/remove — soft-removes the
			// content (status → removed) and resolves the report.
			const res = yield restFetch( 'reports/' + ctx.reportId + '/remove', {
				base: ctx.restUrl,
				nonce: ctx.restNonce,
				method: 'POST',
				toastOnError: false,
			} );
			if ( res.ok ) {
				dropReportRow( ctx.reportId );
				bnToast( t( 'contentRemoved', 'Content removed' ), { tone: 'success' } );
			} else {
				reportActionFailed( res, ctx.reportId, t( 'removeContentFailed', 'Could not remove the content. Try again.' ) );
			}
		},

		/* Resolve without removing the content — the report was reviewed and needs
		 * no further action (mirrors the wp-admin queue's Resolve button). */
		* resolveReport() {
			const ctx = getContext();
			if ( ! ctx.reportId || ! ctx.restNonce ) { return; }
			const res = yield restFetch( 'reports/' + ctx.reportId + '/resolve', {
				base: ctx.restUrl,
				nonce: ctx.restNonce,
				method: 'POST',
				toastOnError: false,
			} );
			if ( res.ok ) {
				dropReportRow( ctx.reportId );
				bnToast( t( 'reportResolved', 'Report resolved' ), { tone: 'success' } );
			} else {
				reportActionFailed( res, ctx.reportId, t( 'resolveFailed', 'Could not resolve the report. Try again.' ) );
			}
		},

		/* Escalate for a second-line reviewer — the row stays in the queue,
		 * flagged, rather than disappearing like dismiss/resolve/remove. */
		* escalateReport() {
			const ctx = getContext();
			if ( ! ctx.reportId || ! ctx.restNonce ) { return; }
			const res = yield restFetch( 'reports/' + ctx.reportId + '/escalate', {
				base: ctx.restUrl,
				nonce: ctx.restNonce,
				method: 'POST',
				toastOnError: false,
			} );
			if ( res.ok ) {
				ctx.escalated      = true;
				ctx.moreMenuOpen   = false;
				bnToast( t( 'reportEscalated', 'Report escalated' ), { tone: 'success' } );
			} else if ( 409 === res.status ) {
				// Another moderator escalated or closed it: the row may still be open
				// but flagged, so redraw it instead of guessing which.
				bnReloadWithToast( restError( res ), { tone: 'info' } );
			} else {
				reportActionFailed( res, ctx.reportId, t( 'escalateFailed', 'Could not escalate the report. Try again.' ) );
			}
		},

		/* -- Report row "... More" menu ------------------------------ */

		toggleMoreMenu() {
			const ctx = getContext();
			ctx.moreMenuOpen = ! ctx.moreMenuOpen;
		},

		/**
		 * Close a report row's overflow menu when a click lands outside it.
		 * Bound directly on .bn-ca-more-menu-wrap via data-wp-on-document--click,
		 * so getElement().ref IS the wrap and getContext() resolves to that row.
		 * Mirrors profile/store.js closeMenusOnOutside().
		 *
		 * @param {MouseEvent} event The document click event.
		 */
		closeMoreMenuOnOutside( event ) {
			const ctx = getContext();
			if ( ! ctx || ! ctx.moreMenuOpen ) { return; }
			const ref = getElement() && getElement().ref;
			if ( ref && ! ref.contains( event.target ) ) {
				ctx.moreMenuOpen = false;
			}
		},

		// Content warning: pick a type (setCwType) then apply/clear on the post.
		// Real route: PUT /posts/{id}/content-warning { content_warning, content_warning_type }.
		// The moderator control for a feature that was otherwise REST-only (card 10325560448).
		setCwType( event ) {
			getContext().cwType = event.target.value;
		},

		* setContentWarning() {
			const ctx = getContext();
			if ( ! ctx.objectId || ! ctx.restNonce ) { return; }
			const res = yield restFetch( 'posts/' + ctx.objectId + '/content-warning', {
				base: ctx.restUrl,
				nonce: ctx.restNonce,
				method: 'PUT',
				body: { content_warning: true, content_warning_type: ctx.cwType || 'nsfw' },
				toastOnError: false,
			} );
			if ( res.ok ) {
				ctx.cwHasWarning = true;
				bnToast( t( 'cwAdded', 'Content warning applied' ), { tone: 'success' } );
			} else {
				toastRestError( res, t( 'cwFailed', 'Could not update the content warning. Try again.' ) );
			}
		},

		* clearContentWarning() {
			const ctx = getContext();
			if ( ! ctx.objectId || ! ctx.restNonce ) { return; }
			const res = yield restFetch( 'posts/' + ctx.objectId + '/content-warning', {
				base: ctx.restUrl,
				nonce: ctx.restNonce,
				method: 'PUT',
				body: { content_warning: false, content_warning_type: ctx.cwType || 'nsfw' },
				toastOnError: false,
			} );
			if ( res.ok ) {
				ctx.cwHasWarning = false;
				bnToast( t( 'cwCleared', 'Content warning cleared' ), { tone: 'success' } );
			} else {
				toastRestError( res, t( 'cwFailed', 'Could not update the content warning. Try again.' ) );
			}
		},

		* warnUser() {
			const ctx = getContext();
			if ( ! ctx.userId || ! ctx.restNonce ) { return; }
			// Ask first, with the reason the member will read. One click used to send
			// a fixed sentence with no way to say what the warning was for.
			const message = yield askReason( t( 'warnTitle', 'Warn this member?' ), t( 'warnBody', 'They are notified and can read this message on their Account status page.' ), t( 'warnPolicyReminder', 'Content policy reminder' ), t( 'warnConfirm', 'Send warning' ) );
			if ( null === message ) { return; }
			// Real route: POST /users/{id}/warn { message, space_id } — logs the
			// warning and notifies the user (no strike penalty). space_id carries
			// the space the report came from: a site admin does not need it, but a
			// space moderator's authority to warn is scoped to their own space, so
			// the endpoint would 403 without it.
			const res = yield restFetch( 'users/' + ctx.userId + '/warn', {
				base: ctx.restUrl,
				nonce: ctx.restNonce,
				method: 'POST',
				body: { message, space_id: ctx.spaceId || 0 },
				toastOnError: false,
			} );
			bnToast( res.ok ? t( 'warningSent', 'Warning sent.' ) : restError( res, t( 'warnUserFailed', 'Could not warn the user.' ) ), { tone: res.ok ? 'success' : 'danger' } );
		},

		* strikeUser() {
			const ctx = getContext();
			if ( ! ctx.userId || ! ctx.restNonce ) { return; }
			// A strike counts toward automatic suspension, so it is never one click.
			const reason = yield askReason( t( 'strikeTitle', 'Issue a strike?' ), t( 'strikeBody', 'They can read this reason on their Account status page. Strikes add up toward automatic suspension.' ), t( 'strikeReportedContent', 'Strike issued for reported content' ), t( 'strikeConfirm', 'Issue strike' ) );
			if ( null === reason ) { return; }
			// Real route: POST /users/{id}/strikes { reason }.
			const res = yield restFetch( 'users/' + ctx.userId + '/strikes', {
				base: ctx.restUrl,
				nonce: ctx.restNonce,
				method: 'POST',
				body: { reason },
				toastOnError: false,
			} );
			if ( res.ok ) {
				// Reflect the new standing so
				// the Reverse control appears — the admin who just struck someone by
				// mistake must be able to undo it without hunting for a reload.
				ctx.strikes = ( parseInt( ctx.strikes || 0, 10 ) || 0 ) + 1;
				// This strike may have tripped automatic suspension.
				if ( res.data && res.data.suspended ) {
					dropMemberReportRows( ctx.userId );
				}
				bnToast( t( 'strikeIssued', 'Strike issued.' ), { tone: 'success' } );
			} else {
				toastRestError( res, t( 'strikeUserFailed', 'Could not issue a strike.' ) );
			}
		},

		/**
		 * Reverse (undo) the offender's most recent active strike.
		 *
		 * The counterpart to strikeUser. Both the read and the write already exist
		 * at the REST layer — nothing new is registered here:
		 *   GET  /users/{id}/strikes               → { count, strikes[] }, newest first,
		 *                                            non-reversed only (ModerationService::get_strikes)
		 *   POST /users/{id}/strikes/{sid}/reverse → { reversed: true }
		 * The list call is what resolves {sid}: the queue row knows the offender and
		 * the count, not the individual strike IDs.
		 *
		 * No confirm dialog on purpose. This is a corrective, non-destructive action
		 * (it clears a sanction) — gating it behind a scary "are you sure" would
		 * misrepresent its weight. Both outcomes are toasted because this action
		 * opts out of restFetch's shared error toast.
		 */
		* reverseStrike() {
			const ctx = getContext();
			if ( ! ctx.userId || ! ctx.restNonce ) { return; }

			const list = yield restFetch( 'users/' + ctx.userId + '/strikes', {
				base: ctx.restUrl,
				nonce: ctx.restNonce,
				toastOnError: false,
			} );

			if ( ! list.ok ) {
				const lmsg = restError( list, t( 'reverseStrikeFailed', 'Could not reverse the strike. Try again.' ) );
				bnToast( lmsg, { tone: 'danger' } );
				return;
			}

			const strikes = ( list.data && Array.isArray( list.data.strikes ) ) ? list.data.strikes : [];
			if ( ! strikes.length ) {
				// Someone else already cleared it. Re-sync the row rather than leave a
				// Reverse control pointing at nothing.
				ctx.strikes = 0;
				bnToast( t( 'noActiveStrikes', 'This member has no active strikes.' ), { tone: 'info' } );
				return;
			}

			const res = yield restFetch( 'users/' + ctx.userId + '/strikes/' + strikes[ 0 ].id + '/reverse', {
				base: ctx.restUrl,
				nonce: ctx.restNonce,
				method: 'POST',
				toastOnError: false,
			} );

			if ( res.ok ) {
				ctx.strikes = Math.max( 0, strikes.length - 1 );
				bnToast( t( 'strikeReversed', 'Strike reversed' ), { tone: 'success' } );
			} else {
				const emsg = restError( res, t( 'reverseStrikeFailed', 'Could not reverse the strike. Try again.' ) );
				bnToast( emsg, { tone: 'danger' } );
			}
		},

		* suspendUser() {
			const ctx = getContext();
			if ( ! ctx.userId || ! ctx.restNonce ) { return; }
			const st = ( moderationStore && moderationStore.state ) || {};
			const choice = yield bnSuspendDialog( {
				title: t( 'suspendUserTitle', 'Suspend this member?' ),
				body: t( 'suspendUserBody', 'They lose posting access, and see the reason you choose on their account page and in the suspension email.' ),
				confirmLabel: t( 'suspendLabel', 'Suspend' ),
				reasons: st.suspensionReasons || [],
				noteMax: st.suspendNoteMax || 300,
				allowIndefinite: !! st.canSuspendForever,
				labels: {
					reason: t( 'suspendReasonLabel', 'Reason (shown to the member)' ),
					pick: t( 'suspendReasonPick', 'Choose a reason' ),
					note: t( 'suspendNoteLabel', 'Note (optional, required for Other)' ),
					length: t( 'suspendLengthLabel', 'Suspension length' ),
					indefinite: t( 'suspendIndefinite', 'Indefinite (until lifted)' ),
					oneDay: t( 'suspendOneDay', '1 day' ),
					days: t( 'suspendDays', '%d days' ),
					hide: t( 'suspendHidePosts', 'Hide their posts while suspended' ),
					needReason: t( 'suspendNeedReason', 'Choose a reason. The member will see it.' ),
					needNote: t( 'suspendNeedNote', 'Add a note to explain the reason when you choose Other.' ),
				},
			} );
			if ( ! choice ) { return; }
			// POST /users/{id}/suspend: the server composes the member-facing reason
			// from reason_code + note, exactly as the wp-admin modal's does.
			const body = { reason_code: choice.reason_code, note: choice.note, hide_posts: choice.hide_posts };
			if ( choice.duration_days > 0 ) { body.duration_days = choice.duration_days; }
			const res = yield restFetch( 'users/' + ctx.userId + '/suspend', {
				base: ctx.restUrl,
				nonce: ctx.restNonce,
				method: 'POST',
				body,
				toastOnError: false,
			} );
			if ( res.ok ) {
				ctx.moreMenuOpen = false;
				dropMemberReportRows( ctx.userId );
				bnToast( t( 'userSuspended', 'Member suspended.' ), { tone: 'success' } );
			} else {
				toastRestError( res, t( 'suspendUserFailed', 'Could not suspend the user.' ) );
			}
		},

		/**
		 * Lift a member's suspension (DELETE /users/{id}/suspend). Community admin
		 * member rows and report rows. A 409 means someone already lifted it.
		 */
		* unsuspendUser() {
			const ctx = getContext();
			if ( ! ctx.userId || ! ctx.restNonce ) { return; }
			const ok = yield bnConfirm( {
				title: ctx.name ? fmt( t( 'unsuspendTitleNamed', 'Lift %s\'s suspension?' ), ctx.name ) : t( 'unsuspendTitle', 'Lift this suspension?' ),
				body: t( 'unsuspendBody', 'They can post and take part again straight away. This is recorded in the moderation log.' ),
				confirmLabel: t( 'unsuspendLabel', 'Unsuspend' ),
				tone: 'default',
			} );
			if ( ! ok ) { return; }
			const res = yield restFetch( 'users/' + ctx.userId + '/suspend', {
				base: ctx.restUrl,
				nonce: ctx.restNonce,
				method: 'DELETE',
				toastOnError: false,
			} );
			if ( res.ok ) {
				bnReloadWithToast( t( 'userUnsuspended', 'Suspension lifted.' ), { tone: 'success' } );
			} else if ( 409 === res.status ) {
				bnReloadWithToast( t( 'alreadyUnsuspended', 'This suspension was already lifted.' ), { tone: 'info' } );
			} else {
				toastRestError( res, t( 'unsuspendFailed', 'Could not lift the suspension. Try again.' ) );
			}
		},

		/** Site moderator: hide what a member posts from everyone else, without telling them (community admin row). */
		* shadowBan() {
			const ctx = getContext();
			if ( ! ctx.userId || ! ctx.restNonce ) { return; }
			const ok = yield bnConfirm( {
				title: fmt( t( 'shadowBanTitle', 'Shadow-ban %s?' ), ctx.name || '' ),
				body: t( 'shadowBanBody', 'They can keep posting, but nobody else sees what they post and they are not told. Site moderators still see it.' ),
				confirmLabel: t( 'shadowBanLabel', 'Shadow-ban' ),
				tone: 'danger',
			} );
			if ( ok ) { yield* setShadowBan( ctx, 'POST' ); }
		},

		/** Site moderator: show a shadow-banned member's posts again. */
		* liftShadowBan() {
			const ctx = getContext();
			if ( ctx.userId && ctx.restNonce ) { yield* setShadowBan( ctx, 'DELETE' ); }
		},

		/**
		 * Site moderator: ban a member from one of their Spaces (community admin row).
		 * Lists the Spaces they belong to and do not own; POST /spaces/{id}/bans.
		 */
		* banFromSpace() {
			const ctx = getContext();
			if ( ! ctx.userId || ! ctx.restNonce ) { return; }
			// shortcut: first 50 Spaces only (the route's cap); page it if members outgrow that.
			const list = yield restFetch( 'users/' + ctx.userId + '/spaces?status=bannable&per_page=50', { base: ctx.restUrl, nonce: ctx.restNonce, toastOnError: false } );
			if ( ! list.ok ) {
				toastRestError( list, t( 'spacesLoadFailed', 'Could not load this member\'s Spaces. Try again.' ) );
				return;
			}
			const spaces = Array.isArray( list.data ) ? list.data : [];
			if ( ! spaces.length ) {
				bnReloadWithToast( t( 'noSpacesToBan', 'This member is no longer in a Space you can ban them from.' ), { tone: 'info' } );
				return;
			}
			const picker = spacePicker( spaces, true );
			const ok = yield bnConfirm( {
				title: fmt( t( 'banFromSpaceTitle', 'Ban %s from a Space?' ), ctx.name || '' ),
				body: t( 'banFromSpaceBody', 'They leave the Space and cannot rejoin until the ban is lifted. This is recorded in the moderation log.' ),
				confirmLabel: t( 'banLabel', 'Ban' ),
				tone: 'danger',
				extraNode: picker.node,
			} );
			if ( ! ok ) { return; }
			const res = yield restFetch( 'spaces/' + picker.select.value + '/bans', {
				base: ctx.restUrl,
				nonce: ctx.restNonce,
				method: 'POST',
				body: { user_id: ctx.userId, reason: picker.reason.value.trim() },
				toastOnError: false,
			} );
			if ( res.ok ) {
				bnReloadWithToast( t( 'spaceBanned', 'Banned from the Space.' ), { tone: 'success' } );
			} else {
				toastRestError( res, t( 'spaceBanFailed', 'Could not ban the member. Try again.' ) );
			}
		},

		/**
		 * Site moderator: lift one of a member's Space bans (community admin row).
		 * DELETE /spaces/{id}/bans/{user_id}; a 404 means it was already lifted.
		 */
		* unbanFromSpace() {
			const ctx = getContext();
			if ( ! ctx.userId || ! ctx.restNonce ) { return; }
			const list = yield restFetch( 'users/' + ctx.userId + '/spaces?status=banned&per_page=50', { base: ctx.restUrl, nonce: ctx.restNonce, toastOnError: false } );
			if ( ! list.ok ) {
				toastRestError( list, t( 'spacesLoadFailed', 'Could not load this member\'s Spaces. Try again.' ) );
				return;
			}
			const spaces = Array.isArray( list.data ) ? list.data : [];
			if ( ! spaces.length ) {
				bnReloadWithToast( t( 'noSpaceBans', 'This member has no Space bans now.' ), { tone: 'info' } );
				return;
			}
			const picker = spacePicker( spaces, false );
			const ok = yield bnConfirm( {
				title: fmt( t( 'unbanFromSpaceTitle', 'Lift a Space ban for %s?' ), ctx.name || '' ),
				body: t( 'unbanFromSpaceBody', 'They can ask to join that Space again. This is recorded in the moderation log.' ),
				confirmLabel: t( 'unbanLabel', 'Lift ban' ),
				tone: 'default',
				extraNode: picker.node,
			} );
			if ( ! ok ) { return; }
			const res = yield restFetch( 'spaces/' + picker.select.value + '/bans/' + ctx.userId, {
				base: ctx.restUrl,
				nonce: ctx.restNonce,
				method: 'DELETE',
				toastOnError: false,
			} );
			if ( res.ok ) {
				bnReloadWithToast( t( 'spaceUnbanned', 'Space ban lifted.' ), { tone: 'success' } );
			} else if ( 404 === res.status ) {
				bnReloadWithToast( t( 'alreadyUnbanned', 'That ban was already lifted.' ), { tone: 'info' } );
			} else {
				toastRestError( res, t( 'spaceUnbanFailed', 'Could not lift the ban. Try again.' ) );
			}
		},

		/* ── Account-status (member-facing) ────────────────────────── */

		submitAppeal: withSyncEvent( function* ( event ) {
			if ( event && event.preventDefault ) { event.preventDefault(); }
			const ctx     = getContext();
			const field   = document.getElementById( 'bn-acct-appeal-msg' );
			const message = field ? field.value.trim() : '';
			if ( ! ctx.suspensionId || ! ctx.restNonce ) { return; }
			if ( message.length < 10 ) {
				bnToast( t( 'appealTooShort', 'Describe why you are appealing (at least 10 characters).' ), { tone: 'danger' } );
				if ( field ) { field.focus(); }
				return;
			}
			// Real route: POST /appeals { suspension_id, message }.
			const res = yield restFetch( 'appeals', {
				base: ctx.restUrl,
				nonce: ctx.restNonce,
				method: 'POST',
				body: { suspension_id: ctx.suspensionId, message },
				toastOnError: false,
			} );
			if ( res.ok ) {
				// Reload so the banner re-renders in its "under review" state.
				bnReloadWithToast( t( 'appealSubmitted', 'Your appeal has been submitted.' ), { tone: 'success' } );
			} else {
				const emsg = restError( res, t( 'appealSubmitFailed', 'Could not submit your appeal. Try again.' ) );
				bnToast( emsg, { tone: 'danger' } );
			}
		} ),

		/* ── Appeal review (community-admin Appeals tab) ───────────── */

		* approveAppeal() {
			const ctx = getContext();
			if ( ! ctx.appealId || ! ctx.restNonce ) { return; }
			const note = yield bnPrompt( {
				...appealNoteField(),
				title: t( 'approveAppealTitle', 'Approve this appeal?' ),
				body: t( 'approveAppealBody', 'The member’s suspension will be lifted and they will be notified.' ),
				confirmLabel: t( 'approveLabel', 'Approve' ),
				// Approving an appeal lifts a suspension; it is not a destructive action.
				tone: 'default',
			} );
			if ( null === note ) { return; }
			// Real route: POST /appeals/{id}/resolve { decision, reviewer_note }.
			const res = yield restFetch( 'appeals/' + ctx.appealId + '/resolve', {
				base: ctx.restUrl,
				nonce: ctx.restNonce,
				method: 'POST',
				body: { decision: 'approved', reviewer_note: note.trim() },
				toastOnError: false,
			} );
			if ( res.ok ) {
				bnToast( t( 'appealApproved', 'Appeal approved. Suspension lifted' ), { tone: 'success' } );
				const row = document.querySelector( '[data-appeal-id="' + ctx.appealId + '"]' );
				if ( row ) { row.remove(); }
			} else {
				const emsg = restError( res, t( 'approveAppealFailed', 'Could not approve the appeal. Try again.' ) );
				bnToast( emsg, { tone: 'danger' } );
			}
		},

		* denyAppeal() {
			const ctx = getContext();
			if ( ! ctx.appealId || ! ctx.restNonce ) { return; }
			const note = yield bnPrompt( {
				...appealNoteField(),
				title: t( 'denyAppealTitle', 'Deny this appeal?' ),
				body: t( 'denyAppealBody', 'The suspension stays in place. The member will be notified of the decision.' ),
				confirmLabel: t( 'denyLabel', 'Deny' ),
				tone: 'danger',
			} );
			if ( null === note ) { return; }
			const res = yield restFetch( 'appeals/' + ctx.appealId + '/resolve', {
				base: ctx.restUrl,
				nonce: ctx.restNonce,
				method: 'POST',
				body: { decision: 'denied', reviewer_note: note.trim() },
				toastOnError: false,
			} );
			if ( res.ok ) {
				bnToast( t( 'appealDenied', 'Appeal denied' ), { tone: 'success' } );
				const row = document.querySelector( '[data-appeal-id="' + ctx.appealId + '"]' );
				if ( row ) { row.remove(); }
			} else {
				const emsg = restError( res, t( 'denyAppealFailed', 'Could not deny the appeal. Try again.' ) );
				bnToast( emsg, { tone: 'danger' } );
			}
		},

		/* ── Space moderation actions ──────────────────────────────── */

		/* Every action below opts out of restFetch's default error toast
		 * (toastOnError: false) because it owns its own feedback. Each one MUST
		 * therefore report both outcomes itself — an unreported failure (a 403,
		 * say) is indistinguishable from success to the moderator. */

		* dismissReport() {
			const ctx = getContext();
			if ( ! ctx.reportId || ! ctx.restNonce ) { return; }
			const res = yield restFetch( 'reports/' + ctx.reportId + '/dismiss', {
				base: ctx.restUrl,
				nonce: ctx.restNonce,
				method: 'POST',
				toastOnError: false,
			} );
			if ( res.ok ) {
				dropReportRow( ctx.reportId );
			} else {
				reportActionFailed( res, ctx.reportId, t( 'dismissFailed', 'Could not dismiss the report. Try again.' ) );
			}
		},

		* warnMember() {
			const ctx = getContext();
			if ( ! ctx.userId || ! ctx.restNonce ) { return; }
			const message = yield askReason( t( 'warnTitle', 'Warn this member?' ), t( 'warnBody', 'They are notified and can read this message on their Account status page.' ), t( 'warnSpaceRule', 'Space rule violation' ), t( 'warnConfirm', 'Send warning' ) );
			if ( null === message ) { return; }
			// space_id scopes the warning to this space — it is what authorises a
			// space moderator (who holds no site-wide moderation capability) to
			// issue it.
			const res = yield restFetch( 'users/' + ctx.userId + '/warn', {
				base: ctx.restUrl,
				nonce: ctx.restNonce,
				method: 'POST',
				body: { message, space_id: ctx.spaceId || 0 },
				toastOnError: false,
			} );
			bnToast( res.ok ? t( 'memberWarned', 'Warning sent.' ) : restError( res, t( 'warnMemberFailed', 'Could not warn the member.' ) ), { tone: res.ok ? 'success' : 'danger' } );
		},

		* removeFromSpace() {
			const ctx = getContext();
			if ( ! ctx.userId || ! ctx.spaceId || ! ctx.restNonce ) { return; }
			const ok = yield bnConfirm( {
				title: t( 'removeFromSpaceTitle', 'Remove this member from the space?' ),
				body: t( 'removeFromSpaceBody', 'They will lose access to this space immediately. This does not suspend their platform account.' ),
				confirmLabel: t( 'removeLabel', 'Remove' ),
				tone: 'danger',
			} );
			if ( ! ok ) { return; }
			const res = yield restFetch( 'spaces/' + ctx.spaceId + '/members/' + ctx.userId, {
				base: ctx.restUrl,
				nonce: ctx.restNonce,
				method: 'DELETE',
				toastOnError: false,
			} );
			// Only reload on success — reloading after a failure just re-renders
			// the unchanged list and reads as "nothing happened".
			if ( res.ok ) {
				window.location.reload();
			} else {
				toastRestError( res, t( 'removeFromSpaceFailed', 'Could not remove the member from this space. Try again.' ) );
			}
		},

		* approveJoinRequest() {
			const ctx = getContext();
			if ( ! ctx.userId || ! ctx.spaceId || ! ctx.restNonce ) { return; }
			// Spec-conformant route is POST /spaces/{id}/members/{uid}/approve — the
			// PUT used here matched no registered route, so the request silently failed.
			const res = yield restFetch( 'spaces/' + ctx.spaceId + '/members/' + ctx.userId + '/approve', {
				base: ctx.restUrl,
				nonce: ctx.restNonce,
				method: 'POST',
				toastOnError: false,
			} );
			if ( res.ok ) {
				window.location.reload();
			} else {
				joinRequestFailed( res, t( 'approveRequestFailed', 'Could not approve the join request. Try again.' ) );
			}
		},

		* declineJoinRequest() {
			const ctx = getContext();
			if ( ! ctx.userId || ! ctx.spaceId || ! ctx.restNonce ) { return; }
			// Spec-conformant route is POST /spaces/{id}/members/{uid}/decline. The old
			// DELETE /spaces/{id}/members/{uid} hit the remove-member route (or none) and
			// silently failed for a pending request.
			const res = yield restFetch( 'spaces/' + ctx.spaceId + '/members/' + ctx.userId + '/decline', {
				base: ctx.restUrl,
				nonce: ctx.restNonce,
				method: 'POST',
				toastOnError: false,
			} );
			if ( res.ok ) {
				window.location.reload();
			} else {
				joinRequestFailed( res, t( 'declineRequestFailed', 'Could not decline the join request. Try again.' ) );
			}
		},
	},
} );

I18N = ( moderationStore.state && moderationStore.state.i18n ) || {};
