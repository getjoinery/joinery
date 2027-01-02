#!/usr/bin/env bash
#
# ios_testflight.sh - build the iPhone member app for TestFlight on the Mac.
#
#   ios_testflight.sh check     build the release app, look it over, send nothing
#   ios_testflight.sh upload    the same, then send it to App Store Connect
#
# `upload` puts a build where the beta testers can get it, and the first one
# fixes the app's bundle id for good: run it only when the owner said so for
# this build.
#
# The source is this tree's ios/, copied to a directory of its own on the Mac
# (ssh alias `macmini`). `check` takes it as it stands; `upload` refuses while
# anything in it is not committed, and says which commit it sends, so it is
# known what the testers have. Every build carries its time in UTC as its build
# number, which has to rise with each upload.
#
# Stopping this script does not stop a build or an upload already going on the
# Mac.
#
# Needs in ~/.config/joinery-test/ (never in the tree): macmini_sudo.txt, the
# Mac's password, which opens its keychain for signing; for an upload also
# appstoreconnect.env (ASC_KEY_ID, ASC_ISSUER_ID, ASC_KEY_FILE). Both go over
# stdin; the key is a file on the Mac only while the finished build is sent.
#
# See docs/mobile_apps.md, "Sending the iPhone app to TestFlight".
#
# @version 1.0

set -euo pipefail

MODE="${1:-}"
case "$MODE" in
    check|upload) ;;
    *) sed -n '3,12p' "$0" | sed 's/^# \{0,1\}//'; exit 2 ;;
esac

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
SECRETS="$HOME/.config/joinery-test"
# One at a time: two would build in the same place on the Mac.
exec 9>"${XDG_RUNTIME_DIR:-/tmp}/joinery-testflight.lock"
flock -n 9 || { echo "Another build for TestFlight is running." >&2; exit 1; }
REMOTE="dev/joinery-testflight"
BUILD="$(date -u +%Y%m%d%H%M)"

[ -r "$SECRETS/macmini_sudo.txt" ] || { echo "No $SECRETS/macmini_sudo.txt: the Mac's keychain cannot be opened." >&2; exit 1; }
ASC_KEY_ID="" ASC_ISSUER_ID="" ASC_KEY_FILE=/dev/null
if [ "$MODE" = upload ]; then
    OPEN="$(git -C "$ROOT" status --porcelain -- ios)"
    if [ -n "$OPEN" ]; then
        echo "Not sent: these are not committed, and nobody could tell later what the testers have." >&2
        echo "$OPEN" >&2
        exit 1
    fi
    echo "== sending commit $(git -C "$ROOT" log -1 --format='%h %s') =="
    # shellcheck source=/dev/null
    . "$SECRETS/appstoreconnect.env"
    [ -n "$ASC_KEY_ID" ] && [ -n "$ASC_ISSUER_ID" ] && [ -r "$ASC_KEY_FILE" ] \
        || { echo "$SECRETS/appstoreconnect.env does not name a readable key." >&2; exit 1; }
fi

echo "== build $BUILD: copying ios/ to the Mac =="
ssh macmini "mkdir -p $REMOTE/ios"
rsync -a --delete --exclude .build --exclude .swiftpm --exclude xcuserdata --exclude DerivedData \
    --exclude '*.xcodeproj' --exclude failure_shots --exclude .DS_Store \
    "$ROOT/ios/" "macmini:$REMOTE/ios/"

ssh macmini "cat > $REMOTE/build.sh" <<'REMOTE_SCRIPT'
#!/bin/bash
# Run by ios_testflight.sh. stdin: the Mac's password on the first line, then
# the App Store Connect key (nothing for a check).
set -uo pipefail
MODE=$1 BUILD=$2 KEY_ID=${3:-} ISSUER=${4:-}
B="$HOME/dev/joinery-testflight"
IFS= read -r PW
KEY_TEXT=$(cat)
KEY=""
trap '[ -n "$KEY" ] && rm -f "$KEY"' EXIT
# A pipe, not a here-string: bash puts one of those in a temporary file.
printf '%s\n' "$PW" | security unlock-keychain "$HOME/Library/Keychains/login.keychain-db" >/dev/null 2>&1 \
    || { echo "The Mac's keychain did not open."; exit 1; }
unset PW

