#!/bin/bash
# @joinery-test
# name: codes_answer_lost_browser
# tier: safe
# parallel: true
# env: any
# needs: [node]
# timeout: 60
# covers: [public_html/tests/vault/codes_answer_lost.mjs, public_html/assets/js/vault-keyring.js, public_html/assets/js/vault-crypto.js, public_html/assets/vendor/noble/noble-post-quantum-xwing.min.js]
#
# Runs vault-keyring.js under Node (codes_answer_lost.mjs): new recovery codes
# are shown when the server stored them and its answer was lost, not when it
# refused them.
# Shell-gate contract: exit 0 = pass, non-zero = fail.

set -euo pipefail
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"

if ! command -v node >/dev/null 2>&1; then
	# A safe-tier gate must not pass by absence of its runtime. The runner's
	# needs:[node] probe turns a genuinely absent runtime into a reported SKIP;
	# reaching this line means node really is missing.
	echo "FAIL: node unavailable — cannot run the lost answer gate (declare/enforce needs:[node])"
	exit 1
fi

node "$HERE/codes_answer_lost.mjs"
