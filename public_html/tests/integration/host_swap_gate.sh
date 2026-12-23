#!/bin/bash
# @joinery-test
# name: host_swap
# tier: safe
# parallel: true
# env: any
# needs: []
# timeout: 60
# covers: [maintenance_scripts/install_tools/host_swap.sh]
#
# The host's swap is compressed memory (zram), never a disk: swap through
# dm-crypt over a loop device over a file locked a 1 GB machine up under
# memory pressure (B32). Against a scratch root with the system's commands
# stubbed:
#
#   - not root and no fixture: skipped; in a container: nothing at all.
#   - the generator package installed first, keeping our config where the two
#     meet; the config written; the device's swap unit started.
#   - with zram on, the platform's encrypted swap file is switched off and its
#     crypttab and fstab lines and the file go; a second run says nothing.
#   - memory that cannot take back what the file holds: kept, said.
#   - zram that does not start: the file is kept.
#   - encrypted swap someone else made (crypttab) is left alone.
#   - plain swap goes: a partition named by UUID in fstab, a swap file, and an
#     fstab line for a plain device that is not on now; each zeroed, made swap
#     again under its own UUID, its line behind the marker, its unit masked;
#     device-mapper swap and swap with no room are kept; a second run is quiet.
#   - a swap line whose tag no device here carries goes behind the marker,
#     nofail or not, and nothing is masked; noauto, LVM and a closed
#     device-mapper line stay, and so does every line when blkid reads nothing.
#   - fstab that cannot be written is left byte for byte as it was, said, and
#     tried again; one that is written keeps its mode.
#   - zeroing is real: the bytes are read back as zero (shred is never used:
#     Ubuntu 26.04's fails on a block device); one that cannot be zeroed is
#     said so, never called zeroed, and tried again the next run.
#   - a swap an earlier run retired with its pages still on it is zeroed once,
#     recorded, and quiet after; one that no longer carries a swap signature,
#     or is on again, is never touched.

set -u
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
SCRIPT="$(cd "$HERE/../../.." && pwd)/maintenance_scripts/install_tools/host_swap.sh"

passed=0; failed=0
chk() {
    if [ "$2" = "$3" ]; then echo "  PASS: $1"; passed=$((passed + 1))
    else echo "  FAIL: $1 (got '$2', want '$3')"; failed=$((failed + 1)); fi
}

if [ "$(id -u)" = "0" ]; then echo "  SKIP: this gate runs unprivileged"; echo "RESULT: PASS 0 0"; exit 0; fi

T="$(mktemp -d)"
trap 'rm -rf "$T"' EXIT
LOG="$T/log"
export GATE_T="$T" GATE_LOG="$LOG"
mkdir -p "$T/bin"
stub() { printf '#!/bin/bash\n%s\n' "$2" > "$T/bin/$1"; chmod 755 "$T/bin/$1"; }
stub dpkg-query '[ -f "$GATE_T/pkg_installed" ] && echo "install ok installed"; exit 0'
stub apt-get 'echo "apt-get $*" >> "$GATE_LOG"; [ -f "$GATE_T/apt_fails" ] && exit 100; [[ "$*" == *install* ]] && touch "$GATE_T/pkg_installed"; exit 0'
# Starting the device's swap unit turns zram on, unless told it will not.
stub systemctl 'echo "systemctl $*" >> "$GATE_LOG"
if [ "$*" = "start dev-zram0.swap" ] && [ ! -f "$GATE_T/zram_fails" ]; then
  printf "/dev/zram0 partition 492012 0 100\n" >> "$GATE_T/root/proc/swaps"
