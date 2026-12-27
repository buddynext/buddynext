<?php // phpcs:disable WordPress.Files.FileName.NotHyphenatedLowercase,WordPress.Files.FileName.InvalidClassFileName -- PSR-4 naming.
/**
 * Notification listener.
 *
 * Responds to social events by creating in-app notifications.
 * Each handler delegates to NotificationService::create() so that
 * cross-plugin events (follows, space joins, reactions, etc.) produce
 * the correct in-app notification rows without coupling back to callers.
 *
 * @package BuddyNext\Notifications
 */

declare( strict_types=1 );

namespace BuddyNext\Notifications;

use BuddyNext\Contracts\ListenerInterface;

/**
 * Registers social-event action hooks and routes them to NotificationService.
 */
class NotificationListener implements ListenerInterface {

	/**
	 * Members processed per background fan-out batch for a new space post.
	 * Bounds each scheduled action so a space with tens of thousands of
	 * members never loads/loops the whole roster in one request.
	 */
	private const SPACE_FANOUT_BATCH = 200;

	/**
	 * Members processed per background fan-out batch, filterable so a site owner can
	 * tune it to their hosting - a beefier host can raise it; a constrained one can
	 * lower it. Clamped to at least 1 so a bad filter can never stall the keyset loop.
	 *
	 * Note: this is the per-batch MEMBER count, not the IN()-clause chunk used when
	 * bumping existing rows (that is a separate SQL placeholder bound) - the two are
	 * intentionally independent.
	 *
	 * @return int
	 */
	private function fanout_batch_size(): int {
		/**
		 * Filter the per-batch member count for space-post notification fan-out.
		 *
		 * @param int $size Default batch size (SPACE_FANOUT_BATCH).
		 */
		return max( 1, (int) apply_filters( 'buddynext_notification_fanout_batch', self::SPACE_FANOUT_BATCH ) );
	}

	/**
	 * A block or mute between two members: forget both members' cached notification counts.
	 *
	 * @param int $actor_id  Member who blocked or muted.
	 * @param int $target_id Member blocked or muted.
	 * @return void
	 */
	public function on_visibility_changed( $actor_id, $target_id ): void {
		buddynext_service( 'notifications' )->forget_counts_for( array( (int) $actor_id, (int) $target_id ) );
	}

	/**
	 * Register all notification event hook listeners.
	 *
	 * Called once during Plugin::register_listeners() at plugins_loaded:15,
	 * before buddynext_loaded fires.
	 */
	public function register(): void {
		// A block or mute changes which partner rows the bell hides, so the cached counts go with it.
		foreach ( array( 'buddynext_block', 'buddynext_unblock', 'buddynext_mute', 'buddynext_unmute' ) as $bn_hook ) {
			add_action( $bn_hook, array( $this, 'on_visibility_changed' ), 10, 2 );
		}
		add_action( 'buddynext_user_followed', array( $this, 'on_user_followed' ), 10, 2 );
		add_action( 'buddynext_scheduled_publish_failed', array( $this, 'on_scheduled_publish_failed' ), 10, 1 );
		add_action( 'buddynext_follow_requested', array( $this, 'on_follow_requested' ), 10, 2 );
		add_action( 'buddynext_space_member_joined', array( $this, 'on_space_member_joined' ), 10, 3 );

		// Social Graph.
		add_action( 'buddynext_connection_requested', array( $this, 'on_connection_requested' ), 10, 3 );
		add_action( 'buddynext_connection_accepted', array( $this, 'on_connection_accepted' ), 10, 3 );

		// Activity Feed.
		add_action( 'buddynext_reaction_added', array( $this, 'on_reaction_added' ), 10, 4 );
		add_action( 'buddynext_comment_created', array( $this, 'on_comment_created' ), 10, 4 );
		add_action( 'buddynext_post_shared', array( $this, 'on_post_shared' ), 10, 3 );
		add_action( 'buddynext_user_mentioned', array( $this, 'on_user_mentioned' ), 10, 3 );

		// Comment deletion — CommentService::delete() fires this hook but does not
		// itself remove the bell rows that pointed at the comment (a reaction on it),
		// so they would orphan: a dead row hidden by the read filter yet still counted
		// by the badge/pager. Drop them and bust the recipients' counts here (card
		// 10264293036). The POST path does not need a listener — PostService's
		// cascade_post_children() already deletes both the post- and comment-keyed
		// notification rows AND busts their recipients' counts; a space does the
		// equivalent inline in SpaceService::delete().
		add_action( 'buddynext_comment_deleted', array( $this, 'on_comment_deleted' ), 10, 1 );

		// Spaces.
		add_action( 'buddynext_space_join_requested', array( $this, 'on_space_join_requested' ), 10, 2 );
		add_action( 'buddynext_space_join_approved', array( $this, 'on_space_join_approved' ), 10, 3 );
		add_action( 'buddynext_space_join_declined', array( $this, 'on_space_join_declined' ), 10, 3 );
		add_action( 'buddynext_space_member_invited', array( $this, 'on_space_member_invited' ), 10, 3 );
		add_action( 'buddynext_space_ownership_transferred', array( $this, 'on_space_ownership_transferred' ), 10, 4 );
		add_action( 'buddynext_space_subspaces_rehomed', array( $this, 'on_subspaces_rehomed' ), 10, 3 );

		// Space posts.
		add_action( 'buddynext_post_created', array( $this, 'on_post_created_in_space' ), 10, 3 );

		// Announcements — fan a bell notification out to the audience on publish.
		add_action( 'buddynext_announcement_published', array( $this, 'on_announcement_published' ), 10, 3 );
		add_action( 'buddynext_async_announcement_fanout', array( $this, 'async_announcement_fanout' ), 10, 1 );

		// Async worker — runs inline when Action Scheduler is absent.
		add_action( 'buddynext_async_space_post_fanout', array( $this, 'async_space_post_fanout' ), 10, 1 );

		// Deliver stage — batched, self-paginating email send. Decoupled from the
		// record stage (the fan-out only creates in-app rows); email is not
		// real-time, so it runs here off the fan-out task. Type-generic: the
		// announcement fan-out reuses this same stage (passing bn.announcement).
		add_action( 'buddynext_async_space_post_emails', array( $this, 'async_space_post_emails' ), 10, 7 );
	}

	/**
	 * Tell the author their scheduled post gave up after repeated publish failures (now a draft).
	 *
	 * @param int $post_id Post returned to draft.
	 */
	public function on_scheduled_publish_failed( int $post_id ): void {
		$post = buddynext_service( 'post_service' )->get( $post_id );
		if ( empty( $post['user_id'] ) ) {
			return;
		}
		buddynext_service( 'notifications' )->create(
			array(
				'recipient_id' => (int) $post['user_id'],
				'type'         => 'bn.scheduled_post_returned',
				'object_type'  => 'post',
				'object_id'    => $post_id,
				'data'         => array( 'reason' => 'failed' ),
			)
		);
	}

	/**
	 * Notify the followed user when someone follows them.
	 *
	 * @param int $follower_id  User who initiated the follow.
	 * @param int $following_id User who was followed (notification recipient).
	 */
	public function on_user_followed( int $follower_id, int $following_id ): void {
		if ( ! function_exists( 'buddynext_service' ) ) {
			return;
		}

		$svc = buddynext_service( 'notifications' );

		$svc->create(
			array(
				'recipient_id' => $following_id,
				'sender_id'    => $follower_id,
				'type'         => 'bn.new_follower',
				'object_type'  => 'user',
				'object_id'    => $follower_id,
				'group_key'    => 'follower_' . $following_id,
			)
		);
	}

	/**
	 * Notify the owner of a private account when a follow request lands.
	 *
	 * @param int $follower_id  Requester.
	 * @param int $following_id Private-account owner (recipient).
	 */
	public function on_follow_requested( int $follower_id, int $following_id ): void {
		if ( ! function_exists( 'buddynext_service' ) ) {
			return;
		}

		buddynext_service( 'notifications' )->create(
			array(
				'recipient_id' => $following_id,
				'sender_id'    => $follower_id,
				'type'         => 'bn.follow_requested',
				'object_type'  => 'user',
				'object_id'    => $follower_id,
				'group_key'    => 'follow_request_' . $following_id,
			)
		);
	}

	/**
	 * Notify the space owner when a new member joins their space.
	 *
	 * No notification is sent if the joining user is the space owner
	 * (e.g. the owner re-joining after removal).
	 *
	 * @param int    $space_id Space that was joined.
	 * @param int    $user_id  User who joined the space.
	 * @param string $_role    Member role assigned (unused — required by hook contract).
	 */
	public function on_space_member_joined( int $space_id, int $user_id, string $_role ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- $_role required by hook contract.
		global $wpdb;

		// A join a linked object caused (a whole class enrolling) is not news to the owner.
		if ( \BuddyNext\Spaces\SpaceLinkService::is_system_join() ) {
			return;
		}
		// Adding existing members in bulk sends the owner one summary instead.
		if ( \BuddyNext\Spaces\AutoJoinBackfill::is_running() ) {
			return;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$owner_id = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT owner_id FROM {$wpdb->prefix}bn_spaces WHERE id = %d LIMIT 1",
				$space_id
			)
		);

		if ( 0 === $owner_id || $owner_id === $user_id ) {
			return;
		}

		if ( ! function_exists( 'buddynext_service' ) ) {
			return;
		}

		$svc = buddynext_service( 'notifications' );

