#!/usr/bin/env bash
#
# provision_relay_main.sh - the MAIN BOX half of a relay-fronted deployment
# (specs/relay_without_a_shell.md). The relay itself is born from first-boot
# user-data and reached only through its own HTTPS API, so the main box needs no
# tunnel, no key and no identity for it: everything the plane holds for a relay
# lives in the database (the relay client identity, the relay's pin). What the
# main box DOES need are three narrow root helpers the Setup tab drives. The
# site asks for them through root's request queue (RootRequest::helper, the
# host_helper kind, carried out by the host converger's runner): the web user
# holds no sudo rule for them, and this script takes away the ones it wrote
# before. Run by the mail installer (install_email.sh step 9) on every pass; idempotent:
#
#   - /usr/local/sbin/joinery-mail-listener (off|on|status), the guarded
#     local-listener decommission switch the Setup tab's Relay section drives
#     (specs/mailbox_listener_decommission.md)
#   - /usr/local/sbin/joinery-dkim-remove <domain>, which destroys one domain's
#     ordinary on-disk signing key once its sending is locked to a vault-sealed
#     key (specs/mailbox_relay_surface_simplification.md)
#   - /usr/local/sbin/joinery-dkim-add <domain>, which gives one domain a fresh
#     ordinary signing key when it has none, so switching send protection off
#     leaves something signing (specs/send_protection_one_press.md WP2)
#
# Version: 3.11 - joinery-mail-listener: 'off' answers LISTENER_OFF only when Postfix is stopped, will not start at the
#                next boot, and no firewall rule lets port 25 in; else exit 4 or 5 and what is still on, with the
#                rules it could not remove. A rule for mail out is no rule for mail in, one that opens 25 by
#                number, list, range or Postfix's own name is, and ufw's answer is read whole before it is searched
# Version: 3.10 - no sudo rule: the site asks for the helpers through root's request queue, and both rule files
#                this script used to write are removed. Each helper is written beside its place and renamed
#                in, so a copy that is being run is never a half-written file.
# Version: 3.9 - each helper carries this script's version on its second line (# Version: N.N), so a host
#                report can say which copy is installed without reading the helper
# Version: 3.8 - the two key helpers (review of 2026-12-10): a name that is the signing list's own (signing.map...)
#                is refused, where it made the list a directory and ended signing on the box; the list is renamed
#                in with mv -T and a list found as a directory is put right; LC_ALL=C, so the name check does not
#                follow the caller's locale; one lock, so two asks for one domain cannot mix a key and a record;
#                the add-only check of the relay rule file wants the web user's own line.
# Version: 3.7 - --dkim-add-only reads the relay rule file for the helper's name before trusting it: a file from
#                before the helper existed left the box with the helper and no rule.
# Version: 3.6 - --dkim-add-only: install joinery-dkim-add and a sudoers rule for it alone, on a box with a
#                mail server that fronts no relay (install_email.sh runs it there), so a domain can be given
#                its signing key by the site itself. A full run takes that rule file away: its own names all three.
# Version: 3.5 - joinery-dkim-add: a fresh ordinary key for a domain whose key was destroyed.
# Version: 3.4 - both helpers start #!/bin/bash and set their own PATH, so a sudoers file without
#                secure_path cannot hand root a tool from the caller's path (shell_command_audit D8).
# Version: 3.3 - rspamd is the only mail checker (mail_checking_in_rspamd.md):
#                joinery-mail-listener switches postfix alone, and joinery-dkim-remove
#                deletes the key under /etc/rspamd/dkim and rewrites rspamd's list of
#                signing domains. It also deletes the copy opendkim signed with.
# Version: 3.2 - joinery-dkim-remove builds its key path with ${DOMAIN:?}, so an empty
#                domain can never name the whole key directory.
# Version: 3.1 - joinery-dkim-remove no longer starts a stopped opendkim: its
#                reload fell through to `systemctl restart`, which starts a unit
#                the listener decommission had disabled, so removing a signing
#                key on a decommissioned box left opendkim running.
#          3.0 - the ssh era is over: no WireGuard keypair, no jyrelay0 interface,
#                no peer or address helper, no relay pull key, no registered tunnel
#                key. A box that has them from an earlier run keeps them until the
#                owner removes them as root (specs/relay_without_a_shell.md,
#                cutover step 3).
#
# Usage: sudo bash provision_relay_main.sh [--dkim-add-only]
set -euo pipefail

