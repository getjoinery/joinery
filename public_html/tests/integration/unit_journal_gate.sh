#!/bin/bash
# @joinery-test
# name: unit_journal
# tier: safe
# parallel: true
# env: any
# needs: []
# timeout: 120
# covers: [maintenance_scripts/sysadmin_tools/unit_journal.sh]
#
# unit_journal.sh is what the agent's unit_journal observe word runs as root
# (specs/disk_headroom_and_unit_diagnosis.md § 8). This gate pins its
# contract: a unit outside the compiled list is refused and nothing is read;
# the line count is clamped here rather than trusted; the object always has
# every key; the journal — the one thing this script prints that it did not
# compose — survives quotes, backslashes and control characters as valid JSON;
# stdin changes nothing; and the script never runs a write.

set -u
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../../.." && pwd)"
SCRIPT="$ROOT/maintenance_scripts/sysadmin_tools/unit_journal.sh"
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

jv() {
    php -r '
        $o = json_decode(file_get_contents($argv[1]), true);
        if (!is_array($o)) { echo "NOTJSON"; exit; }
        $path = $argv[2]; $v = $o;
        if ($path !== "") { foreach (explode(".", $path) as $k) { if (!is_array($v) || !array_key_exists($k, $v)) { echo "ABSENT"; exit; } $v = $v[$k]; } }
        if ($argv[3] === "type") { echo is_array($v) ? (array_is_list($v) ? "list" : "object") : gettype($v); exit; }
        if ($argv[3] === "count") { echo is_array($v) ? count($v) : "NOTLIST"; exit; }
        if ($argv[3] === "keys") { echo is_array($v) ? implode(",", array_keys($v)) : "NOTOBJ"; exit; }
        echo is_bool($v) ? ($v ? "true" : "false") : (is_scalar($v) ? $v : json_encode($v));
    ' "$1" "$2" "${3:-value}"
}

KEYS="unit,load_state,active_state,sub_state,result,exit_status,last_run_unix,lines_requested,lines_returned,journal,window,count"

echo "=== A unit outside the list is refused, and nothing is read ==="
# The list is the whole vocabulary. Each of these is something an operator
# might plausibly type or an attacker might plausibly send.
for bad in "sshd" "ssh" "mysql" "man-db.service" "man-db ; rm -rf /" "../../etc/shadow" "*" ""; do
    out="$(bash "$SCRIPT" "$bad" 10 2>"$T/err")"; rc=$?
    chk "refused: '$bad' (exit 2)" "$rc" "2"
    chk "refused: '$bad' printed no object" "$(printf '%s' "$out" | wc -c)" "0"
    chk "refused: '$bad' said why" "$(grep -c 'is not a unit this node will read' "$T/err")" "1"
done

echo "=== A unit on the list reads, and the object is whole ==="
bash "$SCRIPT" cron 5 > "$T/cron.json" 2> "$T/cron.err"; rc=$?
chk "exit 0" "$rc" "0"
chk "one line" "$(wc -l < "$T/cron.json")" "1"
chk "nothing on stderr" "$(wc -c < "$T/cron.err")" "0"
chk "a JSON object" "$(jv "$T/cron.json" "" type)" "object"
chk "every key present, in order" "$(jv "$T/cron.json" "" keys)" "$KEYS"
chk "the unit is named as a unit file" "$(jv "$T/cron.json" unit)" "cron.service"
chk "the journal is a list" "$(jv "$T/cron.json" journal type)" "list"
chk "lines_returned matches the list" "$(jv "$T/cron.json" lines_returned)" "$(jv "$T/cron.json" journal count)"

echo "=== The line count is clamped here, not trusted ==="
chk "over the cap clamps to 200" "$(bash "$SCRIPT" man-db 9999 | php -r 'echo json_decode(file_get_contents("php://stdin"), true)["lines_requested"];')" "200"
chk "zero clamps to 1" "$(bash "$SCRIPT" man-db 0 | php -r 'echo json_decode(file_get_contents("php://stdin"), true)["lines_requested"];')" "1"
chk "nonsense falls back to the default" "$(bash "$SCRIPT" man-db 'abc; reboot' | php -r 'echo json_decode(file_get_contents("php://stdin"), true)["lines_requested"];')" "100"
chk "a missing count falls back to the default" "$(bash "$SCRIPT" man-db | php -r 'echo json_decode(file_get_contents("php://stdin"), true)["lines_requested"];')" "100"

