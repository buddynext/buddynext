<?php // phpcs:disable WordPress.Files.FileName.NotHyphenatedLowercase,WordPress.Files.FileName.InvalidClassFileName -- PSR-4 naming used throughout this plugin.
/**
 * Main plugin orchestrator.
 *
 * Boots at plugins_loaded:15 — after first-party addons (priority 10)
 * and before BuddyNext Pro (priority 20).
 *
 * @package BuddyNext\Core
 */

declare( strict_types=1 );

namespace BuddyNext\Core;

use BuddyNext\Admin\AdminHub;
use BuddyNext\Admin\EmailEditor;
use BuddyNext\Admin\Members;
use BuddyNext\Admin\NavManager;
use BuddyNext\Admin\Settings;
use BuddyNext\Admin\Spaces;
use BuddyNext\PWA\PwaService;
use BuddyNext\Shortcodes\ShortcodeService;
use BuddyNext\Widgets\WidgetService;
use BuddyNext\Core\AssetService;
use BuddyNext\Core\CacheService;
use BuddyNext\Core\CounterService;
use BuddyNext\Core\CronScheduler;
use BuddyNext\Core\RoleService;
use BuddyNext\Core\TemplateLoader;
use BuddyNext\Core\CoreHubs;
use BuddyNext\Core\HubRegistry;
use BuddyNext\Core\PageRouter;
use BuddyNext\Theme\TokenService;
use BuddyNext\Feed\BookmarkService;
use BuddyNext\Feed\FeedService;
use BuddyNext\Feed\PollService;
use BuddyNext\Feed\PostService;
use BuddyNext\Moderation\SafeguardService;
use BuddyNext\Feed\ShareService;
use BuddyNext\Blocks\BlockRegistrar;
use BuddyNext\Bridges\BuddyXBridge;
use BuddyNext\Bridges\EventonomyAccess;
use BuddyNext\Bridges\GamificationBridge;
use BuddyNext\Bridges\JetonomyBridge;
use BuddyNext\Bridges\MemberBlogBridge;
use BuddyNext\Bridges\WPMediaVerseBridge;
use BuddyNext\Comments\CommentService;
use BuddyNext\Hashtags\HashtagListener;
use BuddyNext\Hashtags\HashtagService;
use BuddyNext\Moderation\ModerationListener;
use BuddyNext\Moderation\ModerationLogService;
use BuddyNext\Moderation\ModerationService;
use BuddyNext\Notifications\EmailDispatchListener;
use BuddyNext\Notifications\EmailSender;
use BuddyNext\Notifications\IntegrationNotificationListener;
use BuddyNext\Notifications\NotificationListener;
use BuddyNext\Notifications\NotificationMessageService;
use BuddyNext\Notifications\NotificationPrefService;
use BuddyNext\Notifications\NotificationService;
use BuddyNext\Profile\AvatarService;
use BuddyNext\Profile\ProfileService;
use BuddyNext\Reactions\ReactionService;
use BuddyNext\REST\Router;
use BuddyNext\Spaces\SpaceMemberService;
use BuddyNext\Spaces\SpaceService;
use BuddyNext\Profile\MemberDirectoryService;
use BuddyNext\Search\SearchIndexListener;
use BuddyNext\Search\SearchService;
use BuddyNext\Auth\VerificationListener;
use BuddyNext\Auth\VerificationService;
use BuddyNext\Outbound\OutboundWebhookService;
use BuddyNext\Onboarding\InterestListener;
use BuddyNext\Onboarding\OnboardingListener;
use BuddyNext\Privacy\PrivacyTools;
use BuddyNext\Outbound\OutboundWebhookListener;
use BuddyNext\Outbound\WebhookLogListener;
use BuddyNext\Realtime\TransportFactory;
use BuddyNext\SocialGraph\BlockService;
use BuddyNext\SocialGraph\ConnectionService;
use BuddyNext\SocialGraph\FollowService;
use BuddyNext\SocialGraph\PrivacyService;

/**
 * Plugin bootstrap.
 */
class Plugin {

	/**
	 * Options read on every request (see init()). Hub slug options are primed by
	 * the hub registry itself. Keep this list current: RequestOptionsPrimedTest
	 * fails when an every-request reader queries an option on its own.
	 *
	 * @var string[]
	 */
	public const REQUEST_OPTIONS = array(
		'buddynext_features',
		'buddynext_cookie_consent',
		'buddynext_isolation_strip',
		// Read by the shell, theme bridge and member gates on every community page.
		// Most exist only once an owner changes them from the default, so each was
		// a query per page without a persistent object cache (measured 1.3.0).
		'bn_avatar_style',
		'bn_default_cover_url',
		'bn_role_map_overrides',
		'buddynext_2fa_required',
		'buddynext_brand_color',
		'buddynext_connection_require_note',
		'buddynext_container_width',
		'buddynext_custom_css',
		'buddynext_default_theme',
		'buddynext_email_verify',
		'buddynext_enable_community_mobile_nav',
		'buddynext_enable_community_rail',
		'buddynext_enabled_reactions',
		'buddynext_isolation_enabled',
		'buddynext_logo_url',
		'buddynext_post_edit_window',
		'buddynext_private_community',
		'buddynext_space_creation_role',
		// Directory and feed surfaces: one entry in the same query costs nothing.
		'buddynext_featured_announcement',
		'buddynext_featured_spaces',
		'buddynext_member_dir_columns',
		'buddynext_space_allow_sub',
		'buddynext_space_default_category',
		'buddynext_space_default_type',
		'buddynext_spaces_dir_columns',
	);

	/**
	 * Guards against double-boot.
	 *
	 * @var bool
	 */
	private static bool $booted = false;

