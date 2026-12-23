#!/bin/bash
# @joinery-test
# name: postfix_restart_on_change
# tier: safe
# parallel: true
# env: any
# needs: []
# timeout: 60
# covers: [public_html/plugins/mailbox/provisioning/install_email.sh]
#
# install_email.sh runs on every upgrade and every daily converge, and a Postfix
# restart drops each SMTP session in progress. It restarts Postfix only when
# what Postfix runs on (every /etc/postfix/*.cf and the STARTTLS certificate
# and key main.cf names) differs from what it was last started on there, or
# Postfix is not running; the record is written only once a restart left it
# running, so a run that died before its restart is restarted by the next.
#
# The functions are EXTRACTED FROM the shipped script, so this exercises the
# code that ships. systemctl, postfix and postconf are stubbed onto PATH:
# nothing here touches this machine's services, and the script never runs.

set -u
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../../.." && pwd)"
SCRIPT="${ROOT}/plugins/mailbox/provisioning/install_email.sh"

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

extract() {
    awk -v fn="$1" 'index($0, fn "() {") == 1 {f=1} f{print} f && /^\}$/{exit}' "$SCRIPT"
}

mkdir -p "$T/bin" "$T/etc" "$T/state" "$T/tls"
STUB="$T/stub"; mkdir -p "$STUB"
export STUB
# systemctl: restart records itself and leaves Postfix running, unless told to
# fail; is-active reads whether it is running.
cat > "$T/bin/systemctl" <<'EOF'
#!/bin/bash
case "$1" in
  restart) echo restart >> "$STUB/calls"; [ -f "$STUB/restart_fails" ] && exit 1; touch "$STUB/running"; exit 0 ;;
  is-active) [ -f "$STUB/running" ]; exit $? ;;
esac
exit 0
EOF
cat > "$T/bin/postfix" <<'EOF'
#!/bin/bash
case "$1" in
  status) [ -f "$STUB/running" ]; exit $? ;;
  stop) rm -f "$STUB/running"; exit 0 ;;
  start) echo start >> "$STUB/calls"; [ -f "$STUB/restart_fails" ] && exit 1; touch "$STUB/running"; exit 0 ;;
esac
exit 0
EOF
cat > "$T/bin/postconf" <<'EOF'
#!/bin/bash
case "$1" in -h|-hx) ;; *) exit 0 ;; esac
case "$2" in
  smtpd_tls_cert_file) cat "$STUB/cert_path" 2>/dev/null ;;
  smtpd_tls_key_file) cat "$STUB/key_path" 2>/dev/null ;;
  queue_directory) cat "$STUB/queue_dir" 2>/dev/null ;;
esac
EOF
chmod 755 "$T/bin/"*
export PATH="$T/bin:$PATH"

{
    extract postfix_fingerprint
    extract postfix_running
    extract postfix_restart_if_changed
} > "$T/fns.sh"
chk "the three functions are extracted from the shipped script" \
    "$(grep -cE '^(postfix_fingerprint|postfix_running|postfix_restart_if_changed)\(\) \{' "$T/fns.sh")" "3"
chk "section 8 restarts through postfix_restart_if_changed, and nowhere else" \
    "$(grep -c '^        postfix_restart_if_changed$' "$SCRIPT")|$(grep -c 'systemctl restart postfix' "$SCRIPT")" "1|1"

# shellcheck disable=SC1090
source "$T/fns.sh"
POSTFIX_ETC="$T/etc"
POSTFIX_APPLIED="$T/state/postfix.applied"
echo "myhostname = a.example" > "$T/etc/main.cf"
echo "smtp inet n - y - - smtpd" > "$T/etc/master.cf"
echo "query = SELECT 1" > "$T/etc/joinery-domains.cf"
echo "cert-1" > "$T/tls/fullchain.pem"; echo "key-1" > "$T/tls/privkey.pem"
echo "$T/tls/fullchain.pem" > "$STUB/cert_path"; echo "$T/tls/privkey.pem" > "$STUB/key_path"
touch "$STUB/running"
restarts() { local n; n="$(grep -c . "$STUB/calls" 2>/dev/null)"; echo "${n:-0}"; }
# Every call runs under the installer's own shell options: install_email.sh is
# set -euo pipefail, and a function that returns non-zero there ends it.
restart() { ( set -euo pipefail; postfix_restart_if_changed ); }

