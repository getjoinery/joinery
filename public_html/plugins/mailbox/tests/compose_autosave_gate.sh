#!/bin/bash
# @joinery-test
# name: mailbox_compose_autosave
# tier: safe
# parallel: true
# env: any
# needs: [node]
# timeout: 60
# covers: [public_html/plugins/mailbox/tests/compose_autosave.mjs, public_html/plugins/mailbox/assets/mailbox_reader.js]
#
# Runs the compose's draft saving and sending under Node (they live
# inside a DOM-bound IIFE, so compose_autosave.mjs slices them out).
# Shell-gate contract: exit 0 = pass, non-zero = fail.

set -euo pipefail
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"

if ! command -v node >/dev/null 2>&1; then
	# A safe-tier gate must not pass by absence of its runtime. The runner's
	# needs:[node] probe turns a genuinely absent runtime into a reported SKIP;
	# reaching this line means node really is missing.
	echo "FAIL: node unavailable — cannot run the compose autosave harness (declare/enforce needs:[node])"
	exit 1
fi

node "$HERE/compose_autosave.mjs"
