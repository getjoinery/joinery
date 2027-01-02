#!/usr/bin/env bash
#
# rspamd_stateless.sh - the ONE rspamd configuration every joinery box writes
# (spam_learning_in_core.md § One rspamd configuration). Sourced, never
# run: provision_spam_scanner.sh (a deployment's own box) and provision_relay.sh
# (a relay) both source it and write the same files from it.
#
# Version: 1.5 - rspamd comes from its makers' own package source (rspamd_install_package): they ship
#                its security fixes there, and Ubuntu's build of it gets none.
# Version: 1.4 - a yes or no is asked with nothing piped into grep -q: under pipefail that now and then read as no
# Version: 1.3 - rspamd_milter_answers waits up to 30 seconds: asked straight after a restart, a
#                one-CPU box was not listening yet, and the installer left Postfix's milters as they were.
# Version: 1.2 - The milter listens on the loopback only, and "local" means the loopback
#                only (override.d/options.inc): rspamd signs local mail and leaves its
#                headers alone, so neither may be reachable or claimable from outside
#                this box. The GTUBE test string no longer makes rspamd refuse a
#                message. A key is adopted when the key FILE is missing, through a
#                temporary name; the old copy is dropped by rspamd_dkim_drop_old_keys.
# Version: 1.1 - rspamd is the only checker (mail_checking_in_rspamd.md): it strips
#                every Authentication-Results line a message arrives with, on
#                purpose, and writes the one the app reads. A deployment's own
#                box also has it sign outgoing mail (RSPAMD_SIGNING_FILES), and
#                mail_checkers_retire_old removes opendkim and opendmarc.
# Version: 1.0
#
# rspamd here is a header-stamping milter and nothing else:
#   - static rules only (phishing, malformed MIME, fingerprints, URL lists,
#     auth-aware scoring), maintained upstream;
#   - the SPF, DKIM and DMARC verdicts, in the one Authentication-Results line
#     AuthenticationResults reads. rspamd writes it under the name Postfix
#     gives it (myhostname), so that name is never configured here;
#   - add_header only, NEVER reject or greylist (the reviewable-verdict model:
#     a wrong guess costs a click, never a lost message);
#   - Bayes OFF and no autolearn, no redis, no controller the app talks to.
#     Spam learning lives in the application (SpamBayes), in Postgres, where
#     it is taught from what users mark and visible to tests.
#
# The X-Spam header NAMES are the contract InboundEmailRouter::readSpamHeader()
# parses; keep them in step with that class's SPAM_*_HEADER constants.
#
# Interface for the caller:
#   RSPAMD_STATELESS_FILES   the local.d files this configuration owns
#   rspamd_stateless_render <file>
#                            print one file's content on stdout
#
#   RSPAMD_STATELESS_OVERRIDE_FILES
#                            the override.d files it owns, rendered the same way
#   RSPAMD_SIGNING_FILES     the local.d files that make rspamd sign outgoing
#                            mail, rendered the same way. Only a deployment's
#                            own box writes them: a relay sends nothing.
#   RSPAMD_DKIM_DIR, RSPAMD_DKIM_MAP
#                            where signing keys live and the list of domains
#                            that have one
#   rspamd_dkim_render_map   print that list from the key directory
#   rspamd_dkim_secure_keys  assert who may read the keys
#   rspamd_dkim_adopt_old_keys
#                            copy keys opendkim signed with into the directory
#   rspamd_dkim_drop_old_keys, rspamd_dkim_forget_old_key
#                            delete the old copies, all or one domain's
#   rspamd_install_package   install rspamd from its makers' package source, or
#                            bring the one installed up to the version there
#   rspamd_apt_source_remove take that source off this box again
#   rspamd_milter_answers    is rspamd listening for Postfix
#   mail_checkers_retire_old remove opendkim and opendmarc from this box
#
# The caller writes each file with its own write-if-changed helper (which
# rspamd_install_package uses too) and reloads rspamd when anything changed. A local.d file NOT in the list is never touched,
# so a hand-written override elsewhere in local.d survives.

RSPAMD_STATELESS_FILES=(
    "milter_headers.conf"
    "actions.conf"
    "classifier-bayes.conf"
    "rbl.conf"
    "worker-proxy.inc"
)

