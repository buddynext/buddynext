<?php
/**
 * Enqueue BuddyNext-native media assets (grid/tile styles + lightbox).
 *
 * BuddyNext owns its media UX — these are BN assets, never WPMediaVerse's. The
 * lightbox is a small vanilla script + a footer shell, loaded on BuddyNext
 * front-end pages so any media tile (feed, single post, profile, space) opens
 * in the BN lightbox.
 *
 * @package BuddyNext\Media
 */

declare( strict_types=1 );

namespace BuddyNext\Media;

/**
 * Registers + enqueues BN media assets on the front end.
 */
class MediaAssets {

	/**
	 * Hook registration.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue' ) );
		add_action( 'wp_footer', array( $this, 'render_shell' ) );
	}

	/**
	 * Whether we are on a BuddyNext front-end page.
	 *
	 * @return bool
	 */
	private function is_bn_front(): bool {
		return ! is_admin() && did_action( 'buddynext_loaded' ) > 0;
	}

	/**
	 * Enqueue the media stylesheet + lightbox script.
	 *
	 * @return void
	 */
	public function enqueue(): void {
		if ( ! $this->is_bn_front() ) {
			return;
		}

		$base_ver = defined( 'BUDDYNEXT_VERSION' ) ? (string) BUDDYNEXT_VERSION : '';
		$url      = defined( 'BUDDYNEXT_URL' ) ? BUDDYNEXT_URL : plugins_url( '/', dirname( __DIR__ ) );
		$dir      = defined( 'BUDDYNEXT_DIR' ) ? BUDDYNEXT_DIR : plugin_dir_path( dirname( __DIR__ ) );

		// Cache-bust on file mtime so CSS/JS edits reach the browser without a
		// plugin version bump (the version string stays fixed pre-release).
		$css_path = $dir . 'assets/css/bn-media.css';
		$js_path  = $dir . 'assets/js/media/lightbox.js';
		$css_ver  = file_exists( $css_path ) ? $base_ver . '.' . (string) filemtime( $css_path ) : $base_ver;
		$js_ver   = file_exists( $js_path ) ? $base_ver . '.' . (string) filemtime( $js_path ) : $base_ver;

		// bn-base, like every other BuddyNext feature stylesheet: bn-media.css
		// authors against the --bn-* tokens bn-base defines, so it has to load
		// after it. Declared here rather than left to enqueue order, because
		// order is not a guarantee — a stylesheet reached through a block gets
		// hoisted into the head by WordPress 6.9's wp_hoist_late_printed_styles()
		// and can land above anything it does not name as a dependency.
		wp_enqueue_style(
			'bn-media',
			$url . 'assets/css/bn-media.css',
			array( 'bn-base' ),
			$css_ver
		);

		wp_enqueue_script(
			'bn-media-lightbox',
			$url . 'assets/js/media/lightbox.js',
			array( 'wp-i18n' ),
			$js_ver,
			true
		);
		wp_set_script_translations( 'bn-media-lightbox', 'buddynext', BUDDYNEXT_DIR . 'languages' );
		if ( is_user_logged_in() ) {
			// "Use as profile / cover photo" in the viewer (registered in AssetService).
			wp_enqueue_script_module( '@buddynext/use-photo' );
		}

		// Playable video and audio feed cards (MediaRenderer::feed_card). Delegated, so it needs no init.
		$card_js = $dir . 'assets/js/media/card-player.js';
		wp_enqueue_script(
			'bn-media-card-player',
			$url . 'assets/js/media/card-player.js',
			array(),
			file_exists( $card_js ) ? $base_ver . '.' . (string) filemtime( $card_js ) : $base_ver,
			true
		);

		// Config for the interactive lightbox. It consumes WPMediaVerse at the
		// API level only — reactions / comments / favorite / view all hit the
		// engine REST routes (mvs/v1/media/{id}/...). The reaction set mirrors
		// BuddyNext's own feed reactions so the UX is consistent.
		wp_localize_script(
			'bn-media-lightbox',
			'bnMedia',
			array(
				'mvsRest'          => esc_url_raw( rest_url( 'mvs/v1' ) ),
				'nonce'            => wp_create_nonce( 'wp_rest' ),
				'userId'           => get_current_user_id(),
				'canSavePost'      => buddynext_feature_enabled( 'bookmarks' ),
				// Media reporting is WPMediaVerse's own owner setting (on by default). Ask it, so an
				// owner who turns it off gets no Report button rather than one that answers 403.
				'canReport'        => class_exists( '\\WPMediaVerse\\Social\\ReportService' ) && \WPMediaVerse\Social\ReportService::reports_enabled(),
				// MediaVerse's own download rule for a photo with no per-item opt-out, i.e. the site switch. Off means
				// no item may allow downloads, so the Edit panel offers no box.
				'downloadsOn'      => self::site_downloads_on(),
				// The levels the Edit panel offers. MediaVerse Pro adds them to each media response; MediaVerse
				// Free alone does not, so its own list (the one its pickers print) is handed over here and the
				// panel is never left with an empty select. Empty when MediaVerse is not available.
				'privacyChoices'   => self::mediaverse_privacy_choices(),
				// False when the site owner has locked privacy: the Edit panel then offers no choice.
				'canChoosePrivacy' => \BuddyNext\Bridges\WPMediaVerseBridge::members_may_choose_privacy(),
				// MediaVerse Pro labels its friends level "Friends Only"; here it is Connections.
				'connectionsLabel' => __( 'Connections Only', 'buddynext' ),
				'reactionTypes'    => array( 'like', 'love', 'haha', 'wow', 'sad', 'angry' ),
				'i18n'             => array(
					'view'                 => __( 'view', 'buddynext' ),
					'views'                => __( 'views', 'buddynext' ),
					// Neutral: the same panel shows photos, videos and audio.
					'noComments'           => __( 'No comments yet.', 'buddynext' ),
					'allComments'          => __( 'View all comments on the post', 'buddynext' ),
					'loginPrompt'          => __( 'Log in to react and comment.', 'buddynext' ),
					'posting'              => __( 'Posting…', 'buddynext' ),
					// Read by lightbox.js when the clipboard API is unavailable; the key
					// was missing so the manual-copy prompt always rendered its English fallback.
					'copyManual'           => __( 'Copy this link: ', 'buddynext' ),
					// The lightbox Save control. It bookmarks the POST the photo
					// belongs to, so these are deliberately the same words the feed
					// card's Save uses - one icon, one saved list, one vocabulary.
					// It used to open a MediaVerse Pro collections panel and needed
					// a string explaining why it could not; there is no such state
					// now, because the control only renders where a post exists.
					'save'                 => __( 'Save', 'buddynext' ),
					'saved'                => __( 'Saved', 'buddynext' ),
					// "Use as profile / cover photo": media/use-photo.js and the crop and
					// reposition windows it opens read their words from here.
					'photoUnavailable'     => __( 'This photo could not be opened. Try again.', 'buddynext' ),
					'profilePhotoUpdated'  => __( 'Profile photo updated.', 'buddynext' ),
					'coverPhotoUpdated'    => __( 'Cover photo updated.', 'buddynext' ),
					'avatarSaveFailed'     => __( 'Avatar could not be saved', 'buddynext' ),
					'coverSaveFailed'      => __( 'Cover could not be saved', 'buddynext' ),
					'cropAvatar'           => __( 'Crop avatar', 'buddynext' ),
					'cropAvatarCanvas'     => __( 'Avatar preview. Use the arrow keys to move the picture.', 'buddynext' ),
					'positionAvatar'       => __( 'Position your avatar', 'buddynext' ),
					'avatarUnreadable'     => __( 'That picture could not be opened. Choose a different JPG, PNG, GIF or WebP file.', 'buddynext' ),
					'couldNotProcessImage' => __( 'Could not process the image. Try a different file.', 'buddynext' ),
					'repositionCover'      => __( 'Reposition cover photo', 'buddynext' ),
					'coverDragHint'        => __( 'Drag to reposition · scroll or use the slider to zoom', 'buddynext' ),
					'coverFraming'         => __( 'Cover framing. Use the arrow keys to move the picture, plus and minus to zoom.', 'buddynext' ),
					'coverPositionFailed'  => __( 'Could not save the position. Try again.', 'buddynext' ),
					'saving'               => __( 'Saving…', 'buddynext' ),
					'zoom'                 => __( 'Zoom', 'buddynext' ),
					'cancel'               => __( 'Cancel', 'buddynext' ),
					'apply'                => __( 'Apply', 'buddynext' ),
					'removedFromSaved'     => __( 'Removed from saved', 'buddynext' ),
					// The Edit panel: what Save did, and the privacy line when the owner has locked it.
					'changesSaved'         => __( 'Changes saved', 'buddynext' ),
					'changesFailed'        => __( 'Could not save your changes. Try again.', 'buddynext' ),
					'privacyLocked'        => __( 'The site owner sets who can see media.', 'buddynext' ),
					/* translators: %s: album title */
					'privacyFollowsAlbum'  => __( 'The album "%s" sets who can see this. Change the album\'s privacy, or take this out of the album.', 'buddynext' ),
					'openAlbum'            => __( 'Open the album', 'buddynext' ),
					'keepCurrent'          => __( 'Keep the current setting', 'buddynext' ),
					// Who may see a "Specific People" item (MediaVerse Pro).
					'people'               => __( 'People who can see this', 'buddynext' ),
					'peopleSearch'         => __( 'Search members by name', 'buddynext' ),
					'peopleNone'           => __( 'No members found.', 'buddynext' ),
					'peopleFailed'         => __( 'Could not search members. Try again.', 'buddynext' ),
					'peopleEmpty'          => __( 'Add at least one person, or choose another privacy setting.', 'buddynext' ),
					/* translators: %s: member name */
					'peopleRemove'         => __( 'Remove %s', 'buddynext' ),
					// Moderator "Remove from space" (unlink) confirm + result toasts.
					'unlinkConfirm'        => __( 'Remove this from the space?', 'buddynext' ),
					'unlinkBody'           => __( 'The member keeps their own copy.', 'buddynext' ),
					'unlinkAction'         => __( 'Remove', 'buddynext' ),
					'unlinkDone'           => __( 'Removed from the space', 'buddynext' ),
					'unlinkFail'           => __( 'Could not remove it from the space. Try again.', 'buddynext' ),
					// Owner Delete in the More menu.
					'deleteConfirm'        => __( 'Delete this media?', 'buddynext' ),
					'deleteBody'           => __( 'It moves to the trash and no longer shows on this site. A site administrator can restore it.', 'buddynext' ),
					'deleteInPost'         => __( 'A post with no other media is hidden too, and comes back with its text and comments if this is restored.', 'buddynext' ),
					/* translators: %s: comma-separated space album titles. */
					'deleteInSpaces'       => __( 'It will also be removed from these space albums: %s', 'buddynext' ),
					'deleteAction'         => __( 'Delete', 'buddynext' ),
					'deleteDone'           => __( 'Media deleted', 'buddynext' ),
					'deleteFail'           => __( 'Could not delete this media. Try again.', 'buddynext' ),
				),
			)
		);
	}

