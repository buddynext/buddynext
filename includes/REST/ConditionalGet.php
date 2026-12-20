<?php
/**
 * ETag and If-None-Match for read routes the apps poll.
 *
 * @package BuddyNext
 */

declare( strict_types=1 );

namespace BuddyNext\REST;

use WP_REST_Request;
use WP_REST_Response;

defined( 'ABSPATH' ) || exit;

/**
 * The tag is a hash of the final response body, so nothing is stored and nothing has to be
 * bumped on write: the server still builds the answer, and a matching If-None-Match turns it
 * into a 304 with no body, which is what saves the app's data and battery.
 *
 * A route opts in with `ConditionalGet::FLAG => true` in its register_rest_route() endpoint
 * array; core keeps that key on the handler it passes to rest_request_after_callbacks.
 */
final class ConditionalGet {

	/**
	 * Endpoint key that opts a GET route in.
	 */
	public const FLAG = 'buddynext_etag';

	/**
	 * Keys that change on every read (the server clock); left out of the hash at any depth,
	 * or no read would ever match.
	 *
	 * @var string[]
	 */
	private const VOLATILE = array( 'server_utc' );

	/**
	 * Hook the opted-in routes.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_filter( 'rest_request_after_callbacks', array( self::class, 'after_callbacks' ), 10, 3 );
	}

	/**
	 * Tag a successful GET of an opted-in route.
	 *
	 * @param mixed           $response Callback result.
	 * @param array           $handler  Matched endpoint.
	 * @param WP_REST_Request $request  Request.
	 * @return mixed
	 */
	public static function after_callbacks( $response, $handler, $request ) {
		if ( empty( $handler[ self::FLAG ] ) || ! $request instanceof WP_REST_Request || 'GET' !== $request->get_method() || is_wp_error( $response ) ) {
			return $response;
		}
		$response = rest_ensure_response( $response );

		return 200 === $response->get_status() ? self::respond( $request, $response ) : $response;
	}

	/**
	 * Set ETag and private revalidation; turn a matching If-None-Match into a bodiless 304.
	 *
	 * @param WP_REST_Request  $request  Request.
	 * @param WP_REST_Response $response A 200 response.
	 * @return WP_REST_Response
	 */
	public static function respond( WP_REST_Request $request, WP_REST_Response $response ): WP_REST_Response {
		$etag = '"' . md5( (string) wp_json_encode( self::without_volatile( $response->get_data() ) ) ) . '"';

		// A proxy that compresses weakens the tag to W/"..."; compare without the prefix.
		$client_tag = trim( (string) preg_replace( '/^\s*W\//i', '', (string) $request->get_header( 'If-None-Match' ) ) );
		if ( $client_tag === $etag ) {
			$response->set_status( 304 );
			$response->set_data( null );
		}
		$response->header( 'ETag', $etag );
		// Bodies are per viewer: keep them out of shared caches and revalidate on every read.
		$response->header( 'Cache-Control', 'private, no-cache' );

		return $response;
	}

	/**
	 * The body minus the volatile keys.
	 *
	 * @param mixed $data Response data.
	 * @return mixed
	 */
	private static function without_volatile( $data ) {
		if ( ! is_array( $data ) ) {
			return $data;
		}
		foreach ( $data as $key => $value ) {
			if ( in_array( $key, self::VOLATILE, true ) ) {
				unset( $data[ $key ] );
			} elseif ( is_array( $value ) ) {
				$data[ $key ] = self::without_volatile( $value );
			}
		}

		return $data;
	}
}