echo "== no record yet: restarted, and the record written =="
: > "$STUB/calls"
out="$(restart)"
chk "restarted once" "$(restarts)" "1"
chk "says so" "$(echo "$out" | grep -c 'validated and restarted (systemd)')" "1"
chk "the record is written" "$(test -s "$POSTFIX_APPLIED" && echo written || echo absent)" "written"

echo "== unchanged and running: not restarted =="
: > "$STUB/calls"
out="$(restart)"
chk "no restart" "$(restarts)" "0"
chk "says why" "$(echo "$out" | grep -c 'unchanged since its last start and running - not restarted')" "1"

echo "== a changed main.cf, master.cf or map: restarted =="
for f in main.cf master.cf joinery-domains.cf; do
    echo "# edit" >> "$T/etc/$f"
    : > "$STUB/calls"
    restart > /dev/null
    chk "$f changed: restarted" "$(restarts)" "1"
    : > "$STUB/calls"
    restart > /dev/null
    chk "  and the run after it does not restart again" "$(restarts)" "0"
done

echo "== a renewed certificate: restarted =="
echo "cert-2" > "$T/tls/fullchain.pem"
: > "$STUB/calls"
restart > /dev/null
chk "restarted" "$(restarts)" "1"

echo "== not running, nothing changed: started =="
rm -f "$STUB/running"
: > "$STUB/calls"
restart > /dev/null
chk "restarted" "$(restarts)" "1"
chk "and running after" "$(test -f "$STUB/running" && echo running || echo down)" "running"

echo "== a restart that leaves Postfix down records nothing =="
echo "# another edit" >> "$T/etc/main.cf"
rm -f "$STUB/running"; touch "$STUB/restart_fails"
restart > /dev/null 2>&1; rc=$?
chk "the failed start ends the run, as it always has under set -e" "$rc" "1"
chk "the record is removed" "$(test -e "$POSTFIX_APPLIED" && echo kept || echo absent)" "absent"
rm -f "$STUB/restart_fails"; touch "$STUB/running"
: > "$STUB/calls"
restart > /dev/null
chk "so the next run restarts it, though nothing changed since" "$(restarts)" "1"

echo "== no STARTTLS certificate or key named, or one that names no file: the run goes on =="
# reviewer2 B1: under set -euo pipefail a failing last test in the fingerprint
# ended the installer before Postfix was restarted.
rm -f "$STUB/cert_path" "$STUB/key_path"; echo "# no tls" >> "$T/etc/main.cf"
: > "$STUB/calls"
out="$(restart)"; rc=$?
chk "no certificate or key: exit 0 and restarted" "$rc|$(restarts)" "0|1"
echo "$T/tls/fullchain.pem" > "$STUB/cert_path"; echo "$T/tls/missing.key" > "$STUB/key_path"
: > "$STUB/calls"
out="$(restart)"; rc=$?
chk "a key path that names no file: exit 0 and restarted (the fingerprint changed)" "$rc|$(restarts)" "0|1"
: > "$STUB/calls"
out="$(restart)"; rc=$?
chk "  and the run after it: exit 0, not restarted" "$rc|$(restarts)" "0|0"
echo "$T/tls/privkey.pem" > "$STUB/key_path"

echo "== a decommissioned listener is never started, whoever calls it =="
rm -f "$STUB/running"; echo "# yet another edit" >> "$T/etc/main.cf"
: > "$STUB/calls"
out="$(LISTENER_DECOMMISSIONED=1 restart)"
chk "no restart" "$(restarts)" "0"
chk "says so" "$(echo "$out" | grep -c 'Postfix left down: the listener is decommissioned')" "1"

