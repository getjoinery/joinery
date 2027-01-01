#!/usr/bin/env bash
# install_office_editor.sh - host installer for the office_editor plugin.
# Version: 0.3.1 - /cool also admits media, a video or sound in a slide, where the editor is 26.04.6.3 or newer: the
#                page was refused it (403) and said the document holds unsupported media. What /cool refuses is no
#                longer written to the error log, where five in ten minutes had fail2ban lock the member out of the site
# Version: 0.3.0 - a newer version of the editor is taken once a day, while it is stopped, if its packaged
#                configuration is one this installer understands; it was never updated after its first install
# Version: 0.2.3 - the errors of the site's own address for the editor are written by a process that is the web user,
#                as the site vhost's are: Apache opened logs/error.log as root in the web user's folder
# Version: 0.2.2 - a yes or no is asked with nothing piped into grep -q: under pipefail that now and then read as no
# Version: 0.2.1 - the editor stopped at the end of a first install is not left marked failed
# Version: 0.2.0 - no sudo rule. The site starts the editor by writing a file a path unit of root's watches
#                (joinery-office-editor-start.path); switching it off is asked for through root's request
#                queue. The service makes its own busy mark as it starts.
# Version: 0.1.6 - the package signing key is checked against a pinned fingerprint, downloaded or already
#                in place, and a different one is refused (specs/no_plugin_root.md B2)
# Version: 0.1.5 - paste works again: the clipboard's GET ends its query with
#                &MimeType=text/html,text/plain;charset=utf-8, whose two '/' the
#                0.1.4 allow list refused (403). That exact ending is admitted;
#                no other '/' in a query is.
# Version: 0.1.4 - /cool is proxied with nocanon, so the document address in its path
#                reaches the editor as the browser sent it (inserting a picture
#                failed: Apache refused or re-encoded the %2F in it; the site's
#                vhost keeps %2F, default_virtualhost.conf 2.11). /cool admits only
#                the four request forms the editor's page sends, checked on the
#                request line as sent; the deny list it held could be passed with
#                a dot segment (/cool/getMetrics/../x) or a 0x hex-encoded path.
#                The query carries no '/' but a trailing /ws (the editor splits it
#                into path segments too).
# Version: 0.1.3 - a refusal exits 78, so the runner records it as refused with its reason, not as ok
# Version: 0.1.2 - the web user may also run office-editor-ctl off and remove (the
#                plugin's deactivate and uninstall hooks). Every setting is written
#                into the editor's configuration file: editor 26.04.5.2 ignores
#                some command-line overrides (the WOPI host, the spare count, the
#                log level), which left it refusing the site.
# Version: 0.1.1 - stops the editor the package starts on a fresh install; a container
#                site's refusal is recorded for the Plugins page like any other.
# Version: 0.1.0 - first version (specs/cloud_drive_office_suite.md § 3).
#
# Puts the document editor on this server, stopped: the site starts it when
# someone opens a document, and a cron job stops it after 30 minutes with no
# document open. Contract of a host installer: root, idempotent (runs on every
# converge), non-interactive, exit 0 when there is nothing to do here.
#
# What it installs:
#   - the editor (coolwsd and the office engine it depends on, all MPL 2.0) from
#     the vendor's own apt repository: this server downloads it, nothing is
#     hosted or redistributed by Joinery. The vendor's branding package, under
#     its own all-rights-reserved licence, is never installed;
#   - /etc/joinery/office_editor/coolwsd.xml, the packaged configuration with
#     this server's settings written in and every "fetch from this network"
#     allowance removed (a document cannot make the editor reach into the
#     private network), and a systemd drop-in that runs the editor with it and
#     a memory cap;
#   - an Apache drop-in: /browser, /hosting/capabilities and /cool proxied to
#     the editor (websockets included), its conversion endpoints refused, and a
#     listener on 127.0.0.1:9981 only the editor can reach, which serves the
#     site's WOPI paths and nothing else;
#   - the editor's metrics on loopback (what it has open), which the site reads
#     to hold it under home mode's limits and the idle stop reads to know it is
#     idle;
#   - /usr/local/sbin/office-editor-ctl start|status|stop|idle-check|off|remove,
#     root's own; the site asks for `off` through root's request queue;
#   - joinery-office-editor-start.path, a watch on the file
#     {site}/cache/office_editor_start: the site writes it when someone opens
#     a document and systemd starts the editor, at once, whatever root is busy
#     with. The web user is given no right over any service;
#   - /etc/cron.d/joinery-office-editor, the idle stop.
#
# A site container is not served in this version (spec § 1): said, and nothing
# installed. A server with under 2 GB of memory and no swap is refused, with
# the reason written where the Plugins page reads it.

