<?php
/**
 * Profile / space gallery reads from WPMediaVerse (API-level only).
 *
 * BuddyNext owns the gallery UX; this adapter is the single seam that turns a
 * "show this owner's media" request into engine calls. Privacy is delegated to
 * the engine: MediaRepository::query_by_author() already hides `private` media
 * from non-owner / non-admin viewers, so BuddyNext never has to filter rows
 * itself (and private media cannot leak into a profile grid).
 *
 * @package BuddyNext\Media
 */

declare( strict_types=1 );

namespace BuddyNext\Media;

/**
 * Owner-scoped media listings for profile and space galleries.
 */
class Galleries {

	/**
	 * Post meta that makes an album belong to a space.
	 *
	 * Presence of this key is the ONLY thing that distinguishes a space album
	 * from a personal one. It lives on the mvs_album post rather than in the
	 * engine's own store because BuddyNext already queries that CPT with
	 * WP_Query here, so a space listing is the same query with a meta clause -
	 * and because the engine's own album group_id gates on
	 * groups_is_user_member(), a BuddyPress function, for BP groups. BuddyNext
	 * spaces are not BP groups, and BuddyPress is not active after a migration.
	 */
	public const SPACE_META = '_bn_space_id';

	/**
	 * The space an album belongs to, or 0 when it is a personal album.
	 *
	 * @param int $album_id Album (mvs_album) id.
	 */
	public static function album_space( int $album_id ): int {
		return $album_id > 0 ? (int) get_post_meta( $album_id, self::SPACE_META, true ) : 0;
	}

	/**
	 * Whether a member may create an album in a space.
	 *
	 * Members by default, matching who can already post there - a space that
	 * lets you post but not make an album would be an odd line to draw. An owner
	 * who runs a curated space can restrict it to admins and moderators with the
	 * per-space `album_creators` field; uploading INTO an existing album stays
	 * open to members either way, which is the shape people know from elsewhere.
	 *
	 * @param int $space_id  Space id.
	 * @param int $viewer_id Viewer user id.
	 */
	public static function can_create_space_album( int $space_id, int $viewer_id ): bool {
		if ( $space_id <= 0 || $viewer_id <= 0 ) {
			return false;
		}

		// The Space's own rule first: who-can-post and the archive state apply to an
		// album as they do to a post, for a site admin too when it is archived.
		if ( ! \BuddyNext\Spaces\SpacePostGuard::can_contribute( $space_id, $viewer_id ) ) {
			return false;
		}

		if ( \BuddyNext\Spaces\SpaceVisibility::is_site_admin( get_current_user_id() ) ) {
			return true;
		}

		$context    = array( 'space_id' => $space_id );
		$is_staff   = function_exists( 'buddynext_can' )
			&& ( (bool) buddynext_can( $viewer_id, 'buddynext-manage-space', $context )
				|| (bool) buddynext_can( $viewer_id, 'buddynext-moderate-space', $context ) );
		$restricted = 'admins' === (string) ( function_exists( 'buddynext_get_space_field' )
			? buddynext_get_space_field( $space_id, 'album_creators' )
			: '' );

		if ( $restricted ) {
			return $is_staff;
		}

		return $is_staff
			|| ( new \BuddyNext\Spaces\SpaceMemberService() )->is_member( $space_id, $viewer_id );
	}

	/**
	 * Make an album belong to a space.
	 *
	 * The one supported way to create the association, so a caller outside this
	 * plugin - the importer, bringing a BuddyBoss group album across - does not
	 * have to know the meta key or guess at the privacy rule that goes with it.
	 *
	 * Passing space 0 detaches the album and makes it personal again.
	 *
	 * @param int $album_id Album (mvs_album) id.
	 * @param int $space_id Space id, or 0 to detach.
	 * @return bool Whether the association changed.
	 */
	public static function assign_album_to_space( int $album_id, int $space_id ): bool {
		if ( $album_id <= 0 || 'mvs_album' !== get_post_type( $album_id ) ) {
			return false;
		}

		if ( $space_id <= 0 ) {
			return (bool) delete_post_meta( $album_id, self::SPACE_META );
		}

		update_post_meta( $album_id, self::SPACE_META, $space_id );

		return true;
	}

