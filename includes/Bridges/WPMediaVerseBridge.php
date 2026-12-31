<?php // phpcs:disable WordPress.Files.FileName.NotHyphenatedLowercase,WordPress.Files.FileName.InvalidClassFileName -- PSR-4 naming used throughout this plugin.
/**
 * WPMediaVerse bridge.
 *
 * Connects BuddyNext to the WPMediaVerse DM engine. Responsible for:
 *
 * 1. Declaring BuddyNext as active so WPMediaVerse's NotificationListener
 *    skips its own notification (avoids duplicates).
 * 2. Blocking DMs from users who are blocked via bn_blocks.
 * 3. Routing new-message events into bn_notifications (type bn.new_message)
 *    so the BuddyNext notification system handles delivery + email prefs.
 *
 * Only boots if WPMediaVerse free is active — checked at hook time via
 * class_exists, not on load, so activation order doesn't matter.
 *
 * @package BuddyNext\Bridges
 */

declare( strict_types=1 );

namespace BuddyNext\Bridges;

defined( 'ABSPATH' ) || exit;

use BuddyNext\Moderation\ModerationService;
use BuddyNext\Moderation\SafeguardService;
use BuddyNext\Notifications\GroupedItems;
use BuddyNext\Notifications\NotificationService;
use BuddyNext\Media\MediaClient;
use BuddyNext\Media\Galleries;
use BuddyNext\Spaces\SpacePostGuard;
use BuddyNext\Spaces\SpaceVisibility;
use BuddyNext\Feed\PostService;
use BuddyNext\Feed\IntegrationActivity;

/**
 * WPMediaVerse ↔ BuddyNext integration layer.
 */
class WPMediaVerseBridge {

	/**
	 * MediaVerse's one answer to "may this member comment on this item" (2.8.1,
	 * includes/Social/CommentService.php): the item's switch plus mvs_can_comment.
	 */
	public const MVS_CAN_COMMENT = '\\WPMediaVerse\\Social\\CommentService::can_comment';

	/**
	 * Per-request documents app config, keyed by viewer id (see documents_config()).
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private static array $documents_config_memo = array();

	/**
	 * Per-request answer to "may this member moderate media?", keyed by user id.
	 *
	 * @var array<int, bool>
	 */
	private static array $moderation_answers = array();

	/**
	 * Re-entrancy guard for the two-way follow mirror: true while this bridge is
	 * propagating a follow/unfollow into the other store, so the reciprocal
	 * action it triggers there is ignored instead of looping back.
	 *
	 * @var bool
	 */
	private bool $mirroring_follow = false;

	/**
	 * Raised while a report status is copied across, so the two sides do not echo it back.
	 *
	 * @var bool
	 */
	private bool $mirroring_report = false;

	/**
	 * Action Scheduler hook that continues trashing a big space drive.
	 */
	public const DRIVE_MEDIA_HOOK = 'buddynext_space_drive_media_trash';

	/**
	 * Media items trashed per run.
	 */
	public const DRIVE_MEDIA_PER_RUN = 200;

	/**
	 * What can be reported in either plugin and is handled in BuddyNext's queue.
	 */
	private const SHARED_REPORTS = array( 'media', 'message', 'user' );

	/**
	 * Flag reason carried from the pre-send content gate to the post-send report.
	 *
	 * A DM is checked before it is written (mvs_message_content_check), so at flag
	 * time there is no message ID to report against. The reason is parked here and
	 * consumed by on_message_sent(), which runs once the row exists. Cleared on
	 * consumption so it cannot leak onto a later message in the same request.
	 *
	 * @var string
	 */
	private string $pending_dm_flag = '';

	/**
	 * Space whose chat the flagged message is in, 0 for a direct message.
	 *
	 * @var int
	 */
	private int $pending_dm_space = 0;

	/**
	 * File being deleted that waited for approval, 0 when none (see note_waiting_file()).
	 *
	 * @var int
	 */
	private int $deleted_while_waiting = 0;

	/**
	 * What the word check answered about words MediaVerse is saving, by kind, until they are saved:
	 * the flag verdict (or null) and the text it was about.
	 *
	 * @var array<string, array{0: \WP_Error|null, 1: string}>
	 */
	private array $checked_text = array();

	/**
	 * True while a media comment is being mirrored onto its feed card.
	 *
	 * @var bool
	 */
	private static bool $mirroring_comment = false;

	/**
	 * True while a media item's earlier comments are being carried onto its card.
	 *
	 * @var bool
	 */
	private static bool $carrying_comments = false;

	/**
	 * Attach the DM safety gates.
	 *
	 * Registered independently of the Platform > Features toggle and of this
	 * bridge's display half, because BuddyNext's DM surface does not depend on
	 * either: `MessagesData::available()` resolves the engine directly, so
	 * `/messages/` stays live whenever the engine is present and WPMediaVerse's
	 * Messages switch is on. Gating these filters on the Features toggle would
	 * leave BuddyNext serving DM while `bn_blocks` and auto-moderation stopped
	 * applying - the Block button lying. "Who can message you" is WPMediaVerse's
	 * own rule and needs nothing from here.
	 *
	 * Called from Plugin::init() via buddynext_load_bridges, before init().
	 */
	public function init_dm_gates(): void {
		if ( ! class_exists( 'WPMediaVerse\Core\Plugin' ) ) {
			return;
		}

		add_filter( 'mvs_media_response', array( $this, 'add_time_label' ) );

		// Gate DMs on bn_blocks.
		add_filter( 'mvs_can_send_message', array( $this, 'check_block' ), 10, 3 );
		// Say why: a suspended sender is told so, not that they were blocked.
		add_filter( 'mvs_dm_denial_reason', array( $this, 'suspended_denial_reason' ), 10, 2 );
		add_filter( 'mvs_dm_denial_message', array( $this, 'suspended_denial_message' ), 10, 2 );

		// Run DM text through auto-moderation (banned words + Pro rules) so a member
		// can't plant blocked content in a direct message — posts/comments/profile
		// are guarded; DMs were not.
		add_filter( 'mvs_message_content_check', array( $this, 'moderate_dm_content' ), 10, 4 );
		// Captions, album, collection, document and folder names, and photo comments (WPMediaVerse 2.8.3).
		add_filter( 'mvs_member_text_check', array( $this, 'check_media_text' ), 10, 6 );
		add_action( 'mvs_member_text_saved', array( $this, 'on_media_text_saved' ), 10, 2 );

		// A suspended member cannot start a group conversation either. The filter
		// exists from WPMediaVerse 2.7.1; on older versions it is never fired.
		add_filter( 'mvs_can_create_conversation', array( $this, 'check_can_create_conversation' ), 10, 2 );
	}

	/**
	 * Say when a media item was added in the words the feed uses, for the photo viewer.
	 *
	 * @param mixed $data Media REST response.
	 * @return mixed
	 */
	public function add_time_label( $data ) {
		if ( is_array( $data ) && ! empty( $data['date'] ) ) {
			$data['bn_time_label'] = \BuddyNext\Core\Dates::relative( (string) $data['date'] );
		}
		return $data;
	}

	/**
	 * Refuse group creation by a suspended member.
	 *
	 * Hooked on: mvs_can_create_conversation (bool $allowed, int $creator_id).
	 *
	 * @param bool $allowed    Running result.
	 * @param int  $creator_id Member creating the group.
	 * @return bool
	 */
	public function check_can_create_conversation( $allowed, $creator_id = 0 ): bool {
		return (bool) $allowed && ! $this->sender_is_suspended( (int) $creator_id );
	}

	/**
	 * Attach the integration's display hooks.
	 *
	 * Everything here is the site owner's call, gated on Platform → Features →
	 * WPMediaVerse: the media nav item and tab, follow mirroring, DM
	 * notifications, lightbox comment sync, media activity, and the
	 * single-media redirect. Switching the integration off removes all of it and
	 * WPMediaVerse behaves standalone again.
	 *
	 * The DM safety gates deliberately do not live here — see init_dm_gates().
	 *
	 * Called from Plugin::init() via buddynext_load_bridges action.
	 */
	public function init(): void {
		if ( ! class_exists( 'WPMediaVerse\Core\Plugin' ) ) {
			return;
		}

		// A post carrying a MediaVerse item whose comments are off takes no comment (MediaVerse's rule).
		add_filter( 'buddynext_comment_before_save', array( $this, 'refuse_comment_on_closed_media' ), 10, 3 );

		// Tell WPMediaVerse that BuddyNext is active so it skips its own
		// floating chat panel, standalone messages page, and notifications.
		add_filter( 'mvs_buddynext_active', '__return_true' );

		// Point WPMediaVerse user-profile links (media grid, lightbox author,
		// REST author_url) at the BuddyNext member profile. Without this, MVS
		// falls back to its own /media/@{login}/ URL, which is not a member
		// profile.
		add_filter( 'mvs_user_profile_url', array( $this, 'member_profile_url' ), 10, 2 );

		// The DM inbox warms its participants in one pass; prime their avatars with
		// it so an avatar plugin (Jetonomy) costs one query, not one per row.
		add_action( 'mvs_users_primed', array( \BuddyNext\Profile\AvatarService::class, 'prime' ), 10, 1 );

		// An @handle typed in a MediaVerse mention or document share is a
		// community handle (custom profile slug included); answer with ours.
		add_filter(
			'mvs_resolve_user',
			static fn( $user, $typed ) => $user instanceof \WP_User ? $user : \BuddyNext\Profile\Handle::user_for_identifier( (string) $typed ),
			10,
			2
		);

		// Space albums decide media privacy themselves — opt out of the engine's
		// album-privacy inheritance for them.
		add_filter( 'mvs_album_inherit_privacy', array( $this, 'skip_inherit_for_space_albums' ), 10, 2 );

		// Route new-message events into bn_notifications.
		add_action( 'mvs_message_sent', array( $this, 'on_message_sent' ), 10, 5 );
		add_action( 'mvs_message_edited', array( $this, 'file_pending_dm_flag' ) );
		// One online rule: who BuddyNext hides is hidden in the chat too, with when they last read it.
		add_filter(
			'mvs_show_online_status',
			static fn( $show, $viewer = 0, $target = 0 ): bool => $show && \BuddyNext\Realtime\PresenceService::can_see( (int) $viewer, (int) $target ),
			10,
			3
		);
		// Reading a chat clears its notice, which also keeps back the email about it (EmailSender::send()).
		add_action(
			'mvs_conversation_read',
			static function ( $id, $reader ): void {
				( new NotificationService() )->mark_read_for_object( 'conversation', (int) $id, (int) $reader );
			},
			10,
			2
		);

		// Tell a member they were added to a group chat (the chat's "X added Y" line notifies no one).
		add_action( 'mvs_group_conversation_created', array( $this, 'on_group_created' ), 10, 4 );
		add_action( 'mvs_participant_added', array( $this, 'on_participant_added' ), 10, 2 );

		// Notify media owner when someone favourites their content.
		add_action( 'mvs_favorite_toggled', array( $this, 'on_favorite_toggled' ), 10, 3 );

		// Answer for the two object types WPMediaVerse owns, so a report, reaction
		// or comment on a message or media id that does not exist is refused.
		add_filter( 'buddynext_object_exists', array( $this, 'object_exists' ), 10, 3 );
		add_filter( 'buddynext_report_target_hidden', array( $this, 'report_target_hidden' ), 10, 4 );

		// Media reactions and mentions reach the bell through WPMediaVerse's own
		// notification contract (IntegrationNotificationListener), not from here.

		// Space document drives (MVS Pro 2.4.0). MVS holds an opaque drive id and
		// asks US who may see and write a space:<id> drive — it never reads bn_*
		// tables, so the two plugins cannot disagree about space membership. We
		// answer from the ONE canonical resolver (SpaceVisibility + the member
		// role), never a second copy of the rules, and only when the space owner
		// has turned the drive on (mvs_documents_tab, off by default).
		// BuddyNext is the avatar authority across the suite, so it answers the
		// flag MediaVerse publishes about avatars.
		//
		// This answers `mvs_has_custom_avatar`, NOT `mvs_profile_data`. The
		// profile payload was the wrong seam: it fixed get_profile() and nothing
		// else, while every MediaVerse TEMPLATE calls has_custom_avatar()
		// directly (dashboard-content.php, profile-edit.php, Shortcodes.php and
		// Pro's pinterest/profile.php). So the REST payload said the member had
		// an avatar and the screens they actually looked at still asked them to
		// upload one. MediaVerse builds the payload key FROM has_custom_avatar(),
		// so answering the boolean fixes the payload too - one seam, one answer,
		// and no way for the two to disagree again.
		add_filter( 'mvs_has_custom_avatar', array( $this, 'profile_avatar_flag' ), 10, 2 );

		add_filter( 'mvs_document_drive_access', array( $this, 'space_drive_access' ), 10, 4 );

		/*
		 * NOT DEAD CODE, though a sweep will read them that way. These three answer
		 * live MVS REST seams that BuddyNext's OWN Files tab happens to bypass
		 * because it renders server-side (drive_view_core), so nothing here calls
		 * them - but the engine still fires them for the app and any API client:
		 *
		 * - drive_visible: the 403-vs-404 refusal on GET a drive
		 *   (AbstractDocumentController). Without our answer a joinable space drive
		 *   returns a misleading 404 and the frozen `mvs_drive_forbidden` (403,
		 *   "exists, join to see") becomes unreachable - a hole in the contract,
		 *   not a leak (a secret space stays 404 by default).
		 * - drives_for_user + drive_label: the drive picker / discovery on
		 *   GET /drives (DocumentController) - how a client lists and names the
		 *   space drives a member may write to. Our Files tab knows its own drive
		 *   already, so it never asks; a mobile client has no other way.
		 *
		 * Do not remove them because grep finds no in-tree caller.
		 */
		add_filter( 'mvs_document_drive_visible', array( $this, 'space_drive_visible' ), 10, 4 );
		add_filter( 'mvs_document_drives_for_user', array( $this, 'space_drives_for_user' ), 10, 2 );
		add_filter( 'mvs_document_drive_label', array( $this, 'space_drive_label' ), 10, 3 );

		// Who may MODERATE a space's linked files (remove another member's "Link
		// file" link). The drive-access ladder above maps BOTH member and
		// moderator to 'write', so it cannot answer moderation on its own — this
		// separates a space's moderators/owner from its rank-and-file members,
		// the same way Eventonomy's evnm_user_can_unbind_space does. A regular
		// member can still remove their OWN link; Pro checks file ownership too.
		add_filter( 'mvs_document_can_moderate_space', array( $this, 'space_files_can_moderate' ), 10, 3 );

		// The fifth drive filter (MV Pro froze it in 2.4.0). Documents got a drive
		// at ingest from day one; media never did, so every upload landed on the
		// uploader's personal drive and `space` privacy was unreachable for media.
		add_filter( 'mvs_media_drive', array( $this, 'space_media_drive' ), 10, 3 );

		// Community moderators moderate media too. MediaVerse keeps every rule
		// behind moderate_mvs_media; BuddyNext only says who its moderators are.
		add_filter( 'user_has_cap', array( $this, 'grant_media_moderation' ), 10, 4 );
		// A reported photo or video removed from the report queue goes to the
		// MediaVerse trash, and its author gets the takedown notice.
		add_filter( 'buddynext_content_removal_handled', array( $this, 'remove_reported_media' ), 10, 3 );
		add_filter( 'buddynext_removable_object_types', array( $this, 'removable_media' ) );
		add_filter( 'buddynext_removed_content_author', array( $this, 'reported_media_author' ), 10, 3 );
		add_filter( 'buddynext_report_space', array( $this, 'reported_media_space' ), 10, 3 );

		// A document shared from the composer renders as a link-out card. The
		// post stores only the document id; this seam resolves the card PER VIEWER
		// so a private document's title is never snapshotted into someone else's
		// feed.
		add_filter( 'buddynext_render_post_body_document', array( $this, 'render_document_card' ), 10, 2 );
		add_filter( 'buddynext_feed_item_enriched', array( $this, 'fill_document_card' ), 21 );

		// One notification per action (owner decision 2026-09-27): for the types
		// BuddyNext notifies itself - follows, media comments, favorites and direct
		// messages - BuddyNext keeps the bell row and the email. Reactions and mentions
		// stay WPMediaVerse's. The push goes to one app (decision 8, 2026-12-20): from
		// MediaVerse 2.8.2 a host-owned type still reaches the member's MediaVerse app,
		// and BuddyNext skips its own push when they have that app. An older MediaVerse
		// has no such filter, so it is told to skip the type outright, as before.
		if ( self::mediaverse_has_host_owned_types() ) {
			add_filter( 'mvs_host_owned_notification_types', array( $this, 'host_owned_mvs_types' ) );
		} else {
			add_filter( 'mvs_should_send_notification', array( $this, 'skip_duplicate_mvs_notification' ), 10, 3 );
		}
		add_filter( 'buddynext_notification_product', array( $this, 'product_of_type' ), 10, 2 );

		// Media bell rows follow WPMediaVerse's own "who may see this media" rule.
		add_filter( 'buddynext_notification_visible_rows', array( $this, 'filter_visible_media_rows' ) );

		// Keep the WPMediaVerse follow graph (mvs_follows) and BuddyNext's
		// (bn_follows) in sync both ways. MVS profiles and BN profiles otherwise
		// show divergent follow state for the same pair. A re-entrancy guard plus
		// an is_following() short-circuit prevents the mirror from looping.
		// MediaVerse 2.6.5+ asks before it records a follow, so BuddyNext decides
		// first and a private account never sees an active follow it must withdraw.
		add_filter( 'mvs_can_follow', array( $this, 'can_follow' ), 10, 3 );
		// The Roles screen's Report content permission covers MediaVerse's Report
		// buttons (lightbox, media page) and its report write path too.
		add_filter( 'mvs_reports_enabled', array( $this, 'reports_enabled_for_member' ) );
		// One switch for account deletion (Settings - Privacy), whichever plugin's app or screen asks.
		add_filter( 'mvs_account_deletion_allowed', array( \BuddyNext\Profile\ProfileController::class, 'deletion_allowed' ), 10, 0 );
		// Before a site's own filter, which still has the last word.
		add_filter( 'buddynext_app_legal', array( $this, 'app_legal' ), 5 );
		add_filter( 'mvs_follow_is_requested', array( $this, 'follow_is_requested' ), 10, 3 );
		add_action( 'mvs_user_followed', array( $this, 'mirror_mvs_follow' ), 10, 2 );
		add_action( 'mvs_user_unfollowed', array( $this, 'mirror_mvs_unfollow' ), 10, 2 );
		add_action( 'mvs_follow_request_withdrawn', array( $this, 'withdraw_pending_follow' ), 10, 2 );
		add_action( 'buddynext_user_followed', array( $this, 'mirror_bn_follow' ), 10, 2 );
		add_action( 'buddynext_user_unfollowed', array( $this, 'mirror_bn_unfollow' ), 10, 2 );

		// The one-time repair of files stored wider than their post. Asked on init
		// as well as by the installer: a site that updates BuddyNext before
		// MediaVerse cannot run it yet, and must still get it once it can.
		add_action( 'init', array( self::class, 'maybe_queue_privacy_repair' ), 20, 0 );
		add_action( MediaPrivacyRepairCommand::HOOK, array( self::class, 'run_privacy_repair' ), 10, 2 );

		// A member switching their account between public and private changes the
		// audience of their public posts, so their attached media follows.
		foreach ( array( 'added_user_meta', 'updated_user_meta', 'deleted_user_meta' ) as $bn_meta_hook ) {
			add_action( $bn_meta_hook, array( $this, 'on_account_privacy_meta' ), 10, 3 );
		}
		add_action( self::RESYNC_AUTHOR_HOOK, array( $this, 'resync_author_media' ), 10, 3 );

		// A space that changes type changes who may open the files in it.
		add_action( 'buddynext_space_updated', array( $this, 'on_space_type_changed' ), 10, 4 );
		add_action( self::RESYNC_SPACE_HOOK, array( $this, 'resync_space_media' ), 10, 2 );

		// MediaVerse's friends level is BuddyNext's connections.
		// A document on a followers-only or connections-only post: MediaVerse has
		// no document level for those crowds, so it asks whether the viewer may
		// read the post the file is on.
		add_filter( 'mvs_document_readable_via_post', array( $this, 'document_readable_via_post' ), 10, 4 );

		add_filter( 'mvs_are_friends', array( $this, 'are_friends' ), 10, 3 );
		add_filter( 'mvs_friend_ids', array( $this, 'friend_ids' ), 10, 2 );

		// ...so a member can choose it, in BuddyNext's word. MediaVerse offers the level only
		// where BuddyPress has a friends component, and calls it Friends.
		add_filter( 'mvs_privacy_choices', array( $this, 'offer_connections_level' ) );
		add_filter( 'mvs_privacy_labels', array( $this, 'name_connections_level' ) );

		// Followers-only media: BuddyNext's own follow list has the last word. Late,
		// so a grant another rule already made (a competition entry) is left alone.
		add_filter( 'mvs_privacy_can_view', array( $this, 'followers_only_needs_a_bn_follow' ), 20, 4 );
		add_filter( 'mvs_privacy_can_view', array( $this, 'members_only_opens_media' ), 10, 4 );

		// A BuddyNext block is a block here too: the blocked member cannot open,
		// favourite, react to or comment on the blocker's media, and either side
		// disappears from the other's lists. MediaVerse keeps its own block list;
		// these two filters add BuddyNext's to it. MediaVerse 2.6.5+.
		add_filter( 'mvs_safety_refuses', array( $this, 'bn_block_refuses_media' ), 10, 4 );
		add_filter( 'mvs_blocked_either_way_ids', array( $this, 'bn_blocked_ids' ), 10, 2 );
		// The files of a members-only post are part of what is locked.
		add_filter( 'mvs_safety_refuses', array( $this, 'members_only_refuses_media' ), 10, 4 );
		// A space's own files close to new comments and reactions with the space.
		add_filter( 'mvs_can_comment', array( $this, 'space_takes_activity' ), 20, 3 );
		add_filter( 'mvs_can_react', array( $this, 'space_takes_activity' ), 20, 3 );
		// Who may look at a file but not react, comment, save or share.
		add_filter( 'mvs_can_take_part', array( $this, 'takes_part_in_media' ), 10, 3 );

		// A report on media, a message or a member lands in the one BuddyNext moderation queue, where the
		// moderator's Remove, Warn, Strike and Suspend already work. MediaVerse
		// keeps its own row (it owns the duplicate check and the auto-hide count).
		add_action( 'mvs_report_submitted', array( $this, 'queue_media_report' ), 10, 6 );
		add_action( 'buddynext_reports_actioned', array( $this, 'close_mvs_media_report' ), 10, 3 );

		// Photos, videos and audio on a deleted space's drive go with it. The
		// document half of the drive is MediaVerse Pro's own cleanup.
		add_action( 'buddynext_purge_space_data', array( $this, 'trash_space_drive_media' ), 10, 1 );
		add_action( self::DRIVE_MEDIA_HOOK, array( $this, 'trash_space_drive_media' ), 10, 3 );
		add_action( 'mvs_report_resolved', array( $this, 'close_bn_media_report' ), 10, 5 );

		// MediaVerse's floating chat shows on every page (owner 2026-12-09). Its
		// "full inbox" opens BuddyNext Messages, and it stays off that page, where
		// the full inbox already is.
		add_filter( 'mvs_messages_url', array( $this, 'chat_inbox_url' ) );
		add_filter( 'mvs_should_render_chat_panel', array( $this, 'hide_chat_on_messages_page' ) );

		// The chat's companion script: the profile Message button where no chat
		// panel answers it, and one live unread count on every Messages badge.
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_message_bridge' ) );

		// Unified nav: inject "Media" link into the BuddyNext left rail. This adds
		// a link to the media surface on BuddyNext's OWN pages — it does not alter
		// any WPMediaVerse page.
		add_filter( 'buddynext_rail_items', array( $this, 'inject_media_nav_item' ) );

		// Owner control: register the Media feature on the integration registry so
		// the owner can hide its tab/rail item + media activity from BuddyNext ->
		// Integrations. Scoped to MEDIA only - Direct Messaging shares this engine
		// and is never gated here, so DMs keep working when Media is hidden.
		add_filter( 'buddynext_integrations', array( $this, 'register_integration' ) );

		// WPMediaVerse pages (e.g. /explore-media/) render as the plugin's own
		// default — BuddyNext does not wrap them in its hub shell or inject its
		// sidebar, per the owner rule that BN must not touch MediaVerse pages.

		// NOTE: /messages/ is now a fully NATIVE BuddyNext surface (templates/
		// messages/native.php + the buddynext/messages store) consuming the engine
		// via mvs/v1 — no MVS chat screen is embedded. The former
		// buddynext_render_messages embed + its render_messages()/
		// enqueue_messaging_assets()/print_messaging_config() helpers were removed.

		// NOTE: BuddyNext consumes WPMediaVerse at the REST/API level ONLY and
		// owns 100% of its own UX — WPMediaVerse JS/CSS is never enqueued on
		// BuddyNext pages. (The former enqueue_lightbox() loaded a now-removed
		// mvs asset and 404'd; BN renders its own media + lightbox).

		// Sync MVS lightbox comments → BuddyNext activity comments.
		// When a user comments on a photo via the lightbox, create a matching
		// bn_comments entry threaded under the BuddyNext post that holds the media.
		// A media comment notifies the owner from the comment itself, whether or not
		// the photo has a feed card yet (its card is created two minutes after the
		// upload, by Action Scheduler). The copy on the card is display only and
		// notifies nobody (card 10344509261).
		// MediaVerse stops emailing when BuddyNext is active. Mentions are personal
		// and rare, so BuddyNext emails them (member can turn it off); reactions stay
		// bell-only, like BuddyNext's own post reactions.
		add_filter(
			'buddynext_notification_type_email',
			static fn( $emails, $source, $slug ) => ( 'mediaverse' === $source && 'media_mention' === $slug ) ? true : $emails,
			10,
			3
		);
		add_action( 'mvs_comment_created', array( $this, 'notify_media_comment' ), 10, 3 );
		add_action( 'mvs_comment_created', array( $this, 'sync_lightbox_comment' ), 10, 3 );
		// Withdraw the copy when the lightbox comment goes: MediaVerse deletes its
		// comments with wp_delete_comment(); an admin may trash or spam one.
		add_action( 'delete_comment', array( $this, 'withdraw_lightbox_comment' ) );
		add_action( 'trashed_comment', array( $this, 'withdraw_lightbox_comment' ) );
		add_action( 'spammed_comment', array( $this, 'withdraw_lightbox_comment' ) );
		// ...and bring it back when an admin restores it (BlogCommentSync does the same for blog comments).
		add_action( 'untrashed_comment', array( $this, 'restore_lightbox_comment' ) );
		add_action( 'unspammed_comment', array( $this, 'restore_lightbox_comment' ) );
		add_filter( 'buddynext_notification_should_send', array( $this, 'mute_mirror_notifications' ) );
		// Media notifications open the post the media is in, or the media page.
		add_filter( 'buddynext_media_notification_url', array( $this, 'media_notification_url' ), 10, 2 );
		// After the contract listener (10), which answers with MediaVerse's own /media/ link.
		add_filter( 'buddynext_notification_url', array( $this, 'mediaverse_notice_url' ), 20, 5 );

		// Surface standalone WPMediaVerse uploads in the activity feed. The
		// upload itself fired no feed entry before, so media shared from the
		// "Upload Media" surface never appeared in the community feed. Deferred +
		// guarded so a photo posted through the BuddyNext composer — which uploads
		// via the same WPMediaVerse path and then creates its OWN feed post — is
		// never duplicated.
		add_action( 'mvs_media_uploaded', array( $this, 'on_media_uploaded' ), 10, 4 );
		// MediaVerse holds an upload for approval: the post that carries it waits too, and its own notice covers both.
		add_action( 'mvs_moderation_changed', array( $this, 'settle_waiting_posts' ), 20, 3 );
		add_action( 'mvs_held_upload_published', array( $this, 'on_held_upload_published' ) );
		add_filter( 'mvs_should_send_notification', array( $this, 'post_notice_covers_upload' ), 10, 5 );
		// A public album is one card of its own (and its photos are not posted one by one).
		( new MediaVerseAlbumCards() )->register();
		add_action( 'buddynext_feed_home_before', array( $this, 'render_stories_bar' ) );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_stories_bar_module' ) );

		// Keep an attached media file's engine privacy in step with the privacy of
		// the post it is attached to — on create AND on edit. See
		// sync_post_media_privacy() for why the post is the moment that matters.
		// Typed feed card for a bridge-published media upload. Every other bridge
		// renders through this seam (event, course, job, listing, badge); media was
		// the one that never registered, because its type was intercepted by the
		// photo branch upstream and never reached the seam at all.
		add_filter( 'buddynext_render_post_body_media', array( $this, 'render_feed_card' ), 10, 2 );
		add_filter( 'buddynext_integration_card_preview', array( $this, 'explore_card_preview' ), 10, 2 );
		add_filter( 'buddynext_card_live', array( $this, 'live_media_cards' ), 10, 4 );
		add_filter( 'rest_request_after_callbacks', array( $this, 'stage_chat_poster' ), 10, 3 );
		// Card label + icon, read by the feed card and the Explore card alike.
		add_filter(
			'buddynext_integration_card_types',
			static function ( array $types ): array {
				$types['media']    = array(
					'label' => __( 'Media', 'buddynext' ),
					'icon'  => 'image',
				);
				$types['document'] = array(
					'label' => __( 'Document', 'buddynext' ),
					'icon'  => 'file-text',
				);
				return $types;
			}
		);

		add_action( 'buddynext_post_created', array( $this, 'on_post_privacy_changed' ), 10, 1 );
		add_action( 'buddynext_post_updated', array( $this, 'on_post_privacy_changed' ), 10, 1 );
		add_action( 'buddynext_post_files_left', array( $this, 'close_files_left' ), 10, 2 );
		// A photo goes out of sight with the post that reports or a moderator hid, and comes back with it.
		add_action( 'buddynext_post_auto_hidden', array( $this, 'hold_files_under_review' ), 10, 1 );
		add_action( 'buddynext_post_restored', array( $this, 'hold_files_under_review' ), 10, 1 );
		add_filter( 'mvs_safety_refuses', array( $this, 'space_moderator_sees_held_media' ), 5, 4 );
		// A file narrowed or widened after posting changes who may see its photo post.
		add_action( 'mvs_media_privacy_changed', array( $this, 'on_media_privacy_changed' ), 10, 1 );
		add_action( 'buddynext_mvs_media_activity', array( $this, 'publish_media_activity' ), 10, 3 );
		add_action( 'buddynext_mvs_group_activity', array( $this, 'publish_group_activity' ), 10, 2 );
		add_filter( 'mvs_story_keep_item', array( $this, 'keep_story_item_in_post' ), 10, 2 );

		// Withdraw the media feed card when its source is deleted, so the feed
		// never points at dead content — mirroring what JetonomyBridge and
		// CareerBoardBridge already do on delete. WPMediaVerse's mvs_media_deleted
		// hook carries the pre-delete permalink (the slug row is already gone by
		// the time it fires), which is the exact link_url the card was keyed on.
		add_action( 'mvs_media_deleted', array( $this, 'on_media_deleted' ), 10, 3 );

		// A file linked into an OPEN space reads like one uploaded there: public.
		add_action( 'mvs_document_linked_to_space', array( $this, 'on_document_linked_to_space' ), 10, 3 );

		// The MEDIA half of the same lifecycle. WPMediaVerse fires mvs_media_trashed
		// / mvs_media_restored with the SAME three args as mvs_media_deleted, built
		// so this bridge can withdraw the mirrored 'media' feed card on trash and
		// re-add it on restore. Trash is the everyday "delete" from the app and its
		// UI; without this a trashed video or audio upload leaves a feed card that
		// points at content now in the bin. Restore re-publishes the card - it
		// stores only a reference to the media (see publish_media_activity), so it
		// reconstructs exactly, and publish is idempotent by URL. Privacy is NOT
		// mirrored here: the card resolves per viewer at render (hydrate_media_
		// preview), which is strictly more correct than a blunt privacy-change
		// withdrawal that would also hide a members-scoped upload from the members
		// who may still see it.
		add_action( 'mvs_media_before_delete', array( $this, 'note_waiting_file' ) );
		add_action( 'mvs_media_trashed', array( $this, 'on_media_trashed' ), 10, 3 );
		add_action( 'mvs_media_restored', array( $this, 'on_media_restored' ), 10, 3 );

		// Media links resolve to the activity the item was posted in, not a
		// dedicated /media/{slug}/ page — every upload already becomes an activity
		// (photo post or media card), so a standalone public page per item is
		// redundant SEO/crawl surface the owner rarely wants. Owner can switch to
		// dedicated pages (Settings -> General -> Discovery). Standalone MVS (no BN)
		// keeps its native single pages: this filter simply isn't attached there.
		add_filter( 'mvs_single_media_redirect', array( $this, 'redirect_single_media' ), 10, 3 );

		// The search Media tab finds library items by their own title and description.
		add_filter( 'buddynext_search_media_library', array( $this, 'search_media_library' ), 10, 5 );
	}

	/**
	 * When true, `on_media_uploaded()` skips the standalone-upload feed sync for
	 * the current request. Set by BuddyNext-owned upload surfaces (composer,
	 * avatar, cover, comment media) because those either create their own post
	 * explicitly on submit or create none at all — only the standalone
	 * WPMediaVerse "Upload Media" surface should auto-surface in the feed.
	 *
	 * @var bool
	 */
	private static $suppress_upload_activity = false;

	/**
	 * Toggle auto feed-sync suppression for BuddyNext-originated uploads.
	 *
	 * BuddyNext upload endpoints wrap their engine `handle()` call in this so an
	 * abandoned or removed composer photo — and avatar/cover changes — never
	 * auto-publish a post the member never confirmed. `mvs_media_uploaded` fires
	 * synchronously inside `handle()`, so a request-scoped flag is sufficient.
	 *
	 * @param bool $suppress Whether to suppress the next upload's feed sync.
	 * @return void
	 */
	public static function suppress_upload_activity( bool $suppress = true ): void {
		self::$suppress_upload_activity = $suppress;
	}

	/**
	 * Defer a feed entry for a fresh WPMediaVerse upload.
	 *
	 * Runs on `mvs_media_uploaded`. Only standalone WPMediaVerse uploads (the
	 * dashboard "Upload Media" surface, which posts to `mvs/v1/media` directly)
	 * should auto-surface here. BuddyNext-originated uploads route through
	 * `buddynext/v1/me/media` and set the suppression flag, so a composer photo
	 * only ever posts when the member explicitly clicks Post (via PostService),
	 * and abandoning or removing it publishes nothing.
	 *
	 * @param int    $media_id   WPMediaVerse media-index id.
	 * @param array  $file_data  Upload metadata (privacy, user_id, …).
	 * @param int    $user_id    Uploader user id.
	 * @param string $media_type Resolved type: photo|video|audio|document.
	 * @return void
	 */
	public function on_media_uploaded( $media_id, $file_data, $user_id, $media_type ): void {
		$media_id = (int) $media_id;
		$user_id  = (int) $user_id;
		if ( $media_id <= 0 || $user_id <= 0 ) {
			return;
		}

		// BuddyNext-owned surfaces own their own posting decision — never
		// auto-publish on their behalf.
		if ( self::$suppress_upload_activity || MediaClient::awaiting_approval( array( $media_id ) ) ) {
			return;
		}

		// Only public uploads belong in the public feed.
		$privacy = is_array( $file_data ) ? (string) ( $file_data['privacy'] ?? 'public' ) : 'public';
		if ( 'public' !== $privacy ) {
			return;
		}

		$args  = array( $media_id, $user_id, (string) $media_type );
		$hook  = 'buddynext_mvs_media_activity';
		$group = $this->photo_group_key( $media_id, (string) $media_type );
		if ( '' !== $group ) {
			// One job per gallery: the job reads every public sibling when it runs, so
			// a 30-photo upload is one post and not 30.
			$hook = 'buddynext_mvs_group_activity';
			$args = array( $group, $user_id );
		}

		if ( function_exists( 'as_schedule_single_action' ) ) {
			if ( false === \BuddyNext\Core\CronScheduler::next_run( $hook, $args ) ) {
				as_schedule_single_action( time() + 120, $hook, $args, 'buddynext' );
			}
			return;
		}

		// No Action Scheduler (rare): publish inline, accepting the small
		// composer-duplicate risk over losing the activity entirely.
		$this->publish_media_activity( $media_id, $user_id, (string) $media_type );
	}

