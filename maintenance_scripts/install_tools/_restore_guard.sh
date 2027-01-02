#!/usr/bin/env bash
#
# _restore_guard.sh - what a restore never takes from an archive, and what a
# host that refuses unsigned code refuses to let one bring in at all
# (specs/host_restrictions.md D5). Sourced by restore_project.sh and
# restore_chain.sh, which is what a site copy runs.
#
# Version: 1.5 - data only: what a restore takes when the server keeps its own code (restore_is_copy,
#                restore_data_only_ready), the plugins and themes of a backup that are the owner's own
#                (restore_judge_packages, restore_keep_packages), and the site brought up on the restored
#                database (restore_bring_up)
# Version: 1.4 - where a restore unpacks (restore_stage_dir: a folder only the restore can write to), who fills
#                the web user's folders (restore_as_web: the web user itself), what is taken out of an
#                unpacked archive (restore_guard_strip), and how a folder is replaced (restore_lay_down)
# Version: 1.3 - config/db_admin.php and config/admin_credentials.txt are the machine's: no archive
#                carries them (_backup_root_only_files.sh), so a restore must not delete this machine's
# Version: 1.2 - config/release_trust is the machine's (specs/release_key_rotation.md R1)
# Version: 1.1 - the refusal names the site the backup was taken of, which is this
#                site itself for a restore of its own backup, not only a copy's source
# Version: 1.0
#
# MACHINE_CONFIG_FILES are the config/ files that belong to the MACHINE, not to
# the site a backup was taken of: this machine's database password and secret
# key, its postgres pair and first-login password note (in no archive), its
# identity as a recipient of its own backups, and the files that
# decide what it trusts (whose signatures count, whether the public log is
# required, who owns the code tree, whether it is the publishing box) or that
# its host writes. A restore keeps this machine's copy of each whenever it has
# one; each script says what it does when it has none. On a host that refuses
# unsigned code the archive's copy of a trust file is never used: the host
# converger writes what belongs there.
#
# On such a host a restore also refuses, before anything is written or loaded:
#   - any top-level entry an archive of a site has no reason to carry
#     (RESTORE_ALLOWED_TOP): a vendor/, a deploy/, a public_html_last holds code
#     no signature covers;
#   - any code that is not exactly what we shipped: the staged copy's core,
#     every plugin and every theme, checked by the MACHINE's own verifier
#     (utils/verify_package.php --tree from the live tree, with the live tree's
#     keys) - never by anything inside the archive.
#
# What a restore writes as root, and where. The web user owns the site's data
# folders, and a name in them can become a link between two steps of a restore.
# So root unpacks an archive only in a folder nobody else can write to
# (restore_stage_dir), and copies from there only into folders that are not the
# web user's. The web user's own (RESTORE_WEB_TOP) are filled by the web user
# (restore_as_web), which reaches nothing it could not reach before.
#
# DATA ONLY. A restore over a site brings back the database and the folders in
# RESTORE_DATA_TOP; the code, config/ and the rest of the site root stay as this
# server's own release has them. What the owner changed or had made is in no
# release: those plugins and themes are kept in uploads/restored_packages for
# the owner to answer about (public_html/includes/RestoredPackages.php). The
# backup's code comes along only for --with-code, a rehearsal in a
# --target-dir, and a dormant copy of another server's site (restore_is_copy).
#
# Sourced, never executed:  . "${TOOLS_DIR}/_restore_guard.sh"
# Reads the caller's SUDO ("" or "sudo").

MACHINE_CONFIG_FILES=(
    config/Globalvars_site.php
    config/backup_site_key
    config/release_verify_keys
    config/release_statement_keys
    config/release_trust
    config/transparency_log_keys
    config/release_log_required
    config/release_log_optional
    config/tree_owner
    config/agent_signing_key
    config/release_statement_key
    config/db_admin.php
    config/admin_credentials.txt
    config/disk_allowance
    config/code_check
)

# The two that hold this machine's database password and secret key, or its
# backup identity: never the archive's when this machine has its own, whatever
# the host. Each script handles the case where it has none.
MACHINE_CONFIG_IDENTITY=(config/Globalvars_site.php config/backup_site_key)

RESTORE_ALLOWED_TOP=(public_html maintenance_scripts config uploads static_files storage RELEASE_MANIFEST RELEASE_MANIFEST.sig)

