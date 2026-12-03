<?php
/**
 * Space abilities answer each viewer exactly as the Spaces routes do: a secret
 * Space stays invisible to an outsider, a guest and a held member are refused,
 * and only a Space manager works its join requests, bans and roles.
 *
 * @package BuddyNext\Tests\Abilities
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Abilities;

use BuddyNext\Core\PrivateCommunity;

/**
 * @covers \BuddyNext\Abilities\SpaceAbilities
 * @covers \BuddyNext\Abilities\Registry
 */
class SpaceAbilitiesParityTest extends AbilityParityTestCase {

	/**
	 * Space owner.
	 *
	 * @var int
	 */
	private int $owner;

	/**
	 * A public Space.
	 *
	 * @var int
	 */
	private int $open;

	/**
	 * A secret Space.
	 *
	 * @var int
	 */
	private int $secret;

	public function set_up(): void {
		parent::set_up();
		$this->owner  = $this->member( 'Space Owner' );
		$this->open   = (int) $this->rest( $this->owner, 'POST', '/buddynext/v1/spaces', array( 'name' => 'Open Garden' ) )->get_data()['id'];
		$this->secret = $this->secret_space( $this->owner );
		$this->assertGreaterThan( 0, $this->open );
	}

	/**
	 * A private Space with $asker waiting to join.
	 *
	 * @param int $asker Member who asks.
	 * @return int
	 */
	private function private_space_with_request( int $asker ): int {
		$space = (int) $this->rest( $this->owner, 'POST', '/buddynext/v1/spaces', array( 'name' => 'Private Room', 'type' => 'private' ) )->get_data()['id'];
		$this->assertTrue( (bool) ( $this->rest( $asker, 'POST', '/buddynext/v1/spaces/' . $space . '/join' )->get_data()['requested'] ?? false ), 'The join request is pending.' );
		return $space;
	}

	public function test_annotations_are_honest(): void {
		$this->assert_annotations(
			array(
				'buddynext-spaces/list-spaces'          => array( true, false ),
				'buddynext-spaces/list-my-spaces'       => array( true, false ),
				'buddynext-spaces/get-space'            => array( true, false ),
				'buddynext-spaces/join-space'           => array( false, false ),
				'buddynext-spaces/leave-space'          => array( false, false ),
				'buddynext-spaces/list-space-members'   => array( true, false ),
				'buddynext-spaces/list-join-requests'   => array( true, false ),
				'buddynext-spaces/approve-join-request' => array( false, false ),
				'buddynext-spaces/decline-join-request' => array( false, false ),
				'buddynext-spaces/ban-member'           => array( false, true ),
				'buddynext-spaces/unban-member'         => array( false, false ),
				'buddynext-spaces/change-member-role'   => array( false, false ),
			),
			'buddynext-spaces'
		);
	}

	public function test_reads_match_rest_for_every_viewer(): void {
		$member  = $this->member();
		$blocked = $this->member();
		buddynext_service( 'blocks' )->block( $this->owner, $blocked );

		$reads   = array(
			array( 'buddynext-spaces/list-spaces', array(), '/buddynext/v1/spaces', array( 'paginate' => '1' ), false ),
			array( 'buddynext-spaces/list-my-spaces', array(), '/buddynext/v1/spaces', array( 'paginate' => '1', 'mine' => '1' ), false ),
			array( 'buddynext-spaces/get-space', array( 'id' => $this->open ), '/buddynext/v1/spaces/' . $this->open, array(), false ),
			array( 'buddynext-spaces/get-space', array( 'id' => $this->secret ), '/buddynext/v1/spaces/' . $this->secret, array(), false ),
			array( 'buddynext-spaces/list-space-members', array( 'id' => $this->open ), '/buddynext/v1/spaces/' . $this->open . '/members', array(), true ),
			array( 'buddynext-spaces/list-space-members', array( 'id' => $this->secret ), '/buddynext/v1/spaces/' . $this->secret . '/members', array(), true ),
		);
		$viewers = array(
			'guest'                         => 0,
			'member (secret-Space outsider)' => $member,
			'blocked member'                => $blocked,
			'owner'                         => $this->owner,
		);
		foreach ( $reads as list( $name, $input, $path, $params, $list ) ) {
			foreach ( $viewers as $who => $viewer ) {
				$this->assert_read_parity( $viewer, $name, $input, $path, $params, $who, $list );
			}
		}

		// The secret Space never reaches an outsider, through the directory or by id.
		$directory = $this->run_ability( $member, 'buddynext-spaces/list-spaces', array( 'per_page' => 50 ) );
		$this->assertNotContains( $this->secret, array_map( static fn( $s ) => (int) $s['id'], $directory['items'] ) );
		$this->assertWPError( $this->run_ability( $member, 'buddynext-spaces/get-space', array( 'id' => $this->secret ) ) );
		$this->assertWPError( $this->run_ability( $member, 'buddynext-spaces/list-space-members', array( 'id' => $this->secret ) ) );
		$mine = $this->run_ability( $this->owner, 'buddynext-spaces/list-my-spaces', array() );
		$this->assertContains( $this->secret, array_map( static fn( $s ) => (int) $s['id'], $mine['items'] ), 'Its owner sees it in My Spaces.' );

		update_option( PrivateCommunity::OPTION, 1 );
		foreach ( $reads as list( $name, $input, $path, $params, $list ) ) {
			$this->assertWPError( $this->assert_read_parity( 0, $name, $input, $path, $params, 'private-community guest', $list ) );
		}
		delete_option( PrivateCommunity::OPTION );

		$held = $this->held_member();
		foreach ( $reads as list( $name, $input, $path, $params, $list ) ) {
			$this->assertWPError( $this->assert_read_parity( $held, $name, $input, $path, $params, 'held member', $list ) );
		}
	}

