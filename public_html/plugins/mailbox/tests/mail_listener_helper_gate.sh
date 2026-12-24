#!/bin/bash
# @joinery-test
# name: mail_listener_helper
# tier: safe
# parallel: true
# env: any
# needs: []
# timeout: 60
# covers: [public_html/plugins/mailbox/provisioning/provision_relay_main.sh]
#
# joinery-mail-listener (written by provision_relay_main.sh) says LISTENER_OFF
# only when Postfix is stopped, will not start at the next boot, and port 25 is
# closed at the firewall, whatever rule opened it: the Server tab records local
# mail as uninstalled on that word.
#
# The helper is EXTRACTED FROM the shipped script, with its search path pointed
# at stand-ins for systemctl and ufw: this machine's services are never touched.
#
# @version 1.0

set -u
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../../.." && pwd)"
SCRIPT="${ROOT}/plugins/mailbox/provisioning/provision_relay_main.sh"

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

mkdir -p "$T/bin"
awk "/<<'LISTENERHELPER'/{f=1;next} /^LISTENERHELPER\$/{exit} f{print}" "$SCRIPT" \
    | sed "s#^PATH=[^;]*;#PATH=$T/bin:/usr/bin:/bin;#" > "$T/helper"
chk "the helper is in the script, and only the stand-ins are on its path" \
    "$(bash -n "$T/helper" && grep -c "^PATH=$T/bin:/usr/bin:/bin;" "$T/helper")" 1

# A file each: running, enabled, open25, firewall. A 'stuck_X' file makes the call that would change X fail.
# 'rules' holds more firewall rules as ufw prints them; 'long' has it print 3000 more after everything else.
export S="$T/state"
cat > "$T/bin/systemctl" <<'EOF'
#!/bin/bash
case "$1" in
  list-unit-files) echo "postfix.service enabled enabled" ;;
  disable) [ -f "$S/stuck_running" ] || rm -f "$S/running"; [ -f "$S/stuck_enabled" ] || rm -f "$S/enabled" ;;
  enable) touch "$S/running" "$S/enabled" ;;
  is-active) [ -f "$S/running" ] ;;
  is-enabled) [ -f "$S/enabled" ] && echo enabled || { echo disabled; exit 1; } ;;
esac
EOF
cat > "$T/bin/ufw" <<'EOF'
#!/bin/bash
case "$1" in
  status) [ -f "$S/firewall" ] && echo "Status: active" || echo "Status: inactive"
          [ -f "$S/open25" ] && echo "25/tcp                     ALLOW       Anywhere"
          [ -f "$S/closed25" ] && echo "25/tcp                     DENY        Anywhere"
          [ -f "$S/rules" ] && cat "$S/rules"
          [ -f "$S/long" ] && for i in $(seq 3000); do echo "$((i+30000))/tcp                  DENY        Anywhere"; done ;;
  deny) touch "$S/closed25" ;;
  delete) case "$2 $3" in
            "allow 25/tcp") [ -f "$S/stuck_open25" ] || rm -f "$S/open25" ;;
            "deny 25/tcp") rm -f "$S/closed25" ;;
            allow*) [ -f "$S/rules" ] && sed -i "/^$3  *ALLOW  *Anywhere/d" "$S/rules" ;;
          esac ;;
  allow) touch "$S/open25" ;;
esac
exit 0
EOF
chmod 755 "$T/bin/"*

off() {  # FILE... : the state it starts from
    rm -rf "${T:?}/state"; mkdir "$S"; for f in "$@"; do touch "$S/$f"; done
    out="$(bash "$T/helper" off 2>&1)"; echo "$? $out"
}

chk "a running Postfix behind a firewall goes off" "$(off running enabled firewall open25)" "0 LISTENER_OFF"
chk "and is left stopped, off at boot, with port 25 shut" "$(ls "$S" | tr '\n' ' ')" "closed25 firewall "
chk "with no firewall there is only Postfix to stop" "$(off running enabled)" "0 LISTENER_OFF"
chk "off already is off" "$(off)" "0 LISTENER_OFF"
chk "a Postfix that does not stop is not off" "$(off running enabled stuck_running firewall open25)" "4 joinery-mail-listener: postfix is still running"
chk "one that starts again at the next boot is not off" "$(off running enabled stuck_enabled)" \
    "4 joinery-mail-listener: postfix is stopped but would start again at the next boot"
