#!/bin/bash
# @joinery-test
# name: calendar_page_script
# tier: safe
# parallel: true
# env: any
# needs: [node]
# timeout: 60
# covers: [public_html/tests/calendar/calendar_page.mjs, public_html/assets/js/calendar-page.js, public_html/assets/js/calendar-grid.js, public_html/assets/css/joinery-styles.css, public_html/tests/lib/mini_dom.mjs]
#
# Runs the calendar page's two scripts under Node (calendar_page.mjs): what was
# typed follows "More options" to the full form once, and a cancelled or
# tentative entry looks and says so; the list of calendars, its changes one at a
# time; and an older reply from the feed that is not drawn.
# Shell-gate contract: exit 0 = pass, non-zero = fail.

set -euo pipefail
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"

if ! command -v node >/dev/null 2>&1; then
	echo "FAIL: node unavailable, so the calendar page's scripts cannot be run (declare/enforce needs:[node])"
	exit 1
fi

node "$HERE/calendar_page.mjs"