	public function test_join_and_leave_allowed_and_refused(): void {
		$member = $this->member();
		$this->assert_refused_like_rest( 0, 'buddynext-spaces/join-space', array( 'id' => $this->open ), 'POST', '/buddynext/v1/spaces/' . $this->open . '/join', array(), 'guest' );
		$this->assert_refused_like_rest( $member, 'buddynext-spaces/join-space', array( 'id' => $this->secret ), 'POST', '/buddynext/v1/spaces/' . $this->secret . '/join', array(), 'secret-Space outsider' );
		$this->assert_refused_like_rest( $this->owner, 'buddynext-spaces/leave-space', array( 'id' => $this->open ), 'POST', '/buddynext/v1/spaces/' . $this->open . '/leave', array(), 'owner (wrong role to leave)' );

		$this->assertTrue( $this->assert_allowed( $member, 'buddynext-spaces/join-space', array( 'id' => $this->open ) )['joined'] );
		$this->assertTrue( $this->assert_allowed( $member, 'buddynext-spaces/leave-space', array( 'id' => $this->open ) )['left'] );

		$asker   = $this->member();
		$private = (int) $this->rest( $this->owner, 'POST', '/buddynext/v1/spaces', array( 'name' => 'Private Room', 'type' => 'private' ) )->get_data()['id'];
		$this->assertTrue( $this->assert_allowed( $asker, 'buddynext-spaces/join-space', array( 'id' => $private ) )['requested'], 'A private Space takes a request.' );
	}

	public function test_manager_work_allowed_refused_and_wrong_role(): void {
		$asker    = $this->member();
		$plain    = $this->member();
		$space    = $this->private_space_with_request( $asker );
		$in_space = array(
			'id'      => $space,
			'user_id' => $asker,
		);
		$base     = '/buddynext/v1/spaces/' . $space;

		// Guest and a plain member (wrong role) are refused, as REST refuses them.
		foreach ( array( 'guest' => 0, 'plain member' => $plain ) as $who => $viewer ) {
			$this->assert_refused_like_rest( $viewer, 'buddynext-spaces/list-join-requests', array( 'id' => $space ), 'GET', $base . '/pending-requests', array(), $who );
			$this->assert_refused_like_rest( $viewer, 'buddynext-spaces/approve-join-request', $in_space, 'POST', $base . '/members/' . $asker . '/approve', array(), $who );
			$this->assert_refused_like_rest( $viewer, 'buddynext-spaces/decline-join-request', $in_space, 'POST', $base . '/members/' . $asker . '/decline', array(), $who );
			$this->assert_refused_like_rest( $viewer, 'buddynext-spaces/ban-member', $in_space, 'POST', $base . '/bans', array( 'user_id' => $asker ), $who );
			$this->assert_refused_like_rest( $viewer, 'buddynext-spaces/unban-member', $in_space, 'DELETE', $base . '/bans/' . $asker, array(), $who );
			$this->assert_refused_like_rest( $viewer, 'buddynext-spaces/change-member-role', $in_space + array( 'role' => 'moderator' ), 'PUT', $base . '/members/' . $asker . '/role', array( 'role' => 'moderator' ), $who );
		}

		// The owner manages.
		$this->assert_read_parity( $this->owner, 'buddynext-spaces/list-join-requests', array( 'id' => $space ), $base . '/pending-requests', null, 'owner' );
		$this->assertTrue( $this->assert_allowed( $this->owner, 'buddynext-spaces/approve-join-request', $in_space )['approved'] );
		$this->assertSame( 'moderator', $this->assert_allowed( $this->owner, 'buddynext-spaces/change-member-role', $in_space + array( 'role' => 'moderator' ) )['role'] );
		$this->assertTrue( $this->assert_allowed( $this->owner, 'buddynext-spaces/ban-member', $in_space + array( 'reason' => 'Spam' ) )['banned'] );
		$this->assertFalse( $this->assert_allowed( $this->owner, 'buddynext-spaces/unban-member', $in_space )['banned'] );

		$second = $this->member();
		$this->rest( $second, 'POST', $base . '/join' );
		$this->assertTrue(
			$this->assert_allowed(
				$this->owner,
				'buddynext-spaces/decline-join-request',
				array(
					'id'      => $space,
					'user_id' => $second,
				)
			)['declined']
		);
	}
}
