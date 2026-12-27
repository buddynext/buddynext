<?php // phpcs:disable WordPress.Files.FileName.NotHyphenatedLowercase,WordPress.Files.FileName.InvalidClassFileName -- PSR-4 naming used throughout this plugin.
/**
 * REST controller for spaces.
 *
 * Routes (all under buddynext/v1):
 *   GET    /spaces                              — list spaces (public)
 *   POST   /spaces                              — create a space (auth required)
 *   GET    /spaces/{id}                         — get a space (public)
 *   PUT    /spaces/{id}                         — update a space (owner only)
 *   DELETE /spaces/{id}                         — delete a space (owner only)
 *   GET    /spaces/{id}/members                 — list members (public for open/private)
 *   GET    /spaces/{id}/pending-requests        — list pending join requests (owner/mod only)
 *   POST   /spaces/{id}/join                    — join or request-to-join (auth required)
 *   POST   /spaces/{id}/leave                   — leave a space (auth required)
 *   POST   /spaces/{id}/invite                  — invite a user (owner/mod only)
 *   POST   /spaces/{id}/approve-request         — approve a pending request (owner/mod only)
 *
 * Space bans live on the canonical plural routes in ModerationController
 * (POST/GET /spaces/{id}/bans, DELETE /spaces/{id}/bans/{user_id}); the old
 * singular /ban routes that duplicated them were removed.
 *
 * Join semantics by space type:
 *   Open    → status='active' immediately, returns {joined: true}
 *   Private → status='pending' (request), returns {requested: true}
 *   Secret  → invite-only; 403 unless user has a pending 'invited' status
 *
 * @package BuddyNext\Spaces
 */

declare( strict_types=1 );

namespace BuddyNext\Spaces;

use BuddyNext\REST\BaseRestController;
use BuddyNext\Profile\CoverFocal;
use BuddyNext\Profile\FieldType;
use BuddyNext\Media\MediaRenderer;
use BuddyNext\Spaces\SpaceMemberService;
use BuddyNext\Spaces\AutoJoinBackfill;
use BuddyNext\Spaces\SpaceService;
use BuddyNext\Media\MediaClient;
use BuddyNext\Notifications\NotificationService;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Handles space lifecycle and membership over REST.
 */
class SpaceController extends BaseRestController {

	/**
	 * Email invites one inviter below site level may send per hour across all spaces.
	 */
	private const EMAIL_INVITES_PER_HOUR = 30;

	/**
	 * Members decidable in one bulk join-request call.
	 *
	 * A collapsed notification row represents a handful of people; this is a
	 * ceiling on the write loop, not a target.
	 */
	private const BULK_DECISION_MAX = 100;

	/**
	 * Register the controller's routes.
	 */
	/**
	 * The directory's query contract.
	 *
	 * GET /spaces read TWELVE parameters while declaring none, so openapi.json --
	 * which is generated from the route registry -- advertised the whole spaces
	 * directory as unpaginated and unfilterable. A client reading route truth had no
	 * way to discover per_page, page, orderby, type, category_id or paginate, and
	 * nothing sanitised any of them.
	 *
	 * Two deliberate omissions:
	 *
	 * No `enum` on `type`. Space types are registry-driven and custom types are
	 * registrable over REST, so a fixed list here would reject a type the site
	 * legitimately has.
	 *
	 * No `enum` on `orderby`/`order` either, and no validate_callback anywhere in
	 * this block -- which is the honest choice rather than a lazy one. Core validates
	 * an arg only when it carries an explicit validate_callback
	 * (WP_REST_Request::has_valid_params()), and adding one here would turn today's
	 * silent fallback into a 400 for existing callers. SpaceService already
	 * allow-lists orderby before it reaches ORDER BY and falls back to member_count,
	 * so the value is defended; declaring an enum we do not enforce would just be
	 * documentation that reads as a guarantee. Describe what is accepted; do not
	 * claim to reject.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	private function directory_args(): array {
		return array(
			'per_page'          => array(
				'type'              => 'integer',
				'default'           => 20,
				'description'       => 'Spaces per page.',
				'sanitize_callback' => 'absint',
			),
			'page'              => array(
				'type'              => 'integer',
				'default'           => 1,
				'description'       => '1-based page number.',
				'sanitize_callback' => 'absint',
			),
			'paginate'          => array(
				'type'        => 'string',
				'description' => 'Set to 1/true/yes to wrap rows with total + total_pages, with or without a search.',
			),
			'orderby'           => array(
				'type'              => 'string',
				'description'       => 'member_count | name | created_at, or an alias: popular, active, newest, alphabetical. NOTE: active is an alias for member_count, not recency.',
				'sanitize_callback' => 'sanitize_key',
			),
			'order'             => array(
				'type'              => 'string',
				'description'       => 'ASC or DESC.',
				'sanitize_callback' => 'sanitize_key',
			),
			'type'              => array(
				'type'              => 'string',
				'description'       => 'Space type slug. Registry-driven, so custom types are accepted.',
				'sanitize_callback' => 'sanitize_key',
			),
			'category_id'       => array(
				'type'              => 'integer',
				'description'       => 'Filter by space category.',
				'sanitize_callback' => 'absint',
			),
			'search'            => array(
				'type'              => 'string',
				'description'       => 'Free-text search. Takes precedence over q.',
				'sanitize_callback' => 'sanitize_text_field',
			),
			'q'                 => array(
				'type'              => 'string',
				'description'       => 'Alias for search.',
				'sanitize_callback' => 'sanitize_text_field',
			),
			'mine'              => array(
				'type'        => 'string',
				'description' => '1/true/yes to scope to spaces the viewer belongs to.',
			),
			'membership'        => array(
				'type'              => 'string',
				'description'       => 'manage = owned/moderated, joined = plain membership. Implies the member scope.',
				'sanitize_callback' => 'sanitize_key',
			),
			'include_subspaces' => array(
				'type'        => 'string',
				'description' => '1/true/yes to include sub-spaces in the listing.',
			),
			'roots_only'        => array(
				'type'        => 'string',
				'description' => '1/true/yes to exclude sub-spaces even on the search path (search otherwise always includes them).',
			),
		);
	}

	/**
	 * Register the controller's routes.
	 */
	public function register_routes(): void {
		// One existence gate for every /spaces/{id} route (Free and Pro), ahead of
		// each route's own permission check. remove first: register_routes() can
		// run more than once in a request (tests, rest_api_init re-fires).
		remove_filter( 'rest_request_before_callbacks', array( self::class, 'hide_unseen_space' ), 5 );
		add_filter( 'rest_request_before_callbacks', array( self::class, 'hide_unseen_space' ), 5, 3 );

		register_rest_route(
			'buddynext/v1',
			'/spaces',
			array(
				array(
					'methods'                            => 'GET',
					'callback'                           => array( $this, 'list_spaces' ),
					\BuddyNext\REST\ConditionalGet::FLAG => true,
					'permission_callback'                => '__return_true',
					'args'                               => $this->directory_args(),
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'create_space' ),
					'permission_callback' => array( $this, 'require_space_creation_role' ),
					'args'                => $this->create_space_args(),
				),
			)
		);

