#!/usr/bin/env bash
#
# _kernel_settings.sh - the kernel and network settings every machine pins
# (specs/multi_tenant_host_hardening.md D1) and the modules its kernel never
# loads, each in one list. Sourced, never run:
# host_housekeeping.sh writes them to /etc/sysctl.d and applies them,
# host_report.sh reports whether the running kernel holds them (hardening),
# and multi_tenant_host.sh check says so. Sources nothing.
#
# Version: 1.3 - INTERFACE_SETTINGS, held on the interface the machine is reached by, where conf/all alone leaves
#               the kernel accepting or sending redirects; rp_filter pinned at 2, which is what was in force;
#               kernel_settings_put_back
# Version: 1.2 - RARE_MODULES, the modules the kernel never loads, and rare_modules_plan: one list for host
#               housekeeping, which writes it, and the host report, which says whether a machine holds it
# Version: 1.1 - connection_table_hold: the connection table's size follows the machine's memory, grows when
#               it fills, and an idle open connection is forgotten after 6 hours, not the kernel's 5 days
# Version: 1.0
#
# Each is pinned even where Ubuntu ships the same value, so a distro change or
# a hand edit cannot loosen a shared kernel quietly. What each group is for is
# said beside it in host_housekeeping.sh section 11.

KERNEL_SETTINGS=(
    "dev.tty.ldisc_autoload = 0"
    "kernel.unprivileged_bpf_disabled = 1"
    "kernel.dmesg_restrict = 1"
    "vm.unprivileged_userfaultfd = 0"
    "kernel.kptr_restrict = 2"
    "net.core.bpf_jit_harden = 2"
    "kernel.perf_event_paranoid = 4"
    "kernel.yama.ptrace_scope = 1"
    "kernel.kexec_load_disabled = 1"
    "kernel.apparmor_restrict_unprivileged_userns = 1"
    "kernel.randomize_va_space = 2"
    "fs.protected_symlinks = 1"
    "fs.protected_hardlinks = 1"
    "fs.protected_regular = 2"
    "fs.protected_fifos = 2"
    "fs.inotify.max_user_instances = 2048"
)
# rp_filter is 2 (a packet from a source no route leads to is dropped), not the
# strict 1. The kernel uses the higher of conf/all and the interface's own, and
# Ubuntu sets every interface to 2, so a 1 here changed nothing and was reported
# as held. Strict on the interface would add only packets forged from the
# container or Tailscale ranges, which nothing here trusts by address, and would
# drop every packet whose way back is another interface: a second uplink, a
# Tailscale exit node or subnet route. A machine that goes silent that way is
# hard to reach.
NETWORK_SETTINGS=(
    "net.ipv4.conf.default.rp_filter = 2"
    "net.ipv4.conf.all.rp_filter = 2"
    "net.ipv4.conf.all.accept_redirects = 0"
    "net.ipv6.conf.all.accept_redirects = 0"
    "net.ipv4.conf.default.accept_redirects = 0"
    "net.ipv6.conf.default.accept_redirects = 0"
    "net.ipv4.conf.all.send_redirects = 0"
    "net.ipv4.conf.default.send_redirects = 0"
    "net.ipv4.conf.all.accept_source_route = 0"
    "net.ipv6.conf.all.accept_source_route = 0"
    "net.ipv4.conf.default.accept_source_route = 0"
    "net.ipv6.conf.default.accept_source_route = 0"
    "net.ipv4.conf.all.log_martians = 1"
    "net.ipv4.conf.default.log_martians = 1"
    "net.ipv4.icmp_echo_ignore_all = 0"
    "net.ipv4.icmp_echo_ignore_broadcasts = 1"
    "net.ipv6.conf.all.disable_ipv6 = 0"
    "net.ipv6.conf.default.disable_ipv6 = 0"
    "net.ipv4.tcp_syncookies = 1"
    "net.ipv4.tcp_max_syn_backlog = 2048"
    "net.ipv4.tcp_synack_retries = 2"
    "net.ipv4.tcp_syn_retries = 5"
)

