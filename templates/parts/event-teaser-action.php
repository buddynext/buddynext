<?php
/**
 * BuddyNext template part: event-teaser-action.
 *
 * The ONE action of an event teaser (a Space members event seen by someone outside its Space): Log in to join, Join,
 * Request to join, Requested, or See plans. The state comes from the teaser payload a partner builds, and every
 * Space state goes through `parts/space-join-action.php`, so the feed card, the Explore card and the Space
 * directory ask the same rules. Rendered on the server, so the right button is in the first paint.
 *
 * @package BuddyNext
 * @since   1.3.1
 *
 * @var array $teaser          Required. The teaser payload: `space` { id, name, url } and `join` { state, url }.
 * @var int   $current_user_id Optional. Viewer ID (0 = logged out).
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

$bn_et_teaser = isset( $teaser ) && is_array( $teaser ) ? $teaser : array();
$bn_et_uid    = isset( $current_user_id ) ? (int) $current_user_id : get_current_user_id();
$bn_et_state  = (string) ( $bn_et_teaser['join']['state'] ?? '' );
$bn_et_sid    = (int) ( $bn_et_teaser['space']['id'] ?? 0 );

if ( 'plans' === $bn_et_state ) {
	// A plan is what stops this member: the plans page, or the Space's own paywall. Nothing is charged from the feed.
	$bn_et_href = (string) ( $bn_et_teaser['join']['url'] ?? '' );
	if ( '' !== $bn_et_href ) {
		// The button says what the owner set (per Space, then site-wide), the same label every plan button reads.
		$bn_et_plan_space = $bn_et_sid > 0 ? buddynext_service( 'spaces' )->get( $bn_et_sid ) : null;
		$bn_et_label      = is_array( $bn_et_plan_space ) ? buddynext_service( 'space_members' )->join_plans( $bn_et_plan_space, $bn_et_uid )['label'] : __( 'See plans', 'buddynext' );
		?>
		<a class="bn-btn" data-variant="primary" data-size="sm" href="<?php echo esc_url( $bn_et_href ); ?>"><?php echo esc_html( $bn_et_label ); ?></a>
		<?php
	}
	return;
}

if ( ! in_array( $bn_et_state, array( 'login', 'join', 'request', 'pending' ), true ) || $bn_et_sid <= 0 ) {
	return;
}

$bn_et_space = buddynext_service( 'spaces' )->get( $bn_et_sid );
if ( ! is_array( $bn_et_space ) ) {
	return;
}
// One membership read per teaser card; a page rarely carries more than a few.
$bn_et_membership = $bn_et_uid > 0 ? ( buddynext_service( 'space_members' )->membership_map( $bn_et_uid, array( $bn_et_sid ) )[ $bn_et_sid ] ?? null ) : null;

// The join buttons are driven by the spaces store.
buddynext_service( 'assets' )->enqueue( 'spaces' );
?>
<span class="bn-event-teaser__join" data-wp-interactive="buddynext/spaces">
	<?php
	buddynext_get_template(
		'parts/space-join-action.php',
		array(
			'space'           => $bn_et_space,
			'membership'      => $bn_et_membership,
			'current_user_id' => $bn_et_uid,
			'primary'         => true,
		)
	);
	?>
</span>