set -euo pipefail

if [[ ${EUID} -ne 0 ]]; then
    echo "ERROR: run as root (sudo bash $0)." >&2
    exit 1
fi
export DEBIAN_FRONTEND=noninteractive

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
SITE_ROOT="$(cd "${SCRIPT_DIR}/../../../.." && pwd)"
SITE_NAME="$(basename "${SITE_ROOT}")"
CONFIG_FILE="${SITE_ROOT}/config/Globalvars_site.php"
PHP_BIN="$(command -v php || true)"
STATE_DIR="/etc/joinery/office_editor"
MARK="${STATE_DIR}/installed"
REFUSED="${STATE_DIR}/refused"
CTL="/usr/local/sbin/office-editor-ctl"

say() { echo "office editor: $*"; }

refuse() {
    install -d -m 755 "${STATE_DIR}"
    echo "$1" > "${REFUSED}"
    chmod 644 "${REFUSED}"
    rm -f "${MARK}"
    say "$1 - nothing installed."
    # 78: declined here, the reason the line above (the runner records it).
    exit 78
}

if [[ ! -f "${CONFIG_FILE}" || -z "${PHP_BIN}" ]]; then
    say "no site config or no php here - nothing to install."
    exit 0
fi
if [[ ! "${SITE_NAME}" =~ ^[a-z0-9_-]+$ ]]; then
    say "the site name '${SITE_NAME}' is not one this installer accepts - nothing installed." >&2
    exit 0
fi

read_site_setting() {
    "${PHP_BIN}" -r '
        $config = file_get_contents($argv[1]);
        echo preg_match("/settings\[.".$argv[2].".\]\s*=\s*.([^\x27\"]*)/", $config, $m) ? $m[1] : "";
    ' "${CONFIG_FILE}" "$1"
}

# Docker marks its containers with /.dockerenv, the site container engine with
# /run/.containerenv.
if [[ "$(read_site_setting deployment_environment)" == "docker" || -f /.dockerenv || -f /run/.containerenv ]]; then
    refuse "This site runs in a container; the editor is offered on servers of their own only"
fi
if ! command -v systemctl >/dev/null 2>&1 || ! command -v apt-get >/dev/null 2>&1; then
    refuse "This server has no systemd or apt; the editor needs both"
fi

ARCH="$(dpkg --print-architecture)"
if [[ "${ARCH}" != "amd64" && "${ARCH}" != "arm64" ]]; then
    refuse "The editor is published for amd64 and arm64 servers; this one is ${ARCH}"
fi

# The memory floor (spec § 6.2): 2 GB, or 1 GB with swap. A "2 GB" server
# reports a little under 2048 MB to the kernel, so the line is drawn at 1800.
MEM_MB=$(( $(awk '/^MemTotal:/ {print $2}' /proc/meminfo) / 1024 ))
SWAP_MB=$(( $(awk '/^SwapTotal:/ {print $2}' /proc/meminfo) / 1024 ))
if (( MEM_MB < 1800 && SWAP_MB < 512 )); then
    refuse "This server has ${MEM_MB} MB of memory and no swap; the editor needs 2 GB, or 1 GB with swap"
fi

