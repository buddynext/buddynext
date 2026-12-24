<?php
/**
 * Explore, Community Admin and Insights show the same members, Spaces and posts.
 *
 * One site read 264 / 262 / 264 members, 37 / 40 / 43 Spaces and 241 / 290 posts:
 * Explore counted every WordPress user, open Spaces only and the posts its deck can
 * show; Insights (and the Community Admin overview built on it) counted every
 * Space, archived included, under an "Active spaces" label and every post row,
 * drafts and deleted ones included.
 *
 * @package BuddyNext\Tests\Feed
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Feed;

use BuddyNext\Admin\AdminHub;
use BuddyNext\Admin\Insights;
use BuddyNext\Core\Installer;
use BuddyNext\Feed\ExploreService;

/**
 * @covers \BuddyNext\Core\CommunityCounts
 * @covers \BuddyNext\Feed\ExploreService::pulse
 * @covers \BuddyNext\Admin\Insights::metrics
 */
class CommunityCountsAgreeTest extends \WP_UnitTestCase {

	public function test_every_surface_counts_the_same_way(): void {
		global $wpdb;
		Installer::run();

		$member = self::factory()->user->create();
		$held   = self::factory()->user->create();
		update_user_meta( $held, 'bn_pending_approval', '1' );

		$spaces = buddynext_service( 'spaces' );
		$live   = $spaces->create( $member, array( 'name' => 'Live', 'slug' => 'live-cc' ) );
		$gone   = $spaces->create( $member, array( 'name' => 'Gone', 'slug' => 'gone-cc' ) );
		$spaces->archive( (int) $gone, $member );

		$spaces->create( $member, array( 'name' => 'Hidden', 'slug' => 'hidden-cc', 'type' => 'secret' ) );
		$spaces->create( $member, array( 'name' => 'Child', 'slug' => 'child-cc', 'parent_id' => (int) $live ) );

		$posts = buddynext_service( 'post_service' );
		$posts->create( $member, array( 'type' => 'text', 'content' => 'Published', 'privacy' => 'public' ) );
		$draft = (int) $posts->create( $member, array( 'type' => 'text', 'content' => 'Draft', 'privacy' => 'public' ) );
		$wpdb->update( $wpdb->prefix . 'bn_posts', array( 'status' => 'draft' ), array( 'id' => $draft ) );

		delete_transient( 'buddynext_explore_pulse' );
		delete_transient( 'bn_insights_metrics' );
		wp_cache_flush();
		$pulse    = ( new ExploreService() )->pulse();
		$metrics  = ( new Insights() )->metrics();
		$overview = AdminHub::overview_stats();

		$users = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->users}" );
		$this->assertSame( $users - 1, $pulse['members'], 'A member awaiting approval is not counted.' );
		$this->assertSame( $pulse['members'], $metrics['members_total'] );
		$this->assertSame( $pulse['members'], $overview['members_total'] );

		$live_spaces = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}bn_spaces WHERE is_archived = 0" );
		$this->assertIsInt( $live );
		$this->assertSame( $live_spaces, $metrics['spaces_total'], 'The owner sees every Space, not the archived one.' );
		$this->assertSame( $live_spaces, $overview['active_spaces'] );
		$this->assertSame( $live_spaces - 2, $pulse['spaces'], 'A visitor sees neither the secret Space nor the sub-space.' );
		$listed = $spaces->list_spaces_with_total( $spaces->directory_request( 0, false, array(), 1 )['query_args'] );
		$this->assertSame( $listed['total'], $pulse['spaces'], 'Explore and the directory agree.' );

		$published = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}bn_posts WHERE status = 'published'" );
		$this->assertSame( $published, $pulse['posts'], 'A draft is not counted.' );
		$this->assertSame( $pulse['posts'], $metrics['posts_total'] );
		$this->assertSame( $published, \BuddyNext\Core\CommunityCounts::posts( '2000-01-01 00:00:00' ), 'Since a past time: every published post.' );
		$this->assertSame( 0, \BuddyNext\Core\CommunityCounts::posts( gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ) ), 'Since a future time: none.' );
	}
}
