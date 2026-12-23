#!/bin/bash
# @joinery-test
# name: vault_proof_browser
# tier: safe
# parallel: true
# env: any
# needs: [node]
# timeout: 60
# covers: [public_html/tests/vault/vault_proof.mjs, public_html/assets/js/vault-keyring.js, public_html/assets/js/vault-crypto.js, public_html/assets/vendor/noble/noble-post-quantum-xwing.min.js, public_html/includes/FortressProof.php]
#
# Runs the vendored X-Wing, vault-crypto.js and vault-keyring.js under Node
# (vault_proof.mjs): the vault proof answer matches the server, opens only
# under its own scope, and prove() answers only the change it asked for.
# Shell-gate contract: exit 0 = pass, non-zero = fail.

set -euo pipefail
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"

if ! command -v node >/dev/null 2>&1; then
	# A safe-tier gate must not pass by absence of its runtime. The runner's
	# needs:[node] probe turns a genuinely absent runtime into a reported SKIP;
	# reaching this line means node really is missing.
	echo "FAIL: node unavailable — cannot run the vault proof gate (declare/enforce needs:[node])"
	exit 1
fi

node "$HERE/vault_proof.mjs"
