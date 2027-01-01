<?php
/**
 * The single point of contact with the WPMediaVerse engine.
 *
 * BuddyNext consumes WPMediaVerse at the API level ONLY — never loading its JS
 * or CSS. Every engine call funnels through this client so the coupling lives in
 * one place; if a file outside includes/Media/ references the engine directly,
 * that is a leak to fix.
 *
 * All accessors degrade gracefully (return null/empty) when the engine is
 * absent or not yet booted, so BuddyNext never fatals without WPMediaVerse.
 *
 * @package BuddyNext\Media
 */

declare( strict_types=1 );

namespace BuddyNext\Media;

/**
 * Resolves WPMediaVerse container services for BuddyNext.
 */
class MediaClient {

	/**
	 * Whether the WPMediaVerse engine + its DI container are available.
	 *
	 * @return bool
	 */
	public static function available(): bool {
		return class_exists( '\WPMediaVerse\Core\Plugin' )
			&& method_exists( '\WPMediaVerse\Core\Plugin', 'container' );
	}

	/**
	 * A tab of MediaVerse's settings screen.
	 *
	 * @since 1.3.6
	 *
	 * @param string $tab Tab, e.g. 'general', 'social', 'moderation'.
	 * @return string
	 */
	public static function settings_url( string $tab ): string {
		return admin_url( 'admin.php?page=mvs-settings#' . $tab );
	}

	/**
	 * Whether stories can be shown: WPMediaVerse Pro registers its stories
	 * bar and the owner has Stories on (MediaVerse Pro > Stories).
	 *
	 * @return bool
	 */
	public static function stories_available(): bool {
		if ( ! self::available() || ! \WP_Block_Type_Registry::get_instance()->is_registered( 'mvs/pro-stories' ) ) {
			return false;
		}

		// The engine answers whether stories are on; an older engine without that
		// answer is asked through its option, as before.
		return is_callable( array( '\WPMediaVerse\Core\TemplateHelpers', 'stories_available' ) )
			? (bool) \WPMediaVerse\Core\TemplateHelpers::stories_available()
			: '1' === (string) get_option( 'mvs_stories_enabled', '0' );
	}

	/**
	 * May the signed-in member post a story? The engine owns the rule (its
	 * "Post stories" permission); an older engine has no such permission, so
	 * everyone who can see stories may post, as before.
	 *
	 * @return bool
	 */
	public static function can_post_story(): bool {
		if ( ! self::stories_available() ) {
			return false;
		}
		return is_callable( array( '\WPMediaVerse\Core\TemplateHelpers', 'can_post_story' ) )
			? \WPMediaVerse\Core\TemplateHelpers::can_post_story()
			: true;
	}

	/**
	 * How long a story stays up, as words. The engine reads the owner's setting;
	 * an older engine only ever had the fixed 24 hours.
	 *
	 * @return string
	 */
	public static function story_length_label(): string {
		return is_callable( array( '\WPMediaVerse\Core\TemplateHelpers', 'story_length_label' ) )
			? \WPMediaVerse\Core\TemplateHelpers::story_length_label()
			: __( '24 hours', 'buddynext' );
	}

