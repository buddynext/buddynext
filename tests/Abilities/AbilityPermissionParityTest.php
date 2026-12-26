<?php
/**
 * Every registered ability, for six kinds of viewer on real fixtures: only a site
 * administrator may run it, and an administrator told "permitted" is not then
 * refused by the route behind it.
 *
 * @package BuddyNext\Tests\Abilities
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Abilities;

use BuddyNext\Core\PermissionService;
use WP_Error;

/**
 * @covers \BuddyNext\Abilities\Registry
 */
class AbilityPermissionParityTest extends AbilityParityTestCase {

	/**
	 * Fixtures for one (ability, viewer) pair: a post and comment in a Space, a
	 * Space with a pending request, a report, a plain target member.
	 *
	 * @return array<string, int|array<string, int>>
	 */
	private function fixtures(): array {
		$owner  = $this->member( 'Space Owner' );
		$author = $this->member( 'Author' );
		$asker  = $this->member( 'Asker' );
		$joined = $this->member( 'Joined' );
		$target = $this->member( 'Target' );
		$admin  = $this->admin();

		$open    = (int) $this->rest( $owner, 'POST', '/buddynext/v1/spaces', array( 'name' => 'Open ' . wp_generate_password( 5, false ) ) )->get_data()['id'];
		$private = (int) $this->rest( $owner, 'POST', '/buddynext/v1/spaces', array( 'name' => 'Private ' . wp_generate_password( 5, false ), 'type' => 'private' ) )->get_data()['id'];
		$this->rest( $author, 'POST', "/buddynext/v1/spaces/$open/join" );
		$this->rest( $joined, 'POST', "/buddynext/v1/spaces/$private/join" );
		$this->rest( $owner, 'POST', "/buddynext/v1/spaces/$private/members/$joined/approve" );
		$this->rest( $asker, 'POST', "/buddynext/v1/spaces/$private/join" );

		$post    = (int) $this->rest( $author, 'POST', '/buddynext/v1/posts', array( 'content' => 'Fixture post', 'space_id' => $open ) )->get_data()['id'];
		$comment = (int) $this->rest( $author, 'POST', '/buddynext/v1/comments', array( 'object_type' => 'post', 'object_id' => $post, 'content' => 'Fixture comment' ) )->get_data()['id'];
		$report  = (int) $this->rest( $this->member(), 'POST', '/buddynext/v1/reports', array( 'object_type' => 'post', 'object_id' => $post, 'reason' => 'spam' ) )->get_data()['id'];
		$announcement = (int) $this->rest( $admin, 'POST', '/buddynext/v1/posts', array( 'content' => 'Fixture announcement', 'type' => 'announcement' ) )->get_data()['id'];
		( new \BuddyNext\Hashtags\HashtagService() )->register( 'fixture' );
		$this->assertGreaterThan( 0, $post * $comment * $report * $open * $private * $announcement, 'The fixtures exist.' );

		// Viewers. The Space moderator moderates BOTH Spaces.
		$space_mod = $this->member( 'Space Mod' );
		foreach ( array( $open, $private ) as $space ) {
			$this->rest( $space_mod, 'POST', "/buddynext/v1/spaces/$space/join" );
			$this->rest( $owner, 'POST', "/buddynext/v1/spaces/$space/members/$space_mod/approve" );
			$this->rest( $owner, 'PUT', "/buddynext/v1/spaces/$space/members/$space_mod/role", array( 'role' => 'moderator' ) );
		}
		$site_mod = $this->member( 'Site Mod' );
		buddynext_service( 'roles' )->set_role( $site_mod, 'moderator' );
		$suspended = $this->member( 'Suspended' );
		$this->rest( $admin, 'POST', "/buddynext/v1/users/$suspended/suspend", array( 'reason' => 'Fixture' ) );
		$this->assertTrue( buddynext_service( 'moderation' )->is_suspended( $suspended ), 'The suspended viewer is suspended.' );

		// A notification for each signed-in viewer, so marking one read is about THEIR row.
		$viewers = array(
			'guest'           => 0,
			'member'          => $this->member( 'Plain Member' ),
			'suspended'       => $suspended,
			'Space moderator' => $space_mod,
			'site moderator'  => $site_mod,
			'admin'           => $admin,
		);
		$notes   = array();
		foreach ( $viewers as $viewer ) {
			$notes[ $viewer ] = $viewer > 0 ? (int) buddynext_service( 'notifications' )->create(
				array(
					'recipient_id' => $viewer,
					'type'         => 'follow',
					'sender_id'    => $target,
				)
			) : 0;
		}

		return array(
			'notes'        => $notes,
			'announcement' => $announcement,
			'post'         => $post,
			'comment'      => $comment,
			'open'         => $open,
			'private'      => $private,
			'asker'        => $asker,
			'joined'       => $joined,
			'target'       => $target,
			'report'       => $report,
			'viewers'      => $viewers,
		);
	}

