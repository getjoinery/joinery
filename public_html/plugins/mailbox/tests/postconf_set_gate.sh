#!/bin/bash
# @joinery-test
# name: postconf_set
# tier: safe
# parallel: true
# env: any
# needs: []
# timeout: 30
# covers: [public_html/plugins/mailbox/provisioning/install_email.sh]
#
# install_email.sh writes main.cf through postconf_set, which writes only the
# settings main.cf does not already hold. Postfix will not read a main.cf
# changed in the last two seconds, so a write that changes nothing made every
# postconf read after it wait about two seconds (~9 s an installer run).
#
# postconf_set is EXTRACTED FROM the shipped script; postconf is a stub on
# PATH that keeps main.cf as NAME=VALUE lines and records every write.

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

STUB="$T/stub"; mkdir -p "$STUB" "$T/bin"
export STUB
: > "$STUB/main"; : > "$STUB/writes"
cat > "$T/bin/postconf" <<'EOF'
#!/bin/bash
case "$1" in
  -h) grep -m1 "^$2=" "$STUB/main" | cut -d= -f2- ; exit 0 ;;
  -e) shift
      printf '%s\n' "$*" >> "$STUB/writes"
      for kv in "$@"; do
          n="${kv%% = *}"; v="${kv#* = }"
          grep -v "^${n}=" "$STUB/main" > "$STUB/main.new"; echo "${n}=${v}" >> "$STUB/main.new"
          mv "$STUB/main.new" "$STUB/main"
      done ;;
esac
exit 0
EOF
chmod 755 "$T/bin/postconf"
export PATH="$T/bin:$PATH"

awk 'index($0, "postconf_set() {") == 1 {f=1} f{print} f && /^\}$/{exit}' "$SCRIPT" > "$T/fn.sh"
chk "postconf_set is extracted from the shipped script" "$(grep -c '^postconf_set() {' "$T/fn.sh")" "1"
# shellcheck disable=SC1090
source "$T/fn.sh"
set_() { ( set -euo pipefail; postconf_set "$@" ); }
writes() { grep -c . "$STUB/writes"; }

echo "== a setting main.cf lacks is written =="
set_ inet_interfaces all; rc=$?
chk "exit 0" "$rc" "0"
chk "one write" "$(writes)" "1"
chk "  of that setting" "$(head -1 "$STUB/writes")" "inet_interfaces = all"

echo "== the same value again: nothing is written =="
: > "$STUB/writes"
set_ inet_interfaces all; rc=$?
chk "exit 0, no write" "$rc|$(writes)" "0|0"

echo "== several at once: one write, of only the ones that differ =="
echo "milter_default_action=accept" >> "$STUB/main"
echo "message_size_limit=10240000" >> "$STUB/main"
: > "$STUB/writes"
set_ milter_default_action accept message_size_limit 26214400 inet_interfaces all smtp_address_preference ipv4
chk "one write" "$(writes)" "1"
chk "  naming the two that differ" "$(head -1 "$STUB/writes")" "message_size_limit = 26214400 smtp_address_preference = ipv4"
chk "  and main.cf then holds them" "$(postconf -h message_size_limit)|$(postconf -h smtp_address_preference)" "26214400|ipv4"

echo "== a value with spaces, commas and = in it =="
V='permit_mynetworks, reject_rbl_client zen.spamhaus.org=127.0.0.[2..11], permit'
: > "$STUB/writes"
set_ smtpd_recipient_restrictions "$V"
chk "written once" "$(writes)" "1"
: > "$STUB/writes"
set_ smtpd_recipient_restrictions "$V"
chk "  and not again" "$(writes)" "0"

echo "== a name with no value is refused, and nothing is written =="
: > "$STUB/writes"
out="$(set_ message_size_limit 1 milter_default_action 2>&1)"; rc=$?
chk "exit 1, no write" "$rc|$(writes)" "1|0"
chk "  and it says which" "$(echo "$out" | grep -c 'postconf_set: milter_default_action has no value')" "1"

echo "== the installer writes main.cf only through postconf_set or a guarded write =="
# A postconf -e at the start of a line runs on every run; the guarded ones sit
# inside an if (indented), after a read that found the value different.
chk "no unguarded postconf -e" "$(grep -cE '^postconf -e' "$SCRIPT")" "0"
chk "and the fixed settings go through postconf_set" "$(grep -cE '^ *postconf_set ' "$SCRIPT")" "12"

echo ""
echo "postconf_set gate: $passed passed, $failed failed"
[ "$failed" -eq 0 ]