	/**
	 * Boot the plugin.
	 *
	 * Called via add_action( 'plugins_loaded', ..., 15 ) in buddynext.php.
	 */
	public static function init(): void {
		if ( self::$booted ) {
			return;
		}

		self::$booted = true;

		// Options read on every request, loaded in ONE query. Without a persistent
		// object cache each get_option() of a non-autoloaded or never-saved option
		// is its own query on every page, REST call, image and heartbeat; priming
		// also remembers the missing ones for the rest of the request.
		wp_prime_option_caches( self::REQUEST_OPTIONS );

		$container = Container::instance();
		self::register_services( $container );

		// Purge a user's social-graph / per-user rows when their account is
		// deleted (any path: admin, CLI, REST) so no orphans are left behind.
		( new \BuddyNext\SocialGraph\UserCleanupListener() )->register();
		// Delete my account: the paused wait, its job, the confirmation link and the paused write gate.
		( new \BuddyNext\Profile\AccountDeletionService() )->register();
		if ( is_admin() ) {
			( new \BuddyNext\Admin\PendingDeletions() )->register();
		}
		( new \BuddyNext\CommunityAdmin\InviteAction() )->register();

		// Invalidate a viewer's directory result cache the moment their block list
		// changes, so a just-blocked member disappears immediately (not after TTL).
		$container->get( 'member_directory' )->register();

		// Hand every space owned by a removed member to an heir (longest-serving
		// moderator, else a site admin). Without this, deleting a user leaves
		// bn_spaces.owner_id pointing at a ghost while their owner row is purged:
		// the space ends up with zero owners and no UI to recover it.
		( new \BuddyNext\Spaces\SpaceSuccession() )->register();

		// Enforce per-space "who can post" + "require approval" at post-save time
		// (the composer gate alone is bypassable via REST).
		( new \BuddyNext\Spaces\SpacePostGuard() )->register();

		// A space's top-contributor list is a GROUP BY over every published post in the
		// space. It is cached (persistently — the target has no object cache), so it has
		// to be dropped when the space's post set changes, or the sidebar goes stale.
		add_action(
			'buddynext_space_posts_changed',
			array( \BuddyNext\Spaces\SpaceService::class, 'bust_top_contributors' )
		);

		// bn_notifications and bn_email_log were append-only — nothing ever deleted from
		// them, so they grew for the life of the site and bloated every backup. Daily,
		// batched age-purge on the owner's retention window.
		( new \BuddyNext\Core\LogRetentionService() )->register();

		// Register the built-in per-space settings as core space fields (stored in
		// bn_space_meta, rendered + saved + REST-exposed through the field engine).
		( new \BuddyNext\Spaces\CoreSpaceFields() )->register();

		// A profile field whose type nothing provides (Pro off) is nobody's to fill in.
		add_filter( 'buddynext_profile_field_is_active', array( \BuddyNext\Profile\FieldType::class, 'only_registered_types' ), 5, 2 );

		// Apply the admin-editable capability → required-role overrides on top of
		// PermissionService's defaults. Registered front + admin (the gate must
		// change everywhere, not just in wp-admin) via the native role-map filter
		// the Roles & Capabilities editor writes (option bn_role_map_overrides).
		add_filter(
			'buddynext_role_map',
			static function ( array $map ): array {
				$overrides = get_option( 'bn_role_map_overrides', array() );
				return is_array( $overrides ) && ! empty( $overrides ) ? array_merge( $map, $overrides ) : $map;
			}
		);

		// Apply admin Appearance options on the front-end (accent colour, default
		// theme, custom CSS). Registered everywhere — branding is not admin-only.
		( new \BuddyNext\Theme\Appearance() )->register();

		// Apply Settings → Navigation overrides (hidden/label/order) to the
		// front-end nav renderers. NavManager (the admin UI) only runs in
		// wp-admin, so this front-end applier is what actually makes those saved
		// settings take effect.
		( new \BuddyNext\Nav\NavOverrides() )->register();
		( new \BuddyNext\Nav\PartnerMobileBar() )->register();

		// Demo members use the undeliverable .invalid domain; never attempt mail to them.
		add_filter( 'pre_wp_mail', array( \BuddyNext\Demo\DemoDataService::class, 'skip_demo_mail' ), 10, 2 );

		// App-parity: add an ISO-8601 UTC `<key>_gmt` sibling to every whitelisted
		// timestamp in buddynext/v1 responses, from one dispatch-time seam rather
		// than per-controller *_gmt patches. Covers feed, comments, spaces,
		// notifications, the member directory and integration-bridge rows, and any
		// future endpoint under the namespace.
		\BuddyNext\Core\Dates::register();
		\BuddyNext\Core\PlainNames::register();

		// Front-end cookie-consent banner (no-op unless the Privacy setting is on).
		( new \BuddyNext\Privacy\CookieConsentService() )->register();

		// Owner-configurable redirect after logout (login + onboarding are applied
		// at their own call sites). No-op until the owner sets a destination.
		\BuddyNext\Core\RedirectSettings::register();
		\BuddyNext\Core\PrivateCommunity::register();

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command( 'buddynext demo', new \BuddyNext\Demo\DemoCommand() );
			\WP_CLI::add_command( 'buddynext cert', new \BuddyNext\Cert\CertCommand() );
			// Sweep spaces orphaned BEFORE succession shipped (owner_id pointing at
			// a deleted user); succession only guards deletions from now on.
			\WP_CLI::add_command( 'buddynext repair-space-owners', \BuddyNext\Spaces\SpaceOwnerRepairCommand::class );
			\WP_CLI::add_command( 'buddynext auto-join-apply', \BuddyNext\Spaces\AutoJoinApplyCommand::class );

			// Search drops a row whose content is gone as it meets it; this cleans the
			// whole index at once after a bulk delete that skipped the owner's hooks.
			\WP_CLI::add_command( 'buddynext repair-search-index', \BuddyNext\Search\SearchIndexRepairCommand::class );

			// Discussions provisioned before visibility was derived from the
			// space type were created world-readable whatever the space was.
			// A one-off sweep, not an activation migration: it changes who can
			// READ existing content, so an owner runs it deliberately.
			\WP_CLI::add_command( 'buddynext repair-discussion-visibility', \BuddyNext\Bridges\DiscussionVisibilityRepairCommand::class );

			// Media stored before the post-privacy sync existed keeps serving at
			// whatever level it was uploaded with until someone re-saves each post by
			// hand. This walks them once. Dry-run first; it only ever tightens.
			\WP_CLI::add_command( 'buddynext reconcile-media-privacy', \BuddyNext\Bridges\MediaPrivacyRepairCommand::class );

			// Handles imported from another platform can hold characters mentions
			// cannot parse (an email in user_nicename), leaving the member silently
			// unmentionable. `check` reports them; `repair` normalises them to
			// WordPress's own nicename rules.
			\WP_CLI::add_command( 'buddynext handles', new \BuddyNext\Profile\HandleCommand() );

			// Bridge staleness gate: reports every integration bridge's version
			// state against its partner (below-floor / partner-ahead-of-tested),
			// so bridges don't silently rot as partners ship. CI-runnable
			// (`--strict` fails on a partner newer than the bridge was built for).
			\WP_CLI::add_command( 'buddynext bridge-status', new \BuddyNext\Integrations\BridgeStatusCommand() );

			// QA fixtures — the ugly states the customer demo must never contain
			// (expired invites, orphaned space owners, cancelled subscriptions,
			// rows backdated past the retention windows) plus the big-site scale
			// data. dev/ is NOT on build-release.sh's RUNTIME allowlist, so the
			// file is absent from a packaged install and this never registers.
			$bn_qa_fixtures = BUDDYNEXT_DIR . 'dev/QaFixturesCommand.php';
			if ( is_readable( $bn_qa_fixtures ) ) {
				require_once $bn_qa_fixtures;
				\WP_CLI::add_command( 'buddynext qa-fixtures', new \BuddyNext\Dev\QaFixturesCommand() );

				// qa-reset removes what the e2e harnesses left behind. Unlike
				// qa-fixtures cleanup it has no manifest to work from - the specs
				// create data the way a member does - so it matches anchored content
				// prefixes and is dry-run unless told otherwise. Same dev/ guard.
				$bn_qa_reset = BUDDYNEXT_DIR . 'dev/QaResetCommand.php';
				if ( is_readable( $bn_qa_reset ) ) {
					require_once $bn_qa_reset;
					\WP_CLI::add_command( 'buddynext qa-reset', new \BuddyNext\Dev\QaResetCommand() );
				}
			}
		}

		// Record last-login time on every login. This MUST be wired
		// unconditionally: logins happen via REST (/auth/login), wp-login.php,
		// and social login — all non-admin contexts where the admin-only
		// Members::register() does not run. Hooking it here (outside is_admin)
		// is what makes the admin Members list show a real last-login instead
		// of always "Never".
		add_action(
			'wp_login',
			array( $container->get( 'admin_members' ), 'handle_last_login' ),
			10,
			2
		);

