#!/usr/bin/env bash
#
# install_package_fixes.sh - this machine takes the package fixes its release
# names, and gives each back to Ubuntu once Ubuntu's own build carries the same
# fixes (specs/package_fixes_ahead_of_ubuntu.md WP3).
#
# Version: 1.15 - what this box serves itself (static_files/fixes, the web user's folder) is read once, into
#                root's own folder, and the copy is what is checked and used; a size and a time limit on that read
# Version: 1.14 - the site's settings are read through _site_db.sh, as the site's own database user
# Version: 1.13 - a yes or no is asked with nothing piped into grep -q: under pipefail that now and then read as no
# Version: 1.12 - a tree whose site holds no release keys yet (install.sh server before any site) asks the agent
#                or says nothing here can check the channel, never that the channel is not ours
# Version: 1.11 - a box is the channel's issuer only when its root_node names its own site and it holds a signing
#                key (as PackageFixAuto::role() has it): a site that passes releases on holds a key of its own and
#                is a mirror, so a named test site takes the set being tested
# Version: 1.10 - a publisher that names test sites (testsites= in its CHANNEL) takes the set every machine has
#                (channel-wide/), never the one being tested: a fix is not tried on the box that signs releases
# Version: 1.9 - the state says when this box takes only its own served copy of the channel (channel_role=issuer
#                or mirror), so another plane's soak of a test-first set does not wait for it; the role is asked
#                once a run, so the state says the role the run acted on (reviewer2)
# Version: 1.8 - the hand-back follows a changelog that links to a sibling package's (or a doc directory
#                that does), link after link, as Ubuntu's postgresql-18 18.7 ships it: read as unreadable before, so
#                every machine kept our older build pinned over Ubuntu's; upstream's tarball is read as plain
#                source, so a line of it starting '-' (an SQL comment) is no longer dropped as a removed patch line;
#                a kept verdict carries the reader's version (READER_VERSION), so one reached the old way is read again
# Version: 1.7 - a fix's apt-get update runs only when its list or index changed since the last one that read
#                them, or apt no longer offers the build; a channel source behind the serial in force is said
#                only when no source holds that serial or a newer one, and is settled by its CHANNEL file alone
# Version: 1.6 - a fix is taken only on the Ubuntu release it was built for (resolute): any other
#                release takes none, removes what an earlier run placed, and records other_release in the
#                state (specs/security_fixes_on_relay_and_dns.md WP1); a newer channel that did not verify is
#                recorded (channel_refused) until one as new is taken (the relay reports it, RQ1); a container
#                host on another release takes the base's fixes for its site containers' base only, their lists,
#                pins and origin under base-apt/, never in its own apt (docker-prod, Ubuntu 24.04)
# Version: 1.5 - reviewer2's review: a withdrawn build is only recorded by converge (rollback_due) and
#                installed back down by `rollback`, which the hourly check and the press-the-button install
#                run with their own bounds, non-interactive and with no stdin (B7); with no fix and no
#                -security build to go back to, Ubuntu's newest build in any pocket (B8); a download that
#                failed is its own state (source_refused 2), not apt refusing the source (B9); every
#                server's channel is looked at and the highest serial that verifies is taken, and a first
#                channel issued before this tree's release is refused (B12); a machine with no agent identity
#                file lists its fix servers again (under pipefail the missing file ended the list empty);
#                a box that issues or mirrors the channel (by role: the signing key, upgrade_server_active)
#                takes its own served copy only; any other box never reads a local folder (reviewer2 B20,
#                B29, B30); a site whose database cannot be asked takes no channel that run (B31)
# Version: 1.4 - the package fix channel (specs/package_fixes_automatic.md WP6, WP8): converge first takes
#                static_files/fixes/channel/ from the fix servers, checked as a release is (signed, logged),
#                never one with a lower serial than the copy in force; its ACTIVE is the set, its
#                WITHDRAWN builds are installed back down to Ubuntu's (or our previous) build at once
# Version: 1.3 - an archive is fetched first from the site's own upgrade server (its upgrade_source
#                setting): a box installed from dev with no agent asked only getjoinery.com (B19)
# Version: 1.2 - a fix is handed back only when Ubuntu's newer source carries every fingerprint of every
#                patch, not only when its changelog names every CVE (owner Q6, reviewer2 H1): a
#                changelog is Ubuntu's claim, the source is what it ships
# Version: 1.1 - reviewer2's build review: the fixes' origin is allowed for automatic updates by a
#                drop-in of this script's own (52joinery-package-fixes), which a container's base
#                carries too (G1); apt busy is not apt refusing (G2); a machine on a newer Ubuntu build
#                is judged by that build's changelog, handed back or holding a build that lacks ours
#                (G5); a container host's base-only fix says so (G10); a changelog that could not be
#                read is reported (G13); only -security builds hand back (G14)
# Version: 1.0
#
# A package fix is our build of one Ubuntu source package with upstream's
# security patches added, for a fix Ubuntu has not shipped yet. The set this
# machine takes is the package fix channel's ACTIVE (below), or, before this
# machine has taken a channel, fixes/ACTIVE beside this script, covered by the
# release's signed manifest. Each line names one fix: its archive, the archive's SHA-256, the version, the CVEs it carries,
# the Ubuntu build it was made from, and the binary whose changelog says what
# a build fixes.
#
#   install_package_fixes.sh converge [SERVER]
#       First the channel: static_files/fixes/channel/ (ACTIVE, WITHDRAWN,
#       CHANNEL, its signed manifest and its logged release statement),
#       from this tree's own static_files, then the fix servers below. It is
#       checked as a release is (utils/verify_package.php where this copy has
#       a site, `joinery-agent verify-package` where it has none) and taken
#       when it is ours and its serial is at least the one in force
#       (/var/lib/joinery/package-fixes/channel/): an old channel replayed
#       never undoes a withdrawal. None reachable: the copy in force stays.
#       Then for each ACTIVE line that applies here (this machine has a binary of
#       that source installed, or is a container host and the source is one
#       the site containers' base installs):
#         1. the archive is fetched (this tree's own static_files, then
#            SERVER, or the management node this machine's agent joined, then
#            UPGRADE_SERVER or getjoinery.com) and kept only when its hash is
#            ACTIVE's;
#         2. unpacked into /var/lib/joinery/package-fixes/<source>/<version>/,
#            root's to write;
#         3. listed as a package source, one list per version, so a new build
#            never reuses a path (apt refuses a repository whose Label changed
#            at the same path);
#         4. read by apt-get update against that list alone; a list apt
#            refuses is removed and reported (source_refused), so one bad
#            repository never stops apt for the whole machine;
#         5. pinned at priority 1001, naming every binary in the archive,
#            unless the hand-back below applies or the machine is already on
#            a newer Ubuntu build of that source (ahead_of_build: at 1001 apt
#            would downgrade it);
#         6. handed back where Ubuntu has caught up (below).
#       A source no longer in ACTIVE has its list, pin and directory removed.
#       A build the channel's WITHDRAWN names that is installed here is
#       installed back down at once: to the fix ACTIVE still offers for that
#       source, else to Ubuntu's newest -security build (rolled_back).
#       Installing anything else is not done here: the hourly security check installs
#       anything from the Joinery-Fixes origin at once.
#   install_package_fixes.sh handback
#       For each fix in place: when Ubuntu offers the changelog_from binary at
#       a version newer than the fix's Ubuntu base, that .deb is downloaded
#       and its changelog read, the entries newer than the base (a changelog
#       that links to a sibling binary's is read from that sibling, link
#       after link, each at the same version and built from the same source). Every CVE of
#       the fix named there (by id, or by number in a combined form such as
#       CVE-2026-109618_109619), and every fingerprint of every patch (FIXINFO,
#       written by fixes/build.sh) found in Ubuntu's source for that version
#       (fetched by apt from the -security pocket, its signature checked: the
#       packaging, and upstream's tarball when the upstream version moved):
#       the pin is removed and Ubuntu's build installs (handed_back). Any CVE
#       missing from either: the pin stays (ubuntu_lacks). A changelog or a
#       source that cannot be read: the pin stays (unreadable). The verdict is
#       kept per source and Ubuntu version, so each is read once (again when
#       READER_VERSION, how a build is read, has changed since).
#   install_package_fixes.sh rollback
#       Install back down each withdrawn build converge found installed here
#       (/var/lib/joinery/package-fixes/rollback_due): to the fix the set
#       still offers for its source, else Ubuntu's newest -security build,
#       else Ubuntu's newest build in any pocket. Non-interactive. The hourly
#       check and install_security_updates.sh run it after converge.
#   install_package_fixes.sh status
#       Print the state host_report.sh reads.
#   install_package_fixes.sh pinned [--base]
#       Print the fixes pinned now, one "<source> <version>" per line. With
#       --base, only the sources the site containers' base installs: what a
#       container host builds the base with (WP4), never Postfix.
#
# While any fix is listed, /etc/apt/apt.conf.d/52joinery-package-fixes allows
# its origin for automatic updates: without it unattended-upgrades sets the
# 1001 pin aside and takes Ubuntu's newer build, even one lacking our fix.
#
# State: /var/lib/joinery/package-fixes/state: other_release=<codename> where this machine is not on
# the Ubuntu the fixes are built for (it then takes none); channel_refused=<serial>, a newer channel
# offered here that did not verify (or nothing here could check), until one as new is taken; and
# one line per fix:
#   fix=<source>|<version>|<installed 0/1>|<handed_back version>|<ubuntu_lacks version:CVE,CVE>|<ahead_of_build version>|<source_refused 0/1/2>|<for_base 0/1>|<unreadable version>
# source_refused: 1 apt refused the fix's package source, 2 its archive could not be downloaded.
# with "-" where a field does not apply. for_base: a container host taking a
# fix only for its site containers' base (it runs none of the source itself).
# unreadable: Ubuntu's build whose changelog could not be read; ours stays.
#
# A test, never root, runs it under PACKAGE_FIXES_ROOT, which stands in for /
# in every path it keeps, with stand-ins for apt-get, apt-cache and dpkg-query
# on PATH.

