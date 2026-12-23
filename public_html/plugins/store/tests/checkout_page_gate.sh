#!/bin/bash
# @joinery-test
# name: store_checkout_page_script
# tier: safe
# parallel: true
# env: any
# needs: [node]
# timeout: 60
# covers: [public_html/plugins/store/tests/checkout_page.mjs, public_html/plugins/store/assets/js/checkout.js, public_html/tests/lib/mini_dom.mjs]
#
# Runs assets/js/checkout.js under Node (checkout_page.mjs): a coupon that could
# not be removed says so, and the sign-in box opens and closes.
# Shell-gate contract: exit 0 = pass, non-zero = fail.

set -euo pipefail
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"

if ! command -v node >/dev/null 2>&1; then
	echo "FAIL: node unavailable, so the checkout page's script cannot be run (declare/enforce needs:[node])"
	exit 1
fi

node "$HERE/checkout_page.mjs"
