#!/bin/bash
# @joinery-test
# name: prune_dev_scratch
# tier: safe
# parallel: true
# env: any
# needs: []
# timeout: 30
# covers: [maintenance_scripts/dev_tools/prune_dev_scratch.sh]
#
# The hourly scratch cleaner takes what ended sessions left and nothing a running
# session may still want. It runs here as a dry run on a made-up scratch folder,
# with made-up session records and transcripts: nothing real is read or removed.
# PRUNE_SCRIPT names another copy of the script to test.

set -u
SCRIPT="${PRUNE_SCRIPT:-$(cd "$(dirname "${BASH_SOURCE[0]}")/../../.." && pwd)/maintenance_scripts/dev_tools/prune_dev_scratch.sh}"
passed=0; failed=0
chk() {
    if [ "$2" = "$3" ]; then echo "  PASS: $1"; passed=$((passed+1))
    else echo "  FAIL: $1 (got '$2', want '$3')"; failed=$((failed+1)); fi
}
T="$(mktemp -d)" || exit 1
user=""
trap '[ -n "$user" ] && kill "$user" 2>/dev/null; rm -rf -- "${T:?}"' EXIT

running=11111111-1111-4111-8111-111111111111
ended=22222222-2222-4222-8222-222222222222
R="$T/scratch"
mkdir -p "$T/sessions" "$T/projects/p/$running/subagents" "$R/s/4000/scratchpad"
printf '{"pid": %d, "sessionId": "%s", "procStart": "%s"}' "$$" "$running" \
    "$(sed 's/^.*) //' "/proc/$$/stat" | awk '{print $20}')" > "$T/sessions/$$.json"
echo "wrote $R/s/2000/scratchpad/a.txt" > "$T/projects/p/$running.jsonl"
echo "wrote $R/s/3000/scratchpad/a.txt" > "$T/projects/p/$running/subagents/agent-a1.jsonl"
echo "wrote $R/s/1000/scratchpad/a.txt" > "$T/projects/p/$ended.jsonl"
for d in s/1000 s/200 s/2000 s/3000 s/5000 s/6000 s/notes "p/$ended" "p/$running"; do
    mkdir -p "$R/$d/scratchpad"; echo x > "$R/$d/scratchpad/a.txt"
done
find "$R" -exec touch -d '5 hours ago' {} +
touch "$R/s/5000/scratchpad/a.txt"
( cd "$R/s/6000/scratchpad" && exec sleep 25 ) & user=$!
sleep 0.3

out="$(SCRATCH_ROOT="$R" SESSIONS_DIR="$T/sessions" PROJECTS_DIR="$T/projects" bash "$SCRIPT" 2>&1)"
taken() { grep -qF "  $R/$1  (session ended" <<< "$out" && echo removed || echo kept; }

chk "a numbered scratchpad only an ended session names goes"        "$(taken s/1000)" removed
chk "so does one whose number begins a running session's"           "$(taken s/200)" removed
chk "one a running session's transcript names stays"                "$(taken s/2000)" kept
chk "one that an agent of a running session names stays"            "$(taken s/3000)" kept
chk "an empty one stays: a running session may not have used it"    "$(taken s/4000)" kept
chk "one written to in the last two hours stays"                    "$(taken s/5000)" kept
chk "one a process is working in stays"                             "$(taken s/6000)" kept
chk "a folder beside them that is no number stays"                  "$(taken s/notes)" kept
chk "an ended session's task folder goes"                           "$(taken "p/$ended")" removed
chk "a running session's task folder stays"                         "$(taken "p/$running")" kept
chk "a dry run removes nothing"                                     "$(find "$R" -name a.txt | wc -l)" 9

echo "RESULT: $passed passed, $failed failed"
[ "$failed" -eq 0 ]
