#!/usr/bin/env bash
#
# multi_tenant_host.sh - what a multi-tenant Docker host carries beyond an
# ordinary Docker host: walls between each site and the host, between sites,
# and between a site and the outside services nothing on it should use; and a
# reboot that follows a kernel update
# (multi_tenant_docker_hosts WP5 items 1, 4, 5, 6 and 7).
#
# Version: 1.6 - the reboot an update asks for is at 06:30 on the server's clock, not at once: the hourly check installs a
#                critical fix whenever one arrives, with these same settings, and rebooted a host and all
#                its sites at 15:16 UTC (dk1, 2026-12-22); refresh brings a host installed earlier up to
#                this release, its update settings and its walls (host housekeeping runs it): the copy at
#                /usr/local/sbin/joinery-site-walls was written at install only, so a bridge a release
#                added to the walls was never walled on a host already installed
# Version: 1.5 - check says whether the running kernel holds every kernel and network setting host
#                housekeeping pins (_kernel_settings.sh), naming each one it does not, and exits 1 on any
#                (specs/multi_tenant_host_hardening.md WP1).
# Version: 1.4 - On the site container engine every container start checks the walls (an OCI hook,
#                /etc/containers/oci/hooks.d/joinery-site-walls.json, at createRuntime), as dockerd's own
#                start did on Docker: a restart, a hold's start, a rebuild or the restart policy no longer
#                start a site with the walls unloaded (reviewer2 R3).
# Version: 1.3 - On a host whose sites run on the site container engine (specs/site_container_engine.md
#                WP3) the walls hold the same way: podman0 (Podman's default bridge, which no site is
#                on but a helper container may be) beside docker0, and podman-restart.service, which
#                starts the sites at boot, waits for them and does not start without them, as
#                docker.service does. A drop-in for a unit that is not installed does nothing.
# Version: 1.2 - On a host whose data root is encrypted, apt's own reboot is off
#                (joinery_data_root.sh writes 53joinery-encrypted-reboot over this
#                file's policy) and the data root's tick reboots it instead, after its
#                escrow holder answers (specs/hosted_data_promise_disk_encryption.md
#                D4); install and check take that as the reboot policy in force.
# Version: 1.1
#
#   multi_tenant_host.sh install   Root. Copies this script to
#                                  /usr/local/sbin/joinery-site-walls, writes and
#                                  starts joinery-site-walls.service (loads the
#                                  walls at every boot, before Docker), makes
#                                  Docker refuse to start without them, and writes
#                                  the reboot policy. Run again, it rewrites only
#                                  what differs, and reloads the walls only when
#                                  they changed or are missing, so their drop
#                                  counts are kept.
#   multi_tenant_host.sh refresh   Root. On a host install ran on, writes the
#                                  update and reboot settings, the copy and what
#                                  keeps the walls again where they differ from
#                                  this release's, and loads the walls when the
#                                  ruleset differs or is not loaded. A ruleset nft
#                                  refuses changes nothing: the walls in place, and
#                                  the copy that loads them at boot, stay. Nothing
#                                  on any other machine.
#   multi_tenant_host.sh walls     Root. Loads the walls (the unit's start
#                                  command). Each table is replaced whole, in one
#                                  transaction, so a run never leaves half a wall.
#   multi_tenant_host.sh assert    Exit 1 unless both tables are loaded (Docker's
#                                  ExecStartPre).
#   multi_tenant_host.sh ruleset   Prints the walls as nft reads them.
#   multi_tenant_host.sh check     Says whether the walls are loaded and kept, and
#                                  the reboot policy is in force; exit 1 if not.
#
# THE WALLS. A site's container is on a bridge on the host: docker0 for a site
# on Docker's default network (podman0 is the site container engine's), jsnet<N>
# for a site on a network of its own
# (node_outbound_and_transfer WP2). Each rule below names those bridges, so it
# holds for every site there is or will be, with nothing to rewrite when one is
# added. The tables are in the inet family (IPv4 and IPv6 alike) and the bridge
# family, beside Docker's own: a packet any table drops is dropped, so nothing
# here depends on Docker's chains or the order they run in.
#
#   To the host itself (input). A site's packets addressed to the host reach
#   only its public web ports, 80 and 443, which is what lets one site load
#   another's pages or send it a Joinery Direct delivery through the host's
#   proxy. Replies (the proxy's requests to the site, the host's reads of the
#   site's database through its published port) pass, and so does IPv6's
#   neighbour discovery, without which a site's IPv6 has no gateway. Everything
#   else is dropped: the host agent, the host's own database, whatever listens
#   there later.
#   Through the host (forward). From a site's bridge to another site's bridge;
#   to port 25 anywhere (machines we create send no mail themselves,
#   own_mail_server_sending § 4); to the cloud's metadata service
#   (169.254.169.254 everywhere; over IPv6, fd00:a9fe:a9fe::1 on Linode and
#   fd00:ec2::254 on AWS; another provider's IPv6 address goes in the same set).
#   Across one bridge (bridge forward). Two containers on one bridge talk to
#   each other without the host routing anything, so the inet family never
#   sees it; the bridge family does. Every frame from one port of a site bridge
#   to another is dropped.
#   From the host (output). The host's own connections to port 25, loopback
#   apart.
#
# Each drop counts, in the ruleset (`nft list table inet joinery_site_walls`).
#
# NEVER UNWALLED. The unit loads the walls before Docker at boot, and Docker's
# own start checks they are loaded (a drop-in ExecStartPre running `assert`),
# so if the walls fail to load, Docker and every site stay down rather than run
# without them; docker.service shows as failed in the host report. The site
# container engine has no daemon to hold, so every container start runs
# `assert` (an OCI hook) and fails while the walls are not loaded; and
# podman-restart.service, which starts the sites at boot, is held as Docker is. Not
# Requires=: a required unit's restart restarts its dependents, and install
# restarts the walls. nftables.service starts with `flush ruleset`, which takes
# the walls too, so a drop-in loads them again straight after it.
#
# THE REBOOT. A kernel update does nothing until the machine reboots, and the
# shared kernel is the last wall between sites. Automatic updates run at 05:30
# UTC (up to 30 minutes later, at random), after the fleet backup window
# (03:00 UTC plus two hours), and an update that needs a reboot gets it at
# 06:30 on the server's clock, once that run is over (the clock is UTC unless its owner set it). A time and not "now", because every run of
# unattended-upgrade on the machine reads the setting, not only the nightly one:
# the hourly check installs a critical fix at any hour
# (sysadmin_tools/install_security_updates.sh), and its reboot waits for the
# night like any other. A night missed (the host was off) is not made up at boot: a catch-up run would
# reboot the host in the day, or in the middle of its own install on a cloud
# image whose timer stamp is old. Containers come back on their own (--restart
# unless-stopped), a container stopped by hand stays stopped, and the walls are
# back before Docker starts.

