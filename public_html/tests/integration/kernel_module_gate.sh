#!/bin/bash
# @joinery-test
# name: kernel_module
# tier: safe
# parallel: true
# env: any
# needs: []
# timeout: 60
# covers: [maintenance_scripts/sysadmin_tools/kernel_module.sh]
#
# kernel_module.sh is what the agent's kernel_module observe word runs as root
# (specs/agent_recipes_and_vocabulary.md, the 2026-12-17 entry). This gate
# pins its contract against a fixture machine: it answers about the one module
# asked for and the modules holding it, and about no other; no size, state or
# address leaves; at most 16 holders are named; a name that is not a module
# name is refused and nothing is read; inside a container it reads nothing;
# and the script runs no write.

set -u
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../../.." && pwd)"
SCRIPT="$ROOT/maintenance_scripts/sysadmin_tools/kernel_module.sh"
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
jv() { python3 -c 'import json,sys
d=json.load(open(sys.argv[1]))
for k in sys.argv[2].split("."):
    d=d[int(k)] if isinstance(d,list) else d[k]
print(json.dumps(d) if isinstance(d,(list,dict,bool)) else d)' "$1" "$2" 2>/dev/null; }
F="$T/fx"; mkdir -p "$F/modules"
cat > "$F/proc_modules" <<'PM'
tls 155648 3 mlx5_core,bonding, Live 0xffffffffc0a00000
mlx5_core 2000000 1 mlx5_ib, Live 0xffffffffc0b00000 (OE)
sctp 500000 2 - Live 0xffffffffc0c00000
nf_conntrack 200000 4 nf_nat,xt_conntrack, Live 0xffffffffc0d00000
nvidia 9000000 40 nvidia_uvm, Live 0xffffffffc0e00000 (POE)
PM
printf 'kernel/fs/ext4/ext4.ko\nkernel/crypto/crc32c-generic.ko\n' > "$F/modules/modules.builtin"
printf 'kernel/net/tls/tls.ko.zst:\nkernel/net/sctp/sctp.ko.zst: kernel/lib/libcrc32c.ko.zst\nkernel/drivers/usb/storage/usb-storage.ko.zst:\n' > "$F/modules/modules.dep"
printf '# Written by host_housekeeping.sh\ninstall sctp /bin/false\nblacklist sctp\ninstall floppy /bin/true\n' > "$F/rare.conf"
ask() { KERNEL_MODULE_FIXTURE="$F" bash "$SCRIPT" "$@" > "$T/out.json" 2> "$T/err"; echo $?; }

echo "=== One named module ==="
rc=$(ask tls)
chk "a loaded module: its holder count and the modules holding it" \
    "$rc|$(jv "$T/out.json" read)|$(jv "$T/out.json" module)|$(jv "$T/out.json" loaded)|$(jv "$T/out.json" holder_count)|$(jv "$T/out.json" holders)|$(jv "$T/out.json" more)" \
    '0|true|tls|true|3|["mlx5_core", "bonding"]|0'
chk "  with whether the kernel could load it, has it built in, and whether this machine's file refuses it" \
    "$(jv "$T/out.json" available)|$(jv "$T/out.json" built_in)|$(jv "$T/out.json" refused)" "true|false|false"
chk "  and nothing about any other module, no size, state or address" \
    "$(grep -c -e nvidia -e sctp -e conntrack -e mlx5_ib -e 155648 -e Live -e 0xffff -e OE "$T/out.json")" "0"
chk "  as one line of JSON with exactly its keys" \
    "$(wc -l < "$T/out.json")|$(python3 -c 'import json,sys; print(",".join(sorted(json.load(open(sys.argv[1])).keys())))' "$T/out.json")" \
    "1|available,built_in,generated_at,holder_count,holders,loaded,module,more,read,refused"
rc=$(ask sctp)
chk "held by sockets alone: a count and no holder; refused by this machine's file" \
    "$(jv "$T/out.json" loaded)|$(jv "$T/out.json" holder_count)|$(jv "$T/out.json" holders)|$(jv "$T/out.json" refused)" "true|2|[]|true"
rc=$(ask vsock)
chk "not loaded and not a module of this kernel: every answer no" \
    "$rc|$(jv "$T/out.json" loaded)|$(jv "$T/out.json" available)|$(jv "$T/out.json" built_in)|$(jv "$T/out.json" holder_count)|$(jv "$T/out.json" refused)" "0|false|false|false|0|false"
rc=$(ask ext4)
chk "compiled into the kernel: built in, never loaded" "$(jv "$T/out.json" loaded)|$(jv "$T/out.json" built_in)" "false|true"
rc=$(ask usb-storage)
chk "a name with - is the kernel's name with _, and its file is found under either" "$(jv "$T/out.json" module)|$(jv "$T/out.json" available)" "usb_storage|true"
rc=$(ask crc32c_generic)
chk "  built in under a file name with -" "$(jv "$T/out.json" built_in)" "true"
rc=$(ask floppy)
chk "a line of the file that does not refuse (install NAME /bin/true) is not a refusal" "$(jv "$T/out.json" refused)" "false"
rc=$(ask tl)
chk "a name is matched whole, never as the start of another" "$(jv "$T/out.json" loaded)|$(jv "$T/out.json" available)" "false|false"

echo "=== Caps ==="
printf 'tls 155648 20 %s Live 0x0\n' "$(for i in $(seq 1 18); do printf 'drv_%s,' "$i"; done)bad.name,\$(id)," > "$F/proc_modules"
rc=$(ask tls)
chk "at most 16 holders are named, the rest counted, and one that is no module name is dropped" \
    "$(python3 -c 'import json,sys; print(len(json.load(open(sys.argv[1]))["holders"]))' "$T/out.json")|$(jv "$T/out.json" more)|$(grep -c -e 'bad.name' -e 'id)' "$T/out.json")" "16|2|0"
printf 'tls x9 3 - Live 0x0\n' > "$F/proc_modules"; printf 'tls 1 notanumber - Live\n' >> "$F/proc_modules"
printf 'tls 1 99999999999999 - Live\n' > "$F/proc_modules"
rc=$(ask tls)
chk "a holder count that is no small number is 0, and the answer is still JSON" "$rc|$(jv "$T/out.json" loaded)|$(jv "$T/out.json" holder_count)" "0|true|0"

echo "=== Refusals ==="
for bad in 'a b' 'tls;id' '../etc' '$(id)' "$(printf 'x%.0s' $(seq 1 65))" '' 'tls
sctp'; do
    rc=$(ask "$bad")
    chk "a name that is no module name is refused and nothing is said: $(printf '%q' "${bad:0:12}")" "$rc|$(wc -c < "$T/out.json")|$(grep -c '^Usage' "$T/err")" "2|0|1"
done
rc=$(KERNEL_MODULE_FIXTURE="$F" bash "$SCRIPT" > "$T/out.json" 2>/dev/null; echo $?)
chk "no name is refused" "$rc|$(wc -c < "$T/out.json")" "2|0"
rc=$(ask tls sctp)
chk "two names are refused: one module an ask" "$rc|$(wc -c < "$T/out.json")" "2|0"
touch "$F/dockerenv"; rc=$(ask tls)
chk "inside a container the kernel is the host's: nothing is read, and it says so" \
    "$rc|$(jv "$T/out.json" read)|$(jv "$T/out.json" reason)|$(grep -c -e tls -e loaded "$T/out.json")" "0|false|container|0"
rm "$F/dockerenv"; touch "$F/containerenv"; rc=$(ask tls)
chk "  the site container engine's mark too" "$(jv "$T/out.json" reason)" "container"
rm "$F/containerenv" "$F/proc_modules"; rc=$(ask tls)
chk "a /proc/modules this run cannot read: it says so" "$rc|$(jv "$T/out.json" read)|$(jv "$T/out.json" reason)" "0|false|unreadable"

echo "=== The script itself ==="
chk "the fixture is honoured only when this is not root" "$(grep -c '"$(id -u)" != "0" && -n "${KERNEL_MODULE_FIXTURE:-}"' "$SCRIPT")" "1"
chk "it runs nothing that writes or loads: no modprobe, insmod, rmmod, tee, rm, mv, or redirect to a file" \
    "$(grep -v '^[[:space:]]*#' "$SCRIPT" | grep -c -E '(^|[;&|(][[:space:]]*)(modprobe|insmod|rmmod|tee|rm|mv|cp|systemctl|sed -i)[[:space:]]|>[[:space:]]*/(etc|var|lib|proc|usr|run|tmp)')" "0"
chk "it reads no module's parameters and no /sys" "$(grep -v '^[[:space:]]*#' "$SCRIPT" | grep -c -e '/sys/' -e parameters)" "0"

echo
echo "RESULT: $passed passed, $failed failed"
[ "$failed" -eq 0 ]
