#!/bin/bash
# @joinery-test
# name: site_limits
# tier: safe
# parallel: true
# env: any
# needs: []
# timeout: 60
# covers: [maintenance_scripts/sysadmin_tools/site_limits.sh, maintenance_scripts/install_tools/_site_run_spec.sh, maintenance_scripts/install_tools/install.sh]
#
# A site's memory, CPU ceiling and disk allowance changed without a rebuild
# (specs/multi_tenant_docker_hosts.md WP6), with docker and the disk pool
# stubbed and the run spec in a scratch root:
#
#   - each value is a figure, none, or keep; keep leaves the spec's;
#   - memory and CPU go to docker update on the running container (swap held
#     to the memory figure) and into the run spec; the container restarts only
#     when its memory changed;
#   - the disk allowance goes to docker_disk_pool.sh allow, none to release;
#   - refused (exit 2, nothing done): a container that is not install.sh's, a
#     site with no run spec, a value install.sh would refuse, a CPU ceiling
#     above the host's, lifting a running container's memory or CPU, an
#     allowance on a host with no pool;
#   - install.sh site-limits runs it, keep for every flag left out.
#
# Run on a real host (mt-wp4-scratch, 2026-10-07): see the spec.

set -u
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
ROOT_DIR="$(cd "$HERE/../../.." && pwd)"
SCRIPT="$ROOT_DIR/maintenance_scripts/sysadmin_tools/site_limits.sh"
INSTALL="$ROOT_DIR/maintenance_scripts/install_tools/install.sh"

passed=0; failed=0
chk() {
    if [ "$2" = "$3" ]; then echo "  PASS: $1"; passed=$((passed + 1))
    else echo "  FAIL: $1 (got '$2', want '$3')"; failed=$((failed + 1)); fi
}

T="$(mktemp -d)"
trap 'rm -rf "$T"' EXIT
mkdir -p "$T/bin" "$T/tools" "$T/root/etc/joinery/sites/sitea"
cp "$ROOT_DIR/maintenance_scripts/install_tools/_site_run_spec.sh" "$T/tools/"
export GATE_LOG="$T/log" GATE_POOL="$T/pool"
cat > "$T/tools/docker_disk_pool.sh" <<'STUB'
#!/bin/bash
echo "pool $*" >> "$GATE_LOG"
[ "$1" = can-cap ] && { [ -f "$GATE_POOL" ] && exit 0; echo 'docker_disk_pool: this host has no disk pool' >&2; exit 1; }
exit 0
STUB
cat > "$T/bin/docker" <<'STUB'
#!/bin/bash
case "$1" in
    inspect) case "${@: -1}" in sitea|nospec) echo "SITENAME=${@: -1}" ;; other) echo "SITENAME=sitea" ;; *) exit 1 ;; esac ;;
    info) echo 2 ;;
    update|restart) echo "docker $*" >> "$GATE_LOG"; [ "$1" = restart ] && [ -f "$GATE_LOG.no_restart" ] && exit 1; exit 0 ;;
    exec) echo "docker exec $2 ${6:-}" >> "$GATE_LOG"; [ ! -f "$GATE_LOG.at_work" ] || exit 75 ;;
esac
STUB
# What the restart may take, noted on its way to the real timeout; and the host's limits unit.
printf '#!/bin/bash\n[ "$3" = restart ] && echo "$1" >> "$GATE_LOG.waits"\nexec /usr/bin/timeout "$@"\n' > "$T/bin/timeout"
printf '#!/bin/bash\necho "systemctl $*" >> "$GATE_LOG"\n' > "$T/bin/systemctl"
chmod 755 "$T/bin/docker" "$T/bin/timeout" "$T/bin/systemctl" "$T/tools/docker_disk_pool.sh"
mkdir -p "$T/etc/systemd/system"
SPEC="$T/root/etc/joinery/sites/sitea/run_spec"
reset() {
    printf 'spec_version=2\nhostname=sitea\nrestart=unless-stopped\nmemory=512m\ncpus=0.5\npids_limit=512\ndisk=1G\n' > "$SPEC"
    : > "$T/log"; touch "$T/pool"
}
run() { PATH="$T/bin:$PATH" JOINERY_SITE_STATE_ROOT="$T/root" SITE_LIMITS_TOOLS="$T/tools" SITE_LIMITS_ETC="$T/etc" bash "$SCRIPT" "$@"; }
key() { sed -n "s/^$1=//p" "$SPEC"; }
# The host's CPU count (run_spec_host_cpus, docker info) is the stub's: 2.

