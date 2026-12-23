#!/bin/bash
# @joinery-test
# name: mailbox_open_thread_subject
# tier: safe
# parallel: true
# env: any
# needs: [node]
# timeout: 60
# covers: [public_html/plugins/mailbox/tests/open_thread_subject.mjs, public_html/plugins/mailbox/assets/mailbox_reader.js]
#
# Runs the open conversation's subject and reply rules under Node (they live
# inside a DOM-bound IIFE, so open_thread_subject.mjs slices them out).
# Shell-gate contract: exit 0 = pass, non-zero = fail.

set -euo pipefail
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"

if ! command -v node >/dev/null 2>&1; then
	# A safe-tier gate must not pass by absence of its runtime. The runner's
	# needs:[node] probe turns a genuinely absent runtime into a reported SKIP;
	# reaching this line means node really is missing.
	echo "FAIL: node unavailable — cannot run the open-thread harness (declare/enforce needs:[node])"
	exit 1
fi

node "$HERE/open_thread_subject.mjs"
