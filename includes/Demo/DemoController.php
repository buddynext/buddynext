<?php // phpcs:disable WordPress.Files.FileName.NotHyphenatedLowercase,WordPress.Files.FileName.InvalidClassFileName -- PSR-4 naming used throughout this plugin.
/**
 * REST: what BuddyNext is on this site, and its demo content.
 *
 * GET               /buddynext/v1/admin/describe
 * GET, POST, DELETE /buddynext/v1/admin/demo
 *
 * @package BuddyNext\Demo
 */

declare( strict_types=1 );

namespace BuddyNext\Demo;

use BuddyNext\Admin\Settings\SettingsService;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * Describe and demo routes for the site administrator.
 */
final class DemoController {

	/**
	 * Register the routes.
	 *
	 * @return void
	 */
	public function register_routes(): void {
		register_rest_route(
			'buddynext/v1',
			'/admin/describe',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'describe' ),
				'permission_callback' => array( $this, 'permission_check' ),
			)
		);
		register_rest_route(
			'buddynext/v1',
			'/admin/demo',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => static fn(): WP_REST_Response => new WP_REST_Response( ( new DemoService() )->state() ),
					'permission_callback' => array( $this, 'permission_check' ),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'seed' ),
					'permission_callback' => array( $this, 'permission_check' ),
					'args'                => self::seed_args(),
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => static fn(): WP_REST_Response|WP_Error => rest_ensure_response( ( new DemoService() )->remove() ),
					'permission_callback' => array( $this, 'permission_check' ),
				),
			)
		);
	}

	/**
	 * What POST takes; the seed-demo ability offers the same.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function seed_args(): array {
		return array(
			'kinds'      => array(
				'type'                 => 'object',
				'additionalProperties' => array(
					'type'    => 'integer',
					'minimum' => 0,
				),
				'description'          => __( 'How many of each kind, such as {"members": 6, "posts": 10}. Leave it out for all. describe lists the kinds.', 'buddynext' ),
			),
			'profile'    => array(
				'type'                 => 'object',
				'additionalProperties' => array( 'type' => 'string' ),
				'description'          => __( 'business, audience, tone and language, for a content pack that words the demo. Without one it is in English.', 'buddynext' ),
			),
			'people'     => array(
				'type'        => 'array',
				'items'       => array( 'type' => 'integer' ),
				'maxItems'    => 100,
				'description' => __( 'User ids of sample members who post, join and comment instead of demo members. Their accounts are never removed.', 'buddynext' ),
			),
			'start_date' => array(
				'type'        => 'string',
				'description' => __( 'The day of the oldest post, such as 2026-10-01. 90 days ago when left out.', 'buddynext' ),
			),
			'dry_run'    => array(
				'type'        => 'boolean',
				'description' => __( 'Say what it would add, without adding it.', 'buddynext' ),
			),
			'step'       => array(
				'type'        => 'string',
				'description' => __( 'The next_step of the last answer. Repeat until it is null.', 'buddynext' ),
			),
		);
	}

	/**
	 * The capability of the demo screen.
	 *
	 * @return bool
	 */
	public function permission_check(): bool {
		return current_user_can( 'manage_options' );
	}

	/**
	 * POST: build the next part of the demo.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function seed( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$result = ( new DemoService() )->seed( $request->get_params() );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$result['created'] = (object) $result['created']; // {} rather than [] when nothing was made.
		return new WP_REST_Response( $result );
	}

	/**
	 * GET: what BuddyNext is and does on this site.
	 *
	 * @return WP_REST_Response
	 */
	public function describe(): WP_REST_Response {
		/**
		 * What BuddyNext says about itself. BuddyNext Pro adds its version, license and what it makes possible.
		 *
		 * @since 1.3.5
		 * @param array $about name, summary, version, pro_active, pro_version, license, does, demo_kinds, settings_sections, needs.
		 */
		$about = (array) apply_filters(
			'buddynext_describe',
			array(
				'name'              => 'BuddyNext',
				'summary'           => __( 'A social community on your own site: member profiles, an activity feed, spaces, follows and connections, notifications and moderation.', 'buddynext' ),
				'version'           => BUDDYNEXT_VERSION,
				'pro_active'        => false,
				'pro_version'       => '',
				'license'           => 'not_needed',
				'does'              => array( 'meet', 'discuss', 'share' ),
				'demo_kinds'        => ( new DemoService() )->kinds(),
				'settings_sections' => ( new SettingsService() )->sections(),
				'needs'             => array(),
			)
		);
		return new WP_REST_Response( $about );
	}
}
