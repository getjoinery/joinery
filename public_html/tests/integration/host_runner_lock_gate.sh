#!/bin/bash
# @joinery-test
# name: host_runner_lock
# tier: safe
# slow: true
# parallel: true
# env: any
# needs: []
# timeout: 120
# covers: [maintenance_scripts/install_tools/_plugin_installers_start.sh, maintenance_scripts/install_tools/install_host_converger.sh, maintenance_scripts/install_tools/_kernel_settings.sh]
#
# The host installers runner holds one kernel lock for the whole of every
# run, taken before anything changes the host (specs/agent_tier1_recipes.md,
# the runner lock). Driven against a temporary site tree as an unprivileged
# user, the way host_converger_gate.sh drives it: the real installers skip
# without root, and two of them are replaced in the fixture by stubs that
# sleep or echo, so a run's timing and transcript are deterministic. Pinned:
# two runners started together, the second waits and runs after the first,
# its record replacing the first's; a holder that outlives the wait is named
# (the wait is shortened by JOINERY_LOCK_WAIT_SECONDS, which root ignores);
# the lock file carries the holder's pid and start time; a record the runner
# cannot read is reported as unknown; --only=bogus is refused with exit 2
# and runs nothing; --only=<core installer> runs exactly that one, prints its
# transcript, and touches neither the converge stamp nor the last-run file;
# a full run still carries out queued root requests under the one lock; and
# the timer's oneshot service bounds a hung run with TimeoutStartSec; and a
# --when-changed tick does nothing while the site's upgrade holds its lock; and a
# run the lock's holder starts itself exits at once instead of waiting.

set -u
# This box's own apt must not hold a tick here.
export JOINERY_PACKAGE_RUN=no
TOOLS="$(cd "$(dirname "${BASH_SOURCE[0]}")/../../.." && pwd)/maintenance_scripts/install_tools"
RUNNER="$TOOLS/_plugin_installers_start.sh"
INSTALLER="$TOOLS/install_host_converger.sh"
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

# The same fixture host_converger_gate.sh builds: a site tree with its own
# install_tools, because that is where the runner resolves its installers.
mkdir -p "$T/public_html/plugins" "$T/public_html/utils" "$T/config" "$T/cache" "$T/maintenance_scripts/install_tools"
cp "$TOOLS"/*.sh "$T/maintenance_scripts/install_tools/" 2>/dev/null || true
echo 0.8.391 > "$T/public_html/VERSION"
echo '<?php' > "$T/config/Globalvars_site.php"
FT="$T/maintenance_scripts/install_tools"
LOCK="$T/cache/host_installers.lock"          # where an unprivileged run locks
STAMP="$T/cache/host_converger.stamp"
LAST="$T/cache/host_converger.last"

# Two core installers replaced by stubs. The first in the list sleeps, so a
# second runner started beside the first finds the lock held; another echoes
# its arguments, so --only's transcript can be read exactly.
cat > "$FT/install_agent.sh" <<STUB
#!/usr/bin/env bash
date +%s%N >> "$T/agent.starts"
sleep "\$(cat "$T/agent.sleep" 2>/dev/null || echo 0)"
date +%s%N >> "$T/agent.ends"
echo "stub-agent \$1"
STUB
cat > "$FT/install_parser_jail.sh" <<'STUB'
#!/usr/bin/env bash
echo "stub-parser-jail $1 $2"
STUB
chmod 755 "$FT/install_agent.sh" "$FT/install_parser_jail.sh"
# The stub sleeps only while a case needs a run holding the lock (three
# seconds, against a one-second wait); every other run is immediate.
echo 3 > "$T/agent.sleep"
SITENAME="$(basename "$T")"

echo "== the runner parses and the lock sits above the first change to the host =="
chk "runner parses" "$(bash -n "$RUNNER" && echo ok)" "ok"
LOCK_AT="$(grep -n '^if ! flock -w "\${LOCK_WAIT_SECONDS}" 9; then' "$RUNNER" | head -1 | cut -d: -f1)"
REFUSE_AT="$(grep -n '^TREE_REFUSAL="$(tree_refusal)"$' "$RUNNER" | cut -d: -f1)"
FIRST_READ_AT="$(grep -nE '^[^#]*(\. |bash )"\$\{TOOLS_DIR\}/' "$RUNNER" | head -1 | cut -d: -f1)"
REFRESH_AT="$(grep -n '^refresh_converger_entry$' "$RUNNER" | cut -d: -f1)"
PERMS_AT="$(grep -n '^apply_tree_permissions$' "$RUNNER" | cut -d: -f1)"
ONLY_AT="$(grep -n '^if \[\[ -n "\${ONLY_INSTALLER}" \]\]; then' "$RUNNER" | cut -d: -f1)"
chk "whose the tree is, is settled before a line of it is read" "$( [ -n "$REFUSE_AT" ] && [ -n "$FIRST_READ_AT" ] && [ "$REFUSE_AT" -lt "$FIRST_READ_AT" ] && echo yes )" "yes"
chk "the lock is taken before the entry-point refresh" "$( [ -n "$LOCK_AT" ] && [ "$LOCK_AT" -lt "$REFRESH_AT" ] && echo yes )" "yes"
chk "and before the permissions sweep" "$( [ "$LOCK_AT" -lt "$PERMS_AT" ] && echo yes )" "yes"
chk "--only runs before the entry-point refresh, which it must not do" "$( [ -n "$ONLY_AT" ] && [ "$ONLY_AT" -lt "$REFRESH_AT" ] && echo yes )" "yes"
# One lock the runner holds: the queue's own is gone, descriptor 9 is already
# held. The only other flocks are non-blocking probes on descriptor 8: of the
# upgrade's lock, and in --remove-site of the caller's lock (held by an
# ancestor, so a fresh descriptor must be refused it). The run unlocks it in
# one place, as the last thing of every exit after it was taken.
chk "exactly one lock the runner holds" "$(grep '^[^#]*flock ' "$RUNNER" | grep -c -v 'flock -n 8 8<"\${UPGRADE_LOCK}"\|flock -n 8 2>/dev/null\|flock -u 9')" "1"
chk "which it gives up in one place, last on every exit" "$(grep -c '^[^#]*flock -u 9' "$RUNNER")|$(grep -E "^\s*trap .* EXIT" "$RUNNER" | grep -vc "; runner_lock_release' EXIT$")" "1|0"
chk "the two probes never block" "$(grep '^[^#]*flock ' "$RUNNER" | grep -c 'flock -n 8 ')" "2"
chk "and it waits, bounded" "$(grep -c '^if ! flock -w "\${LOCK_WAIT_SECONDS}" 9; then$' "$RUNNER")" "1"
# The wait is compiled: minutes, long enough for a full converge or an
# upgrade's installer run, and far under the service's hour.
WAIT="$(sed -n 's/^LOCK_WAIT_SECONDS=\([0-9]*\)$/\1/p' "$RUNNER")"
chk "the compiled wait is minutes, under the service's hour" "$( [ -n "$WAIT" ] && [ "$WAIT" -ge 120 ] && [ "$WAIT" -lt 3600 ] && echo yes )" "yes"
chk "JOINERY_LOCK_WAIT_SECONDS is ignored by root, and root says so" "$(grep -c 'JOINERY_LOCK_WAIT_SECONDS is set but this is root - hook ignored' "$RUNNER")" "1"
chk "the queue phase takes no lock of its own" "$(sed -n '/^run_root_requests() {/,/^}$/p' "$RUNNER" | grep -c 'flock\|exec 9\|\.runner\.lock')" "0"
# A fixed descriptor below 10, opened for APPEND (write mode would truncate
# the holder's record before a busy run could read it), and no redirection on
# the exec (`exec 9>>f 2>/dev/null` silences the whole shell for good).
chk "descriptor 9, append mode, no redirection on the exec" "$(grep -c '^if ! exec 9>>"\${LOCK_FILE}"; then$' "$RUNNER")" "1"
chk "root locks outside the tree, where only root can create" "$(grep -c '^    LOCK_DIR="/run/joinery"$' "$RUNNER")" "1"
chk "per site, by name" "$(grep -c '^    LOCK_FILE="\${LOCK_DIR}/host-installers.\${SITENAME}.lock"$' "$RUNNER")" "1"
chk "an unprivileged run locks in the site's cache" "$(grep -c '^    LOCK_FILE="\${SITE_ROOT}/cache/host_installers.lock"$' "$RUNNER")" "1"
# The record is written in place: a temp-and-rename would leave the flock on
# an inode nobody opens again.
chk "the holder record is written in place, never renamed in" "$(sed -n '/^if ! flock -w/,/^# --- cron sees what this run wrote/p' "$RUNNER" | grep -c 'mv ')" "0"

echo "== two runners started together: the second waits and runs after the first =="
# The compiled wait, not the hook: this is what root does. The first holds the
# lock for the three seconds its stub sleeps; the second waits that out and
# then does a full run of its own.
rm -f "$LOCK" "$T/agent.starts" "$T/agent.ends"
bash "$RUNNER" --site-root="$T" > "$T/first.out" 2>&1 &
FIRST=$!
# Wait for the first to have taken the lock and written its record.
for _ in $(seq 1 40); do
    [ -f "$LOCK" ] && [ "$(wc -l < "$LOCK")" -ge 2 ] && break
    sleep 0.05
done
chk "the first's record is in place while it runs" "$(sed -n 1p "$LOCK")" "$FIRST"
bash "$RUNNER" --site-root="$T" > "$T/second.out" 2>&1 &
SECOND=$!
wait "$SECOND"; rc=$?
wait "$FIRST"
chk "the second exits 0" "$rc" "0"
chk "and never called the lock busy" "$(grep -c 'holds the lock' "$T/second.out")" "0"
CORE_COUNT="$(sed -n 's/^CORE_INSTALLERS="\([^"]*\)".*/\1/p' "$RUNNER" | wc -w)"
chk "the first ran them all" "$(grep -c 'core installers: running' "$T/first.out")" "$CORE_COUNT"
chk "and so did the second, after waiting" "$(grep -c 'core installers: running' "$T/second.out")" "$CORE_COUNT"
chk "including the one that slept, in each" "$(cat "$T/first.out" "$T/second.out" | grep -c "^stub-agent ${SITENAME}$")" "2"
chk "the second's installer started only after the first's had ended" "$( [ "$(sed -n 2p "$T/agent.starts")" -gt "$(sed -n 1p "$T/agent.ends")" ] && echo yes )" "yes"
chk "two runs, two starts" "$(wc -l < "$T/agent.starts")" "2"

