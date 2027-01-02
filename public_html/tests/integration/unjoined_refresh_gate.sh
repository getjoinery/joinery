#!/bin/bash
# @joinery-test
# name: unjoined_refresh
# tier: safe
# parallel: true
# env: any
# needs: []
# timeout: 120
# covers: [maintenance_scripts/sysadmin_tools/unjoined_refresh.sh]
#
# An unjoined machine keeps its agent and support bundle at the current
# release (specs/security_fixes_on_relay_and_dns.md WP5): the daily run asks
# which release is current, takes the four agent files the agent checks, by
# name, into the folder it watches, installs the release's bundle and records
# the release last. What the agent refuses is not recorded and is tried again;
# never on the mail relay, and all of it undone once the machine joins.
# Driven unprivileged under UNJOINED_REFRESH_ROOT with stand-ins for curl,
# systemctl and joinery-agent.
#
# Shell-gate contract: exit 0 = pass, non-zero = fail.

set -u
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../../.." && pwd)"
SCRIPT="$ROOT/maintenance_scripts/sysadmin_tools/unjoined_refresh.sh"
if [ "$(id -u)" = "0" ]; then
    echo "  SKIP: run unprivileged; as root the fixture root is ignored"
    echo "RESULT: 0 passed, 0 failed"; exit 0
fi
T="$(mktemp -d /var/tmp/unjoined-refresh-gate.XXXXXX)"
trap 'rm -rf "${T:?}"' EXIT
passed=0; failed=0
chk() {
    if [ "$2" = "$3" ]; then echo "  PASS: $1"; passed=$((passed+1))
    else echo "  FAIL: $1 (got '$2', want '$3')"; failed=$((failed+1)); fi
}

R="$T/root"; S="$T/s"; mkdir -p "$R" "$S/rel" "$T/bin"
export UNJOINED_REFRESH_ROOT="$R" S UPGRADE_SERVER=https://upgrade.invalid

# A release archive with an agent_dist, by version, as a publish packs it.
ARCH="$(dpkg --print-architecture)"
FOUR="RELEASE RELEASE_STATEMENT joinery-agent-linux-$ARCH.gz manifest.json support_bundle.tar.gz"
mkrel() {  # VERSION
    local d="$T/build/$1/public_html/agent_dist"
    mkdir -p "$d"
    printf '{"version":"agent-of-%s"}\n' "$1" > "$d/manifest.json"
    printf 'bundle %s\n' "$1" > "$d/support_bundle.tar.gz"
    printf 'statement %s\n' "$1" > "$d/RELEASE_STATEMENT"
    printf 'agent %s\n' "$1" > "$d/joinery-agent-linux-$ARCH.gz"
    printf 'agent %s\n' "$1" > "$d/joinery-agent-linux-other.gz"
    printf '# a service file\n' > "$d/joinery-agent.service"
    tar -C "$T/build/$1" -czf "$S/rel/joinery-core-$1.tar.gz" ./public_html
}
# curl: the header ask answers with $S/current; a download copies the archive by name.
cat > "$T/bin/curl" <<'EOF'
#!/bin/bash
echo "$*" >> "$S/curl_calls"
case "$*" in *static_files*) case "$*" in *"--max-filesize "*) ;; *) echo "$*" >> "$S/no_limit" ;; esac ;; esac
out=""; url="${@: -1}"; head=0
while [ $# -gt 0 ]; do case "$1" in -o) out="$2"; shift ;; -D) head=1; shift ;; esac; shift; done
if [ "$head" = 1 ]; then
    [ -f "$S/current" ] || exit 7
    printf 'HTTP/2 302\r\nx-joinery-version: %s\r\n\r\n' "$(cat "$S/current")"; exit 0
fi
f="$S/rel/$(basename "$url")"
[ -f "$f" ] || exit 22
cp "$f" "$out"
EOF
cat > "$T/bin/systemctl" <<'EOF'
#!/bin/bash
echo "$*" >> "$S/systemctl_calls"
[ "$1" = restart ] && { flock -n "$UNJOINED_REFRESH_ROOT/etc/joinery-agent/job.lock" true 8>&- && echo unlocked || echo locked; } >> "$S/restarts"
case "$1" in is-enabled|is-active) [ -f "$S/enabled" ]; exit $? ;; enable) touch "$S/enabled" ;; disable) rm -f "$S/enabled" ;; esac
exit 0
EOF
cat > "$T/bin/joinery-agent" <<'EOF'
#!/bin/bash
echo "$*" >> "$S/agent_calls"
[ -f "$S/bundle_fails" ] && { echo "refused: older"; exit 1; }
exit 0
EOF
chmod 755 "$T/bin/"*
export PATH="$T/bin:$PATH"
run() { bash "$SCRIPT" "$@" > "$T/out" 2>&1; echo $?; }
DIST="$R/var/lib/joinery-agent/dist"
ENVF="$R/etc/joinery-agent/joinery-agent.env"