echo "=== Journal text is hostile, and stays inside its JSON string ==="
mkdir -p "$T/bin"
cat > "$T/bin/systemctl" <<'STUB'
#!/bin/bash
case "$*" in
    *LoadState*)    echo loaded ;;
    *ActiveState*)  echo failed ;;
    *SubState*)     echo failed ;;
    *Result*)       echo exit-code ;;
    *ExecMainStatus*) echo 1 ;;
    *ExecMainExitTimestamp*) echo "Tue 2026-09-22 04:15:43 UTC" ;;
    *) echo "" ;;
esac
STUB
cat > "$T/bin/journalctl" <<'STUB'
#!/bin/bash
printf '%s\n' 'a line with "double quotes" and a \backslash\'
printf '%s\n' 'a line with a tab	and a bell'
printf '%s\n' 'mandb: can'"'"'t write to /var/cache/man: No space left on device'
STUB
chmod +x "$T/bin/systemctl" "$T/bin/journalctl" 2>/dev/null || true
PATH="$T/bin:$PATH" bash "$SCRIPT" man-db 10 > "$T/stub.json" 2>/dev/null
chk "stubbed run: still one JSON object" "$(jv "$T/stub.json" "" type)" "object"
chk "stubbed run: the verdict is read" "$(jv "$T/stub.json" result)/$(jv "$T/stub.json" exit_status)" "exit-code/1"
chk "stubbed run: the timestamp became seconds" "$(jv "$T/stub.json" last_run_unix)" "1790050543"
chk "stubbed run: three lines" "$(jv "$T/stub.json" journal count)" "3"
chk "quotes and backslashes survive as text, not as syntax" "$(jv "$T/stub.json" journal.0)" 'a line with "double quotes" and a \backslash\'
chk "the ENOSPC line is readable" "$(jv "$T/stub.json" journal.2 | grep -c 'No space left on device')" "1"

echo "=== postgresql reads the cluster unit, not the umbrella ==="
# The umbrella postgresql.service is a /bin/true oneshot with no journal; the
# database's lines are under postgresql@<version>-main.service.
mkdir -p "$T/pg"
cat > "$T/pg/systemctl" <<'STUB'
#!/bin/bash
case "$*" in
    *list-units*--state=active*) echo "postgresql@16-main.service loaded active running PostgreSQL Cluster 16-main" ;;
    *list-units*) echo "postgresql@16-main.service loaded active running PostgreSQL Cluster 16-main" ;;
    *LoadState*)   echo loaded ;;
    *ActiveState*) echo active ;;
    *SubState*)    echo running ;;
    *Result*)      echo success ;;
    *) echo "" ;;
esac
STUB
cat > "$T/pg/journalctl" <<'STUB'
#!/bin/bash
echo "journalctl $*"
STUB
chmod +x "$T/pg/systemctl" "$T/pg/journalctl" 2>/dev/null || true
PATH="$T/pg:$PATH" bash "$SCRIPT" postgresql 5 > "$T/pg.json" 2>/dev/null
chk "the unit read is the active cluster" "$(jv "$T/pg.json" unit)" "postgresql@16-main.service"
chk "its journal is the one asked for" "$(jv "$T/pg.json" journal.0 | grep -c -- '-u postgresql@16-main.service')" "1"
cat > "$T/pg/systemctl" <<'STUB'
#!/bin/bash
case "$*" in
    *list-units*--state=active*) echo "" ;;
    *list-units*) printf '%s\n' "postgresql@14-main.service loaded failed failed X" "postgresql@16-main.service loaded inactive dead X" ;;
    *LoadState*) echo loaded ;;
    *) echo "" ;;
esac
STUB
PATH="$T/pg:$PATH" bash "$SCRIPT" postgresql 5 > "$T/pg2.json" 2>/dev/null
chk "with none active, the newest cluster is read" "$(jv "$T/pg2.json" unit)" "postgresql@16-main.service"
cat > "$T/pg/systemctl" <<'STUB'
#!/bin/bash
case "$*" in
    *list-units*) echo "postgresql@x;reboot.service loaded active running X" ;;
    *LoadState*) echo loaded ;;
    *) echo "" ;;
esac
STUB
PATH="$T/pg:$PATH" bash "$SCRIPT" postgresql 5 > "$T/pg3.json" 2>/dev/null
chk "a name that is not a cluster unit falls back to the umbrella" "$(jv "$T/pg3.json" unit)" "postgresql.service"

