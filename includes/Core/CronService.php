<?php // phpcs:disable WordPress.Files.FileName.NotHyphenatedLowercase,WordPress.Files.FileName.InvalidClassFileName -- PSR-4 naming used throughout this plugin.
/**
 * WP-Cron job handler implementations for BuddyNext background tasks.
 *
 * Contains every cron callback registered via CronScheduler. Each handler is a
 * discrete public method so unit tests can invoke them directly without firing
 * a WP-Cron event. The class is wired up inside CronScheduler::init().
 *
 * Handlers implemented:
 *   handle_daily_digest          — email digest for email_freq = 'daily' users
 *   handle_weekly_digest         — email digest for email_freq = 'weekly' users
 *   handle_cleanup_tokens        — prune expired bn_verify_tokens rows
 *   handle_cleanup_notifications — prune 90-day-old read bn_notifications rows
 *   handle_recount_stats         — correct reaction_count + comment_count on bn_posts (daily)
 *
 * @package BuddyNext\Core
 */

declare( strict_types=1 );

namespace BuddyNext\Core;

use BuddyNext\Notifications\EmailSender;

/**
 * Implements all BuddyNext WP-Cron job callbacks.
 */
class CronService {

	/**
	 * Maximum users processed per digest run to avoid PHP timeout.
	 */
	private const DIGEST_USER_CAP = 200;

	// ── Daily digest ──────────────────────────────────────────────────────────

	/**
	 * Send daily digest emails to users with email_freq = 'daily'.
	 *
	 * Pages through the members who have something unread from the last 24 hours,
	 * capped at DIGEST_USER_CAP per run. For each one, keeps the notifications
	 * whose frequency is Daily (their own choice, or the type's default). Skips any user
	 * whose daily digest was already sent today (checked via bn_email_log).
	 * Sends via wp_mail using the bn.daily_digest template and logs each
	 * successful delivery to bn_email_log with digest_date = today.
	 *
	 * Self-chains via Action Scheduler when a chunk fills the cap, so every daily user
	 * is reached (the old un-cursored LIMIT starved everyone past the first ~200).
	 *
	 * @param int $after_id Keyset cursor for chained chunks (0 = first/recurring run).
	 * @return void
	 */
	public function handle_daily_digest( int $after_id = 0 ): void {
		if ( $this->digests_disabled() ) {
			return;
		}

		$template = $this->get_email_template( 'bn.daily_digest' );
		if ( null === $template || ! (bool) $template->enabled ) {
			return;
		}

		$user_ids = $this->get_digest_user_ids( 1, $after_id );
		if ( empty( $user_ids ) ) {
			return;
		}

		foreach ( $user_ids as $user_id ) {
			if ( $this->digest_already_sent( $user_id, 'bn.daily_digest' ) ) {
				continue;
			}

			$notifications = $this->fetch_unread_notifications( $user_id, 1, 'daily' );
			if ( empty( $notifications ) ) {
				continue;
			}

			$sent = $this->send_digest_email( $user_id, 'bn.daily_digest', $template, $notifications );
			if ( $sent ) {
				$this->log_digest( $user_id, 'bn.daily_digest' );
			} else {
				$this->log_digest_failure( $user_id, 'bn.daily_digest' );
			}
		}

		$this->chain_next_digest_chunk( CronScheduler::JOB_DAILY_DIGEST, $user_ids );
	}

	// ── Weekly digest ─────────────────────────────────────────────────────────

