#!/bin/bash
# @joinery-test
# name: site_agent_hold
# tier: safe
# parallel: true
# env: any
# needs: []
# timeout: 60
# covers: [maintenance_scripts/install_tools/_site_run_spec.sh, maintenance_scripts/sysadmin_tools/recreate_site.sh, maintenance_scripts/sysadmin_tools/site_limits.sh, maintenance_scripts/sysadmin_tools/rebase_site_container.sh, maintenance_scripts/sysadmin_tools/migrate_site_to_code_volumes.sh, maintenance_scripts/install_tools/install.sh]
#
# Stopping a site's container must not take a job of its agent with it. The
# scripts that stop one and keep the site (a replacement, a move to a newer
# PostgreSQL, a rebuild) first take the agent's job lock inside the container
# (site_agent_hold, _site_run_spec.sh), which the agent holds from before it asks
# for a job until the outcome is posted.
#
# What runs in the container is RUN here, by a stand-in engine that moves its two
# folders into a scratch folder. site_refresh_gate.sh holds recreate_site.sh to it,
# and site_limits_gate.sh site_limits.sh.

set -u
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../../.." && pwd)"
SPEC="$ROOT/maintenance_scripts/install_tools/_site_run_spec.sh"
T="$(mktemp -d)"
PIDS=()
trap 'for p in "${PIDS[@]}"; do kill "$p" 2>/dev/null; done; rm -rf "${T:?}"' EXIT
passed=0; failed=0
chk() {
    if [ "$2" = "$3" ]; then echo "  PASS: $1"; passed=$((passed+1))
    else echo "  FAIL: $1 (got '$2', want '$3')"; failed=$((failed+1)); fi
}

mkdir -p "$T/bin" "$T/agent"; export T
LOCK="$T/agent/job.lock"
cat > "$T/bin/docker" <<'EOF'
#!/bin/bash
# exec SITE bash -c SCRIPT NAME ARGS...
[ -f "$T/engine_fails" ] && exit 126
script="${5//\/etc\/joinery-agent/$T/agent}"; script="${script//\/run\/joinery/$T/run}"
exec bash -c "$script" "${@:6}"
EOF
chmod 755 "$T/bin/docker"
export PATH="$T/bin:$PATH" JOINERY_SITE_ENGINE_KIND=docker
. "$SPEC" || { echo "  FAIL: _site_run_spec.sh could not be loaded"; exit 1; }
hold() { site_agent_hold sa "$1"; echo $?; }
free() { flock -n "$LOCK" true && echo free || echo held; }
holder() { cat "$T/run/agent-hold.pid" 2>/dev/null; }

echo "== an agent between two jobs =="
chk "it is held" "$(hold 1)" "0"
PIDS+=("$(holder)")
chk "and stays held after the script that asked has gone" "$(free)" "held"
chk "by a process that ends by itself" "$(tr '\0' ' ' < "/proc/$(holder)/cmdline")" "sleep ${SITE_AGENT_HOLD_SECONDS} "
chk "the lock file is root's alone" "$(stat -c %a "$LOCK")" "600"
FIRST="$(holder)"
chk "held again by a run after one that ended before its stop: at once, and not taken for a job" "$(hold 1)|$(site_agent_hold_or_say sa 1)" "0|"
PIDS+=("$(holder)")
chk "  the earlier hold ended, and the agent still held" "$(kill -0 "$FIRST" 2>/dev/null && echo alive || echo ended)|$(free)" "ended|held"
site_agent_release sa
for _ in $(seq 20); do [ "$(free)" = free ] && break; sleep 0.1; done
chk "released, the agent goes on" "$(free)" "free"

