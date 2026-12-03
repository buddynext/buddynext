#!/usr/bin/env bash
# Member visibility has one owner (1.3.1). Only the files below may read the
# block table, the suspension table or the shadow-ban meta key in a query; every
# other surface asks PrivacyService (is_hidden_from, hidden_members_where,
# hidden_member_ids) or ModerationService (hidden_authors_where). A raw copy is how
# blocks, suspensions and shadow bans drifted apart across 30 surfaces before.
#
# Usage: bin/check-visibility-sql-owners.sh            (Free, and Pro when it sits beside Free)
# Scans includes/ and templates/. Matches SQL table references ({$wpdb->prefix}bn_blocks,
# prefix . 'bn_blocks', prefix . "bn_blocks") and the quoted meta key, so a comment or a
# variable named after a table does not trip it.
set -u
cd "$(dirname "$0")/.." || exit 2

# Owners, each with the reason it may touch the raw data.
ALLOW=(
	includes/SocialGraph/BlockService.php          # writes and reads blocks
	includes/SocialGraph/PrivacyService.php        # the read rule
	includes/Moderation/ModerationService.php      # writes suspensions and shadow bans; hidden_authors_where
	includes/Core/Installer.php                    # schema
	includes/Privacy/PrivacyTools.php              # personal-data export and erasure
	includes/Profile/MemberCleanupService.php      # deletes a deleted member's rows
	includes/Profile/MemberDirectoryListener.php   # busts directory caches on block and moderation events
	includes/Bridges/GamificationBridge.php        # the leaderboard keeps a plain suspension off (owner decision 2026-11-26)
)

PATTERN="prefix[}]?\"?[[:space:]]*\.?[[:space:]]*[\"']?bn_(blocks|user_suspensions)\b|[\"']bn_shadow_banned[\"']"

fail=0
scan() {
	local root="$1" label="$2"
	local dirs=()
	for d in includes templates; do [ -d "$root/$d" ] && dirs+=( "$root/$d" ); done
	[ "${#dirs[@]}" -gt 0 ] || return 0
	while IFS= read -r hit; do
		local file="${hit%%:*}"
		local rel="${file#"$root"/}"
		local ok=0
		if [ "$label" = "free" ]; then
			for a in "${ALLOW[@]}"; do [ "$rel" = "$a" ] && ok=1; done
		fi
		# Pro owns its own installer schema and nothing else.
		[ "$label" = "pro" ] && [ "$rel" = "includes/Core/Installer.php" ] && ok=1
		if [ "$ok" -eq 0 ]; then
			echo "  $label/${hit#"$root"/}"
			fail=1
		fi
	done < <(grep -rnE "$PATTERN" "${dirs[@]}" --include='*.php' | grep -vE ':[0-9]+:[[:space:]]*(//|\*|/\*|#)')
}

scan "." free
[ -d ../buddynext-pro ] && scan "../buddynext-pro" pro

if [ "$fail" -ne 0 ]; then
	echo "Raw visibility SQL outside its owners (above). Ask PrivacyService::hidden_members_where() /"
	echo "hidden_member_ids() / is_hidden_from(), or ModerationService::hidden_authors_where()."
	exit 1
fi
echo "Visibility SQL stays with its owners."