	/**
	 * Send the weekly digest to every member with something unread that belongs in it.
	 *
	 * Identical flow to handle_daily_digest() but spans 7 days and uses the
	 * bn.weekly_digest template. The digest_already_sent check looks for a
	 * bn_email_log row with type = 'bn.weekly_digest' and a digest_date within
	 * the current ISO week so multiple cron runs do not re-send. Self-chains via
	 * Action Scheduler the same way handle_daily_digest() does.
	 *
	 * @param int $after_id Keyset cursor for chained chunks (0 = first/recurring run).
	 * @return void
	 */
	public function handle_weekly_digest( int $after_id = 0 ): void {
		if ( $this->digests_disabled() ) {
			return;
		}

		$template = $this->get_email_template( 'bn.weekly_digest' );
		if ( null === $template || ! (bool) $template->enabled ) {
			return;
		}

		$user_ids = $this->get_digest_user_ids( 7, $after_id );
		if ( empty( $user_ids ) ) {
			return;
		}

		foreach ( $user_ids as $user_id ) {
			if ( $this->digest_already_sent( $user_id, 'bn.weekly_digest' ) ) {
				continue;
			}

			$notifications = $this->fetch_unread_notifications( $user_id, 7, 'weekly' );
			if ( empty( $notifications ) ) {
				continue;
			}

			$sent = $this->send_digest_email( $user_id, 'bn.weekly_digest', $template, $notifications );
			if ( $sent ) {
				$this->log_digest( $user_id, 'bn.weekly_digest' );
			} else {
				$this->log_digest_failure( $user_id, 'bn.weekly_digest' );
			}
		}

		$this->chain_next_digest_chunk( CronScheduler::JOB_WEEKLY_DIGEST, $user_ids );
	}

	/**
	 * Whether digest emails are switched off site-wide.
	 *
	 * Thin inverse of EmailSender::digests_enabled(), which owns the Settings →
	 * Notifications → "Digest frequency" master switch (buddynext_digest_frequency).
	 * 'never' disables every digest run; any other value leaves digests on, with
	 * each user's own email_freq deciding whether they receive the daily or weekly
	 * digest. Kept as one shared reader so the cron, the sender, and the member
	 * preferences UI can never disagree about whether digests are live.
	 *
	 * @return bool True when the owner has disabled digests.
	 */
	private function digests_disabled(): bool {
		return ! EmailSender::digests_enabled();
	}

	// ── Token cleanup ─────────────────────────────────────────────────────────

	/**
	 * Delete all expired rows from bn_verify_tokens.
	 *
	 * Runs daily. Tokens expire based on the expires_at column set when the
	 * token was created (48 hours by default for email verification).
	 *
	 * @return void
	 */
	public function handle_cleanup_tokens(): void {
		global $wpdb;

		// expires_at is written in UTC (VerificationService uses gmdate()), so the
		// cleanup must compare against UTC_TIMESTAMP(), not the server-local NOW()
		// — on a non-UTC MySQL server NOW() would delete tokens early or late.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query( "DELETE FROM {$wpdb->prefix}bn_verify_tokens WHERE expires_at < UTC_TIMESTAMP()" );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		$this->purge_stale_unverified();
		$this->prune_webhook_log();

		// Rate-limit counters, on sites with no persistent object cache. Every
		// read already ignores an expired row, so this is housekeeping rather
		// than correctness — but a login page being probed writes one row per
		// attacker key and nothing else would ever remove them.
		\BuddyNext\Core\RateLimiter::purge_expired();
	}

	/**
	 * Prune the outbound-webhook delivery log by age.
	 *
	 * The log was only ever trimmed when an endpoint was deleted, so a busy site
	 * (thousands of deliveries/hour) grew bn_outbound_webhook_log without bound.
	 * Runs daily; keeps buddynext_webhook_log_retention_days (default 30). 0 disables.
	 *
	 * @return void
	 */
	private function prune_webhook_log(): void {
		/**
		 * Filter the retention window (days) for the outbound-webhook delivery log.
		 *
		 * @param int $days Default 30. 0 disables pruning.
		 */
		$days = (int) apply_filters( 'buddynext_webhook_log_retention_days', 30 );
		if ( $days <= 0 ) {
			return;
		}

		global $wpdb;
		$table = $wpdb->prefix . 'bn_outbound_webhook_log';

		// created_at is written in UTC, so compare against UTC_TIMESTAMP().
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$table} WHERE created_at < ( UTC_TIMESTAMP() - INTERVAL %d DAY )",
				$days
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Days a never-verified account is kept before the purge deletes it.
	 *
	 * One answer for the purge itself and for the two places that tell people
	 * about it (the verification setting and the Check your inbox page).
	 *
	 * @return int Days; 0 when the purge is off.
	 */
	public static function unverified_purge_days(): int {
		/**
		 * Filter the grace period (days) before a never-verified account is deleted.
		 *
		 * @param int $days Default 7. 0 disables the purge.
		 */
		return max( 0, (int) apply_filters( 'buddynext_unverified_purge_days', 7 ) );
	}

