#!/usr/bin/env bash
# -----------------------------------------------------------------------------
# Install the WordPress PHPUnit test suite.
#
# Usage:
#   bin/install-wp-tests.sh <db_name> <db_user> <db_pass> [db_host] [wp_version]
#
# Example (matches Local by Flywheel default credentials):
#   bin/install-wp-tests.sh buddynext_test root root localhost latest
#
# The script will:
#   1. Download WordPress core into /tmp/wordpress
#   2. Download the WP test suite into /tmp/wordpress-tests-lib
#   3. Create a wp-tests-config.php pointing at the test database
#
# The test database is created and dropped each test run — never use a production DB.
# -----------------------------------------------------------------------------

set -euo pipefail

DB_NAME="${1:-buddynext_test}"
DB_USER="${2:-root}"
DB_PASS="${3:-root}"
DB_HOST="${4:-localhost}"
WP_VERSION="${5:-latest}"

WP_TESTS_DIR="${WP_TESTS_DIR:-/tmp/wordpress-tests-lib}"
WP_CORE_DIR="${WP_CORE_DIR:-/tmp/wordpress}"

# ---------------------------------------------------------------------------
# Helpers
# ---------------------------------------------------------------------------

download() {
	local url="$1"
	local dest="$2"

	if command -v curl &>/dev/null; then
		curl --silent --location "$url" --output "$dest"
	elif command -v wget &>/dev/null; then
		wget --quiet --output-document="$dest" "$url"
	else
		echo "Error: neither curl nor wget is available." >&2
		exit 1
	fi
}

# ---------------------------------------------------------------------------
# Resolve WP version tag
# ---------------------------------------------------------------------------

if [ "$WP_VERSION" = "latest" ]; then
	# The test library must match the core it boots. "latest" downloads the newest
	# RELEASE of core, so take the tests from that release's tag, never trunk:
	# trunk's bootstrap requires classes only unreleased core has (WP_Secrets_Store
	# broke CI this way).
	LATEST_WP="$(curl -s https://api.wordpress.org/core/version-check/1.7/ | grep -oE '"version":"[0-9.]+"' | head -1 | cut -d'"' -f4)"
	if [ -z "$LATEST_WP" ]; then
		echo "Could not resolve the latest WordPress release from api.wordpress.org." >&2
		exit 1
	fi
	WP_TESTS_TAG="tags/${LATEST_WP}"
else
	# Convert "6.5" → "tags/6.5"
	WP_TESTS_TAG="tags/${WP_VERSION}"
fi

# ---------------------------------------------------------------------------
# Install WordPress core (needed for test bootstrapping)
# ---------------------------------------------------------------------------

if [ ! -d "$WP_CORE_DIR/src" ]; then
	mkdir -p "$WP_CORE_DIR"

	if [ "$WP_VERSION" = "latest" ]; then
		local_package=""
	else
		# Always a fresh private download: a fixed /tmp name that is reused when present could be planted by another user.
		local_package="$(mktemp)"
		download "https://wordpress.org/wordpress-${WP_VERSION}.tar.gz" "$local_package"
	fi

	if [ -n "${local_package:-}" ] && [ -f "$local_package" ]; then
		tar --strip-components=1 -zxmf "$local_package" -C "$WP_CORE_DIR"
		rm -f "$local_package"
	else
		# A private temp file, not a fixed /tmp name another user could plant first.
		latest_package="$(mktemp)"
		download https://wordpress.org/latest.tar.gz "$latest_package"
		tar --strip-components=1 -zxmf "$latest_package" -C "$WP_CORE_DIR"
		rm -f "$latest_package"
	fi
fi

# ---------------------------------------------------------------------------
# Install the WP test suite
# ---------------------------------------------------------------------------

if [ ! -d "$WP_TESTS_DIR/includes" ]; then
	mkdir -p "$WP_TESTS_DIR"

	svn export --quiet \
		"https://develop.svn.wordpress.org/${WP_TESTS_TAG}/tests/phpunit/includes/" \
		"${WP_TESTS_DIR}/includes"

	svn export --quiet \
		"https://develop.svn.wordpress.org/${WP_TESTS_TAG}/tests/phpunit/data/" \
		"${WP_TESTS_DIR}/data"
fi

# ---------------------------------------------------------------------------
# Write wp-tests-config.php
# ---------------------------------------------------------------------------

if [ ! -f "$WP_TESTS_DIR/wp-tests-config.php" ]; then
	download \
		"https://develop.svn.wordpress.org/${WP_TESTS_TAG}/wp-tests-config-sample.php" \
		"$WP_TESTS_DIR/wp-tests-config.php"

	# sed -i has incompatible BSD (macOS) and GNU forms — use -i.bak then
	# remove the backup for portability across both.
	SED_INPLACE=( -i.bak )
	sed "${SED_INPLACE[@]}" "s|dirname( __FILE__ ) . '/src/'|'${WP_CORE_DIR}/'|" "$WP_TESTS_DIR/wp-tests-config.php"
	sed "${SED_INPLACE[@]}" "s|youremptytestdbnamehere|${DB_NAME}|"               "$WP_TESTS_DIR/wp-tests-config.php"
	sed "${SED_INPLACE[@]}" "s|yourusernamehere|${DB_USER}|"                      "$WP_TESTS_DIR/wp-tests-config.php"
	sed "${SED_INPLACE[@]}" "s|yourpasswordhere|${DB_PASS}|"                      "$WP_TESTS_DIR/wp-tests-config.php"
	sed "${SED_INPLACE[@]}" "s|localhost|${DB_HOST}|"                             "$WP_TESTS_DIR/wp-tests-config.php"
	rm -f "$WP_TESTS_DIR/wp-tests-config.php.bak"
fi

# ---------------------------------------------------------------------------
# Create the test database (drop and recreate for a clean slate)
# ---------------------------------------------------------------------------

# The mysql CLI does not accept a host:port pair in --host; it needs --host and
# --port separately. WordPress's DB layer DOES accept host:port, which is why
# wp-tests-config.php can keep the combined form while this call cannot. Passing
# the combined form here makes mysql fail to resolve the host, and because the
# call used to end in `2>/dev/null || true` it failed SILENTLY — the script still
# printed "WordPress test suite installed" while the database did not exist, and
# the failure only surfaced later as a confusing bootstrap error.
EXTRA_ARGS=()
if [ "$DB_HOST" != "localhost" ]; then
	case "$DB_HOST" in
		*:*)
			EXTRA_ARGS+=( "--host=${DB_HOST%%:*}" "--port=${DB_HOST##*:}" "--protocol=TCP" )
			;;
		*)
			EXTRA_ARGS+=( "--host=${DB_HOST}" )
			;;
	esac
fi

if mysql \
	"${EXTRA_ARGS[@]+"${EXTRA_ARGS[@]}"}" \
	--user="$DB_USER" \
	--password="$DB_PASS" \
	--execute="DROP DATABASE IF EXISTS \`${DB_NAME}\`; CREATE DATABASE \`${DB_NAME}\`;" \
	2>/dev/null
then
	:
else
	echo "ERROR: could not create database '${DB_NAME}' on '${DB_HOST}'." >&2
	echo "  Is the MySQL server running and reachable? For the Docker setup:" >&2
	echo "    docker start buddynext-test-mysql" >&2
	echo "  The test suite files were installed, but PHPUnit will fail without the DB." >&2
	exit 1
fi

echo "WordPress test suite installed."
echo "  WP core:   ${WP_CORE_DIR}"
echo "  Test lib:  ${WP_TESTS_DIR}"
echo "  Test DB:   ${DB_NAME}@${DB_HOST}"