		// Suggested spaces for the current viewer (ranked discovery). Auth-required —
		// suggestions are per-viewer. Registered before '/spaces/(?P<id>\d+)' so the
		// literal 'suggestions' segment is unambiguous.
		// The site's featured spaces as members see them (directory strip and
		// sidebar): curated order, visibility-scoped, guests included.
		register_rest_route(
			'buddynext/v1',
			'/spaces/featured',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'featured_for_viewer' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'limit' => array(
						'type'              => 'integer',
						'default'           => 0,
						'sanitize_callback' => 'absint',
					),
				),
			)
		);

		register_rest_route(
			'buddynext/v1',
			'/spaces/suggestions',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'suggested_spaces' ),
				'permission_callback' => array( $this, 'require_auth' ),
				'args'                => array(
					'limit' => array(
						'type'              => 'integer',
						'default'           => 6,
						'sanitize_callback' => 'absint',
					),
				),
			)
		);

		// Space field definitions (the form schema the app + web render from). Public
		// read — values are per-space and gated on GET /spaces/{id}. Registered
		// before the {id} route, but '\d+' means 'fields' can never match it anyway.
		register_rest_route(
			'buddynext/v1',
			'/spaces/fields',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'get_space_field_definitions' ),
				'permission_callback' => '__return_true',
			)
		);

		register_rest_route(
			'buddynext/v1',
			'/spaces/(?P<id>[\d]+)/fields',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'save_space_fields' ),
				'permission_callback' => array( $this, 'require_auth' ),
			)
		);

		// Search-as-you-type source for the "move under parent" picker on the
		// space-settings screen — bounded + permission-scoped in SQL so it stays
		// fast at 20k+ spaces (card 10264295263). Registered before '/spaces/{id}'.
		register_rest_route(
			'buddynext/v1',
			'/spaces/(?P<id>[\d]+)/eligible-parents',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'get_eligible_parents' ),
				'permission_callback' => array( $this, 'require_auth' ),
				'args'                => array(
					'q' => array(
						'type'              => 'string',
						'default'           => '',
						'sanitize_callback' => 'sanitize_text_field',
					),
				),
			)
		);

		// A shared space link carries the slug, not the id: resolve it to the
		// same response as GET /spaces/{id} (and the same invite handling).
		register_rest_route(
			'buddynext/v1',
			// Any path segment: a non-Latin name's slug is percent-encoded
			// (%ed%95%9c...), which [a-z0-9-] could never match.
			'/spaces/slug/(?P<slug>[^/]+)',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'get_space_by_slug' ),
				'permission_callback' => '__return_true',
				'args'                => $this->invite_token_args(),
			)
		);

		register_rest_route(
			'buddynext/v1',
			'/spaces/(?P<id>[\d]+)',
			array(
				array(
					'methods'                            => 'GET',
					'callback'                           => array( $this, 'get_space' ),
					\BuddyNext\REST\ConditionalGet::FLAG => true,
					'permission_callback'                => '__return_true',
					'args'                               => $this->invite_token_args(),
				),
				array(
					'methods'             => 'PUT',
					'callback'            => array( $this, 'update_space' ),
					'permission_callback' => array( $this, 'require_auth' ),
				),
				array(
					'methods'             => 'DELETE',
					'callback'            => array( $this, 'delete_space' ),
					'permission_callback' => array( $this, 'require_auth' ),
				),
			)
		);

		register_rest_route(
			'buddynext/v1',
			'/spaces/(?P<id>[\d]+)/members',
			array(
				'methods'                            => 'GET',
				'callback'                           => array( $this, 'get_space_members' ),
				\BuddyNext\REST\ConditionalGet::FLAG => true,
				'permission_callback'                => '__return_true',
				'args'                               => $this->member_keyset_args(),
			)
		);

		register_rest_route(
			'buddynext/v1',
			'/spaces/(?P<id>[\d]+)/media',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'get_space_media' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'page'     => array(
						'type'              => 'integer',
						'default'           => 1,
						'minimum'           => 1,
						'sanitize_callback' => 'absint',
						'description'       => 'Page of media-bearing posts.',
					),
					'per_page' => array(
						'type'              => 'integer',
						'default'           => 24,
						'minimum'           => 1,
						'maximum'           => 100,
						'sanitize_callback' => 'absint',
						'description'       => 'Media-bearing posts per page. Each post may carry several attachments.',
					),
				),
			)
		);

		// The spaces a member belongs to: the profile "Member of" card. For the
		// community admin's Space ban controls (site moderators only), status=bannable
		// lists every Space they can be banned from and status=banned the bans the
		// viewer may lift.
		register_rest_route(
			'buddynext/v1',
			'/users/(?P<id>[\d]+)/spaces',
			array(
				'methods'                            => 'GET',
				'callback'                           => array( $this, 'get_member_spaces' ),
				\BuddyNext\REST\ConditionalGet::FLAG => true,
				'permission_callback'                => '__return_true',
				'args'                               => array(
					'status'   => array(
						'type'    => 'string',
						'enum'    => array( 'member', 'bannable', 'banned' ),
						'default' => 'member',
					),
					'per_page' => array(
						'type'              => 'integer',
						'default'           => 5,
						'minimum'           => 1,
						'maximum'           => 50,
						'sanitize_callback' => 'absint',
					),
				),
			)
		);

		register_rest_route(
			'buddynext/v1',
			'/spaces/(?P<id>[\d]+)/subspaces',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'get_subspaces' ),
				'permission_callback' => '__return_true',
			)
		);

		register_rest_route(
			'buddynext/v1',
			'/spaces/(?P<id>[\d]+)/pending-requests',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'get_pending_requests' ),
				'permission_callback' => fn( WP_REST_Request $request ) => $this->require_space_team(
					$request,
					'rest_forbidden',
					__( 'Only space owners and moderators can view pending requests.', 'buddynext' )
				),
				'args'                => $this->member_pagination_args(),
			)
		);

		register_rest_route(
			'buddynext/v1',
			'/spaces/(?P<id>[\d]+)/join',
			array(
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'join_space' ),
					'permission_callback' => array( $this, 'require_join_space' ),
				),
				array(
					'methods'             => 'DELETE',
					'callback'            => array( $this, 'leave_space' ),
					'permission_callback' => array( $this, 'require_auth' ),
				),
			)
		);

		register_rest_route(
			'buddynext/v1',
			'/spaces/(?P<id>[\d]+)/leave',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'leave_space' ),
				'permission_callback' => array( $this, 'require_auth' ),
			)
		);

		register_rest_route(
			'buddynext/v1',
			'/spaces/(?P<id>[\d]+)/join/cancel',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'cancel_join_request' ),
				'permission_callback' => array( $this, 'require_auth' ),
			)
		);

		register_rest_route(
			'buddynext/v1',
			'/spaces/(?P<id>[\d]+)/invite',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'invite_member' ),
				'permission_callback' => array( $this, 'require_invite' ),
			)
		);

		// Add the members who signed up before auto-join was switched on (site admins).
		register_rest_route(
			'buddynext/v1',
			'/spaces/(?P<id>[\d]+)/auto-join/apply',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'get_auto_join_apply' ),
					'permission_callback' => array( $this, 'require_admin' ),
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'auto_join_apply' ),
					'permission_callback' => array( $this, 'require_admin' ),
				),
			)
		);

		// Shareable invite link: read the current link, or create/reset it. Both
		// require login at the route and are gated to can_invite() in the handler
		// (owner/mod per the who_can_invite space setting).
		register_rest_route(
			'buddynext/v1',
			'/spaces/(?P<id>[\d]+)/invite-link',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'get_invite_link' ),
					'permission_callback' => array( $this, 'require_auth' ),
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'save_invite_link' ),
					'permission_callback' => array( $this, 'require_auth' ),
					'args'                => array(
						'expires'  => array(
							'type'    => 'string',
							'enum'    => array( '1d', '7d', '30d', 'never' ),
							'default' => '7d',
						),
						'max_uses' => array(
							'type'    => 'integer',
							'enum'    => array( 0, 1, 10, 100 ),
							'default' => 0,
						),
					),
				),
				array(
					'methods'             => 'DELETE',
					'callback'            => array( $this, 'revoke_invite_link' ),
					'permission_callback' => array( $this, 'require_auth' ),
				),
			)
		);

		// Featured spaces (site owner). Owner-only read + write of the curated,
		// ordered list; the same option every member-facing surface resolves from.
		register_rest_route(
			'buddynext/v1',
			'/settings/featured-spaces',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'get_featured_spaces' ),
					'permission_callback' => array( $this, 'require_admin' ),
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'save_featured_spaces' ),
					'permission_callback' => array( $this, 'require_admin' ),
					'args'                => array(
						'ids' => array(
							'type'     => 'array',
							'required' => true,
							'items'    => array( 'type' => 'integer' ),
						),
					),
				),
			)
		);

		// Spec-conformant approve/decline endpoints: POST /spaces/{id}/members/{user_id}/approve|decline.
		register_rest_route(
			'buddynext/v1',
			'/spaces/(?P<id>[\d]+)/members/(?P<user_id>[\d]+)/approve',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'approve_request' ),
				'permission_callback' => fn( WP_REST_Request $request ) => $this->require_space_team(
					$request,
					'forbidden',
					__( 'Only the space owner or a moderator can approve join requests.', 'buddynext' )
				),
			)
		);

		register_rest_route(
			'buddynext/v1',
			'/spaces/(?P<id>[\d]+)/members/(?P<user_id>[\d]+)/decline',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'decline_request' ),
				'permission_callback' => fn( WP_REST_Request $request ) => $this->require_space_team(
					$request,
					'forbidden',
					__( 'Only the space owner or a moderator can decline join requests.', 'buddynext' )
				),
			)
		);

		// Bulk decision on a space's pending join requests. Exists because the
		// notifications screen collapses "8 people asked to join Design Guild"
		// into one row, and that row needs ONE call - looping the per-member
		// endpoint from the browser would just move an N-round-trip fan-out to
		// the client.
		register_rest_route(
			'buddynext/v1',
			'/spaces/(?P<id>[\d]+)/members/decide-bulk',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'decide_requests_bulk' ),
				'permission_callback' => array( $this, 'require_auth' ),
				'args'                => array(
					'user_ids' => array(
						'required' => true,
						'type'     => 'array',
						'items'    => array( 'type' => 'integer' ),
					),
					'decision' => array(
						'required'          => true,
						'type'              => 'string',
						'validate_callback' => static fn ( $v ): bool => in_array( (string) $v, array( 'approve', 'decline' ), true ),
					),
				),
			)
		);

		// Legacy approve-request endpoint (kept for backwards compatibility).
		register_rest_route(
			'buddynext/v1',
			'/spaces/(?P<id>[\d]+)/approve-request',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'approve_request' ),
				'permission_callback' => array( $this, 'require_auth' ),
			)
		);

		register_rest_route(
			'buddynext/v1',
			'/spaces/(?P<id>[\d]+)/members/(?P<user_id>[\d]+)/role',
			array(
				'methods'             => 'PUT',
				'callback'            => array( $this, 'change_member_role' ),
				'permission_callback' => array( $this, 'require_change_member_role' ),
			)
		);

		register_rest_route(
			'buddynext/v1',
			'/spaces/(?P<id>[\d]+)/members/(?P<user_id>[\d]+)',
			array(
				'methods'             => 'DELETE',
				'callback'            => array( $this, 'remove_member' ),
				'permission_callback' => array( $this, 'require_auth' ),
			)
		);

		register_rest_route(
			'buddynext/v1',
			'/spaces/(?P<id>[\d]+)/transfer-ownership',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'transfer_ownership' ),
				'permission_callback' => array( $this, 'require_auth' ),
			)
		);

		// Spec-conformant alias used by space-home action row.
		register_rest_route(
			'buddynext/v1',
			'/spaces/(?P<id>[\d]+)/transfer',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'transfer_ownership' ),
				'permission_callback' => array( $this, 'require_auth' ),
			)
		);

		// Archive (POST) / restore (DELETE) a space. The owner/admin check lives
		// in SpaceService::archive(); auth is required to reach it.
		register_rest_route(
			'buddynext/v1',
			'/spaces/(?P<id>[\d]+)/archive',
			array(
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'archive_space' ),
					'permission_callback' => array( $this, 'require_auth' ),
				),
				array(
					'methods'             => 'DELETE',
					'callback'            => array( $this, 'unarchive_space' ),
					'permission_callback' => array( $this, 'require_auth' ),
				),
			)
		);

		// Per-space notification preference for the current user.
		register_rest_route(
			'buddynext/v1',
			'/spaces/(?P<id>[\d]+)/notification-pref',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'get_notification_pref' ),
					'permission_callback' => array( $this, 'require_auth' ),
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'set_notification_pref' ),
					'permission_callback' => array( $this, 'require_auth' ),
				),
			)
		);

		// PUT alias for permissions (general settings PUT already exists on
		// /spaces/{id}); this provides an explicit permissions-only endpoint.
		register_rest_route(
			'buddynext/v1',
			'/spaces/(?P<id>[\d]+)/permissions',
			array(
				'methods'             => 'PUT',
				'callback'            => array( $this, 'update_permissions' ),
				'permission_callback' => array( $this, 'require_auth' ),
			)
		);

		// Space avatar (icon). Multipart upload routed through ImageStorageService
		// — per-owner WebP variations in uploads/bn-space-avatars/{id}/, never a
		// WP attachment. DELETE removes the folder and clears the column.
		register_rest_route(
			'buddynext/v1',
			'/spaces/(?P<id>[\d]+)/avatar',
			array(
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'upload_space_avatar' ),
					'permission_callback' => array( $this, 'require_auth' ),
				),
				array(
					'methods'             => 'DELETE',
					'callback'            => array( $this, 'delete_space_avatar' ),
					'permission_callback' => array( $this, 'require_auth' ),
				),
			)
		);

		// Space cover. Multipart upload routed through ImageStorageService —
		// per-owner WebP variations in uploads/bn-space-covers/{id}/.
		register_rest_route(
			'buddynext/v1',
			'/spaces/(?P<id>[\d]+)/cover',
			array(
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'upload_space_cover' ),
					'permission_callback' => array( $this, 'require_auth' ),
				),
				array(
					'methods'             => 'DELETE',
					'callback'            => array( $this, 'delete_space_cover' ),
					'permission_callback' => array( $this, 'require_auth' ),
				),
			)
		);

		// Reposition a Space cover that is already set: saves the pan and zoom only, no picture.
		register_rest_route(
			'buddynext/v1',
			'/spaces/(?P<id>[\d]+)/cover/position',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'set_space_cover_position' ),
				'permission_callback' => array( $this, 'require_auth' ),
			)
		);

		// Unlink a media item from a space drive. A space owner/moderator removes a
		// member's contributed item from the space WITHOUT deleting it — MediaVerse
		// moves it back to the member's own personal drive as private. The inverse
		// of the contribute path (commit 4186355f) that lands member media on the
		// space drive. Auth here, moderator gate in the handler.
		register_rest_route(
			'buddynext/v1',
			'/spaces/(?P<id>[\d]+)/media/(?P<media_id>[\d]+)/unlink',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'unlink_space_media' ),
				'permission_callback' => array( $this, 'require_auth' ),
			)
		);

		// Lightweight lookup the media lightbox calls on open to decide whether to
		// offer the moderator "Unlink from space" item: is this media on a space
		// drive, and may the viewer moderate that space? Keeps the unlink control
		// out of the menu everywhere it would only ever fail.
		register_rest_route(
			'buddynext/v1',
			'/media/(?P<media_id>[\d]+)/space-context',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'media_space_context' ),
				'permission_callback' => array( $this, 'require_auth' ),
			)
		);
	}

	/**
	 * Whether the current viewer may unlink a media item from its space.
	 *
	 * Returns the item's space id (when it lives on a space drive) and whether the
	 * viewer may unlink it — its owner or a space moderator, the same gate
	 * unlink_space_media enforces. The lightbox uses it to show the "Remove from
	 * space" control only where the action would actually be allowed.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response
	 */
	public function media_space_context( WP_REST_Request $request ): WP_REST_Response {
		$media_id = (int) $request->get_param( 'media_id' );
		$user_id  = get_current_user_id();
		$repo     = MediaClient::repo();
		$post_id  = MediaRenderer::source_post_id( $media_id );

		$space_id   = 0;
		$can_unlink = false;
		if ( null !== $repo && 'space' === (string) $repo->get( $media_id, 'drive_type' ) ) {
			$drive_id = (int) $repo->get( $media_id, 'drive_id' );
			if ( $drive_id > 0 ) {
				// Owner (reclaiming their own) or moderator — the same pair
				// unlink_space_media enforces.
				$owner_id  = (int) $repo->get( $media_id, 'post_author' );
				$role      = ( new SpaceMemberService() )->get_role( $drive_id, $user_id );
				$is_author = $owner_id > 0 && $owner_id === $user_id;
				if ( $is_author || SpaceRoles::can_moderate( $role, $user_id ) ) {
					$space_id   = $drive_id;
					$can_unlink = true;
				}
			}
		}

		return new WP_REST_Response(
			array(
				'space_id'   => $space_id,
				'can_unlink' => $can_unlink,
				// The BuddyNext post this media was posted in, when there is one.
				//
				// The lightbox opens on a photo that is very often ALSO a feed
				// post, and the two carry different social objects: a reaction
				// left in the lightbox was a MediaVerse media reaction, invisible
				// on the feed card, while the post's own reactions were invisible
				// in the lightbox (Basecamp 10259250229). Telling the client which
				// post it is looking at lets it act on the post, so one photo has
				// one set of reactions wherever a member meets it. Answered here
				// because the lightbox already calls this endpoint on every open -
				// the alternative was a second request per photo.
				'post_id'    => $post_id,
				// Whether the viewer has bookmarked that post, for the same reason
				// and by the same argument as post_id above.
				//
				// The lightbox's Save control used to write a MediaVerse Pro
				// COLLECTION while the identical-looking Save on the feed card
				// wrote a BuddyNext bookmark - two stores behind one icon, so a
				// member who saved a photo in the lightbox found nothing in their
				// saved list (Basecamp 10259604003). Save is now the post's
				// bookmark, and a toggle has to know its own state before the
				// member touches it or the first click reads as a no-op.
				//
				// False for a guest and for media with no post parent (library,
				// DM), where the control does not render at all.
				'bookmarked' => $post_id > 0 && $user_id > 0
					&& buddynext_service( 'bookmarks' )->is_bookmarked( $user_id, $post_id ),
			),
			200
		);
	}

	/**
	 * Return the current user's per-space notification preference.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_notification_pref( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$space_id = (int) $request->get_param( 'id' );
		$user_id  = get_current_user_id();
		$pref     = ( new SpaceMemberService() )->get_notification_pref( $space_id, $user_id );

		return new WP_REST_Response( array( 'pref' => $pref ), 200 );
	}

	/**
	 * Update the current user's per-space notification preference.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function set_notification_pref( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$space_id = (int) $request->get_param( 'id' );
		$user_id  = get_current_user_id();
		$pref     = sanitize_key( (string) ( $request->get_param( 'pref' ) ?? '' ) );

		$result = ( new SpaceMemberService() )->set_notification_pref( $space_id, $user_id, $pref );

		if ( is_wp_error( $result ) ) {
			$status = ( 'invalid_pref' === $result->get_error_code() ) ? 422 : 403;
			$this->merge_error_data( $result, array( 'status' => $status ) );
			return $result;
		}

		return new WP_REST_Response( array( 'pref' => $pref ), 200 );
	}

	/**
	 * Search-as-you-type candidate parent spaces for the move-under-parent picker.
	 *
	 * Gated on manage rights over the space being edited; the candidate list itself
	 * is permission-scoped and bounded inside SpaceService::eligible_parents().
	 *
	 * @param WP_REST_Request $request Incoming request ('q' = search term).
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_eligible_parents( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$space_id = (int) $request->get_param( 'id' );
		$user_id  = get_current_user_id();

		// Match the authority of the ACTION this picker feeds: update()'s parent-move
		// is gated on buddynext-own-space, so gating the eligible-parents list on the
		// broader buddynext-manage-space was a dead affordance — a moderator could open
		// the picker but every move it offered 403'd (card 10264293210 RFT round 4).
		if ( ! buddynext_can( $user_id, 'buddynext-own-space', array( 'space_id' => $space_id ) ) ) {
			return new WP_Error(
				'forbidden',
				__( 'You cannot manage this space.', 'buddynext' ),
				array( 'status' => 403 )
			);
		}

		$items = ( new SpaceService() )->eligible_parents(
			$space_id,
			$user_id,
			(string) $request->get_param( 'q' ),
			SpaceService::ELIGIBLE_PARENTS_PAGE
		);
		self::prime_rest_rows( array_column( $items, 'id' ) );

		return new WP_REST_Response( array( 'items' => array_map( array( self::class, 'rest_row' ), $items ) ), 200 );
	}

	/**
	 * Update space permissions (delegates to update_space with whitelisted fields).
	 *
	 * Permissions stored as wp_options under bn_space_<id>_<key>:
	 *   - require_join_approval
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function update_permissions( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$space_id = (int) $request->get_param( 'id' );
		$user_id  = get_current_user_id();
		$space    = ( new SpaceService() )->get( $space_id );

		if ( null === $space ) {
			return new WP_Error( 'space_not_found', __( 'Space not found.', 'buddynext' ), array( 'status' => 404 ) );
		}

		// Gate PER FIELD through the registry, not on a blanket buddynext-own-space
		// check. require_join_approval is writable_by => 'moderator' (CoreSpaceFields),
		// and the web settings panel saves it through the registry (can_write), so a
		// moderator could set it on the web UI but got 403 for the identical field over
		// REST — the same field, two authorities across two doors (card 10264293210 RFT
		// round 4). Route the write through SpaceFieldRegistry::save_for_space(), which
		// consults can_write() per field, so the two doors can no longer disagree.
		$registry = SpaceFieldRegistry::instance();
		$param    = $request->get_param( 'require_join_approval' );

		if ( null !== $param && ! $registry->can_write( 'require_join_approval', $space_id, $user_id ) ) {
			return new WP_Error( 'forbidden', __( 'You cannot change this space setting.', 'buddynext' ), array( 'status' => 403 ) );
		}

		// require_join_approval only means anything on a DIRECT-join space: request /
		// invite / secret types manage joins their own way, so the flag would sit inert
		// in the table and mislead a later reader. The web settings panel renders the
		// checkbox only when join_method is 'direct' and writes it only then; match that
		// guard here so the two doors agree and REST cannot write an inert flag on a
		// non-direct space (card 10264293210).
		if ( null !== $param ) {
			$join_method = SpaceTypeRegistry::instance()->join_method( (string) ( $space['type'] ?? 'open' ) );
			if ( 'direct' !== $join_method ) {
				return new WP_Error(
					'require_join_approval_not_applicable',
					__( 'Join approval applies only to direct-join spaces; this space type manages joins its own way.', 'buddynext' ),
					array( 'status' => 422 )
				);
			}
		}

		$values = array();
		if ( null !== $param ) {
			$values['require_join_approval'] = $param ? '1' : '0';
		}
		if ( array() !== $values ) {
			$registry->save_for_space( $space_id, $values, $user_id );
		}

		return new WP_REST_Response(
			array(
				'require_join_approval' => (int) buddynext_get_space_field( $space_id, 'require_join_approval' ),
			),
			200
		);
	}

	/**
	 * Unlink a media item from a space drive (keep the owner's copy).
	 *
	 * The item's OWNER (reclaiming their own contribution) or a space moderator
	 * removes an item from the space WITHOUT deleting it: MediaVerse moves the row
	 * back to its owner's own personal drive as private, so the member keeps their
	 * file — it is simply no longer associated with the space, and they delete it
	 * from their own Files if they want it gone. The inverse of the contribute path
	 * that lands member uploads on the space drive (commit 4186355f).
	 *
	 * Unlink is a DRIVE action, not a moderation strike and not a post edit: it
	 * touches only the media's drive association, never a post that embedded it. A
	 * post in the space that referenced the item keeps its reference; the item is
	 * now private, so it shows to its owner and fails the visibility gate for
	 * others — the correct consequence of the owner reclaiming it.
	 *
	 * Refuses unless the item is actually on THIS space's drive, so the action can
	 * never move media that belongs to another space or a user's own drive.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function unlink_space_media( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$space_id = (int) $request->get_param( 'id' );
		$media_id = (int) $request->get_param( 'media_id' );
		$user_id  = get_current_user_id();

		$space = ( new SpaceService() )->get( $space_id );
		if ( null === $space ) {
			return new WP_Error( 'space_not_found', __( 'Space not found.', 'buddynext' ), array( 'status' => 404 ) );
		}

		$repo = MediaClient::repo();
		if ( null === $repo ) {
			return new WP_Error( 'media_unavailable', __( 'Media is unavailable.', 'buddynext' ), array( 'status' => 503 ) );
		}

		// The item must currently live on THIS space's drive, or there is nothing
		// to unlink here — refuse rather than silently move an unrelated item.
		$drive_type = (string) $repo->get( $media_id, 'drive_type' );
		$drive_id   = (int) $repo->get( $media_id, 'drive_id' );
		if ( 'space' !== $drive_type || $drive_id !== $space_id ) {
			return new WP_Error( 'not_on_space_drive', __( 'This item is not on this space\'s drive.', 'buddynext' ), array( 'status' => 409 ) );
		}

		$owner_id = (int) $repo->get( $media_id, 'post_author' );

		// Two people may pull an item off a space drive: its OWNER, reclaiming their
		// own contribution, and a space moderator, removing someone else's. A plain
		// member may not touch another member's file. Same authority the Files tab
		// and the media lightbox draw their Remove control from.
		$role      = ( new SpaceMemberService() )->get_role( $space_id, $user_id );
		$is_author = $owner_id > 0 && $owner_id === $user_id;
		if ( ! $is_author && ! SpaceRoles::can_moderate( $role, $user_id ) ) {
			return new WP_Error( 'forbidden', __( 'You cannot remove this item from the space.', 'buddynext' ), array( 'status' => 403 ) );
		}

		if ( $owner_id <= 0 ) {
			return new WP_Error( 'unlink_failed', __( 'Could not resolve the item owner.', 'buddynext' ), array( 'status' => 500 ) );
		}

		// Return the item to its owner's personal drive as private, through
		// MediaVerse: move_to_drive() for the location, then its privacy setter, so
		// the album and chat-file rules apply. Keeps the member's copy; removes the
		// space's.
		if ( method_exists( $repo, 'move_to_drive' ) ) {
			if ( ! $repo->move_to_drive( $media_id, 'user', $owner_id ) ) {
				return new WP_Error( 'unlink_failed', __( 'Could not move the item out of the space.', 'buddynext' ), array( 'status' => 500 ) );
			}
			\BuddyNext\Bridges\WPMediaVerseBridge::apply_media_privacy( $media_id, 'private' );
		} else {
			// A MediaVerse older than 2.6.2 has no drive move: its index writer is
			// used, as before.
			$repo->set_many(
				$media_id,
				array(
					'drive_type' => 'user',
					'drive_id'   => $owner_id,
					'privacy'    => 'private',
				)
			);
		}

		// Tell the owner their item left the space (they keep it). Skipped when a
		// moderator unlinks their own upload. A native BuddyNext event, so the pref
		// catalogue — not a collect-only rule — decides whether it also emails.
		if ( $owner_id !== $user_id ) {
			( new NotificationService() )->create(
				array(
					'recipient_id' => $owner_id,
					'sender_id'    => $user_id,
					'type'         => 'bn.space_media_unlinked',
					'object_type'  => 'space',
					'object_id'    => $space_id,
					'group_key'    => "space_media_unlinked_{$space_id}_{$owner_id}",
					'data'         => array(
						'space_id' => $space_id,
						'media_id' => $media_id,
					),
				)
			);
		}

		return new WP_REST_Response(
			array(
				'unlinked' => true,
				'media_id' => $media_id,
				'space_id' => $space_id,
			),
			200
		);
	}

	// ── Space CRUD ──────────────────────────────────────────────────────────

	/**
	 * List spaces with optional filters.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response
	 */
	public function list_spaces( WP_REST_Request $request ): WP_REST_Response {
		$per_page_param = $request->get_param( 'per_page' );
		$page_param     = $request->get_param( 'page' );
		$orderby_param  = $request->get_param( 'orderby' );
		$order_param    = $request->get_param( 'order' );

		// Cap per_page at 50 (story requirement); default 12.
		$per_page = absint( null !== $per_page_param ? $per_page_param : 12 );
		if ( 0 === $per_page ) {
			$per_page = 12;
		}
		$per_page = min( 50, $per_page );

		// Map directory-friendly sort aliases (popular/active/newest/alphabetical)
		// onto the underlying service contract (orderby + order).
		$orderby = sanitize_key( (string) ( null !== $orderby_param ? $orderby_param : 'member_count' ) );
		$order   = sanitize_key( (string) ( null !== $order_param ? $order_param : 'DESC' ) );

		$sort_alias_map = SpaceService::sort_map();
		if ( isset( $sort_alias_map[ $orderby ] ) ) {
			list( $orderby, $order ) = $sort_alias_map[ $orderby ];
		}

		$args = array(
			'per_page' => $per_page,
			'page'     => absint( null !== $page_param ? $page_param : 1 ),
			'orderby'  => $orderby,
			'order'    => $order,
		);

		// Viewer context drives secret-space visibility: site admins see every
		// space; other viewers see unlisted spaces only when they own them or
		// hold an active membership. Mirrors templates/spaces/directory.php.
		$viewer           = get_current_user_id();
		$args['viewer']   = $viewer;
		$args['is_admin'] = current_user_can( 'manage_options' );

		$type_param = $request->get_param( 'type' );
		if ( null !== $type_param && '' !== (string) $type_param ) {
			$type_value = sanitize_key( (string) $type_param );
			if ( SpaceTypeRegistry::instance()->is_valid( $type_value ) ) {
				$args['type'] = $type_value;
				// Secret-type chip: anonymous viewers get nothing; admins see all
				// (handled by is_admin in the service); members/owners are scoped
				// to their own spaces by the service via the viewer arg.
				if ( ! SpaceTypeRegistry::instance()->is_listed( $type_value ) && 0 === $viewer ) {
					return new WP_REST_Response( array(), 200 );
				}
			}
		}

		if ( null !== $request->get_param( 'category_id' ) ) {
			$args['category_id'] = absint( $request->get_param( 'category_id' ) );
		}

		// "My Spaces" scope — restrict to spaces the viewer owns or actively
		// belongs to. The service's `member` arg INNER JOINs active memberships
		// (which include the owner row written at creation). A guest is passed as
		// member 0, which the service answers with an empty set.
		$mine_param = $request->get_param( 'mine' );
		if ( in_array( (string) $mine_param, array( '1', 'true', 'yes' ), true ) ) {
			$args['member'] = $viewer;
		}

		// Relationship filter on the member scope: 'managed' = spaces the viewer
		// owns or moderates, 'joined' = plain membership. Implies the member scope,
		// so a client can request just one bucket (each with its own pagination).
		// The response also carries `viewer_role` per space for client-side grouping.
		$membership_param = $request->get_param( 'membership' );
		if ( in_array( (string) $membership_param, array( 'managed', 'joined' ), true ) ) {
			$args['member']      = $viewer;
			$args['member_role'] = 'managed' === (string) $membership_param ? 'manage' : 'joined';
		}

		// Top-level browse shows root spaces only — sub-spaces are reached from
		// their parent. Mirrors templates/spaces/directory.php so SSR + REST match.
		// "My Spaces" and search still surface sub-spaces (search unless roots_only=1
		// is sent, as the directory does); the include_subspaces opt-in flattens the
		// All view to the full list.
		$bn_include_subspaces = in_array( (string) $request->get_param( 'include_subspaces' ), array( '1', 'true', 'yes' ), true );
		if ( ! isset( $args['member'] ) && ! $bn_include_subspaces && SpaceService::sub_spaces_enabled() ) {
			$args['roots_only'] = true;
		}

		$search_param = null !== $request->get_param( 'search' )
			? sanitize_text_field( (string) $request->get_param( 'search' ) )
			: ( null !== $request->get_param( 'q' )
				? sanitize_text_field( (string) $request->get_param( 'q' ) )
				: '' );

		// Explicit opt-in only — search() otherwise always surfaces sub-spaces (see
		// the comment above). The directory sends this while its "Include sub-spaces"
		// is off; the admin featured-spaces picker always does, since a featured
		// sub-space renders nowhere on the front end (SpaceService::featured_spaces()).
		if ( in_array( (string) $request->get_param( 'roots_only' ), array( '1', 'true', 'yes' ), true ) ) {
			$args['search_roots_only'] = true;
		}

		// Opt-in pagination metadata for the reactive directory: paginate=1 wraps the
		// rows with a total + total_pages (so the client can rebuild its pager for the
		// filtered set). Without it the rows stay a bare array (back-compat).
		$bn_paginate = in_array( (string) $request->get_param( 'paginate' ), array( '1', 'true', 'yes' ), true );

		if ( '' !== $search_param && $bn_paginate ) {
			$result = ( new SpaceService() )->search_with_total( $search_param, $args );
			$total  = (int) $result['total'];

			return new WP_REST_Response(
				array(
					'items'       => $this->enrich_directory_rows( (array) $result['items'], $viewer ),
					'total'       => $total,
					'total_pages' => (int) ceil( $total / max( 1, $per_page ) ),
					'page'        => absint( null !== $page_param ? $page_param : 1 ),
				),
				200
			);
		}

		if ( '' === $search_param && $bn_paginate ) {
			// The same call templates/spaces/directory.php makes, so the live sort and filter match the page.
			$result = ( new SpaceService() )->directory_page( $args );
			$items  = $this->enrich_directory_rows( $result['items'], $viewer );
			$total  = $result['total'];

			return new WP_REST_Response(
				array(
					'items'       => $items,
					'total'       => $total,
					'total_pages' => (int) ceil( $total / max( 1, $per_page ) ),
					'page'        => absint( null !== $page_param ? $page_param : 1 ),
				),
				200
			);
		}

		if ( '' !== $search_param ) {
			$spaces = ( new SpaceService() )->search( $search_param, $args );
		} else {
			$spaces = ( new SpaceService() )->list_spaces( $args );
		}

		$spaces = $this->enrich_directory_rows( (array) $spaces, $viewer );

		return new WP_REST_Response( $spaces, 200 );
	}

	/**
	 * GET /spaces/featured - SpaceService::featured_spaces() for this viewer, the
	 * list the web directory strip and sidebar show ('app' surface for the
	 * buddynext_featured_spaces filter), as directory rows.
	 *
	 * @param WP_REST_Request $request REST request (limit; 0 = the site's limit).
	 * @return WP_REST_Response
	 */
	public function featured_for_viewer( WP_REST_Request $request ): WP_REST_Response {
		$viewer = get_current_user_id();
		$rows   = ( new SpaceService() )->featured_spaces( $viewer, min( 24, absint( $request->get_param( 'limit' ) ) ), 'app' );
		return new WP_REST_Response( $this->enrich_directory_rows( $rows, $viewer ), 200 );
	}

	/**
	 * GET /spaces/suggestions — ranked suggested spaces for the current viewer.
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return WP_REST_Response
	 */
	public function suggested_spaces( WP_REST_Request $request ): WP_REST_Response {
		$viewer = get_current_user_id();
		$limit  = absint( $request->get_param( 'limit' ) );
		$limit  = $limit > 0 ? min( 24, $limit ) : 6;

		$rows = ( new SpaceSuggestionService() )->suggest( $viewer, $limit );
		foreach ( $rows as &$bn_row ) {
			unset( $bn_row['_bn_score'] ); // Internal ranking field — not part of the API.
		}
		unset( $bn_row );

		return new WP_REST_Response( $this->enrich_directory_rows( $rows, $viewer ), 200 );
	}

	/**
	 * Enrich directory rows with the category label/slug and the viewer's
	 * membership state, so the reactive JS card builder can render the same
	 * card as templates/spaces/directory.php (category line, membership-aware
	 * CTA) instead of a stripped-down "always Join" card.
	 *
	 * @param array $rows      Hydrated space rows from the service.
	 * @param int   $viewer_id Current viewer user ID (0 when logged out).
	 * @return array Rows with category_name, category_slug and membership_* keys.
	 */
	private function enrich_directory_rows( array $rows, int $viewer_id ): array {
		if ( empty( $rows ) ) {
			return $rows;
		}

		global $wpdb;

		$space_ids = array_map( static fn( $r ) => (int) ( $r['id'] ?? 0 ), $rows );
		$space_ids = array_values( array_filter( $space_ids ) );
		if ( empty( $space_ids ) ) {
			return $rows;
		}

		$id_in = implode( ',', array_fill( 0, count( $space_ids ), '%d' ) );

		// Category name/slug per space. $id_in is a "%d,%d,..." string built from
		// array_fill( count( $space_ids ) ), bound through ...$space_ids; the literal
		// placeholders live inside it, so the analyser reports UnfinishedPrepare.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		$cat_rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT s.id AS space_id, c.name AS category_name, c.slug AS category_slug
				 FROM {$wpdb->prefix}bn_spaces s
				 LEFT JOIN {$wpdb->prefix}bn_space_categories c ON c.id = s.category_id
				 WHERE s.id IN ( {$id_in} )",
				...$space_ids
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare

		$cat_map = array();
		foreach ( (array) $cat_rows as $cr ) {
			$cat_map[ (int) $cr->space_id ] = array(
				'category_name' => $cr->category_name,
				'category_slug' => $cr->category_slug,
			);
		}

		// Viewer membership per space, through the one reader (bans included).
		$member_map = $viewer_id > 0 ? ( new SpaceMemberService() )->membership_map( $viewer_id, $space_ids ) : array();

		// Visibility-scoped sub-space count per card (one grouped query for the page),
		// so the directory can surface "N sub-spaces" pre-join without a per-card count.
		$subspace_counts = ( new SpaceService() )->count_visible_subspaces_for(
			$space_ids,
			$viewer_id,
			current_user_can( 'manage_options' )
		);

		$tones = \BuddyNext\Profile\AvatarService::IDENTITY_TONES;

		// One instance for the whole page rather than one per row.
		$member_svc = new SpaceMemberService();

		// Prime the two caches the per-row permission flags below actually read,
		// so the page batch does the job it was written for (card 10130355643):
		// - bn_space meta (who_can_invite, consulted by can_invite()) in one
		// query for the whole page instead of one per row;
		// - the viewer's role_{space}_{user} entries from $member_map, including
		// the misses as '' - "not an active member" is an answer, and caching
		// it is what stops every non-member row re-querying. Without this the
		// batch fed a local array only and each row cost ~3 uncached
		// permission resolutions (can_invite + two buddynext_can flags) on a
		// surface designed for 20-30k spaces per site.
		update_meta_cache( 'bn_space', $space_ids );
		buddynext_service( 'spaces' )->prime( $space_ids ); // is_archived() for can_post, one query.
		if ( $viewer_id > 0 ) {
			$viewer_roles = array();
			foreach ( $space_ids as $prime_sid ) {
				$prime_row                        = $member_map[ (int) $prime_sid ] ?? null;
				$viewer_roles[ (int) $prime_sid ] =
					( null !== $prime_row && 'active' === $prime_row['status'] ) ? $prime_row['role'] : '';
			}
			$member_svc->prime_viewer_roles( $viewer_id, $viewer_roles );
		}

		// "in {parent}" for sub-spaces, one query for the page (hidden parents left out).
		$parents = buddynext_service( 'spaces' )->parent_labels( array_column( $rows, 'parent_id' ), $viewer_id );
		\BuddyNext\Core\PageRouter::prime_space_urls( $space_ids ); // Each row's own page address, one query.

		foreach ( $rows as &$row ) {
			$sid                   = (int) ( $row['id'] ?? 0 );
			$row['parent']         = $parents[ (int) ( $row['parent_id'] ?? 0 ) ] ?? null;
			$row['url']            = \BuddyNext\Core\PageRouter::space_url( $sid );
			$row['category_name']  = $cat_map[ $sid ]['category_name'] ?? null;
			$row['category_slug']  = $cat_map[ $sid ]['category_slug'] ?? null;
			$row['subspace_count'] = (int) ( $subspace_counts[ $sid ] ?? 0 );
			$row['cover_tone']     = $tones[ $sid % count( $tones ) ];
			$row['cover_focal']    = SpaceService::cover_focal( $sid ); // Meta primed above.
			$row['type_label']     = SpaceService::type_label( (string) ( $row['type'] ?? 'open' ) );
			$row['type_tone']      = SpaceTypeRegistry::instance()->tone( (string) ( $row['type'] ?? 'open' ) );
			$row['join_method']    = SpaceTypeRegistry::instance()->join_method( (string) ( $row['type'] ?? 'open' ) );

			$membership               = $member_map[ $sid ] ?? null;
			$row['membership_role']   = $membership['role'] ?? '';
			$row['membership_status'] = $membership['status'] ?? '';

			// Viewer-relative permission flags. Without these the app inferred
			// rights from membership_role rank, which under-shows for a site admin
			// who is not a member of the space, and for spaces whose owner set
			// who_can_invite = members.
			//
			// Two management flags, not one, because "manage" is two tiers here:
			// can_manage     -> may reach the Manage screen (owner+mod, admins too)
			// can_edit_space -> may write identity/reach/structure (OWNER only)
			// One boolean would promise the app a Manage screen whose name/type/
			// rules fields then 403 on save.
			$row['can_invite']     = $viewer_id > 0 && $member_svc->can_invite( $sid, $viewer_id );
			$row['can_manage']     = $viewer_id > 0 && buddynext_can( $viewer_id, 'buddynext-spaces/manage-settings', array( 'space_id' => $sid ) );
			$row['can_edit_space'] = $viewer_id > 0 && buddynext_can( $viewer_id, 'buddynext-own-space', array( 'space_id' => $sid ) );
			// Make / remove moderator: the owner or a site admin, the same check
			// PUT /spaces/{id}/members/{user}/role enforces.
			$row['can_change_roles'] = $viewer_id > 0 && $member_svc->can_change_roles( $sid, $viewer_id );
			// Whether POST /posts with this space_id succeeds: the app's composer gate.
			$row['can_post'] = SpacePostGuard::can_create_post( $sid, $viewer_id );
			// Why not, in the web composer's own wording; null when allowed.
			$row['can_post_reason'] = SpacePostGuard::refusal_reason( $sid, $viewer_id );

			$row = self::rest_row( $row );
		}
		unset( $row );

		return $rows;
	}

	/**
	 * A space row as every REST answer sends it: its name (and its parent's) as typed, because a client
	 * shows a name as plain text, `is_archived` true when its parent is archived too, as the page shows it,
	 * and `viewer_role` the caller's own active role (null for everyone else). A list primes both first.
	 *
	 * The description and rules stay as stored, which is HTML-safe text ("&lt;" for "<").
	 *
	 * @param array<string, mixed> $row Space row.
	 * @return array<string, mixed>
	 */
	private static function rest_row( array $row ): array {
		$row['is_archived'] = buddynext_service( 'spaces' )->is_archived( (int) ( $row['id'] ?? 0 ) );
		$row['viewer_role'] = buddynext_service( 'space_members' )->get_role( (int) ( $row['id'] ?? 0 ), get_current_user_id() );
		if ( isset( $row['name'] ) ) {
			$row['name'] = FieldType::plain_text( (string) $row['name'] );
		}
		if ( isset( $row['parent']['name'] ) ) {
			$row['parent']['name'] = FieldType::plain_text( (string) $row['parent']['name'] );
		}
		return $row;
	}

	/**
	 * Load what rest_row() asks per space for a whole list: archived state and the caller's role.
	 *
	 * @param array<int, int|string> $space_ids Space ids of the page.
	 * @return void
	 */
	private static function prime_rest_rows( array $space_ids ): void {
		$space_ids = array_map( 'intval', $space_ids );
		$viewer    = get_current_user_id();
		$members   = buddynext_service( 'space_members' );
		$roles     = array_fill_keys( $space_ids, '' );
		foreach ( $members->membership_map( $viewer, $space_ids ) as $space_id => $membership ) {
			$roles[ $space_id ] = 'active' === $membership['status'] ? $membership['role'] : '';
		}
		buddynext_service( 'spaces' )->prime( $space_ids );
		$members->prime_viewer_roles( $viewer, $roles );
	}

	/**
	 * Permission gate for space creation.
	 *
	 * Enforces the buddynext-spaces/create rule set under Members > Roles &
	 * Capabilities (any member by default).
	 *
	 * @return true|WP_Error
	 */
	public function require_space_creation_role(): bool|WP_Error {
		$auth = $this->require_auth();
		if ( is_wp_error( $auth ) ) {
			return $auth;
		}

		// Single source of truth: the role map (Roles & Capabilities tab).
		return $this->require_cap( 'buddynext-spaces/create' );
	}

	/**
	 * Declared schema for POST /spaces.
	 *
	 * This route declared NO args until 1.1.6, so `OPTIONS /buddynext/v1/spaces`
	 * returned an empty argument list: the discovery document told an integrator
	 * nothing, and there was no way to learn the parameter names except by
	 * reading the source. That is how a caller ends up sending `visibility` and
	 * never finding out it was ignored.
	 *
	 * The type enum is asked of SpaceTypeRegistry rather than written out, so a
	 * site that registers a custom space type gets it in the schema instead of
	 * having its own type rejected by a hardcoded list.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function create_space_args(): array {
		$types        = SpaceTypeRegistry::instance()->keys();
		$visibilities = array_values(
			array_unique(
				array_map(
					static fn( string $t ): string => SpaceTypeRegistry::instance()->visibility( $t ),
					$types
				)
			)
		);

		return array(
			'name'        => array(
				'type'        => 'string',
				'required'    => true,
				'description' => __( 'Space name. Required, 100 characters or fewer.', 'buddynext' ),
			),
			'slug'        => array(
				'type'        => 'string',
				'description' => __( 'URL slug. Derived from the name when omitted.', 'buddynext' ),
			),

			/*
			 * Deliberately no `enum` on either of these.
			 *
			 * An enum hands validation to the REST schema layer, which rejects a bad
			 * value with 400 rest_invalid_param and its own body. This endpoint has
			 * always answered an invalid type with 422 and a per-field `params` map
			 * — the same shape it uses for name, slug and parent_id. Declaring the
			 * enum swapped both the status and the body for one field, which is a
			 * contract break for any client already handling the 422, and
			 * SpaceControllerTest::test_create_space_invalid_type_returns_422 caught
			 * it. The accepted values are named in the descriptions so discovery
			 * still tells an integrator what to send; validation stays where this
			 * endpoint's convention already lives.
			 */
			'type'        => array(
				'type'        => 'string',
				'description' => sprintf(
					/* translators: %s: comma-separated list of accepted space types. */
					__( 'Space type. Canonical parameter; defaults to the site default. One of: %s.', 'buddynext' ),
					implode( ', ', $types )
				),
			),
			'visibility'  => array(
				'type'        => 'string',
				'description' => sprintf(
					/* translators: %s: comma-separated list of accepted visibilities. */
					__( 'Alias for `type`, resolved to the type carrying that visibility. Sending both with different meanings is refused. One of: %s.', 'buddynext' ),
					implode( ', ', $visibilities )
				),
			),
			'description' => array(
				'type'        => 'string',
				'description' => __( 'Space description.', 'buddynext' ),
			),
			'category_id' => array(
				'type'        => 'integer',
				'minimum'     => 0,
				'description' => __( 'Space category id.', 'buddynext' ),
			),
			'parent_id'   => array(
				'type'        => 'integer',
				'minimum'     => 0,
				'description' => __( 'Parent space id, to create a sub-space.', 'buddynext' ),
			),
		);
	}

	/**
	 * The space type this request is asking for — from `type`, or `visibility`.
	 *
	 * `type` is canonical. `visibility` is accepted because it names a real
	 * property of a type in SpaceTypeRegistry (the `open` type has visibility
	 * `public`), so an integrator reaching for it is not guessing — and until
	 * 1.1.6 the handler read only `type` and DISCARDED `visibility` in silence.
	 * A caller asking for a private space got the site default, which on a
	 * default install is `open`: the space they created to be private was
	 * publicly readable and nothing said so. That is a privacy incident, not a
	 * naming quibble, which is why the alias exists rather than the parameter
	 * simply being documented.
	 *
	 * Mapped through the registry rather than by string equality — `visibility:
	 * public` is the `open` type, and treating the two vocabularies as identical
	 * would send that straight back to the invalid-type fallback this fixes.
	 *
	 * Sending BOTH with different meanings is refused rather than resolved. There
	 * is no correct guess between "type: open" and "visibility: private", and
	 * picking one silently is the exact failure being fixed here.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return string|WP_Error Type slug, or WP_Error on a contradictory request.
	 */
	private function resolve_requested_type( WP_REST_Request $request ): string|WP_Error {
		$type_raw       = $request->get_param( 'type' );
		$visibility_raw = $request->get_param( 'visibility' );

		$from_type = null !== $type_raw ? sanitize_key( (string) $type_raw ) : '';

		$from_visibility = '';
		if ( null !== $visibility_raw && '' !== (string) $visibility_raw ) {
			$from_visibility = SpaceTypeRegistry::instance()->type_for_visibility( (string) $visibility_raw );
			if ( '' === $from_visibility ) {
				return new WP_Error(
					'rest_invalid_param',
					__( 'Validation failed.', 'buddynext' ),
					array(
						'status' => 422,
						'params' => array(
							'visibility' => sprintf(
								/* translators: %s: comma-separated list of accepted values. */
								__( 'Unknown visibility. Accepted values: %s.', 'buddynext' ),
								implode(
									', ',
									array_map(
										static fn( string $t ): string => SpaceTypeRegistry::instance()->visibility( $t ),
										SpaceTypeRegistry::instance()->keys()
									)
								)
							),
						),
					)
				);
			}
		}

		if ( '' !== $from_type && '' !== $from_visibility && $from_type !== $from_visibility ) {
			return new WP_Error(
				'rest_invalid_param',
				__( 'Validation failed.', 'buddynext' ),
				array(
					'status' => 422,
					'params' => array(
						'visibility' => __( 'This request asks for two different space types at once: `type` and `visibility` disagree. Send one of them.', 'buddynext' ),
					),
				)
			);
		}

		if ( '' !== $from_type ) {
			return $from_type;
		}
		if ( '' !== $from_visibility ) {
			return $from_visibility;
		}

		return SpaceTypeRegistry::instance()->default_type();
	}

	/**
	 * Create a space.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function create_space( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$user_id = get_current_user_id();

		$name     = FieldType::sanitize_typed( $request->get_param( 'name' ) ?? '' );
		$slug_raw = (string) ( $request->get_param( 'slug' ) ?? '' );
		$slug     = sanitize_title( $slug_raw );
		$type     = $this->resolve_requested_type( $request );
		if ( is_wp_error( $type ) ) {
			return $type;
		}
		$description = FieldType::sanitize_typed( $request->get_param( 'description' ) ?? '', true );
		$category_id = absint( $request->get_param( 'category_id' ) );
		$parent_id   = absint( $request->get_param( 'parent_id' ) );

		$validation_errors = array();

		// Sub-space: the new space nests under a parent. Only someone who manages
		// the parent may add a sub-space to it; SpaceService::create() then
		// enforces the two-level depth limit and the per-space max-sub-spaces cap.
		if ( $parent_id > 0 ) {
			$parent_space = ( new SpaceService() )->get( $parent_id );
			if ( null === $parent_space ) {
				$validation_errors['parent_id'] = __( 'The selected parent space does not exist.', 'buddynext' );
			} elseif ( ! buddynext_service( 'permissions' )->can( $user_id, 'buddynext-manage-space', array( 'space_id' => $parent_id ) ) ) {
				$validation_errors['parent_id'] = __( 'You can only add a sub-space to a space you manage.', 'buddynext' );
			} elseif ( $request->has_param( 'type' ) || $request->has_param( 'visibility' ) ) {
				// Left out, the site default applies and is narrowed to fit the parent.
				$type_error = ( new SpaceService() )->subspace_type_error( $type, $parent_id );
				if ( null !== $type_error ) {
					$validation_errors['type'] = $type_error->get_error_message();
				}
			}
		}

		if ( '' === $name ) {
			$validation_errors['name'] = __( 'A name is required.', 'buddynext' );
		} elseif ( mb_strlen( $name ) > 100 ) {
			$validation_errors['name'] = __( 'Name must be 100 characters or fewer.', 'buddynext' );
		}

		if ( '' === $slug && '' !== $name ) {
			$slug = sanitize_title( $name );
		}
		if ( '' === $slug ) {
			$validation_errors['slug'] = __( 'A web address is required.', 'buddynext' );
		}

		if ( ! SpaceTypeRegistry::instance()->is_valid( $type ) ) {
			$validation_errors['type'] = __( 'Invalid space type.', 'buddynext' );
		}

		if ( mb_strlen( $description ) > 160 ) {
			$validation_errors['description'] = __( 'Description must be 160 characters or fewer.', 'buddynext' );
		}

		if ( ! empty( $validation_errors ) ) {
			return new WP_Error(
				'rest_invalid_param',
				__( 'Validation failed.', 'buddynext' ),
				array(
					'status' => 422,
					'params' => $validation_errors,
				)
			);
		}

		$data = array(
			'name'        => $name,
			'slug'        => $slug,
			'type'        => $type,
			'description' => $description,
		);
		if ( $category_id > 0 ) {
			$data['category_id'] = $category_id;
		}
		if ( $parent_id > 0 ) {
			$data['parent_id'] = $parent_id;
		}

		$result = ( new SpaceService() )->create( $user_id, $data );

		if ( is_wp_error( $result ) ) {
			$code = $result->get_error_code();
			$data = $result->get_error_data();
			// Keep a status the service already chose (parent_archived and
			// parent_not_found are 422); add_data() would only append a second one.
			$status = is_array( $data ) && ! empty( $data['status'] ) ? (int) $data['status'] : ( ( 'slug_taken' === $code ) ? 422 : 400 );
			$this->merge_error_data(
				$result,
				array(
					'status' => $status,
					'params' => ( 'slug_taken' === $code )
						? array( 'slug' => __( 'This web address is already in use.', 'buddynext' ) )
						: array(),
				)
			);
			return $result;
		}

		$space = ( new SpaceService() )->get( $result );

		return new WP_REST_Response( self::rest_row( (array) $space ), 201 );
	}

	/**
	 * GET /spaces/slug/{slug} - the space a shared link points at, as GET /spaces/{id}.
	 *
	 * @param WP_REST_Request $request REST request (slug, invite).
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_space_by_slug( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$space = self::space_from_slug_segment( (string) $request->get_param( 'slug' ) );
		if ( null === $space ) {
			return new WP_Error( 'space_not_found', __( 'Space not found.', 'buddynext' ), array( 'status' => 404 ) );
		}
		$request->set_param( 'id', (int) $space['id'] );
		return $this->get_space( $request );
	}

	/**
	 * The space a /spaces/slug/{slug} path segment names.
	 *
	 * The one resolver for that route: the visibility gate and the handler must
	 * decode the segment identically, or a request could pass the gate as one
	 * space and be answered as another. The segment arrives percent-encoded;
	 * decode it once and get_by_slug()'s sanitize_title() re-encodes it the way
	 * the slug was stored (WordPress core's post_name form).
	 *
	 * @param string $segment Raw path segment.
	 * @return array<string,mixed>|null
	 */
	private static function space_from_slug_segment( string $segment ): ?array {
		return ( new SpaceService() )->get_by_slug( urldecode( $segment ) );
	}

	/**
	 * The optional invite-link token GET /spaces/{id} and /spaces/slug/{slug} take.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function invite_token_args(): array {
		return array(
			'invite' => array(
				'type'              => 'string',
				'description'       => 'Invite-link token from a shared link (?invite=). A valid one unlocks the preview of a private or secret space.',
				'sanitize_callback' => 'sanitize_text_field',
			),
		);
	}

	/**
	 * Get a single space.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_space( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$space_id = (int) $request->get_param( 'id' );
		$space    = ( new SpaceService() )->get( $space_id );

		if ( null === $space ) {
			return new WP_Error(
				'space_not_found',
				__( 'Space not found.', 'buddynext' ),
				array( 'status' => 404 )
			);
		}

		// An invite link (?invite=token) unlocks the preview exactly as the web
		// link does (SpaceInviteLinkService::prime_from_request skips REST). A dead
		// token gets the web's own "no longer valid" answer.
		$invite       = (string) $request->get_param( 'invite' );
		$invite_check = '' !== $invite ? ( new SpaceInviteLinkService() )->validate( $space_id, $invite ) : null;
		if ( true === $invite_check ) {
			SpaceVisibility::unlock_via_invite( $space_id );
		}

		// Existence gate — the canonical resolver, the same one the server-rendered
		// space page consults, so the app and the page can never disagree. A dead
		// token only matters when it was the way in; on a space the viewer can see
		// anyway the page still opens (with invite_link 'invalid', as the web
		// shows its notice).
		if ( ! SpaceVisibility::can_view_space( $space, get_current_user_id() ) ) {
			if ( is_wp_error( $invite_check ) ) {
				return $invite_check;
			}
			return new WP_Error(
				'rest_forbidden',
				__( 'Space not found.', 'buddynext' ),
				array( 'status' => 404 )
			);
		}

		// Attach registered space fields with their values. Members-only fields are
		// included for members and anyone who can manage the space; a public viewer
		// sees public fields only. App and web render from this same payload.
		$viewer_id       = get_current_user_id();
		$space['fields'] = SpaceFieldRegistry::instance()->resolve_for_space(
			(int) $space['id'],
			$this->viewer_can_see_member_fields( (int) $space['id'], $viewer_id )
		);

		// Breadcrumb: a sub-space carries a compact summary of its parent, plus a
		// live count of its own children so a space-home can show "N sub-spaces".
		$space['parent'] = ( new SpaceService() )->parent_summary( (int) ( $space['parent_id'] ?? 0 ), get_current_user_id() );
		// Visibility-scoped so the count matches the children this viewer can actually
		// open — never leak a total that includes secret/unlisted sub-spaces.
		$space['subspace_count'] = ( new SpaceService() )->count_visible_subspaces( (int) $space['id'], $viewer_id, current_user_can( 'manage_options' ) );

		// The Sub-spaces tab's "Add sub-space": the one rule every Add control reads,
		// and the per-parent cap (0 = unlimited) counted as the create path counts it.
		$bn_sub_max                = (int) get_option( 'buddynext_space_max_sub_spaces', 0 );
		$bn_sub_used               = $bn_sub_max > 0 ? ( new SpaceService() )->count_subspaces( (int) $space['id'] ) : 0;
		$space['subspace_limit']   = array(
			'max'  => $bn_sub_max,
			'used' => $bn_sub_used,
		);
		$space['can_add_subspace'] = \BuddyNext\Nav\Providers\SpaceNav::can_add_subspace_to( (int) $space['id'], $viewer_id )
			&& ( 0 === $bn_sub_max || $bn_sub_used < $bn_sub_max );

		// The header and hero as the web space page draws them: the directory row's
		// display fields (category, privacy label/tone, cover tone; existing keys are
		// kept), the viewer-scoped post count, the cover focal point, and the brand
		// colour (the hero applies it for every visitor, though the field itself is
		// members-only in `fields`).
		$space                = $space + ( $this->enrich_directory_rows( array( $space ), $viewer_id )[0] ?? array() );
		$space['post_count']  = (int) buddynext_service( 'feed' )->space_post_count( (int) $space['id'], $viewer_id );
		$space['brand_color'] = (string) buddynext_get_space_field( (int) $space['id'], 'brand_color' );

		// The space sidebar's "Owner & moderators" card (shown to anyone who can see
		// the space, members or not) and "Top contributors" (roster viewers only),
		// from the same SpaceMemberService / SpaceService calls the sidebar makes.
		$bn_members                = new SpaceMemberService();
		$space['team']             = array_map(
			static fn( $row ): array => array(
				'user_id'      => (int) ( (array) $row )['user_id'],
				'role'         => (string) ( (array) $row )['role'],
				'display_name' => (string) ( (array) $row )['display_name'],
				'avatar_url'   => (string) ( (array) $row )['avatar_url'],
			),
			array_merge(
				$bn_members->get_members( (int) $space['id'], $viewer_id, 0, 0, array( 'role' => 'owner' ) ),
				$bn_members->get_members( (int) $space['id'], $viewer_id, 0, 0, array( 'role' => 'moderator' ) )
			)
		);
		$space['top_contributors'] = SpaceVisibility::can_view_roster( $space, $viewer_id )
			? array_map(
				static fn( $row ): array => array(
					'user_id'      => (int) ( (array) $row )['user_id'],
					'display_name' => (string) ( (array) $row )['display_name'],
					'avatar_url'   => get_avatar_url( (int) ( (array) $row )['user_id'], array( 'size' => 96 ) ),
					'post_count'   => (int) ( (array) $row )['post_count'],
				),
				( new SpaceService() )->top_contributors( (int) $space['id'], 3 )
			)
			: array();

		// membership_role / membership_status come from enrich_directory_rows() above, the
		// SAME block list_spaces() attaches, so the space header and the directory row can
		// never disagree on join state (member / pending / banned / none).
		$space['join_method'] = SpaceTypeRegistry::instance()->join_method( (string) ( $space['type'] ?? 'open' ) );

		// Same viewer-relative permission flags the directory rows carry, so
		// a card and the space header can never disagree about what the viewer may
		// do. See the note in enrich_directory_rows() for why manage is two flags.
		$bn_space_id               = (int) $space['id'];
		$space['can_invite']       = $viewer_id > 0 && ( new SpaceMemberService() )->can_invite( $bn_space_id, $viewer_id );
		$space['can_manage']       = $viewer_id > 0 && buddynext_can( $viewer_id, 'buddynext-spaces/manage-settings', array( 'space_id' => $bn_space_id ) );
		$space['can_edit_space']   = $viewer_id > 0 && buddynext_can( $viewer_id, 'buddynext-own-space', array( 'space_id' => $bn_space_id ) );
		$space['can_change_roles'] = $viewer_id > 0 && ( new SpaceMemberService() )->can_change_roles( $bn_space_id, $viewer_id );

		/** This filter is documented in templates/partials/space-content-gate.php */
		$space['gate_plan'] = (string) apply_filters( 'buddynext_space_gate_plan_name', '', $space, $viewer_id ); // The plan this viewer still needs, or ''.

		// The tab the app should open this space on for the current viewer — the
		// same resolver the web space page uses, so the two never disagree. A REST
		// fetch names no URL tab, so this is the resolved default (private-space
		// non-member → About, the space's own choice, or the first tab). Computed on
		// the single-space read only; the directory list never builds nav per row.
		$bn_landing_nav       = buddynext_nav(
			new \BuddyNext\Nav\NavContext( 'space', $bn_space_id, $viewer_id, (string) $space['membership_role'] )
		);
		$space['landing_tab'] = ( new SpaceService() )->landing_tab( $space, $viewer_id, $bn_landing_nav->layer( 'primary' ) );
		if ( null !== $invite_check ) {
			$space['invite_link'] = true === $invite_check ? 'valid' : 'invalid';
		}
		// The tab bar the web space header renders for this viewer: same resolved
		// nav (order, gates, owner overrides, integration tabs, counts).
		$space['nav'] = array_map( static fn( \BuddyNext\Nav\NavItem $item ): array => $item->to_array(), array_values( $bn_landing_nav->layer( 'primary' ) ) );

		/**
		 * Filter the single-space REST item, so add-ons can attach what they show
		 * on the space page (e.g. Pro's linked-course banner). Add fields only.
		 *
		 * @since 1.2.4
		 *
		 * @param array<string,mixed> $space     The space item.
		 * @param int                 $viewer_id Current viewer (0 = guest).
		 */
		// Same gate as GET /spaces/{id}/links: the list names objects (a private course)
		// that a viewer of the space may not be allowed to see.
		$space['linked_sources'] = SpaceLinksController::viewer_can_manage( $viewer_id, $bn_space_id ) ? SpaceLinksController::describe( $bn_space_id ) : array();
		$space                   = (array) apply_filters( 'buddynext_rest_space_item', self::rest_row( $space ), $viewer_id );

		return new WP_REST_Response( $space, 200 );
	}

	/**
	 * GET /users/{id}/spaces - the member's spaces, as the profile "Member of"
	 * card shows them to this viewer (secret spaces only when the viewer is in
	 * them too). Hidden like the profile itself when the viewer cannot see it.
	 *
	 * @param WP_REST_Request $request REST request (id, per_page).
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_member_spaces( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$user_id = (int) $request->get_param( 'id' );
		$viewer  = get_current_user_id();
		$privacy = buddynext_service( 'privacy' );
		$status  = (string) $request->get_param( 'status' );
		$members = buddynext_service( 'space_members' );
		// The ban lists are a moderation tool: gated on the site-ban rule, and never on
		// profile privacy or blocks (a member who blocks a moderator must not escape a ban).
		$for_ban = in_array( $status, array( 'bannable', 'banned' ), true );
		if ( $for_ban && ! $members->site_ban_allowed( $viewer, $user_id ) ) {
			return new WP_Error( 'rest_forbidden', __( 'You cannot see this member\'s Space bans.', 'buddynext' ), array( 'status' => $viewer > 0 ? 403 : 401 ) );
		}
		if ( ! get_userdata( $user_id ) || ( ! $for_ban && $privacy instanceof \BuddyNext\SocialGraph\PrivacyService && ! $privacy->can_view_profile( $viewer, $user_id ) ) ) {
			return new WP_Error( 'user_not_found', __( 'Member not found.', 'buddynext' ), array( 'status' => 404 ) );
		}

		// ponytail: capped list (max 50), the card shows 5; no paging until a
		// member's space list needs it.
		$per_page = (int) $request->get_param( 'per_page' );
		if ( 'bannable' === $status ) {
			$rows = $members->bannable_space_rows( $user_id, $per_page );
		} elseif ( 'banned' === $status ) {
			$rows = $members->banned_space_rows( $user_id, $per_page, $viewer );
		} else {
			$rows = $members->membership_rows( $user_id, $per_page, $viewer );
		}
		$parents = buddynext_service( 'spaces' )->parent_labels( array_column( $rows, 'parent_id' ), $viewer );
		self::prime_rest_rows( array_column( $rows, 'id' ) );

		return new WP_REST_Response(
			array_map(
				static fn( $row ): array => array(
					'id'          => (int) $row->id,
					'name'        => FieldType::plain_text( (string) $row->name ),
					'slug'        => (string) $row->slug,
					'type'        => (string) $row->type,
					'role'        => (string) $row->role, // The listed member's role; viewer_role is the caller's.
					'viewer_role' => $members->get_role( (int) $row->id, $viewer ),
					'url'         => \BuddyNext\Core\PageRouter::space_url( (int) $row->id ),
					// The space a sub-space belongs to ({id, name, url}), or null: top
					// level, or a hidden parent this viewer may not know about.
					'parent'      => $parents[ (int) ( $row->parent_id ?? 0 ) ] ?? null,
				),
				$rows
			),
			200
		);
	}

	/**
	 * GET /spaces/{id}/subspaces — a parent's sub-spaces, paginated + visibility-scoped.
	 *
	 * Public read: a secret child is hidden from a non-member exactly like a
	 * top-level secret space. Index-backed and bounded so a parent's children
	 * list never scans at scale.
	 *
	 * @param WP_REST_Request $request REST request (id, page, per_page).
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_subspaces( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$parent_id = (int) $request->get_param( 'id' );
		$service   = new SpaceService();
		$parent    = $service->get( $parent_id );

		if ( null === $parent ) {
			return new WP_Error(
				'space_not_found',
				__( 'Space not found.', 'buddynext' ),
				array( 'status' => 404 )
			);
		}

		// A hidden (secret) parent must not confirm it exists — 404. A listed but
		// gated (private) parent exists publicly, but its structure is content:
		// only its members / owner / moderators / site admins may list its
		// children. Both answers come from the canonical resolver.
		$viewer_id = get_current_user_id();
		if ( ! SpaceVisibility::can_view_space( $parent, $viewer_id ) ) {
			return new WP_Error(
				'rest_forbidden',
				__( 'Space not found.', 'buddynext' ),
				array( 'status' => 404 )
			);
		}
		if ( ! SpaceVisibility::can_view_content( $parent, $viewer_id ) ) {
			return new WP_Error(
				'forbidden',
				__( 'You do not have access to this space.', 'buddynext' ),
				array( 'status' => 403 )
			);
		}

		$per_page_param = $request->get_param( 'per_page' );
		$page_param     = $request->get_param( 'page' );
		$per_page       = max( 1, min( 50, absint( null !== $per_page_param ? $per_page_param : 24 ) ) );
		$page           = max( 1, absint( null !== $page_param ? $page_param : 1 ) );
		$offset         = ( $page - 1 ) * $per_page;
		$subspaces      = $service->get_subspaces( $parent_id, $per_page, $offset, $viewer_id, current_user_can( 'manage_options' ) );
		self::prime_rest_rows( array_column( $subspaces, 'id' ) );

		return new WP_REST_Response(
			array(
				'subspaces' => array_map( array( self::class, 'rest_row' ), $subspaces ),
				'total'     => $service->count_visible_subspaces( $parent_id, $viewer_id, current_user_can( 'manage_options' ) ),
				'page'      => $page,
				'per_page'  => $per_page,
			),
			200
		);
	}

	/**
	 * Whether a viewer may see 'members'-visibility space fields: a member of the
	 * space, or anyone who can manage it.
	 *
	 * @param int $space_id Space ID.
	 * @param int $viewer_id Current user ID (0 when logged out).
	 * @return bool
	 */
	private function viewer_can_see_member_fields( int $space_id, int $viewer_id ): bool {
		if ( $viewer_id <= 0 ) {
			return false;
		}
		if ( ( new SpaceMemberService() )->is_member( $space_id, $viewer_id ) ) {
			return true;
		}

		return (bool) buddynext_service( 'permissions' )->can(
			$viewer_id,
			'buddynext-manage-space',
			array( 'space_id' => $space_id )
		);
	}

	/**
	 * GET /spaces/fields — the registered field definitions (form schema, no values).
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return WP_REST_Response
	 */
	public function get_space_field_definitions( WP_REST_Request $request ): WP_REST_Response {
		unset( $request );

		$fields = array();
		foreach ( SpaceFieldRegistry::instance()->get_fields() as $field ) {
			$fields[] = array(
				'key'         => $field['key'],
				'label'       => $field['label'],
				'description' => $field['description'],
				'type'        => $field['type'],
				// Through the engine, never $field['options'] directly — a live-optioned
				// type stores no options at registration and would advertise an empty
				// pick list. See FieldType::choices().
				'options'     => \BuddyNext\Profile\FieldType::choices( $field ),
				'section'     => $field['section'],
				'sort_order'  => $field['sort_order'],
				'visibility'  => $field['visibility'],
				'is_required' => $field['is_required'],
			);
		}

		return new WP_REST_Response( array( 'fields' => $fields ), 200 );
	}

	/**
	 * POST /spaces/{id}/fields — save space field values (space managers only).
	 *
	 * Atomic per the registry: a required-field error rejects the whole submit
	 * with a 422 and per-field messages; otherwise all values save and return 200.
	 *
	 * @param WP_REST_Request $request REST request with a `fields` object param.
	 * @return WP_REST_Response|WP_Error
	 */
	public function save_space_fields( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$space_id = (int) $request->get_param( 'id' );
		$space    = ( new SpaceService() )->get( $space_id );

		if ( null === $space ) {
			return new WP_Error(
				'space_not_found',
				__( 'Space not found.', 'buddynext' ),
				array( 'status' => 404 )
			);
		}

		$user_id = get_current_user_id();

		// The route admits anyone who manages the space at moderator level or above;
		// WHICH fields they may actually write is then decided per field, inside
		// save_for_space(), by SpaceFieldRegistry::can_write(). A moderator gets the
		// moderation settings and a 422 on anything else.
		//
		// This used to demand `buddynext-manage-space` (owner-only) for every field,
		// which was half of the split-brain: a moderator could rewrite who_can_post
		// from the settings screen and got a 403 for the same field over REST. One
		// authority now answers both, so the web UI and the app cannot disagree.
		if ( ! buddynext_service( 'permissions' )->can(
			$user_id,
			'buddynext-moderate-space',
			array( 'space_id' => $space_id )
		) ) {
			return new WP_Error(
				'rest_forbidden',
				__( 'You do not have permission to edit this space.', 'buddynext' ),
				array( 'status' => 403 )
			);
		}

		$values = (array) $request->get_param( 'fields' );
		$result = SpaceFieldRegistry::instance()->save_for_space( $space_id, $values, $user_id );

		// Promotion of eligible fields to space tabs is presentation, not a field
		// value — persisted only when the values validated, and only when the
		// caller sent the `tabs` key (so a values-only save leaves tabs untouched).
		// Owner-only: which fields become tabs is a structural decision about the
		// space, not a moderation one.
		if ( empty( $result['errors'] ) && null !== $request->get_param( 'tabs' )
			&& buddynext_service( 'permissions' )->can( $user_id, 'buddynext-own-space', array( 'space_id' => $space_id ) ) ) {
			$tabs = array_map( 'strval', (array) $request->get_param( 'tabs' ) );
			SpaceFieldRegistry::instance()->set_promoted_tabs( $space_id, $tabs );
		}

		$status = empty( $result['errors'] ) ? 200 : 422;

		return new WP_REST_Response( $result, $status );
	}

	/**
	 * Update a space.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function update_space( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$space_id = (int) $request->get_param( 'id' );
		$user_id  = get_current_user_id();
		$service  = new SpaceService();

		$data = array();
		if ( null !== $request->get_param( 'name' ) ) {
			$data['name'] = FieldType::sanitize_typed( $request->get_param( 'name' ) );
		}
		if ( null !== $request->get_param( 'description' ) ) {
			$data['description'] = FieldType::sanitize_typed( $request->get_param( 'description' ), true );
		}
		// Accepts `visibility` as an alias for `type`, exactly as create does.
		// Parity matters more here than on create: an owner tightening an existing
		// space from open to private is the request you can least afford to
		// discard in silence, because the space stays publicly readable and the
		// screen says it worked.
		if ( null !== $request->get_param( 'type' ) || null !== $request->get_param( 'visibility' ) ) {
			$resolved = $this->resolve_requested_type( $request );
			if ( is_wp_error( $resolved ) ) {
				return $resolved;
			}
			$data['type'] = $resolved;
		}
		// Move under a new parent (>0) or detach to the top level (0). The service
		// validates depth, cycles, the per-parent cap, and manage permission.
		if ( null !== $request->get_param( 'parent_id' ) ) {
			$data['parent_id'] = (int) $request->get_param( 'parent_id' );
		}

		// App parity: the service has always supported these three, and the front-end
		// settings screen writes all of them — but the REST route never forwarded
		// them, so a Space's category, slug and house rules were unreachable from the
		// native app (and from any integration). SpaceService::update() does the
		// validation (reserved + unique slug, category existence), so this only has
		// to pass them through.
		if ( null !== $request->get_param( 'category_id' ) ) {
			$data['category_id'] = absint( $request->get_param( 'category_id' ) );
		}
		if ( null !== $request->get_param( 'slug' ) ) {
			$data['slug'] = sanitize_title( (string) $request->get_param( 'slug' ) );
		}
		if ( null !== $request->get_param( 'rules' ) ) {
			$data['rules'] = FieldType::sanitize_typed( $request->get_param( 'rules' ), true );
		}

		// Pro-gated field: the service only persists it when Pro validates the ability
		// slug (buddynext_sanitize_space_required_ability); ignored on Free.
		if ( null !== $request->get_param( 'required_ability' ) ) {
			$data['required_ability'] = sanitize_text_field( (string) $request->get_param( 'required_ability' ) );
		}

		$result = $service->update( $space_id, $user_id, $data );

		if ( is_wp_error( $result ) ) {
			// Respect the error's own HTTP status (404 / 422 from a parent move),
			// defaulting to 403 for the permission/not-found errors that carry none.
			$error_data = $result->get_error_data();
			$status     = is_array( $error_data ) && isset( $error_data['status'] ) ? (int) $error_data['status'] : 403;
			return new WP_Error( $result->get_error_code(), $result->get_error_message(), array( 'status' => $status ) );
		}

		return new WP_REST_Response( self::rest_row( (array) $service->get( $space_id ) ), 200 );
	}

	/**
	 * Delete a space.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function delete_space( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$space_id = (int) $request->get_param( 'id' );
		$user_id  = get_current_user_id();

		// Route-level ownership gate, matching the avatar/cover handlers' dual
		// gate. The route's permission_callback only asserts auth, so without
		// this any logged-in user reaches the handler and is rejected one layer
		// deeper by SpaceService::delete(); gate here so non-managers are turned
		// away before any lookup work.
		$gate = $this->require_space_manager( $space_id, $user_id );
		if ( is_wp_error( $gate ) ) {
			return $gate;
		}

		// Soft gate: when the client passes the X-BN-Confirm-Space-Name header,
		// it must exactly match the space's current name. This prevents a
		// stray DELETE from removing a space that the user didn't intend to
		// confirm by typed name. When the header is absent we fall back to
		// the existing permission check, preserving back-compat for CLI / API
		// consumers that already check identity another way.
		$header_name = (string) $request->get_header( 'X-BN-Confirm-Space-Name' );
		if ( '' !== $header_name ) {
			$space = ( new SpaceService() )->get( $space_id );
			if ( null === $space ) {
				return new WP_Error( 'space_not_found', __( 'Space not found.', 'buddynext' ), array( 'status' => 404 ) );
			}
			// The app sends the name percent-encoded (headers are ISO-8859-1 only);
			// a raw ASCII name from an API client still matches as before.
			$name = FieldType::plain_text( (string) $space['name'] );
			if ( $header_name !== $name && rawurldecode( $header_name ) !== $name ) {
				return new WP_Error(
					'confirm_mismatch',
					__( 'Confirmation name does not match.', 'buddynext' ),
					array( 'status' => 422 )
				);
			}
		}

		$result = ( new SpaceService() )->delete( $space_id, $user_id );

		if ( is_wp_error( $result ) ) {
			$this->merge_error_data( $result, array( 'status' => 403 ) );
			return $result;
		}

		return new WP_REST_Response( array( 'deleted' => true ), 200 );
	}

	// ── Membership ──────────────────────────────────────────────────────────

	/**
	 * Shared optional pagination args for the members + pending-requests routes.
	 * Both default to unbounded (per_page omitted) for backward compatibility.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function member_pagination_args(): array {
		return array(
			'page'     => array(
				'type'    => 'integer',
				'default' => 1,
				'minimum' => 1,
			),
			'per_page' => array(
				'type'    => 'integer',
				'minimum' => 1,
				'maximum' => 100,
			),
		);
	}

	/**
	 * Keyset pagination args for the /members route.
	 *
	 * Deliberately NOT the page/offset shape of member_pagination_args() (which
	 * the /pending-requests route still uses for the bounded join-request inbox):
	 * the roster is keyset-paginated for scale, so it takes an opaque `cursor`
	 * from the prior response's X-BN-Next-Cursor header. A legacy `page` param is
	 * simply ignored, degrading to the first page rather than erroring.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function member_keyset_args(): array {
		return array(
			'cursor'   => array(
				'type'        => 'string',
				'description' => 'Opaque keyset cursor from a prior response X-BN-Next-Cursor header. Omit for the first page.',
			),
			'per_page' => array(
				'type'    => 'integer',
				'default' => 50,
				'minimum' => 1,
				'maximum' => 100,
			),
			'search'   => array(
				'type'              => 'string',
				'description'       => 'Name search, as the web members tab.',
				'sanitize_callback' => 'sanitize_text_field',
			),
			'role'     => array(
				'type' => 'string',
				'enum' => array( 'owner', 'moderator', 'member' ),
			),
		);
	}

	/**
	 * GET /spaces/{id}/media — the space's shared photos and attachments.
	 *
	 * The web Media tab derived its grid from the feed, so the app had no way to
	 * offer one without scanning the feed itself — fragile and unpaginated, as
	 * the card that asked for this said.
	 *
	 * Gated by SpaceVisibility::can_view_content(), the SAME decision point the
	 * space feed and the single-post read use, so media cannot leak from a
	 * private space that refuses its own feed. A refused viewer gets 404, not
	 * 403 — the space's existence is not confirmed either.
	 *
	 * Pagination is over media-bearing POSTS (an indexed query); each post can
	 * contribute several attachments, so `items` is longer than `per_page`. That
	 * is deliberate — the alternative, offsetting into a flattened attachment
	 * list, re-reads every earlier post on every page.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_space_media( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$space_id  = (int) $request->get_param( 'id' );
		$viewer_id = get_current_user_id();
		$space     = ( new SpaceService() )->get( $space_id );

		if ( null === $space || ! \BuddyNext\Spaces\SpaceVisibility::can_view_content( $space, $viewer_id ) ) {
			return new WP_Error(
				'space_not_found',
				__( 'Space not found.', 'buddynext' ),
				array( 'status' => 404 )
			);
		}

		// Mirror the web Media tab's own condition (Nav/Providers/SpaceNav.php):
		// media engine present AND the site-wide media integration enabled AND
		// the per-space Media-tab field on. Without all three here, a space
		// whose owner switched the tab off - or a site with the integration
		// disabled entirely - still served its media over REST, so the setting
		// silently stopped applying the moment a client asked through the API.
		// Per the bridge contract, the Integrations toggle gates EACH surface.
		if ( ! \BuddyNext\Media\MediaClient::available()
			|| ! buddynext_integration_enabled( 'media', 'nav' )
			|| ! (bool) buddynext_get_space_field( $space_id, 'mvs_media_tab' ) ) {
			return new WP_Error(
				'media_tab_disabled',
				__( 'Media is not enabled for this space.', 'buddynext' ),
				array( 'status' => 404 )
			);
		}

		$per_page = (int) $request->get_param( 'per_page' );
		$per_page = $per_page > 0 ? min( $per_page, 100 ) : 24;
		$page     = max( 1, (int) $request->get_param( 'page' ) );

		$feed  = buddynext_service( 'feed' );
		$total = (int) $feed->space_media_post_count( $space_id, $viewer_id );
		$rows  = $feed->space_media_rows( $space_id, $viewer_id, $per_page, ( $page - 1 ) * $per_page );

		// Prime the engine's row cache once for the whole page instead of letting
		// descriptor() fire a query per tile.
		$all_ids = array();
		foreach ( $rows as $row ) {
			foreach ( $row['media_ids'] as $mid ) {
				$all_ids[] = $mid;
			}
		}
		$repo = \BuddyNext\Media\MediaClient::repo();
		if ( $all_ids && $repo && method_exists( $repo, 'prefetch' ) ) {
			$repo->prefetch( array_values( array_unique( $all_ids ) ) );
		}

		// A picture the viewer may not see is left out whole: the descriptor of a private one still carries its title,
		// permalink and date with only the file address blank, which told a guest that it exists. Same per-picture
		// check the web Media tab makes (FeedService::space_media_page).
		$privacy = \BuddyNext\Media\MediaClient::privacy();
		$can_see = static fn( int $mid ): bool => null === $privacy || ! is_callable( array( $privacy, 'can_view' ) ) || (bool) $privacy->can_view( $mid, $viewer_id );

		$items = array();
		foreach ( $rows as $row ) {
			foreach ( $row['media_ids'] as $media_id ) {
				if ( ! $can_see( (int) $media_id ) ) {
					continue;
				}
				$descriptor = \BuddyNext\Media\MediaUrlResolver::descriptor( $media_id );

				// Null means deleted, or not visible to THIS viewer — the engine
				// owns that call. Skipping keeps a revoked attachment out of the
				// grid rather than rendering a broken tile.
				if ( null === $descriptor ) {
					continue;
				}

				$items[] = array_merge(
					$descriptor,
					array(
						'media_id'   => $media_id,
						'post_id'    => $row['post_id'],
						'user_id'    => $row['user_id'],
						'created_at' => $row['created_at'],
					)
				);
			}
		}

		return new WP_REST_Response(
			array(
				'items'       => $items,
				'page'        => $page,
				'per_page'    => $per_page,
				'total'       => $total,
				'total_pages' => $per_page > 0 ? (int) ceil( $total / $per_page ) : 0,
			),
			200
		);
	}

	/**
	 * What the web roster card shows besides the row: the member's cover, add-on
	 * fields such as Pro labels (the directory's buddynext_directory_members_primed
	 * + buddynext_rest_member_item hooks, so no add-on needs a second seam), and,
	 * for the space's owner/moderators and site admins only, joined_via_link, and the
	 * viewer's follow state (is_following, is_pending, can_follow, can_unfollow).
	 * Batched: one prime, one social-state read and one invite-link lookup per page.
	 *
	 * @param int                            $space_id  Space.
	 * @param int                            $viewer_id Viewer.
	 * @param array<int,array<string,mixed>> $items     Roster rows.
	 * @return array<int,array<string,mixed>>
	 */
	private function roster_card_fields( int $space_id, int $viewer_id, array $items ): array {
		if ( empty( $items ) ) {
			return $items;
		}

		$ids = array_map( static fn( $row ) => (int) $row['user_id'], $items );
		/** This action is documented in includes/Profile/MemberDirectoryController.php */
		do_action( 'buddynext_directory_members_primed', $ids, $viewer_id );

		$role       = $viewer_id > 0 ? (string) ( new SpaceMemberService() )->get_role( $space_id, $viewer_id ) : '';
		$manages    = SpaceRoles::can_moderate( $role, $viewer_id );
		$via_link   = $manages ? ( new SpaceInviteLinkService() )->joined_via_link_map( $space_id ) : array();
		$with_cover = function_exists( 'buddynext_user_cover_url' );
		// The viewer's follow state per member, the directory card's own answer, batched for the page.
		$social = buddynext_service( 'privacy' )->social_state_for( $viewer_id, $ids );

		foreach ( $items as &$row ) {
			$uid                 = (int) $row['user_id'];
			$row['cover_url']    = $with_cover ? buddynext_user_cover_url( $uid ) : '';
			$state               = $social[ $uid ] ?? \BuddyNext\SocialGraph\PrivacyService::NO_SOCIAL_STATE;
			$row['is_following'] = (bool) $state['is_following'];
			$row['is_pending']   = (bool) $state['is_pending'];
			$row['can_follow']   = (bool) $state['can_follow'];
			$row['can_unfollow'] = (bool) $state['can_unfollow'];
			if ( $manages ) {
				$row['joined_via_link'] = isset( $via_link[ $uid ] );
			}
			/** This filter is documented in includes/Profile/MemberDirectoryController.php */
			$row = (array) apply_filters( 'buddynext_rest_member_item', $row, $uid );
		}
		unset( $row );

		return $items;
	}

	/**
	 * GET /spaces/{id}/members — the space roster.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_space_members( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$space_id  = (int) $request->get_param( 'id' );
		$space     = ( new SpaceService() )->get( $space_id );
		$viewer_id = get_current_user_id();

		if ( null === $space ) {
			return new WP_Error(
				'space_not_found',
				__( 'Space not found.', 'buddynext' ),
				array( 'status' => 404 )
			);
		}

		// Roster gate — the canonical resolver, the SAME call the server-rendered
		// members page makes. Private and secret rosters are members-only (owner,
		// moderators, active members, site admins); a site owner re-opens them with
		// one `buddynext_space_can_view_roster` filter that moves both surfaces.
		// The gate runs BEFORE any roster row is fetched — never fetch 100k rows to
		// then refuse them. Pagination args are declared via member_pagination_args().
		if ( ! SpaceVisibility::can_view_roster( $space, $viewer_id ) ) {
			return new WP_Error(
				'forbidden',
				__( 'You do not have access to this space.', 'buddynext' ),
				array( 'status' => 403 )
			);
		}

		// Keyset pagination: the client passes the opaque `cursor` from the prior
		// response's X-BN-Next-Cursor header (absent = first page). The body stays a
		// bare members array (unchanged contract); the next cursor rides a header, so
		// a client that only reads the array is unaffected. X-WP-Total is kept for
		// clients that show a roster count. A stray legacy `page` param is ignored.
		$member_service = new SpaceMemberService();
		$per_page       = (int) $request->get_param( 'per_page' );
		$per_page       = $per_page > 0 ? min( 100, $per_page ) : 50;
		$cursor         = (string) $request->get_param( 'cursor' );

		// The web members tab's own query args: search and role. The service
		// leaves out members hidden from the viewer and held members; X-WP-Total
		// counts the same filtered set.
		$args  = array(
			'search' => (string) $request->get_param( 'search' ),
			'role'   => (string) $request->get_param( 'role' ),
		);
		$page  = $member_service->get_members_keyset( $space_id, $viewer_id, ( '' !== $cursor ? $cursor : null ), $per_page, $args );
		$total = $member_service->count_members( $space_id, $viewer_id, $args );

		$response = new WP_REST_Response( $this->roster_card_fields( $space_id, $viewer_id, $page['items'] ), 200 );
		$response->header( 'X-WP-Total', (string) $total );
		$response->header( 'X-BN-Next-Cursor', (string) ( $page['next_cursor'] ?? '' ) );

		// This route moved from offset paging to per_page + cursor like its siblings
		// (/users/{id}/followers etc.). An old app build still sending `page` would
		// otherwise get page one back forever with no signal, looping duplicate
		// appends. Emit the same Deprecation/Warning pair the sibling routes emit so
		// the stale client fails loud instead of silently (card 10284805802).
		$this->flag_deprecated_page_param( $request, $response );

		return $response;
	}

	/**
	 * Permission callback for the Space team's own routes: the Space owner, a
	 * Space moderator or a site administrator.
	 *
	 * The same rule SpaceMemberService applies when it acts (SpaceRoles::can_moderate
	 * on the member's role), asked at permission time so a client is told "permitted"
	 * only when the action would not be refused. A missing Space passes so the
	 * handler answers its own 404.
	 *
	 * @param WP_REST_Request $request Incoming request (reads the Space `id`).
	 * @param string          $code    Error code the route refuses with.
	 * @param string          $message Message the route refuses with.
	 * @return true|WP_Error
	 */
	protected function require_space_team( WP_REST_Request $request, string $code, string $message ): bool|WP_Error {
		$auth = $this->require_auth();
		if ( true !== $auth ) {
			return $auth;
		}

		$space_id = (int) $request->get_param( 'id' );
		$user_id  = get_current_user_id();
		if ( null === ( new SpaceService() )->get( $space_id )
			|| SpaceRoles::can_moderate( ( new SpaceMemberService() )->get_role( $space_id, $user_id ), $user_id ) ) {
			return true;
		}

		return new WP_Error( $code, $message, array( 'status' => 403 ) );
	}

	/**
	 * Permission callback for changing a member's Space role: the Space owner or a
	 * site administrator (SpaceMemberService::can_change_roles(), the rule
	 * change_role() applies).
	 *
	 * @param WP_REST_Request $request Incoming request (reads the Space `id`).
	 * @return true|WP_Error
	 */
	public function require_change_member_role( WP_REST_Request $request ): bool|WP_Error {
		$auth = $this->require_auth();
		if ( true !== $auth ) {
			return $auth;
		}

		if ( ( new SpaceMemberService() )->can_change_roles( (int) $request->get_param( 'id' ), get_current_user_id() ) ) {
			return true;
		}

		return new WP_Error( 'forbidden', __( 'Only the space owner can change member roles.', 'buddynext' ), array( 'status' => 403 ) );
	}

	/**
	 * Permission callback for inviting to a Space: whoever the Space's
	 * who_can_invite setting allows (SpaceMemberService::can_invite()). A missing
	 * Space passes so the handler answers its own 404.
	 *
	 * @param WP_REST_Request $request Incoming request (reads the Space `id`).
	 * @return true|WP_Error
	 */
	public function require_invite( WP_REST_Request $request ): bool|WP_Error {
		$auth = $this->require_auth();
		if ( true !== $auth ) {
			return $auth;
		}

		$space_id = (int) $request->get_param( 'id' );
		if ( null === ( new SpaceService() )->get( $space_id ) ) {
			return true;
		}

		return ( new SpaceMemberService() )->invite_refusal( $space_id, get_current_user_id() ) ?? true;
	}

	/**
	 * Permission callback for joining a Space.
	 *
	 * A member banned from the Space is refused. Otherwise joining needs the Join
	 * Spaces capability (Settings > Roles & Capabilities), except for a member
	 * holding a standing invitation or presenting an invite link, which authorise
	 * the join themselves. What only the join can know (a full or paid Space, an
	 * invite-only Space without an invitation) is answered by join_space().
	 *
	 * @param WP_REST_Request $request Incoming request (reads the Space `id` and `invite`).
	 * @return true|WP_Error
	 */
	public function require_join_space( WP_REST_Request $request ): bool|WP_Error {
		$auth = $this->require_auth();
		if ( true !== $auth ) {
			return $auth;
		}

		$space_id = (int) $request->get_param( 'id' );
		$user_id  = get_current_user_id();
		if ( null === ( new SpaceService() )->get( $space_id ) ) {
			return true;
		}

		$members = new SpaceMemberService();
		if ( $members->is_banned_from_space( $space_id, $user_id ) ) {
			return new WP_Error(
				'space_banned',
				\BuddyNext\Core\PermissionService::space_ban_message(),
				array( 'status' => 403 )
			);
		}

		if ( '' !== (string) ( $request->get_param( 'invite' ) ?? '' ) || 'invited' === $members->get_status( $space_id, $user_id ) ) {
			return true;
		}

		return $this->require_cap( 'buddynext-spaces/join', array( 'space_id' => $space_id ) );
	}

	/**
	 * Return pending join requests for a space.
	 *
	 * Only the space owner, a moderator, or a site admin may access this endpoint.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_pending_requests( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$space_id   = (int) $request->get_param( 'id' );
		$current_id = get_current_user_id();
		$space      = ( new SpaceService() )->get( $space_id );

		if ( null === $space ) {
			return new WP_Error(
				'space_not_found',
				__( 'Space not found.', 'buddynext' ),
				array( 'status' => 404 )
			);
		}

		$member_service = new SpaceMemberService();

		// Opt-in pagination: per_page bounds the query and 'total' reports the
		// full count (not the page size). Without per_page the original
		// unbounded list is returned.
		$per_page = (int) $request->get_param( 'per_page' );
		$page     = max( 1, (int) $request->get_param( 'page' ) );

		if ( $per_page > 0 ) {
			$per_page = min( 100, $per_page );
			$requests = $member_service->get_pending_requests( $space_id, $per_page, ( $page - 1 ) * $per_page );
			$total    = $member_service->count_pending_requests( $space_id );
		} else {
			$requests = $member_service->get_pending_requests( $space_id );
			$total    = count( $requests );
		}

		// Enrich each request with the requester's name + avatar so an owner can recognise
		// who is asking to join — the raw rows carry only user_id. Bounded by per_page and
		// primed in one pass (AvatarService::prime), so no per-row user lookup.
		$user_ids = array_values( array_filter( array_map( static fn( $r ) => (int) ( $r['user_id'] ?? 0 ), $requests ) ) );
		if ( ! empty( $user_ids ) ) {
			\BuddyNext\Profile\AvatarService::prime( $user_ids );
		}
		$requests = array_map(
			static function ( $r ) {
				$uid               = (int) ( $r['user_id'] ?? 0 );
				$user              = $uid ? get_userdata( $uid ) : null;
				$r['display_name'] = $user ? $user->display_name : __( 'Member', 'buddynext' );
				$r['avatar_url']   = $uid ? get_avatar_url( $uid, array( 'size' => 96 ) ) : '';
				return $r;
			},
			$requests
		);

		return new WP_REST_Response(
			array(
				'items' => $requests,
				'total' => $total,
			),
			200
		);
	}

	/**
	 * The answer to a successful join: joined, and what the member will hear.
	 *
	 * The space's alert setting for this member rides along so the confirmation
	 * can say it in words ("new posts will appear in your notifications") rather
	 * than leave a new member guessing why a space is noisy or silent.
	 *
	 * @param int $space_id Space joined.
	 * @param int $user_id  The member.
	 * @return WP_REST_Response
	 */
	private function joined_response( int $space_id, int $user_id ): WP_REST_Response {
		$pref    = ( new SpaceMemberService() )->get_notification_pref( $space_id, $user_id );
		$message = __( 'You joined this space.', 'buddynext' );
		if ( 'all' === $pref ) {
			$message = __( 'You joined. New posts here will appear in your notifications. You can change this with the bell on the space page.', 'buddynext' );
		} elseif ( 'mentions_only' === $pref ) {
			$message = __( 'You joined. You will hear from this space when someone mentions you. You can change this with the bell on the space page.', 'buddynext' );
		}

		return new WP_REST_Response(
			array(
				'joined'            => true,
				'notification_pref' => $pref,
				'message'           => $message,
			),
			200
		);
	}

	/**
	 * Join a space (or request to join for private, 403 for secret without invite).
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function join_space( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$space_id = (int) $request->get_param( 'id' );
		$user_id  = get_current_user_id();

		$space = ( new SpaceService() )->get( $space_id );

		if ( null === $space ) {
			return new WP_Error(
				'space_not_found',
				__( 'Space not found.', 'buddynext' ),
				array( 'status' => 404 )
			);
		}

		$members = new SpaceMemberService();

		// Shareable invite link: a valid token is itself the authorization to join
		// directly, skipping the space's normal approval / invite-only routing —
		// the same "invitation = authorization" principle as the standing
		// invitation below. It still does NOT bypass the ban above, onboarding, or
		// the paid-space gate (buddynext_can_join_space runs inside join()).
		$invite_token = (string) ( $request->get_param( 'invite' ) ?? '' );
		if ( '' !== $invite_token ) {
			// Already an active member — no-op, and crucially do not consume a use
			// or set a "joined via link" marker for someone who was already in.
			if ( 'active' === $members->get_status( $space_id, $user_id ) ) {
				return $this->joined_response( $space_id, $user_id );
			}

			$links = new SpaceInviteLinkService();

			$valid = $links->validate( $space_id, $invite_token );
			if ( is_wp_error( $valid ) ) {
				return $valid;
			}

			// Onboarding is required for everyone; a link never skips it. Apps hit
			// this gate too, so they cannot bypass the wizard via the token.
			if ( buddynext_service( 'onboarding' )->is_required_for( $user_id ) ) {
				return new WP_Error(
					'onboarding_incomplete',
					__( 'Please finish setting up your account before joining this space.', 'buddynext' ),
					array( 'status' => 403 )
				);
			}

			// Reserve a use atomically (the real cap gate under concurrency) before
			// the join; release it if the join is then refused. Counts DISTINCT
			// people: reserve_slot re-checks the token (so a reset takes effect at
			// once) and takes no new use for a member who already holds a slot on
			// this link (a leave+rejoin cannot burn the cap twice). Already-active
			// members returned above at the top of this branch, so this path is only
			// a genuine (re)join.
			$reserved = $links->reserve_slot( $space_id, $user_id, $invite_token );
			if ( is_wp_error( $reserved ) ) {
				return $reserved;
			}

			$result = $members->join( $space_id, $user_id );
			if ( is_wp_error( $result ) ) {
				// Only refund a use we actually took (1); a returning member (0) held
				// their existing slot, so there is nothing to give back.
				if ( 1 === $reserved ) {
					$links->refund( $space_id );
				}
				return $this->preserve_status( $result, 400 );
			}

			// Persist the per-person slot only after a successful join, so a refused
			// join leaves no phantom slot. Skip when the member already held one.
			if ( 1 === $reserved ) {
				$links->mark_slot( $space_id, $user_id );
			}
			$links->mark_joined( $space_id, $user_id );

			return $this->joined_response( $space_id, $user_id );
		}

		// A standing invitation: accepting it joins directly, regardless of the
		// space's normal join method. Without this, an invited user on a
		// request-to-join (private) space would be routed through request_join()
		// and stay 'invited' instead of becoming a member. join() promotes the
		// existing 'invited' row to 'active'.
		if ( 'invited' === $members->get_status( $space_id, $user_id ) ) {
			$result = $members->join( $space_id, $user_id );
			if ( is_wp_error( $result ) ) {
				return $this->preserve_status( $result, 400 );
			}
			return $this->joined_response( $space_id, $user_id );
		}

		// Invite-only types: require a standing invitation.
		if ( 'invite' === SpaceTypeRegistry::instance()->join_method( (string) $space['type'] ) ) {
			if ( 'invited' !== $members->get_status( $space_id, $user_id ) ) {
				return new WP_Error(
					'invite_only',
					__( 'This space is invite only. You must be invited to join.', 'buddynext' ),
					array( 'status' => 403 )
				);
			}
		}

		// Join routing is driven by the space TYPE (open=direct, private=request,
		// secret=invite) AND the per-space "Require approval to join" permission
		// option. When a direct-join (open) space has require_join_approval
		// enabled, the join is downgraded to a pending request so the owner/mod
		// must approve it — matching the Permissions panel toggle.
		$join_method = (string) SpaceTypeRegistry::instance()->join_method( (string) $space['type'] );

		if (
			'direct' === $join_method
			&& (bool) buddynext_get_space_field( $space_id, 'require_join_approval' )
		) {
			$join_method = 'request';
		}

		// Request-to-join types: submit a join request.
		if ( 'request' === $join_method ) {
			$current_status = $members->get_status( $space_id, $user_id );

			// If already an active member or has a pending request, treat as success.
			if ( 'active' === $current_status ) {
				return $this->joined_response( $space_id, $user_id );
			}

			$result = $members->request_join( $space_id, $user_id );

			if ( is_wp_error( $result ) ) {
				return $this->preserve_status( $result, 400 );
			}

			return new WP_REST_Response( array( 'requested' => true ), 200 );
		}

		// Open spaces: join directly.
		$result = $members->join( $space_id, $user_id );

		if ( is_wp_error( $result ) ) {
			return $this->preserve_status( $result, 400 );
		}

		return $this->joined_response( $space_id, $user_id );
	}

	/**
	 * Leave a space.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function leave_space( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$space_id = (int) $request->get_param( 'id' );
		$user_id  = get_current_user_id();
		$result   = ( new SpaceMemberService() )->leave( $space_id, $user_id );

		if ( is_wp_error( $result ) ) {
			return $this->preserve_status( $result, 400 );
		}

		return new WP_REST_Response(
			array(
				'left'   => true,
				'joined' => false,
			),
			200
		);
	}

	/**
	 * Cancel the current user's pending join request.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function cancel_join_request( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$space_id = (int) $request->get_param( 'id' );
		$result   = ( new SpaceMemberService() )->cancel_request( $space_id, get_current_user_id() );

		if ( is_wp_error( $result ) ) {
			return $this->preserve_status( $result, 400 );
		}

		return new WP_REST_Response( array( 'cancelled' => true ), 200 );
	}

	/**
	 * Get the space's current shareable invite link (owner/mod only).
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_invite_link( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$space_id = (int) $request->get_param( 'id' );
		$denied   = $this->invite_link_denied( $space_id );
		if ( null !== $denied ) {
			return $denied;
		}

		return new WP_REST_Response(
			array( 'invite_link' => ( new SpaceInviteLinkService() )->get( $space_id ) ),
			200
		);
	}

	/**
	 * How many existing members auto-join would add, and whether a run is queued.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_auto_join_apply( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$space_id = (int) $request['id'];
		if ( null === ( new SpaceService() )->get( $space_id ) ) {
			return new WP_Error( 'bn_space_not_found', __( 'Space not found.', 'buddynext' ), array( 'status' => 404 ) );
		}
		$backfill = new AutoJoinBackfill();
		return new WP_REST_Response(
			array(
				'enabled' => $backfill->enabled( $space_id ),
				'running' => $backfill->is_queued( $space_id ),
				'pending' => $backfill->count( $space_id ),
			)
		);
	}

	/**
	 * Add the existing members to an auto-join space: the first page now, the rest queued.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function auto_join_apply( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$space_id = (int) $request['id'];
		if ( null === ( new SpaceService() )->get( $space_id ) ) {
			return new WP_Error( 'bn_space_not_found', __( 'Space not found.', 'buddynext' ), array( 'status' => 404 ) );
		}
		$backfill = new AutoJoinBackfill();
		$added    = $backfill->start( $space_id );
		if ( is_wp_error( $added ) ) {
			return $added;
		}
		return new WP_REST_Response(
			array(
				'added'   => $added,
				'running' => $backfill->is_queued( $space_id ),
				'pending' => $backfill->count( $space_id ),
			)
		);
	}

	/**
	 * Create or reset the space's shareable invite link (owner/mod only).
	 *
	 * A reset is just another create: the old token is discarded immediately and
	 * a new one is issued with the submitted settings, and the use counter resets.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function save_invite_link( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$space_id = (int) $request->get_param( 'id' );
		$denied   = $this->invite_link_denied( $space_id );
		if ( null !== $denied ) {
			return $denied;
		}

		// A link into an archived space would be one nobody can use.
		if ( buddynext_service( 'spaces' )->is_archived( $space_id ) ) {
			return new WP_Error( 'space_archived', __( 'This space is archived and is not accepting new members.', 'buddynext' ), array( 'status' => 403 ) );
		}

		$link = ( new SpaceInviteLinkService() )->create(
			$space_id,
			get_current_user_id(),
			(string) $request->get_param( 'expires' ),
			(int) $request->get_param( 'max_uses' )
		);

		return new WP_REST_Response( array( 'invite_link' => $link ), 200 );
	}

	/**
	 * Revoke the space's shareable invite link without issuing a new one (owner/mod only).
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function revoke_invite_link( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$space_id = (int) $request->get_param( 'id' );
		$denied   = $this->invite_link_denied( $space_id );
		if ( null !== $denied ) {
			return $denied;
		}

		( new SpaceInviteLinkService() )->revoke( $space_id );

		return new WP_REST_Response( array( 'invite_link' => null ), 200 );
	}

	/**
	 * Answer every /spaces/{id}/... (and /spaces/slug/{slug}) request about a space
	 * the viewer may not know exists exactly as for an id that does not exist:
	 * 404 space_not_found.
	 *
	 * "Secret" promises a non-member cannot tell the space is there. GET
	 * /spaces/{id} and /invite-link kept that promise; 14 other routes answered
	 * 403 (or 200, or another error code) instead of 404, so secret ids could be
	 * enumerated (card 10369170447). Running here, before each route's own
	 * permission callback, closes every route at once, including ones added
	 * later and Pro's.
	 *
	 * Who still gets through: anyone SpaceVisibility::can_view_space() lets see
	 * the space (members, the owner, admins, any visible type), anyone with a
	 * membership row (an invited person knows it exists), and a request carrying
	 * a VALID invite token for this space (an invalid one must not answer
	 * differently from a missing space). Visible spaces, private ones included,
	 * keep their existing answers.
	 *
	 * @param mixed           $response Response so far (WP_Error or null).
	 * @param array           $handler  Matched route handler.
	 * @param WP_REST_Request $request  Request.
	 * @return mixed
	 */
	public static function hide_unseen_space( $response, $handler, $request ) {
		unset( $handler );
		if ( is_wp_error( $response ) || ! $request instanceof WP_REST_Request ) {
			return $response;
		}
		// Normalised: WordPress matches routes case-insensitively, so /SPACES/6
		// reaches the same handler and must reach this gate too.
		$route = \BuddyNext\Core\RestRoute::normalize( $request );
		if ( preg_match( '#^/buddynext(?:-pro)?/v1/spaces/(\d+)(?:/|$)#', $route, $m ) ) {
			$space = ( new SpaceService() )->get( (int) $m[1] );
		} elseif ( preg_match( '#^/buddynext/v1/spaces/slug/([^/]+)$#', $route, $m ) ) {
			// The slug route promises the same: a secret slug answered rest_forbidden
			// where an unknown one answered space_not_found.
			$space = self::space_from_slug_segment( $m[1] );
		} else {
			return $response;
		}
		$space_id = (int) ( $space['id'] ?? 0 );
		$viewer   = get_current_user_id();
		if ( null !== $space && (
			SpaceVisibility::can_view_space( $space, $viewer )
			|| ( $viewer > 0 && null !== ( new SpaceMemberService() )->get_status( $space_id, $viewer ) )
			|| true === ( new SpaceInviteLinkService() )->validate( $space_id, (string) $request->get_param( 'invite' ) )
			// Site moderators ban and unban in every Space, secret ones included (owner decision
			// 2026-12-03); the ban routes still apply site_ban_allowed() to the member.
			|| ( preg_match( '#^/buddynext/v1/spaces/\d+/bans(?:/\d+)?$#', $route ) && in_array( $request->get_method(), array( 'POST', 'DELETE' ), true ) && buddynext_can( $viewer, 'buddynext-moderation/suspend-user' ) )
		) ) {
			return $response;
		}
		return new WP_Error( 'space_not_found', __( 'Space not found.', 'buddynext' ), array( 'status' => 404 ) );
	}

	/**
	 * The one gate for reading, creating, resetting and revoking the invite link.
	 *
	 * The shareable link is a public, direct-join broadcast, not a targeted invite,
	 * so it is gated on managing the space (owner/mod) - the same gate as the
	 * settings panel that shows it - NOT who_can_invite. Otherwise a space set to
	 * "all members can invite" let any member mint a public join link into a
	 * private/secret space, or reset/revoke the owner's link, through the API.
	 *
	 * @param int $space_id Space.
	 * @return WP_Error|null Error to return, or null when the current user may manage it.
	 */
	private function invite_link_denied( int $space_id ): ?WP_Error {
		// Same existence gate as GET /spaces/{id}: a space the viewer cannot see
		// answers 404, never the manage-settings 403, so a secret space cannot be
		// told apart from an id that does not exist.
		$space = ( new SpaceService() )->get( $space_id );
		if ( null === $space || ! SpaceVisibility::can_view_space( $space, get_current_user_id() ) ) {
			return new WP_Error( 'space_not_found', __( 'Space not found.', 'buddynext' ), array( 'status' => 404 ) );
		}
		if ( ! buddynext_can( get_current_user_id(), 'buddynext-spaces/manage-settings', array( 'space_id' => $space_id ) ) ) {
			return new WP_Error( 'forbidden', __( 'Only the space owner or a moderator can manage the invite link.', 'buddynext' ), array( 'status' => 403 ) );
		}
		return null;
	}

	/**
	 * GET the site owner's featured spaces — the ordered ids + hydrated rows.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response
	 */
	public function get_featured_spaces( WP_REST_Request $request ): WP_REST_Response {
		unset( $request );
		return new WP_REST_Response( $this->featured_spaces_payload(), 200 );
	}

	/**
	 * Replace the featured list with a validated, ordered set (owner only).
	 *
	 * @param WP_REST_Request $request Incoming request. Body: `ids` (ordered int[]).
	 * @return WP_REST_Response
	 */
	public function save_featured_spaces( WP_REST_Request $request ): WP_REST_Response {
		$ids = array_map( 'absint', (array) $request->get_param( 'ids' ) );
		FeaturedSpaces::set_ids( $ids );
		return new WP_REST_Response( $this->featured_spaces_payload(), 200 );
	}

	/**
	 * Build the featured-spaces admin payload: the stored ids, hydrated rows in
	 * owner order (admin sees all types for management), and the cap.
	 *
	 * @return array<string,mixed>
	 */
	private function featured_spaces_payload(): array {
		$ids  = FeaturedSpaces::get_ids();
		$rows = array();

		if ( ! empty( $ids ) ) {
			$list  = ( new SpaceService() )->list_spaces(
				array(
					'include_space_ids' => $ids,
					'viewer'            => get_current_user_id(),
					'is_admin'          => true,
					'per_page'          => count( $ids ),
				)
			);
			$by_id = array();
			foreach ( $list as $row ) {
				$by_id[ (int) $row['id'] ] = $row;
			}
			foreach ( $ids as $id ) {
				if ( isset( $by_id[ $id ] ) ) {
					$r      = $by_id[ $id ];
					$rows[] = array(
						'id'           => (int) $r['id'],
						'name'         => FieldType::plain_text( (string) ( $r['name'] ?? '' ) ),
						'slug'         => (string) ( $r['slug'] ?? '' ),
						'member_count' => (int) ( $r['member_count'] ?? 0 ),
						'avatar_url'   => (string) ( $r['avatar_url'] ?? '' ),
						'type'         => (string) ( $r['type'] ?? 'open' ),
					);
				}
			}
		}

		return array(
			'ids'    => $ids,
			'spaces' => $rows,
			'limit'  => FeaturedSpaces::limit(),
		);
	}

	/**
	 * Invite a user to a space.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function invite_member( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$space_id        = (int) $request->get_param( 'id' );
		$inviter_id      = get_current_user_id();
		$invited_user_id = absint( $request->get_param( 'user_id' ) );

		// Who may invite is settled by require_invite() before anything about the invitee
		// is looked at, so a member who cannot invite learns nothing about which names exist.
		$space = ( new SpaceService() )->get( $space_id );
		if ( null === $space ) {
			return new WP_Error( 'space_not_found', __( 'Space not found.', 'buddynext' ), array( 'status' => 404 ) );
		}

		// Allow invite by @handle, username or email when no numeric user_id is supplied,
		// so the hero Invite modal can mirror the settings-panel invite form.
		if ( 0 === $invited_user_id ) {
			$identifier = sanitize_text_field( (string) ( $request->get_param( 'identifier' ) ?? '' ) );
			// The owner types what they see: the @handle on a profile, a username or an email.
			$identifier = ltrim( $identifier, '@' );
			if ( '' !== $identifier ) {
				if ( is_email( $identifier ) ) {
					return $this->invite_by_email( $space_id, $inviter_id, $identifier );
				}
				$invited_user = \BuddyNext\Profile\Handle::user_for_identifier( $identifier );
				if ( $invited_user instanceof \WP_User ) {
					$invited_user_id = (int) $invited_user->ID;
				} else {
					// Below site level an unknown name answers like every other "nothing
					// sent" outcome, so the route cannot be used to test which names exist.
					if ( ! buddynext_can( $inviter_id, 'buddynext-moderation/review-queue' ) ) {
						return $this->invite_not_sent();
					}
					return new WP_Error(
						'user_not_found',
						__( 'No member found with that @handle or email.', 'buddynext' ),
						array( 'status' => 404 )
					);
				}
			}
		}

		if ( 0 === $invited_user_id ) {
			return new WP_Error(
				'missing_user_id',
				__( 'A user_id or identifier parameter is required.', 'buddynext' ),
				array( 'status' => 400 )
			);
		}

		$result = ( new SpaceMemberService() )->invite( $space_id, $inviter_id, $invited_user_id );

		if ( is_wp_error( $result ) ) {
			if ( in_array( $result->get_error_code(), array( 'already_member', 'already_invited', 'member_not_found' ), true ) ) {
				return buddynext_can( $inviter_id, 'buddynext-moderation/review-queue' ) ? $result : $this->invite_not_sent();
			}
			if ( 'space_banned' === $result->get_error_code() ) {
				return $this->banned_invite_refusal( $result, $space_id, $inviter_id );
			}
			// 403 unless the service named its own status (staff see member_not_found as 404).
			$data = $result->get_error_data();
			$this->merge_error_data( $result, array( 'status' => is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 403 ) );
			return $result;
		}

		return new WP_REST_Response( array( 'invited' => true ), 200 );
	}

	/**
	 * Invite an email address to a space, with or without an account behind it.
	 *
	 * An email address is private in a way a @handle is not, so anyone below site-level
	 * invite management must not learn from this route whether an address has an account
	 * or a pending invite, or that other spaces hold one. The gate runs before the address
	 * is looked at, an account and a new address answer alike, every "nothing sent" outcome
	 * is one neutral answer, and the attempts are throttled per inviter.
	 *
	 * @param int    $space_id   Space ID.
	 * @param int    $inviter_id Inviting user.
	 * @param string $email      Valid email address.
	 * @return WP_REST_Response|WP_Error
	 */
	private function invite_by_email( int $space_id, int $inviter_id, string $email ): WP_REST_Response|WP_Error {
		$space = ( new SpaceService() )->get( $space_id );
		if ( null === $space ) {
			return new WP_Error( 'space_not_found', __( 'Space not found.', 'buddynext' ), array( 'status' => 404 ) );
		}

		$members = new SpaceMemberService();

		// Checked here for every address: only the account path below would otherwise refuse it.
		if ( buddynext_service( 'spaces' )->is_archived( (int) $space['id'] ) ) {
			return new WP_Error(
				'space_archived',
				__( 'This space is archived and is not accepting new members.', 'buddynext' ),
				array( 'status' => 403 )
			);
		}

		// The same gate as the Community Admin invite form, which already words these reasons.
		$site_level = buddynext_can( $inviter_id, 'buddynext-moderation/review-queue' );

		if ( ! $site_level && \BuddyNext\Core\RateLimiter::hit( 'bn_space_email_invite_' . $inviter_id, HOUR_IN_SECONDS ) > self::EMAIL_INVITES_PER_HOUR ) {
			return new WP_Error(
				'invite_rate_limited',
				__( 'You have sent a lot of invitations. Try again later.', 'buddynext' ),
				array( 'status' => 429 )
			);
		}

		$account = get_user_by( 'email', $email );
		if ( $account instanceof \WP_User ) {
			// Any standing in this space (member, invited, pending, banned) reads as one refusal.
			if ( ! $site_level && null !== $members->get_status( $space_id, (int) $account->ID ) ) {
				return $this->invite_not_sent();
			}
			$invited = $members->invite( $space_id, $inviter_id, (int) $account->ID );
			if ( is_wp_error( $invited ) ) {
				if ( ! $site_level ) {
					return $this->invite_not_sent();
				}
				if ( in_array( $invited->get_error_code(), array( 'already_member', 'already_invited' ), true ) ) {
					return $invited;
				}
				if ( 'space_banned' === $invited->get_error_code() ) {
					return $this->banned_invite_refusal( $invited, $space_id, $inviter_id );
				}
				$this->merge_error_data( $invited, array( 'status' => 403 ) );
				return $invited;
			}
			// Worded as a new address is, so the answer does not confirm the account.
			return $this->email_invite_response( 'sent', $site_level );
		}

		// No account yet: a space-linked invitation. On registration the new account is
		// dropped straight into this space (see AuthController::register), so the invite
		// link is not a dead end for people who aren't members yet.
		$created = ( new \BuddyNext\Onboarding\InviteService() )->create(
			$email,
			'',
			\BuddyNext\Onboarding\InviteService::DEFAULT_TTL_DAYS,
			$space_id,
			buddynext_can( $inviter_id, 'buddynext-community/assign-roles' )
		);

		return $this->email_invite_response( $created['status'], $site_level );
	}

	/**
	 * The one answer below site level when an invite sent nothing.
	 *
	 * @return WP_Error
	 */
	private function invite_not_sent(): WP_Error {
		return new WP_Error(
			'invite_not_sent',
			__( "This person can't be invited right now. If they already have an invitation, they can use that one.", 'buddynext' ),
			array( 'status' => 409 )
		);
	}

	/**
	 * A ban is named only to an inviter who can already read the space's ban list
	 * (GET /spaces/{id}/bans: space owner, moderator or site admin); anyone else
	 * gets the neutral refusal, so an invite cannot be used to probe bans.
	 *
	 * @param WP_Error $banned     The service's space_banned refusal.
	 * @param int      $space_id   Space ID.
	 * @param int      $inviter_id Inviting user.
	 * @return WP_Error
	 */
	private function banned_invite_refusal( WP_Error $banned, int $space_id, int $inviter_id ): WP_Error {
		return buddynext_can( $inviter_id, 'buddynext-moderate-space', array( 'space_id' => $space_id ) ) ? $banned : $this->invite_not_sent();
	}

	/**
	 * Tell the inviter what an email invite really did. Only a new invite says sent.
	 *
	 * @param string $status     InviteService::create() status.
	 * @param bool   $site_level Whether the inviter may see why nothing was sent.
	 * @return WP_REST_Response|WP_Error
	 */
	private function email_invite_response( string $status, bool $site_level ): WP_REST_Response|WP_Error {
		if ( in_array( $status, array( 'sent', 'queued' ), true ) ) {
			return new WP_REST_Response(
				array(
					'email_invited' => true,
					'message'       => __( 'Invitation sent', 'buddynext' ),
				),
				200
			);
		}

		if ( ! $site_level && in_array( $status, array( 'attached', 'already_invited', 'invited_elsewhere', 'existing_member', 'mail_failed' ), true ) ) {
			return $this->invite_not_sent();
		}

		if ( 'attached' === $status ) {
			return new WP_REST_Response(
				array(
					'email_invited' => false,
					'attached'      => true,
					'message'       => __( 'Already invited to the site, so no new email was sent. They will join this space when they accept.', 'buddynext' ),
				),
				200
			);
		}

		return match ( $status ) {
			'already_invited'   => new WP_Error(
				'already_invited',
				__( 'Already invited. This address has a pending invitation.', 'buddynext' ),
				array( 'status' => 409 )
			),
			'invited_elsewhere' => new WP_Error(
				'invited_elsewhere',
				__( 'Already invited to another space. Once they accept that invitation, you can invite them here by name.', 'buddynext' ),
				array( 'status' => 409 )
			),
			'existing_member'   => new WP_Error(
				'existing_member',
				__( 'That address already belongs to a member. Invite them by their @handle.', 'buddynext' ),
				array( 'status' => 409 )
			),
			'mail_failed'       => new WP_Error(
				'invite_not_delivered',
				__( 'The invitation could not be emailed. Try again later.', 'buddynext' ),
				array( 'status' => 502 )
			),
			default             => new WP_Error(
				'invite_failed',
				__( 'Could not send the invitation.', 'buddynext' ),
				array( 'status' => 500 )
			),
		};
	}

	/**
	 * Approve or decline several pending join requests in one call.
	 *
	 * Every user is put through the SAME SpaceMemberService method the per-member
	 * endpoints use, one at a time. That is deliberate: the permission check, the
	 * "is there actually a pending request" check and the resulting notification
	 * all live in there, and a bulk path that bypassed them to save queries would
	 * be a second, weaker set of rules for the same decision.
	 *
	 * Partial success is reported, not hidden. Between a moderator loading the
	 * page and pressing the button, a request can be withdrawn or approved by
	 * somebody else - so each id gets its own outcome and the caller is told which
	 * ones did not apply, rather than being shown a blanket success or a blanket
	 * failure for a batch that was mostly fine.
	 *
	 * @since 1.1.6
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function decide_requests_bulk( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$space_id = (int) $request->get_param( 'id' );
		$actor_id = get_current_user_id();
		$decision = (string) $request->get_param( 'decision' );

		$user_ids = array_values(
			array_unique(
				array_filter(
					array_map(
						'absint',
						(array) $request->get_param( 'user_ids' )
					)
				)
			)
		);

		if ( array() === $user_ids ) {
			return new WP_Error(
				'missing_user_id',
				__( 'At least one user_id is required.', 'buddynext' ),
				array( 'status' => 400 )
			);
		}

		// Bounded so one call cannot become an unbounded write loop. A collapsed
		// notification row is a handful of people; anything approaching this many
		// belongs in the space's own members screen.
		if ( count( $user_ids ) > self::BULK_DECISION_MAX ) {
			return new WP_Error(
				'too_many_users',
				sprintf(
					/* translators: %d: maximum number of members per bulk decision. */
					__( 'Up to %d members can be decided at once.', 'buddynext' ),
					self::BULK_DECISION_MAX
				),
				array( 'status' => 400 )
			);
		}

		if ( null === ( new SpaceService() )->get( $space_id ) ) {
			return new WP_Error(
				'space_not_found',
				__( 'Space not found.', 'buddynext' ),
				array( 'status' => 404 )
			);
		}

		$members = new SpaceMemberService();
		$done    = array();
		$failed  = array();

		foreach ( $user_ids as $user_id ) {
			$result = 'approve' === $decision
				? $members->approve_request( $space_id, $actor_id, $user_id )
				: $members->decline_request( $space_id, $actor_id, $user_id );

			if ( is_wp_error( $result ) ) {
				$failed[] = array(
					'user_id' => $user_id,
					'code'    => $result->get_error_code(),
				);
				continue;
			}

			$done[] = $user_id;
		}

		// 403 only when EVERY id was refused for permission - one moderator who
		// may not act on this space. A mixed result is a success with detail;
		// failing the whole call would throw away the approvals that did happen.
		if ( array() === $done && array() !== $failed ) {
			$first = (string) ( $failed[0]['code'] ?? '' );
			return new WP_Error(
				'' !== $first ? $first : 'bulk_decision_failed',
				'no_pending_request' === $first
					? __( 'Those join requests are no longer pending.', 'buddynext' )
					: __( 'You do not have permission to decide these requests.', 'buddynext' ),
				array(
					'status' => 'no_pending_request' === $first ? 404 : 403,
					'failed' => $failed,
				)
			);
		}

		return new WP_REST_Response(
			array(
				'decision' => $decision,
				'decided'  => $done,
				'failed'   => $failed,
			),
			200
		);
	}

	/**
	 * Approve a pending join request.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function approve_request( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$space_id = (int) $request->get_param( 'id' );
		$actor_id = get_current_user_id();
		$user_id  = absint( $request->get_param( 'user_id' ) );

		if ( 0 === $user_id ) {
			return new WP_Error(
				'missing_user_id',
				__( 'A user_id parameter is required.', 'buddynext' ),
				array( 'status' => 400 )
			);
		}

		$space = ( new SpaceService() )->get( $space_id );

		if ( null === $space ) {
			return new WP_Error(
				'space_not_found',
				__( 'Space not found.', 'buddynext' ),
				array( 'status' => 404 )
			);
		}

		$result = ( new SpaceMemberService() )->approve_request( $space_id, $actor_id, $user_id );

		if ( is_wp_error( $result ) ) {
			$status_code = 'no_pending_request' === $result->get_error_code() ? 404 : 403;
			$this->merge_error_data( $result, array( 'status' => $status_code ) );
			return $result;
		}

		return new WP_REST_Response( array( 'approved' => true ), 200 );
	}

	/**
	 * Decline a pending join request.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function decline_request( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$space_id = (int) $request->get_param( 'id' );
		$actor_id = get_current_user_id();
		$user_id  = absint( $request->get_param( 'user_id' ) );

		if ( 0 === $user_id ) {
			return new WP_Error(
				'missing_user_id',
				__( 'A user_id parameter is required.', 'buddynext' ),
				array( 'status' => 400 )
			);
		}

		$space = ( new SpaceService() )->get( $space_id );

		if ( null === $space ) {
			return new WP_Error(
				'space_not_found',
				__( 'Space not found.', 'buddynext' ),
				array( 'status' => 404 )
			);
		}

		$result = ( new SpaceMemberService() )->decline_request( $space_id, $actor_id, $user_id );

		if ( is_wp_error( $result ) ) {
			$status_code = 'no_pending_request' === $result->get_error_code() ? 404 : 403;
			$this->merge_error_data( $result, array( 'status' => $status_code ) );
			return $result;
		}

		return new WP_REST_Response( array( 'declined' => true ), 200 );
	}

	/**
	 * Change a member's role within a space.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function change_member_role( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$space_id  = (int) $request->get_param( 'id' );
		$target_id = (int) $request->get_param( 'user_id' );
		$actor_id  = get_current_user_id();
		$new_role  = sanitize_key( (string) $request->get_param( 'role' ) );

		if ( ! in_array( $new_role, array( 'moderator', 'member' ), true ) ) {
			return new WP_Error( 'invalid_role', __( 'Role must be moderator or member.', 'buddynext' ), array( 'status' => 400 ) );
		}

		$result = ( new SpaceMemberService() )->change_role( $space_id, $target_id, $new_role, $actor_id );

		if ( is_wp_error( $result ) ) {
			// Each error names its own status; 403 only when it named none.
			if ( ! isset( ( (array) $result->get_error_data() )['status'] ) ) {
				$this->merge_error_data( $result, array( 'status' => 403 ) );
			}
			return $result;
		}

		return new WP_REST_Response( array( 'role' => $new_role ), 200 );
	}

	/**
	 * Remove a member from a space (without banning).
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function remove_member( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$space_id  = (int) $request->get_param( 'id' );
		$target_id = (int) $request->get_param( 'user_id' );
		$actor_id  = get_current_user_id();

		$service = new SpaceMemberService();
		$role    = $service->get_role( $space_id, $actor_id );

		if ( ! SpaceRoles::can_moderate( $role, $actor_id ) ) {
			return new WP_Error( 'forbidden', __( 'Only owners and moderators can remove members.', 'buddynext' ), array( 'status' => 403 ) );
		}

		// Cannot remove the owner.
		$target_role = $service->get_role( $space_id, $target_id );
		if ( 'owner' === $target_role ) {
			return new WP_Error( 'cannot_remove_owner', __( 'The space owner cannot be removed.', 'buddynext' ), array( 'status' => 403 ) );
		}

		// Already gone (another moderator, or they left) is a stale row, not a failure.
		if ( null === $target_role ) {
			return new WP_Error( 'not_a_member', __( 'This person is no longer a member of this space.', 'buddynext' ), array( 'status' => 404 ) );
		}

		// A space moderator cannot remove the administrators above them.
		$outranked = ( new \BuddyNext\Core\RoleService() )->outranked_error( $target_id, $actor_id );
		if ( null !== $outranked ) {
			return $outranked;
		}

		if ( ! $service->remove( $space_id, $target_id, $actor_id ) ) {
			return new WP_Error( 'remove_failed', __( 'Could not remove the member.', 'buddynext' ), array( 'status' => 400 ) );
		}

		return new WP_REST_Response( array( 'removed' => true ), 200 );
	}

	/**
	 * Transfer space ownership to another member.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function transfer_ownership( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$space_id     = (int) $request->get_param( 'id' );
		$current_user = get_current_user_id();
		$new_owner_id = absint( $request->get_param( 'new_owner_id' ) );

		if ( 0 === $new_owner_id ) {
			return new WP_Error( 'missing_new_owner_id', __( 'A new_owner_id is required.', 'buddynext' ), array( 'status' => 400 ) );
		}

		$space = ( new SpaceService() )->get( $space_id );
		if ( null === $space ) {
			return new WP_Error( 'space_not_found', __( 'Space not found.', 'buddynext' ), array( 'status' => 404 ) );
		}

		// buddynext-own-space, not manage-space: the message already said "only the
		// space owner", and manage-space now includes moderators.
		if ( ! buddynext_service( 'permissions' )->can( $current_user, 'buddynext-own-space', array( 'space_id' => $space_id ) ) ) {
			return new WP_Error( 'forbidden', __( 'Only the space owner can transfer ownership.', 'buddynext' ), array( 'status' => 403 ) );
		}

		$member_service = new SpaceMemberService();

		// New owner must be an active member.
		if ( ! $member_service->is_member( $space_id, $new_owner_id ) ) {
			return new WP_Error( 'not_a_member', __( 'The new owner must be an active member of the space.', 'buddynext' ), array( 'status' => 422 ) );
		}

		// assign_owner() is the ownership primitive: it re-checks the capability,
		// moves bn_spaces.owner_id and the role='owner' row together, and reports
		// a real failure instead of returning a 200 over a half-applied write.
		$transferred = ( new SpaceService() )->assign_owner( $space_id, $new_owner_id, $current_user );

		if ( is_wp_error( $transferred ) ) {
			return $transferred;
		}

		return new WP_REST_Response(
			array(
				'transferred'  => true,
				'new_owner_id' => $new_owner_id,
			),
			200
		);
	}

	/**
	 * Archive a space (owner/admin). Members keep read access; new activity is
	 * refused (see the read-only guards in PostService/CommentService/join).
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function archive_space( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$space_id = (int) $request->get_param( 'id' );
		$result   = ( new SpaceService() )->archive( $space_id, get_current_user_id() );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return new WP_REST_Response( array( 'archived' => true ), 200 );
	}

	/**
	 * Restore an archived space to active (owner/admin).
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function unarchive_space( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$space_id = (int) $request->get_param( 'id' );
		$result   = ( new SpaceService() )->unarchive( $space_id, get_current_user_id() );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return new WP_REST_Response( array( 'archived' => false ), 200 );
	}

	// ── Images ──────────────────────────────────────────────────────────────

	/**
	 * Upload a space avatar (icon).
	 *
	 * Stored as organized, per-owner WebP variations in
	 * uploads/bn-space-avatars/{id}/ via ImageStorageService — no WP attachment,
	 * no orphans on replace. The resulting URL is persisted to the
	 * `bn_spaces.avatar_url` column. Only the space owner (or a site admin) may
	 * change the image.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function upload_space_avatar( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		return $this->handle_space_image_upload( $request, 'avatar' );
	}

	/**
	 * Upload a space cover image.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function upload_space_cover( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		return $this->handle_space_image_upload( $request, 'cover' );
	}

	/**
	 * Remove a space avatar (icon) — wipes the folder and clears the column.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function delete_space_avatar( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		return $this->handle_space_image_delete( $request, 'avatar' );
	}

	/**
	 * Remove a space cover image.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function delete_space_cover( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		return $this->handle_space_image_delete( $request, 'cover' );
	}

	/**
	 * Shared space avatar/cover upload logic.
	 *
	 * @param WP_REST_Request $request Incoming request (multipart, file field `image`).
	 * @param string          $kind    'avatar' | 'cover'.
	 * @return WP_REST_Response|WP_Error
	 */
	private function handle_space_image_upload( WP_REST_Request $request, string $kind ): WP_REST_Response|WP_Error {
		$space_id = (int) $request->get_param( 'id' );
		$user_id  = get_current_user_id();

		$gate = $this->require_space_manager( $space_id, $user_id );
		if ( is_wp_error( $gate ) ) {
			return $gate;
		}

		/*
		 * The WP REST API verifies the X-WP-Nonce header before this callback
		 * fires; WPCS cannot see that layer, so suppress its nonce/index checks
		 * for the $_FILES read below.
		 *
		 * phpcs:disable WordPress.Security.NonceVerification.Missing
		 * phpcs:disable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		 * phpcs:disable WordPress.Security.ValidatedSanitizedInput.MissingUnslash
		 */
		$file = isset( $_FILES['image'] ) && is_array( $_FILES['image'] ) ? $_FILES['image'] : array();
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		// phpcs:enable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		// phpcs:enable WordPress.Security.ValidatedSanitizedInput.MissingUnslash

		if ( empty( $file ) || UPLOAD_ERR_OK !== (int) ( $file['error'] ?? UPLOAD_ERR_NO_FILE ) ) {
			return new WP_Error( 'image_missing', __( 'No file uploaded or upload error.', 'buddynext' ), array( 'status' => 422 ) );
		}

		$max = ( 'cover' === $kind ) ? 5 * 1024 * 1024 : 2 * 1024 * 1024;
		if ( (int) ( $file['size'] ?? 0 ) > $max ) {
			return new WP_Error(
				'image_too_large',
				( 'cover' === $kind ) ? __( 'File must be under 5MB.', 'buddynext' ) : __( 'File must be under 2MB.', 'buddynext' ),
				array( 'status' => 422 )
			);
		}

		$name     = sanitize_file_name( (string) ( $file['name'] ?? '' ) );
		$tmp_name = (string) ( $file['tmp_name'] ?? '' );
		$check    = wp_check_filetype_and_ext( $tmp_name, $name );
		$allowed  = array( 'image/jpeg', 'image/png', 'image/webp' );
		if ( 'avatar' === $kind ) {
			$allowed[] = 'image/gif';
		}

		if ( empty( $check['type'] ) || ! in_array( $check['type'], $allowed, true ) ) {
			// The message names exactly what this kind accepts (avatars take GIF,
			// covers do not), worded as the member photo uploads word it.
			return new WP_Error(
				'image_invalid_type',
				'avatar' === $kind ? __( 'Only JPEG, PNG, GIF, or WebP images are accepted.', 'buddynext' ) : __( 'Only JPEG, PNG, or WebP images are accepted.', 'buddynext' ),
				array( 'status' => 422 )
			);
		}

		$stored = ( new \BuddyNext\Media\ImageStorageService() )->store( $tmp_name, $kind, 'space', $space_id );
		if ( is_wp_error( $stored ) ) {
			return new WP_Error( 'image_upload_failed', $stored->get_error_message(), array( 'status' => 500 ) );
		}

		$column = ( 'cover' === $kind ) ? 'cover_image_url' : 'avatar_url';
		$result = ( new SpaceService() )->update( $space_id, $user_id, array( $column => $stored ) );
		if ( is_wp_error( $result ) ) {
			$this->merge_error_data( $result, array( 'status' => 403 ) );
			return $result;
		}

		// Non-destructive framing for the cover, mirroring the member cover: the
		// image is stored uncropped and the owner pans/zooms it at render via a
		// focal point. Same clamp + shape as ProfileController::handle_cover_upload
		// so both covers behave identically. Gated already by require_space_manager
		// above - repositioning is part of managing the cover, not a new capability.
		if ( 'cover' === $kind ) {
			$this->store_space_cover_focal( $space_id );
		}

		return new WP_REST_Response( array( $column => $stored ), 200 );
	}

	/**
	 * Persist the space cover's focal point (pan X/Y + zoom) from the request.
	 *
	 * Mirrors ProfileController's member-cover focal block: writes only when the
	 * posted X/Y are both within 0..100, clamps zoom to 1..3, and stores the
	 * {x, y, zoom} array under the same meta key the member cover uses. Silent
	 * no-op when the fields are absent (a plain upload with no reposition).
	 *
	 * @param int $space_id Space whose cover was just uploaded.
	 * @return void
	 */
	private function store_space_cover_focal( int $space_id ): void {
		/*
		 * The REST nonce is verified before this callback runs; the values are validated and
		 * clamped by CoverFocal, so WPCS's $_POST sniffs do not apply to the read.
		 *
		 * phpcs:disable WordPress.Security.NonceVerification.Missing
		 * phpcs:disable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		 */
		$focal = CoverFocal::from_params( wp_unslash( $_POST ) );
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		// phpcs:enable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized

		if ( null === $focal ) {
			// A replacement picture sent without a position starts centred: the old framing was
			// chosen for the old picture and must not carry over to the new one.
			delete_space_meta( $space_id, CoverFocal::META_KEY );
			return;
		}

		update_space_meta( $space_id, CoverFocal::META_KEY, $focal );
	}

	/**
	 * POST /spaces/{id}/cover/position: save the framing of a Space cover that is already set.
	 *
	 * Same gate as uploading the cover (the Space owner or a moderator); the picture is not touched.
	 *
	 * @param WP_REST_Request $request Request carrying focal_x, focal_y and focal_zoom.
	 * @return WP_REST_Response|WP_Error
	 */
	public function set_space_cover_position( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$space_id = (int) $request->get_param( 'id' );

		$gate = $this->require_space_manager( $space_id, get_current_user_id() );
		if ( is_wp_error( $gate ) ) {
			return $gate;
		}

		$space = ( new SpaceService() )->get( $space_id );
		if ( null === $space || '' === (string) ( $space['cover_image_url'] ?? '' ) ) {
			return new WP_Error( 'cover_missing', __( 'There is no cover photo to reposition.', 'buddynext' ), array( 'status' => 409 ) );
		}

		$focal = CoverFocal::from_params( (array) $request->get_params() );
		if ( null === $focal ) {
			return new WP_Error( 'focal_invalid', __( 'That position is not valid.', 'buddynext' ), array( 'status' => 422 ) );
		}

		update_space_meta( $space_id, CoverFocal::META_KEY, $focal );

		return new WP_REST_Response(
			array(
				'focal_x'    => $focal['x'],
				'focal_y'    => $focal['y'],
				'focal_zoom' => $focal['zoom'],
			),
			200
		);
	}

	/**
	 * Shared space avatar/cover delete logic.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @param string          $kind    'avatar' | 'cover'.
	 * @return WP_REST_Response|WP_Error
	 */
	private function handle_space_image_delete( WP_REST_Request $request, string $kind ): WP_REST_Response|WP_Error {
		$space_id = (int) $request->get_param( 'id' );
		$user_id  = get_current_user_id();

		$gate = $this->require_space_manager( $space_id, $user_id );
		if ( is_wp_error( $gate ) ) {
			return $gate;
		}

		( new \BuddyNext\Media\ImageStorageService() )->delete( $kind, 'space', $space_id );

		// Drop the focal point with the cover so a future upload starts centred
		// rather than inheriting the removed image's framing (mirror of the member
		// cover cleanup in Admin\Members).
		if ( 'cover' === $kind ) {
			delete_space_meta( $space_id, CoverFocal::META_KEY );
		}

		$column = ( 'cover' === $kind ) ? 'cover_image_url' : 'avatar_url';
		$result = ( new SpaceService() )->update( $space_id, $user_id, array( $column => '' ) );
		if ( is_wp_error( $result ) ) {
			$this->merge_error_data( $result, array( 'status' => 403 ) );
			return $result;
		}

		return new WP_REST_Response( array( $column => '' ), 200 );
	}

	/**
	 * Guard: the current user must be the space owner or a site admin.
	 *
	 * @param int $space_id Space being managed.
	 * @param int $user_id  Acting user.
	 * @return true|WP_Error
	 */
	private function require_space_manager( int $space_id, int $user_id ): bool|WP_Error {
		$space = ( new SpaceService() )->get( $space_id );
		if ( null === $space ) {
			return new WP_Error( 'space_not_found', __( 'Space not found.', 'buddynext' ), array( 'status' => 404 ) );
		}
		if ( ! buddynext_service( 'permissions' )->can( $user_id, 'buddynext-manage-space', array( 'space_id' => $space_id ) ) ) {
			return new WP_Error( 'forbidden', __( 'You do not have permission to manage this space.', 'buddynext' ), array( 'status' => 403 ) );
		}
		return true;
	}
}