fi
# The swap units the fixture lists (units: UNIT WHAT).
if [ "$1" = list-units ] && [ -f "$GATE_T/units" ]; then awk "{ print \$1 \" loaded active active swap\" }" "$GATE_T/units"; fi
if [ "$1" = show ] && [ -f "$GATE_T/units" ]; then U="${@: -1}" awk "\$1 == ENVIRON[\"U\"] { print \$2 }" "$GATE_T/units"; fi
exit 0'
stub swapoff 'echo "swapoff $*" >> "$GATE_LOG"; d="${1#"$GATE_T/root"}"; [ "$d" = /dev/mapper/cryptswap ] && d=/dev/dm-0; sed -i "\#^$d #d" "$GATE_T/root/proc/swaps"'
# blkid: the fixture's map of tags to devices (blkmap: TAG=VALUE DEVICE UUID LABEL).
# It lists the root disk with them unless blkid_blind says it reads nothing;
# a tag it does not know is exit 2, as is a machine it cannot read.
stub blkid 'if [ "$1" = -s ] && [ "$2" = TYPE ]; then d="${@: -1}"; [ -e "$d" ] || exit 2; [ -f "$GATE_T/notswap" ] && echo ext4 || echo swap; exit 0; fi
m="$GATE_T/blkmap"
if [ "$*" = "-o device" ]; then [ -f "$GATE_T/blkid_blind" ] && exit 2; echo /dev/sda; [ -f "$m" ] && awk "{ print \$2 }" "$m"; exit 0; fi
[ -f "$m" ] || exit 2
case "$1" in
  -o) awk -v t="$4" "\$1 == t { print \$2; f = 1 } END { exit f ? 0 : 2 }" "$m"; exit $? ;;
  -s) d="${@: -1}"; d="${d#"$GATE_T/root"}"; f=$([ "$2" = UUID ] && echo 3 || echo 4); awk -v d="$d" -v f="$f" "\$2 == d && \$f != \"-\" { print \$f }" "$m" ;;
esac; exit 0'
stub shred 'echo "shred $*" >> "$GATE_LOG"; exit 1'
# secret FILE: a swap holding pages; state FILE: zeroed (same size, all zero), or what is left.
secret() { for _ in $(seq 1 200); do printf 'vault-key-page '; done > "$1"; }
state() { local n; n="$(stat -c %s "$1")"; if (( n > 0 )) && cmp -s -n "$n" "$1" /dev/zero; then echo "zeroed $n"; else echo "left $n"; fi; }
SECRET_SIZE=3000
stub mkswap 'echo "mkswap $*" >> "$GATE_LOG"'
# cp: with disk_full, the copy is /dev/full, where every write finds no room.
stub cp 'if [ -f "$GATE_T/disk_full" ]; then ln -s /dev/full "${@: -1}"; else exec /usr/bin/cp "$@"; fi'
stub sleep ':'
stub systemd-detect-virt 'exit 1'

fixture() {  # USED_KB AVAIL_KB
    [ -d "$T/root/etc" ] && chmod 755 "$T/root/etc"
    rm -rf "$T/root" "$T/pkg_installed" "$T/zram_fails" "$T/apt_fails" "$T/blkmap" "$T/units" "$T/notswap" "$T/blkid_blind" "$T/disk_full"; : > "$LOG"
    R="$T/root"
    mkdir -p "$R/etc/systemd" "$R/proc" "$R/dev/mapper"
    printf '# <target name>\t<source device>\t<key file>\t<options>\ncryptswap /swapfile /dev/urandom swap,cipher=aes-xts-plain64,size=256,nofail\n' > "$R/etc/crypttab"
    printf 'UUID=abc / ext4 defaults 0 1\n/dev/mapper/cryptswap none swap sw,nofail 0 0\n' > "$R/etc/fstab"
    printf 'Filename\t\t\t\tType\t\tSize\t\tUsed\t\tPriority\n/dev/dm-0 partition 1048572 %s -2\n' "$1" > "$R/proc/swaps"
    printf 'MemTotal: 984560 kB\nMemAvailable: %s kB\n' "$2" > "$R/proc/meminfo"
    : > "$R/dev/dm-0"; ln -s ../dm-0 "$R/dev/mapper/cryptswap"
    : > "$R/swapfile"
}
run() { PATH="$T/bin:$PATH" JOINERY_SWAP_ROOT="$T/root" bash "$SCRIPT" "$@"; }

