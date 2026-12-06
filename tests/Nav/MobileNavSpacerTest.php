<?php
/**
 * The fixed mobile bar is cleared once, at the very end of the document.
 *
 * The bar is `position: fixed` over the bottom of the viewport, so whatever sits at the
 * end of the page (the theme's footer) needs room to scroll above it. Guessing theme
 * footer markup missed Divi's Theme Builder footer and block-theme footers; the spacer
 * printed last on wp_footer works on every theme.
 *
 * @package BuddyNext\Tests\Nav
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Nav;

use WP_UnitTestCase;

/**
 * Spacer emission and its stylesheet rule.
 *
 * @coversNothing
 */
class MobileNavSpacerTest extends WP_UnitTestCase {

	private const SPACER = 'class="bn-mobile-nav-spacer"';

	/**
	 * Start from an empty wp_footer so only what these tests add runs (core's own
	 * callbacks print scripts and deprecation notices); the hook is restored after.
	 */
	public function set_up(): void {
		parent::set_up();
		remove_all_actions( 'wp_footer' );
	}

	/**
	 * Run wp_footer and return what it printed.
	 *
	 * @return string
	 */
	private function footer_output(): string {
		ob_start();
		do_action( 'wp_footer' );
		return (string) ob_get_clean();
	}

	public function test_hub_bar_prints_one_spacer_after_everything_else_in_the_footer(): void {
		// A theme or plugin printing late in wp_footer must still sit above the spacer.
		add_action(
			'wp_footer',
			static function (): void {
				echo '<div class="late-footer-output"></div>';
			},
			999
		);

		ob_start();
		buddynext_get_template( 'partials/nav.php', array( 'bn_nav_active' => '' ) );
		ob_end_clean();

		$footer = $this->footer_output();

		$this->assertSame( 1, substr_count( $footer, self::SPACER ) );
		$this->assertGreaterThan( strpos( $footer, 'late-footer-output' ), strpos( $footer, self::SPACER ), 'the spacer is printed last' );
		$this->assertStringContainsString( 'aria-hidden="true"', $footer );
	}

	public function test_bar_rendered_inside_wp_footer_still_gets_its_spacer(): void {
		// The Jetonomy bridge prints the bar from wp_footer itself (priority 10).
		add_action(
			'wp_footer',
			static function (): void {
				buddynext_get_template( 'partials/mobile-nav.php' );
			}
		);

		$footer = $this->footer_output();

		$this->assertSame( 1, substr_count( $footer, self::SPACER ) );
		$this->assertGreaterThan( strpos( $footer, 'class="bn-mobile-nav"' ), strpos( $footer, self::SPACER ) );
	}

	public function test_no_bar_no_spacer(): void {
		$this->assertStringNotContainsString( self::SPACER, $this->footer_output() );
	}

	public function test_spacer_is_sized_only_where_the_bar_shows(): void {
		$css = (string) file_get_contents( dirname( __DIR__, 2 ) . '/assets/css/bn-base.css' );

		$this->assertMatchesRegularExpression( '/\.bn-mobile-nav-spacer\s*\{\s*display:\s*none;\s*\}/', $css, 'hidden by default (desktop)' );
		$this->assertMatchesRegularExpression(
			'/@media \(max-width: 768px\) \{\s*\.bn-mobile-nav-spacer\s*\{\s*display:\s*block;\s*block-size:\s*calc\(var\(--bn-mobile-nav-h[^;]*;\s*\}\s*\.bn-mobile-nav\s*\{\s*display:\s*flex;/',
			$css,
			'shown at the same breakpoint as the bar, sized to the bar'
		);
	}
}
