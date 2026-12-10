<?php
/**
 * The live slug probe answers for the slug the save will store, and refuses one with nothing left.
 *
 * @package BuddyNext\Tests\Admin
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Admin;

/**
 * @covers \BuddyNext\Admin\SlugCheckController::check_slug
 */
class SlugCheckControllerTest extends \WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		do_action( 'rest_api_init' );
	}

	private function probe( string $slug ): array {
		$request = new \WP_REST_Request( 'GET', '/buddynext/v1/admin/slug-check' );
		$request->set_param( 'slug', $slug );
		$request->set_param( 'context', 'spaces' );
		return (array) rest_get_server()->dispatch( $request )->get_data();
	}

	public function test_it_names_the_form_the_save_stores(): void {
		$data = $this->probe( 'Bad Slug Zq!' );
		$this->assertSame( 'bad-slug-zq', $data['slug'] );
		$this->assertSame( 'free', $data['status'] );
	}

	public function test_a_slug_with_nothing_valid_left_is_invalid_not_free(): void {
		$this->assertSame( 'invalid', $this->probe( '!!!' )['status'] );
	}
}
