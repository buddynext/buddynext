<?php // phpcs:disable WordPress.Files.FileName.NotHyphenatedLowercase,WordPress.Files.FileName.InvalidClassFileName -- PSR-4 naming used throughout this plugin.
/**
 * Moderation service.
 *
 * Manages user-submitted reports, moderation actions (dismiss, escalate,
 * resolve, remove), and user strikes.
 *
 * Authority model for the state-changing actions:
 *   - Site admins (manage_options) may action anything.
 *   - A space owner/moderator may action the reports raised inside a space they
 *     moderate, and warn a member in that space's context — the scope the space
 *     Moderation tab already advertises to them. Everything platform-wide
 *     (strikes, suspensions, shadow bans, appeals) stays manage_options-only.
 *
 * @package BuddyNext\Moderation
 */

declare( strict_types=1 );

namespace BuddyNext\Moderation;

use WP_Error;

/**
 * Handles reports, strikes, and moderation queue actions.
 */
class ModerationService {

	/**
	 * Content warning types a post can carry.
	 */
	public const CONTENT_WARNING_TYPES = array( 'nsfw', 'spoilers', 'violence', 'language' );

	/**
	 * Per-request answers of is_suspended(), keyed by user id.
	 *
	 * @var array<int,bool>
	 */
	private static array $suspended_memo = array();

	/**
	 * Per-request answers of hides_posts(), keyed by user id. Cleared with
	 * $suspended_memo on every suspension write; primed by hidden_author_ids().
	 *
	 * @var array<int,bool>
	 */
	private static array $hides_memo = array();

	/**
	 * Object-cache group.
	 */
	private const CACHE_GROUP = 'buddynext_moderation';

	/**
	 * Cache lifetime, in seconds.
	 */
	private const CACHE_TTL = 300;

	/**
	 * Valid report reasons.
	 */
	private const REASONS = array(
		'spam',
		'harassment',
		'misinformation',
		'inappropriate',
		'fake',
		'impersonation',
		'other',
	);

	/**
	 * Object types whose reports mirror a report another plugin owns.
	 *
	 * Only these may be closed by close_mirrored_reports(), which skips the
	 * moderator check because the other plugin already decided. BuddyNext's own
	 * content (posts, comments, spaces) is never on this list. A member can be reported
	 * in either plugin, so the bridge closes only a report made in both.
	 */
	private const MIRRORED_TYPES = array( 'media', 'message', 'user', 'jetonomy_topic', 'jetonomy_reply' );

	/**
	 * Reports one pass of resolve_reports_on_removed_content() handles.
	 */
	private const STALE_REPORT_BATCH = 200;

	/**
	 * Memoised, filtered report-reason list (per request).
	 *
	 * @var string[]|null
	 */
	private static ?array $reasons_cache = null;

	/**
	 * Labels for the core report reasons.
	 *
	 * @var array<string, string>|null
	 */
	private static ?array $reason_labels_cache = null;

	/**
	 * Report reasons as slug => human label, for every surface that OFFERS them.
	 *
	 * The reasons() method returns slugs and gates what the server accepts. Every UI that
	 * had to show a LABEL therefore kept its own copy of the list, and there were
	 * four: two templates, the shell localisation and the dialog JS. None of them
	 * called this class, so buddynext_report_reasons — documented, applied here,
	 * and honoured on submission — could add a reason that no UI ever offered. A
	 * marketplace could not add "item never arrived"; a dating community could not
	 * add "asked me for money".
	 *
	 * The copies had already drifted: the shell localisation and the dialog JS
	 * were both missing `fake`, so "Fake account" was offered in the profile modal
	 * and nowhere else.
	 *
	 * A slug added through the filter gets a label from
	 * buddynext_report_reason_labels; without one it is humanised from the slug so
	 * it is at least offered rather than silently dropped.
	 *
	 * @since 1.1.6
	 *
	 * @return array<string, string> Ordered slug => label.
	 */
	public static function reason_choices(): array {
		if ( null === self::$reason_labels_cache ) {
			$labels = array(
				'spam'           => __( 'Spam', 'buddynext' ),
				'harassment'     => __( 'Harassment or hate speech', 'buddynext' ),
				'misinformation' => __( 'Misinformation', 'buddynext' ),
				'inappropriate'  => __( 'Inappropriate content', 'buddynext' ),
				'fake'           => __( 'Fake account', 'buddynext' ),
				'impersonation'  => __( 'Impersonation', 'buddynext' ),
				'other'          => __( 'Something else', 'buddynext' ),
			);

			/**
			 * Filters the labels shown for report reasons.
			 *
			 * Pair this with buddynext_report_reasons: that filter decides which
			 * reasons EXIST and are accepted, this one decides how they read.
			 *
			 * @since 1.1.6
			 *
			 * @param array<string, string> $labels Slug => label.
			 */
			self::$reason_labels_cache = (array) apply_filters( 'buddynext_report_reason_labels', $labels );
		}

		$labels  = self::$reason_labels_cache;
		$choices = array();

		foreach ( self::reasons() as $slug ) {
			$slug = (string) $slug;
			if ( '' === $slug ) {
				continue;
			}

			$choices[ $slug ] = isset( $labels[ $slug ] )
				? (string) $labels[ $slug ]
				// No label supplied: humanise rather than drop. An offered reason
				// with an ugly label is recoverable; a missing one is invisible.
				: ucfirst( str_replace( array( '_', '-' ), ' ', $slug ) );
		}

		// `other` is the catch-all, so it belongs last however the filters ordered
		// things — a custom reason appended after it would otherwise read as an
		// afterthought to "Something else".
		if ( isset( $choices['other'] ) ) {
			$bn_other = $choices['other'];
			unset( $choices['other'] );
			$choices['other'] = $bn_other;
		}

		return $choices;
	}

	/**
	 * Allowed report reasons, filterable via buddynext_report_reasons.
	 *
	 * Filters should return a SUPERSET of the core reasons — the UI offers a
	 * fixed vocabulary and the DB column is VARCHAR(32); add custom reasons but
	 * do not remove core ones. Memoised so both validation sites see one list.
	 *
	 * @return string[]
	 */
	public static function reasons(): array {
		if ( null === self::$reasons_cache ) {
			self::$reasons_cache = array_values(
				array_unique(
					array_map( 'strval', (array) apply_filters( 'buddynext_report_reasons', self::REASONS ) )
				)
			);
		}

		return self::$reasons_cache;
	}

	/**
	 * Human-readable labels for every allowed report reason.
	 *
	 * The single label source for every surface that prints a reason —
	 * admin Reports queue, Moderation:Bulk (Pro), filter dropdowns — so
	 * casing never drifts between screens. Reasons added through the
	 * `buddynext_report_reasons` filter fall back to a Title-cased slug.
	 *
	 * @return array<string,string> Reason slug => translated label.
	 */
	public static function reason_labels(): array {
		$labels = array(
			'spam'           => __( 'Spam', 'buddynext' ),
			'harassment'     => __( 'Harassment', 'buddynext' ),
			'misinformation' => __( 'Misinformation', 'buddynext' ),
			'inappropriate'  => __( 'Inappropriate', 'buddynext' ),
			'fake'           => __( 'Fake / scam', 'buddynext' ),
			'impersonation'  => __( 'Impersonation', 'buddynext' ),
			'other'          => __( 'Other', 'buddynext' ),
		);

		$out = array();
		foreach ( self::reasons() as $reason ) {
			$out[ $reason ] = $labels[ $reason ] ?? self::fallback_reason_label( $reason );
		}

		return $out;
	}

	/**
	 * Human-readable label for a single report reason.
	 *
	 * @param string $reason Reason slug (e.g. 'spam').
	 * @return string Translated label, or a Title-cased slug for unknown reasons.
	 */
	public static function reason_label( string $reason ): string {
		return self::reason_labels()[ $reason ] ?? self::fallback_reason_label( $reason );
	}

	/**
	 * Title-case a reason slug that has no canonical label (filter-added).
	 *
	 * @param string $reason Reason slug.
	 * @return string Title-cased label.
	 */
	private static function fallback_reason_label( string $reason ): string {
		return ucwords( str_replace( array( '-', '_' ), ' ', $reason ) );
	}

	/**
	 * Valid appeal decision values.
	 */
	private const APPEAL_DECISIONS = array( 'approved', 'denied' );

	/**
	 * Maximum stored length of a report's free-text notes. Mirrors the report
	 * modal's maxlength=500 and is enforced server-side so a direct API caller
	 * cannot exceed it.
	 */
	private const NOTE_MAX_LENGTH = 500;

	/**
	 * Minimum account age (days) a reporter must have before their report counts
	 * toward an automatic sanction: Free's auto-hide and Pro's report-threshold rules.
	 *
	 * @return int
	 */
	public static function min_reporter_age_days(): int {
		/**
		 * Minimum account age (days) a reporter must have before their report
		 * counts toward auto-hide. Without it, N brand-new sockpuppet accounts
		 * could each file one report and hide any post with no moderator ever
		 * involved — the brigading hole this card closed. Established members
		 * (and the system reporter, id 0) still trigger auto-hide normally.
		 *
		 * @since 1.2.0
		 *
		 * @param int $days Minimum account age in days. Default 7.
		 */
		return max( 0, (int) apply_filters( 'buddynext_auto_hide_min_account_age_days', 7 ) );
	}

	/**
	 * File the automatic report when a content check let the words through but flagged them.
	 *
	 * @since 1.3.6
	 *
	 * @param mixed  $verdict     What SafeguardService::check_content() answered.
	 * @param string $object_type Object type.
	 * @param int    $object_id   Saved object.
	 * @param string $text        The words, when the reported object does not show them (an album name reported on its member).
	 * @return void
	 */
	public static function report_if_flagged( $verdict, string $object_type, int $object_id, string $text = '' ): void {
		if ( ! SafeguardService::is_flag_verdict( $verdict ) ) {
			return;
		}
		$note = SafeguardService::flag_reason( $verdict );
		if ( '' !== $text ) {
			/* translators: 1: which rule fired and the word it matched. 2: what the member wrote. */
			$note = sprintf( __( '%1$s. Text: "%2$s"', 'buddynext' ), $note, wp_html_excerpt( $text, 200, '…' ) );
		}
		self::auto_flag( $object_type, $object_id, $note, 0, SafeguardService::report_reason( $verdict ) );
	}

