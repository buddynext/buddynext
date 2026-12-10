<?php
/**
 * BuddyNext template part: space-hero.
 *
 * Renders the space hero card: cover image, emblem + identity head
 * (name, privacy badge, category handle), the viewer action cluster
 * (notification popover, invite/settings/join/leave/request CTAs), the
 * four-tile stats band (delegated to `parts/space-stats-strip.php`), and
 * the tab navigation strip (the shared `parts/nav-bar.php`, fed by the unified
 * Nav registry — same component the member profile uses).
 *
 * Used by: templates/spaces/home.php.
 *
 * @package BuddyNext
 * @since   1.1.0
 *
 * @var object $space            Required. Space row (with category_slug,
 *                               category_name, cover_image_url, name,
 *                               type, slug, member_count, created_at).
 * @var int    $space_id         Required. Current space ID.
 * @var int    $current_user_id  Optional. Viewing user ID. Default 0.
 * @var bool   $is_member        Optional. Viewer is an active member. Default false.
 * @var bool   $is_owner         Optional. Viewer can manage the space (owner, moderator, site admin). Default false.
 * @var bool   $is_pending       Optional. Viewer has a pending join request. Default false.
 * @var bool   $is_guest         Optional. Viewer is logged out. Default false.
 * @var string $privacy_label    Required. Localised privacy label.
 * @var string $privacy_tone     Required. Privacy badge tone (info|warn|danger).
 * @var string $notif_pref       Optional. Per-space notification pref. Default 'all'.
 * @var array  $stats            Required. List of stat-tile descriptors for the
 *                               stats band. Passed straight to space-stats-strip.
 * @var string $active_tab       Optional. Slug of the active tab. Default 'feed'.
 * @var array  $nav_items        Required. Resolved Nav primary items (NavItem[])
 *                               for the shared parts/nav-bar.php tab bar.
 * @var array  $classes          Optional. Extra CSS classes appended to `.bn-sh-hero`.
 *
 * Fires:
 *   - do_action( 'buddynext_part_space_hero_before', $args )
 *   - do_action( 'buddynext_part_space_hero_after',  $args )
 *
 * Filters:
 *   - apply_filters( 'buddynext_part_space_hero_args',    array $args )
 *   - apply_filters( 'buddynext_part_space_hero_classes', array $classes, array $args )
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

use BuddyNext\Core\PageRouter;

$args = array(
	'space'           => isset( $space ) ? $space : null,
	'space_id'        => isset( $space_id ) ? (int) $space_id : 0,
	'current_user_id' => isset( $current_user_id ) ? (int) $current_user_id : 0,
	'is_member'       => isset( $is_member ) ? (bool) $is_member : false,
	'is_owner'        => isset( $is_owner ) ? (bool) $is_owner : false,
	'is_pending'      => isset( $is_pending ) ? (bool) $is_pending : false,
	'is_invited'      => isset( $is_invited ) ? (bool) $is_invited : false,
	'is_guest'        => isset( $is_guest ) ? (bool) $is_guest : false,
	'privacy_label'   => isset( $privacy_label ) ? (string) $privacy_label : '',
	'privacy_tone'    => isset( $privacy_tone ) ? (string) $privacy_tone : 'info',
	'notif_pref'      => isset( $notif_pref ) ? (string) $notif_pref : 'all',
	'stats'           => isset( $stats ) && is_array( $stats ) ? $stats : array(),
	'active_tab'      => isset( $active_tab ) ? (string) $active_tab : 'feed',
	'nav_items'       => isset( $nav_items ) && is_array( $nav_items ) ? $nav_items : array(),
	'classes'         => isset( $classes ) ? (array) $classes : array(),
);

/** Sanitized partial arguments. @var array<string,mixed> $args */
$args = (array) apply_filters( 'buddynext_part_space_hero_args', $args );

if ( null === $args['space'] || $args['space_id'] <= 0 ) {
	return;
}

$bn_classes = array_merge( array( 'bn-sh-hero' ), array_filter( (array) $args['classes'], 'is_string' ) );
/** Computed root-class list. @var array<int,string> $bn_classes */
$bn_classes = (array) apply_filters( 'buddynext_part_space_hero_classes', $bn_classes, $args );
$bn_class   = trim(
	implode(
		' ',
		array_unique(
			array_filter(
				$bn_classes,
				static function ( $c ) {
					return is_string( $c ) && '' !== $c;
				}
			)
		)
	)
);

