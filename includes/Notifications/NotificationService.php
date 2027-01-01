<?php // phpcs:disable WordPress.Files.FileName.NotHyphenatedLowercase,WordPress.Files.FileName.InvalidClassFileName -- PSR-4 naming used throughout this plugin.
/**
 * Notification creation and read-state service.
 *
 * Manages bn_notifications rows. Notifications with the same group_key are
 * merged into a single row (group_count incremented) so that, for example,
 * ten new followers produce one "X and 9 others followed you" notification
 * instead of ten separate rows. Rows without a group_key are always inserted
 * as new rows.
 *
 * Cursor-based pagination follows the same created_at|id pattern used by
 * FeedService.
 *
 * @package BuddyNext\Notifications
 */

declare( strict_types=1 );

namespace BuddyNext\Notifications;

use WP_Error;

/**
 * Handles notification creation, read-state, and listing.
 */
class NotificationService {
	/**
	 * Notification types behind each filter tab of the notifications page.
	 *
	 * @var array<string,string[]>
	 */
	public const TAB_TYPES = array(
		'reaction' => array( 'bn.post_reacted', 'bn.comment_reacted', 'mediaverse.media_reaction' ),
		'comment'  => array( 'bn.post_commented', 'bn.comment_reply', 'bn.media_commented' ),
		'mention'  => array( 'bn.mention', 'mediaverse.media_mention' ),
		'follow'   => array( 'bn.new_follower', 'bn.follow_requested', 'bn.connection_accepted', 'bn.connection_requested' ),
		'space'    => array(
			'bn.space_invite',
			'bn.space_join_requested',
			'bn.space_new_post',
			'bn.space_join',
			'bn.space_request_approved',
			'bn.space_join_declined',
			'bn.space_ownership_received',
			'bn.space_parent_deleted',
			'bn.space_role_changed',
			'bn.bulk_invite',
			'bn.space_media_unlinked',
		),
		'message'  => array( 'bn.new_message', 'bn.dm_added' ),
	);

	/**
	 * Inbox tabs that hold one integration's rows. A contract row's type is
	 * `{source}.{slug}` and the slugs are the plugin's own, so these tabs match
	 * on the source prefix instead of a fixed type list. A tab is offered only
	 * while its plugin has adopted the contract (see inbox_filters()).
	 */
	public const SOURCE_TABS = array(
		'jobs'         => 'career_board',
		'achievements' => 'wb_gamification',
	);

	/**
	 * The inbox tab a notification type belongs to, or '' for All only.
	 *
	 * @param string $type Notification type.
	 * @return string
	 */
	public static function tab_of_type( string $type ): string {
		foreach ( self::TAB_TYPES as $tab => $types ) {
			if ( in_array( $type, $types, true ) ) {
				return $tab;
			}
		}
		foreach ( self::SOURCE_TABS as $tab => $source ) {
			if ( str_starts_with( $type, $source . '.' ) ) {
				return $tab;
			}
		}
		return '';
	}


	/**
	 * Moderation notices: they reach the member whatever the block or hiding
	 * between the member and the moderator who sent them, on create and on read.
	 *
	 * @since 1.3.1
	 *
	 * @var string[]
	 */
	public const MODERATION_TYPES = array(
		'bn.strike_issued',
		'bn.strike_warning',
		'bn.member_suspended',
		'bn.user_unsuspended',
		'bn.user_warned',
		'bn.report_resolved',
		'bn.report_escalated',
		'bn.new_report',
		'bn.appeal_submitted',
		'bn.appeal_resolved',
		'bn.content_removed',
	);

	/**
	 * Cache group.
	 */
	private const CACHE_GROUP = 'buddynext_notifications';

	/**
	 * Cache TTL in seconds.
	 */
	private const CACHE_TTL = 30;

	/**
	 * Rows of each read state checked against the bell's visibility rule when counting (see hidden_rows()).
	 */
	public const HIDDEN_WINDOW = 100;

	/**
	 * Default notifications per page.
	 */
	private const DEFAULT_LIMIT = 20;

	/**
	 * Drop a user's cached notification counts.
	 *
	 * Called from every write that changes read state or adds a notification, so the bell
	 * and its per-type badges refresh together. The recent-actors avatar stack is a soft
	 * display element carrying a per-limit suffix, so it is left to its 30s TTL rather than
	 * enumerating every limit variant to delete.
	 *
	 * @param int $user_id Recipient whose counts to forget.
	 * @return void
	 */
	private function forget_counts( int $user_id ): void {
		wp_cache_delete( "unread_{$user_id}", self::CACHE_GROUP );
		wp_cache_delete( "unread_by_type_{$user_id}", self::CACHE_GROUP );
		wp_cache_delete( "unseen_{$user_id}", self::CACHE_GROUP );
		wp_cache_delete( "hidden_unread_{$user_id}", self::CACHE_GROUP );
		wp_cache_delete( "hidden_read_{$user_id}", self::CACHE_GROUP );
	}

	/**
	 * The newest rows of one read state that the bell's list hides from this member.
	 *
	 * The list drops rows in PHP, not SQL: a partner's visibility rule (a removed job, a withdrawn application, a
	 * blocked author), an object proved gone, a merged Space-post row whose posts were all deleted or held. The
	 * SQL counts would still count them, so this runs that same rule (filter_resolvable(), the one the list uses)
	 * over a bounded window of the newest rows of that state, one query, and reports what it dropped. Unread
	 * feeds the bell and Unread; both states feed All and Read. Cached with the other counts and cleared with
	 * them (see forget_counts()).
	 *
	 * shortcut: only the newest HIDDEN_WINDOW rows of each state are checked; a member with more hidden rows
	 * than that sees a total slightly high. Raise the constant if that ever matters.
	 *
	 * @param int  $user_id Recipient.
	 * @param bool $read    True for read rows, false for unread.
	 * @return array<int,array{type:string,created_at:string}> Hidden row id => its type and time.
	 */
	private function hidden_rows( int $user_id, bool $read = false ): array {
		$cache_key = ( $read ? 'hidden_read_' : 'hidden_unread_' ) . $user_id;
		$cached    = wp_cache_get( $cache_key, self::CACHE_GROUP );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$wpdb->prefix}bn_notifications
				 WHERE recipient_id = %d AND is_read = %d" . $this->bell_rows_sql( $user_id ) . ' ORDER BY created_at DESC, id DESC LIMIT %d', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- fixed literals from bell_rows_sql().
				$user_id,
				$read ? 1 : 0,
				self::HIDDEN_WINDOW
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		$hidden = array();
		if ( array() !== $rows ) {
			$shown = array_column( $this->filter_resolvable( $rows ), 'id', 'id' );
			foreach ( $rows as $row ) {
				if ( ! isset( $shown[ $row['id'] ] ) ) {
					$hidden[ (int) $row['id'] ] = array(
						'type'       => (string) $row['type'],
						'created_at' => (string) $row['created_at'],
					);
				}
			}
		}

		wp_cache_set( $cache_key, $hidden, self::CACHE_GROUP, self::CACHE_TTL );

