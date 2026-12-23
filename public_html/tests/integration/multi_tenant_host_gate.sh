#!/bin/bash
# @joinery-test
# name: multi_tenant_host
# tier: safe
# parallel: true
# env: any
# needs: []
# timeout: 60
# covers: [maintenance_scripts/install_tools/multi_tenant_host.sh, maintenance_scripts/install_tools/_kernel_settings.sh]
#
# multi_tenant_host.sh walls a multi-tenant host's sites off from the host,
# from each other and from the outside services nothing on a site should use,
# and reboots the host after a kernel update
# (specs/multi_tenant_docker_hosts.md WP5 items 1, 4, 5, 6 and 7). This gate
# pins the ruleset rule by rule, the boot unit, the reboot policy and its
# window, that a ruleset nft refuses installs nothing, and that `check` says
# what is missing. Docker refuses to start without the walls, a reload keeps
# their counts unless something changed, and a missed night is not made up.
# nft, systemctl, apt-config and apt-get are stubs; what the rules do to real
# packets is a live check.

set -u
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../../.." && pwd)"
MTH="$ROOT/maintenance_scripts/install_tools/multi_tenant_host.sh"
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
has() {  # LABEL TEXT REGEX
    if printf '%s\n' "$2" | grep -Eq -- "$3"; then chk "$1" yes yes; else chk "$1" no yes; fi
}
hasnt() {
    if printf '%s\n' "$2" | grep -Eq -- "$3"; then chk "$1" yes no; else chk "$1" no no; fi
}

echo "=== the script parses ==="
chk "bash -n" "$(bash -n "$MTH" 2>&1; echo $?)" "0"

RS="$(bash "$MTH" ruleset)"
chain() {  # NAME: the chain's body, from its line to its closing brace
    printf '%s\n' "$RS" | awk -v n="$1" '$0 ~ "chain " n " \\{" {on=1; next} on && /^\t\}/ {exit} on {sub(/^\t+/, ""); print}'
}

echo "=== each table is replaced whole, in both families ==="
for fam in inet bridge; do
    chk "$fam: add, delete, define, in that order" \
        "$(printf '%s\n' "$RS" | grep -E "^(table|delete table) $fam joinery_site_walls" | sed 's/ {$//' | tr '\n' '|')" \
        "table $fam joinery_site_walls|delete table $fam joinery_site_walls|table $fam joinery_site_walls|"
done

echo "=== a site's packets to the host itself ==="
IN="$(chain input)"
has "input is a filter hook" "$IN" '^type filter hook input priority filter; policy accept;$'
has "docker0 goes to site_to_host" "$IN" '^iifname "docker0" jump site_to_host$'
has "jsnet* goes to site_to_host" "$IN" '^iifname "jsnet\*" jump site_to_host$'
hasnt "no br-* (other networks are not sites)" "$RS" 'br-\*'
S2H="$(chain site_to_host)"
chk "site_to_host, in order" "$(printf '%s\n' "$S2H" | tr '\n' '|')" \
    'ct state established,related accept|icmpv6 type { nd-neighbor-solicit, nd-neighbor-advert, nd-router-solicit } accept|tcp dport { 80, 443 } accept|counter drop|'

echo "=== a site's packets through the host ==="
FW="$(chain forward)"
has "docker0 goes to site_through_host" "$FW" '^iifname "docker0" jump site_through_host$'
has "jsnet* goes to site_through_host" "$FW" '^iifname "jsnet\*" jump site_through_host$'
S3="$(chain site_through_host)"
has "to another site on docker0: dropped" "$S3" '^oifname "docker0" counter drop$'
has "to another site's own network: dropped" "$S3" '^oifname "jsnet\*" counter drop$'
has "port 25 anywhere: dropped" "$S3" '^tcp dport 25 counter drop$'
has "metadata over IPv4: dropped" "$S3" '^ip daddr 169\.254\.169\.254 counter drop$'
has "metadata over IPv6, Linode's and AWS's: dropped" "$S3" '^ip6 daddr \{ fd00:a9fe:a9fe::1, fd00:ec2::254 \} counter drop$'
hasnt "nothing here accepts" "$S3" 'accept'

