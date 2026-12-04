<?php
/**
 * Keeps space-owned albums tied to the life of their space.
 *
 * A space album is an mvs_album post whose only link to the space is the
 * `_bn_space_id` meta {@see Galleries::SPACE_META}, and whose post_author is
 * the member who happened to create it. That combination is why this listener
 * has to exist: delete the space without it and the albums survive as orphans
 * authored by a member - so they would quietly reappear in that member's own
 * profile gallery, which is the one place an owner would never think to look
 * for content they had just deleted.
 *
 * @package BuddyNext\Media
 */

declare( strict_types=1 );

namespace BuddyNext\Media;

use BuddyNext\Contracts\ListenerInterface;

/**
 * Hands a deleted space's albums to MediaVerse's own delete.
 */
class SpaceAlbumListener implements ListenerInterface {

	/**
	 * Hook the space lifecycle.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'buddynext_space_deleted', array( $this, 'on_space_deleted' ), 10, 2 );
	}

	/**
	 * Ask MediaVerse to delete every album belonging to a deleted space.
	 *
	 * BuddyNext never deletes MediaVerse content itself (owner, 2026-12-04): each
	 * album goes through MediaVerse's own delete (MediaClient::delete_album), as
	 * the member who deleted the space, so MediaVerse's permission rules decide
	 * and its delete releases the items. An album MediaVerse refuses stays in
	 * place, still tagged with the dead space, so it 404s on every BuddyNext
	 * surface and stays out of its creator's profile grid.
	 *
	 * @param int $space_id Space that was deleted.
	 * @param int $user_id  Member who deleted it.
	 * @return void
	 */
	public function on_space_deleted( $space_id, $user_id = 0 ): void {
		$space_id = (int) $space_id;
		if ( $space_id <= 0 || ! post_type_exists( 'mvs_album' ) ) {
			return;
		}

		$albums = get_posts(
			array(
				'post_type'      => 'mvs_album',
				'post_status'    => 'any',
				'fields'         => 'ids',
				// A space's album count is small, and this runs once per space
				// deletion, so an unbounded fetch here is bounded in practice.
				'posts_per_page' => 200, // phpcs:ignore WordPress.WP.PostsPerPage.posts_per_page_posts_per_page -- Runs once on space deletion; a space holds few albums.
				'no_found_rows'  => true,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- One-off cleanup on an indexed meta key.
				'meta_query'     => array(
					array(
						'key'   => Galleries::SPACE_META,
						'value' => $space_id,
					),
				),
			)
		);

		if ( empty( $albums ) ) {
			return;
		}

		$kept = 0;
		foreach ( $albums as $album_id ) {
			$kept += true === MediaClient::delete_album( (int) $album_id, (int) $user_id ) ? 0 : 1;
		}

		if ( $kept > 0 ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- one line per deleted space, for the site owner's log.
			error_log( sprintf( 'BuddyNext: MediaVerse kept %d album(s) of deleted space %d; they stay hidden from every BuddyNext page.', $kept, $space_id ) );
		}
	}
}
