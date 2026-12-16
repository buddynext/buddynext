<?php
/**
 * Tests for SinglePostMeta.
 *
 * @package BuddyNext\Tests\Feed
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Feed;

use BuddyNext\Core\Installer;
use BuddyNext\Feed\SinglePostMeta;

/**
 * @covers \BuddyNext\Feed\SinglePostMeta
 */
class SinglePostMetaTest extends \WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		Installer::run();
	}

	public function test_build_description_keeps_typed_text_and_truncates(): void {
		$post = array(
			'id'      => 1,
			'content' => 'Hello world &amp; I <3 this -> great! This is a long description that exceeds the 160 character cap so we can verify the truncation logic keeps the ellipsis at the end without breaking words in half mid-sentence ever.',
		);

		$out = SinglePostMeta::build_description( $post );

		$this->assertStringContainsString( 'I <3 this -> great', $out, 'Plain text is not stripped.' );
		$this->assertLessThanOrEqual( 161, mb_strlen( $out ) ); // 160 + ellipsis.
		$this->assertStringEndsWith( '…', $out );
	}

	public function test_build_description_falls_back_to_site_description_when_empty(): void {
		update_option( 'blogdescription', 'A test site.' );
		$post = array(
			'id'      => 1,
			'content' => '',
		);

		$out = SinglePostMeta::build_description( $post );

		$this->assertSame( 'A test site.', $out );
	}

	public function test_build_document_title_uses_author_name(): void {
		$user_id = self::factory()->user->create( array( 'display_name' => 'Alice Adams' ) );
		$post    = array(
			'id'      => 99,
			'user_id' => $user_id,
			'content' => 'Short note',
		);

		$title = SinglePostMeta::build_document_title( $post );

		$this->assertStringContainsString( 'Alice Adams', $title );
		$this->assertStringContainsString( 'Short note', $title );
	}

	public function test_build_document_title_truncates_long_content(): void {
		$user_id = self::factory()->user->create( array( 'display_name' => 'Author Name' ) );
		$post    = array(
			'id'      => 100,
			'user_id' => $user_id,
			'content' => str_repeat( 'lorem ipsum dolor sit amet ', 20 ),
		);

		$title = SinglePostMeta::build_document_title( $post );

		// Title excerpt portion is capped to 60 + ellipsis; full string should
		// also include the leading "Author Name: " prefix so length is bounded.
		$this->assertLessThan( 200, mb_strlen( $title ) );
		$this->assertStringContainsString( 'Author Name', $title );
		$this->assertStringContainsString( '…', $title );
	}

	public function test_emit_for_post_registers_wp_head_callback(): void {
		$post = array(
			'id'         => 1,
			'user_id'    => 1,
			'content'    => 'Indexed text',
			'privacy'    => 'public',
			'created_at' => '2026-05-22 10:00:00',
		);

		SinglePostMeta::emit_for_post( $post );

		$this->assertTrue( has_action( 'wp_head' ) > 0 );
	}

	/**
	 * Head meta for a guest (what link scrapers and search engines see): a
	 * members-only post shares only its teaser, a public post its full text.
	 *
	 * @return void
	 */
	public function test_members_only_post_shares_no_body_but_public_post_does(): void {
		$seen    = array();
		$capture = static function ( array $descriptor ) use ( &$seen ): array {
			$seen[] = $descriptor;
			return $descriptor;
		};
		add_filter( 'buddynext_head_meta', $capture );
		$reset = new \ReflectionProperty( \BuddyNext\Core\HeadMeta::class, 'emitted' );
		wp_set_current_user( 0 );

		$secret = 'Members only body that must never reach a link preview or a search engine snippet';
		SinglePostMeta::emit_for_post(
			array(
				'id'           => 10,
				'user_id'      => 1,
				'content'      => $secret,
				'privacy'      => 'public',
				'members_only' => 1,
				'created_at'   => '2026-05-22 10:00:00',
			)
		);
		$reset->setValue( null, false );
		SinglePostMeta::emit_for_post(
			array(
				'id'         => 11,
				'user_id'    => 1,
				'content'    => 'Public post everyone may share',
				'privacy'    => 'public',
				'created_at' => '2026-05-22 10:00:00',
			)
		);
		$reset->setValue( null, false );
		remove_filter( 'buddynext_head_meta', $capture );

		$this->assertStringNotContainsString( 'search engine snippet', $seen[0]['description'] . $seen[0]['title'] );
		$this->assertStringContainsString( 'Public post everyone may share', $seen[1]['description'] );
	}

	/**
	 * A followers-only or private post adds no robots rule: only a viewer who may read it reaches the
	 * permalink, and a guest (every crawler) is answered 404 before this runs.
	 *
	 * @return void
	 */
	public function test_a_restricted_post_adds_no_robots_rule(): void {
		$reset = new \ReflectionProperty( \BuddyNext\Core\HeadMeta::class, 'emitted' );
		foreach ( array( 'followers', 'connections', 'private' ) as $i => $privacy ) {
			$reset->setValue( null, false );
			SinglePostMeta::emit_for_post(
				array(
					'id'         => 20 + $i,
					'user_id'    => 1,
					'content'    => 'Only for some readers',
					'privacy'    => $privacy,
					'created_at' => '2026-05-22 10:00:00',
				)
			);
			$this->assertArrayNotHasKey( 'noindex', (array) apply_filters( 'wp_robots', array() ), $privacy );
			$this->assertSame( 'index, follow', apply_filters( 'wpseo_robots', 'index, follow' ), $privacy );
		}
		$reset->setValue( null, false );
	}
}
