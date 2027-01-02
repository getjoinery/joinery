#!/bin/bash
# @joinery-test
# name: android_member_gate
# tier: live
# env: dev-only
# needs: [macmini]
# timeout: 900
#
# Android member gate runner — specs/implemented/android_native_member_screens.md.
#
# Drives the joinery-member-android Compose instrumented suites on the Android
# emulator (AVD `joinery_test`, screen-lock PIN AVD_PIN) on the Mac mini (ssh alias
# `macmini`) against this site (its webDir), orchestrating the server-side state each leg needs. It
# mirrors tests/functional/ios/phase3_gate.sh leg for leg and REUSES its
# platform-neutral seed scripts unchanged (phase3_fixtures.php,
# phase3_conversation_fixtures.php).
#
# Legs:
#   0. The core library's own tests on the phone (PageFilesOnPhoneTest: a file a
#      page made is saved to Downloads); no site needed
#   1. Native member screens render with NO webview present (dashboard, orders,
#      subscriptions, events, conversations, security)
#   2. Deliberately-web surfaces load through the bridge from their native
#      entry points (change plan from subscriptions, notifications from the
#      dashboard)
#   3. A build without the member module lands every flipped entry on its web
#      fallback (disable_member_module intent extra)
#   4. Conversation round-trip: seeded peer + 1:1 thread, native reply, the
#      reply row verified in msg_messages
#   5. Mailbox read + reply, reply arrival verified in
#      iem_inbound_email_messages; then the folder picker files its own seeded
#      thread into a fresh label, verified in ilm_inbound_label_members
#   6. Calendar: an entry made on a second calendar, hidden and shown with the
#      calendar's checkbox, deleted; the row verified in cal_entries. An entry
#      over three days, shown on each and moved a week; its stored start and end
#      verified
#   7. Revocation (LAST): Sign Out All Devices on the native security screen
#      kills every session key and signs the app out
#      (app_bridge_key_check_seconds=0 so bridged web sessions die too)
#
# Requirements (dev box): ssh macmini, psql joinerytest, the fixture creds file
# ~/.joinery_app_test_creds, and the android/ source tree in this repo (synced
# to the mini build area ~/dev/joinery-android before building). Gradle 8.9 at
# ~/gradle-8.9 on the mini; Android env at ~/.android-env.
#
# NOTE: do not run the emulator while the mini's Ollama is serving a
# generation — they starve each other (16GB box).
#
# Version: 1.4.0 (an entry over three days)
# Version: 1.3.0 (an entry on a second calendar)
# Version: 1.2.0 (runs the core library's tests on the phone)
# Version: 1.1.2 (on exit, removes the label its folder leg made)
# Version: 1.1.1 (Change Plan opens the page the site names)
# Version: 1.1.0 (this site, not dev.getjoinery.com; the shared emulator boot; mail through the local sink)

set -u
cd "$(dirname "$0")"
PUBLIC_HTML="$(cd ../../.. && pwd)"
CREDS_FILE="$HOME/.joinery_app_test_creds"
SETTING_CTL="php $PUBLIC_HTML/tests/functional/ios/setting_ctl.php"
PSQL="psql -U postgres -d joinerytest -tAc"
SENDER_LOCAL="phase3.sender"

# Mini-side coordinates.
MINI_BUILD="dev/joinery-android"
GRADLE="~/gradle-8.9/bin/gradle"
AVD="joinery_test"
APP_APK="$MINI_BUILD/joinery-member-android/build/outputs/apk/debug/joinery-member-android-debug.apk"
TEST_APK="$MINI_BUILD/joinery-member-android/build/outputs/apk/androidTest/debug/joinery-member-android-debug-androidTest.apk"
TEST_PKG="com.getjoinery.member.test"
RUNNER="androidx.test.runner.AndroidJUnitRunner"
# The site the fixtures are made on and the psql checks read: this one.
BASE_URL="https://$($SETTING_CTL get webDir)"
# The test emulator's screen-lock PIN (see fortress_gate.sh).
AVD_PIN="1111"

PASS_COUNT=0
FAIL_COUNT=0
FAILED_LEGS=""

if [ ! -f "$CREDS_FILE" ]; then
    echo "FATAL: $CREDS_FILE missing (fixture account credentials)"; exit 1
