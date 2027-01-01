<?php // phpcs:disable WordPress.Files.FileName.NotHyphenatedLowercase,WordPress.Files.FileName.InvalidClassFileName -- PSR-4 naming used throughout this plugin.
/**
 * WBGamification bridge — consumer side.
 *
 * Broadcasts credential-badge activity to the BuddyNext feed so members can
 * see and celebrate each other's earned credentials (social proof surface).
 *
 * The producer wiring (ACTION_CATALOGUE, NOOP_HOOK, register_actions(), and
 * the on_* handlers that called wb_gam_submit_event) has been retired. Hook
 * auto-binding and point awards are now owned entirely by the wb-gamification
 * manifest at integrations/buddynext.php inside the wb-gamification plugin.
 *
 * @package BuddyNext\Bridges
 */

declare( strict_types=1 );

namespace BuddyNext\Bridges;

defined( 'ABSPATH' ) || exit;

use BuddyNext\Feed\IntegrationActivity;

/**
 * WB Gamification ↔ BuddyNext consumer bridge.
 */
class GamificationBridge {

	/**
	 * Profile tab each WB Gamification notification type opens.
	 *
	 * @var array<string,string>
	 */
	private const NOTIFICATION_TABS = array(
		'wb_gamification.badge_awarded'       => 'achievements',
		'wb_gamification.level_up'            => 'achievements',
		'wb_gamification.challenge_completed' => 'achievements',
		'wb_gamification.credential_expired'  => 'achievements',
		'wb_gamification.streak_milestone'    => 'achievements',
		'wb_gamification.kudos_received'      => 'kudos',
		'wb_gamification.personal_record'     => 'points',
	);

	/**
	 * Per-request memo of the site's name for points.
	 *
	 * @var string|null
	 */
	private static ?string $points_label_memo = null;

	/**
	 * Badge definitions looked up for old badge cards this request, by badge id.
	 *
	 * @var array<string,mixed>
	 */
	private static array $badge_defs_memo = array();

	/**
	 * The site's name for points ("Points" unless the owner renamed the default
	 * point type, e.g. "Coins"), so every BuddyNext surface says what the
	 * gamification plugin says (card 10343975769).
	 *
	 * @return string
	 */
	public static function points_label(): string {
		if ( null === self::$points_label_memo ) {
			// WB Gamification's public helper (1.6.5+), never its internal classes.
			self::$points_label_memo = function_exists( 'wb_gam_get_point_type_label' ) ? trim( wb_gam_get_point_type_label() ) : '';
			if ( '' === self::$points_label_memo ) {
				self::$points_label_memo = __( 'Points', 'buddynext' );
			}
		}
		return self::$points_label_memo;
	}

	/**
	 * An amount of points as WB Gamification writes it: "1 Point", "250 Karma",
	 * "+10 Points" when $signed. Plain text; escape on output (card 10344451935).
	 *
	 * @param int  $amount Amount.
	 * @param bool $signed Prefix a positive amount with "+".
	 * @return string
	 */
	public static function format_points( int $amount, bool $signed = false ): string {
		if ( function_exists( 'wb_gam_format_points' ) ) {
			return (string) wb_gam_format_points( $amount, '', $signed );
		}
		return ( $signed && $amount > 0 ? '+' : '' ) . number_format_i18n( $amount ) . ' ' . self::points_label();
	}

	/**
	 * The points name that goes with an amount shown on its own ("Point" under a
	 * 1, "Points" under a 2), for tiles that print the number and the name apart.
	 *
	 * @param int $amount Amount the name sits beside.
	 * @return string
	 */
	public static function points_unit( int $amount ): string {
		$unit = trim( str_replace( number_format_i18n( $amount ), '', self::format_points( $amount ) ) );
		return '' !== $unit ? $unit : self::points_label();
	}


