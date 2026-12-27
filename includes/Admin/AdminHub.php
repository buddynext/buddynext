<?php // phpcs:disable WordPress.Files.FileName.NotHyphenatedLowercase,WordPress.Files.FileName.InvalidClassFileName -- PSR-4 naming used throughout this plugin.
/**
 * Admin information-architecture hub.
 *
 * Owns the BuddyNext top-level admin menu and dispatches every section
 * page to its registered tabs. Sections are declared statically below;
 * tabs are contributed by admin classes via AdminHub::register_tab().
 *
 * Empty sections are hidden from the sub-menu, so a section like
 * "Moderation" only appears once a feature registers a tab into it.
 *
 * See docs/ADMIN_IA_PLAN.md for the long-term IA shape this implements.
 *
 * @package BuddyNext\Admin
 */

declare( strict_types=1 );

namespace BuddyNext\Admin;

/**
 * Central admin menu + tab dispatcher.
 *
 * @phpstan-type BnAdminTab array{label:string, render:callable, cap:string, position:int, layout:string, badge:callable|null, icon:string, group:string, order:int, subtitle:string, action:string}
 */
class AdminHub {

	/**
	 * Top-level menu slug. Reused as the page slug of the default "Settings"
	 * section so the first BuddyNext sub-menu entry maps to the same URL the
	 * top-level click resolves to.
	 */
	private const TOP_SLUG = 'buddynext';

	/**
	 * Section page slugs retired by an IA change, mapped to the section their tabs
	 * moved to. redirect_relocated_tabs() forwards a live bookmark to the old page
	 * on to the tab's new home, so a moved section never dead-ends a saved link.
	 *
	 * @var array<string, string>
	 */
	private const RETIRED_SECTION_SLUGS = array(
		// "Moderation Tools" merged into Moderation (card 10114177928).
		'buddynext-automod' => 'automation',
	);

	/**
	 * Default sections, in sidebar order. Filterable via
	 * `bn_admin_hub_sections` so an extension can add or rename a section
	 * without editing this file.
	 *
	 * `slug` is the wp-admin `?page=` value. `top` marks the section whose
	 * slug is shared with the top-level menu (so its first tab is what
	 * shows when an admin clicks "BuddyNext" itself).
	 *
	 * @var array<string, array{slug:string, label:string, icon?:string, top?:bool}>
	 */
	private static function default_sections(): array {
		return array(
			// Get Started owns the top-level `buddynext` slug so a fresh install
			// lands on orientation (welcome + checklist + demo) instead of the
			// Settings form. Settings keeps all its tabs at its own slug below.
			// Order follows the owner's journey (card 10114177928): set up, bring in
			// people, give them places to meet, then what they do, how they hear about
			// it, keeping it healthy, and money. Configuration (Platform, Settings)
			// sits at the bottom, where owners go occasionally; Upgrade is last (it is
			// a link out).
			'get-started'          => array(
				'group' => 'home',
				'slug'  => 'buddynext',
				'label' => __( 'Get Started', 'buddynext' ),
				'icon'  => 'sparkles',
				'top'   => true,
			),
			'members'              => array(
				'group' => 'people',
				'slug'  => 'buddynext-members',
				'label' => __( 'Members', 'buddynext' ),
				'icon'  => 'users',
			),
			'spaces'               => array(
				'group' => 'community',
				'slug'  => 'buddynext-spaces',
				'label' => __( 'Spaces', 'buddynext' ),
				'icon'  => 'grid',
			),
			'engagement'           => array(
				'group' => 'community',
				'slug'  => 'buddynext-engagement',
				'label' => __( 'Engagement', 'buddynext' ),
				'icon'  => 'heart',
			),
			'notifications'        => array(
				'group' => 'messaging',
				'slug'  => 'buddynext-notifications',
				'label' => __( 'Notifications', 'buddynext' ),
				'icon'  => 'bell',
			),
			// Moderation is the daily work: Pending, Reports, Suspensions, Appeals
			// and the Log. What is set up once and then runs by itself (Rules, AI,
			// Bulk actions) sits in Automation, next to it. Owner decision, 12 Oct
			// 2026 (card 10393846782): one merged section had grown to nine tabs,
			// against the five-tab rule every other section keeps, and was the one
			// place a new owner had to hunt. This replaces the merge made on card
			// 10114177928. The reporting and auto-hide controls open Automation.
			'moderation'           => array(
				'group' => 'moderation',
				'slug'  => 'buddynext-moderation',
				'label' => __( 'Moderation', 'buddynext' ),
				'icon'  => 'shield',
			),
			'automation'           => array(
				'group' => 'moderation',
				'slug'  => 'buddynext-automation',
				'label' => __( 'Automation', 'buddynext' ),
				'icon'  => 'cpu',
			),
			'monetization'         => array(
				'group' => 'monetization',
				'slug'  => 'buddynext-monetization',
				'label' => __( 'Monetization', 'buddynext' ),
				'icon'  => 'store',
			),
			'campaigns'            => array(
				'group' => 'messaging',
				'slug'  => 'buddynext-campaigns',
				'label' => __( 'Campaigns', 'buddynext' ),
				'icon'  => 'megaphone',
			),
			// Integration Settings is its own top-level section, not a tab under
			// Platform (owner decision 3 on card 10114177928): managing the family
			// bridges is a distinct owner task from the raw platform plumbing
			// (Features, Add-ons, Tools, Webhooks, Plugin isolation). It sits next to
			// Platform, in the configuration band at the bottom.
			'integration-settings' => array(
				'group' => 'connect',
				'slug'  => 'buddynext-integration-settings',
				'label' => __( 'Integration Settings', 'buddynext' ),
				'icon'  => 'link',
			),
			'settings'             => array(
				'group' => 'settings',
				'slug'  => 'buddynext-settings',
				'label' => __( 'Settings', 'buddynext' ),
				'icon'  => 'settings',
			),
			'platform'             => array(
				'group' => 'settings',
				'slug'  => 'buddynext-platform',
				'label' => __( 'Platform', 'buddynext' ),
				'icon'  => 'layers',
			),
			'realtime'             => array(
				'group' => 'messaging',
				'slug'  => 'buddynext-realtime',
				'label' => __( 'Realtime & Push', 'buddynext' ),
				'icon'  => 'zap',
			),
			'upgrade'              => array(
				'slug'  => 'buddynext-upgrade',
				'label' => __( 'Free vs Pro', 'buddynext' ),
				'icon'  => 'rocket',
			),
		);
	}

	/**
	 * Canonical tab placement — the single source of truth for the admin
	 * information architecture. Keyed by the tab's *origin* `section:slug`
	 * (the section a registrar passes to `register_tab()`), each rule moves
	 * the tab to its final `section` and sets its sidebar `position`.
	 *
	 * This lets every admin class — free and Pro — keep registering against
	 * its own domain section while the hub arranges the final layout in one
	 * place. No section exceeds five tabs, so no screen overwhelms the owner. Two sections hold six, each
	 * the owner's call: Settings (2026-12-09: Pro's AI screen sits there) and Monetization (2026-12-16,
	 * tax and billing placement: Pro's Tax and invoices tab). bin/check-tab-cap.sh enforces all three.
	 *
	 * A site can relocate, reorder, or hide any tab from a mu-plugin via the
	 * `bn_admin_hub_tab_placement` filter — `array( 'hidden' => true )` drops
	 * a tab, a different `section`/`position` moves it — without touching code.
	 *
	 * `nav_group` shows one tab under a different top-bar group than its section's own
	 * (Add-ons and Webhooks sit in the Platform section but show under Connect). It
	 * changes only which group's rail lists the tab, never its URL.
	 *
	 * @var array<string, array{section?:string, position?:int, group?:string, nav_group?:string, hidden?:bool}>
	 */
	private const TAB_PLACEMENT = array(
		// Settings — identity & look.
		'settings:general'              => array(
			'section'  => 'settings',
			'position' => 10,
		),
		'settings:appearance'           => array(
			'section'  => 'settings',
			'position' => 20,
		),
		'settings:navigation'           => array(
			'section'  => 'settings',
			'position' => 30,
		),
		// White-label (Pro) — brand name, logo, hue, font, custom CSS, and
		// per-space branding. Placed in Settings after Navigation.
		'settings:white-label'          => array(
			'section'  => 'settings',
			'position' => 40,
		),

		// Platform — capabilities, extensibility, maintenance.
		'settings:features'             => array(
			'section'  => 'platform',
			'position' => 10,
		),
		'settings:integrations'         => array(
			'section'   => 'platform',
			'position'  => 20,
			'nav_group' => 'connect',
		),
		'settings:integration-controls' => array(
			'section'  => 'integration-settings',
			'position' => 10,
		),
		// A live bookmark to the tab's transient home under Platform (where it sat
		// earlier in the 1.2.1 IA reorg, before it earned its own section) forwards
		// to the new section via redirect_relocated_tabs(). The stable registration
		// URL (settings:integration-controls) is already covered by the settings row
		// above; this covers the platform one.
		'platform:integration-controls' => array(
			'section' => 'integration-settings',
		),
		'settings:tools'                => array(
			'section'  => 'platform',
			'position' => 40,
		),
		// Outbound webhooks sit with the other machine-to-machine delivery
		// mechanisms, not with the member-facing email surfaces. A first pass put
		// them under Notifications on the reasoning that a webhook is "a delivery
		// channel"; reading the resulting tab list settled it the other way —
		// Notifications, Email, Email Templates, Email Log are all things a MEMBER
		// receives, and Webhooks among them reads as misfiled.
		//
		// They live under Platform rather than Realtime & Push, which was the
		// first home. Realtime & Push is a Pro section that is meant to hide
		// itself when neither feature is on (see the comment above
		// 'settings:realtime'), and it can only do that at ZERO registered tabs
		// — build_menu() has no other hide rule. Free registers Webhooks
		// unconditionally, so parking it there kept an empty-in-spirit section
		// alive on every install: an owner with realtime and push off still saw
		// a "Realtime & Push" group whose entire contents was one tab that is
		// neither. Platform is where the other machine-facing surfaces already
		// live (Integrations, Tools), so the tab is at home and the Pro section
		// can hide as designed.
		'settings:webhooks'             => array(
			'section'   => 'platform',
			'position'  => 50,
			'nav_group' => 'connect',
		),

		// Members — roster, access, registration.
		'members:directory'             => array(
			'section'  => 'members',
			'position' => 10,
		),
		'members:labels'                => array(
			'section'  => 'members',
			'position' => 15,
		),
		'settings:registration'         => array(
			'section'  => 'members',
			'position' => 20,
		),
		'settings:roles'                => array(
			'section'  => 'members',
			'position' => 30,
		),
		'settings:privacy'              => array(
			'section'  => 'members',
			'position' => 40,
		),

		// Spaces.
		'spaces:directory'              => array(
			'section'  => 'spaces',
			'position' => 10,
		),
		'settings:spaces'               => array(
			'section'  => 'spaces',
			'position' => 20,
		),

		// Engagement — interaction + measurement. Insights is the single
		// measurement tab; Pro injects its analytics suite into it via the
		// buddynext_insights_after action (no separate Analytics tab).
		'growth:insights'               => array(
			'section'  => 'engagement',
			'position' => 10,
		),
		'growth:announcements'          => array(
			'section'  => 'engagement',
			'position' => 15,
		),
		'settings:social'               => array(
			'section'  => 'engagement',
			'position' => 20,
		),
		'settings:reactions'            => array(
			'section'  => 'engagement',
			'position' => 30,
		),

		// Notifications — delivery + templates.
		'settings:notifications'        => array(
			'section'  => 'notifications',
			'position' => 10,
		),
		'settings:email'                => array(
			'section'  => 'notifications',
			'position' => 20,
		),
		'settings:templates'            => array(
			'section'  => 'notifications',
			'position' => 30,
		),
		'settings:email-log'            => array(
			'section'  => 'notifications',
			'position' => 40,
		),

		// Realtime & Push (Pro). Hidden in free (no tabs register).
		'settings:realtime'             => array(
			'section'   => 'realtime',
			'position'  => 10,
			'nav_group' => 'connect',
		),
		'settings:push'                 => array(
			'section'  => 'realtime',
			'position' => 20,
		),
		'settings:push-prefs'           => array(
			'section'  => 'realtime',
			'position' => 30,
		),

		// Campaigns (Pro). Hidden in free.
		'growth:broadcasts'             => array(
			'section'  => 'campaigns',
			'position' => 10,
		),
		'growth:drip'                   => array(
			'section'  => 'campaigns',
			'position' => 20,
		),
		'growth:scheduled'              => array(
			'section'  => 'campaigns',
			'position' => 30,
		),

		// Moderation — the daily work, in the order a moderator meets it, ending
		// with the record of what was done.
		'moderation:pending'            => array(
			'section'  => 'moderation',
			'position' => 10,
		),
		'moderation:reports'            => array(
			'section'  => 'moderation',
			'position' => 20,
		),
		'moderation:suspensions'        => array(
			'section'  => 'moderation',
			'position' => 30,
		),
		'moderation:appeals'            => array(
			'section'  => 'moderation',
			'position' => 40,
		),
		'moderation:log'                => array(
			'section'  => 'moderation',
			'position' => 50,
		),

		// Automation — set up once, then it runs: the reporting and auto-hide
		// controls first (they drive the rest), then Rules and AI (Pro, hidden in
		// free) and Bulk actions. The controls are a Settings tab by registration;
		// under Settings they would have made that section the sixth-tab one.
		'settings:moderation'           => array(
			'section'  => 'automation',
			'position' => 10,
		),
		'moderation:rules'              => array(
			'section'  => 'automation',
			'position' => 20,
		),
		'moderation:ai'                 => array(
			'section'  => 'automation',
			'position' => 30,
		),
		'moderation:bulk'               => array(
			'section'  => 'automation',
			'position' => 40,
		),

		// Monetization (Pro). Hidden in free.
		'monetization:tiers'            => array(
			'section'  => 'monetization',
			'position' => 10,
		),
		'monetization:subscriptions'    => array(
			'section'  => 'monetization',
			'position' => 20,
		),
		'monetization:stripe'           => array(
			'section'  => 'monetization',
			'position' => 30,
		),
		// License — Settings, not Monetization.
		//
		// It sat under Monetization, which read as "this is part of selling
		// memberships". It is not: the licence unlocks Pro UPDATES and applies
		// whether or not a site ever turns monetization on, so an owner running a
		// free community still has one and would never look for it under a section
		// about taking payments. Settings is also where the tab is registered
		// (Free's Settings::render_license_tab) and where its own docblocks have
		// always said it lives.
		// Activation belongs with setup rather than with brand identity, and Get
		// Started held a single tab. Not a perfect home — License is also the screen
		// an owner needs years later when an update fails, and "Get Started" reads
		// as onboarding — but Settings had to lose two, and every other tab there
		// (General, Appearance, Navigation, Pages & URLs, White-label) is genuinely
		// about how the community looks and is addressed.
		'settings:license'              => array(
			'section'   => 'get-started',
			'position'  => 90,
			'nav_group' => 'settings',
		),
		// A diagnostic, so it sits with Tools and Features rather than with the
		// look-and-feel tabs it was filed among.
		'settings:plugin-isolation'     => array(
			'section'  => 'platform',
			'position' => 60,
		),
	);

