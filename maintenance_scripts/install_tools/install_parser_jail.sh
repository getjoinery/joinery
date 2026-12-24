#!/usr/bin/env bash
#
# install_parser_jail.sh - install or converge the parser jail's launcher on
# this machine (specs/parser_jail.md, docs/document_text.md).
#
# Version: 2.7 - ships launcher 2.3.1: a folder removed while a grant lists it refuses no run
# Version: 2.6 - ships launcher 2.3.0 (JOINERY_JAIL_FEATURES=...,socket) and its daemon
#              (joinery-jail-daemon.service): a caller that may not gain privileges, which is a PHP
#              service under "no new privileges", reaches the launcher through the daemon's socket
#              (specs/php_service_sandbox.md Piece 2); one run through that entrance is the proof
# Version: 2.5 - a launcher that cannot run here says so with the launcher's own reason and what follows
#              from it (uploads saved and not processed); the reason was thrown away and the warning
#              read as a wrong uid
# Version: 2.4 - ships launcher 2.2.0 (--stdin-file, JOINERY_JAIL_FEATURES=watch-fd,stdin-file): a program
#              that reads a file and not its standard input gets the caller's bytes as a file in the
#              run's own folder; where the distribution confines qpdf with AppArmor (Ubuntu), a local
#              addition to that profile lets it read that one file
# Version: 2.3 - ships launcher 2.1.0 (--watch-fd, JOINERY_JAIL_FEATURES=watch-fd): core ends a sandboxed
#              plugin's run by closing a pipe, since it cannot signal the supervisor (reviewer2 E2)
# Version: 2.2 - the read probe opens the file (head -c 0) instead of test -r, which on Ubuntu
#              26.04 ignores ACLs: a granted 770 tree read as ungranted and the launcher was
#              never installed; acl is installed for the plugin users' grant too
# Version: 2.1 - the plugin uid mark and the gone records live on the site's state volume in a
#              container, so a container rebuild keeps them
# Version: 2.0 - the allowlist fence (specs/sandboxed_php_plugins.md WP1): no util-linux
#              prlimit (the launcher sets the address-space cap itself); one Unix user per
#              sandboxed PHP plugin, jpx-NAME, created with the next uid above a root-owned
#              high-water mark and removed when no site on this machine has the plugin
# Version: 1.3 - the grant on cache/ is the directory and its default ACL alone, no recursive walk of the
#                web user's tree as root (specs/shell_command_audit.md D3)
# Version: 1.2 - the grant on public_html and vendor states group r-x, mask and defaults, so it can
#              never leave the executable set group-writable; a wider grant made earlier is narrowed.
# Version: 1.1 - checks for util-linux prlimit, which the launcher uses to apply
#              the address-space cap as the last hop before the command.
#          1.0
#
# What it leaves behind, every time it runs:
#   - a system user `joinery-jail` with no shell, no home and no groups;
#   - /usr/local/sbin/joinery-jail, mode 4755 root:root, byte-identical to the
#     prebuilt joinery_jail/bin/joinery-jail-<uname -m> shipped beside this
#     script (nothing is ever compiled on a node);
#   - read access for that user to the code tree, the vendor directory and the
#     cache — as an ACL, and only where the user cannot already read them (a
#     container's 755/644 tree needs none). The config directory, uploads and
#     everything else stay exactly as unreadable as they were;
#   - where the distribution ships an AppArmor profile for qpdf (Ubuntu), a
#     marked block in /etc/apparmor.d/local/qpdf letting it read the input
#     file the launcher stages in a run's own folder, and nothing else.
#
# Runs at the platform's root moments — container start, site build, node
# upgrade, the Run Plugin Installers action — through _plugin_installers_start.sh,
# and by hand on a box those never reached:
#
#     sudo bash /var/www/html/SITE/maintenance_scripts/install_tools/install_parser_jail.sh
#
# Contract (docs/plugin_developer_guide.md): idempotent, root, non-interactive,
# exit 0 when not applicable. When the read grant cannot be made, the launcher
# is NOT installed: DocumentText keeps its advisory fallback (parsing as the web
# user, reported in VaultHealth and the admin notice) rather than gaining a jail
# whose every extraction fails.
#
# Usage:  install_parser_jail.sh [SITENAME] [SITE_ROOT]

