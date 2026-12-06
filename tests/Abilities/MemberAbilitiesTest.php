<?php
/**
 * buddynext-members/get-profile answers exactly what GET /users/{id}/profile
 * answers to the same viewer: never more, never a different refusal.
 *
 * @package BuddyNext\Tests\Abilities
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Abilities;

use BuddyNext\Core\Installer;
use BuddyNext\Core\PrivateCommunity;
use WP_REST_Request;

/**
 * @covers \BuddyNext\Abilities\MemberAbilities
 * @covers \BuddyNext\Abilities\Registry
 */
class MemberAbilitiesTest extends \WP_UnitTestCase {

	private const NAME = 'buddynext-members/get-profile';

	/**
	 * Profile owner.
	 *
	 * @var int
	 */
	private int $owner;

	public function set_up(): void {
		parent::set_up();
		if ( ! function_exists( 'wp_get_ability' ) ) {
			$this->markTestSkipped( 'WordPress Abilities API requires WP 6.9+.' );
		}
		Installer::run();
		$this->owner = self::factory()->user->create( array( 'display_name' => 'Profile Owner' ) );
	}

	public function tear_down(): void {
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/**
	 * The REST answer to a viewer.
	 *
	 * @param int $viewer Viewer id (0 = guest).
	 * @param int $target Profile id.
	 * @return \WP_REST_Response
	 */
	private function rest_answer( int $viewer, int $target ): \WP_REST_Response {
		wp_set_current_user( $viewer );
		return rest_do_request( new WP_REST_Request( 'GET', '/buddynext/v1/users/' . $target . '/profile' ) );
	}

	/**
	 * The ability's answer to the same viewer.
	 *
	 * @param int $viewer Viewer id (0 = guest).
	 * @param int $target Profile id.
	 * @return mixed
	 */
	private function ability_answer( int $viewer, int $target ): mixed {
		wp_set_current_user( $viewer );
		$ability = wp_get_ability( self::NAME );
		$this->assertInstanceOf( \WP_Ability::class, $ability, self::NAME . ' is registered.' );
		return $ability->execute( array( 'id' => $target ) );
	}

	/**
	 * Assert the ability gives the viewer exactly what REST gives them.
	 *
	 * The permission answer is checked first: a refusal from a dispatch gate
	 * (private community, account hold) must show as "not permitted", so an
	 * assistant is never told it may run what then refuses. When permitted, the
	 * run returns the REST payload or the same refusal code and status.
	 *
	 * @param int    $viewer Viewer id.
	 * @param int    $target Profile id.
	 * @param string $who    Label for messages.
	 * @return mixed The ability answer.
	 */
	private function assert_parity( int $viewer, int $target, string $who ): mixed {
		$rest = $this->rest_answer( $viewer, $target );

		wp_set_current_user( $viewer );
		$ability = wp_get_ability( self::NAME );
		$this->assertInstanceOf( \WP_Ability::class, $ability, self::NAME . ' is registered.' );
		$permitted = $ability->check_permissions( array( 'id' => $target ) );
		$answer    = $this->ability_answer( $viewer, $target );

		if ( true !== $permitted ) {
			$this->assertTrue( $rest->is_error(), "$who: the ability refuses only what REST refuses." );
			$this->assertWPError( $answer, "$who: not permitted, so the run refuses." );
			return $answer;
		}

		if ( $rest->is_error() ) {
			$this->assertWPError( $answer, "$who: REST refuses, so the ability refuses." );
			$this->assertSame( $rest->as_error()->get_error_code(), $answer->get_error_code(), "$who: same refusal." );
			$this->assertSame( $rest->get_status(), (int) ( $answer->get_error_data()['status'] ?? 0 ), "$who: same status." );
		} else {
			$this->assertNotWPError( $answer, "$who: REST answers, so the ability answers." );
			$this->assertEquals( $rest->get_data(), $answer, "$who: the ability returns exactly the REST payload." );
		}
		return $answer;
	}

	/**
	 * Whether the ability says the current viewer may run it.
	 *
	 * @param int $viewer Viewer id.
	 * @return bool|\WP_Error
	 */
	private function permitted( int $viewer ) {
		wp_set_current_user( $viewer );
		return wp_get_ability( self::NAME )->check_permissions( array( 'id' => $this->owner ) );
	}

	public function test_guest_parity(): void {
		$answer = $this->assert_parity( 0, $this->owner, 'guest' );
		$this->assertSame( $this->owner, $answer['user_id'] ?? null );
	}

	public function test_member_parity(): void {
		$answer = $this->assert_parity( self::factory()->user->create(), $this->owner, 'member' );
		$this->assertSame( 'Profile Owner', $answer['display_name'] ?? null );
	}

	public function test_blocked_member_parity(): void {
		$blocked = self::factory()->user->create();
		buddynext_service( 'blocks' )->block( $this->owner, $blocked );

		$answer = $this->assert_parity( $blocked, $this->owner, 'blocked member' );
		$this->assertWPError( $answer, 'A member the owner blocked never gets the profile through the ability.' );
		$this->assertSame( 'user_not_found', $answer->get_error_code(), 'Same not-found as a missing member, so existence is not leaked.' );
	}

	public function test_staff_parity(): void {
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$answer = $this->assert_parity( $admin, $this->owner, 'staff' );
		$this->assertSame( $this->owner, $answer['user_id'] ?? null );
	}

	public function test_private_community_guest_parity(): void {
		update_option( PrivateCommunity::OPTION, 1 );
		$this->assertSame( 401, $this->rest_answer( 0, $this->owner )->get_status(), 'REST refuses the guest.' );
		$this->assertFalse( $this->permitted( 0 ), 'The permission answer matches: a private-community guest may not run it.' );
		$answer = $this->assert_parity( 0, $this->owner, 'private-community guest' );
		$this->assertWPError( $answer, 'A guest on a private community gets nothing through the ability.' );
		delete_option( PrivateCommunity::OPTION );
	}

	public function test_held_member_parity(): void {
		update_option( 'buddynext_email_verify', 1 );
		update_option( 'buddynext_email_verify_enabled_at', 1 );
		update_option( 'buddynext_verify_enforcement', 'full' );
		$held = self::factory()->user->create();

		$rest = $this->rest_answer( $held, $this->owner );
		$this->assertTrue( $rest->is_error(), 'REST holds an unverified member under full enforcement.' );
		$this->assertFalse( $this->permitted( $held ), 'The permission answer matches: a held member may not run it.' );
		$answer = $this->assert_parity( $held, $this->owner, 'held member' );
		$this->assertWPError( $answer, 'A held member gets nothing through the ability.' );

		delete_option( 'buddynext_email_verify' );
		delete_option( 'buddynext_email_verify_enabled_at' );
		delete_option( 'buddynext_verify_enforcement' );
	}

	public function test_permitted_viewers_are_told_so(): void {
		$this->assertTrue( $this->permitted( 0 ), 'An open community guest may run it.' );
		$this->assertTrue( $this->permitted( self::factory()->user->create() ), 'A member may run it.' );
	}

	public function test_missing_member_is_the_same_not_found(): void {
		$this->assert_parity( self::factory()->user->create(), 999999, 'missing member' );
	}

	public function test_input_without_an_id_is_refused_by_the_schema(): void {
		wp_set_current_user( self::factory()->user->create() );
		$result = wp_get_ability( self::NAME )->execute( array() );
		$this->assertWPError( $result );
		$this->assertSame( 'ability_invalid_input', $result->get_error_code() );
	}

	public function test_ability_is_described_as_a_read(): void {
		$ability = wp_get_ability( self::NAME );
		$this->assertSame( 'buddynext-members', $ability->get_category() );
		$this->assertTrue( $ability->get_meta_item( 'annotations' )['readonly'] );
		$this->assertFalse( $ability->get_meta_item( 'annotations' )['destructive'] );
		$this->assertSame( array( 'id' ), $ability->get_input_schema()['required'] );
	}
}
