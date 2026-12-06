<?php
/**
 * A page builder's late template_include override does not replace a BuddyNext hub.
 *
 * Divi's Theme Builder swaps the template at template_include priority 98 when the
 * owner assigns a custom Body to All Pages. Hub routes answer is_page(), so the
 * BuddyNext loader (priority 10) lost and the community page rendered the builder's
 * body instead (card 10535433857). The router re-asserts the same decision late, so
 * a claimed hub keeps its loader while every other page keeps the builder's template.
 *
 * @package BuddyNext\Tests\Core
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Core;

use BuddyNext\Core\PageRouter;
use WP_UnitTestCase;

/**
 * @covers \BuddyNext\Core\PageRouter::use_hub_loader
 */
class HubLoaderPageBuilderTest extends WP_UnitTestCase {

	private const BUILDER_TEMPLATE = '/builder/frontend-body-template.php';

	/**
	 * Stand-in for Divi's priority-98 body override.
	 *
	 * @return string
	 */
	public static function builder_body(): string {
		return self::BUILDER_TEMPLATE;
	}

	public function set_up(): void {
		parent::set_up();
		add_filter( 'template_include', array( self::class, 'builder_body' ), 98 );
	}

	public function tear_down(): void {
		set_query_var( 'bn_hub', '' );
		parent::tear_down();
	}

	public function test_claimed_hub_keeps_its_loader_over_a_late_builder_override(): void {
		wp_set_current_user( self::factory()->user->create() );
		set_query_var( 'bn_hub', 'feed' );

		( new PageRouter() )->dispatch_hub_template();

		$this->assertSame(
			BUDDYNEXT_DIR . 'templates/hub-loader.php',
			apply_filters( 'template_include', get_template_directory() . '/page.php' )
		);
	}

	public function test_plain_page_keeps_the_builder_template(): void {
		set_query_var( 'bn_hub', '' );
		$page = self::factory()->post->create( array( 'post_type' => 'page' ) );
		$this->go_to( get_permalink( $page ) );

		( new PageRouter() )->dispatch_hub_template();

		$this->assertSame( self::BUILDER_TEMPLATE, apply_filters( 'template_include', get_template_directory() . '/page.php' ) );
	}
}
