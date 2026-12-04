<?php
/**
 * An achievement card (a type flagged `congratulate`) tells a viewer whether they may
 * congratulate, whether they already did, and what to prefill.
 *
 * @package BuddyNext\Tests\Feed
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Feed;

use BuddyNext\Core\Installer;
use BuddyNext\Feed\IntegrationActivity;

/**
 * @covers \BuddyNext\Feed\IntegrationActivity
 */
class CongratulateStateTest extends \WP_UnitTestCase {

	private int $holder = 0;
	private int $viewer = 0;

	public function set_up(): void {
		parent::set_up();
		Installer::run();
		add_filter(
			'buddynext_integration_card_types',
			static function ( array $types ): array {
				$types['badge']  = array( 'label' => 'Badge', 'icon' => 'award', 'congratulate' => true );
				$types['widget'] = array( 'label' => 'Widget', 'icon' => 'link' );
				return $types;
			}
		);
		$this->holder = self::factory()->user->create( array( 'display_name' => 'Maya Okafor' ) );
		$this->viewer = self::factory()->user->create();
	}

	private function card( string $type = 'badge', string $status = 'published', int $space = 0 ): array {
		global $wpdb;
		$wpdb->insert(
			$wpdb->prefix . 'bn_posts',
			array(
				'user_id'    => $this->holder,
				'content'    => 'earned a badge',
				'type'       => $type,
				'privacy'    => 'public',
				'status'     => $status,
				'space_id'   => $space,
				'created_at' => current_time( 'mysql', true ),
			)
		);
		return array(
			'id'       => (int) $wpdb->insert_id,
			'user_id'  => $this->holder,
			'type'     => $type,
			'status'   => $status,
			'space_id' => $space,
		);
	}

	private function comment( int $post, int $user, int $deleted = 0 ): void {
		global $wpdb;
		$wpdb->insert(
			$wpdb->prefix . 'bn_comments',
			array(
				'user_id'     => $user,
				'object_type' => 'post',
				'object_id'   => $post,
				'content'     => 'c',
				'is_deleted'  => $deleted,
				'created_at'  => current_time( 'mysql', true ),
				'updated_at'  => current_time( 'mysql', true ),
			)
		);
	}

	/** @return array<string,mixed> The card's congratulate state for a viewer, primed the way a page primes it. */
	private function state( array $item, int $viewer ): array {
		IntegrationActivity::prime_live( array( $item ), $viewer );
		$out = IntegrationActivity::enrich_item( $item, $viewer );
		return (array) ( $out['card']['congratulate'] ?? array() );
	}

	public function test_another_member_may_congratulate_and_has_not_yet(): void {
		$s = $this->state( $this->card(), $this->viewer );
		$this->assertTrue( $s['allowed'] );
		$this->assertFalse( $s['done'] );
		$this->assertSame( 'Congratulations, Maya! 🎉', $s['prefill'] );
	}

	public function test_not_allowed_on_the_viewers_own_card(): void {
		$this->assertFalse( $this->state( $this->card(), $this->holder )['allowed'] );
	}

	public function test_not_allowed_for_a_guest(): void {
		$this->assertFalse( $this->state( $this->card(), 0 )['allowed'] );
	}

	public function test_not_allowed_where_the_viewer_cannot_comment(): void {
		$this->assertFalse( $this->state( $this->card( 'badge', 'draft' ), $this->viewer )['allowed'], 'an unpublished card' );

		global $wpdb;
		$wpdb->insert( $wpdb->prefix . 'bn_space_bans', array( 'space_id' => 991, 'user_id' => $this->viewer, 'banned_by' => 1, 'created_at' => current_time( 'mysql', true ) ) );
		$this->assertFalse( $this->state( $this->card( 'badge', 'published', 991 ), $this->viewer )['allowed'], 'banned from the Space' );
		$this->assertTrue( $this->state( $this->card(), $this->viewer )['allowed'], 'the same viewer elsewhere' );
	}

	public function test_not_allowed_when_comments_are_switched_off(): void {
		add_filter( 'buddynext_feature_comments', '__return_false' );
		$this->assertFalse( $this->state( $this->card(), $this->viewer )['allowed'] );
	}

	public function test_any_comment_by_the_viewer_counts_as_done(): void {
		$card = $this->card();
		$this->comment( $card['id'], self::factory()->user->create() );
		$this->assertFalse( $this->state( $card, $this->viewer )['done'], 'somebody else commented' );
		$this->comment( $card['id'], $this->viewer, 1 );
		$this->assertFalse( $this->state( $card, $this->viewer )['done'], 'a deleted comment does not count' );
		$this->comment( $card['id'], $this->viewer );
		$this->assertTrue( $this->state( $card, $this->viewer )['done'] );
	}

	public function test_an_unflagged_card_gets_no_congratulate_and_asks_nothing(): void {
		global $wpdb;
		$item = $this->card( 'widget' );
		$before = $wpdb->num_queries;
		IntegrationActivity::prime_live( array( $item ), $this->viewer );
		$asked = $wpdb->num_queries - $before;
		$out   = IntegrationActivity::enrich_item( $item, $this->viewer );
		$this->assertArrayNotHasKey( 'congratulate', $out['card'] );

		$flagged = array_map( fn() => $this->card(), range( 1, 20 ) );
		$q0      = $wpdb->num_queries;
		IntegrationActivity::prime_live( $flagged, $this->viewer );
		$twenty = $wpdb->num_queries - $q0;
		$this->assertLessThanOrEqual( $asked + 2, $twenty, "20 flagged cards: {$twenty} queries vs {$asked} for one plain card" );
	}
}
