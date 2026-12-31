#!/bin/bash
# @joinery-test
# name: dns_server_go
# tier: safe
# slow: true
# parallel: true
# env: any
# needs: []
# timeout: 300
# covers: [public_html/plugins/dns_filtering/provisioning/dns-server/**, public_html/plugins/dns_filtering/provisioning/caddy/**]
#
# The DNS program's own Go tests (plugins/dns_filtering/provisioning/dns-server),
# run from the platform's runner so they are part of a run and not something
# somebody remembers to do: gofmt, go vet and the unit tests under the race
# detector (the program answers queries while it swaps its lists and sites).
# And that the Caddy beside it still pins what its go.sum holds: it is compiled
# at publish only, where a mismatch would refuse the release.
#
# Go runs with the default -mod=readonly, so the gate never rewrites go.mod or
# go.sum in the held source folders.
set -uo pipefail

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
PROVISIONING="$(cd "${HERE}/../provisioning" 2>/dev/null && pwd)"
SRC="${PROVISIONING}/dns-server"

pass=0
fail=0
ok()  { echo "  PASS: $1"; pass=$((pass+1)); }
bad() { echo "  FAIL: $1"; fail=$((fail+1)); }

echo "== The DNS program's Go tests =="
if [ ! -f "${SRC}/go.mod" ] || ! command -v go >/dev/null 2>&1; then
    # A box with no Go toolchain cannot check this.
    echo "  SKIP: no go toolchain or no source on this host"
    echo "================================"
    echo "dns_server_go [safe]"
    echo "PASSED: 0   FAILED: 0   SKIPPED: 1   (0 checks)"
    exit 0
fi
export GOTOOLCHAIN=local
WORK="$(mktemp -d)"
trap 'rm -rf "${WORK:?}"' EXIT
# A build cache kept between runs, one per user, under the site's cache/. A
# cache Go cannot use is replaced by the run's own.
GO_CACHE_KEPT="${HERE}/../../../../cache/tests/go_build_cache/uid$(id -u)"
if [ -z "${GOCACHE:-}" ]; then
    if mkdir -p "${GO_CACHE_KEPT}" 2>/dev/null && [ -w "${GO_CACHE_KEPT}" ]; then
        export GOCACHE="$(cd "${GO_CACHE_KEPT}" && pwd)"
    else
        export GOCACHE="${WORK}/cache"
    fi
fi

if ! command -v gofmt >/dev/null 2>&1; then
    echo "  SKIP: no gofmt on this host"
elif unformatted="$(cd "${SRC}" && gofmt -l .)" && [ -z "${unformatted}" ]; then
    ok "every file is formatted"
else
    bad "not formatted: ${unformatted}"
fi

if (cd "${SRC}" && go vet ./... >"${WORK}/vet" 2>&1); then
    ok "go vet is clean"
else
    bad "go vet reported problems"; sed 's/^/    /' "${WORK}/vet" | tail -20
fi

if (cd "${SRC}" && go test -race -count=1 ./... >"${WORK}/race" 2>&1); then
    ok "the unit tests pass under the race detector"
elif grep -q "race detector is not supported\|-race requires cgo" "${WORK}/race"; then
    if (cd "${SRC}" && go test -count=1 ./... >"${WORK}/test" 2>&1); then
        ok "the unit tests pass (no race detector on this host)"
    else
        bad "the unit tests failed"; sed 's/^/    /' "${WORK}/test" | tail -30
    fi
else
    bad "the unit tests failed"; sed 's/^/    /' "${WORK}/race" | tail -30
fi

if (cd "${PROVISIONING}/caddy" && go list -deps . >"${WORK}/caddy" 2>&1) \
        && grep -qx 'github.com/caddy-dns/cloudflare' "${WORK}/caddy"; then
    ok "the Caddy's packages are the ones its go.sum pins, the Cloudflare module among them"
elif grep -qE 'dial tcp|no such host|i/o timeout|connection refused' "${WORK}/caddy"; then
    echo "  SKIP: the Caddy's packages are not on this host and could not be fetched"
else
    bad "the Caddy's packages do not resolve"; sed 's/^/    /' "${WORK}/caddy" | tail -10
fi

echo "================================"
echo "dns_server_go [safe]"
echo "PASSED: ${pass}   FAILED: ${fail}   ($((pass+fail)) checks)"
[ "${fail}" -eq 0 ]
