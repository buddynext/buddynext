<?php
/**
 * A reshare keeps the original's content warning.
 *
 * The embed printed the original's words and picture with no cover, for guests
 * and members, while the post card, Explore and search all cover them.
 *
 * @package BuddyNext\Tests\Feed
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Feed;

use BuddyNext\Core\Installer;

/**
 * @covers ::buddynext_content_warning_label
 */
class ReshareContentWarningTest extends \WP_UnitTestCase {

	public function test_the_reshare_embed_covers_a_warned_original(): void {
		Installer::run();
		$author   = self::factory()->user->create();
		$resharer = self::factory()->user->create();
		$posts    = buddynext_service( 'post_service' );

		$original = (int) $posts->create(
			$author,
			array(
				'type'                 => 'text',
				'content'              => 'ZZSPOILER the butler did it',
				'privacy'              => 'public',
				'content_warning'      => 1,
				'content_warning_type' => 'spoilers',
			)
		);
		$share = buddynext_service( 'shares' )->share( $resharer, $original, 'Look at this' );
		$this->assertIsInt( $share );

		foreach ( array( $resharer, 0 ) as $viewer ) {
			wp_set_current_user( $viewer );
			$row = $posts->get( $share );
			ob_start();
			buddynext_get_template( 'partials/post-card.php', array( 'post' => $row, 'current_user_id' => $viewer, 'context' => 'home' ) );
			$html = (string) ob_get_clean();

			$this->assertStringContainsString( 'bn-post-card__shared-embed', $html, "viewer {$viewer}" );
			$this->assertStringNotContainsString( 'ZZSPOILER', $html, "The warned words stay covered (viewer {$viewer})." );
			$this->assertStringContainsString( 'Spoilers', $html, "The embed names the warning (viewer {$viewer})." );
		}
	}

	public function test_rest_shared_post_carries_the_flag_the_main_item_does(): void {
		Installer::run();
		$author   = self::factory()->user->create();
		$resharer = self::factory()->user->create();
		$original = (int) buddynext_service( 'post_service' )->create( $author, array( 'type' => 'text', 'content' => 'x', 'privacy' => 'public', 'content_warning' => 1, 'content_warning_type' => 'nsfw' ) );
		$share    = (int) buddynext_service( 'shares' )->share( $resharer, $original );

		wp_set_current_user( $resharer );
		$data = rest_do_request( new \WP_REST_Request( 'GET', '/buddynext/v1/posts/' . $share ) )->get_data();
		$item = $data['post'] ?? $data;

		$this->assertTrue( (bool) ( $item['shared_post']['content_warning'] ?? false ), 'The app covers the embed by the same flag as the main item.' );
		$this->assertSame( 'nsfw', $item['shared_post']['content_warning_type'] ?? null );
	}
}