set -euo pipefail
shopt -s inherit_errexit   # a write that fails inside $( ) ends the run, never reads as done

SELF_INSTALLED="/usr/local/sbin/joinery-site-walls"
UNIT_NAME="joinery-site-walls.service"

# Tests point these into a scratch directory.
ROOT="${JOINERY_MT_ROOT:-}"
UNIT_PATH="${ROOT}/etc/systemd/system/${UNIT_NAME}"
REBOOT_CONF="${ROOT}/etc/apt/apt.conf.d/52joinery-multi-tenant-reboot"
TIMER_DROPIN="${ROOT}/etc/systemd/system/apt-daily-upgrade.timer.d/joinery-multi-tenant.conf"
DOCKER_DROPIN="${ROOT}/etc/systemd/system/docker.service.d/joinery-site-walls.conf"
PODMAN_DROPIN="${ROOT}/etc/systemd/system/podman-restart.service.d/joinery-site-walls.conf"
OCI_HOOK="${ROOT}/etc/containers/oci/hooks.d/joinery-site-walls.json"
NFTABLES_DROPIN="${ROOT}/etc/systemd/system/nftables.service.d/joinery-site-walls.conf"
INSTALLED="${ROOT}${SELF_INSTALLED}"

say() { printf '%s\n' "$*"; }
die() { printf 'multi_tenant_host: %s\n' "$*" >&2; exit 1; }

