<?php
/**
 * An ability's permission answer is the answer its action gives.
 *
 * Every registered ability is backed by a REST route; the Registry asks that
 * route's permission_callback ("may this member run it?") and, on run, dispatches
 * the route. A route whose permission_callback passes and whose handler or
 * service then refuses tells an app "permitted" and answers 403. This test walks
 * EVERY ability in the registry, for six kinds of viewer, on fresh real fixtures,
 * and fails on any disagreement in either direction:
 *
 *  - permitted, but the action answers 401/403 (a promise the action breaks), or
 *  - not permitted, but the action succeeds (a refusal the action would not give).
 *
 * A not-permitted ability whose action answers 404 is a visibility refusal (a
 * hidden or blocked item), which is parity-tested elsewhere and stays as it is.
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
	 * Run the given abilities for every viewer on fresh fixtures and return the
	 * disagreements between "permitted" and what the action answers.
	 *
	 * @param string[]      $only      Ability names to check (empty = every registered ability).
	 * @param callable|null $configure Called after the fixtures exist, to set the owner's configuration.
	 * @return string[] "ability / viewer: what happened", one per disagreement.
	 */
	private function disagreements( array $only = array(), ?callable $configure = null ): array {
		$abilities = buddynext_service( 'abilities' )->registry()->abilities();
		$this->assertNotEmpty( $abilities );
		$failures = array();
		global $wpdb;

		// Fixtures once, on the default configuration. Each pair rolls back to this savepoint
		// (the test already runs in a transaction), so every action meets the same fresh data
		// without rebuilding it through REST hundreds of times.
		remove_all_filters( 'buddynext_role_map' );
		delete_option( 'buddynext_features' );
		$this->forget_role_map();
		$f = $this->fixtures();
		$wpdb->query( 'SAVEPOINT bn_ability_parity' );

		foreach ( array_keys( $abilities ) as $name ) {
			if ( $only && ! in_array( $name, $only, true ) ) {
				continue;
			}
			foreach ( array( 'guest', 'member', 'suspended', 'Space moderator', 'site moderator', 'admin' ) as $who ) {
				$wpdb->query( 'ROLLBACK TO SAVEPOINT bn_ability_parity' );
				wp_cache_flush();
				remove_all_filters( 'buddynext_role_map' );
				$this->forget_role_map();
				if ( $configure ) {
					$configure();
				}
				$viewer = $f['viewers'][ $who ];
				$inputs = $this->inputs( $f, $viewer );
				if ( ! isset( $inputs[ $name ] ) ) {
					$failures[] = "$name / (no fixture): add this ability to inputs() so it stays covered.";
					continue 2;
				}

				wp_set_current_user( $viewer );
				$permitted = $abilities[ $name ]['permission_callback']( $inputs[ $name ] );
				wp_set_current_user( $viewer );
				$answer = $abilities[ $name ]['execute_callback']( $inputs[ $name ] );
				$status = $answer instanceof WP_Error ? (int) ( $answer->get_error_data()['status'] ?? 0 ) : 200;

				if ( $permitted && self::is_refusal( $answer ) ) {
					$failures[] = "$name / $who: told permitted, then answered $status " . $answer->get_error_code();
				} elseif ( ! $permitted && ! $answer instanceof WP_Error ) {
					$failures[] = "$name / $who: told not permitted, but the action succeeded";
				} elseif ( ! $permitted && ! self::is_refusal( $answer ) && 404 !== $status ) {
					$failures[] = "$name / $who: told not permitted, but the action answered $status " . $answer->get_error_code();
				}
			}
		}
		return $failures;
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

	public function test_every_ability_permission_matches_its_action_for_every_viewer(): void {
		$failures = $this->disagreements();
		$this->assertSame( array(), $failures, count( $failures ) . " ability/viewer pairs disagree:\n" . implode( "\n", $failures ) );
	}

	public function test_owner_raised_capabilities_refuse_at_permission_time(): void {
		$raised = array(
			'buddynext-feed/create-post'       => 'moderator',
			'buddynext-feed/schedule-post'     => 'moderator',
			'buddynext-comments/create'        => 'moderator',
			'buddynext-connections/follow'     => 'moderator',
			'buddynext-connections/connect'    => 'moderator',
			'buddynext-spaces/join'            => 'moderator',
			'buddynext-spaces/post'            => 'moderator',
			'buddynext-feed/interact'          => 'moderator',
			'buddynext-feed/edit-any-post'     => 'member',
			'buddynext-feed/delete-any-post'   => 'member',
		);
		$failures = $this->disagreements(
			array(),
			function () use ( $raised ): void {
				remove_all_filters( 'buddynext_role_map' );
				add_filter( 'buddynext_role_map', static fn( array $map ): array => $raised + $map );
				$this->forget_role_map();
			}
		);
		$this->assertSame( array(), $failures, count( $failures ) . " ability/viewer pairs disagree with the owner's roles:\n" . implode( "\n", $failures ) );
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

	public function test_switched_off_features_refuse_at_permission_time(): void {
		$failures = $this->disagreements(
			array(),
			static function (): void {
				update_option( 'buddynext_features', array( 'comments' => 0, 'reactions' => 0, 'bookmarks' => 0 ) );
			}
		);
		$this->assertSame( array(), $failures, count( $failures ) . " ability/viewer pairs disagree with the switched-off features:\n" . implode( "\n", $failures ) );

		// The refusal is the feature's own code, not a generic rest_forbidden.
		delete_option( 'buddynext_features' );
		$f = $this->fixtures();
		update_option( 'buddynext_features', array( 'comments' => 0, 'reactions' => 0, 'bookmarks' => 0 ) );
		wp_set_current_user( $f['viewers']['member'] );
		$abilities = buddynext_service( 'abilities' )->registry()->abilities();
		$this->assertFalse( $abilities['buddynext-feed/add-comment']['permission_callback']( $this->inputs( $f )['buddynext-feed/add-comment'] ) );
		$rest = $this->rest( $f['viewers']['member'], 'POST', '/buddynext/v1/comments', array( 'object_type' => 'post', 'object_id' => $f['post'], 'content' => 'x' ) );
		$this->assertSame( 'comments_disabled', $rest->as_error()->get_error_code() );
		$this->assertSame( 403, $rest->get_status() );
		$rest = $this->rest( $f['viewers']['member'], 'POST', '/buddynext/v1/reactions/toggle', array( 'object_type' => 'post', 'object_id' => $f['post'] ) );
		$this->assertSame( 'reactions_disabled', $rest->as_error()->get_error_code() );
		$rest = $this->rest( $f['viewers']['member'], 'POST', '/buddynext/v1/posts/' . $f['post'] . '/bookmark' );
		$this->assertSame( 'bookmarks_disabled', $rest->as_error()->get_error_code() );
	}
}
