<?php // phpcs:disable WordPress.Files.FileName.NotHyphenatedLowercase,WordPress.Files.FileName.InvalidClassFileName -- PSR-4 naming used throughout this plugin.
/**
 * REST: find and change the community's settings (site administrators).
 *
 * @package BuddyNext\Admin\Settings
 */

declare( strict_types=1 );

namespace BuddyNext\Admin\Settings;

use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * GET and POST /buddynext/v1/admin/settings.
 */
final class SettingsController {

	/**
	 * Register the route.
	 *
	 * @return void
	 */
	public function register_routes(): void {
		register_rest_route(
			'buddynext/v1',
			'/admin/settings',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'list_settings' ),
					'permission_callback' => array( $this, 'permission_check' ),
					'args'                => array(
						'search'   => array(
							'type'    => 'string',
							'default' => '',
						),
						'section'  => array(
							'type'    => 'string',
							'default' => '',
						),
						'page'     => array(
							'type'    => 'integer',
							'minimum' => 1,
							'default' => 1,
						),
						'per_page' => array(
							'type'    => 'integer',
							'minimum' => 1,
							'maximum' => 200,
							'default' => 100,
						),
					),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'update_settings' ),
					'permission_callback' => array( $this, 'permission_check' ),
					'args'                => array(
						'settings' => array(
							'type'     => 'object',
							'required' => true,
						),
						'dry_run'  => array(
							'type'    => 'boolean',
							'default' => false,
						),
						'confirm'  => array(
							'type'    => 'boolean',
							'default' => false,
						),
					),
				),
			)
		);
	}

	/**
	 * The capability of the settings screens.
	 *
	 * @return bool
	 */
	public function permission_check(): bool {
		return current_user_can( 'manage_options' );
	}

	/**
	 * GET: settings that match, with the groups there are.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function list_settings( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$service  = new SettingsService();
		$sections = $service->sections();
		$section  = (string) $request['section'];
		if ( '' !== $section && ! in_array( $section, array_column( $sections, 'id' ), true ) ) {
			return new WP_Error(
				'buddynext_unknown_section',
				/* translators: 1: group id, 2: comma-separated ids. */
				sprintf( __( 'There is no settings group called %1$s. Groups: %2$s.', 'buddynext' ), $section, implode( ', ', array_column( $sections, 'id' ) ) ),
				array( 'status' => 400 )
			);
		}
		return new WP_REST_Response( $service->find( (string) $request['search'], $section, (int) $request['page'], (int) $request['per_page'] ) + array( 'sections' => $sections ) );
	}

	/**
	 * POST: change settings, all or nothing.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function update_settings( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$result = ( new SettingsService() )->update( (array) $request['settings'], (bool) $request['dry_run'], (bool) $request['confirm'] );
		return is_wp_error( $result ) ? $result : new WP_REST_Response( $result );
	}
}