set -u

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
JAIL_USER="joinery-jail"
DEST="/usr/local/sbin/joinery-jail"

# The site is where this copy of the script ships, unless the caller says
# otherwise (install.sh runs from the source tree it is installing FROM).
SITE_ROOT="${2:-}"
if [[ -z "${SITE_ROOT}" ]]; then
    SITENAME="${1:-}"
    if [[ -n "${SITENAME}" && -d "/var/www/html/${SITENAME}" ]]; then
        SITE_ROOT="/var/www/html/${SITENAME}"
    else
        SITE_ROOT="$(cd "${SCRIPT_DIR}/../.." && pwd)"
    fi
fi

if [[ "$(id -u)" != "0" ]]; then
    echo "parser jail: not root - skipping (run: sudo bash ${SCRIPT_DIR}/install_parser_jail.sh)"
    exit 0
fi

MACHINE="$(uname -m)"
SRC="${SCRIPT_DIR}/joinery_jail/bin/joinery-jail-${MACHINE}"
if [[ ! -f "${SRC}" ]]; then
    echo "parser jail: no prebuilt launcher for ${MACHINE} at ${SRC} - skipping" >&2
    exit 0
fi
if ! head -c 4 "${SRC}" | grep -q 'ELF'; then
    echo "parser jail: ${SRC} is not an executable - skipping" >&2
    exit 0
fi

# --- 1. the user -------------------------------------------------------------
if ! id -u "${JAIL_USER}" >/dev/null 2>&1; then
    if useradd --system --no-create-home --home-dir /nonexistent \
            --shell /usr/sbin/nologin --user-group "${JAIL_USER}" 2>/dev/null; then
        echo "parser jail: created user ${JAIL_USER}"
    else
        echo "parser jail: WARNING - could not create user ${JAIL_USER} - not installed" >&2
        exit 0
    fi
fi

# --- 2. read access to the tree ---------------------------------------------
# Only what the extraction subprocess needs: the code, the vendor directory,
# and the class-map cache. Granted as an ACL, and only when the probe says the
# user cannot already read it — a container's tree is world-readable and needs
# nothing; a node's 770 tree needs the grant, re-checked at every root moment
# because an upgrade swaps a fresh public_html into place.
# An open, not test -r: Ubuntu 26.04's test (the Rust coreutils) answers -r
# from the mode bits and ignores the ACL this script grants, so a granted
# tree read as ungranted and the launcher was never installed.
user_can_read() {
    runuser -u "$1" -- /usr/bin/head -c 0 -- "$2" >/dev/null 2>&1
}
can_read() {
    user_can_read "${JAIL_USER}" "$1"
}

PUBLIC_HTML="${SITE_ROOT}/public_html"

# The ACL that grants the jail read access to one directory. public_html and
# vendor are the executable set, 755/644 and writable by their owner alone
# (fix_permissions.sh), so their grant states the group, the mask and the
# defaults outright: setfacl otherwise recalculates the mask from the group
# entry, and a tree that was 770 when the grant landed came out group-writable
# (775), the state read_only_tree exists to refuse. cache is data, the web
# user's 0770, and keeps the ordinary grant.
# An optional second argument names who the grant is for (default the jail
# user): "g:joinery-jpx" for the plugin users' shared group.
jail_acl() {
    local who="${2:-u:${JAIL_USER}}"
    local acl="${who}:rX,d:${who}:rX"
    [[ "$1" == "cache" ]] || acl="${acl},g::rX,m::rX,d:g::rX,d:m::rX,d:o::rX"
    printf '%s' "${acl}"
}