# The sudo rules earlier versions wrote for the web user. Nothing uses them:
# they are taken off.
SUDOERS_FILE="/etc/sudoers.d/joinery-relay"
ADD_ONLY_SUDOERS_FILE="/etc/sudoers.d/joinery-dkim-add"

MODE="full"
case "${1:-}" in
    "") ;;
    --dkim-add-only) MODE="add-only" ;;
    *) echo "Usage: sudo bash $0 [--dkim-add-only]" >&2; exit 2 ;;
esac

if [[ ${EUID} -ne 0 ]]; then
    echo "ERROR: run as root (sudo bash $0)." >&2
    exit 1
fi

# Write a helper from standard input: beside its place, then renamed in. The
# runner that carries out a request for it, or a copy already running, sees
# the old file whole or the new one whole.
install_helper() {
    local path="$1" tmp
    tmp="$(mktemp "${path%/*}/.${path##*/}.XXXXXX")"
    if ! cat > "${tmp}"; then
        rm -f "${tmp:?}"
        echo "ERROR: ${path} could not be written." >&2
        exit 1
    fi
    chown root:root "${tmp}"
    chmod 755 "${tmp}"
    mv -fT "${tmp}" "${path}"
}

# --- 1. local mail listener switch ---------------------------------------------
# The Setup tab's Relay section decommissions and restores this box's own mail
# listener through it (specs/mailbox_listener_decommission.md). Its Decommission
# runs 'off', its Restore runs 'on'. Idempotent verbs, machine-readable markers.
LISTENER_HELPER="/usr/local/sbin/joinery-mail-listener"
if [[ "${MODE}" == "full" ]]; then
install_helper "${LISTENER_HELPER}" <<'LISTENERHELPER'
#!/bin/bash
# Version: 3.11
# Its own search path, whoever runs it: the site asks root for this, so no tool
# it calls by name is looked up where a caller says.
PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin:/snap/bin; export PATH
# And its own locale: sudo passes the caller's, and [a-z] in a name check follows it.
LC_ALL=C; export LC_ALL
# joinery-mail-listener off|on|status
# off:    stop+disable postfix, close 25/tcp at the firewall -> LISTENER_OFF
#         (exit 4 or 5, and what is wrong, when it is not off afterwards)
# on:     enable+start it, reopen 25/tcp                     -> LISTENER_ON
# status: report unit + firewall + port state                -> LISTENER_STATUS ...
# rspamd is deliberately untouched: with Postfix stopped nothing hands it mail.
# Installed by provision_relay_main.sh; run by root when the site asks for it
# (root's request queue, the host_helper kind).
set -euo pipefail
UNITS="postfix"
VERB="${1:-}"

# A command's whole answer is read before anything searches it: grep -q on the
# pipe leaves at its first match, and under pipefail a command cut off there (ufw
# with a long rule list) makes the test false.
unit_known() {
    grep -q "$1" <<<"$(systemctl list-unit-files "$1.service" --no-legend 2>/dev/null || true)"
}

ufw_text() {
    command -v ufw >/dev/null 2>&1 || return 0
    ufw status 2>/dev/null || true
}

ufw_active() {
    grep -q "^Status: active" <<<"$(ufw_text)"
}

