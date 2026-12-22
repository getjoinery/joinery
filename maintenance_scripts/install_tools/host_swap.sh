#!/usr/bin/env bash
#
# host_swap.sh - this host's swap: compressed memory (zram), never a disk.
#
# Version: 1.5 - A swap line naming a disk this machine does not have goes behind the marker too. Linode's
#                image always names its swap disk, and a server made without one waited 90 s for it at
#                every start, before the network and the site. A line for a device-mapper swap that is
#                closed is left alone, like an open one. fstab is written beside itself, checked and moved into
#                place: with no room on the disk it was left empty, and a data root it names was not mounted.
#                A new server's very first start still waits: nothing of ours is on it yet.
# Version: 1.4 - A swap disk that is off is zeroed whether or not fstab still names it: one found by its
#                swap signature (blkid) counts as much as one behind the marker. jeremytunnell-vps's
#                /dev/sdb had no fstab line left and kept every page.
# Version: 1.3 - Zeroing is written with head and read back with cmp, and only then said: shred on
#                Ubuntu 26.04 (uutils) fails on a block device, so Linode's swap disk kept every page while
#                the run said "off and zeroed". A retired swap with no record of being zeroed (every one an
#                earlier run retired) is zeroed now, while it is off and still carries a swap signature;
#                the record is /var/lib/joinery/host_swap_zeroed. A plain swap line not on now is zeroed too.
# Version: 1.2 - Plain swap goes too: a swap file, or a block device that is neither zram nor
#                device-mapper (Linode's 512 MB swap disk on every server it made), once zram is on and
#                memory can take back what it holds. It is zeroed (the pages an open vault window's key
#                reached stay readable otherwise), made swap again with its own UUID and label, its fstab
#                line commented out with a marker, and its swap unit masked (a GPT swap partition needs
#                no fstab line). zram is the size of memory up to 4 GiB (was half): a 1 GB machine keeps
#                about the swap it had with the disk. Encrypted swap (dm-crypt, any device-mapper) is kept.
# Version: 1.1 - a container is one with /.dockerenv (Docker) or /run/.containerenv (the site container engine, specs/site_container_engine.md WP3).
# Version: 1.0 - Swap moves from an encrypted file to zram. Swap through dm-crypt over a loop
#                device over a file on ext4 (the /swapfile every install made) locks a 1 GB machine
#                up under memory pressure: writing a page out needs page cache for the loop's file,
#                which is the memory reclaim is trying to free. node-n stopped answering 11 s into a
#                memory test (2026-10-13) and never came back; its journal, on the data root, stopped
#                with it. zram keeps swapped pages compressed in memory: nothing reaches a disk, so
#                nothing needs encrypting (VaultHealth counts it as safe), and nothing writes through
#                a filesystem to free memory.
#
# A core installer (every site, every converge) and a host installer (a machine
# with no site). In a container it does nothing: the host owns swap.
#
#   1. zram: systemd-zram-generator, the size of memory up to 4 GiB (uncompressed: about a third of that in RAM when full), zstd, ahead
#      of any other swap. Started now, and at every boot.
#   2. The encrypted swap file the platform made (crypttab "cryptswap"
#      over /swapfile) is switched off once zram is on and memory can take
#      back what it holds; its crypttab and fstab lines and the file go.
#      Memory that cannot take it yet: kept, and tried again next run.
#   3. Plain swap, whoever made it: a swap file, or a block device that is
#      neither zram nor device-mapper, active now or named by an fstab line.
#      Once zram is on and memory can take back what it holds (read again
#      before each one): switched off, zeroed and made swap again under its
#      own UUID and label (so the line restores it), its fstab line commented
#      out behind "#joinery-host-swap ", and its swap unit masked. A machine
#      that wants disk swap encrypts it: device-mapper swap is never touched,
#      and VaultHealth names one that is not dm-crypt. A plain swap that is
#      off - behind the marker, or any device with a swap signature (blkid) -
#      is zeroed once and recorded in /var/lib/joinery/host_swap_zeroed.
#      A line whose tag (UUID= and the like) no device here carries goes
#      behind the marker as well: the start waits 90 s for it, nofail or not.
#      One marked noauto is not waited for, and stays.
#
# Usage:  host_swap.sh [SITENAME] [SITE_ROOT]
#         host_swap.sh --machine ROOT
#
# Test hook, honoured only when this is NOT root:
#   JOINERY_SWAP_ROOT=<dir>   treat <dir> as /: its etc/, proc/ and swapfile
#                             are read and written; system commands are the
#                             ones on PATH (the gate stubs them).

