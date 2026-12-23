#!/bin/bash
# @joinery-test
# name: tune_postgres_memory
# tier: safe
# parallel: true
# env: any
# needs: []
# timeout: 60
# covers: [maintenance_scripts/sysadmin_tools/tune_postgres_memory.sh, maintenance_scripts/sysadmin_tools/_memory_plan.sh]
#
# tune_postgres_memory.sh sizes PostgreSQL from the machine. This gate pins the
# parallel-worker rule in dry-run mode (nothing is written or restarted):
# max_parallel_workers_per_gather is half the CPUs, capped at 4, and is written
# only where it differs from PostgreSQL's default of 2 — so a 4-5 CPU machine's
# drop-in is unchanged and a re-run there restarts nothing. The CPU count comes
# from a stand-in nproc; a cgroup CPU quota can only lower it. It also pins that
# max_locks_per_transaction goes wherever max_connections does, and nowhere else.

set -u
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../../.." && pwd)"
SCRIPT="$ROOT/maintenance_scripts/sysadmin_tools/tune_postgres_memory.sh"
T=$(mktemp -d)
trap 'rm -rf "${T:?}"' EXIT
passed=0; failed=0

chk() {
    if [ "$2" = "$3" ]; then
        echo "  PASS: $1"; passed=$((passed+1))
    else
        echo "  FAIL: $1 (got '$2', want '$3')"; failed=$((failed+1))
    fi
}

if ! ls /etc/postgresql/*/main >/dev/null 2>&1; then
    echo "  SKIP: no PostgreSQL configuration directory on this machine"
    echo "tune_postgres_memory gate: 0 passed, 0 failed"
    exit 0
fi

# A cgroup quota below the stand-in count would lower it; this gate pins the
# rule, so it needs a machine without one below 16 CPUs.
quota_cap=""
if [ -r /sys/fs/cgroup/cpu.max ]; then
    read -r q p < /sys/fs/cgroup/cpu.max || true
    if [[ "${q:-}" =~ ^[0-9]+$ ]] && [[ "${p:-}" =~ ^[0-9]+$ ]] && [ "$p" -gt 0 ]; then
        quota_cap=$(( (q + p - 1) / p ))
    fi
fi

mkdir -p "$T/bin"
line_for() {
    printf '#!/bin/sh\necho %s\n' "$1" > "$T/bin/nproc"
    chmod +x "$T/bin/nproc" 2>/dev/null || true
    PATH="$T/bin:$PATH" bash "$SCRIPT" --dry-run --ram-mb=2048 2>/dev/null | grep '^max_parallel_workers_per_gather' || echo "none"
}

echo "=== workers per query follow the CPUs ==="
for pair in "1:max_parallel_workers_per_gather = 0" "2:max_parallel_workers_per_gather = 1" \
            "3:max_parallel_workers_per_gather = 1" "4:none" "5:none" \
            "6:max_parallel_workers_per_gather = 3" "7:max_parallel_workers_per_gather = 3" \
            "8:max_parallel_workers_per_gather = 4" "16:max_parallel_workers_per_gather = 4"; do
    n="${pair%%:*}"; want="${pair#*:}"
    if [ -n "$quota_cap" ] && [ "$quota_cap" -lt "$n" ]; then
        echo "  SKIP: $n CPUs (this machine's CPU quota is $quota_cap)"; continue
    fi
    chk "$n CPU(s)" "$(line_for "$n")" "$want"
done

echo "=== the memory lines are untouched by the CPU count ==="
printf '#!/bin/sh\necho 1\n' > "$T/bin/nproc"
chk "shared_buffers from --ram-mb" "$(PATH="$T/bin:$PATH" bash "$SCRIPT" --dry-run --ram-mb=2048 2>/dev/null | grep -c '^shared_buffers = 409MB$')" "1"
chk "dry run writes nothing" "$(PATH="$T/bin:$PATH" bash "$SCRIPT" --dry-run --ram-mb=2048 2>/dev/null | grep -c 'Written\|restarted')" "0"

echo "=== the room for locks is raised where the connections are lowered ==="
both() { grep -E '^max_(connections|locks_per_transaction) = ' | tr '\n' ' '; }
chk "a stated budget of 256 MB: 23 connections, 256 locks each" "$(MEMORY_PLAN_CPUS=16 bash "$SCRIPT" --dry-run --ram-mb=256 2>/dev/null | both)" \
    "max_connections = 23 max_locks_per_transaction = 256 "
mkdir -p "$T/metal/proc"
printf 'MemTotal:        2057216 kB\n' > "$T/metal/proc/meminfo"
if [ "$(id -u)" -eq 0 ] || ( . "$ROOT/maintenance_scripts/sysadmin_tools/_memory_plan.sh"; memory_plan_in_container ); then
    echo "  SKIP: a machine of its own keeps both as packaged (this is a container, or root)"
else
    metal="$(MEMORY_PLAN_ROOT="$T/metal" bash "$SCRIPT" --dry-run 2>/dev/null)"
    chk "a machine of its own keeps both as packaged" "$(printf '%s\n' "$metal" | grep -c '^shared_buffers = ')/$(printf '%s\n' "$metal" | both)" "1/"
fi

echo "=== --reload writes, never restarts (the host converger's mode) ==="
mkdir -p "$T/pg/16/main"
printf "include_dir = 'conf.d'\n" > "$T/pg/16/main/postgresql.conf"
out="$(PG_ETC="$T/pg" PATH="$T/bin:$PATH" bash "$SCRIPT" --reload --ram-mb=2048 2>&1)"
chk "written under the stated directory" "$(grep -c '^shared_buffers = 409MB$' "$T/pg/16/main/conf.d/20-joinery-memory.conf" 2>/dev/null)" "1"
chk "says a changed shared_buffers waits for a restart, and restarts nothing" "$(printf '%s\n' "$out" | grep -c 'waits for the next PostgreSQL restart')/$(printf '%s\n' "$out" | grep -c 'restarted')" "1/0"
chk "a second run writes nothing" "$(PG_ETC="$T/pg" PATH="$T/bin:$PATH" bash "$SCRIPT" --reload --ram-mb=2048 2>&1 | tail -1)" "Already tuned; nothing written."

echo
echo "tune_postgres_memory gate: $passed passed, $failed failed"
[ "$failed" -eq 0 ]
