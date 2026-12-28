#!/bin/bash
# Remove Joinery Local AI from this Mac. Run as root (the app runs it through
# an administrator prompt; `sudo bash uninstall.sh` works too).
#
#   uninstall.sh [--keep-models] [--user NAME]
#
# With the app stopped, it is run once more as the person to leave every site
# it is paired with (each site is told, and the passwords go from the
# keychain). Then this removes the login
# item, the graphics memory service (and puts back the limit there before), the
# app, and the person's app folder. --keep-models keeps that folder with its
# models, less the programs that ran them.
set -u
LABEL="com.getjoinery.localai"
GPU_LABEL="com.getjoinery.localai.gpu-limit"
KEEP=0
WHO=""
while [ $# -gt 0 ]; do
	case "$1" in
		--keep-models) KEEP=1 ;;
		--user) shift; WHO="${1:-}" ;;
	esac
	shift
done
if [ "$(id -u)" -ne 0 ]; then
	echo "Run this as an administrator: sudo bash \"$0\"" >&2
	exit 1
fi

for uid in $(ps -axo uid=,comm= | awk '/joinery-local-ai$/ {print $1}' | sort -u); do
	launchctl bootout "gui/$uid/$LABEL" 2>/dev/null || true
done
pkill -x joinery-local-ai 2>/dev/null || true
RUNNERS="Joinery Local AI(\.app/Contents/Resources/(ollama|splash)|/(ollama|splash)-[^/]+)/"
pkill -f "$RUNNERS" 2>/dev/null || true

# Leave every site. The app is stopped, so this run is the only copy and is
# not turned away as a second one. It runs as the person, in their own login
# session, because their keychain is where the passwords are. Bounded: a site
# that does not answer does not hold the removal up.
APP_BIN="/Applications/Joinery Local AI.app/Contents/MacOS/joinery-local-ai"
[ -n "$WHO" ] || WHO=$(stat -f%Su /dev/console 2>/dev/null || true)
if [ -n "$WHO" ] && [ "$WHO" != "root" ] && [ -x "$APP_BIN" ]; then
	who_uid=$(id -u "$WHO" 2>/dev/null || true)
	if [ -n "$who_uid" ]; then
		sleep 1
		launchctl asuser "$who_uid" sudo -H -u "$WHO" "$APP_BIN" --unpair >/dev/null 2>&1 &
		leaving=$!
		for _ in $(seq 1 90); do
			kill -0 "$leaving" 2>/dev/null || break
			sleep 1
		done
		kill "$leaving" 2>/dev/null || true
		pkill -x joinery-local-ai 2>/dev/null || true
	fi
fi

# Splash gives a request it is on a moment to end; its files go next.
for _ in $(seq 1 20); do
	pgrep -f "$RUNNERS" >/dev/null 2>&1 || break
	sleep 0.5
done
pkill -9 -f "$RUNNERS" 2>/dev/null || true

rm -f "/Library/LaunchAgents/$LABEL.plist"
launchctl bootout "system/$GPU_LABEL" 2>/dev/null || true
rm -f "/Library/LaunchDaemons/$GPU_LABEL.plist"
# Put back the limit that was there before the app (0 is the system default).
STATE_DIR="/Library/Application Support/Joinery Local AI"
previous=$(cat "$STATE_DIR/previous-gpu-limit" 2>/dev/null || echo 0)
case "$previous" in ''|*[!0-9]*) previous=0 ;; esac
/usr/sbin/sysctl "iogpu.wired_limit_mb=$previous" >/dev/null 2>&1 || true
rm -rf "$STATE_DIR"
rm -f "/Library/Logs/Joinery Local AI update.log"

rm -rf "/Applications/Joinery Local AI.app"
pkgutil --forget com.getjoinery.localai >/dev/null 2>&1 || true

if [ -n "$WHO" ]; then
	home=$(dscl . -read "/Users/$WHO" NFSHomeDirectory 2>/dev/null | awk '{print $2}')
	folder="$home/Library/Application Support/Joinery Local AI"
	if [ -n "$home" ] && [ -d "$folder" ]; then
		if [ "$KEEP" -eq 1 ]; then
			rm -rf "$folder"/ollama-* "$folder"/splash-* "$folder"/JoineryLocalAI-*
		else
			rm -rf "$folder"
		fi
	fi
fi
if [ "$KEEP" -eq 0 ] && [ -n "$WHO" ]; then
	sudo -H -u "$WHO" security delete-generic-password -s com.joinery.localai >/dev/null 2>&1 || true
fi
echo "Joinery Local AI is removed."
