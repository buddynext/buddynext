<?php
/**
 * Reset BuddyNext's in-memory state between tests.
 *
 * WP_UnitTestCase wraps every test in a transaction and rolls it back, so the
 * DATABASE returns to its prior state. Nothing rolls back a PHP static. Any class
 * that memoises an answer therefore carries it into the next test, where the
 * database it was derived from no longer says the same thing.
 *
 * That is the second cause of this suite's non-determinism (the first was the
 * installer's DDL breaking the transaction outright — Free ea38d182). It shows up
 * as tests that pass alone and fail in company, with the failing set shifting run
 * to run:
 *
 *   BlockService::$blocking_pair_cache      → privacy and visibility tests
 *   PermissionService::$role_map_cache      → 401 where 200 was expected
 *   Sidebar\Surface::$current / $context    → sidebar descriptor counts
 *   ModerationService::$reasons_cache       → moderation reason lookups
 *   the registry singletons                 → whatever a prior test registered
 *
 * Registered as a PHPUnit hook rather than a base class, deliberately: 2,462 tests
 * extend WP_UnitTestCase directly, and a new one always will. A hook cannot be
 * forgotten by the next person writing a test.
 *
 * ## Why reflection rather than reset methods
 *
 * Several of these have no public reset and should not grow one just to satisfy
 * the suite — a production API that exists only for tests is worse than the
 * reflection here, which is confined to this file.
 *
 * Reflection is used uniformly, including for the few classes that DO have a
 * reset method. Restoring a declared value is the whole job, and mixing two
 * mechanisms would mean the behaviour of this hook depended on which class it was
 * clearing — the sort of difference nobody remembers when adding the next entry.
 *
 * ## The list cannot rot
 *
 * {@see \BuddyNext\Tests\Support\StaticStateInventoryTest} enumerates every static
 * property under includes/ and fails when one is neither reset here nor listed as
 * deliberately persistent, and fails on any function-local `static $x` (which
 * reflection cannot reach, so it must be a property instead). A new memo added
 * next year is a failing test, not a new flake.
 *
 * @package BuddyNext\Tests\Support
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Support;

use PHPUnit\Runner\BeforeTestHook;

/**
 * Clears memoised state before each test.
 */
final class StateReset implements BeforeTestHook {

