<?php
/**
 * Resolve a WPMediaVerse media id into displayable, signed URLs.
 *
 * WPMediaVerse stores files behind a deny-all gate; the only valid URL is an
 * HMAC-signed `/serve` URL minted from the media id at render time. BuddyNext
 * must therefore resolve every media id through the engine read API — never a
 * raw uploads path or a persisted upload-time URL (those 403 once their short
 * TTL expires). For feed/long-lived markup we use the BROADCAST signed URLs
 * (year TTL, re-minted each render, privacy-checked at sign time).
 *
 * @package BuddyNext\Media
 */

declare( strict_types=1 );

namespace BuddyNext\Media;

/**
 * Media id → render descriptor (type + signed URLs).
 */
class MediaUrlResolver {

	/**
	 * Which MediaVerse image size BuddyNext shows in feeds and link previews.
	 *
	 * Large by default. A site that would rather send lighter pages can ask for
	 * the medium size; the photo lightbox still opens the full image.
	 *
	 * @since 1.2.5
	 *
	 * @return string thumb_large, thumb_medium or thumb_thumb.
	 */
	public static function image_variant(): string {
		/**
		 * Filter the MediaVerse image size used for feed media and link previews.
		 *
		 * @since 1.2.5
		 *
		 * @param string $variant One of thumb_large (default), thumb_medium, thumb_thumb.
		 */
		$variant = (string) apply_filters( 'buddynext_feed_image_variant', 'thumb_large' );

		return in_array( $variant, array( 'thumb_large', 'thumb_medium', 'thumb_thumb' ), true ) ? $variant : 'thumb_large';
	}

	/**
	 * Build a render descriptor for a media id, or null if unavailable.
	 *
	 * @param int $media_id Media id (WPMediaVerse mvs_media_index id).
	 * @return array<string,mixed>|null {
	 *     @type int    $id        Media id.
	 *     @type string $type      image|video|audio|file.
	 *     @type string $url       Signed full-file URL (broadcast TTL).
	 *     @type string $thumb     Signed thumbnail/poster URL.
	 *     @type string $title     Media title.
	 *     @type int    $width     Pixel width (0 if unknown).
	 *     @type int    $height    Pixel height (0 if unknown).
	 *     @type string $duration  Duration (audio/video; '' if n/a).
	 *     @type string $permalink Media single-page permalink.
	 *     @type bool   $held      MediaVerse holds it for review (moderation status pending).
	 * }
	 */
	public static function descriptor( int $media_id ) {
		if ( $media_id <= 0 ) {
			return null;
		}
		$repo = MediaClient::repo();
		if ( ! $repo ) {
			return null;
		}

		$type = (string) $repo->get( $media_id, 'media_type' );
		if ( '' === $type ) {
			// Unknown / deleted / not visible to this viewer.
			return null;
		}

		// Trashed is gone for everyone. The viewer-aware URLs below would still answer
		// the owner, so they kept seeing it in their posts while nobody else did, and
		// a post with every photo trashed was never hidden.
		if ( 'trash' === (string) $repo->get( $media_id, 'status' ) ) {
			return null;
		}

		// Prefer the viewer-aware thumbnail (WPMediaVerse 1.8.1+) so non-public
		// media (Members / Friends / Only Me) show their real poster to viewers who
		// are allowed to see them — owner, admin, permitted audience — instead of a
		// generic placeholder. It returns '' when the current viewer lacks access.
		// Fall back to the anonymous broadcast URL (older engines / public media),
		// then to the bundled default video poster.
		$thumb = '';
		if ( method_exists( $repo, 'get_thumbnail_url_for_viewer' ) ) {
			$thumb = (string) $repo->get_thumbnail_url_for_viewer( $media_id, self::image_variant() );
		}
		if ( '' === $thumb && method_exists( $repo, 'get_broadcast_thumbnail_url' ) ) {
			$thumb = (string) $repo->get_broadcast_thumbnail_url( $media_id, self::image_variant() );
		}
		// A video with no server-generated poster frame yields an empty thumb,
		// which would render as a black poster-less tile. Fall back to the
		// engine's bundled default video poster so the BuddyNext gallery matches
		// the engine's own grids (Explore / My Media), which already do this in
		// their REST contract. Applies only to video and only when the engine
		// produced no real poster; images keep their full-file fallback below.
		if ( '' === $thumb && 'video' === $type ) {
			$thumb = MediaClient::default_video_poster();
		}
		$url = method_exists( $repo, 'get_broadcast_url' )
			? (string) $repo->get_broadcast_url( $media_id )
			: (string) $repo->get( $media_id, 'file_url' );

		// A private / non-public item has no anonymous broadcast URL, so the
		// full-file $url comes back empty and the lightbox stage (which uses the
		// full file, not the thumbnail) renders broken even for a viewer allowed to
		// see it — the member's own Media tab being the common case. Fall back to
		// the engine's viewer-aware signed serve URL for the ORIGINAL file
		// (WPMediaVerse 2.0.0+ get_url_for_viewer()), the canonical seam for
		// authorized non-public delivery — not a WP-core attachment/thumbnail
		// helper (MediaVerse does not use WP attachments). It resolves the real
		// file for any media type, and returns '' if the viewer may not see it (in
		// which case the item was already filtered out of the gallery upstream).
		if ( '' === $url && method_exists( $repo, 'get_url_for_viewer' ) ) {
			$url = (string) $repo->get_url_for_viewer( $media_id );
		}

		return array(
			'id'        => $media_id,
			'type'      => $type,
			'url'       => $url,
			// Raw poster URL — empty when the engine has no generated thumbnail
			// (e.g. a video with no extracted poster frame). The renderer decides
			// per type whether to fall back to the full file (images) or to a
			// poster-less tile (video). Never force a non-image file into an <img>.
			'thumb'     => $thumb,
			'title'     => (string) $repo->get( $media_id, 'title' ),
			// The engine's alt (AI description first); the renderer falls back to the title.
			'alt'       => MediaClient::alt_text( $media_id ),
			'width'     => (int) $repo->get( $media_id, 'width' ),
			'height'    => (int) $repo->get( $media_id, 'height' ),
			'duration'  => (string) $repo->get( $media_id, 'duration' ),
			'permalink' => method_exists( $repo, 'get_permalink' ) ? (string) $repo->get_permalink( $media_id ) : '',
			// MediaVerse's own state. Its viewer rule already kept a held item from anyone but its
			// owner and moderators, so whoever gets this descriptor may be told it is waiting.
			'held'      => 'pending' === (string) $repo->get( $media_id, 'moderation_status' ),
		);
	}