	/**
	 * Untie a kept album from its deleted space, keeping it a space album.
	 *
	 * For an album MediaVerse would not delete with its space. BuddyNext's own
	 * tag goes to 0: no space id, so a later space can never inherit it (an
	 * auto-increment id can be handed out again after a MySQL 5.7 restart), and
	 * the tag still exists, so the album stays off its creator's profile and
	 * can_view_album() keeps it closed on every BuddyNext surface. The album
	 * itself is MediaVerse's and is left as it is.
	 *
	 * @param int $album_id Album (mvs_album) id.
	 * @return void
	 */
	public static function orphan_space_album( int $album_id ): void {
		update_post_meta( $album_id, self::SPACE_META, 0 );
	}

	/**
	 * Space albums a media item belongs to.
	 *
	 * Used to tell a member what removing a photo is about to affect. A photo
	 * shared into a space stays the member's own - they may delete it - but it
	 * is also sitting in somebody's shared album, and finding that out
	 * afterwards is how a space's gallery quietly develops holes.
	 *
	 * @param int $media_id Media id.
	 * @return array<int,array{id:int,title:string,space_id:int}>
	 */
	public static function space_albums_for_media( int $media_id ): array {
		$albums = MediaClient::albums();
		if ( ! $albums || ! method_exists( $albums, 'albums_for_media' ) ) {
			return array();
		}

		$out = array();
		foreach ( (array) $albums->albums_for_media( $media_id ) as $album_id ) {
			$space_id = self::album_space( (int) $album_id );
			// A deleted space's albums stay with MediaVerse; they are not a space to warn about.
			if ( $space_id > 0 && null !== buddynext_service( 'spaces' )->get( $space_id ) ) {
				$out[] = array(
					'id'       => (int) $album_id,
					'title'    => self::album_title( (int) $album_id ),
					'space_id' => $space_id,
				);
			}
		}

		return $out;
	}

	/**
	 * An album's title as plain text.
	 *
	 * The stored title is read, not get_the_title(), which texturizes (an apostrophe becomes a curly one, two hyphens a dash) and so would not be what the member typed; entities are decoded once here because the JS prints the value as text:
	 * every consumer, REST included, then gets the characters the member typed.
	 *
	 * @param int $album_id Album post id.
	 * @return string
	 */
	private static function album_title( int $album_id ): string {
		return html_entity_decode( wp_strip_all_tags( (string) get_post_field( 'post_title', $album_id ) ), ENT_QUOTES, 'UTF-8' ); // decode-ok: the album title as text; escaped where it is printed.
	}

	/**
	 * Albums belonging to a space that the viewer may see (newest first).
	 *
	 * The space decides the audience, so this gates once on the space rather
	 * than per album: every album in a space shares that space's visibility.
	 *
	 * @param int $space_id  Space id.
	 * @param int $viewer_id Viewer user id (0 = logged out).
	 * @param int $limit     Max albums.
	 * @param int $offset    Pagination offset.
	 * @return array<int,array<string,mixed>> Ordered album summaries.
	 */
	public static function space_albums( int $space_id, int $viewer_id, int $limit = 24, int $offset = 0 ): array {
		if ( $space_id <= 0 || ! post_type_exists( 'mvs_album' ) ) {
			return array();
		}

		if ( ! self::can_view_space( $space_id, $viewer_id ) ) {
			return array();
		}

		$query = new \WP_Query(
			array(
				'post_type'      => 'mvs_album',
				'post_status'    => 'publish',
				'orderby'        => 'date',
				'order'          => 'DESC',
				'posts_per_page' => max( 1, $limit ),
				'offset'         => max( 0, $offset ),
				'fields'         => 'ids',
				'no_found_rows'  => true,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Indexed meta lookup; a space's album count is small.
				'meta_query'     => array(
					array(
						'key'   => self::SPACE_META,
						'value' => $space_id,
					),
				),
			)
		);

		$out = array();
		foreach ( (array) $query->posts as $album_id ) {
			$out[] = self::album_summary( (int) $album_id, $viewer_id );
		}

		return $out;
	}

	/**
	 * Whether the viewer may see a space at all.
	 *
	 * One place, so every album surface asks the same question. Falls back to
	 * "visible" only for a space that cannot be resolved, which is the same
	 * shape the rest of the space UI uses.
	 *
	 * @param int $space_id  Space id.
	 * @param int $viewer_id Viewer user id.
	 */
	public static function can_view_space( int $space_id, int $viewer_id ): bool {
		if ( $space_id <= 0 || ! function_exists( 'buddynext_service' ) ) {
			return false;
		}

		// Delegated, not re-derived. SpaceVisibility::can_view_content() is the
		// rule every other space surface asks, and it knows two things a local
		// copy did not: a site admin sees everything, and a space owner is
		// recognised off the denormalised bn_spaces.owner_id as well as the
		// membership table - so a space whose owner row is missing does not lock
		// its own owner out of its albums.
		return \BuddyNext\Spaces\SpaceVisibility::can_view_content(
			buddynext_service( 'spaces' )->get( $space_id ),
			$viewer_id
		);
	}

