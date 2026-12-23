<?php // phpcs:disable WordPress.Files.FileName.NotHyphenatedLowercase,WordPress.Files.FileName.InvalidClassFileName -- PSR-4 naming used throughout this plugin.
/**
 * Composer-draft REST controller.
 *
 * Routes (all under buddynext/v1):
 *   POST   /me/drafts — store the current user's composer draft in usermeta.
 *   GET    /me/drafts — read it back (the web composer on open, the app).
 *   DELETE /me/drafts — drop it once the post is published or discarded.
 *
 * One draft per place, shared by the web composer and the app: `spaceId` says where
 * a draft belongs (0 = the member's own feed), and saving or posting in one place
 * never touches a draft in another. GET and DELETE take `space_id`; without it they
 * act on the draft saved last.
 * Clients keep a local copy only as an offline buffer. The payload carries the
 * text plus the parts of a post a member builds by hand: a link, poll options
 * and a content warning. A draft stored before those keys existed reads back
 * with their empty defaults.
 *
 * @package BuddyNext\Feed
 * @since   1.5.0
 */

declare( strict_types=1 );

namespace BuddyNext\Feed;

use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;
use BuddyNext\Moderation\ModerationService;
use BuddyNext\REST\BaseRestController;

/**
 * Stores composer drafts on usermeta so they can sync across the viewer's devices.
 */
class ComposerDraftController extends BaseRestController {

	/**
	 * User-meta key holding the drafts, keyed by space id, the last saved at the end.
	 * Before 1.3.5 it held one bare payload; all() reads both.
	 */
	private const META_KEY = 'bn_composer_draft';

	/**
	 * Keys added in 1.3.5, and their empty values for older drafts.
	 */
	private const DEFAULTS = array(
		'linkUrl'            => '',
		'pollOptions'        => array(),
		'contentWarning'     => false,
		'contentWarningType' => '',
	);

	/**
	 * Most poll options a post can carry (PostService enforces the same on publish).
	 */
	private const MAX_POLL_OPTIONS = 5;

	/**
	 * Most drafts kept per member.
	 * shortcut: the oldest goes when a member has unfinished posts in more places than this; raise it if that happens.
	 */
	private const MAX_DRAFTS = 50;