# The rules that let port 25 in, one a line: by its number, in a list or a range,
# or by the name of Postfix's own application profile. 'ALLOW OUT' and 'ALLOW FWD'
# are mail this machine sends or passes on, not mail it takes.
ufw_rules_25_in() {
    awk '
        { sub(/[[:space:]]+#.*$/, "") }
        match($0, /[[:space:]](ALLOW|LIMIT)([[:space:]]+(IN|OUT|FWD))?[[:space:]]/) {
            if (substr($0, RSTART, RLENGTH) ~ /OUT|FWD/) next
            to = substr($0, 1, RSTART)
            hit = (to ~ /(^|[[:space:]])Postfix([[:space:]]+\(v6\))?([[:space:]]+on[[:space:]].*)?[[:space:]]*$/)
            n = split(to, part, /[[:space:]]+/)
            for (i = 1; i <= n; i++) {
                if (part[i] ~ /\/udp$/) continue
                sub(/\/tcp$/, "", part[i])
                m = split(part[i], port, ",")
                for (j = 1; j <= m; j++) {
                    if (port[j] == "25") hit = 1
                    if (port[j] ~ /^[0-9]+:[0-9]+$/) {
                        split(port[j], ends, ":")
                        if (ends[1] + 0 <= 25 && ends[2] + 0 >= 25) hit = 1
                    }
                }
            }
            if (hit) { gsub(/[[:space:]]+/, " "); sub(/ $/, ""); print }
        }' <<<"$(ufw_text)"
}

case "${VERB}" in
    off)
        for u in ${UNITS}; do
            if unit_known "$u"; then
                systemctl disable --now "$u" >/dev/null 2>&1 || true
            fi
        done
        if ufw_active; then
            # The rules that open port 25 and nothing else, however they were written.
            for rule in 25/tcp 25 Postfix; do
                ufw delete allow "${rule}" >/dev/null 2>&1 || true
            done
            ufw deny 25/tcp >/dev/null 2>&1 || true
        fi
        # Said off only when it is: the site tells its admin what this answers.
        for u in ${UNITS}; do
            unit_known "$u" || continue
            if systemctl is-active --quiet "$u"; then
                echo "joinery-mail-listener: ${u} is still running" >&2
                exit 4
            fi
            if [[ "$(systemctl is-enabled "$u" 2>/dev/null || true)" == "enabled" ]]; then
                echo "joinery-mail-listener: ${u} is stopped but would start again at the next boot" >&2
                exit 4
            fi
        done
        if ufw_active; then
            rules="$(ufw_rules_25_in)"
            if [[ -n "${rules}" ]]; then
                echo "joinery-mail-listener: Postfix is off, but the firewall still lets port 25 in. Delete by hand (sudo ufw status numbered, then sudo ufw delete NUMBER, the highest number first) and try again: ${rules//$'\n'/; }" >&2
                exit 5
            fi
        fi
        echo "LISTENER_OFF"
        ;;
    on)
        if ufw_active; then
            ufw delete deny 25/tcp >/dev/null 2>&1 || true
            ufw allow 25/tcp >/dev/null 2>&1 || true
        fi
        for u in ${UNITS}; do
            if unit_known "$u"; then
                systemctl enable --now "$u" >/dev/null 2>&1 || true
            fi
        done
        if ! systemctl is-active --quiet postfix; then
            echo "joinery-mail-listener: postfix failed to start" >&2
            exit 4
        fi
        echo "LISTENER_ON"
        ;;
    status)
        for u in ${UNITS}; do
            if unit_known "$u"; then
                echo "${u}=$(systemctl is-active "$u" 2>/dev/null || true)"
            else
                echo "${u}=absent"
            fi
        done
        if ufw_active; then
            if [[ -n "$(ufw_rules_25_in)" ]]; then
                echo "firewall_25=open"
            else
                echo "firewall_25=closed"
            fi
        else
            echo "firewall_25=no-ufw"
        fi
        if (exec 3<>/dev/tcp/127.0.0.1/25) 2>/dev/null; then
            exec 3>&- 3<&-
            echo "port25=listening"
            echo "LISTENER_STATUS active"
        else
            echo "port25=closed"
            echo "LISTENER_STATUS off"
        fi
        ;;
    *)
        echo "usage: joinery-mail-listener off|on|status" >&2
        exit 2
        ;;
