<?php
/**
 * BuddyNext - add existing members to an auto-join Space.
 *
 * Auto-join acts going forward (at sign-up and on member-type assignment). When a
 * site admin switches it on for a Space that already exists, the members who
 * signed up earlier stay outside. This adds them, one bounded page at a time,
 * chained through Action Scheduler like the linked-roster backfill
 * ({@see SpaceLinkService::backfill()}).
 *
 * Each add runs SpaceMemberService::join(), so bans, member counts, caches,
 * bridges and the space.joined webhook behave exactly as for a sign-up join. Only
 * the per-member "joined your space" notice to the owner is held back; the owner
 * gets one summary when the last page finishes.
 *
 * @package BuddyNext\Spaces
 * @since   1.3.4
 */

declare( strict_types=1 );

namespace BuddyNext\Spaces;

use BuddyNext\Core\CronScheduler;

/**
 * Batched "add existing members now" for a Space with auto-join on.
 */
final class AutoJoinBackfill {

	/** Action Scheduler hook that runs the next page. */
	public const HOOK = 'buddynext_auto_join_backfill_page';

	/** Members added per page. */
	private const PAGE = 500;

	/**
	 * Depth of backfill joins in progress in this request.
	 *
	 * @var int
	 */
	private static int $depth = 0;

	/**
	 * Wire the Action Scheduler continuation. Called once at boot.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( self::HOOK, array( $this, 'run_page' ), 10, 4 );
	}

	/**
	 * Whether a backfill join is running, so the per-member owner notice is skipped.
	 *
	 * @return bool
	 */
	public static function is_running(): bool {
		return self::$depth > 0;
	}

	/**
	 * Whether auto-join is switched on for a Space.
	 *
	 * @param int $space_id Space.
	 * @return bool
	 */
	public function enabled( int $space_id ): bool {
		return '1' === (string) get_space_meta( $space_id, 'auto_join_on_signup', true );
	}

