<?php
/**
 * qa-catalog-check.php - the QA screen catalog stays true to the code, on every update.
 *
 * Each plugin keeps audit/qa/screens.json: one entry per screen (admin page or tab, member
 * screen, public page), naming the REST routes and admin pages behind it, the files it is
 * built from, and the commit at which QA last checked it. This guard fails when the catalog
 * and the code drift apart, so a new screen cannot ship without a QA entry and an old entry
 * cannot keep describing code that is gone.
 *
 * Run inside WordPress, so routes and menus are read as registered, not guessed by grep:
 *   wp --require=bin/qa-catalog-admin.php eval-file bin/qa-catalog-check.php <plugin-dir> [strict] [catalog=<file>]
 * since=<ref> (the last release tag, in build-release): a screen QA has never verified fails
 * strict only when its own files changed since <ref>; untouched never-verified screens stay a
 * WARN, so a first adoption walks what the release changed and stamps the rest over time.
 * "route_owner": "callback" in screens.json: count a route only when one of its handlers is
 * defined under <plugin-dir> (a Free/Pro pair sharing one REST namespace). The namespace index
 * route counts for whichever catalog lists it. Default: every route in the namespaces counts.
 * catalog= points at a screens.json kept outside the plugin (a public plugin whose QA material
 * lives in a private repo; FLOWS.md is read from beside it). Files, symbols and git history are
 * still read from <plugin-dir>.
 * where bin/qa-catalog-admin.php is the one line `<?php define( 'WP_ADMIN', true );`. Plugins
 * that load their admin classes only under is_admin() register no admin pages otherwise, and
 * the guard refuses to pass when it finds none (C2).
 *
 * A screen that exists only when a module or setting is on declares it:
 *   "requires": "vendor_subscriptions module"
 * Its routes and pages that are not registered are then a WARN, not a C3 FAIL. With strict
 * they FAIL, so the release build must run with every module on.
 * A screen that is absent in a normal full configuration (an upsell page hidden while Pro is
 * active, a page owned by an optional companion plugin) sets "optional": true instead: its
 * absence is never reported. Use it sparingly; "requires" is the default.
 * "ignore_admin_pages": [ { "slug", "reason" } ] excuses pages a sibling plugin owns but that
 * render through this plugin's shell (they match the prefix here, and are catalogued there).
 * Routes listed on a screen need only be registered by someone (C3); "route_owner" narrows
 * only which routes this catalog must cover (C1).
 * "shared_files": { "<family>": [files] } plus a screen's "shared": ["<family>"] adds a family's
 * shell files (one settings CSS, one nav script) to every screen in it, for C5: a shell change
 * then asks for each screen in the family to be re-walked.
 * "admin_slugs": [...] guards exact slugs that a prefix cannot single out (a top-level page
 * whose slug is the bare plugin name, shared as a prefix with a sibling plugin).
 *
 *   C1 FAIL  a REST route in the plugin's namespaces that no screen lists and ignore_routes
 *            does not excuse (with a reason).
 *   C2 FAIL  an admin page whose slug starts with one of admin_slug_prefixes that no screen lists.
 *   C3 FAIL  a screen lists a route or admin page that is not registered (dead entry).
 *   C4 FAIL  a screen lists a file that does not exist, or a symbol (Class, Class::method,
 *            function) that does not exist.
 *   C5 WARN  a screen's files changed since its verified commit: QA must re-check it.
 *            FAIL with strict (pass the bare word strict in the release build; WP-CLI rejects --strict).
 *
 *   C6 FAIL  a screen names a flow id that audit/qa/FLOWS.md does not define.
 *
 *   C7 WARN  a screen has no "expects": what an owner or member must see and be able to do
 *            there, in their words. FAIL with strict when the screen's own files changed since
 *            since=<tag>: every fix and every bounce adds the expectation it broke.
 *   C8 FAIL  "agrees_with": [ { "screen": "<id>", "about": "<fact>" } ] names a screen that does
 *            not exist, or gives no "about". Use it for facts two screens must show the same
 *            (a booking's amount in the list, the report and the invoice), and walk them together.
 *
 * Not checkable here, so record them in the screen's "checks" and walk them by hand: settings
 * tabs routed by #hash, and pages registered then hidden with remove_submenu_page() (list
 * those with "optional": true so C3 does not demand them in the menu).
 *
 * screens.json shape:
 * {
 *   "plugin": "buddynext",
 *   "rest_namespaces": ["buddynext/v1"],
 *   "admin_slug_prefixes": ["buddynext"],
 *   "ignore_routes": [ { "route": "/buddynext/v1/internal/ping", "reason": "health check, no screen" } ],
 *   "screens": [ {
 *     "id": "admin.members.directory", "area": "admin", "title": "People > Directory",
 *     "path": "admin.php?page=buddynext-members&tab=directory", "roles": ["administrator"],
 *     "routes": ["/buddynext/v1/members"], "admin_pages": ["buddynext-members"],
 *     "files": ["includes/Admin/Members.php"], "symbols": ["BuddyNext\\Admin\\Members"],
 *     "flows": ["F03"], "checks": ["empty", "2000-rows", "390", "rtl", "dark", "a11y"],
 *     "verified": { "commit": "255345fb9", "date": "2026-12-18" }
 *   } ]
 * }
 * Routes are matched as registered (the regex form, e.g. /ns/v1/items/(?P<id>\d+)).
 *
 * Exit: 0 clean, 1 findings, 2 usage error.
 *
 * Master copy: ~/.claude/skills/wp-plugin-development/scripts/qa-catalog-check.php.
 * Each plugin vendors it as bin/qa-catalog-check.php, so the check travels with the repo.
 */

