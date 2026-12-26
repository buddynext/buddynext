<?php
/**
 * Enforce per-space posting rules at the point a post is saved.
 *
 * The space settings panel persists "Who can post" (who_can_post) as a
 * bn_space_{id}_* option, but nothing applied it on the server when a post was
 * created — the composer gate alone was bypassable via the REST API. This
 * listener hooks the buddynext_post_before_save filter so the rule holds for
 * every create path:
 *   - who_can_post: a 403 when the author's space role is below the threshold.
 *
 * There is deliberately no pre-publish approval gate: like every mainstream
 * social platform, members post freely and moderation is reactive (report →
 * review → remove), never editorial sign-off that holds posts in a queue.
 *
 * @package BuddyNext\Spaces
 */

declare( strict_types=1 );

namespace BuddyNext\Spaces;

use BuddyNext\Feed\IntegrationActivity;
use WP_Error;

/**
 * Server-side guard for space post creation.
 */
class SpacePostGuard {

	/**
	 * Hook the post-create filter.
	 *
	 * @return void
	 */
	public function register(): void {
		add_filter( 'buddynext_post_before_save', array( $this, 'enforce' ), 10, 3 );
	}

	/**
	 * Apply who_can_post access control to a space post on create.
	 *
	 * @param mixed    $data    Post data array, or a WP_Error from an earlier listener.
	 * @param int      $user_id Author user ID.
	 * @param int|null $post_id Null on create; set on edit.
	 * @return mixed Modified data array, or a WP_Error to block the save.
	 */
	public function enforce( $data, $user_id, $post_id ) {
		if ( is_wp_error( $data ) || ! is_array( $data ) ) {
			return $data;
		}

		$space_id = isset( $data['space_id'] ) ? (int) $data['space_id'] : 0;
		if ( $space_id <= 0 ) {
			return $data; // Not a space post.
		}

		// Only gate creation; edits keep their existing status.
		if ( null !== $post_id ) {
			return $data;
		}

		// A bridge mirroring partner content into the feed is not a member composing
		// into this space. The Jetonomy discussion was created in the PARTNER's forum,
		// which ran its own permission check, and its author is very often not a member
		// of the linked BuddyNext space at all — so who_can_post, which exists to govern
		// composition INTO a space, does not apply and would reject the mirror outright.
		// (It did: once the activity started carrying a space_id, every discussion
		// activity began failing here with a 403 and the feed silently lost them.)
		//
		// Read from the system flag, never from $data — a request-supplied key could be
		// smuggled through a create path and would turn this into a who_can_post bypass.
		if ( IntegrationActivity::is_system_publish() ) {
			return $data;
		}

		// "Who can post" threshold (members | mods | owner). Shared with the
		// space-home feed panel so the composer the template renders and the
		// server gate below evaluate the exact same rule.
		if ( ! self::can_post( $space_id, (int) $user_id ) ) {
			return new WP_Error(
				'forbidden',
				self::refusal_reason( $space_id, (int) $user_id ) ?? __( 'You do not have permission to post in this space.', 'buddynext' ),
				array( 'status' => 403 )
			);
		}

		// No pre-publish approval gate: members post freely (FB / LinkedIn
		// model) and moderation is reactive — problematic posts are reported and
		// removed via the moderation queue, never held for editorial sign-off.
		return $data;
	}

	/**
	 * Whether a user satisfies the space's "Who can post" threshold.
	 *
	 * Single source of truth for the posting gate: the space-home feed panel
	 * uses it to decide whether to render the composer, and enforce() uses it
	 * to block server-side. A site admin always passes; otherwise the user's
	 * active space role must meet the configured threshold (members | mods |
	 * owner). Archived-space read-only state is enforced by the caller, not here.
	 *
	 * @param int $space_id Space ID.
	 * @param int $user_id  User ID.
	 * @return bool
	 */
	public static function can_post( int $space_id, int $user_id ): bool {
		$space_id = (int) $space_id;
		$user_id  = (int) $user_id;

		if ( $space_id <= 0 || $user_id <= 0 ) {
			return false;
		}

		if ( user_can( $user_id, 'manage_options' ) ) {
			return true;
		}

		$members = new SpaceMemberService();
		$role    = ( 'active' === $members->get_status( $space_id, $user_id ) )
			? (string) $members->get_role( $space_id, $user_id )
			: '';

		// Non-members never satisfy the gate.
		if ( '' === $role ) {
			return false;
		}

		// A member who may no longer read the Space (their plan ended) may not post into it either.
		if ( 'member' === $role && ! SpaceVisibility::can_view_content( buddynext_service( 'spaces' )->get( $space_id ), $user_id ) ) {
			return false;
		}

		$who = (string) buddynext_get_space_field( $space_id, 'who_can_post' );
		$can = SpaceRoles::meets( $role, $who, 1 );

		/**
		 * Filter whether a user may post in a space, after the per-space
		 * who_can_post gate. Lets add-ons apply conditional rules (e.g. require an
		 * active membership tier to post).
		 *
		 * @param bool   $can      Whether posting is allowed.
		 * @param int    $space_id Space ID.
		 * @param int    $user_id  User attempting to post.
		 * @param string $role     The user's role in the space (owner|moderator|member).
		 */
		return (bool) apply_filters( 'buddynext_space_can_post', $can, $space_id, $user_id, $role );
	}