echo "=== Stdin changes nothing, and an argument that is not what it asks for refuses ==="
echo "some stdin the script must ignore" | bash "$SCRIPT" cron 5 > "$T/extra.json" 2>/dev/null
chk "stdin is ignored" "$(jv "$T/extra.json" "" keys)|$(jv "$T/extra.json" unit)" "$KEYS|cron.service"
chk "with no window asked, window and count are null" "$(jv "$T/extra.json" window)|$(jv "$T/extra.json" count)" "null|null"
chk "an older agent's dashes are no window" "$(bash "$SCRIPT" cron 5 - - - | php -r '$o = json_decode(file_get_contents("php://stdin"), true); echo json_encode($o["window"]), json_encode($o["count"]);')" "nullnull"
# A window that was asked for and not applied would answer another question,
# so anything that is not the integer or the marker refuses, and reads nothing.
for bad in "cron 5 /etc/passwd" "cron 5 -1 5" "cron 5 10081 5" "cron 5 0 0" "cron 5 0 61" "cron 5 0 10081 not_run" \
           "cron 5 0 5 password" "cron 5 0 5 .*" "cron 5 1h 5" "cron 5 0 @1700000000" "cron 5 0 5;reboot" "cron 5 0 1e3" "cron 5 --since=yesterday"; do
    # shellcheck disable=SC2086
    out="$(bash "$SCRIPT" $bad 2>"$T/err")"; rc=$?
    chk "refused: '$bad' (exit 2, no object, a reason)" "$rc|$(printf '%s' "$out" | wc -c)|$(wc -l < "$T/err")" "2|0|1"
done

echo "=== A window is two ends in seconds the script computed, and the first lines of it ==="
mkdir -p "$T/win"
cp "$T/bin/systemctl" "$T/win/systemctl"
cat > "$T/win/journalctl" <<'STUB'
#!/bin/bash
echo "$*" >> "$WIN_CALLS"
echo "-- Boot 0123 --"
case "$*" in
    *"-o cat"*)
        echo "Not run: utils/x.php was started as root and is not one of root's tools"
        echo "core installers: WARNING - install_agent.sh failed"
        echo "Main process exited, code=exited, status=70/SOFTWARE"
        echo "something exited 700 times, status=701"
        echo "ordinary line for jane@example.org"
        ;;
    *)
        for i in 1 2 3 4 5; do echo "2026-12-14T10:0$i:00+0000 host unit[1]: window line $i"; done
        ;;
esac
STUB
chmod +x "$T/win/systemctl" "$T/win/journalctl" 2>/dev/null || true
export WIN_CALLS="$T/win_calls"
: > "$WIN_CALLS"
before="$(date -u +%s)"
PATH="$T/win:$PATH" bash "$SCRIPT" cron 3 120 30 - > "$T/win.json" 2>/dev/null
after="$(date -u +%s)"
chk "a JSON object with every key" "$(jv "$T/win.json" "" keys)" "$KEYS"
chk "the first three lines of the window, not journalctl's own notes" "$(jv "$T/win.json" lines_returned)|$(jv "$T/win.json" journal.0 | grep -c 'window line 1')|$(grep -c 'Boot' "$T/win.json")" "3|1|0"
chk "the window holds five lines in all" "$(jv "$T/win.json" window.lines)" "5"
ws="$(jv "$T/win.json" window.start_unix)"; we="$(jv "$T/win.json" window.end_unix)"
chk "the window is thirty minutes long" "$(( we - ws ))" "1800"
chk "and ends two hours back from now" "$(( we >= before - 7200 && we <= after - 7200 ? 1 : 0 ))" "1"
chk "journalctl was given the two ends as seconds, and nothing else of a time" \
    "$(grep -c -- "--since=@${ws} --until=@${we}" "$WIN_CALLS")|$(grep -vc -- "--since=@[0-9]* --until=@[0-9]* " "$WIN_CALLS")" "2|0"
chk "no count was asked" "$(jv "$T/win.json" count)" "null"
: > "$WIN_CALLS"
PATH="$T/win:$PATH" bash "$SCRIPT" cron 3 - 10 - > "$T/win2.json" 2>/dev/null
chk "a length alone is a window ending now" "$(( $(jv "$T/win2.json" window.end_unix) - $(jv "$T/win2.json" window.start_unix) ))" "600"
PATH="$T/win:$PATH" bash "$SCRIPT" cron 3 60 - - > "$T/win3.json" 2>/dev/null
chk "an end alone is an hour's window" "$(( $(jv "$T/win3.json" window.end_unix) - $(jv "$T/win3.json" window.start_unix) ))" "3600"