# Held on each interface a default route leaves by (IFACE, uplink_interfaces),
# because conf/all does not decide these alone: IPv6 reads accept_redirects from
# the interface only, IPv4 sends redirects when either says so, and accepts them
# when either says so on a machine that forwards nothing. conf/default reaches
# only an interface made later. The other interfaces (containers' bridges,
# Tailscale) are left alone: they come and go with what they serve. No file in
# /etc/sysctl.d names an interface, whose name can change: host housekeeping and
# the converger's tick write the value (kernel_settings_put_back).
INTERFACE_SETTINGS=(
    "net.ipv4.conf.IFACE.accept_redirects = 0"
    "net.ipv4.conf.IFACE.send_redirects = 0"
    "net.ipv6.conf.IFACE.accept_redirects = 0"
)

# The modules the kernel never loads: no site and no machine here uses them,
# and any process could otherwise make the kernel load one. Why, and what is
# left off on purpose, is said in host_housekeeping.sh section 11, which
# writes them to /etc/modprobe.d/joinery-rare-modules.conf.
RARE_MODULES=(
    # Socket families.
    appletalk atm ax25 netrom rose x25 af_key llc2 rds tipc
    can can_raw can_bcm can_gw can_isotp can_j1939 bluetooth ieee802154_socket
    caif_socket nfc kcm qrtr smc rxrpc phonet pn_pep mpls_router
    # Protocols over IPv4 and IPv6.
    sctp dccp dccp_ipv4 dccp_ipv6 l2tp_core l2tp_ip l2tp_ip6 l2tp_ppp l2tp_netlink l2tp_eth
    pppox pppoe pptp
    # Netlink protocols and families.
    crypto_user batman_adv gtp macsec
    # What a TCP socket can ask the kernel to do for it (TCP_ULP).
    tls
    # Line disciplines a root process could still load.
    n_gsm n_hdlc
)
# Entries a hardware driver can be built on. One of these that a loaded module
# holds (the fourth column of /proc/modules) is left off this machine's list:
# the driver cannot load without it, so a boot that refused it would bring the
# machine up without that hardware, a network card among them. Held by sockets
# alone it is listed like the rest.
RARE_UNLESS_A_MODULE_HOLDS=(tls)

# This machine's never-load list, one line per entry of RARE_MODULES:
#   listed NAME         the machine's file refuses it
#   held NAME HOLDERS   left off this machine's file: the loaded modules
#                       HOLDERS (comma separated) are built on it
# $1 the machine's /proc/modules (name, size, how many hold it, the modules
# among them, "-" for none); one that cannot be read lists every entry.
rare_modules_plan() {
    local proc="${1:-/proc/modules}" m holders
    for m in "${RARE_MODULES[@]}"; do
        if [[ " ${RARE_UNLESS_A_MODULE_HOLDS[*]} " == *" ${m} "* && -r "${proc}" ]]; then
            holders="$(awk -v n="$m" '$1 == n && $4 != "-" { sub(/,$/, "", $4); print $4; exit }' "${proc}")"
            if [[ -n "${holders}" ]]; then
                echo "held ${m} ${holders}"
                continue
            fi
        fi
        echo "listed ${m}"
    done
}

# A setting's file under /proc/sys. A key is spelled as sysctl spells it: a dot
# separates, and a dot inside an interface's name is a slash
# (net.ipv4.conf.eth0/100.send_redirects is eth0.100's).
kernel_setting_path() {
    local key="${1//\//:}"   # no key holds a colon
    key="${key//.//}"
    printf '%s/%s' "${KERNEL_SETTINGS_PROC:-/proc/sys}" "${key//:/.}"
}

