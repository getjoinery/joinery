#!/bin/bash
# Remove Joinery Local AI from this Mac. Run as root (the app runs it through
# an administrator prompt; `sudo bash uninstall.sh` works too).
#
#   uninstall.sh [--keep-models] [--user NAME]
#
# The app first leaves the site it was paired with. This removes the login
# item, the graphics memory service (and puts back the limit there before), the
# app, and the person's app folder with its downloaded model unless
# --keep-models.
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
pkill -f "Joinery Local AI.app/Contents/Resources/ollama/" 2>/dev/null || true

rm -f "/Library/LaunchAgents/$LABEL.plist"
launchctl bootout "system/$GPU_LABEL" 2>/dev/null || true
rm -f "/Library/LaunchDaemons/$GPU_LABEL.plist"
# Put back the limit that was there before the app (0 is the system default).
STATE_DIR="/Library/Application Support/Joinery Local AI"
previous=$(cat "$STATE_DIR/previous-gpu-limit" 2>/dev/null || echo 0)
case "$previous" in ''|*[!0-9]*) previous=0 ;; esac
/usr/sbin/sysctl "iogpu.wired_limit_mb=$previous" >/dev/null 2>&1 || true
rm -rf "$STATE_DIR"

rm -rf "/Applications/Joinery Local AI.app"
pkgutil --forget com.getjoinery.localai >/dev/null 2>&1 || true

if [ "$KEEP" -eq 0 ] && [ -n "$WHO" ]; then
	home=$(dscl . -read "/Users/$WHO" NFSHomeDirectory 2>/dev/null | awk '{print $2}')
	if [ -n "$home" ] && [ -d "$home/Library/Application Support/Joinery Local AI" ]; then
		rm -rf "$home/Library/Application Support/Joinery Local AI"
	fi
	sudo -u "$WHO" security delete-generic-password -s com.joinery.localai >/dev/null 2>&1 || true
fi
echo "Joinery Local AI is removed."
