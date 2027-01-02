#!/bin/bash
# @joinery-test
# name: restore_grows_data_root
# tier: safe
# parallel: true
# env: any
# needs: []
# timeout: 60
# covers: [maintenance_scripts/sysadmin_tools/host_runner_lock.sh, maintenance_scripts/sysadmin_tools/restore_chain.sh, maintenance_scripts/sysadmin_tools/restore_project.sh, maintenance_scripts/sysadmin_tools/restore_database.sh]
#
# The host converger grows a server's data root as it fills, and a restore holds
# the converger off (restore_runner_lock). So a restore grows it itself until it
# ends, however it ends (keep_data_root_growing, host_runner_lock.sh).
#
# Unprivileged, on a fixture host with a stand-in for joinery_data_root.sh, whose
# own growing is joinery_data_root's.

set -u
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../../.." && pwd)"
TOOLS="$ROOT/maintenance_scripts/sysadmin_tools"
passed=0; failed=0
pass() { echo "  PASS: $1"; passed=$((passed+1)); }
fail() { echo "  FAIL: $1"; [ -n "${2:-}" ] && echo "        $2"; failed=$((failed+1)); }

if [ "$(id -u)" = "0" ]; then
    echo "  SKIP: run unprivileged - as root this would grow the real data root"
    echo; echo "RESULT: PASS 0 0"; exit 0
fi

WORK="$(mktemp -d)"
trap 'rm -rf "${WORK:?}"' EXIT
echo "== The data root grows while a restore holds the converger off =="
# The converger's tick is what grows it, and a restore can write more than the
# room left before the next tick can run. A stand-in for joinery_data_root.sh
# counts how often it is asked and answers from a file. Asked any other way than
# grow nowait it counts nothing: a restore that waits for the data root's own
# lock seems to run on after its end, and is reported as failed.
# The checks wait more than they work, so their two halves run at the same time, each on a fixture of its own.
half() {  # FUNCTION
    WORK="$WORK/$1"; HOST="$WORK/host"; GTOOLS="$WORK/gtools"; ASKED="$WORK/asked"; ANSWER="$WORK/answer"
    SITE="rgrow_$$"; PROJECT="$WORK/$SITE"; LOCK="$PROJECT/cache/host_installers.lock"
    mkdir -p "$HOST/etc/joinery" "$GTOOLS" "$PROJECT"
    printf 'backing=file\nsource=/srv/joinery.img\n' > "$HOST/etc/joinery/data_root"
    grow_tool tick; echo 'data root: has room; nothing to grow' > "$ANSWER"
    "$1"
    echo "$passed $failed" > "$WORK/count"
}
grow_tool() { printf '#!/bin/bash\n[ "$*" = "grow nowait" ] && echo %s >> "%s"\ncat "%s"\n' "$1" "$ASKED" "$ANSWER" > "$GTOOLS/joinery_data_root.sh"; }
# A restore that lasts SECONDS, with DURING run in its middle.
grow_run() {  # SECONDS [DURING]
    : > "$ASKED"; rm -rf "$WORK/tmp"; mkdir -p "$WORK/tmp"
    TMPDIR="$WORK/tmp" JOINERY_HOST_ROOT="$HOST" JOINERY_GROW_EVERY_SECONDS=0.1 GTOOLS="$GTOOLS" DURING="${2:-}" SECS="$1" \
        bash -c "set -euo pipefail; source '$TOOLS/host_runner_lock.sh'; keep_data_root_growing \"\$GTOOLS\"; sleep \"\$SECS\"; eval \"\$DURING\"; sleep \"\$SECS\"" 2>"$WORK/err"
}
asked() { wc -l < "$ASKED"; }