echo "install"
mkdir -p "$R/etc/joinery-agent"; printf 'JOINERY_CONFIG=\nAGENT_DIST_DIR=/somewhere/else\n' > "$ENVF"
chk "install succeeds" "$(run install)" "0"
chk "the service and the daily timer are written" "$(ls "$R/etc/systemd/system" | paste -sd ' ')" "joinery-unjoined-refresh.service joinery-unjoined-refresh.timer"
chk "the timer is daily" "$(grep -c '^OnCalendar=daily$' "$R/etc/systemd/system/joinery-unjoined-refresh.timer")" "1"
chk "the agent is pointed at the folder, once, replacing another" "$(grep -c '^AGENT_DIST_DIR=' "$ENVF")|$(grep -c '^AGENT_DIST_DIR=/var/lib/joinery-agent/dist$' "$ENVF")|$(grep -c '^JOINERY_CONFIG=' "$ENVF")" "1|1|1"
chk "and restarted to read it" "$(grep -c '^restart joinery-agent' "$S/systemctl_calls")" "1"
chk "a second install changes nothing" "$( { run install; grep -c '^restart joinery-agent' "$S/systemctl_calls"; grep -c 'is current' "$T/out"; } | tr -d '\n')" "011"

echo "run: a newer release"
mkrel 0.8.675; echo 0.8.675 > "$S/current"
chk "run succeeds" "$(run run)" "0"
chk "its agent_dist is in place" "$(cat "$DIST/manifest.json")" '{"version":"agent-of-0.8.675"}'
chk "the release is recorded" "$(cat "$DIST/RELEASE")" "0.8.675"
chk "the folder holds the files the agent checks and nothing else of the release" "$(ls "$DIST" | paste -sd ' ')" "$FOUR"
chk "the download has a size limit" "$([ -f "$S/no_limit" ] && echo none || echo limit)" "limit"
chk "downloaded by its own name" "$(grep -c 'static_files/joinery-core-0.8.675.tar.gz' "$S/curl_calls")" "1"
chk "the bundle is installed from it with its statement" "$(tail -n 1 "$S/agent_calls")" "bundle install $DIST/support_bundle.tar.gz --statement=$DIST/RELEASE_STATEMENT"
chk "no staging folder is left" "$(ls "$R/var/lib/joinery-agent" | paste -sd ' ')" "dist"

echo "run: the same release"
: > "$S/curl_calls"
chk "run succeeds" "$(run run)" "0"
chk "nothing is downloaded" "$(grep -c static_files "$S/curl_calls")" "0"
chk "says so" "$(grep -c 'release 0.8.675 is in place' "$T/out")" "1"

echo "run: a release the agent refuses, as it does an older one"
mkrel 0.8.600; echo 0.8.600 > "$S/current"; touch "$S/bundle_fails"
chk "run fails" "$(run run)" "1"
chk "the release recorded is the one installed" "$(cat "$DIST/RELEASE")" "0.8.675"
chk "says why, in the agent's words" "$(grep -c 'refused: older' "$T/out")" "1"

echo "run: an install that failed is tried again"
mkrel 0.8.676; echo 0.8.676 > "$S/current"
chk "run fails" "$(run run)" "1"
chk "the release is not recorded" "$(cat "$DIST/RELEASE")" "0.8.675"
rm -f "$S/bundle_fails"
chk "the next run succeeds" "$(run run)" "0"
chk "and records it" "$(cat "$DIST/RELEASE")" "0.8.676"

echo "run: a wrong, far too high number keeps no later release away"
cp "$S/rel/joinery-core-0.8.676.tar.gz" "$S/rel/joinery-core-9999.0.0.tar.gz"; echo 9999.0.0 > "$S/current"
chk "run succeeds: the files are genuine" "$(run run)" "0"
mkrel 0.8.677; echo 0.8.677 > "$S/current"
chk "the next release is taken" "$(run run)|$(cat "$DIST/RELEASE")|$(cat "$DIST/manifest.json")" '0|0.8.677|{"version":"agent-of-0.8.677"}'