# Written to override.d, beside local.d, because a local.d file is MERGED with
# rspamd's own: a list set there is appended to the stock list, never replaced.
RSPAMD_STATELESS_OVERRIDE_FILES=(
    "options.inc"
)

RSPAMD_SIGNING_FILES=(
    "dkim_signing.conf"
)

# --- where rspamd comes from ---------------------------------------------------
# rspamd's makers ship it, fixes included, from a package source of their own.
# Ubuntu carries a build in universe that gets no security fixes, and rspamd
# reads every stranger's mail.
#
# Root installs whatever a trusted key signed, so that source is held to one
# package: the pins below let apt see rspamd there and nothing else, whatever
# the source comes to offer. Its key is in this file, not downloaded, and is
# trusted for that source alone (Signed-By). A new key from the makers is a
# change here, made on purpose. The key, fingerprint 3FA3 47D5 E599 BE45 95CA
# 2576 FFA2 32ED BF21 E25E, is the one https://rspamd.com/apt-stable/gpg.key and
# keyserver.ubuntu.com both served on 2027-01-02.
#
# Two things bring a newer version: the daily run of install_email.sh on a site's
# own mail server, and the nightly automatic updates, which one of the files
# below lets take this source (a relay has nothing else).
RSPAMD_APT_ROOT="${RSPAMD_APT_ROOT:-}"
RSPAMD_APT_HOST="rspamd.com"
RSPAMD_APT_KEY="/etc/apt/keyrings/joinery-rspamd.asc"
RSPAMD_APT_PIN="/etc/apt/preferences.d/joinery-rspamd.pref"
RSPAMD_APT_AUTO="/etc/apt/apt.conf.d/53joinery-rspamd"
RSPAMD_APT_SOURCE="/etc/apt/sources.list.d/joinery-rspamd.sources"
# The pin stands before the source does, so apt never knows the source without it.
RSPAMD_APT_FILES=("${RSPAMD_APT_KEY}" "${RSPAMD_APT_PIN}" "${RSPAMD_APT_AUTO}" "${RSPAMD_APT_SOURCE}")
# The lists are read up to three times in one run. A server that swallows every
# packet would hold an upgrade for minutes each time with apt's own patience.
RSPAMD_APT_UPDATE=(apt-get update -qq -o Acquire::Retries=1 -o Acquire::http::Timeout=20 -o Acquire::https::Timeout=20)

rspamd_apt_render() {
    case "$1" in
        "${RSPAMD_APT_KEY}")
            cat <<'RSPAMDKEY'
-----BEGIN PGP PUBLIC KEY BLOCK-----

mQINBFW3VB8BEADAV1lBy8DPcSEBSLYVKgwsBx/dRmgenKeliMpiZyNYJJmF6tSV
s3v5DtDIUESgI2mBKNeptdneri3CDJScI/LgPLKqemrLBkAMfe+f57JgppY5ti4H
xo+VZdbF9bhCAwYwJnqnyuLjYSUu6nCuW4uPDoqBHXynwsIWr1O3fREpY+vgIgaT
Oqm3ncssqxSicymd6k0yuo55xuUvrc4Yu4IEnhFVRU53e0E3zmHg/7ONI99YtBan
7G/w2IfA1bfRDYZ2Avau+JqGcEl8vy+eLmYayKirdsMPN8Tx6RFOstDf1CnjW/bj
IX7SDOklIGJjJwcWW/iY+1P9SfNNqSDgXavJj2wmLMlUhgjyJFTXfdDRjmN0PFxo
f6OQu5xok1WHfKFJL+hLGknjHdXLmGd5MSuFlutdVHJQrieknjBea9xCiEsrfe8V
zyNqGhzgIYjOi/bO7jGpY/WiFHvM9XtBVp862tqM1S1WbAWW5u+es6NK4q9Cv0DR
tIalss+5gFhdsIFGFYQWfY7CrjOIC+C0+c5IGaBkHte35hCCvDpOO909xxVqUZYe
9Pl8zYgPDe1H4arMO+p6rSvVntvIWOqLqkuWYSiOY4TGADJTkeZRbopZhvqs/9mc
847fVMbOwKfkbeuGiHhUK0QFewXSu+cXJyGtyu3RgokBWr2yyzJFXIvJbQARAQAB
tDxWc2V2b2xvZCBTdGFraG92IChSc3BhbWQgcGFja2FnZXMga2V5KSA8dnNldm9s
b2RAcnNwYW1kLmNvbT6JAk4EEwEKADgCGwMCHgUCF4AFCwkIBwMFFQoJCAsFFgID
AQAWIQQ/o0fV5Zm+RZXKJXb/ojLtvyHiXgUCZRrQ/AAKCRD/ojLtvyHiXjNXD/0Z
9E03yzFU6IIMwxr4++ZaOPyRnel6UoRpmQErAzQukaMaSOUP0uAEdfZ5TVOZAydJ
kGwXefk15pgYdXNJ8uznomfBEvgimQKqpOxt7QNm8MbBnXJijwxCflJ3FvlQvxF9
5iu4nS9wZ/pJjw66eTgiv9UY3k1LT88VXZPKURoqwmb4FuZO6WBI5XBp1Wl51V2h
IorWxvVtoolEPuucpyTIKU1Tdp3oMDy/caF3/YIP+Y0e7DGO8YDxgfOhJwTY2oqw
uTTveVFhtnVPbCEqzv4D66Ukosd97zeRGoQ9kh5RKoAitnc0nmLpYbp3IfbN1bO/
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
=Zuyq
-----END PGP PUBLIC KEY BLOCK-----
RSPAMDKEY
            ;;
        "${RSPAMD_APT_PIN}")
            cat <<RSPAMDPIN