echo "== the lock file carries the holder's pid and start time =="
chk "two lines" "$(wc -l < "$LOCK")" "2"
chk "the first is the pid of the run that held it last: the second's, replacing the first's" "$(sed -n 1p "$LOCK")" "$SECOND"
SINCE="$(sed -n 2p "$LOCK")"
chk "the second is a unix time" "$( [[ "$SINCE" =~ ^[0-9]+$ ]] && echo yes )" "yes"
chk "from the last two minutes" "$( [ $(( $(date -u +%s) - SINCE )) -lt 120 ] && echo yes )" "yes"

echo "== a holder that outlives the wait is named =="
# The hook shortens the wait to a second; the first's stub sleeps three. Only
# when the wait runs out does the second print who holds the lock, and it
# records nothing.
rm -f "$LAST"
bash "$RUNNER" --site-root="$T" > "$T/first.out" 2>&1 &
FIRST=$!
for _ in $(seq 1 40); do
    [ "$(sed -n 1p "$LOCK" 2>/dev/null)" = "$FIRST" ] && break
    sleep 0.05
done
second=$(JOINERY_LOCK_WAIT_SECONDS=1 bash "$RUNNER" --site-root="$T" 2>&1); rc=$?
chk "the second exits 0" "$rc" "0"
chk "and says another run holds the lock" "$(echo "$second" | grep -c 'host installers: another run holds the lock (pid')" "1"
chk "naming the first's pid" "$(echo "$second" | grep -c "(pid ${FIRST} since ")" "1"
chk "with its start time in UTC, and how long it waited" "$(echo "$second" | grep -Ec "since [0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2} UTC\) - waited 1s, leaving it to that one$")" "1"
chk "and that is its only line" "$(echo "$second" | wc -l)" "1"
chk "it ran no installer" "$(echo "$second" | grep -c 'core installers: running')" "0"
# The second recorded nothing: no last-run file from a run that did not run.
chk "the second recorded no last run" "$(test -e "$LAST" && echo recorded || echo none)" "none"
chk "the first's record is untouched" "$(sed -n 1p "$LOCK")" "$FIRST"
wait "$FIRST"
echo 0 > "$T/agent.sleep"
chk "the first ran them all regardless" "$(grep -c 'core installers: running' "$T/first.out")" "$CORE_COUNT"

echo "== a record the runner cannot read is reported as unknown, never guessed =="
# Something else holds the file with garbage in it (or the holder is between
# truncating and writing): the message says unknown rather than parsing it.
# It holds on until told to let go (or for 30 s), so a slow box changes nothing.
rm -f "$T/let_go"
( exec 9>>"$LOCK"; flock 9; printf 'not a pid\n' > "$LOCK"; for _ in $(seq 1 300); do [ -e "$T/let_go" ] && break; sleep 0.1; done ) &
HOLDER=$!
for _ in $(seq 1 100); do [ "$(cat "$LOCK" 2>/dev/null)" = "not a pid" ] && break; sleep 0.05; done
second=$(JOINERY_LOCK_WAIT_SECONDS=1 bash "$RUNNER" --site-root="$T" 2>&1); rc=$?
chk "exits 0" "$rc" "0"
chk "and says holder unknown" "$(echo "$second" | grep -c 'another run holds the lock (holder unknown) - waited 1s, leaving it to that one')" "1"
touch "$T/let_go"
wait "$HOLDER"