echo "=== not root, no fixture: skipped ==="
out="$(PATH="$T/bin:$PATH" bash "$SCRIPT" 2>&1)"
chk "says it skips" "$(grep -c 'not root - skipping' <<< "$out")" "1"

echo "=== in a container: nothing ==="
fixture 256 500000; : > "$T/root/.dockerenv"
out="$(run 2>&1)"
chk "no output, no command, nothing written" "${#out}|$(wc -l < "$LOG" | tr -d ' ')|$( [ -e "$T/root/etc/systemd/zram-generator.conf" ] && echo conf || echo none)" "0|0|none"

echo "=== the encrypted swap file becomes zram ==="
fixture 256 500000
out="$(run 2>&1)"
chk "the generator package installed first, keeping our config where the two meet" \
    "$(grep -c 'install -y -qq systemd-zram-generator' "$LOG")|$(grep -c 'force-confold' "$LOG")|$(grep -n -e '^apt-get' -e '^systemctl daemon-reload' "$LOG" | head -1 | cut -d: -f2 | cut -d' ' -f1)" "1|1|apt-get"
chk "the size of memory up to 4 GiB, zstd, ahead of any other swap" \
    "$(grep -c -e '^zram-size = min(ram, 4096)$' -e '^compression-algorithm = zstd$' -e '^swap-priority = 100$' "$T/root/etc/systemd/zram-generator.conf")" "3"
chk "its swap unit started, and said" "$(grep -c '^systemctl start dev-zram0.swap$' "$LOG")|$(grep -c 'compressed memory (zram) is on' <<< "$out")" "1|1"
chk "the file switched off, its lines and the file gone, and said" \
    "$(grep -c "^swapoff $T/root/dev/mapper/cryptswap$" "$LOG")|$(grep -c cryptswap "$T/root/etc/crypttab")|$(grep -c cryptswap "$T/root/etc/fstab")|$(grep -c '^UUID=abc' "$T/root/etc/fstab")|$( [ -e "$T/root/swapfile" ] && echo file || echo gone)|$(grep -c 'retired' <<< "$out")" \
    "1|0|0|1|gone|1"
: > "$LOG"
out="$(run 2>&1)"
chk "a second run says nothing and changes nothing" "${#out}|$(grep -c -e '^apt-get' -e '^swapoff' -e restart "$LOG")" "0|0"

echo "=== memory that cannot take back what the file holds: kept ==="
fixture 900000 500000
out="$(run 2>&1)"
chk "zram on, the file kept and said, nothing removed" \
    "$(grep -c 'kept until a run with room' <<< "$out")|$(grep -c '^swapoff' "$LOG")|$(grep -c cryptswap "$T/root/etc/crypttab")|$( [ -e "$T/root/swapfile" ] && echo file)" "1|0|1|file"

echo "=== zram that does not start: the file is kept ==="
fixture 256 500000; touch "$T/zram_fails"
out="$(run 2>&1)"
chk "warned, the file kept" "$(grep -c 'zram did not start' <<< "$out")|$(grep -c '^swapoff' "$LOG")|$(grep -c cryptswap "$T/root/etc/crypttab")" "1|0|1"

echo "=== the package that will not install: nothing changes ==="
fixture 256 500000; touch "$T/apt_fails"
out="$(run 2>&1)"
chk "warned, no config, the file kept" "$(grep -c "could not install systemd-zram-generator" <<< "$out")|$( [ -e "$T/root/etc/systemd/zram-generator.conf" ] && echo conf || echo none)|$(grep -c cryptswap "$T/root/etc/crypttab")" "1|none|1"

echo "=== encrypted swap someone else made is left alone ==="
fixture 256 500000
printf 'myswap /dev/sdb /dev/urandom swap\n' > "$T/root/etc/crypttab"
out="$(run 2>&1)"
chk "zram on, the other swap untouched" "$(grep -c '^swapoff' "$LOG")|$(grep -c myswap "$T/root/etc/crypttab")|$( [ -e "$T/root/swapfile" ] && echo file)" "0|1|file"

