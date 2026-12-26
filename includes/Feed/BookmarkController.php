<?php // phpcs:disable WordPress.Files.FileName.NotHyphenatedLowercase,WordPress.Files.FileName.InvalidClassFileName -- PSR-4 naming used throughout this plugin.
/**
 * REST controller for bookmarks.
 *
 * Routes (all under buddynext/v1):
 *   POST   /posts/{id}/bookmark — bookmark a post (auth required)
 *   DELETE /posts/{id}/bookmark — remove bookmark (auth required)
 *   GET    /me/bookmarks        — list bookmarked post IDs (auth required)
 *
 * @package BuddyNext\Feed
 */

declare( strict_types=1 );

namespace BuddyNext\Feed;

use BuddyNext\Feed\BookmarkService;
use BuddyNext\Feed\PostService;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use BuddyNext\REST\BaseRestController;

/**
 * Handles bookmark add/remove and bookmark-list reads.
 */
class BookmarkController extends BaseRestController {

	/**
	 * Register the controller's routes.
	 */
	public function register_routes(): void {
		register_rest_route(
			'buddynext/v1',
			'/posts/(?P<id>[\d]+)/bookmark',
			array(
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'bookmark' ),
					'permission_callback' => array( $this, 'require_bookmark' ),
				),
				array(
					'methods'             => 'DELETE',
					'callback'            => array( $this, 'unbookmark' ),
					'permission_callback' => array( $this, 'require_auth' ),
				),
			)
		);

		register_rest_route(
			'buddynext/v1',
			'/me/bookmarks',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'get_bookmarks' ),
				'permission_callback' => array( $this, 'require_auth' ),
				'args'                => array(
					'expand'   => array(
						'type'              => 'string',
						'default'           => '',
						'enum'              => array( '', 'posts' ),
						'sanitize_callback' => 'sanitize_key',
					),
					'per_page' => array(
						'type'    => 'integer',
						'default' => 20,
						'minimum' => 1,
						'maximum' => 50,
					),
					'page'     => array(
						'type'    => 'integer',
						'default' => 1,
						'minimum' => 1,
					),
				),
			)
		);
	}

	/**
	 * Resolve the shared BookmarkService.
	 *
	 * Uses the container singleton (the same instance the post-card template
	 * reads through) so a write here busts the exact cache a subsequent read
	 * sees — avoiding any stale-bookmark window. Falls back to a new instance
	 * when the container is unavailable.
	 *
	 * @return BookmarkService
	 */
	private function bookmarks(): BookmarkService {
		return function_exists( 'buddynext_service' )
			? buddynext_service( 'bookmarks' )
			: new BookmarkService();
	}

	/**
	 * Permission callback for saving a post: a member who may interact, on a site with Bookmarks on.
	 *
	 * Removing a bookmark and reading the saved list stay open when the feature is
	 * off, so a member can still clear or see what they saved earlier.
	 *
	 * @return true|WP_Error
	 */
	public function require_bookmark(): bool|WP_Error {
		$allowed = $this->require_interact();

		return true === $allowed
			? ( buddynext_feature_refusal( 'bookmarks', 'bookmarks_disabled', __( 'Saving posts is turned off on this community.', 'buddynext' ) ) ?? true )
			: $allowed;
	}

	/**
	 * Bookmark a post.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function bookmark( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$post_id = (int) $request->get_param( 'id' );
		$user_id = get_current_user_id();

		// Same gate the read endpoints use: no engagement with a post the viewer
		// cannot see.
		$hidden = $this->engagement_target_error( 'post', $post_id );
		if ( $hidden instanceof WP_Error ) {
			return $hidden;
		}

		$this->bookmarks()->bookmark( $user_id, $post_id );

		return new WP_REST_Response( array( 'bookmarked' => true ), 200 );
	}

	/**
	 * Remove a bookmark.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response
	 */
	public function unbookmark( WP_REST_Request $request ): WP_REST_Response {
		$post_id = (int) $request->get_param( 'id' );
		$user_id = get_current_user_id();

		$this->bookmarks()->unbookmark( $user_id, $post_id );

		return new WP_REST_Response( array( 'bookmarked' => false ), 200 );
	}

	/**
	 * Return the current user's bookmarked post IDs.
	 *
	 * Default response is the legacy IDs-only shape so existing clients
	 * (post-card bookmark toggle) keep working unchanged:
	 *   { ids: int[] }
	 *
	 * When `?expand=posts` is passed, returns paginated hydrated post records
	 * with the same visibility gates as the bookmarks hub template:
	 *   { items: array[], total: int, page: int, per_page: int, has_more: bool }
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response
	 */
	public function get_bookmarks( WP_REST_Request $request ): WP_REST_Response {
		$user_id = get_current_user_id();
		$expand  = (string) ( $request->get_param( 'expand' ) ?? '' );

		// The id-only shape is the native app's "all my saved ids" call. It is
		// deliberately the ONLY caller that still loads the whole set.
		if ( 'posts' !== $expand ) {
			return new WP_REST_Response( array( 'ids' => $this->bookmarks()->user_bookmarks( $user_id ) ), 200 );
		}

		$per_page = max( 1, min( 50, (int) ( $request->get_param( 'per_page' ) ?? 20 ) ) );
		$page     = max( 1, (int) ( $request->get_param( 'page' ) ?? 1 ) );
		$offset   = ( $page - 1 ) * $per_page;

		// Page IN SQL. This used to fetch every bookmark the member had ever made and
		// then array_slice() twenty rows out of it — an unbounded read wearing a
		// pagination costume — and get its total by count()ing the array it had just
		// been forced to build. Both are now bounded: LIMIT/OFFSET on
		// (user_id, created_at), and a COUNT(*) for the total.
		$page_ids = $this->bookmarks()->paged_bookmarks( $user_id, $per_page + 1, $offset );
		$has_more = count( $page_ids ) > $per_page;
		if ( $has_more ) {
			$page_ids = array_slice( $page_ids, 0, $per_page );
		}

		$items = $this->hydrate_visible_posts( $page_ids, $user_id );
		// Enrich through the feed's builder so a saved post renders exactly like its feed
		// card (author + content_html + viewer_state + media), not a raw row (#10104866988).
		$items = ( new FeedController() )->enrich_for_rest( $items, $user_id );

		// The total is what the member can see, like the items: a saved post they
		// can no longer open (deleted, now private, its photos narrowed to Only me)
		// is not counted. One batched visibility pass over their own saved ids
		// (already cached by user_bookmarks()).
		$total = count( ( new PostService() )->filter_visible( $this->bookmarks()->user_bookmarks( $user_id ), $user_id ) );

		return new WP_REST_Response(
			array(
				'items'    => $items,
				'total'    => $total,
				'page'     => $page,
				'per_page' => $per_page,
				'has_more' => $has_more,
			),
			200
		);
	}

	/**
	 * Hydrate a list of post IDs into visible post records.
	 *
	 * PostService::filter_visible() decides, the one gate every post list uses
	 * (hidden authors, Space visibility, audience, status), resolved for the page
	 * in one batch. Order is preserved.
	 *
	 * @param int[] $post_ids Post IDs to hydrate.
	 * @param int   $viewer   Viewing user ID.
	 * @return array<int,array<string,mixed>> Hydrated, visible posts (order preserved).
	 */
	private function hydrate_visible_posts( array $post_ids, int $viewer ): array {
		$post_service = new PostService();
		$visible      = array();
		foreach ( $post_service->filter_visible( $post_ids, $viewer ) as $post_id ) {
			$post = $post_service->get( $post_id );
			if ( null !== $post ) {
				$visible[] = $post;
			}
		}

		return $visible;
	}

	/**
	 * Permission callback: require an authenticated user.
	 *
	 * @return true|WP_Error
	 */
}
