<?php
/**
 * Media upload composer (profile Media tab, and a space's Media tab).
 *
 * A self-contained BuddyNext Interactivity island (`buddynext/media`). It posts
 * files to buddynext/v1/me/media and, on success, refreshes the sibling gallery
 * region ([data-bn-media-region]). No WPMediaVerse markup/CSS/JS is involved —
 * BuddyNext owns the entire experience.
 *
 * When `$bn_mu_space_id` is set the upload is a SPACE upload: the island carries
 * the space id, so the engine files each photo on that space's drive
 * (drive_type='space') and the batch's feed post is filed to the space
 * (space_id), instead of landing on the uploader's personal drive and the global
 * feed. Authorship is always the uploader either way (owner-gated server-side).
 *
 * @var int $bn_mu_owner_id Profile owner id (the current user on the profile tab).
 * @var int $bn_mu_space_id Space id when this is a space's Media tab; 0 otherwise.
 *
 * @package BuddyNext
 */

defined( 'ABSPATH' ) || exit;

$bn_mu_owner_id = isset( $bn_mu_owner_id ) ? (int) $bn_mu_owner_id : get_current_user_id();
$bn_mu_space_id = isset( $bn_mu_space_id ) ? (int) $bn_mu_space_id : 0;
$bn_mu_is_space = $bn_mu_space_id > 0;
// The site owner can lock privacy; MediaVerse then applies its default to every upload.
$bn_mu_may_choose = \BuddyNext\Bridges\WPMediaVerseBridge::members_may_choose_privacy();
$bn_mu_audience   = \BuddyNext\Bridges\WPMediaVerseBridge::default_media_audience();
$bn_mu_audiences  = \BuddyNext\Bridges\WPMediaVerseBridge::media_audience_labels();
if ( 'members' !== $bn_mu_audience ) {
	unset( $bn_mu_audiences['members'] ); // Offered only where it is the site's default.
}
// One upload is one post, so the box takes what one post may carry.
$bn_mu_max = \BuddyNext\Feed\PostService::max_media_per_post();

