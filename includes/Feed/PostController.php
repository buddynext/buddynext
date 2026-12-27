<?php // phpcs:disable WordPress.Files.FileName.NotHyphenatedLowercase,WordPress.Files.FileName.InvalidClassFileName -- PSR-4 naming used throughout this plugin.
/**
 * REST controller for post CRUD.
 *
 * Routes (all under buddynext/v1):
 *   POST   /posts           — create a post
 *   GET    /posts/{id}      — get a post
 *   PUT    /posts/{id}      — update a post (owner only)
 *   DELETE /posts/{id}      — delete a post (owner only)
 *   POST   /posts/{id}/pin  — pin your own post to your profile (owner only)
 *   DELETE /posts/{id}/pin  — unpin it (owner only)
 *
 * @package BuddyNext\Feed
 */

declare( strict_types=1 );

namespace BuddyNext\Feed;

use BuddyNext\Feed\PostService;
use BuddyNext\REST\Idempotency;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use BuddyNext\REST\BaseRestController;

/**
 * Handles post lifecycle over REST.
 */
class PostController extends BaseRestController {

	/**
	 * Register the controller's routes.
	 */
	public function register_routes(): void {
		register_rest_route(
			'buddynext/v1',
			'/posts',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'create_post' ),
				'permission_callback' => array( $this, 'require_create_post' ),
				// Schema for the create-post payload: gives the REST layer type
				// validation + sanitisation + self-documentation. Every field is
				// optional here — PostService::create() owns the business rules
				// (e.g. content required unless poll/media), so requiredness is not
				// duplicated. create_post()/PostService still sanitise as
				// defence-in-depth.
				// Types are declared (not custom sanitize_callbacks) so the REST
				// layer validates + coerces by schema uniformly; create_post() /
				// PostService::create() remain the single sanitisation point.
				'args'                => array(
					'type'                    => array(
						'type'        => 'string',
						'description' => __( 'Post type slug (text, photo, poll, link, announcement, …).', 'buddynext' ),
						'required'    => false,
					),
					'content'                 => array(
						'type'        => 'string',
						'description' => __( 'Post body text.', 'buddynext' ),
						'required'    => false,
					),
					'privacy'                 => array(
						'type'        => 'string',
						'description' => __( 'Audience: public, followers, connections, space_members or private (members = public, or signed-in members on a photo or video post; empty = site default). Any other value is refused with 400. Where the site owner sets who can see uploads, a photo or video post is stored no wider than that.', 'buddynext' ),
						'required'    => false,
					),
					'members_only'            => array(
						'type'        => 'boolean',
						'description' => __( 'Paywall the post to members. Honoured only for owners / space admins.', 'buddynext' ),
						'required'    => false,
					),
					'space_id'                => array(
						'type'        => 'integer',
						'description' => __( 'Target space ID; 0 or omitted posts to the global feed.', 'buddynext' ),
						'required'    => false,
					),
					'media_ids'               => array(
						'type'        => 'array',
						'description' => __( 'Attached media attachment IDs.', 'buddynext' ),
						'required'    => false,
						'items'       => array( 'type' => 'integer' ),
					),
					'link_url'                => array(
						'type'        => 'string',
						'description' => __( 'URL for a link-preview post.', 'buddynext' ),
						'required'    => false,
					),
					'link_meta'               => array(
						'type'        => 'object',
						'description' => __( 'Resolved link-preview metadata (title, description, thumbnail).', 'buddynext' ),
						'required'    => false,
					),
					'document_id'             => array(
						'type'        => 'integer',
						'description' => __( 'MediaVerse document ID attached from the composer (type=document).', 'buddynext' ),
						'required'    => false,
					),
					'options'                 => array(
						'type'        => 'array',
						'description' => __( 'Poll option labels (type=poll).', 'buddynext' ),
						'required'    => false,
						'items'       => array( 'type' => 'string' ),
					),
					'poll_end_date'           => array(
						'type'        => 'string',
						'description' => __( 'Poll close datetime, UTC Y-m-d H:i:s (type=poll).', 'buddynext' ),
						'required'    => false,
					),
					'content_warning'         => array(
						'type'        => 'boolean',
						'description' => __( 'Whether the post carries a content warning.', 'buddynext' ),
						'required'    => false,
					),
					'content_warning_type'    => array(
						'type'        => 'string',
						'description' => __( 'Content-warning category (nsfw, spoilers, violence, language).', 'buddynext' ),
						'required'    => false,
					),
					'scheduled_at'            => array(
						'type'        => 'string',
						'description' => __( 'Future publish datetime, UTC Y-m-d H:i:s (requires schedule-post capability).', 'buddynext' ),
						'required'    => false,
					),
					'announcement_expires_at' => array(
						'type'        => 'string',
						'description' => __( 'Announcement auto-expire datetime, UTC Y-m-d H:i:s (type=announcement).', 'buddynext' ),
						'required'    => false,
					),
					Idempotency::PARAM        => Idempotency::arg(),
				),
			)
		);

		register_rest_route(
			'buddynext/v1',
			'/posts/(?P<id>[\d]+)',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'get_post' ),
					'permission_callback' => '__return_true',
				),
				array(
					'methods'             => 'PUT',
					'callback'            => array( $this, 'update_post' ),
					'permission_callback' => array( $this, 'require_edit_post' ),
				),
				array(
					'methods'             => 'DELETE',
					'callback'            => array( $this, 'delete_post' ),
					'permission_callback' => array( $this, 'require_delete_post' ),
				),
			)
		);

		register_rest_route(
			'buddynext/v1',
			'/me/scheduled-posts',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'my_scheduled_posts' ),
				'permission_callback' => array( $this, 'require_auth' ),
				'args'                => array(
					'cursor'   => array(
						'type'              => 'string',
						'required'          => false,
						'description'       => 'Opaque keyset cursor from a previous response.',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'per_page' => array(
						'type'              => 'integer',
						'default'           => 20,
						'minimum'           => 1,
						'maximum'           => 100,
						'sanitize_callback' => 'absint',
					),
				),
			)
		);

		register_rest_route(
			'buddynext/v1',
			'/me/pending-posts',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'my_pending_posts' ),
				'permission_callback' => array( $this, 'require_auth' ),
				'args'                => array(
					'per_page' => array(
						'type'              => 'integer',
						'default'           => 20,
						'minimum'           => 1,
						'maximum'           => 100,
						'sanitize_callback' => 'absint',
					),
				),
			)
		);

		register_rest_route(
			'buddynext/v1',
			'/link-preview',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'link_preview' ),
				'permission_callback' => array( $this, 'require_auth' ),
				'args'                => array(
					'url' => array(
						'required'          => true,
						'type'              => 'string',
						'sanitize_callback' => 'esc_url_raw',
					),
				),
			)
		);

		register_rest_route(
			'buddynext/v1',
			'/posts/(?P<id>[\d]+)/pin',
			array(
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'pin_post' ),
					'permission_callback' => array( $this, 'require_auth' ),
				),
				array(
					'methods'             => 'DELETE',
					'callback'            => array( $this, 'unpin_post' ),
					'permission_callback' => array( $this, 'require_auth' ),
				),
			)
		);
	}

	/**
	 * Permission callback for creating a post.
	 *
	 * Posting inside a Space is governed by the Space post capability (with the
	 * Space as context), a feed post by create-post, a scheduled post also by
	 * schedule-post, and an announcement also by PostService::announcement_refusal().
	 * Asked here, the route tells a client the answer the post
	 * gives; PostService::create() keeps the checks that read the content.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return true|WP_Error
	 */
	public function require_create_post( WP_REST_Request $request ): bool|WP_Error {
		$auth = $this->require_auth();
		if ( true !== $auth ) {
			return $auth;
		}

		$space_id = (int) $request->get_param( 'space_id' );
		$gate     = $space_id > 0
			? $this->require_cap( 'buddynext-spaces/post', array( 'space_id' => $space_id ) )
			: $this->require_cap( 'buddynext-feed/create-post' );
		if ( is_wp_error( $gate ) ) {
			return $gate;
		}

		if ( $request->get_param( 'scheduled_at' ) ) {
			$gate = $this->require_cap( 'buddynext-feed/schedule-post' );
			if ( is_wp_error( $gate ) ) {
				return $gate;
			}
		}

		if ( 'announcement' === sanitize_key( (string) ( $request->get_param( 'type' ) ?? '' ) ) ) {
			return $this->permission_refusal( ( new PostService() )->announcement_refusal( get_current_user_id(), $space_id ) );
		}

		return true;
	}

	/**
	 * Permission callback for editing a post: the answer PostService::update() gives.
	 *
	 * The service's own refusal (suspended, not the author or a moderator, edit
	 * window closed) is returned when it is a 401/403. A missing or hidden post
	 * passes so the handler answers its own 404.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return true|WP_Error
	 */
	public function require_edit_post( WP_REST_Request $request ): bool|WP_Error {
		$auth = $this->require_auth();
		if ( true !== $auth ) {
			return $auth;
		}

		$data = null !== $request->get_param( 'content' ) ? array( 'content' => (string) $request->get_param( 'content' ) ) : array();
		return $this->permission_refusal( ( new PostService() )->edit_refusal( (int) $request->get_param( 'id' ), get_current_user_id(), $data ) );
	}

	/**
	 * Permission callback for deleting a post.
	 *
	 * Deleting your own post is always allowed; deleting another member's needs
	 * the delete-any-post capability. A missing post passes so the handler
	 * answers its own 404.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return true|WP_Error
	 */
	public function require_delete_post( WP_REST_Request $request ): bool|WP_Error {
		$auth = $this->require_auth();
		if ( true !== $auth ) {
			return $auth;
		}

		$post = ( new PostService() )->get( (int) $request->get_param( 'id' ) );

		return null === $post || PostService::may_delete( $post, get_current_user_id() ) ? true : $this->require_cap( 'buddynext-feed/delete-any-post' );
	}

	/**
	 * Create a post. A retry with the same Idempotency-Key / client_request_id returns the first post.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function create_post( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		return Idempotency::run(
			'post',
			$request,
			fn() => $this->insert_post( $request ),
			fn( int $id ) => $this->created_post( $id, get_current_user_id() )
		);
	}

	/**
	 * Create the post; create_post() wraps this in the idempotency key.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response|WP_Error
	 */
	private function insert_post( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$user_id  = get_current_user_id();
		$space_id = $request->get_param( 'space_id' ) ? (int) $request->get_param( 'space_id' ) : null;

		$data = array(
			'type'                    => sanitize_key( $request->get_param( 'type' ) ?? 'text' ),
			'content'                 => (string) ( $request->get_param( 'content' ) ?? '' ),
			'privacy'                 => null !== $request->get_param( 'privacy' ) ? sanitize_key( (string) $request->get_param( 'privacy' ) ) : null,
			'space_id'                => $space_id,
			'media_ids'               => $request->get_param( 'media_ids' ),
			'link_url'                => $this->parse_link_url( $request ),
			'link_meta'               => $request->get_param( 'link_meta' ),
			'options'                 => $request->get_param( 'options' ),
			// Optional poll deadline (UTC datetime); only honoured for type=poll.
			'poll_end_date'           => $request->get_param( 'poll_end_date' ),
			'content_warning'         => (bool) $request->get_param( 'content_warning' ),
			'content_warning_type'    => $this->sanitize_warning_type( $request->get_param( 'content_warning_type' ) ),
			// Owner control; PostService::create() ignores it unless the author may
			// gate this post (site admin, or owner/moderator of its space).
			'members_only'            => (bool) $request->get_param( 'members_only' ),
			'scheduled_at'            => $request->get_param( 'scheduled_at' ),
			// Optional announcement expiry (UTC datetime); only honoured for type=announcement.
			'announcement_expires_at' => $request->get_param( 'announcement_expires_at' ),
		);

		// A document attachment is an id-only link_meta — never a title snapshot,
		// because the card is rendered per viewer. PostService::create() checks the
		// poster can see the document, so a crafted id cannot attach another's.
		$document_id = (int) ( $request->get_param( 'document_id' ) ?? 0 );
		// A post carries one of poll, announcement or document. Typing it 'document' here would
		// drop the poll options or the announcement without a word, so refuse instead.
		if ( $document_id > 0 && in_array( $data['type'], array( 'poll', 'announcement' ), true ) ) {
			return new WP_Error(
				'tool_conflict',
				__( 'A post can have a poll, an announcement or a document, not two of them.', 'buddynext' ),
				array( 'status' => 400 )
			);
		}
		if ( 'document' === $data['type'] || $document_id > 0 ) {
			$data['type']      = 'document';
			$data['link_meta'] = array( 'doc_id' => $document_id );
		}

		$service = function_exists( 'buddynext_service' )
			? buddynext_service( 'post_service' )
			: new PostService();

		$result = $service->create( $user_id, $data );

		if ( is_wp_error( $result ) ) {
			// Safeguard errors already carry a status code; preserve it when present.
			$error_data = $result->get_error_data();
			if ( empty( $error_data['status'] ) ) {
				$result->add_data( array( 'status' => 400 ) );
			}
			return $result;
		}

		return new WP_REST_Response( $this->created_post( (int) $result, $user_id ), 201 );
	}

	/**
	 * The create response for a post: the row plus, for a live post, its rendered card.
	 *
	 * Also the idempotent replay, so a retry gets the same shape. Null when the post is gone.
	 *
	 * @param int $post_id Post ID.
	 * @param int $user_id Author viewing it.
	 * @return array<string,mixed>|null
	 */
	private function created_post( int $post_id, int $user_id ): ?array {
		$service = function_exists( 'buddynext_service' ) ? buddynext_service( 'post_service' ) : new PostService();
		$post    = $service->get( $post_id );
		if ( ! is_array( $post ) || 'deleted' === ( $post['status'] ?? '' ) ) {
			return null;
		}

		// Attach the server-rendered card so the composer can prepend the new
		// post in place (no reload). Only for live (published) posts — held
		// (pending) and scheduled posts are not in the live feed, so the client
		// shows a status toast instead of inserting a card.
		if ( 'published' === ( $post['status'] ?? 'published' ) ) {
			$post['html'] = FeedController::render_card_html( $post, $user_id, 'home' );
		}

		return $post;
	}

	/**
	 * The current member's scheduled posts, soonest first (profile Scheduled tab).
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response
	 */
	public function my_scheduled_posts( WP_REST_Request $request ): WP_REST_Response {
		$user_id = get_current_user_id();
		$cursor  = $request->get_param( 'cursor' ) ? (string) $request->get_param( 'cursor' ) : null;
		$page    = ( new PostService() )->user_scheduled_posts( $user_id, absint( $request->get_param( 'per_page' ) ), $cursor );

		$page['items'] = ( new FeedController() )->enrich_for_rest( $page['items'], $user_id );

		return new WP_REST_Response( $page, 200 );
	}

	/**
	 * GET /me/pending-posts — the current member's own posts held for approval,
	 * so the front end can show a "waiting for review" surface. Members only ever
	 * see their own held posts here.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response
	 */
	public function my_pending_posts( WP_REST_Request $request ): WP_REST_Response {
		$user_id  = get_current_user_id();
		$per_page = absint( $request->get_param( 'per_page' ) );
		$items    = ( new PostService() )->get_pending_by_author( $user_id, $per_page );

		return new WP_REST_Response(
			array(
				'items' => $items,
				'total' => count( $items ),
			),
			200
		);
	}

	/**
	 * Return Open Graph metadata for a URL so the composer can render a live
	 * link-preview card before the post is submitted.
	 *
	 * Gated on the site-owner `buddynext_enable_link_preview` toggle (default on)
	 * so disabling previews disables both the fetch and the rendered card. Returns
	 * a flat { url, title, description, thumbnail, sig } payload; empty strings when the
	 * URL is unreachable or carries no OG tags.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function link_preview( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		if ( ! (bool) get_option( 'buddynext_enable_link_preview', true ) ) {
			return new WP_Error(
				'link_preview_disabled',
				__( 'Link previews are disabled.', 'buddynext' ),
				array( 'status' => 403 )
			);
		}

		$url = esc_url_raw( (string) ( $request->get_param( 'url' ) ?? '' ) );
		if ( '' === $url || ! wp_http_validate_url( $url ) ) {
			return new WP_Error(
				'invalid_url',
				__( 'A valid URL is required.', 'buddynext' ),
				array( 'status' => 400 )
			);
		}

		$service = function_exists( 'buddynext_service' )
			? buddynext_service( 'post_service' )
			: new PostService();

		$meta = $service->og_meta( $url );

		return new WP_REST_Response(
			array(
				'url'         => $url,
				'title'       => (string) ( $meta['title'] ?? '' ),
				'description' => (string) ( $meta['description'] ?? '' ),
				'thumbnail'   => (string) ( $meta['thumbnail'] ?? '' ),
				// The picture's size, read once here and sent back in link_meta so the card can pick its layout.
				'thumb_w'     => (int) ( $meta['thumb_w'] ?? 0 ),
				'thumb_h'     => (int) ( $meta['thumb_h'] ?? 0 ),
				// Sent back in link_meta.sig on POST /posts so the post keeps this preview as resolved here.
				'sig'         => PostService::preview_signature( $url, $meta ),
			),
			200
		);
	}

	/**
	 * Get a single post.
	 *
	 * Enforces four authorization gates so that a `__return_true` permission
	 * callback never leaks privacy-restricted content:
	 *   1. Block list — if either user has blocked the other, return 404 so the
	 *      post's existence is not disclosed.
	 *   2. Secret-space membership — posts in spaces of type `secret` are only
	 *      visible to active space members and site admins.
	 *   3. Followers-only privacy — `followers` posts are visible to the author
	 *      and to users following the author at request time.
	 *   4. Private privacy — `private` posts are visible to the author only.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_post( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$post_id = (int) $request->get_param( 'id' );
		$service = new PostService();
		$post    = $service->get( $post_id );

		if ( null === $post ) {
			return new WP_Error(
				'post_not_found',
				__( 'Post not found.', 'buddynext' ),
				array( 'status' => 404 )
			);
		}

		// Single source of truth for the 4 privacy gates (block / secret-space /
		// followers-only / private). Reused by the engagement-read endpoints so the
		// gate logic lives in exactly one place.
		$denied = $service->visibility_error( $post_id, get_current_user_id() );
		if ( $denied instanceof WP_Error ) {
			return $denied;
		}

		// Enrich through the SAME builder the feed uses, so a post opened cold (deeplink,
		// notification) carries author + content_html + viewer_state + media - identical to
		// its feed card. Without this the single-post read returned a raw row (#10104866988).
		$enriched = ( new FeedController() )->enrich_for_rest( array( $post ), get_current_user_id() );

		return new WP_REST_Response( $enriched[0] ?? $post, 200 );
	}

	/**
	 * Update a post's content or privacy.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function update_post( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$post_id = (int) $request->get_param( 'id' );
		$user_id = get_current_user_id();
		$service = new PostService();

		$data = array();
		if ( null !== $request->get_param( 'content' ) ) {
			$data['content'] = (string) $request->get_param( 'content' );
		}
		if ( null !== $request->get_param( 'privacy' ) ) {
			$data['privacy'] = sanitize_key( $request->get_param( 'privacy' ) );
		}
		if ( null !== $request->get_param( 'members_only' ) ) {
			// PostService::update() re-checks gating authority before persisting.
			$data['members_only'] = (bool) $request->get_param( 'members_only' );
		}
		// A reschedule. Same capability as setting a schedule in the first place — otherwise
		// this is a back door into scheduling for anyone who can edit. PostService::update()
		// then rejects it on anything that is not still `scheduled`, so the edit form cannot
		// become a second route for dragging a PUBLISHED post back out of the feed.
		if ( null !== $request->get_param( 'scheduled_at' ) ) {
			$sched_gate = $this->require_cap( 'buddynext-feed/schedule-post' );
			if ( is_wp_error( $sched_gate ) ) {
				return $sched_gate;
			}
			$data['scheduled_at'] = sanitize_text_field( (string) $request->get_param( 'scheduled_at' ) );
		}

		// Remove-only: a truthy flag clears the post's link preview. There is
		// deliberately no parameter for setting a url/title/description — see the
		// note in PostService::update().
		if ( null !== $request->get_param( 'remove_link_preview' ) ) {
			$data['remove_link_preview'] = (bool) $request->get_param( 'remove_link_preview' );
		}
		if ( null !== $request->get_param( 'content_warning' ) ) {
			$data['content_warning'] = (bool) $request->get_param( 'content_warning' );
		}
		if ( null !== $request->get_param( 'content_warning_type' ) ) {
			$data['content_warning_type'] = $this->sanitize_warning_type( $request->get_param( 'content_warning_type' ) );
		}
		// The post's full media list after the edit (add and remove in one field);
		// PostService::update() checks every id belongs to the post's author.
		if ( null !== $request->get_param( 'media_ids' ) ) {
			$data['media_ids'] = array_map( 'absint', (array) $request->get_param( 'media_ids' ) );
		}

		$result = $service->update( $post_id, $user_id, $data );

		if ( is_wp_error( $result ) ) {
			return self::forbidden_unless_status( $result );
		}

		// The saved text as the feed formats it (mentions and hashtags linked), so
		// the card can show the edit as the next page load would. Same field the
		// feed list and the comment PUT already send.
		$post                 = (array) $service->get( $post_id );
		$post['content']      = buddynext_member_text( 'post', $post_id, (string) ( $post['content'] ?? '' ) );
		$post['content_html'] = buddynext_format_content( $post['content'] );

		return new WP_REST_Response( $post, 200 );
	}

	/**
	 * Delete a post.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function delete_post( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$post_id = (int) $request->get_param( 'id' );
		$user_id = get_current_user_id();
		$service = new PostService();

		$result = $service->delete( $post_id, $user_id );

		if ( is_wp_error( $result ) ) {
			return self::forbidden_unless_status( $result );
		}

		return new WP_REST_Response( array( 'deleted' => true ), 200 );
	}

	/**
	 * Pin a post.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function pin_post( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		// Authorization is the service's job: pinning is a member putting their own
		// post at the top of their own profile, so the service allows the owner
		// only. There is no capability a role can hold to pin someone else's post.
		// Same model as delete_post(): require_auth on the route, the check in the
		// service.
		$post_id = (int) $request->get_param( 'id' );
		$user_id = get_current_user_id();
		$result  = ( new PostService() )->pin( $post_id, $user_id );

		if ( is_wp_error( $result ) ) {
			return self::forbidden_unless_status( $result );
		}

		return new WP_REST_Response( array( 'pinned' => true ), 200 );
	}

	/**
	 * Unpin a post.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function unpin_post( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		// Authorization delegated to the service (owner / admin / space moderator),
		// mirroring pin_post() and delete_post().
		$post_id = (int) $request->get_param( 'id' );
		$user_id = get_current_user_id();
		$result  = ( new PostService() )->unpin( $post_id, $user_id );

		if ( is_wp_error( $result ) ) {
			return self::forbidden_unless_status( $result );
		}

		return new WP_REST_Response( array( 'pinned' => false ), 200 );
	}

	/**
	 * A service refusal as a REST error: the service's own status wins (404 for a
	 * missing post, 409 not scheduled, 400 empty post); only an error that carries
	 * none reads as 403. Forcing 403 on every error answered "not allowed" for a
	 * post that does not exist.
	 *
	 * @param WP_Error $error Service error.
	 * @return WP_Error
	 */
	private static function forbidden_unless_status( WP_Error $error ): WP_Error {
		$data = $error->get_error_data();
		if ( ! is_array( $data ) || empty( $data['status'] ) ) {
			$error->add_data( array( 'status' => 403 ) );
		}
		return $error;
	}

	/**
	 * Validate and return a content_warning_type value, or null when invalid/absent.
	 *
	 * Allowed types: nsfw, spoilers, violence, language.
	 *
	 * @param mixed $raw Raw value from the request parameter.
	 * @return string|null
	 */
	private function sanitize_warning_type( mixed $raw ): ?string {
		if ( null === $raw ) {
			return null;
		}

		$value = sanitize_key( (string) $raw );

		return in_array( $value, \BuddyNext\Moderation\ModerationService::CONTENT_WARNING_TYPES, true ) ? $value : null;
	}

	/**
	 * Sanitize and return the link_url from the request, or null if empty.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return string|null
	 */
	private function parse_link_url( WP_REST_Request $request ): ?string {
		$raw = esc_url_raw( (string) ( $request->get_param( 'link_url' ) ?? '' ) );
		return '' !== $raw ? $raw : null;
	}

	/**
	 * Permission callback: require an authenticated user.
	 *
	 * @return true|WP_Error
	 */
}
