<?php
/**
 * Names in REST answers read as their owner typed them.
 *
 * WordPress stores a member called "Smith & Sons" as "Smith &amp; Sons". A page
 * prints that with esc_html(), but scripts, apps and AI tools show an answer's
 * text as it is, so the code appeared on screen. Decoded once here, where every
 * BuddyNext and Pro answer leaves, instead of at each of the places that send a name.
 *
 * @package BuddyNext\Core
 */

declare( strict_types=1 );

namespace BuddyNext\Core;

defined( 'ABSPATH' ) || exit;

use BuddyNext\Profile\FieldType;

/**
 * REST answer filter for names.
 */
final class PlainNames {

	/**
	 * Register the filter. Same hook as Dates, so in-process requests are covered too.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_filter( 'rest_request_after_callbacks', array( self::class, 'filter_rest_response' ), 20, 3 );
	}

	/**
	 * Decode the names in an answer of BuddyNext's own namespaces.
	 *
	 * @param mixed $result  Response, array or WP_Error.
	 * @param mixed $handler Matched route handler (unused).
	 * @param mixed $request The request.
	 * @return mixed
	 */
	public static function filter_rest_response( $result, $handler, $request ) {
		unset( $handler );

		if ( ! $request instanceof \WP_REST_Request ) {
			return $result;
		}

		$route = RestRoute::normalize( $request );
		foreach ( Dates::namespaces() as $ns ) {
			if ( 0 === strpos( $route, strtolower( (string) $ns ) ) ) {
				if ( $result instanceof \WP_REST_Response ) {
					$result->set_data( self::decode( $result->get_data() ) );
					return $result;
				}
				return self::decode( $result );
			}
		}

		return $result;
	}

	/**
	 * Decode every string under a "name", "nickname" or "*_name" key, at any depth.
	 *
	 * The result is plain text, never safe as HTML. A name already sent as typed
	 * ("a<b") is unchanged. Only arrays and stdClass are walked.
	 *
	 * @param mixed $data Answer data.
	 * @return mixed
	 */
	public static function decode( $data ) {
		if ( ! is_array( $data ) && ! $data instanceof \stdClass ) {
			return $data;
		}

		// A copy: a row object may be the same one a cache holds.
		$out = is_array( $data ) ? $data : clone $data;
		foreach ( (array) $data as $key => $value ) {
			if ( is_string( $value ) ) {
				if ( ! str_contains( $value, '&' ) || ! preg_match( '/(^|_|nick)name$/', (string) $key ) ) {
					continue;
				}
				$value = FieldType::plain_text( $value );
			} else {
				$value = self::decode( $value );
			}
			if ( is_array( $out ) ) {
				$out[ $key ] = $value;
			} else {
				$out->$key = $value;
			}
		}

		return $out;
	}
}
