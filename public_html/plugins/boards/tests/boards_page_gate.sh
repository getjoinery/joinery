#!/bin/bash
# @joinery-test
# name: boards_page_script
# tier: safe
# parallel: true
# env: any
# needs: [node]
# timeout: 60
# covers: [public_html/plugins/boards/tests/boards_page.mjs, public_html/plugins/boards/assets/js/boards.js, public_html/tests/lib/mini_dom.mjs]
#
# Runs assets/js/boards.js under Node (boards_page.mjs): what was typed when a
# save fails, a picked mention, Space on a button, an archived board's add boxes.
# Shell-gate contract: exit 0 = pass, non-zero = fail.

set -euo pipefail
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"

if ! command -v node >/dev/null 2>&1; then
	echo "FAIL: node unavailable, so the board page's script cannot be run (declare/enforce needs:[node])"
	exit 1
fi

node "$HERE/boards_page.mjs"