echo "== a run the holder starts itself exits at once, waiting for nothing =="
# The host converger holds the lock while it carries out a root request; an
# upgrade request runs the runner again as its child, with descriptor 9
# inherited. That run can never take the lock, so it must say so and leave at
# once rather than wait out the bound (here 30 s) and do nothing.
rm -f "$LAST"
start=$(date +%s)
nested=$( exec 9>>"$LOCK"; flock 9; JOINERY_LOCK_WAIT_SECONDS=30 bash "$RUNNER" --site-root="$T" 2>&1 ); rc=$?
took=$(( $(date +%s) - start ))
chk "exits 0" "$rc" "0"
chk "says the run that started it holds the lock" "$(echo "$nested" | grep -c 'the run that started this one holds the runner lock, so this run does nothing')" "1"
chk "without waiting" "$( [ "$took" -lt 10 ] && echo prompt || echo "waited ${took}s")" "prompt"
chk "it ran no installer" "$(echo "$nested" | grep -c 'core installers: running')" "0"
chk "and recorded no last run" "$(test -e "$LAST" && echo recorded || echo none)" "none"

echo "== a child that says it was handed on is still refused =="
# JOINERY_CONVERGER_REEXEC marks the refreshed copy a run execs into, which
# keeps the lock as its own. A child that sets it is a different process: the
# lock's record names its holder, not the child, so the child still leaves.
rm -f "$LAST"
nested=$( exec 9>>"$LOCK"; flock 9; printf '%s\n%s\n' "$BASHPID" "$(date +%s)" > "$LOCK"; JOINERY_CONVERGER_REEXEC=1 JOINERY_LOCK_WAIT_SECONDS=30 bash "$RUNNER" --site-root="$T" 2>&1 ); rc=$?
chk "exits 0" "$rc" "0"
chk "says the run that started it holds the lock" "$(echo "$nested" | grep -c 'the run that started this one holds the runner lock, so this run does nothing')" "1"
chk "it ran no installer" "$(echo "$nested" | grep -c 'core installers: running')" "0"

echo "== --only=bogus is refused with exit 2 and runs nothing =="
rm -f "$LOCK" "$STAMP" "$LAST"
out=$(bash "$RUNNER" --only=bogus.sh --site-root="$T" 2>&1); rc=$?
chk "exit 2" "$rc" "2"
chk "says it is not a core installer, naming the list" "$(echo "$out" | grep -c 'host installers: --only=bogus.sh is not a core installer (one of: install_agent.sh')" "1"
chk "runs nothing" "$(echo "$out" | grep -c 'core installers:\|stub-')" "0"
chk "and never took the lock" "$(test -e "$LOCK" && echo taken || echo untouched)" "untouched"
# A path, a name with the right suffix but outside the list, an empty name.
out=$(bash "$RUNNER" "--only=../install_agent.sh" --site-root="$T" 2>&1); rc=$?
chk "a path is refused" "$rc" "2"
out=$(bash "$RUNNER" --only=fix_permissions.sh --site-root="$T" 2>&1); rc=$?
chk "a real script that is not a core installer is refused" "$rc" "2"
out=$(bash "$RUNNER" --only= --site-root="$T" 2>&1); rc=$?
chk "an empty name is refused" "$rc" "2"
out=$(bash "$RUNNER" --only=install_agent.sh --when-changed --site-root="$T" 2>&1); rc=$?
chk "--only with --when-changed is refused: two modes" "$rc" "2"
chk "and says so" "$(echo "$out" | grep -c 'different modes - refused')" "1"
chk "none of those touched the lock" "$(test -e "$LOCK" && echo taken || echo untouched)" "untouched"

echo "== --only=<core installer> runs exactly that one and nothing else =="
printf 'stamp-before\n' > "$STAMP"
printf '1700000000 converged\n' > "$LAST"
mkdir -p "$T/cache/root_requests"
REQ="$T/cache/root_requests/$(date -u +%s)-aaaaaaaa.json"
printf '{"kind":"write_agent_files","args":{},"requested_at":%s}\n' "$(date -u +%s)" > "$REQ"
out=$(bash "$RUNNER" --only=install_parser_jail.sh --site-root="$T" 2>&1); rc=$?
chk "exit 0" "$rc" "0"
chk "one installer ran" "$(echo "$out" | grep -c 'core installers: running')" "1"
chk "the one asked for" "$(echo "$out" | grep -c 'core installers: running install_parser_jail.sh')" "1"
chk "with the same two arguments the full run passes" "$(echo "$out" | grep -c "^stub-parser-jail ${SITENAME} ${T}$")" "1"
chk "and the same ok line" "$(echo "$out" | grep -c 'core installers: install_parser_jail.sh: ok')" "1"
chk "the transcript is those three lines and the time it took" "$(echo "$out" | wc -l)" "4"
chk "  the time on a line of its own, last" "$(echo "$out" | tail -1 | grep -cE '^core installers: install_parser_jail\.sh took [0-9]+\.[0-9]s$')" "1"
chk "the converge stamp is untouched" "$(cat "$STAMP")" "stamp-before"
chk "the last-run file is untouched" "$(cat "$LAST")" "1700000000 converged"
chk "no plugin installers, no certificate summary, no key file" "$(echo "$out" | grep -c 'plugin installers:\|certificates:\|release key:')" "0"
chk "a queued root request is left where it was" "$(test -f "$REQ" && echo queued || echo gone)" "queued"
chk "the lock was taken and records this run" "$( [[ "$(sed -n 1p "$LOCK")" =~ ^[0-9]+$ ]] && echo yes )" "yes"
rm -f "$REQ"

# An installer that fails under --only is reported, and the exit stays 0: the
# caller reads the transcript and verifies the aspect, never this code.
cat > "$FT/render_vhost.sh" <<'STUB'
#!/usr/bin/env bash
echo "stub-vhost failing"
exit 1
STUB
chmod 755 "$FT/render_vhost.sh"
out=$(bash "$RUNNER" --only=render_vhost.sh --site-root="$T" 2>&1); rc=$?
chk "a failing installer still exits 0 under --only" "$rc" "0"
chk "and is reported as failed" "$(echo "$out" | grep -c 'core installers: WARNING - render_vhost.sh failed')" "1"

# --only holds the same lock: a full run started beside it, with a wait
# shorter than the --only run, says busy and names it.
cat > "$FT/render_vhost.sh" <<'STUB'
#!/usr/bin/env bash
sleep 3
echo "stub-vhost"
STUB
bash "$RUNNER" --only=render_vhost.sh --site-root="$T" > "$T/only.out" 2>&1 &
ONLY_PID=$!
for _ in $(seq 1 40); do
    [ "$(sed -n 1p "$LOCK" 2>/dev/null)" = "$ONLY_PID" ] && break
    sleep 0.05
