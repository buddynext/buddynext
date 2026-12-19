<?php
/**
 * Growth and engagement abilities: search, hashtags, onboarding status, scheduled
 * posts, drafts, announcements and Space invites each run for the viewer their
 * REST route serves, refuse whom it refuses, and disappear with their feature.
 *
 * @package BuddyNext\Tests\Abilities
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Abilities;

use BuddyNext\Core\Abilities;
use BuddyNext\Core\PrivateCommunity;
use BuddyNext\Hashtags\HashtagService;
use WP_REST_Request;

/**
 * @covers \BuddyNext\Abilities\GrowthAbilities
 * @covers \BuddyNext\Abilities\FeedAbilities
 * @covers \BuddyNext\Abilities\SpaceAbilities
 */
class GrowthAbilitiesTest extends AbilityParityTestCase {

	public function tear_down(): void {
		delete_option( 'buddynext_features' );
		parent::tear_down();
	}

	public function test_annotations_are_honest(): void {
		$this->assert_annotations(
			array(
				'buddynext-search/search-community' => array( true, false ),
			),
			'buddynext-search'
		);
		$this->assert_annotations(
			array(
				'buddynext-hashtags/list-trending-hashtags' => array( true, false ),
				'buddynext-hashtags/follow-hashtag'         => array( false, false ),
				'buddynext-hashtags/unfollow-hashtag'       => array( false, false ),
			),
			'buddynext-hashtags'
		);
		$this->assert_annotations( array( 'buddynext-onboarding/get-onboarding-status' => array( true, false ) ), 'buddynext-onboarding' );
		$this->assert_annotations(
			array(
				'buddynext-feed/schedule-post'        => array( false, false ),
				'buddynext-feed/list-scheduled-posts' => array( true, false ),
				'buddynext-feed/get-my-draft'         => array( true, false ),
				'buddynext-feed/announce'             => array( false, false ),
				'buddynext-feed/end-announcement'     => array( false, false ),
			),
			'buddynext-feed'
		);
		$this->assert_annotations( array( 'buddynext-spaces/invite-to-space' => array( false, false ) ), 'buddynext-spaces' );
	}

	public function test_search_and_trending_match_rest_and_close_with_a_private_community(): void {
		$member = $this->member();
		$post   = (int) $this->rest( $member, 'POST', '/buddynext/v1/posts', array( 'content' => 'Growing the garden #growth' ) )->get_data()['id'];
		( new HashtagService() )->sync( 'post', $post, array( 'growth' ) );

		foreach ( array( 'guest' => 0, 'member' => $member ) as $who => $viewer ) {
			$this->assert_read_parity( $viewer, 'buddynext-search/search-community', array( 'q' => 'garden' ), '/buddynext/v1/search', null, $who );
			$this->assert_read_parity( $viewer, 'buddynext-hashtags/list-trending-hashtags', array(), '/buddynext/v1/hashtags/trending', array(), $who, true );
		}
		$trending = $this->run_ability( $member, 'buddynext-hashtags/list-trending-hashtags', array() );
		$this->assertContains( 'growth', array_column( $trending['items'], 'slug' ) );

		update_option( PrivateCommunity::OPTION, 1 );
		$this->assertWPError( $this->assert_read_parity( 0, 'buddynext-search/search-community', array( 'q' => 'garden' ), '/buddynext/v1/search', null, 'private-community guest' ) );
		$this->assertWPError( $this->assert_read_parity( 0, 'buddynext-hashtags/list-trending-hashtags', array(), '/buddynext/v1/hashtags/trending', array(), 'private-community guest', true ) );
	}

	public function test_follow_and_unfollow_hashtag_allowed_and_refused(): void {
		$member = $this->member();
		( new HashtagService() )->register( 'welcome' );

		$this->assert_refused_like_rest( 0, 'buddynext-hashtags/follow-hashtag', array( 'slug' => 'welcome' ), 'POST', '/buddynext/v1/hashtags/welcome/follow', array(), 'guest' );
		$this->assert_refused_like_rest( 0, 'buddynext-hashtags/unfollow-hashtag', array( 'slug' => 'welcome' ), 'DELETE', '/buddynext/v1/hashtags/welcome/follow', array(), 'guest' );

		$this->assertTrue( $this->assert_allowed( $member, 'buddynext-hashtags/follow-hashtag', array( 'slug' => 'welcome' ) )['following'] );
		$this->assertFalse( $this->assert_allowed( $member, 'buddynext-hashtags/unfollow-hashtag', array( 'slug' => 'welcome' ) )['following'] );
	}

	public function test_onboarding_status_and_draft_are_the_members_own(): void {
		$member = $this->member();
		$this->assert_refused_like_rest( 0, 'buddynext-onboarding/get-onboarding-status', array(), 'GET', '/buddynext/v1/me/onboarding', array(), 'guest' );
		$this->assert_refused_like_rest( 0, 'buddynext-feed/get-my-draft', array(), 'GET', '/buddynext/v1/me/drafts', array(), 'guest' );

		$this->assert_read_parity( $member, 'buddynext-onboarding/get-onboarding-status', array(), '/buddynext/v1/me/onboarding', null, 'member' );

		$this->rest( $member, 'POST', '/buddynext/v1/me/drafts', array( 'payload' => array( 'content' => 'Half a thought' ) ) );
		$draft = $this->assert_read_parity( $member, 'buddynext-feed/get-my-draft', array(), '/buddynext/v1/me/drafts', null, 'member' );
		$this->assertSame( 'Half a thought', $draft['payload']['content'] );
	}

