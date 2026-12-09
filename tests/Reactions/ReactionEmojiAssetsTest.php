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

	public function test_the_script_leaves_reduced_motion_alone(): void {
		$js = (string) file_get_contents( BUDDYNEXT_DIR . 'assets/js/feed/post-card.js' );
		$this->assertMatchesRegularExpression( '/function bnAnimatePicker\( picker \) \{\s*if \( ! picker \|\| bnReducedMotion\(\) \)/', $js );
		$this->assertMatchesRegularExpression( '/function bnBurst\( el \) \{\s*if \( ! el \|\| bnReducedMotion\(\) \)/', $js );
		$css = (string) file_get_contents( BUDDYNEXT_DIR . 'assets/css/bn-feed.css' );
		$this->assertStringContainsString( '@media (prefers-reduced-motion: reduce)', $css );
	}

	public function test_the_picker_opens_from_its_trigger_with_40px_targets_and_the_still_waits_for_the_animation(): void {
		$css = (string) file_get_contents( BUDDYNEXT_DIR . 'assets/css/bn-feed.css' );
		$this->assertStringContainsString( "left: auto;\n\tinset-inline-start: 0;\n\ttransform: none;\n\twidth: max-content;", $css, 'Anchored to the trigger with a logical edge, so RTL mirrors.' );
		$this->assertStringContainsString( "min-inline-size: var(--bn-tap, 40px);\n\tmin-block-size: var(--bn-tap, 40px);", $css );
		$js = (string) file_get_contents( BUDDYNEXT_DIR . 'assets/js/feed/post-card.js' );
		// A file that opens on a near-neutral frame is hidden behind the still until it has been running a moment.
		$this->assertStringContainsString( "slot.style.backgroundImage    = 'url(\"' + still + '\")';", $js );
		$this->assertStringContainsString( "img.style.opacity = '0';", $js );
		// ...and only until then: a still left behind the animation showed two faces per reaction.
		$this->assertStringContainsString( "slot.style.backgroundImage = '';", $js );
	}

	public function test_a_count_pill_and_a_comment_face_carry_the_animated_file_only_with_an_add_on(): void {
		$this->assertStringNotContainsString( 'data-animated-src', buddynext_get_emoji( 'love', 'bn-post-card__reaction-emoji', '', true ), 'Pro off: the pill stays a still with nothing to fetch.' );
		add_filter( 'buddynext_emoji_animated_url', static fn( $url, $slug ) => 'https://example.test/' . $slug . '.webp', 10, 2 );
		$this->assertStringContainsString( 'data-animated-src="https://example.test/love.webp"', buddynext_get_emoji( 'love', 'bn-post-card__reaction-emoji', '', true ) );
		$this->assertStringNotContainsString( 'data-animated-src', buddynext_get_emoji( 'love', 'bn-post-card__reaction-emoji', '' ), 'The who-reacted list and messages call it without the flag and stay stills.' );
	}

	public function test_hover_animation_waits_for_a_pointer_and_loads_nothing_at_page_load(): void {
		$js = (string) file_get_contents( BUDDYNEXT_DIR . 'assets/js/feed/post-card.js' );
		// Touch, no hover, and reduced motion stay still; an error never reaches the click.
		$this->assertMatchesRegularExpression( "/'touch' === e\.pointerType \|\| bnReducedMotion\(\) \|\| ! window\.matchMedia\( '\(hover: hover\)' \)\.matches/", $js );
		$this->assertMatchesRegularExpression( '/function bnLiveOn.*?try \{.*?\} catch/s', $js );
		// The file is requested only from a pointer or focus handler, never at load.
		$this->assertSame( 1, substr_count( $js, 'probe.src = face.url;' ) );
		$this->assertStringNotContainsString( 'rel="preload"', (string) file_get_contents( BUDDYNEXT_DIR . 'templates/parts/post-reaction-summary.php' ) );
		$this->assertStringNotContainsString( 'preload', (string) file_get_contents( BUDDYNEXT_DIR . 'includes/Core/IconService.php' ) );
		$css = (string) file_get_contents( BUDDYNEXT_DIR . 'assets/css/bn-feed.css' );
		$this->assertMatchesRegularExpression( '/@media \(prefers-reduced-motion: reduce\), \(hover: none\) \{\s*\.bn-emoji-live \{ display: none; \}/', $css );
	}
}
