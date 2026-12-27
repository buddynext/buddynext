<?php
/**
 * BuddyNext template part: settings-relations.
 *
 * The "Blocked, restricted & muted" section — relocated verbatim from the
 * profile editor (templates/profile/edit.php). Server-rendered lists with
 * REST-driven unblock/unrestrict/unmute buttons, pulled live from
 * BlockService so a member manages every relationship in one place.
 * Self-contained: it resolves the current user and computes its own lists.
 *
 * Overridable: copy to {theme}/buddynext/parts/settings-relations.php.
 *
 * @package BuddyNext
 */

defined( 'ABSPATH' ) || exit;

if ( ! is_user_logged_in() ) {
	return;
}

$user_id = get_current_user_id();

// Blocked & muted section — server-rendered lists with REST-
// driven unblock/unmute buttons. Pulls the live state from
// BlockService so the user can manage their relationships in
// one place rather than re-finding people in the directory.
$bn_blocked_ids    = (array) buddynext_service( 'blocks' )->blocked_users( $user_id );
$bn_muted_ids      = (array) buddynext_service( 'blocks' )->muted_users( $user_id );
$bn_restricted_ids = (array) buddynext_service( 'blocks' )->restricted_users( $user_id );

// Define each state up front: "restricted" has no common meaning and the three
// read as interchangeable without this. Wording verified against BlockService
// (block/restrict/mute docblocks) so the copy matches what the code actually
// does. A restricted person can still see and reply to your posts: their
// comments on your posts are hidden from everyone except you and them
// (CommentService), their notifications to you are dropped, and their messages
// still arrive, without a notification (WPMediaVerseBridge).
// Without messages on this site, neither line promises anything about them.
$bn_has_messages   = \BuddyNext\Messages\MessagesData::entry_enabled();
$bn_blocked_text   = $bn_has_messages
	? __( "They can't see your profile or posts, and can't follow, message or mention you.", 'buddynext' )
	: __( "They can't see your profile or posts, and can't follow or mention you.", 'buddynext' );
$bn_limited_text   = $bn_has_messages
	? __( "They can still see and reply to your posts. Only you and they see their comments on your posts, and their messages arrive without a notification. They aren't told.", 'buddynext' )
	: __( "They can still see and reply to your posts. Only you and they see their comments on your posts. They aren't told.", 'buddynext' );
$bn_relations_html = '<dl class="bn-ep-relations-legend">';
foreach (
	array(
		array( __( 'Blocked', 'buddynext' ), $bn_blocked_text ),
		array( __( 'Restricted', 'buddynext' ), $bn_limited_text ),
		array( __( 'Muted', 'buddynext' ), __( "You stop seeing their activity. They aren't told.", 'buddynext' ) ),
	) as list( $bn_state_name, $bn_state_text )
) {
	$bn_relations_html .= '<div class="bn-ep-relations-legend__item"><dt>' . esc_html( $bn_state_name ) . '</dt><dd>' . esc_html( $bn_state_text ) . '</dd></div>';
}
$bn_relations_html .= '</dl>';

if ( ! empty( $bn_blocked_ids ) || ! empty( $bn_muted_ids ) || ! empty( $bn_restricted_ids ) ) {
	$bn_render_row = static function ( int $target_id, string $action ): string {
		$u = get_userdata( $target_id );
		if ( ! $u ) {
			return '';
		}
		$avatar = (string) get_avatar_url( $target_id, array( 'size' => 40 ) );
		$handle = \BuddyNext\Core\PageRouter::member_handle( (int) $u->ID );
		if ( 'block' === $action ) {
			$action_label = __( 'Unblock', 'buddynext' );
			/* translators: %s: member handle */
			$done = sprintf( __( 'Unblocked @%s', 'buddynext' ), $handle );
		} elseif ( 'restrict' === $action ) {
			$action_label = __( 'Unrestrict', 'buddynext' );
			/* translators: %s: member handle */
			$done = sprintf( __( 'Unrestricted @%s', 'buddynext' ), $handle );
		} else {
			$action_label = __( 'Unmute', 'buddynext' );
			/* translators: %s: member handle */
			$done = sprintf( __( 'Unmuted @%s', 'buddynext' ), $handle );
		}
		return sprintf(
			'<li class="bn-ep-relation" data-user-id="%1$d" data-relation="%2$s" data-bn-done="%7$s">' .
				'<img src="%3$s" alt="" width="40" height="40" class="bn-avatar">' .
				'<span class="bn-ep-relation__name">%4$s</span>' .
				'<span class="bn-ep-relation__handle">@%5$s</span>' .
				'<button type="button" class="bn-btn" data-variant="ghost" data-size="sm" data-bn-relation-remove>%6$s</button>' .
			'</li>',
			(int) $target_id,
			esc_attr( $action ),
			esc_url( $avatar ),
			esc_html( $u->display_name ),
			esc_html( $handle ),
			esc_html( $action_label ),
			esc_attr( $done )
		);
	};

	$bn_relations_html .= '<div class="bn-ep-relations">';

	$bn_render_group = static function ( string $title, array $ids, string $action, string $empty_line ) use ( $bn_render_row ): string {
		// A deleted account leaves its relation row behind but renders nothing, so
		// count what was drawn, not the ids: the group must not head an empty list.
		$rows = implode( '', array_map( static fn( $id ) => $bn_render_row( (int) $id, $action ), $ids ) );
		$list = '' === $rows
			? '<p class="bn-ep-relations__empty">' . esc_html( $empty_line ) . '</p>'
			: '<ul class="bn-ep-relations__list" data-bn-empty="' . esc_attr( $empty_line ) . '">' . $rows . '</ul>';
		return '<div class="bn-ep-relations__group"><h3 class="bn-ep-relations__title">' . esc_html( $title ) . '</h3>' . $list . '</div>';
	};

	cache_users( array_map( 'intval', array_merge( $bn_blocked_ids, $bn_restricted_ids, $bn_muted_ids ) ) );

	$bn_relations_html .= $bn_render_group( __( 'Blocked', 'buddynext' ), $bn_blocked_ids, 'block', __( "You haven't blocked anyone.", 'buddynext' ) );
	$bn_relations_html .= $bn_render_group( __( 'Restricted', 'buddynext' ), $bn_restricted_ids, 'restrict', __( "You haven't restricted anyone.", 'buddynext' ) );
	$bn_relations_html .= $bn_render_group( __( 'Muted', 'buddynext' ), $bn_muted_ids, 'mute', __( "You haven't muted anyone.", 'buddynext' ) );

	$bn_relations_html .= '</div>';
} else {
	$bn_relations_html .= '<p class="bn-ep-relations__empty">' . esc_html__( "You haven't blocked, restricted, or muted anyone.", 'buddynext' ) . '</p>';
}

// `id` is the stable deep-link anchor (#bn-settings-relations) used by the
// notifications "Manage muted" sidecard — keep it in sync if it ever moves.
buddynext_get_template(
	'parts/profile-edit-section.php',
	array(
		'id'        => 'bn-settings-relations',
		'title_id'  => 'bn-settings-relations-title',
		'title'     => __( 'Blocked, restricted & muted', 'buddynext' ),
		'subtitle'  => __( 'Remove a relationship to clear it. Add new ones from each member\'s card menu.', 'buddynext' ),
		'body_html' => $bn_relations_html,
	)
);