walls_ruleset() {
    cat <<'NFT'
table inet joinery_site_walls
delete table inet joinery_site_walls
table inet joinery_site_walls {
	chain input {
		type filter hook input priority filter; policy accept;
		iifname "docker0" jump site_to_host
		iifname "podman0" jump site_to_host
		iifname "jsnet*" jump site_to_host
	}
	chain site_to_host {
		ct state established,related accept
		icmpv6 type { nd-neighbor-solicit, nd-neighbor-advert, nd-router-solicit } accept
		tcp dport { 80, 443 } accept
		counter drop
	}
	chain forward {
		type filter hook forward priority filter; policy accept;
		iifname "docker0" jump site_through_host
		iifname "podman0" jump site_through_host
		iifname "jsnet*" jump site_through_host
	}
	chain site_through_host {
		oifname "docker0" counter drop
		oifname "podman0" counter drop
		oifname "jsnet*" counter drop
		tcp dport 25 counter drop
		ip daddr 169.254.169.254 counter drop
		ip6 daddr { fd00:a9fe:a9fe::1, fd00:ec2::254 } counter drop
	}
	chain output {
		type filter hook output priority filter; policy accept;
		oifname "lo" accept
		tcp dport 25 counter drop
	}
}
table bridge joinery_site_walls
delete table bridge joinery_site_walls
table bridge joinery_site_walls {
	chain forward {
		type filter hook forward priority filter; policy accept;
		meta ibrname "docker0" counter drop
		meta ibrname "podman0" counter drop
		meta ibrname "jsnet*" counter drop
	}
}
NFT
}

unit_text() {
    cat <<EOF
[Unit]
Description=Joinery: walls between this host's sites, the host and the outside (multi_tenant_host.sh)
DefaultDependencies=no
After=local-fs.target
Before=network-pre.target docker.service podman-restart.service
Wants=network-pre.target

[Service]
Type=oneshot
RemainAfterExit=yes
ExecStart=${SELF_INSTALLED} walls

[Install]
WantedBy=multi-user.target
EOF
}

docker_dropin_text() {
    cat <<EOF
# Written by multi_tenant_host.sh: the engine does not start the sites unless
# the site walls are loaded, so no site ever runs without them.
[Service]
ExecStartPre=${SELF_INSTALLED} assert
EOF
}

# Every container the site container engine starts checks the walls first
# (install_site_engine.sh reads this folder); a hook runs with no environment of
# its own, so it is given the PATH nft is on.
oci_hook_text() {
    cat <<EOF
{
  "version": "1.0.0",
  "hook": {
    "path": "${SELF_INSTALLED}",
    "args": ["joinery-site-walls", "assert"],
    "env": ["PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin"]
  },
  "when": { "always": true },
  "stages": ["createRuntime"]
}
EOF
}

nftables_dropin_text() {
    cat <<EOF
# Written by multi_tenant_host.sh: nftables.service flushes the whole ruleset
# when it starts, reloads (its stock /etc/nftables.conf) and stops, the site
# walls with it; they are loaded again straight after each.
[Service]
ExecStartPost=${SELF_INSTALLED} walls
ExecReload=${SELF_INSTALLED} walls
ExecStopPost=${SELF_INSTALLED} walls
EOF
}

reboot_conf_text() {
    cat <<'EOF'
// Written by multi_tenant_host.sh: a multi-tenant host updates every night and
// reboots at 06:30 when an update needs it, so a kernel fix takes effect the
// night it arrives. The nightly run is timed by apt-daily-upgrade.timer (05:30
// UTC, after the backup window). The time holds for an update installed by day
// too, which "now" would follow with a reboot under every site. Sorts after
// 20auto-upgrades, so these win.
APT::Periodic::Update-Package-Lists "1";
APT::Periodic::Unattended-Upgrade "1";
Unattended-Upgrade::Automatic-Reboot "true";
Unattended-Upgrade::Automatic-Reboot-WithUsers "true";
Unattended-Upgrade::Automatic-Reboot-Time "06:30";
EOF
}

timer_dropin_text() {
    cat <<'EOF'
# Written by multi_tenant_host.sh: automatic updates, and the reboot that may
# follow, run after the fleet backup window (03:00 UTC plus two hours), and
# only then: a missed night is not run at the next boot.
[Timer]
OnCalendar=
OnCalendar=*-*-* 05:30 UTC
RandomizedDelaySec=30m
Persistent=false
EOF
}

# write_if_differs PATH MODE < text. Prints "changed" when it wrote. The file is
# written beside its name and renamed over it: a container starting that moment
# runs the walls' copy, and finds the old one or the new one, never half.
write_if_differs() {
    local path="$1" mode="$2" tmp
    tmp="$(mktemp)"
    cat > "$tmp"
    if [[ -f "$path" ]] && cmp -s "$tmp" "$path"; then
        rm -f "$tmp"
        return 0
    fi
    mkdir -p "$(dirname "$path")"
    install -m "$mode" "$tmp" "${path}.joinery-new"
    mv -f -T "${path}.joinery-new" "$path"
    rm -f "$tmp"
    echo changed
}