echo "=== across one bridge ==="
BR="$(printf '%s\n' "$RS" | awk '/^table bridge joinery_site_walls \{/,0')"
has "bridge forward hook" "$BR" 'type filter hook forward priority filter; policy accept;'
has "port to port on docker0: dropped" "$BR" 'meta ibrname "docker0" counter drop'
has "podman0 goes to site_to_host" "$IN" '^iifname "podman0" jump site_to_host$'
has "podman0 goes to site_through_host" "$FW" '^iifname "podman0" jump site_through_host$'
has "to a container on podman0: dropped" "$S3" '^oifname "podman0" counter drop$'
has "port to port on podman0: dropped" "$BR" 'meta ibrname "podman0" counter drop'
has "port to port on jsnet*: dropped" "$BR" 'meta ibrname "jsnet\*" counter drop'

echo "=== the host's own port 25 ==="
chk "output: loopback, then 25 dropped" "$(chain output | sed 1d | tr '\n' '|')" 'oifname "lo" accept|tcp dport 25 counter drop|'

# --- install, against stubs and a scratch root ---
mkdir -p "$T/bin"
cat > "$T/bin/nft" <<'STUB'
#!/bin/bash
echo "nft $*" >> "$STUB_T/calls"
[ "$1" = "-c" ] && { cat > /dev/null; exit "${STUB_NFT_CHECK_RC:-0}"; }
[ "$1" = "list" ] && exit "${STUB_NFT_LIST_RC:-0}"
cat > /dev/null; exit "${STUB_NFT_LOAD_RC:-0}"
STUB
cat > "$T/bin/systemctl" <<'STUB'
#!/bin/bash
echo "systemctl $*" >> "$STUB_T/calls"
[ "$1" = "is-enabled" ] && exit "${STUB_ENABLED_RC:-0}"
exit 0
STUB
# apt-config answers as apt would with the reboot drop-in read, unless
# STUB_APT_OFF says something later in apt.conf.d turned it off.
cat > "$T/bin/apt-config" <<'STUB'
#!/bin/bash
if [ -f "$JOINERY_MT_ROOT/etc/apt/apt.conf.d/52joinery-multi-tenant-reboot" ] && [ -z "${STUB_APT_OFF:-}" ]; then
    # 53joinery-encrypted-reboot sorts after it and turns apt's own reboot off.
    if [ -f "$JOINERY_MT_ROOT/etc/apt/apt.conf.d/53joinery-encrypted-reboot" ]; then
        echo "UU='1'"; echo "AR='false'"
    else
        echo "UU='1'"; echo "AR='true'"
    fi