	/**
	 * Attach hooks.
	 *
	 * Called from Plugin::init() via buddynext_load_bridges action.
	 */
	public function init(): void {
		// Gamification standing is surfaced through the dedicated Achievements
		// profile tab (badge grid + standing strip), registered by
		// \BuddyNext\Profile\GamificationAchievements via the Nav API — NOT as
		// header stat pills (those were progression churn; the credential tab is
		// the LinkedIn-minimum home for standing).

		// Broadcast credential badges to the feed (social proof). The user-facing
		// notification comes from the plugin's own notification contract; this is
		// the public engagement surface. Broadcast on the member's explicit SHARE, not
		// on award: wb-gamification 1.6.4 made badges private until the member presses
		// Share (wb_gam_badge_shared / _unshared). Broadcasting on award published a
		// credential to the public feed BEFORE the member consented (card 10303345360).
		// Still gated to credential badges so tiny participation badges never spam the
		// feed. Unshare WITHDRAWS the card reversibly (draft), so a re-share brings the
		// same card — id, date, reactions, comments — back rather than minting a new one.
		add_action( 'wb_gam_badge_shared', array( $this, 'on_badge_shared_activity' ), 10, 2 );
		// Badge cards from before the facts line get one, from the member's current totals.
		add_filter(
			'buddynext_card_facts_backfill',
			function ( $builders ) {
				$builders          = is_array( $builders ) ? $builders : array();
				$builders['badge'] = fn( array $card ): array => $this->badge_facts( (int) $card['user_id'] );
				return $builders;
			}
		);
		add_action( 'wb_gam_badge_unshared', array( $this, 'on_badge_unshared_activity' ), 10, 2 );
		// An expired credential is no longer held, so its card goes the same reversible way (hook args: user id, badge slug, expiry time).
		add_action( 'wb_gam_credential_expired', array( $this, 'on_badge_unshared_activity' ), 10, 2 );
		// A badge card shows the member's level and the badge's name as they are now, for old cards and new alike.
		add_filter( 'buddynext_card_live', array( $this, 'live_badge_cards' ), 10, 3 );
		// A badge card names the level and nothing that changes: the points total describes the member, not the badge,
		// and goes stale the day after. Cards made before this keep their stored points in the data but never draw them.
		add_filter( 'buddynext_card_facts', array( $this, 'drop_points_fact' ), 10, 3 );
		// A deleted badge definition takes every holder's shared-badge card with it.
		add_action( 'wb_gam_badge_deleted', array( $this, 'on_badge_deleted' ), 10, 2 );

		// Space leaderboards: BuddyNext tells the engine who belongs to a space board.
		add_filter( 'wb_gam_leaderboard_scope_user_ids', array( $this, 'space_scope_user_ids' ), 10, 3 );
		// Who may read a Space board is decided before the engine runs: its totals and pages are cached per board, not per viewer.
		add_filter( 'rest_pre_dispatch', array( $this, 'gate_space_board_rest' ), 10, 3 );

		// WB Gamification sends its bell rows through the notification contract with a
		// link to the member's profile front page. Where a row opens inside the
		// community is BuddyNext's profile tabs, so the row is pointed at the right one.
		add_filter( 'buddynext_notification_url', array( $this, 'filter_notification_url' ), 20, 6 );

		// Render the badge feed card through Free's typed-card seam, so it shows the
		// uniform integration bridge card (icon + "Badge" + linked name) instead of
		// the plain-text fallback — the same one job/listing/course use. Only while
		// WB Gamification runs: with it gone the card has nothing to link to, so the
		// neutral fallback takes over, as for every other partner.
		if ( defined( 'WB_GAM_VERSION' ) || function_exists( 'wb_gam_submit_event' ) ) {
			add_filter( 'buddynext_render_post_body_badge', array( $this, 'render_feed_card' ), 10, 2 );
			add_filter( 'buddynext_integration_card_preview', array( $this, 'explore_card_preview' ), 10, 2 );
			// Card label + icon, read by the feed card and the Explore card alike.
			add_filter(
				'buddynext_integration_card_types',
				static function ( array $types ): array {
					$types['badge'] = array(
						'label'        => __( 'Badge', 'buddynext' ),
						'icon'         => 'award',
						'integration'  => 'gamification',
						// A shared badge is an achievement: members may congratulate the holder.
						'congratulate' => true,
					);
					return $types;
				}
			);
		}

		// Points are a SILENT background reward in BuddyNext. wb-gamification's
		// per-action cooldown is a transient anti-burst limit; surfacing it to the
		// member as a toast ("You're on cooldown for this action - try again in a
		// bit.") scolds them for normal activity (post, then comment) and runs
		// counter to the mainstream-social bar (Facebook/LinkedIn never nag you for
		// acting "too fast"). wb-gamification 1.6.3 drops cooldown from its member-
		// facing skip reasons at the source; this guard keeps the notice suppressed
		// even when a site is still on an older wb-gamification build. Daily/weekly
		// cap notices are informative (a real limit that resets) and are left alone.
		add_filter( 'wb_gam_toast_data', array( $this, 'suppress_cooldown_toast' ), 10, 2 );

		// Hold earned-points toasts on the sign-up, verify and onboarding screens:
		// the welcome toast landed over the form a new member was filling in. It is
		// shown, not lost, on the first community page (wb-gamification 1.6.6+;
		// older versions ignore the filter).
		add_filter( 'wb_gam_hold_toasts', array( $this, 'hold_toasts_on_entry_screens' ) );

		// wb-gamification is the canonical source for streaks. Without this, a member
		// sees TWO different streaks with the same label: the sidebar greeting reads
		// BuddyNext's own StreakService (which infers a streak from post dates) while
		// the leaderboard widget reads wb_gam_get_user_streak() -- "7 days" in one
		// place and "3" in the other. StreakService exposes this filter for exactly
		// this purpose and nothing was hooking it, so BN was answering a question it
		// should have been forwarding.
		add_filter( 'buddynext_user_activity_streak', array( $this, 'canonical_streak' ), 10, 2 );
		// ...and for the active days behind it: the greeting card's 7-day strip and
		// "best this month" read this date list. Left unhooked, the number came from
		// gamification and the strip from BN post dates, so one card disagreed with
		// itself (card 10343081902).
		add_filter( 'buddynext_user_active_dates', array( $this, 'canonical_active_dates' ), 10, 3 );

		// BuddyNext is the master community. When wb-gamification can't show a badge
		// on its own share page (un-earned / un-published), it would redirect to its
		// OWN profile page; fill its seam so the visitor lands on the BuddyNext
		// profile instead. BuddyNext's task lives here in the bridge, not in the
		// partner — wb-gamification only exposes the filter.
		add_filter( 'wb_gam_badge_share_redirect_url', array( $this, 'badge_share_redirect_url' ), 10, 2 );

		// Same reasoning for wb-gamification's standalone /u/ member profile: BN
		// owns the member profile (Achievements / Points / Kudos render there), so
		// point its /u/ page at the BN profile. wb-gamification exposes the filter;
		// the bridge fills it.
		add_filter( 'wb_gam_profile_redirect_url', array( $this, 'profile_redirect_url' ), 10, 2 );

		// Every member name WB Gamification links (leaderboard, kudos feed, badge
		// share page) goes to the BuddyNext profile too (card 10344441205).
		add_filter( 'wb_gam_member_url', array( $this, 'profile_redirect_url' ), 10, 2 );

		// WB Gamification owns category labels; BuddyNext only renames the
		// core-actions category, since "WordPress" means nothing to a member.
		add_filter( 'wb_gam_category_label', array( $this, 'category_label' ), 10, 2 );

		// On a BuddyNext site the member's BuddyNext profile privacy decides who sees
		// their points, badges, rank and kudos, everywhere wb-gamification shows them
		// (blocks, REST, leaderboard). Hooking this also tells wb-gamification to stop
		// offering its own public-profile switches, which BuddyNext members cannot
		// reach: its /u/ page redirects to the BuddyNext profile (card 10343975769).
		add_filter( 'wb_gam_can_view_public_profile', array( $this, 'can_view_public_profile' ), 10, 3 );

		// One join, one award: a join BuddyNext copies from the forum, and the forum
		// join an approved request admits, are paid by the award the original earns.
		add_filter( 'wb_gam_before_evaluate', array( $this, 'skip_copied_awards' ), 10, 2 );

		// A suspended member earns nothing while suspended: BuddyNext owns the moderation state, and
		// wb-gamification's one earning gate asks this filter. Points earned before stay.
		add_filter( 'wb_gam_user_can_earn', array( $this, 'no_earning_while_suspended' ), 10, 2 );

		// ...and does not appear on the leaderboard while suspended (owner decision 2026-11-26), nor while
		// hidden by a hide-posts suspension or a shadow ban. Inside wb-gamification's leaderboard SQL, so ranks
		// and page counts stay right. Inert on a wb-gamification without this filter (added in 1.7.0).
		add_filter( 'wb_gam_leaderboard_exclusion_sql', array( $this, 'leaderboard_skips_hidden' ), 10, 2 );
		// The board is cached and snapshotted; refresh it so a suspension, a shadow ban or their lifting shows at once.
		add_action( 'buddynext_user_suspended', array( __CLASS__, 'refresh_leaderboard' ) );
		add_action( 'buddynext_user_unsuspended', array( __CLASS__, 'refresh_leaderboard' ) );
		add_action( 'buddynext_user_shadow_banned', array( __CLASS__, 'refresh_leaderboard' ) );
		add_action( 'buddynext_user_shadow_ban_removed', array( __CLASS__, 'refresh_leaderboard' ) );
	}