set -u

say()  { echo "swap: $*"; }
warn() { echo "swap: WARNING - $*" >&2; }

FS_ROOT=""
if [[ "$(id -u)" == "0" ]]; then
    [[ -z "${JOINERY_SWAP_ROOT:-}" ]] || { say "JOINERY_SWAP_ROOT is set but this is root - hook ignored"; unset JOINERY_SWAP_ROOT; }
elif [[ -n "${JOINERY_SWAP_ROOT:-}" ]]; then
    FS_ROOT="${JOINERY_SWAP_ROOT%/}"
else
    say "not root - skipping"
    exit 0
fi

if [[ -f "${FS_ROOT}/.dockerenv" || -f "${FS_ROOT}/run/.containerenv" ]] || { [[ -z "${FS_ROOT}" ]] && systemd-detect-virt --container --quiet 2>/dev/null; }; then
    exit 0
fi

ZRAM_CONF="${FS_ROOT}/etc/systemd/zram-generator.conf"
CRYPTTAB="${FS_ROOT}/etc/crypttab"
FSTAB="${FS_ROOT}/etc/fstab"
PROC_SWAPS="${FS_ROOT}/proc/swaps"
MEMINFO="${FS_ROOT}/proc/meminfo"
SWAPFILE="${FS_ROOT}/swapfile"
CRYPT_NAME="cryptswap"
ZRAM_UNIT="systemd-zram-setup@zram0.service"
PKG="systemd-zram-generator"

ZRAM_TEXT="# Written by host_swap.sh. Swap is compressed memory: nothing reaches a disk.
[zram0]
zram-size = min(ram, 4096)
compression-algorithm = zstd
swap-priority = 100"

zram_on() { awk 'NR > 1 && $1 ~ /zram/ { f = 1 } END { exit !f }' "$PROC_SWAPS" 2>/dev/null; }

# The swap device the platform's encrypted file is, as /proc/swaps names it.
crypt_device() {
    local dev
    dev="$(readlink -f "${FS_ROOT}/dev/mapper/${CRYPT_NAME}" 2>/dev/null || true)"
    [[ -n "$dev" ]] && printf '%s' "${dev#"$FS_ROOT"}"
}

pkg_installed() { dpkg-query -W -f='${Status}' "$1" 2>/dev/null | grep -q '^install ok installed$'; }

# --- 1. zram ----------------------------------------------------------------
# The package first: it ships a config of its own, and a different file
# already in its place would stop dpkg at a question nobody answers. Ours is
# kept wherever the two meet (confold).
changed=0
apt_install() {
    DEBIAN_FRONTEND=noninteractive apt-get -o DPkg::Lock::Timeout=300 -o Dpkg::Options::=--force-confdef \
        -o Dpkg::Options::=--force-confold install -y -qq "$PKG" >/dev/null 2>&1
}
if ! pkg_installed "$PKG"; then
    apt_install || { apt-get -o DPkg::Lock::Timeout=300 update -qq >/dev/null 2>&1; apt_install; } \
        || { warn "could not install ${PKG}; the swap as it is stays until the next run"; exit 0; }
    changed=1
