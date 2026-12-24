#!/bin/bash
# @joinery-test
# name: agent_job_lock
# tier: safe
# slow: true
# parallel: true
# env: any
# needs: []
# timeout: 90
# covers: [maintenance_scripts/install_tools/install_agent.sh]
#
# No job is lost to an agent restart that comes from outside the agent.
#
# The agent claims a job, runs it and posts the outcome in one process, and
# install_agent.sh restarts that process. It asked once whether a job was
# running, from a marker written only when a job is in hand, and restarted a
# second or more later: a job handed over in between died unrun and unreported.
# Both sides now hold one kernel lock, /etc/joinery-agent/job.lock, for the
# whole of what they do. This gate holds the installer to its half; the agent's
# half is pinned by joblock_test.go in its own source.
#
# The shipped installer is RUN here, from a copy whose every path points into a
# scratch folder, with stand-ins for systemctl, pgrep, pkill and gunzip. It
# never runs as root, and refuses to: without root it could not touch this
# machine's agent even if a path were missed.

set -u
if [ "$(id -u)" = "0" ]; then
    echo "  FAIL: agent_job_lock must not run as root - it runs a copy of the installer, and only an unprivileged one is harmless whatever the copy missed"
    exit 1
fi
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
SITE="$(dirname "$ROOT")"
INSTALLER="${SITE}/maintenance_scripts/install_tools/install_agent.sh"
AGENT_SRC="${JOINERY_AGENT_SOURCE:-$HOME/joinery-agent}/joblock.go"

T="$(mktemp -d)"
PIDS=()
trap 'for p in "${PIDS[@]}"; do kill "$p" 2>/dev/null; done; rm -rf "${T:?}"' EXIT
passed=0; failed=0
chk() {
    if [ "$2" = "$3" ]; then
        echo "  PASS: $1"; passed=$((passed+1))
    else
        echo "  FAIL: $1 (got '$2', want '$3')"; failed=$((failed+1))
    fi
}

ETC="$T/etc/joinery-agent"; LOCK="$ETC/job.lock"; MARKER="$ETC/job-running"
BIN="$T/usr/joinery-agent"; export T LOCK
mkdir -p "$ETC" "$T/usr" "$T/stand" "$T/dist" "$T/units" "$T/cron.d" "$T/systemd"

# ---------------------------------------------------------------------------
echo "== both sides name the same lock file =="
SH_PATH="$(grep -E '^JOB_LOCK_FILE=' "$INSTALLER" | sed 's/.*="//; s/"$//; s|\${ENV_DIR}|/etc/joinery-agent|')"
chk "install_agent.sh names /etc/joinery-agent/job.lock" "$SH_PATH" "/etc/joinery-agent/job.lock"
if [ -f "$AGENT_SRC" ]; then
    chk "the agent locks the same path" "$(sed -n 's/^const jobLockPath = "\(.*\)"$/\1/p' "$AGENT_SRC")" "$SH_PATH"
else
    echo "  SKIP: agent source not on this machine (${AGENT_SRC})"
fi

# ---------------------------------------------------------------------------
# The copy: the shipped script with its paths moved, its root check out, a wait
# of two seconds for the lock in place of ten, and one for a binary's version.
sed -e "s#/usr/local/bin/joinery-agent#$T/usr/joinery-agent#g" \
    -e "s#/etc/systemd/system/#$T/units/#g" -e "s#/run/systemd/system#$T/systemd#g" \
    -e "s#/etc/cron.d/#$T/cron.d/#g" -e "s#/etc/joinery-agent#$T/etc/joinery-agent#g" \
    -e "s#/var/log/joinery-agent.log#$T/agent.log#g" -e "s#/run/joinery-agent/#$T/#g" \
    -e 's/^\[ "\$(id -u)" = "0" \] ||.*$//' -e 's/^JOB_LOCK_WAIT=10$/JOB_LOCK_WAIT=2/' \
    -e 's/^\( *\)timeout 10 "\$BINARY_PATH" --version/\1timeout 1 "$BINARY_PATH" --version/' "$INSTALLER" > "$T/install.sh"
chk "the copy parses, waits two seconds and names no real path" \
    "$(bash -n "$T/install.sh" && grep -c '^JOB_LOCK_WAIT=2$' "$T/install.sh"; grep -vE '^ *#' "$T/install.sh" | grep -cE '(^|[^A-Za-z0-9_.-])/(usr/local|etc|run|var/log)/' | tr -d '\n')" "1
0"