	/**
	 * Resolve a list of media ids to descriptors (skipping unavailable ones).
	 *
	 * @param int[] $media_ids Media ids in order.
	 * @return array<int,array<string,mixed>> Ordered descriptors.
	 */
	public static function descriptors( array $media_ids ): array {
		$out = array();
		foreach ( $media_ids as $mid ) {
			$d = self::descriptor( (int) $mid );
			// Drop unavailable items: null (unknown/deleted/not visible) AND the
			// both-empty case — a descriptor with neither a full-file url nor a
			// thumb has nothing to render and would paint a broken-image tile for
			// media the viewer may not see. Null-only guarding left those in.
			if ( null !== $d && ( '' !== (string) ( $d['url'] ?? '' ) || '' !== (string) ( $d['thumb'] ?? '' ) ) ) {
				$out[] = $d;
			}
		}
		return $out;
	}

	/**
	 * Give each media search result its picture: a library item's own, or the first photo,
	 * video or audio of a post. One query for the posts and one preload for the media,
	 * however long the page is.
	 *
	 * `picture` holds only what the current viewer may see (see descriptor()); an item with
	 * nothing to show, or a post behind a content warning, has an empty `kind` and `src`.
	 *
	 * @since 1.3.5
	 *
	 * @param array<int,\stdClass> $rows Result rows with `type` ('media' or 'post') and `object_id`.
	 * @return array<int,\stdClass> The same rows, each with `picture` => { kind, src }.
	 */
	public static function with_pictures( array $rows ): array {
		$post_ids = array();
		foreach ( $rows as $row ) {
			if ( 'media' !== $row->type ) {
				$post_ids[] = (int) $row->object_id;
			}
		}

		$first = array();
		foreach ( $post_ids ? buddynext_service( 'post_service' )->get_many( $post_ids ) : array() as $post ) {
			// Search has no "Show anyway" button, so a post behind a content warning keeps its photo covered too.
			$first[ (int) $post['id'] ] = '' === buddynext_content_warning_label( $post ) ? (int) ( array_values( (array) $post['media_ids'] )[0] ?? 0 ) : 0;
		}

		$media_ids = array();
		foreach ( $rows as $row ) {
			$row->media_id = 'media' === $row->type ? (int) $row->object_id : ( $first[ (int) $row->object_id ] ?? 0 );
			$media_ids[]   = $row->media_id;
		}
		buddynext_service( 'feed' )->prime_media( array( array( 'media_ids' => $media_ids ) ) );

		$repo = MediaClient::repo();
		foreach ( $rows as $row ) {
			$media = self::descriptors( array( $row->media_id ) )[0] ?? null;
			$src   = (string) ( $media['thumb'] ?? '' );
			// A result picture is small: ask for the medium size before the feed's large one.
			if ( '' !== $src && method_exists( $repo, 'get_thumbnail_url_for_viewer' ) ) {
				$medium = (string) $repo->get_thumbnail_url_for_viewer( $row->media_id, 'thumb_medium' );
				$src    = '' !== $medium ? $medium : $src;
			}
			$row->picture = array(
				'kind' => (string) ( $media['type'] ?? '' ),
				'src'  => $src,
			);
		}

		return $rows;
	}
}