its_end() {
said="$(grow_run 0.4)"; n=$(asked)
if [ "$n" -ge 3 ]; then pass "asked again and again until the restore ends ($n times)"; else fail "asked $n time(s) in a restore of 0.8 s" "$(cat "$WORK/err")"; fi
if [ -z "$said$(cat "$WORK/err")" ]; then pass "and nothing is said while there is room"; else fail "it speaks with nothing to say" "$said$(cat "$WORK/err")"; fi
sleep 0.4
if [ "$(asked)" = "$n" ] && [ -z "$(ls -A "$WORK/tmp")" ]; then pass "it ends with the restore, and leaves no file"; else fail "it outlived the restore, or left a file" "asked $(asked) after $n; $(ls -A "$WORK/tmp")"; fi
n0=$(date +%s%N); out="$(grow_run 0.2 'kill -9 $$')"; ms=$(( ($(date +%s%N) - n0) / 1000000 )); sleep 0.3; n=$(asked); sleep 0.4
if [ "$(asked)" = "$n" ] && [ "$ms" -lt 3000 ]; then pass "a restore that is killed ends it too, and nobody waits on its output"; else fail "a killed restore left it running" "asked $(asked) after $n, ${ms} ms"; fi
# What a restore started may live on with its pipe open. By then the converger's lock is free, and the loop has ended.
: > "$ASKED"
JOINERY_HOST_ROOT="$HOST" JOINERY_GROW_EVERY_SECONDS=5 bash -c "source '$TOOLS/host_runner_lock.sh'; hold_host_runner_lock '$SITE' '$PROJECT' && keep_data_root_growing '$GTOOLS'; sleep 0.1; sleep 2 9>&- & sleep 0.3" > /dev/null 2>&1
if [ "$(asked)" = 1 ] && flock -n "$LOCK" true; then pass "the converger's lock is free the moment the restore ends, whatever still holds its pipe"; else fail "the growing step holds the converger's lock" "asked $(asked)"; fi
: > "$ASKED"
JOINERY_HOST_ROOT="$HOST" JOINERY_GROW_EVERY_SECONDS=0.1 bash -c "source '$TOOLS/host_runner_lock.sh'; keep_data_root_growing '$GTOOLS'; sleep 2 & sleep 0.3" > /dev/null 2>&1
sleep 0.4; n=$(asked); sleep 0.5
if [ "$n" -ge 1 ] && [ "$(asked)" = "$n" ]; then pass "and it ends though its pipe is still held"; else fail "it runs on for as long as something holds its pipe" "asked $(asked) after $n"; fi
# The agent reads a restore's output to its end before it takes its exit code, so until then the restore's pid is
# still there. A caller in PHP, which does the same; bash would take the exit code meanwhile.
cat > "$WORK/restore.sh" <<EOF
source '$TOOLS/host_runner_lock.sh'
keep_data_root_growing '$GTOOLS'
sleep 0.3
echo restored
EOF
JOINERY_HOST_ROOT="$HOST" JOINERY_GROW_EVERY_SECONDS=0.1 timeout -s KILL 3 \
    php -r '$p = popen("exec bash " . escapeshellarg($argv[1]), "r"); file_put_contents($argv[2], stream_get_contents($p)); pclose($p);' "$WORK/restore.sh" "$WORK/read" 2>/dev/null
if grep -qx restored "$WORK/read" 2>/dev/null; then pass "a caller that reads to the end before it reaps gets the end"; else fail "a caller that reads to the end waits for ever"; fi
}