	/**
	 * Ordered media ids owned by a user, visible to the viewer.
	 *
	 * Newest first. Which items the viewer may see (privacy, publish and
	 * moderation state) is MediaVerse's per-viewer scope: no status is passed,
	 * so BuddyNext never overrides what it lists to the owner and moderators.
	 * Resolved ids are prefetched so the subsequent MediaRenderer pass does
	 * not issue a query per tile.
	 *
	 * @param int $owner_id  Media owner user id.
	 * @param int $viewer_id Current viewer user id (0 = logged out).
	 * @param int $limit     Max rows.
	 * @param int $offset    Offset for pagination / Load More.
	 * @return int[] Ordered media ids (empty when none / engine absent).
	 */
	public static function user_media_ids( int $owner_id, int $viewer_id, int $limit = 24, int $offset = 0 ): array {
		$repo = MediaClient::repo();
		if ( ! $repo || ! method_exists( $repo, 'query_by_author' ) || self::owner_hidden( $owner_id, $viewer_id ) ) {
			return array();
		}

		$rows = $repo->query_by_author(
			$owner_id,
			array(
				'viewer_id' => $viewer_id,
				'limit'     => max( 1, $limit ),
				'offset'    => max( 0, $offset ),
			)
		);

		$ids = array();
		foreach ( (array) $rows as $row ) {
			$id = isset( $row['media_id'] ) ? (int) $row['media_id'] : 0;
			if ( $id > 0 ) {
				$ids[] = $id;
			}
		}

		if ( $ids && method_exists( $repo, 'prefetch' ) ) {
			$repo->prefetch( $ids );
		}

		return $ids;
	}

	/**
	 * Whether one media item belongs on a member's Media tab for a viewer: it is the
	 * member's, the profile shows their media to this viewer, and the engine lets
	 * the viewer see it. Used for the item a link asks the tab to open (?bn_media=).
	 *
	 * @param int $owner_id  Member whose Media tab it is.
	 * @param int $viewer_id Viewer (0 = logged out).
	 * @param int $media_id  Media id.
	 * @return bool
	 */
	public static function user_media_visible( int $owner_id, int $viewer_id, int $media_id ): bool {
		$repo = MediaClient::repo();

		return $media_id > 0 && $repo
			&& (int) $repo->get( $media_id, 'post_author' ) === $owner_id
			&& ! self::owner_hidden( $owner_id, $viewer_id )
			&& self::media_visible( $media_id, $viewer_id );
	}

	/**
	 * Whether a member's media is withheld from a viewer: the read rule the profile itself follows
	 * (PrivacyService::is_hidden_from(), a block either way, a hide-posts suspension or a shadow ban), so the Media
	 * tab and its count never show what the profile does not.
	 *
	 * @param int $owner_id  Member whose media is asked for.
	 * @param int $viewer_id Viewer (0 = logged out).
	 * @return bool
	 */
	private static function owner_hidden( int $owner_id, int $viewer_id ): bool {
		return buddynext_service( 'privacy' )->is_hidden_from( $owner_id, $viewer_id );
	}

	/**
	 * Count of media owned by a user that the viewer may see.
	 *
	 * MediaVerse's own viewer-aware count, given the same arguments as the grid
	 * (user_media_ids), so the number on the profile Media tab is the number of
	 * tiles under it. It used to count with the retired `hide_private` mode,
	 * which counted members, followers and friends items for any visitor and
	 * ignored blocks: a stranger saw "Media 12" above a grid of 4.
	 *
	 * @param int $owner_id  Media owner user id.
	 * @param int $viewer_id Current viewer user id.
	 * @return int
	 */
	public static function user_media_count( int $owner_id, int $viewer_id ): int {
		$repo = MediaClient::repo();
		if ( ! $repo || ! method_exists( $repo, 'count_visible_by_author' ) || self::owner_hidden( $owner_id, $viewer_id ) ) {
			return 0;
		}

		return (int) $repo->count_visible_by_author( $owner_id, $viewer_id );
	}