esac
LISTENERHELPER
fi

# --- 2. DKIM key removal -----------------------------------------------------------
# Once a domain's sending is locked to a vault-sealed key, its ordinary on-disk
# signing key is destroyed through this helper
# (specs/mailbox_relay_surface_simplification.md).
DKIM_REMOVE_HELPER="/usr/local/sbin/joinery-dkim-remove"
if [[ "${MODE}" == "full" ]]; then
install_helper "${DKIM_REMOVE_HELPER}" <<'DKIMREMOVEHELPER'
#!/bin/bash
# Version: 3.11
# Its own search path, whoever runs it: the site asks root for this, so no tool
# it calls by name is looked up where a caller says.
PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin:/snap/bin; export PATH
# And its own locale: sudo passes the caller's, and [a-z] in a name check follows it.
LC_ALL=C; export LC_ALL
# joinery-dkim-remove <domain>
# Deletes <domain>'s signing key directory and rewrites the list of domains
# rspamd signs for, which is whatever still has a key (the same list
# provision_dkim.sh writes). rspamd re-reads it on its own; nothing is restarted.
#                                              -> DKIM_REMOVED <domain>
# Installed by provision_relay_main.sh; run by root when the site asks for it
# (root's request queue, the host_helper kind). The site validates the domain
# against the registered set before asking.
set -euo pipefail
DOMAIN="${1:-}"

# The argument reaches a path, so it is checked here too rather than trusted
# from the caller: letters, digits, dots and hyphens, no leading dot.
if [[ ! "${DOMAIN}" =~ ^[a-zA-Z0-9]([a-zA-Z0-9.-]*[a-zA-Z0-9])?$ ]]; then
    echo "joinery-dkim-remove: refusing malformed domain" >&2
    exit 2
fi
DOMAIN="$(echo "${DOMAIN}" | tr '[:upper:]' '[:lower:]')"
# The key folder also holds the list of signing domains and its temporary
# files: a name that is one of those is not a domain.
if [[ "${DOMAIN}" == signing.map || "${DOMAIN}" == signing.map.joinery-* ]]; then
    echo "joinery-dkim-remove: refusing malformed domain" >&2
    exit 2
fi

KEY_ROOT="/etc/rspamd/dkim"
KEY_DIR="${KEY_ROOT:?}/${DOMAIN:?}"
SIGNING_MAP="${KEY_ROOT}/signing.map"

# One writer of the key folder at a time.
if [[ -d "${KEY_ROOT}" ]]; then
    exec 9>"${KEY_ROOT}/.joinery-dkim.lock"
    if ! flock -w 60 9; then
        echo "joinery-dkim-remove: another signing key change has held the key folder for a minute" >&2
        exit 5
    fi
fi

if [[ -d "${KEY_DIR}" ]]; then
    rm -rf "${KEY_DIR}"
fi
# The copy opendkim signed with, on a box that still has it: left there, the
# app would read it and the next installer run copy it back.
OLD_KEY_ROOT="/etc/opendkim/keys"
if [[ -d "${OLD_KEY_ROOT}/${DOMAIN}" ]]; then
    rm -rf "${OLD_KEY_ROOT:?}/${DOMAIN:?}"
fi
if [[ -d "${KEY_DIR}" ]]; then
    echo "joinery-dkim-remove: ${KEY_DIR} still present" >&2
    exit 4