echo "=== changes ==="
reset
out="$(run sitea 768m keep 2G)"; rc=$?
chk "memory and disk changed: exit 0, done" "$rc|$(grep -c '"done":true' <<< "$out")" "0|1"
chk "memory goes to docker update, swap held to it" "$(grep -c '^docker update --memory=768m --memory-swap=768m sitea$' "$T/log")" "1"
chk "the allowance goes to the disk pool" "$(grep -c '^pool allow sitea 2G$' "$T/log")" "1"
chk "the run spec records both, and keeps the CPU ceiling" "$(key memory)|$(key cpus)|$(key disk)" "768m|0.5|2G"
chk "the memory change restarts the site" "$(grep -c '^docker restart sitea$' "$T/log")|$(grep -c '"restarted":true' <<< "$out")" "1|1"
chk "its agent is held between two jobs before that restart" "$(grep -E '^docker (exec|restart)' "$T/log" | tr '\n' '|')" "docker exec sitea joinery-agent-hold|docker restart sitea|"
chk "the restart may take two minutes, and a host without outbound limits starts nothing" "$(cat "$T/log.waits")|$(grep -c '^systemctl' "$T/log")" "120|0"
reset; : > "$T/etc/systemd/system/joinery-limits.service"
run sitea 768m keep keep >/dev/null
chk "a host with them puts them back after the restart" "$(grep -E '^(docker restart|systemctl)' "$T/log" | tr '\n' '|')" "docker restart sitea|systemctl start joinery-limits.service|"
rm -f "$T/etc/systemd/system/joinery-limits.service"
chk "the object says what is in force" "$(grep -o '"memory":"[^"]*","cpus":"[^"]*","disk":"[^"]*"' <<< "$out")" '"memory":"768m","cpus":"0.5","disk":"2G"'
reset; touch "$T/log.at_work"
# Both streams, as the agent keeps them (its script.go).
out="$(run sitea 768m keep keep 2>&1)"
chk "an agent at work does not stop it: restarted, and all it prints is one JSON object that says so" \
    "$(grep -c '^docker restart sitea$' "$T/log")|$(python3 -c 'import json,sys; o=json.load(sys.stdin); print(o["restarted"], o["agent_job_cut_off"])' <<< "$out")" "1|True True"
rm -f "$T/log.at_work"; reset; touch "$T/log.no_restart"
out="$(run sitea 768m keep keep)"
chk "a restart that failed is reported, and the agent goes on" \
    "$(grep -c '"restarted":false.*"agent_job_cut_off":false' <<< "$out")|$(grep -E '^docker (exec|restart)' "$T/log" | tr '\n' '|')" "1|docker exec sitea joinery-agent-hold|docker restart sitea|docker exec sitea joinery-agent-release|"
rm -f "$T/log.no_restart"; reset
out="$(run sitea keep 1.0 keep)"
chk "a CPU change alone: docker update --cpus, no restart" "$(grep -c '^docker update --cpus=1.0 sitea$' "$T/log")|$(grep -c restart "$T/log")|$(key cpus)" "1|0|1.0"
reset
out="$(run sitea keep keep keep)"
chk "keep for all: nothing changed" "$(grep -c '"done":true' <<< "$out")|$(grep -c -e '^docker' -e '^pool allow' -e '^pool release' "$T/log")" "1|0"
reset
out="$(run sitea keep keep none)"
chk "disk none: released, and the spec's line emptied" "$(grep -c '^pool release sitea$' "$T/log")|$(key disk)" "1|"

echo "=== refusals ==="
refused() {  # LABEL ARGS...
    local label="$1"; shift
    reset
    local o; o="$(run "$@" 2>&1)"; local r=$?
    chk "refused: $label" "$r|$(grep -c '^docker \(update\|restart\)' "$T/log")|$(key memory)$(key cpus)$(key disk)" "2|0|512m0.51G"
}
refused "a container that is not a site" nosuch keep keep keep
refused "a container whose SITENAME is another's" other keep keep keep
refused "a site with no run spec" nospec 1g keep keep
refused "a name that is not one" 'a;b' keep keep keep
refused "a memory size Docker would not take" sitea 1x keep keep
refused "a CPU ceiling that is not one" sitea keep 1.x keep
refused "a CPU ceiling above the host's" sitea keep 64 keep
refused "a disk size that is not one" sitea keep keep 4
refused "lifting a running container's memory" sitea none keep keep
refused "lifting a running container's CPU ceiling" sitea keep none keep
mkdir -p "$T/etc/joinery/sites/sitea"; : > "$T/etc/joinery/sites/sitea/held"
refused "a site held stopped: a new memory figure would start it" sitea 768m keep keep
refused "nor its CPU ceiling or disk" sitea keep 1.0 2G
reset; o="$(run sitea 768m keep keep 2>&1)"
chk "and it says so, with how to start it" "$(grep -c 'sitea is held stopped (hold_container); start it with hold_container' <<< "$o")" "1"
rm -f "$T/etc/joinery/sites/sitea/held"
reset; rm -f "$T/pool"
o="$(run sitea keep keep 2G 2>&1)"; r=$?
chk "refused: an allowance on a host with no disk pool" "$r|$(grep -c 'no disk pool' <<< "$o")|$(key disk)" "2|1|1G"

echo "=== on the site container engine: podman updates and restarts it, never docker ==="
cp "$ROOT_DIR/maintenance_scripts/install_tools/_site_engine.sh" "$T/tools/"
cat > "$T/bin/podman" <<'STUB'
#!/bin/bash
case "$1" in
    inspect) case "${@: -1}" in sitea|nospec) echo "SITENAME=${@: -1}" ;; other) echo "SITENAME=sitea" ;; *) exit 1 ;; esac ;;
    info) echo 2 ;;
    update|restart) echo "podman $*" >> "$GATE_LOG" ;;