Explanation: joinery-managed - from rspamd's makers this server takes rspamd, and nothing else.
Package: *
Pin: origin "${RSPAMD_APT_HOST}"
Pin-Priority: -1

Package: rspamd
Pin: origin "${RSPAMD_APT_HOST}"
Pin-Priority: 500
RSPAMDPIN
            ;;
        "${RSPAMD_APT_AUTO}")
            cat <<RSPAMDAUTO
// joinery-managed - automatic updates take rspamd from its makers, added to
// the origins 50unattended-upgrades allows.
Unattended-Upgrade::Origins-Pattern {
    "site=${RSPAMD_APT_HOST},origin=Rspamd";
};
RSPAMDAUTO
            ;;
        "${RSPAMD_APT_SOURCE}")
            cat <<RSPAMDSRC
# joinery-managed (rspamd_stateless.sh)
Types: deb
URIs: https://${RSPAMD_APT_HOST}/apt-stable/
Suites: $(. "${RSPAMD_APT_ROOT}/etc/os-release" && printf '%s' "${VERSION_CODENAME:-}")
Components: main
Signed-By: ${RSPAMD_APT_KEY}
RSPAMDSRC
            ;;
        *)
            echo "rspamd_apt_render: unknown file $1" >&2
            return 2
            ;;
    esac
}