	/**
	 * Albums owned by a user that the viewer may see (newest first).
	 *
	 * The mvs_album CPT is registered, so the owner list is a core WP_Query; each
	 * album is then privacy-filtered per viewer through the engine privacy seam
	 * (album privacy is stored against the album id in the media repo). Album
	 * counts per user are small, so post-query filtering is acceptable.
	 *
	 * @param int       $owner_id  Album owner user id.
	 * @param int       $viewer_id Viewer user id (0 = logged out).
	 * @param int       $limit     Max albums.
	 * @param int       $offset    Pagination offset.
	 * @param bool|null $has_more Set to whether another page of albums exists behind this one (counted before the visibility filter).
	 * @return array<int,array<string,mixed>> Ordered album summaries.
	 */
	public static function user_albums( int $owner_id, int $viewer_id, int $limit = 24, int $offset = 0, ?bool &$has_more = null ): array {
		$has_more = false;
		if ( $owner_id <= 0 || ! post_type_exists( 'mvs_album' ) ) {
			return array();
		}

		$query = new \WP_Query(
			array(
				'post_type'      => 'mvs_album',
				'author'         => $owner_id,
				'post_status'    => 'publish',
				// A space album is authored by whoever created it, so without this
				// the space's albums would appear in that member's own profile
				// grid - and would still be sitting there after the space itself
				// was deleted.
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Small per-author set.
				'meta_query'     => array(
					array(
						'key'     => self::SPACE_META,
						'compare' => 'NOT EXISTS',
					),
				),
				'orderby'        => 'date',
				'order'          => 'DESC',
				// One more than the page: whether that row exists is the answer to "is there more", asked of the rows
				// BEFORE the viewer's visibility filter drops any, so a page that came back short for a visitor
				// is not mistaken for the last one.
				'posts_per_page' => max( 1, $limit ) + 1,
				'offset'         => max( 0, $offset ),
				'fields'         => 'ids',
				'no_found_rows'  => true,
			)
		);

		$ids      = array_map( 'intval', (array) $query->posts );
		$has_more = count( $ids ) > max( 1, $limit );
		$ids      = array_slice( $ids, 0, max( 1, $limit ) );

		$out = array();
		foreach ( $ids as $album_id ) {
			if ( self::can_view_album( $album_id, $viewer_id ) ) {
				$out[] = self::album_summary( $album_id, $viewer_id );
			}
		}

		return $out;
	}

	/**
	 * Whether the viewer may see a given album (engine privacy seam).
	 *
	 * @param int $album_id  Album (mvs_album) id.
	 * @param int $viewer_id Viewer user id.
	 * @return bool
	 */
	public static function can_view_album( int $album_id, int $viewer_id ): bool {
		// A space album's audience is the SPACE, always. The engine's privacy
		// seam knows nothing about spaces, so asking it would judge a private
		// space's album on its own privacy field and read it as public.
		$space_id = self::album_space( $album_id );
		if ( $space_id > 0 ) {
			return self::can_view_space( $space_id, $viewer_id );
		}
		// A deleted space's album (orphan_space_album) has no audience left: closed.
		if ( metadata_exists( 'post', $album_id, self::SPACE_META ) ) {
			return false;
		}

		// A hidden member's own albums are hidden like their media (owner_hidden): from a guest, a member, a
		// profile list and the single-album route alike, because every one of them asks this method.
		if ( self::owner_hidden( (int) get_post_field( 'post_author', $album_id ), $viewer_id ) ) {
			return false;
		}

		$privacy = MediaClient::privacy();
		if ( ! $privacy || ! method_exists( $privacy, 'can_view' ) ) {
			// Fail closed for non-owners; owners always see their own.
			return $viewer_id > 0 && (int) get_post_field( 'post_author', $album_id ) === $viewer_id;
		}
		// Say this ID is an album ('cpt'). In the default 'auto' mode WPMediaVerse
		// lets a MEDIA row win when a photo's id equals the album's post id, so the
		// album was judged by an unrelated photo's privacy and owner (a private
		// album shown, or an owner refused their own). WPMediaVerse added the
		// explicit mode for exactly this; older versions without it keep 'auto'.
		$cpt = get_class( $privacy ) . '::SPACE_CPT';
		return defined( $cpt )
			? (bool) $privacy->can_view( $album_id, $viewer_id, constant( $cpt ) )
			: (bool) $privacy->can_view( $album_id, $viewer_id );
	}