	/**
	 * Drop wb-gamification's cached boards (public since its 1.7.0; no-op on older versions).
	 *
	 * @since 1.3.0
	 *
	 * @return void
	 */
	public static function refresh_leaderboard(): void {
		$invalidate = array( 'WBGam\\Engine\\LeaderboardEngine', 'invalidate_cache' );
		if ( is_callable( $invalidate ) ) {
			call_user_func( $invalidate );
		}
	}

	/**
	 * Keep suspended and unlisted members off wb-gamification's leaderboard.
	 *
	 * Appends to its exclusion SQL: no active suspension of any kind (owner decision 2026-11-26, the one place a
	 * plain suspension hides a member; index-backed by bn_user_suspensions KEY user_active and matching
	 * ModerationService::is_suspended()), and the member lists' one listing rule
	 * (MemberDirectoryService::exclusion_clauses(): the directory opt-out, "Only me", the read rule, the approval
	 * hold) in its guest form, because the board is cached and shared by every viewer. Binds no values.
	 *
	 * @since 1.3.1
	 *
	 * @param array{0:string,1:array<int,mixed>}|mixed $fragment SQL fragment and its bound values so far.
	 * @param string                                   $alias    Table alias whose user_id is the member.
	 * @return array{0:string,1:array<int,mixed>}
	 */
	public function leaderboard_skips_hidden( $fragment, $alias = '' ): array {
		global $wpdb;

		$fragment = is_array( $fragment ) ? $fragment + array( '', array() ) : array( '', array() );
		$alias    = preg_replace( '/[^A-Za-z0-9_]/', '', (string) $alias );
		if ( '' === $alias ) {
			return array( (string) $fragment[0], (array) $fragment[1] );
		}

		$sql = ' AND NOT EXISTS ( SELECT 1 FROM ' . $wpdb->prefix . 'bn_user_suspensions bs WHERE bs.user_id = ' . $alias . '.user_id'
			. ' AND bs.lifted_at IS NULL AND ( bs.expires_at IS NULL OR bs.expires_at > UTC_TIMESTAMP() ) )'
			. ' AND ' . implode( ' AND ', \BuddyNext\Profile\MemberDirectoryService::exclusion_clauses( $alias . '.user_id', 0 ) );

		return array( (string) $fragment[0] . $sql, (array) $fragment[1] );
	}

	/**
	 * Former name of leaderboard_skips_hidden().
	 *
	 * @since 1.3.0
	 * @deprecated 1.3.1 Use leaderboard_skips_hidden().
	 *
	 * @param array{0:string,1:array<int,mixed>}|mixed $fragment SQL fragment and its bound values so far.
	 * @param string                                   $alias    Table alias whose user_id is the member.
	 * @return array{0:string,1:array<int,mixed>}
	 */
	public function leaderboard_skips_suspended( $fragment, $alias = '' ): array {
		_deprecated_function( __METHOD__, '1.3.1', __CLASS__ . '::leaderboard_skips_hidden()' );
		return $this->leaderboard_skips_hidden( $fragment, $alias );
	}

	/**
	 * Refuse earning for a suspended member (no points, so no badge, level or toast follows).
	 *
	 * @since 1.3.0
	 *
	 * @param bool $can     Whether wb-gamification would let the member earn.
	 * @param int  $user_id Member.
	 * @return bool
	 */
	public function no_earning_while_suspended( $can, $user_id ): bool {
		if ( ! $can || (int) $user_id <= 0 ) {
			return (bool) $can;
		}

		return ! buddynext_service( 'moderation' )->is_suspended( (int) $user_id );
	}

	/**
	 * Refuse the extra award a single join used to add (card 10526710521).
	 *
	 * - A write BuddyNext makes as a copy of another plugin's action (the space join a
	 *   forum-side join or a forum link copies over) is not paid: the original was.
	 *   This is WB Gamification's own HostActivity::is_copy() contract, enforced here for
	 *   every trigger, so a trigger without its own check (bn_space_joined) cannot pay twice.
	 * - The forum join an approved request admits is not paid as a join: the approval
	 *   award (jetonomy_join_request_approved) is the one award for that entry.
	 *
	 * @param bool   $proceed Whether WB Gamification may award.
	 * @param object $event   WB Gamification event (action_id, user_id, metadata, created_at).
	 * @return bool
	 */
	public function skip_copied_awards( $proceed, $event ): bool {
		if ( ! $proceed || ! is_object( $event ) ) {
			return (bool) $proceed;
		}
		if ( IntegrationActivity::is_mirror() || IntegrationActivity::is_system_publish() ) {
			return false;
		}
		if ( 'jetonomy_space_joined' === ( $event->action_id ?? '' ) ) {
			return null === JetonomyBridge::approved_request(
				(int) ( $event->metadata['space_id'] ?? 0 ),
				(int) ( $event->user_id ?? 0 ),
				(string) ( $event->created_at ?? '' )
			);
		}
		return true;
	}

	/**
	 * Answer wb_gam_can_view_public_profile with BuddyNext's profile privacy.
	 *
	 * Gamification's own answer ($allowed) comes from switches a BuddyNext member
	 * never sees, so it is replaced, not combined. Self and administrators are
	 * allowed by wb-gamification before this filter runs.
	 *
	 * @param bool $allowed   Gamification's own answer (unused on BuddyNext sites).
	 * @param int  $target_id Member whose data would be shown.
	 * @param int  $viewer_id Viewer (0 for a visitor).
	 * @return bool
	 */
	public function can_view_public_profile( $allowed, $target_id, $viewer_id = 0 ): bool { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed
		return self::can_view_standing( (int) $target_id, (int) $viewer_id );
	}

	/**
	 * The viewer's own place on a board: the site board, or a Space board.
	 *
	 * A Space board ranks only that Space's members, so a member gets their place
	 * among them and anyone else gets none: their site-wide rank would read as a
	 * place on a board they are not on.
	 *
	 * @param int    $viewer_id Viewer.
	 * @param string $period    Engine period (all, month, week).
	 * @param int    $space_id  Space board, 0 for the site board.
	 * @return array<string,mixed> The engine's `{rank, points, ...}`, or empty for no place.
	 */
	public static function viewer_rank( int $viewer_id, string $period, int $space_id = 0 ): array {
		if ( $viewer_id <= 0 ) {
			return array();
		}
		if ( 0 === $space_id ) {
			return function_exists( 'wb_gam_get_user_rank' ) ? (array) wb_gam_get_user_rank( $viewer_id, $period ) : array();
		}
		$scoped = array( 'WBGam\\Engine\\LeaderboardEngine', 'get_user_rank' );
		if ( ! is_callable( $scoped ) || ! buddynext_service( 'space_members' )->is_member( $space_id, $viewer_id ) ) {
			return array();
		}
		return (array) call_user_func( $scoped, $viewer_id, $period, self::SPACE_SCOPE, $space_id );
	}