# This script's copy and the unit that runs it at boot. Prints when it wrote.
write_walls_copy() {
    write_if_differs "$INSTALLED" 0755 < "${BASH_SOURCE[0]}"
    unit_text | write_if_differs "$UNIT_PATH" 0644
}

# What makes the engines and nftables.service wait for the walls. Prints when
# systemd has something to read again.
write_walls_dropins() {
    docker_dropin_text | write_if_differs "$DOCKER_DROPIN" 0644
    docker_dropin_text | write_if_differs "$PODMAN_DROPIN" 0644
    oci_hook_text | write_if_differs "$OCI_HOOK" 0644 >/dev/null
    nftables_dropin_text | write_if_differs "$NFTABLES_DROPIN" 0644
}

walls_loaded() {
    nft list table inet joinery_site_walls >/dev/null 2>&1 \
        && nft list table bridge joinery_site_walls >/dev/null 2>&1
}

do_walls() {
    command -v nft >/dev/null 2>&1 || die "nft is not installed; the walls are not loaded"
    walls_ruleset | nft -f - || die "nft refused the walls; nothing was changed"
    say "site walls loaded"
}

do_assert() {
    walls_loaded || die "the site walls are not loaded, so the engine does not start the sites: see systemctl status ${UNIT_NAME}"
}

# The data root is encrypted: its tick owns the reboot (D4).
encrypted_reboot() {
    grep -q '^backing=luks-' "${ROOT}/etc/joinery/data_root" 2>/dev/null \
        && [[ -f "${ROOT}/etc/apt/apt.conf.d/53joinery-encrypted-reboot" ]]
}

# What apt itself will do, after every file in apt.conf.d is read: update
# every night, and reboot when an update asks, by apt itself or, on an
# encrypted host, by the data root's tick after its holder answers.
updates_reboot() {
    local UU="" AR=""
    eval "$(apt-config shell UU APT::Periodic::Unattended-Upgrade AR Unattended-Upgrade::Automatic-Reboot 2>/dev/null)"
    [[ "$UU" == "1" ]] || return 1
    [[ "$AR" == "true" ]] && return 0
    encrypted_reboot
}

do_install() {
    [[ -n "$ROOT" || "$EUID" -eq 0 ]] || die "install needs root"
    if ! command -v nft >/dev/null 2>&1; then
        apt-get install -y nftables >/dev/null || die "could not install nftables"
    fi
    if ! command -v unattended-upgrade >/dev/null 2>&1; then
        apt-get install -y unattended-upgrades >/dev/null || die "could not install unattended-upgrades"
    fi
    # The ruleset is checked before anything is written: a host never gets a
    # unit whose start would fail.
    walls_ruleset | nft -c -f - || die "nft refused the walls; nothing was changed"

    # The copy carries the ruleset, so a changed ruleset is a changed copy.
    local walls_changed other_changed timer_changed
    walls_changed="$(write_walls_copy)"
    other_changed="$(write_walls_dropins)"
    timer_changed="$(timer_dropin_text | write_if_differs "$TIMER_DROPIN" 0644)"
    reboot_conf_text | write_if_differs "$REBOOT_CONF" 0644 >/dev/null

    if [[ -n "$walls_changed$other_changed$timer_changed" ]]; then
        systemctl daemon-reload
    fi
    systemctl enable "$UNIT_NAME" >/dev/null 2>&1 || die "could not enable ${UNIT_NAME}"
    # A reload replaces the tables and zeroes their drop counts, so it happens
    # only when the walls changed or are not there.
    if [[ -n "$walls_changed" ]] || ! walls_loaded; then
        systemctl restart "$UNIT_NAME" || die "${UNIT_NAME} did not start: see journalctl -u ${UNIT_NAME}"
        say "site walls: loaded now and at every boot (${UNIT_NAME})"
    else
        say "site walls: unchanged and loaded (${UNIT_NAME})"
    fi
    if [[ -n "$timer_changed" ]]; then
        systemctl restart apt-daily-upgrade.timer || die "apt-daily-upgrade.timer did not restart"
    fi
    updates_reboot || die "apt does not run unattended upgrades with a reboot here, though ${REBOOT_CONF} asks for both: see apt-config dump"
    if encrypted_reboot; then
        say "kernel updates: reboot between 06:00 and 08:00 UTC when an update needs it, once the escrow holder answers (encrypted data root)"
    else
        say "kernel updates: reboot at 06:30 on the server's clock when an update needs it"
    fi
}