	/**
	 * File a system-generated report against auto-flagged content.
	 *
	 * This is what a severity=flag rule DOES: the content publishes, and a report
	 * lands in the moderation queue so a human reviews it after the fact. Reporter
	 * id 0 marks the report as system-generated; 'inappropriate' is the closest
	 * valid default reason for an automated flag, and the rule's own message is preserved
	 * as free-text notes so the reviewer can see which rule fired and why.
	 *
	 * Static, because all five content surfaces (posts, post edits, comments,
	 * direct messages, profile fields) need it and each previously resolved the
	 * service by hand - or, in four cases out of five, did not report at all and
	 * rejected the content instead.
	 *
	 * @param string $object_type Object type ('post', 'comment', 'user', 'message').
	 * @param int    $object_id   Object that was flagged.
	 * @param string $reason      Human-readable flag message, stored as notes.
	 * @param int    $space_id    Space context (0 = none).
	 * @param string $report_reason Reason slug the report is filed under; 'inappropriate' unless the
	 *                              rule that fired says otherwise (see SafeguardService::report_reason()).
	 * @param bool   $new_wording   False when the flagged words were already there: a closed report with the
	 *                              same note then stays closed.
	 * @return void
	 */
	public static function auto_flag( string $object_type, int $object_id, string $reason, int $space_id = 0, string $report_reason = 'inappropriate', bool $new_wording = true ): void {
		if ( $object_id <= 0 || '' === trim( $reason ) ) {
			return;
		}

		$moderation = function_exists( 'buddynext_service' )
			? buddynext_service( 'moderation' )
			: new self();

		if ( ! $moderation instanceof self ) {
			return;
		}

		$filed = $moderation->report( 0, $object_type, $object_id, $report_reason, $space_id, $reason );
		if ( ! is_wp_error( $filed ) || 'already_reported' !== $filed->get_error_code() ) {
			return;
		}

		// One automatic report per item, open or closed. An edit that is flagged again is new wording nobody reviewed,
		// so its report carries the new reason and is open again. One that was escalated stays escalated.
		global $wpdb;
		$note = mb_substr( sanitize_textarea_field( $reason ), 0, self::NOTE_MAX_LENGTH );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->prefix}bn_reports
				 SET reason = %s, notes = %s, status = IF( status = 'escalated', status, 'pending' ), resolved_by = NULL, resolved_at = NULL, created_at = UTC_TIMESTAMP()
				 WHERE reporter_id = 0 AND object_type = %s AND object_id = %d AND ( 1 = %d OR notes <> %s )",
				$report_reason,
				$note,
				$object_type,
				$object_id,
				(int) $new_wording,
				$note
			)
		);
		self::forget_open_reports();
	}

	/**
	 * Resolve the author of a reportable object, for the self-report guard.
	 *
	 * Returns the user id that owns the target, or 0 when it has no resolvable
	 * author (a type we do not own, or an object that is gone). A 'user' target
	 * IS its own author — reporting user #5 is self-reporting when the reporter is
	 * user #5. Degrades to 0 (no self-report block) when services are unavailable,
	 * so the guard never fatals the report path.
	 *
	 * @param string $object_type Sanitised object type.
	 * @param int    $object_id   Object id.
	 * @return int Owning user id, or 0 when unresolvable.
	 */
	private function report_target_author( string $object_type, int $object_id ): int {
		if ( $object_id <= 0 ) {
			return 0;
		}

		if ( 'user' === $object_type ) {
			return $object_id;
		}

		if ( 'space' === $object_type ) {
			global $wpdb;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			return (int) $wpdb->get_var( $wpdb->prepare( "SELECT owner_id FROM {$wpdb->prefix}bn_spaces WHERE id = %d", $object_id ) );
		}

		if ( ! function_exists( 'buddynext_service' ) ) {
			return 0;
		}

		if ( 'post' === $object_type ) {
			$posts = buddynext_service( 'post_service' );
			return $posts instanceof \BuddyNext\Feed\PostService ? (int) $posts->get_author_id( $object_id ) : 0;
		}

		if ( 'comment' === $object_type ) {
			$comments = buddynext_service( 'comments' );
			if ( $comments instanceof \BuddyNext\Comments\CommentService ) {
				$comment = $comments->get( $object_id );
				return null !== $comment ? (int) $comment['user_id'] : 0;
			}
		}

		// A type an integration owns (media, forum topics): the same author seam the
		// queue and the takedown notice use. Documented in ModerationListener.
		if ( in_array( $object_type, self::MIRRORED_TYPES, true ) ) {
			return (int) apply_filters( 'buddynext_removed_content_author', 0, $object_type, $object_id );
		}

		return 0;
	}

	/**
	 * The space a reported object belongs to, or 0.
	 *
	 * A post is in its own space; a comment is in its post's space; an integration names
	 * its own (a photo shown only in one space). Anything else
	 * (a member, a message, a space itself) belongs to no space queue - a report
	 * about a space goes to the community's moderators, not to its own owners.
	 *
	 * @param string $object_type Object type.
	 * @param int    $object_id   Object ID.
	 * @return int
	 */
	private function space_for_object( string $object_type, int $object_id ): int {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		if ( 'post' === $object_type ) {
			return (int) $wpdb->get_var( $wpdb->prepare( "SELECT space_id FROM {$wpdb->prefix}bn_posts WHERE id = %d", $object_id ) );
		}
		if ( 'comment' === $object_type ) {
			return (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT p.space_id FROM {$wpdb->prefix}bn_comments c JOIN {$wpdb->prefix}bn_posts p ON p.id = c.object_id WHERE c.id = %d AND c.object_type = 'post'",
					$object_id
				)
			);
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		/**
		 * The space whose moderators handle a report on something an integration owns.
		 *
		 * @since 1.3.6
		 *
		 * @param int    $space_id    Space id, 0 for the site's moderators only.
		 * @param string $object_type Object type.
		 * @param int    $object_id   Object ID.
		 */
		return (int) apply_filters( 'buddynext_report_space', 0, $object_type, $object_id );
	}

	/**
	 * Whether the reporter may not see this post or comment, or it was removed
	 * but keeps its row (a deleted comment's placeholder). A post, and a comment's
	 * parent post, go through PostService::visibility_error(), the one read gate
	 * (an author hidden from the reporter, space membership, audience, unreadable
	 * status such as draft, held, under review or taken down); a comment's own
	 * author is checked with PrivacyService::is_hidden_from(). A member reports
	 * only what they can see.
	 *
	 * @param string $object_type Object type.
	 * @param int    $object_id   Object id.
	 * @param int    $reporter_id Reporting user.
	 * @return bool
	 */
	private function hidden_from_reporter( string $object_type, int $object_id, int $reporter_id ): bool {
		if ( 'post' === $object_type ) {
			return null !== ( new \BuddyNext\Feed\PostService() )->visibility_error( $object_id, $reporter_id );
		}
		// A hidden account answers as one that does not exist. A block stays
		// reportable: blocking someone and reporting them go together.
		if ( 'user' === $object_type ) {
			return ! $this->sees_hidden_authors( $reporter_id ) && $this->hides_author_from( $object_id, $reporter_id );
		}
		if ( 'comment' !== $object_type ) {
			/**
			 * Whether a member may not see the partner-owned thing they report.
			 *
			 * The plugin that owns the type answers. Messages and media belong to
			 * WPMediaVerse, so with nobody to answer they do not exist here and the
			 * report is refused like one on content that is gone.
			 *
			 * @since 1.3.6
			 *
			 * @param bool   $hidden      Default true for a message or media, false for any other type.
			 * @param string $object_type Object type.
			 * @param int    $object_id   Object id.
			 * @param int    $reporter_id Reporting member.
			 */
			return (bool) apply_filters( 'buddynext_report_target_hidden', in_array( $object_type, array( 'message', 'media' ), true ), $object_type, $object_id, $reporter_id );
		}
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT object_type, object_id, user_id, is_deleted FROM {$wpdb->prefix}bn_comments WHERE id = %d", $object_id ), ARRAY_A );
		if ( ! is_array( $row ) || ! empty( $row['is_deleted'] ) ) {
			return true;
		}
		// A comment by a member hidden from the reporter is not one they can see.
		return ( 'post' === $row['object_type'] && $this->hidden_from_reporter( 'post', (int) $row['object_id'], $reporter_id ) )
			|| buddynext_service( 'privacy' )->is_hidden_from( (int) $row['user_id'], $reporter_id, buddynext_service( 'comments' )->space_of( (string) $row['object_type'], (int) $row['object_id'] ) );
	}

	/**
	 * Submit a report on an object.
	 *
	 * Each user may only report a given object once (UNIQUE KEY enforced at DB).
	 *
	 * @param int    $reporter_id Reporting user.
	 * @param string $object_type Object type (e.g. 'post', 'comment', 'user').
	 * @param int    $object_id   Object ID.
	 * @param string $reason      Report reason (one of REASONS).
	 * @param int    $space_id    Ignored: the space is derived from the object (kept for callers).
	 * @param string $notes       Optional free-text notes.
	 * @return int|WP_Error Inserted report ID or WP_Error on duplicate/validation.
	 */
	public function report( int $reporter_id, string $object_type, int $object_id, string $reason, int $space_id = 0, string $notes = '' ): int|WP_Error {
		$reason = sanitize_key( $reason );

		if ( ! in_array( $reason, self::reasons(), true ) ) {
			$reason = 'other';
		}

		// Enforce the notes length server-side. The modal caps input at 500 via
		// maxlength, but a direct REST/API caller bypasses that; truncate once so
		// the stored row and the returned row agree.
		$notes = mb_substr( sanitize_textarea_field( $notes ), 0, self::NOTE_MAX_LENGTH );

		$object_type = sanitize_key( $object_type );

		// The space is a fact about the reported object, not something a client
		// may choose: derive it here and ignore the argument (card 10343966478).
		// A client-sent value used to decide which space queue saw the report,
		// and comment reports never sent one.
		$space_id = $this->space_for_object( $object_type, $object_id );

		// The controller comment long claimed this method validated the target; it
		// did not — only sanitize_key() ran, so a report against object_type 'zzz'
		// id 999999999 wrote a row that no moderator could ever action. Closed
		// enum + existence check, sharing the same front door as reactions and
		// comments (buddynext_validate_object_target). 422 for a bogus type, 404
		// for a target that is gone.
		$allowed = self::reportable_types();
		$valid   = buddynext_validate_object_target( $object_type, $object_id, $allowed );
		if ( is_wp_error( $valid ) ) {
			return $valid;
		}

		// Content the reporter cannot see, or a deleted comment's placeholder, gets
		// the same 404 as content that is gone, so a report never confirms an id.
		// System flags (reporter 0: safeguards, AI sweep) may file on held or
		// restricted content, so they skip this member gate.
		if ( $reporter_id > 0 && $this->hidden_from_reporter( $object_type, $object_id, $reporter_id ) ) {
			return new WP_Error( 'object_not_found', __( 'That content no longer exists.', 'buddynext' ), array( 'status' => 404 ) );
		}

		// A hidden (secret) space must not confirm it exists to someone who cannot
		// see it: the same 404 as a missing one, from the one visibility rule. The system (reporter 0) may file on it.
		if ( 'space' === $object_type && $reporter_id > 0
			&& ! \BuddyNext\Spaces\SpaceVisibility::can_view_space( ( new \BuddyNext\Spaces\SpaceService() )->get( $object_id ), $reporter_id ) ) {
			return new WP_Error( 'object_not_found', __( 'That content no longer exists.', 'buddynext' ), array( 'status' => 404 ) );
		}

		// You cannot report your own content. Reporting yourself is either a
		// mistake or an attempt to pad an object's report count toward auto-hide;
		// either way it is never a real safety signal.
		if ( $reporter_id > 0 && $reporter_id === $this->report_target_author( $object_type, $object_id ) ) {
			return new WP_Error(
				'cannot_report_own',
				__( 'You cannot report your own content.', 'buddynext' ),
				array( 'status' => 422 )
			);
		}

		// Per-reporter rate limit so one account cannot machine-gun the queue
		// (option buddynext_report_rate_limit, default 10/min; 0 disables). Same
		// shared RateLimiter the comment path uses: atomic incr, object-cache
		// backed, transient fallback.
		$report_rate_limit = (int) get_option( 'buddynext_report_rate_limit', 10 );
		if ( $report_rate_limit > 0 && $reporter_id > 0 ) {
			$rate_bucket = 'bn_report_rate_' . $reporter_id . '_' . (int) floor( time() / MINUTE_IN_SECONDS );
			if ( \BuddyNext\Core\RateLimiter::hit( $rate_bucket, 2 * MINUTE_IN_SECONDS ) > $report_rate_limit ) {
				return new WP_Error(
					'rate_limited',
					__( 'You are reporting too quickly. Please wait a moment.', 'buddynext' ),
					array( 'status' => 429 )
				);
			}
		}

		global $wpdb;

		// Check for existing report by this user on this object.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$existing = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT id FROM {$wpdb->prefix}bn_reports
				 WHERE reporter_id = %d AND object_type = %s AND object_id = %d",
				$reporter_id,
				sanitize_key( $object_type ),
				$object_id
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		if ( null !== $existing ) {
			$already_message = 'user' === sanitize_key( $object_type )
				? __( 'You have already reported this member.', 'buddynext' )
				: __( 'You have already reported this content.', 'buddynext' );
			// 409: a duplicate report is a conflict, not a malformed request. The
			// status belongs HERE and not only on the REST controller — report() is
			// also reached from wp-cli and from internal callers, and an error with
			// no status becomes a 500 for any of them. Mirrors already_resolved
			// below, which has carried its own 409 since it was written.
			return new WP_Error( 'already_reported', $already_message, array( 'status' => 409 ) );
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->insert(
			$wpdb->prefix . 'bn_reports',
			array(
				'reporter_id' => $reporter_id,
				'object_type' => sanitize_key( $object_type ),
				'object_id'   => $object_id,
				'reason'      => $reason,
				'space_id'    => $space_id > 0 ? $space_id : null,
				'notes'       => $notes,
				// Store UTC explicitly. The column default is MySQL
				// CURRENT_TIMESTAMP, which records the DB server's local time —
				// on a non-UTC server that mismatches resolved_at (written by
				// PHP in UTC) and makes the queue's relative time skew by the
				// GMT offset. Keep all report timestamps in UTC.
				'created_at'  => current_time( 'mysql', true ),
			),
			array( '%d', '%s', '%d', '%s', '%d', '%s', '%s' )
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		$report_id = (int) $wpdb->insert_id;
		self::forget_open_reports();

		// Bust the per-viewer report-state cache so the action menu flips to
		// "Reported" immediately on the next render.
		wp_cache_delete( "reported_{$reporter_id}_" . sanitize_key( $object_type ) . "_{$object_id}", self::CACHE_GROUP );

		$report_row = array(
			'report_id'   => $report_id,
			'reporter_id' => $reporter_id,
			'object_type' => sanitize_key( $object_type ),
			'object_id'   => $object_id,
			'reason'      => $reason,
			'space_id'    => $space_id > 0 ? $space_id : null,
			'notes'       => sanitize_textarea_field( $notes ),
		);

		/**
		 * Fires after a report is submitted.
		 *
		 * @param int    $report_id   New report ID.
		 * @param string $object_type Object type reported.
		 * @param int    $object_id   Object ID reported.
		 * @param int    $reporter_id User who submitted the report.
		 */
		do_action( 'buddynext_report_created', $report_id, sanitize_key( $object_type ), $object_id, $reporter_id );

		// Auto-hide: once a post OR comment accrues enough distinct reports, pull it
		// out of public view into the moderation queue. Enforces the Settings →
		// Moderation → "Auto-Hide Threshold" setting (0 = disabled), shared by both
		// (no separate comment threshold, by decision). A post moves to its own
		// 'under_review' status; a comment sets is_hidden (its reversible mirror,
		// distinct from the is_deleted takedown) — see auto_hide_post() /
		// auto_hide_comment().
		$hide_type = sanitize_key( $object_type );
		if ( in_array( $hide_type, array( 'post', 'comment' ), true ) ) {
			$auto_hide_threshold = (int) get_option( 'buddynext_auto_hide_threshold', 5 );
			if ( $auto_hide_threshold > 0 ) {
				$age_cutoff = gmdate( 'Y-m-d H:i:s', time() - ( self::min_reporter_age_days() * DAY_IN_SECONDS ) );

				// Distinct reporters (one row per reporter — the dup guard above
				// enforces that) whose account is older than the cutoff, plus the
				// system reporter (id 0, the safeguard auto-report, always trusted).
				// Only OPEN reports count: without the status filter, dismissed or
				// resolved lifetime reports were tallied, so a single new report could
				// re-hide content a moderator had already cleared.
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$report_total = (int) $wpdb->get_var(
					$wpdb->prepare(
						"SELECT COUNT(*) FROM {$wpdb->prefix}bn_reports r
						 LEFT JOIN {$wpdb->users} u ON u.ID = r.reporter_id
						 WHERE r.object_type = %s AND r.object_id = %d
						   AND r.status IN ( 'pending', 'escalated' )
						   AND ( r.reporter_id = 0 OR ( u.user_registered IS NOT NULL AND u.user_registered <= %s ) )",
						$hide_type,
						$object_id,
						$age_cutoff
					)
				);
				if ( $report_total >= $auto_hide_threshold ) {
					if ( 'post' === $hide_type ) {
						$this->auto_hide_post( $object_id );
					} else {
						$this->auto_hide_comment( $object_id );
					}
				}
			}
		}

		/**
		 * Filter the list of automated actions to apply after a report is inserted.
		 *
		 * Free always returns an empty array (no auto-actions). Pro rules engines
		 * stack actions here. Each action is an associative array with at minimum
		 * an 'action' key. Supported action shapes:
		 *   ['action' => 'remove',  'reason' => string]
		 *   ['action' => 'warn',    'user_id' => int, 'reason' => string]
		 *   ['action' => 'suspend', 'user_id' => int, 'reason' => string, 'duration_days' => int]
		 *
		 * @since 1.0.0
		 *
		 * @param array $actions    Array of auto-action descriptors. Default empty array.
		 * @param array $report     Inserted report data including report_id.
		 */
		$auto_actions = (array) apply_filters( 'buddynext_moderation_auto_actions', array(), $report_row );

		foreach ( $auto_actions as $auto_action ) {
			if ( ! is_array( $auto_action ) || empty( $auto_action['action'] ) ) {
				continue;
			}

			$action_slug = sanitize_key( (string) $auto_action['action'] );

			switch ( $action_slug ) {
				case 'remove':
					// Same takedown pipeline the moderator-driven remove_content()
					// uses, so an automated removal and a manual one behave
					// identically (and both fire buddynext_content_removed). Like the
					// manual path, a takedown that happened resolves every open report
					// on the content as the system, so the queue does not keep offering
					// removal work on content that is gone (card 10556665592). The rule
					// already decided, so the moderator check is skipped (actor 0 holds
					// no authority); the reporters are told, as after a manual removal.
					if ( $this->remove_object( sanitize_key( $object_type ), $object_id, 0 ) ) {
						$this->set_status(
							$report_id,
							0,
							'resolved',
							0,
							array(
								'action' => 'remove_content',
								'note'   => 'Automated rule removal: ' . (string) ( $auto_action['audit_note'] ?? $auto_action['reason'] ?? '' ),
							),
							true
						);
					}
					break;

				case 'warn':
					if ( ! empty( $auto_action['user_id'] ) ) {
						/**
						 * Fires when an automated moderation action warns a user.
						 * Canonical signature ( user_id, by_user_id, reason ).
						 *
						 * @param int    $user_id    User being warned.
						 * @param int    $by_user_id System actor (0 = automated).
						 * @param string $reason     Warning message/reason.
						 */
						do_action( 'buddynext_user_warned', (int) $auto_action['user_id'], 0, (string) ( $auto_action['reason'] ?? '' ) );

						// Auto-warn fires the hook directly (it does not route through
						// warn(), which is where manual warns log), so record it here or
						// rule-driven warnings leave no audit entry.
						( new ModerationLogService() )->log(
							0,
							'warn',
							array(
								'object_type'    => 'user',
								'object_id'      => (int) $auto_action['user_id'],
								'target_user_id' => (int) $auto_action['user_id'],
								'note'           => 'Automated rule warning: ' . (string) ( $auto_action['reason'] ?? '' ),
							)
						);
					}
					break;

				case 'suspend':
					// This case did not exist. Pro's RulesService has always been able to
					// emit a `suspend` action (THRESHOLD_ACTIONS = ['remove','suspend'],
					// and its config validation accepts it) — and this switch had no
					// `suspend` case and no `default`, so the action fell straight through
					// in silence. An owner could configure an auto-suspend rule, save it,
					// see it listed, and it would never once fire. No error, no log entry.
					//
					// Free's own docblock four lines above this method already documented
					// the payload it was ignoring.
					if ( ! empty( $auto_action['user_id'] ) ) {
						// suspend_user(), NOT suspend(). The bare suspend() primitive
						// inserts the row and fires NOTHING — so the member would be
						// suspended with no notification, no outbound webhook and no
						// analytics event (three listeners hang off
						// buddynext_user_suspended). suspend_user() is the wired path,
						// and it is what the moderation queue itself calls.
						//
						// duration_days is load-bearing: 0 (or absent) means PERMANENT.
						// Pro sends an explicit length and warns about exactly this
						// ("without duration_days Free's ModerationService creates a
						// permanent ban that only a manual unsuspend can lift"), so a rule
						// the owner configured as "7 days" must never become a lifetime
						// ban because a key went missing in transit. Default to Pro's own
						// 7 rather than to permanent.
						$bn_duration = isset( $auto_action['duration_days'] )
							? max( 1, (int) $auto_action['duration_days'] )
							: 7;

						// suspend_user() now owns the audit write (card 10264294456), so
						// pass the rule-driven action slug + note through its $audit
						// descriptor instead of a separate log() here — one row, no
						// double-log, and the automated 'suspend' slug is preserved
						// distinct from the manual 'suspend_user'.
						$this->suspend_user(
							(int) $auto_action['user_id'],
							0, // System actor — same convention as `warn` above.
							(string) ( $auto_action['reason'] ?? '' ),
							array( 'duration_days' => $bn_duration ),
							array(
								'action'      => 'suspend',
								'object_type' => 'user',
								'object_id'   => (int) $auto_action['user_id'],
								// The member reads `reason`; the log keeps the rule detail when the
								// rules engine sends it separately as `audit_note`.
								'note'        => 'Automated rule suspension: ' . (string) ( $auto_action['audit_note'] ?? $auto_action['reason'] ?? '' ),
							)
						);
					}
					break;

				default:
					// The missing default is the real defect class here, not the missing
					// `suspend` case: an unrecognised action was swallowed without a
					// sound, which is why an entire configurable feature could be dead
					// for months with nobody noticing. The next action type Pro adds
					// would have been swallowed the same way.
					if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
						_doing_it_wrong(
							__METHOD__,
							sprintf(
								/* translators: %s: the unhandled moderation action slug. */
								esc_html__( 'Unhandled automated moderation action "%s": it was configured, and nothing ran.', 'buddynext' ),
								esc_html( $action_slug )
							),
							'1.0.8'
						);
					}
					break;
			}
		}

		return $report_id;
	}

	/**
	 * Whether a user has already reported a given object.
	 *
	 * Backs the post-card UI so the action menu can surface a "Reported" state
	 * instead of re-offering the Report action (the DB UNIQUE KEY on
	 * reporter_id/object_type/object_id already blocks duplicates server-side;
	 * this lets the UI reflect that). The lookup is a single index seek on that
	 * UNIQUE KEY, so it is cheap enough to call per reportable post — mirroring
	 * how the card already resolves per-viewer bookmark state.
	 *
	 * @param int    $reporter_id Reporting user (0 returns false).
	 * @param string $object_type Object type (e.g. 'post', 'comment', 'user').
	 * @param int    $object_id   Object ID.
	 * @return bool True when this user has an existing report on the object.
	 */
	public function user_has_reported( int $reporter_id, string $object_type, int $object_id ): bool {
		if ( $reporter_id <= 0 || $object_id <= 0 ) {
			return false;
		}

		$object_type = sanitize_key( $object_type );

		// Per-viewer cache ('1'/'0'); primed en masse by user_reported_map() so the
		// SSR feed does not run one report-state seek per card, and busted in
		// report() when this viewer files a report on the object.
		$key    = "reported_{$reporter_id}_{$object_type}_{$object_id}";
		$cached = wp_cache_get( $key, self::CACHE_GROUP );
		if ( false !== $cached ) {
			return '1' === (string) $cached;
		}

		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$existing = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT id FROM {$wpdb->prefix}bn_reports
				 WHERE reporter_id = %d AND object_type = %s AND object_id = %d
				 LIMIT 1",
				$reporter_id,
				$object_type,
				$object_id
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		$has = null !== $existing;
		wp_cache_set( $key, $has ? '1' : '0', self::CACHE_GROUP, self::CACHE_TTL );

		return $has;
	}

	/**
	 * Batch report-state for a set of objects of one type in ONE query.
	 *
	 * Returns a map of object_id => bool (has the viewer reported it). Warms the
	 * per-viewer user_has_reported() cache for every requested id, so a later
	 * per-card lookup during SSR render is a free cache hit — the whole page's
	 * report state costs this one query.
	 *
	 * @param int    $reporter_id Viewer.
	 * @param string $object_type Object type (e.g. 'post').
	 * @param int[]  $object_ids  Object IDs to look up.
	 * @return array<int,bool> object_id => reported?
	 */
	public function user_reported_map( int $reporter_id, string $object_type, array $object_ids ): array {
		$object_type = sanitize_key( $object_type );
		$object_ids  = array_values( array_unique( array_filter( array_map( 'absint', $object_ids ) ) ) );

		$map = array();
		foreach ( $object_ids as $id ) {
			$map[ $id ] = false;
		}

		if ( $reporter_id <= 0 || empty( $object_ids ) ) {
			return $map;
		}

		global $wpdb;

		$placeholders = implode( ',', array_fill( 0, count( $object_ids ), '%d' ) );
		$params       = array_merge( array( $reporter_id, $object_type ), $object_ids );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		$rows = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT object_id FROM {$wpdb->prefix}bn_reports
				 WHERE reporter_id = %d AND object_type = %s AND object_id IN ( {$placeholders} )",
				$params
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

		foreach ( (array) $rows as $id ) {
			$map[ (int) $id ] = true;
		}

		foreach ( $map as $id => $reported ) {
			wp_cache_set( "reported_{$reporter_id}_{$object_type}_{$id}", $reported ? '1' : '0', self::CACHE_GROUP, self::CACHE_TTL );
		}

		return $map;
	}

	/**
	 * Auto-hide a reported post by moving it to the 'under_review' state.
	 *
	 * Only flips a currently 'published' post (never touches drafts, scheduled,
	 * or already-removed posts), so the public feed stops showing it while the
	 * moderation queue retains the open reports for a human decision.
	 *
	 * `under_review`, not `pending`. This used to write 'pending' — the same value
	 * pre-moderation uses for a NEW post awaiting approval — so an auto-hidden
	 * post appeared in the moderation Pending tab as well as the Reports tab, and
	 * both of the Pending tab's actions were wrong for it: Approve republished
	 * reported content with its reports still open, Reject deleted the post and
	 * left the reports pointing at nothing. Neither resolved a single report. The
	 * two states are answered by different people on different screens, so they
	 * are different values; the Pending tab's queries filter on = 'pending' and
	 * now exclude these without needing to know they exist.
	 *
	 * @param int $post_id Post to hide.
	 * @return void
	 */
	private function auto_hide_post( int $post_id ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$updated = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->prefix}bn_posts SET status = 'under_review', updated_at = UTC_TIMESTAMP() WHERE id = %d AND status = 'published'",
				$post_id
			)
		);

		if ( $updated > 0 ) {
			/**
			 * Fires when a post is auto-hidden after reaching the report threshold.
			 *
			 * @param int $post_id The post that was hidden.
			 */
			do_action( 'buddynext_post_auto_hidden', $post_id );
		}
	}

	/**
	 * Auto-hide a comment that reached the report threshold.
	 *
	 * The comment mirror of auto_hide_post(): it sets is_hidden — a reversible
	 * "Under review" state — because bn_comments has no status column. Guarded on a
	 * currently VISIBLE, non-deleted comment so it never revives a takedown
	 * (is_deleted) and never double-fires. The post's comment_count is recounted (it
	 * now excludes hidden comments) so the public count drops with the comment,
	 * while the moderation queue keeps the open reports for a human decision.
	 *
	 * @param int $comment_id Comment to hide.
	 * @return void
	 */
	private function auto_hide_comment( int $comment_id ): void {
		if ( buddynext_service( 'comments' )->set_hidden( $comment_id, true ) ) {
			/**
			 * Fires when a comment is auto-hidden after reaching the report threshold.
			 *
			 * @param int $comment_id The comment that was hidden.
			 * @param int $actor_id   Who hid it (0 = the automatic report threshold).
			 */
			do_action( 'buddynext_comment_hidden', $comment_id, 0 );
		}
	}

	/**
	 * Whether a viewer may see and act on hidden ("Under review") content in a space.
	 *
	 * The same scope the report queue uses: a site-wide community moderator (or
	 * administrator) sees hidden content anywhere; a space owner/moderator sees it in
	 * their own space. Exposed so the comment read layer can decide who a hidden
	 * comment is still shown to (its author aside, which the caller handles).
	 *
	 * @param int $viewer_id Viewer to check.
	 * @param int $space_id  Space the content lives in (0 = not space-scoped).
	 * @return bool
	 */
	public function can_moderate_space_content( int $viewer_id, int $space_id ): bool {
		return $this->is_site_moderator( $viewer_id, 'buddynext-moderation/review-queue' )
			|| $this->actor_moderates_space( $viewer_id, $space_id );
	}

	/**
	 * Dismiss a report (no action taken — false positive).
	 *
	 * @param int      $report_id   Report to dismiss.
	 * @param int      $actor_id    Admin acting on the report (authority).
	 * @param int|null $resolved_by Actor to RECORD on the row; null = $actor_id.
	 *                              Pass 0 for an automated/system action so the
	 *                              queue shows System, not an admin (card 10264294554).
	 * @param array    $audit       Audit-log overrides (see set_status()); a caller
	 *                              with a specific action/note (Pro AI) passes them.
	 * @return true|WP_Error
	 */
	public function dismiss( int $report_id, int $actor_id, ?int $resolved_by = null, array $audit = array() ): bool|WP_Error {
		return $this->set_status( $report_id, $actor_id, 'dismissed', $resolved_by, $audit );
	}

	/**
	 * Id of one still-open report on an object, or 0 when none is open.
	 *
	 * Resolving or dismissing any one clears every open report on the same object,
	 * so a caller that only knows the object needs just this one id.
	 *
	 * @param string $object_type Reported object type.
	 * @param int    $object_id   Reported object id.
	 * @param int    $not_by      Leave out reports this member filed (0 = count every report).
	 * @return int
	 */
	public function open_report_id_for( string $object_type, int $object_id, int $not_by = 0 ): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT id FROM {$wpdb->prefix}bn_reports WHERE object_type = %s AND object_id = %d AND status IN ('pending','escalated') AND ( %d = 0 OR reporter_id <> %d ) ORDER BY id ASC LIMIT 1",
				sanitize_key( $object_type ),
				$object_id,
				$not_by,
				$not_by
			)
		);
	}

	/**
	 * Who reported an object, with reports in one of these states.
	 *
	 * @since 1.3.6
	 *
	 * @param string   $object_type Reported object type.
	 * @param int      $object_id   Reported object id.
	 * @param string[] $statuses    Report states.
	 * @return int[] Member ids, 0 for an automatic report.
	 */
	public function reporters_of( string $object_type, int $object_id, array $statuses = array( 'pending', 'escalated' ) ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT DISTINCT reporter_id, status FROM {$wpdb->prefix}bn_reports WHERE object_type = %s AND object_id = %d", sanitize_key( $object_type ), $object_id ), ARRAY_A );
		$rows = array_filter( $rows, static fn( array $row ): bool => in_array( $row['status'], $statuses, true ) );
		return array_values( array_unique( array_map( 'intval', array_column( $rows, 'reporter_id' ) ) ) );
	}

	/**
	 * Name the Space on older reports of a photo, file or chat message, so its own moderators see them.
	 *
	 * Runs once in the background on the upgrade to 1.3.6. It fills an empty Space and changes nothing else.
	 *
	 * @since 1.3.6
	 *
	 * @param int $after_id Keyset cursor: only reports with a higher id.
	 * @return int Cursor for the next batch, 0 when there is none.
	 */
	public function fill_report_spaces( int $after_id = 0 ): int {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, object_type, object_id FROM {$wpdb->prefix}bn_reports WHERE id > %d AND space_id IS NULL AND object_type IN ('media','message') ORDER BY id ASC LIMIT 200", $after_id ) );
		foreach ( $rows as $row ) {
			$space_id = $this->space_for_object( (string) $row->object_type, (int) $row->object_id );
			if ( $space_id > 0 ) {
				$wpdb->update( $wpdb->prefix . 'bn_reports', array( 'space_id' => $space_id ), array( 'id' => (int) $row->id ), array( '%d' ), array( '%d' ) );
			}
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		self::forget_open_reports();

		return 200 === count( $rows ) ? (int) end( $rows )->id : 0;
	}

	/**
	 * Objects of one type with a report still open, newest first.
	 *
	 * @since 1.3.6
	 *
	 * @param string $object_type Reported object type.
	 * @param int    $not_by      Leave out reports this member filed (0 = count every report).
	 * @return int[] Object ids, at most 500.
	 */
	public function open_reported_ids( string $object_type, int $not_by = 0 ): array {
		global $wpdb;

		// shortcut: the newest 500 open reports of a type; a queue longer than that is worked from the top anyway.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT object_id FROM {$wpdb->prefix}bn_reports WHERE object_type = %s AND status IN ('pending','escalated') AND ( %d = 0 OR reporter_id <> %d ) ORDER BY object_id DESC LIMIT 500", sanitize_key( $object_type ), $not_by, $not_by ) ) );
	}

	/**
	 * Open reports per kind and moderator, for the request.
	 *
	 * @var array<string,array<int,int[]>>
	 */
	private static array $for_review = array();

	/**
	 * What a site moderator may open because it is reported, whatever its audience: only while a report
	 * someone else filed is open. A reported comment opens the post it is on.
	 *
	 * @since 1.3.6
	 *
	 * @param string $object_type post, media or message.
	 * @param int    $moderator   Viewer.
	 * @return int[] Object ids, empty for anyone who does not moderate the site.
	 */
	public function open_for_review( string $object_type, int $moderator ): array {
		if ( ! $this->sees_hidden_authors( $moderator ) ) {
			return array();
		}
		if ( ! isset( self::$for_review[ $object_type ][ $moderator ] ) ) {
			$ids      = $this->open_reported_ids( $object_type, $moderator );
			$comments = 'post' === $object_type ? $this->open_reported_ids( 'comment', $moderator ) : array();
			if ( $comments ) {
				global $wpdb;
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders -- one %d per id.
				$ids = array_merge( $ids, array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT object_id FROM {$wpdb->prefix}bn_comments WHERE object_type = 'post' AND id IN (" . implode( ',', array_fill( 0, count( $comments ), '%d' ) ) . ')', ...$comments ) ) ) );
			}
			self::$for_review[ $object_type ][ $moderator ] = $ids;
		}

		return self::$for_review[ $object_type ][ $moderator ];
	}

	/**
	 * Read the open reports again: one was filed or closed.
	 *
	 * @since 1.3.6
	 *
	 * @return void
	 */
	public static function forget_open_reports(): void {
		self::$for_review = array();
	}

	/**
	 * Resolve one batch of open reports whose post or comment is already removed.
	 *
	 * A one-off 1.3.1 upgrade step (owner decision, card 10556665592). Before 1.3.1
	 * an automated rule's takedown left the content's reports pending, so the queue
	 * kept offering Remove and a View link that 404s. Removed means a post with
	 * status 'deleted' or a comment with is_deleted = 1; a member deleting their own
	 * post deletes its reports, so what is left is almost all rule takedowns. The
	 * reports are resolved as the system with one log row per content item, and the
	 * reporters are not notified (they were not waiting on an old report).
	 *
	 * Keyset by report id, STALE_REPORT_BATCH at a time.
	 *
	 * @since 1.3.1
	 *
	 * @param int $after_id Last report id handled by the previous batch.
	 * @return int Last report id handled, or 0 when nothing is left.
	 */
	public function resolve_reports_on_removed_content( int $after_id ): int {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT r.id, r.object_type, r.object_id, r.space_id
				 FROM {$wpdb->prefix}bn_reports r
				 LEFT JOIN {$wpdb->prefix}bn_posts p ON r.object_type = 'post' AND p.id = r.object_id
				 LEFT JOIN {$wpdb->prefix}bn_comments c ON r.object_type = 'comment' AND c.id = r.object_id
				 WHERE r.id > %d
				   AND r.status IN ( 'pending', 'escalated' )
				   AND ( p.status = 'deleted' OR c.is_deleted = 1 )
				 ORDER BY r.id
				 LIMIT %d",
				$after_id,
				self::STALE_REPORT_BATCH
			),
			ARRAY_A
		);

		if ( empty( $rows ) ) {
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			return 0;
		}

		$ids          = array_map( 'intval', wp_list_pluck( $rows, 'id' ) );
		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );

		$now = current_time( 'mysql', true );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $placeholders is a "%d,..." list bound through ...$ids.
		$updated = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->prefix}bn_reports
				 SET status = 'resolved', resolved_by = 0, resolved_at = %s
				 WHERE id IN ( {$placeholders} ) AND status IN ( 'pending', 'escalated' )",
				$now,
				...$ids
			)
		);
		if ( false === $updated ) {
			// Stop the chain without advancing past rows that were not closed.
			error_log( 'BuddyNext: closing reports on removed content stopped after report ' . $after_id . ': ' . $wpdb->last_error ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			return 0;
		}

		// Log only the reports this call closed: a moderator may have acted on one
		// between the read and the write.
		$closed = array_map(
			'intval',
			$wpdb->get_col(
				$wpdb->prepare(
					"SELECT id FROM {$wpdb->prefix}bn_reports
					 WHERE id IN ( {$placeholders} ) AND status = 'resolved' AND resolved_by = 0 AND resolved_at = %s",
					...array_merge( $ids, array( $now ) )
				)
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		$logged = array();
		$log    = new ModerationLogService();
		foreach ( $rows as $row ) {
			$key = $row['object_type'] . ':' . $row['object_id'];
			if ( isset( $logged[ $key ] ) || ! in_array( (int) $row['id'], $closed, true ) ) {
				continue;
			}
			$logged[ $key ] = true;
			$log->log(
				0,
				'resolve_report',
				array(
					'object_type' => (string) $row['object_type'],
					'object_id'   => (int) $row['object_id'],
					'space_id'    => (int) $row['space_id'],
					'note'        => 'Closed on update: the content had already been removed.',
				)
			);
		}

		return (int) end( $ids );
	}

	/**
	 * Close the open reports on an object another plugin moderates, because that
	 * plugin already acted on its own copy.
	 *
	 * A MediaVerse or Jetonomy moderator is not always a BuddyNext moderator, and
	 * cron or an automated rule acts as nobody, so the moderator check is skipped
	 * here. That is safe only because the decision was taken elsewhere: the
	 * method refuses every type but the mirrored ones (MIRRORED_TYPES), so it can
	 * never close a report on BuddyNext's own content. No REST route reaches it.
	 * The usual mod-log row and reporter notice are written.
	 *
	 * @since 1.3.0
	 *
	 * @param string $object_type A mirrored object type.
	 * @param int    $object_id   Reported object id.
	 * @param string $status      resolved | dismissed.
	 * @param int    $actor_id    Who acted in the other plugin (0 = system).
	 * @return bool|WP_Error True when reports were closed, false when none were open.
	 */
	public function close_mirrored_reports( string $object_type, int $object_id, string $status, int $actor_id = 0 ): bool|WP_Error {
		$object_type = sanitize_key( $object_type );
		if ( ! in_array( $object_type, self::MIRRORED_TYPES, true ) || ! in_array( $status, array( 'resolved', 'dismissed' ), true ) ) {
			return new WP_Error( 'invalid_object_type', __( 'That is not something you can act on.', 'buddynext' ), array( 'status' => 422 ) );
		}

		$report_id = $this->open_report_id_for( $object_type, $object_id );
		if ( $report_id <= 0 ) {
			return false;
		}

		return $this->set_status( $report_id, $actor_id, $status, null, array(), true );
	}

	/**
	 * Escalate a report for senior review.
	 *
	 * @param int      $report_id   Report to escalate.
	 * @param int      $actor_id    Admin acting on the report (authority).
	 * @param int|null $resolved_by Actor to RECORD on the row; null = $actor_id.
	 *                              Pass 0 for an automated/system escalation (card
	 *                              10264294554).
	 * @param array    $audit       Audit-log overrides (see set_status()).
	 * @return true|WP_Error
	 */
	public function escalate( int $report_id, int $actor_id, ?int $resolved_by = null, array $audit = array() ): bool|WP_Error {
		return $this->set_status( $report_id, $actor_id, 'escalated', $resolved_by, $audit );
	}

	/**
	 * Resolve a report (content actioned, reporter notified).
	 *
	 * @param int      $report_id   Report to resolve.
	 * @param int      $actor_id    Admin acting on the report.
	 * @param int|null $resolved_by Actor to RECORD on the row; null = $actor_id.
	 * @param array    $audit       Audit-log overrides (see set_status()).
	 * @return true|WP_Error
	 */
	public function resolve( int $report_id, int $actor_id, ?int $resolved_by = null, array $audit = array() ): bool|WP_Error {
		return $this->set_status( $report_id, $actor_id, 'resolved', $resolved_by, $audit );
	}

	/**
	 * Resolve a report AND take the reported content down.
	 *
	 * Looks up the report's target, runs the takedown pipeline (posts/comments
	 * are soft-removed from public view, DMs are tombstoned through the
	 * WPMediaVerse messaging engine), and only marks the report resolved once a
	 * handler confirms it actually acted. Unlike PostService::delete this does
	 * not require content ownership and does not hard-delete — the row is
	 * retained so the action is auditable and reversible.
	 *
	 * When no handler claims the object type (or the takedown fails), the report
	 * is left open and a WP_Error is returned: reporting "resolved" for content
	 * that is still live is worse than reporting the failure.
	 *
	 * @param int      $report_id   Report whose content to remove.
	 * @param int      $actor_id    Admin or space moderator acting on the report (authority).
	 * @param int|null $resolved_by Actor to RECORD on the report row; null = $actor_id.
	 *                              Pass 0 for an automated/system takedown so the queue
	 *                              shows System, not an admin (card 10264294554). The
	 *                              takedown itself still runs under $actor_id's authority.
	 * @param array    $audit       Audit-log overrides (see set_status()). Defaults the
	 *                              action slug to 'remove_content' rather than the
	 *                              status-derived 'resolve_report'.
	 * @return true|WP_Error
	 */
	public function remove_content( int $report_id, int $actor_id, ?int $resolved_by = null, array $audit = array() ): bool|WP_Error {
		if ( ! $this->can_action_report( $actor_id, $report_id ) ) {
			return new WP_Error( 'forbidden', __( 'You do not have permission to remove content.', 'buddynext' ), array( 'status' => 403 ) );
		}

		// The action this logs as is 'remove_content', not the 'resolved' status's
		// default slug — unless a specialised caller (Pro AI) named its own.
		if ( ! isset( $audit['action'] ) ) {
			$audit['action'] = 'remove_content';
		}

		$report = $this->get_report( $report_id );

		if ( null === $report ) {
			return new WP_Error( 'not_found', __( 'Report not found.', 'buddynext' ), array( 'status' => 404 ) );
		}

		$object_type = sanitize_key( (string) ( $report['object_type'] ?? '' ) );
		$object_id   = (int) ( $report['object_id'] ?? 0 );

		if ( '' === $object_type || $object_id <= 0 ) {
			return new WP_Error( 'not_found', __( 'The reported content no longer exists.', 'buddynext' ), array( 'status' => 404 ) );
		}

		// Asked before the takedown: a report somebody else closed meanwhile removes nothing.
		if ( ! $this->open_report_id_for( $object_type, $object_id ) ) {
			return new WP_Error( 'already_resolved', __( 'This report was already actioned by another moderator.', 'buddynext' ), array( 'status' => 409 ) );
		}

		if ( ! $this->remove_object( $object_type, $object_id, $actor_id ) ) {
			return new WP_Error(
				'bn_removal_unsupported',
				__( 'This content could not be removed automatically. Resolve the report manually after taking it down.', 'buddynext' ),
				array( 'status' => 422 )
			);
		}

		return $this->set_status( $report_id, $actor_id, 'resolved', $resolved_by, $audit );
	}

	/**
	 * Take one piece of reported content down and announce the removal.
	 *
	 * The takedown itself runs through the buddynext_content_removal_handled
	 * filter — ModerationListener answers it for post / comment / message and
	 * returns true only when the content was really taken down — so callers can
	 * tell an actual removal apart from an unhandled object type. The public
	 * buddynext_content_removed action then fires for side-effect listeners
	 * (notifications, analytics, audit).
	 *
	 * @param string $object_type Content type being removed ('post', 'comment', 'message', …).
	 * @param int    $object_id   Content ID.
	 * @param int    $actor_id    Moderator who removed it (0 = automated).
	 * @return bool True when a handler confirmed the content was taken down.
	 */
	private function remove_object( string $object_type, int $object_id, int $actor_id ): bool {
		if ( '' === $object_type || $object_id <= 0 ) {
			return false;
		}

		/**
		 * Filters whether the reported content was actually taken down.
		 *
		 * Core answers this for 'post', 'comment' and 'message'
		 * (ModerationListener::on_content_removed). Return true from an
		 * extension to claim an object type of your own — a false return means
		 * nothing removed the content and the report is kept open with an error
		 * instead of being falsely marked resolved.
		 *
		 * @since 1.0.0
		 *
		 * @param bool   $handled     Whether a handler has taken the content down. Default false.
		 * @param string $object_type Content type being removed.
		 * @param int    $object_id   Content ID.
		 * @param int    $actor_id    Moderator who removed it (0 = automated).
		 */
		$handled = (bool) apply_filters( 'buddynext_content_removal_handled', false, $object_type, $object_id, $actor_id );

		// Only announce a takedown that actually happened. This used to fire
		// unconditionally, so an object type no handler claimed still broadcast
		// "content removed" while the content stayed up — which would have had
		// the new takedown notice telling an author their post was removed when
		// it was not. The hook's own contract says it fires when content is
		// removed from public view; now it does.
		if ( ! $handled ) {
			return false;
		}

		/**
		 * Fires when a moderator removes reported content from public view.
		 *
		 * Side-effect hook only — the takedown itself happens on the
		 * buddynext_content_removal_handled filter above, and this fires only
		 * once that filter has confirmed the content was really taken down.
		 *
		 * @param string $object_type Content type ('post', 'comment', 'message', …).
		 * @param int    $object_id   Content ID.
		 * @param int    $actor_id    Moderator who removed it (0 = automated).
		 */
		do_action( 'buddynext_content_removed', $object_type, $object_id, $actor_id );

		return true;
	}

	/**
	 * Return all reports for a given object.
	 *
	 * @internal Performs NO capability check — reporter identities are sensitive.
	 *           Callers MUST gate access first; the only REST caller is behind
	 *           ModerationController::require_admin.
	 *
	 * @param string $object_type Object type.
	 * @param int    $object_id   Object ID.
	 * @param int    $per_page    Reports per page (1-100). Default 50.
	 * @param int    $page        1-indexed page. Default 1.
	 * @return array[]
	 */
	public function get_reports_for_object( string $object_type, int $object_id, int $per_page = 50, int $page = 1 ): array {
		global $wpdb;

		// A viral post can gather thousands of reports. This once returned SELECT * with no
		// LIMIT -- every report ever filed on the object, hydrated -- and the REST route
		// declared per_page/page but never passed them here. Now they reach the query, so
		// the report-storm case is paged instead of loaded whole.
		$per_page = max( 1, min( 100, $per_page ) );
		$page     = max( 1, $page );
		$offset   = ( $page - 1 ) * $per_page;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				// id DESC is the tie-breaker, not decoration: a viral post gathers many
				// reports in the SAME second, and created_at alone is not a total order, so
				// OFFSET paging over tied timestamps reorders rows between page queries and
				// the same report shows on two pages (and another on none). id is the PK —
				// unique — so (created_at, id) is a stable total order and pages stay disjoint.
				// The object_reported KEY (object_type, object_id, created_at [+ PK id]) serves
				// both the WHERE and this ORDER BY, so it is a range scan, not a filesort.
				"SELECT * FROM {$wpdb->prefix}bn_reports
				 WHERE object_type = %s AND object_id = %d
				 ORDER BY created_at DESC, id DESC
				 LIMIT %d OFFSET %d",
				sanitize_key( $object_type ),
				$object_id,
				$per_page,
				$offset
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		return array_map( array( $this, 'hydrate_report' ), (array) $rows );
	}

	/**
	 * Read a post's content-warning state.
	 *
	 * @param int $post_id Post id.
	 * @return array{has_warning:bool,warning_type:string}|null Null when the post does not exist.
	 */
	public function get_post_content_warning( int $post_id ): ?array {
		global $wpdb;

		if ( $post_id <= 0 ) {
			return null;
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT content_warning, content_warning_type
				 FROM {$wpdb->prefix}bn_posts
				 WHERE id = %d
				 LIMIT 1",
				$post_id
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		if ( null === $row ) {
			return null;
		}

		return array(
			'has_warning'  => (bool) $row['content_warning'],
			'warning_type' => (string) ( $row['content_warning_type'] ?? '' ),
		);
	}

	/**
	 * Set or clear a post's content warning.
	 *
	 * Requires manage_options capability on the acting user. Returns false immediately
	 * when the actor lacks the capability so no DB write is attempted. The REST caller
	 * (ModerationController::set_content_warning) is already behind require_admin, but
	 * this in-method guard ensures programmatic callers are also gated correctly.
	 *
	 * @param int    $post_id      Post id.
	 * @param bool   $has_warning  Whether the post carries a warning.
	 * @param string $warning_type Warning type slug (caller validates against the allowed set).
	 * @param int    $actor_id     ID of the user performing the action. Defaults to the current user.
	 * @return bool|null True on success, false on DB error or insufficient permissions,
	 *                   null when the post does not exist.
	 */
	public function set_post_content_warning( int $post_id, bool $has_warning, string $warning_type, int $actor_id = 0 ): ?bool {
		// One list of warning types for every way in (REST, wp-admin, here).
		if ( $has_warning && ! in_array( $warning_type, self::CONTENT_WARNING_TYPES, true ) ) {
			return false;
		}

		$actor_id = $actor_id > 0 ? $actor_id : get_current_user_id();

		// A site-wide community moderator, not only a WP admin (card 10264294189).
		if ( ! $this->is_site_moderator( $actor_id ) ) {
			return false;
		}

		global $wpdb;

		if ( $post_id <= 0 ) {
			return null;
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$exists = $wpdb->get_var(
			$wpdb->prepare( "SELECT id FROM {$wpdb->prefix}bn_posts WHERE id = %d LIMIT 1", $post_id )
		);

		if ( null === $exists ) {
			return null;
		}

		$updated = $wpdb->update(
			$wpdb->prefix . 'bn_posts',
			array(
				'content_warning'      => $has_warning ? 1 : 0,
				'content_warning_type' => sanitize_key( $warning_type ),
				'updated_at'           => current_time( 'mysql', true ),
			),
			array( 'id' => $post_id ),
			array( '%d', '%s', '%s' ),
			array( '%d' )
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		if ( false !== $updated ) {
			wp_cache_delete( "post_{$post_id}", 'buddynext_posts' );
		}

		return false !== $updated;
	}

	/**
	 * Refuse a warning or strike without a reason.
	 *
	 * The member is told why they were sanctioned; the dialog required a reason but
	 * the server did not, so the app, integrations and the API could send a blank one.
	 * Every warn and strike writer routes through here.
	 *
	 * @param string $reason  Reason as supplied.
	 * @param string $message Error shown when it is empty.
	 * @return string|WP_Error Trimmed reason, or a 400 error.
	 */
	private static function require_sanction_reason( string $reason, string $message ): string|WP_Error {
		$reason = trim( sanitize_textarea_field( $reason ) );
		if ( '' === $reason ) {
			return new WP_Error( 'bn_reason_required', $message, array( 'status' => 400 ) );
		}
		return $reason;
	}

	/**
	 * Refusal for a sanction against the account that owns the site, or null.
	 *
	 * The site owner is the user behind Settings > General > Administration Email Address. Suspending them (by
	 * hand, by strikes reaching a threshold, or by an automated rule) would lock the owner out of their own
	 * community. Every sanction path asks this one rule; administrators can still sanction other administrators.
	 *
	 * @since 1.3.0
	 *
	 * @param int    $user_id Target member.
	 * @param string $message Message for the refusal.
	 * @return WP_Error|null
	 */
	public static function site_owner_refusal( int $user_id, string $message ): ?WP_Error {
		$owner = get_user_by( 'email', (string) get_option( 'admin_email' ) );
		if ( ! $owner || (int) $owner->ID !== $user_id ) {
			return null;
		}

		return new WP_Error(
			'forbidden',
			$message,
			array(
				'status' => 403,
				'reason' => 'site_owner',
			)
		);
	}

	/**
	 * Issue a formal strike against a user.
	 *
	 * @param int    $user_id   User receiving the strike.
	 * @param int    $actor_id  Admin issuing the strike.
	 * @param string $reason    Reason for the strike.
	 * @return int|WP_Error Inserted strike ID or WP_Error.
	 */
	public function issue_strike( int $user_id, int $actor_id, string $reason = '' ): int|WP_Error {
		if ( ! $this->is_site_moderator( $actor_id, 'buddynext-moderation/issue-strike' ) ) {
			return new WP_Error( 'forbidden', __( 'You do not have permission to issue strikes.', 'buddynext' ), array( 'status' => 403 ) );
		}

		// Nobody strikes themselves: enough of them would suspend the account issuing them.
		if ( $actor_id === $user_id ) {
			return new WP_Error(
				'forbidden',
				__( 'You cannot give yourself a strike.', 'buddynext' ),
				array(
					'status' => 403,
					'reason' => 'self',
				)
			);
		}

		$owner_refusal = self::site_owner_refusal( $user_id, __( 'The site owner\'s account cannot be given a strike.', 'buddynext' ) );
		if ( null !== $owner_refusal ) {
			return $owner_refusal;
		}

		$outranked = ( new \BuddyNext\Core\RoleService() )->outranked_error( $user_id, $actor_id );
		if ( null !== $outranked ) {
			return $outranked;
		}

		$reason = self::require_sanction_reason( $reason, __( 'Add a reason for the strike. The member sees it on their account page.', 'buddynext' ) );
		if ( is_wp_error( $reason ) ) {
			return $reason;
		}

		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->insert(
			$wpdb->prefix . 'bn_user_strikes',
			array(
				'user_id'    => $user_id,
				'issued_by'  => $actor_id,
				'reason'     => sanitize_textarea_field( $reason ),
				'created_at' => current_time( 'mysql', true ),
			),
			array( '%d', '%d', '%s', '%s' )
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		$strike_id = (int) $wpdb->insert_id;

		/**
		 * Fires when a strike is issued.
		 *
		 * @param int $strike_id Strike ID.
		 * @param int $user_id   Struck user.
		 * @param int $actor_id  Admin who issued it.
		 */
		do_action( 'buddynext_strike_issued', $strike_id, $user_id, $actor_id );

		// Audit at the mutator, not the caller — so REST and the wp-admin queue (and
		// any future caller) all record one row without repeating it (card 10264294456).
		( new ModerationLogService() )->log(
			$actor_id,
			'issue_strike',
			array(
				'target_user_id' => $user_id,
				'note'           => $reason,
			)
		);

		return $strike_id;
	}

	/**
	 * Issue a formal warning to a user.
	 *
	 * Writes a 'warn' entry to the moderation log and fires
	 * buddynext_user_warned so listeners can dispatch
	 * the in-app notification and warning email.
	 *
	 * Site admins may warn anyone. A space owner/moderator may warn a member in
	 * the context of a space they moderate — the caller passes that space in
	 * $space_id (the space Moderation tab and the site queue's space-scoped rows
	 * both know which space the report came from). A warning is a log entry plus
	 * a notification, not a platform sanction, so it stays inside the space
	 * moderator's stated scope ("Warn or remove members from this space").
	 *
	 * @param int    $user_id  User being warned.
	 * @param int    $actor_id Admin or moderator issuing the warning.
	 * @param string $reason   Human-readable warning reason.
	 * @param int    $space_id Space the warning is issued from (0 = site-level, admin only).
	 * @return true|WP_Error
	 */
	public function warn( int $user_id, int $actor_id, string $reason = '', int $space_id = 0 ): bool|WP_Error {
		// A SITE moderator (manage_options, or a bn_community_role >= moderator) may
		// warn site-wide, exactly like the other six sanction mutators — warn() was
		// the one that still gated on space moderation alone, so a site moderator who
		// moderates no particular space got a 403 from the Warn button the queue
		// renders for them (card 10264294189). A SPACE-only moderator is still allowed
		// for the space they moderate.
		$actor_is_site_mod = $this->is_site_moderator( $actor_id );
		if ( ! $actor_is_site_mod && ! ( $space_id > 0 && $this->actor_moderates_space( $actor_id, $space_id ) ) ) {
			return new WP_Error( 'forbidden', __( 'You do not have permission to issue warnings.', 'buddynext' ), array( 'status' => 403 ) );
		}

		$outranked = ( new \BuddyNext\Core\RoleService() )->outranked_error( $user_id, $actor_id );
		if ( null !== $outranked ) {
			return $outranked;
		}

		// A space-only moderator's authority is scoped to their space: they may warn a
		// member OF that space, not any user id they name. Without this target
		// check a Space-A moderator could warn anyone on the site - admins included -
		// simply by passing space_id=A. A site moderator (admin or community role)
		// stays unscoped, so a site-level warn (space_id=0) is not gated on the
		// meaningless "member of space 0" check.
		if ( ! $actor_is_site_mod && ! ( new \BuddyNext\Spaces\SpaceMemberService() )->is_member( $space_id, $user_id ) ) {
			return new WP_Error(
				'forbidden',
				__( 'You can only warn members of a space you moderate.', 'buddynext' ),
				array( 'status' => 403 )
			);
		}

		$reason = self::require_sanction_reason( $reason, __( 'Add a message for the warning. The member sees it in their notice.', 'buddynext' ) );
		if ( is_wp_error( $reason ) ) {
			return $reason;
		}

		// Route through the single audited writer (which records space_id + a UTC
		// created_at) instead of a bespoke insert that dropped both — the missing
		// space_id is why warnings never appeared on the space Moderation tab.
		( new ModerationLogService() )->log(
			$actor_id,
			'warn',
			array(
				'object_type'    => 'user',
				'object_id'      => $user_id,
				'target_user_id' => $user_id,
				'note'           => $reason,
				'space_id'       => $space_id,
			)
		);

		/**
		 * Fires after a formal warning is issued to a user.
		 *
		 * Canonical signature ( user_id, by_user_id, reason ) — matches
		 * buddynext_user_suspended and the Pro analytics listener.
		 *
		 * @param int    $user_id  Warned user.
		 * @param int    $actor_id Admin or moderator who issued the warning.
		 * @param string $reason   Warning reason shown to the user.
		 */
		do_action( 'buddynext_user_warned', $user_id, $actor_id, $reason );

		return true;
	}

	/**
	 * Reverse (nullify) a previously issued strike.
	 *
	 * @param int $strike_id Strike to reverse.
	 * @param int $actor_id  Admin reversing it.
	 * @return true|WP_Error
	 */
	public function reverse_strike( int $strike_id, int $actor_id ): bool|WP_Error {
		if ( ! $this->is_site_moderator( $actor_id, 'buddynext-moderation/issue-strike' ) ) {
			return new WP_Error( 'forbidden', __( 'You do not have permission to reverse strikes.', 'buddynext' ), array( 'status' => 403 ) );
		}

		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		// A missing or already-reversed strike must not report success. Confirm an
		// active row exists first, otherwise the caller got 200 {"reversed":true}
		// while nothing changed. Read the struck user in the same query so the audit
		// row (written at the end) can name the target (card 10264294456).
		$strike_user = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT user_id FROM {$wpdb->prefix}bn_user_strikes WHERE id = %d AND is_reversed = 0",
				$strike_id
			)
		);
		if ( null === $strike_user ) {
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			return new WP_Error(
				'strike_not_found',
				__( 'That strike does not exist or has already been reversed.', 'buddynext' ),
				array( 'status' => 404 )
			);
		}

		$updated = $wpdb->update(
			$wpdb->prefix . 'bn_user_strikes',
			array(
				'is_reversed' => 1,
				'reversed_by' => $actor_id,
				'reversed_at' => current_time( 'mysql', true ),
			),
			array( 'id' => $strike_id ),
			array( '%d', '%d', '%s' ),
			array( '%d' )
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		if ( false === $updated ) {
			return new WP_Error(
				'strike_reverse_failed',
				__( 'Could not reverse the strike. Try again.', 'buddynext' ),
				array( 'status' => 500 )
			);
		}

		( new ModerationLogService() )->log(
			$actor_id,
			'reverse_strike',
			array( 'target_user_id' => (int) $strike_user )
		);

		return true;
	}

	/**
	 * Return all active (non-reversed) strike rows for a user.
	 *
	 * @param int $user_id User to query.
	 * @return array[] Each item: id, user_id, issued_by, reason, created_at.
	 */
	public function get_strikes( int $user_id ): array {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, user_id, issued_by, reason, created_at
				 FROM {$wpdb->prefix}bn_user_strikes
				 WHERE user_id = %d AND is_reversed = 0
				 ORDER BY created_at DESC, id DESC",
				$user_id
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		return array_map(
			static function ( array $r ): array {
				return array(
					'id'         => (int) $r['id'],
					'user_id'    => (int) $r['user_id'],
					'issued_by'  => (int) $r['issued_by'],
					'reason'     => $r['reason'],
					'created_at' => $r['created_at'],
				);
			},
			(array) $rows
		);
	}

	/**
	 * Return the number of active (non-reversed) strikes for a user.
	 *
	 * @param int $user_id User to check.
	 * @return int
	 */
	/**
	 * A member's own account standing, in the shape they are allowed to see.
	 *
	 * A member could read their submitted appeals but not the suspension the
	 * appeal is ABOUT — that route is admin-only — so an Account Standing screen
	 * could show a history of appeals while being unable to offer "Appeal this
	 * suspension", because submit_appeal() needs a suspension id the member had
	 * no way to obtain.
	 *
	 * What is deliberately NOT here:
	 *
	 *  - The moderator's identity (`issued_by` / `suspended_by`). Who acted on a
	 *    report is sensitive for the same reason the report queue is admin-only;
	 *    the member needs to know WHAT happened, not who did it.
	 *  - Shadow-ban state. A shadow ban only works while the member does not
	 *    know about it — surfacing it here would defeat the feature entirely.
	 *    Do not add it, however convenient it looks for an "account health" UI.
	 *
	 * @param int $user_id Member reading their own standing.
	 * @return array<string, mixed>
	 */
	public function get_standing( int $user_id ): array {
		if ( $user_id <= 0 ) {
			return array(
				'strikes'    => 0,
				'history'    => array(),
				'suspension' => null,
			);
		}

		global $wpdb;

		$suspension = $this->get_suspension( $user_id );
		$shaped     = null;

		if ( null !== $suspension ) {
			$suspension_id = (int) ( $suspension['id'] ?? 0 );

			// Has this member already appealed THIS suspension, and is it still
			// awaiting review? Drives whether the app offers the appeal button or
			// says "Appeal submitted".
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$pending = (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(*) FROM {$wpdb->prefix}bn_appeals
					 WHERE user_id = %d AND suspension_id = %d AND status = 'pending'",
					$user_id,
					$suspension_id
				)
			);

			$shaped = array(
				// The id is the point of this endpoint: POST /me/appeals needs it.
				'id'             => $suspension_id,
				'reason'         => (string) ( $suspension['reason'] ?? '' ),
				'created_at'     => (string) ( $suspension['created_at'] ?? '' ),
				// null = permanent, not "unknown".
				// isset() already excludes null, so a permanent suspension (NULL
				// expires_at) correctly reports null rather than an empty string.
				'expires_at'     => isset( $suspension['expires_at'] )
					? (string) $suspension['expires_at']
					: null,
				'hide_posts'     => (bool) ( $suspension['hide_posts'] ?? false ),
				'appeal_pending' => $pending > 0,
				'can_appeal'     => 0 === $pending,
			);
		}

		// Own strikes, minus the moderator identity.
		$history = array_map(
			static function ( array $row ): array {
				return array(
					'id'         => (int) $row['id'],
					'reason'     => (string) $row['reason'],
					'created_at' => (string) $row['created_at'],
				);
			},
			$this->get_strikes( $user_id )
		);

		return array(
			'strikes'    => $this->get_active_strike_count( $user_id ),
			'history'    => $history,
			'suspension' => $shaped,
		);
	}

	/**
	 * Return the number of active (non-reversed) strikes for a user.
	 *
	 * @param int $user_id User to check.
	 * @return int
	 */
	public function get_active_strike_count( int $user_id ): int {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->prefix}bn_user_strikes
				 WHERE user_id = %d AND is_reversed = 0",
				$user_id
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	}

	/**
	 * Fetch a single report row by id, or null when it does not exist.
	 *
	 * @param int $report_id Report id.
	 * @return array<string,mixed>|null
	 */
	public function get_report( int $report_id ): ?array {
		if ( $report_id <= 0 ) {
			return null;
		}
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT id, reporter_id, object_type, object_id, reason, status, space_id, created_at FROM {$wpdb->prefix}bn_reports WHERE id = %d LIMIT 1",
				$report_id
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Return a paginated list of pending reports.
	 *
	 * Supported args:
	 *   per_page    int     Reports per page. Default 20. Max 100.
	 *   page        int     1-based page number. Default 1.
	 *   object_type string  Filter by object type ('post','comment','user','space','message').
	 *   reason      string  Filter by reason (one of REASONS).
	 *   space_ids   int[]   When non-empty, restrict results to reports where space_id is in
	 *                       this list. Used by space-scoped moderators who must only see reports
	 *                       originating from spaces they manage. An empty array means no filter
	 *                       (site admins see everything).
	 *   enrich      bool    When true, each queue item gains offender enrichment:
	 *                       'offender_id' (the reported user for 'user' reports, the
	 *                       sender for 'message' reports, 0 otherwise), 'strikes_count'
	 *                       (active strikes against that offender), 'offender_name',
	 *                       'offender_joined' (registration date), and
	 *                       'offender_suspended' (whether that offender is already
	 *                       serving an active suspension, so the queue can show the
	 *                       state instead of offering the action again). Items with no
	 *                       resolvable offender get offender_id 0, a 0 strike count,
	 *                       null name/joined and offender_suspended false. Default
	 *                       false (unenriched).
	 *
	 * @internal Performs NO capability check. Callers MUST gate first; the REST
	 *           caller is behind ModerationController::require_queue_access, which
	 *           also supplies space_ids for space-scoped moderators.
	 *
	 * @param array<string, mixed> $args Query arguments.
	 * @return array{items: array[], total: int}
	 */
	public function get_queue( array $args = array() ): array {
		global $wpdb;

		$per_page    = max( 1, min( 100, absint( $args['per_page'] ?? 20 ) ) );
		$page        = max( 1, absint( $args['page'] ?? 1 ) );
		$offset      = ( $page - 1 ) * $per_page;
		$object_type = isset( $args['object_type'] ) ? sanitize_key( (string) $args['object_type'] ) : '';
		$reason      = ( isset( $args['reason'] ) && in_array( $args['reason'], self::reasons(), true ) )
			? sanitize_key( (string) $args['reason'] )
			: '';

		// Sort: newest report first (default), or most-reported first so the admin
		// can triage the loudest content at scale. report_count is the aggregate
		// COUNT(*) alias below; both branches are code-controlled literals.
		$order_by = ( isset( $args['sort'] ) && 'reported' === $args['sort'] )
			? 'ORDER BY report_count DESC, MAX(created_at) DESC'
			: 'ORDER BY MAX(created_at) DESC';

		// Normalise space_ids: array of positive ints, empty = no restriction.
		$space_ids = array();
		if ( ! empty( $args['space_ids'] ) && is_array( $args['space_ids'] ) ) {
			foreach ( $args['space_ids'] as $sid ) {
				$sid = absint( $sid );
				if ( $sid > 0 ) {
					$space_ids[] = $sid;
				}
			}
		}

		$where        = array( "status IN ('pending','escalated')" );
		$list_params  = array();
		$count_params = array();

		if ( '' !== $object_type ) {
			$where[]        = 'object_type = %s';
			$list_params[]  = $object_type;
			$count_params[] = $object_type;
		}

		if ( '' !== $reason ) {
			$where[]        = 'reason = %s';
			$list_params[]  = $reason;
			$count_params[] = $reason;
		}

		if ( ! empty( $space_ids ) ) {
			// Build a safe IN() clause from already-validated positive integers.
			$placeholders = implode( ',', array_fill( 0, count( $space_ids ), '%d' ) );
			$where[]      = "space_id IN ({$placeholders})"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			foreach ( $space_ids as $sid ) {
				$list_params[]  = $sid;
				$count_params[] = $sid;
			}
		}

		$where_sql   = 'WHERE ' . implode( ' AND ', $where );
		$list_params = array_merge( $list_params, array( $per_page, $offset ) );

		// $where_sql contains only hardcoded literals and validated enum values — no raw user data.
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		// Consolidate every report for the same content into one queue row:
		// GROUP BY object_type,object_id and aggregate the count / distinct
		// reporters / reasons so admins act once per piece of content instead of
		// once per report. One user can only report a given object once, so
		// report_count equals reporter_count, but both are exposed for clarity.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT MAX(id) AS id,
				        MAX(reporter_id) AS reporter_id,
				        object_type, object_id,
				        MAX(space_id) AS space_id,
				        MAX(reason) AS reason,
				        MAX(notes) AS notes,
				        IF( SUM( status = 'escalated' ) > 0, 'escalated', 'pending' ) AS status,
				        COUNT(*) AS report_count,
				        COUNT(DISTINCT reporter_id) AS reporter_count,
				        GROUP_CONCAT(DISTINCT reason ORDER BY reason SEPARATOR ', ') AS reasons,
				        MAX(resolved_by) AS resolved_by,
				        MAX(resolved_at) AS resolved_at,
				        MAX(created_at) AS created_at
				 FROM {$wpdb->prefix}bn_reports {$where_sql}
				 GROUP BY object_type, object_id
				 {$order_by}
				 LIMIT %d OFFSET %d",
				...$list_params
			),
			ARRAY_A
		);

		// Count distinct content groups, not raw report rows, so pagination
		// matches the consolidated list.
		$count_sql = "SELECT COUNT(*) FROM ( SELECT 1 FROM {$wpdb->prefix}bn_reports {$where_sql} GROUP BY object_type, object_id ) AS bn_grouped_reports";
		if ( empty( $count_params ) ) {
			$total = (int) $wpdb->get_var( $count_sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		} else {
			$total = (int) $wpdb->get_var( $wpdb->prepare( $count_sql, ...$count_params ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		}
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

		$items = array_map( array( $this, 'hydrate_report' ), (array) $rows );

		if ( ! empty( $args['enrich'] ) ) {
			$items = $this->enrich_queue_offenders( $items );
		}

		return array(
			'items' => $items,
			'total' => $total,
		);
	}

	/**
	 * Attach offender enrichment to a list of hydrated queue items.
	 *
	 * Resolves the offender behind each report and, for that offender, their
	 * active strike count, display name and registration date — all in bulk (one
	 * batched query per concern for the whole page, never one per row):
	 *   - 'user'            → the reported user (object_id).
	 *   - 'post'/'comment'  → the content's author.
	 *   - 'message'         → the DM's sender, from the messaging store.
	 * Anything else (e.g. a reported space) has no single offender and gets
	 * offender_id 0, a 0 strike count and null name/joined, so every item still
	 * carries a stable shape.
	 *
	 * offender_id is what every user-level action (warn / strike / suspend /
	 * remove-from-space) binds to. Resolving it here — rather than in each
	 * template — is what stops those actions from acting on the wrong user (or on
	 * user id 0, where they silently no-op) and gives the REST queue the same
	 * offender the server-rendered queue shows.
	 *
	 * @param array<int,array<string,mixed>> $items Hydrated queue items.
	 * @return array<int,array<string,mixed>>
	 */
	private function enrich_queue_offenders( array $items ): array {
		// Group the object ids by type so each type costs one batched lookup.
		$by_type = array(
			'post'    => array(),
			'comment' => array(),
			'message' => array(),
		);
		foreach ( $items as $item ) {
			$type   = (string) ( $item['object_type'] ?? '' );
			$obj_id = (int) ( $item['object_id'] ?? 0 );
			if ( $obj_id > 0 && isset( $by_type[ $type ] ) ) {
				$by_type[ $type ][] = $obj_id;
			}
		}

		$authors = array(
			'post'    => $this->get_authors_for( 'bn_posts', $by_type['post'] ),
			'comment' => $this->get_authors_for( 'bn_comments', $by_type['comment'] ),
			'message' => $this->get_message_sender_ids( $by_type['message'] ),
		);

		// The offender behind each row, keyed by item index.
		$offender_ids = array();
		foreach ( $items as $idx => $item ) {
			$type   = (string) ( $item['object_type'] ?? '' );
			$obj_id = (int) ( $item['object_id'] ?? 0 );

			if ( 'user' === $type ) {
				$offender_ids[ $idx ] = $obj_id;
			} elseif ( isset( $authors[ $type ][ $obj_id ] ) ) {
				$offender_ids[ $idx ] = (int) $authors[ $type ][ $obj_id ];
			} elseif ( $obj_id > 0 && ! isset( $by_type[ $type ] ) ) {
				// A type an extension owns (MediaVerse media): ask the same seam the
				// takedown notice uses (ModerationListener). Documented there. One
				// call per such row on a page-sized queue; no batch seam needed yet.
				$offender_ids[ $idx ] = (int) apply_filters( 'buddynext_removed_content_author', 0, $type, $obj_id );
			} else {
				$offender_ids[ $idx ] = 0;
			}
		}

		$user_ids = array();
		foreach ( $offender_ids as $uid ) {
			if ( $uid > 0 ) {
				$user_ids[ $uid ] = true;
			}
		}
		$user_ids = array_keys( $user_ids );

		$strike_counts = array();
		$user_meta     = array();
		$suspended     = array();
		if ( ! empty( $user_ids ) ) {
			global $wpdb;
			// $placeholders is a "%d,..." string from array_fill( count( $user_ids ) ),
			// bound through ...$user_ids; the literal placeholders live inside it, so the
			// analyser reports UnfinishedPrepare even though the binding is correct.
			$placeholders = implode( ',', array_fill( 0, count( $user_ids ), '%d' ) );

			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$strike_rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT user_id, COUNT(*) AS cnt FROM {$wpdb->prefix}bn_user_strikes
					 WHERE is_reversed = 0 AND user_id IN ({$placeholders})
					 GROUP BY user_id",
					...$user_ids
				),
				ARRAY_A
			);
			$meta_rows   = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT ID, display_name, user_registered FROM {$wpdb->users}
					 WHERE ID IN ({$placeholders})",
					...$user_ids
				),
				ARRAY_A
			);
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

			// Who is ALREADY suspended, and by whom, in the same batch pass: the
			// row shows Unsuspend instead of Suspend, and only to a moderator the
			// suspender does not outrank (can_lift_suspension()).
			$suspended = $this->active_suspenders( $user_ids );

			foreach ( (array) $strike_rows as $sr ) {
				$strike_counts[ (int) $sr['user_id'] ] = (int) $sr['cnt'];
			}
			foreach ( (array) $meta_rows as $mr ) {
				$user_meta[ (int) $mr['ID'] ] = array(
					'name'   => (string) $mr['display_name'],
					'joined' => (string) $mr['user_registered'],
				);
			}
		}

		foreach ( $items as $idx => &$item ) {
			$uid                        = (int) ( $offender_ids[ $idx ] ?? 0 );
			$item['offender_id']        = $uid;
			$item['strikes_count']      = $uid > 0 ? ( $strike_counts[ $uid ] ?? 0 ) : 0;
			$item['offender_name']      = $uid > 0 && isset( $user_meta[ $uid ] ) ? $user_meta[ $uid ]['name'] : null;
			$item['offender_joined']    = $uid > 0 && isset( $user_meta[ $uid ] ) ? $user_meta[ $uid ]['joined'] : null;
			$item['offender_suspended'] = $uid > 0 && isset( $suspended[ $uid ] );
			// Who issued that suspension (0 = system, or not suspended).
			$item['offender_suspended_by'] = $uid > 0 ? (int) ( $suspended[ $uid ] ?? 0 ) : 0;
		}
		unset( $item );

		return $items;
	}

	/**
	 * Whether a user may view the moderation queue (report queue + pending approvals).
	 *
	 * The predicate behind the REST queue route (ModerationController::
	 * require_queue_access), so a space-only moderator's app / API reads are
	 * scoped rather than refused (card 10264294189). Two ways in:
	 * site-wide authority to review the queue, OR ownership/moderation of at least
	 * one space (the get_queue() handler then scopes the results to those spaces).
	 * A plain member holds neither and is refused on both surfaces.
	 *
	 * @param int $user_id User to check (0 = never).
	 * @return bool
	 */
	public function can_view_queue( int $user_id ): bool {
		if ( $user_id <= 0 ) {
			return false;
		}

		if ( $this->is_site_moderator( $user_id, 'buddynext-moderation/review-queue' ) ) {
			return true;
		}

		return ! empty( $this->get_moderated_space_ids( $user_id ) );
	}

	/**
	 * Return the space IDs in which a user holds an owner or moderator role.
	 *
	 * Used by ModerationController to scope the report queue for non-admin moderators.
	 *
	 * @param int $user_id WordPress user ID.
	 * @return int[] Array of space IDs (may be empty).
	 */
	public function get_moderated_space_ids( int $user_id ): array {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT space_id FROM {$wpdb->prefix}bn_space_members
				 WHERE user_id = %d AND role IN ('owner','moderator') AND status = 'active'",
				$user_id
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		return array_map( 'absint', (array) $rows );
	}

	/**
	 * Whether an actor may act on a specific report.
	 *
	 * Site admins (manage_options) may action every report. Everyone else may
	 * only action reports raised inside a space they own or moderate — the same
	 * scope get_queue() uses to decide which reports they are shown, so the
	 * buttons a moderator sees and the actions they may perform never diverge.
	 *
	 * @param int $actor_id  User acting on the report.
	 * @param int $report_id Report being actioned.
	 * @return bool
	 */
	public function can_action_report( int $actor_id, int $report_id ): bool {
		// A site administrator OR a site-wide community moderator may action any
		// report; a space moderator may action reports in their own space. The
		// site-moderator branch is what this card added — a promoted moderator who
		// owns no space could not dismiss/resolve a report before (card 10264294189).
		if ( $this->is_site_moderator( $actor_id, 'buddynext-moderation/dismiss' ) ) {
			return true;
		}

		$report = $this->get_report( $report_id );

		if ( null === $report ) {
			return false;
		}

		$space_id = (int) ( $report['space_id'] ?? 0 );
		// A photo can be shown in more places after it was reported: it is one space's to act on only while it is
		// shown there alone. A post or comment never changes space.
		if ( $space_id > 0 && ! in_array( (string) $report['object_type'], array( 'post', 'comment' ), true )
			&& $this->space_for_object( (string) $report['object_type'], (int) $report['object_id'] ) !== $space_id ) {
			return false;
		}

		return $this->actor_moderates_space( $actor_id, $space_id );
	}

	/**
	 * Whether an actor may take a SITE-WIDE moderation action.
	 *
	 * Routed through buddynext_can() — the canonical 4-layer permission entry point
	 * (manage_options bypass, role map, per-user grant, buddynext_user_can filter) —
	 * exactly like its sibling actor_moderates_space(), rather than a direct
	 * RoleService::can_moderate_site() call. Two consequences the direct call could
	 * not give (card 10264294189):
	 *
	 *  - The UI and the service now read the SAME truth. The moderation queue renders
	 *    each control from buddynext_can( '<the action ability>' ); the mutator now
	 *    authorises against that same ability. So an owner who regrades or grants a
	 *    moderation ability in Roles & Capabilities changes the button AND the route
	 *    together — before, a regrade hid the button while the route still 200'd, and
	 *    a grant showed the button while the service 403'd.
	 *  - The capability is per action, so issue-strike, suspend-user, review-queue
	 *    (Dismiss / Warn / content) and dismiss can each be regraded independently.
	 *
	 * A WordPress administrator still passes every check (manage_options bypass lives
	 * inside can()). Appeals deliberately do NOT use this — they stay admin-only
	 * (separation of duties from the actions they review). The indefinite-suspension
	 * carve-out in suspend_user() is a separate manage_options gate and is unaffected.
	 *
	 * @param int    $actor_id   Acting user id (0 = system, which is never a moderator here).
	 * @param string $capability Moderation ability this action authorises against
	 *                           (defaults to review-queue: the "can act in the queue"
	 *                           baseline for actions with no finer-grained ability).
	 * @return bool
	 */
	private function is_site_moderator( int $actor_id, string $capability = 'buddynext-moderation/review-queue' ): bool {
		if ( $actor_id <= 0 || ! function_exists( 'buddynext_can' ) ) {
			return false;
		}
		return buddynext_can( $actor_id, $capability );
	}

	/**
	 * Whether an actor owns or moderates a given space.
	 *
	 * Routed through buddynext_can() (the canonical 4-layer permission entry
	 * point) rather than a direct role lookup, so a site that regrades the
	 * 'buddynext-spaces/moderate' ability — via the role map, an explicit grant,
	 * or the buddynext_user_can filter — is honoured here too.
	 *
	 * @param int $actor_id User to check.
	 * @param int $space_id Space to check them against (0 = not space-scoped).
	 * @return bool
	 */
	private function actor_moderates_space( int $actor_id, int $space_id ): bool {
		if ( $actor_id <= 0 || $space_id <= 0 || ! function_exists( 'buddynext_can' ) ) {
			return false;
		}

		return buddynext_can( $actor_id, 'buddynext-spaces/moderate', array( 'space_id' => $space_id ) );
	}

	/**
	 * Batch-resolve the author of each reported post or comment.
	 *
	 * One query for the whole queue page, so the offender behind every content
	 * report is known without a lookup inside the render loop.
	 *
	 * @param string $table  Unprefixed BuddyNext table — 'bn_posts' or 'bn_comments'.
	 *                       Code-controlled: never accepts caller/user input.
	 * @param int[]  $ids    Reported object IDs.
	 * @return array<int,int> Map of object ID => author user ID (missing rows are omitted).
	 */
	private function get_authors_for( string $table, array $ids ): array {
		if ( ! in_array( $table, array( 'bn_posts', 'bn_comments' ), true ) ) {
			return array();
		}

		$ids = array_values( array_unique( array_filter( array_map( 'absint', $ids ) ) ) );

		if ( empty( $ids ) ) {
			return array();
		}

		global $wpdb;

		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, user_id FROM {$wpdb->prefix}{$table} WHERE id IN ({$placeholders})",
				...$ids
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		$authors = array();
		foreach ( (array) $rows as $row ) {
			$author = (int) $row['user_id'];
			if ( $author > 0 ) {
				$authors[ (int) $row['id'] ] = $author;
			}
		}

		return $authors;
	}

	/**
	 * The kinds of content a member can report.
	 *
	 * One list for the report form's check and for every screen that filters
	 * reports by type, so a screen never offers a type nothing can be reported as.
	 *
	 * @since 1.2.5
	 *
	 * @return string[]
	 */
	public static function reportable_types(): array {
		return array_values( array_map( 'sanitize_key', (array) apply_filters( 'buddynext_reportable_object_types', array( 'post', 'comment', 'user', 'space', 'message', 'media' ) ) ) );
	}

	/**
	 * The kinds of reported content "Remove content" can take down.
	 *
	 * One list for every queue that offers the button, so a moderator is never
	 * shown an action that always fails. Core removes posts, comments and
	 * messages; an integration that claims a type on
	 * buddynext_content_removal_handled adds it here too.
	 *
	 * @since 1.2.9
	 *
	 * @return string[]
	 */
	public static function removable_types(): array {
		/**
		 * Filters the object types "Remove content" can take down.
		 *
		 * @since 1.2.9
		 *
		 * @param string[] $types Object type slugs. Default post, comment, message.
		 */
		return array_values( array_map( 'sanitize_key', (array) apply_filters( 'buddynext_removable_object_types', array( 'post', 'comment', 'message' ) ) ) );
	}

	/**
	 * Resolve the sender of each reported direct message.
	 *
	 * One batched read for the whole queue page, never a lookup per row, so
	 * message reports can carry a real offender id for the Warn / Strike /
	 * Suspend actions and the "Remove content" takedown can address the DM to
	 * its author. MediaVerse owns the message store and answers
	 * (MessagingService::get_message_senders, 2.6.2). Empty when it is absent;
	 * without it, no DM can exist to be reported.
	 *
	 * @param int[] $message_ids Reported message IDs.
	 * @return array<int,int> Map of message ID => sender user ID (missing rows are omitted).
	 */
	public function get_message_sender_ids( array $message_ids ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'absint', $message_ids ) ) ) );

		$messaging = $ids && \BuddyNext\Media\MediaClient::available() ? \BuddyNext\Media\MediaClient::messaging() : null;
		if ( ! is_object( $messaging ) || ! method_exists( $messaging, 'get_message_senders' ) ) {
			return array();
		}

		$senders = array();
		foreach ( (array) $messaging->get_message_senders( $ids ) as $message_id => $sender_id ) {
			if ( (int) $sender_id > 0 ) {
				$senders[ (int) $message_id ] = (int) $sender_id;
			}
		}

		return $senders;
	}

	/**
	 * The reasons a moderator picks from when suspending a member.
	 *
	 * One list for every suspend screen (front-end queue, wp-admin queue, Members,
	 * bulk) and the app (GET /moderation/suspension-reasons), so the wording a member
	 * reads does not depend on where they were suspended from. "other" requires a note.
	 *
	 * @return array<string, string> Reason code => member-facing label.
	 */
	public static function suspension_reasons(): array {
		$reasons = array(
			'spam'          => __( 'Spam or scams', 'buddynext' ),
			'harassment'    => __( 'Harassment or abuse', 'buddynext' ),
			'hate'          => __( 'Hate speech', 'buddynext' ),
			'impersonation' => __( 'Impersonation', 'buddynext' ),
			'disruptive'    => __( 'Off-topic or disruptive', 'buddynext' ),
			'other'         => __( 'Other', 'buddynext' ),
		);

		/**
		 * Filters the suspension reasons moderators choose from.
		 *
		 * Keep 'other': it is the free-text fallback and requires a note.
		 *
		 * @since 1.2.4
		 *
		 * @param array<string, string> $reasons Reason code => member-facing label.
		 */
		$reasons = (array) apply_filters( 'buddynext_suspension_reasons', $reasons );
		if ( ! isset( $reasons['other'] ) ) {
			$reasons['other'] = __( 'Other', 'buddynext' );
		}
		return $reasons;
	}

	/**
	 * The stored suspension reason as a member should read it, or '' when there is none.
	 *
	 * Before 1.2.4 two moderation queues stored fixed internal strings instead of a
	 * reason ("Moderation action", "Suspended from the moderation queue."). Those tell
	 * the member nothing, so they read as "no reason given" and the caller shows its
	 * neutral line instead.
	 *
	 * @param string $stored Stored reason.
	 * @return string
	 */
	public static function member_facing_reason( string $stored ): string {
		$stored = trim( $stored );
		$legacy = array( 'Moderation action', 'Suspended from the moderation queue.', __( 'Suspended from the moderation queue.', 'buddynext' ) );
		return in_array( $stored, $legacy, true ) ? '' : $stored;
	}

	/**
	 * Longest note a moderator may add to a suspension reason.
	 */
	public const SUSPENSION_NOTE_MAX = 300;

	/**
	 * Build the reason text a member is shown, from a reason code and an optional note.
	 *
	 * "Spam or scams" / "Spam or scams: posted the same link in 40 spaces" /
	 * "Other" requires the note and shows the note alone.
	 *
	 * @param string $code Reason code from suspension_reasons().
	 * @param string $note Optional moderator note (required for 'other').
	 * @return string|WP_Error Member-facing reason, or a 400 for an unknown code or missing note.
	 */
	public static function compose_suspension_reason( string $code, string $note = '' ): string|WP_Error {
		$reasons = self::suspension_reasons();
		$note    = trim( sanitize_textarea_field( $note ) );
		if ( mb_strlen( $note ) > self::SUSPENSION_NOTE_MAX ) {
			$note = mb_substr( $note, 0, self::SUSPENSION_NOTE_MAX );
		}

		if ( ! isset( $reasons[ $code ] ) ) {
			return new WP_Error( 'invalid_reason', __( 'Choose a reason from the list.', 'buddynext' ), array( 'status' => 400 ) );
		}
		if ( 'other' === $code ) {
			return '' !== $note
				? $note
				: new WP_Error( 'reason_required', __( 'Describe the reason when you choose Other.', 'buddynext' ), array( 'status' => 400 ) );
		}

		return '' !== $note
			/* translators: 1: a label or name, 2: its value or detail. */
			? sprintf( __( '%1$s: %2$s', 'buddynext' ), $reasons[ $code ], $note )
			: $reasons[ $code ];
	}

	/**
	 * Why this actor may not suspend this member, or null when they may.
	 *
	 * The one answer behind the suspend guard and every place that offers a
	 * Suspend control, so a button is never shown for a suspension the service
	 * would refuse. The error data carries a `reason` key (`permission`, `self`,
	 * `network_admin`, `outranked`) a screen can turn into its own wording.
	 *
	 * Actor 0 is the automated-rule system actor and is never refused here.
	 *
	 * @since 1.3.0
	 *
	 * @param int $user_id  Member to suspend.
	 * @param int $actor_id Person suspending (0 = system).
	 * @return WP_Error|null
	 */
	public function suspend_refusal( int $user_id, int $actor_id ): ?WP_Error {
		// The site owner is refused whoever acts, the system actor (0) of an automated rule included.
		$owner_refusal = self::site_owner_refusal( $user_id, __( 'The site owner\'s account cannot be suspended.', 'buddynext' ) );
		if ( null !== $owner_refusal ) {
			return $owner_refusal;
		}

		if ( $actor_id <= 0 ) {
			return null;
		}

		if ( ! $this->is_site_moderator( $actor_id, 'buddynext-moderation/suspend-user' ) ) {
			return new WP_Error(
				'forbidden',
				__( 'You do not have permission to suspend members.', 'buddynext' ),
				array(
					'status' => 403,
					'reason' => 'permission',
				)
			);
		}

		// Nobody suspends themselves: it has no purpose and locks the person out of
		// the screen they would lift it from.
		if ( $actor_id === $user_id ) {
			return new WP_Error(
				'forbidden',
				__( 'You cannot suspend your own account.', 'buddynext' ),
				array(
					'status' => 403,
					'reason' => 'self',
				)
			);
		}

		// On a network a site administrator ranks equal to a super admin on this
		// site, but WordPress keeps the network owner out of their reach.
		if ( is_multisite() && is_super_admin( $user_id ) && ! is_super_admin( $actor_id ) ) {
			return new WP_Error(
				'forbidden',
				__( 'You cannot take moderation action against someone with more authority than you.', 'buddynext' ),
				array(
					'status' => 403,
					'reason' => 'network_admin',
				)
			);
		}

		$outranked = ( new \BuddyNext\Core\RoleService() )->outranked_error( $user_id, $actor_id );
		if ( null !== $outranked ) {
			$outranked->add_data(
				array(
					'status' => 403,
					'reason' => 'outranked',
				)
			);
			return $outranked;
		}

		return null;
	}

	/**
	 * Suspend a user.
	 *
	 * Creates a row in bn_user_suspensions. A user may have multiple historical
	 * suspension records — only the most-recent active (lifted_at IS NULL) record
	 * is considered by is_suspended().
	 *
	 * Supported $opts keys:
	 *   duration_days  int   Temporary suspension length. Omit for permanent.
	 *   hide_posts     bool  Hide the user's posts during suspension. Default false.
	 *
	 * @param int                  $user_id  User to suspend.
	 * @param int                  $actor_id Admin performing the suspension.
	 * @param string               $reason   Reason for suspension.
	 * @param array<string, mixed> $opts     Optional suspension options.
	 * @param array<string, mixed> $audit    Audit-log overrides. Defaults to action
	 *                                       'suspend_user', note = $reason, target =
	 *                                       $user_id. The rules engine passes action
	 *                                       'suspend' + its own note for an automated
	 *                                       rule suspension (card 10264294456).
	 * @return int|WP_Error Suspension ID or WP_Error on permission failure.
	 */
	public function suspend_user( int $user_id, int $actor_id, string $reason = '', array $opts = array(), array $audit = array() ): int|WP_Error {
		// actor_id 0 is the SYSTEM actor — an automated moderation rule, not a person.
		// It is the same convention apply_auto_actions() already uses for `warn`
		// (do_action( 'buddynext_user_warned', $uid, 0, ... )).
		//
		// This guard has to skip it, because user_can( 0, 'manage_options' ) is ALWAYS
		// false: without this, an auto-suspend rule would fail the permission check and
		// silently do nothing — which is precisely the bug the `suspend` case below
		// exists to fix, reintroduced one layer down.
		//
		// It is not a capability hole. actor_id is never caller-supplied: every human
		// path resolves it from get_current_user_id() (ModerationController:1266,
		// behind require_admin) or from the admin queue's own actor. A 0 can only be
		// passed by server code.
		$refusal = $this->suspend_refusal( $user_id, $actor_id );
		if ( null !== $refusal ) {
			return $refusal;
		}

		// A person suspending someone must say why: the member is shown this text on
		// their account status page and in the suspension email, so an empty or
		// internal-sounding reason leaves them with nothing to act on or appeal
		// (card 10240365173). Automated rules (actor 0) supply their own wording.
		if ( $actor_id > 0 && '' === trim( $reason ) ) {
			return new WP_Error(
				'reason_required',
				__( 'Choose a reason for the suspension. The member will see it.', 'buddynext' ),
				array( 'status' => 400 )
			);
		}

		// An INDEFINITE suspension (no fixed term) is an administrator power. A
		// community moderator may suspend for a bounded duration but not
		// permanently — the heaviest, open-ended sanction stays with the admin
		// (card 10264294189). $opts['duration_days'] null/0 means "no expiry".
		$bn_duration_opt = isset( $opts['duration_days'] ) ? absint( $opts['duration_days'] ) : 0;
		if ( $actor_id > 0 && $bn_duration_opt <= 0 && ! buddynext_can( $actor_id, 'buddynext-moderation/suspend-indefinitely' ) ) {
			return new WP_Error(
				'forbidden',
				__( 'Only a community or site admin can suspend a member indefinitely. Set a duration to suspend as a moderator.', 'buddynext' ),
				array(
					'status' => 403,
					'reason' => 'indefinite',
				)
			);
		}

		$duration_days = isset( $opts['duration_days'] ) ? absint( $opts['duration_days'] ) : null;
		$hide_posts    = ! empty( $opts['hide_posts'] ) ? 1 : 0;
		$expires_at    = null;

		if ( $duration_days > 0 ) {
			$expires_at = gmdate( 'Y-m-d H:i:s', strtotime( "+{$duration_days} days" ) );
		}

		// Audit at the mutator (card 10264294456). Manual callers get action
		// 'suspend_user' with $reason; the rules engine passes action 'suspend' + a
		// rule note and the user object ref.
		$suspend_context = array( 'target_user_id' => $user_id );
		$suspend_note    = (string) ( $audit['note'] ?? $reason );
		if ( '' !== $suspend_note ) {
			$suspend_context['note'] = $suspend_note;
		}
		if ( isset( $audit['object_type'] ) ) {
			$suspend_context['object_type'] = (string) $audit['object_type'];
			$suspend_context['object_id']   = (int) ( $audit['object_id'] ?? $user_id );
		}
		$suspend_action = (string) ( $audit['action'] ?? 'suspend_user' );

		// Don't stack a second active suspension on an already-suspended user —
		// is_suspended() and the moderation queue would double-count it. A stronger
		// request (longer, permanent, or hiding content) upgrades the active row in
		// place (card 10556576711); anything else is idempotent. Either way the
		// existing suspension's id comes back.
		$already = $this->get_active_suspension( $user_id );
		if ( null !== $already ) {
			$this->strengthen_active_suspension( $already, $actor_id, $reason, $expires_at, $duration_days > 0 ? $duration_days : null, (bool) $hide_posts, $suspend_action, $suspend_context );
			return (int) $already['id'];
		}

		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->insert(
			$wpdb->prefix . 'bn_user_suspensions',
			array(
				'user_id'       => $user_id,
				'suspended_by'  => $actor_id,
				'reason'        => sanitize_textarea_field( $reason ),
				'duration_days' => $duration_days,
				'hide_posts'    => $hide_posts,
				'expires_at'    => $expires_at,
				'created_at'    => current_time( 'mysql', true ),
			),
			array( '%d', '%d', '%s', '%d', '%d', '%s', '%s' )
		);
		self::$suspended_memo = array(); // A suspension changed: forget the per-request answers.
		self::$hides_memo     = array();
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		$suspension_id = (int) $wpdb->insert_id;

		/**
		 * Legacy compat hook — fires after a user is suspended.
		 *
		 * @param int $user_id   Suspended user.
		 * @param int $actor_id  Admin who suspended them.
		 */
		do_action( 'buddynext_member_suspended', $user_id, $actor_id );

		/**
		 * Fires after a user is suspended.
		 *
		 * @param int         $user_id    Suspended user.
		 * @param int         $actor_id   Admin who suspended them.
		 * @param string      $reason     Suspension reason.
		 * @param string|null $expires_at Expiry timestamp, or null for permanent.
		 */
		do_action( 'buddynext_user_suspended', $user_id, $actor_id, $reason, $expires_at );

		// Logged only on a genuine new suspension or an upgrade — the idempotent
		// re-suspend above writes nothing, so a no-op leaves no misleading row.
		( new ModerationLogService() )->log( $actor_id, $suspend_action, $suspend_context );

		// Suspending a member actions every open report ABOUT that member — the
		// strongest available action was taken, so their user-object reports must
		// not linger open in the queue (the "suspend from a report leaves it open"
		// bug). Cascades via set_status and notifies the reporters.
		$this->resolve_open_user_reports( $user_id, $actor_id );

		return $suspension_id;
	}

	/**
	 * Lift an active suspension for a user.
	 *
	 * Sets lifted_at and lifted_by on the most-recent active suspension row.
	 *
	 * @param int $user_id  User to unsuspend.
	 * @param int $actor_id Admin performing the action.
	 * @return true|WP_Error
	 */
	public function unsuspend_user( int $user_id, int $actor_id ): bool|WP_Error {
		if ( ! $this->is_site_moderator( $actor_id, 'buddynext-moderation/suspend-user' ) ) {
			return new WP_Error( 'forbidden', __( 'You do not have permission to lift suspensions.', 'buddynext' ), array( 'status' => 403 ) );
		}

		// The same rank rule as suspend: a moderator cannot lift a suspension on
		// someone above them, nor undo one that someone above them issued. Equal
		// ranks may, and a system suspension (suspended_by 0) outranks no one.
		// can_lift_suspension() is the one rule; the Unsuspend controls read it too.
		$active = $this->get_active_suspension( $user_id );
		if ( ! $this->can_lift_suspension( $actor_id, $user_id, null !== $active ? (int) $active['suspended_by'] : 0 ) ) {
			return new WP_Error(
				'forbidden',
				__( 'You cannot take moderation action against someone with more authority than you.', 'buddynext' ),
				array(
					'status' => 403,
					'reason' => 'outranked',
				)
			);
		}

		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$lifted               = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->prefix}bn_user_suspensions
				 SET lifted_at = %s, lifted_by = %d
				 WHERE user_id = %d AND lifted_at IS NULL
				   AND (expires_at IS NULL OR expires_at > UTC_TIMESTAMP())
				 ORDER BY id DESC
				 LIMIT 1",
				current_time( 'mysql', true ),
				$actor_id,
				$user_id
			)
		);
		self::$suspended_memo = array(); // A suspension changed: forget the per-request answers.
		self::$hides_memo     = array();
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		// No active suspension to lift — report it instead of a silent success, so
		// a moderator who unsuspends the wrong/already-active user sees a real
		// notice rather than a false "Done.".
		if ( ! $lifted ) {
			return new WP_Error( 'bn_not_suspended', __( 'That member is not currently suspended.', 'buddynext' ), array( 'status' => 409 ) );
		}

		/**
		 * Fires after a user suspension is lifted.
		 *
		 * @param int $user_id  Unsuspended user.
		 * @param int $actor_id Admin who lifted the suspension.
		 */
		do_action( 'buddynext_member_unsuspended', $user_id, $actor_id );
		do_action( 'buddynext_user_unsuspended', $user_id );

		( new ModerationLogService() )->log(
			$actor_id,
			'unsuspend_user',
			array( 'target_user_id' => $user_id )
		);

		return true;
	}

	/**
	 * Why this member may not be shadow-banned by this moderator, or null when they may.
	 *
	 * The suspension rule (suspend_refusal()) in its own words. The write asks it, and so does every
	 * screen that offers the action.
	 *
	 * @since 1.3.6
	 *
	 * @param int $user_id  Member to shadow-ban.
	 * @param int $actor_id Moderator.
	 * @return WP_Error|null
	 */
	public function shadow_ban_refusal( int $user_id, int $actor_id ): ?WP_Error {
		$said = array(
			'site_owner' => __( 'The site owner\'s account cannot be shadow-banned.', 'buddynext' ),
			'permission' => __( 'You do not have permission to shadow-ban members.', 'buddynext' ),
			'self'       => __( 'You cannot shadow-ban your own account.', 'buddynext' ),
		);
		// A person always acts here: the automated rules use set_shadow_ban().
		if ( $actor_id <= 0 ) {
			return new WP_Error( 'forbidden', $said['permission'], array( 'status' => 403 ) );
		}

		$refusal = $this->suspend_refusal( $user_id, $actor_id );
		$reason  = null === $refusal ? '' : (string) ( $refusal->get_error_data()['reason'] ?? '' );

		return isset( $said[ $reason ] ) ? new WP_Error( 'forbidden', $said[ $reason ], $refusal->get_error_data() ) : $refusal;
	}

	/**
	 * Shadow-ban a user so their posts are hidden from feeds and search.
	 *
	 * @param int    $user_id  User to shadow-ban.
	 * @param int    $actor_id Moderator performing the action.
	 * @param string $reason   Reason for shadow-ban.
	 * @return true|WP_Error
	 */
	public function shadow_ban( int $user_id, int $actor_id, string $reason = '' ): bool|WP_Error {
		// Authorise the declared actor, not whoever happens to be the current user.
		$refusal = $this->shadow_ban_refusal( $user_id, $actor_id );
		if ( null !== $refusal ) {
			return $refusal;
		}

		// Already in place: it stays whoever's it was, so repeating it cannot take it over.
		if ( $this->is_shadow_banned( $user_id ) ) {
			return true;
		}

		update_user_meta( $user_id, 'bn_shadow_banned', '1' );

		/**
		 * Fires after a user is shadow-banned.
		 *
		 * @param int    $user_id  Shadow-banned user ID.
		 * @param int    $actor_id Moderator user ID.
		 * @param string $reason   Reason for shadow-ban.
		 */
		do_action( 'buddynext_user_shadow_banned', $user_id, $actor_id, $reason );

		( new ModerationLogService() )->log(
			$actor_id,
			'shadow_ban',
			array( 'target_user_id' => $user_id )
		);

		return true;
	}

	/**
	 * Remove a shadow-ban from a user.
	 *
	 * @param int $user_id  User to unshadow-ban.
	 * @param int $actor_id Moderator performing the action.
	 * @return true|WP_Error
	 */
	public function unshadow_ban( int $user_id, int $actor_id ): bool|WP_Error {
		// Authorise the declared actor, not the current user (see shadow_ban).
		if ( ! $this->can_lift_shadow_ban( $actor_id, $user_id ) ) {
			return new WP_Error( 'buddynext_forbidden', __( 'You do not have permission to lift this shadow ban.', 'buddynext' ), array( 'status' => 403 ) );
		}

		delete_user_meta( $user_id, 'bn_shadow_banned' );

		/**
		 * Fires after a shadow-ban is removed from a user.
		 *
		 * @param int $user_id    User ID.
		 * @param int $removed_by Moderator user ID.
		 */
		do_action( 'buddynext_user_shadow_ban_removed', $user_id, $actor_id );

		( new ModerationLogService() )->log(
			$actor_id,
			'remove_shadow_ban',
			array( 'target_user_id' => $user_id )
		);

		return true;
	}

	/**
	 * Check whether a user is shadow-banned.
	 *
	 * @param int $user_id User to check.
	 * @return bool
	 */
	public function is_shadow_banned( int $user_id ): bool {
		return '1' === get_user_meta( $user_id, 'bn_shadow_banned', true );
	}

	/**
	 * Whether a user's post CONTENT must be hidden from viewers.
	 *
	 * The canonical content-visibility predicate — the per-user equivalent of
	 * moderation_exclude_sql(): true only when the user has an active, unexpired
	 * suspension with hide_posts = 1 (the moderator opted into content removal).
	 * A hide_posts = 0 suspension is an ACTION restriction and leaves content
	 * visible, so this returns false for it.
	 *
	 * Content-visibility surfaces (feed Gate 5, bookmarks, shared-post embeds,
	 * single-post view) MUST use this — NOT is_suspended(), which is action-scoped
	 * (any active suspension) and would hide action-restricted members' content,
	 * and NOT the retired bn_suspended usermeta (only the admin panel ever set it,
	 * which is exactly the split-brain this replaces).
	 *
	 * @param int $user_id Author to check.
	 * @return bool True when the author's posts must be hidden.
	 */
	public function hides_posts( int $user_id ): bool {
		if ( $user_id <= 0 ) {
			return false;
		}
		// Asked per author on every pair check, so memoise per request; every
		// suspension write clears it.
		if ( isset( self::$hides_memo[ $user_id ] ) ) {
			return self::$hides_memo[ $user_id ];
		}

		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$count = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->prefix}bn_user_suspensions
				 WHERE user_id = %d
				   AND lifted_at IS NULL
				   AND hide_posts = 1
				   AND (expires_at IS NULL OR expires_at > UTC_TIMESTAMP())",
				$user_id
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		self::$hides_memo[ $user_id ] = $count > 0;
		return self::$hides_memo[ $user_id ];
	}

	/**
	 * Members whose content is hidden from other members: an active hide_posts
	 * suspension or a shadow ban. A plain suspension is not in it.
	 *
	 * The batch form of hides_posts() + is_shadow_banned(), one query whatever the
	 * size of the set. Over a candidate set it also primes the hides_posts() memo
	 * for every candidate. Viewer rules (self, staff) are PrivacyService's.
	 *
	 * @since 1.3.1
	 *
	 * @param int[]|null $among Candidate member IDs; null = the whole site.
	 * @return int[] Hidden member IDs.
	 */
	public function hidden_author_ids( ?array $among = null ): array {
		global $wpdb;

		$in     = '';
		$params = array();
		if ( null !== $among ) {
			$among = array_values( array_unique( array_filter( array_map( 'intval', $among ), static fn( int $id ): bool => $id > 0 ) ) );
			if ( array() === $among ) {
				return array();
			}
			$in     = ' AND user_id IN ( ' . implode( ', ', array_fill( 0, count( $among ), '%d' ) ) . ' )';
			$params = array_merge( $among, $among );
		}

		$sql = "SELECT user_id, 1 AS hide_posts FROM {$wpdb->prefix}bn_user_suspensions
			 WHERE lifted_at IS NULL AND hide_posts = 1 AND (expires_at IS NULL OR expires_at > UTC_TIMESTAMP()){$in}
			 UNION ALL
			 SELECT user_id, 0 AS hide_posts FROM {$wpdb->usermeta}
			 WHERE " . self::hidden_meta_sql() . "{$in}";

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $in is a generated %d list bound by prepare().
		$rows = $wpdb->get_results( array() === $params ? $sql : $wpdb->prepare( $sql, $params ), ARRAY_A );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare

		$hidden = array();
		$hides  = array();
		foreach ( (array) $rows as $row ) {
			$id            = (int) $row['user_id'];
			$hidden[ $id ] = true;
			if ( '1' === (string) $row['hide_posts'] ) {
				$hides[ $id ] = true;
			}
		}

		foreach ( (array) $among as $id ) {
			self::$hides_memo[ $id ] = isset( $hides[ $id ] );
		}

		return array_keys( $hidden );
	}

	/**
	 * Build the refusal a suspended member gets, carrying the way out.
	 *
	 * Every suspension refusal must tell the member where to appeal. The appeal
	 * page (/me/account-status/) was fully built — suspension reason, strike
	 * history, a working inline appeal form — and nothing in the UI linked to it,
	 * so a suspended member could only reach it by already knowing the URL. The
	 * two places they actually hit the wall returned a bare translated sentence
	 * and, in the comment box, a Retry button that could never succeed.
	 *
	 * The URL travels in the error DATA rather than being written into the
	 * sentence, so the client renders it as a real link — and the native app can
	 * route to its own screen — instead of parsing prose.
	 *
	 * Centralised because there are two refusal sites today, content creation and
	 * interaction, and they had already drifted into two independent copies of the
	 * same decision.
	 *
	 * @param string $message Member-facing reason, already translated.
	 * @return WP_Error 403 carrying `appeal_url`.
	 */
	public static function suspension_error( string $message ): WP_Error {
		return new WP_Error(
			'forbidden',
			$message,
			array(
				'status'       => 403,
				'appeal_url'   => \BuddyNext\Core\PageRouter::account_status_url(),
				// Translated here so the shell REST client can render the appeal link
				// without reaching into a feature module for a t() dictionary — a held
				// member who hits ANY write wall (follow, connect, join, …) gets the
				// same "review your account status" affordance, not a dead "try again"
				// toast (card 10264293681).
				'appeal_label' => __( 'Review your account status', 'buddynext' ),
			)
		);
	}

	/**
	 * Check whether a user is currently suspended.
	 *
	 * A user is suspended if they have an active suspension row (lifted_at IS NULL)
	 * that has not yet expired (expires_at IS NULL or expires_at > NOW()). This is
	 * ACTION-scoped (blocks posting/commenting/reacting); for CONTENT visibility
	 * use hides_posts() instead.
	 *
	 * @param int $user_id User to check.
	 * @return bool
	 */
	public function is_suspended( int $user_id ): bool {
		// Asked once per card on a feed (the viewer's write checks), so memoise per
		// request; every write to bn_user_suspensions clears it.
		if ( isset( self::$suspended_memo[ $user_id ] ) ) {
			return self::$suspended_memo[ $user_id ];
		}

		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$count = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->prefix}bn_user_suspensions
				 WHERE user_id = %d
				   AND lifted_at IS NULL
				   AND (expires_at IS NULL OR expires_at > UTC_TIMESTAMP())",
				$user_id
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		self::$suspended_memo[ $user_id ] = $count > 0;
		return self::$suspended_memo[ $user_id ];
	}

	/**
	 * IDs of every currently-suspended user (active, unexpired).
	 *
	 * The canonical list behind any "show suspended members" surface, so the
	 * admin Members screen no longer hand-queries bn_user_suspensions itself
	 * (card 10296532578). Predicate mirrors is_suspended() exactly.
	 *
	 * @return int[] Suspended user IDs (may be empty).
	 */
	public function active_suspended_user_ids(): array {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$ids = $wpdb->get_col(
			"SELECT DISTINCT user_id
			 FROM {$wpdb->prefix}bn_user_suspensions
			 WHERE lifted_at IS NULL
			   AND (expires_at IS NULL OR expires_at > UTC_TIMESTAMP())"
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		return array_map( 'absint', (array) $ids );
	}

	/**
	 * Seconds until the soonest active hide-posts suspension ends by time.
	 *
	 * Expiry fires no hook, so caches of what the read rule hides cap their
	 * lifetime with this. One MIN() on the active_check index; MIN() skips
	 * permanent (NULL expiry) rows.
	 *
	 * @return int Seconds, or 0 when no timed hide-posts suspension is active.
	 */
	public function seconds_until_next_hide_expiry(): int {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$left = $wpdb->get_var(
			"SELECT TIMESTAMPDIFF( SECOND, UTC_TIMESTAMP(), MIN( expires_at ) )
			 FROM {$wpdb->prefix}bn_user_suspensions
			 WHERE lifted_at IS NULL AND hide_posts = 1 AND (expires_at IS NULL OR expires_at > UTC_TIMESTAMP())"
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		return null === $left ? 0 : max( 1, (int) $left );
	}

	/**
	 * Run a WP_User_Query for the suspended members only, the shadow-banned ones only, or
	 * everyone who is not suspended.
	 *
	 * The admin Members tabs and the member export both page through here, so the
	 * tabs and their CSVs always agree. One subquery on the
	 * active_check index is added to that single query and removed straight after;
	 * no id list is loaded into PHP, so it holds at any number of suspensions.
	 * Predicate mirrors is_suspended() exactly.
	 *
	 * @param string   $status 'suspended', 'active' (not suspended), 'shadow_banned', anything else = no filter.
	 * @param callable $run    Runs the query; its return value is passed back.
	 * @return mixed
	 */
	public function within_suspension_status( string $status, callable $run ) {
		if ( ! in_array( $status, array( 'suspended', 'active', 'shadow_banned' ), true ) ) {
			return $run();
		}

		$restrict = static function ( \WP_User_Query $query ) use ( $status ): void {
			global $wpdb;
			if ( 'shadow_banned' === $status ) {
				$query->query_where .= " AND {$wpdb->users}.ID IN (
					SELECT user_id FROM {$wpdb->usermeta} WHERE meta_key = 'bn_shadow_banned' AND meta_value = '1'
				)";
				return;
			}
			$operator            = 'suspended' === $status ? 'IN' : 'NOT IN';
			$query->query_where .= " AND {$wpdb->users}.ID {$operator} (
				SELECT user_id FROM {$wpdb->prefix}bn_user_suspensions
				WHERE lifted_at IS NULL AND (expires_at IS NULL OR expires_at > UTC_TIMESTAMP())
			)";
		};

		add_action( 'pre_user_query', $restrict );
		try {
			return $run();
		} finally {
			remove_action( 'pre_user_query', $restrict );
		}
	}

	/**
	 * Of the given user IDs, those with an active (unexpired) suspension.
	 *
	 * A batch is_suspended() for a page of members — one query instead of one
	 * per row (card 10296532578). Predicate mirrors is_suspended() exactly.
	 *
	 * @param int[] $user_ids User IDs to test.
	 * @return int[] The subset that is currently suspended.
	 */
	public function filter_active_suspended( array $user_ids ): array {
		return array_keys( $this->active_suspenders( $user_ids ) );
	}

	/**
	 * Of the given user IDs, those with an active suspension, mapped to who
	 * issued it (0 = system). The newest active row wins, as in
	 * get_active_suspension(). One query for a page of members.
	 *
	 * @param int[] $user_ids User IDs to test.
	 * @return array<int,int> Suspended user ID => suspended_by.
	 */
	public function active_suspenders( array $user_ids ): array {
		$user_ids = array_values( array_filter( array_map( 'absint', $user_ids ) ) );
		if ( empty( $user_ids ) ) {
			return array();
		}

		global $wpdb;
		$placeholders = implode( ',', array_fill( 0, count( $user_ids ), '%d' ) );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT user_id, suspended_by FROM {$wpdb->prefix}bn_user_suspensions
				 WHERE user_id IN ({$placeholders})
				   AND lifted_at IS NULL
				   AND (expires_at IS NULL OR expires_at > UTC_TIMESTAMP())
				 ORDER BY id ASC",
				...$user_ids
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare

		$map = array();
		foreach ( (array) $rows as $row ) {
			$map[ (int) $row['user_id'] ] = (int) $row['suspended_by'];
		}
		return $map;
	}

	/**
	 * Whether a viewer may lift this member's suspension: the rule unsuspend_user()
	 * enforces, for deciding which rows show an Unsuspend control. The suspend
	 * ability, and neither the member nor whoever suspended them outranks the viewer.
	 *
	 * @param int $viewer_id    Viewer.
	 * @param int $user_id      Suspended member.
	 * @param int $suspended_by Who issued the active suspension (0 = system).
	 * @return bool
	 */
	public function can_lift_suspension( int $viewer_id, int $user_id, int $suspended_by ): bool {
		$roles = new \BuddyNext\Core\RoleService();
		return $this->is_site_moderator( $viewer_id, 'buddynext-moderation/suspend-user' )
			&& ! $roles->outranks( $user_id, $viewer_id )
			&& ! $roles->outranks( $suspended_by, $viewer_id );
	}

	/**
	 * Whether a viewer may lift this member's shadow ban: the rule for lifting a suspension, asked of
	 * whoever applied the ban, and never of your own unless you are a WordPress administrator (rank 4). unshadow_ban() enforces it
	 * and every screen that offers the action asks it.
	 *
	 * @since 1.3.6
	 *
	 * @param int $viewer_id Viewer.
	 * @param int $user_id   Shadow-banned member.
	 * @return bool
	 */
	public function can_lift_shadow_ban( int $viewer_id, int $user_id ): bool {
		global $wpdb;

		if ( $viewer_id === $user_id && ( new \BuddyNext\Core\RoleService() )->rank( $viewer_id ) < 4 ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one indexed row, for a shadow-banned member only.
		$applied_by = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT actor_id FROM {$wpdb->prefix}bn_mod_log WHERE target_user_id = %d AND action = 'shadow_ban' ORDER BY id DESC LIMIT 1",
				$user_id
			)
		);

		return $this->can_lift_suspension( $viewer_id, $user_id, $applied_by );
	}

	/**
	 * Build a SQL fragment that excludes suspended and shadow-banned users.
	 *
	 * The single canonical moderation-exclusion builder, keyed on a caller-named
	 * ID column so any surface (feed, follow suggestions, …) excludes the same
	 * set the same way. Prefixed with AND so it appends directly to a WHERE
	 * clause; uses two NOT IN subqueries (active suspensions + bn_shadow_banned
	 * usermeta). The column name is caller-supplied code (never user input) and
	 * is hard-sanitised to word characters to keep the fragment injection-safe.
	 *
	 * Suspensions are gated on hide_posts = 1: a suspension hides the user's
	 * content only when the moderator opted into it. A hide_posts = 0 suspension
	 * is an action restriction (the user can't post/comment) that leaves their
	 * existing content and discoverability intact. Shadow-ban always hides
	 * content — that is its whole purpose.
	 *
	 * @param string $column       ID column to filter (e.g. 'user_id', 'following_id').
	 * @param bool   $ignore_pause Leave an account paused for deletion out of the rule (since 1.3.6).
	 * @return string Raw SQL fragment — safe to embed.
	 */
	public function moderation_exclude_sql( string $column = 'user_id', bool $ignore_pause = false ): string {
		global $wpdb;

		// Allow word chars plus a single dot so a table-qualified column
		// (e.g. 'sm.user_id') survives sanitisation — get_members()/count_members()
		// pass a qualified column, and stripping the dot produced an invalid
		// identifier ('smuser_id') that silently errored the whole query.
		$column = preg_replace( '/[^a-zA-Z0-9_.]/', '', $column );
		if ( '' === $column || ! preg_match( '/^[a-zA-Z0-9_]+(?:\.[a-zA-Z0-9_]+)?$/', $column ) ) {
			$column = 'user_id';
		}

		return "AND {$column} NOT IN (
			    SELECT user_id FROM {$wpdb->prefix}bn_user_suspensions
			    WHERE lifted_at IS NULL AND hide_posts = 1 AND (expires_at IS NULL OR expires_at > UTC_TIMESTAMP())
			  )
			  AND {$column} NOT IN (
			    SELECT user_id FROM {$wpdb->usermeta}
			    WHERE " . self::hidden_meta_sql( '', $ignore_pause ) . '
			  )';
	}

	/**
	 * Whether a viewer sees posts by hidden-suspended and shadow-banned members.
	 *
	 * Site moderators do, because they review them. The one definition for the
	 * feed SQL below and hides_author_from(), so a post a moderator sees in the
	 * feed never 404s when they open it.
	 *
	 * @param int $viewer_id Viewer (0 = logged out).
	 * @return bool
	 */
	public function sees_hidden_authors( int $viewer_id ): bool {
		return $this->is_site_moderator( $viewer_id );
	}

	/**
	 * Whether one author's posts are hidden from one viewer.
	 *
	 * The per-post form of hidden_authors_where(), asked by every single-post
	 * reader through PostService::visibility_error() and by the batch readers
	 * (PostService::filter_visible(), bookmarks). Hidden when a hide_posts
	 * suspension or a shadow ban applies, except from the author and moderators.
	 *
	 * @param int  $author_id    Post author.
	 * @param int  $viewer_id    Viewer (0 = logged out).
	 * @param bool $ignore_pause Leave an account paused for deletion out of the rule (since 1.3.6).
	 * @return bool
	 */
	public function hides_author_from( int $author_id, int $viewer_id, bool $ignore_pause = false ): bool {
		if ( $author_id <= 0 || $author_id === $viewer_id || $this->sees_hidden_authors( $viewer_id ) ) {
			return false;
		}
		return $this->hides_posts( $author_id ) || $this->is_shadow_banned( $author_id )
			|| ( ! $ignore_pause && \BuddyNext\Profile\AccountDeletionService::is_paused( $author_id ) );
	}

	/**
	 * The user-meta arm of the read rule: a shadow ban, or an account paused for deletion.
	 *
	 * One predicate for every SQL form of the rule, so a list, a count and the single
	 * check cannot disagree about who is hidden.
	 *
	 * @param string $alias        Table alias with its dot, or '' for the bare usermeta table.
	 * @param bool   $ignore_pause Leave the pause out: the shadow ban only.
	 * @return string SQL predicate over meta_key / meta_value.
	 */
	private static function hidden_meta_sql( string $alias = '', bool $ignore_pause = false ): string {
		$alias  = (string) preg_replace( '/[^a-zA-Z0-9_.]/', '', $alias );
		$banned = "( {$alias}meta_key = 'bn_shadow_banned' AND {$alias}meta_value = '1' )";
		return $ignore_pause ? $banned : "( {$banned} OR {$alias}meta_key = '"
			. esc_sql( \BuddyNext\Profile\AccountDeletionService::pause_meta_key() ) . "' )";
	}

	/**
	 * Hide hidden-suspended and shadow-banned authors' content from a viewer.
	 *
	 * The one rule every content list asks (feeds, the hashtag page): everyone
	 * loses sight of such an author's posts except moderators, who must review
	 * them, and the author, who must not notice. A shadow ban only works while
	 * the member keeps seeing what they post; with their own profile suddenly
	 * empty they knew at once (card 10393846671).
	 *
	 * With $not_exists the same rule comes back as a bare correlated NOT EXISTS
	 * predicate (no leading AND) for queries that cannot reopen a NOT IN subquery
	 * (the member directory on MySQL 5.7). That form needs a table-qualified
	 * column; PrivacyService::hidden_members_where() checks it before calling.
	 *
	 * @param string $column     Author column, optionally table-qualified.
	 * @param int    $viewer_id  Viewer (0 = logged out).
	 * @param bool   $not_exists   Return the bare NOT EXISTS predicate instead.
	 * @param bool   $ignore_pause Leave an account paused for deletion out of the rule (since 1.3.6).
	 * @return string SQL fragment starting with AND (or bare), or '' for a moderator.
	 */
	public function hidden_authors_where( string $column, int $viewer_id, bool $not_exists = false, bool $ignore_pause = false ): string {
		// A bare column inside the correlated form would bind to the subquery's own
		// user_id and hide everyone, so it fails closed with a notice.
		if ( $not_exists && ! preg_match( '/^[a-zA-Z0-9_]+\.[a-zA-Z0-9_]+$/', $column ) ) {
			_doing_it_wrong( __METHOD__, esc_html__( 'Pass a table-qualified column for the NOT EXISTS form.', 'buddynext' ), '1.3.1' );
			return '0 = 1';
		}

		if ( $this->sees_hidden_authors( $viewer_id ) ) {
			return '';
		}

		if ( $not_exists ) {
			global $wpdb;
			$arms = "NOT EXISTS (
				    SELECT 1 FROM {$wpdb->prefix}bn_user_suspensions bn_hm_s
				    WHERE bn_hm_s.user_id = {$column} AND bn_hm_s.lifted_at IS NULL AND bn_hm_s.hide_posts = 1
				      AND (bn_hm_s.expires_at IS NULL OR bn_hm_s.expires_at > UTC_TIMESTAMP())
				  )
				  AND NOT EXISTS (
				    SELECT 1 FROM {$wpdb->usermeta} bn_hm_sb
				    WHERE bn_hm_sb.user_id = {$column} AND " . self::hidden_meta_sql( 'bn_hm_sb.', $ignore_pause ) . '
				  )';
			return $viewer_id > 0 ? sprintf( '( %s = %d OR ( %s ) )', $column, $viewer_id, $arms ) : "( {$arms} )";
		}

		$exclude = $this->moderation_exclude_sql( $column, $ignore_pause );
		if ( $viewer_id <= 0 ) {
			return $exclude;
		}

		// moderation_exclude_sql() has already reduced the column to a safe identifier.
		$column = preg_replace( '/[^a-zA-Z0-9_.]/', '', $column );

		return sprintf( 'AND ( %s = %d OR ( 1 = 1 %s ) )', $column, $viewer_id, $exclude );
	}

	/**
	 * Deprecated: member lists ask PrivacyService for the one read rule.
	 *
	 * Kept for two major versions for add-ons that still call it. Returns the
	 * guest form of the read rule (hide-posts suspension, shadow ban) plus held
	 * members, as a leading-AND fragment.
	 *
	 * @deprecated 1.3.1 Use PrivacyService::hidden_members_where() and ApprovalGuard::held_where().
	 *
	 * @param string $column ID column to filter (e.g. 'author_id', 'user_id').
	 * @return string Raw SQL fragment — safe to embed.
	 */
	public function discovery_exclude_sql( string $column = 'user_id' ): string {
		global $wpdb;

		_deprecated_function( __METHOD__, '1.3.1', 'PrivacyService::hidden_members_where()' );

		$column = (string) preg_replace( '/[^a-zA-Z0-9_.]/', '', $column );
		$column = '' === $column ? 'user_id' : $column;
		$keys   = implode( ', ', array_map( static fn( $k ) => "'" . esc_sql( $k ) . "'", \BuddyNext\Auth\ApprovalGuard::hold_meta_keys() ) );

		return buddynext_service( 'privacy' )->hidden_members_where( $column, 0 )
			. " AND {$column} NOT IN ( SELECT user_id FROM {$wpdb->usermeta} WHERE meta_key IN ( {$keys} ) AND meta_value NOT IN ( '', '0' ) )";
	}

	/**
	 * Get the active suspension record for a user.
	 *
	 * Returns the full suspension row so callers can read the reason,
	 * Build the privileged account-moderation status for a profile.
	 *
	 * Single source of truth for the profile "account standing" surface, shared by
	 * the profile REST response and the server-rendered profile banner so they can
	 * never drift. Discloses active strikes and an active suspension (reason +
	 * expiry) to the profile OWNER (their own sanctions) and to SITE STAFF - an
	 * administrator or a site moderator, never someone who only moderates a space;
	 * shadow-ban state is added for staff ONLY (never the owner —
	 * revealing it would defeat the mechanism). Returns null for anyone else, and
	 * for a clean owner profile (nothing to warn about), so a spotless account
	 * shows no banner.
	 *
	 * @param int $profile_user_id The profile being viewed.
	 * @param int $viewer_id       The viewer (0 = anonymous).
	 * @return array<string, mixed>|null Status payload, or null when not disclosable.
	 */
	public function account_status_for( int $profile_user_id, int $viewer_id ): ?array {
		$is_self = ( $viewer_id > 0 && $viewer_id === $profile_user_id );
		// Site staff only. Owning or moderating a space does not qualify: that
		// viewer handles their own space's reports and has no business reading the
		// record of a member who was never in it (owner decision 2026-10-11).
		$can_moderate = $viewer_id > 0
			&& $this->is_site_moderator( $viewer_id );

		// Privileged — regular members never receive it.
		if ( ! $is_self && ! $can_moderate ) {
			return null;
		}

		$strikes      = $this->get_active_strike_count( $profile_user_id );
		$suspension   = $this->get_active_suspension( $profile_user_id );
		$is_suspended = is_array( $suspension );

		// A clean owner sees no banner; moderators always get the field (including
		// the clean state) so they can confirm standing at a glance.
		if ( $is_self && ! $can_moderate && 0 === $strikes && ! $is_suspended ) {
			return null;
		}

		$status = array(
			'scope'        => $can_moderate ? 'moderator' : 'self',
			'strikes'      => $strikes,
			'is_suspended' => $is_suspended,
			'suspension'   => $is_suspended ? array(
				'reason'        => (string) ( $suspension['reason'] ?? '' ),
				'expires_at'    => $suspension['expires_at'] ?? null,
				'duration_days' => $suspension['duration_days'] ?? null,
			) : null,
		);

		// Shadow-ban: moderators only, never the owner.
		if ( $can_moderate ) {
			$status['is_shadow_banned'] = $this->is_shadow_banned( $profile_user_id );
		}

		return $status;
	}

	/**
	 * Fetch a user's active suspension row — status, expiry date, and
	 * hide_posts flag in one query. Returns null if the user has no
	 * active suspension.
	 *
	 * @param int $user_id User to check.
	 * @return array<string, mixed>|null Hydrated suspension row, or null.
	 */
	public function get_active_suspension( int $user_id ): ?array {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT id, user_id, suspended_by, reason, duration_days, hide_posts,
				        expires_at, created_at
				 FROM {$wpdb->prefix}bn_user_suspensions
				 WHERE user_id = %d
				   AND lifted_at IS NULL
				   AND (expires_at IS NULL OR expires_at > UTC_TIMESTAMP())
				 ORDER BY id DESC
				 LIMIT 1",
				$user_id
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		if ( null === $row ) {
			return null;
		}

		return array(
			'id'            => (int) $row['id'],
			'user_id'       => (int) $row['user_id'],
			'suspended_by'  => (int) $row['suspended_by'],
			'reason'        => (string) ( $row['reason'] ?? '' ),
			'duration_days' => null !== $row['duration_days'] ? (int) $row['duration_days'] : null,
			'hide_posts'    => (bool) $row['hide_posts'],
			'expires_at'    => $row['expires_at'],
			'created_at'    => $row['created_at'],
		);
	}

	/**
	 * How many suspensions are active now (not lifted, not expired), for the Suspensions panel's count and pages.
	 *
	 * @return int
	 */
	public function count_active_suspensions(): int {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$count = $wpdb->get_var(
			"SELECT COUNT(*) FROM {$wpdb->prefix}bn_user_suspensions
			 WHERE lifted_at IS NULL AND (expires_at IS NULL OR expires_at > UTC_TIMESTAMP())"
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		return (int) $count;
	}

	/**
	 * List every currently-active suspension (not lifted, not expired).
	 *
	 * Powers the admin moderation queue's Suspensions panel, one page at a time. Newest first.
	 *
	 * @param int $limit  Max rows. Default 100.
	 * @param int $offset Rows to skip (page offset). Default 0.
	 * @return array<int,array<string,mixed>> Active suspension rows.
	 */
	public function get_active_suspensions( int $limit = 100, int $offset = 0 ): array {
		global $wpdb;
		$limit  = max( 1, min( 500, $limit ) );
		$offset = max( 0, $offset );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, user_id, suspended_by, reason, duration_days, hide_posts, expires_at, created_at
				 FROM {$wpdb->prefix}bn_user_suspensions
				 WHERE lifted_at IS NULL
				   AND (expires_at IS NULL OR expires_at > UTC_TIMESTAMP())
				 ORDER BY id DESC
				 LIMIT %d OFFSET %d",
				$limit,
				$offset
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		return array_map(
			static function ( array $row ): array {
				return array(
					'id'            => (int) $row['id'],
					'user_id'       => (int) $row['user_id'],
					'suspended_by'  => (int) $row['suspended_by'],
					'reason'        => (string) ( $row['reason'] ?? '' ),
					'duration_days' => null !== $row['duration_days'] ? (int) $row['duration_days'] : null,
					'hide_posts'    => (bool) $row['hide_posts'],
					'expires_at'    => $row['expires_at'],
					'created_at'    => $row['created_at'],
				);
			},
			(array) $rows
		);
	}

	/**
	 * SQL: the suspension an appeal (alias `a`) is about is over, lifted or run out.
	 *
	 * Nothing is left to decide then: it leaves the queue and can no longer be
	 * approved or denied. An old row with no suspension to look up is not over.
	 *
	 * @return string Condition for a WHERE clause; no user input in it.
	 */
	private static function appeal_over_sql(): string {
		global $wpdb;
		return "EXISTS ( SELECT 1 FROM {$wpdb->prefix}bn_user_suspensions s WHERE s.id = a.suspension_id AND ( s.lifted_at IS NOT NULL OR s.expires_at <= UTC_TIMESTAMP() ) )";
	}

	/**
	 * List pending appeals awaiting an admin decision. Powers the admin
	 * moderation queue's Appeals panel. Oldest first (FIFO review order).
	 *
	 * @param int $limit  Max rows. Default 100.
	 * @param int $offset Row offset for pagination. Default 0.
	 * @return array<int,array<string,mixed>> Pending appeal rows.
	 */
	public function get_pending_appeals( int $limit = 100, int $offset = 0 ): array {
		global $wpdb;
		$limit  = max( 1, min( 500, $limit ) );
		$offset = max( 0, $offset );
		$over   = self::appeal_over_sql();

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $over: appeal_over_sql(), fixed text.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT a.id, a.suspension_id, a.user_id, a.message, a.status, a.created_at
				 FROM {$wpdb->prefix}bn_appeals a
				 WHERE a.status = 'pending' AND NOT {$over}
				 ORDER BY a.id ASC
				 LIMIT %d OFFSET %d",
				$limit,
				$offset
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$suspensions = $this->get_suspensions_by_ids( array_column( (array) $rows, 'suspension_id' ) );

		return array_map(
			static function ( array $row ) use ( $suspensions ): array {
				$suspension = $suspensions[ (int) $row['suspension_id'] ] ?? null;
				return array(
					'id'            => (int) $row['id'],
					'suspension_id' => (int) $row['suspension_id'],
					'user_id'       => (int) $row['user_id'],
					// What the appeal is about, e.g. "Suspended until January 1, 2027. Spam".
					'suspension'    => $suspension ? self::suspension_summary( $suspension ) : '',
					'message'       => (string) ( $row['message'] ?? '' ),
					'status'        => (string) $row['status'],
					'created_at'    => $row['created_at'],
				);
			},
			(array) $rows
		);
	}

	/**
	 * Fetch suspension rows by id, keyed by id.
	 *
	 * Lets the appeal-review surface show what each appeal is contesting (reason,
	 * dates) in ONE query instead of a per-appeal lookup. Returns only the ids
	 * that exist.
	 *
	 * @param int[] $ids Suspension ids.
	 * @return array<int,array<string,mixed>> id => suspension row.
	 */
	public function get_suspensions_by_ids( array $ids ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
		if ( empty( $ids ) ) {
			return array();
		}

		global $wpdb;
		// $placeholders is a "%d,..." string from array_fill( count( $ids ) ), bound
		// through ...$ids; the literal placeholders live inside it, so the analyser
		// reports UnfinishedPrepare even though every value is bound.
		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, user_id, reason, duration_days, hide_posts, expires_at, created_at, lifted_at
				 FROM {$wpdb->prefix}bn_user_suspensions
				 WHERE id IN ( {$placeholders} )",
				...$ids
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare

		$out = array();
		foreach ( (array) $rows as $row ) {
			$out[ (int) $row['id'] ] = array(
				'id'         => (int) $row['id'],
				'user_id'    => (int) $row['user_id'],
				'reason'     => (string) ( $row['reason'] ?? '' ),
				'hide_posts' => (bool) $row['hide_posts'],
				'expires_at' => $row['expires_at'],
				'created_at' => $row['created_at'],
				'lifted_at'  => $row['lifted_at'],
			);
		}
		return $out;
	}

	/**
	 * One line on the suspension an appeal is about: until when, and why.
	 *
	 * @param array<string,mixed> $suspension Row from get_suspensions_by_ids().
	 * @return string Plain text.
	 */
	private static function suspension_summary( array $suspension ): string {
		$until = empty( $suspension['expires_at'] )
			? __( 'Suspended (no end date).', 'buddynext' )
			/* translators: %s: suspension expiry date. */
			: sprintf( __( 'Suspended until %s.', 'buddynext' ), buddynext_date_local( (string) $suspension['expires_at'] ) );

		return trim( $until . ' ' . trim( (string) ( $suspension['reason'] ?? '' ) ) );
	}

	/**
	 * Count pending appeals awaiting an admin decision.
	 *
	 * @return int
	 */
	public function count_pending_appeals(): int {
		global $wpdb;
		$over = self::appeal_over_sql();

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $over: appeal_over_sql(), fixed text.
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}bn_appeals a WHERE a.status = 'pending' AND NOT {$over}" ); // gate-ok: $over is fixed text from appeal_over_sql().
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * List a user's own appeals (any status), newest first. One left undecided when
	 * its suspension ended is not listed: it would read "pending" for ever.
	 *
	 * @param int $user_id User id.
	 * @param int $limit   Max rows (capped at 50).
	 * @return array<int,array<string,mixed>> Appeal rows.
	 */
	public function get_user_appeals( int $user_id, int $limit = 50 ): array {
		global $wpdb;

		if ( $user_id <= 0 ) {
			return array();
		}

		$limit = max( 1, min( 50, $limit ) );
		$over  = self::appeal_over_sql();

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $over: appeal_over_sql(), fixed text.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT a.id, a.suspension_id, a.user_id, a.message, a.status, a.reviewer_note, a.created_at
				 FROM {$wpdb->prefix}bn_appeals a
				 WHERE a.user_id = %d AND NOT ( a.status = 'pending' AND {$over} )
				 ORDER BY a.created_at DESC
				 LIMIT %d",
				$user_id,
				$limit
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * List warning-log entries for a user, newest first.
	 *
	 * @param int $user_id User id.
	 * @param int $limit   Max rows (capped at 50).
	 * @return array<int,array<string,mixed>> Warning rows from bn_mod_log.
	 */
	public function get_warnings( int $user_id, int $limit = 50 ): array {
		global $wpdb;

		if ( $user_id <= 0 ) {
			return array();
		}

		$limit = max( 1, min( 50, $limit ) );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, actor_id, action, note, created_at
				 FROM {$wpdb->prefix}bn_mod_log
				 WHERE target_user_id = %d AND action IN ( 'warn', 'warned' )
				 ORDER BY created_at DESC
				 LIMIT %d",
				$user_id,
				$limit
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * List a single user's active suspensions (not lifted, not expired), newest first.
	 *
	 * @param int $user_id User id.
	 * @return array<int,array<string,mixed>> Suspension rows.
	 */
	public function get_user_suspensions( int $user_id ): array {
		global $wpdb;

		if ( $user_id <= 0 ) {
			return array();
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, user_id, suspended_by, reason, duration_days, hide_posts, expires_at, created_at
				 FROM {$wpdb->prefix}bn_user_suspensions
				 WHERE user_id = %d AND lifted_at IS NULL
				   AND (expires_at IS NULL OR expires_at > UTC_TIMESTAMP())
				 ORDER BY created_at DESC
				 LIMIT 50",
				$user_id
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Submit an appeal against a suspension.
	 *
	 * Only the suspended user may appeal. The suspension must exist and currently
	 * be active (not lifted) to accept an appeal.
	 *
	 * @param int    $user_id       User submitting the appeal.
	 * @param int    $suspension_id Suspension being appealed.
	 * @param string $message       Appeal message from the user.
	 * @return int|WP_Error Appeal ID or WP_Error if suspension not found.
	 */
	public function submit_appeal( int $user_id, int $suspension_id, string $message ): int|WP_Error {
		global $wpdb;

		// Verify the suspension exists and belongs to this user.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$suspension = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT id FROM {$wpdb->prefix}bn_user_suspensions
				 WHERE id = %d AND user_id = %d AND lifted_at IS NULL
				   AND (expires_at IS NULL OR expires_at > UTC_TIMESTAMP())",
				$suspension_id,
				$user_id
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		if ( null === $suspension ) {
			return new WP_Error( 'not_suspended', __( 'No matching suspension found.', 'buddynext' ), array( 'status' => 404 ) );
		}

		// One open appeal per suspension. There was no guard at all, so a double
		// tap on the app's new "Appeal this suspension" button — which the
		// member-readable standing endpoint now makes possible — would file two
		// appeals and put the same case in the moderator queue twice.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$already_pending = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->prefix}bn_appeals
				 WHERE user_id = %d AND suspension_id = %d AND status = 'pending'",
				$user_id,
				$suspension_id
			)
		);

		if ( $already_pending > 0 ) {
			return new WP_Error(
				'appeal_already_pending',
				__( 'You have already appealed this. A moderator will review it.', 'buddynext' ),
				array( 'status' => 409 )
			);
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->insert(
			$wpdb->prefix . 'bn_appeals',
			array(
				'suspension_id' => $suspension_id,
				'user_id'       => $user_id,
				'message'       => sanitize_textarea_field( $message ),
				'created_at'    => current_time( 'mysql', true ),
			),
			array( '%d', '%d', '%s', '%s' )
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		$appeal_id = (int) $wpdb->insert_id;

		/**
		 * Fires after an appeal is submitted.
		 *
		 * @param int    $user_id     User who submitted the appeal.
		 * @param int    $appeal_id   Appeal ID.
		 * @param string $target_type Type of the appealed object ('suspension').
		 * @param int    $target_id   ID of the appealed object.
		 */
		do_action( 'buddynext_appeal_submitted', $user_id, $appeal_id, 'suspension', $suspension_id );

		return $appeal_id;
	}

	/**
	 * Whether a user may read and decide appeals.
	 *
	 * Administrators only by default: an appeal asks someone above the moderator
	 * who issued the penalty to look again, so it is not decided at that level.
	 * The one rule for the service, the REST routes and the Appeals tab, so a
	 * person is never shown buttons that then refuse them.
	 *
	 * @param int $user_id User to check.
	 * @return bool
	 */
	public static function can_resolve_appeals( int $user_id ): bool {
		/**
		 * Filter who may read and decide appeals.
		 *
		 * An owner with a dedicated trust team can return true for those people.
		 *
		 * @since 1.2.5
		 *
		 * @param bool $allowed Whether the user may. Default: the "Decide appeals"
		 *                      ability (site administrators and community admins).
		 * @param int  $user_id User being checked.
		 */
		return (bool) apply_filters( 'buddynext_can_resolve_appeals', $user_id > 0 && buddynext_can( $user_id, 'buddynext-moderation/resolve-appeals' ), $user_id );
	}

	/**
	 * Resolve an appeal (approve or deny).
	 *
	 * @param int    $appeal_id      Appeal to resolve.
	 * @param int    $actor_id       Admin resolving the appeal.
	 * @param string $decision       'approved' or 'denied'.
	 * @param string $reviewer_note  Optional note for the user.
	 * @return true|WP_Error
	 */
	public function resolve_appeal( int $appeal_id, int $actor_id, string $decision, string $reviewer_note = '' ): bool|WP_Error {
		if ( ! self::can_resolve_appeals( $actor_id ) ) {
			// Carry the 403 on the error itself so every route reports it correctly.
			// The REST resolve route now preserves the service's status rather than
			// flattening everything that is not 'forbidden' to 400 — which is what
			// had been downgrading appeal_not_pending's 409 to a 400.
			return new WP_Error( 'forbidden', __( 'You do not have permission to resolve appeals.', 'buddynext' ), array( 'status' => 403 ) );
		}

		if ( ! in_array( $decision, self::APPEAL_DECISIONS, true ) ) {
			return new WP_Error( 'invalid_decision', __( 'Decision must be "approved" or "denied".', 'buddynext' ), array( 'status' => 400 ) );
		}

		global $wpdb;

		// Fetch user_id, status and the appealed suspension for the hook, the
		// re-resolve guard, and the lift.
		$over = self::appeal_over_sql();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $over: appeal_over_sql(), fixed text.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT a.user_id, a.status, a.suspension_id, {$over} AS is_over FROM {$wpdb->prefix}bn_appeals a WHERE a.id = %d",
				$appeal_id
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$user_id       = (int) ( $row['user_id'] ?? 0 );
		$suspension_id = (int) ( $row['suspension_id'] ?? 0 );

		// Appeal row does not exist (appeals are always filed by a real user, so
		// user_id is never 0 for a genuine row). Report it instead of updating
		// zero rows and returning a false success.
		if ( $user_id <= 0 ) {
			return new WP_Error( 'bn_appeal_not_found', __( 'That appeal no longer exists.', 'buddynext' ), array( 'status' => 404 ) );
		}

		// An appeal is resolved exactly once. Without this guard a second resolve
		// re-ran the UPDATE and re-fired buddynext_appeal_resolved, re-notifying the
		// member and overwriting the original decision/reviewer.
		if ( 'pending' !== (string) ( $row['status'] ?? '' ) ) {
			return new WP_Error(
				'appeal_not_pending',
				__( 'That appeal has already been resolved.', 'buddynext' ),
				array( 'status' => 409 )
			);
		}

		// Decided from a page opened before the suspension ended: the member is
		// already back, and an "approved" or "denied" message now would confuse them.
		if ( ! empty( $row['is_over'] ) ) {
			return new WP_Error( 'bn_not_suspended', __( 'That member is not currently suspended.', 'buddynext' ), array( 'status' => 409 ) );
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		// Populate BOTH legacy audit column pairs — reviewed_*/reviewer_note and
		// resolved_*/admin_note — so the trail is complete no matter which entry
		// point (REST resolve, wp-admin, or approve/deny) decided the appeal now
		// that both routes funnel through here.
		$now = current_time( 'mysql', true ); // UTC, matches created_at.
		$wpdb->update(
			$wpdb->prefix . 'bn_appeals',
			array(
				'status'        => $decision,
				'reviewed_by'   => $actor_id,
				'resolved_by'   => $actor_id,
				'reviewer_note' => sanitize_textarea_field( $reviewer_note ),
				'admin_note'    => sanitize_textarea_field( $reviewer_note ),
				'reviewed_at'   => $now,
				'resolved_at'   => $now,
			),
			array( 'id' => $appeal_id ),
			array( '%s', '%d', '%d', '%s', '%s', '%s', '%s' ),
			array( '%d' )
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		// An approved appeal must lift the EXACT suspension that was appealed —
		// set lifted_at on appeal.suspension_id, not "the most recent active one",
		// or approving an appeal for suspension A while a later suspension B exists
		// would lift B and leave A. Legacy appeals with no linked suspension fall back to
		// lifting the member's current active suspension.
		if ( 'approved' === $decision ) {
			if ( $suspension_id > 0 ) {
				$this->lift_suspension_by_id( $suspension_id, $actor_id, $user_id );
			} else {
				$this->unsuspend_user( $user_id, $actor_id );
			}
		}

		// The one log row for every entry point (wp-admin, REST resolve, REST
		// approve/deny): the decision, the member and the appeal it was about.
		( new ModerationLogService() )->log(
			$actor_id,
			'approved' === $decision ? 'approve_appeal' : 'deny_appeal',
			array(
				'object_type'    => 'appeal',
				'object_id'      => $appeal_id,
				'target_user_id' => $user_id,
				'note'           => $reviewer_note,
			)
		);

		/**
		 * Fires after an appeal is resolved.
		 *
		 * @param int    $appeal_id Appeal ID.
		 * @param int    $user_id   User whose appeal was resolved.
		 * @param string $decision  'approved' or 'denied'.
		 */
		do_action( 'buddynext_appeal_resolved', $appeal_id, $user_id, $decision );

		return true;
	}

	/**
	 * Resolve every open (pending/escalated) report ABOUT a user, used after the
	 * user is suspended so the queue does not keep showing reports the suspension
	 * already actioned.
	 *
	 * Finds one open user-object report and hands it to set_status(), which
	 * cascades the 'resolved' status to all of that user's open reports and
	 * notifies the reporters. No-op for the system actor (0), which cannot action
	 * reports (can_action_report() would reject it).
	 *
	 * @param int $user_id  The suspended user (the report object).
	 * @param int $actor_id The admin who suspended them.
	 * @return void
	 */
	private function resolve_open_user_reports( int $user_id, int $actor_id ): void {
		if ( $actor_id <= 0 || $user_id <= 0 ) {
			return;
		}

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$report_id = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT id FROM {$wpdb->prefix}bn_reports
				 WHERE object_type = 'user' AND object_id = %d AND status IN ('pending','escalated')
				 ORDER BY id ASC LIMIT 1",
				$user_id
			)
		);

		if ( $report_id > 0 ) {
			// $audit = null: the suspension is the audited event; the reports it clears
			// are a side effect and were never separately logged before consolidation.
			$this->set_status( $report_id, $actor_id, 'resolved', null, null );
		}
	}

	/**
	 * Update report status (internal helper).
	 *
	 * Site admins may action any report; a space owner/moderator may action the
	 * reports raised inside a space they moderate (the space Moderation tab and
	 * the space-scoped site queue both show them exactly those reports).
	 *
	 * @param int        $report_id   Report ID.
	 * @param int        $actor_id    Admin or space moderator acting (authority).
	 * @param string     $status      New status.
	 * @param int|null   $resolved_by Actor to RECORD on the row; null = $actor_id.
	 *                                Pass 0 for an automated/system action
	 *                                (card 10264294554).
	 * @param array|null $audit       Audit-log descriptor. array() (default) writes
	 *                                one bn_mod_log row at this seam so no caller can
	 *                                forget it (card 10264294456); keys 'action',
	 *                                'note', 'object_type', 'object_id' override the
	 *                                defaults (a report ref with the status-derived
	 *                                slug). null SUPPRESSES the row — used only by an
	 *                                internal cascade whose parent action is already
	 *                                audited. space_id is always taken from the report.
	 * @param bool       $mirrored    True only when the decision was taken elsewhere,
	 *                                so the authority check is skipped: by another
	 *                                plugin (close_mirrored_reports()) or by an
	 *                                automated rule's takedown in report().
	 * @return true|WP_Error
	 */
	private function set_status( int $report_id, int $actor_id, string $status, ?int $resolved_by = null, ?array $audit = array(), bool $mirrored = false ): bool|WP_Error {
		if ( ! $mirrored && ! $this->can_action_report( $actor_id, $report_id ) ) {
			return new WP_Error( 'forbidden', __( 'You do not have permission to action reports.', 'buddynext' ), array( 'status' => 403 ) );
		}

		// The actor who must hold the authority to act, and the actor RECORDED on the
		// row, are usually the same person — but not always. An automated AI action
		// runs under an admin's authority (remove_content needs manage_options) yet
		// must be recorded as the system (resolved_by 0), so the moderation queue does
		// not name a real admin as the person who actioned it (card 10264294554). A
		// caller passing $resolved_by overrides only the RECORDED actor, never the
		// authorization above.
		$recorded_actor = null === $resolved_by ? $actor_id : $resolved_by;

		global $wpdb;

		// The queue consolidates every report for one piece of content into a
		// single row (GROUP BY object_type,object_id in get_queue), so a single
		// action must clear ALL of that content's open reports — otherwise the
		// siblings stay pending and the item reappears. Resolve the report's
		// target, then cascade the status to all its pending/escalated reports.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$target = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT object_type, object_id, space_id FROM {$wpdb->prefix}bn_reports WHERE id = %d",
				$report_id
			),
			ARRAY_A
		);

		if ( ! $target ) {
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			return new WP_Error( 'report_not_found', __( 'Report not found.', 'buddynext' ), array( 'status' => 404 ) );
		}

		// Capture the reporters of the open reports we're about to clear, so we can
		// tell them the outcome. Read before the UPDATE (which flips the status the
		// WHERE keys off).
		$reporter_ids = ( in_array( $status, array( 'resolved', 'dismissed' ), true ) )
			? array_map(
				'intval',
				(array) $wpdb->get_col(
					$wpdb->prepare(
						"SELECT DISTINCT reporter_id FROM {$wpdb->prefix}bn_reports
						 WHERE object_type = %s AND object_id = %d AND status IN ('pending','escalated')",
						(string) $target['object_type'],
						(int) $target['object_id']
					)
				)
			)
			: array();

		// Escalating hands the report to senior review: it is still open, so it is
		// not "resolved" by anyone and carries no resolved_by / resolved_at. Only a
		// pending report can be escalated, so a second escalate matches no rows and
		// returns 409 below instead of writing a second audit row.
		$escalating = 'escalated' === $status;
		if ( $escalating ) {
			$updated = $wpdb->query(
				$wpdb->prepare(
					"UPDATE {$wpdb->prefix}bn_reports
					 SET status = %s, resolved_by = NULL, resolved_at = NULL
					 WHERE object_type = %s AND object_id = %d AND status = 'pending'",
					$status,
					(string) $target['object_type'],
					(int) $target['object_id']
				)
			);
		} else {
			$updated = $wpdb->query(
				$wpdb->prepare(
					"UPDATE {$wpdb->prefix}bn_reports
					 SET status = %s, resolved_by = %d, resolved_at = %s
					 WHERE object_type = %s AND object_id = %d AND status IN ('pending','escalated')",
					$status,
					$recorded_actor,
					current_time( 'mysql', true ), // UTC, to match created_at and the resolved_today query.
					(string) $target['object_type'],
					(int) $target['object_id']
				)
			);
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		// $wpdb->query returns false on SQL error, int (rows affected) otherwise.
		if ( false === $updated ) {
			return new WP_Error( 'db_error', __( 'Database error updating report status.', 'buddynext' ), array( 'status' => 500 ) );
		}

		// Zero rows changed means another moderator already cleared this content's
		// reports between our read and write. Return a distinct signal so the caller
		// skips the audit-log write (no duplicate mod-log row) and the UI can say
		// "already handled" instead of reporting a false success — and we don't
		// re-notify reporters or restore an already-restored post.
		if ( 0 === (int) $updated ) {
			return new WP_Error(
				'already_resolved',
				$escalating
					? __( 'This report was already escalated or actioned by another moderator.', 'buddynext' )
					: __( 'This report was already actioned by another moderator.', 'buddynext' ),
				array( 'status' => 409 )
			);
		}

		self::forget_open_reports();

		if ( $escalating ) {
			$this->notify_escalation( $recorded_actor, (string) $target['object_type'], (int) $target['object_id'] );
		}

		if ( in_array( $status, array( 'resolved', 'dismissed' ), true ) ) {
			/**
			 * Fires when every open report on one object is resolved or dismissed.
			 *
			 * An integration that keeps its own copy of the report closes it here, so a
			 * moderator never finds the same report open in two places.
			 *
			 * @since 1.3.1
			 *
			 * @param string $object_type Reported object type.
			 * @param int    $object_id   Reported object id.
			 * @param string $status      resolved | dismissed.
			 * @param int    $actor_id    Moderator recorded on the reports.
			 */
			do_action( 'buddynext_reports_actioned', (string) $target['object_type'], (int) $target['object_id'], $status, $recorded_actor );
		}

		// Lift an auto-hide once the reports are cleared. auto_hide_post() flips a
		// 'published' post to 'under_review' when the report threshold is hit;
		// resolving or dismissing all of its open reports means a human has cleared
		// it, so it should reappear in the feed. The status = 'under_review' guard
		// restores ONLY the auto-hide state — content taken down via
		// remove_content() is 'deleted' (ModerationListener::on_content_removed)
		// and is left untouched, and a post genuinely held by pre-moderation stays
		// held. That last one was a real hole while both states shared 'pending':
		// resolving a report on a not-yet-approved post published it, bypassing
		// pre-moderation entirely.
		if ( 'post' === (string) $target['object_type'] && in_array( $status, array( 'resolved', 'dismissed' ), true ) ) {
			$restore_post_id = (int) $target['object_id'];

			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$restored = $wpdb->query(
				$wpdb->prepare(
					"UPDATE {$wpdb->prefix}bn_posts SET status = 'published', updated_at = UTC_TIMESTAMP() WHERE id = %d AND status = 'under_review'",
					$restore_post_id
				)
			);
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

			if ( $restored > 0 ) {
				wp_cache_delete( "post_{$restore_post_id}", 'buddynext_posts' );
				/**
				 * Fires when an auto-hidden post is restored after its reports are cleared.
				 *
				 * @param int $post_id  The restored post.
				 * @param int $actor_id Moderator who cleared the reports.
				 */
				do_action( 'buddynext_post_restored', $restore_post_id, $actor_id );
			}
		}

		// The comment mirror of the post restore above: clearing a reported comment's
		// reports lifts its auto-hide. set_hidden() never touches a takedown
		// (is_deleted) and recounts the post so the comment rejoins its count.
		if ( 'comment' === (string) $target['object_type'] && in_array( $status, array( 'resolved', 'dismissed' ), true ) ) {
			$restore_comment_id = (int) $target['object_id'];

			$restored = buddynext_service( 'comments' )->set_hidden( $restore_comment_id, false );

			if ( $restored ) {
				/**
				 * Fires when an auto-hidden comment is restored after its reports are cleared.
				 *
				 * @param int $comment_id The restored comment.
				 * @param int $actor_id   Moderator who cleared the reports.
				 */
				do_action( 'buddynext_comment_restored', $restore_comment_id, $actor_id );
			}
		}

		// Tell the reporters we reviewed their report (respecting their prefs — the
		// notification service consults on_site/channel prefs before creating).
		// Pass $recorded_actor, NOT $actor_id: the notification's sender_id is the
		// avatar the reporting member sees, and for an AI/system action $actor_id is
		// only the ADMIN whose authority ran the takedown — showing them names a real
		// person for what the AI did. $recorded_actor is 0 for a system action (and
		// equals $actor_id for a human one), so the reporter sees "System", matching
		// the log row and the report row (card 10264294554).
		if ( ! empty( $reporter_ids ) ) {
			$this->notify_reporters_reviewed(
				$reporter_ids,
				$recorded_actor,
				(string) $target['object_type'],
				(int) $target['object_id']
			);
		}

		// Audit at the seam. Every report-status change writes exactly one bn_mod_log
		// row HERE, so no caller — REST, wp-admin queue, Pro bulk, Pro AI — can forget
		// it, and the space_id is always carried from the report so the row reaches the
		// space Moderation tab (card 10264294456). The recorded actor is $recorded_actor
		// (0 for a system/AI action), matching the report row and the reporter
		// notification. $audit === null suppresses the row for an internal cascade whose
		// parent action is already audited (resolve_open_user_reports, run by
		// suspend_user). This runs only after a successful, non-duplicate update — the
		// already_resolved / db_error / forbidden paths returned above.
		if ( null !== $audit ) {
			$default_slug = array(
				'dismissed' => 'dismiss_report',
				'escalated' => 'escalate_report',
				'resolved'  => 'resolve_report',
			);
			$context      = array(
				'object_type' => (string) ( $audit['object_type'] ?? 'report' ),
				'object_id'   => (int) ( $audit['object_id'] ?? $report_id ),
				'space_id'    => (int) ( $target['space_id'] ?? 0 ),
			);
			if ( ! empty( $audit['note'] ) ) {
				$context['note'] = (string) $audit['note'];
			}
			// The member the decision is about: the author of the reported content, so the log
			// can answer "what was done about Alex" (the report row itself names no member).
			$target_user = $this->report_target_author( (string) $target['object_type'], (int) $target['object_id'] );
			if ( $target_user > 0 ) {
				$context['target_user_id'] = $target_user;
			}
			( new ModerationLogService() )->log(
				$recorded_actor,
				(string) ( $audit['action'] ?? ( $default_slug[ $status ] ?? $status ) ),
				$context
			);
		}

		return true;
	}

	/**
	 * Everyone who holds a moderation ability site-wide, for "who gets told" fan-outs.
	 *
	 * WordPress administrators plus community-role holders the ability admits, so a
	 * remapped role map is honoured. One resolver for every moderation alert (new
	 * report, escalation, appeal) so the audiences cannot drift. Community roles are
	 * read from the indexed bn_community_role meta, never a full user scan.
	 *
	 * @param string $ability buddynext_can() ability a community-role holder must pass.
	 * @return int[] Unique user IDs.
	 */
	public function staff_recipients( string $ability ): array {
		$ids = array_map(
			'intval',
			(array) get_users(
				array(
					'role'   => 'administrator',
					'fields' => 'ID',
				)
			)
		);
		// phpcs:disable WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- indexed meta_key; the community-staff set is small.
		$community = get_users(
			array(
				'meta_key'     => 'bn_community_role',
				'meta_value'   => array( 'moderator', 'admin' ),
				'meta_compare' => 'IN',
				'fields'       => 'ID',
			)
		);
		// phpcs:enable WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value
		foreach ( (array) $community as $user_id ) {
			if ( buddynext_can( (int) $user_id, $ability ) ) {
				$ids[] = (int) $user_id;
			}
		}
		return array_values( array_unique( $ids ) );
	}

	/**
	 * Tell senior reviewers a report was escalated (bell only, never the escalator).
	 *
	 * @param int    $escalator   Recorded actor; 0 for a system escalation.
	 * @param string $object_type Reported object type.
	 * @param int    $object_id   Reported object ID.
	 */
	private function notify_escalation( int $escalator, string $object_type, int $object_id ): void {
		if ( ! function_exists( 'buddynext_service' ) ) {
			return;
		}
		$notifications = buddynext_service( 'notifications' );
		foreach ( $this->staff_recipients( 'buddynext-moderation/resolve-appeals' ) as $recipient_id ) {
			if ( $recipient_id === $escalator ) {
				continue;
			}
			$notifications->create(
				array(
					'recipient_id' => $recipient_id,
					'sender_id'    => $escalator,
					'type'         => 'bn.report_escalated',
					'object_type'  => $object_type,
					'object_id'    => $object_id,
					'group_key'    => 'report_escalated_' . $object_type . '_' . $object_id,
				)
			);
		}
	}

	/**
	 * Notify each reporter that their report was reviewed (resolved/dismissed).
	 * The `bn.report_resolved` type is deliberately outcome-neutral ("we reviewed
	 * your report") so it fits both resolve and dismiss without leaking the moderator's
	 * decision. Idempotent per content via the group key. Skips the sender themselves.
	 *
	 * @param int[]  $reporter_ids Distinct reporter user IDs.
	 * @param int    $sender_id    Actor RECORDED on the action (0 = system/AI). Becomes
	 *                             the notification sender_id — the avatar the reporter
	 *                             sees — so an AI action shows "System", never an admin
	 *                             (card 10264294554).
	 * @param string $object_type  Reported content type.
	 * @param int    $object_id    Reported content ID.
	 * @return void
	 */
	private function notify_reporters_reviewed( array $reporter_ids, int $sender_id, string $object_type, int $object_id ): void {
		if ( ! function_exists( 'buddynext_service' ) ) {
			return;
		}
		$notifications = buddynext_service( 'notifications' );
		if ( ! is_object( $notifications ) || ! method_exists( $notifications, 'create' ) ) {
			return;
		}

		foreach ( array_unique( $reporter_ids ) as $reporter_id ) {
			$reporter_id = (int) $reporter_id;
			if ( $reporter_id <= 0 || $reporter_id === $sender_id ) {
				continue;
			}
			$notifications->create(
				array(
					'recipient_id' => $reporter_id,
					'sender_id'    => $sender_id,
					'type'         => 'bn.report_resolved',
					'object_type'  => $object_type,
					'object_id'    => $object_id,
					'group_key'    => 'report_resolved_' . $object_type . '_' . $object_id,
				)
			);
		}
	}

	/**
	 * Hydrate a raw report row.
	 *
	 * @param array $row ARRAY_A row.
	 * @return array
	 */
	private function hydrate_report( array $row ): array {
		// report_count / reporter_count / reasons are present on consolidated
		// queue rows (get_queue) and absent on single-row reads — default them
		// so both callers get a stable shape.
		$report_count = isset( $row['report_count'] ) ? (int) $row['report_count'] : 1;
		$reasons      = isset( $row['reasons'] ) && '' !== (string) $row['reasons']
			? array_values( array_unique( array_map( 'trim', explode( ',', (string) $row['reasons'] ) ) ) )
			: array_filter( array( (string) ( $row['reason'] ?? '' ) ) );

		return array(
			'id'             => (int) $row['id'],
			'reporter_id'    => (int) $row['reporter_id'],
			'object_type'    => $row['object_type'],
			'object_id'      => (int) $row['object_id'],
			'space_id'       => isset( $row['space_id'] ) ? (int) $row['space_id'] : 0,
			'reason'         => $row['reason'],
			'reasons'        => array_values( $reasons ),
			'report_count'   => $report_count,
			'reporter_count' => isset( $row['reporter_count'] ) ? (int) $row['reporter_count'] : $report_count,
			'notes'          => $row['notes'],
			'status'         => $row['status'],
			'resolved_by'    => isset( $row['resolved_by'] ) ? (int) $row['resolved_by'] : null,
			'resolved_at'    => $row['resolved_at'],
			'created_at'     => $row['created_at'],
		);
	}

	// ── Block 2 — service-layer thin API (callers own capability checks) ─────

	/**
	 * Shadow-ban a user by setting usermeta key `bn_shadow_banned`.
	 *
	 * @param int $user_id User to shadow-ban.
	 * @return bool True on success.
	 */
	public function set_shadow_ban( int $user_id ): bool {
		if ( $user_id <= 0 ) {
			return false;
		}

		$result = update_user_meta( $user_id, 'bn_shadow_banned', '1' );

		/**
		 * Fires after a user is shadow-banned.
		 *
		 * Same (user_id, actor_id, reason) signature as shadow_ban(); this path
		 * has no explicit actor, so actor_id is 0 (system) and reason is empty.
		 *
		 * @param int    $user_id  Shadow-banned user ID.
		 * @param int    $actor_id Moderator user ID (0 = system).
		 * @param string $reason   Reason for shadow-ban.
		 */
		do_action( 'buddynext_user_shadow_banned', $user_id, 0, '' );

		return false !== $result;
	}

	/**
	 * Deprecated: remove the shadow-ban from a user by deleting the `bn_shadow_banned` usermeta key.
	 *
	 * Nothing calls it, and it records no actor and no audit row.
	 *
	 * @deprecated 1.3.1 Use ModerationService::unshadow_ban(), which checks the actor and logs.
	 * @param int $user_id User whose shadow-ban should be lifted.
	 * @return bool True.
	 */
	public function remove_shadow_ban( int $user_id ): bool {
		_deprecated_function( __METHOD__, '1.3.1', 'ModerationService::unshadow_ban()' );
		if ( $user_id <= 0 ) {
			return false;
		}

		delete_user_meta( $user_id, 'bn_shadow_banned' );

		/**
		 * Fires after a shadow-ban is removed from a user.
		 *
		 * Same (user_id, actor_id) signature as unshadow_ban(); this path has no
		 * explicit actor, so actor_id is 0 (system).
		 *
		 * @param int $user_id  User ID.
		 * @param int $actor_id Moderator user ID (0 = system).
		 */
		do_action( 'buddynext_user_shadow_ban_removed', $user_id, 0 );

		return true;
	}

	/**
	 * Deprecated: whether a user has the shadow-ban usermeta flag set.
	 *
	 * @deprecated 1.3.1 Use ModerationService::is_shadow_banned().
	 * @param int $user_id User to check.
	 * @return bool
	 */
	public function check_shadow_ban( int $user_id ): bool {
		_deprecated_function( __METHOD__, '1.3.1', 'ModerationService::is_shadow_banned()' );
		return $this->is_shadow_banned( $user_id );
	}

	/**
	 * Insert an active suspension record into `bn_user_suspensions`.
	 *
	 * Duration_days = 0 means permanent (expires_at = NULL).
	 * Callers are responsible for capability checks before calling this method.
	 *
	 * @param int    $user_id       User to suspend.
	 * @param string $reason        Suspension reason.
	 * @param int    $duration_days Duration in days; 0 = permanent.
	 * @param bool   $hide_content  Whether to hide the user's content. Default false.
	 * @param int    $suspended_by  Actor user ID (0 if system-initiated).
	 * @return bool|WP_Error True on success or WP_Error on DB failure.
	 */
	public function suspend( int $user_id, string $reason, int $duration_days, bool $hide_content = false, int $suspended_by = 0 ): bool|WP_Error {
		if ( $user_id <= 0 ) {
			return new WP_Error( 'invalid_user', __( 'Invalid user ID.', 'buddynext' ), array( 'status' => 400 ) );
		}

		// The shared write every suspension path ends in (by hand, strike thresholds, automated rules), so the
		// site-owner rule holds for all of them, including the system actor (0).
		$owner_refusal = self::site_owner_refusal( $user_id, __( 'The site owner\'s account cannot be suspended.', 'buddynext' ) );
		if ( null !== $owner_refusal ) {
			return $owner_refusal;
		}

		// Same rule as suspend_user(): a person must give the member a reason.
		if ( $suspended_by > 0 && '' === trim( $reason ) ) {
			return new WP_Error(
				'reason_required',
				__( 'Choose a reason for the suspension. The member will see it.', 'buddynext' ),
				array( 'status' => 400 )
			);
		}

		$expires_at = null;
		if ( $duration_days > 0 ) {
			$expires_at = gmdate( 'Y-m-d H:i:s', strtotime( "+{$duration_days} days" ) );
		}

		// A system suspension stays attributed to the SYSTEM. Falling back to
		// get_current_user_id() credited an automatic strike-threshold ban to
		// whoever's request happened to trip it — often the member who posted the
		// offending content — writing a false actor into an append-only audit
		// trail and firing buddynext_user_suspended with it.
		//
		// The code below already assumed this: resolve_open_user_reports() is
		// documented as a "no-op when the actor is the system (0)", which it could
		// never be while this line replaced the 0 with an ambient user.
		$actor_id = max( 0, $suspended_by );

		// Record the automated ban/suspension in the append-only audit trail. This
		// bare primitive is the strike-threshold escalation path (its only callers
		// are ModerationListener's perma-ban + threshold-suspend); manual
		// suspensions go through suspend_user() and are logged at the moderation
		// queue, so this does not double-log. Without it, strike-driven sanctions
		// were invisible in bn_mod_log while every manual action was recorded.
		$log_action  = $hide_content ? 'perma_ban' : 'suspend';
		$log_context = array(
			'object_type'    => 'user',
			'object_id'      => $user_id,
			'target_user_id' => $user_id,
			'note'           => $reason,
		);

		// Already actively suspended: never a second active row. The strike
		// threshold reaching the permanent-ban tier while the member sits in the
		// plain suspension upgrades that row in place (card 10556576711).
		$active = $this->get_active_suspension( $user_id );
		if ( null !== $active ) {
			$this->strengthen_active_suspension( $active, $actor_id, $reason, $expires_at, $duration_days > 0 ? $duration_days : null, $hide_content, $log_action, $log_context );
			return true;
		}

		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$inserted             = $wpdb->insert(
			$wpdb->prefix . 'bn_user_suspensions',
			array(
				'user_id'      => $user_id,
				// 0, not NULL. suspended_by is BIGINT UNSIGNED NOT NULL, so a NULL
				// here made MySQL reject the whole INSERT — "Column 'suspended_by'
				// cannot be null" — and this primitive is reached ONLY from the
				// automated path (ModerationListener's strike-threshold perma-ban
				// and suspend), which passes actor 0. Every automatic sanction
				// therefore did nothing at all.
				//
				// 0 is this codebase's own system-actor convention: the sibling
				// column on this very table writes it that way (lifted_by, in
				// unsuspend below), as do SpaceMemberService and apply_auto_actions'
				// `warn`. Matching lifted_by is the fix, not making the column
				// nullable — two actor columns on one table should not disagree.
				'suspended_by' => max( 0, $suspended_by ),
				'reason'       => sanitize_textarea_field( $reason ),
				'expires_at'   => $expires_at,
				'hide_posts'   => $hide_content ? 1 : 0,
				'created_at'   => current_time( 'mysql', true ),
			),
			array( '%d', '%d', '%s', '%s', '%d', '%s' )
		);
		self::$suspended_memo = array(); // A suspension changed: forget the per-request answers.
		self::$hides_memo     = array();
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		if ( false === $inserted || '' !== $wpdb->last_error ) {
			return new WP_Error( 'db_error', __( 'Could not save the suspension. Please try again.', 'buddynext' ), array( 'status' => 500 ) );
		}

		( new ModerationLogService() )->log( $actor_id, $log_action, $log_context );

		/**
		 * Fires after a suspension record is created.
		 *
		 * @param int         $user_id    Suspended user.
		 * @param int         $actor_id   Admin who performed the suspension.
		 * @param string      $reason     Suspension reason.
		 * @param string|null $expires_at Expiry timestamp (Y-m-d H:i:s), or null for permanent.
		 */
		do_action( 'buddynext_user_suspended', $user_id, $actor_id, $reason, $expires_at );

		// Same as suspend_user(): a strike-driven suspension actions any open
		// reports about the member, so they don't linger in the queue. No-op when
		// the actor is the system (0), which cannot action reports.
		$this->resolve_open_user_reports( $user_id, $actor_id );

		return true;
	}

	/**
	 * Upgrade a member's active suspension in place when a new sanction is stronger.
	 *
	 * Both suspend paths refuse to stack a second active row, which also swallowed a
	 * stronger sanction: the strike threshold reaching the permanent-ban tier while
	 * the member sat in the plain suspension returned success and changed nothing,
	 * so their content stayed visible (card 10556576711). Each part only ever gets
	 * stronger: no expiry beats a date, a later date beats an earlier one, and
	 * hiding content only turns on. When nothing gets stronger the call is a no-op.
	 * An upgrade writes one audit row and fires buddynext_user_suspended once, with
	 * the reason and expiry now in force, so the member is told what changed.
	 *
	 * The issuer decides who may lift the row (the rank check in unsuspend_user()).
	 * It moves to the person who strengthened the row when they outrank the
	 * issuer, so a moderator cannot lift an administrator's ban built on the
	 * moderator's own suspension; it never moves down, and a system row takes
	 * any person.
	 *
	 * The write is a compare-and-set on the row as read: when a concurrent sanction
	 * or lift changed it first, the row is read again and the decision made once
	 * more. Nothing is logged or fired unless a row really changed.
	 *
	 * @param array<string,mixed> $active        The active row, from get_active_suspension().
	 * @param int                 $actor_id      Who asked for the new sanction (0 = system).
	 * @param string              $reason        Reason for the new sanction.
	 * @param string|null         $expires_at    Its UTC expiry, or null for no expiry.
	 * @param int|null            $duration_days Its length in days, or null for no expiry.
	 * @param bool                $hide          Whether it hides the member's content.
	 * @param string              $log_action    Audit action slug.
	 * @param array<string,mixed> $log_context   Audit context.
	 * @return bool True when the row was strengthened.
	 */
	private function strengthen_active_suspension( array $active, int $actor_id, string $reason, ?string $expires_at, ?int $duration_days, bool $hide, string $log_action, array $log_context ): bool {
		global $wpdb;

		// Compare-and-set: the write only lands on the row exactly as it was read, so
		// a sanction or lift that got in between is never overwritten. On a miss the
		// row is read once more and the decision made again.
		for ( $attempt = 0; $attempt < 2; $attempt++ ) {
			if ( $attempt > 0 ) {
				$active = $this->get_active_suspension( (int) $active['user_id'] );
				if ( null === $active ) {
					return false;
				}
			}

			$current_expiry = $active['expires_at'] ?? null;
			$longer         = null !== $current_expiry && ( null === $expires_at || $expires_at > (string) $current_expiry );
			$hide_on        = $hide && empty( $active['hide_posts'] );

			if ( ! $longer && ! $hide_on ) {
				return false;
			}

			// The reason follows the term: a request whose own term is shorter than the
			// one in force only adds hiding and keeps the stronger sanction's reason.
			$not_shorter = null === $expires_at || ( null !== $current_expiry && $expires_at >= (string) $current_expiry );
			$data        = array();
			if ( $not_shorter ) {
				$data['reason'] = sanitize_textarea_field( $reason );
			}
			if ( $longer ) {
				$data['expires_at']    = $expires_at;
				$data['duration_days'] = $duration_days;
			}
			if ( $hide_on ) {
				$data['hide_posts'] = 1;
			}
			// Whoever made the sanction stronger owns it when they outrank its issuer,
			// so the rank check on lifting refuses the lower-rank issuer. A higher
			// issuer is never replaced by a lower one, and the system (actor 0)
			// takes over nothing; a system row takes any person.
			$issuer = (int) $active['suspended_by'];
			if ( $actor_id > 0 && ( 0 === $issuer || ( new \BuddyNext\Core\RoleService() )->outranks( $actor_id, $issuer ) ) ) {
				$data['suspended_by'] = $actor_id;
			}

			// wpdb::update() turns a null where value into IS NULL.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$updated              = $wpdb->update(
				$wpdb->prefix . 'bn_user_suspensions',
				$data,
				array(
					'id'         => (int) $active['id'],
					'lifted_at'  => null,
					'expires_at' => $current_expiry,
					'hide_posts' => empty( $active['hide_posts'] ) ? 0 : 1,
				)
			);
			self::$suspended_memo = array(); // A suspension may have changed: forget the per-request answers.
			self::$hides_memo     = array();

			if ( ! $updated ) {
				continue;
			}

			$user_id = (int) $active['user_id'];
			( new ModerationLogService() )->log( $actor_id, $log_action, $log_context );

			/** This action is documented in includes/Moderation/ModerationService.php */
			do_action( 'buddynext_user_suspended', $user_id, $actor_id, $not_shorter ? $reason : (string) $active['reason'], $longer ? $expires_at : $current_expiry );

			$this->resolve_open_user_reports( $user_id, $actor_id );

			return true;
		}

		return false;
	}

	/**
	 * Lift every active suspension of a user, with no actor recorded.
	 *
	 * Marks lifted each row of the user that is not lifted and not expired; an
	 * expired row is already over and is left alone, so this returns false for it.
	 * Callers are responsible for capability checks before calling this method.
	 *
	 * @param int $user_id User to unsuspend.
	 * @return bool True if at least one suspension was lifted.
	 */
	public function unsuspend( int $user_id ): bool {
		if ( $user_id <= 0 ) {
			return false;
		}

		global $wpdb;

		// Soft-lift (set lifted_at) rather than DELETE — the suspension row is the
		// moderation audit trail (who/why/when), and hard-deleting it destroyed
		// that history. Mirrors unsuspend_user(); lifted_by = 0 marks a system or
		// capability-gated lift where no specific actor was threaded in.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$lifted               = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->prefix}bn_user_suspensions
				 SET lifted_at = %s, lifted_by = %d
				 WHERE user_id = %d AND lifted_at IS NULL
				   AND (expires_at IS NULL OR expires_at > UTC_TIMESTAMP())",
				current_time( 'mysql', true ),
				0,
				$user_id
			)
		);
		self::$suspended_memo = array(); // A suspension changed: forget the per-request answers.
		self::$hides_memo     = array();
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		if ( empty( $lifted ) ) {
			return false;
		}

		/**
		 * Fires after a suspension is removed.
		 *
		 * @param int $user_id Unsuspended user.
		 */
		do_action( 'buddynext_user_unsuspended', $user_id );

		return true;
	}

	/**
	 * Check whether a user has an active suspension row.
	 *
	 * @deprecated 1.3.1 Use ModerationService::is_suspended().
	 *
	 * A row is active when lifted_at IS NULL (or the column does not exist in the
	 * schema variant used here) and expires_at IS NULL or expires_at > NOW().
	 *
	 * @param int $user_id User to check.
	 * @return bool
	 */
	public function has_active_suspension( int $user_id ): bool {
		_deprecated_function( __METHOD__, '1.3.1', 'ModerationService::is_suspended()' );
		if ( $user_id <= 0 ) {
			return false;
		}

		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$count = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->prefix}bn_user_suspensions
				 WHERE user_id = %d AND lifted_at IS NULL AND (expires_at IS NULL OR expires_at > UTC_TIMESTAMP())",
				$user_id
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		return $count > 0;
	}

	/**
	 * Return the most-recent active suspension row for a user as an associative
	 * array, or null if the user has no active suspension.
	 *
	 * @param int $user_id User to query.
	 * @return array<string, mixed>|null
	 */
	public function get_suspension( int $user_id ): ?array {
		if ( $user_id <= 0 ) {
			return null;
		}

		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$wpdb->prefix}bn_user_suspensions
				 WHERE user_id = %d AND lifted_at IS NULL AND (expires_at IS NULL OR expires_at > UTC_TIMESTAMP())
				 ORDER BY id DESC LIMIT 1",
				$user_id
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		if ( null === $row ) {
			return null;
		}

		return $row;
	}

	/**
	 * Insert an appeal record into `bn_appeals`.
	 *
	 * This variant does not require a suspension_id — it records a general
	 * appeal submitted by the user. Callers own validation of the user's
	 * current moderation state before invoking this method.
	 *
	 * @param int    $user_id User submitting the appeal.
	 * @param string $message Appeal message from the user.
	 * @return int|WP_Error Inserted appeal ID or WP_Error on DB failure.
	 */
	public function create_appeal( int $user_id, string $message ): int|WP_Error {
		if ( $user_id <= 0 ) {
			return new WP_Error( 'invalid_user', __( 'Invalid user ID.', 'buddynext' ), array( 'status' => 400 ) );
		}

		// bn_appeals.suspension_id is NOT NULL — an appeal must reference the
		// user's active suspension. Resolve it before inserting so the write
		// does not fail with a constraint error.
		$suspension = $this->get_active_suspension( $user_id );
		if ( null === $suspension ) {
			return new WP_Error(
				'not_suspended',
				__( 'You do not have an active suspension to appeal.', 'buddynext' ),
				array( 'status' => 409 )
			);
		}

		$suspension_id = (int) $suspension['id'];

		global $wpdb;

		// One open appeal per suspension. This self-service path (POST
		// /moderation/me/appeals) had no dedupe, so a member could file the same
		// appeal repeatedly - flooding the moderator queue and, because each fires
		// buddynext_appeal_submitted with a per-appeal notification key, spamming
		// every admin. Mirror the guard submit_appeal() already uses.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$already_pending = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->prefix}bn_appeals
				 WHERE user_id = %d AND suspension_id = %d AND status = 'pending'",
				$user_id,
				$suspension_id
			)
		);

		if ( $already_pending > 0 ) {
			return new WP_Error(
				'appeal_already_pending',
				__( 'You have already appealed this. A moderator will review it.', 'buddynext' ),
				array( 'status' => 409 )
			);
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$inserted = $wpdb->insert(
			$wpdb->prefix . 'bn_appeals',
			array(
				'suspension_id' => $suspension_id,
				'user_id'       => $user_id,
				'message'       => sanitize_textarea_field( $message ),
				'status'        => 'pending',
				'created_at'    => current_time( 'mysql', true ),
			),
			array( '%d', '%d', '%s', '%s', '%s' )
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		if ( false === $inserted || '' !== $wpdb->last_error ) {
			return new WP_Error( 'db_error', __( 'Could not send your appeal. Please try again.', 'buddynext' ), array( 'status' => 500 ) );
		}

		$insert_id = (int) $wpdb->insert_id;

		/**
		 * Fires after an appeal is submitted.
		 *
		 * Same (user_id, appeal_id, type, related_id) signature as the other
		 * appeal-submit path; create_appeal only handles suspension appeals.
		 *
		 * @param int    $user_id   User who submitted the appeal.
		 * @param int    $appeal_id Inserted appeal ID.
		 * @param string $type      Appeal subject type.
		 * @param int    $related_id Related record ID (the suspension).
		 */
		do_action( 'buddynext_appeal_submitted', $user_id, $insert_id, 'suspension', $suspension_id );

		return $insert_id;
	}

	/**
	 * Update an appeal record with an admin decision.
	 *
	 * Decision must be 'approved' or 'denied'. Updates bn_appeals.status,
	 * admin_note, resolved_by, and resolved_at. Callers are responsible for
	 * capability checks before calling this method.
	 *
	 * @param int    $appeal_id    Appeal to resolve.
	 * @param string $decision     'approved' or 'denied'.
	 * @param string $admin_note   Optional admin note.
	 * @param int    $resolved_by  Admin user ID (0 = system).
	 * @return bool|WP_Error True on success or WP_Error on validation/DB failure.
	 */
	public function decide_appeal( int $appeal_id, string $decision, string $admin_note = '', int $resolved_by = 0 ): bool|WP_Error {
		// Consolidated: resolve_appeal() is the single appeal-resolution routine —
		// it carries the pending-status guard (a decided appeal cannot be flipped)
		// AND lifts the exact appealed suspension by id. This method is the
		// approve/deny entry point and simply delegates so both paths behave
		// identically. Parameter order differs: (appeal, actor, decision, note).
		return $this->resolve_appeal( $appeal_id, $resolved_by, $decision, $admin_note );
	}

	/**
	 * Lift a specific suspension row by its ID.
	 *
	 * Sets lifted_at/lifted_by on the suspension with the given ID when it is
	 * still active (not lifted, not expired) and fires the unsuspend hooks so search,
	 * gamification, and directory surfaces resync. Used by appeal approval to
	 * lift the exact suspension that was appealed.
	 *
	 * @param int $suspension_id Suspension row ID to lift.
	 * @param int $actor_id      Admin who lifted it (0 = system).
	 * @param int $user_id       Suspended user (for the unsuspend hooks).
	 * @return void
	 */
	private function lift_suspension_by_id( int $suspension_id, int $actor_id, int $user_id ): void {
		if ( $suspension_id <= 0 ) {
			return;
		}

		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$lifted               = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->prefix}bn_user_suspensions
				 SET lifted_at = %s, lifted_by = %d
				 WHERE id = %d AND lifted_at IS NULL
				   AND (expires_at IS NULL OR expires_at > UTC_TIMESTAMP())",
				current_time( 'mysql', true ),
				$actor_id > 0 ? $actor_id : 0,
				$suspension_id
			)
		);
		self::$suspended_memo = array(); // A suspension changed: forget the per-request answers.
		self::$hides_memo     = array();
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		if ( $lifted && $user_id > 0 ) {
			/**
			 * Fires after a user suspension is lifted.
			 *
			 * @param int $user_id  Unsuspended user.
			 * @param int $actor_id Admin who lifted the suspension.
			 */
			do_action( 'buddynext_member_unsuspended', $user_id, $actor_id );
			do_action( 'buddynext_user_unsuspended', $user_id );

			( new ModerationLogService() )->log(
				$actor_id,
				'unsuspend_user',
				array( 'target_user_id' => $user_id )
			);
		}
	}

	// ── Spec-named aliases ────────────────────────────────────────────────────

	/**
	 * Spec alias: issue a strike against a user.
	 *
	 * Delegates to issue_strike() — included so callers can use the spec
	 * method name `strike()`. Parameter order matches issue_strike()
	 * ($user_id, $actor_id) so the alias can't silently swap the two when called
	 * positionally.
	 *
	 * @param int    $user_id  User receiving the strike.
	 * @param int    $actor_id Admin issuing the strike.
	 * @param string $reason   Reason for the strike.
	 * @return int|WP_Error Strike ID or WP_Error.
	 */
	public function strike( int $user_id, int $actor_id, string $reason = '' ): int|WP_Error {
		return $this->issue_strike( $user_id, $actor_id, $reason );
	}

	/**
	 * Deprecated spec alias: remove the shadow-ban from a user.
	 *
	 * Delegates to unshadow_ban() (not the actor-less remove_shadow_ban) so the
	 * acting moderator is carried into the buddynext_user_shadow_ban_removed hook
	 * — otherwise $actor_id was accepted and silently dropped, leaving no audit
	 * trail of who lifted the shadow-ban.
	 *
	 * @deprecated 1.3.1 Use ModerationService::unshadow_ban( $user_id, $actor_id ).
	 * @param int $actor_id Moderator performing the action.
	 * @param int $user_id  User to unshadow-ban.
	 * @return bool True on success.
	 */
	public function shadow_unban( int $actor_id, int $user_id ): bool {
		_deprecated_function( __METHOD__, '1.3.1', 'ModerationService::unshadow_ban()' );
		if ( $user_id <= 0 ) {
			return false;
		}

		return ! is_wp_error( $this->unshadow_ban( $user_id, $actor_id ) );
	}

	/**
	 * Return the moderation-queue summary counters in one pass.
	 *
	 * Replaces the in-template stats SQL: pending reports (raw rows), reports
	 * resolved/dismissed today, all-time report total, currently-suspended
	 * accounts (active, un-lifted, un-expired suspensions — the same predicate
	 * as is_suspended()), and the urgent count (distinct content groups with 3+
	 * reports).
	 *
	 * @deprecated 1.3.1 No caller is left.
	 *
	 * @return array{pending:int, resolved_today:int, total_all_time:int, suspended:int, urgent:int}
	 */
	public function queue_stats(): array {
		_deprecated_function( __METHOD__, '1.3.1' );
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$stats = $wpdb->get_row(
			"SELECT
				SUM( CASE WHEN status = 'pending' THEN 1 ELSE 0 END ) AS pending,
				SUM( CASE WHEN status IN ('dismissed','resolved') AND DATE(resolved_at) = UTC_DATE() THEN 1 ELSE 0 END ) AS resolved_today,
				COUNT(*) AS total_all_time
			 FROM {$wpdb->prefix}bn_reports",
			ARRAY_A
		);

		// Currently-suspended accounts: active, un-lifted, un-expired suspensions.
		// Mirrors is_suspended()'s predicate so the tile matches per-user state.
		$suspended = (int) $wpdb->get_var(
			"SELECT COUNT(DISTINCT user_id) FROM {$wpdb->prefix}bn_user_suspensions
				WHERE lifted_at IS NULL
				  AND (expires_at IS NULL OR expires_at > UTC_TIMESTAMP())"
		);

		$urgent = (int) $wpdb->get_var(
			"SELECT COUNT(*) FROM (
				SELECT 1 FROM {$wpdb->prefix}bn_reports
				WHERE status IN ('pending','escalated')
				GROUP BY object_type, object_id
				HAVING COUNT(*) >= 3
			 ) AS urgent_groups"
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return array(
			'pending'        => (int) ( $stats['pending'] ?? 0 ),
			'resolved_today' => (int) ( $stats['resolved_today'] ?? 0 ),
			'total_all_time' => (int) ( $stats['total_all_time'] ?? 0 ),
			'suspended'      => $suspended,
			'urgent'         => $urgent,
		);
	}

	/**
	 * Count open (pending + escalated) reports scoped to a single space.
	 *
	 * Counts distinct reported-content groups, matching how the queue lists
	 * them, so the badge agrees with the list length. Powers the per-space
	 * moderation badge on the space home/moderation surfaces.
	 *
	 * @param int $space_id Space ID.
	 * @return int
	 */
	public function count_open_reports_for_space( int $space_id ): int {
		if ( $space_id <= 0 ) {
			return 0;
		}

		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM (
					SELECT 1 FROM {$wpdb->prefix}bn_reports
					WHERE status IN ('pending','escalated') AND space_id = %d
					GROUP BY object_type, object_id
				 ) AS open_groups",
				$space_id
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Open reports across MANY spaces, in one query.
	 *
	 * The batched sibling of `count_open_reports_for_space()` above. An owner
	 * dashboard showing several spaces had to call the singular one per space,
	 * which is an N+1 that grows with exactly the owners who have the most to
	 * moderate.
	 *
	 * Counts DISTINCT reported OBJECTS, not report rows - the same `GROUP BY
	 * object_type, object_id` the singular version uses. Five members reporting one
	 * post is one thing to look at, not five, and a dashboard that says five sends
	 * a moderator looking for four things that do not exist.
	 *
	 * @since 1.1.6
	 *
	 * @param array<int,int> $space_ids Spaces to count across.
	 * @return int Distinct open reported objects, 0 when the list is empty.
	 */
	public function count_open_reports_for_spaces( array $space_ids ): int {
		$space_ids = array_values( array_unique( array_filter( array_map( 'absint', $space_ids ) ) ) );

		if ( empty( $space_ids ) ) {
			return 0;
		}

		global $wpdb;

		$placeholders = implode( ',', array_fill( 0, count( $space_ids ), '%d' ) );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM (
					SELECT 1 FROM {$wpdb->prefix}bn_reports
					WHERE status IN ('pending','escalated') AND space_id IN ($placeholders)
					GROUP BY object_type, object_id
				 ) AS open_groups",
				$space_ids
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
	}

	/**
	 * Count all open (pending + escalated) reports across the site, counted as
	 * distinct reported-content groups (the queue's unit).
	 *
	 * @return int
	 */
	public function count_open_reports(): int {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return (int) $wpdb->get_var(
			"SELECT COUNT(*) FROM (
				SELECT 1 FROM {$wpdb->prefix}bn_reports
				WHERE status IN ('pending','escalated')
				GROUP BY object_type, object_id
			 ) AS open_groups"
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Count urgent open reports — distinct reported-content groups carrying 3 or
	 * more open (pending + escalated) reports. The same threshold the queue's
	 * urgency filter uses.
	 *
	 * @return int
	 */
	public function count_urgent_reports(): int {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return (int) $wpdb->get_var(
			"SELECT COUNT(*) FROM (
				SELECT 1 FROM {$wpdb->prefix}bn_reports
				WHERE status IN ('pending','escalated')
				GROUP BY object_type, object_id
				HAVING COUNT(*) >= 3
			 ) AS urgent_groups"
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}
}