# A grant made before jail_acl, on a tree that was 770 at the time, left the
# executable set's mask or defaults group-writable. Put them right wherever
# they are, whether or not a grant is needed now.
for d in public_html vendor; do
    [[ -d "${SITE_ROOT}/${d}" ]] && command -v getfacl >/dev/null 2>&1 || continue
    if getfacl -p "${SITE_ROOT}/${d}" 2>/dev/null | grep -q -E '^(mask|default:group|default:mask)::rw'; then
        setfacl -R -m "$(jail_acl "${d}")" "${SITE_ROOT}/${d}" 2>/dev/null \
            && echo "parser jail: closed group write the jail grant had opened on ${SITE_ROOT}/${d}" \
            || echo "parser jail: WARNING - could not close group write on ${SITE_ROOT}/${d}" >&2
    fi
done
PROBE_CODE="${PUBLIC_HTML}/utils/extract_document_text.php"
if [[ ! -f "${PROBE_CODE}" ]]; then
    echo "parser jail: ${PROBE_CODE} not found under ${SITE_ROOT} - skipping" >&2
    exit 0
fi

grant_needed=0
for probe in "${PROBE_CODE}" "${SITE_ROOT}/vendor/autoload.php"; do
    [[ -e "${probe}" ]] || continue
    can_read "${probe}" || grant_needed=1
done

if [[ "${grant_needed}" == "1" ]]; then
    if ! command -v setfacl >/dev/null 2>&1; then
        echo "parser jail: installing acl for setfacl"
        (apt-get update -qq >/dev/null 2>&1 || true; apt-get install -y acl >/dev/null 2>&1) || true
    fi
    if ! command -v setfacl >/dev/null 2>&1; then
        echo "parser jail: WARNING - setfacl unavailable and the tree is not readable by ${JAIL_USER}; launcher NOT installed" >&2
        exit 0
    fi
    # Traverse the site root, read the three directories (and, by default ACL,
    # whatever an upgrade adds to them later).
    setfacl -m "u:${JAIL_USER}:x" "${SITE_ROOT}" 2>/dev/null || true
    for d in public_html vendor; do
        [[ -d "${SITE_ROOT}/${d}" ]] || continue
        setfacl -R -m "$(jail_acl "${d}")" "${SITE_ROOT}/${d}" 2>/dev/null \
            || echo "parser jail: WARNING - setfacl failed on ${SITE_ROOT}/${d}" >&2
    done
    # cache/ is the web user's: a recursive walk there as root would follow an
    # entry swapped for a link between the walk and the call. The directory
    # alone gets the grant and the default, so what the pool writes there later
    # (the class map, rewritten through a temp file and a rename, so it inherits
    # the default) is readable; nothing already inside is touched, not even by
    # name: setfacl follows a link argument, and a name in the web user's
    # directory can be a link by the time it is reached
    # (specs/shell_command_audit.md D3, reviewer1 B9).
    if [[ -d "${SITE_ROOT}/cache" && ! -L "${SITE_ROOT}/cache" ]]; then
        setfacl -m "$(jail_acl cache)" "${SITE_ROOT}/cache" 2>/dev/null \
            || echo "parser jail: WARNING - setfacl failed on ${SITE_ROOT}/cache" >&2
    fi
    echo "parser jail: granted ${JAIL_USER} read access under ${SITE_ROOT}"
    for probe in "${PROBE_CODE}" "${SITE_ROOT}/vendor/autoload.php"; do
        [[ -e "${probe}" ]] || continue
        if ! can_read "${probe}"; then
            echo "parser jail: WARNING - ${JAIL_USER} still cannot read ${probe}; launcher NOT installed" >&2
            exit 0
        fi
    done
fi

# --- 3. the launcher ---------------------------------------------------------
LAUNCHER_CHANGED=0
if [[ -f "${DEST}" ]] && cmp -s "${SRC}" "${DEST}"; then
    # Same bytes; make sure the mode is what a jail needs and nothing more.
    chown root:root "${DEST}"
    chmod 4755 "${DEST}"
    echo "parser jail: ${DEST} already current"
