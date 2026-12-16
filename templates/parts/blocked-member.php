<?php
/**
 * The profile of a member the viewer has blocked.
 *
 * Served with a 404 status by PageRouter::dispatch_hub_template(), inside the
 * community layout, in place of the profile: it says why the profile is not
 * shown and links to where the block can be undone.
 *
 * Overridable: copy to {theme}/buddynext/parts/blocked-member.php.
 *
 * @package BuddyNext
 *
 * @var int $user_id Blocked member's user ID.
 */

defined( 'ABSPATH' ) || exit;

$bn_blocked = get_userdata( isset( $user_id ) ? (int) $user_id : 0 );
?>
<div class="bn-blocked-member">
	<?php
	buddynext_get_template(
		'parts/empty-state.php',
		array(
			'icon'      => 'ban',
			'title'     => $bn_blocked
				/* translators: %s: member display name. */
				? sprintf( __( 'You blocked %s', 'buddynext' ), $bn_blocked->display_name )
				: __( 'You blocked this member', 'buddynext' ),
			'body'      => __( 'You don\'t see each other\'s profile, posts or messages. Unblock them to see their profile again.', 'buddynext' ),
			'cta_url'   => \BuddyNext\Core\PageRouter::settings_url( 'privacy' ) . '#bn-settings-relations',
			'cta_label' => __( 'Manage blocked members', 'buddynext' ),
		)
	);
	?>
</div>