# ------------------------------------------- what the package must let us set
# The packaged file with this server's settings written in. They go in the
# file, never on the command line: the editor's own releases have dropped
# command-line overrides before (26.04.5.2 ignores the WOPI host, the spare
# count and the log level there).
#   - listening on loopback, IPv4, plain http (TLS is Apache's);
#   - the one WOPI host it trusts, the loopback listener below;
#   - one spare child, home mode, warnings only in the log (starting too:
#     the packaged start-up level is trace, ~1,000 journal lines a start);
#   - the metrics answered without a login (the admin console that serves them
#     admits nobody: no admin user is configured);
#   - the inside of lok_allow and post_allow taken out: they let a document
#     pull data from (and REST callers reach) loopback and every private range,
#     which on a shared cloud network is other people's machines. The WOPI host
#     is still allowed - storage entries always are.
write_editor_config() {  # PACKAGED_FILE OUT_FILE
    "${PHP_BIN}" -r '
    $doc = new DOMDocument();
    if (!@$doc->load($argv[1])) { echo "it could not be read"; exit(1); }
    $xp = new DOMXPath($doc);
    $one = function ($path) use ($xp) {
        $nodes = $xp->query($path);
        if ($nodes->length !== 1) { echo "it has no single " . $path; exit(1); }
        return $nodes->item(0);
    };
    $values = array(
        "/config/net/listen" => "loopback",
        "/config/net/proto" => "IPv4",
        "/config/ssl/enable" => "false",
        "/config/ssl/termination" => "true",
        "/config/num_prespawn_children" => "1",
        "/config/home_mode/enable" => "true",
        "/config/admin_console/enable" => "true",
        "/config/security/enable_metrics_unauthenticated" => "true",
        "/config/logging/level" => "warning",
        "/config/logging/level_startup" => "warning",
    );
    foreach ($values as $path => $value) {
        $one($path)->textContent = $value;
    }
    foreach (array("/config/net/lok_allow", "/config/net/post_allow") as $path) {
        $node = $one($path);
        while ($node->firstChild) { $node->removeChild($node->firstChild); }
    }
    $groups = $one("/config/storage/wopi/alias_groups");
    $groups->setAttribute("mode", "groups");
    foreach (iterator_to_array($xp->query("group", $groups)) as $old) { $groups->removeChild($old); }
    $group = $groups->appendChild($doc->createElement("group"));
    $host = $group->appendChild($doc->createElement("host", "http://127.0.0.1:9981"));
    $host->setAttribute("allow", "true");
    if ($doc->save($argv[2]) === false) { echo "it could not be written"; exit(1); }
' "$1" "$2"
}

# The packaged service unit's command line; nothing when it has none this
# installer understands.
packaged_exec() {  # UNIT_FILE
    sed -n 's/^ExecStart=\(\/.*coolwsd .*\)$/\1/p' "$1" 2>/dev/null | head -n 1 || true
}

# ---------------------------------------------------------------- packages
KEYRING="/usr/share/keyrings/collaboraonline-release-keyring.gpg"
SOURCES="/etc/apt/sources.list.d/collaboraonline.sources"
REPO_URL="https://www.collaboraoffice.com/repos/CollaboraOnline/CODE-deb"
# The one key root trusts for the editor's packages. A keyring holding any
# other key, or more than this one, is refused, downloaded or already in place:
# root installs whatever a trusted key signed. Collabora publishes no
# fingerprint we could read; this is the key collaboraoffice.com served on
# 2026-11-24 and again on 2026-12-05, byte-identical (specs/no_plugin_root.md B2).
# A new key from Collabora is a change here, made on purpose.
KEY_FPR="7EB1530818B7683284483B7BD8915E456E7C440E"
keyring_is_pinned() {  # FILE
    command -v gpg >/dev/null 2>&1 || return 1
    local home got
    home="$(mktemp -d)"
    got="$(GNUPGHOME="${home}" gpg --batch --no-default-keyring --with-colons --show-keys "$1" 2>/dev/null \
        | awk -F: '$1=="pub"{want=1; n++; next} want && $1=="fpr"{print $10; want=0} END{if (n!=1) print "COUNT"}')"
    rm -rf "${home}"
    [[ "${got}" == "${KEY_FPR}" ]]
}
command -v gpg >/dev/null 2>&1 || refuse "This server has no gpg to check the editor's package signing key with"
if [[ ! -s "${KEYRING}" ]]; then
    curl -fsSL --max-time 60 https://collaboraoffice.com/downloads/gpg/collaboraonline-release-keyring.gpg -o "${KEYRING}.new" \
        || refuse "The editor's package signing key could not be downloaded; try again later"
    if ! keyring_is_pinned "${KEYRING}.new"; then
        rm -f "${KEYRING}.new"
        refuse "The editor's package signing key that was downloaded is not the one this release trusts"
    fi
    mv "${KEYRING}.new" "${KEYRING}"
    chmod 644 "${KEYRING}"
