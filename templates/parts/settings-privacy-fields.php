<?php
/**
 * BuddyNext template part: settings-privacy-fields.
 *
 * The Privacy section's audience/gate selects and preference toggles —
 * relocated verbatim from the profile editor (templates/profile/edit.php).
 * Self-contained: it resolves the current user and computes every privacy
 * preference variable its markup references, then renders the audience-select
 * and toggle rows through parts/profile-edit-privacy-row.php inside a
 * parts/profile-edit-section.php card.
 *
 * Audience SELECTS save on form submit (data-wp-on--change marks the form
 * dirty); the boolean TOGGLES save immediately via actions.togglePref. Must
 * therefore be rendered inside a buddynext/profile interactive form.
 *
 * Overridable: copy to {theme}/buddynext/parts/settings-privacy-fields.php.
 *
 * @package BuddyNext
 */

defined( 'ABSPATH' ) || exit;

if ( ! is_user_logged_in() ) {
	return;
}

$user_id = get_current_user_id();

// Privacy prefs (audience selects + booleans stored in user meta).
// Who may notify the member with a mention. 'everyone' and 'members' behave the
// same (only a logged-in member can post or comment), so one choice is offered
// for both: "Everyone" and "Members only" side by side looked like two settings
// and were one. A saved 'members' is shown as that same choice.
$privacy_audiences = array(
	'everyone'    => __( 'Members', 'buddynext' ),
	'connections' => __( 'My connections', 'buddynext' ),
	'nobody'      => __( 'Nobody', 'buddynext' ),
);

// Profile-view / follow / connect gates use their own vocabularies (enforced
// by PrivacyService::can_view_profile / can_follow / can_connect). Kept as
// distinct option sets so each select offers only the values its gate honours.
// "Who can see my profile" is the only gate a logged-out visitor can reach
// (the follow / connect / DM / mention gates below only ever apply to a
// signed-in member acting on you), so this is where "Everyone" has to say
// whether it includes the open internet - the one question the card flagged as
// the only one that matters here.
$privacy_visibility_options = array(
	'public'      => __( 'Everyone, including logged-out visitors', 'buddynext' ),
	'followers'   => __( 'My followers', 'buddynext' ),
	'connections' => __( 'My connections', 'buddynext' ),
	'private'     => __( 'Only me', 'buddynext' ),
);
$privacy_follow_options     = array(
	'everyone' => __( 'Everyone', 'buddynext' ),
	'nobody'   => __( 'Nobody', 'buddynext' ),
);
$privacy_connect_options    = array(
	'everyone'  => __( 'Everyone', 'buddynext' ),
	'followers' => __( 'My followers', 'buddynext' ),
	'nobody'    => __( 'Nobody', 'buddynext' ),
);

// NOTE: there is deliberately no "Who can see my email" control here.
//
// It used to exist, and it was a lie. bn_privacy_see_email was rendered, validated and
// SAVED — and then consulted by nothing. Worse, it governed an exposure that does not
// exist: BuddyNext never shows a member's email address to another member. The only place
// user_email appears is the member's own GDPR data export, which is self-only.
//
// So a member who set it to "only my connections" believed their address was visible to
// their connections. It is visible to nobody. The control did not protect them; it just
// told them a story about a risk they did not have. A lever that reads but does not enforce
// is worse than no lever, because it buys false confidence.
//
// If a future feature ever surfaces member emails, the control comes back WITH its gate —
// see the Basecamp card. Not before.
// "Who can message me" is WPMediaVerse's setting (card 10344455521): its choices
// (the site's level or stricter), its labels and the member's effective value.
// Shown only while messaging is on.
// Both methods arrive together in WPMediaVerse 2.6.0; check both so a build that
// has only one never fatals, it just hides the row.
$bn_dm_service = '\\WPMediaVerse\\Services\\ProfileService';
$bn_dm_options = ( \BuddyNext\Messages\MessagesData::entry_enabled() && is_callable( array( $bn_dm_service, 'dm_access_options' ) ) && is_callable( array( $bn_dm_service, 'effective_dm_access' ) ) )
	? (array) call_user_func( array( $bn_dm_service, 'dm_access_options' ) )
	: array();
$bn_dm_value   = $bn_dm_options ? (string) call_user_func( array( $bn_dm_service, 'effective_dm_access' ), (int) $user_id ) : '';
// One plain sentence per choice, owned by WPMediaVerse (who still reaches
// Message requests differs per choice). Older WPMediaVerse has none.
$bn_dm_hints = $bn_dm_options && is_callable( array( $bn_dm_service, 'dm_access_hints' ) )
	? (array) call_user_func( array( $bn_dm_service, 'dm_access_hints' ) )
	: array();
