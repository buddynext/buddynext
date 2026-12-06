<?php
/**
 * Moderation and community-overview abilities answer each viewer exactly as the
 * moderation routes do: staff act, a plain member and a guest are refused, and
 * the site owner can never be suspended.
 *
 * @package BuddyNext\Tests\Abilities
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Abilities;

use BuddyNext\Core\PrivateCommunity;

/**
 * @covers \BuddyNext\Abilities\ModerationAbilities
 * @covers \BuddyNext\CommunityAdmin\OverviewController
 * @covers \BuddyNext\Abilities\Registry
 */
class ModerationAbilitiesParityTest extends AbilityParityTestCase {

	/**
	 * Staff member.
	 *
	 * @var int
	 */
	private int $staff;

	/**
	 * A reported post.
	 *
	 * @var int
	 */
	private int $post;

	/**
	 * Its author.
	 *
	 * @var int
	 */
	private int $author;

	public function set_up(): void {
		parent::set_up();
		$this->staff  = $this->admin();
		$this->author = $this->member();
		$this->post   = (int) $this->rest( $this->author, 'POST', '/buddynext/v1/posts', array( 'content' => 'Reported post' ) )->get_data()['id'];
	}

	/**
	 * File a report on the fixture post as a fresh member; returns the report id.
	 *
	 * @return int
	 */
	private function report(): int {
		$id = (int) ( $this->rest( $this->member(), 'POST', '/buddynext/v1/reports', array( 'object_type' => 'post', 'object_id' => $this->post, 'reason' => 'spam' ) )->get_data()['id'] ?? 0 );
		$this->assertGreaterThan( 0, $id, 'The report fixture is filed.' );
		return $id;
	}

	public function test_annotations_are_honest(): void {
		$this->assert_annotations(
			array(
				'buddynext-moderation/list-reports'            => array( true, false ),
				'buddynext-moderation/dismiss-report'          => array( false, false ),
				'buddynext-moderation/remove-reported-content' => array( false, true ),
				'buddynext-moderation/suspend-member'          => array( false, true ),
				'buddynext-moderation/lift-suspension'         => array( false, false ),
				'buddynext-moderation/list-appeals'            => array( true, false ),
				'buddynext-moderation/approve-appeal'          => array( false, false ),
				'buddynext-moderation/deny-appeal'             => array( false, false ),
			),
			'buddynext-moderation'
		);
		$this->assert_annotations( array( 'buddynext-community/get-overview' => array( true, false ) ), 'buddynext-community' );
	}

	public function test_reads_match_rest_for_every_viewer(): void {
		$this->report();
		$blocked = $this->member();
		buddynext_service( 'blocks' )->block( $this->author, $blocked );

		$reads   = array(
			array( 'buddynext-moderation/list-reports', '/buddynext/v1/reports/queue' ),
			array( 'buddynext-moderation/list-appeals', '/buddynext/v1/appeals' ),
			array( 'buddynext-community/get-overview', '/buddynext/v1/community-admin/overview' ),
		);
		$viewers = array(
			'guest'                     => 0,
			'member (wrong role)'       => $this->member(),
			'blocked member'            => $blocked,
			'staff'                     => $this->staff,
		);
		foreach ( $reads as list( $name, $path ) ) {
			foreach ( $viewers as $who => $viewer ) {
				$answer = $this->assert_read_parity( $viewer, $name, array(), $path, null, $who );
				if ( $viewer !== $this->staff ) {
					$this->assertWPError( $answer, "$name: $who is refused." );
				}
			}
		}

		$overview = $this->run_ability( $this->staff, 'buddynext-community/get-overview' );
		$this->assertGreaterThanOrEqual( 1, $overview['open_reports'], 'The open report is counted.' );

		update_option( PrivateCommunity::OPTION, 1 );
		foreach ( $reads as list( $name, $path ) ) {
			$this->assertWPError( $this->assert_read_parity( 0, $name, array(), $path, null, 'private-community guest' ) );
		}
	}