$bn_mu_ctx = array(
	'restNonce' => wp_create_nonce( 'wp_rest' ),
	'ownerId'   => $bn_mu_owner_id,
	'spaceId'   => $bn_mu_space_id,
	'maxFiles'  => $bn_mu_max,
	// The site's real ceiling (MVS's configured max, clamped to the server's
	// actual upload_max_filesize/post_max_size) — never a hardcoded number. See
	// WPMediaVerseBridge::media_max_bytes().
	'maxSizeMB' => \BuddyNext\Bridges\WPMediaVerseBridge::media_max_mb( $bn_mu_owner_id ),
	// A space upload is shared with the space; a profile upload starts at the site's default.
	'privacy'   => $bn_mu_is_space ? 'space' : $bn_mu_audience,
	'staged'    => array(),
	'hasStaged' => false,
	'dragOver'  => false,
	'uploading' => false,
	'errorMsg'  => '',
	't'         => array(
		'badType'               => __( 'Only images, video and audio can be uploaded.', 'buddynext' ),
		/* translators: %d: maximum upload size in megabytes. */
		'tooLarge'              => __( 'File is larger than the %d MB allowed.', 'buddynext' ),
		/* translators: %d: maximum number of files allowed per upload batch. */
		'tooMany'               => __( 'You can upload up to %d files at once.', 'buddynext' ),
		'failed'                => __( 'Upload failed.', 'buddynext' ),
		'notShared'             => __( 'Your files are uploaded, but the post was not shared. Press Upload to try again.', 'buddynext' ),
		'waiting'               => __( 'Waiting', 'buddynext' ),
		/* translators: %d: number of files uploaded. */
		'uploaded'              => __( '%d uploaded.', 'buddynext' ),
		/* translators: %d: number of files uploaded and posted to the feed. */
		'shared'                => __( '%d uploaded and shared to your feed.', 'buddynext' ),
		/* translators: %d: number of files that were already in the library (duplicates). */
		'dup'                   => __( '%d already in your library.', 'buddynext' ),
		'someFailed'            => __( 'Some files could not be uploaded.', 'buddynext' ),
		'empty'                 => __( 'No media uploaded yet.', 'buddynext' ),
		'remove'                => __( 'Remove', 'buddynext' ),
		'confirmDeleteTitle'    => __( 'Remove this media?', 'buddynext' ),
		'confirmDeleteBody'     => __( 'It moves to the trash and no longer shows on this site. A site administrator can restore it.', 'buddynext' ),
		'confirmDeleteInPost'   => __( 'A post with no other media is hidden too, and comes back with its text and comments if this is restored.', 'buddynext' ),
		/* translators: %s: comma-separated list of space album names. */
		'confirmDeleteInSpaces' => __( 'It will also be removed from these space albums: %s', 'buddynext' ),
		'removed'               => __( 'Media removed', 'buddynext' ),
		'removeFailed'          => __( 'Could not remove.', 'buddynext' ),
	),
);
?>
<div class="bn-card bn-mu"
	data-wp-interactive="buddynext/media"
	<?php
	echo wp_interactivity_data_wp_context( $bn_mu_ctx ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- helper returns an escaped attribute.
	?>
	data-wp-init="callbacks.initComposer">

	<div class="bn-mu__dropzone"
		role="button"
		tabindex="0"
		aria-label="<?php esc_attr_e( 'Add photos, video or audio', 'buddynext' ); ?>"
		data-wp-class--bn-mu__dropzone--drag="context.dragOver"
		data-wp-on--click="actions.openPicker"
		data-wp-on--keydown="actions.openPicker"
		data-wp-on--dragover="actions.onDragOver"
		data-wp-on--dragleave="actions.onDragLeave"
		data-wp-on--drop="actions.onDrop">
		<span class="bn-mu__dropzone-icon" aria-hidden="true"><?php buddynext_icon( 'upload' ); ?></span>
		<span class="bn-mu__dropzone-title"><?php esc_html_e( 'Drag files here or click to upload', 'buddynext' ); ?></span>
		<span class="bn-mu__dropzone-hint">
		<?php
			/* translators: %s: most files one upload may hold. */
			echo esc_html( sprintf( __( 'Photos, video or audio · up to %s at once', 'buddynext' ), number_format_i18n( $bn_mu_max ) ) );
		?>
		</span>
		<span class="bn-mu__dropzone-error" role="alert" hidden
			data-wp-text="context.errorMsg"
			data-wp-bind--hidden="!context.errorMsg"></span>
		<input class="bn-mu-input" type="file" accept="image/*,video/*,audio/*" multiple
			data-wp-on--change="actions.onFileSelect" hidden />
	</div>

	<div class="bn-mu__staged" data-wp-bind--hidden="!context.hasStaged">
		<div class="bn-mu__staged-grid">
			<template data-wp-each="context.staged" data-wp-each-key="context.item.name">
				<div class="bn-mu-file" data-wp-bind--data-index="context.item.idx"
					data-wp-class--bn-mu-file--error="context.item.isError">
					<img class="bn-mu-file__thumb" alt="" decoding="async"
						data-wp-bind--hidden="!context.item.isImage"
						data-wp-bind--src="context.item.preview" />
					<span class="bn-mu-file__skeleton" aria-hidden="true"
						data-wp-bind--hidden="!context.item.thumbLoading"></span>
					<span class="bn-mu-file__placeholder" aria-hidden="true"
						data-wp-bind--hidden="context.item.isImage"
						data-wp-text="context.item.kind"></span>

					<span class="bn-mu-file__status bn-mu-file__status--uploading"
						data-wp-bind--hidden="!context.item.isUploading"></span>
					<span class="bn-mu-file__percent" aria-hidden="true"
						data-wp-bind--hidden="!context.item.showPercent"
						data-wp-text="context.item.percentText"></span>
					<span class="bn-mu-file__status bn-mu-file__status--done"
						data-wp-bind--hidden="!context.item.isDone">&#10003;</span>

					<button type="button" class="bn-mu-file__remove"
						aria-label="<?php esc_attr_e( 'Remove file', 'buddynext' ); ?>"
						data-wp-bind--hidden="context.item.isUploading"
						data-wp-on--click="actions.removeStaged"><?php buddynext_icon( 'x' ); ?></button>

					<span class="bn-mu-file__error"
						data-wp-bind--hidden="!context.item.isError"
						data-wp-text="context.item.error"></span>
				</div>
			</template>
		</div>

		<div class="bn-mu__bar">
			<?php if ( $bn_mu_is_space ) : ?>
				<span class="bn-mu__privacy bn-mu__privacy--fixed">
					<span class="bn-mu__privacy-icon" aria-hidden="true"><?php buddynext_icon( 'users' ); ?></span>
					<span class="bn-mu__privacy-label"><?php esc_html_e( 'Shared with this space', 'buddynext' ); ?></span>
				</span>
			<?php elseif ( ! $bn_mu_may_choose ) : ?>
				<span class="bn-mu__privacy bn-mu__privacy--fixed">
					<span class="bn-mu__privacy-icon" aria-hidden="true"><?php buddynext_icon( 'lock' ); ?></span>
					<span class="bn-mu__privacy-label">
					<?php
						/* translators: %s: audience, e.g. "Only me". */
						echo esc_html( sprintf( __( 'Who can see this: %s. The site owner sets this.', 'buddynext' ), $bn_mu_audiences[ $bn_mu_audience ] ) );
					?>
					</span>
				</span>
			<?php else : ?>
				<label class="bn-mu__privacy">
					<span class="bn-mu__privacy-label"><?php esc_html_e( 'Who can see this', 'buddynext' ); ?></span>
					<select class="bn-input bn-mu__privacy-select" data-wp-on--change="actions.setPrivacy">
						<?php foreach ( $bn_mu_audiences as $bn_mu_value => $bn_mu_label ) : ?>
							<option value="<?php echo esc_attr( $bn_mu_value ); ?>"<?php selected( $bn_mu_audience, $bn_mu_value ); ?>><?php echo esc_html( $bn_mu_label ); ?></option>
						<?php endforeach; ?>
					</select>
				</label>
			<?php endif; ?>
			<div class="bn-mu__actions">
				<button type="button" class="bn-btn" data-variant="ghost"
					data-wp-on--click="actions.clearStaged"
					data-wp-bind--hidden="context.uploading">
					<?php esc_html_e( 'Clear', 'buddynext' ); ?>
				</button>
				<button type="button" class="bn-btn" data-variant="primary"
					data-wp-on--click="actions.startUpload"
					data-wp-bind--disabled="!state.canUpload">
					<span data-wp-bind--hidden="context.uploading"><?php esc_html_e( 'Upload', 'buddynext' ); ?></span>
					<span data-wp-bind--hidden="!context.uploading" hidden><?php esc_html_e( 'Uploading…', 'buddynext' ); ?></span>
				</button>
			</div>
		</div>
	</div>
</div>
