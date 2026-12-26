<?php
/**
 * A space's name, description and rules keep "<" as typed, on create and on edit.
 *
 * @package BuddyNext\Tests\Spaces
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Spaces;

use BuddyNext\Spaces\SpaceService;
use WP_REST_Request;

/**
 * @covers \BuddyNext\Spaces\SpaceController
 */
class SpaceTypedTextTest extends \WP_UnitTestCase {

	private const TYPED  = 'a<b & c, 5<6 and 7>6 end';
	private const STORED = 'a&lt;b & c, 5&lt;6 and 7>6 end';

	public function set_up(): void {
		parent::set_up();
		do_action( 'rest_api_init' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	private function call( string $method, string $route, array $params ): array {
		$request = new WP_REST_Request( $method, '/buddynext/v1' . $route );
		foreach ( $params as $key => $value ) {
			$request->set_param( $key, $value );
		}
		$response = rest_do_request( $request );
		$this->assertLessThan( 300, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		return (array) $response->get_data();
	}

	private function create( string $name = self::TYPED ): int {
		$space = $this->call(
			'POST',
			'/spaces',
			array(
				'name'        => $name,
				'slug'        => 'typed-' . strtolower( wp_generate_password( 6, false, false ) ),
				'type'        => 'open',
				'description' => self::TYPED,
			)
		);
		return (int) $space['id'];
	}

	public function test_create_and_edit_keep_the_text_and_a_second_save_changes_nothing(): void {
		$id = $this->create();
		for ( $save = 0; $save < 3; $save++ ) {
			$row = ( new SpaceService() )->get( $id );
			$this->assertSame( self::STORED, $row['name'] );
			$this->assertSame( self::STORED, $row['description'] );

			$shown = $this->call( 'GET', '/spaces/' . $id, array() );
			$this->assertSame( self::TYPED, $shown['name'], 'A client shows the name as plain text.' );

			$this->call(
				'PUT',
				'/spaces/' . $id,
				array(
					'name'        => $shown['name'],
					'description' => $save ? self::TYPED : $shown['description'],
					'rules'       => self::TYPED . "\nline two",
				)
			);
		}
		$this->assertSame( self::STORED . "\nline two", ( new SpaceService() )->get( $id )['rules'] );
	}

	public function test_a_script_tag_is_shown_as_text(): void {
		$row = ( new SpaceService() )->get( $this->create( '<script>alert(1)</script> club' ) );
		$this->assertSame( '&lt;script>alert(1)&lt;/script> club', $row['name'] );
		$this->assertStringNotContainsString( '<', $row['name'] . $row['description'] );
	}

	public function test_the_directory_sends_the_name_as_typed(): void {
		$id    = $this->create();
		$names = array_column( $this->call( 'GET', '/spaces', array( 'mine' => '1' ) ), 'name', 'id' );
		$this->assertSame( self::TYPED, $names[ $id ] );
	}

	public function test_a_long_name_is_not_cut_inside_a_code(): void {
		$service = new SpaceService();
		$id      = $this->create();
		$service->update( $id, get_current_user_id(), array( 'name' => str_repeat( 'x', 98 ) . '&lt;3' ) );
		$row = $service->get( $id );
		$this->assertSame( str_repeat( 'x', 98 ), $row['name'] );
	}

	public function test_html_from_an_import_still_loses_its_tags(): void {
		$id = (int) ( new SpaceService() )->create(
			get_current_user_id(),
			array(
				'name'        => 'Imported',
				'slug'        => 'imported-typed',
				'type'        => 'open',
				'description' => '<p>Hello <b>all</b></p>',
			)
		);
		$this->assertSame( 'Hello all', ( new SpaceService() )->get( $id )['description'] );
	}
}
