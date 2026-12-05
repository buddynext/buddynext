<?php
/**
 * Posts and comments saved before 1.3.1 are read through one rule; nothing is rewritten.
 *
 * The upgrade records the newest post and comment ids (option buddynext_member_text_legacy). A row at or
 * below them went through wp_kses_post and is converted on read; a row above is exactly what the member typed.
 *
 * @package BuddyNext\Tests\Core
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Core;

use BuddyNext\Core\Installer;
use BuddyNext\Core\ObjectLabels;

/**
 * @covers ::buddynext_member_text
 * @covers ::buddynext_markup_to_text
 * @covers ::buddynext_member_text_for_storage
 * @covers ::buddynext_incoming_member_text
 * @covers \BuddyNext\Core\Installer::run
 */
class LegacyMemberTextTest extends \WP_UnitTestCase {

	private const HTML = '<p>It&#039;s a <strong>bold</strong> claim &amp; <a href="https://example.com/x">this link</a>.</p><ul><li>one</li><li>two</li></ul><p><a href="https://example.com/y">https://example.com/y</a></p>';
	private const CLEAN = "It's a bold claim & this link (https://example.com/x).\n\n- one\n- two\n\nhttps://example.com/y";

	private int $author;

	public function set_up(): void {
		parent::set_up();
		Installer::run();
		$this->author = self::factory()->user->create();
		wp_set_current_user( $this->author );
	}

	private function row( string $table, array $data ): int {
		global $wpdb;
		$wpdb->insert( $wpdb->prefix . $table, $data );
		return (int) $wpdb->insert_id;
	}

	private function legacy_post( string $content, string $type = 'text' ): int {
		return $this->row( 'bn_posts', array( 'user_id' => $this->author, 'type' => $type, 'content' => $content, 'privacy' => 'public', 'status' => 'published' ) );
	}

	private function legacy_comment( int $post, string $content ): int {
		return $this->row( 'bn_comments', array( 'user_id' => $this->author, 'object_type' => 'post', 'object_id' => $post, 'content' => $content ) );
	}

	/** Mark everything saved so far as written by the old code. */
	private function upgrade(): void {
		delete_option( Installer::LEGACY_TEXT_OPTION );
		update_option( 'buddynext_schema_version', 81 );
		Installer::run();
	}

	private function card( int $post ): string {
		$row = buddynext_service( 'post_service' )->get( $post );
		do_action( 'buddynext_feed_items_primed', array( $row ), $this->author );
		ob_start();
		buddynext_get_template( 'partials/post-card.php', array( 'post' => $row, 'current_user_id' => $this->author, 'context' => 'single' ) );
		return (string) ob_get_clean();
	}

	public function test_a_legacy_plain_row_displays_as_before(): void {
		$post = $this->legacy_post( 'Just words, nothing to convert' );
		$this->upgrade();
		$this->assertSame( 'Just words, nothing to convert', buddynext_member_text( 'post', $post, 'Just words, nothing to convert' ) );
		$this->assertStringContainsString( 'Just words, nothing to convert', $this->card( $post ) );
	}

	public function test_a_legacy_html_row_reads_the_same_everywhere_and_keeps_the_link(): void {
		$post    = $this->legacy_post( self::HTML );
		$comment = $this->legacy_comment( $post, self::HTML );
		$this->upgrade();
		global $wpdb;
		$this->assertSame( self::HTML, (string) $wpdb->get_var( "SELECT content FROM {$wpdb->prefix}bn_posts WHERE id = {$post}" ), 'Nothing is rewritten.' );

		$this->assertSame( self::CLEAN, buddynext_member_text( 'post', $post, self::HTML ) );
		$this->assertStringContainsString( '(https://example.com/x)', buddynext_member_text( 'comment', $comment, self::HTML ) );

		// Excerpt / label (moderation row), no tag and no entity.
		$label = ObjectLabels::excerpt( 'post', $post );
		$this->assertStringNotContainsString( '<', $label );
		$this->assertStringNotContainsString( '&amp;', $label );
		$this->assertStringStartsWith( "It's a bold claim & this link", $label );
		$this->assertStringStartsWith( "It's a bold claim & this link", ObjectLabels::excerpt( 'comment', $comment ) );

		// Feed card: escaped text, the same words, no live tag.
		$html = $this->card( $post );
		$this->assertStringNotContainsString( '<strong>', $html );
		$this->assertStringContainsString( 'bold claim &amp; this link', $html );
		$this->assertStringContainsString( 'https://example.com/x', $html );

		// REST content and the HTML email read the same text.
		$rest = buddynext_service( 'post_service' )->get( $post );
		$this->assertSame( self::CLEAN, buddynext_member_text( 'post', $post, (string) $rest['content'] ) );
		$sender = buddynext_service( 'email_sender' );
		$render = new \ReflectionMethod( $sender, 'render' );
		$body   = (string) $render->invoke( $sender, '<p>{{notification_message}}</p>', $this->author, array( 'type' => 'bn.space_post', 'message' => buddynext_trim_words( buddynext_member_text( 'post', $post, self::HTML ), 12 ) ), true );
		$this->assertStringNotContainsString( '<strong>', $body );
		$this->assertStringContainsString( 'bold claim &amp; this link (https://example.com/x)', $body );
	}

	public function test_a_new_row_displays_as_typed_and_escaped(): void {
		$this->upgrade();
		$typed = 'I <3 this -> great, write &amp; for R&D, <b>not bold</b>';
		$post  = (int) buddynext_service( 'post_service' )->create( $this->author, array( 'type' => 'text', 'content' => $typed, 'privacy' => 'public' ) );
		$this->assertSame( $typed, buddynext_member_text( 'post', $post, $typed ) );
		$html = $this->card( $post );
		$this->assertStringContainsString( 'I &lt;3 this -&gt; great, write &amp;amp; for R&amp;D, &lt;b&gt;not bold&lt;/b&gt;', $html );
		$this->assertStringNotContainsString( '<b>not bold', $html );
	}

