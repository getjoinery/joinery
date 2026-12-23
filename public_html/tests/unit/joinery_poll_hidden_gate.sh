#!/bin/bash
# @joinery-test
# name: joinery_poll_hidden
# tier: safe
# parallel: true
# env: any
# needs: [node]
# timeout: 30
# covers: [public_html/tests/unit/joinery_poll_hidden.mjs, public_html/assets/js/joinery-poll.js]
#
# Runs assets/js/joinery-poll.js under Node (joinery_poll_hidden.mjs): a loop
# pauses in a hidden tab by default, and keeps asking when it was created with
# pauseWhenHidden: false.
# Shell-gate contract: exit 0 = pass, non-zero = fail.

set -euo pipefail
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"

if ! command -v node >/dev/null 2>&1; then
	echo "FAIL: node unavailable — cannot run the poll helper harness (declare/enforce needs:[node])"
	exit 1
fi

node "$HERE/joinery_poll_hidden.mjs"