cat > "$T/stand/systemctl" <<'EOF'
#!/bin/bash
case "$1" in
    restart) flock -n "$LOCK" true 8>&- && echo "restart unlocked" >> "$T/calls" || echo "restart locked" >> "$T/calls" ;;
    is-active) exit 0 ;;
    show) cat "$T/mainpid" 2>/dev/null || echo 0 ;;
esac
exit 0
EOF
# An agent looking for a job while the installer unpacks.
cat > "$T/stand/gunzip" <<'EOF'
#!/bin/bash
flock -n "$LOCK" true 8>&- && echo "unpack unlocked" >> "$T/calls" || echo "unpack locked" >> "$T/calls"
exec /usr/bin/gunzip "$@"
EOF
# The process list: every agent on the machine, the containers' included.
cat > "$T/stand/pgrep" <<'EOF'
#!/bin/bash
[ -s "$T/pgrep" ] || exit 1
case "$1" in -xo) head -n 1 "$T/pgrep" ;; *) cat "$T/pgrep" ;; esac
EOF
printf '#!/bin/bash\necho "pkill" >> "$T/calls"\nexit 0\n' > "$T/stand/pkill"
chmod 755 "$T/stand/"*
export PATH="$T/stand:$PATH"

# An agent that says its version, and as a daemon stays up for a while.
agent_file() { printf '#!/bin/bash\n[ "${1:-}" = --version ] && { echo "joinery-agent %s"; exit 0; }\necho $$ > "$T/daemon"\nexec sleep 20\n' "$1"; }
agent_file 2.0.0 | gzip > "$T/dist/agent.gz"
SUM="$(/usr/bin/gunzip -c "$T/dist/agent.gz" | sha256sum | cut -d' ' -f1)"
printf '{"version":"2.0.0","binaries":{"linux-amd64":{"file":"agent.gz","sha256":"%s"},"linux-arm64":{"file":"agent.gz","sha256":"%s"}}}\n' "$SUM" "$SUM" > "$T/dist/manifest.json"

# The state before each case: version 1.0.0 installed and running, no job.
fresh() { agent_file "${1:-1.0.0}" > "$BIN"; chmod 755 "$BIN"; rm -f "$MARKER" "$T/mainpid" "$T/pgrep"; : > "$T/calls"; }
run() { bash "$T/install.sh" --siteless --dist-dir="$T/dist" > "$T/out" 2>&1; echo $?; }
free() { flock -n "$LOCK" true && echo free || echo held; }
version() { "$BIN" --version | cut -d' ' -f2; }
ms() { date +%s%3N; }

# ---------------------------------------------------------------------------
echo "== an idle agent is replaced with its lock held =="
fresh
chk "the installer succeeds" "$(run)" "0"
chk "the new version is installed" "$(version)" "2.0.0"
chk "an agent asking for a job meanwhile gets no lock, from the unpacking to the restart" "$(paste -sd, "$T/calls")" "unpack locked,restart locked"
chk "the lock is free afterwards" "$(free)" "free"
chk "and its file stays, root's alone: whoever can read it could lock it" "$(stat -c %a "$LOCK")" "600"

echo "== a current agent is left alone =="
fresh 2.0.0; chmod 644 "$LOCK"
chk "the installer succeeds" "$(run)" "0"
chk "nothing is restarted, and the lock is free" "$(cat "$T/calls")$(free)" "free"
chk "a lock file others could read is closed to them" "$(stat -c %a "$LOCK")" "600"

# ---------------------------------------------------------------------------
echo "== a job on its way, with no marker yet =="
# What used to be lost: the agent has asked for a job and holds its lock; the
# marker comes only with the answer.
fresh
( exec 8>>"$LOCK"; flock 8; sleep 1; echo "job done" >> "$T/calls" ) & PIDS+=($!)
sleep 0.2
chk "the installer succeeds" "$(run)" "0"
chk "it waits for the job, then restarts" "$(paste -sd, "$T/calls")" "job done,unpack locked,restart locked"

fresh
flock "$LOCK" sleep 5 & PIDS+=($!)
sleep 0.2
chk "a job that goes on: the installer succeeds" "$(run)" "0"
chk "it restarts nothing and leaves the binary to the agent" "$(cat "$T/calls")$(version)" "1.0.0"
chk "and says what it left, and why" "$(grep -c 'the agent is busy (its job lock is held)' "$T/out")|$(grep -c 'restart deferred to agent' "$T/out")" "1|1"
chk "the job still has its lock" "$(free)" "held"
kill "${PIDS[-1]}" 2>/dev/null; pkill_wait=0
while [ "$(free)" = held ] && [ "$pkill_wait" -lt 60 ]; do sleep 0.1; pkill_wait=$((pkill_wait+1)); done

