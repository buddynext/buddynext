<?php
/**
 * BuddyNext — Post composer partial (v2 single-state).
 *
 * Always-visible composer. Avatar + textarea + tools row + chip-style privacy
 * selector + Share button rendered as one block — no collapsed-pill
 * trigger. Tool affordances: Image, Poll, Voice, AI helper.
 * State (composer mode, media previews, privacy, submission, errors) is
 * driven by the WP Interactivity API store `buddynext/post-composer`
 * (see assets/js/feed/store.js).
 *
 * Variables:
 *   int|null $space_id        Target space ID (null = general feed).
 *   int      $current_user_id Current user ID.
 *   bool     $article_tab     True from the main What's New composer only
 *                             (templates/feed/home.php). With it, a member who
 *                             can write gets Post / Article tabs; see
 *                             partials/composer-article.php and
 *                             ArticleProvider::show_composer_tab().
 *
 * Overridable: copy to {theme}/buddynext/partials/composer.php.
 *
 * Fires:
 *   - do_action( 'buddynext_part_composer_before', $args )
 *   - do_action( 'buddynext_part_composer_after',  $args )
 *
 * Filters:
 *   - apply_filters( 'buddynext_part_composer_args', $args )
 *
 * @package BuddyNext
 * @since   1.0.0
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

$composer_user_id = absint( $current_user_id ?? 0 );
$composer_space   = isset( $space_id ) ? absint( $space_id ) : null;

if ( 0 === $composer_user_id ) {
	return;
}

$composer_user = get_userdata( $composer_user_id );
if ( ! $composer_user ) {
	return;
}

// Capability gate — mirror the server create-post gate (PostController) so the
// composer never renders for a user who cannot post here (e.g. a subscriber in
// an admin-only community). Without this, submitting 403s and the error block
// offers a pointless Retry. The space feed panel already gates this way; this
// covers the home feed include, which previously rendered the composer to all.
if ( function_exists( 'buddynext_can' ) ) {
	$composer_can_post = $composer_space
		? \BuddyNext\Spaces\SpacePostGuard::can_create_post( $composer_space, $composer_user_id )
		: buddynext_can( $composer_user_id, 'buddynext-feed/create-post' );
	if ( ! $composer_can_post ) {
		return;
	}
}

// Announcement gate — the feature must be on (the feed only DISPLAYS announcements
// when it is, so offering the megaphone while it is off is a control that writes
// dead data), then mirror the server (PostService::create): site-wide needs the
// buddynext-feed/announce ability, a space announcement the space owner/moderator role.
$composer_can_announce = buddynext_feature_enabled( 'announcements' ) && (
	$composer_space
		? buddynext_can( $composer_user_id, 'buddynext-moderate-space', array( 'space_id' => $composer_space ) )
		: buddynext_can( $composer_user_id, 'buddynext-feed/announce' )
);

// Members-only gate — the same authority the server enforces in
// PostService::can_gate_post(): a site admin may paywall any post; a space
// owner/moderator may paywall posts in their space. A plain author cannot, so
// the toggle is hidden for them rather than offered and then ignored.
// A member who may not schedule (a plan without it) never sees the control the
// server would refuse.
$composer_can_schedule = buddynext_feature_enabled( 'scheduled-posts' ) && buddynext_can( $composer_user_id, 'buddynext-feed/schedule-post' );

$composer_can_gate = current_user_can( 'manage_options' );
if ( ! $composer_can_gate && $composer_space && function_exists( 'buddynext_can' ) ) {
	$composer_can_gate = (bool) buddynext_can(
		$composer_user_id,
		'buddynext-moderate-space',
		array( 'space_id' => $composer_space )
	);
}

// Suspension is stated up front, not discovered by failing.
//
// A suspended member got a fully normal composer — no banner, no disabled state
// — typed a post, and only then learned they were suspended, from a sentence
// that linked nowhere. Returning early like the capability gate above would be
// worse here: an unexplained missing composer tells them even less. So the
// composer is replaced by the reason and the way out.
if ( function_exists( 'buddynext_service' ) && buddynext_service( 'moderation' )->is_suspended( $composer_user_id ) ) {
	?>
	<div class="bn-composer bn-composer--blocked" role="status">
		<p class="bn-composer__blocked-text">
			<?php esc_html_e( 'Your account is suspended, so you cannot post right now.', 'buddynext' ); ?>
		</p>
		<a class="bn-btn bn-composer__blocked-action"
			href="<?php echo esc_url( \BuddyNext\Core\PageRouter::account_status_url() ); ?>">
			<?php esc_html_e( 'Review your account status', 'buddynext' ); ?>
		</a>
	</div>
	<?php
	return;
}

$composer_display = $composer_user->display_name;
$composer_avatar  = get_avatar_url( $composer_user_id, array( 'size' => 76 ) );
// The photo, or AvatarService's initials image when there is none; these initials only show if no avatar URL comes back at all.
$composer_initial = \BuddyNext\Profile\AvatarService::initials_for( (string) $composer_display );
$composer_nonce   = wp_create_nonce( 'wp_rest' );
// AvatarService's generated initials come back as an inline SVG data URI; a real photo never does.
// No photo shows the initials as text on a tinted disc (CSS) instead of that image.
$composer_has_photo = '' !== (string) $composer_avatar && 0 !== strpos( (string) $composer_avatar, 'data:image/svg+xml' );

$composer_placeholder = $composer_space
	? __( 'Share something with this space...', 'buddynext' )
	: sprintf(
		/* translators: %s: viewer display name */
		__( "What's on your mind, %s?", 'buddynext' ),
		// First name, not the handle: a member whose display name is one word keeps it.
		(string) strtok( trim( (string) $composer_display ) . ' ', ' ' )
	);

$composer_has_pro = defined( 'BUDDYNEXTPRO_VERSION' );

