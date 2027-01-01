<?php // phpcs:disable WordPress.Files.FileName.NotHyphenatedLowercase,WordPress.Files.FileName.InvalidClassFileName -- PSR-4 naming used throughout this plugin.
/**
 * Comment service.
 *
 * Manages threaded comments on any object type stored in bn_comments. A
 * comment may have a parent_id to form reply threads. Only the author (or a
 * user with manage_options) may update or delete a comment.
 *
 * @package BuddyNext\Comments
 */

declare( strict_types=1 );

namespace BuddyNext\Comments;

use WP_Error;
use BuddyNext\Core\CacheService;
use BuddyNext\Core\RateLimiter;
use BuddyNext\Feed\PostService;
use BuddyNext\Moderation\InteractionGuard;
use BuddyNext\Moderation\ModerationService;
use BuddyNext\Moderation\SafeguardService;

/**
 * Handles comment CRUD and listing.
 */
class CommentService {

	/**
	 * Cache group.
	 */
	private const CACHE_GROUP = 'buddynext_comments';

	/**
	 * Cache TTL in seconds.
	 */
	private const CACHE_TTL = 300;

	/**
	 * Default comments per page.
	 */
	private const DEFAULT_LIMIT = 20;

	/**
	 * Seconds a post's preview comment is kept. Short: a reaction on a comment can move the winner
	 * without touching the thread's last_changed.
	 */
	private const PREVIEW_TTL = 60;