	/**
	 * Whether a member may trash this media. The engine owns the rule: the same two
	 * capabilities decide its `can_delete` flag, so the control and the answer agree.
	 *
	 * @param int $author  The media's author.
	 * @param int $user_id The member asking.
	 * @return bool
	 */
	public static function can_trash( int $author, int $user_id ): bool {
		return user_can( $user_id, $author === $user_id ? 'delete_mvs_medias' : 'delete_others_mvs_medias' ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- The engine registers these.
	}

	/**
	 * May this member upload media?
	 *
	 * The owner decides in MediaVerse ("Who can upload media", stored as the
	 * upload_mvs_media capability per role); administrators always can. Every
	 * BuddyNext upload surface (composer, Media tab, albums) and POST /me/media
	 * ask this, so a member is never offered an upload the site does not allow.
	 *
	 * @param int $user_id Member (0 = logged out).
	 * @return bool
	 */
	public static function can_upload( int $user_id ): bool {
		return $user_id > 0
			&& self::available()
			&& ( user_can( $user_id, 'manage_options' ) || user_can( $user_id, 'upload_mvs_media' ) ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- MediaVerse's own capability.
	}

	/**
	 * Resolve a container service by key, guarded.
	 *
	 * @param string $key Container key.
	 * @return object|null
	 */
	private static function service( string $key ) {
		$resolved = null;

		if ( self::available() ) {
			try {
				$container = \WPMediaVerse\Core\Plugin::container();
				$resolved  = $container ? $container->get( $key ) : null;
			} catch ( \Throwable $e ) {
				$resolved = null;
			}
		}

		/**
		 * Filter a resolved WPMediaVerse container service.
		 *
		 * The single seam into the media boundary. Returning an object here
		 * substitutes an engine service, which is how the test suite covers media
		 * authorisation without booting WPMediaVerse, and how an alternative media
		 * engine can supply a compatible implementation.
		 *
		 * @since 1.1.1
		 *
		 * @param object|null $resolved Service resolved from the engine container, or null when absent.
		 * @param string      $key      Container key ('media_repository', 'upload', 'object_media', …).
		 */
		$filtered = apply_filters( 'buddynext_media_service', $resolved, $key );

		return is_object( $filtered ) ? $filtered : null;
	}

	/**
	 * The media repository (read API: signed URLs, media meta).
	 *
	 * @return object|null
	 */
	public static function repo() {
		return self::service( 'media_repository' );
	}

	/**
	 * Whether MediaVerse asks for the word check itself (mvs_member_text_check, 2.8.3), which the
	 * bridge answers on every door. An older one does not, and the caller checks.
	 *
	 * @since 1.3.6
	 *
	 * @return bool
	 */
	public static function checks_text(): bool {
		return class_exists( '\\WPMediaVerse\\Services\\MemberText' );
	}

	/**
	 * The upload service (write API: ingest a file → media_id). This is the same
	 * engine path the media REST endpoint uses, so server-side callers (e.g. the
	 * demo seeder) attach media exactly like a real upload. Null when absent.
	 *
	 * @return object|null
	 */
	public static function upload() {
		return self::service( 'upload' );
	}

	/**
	 * The media comment service (lightbox comments on a media item).
	 *
	 * @return object|null
	 */
	public static function comments() {
		return self::service( 'comments' );
	}

	/**
	 * The provider-neutral object↔media linkage service (engine 1.6.0).
	 *
	 * @return object|null
	 */
	public static function object_link() {
		return self::service( 'object_media' );
	}

	/**
	 * The messaging engine (conversations/messages).
	 *
	 * @return object|null
	 */
	public static function messaging() {
		return self::service( 'messaging' );
	}

	/**
	 * The album service (create/list/items/cover for mvs_album collections).
	 *
	 * @return object|null
	 */
	public static function albums() {
		return self::service( 'albums' );
	}

	/**
	 * Delete an album through MediaVerse's own door, DELETE /mvs/v1/albums/{id}.
	 *
	 * BuddyNext never deletes MediaVerse content itself (owner, 2026-12-04): the
	 * engine's route applies its own permission check and rate limit, and its
	 * delete releases the album's items and fires mvs_album_deleted. Dispatched
	 * in-process, so MediaVerse judges the member who asked for the delete.
	 *
	 * @param int $album_id Album (mvs_album) id.
	 * @param int $as_user  Member to act as when it is not the current user (a
	 *                      space deleted in a background job); 0 = current user.
	 * @return true|\WP_Error The engine's refusal is passed through unchanged.
	 */
	public static function delete_album( int $album_id, int $as_user = 0 ): bool|\WP_Error {
		$previous = get_current_user_id();
		$switch   = $as_user > 0 && $as_user !== $previous;
		if ( $switch ) {
			wp_set_current_user( $as_user );
		}

		try {
			$response = rest_do_request( new \WP_REST_Request( 'DELETE', '/mvs/v1/albums/' . $album_id ) );
		} finally {
			// A throwing engine callback must never leave the request running as another member.
			if ( $switch ) {
				wp_set_current_user( $previous );
			}
		}

		if ( $response->is_error() ) {
			$error = $response->as_error();
			// No such route: an engine without the album API. Refuse, never delete it ourselves.
			return 'rest_no_route' === $error->get_error_code()
				? new \WP_Error( 'bn_album_delete_unavailable', __( 'Albums are unavailable right now.', 'buddynext' ), array( 'status' => 503 ) )
				: $error;
		}

		return true;
	}

	/**
	 * Whether MediaVerse lets this member delete the album.
	 *
	 * MediaVerse's own rule, mirrored so a Delete control is only shown to whom
	 * it will work for: the album's owner, or a holder of moderate_mvs_media
	 * (WPMediaVerse 2.7 AlbumController::delete_item_permissions_check and the
	 * can_delete flag of its album response). MediaVerse keeps it private.
	 *
	 * @param int $album_id Album (mvs_album) id.
	 * @param int $user_id  Member.
	 * @return bool
	 */
	public static function can_delete_album( int $album_id, int $user_id ): bool {
		$privacy = self::privacy();
		// Added in MediaVerse 2.8.3; the line below is the rule of older ones.
		if ( is_object( $privacy ) && method_exists( $privacy, 'may_remove_space' ) ) {
			return (bool) $privacy::may_remove_space( $album_id, $user_id );
		}
		return $user_id > 0 && ( (int) get_post_field( 'post_author', $album_id ) === $user_id || user_can( $user_id, 'moderate_mvs_media' ) ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- The engine registers it.
	}

	/**
	 * The media-to-space link repository (which spaces a file is linked into).
	 *
	 * @return object|null
	 */
	public static function space_links() {
		return self::service( 'media_space_repository' );
	}

	/**
	 * The media moderation service (holding an item for review and releasing it).
	 *
	 * @since 1.3.6
	 *
	 * @return object|null
	 */
	public static function moderation() {
		return self::service( 'moderation' );
	}

	/**
	 * Which of these files wait for a moderator before anybody else may see them.
	 *
	 * MediaVerse decides that and keeps the state; BuddyNext only reads it. A file in the trash waits for nobody.
	 *
	 * @since 1.3.6
	 *
	 * @param int[] $media_ids Files.
	 * @return int[]
	 */
	public static function awaiting_approval( array $media_ids ): array {
		$repo = $media_ids ? self::repo() : null;

		return is_object( $repo ) && method_exists( $repo, 'get' )
			? array_values( array_filter( $media_ids, static fn( int $id ): bool => 'pending' === (string) $repo->get( $id, 'moderation_status' ) && 'trash' !== (string) $repo->get( $id, 'status' ) ) )
			: array();
	}

	/**
	 * The privacy service (per-viewer can_view checks on media/albums).
	 *
	 * @return object|null
	 */
	public static function privacy() {
		return self::service( 'privacy' );
	}

	/**
	 * A media item's alt text, as WPMediaVerse decides it.
	 *
	 * The engine owns the rule (its AI description, then the title, then the
	 * mvs_media_alt_text filter), so BuddyNext's tiles and lightbox say what the
	 * engine's own grids say instead of always using the upload's title. Empty
	 * when the engine, or a version without alt_text() (before 2.6.1), is absent;
	 * the caller falls back to the title.
	 *
	 * @since 1.2.4
	 *
	 * @param int $media_id Media id.
	 * @return string Plain (unescaped) alt text, or ''.
	 */
	public static function alt_text( int $media_id ): string {
		$helpers = self::service( 'template_helpers' );
		if ( ! is_object( $helpers ) || ! method_exists( $helpers, 'alt_text' ) ) {
			return '';
		}
		try {
			return trim( (string) $helpers->alt_text( $media_id ) );
		} catch ( \Throwable $e ) {
			return '';
		}
	}

	/**
	 * The AVIF and WebP copies of an image size, as WPMediaVerse's own grids find them.
	 *
	 * The engine owns where a variant lives and when it is safe to print (same
	 * host as the primary, never beside a gated serve URL). It reads the media
	 * meta the feed already prefetched, so there is no query per tile. Empty when
	 * the engine is absent or the size has no modern copy.
	 *
	 * @since 1.3.0
	 *
	 * @param int    $media_id Media id.
	 * @param string $size     Engine size key: large, medium, thumb or full.
	 * @param string $url      The JPEG/PNG URL the copies stand beside.
	 * @return array<string,string> MIME type => URL, AVIF first.
	 */
	public static function modern_image_sources( int $media_id, string $size, string $url ): array {
		$helpers = self::service( 'template_helpers' );
		if ( ! is_object( $helpers ) || '' === $url ) {
			return array();
		}
		$out = array();
		try {
			if ( method_exists( $helpers, 'get_avif_variant_url' ) ) {
				$out['image/avif'] = (string) $helpers->get_avif_variant_url( $media_id, $size, $url );
			}
			if ( method_exists( $helpers, 'get_webp_variant_url' ) ) {
				$out['image/webp'] = (string) $helpers->get_webp_variant_url( $media_id, $size, $url );
			}
		} catch ( \Throwable $e ) {
			return array();
		}
		return array_filter( $out );
	}

	/**
	 * May this item be downloaded? The engine's one answer (site switch AND the
	 * owner's per-item opt-out), so a BuddyNext control never offers what the
	 * setting hid. Allowed when the engine cannot say. Media id 0 asks for the
	 * site switch alone.
	 *
	 * @param int $media_id Media id, or 0 for the site switch.
	 * @return bool
	 */
	public static function downloads_allowed( int $media_id ): bool {
		$repo = self::repo();
		if ( ! is_object( $repo ) || ! method_exists( $repo, 'downloads_allowed' ) ) {
			return true;
		}
		return (bool) $repo->downloads_allowed( $media_id );
	}

	/**
	 * What a chat attachment may be, as the engine's upload route enforces it: the file picker's `accept`
	 * value and the line members read ("JPG, PNG, PDF up to 10 MB"). Empty when the engine is absent.
	 *
	 * @return array{accept: string, text: string}
	 */
	public static function dm_attachment_limits(): array {
		if ( ! is_callable( array( '\WPMediaVerse\Messaging\MessagingController', 'attachment_limits_text' ) )
			|| ! is_callable( array( '\WPMediaVerse\Services\UploadService', 'accept_attribute' ) ) ) {
			return array(
				'accept' => '',
				'text'   => '',
			);
		}
		return array(
			'accept' => (string) \WPMediaVerse\Services\UploadService::accept_attribute( \WPMediaVerse\Messaging\MessagingController::allowed_attachment_types() ),
			'text'   => (string) \WPMediaVerse\Messaging\MessagingController::attachment_limits_text(),
		);
	}

	/**
	 * A reported message as moderators read it, in either plugin: its words even after the sender
	 * deleted it, and nothing else of the conversation. For the report queues only.
	 *
	 * @since 1.3.6
	 *
	 * @param int $message_id Message id.
	 * @return array{content: string, sender: string, deleted: bool, earlier: string[]}|null Null when it is gone.
	 */
	public static function reported_message( int $message_id ): ?array {
		// Reports outlive the Messages switch, so not the container's service, which goes with it.
		$plugin = '\WPMediaVerse\Core\Plugin';
		$engine = is_callable( array( $plugin, 'messaging_service' ) ) ? $plugin::messaging_service() : null;
		return is_object( $engine ) && method_exists( $engine, 'get_message_for_moderation' ) ? $engine->get_message_for_moderation( $message_id ) : null;
	}

	/**
	 * What a member may do with a sent message, as the engine decides it.
	 *
	 * @param int $user_id Member.
	 * @return array{edit: bool, remove: bool}
	 */
	public static function dm_message_tools( int $user_id ): array {
		return array(
			'edit'   => is_callable( array( '\WPMediaVerse\Messaging\MessagingService', 'edit_window' ) ) && \WPMediaVerse\Messaging\MessagingService::edit_window( $user_id ) > 0,
			'remove' => is_callable( array( '\WPMediaVerse\Messaging\MessagingService', 'can_remove_for_me' ) ) && \WPMediaVerse\Messaging\MessagingService::can_remove_for_me( $user_id ),
		);
	}

	/**
	 * The engine's bundled default video poster URL.
	 *
	 * Used as a fallback when a video has no server-generated poster frame so a
	 * BuddyNext media tile shows the same placeholder the engine's own grids use
	 * (Explore / My Media), instead of a black poster-less tile. Degrades to an
	 * empty string when the engine (or the helper) is absent, like every other
	 * accessor here.
	 *
	 * @return string Default poster URL, or '' when unavailable.
	 */
	public static function default_video_poster(): string {
		if ( is_callable( array( '\WPMediaVerse\Core\TemplateHelpers', 'default_video_poster_url' ) ) ) {
			return (string) \WPMediaVerse\Core\TemplateHelpers::default_video_poster_url();
		}
		return '';
	}

	/**
	 * Apply a client-captured poster frame to a video that has no server poster.
	 *
	 * The engine extracts a poster from a video's EMBEDDED frame; a video without
	 * one (many screen recordings / re-encodes) otherwise falls back to the bundled
	 * default poster, so the feed shows a generic film strip while the composer
	 * already showed the real frame. The composer captures that frame client-side
	 * and posts it as a `thumbnail` file; this stages it through the engine's poster
	 * pipeline so the feed and Explore use the REAL frame — the exact mechanism
	 * WPMediaVerse's own upload endpoint uses (MediaController::stage_client_frame).
	 *
	 * A genuine engine-generated poster (a valid image thumb_large) always wins;
	 * the client frame is only staged when none exists. Best-effort and self-gated:
	 * returns false when the engine, the poster service, or the temp file is absent.
	 *
	 * @param int    $media_id Engine media id just created.
	 * @param string $tmp_path Uploaded thumbnail temp-file path ($_FILES tmp_name).
	 * @return bool True when the client frame was staged as the poster.
	 */
	public static function apply_client_poster( int $media_id, string $tmp_path ): bool {
		if ( $media_id <= 0 || '' === $tmp_path || ! is_file( $tmp_path ) ) {
			return false;
		}

		$poster = self::service( 'poster' );
		if ( ! $poster || ! is_callable( array( $poster, 'stage_client_frame' ) ) ) {
			return false;
		}

		// A real engine poster (a valid image URL in thumb_large) wins — only stage
		// the client frame when the video has no server-generated poster yet.
		$repo = self::repo();
		if ( $repo && is_callable( array( $repo, 'get_raw' ) ) ) {
			$existing = (string) $repo->get_raw( $media_id, 'thumb_large' );
			if ( '' !== $existing && preg_match( '#\.(jpe?g|png|gif|webp|avif)(?:[?\#].*)?$#i', $existing ) ) {
				return false;
			}
		}

		$staged_path = $poster->stage_client_frame( $media_id, $tmp_path );
		if ( ! $staged_path ) {
			return false;
		}

		$upload = self::upload();
		if ( $upload && is_callable( array( $upload, 'generate_thumbnails' ) ) ) {
			$upload->generate_thumbnails( $media_id, $staged_path, 'image/jpeg' );
		}
		return true;
	}
}
