<?php
/**
 * The one word a Space offers a viewer as a membership action (directory card, event teaser, REST).
 *
 * @package BuddyNext\Tests\Spaces
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Spaces;

use BuddyNext\Spaces\SpaceMemberService;
use BuddyNext\Spaces\SpaceService;

/**
 * @covers \BuddyNext\Spaces\SpaceMemberService::join_state
 */
class SpaceJoinStateTest extends \WP_UnitTestCase {

	private function space( string $type, int $owner ): array {
		$id = (int) ( new SpaceService() )->create(
			$owner,
			array(
				'name' => 'Js ' . wp_generate_password( 5, false, false ),
				'slug' => 'js-' . strtolower( wp_generate_password( 8, false, false ) ),
				'type' => $type,
			)
		);
		return (array) ( new SpaceService() )->get( $id );
	}

	public function test_each_viewer_gets_the_offer_the_space_would_accept(): void {
		$owner  = self::factory()->user->create();
		$other  = self::factory()->user->create();
		$open   = $this->space( 'open', $owner );
		$closed = $this->space( 'private', $owner );
		$members = new SpaceMemberService();

		$this->assertSame( 'login', $members->join_state( $open, 0 ) );
		$this->assertSame( 'join', $members->join_state( $open, $other ) );
		$this->assertSame( 'request', $members->join_state( $closed, $other ) );
		$this->assertSame( 'manage', $members->join_state( $open, $owner, array( 'role' => 'owner', 'status' => 'active' ) ) );
		$this->assertSame( 'joined', $members->join_state( $open, $other, array( 'role' => 'member', 'status' => 'active' ) ) );
		$this->assertSame( 'pending', $members->join_state( $closed, $other, array( 'role' => 'member', 'status' => 'pending' ) ) );

		$open['is_archived'] = 1;
		$this->assertSame( 'none', $members->join_state( $open, 0 ), 'An archived Space offers a guest nothing.' );
		$this->assertSame( 'none', $members->join_state( $open, $other ) );

		add_filter( 'buddynext_can_join_space', '__return_false' );
		$this->assertSame( 'none', $members->join_state( $closed, $other ), 'A gate that refuses them offers nothing.' );
	}

	public function test_an_open_space_that_needs_approval_offers_a_request(): void {
		$owner = self::factory()->user->create();
		$other = self::factory()->user->create();
		$open  = $this->space( 'open', $owner );
		$members = new SpaceMemberService();

		$this->assertSame( 'join', $members->join_state( $open, $other ) );
		update_space_meta( (int) $open['id'], 'require_join_approval', '1' );
		$this->assertSame( 'request', $members->join_state( $open, $other ), 'The join route turns this join into a request, so the offer says so.' );
		$this->assertSame( 'login', $members->join_state( $open, 0 ), 'A guest still signs in first.' );
	}

	public function test_a_plan_that_keeps_a_signed_in_non_member_out_offers_plans_and_a_guest_still_logs_in(): void {
		$owner = self::factory()->user->create();
		$other = self::factory()->user->create();
		$open  = $this->space( 'open', $owner );
		$members = new SpaceMemberService();

		// What a plan add-on does: refuses the join, and names the plan when that is the reason.
		add_filter( 'buddynext_can_join_space', '__return_false' );
		$this->assertSame( 'none', $members->join_state( $open, $other ), 'No plan named: nothing to offer.' );
		add_filter( 'buddynext_space_gate_plan_name', static fn() => 'Studio Plan' );
		$this->assertSame( 'plans', $members->join_state( $open, $other ) );
		$this->assertSame( 'login', $members->join_state( $open, 0 ), 'A guest signs in first; a subscriber then walks in.' );
		$this->assertSame( 'joined', $members->join_state( $open, $other, array( 'role' => 'member', 'status' => 'active' ) ) );

		$this->assertSame( buddynext_space_url( (string) $open['slug'] ), rtrim( $members->join_plans_url( $open, $other ), '/' ) . '/', 'Without a paywall link the Space page, which carries the paywall.' );
		add_filter( 'buddynext_space_join_denied_data', static fn( $d ) => $d + array( 'paywall' => array( 'cta_url' => 'https://example.test/plans/' ) ) );
		$this->assertSame( 'https://example.test/plans/', $members->join_plans_url( $open, $other ) );
	}

	public function test_the_plans_button_says_what_the_paywall_says_and_defaults_to_see_plans(): void {
		$owner   = self::factory()->user->create();
		$other   = self::factory()->user->create();
		$open    = $this->space( 'open', $owner );
		$members = new SpaceMemberService();

		$this->assertSame( 'See plans', $members->join_plans( $open, $other )['label'] );
		add_filter( 'buddynext_space_join_denied_data', static fn( $d ) => $d + array( 'paywall' => array( 'cta_label' => 'Become a patron' ) ) );
		$this->assertSame( 'Become a patron', $members->join_plans( $open, $other )['label'] );
	}
}