	/**
	 * Whether a viewer may see a member's gamification standing (points, badges,
	 * rank, kudos). The one answer every BuddyNext gamification surface uses: the
	 * member's BuddyNext profile privacy, which also honours blocks.
	 *
	 * Fails CLOSED: without the privacy service there is no honest answer, and a
	 * boot-order regression must not turn a hidden profile public.
	 *
	 * @param int      $member_id Member whose standing would be shown.
	 * @param int|null $viewer_id Viewer; defaults to the current user.
	 * @return bool
	 */
	public static function can_view_standing( int $member_id, ?int $viewer_id = null ): bool {
		$viewer_id = $viewer_id ?? get_current_user_id();
		if ( $member_id <= 0 ) {
			return false;
		}
		if ( $viewer_id === $member_id ) {
			return true;
		}
		$privacy = function_exists( 'buddynext_service' ) ? buddynext_service( 'privacy' ) : null;
		if ( ! $privacy instanceof \BuddyNext\SocialGraph\PrivacyService ) {
			return false;
		}
		return $privacy->can_view_profile( $viewer_id, $member_id );
	}

	/**
	 * Whether a viewer may see a member's points, rank and level.
	 *
	 * The member's "Show my level and points on my profile" choice (WB Gamification, Settings > My preferences)
	 * decides it: switched off, only the member (and an administrator) sees them. Gamification 1.7.1+ answers
	 * that through wb_gam_can_view_standing(), which BuddyNext asks; older versions are read directly. The
	 * profile privacy answer in can_view_standing() still applies first. Badges and kudos are not points, so
	 * they follow can_view_standing() alone.
	 *
	 * @since 1.3.0
	 *
	 * @param int      $member_id Member whose points would be shown.
	 * @param int|null $viewer_id Viewer; defaults to the current user.
	 * @return bool
	 */
	public static function can_view_points( int $member_id, ?int $viewer_id = null ): bool {
		$viewer_id = $viewer_id ?? get_current_user_id();
		if ( ! self::can_view_standing( $member_id, $viewer_id ) ) {
			return false;
		}
		if ( $viewer_id === $member_id ) {
			return true;
		}
		// Gamification owns the rule (1.7.1+). Its function answers for the current viewer only, so another
		// viewer falls through to the preference read below.
		if ( function_exists( 'wb_gam_can_view_standing' ) && get_current_user_id() === $viewer_id ) {
			return (bool) wb_gam_can_view_standing( $member_id );
		}
		// Older Gamification: an administrator or moderator keeps seeing it; the member's choice hides it from everyone else.
		if ( ! class_exists( '\\WBGam\\Engine\\MemberPrefs' ) || buddynext_service( 'roles' )->can_moderate_site( $viewer_id ) ) {
			return true;
		}

		return (bool) \WBGam\Engine\MemberPrefs::get( $member_id )['show_rank'];
	}

	/**
	 * Open a WB Gamification bell row on the member's own profile tab for it.
	 *
	 * The plugin links every row to the profile front page; BuddyNext owns the tabs
	 * (Achievements, Kudos, Points), so the tab is chosen here by type. A reward row
	 * keeps the plugin's own link (its rewards hub).
	 *
	 * @param string              $url       URL so far.
	 * @param string              $type      Notification type.
	 * @param int                 $actor_id  Actor (unused).
	 * @param int                 $object_id Object id (unused).
	 * @param array<string,mixed> $data      Row data (unused).
	 * @param int                 $viewer    The row's recipient; the current member when not given.
	 * @return string
	 */
	public function filter_notification_url( $url, string $type, int $actor_id, int $object_id, array $data, int $viewer = 0 ): string {
		unset( $actor_id, $object_id, $data );
		// The recipient, never the request's member: a push or email is composed while
		// the sender is signed in.
		$viewer = $viewer > 0 ? $viewer : get_current_user_id();
		if ( ! isset( self::NOTIFICATION_TABS[ $type ] ) || $viewer <= 0 ) {
			return (string) $url;
		}
		return self::profile_tab_url( $viewer, self::NOTIFICATION_TABS[ $type ] );
	}

	/**
	 * A member's gamification profile tab, or their profile when the owner turned the tabs off.
	 *
	 * The Achievements, Kudos and Points tabs exist only while the Gamification
	 * navigation switch is on; a link to one of them with the switch off is a dead page.
	 *
	 * @param int    $member_id Member.
	 * @param string $tab       Tab slug (achievements, kudos, points).
	 * @return string
	 */
	private static function profile_tab_url( int $member_id, string $tab ): string {
		$profile = trailingslashit( \BuddyNext\Core\PageRouter::profile_url( $member_id ) );
		return buddynext_integration_enabled( 'gamification', 'nav' ) ? $profile . $tab . '/' : $profile;
	}

	/**
	 * WB Gamification's hub page (leaderboard, rewards), or '' when unset.
	 *
	 * @return string
	 */
	public static function hub_url(): string {
		$page_id = (int) get_option( 'wb_gam_hub_page_id', 0 );
		if ( $page_id <= 0 || 'publish' !== get_post_status( $page_id ) ) {
			return '';
		}
		return (string) get_permalink( $page_id );
	}

	/**
	 * Scope type BuddyNext answers for wb-gamification: a board limited to one space's members.
	 */
	public const SPACE_SCOPE = 'bn_space';

	/**
	 * Whether this site can show space leaderboards at all.
	 *
	 * Needs wb-gamification's scoped, paged board (LeaderboardEngine::get_leaderboard_page(),
	 * 1.6.5+) and the owner's site-wide Gamification switch.
	 *
	 * @return bool
	 */
	public static function space_leaderboards_available(): bool {
		return is_callable( array( 'WBGam\\Engine\\LeaderboardEngine', 'get_leaderboard_page' ) )
			&& buddynext_integration_enabled( 'gamification', 'nav' );
	}

	/**
	 * Whether a space shows its Leaderboard tab (the space owner's switch, on by default).
	 *
	 * @param int $space_id Space ID.
	 * @return bool
	 */
	public static function space_leaderboard_on( int $space_id ): bool {
		return $space_id > 0
			&& self::space_leaderboards_available()
			&& (bool) buddynext_get_space_field( $space_id, 'gamification_leaderboard_tab' );
	}

	/**
	 * Whether a viewer may read a space's leaderboard: the tab is on and they may see the space's member list.
	 *
	 * Same gate as the roster (SpaceVisibility::can_view_roster()). Call it before asking the engine
	 * for a space board; the engine's own caches are not per viewer.
	 *
	 * @param int      $space_id  Space ID.
	 * @param int|null $viewer_id Viewer; defaults to the current user.
	 * @return bool
	 */
	public static function viewer_can_see_space_board( int $space_id, ?int $viewer_id = null ): bool {
		if ( ! self::space_leaderboard_on( $space_id ) ) {
			return false;
		}
		$space = buddynext_service( 'spaces' )->get( $space_id );
		return \BuddyNext\Spaces\SpaceVisibility::can_view_roster( $space, $viewer_id ?? get_current_user_id() );
	}