	/**
	 * Announce an upload that waited for approval, as on_media_uploaded() does for one that did not.
	 *
	 * @since 1.3.6
	 *
	 * @param int $media_id Media id.
	 * @return void
	 */
	public function on_held_upload_published( $media_id ): void {
		$repo = MediaClient::repo();
		// A file a post carries, or one still private because its post was never written, is not announced on its own.
		if ( is_object( $repo ) && array() === $this->posts_carrying( (int) $media_id ) ) {
			$this->on_media_uploaded( $media_id, array( 'privacy' => (string) $repo->get( (int) $media_id, 'privacy' ) ), (int) $repo->get_author( (int) $media_id ), (string) $repo->get( (int) $media_id, 'media_type' ) );
		}
	}

	/**
	 * The posts waiting for this file's approval.
	 *
	 * @param int $media_id Media id.
	 * @return int[]
	 */
	private function posts_waiting_for( int $media_id ): array {
		$posts = buddynext_service( 'post_service' );
		$repo  = MediaClient::repo();

		return array_values(
			array_unique(
				array_merge(
					$posts->ids_with_media( $media_id, 'pending' ),
					is_object( $repo ) ? array_column( $posts->document_posts( (int) $repo->get_author( $media_id ), $media_id, 'pending' ), 'id' ) : array()
				)
			)
		);
	}

	/**
	 * Publish the posts that waited for a file, once every file in them is decided.
	 *
	 * A rejected file stays hidden from everybody else, so a post with words or another file goes live without it; a
	 * post with nothing else to show is rejected with it. A post the community's own approval rule holds still waits.
	 *
	 * @since 1.3.6
	 *
	 * @param int    $media_id   Media id.
	 * @param string $status     New moderation status.
	 * @param string $old_status Previous status.
	 * @return void
	 */
	public function settle_waiting_posts( $media_id, $status, $old_status = '' ): void {
		if ( 'pending' !== $old_status || ! in_array( $status, array( 'approved', 'rejected' ), true ) ) {
			return;
		}
		$posts = buddynext_service( 'post_service' );
		foreach ( $this->posts_waiting_for( (int) $media_id ) as $post_id ) {
			$post = (array) $posts->get( $post_id );
			if ( ! MediaClient::awaiting_approval( PostService::file_ids( $post ) ) && self::nothing_to_show( $post ) ) {
				$posts->reject_pending( $post_id );
			} else {
				self::publish_if_settled( $post_id );
			}
		}
	}

	/**
	 * Publish a waiting post once no file in it waits any more, if it has something to show and its author may post.
	 *
	 * @param int $post_id Held post.
	 * @return void
	 */
	private static function publish_if_settled( int $post_id ): void {
		$posts = buddynext_service( 'post_service' );
		$post  = (array) $posts->get( $post_id );
		if ( MediaClient::awaiting_approval( PostService::file_ids( $post ) ) || self::nothing_to_show( $post )
			|| ( new \BuddyNext\Moderation\PreModerationService() )->should_hold( (int) ( $post['user_id'] ?? 0 ), $post ) ) {
			return;
		}
		if ( \BuddyNext\Feed\ScheduledPostsPublisher::author_may_publish( (int) ( $post['user_id'] ?? 0 ), (int) ( $post['space_id'] ?? 0 ) ) ) {
			$posts->approve_pending( $post_id, false );
		} else {
			\BuddyNext\Feed\ScheduledPostsPublisher::return_to_draft( $post_id );
		}
	}

	/**
	 * Remember that a file about to be deleted was waiting for approval: its row is gone when sync_photo_posts() runs.
	 *
	 * @since 1.3.6
	 *
	 * @param int $media_id Media id.
	 * @return void
	 */
	public function note_waiting_file( $media_id ): void {
		$this->deleted_while_waiting = MediaClient::awaiting_approval( array( (int) $media_id ) ) ? (int) $media_id : 0;
	}

	/**
	 * Whether a post is left with no words and no approved file. A document post is its document.
	 *
	 * @param array<string,mixed> $post Post.
	 * @return bool
	 */
	private static function nothing_to_show( array $post ): bool {
		$repo = MediaClient::repo();

		return ( 'document' === ( $post['type'] ?? '' ) || '' === trim( (string) ( $post['content'] ?? '' ) ) )
			&& ! array_filter( PostService::file_ids( $post ), static fn( int $id ): bool => 'approved' === (string) $repo->get( $id, 'moderation_status' ) );
	}

