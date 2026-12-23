#!/bin/bash
# @joinery-test
# name: conversation_page_script
# tier: safe
# parallel: true
# env: any
# needs: [node]
# timeout: 60
# covers: [public_html/tests/unit/conversation_page.mjs, public_html/assets/js/conversation-page.js, public_html/tests/lib/mini_dom.mjs]
#
# Runs assets/js/conversation-page.js under Node (conversation_page.mjs): a
# message is sent once, and what is typed while it goes is kept.
# Shell-gate contract: exit 0 = pass, non-zero = fail.

set -euo pipefail
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"

if ! command -v node >/dev/null 2>&1; then
	echo "FAIL: node unavailable, so the conversation page's script cannot be run (declare/enforce needs:[node])"
	exit 1
fi

node "$HERE/conversation_page.mjs"
