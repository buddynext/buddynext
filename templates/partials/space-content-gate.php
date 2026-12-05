<?php
/**
 * Partial: Space content gate card.
 *
 * The informational "you cannot read this space's content" card, shown when a
 * viewer may not read a private/plan-gated space's posts. Extracted from
 * spaces/home.php so the space-home tab body and the PUBLIC feed entry
 * (SpaceNav::render_feed) render the identical gate instead of two copies that
 * could drift.
 *
 * The card is purely informational: the space hero (rendered in the header)
 * owns the single primary CTA for every state (guest "Log in to join", pending
 * "Request pending", "Request to join"), so this deliberately carries no button
 * — one primary CTA per page, matching how Facebook/LinkedIn present a gated
 * group. A surface that renders this WITHOUT the hero (e.g. a Pro theme's own
 * space homepage) supplies its own join CTA.
 *
 * An OPEN Space is never "private": when a plan is what keeps the viewer out (a guest and a non-member
 * included) the card names the plan, or, where the page already carries the plan paywall under the hero
 * ($gate_paywalled), the paywall is the one card and this prints nothing but the partner action. Private and
 * secret Spaces keep the private-space copy.
 *
 * Variables:
 *   array  $gate_space     The gated Space row (asked for its plan through `buddynext_space_gate_plan_name`).
 *   bool   $gate_is_member Whether the viewer has joined the Space.
 *   bool   $gate_paywalled Whether this page already shows the plan paywall under the hero.
 *   bool   $is_invited     Whether the viewer has a pending invitation to accept.
 *   int    $space_id       The gated Space (for the `buddynext_space_content_gate_after` action).
 *
 * @package BuddyNext
 */

defined( 'ABSPATH' ) || exit;

$gate_space     = isset( $gate_space ) && is_array( $gate_space ) ? $gate_space : array();
$gate_is_member = ! empty( $gate_is_member );
$gate_paywalled = ! empty( $gate_paywalled );
$is_invited     = ! empty( $is_invited );

// Pro answers with the plan name (Free never parses its gate vocabulary). A non-member is only asked for an
// open Space: a private one keeps its private-space copy.
$gate_plan = '';
if ( $gate_space && ( $gate_is_member || 'open' === (string) ( $gate_space['type'] ?? '' ) ) ) {
	/**
	 * Name the plan a gated space requires, for the gate card's copy.
	 *
	 * @since 1.1.6
	 *
	 * @param string $name  Plan name, '' when unknown or not gated by a plan.
	 * @param array  $space The space row.
	 * @param int    $user  Viewing member (0 = guest).
	 */
	$gate_plan = (string) apply_filters( 'buddynext_space_gate_plan_name', '', $gate_space, get_current_user_id() );
}
$gate_is_plan = '' !== $gate_plan;
?>
<?php if ( ! ( $gate_is_plan && $gate_paywalled && 'open' === (string) ( $gate_space['type'] ?? '' ) ) ) : ?>
<div class="bn-card bn-sh-gate">
	<div class="bn-sh-gate__icon" aria-hidden="true"><?php buddynext_icon( 'lock' ); ?></div>
	<h2 class="bn-sh-gate__title">
		<?php
		echo $gate_is_plan
			? esc_html__( 'This space needs a plan', 'buddynext' )
			: esc_html__( 'This is a private space', 'buddynext' );
		?>
	</h2>
	<p class="bn-sh-gate__lede">
		<?php
		if ( $gate_is_plan && $gate_is_member ) {
			printf(
				/* translators: %s: membership plan name. */
				esc_html__( 'You are a member of this space. Reading and posting here is included with %s.', 'buddynext' ),
				esc_html( $gate_plan )
			);
		} elseif ( $gate_is_plan ) {
			printf(
				/* translators: %s: membership tier name. */
				esc_html__( 'Requires the %s membership.', 'buddynext' ),
				'<strong>' . esc_html( $gate_plan ) . '</strong>'
			);
		} elseif ( $is_invited ) {
			esc_html_e( 'Accept the invitation above to read posts and participate.', 'buddynext' );
		} else {
			esc_html_e( 'Join to read posts and participate in discussions.', 'buddynext' );
		}
		?>
	</p>
</div>
<?php endif; ?>
<?php
/**
 * Fires under the gate card, for a partner to add what a viewer outside the Space may still see (the Space's
 * event teasers). Nothing of the Space's posts belongs here.
 *
 * @since 1.3.1
 *
 * @param int $space_id The gated Space.
 * @param int $viewer   Viewer (0 = logged out).
 */
do_action( 'buddynext_space_content_gate_after', isset( $space_id ) ? (int) $space_id : 0, get_current_user_id() );
