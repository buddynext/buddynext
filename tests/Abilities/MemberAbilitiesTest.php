<?php
/**
 * buddynext-members/get-profile answers exactly what GET /users/{id}/profile
 * answers to the same viewer: never more, never a different refusal.
 *
 * @package BuddyNext\Tests\Abilities
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Abilities;

use BuddyNext\Core\PrivateCommunity;

/**
 * @covers \BuddyNext\Abilities\MemberAbilities
 * @covers \BuddyNext\Abilities\Registry
 */
class MemberAbilitiesTest extends AbilityParityTestCase {

	private const NAME = 'buddynext-members/get-profile';

	/**
	 * Assert the ability gives the viewer exactly what REST gives them.
	 *
	 * @param int    $viewer Viewer id.
	 * @param int    $target Profile id.
	 * @param string $who    Label for messages.
	 * @return mixed The ability answer.
	 */
	private function assert_parity( int $viewer, int $target, string $who ): mixed {
		return $this->assert_read_parity( $viewer, self::NAME, array( 'id' => $target ), '/buddynext/v1/users/' . $target . '/profile', array(), $who );
	}

	public function test_each_viewer_gets_the_rest_answer(): void {
		$owner   = $this->member( 'Profile Owner' );
		$blocked = $this->member();
		buddynext_service( 'blocks' )->block( $owner, $blocked );

		foreach ( array( 'guest' => 0, 'member' => $this->member(), 'staff' => $this->admin() ) as $who => $viewer ) {
			$this->assertSame( 'Profile Owner', $this->assert_parity( $viewer, $owner, $who )['display_name'] ?? null );
		}
		$answer = $this->assert_parity( $blocked, $owner, 'blocked member' );
		$this->assertWPError( $answer, 'A member the owner blocked never gets the profile through the ability.' );
		$this->assertSame( 'user_not_found', $answer->get_error_code(), 'Same not-found as a missing member, so existence is not leaked.' );
		$this->assertWPError( $this->assert_parity( $this->admin(), 999999, 'missing member' ) );

		update_option( PrivateCommunity::OPTION, 1 );
		$this->assertWPError( $this->assert_parity( 0, $owner, 'private-community guest' ) );
	}

	public function test_a_held_member_gets_nothing(): void {
		$this->assertWPError( $this->assert_parity( $this->held_member(), $this->member(), 'held member' ) );
	}

	public function test_input_without_an_id_is_refused_by_the_schema(): void {
		$result = $this->run_ability( $this->admin(), self::NAME );
		$this->assertWPError( $result );
		$this->assertSame( 'ability_invalid_input', $result->get_error_code() );
	}
}
