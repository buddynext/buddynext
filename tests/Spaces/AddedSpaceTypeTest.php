<?php
/**
 * A space type added with the buddynext_space_types filter keeps its rules.
 *
 * @package BuddyNext\Tests
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Spaces;

use BuddyNext\Core\Installer;
use BuddyNext\Spaces\SpaceCategoryService;
use BuddyNext\Spaces\SpaceTypeRegistry;
use WP_REST_Request;

/**
 * Basecamp 10631630284: the column was an ENUM of the three built-in types, so an added type
 * was stored as '' and '' was read as open. A private, invite-only space let anyone join and read.
 *
 * @covers \BuddyNext\Spaces\SpaceTypeRegistry
 */
class AddedSpaceTypeTest extends \WP_UnitTestCase {

	private int $owner;
	private int $stranger;

	public function set_up(): void {
		parent::set_up();
		Installer::run();
		$this->owner    = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->stranger = self::factory()->user->create();
		add_filter( 'buddynext_space_types', array( $this, 'add_types' ) );
		$this->forget_types();
	}

	public function tear_down(): void {
		remove_filter( 'buddynext_space_types', array( $this, 'add_types' ) );
		$this->forget_types();
		parent::tear_down();
	}

	/**
	 * @param array<string,array<string,string>> $types Types.
	 * @return array<string,array<string,string>>
	 */
	public function add_types( array $types ): array {
		$rules = static fn( string $visibility, string $join ): array => array(
			'label'      => ucfirst( $visibility ),
			'tone'       => 'warn',
			'visibility' => $visibility,
			'join'       => $join,
		);
		return $types + array(
			'club'                 => $rules( 'private', 'invite' ),
			'cellar'               => $rules( 'secret', 'invite' ),
			'plaza'                => $rules( 'public', 'direct' ),
			str_repeat( 'x', 51 ) => $rules( 'public', 'direct' ),
		);
	}

	/** The registry keeps its map for the request; the test changes the filter within one. */
	private function forget_types(): void {
		$types = new \ReflectionProperty( SpaceTypeRegistry::class, 'types' );
		$types->setAccessible( true );
		$types->setValue( SpaceTypeRegistry::instance(), null );
		wp_cache_flush();
	}

	/**
	 * @param array<string,mixed> $params Body or query.
	 */
	private function call( int $user, string $method, string $path, array $params = array() ): \WP_REST_Response {
		wp_set_current_user( $user );
		$request = new WP_REST_Request( $method, '/buddynext/v1' . $path );
		foreach ( $params as $key => $value ) {
			$request->set_param( $key, $value );
		}
		return rest_do_request( $request );
	}

	private function space( string $type ): int {
		$made = $this->call( $this->owner, 'POST', '/spaces', array( 'name' => 'Space ' . $type, 'type' => $type ) );
		$this->assertSame( array( 201, $type ), array( $made->get_status(), $made->get_data()['type'] ?? null ) );
		return (int) $made->get_data()['id'];
	}

	/** @return int[] Space ids the viewer finds in the directory. */
	private function directory( int $viewer ): array {
		$data = $this->call( $viewer, 'GET', '/spaces', array( 'per_page' => 50 ) )->get_data();
		return array_map( 'intval', array_column( (array) ( $data['items'] ?? $data ), 'id' ) );
	}

	public function test_a_private_invite_only_type_refuses_a_stranger(): void {
		$id    = $this->space( 'club' );
		$space = $this->call( $this->stranger, 'GET', "/spaces/{$id}" );
		$this->assertSame( array( 200, 'club', 'invite' ), array( $space->get_status(), $space->get_data()['type'], $space->get_data()['join_method'] ) );
		$this->assertGreaterThanOrEqual( 400, $this->call( $this->stranger, 'POST', "/spaces/{$id}/join" )->get_status() );
		$this->assertSame( 403, $this->call( $this->stranger, 'GET', "/spaces/{$id}/feed" )->get_status() );
		$this->assertContains( $id, $this->directory( $this->stranger ), 'Private is discoverable.' );
	}

	public function test_a_hidden_and_a_public_type_follow_their_visibility(): void {
		$hidden = $this->space( 'cellar' );
		$public = $this->space( 'plaza' );
		$this->assertSame( 404, $this->call( $this->stranger, 'GET', "/spaces/{$hidden}/feed" )->get_status() );
		$this->assertSame( 200, $this->call( $this->stranger, 'GET', "/spaces/{$public}/feed" )->get_status() );
		$seen = $this->directory( $this->stranger );
		$this->assertContains( $public, $seen );
		$this->assertNotContains( $hidden, $seen );
		$this->assertFalse( SpaceTypeRegistry::instance()->is_valid( str_repeat( 'x', 51 ) ), 'Longer than the column.' );
	}

	public function test_a_type_that_is_no_longer_registered_is_not_open(): void {
		global $wpdb;
		$gone  = $this->space( 'plaza' );
		$empty = $this->space( 'club' );
		$wpdb->update( $wpdb->prefix . 'bn_spaces', array( 'type' => '' ), array( 'id' => $empty ) ); // As older versions stored it.
		$category = ( new SpaceCategoryService() )->create( array( 'name' => 'Added types' ) );
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}bn_spaces SET category_id = %d WHERE id IN ( %d, %d )", $category, $gone, $empty ) );
		remove_filter( 'buddynext_space_types', array( $this, 'add_types' ) );
		$this->forget_types();

		$seen = $this->directory( $this->stranger );
		foreach ( array( $gone, $empty ) as $id ) {
			$this->assertSame( 404, $this->call( $this->stranger, 'GET', "/spaces/{$id}/feed" )->get_status() );
			$this->assertGreaterThanOrEqual( 400, $this->call( $this->stranger, 'POST', "/spaces/{$id}/join" )->get_status() );
			$this->assertNotContains( $id, $seen );
			$this->assertSame( 200, $this->call( $this->owner, 'GET', "/spaces/{$id}/feed" )->get_status(), 'Its members keep access.' );
		}
		$counts = array_column( ( new SpaceCategoryService() )->get_all_with_counts( true ), 'space_count', 'id' );
		$this->assertSame( 0, (int) ( $counts[ $category ] ?? -1 ), 'Not counted for the directory.' );
		$this->assertContains( $gone, $this->directory( $this->owner ) );
	}
}
