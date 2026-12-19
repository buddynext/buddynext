<?php // phpcs:disable WordPress.Files.FileName.NotHyphenatedLowercase,WordPress.Files.FileName.InvalidClassFileName -- PSR-4 naming used throughout this plugin.
/**
 * Sidebar widget headings share one style.
 *
 * @package BuddyNext\Tests\Theme
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Theme;

/**
 * Four heading classes drew four styles (two in one Profile sidebar). bn-base.css
 * now owns their typography; other stylesheets keep only spacing for them.
 *
 * @coversNothing
 */
class WidgetHeadingVoiceTest extends \WP_UnitTestCase {

	/**
	 * Only bn-base.css sets a font on a widget-heading class.
	 *
	 * @return void
	 */
	public function test_only_the_base_rule_styles_widget_heading_type(): void {
		$classes = array( 'bn-sidebar-card__header', 'bn-widget-title', 'bn-notif-sidecard__head', 'bn-this-week-stats__title' );
		foreach ( glob( BUDDYNEXT_DIR . 'assets/css/bn-*.css' ) as $file ) {
			if ( str_ends_with( $file, '.min.css' ) || str_ends_with( $file, '/bn-base.css' ) ) {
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