// phpcs:ignoreFile -- CLI gate, not shipped plugin code.

$qa_args   = isset( $args ) && is_array( $args ) ? $args : array_slice( $argv ?? array(), 1 );
// A shell can hand "strict since=v1.2.3" over as one word; split it so strict is never silently lost.
$qa_split  = array();
foreach ( $qa_args as $qa_a ) {
	// Only option words are split: the plugin dir may itself contain spaces ("Local Sites").
	$qa_split = array_merge( $qa_split, preg_match( '/^(strict|since=|catalog=)/', (string) $qa_a ) ? preg_split( '/\s+(?=strict\b|since=|catalog=)/', trim( (string) $qa_a ) ) : array( (string) $qa_a ) );
}
$qa_args = $qa_split;
$qa_dir    = rtrim( (string) ( $qa_args[0] ?? '' ), '/' );
$qa_strict = in_array( 'strict', $qa_args, true ) || in_array( '--strict', $qa_args, true ); // WP-CLI eats --flags, so pass the bare word: strict.

$qa_file = "$qa_dir/audit/qa/screens.json";
foreach ( $qa_args as $qa_arg ) {
	if ( 0 === strpos( (string) $qa_arg, 'catalog=' ) ) {
		$qa_file = substr( (string) $qa_arg, 8 );
	}
}
$qa_flows_file = dirname( $qa_file ) . '/FLOWS.md';
$qa_since      = '';
foreach ( $qa_args as $qa_arg ) {
	if ( 0 === strpos( (string) $qa_arg, 'since=' ) ) {
		$qa_since = substr( (string) $qa_arg, 6 );
	}
}
$qa_soft = array(); // Never-verified screens untouched since $qa_since: never escalated by strict.

if ( '' === $qa_dir || ! is_dir( $qa_dir ) || ! is_file( $qa_file ) ) {
	fwrite( STDERR, "qa-catalog-check: no catalog at '$qa_file' (plugin dir '$qa_dir')\n" );
	exit( 2 );
}
if ( ! function_exists( 'rest_get_server' ) ) {
	fwrite( STDERR, "qa-catalog-check: run it with wp eval-file, so WordPress is loaded\n" );
	exit( 2 );
}

$qa_cat = json_decode( (string) file_get_contents( $qa_file ), true );
if ( ! is_array( $qa_cat ) || ! isset( $qa_cat['screens'] ) || ! is_array( $qa_cat['screens'] ) ) {
	fwrite( STDERR, "qa-catalog-check: screens.json does not parse or has no screens[]\n" );
	exit( 2 );
}

