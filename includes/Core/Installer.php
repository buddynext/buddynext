<?php // phpcs:disable WordPress.Files.FileName.NotHyphenatedLowercase,WordPress.Files.FileName.InvalidClassFileName -- PSR-4 naming used throughout this plugin.
/**
 * Database installer.
 *
 * Creates all bn_* tables on activation via dbDelta(). Safe to run on every
 * activation — dbDelta skips tables that already exist with the correct schema.
 *
 * @package BuddyNext\Core
 */

declare( strict_types=1 );

namespace BuddyNext\Core;

/**
 * Handles database table creation and upgrades.
 */
class Installer {

	/**
	 * Every table this plugin owns, unprefixed. The authoritative list.
	 *
	 * `uninstall.php` drops exactly these and nothing else. It used to discover
	 * tables with `SHOW TABLES LIKE '{prefix}bn_%'`, which is not the same set:
	 * BuddyNext Pro also names its 18 tables `bn_*` (bn_invoices, bn_subscriptions,
	 * bn_membership_tiers …), so deleting Free destroyed Pro's financial records on
	 * every site running both. A plugin may only delete what it owns — see
	 * DATA-LIFECYCLE.md.
	 *
	 * Keep this in step with install_schema(): a table created there but missing
	 * here leaks on uninstall. InstallerOwnedTablesTest asserts the two agree.
	 *
	 * @var string[]
	 */
	/**
	 * User-meta keys BuddyNext must NEVER delete on uninstall — Pro owns them.
	 *
	 * The same lesson as OWNED_TABLES, one layer down. Pro prefixes its user meta
	 * `bn_` too, so Free's uninstall used to run
	 * `DELETE FROM wp_usermeta WHERE meta_key LIKE 'bn\_%'` and take Pro's rows with
	 * it — under a comment asserting "Pro writes no user meta under either prefix",
	 * which was simply false. Deleting the FREE plugin therefore destroyed, on a site
	 * where Pro was still installed and running:
	 *
	 *   - `bn_ability_*`          the member's PAID entitlement grants; and
	 *   - `bn_email_unsubscribed_*` / `bn_email_suppressed`  the member's email OPT-OUT.
	 *
	 * The second is the serious one. An opt-out is a record of consent withdrawn:
	 * deleting it does not merely lose data, it silently re-subscribes a member who
	 * explicitly unsubscribed, and the next broadcast mails them. That is a
	 * compliance failure, not an inconvenience.
	 *
	 * Entries are matched as PREFIXES, so a namespace covers its dynamic keys
	 * (`bn_ability_tier_supporter`, `bn_push_pref_bn.new_follower`, …).
	 *
	 * `bn_ability_` is deliberately listed even though Free writes it too
	 * (AccessWebhookController grants abilities from an outbound webhook): Free and
	 * Pro grants are indistinguishable once stored, and leaving a stale grant behind
	 * is strictly better than revoking access somebody paid for. Residue is
	 * recoverable; a destroyed entitlement is not.
	 *
	 * InstallerOwnedTablesTest asserts this list still covers every `bn_*` user-meta
	 * key Pro writes — a gate that reads BOTH repos, because a gate that only ever
	 * scans one repo is the root cause this whole class of bug keeps coming from.
	 *
	 * @var string[]
	 */
	public const PRO_OWNED_USER_META = array(
		'bn_ability_',              // Paid entitlement grants (Stripe/PayPal → SubscriptionService).
		'bn_push_pref_',            // Per-type push preferences (Pro PushPrefService).
		'bn_email_unsubscribed_',   // Broadcast/sequence/campaign opt-outs (Pro BroadcastUnsubscribe).
		'bn_email_suppressed',      // Hard suppression list (Pro BroadcastUnsubscribe).
	);

	/**
	 * Memoised result of the owned-table presence check.
	 *
	 * Null until asked. A class property rather than a function static so
	 * flush_schema_check() can clear it after the installer creates tables.
	 *
	 * @var bool|null
	 */
	private static ?bool $schema_check_result = null;

	/**
	 * Per-table DB errors from the most recent dbDelta pass, keyed by table.
	 *
	 * Populated by install_schema() and read by run(), which refuses to stamp the
	 * schema version while it is non-empty.
	 *
	 * @var array<string,string>
	 */
	private static array $last_schema_errors = array();

	/**
	 * Option recording a schema the server could not create.
	 *
	 * Holds the missing tables, the DB errors behind them, and when it was last
	 * attempted. Absent on a healthy site.
	 *
	 * @var string
	 */
	public const SCHEMA_FAILURE_OPTION = 'buddynext_schema_failure';

	/**
	 * Slug of the starter space seed_default_space() creates on a fresh install.
	 *
	 * The Get Started checklist does not count it as the owner's first space.
	 */
	public const SEEDED_SPACE_SLUG = 'open-discussion';

	/**
	 * Holds the schema version a site was on while its data migrations are still owed.
	 *
	 * @var string
	 */
	private const PENDING_MIGRATIONS_OPTION = 'buddynext_pending_migrations';

	/**
	 * Background action that runs the data migrations after a schema upgrade.
	 *
	 * @var string
	 */
	public const FINISH_UPGRADE_HOOK = 'buddynext_finish_upgrade';

	/**
	 * Rows one uninstall DELETE removes (uninstall.php).
	 *
	 * @since 1.3.0
	 */
	public const UNINSTALL_BATCH = 2000;

	public const OWNED_TABLES = array(
		'bn_appeals',
		'bn_blocks',
		'bn_bookmarks',
		'bn_comments',
		'bn_connections',
		'bn_email_log',
		'bn_email_templates',
		'bn_follows',
		'bn_hashtag_follows',
		'bn_hashtags',
		'bn_invites',
		'bn_member_type_assignments',
		'bn_member_types',
		'bn_mod_log',
		'bn_notification_prefs',
		'bn_notifications',
		'bn_outbound_webhook_log',
		'bn_outbound_webhooks',
		'bn_poll_options',
		'bn_poll_votes',
		'bn_post_hashtags',
		'bn_post_media',
		'bn_posts',
		'bn_presence',
		'bn_profile_fields',
		'bn_profile_groups',
		'bn_profile_values',
		'bn_rate_limits',
		'bn_reactions',
		'bn_reports',
		'bn_search_index',
		'bn_shares',
		'bn_space_bans',
		'bn_space_categories',
		'bn_space_members',
		'bn_space_meta',
		'bn_spaces',
		'bn_user_strikes',
		'bn_user_suspensions',
		'bn_verify_tokens',
		'bn_webhook_log',
	);

	/**
	 * Tables Free created in an earlier version and no longer creates.
	 *
	 * We still own them, so uninstall still drops them — otherwise a table left on
	 * every install that ever ran the older version would survive a delete forever.
	 * Retiring a table means removing it from install_schema() AND listing it here;
	 * dropping it from the code alone only stops NEW installs from getting it.
	 *
	 * bn_feed_items — dead fan-out table, removed from the schema in 85b20825.
	 * bn_activity_log — never written; the community admin's Recent actions now
	 *                   reads the moderation log (bn_mod_log).
	 *
	 * @var string[]
	 */
	public const LEGACY_TABLES = array(
		'bn_feed_items',
		'bn_activity_log',
	);

	/**
	 * The options pointing at the hub backing pages (published WP pages that
	 * carry a [buddynext_*] shortcode), one per hub with backing_page === true in
	 * CoreHubs. delete_hub_pages() removes these pages on an opt-in full-wipe
	 * uninstall. Hardcoded rather than derived from HubRegistry because uninstall
	 * loads this class file alone, without the autoloader that would boot the
	 * registry; HubPageOptionsDriftTest keeps the two in lockstep.
	 *
	 * @var string[]
	 */
	public const HUB_PAGE_OPTIONS = array(
		'buddynext_page_activity',
		'buddynext_page_people',
		'buddynext_page_spaces',
		'buddynext_page_messages',
		'buddynext_page_notifications',
		'buddynext_page_auth',
	);

	/**
	 * Recommended PHP memory floor, in MB. The full family (BuddyNext + Pro +
	 * WPMediaVerse + the integrations) can exhaust PHP's 128M default and fatal;
	 * the Site Health memory test recommends at least this much, and the readme /
	 * docs state the same figure.
	 *
	 * @var int
	 */
	public const MEMORY_FLOOR_MB = 512;

	/**
	 * Filename for the mu-plugin that provides front-end plugin isolation.
	 */
	private const MU_PLUGIN_SLUG = 'buddynext-isolation.php';

	/**
	 * Option holding the md5 of the last-written isolation mu-plugin source, so
	 * maybe_refresh_mu_plugin() can detect drift without reading the file.
	 */
	private const MU_PLUGIN_SIG_OPTION = 'buddynext_mu_plugin_sig';

	/**
	 * Database schema revision. BUMP THIS whenever the schema changes (new table,
	 * new/changed column) so existing installs run the migration on the next
	 * admin load without needing a deactivate/reactivate. Tracked separately from
	 * the (release-locked) plugin version in the buddynext_schema_version option.
	 *
	 * 2 — added bn_invites.space_id (space-linked email invitations).
	 * 3 — seed moderation email templates bn.unsuspension_confirmation +
	 *     bn.new_report (back-fills existing installs via the idempotent
	 *     INSERT IGNORE seeder; no schema change).
	 * 4 — added bn_space_categories.color / text_color / icon_svg / show_in_dir
	 *     for parity with bn_member_types (unified taxonomy editor). Applied to
	 *     existing installs via the idempotent column ALTER in maybe_alter_tables().
	 * 6 — cron-minimisation pass: unschedule buddynext_publish_scheduled (1 min,
	 *     now owned by Pro ScheduledPostsService), buddynext_trending_hashtags
	 *     (30 min, now lazy transient in HashtagService::get_trending), recurring
	 *     buddynext_webhook_retry (5 min, now reactive single-event in
	 *     OutboundWebhookService); migrate buddynext_recount_stats from
	 *     buddynext_5min to 'daily'. No schema change — migration is cron only.
	 * 7 — added bn_presence (indexed integer presence timestamp) to replace the
	 *     non-sargable CAST(meta_value) usermeta scans. Existing bn_last_active
	 *     meta is back-filled once via maybe_backfill_presence(); the writer keeps
	 *     dual-writing meta during the transition so readers can switch safely.
	 * 8 — autoload hygiene: flip the historically-autoloaded per-space settings
	 *     (bn_space_*) and the custom-CSS blob to autoload=off via
	 *     maybe_fix_autoload() so they stop loading on every request as the
	 *     community grows. No schema change.
	 * 10 — converge the legacy buddynext_jetonomy_feed_sync option into the unified
	 *      per-integration key buddynext_integration_jetonomy_feed: carry an explicit
	 *      opt-out ('0') over, then delete the legacy option. The Integration Display
	 *      admin tab now owns the toggle. No schema change.
	 * 11 — Spaces foundation. (a) Added KEY parent (parent_id) on bn_spaces and KEY
	 *      space_status (space_id, status, joined_at) on bn_space_members so sub-space
	 *      lookups and space-roster pagination stay index-backed at 50k members/space
	 *      (no filesort or full scan) — applied to existing installs via the idempotent
	 *      ADD KEY in maybe_alter_tables(), fresh installs inline in CREATE TABLE.
	 *      (b) Added the bn_space_meta table (WP-meta-shaped: meta_id, bn_space_id)
	 *      as the per-space metadata substrate behind the native metadata API. Pro
	 *      shipped this table first with a bespoke ( id, space_id ) schema, so
	 *      maybe_reshape_space_meta() converges any pre-existing table to canonical
	 *      (copying space_id -> bn_space_id) BEFORE dbDelta runs; fresh installs get
	 *      the canonical table inline. Free now owns the table; Pro reads it via the
	 *      *_space_meta() API.
	 * 12 — Directory ordering at scale. Added KEY dir_popular (parent_id, member_count)
	 *      and KEY dir_name (parent_id, name) on bn_spaces so the roots directory's
	 *      two dominant sorts (popularity + alphabetical) are index-backed backward/
	 *      forward scans instead of a filesort on every load — fatal at 20-30k
	 *      member-created spaces per site. Existing installs via the idempotent ADD
	 *      KEY loop; fresh installs inline in CREATE TABLE.
	 * 13 — Added KEY dir_recent (parent_id, created_at) on bn_spaces so the "Newest"
	 *      directory sort is also index-backed (no filesort) at scale. created_at is
	 *      immutable after insert, so the index is write-once — no ongoing maintenance.
	 * 14 — Retired the 'file' profile-field type (a mislabelled URL field with no real
	 *      uploader; avatar + cover + the Media tab already cover member uploads). Any
	 *      existing field is converged to 'url' via maybe_migrate_file_fields() — it
	 *      already behaved as a URL field (the sanitiser aliased file -> url), so stored
	 *      values are preserved. No schema change.
	 * 16 — Interests/personalization foundation (Phase 0). (a) Added
	 *      bn_profile_fields.is_system so load-bearing fields (bio, headline,
	 *      location — search index, directory cards/filter, hero) are protected
	 *      from deletion; seeded via seed_system_profile_fields() (idempotent,
	 *      runs inside run()). (b) Added KEY field_value (field_id, value(20))
	 *      on bn_profile_values — the people-matching index for category-valued
	 *      fields ("members with category N" = exact (field_id, value) lookup).
	 *      Existing installs get both via the guarded ALTERs in
	 *      maybe_alter_tables(); fresh installs inline in CREATE TABLE.
	 *      (c) Converged the legacy 'checkbox' profile-field type to 'boolean'
	 *      via maybe_migrate_checkbox_fields() — 'checkbox' was never in the
	 *      FieldType registry (it degraded to a text input on the edit form);
	 *      'boolean' is the registered equivalent and stores the same '1'/'0'
	 *      values, so member data is preserved.
	 * 18 — Profile-field freedom pass (profile-field-system-governance.md §4.1 + G1).
	 *      (a) Ungated the preset groups: social_links, work_experience and education
	 *      drop group-level is_system (seeder change + an idempotent convergence
	 *      UPDATE inside seed_default_profile_groups_and_fields() for existing
	 *      installs) so owners can prune sections that do not fit their niche —
	 *      display templates already self-hide when a group is gone. Only
	 *      basic_info and interests remain system groups (basic_info carries the
	 *      code-consumed spine fields; interests feeds the suggestion engines).
	 *      Skills is NOT a system group — it is a niche section a book club or a
	 *      photography community has no use for, and SetupChecklist lists it with
	 *      the other prunable groups. The search facet degrades to empty when it is
	 *      gone, which is the correct behaviour for an optional section.
	 *      (b) Added bn_profile_fields.description + placeholder (help text under the
	 *      label, placeholder inside the input) so owners can hint every custom
	 *      field — guarded ALTERs for existing installs, inline in CREATE TABLE for
	 *      fresh ones. (c) G7: converged the wizard-preset pseudo-types
	 *      (social->url, toggle->boolean, daterange->text) via
	 *      maybe_migrate_wizard_preset_types() — none of them ever existed in the
	 *      FieldType registry, so they all degraded to bare text inputs. The wizard
	 *      preset library now declares registry types only, with field keys
	 *      converged to the Installer seed (one canonical schema from either
	 *      provisioning path).
	 *
	 * v28: THE BUMP ITSELF IS THE FIX.
	 *
	 *      maybe_upgrade() returns early when the stored option already equals this constant, so
	 *      the constant IS the switch that lets any schema change reach a site that UPDATES rather
	 *      than installs fresh. It sat at 27 for 142 commits, which means every schema change
	 *      merged into 1.0.8 shipped only to new installs and was dead on every existing site:
	 *      the wp-admin Spaces indexes (admin_type / admin_recent / admin_active), the
	 *      bn_reports.reason ENUM -> VARCHAR widening, the 100k-scale perf indexes, and the
	 *      members-tier search column added alongside this bump. All fixed in code. None of them
	 *      present in a single upgraded database.
	 *
	 *      Two lessons worth leaving here, because both were invisible:
	 *
	 *      1. A schema change without a version bump is not a schema change. It is a comment.
	 *      2. `KEY purge (...)` — renamed in this same commit — is a MySQL RESERVED WORD.
	 *         Unquoted it is a syntax error that fails the ENTIRE CREATE TABLE, not just the
	 *         index, and dbDelta reports "Created table" while swallowing it. So bn_notifications
	 *         and bn_email_log could silently fail to exist, and nothing reached any log. The two
	 *         defects had to be fixed together: bumping the version re-runs the schema, and
	 *         re-running a schema whose CREATE is a syntax error just fails again, quietly.
	 *
	 * v29: retire the bn.connection_declined notification type. It was never created by
	 *      anything — no listener hooks buddynext_connection_declined — but it shipped a
	 *      member preference toggle, a seeded email template and an Email Editor entry.
	 *      Clears the seeded template row and any saved preference rows.
	 *
	 * v35: bn_reports gains KEY object_reported (object_type, object_id, created_at) so the
	 *      per-object report list (get_reports_for_object) is a range scan instead of a
	 *      filesort at report-storm scale. Paired with a (created_at, id) total order in that
	 *      query — created_at alone is not unique, so OFFSET paging over same-second reports
	 *      overlapped pages until the PK tie-break was added. dbDelta ALTER-adds the KEY on
	 *      upgrade; no data migration.
	 * v41: bn_webhook_log gains signature CHAR(64) + KEY signature. The access webhook now
	 *      signs "{timestamp}.{body}" and refuses a signature it has already seen inside the
	 *      tolerance window, so a captured grant_ability request cannot be replayed to renew a
	 *      membership forever. Additive; legacy rows keep NULL.
	 * v43: bn_profile_fields gains show_in_header TINYINT(1). The profile hero's meta row is
	 *      data-driven from this flag (in sort_order) instead of a hardcoded key list, so an
	 *      owner controls which fields the header shows. maybe_alter_tables ADD-COLUMNs it on
	 *      upgrade; converge_seeded_field_flags seeds it on the existing location + website
	 *      rows (by field_key) so an upgraded site's header is unchanged.
	 * v47: recolour the two seeded member-type badges. No schema change - a data repair.
	 *      `staff` shipped #5b21b6 (deep violet, the purple/pink family the design tokens
	 *      exclude by name) and `contributor` shipped #0073aa (Appearance::DEFAULT_BRAND,
	 *      the "not branded" sentinel). The seed is fixed for new installs; this fixes the
	 *      ones already out there. OWNER DECISION 2026-08-30: rewrite these two rows
	 *      unconditionally, INCLUDING where an owner has chosen their own colour. The
	 *      safer option (only rewrite rows still holding the exact seeded value) was
	 *      offered and declined in favour of guaranteed consistency.
	 * v46: unwrap location-shaped values stranded on text-like fields. No schema change - a
	 *      data repair. ProfileService::update_field() over REST used to change a field's
	 *      type WITHOUT calling convert_field_values(), so a location field downgraded back
	 *      to text kept its {address,lat,lng} JSON. The REST path now converts, which stops
	 *      new cases and heals none of the existing ones: every member on an affected site
	 *      still reads a raw JSON blob under their name on the hero, the About panel, and
	 *      the directory card. See maybe_repair_stranded_location_values().
	 * v48: bn_comments gains media_id BIGINT UNSIGNED DEFAULT NULL. NULL = a post-level
	 *      comment (all existing rows are correct as NULL, no backfill). Non-NULL = a
	 *      lightbox comment made on that specific media item, mirrored into the post
	 *      thread by WPMediaVerseBridge::sync_lightbox_comment() so the feed can render
	 *      "on photo N of M" attribution. dbDelta ADD-COLUMNs it on upgrade; additive.
	 * v49: covers TWO column additions that shipped earlier on the 1.2.0 branch WITHOUT
	 *      bumping this constant, so maybe_upgrade() early-returned and the dbDelta never
	 *      ran on updated (vs reactivated) sites — Unknown-column fatals on every post and
	 *      email send (release blocker, RFT pass 2026-09-09):
	 *        - bn_posts.members_only TINYINT(1) (the members-only gate, PostService writes it)
	 *        - bn_email_log.status VARCHAR(10) + error TEXT + KEY status_window (delivery
	 *          status + failure reason, EmailSender writes them)
	 *      Bumping to 49 makes maybe_upgrade() run the dbDelta (which ADD-COLUMNs both,
	 *      additive, no backfill) AND the cron/nudge migration that was stranded behind the
	 *      same early return. schema_intact() now also compares columns so a future column
	 *      added without a bump is caught here instead of in production.
	 *
	 *  50: Added a bn_onboarding_nudges queue table + recurring sweep for onboarding
	 *      nudges (card 10264295353). Superseded by 51 before any release — see below.
	 *
	 *  51: Reverted the 50 queue table. It reimplemented a slice of Action Scheduler,
	 *      which BuddyNext already bundles and depends on, so onboarding nudges now
	 *      schedule two per-user Action Scheduler single actions at registration
	 *      (OnboardingListener::enqueue_nudges) instead. The bump runs
	 *      CronScheduler::run_cron_migration(), which clears the retired recurring
	 *      sweep action and drops the now-unused table on any install that ran 50.
	 *      No new table is created here; the dbDelta pass is a no-op beyond the drop.
	 *
	 *  52: Scale sweep (card 10284805802). Adds bn_space_members KEY
	 *      user_status_joined (user_id, status, joined_at) so the "my spaces" reads
	 *      (spaces_for_user / membership_rows: WHERE user_id + status='active' ORDER
	 *      BY joined_at DESC) satisfy the sort from the index instead of filesorting
	 *      every active membership. dbDelta ADDs the KEY (the existing user_status is
	 *      its strict prefix and stays; dropping it would need a non-dbDelta ALTER).
	 *
	 *  53: Adds bn_mod_log KEY action_time (action, created_at) — the space
	 *      Moderation tab's action-type dropdown drives WHERE action = %s ORDER BY
	 *      created_at on a never-pruned table, previously an unindexed scan +
	 *      filesort (card 10264294456). dbDelta ADDs the KEY.
	 *
	 *  54: Adds bn_notifications KEY object_ref (object_type, object_id) — every
	 *      notification cleanup path (space/post/comment delete cascade + the daily
	 *      orphan sweep) filters on that column pair, previously a full table scan
	 *      per delete, run inside the delete transaction holding gap locks (cards
	 *      10264293036 / 10264292876). dbDelta ADDs the KEY.
	 *
	 *  55: Adds bn_mod_log KEY space_action_time (space_id, action, created_at) —
	 *      the space Moderation tab reads WHERE space_id = %d AND action = %s ORDER
	 *      BY created_at DESC, which the space (space_id) / action_time (action,…)
	 *      single-column keys could not satisfy without a filesort (card
	 *      10264294456). Also adds bn_poll_options UNIQUE KEY post_option
	 *      (post_id, id) so a poll option can never be double-counted / mis-attributed
	 *      across posts (card 10264292330). dbDelta ADDs both keys.
	 *  56: data purge only (no schema change) — drop bn_reactions rows whose target
	 *      object was hard-deleted, so orphaned reactions stop inflating counts
	 *      (card 10264292715). Runs maybe_purge_orphan_reactions() on upgrade.
	 *  58: bn_comments gains is_hidden TINYINT(1) NOT NULL DEFAULT 0 — the reversible
	 *      "Under review" state a reported comment enters at the auto-hide threshold,
	 *      the comment mirror of a post's status='under_review' (card 10312729096).
	 *      Distinct from is_deleted (moderator takedown): a hidden comment is dropped
	 *      for other members and excluded from the post's comment_count, but still
	 *      shown (labelled) to its author and to moderators, and comes back when the
	 *      reports are cleared. reply_lookup gains is_hidden so a parent's replies
	 *      filter on it. dbDelta ADD-COLUMNs it on upgrade; additive, all existing
	 *      rows correct as 0 (visible), no backfill.
	 *  59: bn_spaces.dir_name widened from the (parent_id, name(150)) PREFIX to the
	 *      full (parent_id, name, id). A prefix index cannot satisfy ORDER BY name, so
	 *      the A-Z directory sort filesorted at scale while the numeric sorts did not
	 *      (card 10312614032). dbDelta cannot alter an existing index, so
	 *      maybe_widen_indexes() drops and recreates it on upgrade; read-only index
	 *      change, no data touched.
	 *  60: the four bn_spaces directory-sort indexes (dir_popular / dir_name /
	 *      dir_recent / dir_active) re-led on is_archived instead of parent_id. The
	 *      directory query the wire actually issues filters on is_archived = 0 (+ a type
	 *      negation) and only ADDS parent_id IS NULL for the roots-only default; the
	 *      Include-sub-spaces view drops parent_id entirely, which a parent_id-led index
	 *      cannot serve, so it filesorted every sort at scale, and roots Newest filesorted
	 *      too. Leading on the is_archived equality (present in both shapes), then the
	 *      order column + id, lets ONE index set serve both views filesort-free — a space
	 *      and a sub-space are the same object (card 10312614032). maybe_widen_indexes()
	 *      recreates them on upgrade; read-only index change, no data touched.
	 *  61: delete bn_space_meta rows holding a serialized WP_Error. Before 1.2.1 a
	 *      space field's register_meta sanitize_callback returned the WP_Error for an
	 *      invalid value and WordPress stored the object; every reader that cast it to
	 *      string then fataled (card 10335421251). 1.2.1 fixed the write; this removes
	 *      the rows already written, so no reader needs its own guard.
	 *  63: bn_post_media (post_id, media_id) indexes bn_posts.media_ids. A media
	 *      trash / restore / delete used to find its posts with JSON_CONTAINS over
	 *      every post, a full scan run once per status (card 10344434252). The
	 *      upgrade backfills it from existing posts; new writes go through
	 *      PostService::index_media().
	 *  64: seed the bn.media_commented email template (BuddyNext now sends the
	 *      media-comment notification itself, card 10344509261). run() seeds it on
	 *      upgrade; no data touched.
	 *  65: recount hashtag post_count. Deleting a post never lowered its tags'
	 *      counts (card 10369496615), so a tag whose posts were all deleted kept
	 *      "Posts 15" over an empty page. The upgrade's hashtag re-sync now ends with
	 *      a chained recount of every tag showing a count (HashtagListener::
	 *      recount_batch, 200 per batch). Counts only; no table change.
	 *  66: bn_spaces.name VARCHAR(255) -> VARCHAR(100). The dir_name index
	 *      (is_archived, name, id) was 1029 bytes on utf8mb4, over MyISAM's 1000-byte
	 *      key limit and over the 767 bytes old-format InnoDB allows one column, so
	 *      the table was never created on such hosts and spaces could not be made
	 *      (card 10384673862). 100 characters is the cap the space form has always
	 *      enforced; the full column stays indexed, so A-Z sort stays filesort-free.
	 *  69: drop bn_search_index rows whose member, post or space no longer exists
	 *      (card 10415529534). Data only; no table change.
	 *  70: move the retired Spaces-tab "Who can create spaces" option into the
	 *      Roles & Capabilities override for buddynext-spaces/create, then delete
	 *      it (card 10441139540). Data only; no table change.
	 *  71: bn_space_categories.level - where a category may be used: main
	 *      spaces, subspaces or both (default both, so existing sites see no
	 *      change). GitHub #199.
	 *  72: repair Jetonomy discussion links saved on feed cards with their
	 *      non-ASCII slug encoded twice (%f0 stored as %25f0), which opened
	 *      "Topic not found". Data only; no table change.
	 *  73: bn_notifications.in_app - 0 on a row kept only for email, push and the
	 *      digests of a member with In-app off, so the bell leaves it out.
	 *      dbDelta ADDs the column; existing rows default to 1.
	 *  74: the never-verified cleanup now reads a new marker only BuddyNext's own
	 *      sign-up sets, so the old buddynext_verify_pending rows are removed.
	 *      Housekeeping: nothing reads them. Data only; no table change.
	 *  75: bn_profile_fields.width (auto|half|full, default auto = the old
	 *      by-type layout) and bn_profile_groups.intro (optional text shown above
	 *      a group's fields on the edit and sign-up forms). dbDelta ADDs both;
	 *      existing sites render exactly as before. GitHub #217.
	 *  76: KEY space_type_feed (space_id, type, status, created_at) on bn_posts, so
	 *      one type of a space's cards (its articles) pages and moves without a
	 *      filesort or a scan of the space's whole feed. Existing installs via the
	 *      idempotent ADD KEY in maybe_alter_tables(); read-only, no data touched.
	 *  77: article cover and thumbnail crops (1.3.0). 78: duplicate pending jobs
	 *      cleared (1.3.0). Both data only.
	 *  79: the 1.3.1 data steps. Open reports on posts and comments already removed
	 *      are resolved once as the system (card 10556665592); replies orphaned by
	 *      earlier member deletes move to the top level and dead member-type slugs
	 *      leave Space auto-join filters (card 10570367781); default handles built
	 *      from an email username become name-based (card 10553074955). Data only; no table
	 *      change. Every 1.3.1 upgrade step gates on 79.
	 *  80: bn_profile_fields.is_active (default 1). An owner can turn any field Off,
	 *      Core fields included: it leaves every member surface and its stored
	 *      values stay (card 10335979674). dbDelta ADDs it; existing sites unchanged.
	 *      Also one ENUM value appended last ('members', signed-in members only) on
	 *      bn_search_index.visibility and bn_posts.privacy: dbDelta widens each in place
	 *      (metadata-only), existing rows keep their value.
	 * 81 - bn_posts rows stored with an invalid privacy ('', ENUM index 0): event cards move to 'members',
	 *      every other one to 'private' (maybe_migrate_members_cards).
	 * 82 - post and comment text is stored exactly as typed. Rows saved before it went through wp_kses_post;
	 *      run() records the newest ids in the option buddynext_member_text_legacy and those rows are
	 *      converted on read by buddynext_member_text(). No row is rewritten; deleting the option
	 *      restores reading them as stored. No table change.
	 * 83 - discussion cards of a Jetonomy community that is closed to guests move to 'members'
	 *      (JetonomyBridge::sync_card_audience). No table change.
	 * 84 - the one-time media privacy repair runs once more: files of a members-only post were stored
	 *      as open as an ordinary post's. No table change.
	 * 85 - bn_spaces.type is text, not an ENUM of the three built-in types: a type added with
	 *      buddynext_space_types was stored as ''. dbDelta changes the column in place; values stay.
	 * 86 - sub-spaces saved more open than their parent are narrowed to the parent's level in the
	 *      background (SpaceService::narrow_subspaces), and the media privacy repair runs once more, now also over
	 *      document posts, unpublished posts and space drives. No table change.
	 * 87 - older reports of a photo, file or chat message get the Space they belong to, in the background
	 *      (ModerationService::fill_report_spaces). No table change.
	 */
	private const SCHEMA_VERSION = 87;

	/**
	 * Bump when a default in email_default_history() changes, so the upgrade moves
	 * unedited copies to the new wording.
	 * 7 (1.3.3): defaults are no longer stored; the step deletes every row that is only a default.
	 * 8 (1.3.3): and clears each default field of an edited row, so only the owner's own words are stored.
	 * 9 (1.3.3): and recognises the earlier wordings that had no history entry (the 24-hour verification email).
	 * 10 (1.3.3): and every wording any release seeded (bin/check-email-default-history.php): renamed and retired types too.
	 */
	private const EMAIL_DEFAULTS_VERSION = 10;

	/**
	 * Ids of the posts, comments and share notes the old save path wrote (see run()).
	 */
	public const LEGACY_TEXT_OPTION = 'buddynext_member_text_legacy';

	/**
	 * One-shot corrections of seeded field flags that have already been applied.
	 *
	 * Deliberately NOT the schema version. This runs once per stamp and then
	 * never again, so an owner's later choice sticks — tying it to
	 * SCHEMA_VERSION would re-impose our values on every release and make the
	 * admin's "Searchable" checkbox unable to hold a decision. Bump the stamp
	 * only to ship a NEW correction; see converge_seeded_field_flags().
	 *
	 * @var string
	 */
	private const FLAG_CONVERGENCE = '2026-09-repeater-system-fields';

	/**
	 * Option holding the last applied FLAG_CONVERGENCE stamp.
	 *
	 * @var string
	 */
	private const FLAG_CONVERGENCE_OPTION = 'buddynext_profile_flag_convergence';

	/**
	 * Whether every table this plugin owns is actually present.
	 *
	 * The version option alone is not evidence. `run()` stamps
	 * `buddynext_schema_version` unconditionally, AFTER an `install_schema()` that
	 * runs dbDelta with errors suppressed — so a failed creation still records
	 * success, and `maybe_upgrade()` then trusts that number forever. The observed
	 * end state is a site reporting schema 40 with zero `bn_*` tables, where posting
	 * returns HTTP 201 and writes nothing.
	 *
	 * The realistic causes are not "a new install" or "an upgrade" specifically —
	 * both are fine when dbDelta succeeds. They are: dbDelta failing silently on
	 * either path (permissions, max_allowed_packet, encoding, a restricted host), a
	 * database restore or clone that carried `wp_options` but not the `bn_*` tables,
	 * or a manual drop. What they share is that the option and reality disagree and
	 * nothing ever looks again.
	 *
	 * Checked against OWNED_TABLES rather than a hand-picked sentinel set, because
	 * that list is already guarded against drift by InstallerOwnedTablesTest — so
	 * this check cannot fall behind the schema the way a second list would.
	 *
	 * One indexed information_schema query, memoised per request: this runs on
	 * admin_init, and the answer cannot change within a request except when we are
	 * the ones changing it.
	 *
	 * @since 1.1.5
	 *
	 * @return bool True when every owned table exists.
	 */
	/**
	 * Register the Site Health test that reports a schema the server refused.
	 *
	 * Site Health because that is where a site owner and a support engineer already
	 * look, and where they can copy the detail into a ticket. The previous answer to
	 * "why is nothing saving" was a database dump.
	 *
	 * @return void
	 */
	public static function register_site_health(): void {
		add_filter(
			'site_status_tests',
			static function ( array $tests ): array {
				$tests['direct']['buddynext_schema'] = array(
					'label' => __( 'BuddyNext database tables', 'buddynext' ),
					'test'  => array( self::class, 'site_health_schema_test' ),
				);
				$tests['direct']['buddynext_memory'] = array(
					'label' => __( 'BuddyNext memory limit', 'buddynext' ),
					'test'  => array( self::class, 'site_health_memory_test' ),
				);

				return $tests;
			}
		);
	}

	/**
	 * Site Health: recommend at least MEMORY_FLOOR_MB of PHP memory.
	 *
	 * PHP's 128M default can fatal once the whole family is active, so this
	 * surfaces a "recommended" (not critical - WordPress itself runs below the
	 * floor) result when memory_limit is under it. An unlimited (-1) or
	 * unreadable limit is treated as sufficient rather than flagged.
	 *
	 * @return array<string,mixed>
	 */
	public static function site_health_memory_test(): array {
		$floor   = self::MEMORY_FLOOR_MB * MB_IN_BYTES;
		$current = wp_convert_hr_to_bytes( (string) ini_get( 'memory_limit' ) );
		$badge   = array(
			'label' => __( 'BuddyNext', 'buddynext' ),
			'color' => 'blue',
		);

		if ( $current <= 0 || $current >= $floor ) {
			return array(
				'label'       => __( 'BuddyNext has enough PHP memory', 'buddynext' ),
				'status'      => 'good',
				'badge'       => $badge,
				'description' => '<p>' . sprintf(
					/* translators: %d: recommended memory floor in MB. */
					esc_html__( 'PHP memory_limit is at or above the %d MB BuddyNext recommends with the full plugin family active.', 'buddynext' ),
					self::MEMORY_FLOOR_MB
				) . '</p>',
				'test'        => 'buddynext_memory',
			);
		}

		return array(
			'label'       => sprintf(
				/* translators: %d: recommended memory floor in MB. */
				__( 'BuddyNext recommends at least %d MB of PHP memory', 'buddynext' ),
				self::MEMORY_FLOOR_MB
			),
			'status'      => 'recommended',
			'badge'       => $badge,
			'description' => '<p>' . sprintf(
				/* translators: 1: current memory_limit (e.g. 128M), 2: recommended floor in MB. */
				esc_html__( 'PHP memory_limit is %1$s. With BuddyNext, its Pro layer and the media/integration plugins all active, a request can exhaust that and fail with a fatal error. Raise memory_limit to at least %2$d MB in php.ini or wp-config.php.', 'buddynext' ),
				(string) ini_get( 'memory_limit' ),
				self::MEMORY_FLOOR_MB
			) . '</p>',
			'test'        => 'buddynext_memory',
		);
	}

