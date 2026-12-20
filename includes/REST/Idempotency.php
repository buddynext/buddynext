<?php // phpcs:disable WordPress.Files.FileName.NotHyphenatedLowercase,WordPress.Files.FileName.InvalidClassFileName -- PSR-4 naming used throughout this plugin.
/**
 * Idempotency key for REST creates: a retry with the same key returns the first result.
 *
 * @package BuddyNext\REST
 */

declare( strict_types=1 );

namespace BuddyNext\REST;

use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * An app that sends a post, loses the connection and sends it again must not post it twice.
 *
 * The client sends an `Idempotency-Key` header or a `client_request_id` param (8 to 64 of
 * A-Z a-z 0-9 _ -, a UUID in practice). The first success is remembered for 24 hours per member
 * and key in a transient; a repeat gets that item back with 200 instead of a second row. A MySQL
 * named lock taken without waiting covers the create window, because wp_cache_add is not a lock
 * on a site without a persistent object cache; a repeat that arrives while the first is still
 * running gets 409 `bn_request_in_progress` and retries. No key: the create runs as before.
 * No table, column or option (MASTER-PLAN decision 5, 2026-12-20). Same shape as Jetonomy 2.2.2
 * `Jetonomy\API\Idempotency`.
 *
 * @since 1.3.5
 */
final class Idempotency {

	/** Request parameter the client may send. */
	public const PARAM = 'client_request_id';

	/** Request header the client may send; wins over the param. */
	public const HEADER = 'Idempotency-Key';

	/** Valid key shape. */
	private const PATTERN = '^[A-Za-z0-9_-]{8,64}$';

	/**
	 * Route argument definition for the key; add it to the create route's args.
	 *
	 * @return array<string, mixed>
	 */
	public static function arg(): array {
		return array(
			'type'        => 'string',
			'required'    => false,
			'pattern'     => self::PATTERN,
			'description' => __( 'Client-generated id (or the Idempotency-Key header); a repeat with the same id within 24 hours returns the first result instead of creating again.', 'buddynext' ),
		);
	}

	/**
	 * Run a create once per member and key.
	 *
	 * @param string          $scope   What is created ('post', 'comment'); keeps keys of different routes apart.
	 * @param WP_REST_Request $request The create request.
	 * @param callable        $create  Does the create; returns the route's response (201 with an `id` on success).
	 * @param callable        $replay  Given the stored id, returns the response data, or null when the item is gone.
	 * @return WP_REST_Response|WP_Error|mixed Whatever `$create` returns, the replayed item, or a 400/409 error.
	 */
	public static function run( string $scope, WP_REST_Request $request, callable $create, callable $replay ) {
		$header  = trim( (string) $request->get_header( self::HEADER ) );
		$key     = '' !== $header ? $header : (string) $request->get_param( self::PARAM );
		$user_id = get_current_user_id();
		if ( '' === $key || ! $user_id ) {
			return $create();
		}
		// The param is validated by its route arg; the header is checked here the same way.
		if ( 1 !== preg_match( '/' . self::PATTERN . '/', $key ) ) {
			return new WP_Error(
				'rest_invalid_param',
				__( 'The Idempotency-Key must be 8 to 64 letters, digits, hyphens or underscores.', 'buddynext' ),
				array( 'status' => 400 )
			);
		}

		global $wpdb;
		$hash      = md5( $scope . '|' . $user_id . '|' . $key );
		$transient = 'bn_idem_' . $hash;
		$lock      = 'bn_idem_' . md5( $wpdb->prefix . $hash );

		// Timeout 0: never wait; a busy key means the first request is still creating.
		if ( 1 !== (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			return new WP_Error(
				'bn_request_in_progress',
				__( 'This request is still being processed. Try again in a moment.', 'buddynext' ),
				array( 'status' => 409 )
			);
		}

		try {
			$done = (int) get_transient( $transient );
			if ( $done ) {
				$data = $replay( $done );
				if ( null !== $data ) {
					return new WP_REST_Response( $data, 200 );
				}
				// Deleted since: the retry is a new create.
				delete_transient( $transient );
			}

			$result = $create();
			if ( $result instanceof WP_REST_Response && 201 === $result->get_status() ) {
				$data = $result->get_data();
				$id   = is_array( $data ) ? (int) ( $data['id'] ?? 0 ) : 0;
				if ( $id ) {
					set_transient( $transient, $id, DAY_IN_SECONDS );
				}
			}

			return $result;
		} finally {
			$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		}
	}
}