# plainfix: zram already on, the platform's file long gone; then the rows given.
plainfix() {  # AVAIL_KB, then /proc/swaps rows
    fixture 0 "$1"; shift
    R="$T/root"; touch "$T/pkg_installed"
    printf 'UUID=abc / ext4 defaults 0 1\n' > "$R/etc/fstab"; : > "$R/etc/crypttab"; rm -f "$R/swapfile"
    printf '# Written by host_swap.sh. Swap is compressed memory: nothing reaches a disk.\n[zram0]\nzram-size = min(ram, 4096)\ncompression-algorithm = zstd\nswap-priority = 100\n' > "$R/etc/systemd/zram-generator.conf"
    printf 'Filename\t\t\t\tType\t\tSize\t\tUsed\t\tPriority\n/dev/zram0 partition 984560 1000 100\n' > "$R/proc/swaps"
    local row; for row in "$@"; do printf '%s\n' "$row" >> "$R/proc/swaps"; done
}

echo "=== a plain swap partition named by UUID (Linode's swap disk) goes ==="
plainfix 500000 "/dev/sdb partition 524284 150000 -2"
secret "$T/root/dev/sdb"
printf 'UUID=sw1 none swap sw 0 0\n' >> "$T/root/etc/fstab"
printf 'UUID=sw1 /dev/sdb sw1 -\n' > "$T/blkmap"
printf 'dev-disk-by\\x2duuid-sw1.swap /dev/sdb\n' > "$T/units"
out="$(run 2>&1)"
chk "switched off, zeroed, made swap again under its own UUID" \
    "$(grep -c "^swapoff $T/root/dev/sdb$" "$LOG")|$(state "$T/root/dev/sdb")|$(grep -c "^mkswap -U sw1 $T/root/dev/sdb$" "$LOG")" "1|zeroed $SECRET_SIZE|1"
chk "  read back as zero, said, recorded; shred never run" \
    "$(grep -c 'is off and zeroed' <<< "$out")|$(cat "$T/root/var/lib/joinery/host_swap_zeroed")|$(grep -c '^shred' "$LOG")" "1|/dev/sdb|0"
chk "its UUID fstab line behind the marker, the root line untouched" \
    "$(grep -c '^#joinery-host-swap UUID=sw1 none swap sw 0 0$' "$T/root/etc/fstab")|$(grep -c '^UUID=abc / ext4' "$T/root/etc/fstab")" "1|1"
chk "its swap unit masked, and how to restore it said" \
    "$(grep -c '^systemctl mask dev-disk-by\\x2duuid-sw1.swap$' "$LOG")|$(grep -c 'systemctl unmask' <<< "$out")|$(grep -c 'To keep disk swap, encrypt it' <<< "$out")" "1|1|1"
: > "$LOG"
out="$(run 2>&1)"
chk "a second run says nothing and changes nothing" "${#out}|$(grep -c -e '^swapoff' -e '^shred' -e '^mkswap' -e mask "$LOG")" "0|0"

echo "=== a swap file goes, kept as a file ==="
plainfix 500000 "/swap.img file 4194300 1000 -2"
secret "$T/root/swap.img"
printf '/swap.img none swap sw 0 0\n' >> "$T/root/etc/fstab"
out="$(run 2>&1)"
chk "switched off, zeroed in place, its line behind the marker" \
    "$(grep -c "^swapoff $T/root/swap.img$" "$LOG")|$(state "$T/root/swap.img")|$(grep -c '^#joinery-host-swap /swap.img' "$T/root/etc/fstab")" "1|zeroed $SECRET_SIZE|1"

echo "=== device-mapper swap is kept, plain or not ==="
plainfix 500000 "/dev/dm-5 partition 524284 1000 -2"
secret "$T/root/dev/dm-5"; ln -s ../dm-5 "$T/root/dev/mapper/vg-swap"
printf '/dev/mapper/vg-swap none swap sw 0 0\n' >> "$T/root/etc/fstab"
out="$(run 2>&1)"
chk "untouched: no swapoff, its line as it was" "$(grep -c -e '^swapoff' -e '^mkswap' "$LOG")|$(grep -c '^/dev/mapper/vg-swap' "$T/root/etc/fstab")|$(state "$T/root/dev/dm-5")" "0|1|left $SECRET_SIZE"

