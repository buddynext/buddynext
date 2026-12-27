<?php // phpcs:disable WordPress.Files.FileName.NotHyphenatedLowercase,WordPress.Files.FileName.InvalidClassFileName -- PSR-4 naming used throughout this plugin.
/**
 * Base REST controller.
 *
 * Shared permission helpers for buddynext/v1 controllers. Controllers extend
 * this to avoid re-declaring require_auth()/require_admin(). Each controller
 * still implements register_routes() and its own handlers.
 *
 * @package BuddyNext\REST
 */

declare( strict_types=1 );

namespace BuddyNext\REST;

use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Permission helpers shared across REST controllers.
 */
abstract class BaseRestController {

	/**
	 * Register the controller's routes. Called from REST\Router.
	 */
	abstract public function register_routes(): void;

	/**
	 * Stamp an HTTP status on a service error WITHOUT destroying one it already set.
	 *
	 * `WP_Error::add_data()` REPLACES the data array for a code — it does not merge
	 * (wp-includes/class-wp-error.php: `$this->error_data[ $code ] = $data`). So the
	 * natural-looking line
	 *
	 *     $result->add_data( array( 'status' => 400 ) );
	 *
	 * silently overwrites whatever the service decided. Services here do decide:
	 * SafeguardService returns 403 for a suspension or a blocked IP and 429 for a
	 * rate limit; SpaceMemberService returns 403 for an archived space and 404 for a
	 * missing one. Every one of those arrived at the client as a flat 400, so a
	 * caller could not tell "you are suspended" from "your input was malformed" —
	 * and a native client cannot show the right thing, or back off on a 429, without
	 * that distinction.
	 *
	 * The default applies only when the service expressed no opinion.
	 *
	 * @param WP_Error $error    The service's error.
	 * @param int      $fallback Status to apply when the service set none.
	 * @return WP_Error The same error, with a status guaranteed.
	 */
	protected function preserve_status( WP_Error $error, int $fallback ): WP_Error {
		$data = $error->get_error_data();

		if ( ! is_array( $data ) || empty( $data['status'] ) ) {
			$error->add_data( array( 'status' => $fallback ) );
		}

		return $error;
	}

	/**
	 * Set keys on a service error's data while keeping the ones it already has.
	 *
	 * WP_Error::add_data() replaces the array (see preserve_status()), which dropped keys a
	 * filter had attached, such as Pro's upgrade_url on a plan-limit refusal.
	 *
	 * @param WP_Error            $error The service's error.
	 * @param array<string,mixed> $data  Keys to set; they win over existing ones.
	 * @return WP_Error The same error.
	 */
	protected function merge_error_data( WP_Error $error, array $data ): WP_Error {
		$existing = $error->get_error_data();
		$error->add_data( array_merge( is_array( $existing ) ? $existing : array(), $data ) );

		return $error;
	}

	/**
	 * Params WordPress itself may add to any request.
	 *
	 * These are never application data, so a strict handler must let them through
	 * or every request carrying one would be refused.
	 *
	 * @since 1.1.6
	 *
	 * @var string[]
	 */
	protected const RESERVED_PARAMS = array(
		'_locale',
		'_fields',
		'_embed',
		'_envelope',
		'_method',
		'_jsonp',
		'_wpnonce',
		'context',
	);

