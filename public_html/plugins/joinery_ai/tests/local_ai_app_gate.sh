#!/bin/bash
# @joinery-test
# name: joinery_local_ai_app
# tier: safe
# slow: true
# parallel: true
# env: any
# needs: [rust]
# covers: [sync/jla/**, sync/jd-platform/**]
# timeout: 300
#
# The Joinery Local AI app's own tests ({repo root}/sync/jla): a site address
# reduced to its origin, a model pin refused unless complete, and a Hugging
# Face download that resumes after a dropped connection and is put in Ollama's
# blob folder only when its SHA-256 matches the pin (a loopback file server
# stands in for the CDN). The app end to end against this site is
# paired_host_app_test.php.
# Shell-gate contract: exit 0 = pass, non-zero = fail.

set -euo pipefail
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
SYNC_DIR="$(cd "$HERE/../../../.." && pwd)/sync"

if ! command -v cargo >/dev/null 2>&1; then
	if [ -x "$HOME/.cargo/bin/cargo" ]; then
		export PATH="$HOME/.cargo/bin:$PATH"
	elif [ -x /home/user1/.cargo/bin/cargo ]; then
		export PATH="/home/user1/.cargo/bin:$PATH"
	else
		echo "FAIL: cargo unavailable — cannot build the app (declare/enforce needs:[rust])"
		exit 1
	fi
fi

# The app refuses a download that would not leave 6 GB free, and the tests ask
# the real drive. /tmp is in memory on most machines and too small for that, so
# their folders go on the disk the tree is on.
SCRATCH_BASE="$(dirname "$SYNC_DIR")/cache/tests"
mkdir -p "$SCRATCH_BASE"
TMPDIR="$(mktemp -d "$SCRATCH_BASE/local_ai_app.XXXXXX")"
export TMPDIR
trap 'rm -rf "$TMPDIR"' EXIT

nice -n 19 cargo test -p jla --manifest-path "$SYNC_DIR/Cargo.toml" --quiet
echo "Joinery Local AI app gate: green"
