<?php
/**
 * Profile Media tab — unified BuddyNext island (`buddynext/media-albums`).
 *
 * Provides the Media | Albums sub-nav and the full albums surface (cards, create
 * modal, detail view, add-media picker). The upload composer keeps its own
 * self-contained island (`buddynext/media`) nested inside the Media view; the
 * gallery region is refreshed by that composer. Engine access is via the
 * BuddyNext album endpoints only — no WPMediaVerse markup/CSS/JS.
 *
 * @var int   $bn_mt_owner_id  Profile owner user id.
 * @var bool  $bn_mt_is_owner  Whether the viewer owns this profile.
 * @var int[] $bn_mt_media_ids Initial media ids for the gallery (server-rendered).
 * @var array  $bn_mt_pager     more_url / next_url from FeedWindow::links() for the Load more and Older media links.
 *
 * @package BuddyNext
 */

defined( 'ABSPATH' ) || exit;

$bn_mt_owner_id = isset( $bn_mt_owner_id ) ? (int) $bn_mt_owner_id : 0;
$bn_mt_is_owner = isset( $bn_mt_is_owner ) ? (bool) $bn_mt_is_owner : false;
// Non-zero when this gallery belongs to a SPACE rather than a member. The same
// template and the same store serve both; only the owner of the collection
// differs, so the scope travels in the context rather than in a second copy of
// this file.
$bn_mt_space_id  = isset( $bn_mt_space_id ) ? (int) $bn_mt_space_id : 0;
$bn_mt_media_ids = isset( $bn_mt_media_ids ) ? (array) $bn_mt_media_ids : array();
$bn_mt_pager     = isset( $bn_mt_pager ) && is_array( $bn_mt_pager ) ? $bn_mt_pager : array();
// In a space, who may add to an album and who may edit it differ per album, and neither is "may create one here":
// the open album says which buttons show (GET /albums/{id}: can_add, is_owner, can_delete).
$bn_mt_album_tools = $bn_mt_is_owner || ( $bn_mt_space_id > 0 && is_user_logged_in() );
// Upload controls only for someone the site lets upload (MediaVerse "Who can
// upload media"); a member who may not upload still manages what they have.
$bn_mt_can_upload = \BuddyNext\Media\MediaClient::can_upload( get_current_user_id() );
// Owner control: the Albums sub-view can be hidden via BuddyNext -> Integrations
// (Media -> Albums sub-tab). Default on. When off, only the flat Media gallery shows.
$bn_mt_albums_enabled = ! isset( $bn_mt_albums_enabled ) || (bool) $bn_mt_albums_enabled;

// Whether members may pick an album's privacy, asked once for the context and the form below.
$bn_mt_may_choose = \BuddyNext\Bridges\WPMediaVerseBridge::members_may_choose_privacy();

