#!/bin/bash
# @joinery-test
# name: nightly_tests
# tier: safe
# parallel: true
# env: any
# needs: []
# timeout: 60
# covers: [maintenance_scripts/dev_tools/nightly_tests.sh, tests/lib/everyday.php]
#
# The night run's report (maintenance_scripts/dev_tools/nightly_tests.sh), on
# results made here and with a stand-in for the board's `card` command:
#   - a night with failures logs each suite and opens one card;
#   - the next one adds a note to that card, not a second card;
#   - a night that passes notes it and closes the card, and opens none;
#   - a run that ended with no result is a failure, not a pass;
#   - everyday tests over their budget, or one over its own limit, are one too;
#   - without the command the log still says it all.

set -u
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../../.." && pwd)"
SCRIPT="$ROOT/maintenance_scripts/dev_tools/nightly_tests.sh"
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

# The stand-in keeps the open card's number in a file, and every call in another.
mkdir -p "$T/home/.local/bin"
cat > "$T/home/.local/bin/card" <<'CARD'
#!/bin/bash
D="$(dirname "$0")"
printf '%s\n' "$*" >> "$D/calls"
case "$1" in
    find) [ -s "$D/open" ] && echo "$(cat "$D/open")    To do      Night test run failed  [bug]" ;;
    new)  echo 512 > "$D/open"; echo "card 512" ;;
    note) [ "$3" = - ] && cat >> "$D/notes" ;;
    done) : > "$D/open" ;;
esac
exit 0
CARD
chmod +x "$T/home/.local/bin/card"
calls() { grep -c "^$1" "$T/home/.local/bin/calls" 2>/dev/null || true; }
night() { HOME="$T/home" NIGHTLY_LOG="$T/log" bash "$SCRIPT" --report "$1" "${2:-0}"; }

EVERY='"everyday":{"known":true,"minutes":25.5,"slow_minutes":61.2,"over":[]},"last_full":{"commit":"abc1234"}'
echo '{"totals":{"tests":3,"tests_passed":3},"results":[{"path":"tests/a_test.php","status":"pass"}],'"$EVERY"'}' > "$T/pass.json"
echo '{"totals":{"tests":3,"tests_passed":1},"results":[{"path":"tests/a_test.php","status":"pass"},
{"path":"tests/b_gate.sh","status":"fail","note":"timed out","fail_lines":["the $first `line`"]},{"path":"tests/c_test.php","status":"fail","sections":[{"checks":[{"label":"fine","passed":true},{"label":"the row is there","passed":false}]}]}],'"$EVERY"'}' | tr -d '\n' > "$T/fail.json"

echo "== a night that passes, with no card open =="
night "$T/pass.json"
chk "it is logged in one line, with the commit and the minutes" "$(cut -d' ' -f2- "$T/log")" "pass abc1234: 3 of 3 suites passed, everyday tests 25.5 minutes, slow 61"
chk "and no card is made or touched" "$(calls new)$(calls note)$(calls done)" "000"
sed 's/^{/{"reuse":{"reused":2},/' "$T/pass.json" > "$T/lent.json"; : > "$T/log"; night "$T/lent.json"
chk "slow suites whose pass of the week stood are counted" "$(cut -d' ' -f2- "$T/log")" "pass abc1234: 3 of 3 suites passed, 2 of them slow ones on a pass of the last seven days, everyday tests 25.5 minutes, slow 61"
chk "the night runs every everyday suite, and the slow ones by that rule" "$(grep -c 'run.php" db --copy=HEAD --slow-weekly --json' "$SCRIPT")" "1"

