<?php
/**
 * A member's post and comment text is stored as typed and escaped once at output.
 *
 * Posts and comments used to run through wp_kses_post on save, which read
 * "I <3 this -> great" as a malformed tag and stored "I great".
 *
 * @package BuddyNext\Tests\Feed
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Feed;

use BuddyNext\Core\Installer;
use BuddyNext\REST\Router;
use WP_REST_Request;
use WP_REST_Server;

/**
 * @covers ::buddynext_clean_member_text
 * @covers ::buddynext_plain_text
 * @covers \BuddyNext\Feed\PostService
 * @covers \BuddyNext\Comments\CommentService
 */
class MemberTextKeptTest extends \WP_UnitTestCase {

	private WP_REST_Server $server;
	private int $author;

	public function set_up(): void {
		parent::set_up();
		Installer::run();
		global $wp_rest_server;
		$wp_rest_server = new WP_REST_Server();
		$this->server   = $wp_rest_server;
		( new Router() )->register();
		do_action( 'rest_api_init' );
		$this->author = self::factory()->user->create();
		wp_set_current_user( $this->author );
	}

	public function tear_down(): void {
		global $wp_rest_server;
		$wp_rest_server = null;
		parent::tear_down();
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function texts(): array {
		return array(
			'heart arrow'  => array( 'I <3 this -> great' ),
			'compare'      => array( 'a < b > c' ),
			'math'         => array( 'if x < 5 and y > 3 then done' ),
			'angle name'   => array( '<john> said hi' ),
			'script'       => array( '<script>alert(1)</script>' ),
			'ampersand'    => array( 'Tom & Jerry' ),
			'typed entity' => array( 'write &amp; for R&D' ),
		);
	}

	private function dispatch( string $method, string $route, array $params = array() ): \WP_REST_Response {
		$request = new WP_REST_Request( $method, $route );
		$request->set_body_params( $params );
		return $this->server->dispatch( $request );
	}

	/**
	 * @dataProvider texts
	 */
	public function test_post_text_survives_create_edit_and_display( string $text ): void {
		$created = $this->dispatch( 'POST', '/buddynext/v1/posts', array( 'type' => 'text', 'content' => $text, 'privacy' => 'public' ) );
		$this->assertSame( 201, $created->get_status() );
		$id = (int) $created->get_data()['id'];

		$stored = (string) buddynext_service( 'post_service' )->get( $id )['content'];
		$this->assertSame( $text, $stored, 'Stored exactly as typed.' );

		$read = $this->dispatch( 'GET', '/buddynext/v1/posts/' . $id )->get_data();
		$this->assertSame( $text, $read['content'], 'REST content is the plain text, for an edit box.' );
		$this->assertStringNotContainsString( '<script', (string) $read['content_html'] );
		$this->assertSame( $text, html_entity_decode( wp_strip_all_tags( (string) $read['content_html'] ), ENT_QUOTES ), 'Display shows the typed text.' );

		$edited = $this->dispatch( 'PUT', '/buddynext/v1/posts/' . $id, array( 'content' => $text . ' again' ) );
		$this->assertSame( 200, $edited->get_status() );
		$this->assertSame( $text . ' again', (string) buddynext_service( 'post_service' )->get( $id )['content'] );
	}

	/**
	 * @dataProvider texts
	 */
	public function test_comment_text_survives_create_edit_and_display( string $text ): void {
		$post = buddynext_service( 'post_service' )->create( $this->author, array( 'type' => 'text', 'content' => 'host', 'privacy' => 'public' ) );

		$created = $this->dispatch( 'POST', '/buddynext/v1/comments', array( 'object_type' => 'post', 'object_id' => $post, 'content' => $text ) );
		$this->assertSame( 201, $created->get_status() );
		$data = $created->get_data();
		$this->assertSame( $text, $data['content'] );
		$this->assertStringNotContainsString( '<script', (string) $data['content_html'] );
		$this->assertSame( $text, html_entity_decode( wp_strip_all_tags( (string) $data['content_html'] ), ENT_QUOTES ) );

		$edited = $this->dispatch( 'PUT', '/buddynext/v1/comments/' . (int) $data['id'], array( 'content' => $text . ' again' ) );
		$this->assertSame( 200, $edited->get_status() );
		$this->assertSame( $text . ' again', $edited->get_data()['content'] );
	}

	public function test_cleaner_keeps_text_and_drops_only_control_characters(): void {
		$this->assertSame( "I <3 this -> great\nline", buddynext_clean_member_text( "  I <3 this -> great\n\x00line\x07 " ) );
		$this->assertSame( 'café 日本', buddynext_clean_member_text( 'café 日本' ), 'Multibyte text is kept.' );
	}

	public function test_old_kses_encoded_rows_display_and_edit_right(): void {
		$this->assertSame( 'Tom & Jerry <3', buddynext_plain_text( 'Tom &amp; Jerry &lt;3' ) );
		$this->assertSame( 'Tom &amp; Jerry', buddynext_format_content( 'Tom &amp; Jerry' ) );
		$this->assertSame( '&lt;script&gt;x&lt;/script&gt;', buddynext_format_content( '&lt;script&gt;x&lt;/script&gt;' ) );
	}

	public function test_new_raw_rows_are_escaped_once(): void {
		$this->assertSame( 'I &lt;3 this -&gt; great', buddynext_format_content( 'I <3 this -> great' ) );
		$this->assertSame( 'Tom &amp; Jerry', buddynext_format_content( 'Tom & Jerry' ) );
		$this->assertSame( 'a &amp;amp; b &amp;', buddynext_format_content( 'a &amp; b &' ), 'A typed entity beside a bare & stays as typed.' );
		$this->assertSame( '&lt;script&gt;alert(1)&lt;/script&gt;', buddynext_format_content( '<script>alert(1)</script>' ) );
	}

	public function test_links_mentions_and_hashtags_still_work(): void {
		$html = buddynext_format_content( 'see https://example.com/x #topic and I <3 it' );
		$this->assertStringContainsString( 'href="https://example.com/x"', $html );
		$this->assertStringContainsString( 'bn-hashtag', $html );
		$this->assertStringContainsString( 'I &lt;3 it', $html );
	}

	public function test_search_snippet_keeps_the_typed_text(): void {
		$indexed = htmlspecialchars( buddynext_plain_text( 'I <3 this -> great' ), ENT_NOQUOTES );
		$this->assertSame( 'I &lt;3 this -&gt; great', str_replace( array( '<mark>', '</mark>' ), '', \BuddyNext\Search\SearchSnippet::render( $indexed, 'great' ) ) );
	}

	public function test_email_body_escapes_a_quoted_post_and_the_subject_stays_plain(): void {
		$sender = buddynext_service( 'email_sender' );
		$render = new \ReflectionMethod( $sender, 'render' );
		$data   = array( 'type' => 'bn.space_post', 'message' => 'Ann posted: "<script>alert(1)</script> I <3 this -> great"' );

		$body = (string) $render->invoke( $sender, '<p>{{notification_message}}</p>', $this->author, $data, true );
		$this->assertStringNotContainsString( '<script>', $body );
		$this->assertStringContainsString( 'I &lt;3 this -&gt; great', $body );

		$subject = (string) $render->invoke( $sender, '{{notification_message}}', $this->author, $data, false );
		$this->assertStringContainsString( 'I <3 this -> great', $subject );
	}

	public function test_notification_excerpt_and_admin_preview_keep_the_text(): void {
		$this->assertSame( 'I <3 this -> great', buddynext_trim_words( 'I <3 this -> great', 30 ) );
		$this->assertSame( 'a < b > c', trim( buddynext_plain_text( 'a < b > c' ) ) );
	}
}