fi
keyring_is_pinned "${KEYRING}" \
    || refuse "The editor's package signing key on this server (${KEYRING}) is not the one this release trusts"
WANT_SOURCES="Types: deb
URIs: ${REPO_URL}
Suites: ./
Signed-By: ${KEYRING}"
if [[ ! -f "${SOURCES}" ]] || [[ "$(cat "${SOURCES}")" != "${WANT_SOURCES}" ]]; then
    printf '%s\n' "${WANT_SOURCES}" > "${SOURCES}"
    chmod 644 "${SOURCES}"
    APT_UPDATE=1
fi
if ! grep -q "install ok installed" < <(dpkg-query -W -f='${Status}' coolwsd 2>/dev/null); then
    APT_UPDATE=1
fi
# Error-Mode=any: without it apt-get update answers success with the vendor out
# of reach, and with a list signed by a key this server does not trust.
read_package_list() {
    apt-get update -qq -o APT::Update::Error-Mode=any -o Dir::Etc::sourcelist="${SOURCES}" -o Dir::Etc::sourceparts="-" -o APT::Get::List-Cleanup="0"
}
if [[ "${APT_UPDATE:-0}" == "1" ]]; then
    read_package_list \
        || refuse "The editor's package list could not be read; try again later"
    # Recommends left out: the vendor's branding package is recommended and is
    # not ours to install (spec § 1, licensing).
    apt-get install -y -qq --no-install-recommends coolwsd \
        || refuse "The editor's packages could not be installed; see the installer log"
    FRESH_INSTALL=1
fi

