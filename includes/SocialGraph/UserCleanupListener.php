<?php // phpcs:disable WordPress.Files.FileName.NotHyphenatedLowercase,WordPress.Files.FileName.InvalidClassFileName -- PSR-4 naming used throughout this plugin.
/**
 * Purge a user's relational rows when their account is deleted.
 *
 * WHY THIS EXISTS
 * ───────────────
 * BuddyNext keeps its social graph and per-user data in custom tables keyed by
 * user id (follows, connections, blocks, space memberships, hashtag follows,
 * notification prefs/rows, moderation strikes/suspensions, bookmarks, and
 * profile-field values). WordPress core knows nothing about these, so
 * `wp_delete_user()` used to leave them behind as orphans — dangling follower
 * counts, ghost connections, stale memberships, saved-post rows, and a full set
 * of profile values. This listener hooks `deleted_user` and removes every row
 * that references the gone user, in both directions, and corrects the affected
 * spaces' member counts.
 *
 * Scope is deliberately relational only — authored content (posts, comments,
 * reactions) is left to the caller / content-deletion flow, mirroring how
 * WordPress treats post reassignment separately from user deletion.
 *
 * @package BuddyNext\SocialGraph
 */

declare( strict_types=1 );

namespace BuddyNext\SocialGraph;

/**
 * Cleans up per-user relational rows on account deletion.
 */
class UserCleanupListener {

	/**
	 * Hook into user deletion.
	 *
	 * @return void
	 */
	public function register(): void {
		// Priority 5 so we run before WordPress finishes tearing the user down,
		// while their id is still meaningful for our lookups.
		//
		// On a network, wpmu_delete_user() fires deleted_user too, so listening to both would
		// purge twice; and "remove from site" fires neither, which is right: removing someone
		// from the main site is buddynext_remove_member()'s call, not a side effect.
		add_action( is_multisite() ? 'wpmu_delete_user' : 'deleted_user', array( $this, 'on_deleted_user' ), 5, 1 );

		// A member too large to erase inside the delete request continues here. The delete path
		// has no driver of its own (unlike the GDPR eraser, which core re-calls page by page), so
		// without this an oversized member would simply be left half-erased — account gone, data
		// behind, and no account left to find it by.
		add_action(
			\BuddyNext\Profile\MemberCleanupService::CONTINUE_HOOK,
			static function ( $user_id, $context = 'delete' ): void {
				( new \BuddyNext\Profile\MemberCleanupService() )->continue_purge( (int) $user_id, (string) $context );
			},
			10,
			2
		);

		add_action( self::LEFTOVERS_HOOK, array( $this, 'on_repair_leftovers' ), 10, 2 );
	}

	/**
	 * One-off 1.3.1 upgrade chains for data earlier member deletes and type changes left behind.
	 */
	public const LEFTOVERS_HOOK = 'buddynext_repair_member_leftovers';

	/**
	 * Run one batch of a leftovers chain and queue the next while rows remain.
	 *
	 * 'replies' moves replies orphaned by a deleted comment to the top level of
	 * their thread; 'auto_join' drops deleted member-type slugs from Space
	 * auto-join filters; 'polls' recounts polls whose stored counts disagree with
	 * their vote rows; 'handles' moves members whose default handle was built
	 * from their email address onto a name-based one (card 10553074955);
	 * 'sub_spaces' (1.3.6) narrows sub-spaces more open than their parent;
	 * 'report_spaces' (1.3.6) names the Space on older media and message reports.
	 * Each stops on a failed write.
	 *
	 * @since 1.3.1
	 *
	 * @param string $step     'replies' | 'auto_join' | 'polls' | 'handles' | 'sub_spaces' | 'report_spaces'.
	 * @param int    $after_id Keyset cursor from the previous batch.
	 * @return void
	 */
	public function on_repair_leftovers( string $step = 'replies', int $after_id = 0 ): void {
		$last = match ( $step ) {
			'auto_join' => ( new \BuddyNext\Spaces\AutoJoinService() )->drop_unknown_type_slugs( $after_id ),
			'polls'     => ( new \BuddyNext\Feed\PollService() )->recount_drifted_polls( $after_id ),
			'handles'   => ( new \BuddyNext\Profile\HandleRepair() )->rename_email_shaped( $after_id )['last'],
			'sub_spaces' => ( new \BuddyNext\Spaces\SpaceService() )->narrow_subspaces( $after_id ),
			'report_spaces' => ( new \BuddyNext\Moderation\ModerationService() )->fill_report_spaces( $after_id ),
			default     => ( new \BuddyNext\Comments\CommentService() )->promote_orphaned_replies( $after_id ),
		};
		if ( $last > 0 ) {
			self::queue_leftovers( $step, $last );
		}
	}

	/**
	 * Queue a batch of a leftovers chain (Action Scheduler, WP-Cron without it).
	 *
	 * @since 1.3.1
	 *
	 * @param string $step     'replies' | 'auto_join' | 'polls' | 'handles' | 'sub_spaces' | 'report_spaces'.
	 * @param int    $after_id Keyset cursor to continue after.
	 * @return void
	 */
	public static function queue_leftovers( string $step, int $after_id ): void {
		$args = array( $step, $after_id );
		if ( \BuddyNext\Core\CronScheduler::enqueue_once( self::LEFTOVERS_HOOK, $args ) ) {
			return;
		}
		if ( ! wp_next_scheduled( self::LEFTOVERS_HOOK, $args ) ) {
			wp_schedule_single_event( time(), self::LEFTOVERS_HOOK, $args );
		}
	}

	/**
	 * Remove every BuddyNext relational row referencing a deleted user.
	 *
	 * @param int $user_id The user being deleted.
	 * @return void
	 */
	public function on_deleted_user( int $user_id ): void {
		if ( $user_id <= 0 ) {
			return;
		}

		// ONE canonical purge, shared with the GDPR eraser (Privacy\PrivacyTools):
		// every user-keyed table, the member_count decrement, the reaction_count
		// reconcile, and the buddynext_purge_user_data extension event. This listener
		// previously carried its own purge list that disagreed with — and missed
		// tables the eraser cleaned (member-type assignments, presence, search index,
		// space bans, appeals, shares, reactions, poll votes); both now defer here.
		( new \BuddyNext\Profile\MemberCleanupService() )->purge_user_relations( $user_id, 'delete' );

		/**
		 * Back-compat: the original delete-only event. Prefer the canonical
		 * `buddynext_purge_user_data` (fired by MemberCleanupService on BOTH the
		 * delete and the GDPR-erase path). Retained so existing listeners keep firing.
		 *
		 * @param int $user_id The deleted user id.
		 */
		do_action( 'buddynext_user_relations_purged', $user_id );
	}
}