# The interfaces a default route leaves by, IPv4 or IPv6, one name a line, from
# the kernel's own tables. None while the machine has no default route.
uplink_interfaces() {
    local net
    net="$(dirname "${KERNEL_SETTINGS_PROC:-/proc/sys}")/net"
    {
        [[ -r "${net}/route" ]] && awk '$2 == "00000000" && $8 == "00000000" && $1 != "*" { print $1 }' "${net}/route"
        [[ -r "${net}/ipv6_route" ]] && awk '$1 ~ /^0+$/ && $2 == "00" && $10 != "lo" { print $10 }' "${net}/ipv6_route"
    } 2>/dev/null | sort -u
}

# INTERFACE_SETTINGS for this machine's own interfaces, one setting a line.
interface_settings() {
    local iface setting
    while read -r iface; do
        for setting in "${INTERFACE_SETTINGS[@]}"; do
            printf '%s\n' "${setting/IFACE/${iface//.//}}"
        done
    done < <(uplink_interfaces)
}

# The running kernel against the list, one line per pinned setting:
#   held KEY            the kernel holds the pinned value
#   drift KEY LIVE WANT it holds another: the kernel refuses the value, or
#                       something set it since host housekeeping last applied
#                       its file (each run does)
#   unread KEY          this kernel has no such setting, or it cannot be read
#                       here (net.core.bpf_jit_harden is root's alone)
# With "interface", the interfaces' settings alone. KERNEL_SETTINGS_PROC (tests
# only) stands in for /proc/sys, and what is beside it for the rest of /proc.
kernel_settings_state() {
    local setting key want proc got list=()
    [[ "${1:-}" == interface ]] || list=("${KERNEL_SETTINGS[@]}" "${NETWORK_SETTINGS[@]}")
    while IFS= read -r setting; do list+=("${setting}"); done < <(interface_settings)
    for setting in "${list[@]}"; do
        key="${setting%% =*}"; want="${setting##*= }"
        proc="$(kernel_setting_path "${key}")"
        if [[ ! -r "${proc}" ]] || ! got="$(cat "${proc}" 2>/dev/null)"; then
            printf 'unread %s\n' "${key}"
        elif [[ "${got}" == "${want}" ]]; then
            printf 'held %s\n' "${key}"
        else
            printf 'drift %s %s %s\n' "${key}" "${got//[[:space:]]/_}" "${want}"
        fi
    done
}

# Write the pinned value over each setting that holds another, one line for
# each put back: KEY LIVE WANT. One the kernel refuses stays drift. $1 as
# kernel_settings_state takes it. Root's, on a machine's own kernel.
kernel_settings_put_back() {
    local state key got want
    while read -r state key got want; do
        [[ "${state}" == drift ]] || continue
        printf '%s\n' "${want}" 2>/dev/null > "$(kernel_setting_path "${key}")" || continue
        printf '%s %s %s\n' "${key}" "${got}" "${want}"
    done < <(kernel_settings_state "$@")
}