	/**
	 * Whether a backfill for this Space is queued and not finished.
	 *
	 * @param int $space_id Space.
	 * @return bool
	 */
	public function is_queued( int $space_id ): bool {
		foreach ( CronScheduler::find(
			array(
				'hook'     => self::HOOK,
				'status'   => 'pending',
				'group'    => CronScheduler::GROUP,
				'per_page' => 50,
			),
			'OBJECT'
		) as $action ) {
			$args = is_object( $action ) && method_exists( $action, 'get_args' ) ? (array) $action->get_args() : array();
			if ( (int) ( $args[0] ?? 0 ) === $space_id ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * How many existing members this Space would add.
	 *
	 * @param int $space_id Space.
	 * @return int
	 */
	public function count( int $space_id ): int {
		global $wpdb;
		$where = $this->candidate_where( $space_id );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $where is built from prepared fragments.
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->users} u {$where}" ); // gate-ok: $where is built only from prepare() fragments, a validated column and absint IDs.
	}

	/**
	 * Start adding existing members: the first page runs now, the rest are queued.
	 *
	 * @param int  $space_id Space.
	 * @param bool $inline   Run every page in this request (WP-CLI).
	 * @return int|\WP_Error Members added in this request.
	 */
	public function start( int $space_id, bool $inline = false ): int|\WP_Error {
		if ( ! $this->enabled( $space_id ) ) {
			return new \WP_Error( 'bn_auto_join_off', __( 'Switch on auto-join for this space first.', 'buddynext' ), array( 'status' => 409 ) );
		}
		if ( $this->is_queued( $space_id ) ) {
			return new \WP_Error( 'bn_auto_join_running', __( 'Existing members are already being added to this space.', 'buddynext' ), array( 'status' => 409 ) );
		}
		if ( ! $inline ) {
			return $this->page( $space_id, 0, 0, $this->filter( $space_id ) );
		}
		$added = 0;
		$after = 0;
		$size  = $this->page_size();
		do {
			$ids    = $this->candidates( $space_id, $after );
			$found  = count( $ids );
			$added += $this->join_ids( $space_id, $ids );
			$after  = $ids ? (int) max( $ids ) : $after;
		} while ( $found >= $size );
		$this->summarise( $space_id, $added );
		return $added;
	}

	/**
	 * Action Scheduler entry point for the next page.
	 *
	 * @param mixed $space_id Space.
	 * @param mixed $after    Resume after this user ID.
	 * @param mixed $added    Members added by earlier pages.
	 * @param mixed $filter   Member-type filter the admin started the run with.
	 * @return void
	 */
	public function run_page( $space_id = 0, $after = 0, $added = 0, $filter = '' ): void {
		$space_id = (int) $space_id;
		// Auto-join switched off or its filter changed mid-run: the admin approved
		// the run as it stood, so stop and tell the owner what was added.
		if ( $space_id <= 0 || ! $this->enabled( $space_id ) || (string) $filter !== $this->filter( $space_id ) ) {
			$this->summarise( $space_id, (int) $added );
			return;
		}
		$this->page( $space_id, (int) $after, (int) $added, (string) $filter );
	}

	/**
	 * The Space's member-type filter, normalised (sorted slugs, comma-joined).
	 *
	 * @param int $space_id Space.
	 * @return string
	 */
	private function filter( int $space_id ): string {
		$types = array_values( array_unique( array_filter( array_map( 'sanitize_key', explode( ',', (string) get_space_meta( $space_id, 'auto_join_member_types', true ) ) ) ) ) );
		sort( $types );
		return implode( ',', $types );
	}

	/**
	 * Join one page, then queue the next or send the summary.
	 *
	 * @param int    $space_id Space.
	 * @param int    $after    Cursor: last user ID handled.
	 * @param int    $added    Running total from earlier pages.
	 * @param string $filter   Member-type filter the run started with.
	 * @return int Members added on this page.
	 */
	private function page( int $space_id, int $after, int $added, string $filter ): int {
		$ids   = $this->candidates( $space_id, $after );
		$count = $this->join_ids( $space_id, $ids );
		if ( count( $ids ) >= $this->page_size() && CronScheduler::enqueue_once( self::HOOK, array( $space_id, (int) max( $ids ), $added + $count, $filter ) ) ) {
			return $count;
		}
		$this->summarise( $space_id, $added + $count );
		return $count;
	}

	/**
	 * Join users through the normal join path; the owner notice per member is held back.
	 *
	 * @param int   $space_id Space.
	 * @param int[] $ids      User IDs.
	 * @return int Members actually added (banned users are refused by join()).
	 */
	private function join_ids( int $space_id, array $ids ): int {
		$members = new SpaceMemberService();
		$added   = 0;
		++self::$depth;
		try {
			foreach ( $ids as $user_id ) {
				// join() leaves account holds to the REST gate; a suspended member is
				// refused here the way POST /spaces/{id}/join refuses them.
				if ( ! buddynext_can( (int) $user_id, 'buddynext-spaces/join', array( 'space_id' => $space_id ) ) ) {
					continue;
				}
				if ( true === $members->join( $space_id, (int) $user_id ) ) {
					++$added;
				}
			}
		} finally {
			--self::$depth;
		}
		return $added;
	}

	/**
	 * One summary notice to the Space owner.
	 *
	 * @param int $space_id Space.
	 * @param int $added    Members added.
	 * @return void
	 */
	private function summarise( int $space_id, int $added ): void {
		if ( $space_id <= 0 || $added <= 0 ) {
			return;
		}
		$space = buddynext_service( 'spaces' )->get( $space_id );
		$owner = (int) ( $space['owner_id'] ?? 0 );
		if ( $owner <= 0 ) {
			return;
		}
		buddynext_service( 'notifications' )->create(
			array(
				'recipient_id' => $owner,
				'sender_id'    => 0,
				'type'         => 'bn.space_join',
				'object_type'  => 'space',
				'object_id'    => $space_id,
				'group_key'    => 'space_auto_join_added_' . $space_id . '_' . time(),
				'data'         => array( 'auto_join_added' => $added ),
			)
		);
	}

	/**
	 * Next page of user IDs that are not active members, after a cursor.
	 *
	 * @param int $space_id Space.
	 * @param int $after    Cursor.
	 * @return int[]
	 */
	private function candidates( int $space_id, int $after ): array {
		global $wpdb;
		$where = $this->candidate_where( $space_id ) . $wpdb->prepare( ' AND u.ID > %d ORDER BY u.ID ASC LIMIT %d', $after, $this->page_size() );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $where is built from prepared fragments.
		return array_map( 'intval', (array) $wpdb->get_col( "SELECT u.ID FROM {$wpdb->users} u {$where}" ) ); // gate-ok: $where is built only from prepare() fragments, a validated column and absint IDs.
	}

	/**
	 * JOIN + WHERE shared by the count and the page query.
	 *
	 * Not an active, banned or owner row in the Space; on a network, a user of this
	 * site; and in the Space's member-type filter when it has one.
	 *
	 * @param int $space_id Space.
	 * @return string
	 */
	private function candidate_where( int $space_id ): string {
		global $wpdb;
		$sql = $wpdb->prepare(
			"LEFT JOIN {$wpdb->prefix}bn_space_members m ON m.space_id = %d AND m.user_id = u.ID
			 WHERE ( m.user_id IS NULL OR m.status IN ( 'invited', 'pending' ) )",
			$space_id
		) . ' AND ' . \BuddyNext\Auth\ApprovalGuard::held_where( 'u.ID' );
		// Suspended and Space-banned members are refused by join_ids(); leave them out of
		// the count too, so the button never offers people it cannot add.
		$sql      .= $wpdb->prepare(
			" AND NOT EXISTS ( SELECT 1 FROM {$wpdb->prefix}bn_space_bans b WHERE b.space_id = %d AND b.user_id = u.ID )",
			$space_id
		);
		$suspended = buddynext_service( 'moderation' )->active_suspended_user_ids();
		if ( $suspended ) {
			$sql .= ' AND u.ID NOT IN ( ' . implode( ',', array_map( 'absint', $suspended ) ) . ' )';
		}
		if ( is_multisite() ) {
			$sql .= $wpdb->prepare(
				" AND EXISTS ( SELECT 1 FROM {$wpdb->usermeta} c WHERE c.user_id = u.ID AND c.meta_key = %s )",
				$wpdb->get_blog_prefix() . 'capabilities'
			);
		}
		$types = array_filter( explode( ',', $this->filter( $space_id ) ) );
		if ( $types ) {
			$in   = implode( ',', array_fill( 0, count( $types ), '%s' ) );
			$sql .= $wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $in is a list of %s placeholders.
				" AND EXISTS ( SELECT 1 FROM {$wpdb->prefix}bn_member_type_assignments a JOIN {$wpdb->prefix}bn_member_types t ON t.id = a.type_id WHERE a.user_id = u.ID AND t.slug IN ( {$in} ) )",
				...$types
			);
		}
		return $sql;
	}

	/**
	 * Members added per page.
	 *
	 * @return int
	 */
	private function page_size(): int {
		/**
		 * Members added per page when adding existing members to an auto-join Space.
		 *
		 * @since 1.3.4
		 *
		 * @param int $size Members per page. Clamped to at least 1.
		 */
		return max( 1, (int) apply_filters( 'buddynext_auto_join_backfill_page_size', self::PAGE ) );
	}
}
