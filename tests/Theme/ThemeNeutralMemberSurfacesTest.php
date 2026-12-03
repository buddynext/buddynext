<?php // phpcs:disable WordPress.Files.FileName.NotHyphenatedLowercase,WordPress.Files.FileName.InvalidClassFileName,WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- PSR-4 naming; reading our own CSS.
/**
 * Two member surfaces a theme bent out of shape (card 10570368392).
 *
 * The search page's magnifier sat on the typed text: the base
 * `.bn-app input.bn-input` rule out-ranks every leading-icon input's padding, so
 * the start padding has to come through the --bn-input-ps token. A repost's
 * embedded original was a <blockquote>, so a theme's blockquote style (Reign:
 * italic) turned it into a quotation; it is a card, so it is a div.
 *
 * @package BuddyNext\Tests\Theme
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Theme;

use BuddyNext\Core\Installer;
use BuddyNext\Feed\FeedController;
use BuddyNext\Feed\PostService;
use BuddyNext\Feed\ShareService;
use WP_UnitTestCase;

/**
 * Leading-icon input padding token; repost embed markup.
 *
 * @coversNothing
 */
class ThemeNeutralMemberSurfacesTest extends WP_UnitTestCase {

	/**
	 * A stylesheet from assets/css.
	 *
	 * @param string $file File name.
	 * @return string
	 */
	private function css( string $file ): string {
		return (string) file_get_contents( dirname( __DIR__, 2 ) . '/assets/css/' . $file );
	}

	/**
	 * The base input rule reads a start-padding token, and every leading-icon input sets it.
	 *
	 * @return void
	 */
	public function test_leading_icon_inputs_set_the_start_padding_token(): void {
		$this->assertMatchesRegularExpression(
			'/\.bn-app input\.bn-input\s*\{[^}]*padding-inline:\s*var\(--bn-input-ps,/',
			$this->css( 'bn-base.css' ),
			'The base input rule pins the start padding, so a leading icon overlaps the text.'
		);
		$this->assertMatchesRegularExpression( '/\.bn-search-hero__input\.bn-input\s*\{[^}]*--bn-input-ps:/', $this->css( 'bn-search.css' ), 'Search page input sets no --bn-input-ps.' );
		$this->assertMatchesRegularExpression( '/\.bn-input\.bn-search-input\s*\{[^}]*--bn-input-ps:/', $this->css( 'blocks.css' ), 'Search bar block input sets no --bn-input-ps.' );
	}

	/**
	 * The repost's embedded original renders as a div, never a blockquote.
	 *
	 * @return void
	 */
	public function test_repost_embed_is_not_a_blockquote(): void {
		Installer::run();
		$author = self::factory()->user->create();
		$sharer = self::factory()->user->create();
		$posts  = new PostService();
		$orig   = $posts->create( $author, array( 'content' => 'Original words' ) );
		$card   = ( new ShareService() )->share( $sharer, $orig, '' );
		$this->assertIsInt( $card );

		$html = FeedController::render_card_html( (array) $posts->get( $card ), $sharer, 'home' );

		$this->assertStringContainsString( 'bn-post-card__shared-embed', $html, 'The repost rendered no embed.' );
		$this->assertDoesNotMatchRegularExpression( '/<blockquote[^>]*bn-post-card__shared/', $html, 'The repost embed is a blockquote; themes style it as a quotation.' );
	}
}