	/**
	 * Cached merged section map (DEFAULT_SECTIONS + filter additions).
	 * Resolved lazily on first access so the filter sees the full plugin
	 * load order.
	 *
	 * @var array<string, array{slug:string, label:string, icon?:string, top?:bool}>|null
	 */
	private static ?array $sections_cache = null;

	/**
	 * Cached resolved tab-placement map (TAB_PLACEMENT + filter overrides).
	 *
	 * @var array<string, array{section?:string, position?:int, group?:string, hidden?:bool}>|null
	 */
	private static ?array $placement_cache = null;

	/**
	 * Tab registry. Keyed by section then tab slug.
	 *
	 * @var array<string, array<string, BnAdminTab>>
	 */
	private static array $tabs = array();

	/**
	 * Legacy page slugs mapped to the hub tab that replaced them.
	 *
	 * Keyed by the old `?page=` value; each entry is the section + tab to send it
	 * to. Populated by register_tab()'s `legacy_page` arg.
	 *
	 * @var array<string, array{section:string, tab:string}>
	 */
	private static array $legacy_pages = array();

	/**
	 * Singleton instance.
	 *
	 * @var self|null
	 */
	private static ?self $instance = null;

	/**
	 * Singleton accessor — also used by static register_tab().
	 *
	 * @return self
	 */
	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Consolidated counters for the community-admin overview.
	 *
	 * Computes the today/yesterday member and post counts (with the post
	 * day-over-day percentage), and delegates the report and pending-join totals
	 * to their owning services so the panel never assembles its own SQL.
	 * The site-wide totals (members, spaces) reuse {@see Insights::metrics()},
	 * which already caches them; this method only adds the small day-window
	 * counts the dashboard needs that Insights does not track.
	 *
	 * @return array{
	 *     members_total:int, members_new_today:int,
	 *     active_spaces:int,
	 *     posts_today:int, posts_yesterday:int, posts_pct:int,
	 *     open_reports:int, urgent_reports:int,
	 *     pending_joins:int
	 * }
	 */
	public static function overview_stats(): array {
		global $wpdb;

		$insights = new Insights();
		$metrics  = $insights->metrics();

		// "Today" is the site's day (Settings > General); the columns are UTC.
		$utc             = new \DateTimeZone( 'UTC' );
		$site_today      = new \DateTimeImmutable( 'today', wp_timezone() );
		$today_start     = $site_today->setTimezone( $utc )->format( 'Y-m-d H:i:s' );
		$yesterday_start = $site_today->modify( '-1 day' )->setTimezone( $utc )->format( 'Y-m-d H:i:s' );
		$yesterday_end   = $site_today->modify( '-1 second' )->setTimezone( $utc )->format( 'Y-m-d H:i:s' );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		$members_new_today = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->users} WHERE user_registered >= %s" . buddynext_member_scope_sql( $wpdb->users . '.ID', ' AND ' ),
				$today_start
			)
		);

		$posts_today = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->prefix}bn_posts WHERE status = 'published' AND created_at >= %s",
				$today_start
			)
		);

		$posts_yesterday = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->prefix}bn_posts WHERE status = 'published' AND created_at BETWEEN %s AND %s",
				$yesterday_start,
				$yesterday_end
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared

		$posts_pct = $posts_yesterday > 0
			? (int) round( ( ( $posts_today - $posts_yesterday ) / $posts_yesterday ) * 100 )
			: 0;

		$moderation = buddynext_service( 'moderation' );
		$spaces     = buddynext_service( 'spaces' );

		return array(
			'members_total'     => (int) ( $metrics['members_total'] ?? 0 ),
			'members_new_today' => $members_new_today,
			'active_spaces'     => (int) ( $metrics['spaces_total'] ?? 0 ),
			'posts_today'       => $posts_today,
			'posts_yesterday'   => $posts_yesterday,
			'posts_pct'         => $posts_pct,
			'open_reports'      => $moderation->count_open_reports(),
			'urgent_reports'    => $moderation->count_urgent_reports(),
			'pending_joins'     => $spaces->count_pending_joins_all(),
		);
	}

	/**
	 * Register WordPress hooks.
	 *
	 * @return void
	 */
	public function init(): void {
		add_action( 'admin_menu', array( $this, 'build_menu' ), 9 );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		// A section registered without a menu link has no menu title for WP to build
		// the <title> from, so those screens rendered as " ‹ site — WordPress".
		// Supply it from the section definition.
		add_filter( 'admin_title', array( $this, 'filter_admin_title' ), 10, 2 );
		// Keep the WP menu pointing at BuddyNext on sections that no longer carry
		// their own menu entry. Without this the whole BuddyNext menu un-highlights
		// and collapses the moment you open, say, Monetization — the owner is inside
		// the plugin and the sidebar says they are nowhere.
		add_filter( 'parent_file', array( $this, 'filter_parent_file' ) );
		add_filter( 'submenu_file', array( $this, 'filter_submenu_file' ) );
		// Send every registered legacy page slug to its hub tab. Priority 11 so it
		// runs after the admin_menu pass that registers the tabs (and therefore
		// their legacy_page declarations), but still before anything renders.
		add_action( 'admin_init', array( $this, 'redirect_legacy_pages' ), 11 );
		// Forward a stale in-section tab URL to the section the IA map relocated the
		// tab to (e.g. moderation:log -> automod:log), instead of the misroute
		// notice. Same priority-11 reasoning: tabs + placement are registered by now,
		// nothing has rendered (card 10264294456).
		add_action( 'admin_init', array( $this, 'redirect_relocated_tabs' ), 11 );
		// Hide empty-label submenu rows (Pro legacy entries) via inline
		// admin CSS — we can't `unset` them from $submenu because WP's
		// permission check (`get_plugin_page_hook()`) walks that array
		// to validate page access, and removing the entry returns a 403.
		add_action( 'admin_enqueue_scripts', array( $this, 'inject_empty_li_hide_css' ) );
		// Keep BuddyNext's own admin screens clean: clear the admin-notice hooks
		// so unrelated nags (the host theme's TGMPA "recommended plugins" notice,
		// other plugins' "set up" notices, etc.) don't crowd the settings UI. The
		// Hub renders its own save/status feedback, so it doesn't rely on the
		// core notice stream. Scoped strictly to Hub screens via is_hub_screen().
		add_action( 'in_admin_header', array( $this, 'suppress_foreign_admin_notices' ), 1 );
	}

	/**
	 * Clear admin notices on BuddyNext's own admin screens.
	 *
	 * @return void
	 */
	public function suppress_foreign_admin_notices(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen instanceof \WP_Screen || ! self::is_hub_screen( (string) $screen->id ) ) {
			return;
		}

		self::remove_foreign_admin_notices();
	}

	/**
	 * Clear every admin notice except BuddyNext's and Pro's own.
	 *
	 * Public because PRO CALLS IT. Pro shipped its own copy of this suppressor
	 * (BuddyNextPro\Admin\AdminNotices) with the same `remove_all_actions()` and
	 * therefore the same defect, on a wider screen scope - so fixing Free alone
	 * changed nothing on any site with Pro active, which is most of them. Two
	 * copies of one rule is how they came to disagree; there is now one, and Pro
	 * delegates to it.
	 *
	 * Caller decides WHETHER to suppress (each has its own screen test); this
	 * decides WHAT survives.
	 *
	 * @since 1.1.6
	 *
	 * @return void
	 */
	public static function remove_foreign_admin_notices(): void {
		foreach ( array( 'admin_notices', 'all_admin_notices', 'user_admin_notices' ) as $hook ) {
			self::remove_foreign_callbacks( $hook );
		}
	}

	/**
	 * Drop every callback on a hook except the ones BuddyNext itself registered.
	 *
	 * This used to be `remove_all_actions()`, which cannot tell foreign from our
	 * own. The intent was always to clear other people's nags - the host theme's
	 * TGMPA "recommended plugins" prompt and the like - but it also removed nine
	 * BuddyNext and Pro warnings on the exact screens those warnings are about:
	 * "no plan applies to your members" was invisible on Monetization > Plans,
	 * "your plans cannot be bought" invisible on Monetization, and the PayPal
	 * "buyers will be charged and not receive their plan" warning invisible on
	 * Gateways.
	 *
	 * That is not cosmetic. public-surface-integrity.md requires a member-facing
	 * dead end caused by owner misconfiguration to be reported to the OWNER - the
	 * member is never the error channel - and names one of those notices as the
	 * pattern to copy. Muting them on the Hub met the standard in code and not in
	 * the product.
	 *
	 * Ownership is decided by the callback's defining FILE, not its namespace. A
	 * callback may be a closure, a static string, a plain function or an object
	 * method, and only some of those carry a namespace worth reading - but all
	 * four have a file. Asking where the code lives answers correctly for every
	 * shape, and keeps working for a Pro notice, a bridge notice, or one somebody
	 * adds next year without reading this.
	 *
	 * Anything we cannot resolve is treated as foreign and removed, which keeps
	 * the original promise: an unrecognised nag does not get to stay.
	 *
	 * @since 1.1.6
	 *
	 * @param string $hook Notice hook to filter.
	 * @return void
	 */
	private static function remove_foreign_callbacks( string $hook ): void {
		global $wp_filter;

		if ( empty( $wp_filter[ $hook ] ) || ! $wp_filter[ $hook ] instanceof \WP_Hook ) {
			return;
		}

		foreach ( $wp_filter[ $hook ]->callbacks as $priority => $callbacks ) {
			foreach ( $callbacks as $callback ) {
				if ( self::callback_is_ours( $callback['function'] ) ) {
					continue;
				}

				remove_action( $hook, $callback['function'], $priority );
			}
		}
	}

	/**
	 * Whether a hook callback is defined inside BuddyNext or BuddyNext Pro.
	 *
	 * @param mixed $callback Anything WordPress accepts as a callback.
	 * @return bool
	 */
	private static function callback_is_ours( $callback ): bool {
		try {
			if ( is_string( $callback ) && false !== strpos( $callback, '::' ) ) {
				list( $class, $method ) = explode( '::', $callback, 2 );
				$file                   = ( new \ReflectionMethod( $class, $method ) )->getFileName();
			} elseif ( is_string( $callback ) ) {
				$file = ( new \ReflectionFunction( $callback ) )->getFileName();
			} elseif ( $callback instanceof \Closure ) {
				$file = ( new \ReflectionFunction( $callback ) )->getFileName();
			} elseif ( is_array( $callback ) && isset( $callback[0], $callback[1] ) ) {
				$file = ( new \ReflectionMethod( is_object( $callback[0] ) ? get_class( $callback[0] ) : (string) $callback[0], (string) $callback[1] ) )->getFileName();
			} elseif ( is_object( $callback ) && method_exists( $callback, '__invoke' ) ) {
				$file = ( new \ReflectionMethod( $callback, '__invoke' ) )->getFileName();
			} else {
				return false;
			}
		} catch ( \ReflectionException $e ) {
			// Unresolvable: treat as foreign, per the note above.
			return false;
		}

		if ( ! is_string( $file ) || '' === $file ) {
			return false;
		}

		$file = wp_normalize_path( $file );

		foreach ( self::our_directories() as $directory ) {
			if ( 0 === strpos( $file, $directory ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Directories whose code counts as ours.
	 *
	 * Pro sits beside Free rather than inside it, so its own notices would read as
	 * foreign without this - and Pro owns most of the membership warnings.
	 *
	 * @return string[] Normalised, trailing-slashed paths.
	 */
	private static function our_directories(): array {
		$free = wp_normalize_path( trailingslashit( dirname( __DIR__, 2 ) ) );

		$dirs = array( $free );

		if ( defined( 'BUDDYNEXTPRO_PLUGIN_DIR' ) ) {
			$dirs[] = wp_normalize_path( trailingslashit( (string) BUDDYNEXTPRO_PLUGIN_DIR ) );
		}

		/**
		 * Filter the directories whose admin notices survive on Hub screens.
		 *
		 * An add-on that legitimately needs to warn the owner from a Hub screen can
		 * add its own directory here rather than having its notice silently dropped.
		 *
		 * @since 1.1.6
		 *
		 * @param string[] $dirs Normalised, trailing-slashed directory paths.
		 */
		return (array) apply_filters( 'buddynext_admin_notice_owner_dirs', $dirs );
	}

	/**
	 * Add a tiny CSS rule that hides empty-label submenu rows from the
	 * BuddyNext sidebar entry only. Pro Admin classes register their
	 * legacy `?page=X` URLs with `menu_title=''` so old bookmarks resolve;
	 * those rows render as `<li><a></a></li>` and accumulate whitespace
	 * below the real sections. This rule hides them visually while
	 * leaving the page handlers + access check intact. It rides on core's
	 * admin-menu stylesheet, which every admin screen loads.
	 *
	 * @return void
	 */
	public function inject_empty_li_hide_css(): void {
		wp_add_inline_style(
			'admin-menu',
			'#toplevel_page_' . sanitize_html_class( self::TOP_SLUG ) . ' .wp-submenu li:has(> a:empty){display:none;}'
		);
	}

	/**
	 * Load the Hub stylesheet only on Hub-owned pages.
	 *
	 * @param string $hook_suffix Current admin page hook suffix.
	 * @return void
	 */
	public function enqueue_assets( string $hook_suffix ): void {
		if ( ! self::is_hub_screen( $hook_suffix ) ) {
			return;
		}
		$version    = defined( 'BUDDYNEXT_VERSION' ) ? (string) constant( 'BUDDYNEXT_VERSION' ) : '1.0.0';
		$assets_url = defined( 'BUDDYNEXT_URL' ) ? constant( 'BUDDYNEXT_URL' ) . 'assets/' : plugins_url( 'assets/', __FILE__ );
		wp_enqueue_style(
			'bn-admin-hub',
			$assets_url . 'css/bn-admin-hub.css',
			array( 'bn-base' ),
			$version
		);

		// Left-nav accordion: remembers which sidebar sections the owner expands.
		wp_enqueue_script(
			'bn-admin-hub-nav',
			$assets_url . 'js/admin/nav-accordion.js',
			array(),
			$version,
			true
		);

		// Save bar: "Unsaved changes" indicator + leave-page guard on every settings tab.
		wp_enqueue_script(
			'bn-admin-save-bar',
			$assets_url . 'js/admin/save-bar.js',
			array(),
			$version,
			true
		);
		wp_localize_script( 'bn-admin-save-bar', 'bnSaveBar', array( 'unsaved' => __( 'Unsaved changes', 'buddynext' ) ) );

		// Register every BuddyNext admin screen into WordPress core's native
		// command palette (Cmd/Ctrl+K) — no competing overlay. Indexed from the
		// AdminHub registry (Free + standalone), capability-filtered.
		if ( wp_script_is( 'wp-commands', 'registered' ) ) {
			wp_enqueue_script(
				'bn-admin-palette',
				$assets_url . 'js/admin/command-palette.js',
				array( 'wp-data', 'wp-commands', 'wp-i18n' ),
				$version,
				true
			);
			wp_set_script_translations( 'bn-admin-palette', 'buddynext', BUDDYNEXT_DIR . 'languages' );
			wp_localize_script( 'bn-admin-palette', 'bnNavIndex', AdminNavIndex::build() );
		}
	}

	/**
	 * Whether the current hook_suffix points at a Hub-owned section page.
	 *
	 * @param string $hook_suffix Hook suffix from admin_enqueue_scripts.
	 * @return bool
	 */
	public static function is_hub_screen( string $hook_suffix ): bool {
		if ( 'toplevel_page_' . self::TOP_SLUG === $hook_suffix ) {
			return true;
		}
		foreach ( self::sections() as $section ) {
			if ( str_ends_with( $hook_suffix, '_page_' . $section['slug'] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether the current admin screen may carry an owner notice: the Plugins screen or a BuddyNext screen.
	 *
	 * Owner rule: BuddyNext notices (licence, server checks) never spread across the whole of wp-admin.
	 *
	 * @return bool
	 */
	public static function is_notice_screen(): bool {
		$hook_suffix = (string) ( $GLOBALS['hook_suffix'] ?? '' );
		return 'plugins.php' === $hook_suffix || self::is_hub_screen( $hook_suffix );
	}

	/**
	 * Whether a tab is the active tab on the current hub screen — regardless of
	 * which section the tab now lives in.
	 *
	 * Registrars gate their page-specific assets on this so a tab keeps its
	 * CSS/JS no matter where the central placement map sends it. They reference
	 * only the tab slug, never a hardcoded page/section, so a future move never
	 * silently drops assets.
	 *
	 * @param string $slug Tab slug.
	 * @return bool
	 */
	public static function is_tab_active( string $slug ): bool {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only screen detection.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( (string) $_GET['page'] ) ) : '';
		if ( '' === $page ) {
			return false;
		}
		$section_key = self::instance()->section_from_slug( $page );
		if ( null === $section_key ) {
			return false;
		}
		$tabs = self::get_tabs( $section_key );
		if ( empty( $tabs ) ) {
			return false;
		}
		$active = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( (string) $_GET['tab'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		if ( '' === $active || ! isset( $tabs[ $active ] ) ) {
			$active = (string) array_key_first( $tabs );
		}
		return $active === $slug;
	}

	// ── Section / Tab API ────────────────────────────────────────────────────

	/**
	 * Resolved section map (defaults + `bn_admin_hub_sections` filter).
	 *
	 * Extensions can add a new top-level section like this:
	 *
	 *     add_filter( 'bn_admin_hub_sections', function ( $sections ) {
	 *         $sections['marketplace'] = array(
	 *             'slug'  => 'buddynext-marketplace',
	 *             'label' => __( 'Marketplace', 'my-ext' ),
	 *         );
	 *         return $sections;
	 *     } );
	 *
	 * The section appears in the sidebar only when at least one tab is
	 * registered into it.
	 *
	 * @return array<string, array{slug:string, label:string, icon?:string, top?:bool}>
	 */
	public static function sections(): array {
		if ( null !== self::$sections_cache ) {
			return self::$sections_cache;
		}
		/**
		 * Filter the admin-hub section map.
		 *
		 * @param array $sections Section key → { slug, label, top? } map.
		 */
		$filtered             = apply_filters( 'bn_admin_hub_sections', self::default_sections() );
		self::$sections_cache = is_array( $filtered ) ? $filtered : self::default_sections();
		return self::$sections_cache;
	}

	/**
	 * Resolve a section key to its wp-admin `?page=` slug.
	 *
	 * Registrars should use this (and {@see tab_url()}) instead of hard-coding a
	 * section slug, so in-tab links and post-submit redirects land back inside
	 * the Hub chrome rather than on a registrar's hidden legacy page.
	 *
	 * @param string $section Section key (e.g. 'monetization').
	 * @return string Page slug, or '' if the section is unknown.
	 */
	public static function section_slug( string $section ): string {
		$sections = self::sections();
		return isset( $sections[ $section ]['slug'] ) ? (string) $sections[ $section ]['slug'] : '';
	}

	/**
	 * Build the wp-admin URL for a Hub tab (`?page=<section>&tab=<slug>`), with
	 * optional extra query args merged in.
	 *
	 * The `$section` argument is the tab's *origin* section (what its registrar
	 * passed to {@see register_tab()}); this resolves it through the same
	 * placement map register_tab() uses, so a tab relocated to another section
	 * (e.g. growth:broadcasts → campaigns) still produces the correct page slug.
	 *
	 * @param string               $section Origin section key (e.g. 'growth').
	 * @param string               $tab     Tab slug (e.g. 'broadcasts').
	 * @param array<string, mixed> $extra   Extra query args to append.
	 * @return string Absolute admin URL; bare admin.php if the section is unknown.
	 */
	public static function tab_url( string $section, string $tab, array $extra = array() ): string {
		// Apply the canonical placement so an origin section that the IA map
		// relocates resolves to the section page the tab actually renders on.
		$rule = self::tab_placement()[ $section . ':' . $tab ] ?? null;
		if ( is_array( $rule ) && isset( $rule['section'] ) ) {
			$section = (string) $rule['section'];
		}

		$page_slug = self::section_slug( $section );
		if ( '' === $page_slug ) {
			return admin_url( 'admin.php' );
		}

		$args = array_merge(
			array(
				'page' => $page_slug,
				'tab'  => $tab,
			),
			$extra
		);

		return add_query_arg( $args, admin_url( 'admin.php' ) );
	}

	/**
	 * Resolved tab-placement map (defaults + `bn_admin_hub_tab_placement`).
	 *
	 * The map is keyed by a tab's origin `section:slug` and decides the final
	 * section, sidebar position, and visibility of every tab. A site can move,
	 * reorder, or hide any tab from a mu-plugin:
	 *
	 *     add_filter( 'bn_admin_hub_tab_placement', function ( $map ) {
	 *         $map['settings:webhooks']['hidden'] = true;          // hide a tab
	 *         $map['settings:social']['section']  = 'notifications'; // move a tab
	 *         return $map;
	 *     } );
	 *
	 * @return array<string, array{section?:string, position?:int, group?:string, hidden?:bool}>
	 */
	private static function tab_placement(): array {
		if ( null !== self::$placement_cache ) {
			return self::$placement_cache;
		}
		/**
		 * Filter the admin-hub tab-placement map.
		 *
		 * @param array $map Origin `section:slug` → { section?, position?, group?, hidden? }.
		 */
		$filtered              = apply_filters( 'bn_admin_hub_tab_placement', self::TAB_PLACEMENT );
		self::$placement_cache = is_array( $filtered ) ? $filtered : self::TAB_PLACEMENT;
		return self::$placement_cache;
	}

	/**
	 * Contribute a tab to a section.
	 *
	 * Call from a feature's `register()` method (or any code that runs before
	 * `admin_menu` priority 9). Sections with no registered tabs are hidden
	 * from the BuddyNext sub-menu.
	 *
	 * `$args` recognised keys:
	 *  - `cap`      string    Capability required (default: manage_options).
	 *  - `position` int       Lower numbers sort earlier (default 50).
	 *  - `badge`    callable  Optional `fn(): int`; when > 0 the tab renders a counter pill (queues, requests).
	 *  - `icon`     string    Lucide icon slug. Auto-mapped from tab slug when omitted.
	 *  - `group`    string    Sidebar group eyebrow (e.g. "Advanced").
	 *  - `layout`   string    'sidebar' (default) — body renders next to the section sidebar.
	 *                         'wide' — body renders edge-to-edge with a slim section-tab picker at top.
	 *                                  Use for list-detail editors that need horizontal room.
	 *  - `subtitle` string    One-line description shown in the standardized sub-header bar
	 *                         below the tab strip. Escaped with esc_html on render.
	 *  - `action`   string    Pre-built, already-escaped HTML for the sub-header's right side
	 *                         (e.g. an Export CSV form/button). Printed verbatim — the screen
	 *                         that supplies it is responsible for escaping every value inside.
	 *                         Variant convention (C6): create/primary actions (Add Label,
	 *                         Upgrade) use `.bn-btn` with `data-variant="primary"`;
	 *                         utility/export actions (Export CSV, Publish Overdue Posts Now)
	 *                         use `data-variant="secondary"`. Both use `data-size="sm"`.
	 *
	 * Back-compat: passing a capability string as the 5th arg still works.
	 *
	 * @param string                                                                                                                                                                                                                       $section Section key.
	 * @param string                                                                                                                                                                                                                       $slug    Tab slug — URL `?tab=` value.
	 * @param string                                                                                                                                                                                                                       $label   Visible tab label (already translated).
	 * @param callable                                                                                                                                                                                                                     $render  Render callback for the tab body.
	 *                                                                                       `legacy_page` names the standalone `?page=` slug this tab replaced. Declaring
	 *                                                                                       it makes AdminHub forward that slug here — see redirect_legacy_pages() for why
	 *                                                                                       that is a live flow fix and not just bookmark hygiene.
	 *
	 * @param array{cap?:string,position?:int,badge?:callable,icon?:string,group?:string,layout?:string,subtitle?:string,action?:string,legacy_page?:string,subtab_titles?:array<string,array{title:string,subtitle?:string}>}|string|null $args    Extension args, or capability string.
	 * @return void
	 */
	public static function register_tab( string $section, string $slug, string $label, callable $render, array|string|null $args = null ): void {
		if ( is_string( $args ) ) {
			$args = array( 'cap' => $args );
		}
		$args = is_array( $args ) ? $args : array();

		// Apply the canonical IA placement. The map relocates the tab to its
		// final section and sets its sidebar position, so every registrar can
		// keep passing its own domain section while the hub arranges the final
		// layout in one place. `hidden` drops the tab entirely.
		$placement = self::tab_placement();
		$rule      = $placement[ $section . ':' . $slug ] ?? null;
		if ( is_array( $rule ) ) {
			if ( ! empty( $rule['hidden'] ) ) {
				return;
			}
			if ( isset( $rule['section'] ) ) {
				$section = (string) $rule['section'];
			}
			if ( isset( $rule['position'] ) ) {
				$args['position'] = (int) $rule['position'];
			}
			// The map owns grouping: clear any registrar-supplied group unless
			// the rule sets one, so legacy "Advanced" eyebrows don't leak into
			// the flat, capped sections.
			$args['group'] = isset( $rule['group'] ) ? (string) $rule['group'] : '';
			if ( isset( $rule['nav_group'] ) ) {
				$args['nav_group'] = (string) $rule['nav_group'];
			}
		}

		if ( ! isset( self::sections()[ $section ] ) ) {
			return;
		}

		self::$tabs[ $section ][ $slug ] = array(
			'label'         => $label,
			'render'        => $render,
			'cap'           => isset( $args['cap'] ) ? (string) $args['cap'] : 'manage_options',
			'position'      => isset( $args['position'] ) ? (int) $args['position'] : 50,
			'layout'        => isset( $args['layout'] ) && 'wide' === $args['layout'] ? 'wide' : 'sidebar',
			'badge'         => isset( $args['badge'] ) && is_callable( $args['badge'] ) ? $args['badge'] : null,
			'icon'          => isset( $args['icon'] ) ? (string) $args['icon'] : self::default_icon_for( $slug ),
			'group'         => isset( $args['group'] ) ? (string) $args['group'] : '',
			'nav_group'     => isset( $args['nav_group'] ) ? (string) $args['nav_group'] : '',
			'order'         => count( self::$tabs[ $section ] ?? array() ),
			'subtitle'      => isset( $args['subtitle'] ) ? (string) $args['subtitle'] : '',
			'action'        => isset( $args['action'] ) ? (string) $args['action'] : '',
			// Nested tab slugs this tab's own page consumes via the SAME ?tab= var
			// (e.g. Members: invites, profile-fields). They are not hub tabs, so the
			// misroute guard in render_section() would otherwise flag them as broken
			// links; declaring them here tells the router the slug is valid and which
			// hub tab owns it (card 10264294727).
			'subtabs'       => isset( $args['subtabs'] ) && is_array( $args['subtabs'] ) ? array_map( 'sanitize_key', $args['subtabs'] ) : array(),
			// Heading and one-line description per nested tab, [ slug => [ 'title' => ..., 'subtitle' => ... ] ], so the
			// page's h1 names the panel being shown instead of repeating the tab's own name on every nested panel.
			'subtab_titles' => isset( $args['subtab_titles'] ) && is_array( $args['subtab_titles'] ) ? $args['subtab_titles'] : array(),
		);

		// Claim the old standalone page slug, if this tab replaced one.
		if ( ! empty( $args['legacy_page'] ) ) {
			self::$legacy_pages[ (string) $args['legacy_page'] ] = array(
				'section' => $section,
				'tab'     => $slug,
			);
		}
	}

	/**
	 * The hub address of a page registered under its old standalone slug.
	 *
	 * A link built from an old `?page=` slug (for example a feature's
	 * "Open its settings") lands on the bare legacy page, outside the BuddyNext
	 * admin layout, until redirect_legacy_pages() forwards it. Building the link
	 * from this goes straight to the tab. Empty when the slug is not a declared
	 * legacy page, so the caller can keep its own fallback.
	 *
	 * @param string $page Legacy `?page=` slug.
	 * @return string Hub tab URL, or '' when unknown.
	 */
	public static function legacy_page_url( string $page ): string {
		$page = sanitize_key( $page );
		if ( '' === $page || ! isset( self::$legacy_pages[ $page ] ) ) {
			return '';
		}
		$url = self::tab_url( self::$legacy_pages[ $page ]['section'], self::$legacy_pages[ $page ]['tab'] );
		return admin_url( 'admin.php' ) === $url ? '' : $url;
	}

	/**
	 * Send a legacy standalone admin page to the hub tab that replaced it.
	 *
	 * Every screen that moved into the hub kept its original `add_submenu_page()`
	 * registration with an empty menu title, so old bookmarks would not 404. That
	 * leaves the page reachable and rendering its body with NO hub chrome — no H1,
	 * no sub-nav, no section header — which is not a stale-bookmark curiosity but
	 * a live broken flow: 28 `admin_post_*` handlers across 10 Pro screens redirect
	 * back to their own PAGE_SLUG when they finish, so saving a drip step, adding a
	 * member label, running a bulk moderation action or removing a reaction all
	 * dropped the owner out of the admin onto a bare page.
	 *
	 * AnalyticsAdmin solved this for itself with a private redirect_legacy_page()
	 * on its own `load-` hook. The other fifteen registrars never got one, which is
	 * the recurring shape of these bugs — a correct fix applied to the one screen
	 * someone was looking at. Doing it here means the redirect exists once, covers
	 * Free and Pro alike, and a screen gets it by declaring `legacy_page` at the
	 * same moment it declares the tab. It also means the 28 handler redirects need
	 * no edit at all: they still target PAGE_SLUG, and PAGE_SLUG now forwards.
	 *
	 * Every other query arg rides along, so the flash flags those handlers append
	 * (`?success=1`, `?removed=1`, `?bnpro_tested=1`) still reach the tab body that
	 * reads them.
	 *
	 * @return void
	 */
	public function redirect_legacy_pages(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- routing a GET request by its page slug; reads only, changes no state.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( (string) $_GET['page'] ) ) : '';
		if ( '' === $page || ! isset( self::$legacy_pages[ $page ] ) ) {
			return;
		}

		$target = self::$legacy_pages[ $page ];

		// Carry every other arg through, so the flash flags the handlers append
		// still reach the tab body that reads them. Scalars only: nothing here
		// legitimately forwards an array, and refusing them keeps a crafted
		// ?foo[]=bar out of add_query_arg().
		$carry = wp_unslash( (array) $_GET );
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		unset( $carry['page'], $carry['tab'] );
		$extra = array_map( 'sanitize_text_field', array_filter( $carry, 'is_scalar' ) );

		// tab_url() owns hub URL construction, including the IA placement remap that
		// relocates a tab to the section it actually renders on — so a legacy page
		// lands on the right section even when the map has moved its tab.
		$url = self::tab_url( $target['section'], $target['tab'], $extra );

		// An unknown section makes tab_url() return bare admin.php, which would be a
		// silent dead end; and a target equal to the current request would bounce
		// forever. Either way, better to render the legacy page than to break.
		if ( admin_url( 'admin.php' ) === $url ) {
			return;
		}

		wp_safe_redirect( $url );
		exit;
	}

	/**
	 * Forward a stale in-section tab URL to where the IA map relocated the tab.
	 *
	 * The `bn_admin_hub_tab_placement` map lets a tab register against its domain
	 * section and be RELOCATED to a different section for the final layout — e.g.
	 * ModerationQueue registers ( 'moderation', 'log' ) but the map places it under
	 * `automod`, so the tab actually renders at page=buddynext-automod&tab=log. A
	 * link (or bookmark) to the pre-relocation URL page=buddynext-moderation&tab=log
	 * asks the moderation section for a tab it no longer owns, so render_section()
	 * showed the "that setting has moved" notice and fell back to the first tab. The
	 * tab still exists; only its section changed. Resolve the requested
	 * `<section>:<tab>` through the same placement map and, when it points at a
	 * different section that really registered the tab, redirect there — one seam
	 * that covers every relocated tab, not just log (card 10264294456).
	 *
	 * @return void
	 */
	public function redirect_relocated_tabs(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- routing a GET request by page/tab; reads only, changes no state.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( (string) $_GET['page'] ) ) : '';
		$tab  = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( (string) $_GET['tab'] ) ) : '';
		if ( '' === $page || '' === $tab ) {
			return;
		}

		$section = $this->section_from_slug( $page );
		if ( null === $section ) {
			return; // Not a hub section page — leave legacy-page handling to its own pass.
		}

		// Already a real tab of the requested section — nothing to forward.
		if ( isset( self::get_tabs( $section )[ $tab ] ) ) {
			return;
		}

		// A nested tab this section's own page renders, even when another section has
		// a tab of the same name (Members > Pending is not Moderation > Pending).
		foreach ( self::get_tabs( $section ) as $bn_tab_def ) {
			if ( in_array( $tab, (array) ( $bn_tab_def['subtabs'] ?? array() ), true ) ) {
				return;
			}
		}

		$rule = self::tab_placement()[ $section . ':' . $tab ] ?? null;
		if ( ! is_array( $rule ) || empty( $rule['section'] ) ) {
			// No rule under this section's name. A tab that was only ever a GUEST
			// here (registered under another section and placed in this one, as
			// Moderation's settings were) leaves no rule behind when it moves on.
			// If exactly one section holds a tab of that name now, that is where
			// the old address meant.
			$homes = array();
			foreach ( array_keys( self::sections() ) as $candidate ) {
				if ( $candidate !== $section && isset( self::get_tabs( $candidate )[ $tab ] ) ) {
					$homes[] = $candidate;
				}
			}
			if ( 1 !== count( $homes ) ) {
				return; // A genuine misroute; render_section() warns.
			}
			$rule = array( 'section' => $homes[0] );
		}

		$dest = (string) $rule['section'];
		if ( $dest === $section || ! isset( self::get_tabs( $dest )[ $tab ] ) ) {
			return; // Same section, or the tab is not actually registered there.
		}

		// Carry every other scalar arg through so flash flags still reach the body.
		$carry = wp_unslash( (array) $_GET );
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		unset( $carry['page'], $carry['tab'] );
		$extra = array_map( 'sanitize_text_field', array_filter( $carry, 'is_scalar' ) );

		// tab_url() applies the same placement remap, so passing the ORIGIN section
		// yields the destination page slug + tab. A guest tab has no rule under
		// this section, so it is addressed at its home directly.
		$url = isset( self::tab_placement()[ $section . ':' . $tab ] )
			? self::tab_url( $section, $tab, $extra )
			: add_query_arg(
				array_merge(
					array(
						'page' => (string) ( self::sections()[ $dest ]['slug'] ?? '' ),
						'tab'  => $tab,
					),
					$extra
				),
				admin_url( 'admin.php' )
			);
		if ( admin_url( 'admin.php' ) === $url ) {
			return; // Unknown section — don't bounce into a dead end.
		}

		wp_safe_redirect( $url );
		exit;
	}

	/**
	 * Per-request memo of the filtered tab-slug => icon-slug map.
	 *
	 * @var array|null
	 */
	private static ?array $default_icon_map = null;

	/**
	 * Return a sensible default Lucide icon slug for a tab whose registration
	 * didn't pass one. Falls back to a generic icon for unmapped slugs.
	 *
	 * Filterable via `bn_admin_hub_default_icon_map` so extensions can
	 * register defaults for their own tab slugs without editing this file.
	 *
	 * @param string $tab_slug Tab slug.
	 * @return string Icon slug (matches /assets/icons/{slug}.svg).
	 */
	private static function default_icon_for( string $tab_slug ): string {
		if ( null === self::$default_icon_map ) {
			/**
			 * Filter the default tab-slug → icon-slug map.
			 *
			 * @param array<string, string> $map
			 */
			self::$default_icon_map = (array) apply_filters(
				'bn_admin_hub_default_icon_map',
				array(
					// Settings section.
					'general'              => 'settings',
					'features'             => 'sparkles',
					'registration'         => 'user',
					'social'               => 'globe',
					'spaces'               => 'grid',
					'notifications'        => 'bell',
					'email'                => 'mail',
					'email-log'            => 'list',
					'moderation'           => 'shield',
					'integrations'         => 'code',
					'integration-controls' => 'eye',
					'privacy'              => 'lock',
					'appearance'           => 'palette',
					'tools'                => 'cpu',
					'roles'                => 'award',
					'webhooks'             => 'share',
					'navigation'           => 'list',
					'pages'                => 'link',
					'announcements'        => 'megaphone',
					'templates'            => 'file-text',
					'reactions'            => 'smile',
					'push'                 => 'bell',
					'push-prefs'           => 'settings',
					'realtime'             => 'zap',
					'white-label'          => 'type',
					// Members section.
					'directory'            => 'users',
					'labels'               => 'hash',
					// Moderation section.
					'rules'                => 'shield',
					'ai'                   => 'sparkles',
					'bulk'                 => 'check-double',
					'reports'              => 'flag',
					'suspensions'          => 'ban',
					'appeals'              => 'message-circle',
					'pending'              => 'clock',
					'log'                  => 'file-text',
					// Engagement / Campaigns section.
					'analytics'            => 'bar-chart',
					'insights'             => 'trending',
					'broadcasts'           => 'megaphone',
					'drip'                 => 'mail',
					'scheduled'            => 'clock',
					// Monetization section.
					'tiers'                => 'crown',
					'subscriptions'        => 'repeat-2',
					'payments'             => 'store',
					'license'              => 'award',
					'paywall'              => 'lock',
					'stripe'               => 'crown',
				)
			);
		}
		return self::$default_icon_map[ $tab_slug ] ?? 'more-horizontal';
	}

	/**
	 * Return a section's tabs, sorted by `position` then registration order.
	 *
	 * @param string $section Section key.
	 * @return array<string, BnAdminTab>
	 */
	public static function get_tabs( string $section ): array {
		$tabs = self::$tabs[ $section ] ?? array();
		if ( empty( $tabs ) ) {
			return array();
		}
		uasort(
			$tabs,
			static function ( array $a, array $b ): int {
				$cmp = $a['position'] <=> $b['position'];
				return 0 !== $cmp ? $cmp : ( $a['order'] <=> $b['order'] );
			}
		);
		return $tabs;
	}

	/**
	 * Check whether the current admin request is on a given section + tab.
	 *
	 * Lets a feature decide whether to enqueue its CSS/JS without rebuilding
	 * the page resolution logic.
	 *
	 * Pass the tab's ORIGIN section — the one given to register_tab() — exactly
	 * as you would to tab_url(). The placement map is applied here, so a tab the
	 * IA relocates still answers true on the page it actually renders on.
	 *
	 * This used to take $section at face value while tab_url() resolved it, so
	 * the same ( 'moderation', 'bulk' ) pair meant two different things: the URL
	 * builder pointed at the automod page, is_active() tested the moderation one
	 * and returned false forever. Bulk Moderation's JS therefore never enqueued,
	 * its hidden `action` field stayed empty, and Apply posted to admin-post.php
	 * with action="" — a blank page (cards 10235468087 / 10235631154). That was
	 * fixed at the call site by hardcoding the destination slug, which re-broke
	 * the moment `bn_admin_hub_tab_placement` moved the tab again. Resolve here
	 * instead, so both functions read one map.
	 *
	 * @param string $section Section key the tab was REGISTERED against.
	 * @param string $tab     Tab slug.
	 * @return bool
	 */
	public static function is_active( string $section, string $tab ): bool {
		// Same resolution tab_url() performs, for the same reason.
		$rule = self::tab_placement()[ $section . ':' . $tab ] ?? null;
		if ( is_array( $rule ) && isset( $rule['section'] ) ) {
			$section = (string) $rule['section'];
		}

		if ( ! isset( self::sections()[ $section ] ) ) {
			return false;
		}
		$expected_page = self::sections()[ $section ]['slug'];
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only screen detection.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( (string) $_GET['page'] ) ) : '';
		if ( $page !== $expected_page ) {
			return false;
		}
		$current_tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( (string) $_GET['tab'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		// Empty `?tab` means the first registered tab.
		if ( '' === $current_tab ) {
			$first = self::first_tab_slug( $section );
			return $first === $tab;
		}
		return $current_tab === $tab;
	}

	// ── Menu build ───────────────────────────────────────────────────────────

	/**
	 * Keep the BuddyNext menu highlighted on sections that have no menu entry.
	 *
	 * Trimming the WP sub-menu to a few entry points left the other sections with
	 * no menu item of their own, and WordPress highlights the menu by matching the
	 * current page against registered entries. So opening Monetization or Campaigns
	 * un-highlighted BuddyNext entirely and collapsed its sub-menu: the owner was
	 * inside the plugin while the sidebar showed them nowhere, with no way back
	 * except the hub's own rail.
	 *
	 * Pointing `parent_file` at the top-level slug restores the highlight and keeps
	 * the sub-menu open, for every hub section whether it has an entry or not.
	 *
	 * @since 1.1.5
	 *
	 * @param string $parent_file Menu slug WordPress resolved.
	 * @return string
	 */
	public function filter_parent_file( string $parent_file ): string {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- reads which
		// admin screen is being rendered so the menu can highlight it; changes nothing.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		if ( '' === $page ) {
			return $parent_file;
		}

		foreach ( self::sections() as $section ) {
			if ( (string) ( $section['slug'] ?? '' ) === $page ) {
				// Core calls get_admin_page_parent() right after this filter
				// (menu-header.php). An unlinked section sits in $submenu[''] (the
				// null-parent registration), so core found it there and reset the
				// parent to '', undoing this filter on every unlinked section.
				// Access was checked before the header, so dropping the entry here
				// changes nothing but the highlight.
				// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- removing our own hidden entry so core keeps the parent set above.
				$GLOBALS['submenu'][''] = array_filter(
					(array) ( $GLOBALS['submenu'][''] ?? array() ),
					static fn( $item ): bool => ( $item[2] ?? '' ) !== $page
				);
				return self::TOP_SLUG;
			}
		}

		return $parent_file;
	}

	/**
	 * Highlight a deep-link submenu entry (License, Add-ons) on the tab it opens, else the section's entry.
	 *
	 * Those entries link to one tab of a section, so core matched the section's page alone and lit the
	 * section's own entry (License lit Home). An entry whose URL names this page AND this tab wins.
	 *
	 * @param string|null $submenu_file Submenu slug WordPress resolved.
	 * @return string|null
	 */
	public function filter_submenu_file( $submenu_file ) {
		$item = self::deep_link_item() ?? self::section_item();
		return null === $item ? $submenu_file : (string) $item[2];
	}

	/**
	 * The submenu entry for this page's section, whichever of its tabs is open, or null.
	 *
	 * The menu lists the hub's groups, so the open tab's group is the entry to light (Webhooks lights Connect), as in
	 * the hub's own top bar. A page no group links to falls back to the entry that names it.
	 *
	 * @return array<int, mixed>|null The $submenu row.
	 */
	private static function section_item(): ?array {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- reads which admin screen is rendered; changes nothing.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		if ( '' === $page ) {
			return null;
		}
		$section = self::instance()->section_from_slug( $page );
		$groups  = null === $section ? array() : self::visible_groups();
		foreach ( null === $section ? array() : self::get_tabs( $section ) as $slug => $tab ) {
			$group = self::tab_group( $section, $tab );
			if ( ! self::is_tab_active( (string) $slug ) || ! isset( $groups[ $group ] ) ) {
				continue;
			}
			foreach ( (array) ( $GLOBALS['submenu'][ self::TOP_SLUG ] ?? array() ) as $item ) {
				if ( esc_url( $groups[ $group ]['url'] ) === ( $item[2] ?? '' ) ) {
					return (array) $item;
				}
			}
		}
		foreach ( (array) ( $GLOBALS['submenu'][ self::TOP_SLUG ] ?? array() ) as $item ) {
			wp_parse_str( (string) wp_parse_url( html_entity_decode( (string) ( $item[2] ?? '' ) ), PHP_URL_QUERY ), $query ); // decode-ok: our own submenu slug, decoded only to compare its query args; the undecoded slug is returned.
			// A bare slug (Home's own entry) is the page itself.
			$item_page = false === strpos( (string) ( $item[2] ?? '' ), '?' ) ? (string) ( $item[2] ?? '' ) : (string) ( $query['page'] ?? '' );
			if ( $item_page === $page ) {
				return (array) $item;
			}
		}
		return null;
	}

	/**
	 * The submenu entry that links to this page AND this tab (License, Add-ons), or null.
	 *
	 * @return array<int, mixed>|null The $submenu row: [0] menu title, [2] slug.
	 */
	private static function deep_link_item(): ?array {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- reads which admin screen is rendered; changes nothing.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		$tab  = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		if ( '' === $page || '' === $tab ) {
			return null;
		}
		foreach ( (array) ( $GLOBALS['submenu'][ self::TOP_SLUG ] ?? array() ) as $item ) {
			wp_parse_str( (string) wp_parse_url( html_entity_decode( (string) ( $item[2] ?? '' ) ), PHP_URL_QUERY ), $query ); // decode-ok: our own submenu slug, decoded only to compare its query args; the undecoded slug is returned.
			if ( ( $query['page'] ?? '' ) === $page && ( $query['tab'] ?? '' ) === $tab ) {
				return (array) $item;
			}
		}
		return null;
	}

	/**
	 * Give unlinked hub sections, and deep-link tabs, a browser title.
	 *
	 * WordPress builds the admin <title> from the menu title, so a section
	 * registered without a menu entry produced " ‹ site — WordPress" with the page
	 * name missing, and a tab with its own entry (License) carried its section's
	 * name (Get Started). Any other linked section keeps what WP resolved.
	 *
	 * @since 1.1.5
	 *
	 * @param string $admin_title Full admin title.
	 * @param string $title       Page title WP resolved (empty for an unlinked page).
	 * @return string
	 */
	public function filter_admin_title( string $admin_title, string $title ): string {
		// A deep-link entry (License, Add-ons) names its tab; core titled it after the section's page.
		$item = self::deep_link_item();
		if ( null !== $item && '' !== trim( $title ) && str_starts_with( $admin_title, $title ) ) {
			return wp_strip_all_tags( (string) $item[0] ) . substr( $admin_title, strlen( $title ) );
		}

		if ( '' !== trim( $title ) ) {
			return $admin_title;
		}

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- reads which
		// admin screen is being rendered to label it; no state is changed.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		if ( '' === $page ) {
			return $admin_title;
		}

		foreach ( self::sections() as $section ) {
			if ( (string) ( $section['slug'] ?? '' ) === $page ) {
				return (string) $section['label'] . $admin_title;
			}
		}

		return $admin_title;
	}

	/**
	 * Build the top-level BuddyNext menu and each section's sub-menu entry.
	 *
	 * @return void
	 */
	public function build_menu(): void {
		$bn_label = __( 'BuddyNext', 'buddynext' );

		add_menu_page(
			$bn_label,
			$bn_label,
			'manage_options',
			self::TOP_SLUG,
			array( $this, 'render_section' ),
			// Distinct from Jetonomy's dashicons-groups so the two menus are not
			// confused in the wp-admin sidebar; the network glyph reads as the
			// social-graph platform.
			'dashicons-networking',
			30
		);

		/**
		 * Which sections get their own entry in the WP admin menu.
		 *
		 * Every section used to, which put 15 BuddyNext entries in the sidebar —
		 * about 1260px — duplicating the same sections the hub's own rail already
		 * lists with their children. Eleven labels appeared in both columns, so the
		 * owner read the same navigation twice and the WP menu pushed every other
		 * plugin below the fold.
		 *
		 * Only the landing section keeps a section LINK; the sidebar then lists the
		 * hub's groups (below), so wp-admin and the hub's bar name the same places.
		 *
		 * Every section is still registered below, and that is not optional:
		 * `add_submenu_page()` is what registers the screen and grants access, so
		 * skipping it does not hide a page, it 403s it. (Verified — the first
		 * version of this did exactly that, and `admin.php?page=buddynext-monetization`
		 * returned "Sorry, you are not allowed to access this page.") Registering
		 * everything and then removing the LINK is what leaves bookmarks, docs links
		 * and `hub_tab_url()` all still resolving.
		 *
		 * Filterable because "which sections are entry points" is a per-site opinion:
		 * a site that lives in Campaigns should be able to put it back without
		 * touching the plugin.
		 *
		 * @since 1.1.5
		 * @since 1.3.1 Default is the landing section only; the hub's groups follow it.
		 *
		 * @param array<int,string> $keys Section keys that keep a WP admin menu link.
		 */
		$bn_menu_sections = array_map(
			'strval',
			(array) apply_filters(
				'buddynext_admin_menu_sections',
				array( 'get-started' )
			)
		);

		foreach ( self::sections() as $key => $section ) {
			if ( empty( self::$tabs[ $key ] ) ) {
				continue;
			}
			// Section labels are already translated at their definition
			// (self::default_sections()); filter-added sections supply their own
			// translated label in their own textdomain.
			$bn_linked = in_array( (string) $key, $bn_menu_sections, true );

			$bn_hook = add_submenu_page(
				// A registered-but-unlinked page uses the empty parent. This is the
				// idiom that keeps the screen reachable while taking it out of the
				// menu: it still populates $_registered_pages, which is what
				// wp-admin/admin.php checks before serving `?page=`. Empty string,
				// not null: core passes the parent to string functions, and null
				// there is a deprecation on every admin load from PHP 8.1.
				//
				// remove_submenu_page() after a normal registration does NOT work here
				// and was the first thing tried — it 403s the screen. Isolated by
				// restoring every link through the filter, at which point the same URL
				// loaded fine.
				$bn_linked ? self::TOP_SLUG : '',
				$section['label'],
				// The landing row reads as its group in the hub's bar ("Home"), so both menus say the same.
				self::TOP_SLUG === $section['slug'] ? (string) ( self::groups()[ self::section_group( (string) $key ) ] ?? $section['label'] ) : $section['label'],
				// Core registers the page (and its menu row) only for a user holding
				// this cap, so a section opens to whoever may open one of its tabs.
				self::section_capability( (string) $key ),
				$section['slug'],
				array( $this, 'render_section' )
			);

			/*
			 * Give the unlinked screens their $title back.
			 *
			 * get_admin_page_title() resolves the global $title by walking $submenu
			 * for the current page. A null-parent registration is not in $submenu by
			 * design, so it finds nothing and leaves $title null - and core then runs
			 * strip_tags( $title ) unconditionally (wp-admin/admin-header.php:41).
			 * On PHP 8.1+ that is a deprecation on every load of each unlinked
			 * screen: eight of them here, and they were filling the debug log.
			 *
			 * load-{hook} fires before admin-header.php is included, which is the
			 * window where setting it still counts. The browser <title> is handled
			 * separately by filter_admin_title(); this is the in-page one.
			 */
			if ( ! $bn_linked && is_string( $bn_hook ) && '' !== $bn_hook ) {
				$bn_section_label = (string) $section['label'];
				add_action(
					'load-' . $bn_hook,
					static function () use ( $bn_section_label ): void {
						// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- supplying the title core could not resolve for a deliberately unlinked screen.
						$GLOBALS['title'] = $bn_section_label;
					}
				);
			}
		}

		// Retired section pages: a section removed by an IA change (e.g. "Moderation
		// Tools" merged into Moderation, card 10114177928) still has live bookmarks
		// and doc links to ?page=<old-slug>. Keep the slug REACHABLE as an unlinked
		// page — same null-parent idiom as above, so it populates $_registered_pages
		// and WP serves it instead of a 403 — and redirect from `load-<hook>`, which
		// runs after every tab is registered but BEFORE admin-header.php prints. A
		// redirect from the render callback comes too late: on a host without output
		// buffering the headers are already sent and the visitor gets an empty page.
		foreach ( self::RETIRED_SECTION_SLUGS as $bn_retired_slug => $bn_retired_dest ) {
			$bn_dest = (string) $bn_retired_dest;
			$bn_hook = add_submenu_page(
				'', // No parent: a hidden page, registered only to own its slug for the redirect below.
				'',
				'',
				'manage_options',
				$bn_retired_slug,
				'__return_null'
			);
			if ( ! is_string( $bn_hook ) || '' === $bn_hook ) {
				continue;
			}
			add_action(
				'load-' . $bn_hook,
				static function () use ( $bn_dest ): void {
					// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only GET routing of a retired page slug; changes no state.
					$bn_tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( (string) $_GET['tab'] ) ) : '';
					if ( '' !== $bn_tab && isset( self::get_tabs( $bn_dest )[ $bn_tab ] ) ) {
						$bn_carry = wp_unslash( (array) $_GET );
						unset( $bn_carry['page'], $bn_carry['tab'] );
						$bn_extra = array_map( 'sanitize_text_field', array_filter( $bn_carry, 'is_scalar' ) );
						wp_safe_redirect( self::tab_url( $bn_dest, $bn_tab, $bn_extra ) );
						exit;
					}
					// phpcs:enable WordPress.Security.NonceVerification.Recommended
					$bn_slug = self::section_slug( $bn_dest );
					wp_safe_redirect( '' !== $bn_slug ? admin_url( 'admin.php?page=' . $bn_slug ) : admin_url( 'admin.php?page=' . self::TOP_SLUG ) );
					exit;
				}
			);
		}

		// The sidebar lists the hub's own groups, in the hub's order and words, each
		// opening the group's first tab: one source for both menus. The landing
		// group already has its row above.
		$bn_home_group = self::section_group( 'get-started' );
		foreach ( self::visible_groups() as $bn_gkey => $bn_group ) {
			if ( (string) $bn_gkey === $bn_home_group ) {
				continue;
			}
			add_submenu_page(
				self::TOP_SLUG,
				$bn_group['label'],
				$bn_group['label'],
				'read', // visible_groups() already holds only groups this user may open.
				esc_url( $bn_group['url'] )
			);
		}

		// License lives as a tab inside a section, which buries the one screen
		// an owner needs when an update fails - surface it as a direct WP
		// submenu entry too (owner request). Only exists while Pro is active
		// (the tab itself registers Pro-gated). Deep link via the placement
		// map so it follows the tab if it moves sections.
		$bn_has_license = false;
		foreach ( self::$tabs as $bn_section_tabs ) {
			if ( isset( $bn_section_tabs['license'] ) ) {
				$bn_has_license = true;
				break;
			}
		}
		if ( $bn_has_license ) {
			// Registered via add_submenu_page(), NOT a raw $submenu[][] append, so it
			// passes through core's capability check. A raw append adds the row
			// UNCONDITIONALLY, which kept $submenu['buddynext'] non-empty for a
			// low-privilege user; core prunes the childless parent only when its
			// submenu is empty (wp-admin/includes/menu.php:194-197), and its own
			// submenu cap-prune runs BEFORE admin_menu, so it never sees a row added
			// here — the BuddyNext top-level menu survived for a subscriber and
			// dead-ended in a 403 (card 10264294635). add_submenu_page() returns
			// early without adding the row when the user lacks the cap, so the parent
			// is now pruned for them. The menu_slug is a full deep-link URL to the
			// License tab (which add_submenu_page links to directly); no callback,
			// since the tab owns the screen.
			add_submenu_page(
				self::TOP_SLUG,
				esc_html__( 'License', 'buddynext' ),
				esc_html__( 'License', 'buddynext' ),
				'manage_options',
				esc_url( self::tab_url( 'settings', 'license' ) )
			);
		}

		// Integrations lives as a tab inside the Platform section; surface it as a
		// direct WP submenu quick-link too so owners can jump straight to the
		// companion apps and recommended themes. Resolve the owning section from the
		// tab map (owner request) so the link follows the tab if it moves sections.
		$bn_int_section = '';
		foreach ( self::$tabs as $bn_section_key => $bn_section_tabs ) {
			if ( isset( $bn_section_tabs['integrations'] ) ) {
				$bn_int_section = (string) $bn_section_key;
				break;
			}
		}
		if ( '' !== $bn_int_section ) {
			// add_submenu_page() rather than a raw $submenu[][] append, for the same
			// reason as License above: a raw append is not cap-checked and keeps the
			// parent alive as a 403 dead-end for a low-privilege user; this is skipped
			// for them and links directly to the Add-ons tab via its deep-link URL
			// (card 10264294635).
			add_submenu_page(
				self::TOP_SLUG,
				esc_html__( 'Add-ons', 'buddynext' ),
				esc_html__( 'Add-ons', 'buddynext' ),
				'manage_options',
				esc_url( self::tab_url( $bn_int_section, 'integrations' ) )
			);
		}
	}

	// ── Render ───────────────────────────────────────────────────────────────

	/**
	 * Render a section page — header + tab strip + active tab body.
	 *
	 * @return void
	 */
	public function render_section(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only screen routing.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( (string) $_GET['page'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$section_key = $this->section_from_slug( $page );
		if ( ! current_user_can( null !== $section_key ? self::section_capability( $section_key ) : 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'buddynext' ) );
		}
		$tabs = null !== $section_key ? self::get_tabs( $section_key ) : array();
		if ( null === $section_key || empty( $tabs ) ) {
			echo '<div class="wrap"><h1>' . esc_html__( 'BuddyNext', 'buddynext' ) . '</h1><p>'
				. esc_html__( 'Nothing is registered here yet.', 'buddynext' )
				. '</p></div>';
			return;
		}

		$section = self::sections()[ $section_key ];

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only screen routing.
		$active_slug = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( (string) $_GET['tab'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		// A REQUESTED tab that is not registered is a misroute — usually a stale
		// link to a tab that was renamed or moved. Falling back to the first tab is
		// right, but doing it SILENTLY is the bug: the owner clicks a button naming a
		// specific task, lands on an unrelated tab, and has no signal they were sent
		// to the wrong place (harder to notice than the 403 this replaced). Remember
		// it so the content can say so.
		$bn_requested_tab = $active_slug;
		$bn_tab_misrouted = false;
		if ( ! isset( $tabs[ $active_slug ] ) ) {
			// The requested slug is not a hub tab. It may be a NESTED tab that a hub
			// tab's own page consumes through the same ?tab= var (Members: invites,
			// profile-fields, …). Route to the owning hub tab so the nav highlights it
			// and the page renders the nested panel — that link is valid, do NOT warn.
			// Only a slug no tab claims is a real misroute (a renamed/removed tab).
			$bn_owner = '';
			foreach ( $tabs as $bn_tab_slug => $bn_tab_def ) {
				if ( in_array( $active_slug, (array) ( $bn_tab_def['subtabs'] ?? array() ), true ) ) {
					$bn_owner = (string) $bn_tab_slug;
					break;
				}
			}
			// With no usable request, open the first tab this user may see, so a
			// section that also holds admin-only tabs still opens for a moderator.
			$active_slug      = '' !== $bn_owner ? $bn_owner : (string) array_key_first( self::visible_tabs( $section_key ) ?: $tabs ); // phpcs:ignore Universal.Operators.DisallowShortTernary.Found
			$bn_tab_misrouted = ( '' === $bn_owner && '' !== $bn_requested_tab );
		}
		// A tab the placement map knows for this section but nobody registered belongs
		// to a feature that is off (or a plugin that is inactive), not to a moved setting.
		// The filtered map, so a tab an add-on places through bn_admin_hub_tab_placement counts too.
		$bn_tab_unavailable = false;
		if ( $bn_tab_misrouted ) {
			foreach ( self::tab_placement() as $bn_key => $bn_place ) {
				if ( str_ends_with( (string) $bn_key, ':' . $bn_requested_tab ) && ( $bn_place['section'] ?? '' ) === $section_key ) {
					$bn_tab_unavailable = true;
					break;
				}
			}
		}
		$active = $tabs[ $active_slug ];

		if ( ! current_user_can( $active['cap'] ) ) {
			wp_die( esc_html__( 'You do not have permission to view this tab.', 'buddynext' ) );
		}

		$is_wide = ( 'wide' === ( $active['layout'] ?? 'sidebar' ) );

		// Unified left navigation panel + content column. One in-page rail lists
		// every section and its tabs (the design prototype's model); the content
		// column shows the active tab's body. The H1 is the active tab's label
		// since the panel already conveys the section context.
		echo '<div class="wrap bn-admin-hub bn-admin-hub--paneled' . ( $is_wide ? ' is-wide' : '' ) . '" data-section="' . esc_attr( $section_key ) . '">';
		$this->render_brand_bar( (string) $section_key, $active_slug );
		$this->render_group_bar( (string) $section_key, $active_slug );
		echo '<div class="bn-admin-hub__shell">';
		$this->render_nav_panel( (string) $section_key, $active_slug );
		echo '<div class="bn-admin-hub__content">';
		// Home does not repeat its name as a visible title: the top bar and the rail already say it.
		// A nested panel names itself (h1 and description) when its owning tab says how.
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only tab name for a heading.
		$bn_nested = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		if ( '' !== $bn_nested && isset( $active['subtab_titles'][ $bn_nested ]['title'] ) ) {
			$active['label']    = (string) $active['subtab_titles'][ $bn_nested ]['title'];
			$active['subtitle'] = (string) ( $active['subtab_titles'][ $bn_nested ]['subtitle'] ?? $active['subtitle'] );
		}
		$this->render_header( (string) $active['label'], 'get-started' === $section_key && 'home' === $active_slug );
		$this->render_subhead( $active );
		$main_classes = 'bn-admin-hub__main ' . ( $is_wide ? 'bn-admin-hub__main--wide' : 'bn-admin-hub__main--full' );
		// A named region, not a second main landmark: WordPress already marks #wpbody
		// as main. Named by the page h1; no tabindex, so it is not a stray Tab stop.
		printf( '<main class="%s" id="bn-admin-hub-panel" role="region" aria-labelledby="bn-admin-hub-title">', esc_attr( $main_classes ) );

		// Tell the owner when they were misrouted, instead of silently swapping the
		// destination (card 10264294727).
		if ( $bn_tab_unavailable ) {
			printf(
				'<div class="notice notice-info"><p>%s <a href="%s">%s</a></p></div>',
				esc_html(
					sprintf(
						/* translators: %s: the tab actually shown. */
						__( 'The screen you asked for belongs to a feature that is turned off, or to a plugin that is not active. Showing “%s” instead.', 'buddynext' ),
						(string) $active['label']
					)
				),
				esc_url( self::tab_url( 'settings', 'features' ) ),
				esc_html__( 'Turn features on or off', 'buddynext' )
			);
		} elseif ( $bn_tab_misrouted ) {
			// Not every tab is in the placement map (add-on tabs keep their own home), so an
			// unknown slug may still be a feature that is off. Say what may be true and point
			// to Features, rather than claiming the tab is gone.
			printf(
				'<div class="notice notice-warning"><p>%s <a href="%s">%s</a></p></div>',
				esc_html(
					sprintf(
						/* translators: %s: the tab actually shown. */
						__( 'The screen you asked for is not available here. It may belong to a feature that is turned off or a plugin that is not active, or the setting may have moved. Showing “%s” instead.', 'buddynext' ),
						(string) $active['label']
					)
				),
				esc_url( self::tab_url( 'settings', 'features' ) ),
				esc_html__( 'Turn features on or off', 'buddynext' )
			);
		}
		call_user_func( $active['render'] );
		echo '</main>';
		echo '</div><!-- .bn-admin-hub__content -->';
		echo '</div><!-- .bn-admin-hub__shell -->';
		echo '</div><!-- .wrap -->';
	}

	/**
	 * Render the branded top bar shown on every BuddyNext admin page.
	 *
	 * Brand mark + plugin name + version (ux-foundation Rule), so the whole admin
	 * reads as one product. Hosts the "Search" affordance that opens WordPress's
	 * native command palette, and an optional Docs link (filterable, hidden until
	 * a URL is provided). Brand name is a span, not an <h1> — the page H1 stays
	 * the active tab label.
	 *
	 * @param string $section_key Active admin section key (for the docs link).
	 * @param string $active_slug Active tab slug (for the docs link).
	 * @return void
	 */
	private function render_brand_bar( string $section_key = '', string $active_slug = '' ): void {
		$version = defined( 'BUDDYNEXT_VERSION' ) ? (string) constant( 'BUDDYNEXT_VERSION' ) : '';
		// Prefer a white-label brand logo (Pro) when configured; fall back to the
		// bundled BuddyNext mark. brand_logo_url() resolves the buddynext_brand_logo_url filter.
		$brand_logo = \BuddyNext\Core\Plugin::brand_logo_url();
		$brand_name = (string) apply_filters( 'buddynext_brand_name', 'BuddyNext' );
		$logo_url   = ( null !== $brand_logo )
			? $brand_logo
			: ( defined( 'BUDDYNEXT_URL' ) ? (string) constant( 'BUDDYNEXT_URL' ) : '' ) . 'assets/images/buddynext-logo.svg';
		// A site that renamed the product or set its own logo shows neither the BuddyNext mark nor its version.
		$rebranded = 'BuddyNext' !== $brand_name || null !== $brand_logo;
		echo '<div class="bn-admin-hub__brand">';
		if ( $rebranded && null === $brand_logo ) {
			echo '<strong class="bn-admin-hub__brand-name">' . esc_html( $brand_name ) . '</strong>';
		} else {
			echo '<img class="bn-admin-hub__brand-logo" src="' . esc_url( $logo_url ) . '" alt="' . esc_attr( $brand_name ) . '" />';
		}
		if ( '' !== $version && ! $rebranded ) {
			echo '<span class="bn-admin-hub__brand-ver">v' . esc_html( $version ) . '</span>';
		}
		echo '<span class="bn-admin-hub__brand-spacer"></span>';

		if ( wp_script_is( 'wp-commands', 'registered' ) ) {
			echo '<button type="button" class="bn-admin-hub__brand-search" data-bn-open-command>'
				. '<span>' . esc_html__( 'Search', 'buddynext' ) . '</span> <kbd>&#8984;K</kbd></button>';
		}

		/**
		 * Filter the admin Docs link URL. Defaults to the documentation page for
		 * the current section/tab (setting-specific contextual help) so the "Docs"
		 * button always lands the site owner on the relevant guide.
		 *
		 * @param string $url     Resolved docs URL for this section/tab.
		 * @param string $section Active admin section key.
		 * @param string $tab     Active tab slug.
		 */
		$docs = (string) apply_filters( 'buddynext_admin_docs_url', $this->docs_url_for( $section_key, $active_slug ), $section_key, $active_slug );
		if ( '' !== $docs ) {
			echo '<a class="bn-admin-hub__brand-link" href="' . esc_url( $docs ) . '" target="_blank" rel="noopener">'
				. esc_html__( 'Docs', 'buddynext' ) . '</a>';
		}
		echo '</div>';
	}

	/**
	 * Base URL of the public documentation site.
	 */
	public const DOCS_BASE = 'https://buddynext.com/docs/';

	/**
	 * Map an admin section + tab to its most relevant documentation page.
	 *
	 * Tab-level overrides win; otherwise the section default applies; otherwise
	 * the docs home. Paths are relative to DOCS_BASE (no leading slash).
	 *
	 * @param string $section Active section key (e.g. 'buddynext-members').
	 * @param string $tab     Active tab slug (e.g. 'registration').
	 * @return string Absolute docs URL.
	 */
	private function docs_url_for( string $section, string $tab ): string {
		$section_defaults = array(
			'settings'             => 'getting-started/04-admin-overview/',
			'platform'             => 'getting-started/04-admin-overview/',
			'members'              => 'members/',
			'spaces'               => 'spaces/',
			'engagement'           => 'engagement/',
			'notifications'        => 'messaging-notifications/',
			'realtime'             => 'engagement/03-realtime-updates/',
			'campaigns'            => 'pro/',
			'moderation'           => 'moderation/',
			'monetization'         => 'pro/01-membership-plans/',
			'get-started'          => 'getting-started/00-start-here/',
			'automation'           => 'moderation/05-content-safeguards/',
			'integration-settings' => 'integrations/01-overview/',
		);
		$tab_overrides    = array(
			'settings'      => array(
				'ai' => 'pro/15-ai-feed-and-moderation/',
			),
			'members'       => array(
				'registration' => 'accounts-access/01-registration/',
				'roles'        => 'members/12-roles-and-permissions/',
				'privacy'      => 'accounts-access/08-privacy-and-data/',
				'labels'       => 'pro/08-member-labels/',
				'directory'    => 'members/04-member-directory/',
			),
			'notifications' => array(
				'email'     => 'messaging-notifications/04-email-system/',
				'templates' => 'messaging-notifications/04-email-system/',
			),
			'campaigns'     => array(
				'broadcasts' => 'pro/12-broadcast-email/',
				'drip'       => 'pro/13-drip-sequences/',
				'scheduled'  => 'pro/05-scheduled-posts/',
			),
			'moderation'    => array(
				'appeals' => 'moderation/04-appeals/',
				'reports' => 'moderation/01-reporting-content/',
			),
			'automation'    => array(
				'bulk'  => 'pro/16-bulk-moderation/',
				'rules' => 'pro/14-auto-moderation/',
				'ai'    => 'pro/15-ai-feed-and-moderation/',
			),
			'get-started'   => array(
				'license' => 'getting-started/02-installation/',
			),
			'realtime'      => array(
				'push'       => 'pro/17-push-notifications/',
				'push-prefs' => 'pro/17-push-notifications/',
			),
			'engagement'    => array(
				'reactions' => 'community/04-reactions/',
				'insights'  => 'pro/11-analytics/',
			),
			'monetization'  => array(
				'stripe'  => 'pro/03-stripe-payments/',
				'license' => 'getting-started/02-installation/',
			),
		);
		$path             = $tab_overrides[ $section ][ $tab ] ?? ( $section_defaults[ $section ] ?? '' );
		return self::DOCS_BASE . $path;
	}

	/**
	 * The owner-facing groups, in the order the top bar shows them.
	 *
	 * Groups are display only: a section keeps its own `?page=` slug and its tabs,
	 * and says which group it sits under with a `group` key. Nothing about a tab's
	 * URL, registration or capability depends on its group. A section with no
	 * `group` (a Pro or third-party section added through `bn_admin_hub_sections`)
	 * becomes a top-bar entry of its own, so it is never lost.
	 *
	 * @return array<string, string> Group key => label.
	 */
	private static function groups(): array {
		return array(
			'home'         => __( 'Home', 'buddynext' ),
			'people'       => __( 'People', 'buddynext' ),
			'community'    => __( 'Community', 'buddynext' ),
			'moderation'   => __( 'Moderation', 'buddynext' ),
			'messaging'    => __( 'Messaging', 'buddynext' ),
			'monetization' => __( 'Monetization', 'buddynext' ),
			'connect'      => __( 'Connect', 'buddynext' ),
			'settings'     => __( 'Settings', 'buddynext' ),
		);
	}

	/**
	 * The group a section is shown under. A section that names none is its own group.
	 *
	 * @param string $section_key Section key.
	 * @return string Group key.
	 */
	private static function section_group( string $section_key ): string {
		$group = (string) ( self::sections()[ $section_key ]['group'] ?? '' );
		return '' !== $group ? $group : $section_key;
	}

	/**
	 * The group a tab is shown under: its own `nav_group` when the placement map sets
	 * one, otherwise its section's group.
	 *
	 * @param string               $section_key Section key.
	 * @param array<string, mixed> $tab         Tab.
	 * @return string Group key.
	 */
	private static function tab_group( string $section_key, array $tab ): string {
		$group = (string) ( $tab['nav_group'] ?? '' );
		return '' !== $group ? $group : self::section_group( $section_key );
	}

	/**
	 * The tabs of a section that the current user may open.
	 *
	 * @param string $section_key Section key.
	 * @return array<string, array<string, mixed>> Tab slug => tab.
	 */
	private static function visible_tabs( string $section_key ): array {
		$visible = array();
		foreach ( self::get_tabs( $section_key ) as $tslug => $tab ) {
			if ( current_user_can( (string) ( $tab['cap'] ?? 'manage_options' ) ) ) {
				$visible[ $tslug ] = $tab;
			}
		}
		return $visible;
	}

	/**
	 * The capability that opens a section's page for the current user.
	 *
	 * A site admin gets manage_options, as does anyone with no tab here; anyone
	 * else gets the capability of the first tab they may open. Every built-in tab
	 * except the daily Moderation tabs needs manage_options, so every other
	 * section still refuses a community moderator.
	 *
	 * @param string $section_key Section key.
	 * @return string
	 */
	private static function section_capability( string $section_key ): string {
		if ( current_user_can( 'manage_options' ) ) {
			return 'manage_options';
		}
		$visible = self::visible_tabs( $section_key );
		return empty( $visible ) ? 'manage_options' : (string) reset( $visible )['cap'];
	}

	/**
	 * Every group that has at least one tab the user can open, in bar order, each
	 * with its label and the first tab it opens.
	 *
	 * @return array<string, array{label:string, url:string}> Group key => entry.
	 */
	private static function visible_groups(): array {
		$labels = self::groups();
		$found  = array();
		foreach ( self::sections() as $skey => $section ) {
			foreach ( self::visible_tabs( (string) $skey ) as $tslug => $tab ) {
				$gkey = self::tab_group( (string) $skey, $tab );
				// A group opens on a tab of its own sections; a tab lent by another
				// section (License from Get Started) is only the fallback.
				if ( isset( $found[ $gkey ] ) && ( ! empty( $found[ $gkey ]['own'] ) || self::section_group( (string) $skey ) !== $gkey ) ) {
					continue;
				}
				$found[ $gkey ] = array(
					'label' => isset( $labels[ $gkey ] ) ? $labels[ $gkey ] : (string) ( $section['label'] ?? $gkey ),
					'url'   => self::tab_url( (string) $skey, (string) $tslug ),
					'own'   => self::section_group( (string) $skey ) === $gkey,
				);
			}
		}
		// Known groups first, in their fixed order; any other group after them.
		$ordered = array();
		foreach ( array_keys( $labels ) as $gkey ) {
			if ( isset( $found[ $gkey ] ) ) {
				$ordered[ $gkey ] = $found[ $gkey ];
			}
		}
		return $ordered + $found;
	}

	/**
	 * The top bar of groups. The left rail then lists only the current group's tabs.
	 *
	 * @param string $active_section Active section key.
	 * @param string $active_slug    Active tab slug.
	 * @return void
	 */
	private function render_group_bar( string $active_section, string $active_slug ): void {
		$active_group = self::tab_group( $active_section, self::get_tabs( $active_section )[ $active_slug ] ?? array() );
		echo '<nav class="bn-hub-groupbar" aria-label="' . esc_attr__( 'BuddyNext sections', 'buddynext' ) . '">';
		foreach ( self::visible_groups() as $gkey => $group ) {
			$is_active = ( (string) $gkey === $active_group );
			printf(
				'<a class="bn-hub-groupbar__item%1$s" href="%2$s"%3$s>%4$s</a>',
				$is_active ? ' is-active' : '',
				esc_url( $group['url'] ),
				$is_active ? ' aria-current="page"' : '',
				esc_html( $group['label'] )
			);
		}
		echo '</nav>';
	}

	/**
	 * Render the unified left navigation panel.
	 *
	 * One in-page rail listing every capability-visible section as a group, each
	 * with its tabs as links; the active tab is highlighted. This is the primary
	 * admin navigation (matches the design prototype). Empty sections are hidden,
	 * mirroring the WordPress sub-menu behaviour.
	 *
	 * @param string $active_section Active section key.
	 * @param string $active_slug    Active tab slug.
	 * @return void
	 */
	private function render_nav_panel( string $active_section, string $active_slug ): void {
		echo '<aside class="bn-admin-hub__panel" aria-label="' . esc_attr__( 'BuddyNext navigation', 'buddynext' ) . '">';

		// Phones: the whole menu folds behind one button naming where you are, so
		// the page's own content comes first instead of a screen of nav. Shown and
		// wired by nav-accordion.js only, so without JS the full list stays visible.
		$active_group    = self::tab_group( $active_section, self::get_tabs( $active_section )[ $active_slug ] ?? array() );
		$bn_here_section = (string) ( self::visible_groups()[ $active_group ]['label'] ?? ( self::sections()[ $active_section ]['label'] ?? '' ) );
		$bn_here_tab     = (string) ( self::get_tabs( $active_section )[ $active_slug ]['label'] ?? '' );
		printf(
			'<button type="button" class="bn-hub-nav-toggle" aria-expanded="false" aria-controls="bn-hub-nav-list" hidden><span class="bn-hub-nav-toggle__label">%1$s</span>%2$s</button>',
			esc_html( implode( ' › ', array_filter( array( $bn_here_section, $bn_here_tab ) ) ) ?: __( 'Menu', 'buddynext' ) ),
			\BuddyNext\Core\IconService::render( 'chevron-down', 'bn-hub-nav-toggle__chevron' ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- IconService returns wp_kses'd SVG markup.
		);
		// A group with only a few tabs reads better as one plain list than as sections
		// with their own headings; past six tabs the section headings earn their place.
		$bn_group_tabs = 0;
		foreach ( self::sections() as $skey => $section ) {
			foreach ( self::visible_tabs( (string) $skey ) as $tab ) {
				if ( self::tab_group( (string) $skey, $tab ) === $active_group ) {
					++$bn_group_tabs;
				}
			}
		}
		echo '<div class="bn-hub-nav-list' . ( $bn_group_tabs <= 6 ? ' is-flat' : '' ) . '" id="bn-hub-nav-list">';
		// Phones have no room for the top bar, so the same groups sit at the head of
		// the opened menu (hidden from 783px up, where the bar is shown instead).
		echo '<nav class="bn-hub-nav-groups" aria-label="' . esc_attr__( 'BuddyNext sections', 'buddynext' ) . '">';
		foreach ( self::visible_groups() as $gkey => $group ) {
			printf(
				'<a class="bn-hub-nav-groups__item%1$s" href="%2$s">%3$s</a>',
				(string) $gkey === $active_group ? ' is-active' : '',
				esc_url( $group['url'] ),
				esc_html( $group['label'] )
			);
		}
		echo '</nav>';
		// The group's own sections first, then any section lending it a tab (License comes
		// from Get Started, Add-ons and Webhooks from Platform), so borrowed tabs sit last.
		$bn_rail_sections = self::sections();
		uksort(
			$bn_rail_sections,
			static fn( $a, $b ): int => (int) ( self::section_group( (string) $b ) === $active_group ) <=> (int) ( self::section_group( (string) $a ) === $active_group )
		);
		foreach ( $bn_rail_sections as $skey => $section ) {
			// The rail lists only the tabs of the group being viewed.
			$visible = array_filter(
				self::visible_tabs( (string) $skey ),
				static fn( array $tab ): bool => self::tab_group( (string) $skey, $tab ) === $active_group
			);
			if ( empty( $visible ) ) {
				continue;
			}
			// Each section is a native <details> accordion: only the section that
			// owns the current page is open by default, so the panel stays short and
			// you don't scroll past every other section. The accordion JS persists
			// which sections the owner expands (and always keeps the active one open).
			$is_current_section = ( (string) $skey === $active_section );
			printf(
				'<details class="bn-hub-nav-group%1$s" data-bn-nav-group="%2$s"%3$s>',
				( $is_current_section ? ' is-current' : '' ) . ( self::section_group( (string) $skey ) === $active_group ? '' : ' is-borrowed' ),
				esc_attr( (string) $skey ),
				' open'
			);
			$section_icon = ! empty( $section['icon'] ) ? \BuddyNext\Core\IconService::render( (string) $section['icon'], 'bn-hub-nav-group__icon' ) : '';
			printf(
				'<summary class="bn-hub-nav-group__label">%1$s<span class="bn-hub-nav-group__name">%2$s</span>%3$s</summary>',
				$section_icon, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- IconService returns wp_kses'd SVG markup.
				esc_html( (string) $section['label'] ),
				\BuddyNext\Core\IconService::render( 'chevron-down', 'bn-hub-nav-group__chevron' ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- IconService returns wp_kses'd SVG markup.
			);
			echo '<div class="bn-hub-nav-group__items">';
			foreach ( $visible as $tslug => $tab ) {
				$is_active = ( $is_current_section && (string) $tslug === $active_slug );
				$icon_html = ! empty( $tab['icon'] ) ? \BuddyNext\Core\IconService::render( (string) $tab['icon'] ) : '';
				// A tab may declare a badge callable ( fn(): int ); when it returns a
				// positive count, render a counter pill (e.g. posts awaiting approval).
				$bn_badge_n    = ( isset( $tab['badge'] ) && is_callable( $tab['badge'] ) ) ? (int) call_user_func( $tab['badge'] ) : 0;
				$bn_badge_html = $bn_badge_n > 0
					? '<span class="bn-hub-nav-link__badge" aria-label="' . esc_attr(
						/* translators: %d: number of items awaiting attention on this tab. */
						sprintf( _n( '%d item awaiting attention', '%d items awaiting attention', $bn_badge_n, 'buddynext' ), $bn_badge_n )
					) . '">' . esc_html( (string) $bn_badge_n ) . '</span>'
					: '';
				printf(
					'<a class="bn-hub-nav-link%1$s" href="%2$s"%3$s>%4$s<span class="bn-hub-nav-link__label">%5$s</span>%6$s</a>',
					$is_active ? ' is-active' : '',
					esc_url( self::tab_url( (string) $skey, (string) $tslug ) ),
					$is_active ? ' aria-current="page"' : '',
					$icon_html, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- IconService returns wp_kses'd SVG markup.
					esc_html( (string) $tab['label'] ),
					$bn_badge_html // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- count is (int)-cast + esc_html'd, aria-label esc_attr'd above.
				);
			}
			echo '</div>';
			echo '</details>';
		}
		$this->render_resources( $active_section, $active_slug );
		echo '</div>';
		echo '</aside>';
	}

	/**
	 * Help links under the rail, the same on every group so the rail never ends in empty space.
	 *
	 * @param string $active_section Active section key.
	 * @param string $active_slug    Active tab slug.
	 * @return void
	 */
	private function render_resources( string $active_section, string $active_slug ): void {
		$links = array(
			array(
				'label' => __( 'Guide for this page', 'buddynext' ),
				'icon'  => 'book-open',
				'url'   => (string) apply_filters( 'buddynext_admin_docs_url', $this->docs_url_for( $active_section, $active_slug ), $active_section, $active_slug ),
			),
			array(
				'label' => __( 'FAQ', 'buddynext' ),
				'icon'  => 'message-circle',
				'url'   => self::DOCS_BASE . 'faq/',
			),
		);
		// Developer resources are for whoever runs the site, not a community moderator.
		if ( current_user_can( 'manage_options' ) ) {
			$links[] = array(
				'label' => __( 'API docs', 'buddynext' ),
				'icon'  => 'code',
				'url'   => self::DOCS_BASE . 'developer-guide/14-rest-contract/',
			);
			$links[] = array(
				'label' => __( 'Code snippets on GitHub', 'buddynext' ),
				'icon'  => 'github',
				'url'   => 'https://github.com/buddynext/buddynext-snippets',
			);
		}
		echo '<nav class="bn-hub-resources" aria-label="' . esc_attr__( 'Help and resources', 'buddynext' ) . '">';
		echo '<p class="bn-hub-resources__title">' . esc_html__( 'Help and resources', 'buddynext' ) . '</p>';
		foreach ( $links as $link ) {
			$icon = \BuddyNext\Core\IconService::has( (string) $link['icon'] ) ? \BuddyNext\Core\IconService::render( (string) $link['icon'], 'bn-hub-nav-link__icon' ) : '';
			printf(
				'<a class="bn-hub-resources__link" href="%1$s" target="_blank" rel="noopener">%2$s<span>%3$s</span></a>',
				esc_url( (string) $link['url'] ),
				$icon, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- IconService returns wp_kses'd SVG markup.
				esc_html( (string) $link['label'] )
			);
		}
		echo '</nav>';
	}

	/**
	 * Render the section page header (single H1, no sub-text).
	 *
	 * @param string $label           Section label.
	 * @param bool   $visually_hidden Keep the H1 for screen readers but do not show it.
	 * @return void
	 */
	private function render_header( string $label, bool $visually_hidden = false ): void {
		echo '<header class="bn-admin-hub__header' . ( $visually_hidden ? ' is-title-hidden' : '' ) . '">';
		echo '<h1 id="bn-admin-hub-title" class="bn-admin-hub__title' . ( $visually_hidden ? ' screen-reader-text' : '' ) . '">' . esc_html( $label ) . '</h1>';
		echo '</header>';
		// WordPress core hoists admin notices to just after the first <h1>, which
		// here lands them inside the flex header and squishes them to a sliver.
		// This marker tells core to place notices after the header instead, so
		// they render full-width in the content column (invisible via core CSS).
		echo '<hr class="wp-header-end" />';
	}

	/**
	 * Render the standardized sub-header bar for the active tab.
	 *
	 * One consistent bar across every screen: the tab's one-line subtitle on the
	 * left, its primary action (e.g. an "Export CSV" form/button) on the right.
	 * Rendered only when the active tab declares a `subtitle` or an `action`, so
	 * screens that need neither stay clean. This is the single place a screen
	 * gets a subtitle or a header action — screens must not print their own.
	 *
	 * @param array<string, mixed> $tab Active tab record.
	 * @return void
	 */
	private function render_subhead( array $tab ): void {
		$subtitle = isset( $tab['subtitle'] ) ? (string) $tab['subtitle'] : '';
		$action   = isset( $tab['action'] ) ? (string) $tab['action'] : '';
		if ( '' === $subtitle && '' === $action ) {
			return;
		}

		echo '<div class="bn-admin-hub__subhead">';
		if ( '' !== $subtitle ) {
			echo '<p class="bn-admin-hub__subtitle">' . esc_html( $subtitle ) . '</p>';
		}
		if ( '' !== $action ) {
			// $action is trusted, pre-built HTML supplied by the registering screen
			// (e.g. an Export CSV form). The screen is contractually responsible for
			// escaping every value inside it before passing it to register_tab().
			echo '<div class="bn-admin-hub__subhead-actions">' . $action . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- trusted pre-escaped HTML by Header API contract.
		}
		echo '</div>';
	}


	// ── Internal helpers ─────────────────────────────────────────────────────

	/**
	 * Map a wp-admin page slug back to a section key.
	 *
	 * @param string $slug Page slug (`?page=` value).
	 * @return string|null
	 */
	private function section_from_slug( string $slug ): ?string {
		foreach ( self::sections() as $key => $section ) {
			if ( $section['slug'] === $slug ) {
				return $key;
			}
		}
		return null;
	}

	/**
	 * Return the slug of the first registered tab in a section, or null.
	 *
	 * @param string $section Section key.
	 * @return string|null
	 */
	private static function first_tab_slug( string $section ): ?string {
		$tabs = self::get_tabs( $section );
		if ( empty( $tabs ) ) {
			return null;
		}
		return (string) array_key_first( $tabs );
	}
}