$qa_fail = array();
$qa_warn = array();

// Registered REST routes in this plugin's namespaces. With "route_owner": "callback", a route
// counts only when one of its handlers is defined in a file under <plugin-dir>, so a Free/Pro
// pair sharing one namespace each guards its own routes.
$qa_by_callback = 'callback' === ( $qa_cat['route_owner'] ?? '' );
$qa_real_dir    = (string) realpath( $qa_dir );
$qa_routes      = array();
$qa_all_routes  = array(); // Every registered route: C3 only asks that a listed route exists, whoever owns it.
foreach ( rest_get_server()->get_routes() as $qa_route => $qa_handlers ) {
	$qa_all_routes[ $qa_route ] = true;
	$qa_in_ns = false;
	foreach ( (array) ( $qa_cat['rest_namespaces'] ?? array() ) as $qa_ns ) {
		if ( 0 === strpos( $qa_route, '/' . trim( $qa_ns, '/' ) . '/' ) || $qa_route === '/' . trim( $qa_ns, '/' ) ) {
			$qa_in_ns = true;
		}
	}
	if ( ! $qa_in_ns ) {
		continue;
	}
	if ( $qa_by_callback && $qa_route !== '/' . trim( (string) ( $qa_cat['rest_namespaces'][0] ?? '' ), '/' ) ) {
		$qa_owned = false;
		foreach ( (array) $qa_handlers as $qa_h ) {
			$qa_cb = $qa_h['callback'] ?? null;
			try {
				if ( is_array( $qa_cb ) && 2 === count( $qa_cb ) ) {
					$qa_ref = new ReflectionMethod( $qa_cb[0], $qa_cb[1] );
				} elseif ( is_string( $qa_cb ) && false !== strpos( $qa_cb, '::' ) ) {
					$qa_ref = new ReflectionMethod( $qa_cb );
				} elseif ( $qa_cb instanceof Closure || ( is_string( $qa_cb ) && function_exists( $qa_cb ) ) ) {
					$qa_ref = new ReflectionFunction( $qa_cb );
				} elseif ( is_object( $qa_cb ) && method_exists( $qa_cb, '__invoke' ) ) {
					$qa_ref = new ReflectionMethod( $qa_cb, '__invoke' );
				} else {
					continue;
				}
			} catch ( ReflectionException $qa_e ) {
				continue;
			}
			$qa_cb_file = (string) $qa_ref->getFileName();
			if ( '' !== $qa_real_dir && 0 === strpos( (string) realpath( $qa_cb_file ), $qa_real_dir . '/' ) ) {
				$qa_owned = true;
				break;
			}
		}
		if ( ! $qa_owned ) {
			continue;
		}
	}
	$qa_routes[ $qa_route ] = true;
}

// Registered admin pages: build the menu as an administrator would see it.
$qa_pages = array();
if ( ! empty( $qa_cat['admin_slug_prefixes'] ) ) {
	require_once ABSPATH . 'wp-admin/includes/admin.php';
	$qa_admins = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) );
	if ( $qa_admins ) {
		wp_set_current_user( (int) $qa_admins[0] );
	}
	global $menu, $submenu;
	$menu    = is_array( $menu ) ? $menu : array();
	$submenu = is_array( $submenu ) ? $submenu : array();
	do_action( 'admin_menu', '' );
	$qa_slugs = array();
	foreach ( $menu as $qa_item ) {
		$qa_slugs[] = (string) ( $qa_item[2] ?? '' );
	}
	foreach ( $submenu as $qa_items ) {
		foreach ( (array) $qa_items as $qa_item ) {
			$qa_slugs[] = (string) ( $qa_item[2] ?? '' );
		}
	}
	foreach ( $qa_slugs as $qa_slug ) {
		foreach ( (array) $qa_cat['admin_slug_prefixes'] as $qa_prefix ) {
			if ( '' !== $qa_slug && 0 === strpos( $qa_slug, $qa_prefix ) ) {
				$qa_pages[ $qa_slug ] = true;
			}
		}
		if ( in_array( $qa_slug, (array) ( $qa_cat['admin_slugs'] ?? array() ), true ) ) {
			$qa_pages[ $qa_slug ] = true;
		}
	}
}

