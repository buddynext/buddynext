#!/usr/bin/env bash
# Gzipped size ceilings for the stylesheets that sit above gate-check's 35 KB default.
#
# gate-check.sh P2 holds every CSS file to 35 KB and every JS file to 40 KB gzipped.
# Three sheets are larger on purpose, so .gate-check-allow exempts them from P2 and
# this script holds each one to its own ceiling instead: a sheet may not grow past
# the size it had when the ceiling was set without someone raising the number here,
# with a reason. Owner ruling 2026-12-03 (card 10501590973, Q6): raise the ceilings
# to the measured sizes, with a note beside each, rather than trim in a release cycle.
#
#   bin/check-bundle-size.sh     # exit 1 when a sheet is over its ceiling
set -u
cd "$(dirname "$0")/.." || exit 1

# file  ceiling-KB  # note (measured gzipped size when the ceiling was set)
CEILINGS='
assets/css/bn-base.css   60  # 58.4 KB on 2026-12-05 (57.0 KB on 2026-12-03): the shared token layer and every member-facing primitive, loaded once per page; +1.4 KB is 1.3.1 feature CSS (phone search Refine toggle, 40px composer targets, Request to join, shared attached-item card block)
assets/css/bn-admin.css  50  # 49.1 KB on 2026-12-25 (48.9 KB on 2026-12-03); +0.2 KB is 1.3.5 contrast and small-screen fixes: every BuddyNext admin screen shares one sheet, loaded on BuddyNext admin pages only
assets/css/bn-feed.css   41  # 40.4 KB on 2026-12-05 (37.2 KB on 2026-12-03): the feed, composer and post card, loaded only on routes that render a feed; +3.3 KB is 1.3.1 feature CSS (comment preview, poll/schedule/announcement composer panels, congratulate card, reaction picker), no dead rules among it
'

fail=0
while read -r file kb _; do
	[ -z "$file" ] && continue
	[ -f "$file" ] || { echo "bundle size: $file is listed but missing"; fail=1; continue; }
	gz=$(gzip -c "$file" | wc -c | tr -d ' ')
	if [ "$gz" -gt $((kb * 1024)) ]; then
		echo "bundle size: $file is $((gz / 1024)).$(((gz % 1024) * 10 / 1024)) KB gzipped, over its $kb KB ceiling (raise it in bin/check-bundle-size.sh with a reason, or trim the sheet)"
		fail=1
	fi
done <<< "$CEILINGS"
exit $fail
