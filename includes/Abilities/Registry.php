<?php // phpcs:disable WordPress.Files.FileName.NotHyphenatedLowercase,WordPress.Files.FileName.InvalidClassFileName -- PSR-4 naming used throughout this plugin.
/**
 * The one BuddyNext Abilities registry, shared by Free and Pro.
 *
 * Providers add ability categories and abilities on the
 * `buddynext_register_abilities` action; Core\Abilities hands the collected set
 * to the WordPress Abilities API.
 *
 * Every ability is backed by the BuddyNext REST route that already does the same
 * job. Execution is an in-process rest_do_request() as the current user (not an
 * HTTP call), so the route's argument validation, permission_callback and every
 * dispatch gate (PrivateCommunity::gate_rest, RestHoldGate, hide_unseen_space,
 * the member-visibility checks inside controllers) apply unchanged. An ability
 * can therefore never return more than the route returns to the same user: the
 * rule exists once, in the route.
 *
 * @package BuddyNext\Abilities
 */

declare( strict_types=1 );

namespace BuddyNext\Abilities;

use WP_Error;
use WP_REST_Request;
use WP_REST_Server;

/**
 * Collects ability categories and REST-backed abilities.
 */
final class Registry {

	/**
	 * Categories keyed by slug: { label, description }.
	 *
	 * @var array<string, array{label: string, description: string}>
	 */
	private array $categories = array();

	/**
	 * Ability definitions keyed by name, as passed to add().
	 *
	 * @var array<string, array<string, mixed>>
	 */
	private array $definitions = array();

	/**
	 * Add an ability category (for example `buddynext-members`).
	 *
	 * @param string $slug        Category slug.
	 * @param string $label       Translated label.
	 * @param string $description Translated description.
	 */
	public function add_category( string $slug, string $label, string $description ): void {
		$this->categories[ $slug ] = array(
			'label'       => $label,
			'description' => $description,
		);
	}

	/**
	 * Add an ability backed by a BuddyNext REST route.
	 *
	 * @param string               $name Ability name, `buddynext-<domain>/<outcome>`.
	 * @param array<string, mixed> $args {
	 *     Ability definition.
	 *
	 *     @type string   $label         Translated label.
	 *     @type string   $description   Translated description.
	 *     @type string   $category      Category slug added with add_category().
	 *     @type array    $input_schema  JSON schema of the input object.
	 *     @type array    $output_schema JSON schema of the result.
	 *     @type bool     $readonly      Whether it only reads.
	 *     @type bool     $destructive   Whether it removes or overwrites data. Default false.
	 *     @type bool     $idempotent    Whether repeating it changes nothing more. Default: $readonly.
	 *     @type string[] $rest          array( METHOD, '/buddynext/v1/path/{input_key}' ). Each
	 *                                   `{key}` is filled from the input; the remaining input
	 *                                   goes as query (GET, DELETE) or body parameters.
	 *     @type array    $fixed         Route parameters always sent, over the input (for example
	 *                                   `mine => 1` to scope a list to the current user). Optional.
	 *     @type bool     $list          The route answers a bare JSON list. The ability returns
	 *                                   `{ items, total? }` instead (total from X-WP-Total when the
	 *                                   route sends it) and $output_schema describes one item.
	 * }
	 */
	public function add( string $name, array $args ): void {
		$this->definitions[ $name ] = $args;
	}

	/**
	 * Categories to register.
	 *
	 * @return array<string, array{label: string, description: string}>
	 */
	public function categories(): array {
		return $this->categories;
	}

	/**
	 * Abilities as wp_register_ability() arguments, keyed by name.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public function abilities(): array {
		$out = array();
		foreach ( $this->definitions as $name => $def ) {
			list( $method, $route ) = $def['rest'];
			$readonly               = (bool) ( $def['readonly'] ?? false );
			$fixed                  = (array) ( $def['fixed'] ?? array() );
			$is_list                = ! empty( $def['list'] );
			$input_schema           = (array) $def['input_schema'];
			// An ability with no required input may be run with none (the run route sends null).
			if ( empty( $input_schema['required'] ) && ! array_key_exists( 'default', $input_schema ) ) {
				$input_schema['default'] = array();
			}
			$output_schema = $is_list ? self::list_schema( (array) $def['output_schema'] ) : (array) $def['output_schema'];

			$out[ $name ] = array(
				'label'               => (string) $def['label'],
				'description'         => (string) $def['description'],
				'category'            => (string) $def['category'],
				'input_schema'        => $input_schema,
				'output_schema'       => $output_schema,
				'execute_callback'    => static fn( $input = array() ) => self::execute( self::request( $method, $route, array_merge( (array) $input, $fixed ) ), $is_list ),
				'permission_callback' => static fn( $input = array() ): bool => self::permitted( self::request( $method, $route, array_merge( (array) $input, $fixed ) ) ),
				'meta'                => array(
					'show_in_rest' => true,
					'annotations'  => array(
						'readonly'    => $readonly,
						'destructive' => (bool) ( $def['destructive'] ?? false ),
						'idempotent'  => (bool) ( $def['idempotent'] ?? $readonly ),
					),
				),
			);
		}
		return $out;
	}

	/**
	 * Input schema of an object that takes only the named properties.
	 *
	 * @param array<string, array<string, mixed>> $properties Property schemas.
	 * @param string[]                            $required   Required property names.
	 * @return array<string, mixed>
	 */
	public static function input( array $properties, array $required = array() ): array {
		$schema = array(
			'type'                 => 'object',
			'additionalProperties' => false,
		);
		if ( $properties ) {
			$schema['properties'] = $properties;
		}
		if ( $required ) {
			$schema['required'] = $required;
		}
		return $schema;
	}