	/**
	 * Delete accounts that signed up through BuddyNext and never verified.
	 *
	 * Only accounts carrying the buddynext_signup_awaiting_verify marker are eligible. Only
	 * RegistrationService::create() sets it, while verification is on, and verifying
	 * clears it, so another plugin's sign-ups and members who registered before
	 * verification was enabled are never touched. An account is deleted only when it
	 * is past the grace window AND is not an admin AND has no content — belt and
	 * braces on top of the posting gate. Bounded per run; the marker is cleared for
	 * anything skipped so the batch keeps making progress.
	 *
	 * @return void
	 */
	private function purge_stale_unverified(): void {
		if ( ! \BuddyNext\Auth\VerificationService::is_required() ) {
			// Not enforced (the setting or the whole feature is off): nothing to purge,
			// and markers from an earlier period must not survive into the next one.
			\BuddyNext\Auth\VerificationService::clear_awaiting_markers();
			return;
		}

		$days = self::unverified_purge_days();
		if ( $days <= 0 ) {
			return;
		}

		global $wpdb;
		$cutoff = time() - ( $days * DAY_IN_SECONDS );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT user_id FROM {$wpdb->usermeta}
				 WHERE meta_key = 'buddynext_signup_awaiting_verify' AND CAST(meta_value AS UNSIGNED) < %d
				 ORDER BY user_id ASC
				 LIMIT 50",
				$cutoff
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		if ( empty( $ids ) ) {
			return;
		}

		foreach ( $ids as $raw_id ) {
			$uid = (int) $raw_id;

			// Legitimate accounts that happen to be unverified: never delete an
			// admin, an already-verified account, or one with any content. Clear the
			// marker so they drop out of future scans.
			/**
			 * Filter whether a never-verified account past the grace period is kept.
			 *
			 * BuddyNext keeps an account that has written a post. Anything else a
			 * site counts as "this is a real member" belongs here: a purchase, a
			 * course enrolment, a booking. BuddyNext Pro keeps paying members. Only
			 * accounts from BuddyNext's own sign-up reach this filter.
			 *
			 * @since 1.2.5
			 *
			 * @param bool $keep    Whether to keep the account. Default: it has posts.
			 * @param int  $user_id The account.
			 */
			$keep = (bool) apply_filters( 'buddynext_unverified_account_keep', $this->user_has_posts( $uid ), $uid );

			if ( user_can( $uid, 'manage_options' )
				|| (bool) get_user_meta( $uid, 'buddynext_email_verified', true )
				|| $keep ) {
				delete_user_meta( $uid, 'buddynext_signup_awaiting_verify' );
				continue;
			}

			buddynext_remove_member( $uid );
		}
	}

	/**
	 * Whether a user has authored any bn_posts row.
	 *
	 * @param int $user_id User ID.
	 * @return bool
	 */
	private function user_has_posts( int $user_id ): bool {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$count = (int) $wpdb->get_var(
			$wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}bn_posts WHERE user_id = %d LIMIT 1", $user_id )
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return $count > 0;
	}

	// Notification pruning moved to LogRetentionService — see the note further down,
	// above "Stats recount". This method also ran an UNBOUNDED `DELETE ... WHERE
	// created_at < x` with no LIMIT and no batch loop, while all three of its siblings
	// in this file batched: on a large table that takes a long lock, and on shared
	// hosting that is an outage. Deleting it resolves that too.

	// ── Activity-log pruning ──────────────────────────────────────────────────

	// ── Moderation-report pruning ─────────────────────────────────────────────