echo "== the chroot copies of system files are made root's =="
# Ubuntu's Postfix copies /etc/resolv.conf into its chroot with its owner
# (systemd-resolve), and postfix check warns on any file there root does not
# own. chown is stubbed: this test does not run as root, so every file here
# counts as not root's.
extract postfix_chroot_root_owned > "$T/chroot.sh"
chk "the function is extracted from the shipped script" "$(grep -c '^postfix_chroot_root_owned() {' "$T/chroot.sh")" "1"
# The refresh goes through postfix (which sets the environment Ubuntu's
# configure-instance.sh demands; run directly it refuses and copies nothing),
# so the copies are made before the chown and postfix check finds them current.
chk "  and section 8 refreshes the chroot, then calls it, then runs postfix check" \
    "$(awk '/^postfix post-install create-missing /{a=NR} /^postfix_chroot_root_owned$/{b=NR} /^if postfix check; then$/{c=NR} END{print (a && b > a && c > b) ? "ordered" : "not"}' "$SCRIPT")" "ordered"
chk "  and configure-instance.sh is never run directly" "$(grep -c '^[^#]*/usr/lib/postfix/configure-instance.sh' "$SCRIPT")" "0"
cat > "$T/bin/chown" <<'EOF2'
#!/bin/bash
echo "$1 $2" >> "$STUB/chown_args"
shift 2
for f in "$@"; do echo "$f" >> "$STUB/chowned"; done
EOF2
chmod 755 "$T/bin/chown"
# shellcheck disable=SC1090
source "$T/chroot.sh"
Q="$T/spool"; mkdir -p "$Q/etc" "$Q/lib/x86_64-linux-gnu" "$Q/active"
echo nameserver > "$Q/etc/resolv.conf"; : > "$Q/lib/x86_64-linux-gnu/libnss_dns.so.2"; : > "$Q/active/MSG"
echo "$Q" > "$STUB/queue_dir"; : > "$STUB/chowned"
( set -euo pipefail; postfix_chroot_root_owned ); rc=$?
chk "exit 0" "$rc" "0"
chk "only the owner is set; the group is left as copied" "$(sort -u "$STUB/chown_args")" "-h root"
chk "etc/resolv.conf is chowned" "$(grep -cx "$Q/etc/resolv.conf" "$STUB/chowned")" "1"
chk "lib is chowned" "$(grep -cx "$Q/lib/x86_64-linux-gnu/libnss_dns.so.2" "$STUB/chowned")" "1"
chk "the queue (mail in flight, postfix's own) is never touched" "$(grep -c '/active' "$STUB/chowned")" "0"
echo "$T/nowhere" > "$STUB/queue_dir"; : > "$STUB/chowned"
( set -euo pipefail; postfix_chroot_root_owned ); rc=$?
chk "no queue directory: exit 0, nothing chowned" "$rc|$(grep -c . "$STUB/chowned")" "0|0"

echo "== which root helpers this box gets =="
{ extract live_relay_rows; extract relay_helper_set; } > "$T/helpers.sh"
chk "both functions are extracted from the shipped script" \
    "$(grep -cE '^(live_relay_rows|relay_helper_set)\(\) \{' "$T/helpers.sh")" "2"
# shellcheck disable=SC1090
source "$T/helpers.sh"
HELPER_DIR="$T/sbin"; mkdir -p "$HELPER_DIR"
db_psql() { [ "$ROWS" = "fails" ] && { echo "no such table" >&2; return 1; }; echo "$ROWS"; }
which_set() { ( set -euo pipefail; ROWS="$1"; LISTENER_DECOMMISSIONED="$2"; relay_helper_set ); }
chk "no relay, nothing recorded: the signing key helper alone" "$(which_set 0 0)" "add-only"
chk "a relay: the full set" "$(which_set 1 0)" "full"
chk "a listener recorded as decommissioned, with no relay: the full set" "$(which_set 0 1)" "full"
chk "the relay query fails: as with no relay" "$(which_set fails 0)" "add-only"
for h in joinery-mail-listener joinery-dkim-remove; do
    : > "$HELPER_DIR/$h"; chmod 755 "$HELPER_DIR/$h"
    chk "$h is here already: the full set" "$(which_set 0 0)" "full"
    rm -f "${HELPER_DIR:?}/$h"
done
chk "section 9 asks relay_helper_set" "$(grep -c '^HELPER_SET="$(relay_helper_set)"$' "$SCRIPT")" "1"

echo ""
echo "postfix_restart_on_change gate: $passed passed, $failed failed"
[ "$failed" -eq 0 ]
