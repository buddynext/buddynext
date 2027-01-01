<?php
/**
 * BuddyNext template part: member-card.
 *
 * Renders a single member card row (avatar, name, handle, type badge, bio,
 * mutual-connection count, and the per-card action cluster — Follow,
 * 5-state Connect, Message, kebab menu with Mute / Block / Report). The
 * card is the high-value reusable unit shared by the member directory,
 * search results, and space-members panels.
 *
 * Used by: templates/directory/members.php (directory grid),
 *          future search-results-members + space-members panels.
 *
 * @package BuddyNext
 *
 * @var WP_User|object $member             Required. User object (must expose ID, display_name, user_login).
 * @var int            $viewer_id          Optional. Currently-viewing user ID. Default 0.
 * @var bool           $is_following       Optional. Whether viewer follows the member. Default false.
 * @var array|null     $social             Optional. This member's PrivacyService::social_state_for() row. Resolved here when absent.
 * @var string         $connection_state   Optional. One of none|pending-sent|pending-received|accepted. Default 'none'.
 * @var string         $connection_status  Optional. Raw status (none|pending|accepted) used for Message link. Default 'none'.
 * @var bool           $is_muted           Optional. Whether viewer mutes the member. Default false.
 * @var int            $mutual_count       Optional. Mutual-connection count. Default 0.
 * @var array          $mutual_avatars     Optional. Up to ~3 mutual descriptors [ 'name', 'avatar_url' ] for the pile. Default [].
 * @var string         $presence           Optional. 'online' or 'offline'. Default 'offline'.
 * @var string         $member_type_label  Optional. Member-type display name. Default ''.
 * @var string         $member_type_color  Optional. Owner-configured badge background. Default ''.
 * @var string         $member_type_text_color Optional. Owner-configured badge text colour. Default ''.
 * @var string         $avatar_tone        Optional. Avatar tone slot. Default 'accent'.
 * @var string         $headline           Optional. Headline the viewer may read. Default ''.
 * @var string         $bio                Optional. Bio the viewer may read. Default ''.
 * @var string         $profile_url        Optional. Profile permalink. Default ''.
 * @var string         $avatar_url         Optional. Avatar URL. Default ''.
 * @var string         $initials           Optional. Initials fallback. Default ''.
 * @var string         $messages_url       Optional. Pre-built per-member messages URL. Default ''.
 * @var array          $classes            Optional. Extra CSS classes appended to `.bn-md-card`.
 * @var bool           $compact            Optional. Drop the cover band for narrow columns. Default false.
 * @var bool           $show_actions       Optional. Render the social action cluster (Follow / Connect).
 *                                         Navigation - View profile, Edit profile - is never suppressed,
 *                                         so a card is never a dead end. Default true.
 * @var bool           $show_stats         Optional. Render the mutual-connections line. Default true.
 *
 * Fires:
 *   - do_action( 'buddynext_part_member_card_before', $args )
 *   - do_action( 'buddynext_part_member_card_after',  $args )
 *
 * Filters:
 *   - apply_filters( 'buddynext_part_member_card_args',    array $args )
 *   - apply_filters( 'buddynext_part_member_card_classes', array $classes, array $args )
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

$args = array(
	'member'                 => isset( $member ) ? $member : null,
	'viewer_id'              => isset( $viewer_id ) ? (int) $viewer_id : 0,
	'is_following'           => isset( $is_following ) ? (bool) $is_following : false,
	'social'                 => isset( $social ) && is_array( $social ) ? $social : null,
	'connection_state'       => isset( $connection_state ) ? (string) $connection_state : 'none',
	'connection_status'      => isset( $connection_status ) ? (string) $connection_status : 'none',
	'is_muted'               => isset( $is_muted ) ? (bool) $is_muted : false,
	'has_reported'           => isset( $has_reported ) ? (bool) $has_reported : null,
	'mutual_count'           => isset( $mutual_count ) ? (int) $mutual_count : 0,
	'mutual_avatars'         => isset( $mutual_avatars ) && is_array( $mutual_avatars ) ? $mutual_avatars : array(),
	'degree'                 => isset( $degree ) ? (int) $degree : 0,
	'presence'               => isset( $presence ) ? (string) $presence : 'offline',
	'member_type_label'      => isset( $member_type_label ) ? (string) $member_type_label : '',
	'member_type_color'      => isset( $member_type_color ) ? (string) $member_type_color : '',
	'member_type_text_color' => isset( $member_type_text_color ) ? (string) $member_type_text_color : '',
	'member_type_icon'       => isset( $member_type_icon ) ? (string) $member_type_icon : '',
	'avatar_tone'            => isset( $avatar_tone ) ? (string) $avatar_tone : 'accent',
	'headline'               => isset( $headline ) ? (string) $headline : '',
	'bio'                    => isset( $bio ) ? (string) $bio : '',
	'profile_url'            => isset( $profile_url ) ? (string) $profile_url : '',
	'cover_url'              => isset( $cover_url ) ? (string) $cover_url : '',
	'avatar_url'             => isset( $avatar_url ) ? (string) $avatar_url : '',
	'initials'               => isset( $initials ) ? (string) $initials : '',
	'messages_url'           => isset( $messages_url ) ? (string) $messages_url : '',
	'classes'                => isset( $classes ) ? (array) $classes : array(),
	// Presentation knobs. All three default to the directory's card, so every
	// existing caller is unchanged; the featured-member block is the only one
	// that sets them.
	'compact'                => ! empty( $compact ),
	'show_actions'           => ! isset( $show_actions ) || (bool) $show_actions,
	'show_stats'             => ! isset( $show_stats ) || (bool) $show_stats,
);

/** Sanitized partial arguments. @var array<string,mixed> $args */
$args = (array) apply_filters( 'buddynext_part_member_card_args', $args );

