<?php
/**
 * Shared checks for the per-domain ability parity tests. Only a site administrator
 * may run an ability. Behind that check an ability is only a door onto its REST
 * route: it answers a viewer exactly as the route does, never more and never with
 * a different refusal.
 *
 * @package BuddyNext\Tests\Abilities
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Abilities;

use BuddyNext\Core\Installer;
use BuddyNext\Core\PrivateCommunity;
use WP_REST_Request;

/**
 * Base for tests/Abilities/*ParityTest.php.
 */
abstract class AbilityParityTestCase extends \WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		if ( ! function_exists( 'wp_get_ability' ) ) {
			$this->markTestSkipped( 'WordPress Abilities API requires WP 6.9+.' );
		}
		Installer::run();
	}

	public function tear_down(): void {
		wp_set_current_user( 0 );
		delete_option( PrivateCommunity::OPTION );
		delete_option( 'buddynext_email_verify' );
		delete_option( 'buddynext_email_verify_enabled_at' );
		delete_option( 'buddynext_verify_enforcement' );
		parent::tear_down();
	}

	/**
	 * A plain member.
	 *
	 * @param string $name Display name.
	 * @return int
	 */
	protected function member( string $name = '' ): int {
		return self::factory()->user->create( '' === $name ? array() : array( 'display_name' => $name ) );
	}

	/**
	 * A site administrator.
	 *
	 * @return int
	 */
	protected function admin(): int {
		return self::factory()->user->create( array( 'role' => 'administrator' ) );
	}

	/**
	 * A member held by the account gate (unverified email under full enforcement).
	 *
	 * @return int
	 */
	protected function held_member(): int {
		update_option( 'buddynext_email_verify', 1 );
		update_option( 'buddynext_email_verify_enabled_at', 1 );
		update_option( 'buddynext_verify_enforcement', 'full' );
		return self::factory()->user->create();
	}

	/**
	 * A secret Space owned by $owner.
	 *
	 * @param int $owner Owner (made admin of the space through REST create).
	 * @return int Space ID.
	 */
	protected function secret_space( int $owner ): int {
		$data = $this->rest( $owner, 'POST', '/buddynext/v1/spaces', array( 'name' => 'Secret ' . wp_generate_password( 6, false ), 'type' => 'secret' ) )->get_data();
		$this->assertArrayHasKey( 'id', (array) $data, 'The secret Space fixture is created.' );
		$this->assertSame( 'secret', $data['type'] ?? null, 'The fixture Space is secret.' );
		return (int) $data['id'];
	}

	/**
	 * A REST answer to a viewer.
	 *
	 * @param int                  $viewer Viewer (0 = guest).
	 * @param string               $method HTTP method.
	 * @param string               $path   Route path.
	 * @param array<string, mixed> $params Query (GET, DELETE) or body params.
	 * @return \WP_REST_Response
	 */
	protected function rest( int $viewer, string $method, string $path, array $params = array() ): \WP_REST_Response {
		wp_set_current_user( $viewer );
		$request = new WP_REST_Request( $method, $path );
		if ( in_array( $method, array( 'GET', 'DELETE' ), true ) ) {
			$request->set_query_params( $params );
		} else {
			$request->set_body_params( $params );
		}
		return rest_do_request( $request );
	}

	/**
	 * The ability as the viewer sees it.
	 *
	 * @param int    $viewer Viewer.
	 * @param string $name   Ability name.
	 * @return \WP_Ability
	 */
	protected function ability( int $viewer, string $name ): \WP_Ability {
		wp_set_current_user( $viewer );
		$ability = wp_get_ability( $name );
		$this->assertInstanceOf( \WP_Ability::class, $ability, "$name is registered." );
		return $ability;
	}

	/**
	 * Run an ability as a viewer. A viewer who is not an administrator must be
	 * refused; the route behind the ability is then asked directly, so the parity
	 * checks still cover it for every viewer.
	 *
	 * @param int                  $viewer Viewer.
	 * @param string               $name   Ability name.
	 * @param array<string, mixed> $input  Input (confirm is added where the ability asks for it).
	 * @return mixed
	 */
	protected function run_ability( int $viewer, string $name, array $input = array() ): mixed {
		$ability = $this->ability( $viewer, $name );
		if ( $ability->get_meta_item( 'annotations' )['destructive'] ) {
			$input += array( 'confirm' => true );
		}
		if ( user_can( $viewer, 'manage_options' ) ) {
			return $ability->execute( $input );
		}
		$this->assertFalse( $ability->check_permissions( $input ), "$name refuses everyone but an administrator." );
		$valid = $ability->validate_input( $input );
		if ( is_wp_error( $valid ) ) {
			return $valid;
		}
		wp_set_current_user( $viewer );
		$answer = ( new \ReflectionMethod( \WP_Ability::class, 'do_execute' ) )->invoke( $ability, $input );
		if ( ! is_wp_error( $answer ) ) {
			$this->assertTrue( ( new \ReflectionMethod( \WP_Ability::class, 'validate_output' ) )->invoke( $ability, $answer ), "$name: the answer fits the output schema." );
		}
		return $answer;
	}

	/**
	 * Read parity: the answer equals the REST answer for this viewer.
	 *
	 * @param int                  $viewer Viewer.
	 * @param string               $name   Ability name.
	 * @param array<string, mixed> $input  Ability input.
	 * @param string               $path   REST path the ability stands for.
	 * @param array<string, mixed> $params REST params (defaults to the input).
	 * @param string               $who    Case label.
	 * @param bool                 $list   The ability wraps a bare list as { items, total? }.
	 * @return mixed The ability answer.
	 */
	protected function assert_read_parity( int $viewer, string $name, array $input, string $path, ?array $params, string $who, bool $list = false ): mixed {
		$rest   = $this->rest( $viewer, 'GET', $path, $params ?? $input );
		$answer = $this->run_ability( $viewer, $name, $input );

		if ( $rest->is_error() ) {
			$this->assertWPError( $answer, "$name / $who: REST refuses, so the ability refuses." );
			$this->assertSame( $rest->as_error()->get_error_code(), $answer->get_error_code(), "$name / $who: same refusal." );
			$this->assertSame( $rest->get_status(), (int) ( $answer->get_error_data()['status'] ?? 0 ), "$name / $who: same status." );
			return $answer;
		}

		$this->assertNotWPError( $answer, "$name / $who: REST answers, so the ability answers." );
		$expected = $rest->get_data();
		if ( $list ) {
			$expected = array( 'items' => array_values( (array) $expected ) );
		}
		unset( $expected['per_page'], $expected['total_pages'] ); // An ability names a smaller page.
		$this->assert_part_of( $expected, $answer, "$name / $who" );
		return $answer;
	}

	/**
	 * What an ability answers is what REST answers: every row and value is there. A list
	 * may leave out the fields its schema does not name, and add its own (url, has_more).
	 *
	 * @param array<int|string, mixed> $rest   REST value.
	 * @param array<int|string, mixed> $answer Ability value.
	 * @param string                   $where  Case label.
	 */
	private function assert_part_of( array $rest, array $answer, string $where ): void {
		if ( array_is_list( $rest ) ) {
			$this->assertCount( count( $rest ), $answer, "$where: as many rows as REST." );
		}
		foreach ( $rest as $key => $value ) {
			if ( ! array_key_exists( $key, $answer ) ) {
				$this->assertStringContainsString( '.', $where, "$where: $key is missing." ); // Only a row may be shorter.
				continue;
			}
			if ( is_array( $value ) ) {
				$this->assert_part_of( $value, (array) $answer[ $key ], "$where.$key" );
			} else {
				$this->assertEquals( $value, $answer[ $key ], "$where.$key: as REST answers." );
			}
		}
	}

	/**
	 * Refusal parity for a write: REST refuses this viewer, and so does the ability,
	 * with the route's own code and status.
	 *
	 * @param int                  $viewer Viewer.
	 * @param string               $name   Ability name.
	 * @param array<string, mixed> $input  Ability input.
	 * @param string               $method REST method.
	 * @param string               $path   REST path.
	 * @param array<string, mixed> $params REST params.
	 * @param string               $who    Case label.
	 */
	protected function assert_refused_like_rest( int $viewer, string $name, array $input, string $method, string $path, array $params, string $who ): void {
		$rest = $this->rest( $viewer, $method, $path, $params );
		$this->assertTrue( $rest->is_error(), "$name / $who: REST refuses (fixture check)." );

		$answer = $this->run_ability( $viewer, $name, $input );
		$this->assertWPError( $answer, "$name / $who: the ability refuses too." );
		$this->assertSame( $rest->as_error()->get_error_code(), $answer->get_error_code(), "$name / $who: same refusal." );
		$this->assertSame( $rest->get_status(), (int) ( $answer->get_error_data()['status'] ?? 0 ), "$name / $who: same status." );
	}

	/**
	 * The route behind the ability serves this viewer: a valid answer.
	 *
	 * @param int                  $viewer Viewer.
	 * @param string               $name   Ability name.
	 * @param array<string, mixed> $input  Input.
	 * @return array<string, mixed>
	 */
	protected function assert_allowed( int $viewer, string $name, array $input ): array {
		$answer = $this->run_ability( $viewer, $name, $input );
		$this->assertNotWPError( $answer, "$name: runs. " . ( is_wp_error( $answer ) ? $answer->get_error_message() : '' ) );
		return (array) $answer;
	}
}
