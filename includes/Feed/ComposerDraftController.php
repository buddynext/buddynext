<?php // phpcs:disable WordPress.Files.FileName.NotHyphenatedLowercase,WordPress.Files.FileName.InvalidClassFileName -- PSR-4 naming used throughout this plugin.
/**
 * Composer-draft REST controller.
 *
 * Routes (all under buddynext/v1):
 *   POST   /me/drafts — store the current user's composer draft in usermeta.
 *   GET    /me/drafts — read it back (the web composer on open, the app).
 *   DELETE /me/drafts — drop it once the post is published or discarded.
 *
 * One slot per member, shared by the web composer and the app: the latest save
 * wins, and `spaceId` says where the draft belongs (0 = the member's own feed).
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
	 * User-meta key under which the latest draft payload is stored.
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
	 * Register routes.
	 *
	 * @return void
	 */
	public function register_routes(): void {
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
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'clear' ),
					'permission_callback' => array( $this, 'require_auth' ),
				),
			)
		);
	}

	/**
	 * Persist the current user's draft.
	 *
	 * @param  WP_REST_Request $request Request object.
	 * @return WP_REST_Response
	 */
	public function save( WP_REST_Request $request ): WP_REST_Response {
		$user_id = get_current_user_id();
		$payload = (array) $request->get_param( 'payload' );

		// Only known keys are stored. Content is kept raw so the textarea can
		// re-render line breaks exactly as typed; it is sanitised when the draft
		// is published via PostController::create_post().
		$clean = array(
			'content'            => isset( $payload['content'] ) ? (string) $payload['content'] : '',
			'composerType'       => isset( $payload['composerType'] ) ? sanitize_key( (string) $payload['composerType'] ) : 'text',
			'privacy'            => isset( $payload['privacy'] ) ? sanitize_key( (string) $payload['privacy'] ) : 'public',
			'spaceId'            => isset( $payload['spaceId'] ) ? (int) $payload['spaceId'] : 0,
			'savedAt'            => isset( $payload['savedAt'] ) ? (int) $payload['savedAt'] : time() * 1000,
			'linkUrl'            => isset( $payload['linkUrl'] ) ? esc_url_raw( (string) $payload['linkUrl'], array( 'http', 'https' ) ) : '',
			'pollOptions'        => self::poll_options( $payload['pollOptions'] ?? array() ),
			'contentWarningType' => in_array( (string) ( $payload['contentWarningType'] ?? '' ), ModerationService::CONTENT_WARNING_TYPES, true ) ? (string) $payload['contentWarningType'] : '',
		);
		// A warning without a valid category is dropped, never stored half-set.
		$clean['contentWarning'] = ! empty( $payload['contentWarning'] ) && '' !== $clean['contentWarningType'];

		update_user_meta( $user_id, self::META_KEY, $clean );

		return new WP_REST_Response( array( 'saved' => true ), 200 );
	}

	/**
	 * Return the stored draft for the current user, or an empty payload.
	 *
	 * @return WP_REST_Response
	 */
	public function read(): WP_REST_Response {
		$user_id = get_current_user_id();
		$stored  = get_user_meta( $user_id, self::META_KEY, true );

		if ( ! is_array( $stored ) ) {
			$stored = array();
		}
		if ( array() !== $stored ) {
			// A draft saved before link, poll and warning were kept reads with empty ones.
			$stored += self::DEFAULTS;
		}

		return new WP_REST_Response( array( 'payload' => $stored ), 200 );
	}

	/**
	 * Clear the stored draft for the current user.
	 *
	 * @return WP_REST_Response
	 */
	public function clear(): WP_REST_Response {
		$user_id = get_current_user_id();
		delete_user_meta( $user_id, self::META_KEY );
		return new WP_REST_Response( array( 'cleared' => true ), 200 );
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
