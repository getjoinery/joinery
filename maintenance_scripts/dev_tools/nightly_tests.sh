#!/usr/bin/env bash
# nightly_tests.sh - run every test on the last commit, once a night.
#
# Slow suites (slow: true, public_html/tests/lib/everyday.php) are left out of the runs a
# commit waits for, so this is where they run. It tests the last commit in a private
# copy, with nobody's unfinished edits. Every everyday suite runs; a slow one runs
# unless its pass of the last seven days still holds (run.php --slow-weekly), so each
# runs at least once a week.
#
# What it finds goes to three places:
#   logs/nightly_tests.log   one line a night, and the suites that failed with their
#                            first failed checks
#   the next runs            a scoped run names the suites that already failed here
#   the work board           a card, "Night test run failed", when something failed or an
#                            everyday limit is passed, or suites went untested; a note on that card while it
#                            goes on, and done when a night passes. Needs the `card`
#                            command; without it, the log is all.
#
# It also looks whether the Local AI app still installs the newest Ollama and Splash
# (local_ai_versions.sh), which has a card of its own.
#
#   nightly_tests.sh             run and report
#   nightly_tests.sh --report FILE EXIT   report on a run's JSON that is already there
#                                (what the tests use)
#
# Installed by hand in the crontab of the account that owns the tree:
#   10 7 * * * /var/www/html/SITE/maintenance_scripts/dev_tools/nightly_tests.sh
#
# @version 1.2 - runs local_ai_versions.sh too
# @version 1.1 - a slow suite's pass of the last seven days stands while nothing it tests has changed

set -u
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
LOG="${NIGHTLY_LOG:-$ROOT/logs/nightly_tests.log}"
TITLE="Night test run"
export PATH="$HOME/.cargo/bin:$HOME/.local/bin:/usr/local/bin:/usr/bin:/bin:${PATH:-}"

# Its verdict on the first line (pass, fail or none), the summary on the second,
# then what is wrong, a line each.
read_result() {
    php -r '
        require $argv[3];
        $j = json_decode((string)strrchr("\n" . trim((string)file_get_contents($argv[1])), "\n"), true);
        if (!is_array($j) || !isset($j["totals"]["tests"], $j["results"])) { echo "none\nThe run gave no result (exit $argv[2]).\n"; exit; }
        $wrong = array();
        foreach ($j["results"] as $r) {
            if ($r["status"] !== "fail") continue;
            $why = $r["fail_lines"] ?? array();
            foreach ($r["sections"] ?? array() as $s) foreach ($s["checks"] ?? array() as $c) if (($c["passed"] ?? null) === false) $why[] = $c["label"];
            if (!empty($r["note"])) array_unshift($why, $r["note"]);
            // A few suites are about the installed site and run in its tree, unfinished edits and all.
            $wrong[] = $r["path"] . (empty($r["in_place"]) ? "" : " (run in the shared tree, so an unfinished edit can be why)")
                . ($why ? ": " . mb_substr(preg_replace("/\s+/", " ", implode("; ", array_slice($why, 0, 3))), 0, 400) : "");
        }
        if ((int)$argv[2] !== 0 && !$wrong) $wrong[] = "The run ended with exit $argv[2] and no failed suite.";
        // A suite that did not run, or checked nothing, or skipped what it once checked, has not passed.
        $without = function ($path) { return isset(EVERYDAY_NIGHT_WITHOUT[$path]); };
        foreach ($j["skipped_needs"] ?? array() as $s) {
            $lacks = array_diff(explode(", ", (string)preg_replace("/^unmet needs: /", "", $s["reason"])), EVERYDAY_NIGHT_NEEDS);
            if ($lacks && !$without($s["path"])) $wrong[] = $s["path"] . " did not run: " . implode(", ", $lacks) . " is not there.";
        }
        foreach ($j["skipped_env"] ?? array() as $s) $wrong[] = $s["path"] . " did not run: " . $s["reason"];
        $more = (array)($j["skipped_more"] ?? array());
        foreach ($more as $path => $how) $wrong[] = "$path skipped checks it once ran: $how.";
        foreach ($j["checked_nothing"] ?? array() as $path) if (!isset($more[$path]) && !$without($path)) $wrong[] = "$path checked nothing.";
        $e = $j["everyday"] ?? null;
        if ($e && $e["known"] && $e["minutes"] > EVERYDAY_BUDGET_MIN) $wrong[] = sprintf("The everyday tests take %.1f minutes together and may take %d.", $e["minutes"], EVERYDAY_BUDGET_MIN);
        foreach ($e["over"] ?? array() as $path => $seconds) $wrong[] = sprintf("%s takes %.0f s and is not marked slow.", $path, $seconds);
        $t = $j["totals"];
        echo $wrong ? "fail" : "pass", "\n";
        $lent = (int)($j["reuse"]["reused"] ?? 0);
        printf("%s: %d of %d suites passed%s%s\n", $j["last_full"]["commit"] ?? "?", $t["tests_passed"], $t["tests"], $lent ? ", $lent of them slow ones on a pass of the last seven days" : "", $e && $e["known"] ? sprintf(", everyday tests %.1f minutes, slow %.0f", $e["minutes"], $e["slow_minutes"]) : "");
        foreach ($wrong as $w) echo "- ", $w, "\n";
    ' "$1" "$2" "$ROOT/public_html/tests/lib/everyday.php"
}

# The number of the open card this script made, or nothing. Its whole title: a card of
# somebody's own about the night run is not this script's to close.
open_card() {
    card find "$TITLE failed" 2>/dev/null | awk -v t="$TITLE failed" 'index($0, t) && $1 ~ /^[0-9]+$/ {print $1; exit}'
}

report() {
    local said verdict summary wrong n
    said="$(read_result "$1" "$2")"
    verdict="$(sed -n 1p <<<"$said")"
    summary="$(sed -n 2p <<<"$said")"
    wrong="$(tail -n +3 <<<"$said")"
    { echo "$(date -u +%FT%TZ) $verdict $summary"; [ -z "$wrong" ] || echo "$wrong"; } >> "$LOG"
    command -v card >/dev/null 2>&1 || return 0
    n="$(open_card)"
    if [ "$verdict" = pass ]; then
        [ -z "$n" ] || { card note "$n" "Passed: $summary" && card done "$n"; } >> "$LOG" 2>&1
        return 0
    fi
    # Nobody owns the run, so the card says what to do with it.
    if [ -n "$n" ]; then
        printf '%s\n%s\n' "$summary" "$wrong" | card note "$n" - >> "$LOG" 2>&1
    else
        card new "$TITLE failed" --label Bug --top --body "$(printf '%s\n\n%s\n\nRun one again with: php tests/run.php --only=PATH. The card closes itself after a night that passes.' "$summary" "$wrong")" >> "$LOG" 2>&1
    fi
}

if [ "${1:-}" = "--report" ]; then
    report "$2" "$3"
    exit 0
fi

bash "$ROOT/maintenance_scripts/dev_tools/local_ai_versions.sh" >> "$LOG" 2>&1

out="$(mktemp)" || exit 1
trap 'rm -f "${out:?}"' EXIT
php "$ROOT/public_html/tests/run.php" db --copy=HEAD --slow-weekly --json > "$out" 2>> "$LOG"
report "$out" "$?"