set -euo pipefail
export LC_ALL=C

CMD="${1:-}"
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
TROOT=""
if [[ "$(id -u)" -ne 0 && -n "${PACKAGE_FIXES_ROOT:-}" ]]; then
    TROOT="${PACKAGE_FIXES_ROOT%/}"
fi
STAMP="${PACKAGE_FIXES_ACTIVE:-$HERE/fixes/ACTIVE}"
[[ -z "$TROOT" ]] && STAMP="$HERE/fixes/ACTIVE"
LIB="${TROOT}/var/lib/joinery/package-fixes"
STATE="${LIB}/state"
VERDICTS="${LIB}/verdicts"
# Raised whenever how Ubuntu's build is read changes (deb_changelog,
# ubuntu_source_units, normal_form): a verdict kept under an older reading is
# read again. 2: linked changelogs followed, upstream's tarball read as plain source.
READER_VERSION=2
LISTS="${TROOT}/etc/apt/sources.list.d"
PREFS="${TROOT}/etc/apt/preferences.d"
ORIGIN_CONF="${TROOT}/etc/apt/apt.conf.d/52joinery-package-fixes"
# A container host on another Ubuntu than the fixes' keeps their lists, pins
# and origin here for its site containers' base, out of its own apt.
BASE_APT="${TROOT}/var/lib/joinery/package-fixes/base-apt"
LOCAL_STATIC="$(cd "$HERE/../.." 2>/dev/null && pwd)/static_files/fixes"
CHANNEL_DIR="${LIB}/channel"
CHANNEL_FILES="ACTIVE WITHDRAWN CHANNEL RELEASE_MANIFEST RELEASE_MANIFEST.sig RELEASE_STATEMENT"
# The source packages install.sh server installs in the site containers' base
# (Dockerfile.base): a container host takes a fix for one of these though it
# runs none of them itself. Never Postfix: the base holds none.
BASE_SOURCES="php8.5 postgresql-18 apache2 openssl"
# What a deb-src line for Ubuntu's archive is checked against.
UBUNTU_KEYRING=/usr/share/keyrings/ubuntu-archive-keyring.gpg

say() { echo "package fixes: $*"; }
die() { echo "package fixes: $*" >&2; exit 1; }

case "$CMD" in converge|handback|status|pinned|rollback) ;; *)
    echo "usage: install_package_fixes.sh converge [SERVER] | handback | rollback | status | pinned [--base]" >&2; exit 2 ;;
esac

if [[ "$CMD" == status ]]; then
    [[ -f "$STATE" ]] && cat "$STATE" || echo "no package fix has been looked at on this machine"
    exit 0
fi
# What is pinned now, read from the pins themselves, changing nothing. A pin
# counts only while its fix's list and directory are in place.
if [[ "$CMD" == pinned ]]; then
    for p in "${TROOT}/etc/apt/preferences.d"/joinery-fix-*.pref "${BASE_APT}/etc/apt/preferences.d"/joinery-fix-*.pref; do
        [[ -f "$p" ]] || continue
        s="$(sed -n 's/^Explanation: joinery-fix source=//p' "$p")"
        v="$(sed -n 's/^Pin: version //p' "$p")"
        [[ -n "$s" && -n "$v" ]] || continue
        sl="$(printf '%s' "$s" | sed 's/[^A-Za-z0-9._-]/-/g')"
        vl="$(printf '%s' "$v" | sed 's/^[0-9]*://; s/[^A-Za-z0-9._-]/-/g')"
        [[ -f "$(dirname "$(dirname "$p")")/sources.list.d/joinery-fix-${sl}-${vl}.list" && -f "${TROOT}/var/lib/joinery/package-fixes/${s}/${vl}/Packages" ]] || continue
        [[ "${2:-}" != --base || " ${BASE_SOURCES} " == *" ${s} "* ]] || continue
        echo "$s $v"
    done | sort
    exit 0
fi
[[ "$(id -u)" -eq 0 || -n "$TROOT" ]] || die "run as root"

# A name used in a file name under sources.list.d or preferences.d: apt
# ignores a file there whose name holds anything but letters, digits, _, - and .
slug() { printf '%s' "$1" | sed 's/^[0-9]*://; s/[^A-Za-z0-9._-]/-/g'; }
list_path() { echo "${LISTS}/joinery-fix-$(slug "$1")-$(slug "$2").list"; }   # SOURCE VERSION
pin_path()  { echo "${PREFS}/joinery-fix-$(slug "$1").pref"; }                  # SOURCE
fix_dir()   { echo "${LIB}/$1/$(slug "$2")"; }                                  # SOURCE VERSION