else
    if install -o root -g root -m 4755 "${SRC}" "${DEST}.tmp" && mv -f "${DEST}.tmp" "${DEST}"; then
        LAUNCHER_CHANGED=1
        echo "parser jail: installed ${DEST}"
    else
        rm -f "${DEST}.tmp"
        echo "parser jail: WARNING - could not install ${DEST}" >&2
        exit 0
    fi
fi

# --- 4. one run through the fence ---------------------------------------------
# A launcher that refuses says why on its last line (a kernel below its Landlock
# floor: "Landlock ABI 4 on this kernel; the fence needs 6 or later"). That
# line is the whole diagnosis, so it is printed, and the consequence with it:
# the launcher is installed, so the site parses through it, and every parse
# fails. install.sh refuses such a kernel up front; this is what an upgrade on
# a machine already installed says.
want="$(id -u "${JAIL_USER}")"
proof="$("${DEST}" --timeout=5 -- /usr/bin/id -u 2>&1 </dev/null || true)"
got="$(printf '%s\n' "${proof}" | grep -v '^[[:space:]]*$' | tail -n 1)"
if [[ "${got}" == "${want}" ]]; then
    echo "parser jail: ok - commands run as ${JAIL_USER} (uid ${want})"
elif [[ "${got}" =~ ^[0-9]+$ ]]; then
    echo "parser jail: WARNING - a jailed command reported uid '${got}', expected ${want}" >&2
else
    echo "parser jail: WARNING - the launcher cannot run here: ${got:-it gave no reason}" >&2
    echo "parser jail: WARNING - uploaded files will be saved and not processed (no image sizes, no file-type check, no document text, no PDF)" >&2
    if [[ "${got}" == *Landlock* ]]; then
        echo "parser jail: WARNING - the kernel must be Linux 6.12 or later; in a container that is the host's kernel" >&2
    fi
fi

# --- 4a. the launcher's daemon ------------------------------------------------
# The setuid bit does nothing for a caller the kernel forbids new privileges:
# a PHP service fenced with NoNewPrivileges. Such a caller's launcher hands
# the run to a root daemon over /run/joinery-jail/launch.sock, which checks
# who connected and starts one launcher per run. The daemon is that same
# binary; this is its one unit. Kept running on every systemd host, fenced PHP
# or not: an idle daemon costs nothing, and the socket is then already there
# on the day the fence goes on.
#
# A site container has no systemd and no fenced PHP; nothing is installed.
DAEMON_UNIT="/etc/systemd/system/joinery-jail-daemon.service"
WEB_USER="www-data"
if command -v systemctl >/dev/null 2>&1 && [[ -d /run/systemd/system ]] \
        && id -u "${WEB_USER}" >/dev/null 2>&1 \
        && grep -aq 'JOINERY_JAIL_FEATURES=[a-z,-]*socket' "${DEST}" 2>/dev/null; then
    unit_body="$(cat <<UNIT
# Written by install_parser_jail.sh; a change here is undone at the next run.
[Unit]
Description=Joinery jail launcher daemon (runs the jail for callers that may not gain privileges)

[Service]
ExecStart=${DEST} --daemon --peer=${WEB_USER}
ExecReload=/bin/kill -HUP \$MAINPID
Restart=always
RestartSec=1