$qa_listed_routes = array();
$qa_listed_pages  = array();
foreach ( (array) ( $qa_cat['ignore_routes'] ?? array() ) as $qa_ign ) {
	if ( '' === trim( (string) ( $qa_ign['reason'] ?? '' ) ) ) {
		$qa_fail[] = 'C1 ignore_routes entry ' . ( $qa_ign['route'] ?? '?' ) . ' has no reason';
	}
	$qa_listed_routes[ (string) ( $qa_ign['route'] ?? '' ) ] = 'ignore';
}

$qa_has_git    = '' !== trim( (string) shell_exec( 'command -v git 2>/dev/null' ) );
if ( ! $qa_has_git ) {
	$qa_warn[] = 'C5 skipped: git is not available here (run the guard where the repository is, e.g. the plugin CI)';
}
// A repository is identified by its real .git directory, not its work-tree path, so a plugin
// folder reached through a symlink still counts as the same repository as its files.
$qa_repo_of = static function ( string $qa_path ): array {
	$qa_d   = is_dir( $qa_path ) ? $qa_path : dirname( $qa_path );
	$qa_top = trim( (string) shell_exec( 'git -C ' . escapeshellarg( $qa_d ) . ' rev-parse --show-toplevel 2>/dev/null' ) );
	$qa_gd  = trim( (string) shell_exec( 'git -C ' . escapeshellarg( $qa_d ) . ' rev-parse --absolute-git-dir 2>/dev/null' ) );
	return array( '' === $qa_gd ? '' : (string) realpath( $qa_gd ), $qa_top );
};
foreach ( (array) ( $qa_cat['shared_files'] ?? array() ) as $qa_fam => $qa_fam_files ) {
	foreach ( (array) $qa_fam_files as $qa_f ) {
		if ( ! file_exists( "$qa_dir/$qa_f" ) ) {
			$qa_fail[] = "C4 shared family $qa_fam lists file $qa_f, which does not exist";
		}
	}
}
$qa_ids        = array();
$qa_flows_text = null;
$qa_agree_refs = array();
foreach ( $qa_cat['screens'] as $qa_i => $qa_s ) {
	$qa_id = (string) ( $qa_s['id'] ?? "#$qa_i" );
	if ( isset( $qa_ids[ $qa_id ] ) ) {
		$qa_fail[] = "C3 duplicate screen id $qa_id";
	}
	$qa_ids[ $qa_id ] = true;

	$qa_requires = trim( (string) ( $qa_s['requires'] ?? '' ) );
	$qa_optional = ! empty( $qa_s['optional'] ); // Legitimately absent in some configurations (e.g. an upsell page hidden when Pro is on).
	foreach ( (array) ( $qa_s['routes'] ?? array() ) as $qa_r ) {
		$qa_listed_routes[ $qa_r ] = $qa_id;
		if ( ! isset( $qa_all_routes[ $qa_r ] ) ) {
			if ( $qa_optional ) {
				continue;
			}
			if ( '' !== $qa_requires ) {
				$qa_warn[] = "C3 $qa_id lists route $qa_r, not registered here (requires: $qa_requires)";
			} else {
				$qa_fail[] = "C3 $qa_id lists route $qa_r, which is not registered";
			}
		}
	}
	foreach ( (array) ( $qa_s['admin_pages'] ?? array() ) as $qa_p ) {
		$qa_listed_pages[ $qa_p ] = $qa_id;
		if ( ! empty( $qa_cat['admin_slug_prefixes'] ) && ! isset( $qa_pages[ $qa_p ] ) ) {
			if ( $qa_optional ) {
				continue;
			}
			if ( '' !== $qa_requires ) {
				$qa_warn[] = "C3 $qa_id lists admin page $qa_p, not registered here (requires: $qa_requires)";
			} else {
				$qa_fail[] = "C3 $qa_id lists admin page $qa_p, which is not registered";
			}
		}
	}
	foreach ( (array) ( $qa_s['files'] ?? array() ) as $qa_f ) {
		if ( ! file_exists( "$qa_dir/$qa_f" ) ) {
			$qa_fail[] = "C4 $qa_id lists file $qa_f, which does not exist";
		}
	}
	foreach ( (array) ( $qa_s['symbols'] ?? array() ) as $qa_sym ) {
		$qa_ok = false;
		if ( false !== strpos( $qa_sym, '::' ) ) {
			list( $qa_c, $qa_m ) = explode( '::', $qa_sym, 2 );
			$qa_ok = class_exists( $qa_c ) && method_exists( $qa_c, $qa_m );
		} else {
			$qa_ok = class_exists( $qa_sym ) || interface_exists( $qa_sym ) || trait_exists( $qa_sym ) || function_exists( $qa_sym );
		}
		if ( ! $qa_ok ) {
			$qa_fail[] = "C4 $qa_id lists symbol $qa_sym, which does not exist";
		}
	}

	// C5: files changed after QA last checked this screen. Each file is checked in its own git
	// repository, so a Free screen that names a Pro file (../plugin-pro/...) is not misread.
	// In the plugin's own repo the bound is verified.commit; in any other repo it is
	// verified.date (a commit id from one repo means nothing in another).
	$qa_commit = (string) ( $qa_s['verified']['commit'] ?? '' );
	$qa_date   = (string) ( $qa_s['verified']['date'] ?? '' );
	// A screen in a family (all settings tabs, all report tabs) also depends on the family's
	// shared shell files, so a change to the shell asks for every screen in it to be re-walked.
	$qa_own_files = (array) ( $qa_s['files'] ?? array() );
	foreach ( (array) ( $qa_s['shared'] ?? array() ) as $qa_fam ) {
		if ( ! isset( $qa_cat['shared_files'][ $qa_fam ] ) ) {
			$qa_fail[] = "C4 $qa_id names shared family $qa_fam, which shared_files does not define";
			continue;
		}
		$qa_own_files = array_merge( $qa_own_files, (array) $qa_cat['shared_files'][ $qa_fam ] );
	}
	$qa_files  = array_values( array_unique( array_filter( $qa_own_files, static fn( $f ) => file_exists( "$qa_dir/$f" ) ) ) );
	if ( ! $qa_has_git ) {
		$qa_files = array(); // C5 needs git; reported once above.
	}
	if ( ! $qa_has_git ) {
		// Nothing to compare against without git.
	} elseif ( '' === $qa_commit && '' === $qa_date ) {
		$qa_line = "C5 $qa_id has never been verified (no verified.commit)";
		if ( '' !== $qa_since && ! $qa_files ) {
			// Nothing in this repository builds the screen (a page owned by a companion plugin), so
			// no change here can make it stale: it is walked when its owner's release is.
			$qa_soft[] = $qa_line . ' (no files in this repository)';
			$qa_line   = '';
		} elseif ( '' !== $qa_since && $qa_files ) {
			// since= is a tag of THIS repository: test only the screen's files that live here.
			// Files in a sibling repository follow that plugin's own release.
			list( $qa_here_id ) = $qa_repo_of( $qa_dir );
			$qa_here            = array();
			$qa_here_top        = '';
			foreach ( $qa_files as $qa_f ) {
				$qa_abs                  = (string) realpath( "$qa_dir/$qa_f" );
				list( $qa_id_f, $qa_top ) = $qa_repo_of( $qa_abs );
				if ( '' !== $qa_id_f && $qa_id_f === $qa_here_id ) {
					$qa_here[]   = $qa_abs;
					$qa_here_top = $qa_top;
				}
			}
			$qa_touched = $qa_here ? trim( (string) shell_exec( 'git -C ' . escapeshellarg( $qa_here_top ) . ' log --oneline ' . escapeshellarg( $qa_since . '..HEAD' ) . ' -- ' . implode( ' ', array_map( 'escapeshellarg', $qa_here ) ) . ' 2>&1' ) ) : '';
			if ( 0 === strpos( $qa_touched, 'fatal:' ) ) {
				$qa_fail[] = "C5 since=$qa_since is not a valid ref here";
			} elseif ( '' === $qa_touched ) {
				$qa_soft[] = $qa_line . " (unchanged since $qa_since)";
				$qa_line   = '';
			} else {
				$qa_line .= " and its files changed since $qa_since";
			}
		}
		if ( '' !== $qa_line ) {
			$qa_warn[] = $qa_line;
		}
	} elseif ( $qa_files ) {
		list( $qa_own_id ) = $qa_repo_of( $qa_dir );
		$qa_by_root        = array();
		$qa_top_of         = array();
		foreach ( $qa_files as $qa_f ) {
			$qa_abs                    = (string) realpath( "$qa_dir/$qa_f" );
			list( $qa_id_f, $qa_top )  = $qa_repo_of( $qa_abs );
			if ( '' === $qa_id_f ) {
				$qa_fail[] = "C5 $qa_id file $qa_f is in no git repository";
				continue;
			}
			$qa_by_root[ $qa_id_f ][] = $qa_abs;
			$qa_top_of[ $qa_id_f ]    = $qa_top;
		}
		$qa_changed = 0;
		foreach ( $qa_by_root as $qa_root => $qa_abs_files ) {
			if ( $qa_root === $qa_own_id && '' !== $qa_commit ) {
				$qa_range = escapeshellarg( $qa_commit . '..HEAD' );
			} elseif ( '' !== $qa_date ) {
				$qa_range = escapeshellarg( '--since=' . $qa_date );
			} else {
				$qa_fail[] = "C5 $qa_id names files in " . basename( $qa_top_of[ $qa_root ] ) . ' but has no verified.date to bound them';
				continue;
			}
			$qa_out = trim( (string) shell_exec( 'git -C ' . escapeshellarg( $qa_top_of[ $qa_root ] ) . " log --oneline $qa_range -- " . implode( ' ', array_map( 'escapeshellarg', $qa_abs_files ) ) . ' 2>&1' ) );
			if ( 0 === strpos( $qa_out, 'fatal:' ) || false !== stripos( $qa_out, 'unknown revision' ) || false !== stripos( $qa_out, 'bad revision' ) ) {
				$qa_fail[] = "C5 $qa_id git log failed in " . basename( $qa_top_of[ $qa_root ] ) . ': ' . strtok( $qa_out, "\n" );
				continue;
			}
			$qa_changed += '' === $qa_out ? 0 : count( explode( "\n", $qa_out ) );
		}
		if ( $qa_changed ) {
			$qa_warn[] = "C5 $qa_id changed in $qa_changed commit(s) since QA verified it (" . ( $qa_commit ? $qa_commit : $qa_date ) . ')';
		}
	}

	// C7: a screen says, in owner or member words, what it must show and do ("expects"). A screen
	// whose own files changed since the last release must carry at least one; the rest are
	// reminded. Every fix and every bounce adds the expectation it broke, so the list grows.
	$qa_expects = array_filter( array_map( 'trim', (array) ( $qa_s['expects'] ?? array() ) ) );
	if ( ! $qa_expects ) {
		$qa_e_line = "C7 $qa_id has no expects (what an owner or member must see here)";
		$qa_e_hard = false;
		if ( '' !== $qa_since && $qa_has_git && $qa_files ) {
			list( $qa_e_id ) = $qa_repo_of( $qa_dir );
			$qa_e_here = array();
			$qa_e_top  = '';
			foreach ( $qa_files as $qa_f ) {
				$qa_abs                   = (string) realpath( "$qa_dir/$qa_f" );
				list( $qa_id_f, $qa_top ) = $qa_repo_of( $qa_abs );
				if ( '' !== $qa_id_f && $qa_id_f === $qa_e_id ) {
					$qa_e_here[] = $qa_abs;
					$qa_e_top    = $qa_top;
				}
			}
			if ( $qa_e_here ) {
				$qa_e_out  = trim( (string) shell_exec( 'git -C ' . escapeshellarg( $qa_e_top ) . ' log --oneline ' . escapeshellarg( $qa_since . '..HEAD' ) . ' -- ' . implode( ' ', array_map( 'escapeshellarg', $qa_e_here ) ) . ' 2>/dev/null' ) );
				$qa_e_hard = '' !== $qa_e_out;
			}
		}
		if ( $qa_e_hard ) {
			$qa_warn[] = $qa_e_line . " and its files changed since $qa_since";
		} else {
			$qa_soft[] = $qa_e_line;
		}
	}

	// C8: screens that must agree on a fact name each other ("agrees_with"), and the other exists.
	foreach ( (array) ( $qa_s['agrees_with'] ?? array() ) as $qa_ag ) {
		$qa_ag_id = (string) ( is_array( $qa_ag ) ? ( $qa_ag['screen'] ?? '' ) : $qa_ag );
		if ( '' === $qa_ag_id ) {
			$qa_fail[] = "C8 $qa_id has an agrees_with entry with no screen";
		} else {
			$qa_agree_refs[] = array( $qa_id, $qa_ag_id );
		}
		if ( is_array( $qa_ag ) && '' === trim( (string) ( $qa_ag['about'] ?? '' ) ) ) {
			$qa_fail[] = "C8 $qa_id agrees_with $qa_ag_id but does not say about what";
		}
	}

	// C6: every flow a screen names is written down in FLOWS.md.
	if ( ! empty( $qa_s['flows'] ) && is_file( $qa_flows_file ) ) {
		$qa_flows_text = $qa_flows_text ?? (string) file_get_contents( $qa_flows_file );
		foreach ( (array) $qa_s['flows'] as $qa_flow ) {
			if ( ! preg_match( '/(^|[^A-Za-z0-9])' . preg_quote( (string) $qa_flow, '/' ) . '([^0-9]|$)/m', $qa_flows_text ) ) {
				$qa_fail[] = "C6 $qa_id names flow $qa_flow, which FLOWS.md does not define";
			}
		}
	}
}