	/**
	 * Delete CLOSED moderation reports older than the configured data-retention window.
	 *
	 * Free owns bn_reports, so Free prunes it. Pro used to reach in and DELETE from it
	 * (and from bn_mod_log) out of its AI-moderation sweep — on every site that had Pro
	 * installed, including the many that never enabled AI moderation at all. Retention for a
	 * Free table belongs to Free, under Free's own option, with a label that says what it
	 * deletes.
	 *
	 * Only `resolved` and `dismissed` rows are removed. A `pending` or `escalated` report is
	 * an open case and is kept regardless of age — the same principle as unread notifications.
	 *
	 * bn_mod_log is deliberately NOT pruned here, by anyone. ModerationLogService states the
	 * contract: "No update or delete operations are provided — moderation logs are append-only
	 * by design." It is the record of who actioned whom, which an appeal reviewer or a legal /
	 * GDPR request needs, and it grows by one narrow row per moderator action.
	 *
	 * Runs daily (inside the retention job). Driven by the Privacy → retention setting (buddynext_data_retention_days,
	 * default 365); 0 (or less) disables pruning. Batched at 1,000 with a per-run cap so a
	 * large table never locks or times the cron out.
	 *
	 * @since 1.0.8
	 *
	 * @return void
	 */
	public function handle_cleanup_reports(): void {
		$retention_days = (int) get_option( 'buddynext_data_retention_days', 365 );
		if ( $retention_days <= 0 ) {
			return;
		}

		global $wpdb;

		$cutoff = gmdate( 'Y-m-d H:i:s', time() - ( $retention_days * DAY_IN_SECONDS ) );
		// created_at < cutoff is implied (a report is resolved after it is filed) and
		// lets the status_date index skip every row inside the window, so the daily
		// run on an already-pruned table reads almost nothing.
		$max_batches = 50; // up to 50k rows per run.

		do {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$deleted = $wpdb->query(
				$wpdb->prepare(
					"DELETE FROM {$wpdb->prefix}bn_reports
					  WHERE status IN ( 'resolved', 'dismissed' )
					    AND created_at < %s
					    AND COALESCE( resolved_at, created_at ) < %s
					  LIMIT 1000",
					$cutoff,
					$cutoff
				)
			);
			--$max_batches;
		} while ( $deleted > 0 && $max_batches > 0 );
	}

	// bn_notifications and bn_email_log are NOT pruned here any more.
	//
	// handle_cleanup_notifications() and handle_cleanup_email_log() used to live here,
	// pruning both tables weekly on buddynext_data_retention_days. LogRetentionService
	// prunes the SAME two tables daily on its own window — so two systems purged the
	// same rows on different schedules under different options, and the daily 60-day
	// sweep always reached a row before the weekly 365-day one did.
	//
	// The owner's visible "Data retention (days)" setting was therefore DEAD for these
	// two tables: they could set 365, save it, and notifications still vanished at 60.
	//
	// LogRetentionService is the better implementation and is now the sole owner: daily
	// rather than weekly, batched, and it keeps UNREAD notifications to a separate hard
	// max so nothing a member has not seen is dropped on a short window. Its option is
	// now exposed in Settings, so the control the owner sees is the control that runs.
	//
	// buddynext_data_retention_days SURVIVES — handle_cleanup_reports() above still
	// honours it. It just no longer claims to
	// govern the two log tables it never actually governed.

	// ── Stats recount ─────────────────────────────────────────────────────────

	/**
	 * Reconcile the denormalized engagement counters from actual data.
	 *
	 * Reconciles bn_posts (reaction/comment/share) via PostService::recount_counters
	 * and — added in S2(c) — bn_spaces.member_count + bn_hashtags post/follower
	 * counts via CounterService's set-based bulk recounts, so every hot per-event
	 * counter has the same nightly drift self-heal (previously member_count and
	 * the hashtag counters only reconciled via a manual admin button). Counters
	 * are maintained incrementally on every write, so this daily pass is a cheap
	 * drift-guarded safety net only.
	 *
	 * @return void
	 */
	public function handle_recount_stats(): void {
		buddynext_service( 'post_service' )->recount_counters();

		$counters = new CounterService();
		$counters->recount_all_space_members();
		$counters->recount_all_hashtag_counts();
		$counters->recount_all_follow_counts();
		$counters->recount_all_connection_counts();
	}