	/**
	 * Statics that memoise a DERIVED answer and must be cleared between tests.
	 *
	 * class => [ property => value to restore ]
	 *
	 * @var array<class-string, array<string, mixed>>
	 */
	public const MEMOS = array(
		// Sprite mode is per page render; a test that opens it must not leave the next
		// test's icons as <use> references to a sprite that was never printed.
		// An auto-join run in progress cannot outlive the request that started it.
		\BuddyNext\Spaces\AutoJoinBackfill::class          => array( 'depth' => 0 ),
		// The reset being requested belongs to one request.
		\BuddyNext\Auth\AuthController::class           => array( 'reset_destination' => '' ),
		// Set only while BuddyNext writes its own auth cookie, cleared in a finally.
		\BuddyNext\Auth\SessionIssuer::class            => array( 'issuing' => false ),
		// The sign-in being judged belongs to one request.
		\BuddyNext\Auth\ApprovalGuard::class             => array(
			'destination'   => '',
			'signed_out_as' => 0,
		),
		// The phone bar is printed once per page.
		\BuddyNext\Nav\PartnerMobileBar::class           => array( 'printed' => false ),
		// A system join in progress cannot outlive the request that started it.
		\BuddyNext\Spaces\SpaceLinkService::class          => array(
			'system_depth' => 0,
			'source_joins' => array(),
		),
		// Welcomes held for the end of one request are that request's.
		\BuddyNext\Auth\RegistrationEmailListener::class => array( 'held' => array() ),
		// Event access answers (per viewer and event) are remembered for one request.
		\BuddyNext\Bridges\EventonomyAccess::class          => array(
			'ids_memo' => array(),
			'memo'     => array(),
		),
		// Request-scope state of the bridges and services: each is restored to its declared default before every test.
		\BuddyNext\Bridges\EventonomySpaceLifecycle::class => array(
			'announced' => array(),
		),
		\BuddyNext\Bridges\MemberBlogBridge::class        => array(
			'held_post'  => null,
			'write_page' => 0,
		),
		\BuddyNext\Feed\ArticleProvider::class            => array(
			'resolved' => array(),
		),
		// Active-member answers are remembered for one request.
		\BuddyNext\Auth\MemberHold::class               => array(
			'active_memo' => array(),
		),
		\BuddyNext\Moderation\SafeguardService::class     => array(
			'bulk_depth' => 0,
		),
		\BuddyNext\Notifications\EmailDefaults::class     => array(
			'seeds' => array(),
		),
		// Onboarding suggestions are computed once per request.
		\BuddyNext\Onboarding\OnboardingService::class => array(
			'suggestions' => array(),
		),
		// Avatar file checks are remembered for one request.
		\BuddyNext\Profile\AvatarService::class         => array(
			'file_checked' => array(),
		),
		// Modules switched off by a failure last only for the request that failed.
		\BuddyNext\Addons\ModuleWiring::class              => array(
			'disabled' => array(),
		),
		\BuddyNext\Core\IconService::class                 => array(
			'sprite_open'       => false,
			'symbols'           => array(),
			'printed'           => array(),
			'rendered'          => array(),
			'category_icon_map' => null,
		),
		// Built from remove_accents() for the current locale; a test that switches
		// locale must not read the previous test's folding.
		\BuddyNext\Core\AssetService::class                => array( 'slug_fold_map' => null ),
		\BuddyNext\SocialGraph\BlockService::class         => array( 'blocking_pair_cache' => array() ),
		\BuddyNext\SocialGraph\ConnectionService::class    => array(
			'degree_memo'      => array(),
			'hidden_hash_memo' => array(),
		),
		// The hard-ban memo, and its "forget on ban/unban" hooks: the suite resets hooks
		// between tests, so the flag must reset too or later tests read a stale ban.
		\BuddyNext\Core\PermissionService::class           => array(
			'role_map_cache'  => null,
			'hard_ban_memo'   => array(),
			'ban_memo_hooked' => false,
		),
		// Image addresses resolved from disk, remembered for one request.
		\BuddyNext\Media\ImageStorageService::class        => array( 'url_memo' => array() ),
		// Both report-reason memos: the slug list and its labels. Each applies a
		// filter once per request, so a test that adds a reason must not inherit
		// the previous test's answer.
		\BuddyNext\Moderation\ModerationService::class     => array(
			// is_suspended() per user: a suspension written then rolled back must not leak.
			'suspended_memo'      => array(),
			// hides_posts() per user, same lifetime as suspended_memo.
			'hides_memo'          => array(),
			'reasons_cache'       => null,
			'reason_labels_cache' => null,
			// open_for_review() per kind and moderator: a report filed then rolled back must not stay open.
			'for_review'          => array(),
		),
		\BuddyNext\Profile\MemberDirectoryService::class   => array( 'mirror_keys_memo' => null ),
		// Per-REQUEST "has this member bookmarked this post" answers. Must not
		// survive a test whose bn_bookmarks rows have been rolled back underneath
		// it, or one test's bookmark answers for the next test's fresh ids.
		\BuddyNext\Feed\BookmarkService::class             => array( 'memo' => array() ),
		\BuddyNext\Feed\ArticleImage::class                => array( 'generating' => false ),
		\BuddyNext\Core\Installer::class                   => array(
			'schema_check_result' => null,
			'last_schema_errors'  => array(),
		),
		\BuddyNext\Sidebar\Surface::class                  => array(
			'current' => '',
			'context' => array(),
		),
		\BuddyNext\Admin\AdminHub::class                   => array(
			'placement_cache'  => null,
			'sections_cache'   => null,
			'default_icon_map' => null,
		),
		// Per-REQUEST label cache: existence answers must not survive a test whose
		// rows have been rolled back underneath them, or one test's live post is
		// another's tombstone.
		\BuddyNext\Core\ObjectLabels::class                => array(
			'exists' => array(),
			'names'  => array(),
		),
		\BuddyNext\Core\HeadMeta::class                    => array(
			'emitted'     => false,
			'head_prints' => array(),
			'head_hooked' => false,
			'noindex'     => false,
			'canonical'   => '',
		),
		// The last email-send error, set per send(). A test that asserts on a
		// failed send must not read the previous test's error message.
		\BuddyNext\Notifications\EmailSender::class        => array( 'last_error' => null ),
		\BuddyNext\Core\PageRouter::class                  => array(
			'rendering'           => null,
			'search_note_printed' => false,
			// Space id => slug, remembered for a request. A space made in one test
			// must not lend its address to the same id in the next.
			'space_slugs'         => array(),
			// Login/signup/reset filter re-entrancy guard: a test that dies inside a
			// filter must not leave every later auth link on the plain address.
			'resolving_auth_url'  => array(),
		),
		// Re-entrancy flags. A test that dies mid-sync leaves these true and every
		// later test silently skips the work they guard.
		\BuddyNext\Bridges\JetonomyBridge::class           => array(
			'syncing'           => false,
			'copying_flag'      => false,
			'mirroring_report'  => false,
			'own_write'         => 0,
			'forum_space_memo'  => array(),
			'dropped_notice'    => array(),
			'answered_in_space' => array(),
		),
		// A classic-form submission flag and the has_card() memo are per request.
		\BuddyNext\Feed\BlogCommentSync::class             => array(
			'syncing'      => false,
			'classic_post' => 0,
			'card_memo'    => array(),
		),
		// Re-entrancy flags, plus the per-request documents config keyed by viewer.
		// One entry per class: a second key for the same class would silently replace this one.
		\BuddyNext\Bridges\WPMediaVerseBridge::class       => array(
			'suppress_upload_activity' => false,
			'mirroring_comment'        => false,
			'carrying_comments'        => false,
			'documents_config_memo'    => array(),
			'document_memo'            => array(),
			'moderation_answers'       => array(),
			'players'                  => array(),
		),
		// Per-request answers to the wp-admin moderation capability.
		\BuddyNext\Admin\ModerationQueue::class            => array( 'moderate_answers' => array() ),
		\BuddyNext\Feed\IntegrationActivity::class         => array(
			'system_publish' => false,
			'mirror_depth'   => 0,
			'search_only'    => false,
			'live'           => array(),
			'card_member'    => array(),
			'viewer_commented' => array(),
		),
		// The page's primed preview comments: one request's batch, never the next test's.
		\BuddyNext\Feed\FeedListener::class              => array( 'previews' => array() ),
		\BuddyNext\Outbound\WebhookLog::class              => array( 'in_request' => false ),
		// Per-REQUEST record of spaces unlocked by opening a valid invite link. Must
		// not survive a test whose invite/space rows rolled back underneath it, or
		// one test's unlock leaks into another.
		\BuddyNext\Spaces\SpaceVisibility::class           => array(
			'invite_unlocked' => array(),
			// Spaces an add-on hides from a viewer, remembered for one request.
			'hidden_memo'     => array(),
		),
		// Per-REQUEST memo of feed URLs already purged from the page cache. A leftover
		// entry mutes the next test's purge.
		\BuddyNext\Core\PageCachePurger::class             => array(
			'purged'         => array(),
			'purged_all'     => false,
			'purged_authors' => array(),
		),
		// Per-REQUEST guard: the space whose dead invite link was already reported.
		// A leftover value mutes the next test's card write.
		\BuddyNext\Spaces\SpaceInviteLinkService::class    => array( 'dead_link_space' => 0 ),
		// Search memos: a space ceiling memoised for an id a later test's new space
		// receives hid every public post from guest search (InSpaceSearchTest,
		// seed 1791094368).
		\BuddyNext\Search\SearchService::class             => array(
			'viewer_space_memo' => array(),
			'ceilings'          => array(),
			'ft_min_token'      => null,
			'has_fulltext'      => null,
		),
		\BuddyNext\Feed\ShareService::class                => array( 'shared_memo' => array() ),
		\BuddyNext\Feed\FeedService::class                 => array(
			'excluded_space_ids' => null,
			'scan_window'        => 2000,
			'single_query'       => false,
		),
		\BuddyNext\SocialGraph\PrivacyService::class       => array( 'blocks_table_exists' => false ),
		\BuddyNext\Profile\GamificationAchievements::class => array( 'rank_memo' => array() ),
		\BuddyNext\Bridges\GamificationBridge::class       => array(
			'points_label_memo' => null,
			'badge_defs_memo'   => array(),
		),
		\BuddyNext\Notifications\NotificationMessageService::class => array( 'type_meta' => null ),
		\BuddyNext\App\AppConfigController::class          => array( 'plugin_locales_memo' => null ),
	);

