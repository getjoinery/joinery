#!/bin/bash
# @joinery-test
# name: sync_daemon_pacing
# tier: safe
# slow: true
# parallel: true
# env: any
# needs: [rust]
# covers: [sync/jd-core/**, sync/jd-crypto/**, sync/jd-daemon/**, sync/jd-platform/**, sync/jd-proto/**, sync/jd-shell/**, sync/jd-sim/**, sync/jd-soak/**, sync/jd-vfs/**, sync/Cargo.toml, sync/Cargo.lock, sync/packaging/windows/resource.rs]
# timeout: 300
#
# The sync daemon's pacing against a server that is down, refusing, or failing
# a download ({repo root}/sync/jd-daemon/): a down server is polled, not
# hammered; a download waiting out its back-off leaves the server and the disk
# alone; a revoked device stops asking until asked to; a sync-now asks again
# for what a refusal was holding. Each runs the real daemon loop against a
# local fake server on a real clock, because the pacing IS the clock, so they
# take tens of seconds (the outage test waits out a 50 s window). They are
# marked ignored in jd-daemon and run here alone, so sync_engine stays fast.
# The two that need a FAT or exFAT drive run only when JD_FAT_DIR is set.
# Shell-gate contract: exit 0 = pass, non-zero = fail.

set -euo pipefail
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
SYNC_DIR="$(cd "$HERE/../../../.." && pwd)/sync"

# A safe-tier gate must NOT pass by absence of its runtime (see
# drive_crypto_gate.sh). The runner's needs:[rust] probe reports a genuinely
# missing toolchain as SKIP; reaching this line without cargo is a failure.
if ! command -v cargo >/dev/null 2>&1; then
	if [ -x "$HOME/.cargo/bin/cargo" ]; then
		export PATH="$HOME/.cargo/bin:$PATH"
	elif [ -x /home/user1/.cargo/bin/cargo ]; then
		export PATH="/home/user1/.cargo/bin:$PATH"
	else
		echo "FAIL: cargo unavailable — cannot build the sync daemon (declare/enforce needs:[rust])"
		exit 1
	fi
fi

# Two ignored tests need a FAT or exFAT drive (JD_FAT_DIR names a folder on
# one), which this box does not have: they run only when it is given, and are
# said to be left out otherwise.
fat=()
if [ -z "${JD_FAT_DIR:-}" ]; then
	fat=(--skip a_sync_folder_on_a_fat_drive_is_never_synced --skip a_folder_on_a_fat_or_exfat_drive_is_refused)
fi

nice -n 19 cargo test -p jd-daemon --lib --manifest-path "$SYNC_DIR/Cargo.toml" --quiet -- --ignored "${fat[@]}"

[ ${#fat[@]} -gt 0 ] && echo "sync daemon pacing gate: the two FAT drive tests were left out (no JD_FAT_DIR)"
echo "sync daemon pacing gate: jd-daemon real-clock tests green"