	/**
	 * Whether a member may put something INTO a space: a post, a photo, an album,
	 * a file. One rule for all of them, so a Space set to "only owners post" is not
	 * quietly open to members through the media drive, and an archived Space is
	 * read-only for everyone, owner included. A suspended member contributes
	 * nothing (site admins exempt, as in PermissionService::can()), so the drive,
	 * galleries and article association close with the post route.
	 *
	 * @param int $space_id Space ID.
	 * @param int $user_id  User ID.
	 * @return bool
	 */
	public static function can_contribute( int $space_id, int $user_id ): bool {
		if ( $user_id > 0 && ! SpaceVisibility::is_site_admin( $user_id ) && buddynext_service( 'moderation' )->is_suspended( $user_id ) ) {
			return false;
		}
		return self::can_contribute_ignoring_suspension( $space_id, $user_id );
	}

	/**
	 * The contribution rule without the suspension gate: archived, membership, ban
	 * (a banned member has no active row) and who_can_post. Only for re-checking
	 * something already in the space, which a suspension alone must not move.
	 *
	 * @param int $space_id Space ID.
	 * @param int $user_id  User ID.
	 * @return bool
	 */
	public static function can_contribute_ignoring_suspension( int $space_id, int $user_id ): bool {
		if ( $space_id <= 0 || $user_id <= 0 ) {
			return false;
		}
		if ( buddynext_service( 'spaces' )->is_archived( $space_id ) ) {
			return false;
		}
		return self::can_post( $space_id, $user_id );
	}

	/**
	 * Whether POST /posts with this space_id would let the member post: the
	 * route's role-map gate (buddynext-spaces/post: role map and space ban) plus
	 * can_contribute() (archived, suspension, who_can_post). Space
	 * REST responses expose it as `can_post`, so the app shows its composer only
	 * where the server accepts the post.
	 *
	 * @param int $space_id Space ID.
	 * @param int $user_id  User ID.
	 * @return bool
	 */
	public static function can_create_post( int $space_id, int $user_id ): bool {
		return $user_id > 0
			&& buddynext_can( $user_id, 'buddynext-spaces/post', array( 'space_id' => $space_id ) )
			&& self::can_contribute( $space_id, $user_id );
	}

	/**
	 * Why can_create_post() is false, in the wording the web composer and the space
	 * feed panel show for that refusal. Null when the member may post. Space REST
	 * responses expose it as `can_post_reason`, so the app shows the same sentence.
	 *
	 * @param int $space_id Space ID.
	 * @param int $user_id  User ID.
	 * @return string|null
	 */
	public static function refusal_reason( int $space_id, int $user_id ): ?string {
		if ( self::can_create_post( $space_id, $user_id ) ) {
			return null;
		}
		$members = new SpaceMemberService();
		$status  = $user_id > 0 ? (string) $members->get_status( $space_id, $user_id ) : '';

		if ( buddynext_service( 'spaces' )->is_archived( $space_id ) ) {
			return __( 'This space is archived. You can still read past activity, but new posts, comments, and joins are disabled.', 'buddynext' );
		}
		if ( 'banned' === $status ) {
			return __( 'You were removed from this space by a moderator, so you can read it but not post or join.', 'buddynext' );
		}
		if ( $user_id > 0 && ! SpaceVisibility::is_site_admin( $user_id ) && buddynext_service( 'moderation' )->is_suspended( $user_id ) ) {
			return __( 'Your account is suspended, so you cannot post right now.', 'buddynext' );
		}
		if ( 'active' !== $status ) {
			return __( 'Join the space to post and reply.', 'buddynext' );
		}
		/** This filter is documented in templates/partials/space-content-gate.php */
		$plan = (string) apply_filters( 'buddynext_space_gate_plan_name', '', (array) buddynext_service( 'spaces' )->get( $space_id ), $user_id );
		if ( '' !== $plan ) {
			/* translators: %s: membership plan name. */
			return sprintf( __( 'You are a member of this space. Reading and posting here is included with %s.', 'buddynext' ), $plan );
		}
		// Name who may post from the space's own Who can post setting; any other
		// reason (an add-on's buddynext_space_can_post rule) gets no false names.
		$who = (string) buddynext_get_space_field( $space_id, 'who_can_post' );
		if ( 'owner' === $who ) {
			return __( 'Only the space owner can post here. You can still react and reply.', 'buddynext' );
		}
		if ( 'mods' === $who ) {
			return __( 'Only the space owner and moderators can post here. You can still react and reply.', 'buddynext' );
		}
		return __( 'You cannot post here right now. You can still react and reply.', 'buddynext' );
	}
}