	/**
	 * Statics that are deliberately NOT reset, each with the reason.
	 *
	 * Read by the inventory test, so a decision to leave something alone is
	 * recorded rather than implied by absence.
	 *
	 * @var array<string, string>
	 */
	public const PERSISTENT = array(
		'BuddyNext\Blocks\BlockOutput::mark'               => 'A random marker name made once per request, not from the database; resetting it would leave the filters it guards without one.',
		'BuddyNext\Addons\AddonRegistry::instance'         => 'Registered from code at boot, not from the database. Tests that need a clean registry call AddonRegistry::reset().',
		'BuddyNext\Core\Plugin::booted'                    => 'Resetting this would re-run the whole boot on the next test, registering every hook a second time.',
		'BuddyNext\Core\Container::instance'               => 'The service container IS the application; rebuilding it per test would discard every binding the bootstrap made.',
		'BuddyNext\Core\IconService::icons_dir'            => 'A filesystem path resolved once. Not derived from the database.',
		'BuddyNext\Core\IconService::emoji_dir'            => 'As above.',
		'BuddyNext\Core\HubRegistry::instance'             => 'Populated at boot from code, not from the database. Tests that need a different registry build their own.',
		'BuddyNext\Nav\NavRegistry::instance'              => 'As above.',
		'BuddyNext\Integrations\IntegrationRegistry::instance' => 'As above.',
		'BuddyNext\Spaces\SpaceTypeRegistry::instance'     => 'As above.',
		'BuddyNext\Spaces\SpaceFieldRegistry::instance'    => 'As above.',
		'BuddyNext\Admin\AdminHub::instance'               => 'Registrar built from code at boot; its DERIVED caches are reset above instead.',
		'BuddyNext\Admin\AdminHub::tabs'                   => 'Registered from code at boot, not per test.',
		'BuddyNext\Admin\AdminHub::legacy_pages'           => 'As above.',
		'BuddyNext\Admin\Settings\SettingsRegistry::pages' => 'Registered from code at boot, not per test.',
		'BuddyNext\Admin\Settings\SettingsDriver::booted'  => 'A boot-once guard: resetting it would let boot() add_action() the Restore-defaults admin-post handler a second time, same reason as Plugin::booted.',
	);

