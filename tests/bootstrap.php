<?php
/**
 * PHPUnit bootstrap for BuddyNext tests.
 *
 * Loads the WordPress test suite, initialises Composer autoloading,
 * and then loads the plugin under test so every class is available.
 *
 * Usage (from plugin root):
 *   vendor/bin/phpunit
 *
 * @package BuddyNext\Tests
 */

declare( strict_types=1 );

// A Local or MAMP shell exports PHPRC, a php.ini that loads extensions built for another
// PHP. The separate-process tests start a fresh PHP from this environment, and its startup
// warnings ("Failed loading opcache.so") arrive as output the child test fails on. Children
// inherit this process's environment, so the suite drops PHPRC here and runs the same from
// any shell, not only under `env -u PHPRC`.
putenv( 'PHPRC' );

// Point to Composer autoloader so BuddyNext\* classes resolve.
$autoloader = dirname( __DIR__ ) . '/vendor/autoload.php';

if ( ! file_exists( $autoloader ) ) {
	echo 'Run `composer install` before running tests.' . PHP_EOL;
	exit( 1 );
}

require_once $autoloader;

// Locate the WordPress test suite — installed by bin/install-wp-tests.sh.
$wp_tests_dir = getenv( 'WP_TESTS_DIR' );

if ( ! $wp_tests_dir ) {
	$wp_tests_dir = rtrim( sys_get_temp_dir(), '/\\' ) . '/wordpress-tests-lib';
}

if ( ! is_dir( $wp_tests_dir ) ) {
	printf(
		'WordPress test suite not found at %s. Run bin/install-wp-tests.sh first.' . PHP_EOL,
		$wp_tests_dir
	);
	exit( 1 );
}

/*
 * The directory existing is NOT proof the suite is usable.
 *
 * $wp_tests_dir defaults into the system temp directory, which macOS prunes on
 * its own schedule — and it prunes by FILE, not by tree. A partially-cleaned
 * library leaves the directory and some subfolders in place while the files the
 * bootstrap needs are gone, so the is_dir() check above passes and the require
 * below dies with a bare "Failed to open stream" and a PHP stack trace.
 *
 * That happened mid-session: the suite had run minutes earlier, then stopped,
 * and the trace pointed at this file rather than at the missing library. A
 * commit went in on lint and browser verification alone before the cause was
 * understood. Name the actual problem and the one command that fixes it.
 */
$bn_required_files = array(
	'/includes/functions.php',
	'/includes/bootstrap.php',
	'/wp-tests-config.php',
);

$bn_missing = array();
foreach ( $bn_required_files as $bn_required ) {
	if ( ! file_exists( $wp_tests_dir . $bn_required ) ) {
		$bn_missing[] = $bn_required;
	}
}

if ( ! empty( $bn_missing ) ) {
	printf(
		'WordPress test suite at %1$s is INCOMPLETE — missing %2$s.' . PHP_EOL
			. 'The system temp directory is pruned periodically, which removes files without removing the folder.' . PHP_EOL
			. 'Reinstall it:  bin/install-wp-tests.sh' . PHP_EOL,
		$wp_tests_dir,
		implode( ', ', $bn_missing )
	);
	exit( 1 );
}

// WordPress test config (DB credentials etc.) is written by the install script.
require_once $wp_tests_dir . '/includes/functions.php';

// BUDDYNEXT_TEST_PARTNERS=wpmediaverse,jetonomy loads those sibling plugins for real, so the
// bridges are tested against them instead of the stand-ins below. Unset, the suite runs alone.
// Give it its own table prefix: the partner tables it installs stay, and a later stand-in run would read them.
$bn_test_partners = array_values( array_intersect( array( 'wpmediaverse', 'jetonomy' ), array_map( 'trim', explode( ',', (string) getenv( 'BUDDYNEXT_TEST_PARTNERS' ) ) ) ) );

// ── Global stubs for optional addon plugins ──────────────────────────────────
// These allow bridge tests to exercise hook registration without the real
// external plugins being installed. Each stub is guarded so real plugin
// functions/classes take precedence when the actual plugin is active.
//
// Note: class_alias() requires a user-defined source class, so we declare
// a single base stub and alias it to every needed namespaced class.

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedClassFound
/**
 * Base stub used as source for class_alias() calls below. It doubles as a no-op
 * service container: bridges that probe an aliased partner Plugin (e.g.
 * WPMediaVerse\Core\Plugin::container()->has('follows')) get a container that
 * reports nothing registered, so the bridge cleanly defers to BuddyNext's own
 * service instead of fataling on a missing method.
 */