# The source goes first: apt never knows it without its pin.
rspamd_apt_source_remove() {
    local i f
    for (( i=${#RSPAMD_APT_FILES[@]}-1; i>=0; i-- )); do
        f="${RSPAMD_APT_ROOT}${RSPAMD_APT_FILES[i]}"
        [[ -e "${f}" ]] || continue
        rm -f "${f:?}"
        echo "removed ${f}"
    done
}

# Write the source and read its package list, and only its. Returns 1 when
# there is no list of theirs to install from.
#
# A source that did not answer as it should may stay where a plain apt-get
# update, as every other installer on this box runs it, still succeeds: apt only
# warns of one that is out of reach, or whose list is signed by another key once
# a good one was read, and the nightly updates read it when it is back. On one
# that answers with an error or a web page, or that was never signed by our key,
# apt-get update fails, and every installer here would fail with it: that one is
# taken off, and the next run writes it again.
# RSPAMD_APT_KEEP=1, a relay: nothing but the nightly updates runs there again,
# so the source always stays.
rspamd_apt_source_converge() {
    local f
    for f in "${RSPAMD_APT_FILES[@]}"; do
        mkdir -p "$(dirname "${RSPAMD_APT_ROOT}${f}")"
        if rspamd_apt_render "${f}" | write_if_changed "${RSPAMD_APT_ROOT}${f}"; then
            echo "wrote ${RSPAMD_APT_ROOT}${f}"
        fi
    done
    local -a read_list=("${RSPAMD_APT_UPDATE[@]}" -o APT::Get::List-Cleanup=0 -o Dir::Etc::sourcelist="${RSPAMD_APT_SOURCE}" -o Dir::Etc::sourceparts=-)
    # Error-Mode=any: without it an unreachable source and a wrong signature
    # both count as success.
    if "${read_list[@]}" -o APT::Update::Error-Mode=any; then
        return 0
    fi
    if ! "${read_list[@]}" && [[ "${RSPAMD_APT_KEEP:-0}" != 1 ]]; then
        rspamd_apt_source_remove
        return 1
    fi
    if compgen -G "${RSPAMD_APT_ROOT}/var/lib/apt/lists/${RSPAMD_APT_HOST}_*_InRelease" >/dev/null; then
        echo "WARNING: the package list of rspamd's makers could not be read - the last one read stays in use." >&2
        return 0
    fi
    return 1
}

rspamd_installed_version() {
    local status version
    read -r status version < <(dpkg-query -W -f='${db:Status-Status} ${Version}\n' rspamd 2>/dev/null) || true
    [[ "${status:-}" == "installed" ]] && printf '%s' "${version}"
    return 0
}

# Is the rspamd installed here the makers' own build? Asked of the package: the
# source can stand beside the distribution's.
rspamd_from_makers() {
    [[ "$(dpkg-query -W -f='${Maintainer}' rspamd 2>/dev/null)" == *"@${RSPAMD_APT_HOST}>"* ]]
}

# Returns 1 only when this box ends up with no rspamd. One that works is never
# given up for a newer one that could not be fetched or installed.
#   --no-remove: a version that would push another package off this box (Postfix,
#     say) is not installed. apt-get -y would remove that package.
#   --no-install-recommends: rspamd recommends redis-server, which a stateless
#     scanner has no use for.
#   confdef, confold: this box's settings are in local.d and override.d, which
#     no package owns. A stock file changed by hand stays as it is.
rspamd_install_package() {
    local have want
    local -a get=(apt-get install -y --no-remove --no-install-recommends -o Dpkg::Options::=--force-confdef -o Dpkg::Options::=--force-confold)
    export DEBIAN_FRONTEND=noninteractive
    have="$(rspamd_installed_version)"
    if rspamd_apt_source_converge; then
        want="$(apt-cache policy rspamd 2>/dev/null | awk '$1 == "Candidate:" {print $2}')"
        if [[ -n "${have}" ]] && ! dpkg --compare-versions "${want:-0}" gt "${have}"; then
            echo "Already installed: rspamd ${have}"
            return 0
        fi
        echo "Installing: rspamd ${want}${have:+ (here now: ${have})}"
        "${RSPAMD_APT_UPDATE[@]}" || true
        if "${get[@]}" rspamd; then
            return 0
        fi
        if [[ -n "$(rspamd_installed_version)" ]]; then
            echo "WARNING: rspamd ${want} could not be installed - ${have:-what is here} stays." >&2
            return 0
        fi
    elif [[ -n "${have}" ]]; then
        echo "WARNING: the package list of rspamd's makers could not be read - rspamd stays at ${have}." >&2
        return 0
    fi
    # The distribution's build, named by its version: the makers' source may be
    # listed, with a version that does not install.
    echo "WARNING: rspamd cannot be had from its makers now - installing the distribution's build, which gets no security fixes, until theirs can be." >&2
    "${RSPAMD_APT_UPDATE[@]}" || true
    want="$(apt-cache madison rspamd 2>/dev/null | grep -vF "//${RSPAMD_APT_HOST}/" | awk -F'|' 'NR == 1 {gsub(/ /, "", $2); print $2}')"
    "${get[@]}" --allow-downgrades "rspamd${want:+=${want}}"
}

# A domain's key is ${RSPAMD_DKIM_DIR}/<domain>/mail.private, its DNS record
# beside it in mail.txt (provision_dkim.sh). The directory is the truth: a
# domain signs exactly while its key is there, and the map is written from it.
RSPAMD_DKIM_DIR="${RSPAMD_DKIM_DIR:-/etc/rspamd/dkim}"
RSPAMD_DKIM_MAP="${RSPAMD_DKIM_DIR}/signing.map"
RSPAMD_DKIM_SELECTOR="mail"
# Where opendkim kept the same keys, on a box that signed with it.
RSPAMD_OLD_DKIM_DIR="${RSPAMD_OLD_DKIM_DIR:-/etc/opendkim/keys}"

# One "<domain> <private key path>" line per key in the directory, sorted so
# the same directory always renders the same file. rspamd re-reads the map on
# its own when it changes; nothing has to be restarted for a new key.
rspamd_dkim_render_map() {
    local key domain
    for key in "${RSPAMD_DKIM_DIR}"/*/"${RSPAMD_DKIM_SELECTOR}.private"; do
        [[ -f "${key}" ]] || continue
        domain="$(basename "$(dirname "${key}")")"
        printf '%s %s\n' "${domain}" "${key}"
    done | LC_ALL=C sort
}

# rspamd signs with a key, and where a relay fronts the deployment the app
# signs with the same key itself (MailboxDkimSigner), so the web server's group
# reads it. Nobody else does. Asserted on every run, which is also what hands a
# key moved from opendkim to rspamd.
rspamd_dkim_secure_keys() {
    local web_group="www-data" key dir
    getent group "${web_group}" >/dev/null 2>&1 || web_group="apache"
    mkdir -p "${RSPAMD_DKIM_DIR}"
    chown root:root "${RSPAMD_DKIM_DIR}"
    chmod 755 "${RSPAMD_DKIM_DIR}"
    for key in "${RSPAMD_DKIM_DIR}"/*/"${RSPAMD_DKIM_SELECTOR}.private"; do
        [[ -f "${key}" ]] || continue
        dir="$(dirname "${key}")"
        chown root:root "${dir}"
        chmod 755 "${dir}"
        chown "_rspamd:${web_group}" "${key}"
        chmod 640 "${key}"
        if [[ -f "${dir}/${RSPAMD_DKIM_SELECTOR}.txt" ]]; then
            chown root:root "${dir}/${RSPAMD_DKIM_SELECTOR}.txt"
            chmod 644 "${dir}/${RSPAMD_DKIM_SELECTOR}.txt"
        fi
    done
}

# A box that signed with opendkim keeps its keys under RSPAMD_OLD_DKIM_DIR, in
# the same <domain>/mail.private layout. Copy each one here. Copied, not moved:
# opendkim is still signing with the old one until Postfix is told otherwise,
# and mail_checkers_retire_old deletes the old copy once it is. A domain that
# already has a key here keeps it.
rspamd_dkim_adopt_old_keys() {
    local dir domain target staging
    [[ -d "${RSPAMD_OLD_DKIM_DIR}" ]] || return 0
    mkdir -p "${RSPAMD_DKIM_DIR}"
    for dir in "${RSPAMD_OLD_DKIM_DIR}"/*/; do
        [[ -f "${dir}${RSPAMD_DKIM_SELECTOR}.private" ]] || continue
        domain="$(basename "${dir}")"
        target="${RSPAMD_DKIM_DIR}/${domain}"
        # The key FILE decides, not the directory: a directory left without
        # its key by an interrupted run must still get it.
        [[ -f "${target}/${RSPAMD_DKIM_SELECTOR}.private" ]] && continue
        # Copied under a name the signing list never reads, then renamed, so a
        # half-written key is never one rspamd signs with or a later run skips.
        staging="${RSPAMD_DKIM_DIR}/.adopting-${domain}"
        rm -rf "${staging:?}"
        cp -a "${dir%/}" "${staging}"
        if [[ -d "${target}" ]]; then
            if [[ -f "${staging}/${RSPAMD_DKIM_SELECTOR}.txt" && ! -f "${target}/${RSPAMD_DKIM_SELECTOR}.txt" ]]; then
                mv -f "${staging}/${RSPAMD_DKIM_SELECTOR}.txt" "${target}/${RSPAMD_DKIM_SELECTOR}.txt"
            fi
            mv -f "${staging}/${RSPAMD_DKIM_SELECTOR}.private" "${target}/${RSPAMD_DKIM_SELECTOR}.private"
            rm -rf "${staging:?}"
        else
            mv "${staging}" "${target}"
        fi
        echo "dkim: copied the signing key for ${domain} to ${target}"
    done
}

# Delete the directory opendkim kept its keys and tables in (the parent of
# RSPAMD_OLD_DKIM_DIR), but only when every private key in it has an identical
# copy under RSPAMD_DKIM_DIR: a key rspamd does not hold is never destroyed.
# Returns 0 when the directory is gone, 1 when it was kept.
rspamd_dkim_drop_old_keys() {
    local old_root key kept=0
    old_root="$(dirname "${RSPAMD_OLD_DKIM_DIR}")"
    # This directory is deleted whole. Refuse anything that is not a named
    # directory at least one level below the root.
    case "${old_root}" in
        /|.|..|""|/.|/..) echo "WARNING: refusing to treat '${old_root}' as the old key directory." >&2; return 1 ;;
    esac
    [[ "${old_root}" == /*/* ]] || { echo "WARNING: refusing to treat '${old_root}' as the old key directory." >&2; return 1; }
    [[ -d "${old_root}" ]] || return 0
    while IFS= read -r key; do
        if ! cmp -s "${key}" "${RSPAMD_DKIM_DIR}/$(basename "$(dirname "${key}")")/$(basename "${key}")"; then
            echo "WARNING: ${key} has no identical copy under ${RSPAMD_DKIM_DIR} - ${old_root} left in place." >&2
            kept=1
        fi
    done < <(find "${old_root}" -name '*.private' 2>/dev/null)
    if [[ "${kept}" -eq 1 ]]; then
        return 1
    fi
    rm -rf "${old_root:?}"
    echo "mail checkers: removed ${old_root}"
    return 0
}

# Take one domain's key out of the directory opendkim kept it in, on a box
# where that copy still exists. A removed key must not be read from there by
# the app, or copied back by the next installer run.
rspamd_dkim_forget_old_key() {
    local domain="$1"
    if [[ -n "${domain}" && -d "${RSPAMD_OLD_DKIM_DIR}/${domain}" ]]; then
        rm -rf "${RSPAMD_OLD_DKIM_DIR:?}/${domain:?}"
        echo "dkim: removed the old copy at ${RSPAMD_OLD_DKIM_DIR}/${domain}"
    fi
}

# Is rspamd answering Postfix on its milter port? Asked straight after a
# restart, so it waits up to 30 seconds for rspamd to load its rules and
# listen: on a one-CPU box that takes longer than the restart itself.
rspamd_milter_answers() {
    local i
    for i in $(seq 1 30); do
        (echo >/dev/tcp/127.0.0.1/11332) >/dev/null 2>&1 && return 0
        sleep 1
    done
    return 1
}

# opendkim and opendmarc did what rspamd does alone. Call this only AFTER
# Postfix's milter lists name rspamd alone and Postfix has re-read them, so no
# message is ever handed to a program that is going away.
#
# And only while rspamd is answering: with it down, removing the old programs
# would leave outgoing mail unsigned and arriving mail unchecked with nothing
# left to fall back on. A box in that state keeps them until a run that finds
# rspamd up. Safe to call on every run.
mail_checkers_retire_old() {
    local svc purge=()

    if ! rspamd_milter_answers; then
        echo "WARNING: rspamd is not answering on 11332 - opendkim and opendmarc are left as they are; re-run once rspamd is up." >&2
        return 0
    fi

    for svc in opendkim opendmarc; do
        if grep -q "${svc}" < <(systemctl list-unit-files "${svc}.service" --no-legend 2>/dev/null); then
            systemctl disable --now "${svc}" >/dev/null 2>&1 || true
        fi
        service "${svc}" stop >/dev/null 2>&1 || true
    done
    for svc in opendkim opendkim-tools opendmarc; do
        if grep -q '^install ok installed$' < <(dpkg-query -W -f='${Status}' "${svc}" 2>/dev/null); then
            purge+=("${svc}")
        fi
    done
    if [[ ${#purge[@]} -gt 0 ]]; then
        # Named packages only, no autoremove: nothing this script did not
        # install is taken with them.
        if DEBIAN_FRONTEND=noninteractive apt-get purge -y "${purge[@]}" >/dev/null 2>&1; then
            echo "mail checkers: purged ${purge[*]} (rspamd checks and signs alone)"
        else
            echo "WARNING: could not purge ${purge[*]} - remove them by hand (apt-get purge ${purge[*]})." >&2
        fi
    fi

    rm -f /etc/opendkim.conf /etc/opendkim.conf.pre-joinery \
          /etc/opendmarc.conf /etc/opendmarc.conf.pre-joinery \
          /etc/default/opendkim /etc/default/opendmarc
    rm -rf /run/opendkim /run/opendmarc
    rspamd_dkim_drop_old_keys || true
}

rspamd_stateless_render() {
    case "$1" in
        milter_headers.conf)
            cat <<'RSPAMDHDR'
# joinery-managed - content spam header contract (InboundEmailRouter::readSpamHeader).
extended_spam_headers = true;
use = ["spam-header", "x-spam-status", "authentication-results"];
# spam-header adds 'X-Spam: Yes' on a spam verdict; x-spam-status adds
# 'X-Spam-Status: Yes|No, score=...' on every scan. The app reads the flag and
# the score from these.
#
# authentication-results writes the SPF, DKIM and DMARC verdicts the app reads
# (AuthenticationResults), under the name Postfix gives rspamd. remove = 0
# strips EVERY Authentication-Results line the message arrived with first, so
# a sender cannot supply a "passed" line in our name.
routines {
  authentication-results {
    remove = 0;
  }
}
RSPAMDHDR
            ;;
        dkim_signing.conf)
            cat <<RSPAMDSIGN
# joinery-managed - rspamd signs what this box itself sends, for a domain that
# has a key. ${RSPAMD_DKIM_MAP} lists those domains, one
# "<domain> <key path>" line each, written from the key directory by
# provision_dkim.sh. A domain not in it is sent unsigned; mail arriving from
# outside is never signed.
selector = "${RSPAMD_DKIM_SELECTOR}";
path_map = "${RSPAMD_DKIM_MAP}";
try_fallback = false;
# The key is chosen by the exact domain in the From header, whatever the
# envelope sender is (a forward leaves under a rewritten one).
use_domain = "header";
use_esld = false;
allow_hdrfrom_mismatch = true;
allow_hdrfrom_mismatch_local = true;
allow_username_mismatch = true;
sign_local = true;
RSPAMDSIGN
            ;;
        actions.conf)
            cat <<'RSPAMDACT'
# joinery-managed - header-stamping only; rejection disabled (out of scope).
reject = null;
greylist = null;
add_header = 6;
RSPAMDACT
            ;;
        classifier-bayes.conf)
            cat <<'RSPAMDBAYES'
# joinery-managed - STATELESS: Bayes off. Spam learning lives in the
# application's own corpus, taught from what users mark. rspamd's stock
# statistic.conf still declares a redis-backed classifier, so this file stays
# (rather than being deleted) to switch it off without an error on every scan.
enabled = false;
autolearn = false;
RSPAMDBAYES
            ;;
        rbl.conf)
            cat <<'RSPAMDRBL'