echo "=== plain swap memory cannot take back: kept ==="
plainfix 500000 "/dev/sdb partition 524284 400000 -2"
: > "$T/root/dev/sdb"; printf '/dev/sdb none swap sw 0 0\n' >> "$T/root/etc/fstab"
out="$(run 2>&1)"
chk "kept and said, its line as it was" "$(grep -c 'kept until a run with room' <<< "$out")|$(grep -c '^swapoff' "$LOG")|$(grep -c '^/dev/sdb none swap' "$T/root/etc/fstab")" "1|0|1"

echo "=== a plain fstab swap line that is not on now ==="
plainfix 500000
secret "$T/root/dev/sdc"; printf '/dev/sdc none swap sw 0 0\n' >> "$T/root/etc/fstab"
out="$(run 2>&1)"
chk "behind the marker so it stays off at boot, nothing switched off" \
    "$(grep -c '^#joinery-host-swap /dev/sdc' "$T/root/etc/fstab")|$(grep -c '^swapoff' "$LOG")|$(grep -c 'stays off at boot' <<< "$out")" "1|0|1"
chk "  and zeroed: an earlier boot may have used it" "$(state "$T/root/dev/sdc")|$(grep -c 'zeroed /dev/sdc' <<< "$out")" "zeroed $SECRET_SIZE|1"

echo "=== a swap line for a disk this machine does not have (Linode's image, no swap disk) ==="
plainfix 500000
printf 'UUID=gone none swap sw 0 0\nLABEL=lost none swap sw,nofail 0 0\nUUID=later none swap sw,noauto 0 0\n/dev/vg0/swap none swap sw 0 0\n' >> "$T/root/etc/fstab"
printf 'dev-vg0-swap.swap /dev/vg0/swap\n' > "$T/units"
out="$(run 2>&1)"
chk "behind the marker, nofail or not, and said once each" \
    "$(grep -c -e '^#joinery-host-swap UUID=gone none swap sw 0 0$' -e '^#joinery-host-swap LABEL=lost none swap sw,nofail 0 0$' "$T/root/etc/fstab")|$(grep -c 'is not on this machine' <<< "$out")" "2|2"
chk "  noauto and LVM lines stay, the root line too; nothing masked, switched off or zeroed" \
    "$(grep -c -e '^UUID=later none' -e '^/dev/vg0/swap none' -e '^UUID=abc / ext4' "$T/root/etc/fstab")|$(grep -c -e mask -e '^swapoff' -e '^mkswap' "$LOG")|$(grep -c WARNING <<< "$out")" "3|0|0"
chk "  systemd is told" "$(grep -c '^systemctl daemon-reload$' "$LOG")" "1"
: > "$LOG"; out="$(run 2>&1)"
chk "  a second run says nothing and changes nothing" "${#out}|$(grep -c -e mask -e '^mkswap' -e daemon-reload "$LOG")" "0|0"
plainfix 500000; touch "$T/blkid_blind"
printf 'UUID=gone none swap sw 0 0\n' >> "$T/root/etc/fstab"
out="$(run 2>&1)"
chk "  a blkid that reads nothing is no answer: the line stays" "$(grep -c '^UUID=gone none' "$T/root/etc/fstab")|${#out}" "1|0"