fi
TEST_EMAIL=$(grep '^email=' "$CREDS_FILE" | cut -d= -f2-)
TEST_PASSWORD=$(grep '^password=' "$CREDS_FILE" | cut -d= -f2-)
MAIL_DOMAIN="${TEST_EMAIL#*@}"
SENDER_EMAIL="$SENDER_LOCAL@$MAIL_DOMAIN"

# ---- helpers ---------------------------------------------------------------

# run_leg <label> <test-class#method> [extra "-e key value" pairs...]
# Runs one instrumented test on the emulator over ssh and checks for "OK (".
# The fixture password is NOT passed as an `-e` arg (it would land in argv on
# the dev box, the mini, and the device); it is streamed to a device file in
# push_device_creds and read by MemberGate on-device.
run_leg() {
    local label="$1"; shift
    local target="$1"; shift
    local extra_args="$*"
    echo ""
    echo "== $label =="
    local out
    # The am command is one escaped-double-quoted string so adb hands the
    # device shell a single command and the inner single quotes survive to be
    # parsed THERE — values with spaces (seeded display names, reply text)
    # otherwise shatter into stray am tokens on the device.
    out=$(ssh macmini "source ~/.android-env; adb shell \"am instrument -w \
        -e class $target \
        -e base_url '$BASE_URL' \
        -e email '$TEST_EMAIL' \
        -e client_version '9.9.9' \
        $extra_args \
        $TEST_PKG/$RUNNER\" 2>&1")
    echo "$out" | grep -E "OK \(|Failures|Error|Tests run" | tail -6
    if echo "$out" | grep -q "OK ("; then
        PASS_COUNT=$((PASS_COUNT+1)); echo "-- $label: PASS"
    else
        FAIL_COUNT=$((FAIL_COUNT+1)); FAILED_LEGS="$FAILED_LEGS $label;"; echo "-- $label: FAIL"
    fi
}

record_fail() { FAIL_COUNT=$((FAIL_COUNT+1)); FAILED_LEGS="$FAILED_LEGS $1;"; echo "-- $1: FAIL"; }
record_pass() { PASS_COUNT=$((PASS_COUNT+1)); echo "-- $1: PASS"; }

# ---- mail: a local sink that stores mail for the fixture's domain ------------
# Seeded messages go to the sink, and so does the site's own mail for the run
# (the in-app reply): mail to the fixture's domain is stored in this site's
# mailbox through its inbound handler, everything else is dropped. Nothing
# leaves the box (phone_mail_sink.sh).

source "$PUBLIC_HTML/tests/functional/phone_mail_sink.sh"
MAIL_SINK_DELIVER="$MAIL_DOMAIN"

mini() { ssh macmini "source ~/.android-env; $1"; }
source "$PUBLIC_HTML/tests/functional/android/emulator.sh"

DEVICE_CREDS="/data/local/tmp/joinery_member_gate.creds"

# Stream the fixture creds to a device-only file over stdin — no secret ever
# appears in a command line (project secret-handling rule). Readable only on
# the throwaway emulator; deleted in cleanup.
push_device_creds() {
    ssh macmini "source ~/.android-env; adb shell 'cat > $DEVICE_CREDS && chmod 644 $DEVICE_CREDS'" < "$CREDS_FILE"
}

cleanup() {
    echo ""
    echo "== restore server state =="
    mail_sink_off
    $SETTING_CTL set app_bridge_key_check_seconds "$BRIDGE_CHECK_BEFORE"
    php "$PUBLIC_HTML/tests/functional/phone_calendar_fixtures.php" drop "$TEST_EMAIL"
    ssh macmini "source ~/.android-env; adb shell rm -f $DEVICE_CREDS" 2>/dev/null
    DROPPED=$(php "$PUBLIC_HTML/tests/functional/ios/phase3_fixtures.php" drop_labels "$TEST_EMAIL" 2>&1)
    echo "restored: mail settings, app_bridge_key_check_seconds=$BRIDGE_CHECK_BEFORE, device creds removed, folder-leg labels $DROPPED"
}