fi
if [[ ! -f "$ZRAM_CONF" ]] || [[ "$(cat "$ZRAM_CONF")" != "$ZRAM_TEXT" ]]; then
    mkdir -p "$(dirname "$ZRAM_CONF")"
    printf '%s\n' "$ZRAM_TEXT" > "${ZRAM_CONF}.tmp" && mv -f "${ZRAM_CONF}.tmp" "$ZRAM_CONF" \
        || { warn "could not write ${ZRAM_CONF#"$FS_ROOT"}"; exit 0; }
    changed=1
fi
if ! zram_on; then
    # The generator makes the device's setup unit and its swap unit; the
    # swap unit is what turns it on.
    systemctl daemon-reload 2>/dev/null || true
    systemctl restart "$ZRAM_UNIT" 2>/dev/null || true
    systemctl start dev-zram0.swap 2>/dev/null || true
    for _ in 1 2 3 4 5 6 7 8 9 10; do zram_on && break; sleep 1; done
    if ! zram_on; then
        warn "zram did not start (systemctl status ${ZRAM_UNIT}); the swap as it is stays until the next run"
        exit 0
    fi
    say "swap in compressed memory (zram) is on"
elif (( changed )); then
    say "zram settings written; they take effect at the next boot"
fi

# --- 2. the platform's encrypted swap file goes -----------------------------
retire_platform_file() {
grep -qE "^${CRYPT_NAME}[[:space:]]+/swapfile[[:space:]]" "$CRYPTTAB" 2>/dev/null || return 0
dev="$(crypt_device)"
used_kb=0
if [[ -n "$dev" ]]; then
    used_kb="$(awk -v d="$dev" 'NR > 1 && $1 == d { print $4; exit }' "$PROC_SWAPS" 2>/dev/null)"
    used_kb="${used_kb:-0}"
fi
avail_kb="$(awk '$1 == "MemAvailable:" { print $2; exit }' "$MEMINFO" 2>/dev/null)"
# What it holds comes back into memory (zram takes some): only with room to spare.
if (( used_kb > 0 )) && (( used_kb + 262144 > ${avail_kb:-0} )); then
    say "the encrypted swap file holds $(( used_kb / 1024 )) MiB and memory has $(( ${avail_kb:-0} / 1024 )) MiB free: kept until a run with room"
    return 0
fi
if [[ -n "$dev" ]] && awk -v d="$dev" 'NR > 1 && $1 == d { f = 1 } END { exit !f }' "$PROC_SWAPS" 2>/dev/null; then
    swapoff "${FS_ROOT}/dev/mapper/${CRYPT_NAME}" || { warn "swapoff of the encrypted swap file failed; kept"; return 0; }
fi
systemctl stop "systemd-cryptsetup@${CRYPT_NAME}.service" 2>/dev/null || true
sed -i "/^${CRYPT_NAME}[[:space:]]/d" "$CRYPTTAB"
sed -i "\#^/dev/mapper/${CRYPT_NAME}[[:space:]]#d" "$FSTAB"
rm -f "$SWAPFILE"
systemctl daemon-reload 2>/dev/null || true
say "the encrypted swap file is retired: swap is compressed memory only"
}
retire_platform_file

# --- 3. plain swap goes -----------------------------------------------------
MARK="#joinery-host-swap "
ZEROED_LIST="${FS_ROOT}/var/lib/joinery/host_swap_zeroed"   # one path per line, each read back as zero
FSTAB_WARNED=0  # said once a run
FAILED_NOW=""   # paths this run could not zero: warned once, tried again next run