	/**
	 * Refuse a write whose body carries keys the endpoint does not understand.
	 *
	 * WordPress ignores undeclared params rather than rejecting them, so a caller
	 * that sent the wrong shape got 200 and an empty result set: PUT /me/profile
	 * with {"fields":{...}} answered {"saved":true,"errors":[]} and persisted
	 * nothing, and PUT /profile-fields/{id} accepted five attributes it then threw
	 * away. Silence is the worst answer a write can give — the caller has no way
	 * to tell "saved" from "understood nothing you sent".
	 *
	 * All-or-nothing: this runs BEFORE any persistence, so a request naming one
	 * bad key changes nothing at all. A partly-applied write would leave the
	 * record in a state neither side asked for and make a corrected retry unsafe.
	 *
	 * The allowlist is DERIVED from the route's own registered args, so declaring
	 * an arg is the only thing needed to accept it — there is no second list to
	 * drift. Endpoints whose accepted keys are dynamic (profile fields are owner
	 * -defined) pass them in $extra_allowed.
	 *
	 * Only the BODY is inspected. Query params on a write are transport (nonces,
	 * cache-busters, whatever a proxy appends) and are not the payload contract.
	 *
	 * @since 1.1.6
	 *
	 * @param WP_REST_Request   $request       Incoming request.
	 * @param array<int,string> $extra_allowed Additional accepted top-level keys.
	 * @return WP_Error|null Error when unknown keys are present, null when clean.
	 */
	protected function reject_unknown_body_params( WP_REST_Request $request, array $extra_allowed = array() ): ?WP_Error {
		$json = $request->get_json_params();
		$body = is_array( $json ) && ! empty( $json ) ? $json : (array) $request->get_body_params();

		if ( empty( $body ) ) {
			return null;
		}

		$attributes = $request->get_attributes();
		$allowed    = array_merge(
			array_keys( (array) ( $attributes['args'] ?? array() ) ),
			$extra_allowed,
			self::RESERVED_PARAMS
		);

		$unknown = array_values( array_diff( array_keys( $body ), $allowed ) );

		if ( empty( $unknown ) ) {
			return null;
		}

		return new WP_Error(
			'bn_unknown_params',
			sprintf(
				/* translators: %s: comma-separated list of unrecognised parameter names. */
				__( 'Unrecognised parameters: %s. Nothing was saved.', 'buddynext' ),
				implode( ', ', $unknown )
			),
			array(
				'status' => 400,
				'params' => $unknown,
			)
		);
	}

	/**
	 * Require an authenticated user.
	 *
	 * @return true|WP_Error
	 */
	public function require_auth(): bool|WP_Error {
		if ( ! is_user_logged_in() ) {
			return new WP_Error(
				'rest_not_logged_in',
				__( 'You must be logged in.', 'buddynext' ),
				array( 'status' => 401 )
			);
		}

		return true;
	}

	/**
	 * Require a logged-in member who may engage with content: react, share,
	 * bookmark, vote in a poll.
	 *
	 * The post card hides those controls from a member without
	 * buddynext-feed/interact; this is the same rule on the server, so an owner
	 * who raises it on Roles & Capabilities gets a read-only community in the
	 * app and the API too, not only in the page.
	 *
	 * @return true|WP_Error
	 */
	public function require_interact(): bool|WP_Error {
		return $this->require_auth_cap( 'buddynext-feed/interact' );
	}

	/**
	 * Require a logged-in member who holds a BuddyNext capability.
	 *
	 * The one shape behind every owner-configurable "may this member do it" route
	 * gate ({@see self::require_interact()} is this with the interact capability).
	 * A route that asks it in its permission_callback tells an app or an AI
	 * assistant the same answer the action gives, instead of passing here and
	 * refusing in the handler.
	 *
	 * @param string               $capability Capability slug (e.g. 'buddynext-connections/follow').
	 * @param array<string, mixed> $context    Optional context (e.g. space_id) for contextual caps.
	 * @return true|WP_Error
	 */
	protected function require_auth_cap( string $capability, array $context = array() ): bool|WP_Error {
		$auth = $this->require_auth();

		return true === $auth ? $this->require_cap( $capability, $context ) : $auth;
	}

	/**
	 * A service's refusal as a permission answer.
	 *
	 * A 401 or 403 is the member being told "not you", so it is the route's
	 * permission answer, unchanged (code and message; an error that names no
	 * status is a 403, as the handlers answer it). Anything else (null, a 404
	 * for a missing or hidden item) passes, and the handler answers it itself: a
	 * permission check never turns a 404 into a 403.
	 *
	 * @param WP_Error|null $refusal What the service would answer.
	 * @return true|WP_Error
	 */
	protected function permission_refusal( ?WP_Error $refusal ): bool|WP_Error {
		if ( null === $refusal ) {
			return true;
		}

		$data   = $refusal->get_error_data();
		$status = is_array( $data ) && ! empty( $data['status'] ) ? (int) $data['status'] : 403;
		if ( ! in_array( $status, array( 401, 403 ), true ) ) {
			return true;
		}
		if ( ! is_array( $data ) || empty( $data['status'] ) ) {
			$refusal->add_data( array( 'status' => 403 ) );
		}

		return $refusal;
	}

