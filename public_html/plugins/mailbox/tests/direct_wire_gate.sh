#!/bin/bash
# @joinery-test
# name: joinery_direct_wire
# tier: safe
# parallel: true
# env: any
# needs: []
# timeout: 180
# covers: [public_html/plugins/mailbox/provisioning/relay-sealer/**, public_html/includes/joinery_direct/DirectProtocol.php, public_html/includes/joinery_direct/DirectIdentity.php, public_html/plugins/mailbox/includes/RelayProtocol.php]
#
# Joinery Direct's PHP/Go interop, the relay API's signed envelope, and the
# relay binary's own unit tests.
#
# This is the drift nothing else catches. An instance signature is only worth
# anything if both ends agree BYTE FOR BYTE on what was covered, and a
# divergence between includes/joinery_direct/DirectProtocol.php and the relay's
# direct_protocol.go would not throw anywhere: every delivery from a Joinery box
# would simply fail verification at the relay, which a sender reads as "peer
# unreachable" and silently downgrades to SMTP. Mail keeps flowing, nothing is
# ever marked verified, and nobody notices for weeks.
#
# So the real gate lives beside the Go source (direct_wire_gate.sh): PHP emits
# the signing bytes and Go emits them for the same deliberately awkward fixture,
# and the two are diffed. The same gate pins the relay API's request envelope
# and birth report (RelayProtocol.php against relay_protocol.go), whose drift
# would fail every spool pull just as silently. This wrapper runs it — and the
# relay's Go tests — from the platform's own runner, so the check is part of
# `run.php safe` rather than something somebody remembers to do.
set -uo pipefail

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
SEALER="${HERE}/../provisioning/relay-sealer"

pass=0
fail=0
ok()   { echo "  PASS: $1"; pass=$((pass+1)); }
bad()  { echo "  FAIL: $1"; fail=$((fail+1)); }

echo "== The relay binary builds and its own tests pass =="
if ! command -v go >/dev/null 2>&1; then
    # A box with no Go toolchain cannot check this, and saying so is better than
    # a green run that verified nothing.
    echo "  SKIP: no go toolchain on this host — the wire gate did not run"
    echo "================================"
    echo "joinery_direct_wire [safe]"
    echo "PASSED: 0   FAILED: 0   SKIPPED: 1   (0 checks)"
    exit 0
fi

# What failed is said from the run that failed: a second run may pass. The runner
# shows the FAIL line only, so the names are in it.
if GO_OUT="$(cd "${SEALER}" && go vet ./... 2>&1)"; then
    ok "go vet is clean"
else
    bad "go vet reported problems: $(tail -n 1 <<< "${GO_OUT}")"
    tail -n 20 <<< "${GO_OUT}" | sed 's/^/    /'
fi

if GO_OUT="$(cd "${SEALER}" && go test ./... 2>&1)"; then
    ok "the relay's Go tests pass (wire forms, freshness, caps, decoys, sessions, relay routes)"
else
    failed="$(grep -E '^[[:space:]]*--- FAIL|^panic:|build failed' <<< "${GO_OUT}" | tr -s '[:space:]' ' ')"
    bad "the relay's Go tests failed: ${failed:-$(tail -n 1 <<< "${GO_OUT}")}"
    tail -n 60 <<< "${GO_OUT}" | sed 's/^/    /'
fi

echo
echo "== PHP and Go sign the same bytes =="
GATE_OUT="$(bash "${SEALER}/direct_wire_gate.sh" 2>&1)"
GATE_CODE=$?
echo "${GATE_OUT}" | sed 's/^/  /'
if [ "${GATE_CODE}" -eq 0 ] && grep -q "RESULT: PASS" <<< "${GATE_OUT}"; then
    ok "the interop gate passed"
elif grep -q "^SKIP:" <<< "${GATE_OUT}"; then
    echo "  SKIP: the interop gate could not run here"
else
    bad "the interop gate failed — every Direct delivery or relay pull would fail verification"
fi

echo
echo "================================"
echo "joinery_direct_wire [safe]"
echo "PASSED: ${pass}   FAILED: ${fail}   ($((pass+fail)) checks)"
[ "${fail}" -eq 0 ] || exit 1
exit 0
