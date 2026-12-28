#!/bin/bash
# Install a newer Joinery Local AI. The app runs this through an administrator
# prompt when a person presses Update (sync/jla/src/update.rs):
#
#   update.sh PACKAGE SHA256
#
# The package lies in the person's own folder, where any program of theirs could
# change it after the app checked it. So it is copied to a folder only root can
# write, checked there, and installed from there.
#
# Installing ends the app that called this (scripts/preinstall), and with it
# what the app started. The installer therefore runs on by itself, and this
# returns as soon as it has begun.
set -u
PACKAGE="${1:-}"
SHA="${2:-}"
if [ "$(id -u)" -ne 0 ]; then
	echo "Run this as an administrator." >&2
	exit 1
fi
if ! [[ "$SHA" =~ ^[0-9a-f]{64}$ ]] || [ ! -f "$PACKAGE" ]; then
	echo "There is no package to install." >&2
	exit 1
fi
umask 077
WORK="$(/usr/bin/mktemp -d /private/var/root/joinery-local-ai.XXXXXX)" || exit 1
if ! /bin/cp "$PACKAGE" "$WORK/app.pkg" || [ "$(/usr/bin/shasum -a 256 "$WORK/app.pkg" | /usr/bin/cut -d' ' -f1)" != "$SHA" ]; then
	/bin/rm -rf "${WORK:?}"
	echo "The package is not the one that was checked." >&2
	exit 1
fi
LOG="/Library/Logs/Joinery Local AI update.log"
# Job control puts it in a process group of its own.
set -m
(
	/usr/sbin/installer -pkg "$WORK/app.pkg" -target /
	ended=$?
	echo "$(/bin/date '+%Y-%m-%d %H:%M:%S') the installer ended with $ended"
	/bin/rm -rf "${WORK:?}"
) </dev/null >"$LOG" 2>&1 &
disown
/bin/chmod 644 "$LOG" 2>/dev/null || true
exit 0
