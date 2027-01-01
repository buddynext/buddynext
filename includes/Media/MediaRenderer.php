<?php
/**
 * BuddyNext-native media markup (grid / tiles) from WPMediaVerse media ids.
 *
 * Produces BuddyNext's OWN markup + classes (no WPMediaVerse JS/CSS) — image and
 * video tiles are buttons carrying `data-bn-media-id` for the BN lightbox
 * (Phase 1) to bind; audio uses a native player. URLs come from
 * MediaUrlResolver (signed, broadcast TTL).
 *
 * @package BuddyNext\Media
 */

declare( strict_types=1 );

namespace BuddyNext\Media;

use BuddyNext\Core\IconService;
use BuddyNext\Core\PageRouter;

/**
 * Renders BN media grids/tiles.
 */
class MediaRenderer {

	/**
	 * Object-cache group.
	 *
	 * Was the string 'bn_media' — the ONLY cache group in either repo not namespaced
	 * buddynext_*. A group name is a namespace; one that does not match the others is one
	 * nobody will think to flush.
	 */
	private const CACHE_GROUP = 'buddynext_media';

	/**
	 * Cache lifetime. A media->post attachment does not change once made.
	 */
	private const CACHE_TTL = HOUR_IN_SECONDS;

	/**
	 * Render a count-based media grid for a set of media ids.
	 *
	 * @param int[] $media_ids      Ordered media ids.
	 * @param int   $source_post_id Post the media belongs to (0 when unknown).
	 *                              Threaded onto each tile as `data-post-id` so
	 *                              the lightbox Share opens the post's rich Share
	 *                              modal instead of copying the page URL.
	 * @return string HTML; one neutral line when the post has media and none of it can be shown.
	 */
	public static function grid( array $media_ids, int $source_post_id = 0 ): string {
		$html = self::grid_markup( $media_ids, $source_post_id );
		if ( '' === $html && array() !== $media_ids ) {
			// The media provider is inactive or the files are gone: a media-only post would otherwise be an empty card.
			$html = self::unavailable( $media_ids );
		}
		return $html;
	}

	/**
	 * The one line shown where a post's media cannot be shown (feed card, Explore card).
	 *
	 * Nothing is shown for files a moderator has not approved: nobody else needs to know one is waiting.
	 *
	 * @since 1.3.6 Added $media_ids.
	 *
	 * @param int[] $media_ids The post's files.
	 * @return string HTML.
	 */
	public static function unavailable( array $media_ids = array() ): string {
		$repo = $media_ids ? MediaClient::repo() : null;
		if ( is_object( $repo ) && ! array_filter( $media_ids, static fn( $id ): bool => 'draft' !== (string) $repo->get( (int) $id, 'status' ) ) ) {
			return '';
		}

		return '<p class="bn-post-card__media-unavailable">' . esc_html__( 'This media isn’t available right now.', 'buddynext' ) . '</p>';
	}