	/**
	 * Drop MediaVerse's own notice for a file in a waiting post when the post's notice says it: the post is live, or it
	 * was rejected because this was all it had. A file rejected out of a post that still goes live keeps its notice.
	 *
	 * @since 1.3.6
	 *
	 * @param bool   $send     Whether to send.
	 * @param int    $user_id  Recipient.
	 * @param string $type     MediaVerse notification type.
	 * @param int    $actor_id Actor.
	 * @param int    $media_id Media id.
	 * @return bool
	 */
	public function post_notice_covers_upload( $send, $user_id, $type, $actor_id = 0, $media_id = 0 ): bool {
		if ( ! $send || ! in_array( $type, array( 'upload_approved', 'upload_rejected' ), true ) ) {
			return (bool) $send;
		}
		foreach ( $this->posts_waiting_for( (int) $media_id ) as $post_id ) {
			$post = (array) buddynext_service( 'post_service' )->get( $post_id );
			if ( 'upload_approved' === $type || ( ! MediaClient::awaiting_approval( PostService::file_ids( $post ) ) && self::nothing_to_show( $post ) ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * The gallery key of a photo upload, or '' when it is a single photo, a video or audio.
	 *
	 * @param int    $media_id   Media id.
	 * @param string $media_type Resolved media type.
	 * @return string
	 */
	private function photo_group_key( int $media_id, string $media_type ): string {
		$repo = MediaClient::repo();
		if ( ! in_array( $media_type, array( 'photo', 'image' ), true ) || ! is_object( $repo ) || ! method_exists( $repo, 'get' ) ) {
			return '';
		}
		return (string) $repo->get( $media_id, 'media_group' );
	}

	/**
	 * Publish one photo post for a gallery upload, or add a late file to the post it already has.
	 *
	 * Only public files by this member are included, in the gallery's own order.
	 * A file a sibling's post already carries is not added twice, so two jobs for
	 * the same gallery make one post. Past the per-post file cap the extra files stay in
	 * the member's library and no second post is made.
	 *
	 * @param string $group   MediaVerse gallery key.
	 * @param int    $user_id Uploader.
	 * @return void
	 */
	public function publish_group_activity( $group, $user_id ): void {
		$group   = (string) $group;
		$user_id = (int) $user_id;
		$repo    = MediaClient::repo();
		if ( '' === $group || $user_id <= 0 || ! buddynext_integration_enabled( 'media', 'feed' )
			|| ! is_object( $repo ) || ! method_exists( $repo, 'get_group_media_ids' ) ) {
			return;
		}

		// One run per gallery at a time: two jobs for the same gallery both read "no post yet"
		// and each made one. The second waits, then finds the first's post and joins it.
		global $wpdb;
		$lock = substr( 'bn_mvs_group_' . $wpdb->prefix . md5( $group ), 0, 64 );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$held = 1 === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 10)', $lock ) );
		try {
			$this->publish_group_locked( $repo, $group, $user_id );
		} finally {
			if ( $held ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
			}
		}
	}

	/**
	 * The read-then-create of publish_group_activity(), run under the gallery's lock.
	 *
	 * @param object $repo    MediaVerse media repository.
	 * @param string $group   Gallery key.
	 * @param int    $user_id Uploader.
	 * @return void
	 */
	private function publish_group_locked( $repo, string $group, int $user_id ): void {
		$posts   = new PostService();
		$public  = array();
		$post_id = 0;
		$carried = array();
		foreach ( array_map( 'intval', (array) $repo->get_group_media_ids( $group ) ) as $mid ) {
			if ( (int) $repo->get_author( $mid ) !== $user_id || '1' === (string) $repo->get( $mid, 'is_story' ) || MediaVerseAlbumCards::photo_belongs_to_public_album( $mid ) ) {
				continue;
			}
			$in_posts = $posts->ids_with_media( $mid, 'published', 'draft', 'pending', 'scheduled', 'under_review' );
			if ( array() !== $in_posts ) {
				$post_id = $post_id > 0 ? $post_id : (int) $in_posts[0];
				continue;
			}
			if ( 'public' === (string) $repo->get( $mid, 'privacy' ) ) {
				$public[] = $mid;
			}
		}
		if ( array() === $public ) {
			return;
		}

		$existing = $post_id > 0 ? $posts->get( $post_id ) : null;
		if ( is_array( $existing ) && (int) $existing['user_id'] === $user_id && 'photo' === (string) $existing['type'] ) {
			// A late upload joins the post the gallery already has. The edit window guards
			// the member's own edits; this is the system finishing their upload.
			$open = static fn() => 0;
			add_filter( 'pre_option_buddynext_post_edit_window', $open );
			$done = $posts->update( $post_id, $user_id, array( 'media_ids' => array_merge( (array) $existing['media_ids'], $public ) ) );
			remove_filter( 'pre_option_buddynext_post_edit_window', $open );
			$carried = true === $done ? $public : array();
		} elseif ( $post_id <= 0 ) {
			// A copy of an upload WPMediaVerse already recorded: flagged so reward
			// listeners do not pay the same upload twice (card 10343975769).
			$made    = IntegrationActivity::as_mirror(
				static fn() => ( new PostService() )->create(
					$user_id,
					array(
						'type'           => 'photo',
						'content'        => '',
						'media_ids'      => $public,
						'uncapped_media' => true,
					)
				)
			);
			$carried = ! is_wp_error( $made ) && (int) $made > 0 ? $public : array();
		}

		foreach ( $carried as $mid ) {
			$this->carry_comments_onto_card( $mid );
		}
	}

	/**
	 * The stories bar at the top of the home feed, above the composer.
	 *
	 * WPMediaVerse Pro's own `mvs/pro-stories` block (bar, viewer and "Your
	 * story" tile) in a BuddyNext card. Nothing at all - no wrapper, no gap, no
	 * assets - for a guest or while stories are unavailable.
	 *
	 * @return void
	 */
	public function render_stories_bar(): void {
		// Its script module is queued in the head by enqueue_stories_bar_module().
		if ( ! is_user_logged_in() || ! MediaClient::stories_available() ) {
			return;
		}
		$bar = render_block(
			array(
				'blockName'    => 'mvs/pro-stories',
				'attrs'        => array(),
				'innerBlocks'  => array(),
				'innerHTML'    => '',
				'innerContent' => array(),
			)
		);
		if ( '' === trim( $bar ) ) {
			return;
		}
		echo '<section class="bn-feed-stories" aria-label="' . esc_attr__( 'Stories', 'buddynext' ) . '">' . $bar . '</section>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the block's own render output.
	}

	/**
	 * Queue the stories block's script module in the head on the feed hub.
	 *
	 * The bar renders mid-page, so the block queued its module after the import
	 * map had printed in the head without the module's dependencies. The browser
	 * could not resolve @wpmediaverse/sync-events and the bar's script never ran:
	 * a blank "Add to your story" label and no way to add a story from the bar.
	 *
	 * @return void
	 */
	public function enqueue_stories_bar_module(): void {
		if ( 'feed' !== (string) get_query_var( 'bn_hub', '' ) || ! is_user_logged_in() || ! MediaClient::stories_available() ) {
			return;
		}
		$block = \WP_Block_Type_Registry::get_instance()->get_registered( 'mvs/pro-stories' );
		foreach ( (array) ( $block->view_script_module_ids ?? array() ) as $module_id ) {
			wp_enqueue_script_module( (string) $module_id );
		}
	}

	/**
	 * Give a BuddyNext community moderator MediaVerse's moderator capability.
	 *
	 * Only answers when moderate_mvs_media is asked and the role does not
	 * already hold it, so every other capability check passes straight through
	 * (and the manage_options check inside can_moderate_site cannot loop back).
	 *
	 * MediaVerse sends the item id when it asks whether the moderator may see what
	 * a member kept private (0 for every item): only an item that needs a
	 * moderator, never all of them.
	 *
	 * @param array<string, bool> $allcaps Capabilities the user holds.
	 * @param string[]            $caps    Primitive capabilities being checked.
	 * @param array<int, mixed>   $args    Original has_cap() arguments.
	 * @param \WP_User|null       $user    The user.
	 * @return array<string, bool>
	 */
	public function grant_media_moderation( $allcaps, $caps, $args, $user = null ): array {
		$allcaps = (array) $allcaps;
		if ( ! empty( $allcaps['moderate_mvs_media'] ) || ! in_array( 'moderate_mvs_media', (array) $caps, true ) || ! $user instanceof \WP_User || $user->ID <= 0 ) {
			return $allcaps;
		}

		// MediaVerse asks this inside list loops; answer once per member per request.
		$uid = (int) $user->ID;
		if ( ! isset( self::$moderation_answers[ $uid ] ) ) {
			self::$moderation_answers[ $uid ] = buddynext_service( 'roles' )->can_moderate_site( $uid );
		}
		$allcaps['moderate_mvs_media'] = self::$moderation_answers[ $uid ]
			&& ( ! isset( $args[2] ) || $this->media_needs_moderator( (int) $args[2], $uid ) );

		return $allcaps;
	}

	/**
	 * Whether a site moderator may open this item whatever its audience.
	 *
	 * Yes for media open to every member anyway, and for media that is held,
	 * flagged or rejected, or that has an open report on it, or on a post or
	 * message that carries it. Everything else a member kept narrower stays closed. The
	 * moderator's own report does not count: it would open whatever they report.
	 *
	 * @since 1.3.6
	 *
	 * @param int $media_id  Media ID, 0 for every item.
	 * @param int $moderator Moderator asking.
	 * @return bool
	 */
	private function media_needs_moderator( int $media_id, int $moderator ): bool {
		$repo = $media_id > 0 ? MediaClient::repo() : null;
		if ( ! is_object( $repo ) ) {
			return false;
		}
		if ( in_array( (string) $repo->get( $media_id, 'privacy' ), array( 'public', 'members', 'loggedin' ), true )
			|| in_array( (string) $repo->get( $media_id, 'moderation_status' ), array( 'pending', 'flagged', 'rejected' ), true ) ) {
			return true;
		}

		$moderation = buddynext_service( 'moderation' );
		if ( in_array( $media_id, $moderation->open_for_review( 'media', $moderator ), true ) ) {
			return true;
		}
		$posts = $moderation->open_for_review( 'post', $moderator );
		if ( $posts && array_intersect( $posts, $this->posts_carrying( $media_id ) ) ) {
			return true;
		}
		$messages  = $moderation->open_for_review( 'message', $moderator );
		$messaging = $messages ? MediaClient::messaging() : null;
		// Added in MediaVerse 2.8.3; an older one opens the photo only when the photo itself is reported.
		return is_object( $messaging ) && method_exists( $messaging, 'messages_carry_media' )
			&& $messaging->messages_carry_media( $messages, $media_id );
	}

	/**
	 * Take down a reported media item: move it to the MediaVerse trash.
	 *
	 * Trash, not delete, so a moderator's mistake can be restored, the same as
	 * a member's own delete. The feed card is withdrawn by on_media_trashed.
	 *
	 * @param bool   $handled     Whether another handler already removed it.
	 * @param string $object_type Reported object type.
	 * @param int    $object_id   Reported object id.
	 * @return bool
	 */
	public function remove_reported_media( $handled, $object_type, $object_id ): bool {
		if ( $handled || 'media' !== $object_type || ! MediaClient::available() ) {
			return (bool) $handled;
		}

		$repo = MediaClient::repo();

		return is_object( $repo ) && (bool) $repo->trash( (int) $object_id );
	}

	/**
	 * Offer "Remove content" on media reports, which remove_reported_media() handles.
	 *
	 * @param string[] $types Removable object types.
	 * @return string[]
	 */
	public function removable_media( $types ): array {
		$types = (array) $types;
		if ( MediaClient::available() ) {
			$types[] = 'media';
		}

		return $types;
	}

	/**
	 * A photo or file shown in one space and nowhere else is that space's to moderate.
	 *
	 * @since 1.3.6
	 *
	 * @param int    $space_id    Space resolved so far.
	 * @param string $object_type Reported object type.
	 * @param int    $object_id   Reported object id.
	 * @return int
	 */
	public function reported_media_space( $space_id, $object_type, $object_id ): int {
		if ( (int) $space_id > 0 || 'media' !== $object_type || ! MediaClient::available() ) {
			return (int) $space_id;
		}
		$spaces = $this->spaces_showing( (int) $object_id );

		return 1 === count( $spaces ) ? (int) reset( $spaces ) : 0;
	}

	/**
	 * Whether this member moderates the one space that shows a file.
	 *
	 * @param int $media_id File.
	 * @param int $user_id  Member.
	 * @return bool
	 */
	private function moderates_media_space( int $media_id, int $user_id ): bool {
		$space_id = $user_id > 0 ? $this->reported_media_space( 0, 'media', $media_id ) : 0;

		return $space_id > 0 && buddynext_service( 'permissions' )->can( $user_id, 'buddynext-moderate-space', array( 'space_id' => $space_id ) );
	}

	/**
	 * Name the author of a removed media item, so the takedown notice reaches them.
	 *
	 * @param int    $author_id   Author resolved so far.
	 * @param string $object_type Removed object type.
	 * @param int    $object_id   Removed object id.
	 * @return int
	 */
	public function reported_media_author( $author_id, $object_type, $object_id ): int {
		if ( (int) $author_id > 0 || 'media' !== $object_type || ! MediaClient::available() ) {
			return (int) $author_id;
		}

		$repo = MediaClient::repo();

		return is_object( $repo ) ? (int) $repo->get_author( (int) $object_id ) : 0;
	}

	/**
	 * Keep a story-only upload that a post also holds, so ending the story never
	 * leaves that post without its media.
	 *
	 * @param bool $keep     Whether MediaVerse already keeps the item.
	 * @param int  $media_id Media id.
	 * @return bool
	 */
	public function keep_story_item_in_post( $keep, $media_id ): bool {
		if ( $keep ) {
			return true;
		}
		return array() !== ( new PostService() )->ids_with_media( (int) $media_id, 'published', 'draft', 'pending', 'scheduled', 'under_review' );
	}

	/**
	 * Publish the deferred feed entry for an upload, unless it was already
	 * surfaced by a BuddyNext post (composer photo/media post or a prior run).
	 *
	 * Photos become a native inline photo post; other media types become a
	 * media card linking to the WPMediaVerse media page.
	 *
	 * @param int    $media_id   WPMediaVerse media-index id.
	 * @param int    $user_id    Uploader user id.
	 * @param string $media_type Resolved media type.
	 * @return void
	 */
	public function publish_media_activity( $media_id, $user_id, $media_type ): void {
		$media_id = (int) $media_id;
		$user_id  = (int) $user_id;
		if ( $media_id <= 0 || $user_id <= 0 || ! buddynext_integration_enabled( 'media', 'feed' ) ) {
			return;
		}

		// A story is a 24-hour post of its own, not a feed post: the stories bar's
		// "Your story" upload goes through mvs/v1/media like any upload, and is
		// marked a story right after.
		$repo = MediaClient::repo();
		if ( is_object( $repo ) && method_exists( $repo, 'get' ) && '1' === (string) $repo->get( $media_id, 'is_story' ) ) {
			return;
		}

		// Gone before this delayed job ran: a story-only upload whose story was
		// ended in the first two minutes, or any upload deleted that fast.
		if ( is_object( $repo ) && method_exists( $repo, 'exists' ) && ! $repo->exists( $media_id ) ) {
			return;
		}

		// The member may have narrowed the file in the two minutes since upload. A
		// public post would widen it again (on_post_privacy_changed), so only a file
		// that is still public right now gets a card.
		if ( is_object( $repo ) && method_exists( $repo, 'get' ) && 'public' !== (string) $repo->get( $media_id, 'privacy' ) ) {
			return;
		}

		// A photo added through a public album is the album's card, not a post of its own.
		if ( in_array( (string) $media_type, array( 'photo', 'image' ), true ) && MediaVerseAlbumCards::photo_belongs_to_public_album( $media_id ) ) {
			return;
		}

		// A gallery upload is one post, however many files it has.
		$group = $this->photo_group_key( $media_id, (string) $media_type );
		if ( '' !== $group ) {
			$this->publish_group_activity( $group, $user_id );
			return;
		}

		// Already surfaced by a post (the composer, or an earlier run of this job).
		if ( array() !== ( new PostService() )->ids_with_media( $media_id, 'published', 'draft', 'pending', 'scheduled', 'under_review' ) ) {
			return;
		}

		if ( in_array( (string) $media_type, array( 'photo', 'image' ), true ) ) {
			// A copy of an upload WPMediaVerse already recorded: flagged so reward
			// listeners do not pay the same upload twice (card 10343975769).
			IntegrationActivity::as_mirror(
				static fn() => ( new PostService() )->create(
					$user_id,
					array(
						'type'      => 'photo',
						'content'   => '',
						'media_ids' => array( $media_id ),
					)
				)
			);
			// Comments made before the card existed (this job runs two minutes after
			// the upload) are carried onto it, with their own times.
			$this->carry_comments_onto_card( $media_id );
			return;
		}

		// A document upload is not feed material. The feed announces MEDIA —
		// images, video, audio — because that is content people share. Filing a
		// PDF in your drive is housekeeping, and announcing it to the community
		// is something the member never asked for: it surfaces that a file
		// exists, and often its name, to everyone who follows them. Owner
		// directive 2026-08-27.
		//
		// This does not touch the composer's document card. That one is a member
		// deliberately posting a document, the same way they post a photo, and it
		// stays (PostController's document_id -> type='document', rendered
		// per-viewer by render_document_card()).
		if ( 'document' === (string) $media_type ) {
			return;
		}

		$url  = '';
		$repo = MediaClient::repo();
		if ( is_object( $repo ) && method_exists( $repo, 'get_permalink' ) ) {
			$url = (string) $repo->get_permalink( $media_id );
		}
		if ( '' === $url ) {
			return;
		}

		// STORE A REFERENCE, NOT A SNAPSHOT.
		//
		// The first version of this fix wrote the upload's title and poster into
		// link_meta at publish time, which fixed the visible symptom and created
		// two new problems (QA bounce on 10242691205):
		//
		// The poster is a SIGNED url with a one-hour TTL, so every cover 404'd an
		// hour after upload. Note for anyone reading MediaVerse's docblocks:
		// get_broadcast_thumbnail_url() is not the escape hatch it used to be - its
		// TTL was reduced from a year to an hour on purpose, so snapshotting THAT
		// expires too. No signed URL is safe to freeze.
		//
		// And a frozen title outlives the privacy of the thing it describes: rename
		// or lock a file and the feed keeps printing what it used to be called, to
		// everyone.
		//
		// So the card stores the media id and nothing else derived from it. Title
		// and cover are resolved at render, for the viewer doing the reading -
		// see render_feed_card().
		IntegrationActivity::publish(
			$user_id,
			self::media_activity_verb( (string) $media_type ),
			$url,
			'',
			'media',
			'',
			0,
			// An upload (possibly a bulk one) does not notify every member of a Space.
			array(
				'media_id'     => $media_id,
				'notify_space' => false,
			)
		);
		// Same as a photo card: comments made before the card existed are carried
		// onto it, so a video or audio post shows the conversation it links to.
		$this->carry_comments_onto_card( $media_id );
	}

	/**
	 * Render the feed card for a bridge-published media upload.
	 *
	 * Hooked on: buddynext_render_post_body_media( string $html, array $args ).
	 *
	 * Delegates to the shared bridge-card renderer every other integration uses,
	 * so a shared video looks like a shared course or a shared listing rather
	 * than like a fourth thing. The helper already handles the two states this
	 * card actually has: a title from link_meta when the upload had one, and a
	 * cover when the engine produced a thumbnail — falling back to the trimmed
	 * verb and a coverless compact card when it did not, which is the common
	 * case for a bridge upload.
	 *
	 * Returning '' when there is no link lets post-body.php fall through to the
	 * plain-text body, so a malformed card degrades instead of disappearing.
	 *
	 * @since 1.1.6
	 *
	 * @param string               $html Incoming HTML (unused; this is the first renderer).
	 * @param array<string, mixed> $args Post-body args.
	 * @return string
	 */
	public function render_feed_card( $html, $args ): string { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter
		unset( $html );

		$args = is_array( $args ) ? $args : array();

		// A video or audio clip the viewer may open plays right in the card.
		$player = $this->player_card( $args );
		if ( '' !== $player ) {
			return $player;
		}

		$args = $this->hydrate_media_preview( $args );

		// "Video", "Audio" or "Photo" with its own icon, rather than a bare "Media", read for this
		// card's own item (the repository field is media_type).
		$label = '';
		$icon  = '';
		$kind  = $this->media_kind( (int) ( $args['link_preview']['media_id'] ?? 0 ) );
		if ( null !== $kind ) {
			list( $label, $icon ) = $kind;
		}

		return IntegrationActivity::render_bridge_card( $args, $icon, $label );
	}

	/**
	 * Give a chat video the poster the browser captured.
	 *
	 * MediaVerse's chat upload route has no poster field, so a video attached in a message had only the stand-in
	 * poster. The composer posts the captured frame as `thumbnail`; once MediaVerse has stored the file, it goes
	 * through the same MediaClient::apply_client_poster() the media route uses. Best-effort: a missing frame, a
	 * failed upload or a poster the engine made itself changes nothing.
	 *
	 * MediaVerse 2.8.0 applies the poster in its own upload route, so this is only for 2.6.2 - 2.7.x:
	 * delete the method and its filter when the bridge's min_version reaches 2.8.0.
	 *
	 * @since 1.3.1
	 *
	 * @param mixed            $response Route response.
	 * @param array            $handler  Matched handler (unused).
	 * @param \WP_REST_Request $request  Request.
	 * @return mixed The response, unchanged.
	 */
	public function stage_chat_poster( $response, $handler, $request ) {
		unset( $handler );
		if ( ! $request instanceof \WP_REST_Request || 'POST' !== $request->get_method() || '/mvs/v1/messages/upload' !== $request->get_route() ) {
			return $response;
		}
		$data     = $response instanceof \WP_REST_Response ? $response->get_data() : null;
		$media_id = is_array( $data ) ? (int) ( $data['media_id'] ?? 0 ) : 0;
		$thumb    = $request->get_file_params()['thumbnail'] ?? null;
		if ( $media_id > 0 && is_array( $thumb ) && ! empty( $thumb['tmp_name'] ) && empty( $thumb['error'] ) ) {
			MediaClient::apply_client_poster( $media_id, (string) $thumb['tmp_name'] );
		}
		return $response;
	}

	/**
	 * Descriptors of the playable (video, audio) media cards on a page, for one viewer, in one prime.
	 *
	 * Answers `buddynext_card_live` for the `media` type. The engine's rows and meta are loaded for the
	 * whole page in two queries (prefetch), then each card's descriptor reads from that cache, so a page
	 * of fifty clips costs what a page of two does. A clip the viewer may not open gets no answer here,
	 * and render_feed_card() gives it the compact, titleless card, so no file address is ever printed
	 * for it. The answer also names the title, page and poster for the app and Explore.
	 *
	 * @since 1.3.1
	 *
	 * @param array<int,array> $answers Earlier answers.
	 * @param string           $type    Card type.
	 * @param array<int,array> $cards   Post id => stored link meta.
	 * @param int              $viewer  Viewer (0 = guest).
	 * @return array<int,array>
	 */
	public function live_media_cards( $answers, $type = '', $cards = array(), $viewer = 0 ): array {
		$answers = is_array( $answers ) ? $answers : array();
		$repo    = MediaClient::repo();
		if ( 'media' !== $type || ! is_array( $cards ) || ! is_object( $repo ) ) {
			return $answers;
		}

		$ids = array();
		foreach ( $cards as $post_id => $meta ) {
			$media_id = (int) ( $meta['media_id'] ?? 0 );
			if ( $media_id > 0 ) {
				$ids[ (int) $post_id ] = $media_id;
			}
		}
		if ( array() === $ids ) {
			return $answers;
		}
		if ( method_exists( $repo, 'prefetch' ) ) {
			$repo->prefetch( array_values( $ids ) );
		}

		foreach ( $ids as $post_id => $media_id ) {
			$d = $this->playable_descriptor( $media_id, (int) $viewer );
			if ( null === $d ) {
				continue;
			}
			self::$players[ $post_id ] = $d;
			$answer                    = array(
				'title'       => (string) $d['title'],
				'url'         => (string) $d['permalink'],
				'object_type' => 'media',
				'object_id'   => $media_id,
			);
			$poster                    = '' !== (string) $d['thumb'] && MediaClient::default_video_poster() !== (string) $d['thumb'] ? (string) $d['thumb'] : '';
			if ( '' !== $poster ) {
				$answer['image'] = $poster;
			}
			// What the web player card plays, for a client to play in place: the same signed
			// address, given only to a viewer playable_descriptor() let through.
			$answer['media'] = array(
				'kind'     => (string) $d['type'],
				'src'      => (string) $d['url'],
				'poster'   => $poster,
				'duration' => (int) $d['duration'],
			);
			$length          = \BuddyNext\Media\MediaRenderer::duration_label( (int) $d['duration'] );
			if ( '' !== $length ) {
				$answer['facts'] = array(
					array(
						'icon' => 'clock',
						'text' => $length,
					),
				);
			}
			$answers[ $post_id ] = $answer;
		}

		return $answers;
	}

	/**
	 * Descriptors by feed post id, filled by live_media_cards() for the page being rendered.
	 *
	 * @var array<int,array<string,mixed>>
	 */
	private static array $players = array();

	/**
	 * The descriptor of a video or audio clip this viewer may open, else null.
	 *
	 * @param int $media_id Media id.
	 * @param int $viewer   Viewer (0 = guest).
	 * @return array<string,mixed>|null
	 */
	private function playable_descriptor( int $media_id, int $viewer ): ?array {
		$privacy = MediaClient::privacy();
		if ( is_object( $privacy ) && method_exists( $privacy, 'can_view' ) && ! $privacy->can_view( $media_id, $viewer ) ) {
			return null;
		}
		$d = \BuddyNext\Media\MediaUrlResolver::descriptor( $media_id );
		return null !== $d && in_array( (string) $d['type'], array( 'video', 'audio' ), true ) && '' !== (string) $d['url'] ? $d : null;
	}

	/**
	 * The playable card of a media post, or '' when it is not one for this viewer.
	 *
	 * Reads the page's prime; a card rendered alone (a single post, an embed) primes just itself.
	 *
	 * @param array<string,mixed> $args Post-body args.
	 * @return string
	 */
	private function player_card( array $args ): string {
		$post_id  = (int) ( $args['bn_post_id'] ?? 0 );
		$media_id = (int) ( $args['link_preview']['media_id'] ?? 0 );
		if ( $post_id <= 0 || $media_id <= 0 ) {
			return '';
		}
		if ( ! isset( self::$players[ $post_id ] ) ) {
			$this->live_media_cards( array(), 'media', array( $post_id => array( 'media_id' => $media_id ) ), get_current_user_id() );
		}
		$d = self::$players[ $post_id ] ?? null;
		if ( null === $d || (int) $d['id'] !== $media_id ) {
			return '';
		}
		return \BuddyNext\Media\MediaRenderer::feed_card( $d );
	}

	/**
	 * Explore's media card: the same per-viewer title and cover as the feed card.
	 *
	 * @param array<string,mixed> $meta Stored link_meta.
	 * @param string              $type Post type.
	 * @return array<string,mixed>
	 */
	public function explore_card_preview( $meta, $type ): array {
		$meta = is_array( $meta ) ? $meta : array();
		if ( 'media' !== $type ) {
			return $meta;
		}

		$meta = (array) ( $this->hydrate_media_preview( array( 'link_preview' => $meta ) )['link_preview'] ?? $meta );
		$kind = $this->media_kind( (int) ( $meta['media_id'] ?? 0 ) );
		if ( null !== $kind ) {
			list( $meta['label'], $meta['icon'] ) = $kind;
		}

		return $meta;
	}

	/**
	 * "Video", "Audio" or "Photo" with its own icon for a MediaVerse item, so a card never reads a bare "Media".
	 *
	 * @param int $media_id MediaVerse item id.
	 * @return array{0:string,1:string}|null Label and icon, or null when the item is unknown.
	 */
	private function media_kind( int $media_id ): ?array {
		$repo = MediaClient::repo();
		if ( $media_id <= 0 || ! is_object( $repo ) || ! method_exists( $repo, 'get' ) ) {
			return null;
		}
		$kinds = array(
			'video' => array( __( 'Video', 'buddynext' ), 'play' ),
			'audio' => array( __( 'Audio', 'buddynext' ), 'music' ),
			'image' => array( __( 'Photo', 'buddynext' ), 'image' ),
			'photo' => array( __( 'Photo', 'buddynext' ), 'image' ),
		);
		return $kinds[ strtolower( (string) $repo->get( $media_id, 'media_type' ) ) ] ?? null;
	}

	/**
	 * Fill a media card's link preview from the MediaVerse item it points at.
	 *
	 * @param array $args Post args carrying `link_preview` with a `media_id`.
	 * @return array The args, with the preview hydrated when the item resolves.
	 */
	private function hydrate_media_preview( array $args ): array {
		$link     = isset( $args['link_preview'] ) && is_array( $args['link_preview'] ) ? $args['link_preview'] : array();
		$media_id = (int) ( $link['media_id'] ?? 0 );

		if ( $media_id <= 0 ) {
			return $args;
		}

		$repo = MediaClient::repo();
		if ( ! is_object( $repo ) ) {
			return $args;
		}

		// PRIVACY IS RESOLVED HERE, PER VIEWER. If the media's privacy was tightened
		// after posting (public -> members / private / space), the person reading
		// the feed may no longer be allowed to see it. The cover is already gated by
		// get_thumbnail_url_for_viewer() below, but the TITLE was not - so a file
		// renamed-then-locked still printed its current name to everyone. Gate both
		// on can_view(): a viewer who may not see the media gets the coverless,
		// titleless compact card (the generic verb plus the link), never its
		// contents. Degrades open only when the privacy service is absent.
		$privacy = MediaClient::privacy();
		if ( is_object( $privacy ) && method_exists( $privacy, 'can_view' )
			&& ! $privacy->can_view( $media_id, get_current_user_id() ) ) {
			return $args;
		}

		if ( method_exists( $repo, 'get' ) ) {
			$title = (string) $repo->get( $media_id, 'title' );
			if ( '' !== $title ) {
				$link['title'] = $title;
			}
		}

		if ( method_exists( $repo, 'get_thumbnail_url_for_viewer' ) ) {
			$thumb = (string) $repo->get_thumbnail_url_for_viewer( $media_id, \BuddyNext\Media\MediaUrlResolver::image_variant(), get_current_user_id() );
			if ( '' !== $thumb ) {
				$link['thumb'] = $thumb;
				$link['image'] = $thumb;
			}
		}

		// A video or audio clip says how long it is. Read here, for this viewer, like the title and
		// cover: the card stores a reference, not a snapshot.
		if ( method_exists( $repo, 'get' ) ) {
			$seconds = (int) $repo->get( $media_id, 'duration' );
			if ( $seconds > 0 ) {
				$link['facts'] = array(
					array(
						'icon' => 'clock',
						'text' => \BuddyNext\Media\MediaRenderer::duration_label( $seconds ),
					),
				);
			}
		}

		$args['link_preview'] = $link;

		return $args;
	}

	/**
	 * Whether a message or media item exists in WPMediaVerse.
	 *
	 * @param bool|null $exists      Earlier answer, or null.
	 * @param string    $object_type Object type slug.
	 * @param int       $object_id   Object id.
	 * @return bool|null Null for any other type, or when WPMediaVerse is not active.
	 */
	public function object_exists( $exists, string $object_type, int $object_id ) {
		if ( ! in_array( $object_type, array( 'message', 'media' ), true ) || ! MediaClient::available() ) {
			return $exists;
		}

		if ( 'message' === $object_type ) {
			$messaging = MediaClient::messaging();
			if ( ! is_object( $messaging ) || ! method_exists( $messaging, 'get_message_senders' ) ) {
				return $exists; // This MediaVerse cannot say; "cannot tell" is not "gone".
			}

			global $wpdb;
			$found = array() !== ( new \BuddyNext\Moderation\ModerationService() )->get_message_sender_ids( array( $object_id ) );

			// A lookup that failed has not shown the message is gone.
			return ( $found || '' === (string) $wpdb->last_error ) ? $found : $exists;
		}

		// A media id is a row in the media index, not a post; an id with no owner is no media.
		$repo = MediaClient::repo();

		return is_object( $repo ) ? (int) $repo->get( $object_id, 'post_author' ) > 0 : $exists;
	}

	/**
	 * A member reports a photo they can open, or a message in a conversation they are in.
	 *
	 * @since 1.3.6
	 *
	 * @param bool   $hidden      Earlier answer (true for a message or media).
	 * @param string $object_type Object type slug.
	 * @param int    $object_id   Object id.
	 * @param int    $reporter_id Reporting member.
	 * @return bool
	 */
	public function report_target_hidden( $hidden, string $object_type, int $object_id, int $reporter_id ): bool {
		if ( 'media' === $object_type ) {
			$privacy = MediaClient::privacy();
			return ! is_object( $privacy ) || ! $privacy->can_view( $object_id, $reporter_id, 'media' );
		}
		if ( 'message' === $object_type ) {
			$messaging = MediaClient::messaging();
			$chat      = is_object( $messaging ) ? (int) $messaging->get_message_conversation_id( $object_id ) : 0;
			return $chat <= 0 || ! ( method_exists( $messaging, 'can_read_conversation' ) // Added in MediaVerse 2.8.3: a message request can be reported too.
				? $messaging->can_read_conversation( $chat, $reporter_id )
				: '' !== $messaging->get_participant_role( $chat, $reporter_id ) );
		}

		return (bool) $hidden;
	}

	/**
	 * Withdraw the media feed card when the source media is deleted.
	 *
	 * The 'media' card published on upload is keyed on the media permalink
	 * (`IntegrationActivity` dedups + removes by link_url + type). WPMediaVerse's
	 * `mvs_media_deleted` fires after the slug row is gone, so it passes the
	 * pre-delete permalink — the exact URL the card was stored under. Photo-type
	 * uploads become native `photo` posts (not 'media' cards), so nothing matches
	 * for them here and the call is a no-op; those are the member's own posts.
	 *
	 * @param int    $media_id  Deleted media ID (unused; the URL is the key).
	 * @param int    $author_id Author (unused).
	 * @param string $permalink The media's pre-delete public permalink.
	 * @return void
	 */
	public function on_media_deleted( $media_id, $author_id = 0, $permalink = '' ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter
		// A permanently deleted document is a media row too, so this same hook
		// carries its id. Remove any composer document card keyed on it — by id,
		// not URL, because the card stores only the id (privacy) and the source
		// row is already gone. Trash withdraws it instead (on_media_trashed()).
		$media_id = (int) $media_id;
		if ( $media_id > 0 ) {
			IntegrationActivity::remove_by_meta( 'document', 'doc_id', $media_id );
			// The media's reactions, favorites and mentions leave the bell with it.
			if ( function_exists( 'buddynext_service' ) ) {
				buddynext_service( 'notifications' )->delete_for_object( self::BELL_MEDIA_TYPE, $media_id );
			}
		}

		$this->sync_photo_posts( $media_id, 'deleted' );

		$permalink = (string) $permalink;
		if ( '' === $permalink ) {
			return;
		}
		IntegrationActivity::remove( $permalink, 'media' );
	}

	/**
	 * Keep the feed posts that show a media file in step with it.
	 *
	 * Photos are native posts holding media ids, not bridge cards, so the
	 * permalink-keyed card handlers never reach them (card 10344032853):
	 * - trashed:  a post with no photo left to show is withdrawn (reversible);
	 *             one that still shows other photos stays, the renderer skips
	 *             the trashed one.
	 * - restored: posts withdrawn that way come back in place.
	 * - deleted:  the id is dropped; a post left with no media is deleted.
	 * A post that waited for the file's approval goes live without it, unless
	 * nothing is left to show: then it waits for a restore or the final delete.
	 *
	 * @param int    $media_id Media id.
	 * @param string $event    'trashed', 'restored' or 'deleted'.
	 * @return void
	 */
	private function sync_photo_posts( int $media_id, string $event ): void {
		if ( $media_id <= 0 ) {
			return;
		}
		$posts = new PostService();

		if ( 'restored' === $event ) {
			foreach ( $posts->ids_with_media( $media_id, 'draft' ) as $post_id ) {
				$posts->set_media_withdrawn( $post_id, false );
			}
			return;
		}

		if ( 'trashed' === $event ) {
			foreach ( $posts->ids_with_media( $media_id, 'published' ) as $post_id ) {
				$post   = $posts->get( $post_id );
				$others = array_values( array_diff( array_map( 'intval', (array) ( $post['media_ids'] ?? array() ) ), array( $media_id ) ) );
				if ( empty( $others ) || empty( \BuddyNext\Media\MediaUrlResolver::descriptors( $others ) ) ) {
					$posts->set_media_withdrawn( $post_id, true );
				}
			}
			$repo = MediaClient::repo();
			if ( is_object( $repo ) && 'pending' === (string) $repo->get( $media_id, 'moderation_status' ) ) {
				array_map( array( self::class, 'publish_if_settled' ), $posts->ids_with_media( $media_id, 'pending' ) );
			}
			return;
		}

		foreach ( $posts->ids_with_media( $media_id, 'published', 'draft', 'pending', 'scheduled', 'under_review' ) as $post_id ) {
			if ( empty( $posts->remove_media_id( $post_id, $media_id ) ) ) {
				$posts->delete( $post_id, $posts->get_author_id( $post_id ) );
			} elseif ( $media_id === $this->deleted_while_waiting && 'pending' === (string) ( $posts->get( $post_id )['status'] ?? '' ) ) {
				self::publish_if_settled( $post_id );
			}
		}
	}

	/**
	 * Withdraw the media feed card when its source is TRASHED (soft delete).
	 *
	 * Same withdrawal as on_media_deleted's URL path, but reversible: the card
	 * comes back through on_media_restored(). The 'media' card (video / audio)
	 * is keyed on the permalink; photos are native posts keyed on media id and go
	 * through sync_photo_posts(); a composer document card is keyed on its doc_id.
	 * Every trash, member or admin, goes through the repository's trash(), which
	 * fires this hook.
	 * The permalink is carried on the hook because the row is already trashed by
	 * the time it fires.
	 *
	 * @param int    $media_id  Trashed media id.
	 * @param int    $author_id Author (unused here).
	 * @param string $permalink The media's public permalink, as posted.
	 * @return void
	 */
	public function on_media_trashed( $media_id, $author_id = 0, $permalink = '' ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter
		$this->sync_photo_posts( (int) $media_id, 'trashed' );
		IntegrationActivity::withdraw_by_meta( 'document', 'doc_id', (int) $media_id );

		$permalink = (string) $permalink;
		if ( '' !== $permalink ) {
			// Withdraw, not delete: trash is reversible (on_media_restored), so the
			// card goes to 'draft' — hidden from feeds but its id, date, reactions and
			// comments preserved — and restore brings back the exact same card rather
			// than orphaning its comments and resurfacing it as new (card 10320560928).
			IntegrationActivity::withdraw( $permalink, 'media' );
		}
	}

	/**
	 * Re-add the media feed card when its source is RESTORED from the trash.
	 *
	 * Undoes on_media_trashed(). publish_media_activity() stores only a reference
	 * to the media (id + permalink), so re-running it rebuilds the card exactly as
	 * it was, and it is idempotent by URL (a double restore is a no-op). It also
	 * re-applies every gate the original publish had - the media/feed toggle, the
	 * "photos become native posts / documents are not feed material / already
	 * attached" skips - so nothing is announced now that would not have been then.
	 *
	 * @param int    $media_id  Restored media id.
	 * @param int    $author_id Author user id.
	 * @param string $permalink The media's permalink (unused; resolved in publish).
	 * @return void
	 */
	public function on_media_restored( $media_id, $author_id = 0, $permalink = '' ): void {
		$media_id  = (int) $media_id;
		$author_id = (int) $author_id;
		if ( $media_id <= 0 ) {
			return;
		}

		// A composer document card withdrawn on trash comes back in place.
		IntegrationActivity::restore_by_meta( 'document', 'doc_id', $media_id );

		if ( $author_id <= 0 ) {
			return;
		}

		// Bring back the exact card on_media_trashed withdrew — same id, date and
		// comments. Only fall through to a fresh publish when there was no withdrawn
		// card to restore (e.g. the media/feed toggle was off when it was trashed, so
		// a card was never created), where publish_media_activity re-applies every
		// gate the original publish had.
		// Photo posts withdrawn on trash come back in place, with their comments.
		$this->sync_photo_posts( $media_id, 'restored' );

		$permalink = (string) $permalink;
		if ( '' !== $permalink && IntegrationActivity::restore( $permalink, 'media' ) ) {
			return;
		}

		$repo = MediaClient::repo();
		$type = ( is_object( $repo ) && method_exists( $repo, 'get' ) )
			? (string) $repo->get( $media_id, 'media_type' )
			: '';

		$this->publish_media_activity( $media_id, $author_id, $type );
	}

	/**
	 * Rebuild the cached feeds that show a file whose privacy just changed.
	 *
	 * The read gates decide per viewer whether a photo post still has a file to show
	 * (PostService::media_withdrawn_from()), so narrowing a file to Only me withdraws
	 * its card and widening it again brings the card back. Only the caches can lag: the
	 * author's feeds and profile, the Space feed and the Explore decks are rebuilt now,
	 * the same as for a post edit; another member's cached home page follows within its
	 * 30-second lifetime.
	 *
	 * @since 1.3.3
	 *
	 * @param int $media_id Media id whose privacy changed.
	 * @return void
	 */
	public function on_media_privacy_changed( $media_id ): void {
		$posts = new PostService();
		$ids   = $posts->ids_with_media( (int) $media_id, 'published' );
		if ( array() === $ids ) {
			return;
		}
		$cache = buddynext_service( 'feed_cache' );
		foreach ( $ids as $post_id ) {
			$post = $posts->get( $post_id );
			if ( null === $post ) {
				continue;
			}
			$cache->invalidate_writer( (int) $post['user_id'] );
			$cache->invalidate_space( (int) ( $post['space_id'] ?? 0 ) );
		}
		\BuddyNext\Feed\ExploreService::flush_decks();
	}

	/**
	 * Derive each attached media file's privacy from the post it now belongs to.
	 *
	 * The composer's post-privacy word becomes the engine's file privacy through
	 * media_privacy_for_post() and `/me/media` accepts a `privacy` param.
	 * Nothing ever sent it. The upload therefore fell to the default, `public`,
	 * and a member who attached a photo and set the post to "Only me" got a
	 * private post whose photo was public: listed on Explore Media and served to
	 * anonymous visitors. Verified before this fix — post privacy `private`, media
	 * privacy `public`, and an anonymous GET of the media returned 200.
	 *
	 * Doing it at POST time rather than only at upload time is the point. The
	 * member uploads first and chooses the audience afterwards, and can change it
	 * again on edit; privacy set at upload is a guess about a decision that has
	 * not been made yet. The post is the moment the audience is actually known,
	 * and running server-side means the web composer, the mobile app and any
	 * integration all get it — none of them can forget to send a parameter.
	 *
	 * Derivation, not a one-way tightening: a public post must be able to render
	 * its own photo, so the media follows the post in both directions. That is
	 * what the member chose, and it is the mapping the engine already documents.
	 *
	 * @param int $post_id Post that was created or updated.
	 * @return void
	 */
	public function on_post_privacy_changed( int $post_id ): void {
		$this->sync_post_files( $post_id );
	}

	/**
	 * Bring one post's files to the level the post implies (see on_post_privacy_changed()).
	 *
	 * Only the author's own files: an admin may post a member's photo, and anyone may post a document
	 * they can open, but neither decides who else sees it.
	 *
	 * @param int    $post_id Post.
	 * @param string $keep    '' puts each file at the post's level. 'narrower' only closes files that
	 *                        are wider than the post. 'space' does that too, and opens again what a
	 *                        private space had closed.
	 * @return void
	 */
	private function sync_post_files( int $post_id, string $keep = '' ): void {
		// Same bootstrap-symbol guard the rest of this bridge uses — never an MVS
		// option read across the boundary.
		if ( $post_id <= 0 || ! class_exists( '\\WPMediaVerse\\Core\\Plugin' ) ) {
			return;
		}

		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT user_id, space_id, type, status, privacy, members_only, media_ids, link_meta FROM {$wpdb->prefix}bn_posts WHERE id = %d",
				$post_id
			),
			ARRAY_A
		);
		if ( ! is_array( $row ) ) {
			return;
		}

		$meta   = 'document' === (string) $row['type'] ? json_decode( (string) $row['link_meta'], true ) : null;
		$doc_id = (int) ( is_array( $meta ) ? ( $meta['doc_id'] ?? 0 ) : 0 );

		// Nobody but the author sees the post yet, so nobody else opens its files. Publishing
		// fires buddynext_post_created, which gives them the post's audience. A card withdrawn with its
		// photo is a draft too, but comes back with the photo, so its files keep following the post.
		if ( in_array( (string) $row['status'], array( 'draft', 'scheduled', 'pending' ), true ) && ! str_contains( (string) $row['link_meta'], '"media_withdrawn"' ) ) {
			$files = array_map( 'intval', (array) json_decode( (string) $row['media_ids'], true ) );
			$this->close_files_left( array_merge( $files, array( $doc_id ) ), (int) $row['user_id'] );
			return;
		}

		if ( $doc_id > 0 && self::owned_by_other( $doc_id, (int) $row['user_id'] ) ) {
			$doc_id = 0;
		}
		if ( $doc_id > 0 && '' !== $keep ) {
			$this->sync_posted_document( $doc_id, $row, $keep );
		} elseif ( $doc_id > 0 ) {
			self::share_document_with_post_audience(
				$doc_id,
				(int) $row['user_id'],
				(int) $row['space_id'],
				(string) ( $row['privacy'] ?? 'public' ),
				! empty( $row['members_only'] )
			);
		}

		if ( empty( $row['media_ids'] ) ) {
			return;
		}

		$media_ids = json_decode( (string) $row['media_ids'], true );
		if ( ! is_array( $media_ids ) || ! $media_ids ) {
			return;
		}

		$space_id = (int) $row['space_id'];
		$target   = self::media_privacy_for_post( (string) ( $row['privacy'] ?? 'public' ), $space_id, (int) $row['user_id'], ! empty( $row['members_only'] ) );

		foreach ( $media_ids as $media_id ) {
			$media_id = (int) $media_id;
			if ( $media_id <= 0 || self::owned_by_other( $media_id, (int) $row['user_id'] ) ) {
				continue;
			}

			if ( '' !== $keep ) {
				$repo = MediaClient::repo();
				$held = is_object( $repo ) ? (string) $repo->get( $media_id, 'privacy' ) : '';
				// A file held by a different crowd goes private, never on to a new crowd.
				$level = 'space' === $keep && 'space' === $held && self::only_in_space( $media_id, $space_id ) ? $target : self::settle_level( $held, $target );
				if ( $level !== $target ) {
					if ( '' !== $level ) {
						self::apply_media_privacy( $media_id, $level );
					}
					continue;
				}
			}

			$stored = self::apply_media_privacy( $media_id, $target, $space_id );
			if ( $stored === $target || 'album' === $stored ) {
				continue;
			}

			// MediaVerse did not put the file at the level its post asks for. This
			// method exists to keep a file from being readable by more people than
			// its post, so it fails CLOSED: a file stored wider than its post is
			// written straight to the repository at the post's level, and one held by
			// a different crowd is made private. A file MediaVerse kept narrower
			// than the post is its decision and is left alone (settle_level).
			$repo     = MediaClient::repo();
			$readable = is_object( $repo ) && method_exists( $repo, 'get' );
			$current  = $readable ? (string) $repo->get( $media_id, 'privacy' ) : '';
			$repaired = false;
			$settle   = self::settle_level( $current, $target );
			if ( $readable && method_exists( $repo, 'set_many' ) && '' !== $settle ) {
				$repo->set_many( $media_id, array( 'privacy' => $settle ) );
				$repaired = (string) $repo->get( $media_id, 'privacy' ) === $settle;
			}

			// Logged either way: an owner should be able to find a privacy write
			// that needed the fallback, and one that could not be repaired at all.
			error_log( // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
				sprintf(
					'BuddyNext: media #%d was not set to "%s" for post #%d by MediaVerse (it was "%s")%s',
					$media_id,
					$target,
					$post_id,
					$current,
					$repaired ? ' - applied directly instead' : ' - MEDIA MAY STILL BE READABLE'
				)
			);
		}
	}

	/**
	 * Bring a posted document in line without linking it anywhere (see sync_post_files()).
	 *
	 * A document in a private space is stored private and opened by its link to the space, so one its
	 * owner closed by hand while the space was open cannot be told apart, and opens with the space
	 * again. One the owner took out of the space's Files stays closed.
	 *
	 * @param int                 $doc_id Document.
	 * @param array<string,mixed> $row    Post row.
	 * @param string              $keep   'narrower' or 'space'.
	 * @return void
	 */
	private function sync_posted_document( int $doc_id, array $row, string $keep ): void {
		$repo = MediaClient::repo();
		if ( ! is_object( $repo ) ) {
			return;
		}
		$space_id = (int) $row['space_id'];
		$held     = (string) $repo->get( $doc_id, 'privacy' );
		$target   = self::document_privacy_for_post( (string) ( $row['privacy'] ?? 'public' ), $space_id, (int) $row['user_id'], ! empty( $row['members_only'] ) );
		$level    = self::settle_level( $held, $target );
		if ( '' === $level && 'space' === $keep && 'private' === $held && $target !== $held ) {
			$links = MediaClient::space_links();
			$in    = is_object( $links ) && method_exists( $links, 'spaces_for_media' ) ? array_map( 'intval', (array) $links->spaces_for_media( $doc_id ) ) : array();
			$level = in_array( $space_id, $in, true ) ? $target : '';
		}
		if ( '' !== $level ) {
			self::apply_media_privacy( $doc_id, $level );
		}
	}

	/**
	 * Whether a file exists and belongs to someone else.
	 *
	 * @since 1.3.6
	 * @internal Shared with MediaPrivacyRepairCommand.
	 *
	 * @param int $media_id File.
	 * @param int $user_id  Member.
	 * @return bool
	 */
	public static function owned_by_other( int $media_id, int $user_id ): bool {
		$repo  = MediaClient::repo();
		$owner = is_object( $repo ) && method_exists( $repo, 'get_author' ) ? (int) $repo->get_author( $media_id ) : 0;

		return $owner > 0 && $owner !== $user_id;
	}

	/**
	 * Whether a file lives on this space's drive and no published post elsewhere carries it.
	 *
	 * @param int $media_id File.
	 * @param int $space_id Space.
	 * @return bool
	 */
	private static function only_in_space( int $media_id, int $space_id ): bool {
		$repo = MediaClient::repo();
		if ( ! is_object( $repo ) || 'space' !== (string) $repo->get( $media_id, 'drive_type' ) || (int) $repo->get( $media_id, 'drive_id' ) !== $space_id ) {
			return false;
		}
		$posts = new PostService();
		foreach ( $posts->ids_with_media( $media_id, 'published' ) as $post_id ) {
			if ( (int) ( $posts->get( $post_id )['space_id'] ?? 0 ) !== $space_id ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Keep files no published post shows any more to their owner. Nothing is deleted.
	 *
	 * A file that is still in a space album or a space's Files keeps its level. One that other
	 * published posts carry comes in to the smallest audience among those posts.
	 *
	 * @since 1.3.6
	 *
	 * @param int[] $media_ids Files a deleted or unpublished post carries.
	 * @param int   $author_id Post author.
	 * @return void
	 */
	public function close_files_left( $media_ids, $author_id ): void {
		$repo = MediaClient::available() ? MediaClient::repo() : null;
		if ( ! is_object( $repo ) || ! method_exists( $repo, 'get' ) ) {
			return;
		}
		$posts     = new PostService();
		$media_ids = array_filter( array_map( 'intval', (array) $media_ids ) );
		foreach ( $media_ids as $media_id ) {
			if ( in_array( (string) $repo->get( $media_id, 'privacy' ), array( '', 'private', 'dm' ), true ) || self::owned_by_other( $media_id, (int) $author_id ) ) {
				continue;
			}
			if ( ! self::shown_elsewhere( $media_id, (int) $author_id ) ) {
				self::apply_media_privacy( $media_id, 'private' );
				continue;
			}
			if ( \BuddyNext\Media\Galleries::space_albums_for_media( $media_id ) || self::lives_in_space_files( $media_id ) ) {
				continue;
			}
			// Several posts: the smallest audience among them, the same answer the repair gives.
			foreach ( array_merge( $posts->ids_with_media( $media_id, 'published', 'under_review' ), array_column( $posts->document_posts( (int) $author_id, $media_id ), 'id' ) ) as $post_id ) {
				$this->sync_post_files( (int) $post_id, 'narrower' );
			}
		}
		$this->settle_review_hold( $media_ids );
	}

	/**
	 * A post was hidden for review or came back: its files go with it.
	 *
	 * @since 1.3.6
	 *
	 * @param int $post_id Post.
	 * @return void
	 */
	public function hold_files_under_review( $post_id ): void {
		$post = MediaClient::available() ? buddynext_service( 'post_service' )->get( (int) $post_id ) : null;
		if ( ! is_array( $post ) ) {
			return;
		}

		// Only the author's own: nobody else's file closes because of this post.
		$this->settle_review_hold( array_filter( PostService::file_ids( $post ), static fn( int $id ): bool => $id > 0 && ! self::owned_by_other( $id, (int) $post['user_id'] ) ) );
	}

	/**
	 * Have MediaVerse hold each file that only posts under review show, and release the others.
	 *
	 * MediaVerse's own "held for review" does the hiding, in its lists and by link, and keeps the audience the member
	 * chose. A file that a visible post, an album or a space's Files shows stays open.
	 *
	 * @param int[] $media_ids Files.
	 * @return void
	 */
	private function settle_review_hold( array $media_ids ): void {
		$holds = MediaClient::moderation();
		$repo  = MediaClient::repo();
		if ( ! is_object( $holds ) || ! method_exists( $holds, 'hold' ) || ! is_object( $repo ) ) {
			return; // Added in MediaVerse 2.8.3.
		}
		$posts = new PostService();
		foreach ( $media_ids as $media_id ) {
			$shown = array() !== $posts->ids_with_media( $media_id, 'published' )
				|| array() !== $posts->document_posts( (int) $repo->get( $media_id, 'post_author' ), $media_id )
				|| (int) $repo->get( $media_id, 'album_id' ) > 0
				|| array() !== \BuddyNext\Media\Galleries::space_albums_for_media( $media_id )
				|| self::lives_in_space_files( $media_id );
			if ( ! $shown && $this->posts_under_review( $media_id ) ) {
				$holds->hold( $media_id, 'buddynext' );
			} else {
				$holds->release( $media_id, 'buddynext', get_current_user_id() );
			}
		}
	}

	/**
	 * The posts under review that carry a file.
	 *
	 * @param int $media_id File.
	 * @return int[]
	 */
	private function posts_under_review( int $media_id ): array {
		$posts = buddynext_service( 'post_service' );
		$repo  = MediaClient::repo();
		return array_merge(
			$posts->ids_with_media( $media_id, 'under_review' ),
			array_column( $posts->document_posts( (int) $repo->get( $media_id, 'post_author' ), $media_id, 'under_review' ), 'id' )
		);
	}

	/**
	 * Let a space's own moderators see the photo they are reviewing: one held with its post, or one flagged by
	 * reports that only their space shows (the reports their queue lists).
	 *
	 * @since 1.3.6
	 *
	 * @param bool  $refuses  What MediaVerse decided.
	 * @param int   $media_id Item id.
	 * @param int   $user_id  Viewer.
	 * @param array $args     The caller's values.
	 * @return bool
	 */
	public function space_moderator_sees_held_media( $refuses, $media_id, $user_id, $args = array() ): bool {
		if ( ! $refuses || (int) $user_id <= 0 || false === ( $args['is_media'] ?? true ) ) {
			return (bool) $refuses;
		}
		$repo = MediaClient::repo();
		if ( is_object( $repo ) && 'flagged' === (string) $repo->get( (int) $media_id, 'moderation_status' ) ) {
			return ! $this->moderates_media_space( (int) $media_id, (int) $user_id );
		}
		$holds = MediaClient::moderation();
		if ( ! is_object( $holds ) || ! method_exists( $holds, 'is_held_by' ) || ! $holds->is_held_by( (int) $media_id, 'buddynext' ) ) {
			return (bool) $refuses;
		}
		foreach ( $this->posts_under_review( (int) $media_id ) as $post_id ) {
			$space_id = (int) ( buddynext_service( 'post_service' )->get( (int) $post_id )['space_id'] ?? 0 );
			if ( $space_id > 0 && buddynext_service( 'permissions' )->can( (int) $user_id, 'buddynext-moderate-space', array( 'space_id' => $space_id ) ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Whether a file is on show without the post in hand: in a published post (or one under review, which
	 * comes back when its reports are cleared), a space album, or as a document uploaded to a space's own Files. A normal album is not asked here: MediaVerse keeps
	 * its photos at the album's level whatever is requested. A document that is only linked into a
	 * space does not count, because sharing it in a post is what links it; the link stays, and lets
	 * the space's members open it.
	 *
	 * @since 1.3.6
	 * @internal Shared with MediaPrivacyRepairCommand.
	 *
	 * @param int $media_id  File.
	 * @param int $author_id Post author.
	 * @return bool
	 */
	public static function shown_elsewhere( int $media_id, int $author_id ): bool {
		$posts = new PostService();

		return array() !== $posts->ids_with_media( $media_id, 'published', 'under_review' )
			|| array() !== $posts->document_posts( $author_id, $media_id )
			|| array() !== \BuddyNext\Media\Galleries::space_albums_for_media( $media_id )
			|| self::lives_in_space_files( $media_id );
	}

	/**
	 * Whether a document was uploaded to a space's own Files.
	 *
	 * @since 1.3.6
	 * @internal Shared with MediaPrivacyRepairCommand.
	 *
	 * @param int $doc_id Media id.
	 * @return bool
	 */
	public static function lives_in_space_files( int $doc_id ): bool {
		$repo = MediaClient::repo();

		return is_object( $repo ) && 'document' === (string) $repo->get( $doc_id, 'media_type' ) && 'space' === (string) $repo->get( $doc_id, 'drive_type' );
	}

	/**
	 * Whether a document is linked into the Files of an open space, which opens it to everyone.
	 *
	 * @since 1.3.6
	 * @internal Shared with MediaPrivacyRepairCommand.
	 *
	 * @param int $doc_id Document.
	 * @return bool
	 */
	public static function linked_to_open_space( int $doc_id ): bool {
		$links = MediaClient::space_links();
		if ( ! is_object( $links ) || ! method_exists( $links, 'spaces_for_media' ) ) {
			return false;
		}
		foreach ( (array) $links->spaces_for_media( $doc_id ) as $space_id ) {
			$space = buddynext_service( 'spaces' )->get( (int) $space_id );
			if ( is_array( $space ) && ! \BuddyNext\Spaces\SpaceTypeRegistry::instance()->content_requires_membership( (string) $space['type'] ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Queue a file resync when a space's type really changed.
	 *
	 * @since 1.3.6
	 *
	 * @param int    $space_id Space.
	 * @param int    $user_id  Who changed it (unused).
	 * @param array  $fields   Saved fields.
	 * @param string $was      Type before the save.
	 * @return void
	 */
	public function on_space_type_changed( $space_id, $user_id = 0, $fields = array(), $was = '' ): void {
		unset( $user_id );
		if ( is_array( $fields ) && isset( $fields['type'] ) && $fields['type'] !== $was && MediaClient::available() ) {
			self::queue_space_resync( (int) $space_id );
		}
	}

	/**
	 * Bring the files in a space in line with the space again, 200 posts per background run.
	 *
	 * First the space's posts, newest first. Then, when only members may see the space, the files
	 * uploaded or linked straight into its Media and Files tabs, which have no post.
	 *
	 * @since 1.3.6
	 *
	 * @param int $space_id  Space.
	 * @param int $before_id Only posts with a lower id (0 = start from the newest).
	 * @return void
	 */
	public function resync_space_media( $space_id, $before_id = 0 ): void {
		global $wpdb;

		$space_id  = (int) $space_id;
		$before_id = (int) $before_id;
		if ( $space_id <= 0 || ! MediaClient::available() ) {
			return;
		}

		$batch = 200;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$post_ids = array_map(
			'intval',
			(array) $wpdb->get_col(
				$wpdb->prepare(
					"SELECT id FROM {$wpdb->prefix}bn_posts
					  WHERE space_id = %d AND status <> 'deleted' AND ( %d = 0 OR id < %d )
					    AND ( type = 'document' OR ( media_ids IS NOT NULL AND media_ids <> '' AND media_ids <> '[]' ) )
					  ORDER BY id DESC LIMIT %d",
					$space_id,
					$before_id,
					$before_id,
					$batch
				)
			)
		);
		foreach ( $post_ids as $post_id ) {
			$this->sync_post_files( $post_id, 'space' );
		}

		if ( count( $post_ids ) === $batch ) {
			self::queue_space_resync( $space_id, (int) end( $post_ids ) );
			return;
		}

		self::narrow_space_drive( $space_id );
	}

	/**
	 * Close the files on a members-only space's drive to everyone outside the space.
	 *
	 * Narrowing only, and only files that live there: one linked from a member's own library keeps the
	 * audience its owner or its post gives it. Files waiting for approval, rejected or in the trash are closed too,
	 * because they can be published again later. Opening a space does not reopen these: BuddyNext cannot
	 * tell which ones the member had made narrower.
	 *
	 * shortcut: one run walks the whole drive (a few reads per file). Page it over background runs
	 * if a single space passes tens of thousands of files.
	 *
	 * @since 1.3.6
	 *
	 * @param int               $space_id Space.
	 * @param bool              $dry_run  Count without writing.
	 * @param array<int,string> $levels   Levels a dry run already gave files, by media id.
	 * @return array<int,array{id:int,from:string,to:string}> Files closed.
	 */
	public static function narrow_space_drive( int $space_id, bool $dry_run = false, array $levels = array() ): array {
		$repo  = MediaClient::repo();
		$types = \BuddyNext\Spaces\SpaceTypeRegistry::instance();
		$space = buddynext_service( 'spaces' )->get( $space_id );
		if ( ! is_object( $repo ) || ! is_array( $space ) || ! $types->content_requires_membership( (string) $space['type'] ) ) {
			return array();
		}

		$closed = array();
		$close  = static function ( int $media_id, string $held, string $target ) use ( &$closed, $dry_run, $space_id, $levels ): void {
			$held  = $levels[ $media_id ] ?? $held;
			$level = self::settle_level( $held, $target );
			if ( '' === $level ) {
				return;
			}
			// A photo in a member's album stays at the album's level, so it did not change.
			if ( $dry_run ? self::album_decides( $media_id ) : self::apply_media_privacy( $media_id, $level, $space_id ) !== $level ) {
				return;
			}
			$closed[] = array(
				'id'   => $media_id,
				'from' => $held,
				'to'   => $level,
			);
		};

		if ( method_exists( $repo, 'space_drive_media_ids' ) ) {
			$after = 0;
			do {
				$ids = array_filter( array_map( 'intval', (array) $repo->space_drive_media_ids( $space_id, 200, $after, true ) ), static fn( int $id ): bool => $id > $after );
				foreach ( $ids as $id ) {
					$close( $id, (string) $repo->get( $id, 'privacy' ), 'space' );
				}
				$after = $ids ? max( $ids ) : 0;
				$found = count( $ids );
			} while ( $found >= 200 );
		}

		if ( self::documents_available() && method_exists( $repo, 'drive_documents' ) ) {
			$page = 1;
			do {
				$docs = (array) $repo->drive_documents(
					array(
						'drive_type'  => 'space',
						'drive_id'    => $space_id,
						'any_folder'  => true,
						'unpublished' => true,
						'per_page'    => 100,
						'page'        => $page,
					)
				);
				foreach ( (array) ( $docs['items'] ?? array() ) as $doc ) {
					if ( 'space' === $doc['drive_type'] && (int) $doc['drive_id'] === $space_id ) {
						$close( (int) $doc['media_id'], (string) $doc['privacy'], 'space' );
					}
				}
			} while ( $page++ < (int) ( $docs['pages'] ?? 0 ) );
		}

		return $closed;
	}

	/**
	 * Queue one background run of the space file resync.
	 *
	 * @param int $space_id  Space.
	 * @param int $before_id Continue below this post id (0 = from the newest).
	 * @return void
	 */
	private static function queue_space_resync( int $space_id, int $before_id = 0 ): void {
		$args = array( $space_id, $before_id );
		if ( ! \BuddyNext\Core\CronScheduler::enqueue_once( self::RESYNC_SPACE_HOOK, $args ) && ! wp_next_scheduled( self::RESYNC_SPACE_HOOK, $args ) ) {
			wp_schedule_single_event( time(), self::RESYNC_SPACE_HOOK, $args );
		}
	}

	/**
	 * Whether a photo shows with its album's level, so a level asked for it changes nothing now.
	 *
	 * @since 1.3.6
	 * @internal Shared with MediaPrivacyRepairCommand.
	 *
	 * @param int $media_id File.
	 * @return bool
	 */
	public static function album_decides( int $media_id ): bool {
		$albums = MediaClient::albums();
		if ( ! is_object( $albums ) || ! method_exists( $albums, 'album_of' ) || ! method_exists( $albums, 'inherits_privacy' ) ) {
			return false;
		}
		$album = (int) $albums->album_of( $media_id );

		return $album > 0 && $albums->inherits_privacy( $album, array( $media_id ) );
	}

	/**
	 * Put a media item at a privacy level, on the right drive, through MediaVerse.
	 *
	 * The one writer BuddyNext uses: the post-privacy sync, the repair run and
	 * taking a file back out of a space. MediaVerse applies its own rules (an
	 * album decides for its photos, a chat file stays locked) and needs no
	 * signed-in user, so a scheduled post published from cron is covered too.
	 *
	 * `space` only means something on a space drive, so the item is filed there
	 * first; on a personal drive MediaVerse reads `space` as the author alone.
	 *
	 * @param int    $media_id Media id.
	 * @param string $privacy  MediaVerse privacy level.
	 * @param int    $space_id Space whose drive the item belongs on for `space`, or 0.
	 * @return string The level now stored, 'album' when its album decides, '' when MediaVerse is not there.
	 */
	public static function apply_media_privacy( int $media_id, string $privacy, int $space_id = 0 ): string {
		$service = MediaClient::privacy();
		$repo    = MediaClient::repo();
		if ( ! is_object( $repo ) || ! method_exists( $repo, 'get' ) ) {
			return '';
		}

		// A MediaVerse older than 2.6.2 has neither writer. Its repository write is
		// used instead, as BuddyNext did before, so privacy still follows the post
		// on a site that updates BuddyNext first.
		if ( ! is_object( $service ) || ! method_exists( $service, 'apply_requested_privacy' ) ) {
			if ( ! method_exists( $repo, 'set_many' ) ) {
				return '';
			}
			$repo->set_many( $media_id, array( 'privacy' => $privacy ) );

			return (string) $repo->get( $media_id, 'privacy' );
		}

		if ( 'space' === $privacy && $space_id > 0 && method_exists( $repo, 'move_to_drive' )
			&& ( 'space' !== (string) $repo->get( $media_id, 'drive_type' ) || (int) $repo->get( $media_id, 'drive_id' ) !== $space_id )
		) {
			$repo->move_to_drive( $media_id, 'space', $space_id );
		}

		if ( 'album' === $service->apply_requested_privacy( $media_id, $privacy ) ) {
			return 'album';
		}

		return (string) $repo->get( $media_id, 'privacy' );
	}

	/**
	 * Open a file linked into an open space to everyone, as the space's own
	 * uploads already are.
	 *
	 * MediaVerse grants a LINKED file to space members only, while a file
	 * uploaded into the same open space is public - so a visitor browsing an open
	 * space's Files found some files opening and others refusing. An open space's
	 * content is public in BuddyNext, and linking a file there is sharing it
	 * there. Private and secret spaces are left to the link's member-only grant.
	 *
	 * @param int $media_id Linked document.
	 * @param int $space_id Space it was linked into.
	 * @param int $user_id  Member who linked it (the file's owner).
	 * @return void
	 */
	public function on_document_linked_to_space( $media_id, $space_id, $user_id ): void {
		$space = (int) $space_id > 0 ? buddynext_service( 'spaces' )->get( (int) $space_id ) : null;
		if ( ! is_array( $space ) || \BuddyNext\Spaces\SpaceTypeRegistry::instance()->content_requires_membership( (string) ( $space['type'] ?? '' ) ) ) {
			return;
		}

		$actor = get_current_user_id();
		if ( $actor !== (int) $user_id ) {
			wp_set_current_user( (int) $user_id );
		}
		$patch = new \WP_REST_Request( 'PATCH', '/mvs-pro/v1/documents/' . (int) $media_id );
		$patch->set_body_params( array( 'privacy' => 'public' ) );
		$res = rest_do_request( $patch );
		if ( $actor !== (int) $user_id ) {
			wp_set_current_user( $actor );
		}

		if ( $res->is_error() ) {
			error_log( sprintf( 'BuddyNext: opening document #%d linked into open space #%d failed (%s)', (int) $media_id, (int) $space_id, $res->get_data()['code'] ?? $res->get_status() ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		}
	}

	/**
	 * The level a document gets from its post: the post's audience in the levels a document can hold.
	 *
	 * @since 1.3.6
	 * @internal Shared with MediaPrivacyRepairCommand.
	 *
	 * @param string $post_privacy BuddyNext post privacy.
	 * @param int    $space_id     Post space, or 0.
	 * @param int    $author_id    Post author.
	 * @param bool   $members_only Whether the post is behind the members-only paywall.
	 * @return string private|members|public
	 */
	public static function document_privacy_for_post( string $post_privacy, int $space_id, int $author_id, bool $members_only = false ): string {
		$space   = $space_id > 0 ? buddynext_service( 'spaces' )->get( $space_id ) : null;
		$privacy = self::media_privacy_for_post( $post_privacy, 0, $author_id );
		if ( $members_only && 'public' === $privacy ) {
			$privacy = 'members'; // A document has no `custom`; its lists ask members_only_refuses_media().
		}
		// A document can hold fewer levels than a photo (no followers, no friends).
		// One it cannot hold stays with its author, never wider than the post: the
		// old answer, `members`, showed a followers-only file to every member.
		$valid = array( '\\WPMediaVersePro\\Documents\\DocumentSettings', 'is_valid_privacy' );
		if ( is_callable( $valid ) && ! call_user_func( $valid, $privacy ) ) {
			$privacy = 'private';
		}
		if ( is_array( $space ) ) {
			$privacy = ! \BuddyNext\Spaces\SpaceTypeRegistry::instance()->content_requires_membership( (string) ( $space['type'] ?? '' ) ) && in_array( $post_privacy, array( 'public', 'space_members' ), true ) ? ( $members_only ? 'members' : 'public' ) : 'private';
		}

		return $privacy;
	}

	/**
	 * Give a composer document the audience of the post it was shared in.
	 *
	 * The composer uploads the file to the author's drive as private and the post
	 * stores only its id, so everyone the post reached saw a card they could not
	 * open (card 10343766573). A card in someone's feed says they may open it, so
	 * the post is the moment the file's audience is decided, on create and edit:
	 *
	 * - Space post: the file is linked into the space (it shows in the space's
	 *   Files, and the link is what lets space members read it). An open space
	 *   treats its member posts as public (card 10313019984), so there the file
	 *   is public too; anywhere else it stays private and the link does the work.
	 * - Any other post: the file takes the post's privacy through the same map
	 *   photos use.
	 *
	 * Runs as the author, because MediaVerse checks the actor owns the file and
	 * may write to the space. A scheduled post publishes from cron with no user.
	 *
	 * @param int    $doc_id       Document (MediaVerse media id).
	 * @param int    $author_id    Post author.
	 * @param int    $space_id     Post space, or 0.
	 * @param string $post_privacy BuddyNext post privacy.
	 * @param bool   $members_only Whether the post is behind the members-only paywall.
	 * @return void
	 */
	private static function share_document_with_post_audience( int $doc_id, int $author_id, int $space_id, string $post_privacy, bool $members_only = false ): void {
		if ( $doc_id <= 0 || $author_id <= 0 || ! self::documents_available() ) {
			return;
		}

		$space   = $space_id > 0 ? buddynext_service( 'spaces' )->get( $space_id ) : null;
		$privacy = self::document_privacy_for_post( $post_privacy, $space_id, $author_id, $members_only );

		$actor = get_current_user_id();
		if ( $actor !== $author_id ) {
			wp_set_current_user( $author_id );
		}

		$failed = array();
		if ( is_array( $space ) ) {
			$link = new \WP_REST_Request( 'POST', '/mvs-pro/v1/documents/' . $doc_id . '/spaces' );
			$link->set_body_params( array( 'space_id' => $space_id ) );
			$res = rest_do_request( $link );
			// 409 = the file already lives in this space: nothing to link.
			if ( $res->is_error() && 409 !== $res->get_status() ) {
				$failed[] = 'link to space #' . $space_id . ' (' . ( $res->get_data()['code'] ?? $res->get_status() ) . ')';
			}
		}

		$patch = new \WP_REST_Request( 'PATCH', '/mvs-pro/v1/documents/' . $doc_id );
		$patch->set_body_params( array( 'privacy' => $privacy ) );
		$res = rest_do_request( $patch );
		if ( $res->is_error() ) {
			$failed[] = 'privacy "' . $privacy . '" (' . ( $res->get_data()['code'] ?? $res->get_status() ) . ')';
		}

		if ( $actor !== $author_id ) {
			wp_set_current_user( $actor );
		}

		// A failure leaves the file narrower than the post (the card then says it
		// is unavailable) - never wider - but an owner should be able to find it.
		if ( $failed ) {
			error_log( sprintf( 'BuddyNext: sharing document #%d with its post audience failed: %s', $doc_id, implode( '; ', $failed ) ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		}
	}

	/**
	 * The engine file-privacy that matches a BuddyNext post privacy.
	 *
	 * The one answer for an upload, a later change of the post's audience and the
	 * repair command. It used to exist three times and the copies disagreed: a
	 * followers-only or connections-only post stored its media as `members`, so
	 * every signed-in member could open it, and the upload route stored a word it
	 * did not know as `public`. MediaVerse enforces followers and friends itself;
	 * BuddyNext answers who the friends are (are_friends / friend_ids) and keeps
	 * the follow graphs equal (mirror_*_follow).
	 *
	 * `space_members` used to sit in that same bucket, and it did not belong
	 * there. The collapse is sound for followers and connections because the engine
	 * genuinely has nowhere else to put them. The engine DOES have a `space` level;
	 * it was unusable only because BuddyNext never answered `mvs_media_drive`, so
	 * media never got a space drive. Reproduced end to end before the fix: a photo
	 * posted into a SECRET space was stored as `members`, and PrivacyService::
	 * can_view() returned true for a signed-in member who was not in the space —
	 * the space type made no difference, because the media never carried the space
	 * at all.
	 *
	 * `space` on a personal drive resolves to `private` in the engine, so a client
	 * that does not send a space_id fails CLOSED (the author only) rather than open
	 * to every signed-in member. That is the right way round for the older clients
	 * and for the mobile app until they send it.
	 *
	 * @param string $post_privacy BuddyNext post privacy.
	 * @param int    $space_id     Space the post is in, or 0.
	 * @param int    $author_id    Post author, or 0 when not known.
	 * @param bool   $members_only Whether the post is behind the members-only paywall. Its file is
	 *                             `custom` (specific people), the one level no general list shows and
	 *                             that stays closed without BuddyNext. Who may open it is
	 *                             members_only_opens_media().
	 * @return string Engine media privacy.
	 *
	 * Public because the backfill command (MediaPrivacyRepairCommand) must derive
	 * exactly the same answer the live sync does. A second copy of this map is how
	 * a repair ends up disagreeing with the thing it is repairing.
	 *
	 * @internal
	 */
	public static function media_privacy_for_post( string $post_privacy, int $space_id = 0, int $author_id = 0, bool $members_only = false ): string {
		$word = sanitize_key( $post_privacy );

		// MediaVerse owns the vocabulary (2.6.2): followers stay followers,
		// connections become its friends level, space_members its space level, and
		// a word it does not know is private. Without that method the answer is
		// private too: hiding a file is recoverable, publishing one is not.
		$map = array( '\\WPMediaVerse\\Services\\PrivacyService', 'map_external_privacy' );
		if ( is_callable( $map ) ) {
			$level = (string) call_user_func( $map, $word, 'buddynext' );
		} else {
			// A MediaVerse older than 2.6.2 has no map to ask and no followers or
			// friends level BuddyNext can rely on. Public and space posts keep their
			// level, so a site that has not updated MediaVerse yet still shows its
			// photos; every narrower audience stays with the author.
			$level = in_array( $word, array( 'public', 'space', 'space_members' ), true )
				? ( 'public' === $word ? 'public' : 'space' )
				: 'private';
		}

		// A space that keeps its content to its members decides, whatever word the
		// post carries. A member's post there is stored `public` when the client
		// sends no audience (the app, any REST caller), and its file then went out
		// as public: readable by a logged-out visitor while the post was hidden.
		// A post the author made NARROWER than the space (only me, followers,
		// connections) keeps its file with the author: the space level would hand
		// it to every member of the space.
		if ( $space_id > 0 ) {
			$space = buddynext_service( 'spaces' )->get( $space_id );
			if ( is_array( $space ) && \BuddyNext\Spaces\SpaceTypeRegistry::instance()->content_requires_membership( (string) ( $space['type'] ?? '' ) ) ) {
				return in_array( $level, array( 'public', 'space' ), true ) ? 'space' : 'private';
			}

			return $members_only && 'private' !== $level ? 'custom' : $level;
		}

		if ( $members_only && 'private' !== $level ) {
			return 'custom';
		}

		// A private account's own-timeline post is for its approved followers even
		// though the post row says public (PostService::is_followers_only). Its file
		// follows the same rule, or the photo stays open while the post answers 403.
		if ( 'public' === $level && $author_id > 0 && buddynext_service( 'follows' )->is_private_account( $author_id ) ) {
			return 'followers';
		}

		return $level;
	}

	/**
	 * Queue the one-time repair of media stored wider than its post.
	 *
	 * Only when MediaVerse has the writers the repair needs (2.6.2). The option
	 * holds the time it was queued until a run finishes, then 'done'. A queued
	 * run that never finished (a timeout or a fatal on a very large site) is
	 * queued again once a day until one does, so old media is never left wider
	 * than its post without anyone noticing. Action Scheduler when present, a
	 * single WP-Cron event otherwise.
	 *
	 * @return void
	 */
	public static function maybe_queue_privacy_repair(): void {
		$state = get_option( 'buddynext_media_privacy_repair_queued' );
		if ( 'done' === $state ) {
			return;
		}
		// Queued recently: give that run time to finish.
		if ( is_numeric( $state ) && (int) $state > time() - DAY_IN_SECONDS ) {
			return;
		}

		$service = MediaClient::available() ? MediaClient::privacy() : null;
		if ( ! is_object( $service ) || ! method_exists( $service, 'apply_requested_privacy' ) ) {
			return;
		}

		$hook = MediaPrivacyRepairCommand::HOOK;
		// Still waiting in the queue: nothing to add.
		if ( \BuddyNext\Core\CronScheduler::is_scheduled( $hook ) ) {
			return;
		}
		if ( wp_next_scheduled( $hook ) ) {
			return;
		}

		update_option( 'buddynext_media_privacy_repair_queued', time(), true );

		if ( function_exists( 'as_enqueue_async_action' ) ) {
			\BuddyNext\Core\CronScheduler::enqueue_once( $hook, array(), 'buddynext' );
			return;
		}

		wp_schedule_single_event( time() + 60, $hook );
	}

	/**
	 * One background run of the repair: about 20 seconds of work, then the next run is queued from
	 * where this one stopped. Only when nothing is left does it record that it finished.
	 *
	 * @param string $phase What is being walked, '' to start.
	 * @param int    $after Last id that is done.
	 * @return void
	 */
	public static function run_privacy_repair( $phase = '', $after = 0 ): void {
		$next = MediaPrivacyRepairCommand::run_for( 20, (string) $phase, (int) $after );
		if ( null === $next ) {
			return;
		}
		if ( ! $next ) {
			update_option( 'buddynext_media_privacy_repair_queued', 'done', true );
			return;
		}
		update_option( 'buddynext_media_privacy_repair_queued', time(), true );
		if ( ! \BuddyNext\Core\CronScheduler::enqueue_once( MediaPrivacyRepairCommand::HOOK, $next, 'buddynext' ) && ! wp_next_scheduled( MediaPrivacyRepairCommand::HOOK, $next ) ) {
			wp_schedule_single_event( time(), MediaPrivacyRepairCommand::HOOK, $next );
		}
	}

	/**
	 * The level a file should be stored at, given what it holds and what its post asks.
	 *
	 * Audiences come in rings: everyone, then members, then one crowd (followers,
	 * connections or a space), then the owner alone. A ring further in is always
	 * narrower. The crowds in the third ring do not nest: connections are not a
	 * subset of followers, and space members are neither.
	 *
	 * - The file is already narrower than its post: leave it ('' is returned).
	 * - The file is wider than its post: the post's level.
	 * - Same ring, different crowd: `private`. Neither is the stricter one, and
	 *   handing the file to a new crowd is not this method's call; hiding a file
	 *   is recoverable, showing it to the wrong people is not.
	 *
	 * A stored level this does not know is treated as the widest, so it is always
	 * brought in to the post's level; an unknown post level stores `private`.
	 *
	 * @param string $current Stored media privacy.
	 * @param string $target  The level the post asks for.
	 * @return string Level to store, or '' to leave the file as it is.
	 */
	public static function settle_level( string $current, string $target ): string {
		$ring = static function ( string $level ): int {
			$rings = array(
				'public'    => 0,
				'members'   => 1,
				'loggedin'  => 1,
				'followers' => 2,
				'friends'   => 2,
				'space'     => 2,
				'group'     => 2,
				'private'   => 3,
				'custom'    => 3,
				'dm'        => 3,
			);

			return $rings[ $level ] ?? -1;
		};

		// A post level this does not know cannot be reasoned about, so the file is
		// kept to its owner rather than left wherever it was.
		if ( $ring( $target ) < 0 ) {
			return 'private' === $current ? '' : 'private';
		}

		if ( $current === $target || $ring( $current ) > $ring( $target ) ) {
			return '';
		}

		return $ring( $current ) === $ring( $target ) ? 'private' : $target;
	}

	/**
	 * Bring a member's attached media in line with their posts again.
	 *
	 * Run when the member switches their account between public and private:
	 * the audience of every public post they have made changes with it, in
	 * either direction, so each post's media is put through the same sync a
	 * post edit uses. Works through every post the member has, newest first,
	 * 200 per background run, queueing the next run until none are left.
	 *
	 * @param int $author_id     Member whose account privacy changed.
	 * @param int $before_id     Only posts with a lower id (0 = start from the newest).
	 * @param int $library_after -1 for the posts pass. 0 or more runs the library
	 *                           pass instead (narrow_author_library), continuing
	 *                           above that media id.
	 * @return void
	 */
	public function resync_author_media( $author_id, $before_id = 0, $library_after = -1 ): void {
		global $wpdb;

		$author_id     = (int) $author_id;
		$before_id     = (int) $before_id;
		$library_after = (int) $library_after;
		if ( $author_id <= 0 || ! MediaClient::available() ) {
			return;
		}

		if ( $library_after >= 0 ) {
			$this->narrow_author_library( $author_id, $library_after );
			return;
		}

		$batch = 200;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$post_ids = array_map(
			'intval',
			(array) $wpdb->get_col(
				$wpdb->prepare(
					"SELECT id FROM {$wpdb->prefix}bn_posts
					  WHERE user_id = %d AND status = 'published' AND ( %d = 0 OR id < %d )
					    AND media_ids IS NOT NULL AND media_ids <> '' AND media_ids <> '[]'
					  ORDER BY id DESC LIMIT %d",
					$author_id,
					$before_id,
					$before_id,
					$batch
				)
			)
		);

		foreach ( $post_ids as $post_id ) {
			$this->on_post_privacy_changed( $post_id );
		}

		if ( count( $post_ids ) === $batch ) {
			self::queue_author_resync( $author_id, (int) end( $post_ids ) );
			return;
		}

		// Posts done. A private account's library follows: photos and videos the
		// member uploaded and never posted are still on their profile's media tab.
		// Run in this same job (it queues its own follow-up past 200 items): the
		// member should not wait a second scheduler round for a photo to close.
		$this->narrow_author_library( $author_id, 0 );
	}

	/**
	 * Bring a private account's library down to followers only: every item and
	 * album that is wider (public, or all members).
	 *
	 * The posts pass (resync_author_media) covers media attached to a post. A
	 * photo uploaded straight to the library has no post, kept `public`, and
	 * stayed open on the member's media tab and by its link after they went
	 * private (card 10393863361). New uploads were already stored followers-only.
	 *
	 * Narrowing only, through MediaVerse's own writer, so an item it keeps public
	 * for its own reasons (a competition entry) stays as it decides. Going public
	 * again does not reopen these: BuddyNext cannot tell an item it narrowed from
	 * one the member set by hand, so the member widens what they want shown.
	 *
	 * 200 per background run, walked by media id, the next run queued until none
	 * are left.
	 *
	 * @param int $author_id Member whose account is private.
	 * @param int $after_id  Continue above this media id (0 = from the first).
	 * @return void
	 */
	private function narrow_author_library( int $author_id, int $after_id ): void {
		$repo = MediaClient::repo();
		if ( ! is_object( $repo ) || ! method_exists( $repo, 'query' ) || ! buddynext_service( 'follows' )->is_private_account( $author_id ) ) {
			return; // Cannot list, or the member went public again before this ran.
		}

		// Albums first, once: an album decides for its photos, so a public or
		// members album would keep every photo in it open whatever the photo says.
		if ( 0 === $after_id ) {
			$this->narrow_author_albums( $author_id );
		}

		// Every item, whatever level it holds: "all members" is wider than
		// followers too, not only "public". settle_level() says which ones are
		// wider; a narrower one (private, a hand-picked audience) is never touched.
		// Every status too: an item held for review is a draft until approval
		// publishes it, and a trashed one can be restored, so skipping either
		// let it reopen at its old level on a private account.
		$batch = 200;
		$rows  = (array) $repo->query(
			array(
				'author_id' => $author_id,
				'privacy'   => 'any',
				'status'    => '',
				'orderby'   => 'media_id',
				'order'     => 'ASC',
				'id_after'  => $after_id,
				'limit'     => $batch,
			)
		);

		$last = $after_id;
		foreach ( $rows as $row ) {
			$row      = (array) $row;
			$media_id = (int) ( $row['media_id'] ?? 0 );
			if ( $media_id <= 0 ) {
				continue;
			}
			$last = max( $last, $media_id );
			if ( 'followers' === self::settle_level( (string) ( $row['privacy'] ?? '' ), 'followers' ) ) {
				self::apply_media_privacy( $media_id, 'followers' );
			}

			// A photo in an album follows the album, and MediaVerse keeps the level
			// it had before under `own_privacy` to give back when it leaves the
			// album. Left at `public`, the photo would reopen the day it is taken
			// out of the album, long after the account went private.
			if ( method_exists( $repo, 'set' ) ) {
				$own = (string) $repo->get( $media_id, 'own_privacy' );
				if ( '' !== $own && 'followers' === self::settle_level( $own, 'followers' ) ) {
					$repo->set( $media_id, 'own_privacy', 'followers' );
				}
			}
		}

		if ( count( $rows ) === $batch && $last > $after_id ) {
			self::queue_author_resync( $author_id, 0, $last );
		}
	}

	/**
	 * Bring a private account's albums down to followers only.
	 *
	 * Through MediaVerse's album service, which carries the level to the photos
	 * inside. Only albums wider than followers; a private album stays private.
	 *
	 * @param int $author_id Member whose account is private.
	 * @return void
	 */
	private function narrow_author_albums( int $author_id ): void {
		$albums = MediaClient::albums();
		if ( ! is_object( $albums ) || ! method_exists( $albums, 'get_privacy' ) || ! method_exists( $albums, 'set_privacy' ) ) {
			return;
		}

		// ponytail: the newest 500 albums, 100 at a time. Queue a follow-up run if
		// members with more appear.
		for ( $page = 1; $page <= 5; $page++ ) {
			$album_ids = get_posts(
				array(
					'post_type'      => 'mvs_album',
					'author'         => $author_id,
					'post_status'    => 'any',
					'fields'         => 'ids',
					'posts_per_page' => 100,
					'paged'          => $page,
					'orderby'        => 'ID',
					'order'          => 'DESC',
					'no_found_rows'  => true,
				)
			);

			foreach ( (array) $album_ids as $album_id ) {
				if ( 'followers' === self::settle_level( (string) $albums->get_privacy( (int) $album_id ), 'followers' ) ) {
					$albums->set_privacy( (int) $album_id, 'followers' );
				}
			}

			if ( count( (array) $album_ids ) < 100 ) {
				break;
			}
		}
	}

	/**
	 * Queue one background run of the member media resync.
	 *
	 * @param int $author_id     Member.
	 * @param int $before_id     Continue below this post id (0 = from the newest).
	 * @param int $library_after -1 for the posts pass, else the library pass cursor.
	 * @return void
	 */
	private static function queue_author_resync( int $author_id, int $before_id = 0, int $library_after = -1 ): void {
		$args = array( $author_id, $before_id, $library_after );
		if ( function_exists( 'as_enqueue_async_action' ) ) {
			\BuddyNext\Core\CronScheduler::enqueue_once( self::RESYNC_AUTHOR_HOOK, $args );
			return;
		}

		if ( ! wp_next_scheduled( self::RESYNC_AUTHOR_HOOK, $args ) ) {
			wp_schedule_single_event( time() + 30, self::RESYNC_AUTHOR_HOOK, $args );
		}
	}

	/**
	 * Queue a media resync when a member's account privacy changes.
	 *
	 * @param int    $meta_id  Meta row id (unused).
	 * @param int    $user_id  Member.
	 * @param string $meta_key Meta key that changed.
	 * @return void
	 */
	public function on_account_privacy_meta( $meta_id, $user_id, $meta_key ): void {
		unset( $meta_id );
		if ( \BuddyNext\SocialGraph\FollowService::PRIVATE_META !== $meta_key ) {
			return;
		}

		self::queue_author_resync( (int) $user_id );
	}

	/**
	 * Background job that resyncs one member's media after an account privacy change.
	 */
	public const RESYNC_AUTHOR_HOOK = 'buddynext_resync_author_media';

	/**
	 * Background run that brings a space's files in line after its type changed.
	 */
	public const RESYNC_SPACE_HOOK = 'buddynext_resync_space_media';

	/**
	 * Whether a viewer may open a document because they may read its post.
	 *
	 * Only for posts whose audience a document cannot hold on its own (followers,
	 * connections, a private account): there the file is stored `private` and
	 * this is what opens it to the post's readers. A post with an audience a
	 * document can hold (public, a space) gave the file that level when it was
	 * shared, and a change the owner then made in their drive is theirs to make,
	 * so this does not answer for those.
	 *
	 * To withdraw a file from followers or connections, the owner removes the
	 * post; "Only me" in the drive is already what such a file is set to.
	 *
	 * @param mixed $allowed   Answer so far.
	 * @param mixed $media_id  Document media id.
	 * @param mixed $user_id   Viewer.
	 * @param mixed $author_id Document owner.
	 * @return bool
	 */
	public function document_readable_via_post( $allowed, $media_id, $user_id, $author_id ): bool {
		if ( true === $allowed ) {
			return true;
		}

		// Signed-in viewers only, and only when the document vocabulary can be
		// asked: without it there is no telling which posts this is for.
		$valid = array( '\\WPMediaVersePro\\Documents\\DocumentSettings', 'is_valid_privacy' );
		if ( (int) $user_id <= 0 || ! is_callable( $valid ) ) {
			return false;
		}

		$posts = buddynext_service( 'post_service' );
		foreach ( $posts->document_posts( (int) $author_id, (int) $media_id ) as $post ) {
			if ( $post['space_id'] > 0 ) {
				continue; // A space post shares its file through the space drive.
			}

			$level = self::media_privacy_for_post( $post['privacy'], 0, (int) $author_id );
			if ( 'private' === $level || call_user_func( $valid, $level ) ) {
				continue; // Only me, or a level the document carries itself.
			}

			if ( null === $posts->visibility_error( $post['id'], (int) $user_id ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Offer MediaVerse's friends level, which on a BuddyNext site means connections.
	 *
	 * The level is stored, enforced (are_friends) and accepted on save already; only its
	 * place in the list was missing, because MediaVerse adds it for BuddyPress friends alone.
	 * A site that has that component keeps its own entry.
	 *
	 * @param array<string,string> $choices Privacy slug => label, in display order.
	 * @return array<string,string>
	 */
	public function offer_connections_level( $choices ): array {
		$choices = (array) $choices;
		if ( isset( $choices['friends'] ) ) {
			return $choices;
		}

		$entry = array( 'friends' => self::connections_label() );
		$at    = array_search( 'followers', array_keys( $choices ), true );

		// Between Followers and Only me, the order of the upload tray.
		return false === $at
			? $choices + $entry
			: array_slice( $choices, 0, $at + 1, true ) + $entry + array_slice( $choices, $at + 1, null, true );
	}

	/**
	 * BuddyNext's word for MediaVerse's friends level, in the choice list and the label list alike.
	 *
	 * @return string
	 */
	private static function connections_label(): string {
		return __( 'Connections: people you are connected with', 'buddynext' );
	}

	/**
	 * Call MediaVerse's friends level by BuddyNext's word.
	 *
	 * @param array<string,string> $labels Privacy slug => label.
	 * @return array<string,string>
	 */
	public function name_connections_level( $labels ): array {
		$labels            = (array) $labels;
		$labels['friends'] = self::connections_label();

		return $labels;
	}

	/**
	 * Whether the signed-in member may choose who sees their media.
	 *
	 * The site owner can switch this off (MediaVerse Settings > General). MediaVerse then
	 * applies its default to every upload and refuses a change, so a picker that still
	 * showed would be a choice that does nothing. True when MediaVerse does not say.
	 *
	 * @since 1.3.5 Takes a member id.
	 *
	 * @param int $user_id Member, or 0 for the signed-in one.
	 * @return bool
	 */
	public static function members_may_choose_privacy( int $user_id = 0 ): bool {
		$callback = array( '\\WPMediaVerse\\Services\\PrivacyService', 'user_may_choose_privacy' );

		return ! is_callable( $callback ) || (bool) $callback( $user_id );
	}

	/**
	 * The site's default audience for photos and videos, in BuddyNext's words.
	 *
	 * @since 1.3.5
	 *
	 * @return string public|members|followers|connections|private
	 */
	public static function default_media_audience(): string {
		$callback = array( '\\WPMediaVerse\\Core\\SettingsHelper', 'get_default_privacy' );

		return self::audience_word( is_callable( $callback ) ? (string) $callback() : 'public' );
	}

	/**
	 * The audience a post with photos or videos is stored at.
	 *
	 * While the site owner sets who can see uploads, a post never shows them to more people
	 * than that default. A member's own narrower choice is kept (settle_level() decides).
	 *
	 * @since 1.3.5
	 *
	 * @param string $privacy   Audience asked for, a post privacy word.
	 * @param int    $author_id Post author.
	 * @return string A post privacy word.
	 */
	public static function media_post_audience( string $privacy, int $author_id ): string {
		if ( self::members_may_choose_privacy( $author_id ) ) {
			return $privacy;
		}
		$level  = static fn( string $word ): string => 'connections' === $word ? 'friends' : $word;
		$capped = self::settle_level( $level( $privacy ), $level( self::default_media_audience() ) );

		return '' === $capped ? $privacy : self::audience_word( $capped );
	}

	/**
	 * The audiences an upload can have: post privacy word => label.
	 *
	 * @since 1.3.5
	 *
	 * @return array<string,string>
	 */
	public static function media_audience_labels(): array {
		return array(
			'public'      => __( 'Public', 'buddynext' ),
			'members'     => __( 'Members', 'buddynext' ),
			'followers'   => __( 'Followers', 'buddynext' ),
			'connections' => __( 'Connections', 'buddynext' ),
			'private'     => __( 'Only me', 'buddynext' ),
		);
	}

	/**
	 * What the composer says under a photo while the site owner limits who can see uploads, or ''.
	 *
	 * @since 1.3.5
	 *
	 * @return string
	 */
	public static function media_audience_limit_note(): string {
		$audience = self::default_media_audience();
		if ( 'public' === $audience || self::members_may_choose_privacy() ) {
			return '';
		}

		/* translators: %s: audience, e.g. "Only me". */
		return sprintf( __( 'With photos or videos, the widest audience is: %s. The site owner sets this.', 'buddynext' ), self::media_audience_labels()[ $audience ] );
	}

	/**
	 * A MediaVerse level as the post privacy word for the same people; private when there is none.
	 *
	 * @param string $level MediaVerse level.
	 * @return string
	 */
	private static function audience_word( string $level ): string {
		$words = array(
			'public'    => 'public',
			'members'   => 'members',
			'loggedin'  => 'members',
			'followers' => 'followers',
			'friends'   => 'connections',
		);

		return $words[ $level ] ?? 'private';
	}

	/**
	 * Whether two members are connected, for MediaVerse's friends level.
	 *
	 * A connections-only post stores its media as `friends`; MediaVerse asks here
	 * who that is. Accepted connections only: a pending request is not one.
	 *
	 * @param bool $are_friends Earlier answer.
	 * @param int  $user_a      A member.
	 * @param int  $user_b      Another member.
	 * @return bool
	 */
	public function are_friends( $are_friends, int $user_a, int $user_b ): bool {
		unset( $are_friends ); // BuddyNext's connections are the answer on a BuddyNext site.

		return (bool) buddynext_service( 'connections' )->are_connected( $user_a, $user_b );
	}

	/**
	 * Refuse followers-only media to someone BuddyNext does not count as a follower.
	 *
	 * MediaVerse reads its own copy of the follow list, which the mirror keeps
	 * equal to BuddyNext's. A copy can drift (a follow ended by a path that does
	 * not announce it, rows from before the two were mirrored), and on this level
	 * a stale row opens private media. So the question is asked again here, of
	 * the list that is the truth. It only ever refuses: the author, an
	 * administrator and everything MediaVerse grants for another reason are left
	 * to MediaVerse.
	 *
	 * @param bool|null $result   Earlier answer; null when nobody has decided.
	 * @param int       $media_id Media id.
	 * @param int       $user_id  Viewer (0 = logged out).
	 * @param string    $privacy  The item's privacy level.
	 * @return bool|null
	 */
	public function followers_only_needs_a_bn_follow( $result, $media_id, $user_id, $privacy ) {
		if ( null !== $result || 'followers' !== $privacy || (int) $user_id <= 0 || user_can( (int) $user_id, 'manage_options' ) ) {
			return $result;
		}

		$repo  = MediaClient::repo();
		$owner = is_object( $repo ) ? (int) $repo->get( (int) $media_id, 'post_author' ) : 0;
		if ( $owner <= 0 || $owner === (int) $user_id ) {
			return $result;
		}

		if ( buddynext_service( 'follows' )->is_following( (int) $user_id, $owner ) ) {
			return $result;
		}

		// Refuse only the case this exists for: MediaVerse's copy still says
		// "following" and BuddyNext's list does not. When MediaVerse does not count
		// the viewer as a follower either, its own rules decide, so a grant it
		// makes for another reason (a file shared into a conversation) still works.
		$mvs = $this->mvs_follows();

		if ( null === $mvs || ! method_exists( $mvs, 'is_following' ) ) {
			return false; // Cannot ask why MediaVerse said yes, so BuddyNext's "not a follower" stands.
		}

		return $mvs->is_following( (int) $user_id, $owner ) ? false : $result;
	}

	/**
	 * A member's connections, for MediaVerse lists that show friends-only media.
	 *
	 * Must agree with are_friends(), so it reads the same accepted connections.
	 *
	 * ponytail: the newest 5,000 connections. A single item is always checked
	 * exactly through are_friends(); only a list would miss friends-only media of
	 * a connection past that number. The cap is read from the same filter a connection is accepted under.
	 *
	 * @param int[] $friend_ids Earlier answer.
	 * @param int   $user_id    Member.
	 * @return int[]
	 */
	public function friend_ids( $friend_ids, int $user_id ): array {
		unset( $friend_ids );

		// The same cap a connection is accepted under, so the list and the limit can
		// never disagree: a site that raises it still lists every friend.
		$cap = max( 1, (int) apply_filters( 'buddynext_max_connections', \BuddyNext\SocialGraph\ConnectionService::MAX_CONNECTIONS, $user_id ) );

		return array_map( 'intval', (array) buddynext_service( 'connections' )->connections( $user_id, $cap, 0 ) );
	}

	/**
	 * Human verb for a non-photo media activity card.
	 *
	 * Only reached for video and audio. publish_media_activity() turns a
	 * photo/image into a native `photo` post, and a document produces no card at
	 * all, both returning before this is called. MVS resolves four media types
	 * today and the other two are handled above.
	 *
	 * The default used to say "shared a photo", which was the one thing it could
	 * never be — so every document upload announced itself as a photo. It is now
	 * a type-neutral "shared a file": an unrecognised type is one MVS added after
	 * this was written, and naming it wrongly is worse than not naming it.
	 *
	 * @param string $media_type Resolved media type.
	 * @return string
	 */
	private static function media_activity_verb( string $media_type ): string {
		switch ( $media_type ) {
			case 'video':
				return __( 'shared a video', 'buddynext' );
			case 'audio':
				return __( 'shared an audio clip', 'buddynext' );
			default:
				return __( 'shared a file', 'buddynext' );
		}
	}

	/**
	 * Redirect a WPMediaVerse single-media URL to the activity it was posted in.
	 *
	 * Filters `mvs_single_media_redirect`. When the owner keeps the default
	 * ('activity'), /media/{slug}/ resolves to the source activity (photo post or
	 * media card), so media lives in the community feed and is not exposed as a
	 * separate public page. When there is no source activity, it falls back to the
	 * owner's Media tab with the item open (when that tab is on), then the item's own page
	 * for whoever moderates it, then the Explore feed — never a dead page. When the owner
	 * chose 'dedicated', or when
	 * an earlier filter already set a target, this leaves the decision untouched.
	 *
	 * @param string $redirect Target URL resolved so far ('' = render native page).
	 * @param int    $media_id The media item's id.
	 * @param string $slug     Requested slug (unused; kept for the filter contract).
	 * @return string Target URL, or '' to render WPMediaVerse's native single page.
	 */
	public function redirect_single_media( string $redirect, int $media_id, string $slug ): string {
		unset( $slug );

		// Respect a decision another layer already made.
		if ( '' !== $redirect ) {
			return $redirect;
		}

		// Owner opted into standalone media pages — keep MVS's native single page.
		if ( 'dedicated' === (string) get_option( 'buddynext_media_single_pages', 'activity' ) ) {
			return '';
		}

		return $this->media_home_url( $media_id, get_current_user_id() );
	}

	/**
	 * Where a media item opens inside the community: the activity it was posted in,
	 * else the owner's Media tab with the item open, else its own page for a moderator, else the Explore feed, else ''.
	 * One rule for the /media/ redirect and the notification link.
	 *
	 * @param int      $media_id Media id.
	 * @param int|null $viewer   Skip a post this viewer may not open (0 = visitor): a moderator opens a reported
	 *                           photo whose post was never reported. Null = whoever gets the link.
	 * @return string URL, or '' when nothing fits (render the native page).
	 */
	private function media_home_url( int $media_id, ?int $viewer = null ): string {
		// Prefer the activity the media was posted in.
		$post_id = $this->source_post_for_media( $media_id );
		if ( $post_id > 0 && ( null === $viewer || null === buddynext_service( 'post_service' )->visibility_error( $post_id, $viewer ) ) ) {
			$url = \BuddyNext\Core\PageRouter::post_url( $post_id );
			if ( '' !== $url ) {
				return $url;
			}
		}

		// No source activity (a direct upload not attached to a post). Land on the
		// owner's Media tab with this item open (?bn_media=, which the tab lists and
		// lightbox.js opens; the viewer re-checks access). The tab can be switched
		// off, and a switched-off tab is a 404, so then fall through to the Explore
		// feed, then to '' (render the native page) — never a 404.
		$repo  = MediaClient::repo();
		$owner = $repo ? (int) $repo->get( $media_id, 'post_author' ) : 0;
		if ( $owner > 0 && buddynext_integration_enabled( 'media', 'nav' ) && ! ( new \BuddyNext\Nav\NavOverrides() )->is_hidden( 'media', 'profile' ) ) {
			$profile = \BuddyNext\Core\PageRouter::profile_url( $owner );
			if ( '' !== $profile ) {
				return add_query_arg( 'bn_media', $media_id, trailingslashit( $profile ) . 'media/' );
			}
		}

		// A moderator came to see this very item, so it opens on its own page.
		if ( null !== $viewer && ( buddynext_service( 'roles' )->can_moderate_site( $viewer ) || $this->moderates_media_space( $media_id, $viewer ) ) ) {
			return '';
		}

		// Fallback: the Explore feed (never a standalone media page, never a 404).
		$explore_id = (int) get_option( 'mvs_page_explore', 0 );
		return $explore_id > 0 ? (string) get_permalink( $explore_id ) : '';
	}

	/**
	 * Media library items for the search Media tab: MediaVerse's own items whose
	 * title, description or tag matches. MediaVerse owns the rules (its member
	 * privacy rule, published and approved only, never a chat file or a document,
	 * blocks either way); its query also leaves out the authors search hides (the
	 * read rule, mute and restrict either way, an approval hold), so pages and total
	 * are exact however large the library is. Each item of the page is still asked
	 * for its can_view() and its author, and one that fails leaves the total too.
	 * MediaVerse before 2.8.2 ignores the author and tag arguments: a page can then
	 * be short, never wrong.
	 *
	 * Hooked on: buddynext_search_media_library.
	 *
	 * @param array|null $result    Earlier answer, or null.
	 * @param string     $query     Sanitised search text.
	 * @param int        $viewer_id Viewer (0 = logged out).
	 * @param int        $limit     Items wanted on this page (0 = the count only).
	 * @param int        $offset    Items of the library already shown.
	 * @return array|null array{items: array[], total: int}, or null when MediaVerse cannot answer.
	 */
	public function search_media_library( $result, string $query, int $viewer_id, int $limit, int $offset ) {
		$repo = MediaClient::repo();
		if ( null !== $result || '' === $query || ! is_object( $repo ) || ! method_exists( $repo, 'query' ) || ! method_exists( $repo, 'query_count' ) ) {
			return $result;
		}

		// Fail closed: without MediaVerse's per-item answer nothing is listed.
		$privacy = MediaClient::privacy();
		if ( ! is_object( $privacy ) || ! method_exists( $privacy, 'can_view' ) ) {
			return array(
				'items' => array(),
				'total' => 0,
			);
		}

		global $wpdb;
		$search = buddynext_service( 'search' );
		$args   = array(
			'search'            => $query,
			'search_tags'       => true,
			'privacy'           => 'visible',
			'viewer_id'         => $viewer_id,
			'moderation_status' => 'approved',
			'authors_not_in'    => $search->unlisted_author_ids( $viewer_id, "EXISTS ( SELECT 1 FROM {$wpdb->prefix}mvs_media_index mi WHERE mi.post_author = um.user_id )" ),
		);
		$total  = (int) $repo->query_count( $args );
		$rows   = $limit > 0 && $total > $offset
			? (array) $repo->query(
				$args + array(
					'limit'  => $limit,
					'offset' => max( 0, $offset ),
				)
			)
			: array();
		if ( $rows && method_exists( $repo, 'prefetch' ) ) {
			$repo->prefetch( array_map( 'intval', array_column( $rows, 'media_id' ) ) );
		}

		$listable = $search->listable_author_ids( array_column( $rows, 'post_author' ), $viewer_id );
		$items    = array();
		foreach ( $rows as $row ) {
			$id = (int) ( $row['media_id'] ?? 0 );
			if ( $id <= 0 || ! in_array( (int) ( $row['post_author'] ?? 0 ), $listable, true ) || ! $privacy->can_view( $id, $viewer_id ) ) {
				continue;
			}
			$title   = (string) ( $row['title'] ?? '' );
			$items[] = array(
				'object_type' => 'media',
				'object_id'   => $id,
				'title'       => $title,
				'content'     => trim( $title . ' ' . (string) ( $row['description'] ?? '' ) ),
				'author_id'   => (int) $row['post_author'],
				'created_at'  => (string) ( $row['created_at'] ?? '' ),
				// The /media/ link, so the item opens wherever the owner's Media links setting sends it.
				'url'         => method_exists( $repo, 'get_permalink' ) ? (string) $repo->get_permalink( $id ) : '',
			);
		}

		return array(
			'items' => $items,
			'total' => max( 0, $total - ( count( $rows ) - count( $items ) ) ),
		);
	}

	/**
	 * Whether any of these MediaVerse items refuses comments from this member.
	 *
	 * MediaVerse owns the rule: its per-item "Allow comments on this media" switch and the
	 * mvs_can_comment filter, answered by MVS_CAN_COMMENT (MediaVerse 2.8.1).
	 * An older MediaVerse has no such switch, so nothing is closed.
	 *
	 * @param array<int,int>|string|null $media_ids Media ids (a post's media_ids, decoded or JSON).
	 * @param int                        $user_id   Member.
	 * @return bool
	 */
	public static function comments_closed( $media_ids, int $user_id ): bool {
		if ( ! is_callable( self::MVS_CAN_COMMENT ) ) { // An older MediaVerse has no such method.
			return false;
		}
		$ids = is_string( $media_ids ) ? json_decode( $media_ids, true ) : $media_ids;
		foreach ( array_filter( array_map( 'intval', (array) $ids ) ) as $media_id ) {
			if ( ! call_user_func( self::MVS_CAN_COMMENT, $media_id, $user_id ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Refuse a new comment on a post that carries a MediaVerse item with comments off.
	 *
	 * Hooked on buddynext_comment_before_save. The same answer the Comment control reads
	 * (comments_closed()), so the offer and the write cannot disagree.
	 *
	 * @param array<string,mixed>|\WP_Error $data       Comment data.
	 * @param int                           $user_id    Author.
	 * @param int|null                      $comment_id Null on create.
	 * @return array<string,mixed>|\WP_Error
	 */
	public function refuse_comment_on_closed_media( $data, $user_id, $comment_id = null ) {
		if ( null !== $comment_id || ! is_array( $data ) || 'post' !== (string) ( $data['object_type'] ?? '' ) ) {
			return $data;
		}
		$post = ( new PostService() )->get( (int) ( $data['object_id'] ?? 0 ) );
		if ( is_array( $post ) && self::comments_closed( $post['media_ids'] ?? array(), (int) $user_id ) ) {
			return new \WP_Error( 'mvs_comments_off', __( 'Comments are turned off for this item.', 'buddynext' ), array( 'status' => 403 ) );
		}
		return $data;
	}

	/**
	 * Find the BuddyNext post a media item was surfaced in (photo post or media card).
	 *
	 * Photo uploads are found through the bn_post_media index; non-photo uploads
	 * become a media card whose `link_url` is the media's /media/ permalink.
	 *
	 * @param int $media_id Media id.
	 * @return int Source post id, or 0 when the media has no BuddyNext activity.
	 */
	private function source_post_for_media( int $media_id ): int {
		if ( $media_id <= 0 ) {
			return 0;
		}

		// A photo is found through the bn_post_media index; a video or audio card
		// by its /media/ permalink (indexed type + link_url).
		$ids     = ( new PostService() )->ids_with_media( $media_id, 'published' );
		$post_id = empty( $ids ) ? 0 : max( $ids );

		// Not cached: both lookups are indexed, and a cache would go stale when the
		// card is created (two minutes after upload) or deleted.
		return $post_id > 0 ? $post_id : $this->card_linking_to( $media_id );
	}

	/**
	 * The video or audio card that links to an item, 0 for none.
	 *
	 * @param int $media_id Media id.
	 * @return int
	 */
	private function card_linking_to( int $media_id ): int {
		$repo      = MediaClient::repo();
		$media_url = is_object( $repo ) && method_exists( $repo, 'get_permalink' ) ? (string) $repo->get_permalink( $media_id ) : '';

		return '' !== $media_url ? ( new PostService() )->get_id_by_link( 'media', $media_url ) : 0;
	}

	/**
	 * Inject a person-specific "Media" link into the BuddyNext left rail.
	 *
	 * Points the viewer at their OWN profile Media tab (the media they have shared),
	 * not the global media Explore page — a "my media" shortcut. Hidden for guests.
	 * The `active` flag is computed from the current REQUEST_URI against that
	 * profile-tab path.
	 *
	 * Hooked on: buddynext_rail_items( array $items, string $hub )
	 *
	 * @param array<int, array{key: string, label: string, url: string, icon: string, show: bool, active?: bool}> $items Existing rail items.
	 * @return array<int, array{key: string, label: string, url: string, icon: string, show: bool, active?: bool}>
	 */
	public function inject_media_nav_item( array $items ): array {
		$uid = get_current_user_id();
		if ( $uid <= 0 || ! buddynext_integration_enabled( 'media', 'nav' ) ) {
			return $items;
		}

		$media_url  = trailingslashit( \BuddyNext\Core\PageRouter::profile_url( $uid ) ) . 'media/';
		$media_path = rtrim( (string) ( wp_parse_url( $media_url, PHP_URL_PATH ) ?? '' ), '/' );

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash
		$request_uri = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : '';
		$is_active   = '' !== $media_path && str_starts_with( rtrim( $request_uri, '/' ), $media_path );

		$items[] = array(
			'key'    => 'media',
			'label'  => __( 'Media', 'buddynext' ),
			'url'    => $media_url,
			'icon'   => 'image',
			'show'   => true,
			'active' => $is_active,
			// Personal "You" group — it is the viewer's own media, so it sits with
			// Profile / Discussions / Bookmarks, not in the community group up top.
			'group'  => 'you',
			'order'  => 205,
		);

		return $items;
	}

	/**
	 * Register the Media feature on the integration registry so the owner can hide
	 * its tab/rail item + media activity from BuddyNext -> Integrations.
	 *
	 * Scoped to MEDIA: this engine also powers Direct Messaging, which is NOT gated
	 * here (no message hook reads this toggle), so DMs keep working when Media is off.
	 *
	 * @param array<string,array<string,mixed>> $items Registered integrations.
	 * @return array<string,array<string,mixed>>
	 */
	public function register_integration( array $items ): array {
		if ( MediaClient::available() ) {
			$items['media'] = array(
				'label'          => __( 'Media', 'buddynext' ),
				'version'        => defined( 'MVS_VERSION' ) ? MVS_VERSION : null,
				// Floor: 2.6.2 added the doors the bridge now calls instead of keeping its
				// own copies of MediaVerse's rules (privacy vocabulary, friends, privacy
				// and drive writes, messaging lookups, the upload client). Its core
				// contract is docs/architecture/core-contract.md in MediaVerse.
				'min_version'    => '2.6.2',
				// Tested against the 2.6.2 branch on 2026-10-11.
				// 2.7.1 (2026-12-04): every mvs_/wpmediaverse_ hook BN listens to fires the same at the tag, and every MediaVerse (and MediaVerse Pro 2.7.1) class method BN calls is still there. The unreleased 2.7.2 branch (2278bd6b) was checked the same way; raise this at its release.
				// 2.8.0 (2026-12-09): all 54 mvs_/wpmediaverse_ hooks BN listens to still fire, and all 14 MediaVerse / MediaVerse Pro classes and 8 static methods BN calls are present.
				'tested_version' => '2.8.2', // Verified 2026-12-25 on BuddyNext 1.3.5: every hook the bridge uses still fires and the functional suite's bridge checks pass against this release.
				'has_nav'        => true,
				'nav_label'      => __( 'Media', 'buddynext' ),
				'has_feed'       => true,
				'subtabs'        => array(
					'albums' => __( 'Albums', 'buddynext' ),
				),
			);
		}
		return $items;
	}

	/**
	 * WPMediaVerse notification types BuddyNext already sends as its own.
	 *
	 * @var string[]
	 */
	private const BN_OWNED_MVS_NOTIFICATIONS = array( 'new_follower', 'media_comment', 'media_favorite', 'new_message' );

	/**
	 * BuddyNext's notification type for each of those events. MediaVerse pushes them to its own app.
	 *
	 * @var string[]
	 */
	private const BN_TYPES_OF_MVS_EVENTS = array( 'bn.new_follower', 'bn.media_commented', 'bn.media_favorited', 'bn.new_message' );

	/**
	 * The bell's object_type for a WPMediaVerse media id (namespaced, so it is
	 * never read as a BuddyNext object).
	 */
	private const BELL_MEDIA_TYPE = 'mvs_media';

	/**
	 * The item type a media-comment bell row records for each comment it stands for.
	 */
	private const BELL_COMMENT_ITEM = 'mvs_comment';

	/**
	 * Drop media bell rows the recipient may no longer see (private, trashed,
	 * moved into a space they are not in), by WPMediaVerse's PrivacyService,
	 * and count a comment row only by its comments that are still there.
	 *
	 * @param array<int,array<string,mixed>> $rows Raw bell rows.
	 * @return array<int,array<string,mixed>>
	 */
	public function filter_visible_media_rows( array $rows ): array {
		$rows    = $this->resolve_media_comment_rows( $rows );
		$privacy = MediaClient::privacy();
		if ( ! is_object( $privacy ) || ! method_exists( $privacy, 'can_view' ) ) {
			return $rows;
		}
		foreach ( $rows as $i => $row ) {
			if ( self::BELL_MEDIA_TYPE === (string) ( $row['object_type'] ?? '' )
				&& ! $privacy->can_view( (int) ( $row['object_id'] ?? 0 ), (int) ( $row['recipient_id'] ?? 0 ) ) ) {
				unset( $rows[ $i ] );
			}
		}
		return $rows;
	}

	/**
	 * Keep a media-comment row's comments that are still approved, and drop the row
	 * when none is left.
	 *
	 * A deleted, trashed or spammed comment leaves the owner's bell, and the row reads
	 * by the people whose comments remain. Read-time only: nothing is written, so a
	 * comment restored from the trash or from spam counts again. A row from before
	 * comments were recorded per item is checked by the one comment it stored.
	 *
	 * @param array<int,array<string,mixed>> $rows Raw bell rows.
	 * @return array<int,array<string,mixed>>
	 */
	private function resolve_media_comment_rows( array $rows ): array {
		$ids = array();
		foreach ( $rows as $i => $row ) {
			if ( 'bn.media_commented' !== (string) ( $row['type'] ?? '' ) ) {
				continue;
			}
			$data               = is_array( $row['data'] ?? null ) ? $row['data'] : (array) json_decode( (string) ( $row['data'] ?? '' ), true );
			$rows[ $i ]['data'] = $data;
			foreach ( $this->bell_comment_ids( $data ) as $id ) {
				$ids[ $id ] = $id;
			}
		}
		if ( array() === $ids ) {
			return $rows;
		}

		$live = array_flip(
			array_map(
				'intval',
				get_comments(
					array(
						'comment__in'               => array_values( $ids ),
						// MediaVerse hides its comment type from every query that does not name it.
						'type'                      => 'mvs_comment',
						'status'                    => 'approve',
						'fields'                    => 'ids',
						'number'                    => count( $ids ),
						'update_comment_meta_cache' => false,
					)
				)
			)
		);

		foreach ( $rows as $i => $row ) {
			if ( 'bn.media_commented' !== (string) ( $row['type'] ?? '' ) ) {
				continue;
			}
			$data    = $row['data'];
			$checked = $this->bell_comment_ids( $data );
			if ( array() === $checked ) {
				continue; // Nothing recorded to check: keep it as it is.
			}
			if ( array() === array_intersect_key( $live, array_flip( $checked ) ) ) {
				unset( $rows[ $i ] );
				continue;
			}
			$items = (array) ( $data['items'] ?? array() );
			if ( array() === array_filter( $items, static fn( $item ): bool => self::BELL_COMMENT_ITEM === (string) ( $item['t'] ?? '' ) ) ) {
				continue; // An older row whose one stored comment is live.
			}
			$items                       = array_values( array_filter( $items, static fn( $item ): bool => self::BELL_COMMENT_ITEM !== (string) ( $item['t'] ?? '' ) || isset( $live[ (int) ( $item['i'] ?? 0 ) ] ) ) );
			$rows[ $i ]['data']['items'] = $items;
			$rows[ $i ]['sender_id']     = (int) $items[0]['a'];
			$rows[ $i ]['group_count']   = GroupedItems::people( $rows[ $i ]['data'] );
		}
		return array_values( $rows );
	}

	/**
	 * The comment ids a media-comment row stands for: its recorded items, or for an
	 * older single-comment row the one comment id it stored.
	 *
	 * @param array<string,mixed> $data Decoded row data.
	 * @return int[]
	 */
	private function bell_comment_ids( array $data ): array {
		$ids = array();
		foreach ( (array) ( $data['items'] ?? array() ) as $item ) {
			if ( is_array( $item ) && self::BELL_COMMENT_ITEM === (string) ( $item['t'] ?? '' ) && (int) ( $item['i'] ?? 0 ) > 0 ) {
				$ids[] = (int) $item['i'];
			}
		}
		if ( array() === $ids && count( (array) ( $data['items'] ?? array() ) ) <= 1 && (int) ( $data['comment_id'] ?? 0 ) > 0 ) {
			$ids[] = (int) $data['comment_id'];
		}
		return $ids;
	}

	/**
	 * Tell WPMediaVerse to skip a notification BuddyNext sends itself.
	 *
	 * Hooked on: mvs_should_send_notification ( bool $send, int $user_id, string $type, ... ).
	 *
	 * @param bool   $send    Whether WPMediaVerse sends it.
	 * @param int    $user_id Recipient.
	 * @param string $type    WPMediaVerse notification type.
	 * @return bool
	 */
	public function skip_duplicate_mvs_notification( $send, $user_id, $type ): bool {
		return (bool) $send && ! in_array( (string) $type, self::BN_OWNED_MVS_NOTIFICATIONS, true );
	}

	/**
	 * Whether this MediaVerse reads mvs_host_owned_notification_types (2.8.2, which added PushService::member_has_app()).
	 *
	 * @return bool
	 */
	private static function mediaverse_has_host_owned_types(): bool {
		$class = 'WPMediaVerse\\Social\\PushService';
		return class_exists( $class ) && in_array( 'member_has_app', get_class_methods( $class ), true );
	}

	/**
	 * The MediaVerse types BuddyNext shows in its own bell and email (MediaVerse 2.8.2+).
	 *
	 * MediaVerse stores no row of its own for these but still pushes them to its own app;
	 * its blocks and mutes still apply. Hooked on: mvs_host_owned_notification_types.
	 *
	 * @since 1.3.5
	 *
	 * @param mixed $types Types other hosts listed.
	 * @return string[]
	 */
	public function host_owned_mvs_types( $types ): array {
		return array_values( array_unique( array_merge( (array) $types, self::BN_OWNED_MVS_NOTIFICATIONS ) ) );
	}

	/**
	 * The follow, media comment, favorite and direct-message types are MediaVerse events, which MediaVerse also
	 * pushes to its own app (decision 8). MediaVerse 2.8.2 answers mediaverse_app_reaches_user. Hooked on:
	 * buddynext_notification_product.
	 *
	 * @since 1.3.5
	 *
	 * @param mixed $source Answer so far.
	 * @param mixed $type   BuddyNext notification type.
	 * @return string
	 */
	public function product_of_type( $source, $type ): string {
		return in_array( (string) $type, self::BN_TYPES_OF_MVS_EVENTS, true ) ? 'mediaverse' : (string) $source;
	}

	/**
	 * Gate a DM send on BuddyNext's block list.
	 *
	 * "Who can message you" is WPMediaVerse's rule (its site ceiling and the
	 * member's choice, card 10344455521); BuddyNext only adds its blocks, via the
	 * same mvs_can_send_message filter. Site admins (manage_options) bypass the
	 * block so staff can always reach members.
	 *
	 * Hooked on: mvs_can_send_message (int $sender_id, int $recipient_id)
	 *
	 * @param bool $allowed      Current allowed state from earlier filters.
	 * @param int  $sender_id    User attempting to send.
	 * @param int  $recipient_id Intended message recipient.
	 * @return bool
	 */
	public function check_block( bool $allowed, int $sender_id, int $recipient_id ): bool {
		if ( ! $allowed ) {
			return false;
		}
		if ( user_can( $sender_id, 'manage_options' ) ) {
			return true;
		}
		// A suspended member cannot start or continue a direct message (the same
		// rule as posts, reactions and kudos). Lifted or expired suspensions pass.
		if ( $this->sender_is_suspended( $sender_id ) ) {
			return false;
		}
		// WPMediaVerse reports a refused send as 'blocked' by default, which is the
		// right reason here: this gate only ever refuses for a block.
		// Either way round, as MediaVerse does for its own blocks: someone who
		// blocked a member cannot write to them either, so the thread is closed
		// for both and reopens for both on unblock. It used to refuse only the
		// blocked person, and the blocker could keep sending into the thread.
		$blocks = function_exists( 'buddynext_service' ) ? buddynext_service( 'blocks' ) : null;
		return ! ( is_object( $blocks ) && method_exists( $blocks, 'is_blocking_either' )
			&& $blocks->is_blocking_either( $sender_id, $recipient_id ) );
	}

	/**
	 * Whether the sender is under an active suspension (staff never are).
	 *
	 * @param int $sender_id User sending.
	 * @return bool
	 */
	private function sender_is_suspended( int $sender_id ): bool {
		if ( $sender_id <= 0 || ! function_exists( 'buddynext_service' ) || buddynext_service( 'roles' )->can_moderate_site( $sender_id ) ) {
			return false;
		}
		$moderation = buddynext_service( 'moderation' );
		return $moderation instanceof ModerationService && $moderation->is_suspended( $sender_id );
	}

	/**
	 * Report a suspended sender's refusal under its own reason code.
	 *
	 * Hooked on: mvs_dm_denial_reason ($reason, $sender_id).
	 *
	 * @param string $reason    Reason so far.
	 * @param int    $sender_id Sender.
	 * @return string
	 */
	public function suspended_denial_reason( $reason, $sender_id = 0 ): string {
		return $this->sender_is_suspended( (int) $sender_id ) ? 'account_suspended' : (string) $reason;
	}

	/**
	 * Member-facing text for the suspended reason code.
	 *
	 * Hooked on: mvs_dm_denial_message ($message, $reason).
	 *
	 * @param string $message Message so far.
	 * @param string $reason  Reason code.
	 * @return string
	 */
	public function suspended_denial_message( $message, $reason = '' ): string {
		return 'account_suspended' === $reason
			? __( 'Your account is suspended and cannot send messages.', 'buddynext' )
			: (string) $message;
	}

	/**
	 * Auto-moderation gate for DM text (hooked on the engine's
	 * mvs_message_content_check). Runs the message through the same content
	 * safeguard as posts/comments; a WP_Error rejects the send.
	 *
	 * A Space's chat also meets that Space's own word list, as its posts do.
	 *
	 * @param true|\WP_Error $result          Running result (WP_Error already blocks).
	 * @param string         $content         Message text.
	 * @param int            $sender_id       Sender user ID.
	 * @param int            $conversation_id Conversation.
	 * @return true|\WP_Error
	 */
	public function moderate_dm_content( $result, string $content, int $sender_id, $conversation_id = 0 ) {
		// Group sends never pass mvs_can_send_message, so this is their suspension gate.
		if ( ! is_wp_error( $result ) && $this->sender_is_suspended( $sender_id ) ) {
			return ModerationService::suspension_error(
				__( 'Your account is suspended and cannot send messages.', 'buddynext' )
			);
		}
		if ( is_wp_error( $result ) || '' === trim( $content ) || ! function_exists( 'buddynext_service' ) ) {
			return $result;
		}

		$guard = buddynext_service( 'safeguard' );
		if ( is_object( $guard ) && method_exists( $guard, 'check_content' ) ) {
			$space_id = self::chat_space_id( (int) $conversation_id );
			$verdict  = $guard->check_content( $content, '', $sender_id, $space_id, 'create', 'direct message' );

			// A flag lets the message send and files a report once it has an ID (see
			// on_message_sent) — the reactive model, same as posts and comments. Only
			// a hard block stops the send. This used to reject on both, so a
			// severity=flag rule silently refused the DM.
			if ( SafeguardService::is_flag_verdict( $verdict ) ) {
				$this->pending_dm_flag  = SafeguardService::flag_reason( $verdict );
				$this->pending_dm_space = $space_id;
			} elseif ( is_wp_error( $verdict ) ) {
				return $verdict;
			}
		}

		return $result;
	}

	/**
	 * The Space a conversation is the chat of, or 0.
	 *
	 * @param int $conversation_id Conversation.
	 * @return int
	 */
	private static function chat_space_id( int $conversation_id ): int {
		$place = $conversation_id > 0 && is_callable( array( '\WPMediaVerse\Messaging\Channels', 'place_of' ) ) ? \WPMediaVerse\Messaging\Channels::place_of( $conversation_id ) : null;

		return is_array( $place ) && 'bn_space' === $place['type'] ? (int) $place['id'] : 0;
	}

	/**
	 * Run what a member writes about their media through the same check as a post.
	 *
	 * A block refuses it. A flag lets it through and is reported once it is saved.
	 *
	 * @since 1.3.6
	 *
	 * @param true|\WP_Error        $result    Running result.
	 * @param array<string, string> $asked     Field name => new or changed text.
	 * @param string                $kind      media, document, album, collection, folder or comment.
	 * @param int                   $object_id Item being edited, 0 for a new one.
	 * @param int                   $user_id   Member writing.
	 * @param array<string, mixed>  $context   Where it goes.
	 * @return true|\WP_Error
	 */
	public function check_media_text( $result, $asked, $kind, $object_id, $user_id, $context = array() ) {
		// Someone else's content being written (an import) is not a member typing.
		if ( is_wp_error( $result ) || get_current_user_id() !== (int) $user_id || ! buddynext_is_community_site() ) {
			return $result;
		}

		$guard  = buddynext_service( 'safeguard' );
		$space  = $this->media_text_space( (string) $kind, (int) $object_id, (array) $context );
		$labels = array(
			'media'    => 'caption',
			'document' => 'document',
		);
		$flag   = null;
		$about  = '';
		foreach ( (array) $asked as $field => $text ) {
			$label   = 'album' === $kind ? ( 'description' === $field ? 'album description' : 'album name' ) : ( $labels[ $kind ] ?? (string) $kind );
			$verdict = $guard->check_content( (string) $text, '', (int) $user_id, $space, $object_id ? 'edit' : 'create', $label );
			if ( SafeguardService::is_flag_verdict( $verdict ) ) {
				$flag  = $verdict;
				$about = (string) $text;
			} elseif ( is_wp_error( $verdict ) ) {
				return $verdict;
			}
		}
		$this->checked_text[ (string) $kind ] = array( $flag, $about );

		return $result;
	}

	/**
	 * The Space whose own banned words apply to words about media, 0 for none.
	 *
	 * @param string               $kind      Kind of item.
	 * @param int                  $object_id Item being edited, 0 for a new one.
	 * @param array<string, mixed> $context   Where it goes.
	 * @return int
	 */
	private function media_text_space( string $kind, int $object_id, array $context ): int {
		if ( ! empty( $context['space_id'] ) ) {
			return absint( $context['space_id'] );
		}
		if ( 'space' === ( $context['drive_type'] ?? '' ) ) {
			return absint( $context['drive_id'] ?? 0 );
		}
		if ( 'comment' === $kind ) {
			$post = buddynext_service( 'post_service' )->get( $this->source_post_for_media( absint( $context['media_id'] ?? 0 ) ) );
			return absint( $post['space_id'] ?? 0 );
		}
		if ( 'album' === $kind ) {
			return $object_id ? \BuddyNext\Media\Galleries::album_space( $object_id ) : 0;
		}
		if ( ! empty( $context['folder_id'] ) && class_exists( '\\WPMediaVersePro\\Documents\\FolderService' ) ) {
			$folder = ( new \WPMediaVersePro\Documents\FolderService() )->get( absint( $context['folder_id'] ) );
			return $folder && 'space' === $folder->drive_type ? (int) $folder->drive_id : 0;
		}
		$repo = MediaClient::repo();
		return $object_id && in_array( $kind, array( 'media', 'document' ), true ) && is_object( $repo ) && 'space' === (string) $repo->get( $object_id, 'drive_type' )
			? (int) $repo->get( $object_id, 'drive_id' )
			: 0;
	}

	/**
	 * After MediaVerse saved a member's words: update the feed's copy of an edited photo comment,
	 * and report what the check flagged.
	 *
	 * An album, collection or folder has no report of its own, and nor has a photo comment without a
	 * feed copy: its member is reported, with the words in the note.
	 *
	 * @since 1.3.6
	 *
	 * @param string $kind      Kind of item.
	 * @param int    $object_id Saved item.
	 * @return void
	 */
	public function on_media_text_saved( $kind, $object_id ): void {
		if ( ! buddynext_is_community_site() ) {
			return;
		}
		$kind                 = (string) $kind;
		$object_id            = (int) $object_id;
		list( $flag, $about ) = $this->checked_text[ $kind ] ?? array( null, '' );
		$copy                 = 0;
		unset( $this->checked_text[ $kind ] );

		if ( 'comment' === $kind ) {
			$comment = get_comment( $object_id );
			$copy    = $comment ? self::comment_copy_id( $comment, false ) : 0;
			if ( $copy > 0 ) {
				buddynext_service( 'comments' )->mirror_edit( $copy, (string) $comment->comment_content, 'html' );
			}
		}

		if ( in_array( $kind, array( 'media', 'document' ), true ) ) {
			ModerationService::report_if_flagged( $flag, 'media', $object_id );
		} elseif ( $copy > 0 ) {
			ModerationService::report_if_flagged( $flag, 'comment', $copy );
		} else {
			ModerationService::report_if_flagged( $flag, 'user', get_current_user_id(), $about );
		}
	}

	/**
	 * The feed's copy of a photo comment, found by who wrote it, on which photo and when: a copy
	 * keeps the comment's own date, and its text may have changed since.
	 *
	 * @param \WP_Comment $comment The photo comment.
	 * @param bool        $deleted Look for a withdrawn copy instead of a live one.
	 * @return int bn_comments id, or 0.
	 */
	private static function comment_copy_id( \WP_Comment $comment, bool $deleted ): int {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT id FROM {$wpdb->prefix}bn_comments
				 WHERE object_type = 'post' AND user_id = %d AND media_id = %d AND is_deleted = %d AND created_at = %s
				 ORDER BY id DESC LIMIT 1",
				(int) $comment->user_id,
				(int) get_comment_meta( (int) $comment->comment_ID, 'mvs_media_id', true ),
				(int) $deleted,
				(string) $comment->comment_date_gmt
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	}

	/**
	 * Keep the engine's album-privacy inheritance away from space albums.
	 *
	 * Hooked on: mvs_album_inherit_privacy ($inherit, $album_id).
	 *
	 * MVS 2.3.0 clamps a media item to its album's privacy when it is added, so
	 * a photo dropped into a Private album stops being public. That is right for
	 * a personal album, where the album's privacy IS the member's intent.
	 *
	 * It is wrong for a space album. We create every space album with
	 * privacy 'private' as a container flag — deliberately, so a per-album
	 * setting cannot become a second privacy system on top of the space's own
	 * audience (see MediaController::create_space_album). The real decision is
	 * made afterwards by clamp_media_to_space_privacy(), which forces 'private'
	 * only when the space type actually requires membership.
	 *
	 * Letting the engine inherit from that container flag turned every photo in
	 * an OPEN space album private, and they vanished from the public gallery.
	 *
	 * @param bool $inherit  Whether MVS should clamp. Default true.
	 * @param int  $album_id Album receiving the media.
	 * @return bool
	 */
	public function skip_inherit_for_space_albums( bool $inherit, int $album_id ): bool {
		return Galleries::album_space( $album_id ) > 0 ? false : $inherit;
	}

	/**
	 * Resolve a WPMediaVerse user-profile link to the BuddyNext member profile.
	 *
	 * Hooked on: mvs_user_profile_url ($url, $user_id). MVS otherwise falls back
	 * to home_url('/media/@{login}/'), which is not a member profile. Returns the
	 * MVS default untouched if the user can't be resolved.
	 *
	 * @param string $url     URL resolved so far by MVS.
	 * @param int    $user_id User whose profile is being linked.
	 * @return string
	 */
	public function member_profile_url( string $url, int $user_id ): string {
		if ( $user_id <= 0 ) {
			return $url;
		}

		$profile = \BuddyNext\Core\PageRouter::profile_url( $user_id );
		return '' !== $profile ? $profile : $url;
	}

	/**
	 * MediaVerse's report service, or null when unavailable.
	 *
	 * @return object|null
	 */
	private function mvs_reports(): ?object {
		if ( ! class_exists( '\WPMediaVerse\Core\Plugin' ) ) {
			return null;
		}
		$container = \WPMediaVerse\Core\Plugin::container();
		if ( ! is_object( $container ) || ! $container->has( 'reports' ) ) {
			return null;
		}
		$svc = $container->get( 'reports' );
		return is_object( $svc ) ? $svc : null;
	}

	/**
	 * Resolve the WPMediaVerse follow service, or null when unavailable.
	 *
	 * @return object|null
	 */
	private function mvs_follows(): ?object {
		if ( ! class_exists( '\WPMediaVerse\Core\Plugin' ) ) {
			return null;
		}
		$container = \WPMediaVerse\Core\Plugin::container();
		if ( ! is_object( $container ) || ! $container->has( 'follows' ) ) {
			return null;
		}
		$svc = $container->get( 'follows' );
		return is_object( $svc ) ? $svc : null;
	}

	/**
	 * Resolve BuddyNext's follow service, or null when unavailable.
	 *
	 * @return object|null
	 */
	private function bn_follows(): ?object {
		if ( ! function_exists( 'buddynext_service' ) ) {
			return null;
		}
		$svc = buddynext_service( 'follows' );
		return is_object( $svc ) ? $svc : null;
	}

	/**
	 * Mirror a follow created on a WPMediaVerse profile into bn_follows.
	 *
	 * @param int $follower_id  User who followed.
	 * @param int $following_id User being followed.
	 * @return void
	 */
	public function mirror_mvs_follow( int $follower_id, int $following_id ): void {
		if ( $this->mirroring_follow ) {
			return;
		}
		$bn = $this->bn_follows();
		if ( null === $bn || ! method_exists( $bn, 'follow' ) || ! method_exists( $bn, 'is_following' ) ) {
			return;
		}
		if ( $bn->is_following( $follower_id, $following_id ) ) {
			return;
		}
		// try/finally so a throw in follow() (or a downstream listener) can't leave
		// the re-entrancy guard stuck true, which would silently disable all
		// follow mirroring for the rest of the request.
		$this->mirroring_follow = true;
		try {
			\BuddyNext\Feed\IntegrationActivity::as_mirror( static fn() => $bn->follow( $follower_id, $following_id ) );

			// BuddyNext decides who follows whom. A private account turns this into a
			// request, and a block or limit refuses it; MediaVerse has already written
			// an active follow, which would open the account's followers-only media to
			// someone who was never approved. Taken back here, with the guard still up
			// so the unfollow is not mirrored into withdrawing the request.
			$mvs      = $this->mvs_follows();
			$approved = (bool) call_user_func( array( $bn, 'is_following' ), $follower_id, $following_id );
			if ( ! $approved && null !== $mvs && method_exists( $mvs, 'unfollow' ) ) {
				$mvs->unfollow( $follower_id, $following_id );
			}
		} finally {
			$this->mirroring_follow = false;
		}
	}

	/**
	 * Trash the photos, videos and audio on a deleted space's drive.
	 *
	 * One run trashes up to DRIVE_MEDIA_PER_RUN items and queues the next run when
	 * the page was full, so a big drive never needs one long request. Trashing (not
	 * erasing) is the same ordinary delete a member performs; the file leaves with
	 * MediaVerse's own trash purge.
	 *
	 * Each run starts after the last id the previous run saw ($after_id), so an
	 * item that cannot be trashed is passed over, not listed again: the chain walks
	 * the whole drive and ends where the drive ends. A blocked item is left as it
	 * is and counted; the last run logs the count once.
	 *
	 * @param int $space_id Deleted space.
	 * @param int $after_id Last media id the previous run saw (0 for the first run).
	 * @param int $blocked  Items earlier runs could not trash.
	 * @return void
	 */
	public function trash_space_drive_media( $space_id, $after_id = 0, $blocked = 0 ): void {
		$space_id = (int) $space_id;
		$after_id = (int) $after_id;
		$blocked  = (int) $blocked;
		$repo     = MediaClient::repo(); // Null without MediaVerse, unless the media seam supplies one.
		if ( $space_id <= 0 || ! is_object( $repo ) || ! method_exists( $repo, 'space_drive_media_ids' ) ) {
			return;
		}

		// MediaVerse lists the drive oldest first, starting after $after_id. A
		// MediaVerse without that argument ignores it and starts from the oldest;
		// ids already seen are dropped here, so the chain still ends.
		// The ones waiting for approval go too: approved later, they would be published in a space that is gone.
		$page = array_map( 'intval', (array) $repo->space_drive_media_ids( $space_id, self::DRIVE_MEDIA_PER_RUN, $after_id, true ) );
		$ids  = array_values( array_filter( $page, static fn( int $id ): bool => $id > $after_id ) );
		foreach ( $ids as $media_id ) {
			$blocked += 'trash' === (string) $repo->get( $media_id, 'status' ) || $repo->trash( $media_id ) ? 0 : 1;
		}

		if ( array() !== $ids && count( $page ) >= self::DRIVE_MEDIA_PER_RUN && function_exists( 'as_enqueue_async_action' ) ) {
			// The cursor (last id seen) makes each run's arguments its own.
			\BuddyNext\Core\CronScheduler::enqueue_once( self::DRIVE_MEDIA_HOOK, array( $space_id, max( $ids ), $blocked ) );
			return;
		}

		if ( $blocked > 0 ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- one line per deleted space, for the site owner's log.
			error_log( sprintf( 'BuddyNext: %d media item(s) on deleted space %d could not be moved to the trash and were left in place.', $blocked, $space_id ) );
		}
	}

	/**
	 * Copy a report made in MediaVerse (media, a chat message or a member) into the BuddyNext moderation queue.
	 *
	 * MediaVerse reasons BuddyNext does not list are folded into the nearest one,
	 * with the original named in the note so the moderator still sees it.
	 *
	 * @param int    $report_id   MediaVerse report id.
	 * @param int    $reporter_id Reporter.
	 * @param string $target_type Reported kind; a photo comment stays in MediaVerse's queue.
	 * @param int    $target_id   Reported id.
	 * @param string $reason      MediaVerse reason.
	 * @param string $details     What the member wrote with it (MediaVerse 2.8.3+).
	 * @return void
	 */
	public function queue_media_report( $report_id, $reporter_id, $target_type, $target_id, $reason, $details = '' ): void {
		if ( ! in_array( $target_type, self::SHARED_REPORTS, true ) || (int) $reporter_id <= 0 ) {
			return;
		}

		$map    = array(
			'nudity'    => 'inappropriate',
			'violence'  => 'inappropriate',
			'copyright' => 'other',
		);
		$reason = sanitize_key( (string) $reason );
		$mapped = $map[ $reason ] ?? $reason;
		$source = $this->mvs_reports();
		$label  = null !== $source && method_exists( $source, 'reason_label' ) ? $source->reason_label( $reason ) : $reason;
		$note   = isset( $map[ $reason ] )
			/* translators: %s: the reason the member picked in the report form. */
			? sprintf( __( 'Reported as: %s', 'buddynext' ), $label )
			: '';
		$note = trim( $note . "\n" . $details );

		// MediaVerse already accepted this report, and may have hidden the item because of it, so whether
		// the reporter can see it now is not asked again. A duplicate or rate-limited copy is not an error
		// for the member: the MediaVerse report already went through.
		add_filter( 'buddynext_report_target_hidden', '__return_false', 99 );
		buddynext_service( 'moderation' )->report( (int) $reporter_id, (string) $target_type, (int) $target_id, $mapped, 0, $note );
		remove_filter( 'buddynext_report_target_hidden', '__return_false', 99 );
	}

	/**
	 * A moderator closed a report in BuddyNext: close MediaVerse's copy too.
	 *
	 * A member can be reported for different things in the two plugins, so there only the
	 * reports of the people who also reported here are closed.
	 *
	 * @param string $object_type Reported kind.
	 * @param int    $object_id   Reported id.
	 * @param string $status      resolved | dismissed.
	 * @return void
	 */
	public function close_mvs_media_report( $object_type, $object_id, $status ): void {
		if ( ! in_array( $object_type, self::SHARED_REPORTS, true ) || $this->mirroring_report ) {
			return;
		}

		$reports = $this->mvs_reports();
		if ( null === $reports || ! method_exists( $reports, 'close_pending_for_target' ) ) {
			return;
		}

		$this->mirroring_report = true;
		try {
			$by = 'user' === $object_type ? buddynext_service( 'moderation' )->reporters_of( 'user', (int) $object_id, array( (string) $status ) ) : array();
			$reports->close_pending_for_target( (string) $object_type, (int) $object_id, (string) $status, $by );
		} finally {
			$this->mirroring_report = false;
		}
	}

	/**
	 * A moderator closed a report in MediaVerse: close the BuddyNext row too.
	 *
	 * BuddyNext closes everything open on a member at once, so it waits until MediaVerse has nothing
	 * open on them, and leaves them in the queue when someone reported them in BuddyNext only.
	 *
	 * @param int    $report_id   MediaVerse report id.
	 * @param int    $reporter_id Reporter.
	 * @param string $status      resolved | dismissed.
	 * @param string $target_type Reported kind (MediaVerse 2.6.5+).
	 * @param int    $target_id   Reported id (MediaVerse 2.6.5+).
	 * @return void
	 */
	public function close_bn_media_report( $report_id, $reporter_id, $status, $target_type = '', $target_id = 0 ): void {
		if ( ! in_array( $target_type, self::SHARED_REPORTS, true ) || (int) $target_id <= 0 || $this->mirroring_report ) {
			return;
		}
		$reports = 'user' === $target_type ? $this->mvs_reports() : null;
		if ( $reports ) {
			$waiting = $reports->get_report_count( 'user', (int) $target_id ) > 0;
			foreach ( $waiting ? array() : buddynext_service( 'moderation' )->reporters_of( 'user', (int) $target_id ) as $by ) {
				$waiting = $waiting || ! $reports->has_reported( $by, 'user', (int) $target_id );
			}
			if ( $waiting ) {
				return;
			}
		}

		$this->mirroring_report = true;
		try {
			// MediaVerse already decided, so its moderator need not be a BuddyNext
			// one. Nothing open means the two sides already agree.
			buddynext_service( 'moderation' )->close_mirrored_reports( (string) $target_type, (int) $target_id, 'dismissed' === $status ? 'dismissed' : 'resolved', get_current_user_id() );
		} finally {
			$this->mirroring_report = false;
		}
	}

	/**
	 * Refuse a viewer an item whose author is hidden from them.
	 *
	 * The BuddyNext read rule (PrivacyService::is_hidden_from()): a block either
	 * way, or the author's hide-posts suspension or shadow ban; guests get the
	 * moderation half; the author and site staff always pass.
	 *
	 * @param bool  $refuses  What MediaVerse decided.
	 * @param int   $media_id Item id.
	 * @param int   $user_id  Viewer.
	 * @param array $args     The caller's values; author_id when known.
	 * @return bool
	 */
	public function bn_block_refuses_media( $refuses, $media_id, $user_id, $args = array() ): bool {
		if ( $refuses ) {
			return true;
		}

		$author = isset( $args['author_id'] ) ? (int) $args['author_id'] : 0;
		if ( $author <= 0 ) {
			$repo   = MediaClient::repo();
			$author = is_object( $repo ) ? (int) $repo->get( (int) $media_id, 'post_author' ) : 0;
		}

		$privacy = buddynext_service( 'privacy' );
		if ( $author <= 0 || ! $privacy->is_hidden_from( $author, (int) $user_id ) ) {
			return false;
		}

		// In a space the viewer runs, a block hides nothing its members put there.
		foreach ( (int) $user_id > 0 && false !== ( $args['is_media'] ?? true ) ? array_filter( $this->spaces_showing( (int) $media_id ) ) : array() as $space_id ) {
			if ( ! $privacy->is_hidden_from( $author, (int) $user_id, $space_id ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * The places a file is shown in, as space ids: the space it was filed in, those whose Files link to it, that
	 * of its album, and those of the posts that carry it (0 = an album or post outside any space).
	 *
	 * @since 1.3.6
	 *
	 * @param int $media_id File.
	 * @return int[]
	 */
	private function spaces_showing( int $media_id ): array {
		$repo   = MediaClient::repo();
		$spaces = is_object( $repo ) && 'space' === (string) $repo->get( $media_id, 'drive_type' ) ? array( (int) $repo->get( $media_id, 'drive_id' ) ) : array();
		$album  = is_object( $repo ) ? (int) $repo->get( $media_id, 'album_id' ) : 0;
		if ( $album > 0 ) {
			$spaces[] = \BuddyNext\Media\Galleries::album_space( $album );
		}
		foreach ( $this->posts_carrying( $media_id ) as $post_id ) {
			$spaces[] = (int) ( buddynext_service( 'post_service' )->get( (int) $post_id )['space_id'] ?? 0 );
		}
		$links = MediaClient::space_links();
		if ( is_object( $links ) && method_exists( $links, 'spaces_for_media' ) ) {
			$spaces = array_merge( $spaces, array_map( 'intval', (array) $links->spaces_for_media( $media_id ) ) );
		}

		return array_values( array_unique( $spaces ) );
	}

	/**
	 * Close a file to new comments and reactions when every place that shows it is a space that is archived
	 * or has banned the member. A file also shown outside those spaces stays open.
	 *
	 * MediaVerse asks this for one item: at the write, and for the controls on its page and in the lightbox.
	 *
	 * @since 1.3.6
	 *
	 * @param bool $can      Earlier answer.
	 * @param int  $media_id File.
	 * @param int  $user_id  Member, 0 for a visitor.
	 * @return bool
	 */
	public function space_takes_activity( $can, $media_id, $user_id ): bool {
		$places = $can ? $this->spaces_showing( (int) $media_id ) : array();
		foreach ( $places as $space_id ) {
			if ( $space_id <= 0 || ( ! buddynext_service( 'spaces' )->is_archived( $space_id ) && ! buddynext_service( 'permissions' )->is_space_banned( (int) $user_id, $space_id ) ) ) {
				return true;
			}
		}
		return $can && array() === $places;
	}

	/**
	 * Whether a member who can see a file may also react, comment, save and share it: the rule of a post
	 * (PostService::seen_past_a_rule()). Not across a block, and not when it opened only because it needs a moderator.
	 * Administrators open every file as themselves, so only a block stops them.
	 *
	 * @since 1.3.6
	 *
	 * @param bool $can      Earlier answer.
	 * @param int  $media_id File.
	 * @param int  $user_id  Member, 0 for a visitor.
	 * @return bool
	 */
	public function takes_part_in_media( $can, $media_id, $user_id ): bool {
		$repo   = $can && (int) $user_id > 0 ? MediaClient::repo() : null;
		$author = is_object( $repo ) ? (int) $repo->get( (int) $media_id, 'post_author' ) : 0;
		if ( $author <= 0 || $author === (int) $user_id ) {
			return (bool) $can;
		}
		if ( null !== \BuddyNext\Moderation\InteractionGuard::author_refusal( (int) $user_id, $author ) ) {
			return false;
		}
		if ( buddynext_service( 'roles' )->rank( (int) $user_id ) > 3 ) { // A WordPress administrator.
			return true;
		}
		if ( 'approved' !== (string) $repo->get( (int) $media_id, 'moderation_status' ) ) {
			return false;
		}
		$privacy = MediaClient::privacy();

		return ! buddynext_service( 'roles' )->can_moderate_site( (int) $user_id )
			|| ! is_object( $privacy ) || ! method_exists( $privacy, 'can_view_as_member' )
			|| $privacy->can_view_as_member( (int) $media_id, (int) $user_id );
	}

	/**
	 * Refuse a file whose posts are all locked for this viewer by the members-only paywall.
	 *
	 * MediaVerse asks this before any privacy decision, on every read (page, REST, file
	 * link, album, document), so the file stays as closed as its post. A file the author
	 * also shares in a post this viewer may read in full stays open. The author and
	 * MediaVerse moderators never reach this filter.
	 *
	 * shortcut: one indexed lookup per file, answered once per request by MediaVerse's own
	 * can_view() memo; prime it per page if a grid ever shows hundreds of files.
	 *
	 * @since 1.3.5
	 *
	 * @param bool  $refuses  What the rules before this one decided.
	 * @param int   $media_id Item id.
	 * @param int   $user_id  Viewer, 0 for a visitor.
	 * @param array $args     The caller's values; is_media is false for an album or collection.
	 * @return bool
	 */
	public function members_only_refuses_media( $refuses, $media_id, $user_id, $args = array() ): bool {
		if ( $refuses || false === ( $args['is_media'] ?? true ) ) {
			return (bool) $refuses;
		}

		$posts    = buddynext_service( 'post_service' );
		$post_ids = $this->posts_carrying( (int) $media_id );

		foreach ( $post_ids as $post_id ) {
			if ( ! $posts->members_only_gate( (array) $posts->get( (int) $post_id ), (int) $user_id )['locked'] ) {
				return false;
			}
		}

		return array() !== $post_ids;
	}

	/**
	 * Open the file of a members-only post to whoever may read one of its posts in full.
	 *
	 * Such a file is stored `custom` (media_privacy_for_post()), which MediaVerse alone
	 * opens to nobody. A file its author gave to specific people, on no members-only
	 * post, is left to MediaVerse.
	 *
	 * @since 1.3.5
	 *
	 * @param bool|null $result   Earlier answer; null when nobody has decided.
	 * @param int       $media_id Media id.
	 * @param int       $user_id  Viewer, 0 for a visitor.
	 * @param string    $privacy  The item's privacy level.
	 * @return bool|null
	 */
	public function members_only_opens_media( $result, $media_id, $user_id, $privacy ) {
		if ( null !== $result || 'custom' !== $privacy ) {
			return $result;
		}

		$posts    = buddynext_service( 'post_service' );
		$paid     = false;
		$readable = false;
		foreach ( $this->posts_carrying( (int) $media_id ) as $post_id ) {
			$post     = (array) $posts->get( (int) $post_id );
			$paid     = $paid || ! empty( $post['members_only'] );
			$readable = $readable || ( 'published' === ( $post['status'] ?? '' ) && ! $posts->members_only_gate( $post, (int) $user_id )['locked']
				&& null === $posts->visibility_error( (int) $post_id, (int) $user_id ) );
		}

		return $paid && $readable ? true : $result;
	}

	/**
	 * The posts that carry a file, whichever way their type stores it.
	 *
	 * @param int $media_id Media id.
	 * @return int[]
	 */
	private function posts_carrying( int $media_id ): array {
		$posts    = buddynext_service( 'post_service' );
		$post_ids = $posts->ids_with_media( (int) $media_id, 'published', 'scheduled', 'pending', 'under_review' );
		if ( array() === $post_ids ) {
			$repo = MediaClient::repo();
			$type = is_object( $repo ) ? (string) $repo->get( (int) $media_id, 'media_type' ) : '';
			// A document post keeps its file in link_meta; a video or audio card, in its link.
			$post_ids = 'document' === $type
				? array_column( $posts->document_posts( (int) $repo->get( (int) $media_id, 'post_author' ), (int) $media_id ), 'id' )
				: array_filter( array( $this->card_linking_to( (int) $media_id ) ) );
		}

		return $post_ids;
	}

	/**
	 * Add the members hidden from the viewer by BuddyNext (blocks either way, plus
	 * the site's hide-posts and shadow-banned members; none for staff) to
	 * MediaVerse's hidden list. Guests get the moderation set.
	 *
	 * @param int[] $ids     Ids MediaVerse already hides.
	 * @param int   $user_id The viewer.
	 * @return int[]
	 */
	public function bn_blocked_ids( $ids, $user_id ): array {
		// shortcut: the whole hidden set goes into MediaVerse's NOT IN list; revisit if a site carries thousands of shadow bans.
		return array_values( array_unique( array_merge( array_map( 'intval', (array) $ids ), buddynext_service( 'privacy' )->hidden_member_ids( (int) $user_id ) ) ) );
	}

	/**
	 * The app's guidelines link and abuse contact come from MediaVerse's settings when they are filled in.
	 *
	 * @since 1.3.6
	 *
	 * @param array<string,string> $legal Legal block of the app config.
	 * @return array<string,string>
	 */
	public function app_legal( $legal ): array {
		$legal = (array) $legal;
		foreach ( array(
			'guidelines_url' => esc_url_raw( (string) get_option( 'mvs_guidelines_url', '' ) ),
			'abuse_contact'  => sanitize_email( (string) get_option( 'mvs_abuse_contact_email', '' ) ),
		) as $key => $value ) {
			if ( '' !== $value ) {
				$legal[ $key ] = $value;
			}
		}
		return $legal;
	}

	/**
	 * Whether this member may file reports in MediaVerse: the site's Reports
	 * setting and the member's Report content permission (Roles screen).
	 *
	 * @param bool $enabled Whether reporting is on for the site.
	 * @return bool
	 */
	public function reports_enabled_for_member( $enabled ): bool {
		$user_id = get_current_user_id();
		// No member in context (a guest cannot report anyway): the site setting decides.
		return (bool) $enabled && ( 0 === $user_id || buddynext_can( $user_id, 'buddynext-moderation/report' ) );
	}

	/**
	 * Let BuddyNext decide a follow before WPMediaVerse records it.
	 *
	 * A private account turns the follow into a request, and a block or limit
	 * refuses it; only an approved follow is written on the MediaVerse side.
	 * Older MediaVerse builds never call this, and mirror_mvs_follow() still
	 * takes the follow back for them.
	 *
	 * A request is answered 'pending' (WPMediaVerse 2.6.5+ turns that into "follow requested", not an
	 * error); an older build reads any non-true answer as a refusal, as before.
	 *
	 * @param bool|string $can          Whether the follow may be recorded.
	 * @param int         $follower_id  User who is following.
	 * @param int         $following_id User being followed.
	 * @return bool|string True to record it, false to refuse it, 'pending' for a request.
	 */
	public function can_follow( $can, int $follower_id, int $following_id ): bool|string {
		if ( ! $can ) {
			return false;
		}
		if ( $this->mirroring_follow ) {
			return true;
		}
		$bn = $this->bn_follows();
		if ( null === $bn || ! method_exists( $bn, 'follow' ) || ! method_exists( $bn, 'is_following' ) ) {
			return true;
		}
		if ( ! $bn->is_following( $follower_id, $following_id ) ) {
			// Guard up: BuddyNext's own follow event must not mirror back into
			// MediaVerse, which records the follow itself once this returns true.
			$this->mirroring_follow = true;
			try {
				\BuddyNext\Feed\IntegrationActivity::as_mirror( static fn() => $bn->follow( $follower_id, $following_id ) );
			} finally {
				$this->mirroring_follow = false;
			}
		}

		if ( $bn->is_following( $follower_id, $following_id ) ) {
			return true;
		}
		return method_exists( $bn, 'has_pending_request' ) && $bn->has_pending_request( $follower_id, $following_id ) ? 'pending' : false;
	}

	/**
	 * Whether the viewer has a follow request waiting on a private account.
	 *
	 * MediaVerse's profile button asks this when the page loads, so "Requested" (and the cancel click) survives a
	 * reload; it knew the state only in the page that sent the request. Answered from the same pending request
	 * can_follow() reports.
	 *
	 * @param bool $requested    Earlier answer.
	 * @param int  $follower_id  The viewer.
	 * @param int  $following_id The member whose profile this is.
	 * @return bool
	 */
	public function follow_is_requested( $requested, int $follower_id, int $following_id ): bool {
		if ( $requested ) {
			return true;
		}

		$bn = $this->bn_follows();

		return null !== $bn && method_exists( $bn, 'has_pending_request' ) && $bn->has_pending_request( $follower_id, $following_id );
	}

	/**
	 * Mirror an unfollow on a WPMediaVerse profile into bn_follows.
	 *
	 * @param int $follower_id  User who unfollowed.
	 * @param int $following_id User being unfollowed.
	 * @return void
	 */
	public function mirror_mvs_unfollow( int $follower_id, int $following_id ): void {
		if ( $this->mirroring_follow ) {
			return;
		}
		$bn = $this->bn_follows();
		if ( null === $bn || ! method_exists( $bn, 'unfollow' ) || ! method_exists( $bn, 'is_following' ) ) {
			return;
		}
		if ( ! $bn->is_following( $follower_id, $following_id ) ) {
			return;
		}
		// try/finally so a throw can't leave the re-entrancy guard stuck true.
		$this->mirroring_follow = true;
		try {
			\BuddyNext\Feed\IntegrationActivity::as_mirror( static fn() => $bn->unfollow( $follower_id, $following_id ) );
		} finally {
			$this->mirroring_follow = false;
		}
	}

	/**
	 * Cancel a pending follow request when the member unfollows from a WPMediaVerse client.
	 *
	 * A private account's request lives only in BuddyNext; without this the client showed "not
	 * following" while the request stayed alive and the owner could still approve it.
	 *
	 * @param int $follower_id  User who unfollowed.
	 * @param int $following_id User whose request is withdrawn.
	 * @return void
	 */
	public function withdraw_pending_follow( int $follower_id, int $following_id ): void {
		$bn = $this->bn_follows();
		if ( null === $bn || ! method_exists( $bn, 'unfollow' ) || ! method_exists( $bn, 'has_pending_request' ) || ! $bn->has_pending_request( $follower_id, $following_id ) ) {
			return;
		}
		// Guard up: BuddyNext's own unfollow event must not mirror back into MediaVerse.
		$this->mirroring_follow = true;
		try {
			$bn->unfollow( $follower_id, $following_id );
		} finally {
			$this->mirroring_follow = false;
		}
	}

	/**
	 * Mirror a BuddyNext follow into the WPMediaVerse follow graph.
	 *
	 * @param int $follower_id  User who followed.
	 * @param int $following_id User being followed.
	 * @return void
	 */
	public function mirror_bn_follow( int $follower_id, int $following_id ): void {
		if ( $this->mirroring_follow ) {
			return;
		}
		$mvs = $this->mvs_follows();
		if ( null === $mvs || ! method_exists( $mvs, 'follow' ) || ! method_exists( $mvs, 'is_following' ) ) {
			return;
		}
		if ( $mvs->is_following( $follower_id, $following_id ) ) {
			return;
		}
		// try/finally so a throw can't leave the re-entrancy guard stuck true.
		$this->mirroring_follow = true;
		try {
			\BuddyNext\Feed\IntegrationActivity::as_mirror( static fn() => $mvs->follow( $follower_id, $following_id ) );
		} finally {
			$this->mirroring_follow = false;
		}
	}

	/**
	 * Mirror a BuddyNext unfollow into the WPMediaVerse follow graph.
	 *
	 * @param int $follower_id  User who unfollowed.
	 * @param int $following_id User being unfollowed.
	 * @return void
	 */
	public function mirror_bn_unfollow( int $follower_id, int $following_id ): void {
		if ( $this->mirroring_follow ) {
			return;
		}
		$mvs = $this->mvs_follows();
		if ( null === $mvs || ! method_exists( $mvs, 'unfollow' ) || ! method_exists( $mvs, 'is_following' ) ) {
			return;
		}
		if ( ! $mvs->is_following( $follower_id, $following_id ) ) {
			return;
		}
		// try/finally so a throw can't leave the re-entrancy guard stuck true.
		$this->mirroring_follow = true;
		try {
			\BuddyNext\Feed\IntegrationActivity::as_mirror( static fn() => $mvs->unfollow( $follower_id, $following_id ) );
		} finally {
			$this->mirroring_follow = false;
		}
	}

	/**
	 * The chat's "full inbox" link, and every MediaVerse link to a member's
	 * messages, opens BuddyNext Messages.
	 *
	 * Hooked on: mvs_messages_url.
	 *
	 * @param string $url MediaVerse's own messages URL.
	 * @return string
	 */
	public function chat_inbox_url( $url ): string {
		$messages = \BuddyNext\Core\PageRouter::messages_url();
		return '' !== $messages ? $messages : (string) $url;
	}

	/**
	 * No floating chat on BuddyNext's own Messages page, where the full inbox is
	 * open, or on the sign-in pages (connecting an app asks one question). Returning false also keeps the chat's files from loading.
	 *
	 * Hooked on: mvs_should_render_chat_panel.
	 *
	 * @param bool $should_render Whether MediaVerse would show the chat here.
	 * @return bool
	 */
	public function hide_chat_on_messages_page( $should_render ): bool {
		return ! in_array( (string) get_query_var( 'bn_hub', '' ), array( 'messages', 'auth' ), true ) && $should_render;
	}

	/**
	 * Enqueue the chat's companion script (assets/js/shell/mediaverse-chat.js) for
	 * logged-in visitors: it opens a conversation from the profile Message button
	 * where no chat panel is on the page, and keeps every Messages badge on the
	 * chat's live unread count.
	 *
	 * @return void
	 */
	public function enqueue_message_bridge(): void {
		if ( ! is_user_logged_in() ) {
			return;
		}

		$handle = 'bn-mvs-message-bridge';
		wp_enqueue_script( $handle, BUDDYNEXT_URL . 'assets/js/shell/mediaverse-chat.js', array( 'wp-i18n' ), BUDDYNEXT_VERSION, array( 'in_footer' => true ) );
		wp_set_script_translations( $handle, 'buddynext', BUDDYNEXT_DIR . 'languages' );
		wp_add_inline_script( $handle, 'window.bnMediaVerseChat = ' . wp_json_encode( array( 'messagesUrl' => \BuddyNext\Core\PageRouter::messages_url() ) ) . ';', 'before' );
	}

	/**
	 * Notify the media owner when their content is favourited.
	 *
	 * Only fires a notification on 'added' — not on 'removed' — to avoid
	 * spamming the owner when a user toggles the favourite off.
	 *
	 * Hooked on: mvs_favorite_toggled ($media_id, $user_id, $action). MVS's
	 * FavoriteService emits 'added'/'removed' (not 'add'/'remove').
	 *
	 * @param int    $media_id Media item ID.
	 * @param int    $user_id  User who toggled the favourite.
	 * @param string $action   'added' or 'removed'.
	 */
	public function on_favorite_toggled( int $media_id, int $user_id, string $action ): void {
		if ( 'added' !== $action ) {
			return;
		}

		// The id is a wp_mvs_media_index row, not a post, so get_post_field() returns 0.
		$repo     = MediaClient::repo();
		$owner_id = $repo ? (int) $repo->get( $media_id, 'post_author' ) : 0;
		if ( 0 === $owner_id || $owner_id === $user_id ) {
			return;
		}

		// NotificationService::create() refuses a sender hidden from the owner (a block either way included).
		// Once per person per item, for good: taking a favourite back and adding it
		// again must not ping the owner again. The rule post reactions follow.
		if ( \BuddyNext\Notifications\NotificationListener::reaction_already_notified( $owner_id, "mvs_fav_{$media_id}", $user_id ) ) {
			return;
		}

		( new NotificationService() )->create(
			array(
				'recipient_id' => $owner_id,
				'sender_id'    => $user_id,
				'type'         => 'bn.media_favorited',
				'object_type'  => self::BELL_MEDIA_TYPE,
				'object_id'    => $media_id,
				'group_key'    => "mvs_fav_{$media_id}",
				'data'         => array( 'media_id' => $media_id ),
			)
		);
	}

	/**
	 * Load the space behind a space drive, else null.
	 *
	 * The one gate every space-drive filter runs first. Returns null for user and
	 * site drives so those pass through untouched.
	 *
	 * It used to also require `mvs_documents_tab`, the space's Files-tab switch,
	 * and that conflated two different things. MediaVerse resolves BOTH documents
	 * and media through `mvs_document_drive_access` (PrivacyService::
	 * resolve_drive_for_user calls it), so gating access on the FILES tab meant a
	 * space with that tab off had no media drive either - and media is a separate
	 * element from files (owner directive, 2026-08-29). That is why space-scoped
	 * media privacy was unreachable on almost every space: the drive did not exist
	 * unless someone had switched on a tab about something else.
	 *
	 * The switch still governs what it is named for - whether the Files TAB is
	 * shown, in SpaceNav, and whether the drive is listed in
	 * space_drives_for_user(). It no longer decides who may write.
	 *
	 * @param string $drive_type Drive type.
	 * @param int    $drive_id   Drive id (space id).
	 * @return array<string,mixed>|null
	 */
	private static function drive_space( string $drive_type, int $drive_id ): ?array {
		if ( 'space' !== $drive_type || $drive_id <= 0 ) {
			return null;
		}
		$space = buddynext_service( 'spaces' )->get( $drive_id );
		return is_array( $space ) ? $space : null;
	}

	/**
	 * May the current viewer see this member's OWN document drive?
	 *
	 * The profile Files tab is self-only: MediaVerse renders only the viewer's
	 * own drive, and a stranger sees nothing anyway. So the drive is readable
	 * exactly when the viewer IS the owner — every deeper access decision (a
	 * private document inside it) still routes through MediaVerse's own gate on
	 * each REST call.
	 *
	 * @param int $owner_id The profile owner.
	 * @return bool
	 */
	private static function user_drive_ok( int $owner_id ): bool {
		return $owner_id > 0 && get_current_user_id() === $owner_id;
	}

	/**
	 * Whether a viewer may SHARE (grant access to) documents on a space drive.
	 *
	 * Sharing is a WRITE authority: only a space owner or moderator may grant
	 * access to a space document — a plain member reads the shared drive but does
	 * not hand its files to others. This is the same write authority MediaVerse
	 * now enforces server-side (can_grant() resolves the viewer's level through
	 * the mvs_document_drive_access bridge answered by space_drive_access(), where
	 * owner => own and moderator => write). Kept as one named rule so the Share
	 * control and the server never disagree about who may share.
	 *
	 * @param int $space_id Space id.
	 * @param int $user_id  Viewer.
	 * @return bool
	 */
	public static function space_drive_can_share( int $space_id, int $user_id ): bool {
		if ( $space_id <= 0 || $user_id <= 0 ) {
			return false;
		}

		return buddynext_service( 'privacy' )->runs_space( $user_id, $space_id );
	}

	/**
	 * Answer MVS: access level for a space document drive — none|read|write|own.
	 *
	 * A level, not a bool, is the whole point: a member reads the shared drive,
	 * a moderator writes to it, the owner owns it. A non-member reads only when
	 * the space's content is open to them (public), otherwise none — which the
	 * visibility filter then splits into 403 (private) vs 404 (secret).
	 *
	 * @param string $level      MVS default ('none').
	 * @param string $drive_type Drive type.
	 * @param int    $drive_id   Space id.
	 * @param int    $user_id    Viewer.
	 * @return string
	 */
	public function space_drive_access( string $level, string $drive_type, int $drive_id, int $user_id ): string {
		$space = self::drive_space( $drive_type, $drive_id );
		if ( null === $space ) {
			return $level;
		}
		$role = buddynext_service( 'space_members' )->get_role( $drive_id, $user_id );
		// A member whose plan ended stays on the roster, but the Space's content is closed to them (as in SpacePostGuard).
		if ( 'member' === $role && ! SpaceVisibility::can_view_content( $space, $user_id ) ) {
			return 'none';
		}
		if ( null !== $role ) {
			// A member's level follows the Space's own rule for putting something in
			// it: the same one that gates a post. In a Space where only the owner
			// posts, or one that is archived, the drive is read-only for members
			// (and for the owner too when archived); it was `write` for any member.
			if ( ! SpacePostGuard::can_contribute( $drive_id, $user_id ) ) {
				return 'read';
			}
			if ( 'owner' === $role ) {
				return 'own';
			}
			// `write` is contribution, not control. MediaVerse's own docblock says a
			// yes/no "cannot express 'may contribute but does not own', which is
			// what a Space member is"; editing or deleting an individual item is a
			// per-item decision it makes separately (PermissionService::permission_for).
			return 'write';
		}
		return SpaceVisibility::can_view_content( $space, $user_id ) ? 'read' : 'none';
	}

	/**
	 * Answer MediaVerse: may this member moderate a space's linked files?
	 *
	 * True for the space's owner or a moderator, and for a site admin. False for
	 * a plain member (they may add files and remove their OWN links, but not
	 * another member's). Fail-closed: a non-space drive, an unknown space, or a
	 * signed-out viewer all resolve to false.
	 *
	 * @param bool $can      Incoming default (false).
	 * @param int  $space_id Space id (the space drive's id).
	 * @param int  $user_id  Viewer.
	 * @return bool
	 */
	public function space_files_can_moderate( $can, $space_id, $user_id ): bool {
		$space_id = (int) $space_id;
		$user_id  = (int) $user_id;

		if ( $space_id <= 0 || $user_id <= 0 ) {
			return (bool) $can;
		}

		if ( null === self::drive_space( 'space', $space_id ) ) {
			return (bool) $can;
		}

		if ( user_can( $user_id, 'manage_options' ) ) {
			return true;
		}

		return buddynext_service( 'privacy' )->runs_space( $user_id, $space_id );
	}

	/**
	 * Answer MVS: which drive does this upload belong on.
	 *
	 * Read from an EXPLICIT `space_id` on the write args rather than inferred from
	 * the surface the composer was opened on (owner decision, 2026-08-29). Inferring
	 * guesses when a member has several surfaces open, and this decides where a
	 * member's file is filed - a guess there is a privacy decision made by accident.
	 *
	 * Answering wrongly cannot leak: MediaVerse re-checks
	 * `mvs_document_drive_access` on whatever we return and admits it only at
	 * `write`/`own` (PrivacyService::resolve_drive_for_user), so a bridge cannot
	 * file a member's media into a space that member may not contribute to. The
	 * guard rail was in place before this handler was.
	 *
	 * @since 1.1.6
	 *
	 * @param array<int,mixed>     $drive   MVS default, array( 'user', 0 ).
	 * @param int                  $user_id Member doing the write.
	 * @param array<string, mixed> $args    Write args as passed to UploadService.
	 * @return array{0:string,1:int}
	 */
	public function space_media_drive( $drive, $user_id, $args ): array {
		unset( $user_id );

		$space_id = (int) ( is_array( $args ) ? ( $args['space_id'] ?? 0 ) : 0 );

		if ( $space_id <= 0 ) {
			// Not a space upload - hand back MediaVerse's default untouched rather
			// than substituting our own idea of a personal drive.
			return is_array( $drive ) ? $drive : array( 'user', 0 );
		}

		return array( 'space', $space_id );
	}

	/**
	 * Answer MVS: may this viewer be told the space drive EXISTS.
	 *
	 * Only consulted once access is 'none'. A secret space is invisible (false ->
	 * 404: its existence is the secret); a private/public space is visible (true
	 * -> 403: it exists, contents are not yours). Straight from can_view_space(),
	 * so MVS can never contradict the directory the member is standing on.
	 *
	 * @param bool   $visible    MVS default (false for space).
	 * @param string $drive_type Drive type.
	 * @param int    $drive_id   Space id.
	 * @param int    $user_id    Viewer.
	 * @return bool
	 */
	public function space_drive_visible( bool $visible, string $drive_type, int $drive_id, int $user_id ): bool {
		$space = self::drive_space( $drive_type, $drive_id );
		if ( null === $space ) {
			return $visible;
		}
		return SpaceVisibility::can_view_space( $space, $user_id );
	}

	/**
	 * Answer MVS: which space drives to list for this viewer (drive picker).
	 *
	 * The drive-enabled spaces the viewer is an active member of. Access + label
	 * for each are resolved by the other two filters, so this only names them.
	 *
	 * @param array<int,array<string,mixed>> $drives  MVS's list so far.
	 * @param int                            $user_id Viewer.
	 * @return array<int,array<string,mixed>>
	 */
	public function space_drives_for_user( array $drives, int $user_id ): array {
		if ( $user_id <= 0 ) {
			return $drives;
		}
		foreach ( (array) buddynext_service( 'space_members' )->spaces_for_user( $user_id ) as $space_id ) {
			$space_id = (int) $space_id;
			if ( $space_id > 0 && (bool) buddynext_get_space_field( $space_id, 'mvs_documents_tab' ) ) {
				$drives[] = array(
					'type' => 'space',
					'id'   => $space_id,
				);
			}
		}
		return $drives;
	}

	/**
	 * Answer MVS: a human label for a space drive — the space name.
	 *
	 * @param string $label      MVS default ('').
	 * @param string $drive_type Drive type.
	 * @param int    $drive_id   Space id.
	 * @return string
	 */
	public function space_drive_label( string $label, string $drive_type, int $drive_id ): string {
		if ( 'space' !== $drive_type ) {
			return $label;
		}
		$space = buddynext_service( 'spaces' )->get( $drive_id );
		return is_array( $space ) && ! empty( $space['name'] ) ? (string) $space['name'] : $label;
	}

	/**
	 * Is WPMediaVerse Pro's document drive present on this site.
	 *
	 * The sanctioned bridge guard: bail on the partner's own bootstrap symbol
	 * (the frozen DriveContract) rather than reading an MVS option across the
	 * boundary. Gates the space Files tab, its settings toggle, and the render.
	 *
	 * @return bool
	 */
	public static function documents_available(): bool {
		return class_exists( '\\WPMediaVersePro\\Documents\\DriveContract' );
	}

	/**
	 * The image/video/audio upload ceiling the composer and Media tab should offer,
	 * in bytes — read from MVS's OWN configured setting (never a BuddyNext
	 * constant), the exact source `UploadService` itself enforces, so the client
	 * can never advertise a size the server will refuse.
	 *
	 * Clamped to `wp_max_upload_size()`: MVS's own setting can be raised past the
	 * server's real `upload_max_filesize`/`post_max_size` ceiling (its admin field
	 * warns the owner but does not stop them), and offering that unclamped number
	 * here would let a member start a doomed upload that only fails once the whole
	 * file has already gone over the wire. The lower of the two numbers is always
	 * the one that will actually succeed.
	 *
	 * `buddynext_media_max_bytes` is the one extension seam — for a site that
	 * wants a stricter client-side cap than either number. There is no BuddyNext
	 * admin setting for this: one number, one place it is configured (MVS's own
	 * Settings > Max Upload Size), same rule as `document_composer_config()`.
	 *
	 * @param int $user_id Uploading member. 0 = current user.
	 * @return int Bytes.
	 */
	public static function media_max_bytes( int $user_id = 0 ): int {
		$server_ceiling = wp_max_upload_size();
		// An older MediaVerse has the class but not this method; calling it
		// unguarded fataled the composer (and so the whole feed).
		$mvs_max    = array( '\\WPMediaVerse\\Core\\SettingsHelper', 'get_max_upload_size' );
		$configured = is_callable( $mvs_max )
			? (int) call_user_func( $mvs_max, $user_id )
			: $server_ceiling;

		/**
		 * Filters the media upload ceiling BuddyNext's composer and Media tab offer.
		 *
		 * @param int $max_bytes The lower of MVS's configured max and the server ceiling.
		 * @param int $user_id   Uploading member.
		 */
		return (int) apply_filters( 'buddynext_media_max_bytes', min( $configured, $server_ceiling ), $user_id );
	}

	/**
	 * The same ceiling in whole MB, for the upload contexts (composer, Media tab,
	 * album picker). Rounded DOWN: rounding up would let the client accept a file
	 * the server then refuses after the whole upload.
	 *
	 * @param int $user_id Uploading member. 0 = current user.
	 * @return int Megabytes.
	 */
	public static function media_max_mb( int $user_id = 0 ): int {
		return (int) floor( self::media_max_bytes( $user_id ) / MB_IN_BYTES );
	}

	/**
	 * The document-attach config the composer needs, read from MVS's OWN app
	 * config (never BuddyNext constants) so the composer can never advertise a
	 * type or size the server will refuse — the exact mismatch that burned the
	 * app once with anonymous links. `enabled` is per-user (the account's
	 * document capability), so an account without a library gets no control at
	 * all rather than an offer-then-refuse.
	 *
	 * Attaching a document is a WRITE, so the control is also gated on MVS's
	 * `writable` flag: on a read-only (unlicensed) site reads keep working but
	 * writes 403 with `mvs_documents_read_only`, so the composer must hide the
	 * attach control rather than offer it and eat the refusal. `writable` is a
	 * newer MVS field — when absent (older MVS) the site is treated as writable,
	 * so this never hides the control on a version that predates the flag.
	 *
	 * `types` is MVS's own list of accepted kinds (pdf, word, csv ...), for a line
	 * a person can read: the `accept` MIME list only steers the file picker, and
	 * "All files" or a drop goes straight past it.
	 *
	 * @return array{enabled:bool,accept:string,max_size:int,types:string[]}
	 */
	public static function document_composer_config(): array {
		$off  = array(
			'enabled'  => false,
			'accept'   => '',
			'max_size' => 0,
			'types'    => array(),
		);
		$docs = self::documents_config();
		if ( empty( $docs['enabled'] ) ) {
			return $off;
		}
		// Read-only site (unlicensed): reads work, writes 403. Hide the attach
		// control up front. Absent on older MVS = writable (no regression there).
		if ( array_key_exists( 'writable', $docs ) && empty( $docs['writable'] ) ) {
			return $off;
		}
		$mimes = isset( $docs['allowed_mimes'] ) && is_array( $docs['allowed_mimes'] ) ? $docs['allowed_mimes'] : array();
		return array(
			'enabled'  => true,
			'accept'   => implode( ',', array_map( 'sanitize_text_field', $mimes ) ),
			'max_size' => isset( $docs['max_size'] ) ? (int) $docs['max_size'] : 0,
			'types'    => isset( $docs['allowed_types'] ) && is_array( $docs['allowed_types'] ) ? array_map( 'sanitize_key', $docs['allowed_types'] ) : array(),
		);
	}

	/**
	 * May the current viewer make document WRITES right now.
	 *
	 * MVS's `documents.writable` (per-user `DocumentLicense::can_write()`): false
	 * on a read-only (unlicensed) site, where reads work but writes 403. Gates
	 * the composer attach control and the single-document Share control, so a
	 * read-only member is never offered a write that would be refused. `writable`
	 * is a newer MVS field — absent (older MVS) is treated as writable.
	 *
	 * @return bool
	 */
	public static function documents_writable(): bool {
		$docs = self::documents_config();
		if ( empty( $docs['enabled'] ) ) {
			return false;
		}
		return ! array_key_exists( 'writable', $docs ) || ! empty( $docs['writable'] );
	}

	/**
	 * May a share link be created for a document right now.
	 *
	 * MVS's `documents.anonymous_links` (AppConfig::anonymous_links_allowed()):
	 * off by default, and off on a private community. MediaVerse publishes it so
	 * a share sheet hides "Create share link" instead of offering it and taking
	 * the `mvs_link_sharing_disabled` 403. Absent (older MVS) reads as off, the
	 * same as MediaVerse's own default.
	 *
	 * @return bool
	 */
	public static function document_links_allowed(): bool {
		$docs = self::documents_config();
		return ! empty( $docs['enabled'] ) && ! empty( $docs['anonymous_links'] );
	}

	/**
	 * MediaVerse's `documents` app config for the current viewer (it carries
	 * per-user fields such as `writable`). Empty when the document engine is
	 * unavailable or the config cannot be read.
	 *
	 * @return array<string, mixed>
	 */
	private static function documents_config(): array {
		if ( ! self::documents_available() ) {
			return array();
		}
		// The config cannot change inside one request, and the composer plus a file
		// page ask for it 2-3 times. Memoise per viewer for the request.
		$uid = get_current_user_id();
		if ( isset( self::$documents_config_memo[ $uid ] ) ) {
			return self::$documents_config_memo[ $uid ];
		}
		// MediaVerse publishes the `documents` block on its own `mvs_app_config`
		// filter, so ask that filter alone: the same block MV builds for
		// /mvs/v1/app/config, without dispatching the REST route and building the
		// rest of the app config (auth, legal, branding), which cost ~15 queries
		// a Home render for a slice nobody here reads.
		$data = (array) apply_filters( 'mvs_app_config', array() );
		if ( ! isset( $data['documents'] ) ) {
			// An MV that publishes the block elsewhere: fall back to the full route.
			$res  = rest_do_request( new \WP_REST_Request( 'GET', '/mvs/v1/app/config' ) );
			$data = $res->is_error() ? array() : (array) $res->get_data();
		}
		self::$documents_config_memo[ $uid ] = isset( $data['documents'] ) && is_array( $data['documents'] ) ? $data['documents'] : array();
		return self::$documents_config_memo[ $uid ];
	}

	/**
	 * The space document-drive view for the Files tab, as plain data.
	 *
	 * BuddyNext owns the space Files UI (MediaVerse ships none — see
	 * docs/architecture/pro/BUDDYNEXT-DRIVE-BRIDGE.md §6). Rather than read MVS
	 * tables, we ask MVS's OWN REST internally for this drive + folder, so every
	 * access decision still routes back through our four drive filters — the two
	 * plugins can never disagree about who may see what. Returns null when the
	 * drive is unavailable or the viewer may not see it (MVS answered 403/404),
	 * so the caller renders nothing rather than an empty shell.
	 *
	 * Folders and documents paginate independently (a drive can carry thousands
	 * of either), so a level with 500 folders is never silently truncated.
	 *
	 * @param int $space_id    Space id (the drive).
	 * @param int $folder      Folder to list (0 = drive root).
	 * @param int $page        1-based document page.
	 * @param int $folder_page 1-based folder page.
	 * @return array{folders:array<int,array<string,mixed>>,documents:array<int,array<string,mixed>>,breadcrumbs:array<int,array{id:int,name:string}>,total:int,pages:int,page:int,folder:int,folder_total:int,folder_pages:int,folder_page:int,can_write:bool}|null
	 */
	public static function space_drive_view( int $space_id, int $folder = 0, int $page = 1, int $folder_page = 1 ): ?array {
		if ( ! self::documents_available() || null === self::drive_space( 'space', $space_id ) ) {
			return null;
		}
		return self::drive_view_core( 'space', $space_id, $folder, $page, $folder_page );
	}

	/**
	 * The member's OWN document drive, as plain data — the profile Files tab.
	 *
	 * Same BuddyNext-native rendering as the space drive, pointed at the user
	 * drive (`user:N`). Self-only: the profile Files tab shows only the owner
	 * their own drive (MediaVerse cannot render an arbitrary member's drive, and
	 * a stranger sees nothing), so the caller passes the profile owner id and
	 * this refuses unless the viewer IS that owner.
	 *
	 * @param int $owner_id    The profile owner (must equal the viewer).
	 * @param int $folder      Folder to list (0 = drive root).
	 * @param int $page        1-based document page.
	 * @param int $folder_page 1-based folder page.
	 * @return array{folders:array<int,array<string,mixed>>,documents:array<int,array<string,mixed>>,breadcrumbs:array<int,array{id:int,name:string}>,total:int,pages:int,page:int,folder:int,folder_total:int,folder_pages:int,folder_page:int,can_write:bool}|null
	 */
	public static function user_drive_view( int $owner_id, int $folder = 0, int $page = 1, int $folder_page = 1 ): ?array {
		if ( ! self::documents_available() || ! self::user_drive_ok( $owner_id ) ) {
			return null;
		}
		return self::drive_view_core( 'user', $owner_id, $folder, $page, $folder_page );
	}

	/**
	 * Shared fetch+shape for one folder page of a drive, either kind.
	 *
	 * The caller has already decided the viewer may see this drive (space tab
	 * enabled, or user drive is the viewer's own); this asks MediaVerse's REST
	 * for the folder + document page and shapes it for the Files templates. Both
	 * paginate independently (a drive can carry thousands of either), so a level
	 * with 500 folders is never silently truncated.
	 *
	 * @param string $drive_type  'space' or 'user'.
	 * @param int    $drive_id    Drive id (space id or owner id).
	 * @param int    $folder      Folder to list (0 = drive root).
	 * @param int    $page        1-based document page.
	 * @param int    $folder_page 1-based folder page.
	 * @return array<string,mixed>|null
	 */
	private static function drive_view_core( string $drive_type, int $drive_id, int $folder, int $page, int $folder_page ): ?array {
		$drive       = $drive_type . ':' . $drive_id;
		$page        = max( 1, $page );
		$folder_page = max( 1, $folder_page );

		$folders_req = new \WP_REST_Request( 'GET', '/mvs-pro/v1/folders' );
		$folders_req->set_query_params(
			array(
				'drive'    => $drive,
				'parent'   => $folder,
				'orderby'  => 'name',
				'order'    => 'ASC',
				'per_page' => 50,
				'page'     => $folder_page,
			)
		);
		$folders_res = rest_do_request( $folders_req );
		if ( $folders_res->is_error() ) {
			// 403/404 from the drive filters: the viewer may not see this drive.
			return null;
		}

		$docs_req = new \WP_REST_Request( 'GET', '/mvs-pro/v1/documents' );
		$docs_req->set_query_params(
			array(
				'drive'    => $drive,
				'folder'   => $folder,
				'per_page' => 50,
				'page'     => $page,
			)
		);
		$docs_res = rest_do_request( $docs_req );
		if ( $docs_res->is_error() ) {
			return null;
		}

		$folders     = self::with_folder_counts( (array) $folders_res->get_data() );
		$documents   = (array) $docs_res->get_data();
		$doc_headers = $docs_res->get_headers();
		$fol_headers = $folders_res->get_headers();

		// Mark which documents are LINKED into this space rather than living here.
		// A space drive lists both its own files (home drive = this space) and
		// files linked in from elsewhere (mvs_media_spaces). The Files tab removes
		// them differently — a native file re-homes to its owner's drive, a linked
		// file just loses the link — so the row needs to know which it is. The REST
		// item already carries its home drive, so this costs no query.
		if ( 'space' === $drive_type ) {
			$documents = self::flag_linked_documents( $documents, $drive_id );
		}

		// The current viewer's write level on this drive. The Files tab is a
		// browse/download view, not an uploader — contribution arrives through the
		// activity composer — so this decides whether the empty state TELLS them
		// how to add a file, not whether an upload control renders.
		//
		// ASK MEDIAVERSE FOR THE LEVEL — do not re-derive it. `mvs_document_drive_access`
		// is the LAST rung of MediaVerse's ladder, not the ladder:
		// PermissionService::drive_access() resolves (1) the site-wide drive-admin
		// capability -> `own`, (2) your own personal drive -> `own`, and only then
		// (3) the filter, whose answer it also validates against the frozen level
		// set and memoises. Calling the filter directly skipped 1 and 2, so a
		// drive admin AND a member looking at their own drive both resolved to
		// `none` — the profile Files tab published can_write = false to the
		// drive's own owner. Re-deriving a permission the owner already computes
		// is how the two diverge; ask, and every rung it grows later applies here
		// for free.
		//
		// Documents are a Pro surface, so the ladder is only there when Pro is.
		// The fallback covers the rung that is ours to know without it: a personal
		// drive belongs to its owner.
		$viewer = get_current_user_id();
		if ( class_exists( '\\WPMediaVersePro\\Documents\\PermissionService' ) ) {
			$access = ( new \WPMediaVersePro\Documents\PermissionService() )->drive_access( $drive_type, $drive_id, $viewer );
		} elseif ( 'user' === $drive_type ) {
			$access = ( $viewer > 0 && $viewer === $drive_id ) ? 'own' : 'none';
		} else {
			$access = apply_filters( 'mvs_document_drive_access', 'none', $drive_type, $drive_id, $viewer );
		}

		return array(
			'folders'           => $folders,
			'documents'         => $documents,
			'breadcrumbs'       => self::drive_breadcrumbs( $folder ),
			'total'             => isset( $doc_headers['X-WP-Total'] ) ? (int) $doc_headers['X-WP-Total'] : count( $documents ),
			'pages'             => isset( $doc_headers['X-WP-TotalPages'] ) ? (int) $doc_headers['X-WP-TotalPages'] : 1,
			'page'              => $page,
			'folder'            => $folder,
			'folder_total'      => isset( $fol_headers['X-WP-Total'] ) ? (int) $fol_headers['X-WP-Total'] : count( $folders ),
			'folder_pages'      => isset( $fol_headers['X-WP-TotalPages'] ) ? (int) $fol_headers['X-WP-TotalPages'] : 1,
			'folder_page'       => $folder_page,
			'can_write'         => in_array( $access, array( 'write', 'own' ), true ),
			// MediaVerse's own answer to "may this viewer create a folder here"
			// (2.6.0+); null on an older MediaVerse that does not send it.
			'can_create_folder' => isset( $fol_headers['X-MVS-Can-Create-Folder'] ) ? '1' === (string) $fol_headers['X-MVS-Can-Create-Folder'] : null,
		);
	}

	/**
	 * Add each folder row's direct `file_count` / `folder_count`: two GROUP BY
	 * queries per page (MediaVerse's own batched counters), never one per row.
	 * The Delete confirm names what moves to the trash with the folder.
	 *
	 * @param array<int,array<string,mixed>> $folders Folder rows from /mvs-pro/v1/folders.
	 * @return array<int,array<string,mixed>>
	 */
	private static function with_folder_counts( array $folders ): array {
		$ids = array_filter( array_map( static fn( $f ): int => (int) ( $f['id'] ?? 0 ), $folders ) );
		if ( ! $ids || ! class_exists( '\\WPMediaVersePro\\Documents\\FolderService' ) || ! class_exists( '\\WPMediaVerse\\Core\\Plugin' ) ) {
			return $folders;
		}
		$files = (array) \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->count_documents_in_folders( $ids );
		$subs  = (array) ( new \WPMediaVersePro\Documents\FolderService() )->count_children_in( $ids );
		foreach ( $folders as &$f ) {
			$fid               = (int) ( $f['id'] ?? 0 );
			$f['file_count']   = (int) ( $files[ $fid ] ?? 0 );
			$f['folder_count'] = (int) ( $subs[ $fid ] ?? 0 );
		}
		unset( $f );
		return $folders;
	}

	/**
	 * A drive's trashed folders (the restorable subtree roots), newest first.
	 *
	 * @param string $drive_type 'space' or 'user'.
	 * @param int    $drive_id   Drive id.
	 * @param int    $page       1-based page.
	 * @return array{items: array<int,array<string,mixed>>, page: int, pages: int}|null Null when the viewer may not see the drive.
	 */
	public static function drive_trash( string $drive_type, int $drive_id, int $page = 1 ): ?array {
		if ( ! self::documents_available() ) {
			return null;
		}
		$req = new \WP_REST_Request( 'GET', '/mvs-pro/v1/folders' );
		$req->set_query_params(
			array(
				'drive'    => $drive_type . ':' . $drive_id,
				'status'   => 'trashed',
				'per_page' => 50,
				'page'     => max( 1, $page ),
			)
		);
		$res = rest_do_request( $req );
		if ( $res->is_error() ) {
			return null;
		}
		$headers = $res->get_headers();
		return array(
			'items' => (array) $res->get_data(),
			'page'  => max( 1, $page ),
			'pages' => isset( $headers['X-WP-TotalPages'] ) ? (int) $headers['X-WP-TotalPages'] : 1,
		);
	}

	/**
	 * A drive's trashed FILES (documents), for the Files Trash view.
	 *
	 * The twin of drive_trash() for documents. WPMediaVerse Pro already keeps the
	 * trash (DELETE /documents/{id} trashes; POST /documents/{id}/restore brings it
	 * back) and lists only the files this viewer may restore, so BuddyNext only
	 * renders its answer.
	 *
	 * @param string $drive_type 'user' | 'space'.
	 * @param int    $drive_id   Drive owner (user id or space id).
	 * @param int    $page       1-based page.
	 * @return array{items:array<int,array<string,mixed>>,page:int,pages:int}|null Null when documents are unavailable.
	 */
	public static function drive_trashed_documents( string $drive_type, int $drive_id, int $page = 1 ): ?array {
		if ( ! self::documents_available() ) {
			return null;
		}
		$req = new \WP_REST_Request( 'GET', '/mvs-pro/v1/documents' );
		$req->set_query_params(
			array(
				'drive'    => $drive_type . ':' . $drive_id,
				'status'   => 'trash',
				'per_page' => 50,
				'page'     => max( 1, $page ),
			)
		);
		$res = rest_do_request( $req );
		if ( $res->is_error() ) {
			return null;
		}
		$headers = $res->get_headers();
		return array(
			'items' => (array) $res->get_data(),
			'page'  => max( 1, $page ),
			'pages' => isset( $headers['X-WP-TotalPages'] ) ? (int) $headers['X-WP-TotalPages'] : 1,
		);
	}

	/**
	 * Flag which listed documents are LINKED into a space rather than living there.
	 *
	 * A file whose home drive is NOT this space (its `drive` is a user drive, or a
	 * different space) got here through mvs_media_spaces, so the Files tab removes
	 * it by dropping the link, not by re-homing. The REST item carries its home
	 * drive as `drive => { type, id }`, so this costs no query. Shared by the
	 * browse and search paths so both mark rows the same way.
	 *
	 * @param array<int,array<string,mixed>> $documents REST document items.
	 * @param int                            $space_id  The space drive being listed.
	 * @return array<int,array<string,mixed>> The same items, each with `is_linked`.
	 */
	private static function flag_linked_documents( array $documents, int $space_id ): array {
		foreach ( $documents as $i => $doc ) {
			$drive     = isset( $doc['drive'] ) && is_array( $doc['drive'] ) ? $doc['drive'] : array();
			$home_type = isset( $drive['type'] ) ? (string) $drive['type'] : '';
			$home_id   = isset( $drive['id'] ) ? (int) $drive['id'] : 0;

			$documents[ $i ]['is_linked'] = ! ( 'space' === $home_type && $home_id === $space_id );
		}

		return $documents;
	}

	/**
	 * One document from a space drive, for the single-file view.
	 *
	 * Asks MVS's REST for the document (so its privacy gate + our drive filters
	 * both run) and then confirms the row actually belongs to THIS space drive —
	 * without that check a `?bn_doc=` on the Files tab would render any document
	 * the viewer can read, from any drive. Returns null on refusal or a
	 * cross-drive id, so the caller shows "file not found" rather than another
	 * space's file under this space's tab.
	 *
	 * @param int $space_id Space id (the drive this view belongs to).
	 * @param int $doc_id   Document id.
	 * @return array<string,mixed>|null
	 */
	public static function space_drive_document( int $space_id, int $doc_id ): ?array {
		if ( ! self::documents_available() || $doc_id <= 0 || null === self::drive_space( 'space', $space_id ) ) {
			return null;
		}
		return self::drive_document_core( 'space', $space_id, $doc_id );
	}

	/**
	 * One document from the member's OWN drive, for the profile single-file view.
	 *
	 * Self-only, same as {@see user_drive_view()}; confirms the document really
	 * lives in this owner's user drive so a `?bn_doc=` cannot render a document
	 * from another drive under the profile Files tab.
	 *
	 * @param int $owner_id The profile owner (must equal the viewer).
	 * @param int $doc_id   Document id.
	 * @return array<string,mixed>|null
	 */
	public static function user_drive_document( int $owner_id, int $doc_id ): ?array {
		if ( ! self::documents_available() || $doc_id <= 0 || ! self::user_drive_ok( $owner_id ) ) {
			return null;
		}
		return self::drive_document_core( 'user', $owner_id, $doc_id );
	}

	/**
	 * Shared fetch+scope-check for one document of either drive kind.
	 *
	 * Asks MediaVerse's REST for the document (so its privacy gate + our drive
	 * filters both run) and then confirms the row belongs to THIS drive — without
	 * that check a `?bn_doc=` would render any document the viewer can read, from
	 * any drive. Null on refusal or a cross-drive id.
	 *
	 * @param string $drive_type 'space' or 'user'.
	 * @param int    $drive_id   Drive id (space id or owner id).
	 * @param int    $doc_id     Document id.
	 * @return array<string,mixed>|null
	 */
	private static function drive_document_core( string $drive_type, int $drive_id, int $doc_id ): ?array {
		$req = new \WP_REST_Request( 'GET', '/mvs-pro/v1/documents/' . $doc_id );
		$res = rest_do_request( $req );
		if ( $res->is_error() ) {
			return null;
		}
		$doc   = (array) $res->get_data();
		$drive = isset( $doc['drive'] ) && is_array( $doc['drive'] ) ? $doc['drive'] : array();
		$home  = ( $drive['type'] ?? '' ) === $drive_type && (int) ( $drive['id'] ?? 0 ) === $drive_id;
		// A file LINKED into a space (Link a file, or shared in a space post)
		// belongs to its Files too: the list shows it, so its page must open.
		if ( ! $home && ! ( 'space' === $drive_type && self::linked_to_space( $doc_id, $drive_id ) ) ) {
			return null;
		}
		return $doc;
	}

	/**
	 * Whether a document is linked into a space from another drive.
	 *
	 * Asked of MediaVerse's own link repository (spaces_for_media), which owns the
	 * link table.
	 *
	 * @param int $doc_id   Document id.
	 * @param int $space_id Space id.
	 * @return bool
	 */
	private static function linked_to_space( int $doc_id, int $space_id ): bool {
		$links = MediaClient::space_links();
		if ( ! is_object( $links ) || ! method_exists( $links, 'spaces_for_media' ) ) {
			return false;
		}

		return in_array( $space_id, array_map( 'intval', (array) $links->spaces_for_media( $doc_id ) ), true );
	}

	/**
	 * Search one space drive's documents for the Files tab.
	 *
	 * Delegates to MVS's search REST scoped to this drive (`drive=space:N`), so
	 * the index, relevance and per-row privacy are all MVS's — BuddyNext only
	 * asks the question and lays out the answer. `ready` is false while the
	 * search index is still building, which the UI shows as "preparing" rather
	 * than a false "no results".
	 *
	 * @param int    $space_id Space id (the drive).
	 * @param string $query    Search phrase.
	 * @param int    $page     1-based page.
	 * @return array{items:array<int,array<string,mixed>>,total:int,pages:int,page:int,query:string,ready:bool}|null
	 */
	public static function space_drive_search( int $space_id, string $query, int $page = 1 ): ?array {
		if ( ! self::documents_available() || null === self::drive_space( 'space', $space_id ) ) {
			return null;
		}
		return self::drive_search_core( 'space', $space_id, $query, $page );
	}

	/**
	 * Search the member's OWN drive for the profile Files tab. Self-only.
	 *
	 * @param int    $owner_id The profile owner (must equal the viewer).
	 * @param string $query    Search phrase.
	 * @param int    $page     1-based page.
	 * @return array{items:array<int,array<string,mixed>>,total:int,pages:int,page:int,query:string,ready:bool}|null
	 */
	public static function user_drive_search( int $owner_id, string $query, int $page = 1 ): ?array {
		if ( ! self::documents_available() || ! self::user_drive_ok( $owner_id ) ) {
			return null;
		}
		return self::drive_search_core( 'user', $owner_id, $query, $page );
	}

	/**
	 * Shared drive-scoped search for either drive kind.
	 *
	 * @param string $drive_type 'space' or 'user'.
	 * @param int    $drive_id   Drive id (space id or owner id).
	 * @param string $query      Search phrase.
	 * @param int    $page       1-based page.
	 * @return array{items:array<int,array<string,mixed>>,total:int,pages:int,page:int,query:string,ready:bool}|null
	 */
	private static function drive_search_core( string $drive_type, int $drive_id, string $query, int $page = 1 ): ?array {
		$page = max( 1, $page );
		$req  = new \WP_REST_Request( 'GET', '/mvs-pro/v1/documents/search' );
		$req->set_query_params(
			array(
				'q'        => $query,
				'drive'    => $drive_type . ':' . $drive_id,
				'page'     => $page,
				'per_page' => 50,
			)
		);
		$res = rest_do_request( $req );
		if ( $res->is_error() ) {
			return null;
		}
		$data  = (array) $res->get_data();
		$index = isset( $data['index'] ) && is_array( $data['index'] ) ? $data['index'] : array();
		$items = isset( $data['items'] ) && is_array( $data['items'] ) ? $data['items'] : array();
		// Search covers files LINKED into a space too (SearchService unions them),
		// so mark them the same way the browse listing does — the row's Remove and
		// badge depend on it.
		if ( 'space' === $drive_type ) {
			$items = self::flag_linked_documents( $items, $drive_id );
		}
		return array(
			'items' => $items,
			'total' => isset( $data['total'] ) ? (int) $data['total'] : 0,
			'pages' => isset( $data['pages'] ) ? max( 1, (int) $data['pages'] ) : 1,
			'page'  => $page,
			'query' => (string) $query,
			'ready' => ! empty( $index['ready'] ),
		);
	}

	/**
	 * Validate + prepare a composer document attachment for a post.
	 *
	 * Called at post-create time (as the poster): confirms the poster can
	 * actually see the document they claim to attach — otherwise a crafted
	 * `document_id` could smuggle someone else's document into a post, and every
	 * viewer who CAN see it would then read its title in the feed. Returns the
	 * link_meta to persist (just the id — never a title snapshot), or null to
	 * refuse the attachment.
	 *
	 * @param int $doc_id Document id from the composer.
	 * @return array{doc_id:int}|null
	 */
	public static function resolve_document_for_post( int $doc_id ): ?array {
		if ( $doc_id <= 0 || ! self::documents_available() ) {
			return null;
		}
		$req = new \WP_REST_Request( 'GET', '/mvs-pro/v1/documents/' . $doc_id );
		$res = rest_do_request( $req );
		if ( $res->is_error() ) {
			return null;
		}
		return array( 'doc_id' => $doc_id );
	}

	/**
	 * Per-request memo of documents fetched as a viewer, keyed 'viewer:doc_id'.
	 *
	 * @var array
	 */
	private static array $document_memo = array();

	/**
	 * Fetch one document AS THE CURRENT VIEWER, request-cached.
	 *
	 * The whole privacy model of the document card: the feed stores only the id,
	 * and every render asks MVS "may THIS viewer see it" — so a document that is
	 * private, trashed, or gone answers with an error and its title never
	 * reaches a feed the viewer should not see it in. Cached per (viewer, id) so
	 * the same document rendered twice on a page is one request, not two.
	 *
	 * @param int $doc_id Document id.
	 * @return array<string,mixed>|null The document, or null when the viewer may not see it.
	 */
	private static function fetch_document_as_viewer( int $doc_id ): ?array {
		$key = get_current_user_id() . ':' . $doc_id;
		if ( array_key_exists( $key, self::$document_memo ) ) {
			return self::$document_memo[ $key ];
		}
		if ( $doc_id <= 0 || ! self::documents_available() ) {
			return null;
		}
		$req = new \WP_REST_Request( 'GET', '/mvs-pro/v1/documents/' . $doc_id );
		$res = rest_do_request( $req );
		$doc = $res->is_error() ? null : (array) $res->get_data();

		self::$document_memo[ $key ] = $doc;
		return $doc;
	}

	/**
	 * Render a composer document post as a link-out card — per viewer.
	 *
	 * Hooked on `buddynext_render_post_body_document`. Reads only the stored
	 * document id, asks MVS whether THIS viewer may see it, and renders the
	 * shared bridge card (icon + "Document" + the real title + a download link)
	 * when they may — or a neutral, title-less "unavailable" line when they may
	 * not, so a private document never leaks its name into a feed. A member wrote
	 * this post themselves, so the Media "Post to the activity feed" switch, which
	 * only stops automatic upload cards, does not touch it.
	 *
	 * @param string              $html Incoming card HTML (default '').
	 * @param array<string,mixed> $args Post-body args (link_meta, post_content, bn_post_type).
	 * @return string
	 */
	public function render_document_card( string $html, array $args ): string {
		$meta   = isset( $args['link_meta'] ) && is_array( $args['link_meta'] ) ? $args['link_meta'] : array();
		$doc_id = isset( $meta['doc_id'] ) ? (int) $meta['doc_id'] : 0;
		if ( $doc_id <= 0 ) {
			return $html;
		}

		// Reference, not embed: the card links OUT to the document; BuddyNext
		// never renders its bytes. Build the preview fresh, per viewer.
		$preview = self::document_preview( $doc_id, isset( $args['bn_post'] ) && is_array( $args['bn_post'] ) ? $args['bn_post'] : array() );
		if ( null === $preview ) {
			return self::render_document_unavailable();
		}
		$args['link_preview'] = $preview;

		// What the author typed with the file is shown above its card, as it is on the post's own page.
		$caption      = trim( (string) ( $args['post_content'] ?? '' ) );
		$caption_html = '' !== $caption
			? '<div class="bn-post-card__content">' . wp_kses_post( nl2br( buddynext_format_content( $caption ) ) ) . '</div>'
			: '';

		return $caption_html . IntegrationActivity::render_bridge_card( $args );
	}

	/**
	 * What a document card shows the current viewer, for the website's card and the API's alike.
	 *
	 * @since 1.3.5
	 *
	 * @param int                 $doc_id Document (MediaVerse media) ID.
	 * @param array<string,mixed> $post   The post that carries it.
	 * @return array<string,mixed>|null Address, title, facts and the Download button; null when the viewer may not open it.
	 */
	private static function document_preview( int $doc_id, array $post ): ?array {
		$doc  = self::fetch_document_as_viewer( $doc_id );
		$link = (string) ( $doc['links']['download'] ?? '' );
		if ( null === $doc || '' === $link ) {
			return null;
		}
		// A cookie-auth GET needs a nonce (same as the Files tab download links).
		$download = add_query_arg( '_wpnonce', wp_create_nonce( 'wp_rest' ), $link );
		$url      = $download;

		// A space post whose space shows this viewer its Files tab opens the
		// file's page there (preview + Download). Anywhere else the tab is not
		// guaranteed to exist for the viewer (a profile's Files tab is its owner's
		// alone), so the download stays: every destination must open for whoever
		// can see the card.
		$space_id = (int) ( $post['space_id'] ?? 0 );
		if ( $space_id > 0 && \BuddyNext\Nav\Providers\SpaceNav::files_tab_visible( $space_id ) ) {
			$url = trailingslashit( \BuddyNext\Core\PageRouter::space_url( $space_id ) ) . 'files/' . $doc_id . '/';
		}

		/**
		 * Filters where a feed document card links to.
		 *
		 * Only called for a viewer allowed to open the document.
		 *
		 * @since 1.2.2
		 *
		 * @param string              $url    Space file page or nonce'd download URL.
		 * @param int                 $doc_id Document (MediaVerse media) ID.
		 * @param array<string,mixed> $post   The post being rendered.
		 */
		$url = (string) apply_filters( 'buddynext_document_card_url', $url, $doc_id, $post );

		return array(
			'url'     => $url,
			'title'   => isset( $doc['title'] ) && '' !== (string) $doc['title'] ? (string) $doc['title'] : __( 'Document', 'buddynext' ),
			'desc'    => '',
			'facts'   => self::document_facts( $doc, (int) ( $doc['file_size'] ?? 0 ) ),
			// The title opens the file page; Download is the one thing it cannot do. When the title already
			// downloads, the card drops the button (see IntegrationActivity::resolve()).
			'actions' => array(
				array(
					'label' => __( 'Download', 'buddynext' ),
					'url'   => $download,
				),
			),
		);
	}

	/**
	 * Fill the `card` of a document post in the API, so an app shows the file the website's card shows.
	 *
	 * Hooked on `buddynext_feed_item_enriched`, after IntegrationActivity::enrich_item(). A viewer who may
	 * not open the document keeps the empty card: its name is never given.
	 *
	 * @since 1.3.5
	 *
	 * @param array<string,mixed> $item The enriched feed item.
	 * @return array<string,mixed>
	 */
	public function fill_document_card( $item ): array {
		$item   = (array) $item;
		$meta   = is_array( $item['link_meta'] ?? null ) ? $item['link_meta'] : array();
		$doc_id = (int) ( $meta['doc_id'] ?? 0 );
		if ( 'document' !== ( $item['type'] ?? '' ) || $doc_id <= 0 || ! empty( $item['is_locked'] ) || ! empty( $item['card_unavailable'] ) ) {
			return $item;
		}
		$preview = self::document_preview( $doc_id, $item );
		if ( null !== $preview ) {
			$item['card'] = array_merge(
				IntegrationActivity::resolve( 'document', $preview, $meta, (int) ( $item['id'] ?? 0 ) ),
				array(
					'title'       => $preview['title'],
					'url'         => esc_url_raw( $preview['url'], array( 'http', 'https' ) ),
					'object_type' => 'document',
					'object_id'   => $doc_id,
				)
			);
		}
		return $item;
	}

	/**
	 * The kind and size of a document, for its feed card. How long ago it was added is already under the author's name.
	 *
	 * The viewer's own read of the document, so nothing here is stored on the card.
	 *
	 * @since 1.3.0
	 *
	 * @param array<string,mixed> $doc  MediaVerse document (mime_type, doc_type, created_at_gmt).
	 * @param int                 $size File size in bytes.
	 * @return array<int,array{icon:string,text:string}>
	 */
	public static function document_facts( array $doc, int $size ): array {
		$mime  = (string) ( $doc['mime_type'] ?? '' );
		$kinds = array(
			'application/pdf'    => 'PDF',
			'text/plain'         => __( 'Text', 'buddynext' ),
			'text/csv'           => 'CSV',
			'application/zip'    => 'ZIP',
			'application/msword' => 'Word',
		);
		$kind  = $kinds[ $mime ] ?? '';
		if ( '' === $kind ) {
			if ( false !== strpos( $mime, 'wordprocessingml' ) ) {
				$kind = 'Word';
			} elseif ( false !== strpos( $mime, 'spreadsheetml' ) || false !== strpos( $mime, 'ms-excel' ) ) {
				$kind = 'Excel';
			} elseif ( false !== strpos( $mime, 'presentationml' ) || false !== strpos( $mime, 'ms-powerpoint' ) ) {
				$kind = 'PowerPoint';
			} else {
				// MediaVerse names its own document types; without one it is simply a document.
				$type = (string) ( $doc['doc_type'] ?? '' );
				$kind = '' !== $type && is_callable( array( '\\WPMediaVerse\\Core\\DocumentTypes', 'label' ) )
					? \WPMediaVerse\Core\DocumentTypes::label( $type )
					: __( 'Document', 'buddynext' );
			}
		}

		return array(
			array(
				'icon' => 'file-text',
				'text' => $kind,
			),
			array(
				'icon' => 'download',
				'text' => $size > 0 ? size_format( $size ) : '',
			),
		);
	}

	/**
	 * The neutral, title-less card a viewer sees for a document they cannot open.
	 *
	 * Never names the document — existence is tolerable, the name is the leak.
	 *
	 * @return string
	 */
	private static function render_document_unavailable(): string {
		return '<div class="bn-post-card__bridge-card bn-post-card__bridge-card--document is-unavailable">'
			. '<span class="bn-post-card__bridge-icon">' . buddynext_get_icon( 'file-text' ) . '</span>'
			. '<span class="bn-post-card__bridge-title">' . esc_html__( 'This document isn’t available to you.', 'buddynext' ) . '</span>'
			. '</div>';
	}

	/**
	 * Trail for the current folder, root-first, INCLUDING the current folder.
	 *
	 * MVS stamps a folder object with `breadcrumbs` — its visible ancestors,
	 * root-first — so the current folder's trail is those ancestors plus the
	 * folder itself. The caller renders all but the last as links. Empty at the
	 * drive root, and empty if MVS refuses the folder (the drive gate already
	 * ran, so that only happens on a stale/hidden id — render the root trail).
	 *
	 * @param int $folder Current folder id (0 = root).
	 * @return array<int,array{id:int,name:string}>
	 */
	private static function drive_breadcrumbs( int $folder ): array {
		if ( $folder <= 0 ) {
			return array();
		}
		$req = new \WP_REST_Request( 'GET', '/mvs-pro/v1/folders/' . $folder );
		$res = rest_do_request( $req );
		if ( $res->is_error() ) {
			return array();
		}
		$data  = (array) $res->get_data();
		$trail = array();
		foreach ( (array) ( $data['breadcrumbs'] ?? array() ) as $c ) {
			$trail[] = array(
				'id'   => (int) ( $c['id'] ?? 0 ),
				'name' => (string) ( $c['name'] ?? '' ),
			);
		}
		$trail[] = array(
			'id'   => (int) ( $data['id'] ?? $folder ),
			'name' => (string) ( $data['name'] ?? '' ),
		);
		return $trail;
	}

	/**
	 * Report the message whose text the content check flagged, now that it is stored.
	 *
	 * Hooked on: mvs_message_edited ($message_id); on_message_sent() calls it for a new message.
	 *
	 * @param int $message_id Message.
	 */
	public function file_pending_dm_flag( int $message_id ): void {
		if ( '' !== $this->pending_dm_flag ) {
			ModerationService::auto_flag( 'message', $message_id, $this->pending_dm_flag, $this->pending_dm_space );
			$this->pending_dm_flag = '';
		}
	}

	/**
	 * Create a bn.new_message notification for each recipient.
	 *
	 * Skips the sender themselves (no self-notification).
	 *
	 * Hooked on: mvs_message_sent ($message_id, $conversation_id, $sender_id, $recipient_ids, $message_type)
	 *
	 * @param int    $message_id      Message that was sent.
	 * @param int    $conversation_id Conversation the message belongs to.
	 * @param int    $sender_id       User who sent the message.
	 * @param int[]  $recipient_ids   Users who should receive the notification.
	 * @param string $message_type    MediaVerse 2.8.0+: 'system' is the engine's own line ("X added Y").
	 */
	public function on_message_sent( int $message_id, int $conversation_id, int $sender_id, array $recipient_ids, string $message_type = 'text' ): void {
		// No message, no notification. WPMediaVerse fires this hook with
		// message_id 0 when a conversation is CREATED without an initial send
		// (opening a compose window and picking a recipient), so the recipient
		// was told "X sent you a message" for a message that does not exist -
		// with an empty thread waiting behind it. Reproduced on 1.1.1: create a
		// conversation, 0 rows in mvs_messages, one bn.new_message row carrying
		// data {"message_id": 0}.
		//
		// The root-cause fire is fixed in WPMediaVerse, but this guard stays
		// regardless: the bridge contract says BN validates what a partner
		// hands it rather than trusting the payload, and any other messaging
		// engine wired to this hook gets the same protection. It also keeps
		// auto_flag() below from filing a moderation report against message 0.
		if ( $message_id <= 0 ) {
			return;
		}

		// A system line is no one's message: no bell, no DM points, no moderation
		// report. The people it names are told by on_group_created() / on_participant_added().
		if ( 'system' === $message_type ) {
			$this->pending_dm_flag = '';
			return;
		}

		// The pre-send gate (moderate_dm_content) let a flagged message through and
		// left its reason here; now that the message exists and has an ID, file the
		// system report so it reaches the moderation queue. Cleared either way, so a
		// flag can never leak onto the next message sent in the same request.
		$this->file_pending_dm_flag( $message_id );

		// A Space's chat is not a direct message: no bell for every line, no DM points or automations.
		if ( is_callable( array( '\WPMediaVerse\Messaging\Channels', 'place_of' ) ) && \WPMediaVerse\Messaging\Channels::place_of( $conversation_id ) ) {
			return;
		}

		$service = new NotificationService();

		// Normalise recipient ids — strip sender, ints only.
		$clean_recipients = array_values(
			array_filter(
				array_map( 'intval', $recipient_ids ),
				static fn( int $rid ): bool => $rid > 0 && $rid !== $sender_id
			)
		);

		/**
		 * Fires from the sender's perspective when a DM goes out.
		 *
		 * BN-domain adapter on top of `mvs_message_sent` so gamification
		 * plugins, analytics collectors, and webhook bridges can hook
		 * the BN namespace without depending on the WPMediaVerse hook
		 * being present.
		 *
		 * @param int   $sender_id       Sender (actor).
		 * @param int   $message_id      Message that was sent.
		 * @param int   $conversation_id Conversation the message belongs to.
		 * @param int[] $recipient_ids   Recipients of the message (sender stripped).
		 */
		do_action( 'buddynext_dm_sent', $sender_id, $message_id, $conversation_id, $clean_recipients );

		$blocks = function_exists( 'buddynext_service' ) ? buddynext_service( 'blocks' ) : null;

		foreach ( $clean_recipients as $recipient_id ) {
			// Restrict gate. WPMV writes the message either way — sender
			// doesn't know they're restricted — but BN won't badge the
			// recipient's bell, fire the recipient-side adapter event, or
			// push to their notification feed. The message still sits in
			// the WPMV inbox; the recipient can find it manually if they
			// look, but no signal interrupts them.
			// Mute is a one-way "stop notifying me about this person": if the
			// recipient muted the sender, the message still lands in their WPMV
			// inbox but no bell notification interrupts them — same suppression as
			// restrict, opposite relationship direction.
			if ( $blocks
				&& ( ( method_exists( $blocks, 'is_restricted' ) && $blocks->is_restricted( $recipient_id, $sender_id ) )
					|| ( method_exists( $blocks, 'is_muted' ) && $blocks->is_muted( $recipient_id, $sender_id ) ) )
			) {
				continue;
			}

			$service->create(
				array(
					'recipient_id' => $recipient_id,
					'sender_id'    => $sender_id,
					'type'         => 'bn.new_message',
					'object_type'  => 'conversation',
					'object_id'    => $conversation_id,
					'group_key'    => "dm_{$conversation_id}_{$recipient_id}",
					'data'         => array( 'message_id' => $message_id ),
				)
			);

			/**
			 * Fires from each recipient's perspective when a DM arrives.
			 *
			 * Per-recipient mirror of `buddynext_dm_sent`. Useful for
			 * gamification rules that award the recipient (e.g. "first
			 * conversation started") or for unread-count counters that
			 * key off the recipient id.
			 *
			 * @param int $recipient_id    Recipient (per-iteration).
			 * @param int $sender_id       Sender (actor).
			 * @param int $message_id      Message id.
			 * @param int $conversation_id Conversation id.
			 */
			do_action( 'buddynext_dm_received', $recipient_id, $sender_id, $message_id, $conversation_id );
		}
	}

	/**
	 * Members put in a new group chat by its creator are told they were added.
	 *
	 * A Space's own chat (members join by opening it) and an import (replayed
	 * history) add no one, so they notify no one: the same rule MediaVerse uses
	 * for its "X added Y" line.
	 *
	 * @param int   $conversation_id Conversation id.
	 * @param int   $creator_id      Creator.
	 * @param int[] $member_ids      Every participant, creator included.
	 * @param array $opts            Creation options (container_type, created_at).
	 */
	public function on_group_created( int $conversation_id, int $creator_id, array $member_ids, array $opts = array() ): void {
		if ( ! empty( $opts['container_type'] ) || ! empty( $opts['created_at'] ) ) {
			return;
		}
		foreach ( array_unique( array_map( 'intval', $member_ids ) ) as $member_id ) {
			$this->notify_added( $conversation_id, $creator_id, $member_id );
		}
	}

	/**
	 * A member added to an existing group chat is told who added them.
	 *
	 * @param int $conversation_id Conversation id.
	 * @param int $user_id         Member added.
	 */
	public function on_participant_added( int $conversation_id, int $user_id ): void {
		$this->notify_added( $conversation_id, get_current_user_id(), $user_id );
	}

	/**
	 * Write one bn.dm_added row, unless the member added themselves or muted or restricted the actor.
	 *
	 * @param int $conversation_id Conversation id.
	 * @param int $actor_id        Who added them.
	 * @param int $member_id       Who was added.
	 */
	private function notify_added( int $conversation_id, int $actor_id, int $member_id ): void {
		if ( $actor_id <= 0 || $member_id <= 0 || $actor_id === $member_id ) {
			return;
		}
		$blocks = buddynext_service( 'blocks' );
		if ( $blocks && ( $blocks->is_restricted( $member_id, $actor_id ) || $blocks->is_muted( $member_id, $actor_id ) ) ) {
			return;
		}
		( new NotificationService() )->create(
			array(
				'recipient_id' => $member_id,
				'sender_id'    => $actor_id,
				'type'         => 'bn.dm_added',
				'object_type'  => 'conversation',
				'object_id'    => $conversation_id,
			)
		);
	}

	/**
	 * The BuddyNext copy of a MediaVerse lightbox comment, if there is one.
	 *
	 * The copy keeps no id of its source, so it is found by what it was made
	 * from: the photo, the author and the text, on a post showing that photo.
	 * The text is matched in both stored forms (1.3.1 plain text, earlier wp_kses_post).
	 *
	 * @param int         $media_id   MediaVerse media id.
	 * @param \WP_Comment $comment    The MediaVerse comment.
	 * @param int         $bn_post_id Limit to this post (0 = any post).
	 * @return int bn_comments id, or 0.
	 */
	private static function mirror_comment_id( int $media_id, \WP_Comment $comment, int $bn_post_id = 0 ): int {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT id FROM {$wpdb->prefix}bn_comments
				 WHERE object_type = 'post' AND user_id = %d AND content IN ( %s, %s ) AND media_id = %d AND is_deleted = 0
				   AND ( %d = 0 OR object_id = %d )
				 ORDER BY id DESC LIMIT 1",
				(int) $comment->user_id,
				buddynext_incoming_member_text( (string) $comment->comment_content, 'html' ), // As 1.3.1 stores it.
				wp_kses_post( $comment->comment_content ), // As 1.3.0 and earlier stored it.
				$media_id,
				$bn_post_id,
				$bn_post_id
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	}

	/**
	 * Withdraw the BuddyNext copy when a MediaVerse lightbox comment is deleted,
	 * trashed or marked spam, so nobody can still read it on the post.
	 *
	 * Soft-deletes through CommentService (count, cache and hooks follow) as the
	 * comment's own author, the same way the Jetonomy bridge withdraws replies.
	 * restore_lightbox_comment() brings it back on untrash or unspam.
	 *
	 * @param int|string $comment_id WordPress comment id.
	 * @return void
	 */
	public function withdraw_lightbox_comment( $comment_id ): void {
		// Switched to another site of a network: the community tables are not there.
		if ( ! buddynext_is_community_site() ) {
			return;
		}
		$comment  = get_comment( (int) $comment_id );
		$media_id = $comment ? (int) get_comment_meta( (int) $comment->comment_ID, 'mvs_media_id', true ) : 0;
		if ( ! $comment || $media_id <= 0 || ! function_exists( 'buddynext_service' ) ) {
			return;
		}
		$mirror = self::mirror_comment_id( $media_id, $comment );
		if ( $mirror > 0 ) {
			buddynext_service( 'comments' )->delete( $mirror, (int) $comment->user_id );
		}
		$this->forget_comment_counts( $media_id, $comment );
	}

	/**
	 * Refresh the bell counts of everyone a lightbox comment notified: the media owner and,
	 * for a reply, the author of the comment it answers. Their counts read comment rows by
	 * their live comments, so a cached count stays one too high until it expires otherwise.
	 *
	 * @param int         $media_id Media id.
	 * @param \WP_Comment $comment  The comment withdrawn or restored.
	 * @return void
	 */
	private function forget_comment_counts( int $media_id, \WP_Comment $comment ): void {
		$repo   = MediaClient::repo();
		$ids    = array( $repo ? (int) $repo->get( $media_id, 'post_author' ) : 0 );
		$parent = (int) $comment->comment_parent > 0 ? get_comment( (int) $comment->comment_parent ) : null;
		$ids[]  = $parent ? (int) $parent->user_id : 0;
		$ids    = array_values( array_unique( array_filter( $ids ) ) );
		if ( $ids ) {
			buddynext_service( 'notifications' )->forget_counts_for( $ids );
		}
	}

	/**
	 * Bring the BuddyNext copy back when a trashed or spammed lightbox comment is restored.
	 *
	 * A withdrawn copy has no text left to match by, so it is found by who wrote it, on which
	 * photo, and when (a copy keeps the comment's own date), then restored with the comment's text.
	 *
	 * @param int|string $comment_id WordPress comment id.
	 * @return void
	 */
	public function restore_lightbox_comment( $comment_id ): void {
		if ( ! buddynext_is_community_site() || ! function_exists( 'buddynext_service' ) ) {
			return;
		}
		$comment  = get_comment( (int) $comment_id );
		$media_id = $comment ? (int) get_comment_meta( (int) $comment->comment_ID, 'mvs_media_id', true ) : 0;
		if ( ! $comment || $media_id <= 0 ) {
			return;
		}
		$copy = self::comment_copy_id( $comment, true );
		if ( $copy > 0 ) {
			buddynext_service( 'comments' )->restore( $copy, (string) $comment->comment_content, 'html' );
		}
		$this->forget_comment_counts( $media_id, $comment );
	}

	/**
	 * Sync a WPMediaVerse lightbox comment to the BuddyNext activity feed.
	 *
	 * When a user comments on a photo, video or audio item via the MVS lightbox,
	 * find the bn_posts entry that shows it and create a bn_comments row threaded
	 * under it — so the comment appears in the BuddyNext feed as a regular
	 * post comment.
	 *
	 * Signature matches the engine: mvs_comment_created fires
	 * ( $media_id, $user_id, $comment_id, $content, $source ).
	 *
	 * @param int $media_id   MVS media post ID.
	 * @param int $user_id    Commenting user ID (unused; resolved from the comment).
	 * @param int $comment_id WP comment ID created by MVS.
	 */
	public function sync_lightbox_comment( int $media_id, int $user_id, int $comment_id ): void {
		$comment = get_comment( $comment_id );
		if ( ! $comment ) {
			return;
		}

		$user_id = (int) $comment->user_id;
		if ( ! $user_id ) {
			return;
		}

		global $wpdb;

		// The post showing this media: a photo post through the bn_post_media index,
		// a video, audio or file card through its /media/ link. The same lookup the
		// /media/ redirect and the notification link use, so the post a member is
		// sent to is the post the comment is on (card 10515576377). None yet:
		// publish_media_activity() carries the comment over when it creates the card.
		$bn_post_id = $this->source_post_for_media( $media_id );
		if ( ! $bn_post_id ) {
			return;
		}

		// A card that has never had a comment mirrored onto it (one created before
		// 1.3.0 for a video or audio upload, whose comments were never copied) gets
		// the earlier comments now, on the next comment, with no background job.
		if ( ! self::$carrying_comments && ! self::has_mirrored_comment( $media_id, $bn_post_id ) ) {
			$this->carry_comments_onto_card( $media_id );
		}

		// Dedup: this hook can re-fire for the same lightbox comment (re-saves,
		// repeated sync passes). Without a guard each fire inserted another
		// bn_comments row, double-counting and re-notifying. The key includes the
		// media_id: the same natural phrase ("Nice shot!") on two photos of ONE
		// post is two distinct comments, and a post+author+content-only key would
		// silently swallow the second — so scope the match to this media too.
		if ( self::mirror_comment_id( $media_id, $comment, $bn_post_id ) > 0 ) {
			return;
		}

		// The feed shows this comment to every viewer of the post, so it runs the
		// same content safeguard a feed comment does. A hard block keeps it off the
		// feed (the engine still holds it on the lightbox, which this plugin does
		// not own); a flag lets it through and files a report below.
		$scan_flag = '';
		$guard     = function_exists( 'buddynext_service' ) ? buddynext_service( 'safeguard' ) : null;
		// Already asked when it was written, unless it is an older comment carried onto a new card.
		$asked = ! self::$carrying_comments && isset( $this->checked_text['comment'] );
		if ( ! $asked && is_object( $guard ) && method_exists( $guard, 'check_content' ) && '' !== trim( (string) $comment->comment_content ) ) {
			// The card's Space, so that Space's own banned words apply as they do to a feed comment.
			$bn_space = (int) $wpdb->get_var( $wpdb->prepare( "SELECT space_id FROM {$wpdb->prefix}bn_posts WHERE id = %d", $bn_post_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$verdict  = $guard->check_content( (string) $comment->comment_content, '', $user_id, $bn_space, 'create', 'comment' );
			if ( SafeguardService::is_flag_verdict( $verdict ) ) {
				$scan_flag = SafeguardService::flag_reason( $verdict );
			} elseif ( is_wp_error( $verdict ) ) {
				return;
			}
		}

		// Create the bn_comments entry, dated when the member wrote it (a comment
		// carried onto a card created later keeps its own time).
		$now     = current_time( 'mysql', true );
		$written = '' !== (string) $comment->comment_date_gmt && '0000-00-00 00:00:00' !== (string) $comment->comment_date_gmt ? (string) $comment->comment_date_gmt : $now;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->insert(
			$wpdb->prefix . 'bn_comments',
			array(
				'object_type' => 'post',
				'object_id'   => $bn_post_id,
				'user_id'     => $user_id,
				// A WordPress comment is markup (entities, tags); the card keeps the plain text it displays as.
				'content'     => buddynext_incoming_member_text( (string) $comment->comment_content, 'html' ),
				// Top-level in the post thread. It MUST be NULL, not 0: the feed
				// thread query filters `parent_id IS NULL` (CommentService), and
				// `0 IS NULL` is false — a mirrored row written with 0 is stored,
				// counted, and then never rendered ("Comment 3, shows 1"). wpdb
				// writes a real NULL for a null value regardless of the format arg.
				'parent_id'   => null,
				// Which photo this lightbox comment was made on, so the feed can
				// render "on photo N of M" attribution. Post-level feed comments
				// carry NULL here (they are about the post, not any one photo).
				'media_id'    => $media_id,
				'created_at'  => $written,
				'updated_at'  => $now,
			),
			array( '%s', '%d', '%d', '%s', '%d', '%d', '%s', '%s' )
		);

		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		// Increment comment count on the bn_posts row. Guard the service lookup
		// the same way the rest of this bridge does (e.g. the blocks check above):
		// a null container/key must skip the counter, not fatal the sync.
		$post_service = function_exists( 'buddynext_service' ) ? buddynext_service( 'post_service' ) : null;
		if ( $post_service ) {
			$post_service->increment_counter( $bn_post_id, 'comment_count', $written );
		}

		// Fire BuddyNext hook so notifications/webhooks pick it up. Use the
		// canonical 4-arg signature (comment_id, object_type, object_id, user_id)
		// that CommentService fires and every listener expects — a short 3-arg
		// form would ArgumentCountError-fatal the 4-arg listeners.
		$new_comment_id = (int) $wpdb->insert_id;
		if ( $new_comment_id > 0 && '' !== $scan_flag ) {
			ModerationService::auto_flag( 'comment', $new_comment_id, $scan_flag );
		}
		if ( $new_comment_id > 0 ) {
			// A mirror of a comment MediaVerse already recorded: flag it so reward
			// listeners do not pay the same comment twice, and mute notifications -
			// notify_media_comment() already told the owner (card 10344509261).
			self::$mirroring_comment = true;
			try {
				\BuddyNext\Feed\IntegrationActivity::as_mirror(
					static function () use ( $new_comment_id, $bn_post_id, $user_id ) {
						do_action( 'buddynext_comment_created', $new_comment_id, 'post', $bn_post_id, $user_id );
					}
				);
			} finally {
				self::$mirroring_comment = false;
			}
		}
	}

	/**
	 * Tell the media owner about a comment on their media.
	 *
	 * Hooked on: mvs_comment_created ( $media_id, $user_id, $comment_id, ... ).
	 * BuddyNext owns this notification on a BuddyNext site (WPMediaVerse skips
	 * its media_comment, owner decision 2026-09-27), so it is sent here, from the
	 * comment, not from its copy on the feed card: a photo has no card for its
	 * first two minutes, and media outside the feed never gets one. Never to the
	 * commenter themself, and dropped when either member has blocked the other.
	 *
	 * @param int $media_id   Media id.
	 * @param int $user_id    Commenter (re-read from the comment).
	 * @param int $comment_id WP comment id.
	 * @return void
	 */
	public function notify_media_comment( int $media_id, int $user_id, int $comment_id ): void {
		$comment   = get_comment( $comment_id );
		$commenter = $comment ? (int) $comment->user_id : 0;
		$repo      = MediaClient::repo();
		$owner_id  = ( $repo && $media_id > 0 ) ? (int) $repo->get( $media_id, 'post_author' ) : 0;
		if ( $commenter <= 0 || $owner_id <= 0 || $owner_id === $commenter ) {
			return;
		}
		// NotificationService::create() refuses a sender hidden from the owner (a block either way included).
		( new NotificationService() )->create(
			array(
				'recipient_id' => $owner_id,
				'sender_id'    => $commenter,
				'type'         => 'bn.media_commented',
				'object_type'  => self::BELL_MEDIA_TYPE,
				'object_id'    => $media_id,
				'group_key'    => "mvs_comment_{$media_id}",
				'item'         => array(
					'type' => self::BELL_COMMENT_ITEM,
					'id'   => $comment_id,
				),
				'data'         => array(
					'media_id'   => $media_id,
					'comment_id' => $comment_id,
				),
			)
		);
	}

	/**
	 * Copy a media item's existing comments onto the card just created for it.
	 *
	 * Runs inside the Action Scheduler job that creates a media card, so it adds
	 * nothing to the member's request; and once for a card that never had one
	 * mirrored (sync_lightbox_comment()). Deduplicated by sync_lightbox_comment()
	 * and silent (the owner was told when each comment was written).
	 *
	 * @param int $media_id Media id.
	 * @return void
	 */
	private function carry_comments_onto_card( int $media_id ): void {
		$service = MediaClient::comments();
		if ( ! is_object( $service ) || ! method_exists( $service, 'get_for_media' ) ) {
			return;
		}
		// ponytail: the first 200 top-level comments; a card is created two minutes
		// after the upload, and an older card is healed once. Page further if a
		// site reports media with more than 200 comments before its card.
		$page                    = (array) $service->get_for_media( $media_id, 200, 1 );
		self::$carrying_comments = true;
		try {
			foreach ( (array) ( $page['comments'] ?? array() ) as $row ) {
				$comment_id = (int) ( $row['id'] ?? 0 );
				if ( $comment_id > 0 ) {
					$this->sync_lightbox_comment( $media_id, 0, $comment_id );
				}
			}
		} finally {
			self::$carrying_comments = false;
		}
	}

	/**
	 * Whether any MediaVerse comment on this media was ever mirrored onto the post.
	 *
	 * Counts withdrawn copies too: a card that has had a mirror was already
	 * carried over, so it is not carried again.
	 *
	 * @param int $media_id Media id.
	 * @param int $post_id  BuddyNext post id.
	 * @return bool
	 */
	private static function has_mirrored_comment( int $media_id, int $post_id ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one row on the (object_type, object_id) index, once per comment write.
		return null !== $wpdb->get_var(
			$wpdb->prepare(
				"SELECT id FROM {$wpdb->prefix}bn_comments WHERE object_type = 'post' AND object_id = %d AND media_id = %d LIMIT 1",
				$post_id,
				$media_id
			)
		);
	}

	/**
	 * Suppress BuddyNext notifications while a media comment is mirrored.
	 *
	 * @param bool $should Whether to send.
	 * @return bool
	 */
	public function mute_mirror_notifications( $should ) {
		return self::$mirroring_comment ? false : (bool) $should;
	}

	/**
	 * Where a media notification opens: the same place as the /media/ redirect (the
	 * post the media is in, else the owner's Media tab with it open), else its page.
	 *
	 * Follows the owner's "Media links" setting, like the /media/ redirect: when
	 * the owner chose a dedicated media page, the notification opens that page.
	 *
	 * Hooked on: buddynext_media_notification_url.
	 *
	 * @param string $url      URL so far.
	 * @param int    $media_id Media id.
	 * @return string
	 */
	public function media_notification_url( $url, $media_id ): string {
		$media_id = (int) $media_id;
		if ( $media_id <= 0 ) {
			return (string) $url;
		}
		$home = 'dedicated' === (string) get_option( 'buddynext_media_single_pages', 'activity' ) ? '' : $this->media_home_url( $media_id );
		if ( '' !== $home ) {
			return $home;
		}
		$repo = MediaClient::repo();
		$link = ( is_object( $repo ) && method_exists( $repo, 'get_permalink' ) ) ? (string) $repo->get_permalink( $media_id ) : '';
		return '' !== $link ? $link : (string) $url;
	}

	/**
	 * A MediaVerse notice about a media item (a reaction) opens where BuddyNext's own media notices do.
	 *
	 * Its stored /media/ link redirects there, but only in a browser: the app cannot read it.
	 *
	 * Hooked on: buddynext_notification_url.
	 *
	 * @since 1.3.5
	 *
	 * @param string              $url       URL so far.
	 * @param string              $type      Notification type.
	 * @param int                 $actor_id  Actor (unused).
	 * @param int                 $object_id Object id (unused).
	 * @param array<string,mixed> $data      Row data.
	 * @return string
	 */
	public function mediaverse_notice_url( $url, string $type, int $actor_id, int $object_id, array $data ): string {
		$context = (array) ( $data['context'] ?? array() );
		return str_starts_with( $type, 'mediaverse.' ) && 'media' === ( $context['type'] ?? '' )
			? $this->media_notification_url( $url, (int) ( $context['id'] ?? 0 ) )
			: (string) $url;
	}

	/**
	 * Tell MediaVerse a member HAS a custom avatar when BuddyNext holds one.
	 *
	 * MediaVerse's profile payload disagreed with itself: `avatar` correctly
	 * resolved to the BuddyNext upload (both plugins share avatar resolution),
	 * while `has_custom_avatar` stayed false because it only ever consulted
	 * MediaVerse's own avatar meta. Any MediaVerse surface gated on that flag - an
	 * "upload a profile photo" nudge, a completion check, an avatar-required
	 * feature - then prompted a member to add the avatar it was already
	 * displaying. Reproduced on three members: `avatar` pointing at
	 * `bn-avatars/{id}/full.webp` next to `has_custom_avatar: false`.
	 *
	 * ORed, never overwritten. MediaVerse's answer is authoritative for its own
	 * store; this adds the source it cannot see. Turning its `true` into `false`
	 * would trade one wrong answer for another.
	 *
	 * BuddyNext is the avatar authority across the suite, so the flag comes from
	 * `AvatarService::has_custom_avatar()` - the same resolver that decides
	 * whether a member has actually added a photo, deliberately not counting
	 * Gravatar, a site default or generated initials. A checklist that treats the
	 * site's fallback as the member's answer can never ask for the one thing it
	 * most wants.
	 *
	 * @param mixed $has     MediaVerse's own answer, from its avatar store.
	 * @param int   $user_id Member.
	 * @return bool
	 */
	public function profile_avatar_flag( $has, $user_id ) {
		if ( ! empty( $has ) || (int) $user_id <= 0 ) {
			return $has;
		}

		$avatars = buddynext_service( 'avatars' );
		if ( ! is_object( $avatars ) || ! method_exists( $avatars, 'has_custom_avatar' ) ) {
			return $has;
		}

		return $avatars->has_custom_avatar( (int) $user_id );
	}
}