	/**
	 * Refuse the partner's public leaderboard routes for a space board the viewer may not read.
	 *
	 * @param mixed            $result  Result so far.
	 * @param \WP_REST_Server  $server  Server (unused).
	 * @param \WP_REST_Request $request Request.
	 * @return mixed
	 */
	public function gate_space_board_rest( $result, $server, $request ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- $server is part of the rest_pre_dispatch signature.
		if ( null !== $result || 0 !== strpos( (string) $request->get_route(), '/wb-gamification/v1/leaderboard' )
			|| self::SPACE_SCOPE !== (string) $request->get_param( 'scope_type' )
			|| self::viewer_can_see_space_board( (int) $request->get_param( 'scope_id' ) ) ) {
			return $result;
		}
		return new \WP_Error( 'rest_forbidden', __( 'You cannot see this leaderboard.', 'buddynext' ), array( 'status' => rest_authorization_required_code() ) );
	}

	/**
	 * Resolve a space leaderboard scope to the members who may appear on it.
	 *
	 * Hooked on wb-gamification's `wb_gam_leaderboard_scope_user_ids`. Ranking stays
	 * on site-wide points (owner decision 2026-10-02); the space only limits WHO is
	 * listed. An empty list means an empty board - the engine never widens an empty
	 * scope to the whole site - so this returns nothing when the space has the tab off.
	 *
	 * The answer is the same for every viewer on purpose: the engine caches a board's total and pages
	 * by board, not by viewer, so a viewer-dependent answer served one viewer's list to the next.
	 * Who may read the board is checked before the engine is called (viewer_can_see_space_board(),
	 * the board template and gate_space_board_rest(), which closes the public
	 * /wb-gamification/v1/leaderboard route as a way to list a private or secret space's members).
	 *
	 * ponytail: the engine filters by `user_id IN (...)`; fine for spaces in the thousands, a JOIN-based
	 * scope in the engine is the upgrade for far larger ones.
	 *
	 * @param mixed  $user_ids   Ids resolved so far.
	 * @param string $scope_type Scope type.
	 * @param int    $scope_id   Scope id (space id for ours).
	 * @return mixed
	 */
	public function space_scope_user_ids( $user_ids, $scope_type, $scope_id ) {
		if ( self::SPACE_SCOPE !== (string) $scope_type ) {
			return $user_ids;
		}

		$space_id = (int) $scope_id;
		if ( ! self::space_leaderboard_on( $space_id ) ) {
			return array();
		}

		$members = buddynext_service( 'space_members' );
		$ids     = array();
		$offset  = 0;
		do {
			$page    = (array) $members->get_member_ids( $space_id, 0, 1000, $offset );
			$fetched = count( $page );
			$ids     = array_merge( $ids, array_map( 'intval', $page ) );
			$offset += 1000;
		} while ( 1000 === $fetched );

		return $ids;
	}

	/**
	 * Whether the owner handed the community leaderboard to Jetonomy
	 * (WB Gamification > Settings > Appearance > Community Leaderboard).
	 *
	 * Then BuddyNext shows no leaderboard of its own: no rail item, no menu
	 * entry, and /activity/leaderboard/ goes to Jetonomy's board, so members
	 * never see two competing rankings (card 10344451935).
	 *
	 * @return bool
	 */
	public static function leaderboard_deferred(): bool {
		return '' !== self::deferred_leaderboard_url();
	}

	/**
	 * Jetonomy's leaderboard URL when the leaderboard is handed to Jetonomy,
	 * otherwise an empty string.
	 *
	 * @return string
	 */
	public static function deferred_leaderboard_url(): string {
		if ( ! function_exists( 'wb_gam_leaderboard_deferred_to_jetonomy' )
			|| ! function_exists( '\\Jetonomy\\route_url' )
			|| ! wb_gam_leaderboard_deferred_to_jetonomy()
		) {
			return '';
		}
		return (string) \Jetonomy\route_url( 'leaderboard' );
	}

	/**
	 * Rename WB Gamification's core-actions category for members.
	 *
	 * @param string $label Label from WB Gamification.
	 * @param string $slug  Category slug.
	 * @return string
	 */
	public function category_label( $label, $slug ): string {
		return 'wordpress' === strtolower( (string) $slug ) ? __( 'Getting started', 'buddynext' ) : (string) $label; // phpcs:ignore WordPress.WP.CapitalPDangit.MisspelledInText -- the engine's category slug.
	}

	/**
	 * Point wb-gamification's standalone /u/ profile at the BuddyNext profile.
	 *
	 * @param string $url     wb-gamification's default (empty = render own page).
	 * @param int    $user_id Profile owner.
	 * @return string BuddyNext profile URL, or the incoming default if unresolvable.
	 */
	public function profile_redirect_url( $url, $user_id ): string {
		return $this->resolve_profile_redirect( $url, $user_id );
	}

	/**
	 * Resolve a member's BuddyNext profile URL for a partner redirect filter,
	 * falling back to the partner's own default when it cannot be resolved.
	 *
	 * Shared by profile_redirect_url() and badge_share_redirect_url(): both
	 * partner filters answer the same question (send this user to their BN
	 * profile, else leave the partner default alone) with different @param docs.
	 *
	 * @param string $url     The partner's default URL (empty = render own page).
	 * @param int    $user_id Profile/badge owner.
	 * @return string BuddyNext profile URL, or the incoming default if unresolvable.
	 */
	private function resolve_profile_redirect( $url, $user_id ): string {
		$uid = (int) $user_id;
		if ( $uid <= 0 ) {
			return (string) $url;
		}

		$bn_profile = \BuddyNext\Core\PageRouter::profile_url( $uid );
		return '' !== $bn_profile ? $bn_profile : (string) $url;
	}

	/**
	 * Redirect wb-gamification's badge-share fallback to the BuddyNext profile.
	 *
	 * @param string $url     wb-gamification's default redirect URL.
	 * @param int    $user_id Badge owner.
	 * @return string BuddyNext profile URL, or the partner default if unresolvable.
	 */
	public function badge_share_redirect_url( $url, $user_id ): string {
		return $this->resolve_profile_redirect( $url, $user_id );
	}

	/**
	 * Source the member's active days from wb-gamification: every site-local day
	 * with any points in the window. The greeting card's 7-day strip and "best
	 * this month" are computed from this list, so they agree with the streak
	 * number canonical_streak() takes from the same engine.
	 *
	 * @param mixed $dates   Null (BuddyNext computes) or a date list from another filter.
	 * @param int   $user_id Member.
	 * @param int   $window  Lookback in days.
	 * @return mixed List of 'Y-m-d' dates, or the incoming value when the engine is absent.
	 */
	public function canonical_active_dates( $dates, int $user_id, int $window = 30 ) {
		if ( $user_id <= 0 || ! function_exists( 'wb_gam_get_contribution_data' ) ) {
			return $dates;
		}
		// Days with any points in the window, site-local like StreakService's "today".
		return array_keys( wb_gam_get_contribution_data( $user_id, $window ) );
	}

