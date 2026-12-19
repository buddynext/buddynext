<?php // phpcs:disable Squiz.Commenting.FunctionComment.Missing -- concise, self-describing test methods.
/**
 * "Post" the noun and "Post" the verb are separate translations.
 *
 * In Dutch the composer's Post tab is "Bericht" (a post) while the submit button
 * is "Plaatsen" (to post). One msgid forced both to the same word.
 *
 * @package BuddyNext\Tests\Feed
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Feed;

use BuddyNext\Core\AssetService;

/**
 * @coversNothing
 */
class PostVerbNounTranslationTest extends \WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		// A stand-in translation: the bare msgid is the noun, the publish button is the verb.
		add_filter(
			'gettext_buddynext',
			static fn( string $translation, string $text ): string => 'Post' === $text ? 'Bericht' : $translation,
			10,
			2
		);
		add_filter(
			'gettext_with_context_buddynext',
			static function ( string $translation, string $text, string $context ): string {
				if ( 'Post' !== $text ) {
					return $translation;
				}
				return 'verb: publish button' === $context ? 'Plaatsen' : ( 'composer mode tab' === $context ? 'Bericht' : $translation );
			},
			10,
			3
		);
	}

	public function test_the_composer_tab_is_the_noun_and_the_submit_button_is_the_verb(): void {
		$uid = self::factory()->user->create( array( 'role' => 'author' ) );
		wp_set_current_user( $uid );
		ob_start();
		buddynext_get_template(
			'partials/composer.php',
			array(
				'space_id'        => null,
				'current_user_id' => $uid,
				'article_tab'     => true,
			)
		);
		$html = (string) ob_get_clean();

		$this->assertMatchesRegularExpression( '/data-mode="post"[^>]*>Bericht<\/button>/s', $html, 'Tab is the noun.' );
		$this->assertMatchesRegularExpression( '/bn-composer__submit-label"[^>]*>Plaatsen</s', $html, 'Submit is the verb.' );
	}

	public function test_the_feed_and_space_submit_strings_sent_to_js_are_the_verb(): void {
		$assets = new AssetService();
		foreach ( array( 'i18n_feed' => 'buddynext/feed', 'i18n_spaces' => 'buddynext/spaces' ) as $method => $namespace ) {
			$call = new \ReflectionMethod( AssetService::class, $method );
			$call->invoke( $assets );
			$this->assertSame( 'Plaatsen', wp_interactivity_state( $namespace )['i18n']['post'], "{$namespace} submit label." );
		}
	}

	public function test_the_lightbox_comment_submit_is_the_verb(): void {
		wp_set_current_user( self::factory()->user->create() );
		ob_start();
		buddynext_get_template( 'partials/media-lightbox.php' );
		$this->assertMatchesRegularExpression( '/<form class="bn-lightbox__comment-form".*?<button type="submit"[^>]*>Plaatsen<\/button>/s', (string) ob_get_clean() );
	}
}
