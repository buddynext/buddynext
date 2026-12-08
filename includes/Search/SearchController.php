<?php // phpcs:disable WordPress.Files.FileName.NotHyphenatedLowercase,WordPress.Files.FileName.InvalidClassFileName -- PSR-4 naming used throughout this plugin.
/**
 * REST controller for unified search and member directory.
 *
 * Routes (all under buddynext/v1):
 *   GET /search          — full-text search across posts, users, spaces (public)
 *   GET /search/members  — cursor-paginated member directory search (public)
 *
 * The canonical member directory lives at GET /members, owned by
 * Profile\MemberDirectoryController. This controller's listing is exposed at a
 * distinct path (/search/members) so one path = one schema = one handler.
 *
 * @package BuddyNext\Search
 */

declare( strict_types=1 );

namespace BuddyNext\Search;

use BuddyNext\Profile\MemberDirectoryService;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Handles search and member directory reads over REST.
 */
class SearchController extends \BuddyNext\REST\BaseRestController {

	/**
	 * Register the controller's routes.
	 */
	public function register_routes(): void {
		register_rest_route(
			'buddynext/v1',
			'/search',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'search' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'q'                  => array(
						'required'          => true,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'type'               => array(
						'required'          => false,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_key',
						'default'           => '',
					),
					// A user result row carries the display name as `title` and
					// nothing else about the person — no avatar. A client drawing
					// faces in search results therefore paid one profile request
					// per row. `expand=members` returns the same hydrated member
					// objects /members returns, in the same batched call.
					'expand'             => array(
						'required'          => false,
						'type'              => 'string',
						'description'       => 'Comma-separated expansions. `members` hydrates user results into full member objects (avatar, handle, headline, follow/connection state) instead of bare index rows.',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'per_page'           => array(
						'required'          => false,
						'type'              => 'integer',
						'sanitize_callback' => 'absint',
						'default'           => 20,
					),
					'page'               => array(
						'required'          => false,
						'type'              => 'integer',
						'sanitize_callback' => 'absint',
						'default'           => 1,
					),
					// ── Advanced member filters (consumed by buddynext-pro via the
					// buddynext_search_query_args seam). Registered here so app/REST
					// clients can pass them and so the schema documents them; Free
					// forwards them into the filter args below. When Pro is inactive
					// they are simply ignored (no Pro arg-merge, no WHERE clause). ─
					'tier_slug'          => array(
						'description'       => __( 'Pro: filter members to an active subscription tier slug.', 'buddynext' ),
						'required'          => false,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_key',
					),
					// Meaning depends on `type`, because "restrict to this space"
					// resolves differently for people than for content. On a member
					// search Pro answers it by joining bn_space_members; on any
					// other type Free scopes the index rows to that space. Content
					// scoping stays subject to the same visibility gate as an
					// unscoped search, so naming a space the viewer cannot see
					// returns nothing rather than its contents.
					'space_id'           => array(
						'description'       => __( 'Restrict results to one space. On a member search (Pro) this means active members of the space; on any other type it means content posted in it.', 'buddynext' ),
						'required'          => false,
						'type'              => 'integer',
						'sanitize_callback' => 'absint',
					),
					'member_label'       => array(
						'description'       => __( 'Pro: filter members assigned this label slug.', 'buddynext' ),
						'required'          => false,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_key',
					),
					'joined_after'       => array(
						'description'       => __( 'Pro: filter members whose registration date is on or after this ISO date (Y-m-d).', 'buddynext' ),
						'required'          => false,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'active_within_days' => array(
						'description'       => __( 'Pro: filter members active within the last N days (1-365).', 'buddynext' ),
						'required'          => false,
						'type'              => 'integer',
						'sanitize_callback' => 'absint',
					),
					'date'               => array(
						'description'       => __( 'Only results updated within this window.', 'buddynext' ),
						'required'          => false,
						'type'              => 'string',
						'enum'              => array( 'any', 'week', 'month', 'year' ),
						'default'           => 'any',
						'sanitize_callback' => 'sanitize_key',
					),
					'sort'               => array(
						'description'       => __( 'Order results by relevance or by most recent.', 'buddynext' ),
						'required'          => false,
						'type'              => 'string',
						'enum'              => array( 'relevant', 'recent' ),
						'default'           => 'relevant',
						'sanitize_callback' => 'sanitize_key',
					),
				),
			)
		);

		register_rest_route(
			'buddynext/v1',
			'/search/members',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'list_members' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'cursor'            => array(
						'type'              => 'string',
						'required'          => false,
						'sanitize_callback' => 'sanitize_text_field',
					),
					'per_page'          => array(
						'type'              => 'integer',
						'required'          => false,
						'default'           => 20,
						'minimum'           => 1,
						'maximum'           => 50,
						'sanitize_callback' => 'absint',
					),
					'search'            => array(
						'description'       => __( 'Filter members by name or username (partial match).', 'buddynext' ),
						'type'              => 'string',
						'required'          => false,
						'default'           => '',
						'sanitize_callback' => 'sanitize_text_field',
					),
					// Alias of `search`. The sibling search routes (/search, /search/suggest)
					// take `q`, so a caller reusing that convention here would otherwise be
					// silently dropped by WP and return the unfiltered first page (card
					// 10320545977). Accepting both makes every BuddyNext search route filter
					// on `q`, and `search` stays for back-compat.
					'q'                 => array(
						'description'       => __( 'Alias of `search`: filter members by name or username (partial match).', 'buddynext' ),
						'type'              => 'string',
						'required'          => false,
						'default'           => '',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'location'          => array(
						'description'       => __( 'Filter members by location (partial match).', 'buddynext' ),
						'type'              => 'string',
						'required'          => false,
						'default'           => '',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'skills'            => array(
						'description'       => __( 'Filter members by skills (partial match).', 'buddynext' ),
						'type'              => 'string',
						'required'          => false,
						'default'           => '',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'space_id'          => array(
						'description'       => __( 'Return only members of this space ID.', 'buddynext' ),
						'required'          => false,
						'type'              => 'integer',
						'sanitize_callback' => 'absint',
					),
					'connection_status' => array(
						'description'       => __( 'connections = only viewer\'s accepted connections; everyone = all members (default).', 'buddynext' ),
						'required'          => false,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_key',
					),
					'online_only'       => array(
						'description' => __( 'When true, return only members active in the last 5 minutes.', 'buddynext' ),
						'type'        => 'boolean',
						'required'    => false,
						'default'     => false,
					),
					'sort'              => array(
						'description'       => __( 'Sort order: newest, alphabetical, or online (recently active). most_active is an alias of online.', 'buddynext' ),
						'type'              => 'string',
						'required'          => false,
						'default'           => 'newest',
						'enum'              => array( 'newest', 'alphabetical', 'most_active', 'online' ),
						'sanitize_callback' => 'sanitize_key',
					),
				),
			)
		);

		register_rest_route(
			'buddynext/v1',
			'/search/suggest',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'suggest' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'q'         => array(
						'description'       => __( 'Partial query for as-you-type suggestions.', 'buddynext' ),
						'type'              => 'string',
						'required'          => true,
						'sanitize_callback' => 'sanitize_text_field',
					),
					'per_group' => array(
						'description'       => __( 'Max suggestions per type group.', 'buddynext' ),
						'type'              => 'integer',
						'required'          => false,
						'default'           => 5,
						'minimum'           => 1,
						'maximum'           => 10,
						'sanitize_callback' => 'absint',
					),
				),
			)
		);
	}