[Install]
WantedBy=multi-user.target
UNIT
)"
    unit_changed=0
    if [[ ! -f "${DAEMON_UNIT}" ]] || [[ "$(cat "${DAEMON_UNIT}" 2>/dev/null)" != "${unit_body}" ]]; then
        if printf '%s\n' "${unit_body}" > "${DAEMON_UNIT}.joinery-new" \
                && chown root:root "${DAEMON_UNIT}.joinery-new" && chmod 644 "${DAEMON_UNIT}.joinery-new" \
                && mv -f "${DAEMON_UNIT}.joinery-new" "${DAEMON_UNIT}"; then
            unit_changed=1
            systemctl daemon-reload >/dev/null 2>&1 || true
        else
            rm -f "${DAEMON_UNIT}.joinery-new"
            echo "parser jail: WARNING - could not write ${DAEMON_UNIT}" >&2
        fi
    fi
    if [[ -f "${DAEMON_UNIT}" ]]; then
        systemctl enable joinery-jail-daemon.service >/dev/null 2>&1 || true
        # A new launcher or unit takes effect at a restart; runs under way
        # end with it, and their callers read that as a run that failed.
        if [[ "${LAUNCHER_CHANGED}" == "1" || "${unit_changed}" == "1" ]] \
                || ! systemctl is-active --quiet joinery-jail-daemon.service; then
            systemctl restart joinery-jail-daemon.service >/dev/null 2>&1 || true
        else
            # The PHP pools may have changed: the daemon sizes itself from them.
            systemctl reload joinery-jail-daemon.service >/dev/null 2>&1 || true
        fi
        # One run as the web user with new privileges forbidden: the entrance
        # a fenced PHP service uses.
        via=""
        if command -v setpriv >/dev/null 2>&1; then
            # The run itself is tried again for two seconds: a daemon just
            # started may not be listening yet, and a socket file left by one
            # that was killed says nothing about the new one.
            for _ in 1 2 3 4 5 6 7 8 9 10; do
                via="$(setpriv --reuid="${WEB_USER}" --regid="${WEB_USER}" --clear-groups --no-new-privs \
                    "${DEST}" --timeout=5 -- /usr/bin/id -u 2>&1 </dev/null | grep -v '^[[:space:]]*$' | tail -n 1)" || true
                [[ "${via}" == "${want}" ]] && break
                sleep 0.2
            done
        fi
        if [[ "${via}" == "${want}" ]]; then
            echo "parser jail: ok - the daemon runs commands for a caller that may not gain privileges"
        elif [[ "${got}" == "${want}" ]]; then
            # Only worth a warning where the direct entrance works: otherwise
            # the reason is the one already printed above.
            echo "parser jail: WARNING - the launcher's daemon did not run a command: ${via:-no answer}" >&2
        fi
    fi
fi

# --- 4b. qpdf may read the input the launcher stages for it -------------------
# PdfWriter runs qpdf under the launcher with --stdin-file: the PDF is a file
# named `input` in the run's own folder (/dev/shm/joinery-jail-run.<hex>).
# Ubuntu's qpdf package ships an AppArmor profile that lets qpdf read *.pdf in
# a home directory, /tmp and a few other places and nothing in /dev/shm, and
# the profile applies inside the fence too, so qpdf is refused its own input
# (specs/pdf_writer.md B15). The profile includes local/qpdf for exactly this;
# the block below adds the one file, owned by whoever runs qpdf.
#
# Applies where the profile is loaded for this machine's processes. A site
# container runs under the container runtime's own profile and never enters
# this one, and cannot load one either: nothing is reloaded there.
AA_PROFILE="/etc/apparmor.d/qpdf"
AA_LOCAL="/etc/apparmor.d/local/qpdf"
AA_BEGIN="# joinery-jail begin (install_parser_jail.sh writes this block; edit outside it)"
AA_END="# joinery-jail end"
AA_RULE="owner /dev/shm/joinery-jail-run.*/input r,"
if [[ -f "${AA_PROFILE}" && -d /etc/apparmor.d/local && ! -L "${AA_LOCAL}" ]] \
        && grep -q 'local/qpdf' "${AA_PROFILE}" 2>/dev/null; then
    aa_block="$(printf '%s\n%s\n%s' "${AA_BEGIN}" "${AA_RULE}" "${AA_END}")"
    aa_begins=0; aa_ends=0
    if [[ -f "${AA_LOCAL}" ]]; then
        aa_begins="$(grep -c '^# joinery-jail begin' "${AA_LOCAL}" 2>/dev/null)" || true
        aa_ends="$(grep -c '^# joinery-jail end' "${AA_LOCAL}" 2>/dev/null)" || true
    fi
    if [[ "${aa_begins}" == "0" && "${aa_ends}" == "0" ]]; then
        aa_have=""
        aa_rest=""
        [[ -f "${AA_LOCAL}" ]] && aa_rest="$(cat "${AA_LOCAL}")"
        aa_ours=1
    elif [[ "${aa_begins}" == "1" && "${aa_ends}" == "1" ]]; then
        aa_have="$(sed -n '/^# joinery-jail begin/,/^# joinery-jail end/p' "${AA_LOCAL}")"
        aa_rest="$(sed '/^# joinery-jail begin/,/^# joinery-jail end/d' "${AA_LOCAL}")"
        aa_ours=1
    else
        # A begin without its end (or two of either): a range delete would
        # take an operator's lines with it. The file is left as it is.
        aa_ours=0
        echo "parser jail: WARNING - ${AA_LOCAL} has an incomplete joinery-jail block; fix or remove the block by hand" >&2
    fi
    if [[ "${aa_ours}" == "1" && "${aa_have}" != "${aa_block}" ]]; then
        # Whatever else an operator put in the file stays; only the block is ours.
        if { [[ -z "${aa_rest}" ]] || printf '%s\n' "${aa_rest}"; printf '%s\n' "${aa_block}"; } > "${AA_LOCAL}.joinery-new" \
                && chown root:root "${AA_LOCAL}.joinery-new" && chmod 644 "${AA_LOCAL}.joinery-new" \
                && mv -f "${AA_LOCAL}.joinery-new" "${AA_LOCAL}"; then
            echo "parser jail: qpdf's AppArmor profile lets it read a run's input file (${AA_LOCAL})"
        else
            rm -f "${AA_LOCAL}.joinery-new"
            echo "parser jail: WARNING - could not write ${AA_LOCAL}; qpdf will be refused its input" >&2
        fi
    fi
    # Reload only where the profile is in force for this machine.
    if command -v apparmor_parser >/dev/null 2>&1 \
            && grep -q '^qpdf (' /sys/kernel/security/apparmor/profiles 2>/dev/null; then
        apparmor_parser -r "${AA_PROFILE}" >/dev/null 2>&1 \
            || echo "parser jail: WARNING - could not reload ${AA_PROFILE}; qpdf will be refused its input until it is" >&2
    fi