fi
if [[ -d "${KEY_ROOT}" ]]; then
    # The list is a file. Found as a directory it is damage, put right before
    # the keys are listed, so nothing inside it is taken for a domain.
    if [[ -d "${SIGNING_MAP}" && ! -L "${SIGNING_MAP}" ]]; then rm -rf "${SIGNING_MAP:?}"; fi
    MAP_TMP="$(mktemp "${SIGNING_MAP}.joinery-XXXXXX")"
    for key in "${KEY_ROOT}"/*/mail.private; do
        [[ -f "${key}" ]] || continue
        printf '%s %s\n' "$(basename "$(dirname "${key}")")" "${key}"
    done | LC_ALL=C sort > "${MAP_TMP}"
    chmod 644 "${MAP_TMP}"
    # -T so the rename can never land inside a directory.
    mv -fT "${MAP_TMP}" "${SIGNING_MAP}"
fi
echo "DKIM_REMOVED ${DOMAIN}"
DKIMREMOVEHELPER
fi

# --- 2b. DKIM key, put back ---------------------------------------------------------
# Switching send protection off after the ordinary key was destroyed leaves
# nothing signing the domain with a key of its own. This puts one back, in the
# layout provision_dkim.sh makes, and the Setup tab prescribes its record.
DKIM_ADD_HELPER="/usr/local/sbin/joinery-dkim-add"
install_helper "${DKIM_ADD_HELPER}" <<'DKIMADDHELPER'
#!/bin/bash
# Version: 3.11
# Its own search path, whoever runs it: the site asks root for this, so no tool
# it calls by name is looked up where a caller says.
PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin:/snap/bin; export PATH
# And its own locale: sudo passes the caller's, and [a-z] in a name check follows it.
LC_ALL=C; export LC_ALL
# joinery-dkim-add <domain>
# Gives <domain> an ordinary signing key when it has none: a 2048-bit RSA key at
# /etc/rspamd/dkim/<domain>/mail.private with its DNS record beside it in
# mail.txt, then rewrites the list of domains rspamd signs for. A key already
# there is kept, since its record may be published. Nothing is restarted.
#                                              -> DKIM_ADDED <domain>
# Installed by provision_relay_main.sh (on every box with a mail server, by the
# mail installer); run by root when the site asks for it (root's request queue,
# the host_helper kind). The site validates the domain against the registered
# set before asking. It only ever adds: the site cannot remove or replace a
# key through it.
set -euo pipefail
DOMAIN="${1:-}"

# The argument reaches a path, so it is checked here too rather than trusted
# from the caller: letters, digits, dots and hyphens, no leading dot, one dot at least.
if [[ ! "${DOMAIN}" =~ ^[a-zA-Z0-9]([a-zA-Z0-9.-]*[a-zA-Z0-9])?$ || "${DOMAIN}" != *.* ]]; then
    echo "joinery-dkim-add: refusing malformed domain" >&2
    exit 2
fi
DOMAIN="$(echo "${DOMAIN}" | tr '[:upper:]' '[:lower:]')"
# The key folder also holds the list of signing domains and its temporary
# files: a name that is one of those is not a domain. Taken as one, it made
# the list a directory, and nothing on the box signed again.
if [[ "${DOMAIN}" == signing.map || "${DOMAIN}" == signing.map.joinery-* ]]; then
    echo "joinery-dkim-add: refusing malformed domain" >&2
    exit 2
fi

KEY_ROOT="/etc/rspamd/dkim"
KEY_DIR="${KEY_ROOT:?}/${DOMAIN:?}"
PRIVATE_KEY="${KEY_DIR}/mail.private"
TXT_FILE="${KEY_DIR}/mail.txt"
SIGNING_MAP="${KEY_ROOT}/signing.map"
# rspamd reads the key; the web server's group reads it too, because the app
# signs with it where a relay fronts the box (MailboxDkimSigner).
WEB_GROUP="www-data"
getent group "${WEB_GROUP}" >/dev/null 2>&1 || WEB_GROUP="apache"
KEY_OWNER="_rspamd"
id "${KEY_OWNER}" >/dev/null 2>&1 || KEY_OWNER="root"

mkdir -p "${KEY_ROOT}"
# One writer of the key folder at a time: two asks for the same new domain
# would otherwise leave one run's record beside the other's key.
exec 9>"${KEY_ROOT}/.joinery-dkim.lock"
if ! flock -w 60 9; then
    echo "joinery-dkim-add: another signing key change has held the key folder for a minute" >&2
    exit 5
fi
mkdir -p "${KEY_DIR}"
chown root:root "${KEY_ROOT}" "${KEY_DIR}"
chmod 755 "${KEY_ROOT}" "${KEY_DIR}"
if [[ ! -f "${PRIVATE_KEY}" ]]; then
    # Made under a name the signing list never reads, and renamed in only after
    # its record is written: a key that exists is a key that signs.
    NEW_KEY="$(mktemp "${KEY_DIR}/.mail.private.XXXXXX")"
    trap 'rm -f "${NEW_KEY:-}" "${TXT_FILE}.new"' EXIT
    if ! openssl genpkey -algorithm RSA -pkeyopt rsa_keygen_bits:2048 -out "${NEW_KEY}" 2>/dev/null; then
        echo "joinery-dkim-add: openssl did not make a key" >&2
        exit 3
    fi
    PUBLIC="$(openssl pkey -in "${NEW_KEY}" -pubout -outform DER 2>/dev/null | base64 -w0)"
    if [[ -z "${PUBLIC}" ]]; then
        echo "joinery-dkim-add: could not read the new key's public half" >&2
        exit 3
    fi
    printf 'mail._domainkey IN TXT ( "v=DKIM1; k=rsa; p=%s" ) ;\n' "${PUBLIC}" > "${TXT_FILE}.new"
    chown root:root "${TXT_FILE}.new"
    chmod 644 "${TXT_FILE}.new"
    mv -f "${TXT_FILE}.new" "${TXT_FILE}"
    chown "${KEY_OWNER}:${WEB_GROUP}" "${NEW_KEY}"
    chmod 640 "${NEW_KEY}"
    mv -f "${NEW_KEY}" "${PRIVATE_KEY}"
    trap - EXIT
fi
if [[ ! -s "${TXT_FILE}" ]]; then
    echo "joinery-dkim-add: ${PRIVATE_KEY} has no record file beside it" >&2
    exit 4
fi
# The list is a file. Found as a directory it is damage, put right before the
# keys are listed, so nothing inside it is taken for a domain.
if [[ -d "${SIGNING_MAP}" && ! -L "${SIGNING_MAP}" ]]; then rm -rf "${SIGNING_MAP:?}"; fi
MAP_TMP="$(mktemp "${SIGNING_MAP}.joinery-XXXXXX")"
for key in "${KEY_ROOT}"/*/mail.private; do
    [[ -f "${key}" ]] || continue
    printf '%s %s\n' "$(basename "$(dirname "${key}")")" "${key}"
done | LC_ALL=C sort > "${MAP_TMP}"
chmod 644 "${MAP_TMP}"
# -T so the rename can never land inside a directory.
mv -fT "${MAP_TMP}" "${SIGNING_MAP}"
echo "DKIM_ADDED ${DOMAIN}"
DKIMADDHELPER

# --- 3. no sudo rule ----------------------------------------------------------------
# The site reaches these helpers through root's request queue, where the runner
# holds the list of helpers and the words each may be given. The rules earlier
# versions wrote let the web user run them through sudo, which a PHP service
# that may not gain privileges cannot use anyway: both files go, on every run.
for rule in "${SUDOERS_FILE}" "${ADD_ONLY_SUDOERS_FILE}"; do
    if [[ -e "${rule}" ]]; then
        rm -f "${rule:?}"
        echo "sudoers: removed ${rule}; the site asks for the helpers through root's request queue"
    fi
done
if [[ "${MODE}" == "add-only" ]]; then
    echo "joinery-dkim-add converged."
    exit 0
fi

echo ""
echo "Main box relay helpers are ready. Create a relay from the mailbox Setup tab's"
echo "Relay section; the relay is born from first-boot user-data and reports in over HTTPS."