	/**
	 * Lightweight album summary for cards / list responses.
	 *
	 * @param int      $album_id  Album id.
	 * @param int|null $viewer_id Who is looking; null for the owner's own screens
	 *                            (create/edit). Hides a cover the viewer may not see.
	 * @return array<string,mixed> { id, title, description, privacy, media_count, cover_url, owner }.
	 */
	public static function album_summary( int $album_id, ?int $viewer_id = null ): array {
		$albums = MediaClient::albums();
		$repo   = MediaClient::repo();

		// Read where WPMediaVerse keeps it (album post meta, via AlbumService). The
		// media repository is keyed by media id, so reading it with an album id
		// reported a value the album never had (card 10369186079).
		if ( $albums && method_exists( $albums, 'get_privacy' ) ) {
			$privacy = (string) $albums->get_privacy( $album_id );
		} else {
			$privacy = ( $repo && method_exists( $repo, 'get' ) ) ? (string) $repo->get( $album_id, 'privacy' ) : '';
		}
		$space_id = self::album_space( $album_id );

		// A space album reports 'space', never a per-album value. Its audience is
		// decided by the space - space_albums() gates on that and reads this field
		// for nothing - so emitting the stored value told a client something that
		// was not being enforced: an open space's album carries a stored 'private'
		// (create_space_album() hardcodes it as the fail-closed default), and any
		// client rendering a lock on privacy === 'private' would put one on an
		// album the whole internet can see.
		//
		// 'space' rather than the space's resolved audience on purpose: resolving
		// it means a space lookup per album, and space_id is already in this
		// payload for a client that wants specifics.
		$reported = $space_id > 0 ? 'space' : ( '' !== $privacy ? $privacy : 'public' );

		$owner_id    = (int) get_post_field( 'post_author', $album_id );
		$media_count = ( $albums && method_exists( $albums, 'get_item_count' ) ) ? (int) $albums->get_item_count( $album_id ) : 0;
		$cover_url   = ( $albums && method_exists( $albums, 'get_cover_url' ) ) ? (string) $albums->get_cover_url( $album_id, 'large' ) : '';

		// Seen by someone else: show the cover only when the viewer may see the
		// cover photo (a cover URL IS the photo). Since WPMediaVerse 2.6.0 a photo
		// in an album shows with the album's privacy, so this only bites on an
		// older engine, where a photo kept stricter privacy inside a public album.
		// No cover means the card's placeholder.
		if ( null !== $viewer_id && '' !== $cover_url && ! self::can_see_private( $owner_id, $viewer_id ) ) {
			// Fail closed: a cover whose photo cannot be identified (an engine
			// without get_resolved_cover_media_id()) cannot be checked, so it is
			// not shown either.
			$cover_id = self::album_cover_media_id( $album_id );
			if ( $cover_id <= 0 || ! self::media_visible( $cover_id, $viewer_id ) ) {
				$cover_url = '';
			}
		}

		return array(
			'id'          => $album_id,
			'space_id'    => $space_id,
			'title'       => self::album_title( $album_id ),
			'description' => self::album_description( $album_id ),
			'privacy'     => $reported,
			'owner'       => $owner_id,
			'media_count' => $media_count,
			'cover_url'   => $cover_url,
		);
	}

	/**
	 * Whether the viewer may see one media item, asked through the engine's
	 * privacy seam as a MEDIA id (an album post can share the number). Fails
	 * closed when the seam is missing.
	 *
	 * @param int $media_id  Media id.
	 * @param int $viewer_id Viewer user id (0 = logged out).
	 * @return bool
	 */
	private static function media_visible( int $media_id, int $viewer_id ): bool {
		$privacy = MediaClient::privacy();
		if ( ! $privacy || ! method_exists( $privacy, 'can_view' ) ) {
			return false;
		}
		$mode = get_class( $privacy ) . '::SPACE_MEDIA';
		return defined( $mode )
			? (bool) $privacy->can_view( $media_id, $viewer_id, constant( $mode ) )
			: (bool) $privacy->can_view( $media_id, $viewer_id );
	}