	public function test_schedule_post_and_list_scheduled_posts(): void {
		$member = $this->member();
		$when   = gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS );
		$input  = array(
			'content'      => 'Tomorrow, the garden opens.',
			'scheduled_at' => $when,
		);

		$this->assert_refused_like_rest( 0, 'buddynext-feed/schedule-post', $input, 'POST', '/buddynext/v1/posts', $input, 'guest' );
		$this->assert_refused_like_rest( 0, 'buddynext-feed/list-scheduled-posts', array(), 'GET', '/buddynext/v1/me/scheduled-posts', array(), 'guest' );

		$post = $this->assert_allowed( $member, 'buddynext-feed/schedule-post', $input );
		$this->assertSame( 'scheduled', $post['status'] );

		$mine = $this->assert_read_parity( $member, 'buddynext-feed/list-scheduled-posts', array(), '/buddynext/v1/me/scheduled-posts', null, 'member' );
		$this->assertContains( (int) $post['id'], array_map( 'intval', array_column( $mine['items'], 'id' ) ) );
		$other = $this->run_ability( $this->member(), 'buddynext-feed/list-scheduled-posts', array() );
		$this->assertSame( array(), $other['items'], 'Another member never sees them.' );
	}

	public function test_announce_and_end_need_the_announce_permission(): void {
		$admin  = $this->admin();
		$member = $this->member();
		$input  = array( 'content' => 'The garden opens on Saturday.' );

		$this->assert_refused_like_rest( 0, 'buddynext-feed/announce', $input, 'POST', '/buddynext/v1/posts', $input + array( 'type' => 'announcement' ), 'guest' );
		$this->assert_refused_like_rest( $member, 'buddynext-feed/announce', $input, 'POST', '/buddynext/v1/posts', $input + array( 'type' => 'announcement' ), 'member (wrong role)' );

		$id = (int) $this->assert_allowed( $admin, 'buddynext-feed/announce', $input )['id'];
		$this->assertGreaterThan( 0, $id );

		$end = '/buddynext/v1/feed/announcements/' . $id . '/end';
		$this->assert_refused_like_rest( 0, 'buddynext-feed/end-announcement', array( 'id' => $id ), 'POST', $end, array(), 'guest' );
		$this->assert_refused_like_rest( $member, 'buddynext-feed/end-announcement', array( 'id' => $id ), 'POST', $end, array(), 'member (wrong role)' );
		$this->assertTrue( $this->assert_allowed( $admin, 'buddynext-feed/end-announcement', array( 'id' => $id ) )['ended'] );
	}

	public function test_invite_to_space_needs_a_role_that_may_invite(): void {
		$owner   = $this->member();
		$plain   = $this->member();
		$invitee = $this->member();
		$space   = (int) $this->rest( $owner, 'POST', '/buddynext/v1/spaces', array( 'name' => 'Invite Garden' ) )->get_data()['id'];
		$this->rest( $plain, 'POST', '/buddynext/v1/spaces/' . $space . '/join' );
		$input = array(
			'id'      => $space,
			'user_id' => $invitee,
		);
		$path  = '/buddynext/v1/spaces/' . $space . '/invite';

		$this->assert_refused_like_rest( 0, 'buddynext-spaces/invite-to-space', $input, 'POST', $path, array( 'user_id' => $invitee ), 'guest' );
		$this->assert_refused_like_rest( $plain, 'buddynext-spaces/invite-to-space', $input, 'POST', $path, array( 'user_id' => $invitee ), 'plain member (wrong role)' );
		$this->assertTrue( $this->assert_allowed( $owner, 'buddynext-spaces/invite-to-space', $input )['invited'] );
	}

	public function test_a_feature_switched_off_takes_its_abilities_away(): void {
		update_option(
			'buddynext_features',
			array(
				'hashtags'        => false,
				'announcements'   => false,
				'onboarding'      => false,
				'scheduled-posts' => false,
			)
		);
		$names = array_keys( ( new Abilities() )->registry()->abilities() );

		foreach ( array( 'buddynext-hashtags/list-trending-hashtags', 'buddynext-hashtags/follow-hashtag', 'buddynext-hashtags/unfollow-hashtag', 'buddynext-feed/announce', 'buddynext-feed/end-announcement', 'buddynext-onboarding/get-onboarding-status', 'buddynext-feed/schedule-post', 'buddynext-feed/list-scheduled-posts' ) as $name ) {
			$this->assertNotContains( $name, $names, "$name is gone while its feature is off." );
		}
		$this->assertContains( 'buddynext-search/search-community', $names, 'Abilities of features that stay on remain.' );
		$this->assertContains( 'buddynext-feed/get-my-draft', $names );
	}

	public function test_an_ability_runs_over_the_abilities_rest_api(): void {
		wp_set_current_user( $this->member() );
		$request = new WP_REST_Request( 'GET', '/wp-abilities/v1/abilities/buddynext-onboarding/get-onboarding-status/run' );
		$response = rest_do_request( $request );

		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$this->assertArrayHasKey( 'complete', (array) $response->get_data() );
	}
}