if ( null === $args['member'] || ! isset( $args['member']->ID ) ) {
	return;
}

$bn_classes = array_merge( array( 'bn-card', 'bn-md-card' ), array_filter( (array) $args['classes'], 'is_string' ) );
/** Computed root-class list. @var array<int,string> $bn_classes */
$bn_classes = (array) apply_filters( 'buddynext_part_member_card_classes', $bn_classes, $args );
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

$bn_member       = $args['member'];
$bn_member_id    = (int) $bn_member->ID;
$bn_display_name = (string) $bn_member->display_name;
// Public @handle: bn_profile_slug ?: user_nicename. NEVER user_login (a credential).
$bn_member_handle = \BuddyNext\Core\PageRouter::member_handle( $bn_member_id );
$bn_viewer_id     = (int) $args['viewer_id'];
$bn_is_following  = (bool) $args['is_following'];
$bn_md_compact    = (bool) $args['compact'];
$bn_md_actions    = (bool) $args['show_actions'];
$bn_md_stats      = (bool) $args['show_stats'];
$bn_conn_state    = (string) $args['connection_state'];
$bn_conn_status   = (string) $args['connection_status'];
$bn_is_muted      = (bool) $args['is_muted'];
// The directory grid primes the reported map once per page; other callers ask per card (cached).
$bn_md_reported = null !== $args['has_reported']
	? (bool) $args['has_reported']
	: ( $bn_viewer_id > 0 && buddynext_service( 'moderation' )->user_has_reported( $bn_viewer_id, 'user', $bn_member_id ) );
$bn_mutual      = (int) $args['mutual_count'];
// Presence is hidden from visitors who are not signed in, so for them there is no
// dot and no "(Offline)" text at all: saying "Offline" about a member who is online
// is a false statement, not a hidden one. PresenceService owns who may see it; a member
// who hides their status still sees it on their own card.
$bn_presence_attr = \BuddyNext\Realtime\PresenceService::visible_to_viewer( get_current_user_id() ) || \BuddyNext\Realtime\PresenceService::can_see( get_current_user_id(), $bn_member_id ) ? (string) $args['presence'] : '';
$bn_type_label    = (string) $args['member_type_label'];
$bn_type_color    = (string) $args['member_type_color'];
$bn_type_text     = (string) $args['member_type_text_color'];
// Inline, exactly as profile-hero.php does. data-tone="accent" alone loses the
// owner's colour pair to var(--bn-accent-700), which is a DARK ink - so a badge
// configured dark-on-white rendered dark-on-light and could not be read.
// The saved text colour is kept when it reads well on the badge colour.
$bn_type_text   = '' !== $bn_type_color ? buddynext_readable_text_color( $bn_type_color, $bn_type_text ) : $bn_type_text;
$bn_type_style  = ( '' !== $bn_type_color && '' !== $bn_type_text )
	? sprintf( ' style="background:%s;color:%s;"', esc_attr( $bn_type_color ), esc_attr( $bn_type_text ) )
	: '';