		$svc->create(
			array(
				'recipient_id' => $owner_id,
				'sender_id'    => $user_id,
				'type'         => 'bn.space_join',
				'object_type'  => 'space',
				'object_id'    => $space_id,
				'group_key'    => 'space_join_' . $space_id,
			)
		);
	}

	/**
	 * Notify the addressee when someone requests a connection.
	 *
	 * @param int $connection_id Connection row ID (unused — provided for hook contract completeness).
	 * @param int $requester_id  User who sent the connection request.
	 * @param int $addressee_id  User who received the request (notification recipient).
	 */
	public function on_connection_requested( int $connection_id, int $requester_id, int $addressee_id ): void {
		if ( $requester_id === $addressee_id ) {
			return;
		}

		if ( ! function_exists( 'buddynext_service' ) ) {
			return;
		}

		buddynext_service( 'notifications' )->create(
			array(
				'recipient_id' => $addressee_id,
				'sender_id'    => $requester_id,
				'type'         => 'bn.connection_requested',
				'object_type'  => 'connection',
				'object_id'    => $requester_id,
				'group_key'    => 'conn_req_' . $addressee_id . '_' . $requester_id,
			)
		);
	}

	/**
	 * Notify the original requester when their connection request is accepted.
	 *
	 * @param int $connection_id Connection row ID (unused — provided for hook contract completeness).
	 * @param int $requester_id  User who originally sent the request (notification recipient).
	 * @param int $addressee_id  User who accepted the request.
	 */
	public function on_connection_accepted( int $connection_id, int $requester_id, int $addressee_id ): void {
		if ( $requester_id === $addressee_id ) {
			return;
		}

		if ( ! function_exists( 'buddynext_service' ) ) {
			return;
		}

		buddynext_service( 'notifications' )->create(
			array(
				'recipient_id' => $requester_id,
				'sender_id'    => $addressee_id,
				'type'         => 'bn.connection_accepted',
				'object_type'  => 'connection',
				'object_id'    => $addressee_id,
				'group_key'    => 'conn_accepted_' . $requester_id . '_' . $addressee_id,
			)
		);
	}

	/**
	 * Notify the owner of the reacted content (post OR comment).
	 *
	 * Resolves the content owner and notification type from $object_type, then
	 * runs the shared self/blocked guards and fires the notification. Comment
	 * reactions carry the parent post id in `data` so the deep-link can resolve
	 * to the post permalink (a comment id is not a post id).
	 *
	 * @param string $object_type Object type: 'post' or 'comment'.
	 * @param int    $object_id   Reacted object ID.
	 * @param int    $user_id     User who reacted.
	 * @param string $emoji       Emoji slug used for the reaction.
	 */
	public function on_reaction_added( string $object_type, int $object_id, int $user_id, string $emoji ): void {
		global $wpdb;

		if ( 'post' === $object_type ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$owner_id  = (int) $wpdb->get_var(
				$wpdb->prepare( "SELECT user_id FROM {$wpdb->prefix}bn_posts WHERE id = %d LIMIT 1", $object_id )
			);
			$type      = 'bn.post_reacted';
			$group_key = 'post_reactions_' . $object_id;
			$data      = array( 'emoji' => $emoji );
		} elseif ( 'comment' === $object_type ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$comment = $wpdb->get_row(
				$wpdb->prepare( "SELECT user_id, object_type, object_id FROM {$wpdb->prefix}bn_comments WHERE id = %d LIMIT 1", $object_id ),
				ARRAY_A
			);
			if ( null === $comment ) {
				return;
			}
			$owner_id  = (int) $comment['user_id'];
			$post_id   = ( 'post' === (string) $comment['object_type'] ) ? (int) $comment['object_id'] : 0;
			$type      = 'bn.comment_reacted';
			$group_key = 'comment_reactions_' . $object_id;
			$data      = array(
				'emoji'      => $emoji,
				'post_id'    => $post_id,
				'comment_id' => $object_id,
			);
		} else {
			return;
		}

		if ( 0 === $owner_id || $owner_id === $user_id ) {
			return;
		}

		if ( ! function_exists( 'buddynext_service' ) ) {
			return;
		}

		// One notification per person per post (or comment), for good. Removing a
		// reaction withdraws nothing (what's done is done), so reacting again or
		// switching emoji must not notify again either: toggling Like would otherwise
		// ping the author on every round.
		if ( self::reaction_already_notified( $owner_id, $group_key, $user_id ) ) {
			return;
		}

		buddynext_service( 'notifications' )->create(
			array(
				'recipient_id' => $owner_id,
				'sender_id'    => $user_id,
				'type'         => $type,
				'object_type'  => $object_type,
				'object_id'    => $object_id,
				'group_key'    => $group_key,
				'data'         => $data,
			)
		);
	}

	/**
	 * Whether this person already appears in the owner's reaction notifications for
	 * this object (any of its rows, read or not).
	 *
	 * A row records its newest sender and its people (GroupedItems items).
	 * ponytail: items are capped at 50 per row, so on a post past 50 reactors in one
	 * row an early reactor who toggles can notify once more; acceptable, and bounded.
	 *
	 * @param int    $owner_id  Recipient.
	 * @param string $group_key The object's reaction group key.
	 * @param int    $user_id   Reactor.
	 * @return bool
	 */
	public static function reaction_already_notified( int $owner_id, string $group_key, int $user_id ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT sender_id, data FROM {$wpdb->prefix}bn_notifications
				 WHERE recipient_id = %d AND group_key = %s
				 ORDER BY id DESC LIMIT 50",
				$owner_id,
				$group_key
			),
			ARRAY_A
		);

		foreach ( (array) $rows as $row ) {
			if ( (int) $row['sender_id'] === $user_id ) {
				return true;
			}
			$data  = json_decode( (string) $row['data'], true );
			$items = is_array( $data['items'] ?? null ) ? $data['items'] : array();
			if ( in_array( $user_id, array_map( 'intval', array_column( $items, 'a' ) ), true ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Notify the post owner when someone comments on their content.
	 *
	 * Only handles 'post' object types; comments on other surfaces (e.g. media)
	 * route through their own listeners.
	 *
	 * @param int    $comment_id  ID of the new comment.
	 * @param string $object_type Object type the comment is attached to.
	 * @param int    $object_id   Object that was commented on.
	 * @param int    $user_id     User who commented.
	 */
	public function on_comment_created( int $comment_id, string $object_type, int $object_id, int $user_id ): void {
		if ( 'post' !== $object_type ) {
			return;
		}

		$post_id = $object_id;

		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$owner_id = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT user_id FROM {$wpdb->prefix}bn_posts WHERE id = %d LIMIT 1",
				$post_id
			)
		);

		if ( ! function_exists( 'buddynext_service' ) ) {
			return;
		}

		// A reply tells the parent comment's author; when that is also the post
		// owner they get the reply notice alone, never two for one comment.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$parent_author = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT p.user_id FROM {$wpdb->prefix}bn_comments c JOIN {$wpdb->prefix}bn_comments p ON p.id = c.parent_id WHERE c.id = %d",
				$comment_id
			)
		);

		$notifications = buddynext_service( 'notifications' );
		$told          = array();

		if ( $parent_author > 0 && $parent_author !== $user_id ) {
			$notifications->create(
				array(
					'recipient_id' => $parent_author,
					'sender_id'    => $user_id,
					'type'         => 'bn.comment_reply',
					'object_type'  => 'post',
					'object_id'    => $post_id,
					'group_key'    => 'comment_replies_' . $comment_id,
					'data'         => array( 'comment_id' => $comment_id ),
				)
			);
			$told[ $parent_author ] = true;
		}

		if ( 0 === $owner_id || $owner_id === $user_id || isset( $told[ $owner_id ] ) ) {
			return;
		}

		$notifications->create(
			array(
				'recipient_id' => $owner_id,
				'sender_id'    => $user_id,
				'type'         => 'bn.post_commented',
				'object_type'  => 'post',
				'object_id'    => $post_id,
				'group_key'    => 'post_comments_' . $post_id,
				'data'         => array( 'comment_id' => $comment_id ),
			)
		);
	}

	/**
	 * Notify the post owner when someone shares their post.
	 *
	 * Hook signature matches the canonical
	 * `buddynext_post_shared($share_id, $original_post_id, $user_id)` contract
	 * documented in `docs/specs/HOOKS.md` and fired by Feed\ShareService.
	 *
	 * @param int $share_id         Row ID in bn_shares (unused — kept to honour the contract).
	 * @param int $original_post_id Post that was shared.
	 * @param int $user_id          User who shared the post.
	 */
	public function on_post_shared( int $share_id, int $original_post_id, int $user_id ): void {
		unset( $share_id ); // Reserved for future use; the notification only needs post_id + user_id.
		$post_id = $original_post_id;
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$owner_id = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT user_id FROM {$wpdb->prefix}bn_posts WHERE id = %d LIMIT 1",
				$post_id
			)
		);

		if ( 0 === $owner_id || $owner_id === $user_id ) {
			return;
		}

		if ( ! function_exists( 'buddynext_service' ) ) {
			return;
		}

		buddynext_service( 'notifications' )->create(
			array(
				'recipient_id' => $owner_id,
				'sender_id'    => $user_id,
				'type'         => 'bn.post_shared',
				'object_type'  => 'post',
				'object_id'    => $post_id,
				'group_key'    => 'post_shares_' . $post_id,
			)
		);
	}

	/**
	 * Notify a user when they are mentioned in a post or comment.
	 *
	 * @param int $mentioned_user_id User who was mentioned (notification recipient).
	 * @param int $mentioner_id      User who wrote the mention.
	 * @param int $context_id        ID of the post or comment containing the mention.
	 */
	public function on_user_mentioned( int $mentioned_user_id, int $mentioner_id, int $context_id ): void {
		if ( $mentioned_user_id === $mentioner_id ) {
			return;
		}

		if ( ! function_exists( 'buddynext_service' ) ) {
			return;
		}

		// Tagging someone does not let them into a post they may not see: a bell row
		// that opens a 404 is a dead end, and its text would still hint at the post.
		$posts = buddynext_service( 'post_service' );
		if ( $posts instanceof \BuddyNext\Feed\PostService && null !== $posts->visibility_error( $context_id, $mentioned_user_id ) ) {
			return;
		}

		buddynext_service( 'notifications' )->create(
			array(
				'recipient_id' => $mentioned_user_id,
				'sender_id'    => $mentioner_id,
				'type'         => 'bn.mention',
				'object_type'  => 'post',
				'object_id'    => $context_id,
				'group_key'    => 'mention_' . $mentioned_user_id . '_' . $context_id,
			)
		);
	}

	/**
	 * A comment was deleted: remove the bell rows that pointed at it (a reaction on a
	 * comment stores object_type='comment', object_id=comment_id).
	 *
	 * @param int $comment_id Deleted comment id.
	 * @return void
	 */
	public function on_comment_deleted( int $comment_id ): void {
		if ( ! function_exists( 'buddynext_service' ) ) {
			return;
		}
		buddynext_service( 'notifications' )->delete_for_object( 'comment', $comment_id );
	}

	/**
	 * Notify the space owner when a user requests to join a private space.
	 *
	 * @param int $space_id Space that received the join request.
	 * @param int $user_id  User requesting to join.
	 */
	public function on_space_join_requested( int $space_id, int $user_id ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$owner_id = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT owner_id FROM {$wpdb->prefix}bn_spaces WHERE id = %d LIMIT 1",
				$space_id
			)
		);

		if ( 0 === $owner_id || $owner_id === $user_id ) {
			return;
		}

		if ( ! function_exists( 'buddynext_service' ) ) {
			return;
		}

		buddynext_service( 'notifications' )->create(
			array(
				'recipient_id' => $owner_id,
				'sender_id'    => $user_id,
				'type'         => 'bn.space_join_requested',
				'object_type'  => 'space',
				'object_id'    => $space_id,
				'group_key'    => 'space_join_req_' . $space_id,
			)
		);
	}

	/**
	 * Notify the user when their space join request is approved.
	 *
	 * @param int $space_id    Space they have been approved to join.
	 * @param int $user_id     User whose request was approved (notification recipient).
	 * @param int $_by_user_id User who approved the request (unused — required by hook contract).
	 */
	public function on_space_join_approved( int $space_id, int $user_id, int $_by_user_id ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- $_by_user_id required by hook contract.
		if ( ! function_exists( 'buddynext_service' ) ) {
			return;
		}

		buddynext_service( 'notifications' )->create(
			array(
				'recipient_id' => $user_id,
				'sender_id'    => null,
				'type'         => 'bn.space_request_approved',
				'object_type'  => 'space',
				'object_id'    => $space_id,
				'group_key'    => 'space_approved_' . $space_id . '_' . $user_id,
			)
		);
	}

	/**
	 * Notify the new owner that a space is now theirs.
	 *
	 * Fires for BOTH a deliberate transfer and an automatic succession (when the
	 * previous owner was deleted), so the recipient is never surprised to find
	 * they are running a space — one they cannot hand back by leaving.
	 *
	 * @param int      $space_id           Space whose ownership moved.
	 * @param int      $new_owner_id       The new owner (notification recipient).
	 * @param int|null $actor_id           Actor, or null for a system reassignment.
	 * @param int      $_previous_owner_id Outgoing owner (unused — hook contract).
	 * @return void
	 */
	public function on_space_ownership_transferred( int $space_id, int $new_owner_id, ?int $actor_id = null, int $_previous_owner_id = 0 ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- $_previous_owner_id required by hook contract.
		if ( ! function_exists( 'buddynext_service' ) || $new_owner_id <= 0 ) {
			return;
		}

		buddynext_service( 'notifications' )->create(
			array(
				'recipient_id' => $new_owner_id,
				'sender_id'    => $actor_id,
				'type'         => 'bn.space_ownership_received',
				'object_type'  => 'space',
				'object_id'    => $space_id,
				'group_key'    => 'space_owner_' . $space_id . '_' . $new_owner_id,
			)
		);
	}

	/**
	 * Tell each sub-space owner that the space theirs sat in was deleted.
	 *
	 * One notice per owner per deleted parent, however many of their sub-spaces moved,
	 * naming the first and whether any arrived archived (the owner is at Max spaces per
	 * member). The member deleting the parent already knows and is not told. Sent with no
	 * sender, so a block or mute between the two never hides where a member's space went.
	 *
	 * @param int                                                 $parent_id The deleted space.
	 * @param int                                                 $actor_id  Member who deleted it.
	 * @param array<int,array{id:int,owner_id:int,archived:bool}> $rehomed   Sub-spaces now top-level.
	 * @return void
	 */
	public function on_subspaces_rehomed( int $parent_id, int $actor_id, array $rehomed ): void {
		if ( ! function_exists( 'buddynext_service' ) ) {
			return;
		}

		$by_owner = array();
		foreach ( $rehomed as $child ) {
			$owner_id = (int) ( $child['owner_id'] ?? 0 );
			if ( $owner_id <= 0 || $owner_id === $actor_id ) {
				continue;
			}
			$by_owner[ $owner_id ]['spaces'][] = (int) $child['id'];
			if ( ! empty( $child['archived'] ) ) {
				$by_owner[ $owner_id ]['archived'][] = (int) $child['id'];
			}
		}

		foreach ( $by_owner as $owner_id => $moved ) {
			$row = array(
				'recipient_id' => $owner_id,
				'type'         => 'bn.space_parent_deleted',
				'object_type'  => 'space',
				'object_id'    => $moved['spaces'][0],
				'data'         => array(
					'parent_id' => $parent_id,
					'spaces'    => $moved['spaces'],
					'archived'  => $moved['archived'] ?? array(),
				),
			);
			// The email's {{notification_message}} is the bell's sentence.
			$row['message'] = (string) buddynext_service( 'notification_message' )->compose( $row )['message'];

			buddynext_service( 'notifications' )->create( $row );
		}
	}

	/**
	 * Notify a user when their request to join a space is declined.
	 *
	 * SpaceMemberService::decline_request fired buddynext_space_join_declined but
	 * nothing consumed it, so the requester got silence. Mirrors the approve path.
	 *
	 * @param int $space_id    Space the request targeted.
	 * @param int $user_id     User whose request was declined (recipient).
	 * @param int $_by_user_id Moderator who declined (unused; part of the contract).
	 */
	public function on_space_join_declined( int $space_id, int $user_id, int $_by_user_id ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- $_by_user_id required by hook contract.
		if ( ! function_exists( 'buddynext_service' ) ) {
			return;
		}

		buddynext_service( 'notifications' )->create(
			array(
				'recipient_id' => $user_id,
				'sender_id'    => null,
				'type'         => 'bn.space_join_declined',
				'object_type'  => 'space',
				'object_id'    => $space_id,
				'group_key'    => 'space_declined_' . $space_id . '_' . $user_id,
			)
		);
	}

	/**
	 * Notify a user when they are invited to join a space.
	 *
	 * @param int $invited_user_id User who was invited (notification recipient).
	 * @param int $space_id        Space they were invited to.
	 * @param int $inviter_id      User who sent the invitation.
	 */
	public function on_space_member_invited( int $invited_user_id, int $space_id, int $inviter_id ): void {
		if ( $invited_user_id === $inviter_id ) {
			return;
		}

		if ( ! function_exists( 'buddynext_service' ) ) {
			return;
		}

		buddynext_service( 'notifications' )->create(
			array(
				'recipient_id' => $invited_user_id,
				'sender_id'    => $inviter_id,
				'type'         => 'bn.space_invite',
				'object_type'  => 'space',
				'object_id'    => $space_id,
				'group_key'    => 'space_invite_' . $space_id . '_' . $invited_user_id,
			)
		);
	}

	/**
	 * Notify active space members when a new post is created in their space.
	 *
	 * Skips the post author, users who have opted out via space notification
	 * preferences, and users in a block relationship with the author.
	 * Uses Action Scheduler for bulk dispatch to avoid synchronous N+1 sends.
	 *
	 * @param int    $post_id Post that was created.
	 * @param int    $user_id Author of the post.
	 * @param string $_type   Post type (unused — required by hook contract).
	 */
	public function on_post_created_in_space( int $post_id, int $user_id = 0, string $_type = '' ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- $_type required by hook contract.
		global $wpdb;

		// Resolve the post's space, status, and scheduled time in one read so
		// scheduled posts (Pro feature) can be skipped until they go live. Pro
		// re-fires `buddynext_post_created` once it promotes status='scheduled'
		// to 'published', so the notification fires on the right edge.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$post_row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT space_id, status, scheduled_at, is_announcement, type, link_meta FROM {$wpdb->prefix}bn_posts WHERE id = %d LIMIT 1",
				$post_id
			),
			ARRAY_A
		);

		if ( ! is_array( $post_row ) ) {
			return;
		}

		$space_id     = (int) ( $post_row['space_id'] ?? 0 );
		$post_status  = (string) ( $post_row['status'] ?? '' );
		$scheduled_at = (string) ( $post_row['scheduled_at'] ?? '' );

		// An announcement has its own fan-out (one bell, one email); a new-post
		// notification on top of it doubled both.
		if ( 0 === $space_id || ! empty( $post_row['is_announcement'] ) ) {
			return;
		}

		// A card a bridge wrote on the member's behalf (a course completed, a badge earned)
		// is not something they wrote to share with the Space, and a partner may already
		// notify its own audience. The bridge says so when it publishes the card
		// (link_meta.notify_space = false); a human post never carries it.
		$bn_card_meta = '' !== (string) ( $post_row['link_meta'] ?? '' ) ? json_decode( (string) $post_row['link_meta'], true ) : array();
		$bn_notify    = ! ( is_array( $bn_card_meta ) && array_key_exists( 'notify_space', $bn_card_meta ) && false === $bn_card_meta['notify_space'] );

		/**
		 * Filter whether a new post or card in a Space notifies the Space's members.
		 *
		 * Defaults to yes, except for a card whose bridge set `notify_space` to false in its
		 * link meta. Return false to keep a card type quiet, true to notify for one that is not.
		 *
		 * @since 1.3.0
		 *
		 * @param bool   $notify   Whether to notify the Space.
		 * @param int    $post_id  The post or card id.
		 * @param int    $space_id The Space.
		 * @param string $type     The post type ('post', 'poll', 'article', 'badge', ...).
		 */
		if ( ! (bool) apply_filters( 'buddynext_notify_space_of_post', $bn_notify, $post_id, $space_id, (string) ( $post_row['type'] ?? '' ) ) ) {
			return;
		}

		// Suppress space-new-post notifications for scheduled posts that have
		// not yet been promoted. Pro's ScheduledPostsIntegration re-fires this
		// hook once the post is published; an immediate notification would
		// otherwise alert recipients before the post is publicly visible.
		if ( 'scheduled' === $post_status && '' !== $scheduled_at ) {
			$scheduled_ts = strtotime( $scheduled_at );
			if ( false !== $scheduled_ts && $scheduled_ts > time() ) {
				return;
			}
		}

		if ( ! function_exists( 'buddynext_service' ) ) {
			return;
		}

		// Always notify the first bounded batch INLINE, then hand any remainder
		// to the background fan-out. This guarantees delivery for normal-sized
		// spaces (<= SPACE_FANOUT_BATCH members) without depending on an Action
		// Scheduler worker actually running: AS is frequently present (bundled
		// with WooCommerce) yet its queue can sit undrained when wp-cron is
		// disabled or stalled, which previously meant members got no
		// notification at all. The first batch is the same bounded keyset query
		// the async worker uses, so the posting request cost is capped.
		// A hidden author's post reaches nobody's bell; staff see it in the feed.
		if ( $this->author_hidden( $user_id ) ) {
			return;
		}

		$batch_size = $this->fanout_batch_size();
		$scheduler  = function_exists( 'as_enqueue_async_action' );

		// The next page is queued BEFORE this one is processed: if anything in the first batch fails,
		// the rest of the roster is still notified instead of the whole chain stopping here.
		$next_cursor = $scheduler ? $this->next_fanout_cursor( $space_id, $user_id, 0, $batch_size ) : 0;
		if ( $next_cursor > 0 && function_exists( 'as_enqueue_async_action' ) ) {
			\BuddyNext\Core\CronScheduler::enqueue_once(
				'buddynext_async_space_post_fanout',
				array(
					array(
						'post_id'       => $post_id,
						'space_id'      => $space_id,
						'author_id'     => $user_id,
						'after_user_id' => $next_cursor,
					),
				),
				'buddynext'
			);
		}

		try {
			$batch = $this->fan_out_space_post_batch( $post_id, $space_id, $user_id, 0, $batch_size );
		} catch ( \Throwable $e ) {
			// Posting must not fail because a notification did; the queued pages carry on.
			error_log( 'BuddyNext: space post fan-out, first page failed: ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			return;
		}

		if ( $scheduler ) {
			return;
		}

		// No Action Scheduler (local/test): drain the rest inline, bounded per query.
		$after_user_id = (int) $batch['last_user_id'];
		if ( $batch_size !== $batch['count'] || $after_user_id <= 0 ) {
			return;
		}

		// AS-absent (local/test): drain the remaining batches inline so all
		// members are notified, still bounded to SPACE_FANOUT_BATCH rows per query.
		do {
			$batch         = $this->fan_out_space_post_batch( $post_id, $space_id, $user_id, $after_user_id, $batch_size );
			$after_user_id = (int) $batch['last_user_id'];
		} while ( $batch_size === $batch['count'] && $after_user_id > 0 );
	}

	/**
	 * Background fan-out for a new space post, processed in bounded batches.
	 *
	 * Pages through active members SPACE_FANOUT_BATCH at a time and re-enqueues
	 * itself for the next page, so neither the posting request nor any single
	 * scheduled action ever loads or loops the whole space roster.
	 *
	 * @param array<string, mixed> $args post_id, space_id, author_id, after_user_id.
	 * @return void
	 */
	public function async_space_post_fanout( array $args ): void {
		$post_id       = (int) ( $args['post_id'] ?? 0 );
		$space_id      = (int) ( $args['space_id'] ?? 0 );
		$author_id     = (int) ( $args['author_id'] ?? 0 );
		$after_user_id = max( 0, (int) ( $args['after_user_id'] ?? 0 ) );

		// A post gone or held since this page was queued ends the chain here.
		if ( 0 === $post_id || 0 === $space_id || ! self::post_is_published( $post_id ) ) {
			return;
		}

		$batch_size = $this->fanout_batch_size();

		// Queue the next page first (keyset, never OFFSET paging of the work itself), then do this one:
		// a page that fails is marked failed in Action Scheduler and costs at most one page of members,
		// not the rest of the roster.
		$next_cursor = $this->next_fanout_cursor( $space_id, $author_id, $after_user_id, $batch_size );
		if ( $next_cursor > 0 && function_exists( 'as_enqueue_async_action' ) ) {
			\BuddyNext\Core\CronScheduler::enqueue_once(
				'buddynext_async_space_post_fanout',
				array(
					array(
						'post_id'       => $post_id,
						'space_id'      => $space_id,
						'author_id'     => $author_id,
						'after_user_id' => $next_cursor,
					),
				),
				'buddynext'
			);
		}
		$this->fan_out_space_post_batch( $post_id, $space_id, $author_id, $after_user_id, $batch_size );
	}

	/**
	 * Where the page after this one starts, or 0 when this page is the last.
	 *
	 * One keyset peek on the same index the page itself reads. A pager queues the next page with this
	 * BEFORE it processes its own, so the chain never depends on the current page finishing.
	 *
	 * @param int $space_id      Space whose members are paged (0 = every member).
	 * @param int $author_id     Author, never notified.
	 * @param int $after_user_id This page starts after this user id.
	 * @param int $limit         Page size.
	 * @return int The last user id of this page when it is full, else 0.
	 */
	private function next_fanout_cursor( int $space_id, int $author_id, int $after_user_id, int $limit ): int {
		global $wpdb;

		// The last member of this page (offset limit - 1), if the page is full.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
		if ( $space_id > 0 ) {
			$next = (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT user_id FROM {$wpdb->prefix}bn_space_members
					 WHERE space_id = %d AND status = 'active' AND user_id != %d AND user_id > %d
					 ORDER BY user_id ASC LIMIT 1 OFFSET %d",
					$space_id,
					$author_id,
					$after_user_id,
					max( 0, $limit - 1 )
				)
			);
		} else {
			$next = (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT ID FROM {$wpdb->users} WHERE ID != %d AND ID > %d" . buddynext_member_scope_sql( $wpdb->users . '.ID', ' AND ' ) . ' ORDER BY ID ASC LIMIT 1 OFFSET %d',
					$author_id,
					$after_user_id,
					max( 0, $limit - 1 )
				)
			);
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared

		return $next;
	}

	/**
	 * Fan an announcement notification out to its audience on publish.
	 *
	 * Notifies the first bounded batch inline (guaranteed delivery on small sites)
	 * then hands the remainder to a keyset-paginated background pager.
	 *
	 * @param int $post_id   Announcement post ID.
	 * @param int $author_id Author (never notified).
	 * @param int $space_id  Target space (0 = site-wide, notify all members).
	 * @return void
	 */
	public function on_announcement_published( int $post_id, int $author_id, int $space_id = 0 ): void {
		if ( $post_id <= 0 || ! function_exists( 'buddynext_service' ) || $this->author_hidden( $author_id ) ) {
			return;
		}

		/*
		 * Nothing is notified inline. Every recipient, including the first, is
		 * handed to Action Scheduler.
		 *
		 * This used to notify the first SPACE_FANOUT_BATCH (200) recipients inside
		 * the publishing request. At ~647ms per notification that made publishing
		 * a site-wide announcement take 2m 15s on a 217-member site - measured, not
		 * estimated - and it was a fixed cost, so a 50-member community paid the
		 * same two minutes as a 50,000-member one. The admin clicked Post and the
		 * browser sat there.
		 *
		 * The batch existed to guarantee delivery on small sites without relying on
		 * the scheduler. Action Scheduler is exactly the component for this: it
		 * keeps the work moving in the background in an ordered, resumable way
		 * instead of holding a web request open. Owner decision 2026-08-30.
		 *
		 * The keyset pager below is unchanged - this only removes the inline first
		 * page, so the very first batch now starts at cursor 0 in the background.
		 */
		if ( function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action(
				'buddynext_async_announcement_fanout',
				array(
					array(
						'post_id'       => $post_id,
						'author_id'     => $author_id,
						'space_id'      => $space_id,
						'after_user_id' => 0,
					),
				),
				'buddynext'
			);
			return;
		}

		/*
		 * No Action Scheduler. It ships with BuddyNext, so reaching here means a
		 * structurally broken build rather than a normal install - but silently
		 * notifying NOBODY is the one outcome worse than being slow, so the first
		 * page is still delivered inline.
		 *
		 * Deliberately not paged: without a scheduler there is nothing to resume
		 * from, and looping the whole membership inside a web request is how you
		 * turn a broken build into a timed-out one. Same single-batch reach this
		 * path has always had.
		 */
		$this->fan_out_announcement_batch( $post_id, $author_id, $space_id, 0, $this->fanout_batch_size() );
	}

	/**
	 * Background pager for the announcement fan-out.
	 *
	 * @param array $args post_id, author_id, space_id, after_user_id.
	 * @return void
	 */
	public function async_announcement_fanout( array $args ): void {
		$post_id       = (int) ( $args['post_id'] ?? 0 );
		$author_id     = (int) ( $args['author_id'] ?? 0 );
		$space_id      = (int) ( $args['space_id'] ?? 0 );
		$after_user_id = max( 0, (int) ( $args['after_user_id'] ?? 0 ) );

		// An announcement gone or held since this page was queued ends the chain here.
		if ( 0 === $post_id || ! self::post_is_published( $post_id ) ) {
			return;
		}

		$batch_size = $this->fanout_batch_size();

		// Next page first, then this one: a failing page does not stop the rest of the audience.
		$next_cursor = $this->next_fanout_cursor( $space_id, $author_id, $after_user_id, $batch_size );
		if ( $next_cursor > 0 && function_exists( 'as_enqueue_async_action' ) ) {
			\BuddyNext\Core\CronScheduler::enqueue_once(
				'buddynext_async_announcement_fanout',
				array(
					array(
						'post_id'       => $post_id,
						'author_id'     => $author_id,
						'space_id'      => $space_id,
						'after_user_id' => $next_cursor,
					),
				),
				'buddynext'
			);
		}
		$this->fan_out_announcement_batch( $post_id, $author_id, $space_id, $after_user_id, $batch_size );
	}

	/**
	 * Read and gate one keyset page of an announcement's audience.
	 *
	 * Shared by the record stage and the email job (see space_post_page()).
	 *
	 * @param int $post_id       Announcement post ID.
	 * @param int $space_id      Target space (0 = site-wide).
	 * @param int $author_id     Author (excluded).
	 * @param int $after_user_id Keyset anchor (exclusive).
	 * @param int $limit         Page size.
	 * @param int $to_user_id    Optional inclusive upper bound (0 = none).
	 * @return array{count:int,last_user_id:int,all_ids:int[],bell:int[]}
	 */
	private function announcement_page( int $post_id, int $space_id, int $author_id, int $after_user_id, int $limit, int $to_user_id = 0 ): array {
		global $wpdb;

		// ── Read stage (batched, keyset) ──────────────────────────────────────
		// A space announcement reads the space's active members with their per-space
		// notification_pref; a site-wide announcement reads all users (no per-space
		// pref, so nobody is suppressed for "none"). Keyset-paged like the space-post
		// fan-out, so each batch is O(limit) regardless of depth.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
		if ( $space_id > 0 ) {
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT user_id, notification_pref FROM {$wpdb->prefix}bn_space_members
					 WHERE space_id = %d AND status = 'active' AND user_id != %d AND user_id > %d AND user_id <= %d
					 ORDER BY user_id ASC
					 LIMIT %d",
					$space_id,
					$author_id,
					$after_user_id,
					$to_user_id > 0 ? $to_user_id : PHP_INT_MAX,
					$limit
				),
				ARRAY_A
			);
		} else {
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT ID AS user_id, NULL AS notification_pref FROM {$wpdb->users}
					 WHERE ID != %d AND ID > %d AND ID <= %d" . buddynext_member_scope_sql( $wpdb->users . '.ID', ' AND ' ) . '
					 ORDER BY ID ASC
					 LIMIT %d',
					$author_id,
					$after_user_id,
					$to_user_id > 0 ? $to_user_id : PHP_INT_MAX,
					$limit
				),
				ARRAY_A
			);
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared

		if ( empty( $rows ) ) {
			return array(
				'count'        => 0,
				'last_user_id' => $after_user_id,
				'all_ids'      => array(),
				'bell'         => array(),
			);
		}

		// 'count' is the number FETCHED (not notified), so the keyset pager keeps
		// advancing even when an entire page is filtered out.
		$fetched_count = count( $rows );
		$last_row      = end( $rows );
		$last_user_id  = (int) $last_row['user_id'];

		// Split into the bell audience (space pref not "none") and the full
		// membership. A legacy null/'' pref normalises to "all".
		$all_ids = array();
		$bell    = array();
		// Someone still waiting for approval is not a member yet: no bell, no email. Checked after the read,
		// so the page still matches next_fanout_cursor().
		update_meta_cache( 'user', array_column( $rows, 'user_id' ) );
		foreach ( $rows as $row ) {
			$uid = (int) $row['user_id'];
			if ( $uid <= 0 || \BuddyNext\Auth\ApprovalGuard::is_held( $uid ) ) {
				continue;
			}
			$all_ids[] = $uid;
			$pref      = ( null === $row['notification_pref'] || '' === $row['notification_pref'] )
				? 'all'
				: (string) $row['notification_pref'];
			if ( 'none' !== $pref ) {
				$bell[] = $uid;
			}
		}

		// The same question an ordinary Space post asks (documented in space_post_page()): may this person open it?
		if ( $space_id > 0 ) {
			$all_ids = array_values( array_map( 'intval', (array) apply_filters( 'buddynext_space_post_recipients', $all_ids, $post_id, $space_id ) ) );
		}
		$all_ids = $this->within_audience( $all_ids, $post_id );
		$bell    = array_values( array_intersect( $bell, $all_ids ) );

		// Blocks/mutes/restricts suppress BOTH the bell and the email.
		$blocked = buddynext_service( 'blocks' )->silenced_ids( $author_id, $all_ids );
		if ( ! empty( $blocked ) ) {
			$blocked_map = array_fill_keys( $blocked, true );
			$keep        = static fn( $id ): bool => empty( $blocked_map[ $id ] );
			$all_ids     = array_values( array_filter( $all_ids, $keep ) );
			$bell        = array_values( array_filter( $bell, $keep ) );
		}

		return array(
			'count'        => $fetched_count,
			'last_user_id' => $last_user_id,
			'all_ids'      => $all_ids,
			'bell'         => $bell,
		);
	}

	/**
	 * Create one keyset page of announcement notifications.
	 *
	 * Site-wide announcements (space_id 0) fan out to every member; space-scoped
	 * ones only to that space's active members. Each recipient goes through
	 * NotificationService::create(), which applies the per-recipient preference
	 * gates and email dispatch — so this batched path notifies exactly who the
	 * per-row path would.
	 *
	 * @param int $post_id       Announcement post ID.
	 * @param int $author_id     Author (excluded).
	 * @param int $space_id      Target space (0 = site-wide).
	 * @param int $after_user_id Keyset cursor.
	 * @param int $limit         Page size.
	 * @return array{count:int,last_user_id:int}
	 */
	private function fan_out_announcement_batch( int $post_id, int $author_id, int $space_id, int $after_user_id, int $limit ): array {
		// Deleted, held or unpublished since it was queued: no bell, no email, and the pager stops.
		if ( ! self::post_is_published( $post_id ) ) {
			return array(
				'count'        => 0,
				'last_user_id' => $after_user_id,
			);
		}

		$page          = $this->announcement_page( $post_id, $space_id, $author_id, $after_user_id, $limit );
		$fetched_count = $page['count'];
		$last_user_id  = $page['last_user_id'];
		$all_ids       = $page['all_ids'];
		$bell          = $page['bell'];
		if ( 0 === $fetched_count ) {
			return array(
				'count'        => 0,
				'last_user_id' => $after_user_id,
			);
		}

		// ── In-app record stage (bulk, retry-safe) ────────────────────────────
		// One bell per member per announcement: group_key is unique per (post,
		// member), so unlike a space new-post there is no 24h merge - rows that
		// already exist are a retry and are skipped (no duplicate, no re-fired hook).
		// Members with the space set to "none" get no bell but still see the post in
		// the space activity.
		$this->record_announcement_bell( $post_id, $author_id, $bell );

		// ── Email stage (batched) ──────────────────────────────────────────────
		// The owner's must-know message emails EVERY active member, "none" included,
		// minus blocks - through the shared batched email stage (respects each
		// member's email frequency), never one job per member.
		$this->enqueue_space_post_emails( $post_id, $space_id, $author_id, $all_ids, 'bn.announcement', $after_user_id, $last_user_id );

		return array(
			'count'        => $fetched_count,
			'last_user_id' => $last_user_id,
		);
	}

	/**
	 * The members of a fan-out batch with In-app off for this type, and whether another
	 * channel still wants it for each. Same rule as NotificationService::create().
	 *
	 * @param int[]  $member_ids Members.
	 * @param string $type       Notification type key.
	 * @return array<int,bool> member id => delivery wanted; members with the bell on are absent.
	 */
	private function delivery_only_members( array $member_ids, string $type ): array {
		$prefs = buddynext_service( 'notification_prefs' );

		// One query for the batch, and usermeta primed once for the channel reads.
		$on_site = $prefs->get_on_site_map( $member_ids, $type );
		update_meta_cache( 'user', $member_ids );

		$off = array();
		foreach ( $member_ids as $member_id ) {
			$payload  = array(
				'recipient_id' => $member_id,
				'type'         => $type,
			);
			$channels = (array) $prefs->get_channel_prefs( $member_id );
			if ( ( array_key_exists( $member_id, $on_site ) && ! $on_site[ $member_id ] )
				|| ( array_key_exists( 'in_app', $channels ) && empty( $channels['in_app'] ) ) ) {
				if ( apply_filters( 'buddynext_notification_force_on_site', false, $member_id, $type, $payload ) ) {
					continue;
				}
				// One pref read per member who switched the bell off, not per member.
				$off[ $member_id ] = buddynext_service( 'notifications' )->delivery_wanted( $member_id, $type, $payload );
			}
		}

		return $off;
	}

	/**
	 * Bulk-record the announcement bell for a batch of members, retry-safely.
	 *
	 * One notification per (post, member): the group_key is unique per member for
	 * this announcement, so a member who already has a row (a retried Action
	 * Scheduler run) is skipped rather than carded twice, and the per-row
	 * `buddynext_notification_created` contract hook fires only for the rows this
	 * call actually inserts - so Pro realtime/push/analytics run exactly once each.
	 *
	 * @param int   $post_id    Announcement post id.
	 * @param int   $author_id  Author (sender).
	 * @param int[] $member_ids Recipients (already block-filtered); In-app prefs are read here.
	 * @return void
	 */
	private function record_announcement_bell( int $post_id, int $author_id, array $member_ids ): void {
		global $wpdb;

		$member_ids = array_values( array_unique( array_filter( array_map( 'intval', $member_ids ) ) ) );
		if ( empty( $member_ids ) ) {
			return;
		}

		$group_keys = array();
		foreach ( $member_ids as $rid ) {
			$group_keys[ $rid ] = 'announcement_' . $post_id . '_' . $rid;
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		$key_ph        = implode( ', ', array_fill( 0, count( $group_keys ), '%s' ) );
		$existing_rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT recipient_id FROM {$wpdb->prefix}bn_notifications
				 WHERE type = 'bn.announcement' AND group_key IN ( {$key_ph} )",
				array_values( $group_keys )
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

		$already = array();
		foreach ( (array) $existing_rows as $row ) {
			$already[ (int) $row['recipient_id'] ] = true;
		}
		$new_ids = array_values( array_filter( $member_ids, static fn( $id ): bool => empty( $already[ $id ] ) ) );

		// In-app off keeps the row out of the bell; email and push still run from it.
		$bell_off = $this->delivery_only_members( $new_ids, 'bn.announcement' );
		$new_ids  = array_values( array_filter( $new_ids, static fn( $id ): bool => ! isset( $bell_off[ $id ] ) || $bell_off[ $id ] ) );
		if ( empty( $new_ids ) ) {
			return;
		}

		$now = current_time( 'mysql', true );
		foreach ( array_chunk( $new_ids, 100 ) as $chunk ) {
			$row_ph = array();
			$values = array();
			foreach ( $chunk as $rid ) {
				// data is a literal NULL (an announcement carries no JSON payload).
				$row_ph[] = '(%d, %d, %s, %s, %d, %s, %d, NULL, %d, %d, %s)';
				array_push( $values, $rid, $author_id, 'bn.announcement', 'post', $post_id, $group_keys[ $rid ], 1, 0, isset( $bell_off[ $rid ] ) ? 0 : 1, $now );
			}
			$rows_sql = implode( ', ', $row_ph );
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
			$wpdb->query(
				$wpdb->prepare(
					"INSERT INTO {$wpdb->prefix}bn_notifications
					 (recipient_id, sender_id, type, object_type, object_id, group_key, group_count, data, is_read, in_app, created_at)
					 VALUES {$rows_sql}",
					$values
				)
			);
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		}

		// Resolve the rows just inserted (pinned to this created_at) and fire the
		// per-row contract hook once each.
		$nk_ph    = implode( ', ', array_fill( 0, count( $new_ids ), '%s' ) );
		$new_keys = array();
		foreach ( $new_ids as $rid ) {
			$new_keys[] = $group_keys[ $rid ];
		}
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		$inserted = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT recipient_id, id FROM {$wpdb->prefix}bn_notifications
				 WHERE type = 'bn.announcement' AND group_key IN ( {$nk_ph} ) AND created_at = %s",
				array_merge( $new_keys, array( $now ) )
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

		foreach ( (array) $inserted as $row ) {
			$rid      = (int) $row['recipient_id'];
			$notif_id = (int) $row['id'];
			buddynext_service( 'notifications' )->forget_counts_for( array( $rid ) );
			$data = array(
				'recipient_id' => $rid,
				'sender_id'    => $author_id,
				'type'         => 'bn.announcement',
				'object_type'  => 'post',
				'object_id'    => $post_id,
				'group_key'    => $group_keys[ $rid ],
				// The batched email stage sends the announcement email; without this the
				// per-row email listener sent a second, empty one.
				'defer_email'  => true,
			);
			if ( isset( $bell_off[ $rid ] ) ) {
				$data['in_app'] = false;
			}
			/** This action is documented in includes/Notifications/NotificationService.php */
			do_action( 'buddynext_notification_created', $notif_id, $rid, $data );
		}
	}

	/**
	 * Keep only the people a post's own audience lets open it.
	 *
	 * A post in a Space may still be for followers, connections or its author alone. The read rule is asked
	 * per person only then; a post for everyone in the Space costs nothing extra.
	 *
	 * @since 1.3.6
	 *
	 * @param int[] $user_ids People about to be told.
	 * @param int   $post_id  The post.
	 * @return int[]
	 */
	private function within_audience( array $user_ids, int $post_id ): array {
		$posts = buddynext_service( 'post_service' );
		$post  = $posts->get( $post_id );
		if ( \BuddyNext\Feed\PostService::is_for_whole_space( (string) ( $post['privacy'] ?? '' ) ) ) {
			return $user_ids;
		}
		return array_values( array_filter( $user_ids, static fn( int $id ): bool => null === $posts->visibility_error( $post_id, $id ) ) );
	}

	/**
	 * Read and gate one keyset page of space members for a new-post notification.
	 *
	 * The ONE place the space-post audience is decided: the per-space pref, blocks,
	 * mutes and restricts, the In-app-off rule and the should_send / send_at filters.
	 * The record stage (fan-out page) and the deliver stage (email job) both call
	 * it, so the email goes to exactly the members the bell row was written for.
	 *
	 * @param int $post_id       Post.
	 * @param int $space_id      Space.
	 * @param int $author_id     Author, never notified.
	 * @param int $after_user_id Keyset anchor (exclusive).
	 * @param int $limit         Page size.
	 * @param int $to_user_id    Optional inclusive upper bound (0 = none), used by the email job to re-read its page.
	 * @return array{count:int,last_user_id:int,recipients:array<int,array<string,mixed>>,bell_off:array<int,bool>}
	 */
	private function space_post_page( int $post_id, int $space_id, int $author_id, int $after_user_id, int $limit, int $to_user_id = 0 ): array {
		global $wpdb;

		// ── Read stage (batched) ──────────────────────────────────────────────
		// One keyset query fetches the next page of active members AND their
		// per-space notification_pref, so the space-pref check costs no extra
		// query. Backed by the bn_space_members PRIMARY KEY (space_id, user_id).
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT user_id, notification_pref FROM {$wpdb->prefix}bn_space_members
				 WHERE space_id = %d AND status = 'active' AND user_id != %d AND user_id > %d AND user_id <= %d
				 ORDER BY user_id ASC
				 LIMIT %d",
				$space_id,
				$author_id,
				$after_user_id,
				$to_user_id > 0 ? $to_user_id : PHP_INT_MAX,
				$limit
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		if ( empty( $rows ) ) {
			return array(
				'count'        => 0,
				'last_user_id' => $after_user_id,
				'recipients'   => array(),
				'bell_off'     => array(),
			);
		}

		// 'count' is the number of members FETCHED (not notified), so the keyset
		// pager keeps advancing even when an entire page is filtered out.
		$fetched_count = count( $rows );
		$last_row      = end( $rows );
		$last_user_id  = (int) $last_row['user_id'];

		// Space-pref gate. The per-space pref has three values (SpaceMemberService::
		// NOTIFICATION_PREFS): 'all' | 'mentions_only' | 'none'. A new post is not a
		// mention, so ONLY 'all' receives this fan-out — 'mentions_only' members are
		// suppressed here and still get their @-mentions via the separate bn.mention
		// path. Legacy rows with null/'' normalise to 'all'.
		$candidates = array();
		update_meta_cache( 'user', array_column( $rows, 'user_id' ) ); // For the approval check, as in announcement_page().
		foreach ( $rows as $row ) {
			$pref = ( null === $row['notification_pref'] || '' === $row['notification_pref'] )
				? 'all'
				: (string) $row['notification_pref'];
			if ( 'all' === $pref && ! \BuddyNext\Auth\ApprovalGuard::is_held( (int) $row['user_id'] ) ) {
				$candidates[] = (int) $row['user_id'];
			}
		}

		if ( empty( $candidates ) ) {
			return array(
				'count'        => $fetched_count,
				'last_user_id' => $last_user_id,
				'recipients'   => array(),
				'bell_off'     => array(),
			);
		}

		/**
		 * Filter who a new post or card in a Space may notify, for one page of the roster.
		 *
		 * Runs once per page (a few hundred ids), not once per member, so an add-on can answer "may this person
		 * open it?" for the page in one pass. BuddyNext Pro uses it to leave out a member whose plan on a plan-gated
		 * Space has ended: they are still on the roster but cannot open the post, so they are not told about it.
		 *
		 * @since 1.3.0
		 *
		 * @param int[] $candidates User ids about to be notified (this page).
		 * @param int   $post_id    The post or card.
		 * @param int   $space_id   The Space.
		 */
		$candidates = array_values( array_map( 'intval', (array) apply_filters( 'buddynext_space_post_recipients', $candidates, $post_id, $space_id ) ) );
		$candidates = $this->within_audience( $candidates, $post_id );
		if ( empty( $candidates ) ) {
			return array(
				'count'        => $fetched_count,
				'last_user_id' => $last_user_id,
				'recipients'   => array(),
				'bell_off'     => array(),
			);
		}

		// Block/mute/restrict suppression — one batched, type-aware query.
		$blocked = buddynext_service( 'blocks' )->silenced_ids( $author_id, $candidates );
		if ( ! empty( $blocked ) ) {
			$candidates = array_values( array_diff( $candidates, $blocked ) );
		}

		if ( empty( $candidates ) ) {
			return array(
				'count'        => $fetched_count,
				'last_user_id' => $last_user_id,
				'recipients'   => array(),
				'bell_off'     => array(),
			);
		}

		// In-app off keeps the row out of the bell (see NotificationService::create());
		// a member no other channel wants it for gets nothing.
		$bell_off = $this->delivery_only_members( $candidates, 'bn.space_new_post' );

		// Build the recipient set, applying the SAME gate filters create() applies
		// per recipient so the batched path notifies exactly who the per-row path
		// would have. defer_email keeps email off the per-row hook below (the
		// batched email stage owns it).
		$recipients = array();
		foreach ( $candidates as $member_id ) {
			$data = array(
				'recipient_id' => $member_id,
				'sender_id'    => $author_id,
				'type'         => 'bn.space_new_post',
				'object_type'  => 'post',
				'object_id'    => $post_id,
				'group_key'    => 'space_new_post_' . $space_id . '_' . $member_id,
				'defer_email'  => true,
			);

			if ( isset( $bell_off[ $member_id ] ) ) {
				if ( ! $bell_off[ $member_id ] ) {
					continue;
				}
				$data['in_app'] = false;
			}

			/** This filter is documented in includes/Notifications/NotificationService.php */
			if ( ! (bool) apply_filters( 'buddynext_notification_should_send', true, $data ) ) {
				continue;
			}

			/** This filter is documented in includes/Notifications/NotificationService.php */
			$send_at = apply_filters( 'buddynext_notification_send_at', null, $data );
			if ( null !== $send_at ) {
				$data['send_at'] = (string) $send_at;
			}

			$recipients[ $member_id ] = $data;
		}

		if ( empty( $recipients ) ) {
			return array(
				'count'        => $fetched_count,
				'last_user_id' => $last_user_id,
				'recipients'   => array(),
				'bell_off'     => array(),
			);
		}

		return array(
			'count'        => $fetched_count,
			'last_user_id' => $last_user_id,
			'recipients'   => $recipients,
			'bell_off'     => $bell_off,
		);
	}

	/**
	 * Process one bounded batch of space members for a new-post notification.
	 *
	 * @param int $post_id       Post that was created.
	 * @param int $space_id      Space the post belongs to.
	 * @param int $author_id     Post author (excluded from recipients).
	 * @param int $after_user_id Keyset anchor — only members with a greater
	 *                           user_id are fetched. Backed by the
	 *                           bn_space_members PRIMARY KEY (space_id, user_id),
	 *                           so each batch is O(limit) regardless of depth.
	 * @param int $limit         Maximum members to process this batch.
	 * @return array{count: int, last_user_id: int} Rows fetched and the last
	 *               user_id seen (the next batch's anchor).
	 */
	private function fan_out_space_post_batch( int $post_id, int $space_id, int $author_id, int $after_user_id, int $limit ): array {
		global $wpdb;

		// Deleted, held or unpublished since it was queued: no bell, no email, and the pager stops.
		if ( ! self::post_is_published( $post_id ) ) {
			return array(
				'count'        => 0,
				'last_user_id' => $after_user_id,
			);
		}

		$page          = $this->space_post_page( $post_id, $space_id, $author_id, $after_user_id, $limit );
		$fetched_count = $page['count'];
		$last_user_id  = $page['last_user_id'];
		$recipients    = $page['recipients'];
		$bell_off      = $page['bell_off'];

		if ( empty( $recipients ) ) {
			return array(
				'count'        => $fetched_count,
				'last_user_id' => $last_user_id,
			);
		}

		// ── Write stage (bulk) ────────────────────────────────────────────────
		$recipient_ids = array_keys( $recipients );
		$group_keys    = array();
		foreach ( $recipient_ids as $rid ) {
			$group_keys[ $rid ] = 'space_new_post_' . $space_id . '_' . $rid;
		}

		// One query splits recipients into "merge" (an unread group row already
		// exists in the 24h window) vs. "insert" (fresh row needed).
		$existing = array();
		$key_ph   = implode( ', ', array_fill( 0, count( $group_keys ), '%s' ) );
		$rid_ph   = implode( ', ', array_fill( 0, count( $recipient_ids ), '%d' ) );
		// recipient_id leads so the lookup uses the recipient_group (recipient_id, group_key) index.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		$existing_rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT recipient_id, id, in_app, sender_id, data FROM {$wpdb->prefix}bn_notifications
				 WHERE recipient_id IN ( {$rid_ph} ) AND group_key IN ( {$key_ph} ) AND is_read = 0
				   AND created_at >= UTC_TIMESTAMP() - INTERVAL 24 HOUR",
				array_merge( $recipient_ids, array_values( $group_keys ) )
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		// The merged row keeps who posted which post (GroupedItems, as create() does for
		// people rows), so it can say "X posted 2 new posts" for one person and
		// "X and 1 other posted" only for real others. Members share a history, so rows
		// are updated per distinct resulting data, usually one statement per batch.
		$merged = array();
		foreach ( (array) $existing_rows as $row ) {
			// A row on the other side of the bell stands alone, as in create().
			if ( isset( $bell_off[ (int) $row['recipient_id'] ] ) !== ! (int) $row['in_app'] ) {
				continue;
			}
			$existing[ (int) $row['recipient_id'] ] = (int) $row['id'];

			$stored                    = GroupedItems::add( (array) json_decode( (string) $row['data'], true ), (int) $row['sender_id'], $author_id, 'post', $post_id );
			$json                      = (string) wp_json_encode( $stored );
			$merged[ $json ]['people'] = GroupedItems::people( $stored );
			$merged[ $json ]['ids'][]  = (int) $row['id'];
		}

		$now     = current_time( 'mysql', true );
		$new_ids = array();

		// Merge: the row now points at the newest post (its link and its time), in chunks.
		foreach ( $merged as $json => $group ) {
			foreach ( array_chunk( $group['ids'], 100 ) as $chunk ) {
				$id_ph = implode( ', ', array_fill( 0, count( $chunk ), '%d' ) );
				// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
				$wpdb->query(
					$wpdb->prepare(
						"UPDATE {$wpdb->prefix}bn_notifications
						 SET sender_id = %d, object_id = %d, group_count = %d, data = %s, created_at = %s
						 WHERE id IN ( {$id_ph} )",
						array_merge( array( $author_id, $post_id, $group['people'], $json, $now ), $chunk )
					)
				);
				// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
			}
		}

		// Insert: bulk-create rows for new recipients, in chunks.
		$new_recipient_ids = array_values( array_diff( $recipient_ids, array_keys( $existing ) ) );
		$first_item        = (string) wp_json_encode( GroupedItems::add( array(), 0, $author_id, 'post', $post_id ) );
		if ( ! empty( $new_recipient_ids ) ) {
			foreach ( array_chunk( $new_recipient_ids, 100 ) as $chunk ) {
				$row_ph = array();
				$values = array();
				foreach ( $chunk as $rid ) {
					// data starts the row's list of who posted what (see the merge above).
					$row_ph[] = '(%d, %d, %s, %s, %d, %s, %d, %s, %d, %d, %s)';
					array_push( $values, $rid, $author_id, 'bn.space_new_post', 'post', $post_id, $group_keys[ $rid ], 1, $first_item, 0, isset( $bell_off[ $rid ] ) ? 0 : 1, $now );
				}
				$rows_sql = implode( ', ', $row_ph );
				// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
				$wpdb->query(
					$wpdb->prepare(
						"INSERT INTO {$wpdb->prefix}bn_notifications
						 (recipient_id, sender_id, type, object_type, object_id, group_key, group_count, data, is_read, in_app, created_at)
						 VALUES {$rows_sql}",
						$values
					)
				);
				// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
			}

			// Resolve the new rows' ids by group_key, pinned to this batch's exact
			// created_at. group_key has NO unique constraint and is reused across
			// posts in the space, so a recipient could still hold a STALE unread row
			// (older than the 24h merge window, hence treated as "new" here). The
			// created_at pin guarantees each recipient maps to the row we just
			// inserted, never that stale row. One query.
			$nk_ph    = implode( ', ', array_fill( 0, count( $new_recipient_ids ), '%s' ) );
			$new_keys = array();
			foreach ( $new_recipient_ids as $rid ) {
				$new_keys[] = $group_keys[ $rid ];
			}
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
			$inserted_rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT recipient_id, id FROM {$wpdb->prefix}bn_notifications
					 WHERE group_key IN ( {$nk_ph} ) AND is_read = 0 AND created_at = %s",
					array_merge( $new_keys, array( $now ) )
				),
				ARRAY_A
			);
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
			foreach ( (array) $inserted_rows as $row ) {
				$new_ids[ (int) $row['recipient_id'] ] = (int) $row['id'];
			}
		}

		// ── Deliver stage (in-app: cache + per-row hook) ──────────────────────
		// Fire the per-row contract hook for every recipient so the real-time
		// consumers (Pro realtime + push, analytics) run exactly as they do for a
		// single create(). defer_email (set above) keeps email off this path.
		// Cache key mirrors NotificationService::CACHE_GROUP.
		foreach ( $recipients as $member_id => $data ) {
			$notif_id = $existing[ $member_id ] ?? ( $new_ids[ $member_id ] ?? 0 );
			if ( $notif_id <= 0 ) {
				continue;
			}
			buddynext_service( 'notifications' )->forget_counts_for( array( $member_id ) );
			/** This action is documented in includes/Notifications/NotificationService.php */
			do_action( 'buddynext_notification_created', $notif_id, $member_id, $data );
		}

		// Hand email delivery to the batched AS stage (off the fan-out task).
		$this->enqueue_space_post_emails( $post_id, $space_id, $author_id, array_keys( $recipients ), 'bn.space_new_post', $after_user_id, $last_user_id );

		return array(
			'count'        => $fetched_count,
			'last_user_id' => $last_user_id,
		);
	}

	/**
	 * Enqueue (or run inline) the batched email-delivery stage for one fan-out page.
	 *
	 * The job carries the page's member-id range, never the recipient list: Action
	 * Scheduler keeps args in a 191-character indexed column and a 200-id list
	 * spilled into extended_args (about 1 KB a row). The worker re-reads the page
	 * through the same space_post_page() / announcement_page() gate the record
	 * stage used, so the same members get the same email.
	 *
	 * @param int    $post_id    Post ID.
	 * @param int    $space_id   Space ID.
	 * @param int    $author_id  Author ID.
	 * @param int[]  $recipients This page's recipients (used only to skip a page nobody gets email for).
	 * @param string $type       bn.space_new_post or bn.announcement.
	 * @param int    $after_id   The page's keyset anchor (exclusive).
	 * @param int    $to_id      The page's last member id (inclusive).
	 * @return void
	 */
	private function enqueue_space_post_emails( int $post_id, int $space_id, int $author_id, array $recipients, string $type, int $after_id, int $to_id ): void {
		// Queue email work only when someone on the page can get this email.
		// space_new_post emails are off by default, so without this a 5,000-member
		// space queued about 100 email actions that each sent nothing.
		if ( array() === buddynext_service( 'notification_prefs' )->email_wanted_ids( $recipients, $type ) ) {
			return;
		}

		$args = array( $post_id, $space_id, $author_id, $after_id, $to_id, $type, $after_id );
		if ( function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action( 'buddynext_async_space_post_emails', $args, 'buddynext' );
			return;
		}

		// No Action Scheduler (small sites / CLI): deliver inline.
		$this->async_space_post_emails( ...$args );
	}

	/**
	 * Deliver stage: email one fan-out page, 50 members per action.
	 *
	 * Runs as its OWN Action Scheduler action so email never blocks the record
	 * stage. Re-reads the page range through the shared gate, keeps the members
	 * whose preferences want this email, sends the first 50 after $cursor inline
	 * through EmailSender ($defer = false, already async) and queues the next 50.
	 *
	 * @param int|array<string,mixed> $post_id   Post ID, or a pre-1.3.0 payload array.
	 * @param int                     $space_id  Space ID.
	 * @param int                     $author_id Author ID.
	 * @param int                     $after_id  Page keyset anchor (exclusive).
	 * @param int                     $to_id     Page last member id (inclusive).
	 * @param string                  $type      bn.space_new_post or bn.announcement.
	 * @param int                     $cursor    Last member already emailed on this page.
	 * @return void
	 */
	public function async_space_post_emails( $post_id, $space_id = 0, $author_id = 0, $after_id = 0, $to_id = 0, $type = 'bn.space_new_post', $cursor = 0 ): void {
		// A job queued before 1.3.0 carries the old payload array with its recipient list.
		if ( is_array( $post_id ) ) {
			$legacy = $post_id;
			$this->send_space_post_emails(
				(int) ( $legacy['post_id'] ?? 0 ),
				(int) ( $legacy['space_id'] ?? 0 ),
				(int) ( $legacy['author_id'] ?? 0 ),
				(string) ( $legacy['type'] ?? 'bn.space_new_post' ),
				array_values( array_filter( array_map( 'intval', (array) ( $legacy['recipients'] ?? array() ) ) ) )
			);
			return;
		}

		$post_id   = (int) $post_id;
		$space_id  = (int) $space_id;
		$author_id = (int) $author_id;
		$type      = (string) $type;
		$cursor    = max( (int) $after_id, (int) $cursor );
		if ( 0 === $post_id || (int) $to_id <= $cursor ) {
			return;
		}

		// The page was at most one fan-out batch; read the whole remaining range.
		$limit      = max( 1000, $this->fanout_batch_size() );
		$recipients = 'bn.announcement' === $type
			? $this->announcement_page( $post_id, $space_id, $author_id, $cursor, $limit, (int) $to_id )['all_ids']
			: array_keys( $this->space_post_page( $post_id, $space_id, $author_id, $cursor, $limit, (int) $to_id )['recipients'] );
		$recipients = buddynext_service( 'notification_prefs' )->email_wanted_ids( $recipients, $type );

		$chunk = array_slice( $recipients, 0, 50 );
		if ( array() === $chunk ) {
			return;
		}
		$this->send_space_post_emails( $post_id, $space_id, $author_id, $type, $chunk );

		if ( count( $recipients ) > 50 && function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action(
				'buddynext_async_space_post_emails',
				array( $post_id, $space_id, $author_id, (int) $after_id, (int) $to_id, $type, (int) end( $chunk ) ),
				'buddynext'
			);
		}
	}

	/**
	 * Send the space-post (or announcement) email to a list of members.
	 *
	 * @param int    $post_id    Post ID.
	 * @param int    $space_id   Space ID (0 = site-wide announcement).
	 * @param int    $author_id  Author ID.
	 * @param string $type       Notification type.
	 * @param int[]  $member_ids Members to email.
	 * @return void
	 */
	private function send_space_post_emails( int $post_id, int $space_id, int $author_id, string $type, array $member_ids ): void {
		$sender = buddynext_service( 'email_sender' );
		if ( 0 === $post_id || array() === $member_ids || ! is_object( $sender ) || ! method_exists( $sender, 'send' ) ) {
			return;
		}

		// The email stage runs later than the bell; the post may be gone or held by now.
		if ( ! self::post_is_published( $post_id ) ) {
			return;
		}

		// The email says where and what: the space, the author and a short excerpt.
		// Without them the template's {{notification_message}} rendered empty.
		$space   = $space_id > 0 ? ( new \BuddyNext\Spaces\SpaceService() )->get( $space_id ) : null;
		$post    = buddynext_service( 'post_service' )->get( $post_id );
		$excerpt = buddynext_content_warning_label( (array) $post ) ?: buddynext_trim_words( buddynext_member_text( 'post', $post_id, (string) ( $post['content'] ?? '' ) ), 30 );
		// A site-wide announcement (space 0) belongs to the whole community.
		$names   = array(
			'author' => (string) get_the_author_meta( 'display_name', $author_id ),
			'space'  => $space_id > 0 ? (string) ( $space['name'] ?? '' ) : buddynext_site_name(),
		);
		$message = 'bn.announcement' === $type
			/* translators: 1: author name, 2: space name, 3: excerpt of the announcement. */
			? sprintf( __( '%1$s posted an announcement in %2$s: "%3$s"', 'buddynext' ), $names['author'], $names['space'], $excerpt )
			/* translators: 1: author name, 2: space name, 3: excerpt of the post. */
			: sprintf( __( '%1$s posted in %2$s: "%3$s"', 'buddynext' ), $names['author'], $names['space'], $excerpt );

		$data = array(
			'type'        => $type,
			'sender_id'   => $author_id,
			'object_type' => 'post',
			'object_id'   => $post_id,
			'message'     => $message,
			'space_name'  => $names['space'],
		);

		// One query loads every recipient's user object; send_now() reads each one (their address, name and locale).
		cache_users( array_map( 'intval', $member_ids ) );

		foreach ( $member_ids as $member_id ) {
			// $defer = false: already an async AS worker, so immediate emails send
			// inline here rather than spawning one sub-action per recipient.
			$sender->send( (int) $member_id, $type, $data, false );
		}
	}

	/**
	 * Whether a post is still live. Every background stage of a post's fan-out re-reads
	 * this, because the author or a moderator can delete or hold the post between the
	 * moment a job is queued and the moment it runs.
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	private static function post_is_published( int $post_id ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one primary-key read per page, and it must see the live row.
		return 'published' === $wpdb->get_var( $wpdb->prepare( "SELECT status FROM {$wpdb->prefix}bn_posts WHERE id = %d", $post_id ) );
	}

	/**
	 * Whether an author is hidden from members (hide-posts suspension or shadow
	 * ban), so a fan-out to a whole Space or site sends nothing.
	 *
	 * @param int $author_id Author.
	 * @return bool
	 */
	private function author_hidden( int $author_id ): bool {
		return buddynext_service( 'privacy' )->is_hidden_from( $author_id, 0 );
	}
}