$bn_mt_ctx = array(
	'restNonce'            => wp_create_nonce( 'wp_rest' ),
	'ownerId'              => $bn_mt_owner_id,
	'spaceId'              => $bn_mt_space_id,
	// For a space this means "may create albums here", which the space's own
	// album_creators setting decides - not "owns this profile".
	'isOwner'              => $bn_mt_is_owner,
	'view'                 => 'media',
	'albums'               => array(),
	'hasAlbums'            => false,
	'albumsLoaded'         => false,
	'albumsPage'           => 1,
	'albumsHasMore'        => false,
	'albumsLoadingMore'    => false,
	'albumOpen'            => false,
	'activeAlbumId'        => 0,
	'activeAlbumTitle'     => '',
	'activeAlbumCount'     => '',
	'activeAlbumDesc'      => '',
	'activeAlbumPrivacy'   => 'public',
	'activeAlbumIsOwner'   => false,
	'activeAlbumCanAdd'    => false,
	'activeAlbumCanDelete' => false,
	'createOpen'           => false,
	'editingAlbumId'       => 0,
	'creating'             => false,
	'createTitle'          => '',
	'createDesc'           => '',
	'createPrivacy'        => 'public',
	// False when the site owner has locked privacy: the form then sends none, because the
	// engine refuses a change to an album's level.
	'canChoosePrivacy'     => $bn_mt_may_choose,
	'pickerOpen'           => false,
	// True while an in-picker upload is in flight — disables the file input and shows
	// the "Uploading…" note, so a member cannot fire a second batch mid-upload.
	'pickerUploading'      => false,
	'pickerPercent'        => 0,
	'pickerIndex'          => 0,
	'pickerTotal'          => 0,
	// The album picker uploads as the viewer, against the same ceiling as every
	// other media upload. See WPMediaVerseBridge::media_max_bytes().
	'maxSizeMB'            => \BuddyNext\Bridges\WPMediaVerseBridge::media_max_mb( get_current_user_id() ),
	't'                    => array(
		'badType'                 => __( 'Only images, video and audio can be uploaded.', 'buddynext' ),
		/* translators: %d: maximum upload size in megabytes. */
		'tooLarge'                => __( 'File is larger than the %d MB allowed.', 'buddynext' ),
		'oneItem'                 => __( '1 item', 'buddynext' ),
		/* translators: %d: number of items. */
		'nItems'                  => __( '%d items', 'buddynext' ),
		'albumCreated'            => __( 'Album created', 'buddynext' ),
		'albumSaved'              => __( 'Album updated', 'buddynext' ),
		'createFailed'            => __( 'Could not save the album.', 'buddynext' ),
		'confirmDeleteAlbum'      => __( 'Delete this album? The photos stay in your media.', 'buddynext' ),
		'confirmDeleteAlbumTitle' => __( 'Delete this album?', 'buddynext' ),
		'confirmDeleteAlbumBody'  => __( 'The photos stay in your media.', 'buddynext' ),
		'delete'                  => __( 'Delete', 'buddynext' ),
		'albumDeleted'            => __( 'Album deleted', 'buddynext' ),
		'deleteFailed'            => __( 'Could not delete the album.', 'buddynext' ),
		'setCover'                => __( 'Set as cover', 'buddynext' ),
		'coverSet'                => __( 'Cover updated', 'buddynext' ),
		'coverFailed'             => __( 'Could not set the cover.', 'buddynext' ),
		'added'                   => __( 'Added to album', 'buddynext' ),
		'addFailed'               => __( 'Could not add media.', 'buddynext' ),
		'uploadFailed'            => __( 'Could not upload that file.', 'buddynext' ),
		'uploadedOne'             => __( 'Uploaded and selected. Choose Add to put it in the album.', 'buddynext' ),
		'uploadedMany'            => __( 'Uploaded and selected. Choose Add to put them in the album.', 'buddynext' ),
		'emptyAlbum'              => __( 'This album is empty.', 'buddynext' ),
		'removeFromAlbum'         => __( 'Remove from album', 'buddynext' ),
		'confirmRemove'           => __( 'Remove this from the album?', 'buddynext' ),
		'removedFromAlbum'        => __( 'Removed from album', 'buddynext' ),
		'removeFailed'            => __( 'Could not remove.', 'buddynext' ),
	),
);
?>
<div class="bn-media-shell"
	data-wp-interactive="buddynext/media-albums"
	<?php
	echo wp_interactivity_data_wp_context( $bn_mt_ctx ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- helper returns an escaped attribute.
	// Skip the albums init (no REST load) when the owner has hidden the Albums sub-tab.
	if ( $bn_mt_albums_enabled ) {
		echo ' data-wp-init="callbacks.initAlbums"';
	}
	?>
	>

	<?php if ( $bn_mt_albums_enabled ) : ?>
	<div class="bn-media-subnav" role="tablist" aria-label="<?php esc_attr_e( 'Media views', 'buddynext' ); ?>">
		<button type="button" class="bn-media-subnav__tab" role="tab"
			data-wp-bind--aria-selected="state.viewIsMedia"
			data-wp-class--bn-media-subnav__tab--active="state.viewIsMedia"
			data-wp-on--click="actions.showMedia"><?php esc_html_e( 'Media', 'buddynext' ); ?></button>
		<button type="button" class="bn-media-subnav__tab" role="tab"
			data-wp-bind--aria-selected="state.viewIsAlbums"
			data-wp-class--bn-media-subnav__tab--active="state.viewIsAlbums"
			data-wp-on--click="actions.showAlbums"><?php esc_html_e( 'Albums', 'buddynext' ); ?></button>
	</div>
	<?php endif; ?>

	<?php // ── MEDIA VIEW ─────────────────────────────────────────────────────── ?>
	<div class="bn-media-view" data-wp-bind--hidden="!state.viewIsMedia">
		<?php
		if ( $bn_mt_is_owner && $bn_mt_can_upload ) {
			buddynext_get_template(
				'partials/media-upload-composer.php',
				array(
					'bn_mu_owner_id' => $bn_mt_owner_id,
					// On a space Media tab this is the space id, so the composer files
					// each photo to the space drive and posts the batch to the space
					// (not the uploader's personal drive + the global feed). 0 on a
					// profile Media tab.
					'bn_mu_space_id' => $bn_mt_space_id,
				)
			);
		}
		echo '<div class="bn-media-grid-region" data-bn-media-region data-bn-owner="' . esc_attr( $bn_mt_is_owner ? '1' : '0' ) . '" data-bn-can-delete="' . esc_attr( \BuddyNext\Media\MediaClient::can_trash( get_current_user_id(), get_current_user_id() ) ? '1' : '0' ) . '">';
		if ( ! empty( $bn_mt_media_ids ) ) {
			echo '<div class="bn-card bn-profile-media-card">';
			echo \BuddyNext\Media\MediaRenderer::gallery( array_map( 'absint', $bn_mt_media_ids ), array( 'user_id' => $bn_mt_owner_id ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- MediaRenderer emits pre-sanitized markup.
			// Load more (the page grows), then Older media from the cursor: the one list pager every feed uses.
			buddynext_get_template(
				'parts/feed-load-more.php',
				array(
					'more_url'   => (string) ( $bn_mt_pager['more_url'] ?? '' ),
					'next_url'   => (string) ( $bn_mt_pager['next_url'] ?? '' ),
					'next_label' => __( 'Older media', 'buddynext' ),
				)
			);
			echo '</div>';
		} else {
			?>
			<div class="bn-empty-state">
				<div class="bn-empty-icon" aria-hidden="true"><?php buddynext_icon( 'image' ); ?></div>
				<div class="bn-empty-title"><?php esc_html_e( 'No media uploaded yet.', 'buddynext' ); ?></div>
			</div>
			<?php
		}
		echo '</div>';
		?>
	</div>

	<?php // ── ALBUMS VIEW ────────────────────────────────────────────────────── ?>
	<div class="bn-media-view" data-wp-bind--hidden="!state.viewIsAlbums">

		<div class="bn-album-list" data-wp-bind--hidden="state.albumOpen">
			<?php if ( $bn_mt_is_owner ) : ?>
			<div class="bn-album-list__head">
				<button type="button" class="bn-btn" data-variant="primary" data-wp-on--click="actions.openCreateAlbum">
					<span class="bn-btn__icon" aria-hidden="true"><?php buddynext_icon( 'folder-plus' ); ?></span>
					<?php esc_html_e( 'New album', 'buddynext' ); ?>
				</button>
			</div>
			<?php endif; ?>

			<div class="bn-album-grid">
				<template data-wp-each="context.albums" data-wp-each-key="context.item.id">
					<button type="button" class="bn-album-card"
						data-wp-bind--data-album-id="context.item.id"
						data-wp-on--click="actions.openAlbum">
						<span class="bn-album-card__cover">
							<img class="bn-album-card__img" alt="" decoding="async"
								data-wp-bind--hidden="!context.item.hasCover"
								data-wp-bind--src="context.item.cover" />
							<span class="bn-album-card__ph" aria-hidden="true"
								data-wp-bind--hidden="context.item.hasCover"><?php buddynext_icon( 'image' ); ?></span>
						</span>
						<span class="bn-album-card__title" data-wp-text="context.item.title"></span>
						<span class="bn-album-card__count" data-wp-text="context.item.countLabel"></span>
					</button>
				</template>
			</div>

			<div class="bn-album-more" data-wp-bind--hidden="!context.albumsHasMore">
				<button type="button" class="bn-btn" data-variant="secondary" data-wp-on--click="actions.loadMoreAlbums" data-wp-bind--disabled="context.albumsLoadingMore">
					<?php esc_html_e( 'Load more albums', 'buddynext' ); ?>
				</button>
			</div>

			<div class="bn-empty-state" data-wp-bind--hidden="state.hasAlbums">
				<div class="bn-empty-icon" aria-hidden="true"><?php buddynext_icon( 'folder' ); ?></div>
				<div class="bn-empty-title"><?php esc_html_e( 'No albums yet.', 'buddynext' ); ?></div>
			</div>
		</div>

		<div class="bn-album-detail" data-wp-bind--hidden="!state.albumOpen">
			<div class="bn-album-detail__head">
				<button type="button" class="bn-btn" data-variant="ghost" data-wp-on--click="actions.closeAlbum">
					<span class="bn-btn__icon" aria-hidden="true"><?php buddynext_icon( 'arrow-left' ); ?></span>
					<?php esc_html_e( 'Albums', 'buddynext' ); ?>
				</button>
				<span class="bn-album-detail__title" data-wp-text="context.activeAlbumTitle"></span>
				<span class="bn-album-detail__count" data-wp-text="context.activeAlbumCount"></span>
				<?php if ( $bn_mt_album_tools ) : ?>
				<div class="bn-album-detail__actions">
					<button type="button" class="bn-btn" data-variant="secondary" data-wp-on--click="actions.openAddMedia" data-wp-bind--hidden="!context.activeAlbumCanAdd">
						<?php esc_html_e( 'Add media', 'buddynext' ); ?>
					</button>
					<button type="button" class="bn-btn" data-variant="ghost" data-wp-on--click="actions.openEditAlbum" data-wp-bind--hidden="!context.activeAlbumIsOwner">
						<?php esc_html_e( 'Edit', 'buddynext' ); ?>
					</button>
					<button type="button" class="bn-btn" data-variant="ghost" data-wp-on--click="actions.deleteAlbum" data-wp-bind--hidden="!context.activeAlbumCanDelete">
						<?php esc_html_e( 'Delete', 'buddynext' ); ?>
					</button>
				</div>
				<?php endif; ?>
			</div>
			<div class="bn-album-detail__grid" data-bn-album-grid></div>
			<div class="bn-album-more" data-bn-album-more-wrap hidden>
				<button type="button" class="bn-btn" data-variant="secondary" data-bn-album-more><?php esc_html_e( 'Load more photos', 'buddynext' ); ?></button>
			</div>
		</div>
	</div>

	<?php if ( $bn_mt_album_tools ) : ?>
		<?php // ── CREATE ALBUM MODAL ─────────────────────────────────────────────── ?>
	<div class="bn-modal-backdrop bn-album-modal is-hidden" data-wp-class--is-hidden="!context.createOpen">
		<div class="bn-modal__panel" data-size="sm" role="dialog" aria-modal="true" aria-label="<?php esc_attr_e( 'New album', 'buddynext' ); ?>">
			<div class="bn-modal__head">
				<h3 class="bn-modal__title">
					<span data-wp-bind--hidden="state.isEditing"><?php esc_html_e( 'New album', 'buddynext' ); ?></span>
					<span data-wp-bind--hidden="!state.isEditing" hidden><?php esc_html_e( 'Edit album', 'buddynext' ); ?></span>
				</h3>
				<button type="button" class="bn-modal__close" aria-label="<?php esc_attr_e( 'Close', 'buddynext' ); ?>" data-wp-on--click="actions.closeCreateAlbum"><?php buddynext_icon( 'x' ); ?></button>
			</div>
			<div class="bn-modal__body">
				<label class="bn-field">
					<span class="bn-field__label"><?php esc_html_e( 'Name', 'buddynext' ); ?></span>
					<input class="bn-input" type="text" maxlength="120"
						placeholder="<?php esc_attr_e( 'For example: Summer trip', 'buddynext' ); ?>"
						data-wp-bind--value="context.createTitle"
						data-wp-on--input="actions.setCreateTitle" />
				</label>
				<label class="bn-field">
					<span class="bn-field__label"><?php esc_html_e( 'Description', 'buddynext' ); ?></span>
					<textarea class="bn-input" rows="2" data-wp-bind--value="context.createDesc" data-wp-on--input="actions.setCreateDesc"></textarea>
				</label>
				<?php if ( $bn_mt_space_id > 0 ) : ?>
					<?php
					// A space album has NO privacy control of its own - the space
					// decides who can see it. Offering the choice here rendered a
					// control that was told it saved and then governed nothing,
					// which is worse than no control: a member could mark an album
					// "Only me" and have it served to everyone who can see an open
					// space. Say what governs it instead.
					?>
					<p class="bn-album-privacy-note">
						<?php esc_html_e( 'Who can see this album is decided by the space. Members who can see the space can see its albums.', 'buddynext' ); ?>
					</p>
				<?php elseif ( ! $bn_mt_may_choose ) : ?>
					<?php // Locked by the site owner: MediaVerse gives every album the site default and refuses a change. ?>
					<p class="bn-album-privacy-note">
						<?php esc_html_e( 'The site owner sets who can see albums.', 'buddynext' ); ?>
					</p>
				<?php else : ?>
					<label class="bn-field">
						<span class="bn-field__label"><?php esc_html_e( 'Who can see this', 'buddynext' ); ?></span>
						<select class="bn-input bn-album-privacy-select" data-wp-on--change="actions.setCreatePrivacy">
							<option value="public"><?php esc_html_e( 'Public', 'buddynext' ); ?></option>
							<option value="members"><?php esc_html_e( 'Members', 'buddynext' ); ?></option>
							<option value="private"><?php esc_html_e( 'Only me', 'buddynext' ); ?></option>
						</select>
					</label>
				<?php endif; ?>
			</div>
			<div class="bn-modal__foot">
				<button type="button" class="bn-btn" data-variant="ghost" data-wp-on--click="actions.closeCreateAlbum"><?php esc_html_e( 'Cancel', 'buddynext' ); ?></button>
				<button type="button" class="bn-btn" data-variant="primary"
					data-wp-bind--disabled="!state.createValid"
					data-wp-on--click="actions.submitCreateAlbum">
					<span data-wp-bind--hidden="state.isEditing"><?php esc_html_e( 'Create', 'buddynext' ); ?></span>
					<span data-wp-bind--hidden="!state.isEditing" hidden><?php esc_html_e( 'Save', 'buddynext' ); ?></span>
				</button>
			</div>
		</div>
	</div>

		<?php // ── ADD-MEDIA PICKER MODAL ─────────────────────────────────────────── ?>
	<div class="bn-modal-backdrop bn-album-picker is-hidden" data-wp-class--is-hidden="!context.pickerOpen">
		<div class="bn-modal__panel" data-size="lg" role="dialog" aria-modal="true" aria-label="<?php esc_attr_e( 'Add media', 'buddynext' ); ?>">
			<div class="bn-modal__head">
				<h3 class="bn-modal__title"><?php esc_html_e( 'Add media to album', 'buddynext' ); ?></h3>
				<button type="button" class="bn-modal__close" aria-label="<?php esc_attr_e( 'Close', 'buddynext' ); ?>" data-wp-on--click="actions.closeAddMedia"><?php buddynext_icon( 'x' ); ?></button>
			</div>
			<div class="bn-modal__body bn-album-picker__body">
				<?php
				// Upload from the device, right here. The picker used to offer ONLY
				// already-uploaded media, so a member adding a photo to an album had to
				// leave, upload it on the Media tab, come back and find it — a dead end
				// dressed up as a workflow. The file input goes through the SAME upload
				// path as the composer; what lands is pre-selected, so "Add" just works.
				?>
				<?php if ( $bn_mt_can_upload ) : ?>
				<div class="bn-album-picker__actions">
					<label class="bn-btn bn-album-picker__upload" data-variant="secondary">
						<?php buddynext_icon( 'upload', 'bn-album-picker__upload-icon' ); ?>
						<span><?php esc_html_e( 'Upload from device', 'buddynext' ); ?></span>
						<input
							class="bn-album-picker__upload-input"
							type="file"
							accept="image/*,video/*,audio/*"
							multiple
							data-wp-on--change="actions.uploadToPicker"
							data-wp-bind--disabled="context.pickerUploading"
						>
					</label>
					<span class="bn-album-picker__uploading" data-wp-class--is-hidden="!context.pickerUploading">
						<span class="bn-album-picker__spinner" aria-hidden="true"></span>
						<?php esc_html_e( 'Uploading…', 'buddynext' ); ?>
						<span class="bn-album-picker__percent" aria-hidden="true" data-wp-text="state.pickerPercentText"></span>
					</span>
				</div>
				<p class="bn-album-picker__hint"><?php esc_html_e( 'Tap media to select, or upload something new.', 'buddynext' ); ?></p>
				<?php endif; ?>
				<p class="bn-album-picker__hint"><?php esc_html_e( 'A photo can be in one album. Adding it here moves it, and this album decides who can see it.', 'buddynext' ); ?></p>
				<div class="bn-album-picker__grid" data-bn-picker-grid></div>
			</div>
			<div class="bn-modal__foot">
				<button type="button" class="bn-btn" data-variant="ghost" data-wp-on--click="actions.closeAddMedia"><?php esc_html_e( 'Cancel', 'buddynext' ); ?></button>
				<button type="button" class="bn-btn" data-variant="primary" data-bn-picker-confirm disabled data-wp-on--click="actions.confirmAddMedia">
					<?php esc_html_e( 'Add', 'buddynext' ); ?><span data-bn-picker-count></span>
				</button>
			</div>
		</div>
	</div>
	<?php endif; ?>
</div>