// Media uploads route through WPMediaVerse. When the engine is absent the Image
// affordance must not render — otherwise pickMedia() POSTs to a non-existent
// mvs/v1 route and 404s. BN degrades gracefully: no button, no console error.
// The same check hides it from a member the site does not let upload.
$composer_media_enabled = class_exists( '\BuddyNext\Media\MediaClient' )
	&& \BuddyNext\Media\MediaClient::can_upload( get_current_user_id() );

// Document attach (WPMediaVerse Pro 2.4.0). enabled/accept/max_size come from
// MVS's own app config — never BN constants — so the composer cannot offer a
// type or size the server will refuse. `enabled` is per-account, so an account
// with no document library gets no control at all.
$composer_doc_config = class_exists( '\BuddyNext\Bridges\WPMediaVerseBridge' )
	? \BuddyNext\Bridges\WPMediaVerseBridge::document_composer_config()
	: array(
		'enabled'  => false,
		'accept'   => '',
		'max_size' => 0,
	);

/** Sanitized partial arguments. @var array<string,mixed> $args */
$args = (array) apply_filters(
	'buddynext_part_composer_args',
	array(
		'user_id'     => $composer_user_id,
		'space_id'    => $composer_space,
		'placeholder' => $composer_placeholder,
		'display'     => $composer_display,
		'avatar_url'  => $composer_avatar,
		'avatar_init' => $composer_initial,
		'has_pro'     => $composer_has_pro,
	)
);

do_action( 'buddynext_part_composer_before', $args );

$default_privacy = $composer_space ? 'space_members' : (string) get_option( 'buddynext_default_post_privacy', 'public' );

// "Also add to my story": home feed only (a space post stays in its space) and
// only while WPMediaVerse Pro stories are on. The row shows for public posts
// with an image or video (state.canAddToStory): a story's audience is its media
// privacy, so a narrower post must not widen who sees it.
$composer_stories_url = ( ! $composer_space && \BuddyNext\Media\MediaClient::can_post_story() ) ? rest_url( 'mvs-pro/v1/media/' ) : '';

// Post / Article tabs. The surface is the space's composer, the main feed's (the
// one caller that passes article_tab) or a profile's; only the feed shows the tab
// by default, and the buddynext_composer_article_tab filter decides the rest.
$composer_article_provider = \BuddyNext\Feed\ArticleProvider::for_user( $composer_user_id );
$composer_article          = null !== $composer_article_provider
	&& '' !== $composer_article_provider['new_url']
	&& \BuddyNext\Feed\ArticleProvider::show_composer_tab(
		$composer_user_id,
		array(
			'surface'  => $composer_space ? 'space' : ( ! empty( $article_tab ) ? 'feed' : 'profile' ),
			'space_id' => $composer_space,
		)
	);
$composer_switch_id        = $composer_article ? wp_unique_id( 'bn-composer-switch-' ) : '';
$composer_article_summary  = $composer_article ? \BuddyNext\Feed\ArticleProvider::composer_summary( $composer_user_id ) : array(
	'drafts'   => 0,
	'articles' => 0,
	'pending'  => 0,
);
// Pending (waiting for review) is offered only while the member has one.
$composer_links = array(
	array( 'drafts_url', __( 'My drafts', 'buddynext' ), 'drafts' ),
	array( 'my_articles_url', __( 'My articles', 'buddynext' ), 'articles' ),
);
if ( $composer_article_summary['pending'] > 0 ) {
	$composer_links[] = array( 'pending_url', _x( 'Pending', 'composer link: articles waiting for review', 'buddynext' ), 'pending' );
}
?>
<?php if ( $composer_article ) : ?>
<div class="bn-composer-switch"
	data-wp-interactive="buddynext/post-composer"
	data-wp-context='{"mode":"post"}'>
	<?php // Roving tabindex: only the selected tab is in the Tab order; the arrows, Home and End move between them (actions.switchKeydown). ?>
	<div class="bn-composer-switch__head">
	<div class="bn-composer-switch__tabs" role="tablist" aria-label="<?php esc_attr_e( 'What to share', 'buddynext' ); ?>" data-wp-on--keydown="actions.switchKeydown">
		<button type="button" role="tab" class="bn-composer-switch__tab"
			id="<?php echo esc_attr( $composer_switch_id ); ?>-post-tab"
			aria-controls="<?php echo esc_attr( $composer_switch_id ); ?>-post"
			aria-selected="true"
			tabindex="0"
			data-mode="post"
			data-wp-bind--aria-selected="state.isPostMode"
			data-wp-bind--tabindex="state.postTabIndex"
			data-wp-on--click="actions.selectMode"><?php echo esc_html_x( 'Post', 'composer mode tab', 'buddynext' ); ?></button>
		<button type="button" role="tab" class="bn-composer-switch__tab"
			id="<?php echo esc_attr( $composer_switch_id ); ?>-article-tab"
			aria-controls="<?php echo esc_attr( $composer_switch_id ); ?>-article"
			aria-selected="false"
			tabindex="-1"
			data-mode="article"
			data-wp-bind--aria-selected="state.isArticleMode"
			data-wp-bind--tabindex="state.articleTabIndex"
			data-wp-on--click="actions.selectMode"><?php esc_html_e( 'Article', 'buddynext' ); ?></button>
	</div>
	<?php // My drafts, My articles and Pending sit beside the tabs (seen only with the Article tab, their space kept on Post), so the panel below stays one row tall. ?>
	<ul class="bn-composer-switch__links" hidden data-wp-bind--hidden="!state.isArticleMode">
		<?php foreach ( $composer_links as $composer_link ) : ?>
			<?php if ( '' !== (string) ( $composer_article_provider[ $composer_link[0] ] ?? '' ) ) : ?>
				<li>
					<a class="bn-composer-switch__link" data-bn-full-load href="<?php echo esc_url( (string) $composer_article_provider[ $composer_link[0] ] ); ?>">
						<?php echo esc_html( $composer_link[1] ); ?>
						<span class="bn-composer-switch__count"><?php echo esc_html( number_format_i18n( (int) $composer_article_summary[ $composer_link[2] ] ) ); ?></span>
					</a>
				</li>
			<?php endif; ?>
		<?php endforeach; ?>
	</ul>
	</div>
	<?php // Hidden, never removed: switching tabs keeps whatever is typed in the post box. ?>
	<div class="bn-composer-switch__panel" role="tabpanel"
		id="<?php echo esc_attr( $composer_switch_id ); ?>-post"
		aria-labelledby="<?php echo esc_attr( $composer_switch_id ); ?>-post-tab"
		data-wp-bind--hidden="state.isArticleMode">