# ---------------------------------------------------------------------------
echo "== the agent's own job runs the installer =="
# An upgrade: the caller holds the lock for as long as the installer runs, so
# waiting for it would be waiting for ourselves.
fresh
cp "$(command -v gnusleep || command -v sleep)" "$T/joinery-agent"
"$T/joinery-agent" 30 & AGENT=$!; PIDS+=("$AGENT")
printf '%s\n%s\n' "$AGENT" 4242 > "$MARKER"
FROM="$(ms)"
RC="$(exec 8>>"$LOCK"; flock 8; bash "$T/install.sh" --siteless --dist-dir="$T/dist" > "$T/out" 2>&1 8>&-; echo $?)"
TOOK=$(( $(ms) - FROM ))
chk "the installer succeeds" "$RC" "0"
chk "it defers, naming the job" "$(grep -c 'the agent is busy (4242)' "$T/out")$(cat "$T/calls")" "1"
chk "without waiting for the lock (${TOOK} ms)" "$([ "$TOOK" -lt 1900 ] && echo yes)" "yes"

# ---------------------------------------------------------------------------
echo "== an agent binary that hangs instead of saying its version =="
# The lock is held while the installer asks, so waiting for good would keep the
# running agent from every later job.
fresh; printf '#!/bin/bash\nexec sleep 30\n' > "$BIN"
FROM="$(ms)"
RC="$(timeout 12 bash "$T/install.sh" --siteless --dist-dir="$T/dist" > "$T/out" 2>&1; echo $?)"
TOOK=$(( $(ms) - FROM ))
chk "the installer gives up on it and succeeds (${TOOK} ms)" "$RC" "0"
chk "the shipped agent takes its place, and the lock is free" "$(timeout 2 "$BIN" --version | cut -d' ' -f2)|$(free)" "2.0.0|free"

# ---------------------------------------------------------------------------
echo "== a lock that cannot be opened does not stop the installer =="
fresh
mv "$LOCK" "$LOCK.aside"; mkdir "$LOCK"
chk "the installer succeeds" "$(run)" "0"
chk "the new version is installed, with a warning" "$(version)|$(grep -c 'WARNING.*job.lock cannot be opened' "$T/out")" "2.0.0|1"
rmdir "$LOCK"; mv "$LOCK.aside" "$LOCK"

# ---------------------------------------------------------------------------
echo "== no systemd (a site container): the started agent does not keep the lock =="
fresh; mv "$T/systemd" "$T/systemd.off"
chk "the installer succeeds" "$(run)" "0"
for _ in $(seq 30); do [ -s "$T/daemon" ] && break; sleep 0.1; done
DAEMON="$(cat "$T/daemon" 2>/dev/null)"; PIDS+=("${DAEMON:-0}")
chk "the agent is started" "$(kill -0 "${DAEMON:-x}" 2>/dev/null && echo up)" "up"
chk "and the lock is free for it while it runs" "$(free)" "free"
[ -n "$DAEMON" ] && kill "$DAEMON" 2>/dev/null
mv "$T/systemd.off" "$T/systemd"

# ---------------------------------------------------------------------------
echo "== a Docker host: the containers' agents are not this machine's =="
# Which running agent is an old binary replaced on disk: /proc/PID/exe says so.
stand_in() { mkdir -p "$T/$1"; cp "$T/joinery-agent" "$T/$1/joinery-agent"; "$T/$1/joinery-agent" 30 & LAST=$!; PIDS+=("$LAST"); }
stand_in old; OLD=$LAST; stand_in new; NEW=$LAST
sleep 0.2; rm -f "$T/old/joinery-agent"
fresh 2.0.0; printf '%s\n%s\n' "$OLD" "$NEW" > "$T/pgrep"; echo "$NEW" > "$T/mainpid"
chk "the installer succeeds" "$(run)" "0"
chk "a container's replaced agent does not restart the host's" "$(cat "$T/calls")" ""
fresh 2.0.0; printf '%s\n%s\n' "$NEW" "$OLD" > "$T/pgrep"; echo "$OLD" > "$T/mainpid"
chk "the installer succeeds" "$(run)" "0"
chk "the host's own replaced agent is restarted, whatever comes first in the list" "$(cat "$T/calls")" "restart locked"

echo
echo "passed=$passed failed=$failed"
[ "$failed" -eq 0 ] || exit 1