echo "== an agent at work =="
flock "$LOCK" sleep 20 & JOB=$!; PIDS+=("$JOB"); sleep 0.2
chk "with the lock: at work (2)" "$(hold 1)" "2"
chk "a stop that goes ahead says so" "$(site_agent_hold_or_say sa 1 | grep -c "sa's agent has a job in hand")" "1"
pkill -P "$JOB"; wait "$JOB" 2>/dev/null
( flock 8; sleep 0.7 ) 8>>"$LOCK" & sleep 0.2
chk "one that ends within the wait is waited for" "$(hold 5)" "0"
site_agent_release sa
for _ in $(seq 20); do [ "$(free)" = free ] && break; sleep 0.1; done
# An agent from before the lock: its marker names a live joinery-agent.
cp "$(command -v gnusleep || command -v sleep)" "$T/joinery-agent"; "$T/joinery-agent" 20 & OLD=$!; PIDS+=("$OLD"); sleep 0.2
printf '%s\n4242\n' "$OLD" > "$T/agent/job-running"
chk "with only the marker of an older agent: at work (2)" "$(hold 1)|$(free)" "2|free"
rm -f "$LOCK"; mkdir "$LOCK"
chk "  and where the lock cannot be taken" "$(hold 1)" "2"
rmdir "$LOCK"
( sleep 1.2; kill "$OLD" ) &
chk "  one that ends within the wait is waited for" "$(hold 6)" "0"
wait "$OLD" 2>/dev/null; site_agent_release sa
mkdir -p "$T/off"; mv "$LOCK" "$T/off/"; mkdir "$LOCK"; rm -f "$T/run/agent-hold.pid"
chk "no usable lock and nobody at work: no reason to stop, and nothing left running" "$(hold 1)|$(holder)" "0|"
rmdir "$LOCK"; mv "$T/off/job.lock" "$LOCK"
chk "a marker whose agent has gone is not" "$(hold 1)" "0"
site_agent_release sa

echo "== a release ends nothing but the hold =="
sleep 20 & OTHER=$!; PIDS+=("$OTHER"); mkdir -p "$T/run"; echo "$OTHER" > "$T/run/agent-hold.pid"
site_agent_release sa
chk "a process id used again since is left alone" "$(kill -0 "$OTHER" 2>/dev/null && echo alive)" "alive"

echo "== nothing to hold, or nobody to ask =="
mv "$T/agent" "$T/agent.off"
chk "a container with no agent is no reason to stop" "$(hold 1)" "0"
mv "$T/agent.off" "$T/agent"; touch "$T/engine_fails"
chk "a container that cannot be asked says so (1)" "$(hold 1)" "1"
chk "and a stop that goes ahead anyway is not stopped by it" "$(set -e; site_agent_hold_or_say sa 1; echo on)" "on"

echo "== the scripts that stop a container and keep its site =="
line() { grep -n -- "$2" "$1" | head -1 | cut -d: -f1; }
before() { local a b; a="$(line "$1" "$2")"; b="$(line "$1" "$3")"; [ -n "$a" ] && [ -n "$b" ] && [ "$a" -lt "$b" ] && echo yes; }
REB="$ROOT/maintenance_scripts/sysadmin_tools/rebase_site_container.sh"
awk '/^if \[ "\$STAGE" = "swap" \]/{f=1} f{print} f&&/^fi$/{exit}' "$REB" > "$T/swap"
awk '/^if \[ "\$STAGE" = "rollback" \]/{f=1} f{print} f&&/^fi$/{exit}' "$REB" > "$T/rollback"
chk "a move: held before the site's writes stop, and an agent at work refuses it" \
    "$(before "$T/swap" 'site_agent_hold "\$SITE"' 'stop_site_writes ||')|$(grep -c 'has a job in hand; nothing was changed' "$T/swap")" "yes|1"
chk "the rebuilt site's agent is held before its writes stop too" \
    "$(awk '/site_agent_hold_or_say/{h=1} /the rebuilt site.s writes could not be stopped/{print h?"yes":"no"}' "$T/swap")" "yes"
chk "a rollback holds it before the container goes" "$(before "$T/rollback" 'site_agent_hold_or_say' 'site_engine stop')" "yes"
chk "a rebuild by install.sh holds it before its first stop" \
    "$(awk '/is running — stopping it before port check/{f=1} f&&/site_agent_hold_or_say/{print "held"; f=0} f&&/site_engine stop/{print "stopped"; f=0}' "$ROOT/maintenance_scripts/install_tools/install.sh")" "held"
chk "the move onto code volumes holds it before its stop" \
    "$(before "$ROOT/maintenance_scripts/sysadmin_tools/migrate_site_to_code_volumes.sh" '^site_agent_hold_or_say' '^docker stop')" "yes"

echo
echo "passed=$passed failed=$failed"
[ "$failed" -eq 0 ] || exit 1
