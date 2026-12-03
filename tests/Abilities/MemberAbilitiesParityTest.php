<?php
/**
 * Member abilities (directory, own profile, follow, connect, block, mute) answer
 * each viewer exactly as the members and social-graph routes do. get-profile has
 * its own matrix in MemberAbilitiesTest.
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
class MemberAbilitiesParityTest extends AbilityParityTestCase {

	public function test_annotations_are_honest(): void {
		$this->assert_annotations(
			array(
				'buddynext-members/get-profile'                => array( true, false ),
				'buddynext-members/search-members'             => array( true, false ),
				'buddynext-members/update-my-profile'          => array( false, false ),
				'buddynext-members/follow-member'              => array( false, false ),
				'buddynext-members/unfollow-member'            => array( false, false ),
				'buddynext-members/send-connection-request'    => array( false, false ),
				'buddynext-members/accept-connection-request'  => array( false, false ),
				'buddynext-members/decline-connection-request' => array( false, false ),
				'buddynext-members/list-my-connections'        => array( true, false ),
				'buddynext-members/block-member'               => array( false, true ),
				'buddynext-members/mute-member'                => array( false, false ),
			),
			'buddynext-members'
		);
	}

	public function test_reads_match_rest_for_every_viewer(): void {
		$target  = $this->member( 'Findable Person' );
		$member  = $this->member();
		$blocked = $this->member();
		buddynext_service( 'blocks' )->block( $target, $blocked );

		$reads   = array(
			array( 'buddynext-members/search-members', array( 'search' => 'Findable' ), '/buddynext/v1/members' ),
			array( 'buddynext-members/list-my-connections', array(), '/buddynext/v1/me/connections' ),
		);
		$viewers = array(
			'guest'          => 0,
			'member'         => $member,
			'blocked member' => $blocked,
		);
		foreach ( $reads as list( $name, $input, $path ) ) {
			foreach ( $viewers as $who => $viewer ) {
				$this->assert_read_parity( $viewer, $name, $input, $path, null, $who );
			}
		}

		$found = $this->run_ability( $member, 'buddynext-members/search-members', array( 'search' => 'Findable' ) );
		$this->assertContains( $target, array_map( static fn( $m ) => (int) ( $m['id'] ?? $m['user_id'] ?? 0 ), $found['items'] ), 'A member finds them.' );
		$hidden = $this->run_ability( $blocked, 'buddynext-members/search-members', array( 'search' => 'Findable' ) );
		if ( ! is_wp_error( $hidden ) ) {
			$this->assertNotContains( $target, array_map( static fn( $m ) => (int) ( $m['id'] ?? $m['user_id'] ?? 0 ), $hidden['items'] ), 'A member they blocked does not.' );
		}

		update_option( PrivateCommunity::OPTION, 1 );
		foreach ( $reads as list( $name, $input, $path ) ) {
			$this->assertWPError( $this->assert_read_parity( 0, $name, $input, $path, null, 'private-community guest' ) );
		}
		delete_option( PrivateCommunity::OPTION );

		$held = $this->held_member();
		foreach ( $reads as list( $name, $input, $path ) ) {
			$this->assertWPError( $this->assert_read_parity( $held, $name, $input, $path, null, 'held member' ) );
		}
	}

	public function test_follow_and_connect_allowed_refused_and_blocked(): void {
		$a       = $this->member();
		$b       = $this->member();
		$c       = $this->member();
		$blocker = $this->member();
		buddynext_service( 'blocks' )->block( $blocker, $a );

		// Guest refused, and a member the target blocked is refused, as REST.
		foreach ( array( 'follow-member' => array( 'POST', '/follow' ), 'send-connection-request' => array( 'POST', '/connect' ) ) as $ability => list( $method, $suffix ) ) {
			$this->assert_refused_like_rest( 0, 'buddynext-members/' . $ability, array( 'id' => $b ), $method, '/buddynext/v1/users/' . $b . $suffix, array(), 'guest' );
			$this->assert_refused_like_rest( $a, 'buddynext-members/' . $ability, array( 'id' => $blocker ), $method, '/buddynext/v1/users/' . $blocker . $suffix, array(), 'blocked member' );
		}
		// Wrong member: nobody sent $c a request from $b, so $c cannot accept one.
		$this->assert_refused_like_rest( $c, 'buddynext-members/accept-connection-request', array( 'id' => $b ), 'POST', '/buddynext/v1/users/' . $b . '/connect/accept', array(), 'no request to accept' );

		$this->assertTrue( $this->assert_allowed( $a, 'buddynext-members/follow-member', array( 'id' => $b ) )['following'] );
		$this->assertFalse( $this->assert_allowed( $a, 'buddynext-members/unfollow-member', array( 'id' => $b ) )['following'] );

		$this->assertSame( 'pending', $this->assert_allowed( $a, 'buddynext-members/send-connection-request', array( 'id' => $b ) )['status'] );
		$this->assertSame( 'accepted', $this->assert_allowed( $b, 'buddynext-members/accept-connection-request', array( 'id' => $a ) )['status'] );
		$this->assertContains( $b, array_map( 'intval', $this->assert_allowed( $a, 'buddynext-members/list-my-connections', array() )['ids'] ) );

		$this->rest( $c, 'POST', '/buddynext/v1/users/' . $a . '/connect' );
		$this->assertSame( 'declined', $this->assert_allowed( $a, 'buddynext-members/decline-connection-request', array( 'id' => $c ) )['status'] );
	}

	public function test_block_mute_and_profile_allowed_and_refused(): void {
		$me    = $this->member( 'Old Name' );
		$other = $this->member();

		$this->assert_refused_like_rest( 0, 'buddynext-members/block-member', array( 'id' => $other ), 'POST', '/buddynext/v1/users/' . $other . '/block', array(), 'guest' );
		$this->assert_refused_like_rest( 0, 'buddynext-members/mute-member', array( 'id' => $other ), 'POST', '/buddynext/v1/users/' . $other . '/mute', array(), 'guest' );
		$this->assert_refused_like_rest( $me, 'buddynext-members/block-member', array( 'id' => $me ), 'POST', '/buddynext/v1/users/' . $me . '/block', array(), 'self (wrong target)' );
		$this->assert_refused_like_rest( 0, 'buddynext-members/update-my-profile', array( 'display_name' => 'X' ), 'PUT', '/buddynext/v1/me/profile', array( 'display_name' => 'X' ), 'guest' );
		$this->assert_refused_like_rest( $me, 'buddynext-members/update-my-profile', array( 'not_a_field' => 'x' ), 'PUT', '/buddynext/v1/me/profile', array( 'not_a_field' => 'x' ), 'unknown field' );

		$this->assertTrue( $this->assert_allowed( $me, 'buddynext-members/mute-member', array( 'id' => $other ) )['muted'] );
		$this->assertTrue( $this->assert_allowed( $me, 'buddynext-members/block-member', array( 'id' => $other ) )['blocked'] );
		$this->assertTrue( buddynext_service( 'blocks' )->is_blocked( $me, $other ) );

		$this->assertTrue( $this->assert_allowed( $me, 'buddynext-members/update-my-profile', array( 'display_name' => 'New Name' ) )['saved'] );
		$this->assertSame( 'New Name', get_userdata( $me )->display_name );
	}
}
