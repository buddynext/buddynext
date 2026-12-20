<?php
/**
 * Tests for ETag / If-None-Match on the app read routes.
 *
 * @package BuddyNext\Tests\REST
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\REST;

use BuddyNext\Core\Installer;
use BuddyNext\REST\Router;
use BuddyNext\Spaces\SpaceService;
use WP_REST_Request;
use WP_REST_Server;

/**
 * Cross-cutting (BNA-PL-16): the tag is a hash of the final body, nothing stored; the same data
 * answers 304 with no body, changed data answers 200 with a new tag.
 *
 * @covers \BuddyNext\REST\ConditionalGet
 */
class ConditionalGetTest extends \WP_UnitTestCase {

	private int $owner;

	public function set_up(): void {
		parent::set_up();
		Installer::run();
		global $wp_rest_server;
		$wp_rest_server = new WP_REST_Server(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		( new Router() )->register();
		do_action( 'rest_api_init' );

		$this->owner = self::factory()->user->create();
		wp_set_current_user( $this->owner );
	}

	public function tear_down(): void {
		global $wp_rest_server;
		$wp_rest_server = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		parent::tear_down();
	}

	private function get( string $route, string $etag = '' ): \WP_REST_Response {
		$request = new WP_REST_Request( 'GET', '/buddynext/v1' . $route );
		if ( '' !== $etag ) {
			$request->set_header( 'If-None-Match', $etag );
		}

		return rest_get_server()->dispatch( $request );
	}

	/**
	 * @return array<string,string>
	 */
	public function routes(): array {
		return array(
			'space'         => array( 'space' ),
			'space list'    => array( 'spaces' ),
			'space members' => array( 'space_members' ),
			'member spaces' => array( 'member_spaces' ),
			'profile'       => array( 'profile' ),
			'directory'     => array( 'members' ),
		);
	}

	/**
	 * @dataProvider routes
	 */
	public function test_same_data_is_304_and_changed_data_is_200_with_a_new_tag( string $which ): void {
		$space = ( new SpaceService() )->create( $this->owner, array( 'name' => 'Tagged', 'slug' => 'tagged-' . strtolower( wp_generate_password( 6, false ) ) ) );
		$this->assertIsInt( $space );
		$route = array(
			'space'         => "/spaces/{$space}",
			'spaces'        => '/spaces',
			'space_members' => "/spaces/{$space}/members",
			'member_spaces' => "/users/{$this->owner}/spaces",
			'profile'       => "/users/{$this->owner}/profile",
			'members'       => '/members',
		)[ $which ];

		$first = $this->get( $route );
		$this->assertSame( 200, $first->get_status() );
		$etag = (string) ( $first->get_headers()['ETag'] ?? '' );
		$this->assertMatchesRegularExpression( '/^"[0-9a-f]{32}"$/', $etag );
		$this->assertSame( 'private, no-cache', $first->get_headers()['Cache-Control'] ?? '' );

		$same = $this->get( $route, $etag );
		$this->assertSame( 304, $same->get_status(), 'Same data: 304.' );
		$this->assertNull( $same->get_data(), 'A 304 has no body.' );
		$this->assertSame( 304, $this->get( $route, 'W/' . $etag )->get_status(), 'A proxy-weakened tag still matches.' );

		// Change what the route shows.
		if ( 'profile' === $which ) {
			wp_update_user( array( 'ID' => $this->owner, 'display_name' => 'Renamed ' . wp_generate_password( 4, false ) ) );
		} elseif ( 'members' === $which ) {
			self::factory()->user->create();
		} elseif ( 'space_members' === $which ) {
			buddynext_service( 'space_members' )->join( $space, self::factory()->user->create() );
		} else {
			( new SpaceService() )->update( $space, $this->owner, array( 'name' => 'Renamed' ) );
		}
		wp_cache_flush();

		$changed = $this->get( $route, $etag );
		$this->assertSame( 200, $changed->get_status(), 'Changed data: 200.' );
		$this->assertNotSame( $etag, $changed->get_headers()['ETag'] ?? '' );
	}

	public function test_a_route_without_the_flag_is_untouched(): void {
		$response = $this->get( '/feed/home' );
		$this->assertArrayNotHasKey( 'ETag', $response->get_headers() );
	}

	public function test_the_server_clock_is_left_out_of_the_tag(): void {
		$request = new WP_REST_Request( 'GET', '/buddynext/v1/x' );
		$a       = \BuddyNext\REST\ConditionalGet::respond( $request, new \WP_REST_Response( array( 'time' => array( 'server_utc' => '2026-01-01T00:00:00Z' ), 'n' => 1 ) ) );
		$b       = \BuddyNext\REST\ConditionalGet::respond( $request, new \WP_REST_Response( array( 'time' => array( 'server_utc' => '2026-01-01T00:00:09Z' ), 'n' => 1 ) ) );
		$this->assertSame( $a->get_headers()['ETag'], $b->get_headers()['ETag'] );
	}
}
