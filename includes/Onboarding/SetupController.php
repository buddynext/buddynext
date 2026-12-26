<?php // phpcs:disable WordPress.Files.FileName.NotHyphenatedLowercase,WordPress.Files.FileName.InvalidClassFileName -- PSR-4 naming used throughout this plugin.
/**
 * REST: the setup state, and finishing the setup.
 *
 * GET  /buddynext/v1/admin/setup
 * POST /buddynext/v1/admin/setup
 *
 * @package BuddyNext\Onboarding
 */

declare( strict_types=1 );

namespace BuddyNext\Onboarding;

use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * Setup routes for the site administrator.
 */
final class SetupController {

	/**
	 * Register the routes.
	 *
	 * @return void
	 */
	public function register_routes(): void {
		register_rest_route(
			'buddynext/v1',
			'/admin/setup',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_state' ),
					'permission_callback' => array( $this, 'permission_check' ),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'run' ),
					'permission_callback' => array( $this, 'permission_check' ),
					'args'                => self::run_args(),
				),
			)
		);
	}

	/**
	 * What POST takes; the run-setup ability offers the same.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function run_args(): array {
		return array(
			'site_name'         => array(
				'type'        => 'string',
				'description' => __( 'Community name.', 'buddynext' ),
			),
			'brand_color'       => array(
				'type'        => 'string',
				'description' => __( 'Accent colour, for example #0f766e.', 'buddynext' ),
			),
			'reg_mode'          => array(
				'type'        => 'string',
				'enum'        => buddynext_reg_modes(),
				'description' => __( 'Who can join.', 'buddynext' ),
			),
			'email_verify'      => array(
				'type'        => 'boolean',
				'description' => __( 'New members confirm their email address.', 'buddynext' ),
			),
			'private_community' => array(
				'type'        => 'boolean',
				'description' => __( 'Only signed-in members see the community.', 'buddynext' ),
			),
			'space_categories'  => array(
				'type'        => 'array',
				'items'       => array( 'type' => 'string' ),
				'maxItems'    => 50,
				'description' => __( 'Names of space categories to add; one that exists stays as it is.', 'buddynext' ),
			),
			'front_page'        => array(
				'type'        => 'boolean',
				'description' => __( 'Make the Community Feed the home page, if the site still shows its latest posts there.', 'buddynext' ),
			),
			'pretty_permalinks' => array(
				'type'        => 'boolean',
				'description' => __( 'Switch Plain links to Post name; community pages need it.', 'buddynext' ),
			),
			'dry_run'           => array(
				'type'        => 'boolean',
				'description' => __( 'Say what would happen without doing it.', 'buddynext' ),
			),
		);
	}

	/**
	 * The capability of the setup wizard.
	 *
	 * @return bool
	 */
	public function permission_check(): bool {
		return current_user_can( 'manage_options' );
	}

	/**
	 * GET: whether setup is complete, and each step.
	 *
	 * @return WP_REST_Response
	 */
	public function get_state(): WP_REST_Response {
		return new WP_REST_Response( ( new SetupService() )->state() );
	}

	/**
	 * POST: finish the setup.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function run( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$input  = array_filter( array_intersect_key( $request->get_params(), self::run_args() ), static fn( $value ): bool => null !== $value );
		$result = ( new SetupService() )->run( $input, (bool) $request['dry_run'] );
		return is_wp_error( $result ) ? $result : new WP_REST_Response( $result );
	}
}