	/**
	 * The input for each ability, built from the fixtures. A new ability with no
	 * entry fails this test, so every ability stays covered.
	 *
	 * @param array<string, mixed> $f Fixtures.
	 * @return array<string, array<string, mixed>>
	 */
	private function inputs( array $f, int $viewer = 0 ): array {
		$post   = array( 'id' => $f['post'] );
		$object = array( 'object_type' => 'post', 'object_id' => $f['post'] );
		$member = array( 'id' => $f['target'] );
		$in     = array( 'id' => $f['private'], 'user_id' => $f['joined'] );
		return array(
			'buddynext-feed/get-home-feed'                        => array(),
			'buddynext-feed/create-post'                          => array( 'content' => 'A new post' ),
			'buddynext-feed/update-post'                          => $post + array( 'content' => 'Edited' ),
			'buddynext-feed/delete-post'                          => $post,
			'buddynext-feed/list-comments'                        => $object,
			'buddynext-feed/add-comment'                          => $object + array( 'content' => 'A new comment' ),
			'buddynext-feed/delete-comment'                       => array( 'id' => $f['comment'] ),
			'buddynext-feed/toggle-reaction'                      => $object + array( 'emoji' => 'like' ),
			'buddynext-feed/bookmark-post'                        => $post,
			'buddynext-feed/remove-bookmark'                      => $post,
			'buddynext-feed/list-bookmarks'                       => array(),
			'buddynext-notifications/list-notifications'          => array(),
			'buddynext-notifications/get-unread-count'            => array(),
			'buddynext-notifications/mark-notification-read'      => array( 'id' => $f['notes'][ $viewer ] ?? 0 ),
			'buddynext-notifications/mark-all-notifications-read' => array(),
			'buddynext-spaces/list-spaces'                        => array(),
			'buddynext-spaces/list-my-spaces'                     => array(),
			'buddynext-spaces/get-space'                          => array( 'id' => $f['open'] ),
			'buddynext-spaces/join-space'                         => array( 'id' => $f['open'] ),
			'buddynext-spaces/leave-space'                        => array( 'id' => $f['open'] ),
			'buddynext-spaces/list-space-members'                 => array( 'id' => $f['open'] ),
			'buddynext-spaces/list-join-requests'                 => array( 'id' => $f['private'] ),
			'buddynext-spaces/approve-join-request'               => array( 'id' => $f['private'], 'user_id' => $f['asker'] ),
			'buddynext-spaces/decline-join-request'               => array( 'id' => $f['private'], 'user_id' => $f['asker'] ),
			'buddynext-spaces/ban-member'                         => $in + array( 'reason' => 'Spam' ),
			'buddynext-spaces/unban-member'                       => $in,
			'buddynext-spaces/change-member-role'                 => $in + array( 'role' => 'moderator' ),
			'buddynext-moderation/list-reports'                   => array(),
			'buddynext-moderation/dismiss-report'                 => array( 'id' => $f['report'] ),
			'buddynext-moderation/remove-reported-content'        => array( 'id' => $f['report'] ),
			// A site moderator must set an end date; an indefinite suspension is a site administrator's (the service decides from the body).
			'buddynext-moderation/suspend-member'                 => $member + array( 'reason' => 'Spam', 'duration_days' => 3 ),
			'buddynext-moderation/lift-suspension'                => $member,
			'buddynext-moderation/list-appeals'                   => array(),
			'buddynext-moderation/approve-appeal'                 => array( 'id' => 999999 ),
			'buddynext-moderation/deny-appeal'                    => array( 'id' => 999999 ),
			'buddynext-community/get-overview'                    => array(),
			'buddynext-members/get-profile'                       => $member,
			'buddynext-members/search-members'                    => array(),
			'buddynext-members/update-my-profile'                 => array( 'display_name' => 'Renamed' ),
			'buddynext-members/follow-member'                     => $member,
			'buddynext-members/unfollow-member'                   => $member,
			'buddynext-members/send-connection-request'           => $member,
			'buddynext-members/accept-connection-request'         => $member,
			'buddynext-members/decline-connection-request'        => $member,
			'buddynext-members/list-my-connections'               => array(),
			'buddynext-members/block-member'                      => $member,
			'buddynext-members/mute-member'                       => $member,
			'buddynext-feed/schedule-post'                        => array( 'content' => 'A scheduled post', 'scheduled_at' => gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ) ),
			'buddynext-feed/list-scheduled-posts'                 => array(),
			'buddynext-feed/get-my-draft'                         => array(),
			'buddynext-feed/announce'                             => array( 'content' => 'A new announcement' ),
			'buddynext-feed/end-announcement'                     => array( 'id' => $f['announcement'] ),
			'buddynext-spaces/invite-to-space'                    => array( 'id' => $f['open'], 'user_id' => $f['target'] ),
			'buddynext-search/search-community'                   => array( 'q' => 'Fixture' ),
			'buddynext-hashtags/list-trending-hashtags'           => array(),
			'buddynext-hashtags/follow-hashtag'                   => array( 'slug' => 'fixture' ),
			'buddynext-hashtags/unfollow-hashtag'                 => array( 'slug' => 'fixture' ),
			'buddynext-onboarding/get-onboarding-status'          => array(),
			'buddynext-spaces/update-space-settings' => array( 'id' => $f['open'] ) + array( 'fields' => array( 'who_can_post' => 'mods' ) ),
			'buddynext-spaces/get-invite-link' => array( 'id' => $f['open'] ),
			'buddynext-spaces/create-invite-link' => array( 'id' => $f['open'] ),
			'buddynext-spaces/delete-invite-link' => array( 'id' => $f['open'] ),
			'buddynext-spaces/create-space' => array( 'name' => 'Made by an assistant' ),
			'buddynext-spaces/update-space' => array( 'id' => $f['open'] ),
			'buddynext-spaces/delete-space' => array( 'id' => $f['open'] ),
			'buddynext-spaces/archive-space' => array( 'id' => $f['open'] ),
			'buddynext-spaces/unarchive-space' => array( 'id' => $f['open'] ),
			'buddynext-spaces/transfer-space' => array( 'id' => $f['private'], 'new_owner_id' => $f['joined'] ),
			'buddynext-spaces/list-featured-spaces' => array(),
			'buddynext-spaces/set-featured-spaces' => array( 'ids' => array( $f['open'] ) ),
			'buddynext-spaces/get-auto-join-progress' => array( 'id' => $f['open'] ),
			'buddynext-spaces/run-auto-join' => array( 'id' => $f['open'] ),
			'buddynext-spaces/list-space-categories' => array(),
			'buddynext-spaces/create-space-category' => array( 'name' => 'Fixture category' ),
			'buddynext-spaces/update-space-category' => array( 'id' => 999999 ),
			'buddynext-spaces/delete-space-category' => array( 'id' => 999999 ),
			'buddynext-members/list-profile-fields' => array(),
			'buddynext-members/create-profile-field' => array( 'field_key' => 'fixture', 'label' => 'Fixture', 'group_id' => 1 ),
			'buddynext-members/update-profile-field' => array( 'id' => 999999 ),
			'buddynext-members/delete-profile-field' => array( 'id' => 999999 ),
			'buddynext-members/move-profile-field' => array( 'id' => 999999, 'direction' => 'up' ),
			'buddynext-members/create-profile-group' => array( 'group_key' => 'fixture', 'label' => 'Fixture' ),
			'buddynext-members/update-profile-group' => array( 'id' => 999999 ),
			'buddynext-members/delete-profile-group' => array( 'id' => 999999 ),
			'buddynext-members/move-profile-group' => array( 'id' => 999999, 'direction' => 'up' ),
			'buddynext-members/list-member-types' => array(),
			'buddynext-members/create-member-type' => array( 'slug' => 'fixture', 'name' => 'Fixture' ),
			'buddynext-members/update-member-type' => array( 'slug' => 'fixture' ),
			'buddynext-members/delete-member-type' => array( 'slug' => 'fixture' ),
			'buddynext-members/set-member-type' => $member + array( 'type_slug' => 'fixture' ),
			'buddynext-members/clear-member-type' => $member,
			'buddynext-members/approve-member' => $member,
			'buddynext-members/set-community-role' => $member + array( 'role' => 'moderator' ),
			'buddynext-members/list-pending-members' => array(),
			'buddynext-members/verify-member' => $member,
			'buddynext-members/send-password-reset' => $member,
			'buddynext-members/update-member-profile' => $member + array( 'display_name' => 'X' ),
			'buddynext-members/update-member-account' => $member + array( 'handle' => 'x-y-z' ),
			'buddynext-members/export-members' => array(),
			'buddynext-members/list-invites' => array(),
			'buddynext-members/send-invites' => array( 'people' => array( array( 'email' => 'parity@example.com' ) ) ),
			'buddynext-members/resend-invite' => array( 'id' => 1 ),
			'buddynext-members/revoke-invite' => array( 'id' => 1 ),
			'buddynext/run-tool' => array( 'tool' => 'flush-cache' ),
			'buddynext/get-navigation' => array( 'scope' => 'main' ),
			'buddynext/update-navigation' => array( 'scope' => 'main' ),
			'buddynext/send-test-email' => array( 'template' => 'bn.new_follower' ),
			'buddynext-moderation/list-pending-posts' => array(),
			'buddynext-moderation/approve-post' => $post,
			'buddynext-moderation/reject-post' => $post,
			'buddynext-moderation/set-content-warning' => $post + array( 'content_warning' => true ),
			'buddynext-moderation/get-moderation-log' => array(),
			'buddynext-moderation/list-suspension-reasons' => array(),
			'buddynext-moderation/escalate-report' => array( 'id' => $f['report'] ),
			'buddynext-moderation/resolve-report' => array( 'id' => $f['report'] ),
			'buddynext-moderation/list-strikes' => $member,
			'buddynext-moderation/issue-strike' => $member,
			'buddynext-moderation/reverse-strike' => $member + array( 'strike_id' => 999999 ),
			'buddynext-moderation/warn-member' => $member + array( 'message' => 'Please stop' ),
			'buddynext-moderation/list-warnings' => $member,
			'buddynext-moderation/get-shadow-ban' => $member,
			'buddynext-moderation/shadow-ban-member' => $member,
			'buddynext-moderation/lift-shadow-ban' => $member,
			'buddynext/list-webhooks' => array(),
			'buddynext/create-webhook' => array( 'url' => 'https://example.com/hook', 'events' => array() ),
			'buddynext/update-webhook' => array( 'id' => 999999 ),
			'buddynext/delete-webhook' => array( 'id' => 999999 ),
			'buddynext/test-webhook' => array( 'id' => 999999 ),
			'buddynext/read-webhook-log' => array( 'id' => 999999 ),
			'buddynext/get-settings'                              => array(),
			'buddynext/update-settings'                           => array( 'settings' => array( 'buddynext_default_theme' => 'dark' ), 'dry_run' => true ),
			'buddynext/get-setup-state'                           => array(),
			'buddynext/run-setup'                                 => array( 'dry_run' => true ),
			'buddynext/describe'                                  => array(),
			'buddynext/get-demo-state'                            => array(),
			'buddynext/seed-demo'                                 => array( 'dry_run' => true ),
			'buddynext/remove-demo'                               => array(),
		);
	}

	/**
	 * Whether a route answer is a permission refusal (401 or 403).
	 *
	 * @param mixed $answer Execute result.
	 * @return bool
	 */
	private static function is_refusal( mixed $answer ): bool {
		return $answer instanceof WP_Error && in_array( (int) ( $answer->get_error_data()['status'] ?? 0 ), array( 401, 403 ), true );
	}

	/**
	 * Forget the memoised role map, as a new request would.
	 */
	private function forget_role_map(): void {
		( new \ReflectionProperty( PermissionService::class, 'role_map_cache' ) )->setValue( null, null );
	}

	public function tear_down(): void {
		remove_all_filters( 'buddynext_role_map' );
		$this->forget_role_map();
		parent::tear_down();
	}

	/**
	 * Nobody but an administrator may run any ability, and an administrator told
	 * "permitted" is never then refused for who they are.
	 */
	public function test_only_an_administrator_may_run_any_ability(): void {
		global $wpdb;
		$abilities = buddynext_service( 'abilities' )->registry()->abilities();
		$this->assertNotEmpty( $abilities );
		$f     = $this->fixtures();
		$admin = $f['viewers']['admin'];
		$in    = $this->inputs( $f, $admin );
		$wpdb->query( 'SAVEPOINT bn_ability_admin' );

		$failures = array();
		foreach ( $abilities as $name => $args ) {
			if ( ! isset( $in[ $name ] ) ) {
				$failures[] = "$name: add this ability to inputs() so it stays covered.";
				continue;
			}
			foreach ( $f['viewers'] as $who => $viewer ) {
				wp_set_current_user( $viewer );
				if ( ( 'admin' === $who ) !== $args['permission_callback']( $in[ $name ] ) ) {
					$failures[] = "$name / $who: wrong permission answer.";
				}
			}
			$wpdb->query( 'ROLLBACK TO SAVEPOINT bn_ability_admin' );
			wp_cache_flush();
			wp_set_current_user( $admin );
			$answer = $args['execute_callback']( $in[ $name ] );
			if ( self::is_refusal( $answer ) ) {
				$failures[] = "$name / admin: told permitted, then refused with " . $answer->get_error_code();
			}
		}
		$this->assertSame( array(), $failures, implode( "\n", $failures ) );
	}

	public function test_report_submission_refuses_at_permission_time(): void {
		$f = $this->fixtures();
		remove_all_filters( 'buddynext_role_map' );
		add_filter( 'buddynext_role_map', static fn( array $map ): array => array( 'buddynext-moderation/report' => 'moderator' ) + $map );
		$this->forget_role_map();

		wp_set_current_user( $f['viewers']['member'] );
		$route = rest_get_server()->get_routes()['/buddynext/v1/reports'];
		$post  = array_values( array_filter( $route, static fn( array $h ): bool => isset( $h['methods']['POST'] ) ) )[0];
		$gate  = $post['permission_callback']( new \WP_REST_Request( 'POST', '/buddynext/v1/reports' ) );
		$this->assertInstanceOf( WP_Error::class, $gate, 'The route itself says no, not the handler after it.' );
		$this->assertSame( 403, $gate->get_error_data()['status'] );

		$rest = $this->rest( $f['viewers']['member'], 'POST', '/buddynext/v1/reports', array( 'object_type' => 'post', 'object_id' => $f['post'], 'reason' => 'spam' ) );
		$this->assertSame( 403, $rest->get_status() );
	}

	public function test_switched_off_features_refuse_with_their_own_reason(): void {
		$f = $this->fixtures();
		update_option( 'buddynext_features', array( 'comments' => 0, 'reactions' => 0, 'bookmarks' => 0 ) );
		wp_set_current_user( $f['viewers']['member'] );
		$rest = $this->rest( $f['viewers']['member'], 'POST', '/buddynext/v1/comments', array( 'object_type' => 'post', 'object_id' => $f['post'], 'content' => 'x' ) );
		$this->assertSame( 'comments_disabled', $rest->as_error()->get_error_code() );
		$this->assertSame( 403, $rest->get_status() );
		$rest = $this->rest( $f['viewers']['member'], 'POST', '/buddynext/v1/reactions/toggle', array( 'object_type' => 'post', 'object_id' => $f['post'] ) );
		$this->assertSame( 'reactions_disabled', $rest->as_error()->get_error_code() );
		$rest = $this->rest( $f['viewers']['member'], 'POST', '/buddynext/v1/posts/' . $f['post'] . '/bookmark' );
		$this->assertSame( 'bookmarks_disabled', $rest->as_error()->get_error_code() );

		// An administrator's assistant is told the feature is off, not only "not allowed".
		$answer = $this->run_ability( $f['viewers']['admin'], 'buddynext-feed/add-comment', $this->inputs( $f )['buddynext-feed/add-comment'] );
		$this->assertSame( 'comments_disabled', $answer->get_error_code() );
	}
}
