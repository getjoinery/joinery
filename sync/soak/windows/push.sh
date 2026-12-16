#!/bin/bash
# From the dev box: put a source tree and this line's scripts on the Windows
# test box (ssh host WIN_SSH, default winbox), and start a build there.
#
# The tree is the repo's HEAD by default (git archive, so exactly what is
# committed and nothing in the working copy), or any directory holding a
# sync/ tree. The build stages new binaries; the line picks them up at the
# start of its next run (reset.ps1), never under a run in flight.
#
# usage: push.sh [--scripts-only] [--label TEXT] [DIR]
#        DIR contains sync/ (default: git HEAD); TEXT names that tree in the
#        run logs (default: the commit, or the tree's content hash)

set -euo pipefail

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO=/var/www/html/joinerytest
WIN=${WIN_SSH:-winbox}

scripts_only=0
label=
while [ $# -gt 0 ]; do
	case "$1" in
		--scripts-only) scripts_only=1; shift ;;
		--label) label=$2; shift 2 ;;
		*) break ;;
	esac
done
DIR=${1:-}

BOX=(ssh -o ConnectTimeout=15 -o BatchMode=yes "$WIN")
BOX_SCP=(scp -q -o ConnectTimeout=15 -o BatchMode=yes)

work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT

echo "== scripts to C:\\soak-win"
"${BOX[@]}" 'New-Item -ItemType Directory -Force C:\soak-win | Out-Null'
for f in build.ps1 device.ps1 forever.ps1 install.ps1 power.ps1 provision.ps1 reset.ps1 fleet.json; do
	"${BOX_SCP[@]}" "$HERE/$f" "$WIN:C:/soak-win/$f"
done
[ "$scripts_only" = 1 ] && { echo "== done (scripts only)"; exit 0; }

if [ -z "$DIR" ]; then
	DIR="$work/tree"
	mkdir -p "$DIR"
	git -C "$REPO" archive HEAD sync | tar x -C "$DIR"
	source="$(git -C "$REPO" log -1 --format='%h %s')"
else
	source="tree $DIR ($(cd "$DIR" && find sync -type f -not -path '*/target/*' -print0 | sort -z | xargs -0 cat | md5sum | cut -c1-8))"
fi
[ -n "$label" ] && source="$label"
echo "$source" > "$work/SOURCE"
echo "== source: $source"
tar -czf "$work/sync-src.tgz" --exclude=target --exclude=.git -C "$DIR" sync -C "$work" --transform 's,^SOURCE$,sync/SOURCE,' SOURCE
"${BOX_SCP[@]}" "$work/sync-src.tgz" "$WIN:C:/soak-win/sync-src.tgz"

echo "== building (SoakWin-Build); read: Get-Content C:\\soak-win\\build.log -Tail 30"
"${BOX[@]}" 'Start-ScheduledTask SoakWin-Build'