# A newer version. The server's automatic updates leave this repository out:
# they would restart the editor under an open document, and would not ask
# whether the settings above still fit. So it is taken here, once a day, while
# the editor is stopped. The new package is looked into first: one whose
# configuration or service unit this installer does not understand is not
# installed, the version in place stays in use, and the reason stands in
# UPDATE_HELD, which the site's health check reads. Nothing here ends the run.
UPDATE_LOOKED="${STATE_DIR}/update-looked"
UPDATE_HELD="${STATE_DIR}/update-held"
START_WATCH="joinery-office-editor-start.path"
hold_update() {
    # First line: since when, kept from the first day on.
    local since
    since="$(head -n 1 "${UPDATE_HELD}" 2>/dev/null || true)"
    [[ "${since}" =~ ^[0-9]{4}-[0-9]{2}-[0-9]{2}$ ]] || since="$(date -u +%Y-%m-%d)"
    printf '%s\n%s\n' "${since}" "$1" > "${UPDATE_HELD}"
    chmod 644 "${UPDATE_HELD}"
    say "$1"
}
take_newer_version() {
    local have want dir deb why waits packages
    [[ -z "$(find "${UPDATE_LOOKED}" -mmin -1200 2>/dev/null)" ]] || return 0
    install -d -m 755 "${STATE_DIR}"
    have="$(dpkg-query -W -f='${Version}' coolwsd 2>/dev/null)" || return 0
    if ! read_package_list; then
        hold_update "The editor stays at version ${have}: the vendor's package list could not be read, or is signed by a key this server does not trust"
        return 0
    fi
    want="$(apt-cache policy coolwsd 2>/dev/null | awk '$1 == "Candidate:" {print $2}')" || want=""
    if [[ -z "${want}" || "${want}" == "(none)" ]] || ! dpkg --compare-versions "${want}" gt "${have}"; then
        touch "${UPDATE_LOOKED}"
        rm -f "${UPDATE_HELD}"
        return 0
    fi
    # Not marked as looked at, so any run of this installer may find it closed.
    waits="The editor stays at version ${have}: version ${want} waits for a time when nobody has a document open"
    if systemctl is-active --quiet coolwsd; then
        hold_update "${waits}"
        return 0
    fi
    touch "${UPDATE_LOOKED}"
    dir="$(mktemp -d)"
    why=""
    if ! (cd "${dir}" && apt-get download -qq "coolwsd=${want}") >/dev/null 2>&1; then
        why="it could not be downloaded"
    else
        deb="$(find "${dir}" -maxdepth 1 -name 'coolwsd_*.deb' | head -n 1)"
        dpkg-deb -x "${deb}" "${dir}/new" 2>/dev/null || why="its package could not be read"
        if [[ -z "${why}" ]]; then
            why="$(write_editor_config "${dir}/new/etc/coolwsd/coolwsd.xml" "${dir}/coolwsd.xml" 2>&1)" \
                && why="" || why="its configuration is not one this installer understands: ${why:-no reason given}"
        fi
        if [[ -z "${why}" && -z "$(packaged_exec "$(find "${dir}/new" -name coolwsd.service -type f | head -n 1)")" ]]; then
            why="its service unit has no command line this installer understands"
        fi
    fi
    rm -rf "${dir:?}"
    if [[ -n "${why}" ]]; then
        hold_update "The editor stays at version ${have}: version ${want} was not installed, ${why}"
        return 0
    fi
    # The version looked into and no other, and the office engine by name: it is
    # what reads people's documents, and coolwsd asks only for the engine of its
    # release, not for that release's later builds.
    mapfile -t packages < <(dpkg-query -W -f='${db:Status-Status} ${Package}\n' 'collaboraoffice*' 2>/dev/null \
        | awk '$1 == "installed" {print $2}')
    packages=("coolwsd=${want}" "${packages[@]}")
    # Fetched before the start watch is taken off, so it is off for the
    # unpacking alone. The end of this installer puts it back, and so does the
    # trap should the script end before that. Somebody who opened a document
    # meanwhile keeps the editor as it is.
    if ! apt-get install -y -qq --only-upgrade --no-install-recommends -o DPkg::Lock::Timeout=120 --download-only "${packages[@]}" >/dev/null; then
        hold_update "The editor stays at version ${have}: version ${want} could not be downloaded"
        return 0
    fi
    trap 'systemctl start "${START_WATCH}" >/dev/null 2>&1 || true' EXIT
    systemctl stop "${START_WATCH}" >/dev/null 2>&1 || true
    if systemctl is-active --quiet coolwsd; then
        rm -f "${UPDATE_LOOKED}"
        hold_update "${waits}"
        return 0
    fi
    # The packaged configuration is never edited, so a changed one is simply
    # the new package's.
    if apt-get install -y -qq --only-upgrade --no-install-recommends -o DPkg::Lock::Timeout=120 \
            -o APT::Keep-Downloaded-Packages=false -o Dpkg::Options::=--force-confnew "${packages[@]}"; then
        rm -f "${UPDATE_HELD}"
        say "the editor was updated from version ${have} to ${want}"
    else
        hold_update "The editor's version ${want} could not be installed over ${have}; see the installer log"
    fi
    # The package starts the editor as it installs; the steps below stop it.
    FRESH_INSTALL=1
}
if [[ "${FRESH_INSTALL:-0}" != "1" ]]; then
    take_newer_version
fi
if grep -q "install ok installed" < <(dpkg-query -W -f='${Status}' code-brand 2>/dev/null); then
    apt-get remove -y -qq code-brand || true
fi
# The site starts it when someone opens a document; nothing starts it at boot.
systemctl disable coolwsd >/dev/null 2>&1 || true

# ---------------------------------------------------------- configuration
install -d -m 755 "${STATE_DIR}"
PACKAGED_CONF="/etc/coolwsd/coolwsd.xml"
CONF="${STATE_DIR}/coolwsd.xml"
[[ -f "${PACKAGED_CONF}" ]] || refuse "The editor's packaged configuration is missing"
CANDIDATE="$(mktemp)"
CONF_ERROR="$(write_editor_config "${PACKAGED_CONF}" "${CANDIDATE}" 2>&1)" \
    || { rm -f "${CANDIDATE}"; refuse "The editor's packaged configuration is not one this installer understands: ${CONF_ERROR}"; }
if ! cmp -s "${CANDIDATE}" "${CONF}"; then
    install -m 640 -o root -g cool "${CANDIDATE}" "${CONF}"
    RESTART=1
fi
rm -f "${CANDIDATE}"

