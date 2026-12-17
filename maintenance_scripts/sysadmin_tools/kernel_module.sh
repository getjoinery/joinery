#!/usr/bin/env bash
#
# kernel_module.sh - what the kernel_module agent word carries: whether ONE
# named kernel module is loaded on this machine, and what holds it, as one
# JSON object on stdout.
#
# Usage: bash kernel_module.sh NAME     (letters, digits, _ and -, 1 to 64)
#
# Version: 1.0 - the kernel_module word (specs/agent_recipes_and_vocabulary.md, the 2026-12-17 entry)
#
# The question it answers is "does any machine here use this module", asked
# before the module joins the list the kernel never loads
# (install_tools/_kernel_settings.sh RARE_MODULES): tls was proved unused on
# four boxes by SSH and could not be read on eight.
#
#   {"read":true,"module":NAME,"loaded":BOOL,"built_in":BOOL,"available":BOOL,
#    "holder_count":N,"holders":[NAME],"more":N,"refused":BOOL,"generated_at":UNIX}
#   {"read":false,"reason":"container"|"unreadable","generated_at":UNIX}
#
# loaded: the module's name is in /proc/modules. built_in: the running kernel
# has it compiled in (modules.builtin), so it is never in /proc/modules and
# cannot be refused. available: the running kernel has it as a file it could
# load (modules.dep). holder_count is the kernel's own count of what holds it,
# sockets and files among them; holders are the loaded modules among those, at
# most MAX_HOLDERS by name, the rest counted in more. refused: this machine's
# never-load file names it.
#
# What never leaves: any module but the one asked for and the modules holding
# it; a size, a state, a taint flag or a load address (root reads real kernel
# addresses in /proc/modules); a module's parameters; any other line of any
# file. Inside a container the kernel is the host's, so the answer would be
# about another party's machine: it reads nothing and says so.
#
# Reads only. The paths below can be pointed elsewhere by a test, and only
# when this is not root.

set -u
MAX_HOLDERS=16
PROC_MODULES="/proc/modules"
MODULES_DIR="/lib/modules/$(uname -r 2>/dev/null)"
RARE_CONF="/etc/modprobe.d/joinery-rare-modules.conf"
CONTAINER_MARKS=(/.dockerenv /run/.containerenv)
if [[ "$(id -u)" != "0" && -n "${KERNEL_MODULE_FIXTURE:-}" ]]; then
    PROC_MODULES="${KERNEL_MODULE_FIXTURE%/}/proc_modules"
    MODULES_DIR="${KERNEL_MODULE_FIXTURE%/}/modules"
    RARE_CONF="${KERNEL_MODULE_FIXTURE%/}/rare.conf"
    CONTAINER_MARKS=("${KERNEL_MODULE_FIXTURE%/}/dockerenv" "${KERNEL_MODULE_FIXTURE%/}/containerenv")
fi

name_ok() { [[ "$1" =~ ^[A-Za-z0-9_-]{1,64}$ ]]; }
now="$(date -u +%s)"

if [[ $# -ne 1 ]] || ! name_ok "$1"; then
    echo "Usage: bash kernel_module.sh NAME (letters, digits, _ and -, 1 to 64)" >&2
    exit 2
fi
# The kernel names a module with _ wherever its file has -.
name="${1//-/_}"

for mark in "${CONTAINER_MARKS[@]}"; do
    if [[ -e "$mark" ]]; then
        printf '{"read":false,"reason":"container","generated_at":%s}\n' "$now"
        exit 0
    fi
done
if [[ ! -r "$PROC_MODULES" ]]; then
    printf '{"read":false,"reason":"unreadable","generated_at":%s}\n' "$now"
    exit 0
fi

# /proc/modules: name, size, how many hold it, the modules among them ("-" for
# none), state, address. Columns 3 and 4 of the one line are all that is read.
line="$(awk -v n="$name" '$1 == n { print $3, $4; exit }' "$PROC_MODULES" 2>/dev/null)"
loaded=false; count=0; holders=""; more=0; kept=0
if [[ -n "$line" ]]; then
    loaded=true
    read -r count held <<< "$line"
    [[ "$count" =~ ^[0-9]{1,9}$ ]] || count=0
    if [[ "${held:-}" != "-" ]]; then
        for h in ${held//,/ }; do
            name_ok "$h" || continue
            if [[ $kept -lt $MAX_HOLDERS ]]; then
                holders+="${holders:+,}\"${h}\""; kept=$((kept+1))
            else
                more=$((more+1))
            fi
        done
    fi
fi

# modules.builtin and modules.dep name a module by its file, where - and _ both occur.
file_pattern="/${name//_/[_-]}\\.ko(\\.[a-z0-9]+)?"
built_in=false; available=false
grep -q -E "${file_pattern}\$" "${MODULES_DIR}/modules.builtin" 2>/dev/null && built_in=true
grep -q -E "${file_pattern}:" "${MODULES_DIR}/modules.dep" 2>/dev/null && available=true

refused=false
grep -q -x -E "install ${name//_/[_-]} /bin/false" "$RARE_CONF" 2>/dev/null && refused=true

printf '{"read":true,"module":"%s","loaded":%s,"built_in":%s,"available":%s,"holder_count":%d,"holders":[%s],"more":%d,"refused":%s,"generated_at":%s}\n' \
    "$name" "$loaded" "$built_in" "$available" "$count" "$holders" "$more" "$refused" "$now"