chk "a firewall that still lets mail in is not off, and the rule is named" \
    "$(off running enabled firewall open25 stuck_open25 | sed 's/^5 .*try again: /5 /')" "5 25/tcp ALLOW Anywhere"
chk "a long list of rules is read to its end: a firewall with port 25 open is not off" \
    "$(off running enabled firewall open25 stuck_open25 long | cut -c1-2)" "5 "
chk "nor is it taken for no firewall" "$(off running enabled firewall open25 long; ls "$S" | grep -c closed25)" "0 LISTENER_OFF
1"

with() {  # RULE : off, from a running Postfix behind a firewall with this rule
    rm -rf "${T:?}/state"; mkdir "$S"; touch "$S/running" "$S/enabled" "$S/firewall"; echo "$1" > "$S/rules"
    out="$(bash "$T/helper" off 2>&1)"; echo "$? ${out##*try again: }"
}
for rule in "25/tcp                     ALLOW OUT   Anywhere" "25/tcp                     ALLOW FWD   Anywhere" \
            "2525/tcp                   ALLOW       Anywhere" "25/udp                     ALLOW       Anywhere" \
            "10.0.0.25 443/tcp          ALLOW       Anywhere" "26:30/tcp                  ALLOW       Anywhere" \
            "Postfix Submission         ALLOW       Anywhere" "Postfix Submission on eth0 ALLOW       Anywhere" \
            "25/tcp                     REJECT      10.0.0.0/8" "26/tcp                     DENY        Anywhere                   # 25 ALLOW IN"; do
    chk "no rule for mail in: ${rule//  /}" "$(with "$rule")" "0 LISTENER_OFF"
done
for rule in "25                         ALLOW       Anywhere" "Postfix                    ALLOW       Anywhere"; do
    chk "a rule for port 25 alone is taken away: ${rule//  /}" "$(with "$rule"; wc -c < "$S/rules")" "0 LISTENER_OFF
0"
done
for rule in "25/tcp ALLOW 10.0.0.0/8" "25/tcp on eth0 ALLOW Anywhere" "25,587/tcp ALLOW Anywhere" "20:30/tcp ALLOW Anywhere" \
            "192.0.2.7 25/tcp ALLOW Anywhere" "Postfix ALLOW 10.0.0.0/8" "Postfix (v6) ALLOW fd00::/8" "Postfix on eth0 ALLOW Anywhere" "Postfix (v6) on eth0 ALLOW Anywhere (v6)" "192.0.2.7 Postfix ALLOW Anywhere" "25/tcp LIMIT Anywhere" "25/tcp ALLOW IN Anywhere" "25/tcp (v6) ALLOW Anywhere (v6)"; do
    chk "one the helper does not write is left, and named: $rule" "$(with "$rule")" "5 $rule"
done

says() {  # RULE : what status says of the firewall
    rm -rf "${T:?}/state"; mkdir "$S"; touch "$S/firewall"; echo "$1" > "$S/rules"
    bash "$T/helper" status 2>&1 | grep '^firewall_25='
}
chk "status reads the rules the same way" "$(says "20:30/tcp ALLOW Anywhere") $(says "25/tcp ALLOW OUT Anywhere")" "firewall_25=open firewall_25=closed"

# No provisioning script searches ufw's answer on the pipe (the lines above say why).
chk "nor does any provisioning script" \
    "$(grep -rnE "ufw status[^|]*\| *grep -q" "$ROOT"/plugins/*/provisioning "$ROOT/../maintenance_scripts" --include=*.sh | wc -l)" 0

echo "================================"
echo "mail_listener_helper [safe]"
echo "PASSED: $passed   FAILED: $failed"
[ "$failed" -eq 0 ]
