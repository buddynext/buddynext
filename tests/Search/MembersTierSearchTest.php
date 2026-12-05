<?php
/**
 * The 'members' search tier: content for any signed-in, active member.
 *
 * @package BuddyNext\Tests\Search
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Search;

use BuddyNext\Core\Installer;
use BuddyNext\Search\SearchService;

/**
 * @covers \BuddyNext\Search\SearchService::search
 * @covers \BuddyNext\Auth\MemberHold::is_active_member
 */
class MembersTierSearchTest extends \WP_UnitTestCase {

	private SearchService $search;
	private int $member;
	private int $held;
	private int $suspended;

	public function set_up(): void {
		parent::set_up();
		Installer::run();
		$this->search    = new SearchService();
		$author          = self::factory()->user->create();
		$this->member    = self::factory()->user->create();
		$this->held      = self::factory()->user->create();
		$this->suspended = self::factory()->user->create();
		$held            = $this->held;
		add_filter( 'buddynext_member_hold', static fn( $h, $uid ) => (int) $uid === $held ? array( 'url' => home_url( '/hold/' ) ) : $h, 10, 2 );
		buddynext_service( 'moderation' )->suspend_user( $this->suspended, self::factory()->user->create( array( 'role' => 'administrator' ) ), 'test' );
		$this->search->index( 'gizmo', 9201, 'Quillfox members gizmo', 'body', $author, 'members' );
		$this->search->index( 'gizmo', 9202, 'Quillfox public gizmo', 'body', $author, 'public' );
	}

	/**
	 * @return int[]
	 */
	private function ids( int $viewer ): array {
		$result = $this->search->search( 'Quillfox', 'gizmo', 20, 1, $viewer );
		return array_map( 'intval', array_column( $result['items'], 'object_id' ) );
	}

	public function test_the_value_is_stored_as_members(): void {
		global $wpdb;
		$this->assertSame( 'members', $wpdb->get_var( "SELECT visibility FROM {$wpdb->prefix}bn_search_index WHERE object_type = 'gizmo' AND object_id = 9201" ) );
	}

	public function test_a_guest_never_gets_a_members_row_and_the_public_row_shows(): void {
		$this->assertSame( array( 9202 ), $this->ids( 0 ) );
		$this->assertSame( 1, $this->search->search( 'Quillfox', 'gizmo', 20, 1, 0 )['total'] );
	}

	public function test_an_active_member_finds_it_and_counts_agree(): void {
		$result = $this->search->search( 'Quillfox', 'gizmo', 20, 1, $this->member );
		$this->assertEqualsCanonicalizing( array( 9201, 9202 ), array_map( 'intval', array_column( $result['items'], 'object_id' ) ) );
		$this->assertSame( 2, $result['total'] );
	}

	public function test_a_held_or_suspended_member_does_not_find_it(): void {
		$this->assertSame( array( 9202 ), $this->ids( $this->held ) );
		$this->assertSame( array( 9202 ), $this->ids( $this->suspended ) );
		$this->assertSame( 1, $this->search->search( 'Quillfox', 'gizmo', 20, 1, $this->held )['total'] );
	}
}