# The packaged unit's command line, pointed at the configuration above.
# Read from the package's own unit file, never `systemctl cat`, which also
# prints this installer's drop-in. A package upgrade that changes the line is
# picked up at the next converge.
UNIT_FILE="$(systemctl show -p FragmentPath --value coolwsd 2>/dev/null || true)"
PACKAGED_EXEC=""
if [[ -n "${UNIT_FILE}" && -f "${UNIT_FILE}" ]]; then
    PACKAGED_EXEC="$(packaged_exec "${UNIT_FILE}")"
fi
[[ -n "${PACKAGED_EXEC}" ]] || refuse "The editor's service unit has no command line this installer understands"
# A memory cap: past it the editor's overflow goes to swap and opens slow
# down; the database and web server are never the ones squeezed (spec § 6.2).
MEM_CAP_MB=$(( MEM_MB / 2 ))
(( MEM_CAP_MB < 400 )) && MEM_CAP_MB=400
DROPIN_DIR="/etc/systemd/system/coolwsd.service.d"
DROPIN="${DROPIN_DIR}/joinery.conf"
WANT_DROPIN="# Written by ${SCRIPT_DIR}/install_office_editor.sh - do not edit.
[Service]
ExecStart=
ExecStart=${PACKAGED_EXEC} --config-file=${CONF}
# As root, before the editor: the mark the idle stop reads, so an editor just
# started is not taken for one that has been idle.
ExecStartPre=+/usr/bin/install -d -m 755 /run/joinery-office-editor
ExecStartPre=+/usr/bin/touch /run/joinery-office-editor/last-busy
Restart=on-failure
MemoryMax=${MEM_CAP_MB}M"
install -d -m 755 "${DROPIN_DIR}"
if [[ ! -f "${DROPIN}" ]] || [[ "$(cat "${DROPIN}")" != "${WANT_DROPIN}" ]]; then
    printf '%s\n' "${WANT_DROPIN}" > "${DROPIN}"
    chmod 644 "${DROPIN}"
    systemctl daemon-reload
    RESTART=1
fi
if [[ "${FRESH_INSTALL:-0}" == "1" ]]; then
    # The package starts the editor as it installs; nobody has opened a
    # document yet, so it stops until someone does.
    # Stopped while it is still starting, it exits with an error, and the mark
    # "failed" would stand in the host report until the first document.
    systemctl stop coolwsd || true
    systemctl reset-failed coolwsd >/dev/null 2>&1 || true
elif [[ "${RESTART:-0}" == "1" ]] && systemctl is-active --quiet coolwsd; then
    systemctl restart coolwsd || true
fi

# ------------------------------------------------------------------ apache
APACHE_CONF="/etc/apache2/conf-available/joinery-office-editor.conf"
CANDIDATE="$(mktemp)"
# The site's error log is written as the web user, by the site vhost's own
# writer and in its format. Read from its template, since Apache reads this file
# before the site's; without them these errors go to Apache's own log.
VHOST_TEMPLATE="${SITE_ROOT}/maintenance_scripts/install_tools/default_virtualhost.conf"
LOG_WRITER="$(grep -m1 '^Define JOINERY_SITE_LOG ' "${VHOST_TEMPLATE}" 2>/dev/null)" || LOG_WRITER=""
LOG_FORMAT="$(grep -m1 -oE 'ErrorLogFormat ".*' "${VHOST_TEMPLATE}" 2>/dev/null)" || LOG_FORMAT=""
EDITOR_LOG=""
if [[ -n "${LOG_WRITER}" && -n "${LOG_FORMAT}" ]]; then
    EDITOR_LOG="    ${LOG_FORMAT}
    ErrorLog \"|\${JOINERY_SITE_LOG} ${SITE_ROOT}/logs/error.log\"
"
fi
# A video or sound in a slide is fetched from /cool/media. From 26.04.6.3 on
# the editor hands it out only for the key it gave that session, only from that
# document's own files, and marked so that the browser runs nothing in it. An
# earlier version lacks at least one of the three, so there the form stays
# closed. Asked after the update above: it opens once the editor is new enough.
media_form() {  # EDITOR_VERSION
    if [[ -n "$1" ]] && dpkg --compare-versions "$1" ge 26.04.6.3; then
        echo "|media"
    fi
}
MEDIA_FORM="$(media_form "$(dpkg-query -W -f='${Version}' coolwsd 2>/dev/null)")"
cat > "${CANDIDATE}" <<APACHE
# Written by ${SCRIPT_DIR}/install_office_editor.sh - do not edit.
#
# The browser reaches the document editor through this site's own address:
# its pages, its websocket and the capability check. retry=0 because the
# editor is started on demand: without it, one refused connection while it was
# stopped would keep Apache from trying again for a minute. disablereuse=On so
# no idle connection to the editor outlives the browser that made it - the
# idle stop counts open connections.
<Location /browser>
    ProxyPreserveHost On
    ProxyPass http://127.0.0.1:9980/browser retry=0 disablereuse=On
    ProxyPassReverse http://127.0.0.1:9980/browser