# The connection table (nf_conntrack), which the outbound limits' rules switch
# on for every machine. The kernel sizes it by memory at boot (7680 entries on
# a 1 GB machine) and keeps an entry for an open connection for 5 days, even
# one whose other end vanished without closing it. Such leftovers fill a small
# table, and a full table drops every new connection, in and out: the site,
# its mail, SSH and the agent's next reconnect (demona, 2026-11-29). An entry
# costs memory only while it is in use, so the limit is a ceiling, not an
# allocation.
#
#   size   memory in kB / 16 (about 2% of memory if every entry were used),
#          at least CONNTRACK_MIN and at most CONNTRACK_MAX; never lowered
#   grows  when 90% full, doubled, up to memory in kB / 8 (about 4%)
#   hash   buckets at least a quarter of the size, so a lookup in a full table
#          walks a short chain (the kernel sizes both together at boot); never
#          lowered
#   idle   an open connection with no packet for CONNTRACK_ESTABLISHED_SECONDS
#          is forgotten. With loose pickup (nf_conntrack_tcp_loose = 1, the
#          kernel's default, reported by host_report) a later packet of a live
#          one makes a new entry, and our own rules let it through. Two cases
#          break, and only after 6 hours without one packet: on a machine whose
#          firewall refuses new inbound connections (ufw), a connection we
#          opened whose far end speaks first; and a site container's outbound
#          connection through Docker's masquerade, whose mapping is gone.
#          The agent's link, IMAP IDLE, PostgreSQL and anything with TCP
#          keepalive (2 hours) send far more often. A longer limit an operator
#          set is put back each minute; a shorter one is kept.
#   containers  a site container's network has a table of its own with the
#          kernel's 5 days; on docker-prod 2026-11-29 each held 0 entries, so
#          it is not held there
#
# Held by every quiet tick of the host converger and by host housekeeping.
# Prints one line per value it changed; a write the kernel refuses prints
# nothing (it would every minute) and shows in host_report's conntrack, whose
# limits plane:connection_table checks. $1 the /proc root (a fixture in tests).
CONNTRACK_MIN=65536
CONNTRACK_MAX=262144
CONNTRACK_ESTABLISHED_SECONDS=21600
connection_table_hold() {
    local proc="${1:-/proc}" nf mem_kb max count want grow_cap new timeout buckets
    nf="${proc}/sys/net/netfilter"
    # No table: the module is not loaded, or this is a container.
    [[ -r "${nf}/nf_conntrack_max" ]] || return 0
    max="$(cat "${nf}/nf_conntrack_max" 2>/dev/null)"
    count="$(cat "${nf}/nf_conntrack_count" 2>/dev/null)"
    mem_kb="$(awk '$1 == "MemTotal:" { print $2; exit }' "${proc}/meminfo" 2>/dev/null)"
    [[ "${max}" =~ ^[0-9]+$ && "${count}" =~ ^[0-9]+$ && "${mem_kb}" =~ ^[0-9]+$ ]] || return 0
    want=$(( mem_kb / 16 ))
    (( want < CONNTRACK_MIN )) && want=${CONNTRACK_MIN}
    (( want > CONNTRACK_MAX )) && want=${CONNTRACK_MAX}
    grow_cap=$(( mem_kb / 8 ))
    (( grow_cap < want )) && grow_cap=${want}
    new=${max}
    (( new < want )) && new=${want}
    if (( max > 0 && count * 100 / max >= 90 && new < max * 2 )); then
        new=$(( max * 2 ))
        (( new > grow_cap )) && new=${grow_cap}
        (( new < max )) && new=${max}
    fi
    if (( new != max )); then
        if printf '%s\n' "${new}" > "${nf}/nf_conntrack_max" 2>/dev/null; then
            printf 'connection table: nf_conntrack_max was %s; raised to %s (%s in use)\n' "${max}" "${new}" "${count}"
        else
            new=${max}
        fi
    fi
    buckets="$(cat "${nf}/nf_conntrack_buckets" 2>/dev/null)"
    if [[ "${buckets}" =~ ^[0-9]+$ ]] && (( buckets < new / 4 )); then
        if printf '%s\n' "$(( new / 4 ))" > "${nf}/nf_conntrack_buckets" 2>/dev/null; then
            printf 'connection table: nf_conntrack_buckets was %s; raised to %s\n' "${buckets}" "$(( new / 4 ))"
        fi
    fi
    timeout="$(cat "${nf}/nf_conntrack_tcp_timeout_established" 2>/dev/null)"
    if [[ "${timeout}" =~ ^[0-9]+$ ]] && (( timeout > CONNTRACK_ESTABLISHED_SECONDS )); then
        if printf '%s\n' "${CONNTRACK_ESTABLISHED_SECONDS}" > "${nf}/nf_conntrack_tcp_timeout_established" 2>/dev/null; then
            printf 'connection table: nf_conntrack_tcp_timeout_established was %s; set to %s\n' "${timeout}" "${CONNTRACK_ESTABLISHED_SECONDS}"
        fi
    fi
    return 0
}