echo "run: an archive with no agent_dist"
mkdir -p "$T/build/bad/x"; echo x > "$T/build/bad/x/y"; tar -C "$T/build/bad" -czf "$S/rel/joinery-core-0.8.700.tar.gz" ./x
echo 0.8.700 > "$S/current"
chk "run refuses" "$(run run)" "1"
chk "the folder is untouched" "$(cat "$DIST/RELEASE" "$DIST/support_bundle.tar.gz" | paste -sd ' ')" "0.8.677 bundle 0.8.677"

echo "run: a named file that is a link, a folder, or too large"
mkbad() {  # VERSION, then what makes the file wrong, run in its agent_dist
    mkrel "$1"; ( cd "$T/build/$1/public_html/agent_dist" && rm -f RELEASE_STATEMENT && eval "$2" ) 2> /dev/null
    tar -C "$T/build/$1" -czSf "$S/rel/joinery-core-$1.tar.gz" ./public_html; echo "$1" > "$S/current"
}
n=701
for bad in 'ln -s /etc/passwd RELEASE_STATEMENT' 'mkdir RELEASE_STATEMENT' 'mkfifo RELEASE_STATEMENT' 'truncate -s 300M RELEASE_STATEMENT'; do
    mkbad "0.8.$n" "$bad"
    chk "run refuses ($bad)" "$(run run)" "1"
    chk "the folder is untouched" "$(cat "$DIST/RELEASE" "$DIST/support_bundle.tar.gz" | paste -sd ' ')" "0.8.677 bundle 0.8.677"
    n=$((n+1))
done
chk "no working folder is left" "$(ls "$R/var/lib/joinery-agent" | paste -sd ' ')" "dist"

echo "run: a server that does not say"
rm -f "$S/current"
chk "run refuses" "$(run run)" "1"

echo "the mail relay"
mkdir -p "$R/opt/joinery-relay"
mkrel 0.8.680; echo 0.8.680 > "$S/current"
chk "run refuses on the relay" "$(run run)" "1"
chk "the folder is untouched" "$(cat "$DIST/RELEASE" "$DIST/support_bundle.tar.gz" | paste -sd ' ')" "0.8.677 bundle 0.8.677"
chk "install refuses on the relay" "$(run install)" "1"
rmdir "$R/opt/joinery-relay"

echo "joined since, and running its first job"
mkdir -p "$R/etc/joinery-agent"; echo '{}' > "$R/etc/joinery-agent/node_identity.json"
: > "$S/systemctl_calls"
LOCK="$R/etc/joinery-agent/job.lock"
exec 7>>"$LOCK"; flock 7   # the agent, from before it asks for a job until the outcome is posted
chk "remove succeeds" "$(UNJOINED_REFRESH_LOCK_WAIT=1 run remove)" "0"
chk "the agent is not restarted under its job" "$(grep -c '^restart joinery-agent' "$S/systemctl_calls")" "0"
chk "its env file stays, so the next run does both" "$(grep -c '^AGENT_DIST_DIR=/var/lib/joinery-agent/dist$' "$ENVF")|$(grep -c 'the agent is at work' "$T/out")" "1|1"
flock -u 7; exec 7>&-

echo "joined since"
: > "$S/systemctl_calls"
chk "run succeeds" "$(run run)" "0"
chk "the timer is removed" "$(ls "$R/etc/systemd/system" | grep -c unjoined)" "0"
chk "the agent is no longer pointed at the folder" "$(grep -c '^AGENT_DIST_DIR=' "$ENVF")|$(grep -c '^JOINERY_CONFIG=' "$ENVF")" "0|1"
chk "and restarted" "$(grep -c '^restart joinery-agent' "$S/systemctl_calls")" "1"
chk "every restart so far was made with the agent's job lock held" "$(sort -u "$S/restarts")" "locked"
chk "and the lock is free now, and root's alone" "$(flock -n "$LOCK" true && echo free)|$(stat -c %a "$LOCK")" "free|600"
chk "nothing is downloaded" "$(grep -c 'joinery-core-0.8.680' "$S/curl_calls" 2>/dev/null || true)" "0"
chk "remove a second time changes nothing" "$(run remove | tr -d "\n"; grep -c '^restart joinery-agent' "$S/systemctl_calls")" "01"

echo "RESULT: ${passed} passed, ${failed} failed"
[ "$failed" -eq 0 ]