fi
STUB
cat > "$T/bin/apt-get" <<'STUB'
#!/bin/bash
echo "apt-get $*" >> "$STUB_T/calls"
STUB
printf '#!/bin/bash\n' > "$T/bin/unattended-upgrade"
chmod +x "$T/bin/nft" "$T/bin/systemctl" "$T/bin/apt-config" "$T/bin/apt-get" "$T/bin/unattended-upgrade"
export PATH="$T/bin:$PATH" STUB_T="$T" JOINERY_MT_ROOT="$T/root"
# The running kernel's settings: a /proc/sys holding the pinned values, so check
# reads this gate's kernel, not the box's.
KP="$T/procsys"
( . "$ROOT/maintenance_scripts/install_tools/_kernel_settings.sh"
  for s in "${KERNEL_SETTINGS[@]}" "${NETWORK_SETTINGS[@]}"; do
      k="${s%% =*}"; mkdir -p "$KP/$(dirname "${k//.//}")"; echo "${s##*= }" > "$KP/${k//.//}"
  done )
export KERNEL_SETTINGS_PROC="$KP"
calls() { cat "$T/calls" 2>/dev/null | tr '\n' '|'; }

echo "=== install on a fresh host ==="
: > "$T/calls"
out="$(bash "$MTH" install 2>&1)"; rc=$?
chk "exit 0" "$rc" "0"
chk "the ruleset is checked first, then units are reloaded, enabled and started" "$(calls)" \
    "nft -c -f -|systemctl daemon-reload|systemctl enable joinery-site-walls.service|systemctl restart joinery-site-walls.service|systemctl restart apt-daily-upgrade.timer|"
chk "the unit runs a root-owned copy, not the tree's" "$(cmp -s "$MTH" "$T/root/usr/local/sbin/joinery-site-walls" && echo same)" "same"
UNIT="$(cat "$T/root/etc/systemd/system/joinery-site-walls.service" 2>/dev/null)"
has "unit: loads the walls" "$UNIT" '^ExecStart=/usr/local/sbin/joinery-site-walls walls$'
has "unit: before Docker starts" "$UNIT" '^Before=.*docker\.service'
has "unit: before the site container engine starts the sites" "$UNIT" '^Before=.*podman-restart\.service'
has "unit: stays active" "$UNIT" '^RemainAfterExit=yes$'
has "unit: at every boot" "$UNIT" '^WantedBy=multi-user\.target$'
hasnt "unit: no Requires or BindsTo (a walls restart must not restart Docker)" "$UNIT" '^(Requires|BindsTo|PartOf)='
DD="$(cat "$T/root/etc/systemd/system/docker.service.d/joinery-site-walls.conf" 2>/dev/null)"
chk "Docker's start asserts the walls first" "$(printf '%s\n' "$DD" | grep -v '^#' | tr '\n' '|')" \
    "[Service]|ExecStartPre=/usr/local/sbin/joinery-site-walls assert|"
PD="$(cat "$T/root/etc/systemd/system/podman-restart.service.d/joinery-site-walls.conf" 2>/dev/null)"
chk "and so does the start of the site container engine's sites" "$(printf '%s\n' "$PD" | grep -v '^#' | tr '\n' '|')" \
    "[Service]|ExecStartPre=/usr/local/sbin/joinery-site-walls assert|"
HOOK="$T/root/etc/containers/oci/hooks.d/joinery-site-walls.json"
chk "every container the site container engine starts checks the walls first (an OCI hook at createRuntime, reviewer2 R3)" \
    "$(python3 -I -c 'import json,sys; h=json.load(open(sys.argv[1])); print(h["hook"]["path"], " ".join(h["hook"]["args"]), h["stages"], h["when"])' "$HOOK" 2>&1)" \
    "/usr/local/sbin/joinery-site-walls joinery-site-walls assert ['createRuntime'] {'always': True}"
chk "  with a PATH nft is on, since a hook runs with none" "$(grep -c '"PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin"' "$HOOK")" "1"
chk "  in a folder the engine reads (install_site_engine.sh)" "$(grep -c 'hooks_dir = \["/usr/share/containers/oci/hooks.d", "/etc/containers/oci/hooks.d"\]' "$ROOT/maintenance_scripts/install_tools/install_site_engine.sh")" "1"
ND="$(cat "$T/root/etc/systemd/system/nftables.service.d/joinery-site-walls.conf" 2>/dev/null)"
chk "nftables.service's flush is followed by the walls, at start, reload and stop" "$(printf '%s\n' "$ND" | grep -v '^#' | tr '\n' '|')" \
    "[Service]|ExecStartPost=/usr/local/sbin/joinery-site-walls walls|ExecReload=/usr/local/sbin/joinery-site-walls walls|ExecStopPost=/usr/local/sbin/joinery-site-walls walls|"
REB="$(cat "$T/root/etc/apt/apt.conf.d/52joinery-multi-tenant-reboot" 2>/dev/null)"
has "updates: run every night" "$REB" '^APT::Periodic::Unattended-Upgrade "1";$'
has "updates: lists refreshed" "$REB" '^APT::Periodic::Update-Package-Lists "1";$'
has "reboot: on" "$REB" '^Unattended-Upgrade::Automatic-Reboot "true";$'
has "reboot: even with someone logged in" "$REB" '^Unattended-Upgrade::Automatic-Reboot-WithUsers "true";$'
REBT="$(printf '%s\n' "$REB" | sed -n 's/^Unattended-Upgrade::Automatic-Reboot-Time "\([0-9][0-9]\):\([0-9][0-9]\)";$/\1 \2/p' | awk '{print $1*60+$2}')"
chk "reboot: at a time, never now: a fix the hourly check installs by day waits for it (dk1, 2026-12-22)" "${REBT:-none}" "390"
chk "the drop-in sorts after Ubuntu's 50unattended-upgrades" \
    "$(printf '%s\n' 50unattended-upgrades 52joinery-multi-tenant-reboot | sort | tail -1)" "52joinery-multi-tenant-reboot"
TIM="$(cat "$T/root/etc/systemd/system/apt-daily-upgrade.timer.d/joinery-multi-tenant.conf" 2>/dev/null)"
chk "timer: the stock time is cleared, then one time in UTC" \
    "$(printf '%s\n' "$TIM" | grep '^OnCalendar=' | tr '\n' '|')" "OnCalendar=|OnCalendar=*-*-* 05:30 UTC|"
start=$(printf '%s\n' "$TIM" | sed -n 's/^OnCalendar=\*-\*-\* \([0-9][0-9]\):\([0-9][0-9]\) UTC$/\1 \2/p' | awk '{print $1*60+$2}')
spread=$(printf '%s\n' "$TIM" | sed -n 's/^RandomizedDelaySec=\([0-9]*\)m$/\1/p')
has "timer: a missed night is not made up at boot" "$TIM" '^Persistent=false$'
chk "the window opens after the backup window ends (05:00 UTC)" "$([ "${start:-0}" -ge 300 ] && echo yes)" "yes"
chk "and closes before the next one opens (03:00 UTC)" "$([ $(( ${start:-0} + ${spread:-1440} )) -le 1620 ] && echo yes)" "yes"

chk "the reboot comes after the last minute the nightly run may start, the same night" \
    "$([ $(( ${start:-0} + ${spread:-1440} )) -lt "${REBT:-0}" ] && echo yes)" "yes"

echo "=== refresh: a host an earlier release installed ==="
RC="$T/root/etc/apt/apt.conf.d/52joinery-multi-tenant-reboot"; TD="$T/root/etc/systemd/system/apt-daily-upgrade.timer.d/joinery-multi-tenant.conf"
cp "$RC" "$T/rc.want"; cp "$TD" "$T/td.want"
LISTS="nft list table inet joinery_site_walls|nft list table bridge joinery_site_walls|"
sed -i 's/Automatic-Reboot-Time ".*"/Automatic-Reboot-Time "now"/' "$RC"; : > "$T/calls"
out="$(bash "$MTH" refresh 2>&1)"; rc=$?
chk "a reboot set to now becomes this release's, and nothing is restarted" \
    "$rc|$(cmp -s "$RC" "$T/rc.want" && echo same)|$(calls)|$out" "0|same|$LISTS|update settings: the reboot after an update written again"
: > "$T/calls"
out="$(bash "$MTH" refresh 2>&1)"; rc=$?
chk "again: nothing differs, nothing said" "$rc|$out|$(calls)" "0||$LISTS"
: > "$T/calls"
sed -i 's/05:30/04:00/' "$TD"
bash "$MTH" refresh > /dev/null 2>&1; rc=$?
chk "another time for the nightly run: written again, and the timer takes it" \
    "$rc|$(cmp -s "$TD" "$T/td.want" && echo same)|$(calls)" "0|same|systemctl daemon-reload|systemctl restart apt-daily-upgrade.timer|$LISTS"
echo "=== refresh: walls an earlier release installed ==="
CP="$T/root/usr/local/sbin/joinery-site-walls"; HK="$T/root/etc/containers/oci/hooks.d/joinery-site-walls.json"
older() { grep -v 'podman0" jump' "$MTH" > "$CP"; chmod 755 "$CP"; : > "$T/calls"; }
older; rm -f "$HK"
out="$(bash "$MTH" refresh 2>&1)"; rc=$?
chk "a ruleset without a bridge this release walls: checked, loaded, then the copy written, no unit restarted" \
    "$rc|$(cmp -s "$CP" "$MTH" && echo same)|$(stat -c %a "$CP")|$(calls)" "0|same|755|nft -c -f -|nft -f -|systemctl daemon-reload|"
chk "  the hook an older release did not have is there, and no half-written file is left" \
    "$(grep -c createRuntime "$HK")|$(find "$T/root" -name '*.joinery-new' | wc -l)" "1|0"
older; cp "$CP" "$T/cp.old"
out="$(STUB_NFT_CHECK_RC=1 bash "$MTH" refresh 2>&1)"; rc=$?
chk "a ruleset nft refuses: exit 1, nothing loaded, the older copy kept" \
    "$rc|$(cmp -s "$CP" "$T/cp.old" && echo kept)|$(calls)|$(grep -c 'the ones in place stay' <<< "$out")" "1|kept|nft -c -f -||1"
older
out="$(STUB_NFT_LOAD_RC=1 bash "$MTH" refresh 2>&1)"; rc=$?
chk "a load that fails: exit 1, the older copy kept" "$rc|$(cmp -s "$CP" "$T/cp.old" && echo kept)" "1|kept"
{ cat "$MTH"; echo "# another comment"; } > "$CP"; chmod 755 "$CP"; : > "$T/calls"
bash "$MTH" refresh > /dev/null 2>&1; rc=$?
chk "a copy whose ruleset is the same is written again without a load: the drop counts are kept" \
    "$rc|$(cmp -s "$CP" "$MTH" && echo same)|$(calls)" "0|same|${LISTS}systemctl daemon-reload|"
: > "$T/calls"; STUB_NFT_LIST_RC=1 bash "$MTH" refresh > /dev/null 2>&1
chk "the walls flushed by hand: loaded again" "$(calls)" "nft list table inet joinery_site_walls|nft -c -f -|nft -f -|"
if [ "$(id -u)" -ne 0 ]; then   # root writes into any folder
    older; cp "$CP" "$T/cp.old"; chmod 555 "$(dirname "$CP")"
    out="$(bash "$MTH" refresh 2>&1)"; rc=$?
    chmod 755 "$(dirname "$CP")"
    chk "a copy that cannot be written: exit 1, and never said to be written" \
        "$rc|$(cmp -s "$CP" "$T/cp.old" && echo kept)|$(grep -c 'written again' <<< "$out")" "1|kept|0"
    sed -i 's/05:30/04:00/' "$TD"; cp "$TD" "$T/td.old"; chmod 555 "$(dirname "$TD")"
    out="$(bash "$MTH" refresh 2>&1)"; rc=$?
    chmod 755 "$(dirname "$TD")"
    chk "nor the nightly run's time" "$rc|$(cmp -s "$TD" "$T/td.old" && echo kept)|$(grep -c 'written again' <<< "$out")" "1|kept|0"
    bash "$MTH" refresh > /dev/null 2>&1; rc=$?
    chk "  and the next run that can write puts both right" \
        "$rc|$(cmp -s "$CP" "$MTH" && echo same)|$(cmp -s "$TD" "$T/td.want" && echo same)" "0|same|same"
fi
mv "$RC" "$T/rc.aside"
out="$(bash "$MTH" refresh 2>&1)"; rc=$?
chk "a machine that is not a multi-tenant host is given nothing" "$rc|$([ -e "$RC" ] && echo made || echo none)" "0|none"
mv "$T/rc.aside" "$RC"

echo "=== install again: nothing differs ==="
: > "$T/calls"
out="$(bash "$MTH" install 2>&1)"
chk "no daemon-reload, no restarts: the walls and their drop counts are kept" "$(calls)" \
    "nft -c -f -|systemctl enable joinery-site-walls.service|nft list table inet joinery_site_walls|nft list table bridge joinery_site_walls|"
has "and says so" "$out" '^site walls: unchanged and loaded'
: > "$T/calls"
STUB_NFT_LIST_RC=1 bash "$MTH" install > /dev/null 2>&1
chk "nothing differs but the walls are gone (flushed): they are loaded again" "$(calls)" \
    "nft -c -f -|systemctl enable joinery-site-walls.service|nft list table inet joinery_site_walls|systemctl restart joinery-site-walls.service|"

rm -f "$T/root/etc/systemd/system/docker.service.d/joinery-site-walls.conf"; : > "$T/calls"
bash "$MTH" install > /dev/null 2>&1
chk "only Docker's drop-in differs: systemd re-reads it, the walls are not reloaded" "$(calls)" \
    "nft -c -f -|systemctl daemon-reload|systemctl enable joinery-site-walls.service|nft list table inet joinery_site_walls|nft list table bridge joinery_site_walls|"

echo "=== apt that will not reboot is refused ==="
out="$(STUB_APT_OFF=1 bash "$MTH" install 2>&1)"; rc=$?
chk "exit non-zero" "$([ "$rc" -ne 0 ] && echo yes)" "yes"
has "names apt-config" "$out" 'apt does not run unattended upgrades with a reboot'

echo "=== an encrypted host: the data root's tick owns the reboot (hosted_data_promise_disk_encryption D4) ==="
mkdir -p "$T/root/etc/joinery"
printf 'backing=luks-file\nsource=/srv/joinery.img\n' > "$T/root/etc/joinery/data_root"
printf 'Unattended-Upgrade::Automatic-Reboot "false";\n' > "$T/root/etc/apt/apt.conf.d/53joinery-encrypted-reboot"
out="$(bash "$MTH" install 2>&1)"; rc=$?
chk "apt's reboot off, the data root's on: install takes it" "$rc" "0"
has "and says who reboots" "$out" 'once the escrow holder answers'
out="$(bash "$MTH" check 2>&1)"; rc=$?
has "check says so too" "$out" "by the data root's tick"
rm -f "$T/root/etc/apt/apt.conf.d/53joinery-encrypted-reboot"
out="$(bash "$MTH" install 2>&1)"; rc=$?
chk "an encrypted host without the data root's override is still apt's: on" "$rc" "0"
rm -f "$T/root/etc/joinery/data_root"

echo "=== assert: what Docker runs before it starts ==="
bash "$MTH" assert > /dev/null 2>&1; rc=$?
chk "walls loaded: exit 0" "$rc" "0"
out="$(STUB_NFT_LIST_RC=1 bash "$MTH" assert 2>&1)"; rc=$?
chk "walls missing: exit 1, so Docker does not start" "$rc" "1"
has "and says why" "$out" 'the engine does not start the sites'
: > "$T/calls"; STUB_NFT_LIST_RC=1 bash "$MTH" assert > /dev/null 2>&1
chk "assert only reads" "$(calls | tr '|' '\n' | grep -vc '^nft list table')" "0"

echo "=== a ruleset nft refuses installs nothing ==="
rm -rf "$T/root"; : > "$T/calls"
out="$(STUB_NFT_CHECK_RC=1 bash "$MTH" install 2>&1)"; rc=$?
chk "exit non-zero" "$([ "$rc" -ne 0 ] && echo yes)" "yes"
has "says so" "$out" 'nft refused the walls; nothing was changed'
chk "nothing written" "$(find "$T/root" -type f 2>/dev/null | wc -l)" "0"
chk "nothing started" "$(calls)" "nft -c -f -|"

echo "=== check says what is missing ==="
bash "$MTH" install > /dev/null 2>&1
out="$(bash "$MTH" check)"; rc=$?
chk "all in place: exit 0" "$rc" "0"
out="$(STUB_NFT_LIST_RC=1 bash "$MTH" check)"; rc=$?
chk "walls not loaded: exit 1" "$rc" "1"
has "names it" "$out" '^walls: NOT loaded$'
out="$(STUB_ENABLED_RC=1 bash "$MTH" check)"; rc=$?
chk "unit not enabled: exit 1" "$rc" "1"
mv "$T/root/etc/systemd/system/docker.service.d/joinery-site-walls.conf" "$T/dd"
out="$(bash "$MTH" check)"; rc=$?
chk "Docker would start without the walls: exit 1" "$rc" "1"
has "names it" "$out" '^walls at boot: NOT kept'
mv "$T/dd" "$T/root/etc/systemd/system/docker.service.d/joinery-site-walls.conf"
mv "$T/root/etc/systemd/system/podman-restart.service.d/joinery-site-walls.conf" "$T/pd"
out="$(bash "$MTH" check)"; rc=$?
chk "the site container engine would start its sites without the walls: exit 1" "$rc:$(printf '%s\n' "$out" | grep -c '^walls at boot: NOT kept')" "1:1"
mv "$T/pd" "$T/root/etc/systemd/system/podman-restart.service.d/joinery-site-walls.conf"
mv "$HOOK" "$T/hook"
out="$(bash "$MTH" check)"; rc=$?
chk "no walls hook: a site could be started without them, exit 1" "$rc:$(printf '%s\n' "$out" | grep -c '^walls at boot: NOT kept')" "1:1"
mv "$T/hook" "$HOOK"
out="$(STUB_APT_OFF=1 bash "$MTH" check)"; rc=$?
chk "apt will not run or reboot: exit 1" "$rc:$(printf '%s\n' "$out" | grep -c '^reboot after updates: NOT set$')" "1:1"
rm -f "$T/root/etc/apt/apt.conf.d/52joinery-multi-tenant-reboot"
out="$(bash "$MTH" check)"; rc=$?
chk "reboot policy missing: exit 1" "$rc" "1"
has "names it" "$out" '^reboot after updates: NOT set$'
bash "$MTH" install > /dev/null 2>&1
out="$(bash "$MTH" check)"; rc=$?
has "the pinned kernel settings held: said, with how many" "$out" '^kernel settings: held \(38 pinned\)$'
echo 0 > "$KP/kernel/yama/ptrace_scope"; echo 1 > "$KP/net/ipv4/conf/all/accept_redirects"
out="$(bash "$MTH" check)"; rc=$?
chk "two loosened: exit 1, a line naming each, its live value and the pinned one" \
    "$rc:$(printf '%s\n' "$out" | grep -c -e '^kernel settings: kernel.yama.ptrace_scope is 0, NOT 1 ' -e '^kernel settings: net.ipv4.conf.all.accept_redirects is 1, NOT 0 ')" "1:2"
echo 1 > "$KP/kernel/yama/ptrace_scope"; echo 0 > "$KP/net/ipv4/conf/all/accept_redirects"; rm "$KP/net/core/bpf_jit_harden"
out="$(bash "$MTH" check)"; rc=$?
chk "one this run cannot read is said, not a failure" "$rc:$(printf '%s\n' "$out" | grep -c '^kernel settings: held (38 pinned, 1 of them unread')" "0:1"
cp "$MTH" "$T/mth_alone.sh"
out="$(bash "$T/mth_alone.sh" check)"; rc=$?
chk "without _kernel_settings.sh beside it: not checked, exit 1" "$rc:$(printf '%s\n' "$out" | grep -c '^kernel settings: NOT checked')" "1:1"

echo "=== anything else is refused ==="
out="$(bash "$MTH" frobnicate 2>&1)"; rc=$?
chk "exit 1 with the usage" "$rc:$(printf '%s' "$out" | grep -c usage)" "1:1"

echo ""
echo "multi_tenant_host gate: $passed passed, $failed failed"
[ "$failed" -eq 0 ]