$bn_space         = $args['space'];
$bn_space_id      = (int) $args['space_id'];
$bn_is_member     = (bool) $args['is_member'];
$bn_can_manage    = (bool) $args['is_owner']; // Owner, moderator or site admin. Not "is a member": see the action cluster below.
$bn_is_pending    = (bool) $args['is_pending'];
$bn_is_invited    = (bool) $args['is_invited'];
$bn_is_guest      = (bool) $args['is_guest'];
$bn_privacy_label = (string) $args['privacy_label'];
$bn_privacy_tone  = (string) $args['privacy_tone'];
$bn_notif_pref    = (string) $args['notif_pref'];
$bn_is_archived   = ! empty( $bn_space->is_archived );

// Asked per viewer rather than passed in: who_can_invite can let plain members
// invite and keep moderators out, so it is not implied by can-manage. An archived
// space takes no new members.
$bn_viewer_id  = get_current_user_id();
$bn_can_invite = ! $bn_is_guest && ! $bn_is_archived && buddynext_service( 'space_members' )->can_invite( $bn_space_id, $bn_viewer_id );
// The space owner has no Leave: leave() refuses them until ownership is transferred.
$bn_can_leave = $bn_is_member && 'owner' !== buddynext_service( 'space_members' )->get_role( $bn_space_id, $bn_viewer_id );

// Owner-set brand colour (the registered `color` space field). When present it
// drives the hero accent through a CSS custom property; when empty the stylesheet
// falls back to the id-derived tone it has always used. Read once, applied on the
// hero root so both the cover overlay and the emblem can pick it up.
$bn_brand_color = (string) buddynext_get_space_field( $bn_space_id, 'brand_color' );