$bn_type_icon   = \BuddyNext\MemberTypes\MemberTypeService::render_icon_svg( (string) $args['member_type_icon'] );
$bn_avatar_tone = (string) $args['avatar_tone'];
$bn_bio         = (string) $args['bio'];
$bn_profile_url = (string) $args['profile_url'];
$bn_cover_url   = (string) $args['cover_url'];

// Follow, connect and plan state: one answer, the same GET /members ships to the
// JS-built card. The grid resolves it for the whole page; a lone card asks for itself.
$bn_social         = is_array( $args['social'] )
	? $args['social']
	: buddynext_service( 'privacy' )->social_state_for( $bn_viewer_id, array( $bn_member_id ) )[ $bn_member_id ];
$bn_is_pending     = (bool) $bn_social['is_pending'];
$bn_can_follow     = (bool) $bn_social['can_follow'];
$bn_can_connect    = (bool) $bn_social['can_connect'];
$bn_follow_state   = $bn_is_pending ? 'pending' : ( $bn_is_following ? 'following' : 'unfollowed' );
$bn_follow_variant = 'unfollowed' === $bn_follow_state ? 'primary' : 'secondary';
$bn_avatar_url     = (string) $args['avatar_url'];

// Cover tone — same brand-safe blue→green→warm gradient set the space cards
// use. Deterministic per member; filterable so a site can force a uniform
// cover or its own scheme later. The member's uploaded cover image overrides.
$bn_card_tones = \BuddyNext\Profile\AvatarService::IDENTITY_TONES;
$bn_card_tone  = $bn_card_tones[ $bn_member_id % count( $bn_card_tones ) ];
/**
 * Filter the member-card cover tone (sky|cyan|emerald|lime|amber|coral).
 *
 * @param string $tone      Deterministic default tone.
 * @param int    $member_id Member ID.
 */
$bn_card_tone     = (string) apply_filters( 'buddynext_member_card_cover_tone', $bn_card_tone, $bn_member_id );
$bn_initials_text = (string) $args['initials'];
$bn_messages_url  = (string) $args['messages_url'];

$bn_card_ctx = wp_json_encode(
	array(
		'userId'        => $bn_member_id,
		'displayName'   => $bn_display_name,
		'handle'        => $bn_member_handle,
		'isFollowing'   => $bn_is_following,
		'followPending' => $bn_is_pending,
		'connection'    => $bn_conn_state,
		'menuOpen'      => false,
		'isMuted'       => $bn_is_muted,
	)
);
if ( false === $bn_card_ctx ) {
	$bn_card_ctx = '{}';
}

do_action( 'buddynext_part_member_card_before', $args );
?>
<article
	class="<?php echo esc_attr( $bn_class ); ?>"
	data-interactive
	role="listitem"
	data-wp-key="member-<?php echo absint( $bn_member_id ); ?>"
	data-user-id="<?php echo esc_attr( (string) $bn_member_id ); ?>"
	data-size="<?php echo $bn_md_compact ? 'compact' : 'full'; ?>"
	data-wp-context="<?php echo esc_attr( (string) $bn_card_ctx ); ?>"
	data-wp-on-document--click="actions.closeCardMenuOnOutside"
