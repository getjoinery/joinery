#!/usr/bin/env bash
# local_ai_versions.sh - is there a newer Ollama or Splash than the Local AI app installs?
#
# The app (sync/jla) names the exact Ollama and Splash it installs. An installed app
# offers a newer Ollama by itself, but a new installation starts with the named one, and
# a new Splash reaches people only when the app names it. So once a night this compares
# the two with what their makers publish and keeps one card on the work board, with what
# is newer. The card is done when the app names the newest.
#
#   local_ai_versions.sh               compare and keep the card
#   local_ai_versions.sh --print       compare and print, no card
#
# Run by nightly_tests.sh. LOCAL_AI_RELEASES names another place to ask than GitHub (the
# test's). A page that cannot be read changes nothing.
#
# @version 1.0

set -u
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
PINS="$ROOT/sync/jla/src/dist.rs"
FROM="${LOCAL_AI_RELEASES:-https://api.github.com/repos}"
TITLE="Local AI app: a newer Ollama or Splash to try and name"
export PATH="$HOME/.local/bin:/usr/local/bin:/usr/bin:/bin:${PATH:-}"

# The version the app names in a block of dist.rs.
named() {
    sed -n "/^pub static $1: Dist = Dist {/,/^};/s/^    version: \"\([^\"]*\)\",\$/\1/p" "$PINS"
}

# The newest published version, without the v some put in front.
newest() {
    curl -fsS --max-time 30 -A 'JoineryLocalAI-versions' "$FROM/$1/releases/latest" 2>/dev/null \
        | php -r '$v = json_decode((string)stream_get_contents(STDIN), true)["tag_name"] ?? ""; if (is_string($v) && preg_match("/^v?(\d[0-9A-Za-z.-]{0,30})\z/", $v, $m)) echo $m[1];'
}

ollama="$(named OLLAMA_MACOS)"
splash="$(named SPLASH)"
if [ -z "$ollama" ] || [ -z "$splash" ] || [ "$ollama" != "$(named OLLAMA_WINDOWS)" ]; then
    echo "The versions in $PINS cannot be read, or the Mac's Ollama is not the PC's." >&2
    exit 1
fi
new_ollama="$(newest ollama/ollama)"
new_splash="$(newest paperniuk/splash)"
if [ -z "$new_ollama" ] || [ -z "$new_splash" ]; then
    echo "What is published could not be read; nothing was changed." >&2
    exit 0
fi

said=""
[ "$new_ollama" = "$ollama" ] || said+="Ollama $new_ollama is out; the app installs $ollama. "
[ "$new_splash" = "$splash" ] || said+="Splash $new_splash is out; the app installs $splash. "
said="${said% }"
echo "${said:-The app names the newest: Ollama $ollama, Splash $splash.}"
[ "${1:-}" != "--print" ] || exit 0

command -v card >/dev/null 2>&1 || exit 0
n="$(card find "$TITLE" 2>/dev/null | awk -v t="$TITLE" 'index($0, t) && $1 ~ /^[0-9]+$/ {print $1; exit}')"
if [ -z "$said" ]; then
    [ -z "$n" ] || card done "$n"
elif [ -z "$n" ]; then
    card new "$TITLE" --label Feature --body "$said

To name a newer one: change its version, address, size, SHA-256 and room in sync/jla/src/dist.rs, try it on a Mac and a PC (for Splash also measure splash::PLANS again), then build the installers (sync/packaging/README.md). The card closes itself when the app names the newest."
elif ! card show "$n" 2>/dev/null | grep -qF "$said"; then
    card note "$n" "$said"
fi