what_it_says() {
# Told to stop, with its whole group, in the middle of a growth: that is finished, and nothing is left behind.
printf '#!/bin/bash\necho start >> "%s"; sleep 0.5; echo end >> "%s"; echo "nothing to grow"\n' "$ASKED" "$ASKED" > "$GTOOLS/joinery_data_root.sh"
for sig in TERM HUP; do
    : > "$ASKED"; rm -rf "$WORK/tmp"; mkdir -p "$WORK/tmp"
    TMPDIR="$WORK/tmp" JOINERY_HOST_ROOT="$HOST" setsid bash -c "echo \$\$ > '$WORK/pid'; source '$TOOLS/host_runner_lock.sh'; keep_data_root_growing '$GTOOLS'; sleep 5" > /dev/null 2>&1 &
    for _ in $(seq 40); do [ -s "$ASKED" ] && break; sleep 0.05; done; kill -s "$sig" -- "-$(cat "$WORK/pid")"; wait $! 2>/dev/null; sleep 0.6
    if [ "$(paste -sd, "$ASKED")" = start,end ] && [ -z "$(ls -A "$WORK/tmp")" ]; then pass "SIG$sig to the whole group: the growth under way is finished, and no file is left"; else fail "SIG$sig cut a growth, or left a file" "$(paste -sd, "$ASKED"); $(ls -A "$WORK/tmp")"; fi
done
grow_tool tick
echo 'data root: grew from 16.0 GiB to 28.0 GiB' > "$ANSWER"
if [[ "$(grow_run 0.1)" == *"grew from 16.0 GiB to 28.0 GiB"* ]]; then pass "a growth is in the restore's output"; else fail "a growth is not said"; fi
echo 'data root: cannot grow: 1.0 GiB free of 16.0 GiB' > "$ANSWER"
grow_run 0.3 > /dev/null; c=$(grep -c 'WARNING: data root: cannot grow' "$WORK/err")
if [ "$c" = 1 ] && [ "$(asked)" -ge 3 ]; then pass "a root disk with nothing to give is said once, and asked on"; else fail "said $c time(s), asked $(asked)" "$(cat "$WORK/err")"; fi
grow_run 0.3 "printf 'echo new >> \"%s\"\n' '$ASKED' > '$GTOOLS/joinery_data_root.sh'" > /dev/null
if [ "$(grep -c new "$ASKED")" = 0 ] && [ "$(asked)" -ge 3 ]; then pass "the tools the restore puts in place are not run"; else fail "the restored tools were run" "$(cat "$ASKED")"; fi
grow_tool tick
printf 'backing=luks-file\n' > "$HOST/etc/joinery/data_root"; grow_run 0.1 > /dev/null
if [ "$(asked)" -ge 1 ]; then pass "an encrypted one in a file grows as well"; else fail "an encrypted data root in a file is not grown"; fi
printf 'backing=device\n' > "$HOST/etc/joinery/data_root"; grow_run 0.1 > /dev/null; n=$(asked)
rm -f "$HOST/etc/joinery/data_root"; grow_run 0.1 > /dev/null
if [ "$n$(asked)" = 00 ]; then pass "one on a device its provider grows, and a machine without one (a container): nothing is asked"; else fail "asked where there is nothing to grow"; fi
printf 'backing=file\n' > "$HOST/etc/joinery/data_root"; rm -f "$GTOOLS/joinery_data_root.sh"
if grow_run 0.1 > /dev/null && grep -q 'does not grow while this runs' "$WORK/err"; then pass "tools without the script: the restore goes on, and says so"; else fail "a missing script stops the restore, or is not said" "$(cat "$WORK/err")"; fi
}
( half its_end ) > "$WORK/its_end.out" 2>&1 &
( half what_it_says ) > "$WORK/what_it_says.out" 2>&1 &
wait
for h in its_end what_it_says; do
    cat "$WORK/$h.out"
    if read -r p f < "$WORK/$h/count"; then passed=$((passed+p)); failed=$((failed+f)); else fail "$h did not run to its end"; fi
done
if grep -q '"\${OBJECTS_ARGS\[@\]}" 9>&- 8>&-' "$TOOLS/restore_chain.sh" && [ "$(grep -v '^ *#' "$TOOLS/restore_database.sh" | grep -c '9>&- 8>&-')" = 1 ] \
   && [ "$(grep -v '^ *#' "$TOOLS/restore_database.sh" | grep -c '9>&-')" = 1 ]; then
    pass "what a restore starts as another account is not handed its pipe"
else
    fail "a child that runs as another account is handed the pipe on 8"
fi

echo "== Every restore grows it from the lock on, before its first write =="
first_line() { grep -n -m1 -F -- "$2" "$1" | cut -d: -f1; }
for f in restore_chain.sh restore_project.sh; do
    lock_at=$(first_line "$TOOLS/$f" 'hold_host_runner_lock '); grow_at=$(first_line "$TOOLS/$f" 'keep_data_root_growing "')
    write_at=$(first_line "$TOOLS/$f" "$([ $f = restore_chain.sh ] && echo 'mkdir -p "$PARENT"' || echo 'TEMP_DIR=$(restore_stage_dir')")
    if [ -n "$grow_at" ] && [ "$lock_at" -lt "$grow_at" ] && [ "$grow_at" -lt "$write_at" ]; then
        pass "$f grows the data root from the lock on, before its first write"
    else
        fail "$f does not keep the data root growing" "lock '${lock_at}', growing '${grow_at}', write '${write_at}'"
    fi
done

echo
echo "RESULT: $([ $failed -eq 0 ] && echo PASS || echo FAIL) $passed $failed"
[ $failed -eq 0 ]