		if ( is_admin() ) {
			// Keep the generated isolation mu-plugin in lockstep with this plugin.
			// It is stamped with BUDDYNEXT_VERSION, so a cheap Version-header compare
			// on admin loads rewrites it whenever the on-disk copy is missing, from an
			// older release, or its integration list drifted — no manual mu-plugin
			// edits and no separate version to keep in sync.
			add_action( 'admin_init', array( Installer::class, 'maybe_refresh_mu_plugin' ) );

			// A hub whose backing page was withheld because its dependency was
			// missing gets that page the moment the dependency appears — activating
			// WPMediaVerse should not require reactivating BuddyNext to get a
			// working /messages/ page. create_hub_pages() skips hubs whose page
			// already exists, so this is idempotent and costs one option read per
			// admin load in the normal case.
			add_action( 'admin_init', array( self::class, 'create_missing_hub_pages' ) );

			// AdminHub owns the BuddyNext top-level menu and dispatches every
			// section page to its registered tabs. Boot first so feature
			// classes that call AdminHub::register_tab() in their register()
			// methods find the hub already initialised.
			AdminHub::instance()->init();

			// Admin pages call AdminHub::register_tab() with __() labels in their
			// register() methods. Defer registration to `init` so those labels are
			// not evaluated before the textdomain is available (WP 6.7+'s
			// _load_textdomain_just_in_time notice). Every page here only attaches
			// admin_* hooks (admin_menu, admin_init, admin_post_*,
			// admin_enqueue_scripts), all of which fire after init, so the menus
			// and handlers are in place before they are needed.
			add_action(
				'init',
				static function () use ( $container ): void {
					$container->get( 'admin_settings' )->register();
					$container->get( 'admin_members' )->register();
					$container->get( 'admin_spaces' )->register();
					$container->get( 'admin_nav' )->register();
					$container->get( 'admin_email_editor' )->register();
					( new \BuddyNext\Admin\EmailLog() )->register();
					( new \BuddyNext\Admin\GetStartedScreen() )->register();
					( new \BuddyNext\Admin\SetupVideosScreen() )->register();
					( new \BuddyNext\Admin\SetupChecklist() )->register();
					$container->get( 'setup_wizard' )->init();
					( new \BuddyNext\Demo\DemoAdmin() )->register();
					( new \BuddyNext\Admin\AppearanceTab() )->register();
					( new \BuddyNext\Admin\ToolsTab() )->register();
					( new \BuddyNext\Admin\RolesTab() )->register();
					( new \BuddyNext\Admin\IntegrationControlsAdmin() )->register();
					( new \BuddyNext\Admin\IsolationAdmin() )->register();
					( new \BuddyNext\Admin\Insights() )->register();
					( new \BuddyNext\Admin\AnnouncementsAdmin() )->register();
					( new \BuddyNext\Admin\ActivityAdmin() )->register();
					( new \BuddyNext\Admin\ModerationQueue() )->register();
					// "BuddyNext" metabox on Appearance → Menus — add per-member
					// account and auth links to any WordPress menu (resolved by
					// MenuRenderer).
					( new \BuddyNext\Admin\NavMenuMetabox() )->register();
					( new PageSetup() )->register();
				}
			);

			// Redirect to setup wizard on first activation.
			add_action(
				'admin_init',
				static function (): void {
					// Only consume the one-shot activation redirect on a genuine,
					// user-facing admin page load. admin_init also fires for AJAX,
					// REST, cron, Heartbeat and WP-CLI plugin commands (where the redirect's exit
					// ends the command with nothing done); letting any of those
					// read-and-delete the transient was a race that swallowed the
					// redirect before the browser reached the Plugins page.
					if ( wp_doing_ajax() || wp_doing_cron() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
						return;
					}
					// Browser page loads are GET; ignore POST/PUT admin actions.
					if ( 'GET' !== strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ?? 'GET' ) ) ) ) {
						return;
					}
					// Never hijack the screen during bulk (multi-plugin) activation.
					// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only presence check, no state mutation.
					if ( isset( $_GET['activate-multi'] ) ) {
						return;
					}
					if ( ! get_transient( 'buddynext_do_activation_redirect' ) ) {
						return;
					}
					delete_transient( 'buddynext_do_activation_redirect' );
					if ( current_user_can( 'manage_options' ) && '1' !== (string) get_option( 'buddynext_setup_complete', '0' ) ) {
						wp_safe_redirect( admin_url( 'admin.php?page=buddynext-setup' ) );
						exit;
					}
				}
			);

		}

		// Register and enqueue frontend assets.
		$container->get( 'assets' )->init();

		// Strip foreign CSS/JS from BN routes for a uniform, conflict-free UX.
		$container->get( 'asset_isolation' )->init();

		// Keep the isolation mu-plugin's integration allow-list current so it never
		// strips an in-house partner (Career Board, Listora, Gamification, …).
		$container->get( 'plugin_isolation' )->init();

		$container->get( 'rest_router' )->register();

		// Wire avatar filter — replaces Gravatar site-wide with BuddyNext initials SVG.
		$container->get( 'avatars' )->init();

		// Wire social-event hooks to in-app notification routing.
		( new NotificationListener() )->register();
		( new IntegrationNotificationListener() )->register();

		// Wire email verification hooks.
		( new VerificationListener( $container->get( 'verification' ) ) )->register();

		// Wire admin-approval registration emails (pending / approved / rejected).
		( new \BuddyNext\Auth\RegistrationEmailListener() )->register();

		// Social login (OAuth2) — registers configured providers into the
		// buddynext_auth_social_providers seam + handles the OAuth round-trip.
		( new \BuddyNext\Auth\SocialLogin() )->register();

		// Enforce 2FA on WordPress's native sign-in paths (wp-login.php interim
		// challenge + XML-RPC block) so the second factor cannot be bypassed
		// outside the BuddyNext REST login flow.
		( new \BuddyNext\Auth\TwoFactorLoginGuard() )->register();

		// Bring wp-login.php?action=register under the shared registration gate.
		// It is redirected to the BuddyNext sign-up route by default, and when the
		// owner re-enables it, the same policy and spam protection still apply.
		( new \BuddyNext\Auth\CoreRegistration() )->register();

		// The REST mirror of both account holds below. Verification's "full" tier and
		// forced 2FA enrolment hang off template_redirect, which never fires on a REST
		// request -- so over REST neither hold was weaker, it was absent. See
		// RestHoldGate; it runs at rest_pre_dispatch:11, behind PrivateCommunity's
		// anonymous gate at 10.
		( new \BuddyNext\Auth\RestHoldGate() )->register();

		// A hold an add-on places on a member (Pro: "Paying members only"), on the
		// web. RestHoldGate enforces the same hold over REST.
		( new \BuddyNext\Auth\MemberHold() )->register();

		// Enforce 2FA enrolment for the roles the owner requires it of. The setting
		// used to be read and then ignored — purely advisory, surfaced as a UI hint
		// while nothing enforced it, so an owner could "require 2FA for
		// administrators" and simply be wrong about it. Priority 7: after the
		// verification gate (6), so a member confirms their address first.
		add_action( 'template_redirect', array( \BuddyNext\Auth\TwoFactorService::class, 'enforce_enrolment' ), 7 );

		// Blocked-IP gate on sign-in. The blocklist already gated posting,
		// commenting and registration but not authentication, so a blocked address
		// could still sign in and keep using the accounts it already held. Binds to
		// both session-minting chains — see LoginGuard.
		( new \BuddyNext\Auth\LoginGuard() )->register();

		// Site Health: can a logged-out visitor reach the sign-in route, or does a
		// security plugin or host rule block it (the login screens then fall back
		// to the standard WordPress form).
		\BuddyNext\Auth\AuthRestHealth::register();

		// Site Health: warn when every visitor shows one proxy address (the
		// sign-up and sign-in limits would then be shared site-wide).
		\BuddyNext\Moderation\SafeguardService::register_site_health();

		// Sign-in with the @handle on every login form, for logins whose handle
		// differs (a dot becomes a hyphen) - see Handle::authenticate().
		add_filter( 'authenticate', array( \BuddyNext\Profile\Handle::class, 'authenticate' ), 25, 3 );

		// An email username never becomes the public @handle - see Handle::on_user_register().
		add_action( 'user_register', array( \BuddyNext\Profile\Handle::class, 'on_user_register' ), 0 );
		// ...and no later save makes an email address the public name.
		add_filter( 'wp_pre_insert_user_data', array( \BuddyNext\Profile\Handle::class, 'keep_email_out_of_name' ), 10, 4 );
		// A save that changes a member's name or handle refreshes their search index entry.
		add_action( 'profile_update', array( \BuddyNext\Profile\Handle::class, 'reindex_on_identity_change' ), 10, 2 );

		// Approval-mode gate: block sign-in for accounts awaiting administrator
		// approval (set during registration when buddynext_reg_mode = 'approval').
		// Binds to the password chain AND to application passwords, which reach
		// neither `authenticate` nor `wp_authenticate_user` — see ApprovalGuard.
		( new \BuddyNext\Auth\ApprovalGuard() )->register();

		// Wire search index lifecycle hooks — handles async dispatch via Action
		// Scheduler when available, or falls back to synchronous inline indexing.
		$container->get( 'search_index_listener' )->register();

		// Wire hashtag extraction to post_created and bridge index actions.
		( new HashtagListener( $container->get( 'hashtags' ) ) )->register();

		// Wire the on-demand scheduled-post publisher (Free-owned; works without
		// Pro). Posts created with a future scheduled_at publish via a single
		// cron event armed at their due time — no perpetual poll.
		\BuddyNext\Feed\ScheduledPostsPublisher::register();

		// Wire the async link-preview worker. A link post is saved without its
		// preview and the scrape runs here, off the member's request — see
		// PostService::dispatch_link_meta() for why this one has no inline fallback.
		\BuddyNext\Feed\PostService::register_async();
		\BuddyNext\Media\ImageStorageService::register_async();

		// Wire moderation notification/email handlers and daily cron alert.
		( new ModerationListener() )->register();

		// Backfill the directory search mirror for all members when an admin
		// edits a profile field's searchable flag or default visibility, so the
		// change applies to existing members without waiting for each to re-save.
		add_action(
			'buddynext_profile_field_updated',
			static function ( $field_id ) use ( $container ) {
				$container->get( 'profiles' )->rebuild_field_mirror( (int) $field_id );
			},
			10,
			1
		);

		// Batched purge worker for a deleted profile field's stored values
		// (§4.3): each run deletes one bounded chunk of bn_profile_values and
		// re-enqueues itself (Action Scheduler group 'buddynext') while full
		// batches remain — never one unbounded DELETE.
		add_action(
			'buddynext_purge_field_values',
			static function ( $field_id ) use ( $container ) {
				$container->get( 'profiles' )->purge_field_values( (int) $field_id );
			},
			10,
			1
		);

		// A member-type change flips which type-restricted profile groups exist
		// on that member's profile (G2), so the cached get_profile() buckets
		// must not outlive the assignment.
		$bust_profile_on_type_change = static function ( $user_id ) use ( $container ) {
			$container->get( 'profiles' )->invalidate_profile_cache( (int) $user_id );
		};
		add_action( 'buddynext_member_type_assigned', $bust_profile_on_type_change, 10, 1 );
		add_action( 'buddynext_member_type_removed', $bust_profile_on_type_change, 10, 1 );

		// Wire onboarding nudge scheduling and cron handlers.
		( new OnboardingListener() )->register();

		// Wire owner-curated space auto-join (on signup + member-type assignment).
		( new \BuddyNext\Spaces\AutoJoinListener() )->register();

		// Bust per-viewer space-suggestion caches on membership / follow changes.
		( new \BuddyNext\Spaces\SpaceSuggestionListener() )->register();

		// Space rosters follow the read rule: a shadow ban, suspension or block retires them.
		( new \BuddyNext\SocialGraph\ReadRuleListener() )->register();

		// Shareable invite links: inspect ?invite= before the onboarding gate
		// (template_redirect:5) and the space visibility gate (dispatch:10), so a
		// valid link unlocks the space home for the request and, for a member who
		// still owes onboarding, is remembered across the wizard.
		add_action( 'template_redirect', array( \BuddyNext\Spaces\SpaceInviteLinkService::class, 'prime_from_request' ), 4 );

		// Featured spaces get a nudge in feed/explore suggestions (post-cache
		// reranker, behind the member's strongest personal matches).
		add_filter( 'buddynext_space_suggestions', array( \BuddyNext\Spaces\FeaturedSpaces::class, 'boost_suggestions' ), 10, 2 );

		// Invite-link cleanup: drop a member's "joined via link" marker when they
		// leave a space, and across every space on account purge / GDPR erase.
		// Space deletion already clears all bn_space_meta for the space.
		add_action(
			'buddynext_space_member_left',
			static function ( $space_id, $user_id ): void {
				( new \BuddyNext\Spaces\SpaceInviteLinkService() )->forget_member( (int) $space_id, (int) $user_id );
			},
			10,
			2
		);
		add_action(
			'buddynext_purge_user_data',
			static function ( $user_id ): void {
				( new \BuddyNext\Spaces\SpaceInviteLinkService() )->forget_member_everywhere( (int) $user_id );
			},
			10,
			1
		);

		// A comment on a space post counts as space activity (directory "Active"
		// sort), throttled to one write per space per 5 minutes.
		add_action( 'buddynext_comment_created', array( buddynext_service( 'spaces' ), 'touch_activity_from_comment' ), 10, 4 );

		// Bust per-viewer follow- + space-suggestion caches on interest edits.
		( new InterestListener() )->register();

		// Site tracking: a member publishing a post gets a feed card, the way a
		// WordPress community expects. Gated at fire time on the 'blog'
		// integration toggle, so registering the listener costs nothing.
		( new \BuddyNext\Feed\BlogPostListener() )->register();
		( new \BuddyNext\Feed\CardFactsBackfill() )->register();

		// One article, one conversation: comments left on the post and on its
		// feed card mirror each other, so members are not split into two
		// discussions of the same piece depending on where they were standing.
		( new \BuddyNext\Feed\BlogCommentSync() )->register();

		// Wire the WordPress Privacy Tools integration so Tools → Export/Erase
		// Personal Data covers BuddyNext's custom tables and bn_* user meta.
		// Registered unconditionally — admin GDPR/CCPA compliance must always work.
		( new PrivacyTools() )->register();

		// Wire per-session + per-day engagement pulses (streak driver
		// for gamification plugins). Idempotent within a session window
		// and within a UTC calendar day via transient guards.
		( new \BuddyNext\Engagement\SessionTracker() )->register();

		// Online-presence heartbeat — stamps bn_last_active for the logged-in
		// user (zero-JS via template_redirect, topped up by the REST heartbeat).
		( new \BuddyNext\Realtime\PresenceService() )->register();

		// BN-native media assets (grid/tile styles + lightbox). API-level
		// consumption of WPMediaVerse only — BN owns the media UX entirely.
		( new \BuddyNext\Media\MediaAssets() )->register();

		// Wire outbound webhooks (cron retry + domain event listener) only when
		// the opt-in feature is enabled — otherwise no deliveries fire.
		if ( $container->get( 'features' )->is_enabled( 'webhooks' ) ) {
			$container->get( 'webhooks' )->init();
			( new OutboundWebhookListener() )->register();
		}

		// Deliberately NOT inside the `webhooks` feature gate above. That toggle
		// governs OUTBOUND deliveries; this records access grants arriving from a
		// same-site plugin into bn_webhook_log, which is the audit trail for who
		// was given what and is not opt-in. Gating it would mean a site with
		// outbound webhooks switched off kept no record of its membership grants.
		( new WebhookLogListener() )->register();

		// Sidebar feature — Listener registers cache-bust hooks. Conditional
		// per plug-and-play model: only when the feature is bound.
		if ( $container->has( 'sidebar_widgets' ) ) {
			( new \BuddyNext\Sidebar\WidgetListener( $container->get( 'sidebar_cache' ) ) )->register();
		}

		// Surface-scoped right-sidebar widget registry — the single renderer
		// for the whole suite. Free's own widgets and every Pro bridge
		// register a descriptor via buddynext_sidebar_widgets; this renders
		// them. Unconditional (not gated behind the sidebar_widgets cache
		// feature above, which only covers the legacy widget-cache path).
		( new \BuddyNext\Sidebar\SidebarRegistry() )->register();

		// Feed-discovery sidebar widgets (greeting/streak, trending topics,
		// people to follow, your/discover spaces) — self-chromed descriptors
		// registered on the buddynext_sidebar_widgets filter above, scoped to
		// the six feed-shaped surfaces (feed, bookmarks, single-post, search,
		// leaderboard, hashtag).
		( new \BuddyNext\Sidebar\Providers\FeedSidebarProvider() )->register();

		// Hashtag-page sidebar widgets (about this hashtag, related hashtags,
		// top contributors) — self-chromed descriptors registered on the
		// buddynext_sidebar_widgets filter above, scoped to the single
		// `hashtag` surface. Interleaves with FeedSidebarProvider's
		// feed-discovery set (which also covers `hashtag`) by priority.
		// Formerly a bespoke in-body <aside class="bn-hashtag-sidebar">
		// rendered inline by templates/hashtags/feed.php, separate from the
		// shell right sidebar.
		( new \BuddyNext\Sidebar\Providers\HashtagSidebarProvider() )->register();

		// Explore-aside sidebar widgets (community-pulse Pro seat, trending
		// tags, people to discover, browse-by-category) — self-chromed
		// descriptors registered on the buddynext_sidebar_widgets filter
		// above, scoped to the single `explore` surface.
		( new \BuddyNext\Sidebar\Providers\ExploreSidebarProvider() )->register();

		// Member-directory sidebar widgets (online-now, by-type) — titled
		// cards using the registry's default chrome, scoped to the single
		// `members` surface. Formerly two buddynext_right_sidebar add_action()
		// callbacks inline in templates/directory/members.php.
		( new \BuddyNext\Sidebar\Providers\MembersSidebarProvider() )->register();

		// Spaces-directory sidebar widgets (suggested, your spaces, popular) —
		// titled cards using the registry's default chrome, scoped to the
		// single `spaces` surface. Suggested and popular are mutually
		// exclusive (popular is the fallback when suggested has no content).
		// Formerly a single buddynext_right_sidebar add_action() callback
		// inline in templates/spaces/directory.php.
		( new \BuddyNext\Sidebar\Providers\SpacesDirectorySidebarProvider() )->register();

		// Single-space sidebar widgets (about, sub-spaces, owner/moderators,
		// members preview, top contributors) — titled cards using the registry's
		// default chrome, scoped to the single `space` surface. The
		// members-preview card is skipped on the Members tab. Formerly a single
		// buddynext_right_sidebar add_action() callback registered inline by
		// templates/parts/space-sidebar.php on every space sub-page.
		( new \BuddyNext\Sidebar\Providers\SpaceSidebarProvider() )->register();

		// Member-profile sidebar widgets (profile strength, connect, work
		// experience, education, interests, skills, member-of spaces) —
		// self-chromed descriptors registered on the buddynext_sidebar_widgets
		// filter above, scoped to the single `profile` surface. Profile
		// Strength is own-profile-only. Formerly a single buddynext_right_sidebar
		// add_action() callback registered inline by templates/profile/view.php.
		( new \BuddyNext\Sidebar\Providers\ProfileSidebarProvider() )->register();

		// Notifications sidebar widgets (quick filters, per-type breakdown,
		// recent actors, preferences link, "this week" stats, muted list) —
		// self-chromed descriptors registered on the buddynext_sidebar_widgets
		// filter above, scoped to the single `notifications` surface. "This
		// week" stats and muted list are logged-in-only. Formerly a single
		// buddynext_right_sidebar add_action() callback registered inline by
		// templates/notifications/index.php.
		( new \BuddyNext\Sidebar\Providers\NotificationsSidebarProvider() )->register();

		// Member-directory facet counts — busted whenever a member enters or leaves the
		// groups the counts exclude (suspended / shadow-banned / directory opt-out).
		( new \BuddyNext\Profile\MemberDirectoryListener() )->register();

		// Author links (bylines, author boxes, archive headers) go to the member's profile.
		( new \BuddyNext\Profile\AuthorLinkListener() )->register();

		// Explore decks — busted on a block (the deck hides blocked members, and a block
		// must bite immediately) and on new content.
		( new \BuddyNext\Feed\ExploreListener() )->register();

		// Page cache — guests get cached copies of the public hubs, and a feed item is
		// not a WordPress post, so no cache plugin purges them on its own.
		( new PageCachePurger() )->register();

		// Feed cache — always bound (feed is mandatory). Listener busts
		// the writer's first-page cache on post_created / post_deleted.
		( new \BuddyNext\Feed\FeedListener( $container->get( 'feed_cache' ) ) )->register();

		// Bust the cached streak summary when the member does one of the three things it
		// counts (post / comment / reaction). It previously had a 300s TTL and no bust at
		// all, so the member extended their streak and kept seeing the old number for five
		// minutes — on a card whose only job is immediate feedback.
		( new \BuddyNext\Engagement\StreakListener() )->register();
		// Space albums live and die with their space; without this they orphan
		// onto the profile of whoever created them.
		( new \BuddyNext\Media\SpaceAlbumListener() )->register();

		// Wire email dispatch to the notification created action.
		( new EmailDispatchListener(
			$container->get( 'email_sender' ),
			$container->get( 'notification_prefs' )
		) )->register();

		// Register Gutenberg blocks and block patterns.
		( new BlockRegistrar() )->init();
		\BuddyNext\Blocks\BlockOutput::boot();

		// Resolve BuddyNext `#bn-*` menu items to the current member in any WP
		// menu (and hide items that do not match the visitor's login state).
		( new \BuddyNext\Nav\MenuRenderer() )->register();

		// Core navigation providers — register the built-in items for each surface
		// into the NavRegistry (resolved lazily per request via buddynext_nav()).
		( new \BuddyNext\Nav\Providers\ProfileNav() )->register();
		( new \BuddyNext\Nav\Providers\SpaceNav() )->register();

		// Populate the hub registry on init:0 — before the router's init:10
		// rewrite registration, but late enough that the descriptors' translated
		// titles no longer trip WP 6.7's _load_textdomain_just_in_time notice
		// (translations must not load before init). Activation-time consumers
		// (Installer::create_hub_pages) self-populate via their has('feed')
		// guard; URL helpers called earlier read CoreHubs::DEFAULT_SLUGS.
		add_action(
			'init',
			static function (): void {
				CoreHubs::register( HubRegistry::instance() );
			},
			0
		);

		// Register URL rewrite rules for pretty profile URLs.
		( new PageRouter() )->init();

		// Register core shortcodes.
		$container->get( 'shortcodes' )->init();

		// Register sidebar widgets.
		$container->get( 'widgets' )->init();

		// Register PWA manifest + service worker — only when the PWA capability is on
		// (FeatureRegistry 'pwa', default-on). Off = the service never boots, so no
		// manifest link, no service-worker registration, no REST routes; the owner's
		// switch actually controls the installable app instead of being a no-op. Read
		// the features service directly (not buddynext_feature_enabled(), which
		// returns its default before buddynext_loaded has fired — and this runs
		// during init, before that action), mirroring the webhooks gate above.
		if ( $container->get( 'features' )->is_enabled( 'pwa' ) ) {
			$container->get( 'pwa' )->init();
		}

		// Emit CSS custom-property token block on wp_head.
		( new TokenService() )->init();

		// Register WP-Cron schedules and recurring events.
		( new CronScheduler() )->init();

		// Handle the one-time post-activation reindex cron (scheduled by Installer
		// when Action Scheduler is absent and the container is not yet available).
		add_action( 'buddynext_reindex_all_cron', array( SearchService::class, 'reindex_all_cron' ) );

		// Register navigation menu locations + custom meta box in Appearance > Menus.
		// On init (>= 11, after load_plugin_textdomain at init:10) so the location
		// label resolves in the active locale — after_setup_theme fires before the
		// textdomain loads and tripped _load_textdomain_just_in_time on WP 6.7+.
		add_action( 'init', array( new self(), 'register_nav_menus' ), 11 );
		add_action( 'admin_head-nav-menus.php', array( new self(), 'add_nav_menu_meta_box' ) );

		// Level 2 context nav — per-section sub-navigation items.
		add_filter( 'buddynext_context_nav', array( new self(), 'register_context_nav' ), 10, 2 );

		// Withhold a hub's backing page while the hub cannot work — see
		// CoreHubs::should_create_hub_page().
		add_filter( 'buddynext_create_hub_page', array( CoreHubs::class, 'should_create_hub_page' ), 10, 2 );

		// Boot first-party bridges at plugins_loaded:25 so they fire after both
		// BuddyNext (priority 15) and Pro plugins like Jetonomy Pro / WPMediaVerse Pro
		// (priority 20). Each bridge guards itself via class_exists checks at hook time.
		add_action(
			'plugins_loaded',
			static function (): void {
				do_action( 'buddynext_load_bridges' );
			},
			25
		);

		// Addons register after the first-party bridges have wired, so an addon can rely on them.
		add_action( 'buddynext_load_bridges', array( \BuddyNext\Addons\AddonRegistry::instance(), 'boot' ), 20 );
		// The Portfolio profile tab every integration's panels register into.
		( new \BuddyNext\Profile\SuitePanelHost() )->register();
		( new \BuddyNext\Spaces\SpaceLinkService() )->register();
		( new \BuddyNext\Spaces\AutoJoinBackfill() )->register();
		add_action( \BuddyNext\Spaces\SpaceService::DELETE_HOOK, array( new \BuddyNext\Spaces\SpaceService(), 'run_delete_chunk' ), 10, 2 );

		add_action(
			'buddynext_load_bridges',
			function (): void {
				// BuddyX is a theme bridge, not a togglable feature — always wire it.
				( new BuddyXBridge() )->init();

				// Integration bridges are wired unconditionally; each self-guards via
				// class_exists/function_exists when its partner plugin is absent, and
				// its surfaces gate on the per-aspect Integrations toggle
				// (buddynext_integration_enabled). That per-aspect toggle is the SINGLE
				// source of truth for turning an integration on/off — there is no
				// separate Features-tab master switch for bridges (Free and Pro gate
				// identically). CareerBoardBridge follows the same rule in Pro.
				$wpmediaverse = new WPMediaVerseBridge();

				// The DM safety gates are wired whenever the engine is present, never
				// behind an integration toggle: BuddyNext's own /messages/ hub reaches
				// the engine through MessagesData -> MediaClient -> the engine's
				// container, never through this bridge, so gating the checks would
				// disable bn_blocks and DM-privacy while members kept sending. Who may
				// message whom is WPMediaVerse's setting (BuddyNext only shows it).
				$wpmediaverse->init_dm_gates();

				$wpmediaverse->init();

				( new GamificationBridge() )->init();
				// Gamification's Achievements profile tab (badge grid + standing).
				( new \BuddyNext\Profile\GamificationAchievements() )->register();
				// Gamification's Points tab (recent ledger + how-to-earn guide).
				( new \BuddyNext\Profile\GamificationPoints() )->register();
				// Gamification's Kudos tab (peer recognition: give + received).
				( new \BuddyNext\Profile\GamificationKudos() )->register();

				( new JetonomyBridge() )->init();

				// Eventonomy 2.0.0 asks who counts as a member of an event; the event's Space answers (Free: Space
				// types and roster; plan gating joins in when BuddyNext Pro is active). Inert on an older Eventonomy.
				( new EventonomyAccess() )->init();

				// Eventonomy 4+ closes a deleted Space's events and cancels a leaving member's registrations when told.
				( new \BuddyNext\Bridges\EventonomySpaceLifecycle() )->init();
				// The words and button a blocked viewer sees on a Space-members event.
				( new \BuddyNext\Bridges\EventonomyTeaser() )->init();

				// WB Member Blog: the member's published WordPress posts as an
				// Articles profile tab. The FEED half needs no bridge — BlogPostListener
				// already publishes a typed `article` card on publish — so this adds
				// only the profile surface and the owner's route back to the dashboard.
				( new MemberBlogBridge() )->init();
			}
		);

		/**
		 * Fires when BuddyNext is fully initialised.
		 *
		 * Pro plugin and any third-party extensions hook here.
		 */
		do_action( 'buddynext_loaded' );
	}

	/**
	 * Register BuddyNext navigation menu locations with WordPress.
	 *
	 * Hooked to `after_setup_theme` so themes can override or extend these
	 * locations in their own `after_setup_theme` callback.
	 *
	 * @return void
	 */
	public function register_nav_menus(): void {
		register_nav_menus(
			array(
				'buddynext-community' => __( 'BuddyNext Community Nav', 'buddynext' ),
			)
		);
	}

	/**
	 * Register Level 2 context nav items for core sections.
	 *
	 * Bridges (Jetonomy, WPMediaVerse) add their own items at higher priority.
	 *
	 * @param array  $items   Existing context nav items.
	 * @param string $section Current active section from main nav.
	 * @return array
	 */
	public function register_context_nav( array $items, string $section ): array {
		$current_url = home_url( add_query_arg( array() ) );

		switch ( $section ) {
			case 'spaces':
				// Space-level context nav is handled by the space template's own tab bar.
				break;

			case 'notifications':
				// Notification filters are inline in the template — no L2 nav needed.
				break;

			default:
				// No default context nav for feed, members, messages — these are single-purpose.
				break;
		}

		return $items;
	}

	/**
	 * Add a "BuddyNext Pages" meta box to Appearance > Menus.
	 *
	 * Lists all community pages so site owners can add Feed, Members, Spaces,
	 * Media, Discussions, Notifications, Messages to any WP nav menu.
	 */
	public function add_nav_menu_meta_box(): void {
		add_meta_box(
			'buddynext-nav-menu-pages',
			__( 'BuddyNext Pages', 'buddynext' ),
			array( $this, 'render_nav_menu_meta_box' ),
			'nav-menus',
			'side',
			'default'
		);
	}

	/**
	 * Render the BuddyNext pages meta box content.
	 *
	 * Uses the Walker_Nav_Menu_Checklist pattern so checked items can be
	 * added to the menu via the standard "Add to Menu" button.
	 */
	public function render_nav_menu_meta_box(): void {
		// WP core exposes the active menu id as a global, not a function — the
		// "Add to Menu" button is disabled until a menu is selected.
		global $nav_menu_selected_id;

		$pages = array(
			array(
				'title' => __( 'Activity', 'buddynext' ),
				'url'   => PageRouter::activity_url(),
			),
			array(
				'title' => __( 'Explore', 'buddynext' ),
				'url'   => PageRouter::explore_url(),
			),
			array(
				'title' => __( 'Members', 'buddynext' ),
				'url'   => PageRouter::people_url(),
			),
			array(
				'title' => __( 'Spaces', 'buddynext' ),
				'url'   => PageRouter::spaces_url(),
			),
			array(
				'title' => __( 'Notifications', 'buddynext' ),
				'url'   => PageRouter::notifications_url(),
			),
			array(
				'title' => __( 'Search', 'buddynext' ),
				'url'   => PageRouter::search_url(),
			),
		);
		// No Leaderboard entry when the owner handed the leaderboard to Jetonomy, or
		// when WB Gamification is not active: the link would only open a notice that
		// the leaderboard needs that plugin (same test the page itself uses).
		if ( function_exists( 'wb_gam_get_leaderboard' ) && ! \BuddyNext\Bridges\GamificationBridge::leaderboard_deferred() ) {
			$pages[] = array(
				'title' => __( 'Leaderboard', 'buddynext' ),
				'url'   => PageRouter::leaderboard_url(),
			);
		}
		// Offer Messages only while messaging is on, so a new menu item is never a dead end.
		if ( \BuddyNext\Messages\MessagesData::entry_enabled() ) {
			array_splice(
				$pages,
				5,
				0,
				array(
					array(
						'title' => __( 'Messages', 'buddynext' ),
						'url'   => PageRouter::messages_url(),
					),
				)
			);
		}

		// Add Jetonomy pages if active.
		if ( class_exists( 'Jetonomy\Jetonomy' ) && function_exists( 'Jetonomy\base_url' ) ) {
			$jt_base = \Jetonomy\base_url();
			$pages[] = array(
				'title' => __( 'Discussions', 'buddynext' ),
				'url'   => $jt_base . '/',
			);
		}

		// Add WPMediaVerse pages if active — resolved from MediaVerse's own
		// configured Explore page (never a hardcoded /media/, which 404s the
		// moment the site renames or relocates that page).
		if ( class_exists( 'WPMediaVerse\Core\Plugin' ) ) {
			$mvs_explore_id = (int) get_option( 'mvs_page_explore', 0 );
			$mvs_url        = $mvs_explore_id > 0 ? (string) get_permalink( $mvs_explore_id ) : '';
			if ( '' !== $mvs_url ) {
				$pages[] = array(
					'title' => __( 'Media', 'buddynext' ),
					'url'   => $mvs_url,
				);
			}
		}

		// Build fake post objects for Walker_Nav_Menu_Checklist.
		$items = array();
		$i     = -1;
		foreach ( $pages as $page ) {
			$item                   = new \stdClass();
			$item->ID               = $i;
			$item->object_id        = $i;
			$item->db_id            = 0;
			$item->object           = 'buddynext';
			$item->menu_item_parent = 0;
			$item->type             = 'custom';
			$item->title            = $page['title'];
			$item->url              = $page['url'];
			$item->target           = '';
			$item->attr_title       = '';
			$item->description      = '';
			$item->classes          = array();
			$item->xfn              = '';
			$items[]                = $item;
			--$i;
		}

		$walker = new \Walker_Nav_Menu_Checklist( array() );
		?>
		<div id="buddynext-pages" class="posttypediv">
			<div id="tabs-panel-buddynext-pages" class="tabs-panel tabs-panel-active">
				<ul id="buddynext-pages-checklist" class="categorychecklist form-no-clear">
					<?php echo walk_nav_menu_tree( array_map( 'wp_setup_nav_menu_item', $items ), 0, (object) array( 'walker' => $walker ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- walker generates escaped HTML ?>
				</ul>
			</div>
			<p class="button-controls wp-clearfix">
				<span class="list-controls">
					<label class="arrangement-fields">
						<input type="checkbox" class="select-all" value="1">
						<?php esc_html_e( 'Select All', 'buddynext' ); ?>
					</label>
				</span>
				<span class="add-to-menu">
					<input type="submit"<?php wp_nav_menu_disabled_check( $nav_menu_selected_id ); ?> class="button-secondary submit-add-to-menu right" value="<?php esc_attr_e( 'Add to Menu', 'buddynext' ); ?>" name="add-buddynext-pages-menu-item" id="submit-buddynext-pages">
				</span>
			</p>
		</div>
		<?php
	}

	/**
	 * Bind core services into the container.
	 *
	 * @param Container $container DI container.
	 */
	private static function register_services( Container $container ): void {
		/**
		 * Fires before BuddyNext registers its core services.
		 *
		 * Bindings registered here are overridden by the core bindings below, so
		 * use this for new services. To REPLACE a core service, rebind it on
		 * buddynext_services_registered instead (fires after the core bindings).
		 *
		 * @param Container $container The service container.
		 */
		do_action( 'buddynext_register_services', $container );

		$container->bind( 'permissions', fn() => new PermissionService() );
		$container->bind( 'roles', fn() => new RoleService() );
		$container->bind( 'cache', fn() => new CacheService() );
		$container->bind( 'counters', fn() => new CounterService() );
		$container->bind( 'abilities', fn() => new Abilities() );
		$container->bind( 'follows', fn() => new FollowService() );
		$container->bind( 'connections', fn() => new ConnectionService() );
		$container->bind( 'blocks', fn() => new BlockService() );
		$container->bind(
			'privacy',
			fn( $c ) => new PrivacyService(
				$c->get( 'follows' ),
				$c->get( 'connections' ),
				$c->get( 'blocks' )
			)
		);
		$container->bind( 'safeguard', fn() => new SafeguardService() );
		$container->bind( 'post_service', fn() => new PostService() );
		$container->bind( 'feed_cache', fn() => new \BuddyNext\Feed\FeedCache() );
		$container->bind( 'feed', fn( $c ) => new FeedService( $c->get( 'follows' ), $c->get( 'post_service' ), $c->get( 'feed_cache' ) ) );
		$container->bind( 'polls', fn() => new PollService() );
		$container->bind( 'bookmarks', fn() => new BookmarkService() );
		$container->bind( 'shares', fn() => new ShareService() );
		$container->bind( 'profiles', fn() => new ProfileService() );

		// The shared registration gate. Every signup door — the BuddyNext form,
		// its REST endpoint, social login, and the WordPress core form — consumes
		// these three, so an owner's policy binds on all of them equally.
		$container->bind( 'registration_policy', fn() => new \BuddyNext\Auth\RegistrationPolicy() );
		$container->bind( 'registration', fn() => new \BuddyNext\Auth\RegistrationService() );
		$container->bind( 'session', fn() => new \BuddyNext\Auth\SessionIssuer() );

		$container->bind( 'avatars', fn() => new AvatarService() );
		$container->bind( 'search', fn() => new SearchService() );
		$container->bind( 'search_index_listener', fn() => new SearchIndexListener() );
		$container->bind( 'member_directory', fn() => new MemberDirectoryService() );
		$container->bind( 'spaces', fn() => new SpaceService() );
		$container->bind( 'space_members', fn() => new SpaceMemberService() );
		$container->bind( 'cross_space_activity', fn() => new \BuddyNext\Spaces\CrossSpaceActivityService() );
		$container->bind( 'notifications', fn() => new NotificationService() );
		$container->bind( 'shell_nav', fn() => new \BuddyNext\Nav\ShellNavService() );
		$container->bind( 'notification_prefs', fn() => new NotificationPrefService() );
		$container->bind( 'notification_message', fn() => new NotificationMessageService() );
		$container->bind( 'notification_pref_catalogue', fn() => new \BuddyNext\Notifications\NotificationPrefCatalogue() );
		$container->bind(
			'email_sender',
			fn( $c ) => new EmailSender( $c->get( 'notification_prefs' ), $c->get( 'notification_pref_catalogue' ) )
		);
		$container->bind( 'reactions', fn() => new ReactionService() );
		$container->bind( 'comments', fn() => new CommentService() );
		$container->bind( 'hashtags', fn() => new HashtagService() );
		$container->bind( 'moderation', fn() => new ModerationService() );
		$container->bind( 'mod_log', fn() => new ModerationLogService() );
		$container->bind( 'member_types', fn( $c ) => new \BuddyNext\MemberTypes\MemberTypeService( $c->get( 'cache' ) ) );
		$container->bind( 'rest_router', fn() => new Router() );
		$container->bind( 'template_loader', fn() => new TemplateLoader() );
		$container->bind( 'assets', fn() => new AssetService() );
		$container->bind( 'asset_isolation', fn() => new AssetIsolation() );
		$container->bind( 'plugin_isolation', fn() => new PluginIsolation() );
		$container->bind( 'admin_settings', fn() => new Settings() );
		$container->bind( 'admin_members', fn() => new Members() );
		$container->bind( 'admin_spaces', fn() => new Spaces() );
		$container->bind( 'admin_nav', fn() => new NavManager() );
		$container->bind( 'admin_email_editor', fn() => new EmailEditor() );
		$container->bind( 'shortcodes', fn() => new ShortcodeService() );
		$container->bind( 'widgets', fn() => new WidgetService() );
		$container->bind( 'pwa', fn() => new PwaService() );
		$container->bind( 'webhooks', fn() => new OutboundWebhookService() );

		// Feature registry — site-owner controls which Layer 2 features are
		// active. Mandatory tier is always on; default_on can be disabled;
		// opt_in must be enabled. See docs/specs/MODULAR-ARCHITECTURE.md.
		$container->bind( 'features', fn() => new FeatureRegistry() );
		$features = $container->get( 'features' );

		// Sidebar widget feature — Service + Cache pair. Bound only when
		// the registry says enabled (default_on tier; owner can disable in
		// Settings → Features).
		if ( $features->is_enabled( 'sidebar' ) ) {
			$container->bind( 'sidebar_cache', fn() => new \BuddyNext\Sidebar\WidgetCache() );
			$container->bind(
				'sidebar_widgets',
				fn( $c ) => new \BuddyNext\Sidebar\WidgetService( $c->get( 'sidebar_cache' ) )
			);
		}
		$container->bind( 'verification', fn() => new VerificationService() );
		$container->bind( 'onboarding', fn() => new \BuddyNext\Onboarding\OnboardingService() );
		$container->bind( 'invite', fn() => new \BuddyNext\Onboarding\InviteService() );
		$container->bind( 'setup_wizard', fn() => new \BuddyNext\Onboarding\SetupWizard() );
		$container->bind( 'realtime', fn() => TransportFactory::current() );

		/**
		 * Fires after all BuddyNext core services are bound, before any are
		 * resolved. Rebind a key here to REPLACE a core service with your own
		 * implementation (the container resolves lazily, so a rebind at this
		 * point wins). Hook early (low priority) to win over later listeners.
		 *
		 * @param Container $container The service container.
		 */
		do_action( 'buddynext_services_registered', $container );

		// Abilities must be registered at plugins_loaded:15 so they are
		// available before rest_api_init and admin_menu fire.
		$container->get( 'abilities' )->register();
	}

	// ── White-label helpers ───────────────────────────────────────────────────

	/**
	 * Return the filterable brand name for this plugin.
	 *
	 * Pro white-label builds hook buddynext_brand_name to substitute the
	 * operator's own product name throughout the UI without forking templates.
	 * Free always returns 'BuddyNext'.
	 *
	 * Note: This helper exposes the seam only — the current codebase does NOT
	 * automatically replace every hardcoded 'BuddyNext' string in templates.
	 * A future Pro feature audit will sweep templates and call Plugin::brand_name()
	 * where the string is user-visible.
	 *
	 * @since 1.0.0
	 *
	 * @return string Brand name. Default 'BuddyNext'.
	 */
	public static function brand_name(): string {
		/**
		 * Filter the plugin brand name shown in the community UI.
		 *
		 * @since 1.0.0
		 *
		 * @param string $name Default brand name. Default 'BuddyNext'.
		 */
		return (string) apply_filters( 'buddynext_brand_name', 'BuddyNext' );
	}

	/**
	 * Return the filterable brand logo URL for this plugin, or null when unset.
	 *
	 * Pro white-label builds hook buddynext_brand_logo_url to supply a custom
	 * logo image URL. Free returns null (no custom logo — templates fall back
	 * to text or the default SVG icon).
	 *
	 * @since 1.0.0
	 *
	 * @return string|null Absolute URL to the logo image, or null if not configured.
	 */
	public static function brand_logo_url(): ?string {
		/**
		 * Filter the plugin brand logo URL shown in the community UI.
		 *
		 * Return an absolute https:// URL pointing to the logo image (PNG or SVG
		 * recommended). Return null to use the default text/icon fallback.
		 *
		 * @since 1.0.0
		 *
		 * @param string|null $url Logo image URL or null. Default null.
		 */
		$url = apply_filters( 'buddynext_brand_logo_url', null );

		return ( null !== $url && '' !== $url ) ? (string) $url : null;
	}

	/**
	 * Validate and move an uploaded logo file into the uploads dir.
	 *
	 * One shared implementation so every "upload a logo" surface uses the
	 * identical flow, limits, and error codes instead of each rolling its own.
	 * A single site asset (not per-member), so a plain wp_handle_upload is the
	 * right tool — no attachment row, no ImageStorageService variations.
	 * Callers must verify the request nonce + capability before calling this.
	 *
	 * Since 1.0.4 the free Appearance logo and the Pro White-label logo save a
	 * media-library / pasted URL (AdminPageBase::render_media_row), so current
	 * code no longer calls this. Retained because Pro <= 1.0.3's White-label
	 * save posts a file and calls this method — removing it would fatal a site
	 * that updates free ahead of Pro.
	 *
	 * @param string $file_key The $_FILES key holding the uploaded logo.
	 * @return string|\WP_Error URL on success; \WP_Error (code logo_size|logo_type|logo_upload) on failure.
	 */
	public static function handle_logo_upload( string $file_key ) {
		// phpcs:disable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.NonceVerification.Missing -- caller verifies nonce + cap; raw $_FILES is handled by wp_handle_upload.
		$file = isset( $_FILES[ $file_key ] ) && is_array( $_FILES[ $file_key ] ) ? $_FILES[ $file_key ] : array();
		// phpcs:enable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.NonceVerification.Missing

		if ( UPLOAD_ERR_OK !== (int) ( $file['error'] ?? UPLOAD_ERR_NO_FILE ) ) {
			return new \WP_Error( 'logo_upload', __( 'Logo upload failed.', 'buddynext' ) );
		}
		if ( (int) ( $file['size'] ?? 0 ) > 2 * 1024 * 1024 ) {
			return new \WP_Error( 'logo_size', __( 'Logo exceeds the 2MB limit.', 'buddynext' ) );
		}

		$check = wp_check_filetype_and_ext( (string) ( $file['tmp_name'] ?? '' ), (string) ( $file['name'] ?? '' ) );
		// SVG is deliberately NOT allowed: it is an XML document that can carry a
		// <script>, so an uploaded logo would be a stored-XSS vector served inline
		// to every visitor, and BuddyNext ships no SVG sanitizer. Raster formats
		// only; a site that truly needs an SVG logo can add one through the theme.
		$allowed = array( 'image/png', 'image/jpeg', 'image/webp' );
		$type    = (string) $check['type'];
		if ( ! in_array( $type, $allowed, true ) ) {
			return new \WP_Error( 'logo_type', __( 'Logo file type not allowed.', 'buddynext' ) );
		}

		if ( ! function_exists( 'wp_handle_upload' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}

		$data = array(
			'name'     => sanitize_file_name( (string) ( $file['name'] ?? '' ) ),
			'type'     => $type,
			'tmp_name' => (string) ( $file['tmp_name'] ?? '' ),
			'error'    => (int) ( $file['error'] ?? UPLOAD_ERR_NO_FILE ),
			'size'     => (int) ( $file['size'] ?? 0 ),
		);

		$result = wp_handle_upload( $data, array( 'test_form' => false ) );
		if ( isset( $result['url'] ) && ! isset( $result['error'] ) ) {
			return esc_url_raw( (string) $result['url'] );
		}
		return new \WP_Error( 'logo_upload', __( 'Logo upload failed.', 'buddynext' ) );
	}

	/**
	 * Create any hub backing page that was withheld while its dependency was missing.
	 *
	 * The Messages hub needs the WPMediaVerse engine, so its page is not created
	 * on a site without it (CoreHubs::should_create_hub_page). When MediaVerse is
	 * activated later, the page should simply appear — an owner should not have to
	 * deactivate and reactivate BuddyNext to get a working /messages/ route.
	 *
	 * Creation only. Nothing here removes or edits a page: if MediaVerse is
	 * deactivated again, the page the owner now has stays exactly as it is, and
	 * the route explains itself rather than disappearing.
	 *
	 * @since 1.1.6
	 *
	 * @return void
	 */
	public static function create_missing_hub_pages(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		if ( Installer::missing_hub_pages() ) {
			Installer::create_hub_pages();
		}
	}
}