</Location>
<Location /hosting/capabilities>
    ProxyPreserveHost On
    ProxyPass http://127.0.0.1:9980/hosting/capabilities retry=0 disablereuse=On
    ProxyPassReverse http://127.0.0.1:9980/hosting/capabilities
</Location>
<Location /cool>
    ProxyPreserveHost On
    ProxyPass http://127.0.0.1:9980/cool upgrade=websocket retry=0 disablereuse=On nocanon
    ProxyPassReverse http://127.0.0.1:9980/cool
    # Only what the editor's own page asks for, checked on the request line as
    # the browser sent it - nocanon hands the editor that line, not the path
    # Apache tidies for its own matching:
    #   /cool/ws?...                          the document's websocket
    #   /cool/clipboard?...                   copy and paste
    #   /cool/media?...                       a video or sound in a slide, only
    #                                         where the editor is 26.04.6.3 or
    #                                         newer
    #   /cool/<document>/insertfile?...       an inserted picture
    #   /cool/<document>/download/<id>?...    save a copy, print
    # <document> is this site's WOPI address for the file, encoded. The
    # conversion endpoints, metrics (served to anyone: the site reads them
    # without a login), admin console, search rendering, a dot segment and a
    # 0x hex-encoded path are all outside it. The editor splits the query on
    # '/' too, so the query may carry none but the trailing /ws the page adds
    # and the &MimeType=text/html,text/plain;charset=utf-8 the clipboard's
    # GET ends with when a paste reads back what was copied (every other
    # value in it is URL-encoded).
    # Refused with Redirect, and both other ways are wrong here. "Require all
    # denied" writes "client denied" to the error log, which fail2ban reads, and
    # a page asking for a form not listed here would get its member locked out
    # of the site. A RewriteRule is dropped without a word as soon as a section
    # read later covers this address with rewrite rules of its own.
    <If "%{THE_REQUEST} !~ m#^(GET|POST) /cool/(ws|clipboard${MEDIA_FORM}|http%3A%2F%2F127\.0\.0\.1%3A9981%2Foffice_editor%2Fwopi%2Ffiles%2F[0-9]+/(insertfile|download/[A-Za-z0-9_-][A-Za-z0-9._~-]*))(\?[^ /]*(/ws|&MimeType=text/html,text/plain;charset=utf-8)?)? HTTP/#">
        Redirect 403 "/"
    </If>
</Location>
# nocanon: the document's own address rides, encoded, in the path
# (/cool/<address>/insertfile) and must reach the editor exactly as the browser
# sent it; re-encoded, %2F becomes %252F and the editor no longer knows the
# document. The site's vhost keeps %2F in a path (AllowEncodedSlashes NoDecode).
<LocationMatch "^/browser/[^/]+/admin/|^/browser/dist/admin/">
    Require all denied
</LocationMatch>

# Where the editor reaches the site (OfficeEditorWopi): on loopback only, and
# the WOPI paths only. The variable is how the site knows a request came in
# here; nothing else sets it.
# Paths outside /office_editor/wopi/ are refused here; the ones that pass reach
# serve.php through the site's <Directory .../public_html> rewrite, which every
# vhost template keeps at server level, outside its VirtualHosts.
${LOG_WRITER}
Listen 127.0.0.1:9981
<VirtualHost 127.0.0.1:9981>
    ServerName office-editor-wopi.invalid
    DocumentRoot ${SITE_ROOT}/public_html
    SetEnv JOINERY_OFFICE_WOPI 1