echo "=== A count is one number over the window, and no line ==="
for pair in "not_run:1" "installer_failed:1" "exit_70:1"; do
    PATH="$T/win:$PATH" bash "$SCRIPT" joinery-host-converger 200 0 10080 "${pair%%:*}" > "$T/count.json" 2>/dev/null
    chk "${pair%%:*} is counted" "$(jv "$T/count.json" count.marker)|$(jv "$T/count.json" count.matches)" "${pair%%:*}|${pair##*:}"
    chk "  and no line comes back with it" "$(jv "$T/count.json" lines_returned)|$(jv "$T/count.json" journal count)|$(grep -c 'jane\|Not run\|WARNING' "$T/count.json")" "0|0|0"
done
chk "a counted window may be a week long" "$(( $(jv "$T/count.json" window.end_unix) - $(jv "$T/count.json" window.start_unix) ))" "604800"
chk "a count with no window given is over the last hour" \
    "$(PATH="$T/win:$PATH" bash "$SCRIPT" cron 5 - - not_run 2>/dev/null | php -r '$o = json_decode(file_get_contents("php://stdin"), true); echo $o["window"]["end_unix"] - $o["window"]["start_unix"];')" "3600"
cat > "$T/win/journalctl" <<'STUB'
#!/bin/bash
exit 1
STUB
PATH="$T/win:$PATH" bash "$SCRIPT" cron 5 0 5 not_run > "$T/count_bad.json" 2>/dev/null
chk "a journal that could not be read is unknown, not zero" "$(jv "$T/count_bad.json" count.matches)|$(jv "$T/count_bad.json" window.lines)" "unknown|unknown"

echo "=== Static pins ==="
chk "the unit list holds fourteen names" "$(sed -n '/^UNITS=(/,/^)/p' "$SCRIPT" | tr ' ' '\n' | grep -c -E '^[a-z0-9][a-z0-9._-]*$')" "14"
chk "sshd is not one of them" "$(sed -n '/^UNITS=(/,/^)/p' "$SCRIPT" | grep -c -w -E 'sshd|ssh')" "0"
chk "the line cap is 200" "$(grep -c '^MAX_LINES=200' "$SCRIPT")" "1"
chk "every command runs under the per-command timeout" "$(grep -c '^run() { timeout "\$CMD_TIMEOUT"' "$SCRIPT")" "1"
chk "journalctl is read-only and bounded" "$(grep -c 'run journalctl -u "\$SERVICE" -n "\$LINES"' "$SCRIPT")" "1"
chk "every journalctl call names the unit, and a window only by its two computed ends" \
    "$(grep -c 'journalctl' "$SCRIPT" | tr -d '\n')|$(grep 'run journalctl' "$SCRIPT" | grep -vc -- '-u "\$SERVICE" \(-n "\$LINES"\|--since="@\${WINDOW_START}" --until="@\${WINDOW_END}"\) --no-pager')" "$(grep -c 'journalctl' "$SCRIPT")|0"
chk "three markers, each a pattern compiled here" "$(sed -n '/^marker_pattern()/,/^}/p' "$SCRIPT" | grep -c ') *printf')" "3"
chk "a window is at most an hour of lines and a week of count" "$(grep -c '^MAX_AGO_MINUTES=10080\|^MAX_WINDOW_MINUTES=60' "$SCRIPT")" "2"
chk "no systemctl verb but show and list-units" "$(grep -o 'systemctl [a-z-]*' "$SCRIPT" | sort -u | tr '\n' ' ')" "systemctl list-units systemctl show "
chk "nothing writes: no tee, no redirect into /etc or /var, no rm, no mv" "$(grep -c -E '\btee\b|> */(etc|var)|\brm |\bmv |\bcp ' "$SCRIPT")" "0"
chk "no reset-failed here: clearing a unit is a different word" "$(grep -c 'reset-failed' "$SCRIPT")" "0"
chk "exit 0 is the last thing it does" "$(tail -n 1 "$SCRIPT")" "exit 0"

echo
echo "unit_journal gate: $passed passed, $failed failed"
[ "$failed" -eq 0 ]
