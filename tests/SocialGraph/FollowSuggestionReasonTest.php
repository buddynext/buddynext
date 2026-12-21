<?php
/**
 * Who to follow says why: "Followed by Maya", "In Design Critique with you".
 *
 * @package BuddyNext\Tests\SocialGraph
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\SocialGraph;

use BuddyNext\SocialGraph\FollowService;
use WP_REST_Request;

/**
 * @covers \BuddyNext\SocialGraph\FollowService::suggestion_reasons
 * @covers \BuddyNext\SocialGraph\FollowService::reason_label
 * @covers \BuddyNext\SocialGraph\FollowController::get_suggestions
 * @covers \BuddyNext\SocialGraph\PrivacyService::can_view_connections
 */
class FollowSuggestionReasonTest extends \WP_UnitTestCase {

	private FollowService $follows;

	private int $viewer;

	public function set_up(): void {
		parent::set_up();
		\BuddyNext\Core\Installer::run();
		do_action( 'rest_api_init' );
		$this->follows = buddynext_service( 'follows' );
		$this->viewer  = self::factory()->user->create();
	}

	private function user( string $name ): int {
		return self::factory()->user->create( array( 'display_name' => $name ) );
	}

	private function space( string $name, string $type, array $members ): int {
		global $wpdb;
		$wpdb->insert(
			$wpdb->prefix . 'bn_spaces',
			array(
				'name'         => $name,
				'slug'         => sanitize_title( $name . '-' . wp_generate_password( 6, false ) ),
				'type'         => $type,
				'owner_id'     => $members[0],
				'member_count' => count( $members ),
			)
		);
		$space_id = (int) $wpdb->insert_id;
		foreach ( $members as $uid ) {
			$wpdb->insert(
				$wpdb->prefix . 'bn_space_members',
				array(
					'space_id' => $space_id,
					'user_id'  => $uid,
					'status'   => 'active',
				)
			);
		}
		return $space_id;
	}

	public function test_followed_by_names_the_friend_and_counts_the_others(): void {
		$maya = $this->user( 'Maya' );
		$ben  = $this->user( 'Ben' );
		$cand = $this->user( 'Cand' );
		$this->follows->follow( $this->viewer, $ben );
		$this->follows->follow( $this->viewer, $maya );
		$this->follows->follow( $maya, $cand );
		$this->follows->follow( $ben, $cand );

		$reasons = $this->follows->suggestion_reasons( $this->viewer, array( $cand ) );
		$reason  = $reasons[ $cand ]['reason'];

		$this->assertSame( 'followed_by', $reason['type'] );
		$this->assertSame( 2, $reason['count'] );
		$this->assertContains( $reason['name'], array( 'Maya', 'Ben' ) ); // Both follows land in the same second.
		$this->assertSame( 'Followed by ' . $reason['name'] . ' and 1 other', $reasons[ $cand ]['reason_label'] );
	}

	public function test_label_wording_for_one_and_many(): void {
		$this->assertSame( 'Followed by Maya', FollowService::reason_label( array( 'type' => 'followed_by', 'name' => 'Maya', 'count' => 1 ) ) );
		$this->assertSame( 'Followed by Maya and 2 others', FollowService::reason_label( array( 'type' => 'followed_by', 'name' => 'Maya', 'count' => 3 ) ) );
		$this->assertSame( 'Followed by 3 people you follow', FollowService::reason_label( array( 'type' => 'followed_by', 'name' => null, 'count' => 3 ) ) );
		$this->assertSame( 'In Design Critique with you', FollowService::reason_label( array( 'type' => 'shared_space', 'space_name' => 'Design Critique' ) ) );
	}

	public function test_a_friend_with_private_follow_lists_is_never_named(): void {
		$maya = $this->user( 'Maya' );
		$cand = $this->user( 'Cand' );
		$this->follows->follow( $this->viewer, $maya );
		$this->follows->follow( $maya, $cand );
		buddynext_service( 'privacy' )->set_preference( $maya, 'profile_visibility', 'private' );

		$reasons = $this->follows->suggestion_reasons( $this->viewer, array( $cand ) );

		$this->assertNull( $reasons[ $cand ]['reason']['name'] );
		$this->assertSame( 'Followed by 1 person you follow', $reasons[ $cand ]['reason_label'] );
		$this->assertStringNotContainsString( 'Maya', $reasons[ $cand ]['reason_label'] );
	}

	public function test_shared_space_names_a_visible_space_but_never_a_secret_one(): void {
		$cand   = $this->user( 'Cand' );
		$secret = $this->user( 'Secret' );
		$this->space( 'Design Critique', 'open', array( $this->viewer, $cand ) );
		$this->space( 'Hidden Circle', 'secret', array( $this->viewer, $secret ) );

		$reasons = $this->follows->suggestion_reasons( $this->viewer, array( $cand, $secret ) );

		$this->assertSame( 'In Design Critique with you', $reasons[ $cand ]['reason_label'] );
		$this->assertSame( 'shared_space', $reasons[ $cand ]['reason']['type'] );
		$this->assertArrayNotHasKey( $secret, $reasons );
	}

	public function test_rest_suggestions_carry_reason_and_label(): void {
		$maya = $this->user( 'Maya' );
		$cand = $this->user( 'Cand' );
		$this->follows->follow( $this->viewer, $maya );
		$this->follows->follow( $maya, $cand );
		$this->follows->flush_suggestions_for( $this->viewer );
		wp_set_current_user( $this->viewer );

		$request = new WP_REST_Request( 'GET', '/buddynext/v1/follow-suggestions' );
		$request->set_param( 'expand', 'members' );
		$members = rest_do_request( $request )->get_data()['members'];
		$row     = current( array_filter( $members, static fn( $m ) => (int) ( $m['id'] ?? $m['user_id'] ) === $cand ) );

		$this->assertSame( 'Followed by Maya', $row['reason_label'] );
		$this->assertSame( 'followed_by', $row['reason']['type'] );
	}

	public function test_the_sidebar_row_carries_the_label(): void {
		$maya = $this->user( 'Maya' );
		$cand = $this->user( 'Cand' );
		$this->follows->follow( $this->viewer, $maya );
		$this->follows->follow( $maya, $cand );
		$this->follows->flush_suggestions_for( $this->viewer );

		$rows = buddynext_service( 'sidebar_widgets' )->suggested_follows( $this->viewer, 3 );
		$row  = current( array_filter( $rows, static fn( $r ) => (int) $r->ID === $cand ) );

		$this->assertSame( 'Followed by Maya', $row->reason_label );
	}
}