fi

# --- 5. one user per sandboxed PHP plugin ------------------------------------
# specs/sandboxed_php_plugins.md design 2. A plugin runs as jpx-NAME, which
# owns no file anywhere: the Unix permission is the only guard for what
# Landlock does not cover (a mode or a time on a file the user owns), and
# only an owner of nothing keeps that set empty. The users share one primary
# group, joinery-jpx, which owns nothing either and is what the tree's read
# grant names on a box whose tree is not world-readable.
#
# A uid is never reused: a removed user's IPC objects or files would belong to
# the next plugin, and useradd hands out a freed uid. The next uid is the one
# above a high-water mark kept by root outside every site tree.
JPX_GROUP="joinery-jpx"
# The mark must outlive the machine's /etc/passwd. In a site container that
# file is in the writable layer a rebuild replaces, and so is /var/lib; the
# site's state volume (/var/lib/joinery/sites, root's own, mounted) is kept.
# The users are made again at the next start, above the kept mark: they own
# nothing, so a new uid costs nothing, and no uid is ever handed out twice.
JPX_LEGACY_STATE_DIR="/var/lib/joinery-jail"
if [[ -d /var/lib/joinery/sites && ! -L /var/lib/joinery/sites ]] && mountpoint -q /var/lib/joinery/sites 2>/dev/null; then
    JPX_STATE_DIR="/var/lib/joinery/sites/.joinery-jail"
else
    JPX_STATE_DIR="${JPX_LEGACY_STATE_DIR}"
fi
JPX_MARK="${JPX_STATE_DIR}/jpx_uid_mark"
JPX_UID_BASE=50000
JPX_UID_MAX=59999
# Folders are the web user's to make, and the mark only rises, so a web user
# making and removing folders could spend the range for good (reviewer2 D9).
# New users are rationed per run and in total, and a user outlives its folder
# by a week, so a folder that comes back gets its old uid.
JPX_GONE_DIR="${JPX_STATE_DIR}/gone"
JPX_MAX_NEW_PER_RUN=20
JPX_MAX_USERS=200
JPX_KEEP_GONE_SECONDS=$((7 * 24 * 3600))