// Stored values with their defaults, from the same PrivacyService read that
// GET /me/profile returns (and that enforcement reads back).
$bn_privacy                 = buddynext_service( 'privacy' )->member_settings( (int) $user_id );
$privacy_mention            = 'members' === (string) $bn_privacy['bn_privacy_mention'] ? 'everyone' : (string) $bn_privacy['bn_privacy_mention'];
$privacy_show_in_directory  = (bool) $bn_privacy['bn_privacy_show_in_directory'];
$privacy_search_indexable   = (bool) $bn_privacy['bn_privacy_search_indexable'];
$privacy_account_private    = (bool) $bn_privacy['bn_account_private'];
$privacy_profile_visibility = (string) $bn_privacy['bn_privacy_profile_visibility'];
$privacy_who_can_follow     = (string) $bn_privacy['bn_privacy_who_can_follow'];
$privacy_who_can_connect    = (string) $bn_privacy['bn_privacy_who_can_connect'];

/**
 * Render a notif/privacy toggle or audience-select row, returning HTML.
 *
 * @param string $part Template part name (without .php).
 * @param array  $vars Args for the part.
 * @return string Rendered HTML.
 */
$bn_capture = static function ( string $part, array $vars ): string {
	ob_start();
	buddynext_get_template( 'parts/' . $part . '.php', $vars );
	return (string) ob_get_clean();
};

// Privacy section — audience + gate selects, then toggles. Each
// select row carries its own option set (index 6); toggle rows pass an empty
// set (the partial reads that as the toggle variant) and an optional disabled
// flag (index 7).
$privacy_rows = array(
	array( 'select', 'bn_privacy_profile_visibility', __( 'Who can see my profile', 'buddynext' ), $privacy_profile_visibility, 'bn-ep-privacy-visibility', __( 'Controls who can open your profile page. Your name and photo can still appear in the Members directory, in search and on posts you share. Use Private account to limit your posts.', 'buddynext' ), $privacy_visibility_options ),
	array( 'select', 'bn_privacy_who_can_follow', __( 'Who can follow me', 'buddynext' ), $privacy_who_can_follow, 'bn-ep-privacy-follow', '', $privacy_follow_options ),
	array( 'select', 'bn_privacy_who_can_connect', __( 'Who can send me connection requests', 'buddynext' ), $privacy_who_can_connect, 'bn-ep-privacy-connect', '', $privacy_connect_options ),
	array( 'select', 'bn_privacy_mention', __( 'Who can notify me with an @mention', 'buddynext' ), $privacy_mention, 'bn-ep-privacy-mention', __( 'Choose whose @mentions in posts and comments send you a notification. Anyone can still type your name, and it still links to your profile.', 'buddynext' ), $privacy_audiences ),
	array( 'toggle', 'bn_account_private', __( 'Private account', 'buddynext' ), $privacy_account_private, 'bn-ep-privacy-private-lbl', __( 'Only approved followers see your posts. New follows arrive as requests you can accept or decline.', 'buddynext' ), array() ),
	array( 'toggle', 'bn_privacy_show_online', __( "Show when I'm online", 'buddynext' ), (bool) $bn_privacy['bn_privacy_show_online'], 'bn-ep-privacy-online-lbl', __( 'Off hides your green dot and online status everywhere in the community, and when you read a direct message. While it is off you do not see either for anyone else.', 'buddynext' ), array() ),
	array( 'toggle', 'bn_privacy_show_in_directory', __( 'Show me in the member directory', 'buddynext' ), $privacy_show_in_directory, 'bn-ep-privacy-dir-lbl', __( 'Turn off to keep your profile out of the Members directory.', 'buddynext' ), array() ),
	array( 'toggle', 'bn_privacy_search_indexable', __( 'Show my profile to search engines', 'buddynext' ), $privacy_search_indexable, 'bn-ep-privacy-search-lbl', __( 'When off, search engines are asked not to list your profile.', 'buddynext' ), array() ),
);

if ( $bn_dm_options ) {
	array_splice( $privacy_rows, 3, 0, array( array( 'select', 'dm_access', __( 'Who can message me', 'buddynext' ), $bn_dm_value, 'bn-ep-privacy-dm', (string) ( $bn_dm_hints[ $bn_dm_value ] ?? '' ), $bn_dm_options, false, $bn_dm_hints ) ) );
}

/**
 * Filters the Privacy rows, so an add-on adds a row only while the thing it
 * controls is running.
 *
 * Each row: array( type 'select'|'toggle', key, label, value, input or label id,
 * description, options (empty for a toggle), disabled, option hints ). The key
 * must be one the privacy REST endpoint saves.
 *
 * @since 1.3.4
 *
 * @param array<int, array<int, mixed>> $privacy_rows Rows in display order.
 * @param int                           $user_id      Member editing their settings.
 * @param array<string, mixed>          $bn_privacy   The member's current privacy values.
 */
$privacy_rows = (array) apply_filters( 'buddynext_privacy_rows', $privacy_rows, $user_id, $bn_privacy );
$privacy_html = '';
foreach ( $privacy_rows as $r ) {
	$is_select     = 'select' === $r[0];
	$privacy_html .= $bn_capture(
		'profile-edit-privacy-row',
		array(
			'key'          => $r[1],
			'label'        => $r[2],
			'value'        => $r[3],
			'options'      => $is_select ? (array) $r[6] : array(),
			'input_id'     => $is_select ? $r[4] : '',
			'label_id'     => $is_select ? '' : $r[4],
			'description'  => $r[5],
			'disabled'     => ! empty( $r[7] ),
			'option_hints' => (array) ( $r[8] ?? array() ),
		)
	);
}
buddynext_get_template(
	'parts/profile-edit-section.php',
	array(
		'title'        => __( 'Privacy', 'buddynext' ),
		'subtitle'     => __( 'Control who sees what across the community. Each change saves as soon as you make it.', 'buddynext' ),
		'title_id'     => 'bn-ep-privacy-title',
		'body_classes' => array( 'bn-ep-privacy-body' ),
		'body_html'    => $privacy_html,
	)
);