# ACTIVE as "<source> <version> <ubuntu_base> <archive> <sha256> <changelog_from> <cves,comma>" lines.
active_lines() {
    [[ -f "$STAMP" ]] || return 0
    local line source version base archive sha from cves
    while IFS= read -r line; do
        [[ -z "$line" || "$line" == \#* ]] && continue
        source="$(sed -n 's/.*\bsource=\([^ ]*\).*/\1/p' <<< "$line")"
        version="$(sed -n 's/.*\bversion=\([^ ]*\).*/\1/p' <<< "$line")"
        base="$(sed -n 's/.*\bubuntu_base=\([^ ]*\).*/\1/p' <<< "$line")"
        archive="$(sed -n 's/.*\barchive=\([^ ]*\).*/\1/p' <<< "$line")"
        sha="$(sed -n 's/.*\bsha256=\([0-9a-f]\{64\}\)\b.*/\1/p' <<< "$line")"
        from="$(sed -n 's/.*\bchangelog_from=\([^ ]*\).*/\1/p' <<< "$line")"
        cves="$(sed -n 's/.*\bcves=\(CVE-.*\)$/\1/p' <<< "$line" | tr ' ' ',')"
        if [[ ! "$source" =~ ^[a-z0-9][a-z0-9.+-]+$ || ! "$version" =~ ^([0-9]+:)?[0-9][A-Za-z0-9.+~-]*\+joinery[0-9]+$ \
                || "$archive" != "joinery-fix-${source}-${version#*:}-"*.tar.xz || ! "${archive%.tar.xz}" =~ -[a-z0-9]+$ \
                || "$archive" == */* || -z "$sha" || -z "$base" || -z "$from" || -z "$cves" ]]; then
            die "${STAMP} has a line that is not whole: ${line}"
        fi
        printf '%s %s %s %s %s %s %s\n' "$source" "$version" "$base" "$archive" "$sha" "$from" "$cves"
    done < "$STAMP"
}

# The sources of what dpkg has installed here, one per line.
installed_sources() {
    dpkg-query -W -f '${db:Status-Abbrev} ${source:Package}\n' 2>/dev/null | awk '$1 ~ /^.i/ {print $2}' | sort -u
}
# "<binary> <version>" for each installed binary of SOURCE.
installed_binaries() {  # SOURCE
    dpkg-query -W -f '${db:Status-Abbrev} ${source:Package} ${Package} ${Version}\n' 2>/dev/null \
        | awk -v s="$1" '$1 ~ /^.i/ && $2 == s {print $3, $4}'
}
is_container_host() {
    [[ -n "$TROOT" ]] && { [[ -f "${TROOT}/container_host" ]]; return; }
    [[ -L /usr/local/lib/joinery-site-engine/current || -e /usr/local/lib/joinery-site-engine/current ]] || command -v docker > /dev/null 2>&1
}

# The upgrade server of the site this copy belongs to (its upgrade_source
# setting): the release, ACTIVE with it, came from there, so its archives are
# there. Empty on a machine with no site (a container host's bundle copy) or
# when the database cannot be read.
site_upgrade_source() {
    local site config value
    # The gate's fixture root names it; it never reads a real site's database.
    if [[ -n "$TROOT" ]]; then
        printf '%s' "${PACKAGE_FIXES_UPGRADE_SOURCE:-}"; return 0
    fi
    site="$(cd "$HERE/../.." 2>/dev/null && pwd)" || return 0
    config="$site/config/Globalvars_site.php"
    [[ -f "$config" && -f "$HERE/_site_db.sh" ]] || return 0
    # shellcheck source=_site_db.sh
    . "$HERE/_site_db.sh"
    value="$(site_psql "$config" -tA \
        -c "SELECT stg_value FROM stg_settings WHERE stg_name = 'upgrade_source'" 2>/dev/null | tr -d '[:space:]')"
    [[ "$value" =~ ^https://[^/[:space:]]+/?$ ]] && printf '%s' "${value%/}"
    return 0
}

# Where an archive is fetched from, in order: SERVER alone when named;
# otherwise the site's upgrade server, the management node this machine's
# agent joined, then UPGRADE_SERVER or getjoinery.com, each once.
fix_servers() {  # [SERVER]
    if [[ -n "${1:-}" ]]; then printf '%s\n' "$1"; return 0; fi
    local plane upgrade fallback="${UPGRADE_SERVER:-https://getjoinery.com}"
    upgrade="$(site_upgrade_source)"
    plane="$(sed -n 's|^[[:space:]]*"plane_url":[[:space:]]*"\(https://[^"/[:space:]]*\)/\{0,1\}"[[:space:]]*,\{0,1\}[[:space:]]*$|\1|p' \
        "${TROOT}/etc/joinery-agent/node_identity.json" 2>/dev/null | head -1)" || plane=""
    printf '%s\n' "$upgrade" "$plane" "${fallback%/}" | awk 'NF && !seen[$0]++'
}

# Copy FILE of this box's own static_files/fixes to TO, at most BYTES of it.
# The folder is the web user's, so nothing there is read a second time: what is
# checked and used is this copy. A name that gives no end, or no answer, costs
# a minute and BYTES of disk, and the copy then fails its check.
copy_served() {  # FILE TO BYTES
    [[ -f "$LOCAL_STATIC/$1" ]] && timeout 60 head -c "$3" -- "$LOCAL_STATIC/$1" > "$2" 2>/dev/null
}

# Fetch, check and unpack one archive into its directory. Echoes nothing;
# exits non-zero with a reason on stderr.
place_fix() {  # SOURCE VERSION ARCHIVE SHA [SERVER]
    local source="$1" version="$2" archive="$3" sha="$4" dir dl got="" server
    dir="$(fix_dir "$source" "$version")"
    if [[ -f "$dir/.archive_sha256" && "$(cat "$dir/.archive_sha256")" == "$sha" && -f "$dir/Release" ]]; then
        return 0
    fi
    mkdir -p "${TROOT}/var/tmp"
    dl="$(mktemp -d "${TROOT}/var/tmp/package-fix-fetch.XXXXXX")"
    # 256 MB: four times the largest fix.
    if copy_served "$archive" "$dl/$archive" 268435456 \
            && [[ "$(sha256sum "$dl/$archive" | awk '{print $1}')" == "$sha" ]]; then
        got=local
    else
        rm -f "$dl/$archive"
        while IFS= read -r server; do
            if curl -sfL --max-time 900 -o "$dl/$archive" "${server%/}/static_files/fixes/${archive}" \
                    && [[ "$(sha256sum "$dl/$archive" | awk '{print $1}')" == "$sha" ]]; then
                got="$server"
                break
            fi
            rm -f "$dl/$archive"
        done < <(fix_servers "${5:-}")
    fi
    if [[ -z "$got" ]]; then
        rm -rf "$dl"
        echo "could not fetch ${archive} with ACTIVE's hash from $(fix_servers "${5:-}" | paste -sd ' ' | sed 's/ / or /g')" >&2
        return 1
    fi
    mkdir "$dl/x"
    tar -C "$dl/x" -xJf "$dl/$archive" --no-same-owner
    local top="$dl/x/${archive%.tar.xz}"
    if [[ ! -f "$top/Release" || ! -f "$top/Packages" || ! -f "$top/FIXINFO" ]] \
            || [[ "$(sed -n 's/^source=//p' "$top/FIXINFO")" != "$source" || "$(sed -n 's/^version=//p' "$top/FIXINFO")" != "$version" ]]; then
        rm -rf "$dl"
        echo "${archive} is not the fix ACTIVE names (no Release, Packages or FIXINFO for ${source} ${version})" >&2
        return 1
    fi
    echo "$sha" > "$top/.archive_sha256"
    # Root's to write, everyone's to read: apt reads a file: source as _apt.
    chmod -R u=rwX,go=rX "$top"
    mkdir -p "$(dirname "$dir")"
    rm -rf "${dir:?}.new"
    mv "$top" "$dir.new"
    rm -rf "$dir"
    mv "$dir.new" "$dir"
    rm -rf "$dl"
    say "placed ${source} ${version} (from ${got})"
}

# The serial of a channel directory, or nothing when it is not whole.
channel_serial() {  # DIR
    [[ -f "$1/CHANNEL" && -f "$1/ACTIVE" && -f "$1/WITHDRAWN" ]] || return 0
    sed -n 's/^serial=\([0-9]\{1,12\}\)$/\1/p' "$1/CHANNEL" | head -n 1
}

# Is this channel directory one we issued? 0 yes; 1 no (the verdict on
# stderr); 2 nothing here can tell. The site's own verifier where this copy
# has a site that holds its release keys (the keys and log the node holds),
# else the agent's. A tree with no keys yet (install.sh server, before any
# site is made) cannot tell, which is not the same as a channel that is not ours.
# A node whose key file has gone missing is meant to fall through to the agent
# too (the vault health check reports the missing file).
verify_channel() {  # DIR
    local site out
    if [[ -n "$TROOT" ]]; then
        [[ -n "${PACKAGE_FIXES_VERIFY:-}" ]] || return 2
        out="$("$PACKAGE_FIXES_VERIFY" "$1" 2>&1)" && return 0
        echo "$out" >&2; return 1
    fi
    site="$(cd "$HERE/../.." 2>/dev/null && pwd)"
    if [[ -f "$site/public_html/utils/verify_package.php" && -s "$site/config/release_verify_keys" ]] \
            && command -v php > /dev/null 2>&1; then
        out="$(php "$site/public_html/utils/verify_package.php" "$1" 2>&1)" && return 0
        echo "$out" >&2; return 1
    fi
    if command -v joinery-agent > /dev/null 2>&1 && grep -q 'verify-package' < <(joinery-agent help 2>&1); then
        out="$(joinery-agent verify-package "$1" 2>&1)" && return 0
        echo "$out" >&2; return 1
    fi
    return 2
}

# A host name as DeploymentHelper::normalizeDeploymentHost() reduces it: lower
# case, no scheme, path, port or leading www.
plain_host() {
    printf '%s' "$1" | tr 'A-Z' 'a-z' | tr -d '[:space:]' | sed -E 's#^[a-z][a-z0-9+.-]*://##; s#/.*$##; s#:[0-9]+$##; s#^www\.##'
}

# This copy's site's role for the channel, by what it is, not by what folder
# happens to exist, by the rule PackageFixAuto::role() has: issuer
# (the one box releases come from: its root_node setting names its own site,
# and it holds a signing key), mirror (its site serves releases others upgrade
# from: upgrade_server_active), none (a node, a container host's bundle copy),
# or unknown: the copy has a site whose database could not be asked now.
# A signing key alone is not the issuer: a site that passes releases on holds
# a key pair of its own. One difference from role(): this asks only that the
# key file is there, where role() asks whether the key may sign this tree
# (TreeManifestPublisher::signsItsOwnTree()); root loads no plugin class.
ask_channel_role() {
    local site config rows root here serves
    if [[ -n "$TROOT" ]]; then
        printf '%s' "${PACKAGE_FIXES_ROLE:-none}"; return 0
    fi
    site="$(cd "$HERE/../.." 2>/dev/null && pwd)" || { echo none; return 0; }
    config="$site/config/Globalvars_site.php"
    if [[ -f "$config" && -f "$HERE/_site_db.sh" ]] && command -v php > /dev/null && command -v psql > /dev/null; then
        # shellcheck source=_site_db.sh
        . "$HERE/_site_db.sh"
        # Asked and off is none; not asked at all is unknown (reviewer2 B31).
        if ! rows="$(site_psql "$config" -tA -F '=' \
                -c "SELECT stg_name, stg_value FROM stg_settings WHERE stg_name IN ('upgrade_server_active', 'root_node', 'webDir')" 2>/dev/null)"; then
            echo unknown; return 0
        fi
        if [[ -f "$site/config/agent_signing_key" ]]; then
            root="$(plain_host "$(printf '%s\n' "$rows" | sed -n 's/^root_node=//p' | head -n 1)")"
            # webDir as Globalvars reads it: the config file's, else the setting's.
            here="$(php "$HERE/_config_value.php" "$config" webDir 2>/dev/null)"
            [[ -n "${here//[[:space:]]/}" ]] || here="$(printf '%s\n' "$rows" | sed -n 's/^webDir=//p' | head -n 1)"
            here="$(plain_host "$here")"
            [[ -n "$root" && "$root" == "$here" ]] && { echo issuer; return 0; }
        fi
        serves="$(printf '%s\n' "$rows" | sed -n 's/^upgrade_server_active=//p' | head -n 1 | tr -d '[:space:]')"
        [[ "$serves" == 1 || "$serves" == true ]] && { echo mirror; return 0; }
    fi
    echo none
}

# The role, asked once a run: the state then says the role the run acted on.
CHANNEL_ROLE=""
channel_role() {
    [[ -n "$CHANNEL_ROLE" ]] || CHANNEL_ROLE="$(ask_channel_role)"
    printf '%s' "$CHANNEL_ROLE"
}

# Where the channel is looked for. A box that issues or mirrors the channel
# takes its own served copy only, and none before its runner has served one: a
# mirror serves the set every machine has, and must never take its upstream's
# set for the test machines (reviewer2 B20, B29) unless that upstream names it
# as a test site, which its own runner decides and serves (PackageFixChannel). Any other box asks the fix
# servers, whatever a stale local folder holds (B30).
channel_sources() {  # [SERVER]
    if [[ -n "${1:-}" ]]; then
        fix_servers "$1"; return 0
    fi
    case "$(channel_role)" in
        # The publisher that names test sites (testsites= in the CHANNEL it
        # signed) is not one of them: its own machine takes the set every
        # machine has, and none while that has not been served.
        issuer) if [[ -f "$LOCAL_STATIC/channel/CHANNEL" ]] && grep -Eq '^testsites=[^[:space:]]+$' < <(timeout 60 head -c 1048576 -- "$LOCAL_STATIC/channel/CHANNEL"); then
                    [[ -f "$LOCAL_STATIC/channel-wide/CHANNEL" ]] && echo local-wide
                elif [[ -f "$LOCAL_STATIC/channel/CHANNEL" ]]; then
                    echo local
                fi
                return 0 ;;
        mirror) [[ -f "$LOCAL_STATIC/channel/CHANNEL" ]] && echo local; return 0 ;;
        # Its role cannot be told now: no channel this run, the set in force stays.
        unknown) say "the site's database could not be asked whether it serves releases; the channel in force stays this run" >&2; return 0 ;;
    esac
    fix_servers ""
}

# This tree's release, from public_html/VERSION; empty where the copy has none
# (a container host's bundle copy).
tree_release() {
    local v
    v="$(cat "$HERE/../../public_html/VERSION" 2>/dev/null | tr -d '[:space:]')"
    [[ "$v" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]] && echo "$v"
    return 0
}

# Take the newest channel this machine can reach and verify, into
# CHANNEL_DIR: every source is looked at, and the highest serial that verifies
# wins. A lower serial than the one in force is refused, and said; a first
# channel issued before this tree's release is refused (an old one replayed to
# a machine that never took one).
# Fetch one channel file from SRC into TMP. 0 when it arrived.
fetch_channel_file() {  # SRC TMP FILE
    # 1 MB: the largest channel file is some tens of KB.
    if [[ "$1" == local ]]; then
        copy_served "channel/$3" "$2/$3" 1048576
    elif [[ "$1" == local-wide ]]; then
        copy_served "channel-wide/$3" "$2/$3" 1048576
    else
        curl -sfL --max-time 120 -o "$2/$3" "${1%/}/static_files/fixes/channel/${3}" < /dev/null
    fi
}

take_channel() {  # [SERVER]
    local have got tmp f src ok why vrc best="" best_serial="" best_src="" rel tree refused="" peek
    # A source behind the channel in force is a mirror that has not caught up
    # when another source offers the serial in force or a newer one, and is
    # said only when none does: then every source is older, which is what an
    # old channel replayed looks like.
    local held=0 older=()
    have="$(channel_serial "$CHANNEL_DIR")"
    tree="$(tree_release)"
    mkdir -p "${TROOT}/var/tmp"
    while IFS= read -r src; do
        tmp="$(mktemp -d "${TROOT}/var/tmp/package-fix-channel.XXXXXX")"
        # CHANNEL first: a source at or behind what is in force, or behind the
        # best one found, is settled by its serial, and its other files are
        # not fetched.
        if fetch_channel_file "$src" "$tmp" CHANNEL; then
            peek="$(sed -n 's/^serial=\([0-9]\{1,12\}\)$/\1/p' "$tmp/CHANNEL" | head -n 1)"
            if [[ -n "$peek" && -n "$have" ]] && (( peek <= have )); then
                if (( peek == have )); then held=1; else older+=("${src}|${peek}"); fi
                rm -rf "$tmp"; continue
            fi
            if [[ -n "$peek" && -n "$best_serial" ]] && (( peek <= best_serial )); then
                rm -rf "$tmp"; continue
            fi
        else
            # A transfer that failed part way leaves part of the file; the
            # loop below fetches it whole or gives the source up.
            rm -f "$tmp/CHANNEL"
        fi
        ok=1
        for f in $CHANNEL_FILES; do
            [[ "$f" == CHANNEL && -f "$tmp/CHANNEL" ]] && continue
            fetch_channel_file "$src" "$tmp" "$f" || { ok=0; break; }
        done
        got="$(channel_serial "$tmp")"
        if [[ "$ok" == 0 || -z "$got" ]]; then
            rm -rf "$tmp"; continue
        fi
        if [[ -n "$have" ]] && (( got < have )); then
            older+=("${src}|${got}")
            rm -rf "$tmp"; continue
        fi
        if [[ -n "$best_serial" ]] && (( got <= best_serial )); then
            rm -rf "$tmp"; continue
        fi
        if [[ -n "$have" ]] && (( got == have )); then
            held=1
            rm -rf "$tmp"; best_serial="$got"; continue
        fi
        if [[ -z "$have" && -n "$tree" ]]; then
            rel="$(sed -n 's/^release=\([0-9.]*\)$/\1/p' "$tmp/CHANNEL" | head -n 1)"
            if [[ -z "$rel" ]] || dpkg --compare-versions "$rel" lt "$tree"; then
                say "WARNING - the channel from ${src} was issued on release ${rel:-?}, before this tree's ${tree}; refused"
                rm -rf "$tmp"; continue
            fi
        fi
        vrc=0; why="$(verify_channel "$tmp" 2>&1)" || vrc=$?
        case "$vrc" in
            0) ;;
            2) say "WARNING - nothing on this machine can check the channel from ${src} (no release keys on record here yet, and no agent that verifies packages); the set in force stays"
               [[ -z "$refused" ]] || (( got > refused )) && refused="$got"
               rm -rf "$tmp"; continue ;;
            *) say "WARNING - the channel from ${src} is not ours: ${why}"
               [[ -z "$refused" ]] || (( got > refused )) && refused="$got"
               rm -rf "$tmp"; continue ;;
        esac
        [[ -n "$best" ]] && rm -rf "$best"
        best="$tmp"; best_serial="$got"; best_src="$src"
    done < <(channel_sources "${1:-}")
    # Every source behind the serial in force: said, as a replayed old channel
    # would be. One that has not caught up while another holds the serial in
    # force, or offered a newer one, is not news.
    if [[ "$held" == 0 && -z "$best" ]]; then
        for f in "${older[@]+"${older[@]}"}"; do
            say "WARNING - the channel from ${f%|*} is serial ${f##*|}, older than serial ${have} in force; refused"
        done
    fi
    # A newer channel this machine could not take is kept on record, so the
    # state says so until one at least as new is taken: after a release key
    # rotation an agent that is not renewed refuses every channel, and the
    # fixes would otherwise stop with nothing but a line in a log.
    if [[ -n "$refused" ]] && { [[ -z "$best_serial" ]] || (( refused > best_serial )); }; then
        printf '%s\n' "$refused" > "${LIB}/channel_refused"
    else
        rm -f "${LIB}/channel_refused"
    fi
    [[ -n "$best" ]] || return 0
    chmod 755 "$best"; chmod 644 "$best"/*
    rm -rf "${CHANNEL_DIR}.new"
    mv "$best" "${CHANNEL_DIR}.new"
    rm -rf "${CHANNEL_DIR}"
    mv "${CHANNEL_DIR}.new" "${CHANNEL_DIR}"
    say "took the package fix channel, serial ${best_serial} (from ${best_src})"
    return 0
}

# Ubuntu's newest build of BINARY in any pocket, never ours or a file: source.
ubuntu_any_newest() {  # BINARY
    apt-cache madison "$1" 2>/dev/null | awk -F'|' '{gsub(/ /, "", $2); print $2 "|" $3}' \
        | { grep -v '^[^|]*+joinery[0-9]' || true; } | { grep -v '| *file:' || true; } | cut -d'|' -f1 \
        | { best=""; while IFS= read -r v; do
                [[ -z "$v" ]] && continue
                if [[ -z "$best" ]] || dpkg --compare-versions "$v" gt "$best"; then best="$v"; fi
            done; echo "$best"; }
}

write_if_changed() {  # PATH (content on stdin)
    local tmp
    tmp="$(mktemp "$1.XXXXXX")"
    cat > "$tmp"
    if [[ -f "$1" ]] && cmp -s "$tmp" "$1"; then rm -f "$tmp"; return 1; fi
    chmod 644 "$tmp"
    mv "$tmp" "$1"
}

# apt-get update against one list alone, keeping every other list's indexes.
# 0: read; 1: apt refused this repository (an error naming its path);
# 2: apt could not run now (another package run holds the lists, the
# network): nothing is removed, and the next run tries again.
# What apt reads for one fix: its list line and the index it points at. The
# record of the last update that read them sits in the fix's own directory,
# which a new build of the fix replaces whole.
fix_read_key() {  # LIST DIR
    cat "$1" "$2/Release" "$2/Packages" 2>/dev/null | sha256sum | cut -d' ' -f1
}

# Does apt offer this fix's first binary at the fix's version from its
# directory? apt's index of a file: source can be gone (a lists folder
# emptied) while the record above says it was read.
apt_offers_fix() {  # DIR
    local bin ver
    bin="$(awk '/^Package: /{print $2; exit}' "$1/Packages" 2>/dev/null)"
    ver="$(awk '/^Version: /{print $2; exit}' "$1/Packages" 2>/dev/null)"
    [[ -n "$bin" && -n "$ver" ]] || return 1
    apt-cache madison "$bin" 2>/dev/null | awk -F'|' -v v="$ver" -v d="file:${1#"$TROOT"}" \
        '{gsub(/ /, "", $2)} $2 == v && index($3, d) {found = 1} END {exit !found}'
}

update_one() {  # LIST DIR
    local rc=0
    apt-get update -qq -o DPkg::Lock::Timeout=300 -o Dir::Etc::sourcelist="$1" -o Dir::Etc::sourceparts=- \
        -o APT::Get::List-Cleanup=0 > "${LIB}/.update.log" 2>&1 || rc=$?
    if [[ "$rc" -eq 0 ]] && ! grep -qE '^E: ' "${LIB}/.update.log"; then
        return 0
    fi
    grep -qF "${2#"$TROOT"}" < <(grep -E '^(E|W): ' "${LIB}/.update.log") && return 1
    return 2
}

write_pin() {  # SOURCE VERSION
    local dir binaries
    dir="$(fix_dir "$1" "$2")"
    binaries="$(sed -n 's/^Package: //p' "$dir/Packages" | sort -u | paste -sd ' ')"
    [[ -n "$binaries" ]] || return 1
    mkdir -p "$PREFS"
    if printf '%s\n' "# Written by install_package_fixes.sh (Joinery): our build of ${1}, ahead of Ubuntu." \
            "# Removed when Ubuntu's own build carries the same fixes. Do not edit." \
            "Explanation: joinery-fix source=${1}" "Package: ${binaries}" "Pin: version ${2}" "Pin-Priority: 1001" \
            | write_if_changed "$(pin_path "$1")"; then
        say "pinned ${1} ${2} (${binaries})"
    fi
}

# Whether the CVE is named in changelog text on stdin, by id or by number in a
# combined form (CVE-2026-109618_109619 names CVE-2026-109619).
names_cve() {  # CVE
    local year="${1#CVE-}" num
    num="${year#*-}"; year="${year%%-*}"
    grep -qE "CVE-${year}-([0-9]+_)*${num}(_[0-9]+)*([^0-9]|\$)"
}

# The newest version of BINARY in a -security pocket: what automatic updates
# would install once our pin is gone. A newer build in -updates alone is never
# installed by them, so it hands nothing back.
ubuntu_newest() {  # BINARY
    apt-cache madison "$1" 2>/dev/null | awk -F'|' '{gsub(/ /, "", $2); print $2 "|" $3}' \
        | { grep -v '^[^|]*+joinery[0-9]' || true; } | { grep -v '| *file:' || true; } \
        | { grep -E '[a-z]+-security(/| )' || true; } | cut -d'|' -f1 \
        | { best=""; while IFS= read -r v; do
                [[ -z "$v" ]] && continue
                if [[ -z "$best" ]] || dpkg --compare-versions "$v" gt "$best"; then best="$v"; fi
            done; echo "$best"; }
}

# The same normal form and units as fixes/build.sh picks a patch's fingerprint
# with (the gate checks the two definitions match).
normal_form() { sed -E '/^-/d; s/^[+ ]//; s/[[:space:]]+/ /g; s/^ //; s/ $//'; }
units() { awk '{ print; if (NR > 2) print a "\036" b "\036" $0; a = b; b = $0 }'; }

upstream_of() { local v="${1#*:}"; [[ "$v" == *-* ]] && v="${v%-*}"; echo "$v"; }  # VERSION

# Every unit of Ubuntu's VERSION of SOURCE, as apt fetches it from the
# -security pocket BINARY comes from, Ubuntu's signature checked, into FILE:
# its packaging (the patches it adds), and upstream's tarball when the upstream
# version is not BASE's. Uses private apt lists; the machine's own are untouched.
ubuntu_source_units() {  # SOURCE BINARY BASE UBUNTU_VERSION FILE
    local source="$1" bin="$2" base="$3" uver="$4" out="$5" repo uri suite comp dl f
    repo="$(apt-cache madison "$bin" 2>/dev/null | awk -F'|' -v v="$uver" '{gsub(/ /, "", $2)} $2 == v {print $3}' \
        | { grep -E -- '-security/' || true; } | head -n 1)"
    read -r uri suite _ <<< "$repo" || true
    [[ -n "${uri:-}" && "${suite:-}" == */* ]] || return 1
    comp="${suite#*/}"; suite="${suite%%/*}"
    dl="$(mktemp -d "${TROOT}/var/tmp/package-fix-source.XXXXXX")"
    mkdir -p "$dl/lists/partial" "$dl/archives/partial" "$dl/get"
    # apt fetches as _apt.
    chmod 755 "$dl" "$dl/get"
    echo "deb-src [signed-by=${UBUNTU_KEYRING}] ${uri} ${suite} ${comp}" > "$dl/sources.list"
    local o=(-o Dir::Etc::sourcelist="$dl/sources.list" -o Dir::Etc::sourceparts=- -o Dir::State::Lists="$dl/lists"
        -o Dir::Cache::Archives="$dl/archives" -o Dir::Cache::pkgcache= -o Dir::Cache::srcpkgcache=)
    if ! apt-get update -qq "${o[@]}" > "$dl/log" 2>&1 || grep -q '^E: ' "$dl/log" \
            || ! (cd "$dl/get" && apt-get source -qq --download-only "${o[@]}" "${source}=${uver}") >> "$dl/log" 2>&1 \
            || ! ls "$dl/get"/*.dsc > /dev/null 2>&1; then
        rm -rf "$dl"
        return 1
    fi
    for f in "$dl/get"/*; do
        case "$f" in
            *.dsc|*.asc) ;;
            *.debian.tar.*) tar -xOf "$f" ;;
            *.diff.gz) gzip -dc "$f" ;;
            # Upstream's tarball is plain source, no patch: each line is a kept
            # one (a leading space), so one starting '-' (an SQL comment) stays.
            *.tar.*) if [[ "$(upstream_of "$uver")" != "$(upstream_of "$base")" ]]; then tar -xOf "$f" | sed 's/^/ /'; fi ;;
        esac
    done 2> /dev/null | normal_form | units > "$out" || true
    rm -rf "$dl"
    [[ -s "$out" ]]
}

# The fix's CVEs whose patch's fingerprint is not all in UNITS, comma-separated
# in the fix's order: a patch's CVEs are those its file name holds, or every
# CVE of the fix when it holds none of them. A build with no fingerprint
# proves nothing, so lacks every CVE.
missing_fix_text() {  # FIX_DIR UNITS CVES(comma)
    local dir="$1" units="$2" cves="$3" pb b64 text n=0 miss="" c out=""
    while read -r pb b64; do
        n=$((n + 1))
        text="$(printf '%s' "$b64" | base64 -d 2>/dev/null || true)"
        if [[ -z "$text" ]] || ! grep -qxF -- "$text" "$units"; then
            miss="${miss} $(grep -oE 'CVE-[0-9]{4}-[0-9]+' <<< "$pb" | paste -sd ' ' || true)"
            [[ "$pb" =~ CVE-[0-9]{4}-[0-9]+ && ",${cves}," == *",${BASH_REMATCH[0]},"* ]] || miss="${miss} ${cves//,/ }"
        fi
    done < <(sed -n 's/^fingerprint=//p' "$dir/FIXINFO" 2>/dev/null)
    [[ "$n" -gt 0 ]] || { echo "$cves"; return 0; }
    for c in ${cves//,/ }; do
        [[ " ${miss} " == *" ${c} "* ]] && out="${out:+$out,}$c"
    done
    echo "$out"
}

# The changelog entries newer than BASE in BINARY's .deb. Debian lets a
# binary's changelog, or its whole doc directory, be a link to a sibling
# binary's, and that one may link on: Ubuntu's postgresql-18 18.7 points at
# postgresql-client-18's, which points at libpq5's. Each link is followed, up
# to four, to the sibling at the same version, built from the same source.
deb_changelog() {  # SOURCE BINARY VERSION DEB DIR BASE
    local source="$1" bin="$2" ver="$3" deb="$4" dl="$5" base="$6" link other odeb osrc hops=0 seen
    seen=" ${bin} "
    while :; do
        link="$(dpkg-deb --fsys-tarfile "$deb" 2>/dev/null | tar -tvf - 2>/dev/null \
            | awk -v f="./usr/share/doc/${bin}/changelog.Debian.gz" -v d="./usr/share/doc/${bin}" \
                '$1 ~ /^l/ && ($6 == f || $6 == d) && $7 == "->" { print ($6 == d ? "dir" : "file"), $8; exit }' || true)"
        [[ -z "$link" ]] && break
        hops=$((hops + 1))
        [[ "$hops" -le 4 ]] || return 1
        case "$link" in
            "file ../"*/changelog.Debian.gz) other="${link#file ../}"; other="${other%/changelog.Debian.gz}" ;;
            "dir "*) other="${link#dir }"; other="${other#../}"; other="${other%/}" ;;
            *) return 1 ;;
        esac
        [[ "$other" =~ ^[a-z0-9][a-z0-9+.-]+$ && "$seen" != *" ${other} "* ]] || return 1
        seen+="${other} "
        rm -rf "$dl/sibling"; mkdir -p "$dl/sibling"
        (cd "$dl/sibling" && apt-get download -qq "${other}=${ver}" > /dev/null 2>&1) || return 1
        odeb="$(find "$dl/sibling" -maxdepth 1 -name '*.deb' | head -n 1)"
        [[ -n "$odeb" ]] || return 1
        osrc="$(dpkg-deb -f "$odeb" Source 2>/dev/null || true)"; osrc="${osrc%% *}"
        [[ "${osrc:-$other}" == "$source" ]] || return 1
        mv "$odeb" "$dl/sibling.deb"
        deb="$dl/sibling.deb"; bin="$other"
    done
    dpkg-deb --fsys-tarfile "$deb" 2>/dev/null | tar -xOf - "./usr/share/doc/${bin}/changelog.Debian.gz" 2>/dev/null | gzip -dc 2>/dev/null \
        | awk -v stop="(${base})" 'index($0, stop) && $0 !~ /^ / {exit} {print}' || true
}

