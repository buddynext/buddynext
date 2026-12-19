<?php // phpcs:disable WordPress.Files.FileName.NotHyphenatedLowercase,WordPress.Files.FileName.InvalidClassFileName -- PSR-4 naming used throughout this plugin.
/**
 * Widget headings and page titles each share one style.
 *
 * @package BuddyNext\Tests\Theme
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Theme;

/**
 * Each screen styled its own heading, so one sidebar mixed UI caps with 10px
 * monospace and seven page titles came in four sizes. bn-base.css owns their
 * typography; other stylesheets keep only layout for them.
 *
 * @coversNothing
 */
class HeadingVoiceTest extends \WP_UnitTestCase {

	/**
	 * Only bn-base.css sets a font on a widget-heading class.
	 *
	 * @return void
	 */
	public function test_only_the_base_rule_styles_widget_heading_type(): void {
		$this->assert_only_base_sets_type( array( 'bn-sidebar-card__header', 'bn-widget-title', 'bn-notif-sidecard__head', 'bn-this-week-stats__title' ) );
	}

	/**
	 * Only bn-base.css sets a font on a page-title class, Pro's stylesheets included.
	 *
	 * @return void
	 */
	public function test_only_the_base_rule_styles_page_title_type(): void {
		$this->assert_only_base_sets_type(
			array( 'bn-section-head__title', 'bn-bookmarks__title', 'bn-lb-title', 'bn-settings__title', 'bn-mod-title', 'bn-membership-header__title' ),
			(array) glob( dirname( BUDDYNEXT_DIR ) . '/buddynext-pro/assets/css/bn-*.css' )
		);
	}

	/**
	 * Fails when a stylesheet other than bn-base.css sets a font on one of the classes.
	 *
	 * @param string[] $classes Heading classes.
	 * @param string[] $extra   More stylesheets to scan.
	 * @return void
	 */
	private function assert_only_base_sets_type( array $classes, array $extra = array() ): void {
		$files = array_merge( (array) glob( BUDDYNEXT_DIR . 'assets/css/bn-*.css' ), $extra );
		foreach ( $files as $file ) {
			if ( str_ends_with( $file, '.min.css' ) || str_ends_with( $file, '/buddynext/assets/css/bn-base.css' ) ) {
				continue;
			}
			$css = (string) preg_replace( '#/\*.*?\*/#s', '', (string) file_get_contents( $file ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			preg_match_all( '/([^{}]+)\{([^{}]*)\}/', $css, $rules, PREG_SET_ORDER );
			foreach ( $rules as $rule ) {
				foreach ( $classes as $class ) {
					if ( preg_match( '/\.' . $class . '(?![\w-])/', $rule[1] ) ) {
						$this->assertDoesNotMatchRegularExpression( '/font-(family|size|weight)\s*:/', $rule[2], basename( $file ) . ' restyles .' . $class );
					}
				}
			}
		}
	}
}