	// ── Private helpers ───────────────────────────────────────────────────────

	/**
	 * Page through the members who have something unread in the digest window.
	 *
	 * Candidates come from the notifications themselves, not from the preference
	 * table. A member who has never opened their preferences has no row there,
	 * yet the catalogue default for several types is Daily or Weekly, which holds
	 * the instant email back for the digest. Enrolling from saved rows only meant
	 * those notifications were never emailed at all, for almost every member
	 * (card 10393122295). Which of a candidate's notifications belong in THIS
	 * digest is decided per type in fetch_unread_notifications(), which is also
	 * where a member who unsubscribed from digests is dropped.
	 *
	 * Keyset-paginated by recipient_id (cursor $after_id) and capped at
	 * DIGEST_USER_CAP per chunk, so the handler chains through the whole base via
	 * Action Scheduler without any single unbounded run. Reads the `bell` index
	 * (recipient_id, is_read, created_at) in recipient order and stops at the cap.
	 *
	 * @param int $days     Look-back window in days (1 = daily, 7 = weekly).
	 * @param int $after_id Keyset cursor — return only members with a greater user id.
	 * @return int[]
	 */
	private function get_digest_user_ids( int $days, int $after_id = 0 ): array {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$raw = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT recipient_id
				   FROM {$wpdb->prefix}bn_notifications
				  WHERE recipient_id > %d
				    AND is_read      = 0
				    AND created_at  >= DATE_SUB( UTC_TIMESTAMP(), INTERVAL %d DAY )
				  ORDER BY recipient_id ASC
				  LIMIT %d",
				$after_id,
				$days,
				self::DIGEST_USER_CAP
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		return array_map( 'intval', (array) $raw );
	}

	/**
	 * Chain the next digest chunk via Action Scheduler when this run filled the cap.
	 *
	 * A full chunk (== DIGEST_USER_CAP rows) means more digest-frequency users remain
	 * past the cursor, so we enqueue a one-off run of the SAME recurring hook keyed on
	 * the last user_id. The chain converges (the cursor only advances) and terminates
	 * the first time a chunk returns fewer than the cap, so a 50k-user base is fully
	 * processed in one cadence cycle while each run stays bounded.
	 *
	 * @param string $hook     The digest job hook (JOB_DAILY_DIGEST / JOB_WEEKLY_DIGEST).
	 * @param int[]  $user_ids The user IDs this run processed (ascending).
	 * @return void
	 */
	private function chain_next_digest_chunk( string $hook, array $user_ids ): void {
		if ( count( $user_ids ) < self::DIGEST_USER_CAP ) {
			return; // Last chunk (an empty chunk is also < cap) — all users paged through.
		}
		if ( ! function_exists( 'as_enqueue_async_action' ) ) {
			return; // No Action Scheduler — degrade to the next recurring run.
		}
		CronScheduler::enqueue_once( $hook, array( (int) max( $user_ids ) ), CronScheduler::GROUP );
	}

	/**
	 * How many notifications a digest email lists before "and N more".
	 */
	private const DIGEST_LINES = 15;

