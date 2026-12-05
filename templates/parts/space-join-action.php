<?php
/**
 * BuddyNext template part: space-join-action.
 *
 * The one membership button of a Space for the viewer in front of it: Log in to join, Manage / Joined,
 * Requested, Join, Request to join, or See plans (a plan keeps them out; nothing where the Space takes no join from this person: invite-only, a hold
 * that refuses them, an archived Space for a guest). Used by the directory card and by any card that offers a
 * way into a Space (an event teaser), so every surface asks the same rules. The buttons are driven by the
 * `buddynext/spaces` Interactivity store: the caller wraps this part in an element carrying
 * `data-wp-interactive="buddynext/spaces"` (the directory grid already is) and enqueues the `spaces` assets.
 *
 * @package BuddyNext
 * @since   1.3.1
 *
 * @var array $space           Required. Hydrated space row.
 * @var array $membership      Optional. Viewer's membership for THIS space (`[ 'role', 'status' ]`) or null.
 * @var int   $current_user_id Optional. Viewer ID (0 = logged out).
 * @var bool  $primary         Optional. A card whose one action is this button (an event teaser) asks for Request to join as the primary style.
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

use BuddyNext\Core\PageRouter;

$bn_dc_space = isset( $space ) && is_array( $space ) ? $space : null;
if ( null === $bn_dc_space ) {
	return;
}

$bn_dc_membership = isset( $membership ) && is_array( $membership ) ? $membership : null;
$bn_dc_uid        = isset( $current_user_id ) ? (int) $current_user_id : 0;
$bn_dc_request    = ! empty( $primary ) ? 'primary' : 'secondary';
$space_id         = (int) $bn_dc_space['id'];
$space_slug       = (string) ( $bn_dc_space['slug'] ?? '' );
$bn_dc_state      = buddynext_service( 'space_members' )->join_state( $bn_dc_space, $bn_dc_uid, $bn_dc_membership );
?>
	<?php
	// 'none' renders nothing, on purpose: an archived Space (no Join for anyone, so no "Log in to join" either), a
	// gate that refuses this member (a suspension: a button that 403s reads as available until the
	// member spends a click on it), or an invite-only Space (members get in by invitation, not by asking).
	?>
	<?php if ( 'login' === $bn_dc_state ) : ?>
		<a
			href="<?php echo esc_url( PageRouter::login_url( buddynext_space_url( $space_slug ) ) ); ?>"
			class="bn-btn"
			data-variant="primary"
			data-size="sm"
		><?php esc_html_e( 'Log in to join', 'buddynext' ); ?></a>

	<?php elseif ( 'plans' === $bn_dc_state ) : ?>
		<?php $bn_dc_plans = buddynext_service( 'space_members' )->join_plans( $bn_dc_space, $bn_dc_uid ); ?>
		<a
			href="<?php echo esc_url( $bn_dc_plans['url'] ); ?>"
			class="bn-btn"
			data-variant="primary"
			data-size="sm"
		><?php echo esc_html( $bn_dc_plans['label'] ); ?></a>

	<?php elseif ( 'manage' === $bn_dc_state ) : ?>
		<a
			href="<?php echo esc_url( buddynext_space_settings_url( $space_slug ) ); ?>"
			class="bn-btn"
			data-variant="secondary"
			data-size="sm"
			data-bn-card-manage
		><?php esc_html_e( 'Manage', 'buddynext' ); ?></a>
		<?php if ( 'moderator' === $bn_dc_membership['role'] ) : // A moderator can still leave; only the owner cannot. ?>
		<button
			class="bn-btn"
			data-variant="secondary"
			data-size="sm"
			data-current-state="joined"
			data-wp-on--click="actions.leaveSpace"
			data-space-id="<?php echo esc_attr( (string) $space_id ); ?>"
			aria-label="<?php esc_attr_e( 'Joined: click to leave', 'buddynext' ); ?>"
		><?php buddynext_icon( 'check' ); ?> <?php esc_html_e( 'Joined', 'buddynext' ); ?></button>
		<?php endif; ?>

	<?php elseif ( 'joined' === $bn_dc_state ) : ?>
		<button
			class="bn-btn"
			data-variant="secondary"
			data-size="sm"
			data-current-state="joined"
			data-wp-on--click="actions.leaveSpace"
			data-space-id="<?php echo esc_attr( (string) $space_id ); ?>"
			aria-label="<?php esc_attr_e( 'Joined: click to leave', 'buddynext' ); ?>"
		><?php buddynext_icon( 'check' ); ?> <?php esc_html_e( 'Joined', 'buddynext' ); ?></button>

	<?php elseif ( 'pending' === $bn_dc_state ) : ?>
		<button
			class="bn-btn"
			data-variant="secondary"
			data-size="sm"
			data-current-state="pending"
			data-wp-on--click="actions.cancelJoinRequest"
			data-space-id="<?php echo esc_attr( (string) $space_id ); ?>"
			aria-label="<?php esc_attr_e( 'Request pending: click to cancel', 'buddynext' ); ?>"
		><?php esc_html_e( 'Requested', 'buddynext' ); ?></button>

	<?php elseif ( 'join' === $bn_dc_state ) : ?>
		<button
			class="bn-btn"
			data-variant="primary"
			data-size="sm"
			data-current-state="join"
			data-wp-on--click="actions.joinSpace"
			data-space-id="<?php echo esc_attr( (string) $space_id ); ?>"
		><?php esc_html_e( 'Join', 'buddynext' ); ?></button>

	<?php elseif ( 'request' === $bn_dc_state ) : ?>
		<button
			class="bn-btn"
			data-variant="<?php echo esc_attr( $bn_dc_request ); ?>"
			data-size="sm"
			data-current-state="request"
			data-wp-on--click="actions.requestJoin"
			data-space-id="<?php echo esc_attr( (string) $space_id ); ?>"
		><?php esc_html_e( 'Request to join', 'buddynext' ); ?></button>
	<?php endif; ?>