	/**
	 * Require a user who can manage the community.
	 *
	 * @return true|WP_Error
	 */
	public function require_admin(): bool|WP_Error {
		if ( ! current_user_can( 'manage_options' ) ) {
			return new WP_Error(
				'rest_forbidden',
				__( 'You do not have permission to do that.', 'buddynext' ),
				array( 'status' => current_user_can( 'read' ) ? 403 : 401 )
			);
		}

		return true;
	}

	/**
	 * Moderation abilities that qualify a member to reach the moderation surface.
	 *
	 * Holding ANY one clears the coarse route gate ({@see self::require_moderator()}
	 * and {@see \BuddyNext\Moderation\ModerationController::moderates_site()}). The
	 * SERVICE mutator then re-checks the SPECIFIC ability for the action taken
	 * (issue_strike -> issue-strike, suspend -> suspend-user, dismiss -> dismiss),
	 * so this coarse gate never widens what an ability authorises — it only stops
	 * the route from refusing a member the Roles & Capabilities system has granted.
	 * Before this, the guards read RoleService::can_moderate_site() directly, which
	 * no ability grant or regrade could reach, so a member granted (or a moderator
	 * regraded on) an ability saw the queue's buttons and every click 403'd
	 * (card 10264294189).
	 *
	 * @var string[]
	 */
	protected const MODERATION_ABILITIES = array(
		'buddynext-moderation/review-queue',
		'buddynext-moderation/issue-strike',
		'buddynext-moderation/suspend-user',
		'buddynext-moderation/dismiss',
	);

