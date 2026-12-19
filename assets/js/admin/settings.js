/* BuddyNext — Settings page admin JS.
 *
 * Two features wired here:
 *
 *   1. Settings search — filters visible fields/sections by title and
 *      visible text on the current tab. Cmd/Ctrl+K focuses the input.
 *      Cross-tab discovery is handled by a small static index that
 *      surfaces "found on the {Other} tab" hints when the query
 *      matches a known tab label.
 *
 *   2. Webhook endpoint manager — wires the `[data-bn-webhooks]` card
 *      rendered by Settings::render_webhook_endpoints() to the existing
 *      OutboundWebhookController REST routes (POST /webhooks,
 *      DELETE /webhooks/{id}, POST /webhooks/{id}/test).
 */
( function () {
	'use strict';

	var i18n = ( window.wp && window.wp.i18n ) || {};
	var __ = i18n.__ || function ( s ) { return s; };
	var _n = i18n._n || function ( single, plural, n ) { return 1 === n ? single : plural; };
	var sprintf = i18n.sprintf || function ( s ) { return s; };

	// ─── Settings search ──────────────────────────────────────────────────
	function initSettingsSearch() {
		var input = document.querySelector( '[data-bn-admin-search]' );
		if ( ! input ) {
			return;
		}
		var status = document.querySelector( '[data-bn-admin-search-status]' );

		// Cmd/Ctrl + K focus shortcut — Slack/Linear convention.
		document.addEventListener( 'keydown', function ( e ) {
			if ( ( e.key === 'k' || e.key === 'K' ) && ( e.metaKey || e.ctrlKey ) ) {
				e.preventDefault();
				input.focus();
				input.select();
			}
		} );

		var apply = function () {
			var q = ( input.value || '' ).trim().toLowerCase();
			var fields = document.querySelectorAll( '.bn-field, .bn-section, [class*="bn-section__card"]' );
			var matched = 0;
			fields.forEach( function ( el ) {
				if ( q === '' ) {
					el.hidden = false;
					return;
				}
				var txt = ( el.textContent || '' ).toLowerCase();
				var hit = txt.indexOf( q ) !== -1;
				el.hidden = ! hit;
				if ( hit ) { matched++; }
			} );
			if ( ! status ) { return; }
			if ( q === '' ) {
				status.textContent = '';
				return;
			}
			if ( matched === 0 ) {
				status.textContent = __( 'No matches on this tab. Try another tab from the bar above.', 'buddynext' );
			} else {
				status.textContent = sprintf(
					/* translators: %d: number of matching settings fields on the current tab. */
					_n( '%d match on this tab.', '%d matches on this tab.', matched, 'buddynext' ),
					matched
				);
			}
		};
		input.addEventListener( 'input', apply );
	}

	// ─── Webhook endpoint manager ─────────────────────────────────────────
	function initWebhookManager() {
		var card = document.querySelector( '[data-bn-webhooks]' );
		if ( ! card ) {
			return;
		}
		var restUrl   = card.dataset.bnRestUrl   || '';
		var restNonce = card.dataset.bnRestNonce || '';
		var urlInput  = card.querySelector( '[data-bn-webhook-url]' );
		var addBtn    = card.querySelector( '[data-bn-webhook-add]' );
		var tbody     = card.querySelector( '[data-bn-webhook-tbody]' );
		var status    = card.querySelector( '[data-bn-webhook-status]' );

		function setStatus( msg, isError ) {
			if ( ! status ) { return; }
			status.textContent = msg;
			status.style.color = isError ? 'var(--bn-danger, #dc2626)' : 'var(--bn-ink-3, #6b7280)';
		}

		function selectedEvents() {
			return Array.prototype.map.call(
				card.querySelectorAll( '[data-bn-webhook-event]:checked' ),
				function ( cb ) { return cb.value; }
			);
		}

		// Closing the one-time secret panel refreshes the endpoint table.
		card.addEventListener( 'click', function ( e ) {
			if ( e.target.closest && e.target.closest( '[data-bn-webhook-secret-done]' ) ) {
				window.location.reload();
			}
		} );

		// Add new endpoint.
		if ( addBtn ) {
			addBtn.addEventListener( 'click', function () {
				var url    = ( urlInput.value || '' ).trim();
				var events = selectedEvents();
				if ( ! url ) {
					setStatus( __( 'Enter a URL first.', 'buddynext' ), true );
					return;
				}
				if ( events.length === 0 ) {
					setStatus( __( 'Pick at least one event.', 'buddynext' ), true );
					return;
				}
				addBtn.disabled = true;
				setStatus( __( 'Registering…', 'buddynext' ) );
				fetch( restUrl, {
					method:  'POST',
					headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': restNonce },
					body:    JSON.stringify( { url: url, events: events } ),
				} )
				.then( function ( r ) { return r.json().then( function ( j ) { return { ok: r.ok, body: j }; } ); } )
				.then( function ( res ) {
					addBtn.disabled = false;
					if ( ! res.ok ) {
						setStatus( ( res.body && res.body.message ) || __( 'Registration failed.', 'buddynext' ), true );
						return;
					}
					urlInput.value = '';
					card.querySelectorAll( '[data-bn-webhook-event]:checked' ).forEach( function ( cb ) { cb.checked = false; } );
					// The signing secret comes back once, here. Show it before the
					// reload, or the owner can never verify a signature.
					var panel  = card.querySelector( '[data-bn-webhook-secret-panel]' );
					var secret = res.body && res.body.secret;
					if ( panel && secret ) {
						var field = panel.querySelector( 'input' );
						field.value  = secret;
						panel.hidden = false;
						addBtn.disabled = true;
						setStatus( __( 'Endpoint registered. Copy its signing secret below.', 'buddynext' ) );
						field.focus();
						field.select();
						return;
					}
					// Reload to re-fetch the server-rendered table — simpler than
					// hand-building a row + keeps server-side numbering authoritative.
					window.location.reload();
				} )
				.catch( function () {
					addBtn.disabled = false;
					setStatus( __( 'Network error. Try again.', 'buddynext' ), true );
				} );
			} );
		}

		function escHtml( s ) {
			var d = document.createElement( 'div' );
			d.textContent = ( s === null || s === undefined ) ? '' : String( s );
			return d.innerHTML;
		}

		// Test + delete + view-log via event delegation.
		if ( tbody ) {
			tbody.addEventListener( 'click', function ( e ) {
				var testBtn = e.target.closest( '[data-bn-webhook-test]' );
				var rmBtn   = e.target.closest( '[data-bn-webhook-remove]' );
				var logBtn  = e.target.closest( '[data-bn-webhook-log]' );
				var onBtn   = e.target.closest( '[data-bn-webhook-enable]' );
				if ( onBtn ) {
					onBtn.disabled = true;
					setStatus( __( 'Re-enabling…', 'buddynext' ) );
					fetch( restUrl + '/' + onBtn.dataset.bnWebhookEnable, {
						method: 'PATCH',
						headers: { 'X-WP-Nonce': restNonce, 'Content-Type': 'application/json' },
						body: JSON.stringify( { is_active: true } ),
					} )
					.then( function ( r ) {
						if ( r.ok ) {
							// The Status badge is server-rendered: reload to show it.
							window.location.reload();
							return;
						}
						onBtn.disabled = false;
						setStatus( __( 'Could not re-enable the webhook. Try again.', 'buddynext' ), true );
					} )
					.catch( function () {
						onBtn.disabled = false;
						setStatus( __( 'Network error. Try again.', 'buddynext' ), true );
					} );
					return;
				}
				if ( logBtn ) {
					var logId  = logBtn.dataset.bnWebhookLog;
					var logRow = tbody.querySelector( '[data-bn-webhook-log-row="' + logId + '"]' );
					if ( ! logRow ) { return; }
					var cell = logRow.querySelector( '.bn-webhook-log-cell' );
					if ( logBtn.getAttribute( 'aria-expanded' ) === 'true' ) {
						logRow.hidden = true;
						logBtn.setAttribute( 'aria-expanded', 'false' );
						return;
					}
					logBtn.setAttribute( 'aria-expanded', 'true' );
					logRow.hidden = false;
					cell.textContent = __( 'Loading…', 'buddynext' );
					fetch( restUrl + '/' + logId + '/log', { headers: { 'X-WP-Nonce': restNonce } } )
					.then( function ( r ) { return r.json(); } )
					.then( function ( data ) {
						var items = ( data && data.items ) || [];
						if ( ! items.length ) { cell.textContent = __( 'No deliveries logged yet.', 'buddynext' ); return; }
						var rows = items.map( function ( it ) {
							return '<tr><td>' + escHtml( it.event ) + '</td><td>' + escHtml( it.status ) +
								'</td><td>' + escHtml( it.response_code ) + '</td><td>' + escHtml( it.created_at ) + '</td></tr>';
						} ).join( '' );
						cell.innerHTML = '<table class="bn-webhook-log-table"><thead><tr><th>' + escHtml( __( 'Event', 'buddynext' ) ) +
							'</th><th>' + escHtml( __( 'Status', 'buddynext' ) ) + '</th><th>' + escHtml( __( 'Code', 'buddynext' ) ) +
							'</th><th>' + escHtml( __( 'Time', 'buddynext' ) ) + '</th></tr></thead><tbody>' + rows + '</tbody></table>';
					} )
					.catch( function () { cell.textContent = __( 'Could not load delivery log.', 'buddynext' ); } );
					return;
				}
				if ( testBtn ) {
					var testId = testBtn.dataset.bnWebhookTest;
					testBtn.disabled = true;
					setStatus( __( 'Sending test payload…', 'buddynext' ) );
					fetch( restUrl + '/' + testId + '/test', {
						method: 'POST',
						headers: { 'X-WP-Nonce': restNonce },
					} )
					.then( function ( r ) {
						testBtn.disabled = false;
						if ( r.ok ) {
							setStatus( __( 'Test sent. Check the receiving endpoint.', 'buddynext' ) );
						} else {
							setStatus( sprintf(
								/* translators: %d: HTTP status code returned by the failed test request. */
								__( 'Test failed (HTTP %d).', 'buddynext' ),
								r.status
							), true );
						}
					} )
					.catch( function () {
						testBtn.disabled = false;
						setStatus( __( 'Network error. Try again.', 'buddynext' ), true );
					} );
				} else if ( rmBtn ) {
					window.bnConfirm( {
						title: __( 'Remove webhook', 'buddynext' ),
						message: __( 'Remove this webhook endpoint? This cannot be undone.', 'buddynext' ),
						tone: 'danger',
						okLabel: __( 'Remove', 'buddynext' ),
					} ).then( function ( ok ) {
						if ( ! ok ) {
							return;
						}
						var rmId = rmBtn.dataset.bnWebhookRemove;
						var row  = rmBtn.closest( '[data-bn-webhook-row]' );
						rmBtn.disabled = true;
						setStatus( __( 'Removing…', 'buddynext' ) );
						fetch( restUrl + '/' + rmId, {
							method: 'DELETE',
							headers: { 'X-WP-Nonce': restNonce },
						} )
						.then( function ( r ) {
							rmBtn.disabled = false;
							if ( r.ok ) {
								if ( row ) { row.remove(); }
								setStatus( __( 'Removed.', 'buddynext' ) );
							} else {
								setStatus( __( 'Remove failed.', 'buddynext' ), true );
							}
						} )
						.catch( function () {
							rmBtn.disabled = false;
							setStatus( __( 'Network error. Try again.', 'buddynext' ), true );
						} );
					} );
				}
			} );
		}
	}

	/**
	 * Copy-to-clipboard for every [data-bn-copy] button in the BuddyNext admin,
	 * Free and Pro (redirect URIs, webhook secrets, plan buy links): the one
	 * handler, so two scripts never fight over the same button. Text buttons say
	 * "Copied"; icon buttons (.bn-icon-action) show a check mark and tooltip.
	 * Falls back to select+focus when the async clipboard API is unavailable.
	 */
	function initCopyButtons() {
		document.addEventListener( 'click', function ( e ) {
			var btn = e.target.closest ? e.target.closest( '[data-bn-copy]' ) : null;
			if ( ! btn ) { return; }
			e.preventDefault();
			var input = document.getElementById( btn.getAttribute( 'data-bn-copy' ) );
			if ( ! input ) { return; }
			var done = function () {
				var copied = __( 'Copied', 'buddynext' );
				// Icon buttons (.bn-icon-action) have no text to swap: show the check
				// mark their markup carries and say it in the tooltip and the name.
				if ( btn.classList.contains( 'bn-icon-action' ) ) {
					var tip = btn.querySelector( '.bn-tooltip' );
					if ( ! btn.hasAttribute( 'data-label' ) ) {
						btn.setAttribute( 'data-label', btn.getAttribute( 'aria-label' ) || '' );
						btn.setAttribute( 'data-tip', tip ? tip.textContent : '' );
					}
					btn.classList.add( 'is-copied' );
					btn.setAttribute( 'aria-label', copied );
					if ( tip ) { tip.textContent = copied; tip.setAttribute( 'data-show', '' ); }
					setTimeout( function () {
						btn.classList.remove( 'is-copied' );
						btn.setAttribute( 'aria-label', btn.getAttribute( 'data-label' ) );
						if ( tip ) { tip.textContent = btn.getAttribute( 'data-tip' ); tip.removeAttribute( 'data-show' ); }
					}, 1600 );
					return;
				}
				if ( ! btn.getAttribute( 'data-label' ) ) { btn.setAttribute( 'data-label', btn.textContent ); }
				btn.textContent = copied;
				setTimeout( function () { btn.textContent = btn.getAttribute( 'data-label' ); }, 1600 );
			};
			input.focus();
			input.select();
			if ( navigator.clipboard && navigator.clipboard.writeText ) {
				navigator.clipboard.writeText( input.value ).then( done ).catch( function () {
					try { document.execCommand( 'copy' ); done(); } catch ( _e ) {}
				} );
			} else {
				try { document.execCommand( 'copy' ); done(); } catch ( _e ) {}
			}
		} );
	}

	// ─── Companion installer ──────────────────────────────────────────────
	// Wires the [data-bn-companions] add-on list (rendered by
	// Settings::render_tab_integrations) to the companions/install REST route.
	// Endpoint, nonce, and i18n strings come from data-* attributes on the list
	// so this file stays free of server-rendered values.
	function initCompanions() {
		var list = document.querySelector( '[data-bn-companions]' );
		if ( ! list ) {
			return;
		}
		var endpoint = list.getAttribute( 'data-rest' );
		var nonce    = list.getAttribute( 'data-nonce' );
		var i18nData = {
			installing: list.getAttribute( 'data-i18n-installing' ) || __( 'Installing…', 'buddynext' ),
			installed:  list.getAttribute( 'data-i18n-installed' ) || __( 'Installed. Reloading…', 'buddynext' ),
			failed:     list.getAttribute( 'data-i18n-failed' ) || __( 'Install failed.', 'buddynext' ),
			network:    list.getAttribute( 'data-i18n-network' ) || __( 'Install failed: network error.', 'buddynext' )
		};

		list.querySelectorAll( '.bn-companion-install' ).forEach( function ( btn ) {
			btn.addEventListener( 'click', function () {
				var row  = btn.closest( '.bn-companion-card' );
				var msg  = row ? row.querySelector( '.bn-companion-msg' ) : null;
				var orig = btn.textContent;
				btn.disabled    = true;
				btn.textContent = i18nData.installing;
				if ( msg ) { msg.textContent = ''; }
				fetch( endpoint, {
					method: 'POST',
					headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': nonce },
					body: JSON.stringify( { slug: btn.getAttribute( 'data-slug' ) } )
				} ).then( function ( r ) {
					return r.json().then( function ( d ) { return { ok: r.ok, d: d }; } );
				} ).then( function ( res ) {
					if ( res.ok ) {
						btn.textContent = i18nData.installed;
						if ( res.d && res.d.redirect_url ) {
							window.location.assign( res.d.redirect_url );
						} else {
							window.location.reload();
						}
					} else {
						btn.disabled    = false;
						btn.textContent = orig;
						if ( msg ) { msg.textContent = ( res.d && res.d.message ) ? res.d.message : i18nData.failed; }
					}
				} ).catch( function () {
					btn.disabled    = false;
					btn.textContent = orig;
					if ( msg ) { msg.textContent = i18nData.network; }
				} );
			} );
		} );
	}

	/**
	 * Keep each colour swatch (input[type=color]) in sync with its paired hex
	 * text field so picking a colour updates the hex and typing a valid hex
	 * updates the swatch. The text field is canonical (it saves).
	 */
	function initColorFields() {
		var swatches = document.querySelectorAll( 'input[type="color"][data-bn-color-for]' );
		Array.prototype.forEach.call( swatches, function ( swatch ) {
			var target = document.getElementById( swatch.getAttribute( 'data-bn-color-for' ) );
			if ( ! target ) {
				return;
			}
			swatch.addEventListener( 'input', function () {
				target.value = swatch.value;
			} );
			target.addEventListener( 'input', function () {
				var v = target.value.trim();
				if ( /^#?[0-9a-fA-F]{6}$/.test( v ) ) {
					swatch.value = '#' === v.charAt( 0 ) ? v : '#' + v;
				}
			} );
		} );
	}

	// ─── Secret fields (Generate / Rotate / Show) ────────────────────────
	// Wires the webhook shared-secret controls. Copy is handled by the generic
	// initCopyButtons() above (data-bn-copy). Generation is client-side via the
	// Web Crypto API — a strong 32-byte secret never leaves the browser until
	// the owner clicks Save, so we never round-trip a half-formed value.
	function initSecretFields() {
		function randomSecret() {
			var bytes = new Uint8Array( 32 );
			( window.crypto || window.msCrypto ).getRandomValues( bytes );
			var hex = '';
			for ( var i = 0; i < bytes.length; i++ ) {
				hex += ( '0' + bytes[ i ].toString( 16 ) ).slice( -2 );
			}
			return hex;
		}

		document.addEventListener( 'click', function ( e ) {
			if ( ! e.target.closest ) { return; }

			var gen = e.target.closest( '[data-bn-secret-generate]' );
			if ( gen ) {
				e.preventDefault();
				var genTarget = document.getElementById( gen.getAttribute( 'data-bn-secret-generate' ) );
				if ( ! genTarget ) { return; }
				genTarget.value = randomSecret();
				genTarget.type  = 'text';
				var group = gen.closest( '[data-bn-secret-group]' );
				var msg   = group ? group.querySelector( '[data-bn-secret-msg]' ) : null;
				var reveal = group ? group.querySelector( '[data-bn-secret-reveal]' ) : null;
				if ( reveal ) { reveal.textContent = reveal.getAttribute( 'data-hide-label' ) || __( 'Hide', 'buddynext' ); reveal.setAttribute( 'aria-pressed', 'true' ); }
				if ( msg ) { msg.textContent = msg.getAttribute( 'data-generated-label' ) || __( 'New secret generated. Click Save Settings to apply, then copy it into your receiving service.', 'buddynext' ); }
				return;
			}

			var rev = e.target.closest( '[data-bn-secret-reveal]' );
			if ( rev ) {
				e.preventDefault();
				var revTarget = document.getElementById( rev.getAttribute( 'data-bn-secret-reveal' ) );
				if ( ! revTarget ) { return; }
				var show = 'password' === revTarget.type;
				revTarget.type = show ? 'text' : 'password';
				rev.textContent = show
					? ( rev.getAttribute( 'data-hide-label' ) || __( 'Hide', 'buddynext' ) )
					: ( rev.getAttribute( 'data-show-label' ) || __( 'Show', 'buddynext' ) );
				rev.setAttribute( 'aria-pressed', show ? 'true' : 'false' );
			}
		} );
	}

	// ─── Features tab search ──────────────────────────────────────────────
	// Client-side filter over the feature toggles on the Features tab. Matches
	// the query against each row's label; a group (its `.bn-feature-group`
	// heading + adjacent `.bn-feature-grid`) hides when none of its rows match,
	// and an empty-result note shows when nothing matches at all.
	function initFeatureSearch() {
		var wrap = document.querySelector( '[data-bn-feature-search]' );
		if ( ! wrap ) {
			return;
		}
		var input = wrap.querySelector( '[data-bn-feature-search-input]' );
		var empty = wrap.querySelector( '[data-bn-feature-search-empty]' );
		if ( ! input ) {
			return;
		}

		var grids = document.querySelectorAll( '.bn-feature-grid' );

		var apply = function () {
			var q = ( input.value || '' ).trim().toLowerCase();
			var total = 0;

			grids.forEach( function ( grid ) {
				var visible = 0;
				grid.querySelectorAll( '.bn-feature-row' ).forEach( function ( row ) {
					var label = row.querySelector( '.bn-feature-row__label' );
					var txt   = ( label ? label.textContent : row.textContent ) || '';
					var hit   = q === '' || txt.toLowerCase().indexOf( q ) !== -1;
					row.hidden = ! hit;
					if ( hit ) { visible++; }
				} );
				total += visible;

				// Hide the grid and its preceding group heading when empty.
				grid.hidden = visible === 0;
				var heading = grid.previousElementSibling;
				if ( heading && heading.classList.contains( 'bn-feature-group' ) ) {
					heading.hidden = visible === 0;
				}
			} );

			if ( empty ) {
				empty.hidden = ! ( q !== '' && total === 0 );
			}
		};

		input.addEventListener( 'input', apply );
	}

	// ─── Sub-options follow their switch ──────────────────────────────────
	// A row with data-bn-show-if='[{"key":name,"in":[values]|null}]' shows only while every
	// parent control passes (in null = any value but '' or '0'). Hiding also disables the
	// row's fieldset, so nothing is submitted and the server keeps the stored value;
	// the inputs keep their own values for when the parent comes back.
	function controlValue( form, name ) {
		var value = null;
		var found = false;
		form.querySelectorAll( '[name="' + name.replace( /["\\]/g, '\\$&' ) + '"]' ).forEach( function ( el ) {
			found = true;
			if ( el.disabled ) {
				return;
			}
			if ( 'checkbox' === el.type || 'radio' === el.type ) {
				if ( el.checked ) {
					value = el.value;
				} else if ( 'checkbox' === el.type && null === value ) {
					value = '0';
				}
				return;
			}
			value = el.value;
		} );
		// A parent that is on the screen but disabled (hidden by its own parent) counts as off.
		return found && null === value ? '0' : value;
	}

	function applyShowIf() {
		document.querySelectorAll( '[data-bn-show-if]' ).forEach( function ( row ) {
			var rules;
			try {
				rules = JSON.parse( row.getAttribute( 'data-bn-show-if' ) );
			} catch ( e ) {
				return;
			}
			var form = row.closest( 'form' ) || document;
			var on = rules.every( function ( rule ) {
				var value = controlValue( form, rule.key );
				if ( null === value ) {
					return true; // The parent is not on this screen: the server already decided.
				}
				return rule.in ? rule.in.indexOf( value ) !== -1 : '' !== value && '0' !== value;
			} );
			row.hidden = ! on;
			var deps = row.querySelector( ':scope > .bn-opt__deps' );
			if ( deps ) {
				deps.disabled = ! on;
			}
		} );
	}

	function initShowIf() {
		if ( ! document.querySelector( '[data-bn-show-if]' ) ) {
			return;
		}
		document.addEventListener( 'change', applyShowIf );
		document.addEventListener( 'input', function ( event ) {
			if ( event.target && 'SELECT' === event.target.tagName ) {
				applyShowIf();
			}
		} );
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', function () {
			initSettingsSearch();
			initWebhookManager();
			initCopyButtons();
			initCompanions();
			initColorFields();
			initSecretFields();
			initFeatureSearch();
			initShowIf();
		} );
	} else {
		initSettingsSearch();
		initWebhookManager();
		initCopyButtons();
		initCompanions();
		initColorFields();
		initSecretFields();
		initFeatureSearch();
		initShowIf();
	}
} )();
