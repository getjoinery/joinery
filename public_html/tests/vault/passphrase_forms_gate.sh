#!/bin/bash
# @joinery-test
# name: passphrase_forms_browser
# tier: safe
# parallel: true
# env: any
# needs: [node]
# timeout: 60
# covers: [public_html/tests/vault/passphrase_forms.mjs, public_html/assets/js/vault-keyring.js, public_html/assets/js/vault-crypto.js, public_html/assets/vendor/argon2/argon2-bundled.min.js]
#
# Runs vault-crypto.js, vault-keyring.js and the vendored Argon2 under Node
# (passphrase_forms.mjs): a passphrase with an accent opens the vault from a
# keyboard that writes its letters another way than the one it was set on.
# Shell-gate contract: exit 0 = pass, non-zero = fail.

set -euo pipefail
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"

if ! command -v node >/dev/null 2>&1; then
	# A safe-tier gate must not pass by absence of its runtime. The runner's
	# needs:[node] probe turns a genuinely absent runtime into a reported SKIP;
	# reaching this line means node really is missing.
	echo "FAIL: node unavailable — cannot run the passphrase forms gate (declare/enforce needs:[node])"
	exit 1
fi

node "$HERE/passphrase_forms.mjs"