echo "=== fstab that cannot be written stays whole ==="
plainfix 500000 "/dev/sdb partition 524284 1000 -2"
secret "$T/root/dev/sdb"
printf '/dev/sdb none swap sw 0 0\n/dev/sdc none swap sw 0 0\nUUID=gone none swap sw 0 0\n# no newline at the end' >> "$T/root/etc/fstab"
secret "$T/root/dev/sdc"
chmod 640 "$T/root/etc/fstab"; cp "$T/root/etc/fstab" "$T/fstab.was"
chmod 555 "$T/root/etc"
out="$(run 2>&1)"
chk "byte for byte as it was, nothing left beside it, warned once" \
    "$(cmp -s "$T/fstab.was" "$T/root/etc/fstab" && echo same)|$(ls "$T/root/etc" | grep -c joinery-swap)|$(grep -c 'could not write /etc/fstab, so it is as it was' <<< "$out")" "same|0|1"
chk "  never said to be behind the marker" "$(grep -c -e 'now behind' -e 'kept behind' <<< "$out")" "0"
chk "  the disk that was on is off and zeroed all the same" \
    "$(grep -c "^swapoff $T/root/dev/sdb$" "$LOG")|$(state "$T/root/dev/sdb")|$(grep -c 'is off and zeroed' <<< "$out")" "1|zeroed $SECRET_SIZE|1"
chmod 755 "$T/root/etc"
out="$(run 2>&1)"
chk "  the next run that can write does all three, and says so" \
    "$(grep -c '^#joinery-host-swap ' "$T/root/etc/fstab")|$(grep -c 'now behind' <<< "$out")|$(sed 's/^#joinery-host-swap //' "$T/root/etc/fstab" | diff - <(cat "$T/fstab.was"; echo) >/dev/null && echo rest)" "3|3|rest"
chk "  and keeps the file's mode" "$(stat -c %a "$T/root/etc/fstab")" "640"

plainfix 500000; touch "$T/disk_full"
printf 'UUID=gone none swap sw 0 0\n' >> "$T/root/etc/fstab"; cp "$T/root/etc/fstab" "$T/fstab.was"
out="$(run 2>&1)"
chk "  no room on the disk for the copy: as it was, and said" \
    "$(cmp -s "$T/fstab.was" "$T/root/etc/fstab" && echo same)|$(ls "$T/root/etc" | grep -c joinery-swap)|$(grep -c 'could not write /etc/fstab' <<< "$out")|$(grep -c 'now behind' <<< "$out")" "same|0|1|0"

echo "=== a closed device-mapper swap line is left alone ==="
plainfix 500000
printf '/dev/mapper/mine none swap sw 0 0\n' >> "$T/root/etc/fstab"
out="$(run 2>&1)"
chk "its line as it was, its unit not masked" "$(grep -c '^/dev/mapper/mine none' "$T/root/etc/fstab")|$(grep -c mask "$LOG")|${#out}" "1|0|0"

echo "=== a swap disk with no fstab line left, found by its signature (jeremytunnell-vps) ==="
plainfix 500000
secret "$T/root/dev/sdb"
printf 'TYPE=swap /dev/sdb sw2 linode-swap\n' > "$T/blkmap"
out="$(run 2>&1)"
chk "zeroed, made swap again under its UUID and label, recorded, said" \
    "$(state "$T/root/dev/sdb")|$(grep -c "^mkswap -U sw2 -L linode-swap $T/root/dev/sdb$" "$LOG")|$(cat "$T/root/var/lib/joinery/host_swap_zeroed")|$(grep -c 'zeroed /dev/sdb, a swap disk that is off' <<< "$out")" "zeroed $SECRET_SIZE|1|/dev/sdb|1"
: > "$LOG"; out="$(run 2>&1)"
chk "  a second run says nothing and writes nothing" "${#out}|$(grep -c '^mkswap' "$LOG")" "0|0"
plainfix 500000 "/dev/sdb partition 524284 1000 -2"
sed -i '/zram0/d' "$T/root/proc/swaps"; touch "$T/zram_fails"
secret "$T/root/dev/sdc"
printf 'TYPE=swap /dev/sdc sw3 -\n' > "$T/blkmap"
out="$(run 2>&1)"
chk "  never while zram is not on" "$(state "$T/root/dev/sdc")" "left $SECRET_SIZE"