	public function test_editing_a_legacy_row_round_trips_and_a_typed_entity_survives(): void {
		$post = $this->legacy_post( 'Tom &amp; Jerry' );
		$this->upgrade();
		$service = buddynext_service( 'post_service' );

		$this->assertTrue( $service->update( $post, $this->author, array( 'content' => 'Tom & Jerry say &amp; and <3' ) ) );
		global $wpdb;
		$this->assertSame( 'Tom &amp; Jerry say &amp;amp; and &lt;3', (string) $wpdb->get_var( "SELECT content FROM {$wpdb->prefix}bn_posts WHERE id = {$post}" ), 'Saved in the encoding the row already had.' );
		wp_cache_flush();
		$this->assertSame( 'Tom & Jerry say &amp; and <3', buddynext_member_text( 'post', $post, (string) $service->get( $post )['content'] ), 'The edit box shows what was typed.' );

		$comments = buddynext_service( 'comments' );
		$c        = $this->legacy_comment( $post, 'old &lt;3' );
		$this->upgrade_keep();
		$this->assertTrue( $comments->update( $c, $this->author, 'new <3 &amp;' ) );
		$this->assertSame( 'new <3 &amp;', buddynext_member_text( 'comment', $c, (string) $comments->get( $c )['content'] ) );
	}

	/** Raise the line to cover rows added after upgrade() (the same upgrade, as a later request would see it). */
	private function upgrade_keep(): void {
		global $wpdb;
		update_option( Installer::LEGACY_TEXT_OPTION, array( 'posts' => (int) $wpdb->get_var( "SELECT MAX(id) FROM {$wpdb->prefix}bn_posts" ), 'comments' => (int) $wpdb->get_var( "SELECT MAX(id) FROM {$wpdb->prefix}bn_comments" ), 'shares' => 0 ) );
	}

	public function test_a_re_run_never_moves_the_line_and_a_fresh_site_starts_at_zero(): void {
		$this->legacy_post( 'one' );
		$this->upgrade();
		$line = (array) get_option( Installer::LEGACY_TEXT_OPTION );
		$this->assertGreaterThan( 0, $line['posts'] );

		$this->legacy_post( 'written later' );
		update_option( 'buddynext_schema_version', 81 );
		Installer::run();
		$this->assertSame( $line, (array) get_option( Installer::LEGACY_TEXT_OPTION ), 'add_option keeps the first value.' );

		delete_option( Installer::LEGACY_TEXT_OPTION );
		delete_option( 'buddynext_db_version' );
		update_option( 'buddynext_schema_version', 0 );
		Installer::run();
		$this->assertSame( array( 'posts' => 0, 'comments' => 0, 'shares' => 0 ), (array) get_option( Installer::LEGACY_TEXT_OPTION ), 'A new site has no legacy rows.' );
	}

	public function test_only_comments_take_a_html_format_and_a_post_is_stored_as_typed(): void {
		$this->upgrade();
		$service = buddynext_service( 'post_service' );

		$member = (int) $service->create( $this->author, array( 'type' => 'text', 'privacy' => 'public', 'content' => '<b>typed</b> &amp;' ) );
		$this->assertSame( '<b>typed</b> &amp;', (string) $service->get( $member )['content'], 'No format flag: stored as typed.' );

		$cid = (int) buddynext_service( 'comments' )->create( $this->author, 'post', $member, '<p>wp comment &amp; more</p>', null, null, 'html' );
		$this->assertSame( 'wp comment & more', (string) buddynext_service( 'comments' )->get( $cid )['content'] );
	}

	public function test_a_rest_request_cannot_declare_html(): void {
		$this->upgrade();
		global $wp_rest_server;
		$wp_rest_server = new \WP_REST_Server();
		( new \BuddyNext\REST\Router() )->register();
		do_action( 'rest_api_init' );
		$request = new \WP_REST_Request( 'POST', '/buddynext/v1/posts' );
		$request->set_body_params( array( 'type' => 'text', 'content' => '<b>x</b> &amp;', 'content_format' => 'html', 'privacy' => 'public' ) );
		$data = $wp_rest_server->dispatch( $request )->get_data();
		$this->assertSame( '<b>x</b> &amp;', (string) buddynext_service( 'post_service' )->get( (int) $data['id'] )['content'] );
		$wp_rest_server = null;
	}

	public function test_the_marker_is_recorded_before_a_skipped_upgrade_can_let_new_text_in(): void {
		$old = $this->legacy_post( 'Written by the old code' );
		delete_option( Installer::LEGACY_TEXT_OPTION );
		update_option( 'buddynext_schema_version', 81 );

		// The upgrade is skipped (WordPress is installing): nothing reaches run().
		wp_installing( true );
		Installer::maybe_upgrade_schema();
		wp_installing( false );

		$limits = get_option( Installer::LEGACY_TEXT_OPTION );
		$this->assertIsArray( $limits, 'The marker exists although run() never ran.' );
		$this->assertGreaterThanOrEqual( $old, (int) $limits['posts'] );

		$typed = $this->legacy_post( 'I <3 this -> great' ); // Typed by the new code while the upgrade waited.
		Installer::run();
		$this->assertLessThan( $typed, (int) get_option( Installer::LEGACY_TEXT_OPTION )['posts'], 'Text typed meanwhile is not converted later.' );
		$this->assertSame( 'I <3 this -> great', buddynext_member_text( 'post', $typed, 'I <3 this -> great' ) );
	}
}