echo "== a night with failures =="
night "$T/fail.json" 1
chk "both suites are logged with why" "$(grep -c '^- tests/b_gate.sh: timed out; the $first `line`$\|^- tests/c_test.php: the row is there$' "$T/log")" "2"
chk "one card is made" "$(calls new)" "1"
chk "and it names them" "$(grep -c 'tests/b_gate.sh\|tests/c_test.php' "$T/home/.local/bin/calls")" "2"
night "$T/fail.json" 1
chk "the next one adds a note to that card" "$(calls new):$(calls 'note 512'):$(grep -c 'tests/c_test.php' "$T/home/.local/bin/notes")" "1:1:1"

echo "== it passes again =="
night "$T/pass.json"
chk "the card is noted and closed" "$(calls 'note 512'):$(calls 'done 512')" "2:1"
night "$T/pass.json"
chk "once" "$(calls 'done 512')" "1"

echo "== a run with no result, and the everyday limits =="
echo 'PHP Fatal error' > "$T/none.json"
night "$T/none.json" 255
chk "no result is not a pass" "$(grep -c ' none The run gave no result (exit 255).$' "$T/log"):$(calls new)" "1:2"
sed 's/"minutes":25.5/"minutes":31.4/; s/"over":\[\]/"over":{"tests\/d_test.php":12.4}/' "$T/pass.json" > "$T/over.json"
: > "$T/log"; night "$T/over.json"
chk "over the budget is said, and so is a suite over its own limit" "$(grep -c '^- The everyday tests take 31.4 minutes together and may take 30.$\|^- tests/d_test.php takes 12 s and is not marked slow.$' "$T/log")" "2"
chk "and the night is not a pass" "$(head -1 "$T/log" | cut -d' ' -f2)" "fail"

echo "== a night that tested less than it should =="
less() { sed "s|\"everyday\":|$1,\"everyday\":|" "$T/pass.json" > "$T/less.json"; : > "$T/log"; night "$T/less.json" "${2:-0}"; echo "$(head -1 "$T/log" | cut -d' ' -f2):$(sed -n 2p "$T/log")"; }
chk "a suite whose need is gone" "$(less '"skipped_needs":[{"name":"a","path":"tests/a_test.php","reason":"unmet needs: root, test-db"}]')" "fail:- tests/a_test.php did not run: test-db is not there."
chk "one that skipped checks it once ran" "$(less '"skipped_more":{"tests/a_test.php":"19 checks, 1 skipped; 39 at its fullest"},"checked_nothing":["tests/a_test.php"]')" "fail:- tests/a_test.php skipped checks it once ran: 19 checks, 1 skipped; 39 at its fullest."
chk "one that checked nothing" "$(less '"checked_nothing":["tests/a_test.php"]')" "fail:- tests/a_test.php checked nothing."
chk "a run that ended badly with no failed suite" "$(less '"skipped_more":{}' 255)" "fail:- The run ended with exit 255 and no failed suite."
chk "but not a need for another machine, nor what this one never has" "$(less '"skipped_needs":[{"path":"tests/a_test.php","reason":"unmet needs: root"},{"path":"tests/security/unseal_daemon_gate.sh","reason":"unmet needs: unseal-daemon"}],"checked_nothing":["tests/schema/db_role_ownership_test.php"]')" "pass:"

echo "== somebody's own card about the night run =="
sed -i 's/Night test run failed  /Night test run: start it later  /' "$T/home/.local/bin/card"; echo 77 > "$T/home/.local/bin/open"
night "$T/pass.json"
chk "is left alone" "$(calls 'note 77')$(calls 'done 77')" "00"

echo "== without the card command =="
mv "$T/home/.local/bin/card" "$T/home/card.away"; : > "$T/log"
if PATH=/usr/bin:/bin command -v card >/dev/null 2>&1; then echo "  SKIP: this machine has the command for everybody"
else
    night "$T/fail.json" 1; rc=$?
    chk "the log says it all" "$rc:$(grep -c '^- ' "$T/log")" "0:2"
fi

echo
if [ "$failed" -eq 0 ]; then echo "RESULT: PASS $passed $failed"; exit 0; fi
echo "RESULT: FAIL $passed $failed"
exit 1
