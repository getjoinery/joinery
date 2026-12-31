#!/bin/bash
# @joinery-test
# name: file_preview_window
# tier: safe
# parallel: true
# env: any
# needs: [node]
# timeout: 60
# covers: [public_html/tests/unit/file_preview_window.mjs, public_html/assets/js/file-preview.js, public_html/tests/lib/mini_dom.mjs, public_html/plugins/mailbox/assets/mailbox_reader.js]
#
# Runs the file preview window (assets/js/file-preview.js) under Node.
# Shell-gate contract: exit 0 = pass, non-zero = fail.

set -euo pipefail
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"

if ! command -v node >/dev/null 2>&1; then
	echo "FAIL: node unavailable, so the preview window cannot be run (declare/enforce needs:[node])"
	exit 1
fi

node "$HERE/file_preview_window.mjs"