	/**
	 * The grid itself: video and audio cards, then the photo collage.
	 *
	 * @param int[] $media_ids      Ordered media ids.
	 * @param int   $source_post_id Post the media belongs to (0 when unknown).
	 * @return string HTML (empty string if nothing resolvable).
	 */
	private static function grid_markup( array $media_ids, int $source_post_id ): string {
		$items = MediaUrlResolver::descriptors( $media_ids );
		if ( empty( $items ) ) {
			return '';
		}

		// Every tile in a post-card grid belongs to the same post, so the
		// permalink is resolved once here rather than per media lookup.
		$permalink = $source_post_id > 0 ? PageRouter::post_url( $source_post_id ) : '';

		// A video or audio clip is a card that plays in place (feed_card); photos stay in the collage.
		$cards = '';
		$rest  = array();
		foreach ( $items as $item ) {
			if ( ! in_array( (string) $item['type'], array( 'video', 'audio' ), true ) ) {
				$rest[] = $item;
				continue;
			}
			// A clip the viewer has no file for is left out: no dead play tile, no title or poster of it.
			$cards .= self::feed_card( $item, $source_post_id, $permalink );
		}
		$items = $rest;
		if ( array() === $items ) {
			return $cards;
		}

		$count = count( $items );
		$grid  = $count >= 4 ? '4' : (string) $count;

		// Instagram/Facebook-style collage: at most four tiles are visible
		// (1 big + stacked / 2-up / 2x2); the fourth carries a "+N" overlay
		// when there are more. Every tile stays in the DOM (extras hidden via
		// CSS) so the lightbox still navigates the full set.
		$single = ( 1 === $count );
		$html   = '<div class="bn-post-card__media bn-post-card__media-grid bn-post-card__media-grid--' . esc_attr( $grid ) . '" data-bn-media-grid>';
		foreach ( $items as $i => $item ) {
			$more  = ( $count > 4 && 3 === $i ) ? ( $count - 4 ) : 0;
			$html .= self::tile( $item, $more, $single, $source_post_id, $permalink );
		}
		$html .= '</div>';
		$html .= $cards;

		return $html;
	}

	/**
	 * Render a uniform gallery grid for a profile / space "Media" surface.
	 *
	 * Unlike grid() (the 1–4 Instagram-style post layout), this is an even
	 * 3-column gallery for an arbitrary number of items. It reuses the same
	 * lightbox-bound tiles, so clicking opens the BN lightbox with gallery
	 * prev/next across the whole grid.
	 *
	 * @param int[]             $media_ids    Ordered media ids.
	 * @param array<string,int> $source_scope Optional scope to constrain the
	 *                                        media->source-post lookup to an
	 *                                        index-backed subset of bn_posts.
	 *                                        Keys: `user_id` (profile/album
	 *                                        gallery) or `space_id` (space
	 *                                        gallery). Without it the lookup
	 *                                        still runs but scans more rows.
	 * @return string HTML (empty string if nothing resolvable).
	 */
	public static function gallery( array $media_ids, array $source_scope = array() ): string {
		$items = MediaUrlResolver::descriptors( $media_ids );
		if ( empty( $items ) ) {
			return '';
		}

		// A gallery mixes media from posts, direct uploads, and albums, so the
		// source post differs per tile (and may be absent). Batch the whole set
		// into ONE query (no per-tile lookup) so the lightbox Share can open the
		// originating post's Share modal where a post exists.
		$resolved_ids = array();
		foreach ( $items as $item ) {
			$resolved_ids[] = (int) $item['id'];
		}
		$map = self::source_post_map( $resolved_ids, $source_scope );

		$html = '<div class="bn-media-gallery" data-bn-media-grid>';
		foreach ( $items as $item ) {
			$mid       = (int) $item['id'];
			$post_id   = isset( $map[ $mid ] ) ? (int) $map[ $mid ]['post_id'] : 0;
			$permalink = isset( $map[ $mid ] ) ? (string) $map[ $mid ]['permalink'] : '';
			$html     .= self::tile( $item, 0, false, $post_id, $permalink );
		}
		$html .= '</div>';

		return $html;
	}

	/**
	 * The BuddyNext post a single media item was posted in, if any.
	 *
	 * The one-id case of source_post_map(), which owns the lookup and its cache.
	 * Exposed because the media lightbox has to know whether the photo it is
	 * showing is also a feed post: when it is, its reactions belong to the POST,
	 * not to the media item, and answering that question anywhere else would be
	 * a second copy of this query.
	 *
	 * @param int $media_id Media id.
	 * @return int Source post id, or 0 when the media is not in any post.
	 */
	public static function source_post_id( int $media_id ): int {
		if ( $media_id <= 0 ) {
			return 0;
		}

		$map = self::source_post_map( array( $media_id ) );

		return isset( $map[ $media_id ]['post_id'] ) ? (int) $map[ $media_id ]['post_id'] : 0;
	}