	/**
	 * Defer the member's current streak to wb-gamification.
	 *
	 * Only the CURRENT streak is mapped. wb-gamification's `longest_streak` is an
	 * all-time record, which is not what `buddynext_user_activity_best_month_streak`
	 * asks for (the best run within a month) -- mapping it would trade one wrong
	 * number for another, so that filter is deliberately left alone. "Best this
	 * month" still agrees, because it is computed from canonical_active_dates().
	 *
	 * @param int $streak  BuddyNext's inline-computed streak.
	 * @param int $user_id Member whose streak is being resolved.
	 * @return int Canonical current streak in days.
	 */
	public function canonical_streak( int $streak, int $user_id ): int {
		if ( $user_id <= 0 || ! function_exists( 'wb_gam_get_user_streak' ) ) {
			return $streak;
		}

		$data = wb_gam_get_user_streak( $user_id );

		// Fall back to BN's own figure if the engine has no row for this member yet,
		// rather than showing a hard 0 to someone who has been posting all week.
		return isset( $data['current_streak'] ) ? (int) $data['current_streak'] : $streak;
	}

	/**
	 * Hold gamification toasts on BuddyNext's sign-up, verify and onboarding
	 * screens (the auth and onboarding hubs).
	 *
	 * @param bool $hold Whether another host already holds toasts here.
	 * @return bool
	 */
	public function hold_toasts_on_entry_screens( $hold ): bool {
		return (bool) $hold || in_array( (string) get_query_var( 'bn_hub', '' ), array( 'auth', 'onboarding' ), true );
	}

	/**
	 * Suppress EVERY gamification "skip" toast. Members are never told they earned
	 * no points.
	 *
	 * A skip is the engine saying "this action did not award points" — a cooldown, a
	 * daily cap, a weekly cap. In every one of those cases the member's ACTION
	 * SUCCEEDED. They posted, they reacted, they commented. The only thing that did
	 * not happen is an invisible points increment they never asked about.
	 *
	 * Interrupting them to say "You've hit your daily limit for this action. Resets
	 * tomorrow." tells them nothing they can act on, reads like their action FAILED
	 * when it did not, and — because a capped member keeps acting — it fires again and
	 * again. QA saw it stacked dozens deep across every page. A points cap is an
	 * anti-farming guard; it is our business, not the member's.
	 *
	 * This used to drop ONLY the `cooldown` reason, and deliberately let the daily and
	 * weekly cap notices through as "informative". They are not informative. They are
	 * nagging, and there is nothing the member can do about them. All three are now
	 * silent. (Varun, 2026-07-11: "we should not display any stale or hit limit message
	 * in the first place".)
	 *
	 * The engine calls `wb_gam_toast_data` for every toast before queueing and treats
	 * an empty array as "do not show". POSITIVE toasts — points earned, badge awarded,
	 * level up — pass through untouched: those are the ones worth interrupting for.
	 *
	 * Note this is enforced HERE rather than relying on wb-gamification's own
	 * `wb_gam_award_skip_toast_reasons` default: BuddyNext owns the member's UX, and it
	 * must not depend on a partner plugin's default staying the way we like it.
	 *
	 * @param array $event   Toast event data (type, reason, message, …).
	 * @param int   $user_id Member who would see the toast.
	 * @return array The event, or an empty array to suppress it.
	 */
	public function suppress_cooldown_toast( $event, $user_id ): array {
		$event = is_array( $event ) ? $event : array();

		if ( 'skip' !== ( $event['type'] ?? '' ) ) {
			return $event;
		}

		/**
		 * Allow re-enabling a gamification skip toast (cooldown / daily cap / weekly cap).
		 *
		 * Default false: a member is never told that an action they successfully
		 * performed earned them no points. An owner whose community genuinely wants
		 * cap feedback can switch a specific reason back on.
		 *
		 * @since 1.0.8
		 *
		 * @param bool   $show    Whether to show the skip toast (default false — silent).
		 * @param array  $event   The toast event.
		 * @param int    $user_id Member who would see the toast.
		 * @param string $reason  Skip reason: cooldown | daily_cap | weekly_cap.
		 */
		$show = (bool) apply_filters(
			'buddynext_gamification_show_skip_toast',
			false,
			$event,
			(int) $user_id,
			(string) ( $event['reason'] ?? '' )
		);

		return $show ? $event : array();
	}

	/**
	 * Post a feed activity when a member SHARES a credential badge.
	 *
	 * Real hook: `wb_gam_badge_shared( int $user_id, string $badge_id )` — fired only
	 * when the member presses Share, so this never publishes before consent. The badge
	 * definition (name + is_credential) is resolved from the member's own badges via
	 * the partner's public getter, since the share hook carries only the id.
	 *
	 * Reversible: a card a prior unshare WITHDREW (set to 'draft') is RESTORED here —
	 * same id, date, reactions and comments — rather than minting a new one, so a
	 * share -> unshare -> re-share cycle keeps its engagement. One card per member and badge,
	 * found by its badge, so a handle change in between does not mint a second one.
	 *
	 * @param int    $user_id  Member who shared the badge.
	 * @param string $badge_id Badge slug.
	 * @return void
	 */
	public function on_badge_shared_activity( int $user_id, string $badge_id ): void {
		if ( $user_id <= 0 || '' === $badge_id ) {
			return;
		}
		// Owner control: respect the Gamification activity toggle (Integrations).
		if ( ! buddynext_integration_enabled( 'gamification', 'feed' ) ) {
			return;
		}

		$def = $this->badge_definition( $user_id, $badge_id );
		// Gated to credential badges so tiny participation badges never spam the feed.
		if ( null === $def || empty( $def['is_credential'] ) ) {
			return;
		}
		$name = isset( $def['name'] ) ? (string) $def['name'] : '';
		if ( '' === $name ) {
			return;
		}

		$url = $this->badge_activity_url( $badge_id, $user_id );
		/* translators: %s: badge name. */
		$content = sprintf( __( 'earned the %s badge', 'buddynext' ), $name );
		// What the badge is for and its artwork, so the feed and Explore cards
		// show the achievement rather than a bare name.
		$excerpt = (string) ( $def['description'] ?? '' );
		// A badge is earned, not shared: it never notifies a whole Space.
		$meta = array_merge(
			'' !== (string) ( $def['image_url'] ?? '' ) ? array( 'image' => esc_url_raw( (string) $def['image_url'] ) ) : array(),
			array(
				'notify_space' => false,
				'facts'        => $this->badge_facts( $user_id ),
			)
		);

		// One card per badge: bring back the one already there, even if it was written
		// under an earlier profile handle, and point it at the profile as it is now.
		$stored = $this->badge_card_urls( $badge_id, $user_id );
		if ( array() !== $stored ) {
			$keep = in_array( $url, $stored, true ) ? $url : $stored[0];
			IntegrationActivity::restore( $keep, 'badge' );
			if ( $keep !== $url ) {
				IntegrationActivity::rewrite( $keep, 'badge', $content, $url, $name, $excerpt, $meta );
			}
			return;
		}
		IntegrationActivity::publish( $user_id, $content, $url, $name, 'badge', $excerpt, 0, $meta );
	}