do_action( 'buddynext_part_space_hero_before', $args );
?>
<section class="<?php echo esc_attr( $bn_class ); ?>"<?php echo $bn_is_member ? ' data-bn-viewer-role="' . esc_attr( (string) buddynext_service( 'space_members' )->get_role( $bn_space_id, $bn_viewer_id ) ) . '"' : ''; ?> data-join-method="<?php echo esc_attr( \BuddyNext\Spaces\SpaceTypeRegistry::instance()->join_method( (string) ( $bn_space->type ?? 'open' ) ) ); ?>"<?php echo '' !== $bn_brand_color ? ' style="--bn-space-brand:' . esc_attr( $bn_brand_color ) . ';"' : ''; ?>>
	<?php
	// Cover framing. The image is rendered as an <img> (not a background) so the
	// owner's focal point pans and zooms it the way a member cover does. The
	// directory and Explore cards apply the same pan, so all three keep the same
	// subject in view. The gradient on .bn-sh-hero__cover remains the fallback when no
	// image is set.
	$bn_sh_cover_style = empty( $bn_space->cover_image_url ) ? '' : \BuddyNext\Spaces\SpaceService::cover_frame_style( (int) $bn_space_id );
	$bn_sh_cover_focal = empty( $bn_space->cover_image_url ) ? array() : \BuddyNext\Spaces\SpaceService::cover_focal( (int) $bn_space_id );
	// The same gate as the cover routes (POST /spaces/{id}/cover and /cover/position), so a button shown here always saves.
	$bn_sh_edit_cover = buddynext_can( get_current_user_id(), 'buddynext-manage-space', array( 'space_id' => $bn_space_id ) );
	?>
	<div class="bn-sh-hero__cover<?php echo empty( $bn_space->cover_image_url ) ? '' : ' bn-sh-hero__cover--has-image'; ?>">
		<?php if ( ! empty( $bn_space->cover_image_url ) ) : ?>
			<img class="bn-sh-hero__cover-img" src="<?php echo esc_url( (string) $bn_space->cover_image_url ); ?>" alt="" aria-hidden="true" style="<?php echo esc_attr( $bn_sh_cover_style ); ?>"
				data-bn-hero-cover
				data-focal-x="<?php echo esc_attr( (string) ( $bn_sh_cover_focal['x'] ?? 50 ) ); ?>"
				data-focal-y="<?php echo esc_attr( (string) ( $bn_sh_cover_focal['y'] ?? 50 ) ); ?>"
				data-focal-zoom="<?php echo esc_attr( (string) ( $bn_sh_cover_focal['zoom'] ?? 1 ) ); ?>">
		<?php endif; ?>
		<span class="bn-sh-hero__cover-tone" aria-hidden="true"></span>
		<?php if ( $bn_sh_edit_cover ) : ?>
			<div class="bn-pf-cover__actions">
				<?php if ( ! empty( $bn_space->cover_image_url ) ) : ?>
					<button type="button"
						class="bn-pf-cover__edit"
						data-wp-on--click="actions.repositionHeroCover"
						aria-label="<?php esc_attr_e( 'Reposition cover photo', 'buddynext' ); ?>">
						<?php buddynext_icon( 'move' ); ?>
						<span><?php esc_html_e( 'Reposition', 'buddynext' ); ?></span>
					</button>
				<?php endif; ?>
				<button type="button"
					class="bn-pf-cover__edit"
					data-wp-on--click="actions.pickHeroCover"
					aria-label="<?php esc_attr_e( 'Edit cover photo', 'buddynext' ); ?>">
					<?php buddynext_icon( 'edit' ); ?>
					<span><?php esc_html_e( 'Edit cover', 'buddynext' ); ?></span>
				</button>
			</div>
		<?php endif; ?>
	</div>

	<div class="bn-sh-hero__head">
		<?php
		// Resolve emblem content. If the space has an avatar_url, render
		// the image. Otherwise prefer the category icon. If neither is
		// available, fall back to the first letter of the space name so
		// the emblem slot is never visually empty.
		$bn_sh_emblem = '';
		if ( ! empty( $bn_space->avatar_url ) ) {
			$bn_sh_emblem = sprintf(
				'<img src="%s" alt="" loading="lazy">',
				esc_url( $bn_space->avatar_url )
			);
		} elseif ( ! empty( $bn_space->category_slug ) ) {
			$bn_sh_emblem = wp_kses(
				bn_space_category_icon( $bn_space->category_slug ?? '' ),
				\BuddyNext\Core\IconService::allowed_tags()
			);
		} else {
			$bn_sh_emblem = sprintf(
				'<span class="bn-sh-hero__emblem-letter">%s</span>',
				esc_html( \BuddyNext\Support\Text::upper( mb_substr( (string) $bn_space->name, 0, 1 ) ) )
			);
		}
		?>
		<div class="bn-sh-hero__emblem" aria-hidden="true">
			<?php echo $bn_sh_emblem; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- branches above each escape their content. ?>
		</div>

		<div class="bn-sh-hero__info">
			<h1 class="bn-sh-hero__name"
				aria-label="<?php echo esc_attr( sprintf( '%s (%s)', $bn_space->name, $bn_is_archived ? $bn_privacy_label . ', ' . __( 'Archived', 'buddynext' ) : $bn_privacy_label ) ); ?>"
			><?php echo esc_html( $bn_space->name ); ?><span class="bn-badge" data-tone="<?php echo esc_attr( $bn_privacy_tone ); ?>"><?php echo esc_html( $bn_privacy_label ); ?></span>
			<?php if ( $bn_is_archived ) : ?>
				<span class="bn-badge" data-tone="warn"><?php esc_html_e( 'Archived', 'buddynext' ); ?></span>
			<?php endif; ?>
		</h1>
			<?php
			// Breadcrumb — only on a sub-space, giving the parent context a member
			// expects (Slack/Notion-style "Parent > This space"). Placed BELOW the
			// title so the title sits at the same position as on a root space (no
			// vertical drift). parent_summary() is viewer-scoped, so a secret parent
			// the viewer cannot see resolves to null and the crumb is omitted.
			$bn_sh_parent = ! empty( $bn_space->parent_id )
				? ( new \BuddyNext\Spaces\SpaceService() )->parent_summary( (int) $bn_space->parent_id, get_current_user_id() )
				: null;
			if ( is_array( $bn_sh_parent ) && ! empty( $bn_sh_parent['slug'] ) ) :
				?>
				<nav class="bn-sh-hero__breadcrumb" aria-label="<?php esc_attr_e( 'Breadcrumb', 'buddynext' ); ?>">
					<a class="bn-sh-hero__crumb" href="<?php echo esc_url( buddynext_space_url( (string) $bn_sh_parent['slug'] ) ); ?>">
						<?php echo esc_html( (string) $bn_sh_parent['name'] ); ?>
					</a>
					<span class="bn-sh-hero__crumb-sep" aria-hidden="true"><?php buddynext_icon( 'chevron-right' ); ?></span>
					<span class="bn-sh-hero__crumb bn-sh-hero__crumb--current" aria-current="page">
						<?php echo esc_html( (string) $bn_space->name ); ?>
					</span>
				</nav>
			<?php endif; ?>
			<?php if ( ! empty( $bn_space->category_name ) ) : ?>
				<div class="bn-sh-hero__handle">
					<?php buddynext_icon( 'hash' ); ?>
					<?php echo esc_html( $bn_space->category_name ); ?>
				</div>
			<?php endif; ?>
		</div>

		<div class="bn-sh-hero__actions" data-space-id="<?php echo esc_attr( (string) $bn_space_id ); ?>">
			<?php if ( $bn_is_guest && $bn_is_archived ) : ?>
				<?php // An archived space takes no new members, so there is nothing to log in to join. ?>
			<?php elseif ( $bn_is_guest ) : ?>
				<a
					href="<?php echo esc_url( PageRouter::login_url( buddynext_space_url( $bn_space->slug ) ) ); ?>"
					class="bn-btn"
					data-variant="primary"
					data-size="sm"
				><?php esc_html_e( 'Log in to join', 'buddynext' ); ?></a>
			<?php elseif ( $bn_is_member ) : ?>
				<div class="bn-sh-notif" data-bn-notif-popover>
					<button
						type="button"
						class="bn-btn"
						data-variant="ghost"
						data-size="sm"
						aria-haspopup="listbox"
						aria-expanded="false"
						aria-label="<?php esc_attr_e( 'Notification preferences', 'buddynext' ); ?>"
						data-bn-notif-trigger
						data-wp-on--click="actions.toggleNotifPopover"
					><?php buddynext_icon( 'bell' ); ?></button>
					<ul class="bn-sh-notif__list" role="listbox" hidden data-bn-notif-list>
						<?php
						$bn_notif_options = array(
							'all'           => __( 'All activity', 'buddynext' ),
							'mentions_only' => __( 'Mentions only', 'buddynext' ),
							'none'          => __( 'None', 'buddynext' ),
						);
						foreach ( $bn_notif_options as $bn_pref_val => $bn_pref_label ) :
							?>
							<li>
								<button
									type="button"
									class="bn-sh-notif__option"
									role="option"
									aria-selected="<?php echo ( $bn_notif_pref === $bn_pref_val ) ? 'true' : 'false'; ?>"
									data-bn-notif-pref="<?php echo esc_attr( $bn_pref_val ); ?>"
									data-wp-on--click="actions.setNotificationPref"
								><?php echo esc_html( $bn_pref_label ); ?></button>
							</li>
						<?php endforeach; ?>
					</ul>
				</div>
			<?php endif; ?>

			<?php if ( $bn_is_guest ) : ?>
				<?php // Guests already get the "Log in to join" CTA from the first chain above; show no join/request action here, otherwise both buttons render at once. ?>

			<?php elseif ( $bn_can_manage || $bn_is_member ) : ?>
				<?php if ( $bn_can_invite ) : ?>
				<button
					type="button"
					class="bn-btn"
					data-variant="secondary"
					data-size="sm"
					data-wp-on--click="actions.openInviteModal"
				><?php buddynext_icon( 'user-plus' ); ?> <?php esc_html_e( 'Invite', 'buddynext' ); ?></button>
				<?php endif; ?>
				<?php if ( $bn_can_manage ) : ?>
				<a
					href="<?php echo esc_url( buddynext_space_settings_url( $bn_space->slug ) ); ?>"
					class="bn-btn"
					data-variant="secondary"
					data-size="sm"
				><?php buddynext_icon( 'settings' ); ?> <?php esc_html_e( 'Settings', 'buddynext' ); ?></a>
					<?php // The space admin page (stats + shortcuts) had no way in; same audience as Settings. ?>
				<a
					href="<?php echo esc_url( buddynext_space_admin_url( $bn_space->slug ) ); ?>"
					class="bn-btn"
					data-variant="secondary"
					data-size="sm"
				><?php buddynext_icon( 'shield' ); ?> <?php esc_html_e( 'Admin', 'buddynext' ); ?></a>
				<?php endif; ?>
				<?php if ( $bn_can_leave ) : ?>
				<button
					class="bn-btn"
					data-variant="secondary"
					data-size="sm"
					data-current-state="joined"
					data-wp-on--click="actions.leaveSpace"
					aria-label="<?php esc_attr_e( 'Joined - click to leave', 'buddynext' ); ?>"
				><?php buddynext_icon( 'check' ); ?> <?php esc_html_e( 'Joined', 'buddynext' ); ?></button>
				<?php endif; ?>

			<?php elseif ( $bn_is_pending ) : ?>
				<button
					class="bn-btn"
					data-variant="secondary"
					data-size="sm"
					data-current-state="pending"
					data-wp-on--click="actions.cancelJoinRequest"
				><?php esc_html_e( 'Request pending', 'buddynext' ); ?></button>

			<?php elseif ( $bn_is_invited ) : ?>
				<?php // Invited: the invitation banner on the space home owns Accept/Decline, so the hero shows no join CTA. ?>

			<?php elseif ( ! buddynext_service( 'space_members' )->can_join( $bn_space, get_current_user_id() ) ) : ?>
				<?php
				// The gate refuses this member, so NEITHER join CTA belongs here — the
				// paywall beside it is the call to action.
				//
				// can_join() runs the buddynext_can_join_space filter, which is the
				// plan gate and not the open/private distinction: a plain private
				// space answers true and still reaches "Request to join" below. It is
				// false only when something will actually refuse the attempt.
				//
				// Checking it on the 'open' branch alone was not enough. A plan-gated
				// OPEN space failed that test and fell through to the else, so the
				// member was offered "Request to join" instead — a second wrong button
				// in place of the first, and one that also describes the space as
				// private when it is open.
				?>

			<?php elseif ( \BuddyNext\Spaces\SpaceVisibility::is_unlocked_via_invite( (int) ( $bn_space->id ?? 0 ) ) ) : ?>
				<?php
				// A valid shareable invite link opened this space: the owner chose to
				// let link-holders in directly, so show "Join" wired to joinSpace
				// (which forwards the ?invite= token) regardless of type — no approval
				// step, even on a private or secret space. The paywall gate above still
				// runs first, so a paid space is not bypassed.
				?>
				<button
					class="bn-btn"
					data-variant="primary"
					data-size="sm"
					data-current-state="join"
					data-wp-on--click="actions.joinSpace"
				><?php esc_html_e( 'Join', 'buddynext' ); ?></button>

			<?php elseif ( 'invite' === \BuddyNext\Spaces\SpaceTypeRegistry::instance()->join_method( (string) $bn_space->type ) ) : ?>
				<?php // Invite-only: no join request; members get in by invitation (as on the directory card). ?>

			<?php elseif ( 'direct' === \BuddyNext\Spaces\SpaceTypeRegistry::instance()->join_method( (string) $bn_space->type ) ) : ?>
				<button
					class="bn-btn"
					data-variant="primary"
					data-size="sm"
					data-current-state="join"
					data-wp-on--click="actions.joinSpace"
				><?php esc_html_e( 'Join', 'buddynext' ); ?></button>

			<?php else : ?>
				<button
					class="bn-btn"
					data-variant="primary"
					data-size="sm"
					data-current-state="request"
					data-wp-on--click="actions.requestJoin"
				><?php esc_html_e( 'Request to join', 'buddynext' ); ?></button>
			<?php endif; ?>

			<?php if ( ! $bn_is_guest && ! $bn_can_manage && buddynext_can( get_current_user_id(), 'buddynext-moderation/report' ) ) : ?>
				<?php $bn_sh_reported = buddynext_service( 'moderation' )->user_has_reported( get_current_user_id(), 'space', $bn_space_id ); ?>
				<span class="bn-report-slot" data-bn-report-slot>
					<button
						type="button"
						class="bn-btn"
						data-variant="ghost"
						data-size="sm"
						data-bn-report
						data-wp-on--click="actions.reportSpace"
						aria-label="<?php esc_attr_e( 'Report this space', 'buddynext' ); ?>"
						<?php echo $bn_sh_reported ? 'hidden' : ''; ?>
					><?php buddynext_icon( 'flag' ); ?> <?php esc_html_e( 'Report', 'buddynext' ); ?></button>
					<span
						class="bn-reported-label"
						data-bn-reported
						aria-label="<?php esc_attr_e( 'You reported this space', 'buddynext' ); ?>"
						<?php echo $bn_sh_reported ? '' : 'hidden'; ?>
					><?php buddynext_icon( 'check' ); ?> <?php esc_html_e( 'Reported', 'buddynext' ); ?></span>
				</span>
			<?php endif; ?>
		</div>
	</div>

	<?php
	// Arrived on a revoked, expired or used-up invite link: say so, or the
	// ordinary join button reads as a rejection. Same line for every reason.
	if ( ! $bn_is_member && ! $bn_can_manage && \BuddyNext\Spaces\SpaceInviteLinkService::dead_link_for( $bn_space_id ) ) :
		/**
		 * Filters the notice shown on a space opened through a dead invite link.
		 *
		 * Return an empty string to show nothing.
		 *
		 * @since 1.2.2
		 *
		 * @param string $notice   Notice text.
		 * @param int    $space_id Space ID.
		 */
		$bn_dead_invite_notice = (string) apply_filters( 'buddynext_invite_link_dead_notice', __( 'This invite link is no longer valid. Ask the space for a new one.', 'buddynext' ), $bn_space_id );
		if ( '' !== $bn_dead_invite_notice ) :
			?>
		<p class="bn-sh-hero__notice" role="status">
			<?php buddynext_icon( 'info' ); ?>
			<span><?php echo esc_html( $bn_dead_invite_notice ); ?></span>
		</p>
			<?php
		endif;
	endif;

	buddynext_get_template(
		'parts/space-stats-strip.php',
		array(
			'stats'    => (array) $args['stats'],
			'space_id' => $bn_space_id,
		)
	);

	buddynext_get_template(
		'parts/nav-bar.php',
		array(
			'items'         => (array) $args['nav_items'],
			'active'        => (string) $args['active_tab'],
			'tablist_label' => __( 'Space sections', 'buddynext' ),
		)
	);
	?>