	/**
	 * Output schema of an object; the route may send more properties than it names.
	 *
	 * @param array<string, array<string, mixed>> $properties Property schemas.
	 * @param string[]                            $required   Properties always present.
	 * @return array<string, mixed>
	 */
	public static function output( array $properties, array $required = array() ): array {
		$schema = array(
			'type'       => 'object',
			'properties' => $properties,
		);
		if ( $required ) {
			$schema['required'] = $required;
		}
		return $schema;
	}

	/**
	 * Output schema of a list ability: the route's items, plus its total when it sends one.
	 *
	 * @param array<string, mixed> $item_schema Schema of one item.
	 * @return array<string, mixed>
	 */
	private static function list_schema( array $item_schema ): array {
		return array(
			'type'       => 'object',
			'properties' => array(
				'items' => array(
					'type'  => 'array',
					'items' => $item_schema,
				),
				'total' => array( 'type' => 'integer' ),
			),
			'required'   => array( 'items' ),
		);
	}

	/**
	 * Build the REST request an ability input stands for.
	 *
	 * @param string               $method HTTP method.
	 * @param string               $route  Route template with `{key}` placeholders.
	 * @param array<string, mixed> $input  Validated ability input.
	 * @return WP_REST_Request
	 */
	private static function request( string $method, string $route, array $input ): WP_REST_Request {
		$path = (string) preg_replace_callback(
			'/\{(\w+)\}/',
			static function ( array $m ) use ( &$input ): string {
				$value = $input[ $m[1] ] ?? '';
				unset( $input[ $m[1] ] );
				return rawurlencode( is_scalar( $value ) ? (string) $value : '' );
			},
			$route
		);

		$request = new WP_REST_Request( $method, $path );
		if ( in_array( $method, array( 'GET', 'DELETE' ), true ) ) {
			$request->set_query_params( $input );
		} else {
			$request->set_body_params( $input );
		}
		return $request;
	}

	/**
	 * The route's own permission answer for this user and request.
	 *
	 * Uses the REST server's matcher so URL parameters, defaults and argument
	 * sanitising are exactly what dispatch would give the permission_callback.
	 * Fails closed when the route cannot be matched.
	 *
	 * @param WP_REST_Request $request Request built from the ability input.
	 * @return bool
	 */
	private static function permitted( WP_REST_Request $request ): bool {
		$server = rest_get_server();

		// The dispatch gates first, as dispatch runs them (PrivateCommunity::gate_rest,
		// RestHoldGate): a request they refuse is not permitted.
		$pre = apply_filters( 'rest_pre_dispatch', null, $server, $request );
		if ( is_wp_error( $pre ) || ( $pre instanceof \WP_REST_Response && $pre->is_error() ) ) {
			return false;
		}

		// The matcher is protected on WP_REST_Server; calling it keeps one matching rule instead of a copy.
		// Missing or throwing (a core change) refuses rather than fatals.
		if ( ! method_exists( $server, 'match_request_to_handler' ) ) {
			return false;
		}
		try {
			$match = \Closure::bind( static fn( WP_REST_Server $s, WP_REST_Request $r ) => $s->match_request_to_handler( $r ), null, WP_REST_Server::class );
			$found = $match( $server, $request );
		} catch ( \Throwable $e ) {
			return false;
		}
		if ( is_wp_error( $found ) || ! is_array( $found ) || ! isset( $found[1] ) || ! is_array( $found[1] ) ) {
			return false;
		}

		$handler = $found[1];
		if ( is_wp_error( $request->has_valid_params() ) || is_wp_error( $request->sanitize_params() ) ) {
			return false;
		}
		if ( empty( $handler['permission_callback'] ) || ! is_callable( $handler['permission_callback'] ) ) {
			return false;
		}

		// Same reading as WP_REST_Server::respond_to_request(): only an error, false or null refuses.
		$allowed = call_user_func( $handler['permission_callback'], $request );
		return ! is_wp_error( $allowed ) && false !== $allowed && null !== $allowed;
	}

	/**
	 * Dispatch the request in-process as the current user and return its payload.
	 *
	 * @param WP_REST_Request $request Request built from the ability input.
	 * @param bool            $is_list Whether the route answers a bare list (see add()).
	 * @return mixed|WP_Error The route's data, or its error (code, message and status kept).
	 */
	private static function execute( WP_REST_Request $request, bool $is_list = false ) {
		$response = rest_do_request( $request );
		if ( $response->is_error() ) {
			$error = $response->as_error();
			return $error instanceof WP_Error ? $error : new WP_Error( 'rest_error', '', array( 'status' => $response->get_status() ) );
		}
		$data = $response->get_data();
		if ( ! $is_list ) {
			return $data;
		}
		$out     = array( 'items' => array_values( (array) $data ) );
		$headers = $response->get_headers();
		if ( isset( $headers['X-WP-Total'] ) ) {
			$out['total'] = (int) $headers['X-WP-Total'];
		}
		return $out;
	}
}