cd "$B/ios/joinery-member-ios" || exit 1
"$HOME/dev/.tools/xcodegen/xcodegen/bin/xcodegen" generate >/dev/null || exit 1
rm -rf "$B/out"; mkdir -p "$B/out"
echo "== archiving (log: ~/dev/joinery-testflight/archive.log) =="
nice xcodebuild archive -project JoineryMember.xcodeproj -scheme JoineryMember -configuration Release \
    -destination 'generic/platform=iOS' -derivedDataPath "$B/dd" -archivePath "$B/out/JoineryMember.xcarchive" \
    CURRENT_PROJECT_VERSION="$BUILD" </dev/null >"$B/archive.log" 2>&1
if [ $? -ne 0 ]; then
    grep -E 'error:|errSec|ARCHIVE FAILED' "$B/archive.log" | sort -u | head -20
    exit 1
fi

A="$B/out/JoineryMember.xcarchive/Products/Applications/JoineryMember.app"
plist() { /usr/libexec/PlistBuddy -c "Print :$1" "$A/Info.plist" 2>/dev/null; }
FAILED=0
ok() { if [ "$2" = 1 ]; then echo "ok    $1"; else echo "WRONG $1"; FAILED=1; fi; }
has() { [ "$(plist "$1")" = "$2" ] && echo 1 || echo 0; }
ok "signature" "$(codesign --verify --deep --strict "$A" 2>/dev/null && echo 1 || echo 0)"
ok "bundle id com.getjoinery.member" "$(has CFBundleIdentifier com.getjoinery.member)"
ok "version $(plist CFBundleShortVersionString), build $BUILD" "$(has CFBundleVersion "$BUILD")"
ok "the app's icon" "$([ -f "$A/Assets.car" ] && [ -n "$(plist CFBundleIcons:CFBundlePrimaryIcon:CFBundleIconName)" ] && echo 1 || echo 0)"
ok "the privacy file" "$(plutil -lint "$A/PrivacyInfo.xcprivacy" >/dev/null 2>&1 && echo 1 || echo 0)"
# Every switch the sources know whose name is long enough to stand in the program
# as text (Swift packs short ones into code). grep says 1 for none; anything else
# is a find or a failed search.
grep -aqrE 'JOINERY_TEST_|JOINERY_BASE_URL|JOINERY_CLIENT_VERSION|--plain-keystore|--poll-on-foreground' "$A"
ok "no switch of a test build inside" "$([ $? = 1 ] && echo 1 || echo 0)"
[ "$FAILED" = 0 ] || exit 1
[ "$MODE" = upload ] || { echo "Built and looked over. Nothing was sent."; exit 0; }

cat > "$B/out/export.plist" <<'P'
<?xml version="1.0" encoding="UTF-8"?>
<!DOCTYPE plist PUBLIC "-//Apple//DTD PLIST 1.0//EN" "http://www.apple.com/DTDs/PropertyList-1.0.dtd">
<plist version="1.0"><dict>
<key>method</key><string>app-store-connect</string>
<key>destination</key><string>upload</string>
<key>teamID</key><string>J634NTDX3D</string>
<key>signingStyle</key><string>automatic</string>
<key>manageAppVersionAndBuildNumber</key><false/>
<key>uploadSymbols</key><true/>
</dict></plist>
P
KEY=$(umask 077; mktemp "${TMPDIR:-/tmp}/asc.XXXXXX") && printf '%s\n' "$KEY_TEXT" > "$KEY" || exit 1
unset KEY_TEXT
echo "== sending build $BUILD to App Store Connect (log: ~/dev/joinery-testflight/upload.log) =="
xcodebuild -exportArchive -archivePath "$B/out/JoineryMember.xcarchive" -exportPath "$B/out/export" \
    -exportOptionsPlist "$B/out/export.plist" -allowProvisioningUpdates \
    -authenticationKeyPath "$KEY" -authenticationKeyID "$KEY_ID" -authenticationKeyIssuerID "$ISSUER" \
    </dev/null >"$B/upload.log" 2>&1
if [ $? -ne 0 ]; then
    grep -E 'error:|EXPORT FAILED' "$B/upload.log" | sort -u | head -20
    exit 1
fi
echo "Sent. Apple takes some minutes before the build shows in TestFlight."
REMOTE_SCRIPT

# The password file may or may not end in a newline; the key follows on its own lines.
{ head -n 1 "$SECRETS/macmini_sudo.txt" | tr -d '\r\n'; echo; [ "$MODE" = upload ] && cat "$ASC_KEY_FILE"; true; } \
    | ssh macmini "bash $REMOTE/build.sh $MODE $BUILD $ASC_KEY_ID $ASC_ISSUER_ID"