	/**
	 * Print the lightbox shell once in the footer.
	 *
	 * @return void
	 */
	public function render_shell(): void {
		if ( ! $this->is_bn_front() ) {
			return;
		}
		if ( function_exists( 'buddynext_get_template' ) ) {
			buddynext_get_template( 'partials/media-lightbox.php' );
		}
	}

	/**
	 * Whether the site lets photos, video and audio be downloaded at all, answered by MediaVerse's own rule.
	 *
	 * @return bool True when MediaVerse is absent too, so nothing is hidden on its behalf.
	 */
	private static function site_downloads_on(): bool {
		$rule = array( '\WPMediaVerse\Repository\MediaRepository', 'download_rule' );
		return ! is_callable( $rule ) || (bool) call_user_func( $rule, 'image', '', 0 );
	}

	/**
	 * MediaVerse's own list of privacy levels a member may choose (slug => label).
	 *
	 * @return array<string,string> Empty when MediaVerse is not active or does not expose the list.
	 */
	private static function mediaverse_privacy_choices(): array {
		$callback = array( '\\WPMediaVerse\\Core\\TemplateHelpers', 'privacy_choices' );
		if ( ! class_exists( $callback[0] ) || ! is_callable( $callback ) ) {
			return array();
		}

		$choices = $callback();

		return is_array( $choices ) ? array_map( 'strval', $choices ) : array();
	}
}