BRIDGE_CHECK_BEFORE=$($SETTING_CTL get app_bridge_key_check_seconds)
[ -z "$BRIDGE_CHECK_BEFORE" ] && BRIDGE_CHECK_BEFORE=60
trap cleanup EXIT
# A runner timeout sends SIGTERM (then SIGKILL after 5s). An untrapped SIGTERM
# kills bash WITHOUT running the EXIT trap, stranding flipped settings and the
# source-file probes on the live site. Trapping the signals to exit fires the
# EXIT trap, so cleanup runs exactly once on both normal and killed exits.
trap 'exit 143' TERM
trap 'exit 130' INT

# ---- fixtures --------------------------------------------------------------

echo "== fixtures (mailbox grant + sender alias + base label) =="
FIXTURES=$(php "$PUBLIC_HTML/tests/functional/ios/phase3_fixtures.php" ensure "$TEST_EMAIL" "$SENDER_LOCAL") || {
    echo "FATAL: fixtures failed: $FIXTURES"; exit 1; }
echo "$FIXTURES"

# ---- sync sources + build once + boot emulator + install --------------------

echo "== sync android/ to the mini build area =="
rsync -a --delete --exclude '.gradle' --exclude 'build' --exclude '.idea' \
    --exclude '*.iml' --exclude 'local.properties' --exclude '.kotlin' \
    "$PUBLIC_HTML/../android/" macmini:"$MINI_BUILD/" || exit 1

echo "== build app + androidTest APKs (mini) =="
ssh macmini "source ~/.android-env; cd $MINI_BUILD && $GRADLE \
    :joinery-member-android:assembleDebug \
    :joinery-member-android:assembleDebugAndroidTest --console=plain 2>&1 | tail -3" || exit 1

echo "== boot emulator + install =="
emulator_boot_install "$APP_APK" "$TEST_APK" || { echo "FATAL: emulator/install failed"; exit 1; }

echo "== push fixture creds to the device (stdin, never argv) =="
push_device_creds || { echo "FATAL: could not stage device creds"; exit 1; }

# ---- 0. the core library on the phone ----------------------------------------

echo ""
echo "== Core library on the phone (a file a page made is saved) =="
if ssh macmini "source ~/.android-env; cd $MINI_BUILD && $GRADLE :joinery-android:connectedDebugAndroidTest --console=plain 2>&1 \
        | grep -E 'FAILED|expected|Finished|BUILD'" | tee /dev/stderr | grep -q 'BUILD SUCCESSFUL'; then
    record_pass "Core library on the phone"
else
    record_fail "Core library on the phone"
fi

# ---- 1. native member screens render (no webview) ---------------------------

run_leg "Native member screens render (no webview)" \
    "com.getjoinery.member.MemberScreensTest#nativeMemberScreensRenderWithoutWebview"

run_leg "Security: Manage on the Website row exists and opens" \
    "com.getjoinery.member.MemberScreensTest#securityManageWebRowOpensWebPage"

# ---- 2. deliberately-web surfaces via native entry points -------------------

run_leg "Deliberately-web surfaces load through the bridge" \
    "com.getjoinery.member.MemberScreensTest#deliberatelyWebSurfacesLoadThroughBridge"

# ---- 3. module-less fallback -------------------------------------------------

run_leg "Build without the module falls back to web" \
    "com.getjoinery.member.MemberScreensTest#buildWithoutModuleFallsBackToWeb"

# Prove F8 the hard way: the whole MemberScreensTest class in ONE process — the
# fallback method must still pass even after earlier methods registered the
# screens (unregisterScreens makes the flag authoritative).
run_leg "Fallback holds in a shared instrumentation process (whole class)" \
    "com.getjoinery.member.MemberScreensTest"

# ---- 4. conversation round-trip ---------------------------------------------

echo ""
echo "== conversation fixtures (peer user + seeded thread) =="
CONV_FIXTURES=$(php "$PUBLIC_HTML/tests/functional/ios/phase3_conversation_fixtures.php" ensure "$TEST_EMAIL") || {
    echo "FATAL: conversation fixtures failed: $CONV_FIXTURES"; exit 1; }
echo "$CONV_FIXTURES"
CONV_ID=$(echo "$CONV_FIXTURES" | sed -n 's/.*conversation=\([0-9]*\).*/\1/p')
CONV_OTHER_NAME=$(echo "$CONV_FIXTURES" | sed -n 's/.*other_name=//p')
CONV_REPLY="AndroidConvReply-$(date +%s)"

