#!/bin/bash
# @joinery-test
# name: joinery_calls_screen_share
# tier: safe
# parallel: true
# env: any
# needs: [node]
# timeout: 60
# covers: [public_html/plugins/joinery_calls/tests/screen_share.mjs, public_html/plugins/joinery_calls/assets/js/joinery-calls.js]
#
# Runs assets/js/joinery-calls.js under Node (screen_share.mjs): a shared screen
# reaches everyone, whatever camera and microphone its sharer has, and the tile
# goes back when it stops.
# Shell-gate contract: exit 0 = pass, non-zero = fail.

set -euo pipefail
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"

if ! command -v node >/dev/null 2>&1; then
	echo "FAIL: node unavailable, so the call page's script cannot be run (declare/enforce needs:[node])"
	exit 1
fi

node "$HERE/screen_share.mjs"
