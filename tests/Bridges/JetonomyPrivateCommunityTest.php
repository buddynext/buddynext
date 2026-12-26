<?php
/**
 * Jetonomy's Community Access set to signed-in members closes every forum surface BuddyNext shows a guest.
 *
 * @package BuddyNext\Tests\Bridges
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Bridges;

use BuddyNext\Bridges\JetonomyBridge;
use BuddyNext\Core\PrivateCommunity;
use BuddyNext\Feed\IntegrationActivity;

/**
 * @covers \BuddyNext\Bridges\JetonomyBridge
 */
class JetonomyPrivateCommunityTest extends \WP_UnitTestCase {

	private int $author;

	public function set_up(): void {
		parent::set_up();
		if ( ! class_exists( 'Jetonomy\Visibility' ) ) {
			// Stand-in with Jetonomy's own reading of the setting; BUDDYNEXT_TEST_PARTNERS=jetonomy uses the real one.
			eval( 'namespace Jetonomy; class Visibility { public static function get_mode(): string { $s = get_option( "jetonomy_settings", array() ); return apply_filters( "jetonomy_require_login_for_content", isset( $s["guest_read"] ) && empty( $s["guest_read"] ) ) ? "private" : "public"; } }' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged
		}
		( new JetonomyBridge() )->init();
		$this->author = self::factory()->user->create();
		update_option( 'jetonomy_settings', array( 'guest_read' => true ) );
	}

	private function card( int $topic ): int {
		return IntegrationActivity::publish( $this->author, 'started a discussion', "https://example.test/t{$topic}/", "Topic {$topic}", 'discussion', 'Opening text', 0, array( 'post_id' => $topic ) );
	}

	private function can_read( int $post_id, int $viewer ): bool {
		return null === buddynext_service( 'post_service' )->visibility_error( $post_id, $viewer );
	}

	public function test_cards_follow_community_access_both_ways(): void {
		$card  = $this->card( 9101 );
		$other = IntegrationActivity::publish( $this->author, 'posted a job', 'https://example.test/job/', 'A job', 'job', '', 0, array( 'job_id' => 9101 ) );
		$this->assertTrue( $this->can_read( $card, 0 ), 'Positive control: an open community card is public.' );

		update_option( 'jetonomy_settings', array( 'guest_read' => false ) );
		$this->assertFalse( $this->can_read( $card, 0 ), 'A guest no longer reads the card.' );
		$this->assertTrue( $this->can_read( $card, self::factory()->user->create() ), 'A member still does.' );
		$this->assertTrue( $this->can_read( $other, 0 ), 'Other cards are not touched.' );

		update_option( 'jetonomy_settings', array( 'guest_read' => true ) );
		$this->assertTrue( $this->can_read( $card, 0 ), 'Opening the community opens the card again.' );
	}

	public function test_our_private_community_closes_the_forums_and_opens_them_again(): void {
		PrivateCommunity::register();
		$card = $this->card( 9102 );
		$this->assertFalse( apply_filters( 'jetonomy_require_login_for_content', false ), 'Positive control: an open community asks nothing.' );

		update_option( PrivateCommunity::OPTION, true );
		$this->assertTrue( apply_filters( 'jetonomy_require_login_for_content', false ) );
		$this->assertFalse( apply_filters( 'jetonomy_content_can_access', false, 0 ), 'A guest stays out.' );
		if ( 'private' !== \Jetonomy\Visibility::get_mode() ) {
			$this->markTestSkipped( 'This Jetonomy does not ask BuddyNext yet.' );
		}
		$this->assertFalse( $this->can_read( $card, 0 ) );

		update_option( PrivateCommunity::OPTION, false );
		$this->assertTrue( $this->can_read( $card, 0 ), 'Opening the community opens the card again.' );
	}

	public function test_the_whole_type_change_works_in_batches(): void {
		global $wpdb;
		$total = \BuddyNext\Feed\PostService::AUDIENCE_BATCH + 3;
		$rows  = array();
		for ( $i = 0; $i < $total; $i++ ) {
			$rows[] = $wpdb->prepare( "( %d, 'discussion', 'x', 'public', 'published', UTC_TIMESTAMP() )", $this->author );
		}
		$wpdb->query( "INSERT INTO {$wpdb->prefix}bn_posts ( user_id, type, content, privacy, status, created_at ) VALUES " . implode( ',', $rows ) ); // phpcs:ignore WordPress.DB
		update_option( 'jetonomy_settings', array( 'guest_read' => false ) );
		$left = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}bn_posts WHERE type = 'discussion' AND privacy = 'public' AND user_id = %d", $this->author ) );
		$this->assertSame( 0, $left );
	}

	public function test_a_guest_finds_no_topics_in_search_or_lists(): void {
		$bridge = new JetonomyBridge();
		update_option( 'jetonomy_settings', array( 'guest_read' => false ) );
		if ( ! class_exists( 'Jetonomy\Models\Post' ) ) {
			eval( 'namespace Jetonomy\Models; class Post {}' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged
		}
		wp_set_current_user( 0 );
		$this->assertSame( array(), $bridge->search_viewable_ids( null, 'discussion', array( 1, 2 ), 0 ) );
		$this->assertNull( $bridge->search_viewable_ids( null, 'job', array( 1, 2 ), 0 ), 'Other types: no opinion.' );
		wp_cache_set( 'jt_dcount_' . $this->author, 7, ( new \ReflectionClassConstant( JetonomyBridge::class, 'CACHE_GROUP' ) )->getValue() );
		$this->assertSame( 0, $bridge->discussion_count( $this->author ), 'A guest gets no count.' );
		wp_set_current_user( $this->author );
		$this->assertSame( 7, $bridge->discussion_count( $this->author ), 'A member gets it.' );
	}
}