	/**
	 * Create a comment on an object.
	 *
	 * @param int         $user_id     Commenting user.
	 * @param string      $object_type Object type (e.g. 'post').
	 * @param int         $object_id   Object ID.
	 * @param string      $content     Comment text.
	 * @param int|null    $parent_id   Parent comment ID for replies, or null.
	 * @param string|null $created_at  Optional backdated UTC timestamp (importer
	 *                                 seam — see Core\Backdate). Clamped to now.
	 * @param string      $content_format 'html' when a programmatic writer sends markup: it is converted to
	 *                                 plain text once here. Member input is plain text and stays as typed.
	 * @return int|WP_Error Inserted comment ID or WP_Error.
	 */
	public function create( int $user_id, string $object_type, int $object_id, string $content, ?int $parent_id = null, ?string $created_at = null, string $content_format = '' ): int|WP_Error {
		$content = buddynext_incoming_member_text( $content, $content_format );

		if ( '' === $content ) {
			return new WP_Error( 'empty_content', __( 'Comment content cannot be empty.', 'buddynext' ) );
		}

		// Every comment is signed by a live account. The blog and Discussions mirrors call this
		// with the source's author id, which can name a member who has since been deleted.
		if ( $user_id <= 0 || false === get_userdata( $user_id ) ) {
			return new WP_Error( 'invalid_author', __( 'This account no longer exists.', 'buddynext' ), array( 'status' => 403 ) );
		}

		// Email-verification gate — an unverified member cannot comment until they
		// confirm their address (admins exempt; no-op when verification is off).
		if ( function_exists( 'buddynext_service' )
			&& ! buddynext_service( 'verification' )->is_verified( $user_id ) ) {
			return new WP_Error(
				'email_unverified',
				__( 'Please verify your email address before commenting. Check your inbox for the verification link, or request a new one from your account.', 'buddynext' ),
				array( 'status' => 403 )
			);
		}

		// Trust-&-Safety gate before any DB write. Refuses when the actor is
		// suspended (spec 09-moderation: "Suspend — locked out… cannot
		// post/comment/react"), and — for a post or comment target — when a block
		// exists between the actor and that object's author. Shared with the
		// reaction write path via InteractionGuard so the rule is enforced in one
		// place. For a reply, the comment being engaged with is the parent.
		$bn_guard_object_type = $object_type;
		$bn_guard_object_id   = $object_id;
		if ( null !== $parent_id && $parent_id > 0 ) {
			$bn_guard_object_type = 'comment';
			$bn_guard_object_id   = $parent_id;
		}
		$bn_interaction = InteractionGuard::check( $user_id, $bn_guard_object_type, $bn_guard_object_id );
		if ( is_wp_error( $bn_interaction ) ) {
			return $bn_interaction;
		}

		// Block-listed IPs cannot comment (same admin blocklist that gates posting).
		if ( buddynext_service( 'safeguard' )->ip_is_blocked( SafeguardService::client_ip() ) ) {
			return new WP_Error(
				'blocked_ip',
				__( 'Commenting from your network is not allowed.', 'buddynext' ),
				array( 'status' => 403 )
			);
		}

		// Per-minute rate limit (option buddynext_comment_rate_limit, default 30;
		// 0 disables) — comments had no API throttle, so a flood script could
		// create unlimited rows. Fixed per-minute bucket via the shared
		// RateLimiter: atomic incr under a persistent object cache (closes the
		// get-then-set race), transient fallback otherwise, and no wp_options
		// write storm at scale. The window can't slide open under steady traffic
		// the way a TTL-reset counter would.
		$bn_comment_rate_limit = (int) get_option( 'buddynext_comment_rate_limit', 30 );
		if ( $bn_comment_rate_limit > 0 && ! SafeguardService::is_bulk_import() ) {
			$bn_rate_bucket = 'bn_comment_rate_' . $user_id . '_' . (int) floor( time() / MINUTE_IN_SECONDS );
			if ( RateLimiter::hit( $bn_rate_bucket, 2 * MINUTE_IN_SECONDS ) > $bn_comment_rate_limit ) {
				return new WP_Error(
					'rate_limited',
					__( 'You are commenting too quickly. Please wait a moment.', 'buddynext' ),
					array( 'status' => 429 )
				);
			}
		}

		/**
		 * Filter comment data before it is written on create.
		 *
		 * Return modified data to transform the comment, or a WP_Error to reject it.
		 *
		 * @param array    $data       Comment data (content, object_type, object_id, parent_id).
		 * @param int      $user_id    Author user ID.
		 * @param int|null $comment_id Null on create.
		 */
		$filtered = apply_filters(
			'buddynext_comment_before_save',
			array(
				'content'     => $content,
				'object_type' => $object_type,
				'object_id'   => $object_id,
				'parent_id'   => $parent_id,
			),
			$user_id,
			null
		);
		if ( is_wp_error( $filtered ) ) {
			return $filtered;
		}
		$content     = buddynext_clean_member_text( (string) ( $filtered['content'] ?? $content ) );
		$object_type = (string) ( $filtered['object_type'] ?? $object_type );
		$object_id   = (int) ( $filtered['object_id'] ?? $object_id );
		$parent_id   = isset( $filtered['parent_id'] ) ? (int) $filtered['parent_id'] : null;
		if ( '' === $content ) {
			return new WP_Error( 'empty_content', __( 'Comment content cannot be empty.', 'buddynext' ) );
		}

		global $wpdb;

		// Validate the reply parent and enforce the thread-depth cap. create()
		// previously accepted any parent_id without checking it existed, matched
		// this object, or was not soft-deleted (orphan rows that never render),
		// and ignored MAX_REPLY_DEPTH entirely (only list() folded the display).
		if ( null !== $parent_id && $parent_id > 0 ) {
			// Enum-check the reply's OWN (object_type, object_id). InteractionGuard
			// runs its checks against the parent — ('comment', $parent_id) — so on a
			// reply the caller-supplied target never reaches the closed enum. Without
			// this, a bogus object_type or a deleted root object rode in on the reply
			// path; and because the parent-match check below requires the reply's type
			// to equal the parent's, a surviving legacy object_type='bogus' comment
			// was still a valid reply parent, so the junk subtree could keep growing.
			// Validating the reply's own type here makes 'bogus' fail with 422, which
			// closes that growth path without a data-cleanup migration.
			$bn_reply_allowed = \BuddyNext\Moderation\InteractionGuard::allowed_object_types();
			$bn_reply_valid   = buddynext_validate_object_target( $object_type, $object_id, $bn_reply_allowed );
			if ( is_wp_error( $bn_reply_valid ) ) {
				return $bn_reply_valid;
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$bn_parent = $wpdb->get_row( $wpdb->prepare( "SELECT parent_id, object_type, object_id, is_deleted FROM {$wpdb->prefix}bn_comments WHERE id = %d", $parent_id ), ARRAY_A );
			if ( null === $bn_parent
				|| 1 === (int) $bn_parent['is_deleted']
				|| (string) $bn_parent['object_type'] !== $object_type
				|| (int) $bn_parent['object_id'] !== $object_id
			) {
				return new WP_Error( 'invalid_parent', __( 'The comment you are replying to is not available.', 'buddynext' ), array( 'status' => 400 ) );
			}

			// Walk the ancestor chain to get the parent's depth (1-indexed). A
			// reply sits one level below, so reject when the parent is already at
			// the cap. The loop bound also guards against a malformed cycle.
			$bn_depth  = 1;
			$bn_cursor = (int) ( $bn_parent['parent_id'] ?? 0 );
			while ( $bn_cursor > 0 && $bn_depth < self::MAX_REPLY_DEPTH + 2 ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$bn_cursor = (int) $wpdb->get_var( $wpdb->prepare( "SELECT parent_id FROM {$wpdb->prefix}bn_comments WHERE id = %d", $bn_cursor ) );
				++$bn_depth;
			}
			if ( $bn_depth >= self::MAX_REPLY_DEPTH ) {
				return new WP_Error( 'reply_too_deep', __( 'This thread has reached its maximum reply depth.', 'buddynext' ), array( 'status' => 400 ) );
			}
		}

		// A comment inherits its post's space; an archived space is read-only.
		$bn_post_space = 0;
		if ( 'post' === $object_type ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$bn_post_row = $wpdb->get_row( $wpdb->prepare( "SELECT space_id FROM {$wpdb->prefix}bn_posts WHERE id = %d", $object_id ), ARRAY_A );

			// Post-exists guard: a deleted/nonexistent post returns no row, which
			// previously fell through with space_id 0 and inserted an orphan
			// comment against a post that can never render. Reject it.
			if ( null === $bn_post_row ) {
				return new WP_Error(
					'post_not_found',
					__( 'You cannot comment on a post that no longer exists.', 'buddynext' ),
					array( 'status' => 404 )
				);
			}

			$bn_post_space = (int) $bn_post_row['space_id'];
		}

		// Scan the comment body for banned words (and Pro keyword/ML blocklists via
		// the buddynext_safeguard_check filter), with the post's Space so that Space's
		// own banned words apply too. Posts run the full safeguard suite; comments
		// previously ran none of it, so banned words slipped through.
		$bn_comment_scan = buddynext_service( 'safeguard' )->check_content( $content, '', $user_id, $bn_post_space, 'create', 'comment' );
		$bn_flag_reason  = '';

		// A flag publishes and reports; only a hard block rejects. This branch used
		// to return the WP_Error unconditionally, so a severity=flag rule refused
		// the comment outright — pre-approval by another name, and inconsistent with
		// posts, which published the same content and filed a report.
		if ( SafeguardService::is_flag_verdict( $bn_comment_scan ) ) {
			$bn_flag_reason = SafeguardService::flag_reason( $bn_comment_scan );
		} elseif ( is_wp_error( $bn_comment_scan ) ) {
			return $bn_comment_scan;
		}

		$bn_stamp = \BuddyNext\Core\Backdate::resolve( $created_at );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->insert(
			$wpdb->prefix . 'bn_comments',
			array(
				'user_id'     => $user_id,
				'object_type' => sanitize_key( $object_type ),
				'object_id'   => $object_id,
				'parent_id'   => $parent_id,
				'content'     => $content,
				// Store in UTC instead of relying on the column's local-time
				// DEFAULT CURRENT_TIMESTAMP, so relative times render correctly
				// regardless of the MySQL/PHP timezone (see buddynext_time_ago()).
				// Backdate::resolve() returns now unless a valid past timestamp
				// was supplied (importer seam).
				'created_at'  => $bn_stamp,
				'updated_at'  => $bn_stamp,
			),
			array( '%d', '%s', '%d', '%d', '%s', '%s', '%s' )
		);

		$comment_id = (int) $wpdb->insert_id;

		// Auto-moderation flag: the comment is live, and a system report puts it in
		// the moderation queue for review after the fact.
		if ( '' !== $bn_flag_reason ) {
			ModerationService::auto_flag( 'comment', $comment_id, $bn_flag_reason, $bn_post_space, SafeguardService::report_reason( $bn_comment_scan ) );
		}

		$this->bust_cache( $object_type, $object_id );

		if ( 'post' === $object_type ) {
			buddynext_service( 'post_service' )->increment_counter( $object_id, 'comment_count', $bn_stamp );
		}

		/**
		 * Fires after a new comment is created.
		 *
		 * @param int    $comment_id  New comment ID.
		 * @param string $object_type Object type ('post', 'media', etc.).
		 * @param int    $object_id   Object ID the comment was created on.
		 * @param int    $user_id     Commenting user.
		 */
		do_action( 'buddynext_comment_created', $comment_id, $object_type, $object_id, $user_id );

		// Notify members @mentioned in the comment. For a comment the deep link is
		// the post it is on, so the bn.mention listener (object_id = post id)
		// resolves with no signature change. One seam with posts: PostService.
		if ( 'post' === $object_type ) {
			buddynext_service( 'post_service' )->notify_mentions( $user_id, $object_id, $content );
		}

		if ( 'post' === $object_type ) {
			$author_id = buddynext_service( 'post_service' )->get_author_id( $object_id );

			if ( $author_id > 0 && $author_id !== $user_id ) {
				/**
				 * Fires from the post author's perspective when their post
				 * receives a comment from someone else. Recipient-side
				 * mirror of `buddynext_comment_created` so gamification
				 * plugins can award the post author for engagement received.
				 *
				 * @param int $comment_id    New comment ID.
				 * @param int $post_id       Post that received the comment.
				 * @param int $author_id     Post author (recipient).
				 * @param int $commenter_id  User who commented (actor).
				 */
				do_action( 'buddynext_post_comment_received', $comment_id, $object_id, $author_id, $user_id );
			}
		}

		return $comment_id;
	}

	/**
	 * Return a single comment by ID.
	 *
	 * @param int $comment_id Comment ID.
	 * @return array|null Null if not found.
	 */
	public function get( int $comment_id ): ?array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$wpdb->prefix}bn_comments WHERE id = %d",
				$comment_id
			),
			ARRAY_A
		);

		return null !== $row ? $this->hydrate( $row ) : null;
	}

	/**
	 * Store the paired Jetonomy reply id on a synced comment (feed↔forum sync map).
	 *
	 * The reciprocal id lives on the comment row so edit/delete propagation can
	 * resolve the pair in both directions without a separate table — forward via
	 * get_sync_reply_id(), reverse via find_by_sync_reply_id(). Written by
	 * JetonomyBridge at creation time in both sync directions.
	 *
	 * @param int $comment_id BuddyNext comment id.
	 * @param int $reply_id   Paired Jetonomy reply id (must be > 0).
	 * @return void
	 */
	public function set_sync_reply_id( int $comment_id, int $reply_id ): void {
		if ( $comment_id <= 0 || $reply_id <= 0 ) {
			return;
		}
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update(
			"{$wpdb->prefix}bn_comments",
			array(
				'sync_reply_id' => $reply_id,
				'updated_at'    => current_time( 'mysql', true ),
			),
			array( 'id' => $comment_id ),
			array( '%d', '%s' ),
			array( '%d' )
		);
	}

	/**
	 * Read the paired Jetonomy reply id for a comment (0 when unsynced).
	 *
	 * Readable even after a soft delete (is_deleted = 1) — the row persists — so
	 * delete propagation can still resolve the pair.
	 *
	 * @param int    $comment_id BuddyNext comment id.
	 * @param string $card_type  Card type the comment sits on ('discussion' for the forum), or '' for any.
	 * @return int
	 */
	public function get_sync_reply_id( int $comment_id, string $card_type = '' ): int {
		if ( $comment_id <= 0 ) {
			return 0;
		}
		global $wpdb;
		// bn_comments.sync_reply_id holds a Jetonomy reply id on a discussion card and a WordPress comment id on an
		// article card, and the two id ranges overlap. A caller that means one kind names the card type.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		if ( '' !== $card_type ) {
			return (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT c.sync_reply_id FROM {$wpdb->prefix}bn_comments c
					  INNER JOIN {$wpdb->prefix}bn_posts p ON c.object_type = 'post' AND p.id = c.object_id
					  WHERE c.id = %d AND p.type = %s",
					$comment_id,
					$card_type
				)
			);
		}
		return (int) $wpdb->get_var(
			$wpdb->prepare( "SELECT sync_reply_id FROM {$wpdb->prefix}bn_comments WHERE id = %d", $comment_id )
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	}

	/**
	 * Reverse-resolve the comment paired with a Jetonomy reply (feed↔forum sync map).
	 *
	 * @param int    $reply_id  Jetonomy reply id.
	 * @param string $card_type Card type the comment sits on ('discussion' for the forum), or '' for any.
	 * @return array<string,mixed>|null Hydrated comment, or null when none is paired.
	 */
	public function find_by_sync_reply_id( int $reply_id, string $card_type = '' ): ?array {
		if ( $reply_id <= 0 ) {
			return null;
		}
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		if ( '' !== $card_type ) {
			$row = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT c.* FROM {$wpdb->prefix}bn_comments c
					  INNER JOIN {$wpdb->prefix}bn_posts p ON c.object_type = 'post' AND p.id = c.object_id
					  WHERE c.sync_reply_id = %d AND p.type = %s LIMIT 1",
					$reply_id,
					$card_type
				),
				ARRAY_A
			);
		} else {
			$row = $wpdb->get_row(
				$wpdb->prepare( "SELECT * FROM {$wpdb->prefix}bn_comments WHERE sync_reply_id = %d LIMIT 1", $reply_id ),
				ARRAY_A
			);
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return null !== $row ? $this->hydrate( $row ) : null;
	}

	/**
	 * Update a comment's content.
	 *
	 * @param int    $comment_id Comment to update.
	 * @param int    $user_id    User requesting the update.
	 * @param string $content    New content.
	 * @param string $content_format 'html' when a programmatic writer sends markup (converted once); member input stays as typed.
	 * @return true|WP_Error
	 */
	public function update( int $comment_id, int $user_id, string $content, string $content_format = '' ): bool|WP_Error {
		$comment = $this->get( $comment_id );

		if ( null === $comment ) {
			return new WP_Error( 'not_found', __( 'Comment not found.', 'buddynext' ), array( 'status' => 404 ) );
		}

		// get() does not filter soft-deleted rows, so guard here: a tombstoned
		// comment must never be rewritten (the list anonymises the display, but
		// without this the new content is still stored on the deleted row).
		if ( ! empty( $comment['is_deleted'] ) ) {
			return new WP_Error( 'comment_deleted', __( 'This comment has been deleted and can no longer be edited.', 'buddynext' ), array( 'status' => 403 ) );
		}

		if ( $comment['user_id'] !== $user_id && ! $this->may_edit_others( $comment_id, $user_id ) ) {
			return new WP_Error( 'forbidden', __( 'You cannot edit this comment.', 'buddynext' ), array( 'status' => 403 ) );
		}

		$content = buddynext_incoming_member_text( $content, $content_format );

		if ( '' === $content ) {
			return new WP_Error( 'empty_content', __( 'Comment content cannot be empty.', 'buddynext' ), array( 'status' => 400 ) );
		}

		/**
		 * Filter comment data before it is written on update.
		 *
		 * Return modified data to transform the edit, or a WP_Error to reject it.
		 *
		 * @param array    $data       Comment data (content).
		 * @param int      $user_id    User performing the update.
		 * @param int|null $comment_id Comment being updated.
		 */
		$filtered = apply_filters( 'buddynext_comment_before_save', array( 'content' => $content ), $user_id, $comment_id );
		if ( is_wp_error( $filtered ) ) {
			return $filtered;
		}
		$content = buddynext_clean_member_text( (string) ( $filtered['content'] ?? $content ) );
		if ( '' === $content ) {
			return new WP_Error( 'empty_content', __( 'Comment content cannot be empty.', 'buddynext' ), array( 'status' => 400 ) );
		}

		// Saving the same text is not an edit: no "(edited)" marker, no event.
		if ( buddynext_member_text( 'comment', $comment_id, (string) $comment['content'] ) === $content ) {
			return true;
		}

		// Re-scan on edit — a banned word (or a Pro keyword/ML blocklist hit) must
		// not slip in via an edit any more than on create. Mirror create(): a hard
		// block rejects the edit, a flag verdict is allowed through (reactive
		// moderation reports it rather than pre-blocking).
		$bn_edit_space = 'post' === (string) $comment['object_type'] ? $this->post_space_id( (int) $comment['object_id'] ) : 0;
		$bn_edit_scan  = buddynext_service( 'safeguard' )->check_content( $content, '', $user_id, $bn_edit_space, 'edit', 'comment' );
		if ( ! SafeguardService::is_flag_verdict( $bn_edit_scan ) && is_wp_error( $bn_edit_scan ) ) {
			return $bn_edit_scan;
		}

		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update(
			$wpdb->prefix . 'bn_comments',
			array(
				'content'    => buddynext_member_text_for_storage( 'comment', $comment_id, $content ),
				'is_edited'  => 1,
				'updated_at' => current_time( 'mysql', true ),
			),
			array( 'id' => $comment_id ),
			array( '%s', '%d', '%s' ),
			array( '%d' )
		);

		$this->bust_cache( $comment['object_type'], (int) $comment['object_id'] );

		if ( SafeguardService::is_flag_verdict( $bn_edit_scan ) ) {
			ModerationService::auto_flag( 'comment', $comment_id, SafeguardService::flag_reason( $bn_edit_scan ), $bn_edit_space, SafeguardService::report_reason( $bn_edit_scan ) );
		}

		// An edit that adds an @mention tells that member, as create() would have.
		// Author edits only: a moderator's redaction must not notify in their name.
		if ( 'post' === $comment['object_type'] && (int) $comment['user_id'] === $user_id ) {
			buddynext_service( 'post_service' )->notify_mentions( $user_id, (int) $comment['object_id'], $content, (string) $comment['content'] );
		}

		/**
		 * Fires after a comment is updated.
		 *
		 * @param int $comment_id Updated comment ID.
		 * @param int $user_id    User who updated the comment.
		 */
		do_action( 'buddynext_comment_updated', $comment_id, $user_id );

		return true;
	}

	/**
	 * Whether a user may edit another member's comment.
	 *
	 * The comment's post decides, through PostService::may_edit_others(): a
	 * delegated editor may only rewrite a comment on a post they can read. A
	 * comment on an object with no owning post keeps the plain capability.
	 *
	 * @param int $comment_id Comment ID.
	 * @param int $user_id    Acting user ID.
	 * @return bool
	 */
	private function may_edit_others( int $comment_id, int $user_id ): bool {
		$posts   = function_exists( 'buddynext_service' ) ? buddynext_service( 'post_service' ) : null;
		$post_id = $posts instanceof \BuddyNext\Feed\PostService ? $posts->resolve_post_id( 'comment', $comment_id ) : 0;
		if ( $post_id > 0 ) {
			return $posts->may_edit_others( $post_id, $user_id );
		}
		return buddynext_can( $user_id, 'buddynext-feed/edit-any-post' );
	}

	/**
	 * Delete a comment.
	 *
	 * @param int $comment_id Comment to delete.
	 * @param int $user_id    User requesting the deletion.
	 * @return true|WP_Error
	 */
	public function delete( int $comment_id, int $user_id ): bool|WP_Error {
		$refusal = $this->delete_refusal( $comment_id, $user_id );
		if ( null !== $refusal ) {
			return $refusal;
		}

		$this->soft_delete( $comment_id, $user_id );

		return true;
	}

	/**
	 * Whether a member may delete a comment: its author, "Delete anyone's post", or whoever runs its space.
	 *
	 * The delete itself and the can_delete flag every thread carries ask here, as PostService::may_delete() is asked for posts.
	 *
	 * @since 1.3.6
	 *
	 * @param array<string,mixed> $comment  Comment row (`user_id`).
	 * @param int                 $user_id  Acting member.
	 * @param int                 $space_id Space of the post it is on, or 0; see space_of().
	 * @return bool
	 */
	public static function may_delete( array $comment, int $user_id, int $space_id ): bool {
		return $user_id > 0
			&& ( (int) ( $comment['user_id'] ?? 0 ) === $user_id
				|| buddynext_can( $user_id, 'buddynext-feed/delete-any-post' )
				|| buddynext_service( 'privacy' )->runs_space( $user_id, $space_id ) );
	}

	/**
	 * The space a commented object sits in, or 0.
	 *
	 * @since 1.3.6
	 *
	 * @param string $object_type Object type.
	 * @param int    $object_id   Object id.
	 * @return int
	 */
	public function space_of( string $object_type, int $object_id ): int {
		$posts = buddynext_service( 'post_service' );
		return (int) ( $posts->get( $posts->resolve_post_id( $object_type, $object_id ) )['space_id'] ?? 0 );
	}

	/**
	 * Why a member may not delete a comment, or null when they may.
	 *
	 * The one answer for the delete: delete() returns it, and the DELETE route
	 * asks it as its permission_callback so an app is told "permitted" only when
	 * the delete would not be refused. The rule is may_delete().
	 *
	 * @since 1.3.1
	 *
	 * @param int $comment_id Comment to delete.
	 * @param int $user_id    Acting member.
	 * @return WP_Error|null A 404 when the comment is missing, a 403 when it is not theirs.
	 */
	public function delete_refusal( int $comment_id, int $user_id ): ?WP_Error {
		$comment = $this->get( $comment_id );

		if ( null === $comment ) {
			return new WP_Error( 'not_found', __( 'Comment not found.', 'buddynext' ), array( 'status' => 404 ) );
		}

		if ( ! self::may_delete( $comment, $user_id, $this->space_of( (string) $comment['object_type'], (int) $comment['object_id'] ) ) ) {
			return new WP_Error( 'forbidden', __( 'You cannot delete this comment.', 'buddynext' ), array( 'status' => 403 ) );
		}

		return null;
	}

	/**
	 * Take a comment down: the one path for every remover (author, admin, moderator).
	 *
	 * Blanks the content and marks it deleted so the thread keeps its shape, clears
	 * the thread cache and a pin on it, recounts the parent post, and fires
	 * buddynext_comment_deleted so search, streaks, feed caches, notifications and
	 * the forum mirror clean up. The caller has already decided the actor may do it.
	 * Idempotent: an already-deleted comment changes nothing and fires nothing.
	 *
	 * @param int $comment_id Comment to take down.
	 * @param int $actor_id   User who removed it (0 = automated).
	 * @return bool True when the comment exists and is now deleted.
	 */
	public function soft_delete( int $comment_id, int $actor_id ): bool {
		$comment = $this->get( $comment_id );
		if ( null === $comment ) {
			return false;
		}
		if ( ! empty( $comment['is_deleted'] ) ) {
			return true;
		}

		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update(
			$wpdb->prefix . 'bn_comments',
			array(
				'is_deleted' => 1,
				'content'    => '',
				'updated_at' => current_time( 'mysql', true ),
			),
			array( 'id' => $comment_id ),
			array( '%d', '%s', '%s' ),
			array( '%d' )
		);

		// A soft-deleted comment must not survive as a "[deleted]" tombstone promoted
		// to the top of the thread; an in-flow deleted comment keeps its tombstone.
		$pin_key = 'bn_pinned_comment_' . sanitize_key( (string) $comment['object_type'] ) . '_' . (int) $comment['object_id'];
		if ( (int) get_option( $pin_key, 0 ) === $comment_id ) {
			delete_option( $pin_key );
		}

		$this->after_visibility_change( $comment );

		/**
		 * Fires after a comment is deleted.
		 *
		 * @param int $comment_id Deleted comment ID.
		 * @param int $user_id    User who deleted the comment.
		 */
		do_action( 'buddynext_comment_deleted', $comment_id, $actor_id );

		return true;
	}

	/**
	 * Hide or unhide a comment ("Under review"), the moderation auto-hide state.
	 *
	 * Never touches a deleted comment, so clearing reports can not revive a
	 * takedown. The caller fires its own moderation hook on a real change.
	 *
	 * @param int  $comment_id Comment to change.
	 * @param bool $hidden     True to hide, false to unhide.
	 * @return bool True when the comment's state actually changed.
	 */
	public function set_hidden( int $comment_id, bool $hidden ): bool {
		$comment = $this->get( $comment_id );
		if ( null === $comment || ! empty( $comment['is_deleted'] ) ) {
			return false;
		}

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$changed = (int) $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->prefix}bn_comments SET is_hidden = %d, updated_at = UTC_TIMESTAMP() WHERE id = %d AND is_hidden = %d AND is_deleted = 0",
				$hidden ? 1 : 0,
				$comment_id,
				$hidden ? 0 : 1
			)
		);
		if ( $changed < 1 ) {
			return false;
		}

		$this->after_visibility_change( $comment );

		return true;
	}

	/**
	 * Refresh what a comment's visibility feeds: the thread list cache and the
	 * parent post's public comment count (live, unhidden comments only).
	 *
	 * @param array<string,mixed> $comment Comment row as it was before the change.
	 * @return void
	 */
	private function after_visibility_change( array $comment ): void {
		$this->bust_cache( (string) $comment['object_type'], (int) $comment['object_id'] );
		if ( 'post' === $comment['object_type'] ) {
			buddynext_service( 'counters' )->recount_post_comments( (int) $comment['object_id'] );
		}
	}

	/**
	 * Undo delete(): bring a soft-deleted comment back with the given content.
	 *
	 * Same id, date, thread position and reactions. Used when the forum reply a
	 * comment mirrors is restored or approved again. Fires no created hook, so
	 * nobody is notified a second time.
	 *
	 * @param int    $comment_id     Soft-deleted comment.
	 * @param string $content        Content to restore (delete() blanks it).
	 * @param string $content_format 'html' when a programmatic writer sends markup (converted once); member input stays as typed.
	 * @return bool True when the comment was restored.
	 */
	public function restore( int $comment_id, string $content, string $content_format = '' ): bool {
		$comment = $this->get( $comment_id );
		$content = buddynext_incoming_member_text( $content, $content_format );
		if ( null === $comment || empty( $comment['is_deleted'] ) || '' === $content ) {
			return false;
		}

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update(
			$wpdb->prefix . 'bn_comments',
			array(
				'is_deleted' => 0,
				'content'    => buddynext_member_text_for_storage( 'comment', $comment_id, $content ),
				'updated_at' => current_time( 'mysql', true ),
			),
			array( 'id' => $comment_id ),
			array( '%d', '%s', '%s' ),
			array( '%d' )
		);

		$this->bust_cache( $comment['object_type'], (int) $comment['object_id'] );
		if ( 'post' === $comment['object_type'] ) {
			buddynext_service( 'post_service' )->increment_counter( (int) $comment['object_id'], 'comment_count' );
		}

		return true;
	}

	/**
	 * Follow an edit made on the comment this one mirrors (a photo comment edited in the viewer).
	 *
	 * The writer's edit was allowed and checked where it was made, so nothing is asked again here.
	 *
	 * @since 1.3.6
	 *
	 * @param int    $comment_id     The mirror.
	 * @param string $content        New text.
	 * @param string $content_format 'html' when it comes as markup.
	 * @return bool True when the text changed.
	 */
	public function mirror_edit( int $comment_id, string $content, string $content_format = '' ): bool {
		$comment = $this->get( $comment_id );
		$content = buddynext_incoming_member_text( $content, $content_format );
		if ( null === $comment || ! empty( $comment['is_deleted'] ) || '' === $content
			|| buddynext_member_text( 'comment', $comment_id, (string) $comment['content'] ) === $content ) {
			return false;
		}

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update(
			$wpdb->prefix . 'bn_comments',
			array(
				'content'    => buddynext_member_text_for_storage( 'comment', $comment_id, $content ),
				'is_edited'  => 1,
				'updated_at' => current_time( 'mysql', true ),
			),
			array( 'id' => $comment_id ),
			array( '%s', '%d', '%s' ),
			array( '%d' )
		);
		$this->bust_cache( $comment['object_type'], (int) $comment['object_id'] );

		/** This action is documented in update(). */
		do_action( 'buddynext_comment_updated', $comment_id, (int) $comment['user_id'] );

		return true;
	}

	/**
	 * Edit a comment's content (spec-named alias for update()).
	 *
	 * @param int    $comment_id Comment to edit.
	 * @param int    $user_id    User requesting the edit.
	 * @param string $content    New content.
	 * @return bool True on success, false on failure.
	 */
	public function edit( int $comment_id, int $user_id, string $content ): bool {
		$result = $this->update( $comment_id, $user_id, $content );
		return ! is_wp_error( $result );
	}

	/**
	 * Pin a comment to the top of the thread.
	 *
	 * Only space moderators and admins may pin comments. This stores the
	 * pinned comment ID as a meta option on the parent object so it can be
	 * surfaced first in the list. The pin is stored per-object to allow
	 * unpinning by setting the value to null.
	 *
	 * @param int $comment_id Comment to pin.
	 * @param int $user_id    User requesting the pin (must be mod or admin).
	 * @return bool True if pinned, false if user lacks permission or comment not found.
	 */
	public function pin( int $comment_id, int $user_id ): bool {
		$comment = $this->get( $comment_id );

		if ( null === $comment ) {
			return false;
		}

		// Only a TOP-LEVEL comment can be pinned.
		//
		// Pinning promotes a comment to the top of the thread. Applied to a reply
		// that already lives three levels down, it promoted the reply into a
		// top-level slot AND left it in its real position under its parent, so the
		// same reply - and its own children - rendered twice on the page.
		//
		// The fix is the rule, not a de-duplicating pass over the tree: a reply is
		// only meaningful underneath the comment it answers, so lifting one out of
		// its chain never made sense. YouTube, Facebook and LinkedIn all restrict
		// pinning to top-level comments for the same reason.
		if ( ! empty( $comment['parent_id'] ) ) {
			return false;
		}

		if ( ! $this->can_pin_comment( $user_id, (string) $comment['object_type'], (int) $comment['object_id'] ) ) {
			return false;
		}

		$meta_key = 'bn_pinned_comment_' . sanitize_key( $comment['object_type'] ) . '_' . (int) $comment['object_id'];

		update_option( $meta_key, $comment_id, false );

		return true;
	}

	/**
	 * Whether a user may pin/unpin comments on an object.
	 *
	 * Site admins always may. A comment on a post inherits the post's space, so a
	 * moderator of that space may pin its comments too — the docs promised this but
	 * only manage_options passed before.
	 *
	 * @param int    $user_id     User to check.
	 * @param string $object_type Object type the comment hangs on (e.g. 'post').
	 * @param int    $object_id   Object ID.
	 * @return bool
	 */
	public function can_pin_comment( int $user_id, string $object_type, int $object_id ): bool {
		if ( $user_id <= 0 ) {
			return false;
		}
		if ( user_can( $user_id, 'manage_options' ) ) {
			return true;
		}

		if ( 'post' === $object_type && $object_id > 0 && function_exists( 'buddynext_service' ) ) {
			$space_id = $this->post_space_id( $object_id );
			if ( $space_id > 0 ) {
				return (bool) buddynext_service( 'permissions' )->can(
					$user_id,
					'buddynext-moderate-space',
					array( 'space_id' => $space_id )
				);
			}
		}

		return false;
	}

	/**
	 * Unpin a comment, if it is the one pinned on its object.
	 *
	 * An object has one pin slot. A moderator looking at a stale page can press Unpin on a
	 * comment someone has since replaced; that must not take down the comment pinned now.
	 *
	 * @param int $comment_id Comment to unpin.
	 * @param int $user_id    User requesting the unpin (must be mod or admin).
	 * @return bool True when the comment is no longer pinned, false if not found or user lacks permission.
	 */
	public function unpin( int $comment_id, int $user_id ): bool {
		$comment = $this->get( $comment_id );

		if ( null === $comment || ! $this->can_pin_comment( $user_id, (string) $comment['object_type'], (int) $comment['object_id'] ) ) {
			return false;
		}

		$meta_key = 'bn_pinned_comment_' . sanitize_key( $comment['object_type'] ) . '_' . (int) $comment['object_id'];

		if ( (int) get_option( $meta_key, 0 ) === $comment_id ) {
			delete_option( $meta_key );
		}

		return true;
	}

	/**
	 * Maximum reply depth in the threaded view. Replies deeper than this
	 * are still stored in the DB at their natural parent_id but are
	 * rendered at the cap level (Discord-style fold-back) so the indent
	 * never gets unreadably narrow. Mirrors COMMENT_MAX_DEPTH in
	 * assets/js/feed/store.js.
	 */
	public const MAX_REPLY_DEPTH = 5;

	/**
	 * Return an N-deep tree of comments for an object.
	 *
	 * Top-level comments are paginated as before. All non-deleted
	 * descendants for the object are fetched in a single query and
	 * attached recursively up to MAX_REPLY_DEPTH. Replies beyond the
	 * cap are flattened back onto their deepest visible ancestor.
	 * The pinned comment (if any) is prepended to the top-level list.
	 *
	 * Restrict gate: when the object_type is 'post', any commenter the
	 * post-owner has restricted is hidden from every viewer except
	 * themselves (so they don't realise they're restricted) and the
	 * owner (who can still moderate).
	 *
	 * @param string $object_type Object type.
	 * @param int    $object_id   Object ID.
	 * @param array  $args        Optional: per_page (int), page (int), viewer_id (int).
	 * @return array{items: array[], total: int} Items have a `replies` key (array of nested children).
	 */
	public function list( string $object_type, int $object_id, array $args = array() ): array {
		$per_page  = min( (int) ( $args['per_page'] ?? self::DEFAULT_LIMIT ), 50 );
		$page      = max( 1, (int) ( $args['page'] ?? 1 ) );
		$viewer_id = (int) ( $args['viewer_id'] ?? get_current_user_id() );

		// Resolve restrict gate inputs once. For 'post' threads the post
		// author is the gating user; for other object types this is a
		// no-op (restrict is a per-owner setting).
		$restricted_ids = array();
		$post_owner_id  = 0;
		if ( 'post' === $object_type && function_exists( 'buddynext_service' ) ) {
			global $wpdb;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$post_owner_id = (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT user_id FROM {$wpdb->prefix}bn_posts WHERE id = %d",
					$object_id
				)
			);
			if ( $post_owner_id > 0 ) {
				$restricted_ids = buddynext_service( 'blocks' )->restricted_users( $post_owner_id );
			}
		}
		$is_owner = $viewer_id > 0 && $viewer_id === $post_owner_id;
		$is_admin = \BuddyNext\Spaces\SpaceVisibility::is_site_admin( $viewer_id );

		// Who may SEE a hidden ("Under review") comment: its own author (handled
		// per-row below) and moderators. "Moderator" here is the same scope the
		// report queue uses — a site-wide community moderator/admin anywhere, or a
		// space owner/moderator within their own space — resolved once for the thread
		// from the post's space. Everyone else never receives a hidden comment; the
		// author-visible label and the moderator Restore/Delete are added at the
		// controller. Post owner is NOT automatically a comment moderator: owning the
		// post you were commented on does not grant moderation of the commenters.
		$can_moderate_hidden = false;
		$post_space_id       = 0;
		if ( $viewer_id > 0 && 'post' === $object_type && function_exists( 'buddynext_service' ) ) {
			$post_space_id       = $this->post_space_id( $object_id );
			$can_moderate_hidden = (bool) buddynext_service( 'moderation' )->can_moderate_space_content( $viewer_id, $post_space_id );
		}

		// Comments by a member hidden from the viewer (a block either way, or the
		// author's hide-posts suspension or shadow ban) and by a member the post owner
		// restricted (unless the viewer is the owner or an admin) are left out, at
		// every depth. PrivacyService decides, so staff and the author see them. The
		// list is loaded once, in one batch, never per comment.
		//
		// Writes are not this rule: InteractionGuard refuses engaging with a
		// blocker's own post or comment; commenting on a third party's post is fine.
		$hidden_map = array_flip( buddynext_service( 'privacy' )->hidden_member_ids( $viewer_id, null, $post_space_id ) );
		if ( ! empty( $restricted_ids ) && ! $is_owner && ! $is_admin ) {
			$hidden_map += array_flip( array_map( 'intval', $restricted_ids ) );
		}
		unset( $hidden_map[ $viewer_id ] ); // Never hide a comment from its own author.

		/**
		 * Whether a hidden comment must be dropped for this viewer. Never hides a
		 * comment from its own author, or from a moderator (who sees it labelled).
		 *
		 * @param array<string,mixed> $comment Hydrated comment row.
		 * @return bool
		 */
		$hide_under_review = static function ( array $comment ) use ( $viewer_id, $can_moderate_hidden ): bool {
			// A deleted comment shows no text, only the placeholder; keeping it visible keeps its
			// replies visible. The hold itself stays on the row, so a restore is still held.
			if ( empty( $comment['is_hidden'] ) || ! empty( $comment['is_deleted'] ) ) {
				return false;
			}
			if ( $viewer_id > 0 && (int) ( $comment['user_id'] ?? 0 ) === $viewer_id ) {
				return false;
			}
			return ! $can_moderate_hidden;
		};

		$should_hide = static fn( int $author_id ): bool => isset( $hidden_map[ $author_id ] );

		// One root's thread instead of a page, through the same rules.
		$root_id = (int) ( $args['root_id'] ?? 0 );
		if ( $root_id > 0 ) {
			$root   = $this->get( $root_id );
			$keep   = null !== $root && $object_type === (string) $root['object_type'] && $object_id === (int) $root['object_id'] && empty( $root['parent_id'] )
				&& ! $should_hide( (int) $root['user_id'] ) && ! $hide_under_review( $root );
			$result = array(
				'items' => $keep ? array( $root ) : array(),
				'total' => 1,
			);
		} else {
			// The page is cut in SQL by these same rules, so its total, its rows and the
			// "View more comments (N)" count agree. Filtering after the LIMIT left pages
			// short and the count high.
			$result = $this->list_for_object(
				$object_type,
				$object_id,
				$per_page,
				$page,
				array(
					'exclude' => array_keys( $hidden_map ),
					'review'  => $can_moderate_hidden ? null : $viewer_id,
				)
			);
		}

		// Always present, so the response shape does not change depending on whether the thread
		// happens to be empty.
		$result['replies_truncated'] = false;

		if ( empty( $result['items'] ) ) {
			return $result;
		}

		// Fetch ONLY the descendants of the roots actually being rendered, level by level, and
		// stop at a hard ceiling.
		//
		// This used to be a single object-wide query:
		//
		// SELECT * FROM bn_comments
		// WHERE object_type = %s AND object_id = %d AND parent_id IS NOT NULL
		//
		// — every reply on the thread, at any depth, with `SELECT *` pulling the `content` TEXT
		// column for each one, then discarding everything that did not hang off the 20 roots on
		// this page. The old comment admitted the problem and deferred it: "Viral threads (>1000
		// comments) would need per-branch pagination instead — that's a separate sprint." That
		// sprint never came, and a 50k-reply thread is ~100MB in one PHP array, on a member-facing
		// page, against a typical 256MB limit.
		//
		// The walk is one query per level instead of one for the whole object. That is a handful
		// of bounded queries (depth is capped, and each is served by the
		// `thread (object_type, object_id, parent_id, created_at)` index) in place of one query
		// whose memory grew with the entire thread. Trading a few indexed reads for a bounded heap
		// is the right side of that deal.
		$truncated   = false;
		$descendants = $this->fetch_descendants(
			$object_type,
			$object_id,
			array_map( static fn( array $c ): int => (int) $c['id'], $result['items'] ),
			$truncated
		);

		// Never truncate in silence. A capped thread that reports itself complete reads as "this is
		// the whole conversation" when it is not — the member cannot tell replies are missing, and
		// neither can the UI.
		$result['replies_truncated'] = $truncated;

		// Build a children-by-parent map once, then walk top-level items
		// and attach their subtrees recursively up to the depth cap.
		// Restricted commenters are dropped here so they never appear
		// at any nesting depth either.
		// $hidden_map already holds every member hidden from the viewer, so a reply by
		// one is dropped even when they wrote nothing at top level.
		$children_by_parent = array();
		foreach ( $descendants as $row ) {
			$hydrated_reply = $this->hydrate( $row );
			if ( $should_hide( (int) $row['user_id'] ) || $hide_under_review( $hydrated_reply ) ) {
				continue; }
			$children_by_parent[ (int) $row['parent_id'] ][] = $hydrated_reply;
		}

		$attach = function ( array &$item, int $depth ) use ( &$attach, &$children_by_parent ): void {
			$kids = $children_by_parent[ (int) $item['id'] ] ?? array();
			if ( empty( $kids ) ) {
				$item['replies'] = array();
				return;
			}
			if ( $depth >= self::MAX_REPLY_DEPTH ) {
				// At the cap — flatten this subtree's full descendant set
				// onto this node, so the user still sees every reply but
				// the indent doesn't get any deeper. Use a worklist to
				// collect transitively.
				$flat  = array();
				$queue = $kids;
				while ( ! empty( $queue ) ) {
					$next   = array_shift( $queue );
					$flat[] = $next;
					$grand  = $children_by_parent[ (int) $next['id'] ] ?? array();
					foreach ( $grand as $g ) {
						$queue[] = $g;
					}
				}
				// Sort flattened siblings chronologically so the reply
				// chain reads top-to-bottom.
				usort(
					$flat,
					static fn( array $a, array $b ): int => strcmp( (string) $a['created_at'], (string) $b['created_at'] )
				);
				foreach ( $flat as &$f ) {
					$f['replies'] = array();
				}
				unset( $f );
				$item['replies'] = $flat;
				return;
			}
			foreach ( $kids as &$k ) {
				$attach( $k, $depth + 1 );
			}
			unset( $k );
			$item['replies'] = $kids;
		};

		foreach ( $result['items'] as &$item ) {
			$attach( $item, 1 );
		}
		unset( $item );

		// list_for_object() already put the pinned comment first on page one.
		$pinned_id = (int) get_option( 'bn_pinned_comment_' . sanitize_key( $object_type ) . '_' . (int) $object_id, 0 );
		if ( $pinned_id > 0 ) {
			foreach ( $result['items'] as &$item ) {
				if ( (int) $item['id'] === $pinned_id ) {
					$item['pinned'] = true;
				}
			}
			unset( $item );
		}

		return $result;
	}

	/**
	 * The most descendant rows one page of a thread may load.
	 *
	 * A ceiling, not a target. Twenty roots each carrying a hundred replies is already a very busy
	 * page; past this we stop and say so. Filterable via `buddynext_comment_descendant_cap` for
	 * sites that genuinely want deeper threads and have the memory to hold them.
	 */
	private const DESCENDANT_CAP = 2000;

	/**
	 * How many levels of the reply tree the walk will descend.
	 *
	 * MAX_REPLY_DEPTH bounds what `create()` will accept, but legacy/imported rows can sit deeper,
	 * and the fold-back still has to reach them. This is the backstop that keeps a cycle or a
	 * pathological import from looping forever.
	 */
	private const MAX_LEVEL_WALKS = 25;

	/**
	 * Fetch the descendant rows for a set of root comments, breadth-first and bounded.
	 *
	 * One query per level, each `WHERE object_type = ? AND object_id = ? AND parent_id IN (…)`, so
	 * every one is served by the `thread (object_type, object_id, parent_id, created_at)` index.
	 * The walk stops when a level returns nothing, when the row ceiling is reached, or when the
	 * level guard trips.
	 *
	 * @since 1.0.8
	 *
	 * @param string         $object_type Object type.
	 * @param int            $object_id   Object ID.
	 * @param array<int,int> $root_ids    The comment ids actually being rendered on this page.
	 * @param bool           $truncated   Set to true when the ceiling or the level guard cut the walk short.
	 * @return array<int,array<string,mixed>> Raw descendant rows, oldest first.
	 */
	private function fetch_descendants( string $object_type, int $object_id, array $root_ids, bool &$truncated ): array {
		global $wpdb;

		$truncated = false;
		$root_ids  = array_values( array_filter( array_map( 'intval', $root_ids ) ) );
		if ( empty( $root_ids ) ) {
			return array();
		}

		/**
		 * Filter the maximum number of descendant rows one page of a thread may load.
		 *
		 * @since 1.0.8
		 *
		 * @param int    $cap         Default DESCENDANT_CAP.
		 * @param string $object_type Object type.
		 * @param int    $object_id   Object ID.
		 */
		$cap = (int) apply_filters( 'buddynext_comment_descendant_cap', self::DESCENDANT_CAP, $object_type, $object_id );
		$cap = max( 1, $cap );

		$rows     = array();
		$frontier = $root_ids;
		$type     = sanitize_key( $object_type );

		for ( $level = 0; $level < self::MAX_LEVEL_WALKS; $level++ ) {
			if ( empty( $frontier ) ) {
				return $rows;
			}

			$remaining = $cap - count( $rows );
			if ( $remaining <= 0 ) {
				$truncated = true;

				return $rows;
			}

			$placeholders = implode( ',', array_fill( 0, count( $frontier ), '%d' ) );

			// Ask for one more than we can keep, so an overflow is detectable rather than assumed.
			$params = array_merge( array( $type, $object_id ), $frontier, array( $remaining + 1 ) );

			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
			$level_rows = (array) $wpdb->get_results(
				$wpdb->prepare(
					"SELECT id, user_id, object_type, object_id, parent_id, content, created_at, updated_at, is_deleted, is_edited, is_hidden
					   FROM {$wpdb->prefix}bn_comments
					  WHERE object_type = %s AND object_id = %d
					    AND parent_id IN ( {$placeholders} )
					  ORDER BY created_at ASC
					  LIMIT %d",
					$params
				),
				ARRAY_A
			);
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare

			if ( empty( $level_rows ) ) {
				return $rows;
			}

			if ( count( $level_rows ) > $remaining ) {
				$truncated  = true;
				$level_rows = array_slice( $level_rows, 0, $remaining );
				$rows       = array_merge( $rows, $level_rows );

				return $rows;
			}

			$rows     = array_merge( $rows, $level_rows );
			$frontier = array_map( static fn( array $r ): int => (int) $r['id'], $level_rows );
		}

		// The level guard tripped with a frontier still to walk — the thread is deeper than we are
		// willing to follow, so the caller must be told the tree is incomplete.
		$truncated = true;

		return $rows;
	}

	/**
	 * Return paginated comments for an object.
	 *
	 * Top-level comments only (parent_id IS NULL) are returned; reply counts
	 * are included per comment for UI expansion.
	 *
	 * @param string $object_type Object type.
	 * @param int    $object_id   Object ID.
	 * @param int    $per_page    Comments per page (max 50).
	 * @param int    $page        1-based page number.
	 * @param array  $scope       Optional viewer cut (since 1.3.1), applied in SQL so the page and total agree:
	 *                            exclude (int[] author ids to leave out), review (int|null: when an int, comments
	 *                            under review are left out except that member's own; null shows them).
	 * @return array{items: array[], total: int}
	 */
	public function list_for_object( string $object_type, int $object_id, int $per_page = self::DEFAULT_LIMIT, int $page = 1, array $scope = array() ): array {
		global $wpdb;

		$cut     = '';
		$exclude = array_values( array_filter( array_map( 'intval', (array) ( $scope['exclude'] ?? array() ) ) ) );
		if ( array() !== $exclude ) {
			sort( $exclude );
			$cut .= ' AND c.user_id NOT IN ( ' . implode( ', ', $exclude ) . ' )';
		}
		if ( isset( $scope['review'] ) ) {
			$cut .= $wpdb->prepare( ' AND ( c.is_hidden = 0 OR c.is_deleted = 1 OR c.user_id = %d )', (int) $scope['review'] );
		}

		$per_page  = min( $per_page, 50 );
		$page      = max( 1, $page );
		$limit     = $per_page;
		$offset    = ( $page - 1 ) * $per_page;
		$pinned_id = (int) get_option( 'bn_pinned_comment_' . sanitize_key( $object_type ) . '_' . $object_id, 0 );
		$salt      = CacheService::last_changed( self::CACHE_GROUP, "thread:{$object_type}:{$object_id}" );
		$cache_key = "list_{$object_type}_{$object_id}_{$salt}_{$per_page}_{$page}_{$pinned_id}" . ( '' === $cut ? '' : '_' . md5( $cut ) );
		$cached    = wp_cache_get( $cache_key, self::CACHE_GROUP );

		if ( false !== $cached && is_array( $cached ) ) {
			return $cached;
		}

		// SCALE-CONTRACT: this list uses OFFSET, which the contract discourages for
		// deep pagination. It is acceptable here and intentionally not converted to
		// cursor pagination: comment threads are bounded (the page result is cached
		// and the frontend loads only the first page — store.js never sends a page
		// param), so OFFSET depth stays shallow. Revisit if threaded "load more"
		// pagination ships in the UI.
		// $cut is ints and a prepared fragment, built above.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		// The pinned comment takes the first slot of page one and no other: it is left
		// out of the paged rows, so every page stays per_page long and `total` stays
		// true. A stale pin (option left behind) is ignored.
		$pinned = $pinned_id > 0 ? $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$wpdb->prefix}bn_comments c
				 WHERE c.id = %d AND c.object_type = %s AND c.object_id = %d AND c.parent_id IS NULL AND c.is_deleted = 0{$cut}",
				$pinned_id,
				sanitize_key( $object_type ),
				$object_id
			),
			ARRAY_A
		) : null;
		if ( $pinned ) {
			if ( 1 === $page ) {
				--$limit;
			} else {
				--$offset;
			}
		}
		$excluded_id = $pinned ? $pinned_id : 0;

		// Keep a soft-deleted top-level comment ONLY when it still has a
		// non-deleted reply, so its surviving thread renders under a "[deleted]"
		// tombstone (delete() soft-deletes precisely so "threads remain intact").
		// Without this, a deleted parent was dropped here while list() fetched its
		// replies separately — and those replies, keyed by the now-absent parent
		// id, were never attached and silently vanished. Empty deleted comments
		// (no surviving reply) are still excluded.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT c.* FROM {$wpdb->prefix}bn_comments c
				 WHERE c.object_type = %s AND c.object_id = %d AND c.parent_id IS NULL AND c.id <> %d
				   AND ( c.is_deleted = 0 OR EXISTS (
				       SELECT 1 FROM {$wpdb->prefix}bn_comments r
				       WHERE r.parent_id = c.id AND r.is_deleted = 0
				   ) ){$cut}
				 ORDER BY c.created_at ASC
				 LIMIT %d OFFSET %d",
				sanitize_key( $object_type ),
				$object_id,
				$excluded_id,
				$limit,
				$offset
			),
			ARRAY_A
		);

		$total = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->prefix}bn_comments c
				 WHERE c.object_type = %s AND c.object_id = %d AND c.parent_id IS NULL
				   AND ( c.is_deleted = 0 OR EXISTS (
				       SELECT 1 FROM {$wpdb->prefix}bn_comments r
				       WHERE r.parent_id = c.id AND r.is_deleted = 0
				   ) ){$cut}",
				sanitize_key( $object_type ),
				$object_id
			)
		);

		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		if ( $pinned && 1 === $page ) {
			array_unshift( $rows, $pinned );
		}

		$result = array(
			'items' => array_map( array( $this, 'hydrate' ), (array) $rows ),
			'total' => $total,
		);

		wp_cache_set( $cache_key, $result, self::CACHE_GROUP, self::CACHE_TTL );

		return $result;
	}

	/**
	 * Whether a member may add a comment to a post: the rule the post card's Comment control follows.
	 *
	 * Comments switched on, the "Comment on posts" ability, the post's Space
	 * not archived and the member not banned from it, the
	 * post published, and no MediaVerse item on it with comments turned off. The template and the congratulate state both ask here, so they cannot drift.
	 * Blocks and the like are the write's own gate (InteractionGuard); this is the offer, not the write.
	 *
	 * @since 1.3.1
	 *
	 * @param array<string,mixed> $post   Post row (`status`, `space_id`).
	 * @param int                 $viewer Member (0 = guest).
	 * @return bool
	 */
	public static function viewer_can_comment( array $post, int $viewer ): bool {
		if ( $viewer <= 0 || null !== buddynext_feature_refusal( 'comments' ) ) {
			return false;
		}
		if ( empty( PostService::STATUSES[ (string) ( $post['status'] ?? 'published' ) ]['readable'] ) ) {
			return false;
		}
		$space_id = (int) ( $post['space_id'] ?? 0 );
		if ( $space_id > 0 && ( buddynext_service( 'spaces' )->is_archived( $space_id ) || buddynext_service( 'permissions' )->is_space_banned( $viewer, $space_id ) ) ) {
			return false;
		}
		if ( PostService::seen_past_a_rule( $post, $viewer ) ) {
			return false;
		}
		// MediaVerse owns whether one of its items takes comments; a post carrying one that does not, does not either.
		if ( \BuddyNext\Bridges\WPMediaVerseBridge::comments_closed( $post['media_ids'] ?? array(), $viewer ) ) {
			return false;
		}
		return buddynext_can( $viewer, 'buddynext-comments/create' );
	}

	/**
	 * The one comment a feed card previews under a post, for each post of a page.
	 *
	 * The top-level comment with the most reactions, or the newest when none has a
	 * reaction (a tie also goes to the newest). A pinned comment does not override this.
	 * The privacy of list() applies: nothing from a member hidden from the viewer
	 * (block, hide-posts suspension, shadow ban) or restricted by the post owner (the
	 * owner and admins still see it), a hidden comment only to its author and to site
	 * moderators, never a deleted one.
	 *
	 * Constant queries at any page size: reacted comments grouped by post, a MAX(id)
	 * fallback for the posts with none, one IN fetch of the winners with an avatar
	 * prime. A post's answer is cached against its thread's last_changed.
	 *
	 * @since 1.3.1
	 *
	 * @param array<int,int> $post_owner_by_id Post id => the post owner's id.
	 * @param int            $viewer           Viewer (0 = guest).
	 * @return array<int,array<string,mixed>|null> Post id => preview, or null when it has no comment to show.
	 */
	public function previews_for_posts( array $post_owner_by_id, int $viewer ): array {
		$owners = array();
		foreach ( $post_owner_by_id as $pid => $owner ) {
			if ( (int) $pid > 0 ) {
				$owners[ (int) $pid ] = (int) $owner;
			}
		}
		if ( array() === $owners ) {
			return array();
		}

		$hidden_ids = array_map( 'intval', buddynext_service( 'privacy' )->hidden_member_ids( $viewer ) );
		$restricted = buddynext_service( 'blocks' )->restricted_users_map( array_values( array_unique( $owners ) ) );
		$is_admin   = \BuddyNext\Spaces\SpaceVisibility::is_site_admin( $viewer );
		$sees_all   = $viewer > 0 && (bool) buddynext_service( 'moderation' )->can_moderate_space_content( $viewer, 0 );

		// In a space the viewer runs, a block hides nobody (PrivacyService::runs_space()).
		$spaces   = array();
		$by_space = array();
		if ( $viewer > 0 && $hidden_ids ) {
			$spaces = $this->post_space_ids( array_keys( $owners ) );
			foreach ( array_unique( $spaces ) as $space_id ) {
				$by_space[ $space_id ] = array_map( 'intval', buddynext_service( 'privacy' )->hidden_member_ids( $viewer, null, $space_id ) );
			}
		}

		// Per post: who is left out, and the cache key that says so.
		$out     = array();
		$missing = array();
		$exclude = array();
		foreach ( $owners as $pid => $owner ) {
			$skip = $by_space[ $spaces[ $pid ] ?? 0 ] ?? $hidden_ids;
			if ( $viewer !== $owner && ! $is_admin ) {
				$skip = array_merge( $skip, array_map( 'intval', (array) ( $restricted[ $owner ] ?? array() ) ) );
			}
			$skip = array_values( array_diff( array_unique( $skip ), array( $viewer ) ) );
			sort( $skip );
			$exclude[ $pid ] = $skip;
			$salt            = CacheService::last_changed( self::CACHE_GROUP, "thread:post:{$pid}" );
			$cache_key       = "preview_{$pid}_{$salt}_" . md5( implode( ',', $skip ) . '|' . ( $sees_all ? 'all' : $viewer ) );
			$cached          = wp_cache_get( $cache_key, self::CACHE_GROUP );
			if ( is_array( $cached ) ) {
				$out[ $pid ] = $cached['comment'];
			} else {
				$missing[ $pid ] = $cache_key;
			}
		}
		if ( array() === $missing ) {
			return $out;
		}

		global $wpdb;
		$ids = array_keys( $missing );

		// Posts that share an exclusion list share a clause, so one query serves the page.
		$by_skip = array();
		foreach ( $ids as $pid ) {
			$by_skip[ implode( ',', $exclude[ $pid ] ) ][] = $pid;
		}
		$scopes = array();
		foreach ( $by_skip as $skip => $pids ) {
			$scopes[] = '( c.object_id IN ( ' . implode( ', ', $pids ) . ' )' . ( '' === $skip ? '' : " AND c.user_id NOT IN ( {$skip} )" ) . ' )';
		}
		// ints only: ids come from absint-style casts above.
		$where = "c.object_type = 'post' AND c.parent_id IS NULL AND c.is_deleted = 0 AND ( " . implode( ' OR ', $scopes ) . ' )';
		if ( ! $sees_all ) {
			$where .= $wpdb->prepare( ' AND ( c.is_hidden = 0 OR c.user_id = %d )', $viewer );
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		// 1. The reacted comments, counted per comment, then the leader of each post, in the database.
		// STRAIGHT_JOIN keeps the page's own comments (thread index) as the driving table: left to choose, the
		// planner can start from every comment reaction on the site.
		// GROUP_CONCAT's length cap only cuts the tail of the ordered list, never its first id.
		$won = array();
		foreach ( (array) $wpdb->get_results(
			"SELECT t.post_id, SUBSTRING_INDEX( GROUP_CONCAT( t.id ORDER BY t.n DESC, t.created_at DESC, t.id DESC ), ',', 1 ) AS winner
			   FROM ( SELECT c.object_id AS post_id, c.id, c.created_at, COUNT(*) AS n
			            FROM {$wpdb->prefix}bn_comments c
			           STRAIGHT_JOIN {$wpdb->prefix}bn_reactions r ON r.object_type = 'comment' AND r.object_id = c.id
			           WHERE {$where}
			           GROUP BY c.id, c.object_id, c.created_at ) t
			  GROUP BY t.post_id",
			ARRAY_A
		) as $row ) {
			$won[ (int) $row['post_id'] ] = (int) $row['winner'];
		}

		// 2. No reactions on a post: its newest comment.
		$bare = array_values( array_diff( $ids, array_keys( $won ) ) );
		if ( array() !== $bare ) {
			$bare_where = $where . ' AND c.object_id IN ( ' . implode( ', ', $bare ) . ' )';
			foreach ( (array) $wpdb->get_results(
				"SELECT c.object_id AS post_id, MAX( c.id ) AS winner FROM {$wpdb->prefix}bn_comments c WHERE {$bare_where} GROUP BY c.object_id",
				ARRAY_A
			) as $row ) {
				$won[ (int) $row['post_id'] ] = (int) $row['winner'];
			}
		}

		// 3. The winners, in one fetch.
		$rows = array();
		if ( array() !== $won ) {
			$winner_ids = array_values( $won );
			foreach ( (array) $wpdb->get_results(
				$wpdb->prepare(
					"SELECT * FROM {$wpdb->prefix}bn_comments WHERE id IN ( " . implode( ', ', array_fill( 0, count( $winner_ids ), '%d' ) ) . ' )',
					...$winner_ids
				),
				ARRAY_A
			) as $row ) {
				$rows[ (int) $row['id'] ] = $this->hydrate( $row );
			}
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		\BuddyNext\Profile\AvatarService::prime( array_column( $rows, 'user_id' ) );

		foreach ( $missing as $pid => $cache_key ) {
			$row     = $rows[ $won[ $pid ] ?? 0 ] ?? null;
			$comment = null;
			if ( null !== $row ) {
				$author  = (int) $row['user_id'];
				$comment = array(
					'id'         => $row['id'],
					'user_id'    => $author,
					'author'     => array(
						'id'           => $author,
						'display_name' => (string) get_the_author_meta( 'display_name', $author ),
						'avatar_url'   => (string) get_avatar_url( $author, array( 'size' => 48 ) ),
					),
					'content'    => buddynext_member_text( 'comment', (int) $row['id'], (string) $row['content'] ),
					'created_at' => $row['created_at'],
				);
			}
			wp_cache_set( $cache_key, array( 'comment' => $comment ), self::CACHE_GROUP, self::PREVIEW_TTL );
			$out[ $pid ] = $comment;
		}

		return $out;
	}

	/**
	 * Remove one chunk of a removed member's comments, keeping other people's replies.
	 *
	 * A comment that has replies becomes the "This comment was deleted" tombstone
	 * (is_deleted = 1, content blanked) and is detached from the member (user_id = 0)
	 * in the same statement, so the replies under it stay attached and the purge's
	 * user_id count still reaches zero. A comment with no replies is deleted.
	 * Fires no hooks: the member's own cleanup event covers listeners.
	 *
	 * @since 1.3.1
	 *
	 * @param int $user_id Member being removed.
	 * @param int $limit   Comments per chunk.
	 * @return array{touched: int, post_ids: int[]} Rows changed, and the posts whose counts moved.
	 */
	public function remove_member_chunk( int $user_id, int $limit ): array {
		global $wpdb;
		$p    = $wpdb->prefix;
		$none = array(
			'touched'  => 0,
			'post_ids' => array(),
		);

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- id lists are bound through ...$ids.
		// Newest first: the member's own replies are removed no later than the comments they answer.
		$rows = (array) $wpdb->get_results(
			$wpdb->prepare( "SELECT id, object_type, object_id FROM {$p}bn_comments WHERE user_id = %d ORDER BY id DESC LIMIT %d", $user_id, max( 1, $limit ) ),
			ARRAY_A
		);
		if ( array() === $rows ) {
			return $none;
		}

		$ids = array_map( 'intval', wp_list_pluck( $rows, 'id' ) );
		$in  = implode( ',', array_fill( 0, count( $ids ), '%d' ) );

		// Delete what has no reply at delete time (the self-join, so a reply posted meanwhile keeps its parent).
		// MySQL checks the join before deleting any row, so a comment whose only reply sits in this chunk
		// becomes childless on the next pass; repeat until nothing more goes (bounded by thread depth).
		$touched = 0;
		for ( $pass = 0; $pass < 10; $pass++ ) {
			$gone     = (int) $wpdb->query(
				$wpdb->prepare(
					"DELETE c FROM {$p}bn_comments c LEFT JOIN {$p}bn_comments k ON k.parent_id = c.id
					 WHERE c.user_id = %d AND c.id IN ( {$in} ) AND k.id IS NULL",
					$user_id,
					...$ids
				)
			);
			$touched += $gone;
			if ( 0 === $gone ) {
				break;
			}
		}
		// ... and turn the rest into the placeholder: detached from the member, visible to every
		// viewer (nothing left to review), and unlinked from its forum or blog copy so a restore
		// there cannot write the member's text back.
		$touched += (int) $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$p}bn_comments SET is_deleted = 1, content = '', user_id = 0, is_hidden = 0, sync_reply_id = NULL, updated_at = UTC_TIMESTAMP()
				 WHERE user_id = %d AND id IN ( {$in} )",
				$user_id,
				...$ids
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

		$post_ids = array();
		$threads  = array();
		foreach ( $rows as $row ) {
			$threads[ $row['object_type'] . ':' . $row['object_id'] ] = $row;
			if ( 'post' === $row['object_type'] ) {
				$post_ids[] = (int) $row['object_id'];
			}
		}
		foreach ( $threads as $row ) {
			$this->bust_cache( (string) $row['object_type'], (int) $row['object_id'] );
		}

		return array(
			'touched'  => $touched,
			'post_ids' => array_values( array_unique( $post_ids ) ),
		);
	}

	/**
	 * Move one batch of orphaned replies to the top level of their thread.
	 *
	 * A one-off 1.3.1 upgrade step (card 10570367781): before 1.3.1 deleting a
	 * member hard-deleted their comments, so other members' replies kept a
	 * parent_id that names no row and the thread loader never showed them. Each
	 * such reply becomes a top-level comment on the same object. Keyset by comment
	 * id over replies only, ORPHAN_BATCH rows read per call.
	 *
	 * @since 1.3.1
	 *
	 * @param int $after_id Last comment id the previous batch read.
	 * @return int Last comment id read, or 0 when nothing is left (or a write failed).
	 */
	public function promote_orphaned_replies( int $after_id ): int {
		global $wpdb;
		$p = $wpdb->prefix;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- id list bound through ...$orphans.
		$rows = (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT c.id, c.object_type, c.object_id, x.id AS parent_row
				 FROM {$p}bn_comments c
				 LEFT JOIN {$p}bn_comments x ON x.id = c.parent_id
				 WHERE c.id > %d AND c.parent_id IS NOT NULL
				 ORDER BY c.id
				 LIMIT %d",
				$after_id,
				self::ORPHAN_BATCH
			),
			ARRAY_A
		);
		if ( array() === $rows ) {
			return 0;
		}

		$orphans = array_filter( $rows, static fn( array $row ): bool => null === $row['parent_row'] );
		if ( array() !== $orphans ) {
			$ids     = array_map( 'intval', wp_list_pluck( $orphans, 'id' ) );
			$in      = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
			$updated = $wpdb->query( $wpdb->prepare( "UPDATE {$p}bn_comments SET parent_id = NULL WHERE id IN ( {$in} ) AND parent_id IS NOT NULL", ...$ids ) );
			if ( false === $updated ) {
				// Stop without advancing past replies that were not moved.
				error_log( 'BuddyNext: moving orphaned replies stopped after comment ' . $after_id . ': ' . $wpdb->last_error ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
				return 0;
			}
			$threads = array();
			foreach ( $orphans as $row ) {
				$threads[ $row['object_type'] . ':' . $row['object_id'] ] = $row;
			}
			foreach ( $threads as $row ) {
				$this->bust_cache( (string) $row['object_type'], (int) $row['object_id'] );
			}
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

		return (int) end( $rows )['id'];
	}

	/**
	 * Replies read per batch of the orphaned-reply upgrade step.
	 */
	private const ORPHAN_BATCH = 500;

	/**
	 * The Space a feed post belongs to (0 = none or no such post).
	 *
	 * @param int $post_id Post ID.
	 * @return int
	 */
	private function post_space_id( int $post_id ): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT space_id FROM {$wpdb->prefix}bn_posts WHERE id = %d", $post_id ) );
	}

	/**
	 * The space of each post that is in one, in one query.
	 *
	 * @param int[] $post_ids Post ids.
	 * @return array<int,int> Post id => space id.
	 */
	private function post_space_ids( array $post_ids ): array {
		global $wpdb;
		$in = implode( ',', array_fill( 0, count( $post_ids ), '%d' ) );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $in is a placeholder list.
		$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, space_id FROM {$wpdb->prefix}bn_posts WHERE id IN ({$in}) AND space_id > 0", $post_ids ), ARRAY_A );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare

		return array_map( 'intval', array_column( $rows, 'space_id', 'id' ) );
	}

	/**
	 * Retire every cached page of an object's thread (all page sizes, all pages).
	 *
	 * @param string $object_type Object type.
	 * @param int    $object_id   Object ID.
	 */
	private function bust_cache( string $object_type, int $object_id ): void {
		CacheService::set_last_changed( self::CACHE_GROUP, "thread:{$object_type}:{$object_id}" );

		/**
		 * Fires after a comment thread changed: a comment was added, edited,
		 * deleted, hidden, restored or brought back.
		 *
		 * The one signal for "what this thread shows is different now", so a page
		 * cache can drop the page that renders it (PageCachePurger listens).
		 *
		 * @since 1.3.0
		 *
		 * @param string $object_type Thread owner type ('post', ...).
		 * @param int    $object_id   Thread owner ID.
		 */
		do_action( 'buddynext_comment_thread_changed', $object_type, $object_id );
	}

	/**
	 * Hydrate a raw DB row into a typed comment array.
	 *
	 * @param array $row Raw ARRAY_A row.
	 * @return array
	 */
	private function hydrate( array $row ): array {
		return array(
			'id'          => (int) $row['id'],
			'user_id'     => (int) $row['user_id'],
			'object_type' => $row['object_type'],
			'object_id'   => (int) $row['object_id'],
			'parent_id'   => isset( $row['parent_id'] ) ? (int) $row['parent_id'] : null,
			'content'     => $row['content'],
			'is_edited'   => (bool) $row['is_edited'],
			'is_deleted'  => (bool) $row['is_deleted'],
			'is_hidden'   => (bool) ( $row['is_hidden'] ?? false ),
			'created_at'  => $row['created_at'],
			'updated_at'  => $row['updated_at'],
		);
	}
}
