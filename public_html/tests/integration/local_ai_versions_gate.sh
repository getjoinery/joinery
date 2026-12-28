#!/bin/bash
# @joinery-test
# name: local_ai_versions
# tier: safe
# parallel: true
# env: any
# needs: []
# timeout: 60
# covers: [maintenance_scripts/dev_tools/local_ai_versions.sh, sync/jla/src/dist.rs]
#
# The nightly look for a newer Ollama or Splash than the Local AI app installs
# (maintenance_scripts/dev_tools/local_ai_versions.sh), on release pages made
# here and with a stand-in for the board's `card` command:
#   - a newer one opens one card that names it; the same news adds nothing;
#   - further news is a note on that card;
#   - once the app names the newest the card is done;
#   - a page that cannot be read, or names no version, changes nothing.

set -u
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../../.." && pwd)"
SCRIPT="$ROOT/maintenance_scripts/dev_tools/local_ai_versions.sh"
if [ ! -f "$ROOT/sync/jla/src/dist.rs" ]; then echo "SKIP: this tree has no app source"; echo "RESULT: PASS 0 0"; exit 0; fi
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

# The stand-in keeps the open card's number and what was written on it.
mkdir -p "$T/home/.local/bin"
cat > "$T/home/.local/bin/card" <<'CARD'
#!/bin/bash
D="$(dirname "$0")"
printf '%s\n' "${1}" >> "$D/calls"
case "$1" in
    find) [ -s "$D/open" ] && echo "$(cat "$D/open")    To do      Local AI app: a newer Ollama or Splash to try and name  [feature]" ;;
    new)  echo 512 > "$D/open"; printf '%s\n' "$*" > "$D/text" ;;
    show) cat "$D/text" ;;
    note) printf '%s\n' "$*" >> "$D/text" ;;
    done) : > "$D/open" ;;
esac
exit 0
CARD
chmod +x "$T/home/.local/bin/card"; : > "$T/home/.local/bin/calls"
calls() { grep -c "^$1\$" "$T/home/.local/bin/calls" 2>/dev/null || true; }
published() {
    mkdir -p "$T/pages/$1/releases"
    printf '%s' "$2" > "$T/pages/$1/releases/latest"
}
look() { HOME="$T/home" LOCAL_AI_RELEASES="file://$T/pages" bash "$SCRIPT" "$@" 2>&1; }

ollama="$(grep -m1 -oE 'ollama-darwin-[0-9.]+\.tgz' "$ROOT/sync/jla/src/dist.rs" | sed 's/^ollama-darwin-//; s/\.tgz$//')"
splash="$(grep -m1 -oE 'file: "splash-[^"]+\.tgz' "$ROOT/sync/jla/src/dist.rs" | sed 's/.*splash-//; s/\.tgz$//')"

echo "== pages that say nothing =="
look > /dev/null
published ollama/ollama "{\"tag_name\":\"v$ollama\"}"; published paperniuk/splash '{"message":"API rate limit exceeded"}'
chk "nothing is made of a page that names no version" "$(look | grep -c 'could not be read')$(calls new)" "10"

echo "== the newest are the ones the app names =="
published paperniuk/splash "{\"tag_name\":\"$splash\"}"
chk "it says so" "$(look)" "The app names the newest: Ollama $ollama, Splash $splash."
chk "and there is no card" "$(calls new)$(calls done)" "00"

echo "== a newer one =="
published ollama/ollama '{"tag_name":"v99.1.0"}'
chk "printing makes no card" "$(look --print)$(calls new)" "Ollama 99.1.0 is out; the app installs $ollama.0"
look > /dev/null; look > /dev/null
chk "one card, once, and no note for the same news" "$(calls new)$(calls note)" "10"
chk "which names both versions" "$(grep -c "Ollama 99.1.0 is out; the app installs $ollama\." "$T/home/.local/bin/text")" "1"
published paperniuk/splash '{"tag_name":"99.2-m1"}'
look > /dev/null; look > /dev/null
chk "further news is one note on it" "$(calls new)$(calls note)" "11"

echo "== the app names the newest =="
published ollama/ollama "{\"tag_name\":\"v$ollama\"}"; published paperniuk/splash "{\"tag_name\":\"$splash\"}"
look > /dev/null; look > /dev/null
chk "the card is done, once" "$(calls done)" "1"
chk "the night run looks" "$(grep -c '^bash .*local_ai_versions.sh' "$ROOT/maintenance_scripts/dev_tools/nightly_tests.sh")" "1"

echo
if [ "$failed" -eq 0 ]; then echo "RESULT: PASS $passed $failed"; exit 0; fi
echo "RESULT: FAIL $passed $failed"
exit 1