	/**
	 * The media id an album's cover shows: the pinned cover when it is still in
	 * the album, else WPMediaVerse's resolved cover (the first image). Mirrors
	 * AlbumService::get_cover_url(). 0 when there is none or the engine is older.
	 *
	 * @param int $album_id Album id.
	 * @return int
	 */
	private static function album_cover_media_id( int $album_id ): int {
		$albums = MediaClient::albums();
		if ( ! $albums ) {
			return 0;
		}

		$key    = get_class( $albums ) . '::COVER_META_KEY';
		$pinned = defined( $key ) ? (int) get_post_meta( $album_id, constant( $key ), true ) : 0;
		if ( $pinned > 0 && method_exists( $albums, 'get_items' ) && in_array( $pinned, array_map( 'intval', array_column( (array) $albums->get_items( $album_id ), 'media_id' ) ), true ) ) {
			return $pinned;
		}

		return method_exists( $albums, 'get_resolved_cover_media_id' ) ? (int) $albums->get_resolved_cover_media_id( $album_id ) : 0;
	}

	/**
	 * An album's description, read from where WPMediaVerse actually stores it.
	 *
	 * WPMediaVerse owns the mvs_album post type and keeps the description in
	 * post_content: AlbumService::create() writes it there, AlbumService::update()
	 * writes it there, and its REST reader returns it from there. This read used
	 * post_excerpt, so a description created through WPMediaVerse came back blank
	 * on every BuddyNext surface - the member typed it, saved, reloaded, and found
	 * the field empty, which reads as data loss.
	 *
	 * post_excerpt is still consulted as a FALLBACK, and that is the whole reason
	 * this is a helper rather than a one-word change. BuddyNext's own album editor
	 * used to write descriptions to post_excerpt, so a straight swap to
	 * post_content would have orphaned every description saved through it. Reading
	 * post_content first and falling back recovers both sets. New writes all land
	 * in post_content (MediaController::update_album() now goes through
	 * WPMediaVerse's service), so the fallback drains over time and can be dropped
	 * once no post_excerpt values remain.
	 *
	 * @param int $album_id Album id.
	 * @return string Description, '' when there is none.
	 */
	private static function album_description( int $album_id ): string {
		$description = trim( (string) get_post_field( 'post_content', $album_id ) );
		if ( '' === $description ) {
			$description = trim( (string) get_post_field( 'post_excerpt', $album_id ) );
		}

		return html_entity_decode( wp_strip_all_tags( $description ), ENT_QUOTES, 'UTF-8' ); // decode-ok: the description as text; escaped where it is printed.
	}

	/**
	 * Media ids in an album, in album order, that the viewer may see.
	 *
	 * The album's privacy says who may open the album. Since WPMediaVerse 2.6.0
	 * its photos show with that privacy too, but an older engine let a photo keep
	 * stricter privacy inside a public album, and listing every item then handed
	 * that photo (tile and URL) to anyone allowed into the album, guests
	 * included. Each item is asked through the engine's own seam, so the answer
	 * is right on every version; the owner and a media moderator see everything.
	 *
	 * @param int $album_id  Album id.
	 * @param int $viewer_id Viewer user id (0 = logged out).
	 * @param int $limit     Max ids.
	 * @param int $offset    Offset into the visible items.
	 * @return int[]
	 */
	public static function album_media_ids( int $album_id, int $viewer_id, int $limit = 24, int $offset = 0 ): array {
		$albums = MediaClient::albums();
		if ( ! $albums || ! method_exists( $albums, 'get_items' ) || ! self::can_view_album( $album_id, $viewer_id ) ) {
			return array();
		}

		$check = ! self::can_see_private( (int) get_post_field( 'post_author', $album_id ), $viewer_id );

		$ids = array();
		foreach ( (array) $albums->get_items( $album_id ) as $item ) {
			$id = isset( $item['media_id'] ) ? (int) $item['media_id'] : 0;
			if ( $id > 0 && ( ! $check || self::media_visible( $id, $viewer_id ) ) ) {
				$ids[] = $id;
			}
		}

		return array_slice( $ids, max( 0, $offset ), max( 1, $limit ) );
	}

	/**
	 * Whether the viewer may see the owner's private media.
	 *
	 * @param int $owner_id  Owner user id.
	 * @param int $viewer_id Viewer user id.
	 * @return bool
	 */
	private static function can_see_private( int $owner_id, int $viewer_id ): bool {
		if ( $viewer_id > 0 && $viewer_id === $owner_id ) {
			return true;
		}
		// moderate_mvs_media is registered by WPMediaVerse (MediaCapabilities); this
		// media bridge reuses that plugin's capability rather than minting its own.
		// 0 = every item: a site moderator, who may open only what needs a decision, is not let into private ones.
		return $viewer_id > 0 && user_can( $viewer_id, 'moderate_mvs_media', 0 ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- capability owned by the WPMediaVerse companion plugin.
	}
}