	/**
	 * Register routes.
	 *
	 * @return void
	 */
	public function register_routes(): void {
		$place = array(
			'space_id' => array(
				'type'        => 'integer',
				'minimum'     => 0,
				'description' => 'Where the draft belongs: a space id, or 0 for the member\'s own feed. Omit for the draft saved last.',
			),
		);
		register_rest_route(
			'buddynext/v1',
			'/me/drafts',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'save' ),
					'permission_callback' => array( $this, 'require_auth' ),
					'args'                => array(
						'payload' => array(
							'required' => true,
							'type'     => 'object',
						),
					),
				),
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'read' ),
					'permission_callback' => array( $this, 'require_auth' ),
					'args'                => $place,
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'clear' ),
					'permission_callback' => array( $this, 'require_auth' ),
					'args'                => $place,
				),
			)
		);
	}

	/**
	 * Persist the current user's draft.
	 *
	 * @param  WP_REST_Request $request Request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public function save( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$user_id = get_current_user_id();
		$payload = (array) $request->get_param( 'payload' );

		// Only known keys are stored. Content is kept raw so the textarea can
		// re-render line breaks exactly as typed; it is sanitised when the draft
		// is published via PostController::create_post().
		$clean = array(
			'content'            => isset( $payload['content'] ) ? (string) $payload['content'] : '',
			'composerType'       => isset( $payload['composerType'] ) ? sanitize_key( (string) $payload['composerType'] ) : 'text',
			'privacy'            => isset( $payload['privacy'] ) ? sanitize_key( (string) $payload['privacy'] ) : 'public',
			'spaceId'            => absint( $payload['spaceId'] ?? 0 ),
			'savedAt'            => isset( $payload['savedAt'] ) ? (int) $payload['savedAt'] : time() * 1000,
			'linkUrl'            => isset( $payload['linkUrl'] ) ? esc_url_raw( (string) $payload['linkUrl'], array( 'http', 'https' ) ) : '',
			'pollOptions'        => self::poll_options( $payload['pollOptions'] ?? array() ),
			'contentWarningType' => in_array( (string) ( $payload['contentWarningType'] ?? '' ), ModerationService::CONTENT_WARNING_TYPES, true ) ? (string) $payload['contentWarningType'] : '',
		);
		// A warning without a valid category is dropped, never stored half-set.
		$clean['contentWarning'] = ! empty( $payload['contentWarning'] ) && '' !== $clean['contentWarningType'];

		$saved = self::change(
			$user_id,
			static function ( array $drafts ) use ( $clean ): array {
				unset( $drafts[ $clean['spaceId'] ] ); // Added again below, so the last saved stays last.
				$drafts[ $clean['spaceId'] ] = $clean;
				return array_slice( $drafts, -self::MAX_DRAFTS, null, true );
			}
		);

		return $saved ? new WP_REST_Response( array( 'saved' => true ), 200 ) : self::busy();
	}

	/**
	 * Return the current user's draft for a place, or an empty payload.
	 *
	 * @param  WP_REST_Request $request Request object.
	 * @return WP_REST_Response
	 */
	public function read( WP_REST_Request $request ): WP_REST_Response {
		$drafts = self::all( get_current_user_id() );
		$draft  = $drafts[ self::place( $request, $drafts ) ] ?? array();
		if ( array() !== $draft ) {
			// A draft saved before link, poll and warning were kept reads with empty ones.
			$draft += self::DEFAULTS;
		}

		return new WP_REST_Response( array( 'payload' => $draft ), 200 );
	}

	/**
	 * Clear the current user's draft for a place.
	 *
	 * @param  WP_REST_Request $request Request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public function clear( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$cleared = self::change(
			get_current_user_id(),
			static function ( array $drafts ) use ( $request ): array {
				unset( $drafts[ self::place( $request, $drafts ) ] );
				return $drafts;
			}
		);
		return $cleared ? new WP_REST_Response( array( 'cleared' => true ), 200 ) : self::busy();
	}

	/**
	 * The place a request names, or the place of the draft saved last.
	 *
	 * @param  WP_REST_Request   $request Request object.
	 * @param  array<int, array> $drafts  The member's drafts.
	 * @return int
	 */
	private static function place( WP_REST_Request $request, array $drafts ): int {
		return (int) ( $request->get_param( 'space_id' ) ?? array_key_last( $drafts ) );
	}

	/**
	 * A member's drafts, keyed by space id.
	 *
	 * @param  int $user_id Member.
	 * @return array<int, array>
	 */
	private static function all( int $user_id ): array {
		$stored = get_user_meta( $user_id, self::META_KEY, true );
		if ( ! is_array( $stored ) ) {
			return array();
		}
		return isset( $stored['content'] ) ? array( absint( $stored['spaceId'] ?? 0 ) => $stored ) : $stored;
	}

	/**
	 * Change a member's drafts, one request at a time.
	 *
	 * All places share one row, so two requests at once (a draft moving to another place, two
	 * devices) would each write back a list without the other's draft.
	 *
	 * @param  int      $user_id Member.
	 * @param  callable $edit    Gets the drafts keyed by space id; returns the new list.
	 * @return bool False when another request kept the row busy; nothing was changed.
	 */
	private static function change( int $user_id, callable $edit ): bool {
		global $wpdb;
		$lock = $wpdb->prefix . 'bn_draft_' . $user_id;
		if ( 1 !== (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', $lock ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- A lock, not data.
			return false;
		}
		try {
			wp_cache_delete( $user_id, 'user_meta' ); // Another request may have written since this one read it.
			$drafts = $edit( self::all( $user_id ) );
			if ( array() === $drafts ) {
				delete_user_meta( $user_id, self::META_KEY );
			} else {
				// Slashed because WordPress strips one level, which ate a backslash of every draft at each save.
				update_user_meta( $user_id, self::META_KEY, wp_slash( $drafts ) );
			}
			return true;
		} finally {
			$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- A lock, not data.
		}
	}

	/**
	 * The answer when the drafts stayed busy: the client keeps its own copy and tries again.
	 *
	 * @return WP_Error
	 */
	private static function busy(): WP_Error {
		return new WP_Error( 'bn_draft_busy', __( 'Your draft could not be saved right now. Please try again.', 'buddynext' ), array( 'status' => 503 ) );
	}

	/**
	 * Clean poll option labels: plain text, blanks dropped, at most five, each
	 * cut to the 120 characters the composer field allows.
	 *
	 * @param  mixed $raw Raw pollOptions value.
	 * @return string[]
	 */
	private static function poll_options( mixed $raw ): array {
		$out = array();
		foreach ( is_array( $raw ) ? $raw : array() as $label ) {
			$label = is_scalar( $label ) ? mb_substr( sanitize_text_field( (string) $label ), 0, 120 ) : '';
			if ( '' !== $label ) {
				$out[] = $label;
			}
		}
		return array_slice( $out, 0, self::MAX_POLL_OPTIONS );
	}
}