	/**
	 * Return a member's unread notifications that belong in a digest of this cadence.
	 *
	 * @param int    $user_id Recipient user ID.
	 * @param int    $days    Look-back window in days.
	 * @param string $cadence 'daily' or 'weekly': the digest being built.
	 * @return array<int, array{type: string, group_count: int}>
	 */
	private function fetch_unread_notifications( int $user_id, int $days, string $cadence ): array {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, recipient_id, type, sender_id, object_type, object_id, data, created_at, is_read,
				        COALESCE( group_count, 1 ) AS group_count
				   FROM {$wpdb->prefix}bn_notifications
				  WHERE recipient_id = %d
				    AND is_read      = 0
				    AND created_at  >= DATE_SUB( UTC_TIMESTAMP(), INTERVAL %d DAY )
				  ORDER BY created_at DESC
				  LIMIT 200",
				$user_id,
				$days
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		if ( null === $rows ) {
			return array();
		}

		// Only what the bell would show: a gone object or a row its partner now
		// hides (trashed reply, private item) is never emailed.
		$rows = buddynext_service( 'notifications' )->filter_resolvable( $rows );

		// The member's own choice per type, or the catalogue default where they made
		// none. One read: the service caches the member's saved rows.
		$prefs = new \BuddyNext\Notifications\NotificationPrefService();
		$saved = $prefs->get_all_prefs( $user_id );

		// The digest email's unsubscribe link writes digest = off. That stops every
		// digest, whatever the individual types say.
		if ( 'off' === ( $saved['digest']['email_freq'] ?? '' ) ) {
			return array();
		}

		// A member who chose one cadence for all their digests before the per-type
		// rows existed (digest = daily or weekly) keeps that choice: they get that
		// digest only, carrying every type that is on either cadence. Without this
		// someone who had asked for a weekly summary started getting daily ones too.
		$master = (string) ( $saved['digest']['email_freq'] ?? '' );
		$single = in_array( $master, array( 'daily', 'weekly' ), true );
		if ( $single && $master !== $cadence ) {
			return array();
		}

		// The member's own row for this digest (Daily digest / Weekly digest on the
		// preferences screen). Off there means they do not want this one.
		if ( 'off' === ( $saved[ 'bn.' . $cadence . '_digest' ]['email_freq'] ?? '' ) ) {
			return array();
		}

		// The master Email channel switch (Settings, Notifications). A member who
		// turned email off gets no instant email (EmailSender checks the same
		// switch) and must get no digest either.
		$channels = (array) $prefs->get_channel_prefs( $user_id );
		if ( array_key_exists( 'email', $channels ) && empty( $channels['email'] ) ) {
			return array();
		}

		// A type belongs in this digest when BuddyNext may email it and its
		// frequency IS this cadence. That one test keeps out three things:
		// - a type switched Off (it used to be listed anyway);
		// - a type on Immediate, which was emailed when it happened and would
		// otherwise be emailed a second time here;
		// - a type a partner plugin emails itself (badge and level-up belong to WB
		// Gamification), which is collect-only for email (card 10344441224).
		// A digest left with nothing is skipped by the callers.
		$wanted = array();
		foreach ( ( new \BuddyNext\Notifications\NotificationPrefCatalogue() )->all() as $type => $entry ) {
			$frequency = $saved[ $type ]['email_freq'] ?? ( $entry['default_email_freq'] ?? 'immediate' );
			$in_this   = $single ? in_array( $frequency, array( 'daily', 'weekly' ), true ) : $cadence === $frequency;
			if ( ! empty( $entry['can_email'] ) && $in_this ) {
				$wanted[ (string) $type ] = true;
			}
		}
		$rows = array_filter( $rows, static fn( array $r ): bool => isset( $wanted[ (string) $r['type'] ] ) );

		return array_values(
			array_map(
				// The whole row travels on: the email names the person and links to
				// the item, and both come from sender_id, object_id and data.
				static fn( array $r ) => array_merge(
					$r,
					array(
						'type'        => (string) $r['type'],
						'group_count' => (int) $r['group_count'],
					)
				),
				$rows
			)
		);
	}

