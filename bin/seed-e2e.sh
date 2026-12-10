#!/usr/bin/env bash
#
# Seed the deterministic world the BuddyNext E2E browser suite needs, idempotently.
#
# Safe to re-run. Used by the CI `e2e` job after activating the plugin, and reusable
# locally against any WP install (set BN_WP_PATH to target one; without it, wp-cli's
# own path resolution applies). The suite drives every ACTION through the real
# browser UI — this only stands up the fixed world those journeys read: a populated
# community plus the second actor the owner-gate / two-actor specs need.
#
# Usage:
#   BN_WP_PATH=/path/to/wp bash bin/seed-e2e.sh
#
# Environment:
#   BN_WP_PATH          WP root to target (optional).
#   BN_TEST_OTHER_USER  login for the second, non-owner member (default alice).
#
# The default MUST match the specs' own default for the same variable
# (`process.env.BN_TEST_OTHER_USER ?? 'alice'`, used by ~20 spaces specs). It did
# not: this script created `bn_e2e_other` while the specs went looking for `alice`,
# so on any machine that did not export the variable the second actor did not exist
# and every two-actor spaces journey failed with "autologin as alice did not
# establish a session cookie" - 39 of them. Change one side and you must change the
# other. `alice` is also the account documented in free-internal journeys/README.md.
#
set -uo pipefail

WP=(wp)
if [ -n "${BN_WP_PATH:-}" ]; then
	WP=(wp "--path=${BN_WP_PATH}")
fi

log() { printf '  seed: %s\n' "$*"; }

# 1. A realistic demo community — members, spaces, posts, social graph, profile
#    fields — everything the directory / feed / spaces journeys read. The seeder
#    no-ops when the site is already seeded, so this is safe to re-run.
log 'demo community (wp buddynext demo seed)'
"${WP[@]}" buddynext demo seed || log 'demo seed step skipped (already seeded or unavailable)'

# 2. A second, non-owner member for the owner-gate / two-actor specs
#    (BN_TEST_OTHER_USER). The PRIMARY actor is the site admin (user 1), logged in
#    by the dev-auto-login mu-plugin via ?autologin=1.
OTHER="${BN_TEST_OTHER_USER:-alice}"
if ! "${WP[@]}" user get "$OTHER" --field=ID >/dev/null 2>&1; then
	log "member ${OTHER}"
	"${WP[@]}" user create "$OTHER" "${OTHER}@example.com" \
		--display_name="$OTHER" --role=subscriber --user_pass=password >/dev/null \
		|| log "could not create ${OTHER}"
fi

#    On a site that requires email verification a member created here is held as
#    unverified and every write journey answers 403 email_unverified. The fixture
#    member is ours, so mark it verified through the service (never fatal).
"${WP[@]}" eval '
$u = get_user_by( "login", "'"$OTHER"'" );
if ( $u && function_exists( "buddynext_service" ) ) {
	buddynext_service( "verification" )->mark_verified( (int) $u->ID );
}
' >/dev/null 2>&1 || log "could not verify ${OTHER}"

#    The specs open this member at /members/<login>/, so the fixture's profile address
#    must stay its login. A demo-data reseed that renamed it (alice -> jordan_ellis)
#    turned ~40 two-actor journeys into 404s; put it back (the address only, never the
#    display name or anything else the reseed set).
"${WP[@]}" eval '
$u = get_user_by( "login", "'"$OTHER"'" );
if ( $u && $u->user_nicename !== $u->user_login ) {
	wp_update_user( array( "ID" => $u->ID, "user_nicename" => $u->user_login ) );
	echo "reset profile address of " . $u->user_login;
}
' 2>/dev/null | while read -r line; do log "$line"; done

# 3. Best-effort un-gating: register one member-type so the member-type journeys run
#    instead of softSkipping. Never fatal — a failure here only leaves those few
#    specs skipping (a known harness gap), it must not fail the whole seed. The
#    default profile fields (incl. pronouns) come from step 1's seeder.
"${WP[@]}" eval '
if ( function_exists( "buddynext_service" ) ) {
	$svc = buddynext_service( "member_types" );
	if ( $svc && method_exists( $svc, "create" ) ) {
		$have = false;
		foreach ( (array) $svc->get_all_with_counts() as $t ) {
			if ( ( $t["slug"] ?? "" ) === "e2e-type" ) { $have = true; break; }
		}
		if ( ! $have ) {
			try { $svc->create( array( "slug" => "e2e-type", "name" => "E2E Type" ) ); } catch ( \Throwable $e ) {}
		}
	}
}
' >/dev/null 2>&1 || log 'member-type best-effort step skipped'

# 4. A couple of hashtag posts so the explore/trending list has content. The demo
#    seeder (step 1) creates posts but none with hashtags, so the trending page
#    rendered empty and its journey was baselined. Seed via PostService (never raw
#    SQL) and index synchronously so a trending chip exists on a fresh site.
#    Idempotent via an option marker; best-effort so it never fails the seed.
"${WP[@]}" eval '
if ( ! function_exists( "buddynext_service" ) || get_option( "bn_e2e_trending_seeded" ) ) {
	return;
}
try {
	$posts = new \BuddyNext\Feed\PostService();
	$hash  = new \BuddyNext\Hashtags\HashtagListener( buddynext_service( "hashtags" ) );
	foreach ( array( "Welcome to the community #welcome #community", "Great to have everyone here #community" ) as $body ) {
		$pid = $posts->create( 1, array( "content" => $body, "privacy" => "public" ) );
		if ( ! is_wp_error( $pid ) ) {
			$hash->async_index_hashtags( "post", (int) $pid, "" );
		}
	}
	update_option( "bn_e2e_trending_seeded", 1 );
} catch ( \Throwable $e ) {
	// Non-fatal: leave the trending spec baselined rather than break the whole seed.
}
' >/dev/null 2>&1 || log 'trending-fixture best-effort step skipped'

log 'done'
