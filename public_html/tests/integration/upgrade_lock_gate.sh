#!/bin/bash
# @joinery-test
# name: upgrade_lock
# tier: safe
# parallel: true
# env: any
# needs: []
# timeout: 60
# covers: [public_html/utils/upgrade.php]
#
# utils/upgrade.php must run one upgrade at a time: staging (SITE/upgrades/)
# is shared state, so a second run's staging-clear wipes the first run's
# extraction mid-flight and whichever run swaps first deploys a broken tree.
# The guard is a kernel-held flock — a killed run releases it automatically and
# can never wedge the next one.
#
# The lock functions are EXTRACTED FROM utils/upgrade.php rather than copied
# here, so this exercises the code that actually ships. upgrade.php itself is
# NEVER executed by this gate (running it starts a real upgrade).

set -u
SRC="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)/utils/upgrade.php"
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

echo "== the shipped functions extract and parse =="
{
    echo '<?php'
    for f in upgrade_lock_path acquire_upgrade_lock upgrade_lock_try release_upgrade_lock upgrade_lock_open_found upgrade_lock_listed; do
        awk -v f="function $f(" 'index($0,f){p=1} p{print} p&&/^\t}$/{exit}' "$SRC"
    done
} > "$T/lock_fn.php"
chk "functions found in upgrade.php" "$(grep -c '^	function ' "$T/lock_fn.php")" "6"
php -l "$T/lock_fn.php" >/dev/null 2>&1
chk "extracted functions parse" "$?" "0"

# try.php / hold.php: DIR SITE root|web. "root" is the way a run of root's takes
# it; both kinds run as whoever runs this gate, on state folders of its own.
cat > "$T/try.php" <<'PHP'
<?php
require $argv[1] . '/lock_fn.php';
$r = acquire_upgrade_lock($argv[2], $argv[3] === 'root', $argv[1] . '/states');
echo is_array($r) ? 'OK ' . count($r) : (strncmp($r, 'held:', 5) === 0 ? 'HELD ' . basename($r) : 'CANNOT ' . $r), "\n";
PHP
# meet.php: a run that is overtaken. The functions in a namespace of their own,
# where the named PHP function first lets a run of the other kind go from start
# to finish and keep its lock (hold.php), and then does its work.
{
    echo '<?php namespace Meet;'
    tail -n +2 "$T/lock_fn.php"
    cat <<'PHP'
function overtaken($at) {
    global $argv;
    static $done = false;
    if ($done || $argv[4] !== $at) { return; }
    $done = true;
    $other = $argv[3] === 'root' ? 'web' : 'root';
    exec(implode(' ', array_map('escapeshellarg', [PHP_BINARY, $argv[1] . '/hold.php', $argv[1], $argv[2], $other, $argv[5]])) . ' > /dev/null 2>&1 & echo $!', $out);
    file_put_contents($argv[5] . '.pid', $out[0]);
    for ($i = 0; $i < 200 && !@filesize($argv[5]); $i++) { usleep(20000); clearstatcache(); }
}
function fopen($path, $mode) { overtaken('fopen'); return \fopen($path, $mode); }
function flock($handle, $how) { overtaken('flock'); return \flock($handle, $how); }
$r = acquire_upgrade_lock($argv[2], $argv[3] === 'root', $argv[1] . '/states');
echo is_array($r) ? 'GOT' : 'HELD', '|', file_get_contents($argv[5]), "\n";
PHP
} > "$T/meet.php"
cat > "$T/hold.php" <<'PHP'
<?php
require $argv[1] . '/lock_fn.php';
$r = acquire_upgrade_lock($argv[2], $argv[3] === 'root', $argv[1] . '/states');
file_put_contents($argv[4], is_array($r) ? 'ACQUIRED' : 'BUSY');
if (is_array($r)) { sleep(30); }
PHP
SITE="$T/html/site1"; mkdir -p "$SITE/uploads"
OWN="$T/states/site1/upgrade.lock"; OLD="$SITE/uploads/.upgrade.lock"
try() { php "$T/try.php" "$T" "$SITE" "$1"; }
hold() {   # root|web: a run that has the lock, until let_go
    MARKER="$T/marker.$1"; rm -f "$MARKER"
    php "$T/hold.php" "$T" "$SITE" "$1" "$MARKER" > /dev/null & HOLD_PID=$!
    for _ in $(seq 1 100); do [ -s "$MARKER" ] && break; sleep 0.05; done
    HOLDER="$(cat "$MARKER")"
}
let_go() { kill -9 "$HOLD_PID" 2>/dev/null; wait "$HOLD_PID" 2>/dev/null; }

echo "== root's lock is in root's own folder, and nothing of it in uploads/ =="
chk "fresh site: granted, one lock"        "$(try root)" "OK 1"
chk "in its folder, which others may enter" "$(stat -c '%a' "$T/states/site1")" "755"
chk "nobody else reads or writes the file" "$(stat -c '%a' "$OWN")" "600"
chk "none was made in uploads/"            "$(ls -A "$SITE/uploads" | wc -l)" "0"

echo "== a run that is not root has its lock in uploads/ =="
chk "granted"                              "$(try web)" "OK 1"
chk "and it is not made writable to all"   "$([ -f "$OLD" ] && find "$OLD" -perm -002 | wc -l)" "0"
chmod 640 "$OLD"
chk "root holds that one too where it is"  "$(try root)|$(stat -c '%a' "$OLD")" "OK 2|640"