foreach ( $qa_agree_refs as $qa_ref ) {
	if ( ! isset( $qa_ids[ $qa_ref[1] ] ) ) {
		$qa_fail[] = "C8 {$qa_ref[0]} agrees_with {$qa_ref[1]}, which is no screen in this catalog";
	}
}
foreach ( array_keys( $qa_routes ) as $qa_r ) {
	if ( ! isset( $qa_listed_routes[ $qa_r ] ) ) {
		$qa_fail[] = "C1 route $qa_r is on no screen (add it to a screen, or to ignore_routes with a reason)";
	}
}
if ( ! empty( $qa_cat['admin_slug_prefixes'] ) && ! $qa_pages ) {
	$qa_fail[] = 'C2 found no admin pages for ' . implode( ', ', (array) $qa_cat['admin_slug_prefixes'] ) . ': run with --require=bin/qa-catalog-admin.php (WP_ADMIN) so admin-only classes load';
}
foreach ( (array) ( $qa_cat['ignore_admin_pages'] ?? array() ) as $qa_ign ) {
	if ( '' === trim( (string) ( $qa_ign['reason'] ?? '' ) ) ) {
		$qa_fail[] = 'C2 ignore_admin_pages entry ' . ( $qa_ign['slug'] ?? '?' ) . ' has no reason';
	}
	$qa_listed_pages[ (string) ( $qa_ign['slug'] ?? '' ) ] = 'ignore';
}
foreach ( array_keys( $qa_pages ) as $qa_p ) {
	if ( ! isset( $qa_listed_pages[ $qa_p ] ) ) {
		$qa_fail[] = "C2 admin page $qa_p is on no screen";
	}
}

if ( $qa_strict ) {
	$qa_fail = array_merge( $qa_fail, $qa_warn );
	$qa_warn = array();
}
$qa_warn = array_merge( $qa_warn, $qa_soft );
foreach ( $qa_fail as $qa_line ) {
	echo "FAIL $qa_line\n";
}
foreach ( $qa_warn as $qa_line ) {
	echo "WARN $qa_line\n";
}
printf(
	"qa-catalog-check: %d screens, %d routes, %d admin pages; %d fail, %d warn\n",
	count( $qa_cat['screens'] ),
	count( $qa_routes ),
	count( $qa_pages ),
	count( $qa_fail ),
	count( $qa_warn )
);
exit( $qa_fail ? 1 : 0 );