</section>

<?php if ( $bn_can_invite ) : ?>
	<?php
	/*
	 * Invite-member modal. The hero "Invite" button dispatches
	 * actions.openInviteModal -> openSpaceModal('invite-member'), which needs a
	 * [data-bn-modal="invite-member"] element on the page or it silently no-ops.
	 * Owner/mod-only, matching the button's own gate above. Submits to
	 * POST /buddynext/v1/spaces/{id}/invite with a username/email identifier,
	 * mirroring the settings-panel invite form.
	 */
	?>
	<div
		class="bn-modal-backdrop"
		role="dialog"
		aria-modal="true"
		aria-labelledby="bn-invite-member-title"
		hidden
		data-bn-modal="invite-member"
		data-bn-space-id="<?php echo esc_attr( (string) $bn_space_id ); ?>"
	>
		<div class="bn-modal__panel" data-size="sm">
			<header class="bn-modal__head">
				<h2 class="bn-modal__title" id="bn-invite-member-title">
					<?php esc_html_e( 'Invite a member', 'buddynext' ); ?>
				</h2>
				<button
					type="button"
					class="bn-modal__close"
					aria-label="<?php esc_attr_e( 'Close', 'buddynext' ); ?>"
					data-bn-modal-close
				><?php buddynext_icon( 'x' ); ?></button>
			</header>

			<div class="bn-modal__body">
				<p><?php esc_html_e( 'Enter a member\'s @handle or an email address to invite them to this space.', 'buddynext' ); ?></p>
				<label class="bn-sr-only" for="bn-invite-identifier">
					<?php esc_html_e( '@handle or email address', 'buddynext' ); ?>
				</label>
				<input
					type="text"
					id="bn-invite-identifier"
					class="bn-input"
					autocomplete="off"
					placeholder="<?php esc_attr_e( '@handle or email address', 'buddynext' ); ?>"
					data-bn-invite-identifier
					data-wp-on--keydown="actions.inviteMemberKeydown"
				>
				<p class="bn-modal__error" data-bn-invite-error hidden></p>
			</div>

			<div class="bn-modal__foot">
				<button
					type="button"
					class="bn-btn"
					data-variant="ghost"
					data-size="md"
					data-bn-modal-close
				><?php esc_html_e( 'Cancel', 'buddynext' ); ?></button>
				<button
					type="button"
					class="bn-btn"
					data-variant="primary"
					data-size="md"
					data-bn-invite-submit
					data-wp-on--click="actions.inviteMember"
				><?php esc_html_e( 'Send invite', 'buddynext' ); ?></button>
			</div>
		</div>
	</div>
<?php endif; ?>
<?php
do_action( 'buddynext_part_space_hero_after', $args );
