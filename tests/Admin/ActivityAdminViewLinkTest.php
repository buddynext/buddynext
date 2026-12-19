<?php
/**
 * Activity admin offers View only for a post anyone can open.
 *
 * @package BuddyNext\Tests\Admin
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Admin;

use BuddyNext\Admin\ActivityAdmin;
use BuddyNext\Core\PageRouter;
use WP_UnitTestCase;

/**
 * A scheduled post's page says "private or unavailable" to the admin, so the
 * list and the edit screen must not link to it.
 */
class ActivityAdminViewLinkTest extends WP_UnitTestCase {

	/**
	 * Render the Activity screen with the given query.
	 *
	 * @param array<string, string> $get Query args.
	 * @return string
	 */
	private function screen( array $get ): string {
		$_GET = $get;
		ob_start();
		( new ActivityAdmin() )->render_page();
		$_GET = array();
		return (string) ob_get_clean();
	}

	public function test_view_links_only_for_published_posts(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$author = self::factory()->user->create();

		global $wpdb;
		$rows = array();
		foreach ( array( 'published', 'scheduled' ) as $status ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			$wpdb->insert(
				$wpdb->prefix . 'bn_posts',
				array(
					'user_id'    => $author,
					'status'     => $status,
					'content'    => "A $status post",
					'type'       => 'text',
					'created_at' => gmdate( 'Y-m-d H:i:s' ),
				)
			);
			$rows[ $status ] = (int) $wpdb->insert_id;
		}
		wp_cache_flush();

		$list = $this->screen( array( 'page' => 'buddynext-engagement', 'tab' => 'activity' ) );
		$this->assertStringContainsString( esc_url( PageRouter::post_url( $rows['published'] ) ), $list );
		$this->assertStringNotContainsString( esc_url( PageRouter::post_url( $rows['scheduled'] ) ), $list, 'No View on a scheduled row.' );

		$this->assertStringContainsString( 'View on site', $this->screen( array( 'edit_post' => (string) $rows['published'] ) ) );
		$this->assertStringNotContainsString( 'View on site', $this->screen( array( 'edit_post' => (string) $rows['scheduled'] ) ) );
	}
}