		return $hidden;
	}

	/**
	 * Drop cached counts for a set of users.
	 *
	 * For callers that delete notification rows OUTSIDE this service (a bulk
	 * $wpdb->delete on space teardown, say) and must still refresh the affected
	 * members' bells — otherwise the unread badge stays inflated until the 30s TTL
	 * lapses and shows a count higher than the list it opens.
	 *
	 * @param array<int,int> $user_ids Recipients whose counts to forget.
	 * @return void
	 */
	public function forget_counts_for( array $user_ids ): void {
		foreach ( array_unique( array_map( 'intval', $user_ids ) ) as $bn_uid ) {
			if ( $bn_uid > 0 ) {
				$this->forget_counts( $bn_uid );
			}
		}
	}

	/**
	 * Delete every notification that points at one now-deleted object, and bust the
	 * affected recipients' cached counts.
	 *
	 * This is the WRITE side of the orphan problem, and the reason the read-side
	 * filter_resolvable() is not enough on its own: the read filter hides a dead row
	 * from a page, but the row is still in the table, so unread_count()/count_for_user()
	 * and the pager keep counting it — a bell reading "3" over a list of two, a
	 * page-of-7 pager that renders empty pages (card 10264293036). Removing the rows
	 * when their object dies keeps the plain COUNT(*) accurate with no per-render
	 * existence probe. Recipients are gathered BEFORE the delete so their 30s count
	 * cache can be busted (a raw delete alone would leave the badge stale).
	 *
	 * NotificationListener wires this to buddynext_post_deleted and
	 * buddynext_comment_deleted; SpaceService::delete() calls it with ('space', id)
	 * so a space's join/ownership notifications go with the space. Object types match
	 * what the listeners store (see NotificationListener) and what
	 * buddynext_object_exists() understands.
	 *
	 * @param string $object_type Object type the notifications reference (e.g. 'post', 'comment').
	 * @param int    $object_id   Object id.
	 * @return int Rows deleted.
	 */
	public function delete_for_object( string $object_type, int $object_id ): int {
		global $wpdb;

		$object_type = sanitize_key( $object_type );
		$object_id   = (int) $object_id;
		if ( '' === $object_type || $object_id <= 0 ) {
			return 0;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$recipients = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT recipient_id FROM {$wpdb->prefix}bn_notifications
				 WHERE object_type = %s AND object_id = %d",
				$object_type,
				$object_id
			)
		);

		if ( empty( $recipients ) ) {
			return 0;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$deleted = $wpdb->delete(
			$wpdb->prefix . 'bn_notifications',
			array(
				'object_type' => $object_type,
				'object_id'   => $object_id,
			),
			array( '%s', '%d' )
		);

		$this->forget_counts_for( array_map( 'intval', $recipients ) );

		return (int) $deleted;
	}

	/**
	 * Update the data of a member's row with this group key, in place and quietly.
	 *
	 * For a notification that keeps one row per member per bucket and only needs
	 * its content refreshed (a personal record that keeps growing through the
	 * week): the row keeps its read state and its date, and nothing is re-sent -
	 * unlike create()'s group merge, which re-surfaces the row and fires the
	 * created action (bell, email, push) again.
	 *
	 * @param int                 $recipient_id Recipient.
	 * @param string              $group_key    Group key the row was created with.
	 * @param array<string,mixed> $data         New data (replaces the stored data).
	 * @return int Updated row id, or 0 when the member has no such row.
	 */
	public function update_data_by_group( int $recipient_id, string $group_key, array $data ): int {
		if ( $recipient_id <= 0 || '' === $group_key ) {
			return 0;
		}
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$id = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT id FROM {$wpdb->prefix}bn_notifications WHERE recipient_id = %d AND group_key = %s ORDER BY id DESC LIMIT 1",
				$recipient_id,
				$group_key
			)
		);
		if ( $id <= 0 ) {
			return 0;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update(
			$wpdb->prefix . 'bn_notifications',
			array( 'data' => (string) wp_json_encode( $data ) ),
			array( 'id' => $id ),
			array( '%s' ),
			array( '%d' )
		);
		return $id;
	}

	/**
	 * Delete a type's notifications whose data carries a given key/value, for
	 * the given recipients only.
	 *
	 * For partner objects keyed by a text id stored in the row's data (a WB
	 * Gamification badge slug), which delete_for_object() cannot match. Scoped to
	 * the recipients so the (recipient) index serves it.
	 *
	 * @param string $type          Notification type.
	 * @param string $key           Top-level data key.
	 * @param string $value         Value to match.
	 * @param int[]  $recipient_ids Members whose rows to check.
	 * @return int Rows deleted.
	 */
	public function delete_for_data( string $type, string $key, string $value, array $recipient_ids ): int {
		$recipient_ids = array_values( array_unique( array_filter( array_map( 'intval', $recipient_ids ) ) ) );
		if ( '' === $type || '' === $key || '' === $value || empty( $recipient_ids ) ) {
			return 0;
		}

		global $wpdb;
		$deleted = 0;
		foreach ( array_chunk( $recipient_ids, 500 ) as $chunk ) {
			$in = implode( ',', $chunk );
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $in is an int-mapped id list.
			$deleted += (int) $wpdb->query(
				$wpdb->prepare(
					"DELETE FROM {$wpdb->prefix}bn_notifications
					 WHERE recipient_id IN ({$in}) AND type = %s
					   AND JSON_VALID( data ) AND JSON_UNQUOTE( JSON_EXTRACT( data, %s ) ) = %s",
					$type,
					'$.' . $key,
					$value
				)
			);
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$this->forget_counts_for( $chunk );
		}

		return $deleted;
	}

	/**
	 * Drop notification rows whose target object no longer exists.
	 *
	 * The defensive read side: a bell row that opens a 404 is worse than a missing
	 * one, and rows can be orphaned by paths this service cannot see (a space or
	 * post removed outside our cascades, a failed cascade, a direct DB delete). We
	 * only drop a row when BuddyNext can PROVE the object is gone — buddynext_object_exists()
	 * returns false for a type it owns (post, comment, space, user); a null (a type
	 * it cannot check, e.g. a partner object) is kept, since "cannot tell" is not
	 * "gone". The page's objects are primed first so this is a few queries per type,
	 * not one per row.
	 *
	 * The email digest reads the same gate (CronService), so the bell and the
	 * email can never disagree about what a member may see.
	 *
	 * @param array<int,array<string,mixed>> $rows Raw notification rows.
	 * @return array<int,array<string,mixed>>
	 */
	public function filter_resolvable( array $rows ): array {
		if ( empty( $rows ) || ! function_exists( 'buddynext_object_exists' ) ) {
			return $rows;
		}

		$rows = $this->hide_hidden_senders( $this->resolve_space_post_rows( $rows ) );

		if ( function_exists( 'buddynext_prime_object_labels' ) ) {
			$pairs = array();
			foreach ( $rows as $bn_row ) {
				$bn_type = (string) ( $bn_row['object_type'] ?? '' );
				$bn_id   = (int) ( $bn_row['object_id'] ?? 0 );
				if ( '' !== $bn_type && $bn_id > 0 ) {
					$pairs[] = array( $bn_type, $bn_id );
				}
			}
			if ( $pairs ) {
				buddynext_prime_object_labels( $pairs );
			}
		}

		$rows = array_values(
			array_filter(
				$rows,
				static function ( $bn_row ): bool {
					$bn_type = (string) ( $bn_row['object_type'] ?? '' );
					$bn_id   = (int) ( $bn_row['object_id'] ?? 0 );
					if ( '' === $bn_type || $bn_id <= 0 ) {
						return true; // No object to resolve — keep (e.g. a system notice).
					}
					// Keep when it exists (true) or is unknowable (null); drop only a
					// confirmed-gone object (false).
					return false !== buddynext_object_exists( $bn_type, $bn_id );
				}
			)
		);

		/**
		 * Filter a page of bell rows down to those the recipient may see.
		 *
		 * For partner notifications mirrored into the bell: the partner that owns
		 * the content owns who may see it (a banned author, trashed content, a
		 * block), so its bridge removes its own rows here. Rows of other types
		 * must be returned untouched.
		 *
		 * @since 1.2.2
		 *
		 * @param array<int,array<string,mixed>> $rows Raw rows (recipient_id, type, object_type, object_id, sender_id, data).
		 */
		return array_values( (array) apply_filters( 'buddynext_notification_visible_rows', $rows ) );
	}

	/**
	 * Whether a type is a WPMediaVerse message notice (the Messages tab).
	 *
	 * @param string $type Notification type.
	 * @return bool
	 */
	public static function is_message_type( string $type ): bool {
		return in_array( $type, self::TAB_TYPES['message'], true );
	}

	/**
	 * Types that arrive and stay whatever the reader blocked or muted: moderation
	 * notices, and a partner plugin's work notices.
	 *
	 * @return string[]
	 */
	private function ungated_types(): array {
		return array_merge( self::MODERATION_TYPES, IntegrationNotificationListener::work_types() );
	}

	/**
	 * Whether a notice from this sender must not reach this recipient: hidden from
	 * them on a read, or blocked, muted or restricted by them.
	 *
	 * @param int  $sender_id    Sender.
	 * @param int  $recipient_id Recipient.
	 * @param bool $pause_counts Whether the sender's pause for deletion hides them (false for messages).
	 * @return bool
	 */
	private function sender_silenced( int $sender_id, int $recipient_id, bool $pause_counts = true ): bool {
		return buddynext_service( 'privacy' )->is_hidden_from( $sender_id, $recipient_id, 0, ! $pause_counts )
			|| array() !== buddynext_service( 'blocks' )->silenced_ids( $sender_id, array( $recipient_id ) );
	}

	/**
	 * Leave out rows whose senders are hidden from their recipient, read-time only.
	 *
	 * A grouped row ("X and N others") keeps its visible senders: it points at the
	 * newest one and counts only them, and is dropped only when every sender is
	 * hidden. Moderation notices are never touched. One batched lookup per recipient.
	 *
	 * @param array<int,array<string,mixed>> $rows Raw notification rows.
	 * @return array<int,array<string,mixed>>
	 */
	private function hide_hidden_senders( array $rows ): array {
		$senders = array();
		foreach ( $rows as $i => $row ) {
			$recipient = (int) ( $row['recipient_id'] ?? 0 );
			$data      = $this->decode_data( $row['data'] ?? null );
			$ids       = array_merge( array( (int) ( $row['sender_id'] ?? 0 ) ), array_map( 'intval', array_column( (array) ( $data['items'] ?? array() ), 'a' ) ) );
			foreach ( $ids as $id ) {
				$senders[ $recipient ][ $id ] = $id;
			}
		}

		$privacy = buddynext_service( 'privacy' );
		$ungated = $this->ungated_types();
		$hidden  = array();
		foreach ( $senders as $recipient => $ids ) {
			$hidden[ $recipient ] = array_flip( $privacy->hidden_member_ids( (int) $recipient, array_values( $ids ) ) );
		}

		$out = array();
		foreach ( $rows as $row ) {
			$recipient = (int) ( $row['recipient_id'] ?? 0 );
			if ( empty( $hidden[ $recipient ] ) || in_array( (string) ( $row['type'] ?? '' ), $ungated, true ) ) {
				$out[] = $row;
				continue;
			}
			$gone = $hidden[ $recipient ];
			if ( self::is_message_type( (string) ( $row['type'] ?? '' ) ) ) {
				// A message notice from a member paused in BuddyNext stays (messages are WPMediaVerse's),
				// unless something else hides them: a block, a shadow ban, a hide-posts suspension.
				$gone = array_filter(
					$gone,
					static fn( $id ): bool => ! \BuddyNext\Profile\AccountDeletionService::is_paused( (int) $id ) || $privacy->is_hidden_from( (int) $id, $recipient, 0, true ),
					ARRAY_FILTER_USE_KEY
				);
			}
			$data  = $this->decode_data( $row['data'] ?? null );
			$items = (array) ( $data['items'] ?? array() );
			if ( array() === $items ) {
				if ( ! isset( $gone[ (int) ( $row['sender_id'] ?? 0 ) ] ) ) {
					$out[] = $row;
				}
				continue;
			}
			$kept = array_values( array_filter( $items, static fn( $item ): bool => is_array( $item ) && ! isset( $gone[ (int) ( $item['a'] ?? 0 ) ] ) ) );
			if ( array() === $kept ) {
				continue;
			}
			if ( count( $kept ) !== count( $items ) ) {
				$data['items']      = $kept;
				$row['data']        = $data;
				$row['sender_id']   = (int) $kept[0]['a'];
				$row['group_count'] = GroupedItems::people( $data );
			}
			$out[] = $row;
		}
		return $out;
	}

	/**
	 * SQL that leaves a recipient's rows from hidden senders out of the counts and
	 * pages, the same rule hide_hidden_senders() applies to a page. Moderation
	 * notices, notices with no sender and grouped rows pass: a grouped row is shown
	 * while any of its senders is visible, and one with none left is subtracted by
	 * hidden_rows().
	 *
	 * @param int $user_id Recipient.
	 * @return string " AND (...)", or '' for staff.
	 */
	private function visible_senders_sql( int $user_id ): string {
		global $wpdb;
		$table = $wpdb->prefix . 'bn_notifications';
		// The NOT IN form: its subqueries are uncorrelated, so the hidden sets are built once, not per row.
		$rule = buddynext_service( 'privacy' )->hidden_members_where( "{$table}.sender_id", $user_id );
		if ( '' === $rule ) {
			return '';
		}
		$types    = "'" . implode( "','", array_map( 'esc_sql', $this->ungated_types() ) ) . "'";
		$messages = "'" . implode( "','", array_map( 'esc_sql', self::TAB_TYPES['message'] ) ) . "'";
		// Message notices answer the rule without the pause, as in hide_hidden_senders().
		$message_rule = buddynext_service( 'privacy' )->hidden_members_where( "{$table}.sender_id", $user_id, false, 0, true );
		return " AND ( {$table}.type IN ( {$types} ) OR {$table}.sender_id IS NULL OR {$table}.sender_id = 0 OR {$table}.group_count > 1"
			. " OR ( {$table}.type IN ( {$messages} ) AND ( 1 = 1 {$message_rule} ) ) OR ( 1 = 1 {$rule} ) )";
	}

	/**
	 * Point merged Space-post rows at their newest post a member can still read.
	 *
	 * A merged row stands for several posts (data.items, newest first) but links to one.
	 * When that one is deleted or held, the row opens the newest live post instead and
	 * counts only live posts; with none left it is dropped. Read-time only: nothing is
	 * written, so a post that comes back (a held post approved) is counted again.
	 *
	 * @param array<int,array<string,mixed>> $rows Raw notification rows.
	 * @return array<int,array<string,mixed>>
	 */
	private function resolve_space_post_rows( array $rows ): array {
		$post_ids = array();
		foreach ( $rows as $i => $row ) {
			if ( 'bn.space_new_post' !== (string) ( $row['type'] ?? '' ) ) {
				continue;
			}
			$data               = $this->decode_data( $row['data'] ?? null );
			$rows[ $i ]['data'] = $data;
			$post_ids[]         = (int) ( $row['object_id'] ?? 0 );
			foreach ( (array) ( $data['items'] ?? array() ) as $item ) {
				$post_ids[] = 'post' === (string) ( $item['t'] ?? '' ) ? (int) ( $item['i'] ?? 0 ) : 0;
			}
		}
		$post_ids = array_values( array_filter( array_unique( $post_ids ) ) );
		if ( array() === $post_ids ) {
			return $rows;
		}

		global $wpdb;
		$placeholders = implode( ', ', array_fill( 0, count( $post_ids ), '%d' ) );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $placeholders is a counted "%d, ..." list and every id is bound.
		$live = array_flip(
			array_map(
				'intval',
				(array) $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}bn_posts WHERE status = 'published' AND id IN ( {$placeholders} )", ...$post_ids ) )
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare

		$out = array();
		foreach ( $rows as $row ) {
			if ( 'bn.space_new_post' !== (string) ( $row['type'] ?? '' ) ) {
				$out[] = $row;
				continue;
			}
			$items = (array) ( $row['data']['items'] ?? array() );
			if ( array() === $items ) {
				// A row from before items were kept: its one post decides.
				if ( isset( $live[ (int) $row['object_id'] ] ) ) {
					$out[] = $row;
				}
				continue;
			}
			$items = array_values( array_filter( $items, static fn( $item ): bool => is_array( $item ) && 'post' === (string) ( $item['t'] ?? '' ) && isset( $live[ (int) ( $item['i'] ?? 0 ) ] ) ) );
			if ( array() === $items ) {
				continue;
			}
			$row['data']['items'] = $items;
			$row['object_id']     = (int) $items[0]['i'];
			$row['sender_id']     = (int) $items[0]['a'];
			$row['group_count']   = GroupedItems::people( $row['data'] );
			$out[]                = $row;
		}
		return $out;
	}

	/**
	 * Take a member who is being erased out of the rows they share with others.
	 *
	 * "Aisha and 3 others are going" stands for four people, so it stays for the other three. A row
	 * with nobody else in it is left alone: the caller deletes it by its sender.
	 *
	 * @since 1.3.5
	 *
	 * @param int $user_id The member being erased.
	 * @return bool Whether any row changed.
	 */
	public function remove_person( int $user_id ): bool {
		global $wpdb;
		$changed = false;
		$last_id = 0;
		do {
			// Reads the table once, as the delete by sender_id after it does: neither has an index.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, object_id, data FROM {$wpdb->prefix}bn_notifications WHERE id > %d AND group_count > 1 AND recipient_id <> %d AND JSON_CONTAINS( data, %s, '$.items' ) ORDER BY id LIMIT 200", $last_id, $user_id, wp_json_encode( array( 'a' => $user_id ) ) ), ARRAY_A );
			foreach ( $rows as $row ) {
				$last_id = (int) $row['id'];
				$old     = $this->decode_data( $row['data'] );
				$data    = GroupedItems::remove( $old, $user_id );
				$newest  = $data['items'][0] ?? null;
				if ( ! is_array( $newest ) ) {
					continue;
				}
				// A row that opened what the member did opens what the next person did.
				$object_id = (int) $row['object_id'];
				if ( (int) ( $newest['i'] ?? 0 ) > 0 && (int) ( $old['items'][0]['i'] ?? 0 ) === $object_id ) {
					$object_id = (int) $newest['i'];
				}
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->update(
					$wpdb->prefix . 'bn_notifications',
					array(
						'sender_id'   => (int) $newest['a'],
						'group_count' => GroupedItems::people( $data ),
						'object_id'   => $object_id,
						'data'        => (string) wp_json_encode( $data ),
					),
					array( 'id' => $last_id ),
					array( '%d', '%d', '%d', '%s' ),
					array( '%d' )
				);
				$changed = true;
			}
			$more = 200 === count( $rows );
		} while ( $more );
		return $changed;
	}

	/**
	 * Create a notification.
	 *
	 * If $data contains a non-empty group_key and an unread notification with
	 * that key already exists for the recipient, the existing row is updated
	 * (sender_id and group_count refreshed) rather than inserting a new one. On a row that
	 * reads "X and N others" the count is distinct people and the row keeps each event
	 * (see GroupedItems); `$data['item']` ( type, id ) names the thing the sender did.
	 *
	 * @param array $data Notification data: recipient_id (required), sender_id,
	 *                    type (required), object_type, object_id, group_key, data.
	 * @return int Notification ID (inserted or updated row).
	 */
	public function create( array $data ): int {
		global $wpdb;

		$recipient_id = (int) $data['recipient_id'];
		$type         = sanitize_text_field( $data['type'] ?? '' );
		// An account paused for deletion gets nothing: no bell, no email, no push. Messages are WPMediaVerse's,
		// so a pause in BuddyNext leaves their notices alone, to and from the paused member.
		$pause_counts = ! self::is_message_type( $type );
		if ( $pause_counts && \BuddyNext\Profile\AccountDeletionService::is_paused( $recipient_id ) ) {
			return 0;
		}
		$group_key = isset( $data['group_key'] ) ? sanitize_text_field( $data['group_key'] ) : null;

		// The one sender gate for every notice: nothing from a member the recipient
		// cannot see (a block either way, or the sender is hidden), or has muted or
		// restricted. Moderation and work notices always arrive.
		$sender_id = (int) ( $data['sender_id'] ?? 0 );
		if ( $sender_id > 0 && $sender_id !== $recipient_id && $this->sender_silenced( $sender_id, $recipient_id, $pause_counts ) && ! in_array( $type, $this->ungated_types(), true ) ) {
			return 0;
		}

		// Channels are independent. The per-type 'on_site' pref (Settings ->
		// Notifications) and the master in-app toggle only take the notification out
		// of the bell: email, push and the digests still need the row and the hook,
		// so it is written with in_app = 0 unless no other channel wants it either.
		// Unknown/system types default to on_site = true (NotificationPrefService::
		// default_pref), so critical notices are never suppressed; the
		// buddynext_notification_force_on_site filter lets a caller force the bell.
		$in_app = 1;
		if ( '' !== $type && ! (bool) apply_filters( 'buddynext_notification_force_on_site', false, $recipient_id, $type, $data ) ) {
			$prefs = function_exists( 'buddynext_service' ) ? buddynext_service( 'notification_prefs' ) : null;
			if ( is_object( $prefs ) && method_exists( $prefs, 'get_pref' ) ) {
				$pref     = (array) $prefs->get_pref( $recipient_id, $type );
				$channels = (array) $prefs->get_channel_prefs( $recipient_id );
				// in_app defaults ON; off only when explicitly disabled.
				if ( empty( $pref['on_site'] ) || ( array_key_exists( 'in_app', $channels ) && empty( $channels['in_app'] ) ) ) {
					if ( ! $this->delivery_wanted( $recipient_id, $type, $data ) ) {
						return 0;
					}
					$in_app         = 0;
					$data['in_app'] = false;
				}
			}
		}

		// Gate + scheduling MUST resolve before any write — including the group-merge
		// path below. Previously the merge path returned early (firing the hook) before
		// these ran, so grouped notifications bypassed buddynext_notification_should_send
		// (Pro fatigue suppression) and fired buddynext_notification_created with a
		// payload missing send_at. Resolving here makes both paths consistent.
		/**
		 * Filter whether a new notification should be persisted at all.
		 *
		 * Pro AI notification fatigue detection hooks here to suppress low-signal
		 * notifications before they reach the DB or trigger email dispatch.
		 * Returning false causes create() to silently return 0 (no notification sent).
		 *
		 * @since 1.0.0
		 *
		 * @param bool  $should  Whether to proceed with sending. Default true.
		 * @param array $payload The full $data array passed to create().
		 */
		$should_send = (bool) apply_filters( 'buddynext_notification_should_send', true, $data );
		if ( ! $should_send ) {
			return 0;
		}

		/**
		 * Filter the scheduled send time for a notification.
		 *
		 * Return a non-null ISO 8601 / MySQL datetime string to schedule the
		 * notification for deferred delivery. Pro uses this for batched digest
		 * and quiet-hours features. BuddyNext Free stores the value in the data
		 * JSON column but does not actively delay the insert.
		 *
		 * @since 1.0.0
		 *
		 * @param string|null $send_at ISO timestamp for deferred delivery, or null for immediate.
		 * @param array       $payload The full $data array passed to create().
		 */
		$send_at = apply_filters( 'buddynext_notification_send_at', null, $data );
		if ( null !== $send_at ) {
			$data['send_at'] = (string) $send_at;
		}

		// Attempt to merge into an existing unread group row within the 24-hour window.
		if ( null !== $group_key && '' !== $group_key ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$existing = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT id, sender_id, data FROM {$wpdb->prefix}bn_notifications
					 WHERE recipient_id = %d AND group_key = %s AND is_read = 0 AND in_app = %d
					   AND created_at >= UTC_TIMESTAMP() - INTERVAL 24 HOUR
					 LIMIT 1",
					$recipient_id,
					$group_key,
					$in_app
				),
				ARRAY_A
			);

			if ( null !== $existing ) {
				$existing_id = (int) $existing['id'];
				$sender_id   = (int) ( $data['sender_id'] ?? 0 );
				// The merged row points at the newest event's object, so its link opens what
				// just happened; a key that never changes object leaves it as it was.
				$object_id = (int) ( $data['object_id'] ?? 0 );

				if ( $sender_id > 0 && GroupedItems::is_people_row( $type, $data ) ) {
					// "X and N others" counts people: the row keeps who did what, and the
					// count is the distinct people in it, however the events interleave.
					$row_data = (array) json_decode( (string) $existing['data'], true );
					if ( empty( $row_data['message_grouped'] ) && ! empty( $data['data']['message_grouped'] ) ) {
						// Written before the partner sent the shared sentence: take it now.
						$row_data = $data['data'] + $row_data;
					}
					$stored = GroupedItems::add(
						$row_data,
						(int) $existing['sender_id'],
						$sender_id,
						(string) ( $data['item']['type'] ?? '' ),
						(int) ( $data['item']['id'] ?? 0 )
					);
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
					$updated = $wpdb->query(
						$wpdb->prepare(
							"UPDATE {$wpdb->prefix}bn_notifications
							 SET sender_id = %d, group_count = %d, data = %s, object_id = IF( %d > 0, %d, object_id ), created_at = UTC_TIMESTAMP()
							 WHERE id = %d",
							$sender_id,
							GroupedItems::people( $stored ),
							(string) wp_json_encode( $stored ),
							$object_id,
							$object_id,
							$existing_id
						)
					);
				} else {
					// A tally of events (reports waiting), or an event with no person. A row that carries
					// its own sentence says the newest one: the sender, the picture and the link are the
					// newest event's too, and the first person's name would outlive their account.
					$sentence = '' !== (string) ( $data['data']['message'] ?? '' ) ? (string) wp_json_encode( $data['data'] ) : '';
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
					$updated = $wpdb->query(
						$wpdb->prepare(
							"UPDATE {$wpdb->prefix}bn_notifications
							 SET sender_id = %d, group_count = group_count + 1, data = COALESCE( NULLIF( %s, '' ), data ), object_id = IF( %d > 0, %d, object_id ), created_at = UTC_TIMESTAMP()
							 WHERE id = %d",
							$sender_id,
							$sentence,
							$object_id,
							$object_id,
							$existing_id
						)
					);
				}

				// A failed merge UPDATE must not bust the cache or fire the hook for
				// a row we did not actually touch.
				if ( false === $updated ) {
					return 0;
				}

				$this->forget_counts( $recipient_id );

				$data['grouped'] = true; // Added to a notice the member has not read yet.
				/** This action is documented in includes/Notifications/NotificationService.php */
				do_action( 'buddynext_notification_created', $existing_id, $recipient_id, $data );

				return $existing_id;
			}
		}

		// A new people row starts its list with its first event.
		$first_sender = (int) ( $data['sender_id'] ?? 0 );
		if ( $first_sender > 0 && GroupedItems::is_people_row( $type, $data ) ) {
			$data['data'] = GroupedItems::add(
				(array) ( $data['data'] ?? array() ),
				0,
				$first_sender,
				(string) ( $data['item']['type'] ?? '' ),
				(int) ( $data['item']['id'] ?? 0 )
			);
		}

		// Insert a new notification row.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$inserted = $wpdb->insert(
			$wpdb->prefix . 'bn_notifications',
			array(
				'recipient_id' => $recipient_id,
				'sender_id'    => isset( $data['sender_id'] ) ? (int) $data['sender_id'] : null,
				'type'         => sanitize_text_field( $data['type'] ?? '' ),
				'object_type'  => isset( $data['object_type'] ) ? sanitize_key( $data['object_type'] ) : null,
				'object_id'    => isset( $data['object_id'] ) ? (int) $data['object_id'] : null,
				'group_key'    => $group_key,
				'group_count'  => 1,
				'data'         => isset( $data['data'] ) ? wp_json_encode( $data['data'] ) : null,
				'is_read'      => 0,
				'in_app'       => $in_app,
				// UTC write (not the column's local-time default) so the bell's
				// relative times are correct on any server timezone.
				'created_at'   => current_time( 'mysql', true ),
			),
			array( '%d', '%d', '%s', '%s', '%d', '%s', '%d', '%s', '%d', '%d', '%s' )
		);

		// A failed insert must not bust the cache, fire the listener, or return a
		// fake id — that would dispatch an email for a notification that doesn't exist.
		if ( false === $inserted ) {
			return 0;
		}

		$this->forget_counts( $recipient_id );

		$notif_id = (int) $wpdb->insert_id;

		/**
		 * Fires after a new notification row is inserted.
		 *
		 * EmailDispatchListener hooks here to send transactional emails.
		 * Third-party integrations (e.g. mobile push) may also hook here.
		 *
		 * @param int   $notif_id     Notification row ID.
		 * @param int   $recipient_id Recipient user ID.
		 * @param array $data         Original $data array passed to create().
		 */
		do_action( 'buddynext_notification_created', $notif_id, $recipient_id, $data );

		return $notif_id;
	}

	/**
	 * Whether a channel other than the bell wants this notification.
	 *
	 * @param int    $recipient_id Recipient.
	 * @param string $type         Notification type key.
	 * @param array  $data         The payload passed to create().
	 * @return bool
	 */
	public function delivery_wanted( int $recipient_id, string $type, array $data ): bool {
		/**
		 * Filter whether a member with In-app off still gets this notification on
		 * another channel. False writes no row and fires no hook. Pro's push answers here.
		 *
		 * @param bool   $wanted       True when the member's email settings want it.
		 * @param int    $recipient_id Recipient.
		 * @param string $type         Notification type key.
		 * @param array  $data         The payload passed to create().
		 */
		return (bool) apply_filters(
			'buddynext_notification_delivery_wanted',
			buddynext_service( 'notification_prefs' )->email_wanted( $recipient_id, $type ),
			$recipient_id,
			$type,
			$data
		);
	}

	/**
	 * Mark a notification as read, with the unread rows it is shown grouped with.
	 *
	 * The list folds unread rows of one type about one object into a single entry
	 * ("8 people reacted", see group_page()); reading that entry reads all of them, on
	 * any page, from every door (row, button, REST, the app). Callers lower their badge
	 * by the returned count, never by what one page showed.
	 * Only the recipient may mark their own notifications as read.
	 *
	 * @param int $notif_id    Notification ID.
	 * @param int $user_id     User requesting the read-mark.
	 * @return int|WP_Error Rows that went from unread to read (0 when it was already read).
	 */
	public function mark_read( int $notif_id, int $user_id ): int|WP_Error {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT recipient_id, type, object_type, object_id, is_read, data FROM {$wpdb->prefix}bn_notifications WHERE id = %d",
				$notif_id
			),
			ARRAY_A
		);

		$recipient_id = (int) ( $row['recipient_id'] ?? 0 );
		if ( 0 === $recipient_id || $recipient_id !== $user_id ) {
			return new WP_Error(
				'forbidden',
				__( 'You cannot mark this notification as read.', 'buddynext' ),
				array( 'status' => 403 )
			);
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$marked = (int) $wpdb->update(
			$wpdb->prefix . 'bn_notifications',
			array( 'is_read' => 1 ),
			array( 'id' => $notif_id ),
			array( '%d' ),
			array( '%d' )
		);

		// Its group: the same key group_page() folds on (type, object, unread).
		$object_id = (int) $row['object_id'];
		if ( 0 === (int) $row['is_read'] && $object_id > 0 && ! in_array( (string) $row['type'], self::ungroupable_types(), true ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- recipient-scoped, on the bell index.
			$marked += (int) $wpdb->query(
				$wpdb->prepare(
					"UPDATE {$wpdb->prefix}bn_notifications SET is_read = 1
					 WHERE recipient_id = %d AND is_read = 0 AND in_app = 1 AND type = %s AND object_type <=> %s AND object_id = %d",
					$user_id,
					(string) $row['type'],
					$row['object_type'],
					$object_id
				)
			);
		}

		$this->forget_counts( $user_id );

		if ( 0 === (int) $row['is_read'] ) {
			self::mark_forum_rows_read( $user_id, $row );
		}

		return $marked;
	}

	/**
	 * One read state: a forum row read in this inbox is read in Jetonomy's own
	 * notifications list too.
	 *
	 * The Jetonomy rows behind the bell row are its contract `notification_id`, every
	 * reply kept in a grouped row's items, and any row of the same type about the same
	 * object (votes, join requests, merged into one bell row). One SELECT, then one
	 * Notification::mark_read_for_user(), which fires no hook, so Jetonomy never echoes
	 * the read back here (its own read hook, jetonomy_community_notification_read,
	 * fires only from mark_read_for_object(), deliberately not called). A grouped row
	 * keeps at most 50 items (GroupedItems::CAP): replies beyond that stay unread in
	 * Jetonomy. Un-reading here does not un-read there; Jetonomy has no API for it.
	 *
	 * @param int                 $user_id The member who read it (the recipient).
	 * @param array<string,mixed> $row     The bell row: type, object_type, object_id, data.
	 * @return void
	 */
	private static function mark_forum_rows_read( int $user_id, array $row ): void {
		$type = (string) $row['type'];
		if ( ! str_starts_with( $type, 'jetonomy.' ) || ! class_exists( '\Jetonomy\Models\Notification' ) || ! function_exists( '\Jetonomy\table' ) ) {
			return;
		}

		$data      = (array) json_decode( (string) $row['data'], true );
		$ids       = array( (int) ( $data['notification_id'] ?? 0 ) );
		$reply_ids = array();
		foreach ( (array) ( $data['items'] ?? array() ) as $item ) {
			if ( is_array( $item ) && 'reply' === (string) ( $item['t'] ?? '' ) && (int) ( $item['i'] ?? 0 ) > 0 ) {
				$reply_ids[] = (int) $item['i'];
			}
		}

		$where  = array();
		$params = array( $user_id );
		$object = (string) $row['object_type'];
		if ( (int) $row['object_id'] > 0 && str_starts_with( $object, 'jetonomy_' ) ) {
			$where[] = '( type = %s AND object_type = %s AND object_id = %d )';
			array_push( $params, substr( $type, 9 ), substr( $object, 9 ), (int) $row['object_id'] );
		}
		if ( $reply_ids ) {
			$where[] = "( object_type = 'reply' AND object_id IN (" . implode( ',', array_fill( 0, count( $reply_ids ), '%d' ) ) . ') )';
			$params  = array_merge( $params, $reply_ids );
		}

		if ( $where ) {
			global $wpdb;
			// Jetonomy's table name and fixed fragments; every value is a placeholder.
			$sql = 'SELECT id FROM ' . \Jetonomy\table( 'notifications' ) . ' WHERE user_id = %d AND is_read = 0 AND ( ' . implode( ' OR ', $where ) . ' )';
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
			$ids = array_merge( $ids, array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( $sql, $params ) ) ) );
		}

		\Jetonomy\Models\Notification::mark_read_for_user( $user_id, $ids );
	}

	/**
	 * Mark one member's notifications about one object read.
	 *
	 * For a partner plugin that knows the member has read the thing itself (opened
	 * the conversation): only that member's rows change, so another recipient of
	 * the same object keeps theirs unread. Uses the object_ref index.
	 *
	 * @since 1.2.4
	 *
	 * @param string $object_type Stored object type (e.g. 'jetonomy_message').
	 * @param int    $object_id   Object id.
	 * @param int    $user_id     The member who read it.
	 * @return int Rows marked read.
	 */
	public function mark_read_for_object( string $object_type, int $object_id, int $user_id ): int {
		if ( '' === $object_type || $object_id <= 0 || $user_id <= 0 ) {
			return 0;
		}

		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$marked = (int) $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->prefix}bn_notifications
				 SET is_read = 1
				 WHERE object_type = %s AND object_id = %d AND recipient_id = %d AND is_read = 0",
				$object_type,
				$object_id,
				$user_id
			)
		);

		if ( $marked > 0 ) {
			$this->forget_counts( $user_id );
		}

		return $marked;
	}

	/**
	 * Who a waiting message email is from: the newest writer, or 0 when the email must not go (the chat was read, or
	 * that writer is blocked, muted, restricted or hidden by now).
	 *
	 * @since 1.3.6
	 *
	 * @param int $notif_id     Notification.
	 * @param int $recipient_id Reader.
	 * @return int Member id, or 0.
	 */
	public function unread_message_sender( int $notif_id, int $recipient_id ): int {
		global $wpdb;

		// shortcut: the row keeps the newest writer only, so a group chat whose newest writer was just blocked sends no email for the others; keep every writer on the row if that is missed.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$sender_id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT sender_id FROM {$wpdb->prefix}bn_notifications WHERE id = %d AND is_read = 0", $notif_id ) );

		return $sender_id > 0 && ! $this->sender_silenced( $sender_id, $recipient_id, false ) ? $sender_id : 0;
	}

	/**
	 * Mark a single notification unread (ownership-checked).
	 *
	 * The inverse of mark_read(): lets a member restore a notification to the
	 * unread state (a standard affordance on mainstream notification centres).
	 * Busts the per-user unread-count cache so the badge reflects the change.
	 *
	 * @param int $notif_id Notification id.
	 * @param int $user_id  Current user id (must own the notification).
	 * @return true|WP_Error True on success, WP_Error(403) when not the owner.
	 */
	public function mark_unread( int $notif_id, int $user_id ): bool|WP_Error {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$recipient_id = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT recipient_id FROM {$wpdb->prefix}bn_notifications WHERE id = %d",
				$notif_id
			)
		);

		if ( 0 === $recipient_id || $recipient_id !== $user_id ) {
			return new WP_Error(
				'forbidden',
				__( 'You cannot mark this notification as unread.', 'buddynext' ),
				array( 'status' => 403 )
			);
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update(
			$wpdb->prefix . 'bn_notifications',
			array( 'is_read' => 0 ),
			array( 'id' => $notif_id ),
			array( '%d' ),
			array( '%d' )
		);

		$this->forget_counts( $user_id );

		return true;
	}

	/**
	 * Delete a single notification belonging to the given user.
	 *
	 * Returns a WP_Error with status 403 when the notification does not belong
	 * to $user_id so that the REST layer can propagate the correct HTTP code.
	 *
	 * @param int $notif_id Notification row ID.
	 * @param int $user_id  Requesting user ID.
	 * @return true|WP_Error
	 */
	public function delete( int $notif_id, int $user_id ): bool|WP_Error {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$recipient_id = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT recipient_id FROM {$wpdb->prefix}bn_notifications WHERE id = %d",
				$notif_id
			)
		);

		if ( 0 === $recipient_id || $recipient_id !== $user_id ) {
			return new WP_Error(
				'forbidden',
				__( 'You cannot delete this notification.', 'buddynext' ),
				array( 'status' => 403 )
			);
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->delete(
			$wpdb->prefix . 'bn_notifications',
			array( 'id' => $notif_id ),
			array( '%d' )
		);

		$this->forget_counts( $user_id );

		return true;
	}

	/**
	 * Delete several of a member's own notifications in one go.
	 *
	 * One statement, scoped to the member: an id that belongs to someone else (or
	 * to nobody) simply matches no row, so the count says how many were theirs.
	 *
	 * @since 1.2.5
	 *
	 * @param int[] $ids     Notification ids (at most 200 are used).
	 * @param int   $user_id The member deleting them.
	 * @return int Rows deleted.
	 */
	public function delete_many( array $ids, int $user_id ): int {
		global $wpdb;

		$ids = array_slice( array_values( array_unique( array_filter( array_map( 'absint', $ids ) ) ) ), 0, 200 );
		if ( $user_id <= 0 || empty( $ids ) ) {
			return 0;
		}

		$in = implode( ',', $ids );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $in is an int-mapped id list.
		$deleted = $wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->prefix}bn_notifications WHERE recipient_id = %d AND id IN ({$in})",
				$user_id
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$this->forget_counts( $user_id );

		return is_int( $deleted ) ? $deleted : 0;
	}

	/**
	 * Mark all of a user's notifications as read.
	 *
	 * @param int $user_id User whose notifications to mark.
	 */
	public function mark_all_read( int $user_id ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update(
			$wpdb->prefix . 'bn_notifications',
			array( 'is_read' => 1 ),
			// A row outside the bell stays unread for the digest: this member never saw it.
			array(
				'recipient_id' => $user_id,
				'is_read'      => 0,
				'in_app'       => 1,
			),
			array( '%d' ),
			array( '%d', '%d', '%d' )
		);

		// Marking everything read is a stronger engagement than merely viewing, so
		// it also clears the "unseen" badge — advance last-seen alongside is_read so
		// the bell drops to 0 (viewing alone only marks seen; this does both).
		update_user_meta( $user_id, self::LAST_SEEN_META, current_time( 'mysql', true ) );

		$this->forget_counts( $user_id );

		// One read state: the forum rows this inbox shows are read in Jetonomy's own
		// list too. Its mark_all_read() fires no hook, so nothing echoes back here.
		if ( IntegrationNotificationListener::adopted( 'jetonomy' ) && class_exists( '\Jetonomy\Models\Notification' ) ) {
			\Jetonomy\Models\Notification::mark_all_read( $user_id );
		}
	}

	/**
	 * Return the unread notification count for a user.
	 *
	 * @param int $user_id User to query.
	 * @return int
	 */
	public function unread_count( int $user_id ): int {
		$cache_key = "unread_{$user_id}";
		$cached    = wp_cache_get( $cache_key, self::CACHE_GROUP );

		if ( false !== $cached ) {
			return (int) $cached;
		}

		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$count = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->prefix}bn_notifications
				 WHERE recipient_id = %d AND is_read = 0" . $this->bell_rows_sql( $user_id ), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- fixed literals from bell_rows_sql().
				$user_id
			)
		);

		// What the bell's list would drop (a partner hides the row) is not news either.
		$count = max( 0, $count - count( $this->hidden_rows( $user_id ) ) );

		wp_cache_set( $cache_key, $count, self::CACHE_GROUP, self::CACHE_TTL );

		return $count;
	}

	/**
	 * Usermeta key holding the GMT timestamp a user last VIEWED their
	 * notifications list. Drives the "seen" badge (distinct from per-item read).
	 */
	private const LAST_SEEN_META = 'bn_notifications_last_seen';

	/**
	 * Mark the whole notifications list as SEEN for a user.
	 *
	 * "Seen" is deliberately separate from "read": viewing the list clears the
	 * bell/nav badge (every mainstream app does this) but must NOT flip rows to
	 * is_read=1 — that would empty the Unread tab the instant the page opens and
	 * defeat Mark-unread. So this only advances a per-user "last seen" timestamp;
	 * per-item read state stays driven by an explicit click (mark_read) or the
	 * explicit "Mark all read" button.
	 *
	 * @param int $user_id User who viewed their notifications list.
	 * @return void
	 */
	public function mark_seen( int $user_id ): void {
		update_user_meta( $user_id, self::LAST_SEEN_META, current_time( 'mysql', true ) );
		$this->forget_counts( $user_id );
	}

	/**
	 * Return the UNSEEN notification count for a user — the badge number.
	 *
	 * Counts notifications created after the user last viewed the list
	 * (mark_seen). This is what the bell / nav / app badge shows: it drops to 0
	 * when the member opens notifications and climbs again as new ones arrive,
	 * WITHOUT marking anything read. The Unread tab keeps using unread_count()
	 * (is_read = 0), so the two are intentionally independent.
	 *
	 * Only rows that are also still unread count: something the member already
	 * read at its source (opened the conversation in the partner plugin) is not
	 * news, and a badge that sent them to the bell to find nothing new was the
	 * complaint (owner decision 2026-10-06).
	 *
	 * @param int $user_id User to query.
	 * @return int
	 */
	public function unseen_count( int $user_id ): int {
		$cache_key = "unseen_{$user_id}";
		$cached    = wp_cache_get( $cache_key, self::CACHE_GROUP );

		if ( false !== $cached ) {
			return (int) $cached;
		}

		$last_seen = (string) get_user_meta( $user_id, self::LAST_SEEN_META, true );
		if ( '' === $last_seen ) {
			// Never opened the list — everything is unseen.
			$last_seen = '1970-01-01 00:00:00';
		}

		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$count = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->prefix}bn_notifications
				 WHERE recipient_id = %d AND created_at > %s AND is_read = 0" . $this->bell_rows_sql( $user_id ), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- fixed literals from bell_rows_sql().
				$user_id,
				$last_seen
			)
		);

		$count -= count(
			array_filter(
				$this->hidden_rows( $user_id ),
				static fn( array $row ): bool => $row['created_at'] > $last_seen
			)
		);
		$count  = max( 0, $count );

		wp_cache_set( $cache_key, $count, self::CACHE_GROUP, self::CACHE_TTL );

		return $count;
	}

	/**
	 * Return a paginated list of notifications for a user.
	 *
	 * Supports two paging modes that are mutually exclusive:
	 *   - Cursor (default, backward-compatible): pass $cursor to keyset-paginate
	 *     on created_at|id. next_cursor in the return points to the next page.
	 *   - Offset: pass a non-null $offset (and leave $cursor null) to page by
	 *     LIMIT/OFFSET, which the notifications index uses for numbered/“load
	 *     more” paging alongside a separate count query. next_cursor is null in
	 *     offset mode.
	 *
	 * The optional $filter narrows by read-state: 'all' (default), 'unread', or
	 * 'read'. Unknown values fall back to 'all'.
	 *
	 * @param int         $user_id  Recipient user ID.
	 * @param string|null $cursor   Opaque pagination cursor (cursor mode).
	 * @param int         $per_page Notifications per page (max 50).
	 * @param string      $filter   Read-state filter: 'all', 'unread', 'read'.
	 * @param int|null    $offset   Offset for LIMIT/OFFSET paging (offset mode).
	 * @return array{items: array[], next_cursor: string|null}
	 */
	/**
	 * Normalise a caller-supplied `since` into a UTC MySQL datetime.
	 *
	 * Accepts what a client would naturally send: an ISO-8601 timestamp (what
	 * this API hands back as created_at_gmt) or a Unix epoch. Anything it cannot
	 * parse returns null and the bound is simply not applied — a malformed
	 * timestamp must never be interpreted as "since the epoch" and dump the
	 * member's entire history, nor as "since now" and silently return nothing.
	 *
	 * @since 1.1.3
	 *
	 * @param string|null $since Raw parameter.
	 * @return string|null `Y-m-d H:i:s` in UTC, or null when absent/unparseable.
	 */
	private function normalize_since( ?string $since ): ?string {
		$since = null === $since ? '' : trim( $since );
		if ( '' === $since ) {
			return null;
		}

		if ( \BuddyNext\Support\Text::is_digits( $since ) ) {
			return gmdate( 'Y-m-d H:i:s', (int) $since );
		}

		$ts = strtotime( $since );

		return false === $ts ? null : gmdate( 'Y-m-d H:i:s', $ts );
	}

	/**
	 * Fetch a paginated slice of a member's notifications, newest first.
	 *
	 * Supports two paging modes — keyset (cursor) and LIMIT/OFFSET — plus a filter
	 * and a `since` delta bound that composes with paging so an app can poll for
	 * only what changed after its last sync. Passing $offset selects offset mode
	 * and takes precedence over $cursor.
	 *
	 * @param int         $user_id  Recipient user ID.
	 * @param string|null $cursor   Opaque keyset cursor from a previous page, or null for the first page.
	 * @param int         $per_page Page size (capped at 50).
	 * @param string      $filter   Filter slug: 'all', 'unread', 'read', or an inbox tab key (TAB_TYPES / SOURCE_TABS).
	 * @param int|null    $offset   Row offset; when non-null, pages by LIMIT/OFFSET instead of by cursor.
	 * @param string|null $since    Only items created strictly after this timestamp (any strtotime-parseable value), or null.
	 * @return array{items:array<int,array<string,mixed>>,next_cursor:string|null} Hydrated rows and the cursor for the next page (null when none/offset mode).
	 */
	public function list_for_user( int $user_id, ?string $cursor = null, int $per_page = self::DEFAULT_LIMIT, string $filter = 'all', ?int $offset = null, ?string $since = null ): array {
		global $wpdb;

		$per_page      = min( $per_page, 50 );
		$filter_where  = $this->filter_where( $filter, $user_id );
		$use_offset    = null !== $offset;
		$cursor_data   = $use_offset ? null : $this->decode_cursor( $cursor );
		$cursor_where  = '';
		$cursor_params = array();

		/*
		 * `since` is a DELTA bound, and it composes with paging rather than
		 * replacing it: an app asks "what changed after my last sync" and still
		 * pages if the answer is large. Without it the only way to poll was to
		 * walk the list newest-first and stop at a known id, which means fetching
		 * and discarding rows the client already had on every poll.
		 *
		 * Compared strictly greater-than so passing back the newest created_at
		 * from the previous response returns only what arrived after it, never a
		 * duplicate of the boundary row.
		 */
		$since_where  = '';
		$since_params = array();
		$since_gmt    = $this->normalize_since( $since );
		if ( null !== $since_gmt ) {
			$since_where  = 'AND created_at > %s';
			$since_params = array( $since_gmt );
		}

		if ( null !== $cursor_data ) {
			$cursor_where  = 'AND (created_at < %s OR (created_at = %s AND id < %d))';
			$cursor_params = array( $cursor_data['created_at'], $cursor_data['created_at'], $cursor_data['id'] );
		}

		// Offset mode pages by LIMIT/OFFSET; cursor mode fetches per_page+1 to
		// derive has_more. The trailing tail params differ between the two.
		$tail_params = $use_offset
			? array( $per_page, max( 0, $offset ) )
			: array( $per_page + 1 );
		$limit_sql   = $use_offset ? 'LIMIT %d OFFSET %d' : 'LIMIT %d';

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$wpdb->prefix}bn_notifications
				 WHERE recipient_id = %d
				   {$filter_where}
				   {$since_where}
				   {$cursor_where}
				 ORDER BY created_at DESC, id DESC
				 {$limit_sql}",
				...array_merge( array( $user_id ), $since_params, $cursor_params, $tail_params )
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		$rows = (array) $rows;

		// In offset mode the SQL already applied the page size, so there is no
		// trailing sentinel row to trim and no cursor to emit.
		if ( $use_offset ) {
			return array(
				'items'       => $this->group_page( array_map( array( $this, 'hydrate' ), $this->filter_resolvable( $rows ) ) ),
				'next_cursor' => null,
			);
		}

		$has_more = count( $rows ) > $per_page;

		if ( $has_more ) {
			$rows = array_slice( $rows, 0, $per_page );
		}

		// Compute the cursor from the TRUE page boundary before the existence filter
		// runs, so paging advances by the real last row even if it is an orphan that
		// gets hidden — otherwise the next page would re-fetch from a stale point.
		$next_cursor = null;
		if ( $has_more && ! empty( $rows ) ) {
			$last        = end( $rows );
			$next_cursor = base64_encode( $last['created_at'] . '|' . $last['id'] ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		}

		$items = $this->group_page( array_map( array( $this, 'hydrate' ), $this->filter_resolvable( $rows ) ) );

		return array(
			'items'       => $items,
			'next_cursor' => $next_cursor,
		);
	}

	/**
	 * Fetch a single notification by id in the canonical hydrated shape, or null.
	 *
	 * Lets consumers (e.g. the Pro push dispatcher) read a notification row
	 * without querying bn_notifications directly.
	 *
	 * @param int $id Notification id.
	 * @return array<string,mixed>|null
	 */
	public function get( int $id ): ?array {
		if ( $id <= 0 ) {
			return null;
		}

		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$row = $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM {$wpdb->prefix}bn_notifications WHERE id = %d", $id ),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		return is_array( $row ) ? $this->hydrate( $row ) : null;
	}

	/**
	 * Collapse repeats of the same event within a page into one item.
	 *
	 * READ-TIME grouping: every notification keeps its own row. Nothing is merged
	 * in the database, so WHO and WHEN survive, a collapsed entry can be expanded
	 * back into the individual notifications, per-item read state still works, and
	 * a change to how things group needs no migration. Collapsing at write time -
	 * minting a shared group_key - would have been cheaper to read and would have
	 * destroyed all four.
	 *
	 * Grouped by (type, object_type, object_id, read state): "8 people asked to join
	 * Design Guild" is one entry, while a join request and a join for the same space
	 * stay apart because their types differ, and a read notification is history that
	 * a new one on the same object never folds into.
	 *
	 * Everything groups by default and types opt OUT through the filter. That way
	 * the next high-volume notification somebody adds is collapsed on the day it
	 * ships, instead of being discovered later as a wall of identical rows - which
	 * is exactly how this was found.
	 *
	 * Scope worth knowing: grouping is per PAGE. Repeats spanning a page boundary
	 * stay separate, because the alternative is aggregating in SQL, which breaks
	 * the keyset cursor this list pages on. The visible item count therefore
	 * varies per page; the cursor still advances by ROWS, so nothing is skipped.
	 * Mark-read is NOT page-bound: reading an entry reads every unread row of its
	 * group, on any page, and reports that count (mark_read()), so group_size is
	 * for display only.
	 *
	 * @param array<int,array<string,mixed>> $items Hydrated notifications, newest first.
	 * @return array<int,array<string,mixed>>
	 */
	private function group_page( array $items ): array {
		$ungroupable = self::ungroupable_types();

		$grouped = array();
		$index   = array();

		foreach ( $items as $item ) {
			$type      = (string) ( $item['type'] ?? '' );
			$object_id = (int) ( $item['object_id'] ?? 0 );

			// No object to group ON, or the type opted out: passes through whole.
			if ( $object_id <= 0 || in_array( $type, $ungroupable, true ) ) {
				$grouped[] = $item;
				continue;
			}

			// Read and unread never share a group: a notification the reader has seen is
			// history, and a new one on the same object is its own entry. Folding them
			// read "Sofia and 1 other" for one new person and hid what was new.
			$key = $type . '|' . (string) ( $item['object_type'] ?? '' ) . '|' . $object_id . '|' . ( empty( $item['is_read'] ) ? 'unread' : 'read' );

			if ( ! isset( $index[ $key ] ) ) {
				// The NEWEST occurrence represents the group - it is already first,
				// because the query orders created_at DESC - so the group sorts by
				// its most recent activity, which is what a reader expects.
				$item['group_size']   = 1;
				$item['group_ids']    = array( (int) $item['id'] );
				$item['group_actors'] = array();
				if ( ! empty( $item['sender_id'] ) ) {
					$item['group_actors'][] = (int) $item['sender_id'];
				}

				$index[ $key ] = count( $grouped );
				$grouped[]     = $item;
				continue;
			}

			$at = $index[ $key ];
			++$grouped[ $at ]['group_size'];
			$grouped[ $at ]['group_ids'][] = (int) $item['id'];

			// Distinct actors, in the order they last acted. The collapsed row shows
			// their avatars, so a repeat actor must not appear twice.
			$sender = (int) ( $item['sender_id'] ?? 0 );
			if ( $sender > 0 && ! in_array( $sender, $grouped[ $at ]['group_actors'], true ) ) {
				$grouped[ $at ]['group_actors'][] = $sender;
			}
		}

		return $grouped;
	}

	/**
	 * Notification types that never fold into a group, in the list or in mark-read.
	 *
	 * @return string[]
	 */
	private static function ungroupable_types(): array {
		/**
		 * Notification types that must NEVER collapse.
		 *
		 * A type belongs here when each occurrence is individually actionable or
		 * individually meaningful - a direct message is not "3 messages", it is
		 * three things you have to read.
		 *
		 * @since 1.1.6
		 *
		 * @param string[] $types Type slugs excluded from grouping.
		 */
		return (array) apply_filters( 'buddynext_notification_ungroupable_types', array() );
	}

	/**
	 * Map a raw bn_notifications row into the canonical notification shape.
	 *
	 * @param array<string,mixed> $r Raw row.
	 * @return array<string,mixed>
	 */
	private function hydrate( array $r ): array {
		return array(
			'id'          => (int) $r['id'],
			'sender_id'   => isset( $r['sender_id'] ) ? (int) $r['sender_id'] : null,
			'type'        => $r['type'],
			'object_type' => $r['object_type'],
			'object_id'   => isset( $r['object_id'] ) ? (int) $r['object_id'] : null,
			'group_key'   => $r['group_key'],
			'group_count' => (int) $r['group_count'],
			'is_read'     => (bool) $r['is_read'],
			'created_at'  => $r['created_at'],
			// The data payload carries type-specific fields (message, url, emoji…)
			// that NotificationMessageService::compose() and the hub/REST consumers
			// read to render partner-mirrored (jt.*, suite.*) and data-driven
			// notifications. It was historically dropped here, so those types fell
			// back to generic copy + a home_url() link. Hydrated so every consumer
			// gets the real payload — this is the C2.1 fix.
			'data'        => $this->decode_data( $r['data'] ?? null ),
		);
	}

	/**
	 * Decode a notification's stored data payload into an array.
	 *
	 * The `bn_notifications.data` column holds a JSON blob of type-specific
	 * fields. Returned as a decoded array so callers receive a structured
	 * payload rather than a raw JSON string (an already-array value passes
	 * through unchanged).
	 *
	 * @param mixed $raw Raw JSON string (or array) from bn_notifications.data.
	 * @return array<string,mixed> Decoded payload, or an empty array.
	 */
	private function decode_data( $raw ): array {
		if ( is_array( $raw ) ) {
			return $raw;
		}
		if ( is_string( $raw ) && '' !== $raw ) {
			$decoded = json_decode( $raw, true );
			if ( is_array( $decoded ) ) {
				return $decoded;
			}
		}
		return array();
	}

	/**
	 * Inbox page size on /notifications/.
	 */
	public const INBOX_PER_PAGE = 25;

	/**
	 * The inbox tabs this site offers. No Messages tab while messaging is off
	 * in WPMediaVerse, and no Reactions tab while the owner has reactions off
	 * (the tab, and its "No reactions yet" empty state, would promise something
	 * the community does not have). Reaction rows from before stay under All.
	 *
	 * @return string[]
	 */
	public static function inbox_filters(): array {
		$filters = array( 'all', 'unread', 'mention', 'reaction', 'comment', 'follow', 'space', 'message' );
		if ( ! \BuddyNext\Messages\MessagesData::entry_enabled() ) {
			$filters = array_values( array_diff( $filters, array( 'message' ) ) );
		}
		if ( function_exists( 'buddynext_feature_enabled' ) && ! buddynext_feature_enabled( 'reactions' ) ) {
			$filters = array_values( array_diff( $filters, array( 'reaction' ) ) );
		}
		foreach ( self::SOURCE_TABS as $tab => $source ) {
			if ( IntegrationNotificationListener::adopted( $source ) ) {
				$filters[] = $tab;
			}
		}
		return $filters;
	}

	/**
	 * One inbox page: the rows and the total for a tab.
	 *
	 * Shared by the inbox template and PageRouter, which must know BEFORE any
	 * output whether /notifications/page/N/ is past the end (a real 404).
	 *
	 * Every tab pages in SQL (its type set is part of the WHERE) and counts with
	 * count_for_user(), so an old mention is still under Mentions however many newer
	 * notifications of other types arrived after it.
	 *
	 * @param int    $user_id Inbox owner.
	 * @param string $filter  Tab key; anything not in inbox_filters() reads as 'all'.
	 * @param int    $page    1-based page number.
	 * @param bool   $rows    False when only the total is needed (the router).
	 * @return array{filter:string, page:int, per_page:int, items:array<int,array<string,mixed>>, total:int}
	 */
	public function inbox_page( int $user_id, string $filter, int $page, bool $rows = true ): array {
		$filter = in_array( $filter, self::inbox_filters(), true ) ? $filter : 'all';
		$page   = max( 1, $page );
		$offset = ( $page - 1 ) * self::INBOX_PER_PAGE;
		$items  = array();

		$total = $this->count_for_user( $user_id, $filter );
		if ( $rows ) {
			$listed = $this->list_for_user( $user_id, null, self::INBOX_PER_PAGE, $filter, $offset );
			$items  = $listed['items'] ?? array();
		}

		return array(
			'filter'   => $filter,
			'page'     => $page,
			'per_page' => self::INBOX_PER_PAGE,
			'items'    => $items,
			'total'    => $total,
		);
	}

	/**
	 * Count a user's notifications, optionally narrowed by read-state.
	 *
	 * The 'unread' filter reuses the cached unread_count() path; 'all' and
	 * 'read' run an indexed COUNT. Powers the notifications index tab totals.
	 *
	 * @param int    $user_id Recipient user ID.
	 * @param string $filter  'all', 'unread', 'read', or an inbox tab key.
	 * @return int
	 */
	public function count_for_user( int $user_id, string $filter = 'all' ): int {
		if ( 'unread' === $filter ) {
			return $this->unread_count( $user_id );
		}

		global $wpdb;
		$filter_where = $this->filter_where( $filter, $user_id );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$total = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->prefix}bn_notifications
				 WHERE recipient_id = %d {$filter_where}",
				$user_id
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		// Subtract the rows the list drops: read ones for 'read'; both states for 'all' and a tab (its types only).
		$hidden = $this->hidden_rows( $user_id, true );
		if ( 'read' === $filter ) {
			return max( 0, $total - count( $hidden ) );
		}
		$hidden += $this->hidden_rows( $user_id );
		if ( 'all' !== $filter ) {
			$hidden = array_filter( $hidden, static fn( array $row ): bool => self::tab_of_type( $row['type'] ) === $filter );
		}
		return max( 0, $total - count( $hidden ) );
	}

	/**
	 * Count the notifications a member's list shows from a time window, the "This
	 * week" figures: the bell's own SQL rule (bell_rows_sql()) minus the rows its list
	 * drops in PHP (hidden_rows()), so a count never includes a row the list hides.
	 *
	 * @param int       $user_id Recipient user ID.
	 * @param int       $from    Window start, Unix time (inclusive).
	 * @param int       $to      Window end, Unix time (exclusive); 0 for now.
	 * @param bool|null $read    True for read rows only, false for unread only, null for both.
	 * @return int
	 */
	public function count_between( int $user_id, int $from, int $to = 0, ?bool $read = null ): int {
		global $wpdb;

		$from_sql = gmdate( 'Y-m-d H:i:s', $from );
		$to_sql   = gmdate( 'Y-m-d H:i:s', $to > 0 ? $to : time() + 1 );
		$state    = null === $read ? '' : ( $read ? ' AND is_read = 1' : ' AND is_read = 0' );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$total = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->prefix}bn_notifications
				 WHERE recipient_id = %d AND created_at >= %s AND created_at < %s" . $state . $this->bell_rows_sql( $user_id ), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- fixed literals ($state, bell_rows_sql()).
				$user_id,
				$from_sql,
				$to_sql
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		$hidden = array();
		if ( false !== $read ) {
			$hidden += $this->hidden_rows( $user_id, true );
		}
		if ( true !== $read ) {
			$hidden += $this->hidden_rows( $user_id );
		}
		$hidden = array_filter( $hidden, static fn( array $row ): bool => $row['created_at'] >= $from_sql && $row['created_at'] < $to_sql );

		return max( 0, $total - count( $hidden ) );
	}

	/**
	 * Unread counts per notifications-page tab (TAB_TYPES) plus the Unread tab's
	 * total: the badges the web page and the app show. One query.
	 *
	 * @param int $user_id Recipient user ID.
	 * @return array<string,int> tab => unread count ('unread' = all types).
	 */
	public function unread_counts_by_tab( int $user_id ): array {
		$by_type = $this->unread_counts_by_type( $user_id );
		$tabs    = array( 'unread' => array_sum( array_map( 'intval', $by_type ) ) );
		foreach ( array_merge( array_keys( self::TAB_TYPES ), array_keys( self::SOURCE_TABS ) ) as $tab ) {
			$tabs[ $tab ] = 0;
		}
		foreach ( $by_type as $type => $count ) {
			$tab = self::tab_of_type( (string) $type );
			if ( '' !== $tab ) {
				$tabs[ $tab ] += (int) $count;
			}
		}
		return $tabs;
	}

	/**
	 * Return a map of notification type slug to unread count for a user.
	 *
	 * Drives the per-type badges on the notifications index. Types with zero
	 * unread notifications are omitted from the map.
	 *
	 * @param int $user_id Recipient user ID.
	 * @return array<string,int> type => unread count.
	 */
	public function unread_counts_by_type( int $user_id ): array {
		// Per-type grouped scan on the notification bell, uncached and re-run on every
		// bell render. Memo it under the same 30s TTL as unread_count, and bust it at the
		// same choke points (see forget_counts).
		$cache_key = "unread_by_type_{$user_id}";
		$cached    = wp_cache_get( $cache_key, self::CACHE_GROUP );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT type, COUNT(*) AS cnt FROM {$wpdb->prefix}bn_notifications
				 WHERE recipient_id = %d AND is_read = 0" . $this->bell_rows_sql( $user_id ) . ' GROUP BY type', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- fixed literals from bell_rows_sql().
				$user_id
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		$counts = array();
		foreach ( (array) $rows as $row ) {
			$counts[ (string) $row['type'] ] = (int) $row['cnt'];
		}
		foreach ( $this->hidden_rows( $user_id ) as $row ) {
			if ( isset( $counts[ $row['type'] ] ) && --$counts[ $row['type'] ] <= 0 ) {
				unset( $counts[ $row['type'] ] );
			}
		}

		wp_cache_set( $cache_key, $counts, self::CACHE_GROUP, self::CACHE_TTL );

		return $counts;
	}

	/**
	 * Return the most recent distinct sender (actor) IDs for a user's
	 * notifications, newest first. Powers the "recent actors" avatar stack on
	 * the notifications index without the template querying senders directly.
	 *
	 * @param int $user_id Recipient user ID.
	 * @param int $limit   Max actor IDs (1-50). Default 5.
	 * @return array<int,int>
	 */
	public function recent_actor_ids( int $user_id, int $limit = 5 ): array {
		$limit = max( 1, min( 50, $limit ) );

		// The "recent actors" avatar stack, a grouped scan re-run on every notifications
		// render. Memo under the 30s TTL. It is a soft display element, so it rides the TTL
		// (and the forget_counts bust) rather than needing anything sharper.
		$cache_key = "recent_actors_{$user_id}_{$limit}";
		$cached    = wp_cache_get( $cache_key, self::CACHE_GROUP );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		global $wpdb;
		// No face in the stack for a member hidden from the recipient.
		$hidden = buddynext_service( 'privacy' )->hidden_members_where( 'sender_id', $user_id );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT sender_id FROM {$wpdb->prefix}bn_notifications
				 WHERE recipient_id = %d AND in_app = 1 AND sender_id IS NOT NULL AND sender_id > 0 {$hidden}
				 GROUP BY sender_id
				 ORDER BY MAX(created_at) DESC
				 LIMIT %d",
				$user_id,
				$limit
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$ids = array_map( 'intval', (array) $rows );

		wp_cache_set( $cache_key, $ids, self::CACHE_GROUP, self::CACHE_TTL );

		return $ids;
	}

	/**
	 * Build the WHERE fragment for a filter slug: a read state or an inbox tab.
	 *
	 * Returns a fragment prefixed with AND holding only literals from this class
	 * (is_read, the tab's type list or source prefix), never request data, so it is
	 * safe to interpolate. An unknown slug reads as 'all'.
	 *
	 * @param string $filter  'all', 'unread', 'read', or a TAB_TYPES / SOURCE_TABS key.
	 * @param int    $user_id Recipient (decides which senders are hidden).
	 * @return string
	 */
	private function filter_where( string $filter, int $user_id ): string {
		if ( 'unread' === $filter ) {
			return 'AND is_read = 0' . $this->bell_rows_sql( $user_id );
		}
		if ( 'read' === $filter ) {
			return 'AND is_read = 1' . $this->bell_rows_sql( $user_id );
		}
		if ( isset( self::TAB_TYPES[ $filter ] ) ) {
			return " AND type IN ('" . implode( "','", array_map( 'esc_sql', self::TAB_TYPES[ $filter ] ) ) . "')" . $this->bell_rows_sql( $user_id );
		}
		if ( isset( self::SOURCE_TABS[ $filter ] ) ) {
			global $wpdb;
			return " AND type LIKE '" . esc_sql( $wpdb->esc_like( self::SOURCE_TABS[ $filter ] . '.' ) ) . "%'" . $this->bell_rows_sql( $user_id );
		}
		return $this->bell_rows_sql( $user_id );
	}

	/**
	 * SQL clause for what the bell shows: not the rows kept only for email, push and
	 * digests (in_app = 0), and not notification types whose feature is switched off.
	 *
	 * With messaging off in WPMediaVerse, "sent you a message" rows would open the
	 * unavailable Messages page, so they are left out of the list and every count
	 * while it is off, and come back untouched when it is on (card 10344001598).
	 * Counts are cached for CACHE_TTL seconds, so they follow a switch within it.
	 *
	 * Rows from senders hidden from the recipient are left out too (see
	 * visible_senders_sql()), so the list, its pager and every total agree.
	 *
	 * @param int $user_id Recipient.
	 * @return string " AND in_app = 1" plus " AND type NOT IN (...)" when any are off, plus the sender rule.
	 */
	private function bell_rows_sql( int $user_id ): string {
		$types = array();
		if ( ! \BuddyNext\Messages\MessagesData::entry_enabled() ) {
			$types[] = 'bn.new_message';
			$types[] = 'bn.dm_added';
		}
		$sql = ' AND in_app = 1';
		if ( ! empty( $types ) ) {
			$sql .= " AND type NOT IN ('" . implode( "','", array_map( 'esc_sql', $types ) ) . "')";
		}
		return $sql . $this->visible_senders_sql( $user_id );
	}

	/**
	 * Decode a cursor string.
	 *
	 * @param string|null $cursor Opaque cursor or null.
	 * @return array{created_at: string, id: int}|null
	 */
	private function decode_cursor( ?string $cursor ): ?array {
		if ( null === $cursor ) {
			return null;
		}

		$raw = base64_decode( $cursor, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode

		if ( false === $raw ) {
			return null;
		}

		$parts = explode( '|', $raw, 2 );

		if ( 2 !== count( $parts ) ) {
			return null;
		}

		return array(
			'created_at' => $parts[0],
			'id'         => (int) $parts[1],
		);
	}
}