	/**
	 * Remove the shared-badge cards of a badge definition that was deleted.
	 *
	 * Real hook: `wb_gam_badge_deleted( string $badge_id, int[] $user_ids, array $def )`,
	 * fired after WB Gamification deletes the definition and every earned copy.
	 * A real delete, so the cards are removed, not withdrawn.
	 *
	 * @param string $badge_id Badge slug.
	 * @param int[]  $user_ids Members who had earned it.
	 * @return void
	 */
	public function on_badge_deleted( string $badge_id, array $user_ids = array() ): void {
		if ( '' === $badge_id ) {
			return;
		}
		// ponytail: one indexed card lookup per holder, in a rare admin action where
		// WB Gamification has just deleted as many rows itself. A text-id
		// remove_by_meta() would make it one query if badges ever get very large.
		foreach ( array_unique( array_map( 'intval', $user_ids ) ) as $user_id ) {
			foreach ( $this->badge_card_urls( $badge_id, $user_id ) as $url ) {
				IntegrationActivity::remove( $url, 'badge' );
			}
		}
	}

	/**
	 * Withdraw a member's shared-badge card when they UNSHARE it, or when the credential behind it expires.
	 *
	 * Real hooks: `wb_gam_badge_unshared( int $user_id, string $badge_id )` and `wb_gam_credential_expired( int $user_id, string $badge_id, string $expired_at )`, the third argument unused. Withdraws
	 * the card reversibly (to 'draft', hidden from every feed but its row, date and
	 * comments preserved) rather than deleting it, so a later re-share restores this
	 * exact card. A no-op when no card exists for the badge (a non-credential badge, or
	 * one shared while the feed toggle was off).
	 *
	 * @param int    $user_id  Member who unshared the badge.
	 * @param string $badge_id Badge slug.
	 * @return void
	 */
	public function on_badge_unshared_activity( int $user_id, string $badge_id ): void {
		if ( $user_id <= 0 || '' === $badge_id ) {
			return;
		}
		foreach ( $this->badge_card_urls( $badge_id, $user_id ) as $url ) {
			IntegrationActivity::withdraw( $url, 'badge' );
		}
	}

	/**
	 * The member's points and level when they shared the badge, as the card's facts.
	 *
	 * The member's level now; a card also stores it when shared, for the app and for a partner that is off.
	 *
	 * @param int $user_id Member.
	 * @return array<int,array{icon:string,text:string}>
	 */
	private function badge_facts( int $user_id ): array {
		$facts = array();
		if ( function_exists( 'wb_gam_get_user_level' ) ) {
			$level = wb_gam_get_user_level( $user_id );
			if ( is_array( $level ) && '' !== trim( (string) ( $level['name'] ?? '' ) ) ) {
				$facts[] = array(
					'icon' => 'award',
					'text' => (string) $level['name'],
				);
			}
		}
		return $facts;
	}

	/**
	 * Answer `buddynext_card_live` for badge cards: the level the member holds now, the badge's current name and its current address.
	 *
	 * A card made when the member held one level otherwise kept saying it after a promotion, and kept a renamed
	 * badge's old name. One read for the whole page, not one per member: every member's level name comes from the
	 * partner's own cached `wb_gam_level_name` user meta, primed for all of them in one query (the same field the
	 * partner's member lists read, kept current by its own engine), and a badge's name from its definition, memoised
	 * per distinct badge.
	 *
	 * @since 1.3.0
	 *
	 * @param array<int,array> $answers Answers so far.
	 * @param string           $type    Card post type.
	 * @param array<int,array> $cards   Post id => stored link meta plus user_id.
	 * @return array<int,array>
	 */
	public function live_badge_cards( array $answers, string $type, array $cards ): array {
		if ( 'badge' !== $type ) {
			return $answers;
		}
		$partner = class_exists( 'WBGam\\Engine\\BadgeEngine' );

		$user_ids = array();
		foreach ( $cards as $meta ) {
			$user_id = (int) ( $meta['user_id'] ?? 0 );
			if ( $user_id > 0 ) {
				$user_ids[ $user_id ] = $user_id;
			}
		}
		if ( array() === $user_ids ) {
			return $answers;
		}
		update_meta_cache( 'user', array_values( $user_ids ) );

		foreach ( $cards as $post_id => $meta ) {
			$user_id = (int) ( $meta['user_id'] ?? 0 );
			if ( $user_id <= 0 ) {
				continue;
			}
			$answer = array();

			// The address as it is now: the member's current handle, and the profile itself
			// when the owner turned the Achievements tab off (a stored link would be a dead page).
			if ( preg_match( '/#badge-([^#?\/]+)$/', (string) ( $meta['url'] ?? '' ), $m ) ) {
				$answer['url'] = $this->badge_activity_url( rawurldecode( $m[1] ), $user_id );
			}

			// A level that cannot be read leaves the stored one showing instead of blanking the card.
			$level = $partner ? trim( (string) get_user_meta( $user_id, 'wb_gam_level_name', true ) ) : '';
			if ( '' !== $level ) {
				$answer['facts'] = array(
					array(
						'icon' => 'award',
						'text' => $level,
					),
				);
			}

			$def = self::badge_def_for_url( (string) ( $meta['url'] ?? '' ) );
			if ( is_array( $def ) && '' !== (string) ( $def['name'] ?? '' ) ) {
				$answer['title'] = (string) $def['name'];
			}

			if ( array() !== $answer ) {
				$answers[ (int) $post_id ] = $answer;
			}
		}
		return $answers;
	}

	/**
	 * Leave the points total off a badge card, including the cards that stored one.
	 *
	 * @since 1.3.0
	 *
	 * @param array<int,array{icon:string,text:string}> $facts The card's facts.
	 * @param string                                    $type  Card post type.
	 * @param array<string,mixed>                       $link_meta The card's stored link meta plus `user_id` (the member it is about).
	 * @return array<int,array{icon:string,text:string}>
	 */
	public function drop_points_fact( array $facts, string $type, array $link_meta = array() ): array {
		if ( 'badge' !== $type ) {
			return $facts;
		}
		// The level is points standing: leave it off for a viewer the member's "Show my level and points" choice hides it from.
		$member    = (int) ( $link_meta['user_id'] ?? 0 );
		$hide_rank = $member > 0 && ! self::can_view_points( $member );

		return array_values(
			array_filter(
				$facts,
				static fn( $fact ): bool => ! ( is_array( $fact ) && ( 'zap' === ( $fact['icon'] ?? '' ) || ( $hide_rank && 'award' === ( $fact['icon'] ?? '' ) ) ) )
			)
		);
	}