# The folder name is the manifest name pattern (SandboxManifest::NAME_PATTERN)
# and the folder holds exactly manifest.json (a file) and src/ (a directory),
# neither a link (SandboxPlugins::namesAreSandboxed). Checked here, as root,
# because the tree is the web user's.
jpx_plugin_dir() {
    local d="$1" name
    name="$(basename "$d")"
    [[ ${#name} -ge 2 && ${#name} -le 20 && "${name}" =~ ^[a-z][a-z0-9]*(_[a-z0-9]+)*$ ]] || return 1
    [[ -d "$d" && ! -L "$d" ]] || return 1
    [[ "$(ls -A "$d" 2>/dev/null | LC_ALL=C sort | tr '\n' '/')" == "manifest.json/src/" ]] || return 1
    [[ -f "$d/manifest.json" && ! -L "$d/manifest.json" && -d "$d/src" && ! -L "$d/src" ]] || return 1
    return 0
}

converge_plugin_users() {
    # Every site on this machine, so one site's run never removes a user
    # another site still needs.
    # want: a sandboxed plugin folder in that shape, which gets a user.
    # present: any real folder of that name, which keeps one (a stray file
    # in it is not the plugin leaving).
    local -A want=() present=()
    local d name
    for d in "${PUBLIC_HTML}/plugins"/* /var/www/html/*/public_html/plugins/*; do
        name="$(basename "$d")"
        [[ -d "$d" && ! -L "$d" ]] && present["jpx-${name}"]=1
        jpx_plugin_dir "$d" && want["jpx-${name}"]=1
    done

    if [[ ${#want[@]} -gt 0 ]] && ! getent group "${JPX_GROUP}" >/dev/null 2>&1; then
        groupadd --system "${JPX_GROUP}" 2>/dev/null \
            || { echo "parser jail: WARNING - could not create group ${JPX_GROUP}; no plugin users" >&2; return; }
    fi
    if [[ -L "${JPX_STATE_DIR}" ]]; then
        echo "parser jail: WARNING - ${JPX_STATE_DIR} is a link; no plugin users" >&2
        return
    fi
    install -d -o root -g root -m 0700 "${JPX_STATE_DIR}" "${JPX_GONE_DIR}"

    local mark uid legacy
    mark="$(cat "${JPX_MARK}" 2>/dev/null || true)"
    [[ "${mark}" =~ ^[0-9]+$ ]] || mark=$((JPX_UID_BASE - 1))
    # A mark kept before the state volume was used carries over.
    if [[ "${JPX_STATE_DIR}" != "${JPX_LEGACY_STATE_DIR}" ]]; then
        legacy="$(cat "${JPX_LEGACY_STATE_DIR}/jpx_uid_mark" 2>/dev/null || true)"
        [[ "${legacy}" =~ ^[0-9]+$ ]] && (( legacy > mark )) && mark="${legacy}"
    fi
    # Never below a plugin user that exists already (a mark lost with its disk).
    while IFS=: read -r _ _ uid _; do
        [[ "${uid}" =~ ^[0-9]+$ ]] && (( uid > mark )) && mark="${uid}"
    done < <(getent passwd | awk -F: '$1 ~ /^jpx-/')
    # Kept every run, not only when a user is made: a mark that moved, or
    # fell behind the users that exist, must be on disk before the next
    # rebuild takes /etc/passwd and the old location with it.
    if [[ "$(cat "${JPX_MARK}" 2>/dev/null || true)" != "${mark}" ]] && (( mark >= JPX_UID_BASE )); then
        printf '%s\n' "${mark}" > "${JPX_MARK}.tmp" && mv -f "${JPX_MARK}.tmp" "${JPX_MARK}"
    fi

    local u next made=0 total
    total="$(getent passwd | grep -c '^jpx-' || true)"
    for u in "${!want[@]}"; do
        id -u "$u" >/dev/null 2>&1 && continue
        if (( made >= JPX_MAX_NEW_PER_RUN || total >= JPX_MAX_USERS )); then
            echo "parser jail: WARNING - plugin user limit reached (${JPX_MAX_NEW_PER_RUN} per run, ${JPX_MAX_USERS} in all); ${u} waits" >&2
            continue
        fi
        next=$((mark + 1))
        while getent passwd "${next}" >/dev/null 2>&1; do next=$((next + 1)); done
        if (( next > JPX_UID_MAX )); then
            echo "parser jail: WARNING - no plugin uid left below ${JPX_UID_MAX}; ${u} not created" >&2
            continue
        fi
        # Written before the user exists: a crash between the two wastes a
        # uid, never reuses one.
        printf '%s\n' "${next}" > "${JPX_MARK}.tmp" && mv -f "${JPX_MARK}.tmp" "${JPX_MARK}"
        mark="${next}"
        if useradd --system --no-create-home --home-dir /nonexistent --shell /usr/sbin/nologin \
                --uid "${next}" --gid "${JPX_GROUP}" "$u" 2>/dev/null; then
            echo "parser jail: created plugin user ${u} (uid ${next})"
            made=$((made + 1)); total=$((total + 1))
        else
            echo "parser jail: WARNING - could not create plugin user ${u}" >&2
        fi
    done

    # A plugin whose folder has been gone from every site for a week loses its
    # user. userdel refuses while a run of it is still going; the next root
    # moment finishes the job.
    local now first gone
    now="$(date +%s)"
    while IFS=: read -r u _; do
        [[ "$u" =~ ^jpx-[a-z0-9_]+$ ]] || continue
        gone="${JPX_GONE_DIR}/${u}"
        if [[ -n "${present[$u]:-}" ]]; then
            rm -f "${gone}"
            continue
        fi
        first="$(cat "${gone}" 2>/dev/null || true)"
        if [[ ! "${first}" =~ ^[0-9]+$ ]]; then
            printf '%s\n' "${now}" > "${gone}"
            continue
        fi
        (( now - first >= JPX_KEEP_GONE_SECONDS )) || continue
        userdel "$u" 2>/dev/null && rm -f "${gone}" \
            && echo "parser jail: removed plugin user ${u} (its plugin has been gone a week)"
    done < <(getent passwd)

    # The tree's read grant for plugin users, where the tree is not already
    # world-readable (a node's 770 tree): the same grant the jail user has.
    local probe_user=""
    for u in "${!want[@]}"; do id -u "$u" >/dev/null 2>&1 && { probe_user="$u"; break; }; done
    if [[ -n "${probe_user}" ]] && ! user_can_read "${probe_user}" "${PROBE_CODE}"; then
        if ! command -v setfacl >/dev/null 2>&1; then
            echo "parser jail: installing acl for setfacl (plugin users)"
            (apt-get update -qq >/dev/null 2>&1 || true; apt-get install -y acl >/dev/null 2>&1) || true
        fi
        if command -v setfacl >/dev/null 2>&1; then
            # A recursive walk as root is safe here, as it is for the jail
            # user's grant above, only because public_html is the executable
            # set: 755/644 and writable by its owner alone, never by the web
            # user (specs/implemented/read_only_tree.md; fix_permissions.sh).
            # cache/, which the web user writes, never gets this walk.
            setfacl -m "g:${JPX_GROUP}:x" "${SITE_ROOT}" 2>/dev/null || true
            setfacl -R -m "$(jail_acl public_html "g:${JPX_GROUP}")" "${PUBLIC_HTML}" 2>/dev/null \
                && echo "parser jail: granted ${JPX_GROUP} read access to ${PUBLIC_HTML}" \
                || echo "parser jail: WARNING - setfacl failed on ${PUBLIC_HTML} for ${JPX_GROUP}" >&2
        else
            echo "parser jail: WARNING - plugin users cannot read ${PUBLIC_HTML} and setfacl is missing" >&2
        fi
    fi
}
converge_plugin_users

exit 0