	/**
	 * Return true if a digest email of $type has already been sent to $user_id
	 * within the current day (daily) or current ISO week (weekly).
	 *
	 * @param int    $user_id Recipient user ID.
	 * @param string $type    Email type: 'bn.daily_digest' or 'bn.weekly_digest'.
	 * @return bool
	 */
	private function digest_already_sent( int $user_id, string $type ): bool {
		global $wpdb;

		$date_cond = ( 'bn.daily_digest' === $type )
			? 'digest_date = UTC_DATE()'
			: 'YEARWEEK( digest_date, 1 ) = YEARWEEK( UTC_DATE(), 1 )';

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$count = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*)
				   FROM {$wpdb->prefix}bn_email_log
				  WHERE user_id = %d
				    AND type    = %s
				    AND {$date_cond}",
				$user_id,
				$type
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return $count > 0;
	}

	/**
	 * Fetch an email template row from bn_email_templates by type.
	 *
	 * Returns null when no row exists.
	 *
	 * @param string $type Email template type key.
	 * @return object|null DB row with subject, body_html, enabled fields.
	 */
	private function get_email_template( string $type ): ?object {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT subject, body_html, enabled
				   FROM {$wpdb->prefix}bn_email_templates
				  WHERE type = %s",
				$type
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		return ( null !== $row ) ? $row : null;
	}

	/**
	 * Build an HTML list of notification summaries for digest email bodies.
	 *
	 * One line per notification, worded by NotificationMessageService (the bell's
	 * own wording) and linked to the item. At most DIGEST_LINES lines, then a
	 * count of the rest linking to the notifications page.
	 *
	 * @param array<int, array<string, mixed>> $notifications Notification rows.
	 * @return string HTML unordered list.
	 */
	private function build_notification_list_html( array $notifications ): string {
		// The same sentence the bell shows, from the same service, so a digest
		// line names the person ("Jonas Keller started following you", "Elena
		// Whitfield and 3 others reacted to your post") and links to the item.
		// A fixed label per type ("Someone followed you") read like spam and gave
		// no reason to open the email, and a new notification type could ship
		// with a generic line; there is now no second list of wordings to forget.
		$messages = new \BuddyNext\Notifications\NotificationMessageService();
		$shown    = array_slice( $notifications, 0, self::DIGEST_LINES );

		$items = '';
		foreach ( $shown as $n ) {
			$line = $messages->compose( (array) $n );
			$text = trim( (string) ( $line['message'] ?? '' ) );
			if ( '' === $text ) {
				continue;
			}
			$url    = (string) ( $line['url'] ?? '' );
			$items .= '' !== $url
				? '<li><a href="' . esc_url( $url ) . '">' . esc_html( $text ) . '</a></li>'
				: '<li>' . esc_html( $text ) . '</li>';
		}

		$more = count( $notifications ) - count( $shown );
		if ( $more > 0 ) {
			$items .= '<li><a href="' . esc_url( \BuddyNext\Core\PageRouter::notifications_url() ) . '">'
				. esc_html(
					sprintf(
						/* translators: %d: number of further notifications not listed in the email. */
						_n( 'And %d more notification', 'And %d more notifications', $more, 'buddynext' ),
						$more
					)
				)
				. '</a></li>';
		}

		return '<ul>' . $items . '</ul>';
	}

	/**
	 * Send a digest email to a user.
	 *
	 * Replaces standard placeholders {{site_name}}, {{site_url}},
	 * {{user_name}}, {{notification_list}}, and {{unsubscribe_url}} in the
	 * template subject and body_html before dispatching via wp_mail().
	 *
	 * @param int                                               $user_id       Recipient user ID.
	 * @param string                                            $type          Template type (bn.daily_digest / bn.weekly_digest).
	 * @param object                                            $template      Template row with subject, body_html.
	 * @param array<int, array{type: string, group_count: int}> $notifications Notification rows for list.
	 * @return bool True when wp_mail() reports success.
	 */
	private function send_digest_email( int $user_id, string $type, object $template, array $notifications ): bool {
		// The recipient's language: their profile locale when set, else the site's.
		$switched = switch_to_user_locale( $user_id );
		try {
			return $this->send_digest_in_locale( $user_id, \BuddyNext\Notifications\EmailDefaults::localise( $type, $template ), $notifications );
		} finally {
			if ( $switched ) {
				restore_previous_locale();
			}
		}
	}

	/**
	 * Body of send_digest_email(), run inside the recipient's locale.
	 *
	 * @param int                              $user_id       Recipient user ID.
	 * @param object                           $template      Localised template row.
	 * @param array<int, array<string, mixed>> $notifications Notification rows.
	 * @return bool
	 */
	private function send_digest_in_locale( int $user_id, object $template, array $notifications ): bool {
		$user = get_userdata( $user_id );
		if ( false === $user || '' === $user->user_email ) {
			return false;
		}

		$notif_list = $this->build_notification_list_html( $notifications );
		$unsub_sig  = hash_hmac( 'sha256', "{$user_id}:digest", wp_salt( 'auth' ) );
		$unsub_url  = add_query_arg(
			array(
				'bn_unsub' => 1,
				'uid'      => $user_id,
				'type'     => 'digest',
				'sig'      => $unsub_sig,
			),
			home_url( '/' )
		);

		$tokens = array(
			'{{site_name}}'         => wp_specialchars_decode( buddynext_site_name(), ENT_QUOTES ), // decode-ok: the site name as text; escaped at its sink (esc_html/esc_attr in HTML, plain in subjects and headers).
			'{{site_url}}'          => esc_url( home_url( '/' ) ),
			'{{user_name}}'         => $user->display_name,
			'{{notification_list}}' => $notif_list,
			'{{unsubscribe_url}}'   => esc_url( $unsub_url ),
			// The seeded digest templates link their heading through
			// {{action_url}}; without this entry the literal token shipped as
			// the href in customer inboxes (2026-07-06 token audit). A digest
			// summarises notifications, so the action is the notifications hub.
			'{{action_url}}'        => esc_url( \BuddyNext\Core\PageRouter::notifications_url() ),
			'{{current_year}}'      => gmdate( 'Y' ),
		);

		$subject = str_replace( array_keys( $tokens ), array_values( $tokens ), (string) $template->subject );
		$body    = str_replace( array_keys( $tokens ), array_values( $tokens ), (string) $template->body_html );

		// Route through EmailSender's shared identity helper so the digest
		// carries the same From name/address + Reply-To as every other
		// BuddyNext email (Settings → Email), instead of wp_mail()'s defaults.
		// LOG_HANDLED_BY_CALLER: the digest loop owns the bn_email_log row (it
		// carries digest_date for the duplicate-send guard), so the sender must
		// not also write a 'transactional' row — that double-logged every digest.
		return EmailSender::send_with_identity(
			$user->user_email,
			$subject,
			EmailSender::brand_wrap( $body, $subject ),
			EmailSender::build_identity_headers(),
			EmailSender::LOG_HANDLED_BY_CALLER
		);
	}

	/**
	 * Write a digest send record to bn_email_log.
	 *
	 * Uses today's date for digest_date so the daily/weekly duplicate-send
	 * guard can find the record on subsequent cron runs.
	 *
	 * @param int    $user_id Recipient user ID.
	 * @param string $type    Email template type key.
	 * @return void
	 */
	private function log_digest( int $user_id, string $type ): void {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->insert(
			$wpdb->prefix . 'bn_email_log',
			array(
				'user_id'     => $user_id,
				'type'        => $type,
				'digest_date' => gmdate( 'Y-m-d' ),
				'status'      => 'sent',
				'sent_at'     => current_time( 'mysql', true ),
			),
			array( '%d', '%s', '%s', '%s', '%s' )
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	}

	/**
	 * Record a FAILED digest send in bn_email_log.
	 *
	 * The digest_date is deliberately left NULL: the duplicate-send guard matches
	 * on (user_id, type, digest_date = today), so a failed row with today's date
	 * would suppress the next cron run's natural retry. A NULL-dated failed row
	 * gives the owner visibility of the failure without blocking re-send.
	 *
	 * @param int    $user_id Recipient user ID.
	 * @param string $type    Email template type key.
	 * @return void
	 */
	private function log_digest_failure( int $user_id, string $type ): void {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->insert(
			$wpdb->prefix . 'bn_email_log',
			array(
				'user_id'     => $user_id,
				'type'        => $type,
				'digest_date' => null,
				'status'      => 'failed',
				'error'       => null !== EmailSender::last_error() ? mb_substr( (string) EmailSender::last_error(), 0, 2000 ) : null,
				'sent_at'     => current_time( 'mysql', true ),
			),
			array( '%d', '%s', '%s', '%s', '%s', '%s' )
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	}
}