	/**
	 * Whether a user holds any moderation ability (the coarse moderation gate).
	 *
	 * Routed through buddynext_can() — the canonical 4-layer permission entry
	 * point (manage_options bypass, role map, per-user grant, buddynext_user_can
	 * filter) — so a WordPress admin, a community moderator (role map), and a
	 * member granted a single ability all pass, exactly as the queue UI decides
	 * which buttons to render. See {@see self::MODERATION_ABILITIES}.
	 *
	 * @param int $user_id User to check (0 = never a moderator).
	 * @return bool
	 */
	protected function holds_moderation_authority( int $user_id ): bool {
		if ( $user_id <= 0 || ! function_exists( 'buddynext_can' ) ) {
			return false;
		}

		foreach ( self::MODERATION_ABILITIES as $ability ) {
			if ( buddynext_can( $user_id, $ability ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Require a community moderator (site managers, community moderators, or a
	 * member granted a moderation ability).
	 *
	 * The coarse route gate: it admits anyone holding a moderation ability
	 * ({@see self::holds_moderation_authority()}); the handler's service call then
	 * enforces the precise per-action ability. A member with no moderation ability
	 * at all is refused here (403), never reaching a handler that would otherwise
	 * return the service's status-less WP_Error as a 500.
	 *
	 * @return true|WP_Error
	 */
	public function require_moderator(): bool|WP_Error {
		if ( $this->holds_moderation_authority( get_current_user_id() ) ) {
			return true;
		}

		return new WP_Error(
			'rest_forbidden',
			__( 'You do not have permission to do that.', 'buddynext' ),
			array( 'status' => current_user_can( 'read' ) ? 403 : 401 )
		);
	}

	/**
	 * Require the current user to hold a BuddyNext capability (role map).
	 *
	 * Resolves through buddynext_can() so the Roles & Capabilities admin tab
	 * actually governs the action. Site admins (manage_options) always pass.
	 * Call at the top of a handler — login is assumed already enforced by the
	 * route's permission_callback (require_auth).
	 *
	 * @param string               $capability Capability slug (e.g. 'buddynext-feed/create-post').
	 * @param array<string, mixed> $context    Optional context (e.g. space_id) for contextual caps.
	 * @return true|WP_Error
	 */
	protected function require_cap( string $capability, array $context = array() ): bool|WP_Error {
		$user_id = get_current_user_id();

		if ( buddynext_can( $user_id, $capability, $context ) ) {
			return true;
		}

		return \BuddyNext\Core\PermissionService::denied_error( $user_id, $capability, $context );
	}

	/**
	 * Hydrate a page of member IDs into enriched member cards when the caller asks
	 * for it via expand=members.
	 *
	 * Lets a social-graph list endpoint (followers / following / connections /
	 * mutual) return the same enriched member objects the /members directory does,
	 * in ONE batched request, so a client never has to fetch one profile per row.
	 * Returns null when expansion was not requested, so the endpoint keeps its
	 * ids-only default and existing consumers are unaffected.
	 *
	 * @param WP_REST_Request $request   Incoming request (reads the `expand` param).
	 * @param int[]           $ids       Member IDs for this page, in output order.
	 * @param int             $viewer_id Current viewer (0 = logged out).
	 * @return array<int, array<string, mixed>>|null Enriched members, or null when not expanded.
	 */
	protected function maybe_expand_members( WP_REST_Request $request, array $ids, int $viewer_id ): ?array {
		$expand = $request->get_param( 'expand' );
		$tokens = is_string( $expand ) ? array_map( 'trim', explode( ',', $expand ) ) : array();
		if ( ! in_array( 'members', $tokens, true ) ) {
			return null;
		}
		return ( new \BuddyNext\Profile\MemberDirectoryController() )->hydrate_members( $ids, $viewer_id );
	}

	/**
	 * Whether the post behind an engagement target is hidden from the current viewer.
	 *
	 * Resolves an (object_type, object_id) engagement target to its owning post and
	 * asks {@see \BuddyNext\Feed\PostService::visibility_error()} — the one gate
	 * every surface reads. An unavailable service container is treated as visible,
	 * because a controller that cannot resolve the service must not start refusing
	 * traffic it used to serve. But an object type the gate does NOT govern is
	 * treated as HIDDEN: we cannot prove such a target is public, so a new
	 * reactable/commentable object added without teaching PostService::resolve_post_id
	 * about it fails safe rather than silently skipping post-privacy. A governed type
	 * that simply resolves to no post (a bogus id, a deleted comment) carries no data
	 * and stays visible.
	 *
	 * It lives here because both copies that existed before were on the READ
	 * endpoints of two controllers, and the write endpoints of five went without.
	 * A shared helper on the base is what makes "did this handler check?" a
	 * question with one answer instead of five.
	 *
	 * @since 1.1.6
	 *
	 * @param string $object_type Engagement object type ('post', 'comment', …).
	 * @param int    $object_id   Engagement object ID.
	 * @return bool True when the owning post is not viewable by the current user.
	 */
	protected function is_post_hidden_from_viewer( string $object_type, int $object_id ): bool {
		if ( ! function_exists( 'buddynext_service' ) ) {
			return false;
		}

		$posts = buddynext_service( 'post_service' );
		if ( ! $posts instanceof \BuddyNext\Feed\PostService ) {
			return false;
		}

		// A type the post-privacy gate does not govern is hidden by default —
		// fail safe so a future engageable object cannot skip the gate silently.
		if ( ! $posts->governs_engagement_type( $object_type ) ) {
			return true;
		}

		$post_id = $posts->resolve_post_id( $object_type, $object_id );
		if ( $post_id <= 0 ) {
			return false;
		}

		return $posts->visibility_error( $post_id, get_current_user_id() ) instanceof WP_Error;
	}

	/**
	 * Refuse an engagement write whose target the viewer cannot see.
	 *
	 * The write-side counterpart of {@see self::is_post_hidden_from_viewer()}:
	 * every create/toggle handler asks this one question and returns what it gets.
	 * 404 rather than 403 — the read gates hide a hidden post's existence, and a
	 * write endpoint that answers 403 hands back the fact the read endpoint just
	 * withheld.
	 *
	 * @since 1.1.6
	 *
	 * @param string $object_type Engagement object type.
	 * @param int    $object_id   Engagement object ID.
	 * @return WP_Error|null Error to return, or null when the write may proceed.
	 */
	protected function engagement_target_error( string $object_type, int $object_id ): ?WP_Error {
		// An id of 0 names no post. It is not "hidden", so it used to pass and a
		// bookmark or share of nothing was stored.
		if ( $object_id > 0 && ! $this->is_post_hidden_from_viewer( $object_type, $object_id ) && $this->post_takes_engagement( $object_type, $object_id ) ) {
			return $this->space_ban_error( $object_type, $object_id );
		}

		return new WP_Error(
			'post_not_found',
			__( 'Post not found.', 'buddynext' ),
			array( 'status' => 404 )
		);
	}

	/**
	 * Whether the post behind an engagement target is published.
	 *
	 * Seeing a post and taking part in it are different questions. Its author and
	 * site admins may still open a draft, a held post or (admins only) one a
	 * moderator removed, but nobody comments, reacts, votes, shares or bookmarks
	 * any of them: a removed post must stay closed, and an unpublished one has no
	 * audience yet.
	 *
	 * @param string $object_type Engagement object type.
	 * @param int    $object_id   Engagement object ID.
	 * @return bool False when the owning post exists and is not published.
	 */
	private function post_takes_engagement( string $object_type, int $object_id ): bool {
		$posts = function_exists( 'buddynext_service' ) ? buddynext_service( 'post_service' ) : null;
		if ( ! $posts instanceof \BuddyNext\Feed\PostService ) {
			return true;
		}

		$post = $posts->get( $posts->resolve_post_id( $object_type, $object_id ) );
		if ( null === $post ) {
			return true;
		}

		return ! empty( \BuddyNext\Feed\PostService::STATUSES[ (string) ( $post['status'] ?? '' ) ]['readable'] );
	}

	/**
	 * Refuse an engagement write from a member banned from the post's space, or blocked by its author.
	 *
	 * A ban keeps an open space readable (the post is not hidden) but ends taking
	 * part in it: no comment, reaction, share, vote or bookmark. Read gates stay in
	 * visibility_error(); this is write-only on purpose. The same goes for a block:
	 * whoever runs the space can read the post past it, not take part in it.
	 *
	 * @param string $object_type Engagement object type ('post', 'comment', …).
	 * @param int    $object_id   Engagement object ID.
	 * @return WP_Error|null 403 when the viewer may read the post but not take part in it.
	 */
	protected function space_ban_error( string $object_type, int $object_id ): ?WP_Error {
		$posts = function_exists( 'buddynext_service' ) ? buddynext_service( 'post_service' ) : null;
		if ( ! $posts instanceof \BuddyNext\Feed\PostService ) {
			return null;
		}

		$post     = $posts->get( $posts->resolve_post_id( $object_type, $object_id ) );
		$space_id = (int) ( $post['space_id'] ?? 0 );
		if ( $space_id <= 0 ) {
			return null;
		}
		if ( buddynext_service( 'privacy' )->is_hidden_from( (int) $post['user_id'], get_current_user_id() ) ) {
			return new WP_Error( 'forbidden', __( 'You cannot interact with this content.', 'buddynext' ), array( 'status' => 403 ) );
		}
		if ( ! buddynext_service( 'permissions' )->is_space_banned( get_current_user_id(), $space_id ) ) {
			return null;
		}

		return new WP_Error(
			'space_banned',
			__( 'You can no longer take part in this space.', 'buddynext' ),
			array( 'status' => 403 )
		);
	}

	/**
	 * Flag a `page` param on a keyset (cursor) route as deprecated, loudly.
	 *
	 * The followers / following / connections lists moved from offset paging to
	 * per_page + cursor. `page` is no longer read, but an old app build that still
	 * sends it would otherwise get page one back for every value and loop forever on
	 * the first cursor page with no signal that anything is wrong. So a request that
	 * carries `page` gets a standard Deprecation + Warning header pair, so the old
	 * client fails loud instead of looping silently. The route deliberately does NOT
	 * register `page`, so this is the only place it is acknowledged (card 10284805802).
	 *
	 * Headers only, never the body: a key added to a bare JSON list turns it into an
	 * object and breaks every Array.isArray client (card 10624535707).
	 *
	 * @param WP_REST_Request  $request  Incoming request.
	 * @param WP_REST_Response $response Response to stamp with headers; its data is untouched.
	 * @return void
	 */
	protected function flag_deprecated_page_param( WP_REST_Request $request, WP_REST_Response $response ): void {
		$page = $request->get_param( 'page' );
		if ( null === $page || '' === (string) $page ) {
			return;
		}

		$message = __( 'The "page" parameter is no longer supported on this route. Use "per_page" with the "cursor" from a prior response\'s next_cursor.', 'buddynext' );

		// RFC 8594 Deprecation + RFC 7234 Warning, so a native HTTP client sees it in
		// the headers without parsing the body.
		$response->header( 'Deprecation', 'true' );
		$response->header( 'Warning', '299 - "' . str_replace( '"', "'", $message ) . '"' );
	}
}