	/**
	 * GET /search/suggest — grouped as-you-type suggestions (limit per_group per
	 * type). Powers the web typeahead overlay and native-app suggestions; both
	 * previously had no suggestion endpoint at all. Returns an empty groups list
	 * for a blank/too-short query rather than erroring, so the client can just
	 * clear its overlay.
	 *
	 * @param WP_REST_Request $request REST request with q + optional per_group.
	 * @return WP_REST_Response
	 */
	public function suggest( WP_REST_Request $request ): WP_REST_Response {
		$query = trim( (string) ( $request->get_param( 'q' ) ?? '' ) );

		if ( '' === $query ) {
			return new WP_REST_Response( array( 'groups' => array() ), 200 );
		}

		$per_group = (int) ( $request->get_param( 'per_group' ) ?? 5 );
		$viewer_id = get_current_user_id();
		$groups    = buddynext_service( 'search' )->grouped_search( $query, $viewer_id, $per_group );

		return new WP_REST_Response(
			array(
				'query'  => $query,
				'groups' => $groups,
			),
			200
		);
	}

	/**
	 * Perform a unified search.
	 *
	 * When no `type` is provided, returns grouped results keyed by content type
	 * (up to 5 results per type). When `type` is provided, returns a flat
	 * paginated result list for that specific type.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function search( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$query = trim( (string) ( $request->get_param( 'q' ) ?? '' ) );

		if ( '' === $query ) {
			return new WP_Error(
				'missing_query',
				__( 'The q parameter is required.', 'buddynext' ),
				array( 'status' => 400 )
			);
		}

		$type      = (string) ( $request->get_param( 'type' ) ?? '' );
		$viewer_id = get_current_user_id();
		// The container service, so Pro's semantic override reaches REST and the app as it does the results page.
		$service = buddynext_service( 'search' );

		// Collect any advanced member-filter params passed by the client and
		// inject them into the buddynext_search_query_args seam for the duration
		// of this request. buddynext-pro reads these keys and emits the matching
		// WHERE clauses; when Pro is inactive nothing consumes them. Registering
		// a request-scoped closure (rather than relying on $_GET) keeps a single,
		// deterministic source of truth for both grouped and typed searches.
		$advanced = self::collect_advanced_args( $request );

		// In-space CONTENT search. The public arg stays `space_id` — one param
		// meaning "restrict to this space" — but it is forwarded under a second,
		// Free-owned key on anything that is not a member search.
		//
		// It cannot ride on `space_id` itself: that is one of Pro's five
		// entitlement-gated advanced keys, and Pro STRIPS it from these args for
		// any viewer without search.saved_advanced (every anonymous visitor
		// included). A Free feature scoped to it would work on a Free-only site
		// and quietly stop scoping once monetization was enabled, showing the
		// whole community's posts under a space's search box.
		//
		// Member searches keep the Pro meaning untouched: there, "restrict to
		// this space" means members of it, which is Pro's join to answer.
		$scope_space = absint( $request->get_param( 'space_id' ) ?? 0 );
		if ( $scope_space > 0 && ! in_array( $type, array( '', 'user', 'member', 'users', 'members' ), true ) ) {
			$advanced['scope_space_id'] = $scope_space;
		}

		$injector = null;
		if ( ! empty( $advanced ) ) {
			$injector = static function ( array $args ) use ( $advanced ): array {
				return array_merge( $args, $advanced );
			};
			add_filter( 'buddynext_search_query_args', $injector, 5 );
		}

		if ( '' === $type ) {
			$grouped = $service->grouped_search( $query, $viewer_id );
			if ( null !== $injector ) {
				remove_filter( 'buddynext_search_query_args', $injector, 5 );
			}
			return new WP_REST_Response(
				array(
					'grouped' => true,
					'results' => $grouped,
				),
				200
			);
		}

		$per_page = min( (int) ( $request->get_param( 'per_page' ) ?? 20 ), 50 );
		$page     = max( 1, (int) ( $request->get_param( 'page' ) ?? 1 ) );
		// SCALE-CONTRACT §1: hard 1000-row ceiling across pagination. Reject
		// deep pages at the edge so the OFFSET scan is bounded server-side.
		$page    = min( $page, (int) ceil( 1000 / max( 1, $per_page ) ) );
		$results = $service->search( $query, $type, $per_page, $page, $viewer_id );

		if ( null !== $injector ) {
			remove_filter( 'buddynext_search_query_args', $injector, 5 );
		}

		// Every item carries the link the web results page uses, so the app can open
		// a discussion, an event or any bridged result without knowing how each
		// plugin builds its addresses. Additive: no existing field changes.
		if ( isset( $results['items'] ) && is_array( $results['items'] ) ) {
			$service->prime_item_urls( $results['items'], (string) $type );
			foreach ( $results['items'] as $index => $row ) {
				if ( is_array( $row ) && ! isset( $row['url'] ) ) {
					$results['items'][ $index ]['url'] = $service->resolve_item_url( (string) ( $row['object_type'] ?? $type ), (int) ( $row['object_id'] ?? 0 ) );
				}
			}
		}

		/*
		 * Expansion is opt-in and additive: without it the response is the exact
		 * index shape existing consumers already parse. Only member searches can
		 * expand — `members` on a post search would be meaningless, so it is
		 * ignored there rather than silently returning an empty key.
		 */
		if ( in_array( $type, array( 'user', 'member' ), true ) ) {
			$member_ids = array_values(
				array_filter(
					array_map(
						static fn( $row ): int => (int) ( $row['object_id'] ?? 0 ),
						(array) ( $results['items'] ?? array() )
					)
				)
			);

			$expanded = $this->maybe_expand_members( $request, $member_ids, $viewer_id );
			if ( null !== $expanded ) {
				$results['members'] = $expanded;
			}
		}

