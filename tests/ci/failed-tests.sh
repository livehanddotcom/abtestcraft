#!/usr/bin/env bash
# Shows each failed test and its message on the pull request itself: the job's own log is long, and mostly not about
# the tests. (GitHub shows the first ten of a step.)
#
#   tests/ci/failed-tests.sh <log of a test run>...
#
set -euo pipefail

# (the job may have failed before a run that comes later)
cat "$@" 2>/dev/null | awk '
    function show() { if (text != "") print "::error::" text; text = "" }
    { gsub(/%/, "%25") }
    /^[0-9]+\) / { show(); text = $0; lines = 0; next }
    /^#1 / { show() }
    text != "" && ++lines <= 30 { text = text "%0A" substr($0, 1, 300) }
    END { show() }
' || true