echo "=== zram not on: plain swap is never touched ==="
plainfix 500000 "/dev/sdb partition 524284 1000 -2"
sed -i '/zram0/d' "$T/root/proc/swaps"; touch "$T/zram_fails"
secret "$T/root/dev/sdb"; printf '/dev/sdb none swap sw 0 0\n' >> "$T/root/etc/fstab"
out="$(run 2>&1)"
chk "the disk swap stays: no swapoff, no zeroing" "$(grep -c '^swapoff' "$LOG")|$(grep -c '^/dev/sdb none swap' "$T/root/etc/fstab")|$(state "$T/root/dev/sdb")" "0|1|left $SECRET_SIZE"

echo "=== a swap that cannot be zeroed is never called zeroed ==="
plainfix 500000 "/dev/sdb partition 524284 1000 -2"
secret "$T/root/dev/sdb"; chmod 444 "$T/root/dev/sdb"
printf '/dev/sdb none swap sw 0 0\n' >> "$T/root/etc/fstab"
out="$(run 2>&1)"
chk "warned once, said not yet zeroed, not recorded" \
    "$(grep -c 'could not zero /dev/sdb' <<< "$out")|$(grep -c 'is off, not yet zeroed' <<< "$out")|$(grep -c 'is off and zeroed' <<< "$out")|$( [ -e "$T/root/var/lib/joinery/host_swap_zeroed" ] && echo rec || echo none)" "1|1|0|none"
out="$(run 2>&1)"
chk "  tried again the next run" "$(grep -c 'could not zero /dev/sdb' <<< "$out")" "1"
chmod 644 "$T/root/dev/sdb"
out="$(run 2>&1)"
chk "  and zeroed once it can be" "$(state "$T/root/dev/sdb")|$(grep -c 'zeroed /dev/sdb, a swap disk that is off' <<< "$out")" "zeroed $SECRET_SIZE|1"

echo "=== a swap an earlier release retired with its pages on it ==="
plainfix 500000
secret "$T/root/dev/sdb"
printf '#joinery-host-swap UUID=sw1 none swap sw 0 0\n' >> "$T/root/etc/fstab"
printf 'UUID=sw1 /dev/sdb sw1 swaplabel\n' > "$T/blkmap"
out="$(run 2>&1)"
chk "zeroed, made swap again under its UUID and label, recorded, said" \
    "$(state "$T/root/dev/sdb")|$(grep -c "^mkswap -U sw1 -L swaplabel $T/root/dev/sdb$" "$LOG")|$(cat "$T/root/var/lib/joinery/host_swap_zeroed")|$(grep -c 'zeroed /dev/sdb, a swap disk that is off' <<< "$out")" "zeroed $SECRET_SIZE|1|/dev/sdb|1"
: > "$LOG"; out="$(run 2>&1)"
chk "  a second run says nothing and writes nothing" "${#out}|$(grep -c '^mkswap' "$LOG")" "0|0"
plainfix 500000
secret "$T/root/dev/sdb"; touch "$T/notswap"
printf '#joinery-host-swap UUID=sw1 none swap sw 0 0\n' >> "$T/root/etc/fstab"
printf 'UUID=sw1 /dev/sdb sw1 -\n' > "$T/blkmap"
out="$(run 2>&1)"
chk "one that no longer carries a swap signature is never touched" "$(state "$T/root/dev/sdb")|$(grep -c '^mkswap' "$LOG")" "left $SECRET_SIZE|0"
plainfix 500000 "/dev/sdb partition 524284 400000 -2"
secret "$T/root/dev/sdb"
printf '#joinery-host-swap /dev/sdb none swap sw 0 0\n' >> "$T/root/etc/fstab"
out="$(run 2>&1)"
chk "one that is on again is never zeroed" "$(state "$T/root/dev/sdb")|$(grep -c 'zeroed /dev/sdb' <<< "$out")" "left $SECRET_SIZE|0"

echo
echo "RESULT: $( [ "$failed" -eq 0 ] && echo PASS || echo FAIL ) $passed $failed"
[ "$failed" -eq 0 ]