	/**
	 * Map a bounded set of media ids to the BuddyNext post each came from.
	 *
	 * One query for the whole gallery (never per tile). Media stores its source
	 * post in `bn_posts.media_ids` (JSON array); JSON_CONTAINS does an exact
	 * array-element match (a LIKE would false-match 5 against 50/15). When a
	 * scope is supplied the query is narrowed with the `user_feed` / `space_feed`
	 * index first, so it stays sargable at 100k+ posts. Newest post wins when a
	 * media id appears in more than one post.
	 *
	 * @param int[]             $media_ids Resolved media ids (already bounded by
	 *                                     the gallery page size).
	 * @param array<string,int> $scope     Optional { user_id | space_id }.
	 * @return array<int,array{post_id:int,permalink:string}> media_id => source.
	 */
	private static function source_post_map( array $media_ids, array $scope = array() ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'absint', $media_ids ) ) ) );
		if ( empty( $ids ) ) {
			return array();
		}

		$scope_user  = isset( $scope['user_id'] ) ? absint( $scope['user_id'] ) : 0;
		$scope_space = isset( $scope['space_id'] ) ? absint( $scope['space_id'] ) : 0;

		$cache_key = 'src_post:' . md5( $scope_user . ':' . $scope_space . ':' . implode( ',', $ids ) );
		$cached    = wp_cache_get( $cache_key, self::CACHE_GROUP );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		global $wpdb;

		$where  = "status = 'published' AND media_ids IS NOT NULL AND media_ids <> '' AND media_ids <> '[]' AND JSON_VALID(media_ids)";
		$params = array();
		if ( $scope_user > 0 ) {
			$where   .= ' AND user_id = %d';
			$params[] = $scope_user;
		} elseif ( $scope_space > 0 ) {
			$where   .= ' AND space_id = %d';
			$params[] = $scope_space;
		}

		$json_clauses = array();
		foreach ( $ids as $mid ) {
			$json_clauses[] = 'JSON_CONTAINS(media_ids, %s)';
			$params[]       = (string) $mid;
		}

		$sql = "SELECT id, media_ids FROM {$wpdb->prefix}bn_posts
			WHERE {$where} AND ( " . implode( ' OR ', $json_clauses ) . ' )
			ORDER BY created_at DESC';

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $params ), ARRAY_A );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared

		$want = array_flip( $ids );
		$map  = array();
		foreach ( (array) $rows as $row ) {
			$post_id = (int) $row['id'];
			$decoded = json_decode( (string) $row['media_ids'], true );
			if ( ! is_array( $decoded ) ) {
				continue;
			}
			foreach ( $decoded as $mid ) {
				$mid = absint( $mid );
				// Rows are newest-first, so the first post to claim a media id
				// wins and later (older) posts do not overwrite it.
				if ( $mid > 0 && isset( $want[ $mid ] ) && ! isset( $map[ $mid ] ) ) {
					$map[ $mid ] = array(
						'post_id'   => $post_id,
						'permalink' => PageRouter::post_url( $post_id ),
					);
				}
			}
		}

		// Media->post is effectively immutable once attached, so a short cache
		// is safe; each distinct gallery page keys its own entry.
		// cache-ttl-only: a media->post attachment is immutable once made, so there is nothing to bust.
		wp_cache_set( $cache_key, $map, self::CACHE_GROUP, self::CACHE_TTL );

		return $map;
	}

	/**
	 * Render one media tile by type.
	 *
	 * @param array<string,mixed> $d    Descriptor from MediaUrlResolver.
	 * @param int                 $more  When > 0, this tile shows a "+N more"
	 *                                   overlay (collage with hidden extras).
	 * @param bool                $hires When true (single-image layout), add a
	 *                                   2x srcset so retina renders crisply.
	 * @param int                 $post_id   Source post id (0 when the media did
	 *                                        not come from a post). Emitted as
	 *                                        `data-post-id` so the lightbox Share
	 *                                        opens that post's Share modal.
	 * @param string              $permalink Source post permalink (optional).
	 * @return string
	 */
	private static function tile( array $d, int $more = 0, bool $hires = false, int $post_id = 0, string $permalink = '' ): string {
		$id        = (int) $d['id'];
		$type      = (string) $d['type'];
		$raw_thumb = (string) $d['thumb'];
		$full      = esc_url( (string) $d['url'] );
		$alt_raw   = '' !== (string) ( $d['alt'] ?? '' ) ? (string) $d['alt'] : (string) $d['title'];
		$alt       = esc_attr( $alt_raw );
		$more_attr = $more > 0 ? ' data-bn-media-more="' . (int) $more . '"' : '';

		// Reserve the tile's box before the lazy image loads: emit intrinsic
		// width/height so the browser derives aspect-ratio and holds space.
		// Without it, a single-image post (grid--1, height:auto) collapses to
		// 0px until the img loads — the post paints as a blank card and, sitting
		// below the fold at 0px, its lazy IntersectionObserver never fires. The
		// stored dims are the ORIGINAL ratio, which is what a scaled thumb keeps.
		$w        = (int) ( $d['width'] ?? 0 );
		$h        = (int) ( $d['height'] ?? 0 );
		$dim_attr = ( $w > 0 && $h > 0 ) ? ' width="' . $w . '" height="' . $h . '"' : '';

		// Source-post link — only when the media actually came from a post, so
		// the lightbox can thread a real post id into the Share modal (and omit
		// it for orphan uploads, which fall back to Copy link).
		$post_attr = '';
		if ( $post_id > 0 ) {
			$post_attr = ' data-post-id="' . $post_id . '"';
			if ( '' !== $permalink ) {
				$post_attr .= ' data-post-permalink="' . esc_url( $permalink ) . '"';
			}
		}

		// Players follow the engine's download answer: the native save menu here,
		// and the lightbox reads data-no-download before its own fetch returns.
		$no_download      = in_array( $type, array( 'video', 'audio' ), true ) && ! MediaClient::downloads_allowed( (int) $id );
		$no_download_attr = $no_download ? ' data-no-download="1"' : '';

		// Held for review: a visible label (text + icon, never colour alone), the state on the tile
		// for the lightbox, and the same words in the button name a screen reader announces.
		$held      = ! empty( $d['held'] );
		$held_attr = $held ? ' data-bn-held="1"' : '';
		$held_html = $held ? self::held_label() : '';

		if ( 'video' === $type ) {
			// Only paint a poster <img> when the engine produced a real
			// thumbnail. With no poster (e.g. no server-side frame extraction)
			// fall back to a poster-less tile — the CSS dark surface + play
			// overlay read correctly without a broken image.
			$poster = '' !== $raw_thumb
				? '<img class="bn-media-tile__img" src="' . esc_url( $raw_thumb ) . '"' . $dim_attr . ' alt="' . $alt . '" loading="lazy" decoding="async">'
				: '';

			return '<button type="button" class="bn-media-tile bn-media-tile--video' . ( '' === $poster ? ' bn-media-tile--no-poster' : '' ) . '" '
				. 'data-bn-media-id="' . $id . '" data-media-type="video" data-media-src="' . $full . '"' . $more_attr . $post_attr . $no_download_attr . $held_attr . ' '
				. 'aria-label="' . esc_attr( self::held_name( __( 'Play video', 'buddynext' ), $held ) ) . '">'
				. $poster
				. '<span class="bn-media-tile__play" aria-hidden="true">' . IconService::render( 'play', 'bn-media-tile__play-icon' ) . '</span>'
				. self::length_badge( (int) ( $d['duration'] ?? 0 ) )
				. $held_html
				. '</button>';
		}

		if ( 'audio' === $type ) {
			// A tinted square: play in the tile (card-player.js, with a progress line), the title and the rest of
			// the tile open the lightbox, the same manage/privacy surface image and video tiles use.
			$audio_name = (string) $d['title'];
			$length     = self::duration_label( (int) ( $d['duration'] ?? 0 ) );
			return '<div class="bn-media-tile bn-media-tile--audio" data-bn-media-card="audio" data-bn-media-id="' . $id . '" data-media-type="audio" data-media-src="' . $full . '"' . $post_attr . $no_download_attr . $held_attr . '>'
				. $held_html
				. self::play_button( 'audio', $audio_name )
				. '<button type="button" class="bn-media-tile__audio-open bn-media-tile__audio-title">' . esc_html( '' !== $audio_name ? $audio_name : __( 'Audio', 'buddynext' ) ) . '</button>'
				. '<audio class="bn-media-card__media" preload="none"' . ( $no_download ? ' controlsList="nodownload"' : '' ) . ' src="' . $full . '"></audio>'
				. '<span class="bn-media-card__time" data-length="' . esc_attr( $length ) . '" data-error="' . esc_attr__( 'Can\'t play this', 'buddynext' ) . '">' . esc_html( $length ) . '</span>'
				. '<span class="bn-media-tile__line" aria-hidden="true"></span>'
				. '</div>';
		}

		// Image (default) — button so the BN lightbox can bind. Use the poster
		// thumbnail when present, otherwise the full file (still a valid image).
		$img_src = esc_url( '' !== $raw_thumb ? $raw_thumb : (string) $d['url'] );

		// Retina: for the single, full-width layout the thumbnail can look soft
		// on 2x displays, so offer the full original as the 2x source. Collage
		// tiles are small enough that thumb_large is already crisp at 2x, so we
		// skip the heavier 2x source there.
		// A site that picked a smaller feed image (buddynext_feed_image_variant) did
		// so to send less, so the full original is not offered behind its back.
		$retina = $hires && '' !== $raw_thumb && $full !== $img_src && 'thumb_large' === MediaUrlResolver::image_variant();
		$srcset = $retina ? ' srcset="' . $img_src . ' 1x, ' . $full . ' 2x"' : '';

		// The same AVIF/WebP copies MediaVerse's own grids offer, so a photo whose
		// JPEG size is missing on the storage still shows from its modern copy.
		$size    = '' !== $raw_thumb ? substr( MediaUrlResolver::image_variant(), 6 ) : 'full';
		$sources = '';
		foreach ( MediaClient::modern_image_sources( $id, $size, '' !== $raw_thumb ? $raw_thumb : (string) $d['url'] ) as $mime => $source_url ) {
			$sources .= '<source type="' . esc_attr( $mime ) . '" srcset="' . esc_url( $source_url ) . ( $retina ? ' 1x, ' . $full . ' 2x' : '' ) . '">';
		}

		// When the chosen size fails to load, lightbox.js swaps in the original once.
		$fallback_attr = '' !== $full && ( $full !== $img_src || '' !== $sources ) ? ' data-bn-fallback-src="' . $full . '"' : '';

		$img = '<img class="bn-media-tile__img" src="' . $img_src . '"' . $srcset . $dim_attr . $fallback_attr . ' alt="' . $alt . '" loading="lazy" decoding="async">';

		return '<button type="button" class="bn-media-tile bn-media-tile--image" '
			. 'data-bn-media-id="' . $id . '" data-media-type="image" data-media-src="' . $full . '"' . $more_attr . $post_attr . $held_attr . ' '
			. 'aria-label="' . esc_attr( self::held_name( '' !== $alt_raw ? $alt_raw : __( 'View image', 'buddynext' ), $held ) ) . '">'
			. ( '' !== $sources ? '<picture class="bn-media-tile__picture">' . $sources . $img . '</picture>' : $img )
			. $held_html
			. '</button>';
	}

	/**
	 * The "Pending review" label drawn on a tile MediaVerse holds for review.
	 *
	 * Shared by every tile, the DM bubble and the Explore card; the lightbox copies it, so the words live here once.
	 * On a tile it is hidden from screen readers, because the tile's accessible name already says it (held_name()).
	 *
	 * @param bool $announce True where nothing else names the state, so screen readers read the label itself.
	 * @return string HTML.
	 */
	public static function held_label( bool $announce = false ): string {
		return '<span class="bn-media-tile__held"' . ( $announce ? '' : ' aria-hidden="true"' ) . '>'
			. '<span class="bn-media-tile__held-icon-wrap" aria-hidden="true">' . IconService::render( 'clock', 'bn-media-tile__held-icon' ) . '</span>'
			. '<span class="bn-media-tile__held-text">' . esc_html__( 'Pending review', 'buddynext' ) . '</span>'
			. '</span>';
	}

	/**
	 * A tile's accessible name, with the held state added when MediaVerse holds the item.
	 *
	 * @param string $name Name without the state (unescaped).
	 * @param bool   $held Whether the item is held for review.
	 * @return string Unescaped name.
	 */
	public static function held_name( string $name, bool $held ): string {
		/* translators: %s: what the media tile does or shows, for example "Play video" or a photo's description. */
		return $held ? sprintf( __( '%s, pending review', 'buddynext' ), $name ) : $name;
	}

	/**
	 * The round play control every playable card, tile and bubble shares (card-player.js drives it).
	 *
	 * A button here; the feed card prints its own link so it can fall back to the media page with JS off.
	 *
	 * @since 1.3.1
	 *
	 * @param string $type  video|audio.
	 * @param string $title Title of the clip ('' = none).
	 * @return string
	 */
	public static function play_button( string $type, string $title = '' ): string {
		$name = '' !== $title
			/* translators: %s: the title of a video or audio clip. */
			? sprintf( 'video' === $type ? __( 'Play video: %s', 'buddynext' ) : __( 'Play audio: %s', 'buddynext' ), $title )
			: ( 'video' === $type ? __( 'Play video', 'buddynext' ) : __( 'Play audio', 'buddynext' ) );
		$pause = '' !== $title
			/* translators: %s: the title of a video or audio clip. */
			? sprintf( __( 'Pause: %s', 'buddynext' ), $title )
			: __( 'Pause', 'buddynext' );
		return '<button type="button" class="bn-media-card__play" data-bn-card-play data-label-play="' . esc_attr( $name ) . '" data-label-pause="' . esc_attr( $pause ) . '" aria-label="' . esc_attr( $name ) . '">'
			. IconService::render( 'play', 'bn-media-card__icon bn-media-card__icon--play' )
			. IconService::render( 'pause', 'bn-media-card__icon bn-media-card__icon--pause' )
			. '</button>';
	}

	/**
	 * The length badge on a video tile ('' when the length is unknown).
	 *
	 * @since 1.3.1
	 *
	 * @param int $seconds Length in seconds.
	 * @return string
	 */
	public static function length_badge( int $seconds ): string {
		$label = self::duration_label( $seconds );
		return '' !== $label ? '<span class="bn-media-card__length">' . esc_html( $label ) . '</span>' : '';
	}

	/**
	 * An audio clip in a chat bubble: a 36px play button, a progress bar and the time, playing in place.
	 *
	 * The script assets/js/messages/store.js buildAudioRow() builds the same DOM for a message sent or polled in the page;
	 * change the two together. With JS blocked the native player inside <noscript> takes over.
	 *
	 * @since 1.3.1
	 *
	 * @param string $src    File address the viewer may open.
	 * @param int    $length Length in seconds (0 = unknown).
	 * @param bool   $nodl   Whether downloads are off for this clip.
	 * @return string
	 */
	public static function chat_audio( string $src, int $length, bool $nodl ): string {
		$label = self::duration_label( $length );
		$seek  = esc_attr__( 'Seek', 'buddynext' );
		$error = esc_attr__( 'Can\'t play this', 'buddynext' );
		return '<div class="bn-dm-audio" data-bn-media-card="audio">'
			. self::play_button( 'audio' )
			. '<audio class="bn-media-card__media" preload="none"' . ( $nodl ? ' controlsList="nodownload"' : '' ) . ' src="' . esc_url( $src ) . '"></audio>'
			. '<input class="bn-media-card__seek" type="range" min="0" max="100" step="0.1" value="0" disabled aria-label="' . $seek . '">'
			. '<span class="bn-media-card__time" data-length="' . esc_attr( $label ) . '" data-error="' . $error . '">' . esc_html( $label ) . '</span>'
			. '<noscript><audio class="bn-dm-msg__audio" controls' . ( $nodl ? ' controlsList="nodownload"' : '' ) . ' preload="none" src="' . esc_url( $src ) . '"></audio></noscript>'
			. '</div>';
	}

	/**
	 * A length as a clock: 1:42, or 1:02:03 from an hour up.
	 *
	 * @since 1.3.1
	 *
	 * @param int $seconds Length in seconds.
	 * @return string '' when the length is unknown.
	 */
	public static function duration_label( int $seconds ): string {
		if ( $seconds <= 0 ) {
			return '';
		}
		return $seconds >= 3600
			? sprintf( '%d:%02d:%02d', intdiv( $seconds, 3600 ), intdiv( $seconds % 3600, 60 ), $seconds % 60 )
			: sprintf( '%d:%02d', intdiv( $seconds, 60 ), $seconds % 60 );
	}

	/**
	 * A video or audio upload as a playable feed card.
	 *
	 * Built from one descriptor (MediaUrlResolver), so the file, poster and length are what MediaVerse
	 * answers for THIS viewer, and from the engine's download answer, like the tiles above. The element
	 * carries preload="none", so nothing is fetched until play; assets/js/media/card-player.js does the
	 * playing, one clip at a time. With JS blocked the play control is a plain link to the media page.
	 *
	 * @since 1.3.1
	 *
	 * @param array<string,mixed> $d         A MediaUrlResolver descriptor.
	 * @param int                 $post_id   Feed post the clip was posted in (0 for a library card). With one, the title
	 *                                       opens the lightbox (reactions, privacy, share of that post) and keeps the
	 *                                       media page as its link.
	 * @param string              $post_link Address of that post, for the lightbox's Share.
	 * @return string Card HTML, or '' when this is not a playable video or audio the viewer has a file for.
	 */
	public static function feed_card( array $d, int $post_id = 0, string $post_link = '' ): string {
		$type = (string) ( $d['type'] ?? '' );
		$src  = (string) ( $d['url'] ?? '' );
		$page = (string) ( $d['permalink'] ?? '' );
		if ( ! in_array( $type, array( 'video', 'audio' ), true ) || '' === $src || '' === $page ) {
			return '';
		}

		$video = 'video' === $type;
		$label = $video ? __( 'Video', 'buddynext' ) : __( 'Audio', 'buddynext' );
		$icon  = $video ? 'play' : 'music';
		$title = trim( (string) ( $d['title'] ?? '' ) );
		if ( '' === $title ) {
			$title = $label;
		}
		$length   = self::duration_label( (int) ( $d['duration'] ?? 0 ) );
		$nodl     = ! MediaClient::downloads_allowed( (int) $d['id'] );
		$nodl_att = $nodl ? ' controlsList="nodownload" disablepictureinpicture' : '';
		/* translators: %s: the title of a video or audio clip. */
		$play_name = esc_attr( sprintf( 'video' === $type ? __( 'Play video: %s', 'buddynext' ) : __( 'Play audio: %s', 'buddynext' ), $title ) );
		/* translators: %s: the title of a video or audio clip. */
		$pause_name = esc_attr( sprintf( __( 'Pause: %s', 'buddynext' ), $title ) );
		$control    = '<a class="bn-media-card__play" role="button" href="' . esc_url( $page ) . '" data-bn-card-play data-label-play="' . $play_name . '" data-label-pause="' . $pause_name . '" aria-label="' . $play_name . '">'
			. IconService::render( 'play', 'bn-media-card__icon bn-media-card__icon--play' )
			. IconService::render( 'pause', 'bn-media-card__icon bn-media-card__icon--pause' )
			. '</a>';
		$kicker     = '<span class="bn-post-card__bridge-kind"><span class="bn-post-card__bridge-icon" aria-hidden="true">' . IconService::render( $icon ) . '</span>'
			. '<span class="bn-post-card__bridge-source">' . esc_html( $label ) . '</span></span>';
		// A clip posted in a feed post opens the lightbox, the way its photos do; the media page stays the link.
		$open    = $post_id > 0
			? ' data-bn-card-open data-bn-media-id="' . (int) $d['id'] . '" data-media-type="' . esc_attr( $type ) . '" data-media-src="' . esc_url( $src ) . '" data-post-id="' . $post_id . '"'
				. ( '' !== $post_link ? ' data-post-permalink="' . esc_url( $post_link ) . '"' : '' ) . ( $nodl ? ' data-no-download="1"' : '' )
			: '';
		$held    = ! empty( $d['held'] ) ? self::held_label( true ) : '';
		$heading = '<a class="bn-post-card__bridge-title" href="' . esc_url( $page ) . '"' . $open . '>' . esc_html( $title ) . '</a>' . $held;
		$shell   = 'bn-post-card__bridge-card bn-post-card__bridge-card--media bn-media-card bn-media-card--' . $type;

		if ( $video ) {
			// MediaVerse's stand-in poster is a film strip, not a picture of the clip.
			$thumb   = (string) ( $d['thumb'] ?? '' );
			$preview = '' !== $thumb && MediaClient::default_video_poster() !== $thumb;
			$poster  = $preview ? ' poster="' . esc_url( $thumb ) . '"' : '';
			$media   = '<video class="bn-media-card__media" preload="none" playsinline' . $poster . $nodl_att . ' src="' . esc_url( $src ) . '"></video>';

			if ( ! $preview ) {
				// No picture to show: a compact row like audio. The 16:9 stage stays closed until play.
				return '<div class="' . $shell . ' bn-media-card--row has-cover" data-family="media" data-bn-media-card="video">'
					. '<div class="bn-media-card__stage">' . $media . '</div>'
					. '<div class="bn-media-card__slot">' . $control . '</div>'
					. '<div class="bn-post-card__bridge-content">' . $kicker . $heading
					. ( '' !== $length ? '<span class="bn-media-card__time" data-length="' . esc_attr( $length ) . '" data-error="' . esc_attr__( 'Can\'t play this', 'buddynext' ) . '">' . esc_html( $length ) . '</span>' : '' )
					. '</div></div>';
			}

			return '<div class="' . $shell . '" data-family="media" data-bn-media-card="video">'
				. '<div class="bn-media-card__stage">'
				. $media
				. $control
				. ( '' !== $length ? '<span class="bn-media-card__length">' . esc_html( $length ) . '</span>' : '' )
				. '</div>'
				. '<div class="bn-media-card__info">' . $kicker . $heading . '</div>'
				. '</div>';
		}

		return '<div class="' . $shell . ' has-cover" data-family="media" data-bn-media-card="audio">'
			. '<div class="bn-media-card__slot">' . $control . '</div>'
			. '<div class="bn-post-card__bridge-content">' . $kicker . $heading
			. '<div class="bn-media-card__bar">'
			. '<audio class="bn-media-card__media" preload="none"' . $nodl_att . ' src="' . esc_url( $src ) . '"></audio>'
			/* translators: %s: the title of an audio clip. */
			. '<input class="bn-media-card__seek" type="range" min="0" max="100" step="0.1" value="0" disabled aria-label="' . esc_attr( sprintf( __( 'Seek: %s', 'buddynext' ), $title ) ) . '">'
			. '<span class="bn-media-card__time" data-length="' . esc_attr( $length ) . '" data-error="' . esc_attr__( 'Can\'t play this', 'buddynext' ) . '">' . esc_html( $length ) . '</span>'
			. '</div></div></div>';
	}
}
