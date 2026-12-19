<?php
/**
 * The six reaction stills are vendored Noto Emoji with a known source, and only a picker's image may carry the
 * animated version an add-on supplies.
 *
 * @package BuddyNext\Tests\Reactions
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Reactions;

use BuddyNext\Comments\CommentThread;
use BuddyNext\Core\IconService;

/**
 * @covers \BuddyNext\Core\IconService
 * @covers \BuddyNext\Comments\CommentThread::reaction_set
 */
class ReactionEmojiAssetsTest extends \WP_UnitTestCase {

	private const SLUGS = array( 'like', 'love', 'haha', 'wow', 'sad', 'angry' );

	public function test_each_still_is_the_noto_file_listed_in_the_notice(): void {
		$notice = (string) file_get_contents( BUDDYNEXT_DIR . 'assets/emoji/NOTICE' );
		$this->assertStringContainsString( 'Copyright 2013 Google, Inc.', $notice );
		$this->assertStringContainsString( 'https://github.com/googlefonts/noto-emoji', $notice );
		$this->assertStringContainsString( 'Apache License', $notice );
		$this->assertStringContainsString( 'Version 2.0, January 2004', $notice );
		foreach ( self::SLUGS as $slug ) {
			$file = BUDDYNEXT_DIR . 'assets/emoji/' . $slug . '.svg';
			$this->assertFileExists( $file );
			$this->assertStringContainsString( hash_file( 'sha256', $file ) . '  ' . $slug . '.svg', $notice, $slug . ' must be the file the notice lists, unedited.' );
			$this->assertStringContainsString( 'viewBox="0 0 128 128"', (string) file_get_contents( $file ), 'Noto SVGs are 128 units.' );
		}
	}

	public function test_a_changed_still_no_longer_matches_the_notice(): void {
		$notice  = (string) file_get_contents( BUDDYNEXT_DIR . 'assets/emoji/NOTICE' );
		$edited  = hash( 'sha256', (string) file_get_contents( BUDDYNEXT_DIR . 'assets/emoji/like.svg' ) . ' ' );
		$this->assertStringNotContainsString( $edited . '  like.svg', $notice, 'The check can fail: an edited file has another hash.' );
	}

	public function test_the_readme_credits_noto_and_the_licence_ships_with_the_files(): void {
		$readme = (string) file_get_contents( BUDDYNEXT_DIR . 'readme.txt' );
		$this->assertMatchesRegularExpression( '/== Credits ==.*Noto Emoji.*Apache License 2\.0/s', $readme );
		$this->assertStringContainsString( 'assets/emoji/NOTICE', $readme );
	}

	public function test_without_an_add_on_nothing_is_animated(): void {
		foreach ( self::SLUGS as $slug ) {
			$this->assertSame( '', IconService::emoji_animated_url( $slug ) );
			$this->assertStringNotContainsString( 'data-animated-src', IconService::render_emoji( $slug, '', '', true ), 'Pro off: stills only.' );
		}
		foreach ( CommentThread::reaction_set( 0 ) as $row ) {
			$this->assertSame( '', $row['animated_url'] );
		}
	}

	public function test_only_a_pickers_image_carries_the_animated_file(): void {
		add_filter( 'buddynext_emoji_animated_url', static fn( $url, $slug ) => 'https://example.test/' . $slug . '.webp', 10, 2 );
		$this->assertStringContainsString( 'data-animated-src="https://example.test/like.webp"', IconService::render_emoji( 'like', '', '', true ) );
		$this->assertStringNotContainsString( 'data-animated-src', IconService::render_emoji( 'like', '', '' ), 'A summary or reactor image never animates.' );
		$this->assertStringContainsString( 'emoji/like.svg', IconService::render_emoji( 'like', '', '', true ), 'The still stays the src.' );
		$this->assertSame( '', IconService::render_emoji( 'not-a-reaction', '', '', true ), 'No still, no image.' );
		$row = CommentThread::reaction_set( 0 )[0] ?? null;
		if ( null !== $row ) {
			$this->assertStringStartsWith( 'https://example.test/', $row['animated_url'] );
		}
	}

	public function test_a_count_pill_and_a_comment_face_carry_the_animated_file_only_with_an_add_on(): void {
		$this->assertStringNotContainsString( 'data-animated-src', buddynext_get_emoji( 'love', 'bn-post-card__reaction-emoji', '', true ), 'Pro off: the pill stays a still with nothing to fetch.' );
		add_filter( 'buddynext_emoji_animated_url', static fn( $url, $slug ) => 'https://example.test/' . $slug . '.webp', 10, 2 );
		$this->assertStringContainsString( 'data-animated-src="https://example.test/love.webp"', buddynext_get_emoji( 'love', 'bn-post-card__reaction-emoji', '', true ) );
		$this->assertStringNotContainsString( 'data-animated-src', buddynext_get_emoji( 'love', 'bn-post-card__reaction-emoji', '' ), 'The who-reacted list and messages call it without the flag and stay stills.' );
	}
}