	/**
	 * The Site Health result: green when the schema is complete, critical when not.
	 *
	 * Names the missing tables and the database's own error, because those two
	 * together are what identify the cause - "index column size too large" and
	 * "bn_spaces" says row format, where either alone says very little.
	 *
	 * @return array<string,mixed>
	 */
	public static function site_health_schema_test(): array {
		$missing = self::missing_tables();

		if ( array() === $missing ) {
			return array(
				'label'       => __( 'BuddyNext database tables are all present', 'buddynext' ),
				'status'      => 'good',
				'badge'       => array(
					'label' => __( 'BuddyNext', 'buddynext' ),
					'color' => 'blue',
				),
				'description' => '<p>' . esc_html__( 'Every table BuddyNext needs exists.', 'buddynext' ) . '</p>',
				'test'        => 'buddynext_schema',
			);
		}

		$failure = get_option( self::SCHEMA_FAILURE_OPTION );
		$errors  = is_array( $failure ) && is_array( $failure['errors'] ?? null ) ? $failure['errors'] : array();

		$detail = '<p>' . sprintf(
			/* translators: 1: number of missing tables, 2: total expected. */
			esc_html__( '%1$d of %2$d BuddyNext tables are missing, so features that use them will appear to work and save nothing.', 'buddynext' ),
			count( $missing ),
			count( array_unique( self::OWNED_TABLES ) )
		) . '</p>';

		$detail .= '<p><code>' . esc_html( implode( '</code>, <code>', array_slice( $missing, 0, 20 ) ) ) . '</code></p>';

		if ( array() !== $errors ) {
			$detail .= '<p>' . esc_html__( 'The database reported:', 'buddynext' ) . '</p><ul>';

			foreach ( array_slice( $errors, 0, 5, true ) as $table => $error ) {
				$detail .= '<li><code>' . esc_html( (string) $table ) . '</code>: ' . esc_html( (string) $error ) . '</li>';
			}

			$detail .= '</ul>';
		}

		return array(
			'label'       => __( 'BuddyNext database tables are missing', 'buddynext' ),
			'status'      => 'critical',
			'badge'       => array(
				'label' => __( 'BuddyNext', 'buddynext' ),
				'color' => 'red',
			),
			'description' => $detail,
			'actions'     => sprintf(
				'<a href="%s">%s</a>',
				esc_url( \BuddyNext\Admin\AdminHub::tab_url( 'settings', 'tools' ) ),
				esc_html__( 'Check and repair the database', 'buddynext' )
			),
			'test'        => 'buddynext_schema',
		);
	}

	/**
	 * Whether we very recently failed to create this schema.
	 *
	 * Deliberately time-based rather than a give-up flag. A server that cannot
	 * create the tables today may be upgraded tomorrow, and the plugin should heal
	 * itself when that happens rather than needing someone to know about a hidden
	 * option. An hour is short enough that a fix is picked up while the person who
	 * made it is still watching, and long enough that a broken install is not
	 * re-attempting the whole schema on every page of wp-admin.
	 *
	 * @return bool
	 */
	private static function schema_failure_is_recent(): bool {
		$failure = get_option( self::SCHEMA_FAILURE_OPTION );

		if ( ! is_array( $failure ) || empty( $failure['attempted_at'] ) ) {
			return false;
		}

		// A schema bump is a new question, so it is always asked.
		if ( (int) ( $failure['schema'] ?? 0 ) !== self::SCHEMA_VERSION ) {
			return false;
		}

		return ( time() - (int) $failure['attempted_at'] ) < HOUR_IN_SECONDS;
	}