	/**
	 * The member's own row for one badge (carries `name` + `is_credential`), or null.
	 *
	 * Resolved through the partner's public getter — never a direct table read — and
	 * scoped to badges the member actually holds, so it also confirms the share is for
	 * a real, earned badge.
	 *
	 * @param int    $user_id  Member.
	 * @param string $badge_id Badge slug.
	 * @return array<string,mixed>|null
	 */
	private function badge_definition( int $user_id, string $badge_id ): ?array {
		if ( ! function_exists( 'wb_gam_get_user_badges' ) ) {
			return null;
		}
		foreach ( (array) wb_gam_get_user_badges( $user_id ) as $badge ) {
			if ( is_array( $badge ) && isset( $badge['id'] ) && (string) $badge['id'] === $badge_id ) {
				return $badge;
			}
		}
		return null;
	}

	/**
	 * Render the 'badge' feed card via Free's typed-card seam.
	 *
	 * @param string              $html Default HTML ('' — the helper builds it).
	 * @param array<string,mixed> $args Post-body args ({ link_preview, post_content }).
	 * @return string Pre-escaped card HTML, or '' to fall back to plain text.
	 */
	public function render_feed_card( $html, $args ): string { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter
		$args = is_array( $args ) ? $args : array();
		if ( isset( $args['link_preview'] ) && is_array( $args['link_preview'] ) ) {
			$link                 = self::with_badge_details( $args['link_preview'] );
			$link['thumb']        = (string) ( $link['thumb'] ?? '' ) !== '' ? $link['thumb'] : (string) ( $link['image'] ?? '' );
			$link['desc']         = (string) ( $link['desc'] ?? '' ) !== '' ? $link['desc'] : (string) ( $link['description'] ?? '' );
			$args['link_preview'] = $link;
		}
		return IntegrationActivity::render_bridge_card( $args );
	}

	/**
	 * Explore's badge card: the same artwork and description as the feed card.
	 *
	 * @param array<string,mixed> $meta Stored link_meta.
	 * @param string              $type Post type.
	 * @return array<string,mixed>
	 */
	public function explore_card_preview( $meta, $type ): array {
		$meta = is_array( $meta ) ? $meta : array();
		return 'badge' === $type ? self::with_badge_details( $meta ) : $meta;
	}

	/**
	 * The badge definition a card's `#badge-<id>` address names, memoised per badge for the request.
	 *
	 * @param string $url Card address.
	 * @return array<string,mixed>|null The definition, or null when the address names no badge or it no longer exists.
	 */
	private static function badge_def_for_url( string $url ): ?array {
		if ( ! class_exists( 'WBGam\\Engine\\BadgeEngine' ) || ! preg_match( '/#badge-([^#?\/]+)$/', $url, $m ) ) {
			return null;
		}
		$badge_id = rawurldecode( $m[1] );
		if ( ! array_key_exists( $badge_id, self::$badge_defs_memo ) ) {
			self::$badge_defs_memo[ $badge_id ] = \WBGam\Engine\BadgeEngine::get_badge_def( $badge_id );
		}
		return self::$badge_defs_memo[ $badge_id ];
	}

	/**
	 * Fill a badge card's artwork and description from the badge itself when the
	 * card was stored without them (every card shared before 1.2.6).
	 *
	 * The badge id is the `#badge-<id>` fragment badge_activity_url() writes.
	 * Cards that already carry both fields are returned untouched, so a card
	 * shared from 1.2.6 on costs nothing here.
	 *
	 * ponytail: one primary-key lookup per distinct old badge per request (memoised);
	 * a one-off backfill can replace this if old cards ever dominate a feed.
	 *
	 * @param array<string,mixed> $meta Card link data (url, image, description, ...).
	 * @return array<string,mixed>
	 */
	private static function with_badge_details( array $meta ): array {
		$image = (string) ( $meta['image'] ?? $meta['thumb'] ?? '' );
		$desc  = (string) ( $meta['description'] ?? $meta['desc'] ?? '' );
		if ( ( '' !== $image && '' !== $desc ) || ! class_exists( 'WBGam\Engine\BadgeEngine' ) ) {
			return $meta;
		}
		$def = self::badge_def_for_url( (string) ( $meta['url'] ?? '' ) );
		if ( ! is_array( $def ) ) {
			return $meta;
		}
		if ( '' === $image && '' !== (string) ( $def['image_url'] ?? '' ) ) {
			$meta['image'] = esc_url_raw( (string) $def['image_url'] );
		}
		if ( '' === $desc && '' !== (string) ( $def['description'] ?? '' ) ) {
			$meta['description'] = (string) $def['description'];
		}
		return $meta;
	}

	/**
	 * The links of every card this member has for one badge, whatever their handle was when it was written.
	 *
	 * The card's address starts with the member's profile URL, which changes with the handle; the
	 * `#badge-<id>` tail does not. Share, unshare and delete all find the card through here.
	 *
	 * @param string $badge_id Badge slug.
	 * @param int    $user_id  Member.
	 * @return string[]
	 */
	private function badge_card_urls( string $badge_id, int $user_id ): array {
		if ( $user_id <= 0 || '' === $badge_id ) {
			return array();
		}
		return ( new \BuddyNext\Feed\PostService() )->link_urls_by_member_suffix( 'badge', $user_id, '#badge-' . rawurlencode( $badge_id ) );
	}

	/**
	 * Feed-card link for an earned badge — the member's own BuddyNext Achievements
	 * tab, NOT wb-gamification's public share page.
	 *
	 * The badge already lives on the member's profile here — this IS their
	 * profile — so BuddyNext needs no separate "share" step to surface it, and
	 * wb-gamification's share page is gated to publicly-shared badges (an un-shared
	 * badge there 404s / redirects to the profile anyway). Linking to the
	 * Achievements tab lands on a surface that always exists at award time
	 * (the tab shows whenever the member has standing) and that BuddyNext owns.
	 *
	 * A per-badge fragment keeps the link unique so IntegrationActivity's
	 * dedup-on-link_url still stores one card per badge (a bare profile URL would
	 * collide across every badge and suppress all but the first).
	 *
	 * @param string $badge_id Badge slug.
	 * @param int    $user_id  Member.
	 * @return string
	 */
	private function badge_activity_url( string $badge_id, int $user_id ): string {
		return self::profile_tab_url( $user_id, 'achievements' ) . '#badge-' . rawurlencode( $badge_id );
	}
}