class BuddyNext_Test_Addon_Stub {
	/** Stand in for a partner plugin's static container() accessor. */
	public static function container(): self {
		return new self();
	}
	/** No service is registered in the stub container. */
	public function has( string $id ): bool {
		return false;
	}
	/** Nothing to resolve from the stub container. */
	public function get( string $id ) {
		return null;
	}
}
// phpcs:enable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedClassFound

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound
if ( ! function_exists( 'wb_gamification_badge_awarded' ) ) {
	/** Stub: WBGamification badge_awarded function. */
	function wb_gamification_badge_awarded(): void {}
}

// WB Gamification read/submit API stubs. The GamificationBridge + Achievements
// tab guard on these; tests drive data through the $GLOBALS['wb_gam_test'] store.
// Each is guarded so the real plugin's functions win when it is active.
$GLOBALS['wb_gam_test'] = array(
	'actions' => array(),
	'points'  => array(),
	'level'   => array(),
	'badges'  => array(),
	'streak'  => array(),
);
if ( ! function_exists( 'wb_gam_submit_event' ) ) {
	/**
	 * Stub: mirrors the real submit by firing wb_gamification_event with the slug.
	 *
	 * @param int    $user_id   User.
	 * @param string $action_id Action slug.
	 * @param array  $context   Context.
	 * @return bool
	 */
	function wb_gam_submit_event( $user_id, $action_id, $context = array() ) {
		do_action( 'wb_gamification_event', $action_id, (int) $user_id, (array) $context );
		return true;
	}
}
if ( ! function_exists( 'wb_gam_register_action' ) ) {
	/**
	 * Stub: record a registered action.
	 *
	 * @param array $args Action definition (needs 'id').
	 * @return void
	 */
	function wb_gam_register_action( array $args ) {
		if ( isset( $args['id'] ) ) {
			$GLOBALS['wb_gam_test']['actions'][ $args['id'] ] = $args;
		}
	}
}
if ( ! function_exists( 'wb_gam_get_actions' ) ) {
	/**
	 * Stub: registered actions.
	 *
	 * @return array
	 */
	function wb_gam_get_actions() {
		return $GLOBALS['wb_gam_test']['actions'];
	}
}
if ( ! function_exists( 'wb_gam_get_user_points' ) ) {
	/**
	 * Stub: user points.
	 *
	 * @param int $user_id User.
	 * @return int
	 */
	function wb_gam_get_user_points( $user_id ) {
		return (int) ( $GLOBALS['wb_gam_test']['points'][ $user_id ] ?? 0 );
	}
}
if ( ! function_exists( 'wb_gam_get_user_level' ) ) {
	/**
	 * Stub: user level row or null.
	 *
	 * @param int $user_id User.
	 * @return array|null
	 */
	function wb_gam_get_user_level( $user_id ) {
		return $GLOBALS['wb_gam_test']['level'][ $user_id ] ?? null;
	}
}
if ( ! function_exists( 'wb_gam_get_user_badges' ) ) {
	/**
	 * Stub: earned badges list.
	 *
	 * @param int $user_id User.
	 * @return array
	 */
	function wb_gam_get_user_badges( $user_id ) {
		return (array) ( $GLOBALS['wb_gam_test']['badges'][ $user_id ] ?? array() );
	}
}
if ( ! function_exists( 'wb_gam_get_user_streak' ) ) {
	/**
	 * Stub: streak data.
	 *
	 * @param int $user_id User.
	 * @return array
	 */
	function wb_gam_get_user_streak( $user_id ) {
		return $GLOBALS['wb_gam_test']['streak'][ $user_id ] ?? array(
			'current_streak' => 0,
			'longest_streak' => 0,
			'last_active'    => '',
		);
	}
}
if ( ! function_exists( 'wb_gam_is_level_climb' ) ) {
	/**
	 * Stub: a climb is a move to a higher threshold.
	 *
	 * @param array|null $new_level New level.
	 * @param array|null $old_level Old level.
	 * @return bool
	 */
	function wb_gam_is_level_climb( ?array $new_level, ?array $old_level ): bool {
		return null === $old_level || (int) ( $new_level['min_points'] ?? 0 ) > (int) ( $old_level['min_points'] ?? 0 );
	}
}
if ( ! function_exists( 'wb_gam_get_user_rank' ) ) {
	/**
	 * Stub: a member's rank, from the $GLOBALS['wb_gam_test'] store.
	 *
	 * @param int    $user_id    User.
	 * @param string $period     Period.
	 * @param string $point_type Point type.
	 * @return array
	 */
	function wb_gam_get_user_rank( int $user_id, string $period = 'all', string $point_type = '' ): array {
		return array(
			'rank'           => (int) ( $GLOBALS['wb_gam_test']['rank'][ $user_id ] ?? 0 ),
			'points'         => 0,
			'points_to_next' => null,
		);
	}
}
// phpcs:enable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound

// Career Board stubs removed — CareerBoardBridge moved to BuddyNext Pro.
if ( ! in_array( 'jetonomy', $bn_test_partners, true ) && ! class_exists( 'Jetonomy\Core\Plugin' ) ) {
	class_alias( BuddyNext_Test_Addon_Stub::class, 'Jetonomy\Core\Plugin' );
}
if ( ! in_array( 'jetonomy', $bn_test_partners, true ) && ! class_exists( 'Jetonomy\Jetonomy' ) ) {
	// JetonomyBridge::init() guards on the unprefixed class name.
	class_alias( BuddyNext_Test_Addon_Stub::class, 'Jetonomy\Jetonomy' );
}
if ( ! class_exists( 'WBGamification\Plugin' ) ) {
	class_alias( BuddyNext_Test_Addon_Stub::class, 'WBGamification\Plugin' );
}
if ( ! in_array( 'wpmediaverse', $bn_test_partners, true ) && ! class_exists( 'WPMediaVerse\Core\Plugin' ) ) {
	class_alias( BuddyNext_Test_Addon_Stub::class, 'WPMediaVerse\Core\Plugin' );
}

// Tests never reach the live store. Refuse both licence hosts so no test (or admin_init preset activation) can
// send an activation as http://example.org. Tests that need a store reply add their own pre_http_request
// filter at a later priority, which overrides this one.
tests_add_filter(
	'pre_http_request',
	static function ( $pre, $args, $url ) {
		$host = (string) wp_parse_url( $url, PHP_URL_HOST );
		return in_array( $host, array( 'wbcomdesigns.com', 'updates.wbcomdesigns.com' ), true )
			? new WP_Error( 'buddynext_tests_no_store', 'Tests do not call the live store.' )
			: $pre;
	},
	1,
	3
);

/**
 * Manually load the plugin before the test suite boots.
 */
tests_add_filter(
	'muplugins_loaded',
	function () use ( $bn_test_partners ): void {
		foreach ( $bn_test_partners as $bn_partner ) {
			require_once dirname( __DIR__, 2 ) . '/' . $bn_partner . '/' . $bn_partner . '.php';
		}
		require_once dirname( __DIR__ ) . '/buddynext.php';

		// Create the bn_* custom tables in the test DB. The WP test bootstrap does not
		// run plugin activation, so without this every test that touches a custom table
		// (member types, moderation, onboarding, social graph, spaces, ...) errors on a
		// missing table. Schema only - no seeds - so per-test fixtures start clean.
		// Here, not after the WP bootstrap: that bootstrap deletes every post on a
		// fresh database, and the plugin's before_delete_post listener queries
		// bn_posts, which did not exist yet.
		// Forced: this is the one call that must actually build/converge the schema. It
		// runs before any test transaction, so its DDL is safe here - and doing it here is
		// what lets install_schema() no-op inside tests, where CREATE TABLE would be
		// rewritten to CREATE TEMPORARY TABLE and shadow the real tables mid-transaction.
		\BuddyNext\Core\Installer::install_schema( true );

		// Partner schema only, the same as BuddyNext's: no pages, options or caps from their activators.
		if ( in_array( 'wpmediaverse', $bn_test_partners, true ) ) {
			( new \WPMediaVerse\Core\Migrator() )->run();
		}
		if ( in_array( 'jetonomy', $bn_test_partners, true ) ) {
			require_once JETONOMY_DIR . 'includes/db/class-schema.php';
			\Jetonomy\DB\Schema::create_tables();
		}
	}
);

require_once $wp_tests_dir . '/includes/bootstrap.php';