	/**
	 * Which of our tables are not in the database.
	 *
	 * `schema_intact()` answers yes/no from a COUNT, which is all it needs for its
	 * early return. Reporting a failure needs the names - "eight of forty-one" sends
	 * support to a database dump, "bn_spaces, bn_invites" does not.
	 *
	 * @return array<int,string> Unprefixed table names, empty when all are present.
	 */
	public static function missing_tables(): array {
		global $wpdb;

		$expected = array_values( array_unique( self::OWNED_TABLES ) );

		if ( array() === $expected ) {
			return array();
		}

		$names        = array_map( static fn( string $t ): string => $wpdb->prefix . $t, $expected );
		$placeholders = implode( ', ', array_fill( 0, count( $names ), '%s' ) );

		// Placeholders are generated from a hard-coded class constant, never input;
		// every value is bound by prepare().
		$sql = 'SELECT table_name FROM information_schema.tables
			WHERE table_schema = DATABASE() AND table_name IN ( ' . $placeholders . ' )';

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
		$found = array_map( 'strval', (array) $wpdb->get_col( $wpdb->prepare( $sql, $names ) ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared

		$missing = array();

		foreach ( $expected as $table ) {
			if ( ! in_array( $wpdb->prefix . $table, $found, true ) ) {
				$missing[] = $table;
			}
		}

		return $missing;
	}

	/**
	 * The lowest database versions this schema can actually be created on.
	 *
	 * Derived from the schema, not from a habit. The binding constraint is the JSON
	 * column type, used by six columns (bn_posts.media_ids and .link_meta,
	 * bn_notifications.data, bn_poll_options.options, bn_analytics.events and one
	 * more): MySQL added it in 5.7.8, MariaDB in 10.2.7 as a LONGTEXT alias. Below
	 * those the CREATE TABLE is a syntax error, not a degraded feature.
	 *
	 * InnoDB FULLTEXT (5.6 / 10.0.5) is also required by search but is less binding,
	 * and the 767-byte index limit no longer is - every index was brought under it,
	 * so row format is no longer a constraint.
	 *
	 * @var array<string,string>
	 */
	private const MIN_DB_VERSION = array(
		'mysql'   => '5.7.8',
		'mariadb' => '10.2.7',
	);

	/**
	 * Undo MariaDB's '5.5.5-' self-description before comparing versions.
	 *
	 * MariaDB introduces itself as '5.5.5-10.x.y' to certain PHP builds, so a naive
	 * version_compare reads EVERY MariaDB as 5.5.5. A guard built on that would
	 * refuse every MariaDB site on those builds - turning a protection against
	 * silent data loss into an outage on servers that were fine. This is WordPress
	 * core's own correction from wpdb::has_cap(), PHP-version conditions included,
	 * copied rather than reinvented because getting it wrong is worse than not
	 * having the guard.
	 *
	 * $php_version_id is a parameter rather than a constant read so the dangerous
	 * branch is testable on any build. It was not, and the test that covers it was
	 * skipped on the development machine - which mutation testing caught: deleting
	 * this correction entirely left the suite green.
	 *
	 * @since 1.1.6
	 *
	 * @param string $version        Reported version, from db_version().
	 * @param string $info           Reported server string, from db_server_info().
	 * @param int    $php_version_id The running PHP_VERSION_ID.
	 * @return array{0:string,1:string} Corrected version and server string.
	 */
	public static function normalise_db_version( string $version, string $info, int $php_version_id ): array {
		$affected = $php_version_id <= 80015
			|| ( 80100 <= $php_version_id && $php_version_id <= 80102 );

		if ( '5.5.5' === $version && false !== strpos( $info, 'MariaDB' ) && $affected ) {
			$info    = (string) preg_replace( '/^5\.5\.5-(.*)/', '$1', $info );
			$version = (string) preg_replace( '/[^0-9.].*/', '', $info );
		}

		return array( $version, $info );
	}

	/**
	 * Why this server cannot host the schema, or '' when it can.
	 *
	 * Returns a member-of-staff-readable sentence rather than a bool, because every
	 * caller needs to say the same thing and there is no second way to phrase it.
	 *
	 * @return string
	 */
	public static function unsupported_db_reason(): string {
		global $wpdb;

		if ( ! $wpdb instanceof \wpdb ) {
			return '';
		}

		$version = (string) $wpdb->db_version();
		$info    = (string) $wpdb->db_server_info();

		list( $version, $info ) = self::normalise_db_version( $version, $info, PHP_VERSION_ID );

		$is_mariadb = false !== stripos( $info, 'mariadb' );
		$required   = $is_mariadb ? self::MIN_DB_VERSION['mariadb'] : self::MIN_DB_VERSION['mysql'];

		if ( '' === $version || version_compare( $version, $required, '>=' ) ) {
			return '';
		}

		return sprintf(
			/* translators: 1: server name, e.g. MariaDB. 2: required version. 3: detected version. */
			__( 'BuddyNext needs %1$s %2$s or newer and this server runs %3$s. Its database tables use the JSON column type, which older servers reject, so installing here would create only part of the schema and lose data without reporting an error.', 'buddynext' ),
			$is_mariadb ? 'MariaDB' : 'MySQL',
			$required,
			$version
		);
	}

	/**
	 * Whether every table this plugin owns exists.
	 *
	 * A cheap COUNT against information_schema, memoised per request: `maybe_upgrade()`
	 * asks it on every admin_init, and the answer cannot change mid-request.
	 *
	 * Checked against OWNED_TABLES rather than a hand-picked sentinel set, so a table
	 * added later is covered without anyone remembering to extend a list.
	 *
	 * Use `missing_tables()` when the NAMES matter - reporting a failure needs them;
	 * this only needs to know whether to re-run.
	 *
	 * @return bool
	 */
	private static function schema_intact(): bool {
		if ( null !== self::$schema_check_result ) {
			return self::$schema_check_result;
		}

		global $wpdb;

		$expected = array_values( array_unique( self::OWNED_TABLES ) );
		if ( array() === $expected ) {
			self::$schema_check_result = true;
			return true;
		}

		$names        = array_map( static fn( string $t ): string => $wpdb->prefix . $t, $expected );
		$placeholders = implode( ', ', array_fill( 0, count( $names ), '%s' ) );

		// The placeholder list is generated from a hard-coded class constant, never
		// from input; every VALUE is bound by prepare() below.
		$sql = 'SELECT COUNT(*) FROM information_schema.tables
			WHERE table_schema = DATABASE() AND table_name IN ( ' . $placeholders . ' )';

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders
		$found = (int) $wpdb->get_var( $wpdb->prepare( $sql, $names ) );

		if ( count( $names ) !== $found ) {
			self::$schema_check_result = false;
			return false;
		}

		// Columns too, not just tables. This check only ever counted TABLES, so a
		// column ADDED to the dbDelta schema without a SCHEMA_VERSION bump was never
		// created on an UPDATED (vs reactivated) site — maybe_upgrade() early-returned
		// on it. That shipped a release blocker on the 1.2.0 branch (Unknown-column on
		// every post + email send). Comparing each owned table's live column count to
		// what its CREATE TABLE declares makes the mistake self-heal: a shortfall means
		// "not intact", so maybe_upgrade() re-runs the dbDelta that ADD-COLUMNs it.
		$expected_cols = self::expected_column_counts();
		if ( array() !== $expected_cols ) {
			$actual = (array) $wpdb->get_results(
				$wpdb->prepare(
					"SELECT table_name AS t, COUNT(*) AS c FROM information_schema.columns
					 WHERE table_schema = DATABASE() AND table_name IN ( {$placeholders} )
					 GROUP BY table_name",
					$names
				),
				OBJECT_K
			);
			foreach ( $expected_cols as $bn_table => $bn_want ) {
				$bn_have = isset( $actual[ $bn_table ] ) ? (int) $actual[ $bn_table ]->c : 0;
				if ( $bn_have < $bn_want ) {
					self::$schema_check_result = false;
					return false;
				}
			}
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared

		self::$schema_check_result = true;

		return self::$schema_check_result;
	}

	/**
	 * Expected column count per owned table, parsed from the CREATE TABLE schema.
	 *
	 * @return array<string,int> Prefixed table name => declared column count.
	 */
	private static function expected_column_counts(): array {
		return array_map( 'count', self::expected_columns() );
	}

	/**
	 * Declared column names per owned table, parsed from the CREATE TABLE schema.
	 *
	 * The schema() DDL is the single source of truth, so a new column is covered
	 * the moment it is declared. A column line has a SQL type as its second token;
	 * index/key lines start with PRIMARY/UNIQUE/KEY/INDEX/CONSTRAINT/FOREIGN and are
	 * skipped. Undercounting is harmless (never a false "not intact"); the type
	 * list is kept complete so it never overcounts.
	 *
	 * @return array<string,array<int,string>> Prefixed table name => column names.
	 */
	private static function expected_columns(): array {
		global $wpdb;

		$types = 'TINYINT|SMALLINT|MEDIUMINT|INT|BIGINT|DECIMAL|NUMERIC|FLOAT|DOUBLE|BIT'
			. '|CHAR|VARCHAR|TINYTEXT|TEXT|MEDIUMTEXT|LONGTEXT|DATE|DATETIME|TIMESTAMP|TIME|YEAR'
			. '|ENUM|SET|JSON|TINYBLOB|BLOB|MEDIUMBLOB|LONGBLOB|BINARY|VARBINARY';

		$out = array();
		foreach ( self::schema( $wpdb->prefix, '' ) as $bn_stmt ) {
			if ( ! preg_match( '/CREATE\s+TABLE\s+`?([A-Za-z0-9_]+)`?\s*\(/i', (string) $bn_stmt, $bn_m ) ) {
				continue;
			}
			$bn_cols = array();
			foreach ( preg_split( '/\r?\n/', (string) $bn_stmt ) as $bn_line ) {
				$bn_line = trim( (string) $bn_line );
				if ( '' === $bn_line || preg_match( '/^(PRIMARY\s+KEY|UNIQUE\s+KEY|KEY|INDEX|CONSTRAINT|FOREIGN\s+KEY|CREATE\s+TABLE|\))/i', $bn_line ) ) {
					continue;
				}
				if ( preg_match( '/^`?([A-Za-z_][A-Za-z0-9_]*)`?\s+(' . $types . ')\b/i', $bn_line, $bn_c ) ) {
					$bn_cols[] = $bn_c[1];
				}
			}
			if ( array() !== $bn_cols ) {
				$out[ $bn_m[1] ] = $bn_cols;
			}
		}

		return $out;
	}

	/**
	 * Which declared columns are not in the database, per existing table.
	 *
	 * For Tools > Repair: a column can go missing after an interrupted update, a
	 * host restore of an old backup or a migrated site, and every query that names
	 * it then fails. Missing TABLES are reported by missing_tables(), not here.
	 *
	 * @return array<string,array<int,string>> Unprefixed table name => missing column names.
	 */
	public static function missing_columns(): array {
		global $wpdb;

		$expected = self::expected_columns();
		if ( array() === $expected ) {
			return array();
		}

		// One prepared query over every BuddyNext table, read the expected ones below.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- live schema probe, must not be cached.
		$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT table_name AS t, column_name AS c FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name LIKE %s', $wpdb->esc_like( $wpdb->prefix . 'bn_' ) . '%' ) );

		$have = array();
		foreach ( $rows as $row ) {
			$have[ (string) $row->t ][ strtolower( (string) $row->c ) ] = true;
		}

		$missing = array();
		foreach ( $expected as $table => $cols ) {
			if ( ! isset( $have[ $table ] ) ) {
				continue; // The whole table is missing; missing_tables() reports it.
			}
			foreach ( $cols as $col ) {
				if ( ! isset( $have[ $table ][ strtolower( $col ) ] ) ) {
					$missing[ substr( $table, strlen( $wpdb->prefix ) ) ][] = $col;
				}
			}
		}
		return $missing;
	}

	/**
	 * Forget the memoised schema check.
	 *
	 * Only the installer changes the answer within a request, so `run()` calls this
	 * after creating tables; tests use it to re-ask after altering the schema.
	 *
	 * @since 1.1.5
	 *
	 * @return void
	 */
	public static function flush_schema_check(): void {
		self::$schema_check_result = null;
	}

	/**
	 * Whether the current one-shot profile-flag correction has already been applied.
	 *
	 * FLAG_CONVERGENCE ships flag corrections (e.g. locking a seeded field as
	 * is_system) independently of the schema version - that is its whole purpose.
	 * But converge_seeded_field_flags() runs inside run(), and maybe_upgrade() skips
	 * run() entirely when the schema version already matches. So a flag-only
	 * correction shipped WITHOUT a schema bump never reached a site whose schema was
	 * already current (it only landed as a side effect of an unrelated schema bump).
	 * Gating the early return on this too lets a pending correction run on its own.
	 * The stamp makes it self-limiting: once applied, this returns true and the early
	 * return holds again.
	 *
	 * @return bool
	 */
	private static function profile_flags_converged(): bool {
		return self::FLAG_CONVERGENCE === get_option( self::FLAG_CONVERGENCE_OPTION, '' );
	}

	/**
	 * Install once if nothing has installed BuddyNext yet.
	 *
	 * Activating from a subsite address (WP-CLI --url=, or a network activation
	 * started from a subsite screen) loads the plugin on that subsite, where
	 * BuddyNext defines nothing and cannot install. The first request on the
	 * community site then installs it. One autoloaded option read once installed.
	 * Honours the same refusals as activation: a database that cannot hold the
	 * schema, and the hourly back-off after a failed attempt.
	 *
	 * @return void
	 */
	public static function install_if_missing(): void {
		if ( false !== get_option( 'buddynext_schema_version' )
			|| '' !== self::unsupported_db_reason()
			|| self::schema_failure_is_recent() ) {
			return;
		}
		self::run();
	}

	/**
	 * Run the schema migration when the stored revision is behind SCHEMA_VERSION,
	 * or when a table it claims to have created is missing.
	 *
	 * Hooked on admin_init: everything an update needs that is not urgent enough to
	 * spend a visitor's request on, and the backstop for the data migrations when no
	 * background runner has done them (see maybe_upgrade_schema()). Cheap no-op once
	 * the versions match, the schema is intact, no migration is pending and no one-shot
	 * profile-flag correction is pending.
	 *
	 * @return void
	 */
	public static function maybe_upgrade(): void {
		// Move unedited email templates to their current default wording (see
		// email_default_history()). Marker-gated, ahead of the schema early return,
		// because a wording change bumps no schema. One synchronous, idempotent
		// update; Tools > Repair "Restore default emails" runs the same call.
		if ( (int) get_option( 'buddynext_email_defaults', 0 ) < self::EMAIL_DEFAULTS_VERSION ) {
			\BuddyNext\Notifications\EmailDefaults::refresh_unedited();
			update_option( 'buddynext_email_defaults', self::EMAIL_DEFAULTS_VERSION, false );
		}

		// Search rows written before index_user() honoured visibility still hold hidden
		// headlines and bios. Queued, once.
		if ( ! get_option( 'buddynext_member_index_private_fields' ) ) {
			\BuddyNext\Search\SearchService::schedule_reindex_all();
			update_option( 'buddynext_member_index_private_fields', 1, false );
		}

		// Captured before run() below stamps buddynext_schema_version to the current
		// value - a couple of the option-cleanup steps key on how far behind the
		// site actually was, and would otherwise read the just-written new number.
		$bn_stored_schema = (int) get_option( 'buddynext_schema_version', 0 );
		$bn_pending       = get_option( self::PENDING_MIGRATIONS_OPTION, false );

		// A release that bumps no schema still owes the once-per-version steps run()
		// carries (cron migration, requeue flag, mu-plugin refresh, version stamp). A
		// Dashboard update never activates, so without the version compare those ran
		// only on a ZIP upload; Pro's maybe_upgrade() keys on its version the same way.
		$bn_stored_version = (string) get_option( 'buddynext_db_version', '' );
		$bn_version_owed   = '' !== $bn_stored_version && (string) BUDDYNEXT_VERSION !== $bn_stored_version;

		$bn_schema_current = self::SCHEMA_VERSION === $bn_stored_schema
			&& ! $bn_version_owed
			&& self::schema_intact()
			&& self::profile_flags_converged();

		if ( $bn_schema_current && false === $bn_pending ) {
			return;
		}

		// Back off when the server has already refused this schema.
		//
		// This runs on admin_init. With tables missing, schema_intact() fails on
		// every request, so the whole installer - 41 dbDelta calls plus every
		// migration below - ran again on EVERY admin page load. On the site this was
		// found on that is permanent, because the server could not create those
		// tables however many times it was asked, and the owner simply experienced
		// wp-admin as broken-slow with no clue why.
		//
		// Retrying is still right: the fix is often to change the server, and the
		// next attempt should pick that up. Retrying unboundedly is not. Once an
		// hour converges within an hour of a real fix and costs nothing in between.
		if ( self::schema_failure_is_recent() ) {
			return;
		}

		if ( ! self::acquire_upgrade_lock() ) {
			return;
		}

		try {
			if ( ! $bn_schema_current ) {
				self::run();
			}
			// A visitor's request may have moved the schema on already: the version that
			// decides the migrations is the one it found, kept in the pending marker.
			self::run_migrations( false === $bn_pending ? $bn_stored_schema : (int) $bn_pending );
		} finally {
			self::release_upgrade_lock();
		}
	}

	/**
	 * Bring the schema up to date on any request, as soon as the code is ahead of it.
	 *
	 * A plugin update runs new code before anyone opens wp-admin, and until then every
	 * query naming a new column fails: notifications were lost, not delayed. On a normal
	 * request this costs one autoloaded option compare and no query.
	 *
	 * Only the schema runs here (run(): dbDelta, seeds, the version stamp), under a lock so
	 * one request does it and the others carry on as if nothing were happening. The data
	 * migrations stay off a visitor's request: they go to a background job, with the next
	 * wp-admin load as the backstop when no runner comes.
	 *
	 * @return void
	 */
	public static function maybe_upgrade_schema(): void {
		$stored = get_option( 'buddynext_schema_version' );

		if ( false !== $stored ) {
			self::record_legacy_text_marker( (int) $stored, false );
		}

		// Not installed yet is install_if_missing()'s job. A newer stored version is a
		// rolled-back plugin, which wp-admin's strict compare already deals with.
		if ( false === $stored || (int) $stored >= self::SCHEMA_VERSION || wp_installing() ) {
			return;
		}

		if ( self::schema_failure_is_recent() || '' !== self::unsupported_db_reason() || ! self::acquire_upgrade_lock() ) {
			return;
		}

		try {
			global $wpdb;

			// Read past this request's cached options: another request may have finished
			// between the compare above and winning the lock.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$fresh = (int) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", 'buddynext_schema_version' ) );

			if ( $fresh < self::SCHEMA_VERSION ) {
				// Written first, so a request that dies part way still leaves the
				// migrations owed. add_option() keeps the oldest version if one is owed.
				add_option( self::PENDING_MIGRATIONS_OPTION, $fresh, '', false );
				self::run();
				add_action( 'wp_loaded', array( self::class, 'schedule_finish_upgrade' ) );
			}
		} finally {
			self::release_upgrade_lock();
		}
	}

	/**
	 * Queue the data migrations a schema upgrade left owing.
	 *
	 * @return void
	 */
	public static function schedule_finish_upgrade(): void {
		// enqueue_once() adds a plain copy when the unique insert is refused because this
		// job is the one running (finish_upgrade() re-queueing itself behind the lock).
		if ( CronScheduler::enqueue_once( self::FINISH_UPGRADE_HOOK, array() ) ) {
			return;
		}
		wp_schedule_single_event( time() + 30, self::FINISH_UPGRADE_HOOK );
	}

	/**
	 * Background half of maybe_upgrade_schema(): run the data migrations it left owing.
	 *
	 * @return void
	 */
	public static function finish_upgrade(): void {
		$pending = get_option( self::PENDING_MIGRATIONS_OPTION, false );
		if ( false === $pending ) {
			return;
		}

		if ( ! self::acquire_upgrade_lock() ) {
			self::schedule_finish_upgrade();
			return;
		}

		try {
			self::run_migrations( (int) $pending );
		} finally {
			self::release_upgrade_lock();
		}
	}

	/**
	 * Take the lock that lets one request upgrade at a time, without waiting for it.
	 *
	 * A database lock belongs to the connection, so a request that dies mid-upgrade
	 * cannot leave it held. If the server refuses, this request simply skips the upgrade.
	 *
	 * @return bool
	 */
	private static function acquire_upgrade_lock(): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return 1 === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', self::upgrade_lock_name() ) );
	}

	/**
	 * Release the upgrade lock.
	 *
	 * @return void
	 */
	private static function release_upgrade_lock(): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', self::upgrade_lock_name() ) );
	}

	/**
	 * The lock name. Database locks are per server, and a server can host several sites.
	 *
	 * @return string
	 */
	private static function upgrade_lock_name(): string {
		global $wpdb;

		return 'bn_upgrade_' . md5( DB_NAME . $wpdb->prefix );
	}

	/**
	 * The one-time data migrations that follow a schema upgrade. Idempotent.
	 *
	 * @param int $bn_stored_schema The schema version the site was on before this upgrade.
	 * @return void
	 */
	private static function run_migrations( int $bn_stored_schema ): void {
		// v6: remove stale cron events from existing installs.
		// Safe to call repeatedly — each step checks the current schedule state.
		CronScheduler::run_cron_migration();

		// v7: seed bn_presence from existing bn_last_active meta so the online
		// filter/sort is populated the moment readers switch to the table.
		global $wpdb;
		self::maybe_backfill_presence( $wpdb->prefix );

		// v8: stop the per-space settings + custom-CSS blob from autoloading.
		self::maybe_fix_autoload();

		// v9: drop the legacy bn_last_active user_meta now that every reader
		// resolves presence from the indexed bn_presence table. Runs AFTER the v7
		// backfill above, so a fresh v6 -> v9 upgrade seeds the table first, then
		// clears the meta.
		self::maybe_drop_last_active_meta();

		// v10: converge the legacy Jetonomy feed-sync option into the unified
		// per-integration key so the admin has a single control, not two.
		self::maybe_migrate_jetonomy_feed_sync();

		// v70: "Who can create spaces" lives only under Roles & Capabilities now.
		self::maybe_migrate_space_creation_role();

		// v72: discussion links saved before the bridge stopped encoding slugs twice.
		self::maybe_migrate_jetonomy_link_encoding();

		// 1.3.3: the site-wide "Search engine indexing" setting is retired. Indexing is left to
		// WordPress (Settings > Reading) and the SEO plugin; nothing reads the option any more.
		delete_option( 'buddynext_google_indexing' );

		// v11: migrate the per-space settings from autoloaded bn_space_{id}_* options
		// into bn_space_meta (the canonical field store). Runs after the field
		// registry boots on init, so register_meta sanitisation applies. Removes the
		// options once copied — readers now resolve these via get_space_meta().
		self::maybe_migrate_space_options();

		// v14: retire the 'file' profile-field type (a mislabelled URL field, no real
		// uploader) — converge any existing field to the 'url' type it already behaved
		// as, so stored values survive and the type drops out of the picker.
		self::maybe_migrate_file_fields();

		// v16: converge the never-registered 'checkbox' profile-field type to the
		// registered 'boolean' equivalent (same '1'/'0' storage), so the fields
		// render as checkboxes on the edit form instead of degrading to text.
		self::maybe_migrate_checkbox_fields();

		// v18 (G7): converge the never-registered wizard-preset pseudo-types
		// (social/toggle/daterange) to their registered equivalents so existing
		// installs stop depending on the silent resolve_type() text fallback.
		self::maybe_migrate_wizard_preset_types();

		// Converge the seeded Education Start/End Year fields from 'number' to the
		// dedicated 'year' type, so existing installs get the bounded year control
		// too (new installs already seed 'year'). Same plain-year storage.
		self::maybe_migrate_year_fields();

		// v46: unwrap {address,lat,lng} values left on text-like fields by a REST
		// type change that predated convert_field_values() being wired there.
		self::maybe_repair_stranded_location_values();

		// v47: recolour the two seeded member-type badges away from the excluded
		// violet and the "not branded" sentinel.
		self::maybe_recolour_seeded_member_types();

		// v17: purge the orphaned onboarding-interests user meta — the canonical
		// interests store is the 'interests' profile field. The paired
		// interests->skills field-key rename runs inside run(), BEFORE the
		// profile seeder — see maybe_migrate_skills_field_key.
		self::maybe_purge_orphan_interest_meta();

		// v56: drop bn_reactions rows whose target object no longer exists. The
		// write-time guard (buddynext_validate_object_target / InteractionGuard) now
		// prevents NEW orphans, but pre-existing rows (a reaction on a comment that
		// was later hard-deleted) linger and inflate counts. A version-gated DATA
		// purge like maybe_purge_orphan_interest_meta above — not a schema change
		// (card 10264292715).
		self::maybe_purge_orphan_reactions();

		// v69: drop search rows for members, posts and spaces deleted before
		// deletes cleaned the index (card 10415529534).
		self::maybe_purge_orphan_search_rows();

		// v22: backfill bn_spaces.last_active_at from each space's newest post
		// (one grouped query). New activity keeps it current via PostService.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query(
			"UPDATE {$wpdb->prefix}bn_spaces s
			   LEFT JOIN ( SELECT space_id, MAX(created_at) AS la FROM {$wpdb->prefix}bn_posts WHERE space_id IS NOT NULL GROUP BY space_id ) p
			     ON p.space_id = s.id
			    SET s.last_active_at = p.la
			  WHERE s.last_active_at IS NULL AND p.la IS NOT NULL"
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		// v21: bn_mod_log rows written by the column's CURRENT_TIMESTAMP default
		// carry the MySQL SERVER timezone. On non-UTC servers they render hours
		// in the future ("in 4 hours"). A log row dated in the future is
		// impossible, so shift any such row back by the server's current UTC
		// offset. New rows write explicit UTC (ModerationLogService). Idempotent:
		// after one pass no future-dated rows remain (offset-0 servers match none).
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query(
			"UPDATE {$wpdb->prefix}bn_mod_log
			    SET created_at = DATE_SUB(created_at, INTERVAL TIMESTAMPDIFF(SECOND, UTC_TIMESTAMP(), NOW()) SECOND)
			  WHERE created_at > UTC_TIMESTAMP()
			    AND TIMESTAMPDIFF(SECOND, UTC_TIMESTAMP(), NOW()) > 0"
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		// v20: a digest_frequency row stored as '' (pre-default install) makes the
		// admin select display "Disabled" while the cron gate treats '' as ENABLED
		// (EmailSender::digests_enabled() reads `'never' !== $value`) - and a save
		// from that state silently persists 'never'. Normalize to the registered
		// default. Idempotent: after one pass the value is 'weekly', which is not ''.
		//
		// `null` as the default is load-bearing, not tidiness. This replaced a raw
		// UPDATE whose WHERE clause was `option_name = ... AND option_value = ''`,
		// i.e. it only touched a row that EXISTS and holds ''. get_option() with the
		// usual '' default cannot tell that apart from the option being absent
		// entirely, so it would additionally CREATE the row on installs that never
		// had one. Passing an explicit default also suppresses any registered
		// default (WP returns the passed value when $passed_default is true), so an
		// absent option comes back as null here and is correctly left alone.
		$bn_digest_frequency = get_option( 'buddynext_digest_frequency', null );
		if ( '' === $bn_digest_frequency ) {
			update_option( 'buddynext_digest_frequency', 'weekly' );
		}

		// v19: converge the seeded email-template subjects on one natural style
		// (no em-dash separators, no exclamation endings). Byte-exact matches
		// against the former seeds, so owner-customized subjects are untouched.
		self::maybe_migrate_email_subjects();

		// v23: retire the bn_suspended usermeta. Suspension content-visibility is
		// now read exclusively from the bn_user_suspensions table (hide_posts=1)
		// via ModerationService::hides_posts(); the meta was only ever written by
		// the admin panel, which created a split-brain where admin-panel
		// suspensions hid content that REST/queue suspensions did not. Clear any
		// stray values so nothing depends on the dead key. Idempotent.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query( "DELETE FROM {$wpdb->usermeta} WHERE meta_key = 'bn_suspended'" );

		// v26: strip default-matching nav label overrides. The Navigation admin
		// previously persisted every tab's label — including un-renamed core tabs —
		// which baked the admin-locale string into buddynext_nav_overrides* and made
		// the front-end rail / profile tabs ignore translations. Clear labels that
		// still equal their default so those tabs resolve their translatable __()
		// label again; genuine renames and custom tabs are untouched. Idempotent.
		self::maybe_migrate_nav_default_labels();

		// v24: one-time Unicode hashtag re-sync (R11). The legacy sanitize_key()
		// normalizer stripped every non-ASCII byte, so "#café" was stored as "caf"
		// and "#日本語" was dropped. The canonical HashtagService::normalize_slug()
		// fixes new content going forward; this repairs existing posts. Chunked
		// through Action Scheduler (HashtagListener::resync_batch self-chains) so a
		// 100k-post site never re-syncs inline. Enqueued once here; safe to resume.
		self::schedule_hashtag_resync();

		// v29: retire bn.connection_declined. Nothing ever created that notification —
		// no listener hooked buddynext_connection_declined — yet it shipped a member
		// preference toggle (default ON), a seeded email template, and an editable
		// entry in the admin Email Editor. An owner could sit and customise the copy of
		// an email that could never send. Facebook, X and LinkedIn all silently drop a
		// declined request rather than announce the rejection, so the fix is to remove
		// the dead plumbing, not to start firing it. Clear the residue from installs
		// that already seeded it. Idempotent.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query( "DELETE FROM {$wpdb->prefix}bn_email_templates WHERE type = 'bn.connection_declined'" );
		$wpdb->query( "DELETE FROM {$wpdb->prefix}bn_notification_prefs WHERE type = 'bn.connection_declined'" );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		// v30: re-mirror every searchable CHOICE field. The search mirror used to
		// record a select/radio value's sanitize_title() SLUG instead of its option
		// LABEL, and a slug is lossy in a locale-dependent way (remove_accents()):
		// on a German site 'Flügelhorn' mirrored as 'fluegelhorn' (ü -> ue) while the
		// search term collates to 'flugelhorn' (ü -> u), so the member was
		// PERMANENTLY unfindable; and on every locale a multi-word label like
		// 'French Horn' mirrored as 'french-horn' and never matched either.
		// Reported by a customer whose members could not find each other by instrument.
		//
		// A reindex alone would NOT fix this: index_user() COPIES the bn_field_{key}
		// mirror into the FULLTEXT column, so re-running it just re-copies the stale
		// slug. The mirror itself has to be rebuilt from bn_profile_values — which is
		// exactly what rebuild_field_mirror() does (it moves the usermeta mirror AND
		// the search index together, in keyset batches via Action Scheduler, so a
		// 100k-member field never rebuilds inline in this admin request).
		//
		// Scoped to choice types: scalar fields (text/textarea/url/email) always
		// mirrored their raw value and were never affected.
		self::schedule_choice_field_remirror();

		// v33: sites that already required email verification before this release
		// carry no enable-time stamp, so is_verified() cannot tell which members
		// predate the feature - and every one of them is blocked from posting (the
		// BuddyBoss/BuddyPress migration report: ~800 imported members locked out).
		// Stamp the enable time ONCE here so every currently-registered member is
		// grandfathered; sign-ups after this upgrade still verify normally. No
		// per-user meta is written, so this is O(1) regardless of member count.
		if ( (bool) get_option( 'buddynext_email_verify', false ) ) {
			\BuddyNext\Auth\VerificationService::mark_verification_enabled();
		}

		// v36: repair hashtag post_count (support #41066). The recompute in
		// HashtagService::sync() was a bare COUNT(*) over the pivot with no
		// filter, so it counted drafts, deleted rows and every privacy tier,
		// while the tag feed lists only public published posts outside
		// private/secret spaces. Tag pages therefore advertised more posts than
		// they rendered. sync() is fixed going forward, but a tag whose posts
		// never change again would keep its stale number forever, so recompute
		// every row once here with exactly the predicate the feed uses. One
		// UPDATE over bn_hashtags, no per-post work.
		self::repair_hashtag_post_counts( $wpdb->prefix );

		// v37: close the private-space search leak. async_index_post() derived a
		// row's visibility from the post's own privacy alone, so a PUBLIC post
		// written inside a PRIVATE or SECRET space was indexed as public — and the
		// guest gate is literally `visibility = 'public'`, so anonymous search
		// returned its title and body. The indexer now applies the space ceiling,
		// but every row already written stays wrong until it is rewritten, and a
		// post nobody edits again would leak forever. One UPDATE fixes the whole
		// backlog without touching a single post.
		self::repair_space_content_visibility( $wpdb->prefix );

		// v40: give already-declined pairs a decline stamp. The v38 upgrade
		// ALTER-added bn_connections.declined_at as NULL and only NEW declines
		// stamp it, so every pair declined BEFORE the upgrade kept a NULL — and
		// the cooldown guard skips a NULL stamp. The members most likely to be
		// re-requested were therefore the exact set the cooldown did not cover.
		self::backfill_decline_stamps( $wpdb->prefix );

		// v44: move already-auto-hidden posts off pre-moderation's 'pending' onto
		// their own 'under_review'. Runs AFTER run() has widened the ENUM.
		self::migrate_auto_hidden_posts( $wpdb->prefix );

		// v45: retire the media cards that should never have been published.
		self::purge_retired_media_cards( $wpdb->prefix );

		// v61: drop space-field rows that stored a WP_Error (unset -> field default).
		self::purge_error_space_meta( $wpdb->prefix );

		// v62: file every report on space content under its real space (it came
		// from the client, and comment reports never sent one).
		self::backfill_report_spaces( $wpdb->prefix );

		// v63: index the media every existing post carries.
		self::backfill_post_media( $wpdb->prefix );

		// v49: plugin isolation now ships OFF. Preserve ON for a site that was
		// already running the previous default-ON build and had configured it.
		self::maybe_preserve_isolation_state();

		// Clear the tracking-consent flag that pre-1.2.0 wrote WITHOUT consent.
		// Builds before 1.2.0 set buddynext_license_key_allow_tracking to
		// allowed:true on every preset-key/license activation, with no opt-in UI at
		// all - so any true value on such a site was never consented to (card
		// 10264291915). 1.2.0 removes that write and hands the opt-in to the SDK's
		// own checkbox (default off), so clearing here restores the correct default
		// without touching a genuine post-1.2.0 opt-in: a site that could have
		// opted in is already at the current schema and never reaches this step.
		self::maybe_clear_unconsented_tracking( $bn_stored_schema );

		// v74: remove the old purge marker, which nothing reads any more.
		self::maybe_migrate_purge_markers( $bn_stored_schema );

		// v77: cut the article cover and thumbnail crops for articles published
		// before they existed, in Action Scheduler batches.
		self::maybe_migrate_article_crops( $bn_stored_schema );

		// v78: cancel the pending duplicate index jobs earlier builds queued.
		self::maybe_migrate_pending_duplicates( $bn_stored_schema );

		// v79: resolve the open reports left on content an automated rule removed.
		self::maybe_migrate_removed_content_reports( $bn_stored_schema );

		// v79: replies orphaned by earlier member deletes, and auto-join filters
		// naming deleted member types, are repaired in batches.
		self::maybe_migrate_member_leftovers( $bn_stored_schema );

		// v79: bring saved nav positions back into 1-999 so Save works again.
		self::maybe_repair_nav_positions( $bn_stored_schema );

		// v81: members-only partner cards stored with an invalid privacy move to 'members'.
		self::maybe_migrate_members_cards( $bn_stored_schema );

		// v83: a guest read the feed cards of a Jetonomy community that is closed to guests.
		if ( $bn_stored_schema < 83 ) {
			\BuddyNext\Bridges\JetonomyBridge::sync_card_audience();
		}

		// v84: files of members-only posts were stored open. The repair is queued again on the next request.
		if ( $bn_stored_schema < 84 ) {
			delete_option( 'buddynext_media_privacy_repair_queued' );
		}

		// v86: sub-spaces saved more open than their parent are narrowed in the background.
		if ( $bn_stored_schema < 86 ) {
			\BuddyNext\SocialGraph\UserCleanupListener::queue_leftovers( 'sub_spaces', 0 );
			delete_option( 'buddynext_media_privacy_repair_queued' ); // PDFs, Files tabs and unpublished posts were not covered.
		}

		// v87: older media and message reports had no Space, so its moderators never saw them.
		if ( $bn_stored_schema < 87 ) {
			\BuddyNext\SocialGraph\UserCleanupListener::queue_leftovers( 'report_spaces', 0 );
		}

		// run() is authoritative on the schema version: it stamps it when the schema
		// is healthy and deliberately WITHHOLDS it when install_schema() recorded a
		// failure (a missing table/column, or an index widen that did not take).
		// Re-stamping unconditionally here overrode that withhold, marking a broken
		// schema as fully upgraded - and because schema_intact() never issues SHOW
		// INDEX, a failed widen was then never retried on any later request (cards
		// 10320909157 / 10320514361). So only advance the version when run() left no
		// failure recorded; otherwise leave it behind so the next pass retries.
		if ( false === get_option( self::SCHEMA_FAILURE_OPTION, false ) ) {
			update_option( 'buddynext_schema_version', self::SCHEMA_VERSION );
			delete_option( self::PENDING_MIGRATIONS_OPTION );
		}
	}

	/**
	 * The newest post, comment and share-note ids at this moment: everything at or below them was
	 * written by the old save path (v82). See buddynext_member_text().
	 *
	 * @return array<string,int>
	 */
	private static function member_text_limits(): array {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-off read of the plugin's own tables.
		return array(
			'posts'    => (int) $wpdb->get_var( "SELECT MAX(id) FROM {$wpdb->prefix}bn_posts" ),
			'comments' => (int) $wpdb->get_var( "SELECT MAX(id) FROM {$wpdb->prefix}bn_comments" ),
			'shares'   => (int) $wpdb->get_var( "SELECT MAX(id) FROM {$wpdb->prefix}bn_shares" ),
		);
		// phpcs:enable
	}

	/**
	 * Record the newest post, comment and share ids the old save path wrote (v82).
	 *
	 * Rows at or below these ids were saved through wp_kses_post and are read through
	 * buddynext_member_text(); a new site starts at 0 so every row is as typed. Called FIRST by
	 * maybe_upgrade_schema() (before any gate that can skip or defer the upgrade, so text typed by the
	 * new code meanwhile is never counted as old) and by run(). add_option() keeps the first value, so
	 * the line never moves. Delete the option and every row reads as stored.
	 *
	 * @param int  $stored_schema   Stored schema version before this upgrade.
	 * @param bool $is_fresh_install True on a brand-new site.
	 * @return void
	 */
	private static function record_legacy_text_marker( int $stored_schema, bool $is_fresh_install ): void {
		if ( $stored_schema >= 82 || false !== get_option( self::LEGACY_TEXT_OPTION ) ) {
			return;
		}
		add_option(
			self::LEGACY_TEXT_OPTION,
			$is_fresh_install ? array(
				'posts'    => 0,
				'comments' => 0,
				'shares'   => 0,
			) : self::member_text_limits(),
			'',
			true
		);
	}

	/**
	 * Fill bn_post_media from the posts that already carry media (v63).
	 *
	 * Keyset batches of 500 posts, INSERT IGNORE, so it is idempotent and safe
	 * to re-run after an interrupted upgrade.
	 *
	 * @param string $prefix Table prefix.
	 * @return void
	 */
	private static function backfill_post_media( string $prefix ): void {
		global $wpdb;
		$posts = new \BuddyNext\Feed\PostService();
		$after = 0;
		do {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- prefix is the site prefix.
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, media_ids FROM {$prefix}bn_posts WHERE id > %d AND media_ids IS NOT NULL ORDER BY id ASC LIMIT 500", $after ), ARRAY_A );
			$rows = (array) $rows;
			foreach ( $rows as $row ) {
				$after = (int) $row['id'];
				$posts->index_media( $after, (array) json_decode( (string) $row['media_ids'], true ) );
			}
			$batch = count( $rows );
		} while ( 500 === $batch );
	}

	/**
	 * Preserve an upgrading site's isolation ON state (v49).
	 *
	 * Isolation flipped from default-ON to default-OFF (owner Decision 1). A fresh
	 * install should start OFF, but a site that was running the ON default and had
	 * actually configured isolation — a non-empty owner keep list, or an explicit
	 * security opt-out — must not silently lose it. Both are distinguished by the
	 * enabled option being UNSET (a configured site never wrote it under the old
	 * default) combined with evidence of configuration. Runs once: after it writes
	 * the option, the branch never matches again.
	 *
	 * @return void
	 */
	private static function maybe_preserve_isolation_state(): void {
		$sentinel = '__bn_unset__';
		if ( (string) get_option( \BuddyNext\Core\PluginIsolation::OPTION_ENABLED, $sentinel ) !== $sentinel ) {
			return; // Already set (by the owner or a prior run) — leave it.
		}

		// Evidence the owner configured isolation: a non-empty strip list (the
		// plugins they chose to skip on BuddyNext routes).
		$has_strip_list = array() !== (array) get_option( \BuddyNext\Core\PluginIsolation::OPTION_STRIP, array() );

		if ( $has_strip_list ) {
			// Autoloaded (true), consistent with the admin-screen write: the master
			// switch is read on every front-end request by the mu-plugin and
			// is_enabled(), so it must stay in the autoloaded-options set (card
			// 10264291719).
			update_option( \BuddyNext\Core\PluginIsolation::OPTION_ENABLED, '1', true );
		}
		// Otherwise leave it unset so the new default (OFF) applies.
	}

	/**
	 * Remove the old purge marker.
	 *
	 * It was stamped on any account that got a verify token and never recorded which
	 * form made it, so the cleanup moved to a new key rather than trust it. Accounts
	 * carrying only the old key are kept: one left in place can still be removed by
	 * hand, a deleted one cannot be brought back. Nothing reads the old key, so when
	 * this runs does not matter.
	 *
	 * @param int $stored_schema The buddynext_schema_version recorded before this upgrade ran.
	 * @return void
	 */
	private static function maybe_migrate_purge_markers( int $stored_schema ): void {
		if ( $stored_schema >= 74 ) {
			return;
		}
		delete_metadata( 'user', 0, 'buddynext_verify_pending', '', true );
	}

	/**
	 * Start the one-time article crop pass (v77).
	 *
	 * Articles published before 1.3.0 have featured images without the
	 * bn-article-cover / bn-article-thumb crops, so their cards fall back to a
	 * larger existing file. Queues the first batch of
	 * BlogPostListener::regen_crops_batch(), which chains itself; guarded so a
	 * repeated upgrade pass never stacks a second chain.
	 *
	 * @since 1.3.0
	 *
	 * @param int $stored_schema Schema version before this upgrade.
	 * @return void
	 */
	private static function maybe_migrate_article_crops( int $stored_schema ): void {
		if ( $stored_schema >= 77 ) {
			return;
		}
		if ( CronScheduler::is_scheduled( \BuddyNext\Feed\ArticleImage::REGEN_HOOK ) ) {
			return;
		}
		\BuddyNext\Feed\BlogPostListener::queue_crop_batch( 0 );
	}

	/**
	 * Cancel the pending duplicate jobs builds before 1.3.0 queued (v78).
	 *
	 * Those builds queued the search and hashtag index jobs and the chunked
	 * continuations without a pending check, so saving a space twice left two
	 * identical buddynext_async_index_space rows. 1.3.0 queues them once; this
	 * clears what the old code left. See CronScheduler::cancel_duplicate_pending().
	 *
	 * @since 1.3.0
	 *
	 * @param int $stored_schema Schema version before this upgrade.
	 * @return void
	 */
	private static function maybe_migrate_pending_duplicates( int $stored_schema ): void {
		if ( $stored_schema >= 78 ) {
			return;
		}
		CronScheduler::cancel_duplicate_pending();
	}

	/**
	 * Queue the one-off resolve of open reports on removed content (v79).
	 *
	 * Before 1.3.1 an automated rule's takedown left the content's reports
	 * pending. Batched in Action Scheduler; see
	 * ModerationService::resolve_reports_on_removed_content().
	 *
	 * @since 1.3.1
	 *
	 * @param int $stored_schema Schema version before this upgrade.
	 * @return void
	 */
	private static function maybe_migrate_removed_content_reports( int $stored_schema ): void {
		if ( $stored_schema >= 79 ) {
			return;
		}
		\BuddyNext\Moderation\ModerationListener::queue_stale_reports( 0 );
	}

	/**
	 * Queue the one-off repair of member-delete and member-type leftovers (v79).
	 *
	 * Before 1.3.1 deleting a member hard-deleted their comments, hiding other
	 * members' replies under them, and renaming or deleting a member type left its
	 * slug in Space auto-join filters, and a deleted voter's poll votes stayed
	 * counted. Members whose default handle was built from an email username
	 * move to a name-based one, old handle kept in the history (card
	 * 10553074955). Batched in Action Scheduler; see
	 * UserCleanupListener::on_repair_leftovers() (card 10570367781).
	 *
	 * @since 1.3.1
	 *
	 * @param int $stored_schema Schema version before this upgrade.
	 * @return void
	 */
	private static function maybe_migrate_member_leftovers( int $stored_schema ): void {
		if ( $stored_schema >= 79 ) {
			return;
		}
		\BuddyNext\SocialGraph\UserCleanupListener::queue_leftovers( 'replies', 0 );
		\BuddyNext\SocialGraph\UserCleanupListener::queue_leftovers( 'auto_join', 0 );
		\BuddyNext\SocialGraph\UserCleanupListener::queue_leftovers( 'polls', 0 );
		\BuddyNext\SocialGraph\UserCleanupListener::queue_leftovers( 'handles', 0 );
	}

	/**
	 * Repair bn_posts rows stored with an invalid privacy (v81).
	 *
	 * A members-only event card was once published with an argument PostService did not take, and
	 * on a site with strict SQL mode off MySQL stored privacy '' (ENUM index 0) instead of
	 * refusing it. Such a row matches no audience clause, so only its author could see it. Only
	 * integration cards of type 'event' carrying an event_id in link_meta were written by that bug,
	 * so only those become 'members'. Any other blank row (an import, an older writer) has an
	 * unknown intended audience and goes to 'private', the safest one: still only its author sees
	 * it, as before. Search needs no re-index: both '' and 'members' (and 'private') index as
	 * non-public. Keyset chunks of 500 by primary key, and a repaired row no longer matches, so a
	 * second pass changes nothing. Logs the counts.
	 *
	 * @since 1.3.1
	 *
	 * @param int $stored_schema Schema version before this upgrade.
	 * @return void
	 */
	private static function maybe_migrate_members_cards( int $stored_schema ): void {
		if ( $stored_schema >= 81 ) {
			return;
		}
		global $wpdb;
		$table = $wpdb->prefix . 'bn_posts';
		// Event cards first, so the catch-all pass below only sees what is left.
		$event_card = "type = 'event' AND link_meta IS NOT NULL AND JSON_VALID( link_meta ) AND JSON_EXTRACT( link_meta, '$.event_id' ) IS NOT NULL";
		$moved      = array();
		foreach ( array(
			'members' => $event_card,
			'private' => '1 = 1',
		) as $to => $scope ) {
			$after        = 0;
			$moved[ $to ] = 0;
			do {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table is the site prefix, $scope is a fixed fragment above.
				$ids = (array) $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$table} WHERE id > %d AND privacy + 0 = 0 AND {$scope} ORDER BY id ASC LIMIT 500", $after ) );
				if ( ! $ids ) {
					break;
				}
				$after = (int) end( $ids );
				$in    = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- table is the site prefix; $in is one %d per id.
				$moved[ $to ] += (int) $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET privacy = %s, updated_at = UTC_TIMESTAMP() WHERE id IN ({$in}) AND privacy + 0 = 0", array_merge( array( $to ), array_map( 'intval', $ids ) ) ) );
				foreach ( $ids as $id ) {
					wp_cache_delete( 'post_' . (int) $id, \BuddyNext\Feed\PostService::CACHE_GROUP );
				}
				$batch = count( $ids );
			} while ( 500 === $batch );
		}
		if ( array_sum( $moved ) > 0 ) {
			error_log( sprintf( 'BuddyNext 1.3.1 upgrade: bn_posts rows with an invalid privacy repaired: %d event cards to members, %d others to private.', $moved['members'], $moved['private'] ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		}
	}

	/**
	 * Clamp saved Navigation positions to 1-999 (v79).
	 *
	 * Before 1.3.1 a tab the site did not show (Likes with Reactions off) gained
	 * 900 on every save, and once a position passed 999 the Navigation form
	 * would not submit on any screen (card 10569927557). A clamped tab still
	 * goes last, which is where the placeholder put it.
	 *
	 * @since 1.3.1
	 *
	 * @param int $stored_schema Schema version before this upgrade.
	 * @return void
	 */
	private static function maybe_repair_nav_positions( int $stored_schema ): void {
		if ( $stored_schema >= 79 ) {
			return;
		}
		$options = array( 'buddynext_nav_overrides', 'buddynext_nav_overrides_profile', 'buddynext_nav_overrides_space', 'buddynext_nav_overrides_mobile', 'buddynext_nav_overrides_account' );
		foreach ( $options as $option ) {
			$stored = get_option( $option, null );
			if ( ! is_array( $stored ) ) {
				continue;
			}
			$changed = false;
			foreach ( $stored as $slug => $ov ) {
				if ( ! is_array( $ov ) || ! isset( $ov['order'] ) ) {
					continue;
				}
				$order = min( 999, max( 1, (int) $ov['order'] ) );
				if ( $order !== $ov['order'] ) {
					$stored[ $slug ]['order'] = $order;
					$changed                  = true;
				}
			}
			if ( $changed ) {
				update_option( $option, $stored );
			}
		}
	}

	/**
	 * Clear a tracking-consent flag pre-1.2.0 wrote without consent (card 10264291915).
	 *
	 * Builds before 1.2.0 set buddynext_license_key_allow_tracking to allowed:true
	 * on every preset-key / license activation, with no opt-in control anywhere -
	 * so usage tracking was enabled on the owner's behalf without them ever being
	 * asked. 1.2.0 removes that write and hands the opt-in to the SDK's own
	 * checkbox (default off). This resets the flag to allowed:false on an upgrading
	 * site so the corrected default takes effect, and the owner re-enables it only
	 * by their own explicit choice on the License tab.
	 *
	 * Scoped to sites upgrading from a pre-1.2.0 schema ($stored_schema below the
	 * current SCHEMA_VERSION at the time this shipped): a site new enough to have a
	 * genuine SDK opt-in is already at the current schema and short-circuits
	 * maybe_upgrade() before this runs, so a real opt-in is never clobbered. Only
	 * the 'allowed' flag is flipped; the stored timestamp is left as the record of
	 * when the non-consented value was written. Idempotent - allowed:false matches
	 * nothing on a second pass.
	 *
	 * @param int $stored_schema The buddynext_schema_version recorded before this upgrade ran.
	 * @return void
	 */
	private static function maybe_clear_unconsented_tracking( int $stored_schema ): void {
		// 55 was the schema at the release that shipped this fix; a genuine SDK
		// opt-in only exists on sites already at or past it, and those never reach
		// this step. Below it means an older build that could only have written the
		// flag automatically.
		if ( $stored_schema >= 55 ) {
			return;
		}

		$option = 'buddynext_license_key_allow_tracking';
		$data   = get_option( $option );
		if ( ! is_array( $data ) || empty( $data['allowed'] ) ) {
			return;
		}

		$data['allowed'] = false;
		update_option( $option, $data );
	}

	/**
	 * Set each report's space_id from the object it reports (card 10343966478).
	 *
	 * Reports kept whatever space_id the client sent, and comment reports sent
	 * none, so reports on space content missed the space's moderation queue. Two
	 * set-based UPDATEs, idempotent: a post takes its own space, a comment its
	 * post's space.
	 *
	 * @param string $prefix Table prefix.
	 * @return void
	 */
	private static function backfill_report_spaces( string $prefix ): void {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query(
			"UPDATE {$prefix}bn_reports r
			   JOIN {$prefix}bn_posts p ON r.object_type = 'post' AND p.id = r.object_id
			    SET r.space_id = p.space_id
			  WHERE NOT ( r.space_id <=> p.space_id )"
		);
		$wpdb->query(
			"UPDATE {$prefix}bn_reports r
			   JOIN {$prefix}bn_comments c ON r.object_type = 'comment' AND c.id = r.object_id AND c.object_type = 'post'
			   JOIN {$prefix}bn_posts p ON p.id = c.object_id
			    SET r.space_id = p.space_id
			  WHERE NOT ( r.space_id <=> p.space_id )"
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Delete bn_space_meta rows that hold a serialized WP_Error (v61).
	 *
	 * @param string $prefix Table prefix.
	 * @return void
	 */
	private static function purge_error_space_meta( string $prefix ): void {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$deleted = $wpdb->query( $wpdb->prepare( "DELETE FROM {$prefix}bn_space_meta WHERE meta_value LIKE %s", 'O:8:"WP_Error"%' ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( $deleted ) {
			wp_cache_flush(); // One-shot; the meta cache still holds the deleted objects.
		}
	}

	/**
	 * Remove upload-announcement cards that no longer have a reason to exist (v45).
	 *
	 * Two sets, both published by WPMediaVerseBridge::publish_media_activity():
	 *
	 * 1. DOCUMENT uploads. The feed announces media — images, video, audio —
	 *    because that is content people share; filing a PDF in a drive is
	 *    housekeeping, and announcing it surfaces the file, often its name, to
	 *    everyone who follows the uploader. Owner directive 2026-08-27: documents
	 *    do not go in the feed. The bridge no longer publishes them, and the ones
	 *    already out there are removed rather than left as the only documents the
	 *    feed will ever show.
	 * 2. Cards whose media is GONE — trashed or absent from the index. These were
	 *    never cleaned up: the removal paths key on the pre-delete permalink (only
	 *    fires on permanent delete, so a trashed media is missed) or on `doc_id`
	 *    meta belonging to the composer card, and an upload card matches neither.
	 *    They advertise content that does not exist and link nowhere.
	 *
	 * Deliberately narrow, and narrower than `type = 'media'` alone. That type has
	 * a SECOND producer: MediaController::announce_space_album_upload() posts
	 * "Added photos to <album>" with real `media_ids` and no `link_url`. Those are
	 * a member's own photos and must never be touched — an early version of this
	 * migration matched on type alone, and because an album card has no link_url
	 * the LEFT JOIN found no media row and swept it up as an orphan. Caught in
	 * testing, after it had eaten three of them.
	 *
	 * So an upload announcement is identified by its SHAPE, not its type: it
	 * carries a media permalink in `link_url` and no `media_ids` at all. Anything
	 * a member actually wrote, including a deliberate composer document share
	 * (`type = 'document'`), is never rewritten or removed by an upgrade.
	 *
	 * @param string $prefix Table prefix.
	 * @return void
	 */
	private static function purge_retired_media_cards( string $prefix ): void {
		global $wpdb;

		// The media index is WPMediaVerse's. Without it there is nothing to
		// reconcile against, and deleting on a missing table would take every
		// card with it.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $prefix . 'mvs_media_index' ) ) !== $prefix . 'mvs_media_index' ) {
			return;
		}

		// A card stores the media PERMALINK, which MVS builds from either the id
		// or the slug — so both shapes have to be matched to find the row.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query(
			"DELETE p FROM {$prefix}bn_posts p
			  LEFT JOIN {$prefix}mvs_media_index m
			         ON p.link_url LIKE CONCAT('%/media/', m.media_id, '/')
			         OR p.link_url LIKE CONCAT('%/media/', m.slug, '/')
			  WHERE p.type = 'media'
			    AND p.link_url IS NOT NULL
			    AND p.link_url <> ''
			    AND ( p.media_ids IS NULL OR JSON_LENGTH(p.media_ids) = 0 )
			    AND (
			         m.media_id IS NULL
			      OR m.status <> 'publish'
			      OR m.media_type = 'document'
			    )"
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Move posts auto-hidden by the report threshold onto 'under_review' (v44).
	 *
	 * Auto-hide used to write 'pending' — the value pre-moderation uses for a new
	 * post awaiting approval — so on an existing install the two states are mixed
	 * together in one column. Leaving them there is not a cosmetic debt:
	 * ModerationService's restore path now only lifts a hide from 'under_review',
	 * so an already-auto-hidden post would stay hidden forever no matter how its
	 * reports were resolved, and it would keep appearing in both moderation tabs.
	 * The people already hit by this bug are exactly the ones the fix would
	 * otherwise skip.
	 *
	 * Identified by having at least one OPEN report. A post held by pre-moderation
	 * cannot have been auto-hidden — auto_hide_post() only ever flips a
	 * 'published' row — and a post that was never published cannot have been
	 * reported, since it appears in no feed. So "pending with an open report" is
	 * the auto-hidden set. Report count is deliberately not compared against the
	 * current threshold: an owner who lowered it since would have their older
	 * hides left behind.
	 *
	 * One indexed UPDATE ... EXISTS, no per-post work.
	 *
	 * @param string $prefix Table prefix.
	 * @return void
	 */
	private static function migrate_auto_hidden_posts( string $prefix ): void {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query(
			"UPDATE {$prefix}bn_posts p
			    SET p.status = 'under_review', p.updated_at = p.updated_at
			  WHERE p.status = 'pending'
			    AND EXISTS (
			        SELECT 1 FROM {$prefix}bn_reports r
			         WHERE r.object_type = 'post'
			           AND r.object_id = p.id
			           AND r.status IN ('pending','escalated')
			    )"
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Stamp legacy declined connections so the re-request cooldown covers them.
	 *
	 * Uses created_at as the stamp, deliberately. bn_connections has no
	 * updated_at column, and created_at is refreshed every time a declined pair
	 * is re-opened, so on a declined row it is the moment the declined request
	 * was made — always at or BEFORE the decline itself.
	 *
	 * That direction is the safe one: the derived cooldown can only expire
	 * earlier than the true one, never later, so the backfill can under-hold a
	 * pair but can never invent a hold that traps someone. Stamping NOW()
	 * instead would do exactly that — it would open a fresh 7-day window on
	 * every historical decline at upgrade time, including declines from a year
	 * ago that have long since expired.
	 *
	 * One UPDATE over rows that are already indexed by status; no per-user work.
	 *
	 * @param string $prefix Table prefix.
	 * @return void
	 */
	private static function backfill_decline_stamps( string $prefix ): void {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query(
			"UPDATE {$prefix}bn_connections
			 SET declined_at = created_at
			 WHERE status = 'declined'
			   AND declined_at IS NULL"
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Demote every indexed row whose space does not allow public reading (v37).
	 *
	 * The publicly-readable type list is asked of SpaceTypeRegistry rather than
	 * written as `type <> 'open'`, so this agrees with the indexer by construction:
	 * a site that registers a custom public type keeps its rows public here instead
	 * of having them demoted by a literal the registry never saw.
	 *
	 * The reverse direction is deliberately NOT performed: a row inside an open
	 * space may be private for its own reasons (an author's private post, a private
	 * account), and promoting it here would invent access the indexer never granted.
	 *
	 * @param string $prefix Table prefix.
	 * @return void
	 */
	private static function repair_space_content_visibility( string $prefix ): void {
		global $wpdb;

		$registry = \BuddyNext\Spaces\SpaceTypeRegistry::instance();
		$public   = array();
		foreach ( $registry->keys() as $type ) {
			if ( ! $registry->content_requires_membership( (string) $type ) ) {
				$public[] = (string) $type;
			}
		}

		// No publicly-readable type at all: every space row is private.
		$placeholders = implode( ', ', array_fill( 0, max( 1, count( $public ) ), '%s' ) );
		$params       = empty( $public ) ? array( '' ) : $public;

		// PreparedSQLPlaceholders is a false positive: the %s placeholders are built
		// into $placeholders and interpolated, so the sniff cannot see them, but every
		// type value is passed through prepare() as a bound parameter.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$prefix}bn_search_index si
				 INNER JOIN {$prefix}bn_spaces s ON s.id = si.space_id
				 SET si.visibility = 'private', si.updated_at = si.updated_at
				 WHERE si.visibility = 'public'
				   AND si.space_id > 0
				   AND s.type NOT IN ( {$placeholders} )",
				$params
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
	}

	/**
	 * Recompute every hashtag's post_count to match what the tag feed lists.
	 *
	 * Mirrors HashtagService::listable_where() for a logged-out viewer:
	 * published, public, and not inside a private/secret space.
	 *
	 * @param string $prefix Table prefix.
	 * @return void
	 */
	private static function repair_hashtag_post_counts( string $prefix ): void {
		global $wpdb;

		// The predicate comes from HashtagService, it is not written out again here.
		// This repair used to carry its own copy of the clause - the third copy in
		// the codebase - which is precisely the drift the helper exists to stop: a
		// condition added to the service would have left the repair behind, and the
		// next upgrade would have written stale numbers back over the good ones.
		$listable = \BuddyNext\Hashtags\HashtagService::public_listable_where( 'p' );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query(
			"UPDATE {$prefix}bn_hashtags h SET h.post_count = (
				SELECT COUNT(*)
				FROM {$prefix}bn_post_hashtags ph
				INNER JOIN {$prefix}bn_posts p ON p.id = ph.post_id
				WHERE ph.hashtag_id = h.id
				  AND ph.object_type = 'post'
				  {$listable}
			)"
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Queue a mirror rebuild for every searchable choice-type profile field (v30).
	 *
	 * Choice types (select, radio, and the multiselect family) are the only types
	 * whose mirror was written as an option slug rather than an option label, so
	 * they are the only ones that need re-mirroring. Each field is handed to
	 * ProfileService::rebuild_field_mirror(), which walks its value rows in keyset
	 * batches and queues the per-user reindex — nothing runs inline here.
	 *
	 * Idempotent: rebuilding a mirror that is already correct rewrites the same
	 * bytes, so a repeated maybe_upgrade() pass is harmless.
	 *
	 * @return void
	 */
	private static function schedule_choice_field_remirror(): void {
		global $wpdb;

		$profiles = buddynext_service( 'profiles' );
		if ( ! is_object( $profiles ) || ! method_exists( $profiles, 'rebuild_field_mirror' ) ) {
			return;
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$field_ids = $wpdb->get_col(
			"SELECT id FROM {$wpdb->prefix}bn_profile_fields
			  WHERE is_searchable = 1
			    AND type IN ( 'select', 'radio', 'multiselect', 'category_multiselect', 'member_type_multiselect' )"
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		foreach ( (array) $field_ids as $field_id ) {
			$profiles->rebuild_field_mirror( (int) $field_id );
		}
	}

	/**
	 * Clear default-matching nav label overrides so translated tabs render (v26).
	 *
	 * The Navigation admin used to persist a label for every tab, including core
	 * tabs the owner never renamed. Those stored labels (the admin-locale default
	 * strings) then overrode the front-end's translatable __() labels, so the rail
	 * and profile tabs showed English on a translated site. This strips any core-tab
	 * label that still equals its default; genuine renames and custom-tab labels are
	 * preserved. Compares against both the current locale and the en_US source
	 * strings so English-seeded and same-locale-seeded installs are both cleaned;
	 * any residual self-heals on the next Navigation save. Idempotent.
	 *
	 * @return void
	 */
	private static function maybe_migrate_nav_default_labels(): void {
		if ( ! class_exists( '\BuddyNext\Admin\NavManager' ) ) {
			return;
		}

		$scope_option = array(
			'main'    => 'buddynext_nav_overrides',
			'profile' => 'buddynext_nav_overrides_profile',
			'space'   => 'buddynext_nav_overrides_space',
			'mobile'  => 'buddynext_nav_overrides_mobile',
		);

		$manager   = new \BuddyNext\Admin\NavManager();
		$switch_en = get_locale() !== 'en_US' && function_exists( 'switch_to_locale' );

		foreach ( $scope_option as $scope => $option_key ) {
			$stored = get_option( $option_key, null );
			if ( ! is_array( $stored ) || empty( $stored ) ) {
				continue;
			}

			$defaults_current = $manager->default_label_map( $scope );
			$defaults_en      = $defaults_current;
			if ( $switch_en ) {
				switch_to_locale( 'en_US' );
				$defaults_en = $manager->default_label_map( $scope );
				restore_previous_locale();
			}

			$changed = false;
			foreach ( $stored as $slug => $ov ) {
				if ( ! is_array( $ov ) || ! empty( $ov['custom'] ) ) {
					continue; // Never touch custom-tab labels (they have no __() default).
				}
				$label = (string) ( $ov['label'] ?? '' );
				if ( '' === $label ) {
					continue;
				}
				$slug = (string) $slug;
				if ( (string) ( $defaults_current[ $slug ] ?? '' ) === $label
					|| (string) ( $defaults_en[ $slug ] ?? '' ) === $label
				) {
					$stored[ $slug ]['label'] = '';
					$changed                  = true;
				}
			}

			if ( $changed ) {
				update_option( $option_key, $stored );
			}
		}
	}

	/**
	 * Enqueue the one-time Unicode hashtag re-sync (schema v24 / R11).
	 *
	 * Uses Action Scheduler when present so the batch worker runs off-request;
	 * falls back to a single WP-Cron event otherwise. Guarded against duplicate
	 * scheduling so repeated maybe_upgrade() passes (before the version option
	 * lands) never stack multiple chains.
	 *
	 * @return void
	 */
	private static function schedule_hashtag_resync(): void {
		if ( function_exists( 'as_enqueue_async_action' ) ) {
			if ( CronScheduler::is_scheduled( 'buddynext_resync_hashtags' ) ) {
				return;
			}
			as_enqueue_async_action( 'buddynext_resync_hashtags', array( 0 ), 'buddynext' );
			return;
		}

		if ( ! wp_next_scheduled( 'buddynext_resync_hashtags', array( 0 ) ) ) {
			wp_schedule_single_event( time() + 30, 'buddynext_resync_hashtags', array( 0 ) );
		}
	}

	/**
	 * Normalize the seeded email-template subjects (schema v19).
	 *
	 * The original seeds mixed four subject styles (em-dash suffixes,
	 * exclamation endings, on/from phrasing) that sit side by side in a
	 * member's inbox. Converge on natural sentences with {{site_name}} woven
	 * in — and no em-dashes (site-wide content rule). Each UPDATE matches the
	 * exact former seeded string, so an owner-customized subject is NEVER
	 * overwritten. Idempotent — a re-run matches nothing.
	 *
	 * @return void
	 */
	private static function maybe_migrate_email_subjects(): void {
		global $wpdb;

		$em  = "\xE2\x80\x94"; // The former seeds used an em-dash separator.
		$map = array(
			'email_verify'                 => array( "Verify your email address {$em} {{site_name}}", 'Verify your email address on {{site_name}}' ),
			'email_change_confirm'         => array( "Confirm your new email address {$em} {{site_name}}", 'Confirm your new email address on {{site_name}}' ),
			'welcome'                      => array( 'Welcome to {{site_name}}!', 'Welcome to {{site_name}}' ),
			'bn.post_commented'            => array( "New comment on your post {$em} {{site_name}}", 'New comment on your {{site_name}} post' ),
			'bn.space_join_requested'      => array( "New join request for your space {$em} {{site_name}}", 'New join request for your {{site_name}} space' ),
			'bn.space_request_approved'    => array( "Your space join request was approved {$em} {{site_name}}", 'Your {{site_name}} space join request was approved' ),
			'bn.space_ownership_received'  => array( "You are now the owner of a space {$em} {{site_name}}", 'You are now the owner of a space on {{site_name}}' ),
			'bn.strike_issued'             => array( "A moderation action has been taken on your account {$em} {{site_name}}", 'A moderation action was taken on your {{site_name}} account' ),
			'bn.strike_warning'            => array( "Warning: your account has received multiple strikes {$em} {{site_name}}", 'Your {{site_name}} account has received multiple strikes' ),
			'bn.member_suspended'          => array( "Your account has been suspended {$em} {{site_name}}", 'Your {{site_name}} account has been suspended' ),
			'bn.appeal_resolved'           => array( "Your appeal has been reviewed {$em} {{site_name}}", 'Your {{site_name}} appeal has been reviewed' ),
			'bn.unsuspension_confirmation' => array( "Your account suspension has been lifted {$em} {{site_name}}", 'Your {{site_name}} account suspension has been lifted' ),
			'bn.new_report'                => array( "New content report awaiting review {$em} {{site_name}}", 'New content report awaiting review on {{site_name}}' ),
		);

		foreach ( $map as $type => $pair ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->query(
				$wpdb->prepare(
					"UPDATE {$wpdb->prefix}bn_email_templates SET subject = %s, updated_at = updated_at WHERE type = %s AND subject = %s",
					$pair[1],
					$type,
					$pair[0]
				)
			);
		}
	}

	/**
	 * Converge any retired 'file' profile field to 'url' (schema v14).
	 *
	 * The 'file' type rendered a URL input and its sanitiser already aliased
	 * file -> url, so this only relabels the type column; stored URL values are kept.
	 * Idempotent — a no-op once no 'file' rows remain.
	 *
	 * @return void
	 */
	private static function maybe_migrate_file_fields(): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query( "UPDATE {$wpdb->prefix}bn_profile_fields SET type = 'url' WHERE type = 'file'" );
	}

	/**
	 * Converge any legacy 'checkbox' profile field to 'boolean' (schema v16).
	 *
	 * 'checkbox' was never a registered FieldType — the engine degraded it to a
	 * text input on the profile edit form. 'boolean' is the registered
	 * equivalent and reads/writes the same '1'/'0' values, so stored member
	 * data is preserved. Idempotent — a no-op once no 'checkbox' rows remain.
	 *
	 * @return void
	 */
	private static function maybe_migrate_checkbox_fields(): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query( "UPDATE {$wpdb->prefix}bn_profile_fields SET type = 'boolean' WHERE type = 'checkbox'" );

		wp_cache_delete( 'all_fields', 'buddynext_profiles' );
	}

	/**
	 * Converge the seeded Education Start/End Year fields from 'number' to 'year'.
	 *
	 * They were seeded as bare 'number' and rendered an unbounded spinner; the
	 * registered 'year' type renders a bounded year control while storing the same
	 * plain year string, so member values are preserved. Scoped to the two seeded
	 * field_keys AND only while still 'number', so an owner who deliberately retyped
	 * them is never overridden. Idempotent — a no-op once no such rows remain
	 * (card 10285715373).
	 *
	 * @return void
	 */
	private static function maybe_migrate_year_fields(): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query( "UPDATE {$wpdb->prefix}bn_profile_fields SET type = 'year' WHERE type = 'number' AND field_key IN ( 'edu_start_year', 'edu_end_year' )" );

		wp_cache_delete( 'all_fields', 'buddynext_profiles' );
	}

	/**
	 * Converge legacy wizard-preset pseudo-types to registered types (schema
	 * v18, G7 / card 10055921163).
	 *
	 * The setup wizard used to declare field types that never existed in the
	 * FieldType registry, so resolve_type() silently degraded them all to bare
	 * text inputs:
	 *
	 *   - 'social'    -> 'url'     (URL values; gains URL validation + input)
	 *   - 'toggle'    -> 'boolean' (stores '1'/'0'; gains the real checkbox)
	 *   - 'daterange' -> 'text'    (free-form range strings; already rendered
	 *                               as text via the fallback — this makes the
	 *                               stored type honest instead of accidental)
	 *
	 * Values are preserved in every case. The preset library itself now only
	 * declares registry types with keys converged to the Installer seed, so no
	 * new rows of these types can appear. Idempotent.
	 *
	 * @return void
	 */
	private static function maybe_migrate_wizard_preset_types(): void {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query( "UPDATE {$wpdb->prefix}bn_profile_fields SET type = 'url' WHERE type = 'social'" );
		$wpdb->query( "UPDATE {$wpdb->prefix}bn_profile_fields SET type = 'boolean' WHERE type = 'toggle'" );
		$wpdb->query( "UPDATE {$wpdb->prefix}bn_profile_fields SET type = 'text' WHERE type = 'daterange'" );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		wp_cache_delete( 'all_fields', 'buddynext_profiles' );
	}

	/**
	 * Recolour the two seeded member-type badges (schema v47).
	 *
	 * `staff` was seeded #5b21b6 - deep violet, the purple/pink family the design
	 * tokens exclude by name because BN reads it as the synthetic "AI" palette -
	 * and `contributor` was seeded #0073aa, which is `Appearance::DEFAULT_BRAND`:
	 * the SENTINEL meaning "the owner has not branded anything". Both shipped as
	 * visible badges on every install.
	 *
	 * UNCONDITIONAL, and that is an owner decision rather than an oversight.
	 * These colours are owner-editable, so this overwrites a colour an owner may
	 * have chosen deliberately. The narrower option - rewrite only rows still
	 * holding the exact seeded value, leaving customised rows alone - was offered
	 * on 2026-08-30 and declined in favour of guaranteed consistency across the
	 * install base. Recorded here because the next person to read this will
	 * otherwise assume it is a bug.
	 *
	 * Scoped to the two SEEDED slugs. A member type the owner created themselves
	 * has no "new default" to migrate to and is never touched.
	 *
	 * @return void
	 */
	private static function maybe_recolour_seeded_member_types(): void {
		global $wpdb;

		$colours = array(
			'contributor' => '#1c7ed6',
			'staff'       => '#495057',
		);

		foreach ( $colours as $slug => $colour ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->update(
				$wpdb->prefix . 'bn_member_types',
				array( 'color' => $colour ),
				array( 'slug' => $slug ),
				array( '%s' ),
				array( '%s' )
			);
		}
	}

	/**
	 * Unwrap location-shaped values stranded on text-like fields (schema v46).
	 *
	 * A location field stores {address,lat,lng} JSON; a text field has no reader
	 * for that shape, so FieldType::display_text() hands the raw payload straight
	 * to the profile hero, the About panel and the directory card. Members see
	 * `{"lat": null, "lng": null, "address": "Kyoto, JP"}` printed under their own
	 * name.
	 *
	 * ProfileService::convert_field_values() has always handled this in BOTH
	 * directions, and the admin editor has always called it. The REST path did
	 * not: a type change over REST rewrote the definition and left every value
	 * encoded for the old type. That is fixed, which stops NEW cases and heals no
	 * existing one - the stranded rows sit there rendering JSON until something
	 * rewrites them, and nothing does. Found on the dev site with 11 of 13 members
	 * affected on the seeded `location` field.
	 *
	 * Deliberately keyed on the VALUE SHAPE rather than on field_key. The field
	 * this was found on is the seeded `location`, but any text-like field that was
	 * ever a location carries the same payload, and an owner may have renamed or
	 * added their own. Matching the shape repairs all of them; matching the key
	 * would repair one and leave the rest printing JSON.
	 *
	 * Narrow on purpose: only text-like fields (a `location` field is meant to
	 * hold this and is left alone), only well-formed JSON objects that actually
	 * carry an `address`. A text value that merely starts with `{` is not touched.
	 * Lossy only in the sense the downgrade already was - coordinates a text field
	 * cannot express are dropped, exactly as convert_field_values does.
	 *
	 * One bulk UPDATE, so a field with 100k values repairs without a per-row loop.
	 * Idempotent: a repaired value no longer starts with '{' and is skipped.
	 *
	 * @return void
	 */
	private static function maybe_repair_stranded_location_values(): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query(
			"UPDATE {$wpdb->prefix}bn_profile_values v
				JOIN {$wpdb->prefix}bn_profile_fields f ON f.id = v.field_id
				SET v.value = COALESCE( JSON_UNQUOTE( JSON_EXTRACT( v.value, '$.address' ) ), '' )
			  WHERE f.type IN ( 'text', 'textarea', 'url' )
				AND v.value <> ''
				AND LEFT( v.value, 1 ) = '{'
				AND JSON_VALID( v.value )
				AND JSON_EXTRACT( v.value, '$.address' ) IS NOT NULL"
		);

		wp_cache_delete( 'all_fields', 'buddynext_profiles' );
	}

	/**
	 * Rename the legacy skills-group field key interests->skills (schema v17).
	 *
	 * The original seed named the skills group's field 'interests'
	 * ("Skills / Interests"), which blocks the canonical Interests field
	 * (bn_profile_fields.field_key is table-wide UNIQUE). Values ride on
	 * field_id, so member data is untouched. Group-scoped so only the legacy
	 * shape matches, and guarded against a pre-existing custom 'skills' key
	 * (rename skipped; the seeder's INSERT IGNORE then leaves that site's own
	 * field authoritative). Idempotent — a no-op once no legacy row remains.
	 *
	 * MUST run before seed_default_profile_groups_and_fields() (see run()).
	 *
	 * @param string $p Table prefix.
	 * @return void
	 */
	private static function maybe_migrate_skills_field_key( string $p ): void {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$has_skills_key = (int) $wpdb->get_var(
			"SELECT COUNT(*) FROM `{$p}bn_profile_fields` WHERE field_key = 'skills'"
		);
		if ( $has_skills_key > 0 ) {
			return; // A 'skills' key already exists (renamed earlier, or owner-created) — nothing to converge.
		}

		$renamed = $wpdb->query(
			"UPDATE `{$p}bn_profile_fields` f
			   JOIN `{$p}bn_profile_groups` g ON g.id = f.group_id
			    SET f.field_key = 'skills', f.label = 'Skills'
			  WHERE f.field_key = 'interests'
			    AND g.group_key = 'skills'"
		);

		if ( $renamed > 0 ) {
			// Carry the search-mirror meta with the key so directory/global search
			// keeps matching until the next profile save regenerates it.
			$wpdb->query(
				"UPDATE {$wpdb->usermeta}
				    SET meta_key = 'bn_field_skills'
				  WHERE meta_key = 'bn_field_interests'"
			);
			wp_cache_delete( 'all_fields', 'buddynext_profiles' );
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Purge the orphaned onboarding-interests user meta (schema v17).
	 *
	 * The bn_interests (comma-joined labels) and bn_onboarding_interests (category
	 * IDs) keys were written by an onboarding step that was removed before anything
	 * read them; the canonical store is now the 'interests' profile field (one
	 * bn_profile_values row per picked category). delete_metadata with
	 * delete_all clears every user in one call. Idempotent.
	 *
	 * @return void
	 */
	private static function maybe_purge_orphan_interest_meta(): void {
		delete_metadata( 'user', 0, 'bn_interests', '', true );
		delete_metadata( 'user', 0, 'bn_onboarding_interests', '', true );
	}

	/**
	 * One-time cleanup: delete bn_search_index rows whose member, post or space no
	 * longer exists.
	 *
	 * Sites that removed members (or posts, spaces) before deletes cleaned the index
	 * kept those rows, so search linked to deleted things and paid one user lookup
	 * per missing member. Today's deletes remove their row; this drains the old
	 * ones. Partner types (discussion, job, ...) are left to their bridge. Batched
	 * select-then-delete by primary key so a large index is never locked long.
	 * Idempotent. Version-gated DATA purge (card 10415529534).
	 *
	 * @return void
	 */
	private static function maybe_purge_orphan_search_rows(): void {
		global $wpdb;

		$index   = $wpdb->prefix . 'bn_search_index';
		$targets = array(
			'user'  => array( $wpdb->users, 'ID' ),
			'post'  => array( $wpdb->prefix . 'bn_posts', 'id' ),
			'space' => array( $wpdb->prefix . 'bn_spaces', 'id' ),
		);

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- table names are core; $id_ph is a counted "%d,..." list; every value is bound.
		foreach ( $targets as $type => list( $table, $key ) ) {
			do {
				$ids   = array_map(
					'intval',
					$wpdb->get_col(
						$wpdb->prepare(
							"SELECT s.id FROM {$index} s LEFT JOIN {$table} t ON t.{$key} = s.object_id
							 WHERE s.object_type = %s AND t.{$key} IS NULL LIMIT 1000",
							$type
						)
					)
				);
				$found = count( $ids );
				if ( $found ) {
					$id_ph = implode( ',', array_fill( 0, $found, '%d' ) );
					$wpdb->query( $wpdb->prepare( "DELETE FROM {$index} WHERE id IN ({$id_ph})", $ids ) );
				}
			} while ( $found >= 1000 );
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
	}

	/**
	 * One-time cleanup: delete bn_reactions rows pointing at a target that no
	 * longer exists.
	 *
	 * A reaction on a comment or post that was later hard-deleted leaves an orphan
	 * row that still counts toward reaction totals. Write-time validation now blocks
	 * NEW orphans, but the pre-existing puddle needs draining. Two anti-joins over
	 * the indexed object columns (comment + post targets); media and other types are
	 * left untouched. Idempotent — a re-run finds nothing to delete. Version-gated
	 * DATA purge, not a schema change (card 10264292715).
	 *
	 * @return void
	 */
	private static function maybe_purge_orphan_reactions(): void {
		global $wpdb;

		$reactions = $wpdb->prefix . 'bn_reactions';
		$comments  = $wpdb->prefix . 'bn_comments';
		$posts     = $wpdb->prefix . 'bn_posts';

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query(
			"DELETE r FROM {$reactions} r
			 LEFT JOIN {$comments} c ON c.id = r.object_id
			 WHERE r.object_type = 'comment' AND c.id IS NULL"
		);
		$wpdb->query(
			"DELETE r FROM {$reactions} r
			 LEFT JOIN {$posts} p ON p.id = r.object_id
			 WHERE r.object_type = 'post' AND p.id IS NULL"
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * One-time cleanup: delete the legacy bn_last_active presence user_meta.
	 *
	 * All presence readers migrated to the bn_presence table (F-stage-2) and the
	 * dual-write was dropped, so the meta is now dead weight on wp_usermeta. Uses
	 * the WP metadata API with delete_all so a single call clears every user's row
	 * without a per-user loop. Idempotent — a re-run simply finds nothing to delete.
	 *
	 * @return void
	 */
	private static function maybe_drop_last_active_meta(): void {
		delete_metadata( 'user', 0, \BuddyNext\Realtime\PresenceService::META_KEY, '', true );
	}

	/**
	 * One-time convergence: fold the legacy buddynext_jetonomy_feed_sync option into
	 * the unified per-integration key buddynext_integration_jetonomy_feed.
	 *
	 * Both default ON, so only an explicit opt-out ('0') needs carrying; an absent or
	 * '1' legacy value maps to the unified default-on (no write). The legacy option is
	 * then deleted so the admin sees a single control on the Integration Display tab,
	 * never two. Idempotent — a re-run finds the option already gone and no-ops.
	 *
	 * @return void
	 */
	private static function maybe_migrate_jetonomy_feed_sync(): void {
		$legacy = get_option( 'buddynext_jetonomy_feed_sync', null );
		if ( null === $legacy ) {
			return;
		}
		if ( '0' === (string) $legacy ) {
			update_option( 'buddynext_integration_jetonomy_feed', '0', false );
		}
		delete_option( 'buddynext_jetonomy_feed_sync' );
	}

	/**
	 * Repair Jetonomy discussion links saved with their slug encoded twice.
	 *
	 * The bridge ran rawurlencode() on slugs that sanitize_title() had already
	 * percent-encoded, so a card for an emoji or accented title saved %25f0...
	 * instead of %f0... and opened "Topic not found". Only links under Jetonomy's
	 * base, and only their url fields (link_url and link_meta.url), are touched;
	 * the base comes from Jetonomy's stored setting so this also runs while
	 * Jetonomy is inactive. Batched; idempotent (a repaired link has no %25 left).
	 *
	 * @return void
	 */
	private static function maybe_migrate_jetonomy_link_encoding(): void {
		global $wpdb;

		$settings = get_option( 'jetonomy_settings', array() );
		$base     = isset( $settings['base_slug'] ) && '' !== (string) $settings['base_slug'] ? (string) $settings['base_slug'] : 'community';
		$prefix   = trailingslashit( home_url( '/' . trim( $base, '/' ) ) ) . 's/'; // bn-route-ok: Jetonomy's stored base slug.
		$table    = $wpdb->prefix . 'bn_posts';
		$last_id  = 0;

		do {
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- one-time migration; $table is the prefixed core table name.
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT id, link_url, link_meta FROM {$table} WHERE id > %d AND link_url LIKE %s AND link_url LIKE %s ORDER BY id ASC LIMIT 200",
					$last_id,
					$wpdb->esc_like( $prefix ) . '%',
					'%' . $wpdb->esc_like( '%25' ) . '%'
				)
			);
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$batch = is_array( $rows ) ? count( $rows ) : 0;
			foreach ( (array) $rows as $row ) {
				$last_id = (int) $row->id;
				$fields  = array( 'link_url' => str_replace( '%25', '%', (string) $row->link_url ) );
				$meta    = json_decode( (string) $row->link_meta, true );
				if ( is_array( $meta ) && isset( $meta['url'] ) && is_string( $meta['url'] ) ) {
					$meta['url']         = str_replace( '%25', '%', $meta['url'] );
					$fields['link_meta'] = wp_json_encode( $meta );
				}
				$wpdb->update( $table, $fields, array( 'id' => $last_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-time migration.
				\BuddyNext\Feed\PostService::flush_cache( $last_id );
			}
		} while ( 200 === $batch );
	}

	/**
	 * Move the retired Spaces-tab "Who can create spaces" option into the role map.
	 *
	 * A stored moderator/admin choice becomes the Roles & Capabilities override for
	 * buddynext-spaces/create unless the owner already set one there (that row was
	 * the rule in force). 'member' was the map default, so it needs no row.
	 *
	 * @return void
	 */
	public static function maybe_migrate_space_creation_role(): void {
		$legacy = get_option( 'buddynext_space_creation_role', null );
		if ( null === $legacy ) {
			return;
		}
		$overrides = get_option( 'bn_role_map_overrides', array() );
		$overrides = is_array( $overrides ) ? $overrides : array();
		if ( in_array( $legacy, array( 'moderator', 'admin' ), true ) && ! array_key_exists( 'buddynext-spaces/create', $overrides ) ) {
			$overrides['buddynext-spaces/create'] = $legacy;
			update_option( 'bn_role_map_overrides', $overrides, false );
		}
		delete_option( 'buddynext_space_creation_role' );
	}

	/**
	 * One-time autoload hygiene: flip historically-autoloaded options off.
	 *
	 * Per-space settings (bn_space_*) and the custom-CSS blob were created with the
	 * default autoload=on, so every one loaded into alloptions on every request —
	 * a real cost once a community has thousands of spaces. They are read on demand,
	 * never every request, so this flips them off. Idempotent and uses the WP API
	 * (correct cross-version autoload values) rather than a raw UPDATE. No-op on
	 * WP < 6.4 where the bulk helper is absent (readers are autoload-agnostic).
	 *
	 * @return void
	 */
	private static function maybe_fix_autoload(): void {
		global $wpdb;

		if ( ! function_exists( 'wp_set_options_autoload' ) ) {
			return;
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$names = $wpdb->get_col(
			"SELECT option_name FROM {$wpdb->options}
			 WHERE option_name LIKE 'bn\\_space\\_%'
			    OR option_name = 'buddynext_custom_css'"
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		if ( ! empty( $names ) ) {
			wp_set_options_autoload( $names, false );
		}
	}

	/**
	 * One-time back-fill of bn_presence from the legacy bn_last_active user_meta.
	 *
	 * Idempotent: an UPSERT keyed on user_id that only ever advances last_active
	 * (GREATEST), so re-running never regresses a fresher value the live dual-write
	 * already wrote. Runs as a single INSERT..SELECT — one bounded query even on a
	 * large site. Skips cleanly when the table or the meta key is absent.
	 *
	 * @param string $p Table prefix.
	 * @return void
	 */
	private static function maybe_backfill_presence( string $p ): void {
		global $wpdb;

		// phpcs:disable -- one-time migration query: interpolated table names, no caching by design.
		$wpdb->query(
			"INSERT INTO {$p}bn_presence (user_id, last_active)
			 SELECT user_id, CAST(meta_value AS UNSIGNED)
			 FROM {$wpdb->usermeta}
			 WHERE meta_key = '" . \BuddyNext\Realtime\PresenceService::META_KEY . "'
			   AND meta_value REGEXP '^[0-9]+\$'
			 ON DUPLICATE KEY UPDATE last_active = GREATEST(last_active, VALUES(last_active))"
		);
		// phpcs:enable
	}

	/**
	 * Run the installer.
	 *
	 * Called on register_activation_hook and on manual version upgrades.
	 */
	public static function run(): void {
		global $wpdb;

		// Detect a brand-new install before the version is stamped below, so the
		// recommended first-run defaults seed only on a genuinely fresh site —
		// never on an upgrade or reactivation.
		$is_fresh_install = false === get_option( 'buddynext_db_version', false );

		// Capture the schema version BEFORE it is stamped below, so the consent
		// clear at the end of run() can tell a pre-1.2.0 upgrade from a same-version
		// reactivation (card 10264291915).
		$stored_schema = (int) get_option( 'buddynext_schema_version', 0 );

		self::record_legacy_text_marker( $stored_schema, $is_fresh_install );

		// Create/upgrade every bn_* table. Split out so the PHPUnit bootstrap can
		// create the schema without the first-run seeds / hub pages / mu-plugin
		// that follow (which would otherwise collide with test fixtures).
		// Tables absent before this run start empty, so their one-time starter seeds are owed again: with the tables
		// dropped and the options kept, the fresh-install guard below left profile fields, member types and space
		// categories at zero for good. A table that did not exist holds no owner edits to protect.
		$bn_missing_before = $is_fresh_install ? array() : self::missing_tables();
		$bn_seed_owed      = static fn( string $table ): bool => $is_fresh_install || in_array( $table, $bn_missing_before, true );

		self::install_schema();

		self::migrate_email_template_types( $wpdb->prefix );

		// v17: MUST run before the profile seeder — it renames the legacy
		// skills-group field key interests->skills so the seeder's INSERT IGNORE
		// can never create a duplicate 'skills' field, and so the freed
		// 'interests' key is available for the canonical category_multiselect
		// field the seeder adds. Idempotent no-op on fresh installs.
		self::maybe_migrate_skills_field_key( $wpdb->prefix );

		// The starter profile schema is offered ONCE, to a new site. Re-running it
		// on every upgrade is what resurrected deleted sections: INSERT IGNORE
		// skips rows that exist, and a deleted row conflicts with nothing, so it
		// came back as if new. Same fresh-install rule as the starter space
		// categories and member types below, for the same reason.
		if ( $bn_seed_owed( 'bn_profile_groups' ) ) {
			self::seed_default_profile_groups_and_fields( $wpdb->prefix );
		}

		// Always: corrects flags on rows a site already has, and creates nothing.
		self::converge_profile_schema( $wpdb->prefix );

		self::seed_default_space( $wpdb->prefix );

		// Only claim the schema is installed if it is.
		//
		// This stamp used to be unconditional, which is what turned a failed CREATE
		// TABLE into a site that believed itself healthy forever: the version said
		// 40, the database had eight tables of forty-one, and nothing anywhere
		// disagreed. Recording the version is a claim about the database, so it has
		// to be checked against the database.
		//
		// Both the errors dbDelta reported AND a direct table count, because they
		// catch different things - dbDelta stays quiet about some failures, and a
		// table can also vanish afterwards.
		self::$schema_check_result = null;

		$missing = self::missing_tables();

		if ( array() === $missing && array() === self::$last_schema_errors ) {
			delete_option( self::SCHEMA_FAILURE_OPTION );

			// The manual update (deactivate, replace files, activate) reaches here through
			// activation, not maybe_upgrade_schema(): owe the data migrations for the
			// version this site was on before the stamp below, or they never run.
			// add_option() keeps an older owed version.
			if ( $stored_schema > 0 && $stored_schema < self::SCHEMA_VERSION ) {
				add_option( self::PENDING_MIGRATIONS_OPTION, $stored_schema, '', false );
				CronScheduler::when_ready( array( self::class, 'schedule_finish_upgrade' ) );
			}

			update_option( 'buddynext_db_version', BUDDYNEXT_VERSION );
			update_option( 'buddynext_schema_version', self::SCHEMA_VERSION );
		} else {
			// Recorded rather than thrown. Activation still completes - refusing it
			// here would leave a half-created schema behind with no way to inspect
			// it - but the version is NOT stamped, so nothing downstream mistakes
			// this for a finished install, and the detail is somewhere support can
			// read without a database dump.
			update_option(
				self::SCHEMA_FAILURE_OPTION,
				array(
					'missing'      => $missing,
					'errors'       => self::$last_schema_errors,
					'attempted_at' => time(),
					'db_server'    => $wpdb->db_version(),
					'schema'       => self::SCHEMA_VERSION,
				),
				false
			);
		}

		// The tables just changed, so the memoised presence check is stale. Stamping
		// the version above is the step that used to make a failed creation
		// permanent: it records success whether or not dbDelta achieved anything,
		// and maybe_upgrade() then believed it forever. It still stamps — the
		// version is a migration marker, not a health report — but the health is now
		// asked separately, and re-asked from scratch after this.
		self::flush_schema_check();

		// Onboarding is on by default, so activation is when it goes live: every member
		// already here is the existing community. A no-op once stamped.
		\BuddyNext\Onboarding\OnboardingService::stamp_gate_since( time() );

		// Fresh install: give the new community the full experience on day one
		// (discovery, DM, engagement surfaces, default notifications, baseline
		// spam protection). add_option never clobbers an existing value. Starter
		// space categories + member types are seeded once so the directory is not
		// empty out of the box; the owner can rename or delete them freely, and
		// the fresh-install guard means deleted ones never come back.
		if ( $is_fresh_install ) {
			RecommendedDefaults::seed();

			// Mirror BuddyNext's default OPEN registration mode onto WP core's
			// users_can_register - the same sync Settings performs on save. WP
			// ships with registration off, so without this a fresh community's
			// signup was dead while the admin screen honestly claimed "Open -
			// anyone can register" (found on the 1.0.4 dist-zip journey QA).
			// Fresh installs only: an existing site's core flag reflects a
			// deliberate owner choice and is never touched here.
			if ( false === get_option( 'buddynext_reg_mode', false ) ) {
				update_option( 'users_can_register', '1' );
			}

			// Require timestamped inbound-webhook signatures from day one.
			//
			// The legacy scheme signs the BODY alone, so the same bytes verify for
			// ever and the replay log cannot record them (the accepting branch sets
			// no digest, deliberately - without a timestamp two identical events are
			// indistinguishable from a replay). One captured grant_ability or
			// set_role call can therefore be resent indefinitely.
			//
			// Fresh installs only, and that is the whole point: an existing site has
			// senders that were built against the old scheme, and flipping this
			// underneath them turns every one of their calls into a 401 on upgrade
			// with no warning. New sites have no such senders, so they start closed
			// and never need a migration. Existing sites keep dual-accept, with the
			// deprecation warning already written to the webhook log on every legacy
			// request, until the default flips for everyone in a later release.
			add_option( 'buddynext_webhook_strict_signatures', true );
		}

		if ( $bn_seed_owed( 'bn_space_categories' ) ) {
			self::seed_starter_space_categories( $wpdb->prefix );
		}
		if ( $bn_seed_owed( 'bn_member_types' ) ) {
			self::seed_starter_member_types( $wpdb->prefix );
		}

		self::create_hub_pages();

		// Seed the strip-list mirror (autoloaded) BEFORE writing the mu-plugin. It is
		// the owner's explicit skip choices — empty on a fresh install, so isolation
		// strips nothing until the owner opts a plugin in. sync_option() keeps it
		// current at runtime.
		update_option( PluginIsolation::OPTION, (string) wp_json_encode( PluginIsolation::owner_strip_list() ), true );

		// Settle the isolation switch before the drop-in is written or removed: a
		// ZIP-upload update runs run() but not maybe_upgrade(), and a site that had
		// configured route isolation under the old default-ON build keeps it on.
		// Sentinel-guarded to run once.
		self::maybe_preserve_isolation_state();

		self::install_mu_plugin();

		// Run the cron migration on the ACTIVATION path too, not only through
		// maybe_upgrade(). A ZIP-upload update (deactivate -> replace -> activate)
		// calls run() directly, which stamps buddynext_schema_version, so the later
		// admin_init maybe_upgrade() early-returns and its run_cron_migration() never
		// fires. That left an upgraded site with the retired legacy nudge events, the
		// brief bn_onboarding_nudges table, and the idle publish sweep still around
		// (cards 10264295353 / 10264291719). run_cron_migration() is idempotent and
		// each step guards on the current schedule/table state, so calling it here on
		// every activation — fresh or upgrade — is safe. On the update path run()
		// is reached at init:0, before Action Scheduler's data store (init:1), so the
		// as_* calls wait for it; on activation it is ready and this runs inline.
		CronScheduler::when_ready( array( CronScheduler::class, 'run_cron_migration' ) );

		// Same activation gap for the tracking-consent clear (card 10264291915): a
		// ZIP-upload update or a deactivate/reactivate runs run() but not
		// maybe_upgrade() (whose early-return skips it once the schema matches), so a
		// pre-1.2.0 site that wrote allowed:true without consent would keep it. Run it
		// here with the schema captured BEFORE the stamp above; it is scoped to a
		// pre-1.2.0 upgrade and is idempotent.
		self::maybe_clear_unconsented_tracking( $stored_schema );

		CronScheduler::when_ready( array( \BuddyNext\Search\SearchService::class, 'schedule_reindex_all' ) );

		// Activation and a version change both reach run(): owe the after-activation
		// pass (nudge restore, requeue of kept jobs that failed while the plugin was off).
		CronScheduler::flag_requeue();
	}

	/**
	 * Create/upgrade all bn_* tables (schema only — no seeds, hub pages, or
	 * mu-plugin). Idempotent: dbDelta skips tables already at the correct schema.
	 *
	 * Split out from run() so the PHPUnit bootstrap can create the tables in the
	 * test DB without the first-run seed data (default space, member types, …)
	 * that would otherwise collide with per-test fixtures.
	 *
	 * @param bool $force Converge even under the PHPUnit harness. Used by the test
	 *                    bootstrap and by the tests that assert convergence itself;
	 *                    see the guard below for why everything else must not.
	 * @return void
	 */
	public static function install_schema( bool $force = false ): void {
		global $wpdb;

		// Under the PHPUnit harness, do not re-converge a schema that is already
		// complete.
		//
		// WP_UnitTestCase rewrites every `CREATE TABLE` into `CREATE TEMPORARY
		// TABLE` (abstract-testcase.php, the `_create_temporary_tables` query
		// filter). So when dbDelta runs INSIDE a test and decides a table needs
		// creating, it does not create that table - it creates a TEMPORARY shadow of
		// it on this connection, which hides the real one and makes its definition
		// change underneath the open transaction. Every subsequent statement in that
		// test then fails with "Table definition has changed, please retry
		// transaction", and anything reading a row it just wrote gets null back.
		//
		// 157 test files call `Installer::run()`, so this fired constantly and its
		// damage landed on whichever test ran next: the same tree produced different
		// failures on consecutive runs while every one of those tests passed alone.
		// It is invisible in a schema dump, because temporary tables are not dumped -
		// which is why a before/after comparison of the real schema shows nothing but
		// AUTO_INCREMENT drift.
		//
		// Scoped to the harness deliberately. The equivalent production guard would
		// have to key on the stamped SCHEMA_VERSION, and this file's own history
		// records that version sitting unchanged for 142 commits - so in production
		// it could skip a real upgrade. There is already a WP_TESTS_DOMAIN branch a
		// few lines below, for the same class of reason.
		//
		// `missing_tables()` and not `schema_intact()`: the latter memoises in a
		// static that outlives a test, which is the wrong thing to trust here.
		// $force is how a caller says "converge, I mean it": the test bootstrap
		// (which must build the schema before any transaction opens) and the two
		// tests that exist to prove convergence happens at all. Everything else -
		// including the 157 set_up() calls that only want the tables to be there -
		// gets the no-op.
		if ( ! $force && defined( 'WP_TESTS_DOMAIN' ) && array() === self::missing_tables() ) {
			return;
		}

		// A server that cannot host the schema is not asked to try.
		//
		// Recorded and returned rather than fataled: run() is reached from
		// maybe_upgrade() on admin_init, and wp_die() there would take out wp-admin
		// on a site whose only problem is an old database. The activation hook is
		// where the refusal is user-facing; here it is a no-op with a paper trail.
		$unsupported = self::unsupported_db_reason();

		if ( '' !== $unsupported ) {
			update_option(
				self::SCHEMA_FAILURE_OPTION,
				array(
					'missing'      => self::missing_tables(),
					'errors'       => array( 'server' => $unsupported ),
					'attempted_at' => time(),
					'db_server'    => $wpdb->db_version(),
					'schema'       => self::SCHEMA_VERSION,
				),
				false
			);

			return;
		}

		$charset = $wpdb->get_charset_collate();

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		// v11: reshape a pre-existing bn_space_meta table to the canonical WP-meta
		// shape BEFORE dbDelta runs. Pro shipped this table first with a bespoke
		// schema (id PK, space_id) that the native metadata API can't use; Free now
		// owns it. Running first means dbDelta then sees a canonical table and does
		// not add a duplicate meta_id column. No-op on fresh installs (table absent).
		self::maybe_reshape_space_meta( $wpdb->prefix );

		// v66: bn_spaces.name narrows to 100 characters. Shorten any longer name
		// first, or strict SQL mode refuses the column change dbDelta is about to make.
		self::maybe_shorten_space_names( $wpdb->prefix );

		// v67: two indexes the schema stopped declaring are still on sites that
		// upgraded from before. dbDelta adds keys and never drops them.
		self::maybe_drop_redundant_indexes( $wpdb->prefix );

		// v68: media attached to a followers-only or connections-only post, or to a
		// post in a private space, was stored wider than the post. New uploads are
		// right; files already on the site are narrowed once, in the background.
		\BuddyNext\Bridges\WPMediaVerseBridge::maybe_queue_privacy_repair();

		// Suppress echo of DB errors during schema creation so that WP-CLI
		// and browser activation do not see unexpected HTML output from dbDelta.
		//
		// Suppressing the ECHO is right. Discarding the RESULT was not: a CREATE
		// TABLE that failed left no trace anywhere, and run() stamped the schema
		// version immediately afterwards, so the site recorded a complete install it
		// did not have. That is the state a customer reached on MariaDB 5.5 - schema
		// version 40, eight tables of forty-one, posting returning HTTP 201 and
		// writing nothing, and support reverse-engineering it from the database.
		//
		// So the error is still kept off the screen, and now also kept.
		$errors = array();

		$wpdb->suppress_errors( true );
		foreach ( self::schema( $wpdb->prefix, $charset ) as $sql ) {
			// Compare against the previous value rather than blanking it first.
			// Clearing $wpdb->last_error would stomp state this method does not own,
			// and it is not needed: a NEW error is one that differs from the last.
			$before = (string) $wpdb->last_error;

			dbDelta( $sql );

			$after = (string) $wpdb->last_error;

			// A "Duplicate key name" is NOT an install failure: the index already
			// exists. dbDelta cannot ALTER an index, so when a key's declaration has
			// widened away from the one already on the table (dir_name / reply_lookup
			// mid-upgrade), dbDelta re-issues the ADD and MySQL refuses with this
			// error — while the key is present the whole time. Recording it withheld
			// the version stamp for an index maybe_widen_indexes() then recreated
			// correctly in the SAME pass, and armed the one-hour back-off (card
			// 10320726618). The honesty check after maybe_widen_indexes() re-records a
			// real failure if a widen we own did not actually take; a genuinely
			// missing table/column still records here.
			if ( '' !== $after && $after !== $before && ! self::schema_error_is_benign( $after ) ) {
				$table            = preg_match( '/CREATE TABLE ([a-z0-9_]+)/i', $sql, $m ) ? $m[1] : '?';
				$errors[ $table ] = $after;
			}
		}
		$wpdb->suppress_errors( false );

		// Idempotent column back-fills for existing installs. dbDelta handles
		// most additive changes, but enum/charset edge cases on older MySQL can
		// silently skip new columns — so we guard each add with an
		// INFORMATION_SCHEMA existence check. Safe to run on every activation.
		self::maybe_alter_tables( $wpdb->prefix );

		// v68 also: the shipped Contributor badge moves to the readable shade on a
		// site that still has the colour BuddyNext gave it. An owner's own colour
		// is left alone (and its text is kept readable when it is printed). After
		// dbDelta, so a fresh install has the table before it is written to.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update(
			$wpdb->prefix . 'bn_member_types',
			array( 'color' => '#1971c2' ),
			array(
				'slug'  => 'contributor',
				'color' => '#1c7ed6',
			)
		);

		// Widen indexes whose column set changed in a later schema. dbDelta only
		// CREATES a missing index; it cannot alter one already present, so a widened
		// index has to be dropped and recreated directly. Runs AFTER the column
		// back-fills so any column a widened index references already exists.
		self::maybe_widen_indexes( $wpdb->prefix );

		// Honesty check for the benign "Duplicate key name" filter in the dbDelta
		// loop above: those errors were dropped because maybe_widen_indexes() owns the
		// widened indexes and has just recreated them. If a widen it was meant to
		// apply did NOT take — the index still exists but predates its widening column
		// — the schema really is wrong, so record it as a genuine failure and let
		// run() withhold the version stamp. Only fires when the table and column both
		// exist (an upgrade), so a fresh install whose CREATE TABLE already carries
		// the full index never trips it.
		foreach ( self::index_widenings( $wpdb->prefix ) as $bn_widening ) {
			list( $bn_wtable, $bn_windex, , $bn_wadded ) = $bn_widening;
			if ( self::index_exists( $bn_wtable, $bn_windex )
				&& self::column_exists( $bn_wtable, $bn_wadded )
				&& ! self::index_covers_column( $bn_wtable, $bn_windex, $bn_wadded ) ) {
				$errors[ $bn_wtable ] = sprintf( "Index '%s' was not widened to cover '%s'", $bn_windex, $bn_wadded );
			}
		}

		self::$last_schema_errors = $errors;

		// FULLTEXT index for the search service. Skipped under the PHPUnit harness:
		// WP_UnitTestCase wraps each test in a transaction that is rolled back, and
		// InnoDB FULLTEXT does not index uncommitted rows, so MATCH ... AGAINST would
		// never see fixtures inserted inside a test. With no index present,
		// SearchService::has_fulltext_index() returns false and the transaction-safe
		// LIKE fallback runs instead. Errors are suppressed so older engines without
		// FULLTEXT support still activate.
		$wpdb->suppress_errors( true );
		if ( defined( 'WP_TESTS_DOMAIN' ) ) {
			// Test env: actively DROP the index (not just skip creating it) so a DB
			// that already has it from an earlier run still routes through the
			// transaction-safe LIKE path.
			//
			// Guarded on the index actually existing, and that guard is what keeps
			// the suite deterministic. `ALTER TABLE` forces an IMPLICIT COMMIT in
			// MySQL whether or not it changes anything, and that commit ends the
			// transaction WP_UnitTestCase wraps every test in - so everything the
			// test had written became permanent and the rollback at tear_down had
			// nothing left to undo. 157 test files call `Installer::run()`, so rows
			// escaped constantly and landed on whichever test ran next: the same
			// tree produced different failures on consecutive runs while every one
			// of those tests passed in isolation.
			//
			// This used to run unconditionally, on the reasoning that "DROP is a
			// harmless no-op when absent". That was true of the SCHEMA and false of
			// the TRANSACTION - so the two ALTERs added to make the harness work are
			// precisely what broke the harness's isolation.
			// SQL kept literal per index - an index name is an identifier and cannot
			// be a prepare() placeholder, so interpolating one would only trade a
			// real guarantee for a silenced sniff.
			if ( self::index_exists( $wpdb->prefix . 'bn_search_index', 'ft_search' ) ) {
				$wpdb->query( "ALTER TABLE {$wpdb->prefix}bn_search_index DROP INDEX ft_search" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
			}

			if ( self::index_exists( $wpdb->prefix . 'bn_search_index', 'ft_search_members' ) ) {
				$wpdb->query( "ALTER TABLE {$wpdb->prefix}bn_search_index DROP INDEX ft_search_members" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
			}
		} else {
			$wpdb->query( "ALTER TABLE {$wpdb->prefix}bn_search_index ADD FULLTEXT KEY ft_search (title, content)" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
			// MATCH() must name exactly one FULLTEXT index's column list, so the members tier
			// gets its own. This is what lets the logged-in query OR a second MATCH in without
			// the anonymous query ever naming the column.
			$wpdb->query( "ALTER TABLE {$wpdb->prefix}bn_search_index ADD FULLTEXT KEY ft_search_members (content_members)" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
		}
		$wpdb->suppress_errors( false );
	}

	/**
	 * Apply idempotent column additions to existing tables.
	 *
	 * Each ALTER is guarded by an INFORMATION_SCHEMA column-existence check so
	 * the routine is safe to run on every activation/upgrade without erroring
	 * on installs that already have the column. New columns are added here (not
	 * relied on through dbDelta alone) because dbDelta cannot always alter a
	 * pre-existing table reliably across MySQL/MariaDB versions.
	 *
	 * @param string $p Table prefix.
	 * @return void
	 */
	private static function maybe_alter_tables( string $p ): void {
		global $wpdb;

		// Per-table additive column back-fills. Each clause is a hardcoded
		// constant; table names are built from $wpdb->prefix — no untrusted input.
		$table_columns = array(
			// Schema-parity columns for the unified taxonomy editor (v4).
			// Categories gain colour/icon/directory-visibility to match bn_member_types.
			// Denormalized activity stamp for the spaces roster (owner: no way to
			// tell alive from dead spaces at the 20-30k design target). Written on
			// space-post create; backfilled once below.
			'bn_spaces'           => array(
				'last_active_at' => 'ADD COLUMN last_active_at DATETIME NULL DEFAULT NULL',
			),
			'bn_space_categories' => array(
				'color'       => "ADD COLUMN color VARCHAR(7) NOT NULL DEFAULT '#0073aa'",
				'text_color'  => "ADD COLUMN text_color VARCHAR(7) NOT NULL DEFAULT '#ffffff'",
				'icon_svg'    => 'ADD COLUMN icon_svg MEDIUMTEXT NULL',
				'show_in_dir' => 'ADD COLUMN show_in_dir TINYINT(1) NOT NULL DEFAULT 1',
				'level'       => "ADD COLUMN level VARCHAR(8) NOT NULL DEFAULT 'both'",
			),
			// v5: a flat field can be surfaced on the registration form.
			// v16: load-bearing fields (bio/headline/location) are marked is_system
			// so they cannot be deleted out from under search + directory + hero.
			// v41: the signed webhook records the signature it accepted, so a
			// replay of a captured request can be recognised and refused. Null on
			// every row written before v41 and on in-process grants, which carry no
			// signature to replay.
			'bn_webhook_log'      => array(
				'signature' => 'ADD COLUMN signature CHAR(64) DEFAULT NULL',
			),
			'bn_profile_fields'   => array(
				'show_on_register' => 'ADD COLUMN show_on_register TINYINT(1) NOT NULL DEFAULT 0',
				// Which fields the profile hero renders in its meta row, and in what
				// order (sort_order) — data-driven so an owner controls the header
				// instead of a hardcoded key list. Seeded on for the default hero
				// fields by converge_seeded_field_flags(); read via
				// ProfileService::hero_fields().
				'show_in_header'   => 'ADD COLUMN show_in_header TINYINT(1) NOT NULL DEFAULT 0',
				'is_system'        => 'ADD COLUMN is_system TINYINT(1) NOT NULL DEFAULT 0',
				// v18 (G1): owner-authored help text (rendered under the label on
				// edit + signup) and input placeholder. Empty = render nothing.
				'description'      => 'ADD COLUMN description VARCHAR(255) DEFAULT NULL',
				'placeholder'      => 'ADD COLUMN placeholder VARCHAR(255) DEFAULT NULL',
				// v75: owner-chosen width on the edit and sign-up forms. 'auto' keeps
				// the by-type layout (FieldType::layout_width()).
				'width'            => "ADD COLUMN width VARCHAR(8) NOT NULL DEFAULT 'auto'",
				// v80: Off hides the field from members and keeps its values.
				'is_active'        => 'ADD COLUMN is_active TINYINT(1) NOT NULL DEFAULT 1',
			),
			// v75: optional intro shown above the group's fields on the edit and
			// sign-up forms. Empty = nothing renders.
			'bn_profile_groups'   => array(
				'intro' => 'ADD COLUMN intro TEXT NULL',
			),

			// Members-tier searchable content, kept in its OWN column so it can never be
			// matched for a visitor who is not logged in.
			//
			// A member row carries a single `visibility`, and it is 'public' — so anything
			// written into `content` is matchable by an anonymous searcher. A profile field
			// marked searchable but visible only to MEMBERS therefore could not be indexed at
			// all, and was silently dropped: the owner ticked "searchable", saved, and nothing
			// ever told them the box could not work (Zoho #40859).
			//
			// Splitting the tiers by COLUMN rather than by row keeps the privacy boundary
			// structural: the anonymous query never names this column, so there is no filter
			// to get wrong. `content` stays exactly what it was — public values only.
			'bn_search_index'     => array(
				'content_members' => 'ADD COLUMN content_members LONGTEXT DEFAULT NULL',
			),
		);

		// Per-table additive index back-fills. dbDelta cannot reliably add a KEY
		// to a pre-existing table across MySQL/MariaDB versions, so each new index
		// is added here via a guarded ALTER. Each clause is a hardcoded constant;
		// table names are built from $wpdb->prefix — no untrusted input.
		$table_indexes = array(
			// v11: index sub-space lookups (WHERE parent_id = ?) and roster
			// pagination (WHERE space_id = ? AND status = ? ORDER BY joined_at) so
			// neither scans/filesorts at 50k members.
			'bn_spaces'         => array(
				'parent'       => 'ADD KEY parent (parent_id)',
				// v12: the directory browses ROOTS ordered by one of a few sorts
				// (WHERE parent_id IS NULL ORDER BY <col>). Without a (parent_id,<col>)
				// composite each sort filesorts every load — fatal at 20-30k
				// member-created spaces per site. Index the directory sorts on the shape
				// the query REALLY has (captured off the wire, card 10312614032):
				// WHERE is_archived = 0 AND type IN (listed types) [AND parent_id IS NULL]
				// ORDER BY <col>, id.
				// The "Include sub-spaces" toggle drops the parent_id predicate, so a
				// parent_id-led index could not serve that view at all - it filesorted
				// every sort at scale - and even the roots (parent_id IS NULL) view's
				// Newest sort filesorted because the optimizer preferred dir_active over
				// the created_at index. A space and a sub-space are the same object, so
				// both views must scale. is_archived = 0 is an equality present in BOTH
				// shapes, so leading with it lets ONE index serve roots and all-spaces
				// alike: the order column comes next, id is the stable tie-break, and
				// parent_id IS NULL / the type negation apply as residuals with no
				// filesort. EXPLAIN at 6k spaces: every sort, both views -> index scan,
				// no filesort. Redefined from the old (parent_id, ...) form on existing
				// installs by maybe_widen_indexes(); child (parent_id = X) lookups keep
				// their own `parent` index.
				'dir_popular'  => 'ADD KEY dir_popular (is_archived, member_count, id)',
				// FULL name column + id, never a name(150) PREFIX: a prefix index cannot
				// satisfy ORDER BY name (MySQL cannot order by a truncated value).
				'dir_name'     => 'ADD KEY dir_name (is_archived, name, id)',
				// "Newest": ORDER BY created_at DESC, id DESC. created_at is immutable
				// after insert, so this index is write-once.
				'dir_recent'   => 'ADD KEY dir_recent (is_archived, created_at, id)',
				// "Active": ORDER BY last_active_at DESC, created_at DESC, id DESC.
				// last_active_at is maintained on a new space post and (throttled to one
				// write / 5 min / space) on a comment on a space post. created_at + id
				// trail so the full ORDER BY (incl. the NULLs-last / same-timestamp
				// tie-break) is a filesort-free index scan at 30k spaces.
				'dir_active'   => 'ADD KEY dir_active (is_archived, last_active_at, created_at, id)',
				// The wp-admin Spaces list is a DIFFERENT access pattern from the
				// front-end directory above: it does not scope by parent_id, so none
				// of the (parent_id, …) composites can serve it. Its leading column
				// is `type` (the filter segments) and it orders by created_at or
				// last_active_at — all three unindexed, so every admin page load
				// filesorted the whole table. Fine at 10k spaces, not at 100k.
				//
				// (type, created_at) serves the filtered list AND its ORDER BY from
				// one index; admin_recent serves the unfiltered default sort;
				// admin_active serves the "Recently active" sort.
				'admin_type'   => 'ADD KEY admin_type (type, created_at)',
				'admin_recent' => 'ADD KEY admin_recent (created_at)',
				'admin_active' => 'ADD KEY admin_active (last_active_at)',
			),
			// v76: one type of a space's cards (its articles), newest first.
			'bn_posts'          => array(
				'space_type_feed' => 'ADD KEY space_type_feed (space_id, type, status, created_at)',
			),
			'bn_space_members'  => array(
				'space_status' => 'ADD KEY space_status (space_id, status, joined_at)',
			),
			// v16: the people-matching index. "Members with value X for field F"
			// (e.g. a category-valued interests field) becomes an exact
			// (field_id, value) range scan instead of a full-table walk. The
			// value column is LONGTEXT, so the index takes a 20-char prefix —
			// exact enough for numeric IDs and short slugs.
			'bn_profile_values' => array(
				'field_value' => 'ADD KEY field_value (field_id, value(20))',
			),
			// v41: the replay check looks up one signature inside a short time
			// window on every signed webhook call, so it must not scan the log.
			'bn_webhook_log'    => array(
				'signature' => 'ADD KEY signature (signature)',
			),
		);

		// Per-table ENUM widenings. Additive like the two passes above, but a
		// different shape: an ENUM gains a value through MODIFY COLUMN, not ADD,
		// so it needs its own guard — "does the column's type already list this
		// value?" — rather than column_exists().
		//
		// This matters more than it looks. MySQL does not reject a write of a value
		// the ENUM does not list: on a non-strict server (this one, and most shared
		// hosts) the UPDATE returns success and the row silently stores an EMPTY
		// STRING. A post whose status became '' is in no feed, no moderation tab
		// and no admin filter, with no error logged anywhere. So the widening has
		// to land before anything writes the new value.
		//
		// Each new value is APPENDED to the list, never inserted — that is the
		// condition for ALGORITHM=INSTANT on MySQL 8, and bn_posts is the biggest
		// table we have.
		$table_enums = array(
			// under_review: auto-hidden by the report threshold, as distinct from
			// pre-moderation's 'pending'. See PostService::STATUSES.
			'bn_posts' => array(
				'status' => array(
					'value'  => 'under_review',
					'clause' => "MODIFY COLUMN status ENUM('published','draft','pending','scheduled','deleted','under_review') NOT NULL DEFAULT 'published'",
				),
			),
		);

		$wpdb->suppress_errors( true );
		foreach ( $table_enums as $table_slug => $columns ) {
			$table = $p . $table_slug;
			foreach ( $columns as $column => $spec ) {
				if ( self::enum_has_value( $table, $column, $spec['value'] ) ) {
					continue;
				}

				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$wpdb->query( "ALTER TABLE `{$table}` {$spec['clause']}" ); // gate-ok: schema DDL on the plugin's own table; table, column clause and index names come from the hard-coded schema map in this class, never input, and identifiers cannot be bound by prepare().
			}
		}
		foreach ( $table_columns as $table_slug => $columns ) {
			$table = $p . $table_slug;
			foreach ( $columns as $column => $clause ) {
				if ( self::column_exists( $table, $column ) ) {
					continue;
				}

				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$wpdb->query( "ALTER TABLE `{$table}` {$clause}" ); // gate-ok: schema DDL on the plugin's own table; table, column clause and index names come from the hard-coded schema map in this class, never input, and identifiers cannot be bound by prepare().
			}
		}
		foreach ( $table_indexes as $table_slug => $indexes ) {
			$table = $p . $table_slug;
			foreach ( $indexes as $index => $clause ) {
				if ( self::index_exists( $table, $index ) ) {
					continue;
				}

				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$wpdb->query( "ALTER TABLE `{$table}` {$clause}" ); // gate-ok: schema DDL on the plugin's own table; table, column clause and index names come from the hard-coded schema map in this class, never input, and identifiers cannot be bound by prepare().
			}
		}
		$wpdb->suppress_errors( false );
	}

	/**
	 * Recreate indexes whose column set widened in a later schema.
	 *
	 * WordPress's dbDelta only ever CREATES a missing index; it cannot alter one
	 * already present. So when a shipped index gains a column (here
	 * bn_comments.reply_lookup went from (parent_id, is_deleted) to
	 * (parent_id, is_deleted, is_hidden) in schema 58), dbDelta on an existing
	 * install could never apply the change: it
	 * kept re-issuing the ADD on every maybe_upgrade() — which runs on admin_init —
	 * and the wider index the reply-visibility query needs was never in place. That
	 * is both the idempotence failure (dbDelta never converges) and a hot-path cost
	 * (a failed ALTER every admin request).
	 *
	 * Each entry drops the stale index and recreates it in one atomic ALTER, only
	 * when it exists but does not yet cover the added column. No-op on a fresh
	 * install (dbDelta creates the index at full width) and on one already widened.
	 * Runs after {@see maybe_alter_tables()} so the referenced column exists.
	 *
	 * @param string $p Table prefix.
	 * @return void
	 */
	/**
	 * Whether a dbDelta error is benign — a condition install_schema() must NOT
	 * record as a schema failure (which would withhold the version stamp and arm
	 * the one-hour back-off).
	 *
	 * "Duplicate key name" is the only such case: it means the index already
	 * EXISTS, so nothing is missing. dbDelta cannot ALTER an index, so once a key's
	 * declared columns widen away from the one already on the table (dir_name,
	 * reply_lookup mid-upgrade) dbDelta re-issues the ADD and MySQL refuses with
	 * this error — while the key is present throughout, and maybe_widen_indexes()
	 * recreates it in the SAME pass. A genuinely missing table or column produces a
	 * different error and stays a real failure. The honesty check after
	 * maybe_widen_indexes() still catches a widen that did not take (card
	 * 10320726618).
	 *
	 * @param string $error The MySQL error text captured after a dbDelta pass.
	 * @return bool True when the error must not count as a schema failure.
	 */
	private static function schema_error_is_benign( string $error ): bool {
		return 1 === preg_match( '/Duplicate key name/i', $error );
	}

	/**
	 * The indexes whose declared column set widened in a later schema.
	 *
	 * One source of truth, shared by maybe_widen_indexes() (which recreates them) and
	 * install_schema()'s post-pass honesty check (which confirms the recreate took).
	 * Each entry is [ fully-prefixed table, index name, full column list, the column
	 * whose late addition widened it ].
	 *
	 * @param string $p Table prefix.
	 * @return array<int,array{0:string,1:string,2:array<int,string>,3:string}>
	 */
	private static function index_widenings( string $p ): array {
		// table => [ index, [columns...], the column whose late addition widened it ].
		return array(
			array( $p . 'bn_comments', 'reply_lookup', array( 'parent_id', 'is_deleted', 'is_hidden' ), 'is_hidden' ),
			// The four directory-sort indexes were re-led on is_archived (from the old
			// parent_id lead) so ONE index set serves both the roots-only default and the
			// Include-sub-spaces view of the directory, filesort-free at scale — a space
			// and a sub-space are the same object (card 10312614032). Recreated on
			// existing installs here (dbDelta cannot alter an index); detected by the
			// absence of is_archived from the current index. `id` trails every one for a
			// stable pagination tie-break.
			array( $p . 'bn_spaces', 'dir_popular', array( 'is_archived', 'member_count', 'id' ), 'is_archived' ),
			array( $p . 'bn_spaces', 'dir_name', array( 'is_archived', 'name', 'id' ), 'is_archived' ),
			array( $p . 'bn_spaces', 'dir_recent', array( 'is_archived', 'created_at', 'id' ), 'is_archived' ),
			array( $p . 'bn_spaces', 'dir_active', array( 'is_archived', 'last_active_at', 'created_at', 'id' ), 'is_archived' ),
		);
	}

	/**
	 * Recreate any index whose declared column set widened in a later schema.
	 *
	 * A widened index has to be dropped and recreated directly, because dbDelta only
	 * CREATES a missing index and cannot alter one already present. Shares its target
	 * list with install_schema()'s post-pass honesty check via {@see index_widenings()}.
	 *
	 * @param string $p Table prefix.
	 * @return void
	 */
	private static function maybe_widen_indexes( string $p ): void {
		global $wpdb;

		$widenings = self::index_widenings( $p );

		foreach ( $widenings as $w ) {
			list( $table, $index, $columns, $added ) = $w;

			// Only act when the index is present but predates the added column, and
			// the column itself exists (so the recreate cannot reference a missing one).
			if ( ! self::index_exists( $table, $index )
				|| ! self::column_exists( $table, $added )
				|| self::index_covers_column( $table, $index, $added ) ) {
				continue;
			}

			// Index/column names are identifiers, not prepare() placeholders; every
			// part here is a hardcoded constant, so there is no untrusted input.
			$cols = implode( ', ', $columns );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->query( "ALTER TABLE `{$table}` DROP INDEX `{$index}`, ADD KEY `{$index}` ({$cols})" ); // gate-ok: schema DDL on the plugin's own table; table, column clause and index names come from the hard-coded schema map in this class, never input, and identifiers cannot be bound by prepare().
		}
	}

	/**
	 * Drop two indexes that are the exact leftmost part of another index.
	 *
	 * `bn_follows.following` (following_id, status) is covered by `pending_inbox`
	 * and `bn_reactions.object_reactions` by `object_recent`. Neither is in the
	 * schema any more, so a fresh install never has them; an upgraded site kept
	 * both and paid an extra index write on every follow and every reaction.
	 * Each is dropped only when it exists and its covering index is in place,
	 * so the step does nothing afterwards and never leaves a query uncovered.
	 *
	 * @param string $p Table prefix.
	 * @return void
	 */
	private static function maybe_drop_redundant_indexes( string $p ): void {
		global $wpdb;

		$redundant = array(
			array( $p . 'bn_follows', 'following', 'pending_inbox' ),
			array( $p . 'bn_reactions', 'object_reactions', 'object_recent' ),
		);
		foreach ( $redundant as list( $table, $index, $covering ) ) {
			if ( self::index_exists( $table, $index ) && self::index_exists( $table, $covering ) ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- fixed table and index names.
				$wpdb->query( "ALTER TABLE `{$table}` DROP INDEX `{$index}`" ); // gate-ok: schema DDL on the plugin's own table; table, column clause and index names come from the hard-coded schema map in this class, never input, and identifiers cannot be bound by prepare().
			}
		}
	}

	/**
	 * Cut space names longer than the column allows from schema 66 on.
	 *
	 * The space form has always refused a name over 100 characters, so a longer
	 * one can only have come from an importer or code calling the service
	 * directly. Runs only while the column is still wider than 100, so it does
	 * one small UPDATE on the upgrade and nothing afterwards. No-op on a fresh
	 * install (table absent).
	 *
	 * @param string $p Table prefix.
	 * @return void
	 */
	private static function maybe_shorten_space_names( string $p ): void {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from the prefix.
		$width = (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT CHARACTER_MAXIMUM_LENGTH FROM INFORMATION_SCHEMA.COLUMNS
				 WHERE TABLE_SCHEMA = %s AND TABLE_NAME = %s AND COLUMN_NAME = %s
				 LIMIT 1',
				DB_NAME,
				$p . 'bn_spaces',
				'name'
			)
		);

		if ( $width > 100 ) {
			$wpdb->query( "UPDATE {$wpdb->prefix}bn_spaces SET name = LEFT( name, 100 ) WHERE CHAR_LENGTH( name ) > 100" );
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Whether an ENUM column already permits a given value.
	 *
	 * Reads COLUMN_TYPE (e.g. `enum('published','draft')`) and looks for the
	 * quoted value, so the check is exact rather than a substring match that
	 * would also fire on a longer value ending in the same characters.
	 *
	 * Returns true when the column cannot be found, so a missing table on a
	 * half-installed site skips the ALTER rather than running it blind.
	 *
	 * @param string $table  Fully-prefixed table name.
	 * @param string $column Column name to check.
	 * @param string $value  ENUM value to look for.
	 * @return bool
	 */
	private static function enum_has_value( string $table, string $column, string $value ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$type = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COLUMN_TYPE FROM INFORMATION_SCHEMA.COLUMNS
				 WHERE TABLE_SCHEMA = %s AND TABLE_NAME = %s AND COLUMN_NAME = %s
				 LIMIT 1',
				DB_NAME,
				$table,
				$column
			)
		);

		if ( null === $type ) {
			return true;
		}

		return false !== strpos( (string) $type, "'" . $value . "'" );
	}

	/**
	 * Whether a column exists on a table, via INFORMATION_SCHEMA.
	 *
	 * @param string $table  Fully-prefixed table name.
	 * @param string $column Column name to check.
	 * @return bool
	 */
	private static function column_exists( string $table, string $column ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$found = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
				 WHERE TABLE_SCHEMA = %s AND TABLE_NAME = %s AND COLUMN_NAME = %s
				 LIMIT 1',
				DB_NAME,
				$table,
				$column
			)
		);

		return null !== $found;
	}

	/**
	 * Whether a named index exists on a table, via INFORMATION_SCHEMA.
	 *
	 * Mirrors {@see column_exists()} so {@see maybe_alter_tables()} can add a KEY
	 * idempotently (dbDelta cannot reliably alter indexes on a pre-existing table).
	 *
	 * @param string $table Fully-prefixed table name.
	 * @param string $index Index name to check.
	 * @return bool
	 */
	private static function index_exists( string $table, string $index ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$found = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT INDEX_NAME FROM INFORMATION_SCHEMA.STATISTICS
				 WHERE TABLE_SCHEMA = %s AND TABLE_NAME = %s AND INDEX_NAME = %s
				 LIMIT 1',
				DB_NAME,
				$table,
				$index
			)
		);

		return null !== $found;
	}

	/**
	 * Whether a named index on a table already covers a given column.
	 *
	 * Lets a fixup tell an index that needs widening (a column added to it in a
	 * later schema) from one already carrying that column, so the drop-and-recreate
	 * only fires when it actually has to. dbDelta cannot alter an existing index, so
	 * widening one on a pre-existing table has to be done directly.
	 *
	 * @param string $table  Fully-prefixed table name.
	 * @param string $index  Index name.
	 * @param string $column Column the index should include.
	 * @return bool
	 */
	private static function index_covers_column( string $table, string $index, string $column ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$found = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.STATISTICS
				 WHERE TABLE_SCHEMA = %s AND TABLE_NAME = %s AND INDEX_NAME = %s AND COLUMN_NAME = %s
				 LIMIT 1',
				DB_NAME,
				$table,
				$index,
				$column
			)
		);

		return null !== $found;
	}

	/**
	 * Migrate per-space settings from bn_space_{id}_* options into bn_space_meta.
	 *
	 * The eight built-in per-space settings used to be standalone options; they are
	 * now core space fields stored in bn_space_meta. This copies any existing
	 * values over (idempotent: skips a key already present in meta) and deletes the
	 * option so the autoloaded-options footprint goes to zero. Runs once at the
	 * v11 upgrade.
	 *
	 * @return void
	 */
	private static function maybe_migrate_space_options(): void {
		global $wpdb;

		$keys    = array(
			'push_to_feed',
			'mvs_media_tab',
			'jetonomy_forum_id',
			'require_join_approval',
			'who_can_post',
			'who_can_invite',
			'banned_words',
			'default_notification_pref',
		);
		$pattern = '^bn_space_[0-9]+_(' . implode( '|', $keys ) . ')$';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name REGEXP %s",
				$pattern
			)
		);

		foreach ( (array) $rows as $row ) {
			if ( ! preg_match( '/^bn_space_(\d+)_(.+)$/', (string) $row->option_name, $m ) ) {
				continue;
			}
			$space_id = (int) $m[1];
			$key      = (string) $m[2];

			if ( '' === (string) get_space_meta( $space_id, $key, true ) ) {
				update_space_meta( $space_id, $key, maybe_unserialize( $row->option_value ) );
			}
			delete_option( (string) $row->option_name );
		}
	}

	/**
	 * Whether a table exists, via INFORMATION_SCHEMA.
	 *
	 * @param string $table Fully-prefixed table name.
	 * @return bool
	 */
	private static function table_exists( string $table ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$found = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT TABLE_NAME FROM INFORMATION_SCHEMA.TABLES
				 WHERE TABLE_SCHEMA = %s AND TABLE_NAME = %s
				 LIMIT 1',
				DB_NAME,
				$table
			)
		);

		return null !== $found;
	}

	/**
	 * Converge a pre-existing bn_space_meta table to the canonical WP-meta shape.
	 *
	 * Pro shipped this table first as ( id PK, space_id, meta_key, meta_value ) and
	 * read it with raw SQL; the native metadata API needs ( meta_id PK, bn_space_id,
	 * meta_key, meta_value ). This migrates either the legacy Pro shape OR a partly
	 * dbDelta-merged hybrid to canonical, preserving any rows (white-label brand
	 * blobs) by copying space_id -> bn_space_id. Idempotent and order-critical: it
	 * MUST run before dbDelta so dbDelta does not add a second id column. No-op once
	 * the table is canonical (meta_id present, space_id gone) or absent.
	 *
	 * @param string $p Table prefix.
	 * @return void
	 */
	private static function maybe_reshape_space_meta( string $p ): void {
		global $wpdb;

		$table = $p . 'bn_space_meta';

		if ( ! self::table_exists( $table ) ) {
			return; // Fresh install — dbDelta creates the canonical table.
		}

		$has_space_id = self::column_exists( $table, 'space_id' );
		$has_meta_id  = self::column_exists( $table, 'meta_id' );

		if ( $has_meta_id && ! $has_space_id ) {
			return; // Already canonical.
		}

		$wpdb->suppress_errors( true );

		// Ensure the WP-meta object-id column exists, then carry legacy rows over.
		if ( ! self::column_exists( $table, 'bn_space_id' ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->query( "ALTER TABLE `{$table}` ADD COLUMN bn_space_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0" );
		}
		if ( $has_space_id ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->query( "UPDATE `{$table}` SET bn_space_id = space_id WHERE bn_space_id = 0 AND space_id > 0" );
		}

		// Rename the legacy PK id -> meta_id (the column the metadata API references).
		if ( ! $has_meta_id && self::column_exists( $table, 'id' ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->query( "ALTER TABLE `{$table}` CHANGE id meta_id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT" );
		}

		// Retire the legacy unique key + space_id column (index dropped first).
		if ( $has_space_id ) {
			if ( self::index_exists( $table, 'space_key' ) ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$wpdb->query( "ALTER TABLE `{$table}` DROP INDEX space_key" );
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->query( "ALTER TABLE `{$table}` DROP COLUMN space_id" );
		}

		// Ensure the canonical indexes (dbDelta would add them, but be explicit).
		if ( ! self::index_exists( $table, 'bn_space_id' ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->query( "ALTER TABLE `{$table}` ADD KEY bn_space_id (bn_space_id)" );
		}

		$wpdb->suppress_errors( false );
	}

	/**
	 * The default email templates: the list below plus one for every type the Email
	 * Templates screen defines but the list does not.
	 *
	 * Not stored: EmailDefaults::template() renders a type from here, in the current
	 * language, until the owner edits it. One list for sending and for
	 * email_default_history(), so they cannot drift.
	 *
	 * @return array<int, array{type: string, subject: string, preview_text: string, body_html: string}>
	 */
	public static function email_template_seeds(): array {
		$templates = array(
			array(
				'type'         => 'email_verify',
				'subject'      => __( 'Verify your email address on {{site_name}}', 'buddynext' ),
				'preview_text' => __( 'Click the link to confirm your address', 'buddynext' ),
				'body_html'    => __( '<p>Hi {{user_name}},</p><p>Please verify your email address by clicking the link below:</p><p><a href="{{verify_url}}">Verify my email</a></p><p>This link expires in 48 hours.</p>', 'buddynext' ),
			),
			array(
				'type'         => 'email_change_confirm',
				'subject'      => __( 'Confirm your new email address on {{site_name}}', 'buddynext' ),
				'preview_text' => __( 'Confirm the email change on your account', 'buddynext' ),
				'body_html'    => __( '<p>Hi {{user_name}},</p><p>You asked to change the email address on your {{site_name}} account to this inbox. Confirm the change by clicking the link below:</p><p><a href="{{verify_url}}">Confirm my new email</a></p><p>This link expires in 24 hours. If you did not request this, ignore this email and your address stays the same.</p>', 'buddynext' ),
			),
			array(
				'type'         => 'welcome',
				'subject'      => __( 'Welcome to {{site_name}}', 'buddynext' ),
				'preview_text' => __( 'Your community account is ready', 'buddynext' ),
				'body_html'    => __( '<p>Hi {{user_name}},</p><p>Welcome to {{site_name}}. Your account is all set: <a href="{{action_url}}">start exploring</a>.</p>', 'buddynext' ),
			),
			array(
				'type'         => 'bn.announcement',
				'subject'      => __( 'New announcement in {{space_name}}', 'buddynext' ),
				'preview_text' => __( 'An announcement was posted in {{space_name}}', 'buddynext' ),
				'body_html'    => __( '<p>Hi {{user_name}},</p><p>{{notification_message}}</p><p><a href="{{action_url}}">Read it</a></p>', 'buddynext' ),
			),
			array(
				'type'         => 'bn.new_follower',
				'subject'      => __( '{{actor_name}} started following you on {{site_name}}', 'buddynext' ),
				'preview_text' => __( 'You have a new follower', 'buddynext' ),
				'body_html'    => __( '<p>Hi {{user_name}},</p><p><strong>{{actor_name}}</strong> started following you on {{site_name}}. <a href="{{action_url}}">View their profile.</a></p><p><a href="{{unsubscribe_url}}">Unsubscribe</a></p>', 'buddynext' ),
			),
			array(
				'type'         => 'bn.connection_requested',
				'subject'      => __( '{{actor_name}} wants to connect on {{site_name}}', 'buddynext' ),
				'preview_text' => __( 'You have a new connection request', 'buddynext' ),
				'body_html'    => __( '<p>Hi {{user_name}},</p><p><strong>{{actor_name}}</strong> sent you a connection request on {{site_name}}. <a href="{{action_url}}">View the request.</a></p><p><a href="{{unsubscribe_url}}">Unsubscribe</a></p>', 'buddynext' ),
			),
			array(
				'type'         => 'bn.connection_accepted',
				'subject'      => __( '{{actor_name}} accepted your connection request on {{site_name}}', 'buddynext' ),
				'preview_text' => __( 'You are now connected', 'buddynext' ),
				'body_html'    => __( '<p>Hi {{user_name}},</p><p><strong>{{actor_name}}</strong> accepted your connection request on {{site_name}}. <a href="{{action_url}}">View their profile.</a></p><p><a href="{{unsubscribe_url}}">Unsubscribe</a></p>', 'buddynext' ),
			),
			array(
				'type'         => 'bn.mention',
				'subject'      => __( '{{actor_name}} mentioned you on {{site_name}}', 'buddynext' ),
				'preview_text' => __( 'Someone mentioned you in a post', 'buddynext' ),
				'body_html'    => __( '<p>Hi {{user_name}},</p><p><strong>{{actor_name}}</strong> mentioned you on {{site_name}}. <a href="{{action_url}}">See the post.</a></p><p><a href="{{unsubscribe_url}}">Unsubscribe</a></p>', 'buddynext' ),
			),
			array(
				'type'         => 'bn.post_reacted',
				'subject'      => __( 'Someone reacted to your post on {{site_name}}', 'buddynext' ),
				'preview_text' => __( 'New reaction on your post', 'buddynext' ),
				'body_html'    => __( '<p>Hi {{user_name}},</p><p>Your post received a reaction on {{site_name}}. <a href="{{action_url}}">See the reactions.</a></p><p><a href="{{unsubscribe_url}}">Unsubscribe</a></p>', 'buddynext' ),
			),
			array(
				'type'         => 'bn.post_commented',
				'subject'      => __( '{{actor_name}} commented on your post on {{site_name}}', 'buddynext' ),
				'preview_text' => __( 'Someone commented on your post', 'buddynext' ),
				'body_html'    => __( '<p>Hi {{user_name}},</p><p><strong>{{actor_name}}</strong> commented on your post on {{site_name}}. <a href="{{action_url}}">View the comment.</a></p><p><a href="{{unsubscribe_url}}">Unsubscribe</a></p>', 'buddynext' ),
			),
			array(
				'type'         => 'bn.post_shared',
				'subject'      => __( '{{actor_name}} shared your post on {{site_name}}', 'buddynext' ),
				'preview_text' => __( 'Someone shared your post', 'buddynext' ),
				'body_html'    => __( '<p>Hi {{user_name}},</p><p><strong>{{actor_name}}</strong> shared your post on {{site_name}}. <a href="{{action_url}}">View the share.</a></p><p><a href="{{unsubscribe_url}}">Unsubscribe</a></p>', 'buddynext' ),
			),
			array(
				'type'         => 'bn.space_invite',
				'subject'      => __( '{{actor_name}} invited you to join {{space_name}}', 'buddynext' ),
				'preview_text' => __( 'Join this community space', 'buddynext' ),
				'body_html'    => __( '<p>Hi {{user_name}},</p><p><strong>{{actor_name}}</strong> invited you to join <strong>{{space_name}}</strong> on {{site_name}}. <a href="{{action_url}}">View the invitation.</a></p><p><a href="{{unsubscribe_url}}">Unsubscribe</a></p>', 'buddynext' ),
			),
			array(
				'type'         => 'bn.space_join_requested',
				'subject'      => __( '{{actor_name}} asked to join {{space_name}}', 'buddynext' ),
				'preview_text' => __( 'A member wants to join your space', 'buddynext' ),
				'body_html'    => __( '<p>Hi {{user_name}},</p><p><strong>{{actor_name}}</strong> asked to join <strong>{{space_name}}</strong> on {{site_name}}. <a href="{{action_url}}">Review the request.</a></p><p><a href="{{unsubscribe_url}}">Unsubscribe</a></p>', 'buddynext' ),
			),
			array(
				'type'         => 'bn.space_request_approved',
				'subject'      => __( 'Your request to join {{space_name}} was approved', 'buddynext' ),
				'preview_text' => __( 'Welcome to {{space_name}}', 'buddynext' ),
				'body_html'    => __( '<p>Hi {{user_name}},</p><p>Your request to join <strong>{{space_name}}</strong> on {{site_name}} has been approved. <a href="{{action_url}}">Visit the space.</a></p><p><a href="{{unsubscribe_url}}">Unsubscribe</a></p>', 'buddynext' ),
			),
			array(
				'type'         => 'bn.strike_issued',
				'subject'      => __( 'A moderation action was taken on your {{site_name}} account', 'buddynext' ),
				'preview_text' => __( 'Important account notice', 'buddynext' ),
				'body_html'    => __( '<p>Hi {{user_name}},</p><p>A moderation strike has been issued on your account at {{site_name}}. Please review the community guidelines to avoid further action.</p>', 'buddynext' ),
			),
			array(
				'type'         => 'bn.strike_warning',
				'subject'      => __( 'Your {{site_name}} account has received multiple strikes', 'buddynext' ),
				'preview_text' => __( 'You have received multiple moderation strikes', 'buddynext' ),
				'body_html'    => __( '<p>Hi {{user_name}},</p><p>Your account on {{site_name}} has received multiple moderation strikes. Please review our community guidelines to avoid further action.</p><p>If you believe this is in error, you can contact our moderation team.</p><p><a href="{{unsubscribe_url}}">Unsubscribe</a></p>', 'buddynext' ),
			),
			array(
				'type'         => 'bn.member_suspended',
				'subject'      => __( 'Your {{site_name}} account has been suspended', 'buddynext' ),
				'preview_text' => __( 'Your account has been suspended', 'buddynext' ),
				'body_html'    => __( '<p>Hi {{user_name}},</p><p>Your account on {{site_name}} has been suspended. While it is suspended you cannot post or interact with the community.</p><p><strong>Reason:</strong> {{reason}}<br><strong>Suspended until:</strong> {{expires_at}}</p><p>If you think this was a mistake, you can appeal from your account page.</p><p><a href="{{action_url}}">See your account status</a></p><p><a href="{{unsubscribe_url}}">Unsubscribe</a></p>', 'buddynext' ),
			),
			array(
				'type'         => 'bn.appeal_resolved',
				'subject'      => __( 'Your {{site_name}} appeal has been reviewed', 'buddynext' ),
				'preview_text' => __( 'Your moderation appeal has been resolved', 'buddynext' ),
				'body_html'    => __( '<p>Hi {{user_name}},</p><p>Your appeal on {{site_name}} has been reviewed and <strong>{{decision}}</strong>.</p><p>If you have questions about this decision, please contact our moderation team.</p><p><a href="{{unsubscribe_url}}">Unsubscribe</a></p>', 'buddynext' ),
			),
			array(
				'type'         => 'bn.new_report',
				'subject'      => __( 'New content report awaiting review on {{site_name}}', 'buddynext' ),
				'preview_text' => __( 'A member reported content for moderation', 'buddynext' ),
				'body_html'    => __( '<p>Hi {{user_name}},</p><p>A new report was filed on {{site_name}} and is waiting in the moderation queue.</p><p><a href="{{action_url}}">Review the moderation queue &rarr;</a></p><p><a href="{{unsubscribe_url}}">Unsubscribe</a></p>', 'buddynext' ),
			),
			array(
				'type'         => 'bn.daily_digest',
				'subject'      => __( 'Your daily digest from {{site_name}}', 'buddynext' ),
				'preview_text' => __( 'Here\'s what happened on {{site_name}} today', 'buddynext' ),
				'body_html'    => __( '<p>Hi {{user_name}},</p><p>Here\'s a summary of your notifications from today on <a href="{{action_url}}">{{site_name}}</a>:</p>{{notification_list}}<p><a href="{{unsubscribe_url}}">Unsubscribe from digest emails</a></p>', 'buddynext' ),
			),
			array(
				'type'         => 'bn.weekly_digest',
				'subject'      => __( 'Your weekly digest from {{site_name}}', 'buddynext' ),
				'preview_text' => __( 'Here\'s your weekly round-up from {{site_name}}', 'buddynext' ),
				'body_html'    => __( '<p>Hi {{user_name}},</p><p>Here\'s a summary of your notifications from this week on <a href="{{action_url}}">{{site_name}}</a>:</p>{{notification_list}}<p><a href="{{unsubscribe_url}}">Unsubscribe from digest emails</a></p>', 'buddynext' ),
			),
			array(
				'type'         => 'bn.bulk_invite',
				'subject'      => __( 'You\'ve been invited to join {{site_name}}', 'buddynext' ),
				'preview_text' => __( 'Accept your invitation and create your account', 'buddynext' ),
				'body_html'    => __( '<p>Hi {{first_name}},</p><p>You\'ve been invited to join <strong>{{site_name}}</strong>!</p><p><a href="{{invite_url}}">Accept invitation &rarr;</a></p><p>This invitation expires in 7 days.</p>', 'buddynext' ),
			),
			array(
				'type'         => 'bn.onboarding_nudge',
				'subject'      => __( 'Finish setting up your {{site_name}} profile', 'buddynext' ),
				'preview_text' => __( 'Complete your onboarding to get the most out of the community', 'buddynext' ),
				'body_html'    => __( '<p>Hi {{recipient_name}},</p><p>You\'re almost there! Complete your profile setup on <strong>{{site_name}}</strong> to connect with the community.</p><p><a href="{{onboarding_url}}">Complete your profile &rarr;</a></p>', 'buddynext' ),
			),
			array(
				'type'         => 'bn.new_message',
				'subject'      => __( '{{actor_name}} sent you a message on {{site_name}}', 'buddynext' ),
				'preview_text' => __( 'You have a new direct message', 'buddynext' ),
				'body_html'    => __( '<p>Hi {{user_name}},</p><p><strong>{{actor_name}}</strong> sent you a direct message on {{site_name}}. <a href="{{action_url}}">Read it.</a></p><p><a href="{{unsubscribe_url}}">Unsubscribe</a></p>', 'buddynext' ),
			),
			array(
				'type'         => 'bn.media_commented',
				'subject'      => __( '{{actor_name}} commented on your media on {{site_name}}', 'buddynext' ),
				'preview_text' => __( 'Someone commented on your media', 'buddynext' ),
				'body_html'    => __( '<p>Hi {{user_name}},</p><p><strong>{{actor_name}}</strong> commented on your media on {{site_name}}. <a href="{{action_url}}">View the comment.</a></p><p><a href="{{unsubscribe_url}}">Unsubscribe</a></p>', 'buddynext' ),
			),
			array(
				'type'         => 'bn.media_favorited',
				'subject'      => __( '{{actor_name}} saved your media on {{site_name}}', 'buddynext' ),
				'preview_text' => __( 'A member saved your photo or video', 'buddynext' ),
				'body_html'    => __( '<p>Hi {{user_name}},</p><p><strong>{{actor_name}}</strong> saved your media on {{site_name}}. <a href="{{action_url}}">View it.</a></p><p><a href="{{unsubscribe_url}}">Unsubscribe</a></p>', 'buddynext' ),
			),
		);

		// Anything the Email Templates screen offers, but this list forgot: the catalogue
		// is the backstop, so every type an owner can edit has a default to send from
		// (EmailDefaults::template()). Adding a template there is enough.
		if ( class_exists( '\\BuddyNext\\Admin\\EmailEditor' ) ) {
			$known = array_column( $templates, 'type' );

			foreach ( ( new \BuddyNext\Admin\EmailEditor() )->get_catalogue() as $group ) {
				foreach ( (array) $group as $type => $tpl ) {
					if ( in_array( (string) $type, $known, true ) ) {
						continue;
					}

					$templates[] = array(
						'type'         => (string) $type,
						'subject'      => (string) ( $tpl['subject'] ?? '' ),
						'preview_text' => (string) ( $tpl['preview'] ?? '' ),
						'body_html'    => wpautop( (string) ( $tpl['body'] ?? '' ) ),
					);
				}
			}
		}

		return $templates;
	}

	/**
	 * Previous default wording of Free's email templates, for EmailDefaults: a site
	 * that never edited one of these emails is moved to the current seed; an edited
	 * one is left alone. Add an entry whenever a seeded default changes.
	 *
	 * @return array<string, array<string, mixed>> Template type => current + previous defaults.
	 */
	public static function email_default_history(): array {
		$current = array();
		foreach ( self::email_template_seeds() as $row ) {
			$current[ (string) $row['type'] ] = $row;
		}

		$previous = array(
			// 1.2.5: the new-follower email names the follower, as the bell does.
			// "Someone followed you" read like spam and gave no reason to open it.
			'bn.new_follower'           => array(
				array(
					'subject'   => 'Someone followed you on {{site_name}}',
					'body_html' => '<p>Hi {{user_name}},</p><p>You have a new follower on {{site_name}}. <a href="{{action_url}}">See who it is.</a></p><p><a href="{{unsubscribe_url}}">Unsubscribe</a></p>',
				),
			),
			// 1.2.7: the announcement email names the space and quotes the announcement; the
			// old copy said "a space you belong to" and rendered an empty message line. A
			// site-wide announcement fills {{space_name}} with the community name, so the
			// subject drops "on {{site_name}}" to avoid naming the site twice.
			'bn.announcement'           => array(
				array( 'subject' => 'New announcement in {{space_name}} on {{site_name}}' ),
				array(
					'subject'      => 'Announcement from your space on {{site_name}}',
					'preview_text' => 'An announcement was posted',
					'body_html'    => "<p>Hi {{user_name}},</p>\n<p>{{actor_name}} posted an announcement in a space you belong to.</p>\n<p>{{notification_message}}</p>\n<p><a href=\"{{action_url}}\">Read it \u{2192}</a></p>\n",
				),
			),
			// 1.2.4: the welcome body ran the site name into the next sentence
			// ("Welcome to X Your account...") and used an em-dash.
			// 1.2.7: its button opens the community feed ({{action_url}}), not the site
			// home page, which on most sites is a marketing page (card 10435746911).
			'welcome'                   => array(
				array( 'body_html' => '<p>Hi {{user_name}},</p><p>Welcome to {{site_name}} Your account is all set — <a href="{{site_url}}">start exploring</a>.</p>' ),
				array( 'body_html' => '<p>Hi {{user_name}},</p><p>Welcome to {{site_name}}. Your account is all set: <a href="{{site_url}}">start exploring</a>.</p>' ),
			),
			// 1.2.7: these emails name the person and the space, as the bell does
			// (card 10435757270). The accepted email's link opens the accepter's
			// profile, so its label says so.
			'bn.connection_accepted'    => array(
				array(
					'subject'   => 'Connection accepted on {{site_name}}',
					'body_html' => '<p>Hi {{user_name}},</p><p>Your connection request was accepted on {{site_name}}. <a href="{{action_url}}">View your connections.</a></p><p><a href="{{unsubscribe_url}}">Unsubscribe</a></p>',
				),
			),
			'bn.new_message'            => array(
				array(
					'subject'   => 'New message on {{site_name}}',
					'body_html' => '<p>Hi {{user_name}},</p><p>You have a new direct message on {{site_name}}. <a href="{{action_url}}">Read it.</a></p><p><a href="{{unsubscribe_url}}">Unsubscribe</a></p>',
				),
			),
			'bn.space_request_approved' => array(
				array(
					'subject'      => 'Your {{site_name}} space join request was approved',
					'preview_text' => 'Welcome to the space',
					'body_html'    => '<p>Hi {{user_name}},</p><p>Your request to join a space on {{site_name}} has been approved. <a href="{{action_url}}">Visit the space.</a></p><p><a href="{{unsubscribe_url}}">Unsubscribe</a></p>',
				),
			),
			// 1.2.7: the rest of the social emails name the person (and the space) too,
			// so none reads "someone did something" when the bell already says who.
			'bn.connection_requested'   => array(
				array(
					'subject'      => 'New connection request on {{site_name}}',
					'preview_text' => 'Someone wants to connect with you',
					'body_html'    => '<p>Hi {{user_name}},</p><p>You have a new connection request on {{site_name}}. <a href="{{action_url}}">View the request.</a></p><p><a href="{{unsubscribe_url}}">Unsubscribe</a></p>',
				),
			),
			'bn.mention'                => array(
				array(
					'subject'   => 'You were mentioned on {{site_name}}',
					'body_html' => '<p>Hi {{user_name}},</p><p>You were mentioned in a post on {{site_name}}. <a href="{{action_url}}">See the post.</a></p><p><a href="{{unsubscribe_url}}">Unsubscribe</a></p>',
				),
			),
			'bn.post_commented'         => array(
				array(
					'subject'   => 'New comment on your {{site_name}} post',
					'body_html' => '<p>Hi {{user_name}},</p><p>Your post received a new comment on {{site_name}}. <a href="{{action_url}}">View the comment.</a></p><p><a href="{{unsubscribe_url}}">Unsubscribe</a></p>',
				),
			),
			'bn.post_shared'            => array(
				array(
					'subject'   => 'Your post was shared on {{site_name}}',
					'body_html' => '<p>Hi {{user_name}},</p><p>Your post was shared on {{site_name}}. <a href="{{action_url}}">View the share.</a></p><p><a href="{{unsubscribe_url}}">Unsubscribe</a></p>',
				),
			),
			'bn.space_invite'           => array(
				array(
					'subject'   => 'You have been invited to a space on {{site_name}}',
					'body_html' => '<p>Hi {{user_name}},</p><p>You have been invited to join a space on {{site_name}}. <a href="{{action_url}}">View the invitation.</a></p><p><a href="{{unsubscribe_url}}">Unsubscribe</a></p>',
				),
			),
			'bn.space_join_requested'   => array(
				array(
					'subject'   => 'New join request for your {{site_name}} space',
					'body_html' => '<p>Hi {{user_name}},</p><p>A new member has requested to join your space on {{site_name}}. <a href="{{action_url}}">Review the request.</a></p><p><a href="{{unsubscribe_url}}">Unsubscribe</a></p>',
				),
			),
			// 1.3.0: the preheader said "ignore" while the request screen's button
			// says Decline; the inbox preview now uses the same word as the button.
			'bn.follow_requested'       => array(
				array( 'preview_text' => 'Approve or ignore the request' ),
			),
			'bn.media_commented'        => array(
				array(
					'subject'   => 'New comment on your media on {{site_name}}',
					'body_html' => '<p>Hi {{user_name}},</p><p>Someone commented on your media on {{site_name}}. <a href="{{action_url}}">View the comment.</a></p><p><a href="{{unsubscribe_url}}">Unsubscribe</a></p>',
				),
			),
			// 1.3.5: "saved", the one word for this action.
			'bn.media_favorited'        => array(
				array(
					'subject'      => '{{actor_name}} favorited your media on {{site_name}}',
					'preview_text' => 'Your media received a new favorite',
					'body_html'    => '<p>Hi {{user_name}},</p><p><strong>{{actor_name}}</strong> favorited your media on {{site_name}}. <a href="{{action_url}}">View it.</a></p><p><a href="{{unsubscribe_url}}">Unsubscribe</a></p>',
				),
				array(
					'subject'   => 'Someone favorited your media on {{site_name}}',
					'body_html' => '<p>Hi {{user_name}},</p><p>Someone favorited your media on {{site_name}}. <a href="{{action_url}}">View it.</a></p><p><a href="{{unsubscribe_url}}">Unsubscribe</a></p>',
				),
			),
			'bn.space_join_declined'    => array(
				array(
					'subject'   => 'About your request to join on {{site_name}}',
					'body_html' => wpautop( "Hi {{user_name}},\n\nYour request to join a space on <strong>{{site_name}}</strong> was not accepted.\n\nThere are plenty of other spaces open to you.\n\n<a href=\"{{action_url}}\">Browse spaces →</a>" ),
				),
			),
			// 1.2.4: the suspension email names the reason and the end date (card 10240365173).
			'bn.member_suspended'       => array(
				array( 'body_html' => '<p>Hi {{user_name}},</p><p>Your account on {{site_name}} has been suspended. You will not be able to post or interact with the community during this period.</p><p>If you believe this was done in error, you may submit an appeal from your account page.</p><p><a href="{{unsubscribe_url}}">Unsubscribe</a></p>' ),
			),
		);

		// Wordings that shipped without an entry above, found by reading the seeded defaults of every
		// release tag. All English: defaults were seeded in English before 1.3.0, and none of these
		// was ever translated. A stored copy still holding one is recognised and goes live again.
		$earlier = array(
			// Until 1.0.7 the verification email said the link lasts 24 hours; it lasts 48
			// (VerificationService). Until 1.0.3 its subject, like the others below, used an em-dash.
			'email_verify'              => array(
				array(
					'subject'   => 'Verify your email address — {{site_name}}',
					'body_html' => '<p>Hi {{user_name}},</p><p>Please verify your email address by clicking the link below:</p><p><a href="{{verify_url}}">Verify my email</a></p><p>This link expires in 24 hours.</p>',
				),
				array( 'body_html' => '<p>Hi {{user_name}},</p><p>Please verify your email address by clicking the link below:</p><p><a href="{{verify_url}}">Verify my email</a></p><p>This link expires in 24 hours.</p>' ),
			),
			'email_change_confirm'      => array( array( 'subject' => 'Confirm your new email address — {{site_name}}' ) ),
			'bn.appeal_resolved'        => array( array( 'subject' => 'Your appeal has been reviewed — {{site_name}}' ) ),
			'bn.member_suspended'       => array( array( 'subject' => 'Your account has been suspended — {{site_name}}' ) ),
			'bn.new_report'             => array( array( 'subject' => 'New content report awaiting review — {{site_name}}' ) ),
			'bn.post_commented'         => array( array( 'subject' => 'New comment on your post — {{site_name}}' ) ),
			'bn.space_join_requested'   => array( array( 'subject' => 'New join request for your space — {{site_name}}' ) ),
			'bn.space_request_approved' => array( array( 'subject' => 'Your space join request was approved — {{site_name}}' ) ),
			'bn.strike_issued'          => array( array( 'subject' => 'A moderation action has been taken on your account — {{site_name}}' ) ),
			'bn.strike_warning'         => array( array( 'subject' => 'Warning: your account has received multiple strikes — {{site_name}}' ) ),
			'welcome'                   => array(
				array(
					'subject'   => 'Welcome to {{site_name}}!',
					'body_html' => '<p>Hi {{user_name}},</p><p>Welcome to {{site_name}}! Your account is all set — <a href="{{site_url}}">start exploring</a>.</p>',
				),
			),
			// Until 1.2.3 (catalogue default, stored through wpautop()), and as bn.unsuspension_confirmation
			// (renamed, EMAIL_TYPE_RENAMES) until 1.1.5.
			'bn.user_unsuspended'       => array(
				array(
					'subject'      => 'Your account suspension has been lifted — {{site_name}}',
					'preview_text' => 'Welcome back — your suspension has been lifted',
					'body_html'    => '<p>Hi {{user_name}},</p><p>Good news — your account suspension on {{site_name}} has been lifted. You can post and interact with the community again.</p><p>Please review our community guidelines to keep your account in good standing.</p><p><a href="{{unsubscribe_url}}">Unsubscribe</a></p>',
				),
				array( 'subject' => 'Your {{site_name}} account suspension has been lifted' ),
				array(
					'preview_text' => 'Welcome back — your account is active again.',
					'body_html'    => "<p>Hi {{recipient_name}},</p>\n<p>Good news — your account at <strong>{{site_name}}</strong> has been restored and you can participate again.</p>\n<p><a href=\"{{site_url}}\">Return to the community →</a></p>\n",
				),
			),
		);
		// 0.2.0: each email's link opened the site home page ({{site_url}}), not the item.
		$first_release = array(
			'bn.new_follower'           => array( array( 'body_html' => '<p>Hi {{user_name}},</p><p>You have a new follower on {{site_name}}. <a href="{{site_url}}">See who it is.</a></p><p><a href="{{unsubscribe_url}}">Unsubscribe</a></p>' ) ),
			'bn.connection_requested'   => array( array( 'body_html' => '<p>Hi {{user_name}},</p><p>You have a new connection request on {{site_name}}. <a href="{{site_url}}">View the request.</a></p><p><a href="{{unsubscribe_url}}">Unsubscribe</a></p>' ) ),
			'bn.connection_accepted'    => array( array( 'body_html' => '<p>Hi {{user_name}},</p><p>Your connection request was accepted on {{site_name}}. <a href="{{site_url}}">View your connections.</a></p><p><a href="{{unsubscribe_url}}">Unsubscribe</a></p>' ) ),
			'bn.mention'                => array( array( 'body_html' => '<p>Hi {{user_name}},</p><p>You were mentioned in a post on {{site_name}}. <a href="{{site_url}}">See the post.</a></p><p><a href="{{unsubscribe_url}}">Unsubscribe</a></p>' ) ),
			'bn.post_reacted'           => array( array( 'body_html' => '<p>Hi {{user_name}},</p><p>Your post received a reaction on {{site_name}}. <a href="{{site_url}}">See the reactions.</a></p><p><a href="{{unsubscribe_url}}">Unsubscribe</a></p>' ) ),
			'bn.post_commented'         => array( array( 'body_html' => '<p>Hi {{user_name}},</p><p>Your post received a new comment on {{site_name}}. <a href="{{site_url}}">View the comment.</a></p><p><a href="{{unsubscribe_url}}">Unsubscribe</a></p>' ) ),
			'bn.post_shared'            => array( array( 'body_html' => '<p>Hi {{user_name}},</p><p>Your post was shared on {{site_name}}. <a href="{{site_url}}">View the share.</a></p><p><a href="{{unsubscribe_url}}">Unsubscribe</a></p>' ) ),
			'bn.space_invite'           => array( array( 'body_html' => '<p>Hi {{user_name}},</p><p>You have been invited to join a space on {{site_name}}. <a href="{{site_url}}">View the invitation.</a></p><p><a href="{{unsubscribe_url}}">Unsubscribe</a></p>' ) ),
			'bn.space_join_requested'   => array( array( 'body_html' => '<p>Hi {{user_name}},</p><p>A new member has requested to join your space on {{site_name}}. <a href="{{site_url}}">Review the request.</a></p><p><a href="{{unsubscribe_url}}">Unsubscribe</a></p>' ) ),
			'bn.space_request_approved' => array( array( 'body_html' => '<p>Hi {{user_name}},</p><p>Your request to join a space on {{site_name}} has been approved. <a href="{{site_url}}">Visit the space.</a></p><p><a href="{{unsubscribe_url}}">Unsubscribe</a></p>' ) ),
			'bn.daily_digest'           => array( array( 'body_html' => '<p>Hi {{user_name}},</p><p>Here\'s a summary of your notifications from today on <a href="{{site_url}}">{{site_name}}</a>:</p>{{notification_list}}<p><a href="{{unsubscribe_url}}">Unsubscribe from digest emails</a></p>' ) ),
			'bn.weekly_digest'          => array( array( 'body_html' => '<p>Hi {{user_name}},</p><p>Here\'s a summary of your notifications from this week on <a href="{{site_url}}">{{site_name}}</a>:</p>{{notification_list}}<p><a href="{{unsubscribe_url}}">Unsubscribe from digest emails</a></p>' ) ),
		);
		foreach ( array( $earlier, $first_release ) as $wordings ) {
			foreach ( $wordings as $type => $versions ) {
				$previous[ $type ] = array_merge( $previous[ $type ] ?? array(), $versions );
			}
		}

		$history = array();
		foreach ( $previous as $type => $versions ) {
			if ( ! isset( $current[ $type ] ) ) {
				continue;
			}
			$history[ $type ] = array(
				'current'  => array(
					'subject'      => (string) $current[ $type ]['subject'],
					'preview_text' => (string) $current[ $type ]['preview_text'],
					'body_html'    => (string) $current[ $type ]['body_html'],
				),
				'previous' => $versions,
			);
		}
		return $history;
	}

	/**
	 * Email template types that were renamed: old type => current type.
	 *
	 * The old bn.unsuspension_confirmation was seeded and editable, and NOTHING ever sent it - the type
	 * that fires when a suspension is lifted is bn.user_unsuspended. One message under two names.
	 */
	public const EMAIL_TYPE_RENAMES = array(
		'bn.unsuspension_confirmation' => 'bn.user_unsuspended',
	);

	/**
	 * Move stored email-template rows to their current type, keeping an owner's copy.
	 *
	 * Defaults are not stored (EmailDefaults::template() renders them from the translation), so
	 * nothing is seeded here. UPDATE IGNORE: when the current type already has a row, the old one
	 * stays and the cleanup (EmailDefaults::refresh_unedited()) deletes it if it is only a default.
	 *
	 * @param string $p Table prefix; defaults to the site's.
	 * @return void
	 */
	public static function migrate_email_template_types( string $p = '' ): void {
		global $wpdb;
		$p = '' === $p ? $wpdb->prefix : $p;

		foreach ( self::EMAIL_TYPE_RENAMES as $old => $new ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- prefix from $wpdb.
			$wpdb->query( $wpdb->prepare( "UPDATE IGNORE `{$p}bn_email_templates` SET type = %s, updated_at = updated_at WHERE type = %s", $new, $old ) );
		}
	}

	/**
	 * Default wordings of email types nothing sends any more, as they were seeded, by type.
	 *
	 * A stored row still holding one is deleted by the cleanup; an owner-edited one is kept (it is
	 * never sent, and nothing shows it). bn.badge_awarded and bn.level_up: gamification emails are
	 * WB Gamification's own since its notification contract (wb_gamification.*); bn.jetonomy_reply:
	 * a forum reply is Jetonomy's notification, not a BuddyNext email.
	 *
	 * @return array<string, array<int, array<string,string>>>
	 */
	public static function retired_email_defaults(): array {
		return array(
			// No email at all now (a declined request is not announced); maybe_upgrade() also deletes it outright (v29).
			'bn.connection_declined' => array(
				array(
					'subject'      => 'An update on your connection request on {{site_name}}',
					'preview_text' => 'An update on your connection request',
					'body_html'    => '<p>Hi {{user_name}},</p><p>Your recent connection request on {{site_name}} was not accepted. There are plenty of other members to connect with. <a href="{{site_url}}">Explore the community.</a></p><p><a href="{{unsubscribe_url}}">Unsubscribe</a></p>',
				),
			),
			'bn.badge_awarded'       => array(
				array( 'subject' => 'You earned a badge on {{site_name}}' ),
				array( 'body_html' => '<p>Hi {{user_name}},</p><p>Congratulations! You earned a new badge on {{site_name}}. <a href="{{site_url}}">View your profile.</a></p><p><a href="{{unsubscribe_url}}">Unsubscribe</a></p>' ),
				array(
					'subject'      => 'You earned a badge on {{site_name}}!',
					'preview_text' => 'Congratulations on your new badge',
					'body_html'    => '<p>Hi {{user_name}},</p><p>Congratulations! You earned a new badge on {{site_name}}. <a href="{{action_url}}">View your profile.</a></p><p><a href="{{unsubscribe_url}}">Unsubscribe</a></p>',
				),
			),
			'bn.level_up'            => array(
				array( 'subject' => 'You levelled up on {{site_name}}' ),
				array( 'body_html' => '<p>Hi {{user_name}},</p><p>You have reached a new level on {{site_name}}. <a href="{{site_url}}">See your new level.</a></p><p><a href="{{unsubscribe_url}}">Unsubscribe</a></p>' ),
				array(
					'subject'      => 'You levelled up on {{site_name}}!',
					'preview_text' => 'Your community level increased',
					'body_html'    => '<p>Hi {{user_name}},</p><p>You have reached a new level on {{site_name}}. <a href="{{action_url}}">See your new level.</a></p><p><a href="{{unsubscribe_url}}">Unsubscribe</a></p>',
				),
			),
			'bn.jetonomy_reply'      => array(
				array( 'subject' => 'New reply to your {{site_name}} discussion' ),
				array( 'body_html' => '<p>Hi {{user_name}},</p><p>Your discussion received a new reply on {{site_name}}. <a href="{{site_url}}">View the reply.</a></p><p><a href="{{unsubscribe_url}}">Unsubscribe</a></p>' ),
				array(
					'subject'      => 'New reply to your discussion — {{site_name}}',
					'preview_text' => 'Someone replied to your discussion',
					'body_html'    => '<p>Hi {{user_name}},</p><p>Your discussion received a new reply on {{site_name}}. <a href="{{action_url}}">View the reply.</a></p><p><a href="{{unsubscribe_url}}">Unsubscribe</a></p>',
				),
			),
		);
	}


	/**
	 * Seed a couple of generic, deletable space categories so the Spaces
	 * directory has filing buckets from day one. Fresh-install only, so deleted
	 * categories never reappear.
	 *
	 * @param string $p Table prefix.
	 */
	private static function seed_starter_space_categories( string $p ): void {
		global $wpdb;

		$categories = array(
			array( 'General', 'general' ),
			array( 'Announcements', 'announcements' ),
			array( 'Introductions', 'introductions' ),
		);

		$order = 0;
		foreach ( $categories as $cat ) {
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->query(
				$wpdb->prepare(
					"INSERT IGNORE INTO {$p}bn_space_categories (name, slug, sort_order) VALUES (%s, %s, %d)",
					$cat[0],
					$cat[1],
					$order
				)
			);
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$order += 10;
		}
	}

	/**
	 * Seed a couple of generic, deletable member types so the directory has
	 * editorial labels to use from day one. Fresh-install only.
	 *
	 * @param string $p Table prefix.
	 */
	private static function seed_starter_member_types( string $p ): void {
		global $wpdb;

		// Colours come from the brand-safe sweep the rest of the product uses
		// (AvatarService::COLOURS). Both seeds were off it:
		//
		// #5b21b6 is deep violet - the purple/pink family the design tokens exclude
		// by name because BN reads it as the synthetic "AI" palette. It shipped as
		// a badge on every fresh install. #0073aa is Appearance::DEFAULT_BRAND, the
		// SENTINEL meaning "the owner has not branded anything"; seeding a visible
		// badge with it makes the one value that should mean "unset" look
		// deliberate.
		//
		// Slate for Staff rather than another hue: a staff badge is authority,
		// not a category, and a neutral reads that way beside the coloured ones.
		$types = array(
			// slug, name, color, self_select.
			// A shade darker than the sweep's #1c7ed6: white text on that one was
			// about 4.2:1, and a badge label needs 4.5:1.
			array( 'contributor', 'Contributor', '#1971c2', 1 ),
			array( 'staff', 'Staff', '#495057', 0 ),
		);

		$order = 0;
		foreach ( $types as $type ) {
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->query(
				$wpdb->prepare(
					"INSERT IGNORE INTO {$p}bn_member_types (slug, name, color, text_color, sort_order, show_in_dir, self_select, created_at) VALUES (%s, %s, %s, %s, %d, %d, %d, UTC_TIMESTAMP())",
					$type[0],
					$type[1],
					$type[2],
					'#ffffff',
					$order,
					1,
					$type[3]
				)
			);
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$order += 10;
		}
	}

	/**
	 * Seed one starter "Open Discussion" space on a fresh install.
	 *
	 * A fresh site otherwise has zero spaces, so the Spaces directory is empty
	 * and the feature looks broken on first run. Seed a single open space owned
	 * by the first administrator, with that admin as its active owner-member.
	 *
	 * Only runs when no spaces exist, so it never re-creates a space an admin
	 * later removed (no persistent flag needed — the empty-table check is the
	 * gate).
	 *
	 * @param string $p Table prefix.
	 */
	private static function seed_default_space( string $p ): void {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$existing_spaces = (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$wpdb->prefix}bn_spaces`" );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( $existing_spaces > 0 ) {
			return;
		}

		$admins = get_users(
			array(
				'role'    => 'administrator',
				'number'  => 1,
				'orderby' => 'ID',
				'order'   => 'ASC',
				'fields'  => 'ID',
			)
		);
		$owner  = (int) ( $admins[0] ?? 0 );
		if ( $owner <= 0 ) {
			return;
		}

		$now = current_time( 'mysql', true );

		// File the starter space under the starter General category so the
		// directory's category chips work from the very first space.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$bn_general_id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$p}bn_space_categories WHERE slug = %s LIMIT 1", 'general' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table prefix.

		$wpdb->insert(
			$p . 'bn_spaces',
			array(
				'name'         => __( 'Open Discussion', 'buddynext' ),
				'slug'         => self::SEEDED_SPACE_SLUG,
				'description'  => __( 'A community space for open conversation.', 'buddynext' ),
				'type'         => 'open',
				'owner_id'     => $owner,
				'member_count' => 1,
				'category_id'  => $bn_general_id > 0 ? $bn_general_id : null,
				'created_at'   => $now,
			),
			array( '%s', '%s', '%s', '%s', '%d', '%d', '%d', '%s' )
		);

		$space_id = (int) $wpdb->insert_id;
		if ( $space_id > 0 ) {
			$wpdb->insert(
				$p . 'bn_space_members',
				array(
					'space_id'  => $space_id,
					'user_id'   => $owner,
					'role'      => 'owner',
					'status'    => 'active',
					'joined_at' => $now,
				),
				array( '%d', '%d', '%s', '%s', '%s' )
			);
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	}

	/**
	 * Seed the built-in profile groups and their fields. ONCE, on a new site.
	 *
	 * A STARTER KIT, not a contract. It exists so a new community has a usable
	 * profile on day one; from then on the schema belongs to the owner, who may
	 * rename, reorder or delete any of it. Same rule the starter space
	 * categories and member types already follow, and for the same reason.
	 *
	 * MUST NOT run on upgrade. It used to, and INSERT IGNORE is exactly the
	 * wrong instrument for the job: it skips rows that still exist, and a row
	 * the owner DELETED no longer conflicts with anything, so it came back as
	 * if new. Every release that bumped SCHEMA_VERSION silently resurrected
	 * every deleted default - Work Experience, Education, Pronouns - on every
	 * site that had pruned them. Reproduced end to end before this change.
	 *
	 * The convergence UPDATEs that used to live here have moved to
	 * converge_profile_schema(), which still runs on every upgrade: those only
	 * touch rows that already exist, so they fix a site's schema without ever
	 * re-creating something it threw away.
	 *
	 * Fields are inserted with a subquery that resolves the group_id by
	 * group_key so the seed is order-independent.
	 *
	 * @param string $p Table prefix.
	 */
	private static function seed_default_profile_groups_and_fields( string $p ): void {
		global $wpdb;

		// ── 1. Groups ──────────────────────────────────────────────────────────

		// All six built-in groups are seeded on install (INSERT IGNORE is safe
		// on re-runs). The spec defines these as the canonical group set:
		// Basic Info (flat), Social Links (flat), Work Experience (repeater),
		// Education (repeater), Skills (flat), Interests (flat — the
		// category_multiselect field that powers people/space/feed suggestions).
		// Format: group_key, label, type, visibility, is_system, sort_order.
		// Freedom pass (v19): only basic_info (spine fields) and interests (the
		// suggestion signal the people/space/feed engines read) are system groups.
		// Every showcase section — Social Links, Work Experience, Education, Skills —
		// is the owner's to keep or prune; display templates self-hide when a group
		// is gone (display contract §3). Skills was previously locked (v18) as a
		// mis-labelled "suggestion signal", but it is a plain searchable text field,
		// not code-consumed — locking the group while its field stayed deletable was
		// an internal contradiction that blocked the owner-freedom doctrine.
		$groups = array(
			array( 'basic_info', 'Basic Info', 'flat', 'public', 1, 1 ),
			array( 'social_links', 'Social Links', 'flat', 'public', 0, 2 ),
			array( 'work_experience', 'Work Experience', 'repeater', 'public', 0, 3 ),
			array( 'education', 'Education', 'repeater', 'public', 0, 4 ),
			array( 'skills', 'Skills', 'flat', 'public', 0, 5 ),
			array( 'interests', 'Interests', 'flat', 'public', 1, 6 ),
		);

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		foreach ( $groups as $g ) {
			$wpdb->query(
				$wpdb->prepare(
					"INSERT IGNORE INTO `{$p}bn_profile_groups`
					    (group_key, label, type, visibility, is_system, sort_order)
					 VALUES (%s, %s, %s, %s, %d, %d)",
					$g[0],
					$g[1],
					$g[2],
					$g[3],
					$g[4],
					$g[5]
				)
			);
		}

		// ── 2. Fields ─────────────────────────────────────────────────────────
		// Each INSERT uses a subquery to resolve group_id by group_key.
		// Format: group_key, field_key, label, type, is_required, is_searchable, sort_order

		$fields = self::seeded_field_definitions();

		/*
		 * Seeded fields are MEMBERS-ONLY by default, except the two that are the
		 * profile's public face.
		 *
		 * Owner decision 2026-08-09: what a member types should not be readable by
		 * logged-out visitors, and therefore by crawlers, until they say so. Field
		 * visibility is the DEFAULT a value takes, not a floor (see
		 * ProfileService::effective_visibility), so a member can still publish any
		 * of these from their own edit screen - the group stays `public`, which is
		 * the ceiling that permits it.
		 *
		 * Headline and bio stay public because they are what a member wants found:
		 * index_user() indexes them regardless of the searchable flag, in the tier
		 * their visibility allows.
		 *
		 * FRESH INSTALLS ONLY, like the rest of this seeder. Nothing is rewritten
		 * on an existing site: those fields keep whatever the owner has, and an
		 * owner who wants the new default changes it themselves per field.
		 */
		$public_by_default = array( 'headline', 'bio' );

		foreach ( $fields as $f ) {
			$visibility = in_array( $f[1], $public_by_default, true ) ? 'public' : 'members';

			$wpdb->query(
				$wpdb->prepare(
					"INSERT IGNORE INTO `{$p}bn_profile_fields`
					    (group_id, field_key, label, type, is_required, is_searchable, sort_order, visibility)
					 SELECT id, %s, %s, %s, %d, %d, %d, %s
					   FROM `{$p}bn_profile_groups`
					  WHERE group_key = %s",
					$f[1],
					$f[2],
					$f[3],
					$f[4],
					$f[5],
					$f[6],
					$visibility,
					$f[0]
				)
			);
		}

		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * The starter profile fields, as data.
	 *
	 * Format per row: group_key, field_key, label, type, is_required,
	 * is_searchable, sort_order.
	 *
	 * Extracted so seed_profile_schema() and converge_profile_schema() read the
	 * SAME definition. The converge pass re-creates a missing hero identity field
	 * from this list, and a second copy of the row would let the restored field
	 * drift from the seeded one — different label, different type — in a way that
	 * only shows up on sites that already lost the field, which is the population
	 * least likely to notice.
	 *
	 * @since 1.1.6
	 *
	 * @return array<int, array{0:string,1:string,2:string,3:string,4:int,5:int,6:int}>
	 */
	private static function seeded_field_definitions(): array {
		return array(
			// basic_info.
			array( 'basic_info', 'headline', 'Headline', 'text', 0, 0, 1 ),
			array( 'basic_info', 'bio', 'Bio', 'textarea', 0, 0, 2 ),
			array( 'basic_info', 'location', 'Location', 'text', 0, 1, 3 ),
			array( 'basic_info', 'website', 'Website', 'url', 0, 0, 4 ),
			array( 'basic_info', 'pronouns', 'Pronouns', 'text', 0, 0, 5 ),
			array( 'basic_info', 'birth_date', 'Birth Date', 'date', 0, 0, 6 ),

			// social_links.
			array( 'social_links', 'social_twitter', 'Twitter / X', 'url', 0, 0, 1 ),
			array( 'social_links', 'social_linkedin', 'LinkedIn', 'url', 0, 0, 2 ),
			array( 'social_links', 'social_github', 'GitHub', 'url', 0, 0, 3 ),
			array( 'social_links', 'social_instagram', 'Instagram', 'url', 0, 0, 4 ),
			array( 'social_links', 'social_youtube', 'YouTube', 'url', 0, 0, 5 ),

			// work_experience (repeater).
			array( 'work_experience', 'work_company', 'Company', 'text', 0, 0, 1 ),
			array( 'work_experience', 'work_title', 'Job Title', 'text', 0, 0, 2 ),
			array( 'work_experience', 'work_location', 'Location', 'text', 0, 0, 3 ),
			array( 'work_experience', 'work_start_date', 'Start Date', 'date', 0, 0, 4 ),
			array( 'work_experience', 'work_end_date', 'End Date', 'date', 0, 0, 5 ),
			array( 'work_experience', 'work_current', 'Currently Working', 'boolean', 0, 0, 6 ),
			array( 'work_experience', 'work_description', 'Description', 'textarea', 0, 0, 7 ),

			// education (repeater).
			array( 'education', 'edu_institution', 'Institution', 'text', 0, 0, 1 ),
			array( 'education', 'edu_degree', 'Degree', 'text', 0, 0, 2 ),
			array( 'education', 'edu_field', 'Field of Study', 'text', 0, 0, 3 ),
			array( 'education', 'edu_start_year', 'Start Year', 'year', 0, 0, 4 ),
			array( 'education', 'edu_end_year', 'End Year', 'year', 0, 0, 5 ),
			array( 'education', 'edu_current', 'Currently Attending', 'boolean', 0, 0, 6 ),

			// skills (flat). Key renamed interests->skills in v17 (the canonical
			// 'interests' key now belongs to the category_multiselect field below);
			// maybe_migrate_skills_field_key() converges existing sites BEFORE this
			// seeder runs, so the INSERT IGNORE never creates a duplicate.
			array( 'skills', 'skills', 'Skills', 'text', 0, 1, 1 ),

			// interests (flat) — the suggestion signal: one bn_profile_values row
			// per picked space category.
			array( 'interests', 'interests', 'Interests', 'category_multiselect', 0, 1, 1 ),
		);
	}

	/**
	 * Converge an existing site's profile schema. Runs on EVERY upgrade.
	 *
	 * The half of the old seeder that is safe to re-run, and separated from the
	 * half that was not. Every statement here is an UPDATE with a WHERE that
	 * matches only rows already present, so it can correct a site's schema
	 * without ever re-creating something the owner deleted - which is precisely
	 * what the INSERT half could not promise.
	 *
	 * Splitting them is what lets both rules hold at once: a new site still
	 * gets a complete starter profile, and an established site keeps the schema
	 * it curated while still receiving flag corrections.
	 *
	 * @param string $p Table prefix.
	 */
	private static function converge_profile_schema( string $p ): void {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		// An existing site may carry the SetupWizard-preset 'interests' group
		// (seeded is_system=0): converge it to the canonical system group.
		$wpdb->query(
			"UPDATE `{$p}bn_profile_groups`
			    SET is_system = 1, label = 'Interests'
			  WHERE group_key = 'interests'
			    AND is_system = 0"
		);

		// Freedom pass (v18/v19): converge older installs where the showcase
		// sections were seeded is_system=1, so drop the group lock explicitly.
		// 'skills' joined this list in v19 (was mis-locked as a "suggestion
		// signal"). Field-level is_system (the bio/headline/location/interests
		// spine) is untouched.
		$wpdb->query(
			"UPDATE `{$p}bn_profile_groups`
			    SET is_system = 0
			  WHERE group_key IN ('social_links', 'work_experience', 'education', 'skills')
			    AND is_system = 1"
		);

		// System-field protection (v16/v17/v18). Exactly the load-bearing spine is
		// protected from deletion: bio (search index + directory cards), headline
		// (hero + directory), location (directory filter), interests (the suggestion
		// signal the engines read), and pronouns. Pronouns joins the spine (v18)
		// because the hero renders it by hardcoded key in its bespoke @handle-inline
		// slot (ProfileService::HERO_IDENTITY_FIELDS) — a template may reference a
		// field by name ONLY when the field is guaranteed to exist, i.e. is_system.
		// Leaving pronouns deletable while the hero hard-codes it is the exact
		// mismatch that made it vanishable. Every OTHER seeded field stays deletable
		// so owners can customise their schema — those are rendered by nature (group
		// type / field type), never by name, so they degrade gracefully.
		$wpdb->query(
			"UPDATE `{$p}bn_profile_fields`
			    SET is_system = 1
			  WHERE field_key IN ('bio', 'headline', 'location', 'interests', 'pronouns')
			    AND is_system = 0"
		);
		self::restore_hero_identity_fields( $p );
		self::converge_seeded_field_flags( $p );

		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Re-create a hero identity field that is missing, and only those.
	 *
	 * The one deliberate exception to this class's UPDATE-only rule, and it is
	 * narrow on purpose.
	 *
	 * ProfileService::HERO_IDENTITY_FIELDS are the keys a template is allowed to
	 * hardcode, and it is allowed precisely because those fields are is_system and
	 * therefore undeletable. That guarantee arrived in v18; a site that deleted one
	 * BEFORE it did was left with a template asking for a key that does not exist —
	 * a permanently blank slot in the hero, with nothing on any screen saying why.
	 * Re-flagging (the UPDATE above) cannot help, because there is no row to flag.
	 *
	 * Restoring these is not overriding an owner's choice the way re-seeding the
	 * whole starter schema would be: the owner is no longer permitted to make this
	 * particular choice, so the field's absence is a broken invariant rather than a
	 * preference. Every other seeded field stays deleted forever — those render by
	 * nature (group type / field type), so their absence degrades quietly instead
	 * of leaving a hole.
	 *
	 * What this does NOT do is bring the members' answers back. delete_field()
	 * purges bn_profile_values for the field in the background, so those are gone
	 * at deletion time; this restores the field so the slot works again and members
	 * can fill it in.
	 *
	 * Definitions come from seeded_field_definitions() so a restored field is
	 * identical to a seeded one. INSERT IGNORE + the group subquery mirror
	 * seed_profile_schema(): a site missing the whole basic_info group inserts
	 * nothing rather than orphaning a field.
	 *
	 * @since 1.1.6
	 *
	 * @param string $p Table prefix.
	 */
	private static function restore_hero_identity_fields( string $p ): void {
		global $wpdb;

		$wanted = \BuddyNext\Profile\ProfileService::HERO_IDENTITY_FIELDS;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		foreach ( self::seeded_field_definitions() as $f ) {
			if ( ! in_array( $f[1], $wanted, true ) ) {
				continue;
			}

			$wpdb->query(
				$wpdb->prepare(
					"INSERT IGNORE INTO `{$p}bn_profile_fields`
					    (group_id, field_key, label, type, is_required, is_searchable, sort_order, visibility, is_system)
					 SELECT id, %s, %s, %s, %d, %d, %d, %s, 1
					   FROM `{$p}bn_profile_groups`
					  WHERE group_key = %s",
					$f[1],
					$f[2],
					$f[3],
					$f[4],
					$f[5],
					$f[6],
					// headline and bio are the profile's public face, as in the
					// seeder; pronouns follows the members-only default.
					in_array( $f[1], array( 'headline', 'bio' ), true ) ? 'public' : 'members',
					$f[0]
				)
			);
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}


	/**
	 * Deliver seeded field flags that INSERT IGNORE could never reach. ONCE.
	 *
	 * The seeder declares location, skills and interests searchable, and
	 * basic_info + interests as system groups — but it inserts with INSERT
	 * IGNORE, which skips rows that already exist, and nothing else ever
	 * UPDATEs those columns. So a site whose rows predate a flag never receives
	 * it, and no upgrade corrects that.
	 *
	 * The customer-visible symptom: with location not searchable the profile
	 * search mirror is never written for it, so members are not findable by
	 * where they are — on every established install, silently, with the admin
	 * checkbox showing whatever the stale row says.
	 *
	 * WHY ONCE, and not on every upgrade.
	 *
	 * is_searchable is an owner-facing checkbox, so a 0 has two possible
	 * meanings and the data cannot tell them apart: the flag never arrived
	 * (this bug), or the owner deliberately unticked it. Converging on every
	 * upgrade would re-impose our value forever and make that checkbox a lie —
	 * an owner could never keep location unsearchable. Converging ONCE repairs
	 * the sites that never got the flag, and a later owner change then sticks.
	 *
	 * There is no way to do better: the table records no updated_at and no
	 * "customised" marker, so "converge only untouched fields" cannot be asked.
	 * The residual cost is accepted and narrow — an owner who had already
	 * unticked one of these three fields gets it re-enabled on one upgrade.
	 *
	 * Stamped with a version so a future flag correction can run its own
	 * one-shot without repeating this one.
	 *
	 * @param string $p Table prefix.
	 * @return void
	 */
	private static function converge_seeded_field_flags( string $p ): void {
		global $wpdb;

		if ( self::FLAG_CONVERGENCE === get_option( self::FLAG_CONVERGENCE_OPTION, '' ) ) {
			return;
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		// The three the seeder ships searchable. They are the directory's reason
		// to exist — where someone is, what they do, what they are into. Fields an
		// owner creates default to NOT searchable and stay that way; this only
		// delivers what our own seed already declared.
		//
		// The ids are read FIRST, because after the UPDATE there is no way to tell
		// which rows this actually changed — and only those need the backfill below.
		$flipped = $wpdb->get_col(
			"SELECT id FROM `{$p}bn_profile_fields`
			  WHERE field_key IN ('location', 'skills', 'interests')
			    AND is_searchable = 0"
		);

		$wpdb->query(
			"UPDATE `{$p}bn_profile_fields`
			    SET is_searchable = 1
			  WHERE field_key IN ('location', 'skills', 'interests')
			    AND is_searchable = 0"
		);

		// basic_info holds the bio/headline/location spine and was declared a
		// system group; on sites predating that flag it is deletable.
		$wpdb->query(
			"UPDATE `{$p}bn_profile_groups`
			    SET is_system = 1
			  WHERE group_key IN ('basic_info', 'interests')
			    AND is_system = 0"
		);

		// The built-in work/education repeater fields the "currently working /
		// attending" end-date toggle is wired to (work_current <-> work_end_date,
		// edu_current <-> edu_end_year). The toggle JS pairs them by key, so
		// deleting one and re-adding it (which mints a new key like
		// currently_working) silently breaks the toggle with no way back from the
		// admin. Lock them is_system like the bio/headline spine so they cannot be
		// deleted into that state. See card 10312499657.
		$wpdb->query(
			"UPDATE `{$p}bn_profile_fields`
			    SET is_system = 1
			  WHERE field_key IN ('work_current', 'work_end_date', 'edu_current', 'edu_end_year')
			    AND is_system = 0"
		);

		// The profile hero's meta row is data-driven now (show_in_header, in
		// sort_order) instead of a hardcoded key list. Seed the two fields the hero
		// has always shown in its meta row — location and website — so an upgraded
		// site's header is byte-for-byte unchanged, while an owner can now add,
		// remove or reorder header fields. Only rows still at 0 are touched, and
		// this runs once per FLAG_CONVERGENCE stamp, so a later owner choice sticks.
		$wpdb->query(
			"UPDATE `{$p}bn_profile_fields`
			    SET show_in_header = 1
			  WHERE field_key IN ('location', 'website')
			    AND show_in_header = 0"
		);

		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		/*
		 * Flipping the flag makes the field searchable FROM NOW ON. It does not
		 * make anybody findable.
		 *
		 * The search mirror is written when a member saves their profile, so
		 * without this every existing member stays unfindable until they each
		 * happen to re-save — which is the very symptom this convergence exists to
		 * cure, surviving the fix. Verified: after the UPDATE alone, is_searchable
		 * was 1 and bn_field_location was still empty.
		 *
		 * The admin's own "searchable" toggle already solves this by firing
		 * buddynext_profile_field_updated, which ProfileService::rebuild_field_mirror()
		 * answers with a keyset-batched backfill queued through Action Scheduler —
		 * so a 100k-member field never rebuilds inline. Using the same seam means
		 * one backfill implementation, not a second one written for upgrades.
		 */
		foreach ( $flipped as $field_id ) {
			do_action( 'buddynext_profile_field_updated', (int) $field_id );
		}

		update_option( self::FLAG_CONVERGENCE_OPTION, self::FLAG_CONVERGENCE, false );
	}

	/**
	 * Return the full set of CREATE TABLE statements.
	 *
	 * Each statement is passed individually to dbDelta() so a failure in one
	 * table does not abort the rest.
	 *
	 * @param string $p  Table prefix (e.g. 'wp_').
	 * @param string $cs Charset collation string.
	 * @return string[]
	 */
	private static function schema( string $p, string $cs ): array {
		return array(

			// ── Social Graph ───────────────────────────────────────────────────

			"CREATE TABLE {$p}bn_follows (
				follower_id BIGINT(20) UNSIGNED NOT NULL,
				following_id BIGINT(20) UNSIGNED NOT NULL,
				status ENUM('approved','pending') NOT NULL DEFAULT 'approved',
				created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
				PRIMARY KEY  (follower_id, following_id),
				KEY          pending_inbox (following_id, status, created_at),
				KEY          follower_recent (following_id, created_at),
				KEY          follow_created (created_at),
				KEY          following_recent (follower_id, status, created_at)
			) {$cs};",

			"CREATE TABLE {$p}bn_connections (
				id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
				requester_id BIGINT(20) UNSIGNED NOT NULL,
				recipient_id BIGINT(20) UNSIGNED NOT NULL,
				status ENUM('pending','accepted','declined','withdrawn') NOT NULL DEFAULT 'pending',
				note VARCHAR(280) NOT NULL DEFAULT '',
				created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
				declined_at DATETIME NULL DEFAULT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY   pair (requester_id, recipient_id),
				KEY          recipient_lookup (recipient_id),
				KEY          recipient_status (recipient_id, status),
				KEY          requester_status (requester_id, status),
				KEY          requester_recent (requester_id, status, created_at),
				KEY          recipient_recent (recipient_id, status, created_at)
			) {$cs};",

			"CREATE TABLE {$p}bn_blocks (
				blocker_id BIGINT(20) UNSIGNED NOT NULL,
				blocked_id BIGINT(20) UNSIGNED NOT NULL,
				type ENUM('block','mute','restrict') NOT NULL DEFAULT 'block',
				created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
				PRIMARY KEY (blocker_id, blocked_id),
				KEY         blocked_type (blocked_id, type),
				KEY         blocker_type (blocker_id, type)
			) {$cs};",

			// ── Activity Feed ──────────────────────────────────────────────────

			// NOTE on bn_posts.status: keep this ENUM's values in the same ORDER as
			// the MODIFY clause in maybe_alter_tables(), and add new ones only at the
			// END. MySQL 8 widens an ENUM with ALGORITHM=INSTANT only when the value
			// is appended, and bn_posts is the biggest table we have — inserting
			// mid-list turns the upgrade ALTER into a full table rebuild. The values
			// and what each means are documented once, in PostService::STATUSES.
			//
			// Comments do NOT go inside these SQL strings. dbDelta parses them line by
			// line and a `--` comment makes it emit a broken CREATE TABLE: adding one
			// here produced "You have an error in your SQL syntax ... near ''" for
			// bn_posts only, which the installer recorded as a schema failure and then
			// backed off for an hour, so every later migration silently stopped running.
			"CREATE TABLE {$p}bn_posts (
				id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
				user_id BIGINT(20) UNSIGNED NOT NULL,
				space_id BIGINT(20) UNSIGNED DEFAULT NULL,
				shared_post_id BIGINT(20) UNSIGNED DEFAULT NULL,
				type VARCHAR(32) NOT NULL DEFAULT 'text',
				content LONGTEXT DEFAULT NULL,
				media_ids JSON DEFAULT NULL,
				link_url VARCHAR(2083) DEFAULT NULL,
				link_meta JSON DEFAULT NULL,
				privacy ENUM('public','followers','connections','space_members','private','members') NOT NULL DEFAULT 'public',
				status ENUM('published','draft','pending','scheduled','deleted','under_review') NOT NULL DEFAULT 'published',
				reaction_count INT UNSIGNED NOT NULL DEFAULT 0,
				comment_count INT UNSIGNED NOT NULL DEFAULT 0,
				share_count INT UNSIGNED NOT NULL DEFAULT 0,
				is_pinned TINYINT(1) NOT NULL DEFAULT 0,
				is_announcement TINYINT(1) NOT NULL DEFAULT 0,
				content_warning TINYINT(1) NOT NULL DEFAULT 0,
				content_warning_type VARCHAR(32) DEFAULT NULL,
				members_only TINYINT(1) NOT NULL DEFAULT 0,
				site_pin_expires_at DATETIME DEFAULT NULL,
				edited_at DATETIME DEFAULT NULL,
				scheduled_at DATETIME DEFAULT NULL,
				last_activity_at DATETIME DEFAULT NULL,
				created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
				updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
				PRIMARY KEY         (id),
				KEY                 user_feed (user_id, status, created_at),
				KEY                 space_feed (space_id, status, created_at),
				KEY                 space_type_feed (space_id, type, status, created_at),
				KEY                 announcement_feed (is_announcement, status, created_at),
				KEY                 explore (privacy, created_at),
				KEY                 active_feed (privacy, status, last_activity_at),
				KEY                 status_scheduled (status, scheduled_at),
				KEY                 post_created (created_at),
				KEY                 shared_post (shared_post_id),
				KEY                 link_lookup (type, link_url(191))
			) {$cs};",

			/*
			 * bn_bookmarks. The PRIMARY KEY answers the feed's only question — "is THIS
			 * post bookmarked" (BookmarkService::bookmarked_among). It cannot answer "my
			 * bookmarks, newest first": ORDER BY created_at against a (user_id, post_id)
			 * PK filesorts the member's entire history. user_recent is what makes the
			 * paged bookmarks hub sargable. (Kept as a PHP comment, not an SQL one —
			 * dbDelta parses CREATE TABLE with regexes and inline SQL comments break it.)
			 */
			"CREATE TABLE {$p}bn_bookmarks (
				user_id BIGINT(20) UNSIGNED NOT NULL,
				post_id BIGINT(20) UNSIGNED NOT NULL,
				created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
				PRIMARY KEY (user_id, post_id),
				KEY         user_recent (user_id, created_at)
			) {$cs};",

			"CREATE TABLE {$p}bn_shares (
				id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
				user_id BIGINT(20) UNSIGNED NOT NULL,
				post_id BIGINT(20) UNSIGNED NOT NULL,
				content TEXT DEFAULT NULL,
				created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
				PRIMARY KEY (id),
				UNIQUE KEY  user_post (user_id, post_id),
				KEY         post_shares (post_id),
				KEY         user_recent (user_id, created_at)
			) {$cs};",

			// Online presence. Replaces the non-sargable CAST(meta_value) scans over
			// wp_usermeta 'bn_last_active' with an indexed integer column so the member
			// directory online filter / sort and the online-count surfaces stay fast at
			// scale. last_active is a UNIX timestamp; the KEY makes range scans sargable.
			"CREATE TABLE {$p}bn_presence (
				user_id BIGINT(20) UNSIGNED NOT NULL,
				last_active INT(10) UNSIGNED NOT NULL DEFAULT 0,
				PRIMARY KEY (user_id),
				KEY         last_active (last_active)
			) {$cs};",

			"CREATE TABLE {$p}bn_poll_options (
				id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
				post_id BIGINT(20) UNSIGNED NOT NULL,
				option_text VARCHAR(500) NOT NULL,
				display_order TINYINT UNSIGNED NOT NULL DEFAULT 0,
				vote_count INT UNSIGNED NOT NULL DEFAULT 0,
				end_date DATETIME DEFAULT NULL,
				PRIMARY KEY   (id),
				UNIQUE KEY    post_option (post_id, id),
				KEY           post_options (post_id, display_order)
			) {$cs};",

			"CREATE TABLE {$p}bn_poll_votes (
				id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
				post_id BIGINT(20) UNSIGNED NOT NULL,
				option_id BIGINT(20) UNSIGNED NOT NULL,
				user_id BIGINT(20) UNSIGNED NOT NULL,
				voted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
				PRIMARY KEY (id),
				UNIQUE KEY  one_vote_per_user (post_id, user_id),
				KEY         option_votes (option_id)
			) {$cs};",

			// ── Spaces ─────────────────────────────────────────────────────────

			"CREATE TABLE {$p}bn_spaces (
				id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
				name VARCHAR(100) NOT NULL,
				slug VARCHAR(200) NOT NULL,
				description TEXT DEFAULT NULL,
				category_id BIGINT(20) UNSIGNED DEFAULT NULL,
				parent_id BIGINT(20) UNSIGNED DEFAULT NULL,
				type VARCHAR(50) NOT NULL DEFAULT 'open',
				owner_id BIGINT(20) UNSIGNED NOT NULL,
				member_count INT UNSIGNED NOT NULL DEFAULT 0,
				last_active_at DATETIME NULL DEFAULT NULL,
				cover_image_url VARCHAR(500) DEFAULT NULL,
				avatar_url VARCHAR(500) DEFAULT NULL,
				rules TEXT NULL DEFAULT NULL,
				required_ability VARCHAR(64) NULL DEFAULT NULL,
				is_archived TINYINT(1) NOT NULL DEFAULT 0,
				archived_at DATETIME NULL DEFAULT NULL,
				created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
				PRIMARY KEY        (id),
				UNIQUE KEY         slug (slug(191)),
				KEY                owner (owner_id),
				KEY                category (category_id),
				KEY                parent (parent_id),
				KEY                is_archived (is_archived),
				KEY                dir_popular (is_archived, member_count, id),
				KEY                dir_name (is_archived, name, id),
				KEY                dir_recent (is_archived, created_at, id),
				KEY                dir_active (is_archived, last_active_at, created_at, id),
				KEY                admin_type (type, created_at),
				KEY                admin_recent (created_at),
				KEY                admin_active (last_active_at)
			) {$cs};",

			"CREATE TABLE {$p}bn_space_members (
				space_id BIGINT(20) UNSIGNED NOT NULL,
				user_id BIGINT(20) UNSIGNED NOT NULL,
				role ENUM('owner','moderator','member') NOT NULL DEFAULT 'member',
				status ENUM('active','pending','invited','banned') NOT NULL DEFAULT 'active',
				notification_pref ENUM('all','mentions_only','none') NOT NULL DEFAULT 'all',
				joined_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
				PRIMARY KEY       (space_id, user_id),
				KEY               user_role (user_id, role),
				KEY               user_status (user_id, status),
				KEY               user_status_joined (user_id, status, joined_at),
				KEY               space_status (space_id, status, joined_at),
				KEY               pending_all (status, joined_at)
			) {$cs};",

			"CREATE TABLE {$p}bn_space_categories (
				id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
				name VARCHAR(100) NOT NULL,
				slug VARCHAR(100) NOT NULL,
				description TEXT DEFAULT NULL,
				color VARCHAR(7) NOT NULL DEFAULT '#0073aa',
				text_color VARCHAR(7) NOT NULL DEFAULT '#ffffff',
				icon_svg MEDIUMTEXT NULL,
				show_in_dir TINYINT(1) NOT NULL DEFAULT 1,
				level VARCHAR(8) NOT NULL DEFAULT 'both',
				sort_order INT NOT NULL DEFAULT 0,
				PRIMARY KEY (id),
				UNIQUE KEY  slug (slug)
			) {$cs};",

			// Per-space metadata — WP-meta-shaped so the native metadata API
			// (get/add/update/delete_metadata, register_meta, WP_Meta_Query, meta
			// cache) works against it once $wpdb->bn_spacemeta is aliased. meta_type
			// is 'bn_space', so WP derives the id column as bn_space_id. This is the
			// extensibility substrate: every new per-space attribute is a meta row,
			// never a new column or an autoloaded option.
			"CREATE TABLE {$p}bn_space_meta (
				meta_id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
				bn_space_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
				meta_key VARCHAR(255) DEFAULT NULL,
				meta_value LONGTEXT DEFAULT NULL,
				PRIMARY KEY (meta_id),
				KEY         bn_space_id (bn_space_id),
				KEY         meta_key (meta_key(191))
			) {$cs};",

			// ── Notifications + Email ──────────────────────────────────────────

			"CREATE TABLE {$p}bn_notifications (
				id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
				recipient_id BIGINT(20) UNSIGNED NOT NULL,
				sender_id BIGINT(20) UNSIGNED DEFAULT NULL,
				type VARCHAR(64) NOT NULL,
				object_type VARCHAR(32) DEFAULT NULL,
				object_id BIGINT(20) UNSIGNED DEFAULT NULL,
				group_key VARCHAR(128) DEFAULT NULL,
				group_count INT UNSIGNED NOT NULL DEFAULT 1,
				data JSON DEFAULT NULL,
				is_read TINYINT(1) NOT NULL DEFAULT 0,
				in_app TINYINT(1) NOT NULL DEFAULT 1,
				created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
				PRIMARY KEY  (id),
				KEY          bell (recipient_id, is_read, created_at),
				KEY          recipient_group (recipient_id, group_key),
				KEY          purge_window (is_read, created_at),
				KEY          object_ref (object_type, object_id)
			) {$cs};",

			"CREATE TABLE {$p}bn_notification_prefs (
				user_id BIGINT(20) UNSIGNED NOT NULL,
				type VARCHAR(64) NOT NULL,
				on_site TINYINT(1) NOT NULL DEFAULT 1,
				email_freq ENUM('immediate','daily','weekly','off') NOT NULL DEFAULT 'immediate',
				PRIMARY KEY (user_id, type),
				KEY         digest_scan (email_freq, user_id)
			) {$cs};",

			"CREATE TABLE {$p}bn_email_templates (
				id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
				type VARCHAR(64) NOT NULL,
				subject VARCHAR(255) NOT NULL,
				preview_text VARCHAR(255) DEFAULT NULL,
				body_html LONGTEXT NOT NULL,
				enabled TINYINT(1) NOT NULL DEFAULT 1,
				created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
				updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
				PRIMARY KEY (id),
				UNIQUE KEY  type (type)
			) {$cs};",

			"CREATE TABLE {$p}bn_email_log (
				id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
				user_id BIGINT(20) UNSIGNED NOT NULL,
				type VARCHAR(64) NOT NULL,
				digest_date DATE DEFAULT NULL,
				status VARCHAR(10) NOT NULL DEFAULT 'sent',
				error TEXT DEFAULT NULL,
				sent_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
				PRIMARY KEY (id),
				KEY         user_type (user_id, type, digest_date),
				KEY         type (type),
				KEY         purge_window (sent_at),
				KEY         type_id (type, id),
				KEY         status_window (status, sent_at)
			) {$cs};",

			/*
			 * Rate-limit counters for sites with no persistent object cache.
			 *
			 * RateLimiter prefers wp_cache_incr(), which is atomic, but that only
			 * exists when Redis/Memcached is configured - and most WordPress
			 * installs have neither. The fallback was get_transient() + 1 then
			 * set_transient(), a read-modify-write that a genuinely concurrent
			 * burst races straight past: 15 simultaneous wrong-password logins all
			 * read the same "0" and all wrote "1", so none of them tripped a
			 * 10-per-15-minutes cap. That silently disarmed brute-force protection
			 * on login, registration and every other throttled route, on exactly
			 * the sites least likely to notice.
			 *
			 * A dedicated table gets the atomicity from MySQL instead of from
			 * optional infrastructure: INSERT ... ON DUPLICATE KEY UPDATE is a
			 * single statement, so concurrent hits serialise on the row lock and
			 * each sees a distinct count. rl_key is the PRIMARY KEY at 191 chars
			 * so it stays within the utf8mb4 index limit.
			 */
			"CREATE TABLE {$p}bn_rate_limits (
				rl_key VARCHAR(191) NOT NULL,
				hits INT UNSIGNED NOT NULL DEFAULT 0,
				expires_at DATETIME NOT NULL,
				PRIMARY KEY (rl_key),
				KEY         expires_at (expires_at)
			) {$cs};",

			"CREATE TABLE {$p}bn_verify_tokens (
				id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
				user_id BIGINT(20) UNSIGNED NOT NULL,
				token VARCHAR(64) NOT NULL,
				type VARCHAR(32) NOT NULL DEFAULT 'email_verify',
				expires_at DATETIME NOT NULL,
				created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
				PRIMARY KEY (id),
				UNIQUE KEY  token (token),
				KEY         user_type (user_id, type)
			) {$cs};",

			// ── Reactions + Comments ───────────────────────────────────────────

			"CREATE TABLE {$p}bn_reactions (
				user_id BIGINT(20) UNSIGNED NOT NULL,
				object_type VARCHAR(32) NOT NULL,
				object_id BIGINT(20) UNSIGNED NOT NULL,
				emoji VARCHAR(32) NOT NULL DEFAULT 'like',
				created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
				PRIMARY KEY (user_id, object_type, object_id),
				KEY         object_recent (object_type, object_id, created_at),
				KEY         reaction_created (created_at),
				KEY         user_recent (user_id, created_at)
			) {$cs};",

			"CREATE TABLE {$p}bn_comments (
				id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
				user_id BIGINT(20) UNSIGNED NOT NULL,
				object_type VARCHAR(32) NOT NULL,
				object_id BIGINT(20) UNSIGNED NOT NULL,
				parent_id BIGINT(20) UNSIGNED DEFAULT NULL,
				content TEXT NOT NULL,
				is_edited TINYINT(1) NOT NULL DEFAULT 0,
				is_deleted TINYINT(1) NOT NULL DEFAULT 0,
				is_hidden TINYINT(1) NOT NULL DEFAULT 0,
				sync_reply_id BIGINT(20) UNSIGNED DEFAULT NULL,
				media_id BIGINT(20) UNSIGNED DEFAULT NULL,
				created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
				updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
				PRIMARY KEY (id),
				KEY         thread (object_type, object_id, parent_id, created_at),
				KEY         user (user_id),
				KEY         deleted (is_deleted),
				KEY         sync_reply (sync_reply_id),
				KEY         reply_lookup (parent_id, is_deleted, is_hidden),
				KEY         user_recent (user_id, created_at)
			) {$cs};",

			// ── Hashtags ───────────────────────────────────────────────────────

			"CREATE TABLE {$p}bn_hashtags (
				id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
				name VARCHAR(100) NOT NULL,
				slug VARCHAR(100) NOT NULL,
				post_count INT UNSIGNED NOT NULL DEFAULT 0,
				follower_count INT UNSIGNED NOT NULL DEFAULT 0,
				created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
				PRIMARY KEY    (id),
				UNIQUE KEY     slug (slug)
			) {$cs};",

			"CREATE TABLE {$p}bn_post_hashtags (
				post_id BIGINT(20) UNSIGNED NOT NULL,
				object_type VARCHAR(32) NOT NULL DEFAULT 'post',
				hashtag_id BIGINT(20) UNSIGNED NOT NULL,
				created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
				PRIMARY KEY (post_id, object_type, hashtag_id),
				KEY         hashtag_feed (hashtag_id, created_at),
				KEY         trending_window (created_at)
			) {$cs};",

			// Which posts carry which media file: an index of bn_posts.media_ids,
			// written by PostService::index_media(), so a media trash / restore /
			// delete finds its posts without scanning every post's JSON.
			"CREATE TABLE {$p}bn_post_media (
				post_id BIGINT(20) UNSIGNED NOT NULL,
				media_id BIGINT(20) UNSIGNED NOT NULL,
				PRIMARY KEY (post_id, media_id),
				KEY         media_posts (media_id, post_id)
			) {$cs};",

			"CREATE TABLE {$p}bn_hashtag_follows (
				user_id BIGINT(20) UNSIGNED NOT NULL,
				hashtag_id BIGINT(20) UNSIGNED NOT NULL,
				created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
				PRIMARY KEY (user_id, hashtag_id),
				KEY         hashtag (hashtag_id)
			) {$cs};",

			// ── Profiles ───────────────────────────────────────────────────────

			"CREATE TABLE {$p}bn_profile_groups (
				id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
				group_key VARCHAR(100) NOT NULL,
				label VARCHAR(255) NOT NULL,
				type ENUM('flat','repeater') NOT NULL DEFAULT 'flat',
				visibility ENUM('public','members','followers','connections','private') NOT NULL DEFAULT 'public',
				is_system TINYINT(1) NOT NULL DEFAULT 0,
				sort_order INT NOT NULL DEFAULT 0,
				type_restriction VARCHAR(100) DEFAULT NULL,
				intro TEXT NULL,
				PRIMARY KEY (id),
				UNIQUE KEY  group_key (group_key),
				KEY         type_res (type_restriction)
			) {$cs};",

			"CREATE TABLE {$p}bn_profile_fields (
				id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
				group_id BIGINT(20) UNSIGNED NOT NULL,
				field_key VARCHAR(100) NOT NULL,
				label VARCHAR(255) NOT NULL,
				type VARCHAR(32) NOT NULL DEFAULT 'text',
				options JSON DEFAULT NULL,
				description VARCHAR(255) DEFAULT NULL,
				placeholder VARCHAR(255) DEFAULT NULL,
				is_required TINYINT(1) NOT NULL DEFAULT 0,
				is_searchable TINYINT(1) NOT NULL DEFAULT 0,
				show_on_register TINYINT(1) NOT NULL DEFAULT 0,
				show_in_header TINYINT(1) NOT NULL DEFAULT 0,
				is_system TINYINT(1) NOT NULL DEFAULT 0,
				is_active TINYINT(1) NOT NULL DEFAULT 1,
				visibility ENUM('public','members','followers','connections','private') NOT NULL DEFAULT 'public',
				sort_order INT NOT NULL DEFAULT 0,
				width VARCHAR(8) NOT NULL DEFAULT 'auto',
				PRIMARY KEY   (id),
				UNIQUE KEY    field_key (field_key),
				KEY           group_idx (group_id)
			) {$cs};",

			"CREATE TABLE {$p}bn_profile_values (
				id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
				user_id BIGINT(20) UNSIGNED NOT NULL,
				field_id BIGINT(20) UNSIGNED NOT NULL,
				entry_index SMALLINT UNSIGNED NOT NULL DEFAULT 0,
				value LONGTEXT DEFAULT NULL,
				entry_visibility ENUM('public','members','followers','connections','private') DEFAULT NULL,
				PRIMARY KEY      (id),
				UNIQUE KEY       user_field_entry (user_id, field_id, entry_index),
				KEY              field_idx (field_id),
				KEY              user_idx (user_id),
				KEY              field_value (field_id, value(20))
			) {$cs};",

			// ── Search Index ───────────────────────────────────────────────────

			"CREATE TABLE {$p}bn_search_index (
				id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
				object_type VARCHAR(32) NOT NULL,
				object_id BIGINT(20) UNSIGNED NOT NULL,
				title VARCHAR(500) NOT NULL DEFAULT '',
				content LONGTEXT DEFAULT NULL,
				content_members LONGTEXT DEFAULT NULL,
				author_id BIGINT(20) UNSIGNED DEFAULT NULL,
				space_id BIGINT(20) UNSIGNED DEFAULT NULL,
				visibility ENUM('public','private','members') NOT NULL DEFAULT 'public',
				created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
				updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
				PRIMARY KEY (id),
				UNIQUE KEY  object (object_type, object_id),
				KEY         visibility_type (visibility, object_type),
				KEY         author (author_id),
				KEY         space (space_id),
				KEY         updated_order (updated_at)
			) {$cs};",

			// ── Webhooks ────────────────────────────────────────────────────────

			"CREATE TABLE {$p}bn_webhook_log (
				id BIGINT(20) NOT NULL AUTO_INCREMENT,
				source VARCHAR(100) NOT NULL DEFAULT '',
				action VARCHAR(100) NOT NULL DEFAULT '',
				user_id BIGINT(20) NOT NULL DEFAULT 0,
				payload LONGTEXT NOT NULL,
				status VARCHAR(20) NOT NULL DEFAULT 'success',
				signature CHAR(64) DEFAULT NULL,
				created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
				PRIMARY KEY (id),
				KEY action (action),
				KEY user_id (user_id),
				KEY created_at (created_at),
				KEY signature (signature)
			) {$cs};",

			// ── Moderation ─────────────────────────────────────────────────────

			"CREATE TABLE {$p}bn_reports (
				id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
				reporter_id BIGINT(20) UNSIGNED NOT NULL,
				object_type VARCHAR(32) NOT NULL,
				object_id BIGINT(20) UNSIGNED NOT NULL,
				reason VARCHAR(32) NOT NULL DEFAULT 'other',
				notes TEXT DEFAULT NULL,
				status ENUM('pending','dismissed','escalated','resolved') NOT NULL DEFAULT 'pending',
				resolved_by BIGINT(20) UNSIGNED DEFAULT NULL,
				resolved_at DATETIME DEFAULT NULL,
				created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
				space_id BIGINT(20) UNSIGNED DEFAULT NULL,
				PRIMARY KEY (id),
				UNIQUE KEY  one_per_reporter (reporter_id, object_type, object_id),
				KEY         object_status (object_type, object_id, status),
				KEY         object_reported (object_type, object_id, created_at),
				KEY         status_date (status, created_at),
				KEY         space (space_id)
			) {$cs};",

			"CREATE TABLE {$p}bn_mod_log (
				id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
				actor_id BIGINT(20) UNSIGNED NOT NULL,
				action VARCHAR(64) NOT NULL,
				object_type VARCHAR(32) DEFAULT NULL,
				object_id BIGINT(20) UNSIGNED DEFAULT NULL,
				target_user_id BIGINT(20) UNSIGNED DEFAULT NULL,
				note TEXT DEFAULT NULL,
				space_id BIGINT(20) UNSIGNED DEFAULT NULL,
				created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
				PRIMARY KEY    (id),
				KEY            actor (actor_id),
				KEY            target_user (target_user_id),
				KEY            created (created_at),
				KEY            space (space_id),
				KEY            object (object_type, object_id),
				KEY            action_time (action, created_at),
				KEY            space_action_time (space_id, action, created_at)
			) {$cs};",

			"CREATE TABLE {$p}bn_user_strikes (
				id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
				user_id BIGINT(20) UNSIGNED NOT NULL,
				issued_by BIGINT(20) UNSIGNED NOT NULL,
				reason TEXT DEFAULT NULL,
				is_reversed TINYINT(1) NOT NULL DEFAULT 0,
				reversed_by BIGINT(20) UNSIGNED DEFAULT NULL,
				reversed_at DATETIME DEFAULT NULL,
				created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
				PRIMARY KEY (id),
				KEY         user_active (user_id, is_reversed),
				KEY         issued_by (issued_by)
			) {$cs};",

			// ── Onboarding + Invites ───────────────────────────────────────────

			"CREATE TABLE {$p}bn_invites (
				id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
				email VARCHAR(200) NOT NULL,
				first_name VARCHAR(100) DEFAULT NULL,
				space_id BIGINT(20) UNSIGNED NULL DEFAULT NULL,
				token VARCHAR(64) NOT NULL,
				status ENUM('pending','registered','bounced') NOT NULL DEFAULT 'pending',
				expires_at DATETIME NOT NULL,
				created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
				PRIMARY KEY (id),
				UNIQUE KEY  token (token),
				KEY         email (email(191)),
				KEY         status_expires (status, expires_at)
			) {$cs};",

			// ── Moderation — Suspensions + Appeals + Space Bans ──────────────────

			"CREATE TABLE {$p}bn_user_suspensions (
				id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
				user_id BIGINT(20) UNSIGNED NOT NULL,
				suspended_by BIGINT(20) UNSIGNED NOT NULL,
				reason TEXT DEFAULT NULL,
				duration_days INT UNSIGNED DEFAULT NULL,
				hide_posts TINYINT(1) NOT NULL DEFAULT 0,
				expires_at DATETIME DEFAULT NULL,
				lifted_at DATETIME DEFAULT NULL,
				lifted_by BIGINT(20) UNSIGNED DEFAULT NULL,
				created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
				PRIMARY KEY  (id),
				KEY          user_active (user_id, expires_at),
				KEY          active_check (lifted_at, expires_at, user_id),
				KEY          suspended_by (suspended_by)
			) {$cs};",

			"CREATE TABLE {$p}bn_appeals (
				id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
				suspension_id BIGINT(20) UNSIGNED NOT NULL,
				strike_id BIGINT(20) DEFAULT NULL,
				user_id BIGINT(20) UNSIGNED NOT NULL,
				message TEXT NOT NULL,
				status ENUM('pending','approved','denied') NOT NULL DEFAULT 'pending',
				reviewed_by BIGINT(20) UNSIGNED DEFAULT NULL,
				reviewer_note TEXT DEFAULT NULL,
				reviewed_at DATETIME DEFAULT NULL,
				admin_note TEXT DEFAULT NULL,
				resolved_by BIGINT(20) UNSIGNED DEFAULT NULL,
				resolved_at DATETIME DEFAULT NULL,
				created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
				PRIMARY KEY   (id),
				KEY           user_status (user_id, status),
				KEY           suspension (suspension_id)
			) {$cs};",

			"CREATE TABLE {$p}bn_space_bans (
				space_id BIGINT(20) UNSIGNED NOT NULL,
				user_id BIGINT(20) UNSIGNED NOT NULL,
				banned_by BIGINT(20) UNSIGNED NOT NULL,
				reason TEXT DEFAULT NULL,
				created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
				PRIMARY KEY (space_id, user_id),
				KEY         user_bans (user_id)
			) {$cs};",

			// ── Outbound Webhooks ──────────────────────────────────────────────

			// ── Member Types ───────────────────────────────────────────────────

			"CREATE TABLE {$p}bn_member_types (
				id INT UNSIGNED    NOT NULL AUTO_INCREMENT,
				slug VARCHAR(100)    NOT NULL,
				name VARCHAR(100)    NOT NULL,
				description TEXT            DEFAULT NULL,
				color VARCHAR(7)      NOT NULL DEFAULT '#0073aa',
				text_color VARCHAR(7)      NOT NULL DEFAULT '#ffffff',
				icon_svg MEDIUMTEXT      DEFAULT NULL,
				sort_order SMALLINT        NOT NULL DEFAULT 0,
				show_in_dir TINYINT(1)      NOT NULL DEFAULT 1,
				self_select TINYINT(1)      NOT NULL DEFAULT 0,
				created_at DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
				PRIMARY KEY (id),
				UNIQUE KEY  uq_slug (slug),
				KEY         idx_sort (sort_order)
			) {$cs};",

			"CREATE TABLE {$p}bn_member_type_assignments (
				id INT UNSIGNED     NOT NULL AUTO_INCREMENT,
				user_id BIGINT(20) UNSIGNED NOT NULL,
				type_id INT UNSIGNED     NOT NULL,
				assigned_by BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
				assigned_at DATETIME         NOT NULL DEFAULT CURRENT_TIMESTAMP,
				PRIMARY KEY (id),
				UNIQUE KEY  uq_user_type (user_id, type_id),
				KEY         idx_user_id (user_id),
				KEY         idx_type_id (type_id)
			) {$cs};",

			"CREATE TABLE {$p}bn_outbound_webhooks (
				id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
				label VARCHAR(100) NOT NULL,
				url VARCHAR(2083) NOT NULL,
				secret VARCHAR(64) DEFAULT NULL,
				events JSON DEFAULT NULL,
				is_active TINYINT(1) NOT NULL DEFAULT 1,
				created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
				updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
				PRIMARY KEY (id)
			) {$cs};",

			"CREATE TABLE {$p}bn_outbound_webhook_log (
				id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
				webhook_id BIGINT(20) UNSIGNED NOT NULL,
				event VARCHAR(64) NOT NULL,
				payload JSON DEFAULT NULL,
				response_code SMALLINT UNSIGNED DEFAULT NULL,
				response_body TEXT DEFAULT NULL,
				status ENUM('success','error') NOT NULL DEFAULT 'success',
				attempt TINYINT UNSIGNED NOT NULL DEFAULT 1,
				created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
				PRIMARY KEY   (id),
				KEY           webhook_event (webhook_id, event, created_at),
				KEY           status_date (status, created_at)
			) {$cs};",

		);
	}

	/**
	 * Write the BuddyNext isolation mu-plugin to wp-content/mu-plugins/, or remove
	 * it while route isolation is off.
	 *
	 * Isolation is opt-in, so the drop-in exists only while it is on: a copy left
	 * in place would load on every request and strip nothing. Skips the write when
	 * the file already exists with identical content so that repeated activations
	 * (e.g. during automated upgrades) are cheap.
	 *
	 * @return void
	 */
	public static function install_mu_plugin(): void {
		if ( ! PluginIsolation::is_enabled() ) {
			self::remove_mu_plugin();
			return;
		}

		$dest    = WP_CONTENT_DIR . '/mu-plugins/' . self::MU_PLUGIN_SLUG;
		$content = self::mu_plugin_content();

		// Record the content signature so maybe_refresh_mu_plugin() can detect
		// drift cheaply (no file read) and rewrite after any plugin update that
		// changes the generated source — without relying on a SCHEMA_VERSION bump.
		update_option( self::MU_PLUGIN_SIG_OPTION, md5( $content ), false );

		if ( file_exists( $dest ) && file_get_contents( $dest ) === $content ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			return;
		}

		wp_mkdir_p( WP_CONTENT_DIR . '/mu-plugins/' );

		// Core's own direct writer: the same write as before, as the PHP user, with no
		// credentials prompt (the generated file belongs in wp-content, so the
		// connection-based writers that ask for FTP details do not fit).
		require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
		( new \WP_Filesystem_Direct( null ) )->put_contents( $dest, $content, 0644 );
	}

	/**
	 * Keep the on-disk isolation mu-plugin in sync with the plugin's generated
	 * source. Hooked on admin_init: compares a stored signature of the expected
	 * content (no file read on the steady state) and rewrites only when the
	 * generated mu-plugin changed — e.g. after an update that adds an integration
	 * to the allow-list. This is what guarantees the plugin always lays down the
	 * RIGHT mu-plugin on update, independent of any version bump.
	 *
	 * @return void
	 */
	public static function maybe_refresh_mu_plugin(): void {
		$dest = WP_CONTENT_DIR . '/mu-plugins/' . self::MU_PLUGIN_SLUG;

		if ( ! PluginIsolation::is_enabled() ) {
			if ( file_exists( $dest ) ) {
				self::remove_mu_plugin();
			}
			return;
		}

		// Primary check: version match. The generated mu-plugin is stamped with
		// BUDDYNEXT_VERSION, so a missing file or a Version header that differs from
		// the running plugin means the on-disk copy is stale (older release, deleted,
		// or hand-edited) — rewrite it. One cheap header read, admin-only.
		if ( ! file_exists( $dest ) ) {
			self::install_mu_plugin();
			return;
		}
		$on_disk = get_file_data( $dest, array( 'version' => 'Version' ) );
		if ( (string) ( $on_disk['version'] ?? '' ) !== (string) BUDDYNEXT_VERSION ) {
			self::install_mu_plugin();
			return;
		}

		// Secondary check: same-version content drift (e.g. the integration family
		// list changed within a release). The stored signature catches that without
		// a second file read.
		if ( get_option( self::MU_PLUGIN_SIG_OPTION ) !== md5( self::mu_plugin_content() ) ) {
			self::install_mu_plugin();
		}
	}

	/**
	 * Delete the BuddyNext isolation mu-plugin on deactivation.
	 *
	 * @return void
	 */
	public static function remove_mu_plugin(): void {
		$dest = WP_CONTENT_DIR . '/mu-plugins/' . self::MU_PLUGIN_SLUG;

		if ( file_exists( $dest ) ) {
			wp_delete_file( $dest );
		}
		delete_option( self::MU_PLUGIN_SIG_OPTION );
	}

	/**
	 * Return the PHP source for the buddynext-isolation mu-plugin.
	 *
	 * Kept as a private method so the content is compiled once and can be
	 * compared byte-for-byte in install_mu_plugin() to avoid unnecessary writes.
	 *
	 * @return string
	 */
	private static function mu_plugin_content(): string {
		// phpcs:disable Squiz.Strings.DoubleQuoteUsage.NotRequired
		$content = <<<'MUPLUGIN'
<?php
/**
 * Plugin Name: BuddyNext Isolation
 * Description: Strips non-essential plugins on BuddyNext front-end routes to save 20-40 MB per request.
 * Version:     @@BN_MU_VERSION@@
 * Author:      Wbcom Designs
 *
 * @package BuddyNext
 */

defined( 'ABSPATH' ) || exit;

// No-op on admin pages and WP-CLI runs — isolation is for front-end only.
if ( is_admin() || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
	return;
}

// On a network the community lives on the main site only; every other site loads
// exactly the plugins it always did.
if ( is_multisite() && ! is_main_site() ) {
	return;
}

/**
 * Determine whether the current HTTP request targets a BuddyNext front-end route.
 *
 * Reads the autoloaded buddynext_slug_* options via the options API, so the
 * lookup is served from the single alloptions cache WordPress loads each request
 * (no extra query) and from the object cache on Redis/Memcached sites. A static
 * guard ensures the work runs at most once per request.
 *
 * @return bool
 */
function buddynext_mu_is_bn_request() {
	static $result = null;

	if ( null !== $result ) {
		return $result;
	}

	// Parse the bare path from REQUEST_URI and strip the leading slash. Decode
	// percent-encoding first: the slugs and home base are compared as plain text, so
	// a request for /%61ctivity/ (a browser or client that encoded a normal segment)
	// would otherwise never match its hub slug and route isolation would silently
	// skip it (card 10317871293, second path).
	$request_uri = isset( $_SERVER['REQUEST_URI'] ) ? $_SERVER['REQUEST_URI'] : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- raw comparison only, never output.
	$path        = ltrim( rawurldecode( (string) strtok( $request_uri, '?' ) ), '/' );

	// A WordPress install in a SUBDIRECTORY (home is example.com/community) makes
	// every REQUEST_URI carry that base, so /community/activity/ has 'community' as
	// its first segment - never a hub slug - and route isolation would silently
	// never fire while the toggle shows ON, while the asset layer (rewrite-based)
	// still isolates: a split brain (card 10317871293). Strip the home base first,
	// derived at runtime from the options API so it is self-healing if the site
	// moves, and segment matching then works at root and in a subdirectory alike.
	$bn_home_path = trim( (string) parse_url( (string) get_option( 'home', '' ), PHP_URL_PATH ), '/' );
	if ( '' !== $bn_home_path ) {
		if ( $path === $bn_home_path ) {
			$path = '';
		} elseif ( 0 === strpos( $path, $bn_home_path . '/' ) ) {
			$path = ltrim( substr( $path, strlen( $bn_home_path ) ), '/' );
		}
	}

	if ( '' === $path ) {
		$result = false;
		return false;
	}

	// Read the six hub slugs via the options API. They are autoloaded, so this
	// is served from the single alloptions cache WordPress already loads each
	// request (no extra query) and from the object cache on Redis/Memcached
	// sites. The option_active_plugins filter below is registered only AFTER
	// this function returns, so reading options here cannot recurse into it.
	//
	// bn-hub-registry-ok: this is the ONE hub-slug list that cannot derive from
	// HubRegistry — it runs at mu-plugin time, before the plugin (and the
	// registry) has booted. It reads the live option values, so a renamed slug
	// is honoured; only the option NAMES are fixed here. If a hub's slug OPTION
	// is ever renamed (plan Phase 4: buddynext_slug_activity -> _feed), this map
	// must be updated in lockstep — it is the deliberate exception the
	// hub-registry gate allows.
	$slug_defaults = array(
		'buddynext_slug_activity'      => 'activity',
		'buddynext_slug_people'        => 'members',
		'buddynext_slug_spaces'        => 'spaces',
		'buddynext_slug_messages'      => 'messages',
		'buddynext_slug_notifications' => 'notifications',
		'buddynext_slug_auth'          => 'login',
	);

	foreach ( $slug_defaults as $option_name => $default_slug ) {
		$slug = trim( (string) get_option( $option_name, $default_slug ) );
		if ( '' === $slug ) {
			$slug = $default_slug;
		}

		// Match the first path segment exactly — not a bare prefix — so a page
		// like /membership/ is not isolated by the 'members' slug.
		if ( $path === $slug || 0 === strpos( $path, $slug . '/' ) ) {
			$result = true;
			return true;
		}
	}

	// Addon hub slugs (e.g. a Circles hub at /circles/). These cannot live in the
	// fixed map above because other plugins register them at boot; CoreHubs writes
	// the live slug of every registered hub into this autoloaded option after
	// buddynext_register_hubs fires, so an addon hub route gets the same isolation
	// coverage as a core hub (card 10276700689).
	$bn_hub_slugs = json_decode( (string) get_option( 'buddynext_hub_slugs', '[]' ), true );
	if ( is_array( $bn_hub_slugs ) ) {
		foreach ( $bn_hub_slugs as $bn_slug ) {
			$bn_slug = trim( (string) $bn_slug );
			if ( '' !== $bn_slug && ( $path === $bn_slug || 0 === strpos( $path, $bn_slug . '/' ) ) ) {
				$result = true;
				return true;
			}
		}
	}

	$result = false;
	return false;
}

if ( buddynext_mu_is_bn_request() ) {
	/**
	 * Strip all non-whitelisted plugins before WordPress loads them.
	 *
	 * The whitelist is filterable so site owners can add cache or security
	 * plugins that must remain active on every request.
	 *
	 * @param string[]|mixed $plugins List of active plugin paths from wp_options.
	 * @return string[] Filtered list.
	 */
	$bn_strip_plugins = static function ( $plugins ) {
			static $busy = false;

			// The guard below reads both plugin lists, which runs this same filter
			// again; the inner pass must return the raw list untouched.
			if ( $busy || ! is_array( $plugins ) ) {
				return $plugins;
			}

			// On a network BuddyNext is network-activated, so its row is in
			// active_sitewide_plugins (keyed by plugin file) and the site's own
			// active_plugins holds the rest. Both lists are filtered here.
			$sitewide = 'site_option_active_sitewide_plugins' === current_filter();
			$names    = $sitewide ? array_keys( $plugins ) : $plugins;

			// Self-guard: if BuddyNext itself is not active (on this site or
			// network-wide), do nothing. A mu-plugin left behind after BuddyNext is
			// deactivated must never strip plugins on /members/, /spaces/ etc. (it
			// matches those paths by slug and cannot tell BuddyNext is gone) — that
			// would break the site. With BuddyNext inactive the mu-plugin is inert.
			$busy      = true;
			$site_list = (array) get_option( 'active_plugins', array() );
			$net_list  = is_multisite() ? array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) : array();
			$busy      = false;
			if ( ! in_array( 'buddynext/buddynext.php', array_merge( $site_list, $net_list ), true ) ) {
				return $plugins;
			}

			// Essentials that must ALWAYS survive — BuddyNext + Pro, operational
			// plugins, AND the full in-house integration family. The family is
			// hard-coded here (not left to the option below) so Portfolio tabs / nav
			// appear even on the very first request, or when a tester's mu-plugin
			// file is stale, or before PluginIsolation has populated the option.
			// Keep in sync with PluginIsolation::CORE_INTEGRATIONS + the Pro
			// buddynext_isolation_plugins filter.
			// Rendered from PluginIsolation::essentials() when this file is written
			// - see the placeholder substitution in the generator. This used to be a
			// second hand-written copy of that list, kept in step by a comment
			// reading "keep in sync"; a comment is not a sync mechanism. The literal
			// array is still needed because a mu-plugin runs before plugins load and
			// cannot call into the class - but it is now derived, not maintained.
			// Master switch, read DIRECTLY (card 10264291719 RFT round 4). When
			// isolation is off we strip nothing. Reading buddynext_isolation_enabled
			// here, not inferring "off" from the buddynext_isolation_plugins mirror,
			// makes off deterministic: that mirror is refreshed on init:20, one hook
			// AFTER this filter runs, so the first front-end request after an update
			// can still read a stale mirror and strip with isolation off. Default '0'
			// (off), matching PluginIsolation::is_enabled().
			if ( '1' !== (string) get_option( 'buddynext_isolation_enabled', '0' ) ) {
				return $plugins;
			}

			$essentials = @@BN_MU_ESSENTIALS@@;

			// Keep-by-default. Isolation strips ONLY the plugins the owner explicitly
			// chose to skip on BuddyNext routes, mirrored (autoloaded, so this read
			// rides the alloptions/object cache) into `buddynext_isolation_plugins`.
			// We do not maintain a curated allow-list of third-party plugins — there
			// are 60k+ and any list is incomplete — so a firewall, paywall, consent
			// or translation plugin is NEVER stripped unless the owner named it.
			$stored = get_option( 'buddynext_isolation_plugins', '' );
			$strip  = is_string( $stored ) ? json_decode( $stored, true ) : $stored;
			if ( ! is_array( $strip ) ) {
				$strip = array();
			}

			// Hard safety floor: the in-house family is never stripped, whatever the
			// mirror says — the mu-plugin can run against a stale option.
			$strip = array_values( array_diff( $strip, $essentials ) );
			if ( empty( $strip ) ) {
				return $plugins;
			}

			// Dependency fail-safe: never strip a plugin that a KEPT plugin declares
			// as required via its `Requires Plugins:` header (WP 6.5+). WordPress
			// plugins are not independent — a dependant whose parent is filtered out
			// fatals at load, before any BuddyNext code can catch it, taking every
			// community route down with a 500 (stripping WooCommerce while keeping
			// WooCommerce Subscriptions is the common shape). We read the same registry
			// core uses to block deactivating a needed parent, so a stale mirror
			// degrades to "stripped less than asked", never a fatal (card 10296851425).
			// Scan only the THIRD-PARTY kept plugins. Our in-house family (the
			// $essentials floor) is always kept, and its members only ever require
			// each other - every Pro plugin requires its own free base, which is
			// itself in the floor - so a family plugin can never require a strippable
			// plugin, and reading its header is wasted work. Excluding the floor
			// shrinks the scan from ~every active plugin to just the third-party
			// plugins the owner kept, which is what bounds the per-request cost -
			// no cross-request cache, no front-end write (card 10317874510). The
			// per-request static still avoids re-reading within a request, since
			// option_active_plugins is filtered many times.
			static $bn_required_slugs_cache = array();
			$scan     = array_values( array_diff( array_diff( $names, $strip ), $essentials ) );
			$scan_key = md5( implode( '|', $scan ) );
			if ( ! isset( $bn_required_slugs_cache[ $scan_key ] ) ) {
				$required_slugs = array();
				foreach ( $scan as $kept_file ) {
					$kept_path = WP_PLUGIN_DIR . '/' . $kept_file;
					if ( ! is_readable( $kept_path ) ) {
						continue;
					}
					$dep = get_file_data( $kept_path, array( 'RequiresPlugins' => 'Requires Plugins' ) );
					if ( empty( $dep['RequiresPlugins'] ) ) {
						continue;
					}
					foreach ( explode( ',', $dep['RequiresPlugins'] ) as $req_slug ) {
						$req_slug = trim( $req_slug );
						if ( '' !== $req_slug ) {
							$required_slugs[ $req_slug ] = true;
						}
					}
				}
				$bn_required_slugs_cache[ $scan_key ] = $required_slugs;
			}
			$required_slugs = $bn_required_slugs_cache[ $scan_key ];
			if ( ! empty( $required_slugs ) ) {
				$strip = array_values(
					array_filter(
						$strip,
						static function ( $strip_file ) use ( $required_slugs ) {
							// Plugin file "woocommerce/woocommerce.php" -> slug "woocommerce".
							return ! isset( $required_slugs[ strtok( (string) $strip_file, '/' ) ] );
						}
					)
				);
				if ( empty( $strip ) ) {
					return $plugins;
				}
			}

			// Keep every active plugin except the owner's explicit strip choices.
			$kept = array_values( array_diff( $names, $strip ) );
			return $sitewide ? array_intersect_key( $plugins, array_flip( $kept ) ) : $kept;
	};
	add_filter( 'option_active_plugins', $bn_strip_plugins );
	if ( is_multisite() ) {
		add_filter( 'site_option_active_sitewide_plugins', $bn_strip_plugins );
	}
}
MUPLUGIN;
		// phpcs:enable Squiz.Strings.DoubleQuoteUsage.NotRequired

		// Stamp the generated mu-plugin with the LIVE BuddyNext version so it always
		// matches the plugin. maybe_refresh_mu_plugin() then detects a stale on-disk
		// copy simply by comparing its Version header to BUDDYNEXT_VERSION and
		// rewrites it — no manual mu-plugin edits, no version bump to remember.
		// Render the canonical keep-alive list into the generated file. var_export
		// emits valid PHP for a flat string array, so the mu-plugin gets a literal
		// it can use before any class is loadable, while the list itself is only
		// ever maintained in one place.
		$content = str_replace(
			'@@BN_MU_ESSENTIALS@@',
			var_export( PluginIsolation::essentials(), true ), // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export
			$content
		);

		return str_replace( '@@BN_MU_VERSION@@', (string) BUDDYNEXT_VERSION, $content );
	}

	/**
	 * The hubs whose page is due but not there: allowed on this site and not published.
	 *
	 * @return HubDescriptor[]
	 */
	public static function missing_hub_pages(): array {
		// This can run at activation before the normal boot path; make
		// sure the hub registry is populated.
		if ( ! HubRegistry::instance()->has( 'feed' ) ) {
			CoreHubs::register( HubRegistry::instance() );
		}

		$missing = array();
		foreach ( HubRegistry::instance()->all() as $hub ) {
			if ( ! $hub->backing_page ) {
				continue;
			}

			/**
			 * Filters whether a hub's backing page should be created.
			 *
			 * A hub that cannot work yet should not leave a published page behind
			 * for the theme's page-list to advertise. Messages is the case in
			 * hand: it requires the WPMediaVerse engine, and BuddyNext published
			 * the page regardless, so a site without MediaVerse carried a
			 * /messages/ page that no one could use.
			 *
			 * This only ever declines to CREATE. An existing page is never
			 * deleted, unpublished or edited by this plugin — if the owner has one,
			 * it is theirs, and a plugin toggle must not touch their content.
			 *
			 * @since 1.1.6
			 *
			 * @param bool          $create Whether to create the page. Default true.
			 * @param HubDescriptor $hub    The hub being considered.
			 */
			if ( ! (bool) apply_filters( 'buddynext_create_hub_page', true, $hub ) ) {
				continue;
			}

			$existing_id = (int) get_option( $hub->page_option, 0 );
			if ( $existing_id > 0 && 'publish' === get_post_status( $existing_id ) ) {
				continue;
			}
			$missing[] = $hub;
		}
		return $missing;
	}

	/**
	 * Create the BuddyNext hub backing pages if they do not already exist.
	 *
	 * Iterates the HubRegistry and creates one published WP page per hub that
	 * has backing_page === true. Hubs with backing_page === false (e.g. onboarding)
	 * are skipped. Safe to call on every activation — existing published pages are
	 * left untouched.
	 *
	 * @return void
	 */
	public static function create_hub_pages(): void {
		foreach ( self::missing_hub_pages() as $hub ) {
			$slug = (string) get_option( $hub->slug_option, $hub->default_slug );
			if ( '' === $slug ) {
				$slug = $hub->default_slug;
			}

			/*
			 * ADOPT before creating. This loop decided "does the page exist?" purely
			 * from the stored option, so if that option was ever lost while the page
			 * itself survived — a partial restore, a half-finished migration, an
			 * option table rolled back — the next run inserted a SECOND page with
			 * the same slug. WordPress then suffixes it (messages-2), and the hub
			 * quietly starts serving a different URL from the one the owner's menus
			 * and links point at.
			 *
			 * Claiming the existing page is both safer and what the owner means.
			 */
			$existing_by_slug = get_page_by_path( $slug );
			if ( $existing_by_slug instanceof \WP_Post && 'publish' === $existing_by_slug->post_status ) {
				update_option( $hub->page_option, (int) $existing_by_slug->ID );
				update_option( $hub->slug_option, $slug );
				continue;
			}

			$page_id = wp_insert_post(
				array(
					'post_title'     => $hub->title,
					'post_name'      => $slug,
					'post_content'   => $hub->shortcode,
					'post_status'    => 'publish',
					'post_type'      => 'page',
					'comment_status' => 'closed',
				)
			);
			if ( $page_id > 0 ) {
				update_option( $hub->page_option, $page_id );
				update_option( $hub->slug_option, $slug );
			}
		}

		// Never flush here. On the activation request BuddyNext was not loaded at
		// plugins_loaded, so PageRouter::register_rewrites() has not run — a direct
		// flush would persist a rewrite_rules option WITHOUT any BuddyNext rule,
		// 404ing every deep route until permalinks are manually resaved (and
		// maybe_flush_rewrites() would not repair it because the stored router
		// version still matches). Clearing the sentinel makes PageRouter perform
		// the complete flush on the next normal request, after the rules exist.
		delete_option( 'buddynext_router_version' );
	}

	/**
	 * Delete the hub backing pages on an opt-in full-wipe uninstall.
	 *
	 * The companion to create_hub_pages(): reads each buddynext_page_* pointer
	 * (HUB_PAGE_OPTIONS) and force-deletes that WP page, so a full wipe does not
	 * leave published pages carrying dead [buddynext_*] shortcodes behind. Called
	 * from uninstall.php ONLY on the opt-in path ($bn_delete_data === true) and
	 * BEFORE the option sweep removes the pointers; the default uninstall path
	 * leaves owner-visible pages in place, per WordPress convention.
	 *
	 * @return void
	 */
	public static function delete_hub_pages(): void {
		foreach ( self::HUB_PAGE_OPTIONS as $option ) {
			$page_id = (int) get_option( $option, 0 );
			if ( $page_id > 0 && 'page' === get_post_type( $page_id ) ) {
				wp_delete_post( $page_id, true );
			}
		}
	}
}