# zero_swap PATH: every byte of a swap that is off written as zero, then read
# back. head and cmp, not shred: Ubuntu 26.04's shred (uutils) fails on a
# block device. Succeeds only when cmp finds nothing but zeros.
zero_swap() {
    local p="${FS_ROOT}$1" size
    if [[ -b "$p" ]]; then size="$(blockdev --getsize64 "$p" 2>/dev/null)"; else size="$(stat -c %s "$p" 2>/dev/null)"; fi
    [[ "$size" =~ ^[0-9]+$ ]] && (( size > 0 )) || return 1
    head -c "$size" /dev/zero 2>/dev/null > "$p" || return 1
    sync 2>/dev/null
    cmp -s -n "$size" "$p" /dev/zero
}
zeroed_before() { grep -qxF -- "$1" "$ZEROED_LIST" 2>/dev/null; }
record_zeroed() {
    zeroed_before "$1" && return 0
    mkdir -p "$(dirname "$ZEROED_LIST")" && printf '%s\n' "$1" >> "$ZEROED_LIST"
}
# remake_swap PATH UUID LABEL: swap again under its own UUID and label, so its
# commented fstab line restores it.
remake_swap() {
    mkswap ${2:+-U "$2"} ${3:+-L "$3"} "${FS_ROOT}$1" >/dev/null 2>&1 \
        || warn "could not make $1 swap again; uncommenting its fstab line will need mkswap first"
}
# zero_off_swap PATH: a swap that is off (not in /proc/swaps) zeroed and made
# swap again, when it still carries a swap signature - never a device a stale
# line names that now holds something else. 0 zeroed, 1 failed, 2 not swap.
zero_off_swap() {
    local path="$1" uuid label
    [[ "$(blkid -s TYPE -o value "${FS_ROOT}${path}" 2>/dev/null)" == "swap" ]] || return 2
    uuid="$(blkid -s UUID -o value "${FS_ROOT}${path}" 2>/dev/null)"
    label="$(blkid -s LABEL -o value "${FS_ROOT}${path}" 2>/dev/null)"
    zero_swap "$path" || { warn "could not zero ${path}: its old pages may still be readable; tried again next run"; return 1; }
    remake_swap "$path" "$uuid" "$label"
    record_zeroed "$path"
}

# resolve SPEC: the path an fstab spec or a /proc/swaps name stands for
# (UUID=, LABEL=, PARTUUID= through blkid; a symlink to its target), without
# the fixture root. Empty when it names nothing here.
resolve() {
    local spec="$1" path
    case "$spec" in
        UUID=*|LABEL=*|PARTUUID=*|PARTLABEL=*) path="$(blkid -o device -t "$spec" 2>/dev/null | head -n 1)" ;;
        *) path="$spec" ;;
    esac
    [[ -n "$path" ]] || return 0
    path="$(readlink -f "${FS_ROOT}${path}" 2>/dev/null || true)"
    [[ -n "$path" ]] && printf '%s' "${path#"$FS_ROOT"}"
}

