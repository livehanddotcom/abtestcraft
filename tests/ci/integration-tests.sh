#!/usr/bin/env bash
# Runs the integration tests on a site built by setup-site.sh, served at its URL. Every test has to run: those that need
# something the site doesn't have are left out here, by their groups, and nowhere else.
#
#   tests/ci/integration-tests.sh <site-dir> <log> [codecept's options]
#
# The log is written to the site's copy of the plugin, for failed-tests.sh.
set -euo pipefail

USAGE="Usage: integration-tests.sh <site-dir> <log> [codecept's options]"
cd "${1:?$USAGE}/local/craft-abtestcraft"
LOG="${2:?$USAGE}"
shift 2

is_craft() {
    php -r 'require "../../vendor/autoload.php";
        exit(version_compare(Composer\InstalledVersions::getVersion("craftcms/cms"), $argv[1], ">=") ? 0 : 1);' "$1"
}

# Tests needing several sites and revisions, Blitz or other plugins run on such dev sites, not on this fresh one
WITHOUT=(needs-sites-and-revisions needs-blitz needs-ckeditor needs-forms)
# Only the Commerce jobs have it, until they remove it
[ -d ../../vendor/craftcms/commerce ] || WITHOUT+=(commerce)
# (a deadlock undoes the whole transaction on MySQL and MariaDB only, and LOCK TABLES is theirs)
grep -q '^CRAFT_DB_DRIVER=mysql' ../../.env || WITHOUT+=(needs-mysql)
# (a table next to Craft's can only be called like one of them if those have a prefix)
grep -q '^CRAFT_DB_TABLE_PREFIX=.' ../../.env || WITHOUT+=(needs-table-prefix)
# (a block opened in a slideout is saved in another way since then)
is_craft 5.5 || WITHOUT+=(needs-slideouts)
is_craft 5.8 || WITHOUT+=(needs-content-blocks)

SKIP=()
for group in "${WITHOUT[@]}"; do SKIP+=(--skip-group "$group"); done
../../vendor/bin/codecept run integration --no-colors "${SKIP[@]}" "$@" | tee "$LOG"

# Codeception can exit 0 when it fails before running anything, so also require that tests actually ran
grep -qE '^(OK \([1-9][0-9]* tests|Tests: [1-9])' "$LOG"
# The front-end and console command tests skip themselves without a test site, so make sure that none did. (Those that
# were are shown on the pull request itself)
if grep -qE 'Skipped: [1-9]' "$LOG"; then
    grep -aoE 'S [A-Za-z]+Test: .*' "$LOG" | sed 's/^S /::error::Skipped, but every test has to run: /'
    exit 1
fi
