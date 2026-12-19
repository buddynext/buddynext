<?php
/**
 * Member text is stored as typed, so every server-rendered surface must escape it.
 *
 * Saves markup as a post and a comment, then asserts no live tag from it reaches the HTML of
 * the post card, the comment thread, the community-activity block, the search snippet, the
 * single-post head meta and the HTML email body.
 *
 * @package BuddyNext\Tests\Feed
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Feed;

use BuddyNext\Comments\CommentThread;
use BuddyNext\Core\Installer;

/**
 * @covers ::buddynext_format_content
 * @covers \BuddyNext\Core\HeadMeta
 * @covers \BuddyNext\Feed\BlogCommentSync
 */
class MemberTextOutputTest extends \WP_UnitTestCase {

	private int $author;

	public function set_up(): void {
		parent::set_up();
		Installer::run();
		$this->author = self::factory()->user->create();
		wp_set_current_user( $this->author );
	}

	/** @return array<string, array{string}> */
	public static function payloads(): array {
		return array(
			'img onerror' => array( '<img src=x onerror=alert(1)>' ),
			'script'      => array( '<script>alert(1)</script>' ),
			'attribute'   => array( '"><svg onload=alert(1)>' ),
		);
	}

	private function assertNoLiveTag( string $html, string $where ): void {
		$this->assertDoesNotMatchRegularExpression( '/<\s*(script|img|svg)\b/i', $this->strip_known( $html ), $where . ': a live tag from member text.' );
	}

	/** The page chrome has its own svg icons and images; only member text matters, so test around its marker. */
	private function strip_known( string $html ): string {
		$start = strpos( $html, 'ZZMARK' );
		return false === $start ? $html : substr( $html, max( 0, $start - 400 ), 900 );
	}

	/**
	 * @dataProvider payloads
	 */
	public function test_post_card_and_comment_thread_escape_member_markup( string $payload ): void {
		$text = 'ZZMARK ' . $payload;
		$post = (int) buddynext_service( 'post_service' )->create( $this->author, array( 'type' => 'text', 'content' => $text, 'privacy' => 'public' ) );
		$cid  = (int) buddynext_service( 'comments' )->create( $this->author, 'post', $post, $text );
		$this->assertSame( $text, (string) buddynext_service( 'post_service' )->get( $post )['content'], 'Stored as typed.' );

		$row = buddynext_service( 'post_service' )->get( $post );
		do_action( 'buddynext_feed_items_primed', array( $row ), $this->author );
		foreach ( array( 'home', 'single' ) as $context ) {
			ob_start();
			buddynext_get_template( 'partials/post-card.php', array( 'post' => $row, 'current_user_id' => $this->author, 'context' => $context ) );
			$html = (string) ob_get_clean();
			$this->assertStringContainsString( 'ZZMARK', $html );
			$this->assertNoLiveTag( $html, "post card ($context)" );
			$this->assertStringNotContainsString( $payload, $html );
		}

		$page = ( new CommentThread() )->page( 'post', $post, $this->author, 1, CommentThread::PAGE_SIZE );
		$html = CommentThread::render( $page['items'], $post, $this->author );
		$this->assertStringContainsString( 'ZZMARK', $html );
		$this->assertNoLiveTag( $html, 'comment thread' );
		$this->assertStringNotContainsString( $payload, $html );
		$this->assertSame( $cid, (int) $page['items'][0]['id'] );

		ob_start();
		buddynext_get_template( 'blocks/community-activity.php', array( 'count' => 5, 'show' => 'all', 'show_space_name' => false ) );
		$block = (string) ob_get_clean();
		$this->assertStringNotContainsString( $payload, $block, 'community activity block' );
	}

