#!/usr/bin/env bash
#
# Action Scheduler lookups and cancels go through \BuddyNext\Core\CronScheduler, in Free and Pro.
#
# A direct as_has_scheduled_action() / as_next_scheduled_action() / as_get_scheduled_actions() /
# as_unschedule_action() / as_unschedule_all_actions() call is refused, with a notice, before Action
# Scheduler is ready (init priority 1), and as_has / as_next also count the running copy, which stops
# a self-continuing job after one pass. CronScheduler's has_pending(), is_scheduled(), next_run(),
# find() and cancel() wait for Action Scheduler and say which copies they count. A plain
# as_enqueue_async_action() / as_schedule_single_action() stays allowed (CLAUDE.md, Background jobs).
#
# Usage: bin/check-as-calls.sh [plugin-dir]   (default: this plugin; Pro passes its own dir)

set -euo pipefail

root="${1:-$(cd "$(dirname "$0")/.." && pwd)}"
cd "$root"

paths=()
for p in includes templates bootstrap.php uninstall.php; do
	[ -e "$p" ] && paths+=( "$p" )
done

hits="$(grep -rnE '\bas_(has_scheduled_action|next_scheduled_action|get_scheduled_actions|unschedule_action|unschedule_all_actions)[[:space:]]*\(' "${paths[@]}" 2>/dev/null \
	| grep -v '^includes/Core/CronScheduler\.php:' \
	| grep -vE '^[^:]+:[0-9]+:[[:space:]]*(\*|//|#)' || true)"

if [ -n "$hits" ]; then
	echo "Direct Action Scheduler lookups or cancels outside CronScheduler:"
	echo "$hits"
	echo "Use CronScheduler::has_pending(), is_scheduled(), next_run(), find() or cancel()."
	exit 1
fi

echo "Action Scheduler lookups and cancels: all through CronScheduler"