${EDITOR_LOG}    # The request line as sent: the site's rewrite hands the request on to
    # serve.php internally, and this rule runs again for that, so it must not
    # read the rewritten path. A request for /serve.php itself is refused too.
    RewriteEngine On
    RewriteCond %{THE_REQUEST} !^(GET|POST)\ /office_editor/wopi/files/[0-9]+(/contents)?(\?[^\ ]*)?\ HTTP/
    RewriteRule ^ - [F]
</VirtualHost>
APACHE
APACHE_CHANGED=0
if ! cmp -s "${CANDIDATE}" "${APACHE_CONF}"; then
    install -m 644 "${CANDIDATE}" "${APACHE_CONF}"
    APACHE_CHANGED=1
fi
rm -f "${CANDIDATE}"
for mod in proxy proxy_http rewrite headers; do
    if [[ ! -e "/etc/apache2/mods-enabled/${mod}.load" ]]; then
        a2enmod -q "${mod}" >/dev/null
        APACHE_CHANGED=1
    fi
done
if [[ ! -e /etc/apache2/conf-enabled/joinery-office-editor.conf ]]; then
    a2enconf -q joinery-office-editor >/dev/null
    APACHE_CHANGED=1
fi
if [[ "${APACHE_CHANGED}" == "1" ]]; then
    if apachectl configtest >/dev/null 2>&1; then
        systemctl reload apache2
    else
        a2disconf -q joinery-office-editor >/dev/null || true
        refuse "Apache refused the editor's configuration ($(apachectl configtest 2>&1 | tail -n 1))"
    fi
fi

# --------------------------------------------------- control, start watch, cron
CANDIDATE="$(mktemp)"
cp "${SCRIPT_DIR}/office-editor-ctl" "${CANDIDATE}"
if ! cmp -s "${CANDIDATE}" "${CTL}"; then
    install -m 755 -o root -g root "${CANDIDATE}" "${CTL}"
fi
rm -f "${CANDIDATE}"

WEB_USER="www-data"
if ! id -u "${WEB_USER}" >/dev/null 2>&1; then
    refuse "The web server user ${WEB_USER} does not exist here"
fi
# No sudo rule: the one earlier versions wrote goes.
rm -f /etc/sudoers.d/joinery-office-editor

# No polkit rule either: nothing here hands the web user a right over a service.
rm -f /etc/polkit-1/rules.d/49-joinery-office-editor.rules

# The site starts the editor by writing one file, and this watch starts the
# service when it is written. The web user gets no right over any service (a
# right to start one unit would also let it choose how the job is queued, and
# so cancel other jobs on the machine). Writing the file while the editor runs
# does nothing.
START_PATH_UNIT="/etc/systemd/system/joinery-office-editor-start.path"
CANDIDATE="$(mktemp)"
cat > "${CANDIDATE}" <<STARTPATH
# Written by ${SCRIPT_DIR}/install_office_editor.sh - do not edit.
[Unit]
Description=Joinery: start the document editor when the site asks for it

[Path]
PathChanged=${SITE_ROOT}/cache/office_editor_start
Unit=coolwsd.service

[Install]
WantedBy=multi-user.target
STARTPATH
if ! cmp -s "${CANDIDATE}" "${START_PATH_UNIT}"; then
    install -m 644 -o root -g root "${CANDIDATE}" "${START_PATH_UNIT}"
    systemctl daemon-reload
    systemctl stop joinery-office-editor-start.path >/dev/null 2>&1 || true
fi
rm -f "${CANDIDATE}"
systemctl enable --now joinery-office-editor-start.path >/dev/null 2>&1 \
    || refuse "The watch that starts the editor (joinery-office-editor-start.path) could not be started"

CRON="/etc/cron.d/joinery-office-editor"
WANT_CRON="# Written by ${SCRIPT_DIR}/install_office_editor.sh - stops the document editor after 30 idle minutes.
* * * * * root ${CTL} idle-check >/dev/null 2>&1"
if [[ ! -f "${CRON}" ]] || [[ "$(cat "${CRON}")" != "${WANT_CRON}" ]]; then
    printf '%s\n' "${WANT_CRON}" > "${CRON}"
    chmod 644 "${CRON}"
fi

rm -f "${REFUSED}"
date -u +%Y-%m-%dT%H:%M:%SZ > "${MARK}"
chmod 644 "${MARK}"
say "installed (memory cap ${MEM_CAP_MB} MB); starts when someone opens a document."