done
second=$(JOINERY_LOCK_WAIT_SECONDS=1 bash "$RUNNER" --site-root="$T" 2>&1); rc=$?
chk "a full run beside an --only run exits 0" "$rc" "0"
chk "naming the --only run as the holder" "$(echo "$second" | grep -c "(pid ${ONLY_PID} since ")" "1"
wait "$ONLY_PID"

echo "== the core loop and --only run one body =="
chk "one function runs a core installer" "$(grep -c '^run_core_installer() {' "$RUNNER")" "1"
chk "the loop calls it" "$(sed -n '/^for CORE_INSTALLER in \${INSTALLER_SET}; do/,/^done$/p' "$RUNNER" | grep -c 'run_core_installer "\${CORE_INSTALLER}"')" "1"
chk "over the core set on a site, the host set on a machine" "$(grep -c '^INSTALLER_SET="\${CORE_INSTALLERS}"$\|^\[\[ "\${MACHINE}" == "0" \]\] || INSTALLER_SET="\${HOST_INSTALLERS}"$' "$RUNNER")" "2"
chk "and so does --only" "$(sed -n '/^if \[\[ -n "\${ONLY_INSTALLER}" \]\]; then/,/^fi$/p' "$RUNNER" | grep -c 'run_core_installer "\${ONLY_INSTALLER}"')" "1"
chk "the trust check lives in that one body" "$(sed -n '/^run_core_installer() {/,/^}$/p' "$RUNNER" | grep -c 'installer_is_trusted "\${path}"')" "1"
chk "and nowhere else runs a core installer" "$(grep -c 'bash "\${path}" "\${installer_args\[@\]}"\|bash "\${CORE_PATH}"' "$RUNNER")" "1"

echo "== a full run still carries out root requests, under the one lock =="
# run_root_requests is root-only; the root gates are stripped the way
# host_converger_gate.sh strips them, and the entry-point refresh is pointed
# at nothing.
sed 's/\[\[ "$(id -u)" == "0" \]\] || return 0//' "$RUNNER" > "$T/nogate.sh"
printf '<?php\necho "kind=" . ($argv[1] ?? "") . "\\n";\nexit(0);\n' > "$T/public_html/utils/root_request.php"
mkdir -p "$T/letsencrypt" "$T/sites"
REQ="$T/cache/root_requests/$(date -u +%s)-bbbbbbbb.json"
printf '{"kind":"write_agent_files","args":{},"requested_at":%s}\n' "$(date -u +%s)" > "$REQ"
out=$(JOINERY_CONVERGER_ENTRY=/dev/null JOINERY_LETSENCRYPT_DIR="$T/letsencrypt" JOINERY_APACHE_SITES_DIR="$T/sites" \
    bash "$T/nogate.sh" --site-root="$T" 2>&1); rc=$?
chk "exit 0" "$rc" "0"
chk "the request was carried out" "$(echo "$out" | grep -c 'root request: .*-bbbbbbbb done')" "1"
chk "and moved to done/" "$(ls "$T/cache/root_requests/done/" | grep -c 'bbbbbbbb.json')" "1"
chk "the transcript records the dispatcher's run" "$(grep -c 'kind=write_agent_files' "$T"/logs/root_requests/*-bbbbbbbb.log)" "1"
chk "no second lock was taken" "$(echo "$out" | grep -c 'holds the queue\|holds the lock')" "0"
chk "and no lock file was left in the queue directory" "$(test -e "$T/cache/root_requests/.runner.lock" && echo left || echo none)" "none"

echo "== the timer's oneshot service bounds a hung run =="
# A hung installer holds the lock while it lives. After an hour systemd kills
# the service; the default KillMode, control-group, takes the installer and
# its children together, and the lock releases with them.
chk "installer parses" "$(bash -n "$INSTALLER" && echo ok)" "ok"
chk "TimeoutStartSec=1h in the service text" "$(sed -n '/SERVICE_TEXT="\[Unit\]/,/^Nice=10/!b;p' "$INSTALLER" | grep -c '^TimeoutStartSec=1h')$(grep -c '^TimeoutStartSec=1h"$' "$INSTALLER")" "01"
chk "in the [Service] section" "$( [ "$(grep -n '^TimeoutStartSec=1h' "$INSTALLER" | cut -d: -f1)" -gt "$(grep -n '^\[Service\]$' "$INSTALLER" | head -1 | cut -d: -f1)" ] && echo yes )" "yes"
chk "KillMode is left at its default" "$(grep -c '^KillMode=' "$INSTALLER")" "0"
chk "and the text says the default is what is relied on" "$(grep -c 'control-group' "$INSTALLER")" "2"
# The unit is rewritten whenever its text differs, so a node on the previous
# text takes this one at its next converge.
chk "the unit is rewritten when its text differs" "$(grep -c 'write_if_changed "\${SERVICE_FILE}" "\${SERVICE_TEXT}" 644' "$INSTALLER")" "1"
chk "followed by a daemon-reload" "$(sed -n '/write_if_changed "\${SERVICE_FILE}"/,/systemctl daemon-reload/p' "$INSTALLER" | grep -c 'systemctl daemon-reload')" "1"

echo "== --machine: the runner on a host with no site, rooted at the bundle =="
B="$T/bundle"
mkdir -p "$B/maintenance_scripts/install_tools" "$B/public_html/includes"
cp "$TOOLS"/*.sh "$B/maintenance_scripts/install_tools/" 2>/dev/null || true
BT="$B/maintenance_scripts/install_tools"
cat > "$BT/host_housekeeping.sh" <<'STUB'
echo "stub-housekeeping args=[$*]"
STUB
cat > "$BT/install_host_converger.sh" <<'STUB'
echo "stub-converger args=[$*]"
STUB
for site_only in install_agent.sh install_parser_jail.sh fix_permissions.sh; do
    printf 'echo "MUST-NOT-RUN %s"\n' "$site_only" > "$BT/$site_only"
done
chmod 755 "$BT"/*.sh
echo "bundle-stamp-1" > "$B.version"
BR="$BT/_plugin_installers_start.sh"
chk "HOST_INSTALLERS is the four host installers" "$(sed -n 's/^HOST_INSTALLERS="\([^"]*\)".*/\1/p' "$RUNNER")" "host_housekeeping.sh host_swap.sh render_vhost.sh install_host_converger.sh"
chk "each of which is also a core installer" "$(for h in $(sed -n 's/^HOST_INSTALLERS="\([^"]*\)".*/\1/p' "$RUNNER"); do case " $(sed -n 's/^CORE_INSTALLERS="\([^"]*\)".*/\1/p' "$RUNNER") " in *" $h "*) ;; *) echo "$h not core";; esac; done)" ""
chk "the machine root is the agent's bundle" "$(grep -c '^MACHINE_ROOT_DEFAULT="/opt/joinery-agent/tree"$' "$RUNNER")" "1"
chk "the mode is an argument, never derived" "$(grep -c '^        --machine)      MACHINE=1 ;;$' "$RUNNER")" "1"
chk "a machine has the name host, so root's lock is host-installers.host.lock" "$(grep -c '^\[\[ "\${MACHINE}" == "1" \]\] && SITENAME="host"$' "$RUNNER")" "1"
out="$(bash "$BR" --machine --site-root="$B" 2>&1)"; rc=$?
chk "a full machine run exits 0" "$rc" "0"
chk "runs housekeeping, told the mode and the root" "$(printf '%s\n' "$out" | grep -c "^stub-housekeeping args=\[--machine $B\]$")" "1"
chk "and the timer installer, the same way" "$(printf '%s\n' "$out" | grep -c "^stub-converger args=\[--machine $B\]$")" "1"
chk "with the transcript lines the plane matches" "$(printf '%s\n' "$out" | grep -c '^core installers: host_housekeeping.sh: ok$')" "1"
chk "and no site installer" "$(printf '%s\n' "$out" | grep -c 'MUST-NOT-RUN')" "0"
chk "no plugin installers" "$(printf '%s\n' "$out" | grep -c '^plugin installers: none on a machine with no site$')" "1"
chk "no ownership, permissions, secrets, keys or certificate lines" "$(printf '%s\n' "$out" | grep -c 'ownership:\|permissions:\|config secrets:\|release key:\|certificates:')" "0"
chk "nothing written into the bundle but its cache (an unprivileged run's lock and stamp)" "$(cd "$B" && find . -newer "$B.version" -type f | grep -v '^./cache/' | wc -l)" "0"
out="$(bash "$BR" --machine --only=host_housekeeping.sh --site-root="$B" 2>&1)"; rc=$?
chk "--only=<host installer> runs that one" "$rc:$(printf '%s\n' "$out" | grep -c 'stub-housekeeping')" "0:1"
chk "and not the other" "$(printf '%s\n' "$out" | grep -c 'stub-converger')" "0"
out="$(bash "$BR" --machine --only=install_agent.sh --site-root="$B" 2>&1)"; rc=$?
chk "--only=<site installer> is refused before the lock, exit 2" "$rc" "2"
chk "naming the host set" "$(printf '%s\n' "$out" | grep -c 'is not a host installer (one of: host_housekeeping.sh host_swap.sh render_vhost.sh install_host_converger.sh) - refused')" "1"
out="$(bash "$BR" --machine somesite --site-root="$B" 2>&1)"; rc=$?
chk "a site name under --machine is refused, exit 2" "$rc" "2"
chk "and says so" "$(printf '%s\n' "$out" | grep -c -- '--machine takes no site name')" "1"
rm -f "$B/cache/host_converger.stamp" "$B/cache/host_converger.last"
out="$(bash "$BR" --machine --when-changed --site-root="$B" 2>&1)"
chk "--when-changed converges the first time" "$(printf '%s\n' "$out" | grep -c '^host converger: .* converging host (release or installers changed)$')" "1"
chk "the stamp and last record live in the root's cache when not root" "$( [ -f "$B/cache/host_converger.stamp" ] && [ -f "$B/cache/host_converger.last" ] && echo yes )" "yes"
chk "recorded as converged" "$(cut -d' ' -f2 "$B/cache/host_converger.last")" "converged"
out="$(bash "$BR" --machine --when-changed --site-root="$B" 2>&1)"
chk "the second tick is silent" "$(printf '%s' "$out" | wc -c)" "0"
echo "bundle-stamp-2" > "$B.version"
out="$(bash "$BR" --machine --when-changed --site-root="$B" 2>&1)"
chk "a new bundle stamp beside the tree converges again" "$(printf '%s\n' "$out" | grep -c 'converging host (release or installers changed)')" "1"
chk "root keeps the machine's stamp under /var/lib/joinery/host" "$(grep -c '^    STATE_DIR="/var/lib/joinery/host"$' "$RUNNER")" "1"
chk "the machine hash reads the bundle stamp, not a VERSION" "$(sed -n '/^converge_hash() {/,/^}$/p' "$RUNNER" | grep -c 'cat "\${SITE_ROOT}.version"')" "1"
out="$(bash "$BR" --machine --site-root="$B/absent" 2>&1)"; rc=$?
chk "no bundle at the root: skips, exit 0" "$rc:$(printf '%s\n' "$out" | grep -c 'no bundle at')" "0:1"
chk "the queue phase is skipped on a machine" "$(sed -n '/^run_root_requests() {/,/^}$/p' "$RUNNER" | grep -c '\[\[ "\${MACHINE}" == "0" \]\] || return 0')" "1"
chk "and the certificate summary" "$(sed -n '/^write_certificate_summary() {/,/^}$/p' "$RUNNER" | grep -c '\[\[ "\${MACHINE}" == "0" \]\] || return 0')" "1"
chk "and the permissions pass" "$(sed -n '/^apply_tree_permissions() {/,/^}$/p' "$RUNNER" | grep -c '\[\[ "\${MACHINE}" == "0" \]\] || return 0')" "1"
chk "and the question whose the tree is" "$(sed -n '/^tree_refusal() {/,/^}$/p' "$RUNNER" | grep -c '\[\[ "\${MACHINE}" == "0" && -d "\${SITE_ROOT}" \]\] || return 0')" "1"
chk "and the release key" "$(grep -B4 'host_files_write_release_verify_keys "\${SITE_ROOT}"' "$RUNNER" | grep -c 'if \[\[ "\${MACHINE}" == "0" \]\]; then')" "1"
chk "a site run still finds a plugins directory before it does anything" "$(grep -c '^if \[\[ "\${MACHINE}" == "0" \]\] && \[\[ ! -d "\${PUBLIC_HTML}/plugins" \]\]; then$' "$RUNNER")" "1"