# The verdict on Ubuntu's VERSION of a fix's source: "covers", or "lacks CVE,CVE".
verdict() {  # SOURCE BINARY BASE UBUNTU_VERSION CVES(comma) FIX_DIR
    local source="$1" bin="$2" base="$3" uver="$4" cves="$5" fdir="$6" cache dl deb text missing="" cve key
    cache="${VERDICTS}/$(slug "$source")_$(slug "$uver")"
    # Kept while the fix's CVEs and fingerprints are the ones it was reached for.
    key="reader${READER_VERSION} ${cves} $(sed -n 's/^fingerprint=//p' "$fdir/FIXINFO" 2>/dev/null | sha256sum | cut -c1-16)"
    if [[ -f "$cache" ]] && [[ "$(sed -n 's/^key=//p' "$cache")" == "$key" ]]; then
        sed -n 's/^verdict=//p' "$cache"
        return 0
    fi
    mkdir -p "${TROOT}/var/tmp" "$VERDICTS"
    dl="$(mktemp -d "${TROOT}/var/tmp/package-fix-handback.XXXXXX")"
    chmod 755 "$dl"
    # The version is named: with the pin in place the candidate is ours.
    if ! (cd "$dl" && apt-get download -qq "${bin}=${uver}" > /dev/null 2>&1); then
        rm -rf "$dl"
        return 1
    fi
    deb="$(find "$dl" -maxdepth 1 -name '*.deb' | head -n 1)"
    text="$(deb_changelog "$source" "$bin" "$uver" "$deb" "$dl" "$base")"
    rm -rf "$dl"
    [[ -n "$text" ]] || return 1
    for cve in ${cves//,/ }; do
        names_cve "$cve" <<< "$text" || missing="${missing:+$missing,}$cve"
    done
    # Every CVE named: Ubuntu's source must also carry each patch's code.
    if [[ -z "$missing" ]]; then
        if ! ubuntu_source_units "$source" "$bin" "$base" "$uver" "$dl.units"; then
            rm -f "$dl.units"
            return 1
        fi
        missing="$(missing_fix_text "$fdir" "$dl.units" "$cves")"
        rm -f "$dl.units"
        [[ -z "$missing" ]] || echo "package fixes: ${source}: Ubuntu ${uver}'s changelog names every CVE ours carries, but its source lacks the fix for ${missing}" >&2
    fi
    local v="covers"
    [[ -n "$missing" ]] && v="lacks ${missing}"
    printf 'key=%s\nverdict=%s\n' "$key" "$v" > "$cache"
    echo "$v"
}

# --- rollback ---------------------------------------------------------------------
# Install back down what converge found withdrawn and installed (rollback_due:
# "<source> <withdrawn version> <binary>=<target> ..." per line). Run by the
# hourly check and install_security_updates.sh after converge, each with its
# own bound: never inside converge, whose bound is for reading, not installing.
# Asked here, in the script's own shell, so every later reader gets this answer.
channel_role > /dev/null

if [[ "$CMD" == rollback ]]; then
    mkdir -p "$LIB"
    exec 8> "${LIB}/.lock"
    flock -w 600 8 || die "another run holds ${LIB}/.lock"
    due="${LIB}/rollback_due"
    [[ -s "$due" ]] || exit 0
    export DEBIAN_FRONTEND=noninteractive
    left=""
    while read -r wsource wversion targets; do
        [[ -n "${wsource:-}" && -n "${targets:-}" ]] || continue
        # shellcheck disable=SC2086
        if apt-get install -y -qq --allow-downgrades -o DPkg::Lock::Timeout=300 \
                -o Dpkg::Options::=--force-confold $targets < /dev/null > "${LIB}/.rollback.log" 2>&1; then
            say "rolled back ${wsource} ${wversion}, which was withdrawn: ${targets}"
            echo "rolled_back=${wsource}|${wversion}|$(printf '%s' "${targets%% *}" | cut -d= -f2)" >> "${LIB}/rolled_back"
        else
            say "WARNING - ${wsource}: could not roll back withdrawn ${wversion} ($(grep -E '^(E|W): ' "${LIB}/.rollback.log" | head -n 2 | tr '\n' ' '))"
            left+="${wsource} ${wversion} ${targets}"$'\n'
        fi
    done < "$due"
    printf '%s' "$left" > "${due}.new" && mv "${due}.new" "$due"
    exit 0
fi

# --- converge / handback --------------------------------------------------------
mkdir -p "$LIB"
exec 8> "${LIB}/.lock"
flock -w 600 8 || die "another run holds ${LIB}/.lock"

declare -A ROW=()
ACTIVE_SOURCES=()
INSTALLED_SOURCES="$(installed_sources)"
CONTAINER_HOST=0
is_container_host && CONTAINER_HOST=1

# The channel, when this machine has taken one, is the set; otherwise the
# release's fixes/ACTIVE.
[[ "$CMD" == converge ]] && take_channel "${2:-}"
WITHDRAWN_FILE=""
if [[ -n "$(channel_serial "$CHANNEL_DIR")" ]]; then
    STAMP="${CHANNEL_DIR}/ACTIVE"
    WITHDRAWN_FILE="${CHANNEL_DIR}/WITHDRAWN"
fi

# Read whole before anything changes: a line that is not whole stops the run
# here, never after fixes it did not name were removed.
ACTIVE_TEXT="$(active_lines)" || exit 1

# Every fix is built for one Ubuntu release, the one fixes/build.sh builds in
# (its Release says Suite: resolute-joinery, and the origin line below names
# it). On any other release a fix is not ours to take, whatever sources the
# machine has installed: a 24.04 box with OpenSSL would otherwise pin our 26.04
# OpenSSL over its own. There nothing applies, so whatever an earlier run put
# in place is removed as for a fix no longer listed, and the state says why.
FIXES_UBUNTU=resolute
MACHINE_UBUNTU="$(sed -n 's/^VERSION_CODENAME=["]\{0,1\}\([a-z]*\)["]\{0,1\}$/\1/p' "${TROOT}/etc/os-release" 2>/dev/null | head -n 1 || true)"
OTHER_RELEASE=""
BASE_ONLY=0
if [[ "$MACHINE_UBUNTU" != "$FIXES_UBUNTU" ]]; then
    OTHER_RELEASE="${MACHINE_UBUNTU:-unknown}"
    if [[ "$CONTAINER_HOST" == 1 ]]; then
        # A container host on another release still builds its site
        # containers' base on 26.04 (Dockerfile.base), and the base takes our
        # fixes from here. Each is placed as on any machine, but its list,
        # pin and origin are kept under base-apt/, never in this machine's own
        # /etc/apt, so the host's apt never reads them; install.sh copies them
        # into the base from there. Only the base's sources apply.
        BASE_ONLY=1
        LISTS="${BASE_APT}/etc/apt/sources.list.d"
        PREFS="${BASE_APT}/etc/apt/preferences.d"
        ORIGIN_CONF="${BASE_APT}/etc/apt/apt.conf.d/52joinery-package-fixes"
        [[ -n "$ACTIVE_TEXT" ]] && say "this machine runs Ubuntu ${OTHER_RELEASE}; every fix is built for ${FIXES_UBUNTU}, so it takes them for its site containers' base only"
        # Whatever an earlier run listed or pinned in the host's own apt goes.
        for f in "${TROOT}/etc/apt/sources.list.d"/joinery-fix-*.list "${TROOT}/etc/apt/preferences.d"/joinery-fix-*.pref \
                "${TROOT}/etc/apt/apt.conf.d/52joinery-package-fixes"; do
            [[ -e "$f" ]] && rm -f "$f" && say "removed $(basename "$f") from this machine's own apt"
        done
    else
        [[ -n "$ACTIVE_TEXT" ]] && say "this machine runs Ubuntu ${OTHER_RELEASE}; every fix is built for ${FIXES_UBUNTU}, so none is taken here"
        ACTIVE_TEXT=""
    fi
fi
# Not a base-only host (any more): nothing is kept for the base apart.
if [[ "$BASE_ONLY" == 0 && "$CMD" == converge && -d "$BASE_APT" ]]; then
    rm -rf "${BASE_APT:?}" && say "removed base-apt/: this machine's own apt holds its fixes"
fi

applies() {  # SOURCE
    [[ "$BASE_ONLY" == 1 ]] && { [[ " ${BASE_SOURCES} " == *" $1 "* ]]; return; }
    grep -qx "$1" <<< "$INSTALLED_SOURCES" && return 0
    [[ "$CONTAINER_HOST" == 1 && " ${BASE_SOURCES} " == *" $1 "* ]]
}

row() {  # SOURCE VERSION INSTALLED HANDED LACKS AHEAD REFUSED FOR_BASE UNREAD
    ROW[$1]="fix=$1|$2|$3|$4|$5|$6|$7|$8|$9"
}

while read -r source version base archive sha from cves; do
    [[ -n "${source:-}" ]] || continue
    applies "$source" || continue
    ACTIVE_SOURCES+=("$source")
    installed=0; lacks="-"; unread="-"; for_base=0
    grep -qx "$source" <<< "$INSTALLED_SOURCES" || for_base=1
    [[ "$BASE_ONLY" == 1 ]] && for_base=1
    dir="$(fix_dir "$source" "$version")"
    list="$(list_path "$source" "$version")"

    if [[ "$CMD" == converge ]]; then
        if ! out="$(place_fix "$source" "$version" "$archive" "$sha" "${2:-}" 2>&1)"; then
            say "WARNING - ${source}: ${out}"
            row "$source" "$version" 0 - - - 2 "$for_base" -
            continue
        fi
        [[ -n "$out" ]] && echo "$out"
        # Every other version of this source: its list and directory go.
        for old in "${LISTS}/joinery-fix-$(slug "$source")-"*.list; do
            [[ -e "$old" && "$old" != "$list" ]] && rm -f "$old" && say "removed $(basename "$old")"
        done
        for old in "${LIB}/${source}"/*/; do
            [[ -d "$old" && "${old%/}" != "$dir" ]] && rm -rf "$old"
        done
        mkdir -p "$LISTS"
        if printf '%s\n' "# Written by install_package_fixes.sh (Joinery): our build of ${source} ${version}. Do not edit." \
                "deb [trusted=yes] file:${dir#"$TROOT"}/ ./" | write_if_changed "$list"; then
            say "listed ${source} ${version}"
        fi
        # On a base-only host this machine's apt never reads the list; the
        # base's build does.
        # apt reads the fix again only when its list or index changed since the
        # last update that read them, or apt no longer offers the build: an
        # apt-get update rebuilds apt's whole cache, seconds each on a small
        # machine, and this runs on every converge.
        urc=0
        if [[ "$BASE_ONLY" != 1 ]]; then
            key="$(fix_read_key "$list" "$dir")"
            if [[ "$(cat "$dir/.apt_read" 2>/dev/null)" != "$key" ]] || ! apt_offers_fix "$dir"; then
                update_one "$list" "$dir" || urc=$?
                if [[ "$urc" -eq 0 ]]; then
                    printf '%s\n' "$key" > "$dir/.apt_read"
                else
                    rm -f "$dir/.apt_read"
                fi
            fi
        fi
        if [[ "$urc" -eq 1 ]]; then
            rm -f "$list" "$(pin_path "$source")"
            say "WARNING - ${source}: apt refused the package source for ${version}; removed ($(grep -E '^(E|W): ' "${LIB}/.update.log" | head -n 2 | tr '\n' ' '))"
            row "$source" "$version" 0 - - - 1 "$for_base" -
            continue
        elif [[ "$urc" -eq 2 ]]; then
            say "WARNING - ${source}: apt could not read the package lists now ($(grep -E '^(E|W): ' "${LIB}/.update.log" | head -n 1 | tr '\n' ' ')); left as it was, tried again next run"
        fi
    elif [[ ! -f "$list" ]]; then
        continue
    fi

    # What is installed: ours, or an Ubuntu build newer than ours. At 1001
    # apt would downgrade the newer one, so it is never pinned over; its own
    # changelog says whether it carries our fixes.
    ahead="-"
    [[ "$BASE_ONLY" == 1 ]] && { write_pin "$source" "$version" || say "WARNING - ${source}: its Packages names no binary"
        row "$source" "$version" 0 - - - 0 1 -; continue; }
    while read -r b v; do
        [[ -z "${b:-}" ]] && continue
        [[ "$v" == "$version" ]] && installed=1
        if [[ "$v" != *+joinery* ]] && dpkg --compare-versions "$v" gt "$version"; then
            if [[ "$ahead" == "-" ]] || dpkg --compare-versions "$v" gt "$ahead"; then ahead="$v"; fi
        fi
    done < <(installed_binaries "$source")
    if [[ "$ahead" != "-" ]]; then
        [[ -f "$(pin_path "$source")" ]] && rm -f "$(pin_path "$source")" && say "unpinned ${source}: ${ahead} is installed, newer than ours"
        if v="$(verdict "$source" "$from" "$base" "$ahead" "$cves" "$dir")"; then
            if [[ "$v" == covers ]]; then
                row "$source" "$version" 0 "$ahead" - - 0 "$for_base" -
            else
                say "WARNING - ${source}: Ubuntu ${ahead} is installed and lacks ${v#lacks }"
                row "$source" "$version" 0 - "${ahead}:${v#lacks }" "$ahead" 0 "$for_base" -
            fi
        else
            row "$source" "$version" 0 - - "$ahead" 0 "$for_base" "$ahead"
        fi
        continue
    fi

    # The hand-back.
    uver="$(ubuntu_newest "$from")"
    if [[ -n "$uver" ]] && dpkg --compare-versions "$uver" gt "$base"; then
        if v="$(verdict "$source" "$from" "$base" "$uver" "$cves" "$dir")"; then
            if [[ "$v" == covers ]]; then
                [[ -f "$(pin_path "$source")" ]] && rm -f "$(pin_path "$source")" && say "handed ${source} back to Ubuntu ${uver}: its changelog names every CVE ours carries, and its source carries each fix"
                row "$source" "$version" "$installed" "$uver" - - 0 "$for_base" -
                continue
            fi
            lacks="${uver}:${v#lacks }"
        else
            unread="$uver"
            say "WARNING - ${source}: could not read Ubuntu ${uver}'s changelog or source; ours stays"
        fi
    fi
    refused=0
    write_pin "$source" "$version" || { say "WARNING - ${source}: its Packages names no binary"; refused=1; }
    row "$source" "$version" "$installed" - "$lacks" - "$refused" "$for_base" "$unread"
done <<< "$ACTIVE_TEXT"

# A source no longer in ACTIVE (or no longer applying here): its lists, pin and directory go.
if [[ "$CMD" == converge ]]; then
    for f in "${LISTS}"/joinery-fix-*.list "${PREFS}"/joinery-fix-*.pref; do
        [[ -e "$f" ]] || continue
        keep=0
        for s in "${ACTIVE_SOURCES[@]}"; do
            case "$(basename "$f")" in "joinery-fix-$(slug "$s")-"*.list|"joinery-fix-$(slug "$s").pref") keep=1 ;; esac
        done
        [[ "$keep" == 1 ]] || { rm -f "$f"; say "removed $(basename "$f"): no longer in this release"; }
    done
    for d in "${LIB}"/*/; do
        [[ -d "$d" ]] || continue
        s="$(basename "$d")"
        [[ "$s" == verdicts || "$s" == channel || "$s" == base-apt ]] && continue
        [[ " ${ACTIVE_SOURCES[*]} " == *" $s "* ]] || { rm -rf "$d"; say "removed ${s}'s fix: no longer in this release"; }
    done
    # A withdrawn build installed here is recorded for `rollback`, which the
    # hourly check runs next: to the fix the set still offers for its source,
    # else Ubuntu's newest -security build, else its newest in any pocket.
    due=""
    if [[ -n "$WITHDRAWN_FILE" && -f "$WITHDRAWN_FILE" ]]; then
        while read -r wsource wversion; do
            [[ -z "${wsource:-}" || "$wsource" == \#* ]] && continue
            [[ "$wsource" =~ ^[a-z0-9][a-z0-9.+-]+$ && "$wversion" =~ ^([0-9]+:)?[0-9][A-Za-z0-9.+~-]*\+joinery[0-9]+$ ]] || continue
            offered="$(awk -v s="$wsource" '$1 == s {print $2}' <<< "$ACTIVE_TEXT" | head -n 1)"
            targets=""
            while read -r b v; do
                [[ -n "${b:-}" && "$v" == "$wversion" ]] || continue
                t="${offered:-$(ubuntu_newest "$b")}"
                [[ -n "$t" ]] || t="$(ubuntu_any_newest "$b")"
                if [[ -z "$t" ]]; then
                    say "WARNING - ${wsource}: ${b} ${wversion} was withdrawn and no build to go back to is offered here"
                    continue
                fi
                targets+="${targets:+ }${b}=${t}"
            done < <(installed_binaries "$wsource" < /dev/null)
            [[ -n "$targets" ]] && due+="${wsource} ${wversion} ${targets}"$'\n' && say "withdrawn ${wsource} ${wversion} is installed here; it goes back to ${targets}"
        done < "$WITHDRAWN_FILE"
    fi
    printf '%s' "$due" > "${LIB}/rollback_due.new" && mv "${LIB}/rollback_due.new" "${LIB}/rollback_due"
    # Automatic updates take our origin while any fix is listed. Without this
    # unattended-upgrades sets the 1001 pin aside ("not in an allowed origin")
    # and installs Ubuntu's newer build, one lacking our fix included.
    if compgen -G "${LISTS}/joinery-fix-*.list" > /dev/null; then
        mkdir -p "$(dirname "$ORIGIN_CONF")"
        if printf '%s\n' '// Written by install_package_fixes.sh (Joinery) while a package fix is listed. Do not edit.' \
                '// Automatic updates take our own builds ahead of Ubuntu, origin Joinery-Fixes.' \
                'Unattended-Upgrade::Allowed-Origins {' '    "Joinery-Fixes:resolute-joinery";' '};' | write_if_changed "$ORIGIN_CONF"; then
            say "wrote $(basename "$ORIGIN_CONF"): automatic updates take our builds"
        fi
    elif [[ -e "$ORIGIN_CONF" ]]; then
        rm -f "$ORIGIN_CONF"
        say "removed $(basename "$ORIGIN_CONF"): no package fix is listed"
    fi
fi

{
    echo "updated=$(date -u +%Y-%m-%dT%H:%M:%SZ)"
    cs="$(channel_serial "$CHANNEL_DIR")"
    [[ -n "$cs" ]] && echo "channel=${cs}"
    # A box that takes only its own served copy never takes another plane's test-first set: said, so
    # that plane's soak leaves it out.
    case "$CHANNEL_ROLE" in issuer|mirror) echo "channel_role=${CHANNEL_ROLE}" ;; esac
    [[ -n "$OTHER_RELEASE" ]] && echo "other_release=${OTHER_RELEASE}"
    [[ -f "${LIB}/channel_refused" ]] && echo "channel_refused=$(head -n 1 "${LIB}/channel_refused" | tr -cd '0-9')"
    [[ -f "${LIB}/rolled_back" ]] && tail -n 20 "${LIB}/rolled_back"
    for s in "${ACTIVE_SOURCES[@]}"; do
        [[ -n "${ROW[$s]:-}" ]] && echo "${ROW[$s]}"
    done
} > "${STATE}.new"
mv "${STATE}.new" "$STATE"