// ── Your data: self-service export + account deletion ───────────────────────
// Export and deletion are gated by their Settings → Privacy options.
$bn_allow_export   = \BuddyNext\Profile\ProfileController::export_allowed();
$bn_allow_deletion = \BuddyNext\Profile\ProfileController::deletion_allowed();

// "Reset skipped suggestions": a member preference, not a site setting, so it is
// always offered (no Settings switch, documented exception in audit/manifest.json).
$data_html = '';

$data_html .= '<div class="bn-ep-data-row">'
	. '<div class="bn-ep-data-row__text">'
	. '<strong>' . esc_html__( 'Reset skipped suggestions', 'buddynext' ) . '</strong>'
	. '<span>' . esc_html__( 'Bring back the people you chose "Not now" for in who to follow.', 'buddynext' ) . '</span>'
	. '</div>'
	. '<button type="button" class="bn-btn" data-variant="secondary" data-size="sm" data-wp-on--click="actions.resetSkippedSuggestions">'
	. esc_html__( 'Reset', 'buddynext' )
	. '</button>'
	. '</div>';

if ( $bn_allow_export ) {
	$data_html .= '<div class="bn-ep-data-row">'
		. '<div class="bn-ep-data-row__text">'
		. '<strong>' . esc_html__( 'Export my data', 'buddynext' ) . '</strong>'
		. '<span>' . esc_html__( 'Download a copy of your profile, activity, and connections as a JSON file.', 'buddynext' ) . '</span>'
		. '</div>'
		. '<button type="button" class="bn-btn" data-variant="secondary" data-size="sm" data-wp-on--click="actions.exportMyData">'
		. esc_html__( 'Export', 'buddynext' )
		. '</button>'
		. '</div>';
}

if ( $bn_allow_deletion && \BuddyNext\Profile\ProfileController::is_self_delete_refused( get_current_user_id() ) ) {
	$data_html .= '<div class="bn-ep-data-row">'
		. '<div class="bn-ep-data-row__text">'
		. '<strong>' . esc_html__( 'Delete my account', 'buddynext' ) . '</strong>'
		. '<span>' . esc_html__( 'Administrators cannot delete their own account here. Another administrator can remove it from Users in the WordPress dashboard.', 'buddynext' ) . '</span>'
		. '</div>'
		. '</div>';
} elseif ( $bn_allow_deletion ) {
	// Delete my account: a password (or an email link) pauses the account for the
	// wait; while paused the row shows the date and Cancel deletion.
	$bn_deletion = ( new \BuddyNext\Profile\AccountDeletionService() )->status( get_current_user_id() );
	$data_html  .= '<div class="bn-ep-data-row bn-ep-delete" id="bn-account-deletion">'
		. '<div class="bn-ep-data-row__text">'
		. '<strong>' . esc_html__( 'Delete my account', 'buddynext' ) . '</strong>';
	if ( 'active' !== $bn_deletion['status'] ) {
		$data_html .= '<span>' . esc_html( $bn_deletion['message'] ) . '</span></div>';
		if ( $bn_deletion['can_cancel'] ) {
			$data_html .= '<button type="button" class="bn-btn" data-variant="secondary" data-size="sm" data-wp-on--click="actions.cancelAccountDeletion">'
				. esc_html__( 'Cancel deletion', 'buddynext' )
				. '</button>';
		}
	} else {
		$data_html .= '<span>' . esc_html( \BuddyNext\Profile\AccountDeletionService::notice() ) . '</span>'
			. '<label class="bn-ep-delete__label" for="bn-delete-password">' . esc_html__( 'Your password', 'buddynext' ) . '</label>'
			. '<input type="password" class="bn-input" id="bn-delete-password" autocomplete="current-password" data-bn-delete-password>'
			. '</div>'
			. '<div class="bn-ep-delete__actions">'
			. '<button type="button" class="bn-btn" data-variant="danger" data-size="sm" data-wp-on--click="actions.deleteMyAccount">'
			. esc_html__( 'Delete my account', 'buddynext' )
			. '</button>'
			. '<button type="button" class="bn-btn" data-variant="ghost" data-size="sm" data-wp-on--click="actions.sendDeletionLink">'
			. esc_html__( 'I don\'t know my password', 'buddynext' )
			. '</button>'
			. '</div>';
	}
	$data_html .= '</div>';
}

buddynext_get_template(
	'parts/profile-edit-section.php',
	array(
		'title'        => __( 'Your data', 'buddynext' ),
		'title_id'     => 'bn-ep-data-title',
		'body_classes' => array( 'bn-ep-data-body' ),
		'body_html'    => $data_html,
	)
);