echo "== a timer tick leaves a site that is upgrading alone =="
mkdir -p "$T/uploads"
: > "$T/uploads/.upgrade.lock"
starts_before="$(wc -l < "$T/agent.starts" 2>/dev/null || echo 0)"
rm -f "$T/let_go" "$T/held"
flock "$T/uploads/.upgrade.lock" bash -c 'touch "$1/held"; for _ in $(seq 1 300); do [ -e "$1/let_go" ] && break; sleep 0.1; done' _ "$T" &
holder=$!
for _ in $(seq 1 100); do [ -e "$T/held" ] && break; sleep 0.05; done
out="$(bash "$RUNNER" --when-changed --site-root="$T" 2>&1)"; rc=$?
chk "a --when-changed tick while upgrade.php holds the lock says so and exits 0" \
    "$rc:$(printf '%s\n' "$out" | grep -c 'is upgrading - leaving this tick to the upgrade')" "0:1"
chk "and runs no installer" "$(wc -l < "$T/agent.starts" 2>/dev/null || echo 0)" "$starts_before"
touch "$T/let_go"
wait "$holder"
out="$(bash "$RUNNER" --when-changed --site-root="$T" 2>&1)"
chk "once the upgrade lets go, the next tick runs" "$(printf '%s\n' "$out" | grep -c 'is upgrading')" "0"

