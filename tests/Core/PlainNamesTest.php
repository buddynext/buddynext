<?php
/**
 * Tests that names leave BuddyNext's REST answers as typed.
 *
 * @package BuddyNext\Tests\Core
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Core;

use BuddyNext\Core\PlainNames;

/**
 * A member called "Smith & Sons" is stored as "Smith &amp; Sons".
 *
 * @covers \BuddyNext\Core\PlainNames
 */
class PlainNamesTest extends \WP_UnitTestCase {

	/**
	 * The member search answers the name as typed; the stored name keeps its form.
	 *
	 * @return void
	 */
	public function test_member_search_answers_the_name_as_typed(): void {
		$id = self::factory()->user->create( array( 'display_name' => 'Smith &amp; Sons' ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$request = new \WP_REST_Request( 'GET', '/buddynext/v1/search/members' );
		$request->set_query_params( array( 'q' => 'Smith' ) );
		$json = (string) wp_json_encode( rest_do_request( $request )->get_data(), JSON_UNESCAPED_SLASHES );

		$this->assertStringContainsString( 'Smith & Sons', $json );
		$this->assertStringNotContainsString( '&amp;', $json );
		$this->assertSame( 'Smith &amp; Sons', get_userdata( $id )->display_name );
	}

	/**
	 * A Space's member list finds the name as typed.
	 *
	 * @return void
	 */
	public function test_space_member_list_finds_the_name_as_typed(): void {
		$owner = self::factory()->user->create( array( 'display_name' => 'Smith &amp; Sons' ) );
		wp_set_current_user( $owner );
		$space = buddynext_service( 'spaces' )->create( $owner, array( 'name' => 'Names', 'slug' => 'names', 'type' => 'open' ) );
		$this->assertIsInt( $space );

		$request = new \WP_REST_Request( 'GET', '/buddynext/v1/spaces/' . $space . '/members' );
		$request->set_query_params( array( 'search' => 'Smith & S' ) );

		$this->assertStringContainsString( 'Smith & Sons', (string) wp_json_encode( rest_do_request( $request )->get_data() ) );
	}

	/**
	 * Only names are decoded, at any depth, and a name already as typed is kept.
	 *
	 * @return void
	 */
	public function test_only_names_are_decoded_and_the_source_is_untouched(): void {
		$row = (object) array( 'sender_name' => 'R&amp;D' );
		$out = PlainNames::decode(
			array(
				'rows'     => array( $row ),
				'nickname' => 'S&amp;S',
				'name'     => 'a<b & c',
				'content'  => 'R&amp;D',
			)
		);

		$this->assertSame( 'R&D', $out['rows'][0]->sender_name );
		$this->assertSame( 'S&S', $out['nickname'] );
		$this->assertSame( 'a<b & c', $out['name'] );
		$this->assertSame( 'R&amp;D', $out['content'], 'Text that is not a name is left as sent.' );
		$this->assertSame( 'R&amp;D', $row->sender_name, 'A row a cache may hold is not changed.' );
	}

	/**
	 * Answers of other plugins are left alone.
	 *
	 * @return void
	 */
	public function test_other_namespaces_are_left_alone(): void {
		$response = new \WP_REST_Response( array( 'name' => 'R&amp;D' ) );
		$result   = PlainNames::filter_rest_response( $response, null, new \WP_REST_Request( 'GET', '/wp/v2/users' ) );

		$this->assertSame( 'R&amp;D', $result->get_data()['name'] );
	}
}
