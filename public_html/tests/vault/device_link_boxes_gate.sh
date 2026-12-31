#!/bin/bash
# @joinery-test
# name: vault_device_link_boxes
# tier: safe
# parallel: true
# env: any
# needs: [node]
# timeout: 60
# covers: [public_html/tests/vault/device_link_boxes.mjs, public_html/assets/js/device-link.js]
#
# Runs assets/js/device-link.js under Node (device_link_boxes.mjs): the approval
# page offers a vault only to a device that uses it, keeps a tick through a
# failed lookup, and reads the boxes only once the code being approved resolves.
# Shell-gate contract: exit 0 = pass, non-zero = fail.

set -euo pipefail
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"

if ! command -v node >/dev/null 2>&1; then
	# A safe-tier gate must not pass by absence of its runtime. The runner's
	# needs:[node] probe turns a genuinely absent runtime into a reported SKIP;
	# reaching this line means node really is missing.
	echo "FAIL: node unavailable — cannot run the device link boxes check (declare/enforce needs:[node])"
	exit 1
fi

node "$HERE/device_link_boxes.mjs"