# Root's lock is in /var/lib/joinery/sites/NAME: the same runner, with that
# folder moved into the fixture. The one in uploads/ is not held.
mkdir -p "$T/tools_moved"; ln -s "$TOOLS"/* "$T/tools_moved/"; rm "$T/tools_moved/_plugin_installers_start.sh"
SR="$T/tools_moved/_plugin_installers_start.sh"; SN="$(basename "$T")"
sed "s|/var/lib/joinery/sites|$T/states|g" "$RUNNER" > "$SR"
mkdir -p "$T/states/$SN"; : > "$T/states/$SN/upgrade.lock"
starts_before="$(wc -l < "$T/agent.starts" 2>/dev/null || echo 0)"
flock "$T/states/$SN/upgrade.lock" sleep 20 & holder=$!; sleep 0.3
out="$(bash "$SR" --when-changed --site-root="$T" 2>&1)"; rc=$?
chk "root's own lock, held in root's folder, stands a tick back too" \
    "$rc:$(printf '%s\n' "$out" | grep -c 'is upgrading - leaving this tick to the upgrade'):$(wc -l < "$T/agent.starts" 2>/dev/null || echo 0)" "0:1:$starts_before"
pkill -P "$holder" 2>/dev/null; kill "$holder" 2>/dev/null; wait "$holder" 2>/dev/null
rm -rf "${T:?}/states" "${T:?}/tools_moved"

echo "== the code check runs hourly on a tick with nothing to converge (WP7) =="
cat > "$FT/site_housekeeping.sh" <<STUB
#!/usr/bin/env bash
echo "stub-site-housekeeping \$1"
date +%s >> "$T/shk.runs"
STUB
chmod 755 "$FT/site_housekeeping.sh"
# The fixture has no database: name the active plugins (none of them here), or
# every tick drops its stamp and converges again.
export JOINERY_ACTIVE_PLUGINS="gate_no_such_plugin"
bash "$RUNNER" --when-changed --site-root="$T" > /dev/null 2>&1    # the stub changed the installers: one converge
rm -f "$T/shk.runs"; agent_before="$(wc -l < "$T/agent.starts")"; last_before="$(cat "$LAST")"
out="$(bash "$RUNNER" --when-changed --site-root="$T" 2>&1)"; rc=$?
chk "no code check on the site (a host that does not refuse): the tick runs nothing" "$rc:$(test -e "$T/shk.runs" && echo ran)" "0:"
: > "$T/config/code_check"
out="$(bash "$RUNNER" --when-changed --site-root="$T" 2>&1)"
chk "a code check under an hour old: nothing" "$(test -e "$T/shk.runs" && echo ran)" ""
touch -d '61 minutes ago' "$T/config/code_check"
out="$(bash "$RUNNER" --when-changed --site-root="$T" 2>&1)"; rc=$?
chk "one over an hour old: site housekeeping alone runs, and says why" \
    "$rc:$(wc -l < "$T/shk.runs" 2>/dev/null):$(printf '%s\n' "$out" | grep -c "checking ${SITENAME}'s code (hourly)")" "0:1:1"
chk "  no converge: no other installer, and neither the stamp's record nor its last run changed" \
    "$(wc -l < "$T/agent.starts"):$(printf '%s\n' "$out" | grep -c 'converging'):$( [ "$(cat "$LAST")" = "$last_before" ] && echo same)" "$agent_before:0:same"

echo "== a tick with nothing to converge puts a loosened kernel setting back (B37) =="
# A fixture /proc/sys holding every pinned value, from the one list.
PROC="$T/proc_sys"
(
    . "$FT/_kernel_settings.sh"
    for s in "${KERNEL_SETTINGS[@]}" "${NETWORK_SETTINGS[@]}"; do
        k="${s%% =*}"; f="$PROC/${k//.//}"
        mkdir -p "$(dirname "$f")"; printf '%s\n' "${s##*= }" > "$f"
    done
)
export JOINERY_KERNEL_SETTINGS_PROC="$PROC"
held_sum() { find "$PROC" -type f -exec cat {} + | sha256sum; }
before_sum="$(held_sum)"
out="$(bash "$RUNNER" --when-changed --site-root="$T" 2>&1)"; rc=$?
chk "every setting held: the tick writes nothing and says nothing" \
    "$rc:$(printf '%s\n' "$out" | grep -c 'put back to'):$( [ "$(held_sum)" = "$before_sum" ] && echo same)" "0:0:same"
echo 0 > "$PROC/kernel/yama/ptrace_scope"
echo 1 > "$PROC/kernel/randomize_va_space"
agent_before="$(wc -l < "$T/agent.starts")"
out="$(bash "$RUNNER" --when-changed --site-root="$T" 2>&1)"; rc=$?
chk "two loosened: the next tick puts both back, naming each" \
    "$rc:$(cat "$PROC/kernel/yama/ptrace_scope"):$(cat "$PROC/kernel/randomize_va_space"):$(printf '%s\n' "$out" | grep -c 'kernel.yama.ptrace_scope was 0; put back to 1'):$(printf '%s\n' "$out" | grep -c 'kernel.randomize_va_space was 1; put back to 2')" "0:1:2:1:1"
chk "  without a converge" "$(wc -l < "$T/agent.starts"):$(printf '%s\n' "$out" | grep -c 'converging')" "$agent_before:0"
chk "  and the fixture is whole again" "$( [ "$(held_sum)" = "$before_sum" ] && echo same)" "same"

echo "== a permissions sweep that keeps failing is kept as a fact until one succeeds =="
# The function as shipped, with root, the owner and the script standing in.
PF="$T/perm"; mkdir -p "$PF/tools" "$PF/state" "$PF/public_html"
sweep() {  # TRUSTED(0|1) SCRIPT_RC
    printf '#!/bin/bash\necho "chown: %s" >&2\nexit %s\n' "not permitted" "$2" > "$PF/tools/fix_permissions.sh"
    TRUST="$1" PF="$PF" bash -c '
        id() { echo 0; }; stat() { echo root; }; installer_is_trusted() { return "$TRUST"; }
        WHEN_CHANGED=1; MACHINE=0; TOOLS_DIR="$PF/tools"; PUBLIC_HTML="$PF/public_html"; SITENAME=x; CONVERGE_OUTCOME=""
        PERMISSIONS_FAILED_FILE="$PF/state/permissions_failed"
        eval "$(sed -n "/^permissions_failed() {/,/^}\$/p; /^apply_tree_permissions() {/,/^}\$/p" "$1")"
        apply_tree_permissions 2>&1; echo "outcome=${CONVERGE_OUTCOME}"' _ "$RUNNER"
}
out="$(sweep 0 1)"
chk "a failed sweep: the time is kept, and the run's outcome says so" \
    "$(grep -cE '^[0-9]{10}$' "$PF/state/permissions_failed" 2>/dev/null)|$(grep -c 'outcome=permissions-failed' <<< "$out")" "1|1"
echo 1700000000 > "$PF/state/permissions_failed"; sweep 0 1 > /dev/null
chk "  failing again keeps when it began" "$(cat "$PF/state/permissions_failed")" "1700000000"
sweep 0 0 > /dev/null
chk "  one that succeeds takes it away" "$([ -e "$PF/state/permissions_failed" ] && echo there || echo gone)" "gone"
said="$(sweep 1 0 2>&1)"
chk "the script itself refused as somebody else's: nothing holds the tree, so that is kept too" \
    "$([ -e "$PF/state/permissions_failed" ] && echo there || echo gone)" "there"
chk "  and the log says it on a line the notice's words find" "$(grep -c '^permissions: WARNING - fix_permissions.sh was refused' <<< "$said")" "1"

echo "== the tick holds redirects off on the interface the machine is reached by (dev, dk1, 2026-12-22) =="
# conf/all is 0 throughout, which the kernel does not count for these alone.
# Two default routes (one IPv4, one IPv6 on a name with a dot in it) and a
# container bridge, which is no uplink.
NETP="$T/net"; mkdir -p "$NETP"
iface_file() { echo "$PROC/net/$1/conf/$2/$3"; }
for i in eth0 eth0.100 docker0; do
    for k in ipv4/accept_redirects ipv4/send_redirects ipv6/accept_redirects; do
        mkdir -p "$PROC/net/${k%/*}/conf/$i"; echo 1 > "$(iface_file "${k%/*}" "$i" "${k#*/}")"
    done
