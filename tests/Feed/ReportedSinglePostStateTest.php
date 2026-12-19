<?php
/**
 * A reported single post links back to the feed.
 *
 * @package BuddyNext\Tests\Feed
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Feed;

use BuddyNext\Core\Installer;
use BuddyNext\Core\PageRouter;

/**
 * The single-post page carries the feed URL its "reported" state links to.
 */
class ReportedSinglePostStateTest extends \WP_UnitTestCase {

	/**
	 * The rendered page holds the feed URL on the article.
	 */
	public function test_single_post_page_carries_the_feed_url_the_report_state_links_to(): void {
		Installer::install_schema();
		$author = self::factory()->user->create();
		wp_set_current_user( $author );
		$post_id = (int) buddynext_service( 'post_service' )->create(
			$author,
			array(
				'type'    => 'text',
				'content' => 'Hello',
				'privacy' => 'public',
			)
		);

		ob_start();
		buddynext_get_template( 'feed/single-post.php', array( 'post_id' => $post_id ) );
		$html = (string) ob_get_clean();

		$this->assertMatchesRegularExpression( '/<article class="bn-single-post"[^>]*data-bn-feed-url="' . preg_quote( esc_url( PageRouter::activity_url() ), '/' ) . '"/', $html );
	}
}
