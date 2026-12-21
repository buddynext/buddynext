<?php // phpcs:disable WordPress.Files.FileName.NotHyphenatedLowercase,WordPress.Files.FileName.InvalidClassFileName -- PSR-4 naming used throughout this plugin.
/**
 * REST controller for follow relationships.
 *
 * Routes (all under buddynext/v1):
 *   POST   /users/{id}/follow         — follow a user
 *   DELETE /users/{id}/follow         — unfollow a user
 *   GET    /users/{id}/followers      — list user's followers (public)
 *   GET    /users/{id}/following      — list who a user follows (public)
 *   GET    /follow-suggestions        — friends-of-friends suggestions (+ `exhausted`)
 *   POST   /follow-suggestions/{id}/dismiss — "Not now": skip a suggestion (silent, 90 days)
 *   DELETE /follow-suggestions/dismissed    — reset every skipped suggestion
 *
 * @package BuddyNext\SocialGraph
 */

declare( strict_types=1 );

namespace BuddyNext\SocialGraph;

use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use BuddyNext\REST\BaseRestController;

/**
 * Handles follow/unfollow and follow-graph reads.
 */
class FollowController extends BaseRestController {

	/**
	 * Register the controller's routes.
	 */
	public function register_routes(): void {
		register_rest_route(
			'buddynext/v1',
			'/users/(?P<id>[\d]+)/follow',
			array(
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'follow' ),
					'permission_callback' => array( $this, 'require_follow' ),
				),
				array(
					'methods'             => 'DELETE',
					'callback'            => array( $this, 'unfollow' ),
					'permission_callback' => array( $this, 'require_follow' ),
				),
			)
		);

		// One page contract for the three network lists (followers, following,
		// connections). expand=members hydrates member cards (maybe_expand_members()).
		$network_args = array(
			'per_page' => array(
				'type'              => 'integer',
				'default'           => 20,
				'sanitize_callback' => 'absint',
			),
			'cursor'   => array(
				'type'              => 'string',
				'default'           => '',
				'sanitize_callback' => 'sanitize_text_field',
				'description'       => 'Opaque keyset cursor from a prior response next_cursor. Omit for the first page.',
			),
		);

		register_rest_route(
			'buddynext/v1',
			'/users/(?P<id>[\d]+)/followers',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'get_followers' ),
				'permission_callback' => '__return_true',
				'args'                => $network_args,
			)
		);

		register_rest_route(
			'buddynext/v1',
			'/users/(?P<id>[\d]+)/following',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'get_following' ),
				'permission_callback' => '__return_true',
				'args'                => $network_args,
			)
		);

		// Another member's accepted connections: the profile Network > Connections
		// tab. /me/connections stays the viewer's own list.
		register_rest_route(
			'buddynext/v1',
			'/users/(?P<id>[\d]+)/connections',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'get_connections' ),
				'permission_callback' => '__return_true',
				'args'                => $network_args,
			)
		);

		register_rest_route(
			'buddynext/v1',
			'/follow-suggestions',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'get_suggestions' ),
				'permission_callback' => array( $this, 'require_auth' ),
				'args'                => array(
					// This route declared no args at all and returned bare ids, so
					// an app rendering "who to follow" had to fetch one profile per
					// suggestion just to draw a name and an avatar. Same expansion
					// contract the connections and bookmarks routes already use.
					'expand' => array(
						'required'          => false,
						'type'              => 'string',
						'description'       => 'Comma-separated expansions. `members` returns hydrated member objects (avatar, handle, headline, follow state) alongside the ids, in one batched call.',
						'sanitize_callback' => 'sanitize_text_field',
					),
				),
			)
		);

		// "Not now": the current member's own skips only. The route names the suggested
		// member, never whose list it is, so nobody can skip on another member's behalf.
		register_rest_route(
			'buddynext/v1',
			'/follow-suggestions/(?P<user_id>[\d]+)/dismiss',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'dismiss_suggestion' ),
				'permission_callback' => array( $this, 'require_auth' ),
			)
		);

		register_rest_route(
			'buddynext/v1',
			'/follow-suggestions/dismissed',
			array(
				'methods'             => 'DELETE',
				'callback'            => array( $this, 'reset_dismissed_suggestions' ),
				'permission_callback' => array( $this, 'require_auth' ),
			)
		);

		register_rest_route(
			'buddynext/v1',
			'/me/follow-requests',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'list_follow_requests' ),
				'permission_callback' => array( $this, 'require_auth' ),
			)
		);

		register_rest_route(
			'buddynext/v1',
			'/me/follow-requests/(?P<follower_id>[\d]+)/approve',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'approve_follow_request' ),
				'permission_callback' => array( $this, 'require_auth' ),
			)
		);

		register_rest_route(
			'buddynext/v1',
			'/me/follow-requests/(?P<follower_id>[\d]+)/reject',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'reject_follow_request' ),
				'permission_callback' => array( $this, 'require_auth' ),
			)
		);

		register_rest_route(
			'buddynext/v1',
			'/me/follow-requests/count',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'follow_requests_count' ),
				'permission_callback' => array( $this, 'require_auth' ),
			)
		);

		register_rest_route(
			'buddynext/v1',
			'/users/(?P<id>[\d]+)/follow/status',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'follow_status' ),
				'permission_callback' => array( $this, 'require_auth' ),
				'args'                => array(
					'id' => array(
						'required' => true,
						'type'     => 'integer',
						'minimum'  => 1,
					),
				),
			)
		);

		register_rest_route(
			'buddynext/v1',
			'/users/(?P<id>[\d]+)/account-type',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'account_type' ),
				// Auth-gated: a member's private/public account state is not anonymous
				// data — don't expose it to logged-out callers. No public caller relies
				// on this; it is only meaningful to a logged-in viewer deciding how to
				// follow or connect.
				'permission_callback' => array( $this, 'require_auth' ),
				'args'                => array(
					'id' => array(
						'required' => true,
						'type'     => 'integer',
						'minimum'  => 1,
					),
				),
			)
		);
	}

	/**
	 * GET /users/{id}/follow/status — the current user's follow state for a target.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response
	 */
	public function follow_status( WP_REST_Request $request ): WP_REST_Response {
		$me      = get_current_user_id();
		$target  = (int) $request['id'];
		$follows = buddynext_service( 'follows' );

		return new WP_REST_Response(
			array(
				'is_following' => $follows->is_following( $me, $target ),
				'is_pending'   => $follows->has_pending_request( $me, $target ),
			),
			200
		);
	}

	/**
	 * GET /users/{id}/account-type — whether the target account is private (auth required).
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response
	 */
	public function account_type( WP_REST_Request $request ): WP_REST_Response {
		$target = (int) $request['id'];

		return new WP_REST_Response(
			array( 'is_private' => buddynext_service( 'follows' )->is_private_account( $target ) ),
			200
		);
	}

	/**
	 * GET /me/follow-requests/count — pending inbound follow-request count.
	 *
	 * @return WP_REST_Response
	 */
	public function follow_requests_count(): WP_REST_Response {
		return new WP_REST_Response(
			array( 'count' => buddynext_service( 'follows' )->pending_followers_count( get_current_user_id() ) ),
			200
		);
	}

	/**
	 * Permission callback for following and unfollowing: a signed-in member whose
	 * role may follow. Unfollow is gated like follow, so a role denied the follow
	 * capability cannot change follow state either way.
	 *
	 * @return true|WP_Error
	 */
	public function require_follow(): bool|WP_Error {
		return $this->require_auth_cap( 'buddynext-connections/follow' );
	}

	/**
	 * Follow a user.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function follow( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$target_id  = (int) $request->get_param( 'id' );
		$current_id = get_current_user_id();

		if ( ! get_userdata( $target_id ) ) {
			return new WP_Error(
				'buddynext_user_not_found',
				__( 'Member not found.', 'buddynext' ),
				array( 'status' => 404 )
			);
		}

		if ( buddynext_service( 'blocks' )->is_blocking_either( $current_id, $target_id ) ) {
			return new WP_Error(
				'buddynext_blocked',
				__( 'You cannot follow this member.', 'buddynext' ),
				array( 'status' => 403 )
			);
		}

		$follows = buddynext_service( 'follows' );
		$result  = $follows->follow( $current_id, $target_id );

		if ( is_wp_error( $result ) ) {
			return $this->preserve_status( $result, 400 );
		}

		// Surface the resolved state so the UI can distinguish a normal
		// follow from a follow-request that's waiting on approval.
		$is_pending = $follows->has_pending_request( $current_id, $target_id );

		return new WP_REST_Response(
			array(
				'following' => ! $is_pending,
				'pending'   => $is_pending,
			),
			200
		);
	}

	/**
	 * Unfollow a user.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function unfollow( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$target_id  = (int) $request->get_param( 'id' );
		$current_id = get_current_user_id();

		if ( ! get_userdata( $target_id ) ) {
			return new WP_Error(
				'buddynext_user_not_found',
				__( 'Member not found.', 'buddynext' ),
				array( 'status' => 404 )
			);
		}

		buddynext_service( 'follows' )->unfollow( $current_id, $target_id );

		return new WP_REST_Response( array( 'following' => false ), 200 );
	}

	/**
	 * Return the list of followers for a user.
	 *
	 * Bidirectional block list is applied: any user that has blocked the viewer
	 * (or that the viewer has blocked) is omitted so block boundaries hold even
	 * on this public endpoint.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response
	 */
	public function get_followers( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$user_id   = (int) $request->get_param( 'id' );
		$viewer_id = get_current_user_id();

		if ( ! $this->connections_visible( $user_id, $viewer_id ) ) {
			return $this->connections_hidden_error();
		}

		$per_page = max( 1, min( 50, (int) $request->get_param( 'per_page' ) ) );
		$cursor   = (string) $request->get_param( 'cursor' );

		$service = buddynext_service( 'follows' );
		$result  = $this->filled_keyset_page(
			static fn( ?string $c, int $pp ): array => $service->paged_followers_keyset( $user_id, $c, $pp ),
			( '' !== $cursor ? $cursor : null ),
			$per_page,
			$viewer_id
		);

		$ids  = $result['ids'];
		$body = array(
			'total'       => $service->follower_count( $user_id ),
			'per_page'    => $per_page,
			'next_cursor' => $result['next_cursor'],
		);
		// expand=members hydrates the page into enriched member cards in one batch
		// (no N+1); otherwise the endpoint keeps its ids-only default.
		$expanded = $this->maybe_expand_members( $request, $ids, $viewer_id );
		if ( null !== $expanded ) {
			$body['items'] = $expanded;
		} else {
			$body['ids'] = $ids;
		}

		$response = new WP_REST_Response( $body, 200 );
		$this->flag_deprecated_page_param( $request, $response );
		return $response;
	}

	/**
	 * A member's accepted connections, keyset-paged like followers and following.
	 *
	 * Same visibility gate (connections_visible()) and block filtering as the
	 * other network lists, and the same ConnectionService page the web tab reads.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_connections( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$user_id   = (int) $request->get_param( 'id' );
		$viewer_id = get_current_user_id();

		if ( ! get_userdata( $user_id ) || ! $this->connections_visible( $user_id, $viewer_id ) ) {
			return $this->connections_hidden_error();
		}

		$per_page = max( 1, min( 50, (int) $request->get_param( 'per_page' ) ) );
		$cursor   = (string) $request->get_param( 'cursor' );

		$service = buddynext_service( 'connections' );
		$result  = $this->filled_keyset_page(
			static fn( ?string $c, int $pp ): array => $service->connections_keyset( $user_id, $c, $pp ),
			( '' !== $cursor ? $cursor : null ),
			$per_page,
			$viewer_id
		);

		$body     = array(
			'total'       => $service->connection_count( $user_id ),
			'per_page'    => $per_page,
			'next_cursor' => $result['next_cursor'],
		);
		$expanded = $this->maybe_expand_members( $request, $result['ids'], $viewer_id );
		if ( null !== $expanded ) {
			$body['items'] = $expanded;
		} else {
			$body['ids'] = $result['ids'];
		}

		return new WP_REST_Response( $body, 200 );
	}

	/**
	 * Return the list of users that a given user follows.
	 *
	 * Same block-list filter as get_followers().
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response
	 */
	public function get_following( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$user_id   = (int) $request->get_param( 'id' );
		$viewer_id = get_current_user_id();

		if ( ! $this->connections_visible( $user_id, $viewer_id ) ) {
			return $this->connections_hidden_error();
		}

		$per_page = max( 1, min( 50, (int) $request->get_param( 'per_page' ) ) );
		$cursor   = (string) $request->get_param( 'cursor' );

		$service = buddynext_service( 'follows' );
		$result  = $this->filled_keyset_page(
			static fn( ?string $c, int $pp ): array => $service->paged_following_keyset( $user_id, $c, $pp ),
			( '' !== $cursor ? $cursor : null ),
			$per_page,
			$viewer_id
		);

		$ids      = $result['ids'];
		$body     = array(
			'total'       => $service->following_count( $user_id ),
			'per_page'    => $per_page,
			'next_cursor' => $result['next_cursor'],
		);
		$expanded = $this->maybe_expand_members( $request, $ids, $viewer_id );
		if ( null !== $expanded ) {
			$body['items'] = $expanded;
		} else {
			$body['ids'] = $ids;
		}

		$response = new WP_REST_Response( $body, 200 );
		$this->flag_deprecated_page_param( $request, $response );
		return $response;
	}

	/**
	 * Whether $viewer_id may see $owner_id's follower / following lists.
	 *
	 * These routes were public (permission_callback __return_true), so a private
	 * account that 404s its profile still leaked its whole connection graph. The
	 * lists now default to the same visibility as the profile (public / followers /
	 * connections / private + block), and a site can narrow it further with a
	 * dedicated "who can see my connections" preference via the filter.
	 *
	 * @param int $owner_id  Whose connections are requested.
	 * @param int $viewer_id Who is asking.
	 * @return bool
	 */
	private function connections_visible( int $owner_id, int $viewer_id ): bool {
		$privacy = buddynext_service( 'privacy' );
		$default = ! ( $privacy instanceof \BuddyNext\SocialGraph\PrivacyService )
			|| $privacy->can_view_profile( $viewer_id, $owner_id );

		/**
		 * Filter whether a viewer may see a user's followers / following lists.
		 *
		 * @param bool $can       Default: the viewer can view the profile.
		 * @param int  $owner_id  Whose connections.
		 * @param int  $viewer_id Who is asking.
		 */
		return (bool) apply_filters( 'buddynext_can_view_connections', $default, $owner_id, $viewer_id );
	}

	/**
	 * The response used when a connection list is hidden — the same 404 as a missing
	 * user, so a private account's existence isn't leaked either.
	 *
	 * @return WP_Error
	 */
	private function connections_hidden_error(): WP_Error {
		return new WP_Error(
			'user_not_found',
			__( 'Member not found.', 'buddynext' ),
			array( 'status' => 404 )
		);
	}

	/**
	 * A keyset page whose hidden-member filtering can never strand the walk.
	 *
	 * Filtering (filter_hidden()) runs AFTER the keyset page is cut, so a page
	 * whose every id is block-hidden used to come back as ids:[] with a NON-null
	 * next_cursor. A client that stops on an empty page then truncated the whole list
	 * at the first fully-blocked page. This advances through fully-blocked pages until
	 * at least one id survives (or the walk is exhausted), so an empty result ALWAYS
	 * carries a null cursor. Keyset semantics are intact: next_cursor is always a real
	 * sub-page boundary, and a partial page (some survivors) is returned as-is.
	 *
	 * The `total` stays the true relationship count on purpose. A block-adjusted total
	 * would leak, to the viewer, that someone in the list is in a block relationship
	 * with them, and would disagree with the count pill every other surface shows.
	 *
	 * @param callable    $page_fn   fn(?string $cursor, int $per_page): array{ids:int[], next_cursor:?string}.
	 * @param string|null $cursor    Incoming cursor (null for the first page).
	 * @param int         $per_page  Page size.
	 * @param int         $viewer_id Current viewer, for block filtering.
	 * @return array{ids:int[], next_cursor:string|null}
	 */
	private function filled_keyset_page( callable $page_fn, ?string $cursor, int $per_page, int $viewer_id ): array {
		$page = $page_fn( $cursor, $per_page );
		$ids  = $this->filter_hidden( (array) ( $page['ids'] ?? array() ), $viewer_id );
		$next = $page['next_cursor'] ?? null;

		// Loop only while the page is entirely hidden AND more pages remain. Bounded
		// by how many hidden members the list holds, which is human-scale; a long run
		// of them is walked in one request rather than truncating the list.
		while ( empty( $ids ) && null !== $next ) {
			$page = $page_fn( $next, $per_page );
			$ids  = $this->filter_hidden( (array) ( $page['ids'] ?? array() ), $viewer_id );
			$next = $page['next_cursor'] ?? null;
		}

		return array(
			'ids'         => $ids,
			'next_cursor' => $next,
		);
	}

	/**
	 * Drop any member hidden from the viewer (PrivacyService read rule: a block
	 * either way, a hide-posts suspension or a shadow ban; nothing for staff), in
	 * one batch for the page. A guest gets the moderation half.
	 *
	 * @param array<int, int> $ids       List of user IDs from the follow service.
	 * @param int             $viewer_id Current user (0 if logged out).
	 * @return array<int, int>
	 */
	private function filter_hidden( array $ids, int $viewer_id ): array {
		$ids = array_map( 'intval', $ids );
		if ( empty( $ids ) ) {
			return $ids;
		}

		return array_values( array_diff( $ids, buddynext_service( 'privacy' )->hidden_member_ids( $viewer_id, $ids ) ) );
	}

	/**
	 * GET /me/follow-requests — list pending follow requests for the
	 * current (private-account) user. Bounded + paginated.
	 *
	 * Response shape: { ids: int[], total: int, page: int, total_pages: int }
	 *
	 * @param WP_REST_Request $request REST request (reads the `page` param).
	 * @return WP_REST_Response
	 */
	public function list_follow_requests( WP_REST_Request $request ): WP_REST_Response {
		$owner_id = get_current_user_id();
		$follows  = buddynext_service( 'follows' );
		$per_page = 200;
		$page     = max( 1, (int) $request->get_param( 'page' ) );

		// Bounded + paginated — the inbox never returns thousands of IDs in one array
		// (follow-request bot-flood safety). The true count comes from the dedicated
		// counter so the UI can still show "N pending".
		$ids   = $follows->pending_followers( $owner_id, $per_page, ( $page - 1 ) * $per_page );
		$total = $follows->pending_followers_count( $owner_id );

		$body = array(
			'total'       => $total,
			'page'        => $page,
			'total_pages' => (int) ceil( $total / $per_page ),
		);
		// expand=members hydrates the request inbox into enriched member cards in one
		// batch (no N+1), the same shared path the followers/connections lists use.
		$expanded = $this->maybe_expand_members( $request, $ids, $owner_id );
		if ( null !== $expanded ) {
			$body['items'] = $expanded;
		} else {
			$body['ids'] = $ids;
		}

		$response = new WP_REST_Response( $body, 200 );
		// Not flagged deprecated: this route has no cursor yet, so `page` is its only paging.

		return $response;
	}

	/**
	 * POST /me/follow-requests/{follower_id}/approve — approve a pending
	 * follow request that landed on the current user's private account.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function approve_follow_request( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$owner_id    = get_current_user_id();
		$follower_id = (int) $request->get_param( 'follower_id' );

		$ok = buddynext_service( 'follows' )->approve_follow_request( $owner_id, $follower_id );

		if ( ! $ok ) {
			return new WP_Error(
				'no_pending_request',
				__( 'No pending follow request from that member.', 'buddynext' ),
				array( 'status' => 404 )
			);
		}

		return new WP_REST_Response( array( 'approved' => true ), 200 );
	}

	/**
	 * POST /me/follow-requests/{follower_id}/reject — reject a pending
	 * follow request. The pending row is deleted outright so the
	 * requester just sees the request disappear; no rejected-history
	 * is kept.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function reject_follow_request( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$owner_id    = get_current_user_id();
		$follower_id = (int) $request->get_param( 'follower_id' );

		$ok = buddynext_service( 'follows' )->reject_follow_request( $owner_id, $follower_id );

		if ( ! $ok ) {
			return new WP_Error(
				'no_pending_request',
				__( 'No pending follow request from that member.', 'buddynext' ),
				array( 'status' => 404 )
			);
		}

		return new WP_REST_Response( array( 'rejected' => true ), 200 );
	}

	/**
	 * Return follow suggestions for the current user.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response
	 */
	public function get_suggestions( WP_REST_Request $request ): WP_REST_Response {
		$current_id = get_current_user_id();
		// FollowService::suggestions() already excludes blocked users (either
		// direction), moderation-hidden users, self, and already-followed, so the
		// discovery surface is filtered at the source for every caller.
		$pool = (array) buddynext_service( 'follows' )->suggestions( $current_id );
		// Rotate the app's who-to-follow the same way the web widget does: sample a
		// varied display set from the top of the ranked pool each load, rather than
		// returning the identical top-N every time. Bounded so the discovery surface
		// stays a suggestion list, not the whole pool.
		$suggestions = buddynext_sample_ranked( $pool, 24 );

		// Fewer than 3 left after the member's skips: the app shows "you have seen everyone for now".
		$response = array(
			'ids'       => $suggestions,
			'exhausted' => count( $pool ) < \BuddyNext\SocialGraph\FollowService::EXHAUSTED_BELOW,
		);

		// Additive: the ids-only shape stays the default so existing callers are
		// untouched, and `members` is hydrated in ONE batched call rather than one
		// request per suggestion.
		$expanded = $this->maybe_expand_members( $request, $suggestions, $current_id );
		if ( null !== $expanded ) {
			$response['members'] = $expanded;
		}

		return new WP_REST_Response( $response, 200 );
	}

	/**
	 * POST /follow-suggestions/{user_id}/dismiss - skip a suggestion ("Not now"). Silent.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function dismiss_suggestion( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$result = buddynext_service( 'follows' )->dismiss_suggestion( get_current_user_id(), (int) $request['user_id'] );
		return is_wp_error( $result ) ? $result : new WP_REST_Response( array( 'dismissed' => true ), 200 );
	}

	/**
	 * DELETE /follow-suggestions/dismissed - bring every skipped suggestion back.
	 *
	 * @return WP_REST_Response
	 */
	public function reset_dismissed_suggestions(): WP_REST_Response {
		buddynext_service( 'follows' )->reset_dismissed( get_current_user_id() );
		return new WP_REST_Response( array( 'reset' => true ), 200 );
	}
}
