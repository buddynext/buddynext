<?php // phpcs:disable WordPress.Files.FileName.NotHyphenatedLowercase,WordPress.Files.FileName.InvalidClassFileName -- PSR-4 naming used throughout this plugin.
/**
 * REST controller for connection (mutual friendship) requests.
 *
 * Routes (all under buddynext/v1):
 *   POST   /users/{id}/connect         — send connection request
 *   DELETE /users/{id}/connect         — withdraw request or disconnect
 *   POST   /users/{id}/connect/accept  — accept incoming request from {id}
 *   POST   /users/{id}/connect/decline — decline incoming request from {id}
 *   GET    /me/connections             — list accepted connections
 *   GET    /me/connection-requests     — list pending received requests (filter=sent: the ones you sent)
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
 * Handles connection request lifecycle and connection-graph reads.
 */
class ConnectionController extends BaseRestController {

	/**
	 * Register the controller's routes.
	 */
	public function register_routes(): void {
		register_rest_route(
			'buddynext/v1',
			'/users/(?P<id>[\d]+)/connect',
			array(
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'send_request' ),
					'permission_callback' => array( $this, 'require_connect' ),
					'args'                => array(
						'note' => array(
							'type'              => 'string',
							'required'          => false,
							'sanitize_callback' => 'sanitize_textarea_field',
							'description'       => __( 'Optional message included with the connection request (capped at 280 characters).', 'buddynext' ),
						),
					),
				),
				array(
					'methods'             => 'DELETE',
					'callback'            => array( $this, 'withdraw_request' ),
					'permission_callback' => array( $this, 'require_auth' ),
				),
			)
		);

		register_rest_route(
			'buddynext/v1',
			'/users/(?P<id>[\d]+)/connect/accept',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'accept_request' ),
				'permission_callback' => array( $this, 'require_auth' ),
			)
		);

		register_rest_route(
			'buddynext/v1',
			'/users/(?P<id>[\d]+)/connect/decline',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'decline_request' ),
				'permission_callback' => array( $this, 'require_auth' ),
			)
		);

		register_rest_route(
			'buddynext/v1',
			'/me/connections',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'get_connections' ),
				'permission_callback' => array( $this, 'require_auth' ),
				'args'                => array(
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
				),
			)
		);

		register_rest_route(
			'buddynext/v1',
			'/me/connection-requests',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'get_connection_requests' ),
				'permission_callback' => array( $this, 'require_auth' ),
				'args'                => array(
					'per_page' => array(
						'type'              => 'integer',
						'default'           => 20,
						'sanitize_callback' => 'absint',
					),
					'page'     => array(
						'type'              => 'integer',
						'default'           => 1,
						'sanitize_callback' => 'absint',
					),
					'filter'   => array(
						'type'        => 'string',
						'enum'        => array( 'received', 'sent' ),
						'default'     => 'received',
						'description' => 'received (default): requests waiting for you. sent: requests you sent that are still pending, with total and sent_at.',
					),
				),
			)
		);

		register_rest_route(
			'buddynext/v1',
			'/users/(?P<id>[\d]+)/connection/status',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'connection_status' ),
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
			'/users/(?P<id>[\d]+)/mutual-connections',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'mutual_connections' ),
				'permission_callback' => array( $this, 'require_auth' ),
				'args'                => array(
					'id'       => array(
						'required' => true,
						'type'     => 'integer',
						'minimum'  => 1,
					),
					// These were declared on /connection/status, which does not read
					// them, while THIS route read them and declared nothing. So the
					// dispatcher never filled the default: $request['per_page'] arrived
					// null, (int) null is 0, and a per_page of 0 slices the list to
					// empty. mutual_connections() carries a defensive fallback for that
					// and blames "a direct WP_REST_Request (tests, internal calls)" --
					// but the real cause was the declaration being on the wrong route,
					// so the default never fired for anyone. The fallback stays; it is
					// still correct for genuine internal callers.
					'per_page' => array(
						'type'        => 'integer',
						'default'     => 20,
						'minimum'     => 1,
						'maximum'     => 100,
						'description' => 'Mutual connections per page.',
					),
					'page'     => array(
						'type'        => 'integer',
						'default'     => 1,
						'minimum'     => 1,
						'description' => '1-based page number.',
					),
				),
			)
		);
	}

	/**
	 * GET /users/{id}/connection/status — the current user's connection status with a peer.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response
	 */
	public function connection_status( WP_REST_Request $request ): WP_REST_Response {
		$connections = buddynext_service( 'connections' );
		$viewer_id   = get_current_user_id();
		$peer_id     = (int) $request['id'];

		/*
		 * `status` stays symmetric and unchanged — existing clients compare it
		 * against 'pending' and must keep working. The direction they actually
		 * need arrives alongside it in `connection`, the same block the member
		 * directory and the profile payload return, so a client can tell a
		 * request it SENT from one it RECEIVED without a second round trip.
		 */
		return new WP_REST_Response(
			array(
				'status'     => $connections->status( $viewer_id, $peer_id ),
				'connection' => $connections->connection_block( $viewer_id, $peer_id ),
			),
			200
		);
	}

	/**
	 * GET /users/{id}/mutual-connections — ids connected to both the viewer and the peer.
	 *
	 * Paginated. This returned EVERY mutual ID in one response with no limit and no page
	 * param, so two hub accounts could ask the server to build, and the client to parse, a
	 * five-figure array of integers. The total is a COUNT(*), not count() over the page.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response
	 */
	public function mutual_connections( WP_REST_Request $request ): WP_REST_Response {
		$connections = buddynext_service( 'connections' );

		$viewer_id = get_current_user_id();
		$peer_id   = (int) $request['id'];
		// Defaults from the route schema are normally filled in by the dispatcher, but a
		// direct WP_REST_Request (tests, internal calls) can arrive without them — and a
		// per_page of 0 would slice the list down to nothing and silently return an empty
		// array to a caller that asked for the default page.
		$per_page = (int) $request['per_page'];
		$per_page = $per_page > 0 ? min( $per_page, 100 ) : 20;
		$page     = max( 1, (int) $request['page'] );

		$total = $connections->mutual_count( $viewer_id, $peer_id );

		// mutual_connections() has no offset, so slice the capped list. The cap is the
		// site's mutual ceiling, which bounds what is loaded regardless of the page asked
		// for — a deep page beyond it is empty rather than expensive.
		$ids    = $connections->mutual_connections( $viewer_id, $peer_id );
		$offset = ( $page - 1 ) * $per_page;
		$slice  = array_slice( array_map( 'intval', $ids ), $offset, $per_page );

		$body = array( 'total' => $total );
		// expand=members hydrates the page into enriched member cards in one batch.
		$expanded = $this->maybe_expand_members( $request, $slice, $viewer_id );
		if ( null !== $expanded ) {
			$body['items'] = $expanded;
		} else {
			$body['ids'] = $slice;
		}

		$response = new WP_REST_Response( $body, 200 );

		$response->header( 'X-WP-Total', (string) $total );
		$response->header( 'X-WP-TotalPages', (string) ( $per_page > 0 ? (int) ceil( $total / $per_page ) : 0 ) );

		return $response;
	}

	/**
	 * Permission callback for a connection request: a signed-in member whose role may connect.
	 *
	 * @return true|WP_Error
	 */
	public function require_connect(): bool|WP_Error {
		return $this->require_auth_cap( 'buddynext-connections/connect' );
	}

	/**
	 * Send a connection request to another user.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function send_request( WP_REST_Request $request ): WP_REST_Response|WP_Error {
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
				__( 'You cannot connect with this member.', 'buddynext' ),
				array( 'status' => 403 )
			);
		}

		// Optional note (LinkedIn-style "I'd like to connect because…").
		// Service layer hard-caps the length + strips tags.
		$note = (string) $request->get_param( 'note' );

		$result = buddynext_service( 'connections' )->send_request( $current_id, $target_id, $note );

		if ( is_wp_error( $result ) ) {
			return $this->preserve_status( $result, 400 );
		}

		return new WP_REST_Response( array( 'status' => 'pending' ), 200 );
	}

	/**
	 * Accept an incoming connection request.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function accept_request( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$requester_id = (int) $request->get_param( 'id' );
		$current_id   = get_current_user_id();
		$result       = buddynext_service( 'connections' )->accept_request( $current_id, $requester_id );

		if ( is_wp_error( $result ) ) {
			$result->add_data( array( 'status' => 404 ) );
			return $result;
		}

		return new WP_REST_Response( array( 'status' => 'accepted' ), 200 );
	}

	/**
	 * Decline an incoming connection request.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function decline_request( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$requester_id = (int) $request->get_param( 'id' );
		$current_id   = get_current_user_id();
		$result       = buddynext_service( 'connections' )->decline_request( $current_id, $requester_id );

		if ( is_wp_error( $result ) ) {
			$result->add_data( array( 'status' => 404 ) );
			return $result;
		}

		return new WP_REST_Response( array( 'status' => 'declined' ), 200 );
	}

	/**
	 * Withdraw a pending request or remove an accepted connection.
	 *
	 * Tries to withdraw a pending outgoing request first. If the connection is
	 * already accepted (mutual friends), removes the accepted connection.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function withdraw_request( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$target_id  = (int) $request->get_param( 'id' );
		$current_id = get_current_user_id();
		$service    = buddynext_service( 'connections' );

		$result = $service->withdraw_request( $current_id, $target_id );

		if ( is_wp_error( $result ) && 'not_found' === $result->get_error_code() ) {
			// Pending request not found — try removing an accepted connection.
			$result = $service->remove_connection( $current_id, $target_id );
		}

		if ( is_wp_error( $result ) ) {
			// Nothing left to remove: the other side withdrew or disconnected first.
			return $this->preserve_status( $result, 'not_connected' === $result->get_error_code() ? 404 : 400 );
		}

		return new WP_REST_Response( array( 'success' => true ), 200 );
	}

	/**
	 * Return the accepted connections list for the current user.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response
	 */
	public function get_connections( WP_REST_Request $request ): WP_REST_Response {
		$current_id = get_current_user_id();
		$per_page   = max( 1, min( 50, (int) $request->get_param( 'per_page' ) ) );
		$cursor     = (string) $request->get_param( 'cursor' );

		$service = buddynext_service( 'connections' );
		$result  = $service->connections_keyset( $current_id, ( '' !== $cursor ? $cursor : null ), $per_page );

		$body = array(
			'total'       => $service->connection_count( $current_id ),
			'per_page'    => $per_page,
			'next_cursor' => $result['next_cursor'],
		);
		// expand=members hydrates the page into enriched member cards in one batch.
		$expanded = $this->maybe_expand_members( $request, $result['ids'], $current_id );
		if ( null !== $expanded ) {
			$body['items'] = $expanded;
		} else {
			$body['ids'] = $result['ids'];
		}

		$response = new WP_REST_Response( $body, 200 );
		// This route is per_page + cursor; an old client still sending `page` gets a
		// loud deprecation signal instead of silently looping on page one.
		$this->flag_deprecated_page_param( $request, $response );
		return $response;
	}

	/**
	 * Return the pending received requests for the current user.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response
	 */
	public function get_connection_requests( WP_REST_Request $request ): WP_REST_Response {
		$current_id = get_current_user_id();
		$per_page   = max( 1, min( 50, (int) $request->get_param( 'per_page' ) ) );
		$page       = max( 1, (int) $request->get_param( 'page' ) );

		if ( 'sent' === $request->get_param( 'filter' ) ) {
			return $this->sent_requests_response( $request, $current_id, $per_page, $page );
		}

		// One row more than the page, so "is there another page" is known without a
		// count query. A full last page used to say has_more and cost the app an
		// empty extra call.
		$pending  = buddynext_service( 'connections' )->pending_received( $current_id, $per_page + 1, ( $page - 1 ) * $per_page );
		$has_more = count( $pending ) > $per_page;
		$pending  = array_slice( $pending, 0, $per_page );

		$body = array(
			'page'     => $page,
			'per_page' => $per_page,
			'has_more' => $has_more,
			// The note the requester attached, keyed by requester id. Shipped
			// alongside both response shapes (ids and expanded items) because it
			// belongs to the REQUEST, not to the member — a client reviewing this
			// inbox needs it to decide, and nothing else surfaced it before
			// (Basecamp 10244757451). Requests without a note are absent.
			'notes'    => buddynext_service( 'connections' )->pending_notes_for( $current_id, $pending ),
		);
		// expand=members hydrates the request inbox into enriched member cards in one
		// batch (no N+1), the same shared path the followers/connections lists use.
		$expanded = $this->maybe_expand_members( $request, $pending, $current_id );
		if ( null !== $expanded ) {
			$body['items'] = $expanded;
		} else {
			$body['ids'] = $pending;
		}

		// This inbox pages by `page`, which is what the route declares. It used to
		// stamp `page` as deprecated in favour of a cursor this route does not
		// return, sending a client to an argument that does not exist.
		return new WP_REST_Response( $body, 200 );
	}

	/**
	 * GET /me/connection-requests?filter=sent: the viewer's pending outgoing requests.
	 *
	 * Same page envelope as the received inbox, plus the COUNT(*) total and when each
	 * request was sent (UTC ISO-8601, keyed by recipient id). Cancel is the existing
	 * DELETE /users/{id}/connect.
	 *
	 * @param WP_REST_Request $request    Incoming request.
	 * @param int             $current_id Viewer.
	 * @param int             $per_page   Page size.
	 * @param int             $page       1-based page.
	 * @return WP_REST_Response
	 */
	private function sent_requests_response( WP_REST_Request $request, int $current_id, int $per_page, int $page ): WP_REST_Response {
		$service  = buddynext_service( 'connections' );
		$rows     = $service->pending_sent_rows( $current_id, $per_page + 1, ( $page - 1 ) * $per_page );
		$has_more = count( $rows ) > $per_page;
		$rows     = array_slice( $rows, 0, $per_page, true );
		$ids      = array_keys( $rows );

		$sent_at = array();
		foreach ( $rows as $recipient_id => $created_at ) {
			$sent_at[ $recipient_id ] = \BuddyNext\Core\Dates::iso8601( $created_at );
		}

		$total = $service->pending_sent_count( $current_id );
		$body  = array(
			'filter'   => 'sent',
			'page'     => $page,
			'per_page' => $per_page,
			'has_more' => $has_more,
			'total'    => $total,
			'sent_at'  => (object) $sent_at,
		);

		$expanded = $this->maybe_expand_members( $request, $ids, $current_id );
		if ( null !== $expanded ) {
			$body['items'] = $expanded;
		} else {
			$body['ids'] = $ids;
		}

		$response = new WP_REST_Response( $body, 200 );
		$response->header( 'X-WP-Total', (string) $total );
		$response->header( 'X-WP-TotalPages', (string) (int) ceil( $total / $per_page ) );
		return $response;
	}
}