# An upgrade's own trees at the site root: its rollback and failed trees, its
# staging and downloads, and a container's deploy volume that holds them. They
# are the machine's, on every host: no restore takes them (backup_project.sh
# and the chain's data part leave them out; an older archive may still carry
# them).
RESTORE_UPGRADE_TOP=(deploy upgrades upgrade_archives 'public_html_*')
RESTORE_CODE_TOP=(public_html maintenance_scripts RELEASE_MANIFEST RELEASE_MANIFEST.sig)

# The web user's folders at the site root: the data set of fix_permissions.sh.
RESTORE_WEB_TOP=(uploads static_files storage cache logs backups)

# Those of them a restore without code fills. cache/, logs/ and backups/ are in
# no backup we make, and are this server's own.
RESTORE_DATA_TOP=(uploads static_files storage)

_restore_guard_dir="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=_host_restrictions.sh
. "${_restore_guard_dir}/_host_restrictions.sh"

# Can nobody but root and this account put another entry at this path? Every
# folder on the way counts; a sticky one (/var/tmp) lets nobody else rename.
restore_only_ours() {  # DIR
    local at mode owner
    at="$(cd "$1" 2>/dev/null && pwd -P)" || return 1
    while :; do
        read -r owner mode < <(stat -c '%u %a' -- "$at" 2>/dev/null) || return 1
        [[ "$owner" == 0 || "$owner" == "$(id -u)" ]] || return 1
        (( (8#$mode & 8#22) == 0 || (8#$mode & 8#1000) != 0 )) || return 1
        [[ "$at" == / ]] && return 0
        at="$(dirname "$at")"
    done
}

# A new folder (0700) to unpack an archive in, its path on stdout. For root, and
# for an account that becomes root with sudo, in the first of these that only
# they can write to: the site's folder on the data root, a container's deploy
# volume (the container's own disk is small), BESIDE, /var/www/html, /var/tmp.
# An account with no more rights than its own unpacks in BESIDE. SITE may be empty.
# What a restore that was killed left there, a day old or more, goes first.
restore_stage_dir() {  # SITE BESIDE
    local site="$1" beside="$2" at own=()
    if [[ "$(id -u)" != 0 && -z "${SUDO:-}" ]]; then
        mktemp -d "${beside%/}/.restore_XXXXXX"
        return
    fi
    [[ -z "$site" ]] || own=("/srv/joinery/sites/${site}" "/var/www/html/${site}/deploy")
    for at in ${own[@]+"${own[@]}"} "${beside%/}" /var/www/html /var/tmp; do
        case "$at" in */deploy) mountpoint -q "$at" 2>/dev/null || continue ;; esac
        if [[ -n "$at" && -d "$at" && -w "$at" ]] && restore_only_ours "$at"; then
            find "$at" -maxdepth 1 -type d -name '.restore_??????' -user "$(id -un)" -mmin +1440 -exec rm -rf -- {} + 2>/dev/null
            mktemp -d "${at}/.restore_XXXXXX"
            return
        fi
    done
    return 1
}

# Who fills the web user's folders of this site: RESTORE_AS_WEB. Empty for an
# account that restores with its own rights only, on a machine with no web user,
# and where the web user cannot come (then it can put nothing in root's way).
# Non-zero when there is a web user and it cannot be asked.
RESTORE_AS_WEB=()
restore_web_user() {  # SITE_DIR
    local as=() at=() name
    RESTORE_AS_WEB=()
    if [[ "$(id -u)" == 0 ]]; then as=(runuser -u www-data --)
    elif [[ -n "${SUDO:-}" ]]; then as=(sudo -n -u www-data --)
    else return 0; fi
    id -u www-data > /dev/null 2>&1 || return 0
    "${as[@]}" true 3<&- 8>&- 9>&- || return 1
    "${as[@]}" test -x "$1" 3<&- 8>&- 9>&- || return 0
    RESTORE_AS_WEB=("${as[@]}")
    # What another account left in them (a command run by hand, say) the web user
    # could not replace: the live site's permissions are put right first.
    for name in "${RESTORE_WEB_TOP[@]}"; do
        if [[ -d "$1/$name" && ! -L "$1/$name" ]]; then at+=("$1/$name"); fi
    done
    if [[ ${#at[@]} -gt 0 && "${1%/*}" == /var/www/html ]] \
       && [[ -n "$(${SUDO:-} find "${at[@]}" ! -type l ! -user www-data -print -quit 2>/dev/null)" ]]; then
        ${SUDO:-} bash "${_restore_guard_dir}/fix_permissions.sh" "${1##*/}" --production >&2 8>&- \
            || echo "restore: fix_permissions.sh could not put the site's permissions right; the restore goes on" >&2
    fi
    return 0
}

# Run a command as the account restore_web_user() chose, in the current folder.
# It is handed nothing of the restore's: not the descriptor a key is read from
# (3), the runner lock (9) or its pipe (8), and no environment.
restore_as_web() {  # CMD...
    if [[ ${#RESTORE_AS_WEB[@]} -gt 0 ]]; then
        ( umask 007; exec env -i PATH="$PATH" "${RESTORE_AS_WEB[@]}" "$@" ) 3<&- 8>&- 9>&-
    else
        ${SUDO:-} "$@" 3<&- 8>&- 9>&-
    fi
}

# Make the named data folders ready to be filled by restore_as_web: one that is
# missing is made, and each is the web user's.
restore_web_folders() {  # SITE_DIR NAME...
    local site="${1%/}" name at
    shift
    for name in "$@"; do
        at="${site}/${name}"
        if [[ -L "$at" || ( -e "$at" && ! -d "$at" ) ]]; then ${SUDO:-} rm -f -- "$at" || return 1; fi
        [[ -d "$at" ]] || ${SUDO:-} mkdir -m 770 -- "$at" || return 1
        if [[ ${#RESTORE_AS_WEB[@]} -gt 0 ]]; then ${SUDO:-} chown www-data:www-data -- "$at" || return 1; fi
    done
}

# Take out of an unpacked site what no backup of a site has a reason to carry
# and root must not lay down: devices, pipes and sockets anywhere, a link at the
# site root or in config/, and the bits that run a file as its owner. Each entry
# is named on stderr.
restore_guard_strip() {  # STAGED_SITE_ROOT
    local staged="${1%/}" gone name
    gone="$(
        ${SUDO:-} find "$staged" ! -type f ! -type d ! -type l -delete -printf '%P\n' &&
        ${SUDO:-} find "$staged" -mindepth 1 -maxdepth 1 -type l -delete -printf '%P\n' &&
        { ! ${SUDO:-} test -d "$staged/config" || ${SUDO:-} find "$staged/config" -type l -delete -printf 'config/%P\n'; }
    )" || return 1
    [[ -z "$gone" ]] || while IFS= read -r name; do
        printf 'restore: left out %q: a link, a device or a pipe, which no site has a reason to keep there\n' "$name" >&2
    done <<< "$gone"
    ${SUDO:-} find "$staged" \( -type f -o -type d \) -perm /6000 -exec chmod ug-s -- {} +
}

# Put an unpacked entry in a live one's place. A folder's content is brought
# whole beside the old one first, so a disk that fills up stops it with the live
# folder as it was; then the old goes and the new is renamed in. The live folder
# itself stays, since it may be a mount, and so do the entries named after it.
restore_lay_down() {  # STAGED LIVE [KEEP_NAME...]
    local staged="$1" live="$2" incoming="$2/.restore_incoming" keep=() name
    shift 2
    if [[ ! -d "$staged" || -L "$live" || ! -d "$live" ]]; then
        ${SUDO:-} rm -rf -- "$live" || return 1
        ${SUDO:-} mv -fT -- "$staged" "$live"
        return
    fi
    for name in "$@"; do keep+=(! -name "$name"); done
    ${SUDO:-} rm -rf -- "$incoming" && ${SUDO:-} mkdir -m 700 -- "$incoming" || return 1
    if ! ${SUDO:-} find "$staged" -mindepth 1 -maxdepth 1 -exec mv -f -t "$incoming" -- {} +; then
        ${SUDO:-} rm -rf -- "$incoming"
        return 1
    fi
    ${SUDO:-} find "$live" -mindepth 1 -maxdepth 1 ! -name .restore_incoming ${keep[@]+"${keep[@]}"} -exec rm -rf -- {} + || return 1
    ${SUDO:-} find "$incoming" -mindepth 1 -maxdepth 1 -exec mv -f -t "$live" -- {} + || return 1
    ${SUDO:-} rmdir -- "$incoming" || return 1
    ${SUDO:-} chmod --reference="$staged" -- "$live" || return 1
    if [[ "$(id -u)" == 0 || -n "${SUDO:-}" ]]; then ${SUDO:-} chown --reference="$staged" -- "$live" || return 1; fi
}

# Remove an upgrade's own trees from a staged site root, saying which. Exit 1
# if one could not be removed.
restore_guard_drop_upgrade_trees() {  # STAGED_SITE_ROOT
    local staged="${1%/}" pat entry rc=0
    for pat in "${RESTORE_UPGRADE_TOP[@]}"; do
        for entry in "$staged"/$pat; do
            [[ -e "$entry" || -L "$entry" ]] || continue
            if rm -rf "${entry:?}"; then
                echo "restore: not restoring $(basename "$entry"): an upgrade's own tree belongs to the machine" >&2
            else
                rc=1
            fi
        done
    done
    return "$rc"
}

# Is this a machine file only the machine may supply (a trust file, as opposed
# to the identity pair)? Exit 0 for yes.
restore_guard_trust_file() {  # REL
    local f
    for f in "${MACHINE_CONFIG_IDENTITY[@]}"; do [[ "$1" == "$f" ]] && return 1; done
    for f in "${MACHINE_CONFIG_FILES[@]}"; do [[ "$1" == "$f" ]] && return 0; done
    return 1
}

# Does this host refuse unsigned code? Asked of the live tree's reader.
restore_guard_restricted() {  # LIVE_PUBLIC_HTML
    host_restriction_on "$1" unsigned_packages
}

# The checks, against a staged site root, on a restricted host. Prints each
# reason on stderr and returns 1 when the restore must not go ahead. Returns 0
# at once on a host that does not refuse unsigned code.
restore_guard_check() {  # STAGED_SITE_ROOT LIVE_PUBLIC_HTML
    local staged="${1%/}" live="${2%/}" entry name ok has_code=false refused=false out rc
    restore_guard_restricted "$live" || return 0
    [[ -d "$staged" ]] || { echo "restore: nothing staged at ${staged} to check" >&2; return 1; }

    while IFS= read -r -d '' entry; do
        name="$(basename "$entry")"
        ok=false
        for a in "${RESTORE_ALLOWED_TOP[@]}"; do [[ "$name" == "$a" ]] && ok=true; done
        if [[ "$ok" == false ]]; then
            echo "restore: this host runs only signed code, and the archive carries ${name} at the site root, which no signature covers" >&2
            refused=true
        fi
        for a in "${RESTORE_CODE_TOP[@]}"; do [[ "$name" == "$a" ]] && has_code=true; done
    done < <(find "$staged" -mindepth 1 -maxdepth 1 -print0)

    if [[ "$has_code" == true ]]; then
        if [[ ! -f "${live}/utils/verify_package.php" ]] || ! command -v php > /dev/null 2>&1; then
            echo "restore: this host runs only signed code, and there is no verifier at ${live}/utils/verify_package.php to check the archive's code with" >&2
            return 1
        fi
        out="$(php "${live}/utils/verify_package.php" --tree "$staged" 2>&1)"
        rc=$?
        if [[ "$rc" -ne 0 ]]; then
            echo "restore: this host runs only signed code, and the archive's code is not what was shipped:" >&2
            printf '%s\n' "$out" | grep -v '^style theme: ' | sed 's/^/  /' >&2
            refused=true
        fi
    fi

    if [[ "$refused" == true ]]; then
        echo "restore: nothing was restored. Remove what is named above from the site the backup was taken of (or upgrade it to a current release), take a new backup, and restore that." >&2
        return 1
    fi
    return 0
}

# Is this site a dormant copy of another server's, still being made? Root's own
# record says so (_site_state.sh), never the archive. Exit 0 for yes.
restore_is_copy() {  # SITE
    [[ -f "${_restore_guard_dir}/_site_state.sh" ]] || return 1
    # Its folder is root's alone to read.
    [[ "$(${SUDO:-} bash -c '. "$1"; site_state_init "$2" > /dev/null 2>&1 && site_state_read' _ "${_restore_guard_dir}/_site_state.sh" "$1" 2> /dev/null)" == copy ]]
}

# May a restore bring only the data here? There has to be a site to bring it to,
# with a release no older than the one the backup was taken on: the database is
# brought up to the code, never back. Prints why not, and exits 1.
restore_data_only_ready() {  # STAGED_SITE_ROOT SITE_DIR
    local staged="${1%/}" site="${2%/}" need theirs mine
    for need in config/Globalvars_site.php public_html/utils/update_database.php public_html/utils/restored_packages.php; do
        if ! ${SUDO:-} test -f "${site}/${need}"; then
            echo "restore: a restore brings back the data and keeps this server's own code, and there is no current site at ${site} (${need} is missing). Install the site first and restore over it. To take the backup's code as well, run this again with --with-code." >&2
            return 1
        fi
    done
    theirs="$(${SUDO:-} head -c 40 "${staged}/public_html/VERSION" 2>/dev/null | tr -d '[:space:]')"
    mine="$(${SUDO:-} head -c 40 "${site}/public_html/VERSION" 2>/dev/null | tr -d '[:space:]')"
    if [[ "$theirs" =~ ^[0-9]+(\.[0-9]+)+$ && "$mine" =~ ^[0-9]+(\.[0-9]+)+$ && "$theirs" != "$mine" ]] \
       && [[ "$(printf '%s\n%s\n' "$theirs" "$mine" | sort -V | tail -n 1)" == "$theirs" ]]; then
        echo "restore: the backup was taken on Joinery ${theirs} and this server runs ${mine}. Upgrade this site to ${theirs} or later first, then restore." >&2
        return 1
    fi
}

# Which plugins and themes in the unpacked backup are the owner's own, worked out
# by this server's code, which runs nothing of the backup's. Fills RESTORE_KEEP
# (TYPE:NAME, each kept for the owner) and RESTORE_STEP_OUT (those of them whose
# copy on this server makes way). Non-zero when it could not be worked out.
RESTORE_KEEP=()
RESTORE_STEP_OUT=()
restore_judge_packages() {  # STAGED_SITE_ROOT SITE_DIR
    local said do type name
    RESTORE_KEEP=(); RESTORE_STEP_OUT=()
    ${SUDO:-} test -d "${1%/}/public_html" || return 0
    said="$(${SUDO:-} php "${2%/}/public_html/utils/restored_packages.php" --judge "${1%/}/public_html" 3<&- 8>&- 9>&-)" || return 1
    while IFS=$'\t' read -r do type name; do
        case "$do" in
            note) printf 'restore: %s\n' "$type" >&2 ;;
            keep|out)
                [[ "$type" =~ ^(plugin|theme)$ && "$name" =~ ^[A-Za-z][A-Za-z0-9_-]*$ ]] || return 1
                RESTORE_KEEP+=("${type}:${name}")
                [[ "$do" == keep ]] || RESTORE_STEP_OUT+=("${type}:${name}") ;;
            '') ;;
            *) return 1 ;;
        esac
    done <<< "$said"
}

# What an earlier restore kept and nobody has answered about outlives this one: it
# may be the only copy there is, and the backup's uploads replace the folder it is
# in. Both steps are the web user's. The file between them, RESTORE_HELD, is the
# restore's: made in DIR, where the archive is unpacked and only the restore can
# write, and gone only once what is in it is back. Until it is whole it has
# another name (RESTORE_HOLDING), since half of it must never be put back. One
# that a killed restore left there is put back first. What was written is on the
# disk before the other copy of it goes, or a power cut could take both.
RESTORE_HELD=""
RESTORE_HOLDING=""
restore_hold_waiting() {  # SITE_DIR DIR
    local first left name="${2%/}/${1##*/}-kept-by-a-restore"
    for left in "$name"-??????.part "$name"-??????.tar; do
        [[ -f "$left" && ! -L "$left" && -O "$left" ]] || continue
        if [[ "$left" == *.part ]]; then rm -f -- "$left"; continue; fi
        RESTORE_HELD="$left"
        restore_return_waiting "$1" || return 1
    done
    first="$(restore_as_web sh -c 'test ! -d "$1/uploads/restored_packages" || find "$1/uploads/restored_packages" -mindepth 2 -maxdepth 2 -print -quit' _ "$1")" || return 1
    [[ -n "$first" ]] || return 0
    RESTORE_HOLDING="$(mktemp "${name}-XXXXXX.part")" || { RESTORE_HOLDING=""; return 1; }
    restore_as_web sh -c 'cd "$1/uploads/restored_packages" && find . -mindepth 2 -maxdepth 2 -print0 | tar --null -T - -cf -' _ "$1" > "$RESTORE_HOLDING" || return 1
    sync -- "$RESTORE_HOLDING" && mv -fT -- "$RESTORE_HOLDING" "${RESTORE_HOLDING%.part}.tar" || return 1
    RESTORE_HELD="${RESTORE_HOLDING%.part}.tar"; RESTORE_HOLDING=""
    sync -- "${2%/}"
}
restore_return_waiting() {  # SITE_DIR
    local one at="$1/uploads/restored_packages"
    [[ -n "$RESTORE_HELD" ]] || return 0
    tar -tf "$RESTORE_HELD" > /dev/null || return 1
    restore_as_web mkdir -p -- "$at" || return 1
    while IFS= read -r one; do
        [[ "$one" =~ ^(plugin|theme)/[A-Za-z][A-Za-z0-9_-]*$ ]] || continue
        restore_as_web rm -rf -- "${at:?}/${one:?}" "${at:?}/${one:?}.shipped" || return 1
    done < <(tar -tf "$RESTORE_HELD" | cut -d/ -f2,3 | sort -u)
    restore_as_web tar -C "$at" -xf - < "$RESTORE_HELD" && restore_as_web sync -f -- "$at" || return 1
    rm -f -- "$RESTORE_HELD"; RESTORE_HELD=""
}
# On a script's way out, however it ends: what is still held is put back, or the
# file stays and the command that puts it back is said.
restore_release_waiting() {  # SITE_DIR
    local at="$1/uploads/restored_packages"
    [[ -z "$RESTORE_HOLDING" ]] || rm -f -- "$RESTORE_HOLDING"
    restore_return_waiting "$1" && return 0
    echo "restore: the plugins and themes an earlier restore kept are not back in ${at}. They are in ${RESTORE_HELD}. Once the cause above is fixed, run this as root to put them back: tar -tf ${RESTORE_HELD} > /dev/null && runuser -u www-data -- sh -c 'mkdir -p ${at} && tar -C ${at} -xf -' < ${RESTORE_HELD} && rm -f ${RESTORE_HELD}" >&2
}

# Hand those packages over to the web user, who keeps them where nothing runs
# them. The record a fork keeps of itself stays behind: in a backup it is the
# web user's word. The folder's time is when it was kept.
restore_keep_packages() {  # STAGED_SITE_ROOT SITE_DIR
    local one type name from at
    [[ ${#RESTORE_KEEP[@]} -gt 0 ]] || return 0
    restore_web_folders "$2" uploads || return 1
    for one in "${RESTORE_KEEP[@]}"; do
        type="${one%%:*}"; name="${one#*:}"
        from="${1%/}/public_html/plugins"; [[ "$type" == plugin ]] || from="${1%/}/public_html/theme"
        at="uploads/restored_packages/${type}"
        ( set -o pipefail
          cd "$2" && restore_as_web mkdir -p -- "$at" && restore_as_web rm -rf -- "${at:?}/${name:?}" "${at:?}/${name:?}.shipped" \
            && ${SUDO:-} tar -C "$from" --anchored --exclude="${name}/FORK_RECORD" -cf - -- "$name" | restore_as_web tar -C "$at" -xf - \
            && restore_as_web touch -- "${at}/${name}" ) || return 1
        echo "restore: the backup's copy of ${type} ${name} is kept in ${at}, where nothing runs it" >&2
    done
}

# After the database is loaded over this server's own code: the copies that make
# way do, the database is brought up to the code, what the data names and this
# server does not have is fetched from the upgrade source and verified, and what
# waits for the owner is said. Non-zero when the database could not be brought up,
# or a plugin is still on that has no files here: neither the update nor the fetch
# says so itself. Every step can be run again: finish_restore.sh does them all.
restore_bring_up() {  # SITE SITE_DIR
    local html="${2%/}/public_html" site_php=(env HOME=/var/www LANG=C.UTF-8 php) rc=0
    [[ ${#RESTORE_AS_WEB[@]} -gt 0 ]] || restore_web_user "$2" || { echo "restore: the web user (www-data) cannot be asked to run anything here" >&2; return 1; }
    if [[ ${#RESTORE_STEP_OUT[@]} -gt 0 ]]; then
        ${SUDO:-} php "${html}/utils/restored_packages.php" --step-out "${RESTORE_STEP_OUT[@]}" 3<&- 8>&- 9>&- >&2 || true
    fi
    (
        cd "$html" || exit 1
        restore_as_web "${site_php[@]}" utils/update_database.php --upgrade >&2 || exit 1
        restore_as_web "${site_php[@]}" utils/restored_packages.php --hold >&2 || exit 1
        ${SUDO:-} env SITENAME="$1" bash "${_restore_guard_dir}/_reconcile_upgradable_assets.sh" 3<&- 8>&- 9>&- >&2
        restore_as_web "${site_php[@]}" utils/restored_packages.php --say >&2
    ) || rc=1
    [[ "$rc" == 0 ]] || echo "restore: the database is loaded and the site is not brought up on it. Once the cause above is fixed, run this to finish: bash ${2%/}/maintenance_scripts/sysadmin_tools/finish_restore.sh $1 ${RESTORE_STEP_OUT[*]-}" >&2
    return "$rc"
}