# plain PATH TYPE: a swap file, or a block device that is neither zram nor
# device-mapper. Device-mapper is left to VaultHealth: LVM over LUKS reads as
# linear, not dm-crypt, yet is encrypted underneath.
plain() {
    local name; name="$(basename "$1")"
    [[ "$2" == "file" ]] && return 0
    [[ "$name" == zram* || "$name" == dm-* ]] && return 1
    [[ "$1" == /dev/* ]]
}

# tag_absent SPEC: SPEC is a tag, and no device on this machine carries it.
# blkid's 2 also means it could not read, so it counts only from a blkid that
# lists devices here.
tag_absent() {
    case "$1" in UUID=*|LABEL=*|PARTUUID=*|PARTLABEL=*) ;; *) return 1 ;; esac
    blkid -o device -t "$1" >/dev/null 2>&1
    (( $? == 2 )) || return 1
    [[ -n "$(blkid -o device 2>/dev/null)" ]]
}

# The fstab swap lines (not commented) naming PATH, by what each resolves to;
# with SPEC, the lines written with exactly that spec, and PATH is not used
# (a device that is not here resolves to nothing, and so do others). Written to
# a copy, checked, and moved into place: fstab is whole at every moment, or it
# mounts nothing at the next start. Fails, with fstab as it was, when the copy
# could not be written.
comment_fstab() {
    local path="$1" by_spec="${2:-}" n=0 bad=0 line spec type opts hit
    [[ -f "$FSTAB" ]] || return 0
    local tmp="${FSTAB}.joinery-swap.$$"
    # cp first: the owner and mode are kept.
    cp -p "$FSTAB" "$tmp" 2>/dev/null || bad=1
    if (( ! bad )); then
        {
            while IFS= read -r line || [[ -n "$line" ]]; do
                read -r spec _ type opts _ <<< "$line"
                hit=0
                if [[ "$line" != \#* && "$type" == "swap" && -n "$spec" ]]; then
                    if [[ -n "$by_spec" ]]; then
                        [[ "$spec" == "$by_spec" && ",$opts," != *,noauto,* ]] && hit=1
                    else
                        [[ "$(resolve "$spec")" == "$path" ]] && hit=1
                    fi
                fi
                if (( hit )); then
                    printf '%s%s\n' "$MARK" "$line" || bad=1
                    n=$((n + 1))
                else
                    printf '%s\n' "$line" || bad=1
                fi
            done < "$FSTAB"
        } 2>/dev/null > "$tmp" || bad=1
    fi
    if (( ! bad && n == 0 )); then rm -f "$tmp"; return 0; fi
    if (( ! bad )) && [[ "$(grep -c '' "$tmp" 2>/dev/null)" == "$(grep -c '' "$FSTAB")" ]] \
        && sync "$tmp" 2>/dev/null && mv -f "$tmp" "$FSTAB"; then
        sync "$(dirname "$FSTAB")" 2>/dev/null
        return 0
    fi
    rm -f "$tmp"
    (( FSTAB_WARNED )) || warn "could not write ${FSTAB#"$FS_ROOT"}, so it is as it was; tried again next run"
    FSTAB_WARNED=1
    return 1
}

# Every swap unit whose device is PATH, masked: an fstab line's and a GPT
# swap partition's alike (systemd-gpt-auto-generator needs no fstab line).
mask_units() {
    local path="$1" unit what
    for unit in $(systemctl list-units --type=swap --all --plain --no-legend 2>/dev/null | awk '{print $1}'); do
        what="$(systemctl show -p What --value "$unit" 2>/dev/null)"
        [[ -n "$what" && "$(resolve "$what")" == "$path" ]] || continue
        systemctl mask "$unit" >/dev/null 2>&1 && say "masked ${unit} (systemctl unmask ${unit} restores it)"
    done
}

# Switch off, zero and remake one active plain swap, when memory has room.
retire_plain() {
    local path="$1" type="$2" used_kb="$3" avail_kb uuid label
    avail_kb="$(awk '$1 == "MemAvailable:" { print $2; exit }' "$MEMINFO" 2>/dev/null)"
    if (( used_kb + 262144 > ${avail_kb:-0} )); then
        say "plain swap ${path} holds $(( used_kb / 1024 )) MiB and memory has $(( ${avail_kb:-0} / 1024 )) MiB free: kept until a run with room"
        return 0
    fi
    uuid="$(blkid -s UUID -o value "${FS_ROOT}${path}" 2>/dev/null)"
    label="$(blkid -s LABEL -o value "${FS_ROOT}${path}" 2>/dev/null)"
    swapoff "${FS_ROOT}${path}" || { warn "swapoff of ${path} failed; kept"; return 0; }
    # What the kernel wrote there stays readable after swapoff: zero it.
    local zeroed=1
    zero_swap "$path" || { zeroed=0; FAILED_NOW+="${path}"$'\n'; warn "could not zero ${path}: its old pages may still be readable; tried again next run"; }
    remake_swap "$path" "$uuid" "$label"
    local kept="; its fstab line is kept behind ${MARK% }"
    comment_fstab "$path" || kept=""
    mask_units "$path"
    if (( zeroed )); then
        record_zeroed "$path"
        say "plain swap ${path} ($(( used_kb / 1024 )) MiB held) is off and zeroed: swap is compressed memory only. To keep disk swap, encrypt it (dm-crypt)${kept}"
    else
        say "plain swap ${path} ($(( used_kb / 1024 )) MiB held) is off, not yet zeroed: swap is compressed memory only. To keep disk swap, encrypt it (dm-crypt)${kept}"
    fi
    retired=1
}

if zram_on; then
    retired=0
    while read -r name type _ used _; do
        [[ -n "$name" ]] || continue
        name="${name//\\040/ }"
        path="$(resolve "$name")"
        [[ -n "$path" ]] || path="$name"
        plain "$path" "$type" || continue
        retire_plain "$path" "$type" "${used:-0}"
    done < <(awk 'NR > 1' "$PROC_SWAPS" 2>/dev/null)
    # A plain swap fstab still names but is not on now would come back at the
    # next boot: its line goes behind the marker too.
    active="$(awk 'NR > 1 { print $1 }' "$PROC_SWAPS" 2>/dev/null)"
    if [[ -f "$FSTAB" ]]; then
        # A snapshot: comment_fstab rewrites the file this reads.
        fstab_now="$(cat "$FSTAB")"
        while read -r spec _ type opts _; do
            [[ "$spec" != \#* && "$type" == "swap" ]] || continue
            # Device-mapper that is closed: no dm-N to know it by, so by its name.
            [[ "$spec" == /dev/mapper/* && ! -e "${FS_ROOT}${spec}" ]] && continue
            path="$(resolve "$spec")"
            if [[ -z "$path" ]]; then
                [[ ",$opts," != *,noauto,* ]] && tag_absent "$spec" || continue
                comment_fstab "" "$spec" || continue
                say "swap ${spec} is not on this machine, and its fstab line is now behind ${MARK% }: every start waited for it"
                retired=1
                continue
            fi
            grep -qxF -- "$path" <<< "$active" && continue
            ptype="partition"; [[ -f "${FS_ROOT}${path}" && "$path" != /dev/* ]] && ptype="file"
            plain "$path" "$ptype" || continue
            comment_fstab "$path" || continue
            mask_units "$path"
            say "plain swap ${path} is not on, and its fstab line is now behind ${MARK% } so it stays off at boot"
            retired=1
        done <<< "$fstab_now"
    fi
    # Every plain swap that is off and has no record of being zeroed is
    # zeroed now: one behind the marker (retired by this run without managing
    # it, used by an earlier boot, or retired by an earlier release with shred,
    # whose failure on a block device left every page while the run said
    # zeroed), and any device carrying a swap signature that nothing switches
    # on - a disk swap whose fstab line someone deleted keeps its pages too
    # (jeremytunnell-vps's /dev/sdb).
    active="$(awk 'NR > 1 { print $1 }' "$PROC_SWAPS" 2>/dev/null)"
    off_swaps=""
    if [[ -f "$FSTAB" ]]; then
        while read -r mark spec _ type _; do
            [[ "$mark" == "${MARK% }" && "$type" == "swap" ]] || continue
            off_swaps+="$(resolve "$spec")"$'\n'
        done < "$FSTAB"
    fi
    while read -r dev; do
        [[ -n "$dev" ]] && off_swaps+="$(resolve "$dev")"$'\n'
    done < <(blkid -o device -t TYPE=swap 2>/dev/null)
    while read -r path; do
        [[ -n "$path" ]] || continue
        grep -qxF -- "$path" <<< "$active" && continue
        zeroed_before "$path" && continue
        grep -qxF -- "$path" <<< "$FAILED_NOW" && continue
        ptype="partition"; [[ -f "${FS_ROOT}${path}" && "$path" != /dev/* ]] && ptype="file"
        plain "$path" "$ptype" || continue
        zero_off_swap "$path" && say "zeroed ${path}, a swap disk that is off: what it held is gone"
    done < <(printf '%s' "$off_swaps" | awk 'NF && !seen[$0]++')
    (( retired )) && systemctl daemon-reload 2>/dev/null
fi
exit 0
