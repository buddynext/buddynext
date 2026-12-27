<?php // phpcs:disable WordPress.Files.FileName.NotHyphenatedLowercase,WordPress.Files.FileName.InvalidClassFileName -- PSR-4 naming used throughout this plugin.
/**
 * The admin brand bar under a site's own brand.
 *
 * @package BuddyNext\Tests\Admin
 * @since 1.3.6
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Admin;

use BuddyNext\Admin\AdminHub;

/**
 * A rebranded site shows its own name and no BuddyNext mark or version.
 *
 * @covers \BuddyNext\Admin\AdminHub::render_brand_bar
 */
class BrandBarTest extends \WP_UnitTestCase {

	/**
	 * Render the bar.
	 */
	private function bar(): string {
		$hub    = ( new \ReflectionClass( AdminHub::class ) )->newInstanceWithoutConstructor();
		$method = new \ReflectionMethod( AdminHub::class, 'render_brand_bar' );
		ob_start();
		$method->invoke( $hub );
		return (string) ob_get_clean();
	}

	/**
	 * The brand name replaces the BuddyNext mark and version.
	 */
	public function test_a_rebranded_site_shows_its_own_name(): void {
		$this->assertStringContainsString( BUDDYNEXT_VERSION, $this->bar() );

		add_filter( 'buddynext_brand_name', static fn() => 'Gardeners Hub' );
		$bar = $this->bar();
		$this->assertStringContainsString( 'Gardeners Hub', $bar );
		$this->assertStringNotContainsString( BUDDYNEXT_VERSION, $bar );
	}
}
