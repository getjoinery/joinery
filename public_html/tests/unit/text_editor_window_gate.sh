#!/bin/bash
# @joinery-test
# name: text_editor_window
# tier: safe
# parallel: true
# env: any
# needs: [node]
# timeout: 60
# covers: [public_html/tests/unit/text_editor_window.mjs, public_html/assets/js/text-editor.js, public_html/tests/lib/mini_dom.mjs]
#
# Runs the text editor window (assets/js/text-editor.js) under Node.
# Shell-gate contract: exit 0 = pass, non-zero = fail.

set -euo pipefail
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"

if ! command -v node >/dev/null 2>&1; then
	echo "FAIL: node unavailable, so the text editor cannot be run (declare/enforce needs:[node])"
	exit 1
fi

node "$HERE/text_editor_window.mjs"