done
iface_sum() { for k in "ipv4 $1 accept_redirects" "ipv4 $1 send_redirects" "ipv6 $1 accept_redirects"; do cat "$(iface_file $k)"; done | tr -d '\n'; }
out="$(bash "$RUNNER" --when-changed --site-root="$T" 2>&1)"
chk "no default route: nothing is said of any interface, and none is written" \
    "$(printf '%s\n' "$out" | grep -c 'put back to'):$(iface_sum eth0)" "0:111"
printf 'Iface\tDestination\tGateway\tFlags\tRefCnt\tUse\tMetric\tMask\tMTU\tWindow\tIRTT\n' > "$NETP/route"
printf 'eth0\t00000000\t01D1A445\t0003\t0\t0\t0\t00000000\t0\t0\t0\ndocker0\t000011AC\t00000000\t0001\t0\t0\t0\t0000FFFF\t0\t0\t0\n' >> "$NETP/route"
Z=00000000000000000000000000000000
printf '%s 00 %s 00 fe800000000000000000000000000001 00000400 00000001 00000000 00450003 eth0.100\n%s 00 %s 00 %s ffffffff 00000001 00000000 00200200       lo\n' $Z $Z $Z $Z $Z > "$NETP/ipv6_route"
out="$(bash "$RUNNER" --when-changed --site-root="$T" 2>&1)"
chk "both uplinks are set, the one with a dot in its name included" "$(iface_sum eth0):$(iface_sum eth0.100)" "000:000"
chk "  each said once, a dot in a name spelled as sysctl spells it" \
    "$(printf '%s\n' "$out" | grep -c 'put back to 0'):$(printf '%s\n' "$out" | grep -c 'net.ipv4.conf.eth0/100.send_redirects was 1; put back to 0')" "6:1"
chk "  a container's bridge is left alone" "$(iface_sum docker0)" "111"
out="$(bash "$RUNNER" --when-changed --site-root="$T" 2>&1)"
chk "  held: the next tick writes nothing" "$(printf '%s\n' "$out" | grep -c 'put back to')" "0"
rm -rf "$NETP"

echo "== a quiet tick holds the connection table (demona, 2026-11-29) =="
# The fixture /proc beside the fixture /proc/sys: a 1 GB machine whose table is full.
NF="$T/sys/net/netfilter"; mkdir -p "$NF"
echo "MemTotal:        979224 kB" > "$T/meminfo"
echo 7680 > "$NF/nf_conntrack_max"; echo 7680 > "$NF/nf_conntrack_count"
echo 432000 > "$NF/nf_conntrack_tcp_timeout_established"
echo 7680 > "$NF/nf_conntrack_buckets"
out="$(bash "$RUNNER" --when-changed --site-root="$T" 2>&1)"; rc=$?
chk "a full 7680 table: raised to 65536 and idle open connections kept 6 hours, each said" \
    "$rc:$(cat "$NF/nf_conntrack_max"):$(cat "$NF/nf_conntrack_tcp_timeout_established"):$(printf '%s\n' "$out" | grep -c 'nf_conntrack_max was 7680; raised to 65536'):$(printf '%s\n' "$out" | grep -c 'timeout_established was 432000; set to 21600')" "0:65536:21600:1:1"
chk "  without a converge" "$(printf '%s\n' "$out" | grep -c 'converging')" "0"
chk "  and the hash grows with it: buckets a quarter of the size (reviewer2 B1)" "$(cat "$NF/nf_conntrack_buckets"):$(printf '%s\n' "$out" | grep -c 'nf_conntrack_buckets was 7680; raised to 16384')" "16384:1"
out="$(bash "$RUNNER" --when-changed --site-root="$T" 2>&1)"
chk "held: the next tick writes nothing" "$(printf '%s\n' "$out" | grep -c 'connection table:')" "0"
echo 60000 > "$NF/nf_conntrack_count"
out="$(bash "$RUNNER" --when-changed --site-root="$T" 2>&1)"
chk "90% full: doubled, at most memory/8 (122403)" "$(cat "$NF/nf_conntrack_max"):$(printf '%s\n' "$out" | grep -c 'raised to 122403')" "122403:1"
chk "  its buckets follow" "$(cat "$NF/nf_conntrack_buckets")" "30600"
echo 120000 > "$NF/nf_conntrack_count"
out="$(bash "$RUNNER" --when-changed --site-root="$T" 2>&1)"
chk "  and no further: the cap holds" "$(cat "$NF/nf_conntrack_max"):$(printf '%s\n' "$out" | grep -c 'connection table:')" "122403:0"
echo 300000 > "$NF/nf_conntrack_max"; echo 900 > "$NF/nf_conntrack_tcp_timeout_established"
out="$(bash "$RUNNER" --when-changed --site-root="$T" 2>&1)"
chk "a larger size and a shorter timeout someone chose are left as they are; only the hash follows the size" \
    "$(cat "$NF/nf_conntrack_max"):$(cat "$NF/nf_conntrack_tcp_timeout_established"):$(cat "$NF/nf_conntrack_buckets"):$(printf '%s\n' "$out" | grep -c 'connection table:')" "300000:900:75000:1"
unset JOINERY_KERNEL_SETTINGS_PROC
echo 0 > "$PROC/kernel/yama/ptrace_scope"
out="$(bash "$RUNNER" --when-changed --site-root="$T" 2>&1)"
chk "not root and no fixture named: the tick leaves the kernel to root" \
    "$(cat "$PROC/kernel/yama/ptrace_scope"):$(printf '%s\n' "$out" | grep -c 'put back to')" "0:0"

echo "== every tick removes the temporary files PHP left behind (CVE-2024-8928) =="
PT="$T/phptmp"; mkdir -p "$PT/phpdir0abc" "$T/phpelse"
# The fixture's pool files: a commented line, a pool that runs as root, and one as nobody.
mkdir -p "$PT.pools"
printf '[www]\n;user = %s\nuser = nobody\n  group = nobody\n' "$(id -un)" > "$PT.pools/www.conf"
printf '[r]\nuser = root\n' > "$PT.pools/root.conf"
old() { touch -h -d '2 hours ago' "$@"; }
head -c 3000 /dev/zero > "$PT/phpOLD0abc123"; echo x > "$PT/phpOLD1abc123"
echo x > "$PT/phpNEW0abc123"                       # a request still running
echo x > "$PT/php.ini-kept"; echo x > "$PT/jy_export_1"; echo x > "$PT/php-fpm.pid"; echo x > "$PT/php"
echo x > "$PT/phpab1"; echo x > "$PT/phpabcde"     # php and one to five characters: not PHP's naming
echo x > "$PT/phpHELD0abc12"; echo x > "$PT/phpdir0abc/phpDEEP0abc12"
echo x > "$T/phpelse/phpOUT0abc123"; ln -s "$T/phpelse/phpOUT0abc123" "$PT/phpLINK0abc12"
old "$PT"/php* "$PT/jy_export_1" "$PT/phpdir0abc/phpDEEP0abc12" "$T/phpelse/phpOUT0abc123"
touch "$PT/phpNEW0abc123"
sleep 60 < "$PT/phpHELD0abc12" & HELD_PID=$!
out="$(bash "$RUNNER" --when-changed --site-root="$T" 2>&1)"
chk "not root and no fixture named: nothing is removed" \
    "$(ls "$PT" | wc -l):$(printf '%s\n' "$out" | grep -c 'temporary file')" "12:0"