# joinery-managed - DNS lists that cannot answer this box.
# NiX Spam (ix.dnsbl.manitu.net) was shut down; its zone has no nameservers, so
# every query waits out the DNS retransmits (timeout 1s x 5 = ~5s) and stalls
# the scan, up to the 8s task timeout.
# SURBL and URIBL refuse queries that arrive through a shared public resolver
# (the provider's DNS this box uses): every answer is a "blocked" code, never
# a verdict. Asking them only spends lookups.
rbls {
  nixspam {
    enabled = false;
  }
  "SURBL_MULTI" {
    enabled = false;
  }
  "SURBL_HASHBL" {
    enabled = false;
  }
  "URIBL_MULTI" {
    enabled = false;
  }
}
RSPAMDRBL
            ;;
        worker-proxy.inc)
            cat <<'RSPAMDPROXY'
# joinery-managed - Postfix milter (self-scan) on 11332, on the loopback only
# (rspamd's own "localhost:11332"). No bind_socket here: one in local.d is
# ADDED to that, and a milter reachable from another machine can be told any
# client address, including a local one rspamd would sign for.
milter = yes;
timeout = 120s;
upstream "local" {
  default = yes;
  self_scan = yes;
}
RSPAMDPROXY
            ;;
        options.inc)
            cat <<'RSPAMDOPTS'
# joinery-managed - in override.d, so these replace rspamd's own values.
# "Local" is this box and nothing else. rspamd signs mail from a local address
# and leaves its Authentication-Results lines in place, and its stock list
# counts every private range as local: a message reaching Postfix from another
# container or over a tunnel would be signed, and a "passed" line it carried
# would be read as ours.
local_addrs = ["127.0.0.0/8", "::1"];
# The GTUBE test string would make rspamd refuse a message whatever the
# actions say. rspamd never refuses mail here.
gtube_patterns = "disable";
RSPAMDOPTS
            ;;
        *)
            echo "rspamd_stateless_render: unknown file $1" >&2
            return 2
            ;;
    esac
}