<?php endif; ?>
<div class="bn-composer"
	data-wp-interactive="buddynext/post-composer"
	data-wp-init="callbacks.restoreDraft"
	data-wp-on-document--click="actions.closePrivacyOnOutside"
	data-wp-on-document--keydown="actions.closePrivacyOnEscape"
	data-wp-context='
	<?php
	echo esc_attr(
		wp_json_encode(
			array(
				'restUrl'               => rest_url( 'buddynext/v1' ),
				'restNonce'             => $composer_nonce,
				'spaceId'               => $composer_space,
				'draftContext'          => $composer_space ? 'space' : ( ! empty( $article_tab ) ? 'home' : 'profile' ),
				'composerOpen'          => true,
				'composerType'          => 'text',
				'privacy'               => $default_privacy,
				'privacyOpen'           => false,
				'moreOpen'              => false,
				'content'               => '',
				'submitting'            => false,
				'mediaIds'              => array(),
				'mediaCount'            => 0,
				'mediaHeld'             => false,
				'storiesUrl'            => $composer_stories_url,
				'addToStory'            => false,
				'mediaPreviews'         => array(),
				'mediaUploading'        => 0,
				'errorMessage'          => '',
				'scheduleOpen'          => false,
				'scheduledAt'           => '',
				'scheduleTried'         => false,
				'hasPro'                => $composer_has_pro,
				'userId'                => get_current_user_id(),
				'isAdmin'               => $composer_can_announce,
				'canGate'               => $composer_can_gate,
				'membersOnly'           => false,
				'announcementExpiresAt' => '',
				'pollRows'              => 2,
				'pollFilled'            => 0,
				'pollDuration'          => '3d',
				'pollEndUtc'            => '',
				'pollError'             => '',
				'conflictTarget'        => '',
				'tzName'                => wp_timezone()->getName(),
				'defaultPlaceholder'    => (string) $args['placeholder'],
				'draftStatus'           => '',
				'hasDraft'              => false,
				'linkPreviewEnabled'    => (bool) get_option( 'buddynext_enable_link_preview', true ),
				'linkUrl'               => '',
				'linkTitle'             => '',
				'linkDesc'              => '',
				'linkThumb'             => '',
				'linkMeta'              => null,
				'mediaEnabled'          => $composer_media_enabled,
				// Same source and clamp as the Media-tab composer — never a
				// hardcoded number. See WPMediaVerseBridge::media_max_bytes().
				'mediaMaxMB'            => \BuddyNext\Bridges\WPMediaVerseBridge::media_max_mb( get_current_user_id() ),
				'mediaMaxCount'         => \BuddyNext\Feed\PostService::max_media_per_post(),
				'docEnabled'            => (bool) $composer_doc_config['enabled'],
				'docAccept'             => (string) $composer_doc_config['accept'],
				'docMaxSize'            => (int) $composer_doc_config['max_size'],
				'docUploadUrl'          => $composer_doc_config['enabled'] ? esc_url_raw( rest_url( 'mvs-pro/v1/documents/upload' ) ) : '',
				'documentId'            => 0,
				'documentName'          => '',
				'documentUploading'     => false,
				'waitNotice'            => false,
			)
		)
	);
	?>
	'>

	<span class="bn-avatar bn-composer__avatar<?php echo $composer_has_photo ? '' : ' bn-composer__avatar--initials'; ?>"
		data-size="md"
		aria-hidden="true">
		<?php if ( $composer_has_photo ) : ?>
			<img src="<?php echo esc_url( $composer_avatar ); ?>"
				alt=""
				width="36"
				height="36"
				loading="lazy">
		<?php else : ?>
			<?php echo esc_html( (string) $composer_initial ); ?>
		<?php endif; ?>
	</span>

	<div class="bn-composer__input">

		<div class="bn-composer__error"
			role="alert"
			hidden
			data-wp-bind--hidden="!state.errorMessage">
			<span class="bn-composer__error-text" data-wp-text="state.errorMessage"></span>
			<button class="bn-composer__error-retry"
				type="button"
				hidden
				data-wp-bind--hidden="!state.canRetry"
				data-wp-on--click="actions.submit"><?php esc_html_e( 'Retry', 'buddynext' ); ?></button>
			<button class="bn-composer__error-retry"
				type="button"
				hidden
				data-wp-bind--hidden="!state.canResendVerify"
				data-wp-on--click="actions.resendVerification"><?php esc_html_e( 'Resend verification email', 'buddynext' ); ?></button>
			<a class="bn-composer__error-retry"
				hidden
				data-wp-bind--hidden="!state.appealUrl"
				data-wp-bind--href="state.appealUrl"><?php esc_html_e( 'Review your account status', 'buddynext' ); ?></a>
		</div>

		<p class="bn-composer__notice" role="status" hidden data-wp-bind--hidden="!state.waitNoticeText" data-wp-text="state.waitNoticeText"></p>

		<textarea class="bn-composer__prompt"
			rows="2"
			placeholder="<?php echo esc_attr( (string) $args['placeholder'] ); ?>"
			data-wp-bind--placeholder="state.promptPlaceholder"
			data-wp-on--input="actions.onInput"
			data-wp-bind--disabled="state.submitting"
			aria-label="<?php esc_attr_e( 'Post content', 'buddynext' ); ?>"></textarea>

		<input
			type="file"
			class="bn-composer__file-input"
			accept="image/*,video/*,audio/*"
			multiple
			hidden
			aria-label="<?php esc_attr_e( 'Upload media', 'buddynext' ); ?>">

		<?php if ( (bool) $composer_doc_config['enabled'] ) : ?>
			<input
				type="file"
				class="bn-composer__doc-input"
				accept="<?php echo esc_attr( (string) $composer_doc_config['accept'] ); ?>"
				hidden
				aria-label="<?php esc_attr_e( 'Attach a document', 'buddynext' ); ?>">

			<div class="bn-composer__doc-chip"
				hidden
				data-wp-bind--hidden="!state.hasDocument">
				<span class="bn-composer__doc-chip-icon" aria-hidden="true"><?php buddynext_icon( 'file-text' ); ?></span>
				<span class="bn-composer__doc-chip-name" data-wp-text="state.documentName"></span>
				<span class="bn-composer__doc-chip-spinner" hidden data-wp-bind--hidden="!state.documentUploading" aria-hidden="true"></span>
				<button
					class="bn-composer__doc-chip-remove"
					type="button"
					data-wp-on--click="actions.removeDocument"
					aria-label="<?php esc_attr_e( 'Remove document', 'buddynext' ); ?>"><?php buddynext_icon( 'x' ); ?></button>
			</div>
		<?php endif; ?>

		<div class="bn-composer__media-preview"
			hidden
			data-wp-bind--hidden="!state.hasMedia">
			<template data-wp-each="state.mediaPreviews">
				<div class="bn-composer__media-thumb">
					<img data-wp-bind--src="context.item.url" alt="" width="80" height="80" loading="lazy">
					<button
						class="bn-composer__media-remove"
						type="button"
						data-wp-on--click="actions.removeMedia"
						data-wp-bind--data-media-id="context.item.id"
						aria-label="<?php esc_attr_e( 'Remove', 'buddynext' ); ?>"><?php buddynext_icon( 'x' ); ?></button>
				</div>
			</template>
		</div>

		<?php $bn_media_limit = $composer_space ? '' : \BuddyNext\Bridges\WPMediaVerseBridge::media_audience_limit_note(); ?>
		<?php if ( '' !== $bn_media_limit ) : ?>
			<p class="bn-composer__media-limit" hidden data-wp-bind--hidden="!state.hasMedia"><?php echo esc_html( $bn_media_limit ); ?></p>
		<?php endif; ?>

		<p class="bn-composer__media-limit" role="status" hidden data-wp-bind--hidden="!state.showsApprovalNote"><?php esc_html_e( 'New uploads are checked first. Your post will appear once a moderator approves its files.', 'buddynext' ); ?></p>

		<?php if ( '' !== $composer_stories_url ) : ?>
			<?php $bn_story_id = wp_unique_id( 'bn-composer-story-' ); ?>
			<div class="bn-composer__story" hidden data-wp-bind--hidden="!state.canAddToStory">
				<input type="checkbox" id="<?php echo esc_attr( $bn_story_id ); ?>" aria-describedby="<?php echo esc_attr( $bn_story_id ); ?>-hint" data-wp-bind--checked="context.addToStory" data-wp-on--change="actions.toggleStory">
				<label for="<?php echo esc_attr( $bn_story_id ); ?>"><?php esc_html_e( 'Also add to my story', 'buddynext' ); ?></label>
				<?php /* translators: %s: how long a story stays up, e.g. "24 hours". */ ?>
				<p class="bn-field-hint" id="<?php echo esc_attr( $bn_story_id ); ?>-hint"><?php echo esc_html( sprintf( __( 'Shows for %s.', 'buddynext' ), \BuddyNext\Media\MediaClient::story_length_label() ) ); ?></p>
			</div>
		<?php endif; ?>

		<?php if ( (bool) get_option( 'buddynext_enable_link_preview', true ) ) : ?>
		<div class="bn-composer__link-preview"
			hidden
			data-wp-bind--hidden="!state.hasLinkPreview">
			<a class="bn-composer__link-card"
				data-wp-bind--href="context.linkUrl"
				target="_blank"
				rel="noopener noreferrer">
				<span class="bn-composer__link-thumb"
					hidden
					data-wp-bind--hidden="!state.hasLinkThumb">
					<img data-wp-bind--src="context.linkThumb" alt="" loading="lazy">
				</span>
				<span class="bn-composer__link-info">
					<strong class="bn-composer__link-title" data-wp-text="context.linkTitle"></strong>
					<small class="bn-composer__link-desc" data-wp-text="context.linkDesc"></small>
					<span class="bn-composer__link-domain" data-wp-text="state.linkDomain"></span>
				</span>
			</a>
			<button type="button"
				class="bn-composer__link-remove"
				data-wp-on--click="actions.removeLinkPreview"
				aria-label="<?php esc_attr_e( 'Remove link preview', 'buddynext' ); ?>"
				title="<?php esc_attr_e( 'Remove link preview', 'buddynext' ); ?>">
				<?php buddynext_icon( 'x' ); ?>
			</button>
		</div>
		<?php endif; ?>

		<?php if ( buddynext_feature_enabled( 'polls' ) ) : ?>
		<div class="bn-composer__poll-options"
			hidden
			data-wp-bind--hidden="!state.isPoll"
			role="group"
			aria-labelledby="bn-composer-poll-title">
			<div class="bn-composer__poll-head">
				<p class="bn-composer__poll-question" id="bn-composer-poll-title">
					<span aria-hidden="true"><?php buddynext_icon( 'bar-chart-2' ); ?></span>
					<?php esc_html_e( 'Poll', 'buddynext' ); ?>
				</p>
				<button type="button"
					class="bn-modal__close bn-composer__poll-remove"
					data-wp-on--click="actions.togglePoll"
					aria-label="<?php esc_attr_e( 'Remove poll', 'buddynext' ); ?>"
					title="<?php esc_attr_e( 'Remove poll', 'buddynext' ); ?>">
					<?php buddynext_icon( 'x' ); ?>
				</button>
			</div>
			<?php for ( $bn_row = 1; $bn_row <= 5; $bn_row++ ) : ?>
			<div class="bn-composer__poll-row"
				data-row="<?php echo (int) $bn_row; ?>"
				<?php echo $bn_row > 2 ? 'hidden' : ''; ?>
				<?php echo $bn_row > 2 ? 'data-wp-bind--hidden="!state.pollRow' . (int) $bn_row . 'Shown"' : ''; ?>>
				<input type="text" class="bn-composer__poll-option"
					maxlength="120"
					placeholder="<?php /* translators: %d: option number */ echo esc_attr( sprintf( __( 'Option %d', 'buddynext' ), $bn_row ) ); ?>"
					aria-label="<?php /* translators: %d: option number */ echo esc_attr( sprintf( __( 'Poll option %d', 'buddynext' ), $bn_row ) ); ?>"
					data-wp-on--input="actions.onPollOption"
					data-wp-on--blur="actions.checkPollOptions">
				<?php if ( $bn_row > 2 ) : ?>
				<button type="button"
					class="bn-modal__close bn-composer__poll-row-remove"
					data-wp-on--click="actions.removePollOption"
					aria-label="<?php /* translators: %d: option number */ echo esc_attr( sprintf( __( 'Remove option %d', 'buddynext' ), $bn_row ) ); ?>"
					title="<?php esc_attr_e( 'Remove option', 'buddynext' ); ?>">
					<?php buddynext_icon( 'x' ); ?>
				</button>
				<?php endif; ?>
			</div>
			<?php endfor; ?>
			<p class="bn-composer__poll-error" role="alert" hidden
				data-wp-bind--hidden="!state.pollError"
				data-wp-text="state.pollError"></p>
			<button type="button"
				class="bn-composer__poll-add"
				data-wp-on--click="actions.addPollOption"
				data-wp-bind--hidden="state.pollFull">
				<span aria-hidden="true"><?php buddynext_icon( 'plus' ); ?></span>
				<span data-wp-text="state.pollAddLabel"><?php esc_html_e( 'Add option', 'buddynext' ); ?></span>
			</button>
			<div class="bn-composer__poll-duration" role="group" aria-labelledby="bn-composer-poll-ends">
				<b class="bn-composer__poll-duration-label" id="bn-composer-poll-ends"><?php esc_html_e( 'Ends in', 'buddynext' ); ?></b>
				<?php
				$bn_durations = array(
					'none'   => __( 'No end', 'buddynext' ),
					'1d'     => __( '1 day', 'buddynext' ),
					'3d'     => __( '3 days', 'buddynext' ),
					'1w'     => __( '1 week', 'buddynext' ),
					'custom' => __( 'Pick date', 'buddynext' ),
				);
				foreach ( $bn_durations as $bn_key => $bn_label ) :
					?>
				<button type="button"
					class="bn-composer__poll-chip"
					data-duration="<?php echo esc_attr( $bn_key ); ?>"
					aria-pressed="<?php echo '3d' === $bn_key ? 'true' : 'false'; ?>"
					data-wp-bind--aria-pressed="state.pollChip_<?php echo esc_attr( $bn_key ); ?>"
					data-wp-on--click="actions.setPollDuration"><?php echo esc_html( $bn_label ); ?></button>
				<?php endforeach; ?>
				<input type="datetime-local"
					id="bn-composer-poll-end"
					class="bn-input bn-composer__poll-end-input"
					hidden
					data-wp-bind--hidden="!state.pollCustom"
					data-wp-on--input="actions.onPollEnd"
					aria-label="<?php esc_attr_e( 'Poll end date and time', 'buddynext' ); ?>">
				<p class="bn-composer__poll-end-words" data-wp-text="state.pollEndWords"></p>
			</div>
		</div>
		<?php endif; ?>

		<?php if ( $composer_can_schedule ) : ?>
		<div class="bn-composer__schedule"
			hidden
			role="group"
			aria-labelledby="bn-composer-schedule-title"
			data-wp-bind--hidden="!state.isScheduled">
			<div class="bn-composer__poll-head">
				<p class="bn-composer__poll-question" id="bn-composer-schedule-title">
					<span aria-hidden="true"><?php buddynext_icon( 'clock' ); ?></span>
					<?php esc_html_e( 'Schedule', 'buddynext' ); ?>
				</p>
				<button type="button"
					class="bn-modal__close bn-composer__schedule-clear"
					data-wp-on--click="actions.toggleSchedule"
					aria-label="<?php esc_attr_e( 'Cancel scheduling', 'buddynext' ); ?>"
					title="<?php esc_attr_e( 'Cancel scheduling', 'buddynext' ); ?>">
					<?php buddynext_icon( 'x' ); ?>
				</button>
			</div>
			<label class="bn-composer__schedule-label" for="bn-composer-schedule-at"><?php esc_html_e( 'Publish on', 'buddynext' ); ?></label>
			<input
				type="datetime-local"
				id="bn-composer-schedule-at"
				class="bn-composer__schedule-input"
				data-wp-on--input="actions.setScheduledAt"
				data-wp-bind--aria-invalid="state.scheduleInvalid"
				aria-label="<?php esc_attr_e( 'Publish date and time', 'buddynext' ); ?>">
			<p class="bn-composer__poll-error" role="alert" hidden
				data-wp-bind--hidden="!state.scheduleError"
				data-wp-text="state.scheduleError"></p>
			<p class="bn-composer__panel-note">
				<?php
				/* translators: %s: the site's timezone name, e.g. "Asia/Kolkata". */
				printf( esc_html__( 'Times are site time (%s).', 'buddynext' ), esc_html( wp_timezone()->getName() ) );
				?>
			</p>
		</div>
		<?php endif; ?>

		<?php if ( $composer_can_announce ) : ?>
		<div class="bn-composer__schedule bn-composer__announce"
			hidden
			role="group"
			aria-labelledby="bn-composer-announce-title"
			data-wp-bind--hidden="!state.isAnnouncement">
			<div class="bn-composer__poll-head">
				<p class="bn-composer__poll-question" id="bn-composer-announce-title">
					<span aria-hidden="true"><?php buddynext_icon( 'megaphone' ); ?></span>
					<?php esc_html_e( 'Announcement', 'buddynext' ); ?>
				</p>
				<button type="button"
					class="bn-modal__close bn-composer__schedule-clear"
					data-wp-on--click="actions.toggleAnnouncement"
					aria-label="<?php esc_attr_e( 'Cancel announcement', 'buddynext' ); ?>"
					title="<?php esc_attr_e( 'Cancel announcement', 'buddynext' ); ?>">
					<?php buddynext_icon( 'x' ); ?>
				</button>
			</div>
			<label class="bn-composer__schedule-label" for="bn-composer-announce-expiry"><?php esc_html_e( 'Stop showing on (optional)', 'buddynext' ); ?></label>
			<input
				type="datetime-local"
				id="bn-composer-announce-expiry"
				class="bn-composer__schedule-input"
				data-wp-on--input="actions.setAnnouncementExpiry"
				data-wp-bind--aria-invalid="state.announceInvalid"
				aria-label="<?php esc_attr_e( 'Announcement expiry date and time', 'buddynext' ); ?>">
			<p class="bn-composer__poll-error" role="alert" hidden
				data-wp-bind--hidden="!state.announceError"
				data-wp-text="state.announceError"></p>
			<p class="bn-composer__panel-note">
				<?php
				/* translators: %s: the site's timezone name, e.g. "Asia/Kolkata". */
				printf( esc_html__( 'Pinned to the top of the feed until then. Times are site time (%s).', 'buddynext' ), esc_html( wp_timezone()->getName() ) );
				?>
			</p>
		</div>
		<?php endif; ?>

		<div class="bn-composer__conflict" role="alert" hidden data-wp-bind--hidden="!state.conflictText">
			<p class="bn-composer__conflict-text" data-wp-text="state.conflictText"></p>
			<div class="bn-composer__conflict-actions">
				<button type="button" class="bn-btn" data-variant="secondary" data-size="sm"
					data-wp-on--click="actions.dismissConflict" data-wp-text="state.conflictKeep"></button>
				<button type="button" class="bn-btn" data-variant="primary" data-size="sm"
					data-wp-on--click="actions.confirmConflict" data-wp-text="state.conflictSwitch"></button>
			</div>
		</div>

		<?php
		/**
		 * Composer panel injection point: a boxed panel under the text and above the tool row,
		 * for an add-on tool whose button came in through `buddynext_composer_tools` (Pro's Help
		 * me write). Print markup that is rendered hidden and revealed by the add-on's own script.
		 *
		 * @since 1.3.1
		 *
		 * @param array $args Composer arguments (user_id, space_id, has_pro ...).
		 */
		do_action( 'buddynext_composer_panels', $args );
		?>

		<div class="bn-composer__tools">

			<?php // Icon tools grouped so they wrap together as one left-aligned cluster instead of a single icon (e.g. the space members-only lock) stranding on a second row beside Post. ?>
			<div class="bn-composer__tool-group">

			<?php if ( $composer_media_enabled ) : ?>
			<button class="bn-composer__tool"
				type="button"
				data-wp-on--click="actions.pickMedia"
				aria-label="<?php esc_attr_e( 'Add photo, video or audio', 'buddynext' ); ?>"
				title="<?php esc_attr_e( 'Add photo, video or audio', 'buddynext' ); ?>">
				<?php buddynext_icon( 'image' ); ?>
			</button>
			<?php endif; ?>

			<?php if ( (bool) get_option( 'buddynext_enable_emoji_picker', true ) ) : ?>
			<button class="bn-composer__tool bn-emoji-trigger"
				type="button"
				data-bn-emoji-target=".bn-composer__prompt"
				aria-label="<?php esc_attr_e( 'Insert emoji', 'buddynext' ); ?>"
				aria-haspopup="true"
				aria-expanded="false"
				title="<?php esc_attr_e( 'Insert emoji', 'buddynext' ); ?>">
				<?php buddynext_icon( 'smile' ); ?>
			</button>
			<?php endif; ?>

			<?php
			// Media and emoji always show. The tools below are collected so a phone can fold them behind one More button.
			ob_start();
			?>

			<?php if ( (bool) $composer_doc_config['enabled'] ) : ?>
			<button class="bn-composer__tool"
				type="button"
				data-wp-on--click="actions.pickDocument"
				data-wp-bind--disabled="state.documentUploading"
				aria-label="<?php esc_attr_e( 'Attach a document', 'buddynext' ); ?>"
				title="<?php esc_attr_e( 'Attach a document', 'buddynext' ); ?>">
				<?php buddynext_icon( 'file-text' ); ?>
			</button>
			<?php endif; ?>

			<?php if ( buddynext_feature_enabled( 'polls' ) ) : ?>
			<button class="bn-composer__tool"
				type="button"
				data-wp-bind--aria-pressed="state.isPoll"
				data-wp-on--click="actions.togglePoll"
				aria-label="<?php esc_attr_e( 'Poll', 'buddynext' ); ?>"
				title="<?php esc_attr_e( 'Poll', 'buddynext' ); ?>">
				<?php buddynext_icon( 'bar-chart-2' ); ?>
			</button>
			<?php endif; ?>

			<?php if ( $composer_can_schedule ) : ?>
			<button class="bn-composer__tool"
				type="button"
				data-wp-bind--aria-pressed="state.isScheduled"
				data-wp-on--click="actions.toggleSchedule"
				aria-label="<?php esc_attr_e( 'Schedule for later', 'buddynext' ); ?>"
				title="<?php esc_attr_e( 'Schedule for later', 'buddynext' ); ?>">
				<?php buddynext_icon( 'clock' ); ?>
			</button>
			<?php endif; ?>

			<?php if ( $composer_can_announce ) : ?>
				<button class="bn-composer__tool"
					type="button"
					data-wp-bind--aria-pressed="state.isAnnouncement"
					data-wp-on--click="actions.toggleAnnouncement"
					aria-label="<?php esc_attr_e( 'Post as announcement', 'buddynext' ); ?>"
					title="<?php echo esc_attr( $composer_space ? __( 'Post as announcement (pinned to the top of this space)', 'buddynext' ) : __( 'Post as announcement (pinned to everyone\'s feed)', 'buddynext' ) ); ?>">
					<?php buddynext_icon( 'megaphone' ); ?>
				</button>
			<?php endif; ?>

			<?php // In a SPACE there is no audience dropdown (posts go to space members), so the members-only gate stays a tool-row toggle there. In the main feed it is folded into the audience list below instead of being a second, contradictory control. ?>
			<?php if ( $composer_can_gate && $composer_space ) : ?>
				<button class="bn-composer__tool"
					type="button"
					data-wp-bind--aria-pressed="state.membersOnly"
					data-wp-on--click="actions.toggleMembersOnly"
					aria-label="<?php esc_attr_e( 'Members only', 'buddynext' ); ?>"
					title="<?php esc_attr_e( 'Members only: non-members see a teaser and a join prompt', 'buddynext' ); ?>">
					<?php buddynext_icon( 'lock' ); ?>
				</button>
			<?php endif; ?>

			<?php
			/**
			 * Composer tool injection point. Pro / 3rd-party plugins register
			 * extra composer tools (AI helper, voice room, file picker, etc.)
			 * by returning rendered button HTML.
			 *
			 * @param string $html    Concatenated tool-button HTML (empty by default).
			 * @param array  $context array{ user_id:int, space_id:?int, has_pro:bool }.
			 */
			$bn_composer_tools = (string) apply_filters(
				'buddynext_composer_tools',
				'',
				array(
					'user_id'  => $args['user_id'],
					'space_id' => $args['space_id'],
					'has_pro'  => $args['has_pro'],
				)
			);
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Extension point: first-party integrations return their own pre-rendered, self-escaped tool-button HTML (default empty).
			echo $bn_composer_tools;

			$bn_composer_extra_tools = trim( (string) ob_get_clean() );
			?>

			<?php if ( '' !== $bn_composer_extra_tools ) : ?>
				<?php
				// A disclosure, not a menu: on a wide screen the button is hidden and the tools sit in the row as before;
				// on a phone the button shows and opens them on a row of their own (Escape or a click outside closes it).
				$bn_composer_more_id = wp_unique_id( 'bn-composer-more-' );
				?>
				<button class="bn-composer__tool bn-composer__more"
					type="button"
					aria-expanded="false"
					aria-controls="<?php echo esc_attr( $bn_composer_more_id ); ?>"
					data-wp-bind--aria-expanded="state.moreOpen"
					data-wp-on--click="actions.toggleMore"
					data-wp-bind--aria-label="state.moreLabel"
					data-wp-bind--title="state.moreLabel"
					data-wp-class--has-active="state.moreActive"
					aria-label="<?php esc_attr_e( 'More tools', 'buddynext' ); ?>"
					title="<?php esc_attr_e( 'More tools', 'buddynext' ); ?>">
					<?php buddynext_icon( 'more-horizontal' ); ?>
					<span class="bn-composer__more-dot" aria-hidden="true"></span>
				</button>
				<div class="bn-composer__more-tools"
					id="<?php echo esc_attr( $bn_composer_more_id ); ?>"
					data-wp-class--is-open="state.moreOpen">
					<?php
					// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Buffered from the tool buttons above: each is escaped where it is printed, and the filter HTML is the same self-escaped extension point.
					echo $bn_composer_extra_tools;
					?>
				</div>
			<?php endif; ?>

			</div><!-- .bn-composer__tool-group -->

			<?php // Right cluster: char counter + audience chip + draft + Post, kept together and right-aligned. On a narrow width it drops to its own row as a unit rather than splitting. ?>
			<div class="bn-composer__submit-row">

			<span class="bn-composer__char-counter-slot" aria-live="polite"></span>

			<?php if ( ! $composer_space ) : ?>
				<div class="bn-composer__privacy-wrap">
					<button
						type="button"
						class="bn-composer__privacy-chip"
						aria-haspopup="listbox"
						aria-expanded="false"
						data-wp-bind--aria-expanded="state.privacyOpen"
						data-wp-on--click="actions.togglePrivacy">
						<span class="bn-composer__privacy-lead"><?php esc_html_e( 'Posting to', 'buddynext' ); ?></span>
						<strong data-wp-text="state.privacyLabel"><?php esc_html_e( 'Public', 'buddynext' ); ?></strong>
						<span class="bn-composer__privacy-caret" aria-hidden="true">
							<?php buddynext_icon( 'chevron-down' ); ?>
						</span>
					</button>
					<ul
						class="bn-composer__privacy-pop"
						role="listbox"
						aria-label="<?php esc_attr_e( 'Who can see this post', 'buddynext' ); ?>"
						hidden
						data-wp-bind--hidden="!state.privacyOpen"
						data-wp-on--keydown="actions.privacyKeys">
						<li role="option" data-wp-bind--aria-selected="state.isPrivacyPublic">
							<button type="button"
								class="bn-composer__privacy-opt"
								data-privacy="public"
								data-wp-on--click="actions.setPrivacy">
								<?php buddynext_icon( 'globe' ); ?>
								<span class="bn-composer__privacy-opt-label">
									<strong><?php esc_html_e( 'Public', 'buddynext' ); ?></strong>
									<small><?php esc_html_e( 'Visible to everyone.', 'buddynext' ); ?></small>
								</span>
							</button>
						</li>
						<li role="option" data-wp-bind--aria-selected="state.isPrivacyFollowers">
							<button type="button"
								class="bn-composer__privacy-opt"
								data-privacy="followers"
								data-wp-on--click="actions.setPrivacy">
								<?php buddynext_icon( 'users' ); ?>
								<span class="bn-composer__privacy-opt-label">
									<strong><?php esc_html_e( 'Followers', 'buddynext' ); ?></strong>
									<small><?php esc_html_e( 'Only people who follow you.', 'buddynext' ); ?></small>
								</span>
							</button>
						</li>
						<li role="option" data-wp-bind--aria-selected="state.isPrivacyConnections">
							<button type="button"
								class="bn-composer__privacy-opt"
								data-privacy="connections"
								data-wp-on--click="actions.setPrivacy">
								<?php buddynext_icon( 'user-check' ); ?>
								<span class="bn-composer__privacy-opt-label">
									<strong><?php esc_html_e( 'Connections', 'buddynext' ); ?></strong>
									<small><?php esc_html_e( 'Only your accepted connections.', 'buddynext' ); ?></small>
								</span>
							</button>
						</li>
						<?php // Members-only is an audience level for owners/space admins: publicly listed, but non-members see only a teaser + join prompt. Only rendered for a member who is allowed to gate. ?>
						<?php if ( $composer_can_gate ) : ?>
							<li role="option" data-wp-bind--aria-selected="state.isPrivacyMembers">
								<button type="button"
									class="bn-composer__privacy-opt"
									data-privacy="members"
									data-wp-on--click="actions.setPrivacy">
									<?php buddynext_icon( 'lock' ); ?>
									<span class="bn-composer__privacy-opt-label">
										<strong><?php esc_html_e( 'Members only', 'buddynext' ); ?></strong>
										<small><?php esc_html_e( 'Non-members see a teaser and a join prompt.', 'buddynext' ); ?></small>
									</span>
								</button>
							</li>
						<?php endif; ?>
						<li role="option" data-wp-bind--aria-selected="state.isPrivacyPrivate">
							<button type="button"
								class="bn-composer__privacy-opt"
								data-privacy="private"
								data-wp-on--click="actions.setPrivacy">
								<?php buddynext_icon( 'lock' ); ?>
								<span class="bn-composer__privacy-opt-label">
									<strong><?php esc_html_e( 'Only me', 'buddynext' ); ?></strong>
									<small><?php esc_html_e( 'Saved for your eyes only.', 'buddynext' ); ?></small>
								</span>
							</button>
						</li>
					</ul>
				</div>
			<?php endif; ?>

			<?php // The row shows while there is a draft or a status; only the status text times out. ?>
			<div class="bn-composer__draft"
				data-wp-bind--hidden="!state.draftRowVisible"
				hidden>
				<span class="bn-composer__draft-status" role="status" aria-live="polite" data-wp-text="context.draftStatus"></span>
				<button
					class="bn-composer__tool bn-composer__draft-discard"
					type="button"
					data-wp-on--click="actions.discardDraft"
					data-wp-bind--hidden="!state.hasDraft"
					aria-label="<?php esc_attr_e( 'Discard draft', 'buddynext' ); ?>"
					title="<?php esc_attr_e( 'Discard draft', 'buddynext' ); ?>"
					hidden>
					<?php buddynext_icon( 'trash' ); ?>
				</button>
			</div>

			<button
				class="bn-btn bn-composer__submit"
				type="button"
				data-variant="primary"
				data-size="sm"
				data-wp-on--click="actions.submit"
				data-wp-bind--disabled="state.submitDisabled">
				<span class="bn-composer__submit-label"
					data-wp-text="state.submitLabel"><?php echo esc_html_x( 'Post', 'verb: publish button', 'buddynext' ); ?></span>
			</button>

			</div><!-- .bn-composer__submit-row -->

		</div>

	</div>

</div>
<?php if ( $composer_article ) : ?>
	</div>
	<div class="bn-composer-switch__panel" role="tabpanel"
		id="<?php echo esc_attr( $composer_switch_id ); ?>-article"
		aria-labelledby="<?php echo esc_attr( $composer_switch_id ); ?>-article-tab"
		hidden
		data-wp-bind--hidden="!state.isArticleMode">
		<?php
		buddynext_get_template(
			'partials/composer-article.php',
			array(
				'provider'  => $composer_article_provider,
				'id_prefix' => $composer_switch_id,
			)
		);
		?>
	</div>
</div>
<?php endif; ?>

<?php
/**
 * Composer-after sub-template injection point. Pro / 3rd-party plugins
 * render their own composer modals (AI helper, voice room, etc.) here.
 *
 * @param array $args Sanitized composer args.
 */
do_action( 'buddynext_composer_modals', $args );

do_action( 'buddynext_part_composer_after', $args );
