<?php
/**
 * BuddyNext template part: the profile action row's ⋯ overflow menu.
 *
 * One menu, three audiences. Share lives here rather than as its own popover:
 * it used to be a second anchored dropdown on the same row, with its own
 * trigger, its own outside-click branch and its own flip measurement, all to
 * hold two links. Folding it in removed a whole popover and shortened the row,
 * which is what put the remaining trigger near the fold in the first place.
 *
 * The trigger is `secondary` and it is LABELLED. As a bordered-but-wordless
 * three-dot mark it still failed the only test that matters here: a member or
 * an admin should not have to guess what a control does. Every button in this
 * row now says what it is, and the icon is decoration beside the word rather
 * than a substitute for it (owner directive 2026-08-29).
 *
 * @package BuddyNext
 *
 * @var string $profile_url Absolute URL of the profile (copy-link target).
 * @var string $mention_url Compose URL that mentions this member (share to feed).
 * @var bool   $has_reported Whether the viewer has already reported this member.
 * @var bool   $show_safety Render Mute / Restrict / Block / Report. Requires an
 *                          account to act on, so it is off for logged-out
 *                          visitors and meaningless on your own profile.
 * @var string $edit_url    Non-empty renders "Edit profile" (moderator capability).
 * @var bool   $fit         The row shows Share inline and folds it here only when
 *                          it does not fit (shell/extras.js data-bn-fit): the share
 *                          items become copies, hidden until folded, and the menu
 *                          hides itself when nothing is folded.
 * @var string $message_url Non-empty renders "Message" as the first item, shown
 *                          ONLY below 640px. Above that the row shows Message as
 *                          its own control and this copy stays hidden — see
 *                          .bn-more-menu-item--narrow in bn-profile.css.
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

$bn_ov_profile = isset( $profile_url ) ? (string) $profile_url : '';
// "Share to feed" composes a post mentioning this member, so it needs a logged-in
// author. For a guest it dead-ended — the link went to /activity/?mention=, which
// redirects a guest to explore with the mention dropped and no composer to use
// (card 10297709530). Empty it for guests so the item is hidden, exactly as Block,
// Report and Message already are; a guest keeps "Share profile", which works for them.
$bn_ov_mention  = ( isset( $mention_url ) && is_user_logged_in() ) ? (string) $mention_url : '';
$bn_ov_safety   = ! empty( $show_safety );
$bn_ov_edit     = isset( $edit_url ) ? (string) $edit_url : '';
$bn_ov_message  = isset( $message_url ) ? (string) $message_url : '';
$bn_ov_reported = ! empty( $has_reported );
$bn_ov_fit      = ! empty( $fit );
?>
<div class="bn-more-menu-wrap"<?php echo $bn_ov_fit ? ' data-bn-fit-more hidden' : ''; ?> data-wp-class--is-open="context.moreMenuOpen" data-wp-class--is-flipped="context.moreMenuFlip">
	<button class="bn-btn bn-pf-more-trigger"
		data-variant="secondary"
		data-size="sm"
		aria-label="<?php esc_attr_e( 'More options', 'buddynext' ); ?>"
		aria-expanded="false"
		data-wp-on--click="actions.toggleMoreMenu"
		data-wp-bind--aria-expanded="context.moreMenuOpen">
		<?php buddynext_icon( 'more-horizontal' ); ?>
		<span><?php esc_html_e( 'More', 'buddynext' ); ?></span>
	</button>
	<div class="bn-more-menu" role="menu">
		<?php
		/*
		 * One share action, not two. The owner bar used actions.shareProfile and
		 * the member view used actions.copyProfileLink — same intent, and the
		 * former is strictly better: it opens the OS share sheet via
		 * navigator.share where that exists (which is the whole point on a phone)
		 * and falls back to the clipboard where it does not. So "Copy link" was
		 * the fallback masquerading as a separate feature.
		 */
		?>
		<?php
		/*
		 * Message, on narrow viewports only.
		 *
		 * At 390px the row divides its width between however many controls it has.
		 * With four (Follow / Connect / Message / More) each got 77px on BuddyX and
		 * BOTH "Follow" and "Message" truncated — "Message" to "Mess…". Folding
		 * Message in here leaves three, each gets 105px, and nothing truncates.
		 *
		 * It is the right one to fold on merit, not just because it is the longest
		 * word: Follow and Connect are the two relationship actions a member expects
		 * on a profile, and messaging someone is normally what you do after
		 * connecting. Measured rather than guessed — see the card comments.
		 */
		?>
		<?php if ( '' !== $bn_ov_message ) : ?>
			<a class="bn-more-menu-item bn-more-menu-item--narrow" role="menuitem" href="<?php echo esc_url( $bn_ov_message ); ?>">
				<?php buddynext_icon( 'message-circle' ); ?>
				<span><?php esc_html_e( 'Message', 'buddynext' ); ?></span>
			</a>
		<?php endif; ?>

		<?php if ( '' !== $bn_ov_profile ) : ?>
			<button class="bn-more-menu-item"
				type="button"
				role="menuitem"
				<?php echo $bn_ov_fit ? 'data-bn-fit-copy="share" hidden' : ''; ?>
				data-share-url="<?php echo esc_attr( $bn_ov_profile ); ?>"
				data-wp-on--click="actions.shareProfile">
				<?php buddynext_icon( 'share-2' ); ?>
				<span><?php esc_html_e( 'Share profile', 'buddynext' ); ?></span>
			</button>
		<?php endif; ?>

		<?php if ( '' !== $bn_ov_mention ) : ?>
			<a class="bn-more-menu-item" role="menuitem" <?php echo $bn_ov_fit ? 'data-bn-fit-copy="mention" hidden' : ''; ?> href="<?php echo esc_url( $bn_ov_mention ); ?>">
				<?php buddynext_icon( 'message-circle' ); ?>
				<span><?php esc_html_e( 'Share to feed', 'buddynext' ); ?></span>
			</a>
		<?php endif; ?>

		<?php if ( '' !== $bn_ov_edit ) : ?>
			<?php // Edit this member's profile — holders of buddynext-profile/edit-any only. ?>
			<a class="bn-more-menu-item" role="menuitem" href="<?php echo esc_url( $bn_ov_edit ); ?>">
				<?php buddynext_icon( 'edit' ); ?>
				<span><?php esc_html_e( 'Edit profile', 'buddynext' ); ?></span>
			</a>
		<?php endif; ?>

		<?php if ( $bn_ov_safety ) : ?>
			<button class="bn-more-menu-item"
				role="menuitem"
				data-wp-on--click="actions.toggleMute">
				<?php buddynext_icon( 'bell-off' ); ?>
				<span data-wp-text="state.muteLabel"><?php esc_html_e( 'Mute', 'buddynext' ); ?></span>
			</button>
			<button class="bn-more-menu-item"
				role="menuitem"
				data-wp-on--click="actions.toggleRestrict">
				<?php buddynext_icon( 'eye-off' ); ?>
				<span data-wp-text="state.restrictLabel"><?php esc_html_e( 'Restrict', 'buddynext' ); ?></span>
			</button>
			<button class="bn-more-menu-item bn-more-menu-item--danger"
				role="menuitem"
				data-wp-on--click="actions.toggleBlock">
				<?php buddynext_icon( 'ban' ); ?>
				<span data-wp-text="state.blockLabel"><?php esc_html_e( 'Block', 'buddynext' ); ?></span>
			</button>
			<?php if ( buddynext_can( get_current_user_id(), 'buddynext-moderation/report' ) ) : ?>
			<span class="bn-report-slot" data-bn-report-slot role="none">
				<button class="bn-more-menu-item"
					role="menuitem"
					data-bn-report
					data-wp-on--click="actions.openReport"
					<?php echo $bn_ov_reported ? 'hidden' : ''; ?>>
					<?php buddynext_icon( 'flag' ); ?>
					<span><?php esc_html_e( 'Report', 'buddynext' ); ?></span>
				</button>
				<span class="bn-more-menu-item bn-more-menu-item--reported"
					role="menuitem"
					aria-disabled="true"
					aria-label="<?php esc_attr_e( 'You reported this member', 'buddynext' ); ?>"
					data-bn-reported
					<?php echo $bn_ov_reported ? '' : 'hidden'; ?>>
					<?php buddynext_icon( 'check' ); ?>
					<span><?php esc_html_e( 'Reported', 'buddynext' ); ?></span>
				</span>
			</span>
			<?php endif; ?>
		<?php endif; ?>
	</div>
</div>