run_leg "Conversation: native reply in seeded thread" \
    "com.getjoinery.member.ConversationGateTest#sendReplyInSeededThread" \
    "-e conversation_other_name '$CONV_OTHER_NAME' -e conversation_reply_text '$CONV_REPLY'"

run_leg "Conversation: swipe-delete requires confirmation" \
    "com.getjoinery.member.ConversationGateTest#swipeDeleteRequiresConfirmation"

CONV_ROW=$($PSQL "SELECT msg_message_id FROM msg_messages
                  WHERE msg_cnv_conversation_id = ${CONV_ID:-0}
                    AND msg_body = '$CONV_REPLY' LIMIT 1")
if [ -n "$CONV_ROW" ]; then
    record_pass "Conversation reply round-trip (server-side, msg id $CONV_ROW)"
else
    record_fail "conversation-reply-roundtrip (no msg_messages row for reply text)"
fi

# ---- 5. mailbox read + reply + folder picker --------------------------------

STAMP=$(date +%s)
MAIL_SUBJECT="Android Gate Mail $STAMP"
MAIL_BODY="AndroidGateBody-$STAMP"
MAIL_REPLY="AndroidGateReply-$STAMP"
# The picker leg gets its own message: the read+reply leg's reply retitles that
# thread's list row ("Re: …"), so an exact subject lookup needs a thread the
# reply never touched.
PICKER_SUBJECT="Android Picker Mail $STAMP"

mail_sink_on || exit 1
echo ""
echo "== seed mailbox messages (read+reply and picker) =="
python3 - "$SENDER_EMAIL" "$TEST_EMAIL" "$MAIL_SUBJECT" "$MAIL_BODY" "$PICKER_SUBJECT" "$MAIL_SINK_PORT" <<'PYEOF'
import smtplib, sys
from email.message import EmailMessage
sender, to, subject, body, picker_subject, port = sys.argv[1:7]
s = smtplib.SMTP('127.0.0.1', int(port), timeout=30)
for subj in (subject, picker_subject):
    msg = EmailMessage()
    msg['From'] = f'Phase3 Sender <{sender}>'
    msg['To'] = to
    msg['Subject'] = subj
    msg.set_content(body)
    s.send_message(msg)
s.quit()
PYEOF

SEEDED=""; PICKER_SEEDED=""
for i in $(seq 1 18); do
    SEEDED=$($PSQL "SELECT iem_inbound_email_message_id FROM iem_inbound_email_messages
                    WHERE iem_recipient = '$TEST_EMAIL' AND iem_subject = '$MAIL_SUBJECT' LIMIT 1")
    PICKER_SEEDED=$($PSQL "SELECT iem_inbound_email_message_id FROM iem_inbound_email_messages
                    WHERE iem_recipient = '$TEST_EMAIL' AND iem_subject = '$PICKER_SUBJECT' LIMIT 1")
    [ -n "$SEEDED" ] && [ -n "$PICKER_SEEDED" ] && break
    sleep 5
done
if [ -z "$SEEDED" ] || [ -z "$PICKER_SEEDED" ]; then
    record_fail "mailbox-seed (message never arrived)"
    mail_sink_off
else
    echo "-- seeded messages stored (iem ids $SEEDED, $PICKER_SEEDED)"
    run_leg "Mailbox: read + reply in-app" \
        "com.getjoinery.member.MailGateTest#readAndReply" \
        "-e mail_subject '$MAIL_SUBJECT' -e mail_reply_text '$MAIL_REPLY'"

    echo "-- verifying the reply arrived at $SENDER_EMAIL..."
    REPLY_ROW=""
    for i in $(seq 1 18); do
        REPLY_ROW=$($PSQL "SELECT iem_inbound_email_message_id FROM iem_inbound_email_messages
                           WHERE iem_recipient = '$SENDER_EMAIL' AND iem_direction = 'inbound'
                             AND (iem_body_plain LIKE '%$MAIL_REPLY%' OR iem_body_html LIKE '%$MAIL_REPLY%') LIMIT 1")
        [ -n "$REPLY_ROW" ] && break
        sleep 5
    done
    mail_sink_off
    if [ -n "$REPLY_ROW" ]; then
        record_pass "Mailbox reply delivery (server-side, iem id $REPLY_ROW)"
    else
        record_fail "mailbox-reply-delivery (reply never stored)"
    fi

    MAIL_FOLDER="AndroidFolder$STAMP"
    run_leg "Mailbox: folder picker files thread" \
        "com.getjoinery.member.MailGateTest#folderPickerFilesThread" \
        "-e mail_picker_subject '$PICKER_SUBJECT' -e mail_folder_name '$MAIL_FOLDER'"

    # The app shows the folder before its save has answered: wait for the row.
    FOLDER_ROW=""
    for i in $(seq 1 15); do
        FOLDER_ROW=$($PSQL "SELECT ilm.ilm_inbound_label_member_id
                            FROM ilm_inbound_label_members ilm
                            JOIN ilb_inbound_email_labels ilb
                              ON ilb.ilb_inbound_email_label_id = ilm.ilm_ilb_inbound_email_label_id
                            WHERE ilb.ilb_label_name = '$MAIL_FOLDER'
                              AND ilb.ilb_delete_time IS NULL
                              AND ilm.ilm_iem_inbound_email_message_id = ${PICKER_SEEDED:-0}
                              AND ilm.ilm_present_local = true LIMIT 1")
        [ -n "$FOLDER_ROW" ] && break
        sleep 2
    done
    if [ -n "$FOLDER_ROW" ]; then
        record_pass "Folder membership round-trip (server-side, ilm id $FOLDER_ROW)"
    else
        record_fail "folder-membership-roundtrip (no membership row for $MAIL_FOLDER)"
    fi
fi

# ---- 6. calendar -------------------------------------------------------------

CAL_TITLE="AndroidCal Probe $(date +%s)"
CAL_ID=$(php "$PUBLIC_HTML/tests/functional/phone_calendar_fixtures.php" ensure "$TEST_EMAIL" | sed -n 's/^calendar=//p')
run_leg "Calendar: an entry on a second calendar, hidden and shown" \
    "com.getjoinery.member.CalendarGateTest#entryOnAnotherCalendarAndItsCheckbox" \
    "-e cal_title '$CAL_TITLE' -e cal_calendar_name 'Gate Work' -e cal_calendar_id '$CAL_ID'"
CAL_ROW=$($PSQL "SELECT cal_entry_id FROM cal_entries WHERE cal_title = '$CAL_TITLE'
                 AND cal_cln_calendar_id = ${CAL_ID:-0} AND cal_delete_time IS NOT NULL LIMIT 1")
if [ -n "$CAL_ROW" ]; then
    record_pass "Entry on the second calendar (server-side, cal id $CAL_ROW)"
else
    record_fail "calendar-entry-other-calendar (no soft-deleted row on calendar ${CAL_ID:-none})"
fi
CAL_TRIP_TITLE="Trip $CAL_TITLE"
php "$PUBLIC_HTML/tests/functional/phone_calendar_fixtures.php" trip "$TEST_EMAIL" "$CAL_TRIP_TITLE"
run_leg "Calendar: an entry over three days, shown on each and moved" \
    "com.getjoinery.member.CalendarGateTest#entryOverThreeDaysMovesWhole" \
    "-e cal_trip_title '$CAL_TRIP_TITLE'"
CAL_MOVED=$(php "$PUBLIC_HTML/tests/functional/phone_calendar_fixtures.php" moved "$TEST_EMAIL" "$CAL_TRIP_TITLE")
if [ "$CAL_MOVED" = "moved=17 09:00 to 19 17:00" ]; then
    record_pass "The entry moved a week and kept its length (server-side)"
else
    record_fail "calendar-entry-moved ($CAL_MOVED, not 17 09:00 to 19 17:00)"
fi

# ---- 7. revocation (LAST — revokes every session key for the fixture user) --

$SETTING_CTL set app_bridge_key_check_seconds 0
run_leg "Revocation: Sign Out All Devices signs the app out" \
    "com.getjoinery.member.RevocationGateTest#revokeAllSignsAppOut"
$SETTING_CTL set app_bridge_key_check_seconds "$BRIDGE_CHECK_BEFORE"

# ---- summary ----------------------------------------------------------------

echo ""
echo "===================================="
echo "Android member gate: $PASS_COUNT checks passed, $FAIL_COUNT failed"
[ -n "$FAILED_LEGS" ] && echo "Failed:$FAILED_LEGS"
echo "===================================="
[ $FAIL_COUNT -eq 0 ]
