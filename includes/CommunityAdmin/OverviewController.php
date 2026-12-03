<?php // phpcs:disable WordPress.Files.FileName.NotHyphenatedLowercase,WordPress.Files.FileName.InvalidClassFileName -- PSR-4 naming used throughout this plugin.
/**
 * REST: the Community Admin overview numbers.
 *
 * GET /community-admin/overview returns the same platform stats the Community
 * Admin panel's overview shows (AdminHub::overview_stats()), to the same people:
 * a member who may open the panel (the review-queue permission). It is the
 * REST door to numbers the panel and wp-admin already show, read-only.
 *
 * @package BuddyNext\CommunityAdmin
 * @since 1.3.1
 */

declare( strict_types=1 );

namespace BuddyNext\CommunityAdmin;

use BuddyNext\Admin\AdminHub;
use BuddyNext\REST\BaseRestController;
use WP_Error;
use WP_REST_Response;
use WP_REST_Server;

/**
 * Serves the Community Admin overview stats.
 */
class OverviewController extends BaseRestController {

	/**
	 * Register the controller's routes.
	 *
	 * @return void
	 */
	public function register_routes(): void {
		register_rest_route(
			'buddynext/v1',
			'/community-admin/overview',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_overview' ),
				'permission_callback' => array( $this, 'require_panel_access' ),
			)
		);
	}

	/**
	 * Permission: the same gate as the Community Admin panel (templates/community-admin.php).
	 *
	 * @return bool|WP_Error
	 */
	public function require_panel_access(): bool|WP_Error {
		if ( buddynext_can( get_current_user_id(), 'buddynext-moderation/review-queue' ) ) {
			return true;
		}
		return new WP_Error(
			'rest_forbidden',
			__( 'You do not have permission to do that.', 'buddynext' ),
			array( 'status' => is_user_logged_in() ? 403 : 401 )
		);
	}

	/**
	 * GET /community-admin/overview.
	 *
	 * @return WP_REST_Response
	 */
	public function get_overview(): WP_REST_Response {
		return new WP_REST_Response( AdminHub::overview_stats(), 200 );
	}
}