		return new WP_REST_Response( $results, 200 );
	}

	/**
	 * Extract the advanced member-filter args from a search request.
	 *
	 * Only keys that are present and non-empty are returned. Final validation
	 * (slug format, date format, day clamping) is performed by buddynext-pro's
	 * AdvancedSearchFilters::apply_pro_args() on the seam, so Free does no
	 * Pro-specific business validation here — it only forwards typed values.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return array<string, mixed> Advanced args (possibly empty).
	 */
	private static function collect_advanced_args( WP_REST_Request $request ): array {
		$advanced = array();

		$tier_slug = (string) ( $request->get_param( 'tier_slug' ) ?? '' );
		if ( '' !== $tier_slug ) {
			$advanced['tier_slug'] = $tier_slug;
		}

		$space_id = absint( $request->get_param( 'space_id' ) ?? 0 );
		if ( $space_id > 0 ) {
			$advanced['space_id'] = $space_id;
		}

		$member_label = (string) ( $request->get_param( 'member_label' ) ?? '' );
		if ( '' !== $member_label ) {
			$advanced['member_label'] = $member_label;
		}

		$joined_after = (string) ( $request->get_param( 'joined_after' ) ?? '' );
		if ( '' !== $joined_after ) {
			$advanced['joined_after'] = $joined_after;
		}

		$active_within_days = absint( $request->get_param( 'active_within_days' ) ?? 0 );
		if ( $active_within_days > 0 ) {
			$advanced['active_within_days'] = $active_within_days;
		}

		// Date window and sort order: read by SearchService from the same seam, so
		// the app gets what the web search page's Date and Sort controls do.
		$date = (string) ( $request->get_param( 'date' ) ?? 'any' );
		if ( 'any' !== $date && '' !== $date ) {
			$advanced['date'] = $date;
		}
		if ( 'recent' === (string) ( $request->get_param( 'sort' ) ?? '' ) ) {
			$advanced['sort'] = 'recent';
		}

		return $advanced;
	}

	/**
	 * Return the paginated member directory.
	 *
	 * Accepts optional filter params: search, location, skills, space_id,
	 * connection_status, online_only, sort.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response
	 */
	public function list_members( WP_REST_Request $request ): WP_REST_Response {
		$viewer_id = get_current_user_id();
		$cursor    = $request->get_param( 'cursor' ) ? (string) $request->get_param( 'cursor' ) : null;
		$per_page  = min( (int) ( $request->get_param( 'per_page' ) ?? 20 ), 50 );

		// Prefer `search`; fall back to its `q` alias so a caller using either the
		// route's own name or the /search convention filters correctly.
		$member_query = (string) ( $request->get_param( 'search' ) ?? '' );
		if ( '' === $member_query ) {
			$member_query = (string) ( $request->get_param( 'q' ) ?? '' );
		}

		$filters = array(
			'search'            => sanitize_text_field( $member_query ),
			'location'          => sanitize_text_field( (string) ( $request->get_param( 'location' ) ?? '' ) ),
			'skills'            => sanitize_text_field( (string) ( $request->get_param( 'skills' ) ?? '' ) ),
			'space_id'          => absint( $request->get_param( 'space_id' ) ?? 0 ),
			'connection_status' => sanitize_key( (string) ( $request->get_param( 'connection_status' ) ?? 'everyone' ) ),
			'online_only'       => (bool) $request->get_param( 'online_only' ),
			'sort'              => sanitize_key( (string) ( $request->get_param( 'sort' ) ?? 'newest' ) ),
		);

		$result = ( new MemberDirectoryService() )->list_members(
			$viewer_id,
			$cursor,
			$per_page,
			$filters
		);

		return new WP_REST_Response( $result, 200 );
	}
}