	/**
	 * Clear the memos before a test runs.
	 *
	 * @param string $test Fully-qualified test name (unused).
	 * @return void
	 */
	public function executeBeforeTest( string $test ): void {
		// WordPress builds the route table once per server, so under random order the first
		// test to make a REST request decided which feature-gated routes every later test
		// saw. Each test gets a server built from the switches its own set_up() sets.
		$GLOBALS['wp_rest_server'] = null;

		// The nav registry is filled from the buddynext_register_nav action the first time it is resolved. A test that
		// resets it, or removes that action, would otherwise leave every later test with a stripped registry: start
		// each test with a fresh resolve, so the providers fire again from the hooks the test sees.
		if ( class_exists( '\BuddyNext\Nav\NavRegistry' ) ) {
			\BuddyNext\Nav\NavRegistry::instance()->reset();
		}

		foreach ( self::MEMOS as $class => $properties ) {
			if ( ! class_exists( $class ) ) {
				continue;
			}

			foreach ( $properties as $property => $value ) {
				self::reset_property( $class, $property, $value );
			}
		}
	}

	/**
	 * Restore one static property to a declared value.
	 *
	 * @param class-string $class    Class holding the property.
	 * @param string       $property Property name.
	 * @param mixed        $value    Value to restore.
	 * @return void
	 */
	private static function reset_property( string $class, string $property, $value ): void {
		try {
			$reflected = new \ReflectionProperty( $class, $property );
		} catch ( \ReflectionException $e ) {
			// The property was renamed or removed. The inventory test reports that
			// properly; failing every test in the suite over it would not.
			return;
		}

		// No setAccessible() call: it has been a no-op since PHP 8.1 and is
		// deprecated in 8.5, where it would print a notice per property per test -
		// roughly 40,000 lines across this suite.
		$reflected->setValue( null, $value );
	}
}