>

	<?php // Secondary actions — kebab menu pinned top-right (Message / Mute / Block / Report). ?>
	<?php if ( $bn_social['may_interact'] ) : ?>
		<div class="bn-md-card__menu-wrap">
			<button
				type="button"
				class="bn-md-card__menu"
				aria-label="<?php echo esc_attr( sprintf( /* translators: %s: name of the item the actions apply to. */ __( 'More actions for %s', 'buddynext' ), $bn_display_name ) ); ?>"
				aria-haspopup="true"
				aria-expanded="false"
				data-wp-on--click="actions.toggleCardMenu"
				data-wp-bind--aria-expanded="state.cardMenuExpanded"
			><?php buddynext_icon( 'more-horizontal' ); ?></button>
			<div
				class="bn-md-card__menu-pop"
				role="menu"
				data-wp-bind--hidden="!state.cardMenuOpen"
				hidden
			>
				<?php if ( 'accepted' === $bn_conn_status && '' !== $bn_messages_url && \BuddyNext\Messages\MessagesData::entry_enabled() ) : ?>
					<a
						class="bn-md-card__menu-item"
						role="menuitem"
						href="<?php echo esc_url( $bn_messages_url ); ?>"
					><?php esc_html_e( 'Message', 'buddynext' ); ?></a>
				<?php endif; ?>
				<button
					type="button"
					class="bn-md-card__menu-item"
					role="menuitem"
					data-wp-on--click="actions.toggleMute"
					data-wp-text="state.cardMuteLabel"
				><?php echo esc_html( $bn_is_muted ? __( 'Unmute', 'buddynext' ) : __( 'Mute', 'buddynext' ) ); ?></button>
				<button
					type="button"
					class="bn-md-card__menu-item bn-md-card__menu-item--danger"
					role="menuitem"
					data-wp-on--click="actions.openBlock"
				><?php esc_html_e( 'Block', 'buddynext' ); ?></button>
				<?php if ( ! empty( $bn_social['can_report'] ) ) : ?>
				<span class="bn-report-slot" data-bn-report-slot role="none">
					<button
						type="button"
						class="bn-md-card__menu-item"
						role="menuitem"
						data-bn-report
						data-wp-on--click="actions.openReport"
						<?php echo $bn_md_reported ? 'hidden' : ''; ?>
					><?php esc_html_e( 'Report', 'buddynext' ); ?></button>
					<span
						class="bn-md-card__menu-item bn-md-card__menu-item--reported"
						role="menuitem"
						aria-disabled="true"
						aria-label="<?php esc_attr_e( 'You reported this member', 'buddynext' ); ?>"
						data-bn-reported
						<?php echo $bn_md_reported ? '' : 'hidden'; ?>
					><?php buddynext_icon( 'check' ); ?> <?php esc_html_e( 'Reported', 'buddynext' ); ?></span>
				</span>
				<?php endif; ?>
			</div>
		</div>
	<?php endif; ?>

	<?php if ( ! $bn_md_compact ) : ?>
	<div class="bn-md-card__cover" data-tone="<?php echo esc_attr( $bn_card_tone ); ?>"<?php echo '' !== $bn_cover_url ? ' style="background-image:url(\'' . esc_url( $bn_cover_url ) . '\')"' : ''; ?> aria-hidden="true"></div>
	<?php endif; ?>

	<a href="<?php echo esc_url( $bn_profile_url ); ?>" class="bn-md-card__avatar-link" tabindex="-1" aria-hidden="true">
		<span
			class="bn-avatar bn-md-card__avatar"
			data-size="xl"
			<?php echo '' !== $bn_presence_attr ? 'data-presence="' . esc_attr( $bn_presence_attr ) . '"' : ''; ?>
			data-tone="<?php echo esc_attr( $bn_avatar_tone ); ?>"
		>
			<?php if ( '' !== $bn_avatar_url ) : ?>
				<img
					src="<?php echo esc_url( $bn_avatar_url ); ?>"
					alt=""
					width="72"
					height="72"
					loading="lazy"
					decoding="async"
				>
			<?php else : ?>
				<?php echo esc_html( $bn_initials_text ); ?>
			<?php endif; ?>
			<?php
			$bn_md_avatar_overlay = buddynext_kses_filtered_html( (string) apply_filters( 'buddynext_avatar_overlay_html', '', $bn_member_id, 'xl' ) );
			if ( '' !== $bn_md_avatar_overlay ) {
				echo $bn_md_avatar_overlay; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- sanitized by buddynext_kses_filtered_html().
			}
			?>
		</span>
	</a>

	<div class="bn-md-card__body">

	<?php // Identity group: `display:contents` in grid (no layout effect), a flex column in list view. ?>
	<div class="bn-md-card__identity">
		<h3 class="bn-md-card__name">
			<a href="<?php echo esc_url( $bn_profile_url ); ?>">
				<?php echo esc_html( $bn_display_name ); ?><?php buddynext_presence_text( $bn_presence_attr ); ?>
			</a>
			<?php
			$bn_md_degree = (int) $args['degree'];
			if ( $bn_md_degree > 0 && $bn_md_degree <= 2 ) :
				$bn_md_degree_label = 1 === $bn_md_degree ? __( '1st', 'buddynext' ) : __( '2nd', 'buddynext' );
				?>
				<span class="bn-md-card__degree" data-degree="<?php echo esc_attr( (string) $bn_md_degree ); ?>"><?php echo esc_html( $bn_md_degree_label ); ?></span>
			<?php endif; ?>
		</h3>

		<p class="bn-md-card__handle"><bdi dir="ltr">@<?php echo esc_html( $bn_member_handle ); ?></bdi></p>

		<?php
		// Profession/headline tagline — the single most identifying line on a
		// member card (who this person is), mirroring the profile hero, so directory
		// browsing isn't a wall of names with no context. Resolved by the caller
		// (ProfileService::card_identity_for) so it honours the member's visibility.
		$bn_md_headline = (string) $args['headline'];
		if ( '' !== $bn_md_headline ) :
			?>
			<p class="bn-md-card__headline"><?php echo esc_html( $bn_md_headline ); ?></p>
		<?php endif; ?>
	</div>

	<?php
	// Third arg is a small, CONSISTENT context array — the same shape the space
	// roster passes — not this template's raw $args. The two surfaces used to pass
	// different shapes ($args here, the member row there), so a listener written to
	// the documented signature broke on one of them (card 10264294920).
	$bn_md_meta = buddynext_kses_filtered_html( (string) apply_filters( 'buddynext_member_card_meta_html', '', $bn_member_id, array( 'context' => 'member_directory' ) ) );
	if ( '' !== $bn_md_meta ) :
		?>
		<div class="bn-md-card__meta-overlay"><?php echo $bn_md_meta; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- sanitized by buddynext_kses_filtered_html(). ?></div>
		<?php
	endif;
	?>

	<?php if ( '' !== $bn_type_label ) : ?>
		<span class="bn-badge bn-md-card__type" data-tone="accent"<?php echo $bn_type_style; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- both values esc_attr()-escaped above. ?>>
			<?php if ( '' !== $bn_type_icon ) : ?>
				<span class="bn-type-badge__icon" aria-hidden="true"><?php echo $bn_type_icon; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- wp_kses-sanitized by MemberTypeService::render_icon_svg(). ?></span>
			<?php endif; ?>
			<?php echo esc_html( $bn_type_label ); ?>
		</span>
	<?php endif; ?>

	<?php
	// Show the bio only where it adds something the headline didn't already say.
	//
	// The old test was strcasecmp() - exact equality - which catches a bio that is
	// IDENTICAL to the headline and misses the case people actually produce: a
	// headline, and then a bio that opens with that same sentence and carries on.
	// The card rendered "Trail runner, data scientist, plant collector" and
	// directly beneath it "Trail runner, data scientist, plant collector. Data
	// Scientist at ...".
	//
	// Hiding the whole bio in that case would throw away the part that IS new, so
	// the repeated opening is trimmed instead and the remainder shown. If nothing
	// meaningful survives the trim, nothing is rendered.
	$bn_bio_shown = \BuddyNext\Profile\MemberDirectoryService::bio_beyond_headline( $bn_bio, $bn_md_headline );

	if ( '' !== $bn_bio_shown ) :
		?>
		<p class="bn-md-card__bio"><?php echo esc_html( wp_trim_words( $bn_bio_shown, 18 ) ); ?></p>
	<?php endif; ?>

	<?php
	if ( $bn_md_stats && $bn_mutual > 0 ) :
		$bn_mutual_avatars = array_slice(
			array_filter( (array) $args['mutual_avatars'], 'is_array' ),
			0,
			3
		);
		?>
		<p class="bn-md-card__mutual">
			<?php if ( ! empty( $bn_mutual_avatars ) ) : ?>
				<span class="bn-md-card__mutual-pile" aria-hidden="true">
					<?php foreach ( $bn_mutual_avatars as $bn_mu ) : ?>
						<?php
						$bn_mu_avatar = isset( $bn_mu['avatar_url'] ) ? (string) $bn_mu['avatar_url'] : '';
						$bn_mu_name   = isset( $bn_mu['name'] ) ? (string) $bn_mu['name'] : '';
						if ( '' === $bn_mu_avatar ) {
							continue;
						}
						?>
						<img
							class="bn-md-card__mutual-pile-avatar"
							src="<?php echo esc_url( $bn_mu_avatar ); ?>"
							alt=""
							title="<?php echo esc_attr( $bn_mu_name ); ?>"
							width="20"
							height="20"
							loading="lazy"
						>
					<?php endforeach; ?>
				</span>
			<?php endif; ?>
			<span class="bn-md-card__mutual-text">
				<?php
				echo esc_html(
					sprintf(
						/* translators: %d: number of mutual connections */
						_n( '%d mutual connection', '%d mutual connections', $bn_mutual, 'buddynext' ),
						$bn_mutual
					)
				);
				?>
			</span>
		</p>
	<?php endif; ?>

	<div class="bn-md-card__actions">
		<?php if ( 0 === $bn_viewer_id ) : ?>
			<?php
			// Viewing a profile is navigation, not an action — link straight to it,
			// the same as the members-showcase block and the logged-in "actions off"
			// branch below. A guest only ever reaches this card on a public community;
			// when the owner turns on private-community mode (buddynext_private_community),
			// PageRouter redirects the guest to login before any hub renders, so a
			// per-card sign-in detour here was both redundant and inconsistent with the
			// profile being openly viewable by URL on a public site. Follow / Connect /
			// Message — the real actions — still route to login on their own.
			?>
			<a
				class="bn-btn"
				data-variant="primary"
				data-size="sm"
				href="<?php echo esc_url( $bn_profile_url ); ?>"
			>
				<?php esc_html_e( 'View profile', 'buddynext' ); ?>
			</a>
		<?php elseif ( $bn_viewer_id === $bn_member_id ) : ?>
			<a
				class="bn-btn"
				data-variant="secondary"
				data-size="sm"
				href="<?php echo esc_url( \BuddyNext\Core\PageRouter::edit_profile_url( $bn_member_id ) ); ?>"
			>
				<?php esc_html_e( 'Edit profile', 'buddynext' ); ?>
			</a>
		<?php elseif ( ! $bn_md_actions || ! $bn_social['may_interact'] ) : ?>
			<?php
			// Social actions turned off by the caller, or a viewer who may not write — but navigation is not an
			// action, and a card with no way through is the dead end the spec's
			// guest rule exists to prevent. Same affordance a logged-out visitor
			// gets, without the sign-in detour.
			?>
			<a
				class="bn-btn"
				data-variant="secondary"
				data-size="sm"
				href="<?php echo esc_url( $bn_profile_url ); ?>"
			>
				<?php esc_html_e( 'View profile', 'buddynext' ); ?>
			</a>
		<?php else : ?>
			<?php if ( $bn_can_follow || ( ( $bn_is_following || $bn_is_pending ) && ! empty( $bn_social['can_unfollow'] ) ) ) : ?>
				<?php
				// data-variant and data-state are ALSO printed server-side, matching
				// what state.cardFollowVariant / cardFollowState compute. The bindings
				// below still own them once the store hydrates - this is the value the
				// button carries before that, and on any surface where the members
				// store never loads at all.
				//
				// Without it the attribute was simply absent there: `.bn-btn` has no
				// background of its own, so Follow and Connect rendered as the
				// browser's native grey buttons on every block placement, while
				// Accept / Decline beside them - which print a static data-variant -
				// looked right. Invisible on the directory, where the store runs.
				?>
			<button
				type="button"
				class="bn-btn bn-md-card__follow"
				data-size="sm"
				data-variant="<?php echo esc_attr( $bn_follow_variant ); ?>"
				data-state="<?php echo esc_attr( $bn_follow_state ); ?>"
				<?php echo $bn_is_pending ? 'aria-label="' . esc_attr__( 'Cancel follow request', 'buddynext' ) . '"' : ''; ?>
				data-wp-bind--aria-label="state.cardFollowAria"
				data-wp-bind--data-variant="state.cardFollowVariant"
				data-wp-bind--data-state="state.cardFollowState"
				data-wp-text="state.cardFollowLabel"
				data-wp-on--click="actions.toggleFollow"
				data-wp-bind--aria-busy="context.busy"
				data-wp-bind--disabled="context.busy"
			>
				<?php
				if ( $bn_is_pending ) {
					esc_html_e( 'Requested', 'buddynext' );
				} elseif ( $bn_is_following ) {
					esc_html_e( 'Following', 'buddynext' );
				} else {
					esc_html_e( 'Follow', 'buddynext' );
				}
				?>
			</button>
			<?php endif; ?>

			<?php // Connection control — 5-state, reactive. ?>
			<?php if ( $bn_can_connect || in_array( $bn_conn_state, array( 'pending-sent', 'accepted' ), true ) ) : ?>
			<button
				type="button"
				class="bn-btn bn-md-card__connect-primary"
				data-size="sm"
				data-variant="secondary"
				data-state="<?php echo esc_attr( 'none' === $bn_conn_state ? 'none' : $bn_conn_state ); ?>"
				data-wp-bind--hidden="!state.cardShowConnect"
				data-wp-bind--data-variant="state.cardConnectVariant"
				data-wp-bind--data-state="state.cardConnectState"
				data-wp-text="state.cardConnectLabel"
				data-wp-on--click="actions.toggleConnection"
				data-wp-bind--aria-busy="context.busy"
				data-wp-bind--disabled="context.busy"
				<?php echo in_array( $bn_conn_state, array( 'none', 'pending-sent', 'accepted' ), true ) ? '' : 'hidden'; ?>
			>
				<?php
				if ( 'accepted' === $bn_conn_state ) {
					esc_html_e( 'Connected', 'buddynext' );
				} elseif ( 'pending-sent' === $bn_conn_state ) {
					esc_html_e( 'Requested', 'buddynext' );
				} else {
					esc_html_e( 'Connect', 'buddynext' );
				}
				?>
			</button>
			<?php endif; ?>

			<span
				class="bn-md-card__connect-decide"
				data-wp-bind--hidden="!state.cardShowReceived"
				<?php echo 'pending-received' === $bn_conn_state ? '' : 'hidden'; ?>
			>
				<button
					type="button"
					class="bn-btn"
					data-variant="primary"
					data-size="sm"
					data-wp-on--click="actions.acceptConnection"
					data-wp-bind--aria-busy="context.busy"
					data-wp-bind--disabled="context.busy"
				><?php esc_html_e( 'Accept', 'buddynext' ); ?></button>
				<button
					type="button"
					class="bn-btn"
					data-variant="secondary"
					data-size="sm"
					data-wp-on--click="actions.declineConnection"
					data-wp-bind--aria-busy="context.busy"
					data-wp-bind--disabled="context.busy"
				><?php esc_html_e( 'Decline', 'buddynext' ); ?></button>
			</span>

			<?php
			buddynext_get_template(
				'partials/social-upgrade-link.php',
				array(
					'url'   => $bn_social['upgrade_url'],
					'label' => $bn_social['upgrade_label'],
				)
			);
			?>

		<?php endif; ?>
	</div>

	</div><!-- /.bn-md-card__body -->

</article>
<?php
do_action( 'buddynext_part_member_card_after', $args );
