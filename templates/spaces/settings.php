<?php
/**
 * Template: Space Settings
 *
 * Renders the settings panel for a single space. Only accessible to
 * space admins/moderators or site admins. Composes from v2 primitives
 * (.bn-card, .bn-tabs, .bn-input, .bn-textarea, .bn-select, .bn-toggle,
 * .bn-btn, .bn-modal-backdrop, .bn-badge) — no bespoke design language.
 *
 * Tab markup + per-tab panels live in `templates/parts/space-settings-*`.
 * This file is a thin composer: permission gate → POST handlers → render.
 *
 * Expected context var (set by template loader):
 *   $space_id (int) — the current space's primary key.
 *
 * @package BuddyNext
 * @since   1.0.0
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// ── Resolve space ─────────────────────────────────────────────────────────────

$space_id = isset( $space_id ) ? absint( $space_id ) : 0;

if ( ! $space_id ) {
	wp_die( esc_html__( 'Space not found.', 'buddynext' ), '', array( 'response' => 404 ) );
}

// ── Permission gate ───────────────────────────────────────────────────────────

if ( ! buddynext_can( get_current_user_id(), 'buddynext-spaces/manage-settings', array( 'space_id' => $space_id ) ) ) {
	buddynext_get_template(
		'parts/space-no-access.php',
		array(
			'space_id' => $space_id,
			'surface'  => 'manage',
		)
	);
	return;
}

// This screen admits a MODERATOR. It does not follow that a moderator may change
// everything on it — moderation settings are their job (join approval, banned
// words, the notification default); identity, reach and structure are the owner's
// (name, description, type, rules, category, the integrations, who can post, who
// can invite, and who is auto-joined at signup). Who-can-post / who-can-invite are
// owner-only: locking who may post or invite is a structural control over the
// space, not a moderation action (card 10264293210).
//
// Every write below goes through SpaceFieldRegistry, which decides per FIELD via
// can_write() — the same authority the REST route uses. Until this existed the two
// disagreed: SpaceService::update() enforced owner-only while the update_space_meta()
// calls on this very screen enforced nothing, so a moderator could not rename a space
// but COULD rewrite who was allowed to post in it. That was not a policy, it was an
// accident of which code path each field happened to take.
$bn_field_registry = \BuddyNext\Spaces\SpaceFieldRegistry::instance();
$bn_actor_id       = get_current_user_id();
// own-space (owner only), NOT manage-space (owner OR moderator): this value drives
// every disabled() call across the settings panels, so using manage-space rendered
// owner-only fields (name, rules, category, parent, auto-join, integrations) as
// EDITABLE for a moderator, who then filled them in and got a 403 on save. The
// panels' own "read-only for a moderator" comments were false (card 10264293210).
$bn_is_space_owner = buddynext_can( $bn_actor_id, 'buddynext-own-space', array( 'space_id' => $space_id ) );

// Services own every read/write below; the template holds no SQL. The settings
// parts read `$space` as SpaceService::get_object() shapes it, with the category
// name and slug resolved.
$bn_space_service = new \BuddyNext\Spaces\SpaceService();

$space = $bn_space_service->get_object( $space_id );

if ( ! $space ) {
	wp_die( esc_html__( 'Space not found.', 'buddynext' ), '', array( 'response' => 404 ) );
}

// Category options for the General panel's <select>: the same list every picker uses.
$categories = $bn_space_service->category_choices();

// ── Active settings tab ───────────────────────────────────────────────────────
// Read the raw value from the URL — validation against the (possibly
// Pro-extended) tab registry happens after `$builtin_tabs` is filtered, below.

$settings_tab = isset( $_GET['bn_stab'] ) ? sanitize_key( wp_unslash( $_GET['bn_stab'] ) ) : 'general'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

// ── Handle saved settings (POST) ─────────────────────────────────────────────

$save_notice = '';

// Specific failure text, when a handler has one worth showing (an ownership
// transfer refused by the primitive, say). Empty = show the generic message.
$bn_save_error_message = '';

// sanitize_key() lowercases, so uppercase the result before comparing against
// 'POST' — otherwise every POST handler below is skipped and saves are dropped.
$request_method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : '';
if ( 'POST' === $request_method && isset( $_POST['bn_space_settings_nonce'] ) ) {
	if ( ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['bn_space_settings_nonce'] ) ), 'bn_space_settings_' . $space_id ) ) {
		$save_notice = 'error';
	} else {
		$update_data = array();

		if ( isset( $_POST['space_name'] ) ) {
			$update_data['name'] = sanitize_text_field( wp_unslash( $_POST['space_name'] ) );
		}
		if ( isset( $_POST['space_description'] ) ) {
			$update_data['description'] = sanitize_textarea_field( wp_unslash( $_POST['space_description'] ) );
		}
		if ( isset( $_POST['space_rules'] ) ) {
			$update_data['rules'] = sanitize_textarea_field( wp_unslash( $_POST['space_rules'] ) );
		}
		if ( isset( $_POST['space_cover_image_url'] ) ) {
			$raw_cover                      = sanitize_text_field( wp_unslash( $_POST['space_cover_image_url'] ) );
			$update_data['cover_image_url'] = ( '' === trim( $raw_cover ) ) ? '' : esc_url_raw( $raw_cover );
		}
		if ( isset( $_POST['space_category_id'] ) ) {
			$update_data['category_id'] = absint( $_POST['space_category_id'] );
		}
		// Move under a new parent, or detach to the top level (0). SpaceService::update()
		// does the real work — depth, cycles, the per-parent cap and manage permission on
		// the TARGET — and it is owner-gated, so a moderator is rejected there. All of
		// that already existed and was reachable only over REST; this is the control.
		if ( isset( $_POST['space_parent_id'] ) ) {
			$update_data['parent_id'] = absint( $_POST['space_parent_id'] );
		}
		if ( isset( $_POST['space_type'] ) && \BuddyNext\Spaces\SpaceTypeRegistry::instance()->is_valid( sanitize_key( (string) wp_unslash( $_POST['space_type'] ) ) ) ) {
			$update_data['type'] = sanitize_key( wp_unslash( $_POST['space_type'] ) );
		}
		// general / privacy / integrations share this one nonce + form, but only
		// the active sub-tab's panel (and thus its fields) is in the POST. Writing
		// every checkbox unconditionally forced the OTHER tabs' options to 0 on
		// each save (a checkbox absent from the request reads as unchecked). Gate
		// each option to the sub-tab that actually owns and renders it.
		$bn_subtab = isset( $_POST['bn_settings_subtab'] ) ? sanitize_key( wp_unslash( $_POST['bn_settings_subtab'] ) ) : 'general';

		// The Integrations panel is OWNER-only, and deliberately so. It decides
		// whether the space has a discussion at all, whether its media tab exists,
		// and — via push_to_feed — whether the space's content reaches the public
		// feed. That last one is a privacy control: it is exactly what a private or
		// secret space relies on to keep its content in. None of that is moderation;
		// it is the shape and the reach of the space. A moderator gets no write here.
		//
		// The panel renders read-only for a moderator (see the integrations panel), so
		// this is the crafted-POST backstop, not the primary UX.
		// Did this request actually write anything? The Integrations panel posts none of
		// the general fields, so $update_data is ALWAYS empty on that sub-tab — and the
		// old blanket `else { success }` below therefore reported "Changes saved
		// successfully" for every Integrations save, including the ones that wrote
		// nothing at all. A form that reports success on failure is worse than one that
		// errors: the owner walks away believing a privacy control is set.
		$bn_wrote_something = false;
		$bn_articles_moving = false;

		if ( 'integrations' === $bn_subtab ) {
			if ( ! $bn_is_space_owner ) {
				// The panel renders read-only for a moderator, so reaching here means a
				// crafted POST or a stale form. Either way nothing is written — say so,
				// rather than congratulate them on a save that did not happen.
				$save_notice           = 'error';
				$bn_save_error_message = __( 'Only the space owner can change these integrations.', 'buddynext' );
			} else {
				$bn_integration_values = array(
					'push_to_feed' => isset( $_POST['push_to_feed'] ) ? '1' : '0',
				);

				// Only write the media toggle when its checkbox was actually rendered.
				// The control only renders while WPMediaVerse is active, so an
				// unconditional write silently zeroed the owner's setting whenever they
				// saved this tab with the plugin deactivated (e.g. mid-update) — and the
				// Media tab then stayed gone after reactivation, with nothing to explain
				// why. Same guard the Discussion block below already uses.
				// An integration switched off site-wide renders its switches disabled or
				// not at all, so its fields are not saved either: the owner's choice is
				// kept for when the site admin turns it back on.
				if ( \BuddyNext\Media\MediaClient::available() && buddynext_integration_enabled( 'media', 'nav' ) ) {
					$bn_integration_values['mvs_media_tab'] = isset( $_POST['mvs_media_tab'] ) ? '1' : '0';
					// Album creation is open to members unless the owner restricts
					// it. Stored as the value the permission code reads, not as a
					// bare flag, so the setting says what it means.
					$bn_integration_values['album_creators'] = isset( $_POST['album_creators_admins'] ) ? 'admins' : 'members';
				}

				// The Files (documents) toggle only exists when WPMediaVerse Pro's
				// document drive is present. Guard the write the same way as the
				// Media toggle above, so saving with Pro deactivated does not zero
				// the owner's choice.
				if ( \BuddyNext\Bridges\WPMediaVerseBridge::documents_available() && buddynext_integration_enabled( 'media', 'nav' ) ) {
					$bn_integration_values['mvs_documents_tab'] = isset( $_POST['mvs_documents_tab'] ) ? '1' : '0';
				}

				// Leaderboard (WB Gamification). Same guard: only written while the
				// row renders, so saving with the plugin off keeps the owner's choice.
				if ( \BuddyNext\Bridges\GamificationBridge::space_leaderboards_available() ) {
					$bn_integration_values['gamification_leaderboard_tab'] = isset( $_POST['gamification_leaderboard_tab'] ) ? '1' : '0';
				}

				// Articles tab (WB Member Blog). Only while the row is live: the field is
				// registered, the site-wide switch is on and the Space is open, so a disabled
				// row never zeroes the owner's choice.
				if ( null !== $bn_field_registry->get_field( \BuddyNext\Bridges\MemberBlogBridge::SPACE_FIELD )
					&& buddynext_integration_enabled( \BuddyNext\Bridges\MemberBlogBridge::INTEGRATION, 'nav', 'spaces' )
					&& \BuddyNext\Bridges\MemberBlogBridge::space_is_open( $space_id ) ) {
					$bn_articles_new = isset( $_POST['articles_tab'] ) ? '1' : '0';
					if ( ( false !== buddynext_get_space_field( $space_id, \BuddyNext\Bridges\MemberBlogBridge::SPACE_FIELD ) ) !== ( '1' === $bn_articles_new ) ) {
						$bn_articles_moving = true;
					}
					$bn_integration_values[ \BuddyNext\Bridges\MemberBlogBridge::SPACE_FIELD ] = $bn_articles_new;
				}

				// Events (Eventonomy). Only write when the field is registered — i.e.
				// the Eventonomy bridge (Pro) is active — so saving this tab with it
				// absent does not zero the owner's choice, the same guard the toggles
				// above use for their plugins.
				if ( null !== $bn_field_registry->get_field( 'events_tab' ) && buddynext_integration_enabled( 'eventonomy', 'nav' ) ) {
					$bn_integration_values['events_tab']     = isset( $_POST['events_tab'] ) ? '1' : '0';
					$bn_integration_values['event_creators'] = isset( $_POST['event_creators_admins'] ) ? 'admins' : 'members';
				}

				// Businesses (WB Listora). Only write when the field is registered — i.e.
				// the Listora space-showcase bridge (Pro) is active — so saving this tab
				// with it absent does not zero the owner's choice, the same guard the
				// toggles above use for their plugins.
				if ( null !== $bn_field_registry->get_field( 'listora_listings_tab' ) && buddynext_integration_enabled( 'listora', 'nav' ) ) {
					$bn_integration_values['listora_listings_tab'] = isset( $_POST['listora_listings_tab'] ) ? '1' : '0';
					$bn_integration_values['listing_creators']     = isset( $_POST['listing_creators_admins'] ) ? 'admins' : 'members';
				}

				// Meetings (ConnectPress). Only write when the field is registered — i.e.
				// the ConnectPress bridge (Pro) is active — the same guard as Events.
				if ( null !== $bn_field_registry->get_field( 'meetings_tab' ) && buddynext_integration_enabled( 'wpconnectpress', 'nav' ) ) {
					$bn_integration_values['meetings_tab'] = isset( $_POST['meetings_tab'] ) ? '1' : '0';
					// The two choices are the bridge's own select fields: keep a posted value only when it is one of their options.
					foreach ( array( 'meeting_style', 'meeting_schedulers' ) as $bn_meet_key ) {
						$bn_meet_field = $bn_field_registry->get_field( $bn_meet_key );
						$bn_meet_value = isset( $_POST[ $bn_meet_key ] ) ? sanitize_key( wp_unslash( $_POST[ $bn_meet_key ] ) ) : '';
						if ( null !== $bn_meet_field && array_key_exists( $bn_meet_value, (array) $bn_meet_field['options'] ) ) {
							$bn_integration_values[ $bn_meet_key ] = $bn_meet_value;
						}
					}
					$bn_integration_values['meetings_notify'] = isset( $_POST['meetings_notify'] ) ? '1' : '0';
				}

				// Report what the registry actually did. Discarding this result is how a
				// rejected write — can_write(), or a value a sanitiser refused — still
				// rendered "Saved". The permissions panel below already reads it; this
				// one threw it away.
				$bn_int_result = $bn_field_registry->save_for_space( $space_id, $bn_integration_values, $bn_actor_id );

				if ( empty( $bn_int_result['errors'] ) ) {
					$bn_wrote_something = true;
				} else {
					$save_notice           = 'error';
					$bn_save_error_message = (string) reset( $bn_int_result['errors'] );
				}

				// Discussion (powered by Jetonomy) is opt-in per Space and never
				// mandatory. Each Space owns exactly ONE dedicated discussion for its
				// lifetime: it is created (or linked) the first time the owner turns it
				// on, and after that the toggle only shows/hides it — the discussion and
				// its content are never discarded or duplicated.
				// - first enable : create a new dedicated discussion, OR (initial
				// setup only) link one the caller is allowed to.
				// - later on/off : just flip the enabled flag; same discussion.
				// Same rule as the REST /discussion routes: JetonomyBridge::can_manage_discussion().
				$bn_jt_bridge = new \BuddyNext\Bridges\JetonomyBridge();
				if ( 'error' !== $save_notice && $bn_jt_bridge->can_manage_discussion( $space_id, $bn_actor_id ) ) {
					$bn_disc_result = $bn_jt_bridge->apply_discussion_choice(
						$space_id,
						isset( $_POST['bn_discussion_enabled'] ),
						isset( $_POST['bn_discussion_link_id'] ) ? absint( wp_unslash( $_POST['bn_discussion_link_id'] ) ) : 0,
						$bn_actor_id
					);
					if ( is_wp_error( $bn_disc_result ) ) {
						$save_notice           = 'error';
						$bn_save_error_message = 'bn_discussion_not_created' === $bn_disc_result->get_error_code()
							? __( 'The discussion could not be created, so it was not enabled. Your other changes were saved.', 'buddynext' )
							: $bn_disc_result->get_error_message();
					}
				}
			}
		}

		// Brand colour rides the general panel but is a registered field (meta), so
		// it saves through the field registry — which sanitises the hex and enforces
		// its owner-only writable_by — not the column update below. The paired
		// checkbox lets the owner clear it back to the id-derived tone, since an
		// <input type="color"> cannot itself hold "no value".
		if ( 'error' !== $save_notice && isset( $_POST['space_brand_color'] ) ) {
			$bn_brand_hex = empty( $_POST['space_brand_color_enabled'] )
				? ''
				: (string) sanitize_hex_color( wp_unslash( (string) $_POST['space_brand_color'] ) );

			$bn_brand_result = $bn_field_registry->save_for_space(
				$space_id,
				array( 'brand_color' => $bn_brand_hex ),
				$bn_actor_id
			);
			if ( empty( $bn_brand_result['errors'] ) ) {
				$bn_wrote_something = true;
			} else {
				$save_notice           = 'error';
				$bn_save_error_message = (string) reset( $bn_brand_result['errors'] );
			}
		}

		// Location rides the general panel but is a registered field (meta, public, searchable), so it saves through
		// the registry, which trims it, enforces its owner-only writable_by and re-indexes the Space for search.
		if ( 'error' !== $save_notice && isset( $_POST['space_location'] ) ) {
			$bn_location_result = $bn_field_registry->save_for_space(
				$space_id,
				array( 'location' => sanitize_text_field( wp_unslash( (string) $_POST['space_location'] ) ) ),
				$bn_actor_id
			);
			if ( empty( $bn_location_result['errors'] ) ) {
				$bn_wrote_something = true;
			} else {
				$save_notice           = 'error';
				$bn_save_error_message = (string) reset( $bn_location_result['errors'] );
			}
		}

		// "Space opens on" rides the general panel but is a registered field, so it
		// saves through the registry, which sanitises the tab id, enforces its
		// owner-only writable_by and rejects a value outside the registered tab set.
		if ( 'error' !== $save_notice && isset( $_POST['space_default_tab'] ) ) {
			$bn_default_tab_result = $bn_field_registry->save_for_space(
				$space_id,
				array( 'default_tab' => sanitize_key( wp_unslash( (string) $_POST['space_default_tab'] ) ) ),
				$bn_actor_id
			);
			if ( empty( $bn_default_tab_result['errors'] ) ) {
				$bn_wrote_something = true;
			} else {
				$save_notice           = 'error';
				$bn_save_error_message = (string) reset( $bn_default_tab_result['errors'] );
			}
		}

		if ( 'error' !== $save_notice ) {
			if ( ! empty( $update_data ) ) {
				// Route through the service: validation, cache invalidation and the
				// buddynext_space_updated hook all run here (the raw $wpdb->update
				// path skipped every one of them).
				//
				// Report what ACTUALLY happened. This screen is reachable by a
				// moderator (cap `buddynext-spaces/manage-settings`), but update()
				// requires `buddynext-manage-space` (owner-only) — so a moderator was
				// rejected by the service and still shown "Saved", with their edit
				// silently discarded.
				$bn_update_result = $bn_space_service->update( $space_id, get_current_user_id(), $update_data );

				if ( is_wp_error( $bn_update_result ) ) {
					$save_notice           = 'error';
					$bn_save_error_message = $bn_update_result->get_error_message();
				} else {
					$save_notice = 'success';
				}
			} elseif ( $bn_wrote_something ) {
				$save_notice = 'success';
			}

			// Nothing posted and nothing written: stay silent rather than claim a save.
		}

		// Re-fetch fresh space data through the service (cache busted above).
		$space = $bn_space_service->get_object( $space_id );
	}
}

// ── Handle permissions settings POST ─────────────────────────────────────────

if ( 'POST' === $request_method && isset( $_POST['bn_space_permissions_nonce'] ) ) {
	if ( ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['bn_space_permissions_nonce'] ) ), 'bn_space_permissions_' . $space_id ) ) {
		$save_notice = 'error';
	} else {
		// Permission fields read from the panel for everyone who can reach this
		// screen. The registry enforces per-field writable_by on save — who_can_post
		// and who_can_invite are OWNER-only (structural), while join approval / the
		// notification default are moderator-writable — so a moderator's write to an
		// owner-only field is rejected there, not filtered out here. The registry also
		// sanitises each value against its registered type, so the hand-rolled
		// allow-lists that used to live here (and silently coerced a bad value to a
		// default) are gone.
		$bn_perm_values = array();

		// "Require approval to join" has a control ONLY on space types whose
		// join_method is 'direct' — the permissions panel renders the checkbox
		// solely under $bn_approval_is_live ('direct' === join_method). On a
		// request / invite / secret type the checkbox is not on the form, so reading
		// $_POST for it always yields '0'; adding it to the payload unconditionally
		// meant a save on such a space SILENTLY CLEARED the flag — and post the
		// who_can_* owner-gating fix this is the ONLY field in a moderator's payload,
		// so a moderator's save on a private space did nothing but zero it (card
		// 10264293210 RFT round 4). Include it only when its control was rendered,
		// mirroring the panel's own condition.
		$bn_join_method = \BuddyNext\Spaces\SpaceTypeRegistry::instance()->join_method( (string) ( $space->type ?? 'open' ) );
		if ( 'direct' === $bn_join_method ) {
			$bn_perm_values['require_join_approval'] = isset( $_POST['require_join_approval'] ) ? '1' : '0';
		}

		// who_can_post / who_can_invite are OWNER-only (CoreSpaceFields
		// writable_by => 'owner'): they set the space's baseline posting and invite
		// rights, not day-to-day moderation. Added to the payload ONLY for an owner
		// so a moderator's save omits them and no longer aborts atomically on a
		// field it cannot write. They used to be sent UNCONDITIONALLY, defaulting
		// even when the (now read-only) select submitted nothing, so every
		// moderator save on this panel failed entirely (card 10264293210).
		if ( $bn_is_space_owner ) {
			$bn_perm_values['who_can_post']   = isset( $_POST['who_can_post'] ) ? sanitize_key( wp_unslash( $_POST['who_can_post'] ) ) : 'members';
			$bn_perm_values['who_can_invite'] = isset( $_POST['who_can_invite'] ) ? sanitize_key( wp_unslash( $_POST['who_can_invite'] ) ) : 'mods';
		}

		// Auto-join is OWNER-only: it decides who is pulled into this space
		// automatically at signup, which is reach across the whole site's membership,
		// not moderation of the people already here. A moderator must not be able to
		// auto-enrol every new member of the site into the space they moderate.
		//
		// Added to the payload ONLY for an owner — so a moderator's save simply omits
		// these keys and leaves them untouched. The old code wrote them
		// unconditionally, so a moderator saving this panel silently ZEROED the
		// owner's auto-join settings; can_write() rejects a forged POST regardless.
		if ( $bn_is_space_owner ) {
			$bn_perm_values['auto_join_on_signup'] = isset( $_POST['auto_join_on_signup'] ) ? '1' : '0';

			// phpcs:disable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized by the field engine (member_type_multiselect), which also drops any slug that is not a live member type.
			$bn_perm_values['auto_join_member_types'] = isset( $_POST['auto_join_member_types'] )
				? (array) wp_unslash( $_POST['auto_join_member_types'] )
				: array();
			// phpcs:enable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		}

		$bn_perm_result = $bn_field_registry->save_for_space( $space_id, $bn_perm_values, $bn_actor_id );

		if ( empty( $bn_perm_result['errors'] ) ) {
			$save_notice = 'success';
		} else {
			$save_notice           = 'error';
			$bn_save_error_message = (string) reset( $bn_perm_result['errors'] );
		}
	}
}

// Ownership transfer is a REST action, not a form POST. The modal in
// templates/parts/space-settings-panel-danger.php has no <form> and no nonce field —
// its button calls actions.transferOwnership, which PUTs to the REST route (see
// assets/js/spaces/store.js). The form handler that used to live here read a
// `bn_space_transfer_nonce` that nothing on any surface emitted, so it could never
// run; its error branches were the only "transfer failed" UX in this file and never
// fired once. Removed rather than left as a second, unreachable door onto
// SpaceService::assign_owner().

// ── Handle moderation settings POST ─────────────────────────────────────────

if ( 'POST' === $request_method && isset( $_POST['bn_space_moderation_nonce'] ) ) {
	if ( ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['bn_space_moderation_nonce'] ) ), 'bn_space_moderation_' . $space_id ) ) {
		$save_notice = 'error';
	} else {
		// No post pre-approval: members post freely, moderation is reactive.
		// Banned words are moderator-writable — this is the moderator's core job.
		$bn_mod_result = $bn_field_registry->save_for_space(
			$space_id,
			array( 'banned_words' => isset( $_POST['banned_words'] ) ? sanitize_textarea_field( wp_unslash( $_POST['banned_words'] ) ) : '' ),
			$bn_actor_id
		);

		if ( empty( $bn_mod_result['errors'] ) ) {
			$save_notice = 'success';
		} else {
			$save_notice           = 'error';
			$bn_save_error_message = (string) reset( $bn_mod_result['errors'] );
		}
	}
}

// ── Handle notifications settings POST ───────────────────────────────────────

if ( 'POST' === $request_method && isset( $_POST['bn_space_notifications_nonce'] ) ) {
	if ( ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['bn_space_notifications_nonce'] ) ), 'bn_space_notifications_' . $space_id ) ) {
		$save_notice = 'error';
	} else {
		// The default notification pref is moderator-writable: it shapes how noisy the
		// space is for its members, which is the moderator's remit, and it takes
		// nothing away from anyone (each member can still override it for themselves).
		// The registry validates it against the field's registered options.
		$bn_notif_result = $bn_field_registry->save_for_space(
			$space_id,
			array(
				'default_notification_pref' => isset( $_POST['default_notification_pref'] )
					? sanitize_key( wp_unslash( $_POST['default_notification_pref'] ) )
					: 'all',
			),
			$bn_actor_id
		);

		if ( empty( $bn_notif_result['errors'] ) ) {
			$save_notice = 'success';
		} else {
			$save_notice           = 'error';
			$bn_save_error_message = (string) reset( $bn_notif_result['errors'] );
		}
	}
}

// Member-management actions (promote / demote / remove / ban / invite) now run
// through the buddynext/space-members Interactivity store against buddynext/v1
// (see templates/parts/space-settings-panel-members.php) — the same store the
// Members tab uses. The legacy server-side POST handler was removed; the panel
// is a REST client like the rest of the app layer.

$require_join_approval = (bool) buddynext_get_space_field( $space_id, 'require_join_approval' );
$push_to_feed          = (bool) buddynext_get_space_field( $space_id, 'push_to_feed' );
$mvs_media_tab         = (bool) buddynext_get_space_field( $space_id, 'mvs_media_tab' );
$mvs_documents_tab     = (bool) buddynext_get_space_field( $space_id, 'mvs_documents_tab' );
$bn_leaderboard_tab    = (bool) buddynext_get_space_field( $space_id, 'gamification_leaderboard_tab' );
$album_creators        = (string) buddynext_get_space_field( $space_id, 'album_creators' );
$articles_tab          = false !== buddynext_get_space_field( $space_id, \BuddyNext\Bridges\MemberBlogBridge::SPACE_FIELD );
$events_tab            = (bool) buddynext_get_space_field( $space_id, 'events_tab' );
$event_creators        = (string) buddynext_get_space_field( $space_id, 'event_creators' );
$listora_listings_tab  = (bool) buddynext_get_space_field( $space_id, 'listora_listings_tab' );
$listing_creators      = (string) buddynext_get_space_field( $space_id, 'listing_creators' );
$meetings_tab          = (bool) buddynext_get_space_field( $space_id, 'meetings_tab' );
$meeting_schedulers    = (string) buddynext_get_space_field( $space_id, 'meeting_schedulers' );
$meeting_style         = (string) buddynext_get_space_field( $space_id, 'meeting_style' );
$meetings_notify       = (bool) buddynext_get_space_field( $space_id, 'meetings_notify' );
$jetonomy_forum_id     = (int) buddynext_get_space_field( $space_id, 'jetonomy_forum_id' );

// Discussion (Jetonomy) status for the opt-in per-Space control. The link picker
// itself is a REST typeahead (buddynext/v1 discussion-search), role-scoped
// server-side, so nothing is prefetched here even on 1000+ discussion sites.
$bn_discussion_status = array(
	'linked'   => false,
	'forum_id' => 0,
	'name'     => '',
	'url'      => '',
);
if ( \BuddyNext\Bridges\JetonomyBridge::usable() ) {
	$bn_discussion_status = ( new \BuddyNext\Bridges\JetonomyBridge() )->space_discussion_status( $space_id );
}
$who_can_post   = (string) buddynext_get_space_field( $space_id, 'who_can_post' );
$who_can_invite = (string) buddynext_get_space_field( $space_id, 'who_can_invite' );

// Auto-join: a boolean master toggle + an optional member-type filter (comma-joined
// slugs read raw and split to an array of slugs the panel renders as checkboxes).
$auto_join_on_signup    = (bool) buddynext_get_space_field( $space_id, 'auto_join_on_signup' );
$auto_join_member_types = array_values(
	array_filter(
		array_map( 'trim', explode( ',', (string) get_space_meta( $space_id, 'auto_join_member_types', true ) ) )
	)
);

// Moderation options.
$mod_banned_words = (string) buddynext_get_space_field( $space_id, 'banned_words' );

// Notifications option.
$default_notification_pref = (string) buddynext_get_space_field( $space_id, 'default_notification_pref' );

// Members list — always fetched so the members tab renders without a
// conditional query. SpaceMemberService::get_members() returns the active
// roster (limit 200) as arrays; the members part reads each row as an object
// (`->user_id`, `->role`, `->display_name`, `->user_login`), so map to objects,
// using user_nicename as the @handle. Re-group owner → moderator → member in
// PHP to keep the previous visual order (the service orders by join date).
$bn_member_service = new \BuddyNext\Spaces\SpaceMemberService();
$bn_member_rows    = $bn_member_service->get_members( $space_id, get_current_user_id(), 200 );
$bn_role_rank      = array(
	'owner'     => 0,
	'moderator' => 1,
	'member'    => 2,
);
usort(
	$bn_member_rows,
	static function ( array $a, array $b ) use ( $bn_role_rank ): int {
		$ra = $bn_role_rank[ $a['role'] ?? 'member' ] ?? 3;
		$rb = $bn_role_rank[ $b['role'] ?? 'member' ] ?? 3;
		if ( $ra !== $rb ) {
			return $ra <=> $rb;
		}
		return strcasecmp( (string) ( $a['display_name'] ?? '' ), (string) ( $b['display_name'] ?? '' ) );
	}
);
\BuddyNext\Profile\AvatarService::prime( wp_list_pluck( $bn_member_rows, 'user_id' ) );
$space_members = array_map(
	static fn( array $m ): object => (object) array(
		'user_id'      => (int) ( $m['user_id'] ?? 0 ),
		'role'         => (string) ( $m['role'] ?? 'member' ),
		'display_name' => (string) ( $m['display_name'] ?? '' ),
		'user_login'   => \BuddyNext\Core\PageRouter::member_handle( (int) ( $m['user_id'] ?? 0 ) ),
	),
	$bn_member_rows
);

// Banned members — the counterpart to the Ban action. get_space_bans() returns
// raw bn_space_bans rows (user_id only), so enrich each with the display name +
// handle so the panel can render an Unban control (DELETE /spaces/{id}/bans/{id}).
$bn_ban_rows = $bn_member_service->get_space_bans( $space_id );
$space_bans  = array();
foreach ( (array) $bn_ban_rows as $bn_ban ) {
	$bn_ban_uid = (int) ( is_array( $bn_ban ) ? ( $bn_ban['user_id'] ?? 0 ) : 0 );
	if ( $bn_ban_uid <= 0 ) {
		continue;
	}
	$bn_ban_user = get_userdata( $bn_ban_uid );
	if ( ! $bn_ban_user ) {
		continue;
	}
	$space_bans[] = (object) array(
		'user_id'      => $bn_ban_uid,
		'display_name' => (string) $bn_ban_user->display_name,
		'user_login'   => \BuddyNext\Core\PageRouter::member_handle( $bn_ban_uid ),
		'reason'       => (string) ( is_array( $bn_ban ) ? ( $bn_ban['reason'] ?? '' ) : '' ),
	);
}

$space_url     = buddynext_space_url( $space->slug ?? '' );
$settings_base = buddynext_space_settings_url( $space->slug ?? '' );

// Privacy badge tone for the hero. Labels resolve via SpaceService::type_label()
// so the wording stays in lockstep with the directory + space home + Pro tabs.
$privacy_tone  = \BuddyNext\Spaces\SpaceTypeRegistry::instance()->tone( (string) ( $space->type ?? 'open' ) );
$privacy_label = \BuddyNext\Spaces\SpaceService::type_label( (string) ( $space->type ?? 'open' ) );

// ── Tab registry ─────────────────────────────────────────────────────────────
// Built-in tabs. Row shape `{ slug, label, icon, cap, panel }` is the seam
// Pro extends via the `buddynext_part_space_settings_tabs_args` filter.
$builtin_tabs = array(
	array(
		'slug'  => 'general',
		'label' => __( 'General', 'buddynext' ),
		'icon'  => 'info',
	),
	array(
		'slug'  => 'privacy',
		'label' => __( 'Privacy', 'buddynext' ),
		'icon'  => 'eye',
	),
	array(
		'slug'  => 'permissions',
		'label' => __( 'Permissions', 'buddynext' ),
		'icon'  => 'lock',
	),
	array(
		'slug'  => 'members',
		'label' => __( 'Members', 'buddynext' ),
		'icon'  => 'users',
	),
	array(
		'slug'  => 'moderation',
		'label' => __( 'Moderation', 'buddynext' ),
		'icon'  => 'shield',
	),
	array(
		'slug'  => 'integrations',
		'label' => __( 'Integrations', 'buddynext' ),
		'icon'  => 'link',
	),
	array(
		'slug'  => 'notifications',
		'label' => __( 'Notifications', 'buddynext' ),
		'icon'  => 'mail',
	),
	array(
		'slug'  => 'danger',
		'label' => __( 'Danger zone', 'buddynext' ),
		'icon'  => 'alert-triangle',
	),
);

// Custom-fields tab — shown only when a plugin has registered non-core per-space
// fields, so the typical owner (none registered) never sees an empty tab. Slotted
// in before the Danger zone, which stays last.
if ( ! empty( \BuddyNext\Spaces\SpaceFieldRegistry::instance()->get_custom_fields() ) ) {
	array_splice(
		$builtin_tabs,
		count( $builtin_tabs ) - 1,
		0,
		array(
			array(
				'slug'  => 'fields',
				'label' => __( 'Custom fields', 'buddynext' ),
				'icon'  => 'list',
			),
		)
	);
}

// Invite-link tab — shown only to actors who can invite (owner/mod per the
// who_can_invite setting, or a site admin), slotted right after Members. The
// panel itself re-checks can_invite() at the service layer, so this only decides
// whether the tab is offered.
$bn_can_invite = ( new \BuddyNext\Spaces\SpaceMemberService() )->can_invite( $space_id, $bn_actor_id );
if ( $bn_can_invite ) {
	$bn_members_pos = array_search( 'members', array_column( $builtin_tabs, 'slug' ), true );
	$bn_invite_at   = false === $bn_members_pos ? count( $builtin_tabs ) - 1 : $bn_members_pos + 1;
	array_splice(
		$builtin_tabs,
		$bn_invite_at,
		0,
		array(
			array(
				'slug'  => 'invite',
				'label' => __( 'Invite link', 'buddynext' ),
				'icon'  => 'link',
			),
		)
	);
}

// Linked-to tab — shown only while the space is linked to something (a course, a
// group, a store), so the typical owner never sees an empty tab. Before Danger zone.
$bn_space_links = \BuddyNext\Spaces\SpaceLinksController::describe( $space_id );
if ( $bn_space_links ) {
	array_splice(
		$builtin_tabs,
		count( $builtin_tabs ) - 1,
		0,
		array(
			array(
				'slug'  => 'links',
				'label' => __( 'Linked to', 'buddynext' ),
				'icon'  => 'link',
			),
		)
	);
}

// Apply the canonical tab-registry filter once at composer level so Pro and
// bridge-registered tabs (e.g. P6.2 Brand tab) are recognized as valid
// `bn_stab` values before the active-tab validator runs. The part fires the
// same filter again on render — registrants must be idempotent (guard on
// "slug already present" before appending).
$bn_registry = (array) apply_filters(
	'buddynext_part_space_settings_tabs_args',
	array(
		'space_id'   => $space_id,
		'active_tab' => $settings_tab,
		'tabs'       => $builtin_tabs,
	)
);
if ( isset( $bn_registry['tabs'] ) && is_array( $bn_registry['tabs'] ) ) {
	$builtin_tabs = $bn_registry['tabs'];
}

// Re-validate the active tab against the (possibly extended) tab list.
$allowed_tabs = array_column( $builtin_tabs, 'slug' );
if ( ! in_array( $settings_tab, $allowed_tabs, true ) ) {
	$settings_tab = 'general';
}

// Resolve the active tab row (used by the dispatch below for Pro slugs).
$active_tab_row = null;
foreach ( $builtin_tabs as $bn_t ) {
	if ( $bn_t['slug'] === $settings_tab ) {
		$active_tab_row = $bn_t;
		break;
	}
}
?>
<div
	class="bn-space-settings"
	data-wp-interactive="buddynext/spaces"
	data-space-id="<?php echo esc_attr( (string) $space_id ); ?>"
	data-wp-context='
	<?php
	// The savebar and the danger modals are driven by GLOBAL store state
	// (savebarPhase, modalTransferOpen, modalArchiveOpen — see assets/js/spaces/store.js),
	// not by context. This context used to also ship `savebarState`, `modalTransfer`,
	// `modalDelete`, `modalArchive` and `restUrl`; the store reads none of them, and
	// `modalDelete` never had a counterpart at all. They were emitted on every render and
	// consumed by nothing, while the comments here described bindings that did not exist —
	// which is worse than no comment, because the next person trusts them.
	echo esc_attr(
		wp_json_encode(
			array(
				'restNonce' => wp_create_nonce( 'wp_rest' ),
			)
		)
	);
	?>
	'
>

	<!-- Space header (mirrors space-home hero shape) -->
	<?php
	// Reflect the cover's stored focal framing (pan + zoom) on this header preview
	// so it matches the public hero, the same object-position + transform:scale the
	// hero and the reposition modal use.
	$bn_settings_cover_style = '';
	if ( ! empty( $space->cover_image_url ) ) {
		$bn_settings_focal       = \BuddyNext\Spaces\SpaceService::cover_focal( (int) ( $space->id ?? 0 ) );
		$bn_settings_cover_style = sprintf(
			'object-fit:cover;object-position:%s%% %s%%;transform:scale(%s);transform-origin:center;',
			esc_attr( (string) $bn_settings_focal['x'] ),
			esc_attr( (string) $bn_settings_focal['y'] ),
			esc_attr( (string) $bn_settings_focal['zoom'] )
		);
	}
	?>
	<div class="bn-sh-header">
		<div class="bn-sh-cover">
			<?php if ( ! empty( $space->cover_image_url ) ) : ?>
				<img
					src="<?php echo esc_url( $space->cover_image_url ); ?>"
					alt="<?php echo esc_attr( $space->name ?? '' ); ?>"
					loading="lazy"
					style="<?php echo esc_attr( $bn_settings_cover_style ); ?>"
				>
			<?php endif; ?>
		</div>

		<div class="bn-sh-inner">
			<div class="bn-sh-avatar" aria-hidden="true">
				<?php if ( ! empty( $space->avatar_url ) ) : ?>
					<img src="<?php echo esc_url( $space->avatar_url ); ?>" alt="">
				<?php else : ?>
					<?php echo bn_space_category_icon( $space->category_slug ?? '' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- IconService::space_category_icon() returns wp_kses()-sanitized SVG. Re-running wp_kses() with the narrower allowed_tags() here would strip a stored icon's <g> wrapper. ?>
				<?php endif; ?>
			</div>

			<div class="bn-sh-info">
				<h1 class="bn-sh-name">
					<?php echo esc_html( $space->name ?? '' ); ?>
					<span class="bn-badge" data-tone="<?php echo esc_attr( $privacy_tone ); ?>"><?php echo esc_html( $privacy_label ); ?></span>
				</h1>
				<div class="bn-sh-meta">
					<span><?php buddynext_icon( 'settings' ); ?> <?php esc_html_e( 'Space settings', 'buddynext' ); ?></span>
					<?php if ( ! empty( $space->category_name ) ) : ?>
						<span><?php buddynext_icon( 'hash' ); ?> <?php echo esc_html( $space->category_name ); ?></span>
					<?php endif; ?>
				</div>
			</div>

			<div class="bn-sh-actions">
				<a
					href="<?php echo esc_url( $space_url ); ?>"
					class="bn-btn"
					data-variant="secondary"
					data-size="sm"
				><?php buddynext_icon( 'chevron-left' ); ?> <?php esc_html_e( 'Back to space', 'buddynext' ); ?></a>
			</div>
		</div>

		<?php
		buddynext_get_template(
			'parts/space-settings-tabs.php',
			array(
				'space_id'   => $space_id,
				'active_tab' => $settings_tab,
				'tabs'       => $builtin_tabs,
				'base_url'   => $settings_base,
			)
		);
		?>
	</div>

	<!-- Content shell -->
	<div class="bn-space-settings__shell">

		<?php if ( 'success' === $save_notice ) : ?>
			<div class="bn-card bn-space-settings__notice" data-tone="success" role="status">
				<span class="bn-space-settings__notice-icon" aria-hidden="true"><?php buddynext_icon( 'check-circle' ); ?></span>
				<?php echo esc_html( ! empty( $bn_articles_moving ) ? __( 'Saved. Moving articles in the background.', 'buddynext' ) : __( 'Changes saved successfully.', 'buddynext' ) ); ?>
			</div>
		<?php elseif ( 'error' === $save_notice ) : ?>
			<div class="bn-card bn-space-settings__notice" data-tone="danger" role="alert">
				<span class="bn-space-settings__notice-icon" aria-hidden="true"><?php buddynext_icon( 'alert-triangle' ); ?></span>
				<?php
				if ( '' !== $bn_save_error_message ) {
					echo esc_html( $bn_save_error_message );
				} else {
					esc_html_e( 'Could not save your changes. Please check the form and try again.', 'buddynext' );
				}
				?>
			</div>
		<?php endif; ?>

		<?php
		// ── Panel dispatch ──────────────────────────────────────────────────
		// Built-in slug → [ part-name, args-array ]. general/privacy/integrations
		// share the outer `bn_space_settings_nonce` form (added by the wrapper
		// branch below). Other built-ins own their own form or have none.
		$bn_panels = array(
			'general'       => array(
				'parts/space-settings-panel-general.php',
				array(
					'space'            => $space,
					// A moderator can open this panel but cannot save it — the identity
					// fields are owner-only at the service layer. Without this flag the
					// panel rendered them fully editable, so a moderator could retype the
					// space name, hit Save, and collect "You do not have permission to
					// update this space." The Integrations panel already took this flag
					// and disabled its controls; General simply never got it.
					'is_space_owner'   => $bn_is_space_owner,
					'settings_general' => array(
						'categories'       => $categories,
						// The parent picker. eligible_parents() mirrors the service's own
						// validation, so the control can never offer a move that the save
						// would reject. Empty is meaningful — the panel explains why
						// (children of its own, or no other root the actor manages).
						'eligible_parents' => $bn_space_service->eligible_parents( $space_id, $bn_actor_id ),
						'has_subspaces'    => $bn_space_service->count_subspaces( $space_id ) > 0,
						'sub_spaces_on'    => '0' !== (string) get_option( 'buddynext_space_allow_sub', '1' ),
						// The CURRENT parent, passed separately and always — it is not
						// necessarily an "eligible parent". A space can sit under a parent
						// the actor does not manage (someone else's root), and that parent
						// is correctly absent from the move candidates. Without this the
						// select would not contain the current value, would fall back to
						// the first option ("Top level"), and an owner who saved the General
						// tab for an unrelated reason would SILENTLY DETACH their space.
						'current_parent'   => $bn_space_service->parent_summary( (int) ( $space->parent_id ?? 0 ), $bn_actor_id ),
					),
				),
			),
			'privacy'       => array(
				'parts/space-settings-panel-privacy.php',
				array(
					'space'            => $space,
					'privacy_settings' => array(),
				),
			),
			'integrations'  => array(
				'parts/space-settings-panel-integrations.php',
				array(
					'space'                 => $space,
					'integrations_settings' => array(
						'jetonomy_forum_id' => $jetonomy_forum_id,
						'push_to_feed'      => $push_to_feed,
						'discussion_status' => $bn_discussion_status,
					),
					'mvs_media_tab'         => $mvs_media_tab,
					'mvs_documents_tab'     => $mvs_documents_tab,
					'leaderboard_tab'       => $bn_leaderboard_tab,
					'album_creators'        => $album_creators,
					'articles_tab'          => $articles_tab,
					'events_tab'            => $events_tab,
					'event_creators'        => $event_creators,
					'listora_listings_tab'  => $listora_listings_tab,
					'listing_creators'      => $listing_creators,
					'meetings_tab'          => $meetings_tab,
					'meeting_schedulers'    => $meeting_schedulers,
					'meeting_style'         => $meeting_style,
					'meetings_notify'       => $meetings_notify,
					// Owner-only panel. Passed so it can render read-only for a
					// moderator rather than show controls that would not save — a
					// control that silently does nothing is worse than no control.
					'is_space_owner'        => $bn_is_space_owner,
				),
			),
			'permissions'   => array(
				'parts/space-settings-panel-permissions.php',
				array(
					'space'                => $space,
					'permissions_settings' => array(
						'space_id'               => $space_id,
						'space_url'              => $space_url,
						'who_can_post'           => $who_can_post,
						'who_can_invite'         => $who_can_invite,
						'require_join_approval'  => $require_join_approval,
						'auto_join_on_signup'    => $auto_join_on_signup,
						'auto_join_member_types' => $auto_join_member_types,
					),
					// On this panel, join approval is moderator-writable, while
					// who_can_post / who_can_invite and the auto-join controls are
					// owner-only (structural). The auto-join controls are hidden for a
					// moderator instead of being shown and then rejected.
					'is_space_owner'       => $bn_is_space_owner,
				),
			),
			'moderation'    => array(
				'parts/space-settings-panel-moderation.php',
				array(
					'space'               => $space,
					'moderation_settings' => array(
						'space_id'     => $space_id,
						'space_url'    => $space_url,
						'banned_words' => $mod_banned_words,
					),
				),
			),
			'notifications' => array(
				'parts/space-settings-panel-notifications.php',
				array(
					'space'                 => $space,
					'notification_settings' => array(
						'space_id'                  => $space_id,
						'space_url'                 => $space_url,
						'default_notification_pref' => $default_notification_pref,
					),
				),
			),
			'members'       => array(
				'parts/space-settings-panel-members.php',
				array(
					'space'        => $space,
					'members_data' => array(
						'space_id' => $space_id,
						'members'  => $space_members,
						'bans'     => $space_bans,
					),
				),
			),
			'invite'        => array(
				'parts/space-settings-panel-invite.php',
				array(
					'space'           => $space,
					'invite_settings' => array(
						'space_id'    => $space_id,
						// SSR the current link so the panel renders its real state with
						// no loading flash; create/reset reload the tab to re-render.
						'invite_link' => ( new \BuddyNext\Spaces\SpaceInviteLinkService() )->get( $space_id ),
					),
				),
			),
			'links'         => array(
				'parts/space-settings-panel-links.php',
				array(
					'space'          => $space,
					'links_settings' => array(
						'space_id' => $space_id,
						'links'    => $bn_space_links,
					),
				),
			),
			'fields'        => array(
				'parts/space-settings-panel-fields.php',
				array(
					'space'           => $space,
					'fields_settings' => array( 'space_id' => $space_id ),
				),
			),
		);

		// Danger: build eligible-new-owner list lazily, then register the row.
		if ( 'danger' === $settings_tab ) {
			// transfer_candidates() returns every active member except the owner,
			// joined to wp_users. Map to objects for the danger part's <select>.
			$bn_xfer_candidates  = array_map(
				static fn( array $c ): object => (object) array(
					'user_id'      => (int) ( $c['user_id'] ?? 0 ),
					'display_name' => (string) ( $c['display_name'] ?? '' ),
				),
				$bn_member_service->transfer_candidates( $space_id, (int) $space->owner_id )
			);
			$bn_panels['danger'] = array(
				'parts/space-settings-panel-danger.php',
				array(
					'space'       => $space,
					'permissions' => array(
						'space_id'        => $space_id,
						'owner_id'        => (int) $space->owner_id,
						'space_name'      => (string) ( $space->name ?? '' ),
						'xfer_candidates' => $bn_xfer_candidates,
					),
				),
			);
		}

		// general / privacy / integrations share the outer general-settings form.
		$bn_wrap_form = in_array( $settings_tab, array( 'general', 'privacy', 'integrations' ), true );
		// Integrations is owner-only and renders read-only for a moderator: nothing
		// in it can be saved, so the shared save bar must not offer Save.
		$bn_form_readonly = 'integrations' === $settings_tab && ! $bn_is_space_owner;
		if ( $bn_wrap_form ) :
			?>
			<form method="post" action="" enctype="multipart/form-data" class="bn-space-settings__form"<?php echo $bn_form_readonly ? ' data-bn-readonly' : ''; ?> data-bn-settings-general-form data-space-id="<?php echo esc_attr( (string) $space_id ); ?>" data-rest-nonce="<?php echo esc_attr( wp_create_nonce( 'wp_rest' ) ); ?>" data-wp-on--input="actions.savebarMarkDirty" data-wp-on--change="actions.savebarMarkDirty">
				<?php wp_nonce_field( 'bn_space_settings_' . $space_id, 'bn_space_settings_nonce' ); ?>
				<input type="hidden" name="bn_settings_subtab" value="<?php echo esc_attr( $settings_tab ); ?>" />
				<?php
		endif;

		if ( isset( $bn_panels[ $settings_tab ] ) ) {
			buddynext_get_template( $bn_panels[ $settings_tab ][0], $bn_panels[ $settings_tab ][1] );
		} else {
			// Pro-registered slug: prefer the row's `panel` callable/part, else
			// fall back to the General panel.
			$bn_panel      = is_array( $active_tab_row ) && isset( $active_tab_row['panel'] ) ? $active_tab_row['panel'] : '';
			$bn_panel_args = array(
				'space'    => $space,
				'space_id' => $space_id,
			);
			if ( is_callable( $bn_panel ) ) {
				call_user_func( $bn_panel, $settings_tab, $bn_panel_args );
			} elseif ( is_string( $bn_panel ) && '' !== $bn_panel ) {
				buddynext_get_template( $bn_panel, $bn_panel_args );
			} else {
				buddynext_get_template( $bn_panels['general'][0], $bn_panels['general'][1] );
			}
		}

		if ( $bn_wrap_form ) :
			?>
				<?php // Save is handled by the shared sticky save bar below. ?>
			</form>
			<?php
		endif;
		?>

	</div>

	<!-- Sticky save bar — matches Profile edit + Notification prefs pattern.
		REACTIVE: visibility is driven by the store's global `savebarPhase`
		(idle | dirty | saving | saved) via data-wp-bind--hidden + state getters; no
		imperative .hidden/dataset paint loop. assets/js/spaces/store.js owns the
		dirty-tracking (delegated input/change) + rollback + form submit and mutates
		`savebarPhase`; the markup never sets .hidden itself. Note `saved` is set only
		after the server rendered a success notice — it is never asserted optimistically. -->
	<div
		class="bn-space-settings__savebar"
		role="region"
		aria-label="<?php esc_attr_e( 'Save changes', 'buddynext' ); ?>"
		data-bn-space-settings-savebar
		data-wp-bind--hidden="!state.savebarHasForm"
		hidden
	>
		<div class="bn-space-settings__savebar-inner">
			<div
				class="bn-space-settings__savebar-status bn-space-settings__savebar-status--dirty"
				data-bn-savebar-state="dirty"
				data-wp-bind--hidden="state.savebarDirtyHidden"
			>
				<span class="bn-space-settings__savebar-dot" aria-hidden="true"></span>
				<span><?php esc_html_e( 'Unsaved changes', 'buddynext' ); ?></span>
			</div>
			<div
				class="bn-space-settings__savebar-status bn-space-settings__savebar-status--saving"
				data-bn-savebar-state="saving"
				data-wp-bind--hidden="!state.savebarSaving"
				hidden
			>
				<span class="bn-space-settings__savebar-spinner" aria-hidden="true"></span>
				<span><?php esc_html_e( 'Saving…', 'buddynext' ); ?></span>
			</div>
			<div
				class="bn-space-settings__savebar-status bn-space-settings__savebar-status--saved"
				data-bn-savebar-state="saved"
				data-wp-bind--hidden="!state.savebarSaved"
				hidden
			>
				<?php buddynext_icon( 'check' ); ?>
				<span><?php esc_html_e( 'All changes saved', 'buddynext' ); ?></span>
			</div>
			<div class="bn-space-settings__savebar-actions">
				<button
					type="button"
					class="bn-btn"
					data-variant="ghost"
					data-size="md"
					data-bn-savebar-cancel
					data-wp-bind--hidden="state.savebarDirtyHidden"
					data-wp-on--click="actions.savebarCancel"
				><?php esc_html_e( 'Cancel', 'buddynext' ); ?></button>
				<button
					type="button"
					class="bn-btn"
					data-variant="primary"
					data-size="md"
					data-bn-savebar-submit
					data-wp-on--click="actions.savebarSubmit"
				><?php esc_html_e( 'Save changes', 'buddynext' ); ?></button>
			</div>
		</div>
	</div>
</div>