echo "== what the web user puts in uploads/ under the lock's name is not followed =="
echo keep > "$T/target"; chmod 600 "$T/target"
rm -f "$OLD"; ln -s "$T/target" "$OLD"
chk "a link to a file: root leaves the file and its mode alone" "$(try root)|$(stat -c '%a' "$T/target")|$(cat "$T/target")" "OK 1|600|keep"
rm -f "$OLD"; ln -s "$T/not_there" "$OLD"
chk "a link to a missing file: root does not make it" "$(try root)|$([ -e "$T/not_there" ] && echo made || echo none)" "OK 1|none"
chk "nor does a run that is not root, and it says why" "$(try web | cut -d' ' -f1)|$([ -e "$T/not_there" ] && echo made || echo none)" "CANNOT|none"
rm -f "$OLD"; mkfifo "$OLD"
chk "a pipe holds nobody up" "$(timeout 10 php "$T/try.php" "$T" "$SITE" root)" "OK 1"
rm -f "$OLD"

echo "== a second run is refused while the first holds, whichever kind each is =="
for first in root web; do
    : > "$OLD"
    hold "$first"; chk "$first has the lock" "$HOLDER" "ACQUIRED"
    chk "a root run is turned away, and told which lock" "$(try root)" "HELD $([ $first = root ] && echo upgrade.lock || echo .upgrade.lock)"
    chk "and so is one that is not root"        "$(try web)" "HELD .upgrade.lock"
    let_go
    chk "a killed run never wedges the next one" "$(try root | cut -d' ' -f1)|$(try web | cut -d' ' -f1)" "OK|OK"
done
rm -f "$OLD"
hold root
chk "root's lock alone, no file in uploads/, turns away a run that is not root" "$(try web)" "HELD upgrade.lock"
let_go

echo "== two runs of different kinds that begin together: one of them gets it =="
meet() {   # KIND WHERE: a run of KIND, overtaken where it calls WHERE
    rm -f "$OLD" "$T/met" "$T/met.pid"
    timeout 30 php "$T/meet.php" "$T" "$SITE" "$1" "$2" "$T/met"
    kill -9 "$(cat "$T/met.pid")" 2>/dev/null
}
chk "root goes past while the other is about to make its file in uploads/" "$(meet web fopen)" "HELD|ACQUIRED"
chk "root goes past while the other is about to lock it"                    "$(meet web flock)" "HELD|ACQUIRED"
chk "the other goes past while root is about to open its own"               "$(meet root fopen)" "HELD|ACQUIRED"
chk "the other goes past while root is about to lock its own"               "$(meet root flock)" "HELD|ACQUIRED"
rm -f "$OLD"

echo "== a tick that asks by taking the lock for an instant turns nobody away =="
flock "$OWN" sleep 0.3 & sleep 0.1
chk "granted once the tick has let go" "$(try root | cut -d' ' -f1)" "OK"; wait
chk "putting a self-update's files back waits for it too" \
    "$(awk '/function self_update_restore\(/{p=1} p&&/upgrade_lock_try\(/{n++} p&&/^\t}$/{print n+0; exit}' "$SRC")" "1"

echo "== an unopenable lock is said as that, not as another run =="
# Root ignores the directory permission this case depends on, so the check can
# only mean anything for an unprivileged run. Skipping beats asserting something
# the kernel has already decided.
if [ "$(id -u)" -eq 0 ]; then
    echo "  SKIP: unwritable dir (running as root; 0500 does not stop root)"
else
    mkdir -p "$T/states/ro" "$T/html/ro/uploads"; chmod 500 "$T/states/ro"
    chk "says it could not be opened" "$(php "$T/try.php" "$T" "$T/html/ro" root | grep -c '^CANNOT .*/states/ro/upgrade.lock could not be opened: ')" "1"
    chmod 700 "$T/states/ro"
fi

echo "== the guard sits where it protects =="
call_line=$(grep -n 'upgrade_lock_handles = acquire_upgrade_lock' "$SRC" | head -1 | cut -d: -f1)
clear_line=$(grep -n 'Clearing staging area' "$SRC" | head -1 | cut -d: -f1)
chk "lock acquired in the action path"      "$([ -n "$call_line" ] && echo yes)" "yes"
chk "acquired before staging is cleared"    "$([ -n "$call_line" ] && [ -n "$clear_line" ] && [ "$call_line" -lt "$clear_line" ] && echo yes)" "yes"
claim_line=$(grep -n '^[[:space:]]*upgrade_claim_staging($stage_location);' "$SRC" | cut -d: -f1)
chk "a refused run has no staging of its own yet, so the other run's stays" \
    "$([ -n "$claim_line" ] && [ "$clear_line" -lt "$claim_line" ] && echo yes)|$(sed -n '/^\tfunction upgrade_abort(/,/^\t}/p' "$SRC" | grep -c 'rm -rf\|upgrade_clear_staging')" "yes|0"
chk "both places are named once, in one function" \
    "$(grep -c "'/uploads/.upgrade.lock'" "$SRC")|$(grep -c "'/upgrade.lock'" "$SRC")" "1|1"
chk "and the run turned away says which of them is held" \
    "$(sed -n "${call_line},$((call_line+6))p" "$SRC" | grep -c "holds the upgrade lock ' . htmlspecialchars(substr(")" "1"

unlock_line=$(grep -n 'release_upgrade_lock($upgrade_lock_handles)' "$SRC" | head -1 | cut -d: -f1)
passthru_line=$(grep -n 'passthru($cmd' "$SRC" | head -1 | cut -d: -f1)
chk "self-update re-exec releases the lock first" \
    "$([ -n "$unlock_line" ] && [ -n "$passthru_line" ] && [ "$unlock_line" -lt "$passthru_line" ] && echo yes)" "yes"

echo
if [ "$failed" -eq 0 ]; then
    echo "RESULT: PASS $passed $failed"
    exit 0
fi
echo "RESULT: FAIL $passed $failed"
exit 1