out="$(JOINERY_PHP_TEMP_DIR="$PT" bash "$RUNNER" --when-changed --site-root="$T" 2>&1)"
chk "no pool runs as the files' owner (one as nobody, one as root, the owner's line commented out): nothing is removed" \
    "$(ls "$PT" | wc -l):$(printf '%s\n' "$out" | grep -c 'temporary file')" "12:0"
printf '[own]\nuser = %s\n' "$(id -un)" > "$PT.pools/own.conf"
out="$(JOINERY_PHP_TEMP_DIR="$PT" bash "$RUNNER" --when-changed --site-root="$T" 2>&1)"; rc=$?
chk "the two an hour untouched go, and the tick says how many and how much" \
    "$rc:$(ls "$PT" | grep -c '^phpOLD'):$(printf '%s\n' "$out" | grep -c 'removed 2 temporary file(s) PHP left in .*/phptmp (4 KB), each untouched for 60 minutes$')" "0:0:1"
chk "  one still being written, one a process holds open, and every name that is not PHP's stay" \
    "$(cd "$PT" && ls | tr '\n' ' ')" "jy_export_1 php php-fpm.pid php.ini-kept phpHELD0abc12 phpLINK0abc12 phpNEW0abc123 phpab1 phpabcde phpdir0abc "
chk "  nothing below the directory or behind a link is touched" \
    "$(ls "$PT/phpdir0abc"):$(ls "$T/phpelse")" "phpDEEP0abc12:phpOUT0abc123"
chk "  without a converge" "$(printf '%s\n' "$out" | grep -c 'converging')" "0"
kill "$HELD_PID" 2>/dev/null; wait "$HELD_PID" 2>/dev/null
out="$(JOINERY_PHP_TEMP_DIR="$PT" bash "$RUNNER" --when-changed --site-root="$T" 2>&1)"
chk "the holder gone: its file goes at the next tick" \
    "$(ls "$PT" | grep -c '^phpHELD'):$(printf '%s\n' "$out" | grep -c 'removed 1 temporary file')" "0:1"
out="$(JOINERY_PHP_TEMP_DIR="$PT" bash "$RUNNER" --when-changed --site-root="$T" 2>&1)"
chk "nothing left to remove: the tick says nothing" "$(printf '%s\n' "$out" | grep -c 'temporary file')" "0"

echo "== the tick holds the agent running wherever it is installed (restart audit H5) =="
AH="$T/agent_hold"
mkdir -p "$AH/run/systemd/system" "$AH/etc/systemd/system" "$AH/bin"
: > "$AH/etc/systemd/system/joinery-agent.service"
# systemctl stub: is-enabled / is-active answer from files, enable / start write them.
cat > "$AH/bin/systemctl" <<STUB
#!/bin/bash
echo "\$*" >> "$AH/calls"
case "\$1" in
    is-enabled) [ -f "$AH/enabled_state" ] ;;
    is-active)  [ -f "$AH/active_state" ] ;;
    enable)     touch "$AH/enabled_state" ;;
    start)      touch "$AH/active_state" ;;
    *) exit 1 ;;
esac
STUB
chmod +x "$AH/bin/systemctl"
hold_tick() { rm -f "$AH/calls"; PATH="$AH/bin:$PATH" JOINERY_AGENT_HOLD_ROOT="$AH" bash "$RUNNER" --when-changed --site-root="$T" 2>&1; }

touch "$AH/enabled_state" "$AH/active_state"
out="$(hold_tick)"
chk "running and enabled: no start, no enable, nothing said" \
    "$(grep -c -E '^(start|enable) ' "$AH/calls"):$(printf '%s\n' "$out" | grep -c 'joinery-agent was not')" "0:0"

rm -f "$AH/active_state"
out="$(hold_tick)"
chk "stopped by hand: started within the tick, and said" \
    "$( [ -f "$AH/active_state" ] && echo running):$(printf '%s\n' "$out" | grep -c 'joinery-agent was not running; started')" "running:1"

rm -f "$AH/enabled_state"
out="$(hold_tick)"
chk "disabled at boot: enabled again, and said" \
    "$( [ -f "$AH/enabled_state" ] && echo enabled):$(printf '%s\n' "$out" | grep -c 'nothing would start it after a reboot; enabled')" "enabled:1"

rm -f "$AH/active_state" "$AH/enabled_state"
mkdir -p "$AH/etc/joinery-agent"
echo 0 > "$AH/etc/joinery-agent/enabled"
out="$(hold_tick)"
chk "an old off marker left on disk is not a switch: started and enabled" \
    "$( [ -f "$AH/active_state" ] && echo running):$( [ -f "$AH/enabled_state" ] && echo enabled)" "running:enabled"

rm -f "$AH/active_state"
rm -rf "$AH/run/systemd"
out="$(hold_tick)"
chk "no systemd: the keepalive's job, the tick asks nothing" "$( [ -f "$AH/calls" ] && cat "$AH/calls" | wc -l || echo 0)" "0"
mkdir -p "$AH/run/systemd/system"
rm -f "$AH/etc/systemd/system/joinery-agent.service"
out="$(hold_tick)"
chk "no agent unit: nothing installed here to hold" "$( [ -f "$AH/calls" ] && cat "$AH/calls" | wc -l || echo 0)" "0"

rm -f "$AH/calls"
out="$(PATH="$AH/bin:$PATH" bash "$RUNNER" --when-changed --site-root="$T" 2>&1)"
chk "not root and no fixture named: the tick leaves the agent to root" "$( [ -f "$AH/calls" ] && echo asked || echo none)" "none"

echo "== a run that waited out the site's removal writes nothing (B3) =="
# remove_account.sh holds this lock while it takes a site away. A tick that
# found the site before the removal began waits on it, then must not write the
# site's cache back into the folder that was removed.
G="$T/gone"
mkdir -p "$G/public_html/plugins" "$G/config" "$G/cache" "$G/maintenance_scripts/install_tools"
cp "$FT"/*.sh "$G/maintenance_scripts/install_tools/"
echo 0.8.391 > "$G/public_html/VERSION"
echo '<?php' > "$G/config/Globalvars_site.php"
rm -f "$T/remover.holds"
( exec 9>>"$G/cache/host_installers.lock"; flock 9; touch "$T/remover.holds"; sleep 1.5; rm -rf "${G:?}" ) &
REMOVER=$!
for _ in $(seq 1 40); do [ -e "$T/remover.holds" ] && break; sleep 0.05; done
out="$(JOINERY_LOCK_WAIT_SECONDS=30 bash "$RUNNER" --when-changed --site-root="$G" 2>&1)"; rc=$?
wait "$REMOVER"
chk "the run says the site went while it waited, and exits 0" \
    "$rc:$(printf '%s\n' "$out" | grep -c 'was removed while this run waited')" "0:1"
chk "  and nothing of the site is written back" "$( [ -e "$G" ] && echo "$(find "$G" | head -5 | tr '\n' ' ')" || echo none)" "none"

echo
echo "host_runner_lock gate: $passed passed, $failed failed"
[ "$failed" -eq 0 ]