	/**
	 * @dataProvider payloads
	 */
	public function test_head_meta_search_snippet_and_email_escape_member_markup( string $payload ): void {
		$text = 'ZZMARK ' . $payload;
		$post = (int) buddynext_service( 'post_service' )->create( $this->author, array( 'type' => 'text', 'content' => $text, 'privacy' => 'public' ) );
		$row  = buddynext_service( 'post_service' )->get( $post );

		\BuddyNext\Feed\SinglePostMeta::emit_for_post( $row );
		ob_start();
		do_action( 'wp_head' );
		$head = (string) ob_get_clean();
		$this->assertStringContainsString( 'og:description', $head );
		$this->assertStringNotContainsString( $payload, $head, 'head meta' );
		$this->assertDoesNotMatchRegularExpression( '/content="[^"]*<(script|img|svg)/i', $head );

		$snippet = \BuddyNext\Search\SearchSnippet::render( htmlspecialchars( $text, ENT_NOQUOTES ), 'ZZMARK' );
		$this->assertStringNotContainsString( $payload, $snippet, 'search snippet' );

		$sender = buddynext_service( 'email_sender' );
		$render = new \ReflectionMethod( $sender, 'render' );
		$body   = (string) $render->invoke( $sender, '<p>{{notification_message}}</p>', $this->author, array( 'type' => 'bn.space_post', 'message' => 'Ann posted: ' . $text ), true );
		$this->assertStringNotContainsString( $payload, $body, 'html email body' );

		// Every token is text: a name or any caller value carrying markup is escaped in the HTML body, kept in the subject.
		$data    = array( 'type' => 'bn.space_post', 'space_name' => $payload, 'post_url' => 'https://example.com/?a=1&b=2' );
		$body    = (string) $render->invoke( $sender, '<p>{{space_name}} <a href="{{post_url}}">x</a></p>', $this->author, $data, true );
		$subject = (string) $render->invoke( $sender, '{{space_name}}', $this->author, $data, false );
		$this->assertStringNotContainsString( $payload, $body, 'html email token' );
		$this->assertSame( $payload, $subject, 'plain subject keeps the token as typed' );
		$this->assertStringContainsString( 'href="https://example.com/?a=1&#038;b=2"', $body, 'a url token is a url' );
	}

	/**
	 * Plain member text becomes HTML escaped exactly once.
	 */
	public function test_plain_text_becomes_html_escaped_once(): void {
		$this->assertSame( '&lt;script&gt;alert(1)&lt;/script&gt; &amp;amp;', buddynext_text_to_html( '<script>alert(1)</script> &amp;' ), 'Plain text is escaped once, an existing entity too.' );
	}

	public function test_a_forum_reply_mirrored_from_a_card_comment_is_escaped_text_with_a_plain_copy(): void {
		require_once dirname( __DIR__ ) . '/Bridges/stubs/jetonomy-reply.php';
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query( "CREATE TABLE {$wpdb->prefix}jt_spaces ( id BIGINT UNSIGNED NOT NULL, slug VARCHAR(200) NOT NULL DEFAULT '', PRIMARY KEY (id) )" );
		$wpdb->query( "CREATE TABLE {$wpdb->prefix}jt_posts ( id BIGINT UNSIGNED NOT NULL, space_id BIGINT UNSIGNED NOT NULL DEFAULT 0, slug VARCHAR(200) NOT NULL DEFAULT '', PRIMARY KEY (id) )" );
		try {
			$wpdb->insert(
				$wpdb->prefix . 'jt_spaces',
				array(
					'id'   => 71,
					'slug' => 'club',
				)
			);
			$wpdb->insert(
				$wpdb->prefix . 'jt_posts',
				array(
					'id'       => 501,
					'space_id' => 71,
					'slug'     => 'hello',
				)
			);
			$wpdb->insert(
				$wpdb->prefix . 'bn_posts',
				array(
					'user_id'    => $this->author,
					'type'       => 'discussion',
					'content'    => 'Hello',
					'link_url'   => home_url( '/community/s/club/t/hello/' ),
					'privacy'    => 'public',
					'status'     => 'published',
					'created_at' => current_time( 'mysql', true ),
				)
			);
			$card     = (int) $wpdb->insert_id;
			$comments = buddynext_service( 'comments' );
			$bridge   = new \BuddyNext\Bridges\JetonomyBridge();
			$typed    = '<script>alert(1)</script> x < 5';

			$cid = (int) $comments->create( $this->author, 'post', $card, $typed );
			$bridge->sync_comment_to_forum( $cid, 'post', $card, $this->author );
			$reply = (int) $comments->get_sync_reply_id( $cid, 'discussion' );
			$this->assertArrayHasKey( $reply, \Jetonomy\Models\Reply::$rows, 'The comment became a forum reply.' );
			$this->assertSame( buddynext_text_to_html( $typed ), \Jetonomy\Models\Reply::$rows[ $reply ]['content'], 'Create escapes the plain text for the forum.' );
			$this->assertSame( $typed, \Jetonomy\Models\Reply::$rows[ $reply ]['content_plain'], 'The plain copy is the text as typed.' );

			$edited = '<img src=x onerror=alert(2)> y';
			$comments->update( $cid, $this->author, $edited );
			$bridge->sync_comment_edit_to_forum( $cid );
			$this->assertSame( buddynext_text_to_html( $edited ), \Jetonomy\Models\Reply::$rows[ $reply ]['content'], 'Edit escapes the plain text for the forum.' );
			$this->assertSame( $edited, \Jetonomy\Models\Reply::$rows[ $reply ]['content_plain'] );
		} finally {
			\Jetonomy\Models\Reply::$rows = array();
			$wpdb->query( "DROP TEMPORARY TABLE IF EXISTS {$wpdb->prefix}jt_spaces, {$wpdb->prefix}jt_posts" );
		}
		// phpcs:enable
	}
}
