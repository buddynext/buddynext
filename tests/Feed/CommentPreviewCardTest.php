<?php
/**
 * The comment preview under a feed card: primed for the page on every surface (not only REST),
 * drawn from the primed batch, hidden on the post's own page, and links that work without script.
 *
 * @package BuddyNext\Tests\Feed
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Feed;

use BuddyNext\Core\Installer;
use BuddyNext\Feed\FeedListener;

/**
 * @covers \BuddyNext\Feed\FeedListener
 * @covers \BuddyNext\Feed\FeedService
 */
class CommentPreviewCardTest extends \WP_UnitTestCase {

	private int $author = 0;
	private int $viewer = 0;
	private int $post   = 0;

	public function set_up(): void {
		parent::set_up();
		Installer::run();
		$this->author = self::factory()->user->create( array( 'display_name' => 'Pat Author' ) );
		$this->viewer = self::factory()->user->create( array( 'display_name' => 'Vic Viewer' ) );
		$this->post   = $this->make_post( $this->author );
		wp_set_current_user( $this->viewer );
	}

	private function make_post( int $user ): int {
		global $wpdb;
		$wpdb->insert(
			$wpdb->prefix . 'bn_posts',
			array(
				'user_id'    => $user,
				'content'    => 'A post worth discussing',
				'type'       => 'text',
				'privacy'    => 'public',
				'status'     => 'published',
				'created_at' => current_time( 'mysql', true ),
			)
		);
		return (int) $wpdb->insert_id;
	}

	private function comment( int $post, int $user, string $text ): void {
		global $wpdb;
		$now = current_time( 'mysql', true );
		$wpdb->insert(
			$wpdb->prefix . 'bn_comments',
			array(
				'user_id'     => $user,
				'object_type' => 'post',
				'object_id'   => $post,
				'content'     => $text,
				'created_at'  => $now,
				'updated_at'  => $now,
			)
		);
		$wpdb->update( $wpdb->prefix . 'bn_posts', array( 'comment_count' => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}bn_comments WHERE object_id = %d", $post ) ) ), array( 'id' => $post ) );
	}

	/** @return string The post card as the feed draws it. */
	private function card( string $context ): string {
		$post = buddynext_service( 'post_service' )->get( $this->post );
		do_action( 'buddynext_feed_items_primed', array( $post ), $this->viewer );
		ob_start();
		buddynext_get_template(
			'partials/post-card.php',
			array(
				'post'            => $post,
				'current_user_id' => $this->viewer,
				'context'         => $context,
			)
		);
		return (string) ob_get_clean();
	}

	public function test_the_web_feed_primes_previews_without_a_rest_request(): void {
		$this->assertFalse( defined( 'REST_REQUEST' ) && REST_REQUEST, 'This is not a REST request.' );
		$this->comment( $this->post, $this->viewer, 'First thoughts' );
		$this->comment( $this->post, $this->author, 'Newest thoughts' );

		do_action(
			'buddynext_feed_items_primed',
			array(
				array(
					'id'            => $this->post,
					'user_id'       => $this->author,
					'comment_count' => 2,
				),
			),
			$this->viewer
		);

		$preview = FeedListener::preview_for( $this->post );
		$this->assertNotNull( $preview );
		$this->assertSame( 'Newest thoughts', $preview['content'] );
	}

	public function test_a_post_with_no_comments_costs_no_lookup_and_has_no_preview(): void {
		do_action(
			'buddynext_feed_items_primed',
			array(
				array(
					'id'            => $this->post,
					'user_id'       => $this->author,
					'comment_count' => 0,
				),
			),
			$this->viewer
		);
		$this->assertNull( FeedListener::preview_for( $this->post ) );
		$this->assertNull( FeedListener::preview_for( 999999 ), 'A post the page did not prime never queries.' );
	}

	public function test_the_card_shows_the_preview_on_the_feed_and_not_on_the_post_page(): void {
		$this->comment( $this->post, $this->viewer, 'Lovely write-up' );
		$this->comment( $this->post, $this->author, 'Thanks for reading' );

		$feed = $this->card( 'home' );
		$this->assertStringContainsString( 'bn-comment-preview', $feed );
		$this->assertStringContainsString( 'Thanks for reading', $feed );
		$this->assertStringContainsString( 'View all 2 comments', $feed );

		$single = $this->card( 'single' );
		$this->assertStringNotContainsString( 'bn-comment-preview', $single, 'The post page opens the thread itself.' );
	}

	public function test_one_comment_has_no_view_all_link(): void {
		$this->comment( $this->post, $this->viewer, 'Only comment' );
		$html = $this->card( 'home' );
		$this->assertStringContainsString( 'Only comment', $html );
		$this->assertStringNotContainsString( 'bn-comment-preview__all', $html );
		$this->assertStringNotContainsString( 'View all', $html );
	}

	public function test_a_post_without_comments_draws_nothing(): void {
		$this->assertStringNotContainsString( 'bn-comment-preview', $this->card( 'home' ) );
	}

	public function test_the_links_open_the_post_page_without_script_and_the_preview_stays_visible_until_the_store_hides_it(): void {
		$this->comment( $this->post, $this->viewer, 'A comment' );
		$html = $this->card( 'home' );
		$url  = \BuddyNext\Core\PageRouter::post_url( $this->post );
		$this->assertStringContainsString( 'class="bn-comment-preview__bubble" href="' . esc_url( $url ) . '"', $html );
		$this->assertStringContainsString( 'actions.openThreadFromPreview', $html );
		// Failing closed here means never hiding the preview from the server: a missing store leaves it visible and its links working.
		$this->assertMatchesRegularExpression( '/<div\s+class="bn-comment-preview"\s+data-wp-bind--hidden="state\.previewHidden"\s+data-comment-preview/', $html );
		$this->assertDoesNotMatchRegularExpression( '/class="bn-comment-preview"[^>]*\shidden[\s>]/', $html );
	}

	public function test_a_preview_with_no_text_and_no_name_draws_nothing(): void {
		ob_start();
		buddynext_get_template(
			'parts/post-comment-preview.php',
			array(
				'preview'       => array( 'content' => '', 'author' => array( 'display_name' => '' ) ),
				'bn_post_id'    => $this->post,
				'comment_count' => 3,
				'post_url'      => 'https://example.test/p/1/',
			)
		);
		$this->assertSame( '', trim( (string) ob_get_clean() ) );
	}

	public function test_a_failing_batch_never_stops_the_feed(): void {
		// A non-array item list and a hostile viewer id must not throw.
		( new FeedListener( buddynext_service( 'feed_cache' ) ) )->prime_preview_comments( 'nonsense', -5 );
		$this->assertNull( FeedListener::preview_for( $this->post ) );
	}
}
