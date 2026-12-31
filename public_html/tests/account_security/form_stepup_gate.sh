#!/bin/bash
# @joinery-test
# name: form_stepup_script
# tier: safe
# parallel: true
# env: any
# needs: [node]
# timeout: 60
# covers: [public_html/tests/account_security/form_stepup.mjs, public_html/assets/js/passkeys.js, public_html/tests/lib/mini_dom.mjs]
#
# Runs assets/js/passkeys.js under Node (form_stepup.mjs): when a form that
# needs a second-factor confirmation asks for one, and when it is sent.
# Shell-gate contract: exit 0 = pass, non-zero = fail.

set -euo pipefail
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"

if ! command -v node >/dev/null 2>&1; then
	echo "FAIL: node unavailable, so the form confirmation script cannot be run (declare/enforce needs:[node])"
	exit 1
fi

node "$HERE/form_stepup.mjs"