esac
STUB
printf '#!/bin/bash\necho "docker $*" >> "%s/direct"\nexit 1\n' "$T" > "$T/bin/docker"
chmod 755 "$T/bin/podman" "$T/bin/docker"
reset
out="$(JOINERY_SITE_ENGINE_KIND=podman run sitea 768m keep keep)"; rc=$?
chk "done, the new memory in force, restarted" "$rc|$(grep -c '"done":true' <<< "$out")|$(grep -c '"memory":"768m"' <<< "$out")|$(grep -c '"restarted":true' <<< "$out")|$(key memory)" "0|1|1|1|768m"
chk "podman was asked update with swap held to it, then restart" "$(grep '^podman' "$T/log" | tr '\n' '|')" "podman update --memory=768m --memory-swap=768m sitea|podman restart sitea|"
chk "nothing reached docker" "$([ -s "$T/direct" ] && cat "$T/direct" || echo none)" "none"

echo "=== install.sh site-limits ==="
chk "the command runs site_limits.sh with keep for each flag left out" \
    "$(grep -c 'local site="" memory=keep cpus=keep disk=keep' "$INSTALL")|$(grep -c 'sysadmin_tools/site_limits.sh" "$site" "$memory" "$cpus" "$disk"' "$INSTALL")" "1|1"

echo
echo "RESULT: ${passed} passed, ${failed} failed"
[ "$failed" -eq 0 ]
