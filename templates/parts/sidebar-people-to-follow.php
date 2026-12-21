<?php
/**
 * BuddyNext template part: sidebar-people-to-follow.
 *
 * Self-chromed "People to Follow" sidebar card. Extracted verbatim from the
 * former `templates/partials/sidebar.php` so FeedSidebarProvider can render
 * it as a `chrome => false` widget descriptor — markup and gating are
 * unchanged, only the data now arrives via the provider's render closure
 * instead of the partial preparing it inline.
 *
 * @package BuddyNext
 *
 * @var array<int,object> $sbar_suggested   Rows from WidgetService::suggested_follows(). Empty renders the empty state.
 * @var string            $sbar_members_url PageRouter::people_url() — "See all members" link target.
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

$sbar_suggested   = isset( $sbar_suggested ) ? (array) $sbar_suggested : array();
$sbar_members_url = isset( $sbar_members_url ) ? (string) $sbar_members_url : '';

// A member who said "Not now" to people and has fewer than 3 left has seen everyone for now (never
// a blank card). Hidden by default so follow-store.js can reveal it when the last row is skipped.
$sbar_skipped  = array() !== buddynext_service( 'follows' )->dismissed_ids( get_current_user_id() );
$sbar_seen_all = $sbar_skipped && count( $sbar_suggested ) < \BuddyNext\SocialGraph\FollowService::EXHAUSTED_BELOW;
?>
<div class="bn-sidebar-card">
	<div class="bn-sidebar-card__header">
		<?php esc_html_e( 'People to Follow', 'buddynext' ); ?>
	</div>
	<div class="bn-sidebar-card__body">
		<?php if ( ! empty( $sbar_suggested ) ) : ?>
			<ul class="bn-member-row-list">
				<?php \BuddyNext\Profile\AvatarService::prime( wp_list_pluck( $sbar_suggested, 'ID' ) ); ?>
				<?php foreach ( $sbar_suggested as $sbar_sug ) : ?>
					<?php
					$sbar_sug_id     = (int) ( $sbar_sug->ID ?? 0 );
					$sbar_sug_status = (string) ( $sbar_sug->follow_status ?? 'unfollowed' );
					$sbar_sug_handle = \BuddyNext\Core\PageRouter::member_handle( $sbar_sug_id );
					// A pending request overrides the line; then why they are suggested; else the row shows the @handle.
					$sbar_sug_reason = (string) ( $sbar_sug->reason_label ?? '' );
					if ( 'requested' === $sbar_sug_status ) {
						$sbar_sug_meta = __( 'Request sent', 'buddynext' );
					} elseif ( '' !== $sbar_sug_reason ) {
						$sbar_sug_meta = $sbar_sug_reason;
					} else {
						$sbar_sug_meta = ''; // The row's own default: the @handle, set as a handle.
					}
					buddynext_get_template(
						'parts/sidebar-member-row.php',
						array(
							'row_user_id' => $sbar_sug_id,
							'row_name'    => (string) ( $sbar_sug->display_name ?? '' ),
							'row_handle'  => $sbar_sug_handle,
							'row_url'     => \BuddyNext\Core\PageRouter::profile_url( $sbar_sug_id ),
							'row_avatar'  => (string) get_avatar_url( $sbar_sug_id, array( 'size' => 40 ) ),
							'row_meta'    => $sbar_sug_meta,
							'row_follow'  => true,
							'row_dismiss' => true,
						)
					);
					?>
				<?php endforeach; ?>
			</ul>
			<p class="bn-sidebar-card__empty" data-bn-seen-everyone<?php echo $sbar_seen_all ? '' : ' hidden'; ?>>
				<?php esc_html_e( 'You have seen everyone for now.', 'buddynext' ); ?>
			</p>
			<a href="<?php echo esc_url( $sbar_members_url ); ?>" class="bn-sidebar-see-all">
				<?php esc_html_e( 'See all members', 'buddynext' ); ?>
			</a>
		<?php elseif ( $sbar_skipped ) : ?>
			<p class="bn-sidebar-card__empty"><?php esc_html_e( 'You have seen everyone for now.', 'buddynext' ); ?></p>
			<a href="<?php echo esc_url( $sbar_members_url ); ?>" class="bn-sidebar-see-all">
				<?php esc_html_e( 'Browse members', 'buddynext' ); ?>
			</a>
		<?php else : ?>
			<?php
			/*
			 * Two reasons this card can be empty, and they need different sentences.
			 *
			 * On an established community it means we have nobody to suggest to YOU
			 * yet - finish onboarding and we will. On a fresh install it means there
			 * is nobody at all, and telling the owner to complete onboarding is a
			 * promise that never resolves: they can finish it ten times and the card
			 * stays empty, because the community has one member and it is them.
			 */
			if ( \BuddyNext\Feed\FeedService::community_is_bootstrapping( get_current_user_id() ) ) :
				?>
				<p class="bn-sidebar-card__empty">
					<?php esc_html_e( 'Nobody else has joined yet. Invite a few people to get your community going.', 'buddynext' ); ?>
				</p>
				<a href="<?php echo esc_url( $sbar_members_url ); ?>" class="bn-sidebar-see-all">
					<?php esc_html_e( 'Invite members', 'buddynext' ); ?>
				</a>
			<?php else : ?>
				<p class="bn-sidebar-card__empty">
					<?php esc_html_e( "We'll suggest people once you've completed onboarding.", 'buddynext' ); ?>
				</p>
			<?php endif; ?>
		<?php endif; ?>
	</div>
</div>