	public function test_reports_allowed_refused_and_wrong_role(): void {
		$member = $this->member();
		$first  = $this->report();
		foreach ( array( 'guest' => 0, 'member (wrong role)' => $member ) as $who => $viewer ) {
			$this->assert_refused_like_rest( $viewer, 'buddynext-moderation/dismiss-report', array( 'id' => $first ), 'POST', '/buddynext/v1/reports/' . $first . '/dismiss', array(), $who );
			$this->assert_refused_like_rest( $viewer, 'buddynext-moderation/remove-reported-content', array( 'id' => $first ), 'POST', '/buddynext/v1/reports/' . $first . '/remove', array(), $who );
		}

		$this->assertTrue( $this->assert_allowed( $this->staff, 'buddynext-moderation/dismiss-report', array( 'id' => $first ) )['dismissed'] );

		$second = $this->report();
		$this->assertTrue( $this->assert_allowed( $this->staff, 'buddynext-moderation/remove-reported-content', array( 'id' => $second ) )['removed'] );
		$this->assertTrue( $this->rest( $this->author, 'GET', '/buddynext/v1/posts/' . $this->post )->is_error(), 'The reported post is gone.' );
	}

	public function test_suspensions_and_appeals_allowed_refused_and_wrong_role(): void {
		$target = $this->member();
		$member = $this->member();
		foreach ( array( 'guest' => 0, 'member (wrong role)' => $member ) as $who => $viewer ) {
			$this->assert_refused_like_rest( $viewer, 'buddynext-moderation/suspend-member', array( 'id' => $target, 'reason' => 'x' ), 'POST', '/buddynext/v1/users/' . $target . '/suspend', array( 'reason' => 'x' ), $who );
		}

		// The site owner can never be suspended, through the ability either.
		$owner = get_user_by( 'email', (string) get_option( 'admin_email' ) );
		$this->assertInstanceOf( \WP_User::class, $owner );
		$this->assert_refused_like_rest( $this->staff, 'buddynext-moderation/suspend-member', array( 'id' => $owner->ID, 'reason' => 'x' ), 'POST', '/buddynext/v1/users/' . $owner->ID . '/suspend', array( 'reason' => 'x' ), 'site owner target' );

		$suspension = $this->assert_allowed(
			$this->staff,
			'buddynext-moderation/suspend-member',
			array(
				'id'            => $target,
				'reason'        => 'Spam',
				'duration_days' => 3,
			)
		);
		$this->assertGreaterThan( 0, $suspension['suspension_id'] );

		$appeal = (int) ( $this->rest( $target, 'POST', '/buddynext/v1/me/appeals', array( 'message' => 'Please' ) )->get_data()['appeal_id'] ?? 0 );
		$this->assertGreaterThan( 0, $appeal, 'The appeal fixture is filed.' );
		foreach ( array( 'guest' => 0, 'member (wrong role)' => $member ) as $who => $viewer ) {
			$this->assert_refused_like_rest( $viewer, 'buddynext-moderation/approve-appeal', array( 'id' => $appeal ), 'POST', '/buddynext/v1/appeals/' . $appeal . '/approve', array(), $who );
			$this->assert_refused_like_rest( $viewer, 'buddynext-moderation/deny-appeal', array( 'id' => $appeal ), 'POST', '/buddynext/v1/appeals/' . $appeal . '/deny', array(), $who );
			$this->assert_refused_like_rest( $viewer, 'buddynext-moderation/lift-suspension', array( 'id' => $target ), 'DELETE', '/buddynext/v1/users/' . $target . '/suspend', array(), $who );
		}
		$listed = $this->assert_allowed( $this->staff, 'buddynext-moderation/list-appeals', array() );
		$this->assertContains( $appeal, array_map( static fn( $a ) => (int) $a['id'], $listed['items'] ) );
		$this->assertSame( 'denied', $this->assert_allowed( $this->staff, 'buddynext-moderation/deny-appeal', array( 'id' => $appeal, 'note' => 'No' ) )['decision'] );
		$this->assertFalse( $this->assert_allowed( $this->staff, 'buddynext-moderation/lift-suspension', array( 'id' => $target ) )['suspended'] );

		// Approve path on a fresh suspension.
		$this->assert_allowed( $this->staff, 'buddynext-moderation/suspend-member', array( 'id' => $target, 'reason' => 'Again' ) );
		$appeal2 = (int) ( $this->rest( $target, 'POST', '/buddynext/v1/me/appeals', array( 'message' => 'Sorry' ) )->get_data()['appeal_id'] ?? 0 );
		$this->assertSame( 'approved', $this->assert_allowed( $this->staff, 'buddynext-moderation/approve-appeal', array( 'id' => $appeal2 ) )['decision'] );
	}
}
