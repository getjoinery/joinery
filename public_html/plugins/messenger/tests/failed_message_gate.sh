#!/bin/bash
# @joinery-test
# name: messenger_failed_message
# tier: safe
# parallel: true
# env: any
# needs: [node]
# timeout: 60
# covers: [public_html/plugins/messenger/tests/failed_message.mjs, public_html/plugins/messenger/assets/js/messenger.js, public_html/tests/lib/mini_dom.mjs]
#
# Runs the mark on a message that did not reach the other site under Node (it
# lives inside a DOM-bound IIFE, so failed_message.mjs slices it out).
# Shell-gate contract: exit 0 = pass, non-zero = fail.

set -euo pipefail
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"

if ! command -v node >/dev/null 2>&1; then
	echo "FAIL: node unavailable, so the message mark cannot be drawn (declare/enforce needs:[node])"
	exit 1
fi

node "$HERE/failed_message.mjs"