# The walls of a host installed by an earlier release. Loaded before the copy is
# written: a load nft refuses leaves the kernel's walls and the copy as they were.
refresh_walls() {
    local have wrote
    have="$(bash "$INSTALLED" ruleset 2>/dev/null || true)"
    if [[ "$have" != "$(walls_ruleset)" ]] || ! walls_loaded; then
        command -v nft >/dev/null 2>&1 || die "nft is not installed; the walls are not loaded"
        walls_ruleset | nft -c -f - || die "nft refused this release's walls; the ones in place stay"
        walls_ruleset | nft -f - || die "nft did not load this release's walls; the ones in place stay"
        say "site walls: this release's walls loaded"
    fi
    # Not inside the condition: bash carries on past a failure there.
    wrote="$(write_walls_copy; write_walls_dropins)"
    if [[ -n "$wrote" ]]; then
        systemctl daemon-reload
        say "site walls: the copy that loads them at boot, and what waits for it, written again"
    fi
}

# What install wrote on a host, as this release has it.
do_refresh() {
    [[ -n "$ROOT" || "$EUID" -eq 0 ]] || die "refresh needs root"
    [[ -f "$REBOOT_CONF" ]] || { say "not a multi-tenant host, nothing written"; return 0; }
    local wrote
    wrote="$(timer_dropin_text | write_if_differs "$TIMER_DROPIN" 0644)"
    if [[ -n "$wrote" ]]; then
        systemctl daemon-reload
        systemctl restart apt-daily-upgrade.timer || die "apt-daily-upgrade.timer did not restart"
        say "update settings: the nightly run's time written again"
    fi
    wrote="$(reboot_conf_text | write_if_differs "$REBOOT_CONF" 0644)"
    if [[ -n "$wrote" ]]; then
        say "update settings: the reboot after an update written again"
    fi
    refresh_walls
}

do_check() {
    local bad=0
    if walls_loaded; then
        say "walls: loaded"
    else
        say "walls: NOT loaded"; bad=1
    fi
    if systemctl is-enabled "$UNIT_NAME" >/dev/null 2>&1 && [[ -f "$DOCKER_DROPIN" && -f "$PODMAN_DROPIN" && -f "$OCI_HOOK" ]]; then
        say "walls at boot: ${UNIT_NAME} enabled, the engine waits for them"
    else
        say "walls at boot: NOT kept (${UNIT_NAME} not enabled, or the engine would start the sites without them)"; bad=1
    fi
    if [[ -f "$TIMER_DROPIN" ]] && updates_reboot; then
        if encrypted_reboot; then
            say "reboot after updates: on, by the data root's tick after its escrow holder answers"
        else
            say "reboot after updates: on"
        fi
    else
        say "reboot after updates: NOT set"; bad=1
    fi
    # The kernel and network settings every machine pins, as the running kernel
    # holds them (host housekeeping writes them; _kernel_settings.sh, D1).
    local helper lines pinned drifted unread note=""
    helper="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)/_kernel_settings.sh"
    if [[ -f "$helper" ]] && lines="$(bash -c '. "$1" && kernel_settings_state' _ "$helper")" && [[ -n "$lines" ]]; then
        pinned="$(grep -c . <<< "$lines")"
        unread="$(grep -c '^unread ' <<< "$lines" || true)"
        drifted="$(grep '^drift ' <<< "$lines" || true)"
        if [[ -z "$drifted" ]]; then
            [[ "$unread" == 0 ]] || note=", ${unread} of them unread (this kernel lacks it, or this run cannot read it)"
            say "kernel settings: held (${pinned} pinned${note})"
        else
            while read -r _ key live want; do
                say "kernel settings: ${key} is ${live}, NOT ${want} (this kernel refuses it, or something else on the machine keeps setting it)"
            done <<< "$drifted"
            bad=1
        fi
    else
        say "kernel settings: NOT checked (no _kernel_settings.sh beside this script)"; bad=1
    fi
    return "$bad"
}

case "${1:-}" in
    install) do_install ;;
    refresh) do_refresh ;;
    walls)   do_walls ;;
    assert)  do_assert ;;
    ruleset) walls_ruleset ;;
    check)   do_check ;;
    *) die "usage: multi_tenant_host.sh install|refresh|walls|assert|ruleset|check" ;;
esac
